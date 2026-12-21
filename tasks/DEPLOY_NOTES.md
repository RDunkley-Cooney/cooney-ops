# Cleanup & Backup Routines — Deploy Notes (2026-10-09 rewrite)

All five routines were rewritten so their **logging matches the import scripts**
(Fuel / Gate / Driver / Truck / GPS). What each routine deletes, moves or backs up
is **unchanged**.

| Task | Script | Runs on |
|---|---|---|
| 1 | `CleanupImaging.ps1` | CnyIMG |
| 2 | `CleanupEDI.ps1` | CnyEDI |
| 4 | `BackupDegama.ps1` | CNYAR |
| 5 | `BackupClarity.ps1` | CNYAPP1 |
| 6 | `CleanupPDFLogs.ps1` | the server with `C:\DTMS` and `C:\temp` |

## What changed (all five)

| | Before | Now |
|---|---|---|
| SQL calls | `sqlcmd.exe` (had to be installed on each server) | .NET SqlClient, one connection per run. **sqlcmd is no longer needed** |
| Local log file | `C:\CleanupScripts\*.log`, `C:\BackupScripts\*.log` | **None.** TaskExecutionLog and the console only. The old .log files are no longer written; delete them when you like |
| SQL logging failure | each line retried | after 3 failures in a row, SQL logging turns off for the rest of the run (console only); the cleanup still runs |
| Run status in TaskHeader | Gen 2 only (Clarity, PDF, Degama) | **all five**: OK / WARNING / FAILED (Clarity also STALE / MISSING) |
| Exit code | Imaging/EDI: 0 unless stopped | **0 only when OK**, otherwise 1, so the Scheduled Task shows any problem |
| Start/finish lines | "Task N started" ... | `===== <Description> (Task N) started on <server> (<ip>) =====` ... `===== finished in hh:mm:ss.cc =====`, plus a `Status:` line, as in the imports |
| Server name / IP | Imaging/EDI typed into the script | read from the machine (`$env:COMPUTERNAME`, gateway adapter's IPv4) |

## What changed for Imaging (1) and EDI (2) specifically

- **A file that can't be deleted no longer stops the run.** It's logged as an ERROR
  and counted, the rest are deleted, End Task is recorded, and the status is FAILED.
  Before, the first failed delete ended the run with nothing after it recorded.
- **Totals line and per-folder Result lines**, the same as PDF Logs.
- **Folders are now a `$Rules` list** (path, filter, age, CreationTime or
  LastWriteTime, subfolders yes/no), the same function as PDF Logs. The folders and
  the 30-day / LastWriteTime / all-subfolders rule are unchanged.
- **A missing folder makes the run WARNING (exit 1).** Before, it was logged as a
  WARNING but the task still exited 0. If a folder is expected to be absent on that
  server, remove it from `$Rules`.
- **ServerName becomes the real computer name**, e.g. `CNYIMG` instead of the typed
  `CnyIMG`. Filter TaskDetails / TaskExecutionLog case-insensitively, or by TaskNumber.

## Before the first run (each server)

1. **TaskHeader rows** must exist for Tasks **1, 2, 4, 5 and 6**.
   `UpdateTaskHeaderStatus` raises an error without one. Imaging (1) and EDI (2)
   never called it before, so check those two:
   `SELECT TaskNumber FROM DBA.dbo.TaskHeader WHERE TaskNumber IN (1,2,4,5,6);`
2. **Set `$TaskSqlPassword`** near the top of each script to the real `TaskUser`
   password. All five still have the placeholder `"Password"`.
3. **Network access to SQL1 (port 1433)** from each server. It was already needed for
   sqlcmd, so nothing new.
4. **Degama moved from Task 7 to Task 4.** Replace the script on CNYAR. Earlier
   Degama runs stay logged under 7.
5. The Scheduled Task command line is unchanged:
   `powershell.exe -NoProfile -ExecutionPolicy Bypass -File <path>\<Script>.ps1`
6. **PDF Logs, first run:** the original `C:\temp\adhocjob` *.pdf delete probably
   never worked (`-Include` without `\*`). The rule is unchanged, so the first run may
   clear a backlog. Check that folder first.
7. **Degama open issue (unchanged):** the first test run failed with "dtms.db - file
   not updated". The error line shows both the file time and the backup start time;
   compare clocks with `Get-Date; (Get-Item "\\Cnyarc\b$\Degama\Daily\<file>").LastWriteTime`.

`TaskTables_AddBackupFields.sql` (already deployed) is unchanged and still required
by Clarity and Degama (`UpsertTaskExecutionFile`, `MarkTaskExecutionFilesMissing`).

## Testing performed

Tested in PowerShell 7 on Linux with SQL1 stubbed out (every SQL statement captured
to a file), against temporary folders:
- **Imaging, EDI, PDF Logs vs the previous versions on identical folders:** the
  same files deleted. Covered: 30-day cutoff, subfolders, Imaging's nested
  `SynInvoicePrint\Processed`, PDF's any-age and top-folder-only rules.
- **Locked file (EDI):** logged as an ERROR, the other 11 files deleted, status
  FAILED, End Task recorded, exit 1.
- **Missing folder:** WARNING, exit 1.
- **Clarity:**
  - Normal run: 2 moved to the year folder, 3 file records, status OK, exit 0.
  - Name clash: TASK FAILED, TaskHeader FAILED, no End Task.
  - Empty archive: status MISSING, End Task recorded, exit 1.
- **Degama** (fake `_mprshut` that also writes to stderr):
  - Both backups OK: 7-day cleanup run, 3 file records, status OK, exit 0.
  - Exit code 2, or exit 0 with no file written: Backup FAILED with the reason,
    status FAILED, End Task recorded.
  - Stderr lines are logged without aborting the run.
- **SQL1 unreachable:** TASK FAILED, exit 1.

**Not run on the Windows servers or against SQL1.** Run each one once by hand and
check TaskExecutionLog / TaskHeader before leaving it to the schedule.

## BackupSQL.ps1 (Task 18) -- 2026-10-13

Replaces Eric Rushlow's 2020 SQL backup script (BackupHeader / BackupDetails on CNYSQL1
via Invoke-Sqlcmd with a hard-coded login). Same helpers, logging and statuses as
BackupClarity / BackupDegama.

What it does: records every *.bak / *.trn under B:\SQL in TaskExecutionLog
(UpsertTaskExecutionFile; files gone since last run marked Missing), then checks each
database folder (B:\SQL\<server>\<database>\...) has a full backup newer than 26 hours.
Status OK / WARNING / STALE (a database too old) / MISSING (no files) / FAILED.
New vs the old script: the age check (the old one only recorded files), 24-hour times,
no hard-coded credentials, no Get-ScheduledTask lookup (TaskHeader holds the last run).

Settings at the top: $MaxFullAgeHours = 26, $MaxLogAgeHours = 0 (off; set to e.g. 2 if
log backups run hourly), $ExcludeDatabases = @() (folder names of retired databases whose
old files are still on B:, otherwise they show as STALE).

Deploy:
1. SQL1 / DBA: sql/TaskHeader_Row_BackupSQL.sql (edit @Server first).
2. Copy scripts/BackupSQL.ps1 to the server with B:\SQL; set $TaskSqlPassword.
3. Point the existing 8:00 AM Scheduled Task at it:
   powershell.exe -NoProfile -ExecutionPolicy Bypass -File <path>\BackupSQL.ps1
4. Run it once by hand. First run: every file shows as new. If an old database shows
   STALE, add its folder name to $ExcludeDatabases.
Tested with stubbed SQL (PowerShell 7): OK / STALE / excluded / empty folder (MISSING)
/ unreachable folder (TASK FAILED). Not yet run on the server.
2026-10-13 (after first server run, 3250 files: 210 full / 3040 log): the log now has a
line per server (databases, full / log counts, total size) after the "Found" line, and each
database's OK / STALE line shows its own full / log counts. SQL command timeout raised to
600 s for this script (one EXEC per file in the record batch).
