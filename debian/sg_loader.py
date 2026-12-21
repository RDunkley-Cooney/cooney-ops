#!/usr/bin/env python3
"""
sg_loader.py  (Task 29)
SpeedGauge RESTful API (sgapi.speedgauge.net, v1.45) -> CnySQL1 / DBA.dbo.SpeedGauge*

Runs on the Debian LAMP server every hour (systemd timer sg-loader.timer) and exits. Each run
does the jobs that are due (dbo.SpeedGaugeFeed holds the last attempt of each):
    groups          daily    /api/group (+ /api/group/ID for the name)   -> SpeedGaugeGroup
    drivers         daily    /api/customer/ALIAS/driver/list            -> SpeedGaugeDriver
    driver_scores   daily    /api/customer/ALIAS/driver/score (latest)  -> SpeedGaugeDriverScore
    score_history   daily    .../driver/ID/score-history, once per driver (12 months back),
                             at most HISTORY_PER_RUN drivers a run      -> SpeedGaugeDriverScore
    fleet_score     daily    /stats/sgscore/customer/ALIAS              -> SpeedGaugeFleetScore
    reports         every REPORTS_EVERY_HOURS (6): each group's list of scheduled reports; every
                    report not loaded yet (back REPORT_BACKFILL_DAYS, 400) is fetched as CSV, newest
                    first, at most MAX_REPORTS_PER_RUN (100) a run:
                      driver-incident (daily / weekly / monthly) -> SpeedGaugeIncident, one row per
                                       vehicle + time (the reports overlap; each event is stored once)
                      summary          -> SpeedGaugeVehicleSummary (per truck per day / week / month)
                      driver-trend     -> SpeedGaugeDriverTrend (per driver per week / month)
                      anything else    -> SpeedGaugeSummaryRow (column by column)
                    The CSV itself is kept in SpeedGaugeReport.Content (purged after RAW_KEEP_DAYS).
                    Report columns (seen 2026-11-12): driver_id = TMW driver ID, sg_driver_id = SpeedGauge's
                    (bigint), speeds km/h, times US/Eastern; position, heading and time zone from the map link.
SpeedGauge only serves reports it has already generated: the reports a group has are the ones
scheduled on the SpeedGauge account (sg_check.py lists them).

Login: POST /api/login (XML) returns a session cookie (about 24 h). A 403 later means the session
ended: the loader logs in again once and repeats the call. The password is never logged.

Task logging (Task 29, shared Task tables, as TaskUser):
    every run      TaskHeader status (OK / WARNING / FAILED) with what was loaded; warnings and errors
                   go to TaskExecutionLog.
    once a day     (first run after midnight) Start Task, a summary of the day before yesterday (its reports are
                   in by then), the purge, End Task. Reports are also checked at REPORT_HOURS (2026-12-01).

FeedRun (2026-12-02): one dbo.FeedRun row per report loaded (vFeedRun), through the shared module
/opt/cooney-lib/cooney_import.py (COONEY_LIB): rows read / new / already loaded / skipped, the CSV's SHA-256,
and the skipped incident rows in FeedRowException. Without the module the loader runs as before, with a WARNING.

Requires: Python 3.8+, pip install requests pymssql
Configuration: environment variables, normally from /etc/speedgauge/env (see env.example).
"""

import csv
import datetime
import io
import os
import re
import socket
import sys
import time
import xml.etree.ElementTree as ET
from urllib.parse import parse_qs, urlparse
from xml.sax.saxutils import escape

import requests

try:
    import pymssql
except ImportError:          # lets the parsing be tested without the driver
    pymssql = None

# Shared import framework (FeedRun rows, as the PowerShell imports): /opt/cooney-lib, or COONEY_LIB
sys.path.insert(0, os.environ.get("COONEY_LIB", "/opt/cooney-lib"))
try:
    import cooney_import
except ImportError:
    cooney_import = None
RUNS = None                  # cooney_import.FeedRunLog, set in main()

SG_USERNAME = os.environ.get("SG_USERNAME", "")
SG_PASSWORD = os.environ.get("SG_PASSWORD", "")
SG_BASE = os.environ.get("SG_BASE", "https://sgapi.speedgauge.net").rstrip("/")
SG_CUSTOMER = os.environ.get("SG_CUSTOMER", "")          # customer alias (needed for the fleet score)
SQL_SERVER = os.environ.get("SQL_SERVER", "CnySQL1")
SQL_PORT = int(os.environ.get("SQL_PORT", "1433"))
SQL_DATABASE = os.environ.get("SQL_DATABASE", "DBA")
SQL_USER = os.environ.get("SQL_USER", "import_svc")
SQL_PASSWORD = os.environ.get("SQL_PASSWORD", "")
TASK_SQL_USER = os.environ.get("TASK_SQL_USER", "TaskUser")
TASK_SQL_PASSWORD = os.environ.get("TASK_SQL_PASSWORD", "")
TASK_NUMBER = int(os.environ.get("TASK_NUMBER", "29"))
REPORTS_EVERY_HOURS = float(os.environ.get("REPORTS_EVERY_HOURS", "6"))
# 2026-12-01: also check for new reports at these clock hours (SpeedGauge builds yesterday's daily reports early in
# the morning; the 6-hour cycle alone drifted later every day: 07:59, 08:10, 08:20, 08:30 ...)
REPORT_HOURS = [int(h) for h in os.environ.get("REPORT_HOURS", "5,6,7,8,9,10,14,20").replace(" ", "").split(",") if h.isdigit()]
REPORT_BACKFILL_DAYS = int(os.environ.get("REPORT_BACKFILL_DAYS", "400"))
MAX_REPORTS_PER_RUN = int(os.environ.get("MAX_REPORTS_PER_RUN", "100"))
HISTORY_PER_RUN = int(os.environ.get("HISTORY_PER_RUN", "40"))
CALL_PAUSE_SEC = float(os.environ.get("CALL_PAUSE_SEC", "1"))
PURGE_YEARS = int(os.environ.get("PURGE_YEARS", "3"))
RAW_KEEP_DAYS = int(os.environ.get("RAW_KEEP_DAYS", "400"))
HTTP_TIMEOUT = float(os.environ.get("HTTP_TIMEOUT_SEC", "120"))
# report type -> frequencies loaded ("*" = all). The daily, weekly and monthly incident reports repeat the same
# events (stored once); the weekly / monthly ones catch anything a daily report missed (late GPS data).
REPORT_LOAD = {}
for _item in os.environ.get("REPORT_LOAD", "driver-incident:*,incident:*,summary:*,driver-trend:*,driver-summary:*").split(","):
    if ":" in _item:
        _t, _f = _item.split(":", 1)
        REPORT_LOAD[_t.strip().lower()] = set(x.strip().lower() for x in _f.split("|") if x.strip())

HOST = socket.gethostname()
WARNINGS, ERRORS, DONE = [], [], []


def mask(text):
    t = str(text)
    for secret in (SG_PASSWORD, SQL_PASSWORD, TASK_SQL_PASSWORD):
        if secret:
            t = t.replace(secret, "***")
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
    if pymssql is None:
        return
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
    task_exec("EXEC dbo.InsertTaskDetailRecord %s, %s, %s, %s, %s, %s", (TASK_NUMBER, HOST, "", step, duration, "SpeedGaugeLoader"))


def task_header(status, message):
    task_exec("EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = %s, @Status = %s, @Message = %s, @FileName = NULL, "
              "@FileDate = NULL, @FileCount = NULL, @RunStamp = %s",
              (TASK_NUMBER, status, message[:500], datetime.datetime.now().replace(microsecond=0)))


# ---------------------------------------------------------------------------
# API client
# ---------------------------------------------------------------------------
class SGError(Exception):
    pass


class SpeedGauge:
    def __init__(self):
        self.s = requests.Session()
        self.s.headers.update({"User-Agent": "CooneySpeedGaugeLoader/1.0"})
        self.logged_in = False
        self.calls = 0

    def login(self):
        body = ('<?xml version="1.0" encoding="utf-8"?><sg_request><credentials><username>%s</username>'
                '<password>%s</password></credentials></sg_request>') % (escape(SG_USERNAME), escape(SG_PASSWORD))
        self.s.cookies.clear()
        r = self.s.post(SG_BASE + "/api/login", data=body.encode("utf-8"), timeout=HTTP_TIMEOUT,
                        headers={"Content-Type": "text/xml; charset=utf-8"})
        self.calls += 1
        if r.status_code == 403:
            raise SGError("login refused (HTTP 403): check SG_USERNAME / SG_PASSWORD in /etc/speedgauge/env")
        if r.status_code != 200:
            raise SGError("login failed: HTTP %d %s" % (r.status_code, r.text[:200]))
        self.logged_in = True

    def get(self, path):
        """GET -> response text. Logs in first, and once more on a 403 (session ended)."""
        if not self.logged_in:
            self.login()
        for attempt in (1, 2):
            if self.calls:
                time.sleep(CALL_PAUSE_SEC)
            r = self.s.get(SG_BASE + path, timeout=HTTP_TIMEOUT)
            self.calls += 1
            if r.status_code == 403 and attempt == 1:
                self.login()
                continue
            if r.status_code != 200:
                raise SGError("%s: HTTP %d %s" % (path, r.status_code, error_text(r.text)[:300]))
            r.encoding = r.encoding or "utf-8"
            return r.text
        raise SGError("%s: HTTP 403 after logging in again" % path)


def error_text(xml_text):
    m = re.search(r"<description>\s*(.*?)\s*</description>", xml_text or "", re.S)
    return m.group(1) if m else (xml_text or "").strip()


def parse_xml(text, path):
    if "<sg_error" in (text or ""):
        raise SGError("%s: %s" % (path, error_text(text)))
    try:
        return ET.fromstring(text.encode("utf-8") if isinstance(text, str) else text)
    except ET.ParseError as e:
        raise SGError("%s: response is not valid XML (%s)" % (path, e))


def child_text(el, tag):
    c = el.find(tag)
    if c is None or c.text is None:
        return None
    t = c.text.strip()
    return t or None


def to_int(v):
    try:
        return int(round(float(str(v).strip())))
    except (TypeError, ValueError):
        return None


def to_dec(v):
    if v is None:
        return None
    s = re.sub(r"[^0-9.\-]", "", str(v))
    try:
        return round(float(s), 1) if s not in ("", "-", ".") else None
    except ValueError:
        return None


def cut(v, n):
    if v is None:
        return None
    v = str(v).strip()
    return v[:n] if v else None


# ---------------------------------------------------------------------------
# Parsers (no database; tested on the examples in the API guide)
# ---------------------------------------------------------------------------
def cpath(path):
    """/api/driver/... -> /api/customer/ALIAS/driver/... (this login doesn't serve the short driver URLs)."""
    if SG_CUSTOMER and path.startswith("/api/") and not path.startswith("/api/customer/"):
        return "/api/customer/%s/%s" % (SG_CUSTOMER, path[5:])
    return path


def parse_id_list(text, path, tag):
    root = parse_xml(text, path)
    return [e.text.strip() for e in root.iter(tag) if e.text and e.text.strip()]


def parse_driver_list(text):
    root = parse_xml(text, "/api/driver/list")
    out = []
    for d in root.iter("driver"):
        did = to_int(d.get("id"))
        if did is None:
            continue
        out.append((did, cut(child_text(d, "reported_driver_id"), 50), cut(child_text(d, "name"), 200),
                    cut(child_text(d, "license_jurisdiction"), 20), cut(child_text(d, "cdl_license"), 50)))
    return out


def parse_scores(text, path):
    """driver/score, driver/ID/score and score-history -> (DriverID, Period, Score, Pct, Min, P25, Median, P75, Max)."""
    root = parse_xml(text, path)
    out = []
    for s in root.iter("score"):
        did = to_int(child_text(s, "driver_id"))
        period = child_text(s, "period")
        if did is None or not period or not re.match(r"^\d{4}-\d{2}$", period):
            continue
        out.append((did, period, to_int(child_text(s, "value")), to_int(child_text(s, "percentile")),
                    to_int(child_text(s, "customer_min")), to_int(child_text(s, "customer_percent_25")),
                    to_int(child_text(s, "customer_median")), to_int(child_text(s, "customer_percent_75")),
                    to_int(child_text(s, "customer_max"))))
    return out


def parse_fleet_scores(text):
    """/stats/sgscore: tags like <25th> are not valid XML, so this is read with patterns."""
    if "<sg_error" in text:
        raise SGError("fleet score: %s" % error_text(text))
    out = []
    # the fleet's own score is a <score> inside each <score> block: rename it first
    text = re.sub(r"<score>\s*(-?\d+(?:\.\d+)?)\s*</score>", r"<value>\1</value>", text)
    for block in re.findall(r"<score>(.*?)</score>", text, re.S):
        if "<period>" not in block:
            continue
        def tag(name):
            m = re.search(r"<%s>\s*([^<]*?)\s*</%s>" % (re.escape(name), re.escape(name)), block)
            return m.group(1) if m else None
        period = tag("period")
        if not period or not re.match(r"^\d{4}-\d{2}$", period):
            continue
        out.append((period, to_int(tag("value")), to_int(tag("min")), to_int(tag("25th")), to_int(tag("50th")),
                    to_int(tag("75th")), to_int(tag("max"))))
    return out


def parse_report_list(text, path):
    root = parse_xml(text, path)
    out = []
    for r in root.iter("report"):
        d = child_text(r, "date")
        typ = child_text(r, "report_type")
        freq = child_text(r, "report_frequency")
        if not (d and typ and freq):
            continue
        try:
            dt = datetime.datetime.strptime(d[:10], "%Y-%m-%d").date()
        except ValueError:
            continue
        out.append((dt, typ.strip().lower(), freq.strip().lower(), cut(child_text(r, "summary"), 500)))
    return out


def report_csv(text, path):
    """Report content -> (csv text, time zone text). <result> holds the CSV, entities already decoded by the
    XML parser. A stream that broke part way shows ***FAILED STREAM***."""
    if "***FAILED STREAM***" in text:
        raise SGError("%s: the report stream failed part way (***FAILED STREAM***)" % path)
    root = parse_xml(text, path)
    res = root.find("result") if root.tag == "sg_response" else root.find(".//result")
    body = (res.text or "") if res is not None else ""
    parts = re.split(r"(?m)^\s*---\s*$", body, maxsplit=1)
    data = parts[0].strip("\r\n")
    footer = parts[1] if len(parts) > 1 else ""
    tz = None
    m = re.search(r"\d{1,2}:\d{2}\s+([A-Za-z]+(?:/[A-Za-z_\-]+)+|[A-Z]{2,5})\b", footer)
    if m:
        tz = m.group(1)
    return data, tz


TIME_FORMATS = ["%Y-%m-%d %H:%M:%S", "%Y-%m-%d %H:%M", "%Y-%m-%dT%H:%M:%S", "%m/%d/%Y %H:%M:%S", "%m/%d/%Y %H:%M",
                "%m/%d/%Y %I:%M:%S %p", "%m/%d/%Y %I:%M %p", "%Y/%m/%d %H:%M:%S", "%a %b %d %H:%M:%S %Y"]
TIME_ONLY = ["%H:%M:%S", "%H:%M", "%I:%M:%S %p", "%I:%M %p"]
NULLS = ("", "-", "n/a", "na", "none", "null")


def parse_time(v, report_date=None):
    if v is None or str(v).strip().lower() in NULLS:
        return None
    s = re.sub(r"\s+", " ", str(v).strip())
    s = re.sub(r"(?:\s+(?!AM$|PM$)(?:[A-Z]{2,5}|[A-Za-z]+/[A-Za-z_]+)|[+-]\d{2}:?\d{2}|Z)$", "", s)   # trailing zone, not AM / PM
    s = re.sub(r"\.\d+$", "", s)
    for f in TIME_FORMATS:
        try:
            return datetime.datetime.strptime(s, f)
        except ValueError:
            pass
    if report_date:
        for f in TIME_ONLY:
            try:
                return datetime.datetime.combine(report_date, datetime.datetime.strptime(s, f).time())
            except ValueError:
                pass
    return None


def val(v):
    """'-', 'n/a' and blanks -> None; otherwise the stripped text."""
    if v is None:
        return None
    s = str(v).strip()
    return None if s.lower() in NULLS else s


def dec(v, places=1):
    s = val(v)
    if s is None:
        return None
    try:
        return round(float(s.replace(",", "")), places)
    except ValueError:
        return None


def whole(v):
    s = val(v)
    if s is None:
        return None
    try:
        return int(round(float(s.replace(",", ""))))
    except ValueError:
        return None


def csv_rows(data):
    """CSV text -> (header names, list of dicts keyed by the normalised header)."""
    rdr = [r for r in csv.reader(io.StringIO(data)) if any(c.strip() for c in r)]
    if not rdr:
        return [], []
    head = [re.sub(r"[^a-z0-9]+", "_", (h or "").strip().lower()).strip("_") for h in rdr[0]]
    rows = []
    for r in rdr[1:]:
        rows.append({head[i]: r[i] for i in range(min(len(head), len(r)))})
    return head, rows


def map_info(*cells):
    """Map / url cells -> dict(url, lat, lon, heading, unit, tz, location). The link looks like
    https://www.speedgauge.net/m/sgmap?la=45.302265&lo=-77.060509&sn=HWY-41%2C...&os=98km%2Fh(N)&sl=80&tz=US%2FEastern...
    and the map cell wraps it in <a href='...'>LOCATION</a>."""
    out = {"url": None, "lat": None, "lon": None, "heading": None, "unit": None, "tz": None, "location": None}
    for c in cells:
        c = val(c)
        if not c:
            continue
        m = re.search(r"""href=['"]([^'"]+)['"]\s*>([^<]*)<""", c)
        if m:
            url, text = m.group(1), m.group(2).strip()
            out["location"] = out["location"] or (text or None)
        elif c.startswith("http"):
            url = c
        else:
            continue
        out["url"] = out["url"] or url
        q = parse_qs(urlparse(url).query)
        try:
            lat, lon = float(q["la"][0]), float(q["lo"][0])
            if -90 <= lat <= 90 and -180 <= lon <= 180 and (lat or lon):
                out["lat"], out["lon"] = round(lat, 6), round(lon, 6)
        except (KeyError, ValueError, IndexError):
            m2 = re.search(r"(-?\d{1,2}\.\d{3,})\s*(?:,|%2C)\s*(-?\d{1,3}\.\d{3,})", url)
            if m2 and out["lat"] is None:
                out["lat"], out["lon"] = round(float(m2.group(1)), 6), round(float(m2.group(2)), 6)
        os_ = (q.get("os") or [""])[0]                  # "98km/h(N)"
        m3 = re.search(r"(km/h|mph)\s*\(([NSEW]{1,3})\)", os_, re.I)
        if m3:
            out["unit"] = out["unit"] or m3.group(1).lower()
            out["heading"] = out["heading"] or m3.group(2).upper()
        out["tz"] = out["tz"] or ((q.get("tz") or [None])[0])
        if not out["location"] and q.get("sn"):
            out["location"] = q["sn"][0]
    return out


INCIDENT_KNOWN = {"driver_name", "driver", "vehicle", "vehicle_type", "time", "map", "speed_limit", "speed", "speed_type",
                  "speed_cap", "custom_speed_restriction", "driver_id", "sg_driver_id", "url", "location", "difference"}


def parse_incidents(data, report_date):
    """incident / driver-incident CSV -> (rows, skipped, unknown columns, tz from the links)."""
    head, rows_in = csv_rows(data)
    unknown = [h for h in head if h not in INCIDENT_KNOWN]
    rows, skipped, tz = [], 0, None
    for r in rows_in:
        veh = val(r.get("vehicle"))
        t = parse_time(r.get("time"), report_date)
        if not veh or not t:
            skipped += 1
            continue
        mi = map_info(r.get("map"), r.get("url"))
        tz = tz or mi["tz"]
        sgid = whole(r.get("sg_driver_id"))
        rows.append({"vehicle": cut(veh, 50), "time": t.replace(microsecond=0), "vehicle_type": cut(val(r.get("vehicle_type")), 30),
                     "driver": cut(val(r.get("driver_name")) or val(r.get("driver")), 200),
                     "reported_driver_id": cut(val(r.get("driver_id")), 50), "sg_driver_id": sgid if sgid else None,
                     "speed_limit": dec(r.get("speed_limit")), "speed": dec(r.get("speed")), "unit": mi["unit"] or "km/h",
                     "speed_type": cut(val(r.get("speed_type")), 50), "speed_cap": cut(val(r.get("speed_cap")), 50),
                     "custom": cut(val(r.get("custom_speed_restriction")), 50), "heading": mi["heading"],
                     "location": cut(val(r.get("location")) or mi["location"], 200), "lat": mi["lat"], "lon": mi["lon"],
                     "url": cut(mi["url"], 500),
                     "extra": cut("; ".join("%s=%s" % (h, r[h].strip()) for h in unknown if r.get(h, "").strip()), 1000)})
    return rows, skipped, unknown, tz


def parse_vehicle_summary(data):
    """summary CSV -> list of dicts, one per truck ('median' line skipped)."""
    head, rows_in = csv_rows(data)
    out, tz = [], None
    for r in rows_in:
        veh = val(r.get("vehicle"))
        if not veh or veh.lower() in ("median", "average", "total", "mean"):
            continue
        mi = map_info(r.get("incident_location"), r.get("url"))
        tz = tz or mi["tz"]
        out.append({"vehicle": cut(veh, 50), "vehicle_type": cut(val(r.get("vehicle_type")), 30),
                    "pct": dec(r.get("percent_speeding")), "pct_hwy": dec(r.get("percent_speeding_hwy")),
                    "pct_city": dec(r.get("percent_speeding_city")), "max_hwy": dec(r.get("max_speed_hwy")),
                    "max_city": dec(r.get("max_speed_city")), "km": dec(r.get("distance_driven")),
                    "num": whole(r.get("percent_speeding_numerator")), "den": whole(r.get("percent_speeding_denominator")),
                    "inc_city": whole(r.get("incidents_city")), "obs_city": whole(r.get("observations_city")),
                    "inc_hwy": whole(r.get("incidents_highway")), "obs_hwy": whole(r.get("observations_highway")),
                    "worst_time": parse_time(r.get("worst_incident_date")),
                    "worst_loc": cut(val(r.get("location")) or mi["location"], 200),
                    "worst_limit": dec(r.get("speed_limit")), "worst_speed": dec(r.get("speed")),
                    "worst_over": dec(r.get("difference")), "heading": mi["heading"], "lat": mi["lat"], "lon": mi["lon"],
                    "url": cut(mi["url"], 500), "speed_cap": cut(val(r.get("speed_cap")), 50),
                    "custom": cut(val(r.get("custom_speed_restriction")), 50), "vgroup": cut(val(r.get("vehicle_group")), 200)})
    return out, tz


def parse_driver_trend(data):
    """driver-trend CSV -> list of dicts, one per driver ('median' line skipped; "2655-No DriverID" kept as the unit)."""
    head, rows_in = csv_rows(data)
    out, keys = [], set()
    for r in rows_in:
        name = val(r.get("driver_name"))
        if not name or name.lower() in ("median", "average", "total", "mean"):
            continue
        tmw = val(r.get("driver_id"))
        nodrv = None
        m = re.match(r"^\s*(\S+?)\s*-\s*No DriverID\s*$", name, re.I)
        if m:
            nodrv = m.group(1)
            tmw = None
        key = (tmw.upper() if tmw else ("UNIT " + nodrv if nodrv else "NAME " + name))[:60]
        if key in keys:
            continue
        keys.add(key)
        sgid = whole(r.get("sg_driver_id"))
        out.append({"key": key, "name": cut(name, 200), "tmw": cut(tmw.upper(), 50) if tmw else None,
                    "sgid": sgid if sgid else None, "unit": cut(nodrv, 50),
                    "pct": dec(r.get("percent_speeding")), "pct_hwy": dec(r.get("percent_speeding_hwy")),
                    "pct_city": dec(r.get("percent_speeding_city")), "ovr": dec(r.get("average_overspeed"), 2),
                    "ovr_hwy": dec(r.get("average_overspeed_hwy"), 2), "ovr_city": dec(r.get("average_overspeed_city"), 2),
                    "km": dec(r.get("distance_driven")), "inc": whole(r.get("incidents")), "obs": whole(r.get("observations")),
                    "inc_city": whole(r.get("incidents_city")), "obs_city": whole(r.get("observations_city")),
                    "inc_hwy": whole(r.get("incidents_highway")), "obs_hwy": whole(r.get("observations_highway"))})
    return out


def parse_summary(data):
    """Any other report CSV -> list of (RowNo, ColNo, ColumnName, Value)."""
    rdr = [r for r in csv.reader(io.StringIO(data)) if any(c.strip() for c in r)]
    if not rdr:
        return []
    head = [(h.strip() or "col%d" % (i + 1))[:100] for i, h in enumerate(rdr[0])]
    out = []
    for rn, r in enumerate(rdr[1:], 1):
        for cn, v in enumerate(r, 1):
            if v.strip():
                out.append((rn, cn, head[cn - 1] if cn <= len(head) else "col%d" % cn, v.strip()[:400]))
    return out


# ---------------------------------------------------------------------------
# Jobs
# ---------------------------------------------------------------------------
def feed_status(conn, feed, status, rows, message, every_min):
    cur = conn.cursor()
    now = datetime.datetime.now().replace(microsecond=0)
    cur.execute("""
IF EXISTS (SELECT 1 FROM dbo.SpeedGaugeFeed WHERE Feed = %s)
    UPDATE dbo.SpeedGaugeFeed SET ExpectedEveryMin = %s, LastAttemptAt = %s,
        LastSuccessAt = CASE WHEN %s <> 'FAILED' THEN %s ELSE LastSuccessAt END,
        LastRows = %s, LastStatus = %s, LastMessage = %s WHERE Feed = %s
ELSE
    INSERT INTO dbo.SpeedGaugeFeed (Feed, ExpectedEveryMin, LastAttemptAt, LastSuccessAt, LastRows, LastStatus, LastMessage)
    VALUES (%s, %s, %s, CASE WHEN %s <> 'FAILED' THEN %s END, %s, %s, %s)""",
                (feed, int(every_min), now, status, now, rows, status, (message or "")[:500], feed,
                 feed, int(every_min), now, status, now, rows, status, (message or "")[:500]))
    conn.commit()


def job_groups(conn, sg):
    ids = parse_id_list(sg.get("/api/group"), "/api/group", "group")
    cur = conn.cursor()
    named = 0
    for gid in ids:
        if not gid.isdigit():
            continue
        name = None
        try:
            root = parse_xml(sg.get("/api/group/%s" % gid), "/api/group/%s" % gid)
            name = root.findtext(".//name")
            named += 1 if name else 0
        except Exception as e:
            log("WARNING", "group %s: settings not read (%s)" % (gid, mask(e)))
        cur.execute("""
IF EXISTS (SELECT 1 FROM dbo.SpeedGaugeGroup WHERE GroupID = %s)
    UPDATE dbo.SpeedGaugeGroup SET Name = COALESCE(%s, Name), LastSeenAt = GETDATE() WHERE GroupID = %s
ELSE INSERT INTO dbo.SpeedGaugeGroup (GroupID, Name) VALUES (%s, %s)""", (int(gid), cut(name, 200), int(gid), int(gid), cut(name, 200)))
    conn.commit()
    if not ids:
        return "WARNING", 0, "groups: none on the account (reports are per group)"
    return "OK", len(ids), "groups: %d" % len(ids)


def job_drivers(conn, sg):
    rows = parse_driver_list(sg.get(cpath("/api/driver/list")))
    cur = conn.cursor()
    for did, rep, name, jur, cdl in rows:
        cur.execute("""
IF EXISTS (SELECT 1 FROM dbo.SpeedGaugeDriver WHERE DriverID = %s)
    UPDATE dbo.SpeedGaugeDriver SET ReportedDriverID = %s, Name = %s, LicenseJurisdiction = %s, CdlLicense = %s,
        LastSeenAt = GETDATE() WHERE DriverID = %s
ELSE INSERT INTO dbo.SpeedGaugeDriver (DriverID, ReportedDriverID, Name, LicenseJurisdiction, CdlLicense)
     VALUES (%s, %s, %s, %s, %s)""", (did, rep, name, jur, cdl, did, did, rep, name, jur, cdl))
    conn.commit()
    if not rows:
        return "WARNING", 0, "drivers: the list came back empty"
    return "OK", len(rows), "drivers: %d" % len(rows)


def save_scores(conn, rows):
    cur = conn.cursor()
    for r in rows:
        cur.execute("""
IF EXISTS (SELECT 1 FROM dbo.SpeedGaugeDriverScore WHERE DriverID = %s AND Period = %s)
    UPDATE dbo.SpeedGaugeDriverScore SET Score = %s, Percentile = %s, FleetMin = %s, FleetP25 = %s, FleetMedian = %s,
        FleetP75 = %s, FleetMax = %s, LoadedAt = GETDATE() WHERE DriverID = %s AND Period = %s
ELSE INSERT INTO dbo.SpeedGaugeDriverScore (DriverID, Period, Score, Percentile, FleetMin, FleetP25, FleetMedian, FleetP75, FleetMax)
     VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)""",
                    (r[0], r[1]) + tuple(r[2:]) + (r[0], r[1]) + tuple(r))
    conn.commit()


def job_driver_scores(conn, sg):
    rows = parse_scores(sg.get(cpath("/api/driver/score")), "/api/driver/score")
    save_scores(conn, rows)
    if not rows:
        return "WARNING", 0, "driver scores: none returned"
    return "OK", len(rows), "driver scores: %d (latest period %s)" % (len(rows), max(r[1] for r in rows))


def job_score_history(conn, sg):
    cur = conn.cursor()
    cur.execute("SELECT TOP (%d) DriverID FROM dbo.SpeedGaugeDriver WHERE HistoryLoadedAt IS NULL ORDER BY DriverID" % HISTORY_PER_RUN)
    ids = [r[0] for r in cur.fetchall()]
    n = 0
    failed = 0
    for did in ids:
        try:
            rows = parse_scores(sg.get(cpath("/api/driver/%d/score-history" % did)), "/api/driver/%d/score-history" % did)
        except SGError as e:
            failed += 1
            if failed <= 3:
                log("WARNING", "score history for driver %d: %s" % (did, mask(e)))
            continue
        save_scores(conn, rows)
        cur.execute("UPDATE dbo.SpeedGaugeDriver SET HistoryLoadedAt = GETDATE() WHERE DriverID = %s", (did,))
        conn.commit()
        n += len(rows)
    cur.execute("SELECT COUNT(*) FROM dbo.SpeedGaugeDriver WHERE HistoryLoadedAt IS NULL")
    left = cur.fetchone()[0]
    return ("WARNING" if failed else "OK"), n, "score history: %d driver(s), %d month(s)%s%s" % (
        len(ids) - failed, n, ", %d failed" % failed if failed else "", ", %d to go" % left if left else "")


def job_fleet_score(conn, sg):
    alias = SG_CUSTOMER
    if not alias:
        try:
            ids = parse_id_list(sg.get("/api/customer"), "/api/customer", "customer")
            alias = ids[0] if len(ids) == 1 else ""
        except SGError:
            alias = ""
    if not alias:
        return "WARNING", 0, "fleet score: set SG_CUSTOMER (the customer alias) in /etc/speedgauge/env"
    rows = parse_fleet_scores(sg.get("/stats/sgscore/customer/%s" % alias))
    cur = conn.cursor()
    for p, sc, mn, p25, p50, p75, mx in rows:
        cur.execute("""
IF EXISTS (SELECT 1 FROM dbo.SpeedGaugeFleetScore WHERE CustomerAlias = %s AND Period = %s)
    UPDATE dbo.SpeedGaugeFleetScore SET Score = %s, CountryMin = %s, CountryP25 = %s, CountryP50 = %s, CountryP75 = %s,
        CountryMax = %s, LoadedAt = GETDATE() WHERE CustomerAlias = %s AND Period = %s
ELSE INSERT INTO dbo.SpeedGaugeFleetScore (CustomerAlias, Period, Score, CountryMin, CountryP25, CountryP50, CountryP75, CountryMax)
     VALUES (%s, %s, %s, %s, %s, %s, %s, %s)""", (alias, p, sc, mn, p25, p50, p75, mx, alias, p, alias, p, sc, mn, p25, p50, p75, mx))
    conn.commit()
    if not rows:
        return "WARNING", 0, "fleet score: none returned"
    return "OK", len(rows), "fleet score: %d month(s)" % len(rows)


def save_report(conn, gid, d, typ, freq, summary, tz, rows, status, msg, content):
    cur = conn.cursor()
    cur.execute("""SET NOCOUNT ON;
IF EXISTS (SELECT 1 FROM dbo.SpeedGaugeReport WHERE GroupID = %s AND ReportDate = %s AND ReportType = %s AND Frequency = %s)
    UPDATE dbo.SpeedGaugeReport SET Summary = %s, TimeZoneText = %s, DataRows = %s, Status = %s, Message = %s, Content = %s,
        LoadedAt = GETDATE() WHERE GroupID = %s AND ReportDate = %s AND ReportType = %s AND Frequency = %s
ELSE INSERT INTO dbo.SpeedGaugeReport (GroupID, ReportDate, ReportType, Frequency, Summary, TimeZoneText, DataRows, Status, Message, Content)
     VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s);
SELECT ReportID FROM dbo.SpeedGaugeReport WHERE GroupID = %s AND ReportDate = %s AND ReportType = %s AND Frequency = %s""",
                (gid, d, typ, freq, summary, tz, rows, status, (msg or "")[:500], content, gid, d, typ, freq,
                 gid, d, typ, freq, summary, tz, rows, status, (msg or "")[:500], content, gid, d, typ, freq))
    rid = cur.fetchone()[0]
    return rid


def save_incidents(conn, rid, rows):
    cur = conn.cursor()
    new = 0
    for r in rows:
        cur.execute("""SET NOCOUNT ON;
IF EXISTS (SELECT 1 FROM dbo.SpeedGaugeIncident WHERE Vehicle = %s AND IncidentTime = %s)
BEGIN
    UPDATE dbo.SpeedGaugeIncident SET Driver = COALESCE(Driver, %s), ReportedDriverID = COALESCE(ReportedDriverID, %s),
        SgDriverID = COALESCE(SgDriverID, %s), Latitude = COALESCE(Latitude, %s), Longitude = COALESCE(Longitude, %s)
    WHERE Vehicle = %s AND IncidentTime = %s;
    SELECT 0;
END
ELSE
BEGIN
    INSERT INTO dbo.SpeedGaugeIncident (Vehicle, IncidentTime, VehicleType, Driver, ReportedDriverID, SgDriverID, SpeedLimit, Speed,
        SpeedUnit, SpeedType, SpeedCap, CustomSpeedRestriction, Heading, Location, Latitude, Longitude, MapUrl, Extra, FirstReportID)
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s);
    SELECT 1;
END""", (r["vehicle"], r["time"], r["driver"], r["reported_driver_id"], r["sg_driver_id"], r["lat"], r["lon"], r["vehicle"], r["time"],
         r["vehicle"], r["time"], r["vehicle_type"], r["driver"], r["reported_driver_id"], r["sg_driver_id"], r["speed_limit"],
         r["speed"], r["unit"], r["speed_type"], r["speed_cap"], r["custom"], r["heading"], r["location"], r["lat"], r["lon"],
         r["url"], r["extra"], rid))
        new += cur.fetchone()[0]
    return new


def save_vehicle_summary(conn, rid, gid, freq, d, rows):
    cur = conn.cursor()
    cur.execute("DELETE FROM dbo.SpeedGaugeVehicleSummary WHERE GroupID = %s AND Frequency = %s AND PeriodEnd = %s", (gid, freq, d))
    if rows:
        cur.executemany("""INSERT INTO dbo.SpeedGaugeVehicleSummary (ReportID, GroupID, Frequency, PeriodEnd, Vehicle, VehicleType,
    PercentSpeeding, PercentSpeedingHwy, PercentSpeedingCity, MaxSpeedHwy, MaxSpeedCity, DistanceKm, SpeedingObservations, Observations,
    IncidentsCity, ObservationsCity, IncidentsHighway, ObservationsHighway, WorstIncidentTime, WorstLocation, WorstSpeedLimit, WorstSpeed,
    WorstOverLimit, WorstHeading, WorstLatitude, WorstLongitude, WorstMapUrl, SpeedCap, CustomSpeedRestriction, VehicleGroup)
VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)""",
                        [(rid, gid, freq, d, r["vehicle"], r["vehicle_type"], r["pct"], r["pct_hwy"], r["pct_city"], r["max_hwy"],
                          r["max_city"], r["km"], r["num"], r["den"], r["inc_city"], r["obs_city"], r["inc_hwy"], r["obs_hwy"],
                          r["worst_time"], r["worst_loc"], r["worst_limit"], r["worst_speed"], r["worst_over"], r["heading"],
                          r["lat"], r["lon"], r["url"], r["speed_cap"], r["custom"], r["vgroup"]) for r in rows])


def save_driver_trend(conn, rid, gid, freq, d, rows):
    cur = conn.cursor()
    cur.execute("DELETE FROM dbo.SpeedGaugeDriverTrend WHERE GroupID = %s AND Frequency = %s AND PeriodEnd = %s", (gid, freq, d))
    if rows:
        cur.executemany("""INSERT INTO dbo.SpeedGaugeDriverTrend (ReportID, GroupID, Frequency, PeriodEnd, DriverKey, DriverName, TMWDriverID,
    SgDriverID, NoDriverVehicle, PercentSpeeding, PercentSpeedingHwy, PercentSpeedingCity, AvgOverspeed, AvgOverspeedHwy, AvgOverspeedCity,
    DistanceKm, Incidents, Observations, IncidentsCity, ObservationsCity, IncidentsHighway, ObservationsHighway)
VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)""",
                        [(rid, gid, freq, d, r["key"], r["name"], r["tmw"], r["sgid"], r["unit"], r["pct"], r["pct_hwy"], r["pct_city"],
                          r["ovr"], r["ovr_hwy"], r["ovr_city"], r["km"], r["inc"], r["obs"], r["inc_city"], r["obs_city"],
                          r["inc_hwy"], r["obs_hwy"]) for r in rows])


def report_run(gid, d, typ, freq, started, result, detail, data=None, **counts):
    """One FeedRun row for a report (2026-12-02). Never stops the load."""
    if RUNS is None:
        return
    RUNS.write("SpeedGauge %s %s %s group %d" % (typ, freq, d.isoformat(), gid), result=result, detail=detail,
               source_type="Report", started_at=started, file_hash=cooney_import.text_sha256(data),
               size_bytes=len(data.encode("utf-8")) if data else None, **counts)


def report_wanted(typ, freq):
    f = REPORT_LOAD.get(typ)
    return f is not None and ("*" in f or freq in f)


def job_reports(conn, sg):
    cur = conn.cursor()
    cur.execute("SELECT GroupID FROM dbo.SpeedGaugeGroup WHERE LastSeenAt >= DATEADD(day, -7, GETDATE()) ORDER BY GroupID")
    groups = [r[0] for r in cur.fetchall()]
    if not groups:
        return "WARNING", 0, "reports: no groups loaded yet"
    cur.execute("SELECT GroupID, ReportDate, ReportType, Frequency, Status FROM dbo.SpeedGaugeReport")
    have = {}
    for g, d, t, f, st in cur.fetchall():
        if isinstance(d, datetime.datetime):
            d = d.date()
        elif isinstance(d, str):
            d = datetime.datetime.strptime(d[:10], "%Y-%m-%d").date()
        have[(g, d, t, f)] = st
    oldest = datetime.date.today() - datetime.timedelta(days=REPORT_BACKFILL_DAYS)
    todo, seen_types = [], {}
    for gid in groups:
        try:
            lst = parse_report_list(sg.get("/api/group/%d/report" % gid), "/api/group/%d/report" % gid)
        except SGError as e:
            log("WARNING", "reports: list for group %d not read: %s" % (gid, mask(e)))
            continue
        for d, typ, freq, summ in lst:
            seen_types["%s/%s" % (typ, freq)] = seen_types.get("%s/%s" % (typ, freq), 0) + 1
            if d < oldest or not report_wanted(typ, freq):
                continue
            if have.get((gid, d, typ, freq)) in ("OK", "EMPTY"):
                continue
            todo.append((d, gid, typ, freq, summ))
    # newest first: today's reports are loaded at once, the backfill fills in behind
    todo.sort(key=lambda x: (x[0], x[1], x[2], x[3]), reverse=True)
    n = {"fetched": 0, "inc": 0, "inc_new": 0, "veh": 0, "drv": 0, "other": 0, "failed": 0}
    for d, gid, typ, freq, summ in todo[:MAX_REPORTS_PER_RUN]:
        path = "/api/group/%d/report/%s/%s/%s/csv" % (gid, d.isoformat(), typ, freq)
        started = datetime.datetime.now().replace(microsecond=0)
        data = None
        try:
            data, tz = report_csv(sg.get(path), path)
        except SGError as e:
            n["failed"] += 1
            save_report(conn, gid, d, typ, freq, summ, None, None, "FAILED", mask(e), None)
            conn.commit()
            if n["failed"] <= 3:
                log("WARNING", "report %s: %s" % (path, mask(e)))
            report_run(gid, d, typ, freq, started, "Failed", "not fetched: %s" % mask(e))
            continue
        try:
            if "incident" in typ:
                rows, skipped, unknown, tz2 = parse_incidents(data, d)
                msg = "%d incident(s)%s%s" % (len(rows), ", %d row(s) without vehicle / time skipped" % skipped if skipped else "",
                                               ", other columns: %s" % ", ".join(unknown) if unknown else "")
                rid = save_report(conn, gid, d, typ, freq, summ, tz or tz2, len(rows), "OK" if rows else "EMPTY", msg, data)
                new = save_incidents(conn, rid, rows)
                n["inc_new"] += new
                n["inc"] += len(rows)
                if skipped:
                    log("WARNING", "report %s %s %s group %d: %d row(s) skipped (no vehicle or time not read)" % (d, typ, freq, gid, skipped))
                # incidents overlap between reports: an event already stored is Duplicate (its blanks are filled in)
                done = dict(received=len(rows) + skipped, inserted=new, duplicate=len(rows) - new, skipped=skipped,
                            updated=0, rejected=0, detail=msg)
            elif typ == "summary":
                rows, tz2 = parse_vehicle_summary(data)
                rid = save_report(conn, gid, d, typ, freq, summ, tz or tz2, len(rows), "OK" if rows else "EMPTY", "%d truck(s)" % len(rows), data)
                save_vehicle_summary(conn, rid, gid, freq, d, rows)
                n["veh"] += len(rows)
                done = dict(received=len(rows), inserted=len(rows), detail="%d truck(s) (period replaced)" % len(rows))
            elif typ == "driver-trend":
                rows = parse_driver_trend(data)
                rid = save_report(conn, gid, d, typ, freq, summ, tz, len(rows), "OK" if rows else "EMPTY", "%d driver row(s)" % len(rows), data)
                save_driver_trend(conn, rid, gid, freq, d, rows)
                n["drv"] += len(rows)
                done = dict(received=len(rows), inserted=len(rows), detail="%d driver row(s) (period replaced)" % len(rows))
            else:
                cells = parse_summary(data)
                nrows = len(set(c[0] for c in cells))
                rid = save_report(conn, gid, d, typ, freq, summ, tz, nrows, "OK" if nrows else "EMPTY", "%d row(s)" % nrows, data)
                cur.execute("DELETE FROM dbo.SpeedGaugeSummaryRow WHERE ReportID = %s", (rid,))
                if cells:
                    cur.executemany("INSERT INTO dbo.SpeedGaugeSummaryRow (ReportID, RowNo, ColNo, ColumnName, Value) VALUES (%s, %s, %s, %s, %s)",
                                    [(rid,) + c for c in cells])
                n["other"] += nrows
                done = dict(received=nrows, inserted=nrows, detail="%d row(s)" % nrows)
            conn.commit()
            n["fetched"] += 1
            detail = done.pop("detail")
            report_run(gid, d, typ, freq, started, "Success" if done.get("received") else "NoData", detail, data, **done)
        except Exception as e:
            conn.rollback()
            n["failed"] += 1
            save_report(conn, gid, d, typ, freq, summ, tz, None, "FAILED", "load failed: %s" % mask(e), data)
            conn.commit()
            log("WARNING", "report %s %s %s group %d: load failed: %s" % (d, typ, freq, gid, mask(e)))
            report_run(gid, d, typ, freq, started, "Failed", "load failed: %s" % mask(e), data)
    left = max(0, len(todo) - MAX_REPORTS_PER_RUN)
    msg = "reports: %d fetched (%d incidents, %d new; %d truck summaries; %d driver trends%s)%s%s" % (
        n["fetched"], n["inc"], n["inc_new"], n["veh"], n["drv"], "; %d other rows" % n["other"] if n["other"] else "",
        ", %d failed" % n["failed"] if n["failed"] else "", ", %d to go" % left if left else "")
    if not seen_types:
        msg += "; no reports scheduled on the account's groups"
        return "WARNING", 0, msg
    return ("WARNING" if n["failed"] else "OK"), n["fetched"], msg


JOBS = [
    # name, function, interval in minutes (in this order: groups and drivers first)
    ("groups", job_groups, 1440),
    ("drivers", job_drivers, 1440),
    ("driver_scores", job_driver_scores, 1440),
    ("score_history", job_score_history, 1440),
    ("fleet_score", job_fleet_score, 1440),
    ("reports", job_reports, REPORTS_EVERY_HOURS * 60),
]


def due_jobs(conn):
    cur = conn.cursor()
    cur.execute("SELECT Feed, LastAttemptAt FROM dbo.SpeedGaugeFeed")
    last = dict(cur.fetchall())
    now = datetime.datetime.now()
    out = []
    for name, fn, every in JOBS:
        t = last.get(name)
        if name == "score_history":
            cur.execute("SELECT COUNT(*) FROM dbo.SpeedGaugeDriver WHERE HistoryLoadedAt IS NULL")
            if cur.fetchone()[0] > 0:            # keep going every run until every driver has its history
                out.append((name, fn, every))
            continue
        if t is None or (now - t).total_seconds() >= every * 60 - 120:
            out.append((name, fn, every))
        elif name == "reports" and now.hour in REPORT_HOURS and (now - t).total_seconds() >= 40 * 60:
            out.append((name, fn, every))           # fixed check hours (REPORT_HOURS), at most once an hour
    return out


def daily(conn):
    cur = conn.cursor()
    cur.execute("SELECT LastSuccessAt FROM dbo.SpeedGaugeFeed WHERE Feed = '_daily'")
    r = cur.fetchone()
    today = datetime.date.today()
    if r and r[0] and r[0].date() >= today:
        return
    t0 = time.time()
    task_detail("Start Task", "0")
    # 2026-12-01: the summary is for the day before yesterday. Yesterday's reports only arrive later this morning,
    # so a summary of yesterday written just after midnight always read "0 incidents on 0 vehicles".
    y0 = datetime.datetime.combine(today - datetime.timedelta(days=2), datetime.time())
    y1 = y0 + datetime.timedelta(days=1)
    cur.execute("SELECT COUNT(*), COUNT(DISTINCT Vehicle) FROM dbo.SpeedGaugeIncident WHERE IncidentTime >= %s AND IncidentTime < %s", (y0, y1))
    inc = cur.fetchone()
    cur.execute("SELECT COUNT(*), SUM(CASE WHEN Status = 'FAILED' THEN 1 ELSE 0 END) FROM dbo.SpeedGaugeReport WHERE ReportDate = %s", (y0.date(),))
    rep = cur.fetchone()
    purge = ""
    try:
        cur.execute("EXEC dbo.usp_SpeedGaugePurge %s, %s", (PURGE_YEARS, RAW_KEEP_DAYS))
        p = cur.fetchone()
        conn.commit()
        if p and any(p):
            purge = "; purged: %d incidents, %d summary rows, %d raw reports cleared" % tuple(p)
    except Exception as e:
        conn.rollback()
        log("WARNING", "Purge failed: %s" % e)
    log("INFO", "Daily summary %s: %d speeding incident(s) on %d vehicle(s); %d report(s) loaded, %d failed%s" % (
        y0.date(), inc[0], inc[1], rep[0] or 0, rep[1] or 0, purge))
    feed_status(conn, "_daily", "OK", None, "daily block", 1440)
    task_detail("End Task", "00:00:%05.2f" % min(59.99, time.time() - t0))


def main():
    missing = [v for v in ("SG_USERNAME", "SG_PASSWORD", "SQL_PASSWORD", "TASK_SQL_PASSWORD") if not os.environ.get(v)]
    if missing:
        print("Missing settings: %s (see /etc/speedgauge/env)" % ", ".join(missing), file=sys.stderr)
        return 2
    try:
        conn = pymssql.connect(server=SQL_SERVER, port=SQL_PORT, user=SQL_USER, password=SQL_PASSWORD,
                               database=SQL_DATABASE, login_timeout=15)
    except Exception as e:
        log("ERROR", "Cannot connect to %s/%s as %s: %s" % (SQL_SERVER, SQL_DATABASE, SQL_USER, e))
        task_header("FAILED", "Cannot connect to SQL: %s" % mask(e))
        return 1
    global RUNS
    if cooney_import is not None:
        RUNS = cooney_import.load(TASK_NUMBER, lambda: pymssql.connect(
            server=SQL_SERVER, port=SQL_PORT, user=TASK_SQL_USER, password=TASK_SQL_PASSWORD, database=SQL_DATABASE,
            login_timeout=15, autocommit=True), host=HOST, mask=mask)
    if RUNS is None:
        log("WARNING", "cooney_import.py not found in %s: no FeedRun rows this run (copy it there, see DEPLOY_NOTES)"
            % os.environ.get("COONEY_LIB", "/opt/cooney-lib"))
    sg = SpeedGauge()
    try:
        try:
            daily(conn)
        except Exception as e:
            log("WARNING", "Daily block failed: %s" % e)
        for name, fn, every in due_jobs(conn):
            try:
                status, rows, msg = fn(conn, sg)
            except Exception as e:
                try:
                    conn.rollback()
                except Exception:
                    pass
                msg = "%s: %s" % (name, mask(e))
                log("ERROR", msg)
                feed_status(conn, name, "FAILED", None, msg, every)
                if "login" in str(e):
                    break                        # wrong password: no point trying the other jobs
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
        print("%s: %s (%d API calls)" % (status, summary, sg.calls))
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
        if RUNS is not None:
            RUNS.close()


if __name__ == "__main__":
    sys.exit(main())
