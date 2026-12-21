#!/usr/bin/env python3
"""
sg_check.py -- check for sg_loader.py (Task 29). Run before starting the timer.

  1. SpeedGauge login       POST /api/login with SG_USERNAME / SG_PASSWORD
  2. What the account has   customer alias(es), groups, drivers, latest scores, and for each group the scheduled
                            reports (type / frequency, how many, oldest and newest date)
  3. Report samples         the newest report of each type / frequency saved as CSV in SAMPLE_DIR
                            (default /var/tmp/sg_samples) -- send these to the Data chat so the summary
                            reports get proper columns
  4. SQL login              SQL_USER can read dbo.SpeedGaugeFeed (scripts 01-02 run)
  5. Task logging           TaskUser writes ONE INFO line "sg_check connection test" for TASK_NUMBER

Run as the service user with the same settings:
  sudo -u speedgauge bash -c 'set -a; . /etc/speedgauge/env; set +a; /opt/speedgauge/venv/bin/python /opt/speedgauge/sg_check.py'
"""
import collections
import os
import socket
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import sg_loader as L      # noqa: E402

SAMPLE_DIR = os.environ.get("SAMPLE_DIR", "/var/tmp/sg_samples")
failures = 0


def result(name, ok, detail):
    global failures
    if not ok:
        failures += 1
    print("%-22s %s  %s" % (name, "PASS" if ok else "FAIL", L.mask(detail)))


for v in ("SG_USERNAME", "SG_PASSWORD", "SQL_PASSWORD", "TASK_SQL_PASSWORD"):
    if not os.environ.get(v):
        result("Setting " + v, False, "not set in /etc/speedgauge/env")
if failures:
    sys.exit(1)

sg = L.SpeedGauge()

# 1 ---------------------------------------------------------------------------
try:
    sg.login()
    result("1 SpeedGauge login", True, "logged in as %s" % L.SG_USERNAME)
except Exception as e:
    result("1 SpeedGauge login", False, str(e))
    sys.exit(1)

# 2 ---------------------------------------------------------------------------
try:
    custs = L.parse_id_list(sg.get("/api/customer"), "/api/customer", "customer")
    print("   customer alias(es): %s%s" % (", ".join(custs) or "(none)",
          "" if L.SG_CUSTOMER else "  <- put the alias in SG_CUSTOMER for the fleet score"))
except Exception as e:
    print("   customer list not available to this login (%s). SG_CUSTOMER = %s" % (L.mask(e), L.SG_CUSTOMER or "(not set)"))

groups = []
try:
    groups = [g for g in L.parse_id_list(sg.get("/api/group"), "/api/group", "group") if g.isdigit()]
    result("2 groups", bool(groups), "%d group(s): %s" % (len(groups), ", ".join(groups[:20])))
except Exception as e:
    result("2 groups", False, str(e))

try:
    drivers = L.parse_driver_list(sg.get(L.cpath("/api/driver/list")))
    with_id = sum(1 for d in drivers if d[1])
    result("2 drivers", bool(drivers), "%d driver(s), %d with a reported driver ID; e.g. %s" % (
        len(drivers), with_id, "; ".join("%s / %s" % (d[2], d[1]) for d in drivers[:3])))
except Exception as e:
    result("2 drivers", False, str(e))

try:
    scores = L.parse_scores(sg.get(L.cpath("/api/driver/score")), "/api/driver/score")
    result("2 driver scores", bool(scores), "%d score(s), latest period %s" % (len(scores), max([s[1] for s in scores] or ["-"])))
except Exception as e:
    result("2 driver scores", False, str(e))

if L.SG_CUSTOMER:
    try:
        fs = L.parse_fleet_scores(sg.get("/stats/sgscore/customer/%s" % L.SG_CUSTOMER))
        result("2 fleet score", bool(fs), "%d month(s); latest %s" % (len(fs), fs[-1] if fs else "-"))
    except Exception as e:
        result("2 fleet score", False, str(e))

newest = {}
total = 0
for g in groups:
    try:
        lst = L.parse_report_list(sg.get("/api/group/%s/report" % g), "/api/group/%s/report" % g)
    except Exception as e:
        print("   group %s: report list not read (%s)" % (g, L.mask(e)))
        continue
    total += len(lst)
    by = collections.defaultdict(list)
    for d, typ, freq, summ in lst:
        by[(typ, freq)].append(d)
        k = (typ, freq)
        if k not in newest or d > newest[k][1]:
            newest[k] = (g, d)
    print("   group %s: %d report(s)%s" % (g, len(lst), "" if lst else "  <- nothing scheduled for this group"))
    for (typ, freq), ds in sorted(by.items()):
        print("      %-16s %-10s %4d   %s to %s" % (typ, freq, len(ds), min(ds), max(ds)))
result("2 scheduled reports", total > 0, "%d report(s) in all%s" % (
    total, "" if total else ": schedule the daily incident / driver-incident reports on the SpeedGauge account"))

# 3 ---------------------------------------------------------------------------
if newest:
    try:
        os.makedirs(SAMPLE_DIR, exist_ok=True)
        saved = []
        for (typ, freq), (g, d) in sorted(newest.items()):
            path = "/api/group/%s/report/%s/%s/%s/csv" % (g, d.isoformat(), typ, freq)
            try:
                data, tz = L.report_csv(sg.get(path), path)
            except Exception as e:
                print("   sample %s %s: %s" % (typ, freq, L.mask(e)))
                continue
            fn = os.path.join(SAMPLE_DIR, "sg_%s_%s_%s_group%s.csv" % (typ, freq, d.isoformat(), g))
            with open(fn, "w", encoding="utf-8") as f:
                f.write(data)
            lines = [x for x in data.splitlines() if x.strip()]
            saved.append(fn)
            print("   %s: %d line(s), time zone %s, columns: %s" % (os.path.basename(fn), len(lines), tz or "?", lines[0] if lines else "-"))
        result("3 report samples", bool(saved), "%d saved in %s (send them to the Data chat)" % (len(saved), SAMPLE_DIR))
    except Exception as e:
        result("3 report samples", False, str(e))

# 4 ---------------------------------------------------------------------------
try:
    conn = L.pymssql.connect(server=L.SQL_SERVER, port=L.SQL_PORT, user=L.SQL_USER, password=L.SQL_PASSWORD,
                             database=L.SQL_DATABASE, login_timeout=15)
    try:
        cur = conn.cursor()
        cur.execute("SELECT COUNT(*) FROM dbo.SpeedGaugeFeed")
        n = cur.fetchone()[0]
        cur.execute("SELECT HAS_PERMS_BY_NAME('dbo.usp_SpeedGaugePurge', 'OBJECT', 'EXECUTE')")
        ok = cur.fetchone()[0] == 1
        result("4 SQL login", ok, "%s on %s/%s: %d feed row(s)%s" % (L.SQL_USER, L.SQL_SERVER, L.SQL_DATABASE, n,
                                                                      "" if ok else ", no EXECUTE on usp_SpeedGaugePurge (run sql/02)"))
    finally:
        conn.close()
except Exception as e:
    result("4 SQL login", False, "%s  (port %d to %s open? sql/01-02 run? password?)" % (e, L.SQL_PORT, L.SQL_SERVER))

# 5 ---------------------------------------------------------------------------
try:
    conn = L.pymssql.connect(server=L.SQL_SERVER, port=L.SQL_PORT, user=L.TASK_SQL_USER, password=L.TASK_SQL_PASSWORD,
                             database=L.SQL_DATABASE, login_timeout=15, autocommit=True)
    try:
        conn.cursor().execute("EXEC dbo.InsertTaskExecutionLog %s, %s, %s, %s, %s",
                              (L.TASK_NUMBER, socket.gethostname(), "", "INFO", "sg_check connection test"))
        result("5 Task logging", True, "test line written for task %d" % L.TASK_NUMBER)
    finally:
        conn.close()
except Exception as e:
    result("5 Task logging", False, "%s  (TaskUser password? sql/03 run?)" % e)

print()
print("%d API call(s)." % sg.calls)
if failures:
    print("%d check(s) failed - fix those before starting the timer." % failures)
    sys.exit(1)
print("All checks passed - ready to start the timer.")
