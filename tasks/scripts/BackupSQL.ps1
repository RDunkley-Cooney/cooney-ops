# ============================================================
# BackupSQL.ps1  (Task 18)
# Runs on the server that holds the SQL backup drive (B:\SQL), as a
# Windows Scheduled Task, daily at 8:00 AM.
# Checks the SQL Server backup files (*.bak full, *.trn transaction log)
# under B:\SQL, records every one in TaskExecutionLog (files no longer on
# disk are marked Missing), and flags any database whose newest full
# backup is too old. Replaces Eric Rushlow's 2020 script, which wrote to
# BackupHeader / BackupDetails on CNYSQL1 and did not check freshness.
#
# Backups are expected as B:\SQL\<server>\<database>\<folder>\<file>
# (the old script took the database from the folder above the file's
# folder, and the server from the path). Each database is checked on its
# own.
#
# Logging matches the import scripts: TaskDetails Start/End Task,
# every line to TaskExecutionLog (and the console), result in
# TaskHeader. Exit code 0 only when OK. No local log file; sqlcmd.exe
# and Invoke-Sqlcmd are not needed (uses .NET SqlClient). Windows
# PowerShell 5.1 compatible.
#
# Requires: a TaskHeader row for TaskNumber 18 (sql/TaskHeader_Row_BackupSQL.sql),
# the real TaskUser password below, and TaskTables_AddBackupFields.sql
# (already deployed).
# ============================================================

$ErrorActionPreference = "Stop"

# ------------------------------------------------------------
# Task logging (shared Task framework on SQL1, same login as the
# imports and the other routines)
# ------------------------------------------------------------
$TaskSqlServer   = "SQL1"
$TaskSqlDatabase = "DBA"
$TaskSqlUser     = "TaskUser"
$TaskSqlPassword = "Password"       # same TaskUser login as the other Task scripts
$ServerName      = $env:COMPUTERNAME
if (-not $ServerName) { $ServerName = [Environment]::MachineName }

# ------------------------------------------------------------
# Configuration
# ------------------------------------------------------------
$TaskNumber        = 18
$ScriptName        = "BackupSQL"
$Description       = "SQL Backup"

$BackupRoot        = "B:\SQL"
$FullExtension     = ".bak"                     # Full backups
$LogExtension      = ".trn"                     # Transaction log backups
$MaxFullAgeHours   = 26                         # Newest .bak per database must be newer than this (0 = no check)
$MaxLogAgeHours    = 0                          # Newest .trn per database (0 = no check; set e.g. 2 if logs run hourly)
$ExcludeDatabases  = @()                        # Folder names of retired databases to skip in the age check, e.g. @("OldDB")

# ------------------------------------------------------------
# Task framework helpers -- same as the import scripts
# (Import-DriverData.ps1 / Import-TruckData.ps1 / Import-GPSData.ps1):
#   Write-Log        console + InsertTaskExecutionLog. A SQL logging
#                    failure never stops the task; after 3 in a row,
#                    SQL logging is turned off for the rest of the run.
#                    No local log file.
#   Execute-Sql      one statement, throws on failure
#   Execute-SqlBatch a multi-statement batch; returns its PRINT output
#   Both use one System.Data.SqlClient connection to SQL1 as TaskUser,
#   so sqlcmd.exe isn't needed on the server.
# ------------------------------------------------------------

$script:TaskSqlEnabled  = $false
$script:TaskConnection  = $null
$script:TaskSqlMessages = New-Object System.Collections.Generic.List[string]
$script:TaskSqlFailures = 0
$script:WarningCount    = 0
$script:ErrorCount      = 0
$IP = "0.0.0.0"

function Get-LocalIPv4 {
    # First IPv4 address on an adapter with a default gateway (picks the
    # LAN address on servers with more than one adapter).
    try {
        $Cfg = Get-WmiObject Win32_NetworkAdapterConfiguration -Filter "IPEnabled = TRUE" |
            Where-Object { $_.DefaultIPGateway } |
            Select-Object -First 1
        if ($Cfg) {
            $Addr = $Cfg.IPAddress |
                Where-Object { $_ -match '^\d{1,3}(\.\d{1,3}){3}$' } |
                Select-Object -First 1
            if ($Addr) { return $Addr }
        }
    }
    catch { }
    return "0.0.0.0"
}

function SqlStr {
    # N'...' literal (quotes escaped) or NULL.
    param([object]$Value)
    if ($null -eq $Value -or $Value -eq [DBNull]::Value) { return "NULL" }
    return "N'" + ([string]$Value).Replace("'", "''") + "'"
}

function SqlDate {
    # DATETIME literal in the unambiguous yyyy-MM-ddTHH:mm:ss form, or NULL.
    param([object]$Value)
    if ($null -eq $Value -or $Value -eq [DBNull]::Value) { return "NULL" }
    return "'" + ([datetime]$Value).ToString("yyyy-MM-ddTHH:mm:ss", [System.Globalization.CultureInfo]::InvariantCulture) + "'"
}

function Get-TaskConnection {
    # One connection to SQL1 for the whole run; reopened if it has dropped.
    if ($null -eq $script:TaskConnection) {
        $cs = "Server=$TaskSqlServer;Database=$TaskSqlDatabase;User Id=$TaskSqlUser;Password=$TaskSqlPassword;Connect Timeout=15;Application Name=$ScriptName"
        $script:TaskConnection = New-Object System.Data.SqlClient.SqlConnection($cs)
        # PRINT output (e.g. the RESULT|new|missing line) arrives as info messages.
        $messages = $script:TaskSqlMessages
        $handler = [System.Data.SqlClient.SqlInfoMessageEventHandler] { param($sender, $e) [void]$messages.Add($e.Message) }.GetNewClosure()
        $script:TaskConnection.add_InfoMessage($handler)
    }
    if ($script:TaskConnection.State -ne [System.Data.ConnectionState]::Open) {
        if ($script:TaskConnection.State -ne [System.Data.ConnectionState]::Closed) { $script:TaskConnection.Close() }
        $script:TaskConnection.Open()
    }
    return $script:TaskConnection
}

function Execute-SqlBatch {
    # Runs a batch on SQL1 and returns any PRINT output as lines. Throws on
    # a SQL error (e.g. UpdateTaskHeaderStatus raising for a missing row).
    param([string]$Sql)
    $conn = Get-TaskConnection
    $script:TaskSqlMessages.Clear()
    $cmd = $conn.CreateCommand()
    $cmd.CommandText = $Sql
    $cmd.CommandTimeout = 600      # B:\SQL holds 3000+ files; the record batch has one EXEC per file
    [void]$cmd.ExecuteNonQuery()
    return @($script:TaskSqlMessages | ForEach-Object { [string]$_ })
}

function Execute-Sql {
    param([string]$Query)
    return Execute-SqlBatch -Sql $Query
}

function Write-Log {
    param(
        [Parameter(Mandatory = $false, Position = 0)][string]$Message,
        [Parameter(Position = 1)][ValidateSet("INFO", "WARNING", "ERROR")][string]$Level = "INFO"
    )

    if ($Level -eq "WARNING") { $script:WarningCount++ }
    if ($Level -eq "ERROR")   { $script:ErrorCount++ }

    switch ($Level) {
        "WARNING" { Microsoft.PowerShell.Utility\Write-Warning $Message }
        "ERROR"   { Write-Host $Message -ForegroundColor Red }
        default   { Write-Host $Message }
    }

    if ($script:TaskSqlEnabled) {
        $msg = $Message
        if ($msg.Length -gt 4000) { $msg = $msg.Substring(0, 3997) + "..." }
        try {
            Execute-Sql ("EXEC dbo.InsertTaskExecutionLog {0}, {1}, {2}, {3}, {4};" -f `
                $TaskNumber, (SqlStr $ServerName), (SqlStr $IP), (SqlStr $Level), (SqlStr $msg)) | Out-Null
            $script:TaskSqlFailures = 0
        }
        catch {
            $script:TaskSqlFailures++
            Microsoft.PowerShell.Utility\Write-Warning "SQL logging failed: $($_.Exception.Message)"
            if ($script:TaskSqlFailures -ge 3) {
                $script:TaskSqlEnabled = $false
                Microsoft.PowerShell.Utility\Write-Warning "SQL logging disabled for the rest of this run; remaining lines go to the console only."
            }
        }
    }
}

# Every Write-Warning in this script goes through Write-Log, so it lands in
# TaskExecutionLog and counts toward the run's WARNING status.
function Write-Warning {
    param([Parameter(Position = 0)][string]$Message)
    Write-Log -Message $Message -Level WARNING
}

function Write-TaskDetail {
    # 'Start Task' (Duration 0) / 'End Task' (Duration hh:mm:ss.cc) in TaskDetails.
    param([string]$Step, [string]$Duration)
    Execute-Sql ("EXEC dbo.InsertTaskDetailRecord {0}, {1}, {2}, {3}, {4}, {5};" -f `
        $TaskNumber, (SqlStr $ServerName), (SqlStr $IP), (SqlStr $Step), (SqlStr $Duration), (SqlStr $Description)) | Out-Null
}

function Set-TaskHeaderStatus {
    # Throws if the TaskHeader row for $TaskNumber is missing (the procedure
    # raises an error) -- the caller decides what to do with that.
    # TaskHeader.LastMessage is NVARCHAR(500).
    param([string]$Status, [string]$Message, [string]$FileName, [object]$FileDate, [object]$FileCount, [datetime]$RunStamp)
    if ($Message -and $Message.Length -gt 500) { $Message = $Message.Substring(0, 497) + "..." }
    $countSql = $(if ($null -eq $FileCount) { "NULL" } else { [string][int]$FileCount })
    Execute-Sql ("EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = {0}, @Status = {1}, @Message = {2}, @FileName = {3}, @FileDate = {4}, @FileCount = {5}, @RunStamp = {6};" -f `
        $TaskNumber, (SqlStr $Status), (SqlStr $Message), (SqlStr $FileName), (SqlDate $FileDate), $countSql, (SqlDate $RunStamp)) | Out-Null
}

function Format-Duration {
    # hh:mm:ss.cc, rounded down, for TaskDetails.
    param([TimeSpan]$Span)
    return "{0:00}:{1:00}:{2:00}.{3:00}" -f [int][Math]::Floor($Span.TotalHours), $Span.Minutes, $Span.Seconds, [int][Math]::Floor($Span.Milliseconds / 10)
}

function Format-Size {
    param([long]$Bytes)
    if     ($Bytes -ge 1GB) { return "{0:N2} GB" -f ($Bytes / 1GB) }
    elseif ($Bytes -ge 1MB) { return "{0:N2} MB" -f ($Bytes / 1MB) }
    elseif ($Bytes -ge 1KB) { return "{0:N2} KB" -f ($Bytes / 1KB) }
    else                    { return "$Bytes B" }
}

function Get-RunStatus {
    # FAILED if any ERROR was logged (or $Failed), WARNING if any warning
    # was logged, otherwise OK -- same rule as the imports.
    param([bool]$Failed = $false)
    if ($Failed -or $script:ErrorCount -gt 0) { return "FAILED" }
    if ($script:WarningCount -gt 0) { return "WARNING" }
    return "OK"
}

# ------------------------------------------------------------
# Record every backup file in TaskExecutionLog (one SQL batch):
# UpsertTaskExecutionFile per file, then MarkTaskExecutionFilesMissing
# for the backup root, then PRINT 'RESULT|new|missing'.
# Returns @{ New; Missing } ("?" if the RESULT line wasn't returned).
# ------------------------------------------------------------
function Save-BackupFileRecords {
    param([object[]]$Files, [string]$Root, [datetime]$RunStamp)

    $stamp = SqlDate $RunStamp
    $sb = New-Object System.Text.StringBuilder
    [void]$sb.AppendLine("SET NOCOUNT ON;")
    [void]$sb.AppendLine("DECLARE @IsNew BIT, @NewCount INT, @MissingCount INT;")
    [void]$sb.AppendLine("SET @NewCount = 0;")

    foreach ($file in $Files) {
        $fileType = $file.Extension.TrimStart(".")
        if ($fileType.Length -gt 10) { $fileType = $fileType.Substring(0, 10) }
        [void]$sb.AppendLine(("EXEC dbo.UpsertTaskExecutionFile {0}, {1}, {2}, {3}, {4}, '{5}', {6}, {7}, {8}, @IsNew OUTPUT;" -f `
            $TaskNumber, (SqlStr $ServerName), (SqlStr $IP), (SqlStr $file.Name), (SqlStr $file.DirectoryName),
            $file.LastWriteTime.ToString("yyyy-MM-dd", [System.Globalization.CultureInfo]::InvariantCulture), $file.Length,
            (SqlStr $fileType), $stamp))
        [void]$sb.AppendLine("SET @NewCount = @NewCount + ISNULL(@IsNew, 0);")
    }

    # Anything recorded under the backup root that was not seen this run is gone.
    [void]$sb.AppendLine(("EXEC dbo.MarkTaskExecutionFilesMissing {0}, {1}, @MissingCount OUTPUT;" -f (SqlStr $Root), $stamp))
    [void]$sb.AppendLine("PRINT 'RESULT|' + CAST(@NewCount AS VARCHAR(10)) + '|' + CAST(@MissingCount AS VARCHAR(10));")

    $output = Execute-SqlBatch -Sql $sb.ToString()

    $result = @{ New = "?"; Missing = "?" }
    $line = @($output) | Where-Object { "$_" -match '^RESULT\|(\d+)\|(\d+)' } | Select-Object -Last 1
    if ("$line" -match '^RESULT\|(\d+)\|(\d+)') { $result.New = $Matches[1]; $result.Missing = $Matches[2] }
    return $result
}

# ------------------------------------------------------------
# One entry per database: B:\SQL\<server>\<database>\<folder>\<file>
# -> key "<server>\<database>" (the path between the root and the
# folder holding the file's folder). Files directly under a database
# folder, or shallower, are grouped by their own folder instead.
# ------------------------------------------------------------
function Get-BackupSetName {
    param([System.IO.FileInfo]$File, [string]$RootFull)
    $rootFull = $RootFull.TrimEnd('\', '/')
    $dir = $File.Directory
    $set = $dir.Parent
    if ($null -eq $set -or $set.FullName.TrimEnd('\', '/').Length -le $rootFull.Length) { $set = $dir }
    $rel = $set.FullName.Substring([Math]::Min($rootFull.Length, $set.FullName.Length)).TrimStart('\', '/')
    if (-not $rel) { $rel = "(root)" }
    return $rel
}

# ------------------------------------------------------------
# Main -- skipped when the script is dot-sourced (for testing).
#
# Start Task -> find backup files -> record files -> age check per
# database -> TaskHeader status -> End Task -> exit 0 (OK) / 1 (anything
# else). Status: OK, WARNING (warnings logged), STALE (a database's newest
# full -- or log, if that check is on -- backup is too old), MISSING (no
# backup files at all) or FAILED. An unreachable B:\SQL or SQL1 down
# stops the run: TASK FAILED, TaskHeader FAILED (best effort), exit 1,
# no End Task row.
# ------------------------------------------------------------

if ($MyInvocation.InvocationName -eq '.') { return }

$script:TaskSqlEnabled = $true
$IP             = Get-LocalIPv4
$RunStart       = Get-Date
$exitCode       = 1
$statusRecorded = $false

try {
    Write-TaskDetail -Step "Start Task" -Duration "0"
    Write-Log ("===== {0} (Task {1}) started on {2} ({3}) =====" -f $Description, $TaskNumber, $ServerName, $IP)

    if (-not (Test-Path -LiteralPath $BackupRoot)) { throw "Backup location not reachable: $BackupRoot" }

    # --- Find and record every backup file -------------------------------
    $Files = @(Get-ChildItem -LiteralPath $BackupRoot -File -Recurse -ErrorAction Stop |
        Where-Object { $_.Extension -eq $FullExtension -or $_.Extension -eq $LogExtension })
    $FullCount = @($Files | Where-Object { $_.Extension -eq $FullExtension }).Count
    $LogCount  = $Files.Count - $FullCount
    Write-Log "Found $($Files.Count) backup file(s) in $BackupRoot ($FullCount full, $LogCount log)"

    # Per server: databases and file counts (server = first folder under the root)
    $RootFull = (Resolve-Path -LiteralPath $BackupRoot).ProviderPath
    $Sets = @($Files | Group-Object -Property { Get-BackupSetName -File $_ -RootFull $RootFull } | Sort-Object Name)
    foreach ($Srv in ($Sets | Group-Object -Property { ($_.Name -split '[\\/]')[0] } | Sort-Object Name)) {
        $SrvFiles = @($Srv.Group | ForEach-Object { $_.Group })
        $SrvFull  = @($SrvFiles | Where-Object { $_.Extension -eq $FullExtension }).Count
        $SrvBytes = ($SrvFiles | Measure-Object -Property Length -Sum).Sum
        Write-Log ("  {0}: {1} database(s), {2} full, {3} log, {4}" -f $Srv.Name, $Srv.Count, $SrvFull, ($SrvFiles.Count - $SrvFull), (Format-Size $SrvBytes))
    }

    $Recorded = Save-BackupFileRecords -Files $Files -Root $BackupRoot -RunStamp $RunStart
    Write-Log "Backup files: $($Files.Count) on disk, $($Recorded.New) new, $($Recorded.Missing) marked missing"

    # --- Age check per database ------------------------------------------
    $Stale = 0; $Checked = 0; $Skipped = 0
    foreach ($Set in $Sets) {
        $DbName = Split-Path -Leaf $Set.Name
        if ($ExcludeDatabases -contains $DbName) {
            $Skipped++
            Write-Log "Skipped (excluded): $($Set.Name)"
            continue
        }
        $Checked++

        $NewestFull = $Set.Group | Where-Object { $_.Extension -eq $FullExtension } | Sort-Object LastWriteTime -Descending | Select-Object -First 1
        $NewestLog  = $Set.Group | Where-Object { $_.Extension -eq $LogExtension }  | Sort-Object LastWriteTime -Descending | Select-Object -First 1
        $FullText = $(if ($NewestFull) { "$($NewestFull.LastWriteTime.ToString('yyyy-MM-dd HH:mm')) ($(Format-Size $NewestFull.Length))" } else { "none" })
        $LogText  = $(if ($NewestLog)  { $NewestLog.LastWriteTime.ToString('yyyy-MM-dd HH:mm') } else { "none" })
        $SetFull  = @($Set.Group | Where-Object { $_.Extension -eq $FullExtension }).Count
        $Counts   = "$SetFull full, $($Set.Count - $SetFull) log"

        $Problems = @()
        if ($MaxFullAgeHours -gt 0) {
            if (-not $NewestFull) { $Problems += "no full backup" }
            elseif ($NewestFull.LastWriteTime -lt $RunStart.AddHours(-$MaxFullAgeHours)) { $Problems += "full backup older than $MaxFullAgeHours hours" }
        }
        if ($MaxLogAgeHours -gt 0 -and $NewestLog -and $NewestLog.LastWriteTime -lt $RunStart.AddHours(-$MaxLogAgeHours)) {
            $Problems += "log backup older than $MaxLogAgeHours hours"
        }

        if ($Problems.Count -gt 0) {
            $Stale++
            Write-Log "STALE: $($Set.Name) - $($Problems -join ', '). $Counts; newest full: $FullText, newest log: $LogText" "ERROR"
        }
        else {
            Write-Log "OK: $($Set.Name) - $Counts; newest full: $FullText, newest log: $LogText"
        }
    }
    Write-Log "Age check: $Checked database(s) checked, $Stale stale, $Skipped skipped"

    # --- Result -----------------------------------------------------------
    $Newest = $Files | Where-Object { $_.Extension -eq $FullExtension } | Sort-Object LastWriteTime -Descending | Select-Object -First 1
    if ($Files.Count -eq 0) {
        $Check   = "MISSING"
        $Message = "No backup files found in $BackupRoot"
        Write-Log $Message "ERROR"
    }
    elseif ($Stale -gt 0) {
        $Check   = "STALE"
        $Message = "$Stale of $Checked database(s) stale. $($Files.Count) backup file(s) on disk ($FullCount full, $LogCount log)."
        Write-Log $Message
    }
    else {
        $Check   = "OK"
        $Message = "$Checked database(s) OK. $($Files.Count) backup file(s) on disk ($FullCount full, $LogCount log)."
        Write-Log $Message
    }

    # STALE / MISSING are kept as the TaskHeader status (same as Clarity);
    # otherwise the usual OK / WARNING / FAILED rule applies.
    $Status = $(if ($Check -ne "OK") { $Check } else { Get-RunStatus })
    if ($script:WarningCount -gt 0) { $Message += " $($script:WarningCount) warning(s), see TaskExecutionLog." }

    Set-TaskHeaderStatus -Status $Status -Message $Message `
        -FileName $(if ($Newest) { $Newest.Name } else { $null }) `
        -FileDate $(if ($Newest) { $Newest.LastWriteTime } else { $null }) `
        -FileCount $Files.Count -RunStamp $RunStart
    $statusRecorded = $true
    Write-Log ("Status: {0}" -f $Status) $(if ($Status -eq "OK") { "INFO" } elseif ($Status -eq "WARNING") { "WARNING" } else { "ERROR" })

    $duration = Format-Duration ((Get-Date) - $RunStart)
    Write-TaskDetail -Step "End Task" -Duration $duration
    Write-Log ("===== {0} finished in {1} =====" -f $Description, $duration)

    $exitCode = $(if ($Status -eq "OK") { 0 } else { 1 })
}
catch {
    Write-Log ("TASK FAILED: {0}" -f $_.Exception.Message) "ERROR"
    if (-not $statusRecorded) {
        try {
            Set-TaskHeaderStatus -Status "FAILED" -Message ("TASK FAILED: " + $_.Exception.Message) -FileName $null -FileDate $null -FileCount $null -RunStamp $RunStart
        }
        catch {
            Write-Log ("Could not record FAILED in TaskHeader: {0}" -f $_.Exception.Message) "ERROR"
        }
    }
    $exitCode = 1
}
finally {
    if ($script:TaskConnection) { try { $script:TaskConnection.Close() } catch { } }
}

exit $exitCode
