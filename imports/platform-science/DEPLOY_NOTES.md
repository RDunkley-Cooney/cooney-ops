# Platform Science consumer (Task 19): step-by-step setup

> **STATUS 2026-10-29: IN PROGRESS.**
> - **Credentials:** client ID, secret and vhost received. The token test passed (HTTP 200; tokens last 7 days).
> - **Network from 192.168.64.20:** outbound 443 and 5671 are both open, so no firewall rule is needed.
> - **Queue:** test connection OK, with the default queue `int.18.<client id>` and 906 messages waiting on
>   2026-10-29, no other consumers attached.
> - **The vhost must be entered in lower case.** Platform Science gave it in upper case, and the upper-case form
>   fails with "vhost not found".
> - **First live run:** every insert failed with Msg 8152. The table on CnySQL1 was from an earlier version of the
>   scripts, with MessageKey varchar(100). Script 06 fixes it, and also makes Processed a tinyint so it can hold 0-3.
> - **Next:** run 06, then steps 7-8.
> - **Answered 2026-10-29:** open defects do carry forward with the same DefectID. 2064's windshield crack is on 6
>   inspections, matching Platform Science's count.
> - **Still to ask Platform Science:** specs and samples for any other event types, if they add them.

Receives Platform Science messages around the clock on the Debian LAMP server
(192.168.64.20) and stores each one in **CnySQL1 / DBA / dbo.PSRawMessage**
(raw JSON plus key fields). Every minute it also parses known event types into
proper tables. It logs to the same Task tables as every other routine (Task 19).

Event types parsed so far:

| Event | Tables |
|---|---|
| Inspection Create (DVIR), `...instinctinspections.create.v1` | `PSInspection` (one row per inspection), `PSInspectionDefect` (one per defect found), `PSInspectionRepair` (each defect's repair history) |
| Inspection Update, `...instinctinspections.update.v1` | Same tables. An update is a full new copy of the inspection, so it **replaces** the stored one if it's newer; an older, out-of-order copy is ignored. `PSInspection.UpdateCount` counts them. |
| Inspection Repair, `...instinctinspections.repair.update.v1` | `PSInspectionRepairEvent` (one row per defect status change: maintenance scheduled, in progress, waiting for parts, repaired, won't repair …) |

**`vPSInspectionDefectStatus`** gives **one row per defect** with its **current** status. Report from this one.
- **When a defect is counted once:** a defect that's still open can be listed again on the unit's later inspections, under the same defect ID. The view counts it once.
- **Who saw it:** it shows who first reported it and when (`FirstSeenLocal`, `ReportedBy...`), who last saw it (`LastSeenLocal`, `LastSeenBy...`), and how many inspections listed it (`SeenOnInspections`).
- **Current status:** whichever is newer, the latest repair event or the status on the latest inspection.
- **`IsOpen = 1`:** unless the defect is repaired or won't-repair.

Every sighting is kept. Each inspection's own driver, and that driver's comment on the defect, is a row in
`PSInspectionDefect`. The first report is the earliest inspection for the DefectID. `OriginalInspectionID` isn't usable for this: Platform Science sends the current inspection's ID there.

Any other event type is still stored raw and waits (Processed = 0) until a
parser is added. Then it's picked up automatically, including the backlog.

**Platform Science keeps unread messages for 7 days at most** (older, or
over their size limit, are dropped). Keep the service running. If it stops,
fix it within the week.

## What's in the package

| File | Goes to | Purpose |
|---|---|---|
| `sql/01_PSRawMessage_Create.sql` | run on CnySQL1 | The message table |
| `sql/02_ps_svc_Login.sql` | run on CnySQL1 | Login `ps_svc` (SELECT/INSERT on that table only) |
| `sql/03_TaskHeader_Row_PlatformScience.sql` | run on CnySQL1 | TaskHeader row for Task 19 |
| `sql/04_PSInspection_Tables_Create.sql` | run on CnySQL1 | Inspection tables + grants |
| `sql/05_PSInspectionRepairEvent_Create.sql` | run on CnySQL1 | Repair events table + current-status view |
| `sql/06_PS_FixColumns.sql` | run on CnySQL1 | 2026-10-29: MessageKey varchar(200) and Processed tinyint on a table made by an earlier script, plus a check of every PS column against the current design |
| `sql/07_PS_UnitMatch.sql` | run on CnySQL1 | 2026-10-29: our unit numbers on the inspection tables (AssetNumber, TMTUnitNumber, UnitSource, UnitMatch), matched against VehicleAssetInfo / TrailerAssetInfo by `usp_PSMatchUnits`, and the status view rebuilt with them plus Stage |
| `sql/08_PS_AddJobStep_UnitMatch.sql` | run on CnySQL1 | Adds "Platform Science Unit Match" as the last step of the nightly *Nightly Annual Safety Refresh* job |
| `sql/09_PS_DefectStatus_Confirm.sql` | run on CnySQL1 | 2026-10-29: the defect status view with confirmed repairs (Stage Awaiting driver / Repaired, ConfirmedHow, RepairsNotConfirmed, FoundAtLocal). Run after 07; re-run after 05 or 07 |
| `sql/12_PS_DutyStatus_Login_Create.sql` | run on CnySQL1 | 2026-11-03: duty status and login tables (PSDutyStatus, PSDutyAnnotation, PSLogin) and views (vPSDriverLog, vPSDriverStatusNow, vPSUnitDriverNow) |
| `ps_consumer.py` | `/opt/ps-consumer/` | The service (inspections, duty status and login queues) |
| `ps_parse.py` | `/opt/ps-consumer/` | Parsing (used by the service; can also be run by hand) |
| `ps_check.py` | `/opt/ps-consumer/` | Connection check, run before the first start |
| `requirements.txt` | `/opt/ps-consumer/` | Python packages |
| `debian/env.example` | `/etc/ps-consumer/env` | Settings and passwords |
| `debian/ps-consumer.service` | `/etc/systemd/system/` | systemd service |
| `samples/` | stays on your PC | Platform Science's spec and a sample message for each parsed event (Create, Update, Repair; `duty-login/` for duty status and login) |

Commands in grey boxes are typed on the Debian server, logged in as your
normal admin user (one that can use `sudo`). SQL steps are run in SSMS.

---

## Step 0: Get these first

From your **Platform Science integration contact**:
1. Client ID
2. Client secret
3. AMQP vhost name
4. Queue name, if it isn't `int.18.<client id>`
5. Also ask: which event types come on the queue, a sample message of each, rough messages per day, how long they keep messages if you're disconnected, and whether a dead-letter queue is set up.

From your side:
6. The **TaskUser** password (the same one the PowerShell routines use)
7. A new long random password for **ps_svc**

From your **firewall admin**: allow the Debian server **192.168.64.20 outbound** to:
- `api.telematicsplatform.io` on **TCP 443** (HTTPS)
- `burly-teal-centipede.rmq4.cloudamqp.com` on **TCP 5671** (AMQPS)
- No inbound rule is needed. If the firewall decrypts/inspects TLS, exclude these two hosts.

---

## Step 1: Check the Debian server

```bash
cat /etc/debian_version          # Debian release
python3 --version                # need 3.9 or newer (3.8 works, but the local-time columns stay empty)
timedatectl                      # "System clock synchronized: yes" and "NTP service: active"
```

If the clock is not synchronized:

```bash
sudo apt install systemd-timesyncd
sudo timedatectl set-ntp true
```

The login token depends on the clock, so check it again until it says `synchronized: yes`.

---

## Step 2: Check the network from the Debian server

```bash
sudo apt install netcat-openbsd curl

# Platform Science token site (expect an HTTP status line, e.g. 405 or 404 - any reply means it is reachable)
curl -sI https://api.telematicsplatform.io/apiservices/identity/v1/oauth/token | head -1

# Platform Science queue (expect "succeeded" / "open")
nc -vz -w 10 burly-teal-centipede.rmq4.cloudamqp.com 5671

# CnySQL1 (expect "succeeded" / "open")
getent hosts CnySQL1             # prints the IP if the name resolves
nc -vz -w 10 CnySQL1 1433
```

If `getent hosts CnySQL1` prints nothing, use the IP address instead of the name everywhere below. The portal's `/etc/ops-reports/config.php` has the value that already works.

**Don't go on until all three connections succeed.** If 5671 times out, it's the firewall rule from step 0.

---

## Step 3: SQL setup on CnySQL1 (SSMS)

Connect to **CnySQL1** as an admin login and run these in order:

1. `sql/01_PSRawMessage_Create.sql`. The last result shows `RowsNow = 0`.
2. `sql/02_ps_svc_Login.sql`: **first** replace both `REPLACE_WITH_REAL_PASSWORD` with the ps_svc password from step 0. The last result lists `SELECT` and `INSERT` on `PSRawMessage`.
3. `sql/03_TaskHeader_Row_PlatformScience.sql`. The last result shows the row for task 19.
4. `sql/04_PSInspection_Tables_Create.sql`. The last result lists the three PSInspection tables.
5. `sql/05_PSInspectionRepairEvent_Create.sql`. The last result lists `PSInspectionRepairEvent` and `vPSInspectionDefectStatus`.

---

## Step 4: Install the program on the Debian server

Copy the package to the server. From your Windows PC, either use WinSCP, or in PowerShell:

```powershell
scp -r .\platform-science youradminuser@192.168.64.20:/tmp/
```

Then on the Debian server:

```bash
# Service user (no login, no home directory)
sudo useradd --system --no-create-home --shell /usr/sbin/nologin psconsumer

# Program folder + Python packages
sudo apt install python3-venv
sudo mkdir -p /opt/ps-consumer
sudo cp /tmp/platform-science/ps_consumer.py /tmp/platform-science/ps_parse.py /tmp/platform-science/ps_check.py /tmp/platform-science/requirements.txt /opt/ps-consumer/
sudo python3 -m venv /opt/ps-consumer/venv
sudo /opt/ps-consumer/venv/bin/pip install -r /opt/ps-consumer/requirements.txt
sudo chown -R root:psconsumer /opt/ps-consumer
sudo chmod 750 /opt/ps-consumer
sudo chmod 640 /opt/ps-consumer/*.py /opt/ps-consumer/requirements.txt
```

Check the parser works on the sample inspection (prints the rows it would write, writes nothing):

```bash
cd /tmp/platform-science/samples
/opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_parse.py --test inspection_create_sample.json
/opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_parse.py --test inspection_update_sample.json
/opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_parse.py --test inspection_repair_sample.json
cd ~
```

- Create: trailer `2602T`, `postTrip`, 2 Air Brake System defects, 5 repair-history lines.
- Update: the same inspection with 7 repair-history lines.
- Repair: one row for "Audible air leak", `notRepaired`, by Kiranya Punukollu (maintenanceService).

Check the packages installed:

```bash
/opt/ps-consumer/venv/bin/python -c "import pika, requests, pymssql; print('packages OK')"
```

If `pip install` fails on `pymssql`, install the build tools and try again: `sudo apt install build-essential freetds-dev python3-dev`.

---

## Step 5: Settings file

```bash
sudo mkdir -p /etc/ps-consumer
sudo cp /tmp/platform-science/debian/env.example /etc/ps-consumer/env
sudo nano /etc/ps-consumer/env
```

Fill in `PS_CLIENT_ID`, `PS_CLIENT_SECRET`, `PS_AMQP_VHOST` (and `PS_QUEUE` if Platform Science gave you one), `SQL_SERVER` (name or IP from step 2), `SQL_PASSWORD` (ps_svc) and `TASK_SQL_PASSWORD` (TaskUser). Save with Ctrl+O, Enter, then Ctrl+X.

Lock it down (only root and the service can read it):

```bash
sudo chown root:psconsumer /etc/ps-consumer/env
sudo chmod 640 /etc/ps-consumer/env
```

---

## Step 6: Run the connection check

```bash
sudo -u psconsumer bash -c 'set -a; . /etc/ps-consumer/env; set +a; /opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_check.py'
```

Good output:

```
1 Platform Science token     PASS  token received, expires in 3600s
2 Platform Science queue     PASS  queue int.18.xxxx: 152 message(s) waiting
3 SQL data login             PASS  ps_svc on CnySQL1/DBA: PSRawMessage has 0 row(s)
4 SQL Task logging           PASS  test line written to TaskExecutionLog for task 19

All checks passed - ready to start the service.
```

The check takes nothing off the queue. Its only write is one test line in TaskExecutionLog.

| FAIL on | Usually means |
|---|---|
| 1 token, HTTP 401 | Client ID / secret wrong |
| 1 token, connection error | HTTPS 443 blocked (step 2) |
| 2 queue, ProbableAuthenticationError / 403 | vhost wrong, or Platform Science hasn't enabled the client for AMQP |
| 2 queue, 404 / NOT_FOUND | Queue name wrong (set `PS_QUEUE`) |
| 2 queue, timeout | Port 5671 blocked (step 2) |
| 3 SQL data login, Login failed | ps_svc password in the file doesn't match step 3 |
| 3 SQL data login, Invalid object name | `01_PSRawMessage_Create.sql` not run |
| 4 SQL Task logging | TaskUser password wrong |

The queue line also warns if other consumers are already attached. If Platform Science's own test program is still connected, messages get split between the two, so stop it.

---

## Step 7: First run in the foreground (watch it work)

```bash
sudo -u psconsumer bash -c 'set -a; . /etc/ps-consumer/env; set +a; /opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_consumer.py'
```

You'll see `Start Task`, `Connected to ... (N message(s) waiting)`, then it stores messages quietly. Leave it a minute, then in SSMS:

```sql
SELECT COUNT(*) AS Messages, MIN(ReceivedAt) AS First, MAX(ReceivedAt) AS Last
FROM DBA.dbo.PSRawMessage;

SELECT EventType, COUNT(*) AS Messages
FROM DBA.dbo.PSRawMessage
GROUP BY EventType ORDER BY Messages DESC;

SELECT TOP 5 EventType, ReceivedAt, Payload
FROM DBA.dbo.PSRawMessage ORDER BY PSRawMessageID DESC;

-- Parsing (Processed: 0 waiting / 1 parsed / 2 error / 3 inspection already loaded)
SELECT EventType, Processed, COUNT(*) AS Messages
FROM DBA.dbo.PSRawMessage GROUP BY EventType, Processed ORDER BY EventType, Processed;

SELECT TOP 20 InspectionDate, EquipmentID, EquipmentType, InspectionMoment, DriverFirstName, DriverLastName,
       IsSafe, NumberOfDefects, NumberOfMajorDefects, City, StateOrProvince
FROM DBA.dbo.PSInspection ORDER BY InspectionEndUTC DESC;
```

Press **Ctrl+C** to stop it. It writes a `Stopping.` status line and End Task. The messages it already stored stay; anything not yet stored stays on Platform Science's queue.

---

## Step 8: Install and start the service

```bash
sudo cp /tmp/platform-science/debian/ps-consumer.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ps-consumer
sudo systemctl status ps-consumer          # "active (running)"
```

It now starts at boot and restarts itself 30 seconds after any crash.

Day-to-day commands:

```bash
sudo journalctl -u ps-consumer -f          # live log (Ctrl+C to leave)
sudo journalctl -u ps-consumer --since today
sudo systemctl restart ps-consumer         # after changing /etc/ps-consumer/env or the script
sudo systemctl stop ps-consumer
```

Clean up the copy in /tmp: `rm -rf /tmp/platform-science`

---

## Step 9: Check it from SQL (as with the other tasks)

Every 15 minutes (`STATUS_EVERY_MIN`, changed from 60 on 2026-10-29) the service writes a status line with counts and updates TaskHeader:

```sql
-- Latest status (OK / WARNING / FAILED; STOPPED after a clean stop)
SELECT * FROM DBA.dbo.TaskHeader WHERE taskNumber = 19;

-- Recent log lines
SELECT TOP 50 * FROM DBA.dbo.TaskExecutionLog WHERE TaskNumber = 19 ORDER BY 1 DESC;
```

- **OK**: connected, messages stored, nothing went wrong in the hour.
- **WARNING**: a reconnect or a rejected (unreadable) message in the hour. Details are in TaskExecutionLog.
- **FAILED**: SQL writes failing, the token site failing, or not connected at status time. Messages are **not lost**; they stay on Platform Science's queue until stored.
- **TaskHeader not updated for more than 45 minutes** means the service isn't running. Check `systemctl status ps-consumer`.

---

## Inspection queries

```sql
-- Inspections per day, with defects
SELECT InspectionDate, COUNT(*) AS Inspections,
       SUM(CASE WHEN NumberOfDefects > 0 THEN 1 ELSE 0 END) AS WithDefects,
       SUM(CASE WHEN IsSafe = 0 THEN 1 ELSE 0 END) AS NotSafe
FROM DBA.dbo.PSInspection GROUP BY InspectionDate ORDER BY InspectionDate DESC;

-- Open defects right now (each defect once, current status including later repair updates)
SELECT EquipmentID, EquipmentType, ComponentName, DefectDescription, IsMajor, CurrentStatus,
       FirstSeenLocal, ReportedByFirstName, ReportedByLastName,
       LastSeenLocal, LastSeenByFirstName, LastSeenByLastName, SeenOnInspections, DaysSinceFirstSeen,
       LastRepairUpdateLocal, LastRepairUpdateBy, LastRepairComment
FROM DBA.dbo.vPSInspectionDefectStatus
WHERE IsOpen = 1
ORDER BY IsMajor DESC, FirstSeenLocal;

-- Every driver who reported / saw one defect, with their comment
SELECT I.InspectionEndLocal, I.InspectionMoment, I.DriverFirstName, I.DriverLastName,
       D.Comment, D.Status, D.Active,
       CASE WHEN ROW_NUMBER() OVER (PARTITION BY D.DefectID ORDER BY I.InspectionEndUTC) = 1 THEN 'First report' ELSE 'Seen again' END AS Sighting
FROM DBA.dbo.PSInspectionDefect D
JOIN DBA.dbo.PSInspection I ON I.InspectionID = D.InspectionID
WHERE D.DefectID = '<defect id>'
ORDER BY I.InspectionEndUTC;

-- Full repair trail for one unit
SELECT RepairUpdatedAtLocal, ComponentName, DefectName, RepairStatus, RepairComment, RepairOrder, UserName, UserRole
FROM DBA.dbo.PSInspectionRepairEvent
WHERE EquipmentID = '2602T'
ORDER BY RepairUpdatedAtLocal;

-- Units with no inspection in the last 7 days (needs a unit list to compare to, e.g. TrailerAssetInfo)
```

Times are stored twice: `...UTC` as Platform Science sends them, and
`...Local` in Eastern time (`LOCAL_TIMEZONE`, default America/Toronto).
`InspectionDate` is the local date the inspection finished.

Fields not broken out (checklist template, annotations text, asset history,
media links beyond the first) are still in `PSRawMessage.Payload` for that
inspection (`PSInspection.PSRawMessageID`).

## Running the parser by hand

The service parses every minute. By hand (same settings):

```bash
# parse everything waiting
sudo -u psconsumer bash -c 'set -a; . /etc/ps-consumer/env; set +a; /opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_parse.py'

# after a fix: put rows that failed (Processed = 2) back and parse them again
sudo -u psconsumer bash -c 'set -a; . /etc/ps-consumer/env; set +a; /opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_parse.py --retry-errors'
```

## How it handles problems

- **SQL down:** the message is put back on the queue, and the service waits and retries (up to every 60 s). Nothing is acknowledged until it's in the table.
- **Same message twice** (normal after a reconnect): stored once (unique `MessageKey`), counted as a duplicate.
- **Unreadable message** (not JSON): rejected without requeue. It goes to Platform Science's dead-letter queue if they have one, and its first 200 bytes are logged as a WARNING.
- **Token expiry:** refreshed 2 minutes early on the live connection; reconnects if the broker needs it.
- **Network drop:** reconnects with backoff (2, 4, 8 … up to 60 s).
- **Parse problem** (a field in an unexpected format): that raw row is marked Processed = 2, a WARNING is logged, and the rest carry on. Receiving is never affected.
- **Same inspection sent again** as a Create: kept raw, not loaded twice (Processed = 3).
- **Inspection Update:** replaces the stored inspection, defects and repair history in one transaction, if it's at least as new; an older copy is kept raw only (Processed = 3).
- **Repair for an inspection that was never received** (e.g. from before the service started): still stored in `PSInspectionRepairEvent`; the view shows it with `InspectionReceived = 0`.
- **Open defect listed again on a later inspection** (same defect ID): stored on both inspections with each driver, counted once in the view.
- **Check once real data is in** whether Platform Science does carry defects forward (rows here = yes):
  `SELECT DefectID, COUNT(DISTINCT InspectionID) FROM DBA.dbo.PSInspectionDefect GROUP BY DefectID HAVING COUNT(DISTINCT InspectionID) > 1;`

## Settings (in /etc/ps-consumer/env)

| Setting | Default | |
|---|---|---|
| `STATUS_EVERY_MIN` | 15 | Minutes between status lines / TaskHeader updates (60 before 2026-10-29). Messages themselves arrive continuously. |
| `PARSE_EVERY_SEC` | 60 | Seconds between parse passes (0 = store raw only) |
| `LOCAL_TIMEZONE` | America/Toronto | For the `...Local` columns |
| `PS_PREFETCH` | 10 | Messages in flight at once |
| `SQL_SERVER` | CnySQL1 | Name or IP |
| `TASK_NUMBER` | 19 | |

Restart the service after changing anything: `sudo systemctl restart ps-consumer`.

## Unit numbers (added 2026-10-29)

Platform Science sends `2366`; TMT and the PM / annual safety tables use `2366T`. The inspection tables keep both:
`EquipmentID` (as sent), `AssetNumber` (as VehicleAssetInfo / TrailerAssetInfo have it: `2366`, `208TK`) and
`TMTUnitNumber` (as PMDue / AnnualSafety / OpenWorkOrders have it: `2366T`, `208TK`), plus
`UnitSource` (Vehicle / Trailer) and `UnitMatch` saying how they were matched.

1. **SSMS, CnySQL1 / DBA:** run `sql/07_PS_UnitMatch.sql`. The last two results show the match counts and every
   unit with its TMT number; Not found / Ambiguous / Check type sort first.
2. **SSMS:** run `sql/08_PS_AddJobStep_UnitMatch.sql`. It lists the job's steps at the end.
2b. **SSMS:** run `sql/09_PS_DefectStatus_Confirm.sql` (the defect status view). Its last result lists defects marked
   repaired that drivers are still reporting.
3. **Debian:** copy the new `ps_parse.py` to `/tmp/platform-science/` (as for the install), then:
   ```bash
   sudo cp /tmp/platform-science/ps_parse.py /opt/ps-consumer/ps_parse.py
   sudo chown root:psconsumer /opt/ps-consumer/ps_parse.py && sudo chmod 640 /opt/ps-consumer/ps_parse.py
   sudo systemctl restart ps-consumer && systemctl status ps-consumer --no-pager
   ```
   After every parse pass that loads something, the parser runs `usp_PSMatchUnits`. If that fails (e.g. 07 not run),
   it logs one WARNING to Task 19 and carries on parsing; the rows are matched on a later pass.

```sql
SELECT UnitMatch, COUNT(*) FROM dbo.PSInspection GROUP BY UnitMatch;
SELECT EquipmentID, EquipmentType, COUNT(*) FROM dbo.PSInspection WHERE UnitMatch IN ('Not found','Ambiguous','Check type') GROUP BY EquipmentID, EquipmentType;
```

## Logging: one run per day (2026-10-30)

A status line every 15 minutes under one never-ending run was too much. Now:
- **TaskHeader:** updated every `STATUS_EVERY_MIN` (15) with today's totals and OK / WARNING / FAILED. No log line.
- **Task log:** the start and connect lines, every warning and error, a "Last 60 min: …" summary only when something
  happened (`LOG_EVERY_MIN`), and a "Day total" line at midnight.
- **Runs:** End Task and Start Task at midnight (`DAILY_RUN=1`), so the intranet shows one row per day, the way it does
  for the other tasks. A restart still ends the run and starts a new one.

To install:
1. **SSMS:** run `sql/10_PS_TaskHeader_Schedule.sql`. It changes the schedule text from "Every 60 min".
2. **Debian:** copy the new `ps_consumer.py` to `/tmp/platform-science/`, then:
   ```bash
   sudo cp /tmp/platform-science/ps_consumer.py /opt/ps-consumer/ps_consumer.py
   sudo chown root:psconsumer /opt/ps-consumer/ps_consumer.py && sudo chmod 640 /opt/ps-consumer/ps_consumer.py
   sudo systemctl restart ps-consumer
   ```
   `LOG_EVERY_MIN` and `DAILY_RUN` default to 60 and 1, so `/etc/ps-consumer/env` needs no change.

## Not done yet (next step)

- Parsers for the other event types: send the spec and a sample of each, like the Inspection one.
- Retention: how long to keep raw rows. Watch the table's growth in the first week:
  `EXEC DBA.dbo.sp_spaceused 'dbo.PSRawMessage';`

## Testing done

Code tested here with stand-ins for Platform Science and SQL Server. Tested cases:
- the Inspection Create sample parsed into 1 inspection, 2 defects and 5 repair rows, with local times right in summer and winter
- the same inspection received twice (loaded once)
- an Update replacing the inspection, and an older out-of-order Update ignored
- a repair event loaded, the same one again ignored, and one for an inspection never received
- the status view's logic (run in SQLite): a defect carried onto a second inspection is shown once, with first and last driver; current status takes the newer of repair and inspection
- bad and incomplete inspections (marked as parse errors)
- store, duplicate, bad JSON and no-ID messages
- a dropped connection and reconnect
- SQL down (message requeued, FAILED)
- a clean stop (STOPPED + End Task)

It hasn't been run against the real Platform Science queue or CnySQL1; step 6 is that test.

## 2026-11-02: confirmation time = start of the inspection (09)

Checked against Platform Science's own screen (trailer 478, gaskets, RO BEL-45110): Platform Science shows "Driver
Acknowledgment: Repaired 10/28 3:56 PM". Peter Donohoe's post-trip of 15:56–15:57 no longer listed the defect, and its
raw message doesn't mention it at all. Platform Science drops an acknowledged defect rather than sending the
acknowledgement, so the "Not listed" rule is the acknowledgement.

`ConfirmedAtLocal` now takes that inspection's **start** time, to match Platform Science, and the new
`ConfirmedOnMoment` says which inspection it was (pre / inter / post-trip). Re-run `sql/09_PS_DefectStatus_Confirm.sql`.

No pull API: the Platform Science specs only describe the three queue events (Inspection Create, Update, Repair). There
is nothing to request a defect's status with; ask Platform Science if a REST API exists, should it ever be needed.

## 2026-11-02: LastChecked stuck at midnight (ps_consumer.py)

`UpdateTaskHeaderStatus` stores the RunStamp it's given as `TaskHeader.LastChecked`. The service passed the start of the
day's run (midnight since the daily-run change), so LastChecked read 00:00:00 all day. The intranet reads LastChecked
for the stale check, so it showed "stopped" while messages kept arriving (LastFileDate 11:52). The service now sends
the time of each update. Install: copy `ps_consumer.py` to `/opt/ps-consumer/` (root:psconsumer, 640) and
`sudo systemctl restart ps-consumer`.

## 2026-11-02: TMW driver at inspection time (11)

`sql/11_PS_TMWDriver_View.sql` creates `dbo.vPSInspectionTMW`, with TMWLegRule, TMWLegNumber, TMWMove, TMWOrder,
TMWLegStart, TMWLegEnd, TMWTractor, TMWTrailer, TMWDriverID, TMWDriver and TMWMatch. It finds the OrderLegs leg on the
inspected unit:
- running at the inspection time;
- or, for a pre-trip, the next leg within 12 h;
- or, for a post- or inter-trip, the leg that ended in the 6 h before.

TMWMatch compares the Platform Science username with the TMW driver ID (both LLLFFF), then the name. The script adds
an OrderLegs index on [Trailer]. Run it after 07, 09 and orders-reporting 04k. Its last results show the matches by
rule, trailer 479, and 20 mismatches to check.

## 2026-11-02: Platform Science on driver vs inspector (answer to our question)

- **`inspector`:** the user signed in to the DVIR app who did the inspection. Always filled in; use it for who did the
  inspection.
- **`driver`:** the in-truck ELD's current driver when the inspection is submitted. Only filled while that user is in a
  driving status: Driving, On Duty (Driver), Yard Moves.
- **Empty `driver`:** in On Duty (Not Driver), Sleeper Berth or Off Duty, `driver` is empty and the ID is the all-zeros
  GUID ("no current driver at submit time"). They're adding this to the Inspection Create documentation.
- **Trailer 474, Oct 28:**
  - Edward Brown, pre-trip from tractor 2353, in Yard Moves: driver filled in.
  - Cody Iversen, inter-trip and post-trip from tractor 2654, On Duty (Not Driver): driver empty. Expected; not a
    co-driver case.
- **`interTrip`:** a valid inspection moment.

Our handling was already right: the `InspectedBy*` columns use the driver, else the inspector. `DriverLoggedIn` = 0 means
"no driving status at submit", not "not logged in"; the handoff wording is fixed. Platform Science also knows which
tractor a trailer was inspected from (the device logs, and probably the message's `forEquipment` section, which the
parser doesn't read yet).

### Hooked tractor for trailer inspections (11, 2026-11-02)
The tractor a trailer was hooked to isn't in the message (checked on 474, Oct 28: empty routing key, subject = the
trailer, empty asset history). `vPSInspectionTMW` now works it out:
- `HookedTractor`: the tractor the same tablet user inspected nearest in time, within 60 min.
- When the trailer has no TMW leg of its own, that tractor's leg gives the TMW driver and order (`TMWLegRule` =
  'Via tractor').

Expect 474 on Oct 28 to show 2353 for 02:57 and 2654 for 17:20 and 18:13, matching Platform Science's device logs.
Re-run 11.


## 2026-11-03: Duty status and Login queues (12)

Two more Platform Science streams, on the same connection as the inspections:

| Stream | Queue | Event types | Table |
|---|---|---|---|
| Duty status | `int.1.<client id>` | `dutystatus.add` / `.delete`, `pcymchange.add` / `.delete`, `intermediatelog.add`, `annotation.add` | `PSDutyStatus`, `PSDutyAnnotation` |
| Login | `int.7.<client id>` | `logininitiated.add`, `login.add`, `logout.add` | `PSLogin` |

Views: `vPSDriverLog` (the current log: deleted / inactive / edited-away changes dropped, each status with its end
and duration), `vPSDriverStatusNow` (one row per driver), `vPSUnitDriverNow` (who is logged in to each power unit).

**Install:**
1. **Platform Science onboarding.** Email integrationcases@platformscience.com and ask them to set up the Duty
   Status (`int.1`) and Login (`int.7`) queues for our client ID. Until they do, the service skips those queues:
   it logs `Queue int.1.<id> (duty status) not available yet ... skipped` once a day as INFO and checks again
   every hour, so nothing needs restarting once they're live. Task 19 stays OK meanwhile.
2. **SQL:** run `sql/12_PS_DutyStatus_Login_Create.sql` in SSMS on CnySQL1 (admin). Safe to re-run.
3. **Debian server:** copy `ps_consumer.py`, `ps_parse.py` and `ps_check.py` to `/opt/ps-consumer/`, then
   `sudo systemctl restart ps-consumer`.
4. **Check:** run the connection check (Step 6). It now lists `2a` (inspections, must PASS), `2b` (duty status)
   and `2c` (login); `WAIT` on 2b / 2c means Platform Science hasn't created that queue yet.
5. **Log:** the Task 19 log shows one `Connected to ..., queue int.N... (<stream>), N message(s) waiting` line per
   live queue. The hourly summary line now also counts `duty status`, `annotation(s)` and `login event(s)`.

**Settings (optional):** `PS_QUEUES` (comma-separated) replaces the whole queue list; `QUEUE_RECHECK_MIN`
(default 60) is how often a missing queue is checked again. `PS_QUEUE` still sets the inspections queue.

**How the events are stored:**
- **One row per event**, never updated. An edit to a duty status arrives as a new `dutystatus.add` with
  `OriginalChangeID` = the edited change; a delete as `dutystatus.delete` for the same `ChangeID`. The views work
  out what is current; the tables keep the whole history.
- **Annotations** come both as `annotation.add` events and inside the status events' `annotations[]`; each is
  stored once (`AnnotationID`).
- **Type spelling:** Platform Science's login spec spells the header type `transporation`; both spellings parse.
- **PC / YM sample:** Platform Science's sample has the fields at the top level, not under `data`; both parse.
- **Odometer** `-1` means unknown and is stored as NULL. `StateCode` is ISO 3166-2 (`CA-ON`).
- **`PowerUnit`** is the bare unit number as on the tablet (like `PSInspection.EquipmentID`): `VehicleAssetInfo`
  form, not TMT's `2366T`.
- **Retention:** Platform Science keeps unconsumed messages 7 days, so the service must not be stopped longer.

**Tested** with Platform Science's samples for every event type (saved in `samples/duty-login/`), through
`ps_parse.py --test` and a parse batch against a fake SQL connection: 3 duty status rows, 2 annotations (one from
the PC/YM event's `annotations[]`), 2 login rows, the misspelt type parsed, and a repeat marked already loaded.
The queue handling was tested with a fake broker (missing queue skipped, logged once, others consumed). Not yet
tested against the live queues, which don't exist until onboarding.

**Next, once real data is in:** use the login stream for "who was in the truck" (more exact than the TMW leg in
`vPSInspectionTMW`), and the duty status for hours / drive time on the intranet.

## 2026-11-03: City names cleaned (ps_parse.py, 13)
`.Prescott` and `Prescott` showed as two places. The parser now cleans City on inspections, duty status and
logins: leading / trailing punctuation and spaces stripped, inner spaces collapsed, and an all-lower / ALL-UPPER
name title-cased (`carver` → `Carver`). To fix rows already loaded: copy the new `ps_parse.py` to
`/opt/ps-consumer/`, `sudo systemctl restart ps-consumer`, THEN run `sql/13_PS_DutyLogin_Reparse.sql`. It empties
PSDutyStatus / PSDutyAnnotation / PSLogin and puts their raw messages back to Processed = 0, so the service
rebuilds them with clean names within a minute or two (nothing is lost: the raw messages stay). Inspection
cities get a punctuation-only fix in place.

## 2026-11-04: Availability and Violations queues (14, 15)

| Stream | Queue | Event types | Tables |
|---|---|---|---|
| Availability (hours left) | `int.8.<client id>` | `availability.v1`, every 15 min per working driver and on each duty status change | `PSDriverAvailability` (one row per driver, current), `PSDriverAvailabilityRuleSet`, `PSDriverDailyTime` (per driver per log day) |
| Violations | `int.2.<client id>` | `violations.add` / `.delete`, `violations.probable.add` / `.update` / `.delete` | `PSViolationEvent` (history), `PSViolation` (current state), `PSViolationRange` |

Views: `vPSDriverAvailability` (one row per driver: driving / shift / cycle time left as h:mm, must-stop-by time,
today's totals, open violations) and `vPSViolation` (labels, open / probable / warning flags).

**Install:**
1. Ask Platform Science (integrationcases@platformscience.com) to set up the Availability (`int.8`) and Violations
   (`int.2`) queues for our client ID, along with duty status / login if not done yet. Missing queues are skipped
   and checked hourly, as before.
2. SSMS on CnySQL1 (admin): `sql/14_PS_Availability_Violations_Create.sql`, then
   `sql/15_PS_AddJobStep_PurgeRaw.sql` (adds the raw purge as the last step of *Nightly Annual Safety Refresh*).
3. Debian: copy `ps_consumer.py`, `ps_parse.py`, `ps_check.py` to `/opt/ps-consumer/`, then
   `sudo systemctl restart ps-consumer`. The connection check now lists 2a-2e (inspections, duty status, login,
   availability, violations).

**How they're stored:**
- **Availability is a snapshot, not history.** Each event replaces the driver's row if it is at least as new
  (by `lastCalculatedAt`); an older one arriving late is ignored. All rulesets are kept in
  `PSDriverAvailabilityRuleSet`; the main row carries the active one (`isRuleSetActive`, else the first).
- **Time spans** (`[d.]hh:mm:ss[.fffffff]`, can be negative) are stored as whole seconds in `...Sec` columns.
  NULL = not applicable to that ruleset (e.g. no daily limits under some rulesets).
- **Raw purge:** availability is about 100 messages a day per working driver, and the tables keep only the latest,
  so `usp_PSPurgeRaw` deletes PARSED raw availability messages older than 14 days, nightly. Nothing else is purged.
- **Violations:** every event is kept in `PSViolationEvent`. `PSViolation` keeps one row per violation id and
  probable / actual (Platform Science replaces a probable one with a new actual one once the data arrives); a delete
  sets `Deleted = 1` and keeps the details. `violationType` is stored as sent (their sample has `WorkshiftDriving`,
  the spec `WorkShiftDriving`); the view's labels ignore case.

**Tested** with Platform Science's samples (`samples/duty-login/availability_sample.json`,
`violation_probable_add_sample.json`): spans convert correctly (`1.12:00:00` = 129,600 s, `3.05:08:41` = 277,721 s,
`-00:05:00` = -300 s); an older availability event leaves the current row alone; a repeated violation event is
"already loaded"; a delete marks the violation deleted. Not yet tested against live queues.

## 2026-11-04: One-minute breadcrumbs, and one GPS view for both feeds (16)

Queue `int.17.<client id>`, event `vehicleposition.update.v1`: one GPS point a minute per powered truck, with
drivers and their duty status, trailers, ignition, GPS / ECM speed and odometer, ECM fuel and idle.

**Decision: new tables, joined with PeopleNet in one view** (not loaded into `PNetGPSData`):
- **Different feed:** a continuous stream through this service, vs. daily PeopleNet CSV files through
  `Import-GPSData.ps1` (Task 16). Mixing them would mean two writers on one table with different dedup rules.
- **Different shape:** adds device serial, trailers, duty status, fuel, idle, 7-decimal positions, seconds; has
  no place name (`Location`) or GPS quality. `PNetGPSData`'s varchar(6) keys and minute times don't fit it.
- **Volume:** ~10x PeopleNet's rows.
- **Both will run side by side** (PeopleNet is part of Platform Science now, so the CSVs may stop later), so
  `dbo.vGPSPosition` gives reports one source with `PNetGPSData`'s column names plus `Source` ('PS' / 'PNet').
  A PeopleNet point is left out when the same truck has breadcrumbs that day around its time; PeopleNet still
  fills earlier days and hours the breadcrumbs don't cover.

**Tables:**
- `dbo.PSVehiclePosition`: the breadcrumbs. **Parked trucks are thinned**: with the ignition off and not moving,
  one point is kept every 15 minutes (or when it moves more than 50 m). Every minute with the ignition on or
  moving is kept. `POSITION_PARKED_EVERY_MIN` in `/etc/ps-consumer/env` (0 = keep everything).
- `dbo.PSVehiclePositionDay`: per truck per day, first / last breadcrumb, received and stored counts.

**Reports switched to `vGPSPosition`** (re-run both, in order, after 16):
- `imports/service-drivers/03_ServiceDriverShiftCheck_View.sql`: new `[GPS Source]` (PS, PNet or PNet+PS).
- `imports/service-drivers/04_ServiceDriverShiftGPS_View.sql`: new `[Source]`, `[Trailer]`, `[Duty Status]`.
- Intranet GPS pages: see `HANDOFF_ForIntranet_GPS_Breadcrumbs.md`.

**Install:**
1. Ask Platform Science to set up the one-minute breadcrumb queue (`int.17`) for our client ID.
2. SSMS on CnySQL1 (admin): `sql/16_PS_VehiclePosition_Create.sql` (after 14), then the two service-driver
   views above. 16 also replaces `usp_PSPurgeRaw`: the nightly step (script 15) now also deletes PARSED raw
   breadcrumb messages after 3 days. It never deletes breadcrumb rows unless `@PositionRetainDays` is passed.
3. Debian: copy `ps_consumer.py`, `ps_parse.py`, `ps_check.py`; add `POSITION_PARKED_EVERY_MIN=15` to
   `/etc/ps-consumer/env` (optional, 15 is the default); `sudo systemctl restart ps-consumer`.

**Sizing:**
- **Queue:** Platform Science's queue holds 100,000 messages. At one a minute per truck that's roughly 11 hours for
  150 trucks, so the service must not be down longer than that.
- **Table:** about 100,000 points a day fleet-wide before thinning; roughly half after (parked time is most of the
  day). Plan for several GB a year in `PSVehiclePosition`; `@PositionRetainDays` on `usp_PSPurgeRaw` can cap it
  later (e.g. edit the job step to `EXEC dbo.usp_PSPurgeRaw @RetainDays = 14, @PositionRetainDays = 400;`).

**Assumptions to check on the first real data:**
- `vehicleNumber` is the same bare unit number PeopleNet uses (`160`, `2001`), and drivers' ELD usernames are
  the same IDs as PeopleNet's `DRIVER_ID` (`SINSAN`), so `ServiceDriverMap.PNetDriverID` matches both.
- Trailer numbers come bare (`479`), not TMW's `479TK`.

**Tested** with Platform Science's sample and a sequence of nine points through the writer (fake SQL): moving and
first-parked points kept, parked points 1 and 8 minutes later thinned, kept again at 15 minutes and after a 110 m
move; a repeat and a point with no GPS fix stored nothing. Not yet tested against the live queue or SQL.
