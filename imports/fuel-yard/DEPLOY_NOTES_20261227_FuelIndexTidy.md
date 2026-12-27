# Fuel index tidy (2026-12-27)

One script, no page or import changes, no new grants.

1. Run `imports/fuel-yard/39_FuelIndexTidy.sql` in SSMS on CnySQL1 (DBA, admin), between the 3-hourly fuel imports.
   Every row of the check at the end should say OK. Undo steps are in the script's header.
2. After a day, run `checks/index-review/sql/01_IndexReview_ReadOnly.sql` again and compare
   `usp_FuelTransactionRefresh` with the 2026-12-27 figures: average 4,955 ms, 2,352,378 reads.

Do not run `Intranet/sql/254_Speed-Up-Fuel-Transactions.sql`: its index is not on the server, and
`IX_FuelTransaction_Date` is already used for date look-ups.

Left alone on purpose: the payroll tables (small, already indexed), the other lightly used indexes (almost no cost),
and `usp_FuelTransactionCount` (113 ms a run).

Not an index problem: `usp_RefreshOrderTrailerEvents` averaged 96 s of the 102 s quick order refresh. Fixed the same day by
`exports/orders-reporting/28_TrailerEvents_Quick_FasterOrders.sql` (Rob ran 39 and 28 on 2026-12-27).
