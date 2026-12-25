# Fuel tax grid, Fuel Details and FCA files: dropped in the FuelYard Inbox (2026-12-25)
- **Drop them** in `C:\Imports\FuelYard\Inbox`, like every other fuel file. Task 31 sorts them; Task 3 loads them on its next run after that.
- **Own folders**, each with `Processed` and `Failed` (made by the scripts):

| File | Folder |
|---|---|
| Fuel tax grid (`TAX_CDN_...xlsx`) | `C:\Imports\FuelYard\FuelTax` |
| Fuel Details (`Fuel_Details_...xlsx`) | `C:\Imports\FuelYard\FuelDetails` |
| FCA price export (`FCA_...xlsx`) and weekly e-mail (`.msg` / `.eml`) | `C:\Imports\FuelYard\FCA` |

- Recognised by name, else by title, sheet name or the "Canada Price" heading. Any e-mail counts as FCA (as before). A file can also go straight in its own folder.
- **Old folder:** `C:\Imports\Fuel` is still read; a file dropped there ends up in its type's new folder. Leave its `Processed` / `Failed` where they are: the import log points at them.
- Nothing about what is loaded, the tables or the feed schedules changes (schedules go by file name). No SQL, no grants, no Intranet change.

## Run order (SYSTEMS-PC)
1. Check that both live scripts match the repo copies from before this change (commit e89b4ca).
2. In `C:\PS1`, rename the two scripts to `Import-FuelTaxData_before_inbox_20261225.ps1` and `Import-FuelYard_before_inbox_20261225.ps1`.
3. Copy in both new scripts together, then `Unblock-File` them. The old Task 3 doesn't read the new folders, so don't copy only Import-FuelYard.
4. Drop a file in the Inbox (one already loaded is fine: its rows count as duplicates, status WARNING). Run Task 31, then Task 3.
   - Task 31 log: `Inbox: <file> -> FuelDetails (...)`
   - Task 3 log: `Input: C:\Imports\FuelYard\FuelTax, C:\Imports\FuelYard\FuelDetails, C:\Imports\FuelYard\FCA, C:\Imports\Fuel`
   - If that line shows anything else, the job passes `-InputPath`: take it off.

## Check
    SELECT TOP (30) TaskNumber, LogDateTime, LogMessage FROM dbo.TaskExecutionLog
    WHERE TaskNumber IN (3, 31) AND (LogMessage LIKE 'Inbox:%' OR LogMessage LIKE 'Input:%' OR LogMessage LIKE '%Moved to%')
    ORDER BY LogDateTime DESC;

## Status and FCA fix (2026-12-25)
- Steps 1 to 4 done: `Fuel Update Effective 2026-12-28.msg` went Inbox -> `FCA` -> `FCA\Processed` (Dec 28 week and the December average inserted).
- That run gave 23 false warnings, "FCA 2025-01 has 3 'FCA Monthly' rows ... Remove the extra row(s)". **There are no extra rows; delete nothing.** An older fault
  in `Import-FuelTaxData.ps1`: a single row's 3 fields were counted as 3 rows (2 for a week). It also meant a changed FCA price was never updated.
- Fixed, and live on SYSTEMS-PC since 2026-12-25 11:13 (Dec 21 and Dec 28 e-mails re-read: 24 months already current, no warnings, status OK). No saved monthly price differed from its weeks.
- `Import-FuelYard.ps1` with the declined report as a PDF is live too (fuel-yard/DEPLOY_NOTES_20261223_PetroPassDeclined.md).
- Rob moved the older processed FCA e-mails into `FuelYard\FCA\Processed`; the import log still shows their old location.
