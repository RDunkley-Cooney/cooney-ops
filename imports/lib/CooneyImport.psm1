<#
    CooneyImport.psm1   (shared import framework, SYSTEMS-PC: C:\Imports\Lib\CooneyImport.psm1)

    Everything the PowerShell imports have in common, in one place. An import script now holds only its own settings
    and the code that reads its files; replacing this one file updates every import on its next run.

      Initialize-ImportTask -TaskNumber 7 -Description "ImportGateData"     settings for this run (before anything else)
      Start-ImportTask                      SQL logging on, 'Start Task' in TaskDetails, the start line
      Write-Log / Write-Warning             console + TaskExecutionLog (a logging failure never stops an import)
      Complete-ImportFile                   move a file to Processed / Failed / NotOurs (timestamp prefix), then
                                            Write-FileLog: the per-file log row + the FeedRun row (counts, SHA-256,
                                            archive path) + its rejected rows (Add-RowException)
      Add-RowException                      one rejected / skipped source row of the current file
      Add-ImportDataDay $date               (1.0.2) a data day the current file holds; the first / last go on its FeedRun
                                            row (DataFrom / DataTo) so every day in between counts as on file
      Complete-ImportTask -Message ...      TaskHeader status (FAILED / WARNING / OK from the errors and warnings
                                            logged), 'End Task'; returns the exit code (0 = OK)
      Stop-ImportTaskFailed $_              TASK FAILED: logged, TaskHeader FAILED (best effort); returns 1
      Close-ImportTask                      closes the Task connection (in the script's finally block)
      Get-ImportCredential -Path            the import_svc DPAPI file (data connection), unchanged

    If SQL logging can't be reached, every line also goes to C:\Imports\Logs\<Description>_yyyyMMdd.log (1.0.1).
    TaskUser credential: a DPAPI file (default C:\Imports\taskcred.xml), made once with New-TaskCredential.ps1 by
    the Windows account the scheduled tasks run as (DPAPI files can only be read by that account on that PC). No
    password is kept in any script.
    Windows PowerShell 5.1.
#>

$script:ModuleVersion = "1.0.4 (2026-12-03)"
$script:Task = @{ Number = 0; Description = ""; ServerName = $env:COMPUTERNAME; IP = "0.0.0.0"
                  SqlServer = "CnySQL1"; Database = "DBA"; CredentialPath = "C:\Imports\taskcred.xml"; LogDir = "C:\Imports\Logs" }
$script:TaskSqlEnabled  = $false
$script:TaskConnection  = $null
$script:TaskSqlMessages = New-Object System.Collections.Generic.List[string]
$script:TaskSqlFailures = 0
$script:WarningCount    = 0
$script:ErrorCount      = 0
$script:RowExceptions   = New-Object System.Collections.Generic.List[object]
$script:RunGroupID      = $null
$script:RunStart        = Get-Date
$script:StatusRecorded  = $false
$script:RunStarted      = $false
$script:FileDataFrom    = $null      # 1.0.2: first / last data day of the current file (Add-ImportDataDay)
$script:FileDataTo      = $null

function Initialize-ImportTask {
    param(
        [Parameter(Mandatory = $true)][int]$TaskNumber,
        [Parameter(Mandatory = $true)][string]$Description,
        [string]$TaskSqlServer = "CnySQL1",          # 1.0.1: was SQL1, which SYSTEMS-PC can't resolve
        [string]$TaskSqlDatabase = "DBA",
        [string]$TaskCredentialPath = "C:\Imports\taskcred.xml",
        [string]$LocalLogDir = "C:\Imports\Logs"   # fallback log when SQL logging can't be reached
    )
    $sn = $env:COMPUTERNAME; if (-not $sn) { $sn = [Environment]::MachineName }
    $script:Task = @{ Number = $TaskNumber; Description = $Description; ServerName = $sn; IP = (Get-LocalIPv4)
                      SqlServer = $TaskSqlServer; Database = $TaskSqlDatabase; CredentialPath = $TaskCredentialPath
                      LogDir = $LocalLogDir }
    $script:TaskSqlEnabled = $false
    if ($script:TaskConnection) { try { $script:TaskConnection.Close() } catch { } }
    $script:TaskConnection = $null
    $script:TaskSqlFailures = 0; $script:WarningCount = 0; $script:ErrorCount = 0
    $script:RowExceptions.Clear()
    $script:FileDataFrom = $null; $script:FileDataTo = $null
    $script:RunGroupID = [guid]::NewGuid().ToString()
    $script:RunStart = Get-Date
    $script:StatusRecorded = $false
    $script:RunStarted = $false
}

function Get-TaskConnection {
    # One connection to the Task database for the whole run, as TaskUser from the DPAPI file; reopened if it dropped.
    if ($null -eq $script:TaskConnection) {
        $path = $script:Task.CredentialPath
        if (-not (Test-Path -LiteralPath $path)) {
            throw "TaskUser credential file not found at $path. Run New-TaskCredential.ps1 once, as the account the scheduled tasks run under."
        }
        $cred = Import-Clixml -Path $path
        $b = New-Object System.Data.SqlClient.SqlConnectionStringBuilder
        $b["Data Source"] = $script:Task.SqlServer
        $b["Initial Catalog"] = $script:Task.Database
        $b["User ID"] = $cred.UserName
        $b["Password"] = $cred.GetNetworkCredential().Password
        $b["Connect Timeout"] = 15
        $b["Application Name"] = $script:Task.Description
        $script:TaskConnection = New-Object System.Data.SqlClient.SqlConnection($b.ConnectionString)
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

function Get-ImportCredential {
    param([string]$Path)

    if (-not (Test-Path $Path)) {
        throw "Credential file not found at $Path. Run the credential-provisioning step for import_svc first (see GPS import DEPLOY_NOTES for the Export-Clixml step)."
    }

    return Import-Clixml -Path $Path
}

function Get-LocalIPv4 {
    try {
        $addr = [System.Net.Dns]::GetHostAddresses($env:COMPUTERNAME) |
            Where-Object { $_.AddressFamily -eq [System.Net.Sockets.AddressFamily]::InterNetwork -and
                           $_.ToString() -notlike '127.*' -and $_.ToString() -notlike '169.254.*' } |
            Select-Object -First 1
        if ($addr) { return $addr.ToString() }
    }
    catch { }
    return "0.0.0.0"
}

function SqlStr {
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
        [ValidateSet("INFO", "WARNING", "ERROR")][string]$Level = "INFO"
    )

    if ($Level -eq "WARNING") { $script:WarningCount++ }
    if ($Level -eq "ERROR")   { $script:ErrorCount++ }

    switch ($Level) {
        "WARNING" { Microsoft.PowerShell.Utility\Write-Warning $Message }
        "ERROR"   { Write-Host $Message -ForegroundColor Red }
        default   { Write-Host $Message }
    }

    # TaskExecutionLog. Never lets a logging failure stop the task; after
    # three failures in a row it stops trying for the rest of the run (each
    # attempt could otherwise wait on a connection timeout).
    # 1.0.1: a line that can't go to SQL (logging off after failures, or this write failed) goes to the local
    # fallback log C:\Imports\Logs\<Description>_yyyyMMdd.log, so a run that can't reach SQL still leaves a trace.
    $sqlOk = $false
    if ($script:TaskSqlEnabled) {
        $msg = $Message
        if ($msg.Length -gt 4000) { $msg = $msg.Substring(0, 3997) + "..." }
        try {
            Execute-Sql ("EXEC dbo.InsertTaskExecutionLog {0}, {1}, {2}, {3}, {4};" -f `
                $script:Task.Number, (SqlStr $script:Task.ServerName), (SqlStr $script:Task.IP), (SqlStr $Level), (SqlStr $msg)) | Out-Null
            $script:TaskSqlFailures = 0
            $sqlOk = $true
        }
        catch {
            $script:TaskSqlFailures++
            $note = "SQL logging failed: $($_.Exception.Message)"
            Microsoft.PowerShell.Utility\Write-Warning $note
            Write-LocalLog "WARNING" $note
            if ($script:TaskSqlFailures -ge 3) {
                $script:TaskSqlEnabled = $false
                Microsoft.PowerShell.Utility\Write-Warning "SQL logging disabled for the rest of this run; remaining lines go to the console and $($script:Task.LogDir)."
            }
        }
    }
    if (-not $sqlOk -and $script:RunStarted) { Write-LocalLog $Level $Message }
}

function Write-LocalLog {
    # Fallback log file (never throws): C:\Imports\Logs\<Description>_yyyyMMdd.log
    param([string]$Level, [string]$Message)
    try {
        $dir = $script:Task.LogDir
        if (-not $dir) { return }
        if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
        $name = $(if ($script:Task.Description) { $script:Task.Description } else { "Import" })
        $file = Join-Path $dir ("{0}_{1}.log" -f $name, (Get-Date).ToString("yyyyMMdd"))
        Add-Content -LiteralPath $file -Value ("{0} {1,-7} {2}" -f (Get-Date).ToString("yyyy-MM-dd HH:mm:ss"), $Level, $Message) -Encoding UTF8
    }
    catch { }
}

function Write-Warning {
    param([Parameter(Position = 0)][string]$Message)
    Write-Log -Message $Message -Level WARNING
}

function Write-TaskDetail {
    # 'Start Task' (Duration 0) / 'End Task' (Duration hh:mm:ss.cc) in TaskDetails.
    # Deliberately does NOT catch its own failures (same as
    # Import-FuelTaxData.ps1) -- e.g. a missing TaskHeader row for
    # $script:Task.Number is a real problem, not something to silently swallow.
    param([string]$Step, [string]$Duration)
    Execute-Sql ("EXEC dbo.InsertTaskDetailRecord {0}, {1}, {2}, {3}, {4}, {5};" -f `
        $script:Task.Number, (SqlStr $script:Task.ServerName), (SqlStr $script:Task.IP), (SqlStr $Step), (SqlStr $Duration), (SqlStr $script:Task.Description)) | Out-Null
}

function Set-TaskHeaderStatus {
    # Throws if the TaskHeader row for $script:Task.Number is missing (the procedure
    # raises an error) -- the caller decides what to do with that. Also
    # deliberately does NOT catch its own failures.
    param([string]$Status, [string]$Message, [string]$FileName, [object]$FileDate, [int]$FileCount, [datetime]$RunStamp)
    if ($Message -and $Message.Length -gt 4000) { $Message = $Message.Substring(0, 3997) + "..." }
    Execute-Sql ("EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = {0}, @Status = {1}, @Message = {2}, @FileName = {3}, @FileDate = {4}, @FileCount = {5}, @RunStamp = {6};" -f `
        $script:Task.Number, (SqlStr $Status), (SqlStr $Message), (SqlStr $FileName), (SqlDate $FileDate), $FileCount, (SqlDate $RunStamp)) | Out-Null
}

function Write-FileLog {
    # 2026-11-25: one dbo.TaskExecutionLog row per file picked up, for the Intranet IT > Import Schedule
    # page (dbo.InsertTaskFileLog, script tasks/sql/TaskFileLog.sql). Called once per file, after the move:
    #   FileName  the file's own name (any yyyyMMdd_HHmmss_ prefix removed)
    #   FilePath  where the file is now (Processed\ / Failed\ ...), or where it was if the move failed
    #   FileDate  when it ARRIVED: its last-write time (kept when it is moved), not a date from its name
    # Result: Success -> "Imported", NoData -> "No data in", Duplicate, NotOurs -> "Not ours", Failed.
    # A logging failure never stops the import.
    # 2026-12-01: also one dbo.FeedRun row (counts + file identity) through Write-FeedRun: -Counts @{ Received; Inserted;
    # Updated; Rejected; Duplicate; Skipped } (leave it out when the file failed), -StartedAt when the file was picked up.
    param([System.IO.FileInfo]$File, [string]$Result = "Success", [string]$Detail, [string]$Destination,
          [hashtable]$Counts = $null, [object]$StartedAt = $null, [string]$SourceType = "File")
    if (-not $script:TaskSqlEnabled -or $null -eq $File) { $script:RowExceptions.Clear(); $script:FileDataFrom = $null; $script:FileDataTo = $null; return }
    try {
        $verb = switch ($Result) { "Success" { "Imported" } "NoData" { "No data in" } "NotOurs" { "Not ours" } "" { "Imported" } default { $Result } }
        $name = $File.Name -replace '^(\d{8}_\d{6}_)+', ''
        $path = $File.FullName
        if ($Destination -and (Test-Path -LiteralPath $Destination)) { $path = $Destination }
        $msg = "{0} {1}" -f $verb, $name
        if ($Detail) { $msg += ": " + $Detail }
        if ($msg.Length -gt 4000) { $msg = $msg.Substring(0, 3997) + "..." }
        $type = $File.Extension.TrimStart('.').ToLowerInvariant()
        Execute-Sql ("EXEC dbo.InsertTaskFileLog @TaskNumber = {0}, @ServerName = {1}, @IPAddress = {2}, @LogMessage = {3}, @FileName = {4}, @FilePath = {5}, @FileDate = {6}, @FileSizeBytes = {7}, @FileType = {8};" -f `
            $script:Task.Number, (SqlStr $script:Task.ServerName), (SqlStr $script:Task.IP), (SqlStr $msg), (SqlStr $name), (SqlStr $path), (SqlDate $File.LastWriteTime), [long]$File.Length, (SqlStr $type)) | Out-Null
    }
    catch {
        Microsoft.PowerShell.Utility\Write-Warning ("Per-file log row for {0} not written: {1}" -f $File.Name, $_.Exception.Message)
    }
    Write-FeedRun -File $File -Result $Result -Detail $Detail -Destination $Destination -Counts $Counts -StartedAt $StartedAt -SourceType $SourceType
}

function Write-FeedRun {
    # 2026-12-01: one dbo.FeedRun row per file (dbo.usp_FeedRunWrite, checks/feed-deliveries/sql/04_FeedRun.sql):
    # the counts (must add up: Received = Inserted + Updated + Rejected + Duplicate + Skipped), SHA-256, size,
    # arrival time and where the original now is. A logging failure never stops the import.
    param([System.IO.FileInfo]$File, [string]$Result, [string]$Detail, [string]$Destination, [hashtable]$Counts, [object]$StartedAt,
          [string]$SourceType = "File")
    if (-not $script:TaskSqlEnabled -or $null -eq $File) { $script:RowExceptions.Clear(); $script:FileDataFrom = $null; $script:FileDataTo = $null; return }
    try {
        if (-not $script:RunGroupID) { $script:RunGroupID = [guid]::NewGuid().ToString() }
        $name = $File.Name -replace '^(\d{8}_\d{6}_)+', ''
        $path = $File.FullName
        if ($Destination -and (Test-Path -LiteralPath $Destination)) { $path = $Destination }
        $hash = $null
        # no hash for the pump database (read every hour, large, on a share): files only
        try { if ($SourceType -eq "File" -and (Test-Path -LiteralPath $path)) { $hash = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash } } catch { }
        $n = { param($k) if ($null -ne $Counts -and $null -ne $Counts[$k]) { [string][int]$Counts[$k] } else { "NULL" } }
        # 1.0.2: the first / last data day the file holds (-Counts @{ ...; DataFrom = <date>; DataTo = <date> }), optional
        #        or, when -Counts doesn't give them, the days the script reported with Add-ImportDataDay while reading the file
        $dd = { param($k)
            $v = $(if ($null -ne $Counts -and $Counts[$k] -is [datetime]) { $Counts[$k] }
                   elseif ($Result -eq "Failed" -or $Result -eq "NotOurs") { $null }      # a file not loaded holds no days
                   elseif ($k -eq "DataFrom") { $script:FileDataFrom } else { $script:FileDataTo })
            if ($v -is [datetime]) { "'" + ([datetime]$v).ToString("yyyy-MM-dd", [System.Globalization.CultureInfo]::InvariantCulture) + "'" } else { "NULL" } }
        $cmdText = ("EXEC dbo.usp_FeedRunWrite @TaskNumber = {0}, @ServerName = {1}, @RunGroupID = {2}, @SourceType = {3}, @ItemName = {4}, @StartedAt = {5}, @Result = {6}, @Detail = {7}, @RowsReceived = {8}, @RowsInserted = {9}, @RowsUpdated = {10}, @RowsRejected = {11}, @RowsDuplicate = {12}, @RowsSkipped = {13}, @FileHash = {14}, @FileSizeBytes = {15}, @FileDate = {16}, @ArchivePath = {17}, @DataFrom = {18}, @DataTo = {19};" -f `
            $script:Task.Number, (SqlStr $script:Task.ServerName), (SqlStr $script:RunGroupID), (SqlStr $SourceType), (SqlStr $name), (SqlDate $StartedAt),
            (SqlStr $(if ($Result) { $Result } else { "Success" })), (SqlStr $Detail),
            (& $n "Received"), (& $n "Inserted"), (& $n "Updated"), (& $n "Rejected"), (& $n "Duplicate"), (& $n "Skipped"),
            (SqlStr $hash), [long]$File.Length, (SqlDate $File.LastWriteTime), (SqlStr $path), (& $dd "DataFrom"), (& $dd "DataTo"))
        $cmd = (Get-TaskConnection).CreateCommand()
        $cmd.CommandText = $cmdText
        $cmd.CommandTimeout = 120
        $runId = $cmd.ExecuteScalar()
        # phase 2: the rows this file rejected / skipped for a reason (Add-RowException), at most 500 per file
        if ($runId -and $runId -ne [DBNull]::Value -and $script:RowExceptions.Count -gt 0) {
            foreach ($x in @($script:RowExceptions | Select-Object -First 500)) {
                Execute-Sql ("EXEC dbo.usp_FeedRowExceptionWrite @RunID = {0}, @SourceRow = {1}, @RecordKey = {2}, @FieldName = {3}, @OriginalValue = {4}, @ErrorCode = {5}, @ErrorText = {6}, @OriginalLine = {7};" -f `
                    [long]$runId, $(if ($null -ne $x.SourceRow) { [int]$x.SourceRow } else { "NULL" }), (SqlStr $x.RecordKey), (SqlStr $x.FieldName),
                    (SqlStr $x.OriginalValue), (SqlStr $x.ErrorCode), (SqlStr $x.ErrorText), (SqlStr $x.OriginalLine)) | Out-Null
            }
        }
    }
    catch {
        Microsoft.PowerShell.Utility\Write-Warning ("FeedRun row for {0} not written: {1}" -f $File.Name, $_.Exception.Message)
    }
    finally {
        $script:RowExceptions.Clear()       # never carried over to the next file
        $script:FileDataFrom = $null; $script:FileDataTo = $null
    }
}

function Add-ImportDataDay {
    # 1.0.2: a day of data the current file holds (a row's date, or the start / end of the period the file covers).
    # The first and last go on the file's FeedRun row (DataFrom / DataTo), so every day in between counts as on file,
    # rows or not. Accepts [datetime] (or a date string); anything else is ignored. Cleared after each file.
    param([Parameter(Position = 0)][object]$Date)
    if ($null -eq $Date -or $Date -eq [DBNull]::Value) { return }
    $d = $null
    if ($Date -is [datetime]) { $d = $Date.Date }
    else {
        $p = [datetime]::MinValue
        if ([datetime]::TryParse([string]$Date, [System.Globalization.CultureInfo]::InvariantCulture,
                                 [System.Globalization.DateTimeStyles]::None, [ref]$p)) { $d = $p.Date }
    }
    if ($null -eq $d -or $d.Year -lt 2000 -or $d -gt (Get-Date).Date.AddDays(1)) { return }      # not a real data day
    if ($null -eq $script:FileDataFrom -or $d -lt $script:FileDataFrom) { $script:FileDataFrom = $d }
    if ($null -eq $script:FileDataTo   -or $d -gt $script:FileDataTo)   { $script:FileDataTo = $d }
}

function Add-RowException {
    # One rejected / skipped source row for dbo.FeedRowException; written with the file's FeedRun row (Write-FeedRun).
    param([object]$SourceRow, [string]$RecordKey, [string]$FieldName, [string]$OriginalValue, [string]$ErrorCode,
          [string]$ErrorText, [string]$OriginalLine)
    [void]$script:RowExceptions.Add([PSCustomObject]@{ SourceRow = $SourceRow; RecordKey = $RecordKey; FieldName = $FieldName
        OriginalValue = $OriginalValue; ErrorCode = $ErrorCode; ErrorText = $ErrorText; OriginalLine = $OriginalLine })
}

function Format-Duration {
    # hh:mm:ss.cc, 24-hour style, for TaskDetails.
    param([TimeSpan]$Span)
    return "{0:00}:{1:00}:{2:00}.{3:00}" -f [Math]::Floor($Span.TotalHours), $Span.Minutes, $Span.Seconds, [Math]::Floor($Span.Milliseconds / 10)
}

function Complete-ImportFile {
    # Moves a processed file to -Folder as yyyyMMdd_HHmmss_<name> (any earlier prefix removed), logs where it went,
    # then writes the per-file log, the FeedRun row and the file's rejected rows (Write-FileLog). Returns the new path
    # (or the old one if the move failed: most likely the file is open in Excel; it is logged, dedupe skips it next run).
    param([Parameter(Mandatory = $true)][System.IO.FileInfo]$File, [Parameter(Mandatory = $true)][string]$Folder,
          [string]$Result = "Success", [string]$Detail, [hashtable]$Counts = $null, [object]$StartedAt = $null,
          [string]$SourceType = "File")
    if (-not (Test-Path -LiteralPath $Folder)) { New-Item -ItemType Directory -Path $Folder -Force | Out-Null }
    $base = $File.Name -replace '^(\d{8}_\d{6}_)+', ''
    $dest = Join-Path $Folder ("{0}_{1}" -f [datetime]::Now.ToString("yyyyMMdd_HHmmss"), $base)
    try {
        Move-Item -LiteralPath $File.FullName -Destination $dest -Force
        Write-Log ("  Moved to {0}" -f $dest)
    }
    catch {
        Write-Warning "Could not move $($File.Name) to $Folder (is it open in Excel?): $($_.Exception.Message)"
        $dest = $File.FullName
    }
    Write-FileLog -File $File -Result $Result -Detail $Detail -Destination $dest -Counts $Counts -StartedAt $StartedAt -SourceType $SourceType
    return $dest
}

function Start-ImportTask {
    # SQL logging on, 'Start Task', the start line (with this module's version). Throws if TaskHeader / TaskDetails
    # can't be written: the script's catch then calls Stop-ImportTaskFailed.
    $script:RunStart = Get-Date
    $script:RunStarted = $true
    $script:TaskSqlEnabled = $true
    Write-TaskDetail -Step "Start Task" -Duration "0"
    Write-Log ("===== {0} (Task {1}) started on {2} ({3}), CooneyImport {4} =====" -f $script:Task.Description, $script:Task.Number,
        $script:Task.ServerName, $script:Task.IP, $script:ModuleVersion)
}

function Complete-ImportTask {
    # Status from what was logged: any ERROR (or -Failed) = FAILED, any WARNING = WARNING, else OK. Writes TaskHeader,
    # the status line and 'End Task'. Returns the exit code: 0 = OK, 1 = anything else.
    param([string]$Message, [string]$FileName = $null, [object]$FileDate = $null, [int]$FileCount = 0, [switch]$Failed)
    $status = $(if ($Failed -or $script:ErrorCount -gt 0) { "FAILED" } elseif ($script:WarningCount -gt 0) { "WARNING" } else { "OK" })
    if ($script:WarningCount -gt 0) { $Message += " $($script:WarningCount) warning(s), see TaskExecutionLog." }
    Set-TaskHeaderStatus -Status $status -Message $Message -FileName $FileName -FileDate $FileDate -FileCount $FileCount -RunStamp $script:RunStart
    $script:StatusRecorded = $true
    Write-Log ("Status: {0} -- {1}" -f $status, $Message) -Level $(if ($status -eq "FAILED") { "ERROR" } elseif ($status -eq "WARNING") { "WARNING" } else { "INFO" })
    $duration = Format-Duration ((Get-Date) - $script:RunStart)
    Write-TaskDetail -Step "End Task" -Duration $duration
    Write-Log ("===== {0} finished in {1} =====" -f $script:Task.Description, $duration)
    return $(if ($status -eq "OK") { 0 } else { 1 })
}

function Stop-ImportTaskFailed {
    # For the script's catch block: TASK FAILED logged, TaskHeader FAILED unless a status was already written. Returns 1.
    param([object]$ErrorRecord, [string]$FileName = $null)
    $msg = $(if ($ErrorRecord -is [System.Management.Automation.ErrorRecord]) { $ErrorRecord.Exception.Message } else { [string]$ErrorRecord })
    Write-Log ("TASK FAILED: {0}" -f $msg) -Level ERROR
    if (-not $script:StatusRecorded) {
        try {
            Set-TaskHeaderStatus -Status "FAILED" -Message ("TASK FAILED: " + $msg) -FileName $FileName -FileDate $null -FileCount 0 -RunStamp $script:RunStart
            $script:StatusRecorded = $true
        }
        catch { Write-Log ("Could not record FAILED in TaskHeader: {0}" -f $_.Exception.Message) -Level ERROR }
    }
    # 1.0.4: an 'End Task' row as well (best effort), so a failed run shows as finished, not "Still running"
    if ($script:RunStarted -and $script:TaskSqlEnabled) {
        try { Write-TaskDetail -Step "End Task" -Duration (Format-Duration ((Get-Date) - $script:RunStart)) } catch { }
    }
    return 1
}

function Close-ImportTask {
    if ($script:TaskConnection) { try { $script:TaskConnection.Close() } catch { } }
    $script:TaskConnection = $null
}

function Get-ImportWarningCount { return $script:WarningCount }
function Get-ImportErrorCount   { return $script:ErrorCount }
function Get-ImportModuleVersion { return $script:ModuleVersion }

Export-ModuleMember -Function Initialize-ImportTask, Start-ImportTask, Complete-ImportTask, Stop-ImportTaskFailed, Close-ImportTask,
    Get-TaskConnection, Execute-Sql, Execute-SqlBatch, SqlStr, SqlDate, Write-Log, Write-Warning, Write-TaskDetail, Set-TaskHeaderStatus,
    Write-FileLog, Write-FeedRun, Add-ImportDataDay, Add-RowException, Complete-ImportFile, Format-Duration, Get-ImportCredential, Get-LocalIPv4,
    Get-ImportWarningCount, Get-ImportErrorCount, Get-ImportModuleVersion
