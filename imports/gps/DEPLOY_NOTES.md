# GPS Data (PNet) Import — Deploy Notes

Import pipeline for the PNet **GPS Location** CSV exports
(`GPS Location-<group> <Month> <DD> <YYYY>.csv`, ~9–12k rows each) into
`dbo.PNetGPSData`.

**Rebuilt on the "new format" (2026-10-09)**, the same pattern as
`Import-DriverData.ps1` / `Import-TruckData.ps1`: Task-framework logging (Task
16), a column spec that drives DataTable typing/rounding/truncation, and
`Get-RowKey` / `ConvertTo-ImportDataTable` dedup. The GPS data rules are
unchanged (see below). **No table changes.**

## Important: no import writes dbo.ImportLog any more

GPS was the last import logging to `dbo.ImportLog` / `dbo.ImportLogDuplicates`.
After this change **the portal's Import Reports pages (Daily Summary / Recent Runs /
Run Detail) receive no new data** from any import. The tables, view and grants
are left in place, so history stays readable. The portal's GPS / Telematics report
is unaffected; it reads `dbo.PNetGPSData`.

The **per-row duplicate list** (one `ImportLogDuplicates` row per skipped duplicate)
is replaced by the Task-framework pattern: one WARNING summary per file in
`TaskExecutionLog`, the first 10 duplicates listed, then "... and N more".

## Before the first run

1. **Table schema: confirmed, nothing to change.** `$GpsColumnSpec` was checked
   against the live table's `INFORMATION_SCHEMA.COLUMNS` output on 2026-10-09 and
   all 17 data columns match. The definition is saved as
   `PNetGPSData_Create.sql` (reference only; don't run it).
2. **Create the `TaskHeader` row for Task 16** (`ImportGPSData`) on SQL1/DBA, the
   same way the other tasks were added. Without it every run fails with
   `TASK FAILED`.
3. **Set `$TaskSqlPassword`** near the top of `Import-GPSData.ps1` to the real
   `TaskUser` password. It still has the placeholder `"Password"`.
4. **Network access** from the import machine to `SQL1` as `TaskUser`.
5. Run **`PNetGPSData_Index.sql`** (index on `GPSDateTime` for the dedup lookup;
   check for an existing one first, query in the file) and
   **`Grant-GPSPermissions.sql`**. Both are idempotent.
6. Defaults: `-SqlServer CnySQL1`, `-Database DBA`, `-ConfigPath C:\Imports\sqlcred.xml`,
   input `C:\Imports\GPS` (`Processed\` / `Failed\` created on first run). The old
   script had placeholder server/database values, so the new defaults are the
   real ones unless the server says otherwise.
7. **Update the Scheduled Task / SQL Agent job** if it passes anything the old
   script didn't accept. The new script takes `-InputPath`, `-ArchivePath`,
   `-ErrorPath`, `-ConfigPath`, `-SqlServer`, `-Database`, all optional. The job
   must still run as the account that created `sqlcred.xml`.
8. Test run against one file:
   ```powershell
   .\Import-GPSData.ps1 -InputPath "C:\Imports\GPS\GPS Location-Tanks November 14 2025.csv"
   ```
   Check `TaskExecutionLog` (Task 16), `TaskHeader` status, and `dbo.PNetGPSData`.
   Exit code is 0 only when the status is OK.

## Duplicates and the run status

Almost every GPS file repeats some readings (230 in the Nov 14 file). Those
**in-file repeats are logged as INFO** (a summary line plus the first 10), so a
normal run finishes **OK / exit 0**. Rows that are **already in the table** (a
re-dropped or overlapping file) are a **WARNING** (exit 1), the same as the other
imports. Tested both ways on the Nov 14 excerpt.

## What changed

| | Before | Now |
|---|---|---|
| Logging | `ImportLog` row per file + `ImportLogDuplicates` row per duplicate | Task 16: TaskExecutionLog / TaskDetails / TaskHeader; duplicates summarized |
| Run status / exit code | none / always 0 | OK / WARNING / FAILED, exit 0 only when OK |
| Moved file names | original name (timestamp suffix only on a clash) | `yyyyMMdd_HHmmss_` prefix, old prefixes stripped on retry |
| VEHICLE_ID / DRIVER_ID over 6 chars | silently cut to 6 | row skipped with a warning |
| Other text too long | silently truncated | truncated with one warning per column per file |
| Decimal too large for its column | bulk copy failed the file | stored as NULL with a warning |
| Dedup lookup | GPSDateTime range + IN-list of vehicles | GPSDateTime range only (also catches rows with a blank VEHICLE_ID, which the IN-list missed) |
| File with no data rows | Failed | NoData |
| Filename | any `*.csv` | must start with `GPS Location` (else Failed); `~$` lock files ignored |
| Server / database | placeholders | `CnySQL1` / `DBA` |

## Rules carried over unchanged

- **TIMESTAMP** format `M/d/yyyy H:mm`. A timestamp that doesn't parse **fails the
  whole file** (nothing saved), now with the row number in the message.
- **Dedup key:** `VehicleNumber, DriverIDAlpha, GPSDateTime, GPSSpeed, ECMSpeed,
  Heading, Location`, the same seven fields as the legacy cleanup query. The same
  vehicle and timestamp are still imported when any of the seven differs.
  Comparison is trimmed and case-insensitive.
- **Placeholder rows:** blank VEHICLE_ID **and** VEHICLE_NAME in `$ExcludedVehicleNames`
  (`Vehicle_Name`, `Vehicle Chevy`, `Vehicle Training`, `Vehicle Dodge`, `Vehicle Instinct`)
  → excluded, no warning. A blank VEHICLE_ID with any other name is imported with a
  NULL VehicleNumber.
- **Blank or unparseable numbers stay NULL.** GPS does not zero-fill like the other
  imports, because a 0 speed or a 0,0 position would be wrong, and existing rows
  were loaded this way.
- **Text is stored as exported** (not trimmed, e.g. `"York Mills, ON; "`); blank → NULL.
- GPSDate = date part of GPSDateTime, GPSTime = `HH:mm`. Bulk copy batch 5000,
  timeout 300 s.
- Not imported: VEHICLE_NAME, TERMINAL, Textbox4, ENGINE_FUEL_USED_VALUE,
  ENGINE_IDLE_VALUE, FUEL_TANK_1/2_PERCENT.

## Testing performed

- New vs old script, value by value, with the database calls stubbed: the real
  Nov 14 excerpt (70 rows), the synthetic placeholder file, and a 10,150-row file
  built from the excerpt. **121,536 values compared, 0 differences**, and the same
  duplicate counts (10 in the excerpt; synthetic file 3 excluded + 2 imported).
- Edge cases: 7-character VEHICLE_ID and 8-character DRIVER_ID (skipped), 180- and
  200-character Location (truncated, one summary warning), blank VEHICLE_ID with
  an unlisted name (kept), extra header (warned), bad timestamp (file fails with
  the row number), empty file (NoData), rows already in the table, including the
  untrimmed `"York Mills, ON; "` (detected as duplicates).
- With no database reachable: logs `TASK FAILED`, exits 1.
- Speed: about 15 s to parse a 10k-row file (old script about 10 s), measured in
  PowerShell 7. Windows PowerShell 5.1 is usually slower.
- **Not run against a live SQL Server or under Windows PowerShell 5.1.** Do the
  test run in step 8 before scheduling.

## Files

- `Import-GPSData.ps1`: the import script (rebuilt)
- `PNetGPSData_Create.sql`: reference definition of the live table (don't run)
- `Grant-GPSPermissions.sql`: grants on PNetGPSData
- `PNetGPSData_Index.sql`: GPSDateTime index for the dedup lookup
- `New-SqlCredentialFile.ps1`: one-time DPAPI credential creator (unchanged)
- `01_Add-LatLong-Columns.sql`: Latitude/Longitude columns (unchanged; already run)
- `02_Create-Import-Login.sql`, `03_Create-ImportLog-Table.sql`,
  `05_Create-ImportLogDuplicates-Table.sql`: original setup (historical; the login and
  log tables already exist)
- `DEPLOY_NOTES.md`: this file
