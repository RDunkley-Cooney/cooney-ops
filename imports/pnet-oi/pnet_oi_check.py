#!/usr/bin/env python3
"""
pnet_oi_check.py -- check for pnet_oi_loader.py (Task 30). Run before starting the timer.
Writes nothing to the database except one Task log test line.

  1. PeopleNet       ONE call per feed with packet_id=999999999. That id never matches, so PeopleNet
                     sends its current packet again WITHOUT acknowledging it: nothing is lost and the
                     loader still gets it. Saves each response in SAMPLE_DIR (default
                     /var/tmp/pnet_oi_samples). Tries http:// if https:// fails.
                     PeopleNet allows one call a minute per feed: don't run this twice in a minute,
                     and not while the timer's run is going.
  2. SQL login       SQL_USER can read dbo.PNetOIFeed (sql/01 run)
  3. Task logging    TaskUser writes ONE INFO line for TASK_NUMBER

Run as the service user with the same settings:
  sudo -u pnetoi bash -c 'set -a; . /etc/pnet-oi/env; set +a; /opt/pnet-oi/venv/bin/python /opt/pnet-oi/pnet_oi_check.py'
"""
import os
import socket
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import pnet_oi_loader as L      # noqa: E402

SAMPLE_DIR = os.environ.get("SAMPLE_DIR", "/var/tmp/pnet_oi_samples")
failures = 0


def result(name, ok, detail):
    global failures
    if not ok:
        failures += 1
    print("%-24s %s  %s" % (name, "PASS" if ok else "FAIL", L.mask(detail)))


for v in ("PNET_CID", "PNET_PW", "SQL_PASSWORD", "TASK_SQL_PASSWORD"):
    if not os.environ.get(v):
        result("Setting " + v, False, "not set in /etc/pnet-oi/env")
if failures:
    sys.exit(1)

os.makedirs(SAMPLE_DIR, exist_ok=True)
oi = L.OI()


def fetch(feed, dll, extra, pid):
    try:
        text = oi.get(dll, extra, pid)
    except L.OIError as e:
        if L.is_asmx(dll) and "missing parameter" in str(e).lower():
            # PeopleNet's alarms document names the password parameter both "password" and "pwd"
            other = "pwd" if L.ALARMS_PW_PARAM != "pwd" else "password"
            saved, L.ALARMS_PW_PARAM = L.ALARMS_PW_PARAM, other
            try:
                text = oi.get(dll, extra, pid)
                print("   (alarms: \"%s\" refused, \"%s\" worked: set ALARMS_PW_PARAM=%s in /etc/pnet-oi/env)" % (L.mask(saved), other, other))
            finally:
                L.ALARMS_PW_PARAM = saved
            return save_sample(feed, text)
        if L.OI_BASE.startswith("https://"):
            alt = "http://" + L.OI_BASE[len("https://"):]
            saved, L.OI_BASE = L.OI_BASE, alt
            try:
                text = oi.get(dll, extra, pid)
                print("   (https failed: %s; http worked: set OI_BASE=%s in /etc/pnet-oi/env)" % (L.mask(e), alt))
            finally:
                L.OI_BASE = saved
        else:
            raise
    return save_sample(feed, text)


def save_sample(feed, text):
    fn = os.path.join(SAMPLE_DIR, "%s_sample.xml" % feed)
    with open(fn, "w", encoding="utf-8") as f:
        f.write(text)
    return text, fn


NO_ACK = 999999999      # never a real packet id: PeopleNet resends its current packet, unacknowledged

raw_param = os.environ.get("ALARMS_PW_PARAM", "password").strip()
if raw_param.lower() not in ("password", "pwd"):
    print("   ALARMS_PW_PARAM in /etc/pnet-oi/env holds something other than the word password or pwd (a password?):"
          " set it to ALARMS_PW_PARAM=pwd. Using pwd for this check.")

for feed, dll, extra in L.feeds():
    try:
        t, fn = fetch(feed, dll, extra, NO_ACK)
        pid, err, code = L.packet_id_of(t), L.error_of(t), L.asmx_code(t)
        print("   %s: %d bytes, packet id %s, %s data%s%s -> %s" % (
            feed, len(t), pid, "has" if L.has_data(t) else "no", ", more waiting" if ("<more_data" in t or 'more_data="Y"' in t) else "",
            ", error: " + err if err else "", fn))
        print("      starts: %s" % L.mask(" ".join(t[:300].split())))
        if code == 50101:
            result("1 " + feed, True, "login OK; no subscription yet: the loader's first call (packet 0) starts it")
        elif code == 50105:
            result("1 " + feed, True, "login OK; PeopleNet said too soon (a call within the last minute)")
        elif code not in (None, 0, 50103, 50104):
            result("1 " + feed, False, "PeopleNet answered: %s" % (err or "code %d" % code))
        elif err and pid is None:
            result("1 " + feed, False, "PeopleNet answered: %s" % err)
        elif pid is None:
            result("1 " + feed, True, "answered, but no packet id found: send %s to the Data chat" % fn)
        else:
            result("1 " + feed, True, "readable, nothing acknowledged")
    except Exception as e:
        result("1 " + feed, False, "%s  (server IP approved by PeopleNet? cid / password right? dll name?)" % e)

try:
    conn = L.pymssql.connect(server=L.SQL_SERVER, port=L.SQL_PORT, user=L.SQL_USER, password=L.SQL_PASSWORD,
                             database=L.SQL_DATABASE, login_timeout=15)
    try:
        cur = conn.cursor()
        cur.execute("SELECT COUNT(*) FROM dbo.PNetOIFeed")
        result("2 SQL login", True, "%s on %s/%s: %d feed row(s)" % (L.SQL_USER, L.SQL_SERVER, L.SQL_DATABASE, cur.fetchone()[0]))
    finally:
        conn.close()
except Exception as e:
    result("2 SQL login", False, "%s  (sql/01 run? password?)" % e)

try:
    conn = L.pymssql.connect(server=L.SQL_SERVER, port=L.SQL_PORT, user=L.TASK_SQL_USER, password=L.TASK_SQL_PASSWORD,
                             database=L.SQL_DATABASE, login_timeout=15, autocommit=True)
    try:
        conn.cursor().execute("EXEC dbo.InsertTaskExecutionLog %s, %s, %s, %s, %s",
                              (L.TASK_NUMBER, socket.gethostname(), "", "INFO", "pnet_oi_check connection test"))
        result("3 Task logging", True, "test line written for task %d" % L.TASK_NUMBER)
    finally:
        conn.close()
except Exception as e:
    result("3 Task logging", False, "%s  (TaskUser password? sql/02 run?)" % e)

print()
print("%d PeopleNet call(s). Samples: %s" % (oi.calls, SAMPLE_DIR))
if failures:
    print("%d check(s) failed." % failures)
    sys.exit(1)
print("All checks passed. Wait a minute before the first loader run. Send the alarms sample to the Data chat.")
