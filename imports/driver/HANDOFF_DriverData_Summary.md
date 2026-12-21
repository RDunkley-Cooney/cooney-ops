# Driver Data Import — Handoff Summary

## Status
Import built and delivered (zip `DriverData-Import`), rebuilt on the Fuel-import "new format" (Task framework logging, Task 14). First deploy/test run outstanding. Schema confirmed identical to the CREATE TABLE the user pasted (31 columns, incl. `int` alarm/violation columns) — no changes needed.

## Source
PNet "Driver Summary" scorecard CSV: `Driver Summary-All Drivers <Month> <DD> <YYYY>.csv` (older name style used underscores — both parse). One row per driver (~69 rows), 25 camelCase columns: driverName, driverId, terminalName, distance, fuelEconomy(+Score), movingFuelEconomy(+Score), overRPM(+Score), longIdle(+Score), overSpeed(+Score), excessSpeed(+Score), suddenStartAlarms(+Score), suddenStopAlarms(+Score), overSpeedAlarms(+Score), hosViolations(+Score), totalScore. CRLF line endings. **No date column** — report date comes from the filename. Percent columns arrive as "15.53%" strings. (Only an excerpt of the original sample survives in the samples folder: header + 4 rows.)

## Target
`dbo.PNetDriverData` (DBA). The OLD per-trip table of the same name was incompatible with this report; decision: **no merge/backfill of old data** — old table is just renamed to `PNetDriverDataOLD` and left alone. Dedup key `DriverIDAlpha` scoped to `ReportDate`.

## Rules in the script
- ReportDate = filename trailing `<Month> <DD> <YYYY>` (space or underscore); `-ReportDate` overrides for the whole run.
- `driverName = "ELD TEST"` rows excluded (counted as excluded).
- `Terminal` = terminalName with "Cooney Transport Ltd." prefix **and any stray `.`/`,`/`-`/space after it** stripped (fixed bug: ". Prescott" -> "Prescott"). If bad Terminal values already loaded: `UPDATE dbo.PNetDriverData SET Terminal = LTRIM(REPLACE(REPLACE(Terminal,'.',''),',','')) WHERE Terminal LIKE '.%' OR Terminal LIKE ',%';`
- driverName kept as one column (not split). DriverIDAlpha >6 chars or blank -> row skipped, never truncated.
- Derived: DistanceKm (mi x 1.609344), FuelEconomyL100km and MovingFuelEconomyL100km (235.214583 / MPG; 0 when MPG 0). Blank numerics zero-filled; text blanks NULL.
- Defaults: input `C:\Imports\Driver` (+ `Processed\`, `Failed\`), `$SqlServer = "CnySQL1"` (Fuel template used "MySQL" — unreconciled), DB `DBA`, cred `C:\Imports\sqlcred.xml`, company "CTL".

## Logging (new format)
Task framework on SQL1 as TaskUser: TaskExecutionLog / TaskDetails (Start/End Task) / TaskHeader status OK/WARNING/FAILED; exit 0 only when OK. **ImportLog/ImportLogDuplicates no longer used** by this import (still used by Truck/GPS — leave alone). Task number **14** (user-chosen).

## Open items before first run
1. TaskHeader row for Task 14 must exist (schema unknown to me; not written).
2. `$TaskSqlPassword = "Password"` is the template placeholder — set the real TaskUser value.
3. Machine running the import needs network access to SQL1 as TaskUser.
4. Grants: `GRANT SELECT, INSERT ON dbo.PNetDriverData TO import_svc; GRANT SELECT ON dbo.PNetDriverData TO report_ro;` (a missing SELECT earlier caused "SELECT permission denied" on the dedup lookup — SqlBulkCopy + dedup need full SELECT).
5. Script was syntax-sanity-checked only (brace/paren balance); no PowerShell available here — never executed. First test against the sample and check TaskExecutionLog.

## History of changes this chat
Initial build mirroring Import-TruckData.ps1 -> filename date parsing fixed for space-separated names -> ELD TEST exclusion -> Terminal punctuation fix -> merge-old-table script written then removed (user: keep only existing data) -> rewritten to Fuel "new format" (Task 14).

## Folder contents
- `scripts/` Import-DriverData.ps1, PNetDriverData_Create.sql, PNetDriverData_Index.sql, DEPLOY_NOTES.md
- `reference/` Import-FuelTaxData.ps1 (template followed), Import-TruckData.ps1 (original pattern), FuelImport_Summary_for_Reuse.txt
- `samples/` Driver Summary CSV excerpt
