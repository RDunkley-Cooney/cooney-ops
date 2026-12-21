# Shared import framework: CooneyImport.psm1 (2026-12-01)

Every PowerShell import used to carry its own copy of about 300 lines of shared code: logging, Task status, file moves, the per-file log, and now run counts and rejected rows. It also carried the TaskUser password. All of that now lives in **one module**. Each import keeps only its settings and the code that reads its files.

## Files
| File | Where it goes on SYSTEMS-PC |
|---|---|
| `imports/lib/CooneyImport.psm1` | `C:\Imports\Lib\CooneyImport.psm1` |
| `imports/lib/New-TaskCredential.ps1` | anywhere, e.g. `C:\Imports\Lib\`. Run it once. |
| `imports/gate/Import-GateData.ps1` (Task 7) | over the old one: now uses the module |
| `imports/fuel-yard/Import-FuelYard.ps1` (Task 31) | over the old one: now uses the module |

## Deploy, in this order
1. **CnySQL1:**
   - run `checks/feed-deliveries/sql/04_FeedRun.sql`;
   - then `05_FeedRowException.sql`;
   - then `04_FeedRun.sql` again.
   Skip any already done.
2. **SYSTEMS-PC, the module:** create `C:\Imports\Lib` and copy `CooneyImport.psm1` into it.
3. **SYSTEMS-PC, the TaskUser credential** (once): open PowerShell **as the Windows account the scheduled tasks run under**, then run:
   ```powershell
   powershell -ExecutionPolicy Bypass -File C:\Imports\Lib\New-TaskCredential.ps1
   ```
   - Enter the TaskUser password when asked. It tests the login before saving `C:\Imports\taskcred.xml`.
   - The file is encrypted with Windows DPAPI, so only that account on that PC can read it. That's the same method as `sqlcred.xml`.
   - If the tasks run as a service account, start the window with `runas /user:DOMAIN\account powershell.exe` and run the script from there.
4. **SYSTEMS-PC, the imports:** copy the two scripts over the old ones.
   - Fuel Yard: keep your `-AccessPath` default line.
   - There's no password line to keep any more.
5. **Check:**
   - Run each scheduled task once, or wait for its next run.
   - Its log starts with `... started on SYSTEMS-PC (...), CooneyImport 1.0.0 (2026-12-01)`.
   - `SELECT TOP 20 * FROM dbo.vFeedRun ORDER BY RunID DESC` shows its files.

**To undo:** copy the old scripts back. They don't use the module or the credential file.

## Updating later
- **Changing the shared behaviour:** replace `C:\Imports\Lib\CooneyImport.psm1`. Every converted import uses the new version on its next run, and the start line shows the version.
- **TaskUser password changes:** re-run `New-TaskCredential.ps1` once, as the task account.

## What the module provides
| Function | Use |
|---|---|
| `Initialize-ImportTask -TaskNumber -Description` | first, at the top of the script |
| `Start-ImportTask` | SQL logging on, Start Task, the start line |
| `Write-Log`, `Write-Warning` | console + TaskExecutionLog |
| `Complete-ImportFile -File -Folder -Result -Detail -Counts -StartedAt` | moves the file to Processed / Failed / NotOurs, then writes the per-file log, the FeedRun row and its rejected rows |
| `Add-RowException` | one rejected row of the current file |
| `Complete-ImportTask -Message ...` | TaskHeader status from what was logged, End Task, returns the exit code |
| `Stop-ImportTaskFailed $_` | for the catch block |
| `Close-ImportTask` | for the finally block |
| `Get-ImportCredential` | the import_svc DPAPI file, unchanged |

## Converting the other imports (one at a time)
1. **Order:** tank monitor (32), fuel data (3), driver summary (14), service drivers (21), broker pay (23), driver pay (27).
2. **Each conversion:**
   - remove the copied helpers, add the module import and `Initialize-ImportTask`;
   - count each file's rows into Received / Inserted / Updated / Rejected / Duplicate / Skipped;
   - add `Add-RowException` where rows are rejected.
3. **The old script keeps running until its replacement is deployed.**
4. **Python loaders on Debian** (SpeedGauge 29, PeopleNet OI 30, Platform Science 19): a matching small Python module comes after the PowerShell imports.

## Not tested here
- The scripts parse under PowerShell 7.
- The module's start / fail / file-move paths were run against a test folder without a database.
- Nothing has run against SQL Server or Windows PowerShell 5.1 yet. The first scheduled run is the real check.
