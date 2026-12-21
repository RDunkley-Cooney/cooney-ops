# Handoff: Cooney SQL Agent Reporting Pipeline (CnySQL1)

Replaces the old SQL -> Excel -> SCP -> Lamp pipeline. Package: `OrdersReporting-SqlJob.zip` (folder `orders-reporting-package/`, 29 scripts + `DEPLOY_NOTES.md`).

## Environment
- **CnySQL1**: SQL Server 2012, database `DBA` (also hosts `dbo.ImportLog`, Task tables, and the TMT database `TMWAMS`).
- **SRVSQL**: SQL 2008, `Transit_Live` (TMW operational). Reached via linked server `SRVSQL_Reporting` (SQLNCLI; login mapping `reporting_svc` -> `report_ro`).
- `reporting_svc` owns the Agent jobs; needs EXECUTE on procs and SELECT in TMWAMS (scripts 07, 24).
- SQL 2012 rules: no `CREATE OR ALTER` (use `IF OBJECT_ID ... DROP/CREATE`); LAG/THROW/MERGE available. OPENQUERY strings: double the quotes, no apostrophes in comments inside them.

## Script run order
| # | Script | Purpose |
|---|---|---|
| 00 | ReportingServiceAccount_Create | `reporting_svc` login/user |
| 01 | LinkedServer_Create | `SRVSQL_Reporting` |
| 02 / 02a | SourceLogin_Create / SourceGrants_Driver | `report_ro` + grants on SRVSQL |
| 03 | LookupTables_Create | `ShipperMap`, `ConsigneeMap`, `BillToMap` |
| 04 / 04a / 04b | OrdersReporting_Create / AddDriverColumns / AddAccessorial | `dbo.OrdersReporting` (incl. Trailer, Pickup/Delivery Tractor/DriverID/DriverName/Drv_Type, Total Revenue Tax Out, Accessorial Revenue Tax Out, Sales Tax) |
| 04c | OrderAccessorials_Create | `dbo.OrderAccessorials`: one row per TMW charge line, [Category] Tax/Fuel/Minimum/Line Haul/Accessorial; includes S invoices (MISC, no order) under the parent order via remark PRO# / BL#, [Source Invoice], [Link Method]; reloaded by 05 |
| 02b | SourceGrants_Accessorials | SRVSQL: SELECT on invoicedetail, invoiceheader, chargetype for report_ro |
| 05 | RefreshProc_Create | `usp_RefreshOrdersReporting` (stage via OPENQUERY into #Stage, then TRUNCATE + insert in one transaction; logs Task 17; 0 rows keeps old data; includes 0-mile / 0-revenue orders) |
| 06 | CreateAgentJob | Nightly OrdersReporting Refresh, 5 AM |
| 07 | AnnualSafety_SourceGrants | TMWAMS SELECT grants |
| 08 / 09 | AnnualSafety_Table / RefreshProc | `AnnualSafety`, `usp_RefreshAnnualSafety` (Task 8) |
| 10 | AnnualSafety_CreateAgentJob | `Nightly Annual Safety Refresh` (5:30 AM placeholder; 6 steps: AnnualSafety, AnnualSafetyHistory, TrailerAssetInfo, PMDue, OpenWorkOrders, PMHistory) |
| 11 / 12 | AnnualSafetyHistory_Table / RefreshProc | `AnnualSafetyHistory`, proc (Task 9) |
| 13 / 14 | TrailerAssetInfo_Create / RefreshProc | `TrailerAssetInfo` (MERGE add-new / inactivate-only from VIEW_UNITS; Task 13) |
| 15 | TrailerAssetInfo_StandardizeOwned | one-time: Owned -> 'Company' |
| 16 / 17 | PMDue_Table / RefreshProc | `PMDue`, `usp_RefreshPMDue` (Task 10) |
| 18 | CompareOrder_Proc | `usp_CompareOrder @OrderNumber` (source vs OrdersReporting vs diff) |
| 19 / 20 | OpenWorkOrders_Table / RefreshProc | `OpenWorkOrders`, `fn_StripRtf`, proc (Task 12) |
| 21 / 22 | PMHistory_Table / RefreshProc | `PMHistory`, proc (Task 11) |
| 23 | PMDueByUnit_View | `vPMDueByUnit` (one row per unit, per-PM-type columns, Worst Due %/PM) |
| 24 | PMDue_SourceGrants | TMWAMS SELECT on PMSCHED, PMFACTOR, UNITMTR, METERDEF, VIEW_METERREADING |
| 25 | TaskLogging_Setup | EXECUTE grants on Task procs; `usp_TaskLogStart/TaskLog/TaskLogEnd/TaskLogFailed/TaskLogSelfTest` |
| 26 | TaskHeader_Rows_Create | TaskHeader rows 8-13 (idempotent) |
| 27 | TaskHeader_Row_Orders | TaskHeader row 17 for the Orders refresh (idempotent) |

## Objects
- **Tables:** OrdersReporting, OrderAccessorials, ShipperMap, ConsigneeMap, BillToMap, AnnualSafety, AnnualSafetyHistory, TrailerAssetInfo, PMDue, PMHistory, OpenWorkOrders
- **View:** vPMDueByUnit
- **Function:** fn_StripRtf
- **Procs:** usp_RefreshOrdersReporting, usp_RefreshAnnualSafety, usp_RefreshAnnualSafetyHistory, usp_RefreshTrailerAssetInfo, usp_RefreshPMDue, usp_RefreshPMHistory, usp_RefreshOpenWorkOrders, usp_CompareOrder, usp_TaskLog / Start / End / Failed / SelfTest

## Key columns
- **AnnualSafety:** Unit, Unit Type, Unit Status, Description, Last Safety, Due %, Interval, Utilization, Utilization Balance, Due Date, Safety Status, Open Work Orders, Latest Open WO, Open WO Shop, Open Since, Annual On Open WO, Refreshed At
- **AnnualSafetyHistory:** Unit, Unit Type, Work Order, Job Status (Open/Pending/Completed/Closed/Canceled), Order/Section Status, Opened/Completed/Closed Date, Previous Completed, Days Since Previous, Next Due Date, Due % At Completion, Days Late (DAYS meter only). `@MergeDays` = 0 (off)
- **PMHistory:** as above plus Component Code, Component
- **PMDue:** Unit, Unit Type, Unit Status, Activity, Component Code, Component, Last Done, Due %, Interval, Utilization, Utilization Balance, Meter, Due Date, Location Status, Shop
- **OpenWorkOrders:** Unit, Work Order, Status, Shop, Priority, Opened Date, Days Open, Annual Section Status, Sections, Work Items, Created By, Last Modified, Modified By (no technician column in TMT)
- **TrailerAssetInfo:** Number (PK), Make, Axles, Type, Year, Owned, Active, Serial Number, In Service. Hand-maintained values win over raw TMT for Type/Status.

## TMT facts and gotchas
- `ORDERNUM` is NOT unique: REPAIR, INVOICE and INDIRECT orders reuse it. INVOICE copies carry section copies and stay OPEN. **Always filter `ORDERTYPE = 'REPAIR'`.**
- Annual Safety = `ORDERSEC.COMPCODE = '000-004'`. PM codes: 000-001 A, 000-002 B, 000-003 DT, 000-004 Annual Safety, 000-005 Trailer Service.
- `PMHISTORY.DUEDATE` is the NEXT due date.
- `INTEGRATION_PMDUE_REPORT` only lists PMs above ~2-80% due and is rebuilt a few times a day; PMDue is built from PMSCHED / PMFACTOR (D = days, M = meter) / UNITMTR / METERDEF / VIEW_METERREADING so it also covers PMs below that cut-off.
- Mileage utilization = SUM(RELREADING) after LASTDONE (raw readings can reset when an ECM is replaced). Day utilization = days since LASTDONE. Mileage due date projected from the unit's average use.
- `VIEW_UNITS` can return a unit more than once: dedupe by UNITID.
- `ORDERSEC.SECCOMMENT` may be RTF or contain CHAR(0). FOR XML rejects control characters (stripped with nested REPLACE ... COLLATE Latin1_General_BIN).
- Subqueries cannot be nested inside aggregates: use OUTER APPLY / derived table.

## Task logging (same format as Clarity/Degama backups)
- Uses `InsertTaskDetailRecord`, `InsertTaskExecutionLog`, `UpdateTaskHeaderStatus`; a TaskHeader row must exist per task number.
- Task numbers: 8 AnnualSafety, 9 AnnualSafetyHistory, 10 PMDue, 11 PMHistory, 12 OpenWorkOrders, 13 TrailerAssetInfo, 17 OrdersReporting (1-7 and 14-16 used elsewhere).
- Logging errors are swallowed so they never fail a refresh. ExportLog is NOT used (removed 2026-10-10; table never existed on CnySQL1).
- **Status: built, NOT yet deployed or verified.**

## Open items
1. Run 25, then 26, then `EXEC dbo.usp_TaskLogSelfTest @TaskNumber = 8;`
2. Re-run 09, 12, 14, 17, 20, 22 and check TaskHeader / TaskExecutionLog.
3. Confirm the Task procs live in `DBA` on CnySQL1 and that the positional parameter order matches (assumed from the Degama summary).
4. Confirm AnnualSafetyHistory / PMHistory results after re-running 11/12/21/22 (REPAIR-only fix).
5. Done 2026-10-10: Orders refresh staged + transactional and on Task logging (Task 17, scripts 05 / 27). Still optional: TMW asset location on the Annual report; technician for open WOs; Activity/Location/Shop for units with no TMT report row; portal page (user declined, "not required").
6. The portal page that showed "last run 2026-10-06" was still reading the old Excel/Lamp data, not the new tables.

**2026-10-10:** dbo.ExportLog does not exist on CnySQL1. Decision: Task tables only; ExportLog removed from 05, 09, 12, 14, 17, 20, 22. Live Orders job: every 3 hours from 6 AM (Schedule 726), not 5 AM as in 06.

**2026-10-12:** S invoices = MISC invoices with no order (S + ivh_hdrnumber). Loaded into OrderAccessorials under the parent order (remark PRO#, else BL#, same bill-to). View [Order Number] is char and = ord_number (= ord_hdrnumber text for real orders); 05 now joins on the numeric [Order Header Number].

**2026-10-13:** Confirmed SQL1 = CnySQL1 (same server), so the refresh procs' Task logging lands in the same Task tables as the PowerShell routines.

**2026-10-13:** Annual Safety dates now computed from completed work orders (09: Last Safety / Due Date / Utilization / Due % / Safety Status; 12: Next Due Date, Days Late, Due % At Completion) with interval = TMT day interval else 365. CLOSED section + completion date counts as completed.

**2026-10-14:** Nightly Annual Safety Refresh gets step 7 `EXEC dbo.usp_MaintenanceSnapshot_Capture;` (script 28 for the live job; script 10 for fresh builds).

**2026-10-14:** Pickup / delivery times from TMW stops: OrdersReporting first-pickup / final-delivery columns (04e) and dbo.OrderStops one row per stop (04f); 02c grants SELECT on stops. TMW 1950-01-01 / 2049-12-31 appointment = none.
