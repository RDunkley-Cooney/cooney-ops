# Truck Data (PNet) Import — Deploy Notes

Import pipeline for the PNet **Vehicle Management** CSV exports
(`Vehicle_Management-<group>_<Month>_<DD>_<YYYY>.csv`) into `dbo.PNetTruckData`.

**Rebuilt on the "new format" (2026-10-09)**, the same pattern as
`Import-DriverData.ps1`: Task-framework logging (Task 15), a column spec that
drives DataTable typing/rounding/clamping/truncation, and `Get-RowKey` /
`ConvertTo-ImportDataTable` dedup. The data rules (OrgUnit parsing, excluded
vehicle IDs, metric conversions, zero-fill) are unchanged. **The table schema is
unchanged.**

## Important: switching away from dbo.ImportLog / ImportLogDuplicates

This import no longer writes to `dbo.ImportLog` / `dbo.ImportLogDuplicates`.
Those tables are still used by the GPS import, so **don't drop them or revoke
`import_svc`'s grants on them.** Truck runs now live in the Task framework
tables on SQL1, so they **no longer appear in the portal's Import Reports pages**
(Daily Summary / Recent Runs / Failures), which read ImportLog. The portal's
Truck Trip Summary report is unaffected; it reads `dbo.PNetTruckData`.

## Before the first run

1. **Create the `TaskHeader` row for Task 15** (`ImportTruckData`) on SQL1/DBA,
   the same way the other tasks were added. `UpdateTaskHeaderStatus` raises an
   error without it, and every run will fail with `TASK FAILED`.
2. **Set `$TaskSqlPassword`** near the top of `Import-TruckData.ps1` to the real
   `TaskUser` password (same login as the other Task scripts). The script still
   has the placeholder `"Password"`.
3. **Network access** from the import machine to `SQL1` as `TaskUser` (new
   dependency; the old script only talked to `CnySQL1`).
4. Run **`PNetTruckData_Index.sql`**. It adds `IX_PNetTruckData_StartDate` for the
   new dedup lookup and skips any index that already exists.
5. Run **`Grant-ImportSvcPermissions.sql`** (SELECT/INSERT for `import_svc`, SELECT
   for `report_ro` on `PNetTruckData`). Idempotent.
6. **Optional, recommended: `Fix-PNetTruckDataDurations.sql`**. This repairs
   durations the old script already loaded wrongly (see below). Run step 1 to
   preview, step 2 to fix, then COMMIT or ROLLBACK yourself.
7. `-SqlServer` defaults to `CnySQL1`, `-ConfigPath` to `C:\Imports\sqlcred.xml`
   (same DPAPI credential as the other imports), input `C:\Imports\Truck`
   (`Processed\` / `Failed\` are created on first run).
8. Test run against one sample file:
   ```powershell
   .\Import-TruckData.ps1 -InputPath "C:\Imports\Truck\Vehicle_Management-Tanks__Day_Cabs__July_22_2026.csv"
   ```
   Check `TaskExecutionLog` (Task 15) for the log lines, `TaskHeader` for the
   OK/WARNING/FAILED status, and `dbo.PNetTruckData` for the rows. Exit code is 0
   only when the status is OK. A file already loaded by the old script gives
   WARNING (all duplicates) and exit 1. That's expected.

## Bug fixed: durations of 24 hours or more

The old script parsed `H:MM:SS` durations with `[TimeSpan]::TryParse`, which only
accepts hours 0–23. Multi-day exports regularly exceed that (e.g. `ENGINE_TIME`):

| Source value | Old script stored | Correct |
|---|---|---|
| `24:14:24` | 2,125,440 s (read as 24 **days** 14 h 24 min) | 87,264 s |
| `31:49:34` | 0 (rejected) | 114,574 s |

The new script parses the parts directly. Across the 5 sample files, 31 values
were affected; the other 8,276 values match the old script exactly.

**Data already loaded:**
- Values stored **≥ 86,400** are the "read as days" case and are fully
  recoverable. `Fix-PNetTruckDataDurations.sql` corrects them and their
  `*Minutes` columns.
- Values stored as **0** that should have been 24h+ can't be recovered from the
  table. If those matter, delete the affected rows and re-import the source
  CSVs (dedup would skip them otherwise).

## Behaviour changes (minor)

- **Unreadable `START_TIME`:** the row is now skipped with a warning (it's half
  the dedup key). Previously it was loaded with a NULL `StartDateTime`.
- **Dedup lookup:** one parameterized query per file scoped to the file's
  `StartDate` range, replacing the IN-list of every vehicle in the file.
- **Overflow clamping/truncation** now covers every column in the spec,
  including the derived litres/km/L100km columns (previously only the
  source-mapped ones).
- **`*Minutes` rounding:** away from zero (1016.5 → 1017). The old script used
  banker's rounding (→ 1016), so an occasional value differs by one minute
  (3 values across the 5 sample files).
- **Warnings now set the run status.** Corrupt percentages (e.g. `CruisePct`
  720000.00% → clamped to 0), non-numeric vehicle IDs (`Test`, `Dodge`), and
  unknown OrgUnits used to print to the console only. They now go to
  TaskExecutionLog and make the run WARNING (exit 1). The January Owner
  Operators sample has two such values, so it imports with WARNING.
- **Header check:** an unrecognized CSV column is warned about; a mapped column
  missing from an export is warned about and zero-filled/left NULL.
- `~$` lock files are ignored when scanning the input folder.

## Rules carried over unchanged

- **Dedup key:** `(VehicleNumber, StartDateTime)`.
- **Excluded rows:** `VEHICLE_ID` not purely numeric, or longer than 6 characters.
  Both are skipped, never truncated.
- **VehicleType** from OrgUnit: Day Cabs, Bunks, Owner Operators → `Broker`,
  Maintenance → `Maint`, Training Unit → `Training`. Plain, comma-compound and
  " - "-compound styles are all handled. Company-name-only → NULL (no warning).
  Anything else → warning + first 10 characters.
- **VehicleCompany:** `"CTL"` (`-VehicleCompany`).
- **Metric conversions:** gal → L ×3.785411784; MPG → L/100km 235.214583 ÷ MPG
  (0 when MPG is 0); miles → km ×1.609344; brakes/mile → /km ÷1.609344.
- **Blanks:** numerics are zero-filled; dates and text stay NULL.
  `MovingFuelEconomy` is stored as text; its L/100km comes from a parsed copy.
- **Files** move to `Processed\` / `Failed\` with a `yyyyMMdd_HHmmss_` prefix
  (existing prefixes stripped).

## Testing performed

- Parser and data-table build run in PowerShell against all 5 sample CSVs,
  compared value by value with the old script's output (8,307 values).
- Edge cases: `Test` and 7-digit vehicle IDs, blank `START_TIME`, unknown /
  company-only / " - "-compound OrgUnits, an extra header, a row repeated in the
  file, and rows already in the table. All behaved as described above.
- With no database reachable, the script logs `TASK FAILED` and exits 1.
- **Not run against a live SQL Server or under Windows PowerShell 5.1.** The
  tests used PowerShell 7 on Linux. No PS7-only syntax is used, but do the test
  run in step 8 before scheduling.

## Files in this package

- `Import-TruckData.ps1`: the import script (rebuilt)
- `PNetTruckData_Create.sql`: table definition (unchanged)
- `PNetTruckData_Index.sql`: indexes (adds `IX_PNetTruckData_StartDate`, re-runnable)
- `Grant-ImportSvcPermissions.sql`: grants (PNetTruckData only now)
- `Fix-PNetTruckDataDurations.sql`: one-time repair of misread durations
- `Migrate-OldPNetTruckData.sql`: one-time copy from `PNetTruckDataOLD` (unchanged, historical)
- `DEPLOY_NOTES.md`: this file
