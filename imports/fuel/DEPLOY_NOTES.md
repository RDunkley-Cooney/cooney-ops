# Fuel Imports (Tax grid + Fuel Detail + FCA price) — Deploy Notes

**Since 2026-12-25 the files are dropped in `C:\Imports\FuelYard\Inbox` and each type has its own folder under
`C:\Imports\FuelYard`: see `DEPLOY_NOTES_20261225_FuelInbox.md`. `C:\Imports\Fuel` below is the old folder (still read).**

One script, `Import-FuelTaxData.ps1`, imports all three workbooks from the
same folder. The data load follows the Truck (PNet) import's conventions: the
`import_svc` credential, a `SqlBulkCopy` load, Processed/Failed file moves,
and the zero-fill rule.

**Logging uses the shared Task framework as Task 3 (`ImportFuelData`)**, the
same as BackupDegama, BackupClarity and CleanupEDI. It no longer writes to
`dbo.ImportLog` / `dbo.ImportLogDuplicates`. See [Logging](#logging-task-3).

| Workbook | Example | Table |
|---|---|---|
| Unit Tax Grid (monthly summary per unit) | `TAX_CDN_8069_2026Jun.xlsx` | `dbo.FuelTaxData` |
| Fuel Detail Report (one row per purchase) | `Fuel_Details_August2026.xlsx` | `dbo.FuelDetail` |
| FCA Historical Data (weekly Canada Price) | `FCA_Historical_Data_Jan_1_2025_to_Sep_28_2026.xlsx` | `dbo.FuelPrice`, `Location = 'FCA'` rows (one per month) |

Each file is routed by its filename (`TAX_...`, `Fuel_Details...` or `FCA_...`).
If the name doesn't match any of them, the sheet decides: the "Unit Tax Grid" or
"Fuel Detail Report" title, or for the FCA file (which has no title line) a sheet
named `FCA...` or a `Canada Price` header. If the name and sheet disagree, the file
fails. Any other workbook also fails and moves to `Failed\`.

## Files
- `Import-FuelTaxData.ps1`: the import script for all three files (goes in `C:\PS1\`)
- `FuelTaxData_Create.sql` / `FuelTaxData_Index.sql`: summary table (15 columns plus `id`). Unchanged
- `FuelDetail_Create.sql` / `FuelDetail_Index.sql`: purchase detail table (14 columns plus `id`). Now includes `TotalCost` / `CostPerLitre`
- `FuelDetail_AddCost.sql`: adds those two columns to an **existing** `FuelDetail`. **New**
- `Grant-FuelTaxPermissions.sql`: `import_svc` and `report_ro` rights, including `dbo.FuelPrice` (`SELECT` / `INSERT` / `UPDATE (Price)`) for the FCA rows. The `ImportLog` grants have been removed

`dbo.FuelPrice` itself is **not changed**: no rename and no new column.

No new SQL objects are needed for logging. The Task procedures and the new
`TaskHeader` / `TaskExecutionLog` fields already exist, and `TaskUser` has
`EXECUTE` on them.

## Setup
1. **If you created `dbo.FuelTaxDetail` or `dbo.FuelTaxDistance` from earlier
   packages, drop them.** Both came from the wrong sample files:
   `DROP TABLE dbo.FuelTaxDetail; DROP TABLE dbo.FuelTaxDistance;`
2. **`dbo.FuelPrice`:** no table change. Just run `Grant-FuelTaxPermissions.sql` (step 3)
   so `import_svc` can maintain the `FCA` rows.
3. **`dbo.FuelDetail`:**
   - If you already created it, run `FuelDetail_AddCost.sql`.
   - If not, run `FuelDetail_Create.sql` / `FuelDetail_Index.sql`.

   Run the `FuelTaxData_*` scripts too if that table doesn't exist yet, then `Grant-FuelTaxPermissions.sql`.
   The grant script can be re-run safely.
4. **Add the TaskHeader row for Task 3** if it isn't there yet. Add it the same way
   as for the other tasks. `UpdateTaskHeaderStatus` raises an error without it,
   and the run then ends as TASK FAILED. To check:
   `SELECT * FROM dbo.TaskHeader WHERE TaskNumber = 3;` (on SQL1.DBA)
5. **Check the machine that runs the import can reach SQL1 as TaskUser.**
   - **sqlcmd.exe is not needed.** The logging connects with the same .NET SqlClient the
     data load uses: `Server=SQL1; Database=DBA; User Id=TaskUser`.
   - **To test from that machine,** open an SSMS connection to SQL1 as TaskUser.
   - **The TaskUser password** is set in the script's configuration block
     (`$TaskSqlPassword`), the same as in the other Task scripts.
6. **Install ImportExcel for all users** (`Install-Module ImportExcel -Scope AllUsers`,
   from an elevated PowerShell 5.1 window). The SQL Agent CmdExec job runs
   under a different account than yours.
7. Create `C:\Imports\Fuel\`. The script creates `Processed\` and `Failed\` itself.
8. The data load uses the existing `C:\Imports\sqlcred.xml` credential (`import_svc`).
9. Test run: drop the three sample files in `C:\Imports\Fuel\` and run
   `.\Import-FuelTaxData.ps1`. The same lines appear on screen, in
   in `TaskExecutionLog` (there's no local log file):
   - Start: `===== ImportFuelData (Task 3) started on <server> (<ip>) =====`
   - `Files found: 3 (Detail 1, FCA 1, Tax 1)`
   - Per file: `File 1 of 3: ...`, then the type line (e.g. `Type=Detail Range=2026-08-01 to 2026-08-31 Purchases=698 Units=71 Litres=239,798.87`),
     then `Bulk-loaded 698 row(s) into dbo.FuelDetail.`, `Result: Success. Rows read 698, 698 inserted, ...` and `Moved to ...`
   - The FCA file logs `FCA months in file: 22 (21 complete, 1 not yet complete)`, then
     `FCA 2024-12: not written -- file starts part-way through the month`, then
     `FCA months: 0 inserted, 0 updated, 21 already current, 1 not yet complete, ...`
     (all 21 existing `FCA` rows already match). In a month with a new complete month,
     you'd see e.g. `FCA 2026-10: inserted Price 2.3140 (4 weeks, average 231.40 cents)`.
   - Then `Imports: ...`, `Status: OK -- ...` and `===== ImportFuelData finished in hh:mm:ss.cc =====`
   - Exit code 0.

   **Re-running the Tax and Detail files:** every row is a duplicate, `0 inserted`,
   and one WARNING per file, so the status is WARNING and the exit code is 1. That's
   expected for a re-drop. **Re-running the FCA file:** nothing inserted or updated, and status OK.

## Logging (Task 3)
The structure is the same as BackupDegama.ps1:

| Step | Where it goes |
|---|---|
| Every log line (INFO / WARNING / ERROR) | `TaskExecutionLog` via `InsertTaskExecutionLog`, and the console (SQL Agent job history / Scheduled Task output). There's no local log file |
| `Start Task` (Duration 0) and `End Task` (hh:mm:ss.cc) | `TaskDetails` via `InsertTaskDetailRecord`. End Task is written even when the status isn't OK |
| Run result | `TaskHeader` via `UpdateTaskHeaderStatus`. `LastFileName` / `LastFileDate` = the last workbook imported (not failed) in this run. `LastFileCount` = workbooks picked up this run. Plus a one-line summary message |

**Which files are read and recorded:**
- **Only the root of the input folder is read** (`C:\Imports\Fuel\*.xlsx`).
  Subfolders, including `Processed\` and `Failed\`, are never scanned.
- **No file rows are written.** The script doesn't call `UpsertTaskExecutionFile`
  or `MarkTaskExecutionFilesMissing`.
- **Days with no files** send `LastFileName` / `LastFileDate` as NULL and
  `LastFileCount` as 0. Whether that clears the previous values depends on
  `UpdateTaskHeaderStatus`.

**Status and exit code:**
- **FAILED** (exit 1): any file failed, or any ERROR was logged.
- **WARNING** (exit 1): the files imported, but something was logged as a warning.
  That covers duplicates skipped, rows skipped, a totals mismatch, an FCA month
  with fewer than 4 weeks or more than one `FCA` row, or a file that couldn't be moved.
- **OK** (exit 0): everything else, including "No files to import." on days with nothing in the folder.

**Unexpected errors:** if SQL1, the import database or the input folder is
unreachable, or ImportExcel or the credential is missing, the run logs
`TASK FAILED: <reason>`, sets TaskHeader to FAILED (best effort), and exits 1.
There's no End Task row in that case. Files that hadn't been processed stay in
the input folder for the next run.

**What gets logged beyond the old ImportLog row:**
- Run start and the run's settings.
- ImportExcel version, and which login the import connected as.
- Files found, broken down by type.
- For each file:
  - Size and modified date.
  - What was read: period/range, units, litres, weeks.
  - How many existing rows were checked for duplicates.
  - Rows bulk-loaded.
  - For FCA, each `FuelPrice` row changed, old → new.
  - Where the file was moved.
- **Every data warning:**
  - Skipped rows, totals mismatches, unknown columns/measures, and overflow clamps
    become WARNING lines (all `Write-Warning` calls in the script now route through `Write-Log`).
  - Duplicates get one WARNING summary per file, plus the first 10 listed
    (`$MaxDuplicateDetail`), then `... and N more`.
- Run totals and duration.

**SQL logging problems never stop the import.** If `InsertTaskExecutionLog`
fails, the line still appears on the console (and so in the SQL Agent job history if that's how the job runs), but it isn't stored anywhere else. After 3 failures in a row,
SQL logging is switched off for the rest of the run. `Start Task` and
`UpdateTaskHeaderStatus` are different: if they fail, the run is treated as
TASK FAILED, the same as the other Task scripts.

**Incomplete FCA months** (the current month, or the export's lone Dec 30 2024
week) are logged as INFO, not WARNING, so a normal weekly FCA run ends OK.

## Tables

**`dbo.FuelTaxData`**: one row per unit × fuel type × month. Unchanged.

| Source header | Column |
|---|---|
| Unit # / Fuel Type | `VehicleNumber` varchar(10) / `FuelType` varchar(20) |
| Total Kms / Total Litres | `TotalKm` / `TotalLitres` decimal(10,1) |
| Total Miles / Total Gallons | `TotalMiles` / `TotalGallons` decimal(10,1) |
| KPL / MPG / Imp. MPG | `KmPerLitre` / `FuelEconomyMPG` / `FuelEconomyImpMPG` decimal(8,2) |
| *(derived)* | `FuelEconomyL100km`: litres ÷ km × 100, set to 0 when km or litres is 0 |
| *title row / filename* | `PeriodStartDate` / `PeriodEndDate` |
| *(fixed)* | `VehicleCompany` = `CTL`, `SourceFileName`, `ImportDateTime` |

Not imported: Division, Tax Type, Exchange and every `$` column.

**`dbo.FuelDetail`** (new): one row per **fuel purchase**.

| Source header | Column | Notes |
|---|---|---|
| Unit | `VehicleNumber` varchar(10) | Joins to `FuelTaxData` / `PNetTruckData` |
| Purchase Date | `PurchaseDate` date | |
| Quantity | `Quantity` decimal(10,2) | As reported, in `Measure` units |
| Measure | `Measure` varchar(10) | `Litres` on every row in the sample |
| *(derived)* | `Litres` decimal(10,2) | `Quantity` converted to litres (Litres × 1, US gallons × 3.785411784) |
| Cost | `TotalCost` decimal(12,2) | $ for the purchase, as reported |
| *(derived)* | `CostPerLitre` decimal(7,4) | `TotalCost ÷ Litres`, $ per litre. 0 when either is 0 |
| Location | `Location` varchar(100) | Raw, including the supplier tag, e.g. `*EX*Esso-Crewchief,TORONTO` |
| St/Prov | `StateProvince` varchar(3) | `ON` / `QC` in the sample |
| Invoice | `Invoice` varchar(30) | Blank on 478 of 698 rows. Some invoices cover several units |
| Fuel Type | `FuelType` varchar(20) | |
| *(fixed)* | `VehicleCompany` = `CTL`, `SourceFileName`, `ImportDateTime` | |

**Not imported:** Card #, Driver Name, Supplier, Entry Type, Tax Type.

**Cost columns:**
- **Zero-cost rows:** in the August sample, 447 of 698 purchases have Cost = 0.
  These are 374 yard fills (`*YF*` locations) and 73 rows from the "Excel - Generic"
  supplier. Those rows get `TotalCost` = 0 and `CostPerLitre` = 0.
  - **Excluding them:** filter on `TotalCost > 0` when averaging price per litre.
  - **Costing yard fills:** price them from the yard's `FuelPrice` row in effect on the purchase date.
- **Costed rows:** the 251 costed purchases range from $1.8940 to $2.5566 per litre
  and total $211,621.84.
- **Not in the dedup key:** neither cost column is part of it. A re-drop with a
  corrected cost won't create a second row, but it won't update the first one either.

**`dbo.FuelPrice`** (existing table, unchanged): `FuelPriceID`, `StartDate`, `Location`, `Price`

The table holds yard prices (Belleville Yard, Branford Yard, Broker...) as
effective-dated rows, and the FCA monthly average as one row per month with
`Location = 'FCA'`. The FCA import maintains **only the `FCA` rows**.

**How each FCA row is calculated:**
- **Columns read:** only `Effective Date` and `Canada Price`. Nothing else from the file is imported.
- **The row:** `StartDate` = the 1st of the month, and `Price` = the average of
  the weekly Canada Prices dated in that month. Canada Price is in cents per
  litre, so it's divided by 100 and rounded to 4 decimals.
  - Example: September 2026 = (209.9 + 223.2 + 230.7 + 242.8) / 4 = 226.65 ¢ → **2.2665**.
- **This matches your existing rows exactly:** all 21 existing `FCA` rows
  (Jan 2025 to Sep 2026) agreed with this calculation to the 4th decimal.

**Only complete months are written:**
- **The rule:** the export is weekly (Mondays). A month is complete when:
  - the file's last week + 7 days falls after the month's end, so no more weeks
    for that month can come; and
  - the file's first week − 7 days falls before the month's start, so no
    earlier weeks are missing.
- **What waits:** the current month waits until the first week of the next
  month is in the file. A partial month at the start of the file (the lone
  Dec 30 2024) is never written. Both are logged as INFO.
- **Missing weeks:** a complete month with fewer than 4 weeks is written, but
  with a WARNING, since a week may be missing from the export.

**What each import does, per complete month:**
- **No `FCA` row** → INSERT (`StartDate` = the 1st, `Location` = 'FCA', `Price`).
- **One `FCA` row with a different `Price`** → UPDATE, logged with old → new.
- **Matching `Price`** → left alone.
- **More than one `FCA` row in the month** → WARNING. Nothing is changed for that month.
- **All of a file's inserts and updates** run in one transaction.

**Yard rows are never read or changed.** Every query filters on
`Location = 'FCA'`, and the UPDATE also has `Location = 'FCA'` in its WHERE clause
as a guard. SQL column rights can't limit by row, so this is enforced by the script.

## How the workbooks are read
- **All files:**
  - The header row is found by searching for `Unit #` / `Unit` (or `Effective Date` for FCA), not assumed to be a fixed row.
  - Formula values are imported as Excel saved them. If a formula has no saved
    value, the file fails; open the workbook in Excel, save, and drop it again.
  - Only the first worksheet is read, with a warning if there are more.
- **Tax grid:**
  - The month comes from A3 and is cross-checked against the filename
    `TAX_<CUR>_<ACCOUNT>_<yyyyMMM>`. If they disagree, the file fails.
  - The unlabelled totals row is used as a Kms/Litres check, not imported.
- **Fuel Detail:**
  - The range comes from A3 (`August 2026 to August 2026`). The month in the
    filename (`Fuel_Details_August2026`) must fall inside it, or the file fails.
  - Purchases dated outside the range are imported, with a warning.
  - There's no totals row in this export. If a "Total" or blank-unit summary
    line ever appears, it's ignored with a warning.

## Failure and skip rules
| Condition | Result |
|---|---|
| Filename and title row disagree | File fails |
| Neither a known filename nor a known title | File fails (moved to `Failed\`) |
| Required header missing (Tax: Unit #, Fuel Type, Total Kms, Total Litres. Detail: Unit, Purchase Date, Quantity, St/Prov. FCA: Effective Date, Canada Price) | File fails |
| FCA week with an unreadable date or a blank Canada Price | Skipped with a warning. Not zero-filled, because a 0 would drag the average down |
| FCA week listed twice | The first one is used, with a warning if the prices differ |
| FCA month not yet complete | Not written; INFO line with the reason |
| Complete FCA month with fewer than 4 weeks | Written, with a WARNING |
| More than one `FCA` row for a month | WARNING; that month isn't changed |
| Blank Unit | Row skipped with a warning |
| Detail row with a blank or unreadable Purchase Date | Row skipped with a warning (the date is part of the dedup key) |
| Unit longer than 10 characters | Row skipped, not truncated (it's an identity field) |
| Unknown `Measure` (not litres or gallons) | Row imported with `Litres` = 0 and a warning. Add the unit to `$MeasureToLitres` if it's valid |
| Unrecognized column | Ignored with a warning |
| Decimal / varchar overflow | Clamped to 0 / truncated, with a warning |
| Workbook open in Excel when the file is moved | Warning. The file stays in the input folder, and the next run skips it as a duplicate |
| `~$*.xlsx` lock files | Ignored |

## Dedup
- `FuelTaxData`: `(PeriodStartDate, VehicleNumber, FuelType)`.
- `FuelDetail`: `(VehicleNumber, PurchaseDate, Quantity, StateProvince, Location, Invoice)`.
  The export has no transaction ID, and Invoice alone isn't unique (it's
  blank on most rows and shared across units on others). In the August sample
  no two purchases match on even unit + date + quantity, so this key doesn't
  collapse real purchases. If a unit ever legitimately fills the same quantity
  at the same place on the same day with no invoice, the second fill would be
  logged as a `FileDuplicate` and skipped.

The existing-row lookup is one parameterized query per file, scoped to the file's
month (Tax) or purchase-date range (Detail). Keys are normalized so values
read back from SQL match the workbook's values: `220.10` = `220.1`, NULL invoice =
blank, and case-insensitive text.

Skipped duplicates appear in `TaskExecutionLog` as:
- A WARNING summary: `<file> -- N row(s) already in dbo.FuelDetail and N repeated within the file were skipped.`
- INFO detail lines for the first 10, e.g.:
  - `Skipped (already loaded): Unit 160 2026-08-05 78.78 Litres @ *UL*110 Prescott... ON, invoice 7197 (row 6)`
  - `Skipped (repeated in file): Unit 160 Diesel @ 2026-06 (row 10)`

## Tested
The parsers and DataTable build were run (PowerShell with ImportExcel's EPPlus)
against all three samples and a set of variants.

Task logging was first tested end to end through a stand-in `sqlcmd.exe` that recorded every call; the data-load connection was stubbed for the success-path run. It now uses a SqlClient connection instead, because the import machine has no sqlcmd. The SQL text sent is unchanged. Re-tested with SQL1 unreachable: TASK FAILED on the console, exit 1.
- **Success path** (2 good root files, 1 root file with the wrong period, plus a workbook in a subfolder and an old one already in `Processed\`):
  - Only the 3 root files were picked up. The subfolder and `Processed\` files were left alone.
  - The good files moved to `Processed\` and the bad one to `Failed\`.
  - Start Task, the log lines, TaskHeader (FAILED; `LastFileName` = the last
    file imported) and End Task were all written. Exit code 1.
  - No file-recording calls were made.
- **Missing credential:** TASK FAILED, TaskHeader set to FAILED, no End Task, exit 1.
- **SQL1 unreachable:** TASK FAILED on the console, exit 1, no hang. The workbook stayed in the input folder.
- **Parser warnings:** all 6 landed in the log as WARNING lines and set the WARNING count.
- **Quoting:** quotes in file names and messages are escaped (`O''Neil`).
- **Not verified:** the Task procedures' parameter order. The calls follow the
  signatures in your Degama summary, since BackupDegama.ps1 itself wasn't attached.
  Worth comparing the first real run's `TaskExecutionLog` rows with a Degama run.

FCA:
- Sample: 92 weekly prices, Dec 30 2024 to Sep 28 2026. 22 months, 21 complete.
- **All 21 complete months matched the existing `FCA` rows in your `FuelPrice`
  table exactly,** so the first run should insert 0 and update 0.
- Dec 2024 (the lone Dec 30 week) is held back as incomplete.
- A file ending Sep 14: September held back, August written.
- A missing mid-month week: 3 weeks, warned.
- Blank price: skipped.
- Unreadable date: skipped.
- Footnote row: ignored.
- Repeated week with a different price: first kept, warned.
- File without the `FCA_` prefix: routed by sheet name.
- The SQL `INSERT` / `UPDATE` weren't run against a server (no SQL Server here).

Detail:
- Sample: 698 purchases, 71 units, 239,798.87 L. This matched an independent count.
- TotalCost: sums to $211,621.84, matching an independent sum. CostPerLitre for unit 160 on 2026-08-05: 163.85 ÷ 78.78 = 2.0798. No zero-cost row has a CostPerLitre.
- Duplicates against existing DB rows: detected. The simulated rows used SQL-style values (`220.10`, NULL invoice, lower-case province).
- In-file duplicate: detected.
- Blank unit: skipped.
- Blank date: skipped.
- Out-of-range date: imported with a warning.
- Gallons row: 100 gal became 378.54 L.
- Unknown measure: warned, Litres = 0.
- Numeric unit: handled.
- "Grand Total" line: ignored.
- Unknown column: warned.
- Filename month outside the A3 range: file fails.
- Un-named file: routed by its title.
- `TAX_` name on a Detail report: file fails.

Tax:
- The full earlier regression set still passes.

**Not tested against SQL Server**: no instance was available here. The first real run in step 9 above is the check.

## Worth knowing about the sample data
- **Unit 166** (June Tax grid) shows 559 km with 0 litres, so its economy figures come through as 0.

## Still open
- **No local log file** (by request). If SQL1 is unreachable, the only record of
  that run is the console output. To keep it, turn on output logging for the job
  step: SQL Agent's "Output file" option, or redirect output in the Scheduled Task.
- **Purchases loaded before the cost columns were added keep NULL cost.** The
  import skips purchases it already has. To backfill them, delete those months
  (`DELETE FROM dbo.FuelDetail WHERE PurchaseDate BETWEEN ... AND ...`) and re-drop
  the `Fuel_Details` files.
- **Scheduling.** Either keep the SQL Agent CmdExec job, or switch to a Windows
  Scheduled Task like the other Task scripts:
  `powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\PS1\Import-FuelTaxData.ps1`.
  Either way, exit code 1 shows the run as failed.
- **Retired tables.** `dbo.ImportLog` / `dbo.ImportLogDuplicates` are still used
  by the Truck and GPS imports, so leave them in place.
- **Corrected or re-issued months are skipped as duplicates** (Truck convention).
  For Detail, a corrected purchase (e.g. a changed quantity) would import as a *new*
  row alongside the old one. If corrected files are common, delete-and-reload of
  the file's date range is an easy switch.
- Portal report. `report_ro` has `SELECT` on `FuelTaxData` and `FuelDetail`. Its
  access to `FuelPrice` is unchanged.
