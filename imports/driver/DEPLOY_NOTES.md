# Driver Data Import — Deploy Notes

## What this is

Import pipeline for the PNet **Driver Summary** scorecard CSV export
(`Driver Summary-All Drivers <Month> <DD> <YYYY>.csv`) into `dbo.PNetDriverData`.

**Just rebuilt on the "new format"** — the same pattern as `Import-FuelTaxData.ps1`
(column spec drives DataTable typing/clamping/truncation, `Get-RowKey`/`ConvertTo-ImportDataTable`
for dedup, and — the biggest change — **the shared Task framework for logging**
(`TaskExecutionLog`/`TaskDetails`/`TaskHeader` on `SQL1` as `TaskUser`) instead of
`dbo.ImportLog`/`ImportLogDuplicates`. The table schema itself (`dbo.PNetDriverData`) is
**unchanged** from the previous format — only the import script changed.

## Important: switching away from dbo.ImportLog / ImportLogDuplicates

This import no longer writes to `dbo.ImportLog` / `dbo.ImportLogDuplicates`. Those tables are
still used by the Truck and GPS imports — **don't touch them or their grants**. Driver Data's
run history now lives in the Task framework tables instead (see below).

## Before the first run

1. **Create a `TaskHeader` row for Task 14.** `UpdateTaskHeaderStatus` raises an error if this
   row doesn't exist yet, which will fail every run until it's added. Use whatever process was
   used to add Tasks 1 (CleanupImaging), 2 (CleanupEDI), 3 (ImportFuelData), 5 (BackupClarity),
   6 (CleanupPDFLogs), 7 (BackupDegama) — I don't have that table's schema, so I haven't guessed
   an INSERT statement here. Task 14 was picked because the existing sequence only went up to 7
   with no Driver Data entry; confirm 14 isn't already spoken for elsewhere before using it.
2. **Confirm `TaskUser`'s password** in the script matches what the other Task scripts use —
   the placeholder `$TaskSqlPassword = "Password"` is copied verbatim from `Import-FuelTaxData.ps1`'s
   pattern and needs to be the real value (same login used by every other Task script, so if
   it's already correct there, just confirm the same literal is in this script).
3. **Confirm network access from the machine running this import to `SQL1`** (the Task logging
   server) as `TaskUser` — this is a new dependency this script has that the old `ImportLog`-based
   version didn't (it only talked to the data-load server, `CnySQL1`).
4. **`PNetDriverData_Create.sql` / `PNetDriverData_Index.sql`** — only need running if the table
   doesn't already exist. No schema change in this update.
5. **Grants** — unchanged from before:
   ```sql
   GRANT SELECT, INSERT ON dbo.PNetDriverData TO import_svc;
   GRANT SELECT ON dbo.PNetDriverData TO report_ro;
   ```
   `TaskUser` needs `EXECUTE` on `InsertTaskDetailRecord` / `InsertTaskExecutionLog` /
   `UpdateTaskHeaderStatus` — per the Fuel import's notes, it already has this (shared Task
   framework), so nothing new to grant there.
6. Create the input folders (or let the script create `Processed`/`Failed` on first run):
   ```
   C:\Imports\Driver\
   C:\Imports\Driver\Processed\
   C:\Imports\Driver\Failed\
   ```
7. Test run against a sample file:
   ```powershell
   .\Import-DriverData.ps1 -InputPath "C:\Imports\Driver\Driver Summary-All Drivers August 31 2026.csv"
   ```
   Check `TaskExecutionLog` (Task 14) for the run's log lines, `TaskHeader` for the OK/WARNING/FAILED
   status, and `dbo.PNetDriverData` for the imported rows. Exit code is 0 only when status is OK.

## What carried over unchanged from the previous format

- **Report date comes from the filename, not a CSV column.** The CSV has no date column at
  all — one `ReportDate` applies to every row in the file. Parsed from the filename's trailing
  `<Month> <DD> <YYYY>` segment (space- or underscore-separated, so both
  `Driver Summary-All Drivers August 31 2026.csv` and the older `Driver_Summary-All_Drivers_August_31_2026.csv`
  style work). `-ReportDate` overrides this for every file processed in that run — don't mix
  files from different report dates in one `-InputPath` folder if you pass it.
- **Dedup key is `DriverIDAlpha`**, scoped to the file's `ReportDate` (one parameterized lookup
  per file, no IN-list) — same idea as the Fuel import's per-file scoped existing-key lookup.
- **`ELD TEST` rows are excluded** (a placeholder PNet includes in the export, not a real
  driver) — counted as `RowsExcluded`, same as before.
- **`terminalName` → `Terminal`**: the known company prefix ("Cooney Transport Ltd.") plus any
  stray separator punctuation right after it (e.g. a double period, `"Cooney Transport Ltd.. Prescott"`)
  is stripped to get the plain terminal name (`"Prescott"`).
- **`driverName` stored as a single column**, not split into first/last — source values aren't
  consistently splittable (a middle initial on some rows, not others).
- **`movingFuelEconomy` is a plain decimal**, not a defensive varchar passthrough — every sample
  row was numeric. A non-numeric value in production would parse to `0` rather than fail the
  file (same zero-fill fallback used everywhere). Revisit if that turns out to matter.

## What changed in this update

- Logging: `dbo.ImportLog`/`ImportLogDuplicates` → Task framework (Task 14), as above.
- Column handling is now driven by a single `$DriverColumnSpec` (type/length/precision/scale
  per column), which types the DataTable, clamps decimal/int overflow, and truncates oversized
  varchars — consolidating logic that used to be spread across several separate
  `$DecimalColumnBounds`/`$VarcharColumnBounds` lookups.
- The alarm/violation count columns (`SuddenStartAlarms`, `SuddenStopAlarms`, `OverSpeedAlarms`,
  `HosViolations`) are now typed as `int` end-to-end (DataTable column type, not just the SQL
  column) — the Fuel import's column spec only needed varchar/decimal/date/datetime, so `int`
  support was added here.
- Header matching against the CSV is now done the same way the Fuel import matches workbook
  headers: normalized (lower-cased, whitespace collapsed) and looked up in a map, rather than
  binding directly to `Import-Csv`'s property names. An unrecognized column is warned about and
  ignored instead of silently never showing up.

## Files in this package

- `PNetDriverData_Create.sql` — table definition (unchanged; guards against overwriting an existing table)
- `PNetDriverData_Index.sql` — supporting indexes (unchanged)
- `Import-DriverData.ps1` — the import script (rewritten to the new format)
- `DEPLOY_NOTES.md` — this file
