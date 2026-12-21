# Scheduled Tasks – Cleanup & Backup Routines (Consolidated Summary)

Six PowerShell routines replace older batch and ad-hoc scripts. All of them log to the same SQL **Task** tables in `DBA`.
Upload this folder to a new chat to continue the work. The current scripts are in `scripts/`, and the original scripts they replaced are in `samples/`.

## Package contents
```
README_Summary.md                  this file
DEPLOY_NOTES.md                    2026-10-09 rewrite: what changed, first-run checklist, testing
scripts/
  CleanupImaging.ps1               Task 1
  CleanupEDI.ps1                   Task 2
  BackupClarity.ps1                Task 5
  CleanupPDFLogs.ps1               Task 6
  BackupDegama.ps1                 Task 4
  BackupSQL.ps1                    Task 18
sql/
  TaskTables_AddBackupFields.sql   New Task-table fields + 3 procedures (already deployed)
  TaskHeader_Row_BackupSQL.sql     TaskHeader row for Task 18 (run once on SQL1)
samples/
  original-scripts/                The scripts each routine replaced (.bat / old .ps1), plus the retired BackupDetails table
  logs/                            Real log output from test runs
```

## The routines
| # | Script | Runs on | What it does | Original |
|---|---|---|---|---|
| 1 | `CleanupImaging.ps1` | CnyIMG 192.168.64.4 | Deletes files older than 30 days (all subfolders) in `I:\ImgTemp\SynInvoicePrint\Processed`, `I:\ImgTemp\SynInvoicePrint`, `I:\TransfloMobile\Processed`, `C:\Program Files\Microdea\Synergize Process Server\Temp`, `C:\inetpub\logs\LogFiles\W3SVC1` | Batch file with `forfiles /d -30` |
| 2 | `CleanupEDI.ps1` | CnyEDI 192.168.64.10 | Deletes files older than 30 days (all subfolders) in `C:\AceEDI\transportaceedifiles\archive`, `C:\EDI\Export\ARCH_210`, `ARCH_214`, `ARCH_990`, `C:\EDI\Import\Arch`, `C:\997\archive` | Earlier PS1; this was the template for Imaging |
| 5 | `BackupClarity.ps1` | CNYAPP1 192.168.64.39 | Moves new `*.CBK` files from `C:\` to `\\Cnyarc\b$\Clarity\<yyyy>`, then records every `.CBK` under `\\Cnyarc\b$\Clarity` | Eric Rushlow 2020 script (BackupHeader/BackupDetails) |
| 6 | `CleanupPDFLogs.ps1` | (server with `C:\DTMS` and `C:\temp`) | Deletes, top folder only: `C:\temp\adhocjob` *.pdf (any age) and *.log (>32 days), `\\cnydc\company\DegamaStatements` *.pdf (>32 days), `C:\temp\email` *.log (>32 days), `C:\DTMS` *.pdf (any age) | Ad-hoc PS1 |
| 4 | `BackupDegama.ps1` | CNYAR 192.168.64.38 | Deletes files in `\\Cnyarc\b$\Degama\Daily` older than 7 days, runs `C:\PSC\OE102B\bin\_mprshut.exe <db> -C Backup online <target>` for each `*.db` under `C:\DTMS\Live\databases`, checks each backup file, then records every `*.backup` | Old PS1 (BackupHeader/BackupDetails) |
| 18 | `BackupSQL.ps1` | Server with `B:\SQL` (set in the TaskHeader script) | Records every `*.bak` / `*.trn` under `B:\SQL`, then checks each database (`<server>\<database>` folder) has a full backup newer than 26 hours (`$MaxFullAgeHours`; log check `$MaxLogAgeHours` off by default; retired databases in `$ExcludeDatabases`) | Eric Rushlow 2020 script (BackupHeader/BackupDetails) |

Each script's `$TaskNumber` must have a **row in TaskHeader**; scripts 4, 5, 6 and 18 fail without one. PDF Logs is Task 6 and Degama is Task 4 (confirmed 2026-10-09; 7 belongs to the Gate Data import).

## Shared environment (updated 2026-10-09 -- see DEPLOY_NOTES.md)
- **Scripts:** Windows Server 2012 (PowerShell 5.1 compatible), run by Windows Scheduled Task:
  `powershell.exe -NoProfile -ExecutionPolicy Bypass -File <path>\<Script>.ps1`
- **SQL:** server `SQL1`, database `DBA`, login `TaskUser`, through **.NET SqlClient** (the same helpers as the import scripts). `sqlcmd.exe` is no longer needed.
- **Logging:** TaskExecutionLog and the console only. **No local log files** (the old `C:\CleanupScripts\*.log` / `C:\BackupScripts\*.log` are no longer written).

## SQL – Task tables and procedures
| Object | Purpose |
|---|---|
| `InsertTaskDetailRecord` (TaskNumber, ServerName, IP, Step, Duration, Description) | Writes the `'Start Task'` (Duration `0`) and `'End Task'` (Duration `hh:mm:ss.cc`) rows in **TaskDetails** |
| `InsertTaskExecutionLog` (TaskNumber, ServerName, IP, Level, Message) | Writes every log line to **TaskExecutionLog**; Level is INFO / WARNING / ERROR |
| `UpsertTaskExecutionFile` (… FileName, FilePath, FileDate, FileSizeBytes, FileType, RunStamp, `@IsNew OUTPUT`) | Adds one TaskExecutionLog row per backup file; on later runs it updates that row rather than adding another |
| `MarkTaskExecutionFilesMissing` (PathRoot, RunStamp, `@MarkedMissing OUTPUT`) | Sets `FileOnDisk = 'Missing'` on files under PathRoot that this run didn't see |
| `UpdateTaskHeaderStatus` (@TaskNumber, @Status, @Message, @FileName, @FileDate, @FileCount, @RunStamp) | Writes the latest result to **TaskHeader**; raises an error if the TaskHeader row is missing |

The last three procedures, and these nullable fields, come from `sql/TaskTables_AddBackupFields.sql`. It's safe to re-run, and TaskUser gets EXECUTE.
- **TaskHeader:** `LastChecked`, `LastStatus`, `LastFileName`, `LastFileDate`, `LastFileCount`, `LastMessage`
- **TaskExecutionLog:** `FileName`, `FilePath`, `FileDate`, `FileSizeBytes`, `FileType`, `FileOnDisk` (Active / Missing), `FileLastChecked`

The old `BackupHeader` / `BackupDetails` tables (CNYSQL1, `app_ls` login) are retired. Their history was intentionally not migrated.

**Assumptions the SQL relies on:**
- TaskHeader's key column is `TaskNumber`.
- TaskExecutionLog has an IDENTITY column. The procedure finds it with `$IDENTITY`, so its name doesn't matter.

## One logging style (all five, rewritten 2026-10-09)
The earlier "Generation 1 / Generation 2" split is gone. All five now log exactly like the import scripts:
- Server name and IP are read from the machine (`$env:COMPUTERNAME`, `Get-LocalIPv4`).
- `===== <Description> (Task N) started on <server> (<ip>) =====`, a count line for every step, a totals line, `Status:`, then `===== finished in ... =====`.
- A file that can't be deleted (or a backup that fails) is logged as an ERROR and counted; the run carries on.
- **TaskHeader status:** FAILED if any ERROR was logged, WARNING if any warning was logged, otherwise OK. Clarity and BackupSQL also keep STALE / MISSING. End Task is recorded whatever the status.
- **Exit code** is 0 only when OK, so the Scheduled Task shows any problem.
- The `catch` block is only for unexpected errors (share unreachable, SQL1 down). It logs TASK FAILED, sets TaskHeader to FAILED, skips End Task and exits 1.
- Imaging, EDI and PDF Logs share one `Invoke-CleanupRule` function driven by a `$Rules` list (path, filter, days, AgeBy, Recurse). They are still three separate scripts, one per server.

## Helper functions (same in every script, and the same as the imports)
- `Write-Log` writes to the console and `InsertTaskExecutionLog`. A SQL logging failure never stops the task; after 3 in a row SQL logging is turned off for the rest of the run. `Write-Warning` is overridden to go through `Write-Log`.
- `Execute-Sql` / `Execute-SqlBatch` run SQL on one SqlClient connection and throw on error; `PRINT` output is captured (used for the `RESULT|new|missing` line).
- `SqlStr` builds a quoted, escaped `N'...'` literal, or `NULL`. `SqlDate` builds a `yyyy-MM-ddTHH:mm:ss` literal.
- `Write-TaskDetail`, `Set-TaskHeaderStatus`, `Format-Duration`, `Get-RunStatus`.
- `Get-LocalIPv4` returns the first IPv4 address on an adapter with a default gateway.

**Duration format** (`hh:mm:ss.cc`, rounded down):
`"{0:00}:{1:00}:{2:00}.{3:00}" -f [int][Math]::Floor($d.TotalHours), $d.Minutes, $d.Seconds, [int][Math]::Floor($d.Milliseconds/10)`

**Backup file recording** (Clarity, Degama and BackupSQL) runs as one SQL batch:
1. `UpsertTaskExecutionFile` for each file, adding up `@IsNew`
2. `MarkTaskExecutionFilesMissing` for the backup root
3. `PRINT 'RESULT|new|missing'`

`Save-BackupFileRecords` reads that last line and logs `Backup files: N on disk, N new, N marked missing`.

## Routine-specific notes
- **Imaging:** `I:\ImgTemp\SynInvoicePrint` is searched recursively, so its separate `\Processed` entry finds nothing extra. It was kept to match the original.
- **Clarity:** backups are **user-driven, not daily**, so the age check is turned off (`$MaxBackupAgeHours = 0`).
  - LastStatus is OK when at least one `.CBK` is on CNYARC, and MISSING when there are none.
  - Setting `$MaxBackupAgeHours` to more than 0 turns on a STALE check.
  - A name clash in the year folder stops the run rather than overwriting.
  - "No new backup files to move" is normal and logged as INFO.
- **PDF Logs:**
  - Age is based on **CreationTime**, top folder only, both kept from the original.
  - The original's `remove-item -path C:\temp\adhocjob -include *.pdf` likely never deleted anything, because `-Include` needs a path ending in `\*`. **Check that folder before the first run**, since a backlog may be deleted.
  - A failed delete is logged, counted and the run continues; LastStatus is FAILED. A missing folder gives WARNING.
- **Degama:**
  - **How a backup is judged OK:** the exit code must be 0 **and** the file must exist, not be empty, and have been written during this run (LastWriteTime ≥ start − 1 minute). Progress tools can return 0 even when the backup failed.
  - **What gets logged:** `_mprshut` output is captured (with `2>&1`) and logged, with `$ErrorActionPreference` set to `Continue` around the call.
  - **File names:** `MM-dd-yyyy_<db>.db.backup`, unchanged from the original.
  - **Open issue:** the first test run (sample log) failed with "dtms.db – file not updated". Either the backup didn't overwrite that morning's file, or CNYARC's clock is behind CNYAR's. The error line now shows both the file time and the start time. Check with:
    `Get-Date; (Get-Item "\\Cnyarc\b$\Degama\Daily\<file>").LastWriteTime`

## Fixes made to the originals
- **Times:** 24-hour (`HH`; the old `hh` dropped AM/PM). DATETIME values are passed as `yyyy-MM-ddTHH:mm:ss` so they read correctly under any SQL language setting.
- **Backups (Clarity, Degama):**
  - **JobType:** Clarity rows were mislabeled `Degama`.
  - **Junk rows:** the old `Else INSERT ... ('NULL')` added a junk row for every file it had already recorded.
  - **Folder check:** Clarity's `Test-Path -$DPath` had a stray `-`, so the year-folder check never worked.
- **Clarity file dates:** these use LastWriteTime instead of CreationTime, because moving or copying a file to CNYARC resets its creation time.
- **Degama command:** `iex` string building is replaced by a direct `& $exe args` call, so database paths with spaces are safe.

## PowerShell 5.1 / SQL 2008 lessons learned
- **PowerShell 5.1:**
  - No `??` operator.
  - Avoid `Mandatory = $true` in unattended scripts.
  - With `$ErrorActionPreference = "Stop"`, `2>&1` on a native exe throws unless you switch to `Continue` around the call.
  - `Remove-Item -Include` only filters when the path ends in `\*`. Use `Get-ChildItem -Filter`, then delete each file with `-LiteralPath`.
- **SQL Server 2008:**
  - No `CREATE OR ALTER`; drop and recreate procedures instead.
  - Add columns safely with `IF COL_LENGTH(...) IS NULL ALTER TABLE ... ADD`.
  - Inline `DECLARE @x INT = 0` is fine.
