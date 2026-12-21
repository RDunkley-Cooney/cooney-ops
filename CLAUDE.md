# Cooney ops data: imports, checks, exports and the Intranet

Cooney Transport Ltd. (bulk tankers, Belleville ON). One repo for both halves of the work:
- **Data side**: imports, exports, checks and scheduled tasks into SQL Server (`imports/`, `checks/`, `exports/`, `tasks/`).
- **Intranet**: the PHP site (`intranet/`), which reads that data.

Until December 2026 these were two separate Claude chats (the "Data chat" and the "Intranet chat") that passed
HANDOFF_ForIntranet_*.md / REPLY_ToIntranet_*.md notes between them. Those files are history now. Change both
sides in one go, and keep a short HANDOFF note only when Rob needs to brief someone.

## Environment
- **CnySQL1** (same server as "SQL1"): SQL Server 2012. Main database `DBA`, also `TMWAMS` (TMT maintenance).
  **Write SQL that also runs on SQL Server 2008**: no LAG / LEAD, OFFSET / FETCH, TRY_CAST / TRY_CONVERT, IIF,
  CONCAT, FORMAT, CREATE OR ALTER, STRING_AGG. Use DROP + CREATE (`IF OBJECT_ID(...) IS NOT NULL DROP ...; GO`),
  ROW_NUMBER, ISNUMERIC, FOR XML PATH.
- **SRVSQL**: TMW (Transit_Live), SQL 2008, read through the linked server `SRVSQL_Reporting`. Read with NOLOCK.
- **SYSTEMS-PC**: Windows 10, PowerShell **5.1** (no `??`, no ternary, no `Mandatory=$true` in unattended
  scripts). Imports live in `C:\PS1` (Unblock-File after copying), data in `C:\Imports\...`, shared module
  `C:\Imports\Lib\CooneyImport.psm1`. Scheduled by Windows Task Scheduler / SQL Agent.
- **lamp** (Debian, 192.168.64.20): Apache + PHP on port 8080, site in `/var/www/intranet`; Python loaders
  (Platform Science, PeopleNet OI, SpeedGauge, Ontario 511) as systemd services, secrets in `/etc/<name>/env`.
  A Flask app `hotspot-map` on port 80: leave it alone.

## Logins (names only; passwords are never written anywhere in this repo)
| Login / user | Used by |
|---|---|
| `import_svc` | imports (DPAPI file `C:\Imports\sqlcred.xml`) |
| `TaskUser` | Task logging (DPAPI file `C:\Imports\taskcred.xml`) |
| `reporting_svc` | SQL Agent jobs / exports |
| `report_ro` | Intranet read-only pages |
| `fuel_editor` | Intranet edit pages (Fuel, Lists, Customer Rates, Payroll, Move button) |
| `pto_upload` | Intranet upload pages (reuse it for new upload pages) |
| `ps_svc` | Platform Science consumer |
`report_ro` and `fuel_editor` are database **users**, not roles: GRANT to them directly. Every new object the
Intranet reads needs its GRANT in the same script.

## Hard rules
- Never write a password, key or token into a file, script, log or message. Credentials stay in DPAPI files,
  `/etc/.../env` files, or the Intranet config outside the docroot.
- Fuel card numbers: show only the last 6 digits on screen.
- Fuel card PINs: only through `usp_FuelCardPinSet` / `usp_FuelCardPinGet` (encrypted); never logged, never
  in files or messages. The DB master key password is typed by Rob, never saved.
- Never store Stinson lock combinations or gate codes (the importer cuts them off addresses).
- Cooney Transit (Stinson account 62861) is a different company: its fuel is never loaded.
- **Never run DDL or data changes on the servers yourself.** Read-only queries for checking are fine (use a
  read-only login). Changes go in a numbered script that Rob runs in SSMS.
- PHP: show errors to users with `safe_err($e)`, never `$e->getMessage()`.

## Conventions
- **Scripts:** numbered per area (`imports/fuel-yard/sql/24_...sql`, then `24b_`, `24c_` for fixes), safe to
  re-run, start with `USE [DBA]; GO`, end with a quick check SELECT. A header comment says what it does and
  the order to run it in.
- **Delivery:** a `DEPLOY_NOTES_<yyyymmdd>_<topic>.md` per change: run order, grants, what Rob copies where,
  a check query. Copy only changed files on deploys (a full zip copy can overwrite server-only config).
- **Logging:** every routine (import, export, cleanup, refresh proc) logs to the shared Task tables
  (TaskHeader / TaskDetails / TaskExecutionLog / TaskFileLog, FeedRun) through CooneyImport.psm1 or the
  `usp_TaskLog*` procs. Next free task number: check `SELECT MAX(TaskNumber) FROM dbo.TaskHeader`.
- **Raw data:** keep at most 3 days once processed; unprocessed raw is kept.
- **Fuel:** one table, `dbo.FuelTransaction` (Source + Direction), never a table per supplier. Store every cost
  component a source gives (subtotal, each tax, unit price) as its own column; reports do the maths.
- **Data Health checks:** one row in `dbo.DataHealthCheck`; CheckSql returns ItemType, ItemID, ItemDate,
  Message (one line, include the date / amount that makes it this problem). More than MaxItems = "Broken".
  No page change needed for a new check.
- **Feed expectations:** `dbo.FeedExpectation` (Kind File / Table, Match pattern, interval, due days).
- **Checks over completeness:** Rob prefers checks that include everything; he removes items himself.
- **Intranet look:** navy / amber, CSS variables; dates like "Mon, Jan 6, 2026"; separate Date and Time
  columns; decimals matched to the column's `decimal(x,y)`. PDO with `pdo_dblib`: bound parameters arrive
  as strings, so `CAST(:x AS int)` where an integer is needed. Match existing pages; no new libraries.
- **Communication:** brief. Rob reports bugs by pasting errors or query output.

## Layout
- `imports/<feed>/`: the import (PS1 or Python), `sql/` scripts, DEPLOY_NOTES, samples.
- `checks/`: data-coverage, data-health, feed-deliveries.
- `exports/`: TMW / TMT refreshes (orders-reporting, annual-safety).
- `tasks/`: cleanup / backup scripts and the Task table scripts.
- `intranet/`: the PHP site as it is in `/var/www/intranet` (config with passwords excluded).
- `db/live/`: object definitions scripted from CnySQL1 (the truth when a script and the server disagree).
