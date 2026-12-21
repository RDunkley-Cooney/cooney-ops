# ============================================================
# BackupDegama.ps1  (Task 4)
# Runs on CNYAR (192.168.64.38).
# Deletes Degama daily backups older than 7 days, makes an online backup
# of each Degama database to \\Cnyarc\b$\Degama\Daily, confirms each
# backup file was written, and records every *.backup in TaskExecutionLog.
#
# Logging matches the import scripts: TaskDetails Start/End Task,
# every line to TaskExecutionLog (and the console), result in
# TaskHeader. Exit code 0 only when OK. No local log file; sqlcmd.exe
# is not needed (uses .NET SqlClient). Windows PowerShell 5.1 compatible.
#
# Requires: a TaskHeader row for TaskNumber 4, the real TaskUser password
# below, and TaskTables_AddBackupFields.sql (already deployed).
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
$TaskNumber        = 4
$ScriptName        = "BackupDegama"
$Description       = "Degama Backup"

$DatabasePath      = "C:\DTMS\Live\databases"   # *.db files found here (and below)
$BackupExe         = "C:\PSC\OE102B\bin\_mprshut.exe"
$BackupRoot        = "\\Cnyarc\b$\Degama\Daily"
$BackupExtension   = ".backup"
$RetentionDays     = 7                          # Files in $BackupRoot older than this are deleted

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
    $cmd.CommandTimeout = 120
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
# Main -- skipped when the script is dot-sourced (for testing).
#
# Start Task -> delete old backups -> back up each database -> record
# files -> TaskHeader status -> End Task -> exit 0 (OK) / 1 (anything
# else). A failed delete or a failed backup is logged as an ERROR and
# counted; the run carries on, and the status is FAILED. An unreachable
# backup share, missing _mprshut.exe, no databases or SQL1 down stops the
# run: TASK FAILED, TaskHeader FAILED (best effort), exit 1, no End Task.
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
    if (-not (Test-Path -LiteralPath $BackupExe))  { throw "Backup program not found: $BackupExe" }

    # --- Delete backups older than $RetentionDays (top folder only) ------
    $Cutoff   = (Get-Date).AddDays(-$RetentionDays)
    $OldFiles = @(Get-ChildItem -LiteralPath $BackupRoot -File -ErrorAction Stop | Where-Object { $_.LastWriteTime -lt $Cutoff })
    $CleanDeleted = 0; $CleanFailed = 0
    foreach ($File in $OldFiles) {
        try {
            Remove-Item -LiteralPath $File.FullName -Force -ErrorAction Stop
            $CleanDeleted++
            Write-Log "Deleted: $($File.FullName)"
        }
        catch {
            $CleanFailed++
            Write-Log "ERROR deleting: $($File.FullName) - $($_.Exception.Message)" "ERROR"
        }
    }
    Write-Log "Cleanup: $($OldFiles.Count) older than $RetentionDays days, $CleanDeleted deleted, $CleanFailed failed"

    # --- Online backup of each database ---------------------------------
    $Databases = @(Get-ChildItem -LiteralPath $DatabasePath -Filter "*.db" -File -Recurse -ErrorAction Stop)
    Write-Log "Found $($Databases.Count) database(s) in $DatabasePath"
    if ($Databases.Count -eq 0) { throw "No databases found in $DatabasePath" }

    $TodayDate = Get-Date -Format "MM-dd-yyyy"
    $BackupOK = 0; $BackupFailed = 0

    foreach ($Db in $Databases) {
        $Target  = Join-Path $BackupRoot ($TodayDate + "_" + $Db.Name + $BackupExtension)
        $DbStart = Get-Date
        Write-Log "Backing up: $($Db.FullName) -> $Target"

        # Native tools can write to stderr; don't let that abort the script.
        $PrevEAP = $ErrorActionPreference
        $ErrorActionPreference = "Continue"
        $Output = & $BackupExe $Db.FullName -C Backup online $Target 2>&1
        $ExitCode = $LASTEXITCODE
        $ErrorActionPreference = $PrevEAP

        foreach ($Line in @($Output)) {
            $Text = "$Line".Trim()
            if ($Text) { Write-Log "  $Text" }
        }

        # OK only if the exit code is 0 AND the file exists, isn't empty and
        # was written during this backup (progress tools can return 0 on failure).
        $Written = $null
        if (Test-Path -LiteralPath $Target) { $Written = Get-Item -LiteralPath $Target }

        if ($ExitCode -eq 0 -and $Written -and $Written.Length -gt 0 -and $Written.LastWriteTime -ge $DbStart.AddMinutes(-1)) {
            $BackupOK++
            Write-Log "Backup OK: $($Written.Name) ($(Format-Size $Written.Length))"
        }
        else {
            $BackupFailed++
            $Why = @()
            if ($ExitCode -ne 0)               { $Why += "exit code $ExitCode" }
            if (-not $Written)                 { $Why += "file not created" }
            elseif ($Written.Length -eq 0)     { $Why += "file is empty" }
            elseif ($Written.LastWriteTime -lt $DbStart.AddMinutes(-1)) {
                $Why += "file not updated (file last written $($Written.LastWriteTime.ToString('yyyy-MM-dd HH:mm:ss')), backup started $($DbStart.ToString('yyyy-MM-dd HH:mm:ss')))"
            }
            Write-Log "Backup FAILED: $($Db.Name) - $($Why -join ', ')" "ERROR"
        }
    }
    Write-Log "Backups: $($Databases.Count) database(s), $BackupOK OK, $BackupFailed failed"

    # --- Record every backup file ----------------------------------------
    $Files = @(Get-ChildItem -LiteralPath $BackupRoot -Filter ("*" + $BackupExtension) -File -Recurse -ErrorAction Stop)
    $Recorded = Save-BackupFileRecords -Files $Files -Root $BackupRoot -RunStamp $RunStart
    Write-Log "Backup files: $($Files.Count) on disk, $($Recorded.New) new, $($Recorded.Missing) marked missing"

    # --- Result -----------------------------------------------------------
    $Newest  = $Files | Sort-Object LastWriteTime -Descending | Select-Object -First 1
    $Message = "Backups: $BackupOK OK, $BackupFailed failed. Cleanup: $CleanDeleted deleted, $CleanFailed failed. $($Files.Count) backup file(s) on disk."
    Write-Log $Message
    $Status = Get-RunStatus -Failed ($BackupFailed -gt 0 -or $CleanFailed -gt 0)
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
