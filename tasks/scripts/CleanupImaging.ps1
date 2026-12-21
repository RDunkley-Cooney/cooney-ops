# ============================================================
# CleanupImaging.ps1  (Task 1)
# Runs on CnyIMG (192.168.64.4).
# Deletes files older than 30 days (by LastWriteTime, including subfolders)
# from the Imaging temp, Transflo, Synergize and IIS log folders.
#
# Logging matches the import scripts: TaskDetails Start/End Task,
# every line to TaskExecutionLog (and the console), result in
# TaskHeader as OK / WARNING / FAILED. Exit code 0 only when OK.
# No local log file; sqlcmd.exe is not needed (uses .NET SqlClient).
# Windows PowerShell 5.1 compatible.
#
# Requires: a TaskHeader row for TaskNumber 1 on SQL1/DBA, and
# the real TaskUser password in $TaskSqlPassword below.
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
$TaskNumber  = 1
$ScriptName  = "CleanupImaging"
$Description = "Delete from I:\ImgTemp\"

# Each rule: folder, file filter, age in days (0 = any age), which date
# the age is measured by (LastWriteTime / CreationTime), and whether
# subfolders are included.
$Rules = @(
    @{ Path = "I:\ImgTemp\SynInvoicePrint\Processed";                     Filter = "*"; Days = 30; AgeBy = "LastWriteTime"; Recurse = $true },
    @{ Path = "I:\ImgTemp\SynInvoicePrint";                                Filter = "*"; Days = 30; AgeBy = "LastWriteTime"; Recurse = $true },  # also covers \Processed; kept to match the original
    @{ Path = "I:\TransfloMobile\Processed";                               Filter = "*"; Days = 30; AgeBy = "LastWriteTime"; Recurse = $true },
    @{ Path = "C:\Program Files\Microdea\Synergize Process Server\Temp";   Filter = "*"; Days = 30; AgeBy = "LastWriteTime"; Recurse = $true },
    @{ Path = "C:\inetpub\logs\LogFiles\W3SVC1";                          Filter = "*"; Days = 30; AgeBy = "LastWriteTime"; Recurse = $true }
)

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
# Cleanup rule (same function in CleanupImaging / CleanupEDI /
# CleanupPDFLogs). Deletes files in one folder that match the filter
# and are older than Days (0 = any age). A file that can't be deleted
# is logged as an ERROR and counted; the run carries on.
# ------------------------------------------------------------
function Invoke-CleanupRule {
    param([hashtable]$Rule)

    $result = @{ Found = 0; Deleted = 0; Failed = 0; Bytes = [long]0; Missing = $false }

    $ageText = $(if ($Rule.Days -gt 0) { "older than $($Rule.Days) days by $($Rule.AgeBy)" } else { "any age" })
    $depth   = $(if ($Rule.Recurse) { "including subfolders" } else { "top folder only" })
    Write-Log "Checking: $($Rule.Path) ($($Rule.Filter), $ageText, $depth)"

    if (-not (Test-Path -LiteralPath $Rule.Path)) {
        Write-Warning "Directory does not exist: $($Rule.Path)"
        $result.Missing = $true
        return $result
    }

    $files = @(Get-ChildItem -LiteralPath $Rule.Path -Filter $Rule.Filter -File -Recurse:$Rule.Recurse -ErrorAction Stop)
    if ($Rule.Days -gt 0) {
        $cutoff = (Get-Date).AddDays(-$Rule.Days)
        $files = @($files | Where-Object { $_.($Rule.AgeBy) -lt $cutoff })
    }
    $result.Found = $files.Count

    foreach ($file in $files) {
        try {
            $size = $file.Length
            Remove-Item -LiteralPath $file.FullName -Force -ErrorAction Stop
            $result.Deleted++
            $result.Bytes += $size
            Write-Log "Deleted: $($file.FullName)"
        }
        catch {
            $result.Failed++
            Write-Log "ERROR deleting: $($file.FullName) - $($_.Exception.Message)" "ERROR"
        }
    }

    Write-Log ("Result: {0} found, {1} deleted, {2} failed ({3})" -f $result.Found, $result.Deleted, $result.Failed, (Format-Size $result.Bytes))
    return $result
}

# ------------------------------------------------------------
# Main -- skipped when the script is dot-sourced (for testing).
#
# Task flow (same as the imports):
#   Start Task -> one Checking/Result block per rule -> totals ->
#   TaskHeader status (OK / WARNING / FAILED) -> End Task ->
#   exit 0 (OK) / 1 (anything else).
#   An unexpected error (SQL1 down, folder unreadable) logs TASK FAILED,
#   sets TaskHeader to FAILED (best effort) and exits 1 without an End
#   Task row.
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

    $TotalFound = 0; $TotalDeleted = 0; $TotalFailed = 0; $TotalBytes = [long]0; $MissingDirs = 0
    foreach ($Rule in $Rules) {
        $r = Invoke-CleanupRule -Rule $Rule
        $TotalFound   += $r.Found
        $TotalDeleted += $r.Deleted
        $TotalFailed  += $r.Failed
        $TotalBytes   += $r.Bytes
        if ($r.Missing) { $MissingDirs++ }
    }

    $Summary = "Totals: {0} found, {1} deleted, {2} failed ({3})" -f $TotalFound, $TotalDeleted, $TotalFailed, (Format-Size $TotalBytes)
    if ($MissingDirs -gt 0) { $Summary += ", $MissingDirs folder(s) missing" }
    Write-Log $Summary

    $Status = Get-RunStatus -Failed ($TotalFailed -gt 0)
    if ($script:WarningCount -gt 0) { $Summary += ". $($script:WarningCount) warning(s), see TaskExecutionLog." }

    Set-TaskHeaderStatus -Status $Status -Message $Summary -FileName $null -FileDate $null -FileCount $TotalDeleted -RunStamp $RunStart
    $statusRecorded = $true
    Write-Log ("Status: {0} -- {1}" -f $Status, $Summary) $(if ($Status -eq "FAILED") { "ERROR" } elseif ($Status -eq "WARNING") { "WARNING" } else { "INFO" })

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
