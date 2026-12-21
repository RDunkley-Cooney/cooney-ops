#Backup Script
#Checks SQL Backup files are created and recoreds details on CNYSQL1
#Created by Eric Rushlow on 03/23/2020
# (original, replaced by scripts/BackupSQL.ps1 -- Task 18 -- 2026-10-13;
#  credentials removed from this copy)

#Backup Location: B:\SQL
#Backup Files *.BAK Full, *.TRN Transaction

$JobType = "SQL"
$Description = "SQL Backup"
$RunsOn = $env:computername
$ScheduleFrequency = "Daily at 8:00 AM"
$LastRun = Get-ScheduledTask $JobType | Get-ScheduledTaskInfo
$LastRun = get-date -Date $LastRun.LastRunTime -Format ('yyyy-MM-dd hh:mm:ss')

# 1. Upsert BackupHeader (JobType 'SQL') with LastRun -- Invoke-SQLcmd to CNYSQL1/DBA
# 2. UPDATE BackupDetails SET FileOnDisk = NULL WHERE JobType = 'SQL'
#    (note: the detail rows use JobType 'SQL-<server>-<database>', so this never matched them)
# 3. For each *.bak / *.trn under B:\SQL (recursive):
#      FileDate (CreationTime), size + unit (KB/MB/GB/TB), FileType (extension),
#      JobType = 'SQL-CNYSQL1-<db>' if the path contains CNYSQL1, else 'SQL-SRVSQL-<db>'
#      (<db> = folder above the file's folder)
#      insert into BackupDetails if FileName is new, else set FileOnDisk = 'Active'
# No freshness check; nothing was flagged if backups stopped.
