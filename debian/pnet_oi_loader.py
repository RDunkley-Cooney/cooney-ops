#!/usr/bin/env python3
"""
pnet_oi_loader.py  (Task 30)
PeopleNet Open Interface (PFM) packet feeds -> CnySQL1 / DBA.dbo.PNetOIRawPacket

Runs on the Debian server every 15 minutes (systemd timer pnet-oi-loader.timer) and exits.
For each feed it asks for the packets after the last one received and stores each packet as
received (the XML), so nothing is lost while the typed tables are built from real samples:

    performx         oi_pnet_get_performx.dll?compat_level=3   PerformX data, vehicles and drivers
    dispatch_events  oi_pnet_dispatch_events.dll               Automated Workflow dispatch events
    alarms           OpenInterface/OpenInterface.asmx/OpenInterfaceAccess?serviceName=Alarms&methodName=GetNewAlarms
                     (PeopleNet's newer web service: packet id sent as xmlString=<packet_id>n</packet_id>, the
                     reply is a <message> with <status><code> and <data packet_id=".." more_data="Y|N">)

Paging (PeopleNet's acknowledged packets): the first ever call sends packet_id 0. After that each call
sends the id of the last packet received; PeopleNet then discards it and builds the next one (any other
id gets the last packet again, so nothing is lost if a run dies). packet_id -1 = no new data. PeopleNet
allows one request a minute, so the feeds take turns, each called at most once every CALL_SPACING_SEC,
up to MAX_PACKETS_PER_RUN per feed and RUN_LIMIT_SEC per run. dbo.PNetOIFeed keeps the last packet id.
A response with no packet id at all is stored once as a sample and the feed is marked WARNING.
The feed list, the dll names and extra parameters are settings (OI_FEEDS), so a name that turns
out different is fixed in /etc/pnet-oi/env without a code change.

Login: the company id (cid) and password (pw) go on the URL, as PeopleNet's interface expects. The
password lives only in /etc/pnet-oi/env and is masked in every log line. The server's public IP
must be approved by PeopleNet (integration@peoplenetonline.com).

Task logging (Task 30): TaskHeader every run; warnings and errors to TaskExecutionLog; the first
run after midnight writes Start Task, a summary of yesterday, the raw purge, End Task.

FeedRun (2026-12-02): the first run after midnight writes one dbo.FeedRun row per feed for yesterday (vFeedRun),
through the shared module /opt/cooney-lib/cooney_import.py (COONEY_LIB). Counted in packets: received, parsed
(Inserted), parse failed (Rejected, each in FeedRowException with its packet id), stored without parsing (Skipped);
the rows parsed are in the Detail. Without the module the loader runs as before, with a WARNING.

Requires: Python 3.8+, pip install requests pymssql
"""

import datetime
import os
import re
import socket
import sys
import time

import requests

try:
    import pymssql
except ImportError:
    pymssql = None

# Shared import framework (FeedRun rows, as the PowerShell imports): /opt/cooney-lib, or COONEY_LIB
sys.path.insert(0, os.environ.get("COONEY_LIB", "/opt/cooney-lib"))
try:
    import cooney_import
except ImportError:
    cooney_import = None
RUNS = None                  # cooney_import.FeedRunLog, set in main()

OI_CID = os.environ.get("PNET_CID", "")
OI_PW = os.environ.get("PNET_PW", "")
OI_BASE = os.environ.get("OI_BASE", "https://oi.pfmlogin.com/scripts").rstrip("/")
ALARMS_PW_PARAM = os.environ.get("ALARMS_PW_PARAM", "password").strip()  # NAME of the password parameter: password or pwd
if ALARMS_PW_PARAM.lower() not in ("password", "pwd"):
    ALARMS_PW_PARAM = "pwd"      # something else was typed there (e.g. the password itself): never send or print it
OI_FEEDS = os.environ.get("OI_FEEDS", "performx=oi_pnet_get_performx.dll?compat_level=3,"
                                      "alarms=OpenInterface/OpenInterface.asmx/OpenInterfaceAccess?serviceName=Alarms&methodName=GetNewAlarms&compatLevel=1,"
                                      "dispatch_events=oi_pnet_dispatch_events.dll")
EVERY_MIN = int(os.environ.get("FEED_EVERY_MIN", "15"))
MAX_PACKETS_PER_RUN = int(os.environ.get("MAX_PACKETS_PER_RUN", "12"))   # per feed per run (one call a minute)
CALL_SPACING_SEC = float(os.environ.get("CALL_SPACING_SEC", "61"))     # PeopleNet: at most one request a minute
CALL_PAUSE_SEC = float(os.environ.get("CALL_PAUSE_SEC", "2"))           # between calls to different feeds
HTTP_TIMEOUT = float(os.environ.get("HTTP_TIMEOUT_SEC", "120"))
RUN_LIMIT_SEC = float(os.environ.get("RUN_LIMIT_SEC", "780"))       # stop starting calls after 13 minutes (timer: 15)
RAW_KEEP_DAYS = int(os.environ.get("RAW_KEEP_DAYS", "30"))

SQL_SERVER = os.environ.get("SQL_SERVER", "CnySQL1")
SQL_PORT = int(os.environ.get("SQL_PORT", "1433"))
SQL_DATABASE = os.environ.get("SQL_DATABASE", "DBA")
SQL_USER = os.environ.get("SQL_USER", "import_svc")
SQL_PASSWORD = os.environ.get("SQL_PASSWORD", "")
TASK_SQL_USER = os.environ.get("TASK_SQL_USER", "TaskUser")
TASK_SQL_PASSWORD = os.environ.get("TASK_SQL_PASSWORD", "")
TASK_NUMBER = int(os.environ.get("TASK_NUMBER", "30"))

HOST = socket.gethostname()
WARNINGS, ERRORS, DONE = [], [], []
# 2026-12-02: PeopleNet's alarms service now and then answers <status><code>-1 (a general error on its side) and is
# fine on the next call. Such a code is retried next run, quietly, while the feed has had a successful call within
# TRANSIENT_GRACE_MIN; after that it is an ERROR as before (so a feed that stays broken is still reported).
TRANSIENT_CODES = {-1}
TRANSIENT_GRACE_MIN = int(os.environ.get("TRANSIENT_GRACE_MIN", "120"))


def mask(text):
    t = str(text)
    for secret in (OI_PW, SQL_PASSWORD, TASK_SQL_PASSWORD):
        if secret:
            t = t.replace(secret, "***")
    if OI_PW:
        t = t.replace(requests.utils.quote(OI_PW, safe=""), "***")
    return re.sub(r"((?:pw|pwd|password)=)[^&\s]+", r"\1***", t, flags=re.I)


def feeds():
    """OI_FEEDS -> [(name, dll, extra query string)]"""
    out = []
    for item in OI_FEEDS.split(","):
        item = item.strip()
        if not item or "=" not in item:
            continue
        name, rest = item.split("=", 1)
        dll, _, extra = rest.partition("?")
        out.append((name.strip(), dll.strip(), extra.strip()))
    return out


# ---------------------------------------------------------------------------
# Task logging (TaskUser); a logging failure never stops the load
# ---------------------------------------------------------------------------
_task_conn = None


def task_exec(sql, params):
    global _task_conn
    if pymssql is None:
        return
    try:
        if _task_conn is None:
            _task_conn = pymssql.connect(server=SQL_SERVER, port=SQL_PORT, user=TASK_SQL_USER, password=TASK_SQL_PASSWORD,
                                         database=SQL_DATABASE, login_timeout=15, autocommit=True)
        _task_conn.cursor().execute(sql, params)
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
    task_exec("EXEC dbo.InsertTaskDetailRecord %s, %s, %s, %s, %s, %s", (TASK_NUMBER, HOST, "", step, duration, "PNetOILoader"))


def task_header(status, message):
    task_exec("EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = %s, @Status = %s, @Message = %s, @FileName = NULL, "
              "@FileDate = NULL, @FileCount = NULL, @RunStamp = %s",
              (TASK_NUMBER, status, message[:500], datetime.datetime.now().replace(microsecond=0)))


# ---------------------------------------------------------------------------
# PeopleNet calls and packet parsing (no database; tested offline)
# ---------------------------------------------------------------------------
class OIError(Exception):
    pass


PACKET_PATTERNS = [
    r"<\s*data\b[^>]*\bpacket_id\s*=\s*[\"'](-?\d+)[\"']",          # .asmx services (alarms): <data packet_id="10">
    r"<\s*packet_id\s*>\s*(-?\d+)\s*<",
    r"<\s*next_packet_id\s*>\s*(-?\d+)\s*<",
    r"<\s*packetid\s*>\s*(-?\d+)\s*<",
    r"<\s*packet_number\s*>\s*(-?\d+)\s*<",
    r"\bpacket_id\s*=\s*[\"'](-?\d+)[\"']",
    r"\"packet_id\"\s*:\s*\"?(-?\d+)",
]
ERROR_PATTERNS = [
    r"(Error Number:\s*\d+[^<]{0,300})",                                  # .asmx services
    r"<\s*error[^>]*>\s*([^<]{1,300})",
    r"<\s*errormsg[^>]*>\s*([^<]{1,300})",
    r"^\s*(error[^\r\n]{0,300})",
    r"(not authori[sz]ed[^\r\n<]{0,200})",
    r"(invalid (?:cid|pw|password|customer|ip)[^\r\n<]{0,200})",
    r"(access denied[^\r\n<]{0,200})",
]


def packet_id_of(text):
    for p in PACKET_PATTERNS:
        m = re.search(p, text, re.I)
        if m:
            return int(m.group(1))
    return None


def error_of(text):
    for p in ERROR_PATTERNS:
        m = re.search(p, text, re.I | re.M)
        if m:
            return m.group(1).strip()
    return None


def has_data(text):
    """False for a response that is only the envelope: no element with child content apart from ids."""
    if re.search(r"<\s*data\b[^>]*\bpacket_id\s*=", text):          # .asmx reply: data only if it holds alarms
        return bool(re.search(r"<\s*alarm\b", text))
    body = re.sub(r"<\?xml[^>]*\?>", "", text)
    body = re.sub(r"<\s*/?\s*(?:next_packet_id|packet_id|packetid|packet_number)[^>]*>\s*\d*\s*", "", body, flags=re.I)
    tags = re.findall(r"<\s*([A-Za-z_][\w\-.:]*)", body)
    return len(set(tags)) > 2


PERFORMX_CODES = ["so", "eo", "et", "mt", "or", "os", "es", "lit", "lic", "sit", "sic", "gof", "ptot", "ptof", "lif",
                  "sif", "sf", "ef", "nce", "ct", "cf", "cd", "tgv", "tgt", "tgf", "tgd", "sbt", "ba", "els", "elm",
                  "fl1", "fl2", "ht", "sg", "pfs", "efl", "oslt", "osht", "orlt", "orht",
                  "tet", "did", "dsn", "ebc", "sfng", "efng", "sfd", "efd"]
PERFORMX_TEXT = ["drid", "dfn"]                         # driver id as entered (TMW style) and full name
# -1 means "not received from the vehicle bus": stored as NULL (pfs keeps -1 = Unknown, its own code)
MINUS_ONE_IS_NULL = {"nce", "ct", "tgv", "tgt", "sbt", "ba", "els", "elm", "ht", "sg", "efl"}


def is_asmx(dll):
    return ".asmx" in dll.lower()


def asmx_code(text):
    """<status><code> of an .asmx reply (0 = success), None for the older packet services."""
    m = re.search(r"<\s*status\s*>\s*<\s*code\s*>\s*(-?\d+)", text, re.I)
    return int(m.group(1)) if m else None


def unwrap(text):
    """ASP.NET can return the reply as an escaped string inside <string>...</string>."""
    m = re.search(r"<string\b[^>]*>(.*)</string>\s*$", text, re.S)
    if m and "&lt;" in m.group(1):
        import html
        return html.unescape(m.group(1)).strip()
    return text


def xml_root(text):
    """PeopleNet starts some packets with a blank line and a DOCTYPE: both stripped before parsing."""
    import xml.etree.ElementTree as ET
    t = text.lstrip()
    t = re.sub(r"^<\?xml[^>]*\?>", "", t, count=1).lstrip()      # its ISO-8859-1 label would garble the re-encoded text
    t = re.sub(r"<!DOCTYPE[^>]*>", "", t, count=1)
    return ET.fromstring(t.encode("utf-8"))


def num(v, digits=2):
    if v is None:
        return None
    v = v.strip()
    try:
        return round(float(v), digits) if v else None
    except ValueError:
        return None


def pos(v):
    return v if v is not None and v >= 0 else None


def oi_time(v):
    v = (v or "").strip()
    for f in ("%m/%d/%Y %H:%M:%S", "%m/%d/%Y %H:%M", "%m/%d/%y %H:%M:%S", "%Y-%m-%d %H:%M:%S", "%Y-%m-%dT%H:%M:%S"):
        try:
            return datetime.datetime.strptime(v, f)
        except ValueError:
            pass
    return None


def parse_performx(text):
    """-> (params rows, interval rows, skipped). Interval row = dict with VehicleNumber, StartTime, EndTime, VIN,
    each PERFORMX_CODES value and Extra (codes not in the list)."""
    root = xml_root(text)
    params, rows, skipped = [], [], 0
    for rep in root.iter("pxreport"):
        veh = (rep.findtext("vehicle_number") or "").strip()
        if not veh:
            skipped += 1
            continue
        pp = rep.find("px_params")
        if pp is not None:
            params.append((veh[:20], num(pp.findtext("long_idle_thresh")), num(pp.findtext("rpm_thresh")),
                           num(pp.findtext("over_speed")), num(pp.findtext("excess_speed"))))
        for rd in rep.findall("reportdata"):
            st = oi_time(rd.findtext("sd"))
            if st is None:
                skipped += 1
                continue
            et = oi_time(rd.findtext("ed"))
            r = {"VehicleNumber": veh[:20], "StartTime": st, "EndTime": et,          # GMT, as sent
                 "StartTimeLocal": gmt_to_local(st), "EndTimeLocal": gmt_to_local(et) if et else None,
                 "VIN": ((rd.findtext("vin") or "").strip() or None)}
            for c in PERFORMX_CODES:
                v = num(rd.findtext(c))
                r[c] = None if (v == -1 and c in MINUS_ONE_IS_NULL) else v
            r["drid"] = ((rd.findtext("drid") or "").strip() or None)
            r["dfn"] = ((rd.findtext("dfn") or "").strip()[:100] or None)
            if r["drid"]:
                r["drid"] = r["drid"][:20]
            extra = ["%s=%s" % (e.tag, (e.text or "").strip()) for e in rd
                     if e.tag not in PERFORMX_CODES and e.tag not in PERFORMX_TEXT and e.tag not in ("sd", "ed", "vin")
                     and (e.text or "").strip()]
            r["Extra"] = "; ".join(extra)[:1000] or None
            rows.append(r)
    return params, rows, skipped


def save_performx(conn, packet_id, params, rows):
    cur = conn.cursor()
    for v, li, rpm, osp, esp in params:
        cur.execute("""
IF EXISTS (SELECT 1 FROM dbo.PNetPerformXParams WHERE VehicleNumber = %s)
    UPDATE dbo.PNetPerformXParams SET LongIdleThresh = %s, RpmThresh = %s, OverSpeed = %s, ExcessSpeed = %s, PacketID = %s,
        LoadedAt = GETDATE() WHERE VehicleNumber = %s
ELSE INSERT INTO dbo.PNetPerformXParams (VehicleNumber, LongIdleThresh, RpmThresh, OverSpeed, ExcessSpeed, PacketID)
     VALUES (%s, %s, %s, %s, %s, %s)""", (v, li, rpm, osp, esp, packet_id, v, v, li, rpm, osp, esp, packet_id))
    allc = PERFORMX_CODES + PERFORMX_TEXT
    cols = ", ".join("[%s]" % c for c in allc)
    sets = ", ".join("[%s] = %%s" % c for c in allc)
    ph = ", ".join(["%s"] * len(allc))
    sql = ("IF EXISTS (SELECT 1 FROM dbo.PNetPerformX WHERE VehicleNumber = %s AND StartTime = %s) "
           "UPDATE dbo.PNetPerformX SET EndTime = %s, StartTimeLocal = %s, EndTimeLocal = %s, VIN = %s, " + sets + ", Extra = %s, PacketID = %s, LoadedAt = GETDATE() "
           "WHERE VehicleNumber = %s AND StartTime = %s "
           "ELSE INSERT INTO dbo.PNetPerformX (VehicleNumber, StartTime, EndTime, StartTimeLocal, EndTimeLocal, VIN, " + cols
           + ", Extra, PacketID) VALUES (%s, %s, %s, %s, %s, %s, " + ph + ", %s, %s)")
    batch = []
    for r in rows:
        vals = [r[c] for c in PERFORMX_CODES + PERFORMX_TEXT]
        loc = [r["StartTimeLocal"], r["EndTimeLocal"]]
        batch.append(tuple([r["VehicleNumber"], r["StartTime"], r["EndTime"]] + loc + [r["VIN"]] + vals + [r["Extra"], packet_id,
                            r["VehicleNumber"], r["StartTime"], r["VehicleNumber"], r["StartTime"], r["EndTime"]] + loc
                           + [r["VIN"]] + vals + [r["Extra"], packet_id]))
    if batch:
        cur.executemany(sql, batch)


def parse_dispatch_events(text):
    """-> ([], event rows, skipped). Times are GMT in the feed; local (America/Toronto) added."""
    from datetime import timezone
    try:
        from zoneinfo import ZoneInfo
        local = ZoneInfo("America/Toronto")
    except Exception:
        local = None
    root = xml_root(text)
    rows, skipped = [], 0
    for ev in root.iter("dispatch_event_cl1"):
        det = ev.find("e_detail")
        utc = oi_time(ev.findtext("datetime"))
        disp = (ev.findtext("dispid") or "").strip()
        if det is None or utc is None or not disp:
            skipped += 1
            continue
        info = det.find("e_info")
        loc = utc.replace(tzinfo=timezone.utc).astimezone(local).replace(tzinfo=None) if local else None
        # Cooney's packets carry stopid / s_udata beside e_detail (PeopleNet's DTD puts them inside): read either
        stop = (det.findtext("stopid") or ev.findtext("stopid") or "").strip()
        sud = (det.findtext("s_udata") or det.findtext("stop_userdata") or ev.findtext("s_udata")
               or ev.findtext("stop_userdata") or "").strip()
        rows.append({
            "DispatchID": disp[:30], "DispatchUserData": ((ev.findtext("d_udata") or "").strip()[:200] or None),
            "VehicleNumber": (ev.findtext("v_num") or "").strip()[:20] or None,
            "EventTimeUTC": utc, "EventTimeLocal": loc,
            "EventType": (det.findtext("e_type") or "").strip()[:30] or None,
            "EventReason": (det.findtext("e_reason") or "").strip()[:30] or None,
            "StopID": int(stop) if stop.lstrip("-").isdigit() else None,
            "StopUserData": sud[:200] or None,
            "Latitude": num(info.findtext("lat"), 6) if info is not None else None,
            "Longitude": num(info.findtext("long"), 6) if info is not None else None,
            "PXFuelGallons": pos(num(info.findtext("px_fuel"), 3)) if info is not None else None,   # -0.125 = no reading
            "OdometerMiles": num(info.findtext("odo")) if info is not None else None,
            "OdometerType": (info.findtext("odo_type") or "").strip()[:5] or None if info is not None else None,
            "ECMMiles": 1 if det.find("ecm_miles") is not None else 0})
    return [], rows, skipped


def save_dispatch_events(conn, packet_id, params, rows):
    cur = conn.cursor()
    sql = """
IF NOT EXISTS (SELECT 1 FROM dbo.PNetDispatchEvent WHERE DispatchID = %s AND EventTimeUTC = %s AND ISNULL(EventType, '') = ISNULL(%s, '')
               AND ISNULL(StopID, -999) = ISNULL(%s, -999) AND ISNULL(VehicleNumber, '') = ISNULL(%s, ''))
    INSERT INTO dbo.PNetDispatchEvent (DispatchID, DispatchUserData, VehicleNumber, EventTimeUTC, EventTimeLocal, EventType, EventReason,
        StopID, StopUserData, Latitude, Longitude, PXFuelGallons, OdometerMiles, OdometerType, ECMMiles, PacketID)
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)"""
    batch = []
    for r in rows:
        batch.append((r["DispatchID"], r["EventTimeUTC"], r["EventType"], r["StopID"], r["VehicleNumber"],
                      r["DispatchID"], r["DispatchUserData"], r["VehicleNumber"], r["EventTimeUTC"], r["EventTimeLocal"],
                      r["EventType"], r["EventReason"], r["StopID"], r["StopUserData"], r["Latitude"], r["Longitude"],
                      r["PXFuelGallons"], r["OdometerMiles"], r["OdometerType"], r["ECMMiles"], packet_id))
    if batch:
        cur.executemany(sql, batch)


def gmt_to_local(utc):
    from datetime import timezone
    try:
        from zoneinfo import ZoneInfo
        return utc.replace(tzinfo=timezone.utc).astimezone(ZoneInfo("America/Toronto")).replace(tzinfo=None)
    except Exception:
        return None


def parse_alarms(text):
    """-> ([], alarm rows, skipped). <alarm id=".." dscr=".." vehicle_number=".."> with datetime (GMT,
    MM/DD/YY), settings, location, latitude, longitude and, for alarm ids over 15, driverid, gpsquality,
    odometer (0 there = not sent)."""
    root = xml_root(text)
    rows, skipped = [], 0
    for a in root.iter("alarm"):
        utc = oi_time(a.findtext("datetime"))
        aid = (a.get("id") or "").strip()
        if utc is None or not aid.lstrip("-").isdigit():
            skipped += 1
            continue
        aid = int(aid)
        r = {"AlarmTypeID": aid, "AlarmType": (a.get("dscr") or "").strip()[:50] or None,
             "VehicleNumber": (a.get("vehicle_number") or "").strip()[:50] or None,
             "AlarmTimeUTC": utc, "AlarmTimeLocal": gmt_to_local(utc),
             "Location": (a.findtext("location") or "").strip()[:255] or None,
             "Latitude": num(a.findtext("latitude"), 7), "Longitude": num(a.findtext("longitude"), 7),
             "DriverID": None, "GPSQuality": None, "OdometerMiles": None,
             "SettingType": None, "Threshold": None, "ThresholdUnit": None, "DelaySec": None, "ResetMiles": None,
             "FuelPctAtOff": None, "FuelPctAtOn": None, "FuelDropTriggerPct": None, "Settings": None}
        drv = (a.findtext("driverid") or a.findtext("driverId") or a.findtext("DriverId") or "").strip()
        r["DriverID"] = drv[:30] if drv and drv != "0" else None
        gq = num(a.findtext("gpsquality"), 0)
        odo = num(a.findtext("odometer"), 1)
        if aid > 15:
            r["GPSQuality"] = int(gq) if gq is not None else None
            r["OdometerMiles"] = odo if odo else None
        sets = a.findall("settings/setting")
        txt = []
        for st in sets:
            txt.append(("%s %s %s %s" % (st.get("type") or "", st.get("key") or "", (st.text or "").strip(),
                                         st.get("unit") or "")).strip())
        r["Settings"] = "; ".join(txt)[:500] or None
        if sets:
            types = [st.get("type") for st in sets]
            r["SettingType"] = "cutoff" if "cutoff" in types else (types[0] or None)
        if aid in (16, 17):                         # fuel tank level: level at ignition off, at on, trigger %
            vals = [num(st.text, 1) for st in sets]
            vals += [None] * (3 - len(vals))
            r["FuelPctAtOff"], r["FuelPctAtOn"], r["FuelDropTriggerPct"] = vals[:3]
            r["Threshold"], r["ThresholdUnit"] = vals[2], "percent"
        else:
            for st in sets:
                key, v = (st.get("key") or "").lower(), num(st.text, 2)
                if key == "threshold" and r["Threshold"] is None:
                    r["Threshold"], r["ThresholdUnit"] = v, (st.get("unit") or None)
                elif key == "delay":
                    r["DelaySec"] = v
                elif key == "reset":
                    r["ResetMiles"] = v
        rows.append(r)
    return [], rows, skipped


ALARM_COLS = ["AlarmTypeID", "AlarmType", "VehicleNumber", "AlarmTimeUTC", "AlarmTimeLocal", "Location", "Latitude",
              "Longitude", "DriverID", "GPSQuality", "OdometerMiles", "SettingType", "Threshold", "ThresholdUnit",
              "DelaySec", "ResetMiles", "FuelPctAtOff", "FuelPctAtOn", "FuelDropTriggerPct", "Settings"]


def save_alarms(conn, packet_id, params, rows):
    cur = conn.cursor()
    sql = ("IF NOT EXISTS (SELECT 1 FROM dbo.PNetAlarm WHERE AlarmTypeID = %s AND AlarmTimeUTC = %s "
           "AND ISNULL(VehicleNumber, '') = ISNULL(%s, '')) "
           "INSERT INTO dbo.PNetAlarm (" + ", ".join(ALARM_COLS) + ", PacketID) VALUES ("
           + ", ".join(["%s"] * (len(ALARM_COLS) + 1)) + ")")
    batch = [tuple([r["AlarmTypeID"], r["AlarmTimeUTC"], r["VehicleNumber"]] + [r[c] for c in ALARM_COLS] + [packet_id])
             for r in rows]
    if batch:
        cur.executemany(sql, batch)


PARSERS = {"performx": (parse_performx, save_performx),
           "dispatch_events": (parse_dispatch_events, save_dispatch_events),
           "alarms": (parse_alarms, save_alarms)}


class OI:
    def __init__(self):
        self.s = requests.Session()
        self.s.headers.update({"User-Agent": "CooneyPNetOILoader/1.0"})
        self.calls = 0

    def get(self, dll, extra, packet_id):
        if is_asmx(dll):
            return self.get_asmx(dll, extra, packet_id)
        params = "cid=%s&pw=%s" % (requests.utils.quote(OI_CID), requests.utils.quote(OI_PW, safe=""))
        if extra:
            params += "&" + extra
        params += "&packet_id=%d" % packet_id
        url = "%s/%s?%s" % (OI_BASE, dll, params)
        self.calls += 1
        try:
            r = self.s.get(url, timeout=HTTP_TIMEOUT)
        except requests.RequestException as e:
            raise OIError("%s: %s" % (dll, mask(e)))
        if r.status_code != 200:
            raise OIError("%s: HTTP %d %s" % (dll, r.status_code, mask(r.text[:300])))
        r.encoding = r.encoding or "utf-8"
        return r.text

    def get_asmx(self, path, extra, packet_id):
        """PeopleNet's .asmx services (alarms): HTTP GET with cid, password, compatLevel, serviceName,
        methodName and xmlString=<packet_id>n</packet_id>, as in PeopleNet's sample."""
        params = [("cid", OI_CID), (ALARMS_PW_PARAM, OI_PW)]
        for kv in (extra or "").split("&"):
            if "=" in kv:
                params.append(tuple(kv.split("=", 1)))
        params.append(("xmlString", "<packet_id>%d</packet_id>" % packet_id))
        url = "%s/%s" % (OI_BASE, path)
        self.calls += 1
        try:
            r = self.s.get(url, params=params, timeout=HTTP_TIMEOUT)
        except requests.RequestException as e:
            raise OIError("%s: %s" % (path, mask(e)))
        if r.status_code != 200:
            raise OIError("%s: HTTP %d %s" % (path, r.status_code, mask(r.text[:300])))
        r.encoding = r.encoding or "utf-8"
        return unwrap(r.text)


# ---------------------------------------------------------------------------
# Database
# ---------------------------------------------------------------------------
def feed_row(conn, feed):
    cur = conn.cursor()
    cur.execute("SELECT LastPacketID FROM dbo.PNetOIFeed WHERE Feed = %s", (feed,))
    r = cur.fetchone()
    return (r[0] if r and r[0] is not None else 0), r is not None


def minutes_since_success(conn, feed):
    cur = conn.cursor()
    cur.execute("SELECT DATEDIFF(minute, LastSuccessAt, GETDATE()) FROM dbo.PNetOIFeed WHERE Feed = %s", (feed,))
    r = cur.fetchone()
    return r[0] if r and r[0] is not None else None


def feed_status(conn, feed, status, packets, message, last_packet):
    cur = conn.cursor()
    now = datetime.datetime.now().replace(microsecond=0)
    cur.execute("""
IF EXISTS (SELECT 1 FROM dbo.PNetOIFeed WHERE Feed = %s)
    UPDATE dbo.PNetOIFeed SET LastPacketID = COALESCE(%s, LastPacketID), ExpectedEveryMin = %s, LastAttemptAt = %s,
        LastSuccessAt = CASE WHEN %s NOT IN ('FAILED', 'RETRY') THEN %s ELSE LastSuccessAt END,
        LastPackets = %s, LastStatus = %s, LastMessage = %s WHERE Feed = %s
ELSE
    INSERT INTO dbo.PNetOIFeed (Feed, LastPacketID, ExpectedEveryMin, LastAttemptAt, LastSuccessAt, LastPackets, LastStatus, LastMessage)
    VALUES (%s, %s, %s, %s, CASE WHEN %s NOT IN ('FAILED', 'RETRY') THEN %s END, %s, %s, %s)""",
                (feed, last_packet, EVERY_MIN, now, status, now, packets, status, (message or "")[:500], feed,
                 feed, last_packet, EVERY_MIN, now, status, now, packets, status, (message or "")[:500]))
    conn.commit()


def save_packet(conn, feed, requested, packet_id, text, message=None):
    """Stores the packet; for a feed with a parser, also parses it in the same transaction (Processed 1),
    or keeps it with Processed 2 and the error. -> rows parsed (or None)."""
    cur = conn.cursor()
    cur.execute("SET NOCOUNT ON; INSERT INTO dbo.PNetOIRawPacket (Feed, RequestedPacketID, PacketID, PayloadBytes, Payload, Message) "
                "VALUES (%s, %s, %s, %s, %s, %s); SELECT CAST(SCOPE_IDENTITY() AS bigint)",
                (feed, requested, packet_id, len(text.encode("utf-8")), text, message))
    raw_id = cur.fetchone()[0]
    conn.commit()
    if feed not in PARSERS or packet_id is None:
        return None
    parse, save = PARSERS[feed]
    try:
        params, rows, skipped = parse(text)
        save(conn, packet_id, params, rows)
        cur.execute("UPDATE dbo.PNetOIRawPacket SET Processed = 1, Message = %s WHERE PNetOIRawPacketID = %s",
                    ("%d row(s)%s" % (len(rows), ", %d skipped" % skipped if skipped else ""), raw_id))
        conn.commit()
        if skipped:
            log("WARNING", "%s packet %s: %d row(s) skipped (no vehicle or start time)" % (feed, packet_id, skipped))
        return len(rows)
    except Exception as e:
        conn.rollback()
        cur.execute("UPDATE dbo.PNetOIRawPacket SET Processed = 2, Message = %s WHERE PNetOIRawPacketID = %s",
                    (("parse failed: %s" % e)[:500], raw_id))
        conn.commit()
        log("WARNING", "%s packet %s: parse failed (packet kept): %s" % (feed, packet_id, e))
        return None


class FeedRun:
    """One feed's packets for this run. PeopleNet's packets are acknowledged: sending back the id of the
    last packet received makes PeopleNet discard it and build the next; any other id gets the last packet
    sent again (so a crash never loses one). packet_id -1 = no new data. First ever call: 0."""

    def __init__(self, conn, feed, dll, extra):
        self.conn, self.feed, self.dll, self.extra = conn, feed, dll, extra
        self.last, _ = feed_row(conn, feed)
        self.stored = self.rows = 0
        self.done = False
        self.status, self.msg = "OK", None
        self.next_call = 0.0
        self.note = ""

    def step(self, oi):
        """One call. Stores the packet (and parses it) and decides whether to carry on."""
        ask = self.last
        text = oi.get(self.dll, self.extra, ask)
        self.next_call = time.time() + CALL_SPACING_SEC
        code = asmx_code(text)
        if code == 50105:                       # "too frequent": try again next run
            self.note = " (PeopleNet: too soon; next run)"
            self.done = True
            return
        if code == 50101:                       # subscription gone (14 days without a call): start again at 0
            log("WARNING", "%s: PeopleNet had dropped the subscription (14 days without a call); restarted at packet 0"
                % self.feed)
            self.last = 0
            return
        if code in TRANSIENT_CODES:
            mins = minutes_since_success(self.conn, self.feed)
            if mins is not None and mins <= TRANSIENT_GRACE_MIN:
                self.note = " (PeopleNet: temporary error, code %d; next run)" % code
                if self.stored == 0:
                    self.status = "RETRY"           # not a success: LastSuccessAt stays as it was
                self.done = True
                return
            raise OIError("%s: PeopleNet answered: %s (%s)" % (
                self.feed, mask(error_of(text) or "code %d" % code),
                "no successful call for %d min" % mins if mins is not None else "no successful call yet"))
        if code not in (None, 0, 50103, 50104):  # 50103 / 50104: wrong id; the reply carries the right one and its packet
            raise OIError("%s: PeopleNet answered: %s" % (self.feed, mask(error_of(text) or "code %d" % code)))
        err = error_of(text)
        pid = packet_id_of(text)
        if pid is None:
            if err:
                raise OIError("%s: PeopleNet answered: %s" % (self.dll, mask(err)))
            save_packet(self.conn, self.feed, ask, None, text, "no packet id found in the response")
            self.stored += 1
            self.status = "WARNING"
            self.msg = "%s: response has no packet id (stored as a sample)" % self.feed
            self.done = True
            return
        if pid < 0:
            self.done = True                    # no new data
            return
        if has_data(text):
            n = save_packet(self.conn, self.feed, ask, pid, text)
            self.stored += 1
            self.rows += n or 0
        self.last = pid                         # acknowledged on the next call
        feed_status(self.conn, self.feed, "OK", self.stored, "in progress", pid)
        if self.stored >= MAX_PACKETS_PER_RUN:
            self.done = True
        # carry on: an acknowledgement either brings the next packet or -1

    def summary(self):
        if self.msg:
            return self.msg
        more = " (more waiting)" if self.stored >= MAX_PACKETS_PER_RUN else ""
        return "%s: %d packet(s)%s%s, last packet %s%s" % (
            self.feed, self.stored, ", %d row(s)" % self.rows if self.feed in PARSERS else "", more, self.last, self.note)


def feed_runs(conn, y0, y1):
    """2026-12-02: one FeedRun row per feed for yesterday, in packets (before the purge removes them)."""
    if RUNS is None:
        return
    cur = conn.cursor()
    cur.execute("SELECT Feed, PacketID, Processed, Message, PayloadBytes FROM dbo.PNetOIRawPacket "
                "WHERE ReceivedAt >= %s AND ReceivedAt < %s ORDER BY Feed, PNetOIRawPacketID", (y0, y1))
    by_feed = {}
    for feed, pid, processed, msg, size in cur.fetchall():
        by_feed.setdefault(feed, []).append((pid, processed, msg or "", size or 0))
    for feed, _, _ in feeds():
        by_feed.setdefault(feed, [])
    for feed, pk in sorted(by_feed.items()):
        if feed.startswith("_"):
            continue
        ok = [p for p in pk if p[1] == 1]
        bad = [p for p in pk if p[1] == 2]
        rows = 0
        for p in ok:
            m = re.match(r"(\d+) row", p[2])
            rows += int(m.group(1)) if m else 0
        for p in bad:
            RUNS.exception(record_key="packet %s" % p[0], field="packet", code="PARSE_FAILED", text=p[2])
        detail = "%d packet(s), %d row(s) parsed%s%s" % (len(pk), rows, ", %d parse failed (kept)" % len(bad) if bad else "",
                                                        ", %d stored without parsing" % (len(pk) - len(ok) - len(bad))
                                                        if len(pk) - len(ok) - len(bad) else "")
        RUNS.write("PeopleNet %s %s" % (feed, y0.date().isoformat()), result="Success" if pk else "NoData", detail=detail,
                   source_type="API", started_at=y0, received=len(pk), inserted=len(ok), updated=0, rejected=len(bad),
                   duplicate=0, skipped=len(pk) - len(ok) - len(bad), size_bytes=sum(p[3] for p in pk))


def daily(conn):
    cur = conn.cursor()
    cur.execute("SELECT LastSuccessAt FROM dbo.PNetOIFeed WHERE Feed = '_daily'")
    r = cur.fetchone()
    today = datetime.date.today()
    if r and r[0] and r[0].date() >= today:
        return
    t0 = time.time()
    task_detail("Start Task", "0")
    y0 = datetime.datetime.combine(today - datetime.timedelta(days=1), datetime.time())
    y1 = datetime.datetime.combine(today, datetime.time())
    cur.execute("SELECT Feed, COUNT(*), SUM(CAST(PayloadBytes AS bigint)) FROM dbo.PNetOIRawPacket "
                "WHERE ReceivedAt >= %s AND ReceivedAt < %s GROUP BY Feed ORDER BY Feed", (y0, y1))
    parts = ["%s %d packet(s) %.1f MB" % (f, n, (b or 0) / 1048576.0) for f, n, b in cur.fetchall()]
    try:
        feed_runs(conn, y0, y1)
    except Exception as e:
        log("WARNING", "FeedRun rows for %s not written: %s" % (y0.date(), e))
    purge = ""
    try:
        cur.execute("EXEC dbo.usp_PNetOIPurge %s", (RAW_KEEP_DAYS,))
        p = cur.fetchone()
        conn.commit()
        if p and p[0]:
            purge = "; %d parsed packet(s) purged" % p[0]
    except Exception as e:
        conn.rollback()
        log("WARNING", "Purge failed: %s" % e)
    log("INFO", "Daily summary %s: %s%s" % (y0.date(), "; ".join(parts) or "no packets", purge))
    feed_status(conn, "_daily", "OK", None, "daily block", None)
    task_detail("End Task", "00:00:%05.2f" % min(59.99, time.time() - t0))


def main():
    missing = [v for v in ("PNET_CID", "PNET_PW", "SQL_PASSWORD", "TASK_SQL_PASSWORD") if not os.environ.get(v)]
    if missing:
        print("Missing settings: %s (see /etc/pnet-oi/env)" % ", ".join(missing), file=sys.stderr)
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
    oi = OI()
    try:
        try:
            daily(conn)
        except Exception as e:
            log("WARNING", "Daily block failed: %s" % e)
        runs = []
        for feed, dll, extra in feeds():
            runs.append(FeedRun(conn, feed, dll, extra))
        deadline = time.time() + RUN_LIMIT_SEC
        while any(not r.done for r in runs) and time.time() < deadline:
            for r in runs:
                if r.done:
                    continue
                wait = r.next_call - time.time()
                if wait > 0:
                    continue
                try:
                    r.step(oi)
                except Exception as e:
                    try:
                        conn.rollback()
                    except Exception:
                        pass
                    r.done = True
                    r.status = "FAILED"
                    r.msg = "%s: %s" % (r.feed, mask(e))
                    log("ERROR", r.msg)
                time.sleep(CALL_PAUSE_SEC)
            pending = [r.next_call for r in runs if not r.done]
            if pending:
                time.sleep(max(0.0, min(min(pending) - time.time(), 30.0)))
        for r in runs:
            msg = r.summary()
            if r.status == "WARNING":
                log("WARNING", msg)
            if r.status != "FAILED":
                DONE.append(msg)
            feed_status(conn, r.feed, r.status, r.stored, msg, r.last if r.status != "FAILED" else None)
        status = "FAILED" if ERRORS else ("WARNING" if WARNINGS else "OK")
        summary = "; ".join(DONE) if DONE else "no feed succeeded"
        if ERRORS:
            summary = ERRORS[-1] + " | " + summary
        task_header(status, summary)
        print("%s: %s (%d calls)" % (status, summary, oi.calls))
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
