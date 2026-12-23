# Cooney ops data: imports, checks, exports and the Intranet

Cooney Transport Ltd. (bulk tankers, Belleville ON). One repo for both halves of the work:
- **Data side**: imports, exports, checks and scheduled tasks into SQL Server (`imports/`, `checks/`, `exports/`, `tasks/`).
- **Intranet**: the PHP site (`Intranet/`, capital I), which reads that data.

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
  The fuel yard import (Task 31, "SQL Import ProFuel - Daily") runs **every 3 hours**, not hourly as older notes say (Rob, 2026-12-23: keep it).
- **lamp** (Debian, 192.168.64.20): Apache + PHP on port 8080, site in `/var/www/intranet`; Python loaders
  (Platform Science, PeopleNet OI, SpeedGauge, Ontario 511) as systemd services, secrets in `/etc/<name>/env`.
  A Flask app `hotspot-map` on port 80: leave it alone.

## Logins (names only; passwords are never written anywhere in this repo)
| Login / user | Used by |
|---|---|
| `import_svc` | imports (DPAPI file `C:\Imports\sqlcred.xml`) |
| `TaskUser` | Task logging (DPAPI file `C:\Imports\taskcred.xml`) |
| `reporting_svc` | SQL Agent jobs / exports |
| `report_ro` | Intranet reads: `get_pdo()` (also the login check and permission lookups) |
| `fuel_editor` | Intranet's general edit login: `get_pdo_fuel()` (Fuel, Lists, Payroll, Payables, IT, Days off, Rates via `get_pdo_rates()`, Move button, ...). Despite its name and the comment in functions.php, it is not limited to FuelPrice |
| `access_editor` | Intranet access tables: `get_pdo_access()` (AppUsers LastLoginDate, admin tool, card order, PageHit, UserReportTask) |
| `gate_editor` | Intranet Gate company cross-reference saves: `get_pdo_gate()` |
| `pto_upload` | Intranet upload pages (PTO rebate, washes): `PTO_DB_USER`; reuse it for new upload pages |
| broker-pay delete login | `payroll/brokers/repeat-delete.php` only (`BROKERPAY_DB_USER`, EXECUTE on `usp_DeleteBrokerPaySettlement`) |
| `ps_svc` | Platform Science consumer |
`report_ro` and `fuel_editor` are database **users**, not roles: GRANT to them directly. Every new object the
Intranet reads needs its GRANT in the same script.

## Hard rules
- Never write a password, key or token into a file, script, log or message. Credentials stay in DPAPI files,
  `/etc/.../env` files, or the Intranet config (`/etc/intranet/config.php` when it exists, else
  `Intranet/config/config.php`, which `.htaccess` blocks from the web; never commit either).
- Fuel card numbers: show only the last 6 digits on screen. Exception (Rob, 2026-12-23): the Fuel Cards page
  (`Intranet/fuel/cards/`) shows full numbers on purpose; limit who has access to it instead.
- Fuel card PINs: only through `usp_FuelCardPinSet` / `usp_FuelCardPinGet` (encrypted); never logged, never
  in files or messages. The DB master key password is typed by Rob, never saved.
- Never store Stinson lock combinations or gate codes (the importer cuts them off addresses).
- Cooney Transit (Stinson account 62861) is a different company: its fuel is never loaded.
- **Before changing a deployed script (PS1, psm1, Python, PHP), confirm the repo copy is the live one.** On 2026-12-23 the
  repo's `Import-FuelYard.ps1` was older than the one in `C:\PS1`, and replacing it dropped the Esso invoice step. The SQL
  objects were compared with the server on 2026-12-21; the scripts never were. Ask Rob for a snapshot
  (`tools/Export-LiveSnapshot.ps1`) or the live file, compare, commit the live version first, then change it. Every deploy
  step that replaces a file starts with a dated backup of the old one.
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
- **Intranet includes:** every page starts with `require_once .../includes/functions.php`, which loads the
  config, `auth.php`, `errors.php` (`safe_err`), `csrf.php` and `fuel-net.php`, and enforces login: a page opts
  out with `define('SKIP_AUTH', true)` (login.php, refresh endpoints) or gets a JSON 401 with
  `define('API_ENDPOINT', true)`. CSRF tokens are added to every form and non-GET fetch automatically.
  `h()` escapes output. Don't add separate auth / CSRF / connection code to pages.
- **Intranet permissions** (`auth.php`): pages are keyed by `dbo.AppPages.PageKey`; a page calls
  `require_page_access('<key>')` (JSON endpoints: `require_page_access_json`). Access is **open by default**:
  a `UserPagePermission` row means *restricted* for that user, admins pass everything, and a user who holds
  roles (`AppRole` / `UserRole` / `AppRolePage`) is further limited to their roles' pages. A new page needs its
  AppPages row (a numbered `Intranet/sql/NNN_Register-...sql`). `require_page_access` also logs the hit
  (`PageHit`), ticks the user's checklist (`UserReportTask`) and adds the Notes button. `require_admin()` for
  admin-only pages.
- **Page notes:** `includes/page-notes.php` holds every page's Notes text in one heredoc (`=== key | Title |
  Subtitle`, `## heading`, `- bullet`, `Term :: definition`, `> tip`). A page with no block gets no Notes
  button. Update a page's block when its behaviour changes.
- **Filters / stats bar:** build them with `ui_filters()` / `ui_stats()` from `includes/ui.php` (look in
  `assets/ui.css`, `assets/ui.js`); older pages still have hand-written markup.
- **Intranet look:** navy / amber, CSS variables (`--navy`, `--amber`, `--accent`, ... in `assets/style.css`;
  `includes/theme.php` swaps them per user, so use the variables, not hard-coded colours); dates like "Mon, Jan 6, 2026" (`date('D, M j, Y')`; there is no shared helper, and the old `format_dt()` in
  functions.php prints `Y-m-d H:i`, so don't use it on new pages); separate Date and Time
  columns; decimals matched to the column's `decimal(x,y)`. PDO with `pdo_dblib`: bound parameters arrive
  as strings, so `CAST(:x AS int)` where an integer is needed. Match existing pages; no new libraries.
- **Communication:** brief. Rob reports bugs by pasting errors or query output.

## Layout
- `imports/<feed>/`: the import (PS1 or Python), `sql/` scripts, DEPLOY_NOTES, samples.
- `checks/`: data-coverage, data-health, feed-deliveries.
- `exports/`: TMW / TMT refreshes (orders-reporting, annual-safety).
- `tasks/`: cleanup / backup scripts and the Task table scripts.
- `Intranet/`: the PHP site as it is in `/var/www/intranet` (config with passwords excluded). Its own numbered
  SQL is in `Intranet/sql/`; `Intranet/README.md` covers the lamp setup.
- `db/live/`: object definitions scripted from CnySQL1 (the truth when a script and the server disagree).
