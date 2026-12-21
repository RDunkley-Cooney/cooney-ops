# HANDOFF — GPS Import + Ops Reports portal

Everything built in the "GPS data to SQL" chat: the PNet GPS CSV import (PowerShell → SQL Server), the shared import log tables, and the PHP "Ops Reports" portal on the Debian server. Attach this file plus the folder contents to the new chat.

## First thing to do in the new chat

**Convert `Import-GPSData.ps1` to the new Task-framework logging style, using `imports/fuel/Import-FuelTaxData.ps1` (+ `FuelImport_Summary_for_Reuse.txt`) as the template.**

Note on how this arrived: the last request in the old chat was "update to new format", sent with the Fuel summary and script attached. It was misread there as "change the Fuel script", and a couple of wrong clarifying questions were asked before the user said stop. The likely intent is GPS → Fuel-style logging (the Truck/Driver/Gate/Fuel imports already log to TaskHeader / TaskDetails / TaskExecutionLog; GPS and the portal still use `dbo.ImportLog`). **Confirm this with the user in one line before starting.**

Decisions that conversion forces, to ask up front:
1. **Task number.** GPS needs its own TaskNumber and a TaskHeader row before its first run. The Fuel summary lists 1, 2, 3, 5, 6, 7 as used; project notes put Gate on 7 and Truck on 15, so the table needs reconciling before picking a number.
2. **Duplicate drill-down.** Today every skipped duplicate row is stored in `dbo.ImportLogDuplicates` and shown on the portal's Run Detail page. Task logging only lists the first `$MaxDuplicateDetail` (10) per file in TaskExecutionLog, so the drill-down goes away unless ImportLog/ImportLogDuplicates is kept alongside. (The Fuel summary says ImportLog is "no longer used" by that task and is kept for Truck/GPS, so the tables stay either way.)
3. **Portal Import Reports.** They read `dbo.ImportLog`. If GPS stops writing there, the Daily Summary / Recent Runs / Run Detail pages lose their GPS data. Decide: keep dual logging, or repoint the portal at the Task tables.
4. **File handling differences to settle:** GPS moves files to Processed/Failed under their original name (timestamp suffix only on collision); Fuel prefixes `yyyyMMdd_HHmmss_` and strips old prefixes on retry. GPS truncates VehicleNumber/DriverIDAlpha to 6 chars silently; the Fuel convention skips identity fields that are too long, with a warning.

What carries over from the Fuel template: param block with defaults and nothing Mandatory; Task config block; Write-Log / Write-TaskDetail / Set-TaskHeaderStatus / Format-Duration; the Write-Warning override; no local text log; status OK/WARNING/FAILED and exit code 0/1; spec-driven typed DataTable; normalized `Get-RowKey` dedupe; one WARNING summary per file with the first 10 duplicates listed. Differences for GPS: CSV not xlsx (`Import-Csv`, no ImportExcel), 9–12k rows per file, several files per run, no totals row.

## Environment and conventions
- Windows PowerShell 5.1 (no `??`), SQL Server 2008-safe T-SQL (`ROW_NUMBER()` not OFFSET/FETCH, no `CREATE OR ALTER`). Project notes now list the import target as database `DBA` on `CnySQL1` (SQL Server 2012); keep 2008-compatible syntax anyway.
- Data load login `import_svc`, DPAPI credential `C:\Imports\sqlcred.xml` (created by `New-SqlCredentialFile.ps1` as the same Windows account the scheduled task runs as; cannot be copied between accounts or machines).
- Folder `C:\Imports\GPS` with `Processed\` and `Failed\` created automatically. Scheduled Task (or SQL Agent CmdExec): `powershell.exe -NoProfile -ExecutionPolicy Bypass -File <path>\Import-GPSData.ps1`.
- `$SqlServer`, `$Database` and paths in the files are placeholders (`YourSqlServer`, `YourDatabaseName`); the user's real values were set on the server, not in these copies.

## GPS import design (`imports/gps/Import-GPSData.ps1`)
Source: PNet "GPS Location" CSV, e.g. `GPS Location-Tanks November 14 2025.csv` (9,432 data rows, 66 vehicles; timestamps `M/d/yyyy H:mm`; percent/duration columns present but unused).

| CSV column | → `dbo.PNetGPSData` |
|---|---|
| VEHICLE_ID | VehicleNumber varchar(6) |
| DRIVER_ID | DriverIDAlpha varchar(6) |
| DRIVER_NAME | DriverName varchar(50) |
| TIMESTAMP | GPSDateTime, plus GPSDate (date) and GPSTime (`HH:mm`) |
| GPS_SPEED_MPH / ENGINE_SPEED_VALUE | GPSSpeed / ECMSpeed (int) |
| GPS_ODOMETER_VALUE / ENGINE_ODOMETER_VALUE | GPSOdometer / ECMOdometer decimal(11,1) |
| HEADING, IGNITION_STATE, GPS_QUALITY, LOCATION | Heading(15), Ignition(3), GPSQuality(10), Location(150) |
| LATITUDE / LONGITUDE | Latitude decimal(9,6) / Longitude decimal(10,6) — **new columns**, added by `01_Add-LatLong-Columns.sql` |
| (script) | ImportDateTime |

Not imported: VEHICLE_NAME (only used by the exclusion rule), TERMINAL, Textbox4, ENGINE_FUEL_USED_VALUE, ENGINE_IDLE_VALUE, FUEL_TANK_1/2_PERCENT.

Rules:
- **Exclusion:** skip a row when VEHICLE_ID is blank **and** VEHICLE_NAME is one of `Vehicle_Name`, `Vehicle Chevy`, `Vehicle Training`, `Vehicle Dodge`, `Vehicle Instinct` (list in `$ExcludedVehicleNames`). A blank VEHICLE_ID with any other name is imported with NULL VehicleNumber.
- **Duplicates:** key = `VehicleNumber, DriverIDAlpha, GPSDateTime, GPSSpeed, ECMSpeed, Heading, Location` — the same seven fields as the user's legacy cleanup (`DELETE ... WHERE id NOT IN (SELECT MIN(ID) ... GROUP BY` those seven). Same vehicle + timestamp is allowed when any of the seven differs. Checked against the DB (one parameterized lookup scoped to the file's date range and vehicle list) and against earlier rows in the same file; matches are skipped, not inserted. Keys are normalized so CSV and SQL values compare equal.
- Load: typed pass → `SqlBulkCopy`, batch 5000, empty strings → NULL. A parse error fails the whole file (moved to `Failed\`), not just the row.
- Logging today: one `dbo.ImportLog` row per file (Success / Failed, or a `NoData` row when a run finds no files) with RowsInFile / RowsImported / RowsSkippedExcluded / RowsSkippedDuplicateDb / RowsSkippedDuplicateFile, error text, machine, account. `Write-ImportLog` returns the new LogID (`SCOPE_IDENTITY()`); every skipped duplicate goes to `dbo.ImportLogDuplicates` (type `AlreadyInDb` / `WithinFile`, a one-line summary and a JSON blob of the key fields). A logging failure is a warning, never fatal.

Sample facts: the Nov 14 file has 0 placeholder rows and 230 in-file duplicate rows (202 duplicate keys). Because the real files have no placeholder rows, **the exclusion rule has not been exercised on real data**; `samples/EDGECASE_placeholder-vehicles_SYNTHETIC.csv` (synthetic, labelled) should give 3 excluded + 2 imported.

## SQL objects and grants
Run order: `01_Add-LatLong-Columns.sql` → `02_Create-Import-Login.sql` → `03_Create-ImportLog-Table.sql` → `05_Create-ImportLogDuplicates-Table.sql` → `portal/ops-reports/sql/04_Create-Report-Login.sql` (04 lives with the portal; it needs 05 to exist first). Edit the database name and passwords in each.

| Login | Grants |
|---|---|
| `import_svc` (shared by all imports) | INSERT+SELECT `PNetGPSData`; INSERT `ImportLog`; INSERT+SELECT `ImportLogDuplicates`. No UPDATE/DELETE/ALTER. SELECT is needed because `SqlBulkCopy` reads destination metadata — column-scoped SELECT gives "Cannot access destination table". |
| `report_ro` (portal, read-only) | SELECT `ImportLog`, `vw_ImportDailySummary`, `ImportLogDuplicates` |

`dbo.ImportLog` has a persisted `RunDate` column and an index on (ImportName, RunDate); `dbo.vw_ImportDailySummary` rolls it up by import and day (dropped and recreated, no `CREATE OR ALTER`).

## Ops Reports portal (`portal/ops-reports/`)
Plain PHP, no framework. Pages: `index.php` (home, two tiles: Import Reports, Customer Summary), `imports/index.php` (menu + last-run status per import), `imports/daily-summary.php`, `imports/recent-runs.php` (filters, 50/page via `ROW_NUMBER()`), `imports/run-detail.php?id=<LogID>` (full error text and the stored duplicate rows, columns taken from the JSON so other imports work unchanged). Style in `assets/style.css` (system fonts, status pills).

Live deployment on 192.168.64.20 (Debian, Apache):
- Portal at `http://192.168.64.20:8080/`, vhost `ops-reports.conf` (`Listen 8080`, `DocumentRoot /var/www/portal`). `BASE_URL` is empty; Customer Summary tile links to `http://192.168.64.20/`.
- PHP → SQL Server via `pdo_dblib` (FreeTDS, `php-sybase`); DSN `dblib:host=<server>:1433;dbname=DBA`.
- **The live copy differs from the zip:** `config.php` was moved to `/etc/ops-reports/config.php` (`root:www-data`, 640) and `includes/functions.php` line 2 was changed to `require_once '/etc/ops-reports/config.php';`. The zip still has the relative path and a placeholder `config/config.php`. A blanket `cp -r` from the zip silently reverted both once (the site then failed with "Adaptive Server is unavailable … (YourSqlServer)"). **Deploy single changed files only.**
- Project notes say the live portal has grown since (telematics hub, GPS and Truck reports). Treat this zip as the early baseline, not the current source.

hotspot-map (the existing Customer Summary app, not part of this work but touched):
- Flask under Gunicorn on `127.0.0.1:8000`, proxied at `/` on port 80 by Apache; systemd unit `hotspot-map.service` (`Restart=always`); `geocode-warmup.service` + timer for the geocode cache.
- Its folder was moved from `/var/www/hotspot-map` to `/var/www/portal/customer-reports`. Both units were edited to the new path; the venv had to be rebuilt (a moved venv keeps stale shebangs → status 203/EXEC). `requirements.txt` lacked `gunicorn`, so it was installed separately (add it to the file). `Environment="HOME=..."` added to the unit to silence a gunicorn control-socket permission error. Confirmed working: 200 OK, 26,534 rows loaded.
- It cannot be mounted under a subpath: its JS calls root-absolute URLs (`fetch('/api/meta')`, `href="/map"` etc.). That is why the portal runs on a separate port instead of at `/`.

## Lessons learned
- `pdo_dblib` sends bound parameters as quoted strings: `DATEADD(DAY, -:days, …)` fails ("Operator equals minus, type equals varchar"). Wrap in `CAST(:x AS INT)`; same for `ROW_NUMBER()` bounds.
- `SqlBulkCopy` needs full-table SELECT; a plain parameterized INSERT does not.
- `CREATE OR ALTER` is 2016+; `CREATE VIEW` must be first in its batch (drop and recreate instead).
- DPAPI credential files only open for the account and machine that created them.
- A sandbox/redeploy that overwrites `config.php` or `functions.php` breaks the live site quietly; check `grep -n config.php includes/functions.php` after any deploy.
- The ImportLog INSERT permission error ("INSERT permission was denied on 'ImportLog', database 'DBA'") means the grant ran in the wrong database or the user was never created in that database.
- A `sed` that "did nothing" is usually a pattern that does not match; match a distinctive substring and `grep` afterwards.

## Open items
- The GPS → Task framework conversion above (and its four decisions).
- Server housekeeping not yet done: `sudo systemctl reset-failed hotspot-map`; delete `/etc/systemd/system/hotspot-map.service~`; create `/var/www/.cache/pip` owned by www-data (pip cache warning); `/var/www/portal/customer-reports` sits inside the portal docroot tree (harmless, since it is only reached through the proxy, but it can be moved out if the two unit files are edited again).
- The LocationIQ API key sits in plain text in `geocode-warmup.service` and was pasted into the old chat; worth rotating.
- Duplicate detail rows exist only for runs after the updated script was deployed (LogID 264 and earlier show counts only).
- Task Scheduler / SQL Agent job for GPS: confirm which runs it and that the account matches the credential file.

## Files
```
HANDOFF_GPS_Summary.md
imports/gps/
  Import-GPSData.ps1                      current script (ImportLog + duplicate detail logging)
  New-SqlCredentialFile.ps1               one-time DPAPI credential creator
  01_Add-LatLong-Columns.sql
  02_Create-Import-Login.sql              import_svc + per-table grants
  03_Create-ImportLog-Table.sql           ImportLog + vw_ImportDailySummary
  05_Create-ImportLogDuplicates-Table.sql
  DEPLOY_NOTES.md                         setup steps 1–8 + reporting queries
  samples/GPS_Location-Tanks_November_14_2025_EXCERPT.csv   70 real rows incl. 10 duplicated readings and 20 with drivers
  samples/EDGECASE_placeholder-vehicles_SYNTHETIC.csv       5 synthetic rows for the exclusion rule
portal/ops-reports/                       early-baseline portal source (see caveats above)
```
Already in the project and not repeated here: `imports/fuel/*` (template script, summary, samples), `imports/truck/*`, `imports/driver/*`, `imports/gate/*`. The full 9,432-row GPS CSV was not copied (1.7 MB); the excerpt covers the logic.

## Update 2026-10-09 (consolidation chat) - converted to the Driver/Truck "new format"
Supersedes "First thing to do in the new chat" and the logging description above. Rob confirmed the conversion and chose **Task 16** (`ImportGPSData`).
- Logs to the Task framework on SQL1 as TaskUser; ImportLog / ImportLogDuplicates no longer written (GPS was the last writer, so the portal's Import Reports pages stop receiving data; tables left in place). Duplicate drill-down replaced by one summary warning per file plus the first 10.
- File handling now matches the other imports: `yyyyMMdd_HHmmss_` prefix on move; VEHICLE_ID / DRIVER_ID over 6 chars skipped with a warning; filename must start with `GPS Location`. Defaults `CnySQL1` / `DBA`.
- GPS data rules unchanged: 7-field dedup key, placeholder exclusion list, NULL (not zero) for blank numbers, untrimmed text, timestamp parse failure fails the file.
- Tested in PowerShell 7 vs the old script: 121,536 values, 0 differences, same duplicate counts; plus edge cases. Not yet run against a live SQL Server or on PS 5.1.
- Table schema confirmed 2026-10-09 against the live INFORMATION_SCHEMA output (all 17 columns match `$GpsColumnSpec`); saved as `PNetGPSData_Create.sql`.
- Before first run: TaskHeader row for Task 16, real `$TaskSqlPassword`, run `PNetGPSData_Index.sql` and `Grant-GPSPermissions.sql`.
- Decided (Rob): in-file duplicate readings log as INFO, so routine runs finish OK; rows already in the table are still a WARNING.
- The portal is out of scope here (consolidated elsewhere).
