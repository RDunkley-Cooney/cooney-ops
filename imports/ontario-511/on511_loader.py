#!/usr/bin/env python3
"""
on511_loader.py  (Task 28)
Ontario 511 developer API (511on.ca) -> CnySQL1 / DBA.dbo.Ontario511*

Runs on the Debian LAMP server every 5 minutes (systemd timer on511-loader.timer) and
exits. Each run loads the feeds that are due, one call per feed with a pause between
calls (the API allows 10 calls per 60 seconds):
    event            every EVENTS_EVERY_MIN (5)       -> Ontario511Event / History / Point
    roadconditions   every ROADS_EVERY_MIN (10)       -> Ontario511RoadCondition / History / Point
    seasonalloads    every SEASONAL_EVERY_HOURS (24)  -> Ontario511SeasonalLoad (replaced)
    alerts           every ALERTS_EVERY_MIN (10)      -> Ontario511Alert (seen / cleared)
    constructionprojects every CONSTRUCTION_EVERY_MIN (60) -> Ontario511Construction / Point
    cameras          every CAMERAS_EVERY_HOURS (24)   -> Ontario511Camera / CameraView (replaced)
    inspectionstations, truckrestareas, servicecentres
                     every STATIONS_EVERY_DAYS (7)    -> Ontario511InspectionStation / TruckRestArea /
                                                         ServiceCentre (replaced)
At most MAX_CALLS_PER_RUN (6) calls per run, in that order of priority; the rest wait for
the next run.
A feed is due when its last attempt (dbo.Ontario511Feed) is older than its interval, so a
failing feed is retried on its normal schedule, not every run.

Events and road conditions: the whole feed is written to the staging tables and the
procedure compares it with what is stored (new / changed / cleared, history rows). The
polylines are decoded here (Google polyline algorithm, one string or a list of strings),
filled in so points are no more than POINT_SPACING_KM apart (events, 1 km) /
ROAD_POINT_SPACING_KM (2 km), and sent only for new items and ones whose geometry changed.
An event with no polyline gets its point and secondary point. A feed that comes back empty,
or with under 30% of what is active, is not applied (WARNING), so an API hiccup never
clears everything.

Task logging (Task 28, shared Task tables, as TaskUser):
    every run      TaskHeader status (OK / WARNING / FAILED) with what was loaded; warnings and
                   errors go to TaskExecutionLog.
    once a day     (first run after midnight) Start Task, a summary of yesterday, the purge of
                   history older than PURGE_YEARS (3), End Task.
The developer key is never logged (it is masked in any error text).

Requires: Python 3.9+, pip install requests pymssql
Configuration: environment variables, normally from /etc/on511/env (see env.example).
"""

import datetime
import hashlib
import math
import os
import socket
import sys
import time

import pymssql
import requests

try:
    from zoneinfo import ZoneInfo
    LOCAL_TZ = ZoneInfo(os.environ.get("LOCAL_TZ", "America/Toronto"))
except Exception:                      # Python < 3.9 or no tz data: the server's own time zone
    LOCAL_TZ = None

KEY = os.environ.get("ON511_KEY", "")
BASE = os.environ.get("ON511_BASE", "https://511on.ca").rstrip("/")
LANG = os.environ.get("ON511_LANG", "en")
SQL_SERVER = os.environ.get("SQL_SERVER", "CnySQL1")
SQL_PORT = int(os.environ.get("SQL_PORT", "1433"))
SQL_DATABASE = os.environ.get("SQL_DATABASE", "DBA")
SQL_USER = os.environ.get("SQL_USER", "import_svc")
SQL_PASSWORD = os.environ.get("SQL_PASSWORD", "")
TASK_SQL_USER = os.environ.get("TASK_SQL_USER", "TaskUser")
TASK_SQL_PASSWORD = os.environ.get("TASK_SQL_PASSWORD", "")
TASK_NUMBER = int(os.environ.get("TASK_NUMBER", "28"))
EVENTS_EVERY_MIN = float(os.environ.get("EVENTS_EVERY_MIN", "5"))
ROADS_EVERY_MIN = float(os.environ.get("ROADS_EVERY_MIN", "10"))
SEASONAL_EVERY_HOURS = float(os.environ.get("SEASONAL_EVERY_HOURS", "24"))
STATIONS_EVERY_DAYS = float(os.environ.get("STATIONS_EVERY_DAYS", "7"))
ALERTS_EVERY_MIN = float(os.environ.get("ALERTS_EVERY_MIN", "10"))
CONSTRUCTION_EVERY_MIN = float(os.environ.get("CONSTRUCTION_EVERY_MIN", "60"))
CAMERAS_EVERY_HOURS = float(os.environ.get("CAMERAS_EVERY_HOURS", "24"))
MAX_CALLS_PER_RUN = int(os.environ.get("MAX_CALLS_PER_RUN", "6"))
POINT_SPACING_KM = float(os.environ.get("POINT_SPACING_KM", "1"))
ROAD_POINT_SPACING_KM = float(os.environ.get("ROAD_POINT_SPACING_KM", "2"))
CALL_PAUSE_SEC = float(os.environ.get("CALL_PAUSE_SEC", "7"))
PURGE_YEARS = int(os.environ.get("PURGE_YEARS", "3"))
HTTP_TIMEOUT = float(os.environ.get("HTTP_TIMEOUT_SEC", "60"))

HOST = socket.gethostname()
FEEDS = [
    # name, path, interval in minutes
    # in priority order: a run makes at most MAX_CALLS_PER_RUN calls; the rest wait for the next run
    ("event", "/api/v2/get/event", EVENTS_EVERY_MIN),
    ("roadconditions", "/api/v3/get/roadconditions", ROADS_EVERY_MIN),
    ("alerts", "/api/v2/get/alerts", ALERTS_EVERY_MIN),
    ("constructionprojects", "/api/v2/get/constructionprojects", CONSTRUCTION_EVERY_MIN),
    ("seasonalloads", "/api/v2/get/seasonalloadapi", SEASONAL_EVERY_HOURS * 60),
    ("cameras", "/api/v2/get/cameras", CAMERAS_EVERY_HOURS * 60),
    ("inspectionstations", "/api/v2/get/inspectionstations", STATIONS_EVERY_DAYS * 1440),
    ("truckrestareas", "/api/v2/get/truckrestareas", STATIONS_EVERY_DAYS * 1440),
    ("servicecentres", "/api/v2/get/servicecentres", STATIONS_EVERY_DAYS * 1440),
]

WARNINGS = []
ERRORS = []
DONE = []


def mask(text):
    t = str(text)
    if KEY:
        t = t.replace(KEY, "***")
    return t


# ---------------------------------------------------------------------------
# Task logging (TaskUser). A logging failure never stops the load.
# ---------------------------------------------------------------------------
_task_conn = None


def task_conn():
    global _task_conn
    if _task_conn is None:
        _task_conn = pymssql.connect(server=SQL_SERVER, port=SQL_PORT, user=TASK_SQL_USER, password=TASK_SQL_PASSWORD,
                                     database=SQL_DATABASE, login_timeout=15, autocommit=True)
    return _task_conn


def task_exec(sql, params):
    try:
        task_conn().cursor().execute(sql, params)
    except Exception as e:
        print("Task logging failed: %s" % mask(e), file=sys.stderr)


def log(level, message):
    message = mask(message)
    print("%s %s" % (level, message), flush=True)
    if level == "WARNING":
        WARNINGS.append(message)
    elif level == "ERROR":
        ERRORS.append(message)
    if level != "INFO" or message.startswith("Daily"):
        task_exec("EXEC dbo.InsertTaskExecutionLog %s, %s, %s, %s, %s", (TASK_NUMBER, HOST, "", level, message[:4000]))


def task_detail(step, duration):
    task_exec("EXEC dbo.InsertTaskDetailRecord %s, %s, %s, %s, %s, %s", (TASK_NUMBER, HOST, "", step, duration, "Ontario511Loader"))


def task_header(status, message):
    task_exec("EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = %s, @Status = %s, @Message = %s, @FileName = NULL, "
              "@FileDate = NULL, @FileCount = NULL, @RunStamp = %s",
              (TASK_NUMBER, status, message[:500], datetime.datetime.now().replace(microsecond=0)))


# ---------------------------------------------------------------------------
# Values
# ---------------------------------------------------------------------------
def text(v, size=None):
    if v is None:
        return None
    if isinstance(v, (list, tuple)):
        v = "; ".join(str(x).strip() for x in v if x is not None and str(x).strip())
    s = str(v).strip()
    if s == "":
        return None
    return s[:size] if size else s


def num(v):
    if v is None or v == "" or isinstance(v, bool):
        return None
    try:
        f = float(str(v).replace(",", "").strip())
    except ValueError:
        return None
    if math.isnan(f) or math.isinf(f):
        return None
    return f


def coord(v, lo, hi):
    f = num(v)
    if f is None or f < lo or f > hi or f == 0:
        return None
    return round(f, 6)


def flag(v):
    if v is None:
        return None
    if isinstance(v, bool):
        return 1 if v else 0
    s = str(v).strip().lower()
    if s in ("true", "1", "yes", "y"):
        return 1
    if s in ("false", "0", "no", "n"):
        return 0
    return None


def unix_time(v):
    """Unix seconds (or milliseconds) -> (local naive datetime, int)."""
    f = num(v)
    if f is None or f <= 0:
        return None, None
    if f > 1e11:                        # milliseconds
        f = f / 1000.0
    u = int(f)
    if LOCAL_TZ is not None:
        dt = datetime.datetime.fromtimestamp(u, LOCAL_TZ).replace(tzinfo=None)
    else:
        dt = datetime.datetime.fromtimestamp(u)
    return dt, u


def parse_date(v):
    s = text(v)
    if not s:
        return None
    for cand, fmt in ((s[:10], "%Y-%m-%d"), (s[:10], "%Y/%m/%d"), (s, "%m/%d/%Y"), (s, "%B %d, %Y"), (s, "%b %d, %Y"),
                      (s, "%d %B %Y"), (s, "%d %b %Y")):
        try:
            return datetime.datetime.strptime(cand, fmt).date()
        except ValueError:
            continue
    return None


def getf(d, *names):
    """Field by any of the names, ignoring case."""
    if not isinstance(d, dict):
        return None
    for n in names:
        if n in d:
            return d[n]
    low = {str(k).lower(): v for k, v in d.items()}
    for n in names:
        if n.lower() in low:
            return low[n.lower()]
    return None


def restrictions(v):
    """Restrictions as an object {Width, Height, Length, Weight, Speed}, a list of such objects,
    or a list of {Name/Type, Value} pairs -> dict of floats."""
    out = {"width": None, "height": None, "length": None, "weight": None, "speed": None}
    items = v if isinstance(v, list) else [v]
    for it in items:
        if not isinstance(it, dict):
            continue
        name = getf(it, "Name", "Type", "RestrictionType")
        if name is not None and getf(it, "Value", "Amount") is not None:
            k = str(name).strip().lower()
            for key in out:
                if key in k and out[key] is None:
                    out[key] = num(getf(it, "Value", "Amount"))
            continue
        for key in out:
            val = getf(it, key)
            if val is not None and out[key] is None:
                out[key] = num(val)
    return out


# ---------------------------------------------------------------------------
# Geometry
# ---------------------------------------------------------------------------
def decode_polyline(s):
    """Google encoded polyline -> [(lat, lon), ...]. Stops quietly at a broken tail."""
    pts = []
    i, lat, lon, n = 0, 0, 0, len(s)
    while i < n:
        vals = []
        for _ in range(2):
            shift, result = 0, 0
            while True:
                if i >= n:
                    return pts
                b = ord(s[i]) - 63
                i += 1
                if b < 0:
                    return pts
                result |= (b & 0x1F) << shift
                shift += 5
                if b < 0x20:
                    break
            vals.append(~(result >> 1) if result & 1 else result >> 1)
        lat += vals[0]
        lon += vals[1]
        pts.append((lat / 1e5, lon / 1e5))
    return pts


def polyline_parts(v):
    if v is None:
        return []
    if isinstance(v, str):
        return [v] if v.strip() else []
    if isinstance(v, (list, tuple)):
        out = []
        for x in v:
            out.extend(polyline_parts(x))
        return out
    return []


def km_between(a, b):
    lat0 = math.radians((a[0] + b[0]) / 2)
    return 111.2 * math.hypot(b[0] - a[0], (b[1] - a[1]) * math.cos(lat0))


def densify(line, spacing):
    if spacing <= 0 or len(line) < 2:
        return list(line)
    out = [line[0]]
    for a, b in zip(line, line[1:]):
        d = km_between(a, b)
        steps = int(d // spacing)
        for k in range(1, steps + 1):
            f = k / (steps + 1.0)
            out.append((a[0] + (b[0] - a[0]) * f, a[1] + (b[1] - a[1]) * f))
        out.append(b)
    return out


def geometry(parts, extra_points, spacing):
    """-> (points [(lat, lon)], hash, bbox or None). Points outside Ontario-ish bounds are dropped."""
    pts = []
    for p in parts:
        line = [q for q in decode_polyline(p) if 40 <= q[0] <= 60 and -100 <= q[1] <= -70]
        pts.extend(densify(line, spacing))
    if not pts:
        pts = [q for q in extra_points if q[0] is not None and q[1] is not None]
    pts = [(round(a, 6), round(b, 6)) for a, b in pts]
    # drop consecutive duplicates
    clean = []
    for q in pts:
        if not clean or clean[-1] != q:
            clean.append(q)
    allpts = clean + [q for q in extra_points if q[0] is not None and q[1] is not None]
    h = hashlib.sha1(("|".join(parts) + "#" + ";".join("%s,%s" % q for q in extra_points) + "#%s" % spacing)
                     .encode("utf-8")).hexdigest()
    if not allpts:
        return clean, h, None
    bbox = (min(q[0] for q in allpts), max(q[0] for q in allpts), min(q[1] for q in allpts), max(q[1] for q in allpts))
    return clean, h, bbox


# ---------------------------------------------------------------------------
# Feed rows
# ---------------------------------------------------------------------------
def event_row(e):
    eid = num(getf(e, "ID", "Id"))
    if eid is None:
        return None
    lat = coord(getf(e, "Latitude"), -90, 90)
    lon = coord(getf(e, "Longitude"), -180, 180)
    lat2 = coord(getf(e, "LatitudeSecondary"), -90, 90)
    lon2 = coord(getf(e, "LongitudeSecondary"), -180, 180)
    parts = polyline_parts(getf(e, "EncodedPolyline"))
    extra = [(lat, lon)] + ([(lat2, lon2)] if lat2 is not None and lon2 is not None else [])
    pts, h, bbox = geometry(parts, extra, POINT_SPACING_KM)
    rep, _ = unix_time(getf(e, "Reported"))
    upd, updu = unix_time(getf(e, "LastUpdated"))
    start, _ = unix_time(getf(e, "StartDate"))
    end, _ = unix_time(getf(e, "PlannedEndDate"))
    r = restrictions(getf(e, "Restrictions"))
    row = (
        int(eid), text(getf(e, "SourceId"), 100), text(getf(e, "Organization"), 100), text(getf(e, "RoadwayName"), 200),
        text(getf(e, "DirectionOfTravel"), 50), text(getf(e, "Description")), rep, upd, updu, start, end,
        text(getf(e, "LanesAffected"), 400), lat, lon, lat2, lon2, text(getf(e, "EventType"), 50),
        text(getf(e, "EventSubType"), 200), flag(getf(e, "IsFullClosure")), text(getf(e, "Severity"), 50),
        text(getf(e, "Comment")), "|".join(parts) or None, h, r["width"], r["height"], r["length"], r["weight"], r["speed"],
        text(getf(e, "Recurrence")), text(getf(e, "RecurrenceSchedules")), text(getf(e, "LinkId"), 100),
        text(getf(e, "Impact"), 400),
        bbox[0] if bbox else None, bbox[1] if bbox else None, bbox[2] if bbox else None, bbox[3] if bbox else None, len(pts),
    )
    return row, pts, h


EVENT_COLS = ("EventID, SourceId, Organization, RoadwayName, DirectionOfTravel, Description, ReportedAt, LastUpdatedAt, "
              "LastUpdatedUnix, StartAt, PlannedEndAt, LanesAffected, Latitude, Longitude, LatitudeSecondary, LongitudeSecondary, "
              "EventType, EventSubType, IsFullClosure, Severity, Comment, EncodedPolyline, PolylineHash, RestrWidthFt, "
              "RestrHeightFt, RestrLengthFt, RestrWeightTons, RestrSpeedMph, Recurrence, RecurrenceSchedules, LinkId, Impact, "
              "MinLat, MaxLat, MinLon, MaxLon, PointCount")


def construction_row(e):
    pid = num(getf(e, "ID", "Id"))
    if pid is None:
        return None
    lat = coord(getf(e, "Latitude"), -90, 90)
    lon = coord(getf(e, "Longitude"), -180, 180)
    lat2 = coord(getf(e, "LatitudeSecondary"), -90, 90)
    lon2 = coord(getf(e, "LongitudeSecondary"), -180, 180)
    parts = polyline_parts(getf(e, "EncodedPolyline"))
    extra = [(lat, lon)] + ([(lat2, lon2)] if lat2 is not None and lon2 is not None else [])
    pts, h, bbox = geometry(parts, extra, POINT_SPACING_KM)
    rep_, _ = unix_time(getf(e, "Reported"))
    upd, updu = unix_time(getf(e, "LastUpdated"))
    start, _ = unix_time(getf(e, "StartDate"))
    end, _ = unix_time(getf(e, "PlannedEndDate"))
    row = (
        int(pid), text(getf(e, "SourceId"), 100), text(getf(e, "Organization"), 100), text(getf(e, "RoadwayName"), 200),
        text(getf(e, "DirectionOfTravel"), 50), text(getf(e, "Description")), rep_, upd, updu, start, end,
        text(getf(e, "LanesAffected"), 400), lat, lon, lat2, lon2, text(getf(e, "EventType"), 50),
        flag(getf(e, "IsFullClosure")), text(getf(e, "Comment")), "|".join(parts) or None, h,
        text(getf(e, "Recurrence")), text(getf(e, "RecurrenceSchedules")), text(getf(e, "LinkId"), 100),
        bbox[0] if bbox else None, bbox[1] if bbox else None, bbox[2] if bbox else None, bbox[3] if bbox else None, len(pts),
    )
    return row, pts, h


CONSTRUCTION_COLS = ("ProjectID, SourceId, Organization, RoadwayName, DirectionOfTravel, Description, ReportedAt, "
                     "LastUpdatedAt, LastUpdatedUnix, StartAt, PlannedEndAt, LanesAffected, Latitude, Longitude, "
                     "LatitudeSecondary, LongitudeSecondary, EventType, IsFullClosure, Comment, EncodedPolyline, PolylineHash, "
                     "Recurrence, RecurrenceSchedules, LinkId, MinLat, MaxLat, MinLon, MaxLon, PointCount")


def road_row(c):
    road = text(getf(c, "RoadwayName"), 50)
    loc = text(getf(c, "LocationDescription"), 300)
    if not road and not loc:
        return None
    road = road or "?"
    loc = loc or "?"
    parts = polyline_parts(getf(c, "EncodedPolyline"))
    pts, h, bbox = geometry(parts, [], ROAD_POINT_SPACING_KM)
    upd, updu = unix_time(getf(c, "LastUpdated"))
    row = (road, loc, text(getf(c, "Region"), 50), text(getf(c, "Condition"), 1000), text(getf(c, "Visibility"), 100),
           text(getf(c, "Drifting"), 50), "|".join(parts) or None, h, upd, updu,
           bbox[0] if bbox else None, bbox[1] if bbox else None, bbox[2] if bbox else None, bbox[3] if bbox else None, len(pts))
    return row, pts, h


ROAD_COLS = ("RoadwayName, LocationDescription, Region, Condition, Visibility, Drifting, EncodedPolyline, PolylineHash, "
             "LastUpdatedAt, LastUpdatedUnix, MinLat, MaxLat, MinLon, MaxLon, PointCount")


# ---------------------------------------------------------------------------
# SQL helpers
# ---------------------------------------------------------------------------
def insert_rows(cur, table, cols, rows, max_params=2000):
    """Multi-row INSERT ... VALUES (...), (...) in batches (under SQL Server's 2,100-parameter limit)."""
    if not rows:
        return
    ncol = len(cols.split(","))
    per = max(1, min(900, max_params // ncol))
    for i in range(0, len(rows), per):
        chunk = rows[i:i + per]
        values = ", ".join(["(" + ", ".join(["%s"] * ncol) + ")"] * len(chunk))
        params = tuple(v for r in chunk for v in r)
        cur.execute("INSERT INTO %s (%s) VALUES %s" % (table, cols, values), params)


def feed_status(conn, feed, status, rows, message, every):
    try:
        cur = conn.cursor()
        cur.execute("EXEC dbo.usp_Ontario511FeedStatus %s, %s, %s, %s, %s", (feed, status, rows, mask(message)[:1000], int(every)))
        conn.commit()
    except Exception as e:
        log("WARNING", "Could not record the %s feed status: %s" % (feed, e))


def due_feeds(conn):
    cur = conn.cursor()
    cur.execute("SELECT Feed, LastAttemptAt FROM dbo.Ontario511Feed")
    last = dict(cur.fetchall())
    now = datetime.datetime.now()
    out = []
    for name, path, every in FEEDS:
        t = last.get(name)
        if t is None or (now - t).total_seconds() >= every * 60 - 45:
            out.append((name, path, every))
    return out[:MAX_CALLS_PER_RUN]


def fetch(path):
    r = requests.get(BASE + path, params={"key": KEY, "format": "json", "lang": LANG}, timeout=HTTP_TIMEOUT,
                     headers={"Accept": "application/json", "User-Agent": "CooneyOn511Loader/1.0"})
    if r.status_code == 429:
        raise RuntimeError("HTTP 429: over the 511 rate limit (10 calls / 60 s)")
    if r.status_code in (401, 403):
        raise RuntimeError("HTTP %d: the developer key was refused" % r.status_code)
    r.raise_for_status()
    data = r.json()
    if isinstance(data, dict):            # some endpoints wrap the list
        for v in data.values():
            if isinstance(v, list):
                return v
        return [data]
    return data if isinstance(data, list) else []


def active_count(cur, table):
    cur.execute("SELECT COUNT(*) FROM dbo.%s WHERE ClearedAt IS NULL" % table)
    return cur.fetchone()[0]


# ---------------------------------------------------------------------------
# Loads
# ---------------------------------------------------------------------------
def load_events(conn, data):
    rows, points, seen, bad = [], {}, set(), 0
    for e in data:
        try:
            res = event_row(e)
        except Exception:
            res = None
        if res is None:
            bad += 1
            continue
        row, pts, h = res
        if row[0] in seen:
            continue
        seen.add(row[0])
        rows.append(row)
        points[row[0]] = (pts, h)
    cur = conn.cursor()
    active = active_count(cur, "Ontario511Event")
    if not rows:
        return "WARNING", 0, "the event feed returned no events; nothing changed"
    if active > 50 and len(rows) < active * 0.3:
        return "WARNING", len(rows), ("the event feed returned %d events against %d active; not applied (feed problem?)"
                                      % (len(rows), active))
    cur.execute("SELECT EventID, PolylineHash, PointCount FROM dbo.Ontario511Event")
    stored = {r[0]: (r[1], r[2]) for r in cur.fetchall()}
    pt_rows = []
    for eid, (pts, h) in points.items():
        old = stored.get(eid)
        if old is None or old[0] != h or not old[1]:
            pt_rows.extend((eid, i + 1, p[0], p[1]) for i, p in enumerate(pts))
    cur.execute("DELETE FROM dbo.Ontario511EventStage; DELETE FROM dbo.Ontario511EventPointStage;")
    insert_rows(cur, "dbo.Ontario511EventStage", EVENT_COLS, rows)
    insert_rows(cur, "dbo.Ontario511EventPointStage", "EventID, Seq, Latitude, Longitude", pt_rows)
    cur.execute("EXEC dbo.usp_Ontario511ApplyEvents")
    r = cur.fetchone()
    cur.execute("DELETE FROM dbo.Ontario511EventStage; DELETE FROM dbo.Ontario511EventPointStage;")
    conn.commit()
    msg = "events: %d in feed, %d new, %d updated, %d cleared, %d back, %d re-shaped" % (r[4], r[0], r[1], r[3], r[2], r[5])
    status = "OK"
    if bad:
        status = "WARNING"
        msg += "; %d without an ID skipped" % bad
    return status, len(rows), msg


def load_roads(conn, data):
    rows, points, dupes, bad = {}, {}, 0, 0
    for c in data:
        try:
            res = road_row(c)
        except Exception:
            res = None
        if res is None:
            bad += 1
            continue
        row, pts, h = res
        key = (row[0], row[1])
        if key in rows:
            dupes += 1
            if (row[9] or 0) <= (rows[key][9] or 0):
                continue
        rows[key] = row
        points[key] = (pts, h)
    cur = conn.cursor()
    active = active_count(cur, "Ontario511RoadCondition")
    if not rows:
        return "WARNING", 0, "the road conditions feed returned nothing; nothing changed"
    if active > 50 and len(rows) < active * 0.3:
        return "WARNING", len(rows), ("the road conditions feed returned %d segments against %d active; not applied"
                                      % (len(rows), active))
    cur.execute("SELECT RoadwayName, LocationDescription, PolylineHash, PointCount FROM dbo.Ontario511RoadCondition")
    stored = {(r[0], r[1]): (r[2], r[3]) for r in cur.fetchall()}
    pt_rows = []
    for key, (pts, h) in points.items():
        old = stored.get(key)
        if old is None or old[0] != h or not old[1]:
            pt_rows.extend((key[0], key[1], i + 1, p[0], p[1]) for i, p in enumerate(pts))
    cur.execute("DELETE FROM dbo.Ontario511RoadConditionStage; DELETE FROM dbo.Ontario511RoadConditionPointStage;")
    insert_rows(cur, "dbo.Ontario511RoadConditionStage", ROAD_COLS, list(rows.values()))
    insert_rows(cur, "dbo.Ontario511RoadConditionPointStage", "RoadwayName, LocationDescription, Seq, Latitude, Longitude", pt_rows)
    cur.execute("EXEC dbo.usp_Ontario511ApplyRoadConditions")
    r = cur.fetchone()
    cur.execute("DELETE FROM dbo.Ontario511RoadConditionStage; DELETE FROM dbo.Ontario511RoadConditionPointStage;")
    conn.commit()
    msg = "road conditions: %d segments, %d new, %d changed, %d cleared, %d back" % (r[4], r[0], r[1], r[3], r[2])
    status = "OK"
    if dupes or bad:
        status = "WARNING" if bad else "OK"
        msg += "; %d duplicate segment(s) (latest kept), %d unreadable" % (dupes, bad)
    return status, len(rows), msg


def replace_table(conn, table, cols, rows):
    cur = conn.cursor()
    cur.execute("DELETE FROM dbo.%s" % table)
    insert_rows(cur, "dbo." + table, cols, rows)
    conn.commit()


def load_seasonal(conn, data):
    now = datetime.datetime.now().replace(microsecond=0)
    rows = [(text(getf(s, "SegmentName"), 200), text(getf(s, "RouteDescription"), 1000), text(getf(s, "Status"), 100),
             parse_date(getf(s, "Date")), text(getf(s, "Date"), 50), coord(getf(s, "Latitude"), -90, 90),
             coord(getf(s, "Longitude"), -180, 180), now) for s in data if isinstance(s, dict)]
    if not rows:
        return "WARNING", 0, "seasonal loads: the feed returned nothing; previous list kept"
    replace_table(conn, "Ontario511SeasonalLoad",
                  "SegmentName, RouteDescription, Status, StatusDate, StatusDateText, Latitude, Longitude, LoadedAt", rows)
    return "OK", len(rows), "seasonal loads: %d segment(s)" % len(rows)


def load_stations(conn, data):
    now = datetime.datetime.now().replace(microsecond=0)
    rows, seen = [], set()
    for s in data:
        sid = num(getf(s, "Id", "ID"))
        if sid is None or int(sid) in seen:
            continue
        seen.add(int(sid))
        rows.append((int(sid), text(getf(s, "Name"), 200), text(getf(s, "Highway"), 100), text(getf(s, "Direction"), 50),
                     text(getf(s, "Location"), 400), text(getf(s, "ContactInformation"), 400), text(getf(s, "Region"), 50),
                     coord(getf(s, "Latitude"), -90, 90), coord(getf(s, "Longitude"), -180, 180), now))
    if not rows:
        return "WARNING", 0, "inspection stations: the feed returned nothing; previous list kept"
    replace_table(conn, "Ontario511InspectionStation",
                  "StationID, Name, Highway, Direction, Location, ContactInformation, Region, Latitude, Longitude, LoadedAt", rows)
    return "OK", len(rows), "inspection stations: %d" % len(rows)


def load_restareas(conn, data):
    now = datetime.datetime.now().replace(microsecond=0)
    rows = [(text(getf(s, "Name"), 200), text(getf(s, "Roadway"), 100), text(getf(s, "Direction"), 50),
             text(getf(s, "Location"), 400), text(getf(s, "Type"), 100), text(getf(s, "Status"), 100),
             text(getf(s, "Open"), 200), text(getf(s, "TruckParking"), 50), text(getf(s, "Lavatory"), 50),
             text(getf(s, "Accessible"), 50), text(getf(s, "FoodServices"), 50), text(getf(s, "Fuel"), 50),
             text(getf(s, "Region"), 50), text(getf(s, "Comments"), 1000), coord(getf(s, "Latitude"), -90, 90),
             coord(getf(s, "Longitude"), -180, 180), now) for s in data if isinstance(s, dict)]
    if not rows:
        return "WARNING", 0, "truck rest areas: the feed returned nothing; previous list kept"
    replace_table(conn, "Ontario511TruckRestArea",
                  "Name, Roadway, Direction, Location, Type, Status, OpenHours, TruckParking, Lavatory, Accessible, "
                  "FoodServices, Fuel, Region, Comments, Latitude, Longitude, LoadedAt", rows)
    return "OK", len(rows), "truck rest areas: %d" % len(rows)


def load_alerts(conn, data):
    rows, seen = [], set()
    for a in data:
        aid = num(getf(a, "Id", "ID"))
        if aid is None or int(aid) in seen:
            continue
        seen.add(int(aid))
        start, _ = unix_time(getf(a, "StartTime"))
        end, _ = unix_time(getf(a, "EndTime"))
        upd, updu = unix_time(getf(a, "LastUpdated"))
        regions = getf(a, "Regions")
        if isinstance(regions, list):
            regions = ", ".join(str(getf(r, "Region", "Name") if isinstance(r, dict) else r).strip() for r in regions if r)
        rows.append((int(aid), text(getf(a, "Message")), text(getf(a, "Notes")), start, end, upd, updu, text(regions, 200),
                     flag(getf(a, "HighImportance")), flag(getf(a, "SendNotification"))))
    # an empty list is normal (no alerts): it clears the active ones
    cur = conn.cursor()
    cur.execute("DELETE FROM dbo.Ontario511AlertStage")
    insert_rows(cur, "dbo.Ontario511AlertStage", "AlertID, Message, Notes, StartAt, EndAt, LastUpdatedAt, LastUpdatedUnix, "
                "Regions, HighImportance, SendNotification", rows)
    cur.execute("EXEC dbo.usp_Ontario511ApplyAlerts")
    r = cur.fetchone()
    cur.execute("DELETE FROM dbo.Ontario511AlertStage")
    conn.commit()
    return "OK", len(rows), "alerts: %d in feed, %d new, %d updated, %d cleared" % (r[3], r[0], r[1], r[2])


def load_construction(conn, data):
    rows, points, seen, bad = [], {}, set(), 0
    for e in data:
        try:
            res = construction_row(e)
        except Exception:
            res = None
        if res is None:
            bad += 1
            continue
        row, pts, h = res
        if row[0] in seen:
            continue
        seen.add(row[0])
        rows.append(row)
        points[row[0]] = (pts, h)
    cur = conn.cursor()
    active = active_count(cur, "Ontario511Construction")
    if not rows:
        return "WARNING", 0, "the construction projects feed returned nothing; nothing changed"
    if active > 30 and len(rows) < active * 0.3:
        return "WARNING", len(rows), ("the construction feed returned %d projects against %d active; not applied"
                                      % (len(rows), active))
    cur.execute("SELECT ProjectID, PolylineHash, PointCount FROM dbo.Ontario511Construction")
    stored = {r[0]: (r[1], r[2]) for r in cur.fetchall()}
    pt_rows = []
    for pid, (pts, h) in points.items():
        old = stored.get(pid)
        if old is None or old[0] != h or not old[1]:
            pt_rows.extend((pid, i + 1, p[0], p[1]) for i, p in enumerate(pts))
    cur.execute("DELETE FROM dbo.Ontario511ConstructionStage; DELETE FROM dbo.Ontario511ConstructionPointStage;")
    insert_rows(cur, "dbo.Ontario511ConstructionStage", CONSTRUCTION_COLS, rows)
    insert_rows(cur, "dbo.Ontario511ConstructionPointStage", "ProjectID, Seq, Latitude, Longitude", pt_rows)
    cur.execute("EXEC dbo.usp_Ontario511ApplyConstruction")
    r = cur.fetchone()
    cur.execute("DELETE FROM dbo.Ontario511ConstructionStage; DELETE FROM dbo.Ontario511ConstructionPointStage;")
    conn.commit()
    msg = "construction: %d in feed, %d new, %d updated, %d cleared, %d re-shaped" % (r[3], r[0], r[1], r[2], r[4])
    if bad:
        return "WARNING", len(rows), msg + "; %d without an ID skipped" % bad
    return "OK", len(rows), msg


def load_cameras(conn, data):
    now = datetime.datetime.now().replace(microsecond=0)
    cams, views, seen = [], [], set()
    for c in data:
        cid = num(getf(c, "Id", "ID"))
        if cid is None or int(cid) in seen:
            continue
        cid = int(cid)
        seen.add(cid)
        so = num(getf(c, "SortOrder"))
        cams.append((cid, text(getf(c, "Source"), 100), text(getf(c, "SourceId"), 100), text(getf(c, "Roadway"), 200),
                     text(getf(c, "Direction"), 50), text(getf(c, "Location"), 400), int(so) if so is not None else None,
                     coord(getf(c, "Latitude"), -90, 90), coord(getf(c, "Longitude"), -180, 180), now))
        vs = getf(c, "Views")
        vs = vs if isinstance(vs, list) else ([vs] if isinstance(vs, dict) else [])
        vseen = set()
        for n, v in enumerate(vs):
            if not isinstance(v, dict):
                continue
            vid = num(getf(v, "Id", "ID"))
            vid = int(vid) if vid is not None else -(n + 1)
            if vid in vseen:
                continue
            vseen.add(vid)
            views.append((cid, vid, text(getf(v, "Url"), 1000), text(getf(v, "Status"), 50), text(getf(v, "Description"), 400), now))
    if not cams:
        return "WARNING", 0, "cameras: the feed returned nothing; previous list kept"
    cur = conn.cursor()
    cur.execute("DELETE FROM dbo.Ontario511CameraView; DELETE FROM dbo.Ontario511Camera;")
    insert_rows(cur, "dbo.Ontario511Camera", "CameraID, Source, SourceId, Roadway, Direction, Location, SortOrder, Latitude, "
                "Longitude, LoadedAt", cams)
    insert_rows(cur, "dbo.Ontario511CameraView", "CameraID, ViewID, Url, Status, Description, LoadedAt", views)
    conn.commit()
    return "OK", len(cams), "cameras: %d, %d view(s)" % (len(cams), len(views))


def load_servicecentres(conn, data):
    now = datetime.datetime.now().replace(microsecond=0)
    rows, seen = [], set()
    for s in data:
        sid = num(getf(s, "Id", "ID"))
        if sid is None or int(sid) in seen:
            continue
        seen.add(int(sid))
        rows.append((int(sid), text(getf(s, "Name"), 200), text(getf(s, "Title"), 200), text(getf(s, "Roadway"), 100),
                     text(getf(s, "CommercialParking"), 50), text(getf(s, "AccessVia"), 400),
                     text(" ".join(str(getf(s, "FoodServices") or "").split()), 1000),
                     text(" ".join(str(getf(s, "Amenities") or "").split()), 1000), text(getf(s, "FuelProvider"), 400),
                     text(getf(s, "Website"), 400), text(getf(s, "Region"), 50), coord(getf(s, "Latitude"), -90, 90),
                     coord(getf(s, "Longitude"), -180, 180), now))
    if not rows:
        return "WARNING", 0, "service centres: the feed returned nothing; previous list kept"
    replace_table(conn, "Ontario511ServiceCentre",
                  "ServiceCentreID, Name, Title, Roadway, CommercialParking, AccessVia, FoodServices, Amenities, FuelProvider, "
                  "Website, Region, Latitude, Longitude, LoadedAt", rows)
    return "OK", len(rows), "service centres: %d" % len(rows)


LOADERS = {"alerts": load_alerts, "constructionprojects": load_construction, "cameras": load_cameras,
           "servicecentres": load_servicecentres, "event": load_events, "roadconditions": load_roads, "seasonalloads": load_seasonal,
           "inspectionstations": load_stations, "truckrestareas": load_restareas}


# ---------------------------------------------------------------------------
# Daily block: Start / summary / purge / End, on the first run of each day
# ---------------------------------------------------------------------------
def daily(conn):
    cur = conn.cursor()
    cur.execute("SELECT LastSuccessAt FROM dbo.Ontario511Feed WHERE Feed = '_daily'")
    r = cur.fetchone()
    today = datetime.date.today()
    if r and r[0] and r[0].date() >= today:
        return
    t0 = time.time()
    task_detail("Start Task", "0")
    y0 = datetime.datetime.combine(today - datetime.timedelta(days=1), datetime.time())
    y1 = datetime.datetime.combine(today, datetime.time())
    cur.execute("SELECT ChangeType, COUNT(*) FROM dbo.Ontario511EventHistory WHERE RecordedAt >= %s AND RecordedAt < %s "
                "GROUP BY ChangeType", (y0, y1))
    ev = dict(cur.fetchall())
    cur.execute("SELECT ChangeType, COUNT(*) FROM dbo.Ontario511RoadConditionHistory WHERE RecordedAt >= %s AND RecordedAt < %s "
                "GROUP BY ChangeType", (y0, y1))
    rc = dict(cur.fetchall())
    cur.execute("SELECT (SELECT COUNT(*) FROM dbo.Ontario511Event WHERE ClearedAt IS NULL), "
                "(SELECT COUNT(*) FROM dbo.Ontario511RoadCondition WHERE ClearedAt IS NULL)")
    a = cur.fetchone()
    purge = ""
    try:
        cur.execute("EXEC dbo.usp_Ontario511Purge %s", (PURGE_YEARS,))
        p = cur.fetchone()
        conn.commit()
        if p and any(p):
            purge = "; purged (older than %d years): %d events, %d event history, %d segments, %d segment history" % (
                PURGE_YEARS, p[0], p[1], p[2], p[3])
            if len(p) >= 6:
                purge += ", %d alerts, %d construction projects" % (p[4], p[5])
    except Exception as e:
        conn.rollback()
        log("WARNING", "Purge failed: %s" % e)
    log("INFO", "Daily summary %s: events %d new, %d updated, %d cleared (%d in the feed now); road conditions %d changes "
        "(%d segments now)%s" % (y0.date(), ev.get("New", 0), ev.get("Updated", 0), ev.get("Cleared", 0), a[0],
                                 rc.get("Changed", 0), a[1], purge))
    feed_status(conn, "_daily", "OK", None, "daily block", 1440)
    task_detail("End Task", "00:00:%05.2f" % min(59.99, time.time() - t0))


# ---------------------------------------------------------------------------
def main():
    missing = [v for v in ("ON511_KEY", "SQL_PASSWORD", "TASK_SQL_PASSWORD") if not os.environ.get(v)]
    if missing:
        print("Missing settings: %s (see /etc/on511/env)" % ", ".join(missing), file=sys.stderr)
        return 2
    try:
        conn = pymssql.connect(server=SQL_SERVER, port=SQL_PORT, user=SQL_USER, password=SQL_PASSWORD,
                               database=SQL_DATABASE, login_timeout=15)
    except Exception as e:
        log("ERROR", "Cannot connect to %s/%s as %s: %s" % (SQL_SERVER, SQL_DATABASE, SQL_USER, e))
        task_header("FAILED", "Cannot connect to SQL: %s" % mask(e))
        return 1
    try:
        try:
            daily(conn)
        except Exception as e:
            log("WARNING", "Daily block failed: %s" % e)
        feeds = due_feeds(conn)
        first = True
        for name, path, every in feeds:
            if not first:
                time.sleep(CALL_PAUSE_SEC)
            first = False
            try:
                data = fetch(path)
            except Exception as e:
                msg = "%s: download failed: %s" % (name, mask(e))
                log("ERROR" if name in ("event", "roadconditions", "alerts") else "WARNING", msg)
                feed_status(conn, name, "FAILED", None, msg, every)
                if "429" in str(e):
                    break
                continue
            try:
                status, rows, msg = LOADERS[name](conn, data)
            except Exception as e:
                try:
                    conn.rollback()
                except Exception:
                    pass
                msg = "%s: load failed: %s" % (name, mask(e))
                log("ERROR", msg)
                feed_status(conn, name, "FAILED", None, msg, every)
                continue
            if status == "WARNING":
                log("WARNING", msg)
            DONE.append(msg)
            feed_status(conn, name, status, rows, msg, every)
        status = "FAILED" if ERRORS else ("WARNING" if WARNINGS else "OK")
        summary = "; ".join(DONE) if DONE else "nothing due"
        if ERRORS:
            summary = ERRORS[-1] + " | " + summary
        task_header(status, summary)
        print("%s: %s" % (status, summary))
        return 0 if status != "FAILED" else 1
    finally:
        try:
            conn.close()
        except Exception:
            pass
        if _task_conn is not None:
            try:
                _task_conn.close()
            except Exception:
                pass


if __name__ == "__main__":
    sys.exit(main())
