# SpeedGauge Loader (Task 29) - Deploy Notes

Loads SpeedGauge speeding data (SpeedGauge RESTful API v1.45, sgapi.speedgauge.net) into CnySQL1 / DBA every hour:
speeding incidents, driver Safety Scores (monthly, 350-850), Cooney's fleet score against other Canadian fleets, and the
summary reports. It runs on the Debian server as a systemd timer, the same way as the Ontario 511 loader.

## Files

| File | Run where | What |
|---|---|---|
| `sql/01_SpeedGauge_Tables.sql` | CnySQL1 / DBA (admin) | tables and the loader's grants (`import_svc`) |
| `sql/02_SpeedGauge_Views_Procs.sql` | CnySQL1 / DBA (admin) | views, purge procedure, read grants (report_ro / reporting_svc) |
| `sql/03_TaskHeader_Row_SpeedGauge.sql` | CnySQL1 / DBA | TaskHeader row 29 (stops if 29 is taken) |
| `sql/04_SpeedGauge_Upgrade_20261112.sql` | CnySQL1 / DBA (admin) | only if 01 was run before the 2026-11-12 update: drops the 3 changed tables while they're empty |
| `sg_loader.py` | Debian `/opt/speedgauge/` | the loader (one run, then exits) |
| `sg_check.py` | Debian `/opt/speedgauge/` | check: login, what the account has, report samples, SQL, Task logging |
| `debian/sg-loader.service`, `.timer` | Debian `/etc/systemd/system/` | hourly |
| `debian/env.example` | Debian `/etc/speedgauge/env` | settings, including the SpeedGauge login |

## Deploy

1. **SQL (CnySQL1):** run 01, 02, 03. The loader uses `import_svc`, like the other imports.
2. **Debian:**
   ```bash
   sudo useradd --system --no-create-home --shell /usr/sbin/nologin speedgauge
   sudo mkdir -p /opt/speedgauge /etc/speedgauge
   sudo cp sg_loader.py sg_check.py /opt/speedgauge/
   sudo python3 -m venv /opt/speedgauge/venv
   sudo /opt/speedgauge/venv/bin/pip install requests pymssql
   sudo cp debian/env.example /etc/speedgauge/env
   sudo nano /etc/speedgauge/env      # SG_USERNAME, SG_PASSWORD, SQL_PASSWORD (import_svc), TASK_SQL_PASSWORD (TaskUser)
   sudo chown root:speedgauge /etc/speedgauge/env && sudo chmod 640 /etc/speedgauge/env
   ```
   - The SpeedGauge password goes **only** in `/etc/speedgauge/env`. Ask SpeedGauge support for an API-only user if you'd
     rather not use a person's login.
   - The SQL and TaskUser passwords are the same as in `/etc/on511/env`.
3. **Check:**
   ```bash
   sudo -u speedgauge bash -c 'set -a; . /etc/speedgauge/env; set +a; /opt/speedgauge/venv/bin/python /opt/speedgauge/sg_check.py'
   ```
   - It prints the customer alias. Put it in `SG_CUSTOMER` (needed for the fleet score).
   - It lists each group's **scheduled reports** (type, frequency, how many, date range). SpeedGauge only serves reports
     it has already generated. If a group shows nothing, schedule at least the **daily incident** report (and
     driver-incident if you want the driver on each incident) on the SpeedGauge website.
   - It saves the newest report of each kind in `/var/tmp/sg_samples/`. **Send those CSV files to the Data chat**: the
     summary reports' columns aren't in the API guide, so they're stored column by column until I've seen them.
4. **First run in the foreground:**
   ```bash
   sudo -u speedgauge bash -c 'set -a; . /etc/speedgauge/env; set +a; /opt/speedgauge/venv/bin/python /opt/speedgauge/sg_loader.py'
   ```
   - Loads the groups, drivers, latest scores and fleet score, then the first 100 reports (newest first, back 400 days)
     and the first 40 drivers' 12-month score history. Each later hourly run carries on until it has caught up.
5. **Start the timer:**
   ```bash
   sudo cp debian/sg-loader.service debian/sg-loader.timer /etc/systemd/system/
   sudo systemctl daemon-reload && sudo systemctl enable --now sg-loader.timer
   systemctl list-timers sg-loader.timer --no-pager     # next run
   journalctl -u sg-loader -n 50 --no-pager             # last runs
   ```

## How it runs

- **Every hour**, the jobs that are due (`dbo.SpeedGaugeFeed`):
  - **Daily:** groups (with names), drivers, every driver's latest score, the fleet score (12 months).
  - **Score history:** each driver's 12 months, once per driver, 40 drivers a run until all are done.
  - **Reports, every 6 hours:** each group's report list. Any report not loaded yet (back 400 days: everything
    SpeedGauge keeps) is fetched as CSV, up to 100 a run, newest first. The first backfill (about 930 reports, group
    176515) takes about 10 hourly runs. A failed report is retried on the next pass.
- **driver-incident** (daily, weekly, monthly) -> `SpeedGaugeIncident`:
  - One row per vehicle + time. The three reports repeat the same events; each is stored once, and the weekly /
    monthly ones catch anything a daily one missed.
  - Driver name, `ReportedDriverID` (= the TMW driver ID as sent, e.g. `lewtim`), `TMWDriverID` (upper case),
    SpeedGauge driver ID, speed, limit, `OverLimit`, km/h, heading, location text, latitude / longitude, map link.
- **summary** (daily, weekly, monthly) -> `SpeedGaugeVehicleSummary`: per truck, % of observations speeding (all,
  highway, city), top speeds, km driven, observation / incident counts, and the period's worst incident.
- **driver-trend** (weekly, monthly) -> `SpeedGaugeDriverTrend`: per driver, % speeding, average km/h over, km driven,
  incidents and observations (city / highway). "2655-No DriverID" rows are kept with the unit in `NoDriverVehicle`.
- **Times** are US/Eastern, as on the reports. "-" and "n/a" are stored as NULL; the "median" line is skipped.
- **Raw CSV:** kept in `SpeedGaugeReport.Content` for 400 days, so anything can be re-parsed later without calling the API.
- **Task 29 logging:** TaskHeader every run, warnings and errors in TaskExecutionLog; the first run after midnight writes
  Start Task, a summary of yesterday (incidents, vehicles, reports), the purge, End Task.
- **Purge:** incidents, summaries and trends older than 3 years.

## 2026-11-12: after the first check

- The short driver URLs return 404 for this login: drivers and scores now use `/api/customer/ALIAS/...`
  (`SG_CUSTOMER` must be set).
- SpeedGauge driver IDs go over 2 billion: bigint. The reports' `driver_id` is the TMW driver ID (DUNROD, GOOTER), so
  the views use it directly; the PeopleNet ID comes from DriverAssetInfo by TMW ID.
- Typed tables for the summary and driver-trend reports (from the 8 samples); all 8 samples parse with no skipped rows.
- **Deploy:** run `sql/04`, then `sql/01` and `sql/02` again. Copy the new `sg_loader.py` and `sg_check.py` to
  `/opt/speedgauge/` and replace the `REPORT_*` lines in `/etc/speedgauge/env` with the ones in `env.example`
  (or delete them: the defaults are the same). Run the check again, then the first run.

## For the Intranet (once data is in)

- `dbo.vSpeedGaugeIncident`: incidents with driver name, TMW driver ID, PeopleNet driver ID (DriverAssetInfo by TMW ID),
  speed, limit, `OverLimit`, heading, location, position and map link.
- `dbo.SpeedGaugeVehicleSummary` / `dbo.SpeedGaugeDriverTrend`: per truck / per driver speeding by day, week, month.
- `dbo.vSpeedGaugeDriverScoreNow` / `vSpeedGaugeDriverScore`: latest / monthly driver scores with the fleet percentiles.
- `dbo.SpeedGaugeFleetScore`: Cooney against Canadian fleets by month.
- `dbo.vSpeedGaugeFeedStatus`: last success per job, IsStale.
- SELECT is granted to report_ro and reporting_svc. I'll write the full handoff after the first real load.

## Not checked here

- The workspace can't reach sgapi.speedgauge.net. The parsing was checked on the 8 real report samples (all rows read,
  positions on every incident); the login and re-login against a mock server; the score and list responses against the
  API guide's examples.
- The SQL hasn't been run against SQL Server.
- The driver list and score URLs (customer-prefixed) are from the API guide; the re-run check confirms them.
