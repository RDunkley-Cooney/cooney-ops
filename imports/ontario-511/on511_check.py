#!/usr/bin/env python3
"""
on511_check.py -- connection check for on511_loader.py (run before starting the timer).

  1. 511 API      HTTPS to 511on.ca with the developer key (ONE call: inspection stations)
  2. SQL login    SQL_USER on CnySQL1 / DBA can read dbo.Ontario511Feed and run the procedures
  3. Task logging TaskUser writes ONE INFO line "on511_check connection test" for TASK_NUMBER

Run as the service user with the same settings:
  sudo -u on511 bash -c 'set -a; . /etc/on511/env; set +a; /opt/on511/venv/bin/python /opt/on511/on511_check.py'
"""
import os
import socket
import sys

failures = 0


def result(name, ok, detail):
    global failures
    if not ok:
        failures += 1
    print("%-16s %s  %s" % (name, "PASS" if ok else "FAIL", detail))


for v in ("ON511_KEY", "SQL_PASSWORD", "TASK_SQL_PASSWORD"):
    if not os.environ.get(v):
        result("Setting " + v, False, "not set in /etc/on511/env")
if failures:
    sys.exit(1)

try:
    import pymssql
    import requests
except ImportError as e:
    print("Python package missing: %s  (run: /opt/on511/venv/bin/pip install requests pymssql)" % e)
    sys.exit(1)

KEY = os.environ["ON511_KEY"]
BASE = os.environ.get("ON511_BASE", "https://511on.ca").rstrip("/")
SQL_SERVER = os.environ.get("SQL_SERVER", "CnySQL1")
SQL_PORT = int(os.environ.get("SQL_PORT", "1433"))
SQL_DATABASE = os.environ.get("SQL_DATABASE", "DBA")
SQL_USER = os.environ.get("SQL_USER", "import_svc")
TASK_NUMBER = int(os.environ.get("TASK_NUMBER", "28"))

# 1 ---------------------------------------------------------------------------
try:
    r = requests.get(BASE + "/api/v2/get/inspectionstations", params={"key": KEY, "format": "json", "lang": "en"},
                     timeout=30, headers={"Accept": "application/json", "User-Agent": "CooneyOn511Loader/1.0"})
    if r.status_code == 200:
        data = r.json()
        result("1 511 API", True, "key accepted: %d inspection station(s) returned" % (len(data) if isinstance(data, list) else 1))
    else:
        result("1 511 API", False, "HTTP %d %s" % (r.status_code, r.text[:200].replace(KEY, "***")))
except Exception as e:
    result("1 511 API", False, "%s  (HTTPS 443 to 511on.ca blocked?)" % str(e).replace(KEY, "***"))

# 2 ---------------------------------------------------------------------------
try:
    conn = pymssql.connect(server=SQL_SERVER, port=SQL_PORT, user=SQL_USER, password=os.environ["SQL_PASSWORD"],
                           database=SQL_DATABASE, login_timeout=15)
    try:
        cur = conn.cursor()
        cur.execute("SELECT COUNT(*) FROM dbo.Ontario511Feed")
        n = cur.fetchone()[0]
        cur.execute("SELECT COUNT(*) FROM sys.objects WHERE name IN ('usp_Ontario511ApplyEvents', 'usp_Ontario511ApplyRoadConditions', "
                    "'usp_Ontario511FeedStatus', 'usp_Ontario511Purge') AND HAS_PERMS_BY_NAME('dbo.' + name, 'OBJECT', 'EXECUTE') = 1")
        procs = cur.fetchone()[0]
        result("2 SQL login", procs == 4, "%s on %s/%s: %d feed row(s), %d of 4 procedures runnable%s"
               % (SQL_USER, SQL_SERVER, SQL_DATABASE, n, procs, "" if procs == 4 else " (run sql/04 after sql/06)"))
    finally:
        conn.close()
except Exception as e:
    result("2 SQL login", False, "%s  (port %d to %s open? sql/01-06 and 04 run? password?)" % (e, SQL_PORT, SQL_SERVER))

# 3 ---------------------------------------------------------------------------
try:
    conn = pymssql.connect(server=SQL_SERVER, port=SQL_PORT, user=os.environ.get("TASK_SQL_USER", "TaskUser"),
                           password=os.environ["TASK_SQL_PASSWORD"], database=SQL_DATABASE, login_timeout=15, autocommit=True)
    try:
        conn.cursor().execute("EXEC dbo.InsertTaskExecutionLog %s, %s, %s, %s, %s",
                              (TASK_NUMBER, socket.gethostname(), "", "INFO", "on511_check connection test"))
        result("3 Task logging", True, "test line written for task %d" % TASK_NUMBER)
    finally:
        conn.close()
except Exception as e:
    result("3 Task logging", False, "%s  (TaskUser password? sql/05 run?)" % e)

print()
if failures:
    print("%d check(s) failed - fix those before starting the timer." % failures)
    sys.exit(1)
print("All checks passed - ready to start the timer.")
