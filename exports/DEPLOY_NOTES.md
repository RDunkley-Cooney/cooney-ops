# Nightly Orders → SQL 2012 Reporting Table

Replaces `Export-QueryToExcel.ps1` and the Lamp-server transfer entirely.
Pure T-SQL from here on — no PowerShell, no Task Scheduler, no SSH, so the
whole class of console-hang/permission issues that pipeline hit doesn't
apply to this one.

## Deploy order

1. **`00_ReportingServiceAccount_Create.sql`** — run on **CnySQL1**. Creates
   `reporting_svc`, a dedicated login that will own this job (and future
   report-only jobs pulling from SRVSQL). Fill in a real password.

2. **`02_SourceLogin_Create.sql`** — run on **SRVSQL**. Uses `report_ro`, an
   **existing** login that was already there with exactly the right grants
   (`SELECT` on the view, `orderheader`, and `company` — confirmed via
   `sys.database_permissions` before writing this, so no new grants
   needed). This script just resets its password to a known value, since
   whatever was set before wasn't documented anywhere we could find — the
   first linked-server attempt failed specifically because of that. Fill
   in a real password (placeholder: `REPLACE_WITH_REAL_PASSWORD`). Skip
   this step entirely if `report_ro`'s current password turns out to
   already be known/documented somewhere.

3. **`01_LinkedServer_Create.sql`** — run on **CnySQL1**. Creates a **new,
   dedicated** linked server named `SRVSQL_Reporting`, rather than reusing
   the pre-existing `SRVSQL` linked server. Reason: `SRVSQL`'s catalog
   (default database) turned out to be hardcoded to `TEST_Transit_Live`,
   not production `Transit_Live` — confirmed via
   `SELECT name, product, provider, data_source, catalog FROM sys.servers
   WHERE name = 'SRVSQL';`. That's what was causing the persistent
   `Cannot open database 'TEST_Transit_Live'` errors, independent of the
   `report_ro` login's own password or default database. Fixing it in
   place would mean dropping and recreating `SRVSQL`, which would wipe its
   existing login mappings and anything else relying on it — not worth
   that risk. `SRVSQL_Reporting` points at the correct `Transit_Live`
   catalog from the start, is scoped to just `reporting_svc`
   (`@locallogin = N'reporting_svc'`, never `NULL`), and touches nothing
   about the existing `SRVSQL` linked server. Fill in the same password
   from step 2. Ends with a query confirming the catalog landed on
   `Transit_Live`, then a smoke test.

4. **`03_LookupTables_Create.sql`** — run on **CnySQL1**, same database as
   `dbo.ExportLog`. Creates and populates `dbo.ShipperMap` /
   `dbo.ConsigneeMap` / `dbo.BillToMap` — these replace the VALUES lists
   that used to be embedded in the PowerShell script's query. **One
   assumption I made:** `'LAFBAT'` appeared in the original ConsigneeMap
   section of the embedded query with the exact same values as its
   ShipperMap row — I've kept both (it's a valid key in each table), but
   if that was actually a copy-paste mistake in the original script rather
   than a real dual-use ID, delete the `ConsigneeMap` row for it.

5. **`04_OrdersReporting_Create.sql`** — run on **CnySQL1**. Creates the
   reporting table. **Column data types are assumptions** — the script's
   header comment has the `INFORMATION_SCHEMA.COLUMNS` query to run against
   SRVSQL and verify/adjust before go-live, especially the decimal
   precision on `[Line Haul Revenue]`, `[Fuel Surcharge]`, `[Total Weight]`,
   `[Billed Miles]`, and whether `[Delivery Month Only]` is really text.

6. **`05_RefreshProc_Create.sql`** — run on **CnySQL1**. Creates
   `dbo.usp_RefreshOrdersReporting`.

7. **`06_CreateAgentJob.sql`** — run on **CnySQL1**. Creates the nightly
   job, owned by `reporting_svc`. Adjust `@database_name = N'DBA'` in the
   job step if `dbo.OrdersReporting`/`dbo.ExportLog` actually live in a
   different database than assumed.

## Driver / equipment columns (Pickup and Delivery)

Nine columns on `dbo.OrdersReporting`: a single `[Trailer]` (pickup and
delivery trailers are always the same; the proc takes the delivery leg's and
falls back to the pickup leg's), plus `Pickup` and `Delivery` versions of
`Tractor`, `DriverID`, `DriverName`, `Drv_Type`
(e.g. `[Pickup DriverName]`, `[Delivery Drv_Type]`). Mapping confirmed by
you; same source for both sets:

| Field | Source |
|---|---|
| Tractor | `legheader.lgh_tractor` |
| Trailer | `legheader.lgh_primary_trailer` |
| DriverID | `legheader.lgh_driver1` |
| DriverName | `manpowerprofile.mpp_firstname + ' ' + mpp_lastname` |
| Drv_Type | `manpowerprofile.mpp_type1` |

- **Which leg is which (my assumption):** Pickup = the order's first leg
  (earliest `lgh_startdate`); Delivery = its last leg (latest `lgh_enddate`).
  Single-leg orders show the same driver in both. One of each per order, so
  row counts don't change. Spot-check a multi-leg order against TMW.
- This replaces the earlier single set (`Tractor`, `Driver*`); `04a` drops
  those if they were already added.
- **Extra deploy steps:** run `02a_SourceGrants_Driver.sql` on **SRVSQL**
  (grants `report_ro` SELECT on `legheader` and `manpowerprofile`). If
  `dbo.OrdersReporting` already exists on CnySQL1, run
  `04a_OrdersReporting_AddDriverColumns.sql` (idempotent); otherwise
  `04_OrdersReporting_Create.sql` already includes the columns. Then re-run
  `05_RefreshProc_Create.sql` and `EXEC dbo.usp_RefreshOrdersReporting;`.
- Existing rows show NULL for the new columns until that next full reload.

## Permissions to check

- The `TSQL` subsystem runs a job step impersonating the job's **owner**
  login (`reporting_svc` here) — it does not need sysadmin or an Agent
  proxy for plain T-SQL steps, just the grants `00_ReportingServiceAccount_Create.sql`
  sets up (`db_datareader`/`db_datawriter`/`db_ddladmin` on `DBA`) plus the
  linked-server login mapping from step 3.
- The linked server's `rpc out` option needs to be on —
  `01_LinkedServer_Create.sql` sets it on `SRVSQL_Reporting` directly, so
  no separate check is needed for this job. (The pre-existing `SRVSQL`
  linked server is untouched by this deploy and isn't used by this job at
  all.)

## Adding future report-only jobs

`reporting_svc`, `report_ro`, and the `SRVSQL_Reporting` linked server are
all meant to be reused, not recreated, for each new nightly job pulling
read-only data from SRVSQL:
- On **SRVSQL**: `GRANT SELECT` to `report_ro` on whatever new
  table/view the next job needs.
- On **CnySQL1**: point the new job's queries at `OPENQUERY(SRVSQL_Reporting, ...)`
  (not the shared `SRVSQL` linked server — its catalog is pointed at
  `TEST_Transit_Live`) and set `@owner_login_name = N'reporting_svc'` on
  the new job, same as this one — the existing linked-login mapping and
  database role memberships already cover it, nothing new to configure
  per job.

## Annual Safety (TMT, scripts 07-12)

Two tables, loaded nightly by one Agent job (`Nightly Annual Safety Refresh`,
two steps), owned by `reporting_svc`:

- `dbo.AnnualSafety` - current status, one row per unit (matches the TMT
  "Annual Safety Due" report: Unit, Last Safety, Due %, Interval,
  Utilization, Utilization Balance, plus unit type, due date and a
  Due/Completed status).
- `dbo.AnnualSafetyHistory` - every Annual Safety work order section, with a
  Job Status of Open / Pending / Completed / Closed / Canceled.

**TMT's database (`TMWAMS`) is on CnySQL1 itself**, so there is no linked
server and no SRVSQL involvement for these jobs: the procs read `TMWAMS`
directly. TMT data only for now; TMW location gets added later.

**Everything below runs on CnySQL1.** Run in this order:

1. **`07_AnnualSafety_SourceGrants.sql`** - creates a `reporting_svc` user in
   `TMWAMS` and grants SELECT on `INTEGRATION_PMDUE_REPORT`, `PMHISTORY`,
   `ORDERSEC`, `ORDERS`, `VIEW_UNITS`. If a `report_ro` login exists on
   CnySQL1 it gets the same access (for ad hoc queries; the job does not use
   it). Requires `reporting_svc` to exist (script `00`).
2. **`08_AnnualSafety_Table_Create.sql`** - `dbo.AnnualSafety`.
3. **`09_AnnualSafety_RefreshProc_Create.sql`** - test with
   `EXEC dbo.usp_RefreshAnnualSafety;`, then check `dbo.ExportLog`
   (`ExportName = 'AnnualSafety'`).
4. **`11_AnnualSafetyHistory_Table_Create.sql`** - `dbo.AnnualSafetyHistory`.
5. **`12_AnnualSafetyHistory_RefreshProc_Create.sql`** - test with
   `EXEC dbo.usp_RefreshAnnualSafetyHistory;`, check `ExportLog`
   (`ExportName = 'AnnualSafetyHistory'`).
6. **`10_AnnualSafety_CreateAgentJob.sql`** - the job (drops and recreates it
   if it exists).

Make sure `USE [DBA]` is active (scripts 08-12 set it themselves, 07 uses
`TMWAMS`). If you already ran an earlier `07` against SRVSQL it failed or did
nothing useful; there is nothing to undo.

**Assumptions to verify - current status (`dbo.AnnualSafety`):**
- Source is `TMWAMS.dbo.INTEGRATION_PMDUE_REPORT`. (`INTEGRATION_PMDUE` was
  tried first but is only a due list: 92 rows, 13 Annual Safety, nothing
  below 80%. The `_REPORT` table had 355 rows, 164 Annual Safety, down to 2%.)
  Only the newest row per unit and component is loaded. **Check the row
  count and `[Unit Status]` mix after the first run** (`SELECT [Unit Status],
  COUNT(*) FROM dbo.AnnualSafety GROUP BY [Unit Status];`): 164 rows is about
  the number of active units, so this table may not include `REPORTS ONLY`
  units. If it does not and you want those too, the list has to be built from
  the PM schedule tables (`PMSCHED`) instead.
- Annual Safety = component code `000-004`, **all units and all unit
  statuses** (ACTIVE, REPORTS ONLY, INACTIVE...) that have an Annual Safety
  PM schedule, **all unit types**, due or not - filter on `[Unit Status]`,
  `[Unit Type]` (TANKER, TRAILER...) and `[Safety Status]` downstream. A unit
  with no Annual Safety schedule in TMT has no row.
- `[Safety Status]` is `Due` when Due % >= 91 (the report filter), else
  `Completed`. Change the threshold in script 09 (`@DueThreshold`).
- `[Utilization Balance]` = Interval - Utilization (365 - 341 = 24 in your
  screenshot).
- **Schedule:** `CREATEDON` on the sample rows was 09:30, so TMT may refresh
  this table around then. The job is set to 5:30 AM as a placeholder; move it
  after TMT's refresh.

**How the history is built:** `PMHISTORY` only has a row for 121 of 7,858
closed Annual Safety sections in your data, so it cannot be the history. The
work orders (`ORDERSEC` + `ORDERS` + `VIEW_UNITS`) are. `PMHISTORY` only
fills `[Due Date]`, `[Due % At Completion]` and `[Days Late]` where it has a
row (NULL otherwise).

**Job Status** (derived in script 12, in this order of precedence):

| Job Status | Rule |
|---|---|
| Canceled | order or section status CANCELED |
| Closed | order status CLOSED |
| Completed | order or section status COMPLETE, or the section has a completion date while the order is still open |
| Pending | order status PENDING |
| Open | everything else |

Your data showed these combinations (order / section): CLOSED/CLOSED 7,858;
OPEN/OPEN 31; CLOSED/CANCELED 12; CANCELED/OPEN 1; CLOSED/COMPLETE 1 (counts
as Closed). `[Completed Date]` = section completion date, else the order's
completion date, else its closed date. `[Previous Completed]` and
`[Days Since Previous]` are the unit's previous Completed/Closed safety,
computed here (not stored in TMT). `[Days Late]` = completion date - due
date, only where `PMHISTORY` supplied a due date. The "Completed" rule is my
reading of TMT's statuses; spot-check a unit you know against TMT, e.g.
`2003T` (last done 2025-10-31). Units missing from `VIEW_UNITS` show as
`ID <number>` rather than being dropped.

Both procs truncate + reload inside a transaction, so a failure leaves the
previous data in place. (The OrdersReporting proc does too since 2026-10-10 -- see the last section.)

## Trailer asset info (TMT, scripts 13-14)

`dbo.TrailerAssetInfo`, modeled on `dbo.VehicleAssetInfo` (no engine columns),
filled from TMT's `VIEW_UNITS` on CnySQL1. Run on CnySQL1:

1. **`13_TrailerAssetInfo_Create.sql`** - the table (`USE [DBA]` assumed).
2. **`14_TrailerAssetInfo_RefreshProc_Create.sql`** - test with
   `EXEC dbo.usp_RefreshTrailerAssetInfo;`, check `dbo.ExportLog`
   (`ExportName = 'TrailerAssetInfo'`) and `SELECT * FROM dbo.TrailerAssetInfo;`.
3. Re-run **`10_AnnualSafety_CreateAgentJob.sql`** - the job now has a third
   step for this (delete that block if you are not using the table yet).

Needs the `VIEW_UNITS` grant from script `07`.

**What the nightly load does (and nothing more):**
1. **Adds** a unit that is in TMT but not in the table, with all the TMT
   fields filled in. On the empty table the first run populates every
   TRAILER and TANKER unit, so there is no separate initial-load script.
2. **Sets `Active = 0`** on a unit that is active in the table but is no
   longer `ACTIVE` in TMT (or has disappeared from TMT).

It does **not** update any other field on an existing unit (those are looked
after in your other tool) and it **never reactivates** a unit - `Active` only
goes 1 -> 0 here. To bring a unit back, set `Active = 1` by hand; the load
leaves it alone unless TMT still shows it as not `ACTIVE`, in which case the
next run inactivates it again. A unit that exists only in your table (added
by hand, not in TMT) would be inactivated as "missing from TMT".
`[Refreshed At]` is when the row was added or last inactivated by the load;
`RowsExported` in `dbo.ExportLog` is units added plus units inactivated
(0 on a quiet night).

**What your data showed:** TYPE `TRAILER` (867 units) and `TANKER` (8) are
loaded (other types - TRACTOR, CAR, MISC, LOADER, PUT - are not). STATUS
values: REPORTS ONLY 749 trailers, ACTIVE 110 trailers + 7 tankers, INACTIVE 8,
plus 1 tanker REPORTS ONLY. `ACTIVECODE` is `Y` for every unit, so it is not
used.

**Assumptions to verify:**
- `[Active]` = 1 only when TMT status is `ACTIVE` (`REPORTS ONLY` and
  `INACTIVE` = 0). All statuses are still loaded, so you can filter.
- `[Owned]`: `COMPANYUNIT` Y -> `Company`, N -> `Not Owned`. Y/N is clearly a
  company-unit flag, but I am inferring that it means ownership.
- `[Axles]` replaces `[Model]` and is not loaded from TMT - it stays NULL for
  you to fill in by hand (the nightly load never touches it).
- `[Make]` holds TMT's make code (`RAGLA`, `BEDAR`, `TREMC`...), not a full
  name. A small code-to-name lookup table could be added later.
- Extra columns added beyond `VehicleAssetInfo`: `[Serial Number]` (VIN,
  populated) and `[In Service]` (populated). The raw TMT status is
  not stored; `[Active]` carries it.
  `LICENSE`, `CAPACITY` and `VENDOR` were mostly NULL in the sample so are
  not included.

## Which database each script runs in

Scripts `03`, `04`, `04a`, `05` and `08`-`14` begin with `USE [DBA];`, so they
land in `DBA` whatever database SSMS is connected to. `07` deliberately uses
`TMWAMS` (it only grants read access there); `00` and `06` switch to `master`
and `msdb`. `TMWAMS` is the TMT vendor database - nothing from this package
should be created in it except the `reporting_svc` / `report_ro` users and
their SELECT grants.

## Testing before relying on the schedule

```sql
EXEC dbo.usp_RefreshOrdersReporting;
SELECT TOP 20 * FROM dbo.OrdersReporting ORDER BY [Delivery Date Only] DESC;
SELECT TOP 5 * FROM dbo.ExportLog WHERE ExportName = 'OrdersReporting' ORDER BY LogID DESC;
```

## Retiring the old pipeline

Once the new job has run successfully for a night or two:

- **Disable, then delete, the Windows scheduled task** on the workstation
  (`Nightly Orders Export` / whatever you named it) — `Unregister-ScheduledTask
  -TaskName "Nightly Orders Export"`.
- `Export-QueryToExcel.ps1` and its log folder can stay on disk (harmless)
  or be removed — your call.
- On the Lamp server, `sqlexport`'s SSH key and the `/var/www/exports/`
  files are no longer written to by anything; remove them whenever
  convenient, no rush. Worth confirming first that nothing else (the PHP
  portal, another script) still reads `/var/www/exports/Orders.xlsx`
  before deleting it outright.

## Breaking changes

Whatever currently reads `Orders.xlsx` on the Lamp server will stop
getting updates once the old task is disabled — make sure the reporting
consumer (Power BI, SSRS, a portal page, etc.) is pointed at
`CnySQL1.DBA.dbo.OrdersReporting` before that happens.

### Asset table overrides (scripts 09 and 12)
`usp_RefreshAnnualSafety` and `usp_RefreshAnnualSafetyHistory` now LEFT JOIN
`dbo.TrailerAssetInfo` on `[Number]` = unit number. When the unit is found there:
- `[Unit Type]` = `TrailerAssetInfo.[Type]` (your corrected value, not raw TMT)
- `AnnualSafety.[Unit Status]` = `ACTIVE` / `INACTIVE` from `[Active]`

Units not in the asset table (tractors etc.) keep the raw TMT values. Re-run
scripts 09 and 12, then the two procs. The Agent job runs 13/14 (asset refresh)
after the safety steps, so brand-new units show raw values until the next night.

### History de-duplication (script 12)
History showed each work order 2-4 times. Fixed by de-duplicating VIEW_UNITS
by UNITID and collapsing multiple 000-004 sections on one work order to a
single row. Re-run script 12 and `EXEC dbo.usp_RefreshAnnualSafetyHistory;`.
Check: `SELECT [Work Order], COUNT(*) FROM dbo.AnnualSafetyHistory
GROUP BY [Work Order] HAVING COUNT(*) > 1;` should return nothing.

### History = one row per completed annual (script 12)
Completed/Closed work orders on the same unit within 90 days of an earlier one
are treated as one annual (earliest kept; change `@MergeDays` in the proc).
Filter `[Job Status] IN ('Completed','Closed')` for the completion history.
Only work orders still in TMT appear, so history starts when TMT does
(351T's earliest is 2018-03-23), not at purchase.

### History: REPAIR orders only (script 12) -- supersedes the two items above
TMT reuses one ORDERNUM across several `ORDERS` rows of different `ORDERTYPE`
(REPAIR, INVOICE, INDIRECT). Example: repair BEL-00023807 (closed) was billed
on INVOICE BEL-00023108 (open, `REFORDERID` = the repair's ORDERID). The
invoice carries a copy of the 000-004 section, so annuals showed as open and
duplicated. Script 12 now reads `ORDERTYPE = 'REPAIR'` only; the 90-day merge
is switched off (`@MergeDays = 0`). Re-run script 12 and the proc, then check
the history rows again.

### Owned standardized on 'Company' (scripts 14, 15)
`usp_RefreshTrailerAssetInfo` now inserts `Company` (was `Owned`) for company
units. Re-run script 14, then run script 15 once to convert existing rows.

## PMs Due (scripts 16-17)
- `dbo.PMDue`: one row per unit + PM component + meter, ALL components, from
  `TMWAMS.dbo.INTEGRATION_PMDUE_REPORT` (no new GRANT; script 07 already covers it).
- Report mapping: Activity = `[Activity]` (TMT ACTIVCODE, e.g. TANKER),
  PM Component Code = `[Component Code]` (000-005 = Trailer Service),
  Status = `[Unit Status]`, Group by Unit, sort `[Due %]` DESC.
- `[Unit Type]` / `[Unit Status]` come from `dbo.TrailerAssetInfo` when the unit
  is there (ACTIVE/INACTIVE); other units keep TMT values (OWNER OPER, REPORTS ONLY).
- Run 16, 17, then `EXEC dbo.usp_RefreshPMDue;`. Re-run script 10 to add the job
  step (it recreates the job as step 4 of `Nightly Annual Safety Refresh`).

## Order check tool (script 18)
`EXEC dbo.usp_CompareOrder @OrderNumber = '12345';` on CnySQL1 returns the order's
Line Haul Revenue, Fuel Surcharge, Billed Miles and Total Weight from the source
(unfiltered, via SRVSQL_Reporting) beside `dbo.OrdersReporting`, plus a
difference row. Run as sa or reporting_svc.

### Open work order flag on AnnualSafety (scripts 08, 09)
New columns: `[Open Work Orders]` (count of OPEN/PENDING REPAIR orders on the unit),
`[Latest Open WO]`, `[Open Since]` (oldest open), `[Annual On Open WO]` (Yes if an
open order has an unfinished Annual Safety section). Re-run 08 (drops and recreates
the table) and 09, then `EXEC dbo.usp_RefreshAnnualSafety;`. Orders left open for
years show up here too; COMPLETE-but-not-closed orders are not counted as open.

New column `[Open WO Shop]` on AnnualSafety: `ORDERS.SHOPID` of the latest open work order
(same re-run steps: 08, 09, then the proc).

## Open work order detail (scripts 19-20)
`dbo.OpenWorkOrders`: one row per OPEN/PENDING REPAIR order (any unit) with Work Order,
Status, Shop, Priority, Opened Date, Days Open (as of last refresh), Annual Section
Status (its 000-004 section, NULL if none), Sections, Work Items (section descriptions),
Created By, Last Modified/Modified By. Join to AnnualSafety on `[Unit]`. No new GRANTs
(ORDERS/ORDERSEC/VIEW_UNITS already covered by script 07). Run 19, 20, then
`EXEC dbo.usp_RefreshOpenWorkOrders;`. Re-run script 10 to add the job step (step 5).
No technician column: not on ORDERS/ORDERSEC.

`usp_RefreshOpenWorkOrders` strips control characters (e.g. CHAR(0)) from section
comments before concatenating them, because FOR XML rejects them. Re-run script 20.

Script 20 also creates `dbo.fn_StripRtf`, which converts RTF section comments
({\rtf1 ... CENTER HATCH \par }) to plain text for the Work Items column; sections
whose text ends up empty are left out. Re-run script 20, then the proc.

## PM history (scripts 21-22)
`dbo.PMHistory`: one row per REPAIR work order per PM component (every component code in
`INTEGRATION_PMDUE_REPORT`: 000-001 A, 000-002 B, 000-003 DT, 000-004 Annual Safety,
000-005 Trailer Service), with `[Job Status]` Open/Pending/Completed/Closed/Canceled,
previous completion and days since previous (per unit + component), due date, Due % at
completion, Days Late. Join to `dbo.PMDue` on `[Unit]` + `[Component Code]`.
`dbo.AnnualSafetyHistory` stays (it is the 000-004 subset). No new GRANTs.
Run 21, 22, then `EXEC dbo.usp_RefreshPMHistory;`; re-run script 10 to add the job step (step 6).
Unlike AnnualSafetyHistory this has no 90-day merge.

## Days Late / Next Due Date change (scripts 11, 12, 21, 22)
`[Due Date]` on `AnnualSafetyHistory` and `PMHistory` is renamed `[Next Due Date]`: TMT's
PMHISTORY stores the next due date after a completion, so it was not the date that
completion was due (it produced nonsense like -295 days late). `[Days Late]` is now
completion minus (previous completion + interval), for day-based PMs only (blank for
mileage/hour-based PMs and for a unit's first completion). `[Due % At Completion]` is
the lateness measure that works for every PM type. The interval is the schedule's
CURRENT interval from `INTEGRATION_PMDUE_REPORT`. Re-run 11 and 21 (they recreate the
tables), then 12 and 22, then both procs.

## PMs due, one row per unit (script 23)
`dbo.vPMDueByUnit` (view over `dbo.PMDue`): one row per unit with Last Done, Due %, Due
Date and Status for each PM type (A, B, DT, Annual Safety, Trailer Service), plus
`[Worst Due %]` / `[Worst PM]`. Status: Overdue >= 100, Due >= 91, else OK. SELECT is
granted to reporting_svc and, if it exists, report_ro. Run after 16/17.

## PMs Due now built from the PM schedules (scripts 24, 17)
`usp_RefreshPMDue` (script 17, rewritten) reads `PMSCHED` / `PMFACTOR` / `UNITMTR` /
`METERDEF` / `VIEW_METERREADING` in TMWAMS instead of `INTEGRATION_PMDUE_REPORT`, so units
whose PM is below TMT's report cut-off (e.g. 160T DT Service) are no longer blank.
Run order: script 24 (in TMWAMS, new GRANTs), script 17 (in DBA), then
`EXEC dbo.usp_RefreshPMDue;`. Table (16) and view (23) are unchanged.
- Due % = utilization / interval; days PMs use days since last done, meter PMs use the SUM of
  `VIEW_METERREADING.RELREADING` after the last-done date (the raw reading can reset when an
  ECM is replaced, so current-minus-old was wrong for some units); a PM with both uses the higher %.
- Due Date for meter PMs is projected from the unit's own average use (matches TMT's).
- Activity / Location Status / Shop still come from the unit's row in the TMT report, so
  they are blank for units that have no row there.
- Check against TMT: this should agree with the TMT report for units it lists:
  `SELECT P.[Unit], P.[Component Code], P.[Due %] AS Mine, R.DUEPERCENT AS Tmt
   FROM dbo.PMDue P JOIN TMWAMS.dbo.INTEGRATION_PMDUE_REPORT R
     ON RTRIM(R.UNITNUMBER) = P.[Unit] AND RTRIM(R.COMPCODE) = P.[Component Code]
   WHERE ABS(P.[Due %] - R.DUEPERCENT) > 2;`

## Task-table logging (scripts 25, then 09/12/14/17/20/22)
The PM / Annual / asset refreshes now also log the way the Clarity and Degama backup tasks do:
`InsertTaskDetailRecord` (Start Task / End Task with `hh:mm:ss.cc`), `InsertTaskExecutionLog`
(INFO / ERROR lines), `UpdateTaskHeaderStatus` (OK / FAILED). `dbo.ExportLog` is still written as
before (nothing removed). A logging failure never stops a refresh; an unexpected error logs
`TASK FAILED: ...`, sets the header to FAILED and records no End Task, as in the backup scripts.
Task numbers: 8 AnnualSafety, 9 AnnualSafetyHistory, 10 PMDue, 11 PMHistory, 12 OpenWorkOrders,
13 TrailerAssetInfo. **Each needs a TaskHeader row before its first run.**
Order: script 25 (wrappers + GRANTs), script 26 (the six TaskHeader rows, copied from the Clarity row's layout: Type `SQL Agent Job`, Daily, 05:30), `EXEC dbo.usp_TaskLogSelfTest @TaskNumber = 8;`
(prints "Self test finished" or the real error), then re-run 09, 12, 14, 17, 20, 22.
Assumes the Task procedures are in this DBA database on CnySQL1 and that their parameters are in the
order listed in the Degama summary. The Orders refresh now logs the same way as task 17 (see below).

## Orders refresh on Task logging, staged + transactional (scripts 05, 27) -- 2026-10-10
`usp_RefreshOrdersReporting` now works like the other refresh procs:
- **Task 17** (`Orders Reporting Refresh`): Start Task, INFO lines (rows read, rows loaded),
  End Task with duration, TaskHeader OK / WARNING / FAILED, through the `usp_TaskLog*` wrappers
  from script 25. `dbo.ExportLog` (`ExportName = 'OrdersReporting'`) is still written as before.
- **Stage, then swap:** the SRVSQL rows (renames from ShipperMap / ConsigneeMap / BillToMap already
  applied) go into `#Stage` first, outside any transaction; then TRUNCATE + INSERT from `#Stage` run in
  one transaction. A failure anywhere leaves yesterday's data in place. The linked-server read stays
  outside the transaction, so no distributed transaction / MSDTC is involved.
- **0 rows from the source:** the table is not emptied. Logged as WARNING (TaskHeader) and
  `RowsExported = 0` with a note in `ExportLog.ErrorMessage`.
- **Unchanged:** columns, filters, joins, mappings and the driver/equipment logic. The query was
  compared with the previous version and is identical apart from indentation and `INTO #Stage`.
- The Agent job (script 06) is unchanged: it still runs `EXEC dbo.usp_RefreshOrdersReporting;` at 5 AM.

**Deploy (CnySQL1, DBA):** script 25 if not already run, then **27** (TaskHeader row for task 17),
then **05**, then `EXEC dbo.usp_TaskLogSelfTest @TaskNumber = 17;` and a manual
`EXEC dbo.usp_RefreshOrdersReporting;`. Check:
```sql
SELECT TOP 5 * FROM dbo.ExportLog WHERE ExportName = 'OrdersReporting' ORDER BY LogID DESC;
SELECT * FROM dbo.TaskHeader WHERE taskNumber = 17;
```
`#Stage` holds one night's rows (orders since 2025-01-01) in tempdb for the length of the run.
Not run against SQL Server here; checked by comparing the query text with the previous version.

## ExportLog removed -- Task tables only (05, 09, 12, 14, 17, 20, 22) -- 2026-10-10

First run of the new 05 failed: `Invalid object name 'dbo.ExportLog'` (Error 208).
dbo.ExportLog does not exist in any database on CnySQL1. Decision (Rob): all routines
log to the shared Task tables only, so every ExportLog insert/update and @LogID was
removed from usp_RefreshOrdersReporting and the six Annual Safety refresh procs.
Nothing else in the procs changed. Comment-only edits in 03, 04, 04a, 06 (no need to rerun).

Deploy (CnySQL1, DBA):
1. 25 and 27 if not already run (wrappers; TaskHeader row 17). 26 if not run (rows 8-13).
2. Run 05, then 09, 12, 14, 17, 20, 22 (drop/create procs only; tables untouched).
3. Start the Orders job; check TaskHeader / TaskExecutionLog for task 17.

Also noted: the live Orders job runs on Schedule 726, every 3 hours starting at 6 AM,
not the 5 AM daily job in script 06.

## Orders: 0-mile / 0-revenue orders included (05) -- 2026-10-10

Removed `[Line Haul Revenue] > 0` and `[Billed Miles] > 0` from the source filter in
usp_RefreshOrdersReporting. Remaining filters: Delivery Date >= 2025-01-01, Order Status
CMP, RevType1 CBS. Rerun 05; the next refresh loads the extra orders.
Also fixed in 05 the same day: the 8 Pickup/Delivery Tractor/Driver columns were not
aliased in #Stage (Invalid column name 'Pickup Tractor', Error 207).

## Orders: tax-out revenue + dbo.OrderAccessorials (02b, 04, 04b, 04c, 05, 18) -- 2026-10-10

OrdersReporting gets [Total Revenue Tax Out], [Accessorial Revenue Tax Out] and
[Sales Tax] (= Total Revenue - Total Revenue Tax Out), from the same TMW view as
[Line Haul Revenue] / [Fuel Surcharge]. Those two already exclude tax (tax is billed
on its own GST/QST/TAX3 lines).

New table dbo.OrderAccessorials: one row per TMW charge line (invoicedetail, type LI,
non-zero) on the exported orders, with [Category] Tax / Fuel / Minimum / Line Haul /
Accessorial set from the charge code. Invoiced lines when the order is invoiced, else the
lines entered on the order. Credits/rebills as in TMW. Reloaded by 05 in the same
transaction as OrdersReporting.

Finding: invoicedetail lines with ord_hdrnumber = 0 (invoices not tied to an order) match
an order-0 row in the view; they are excluded (D.ord_hdrnumber > 0).

Deploy:
1. SRVSQL: 02b (SELECT on invoicedetail, invoiceheader, chargetype for report_ro).
2. CnySQL1 / DBA: 04b (adds the 3 columns; drops [Accessorial Revenue] from the earlier
   draft if it was run), 04c (new table), 05, 18.
3. Start the Orders job; Task 17 log shows both row counts.
04 updated for fresh builds only (do not rerun on the live table).
New charge codes fall into 'Accessorial' unless added to the CASE in 05.

## S invoices into OrderAccessorials; numeric order joins (04c, 05) -- 2026-10-12

"S orders" are MISC invoices with no order (invoiceheader.ord_hdrnumber = 0, invoice
number S + ivh_hdrnumber, ivh_definition MISC). The view lists them as rows with
[Order Number] '0' / [Order Header Number] 0; they never reached OrdersReporting (checked:
0 rows with order 0). Sept 2026: 196 S invoices, $30.5K incl. tax; ~$28K accessorials
(UNLOAD, WAIT, CANLD, OFFLIN, PRODEL, WKEND, NOBOOK) vs ~$8.6K on the orders themselves.

Parent link (tested on Sept 2026): number after the last '#' in ivh_remark
("ORIG PRO# 790917") = parent ord_number; else an order invoice with the same
ivh_ref_number (BL#). Both must have the same bill-to. 167 invoices both links agree,
8 one link only, 21 none (18 LOAD CANCELLED, 1 monthly summary, 2 other).

05 changes:
- 1c: S-invoice LI lines (non-zero) loaded into OrderAccessorials under the parent
  [Order Number]; [Source Invoice] = S number; [Link Method] PRO# / BL# / Unlinked
  (unlinked stay under the S number, join to nothing). Order lines get 'Order'.
- Task 17 log line: S lines read, unlinked, linked to an order not in OrdersReporting.
- Main query joins orderheader on the view's numeric [Order Header Number] and filters
  [Order Header Number] > 0 (removes the char->int conversion risk: the view's
  [Order Number] is char and has values like '------------'). Same for the 1b order list.
04c: adds [Source Invoice], [Link Method] + index. Not deployed yet, so just run it.

Deploy (unchanged order): SRVSQL 02b; CnySQL1/DBA 04b, 04c, 05, 18; start the Orders job.
After the run: SELECT [Link Method], COUNT(*), SUM([Amount]) FROM dbo.OrderAccessorials
GROUP BY [Link Method]; and OrdersReporting row count unchanged vs before.
Check scripts kept for reference: Check_Accessorials.sql, Check_SOrders*.sql.

## Verified 2026-10-12
Orders refresh with OrderAccessorials + S invoices deployed and run. September 2026
deliveries, Category 'Accessorial', joined to OrdersReporting: $30,423.08 (expected ~$31K:
~$8.6K order lines + ~$28K S invoices - ~$5.4K unlinked; small differences come from
grouping by the parent's delivery date instead of the S invoice's bill date).

## OrdersReporting = one row per order (05) -- 2026-10-12

Found via a doubled WKEND line on order 784824: the view has one row per INVOICE, so an
order credited and rebilled (784824A / B credit / C rebill) had 3 rows in OrdersReporting
and anything joined to it (OrderAccessorials) was counted 3x. 38 orders, 73 extra rows.
Fix in 05 (step 1a): amounts (Line Haul, Fuel Surcharge, Total Revenue Tax Out,
Accessorial Revenue Tax Out, Sales Tax) summed over the order's invoices; all other
columns (miles, weight, drivers, dates, ...) from the latest non-credit invoice
(highest Invoice Header Number with Line Haul >= 0), else the latest. Task 17 logs the
number of rows combined. OrderAccessorials unchanged (credit/rebill lines already net).
Deploy: rerun 05, start the job. Check:
  SELECT COUNT(*) FROM (SELECT [Order Number] FROM dbo.OrdersReporting
                        GROUP BY [Order Number] HAVING COUNT(*) > 1) X;   -- expect 0

## OrderAccessorials: [Bill To ID] / [Bill To] (04c, 04d, 05) -- 2026-10-12

Requested by the Intranet chat so unlinked S invoices still show a customer. Lines on an
order in OrdersReporting (order lines, linked S lines) take that order row's Bill To ID /
Bill To (identical spelling). Unlinked S lines (and S lines whose parent is not exported)
take their own invoice bill-to (invoiceheader.ivh_billto, company.cmp_name) with the
BillToMap renames applied. 04d adds the columns with ALTER (keeps Intranet indexes); 04c updated
for fresh builds. Deploy: 04d, then 05, then start the Orders job.
Check: SELECT [Link Method], COUNT(*), SUM(CASE WHEN [Bill To ID] IS NULL THEN 1 ELSE 0 END)
       FROM dbo.OrderAccessorials GROUP BY [Link Method];   -- NULL count should be ~0

## Annual Safety dates rebuilt (09, 12) -- 2026-10-13

Reported: AnnualSafetyHistory.[Next Due Date] NULL on every row (e.g. 265TK, completed
2026-10-08 / 2025-10-07 / 2024-11-04) and AnnualSafety.[Due Date] blank for 265TK.
Cause: 12 took Next Due Date only from TMT PMHISTORY (a small fraction of completions);
09 copied Last Safety / Due Date / Utilization / Due % straight from
INTEGRATION_PMDUE_REPORT, which often has no due date.

Now:
- 12: Next Due Date = Completed Date + interval for every Completed/Closed annual;
  Days Late and Due % At Completion use the same interval (no longer need a day-based PM row).
- 09: Last Safety = most recent completed annual from the work orders (or TMT LASTDONE if
  later); Due Date = Last Safety + Interval; Utilization = days since; Utilization Balance =
  Interval - Utilization; Due % = Utilization / Interval; Safety Status from Due % (91%).
- Interval = TMT's day-based interval when it has one, else 365 (@AnnualIntervalDays).
- Both: a CLOSED section with a completion date counts as a completed annual.

Follow-up the same day: 265TK had NO row in AnnualSafety (not just blank dates). The unit
list came only from INTEGRATION_PMDUE_REPORT, which drops a PM until it's ~2-80% along;
265TK was done 5 days earlier. 09 now lists every ACTIVE unit on the 000-004 PM schedule
(PMSCHED; TrailerAssetInfo Active = 1, or TMT status ACTIVE) plus every unit in the report
(as before). Last Safety also considers PMSCHED.LASTDONE; Interval from PMFACTOR (days)
when set. Uses the grants from script 24 (PMSCHED, PMFACTOR). The row count will go up
by the units that were missing.

Deploy (CnySQL1 / DBA): run 09, run 12, then start "Nightly Annual Safety Refresh".
Check:
  SELECT [Unit], [Last Safety], [Interval], [Utilization], [Utilization Balance], [Due %], [Due Date], [Safety Status]
  FROM dbo.AnnualSafety WHERE [Unit] = '265TK';            -- Last Safety 2026-10-08, Due Date 2027-10-08
  SELECT [Work Order], [Job Status], [Completed Date], [Next Due Date], [Days Since Previous], [Days Late]
  FROM dbo.AnnualSafetyHistory WHERE [Unit] = '265TK' ORDER BY [Completed Date] DESC;
  SELECT COUNT(*) FROM dbo.AnnualSafetyHistory
  WHERE [Job Status] IN ('Completed','Closed') AND [Completed Date] IS NOT NULL AND [Next Due Date] IS NULL;  -- expect 0

## Maintenance refresh job: snapshot step (28, 10) -- 2026-10-14

New last step on "Nightly Annual Safety Refresh": EXEC dbo.usp_MaintenanceSnapshot_Capture;
(after Refresh PMHistory, so it captures the freshly loaded data).
- Existing job: run annual-safety/28_AddStep_MaintenanceSnapshot.sql on CnySQL1. It adds the
  step to the job as it is (keeps server-side changes), skips if already there, stops with a
  message if the job name differs (edit @JobName) or the proc doesn't exist yet, and grants
  reporting_svc EXECUTE on the proc.
- Fresh build: script 10 now includes it as step 7.

2026-10-15: the capture proc doesn't log to the Task tables, so nothing showed for it.
annual-safety/29_MaintenanceSnapshot_TaskLogging.sql (CnySQL1, after 28): adds TaskHeader
row 20 "Maintenance Snapshot", creates dbo.usp_MaintenanceSnapshot_Run (Start / End OK, or
FAILED with the error; the step still fails), and points the job step at it. The capture
proc is unchanged. Script 10 now uses the wrapper; 28 skips if either is already a step.
Check after the next run (or run the step now):
  EXEC DBA.dbo.usp_MaintenanceSnapshot_Run;
  SELECT * FROM DBA.dbo.TaskHeader WHERE taskNumber = 20;
  SELECT TOP 10 * FROM DBA.dbo.TaskExecutionLog WHERE TaskNumber = 20 ORDER BY 1 DESC;

## Orders: pickup / delivery times and appointments (02c, 04, 04e, 04f, 05) -- 2026-10-14

From TMW stops (stp_type PUP / DRP): appointment window stp_schdtearliest / stp_schdtlatest
(TMW stores 1950-01-01 / 2049-12-31 for "no appointment" -> blank), original appointment
stp_origschdt, arrival / departure (actual once stp_status = DNE).
- OrdersReporting (04e): first pickup and FINAL delivery: Appt Earliest / Latest, Arrival,
  Departure, Minutes Late; plus Stop Count. The final delivery of a redelivered load is the
  redelivery (e.g. 784824: seq 3, no appointment, so Delivery Minutes Late is blank).
- dbo.OrderStops (04f): every pickup / delivery, with Minutes On Site, Minutes Late (arrival -
  latest appt; negative = early/inside the window), On Time, Reason Late, Trailer, Weight.
Checked on 784824: pickup on time (-130 min, 42 min on site); delivery 1 late 18 min;
redelivery no appointment, 69 min on site.

Deploy:
1. SRVSQL: 02c (SELECT on stops for report_ro).
2. CnySQL1 / DBA: 04e (adds the order columns), 04f (OrderStops), 05.
3. Start the Orders job; Task 17 log shows "OrderStops: N stop(s) loaded".
Check:
  SELECT [Order Number], [Pickup Appt Latest], [Pickup Arrival], [Pickup Minutes Late],
         [Delivery Appt Latest], [Delivery Arrival], [Delivery Minutes Late], [Stop Count]
  FROM dbo.OrdersReporting WHERE [Order Number] = '784824';
  SELECT * FROM dbo.OrderStops WHERE [Order Number] = '784824' ORDER BY [Stop Seq];

## Orders: customer location and visits per year (04, 04f, 04g, 04h, 05) -- 2026-10-15

From TMW company (report_ro already reads it; no new grant):
- Lat / Long = cmp_latseconds / 3600, -cmp_longseconds / 3600 (checked: PROMEH = 41.575, -76.041,
  Mehoopany PA; UNIDOW = Toronto). 0 / NULL -> blank.
- Times Verified = cmp_latlongverifications (TMW stops counting at 20); -1 = locked by hand ->
  LatLong Locked = 1 and Times Verified blank.
- cmp_TM* fields (truck-reported position) are blank in TMW, cmp_GeoCodeRequested is only set at
  first geocode: not imported.
- OrdersReporting: Shipper / Consignee Lat, Long, Times Verified, LatLong Locked (raw TMW company,
  before the map renames). OrderStops: Lat, Long, Times Verified, LatLong Locked.
- dbo.vCustomerVisitsByYear (04h): per company per year: Visits (done stops), Visit Days, Pickups,
  Deliveries, Orders, First / Last Visit, Avg Minutes On Site, Appt Stops, On Time, On Time %.

Deploy (CnySQL1 / DBA): 04g (ALTERs both tables), 05, 04h; then start the Orders job.
Check:
  SELECT TOP 10 [Order Number], [Shipper], [Shipper Lat], [Shipper Long], [Shipper Times Verified],
         [Shipper LatLong Locked], [Consignee], [Consignee Lat], [Consignee Long]
  FROM dbo.OrdersReporting ORDER BY [Delivery Date Only] DESC;
  SELECT TOP 25 * FROM dbo.vCustomerVisitsByYear WHERE [Year] = 2026 ORDER BY [Visits] DESC;


## Orders: every leg, loaded and empty -- dbo.OrderLegs (04i, 07, 07a, 07b, 06) -- 2026-10-17

One row per TMW leg (legheader) started since 2025-01-01, CMP or STD: every leg of an order (not only the first
pickup / final delivery legs on OrdersReporting) plus empty moves with no order. Driver 1 only (no second driver).
- Leg Type: Loaded = a pickup / delivery stop or loaded miles on the leg; Empty = none (deadhead, repositioning).
- Loaded / Empty Miles from the leg's stops (stp_lgh_mileage by stp_loadstatus, LD = loaded).
- Order Number blank for an empty move with no order. Move Number groups the legs of one trip.
- Own procedure usp_RefreshOrderLegs and its own task (22), run as step 2 of the Orders job, so a problem in
  one never stops the other.
- Not limited to CBS orders: empty moves have no revenue type, so every leg is loaded.

Deploy:
1. SRVSQL: run Check_Legs_Columns.sql. Every column should say "found"; send back any MISSING before going on.
   Its two summaries show the leg statuses and stop load statuses (LD / MT ...) actually in use.
2. CnySQL1 / DBA: 04i (table), 07a (TaskHeader 22), 07 (procedure), 07b (adds the job step).
3. Test: EXEC dbo.usp_RefreshOrderLegs; then
   SELECT [Leg Type], COUNT(*), SUM([Loaded Miles]), SUM([Empty Miles]) FROM dbo.OrderLegs GROUP BY [Leg Type];
   SELECT * FROM dbo.OrderLegs WHERE [Order Number] = '784824' ORDER BY [Leg Start];
4. Service drivers: re-run imports/service-drivers/03 (it now counts the driver's legs, loaded and empty).
