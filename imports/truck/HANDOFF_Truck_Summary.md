# Handoff: Truck Data Import build + Fuel Import logging update

For consolidation into the "SQL / Excel / Data Transfers" project. Environment: SQL Server 2008 target
(DBA db; reporting server CnySQL1), PowerShell 5.1 only (no `??`, `?.`, ternary), SqlBulkCopy,
DPAPI creds at `C:\Imports\sqlcred.xml`, shared `import_svc` login.

## Part 1 - Truck Data import (`Import-TruckData.ps1`) - COMPLETE
Imports PNet "Vehicle Management" CSVs into new `dbo.PNetTruckData` (72 non-identity columns).
Folder `C:\Imports\Truck`, archive `...\Processed`, errors `...\Failed`.
Dedup key `(VehicleNumber, StartDateTime)`; split into DatabaseDuplicate vs FileDuplicate.
Logs to `dbo.ImportLog` / `dbo.ImportLogDuplicates` (real schema confirmed; same as GPS import).

Decisions made with Rob:
- VehicleCompany fixed `"CTL"`; VehicleType short codes: Day Cabs, Bunks, Owner Operators->`Broker`, Maintenance->`Maint`, Training Unit->`Training` (varchar(10)).
- Dropped destination columns with no CSV source (MilesECM, FuelL, PTOFuelL, ShortIdleFuelL, LongIdleFuelL, TopGearDistance); added columns for previously unmapped source fields.
- Metric counterparts: gal->L (x3.785411784), MPG->L/100km (235.214583/MPG), miles->km (x1.609344), brake-per-mile -> per-km (/1.609344).
- Blank/missing numerics are zero-filled (not NULL); dates/text are not.
- All SQL tables new ("nothing old used"): single consolidated CREATE TABLE.
- Rows excluded: VEHICLE_ID not purely numeric (Test, Dodge...) and VEHICLE_ID longer than 6 chars (skipped, never truncated - identity field).
- No files found -> writes a `NoData` ImportLog row (matches GPS). ImportLog write functions are try/catch so a logging failure can't crash the import.
- "Separate date/time columns in listings" request was dropped by Rob ("ignore") - don't revisit.

Bugs found/fixed from real runs (all in `learnings` territory):
1. PS7 `??` syntax -> replaced with `$(if ...)`.
2. `Mandatory=$true` + default still prompts -> removed Mandatory.
3. `-SqlServer "MySQL"` was a placeholder -> connection error 40 (Named Pipes). Real server is `CnySQL1`.
4. Guessed ImportLog schema wrong ("Invalid column name") -> rewritten to real DDL.
5. `import_svc` lacked SELECT/INSERT/UPDATE -> `Grant-ImportSvcPermissions.sql`.
6. "Already an open DataReader": NULL StartDateTime cast threw before Close -> try/finally, skip NULLs, MARS=True.
7. Decimal overflow from corrupt `CruisePct` (e.g. 720000.00%) -> per-column bounds + clamp to 0 w/ warning. First version never fired because DataTable columns default to String type; fixed with `[decimal]::TryParse([string]$val,...)`.
8. OrgUnit changed format 3 times (plain, comma-compound, hyphen-compound " - "); parser splits on `\s*,\s*|\s+-\s+`, checks every segment; company-name-only value => silent NULL, genuinely unknown => warn + truncate.
9. "invalid column length from the bcp client for colid 1" = VehicleNumber varchar(6) overflow -> row skip guard.
10. Retry filenames stacked `yyyyMMdd_HHmmss_` prefixes -> stripped via `-replace '^(\d{8}_\d{6}_)+',''`.
11. Migrate script Step 1 error "aggregate on expression containing a subquery" -> LEFT JOIN flag column instead of NOT EXISTS inside SUM(CASE).

`Migrate-OldPNetTruckData.sql`: one-time SSMS copy from `PNetTruckDataOLD` (dedup, drops obsolete fields, recomputes metric columns, transaction left open - Rob runs COMMIT/ROLLBACK manually).

NOTE: the zip in this bundle has `-SqlServer` default `"MySQL"`; the copy already in the project
(`imports/truck/Import-TruckData.ps1`) uses `"CnySQL1"`. Use the project copy as source of truth, and
confirm its dedup lookup matches (the project copy uses a vehicle IN-list lookup).

## Part 2 - Fuel import logging update (`Import-FuelTaxData.ps1`) - COMPLETE, one open check
Rob said "Update to the new logging style." Interpreted as: same resilience pattern as Truck/GPS
(logging failure must not crash the import), applied to the Task-framework writers (this script logs
to TaskHeader/TaskDetails/TaskExecutionLog on SQL1 via TaskUser, TaskNumber 3 - NOT ImportLog).
Changes (diff vs the pasted original shows nothing else touched):
- `Write-TaskDetail`: Execute-Sql wrapped in try/catch -> `Write-Log ... -Level WARNING`.
- `Set-TaskHeaderStatus`: wrapped likewise, but re-throws if message matches `TaskHeader` (missing header row = real setup error, per the Summary doc); other failures logged as WARNING.
- Explanatory comment block added above `Get-LocalIPv4`.
Verified: braces 632/632; parens +1 offset identical to the original (pre-existing, not introduced); no PS7 tokens.
Not runtime-tested (no PowerShell in the sandbox).

OPEN CHECK: the project now holds `imports/fuel/Import-FuelTaxData.ps1` (plus Fuel DEPLOY_NOTES and
Summary). I patched the copy Rob pasted in this chat. Diff it against the project copy before
overwriting - if the project copy is newer, re-apply just the two function changes.

## Bundle contents
- `scripts/truck/`: Import-TruckData.ps1, PNetTruckData_Create.sql, PNetTruckData_Index.sql, Grant-ImportSvcPermissions.sql, Migrate-OldPNetTruckData.sql, DEPLOY_NOTES.md
- `scripts/fuel/`: Import-FuelTaxData.ps1 (patched), DEPLOY_NOTES.md (logging change notes)
- `samples/`: 5 PNet Vehicle Management CSVs (Day Cabs/Bunks/Owner Operators; Jan 2026 and Jul 2026 exports; shows the OrgUnit format variants)
- Not included: GPS import script and the Fuel Summary doc (already in the project / in Rob's possession).

## Update 2026-10-09 (consolidation chat) - rebuilt on the Driver/Fuel "new format"
Supersedes Part 1's logging description above. `Import-TruckData.ps1` now matches `Import-DriverData.ps1` for all logging:
- Task framework on SQL1 as TaskUser, **Task 15** (`ImportTruckData`); ImportLog / ImportLogDuplicates no longer written (GPS still uses them; grants left alone).
- Column spec (72 columns) drives typing, rounding, clamping and truncation; dedup via `Get-RowKey`, one lookup per file scoped to the file's StartDate range (no IN-list). `-SqlServer` defaults to `CnySQL1`.
- Bug fixed: H:MM:SS durations of 24h+ were misparsed by `[TimeSpan]::TryParse` (stored as days, or as 0). `Fix-PNetTruckDataDurations.sql` repairs the recoverable ones already loaded.
- Unreadable START_TIME rows are now skipped with a warning. Data warnings now set the run status to WARNING.
- Tested in PowerShell 7 against all 5 samples (value-by-value vs the old script) and edge cases; not yet run against a live SQL Server or on PS 5.1.
- Before first run: TaskHeader row for Task 15, real `$TaskSqlPassword`, run the index + grant scripts. Details in DEPLOY_NOTES.md.
- Part 2 (Fuel logging patch) was not applied. Rob confirmed it's old and not required.
