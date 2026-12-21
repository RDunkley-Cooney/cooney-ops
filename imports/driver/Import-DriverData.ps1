<#
.SYNOPSIS
    Imports the PNet "Driver Summary" scorecard CSV export
    (Driver Summary-All Drivers <Month> <DD> <YYYY>.csv) into dbo.PNetDriverData.

.DESCRIPTION
    Rebuilt on the same pattern as Import-FuelTaxData.ps1 ("new format"):
      - Column spec drives the DataTable types, SqlBulkCopy column
        mappings, rounding to scale, decimal/int-overflow clamping and
        varchar truncation (ConvertTo-ImportDataTable).
      - Dedup key (DriverIDAlpha) is looked up with one parameterized query
        scoped to the file's ReportDate (no IN-lists), using the same
        normalized-key matching as the Fuel import (Get-RowKey) so a
        workbook-derived key and one read back from SQL agree.
      - Logs through the shared Task framework (Task 14, same mechanism as
        ImportFuelData / BackupDegama / CleanupEDI): every log line to
        TaskExecutionLog (and the console), Start/End Task rows in
        TaskDetails, and the run result in TaskHeader (OK / WARNING /
        FAILED). Exit code 0 only when OK.
        *** dbo.ImportLog / ImportLogDuplicates are NO LONGER USED by this
        import *** -- that was the old format. They're still used by the
        Truck and GPS imports; leave those tables and grants alone.
      - Moves processed files to Processed, failed files to Failed, with a
        yyyyMMdd_HHmmss_ prefix (existing prefixes stripped on retry).
      - Numeric blanks are zero-filled; text blanks stay NULL.

    Source-specific handling kept from the original Driver import:
      - The CSV has no date column at all -- one ReportDate applies to
        every row in the file. It's parsed from the filename's trailing
        "<Month> <DD> <YYYY>" segment (space or underscore separated); the
        optional -ReportDate override applies to every file processed this
        run, so don't mix files from different report dates in one
        -InputPath folder if you pass it.
      - Rows where driverName is "ELD TEST" are a placeholder PNet includes
        in the export, not a real driver -- excluded, counted as
        RowsExcluded (same idea as the Truck import's "Test"/"Dodge"
        placeholder vehicles).
      - terminalName ("Cooney Transport Ltd. Kingston") has the known
        company prefix (plus any stray separator punctuation after it,
        e.g. "Cooney Transport Ltd.. Prescott") stripped to get Terminal
        ("Kingston", "Prescott").
      - driverName is stored as a single column, not split into first/last
        -- source values aren't consistently splittable (a middle initial
        on some, not others).

    *** REQUIRES ***
      - PNetDriverData_Create.sql and PNetDriverData_Index.sql run once
        (table schema is unchanged from the previous format).
      - A TaskHeader row for TaskNumber 14 created before the first run
        (UpdateTaskHeaderStatus raises an error without it) -- ask whoever
        set up Tasks 1/2/3/5/6/7 to add it the same way.
      - Network access from the machine running this script to SQL1 as
        TaskUser (no sqlcmd.exe needed -- logging uses .NET SqlClient, same
        connection type the data load itself uses against -SqlServer).
      - TaskUser already has EXECUTE on InsertTaskDetailRecord /
        InsertTaskExecutionLog / UpdateTaskHeaderStatus (shared Task
        framework, already in place for the other Task scripts).

.PARAMETER InputPath
    Path to a single CSV file OR a folder to scan for *.csv files.

.PARAMETER DriverCompany
    3-character company code written to every row. Defaults to "CTL".

.PARAMETER ReportDate
    Override for the report date, applied to every file processed this
    run. If omitted, each file's date is parsed from its own filename.

.PARAMETER ArchivePath
    Where successfully processed files are moved. Defaults to C:\Imports\Driver\Processed.

.PARAMETER ErrorPath
    Where files that fail to process are moved. Defaults to C:\Imports\Driver\Failed.

.PARAMETER ConfigPath
    Path to the DPAPI-encrypted credential file for import_svc. Defaults to
    C:\Imports\sqlcred.xml.

.PARAMETER SqlServer
    SQL Server instance name (the data-load target, not the Task logging
    server). Defaults to "CnySQL1".

.PARAMETER Database
    Target database. Defaults to DBA.

.EXAMPLE
    .\Import-DriverData.ps1
    Imports every Driver Summary CSV in C:\Imports\Driver.

.EXAMPLE
    .\Import-DriverData.ps1 -InputPath "C:\Imports\Driver\Driver Summary-All Drivers August 31 2026.csv"
#>

[CmdletBinding()]
param(
    [string]$InputPath = "C:\Imports\Driver",

    [string]$DriverCompany = "CTL",

    [Nullable[datetime]]$ReportDate = $null,

    [string]$ArchivePath = "C:\Imports\Driver\Processed",

    [string]$ErrorPath = "C:\Imports\Driver\Failed",

    [string]$ConfigPath = "C:\Imports\sqlcred.xml",

    [string]$SqlServer = "CnySQL1",

    [string]$Database = "DBA"
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task logging configuration (shared Task framework -- see Import-FuelTaxData.ps1
# / BackupDegama.ps1). The data load itself uses import_svc (-ConfigPath)
# against -SqlServer; these settings are only for the Task tables on SQL1.
# ----------------------------------------------------------------------------

$TaskNumber      = 14
$Description     = "ImportDriverData"
$ServerName      = $env:COMPUTERNAME
if (-not $ServerName) { $ServerName = [Environment]::MachineName }
$TaskSqlServer   = "SQL1"
$TaskSqlDatabase = "DBA"
$TaskSqlUser     = "TaskUser"
$TaskSqlPassword = "Password"       # same TaskUser login as the other Task scripts

# Duplicate rows are summarized per file; this many are also listed one by one.
$MaxDuplicateDetail = 10

# Set to $true in Main. While $false (e.g. when the script is dot-sourced to
# test the parser), Write-Log only writes to the console.
$script:TaskSqlEnabled  = $false
$script:TaskConnection  = $null
$script:TaskSqlMessages = New-Object System.Collections.Generic.List[string]
$script:TaskSqlFailures = 0
$script:WarningCount    = 0
$script:ErrorCount      = 0
$IP = $null

$Invariant = [System.Globalization.CultureInfo]::InvariantCulture

# ----------------------------------------------------------------------------
# Destination schema -- keep in sync with PNetDriverData_Create.sql.
# The spec drives the DataTable column types, the SqlBulkCopy column
# mappings, rounding to scale, decimal/int-overflow clamping, and varchar
# truncation.
# ----------------------------------------------------------------------------

$DriverColumnSpec = [ordered]@{
    "DriverIDAlpha"           = @{ Type = "varchar"; Length = 6 }
    "DriverName"              = @{ Type = "varchar"; Length = 100 }
    "DriverCompany"           = @{ Type = "varchar"; Length = 3 }
    "Terminal"                = @{ Type = "varchar"; Length = 20 }
    "ReportDate"              = @{ Type = "date" }
    "DistanceMiles"           = @{ Type = "decimal"; Precision = 8; Scale = 1 }
    "DistanceKm"              = @{ Type = "decimal"; Precision = 8; Scale = 1 }
    "FuelEconomyMPG"          = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "FuelEconomyL100km"       = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "FuelEconomyScore"        = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "MovingFuelEconomyMPG"    = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "MovingFuelEconomyL100km" = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "MovingFuelEconomyScore"  = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "OverRpmPercent"          = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "OverRpmScore"            = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "LongIdlePercent"         = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "LongIdleScore"           = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "OverSpeedPercent"        = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "OverSpeedScore"          = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "ExcessSpeedPercent"      = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "ExcessSpeedScore"        = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "SuddenStartAlarms"       = @{ Type = "int" }
    "SuddenStartAlarmsScore"  = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "SuddenStopAlarms"        = @{ Type = "int" }
    "SuddenStopAlarmsScore"   = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "OverSpeedAlarms"         = @{ Type = "int" }
    "OverSpeedAlarmsScore"    = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "HosViolations"           = @{ Type = "int" }
    "HosViolationsScore"      = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "TotalScore"              = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "ImportDateTime"          = @{ Type = "datetime" }
}

# DriverIDAlpha is an identity field -- rows whose ID won't fit are skipped,
# not truncated (same reasoning as the Truck/Fuel imports' unit number).
$DriverIDAlphaMaxLength = 6

# Used to strip the company name off the front of terminalName
# ("Cooney Transport Ltd. Kingston" -> "Kingston"), same idea as the Truck
# import's OrgUnit parsing.
$KnownCompanyName = "Cooney Transport Ltd."

# --- Driver Summary header handling ----------------------------------------
# Normalized CSV header (lower-cased, whitespace collapsed, "(...)" suffixes
# removed) -> destination column. "terminalname" is handled specially (see
# Read-DriverSummary) because it needs Get-Terminal, not a plain passthrough.
$DriverHeaderMap = @{
    "drivername"             = "DriverName"
    "driverid"                = "DriverIDAlpha"
    "distance"                = "DistanceMiles"
    "fueleconomy"             = "FuelEconomyMPG"
    "fueleconomyscore"        = "FuelEconomyScore"
    "movingfueleconomy"       = "MovingFuelEconomyMPG"
    "movingfueleconomyscore"  = "MovingFuelEconomyScore"
    "overrpm"                 = "OverRpmPercent"
    "overrpmscore"            = "OverRpmScore"
    "longidle"                = "LongIdlePercent"
    "longidlescore"           = "LongIdleScore"
    "overspeed"               = "OverSpeedPercent"
    "overspeedscore"          = "OverSpeedScore"
    "excessspeed"             = "ExcessSpeedPercent"
    "excessspeedscore"        = "ExcessSpeedScore"
    "suddenstartalarms"       = "SuddenStartAlarms"
    "suddenstartalarmsscore"  = "SuddenStartAlarmsScore"
    "suddenstopalarms"        = "SuddenStopAlarms"
    "suddenstopalarmsscore"   = "SuddenStopAlarmsScore"
    "overspeedalarms"         = "OverSpeedAlarms"
    "overspeedalarmsscore"    = "OverSpeedAlarmsScore"
    "hosviolations"           = "HosViolations"
    "hosviolationsscore"      = "HosViolationsScore"
    "totalscore"              = "TotalScore"
}
$DriverIgnoredHeaders  = @()   # none known; kept for parity with the Fuel import's pattern
$DriverRequiredColumns = @("DriverIDAlpha", "DriverName", "Terminal", "DistanceMiles", "TotalScore")
$DriverDecimalColumns  = @("DistanceMiles", "FuelEconomyMPG", "FuelEconomyScore", "MovingFuelEconomyMPG",
                            "MovingFuelEconomyScore", "OverRpmScore", "LongIdleScore", "OverSpeedScore",
                            "ExcessSpeedScore", "SuddenStartAlarmsScore", "SuddenStopAlarmsScore",
                            "OverSpeedAlarmsScore", "HosViolationsScore", "TotalScore")
$DriverPercentColumns  = @("OverRpmPercent", "LongIdlePercent", "OverSpeedPercent", "ExcessSpeedPercent")
$DriverIntColumns      = @("SuddenStartAlarms", "SuddenStopAlarms", "OverSpeedAlarms", "HosViolations")

# Per-type settings used by the shared load path. Only one file type exists
# today; kept as a map (rather than inlined constants) so a future second
# Driver-related report can be added the same way the Fuel import adds a
# new $FileTypes entry.
$FileTypes = @{
    "Driver" = @{
        ImportName  = "DriverData"
        Label       = "Driver Summary"
        Table       = "dbo.PNetDriverData"
        ColumnSpec  = $DriverColumnSpec
        ScopeColumn = "ReportDate"
        KeyColumns  = @("DriverIDAlpha")
    }
}

# ----------------------------------------------------------------------------
# Credential handling (DPAPI, same pattern as GPS / Truck / Fuel imports)
# ----------------------------------------------------------------------------

function Get-ImportCredential {
    param([string]$Path)

    if (-not (Test-Path $Path)) {
        throw "Credential file not found at $Path. Run the credential-provisioning step for import_svc first (see GPS import DEPLOY_NOTES for the Export-Clixml step)."
    }

    return Import-Clixml -Path $Path
}

# ----------------------------------------------------------------------------
# Task framework helpers -- identical pattern to Import-FuelTaxData.ps1:
#   Write-Log        console + InsertTaskExecutionLog (a SQL logging
#                    failure never stops the task). No local log file.
#   Execute-Sql      one statement, throws on failure
#   Execute-SqlBatch a multi-statement batch; returns its PRINT output
#   Both go over one System.Data.SqlClient connection to SQL1 as TaskUser
#   (the same .NET client the data load uses), so sqlcmd.exe isn't needed
#   on the machine that runs the import.
#   SqlStr           N'...' literal (quotes escaped) or NULL
# ----------------------------------------------------------------------------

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

function Get-TaskConnection {
    # One connection to SQL1 for the whole run; reopened if it has dropped.
    if ($null -eq $script:TaskConnection) {
        $cs = "Server=$TaskSqlServer;Database=$TaskSqlDatabase;User Id=$TaskSqlUser;Password=$TaskSqlPassword;Connect Timeout=15;Application Name=$Description"
        $script:TaskConnection = New-Object System.Data.SqlClient.SqlConnection($cs)
        # PRINT output arrives as info messages.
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
    # three failures in a row it stops trying for the rest of the run.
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
            $note = "SQL logging failed: $($_.Exception.Message)"
            Microsoft.PowerShell.Utility\Write-Warning $note
            if ($script:TaskSqlFailures -ge 3) {
                $script:TaskSqlEnabled = $false
                Microsoft.PowerShell.Utility\Write-Warning "SQL logging disabled for the rest of this run; remaining lines go to the console only."
            }
        }
    }
}

# Every Write-Warning in this script (row-level data warnings from the
# reader, overflow clamps, etc.) goes through Write-Log, so it lands in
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
    param([string]$Status, [string]$Message, [string]$FileName, [object]$FileDate, [int]$FileCount, [datetime]$RunStamp)
    if ($Message -and $Message.Length -gt 4000) { $Message = $Message.Substring(0, 3997) + "..." }
    Execute-Sql ("EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = {0}, @Status = {1}, @Message = {2}, @FileName = {3}, @FileDate = {4}, @FileCount = {5}, @RunStamp = {6};" -f `
        $TaskNumber, (SqlStr $Status), (SqlStr $Message), (SqlStr $FileName), (SqlDate $FileDate), $FileCount, (SqlDate $RunStamp)) | Out-Null
}

function Format-Duration {
    # hh:mm:ss.cc, 24-hour style, for TaskDetails.
    param([TimeSpan]$Span)
    return "{0:00}:{1:00}:{2:00}.{3:00}" -f [Math]::Floor($Span.TotalHours), $Span.Minutes, $Span.Seconds, [Math]::Floor($Span.Milliseconds / 10)
}

function Format-RowSummary {
    # One-line description of a parsed row, for duplicate / skip logging.
    param([hashtable]$Row)
    return ("Driver {0} ({1}) @ {2:yyyy-MM-dd} (row {3})" -f $Row["DriverIDAlpha"], $Row["DriverName"], $Row["ReportDate"], $Row["_SourceRow"])
}

# ----------------------------------------------------------------------------
# Value conversion helpers
# ----------------------------------------------------------------------------

function Test-BlankCell {
    param([object]$Value)
    if ($null -eq $Value) { return $true }
    if ($Value -is [string] -and [string]::IsNullOrWhiteSpace($Value)) { return $true }
    return $false
}

function ConvertTo-DecimalValue {
    # Blank / unparseable -> 0 (zero-fill convention, same as Truck/Fuel imports).
    param([object]$Value)
    if (Test-BlankCell $Value) { return [decimal]0 }
    if ($Value -is [double] -and ([double]::IsNaN($Value) -or [double]::IsInfinity($Value))) { return [decimal]0 }
    if ($Value -is [double] -or $Value -is [int] -or $Value -is [decimal] -or $Value -is [single] -or $Value -is [long]) {
        return [decimal]$Value
    }
    $s = ([string]$Value).Trim() -replace '[\$,\s]', ''
    [decimal]$d = 0
    if ([decimal]::TryParse($s, [System.Globalization.NumberStyles]::Any, $Invariant, [ref]$d)) { return $d }
    return [decimal]0
}

function ConvertTo-PercentDecimal {
    # "15.53%" -> 15.53. Blank / unparseable -> 0.
    param([object]$Value)
    if (Test-BlankCell $Value) { return [decimal]0 }
    $s = ([string]$Value).Trim().TrimEnd('%')
    [decimal]$d = 0
    if ([decimal]::TryParse($s, [System.Globalization.NumberStyles]::Any, $Invariant, [ref]$d)) { return $d }
    return [decimal]0
}

function ConvertTo-IntValue {
    param([object]$Value)
    if (Test-BlankCell $Value) { return [int]0 }
    $d = ConvertTo-DecimalValue $Value
    return [int][Math]::Round($d, 0, [MidpointRounding]::AwayFromZero)
}

function ConvertTo-TextValue {
    # Blank -> DBNull; everything else trimmed text.
    param([object]$Value)
    if (Test-BlankCell $Value) { return [DBNull]::Value }
    return ([string]$Value).Trim()
}

function Get-NormalizedHeader {
    param([string]$Header)
    if ([string]::IsNullOrWhiteSpace($Header)) { return "" }
    $h = $Header -replace '\s*\([^)]*\)', ''
    $h = $h -replace '\s+', ' '
    return $h.Trim().ToLowerInvariant()
}

function ConvertTo-Kilometers {
    # 1 mile = 1.609344 km.
    param([object]$MilesValue)
    if ($null -eq $MilesValue -or $MilesValue -eq [DBNull]::Value) { return [decimal]0 }
    return [Math]::Round([decimal]$MilesValue * 1.609344, 1)
}

function ConvertTo-L100km {
    # L/100km = 235.214583 / MPG(US gallons). 0 when MPG is 0.
    param([object]$MpgValue)
    if ($null -eq $MpgValue -or $MpgValue -eq [DBNull]::Value) { return [decimal]0 }
    [decimal]$mpg = [decimal]$MpgValue
    if ($mpg -eq 0) { return [decimal]0 }
    return [Math]::Round(235.214583 / $mpg, 2)
}

function Get-DecimalColumnMax {
    param([int]$Precision, [int]$Scale)
    $intPart = "9" * ($Precision - $Scale)
    $str = if ($Scale -gt 0) { "$intPart." + ("9" * $Scale) } else { $intPart }
    return [decimal]::Parse($str, $Invariant)
}

function Get-Terminal {
    # "Cooney Transport Ltd. Kingston" -> "Kingston". Also eats any stray
    # separator punctuation right after the company name
    # ("Cooney Transport Ltd.. Prescott" -> "Prescott"), not just whitespace.
    param([object]$Value)
    $text = ConvertTo-TextValue $Value
    if ($text -eq [DBNull]::Value) { return [DBNull]::Value }

    $trimmed = ([string]$text).Trim()
    if ($trimmed.StartsWith($KnownCompanyName)) {
        $stripped = $trimmed.Substring($KnownCompanyName.Length).TrimStart(' ', '.', ',', '-')
        if ($stripped) { return $stripped }
        return [DBNull]::Value
    }

    Write-Warning "terminalName value '$trimmed' doesn't start with the expected company name ('$KnownCompanyName') -- passing it through as-is. Update Get-Terminal if the source format has changed."
    return $trimmed
}

function Get-FileNameInfo {
    # File type and report date from the filename, after stripping any
    # yyyyMMdd_HHmmss_ retry prefixes.
    #   Driver Summary-All Drivers <Month> <DD> <YYYY>.csv -> Driver, date
    #   (Month/DD/YYYY segment may be space- or underscore-separated.)
    param([string]$FileName)
    $base = [IO.Path]::GetFileNameWithoutExtension($FileName) -replace '^(\d{8}_\d{6}_)+', ''
    $info = @{ Type = $null; Period = $null }
    if ($base -match '(?i)^Driver[ _]?Summary') {
        $info.Type = "Driver"
        if ($base -match '([A-Za-z]+[ _]\d{1,2}[ _]\d{4})$') {
            [datetime]$d = [datetime]::MinValue
            $normalized = $Matches[1] -replace '_', ' '
            if ([datetime]::TryParse($normalized, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) {
                $info.Period = $d.Date
            }
        }
    }
    return $info
}

function Get-DriverFileKind {
    param([string]$FileName)
    $t = (Get-FileNameInfo $FileName).Type
    if ($t) { return $t } else { return "Unknown" }
}

function Get-ReportDate {
    # -ReportDate override wins when supplied (applies to every file this
    # run); otherwise parsed from the filename. Throws if neither works.
    param([string]$FileName, [Nullable[datetime]]$Override)
    if ($Override) { return $Override.Value.Date }
    $period = (Get-FileNameInfo $FileName).Period
    if ($period) { return $period }
    throw "Could not determine a report date for '$FileName' -- filename doesn't match the expected 'Driver Summary-All Drivers <Month> <DD> <YYYY>.csv' pattern and no -ReportDate override was supplied."
}

function Test-DriverIdAlpha {
    # Returns the cleaned driver ID, or $null (after warning) if the row
    # must be skipped.
    param([object]$Value, [string]$FileName, [int]$Row, [string]$Context)
    $id = ConvertTo-TextValue $Value
    if ($id -eq [DBNull]::Value) {
        Write-Warning "$FileName row $Row -- blank driverId ($Context). Row skipped."
        return $null
    }
    $id = ([string]$id).Trim()
    if ($id.Length -gt $DriverIDAlphaMaxLength) {
        Write-Warning "$FileName row $Row -- driverId '$id' exceeds varchar($DriverIDAlphaMaxLength) capacity. Row skipped rather than truncated, since truncating an identity field risks colliding with a different driver's ID."
        return $null
    }
    return $id
}

function Get-RawValue {
    # Raw CSV cell for a destination column, or $null if that column wasn't
    # present in this file's header (so numeric columns can still be
    # zero-filled per the usual convention).
    param([object]$CsvRow, [hashtable]$DestMap, [string]$Dest)
    if ($DestMap.ContainsKey($Dest)) { return $CsvRow.($DestMap[$Dest]) }
    return $null
}

# ----------------------------------------------------------------------------
# CSV parsing -- no database access here (kept separate so it can be tested
# against a sample file without a database, like Read-FuelWorkbook)
# ----------------------------------------------------------------------------

function Read-DriverSummary {
    param([string]$FilePath, [datetime]$ReportDate, [string]$FileName)

    $csvRows = Import-Csv -Path $FilePath
    $rows = New-Object System.Collections.Generic.List[hashtable]
    if ($csvRows.Count -eq 0) {
        return @{ Rows = $rows; RowsInFile = 0; RowsExcluded = 0 }
    }

    # --- Map header columns (normalized CSV header -> destination column) --
    $actualHeaders = @($csvRows[0].PSObject.Properties | ForEach-Object { $_.Name })
    $destMap = @{}   # destination column -> actual CSV header text
    foreach ($h in $actualHeaders) {
        $norm = Get-NormalizedHeader $h
        if ($norm -eq "terminalname") { $destMap["Terminal"] = $h; continue }
        if ($DriverIgnoredHeaders -contains $norm) { continue }
        if ($DriverHeaderMap.ContainsKey($norm)) {
            $dest = $DriverHeaderMap[$norm]
            if ($destMap.ContainsKey($dest)) { throw "Column '$h' maps to the same destination ($dest) as an earlier column -- duplicate header?" }
            $destMap[$dest] = $h
            continue
        }
        Write-Warning "$FileName -- unrecognized column header '$h' ignored. Add it to `$DriverHeaderMap if it should be imported."
    }

    $missing = @($DriverRequiredColumns | Where-Object { -not $destMap.ContainsKey($_) })
    if ($missing.Count -gt 0) { throw "Required column(s) missing from the CSV header: $($missing -join ', ')." }

    $rowsInFile = 0; $rowsExcluded = 0
    $r = 1   # header is row 1 of the file; first data row is row 2
    foreach ($csvRow in $csvRows) {
        $r++
        $rowsInFile++

        $driverNameRaw = Get-RawValue $csvRow $destMap "DriverName"
        $driverIdRaw   = Get-RawValue $csvRow $destMap "DriverIDAlpha"

        # "ELD TEST" is a placeholder/test entry PNet includes in the
        # export, not a real driver -- exclude it the same way the Truck
        # import excludes "Test"/"Dodge" placeholder vehicle IDs.
        if ($driverNameRaw -and ([string]$driverNameRaw).Trim() -eq "ELD TEST") {
            $rowsExcluded++
            continue
        }

        $driverId = Test-DriverIdAlpha -Value $driverIdRaw -FileName $FileName -Row $r -Context "driverName '$driverNameRaw'"
        if ($null -eq $driverId) { $rowsExcluded++; continue }

        $row = @{}
        $row["_SourceRow"]    = $r
        $row["DriverIDAlpha"] = $driverId
        $row["DriverName"]    = ConvertTo-TextValue $driverNameRaw
        $row["DriverCompany"] = $DriverCompany
        $row["Terminal"]      = Get-Terminal (Get-RawValue $csvRow $destMap "Terminal")
        $row["ReportDate"]    = $ReportDate

        foreach ($name in $DriverDecimalColumns) { $row[$name] = ConvertTo-DecimalValue (Get-RawValue $csvRow $destMap $name) }
        foreach ($name in $DriverIntColumns)     { $row[$name] = ConvertTo-IntValue     (Get-RawValue $csvRow $destMap $name) }
        foreach ($name in $DriverPercentColumns) { $row[$name] = ConvertTo-PercentDecimal (Get-RawValue $csvRow $destMap $name) }

        # Derived columns.
        $row["DistanceKm"]              = ConvertTo-Kilometers $row["DistanceMiles"]
        $row["FuelEconomyL100km"]       = ConvertTo-L100km $row["FuelEconomyMPG"]
        $row["MovingFuelEconomyL100km"] = ConvertTo-L100km $row["MovingFuelEconomyMPG"]

        $rows.Add($row)
    }

    return @{ Rows = $rows; RowsInFile = $rowsInFile; RowsExcluded = $rowsExcluded }
}

function Read-DriverFile {
    <#
    Determines the file's type and report date, then parses it. Returns a
    PSCustomObject: Type ("Driver"), Rows (hashtables keyed by destination
    column, plus _SourceRow), RowsInFile, RowsExcluded, Summary (console
    text), ScopeStart / ScopeEnd (both the file's single ReportDate -- the
    existing-key lookup scope). Throws on structural problems -- the caller
    fails the file.
    #>
    param([string]$FilePath, [Nullable[datetime]]$ReportDateOverride)

    $fileName = Split-Path $FilePath -Leaf
    $type = (Get-FileNameInfo $fileName).Type
    if ($type -ne "Driver") {
        throw "Can't tell what kind of file this is: the filename doesn't match the expected 'Driver Summary-All Drivers <Month> <DD> <YYYY>.csv' pattern."
    }

    $reportDate = Get-ReportDate -FileName $fileName -Override $ReportDateOverride
    $parsed = Read-DriverSummary -FilePath $FilePath -ReportDate $reportDate -FileName $fileName
    $summary = "ReportDate={0} Drivers={1}" -f $reportDate.ToString("yyyy-MM-dd"), $parsed.RowsInFile

    return [PSCustomObject]@{
        Type         = $type
        Rows         = $parsed.Rows
        RowsInFile   = $parsed.RowsInFile
        RowsExcluded = $parsed.RowsExcluded
        Summary      = $summary
        ScopeStart   = $reportDate
        ScopeEnd     = $reportDate
    }
}

# ----------------------------------------------------------------------------
# Loading helpers -- identical pattern to Import-FuelTaxData.ps1, extended
# with an "int" column type (Fuel's spec only needed varchar/decimal/date/
# datetime; PNetDriverData's alarm/violation counts are int).
# ----------------------------------------------------------------------------

function Get-RowKey {
    # Case-insensitive dedup key from any indexable source (hashtable row or
    # SqlDataReader). Normalized so a row built from the CSV and the same
    # row read back from SQL produce the same key.
    param([object]$Source, [string[]]$KeyColumns)
    $parts = foreach ($col in $KeyColumns) {
        $p = $Source[$col]
        if ($p -is [System.Management.Automation.PSObject]) { $p = $p.PSObject.BaseObject }
        if ($null -eq $p -or $p -eq [DBNull]::Value) { "" }
        elseif ($p -is [datetime]) { $p.ToString("yyyy-MM-dd HH:mm:ss", $Invariant) }
        elseif ($p -is [decimal] -or $p -is [double] -or $p -is [single] -or $p -is [int] -or $p -is [long]) {
            [Math]::Round([decimal]$p, 4).ToString("0.####", $Invariant)
        }
        else { ([string]$p).Trim().ToUpperInvariant() }
    }
    return ($parts -join "|")
}

function ConvertTo-ImportDataTable {
    <#
    Builds the typed DataTable for SqlBulkCopy, splitting out duplicates (vs.
    $ExistingKeys from the DB, or vs. rows earlier in the same file). No
    database access -- the caller logs the returned duplicates.
    Returns @{ Table; Duplicates = list of @{Type; Row} }.
    #>
    param(
        [System.Collections.Generic.List[hashtable]]$Rows,
        [System.Collections.Specialized.OrderedDictionary]$ColumnSpec,
        [string[]]$KeyColumns,
        [System.Collections.Generic.HashSet[string]]$ExistingKeys,
        [string]$FileName
    )

    $dataTable = New-Object System.Data.DataTable
    foreach ($name in $ColumnSpec.Keys) {
        $t = switch ($ColumnSpec[$name].Type) {
            "varchar"  { [string] }
            "decimal"  { [decimal] }
            "int"      { [int] }
            default    { [datetime] }
        }
        [void]$dataTable.Columns.Add($name, $t)
    }

    $duplicates = New-Object System.Collections.Generic.List[object]
    $importStamp = Get-Date
    $seenInFile = New-Object System.Collections.Generic.HashSet[string]

    foreach ($row in $Rows) {
        # Normalize every column first (round to scale, clamp, truncate) so
        # the dedup key matches what SQL would hand back for this row.
        $norm = @{}
        foreach ($name in $ColumnSpec.Keys) {
            $spec = $ColumnSpec[$name]
            $val = $row[$name]
            if ($name -eq "ImportDateTime") { $val = $importStamp }

            if ($val -is [System.Management.Automation.PSObject]) { $val = $val.PSObject.BaseObject }
            if ($null -eq $val) { $val = [DBNull]::Value }

            if ($spec.Type -eq "decimal" -and $val -ne [DBNull]::Value) {
                $num = [Math]::Round([decimal]$val, $spec.Scale, [MidpointRounding]::AwayFromZero)
                $max = Get-DecimalColumnMax -Precision $spec.Precision -Scale $spec.Scale
                if ([Math]::Abs($num) -gt $max) {
                    Write-Warning "Driver $($row['DriverIDAlpha']) (row $($row['_SourceRow'])) in $FileName -- $name value '$val' exceeds decimal($($spec.Precision),$($spec.Scale)) capacity, clamped to 0. Check the source file."
                    $num = [decimal]0
                }
                $val = $num
            }
            elseif ($spec.Type -eq "int" -and $val -ne [DBNull]::Value) {
                $num = [Math]::Round([decimal]$val, 0, [MidpointRounding]::AwayFromZero)
                if ($num -gt [int]::MaxValue -or $num -lt [int]::MinValue) {
                    Write-Warning "Driver $($row['DriverIDAlpha']) (row $($row['_SourceRow'])) in $FileName -- $name value '$val' exceeds int capacity, clamped to 0. Check the source file."
                    $num = 0
                }
                $val = [int]$num
            }
            elseif ($spec.Type -eq "varchar" -and $val -ne [DBNull]::Value) {
                $s = [string]$val
                if ($s.Length -gt $spec.Length) {
                    Write-Warning "Driver $($row['DriverIDAlpha']) (row $($row['_SourceRow'])) in $FileName -- $name value '$s' (length $($s.Length)) exceeds varchar($($spec.Length)), truncated to '$($s.Substring(0, $spec.Length))'."
                    $s = $s.Substring(0, $spec.Length)
                }
                $val = $s
            }
            elseif (($spec.Type -eq "date" -or $spec.Type -eq "datetime") -and $val -ne [DBNull]::Value) {
                $val = [datetime]$val
                if ($spec.Type -eq "date") { $val = $val.Date }
            }
            $norm[$name] = $val
        }

        $key = Get-RowKey -Source $norm -KeyColumns $KeyColumns
        $isDbDuplicate = $ExistingKeys.Contains($key)
        $isFileDuplicate = -not $isDbDuplicate -and $seenInFile.Contains($key)

        if ($isDbDuplicate -or $isFileDuplicate) {
            $duplicateType = if ($isDbDuplicate) { "DatabaseDuplicate" } else { "FileDuplicate" }
            $duplicates.Add(@{ Type = $duplicateType; Row = $row })
            continue
        }
        [void]$seenInFile.Add($key)

        $dr = $dataTable.NewRow()
        foreach ($name in $ColumnSpec.Keys) { $dr[$name] = $norm[$name] }
        $dataTable.Rows.Add($dr)
    }

    return @{ Table = $dataTable; Duplicates = $duplicates }
}

# ----------------------------------------------------------------------------
# Per-file processing
# ----------------------------------------------------------------------------

function Import-DriverFile {
    param(
        [string]$FilePath,
        [Nullable[datetime]]$ReportDateOverride,
        [System.Data.SqlClient.SqlConnection]$Connection
    )

    $fileName  = Split-Path $FilePath -Leaf
    $startTime = Get-Date
    $rowsRead = 0; $rowsInserted = 0; $rowsDuplicateDb = 0; $rowsDuplicateFile = 0; $rowsExcluded = 0
    $status = "Success"; $errorMessage = $null
    $type = "Unknown"

    try {
        $parsed = Read-DriverFile -FilePath $FilePath -ReportDateOverride $ReportDateOverride
        $type = $parsed.Type
        $cfg = $FileTypes[$type]
        $rowsRead = $parsed.RowsInFile
        $rowsExcluded = $parsed.RowsExcluded

        Write-Log ("  Type={0} {1}" -f $type, $parsed.Summary)

        if ($rowsRead -eq 0) {
            $status = "NoData"
        }
        else {
            # Existing keys for this file's report date only -- a single
            # parameterized lookup, no IN-list.
            $existingKeys = New-Object System.Collections.Generic.HashSet[string]
            $keyCmd = $Connection.CreateCommand()
            $keyCmd.CommandText = "SELECT {0} FROM {1} WHERE {2} BETWEEN @ScopeStart AND @ScopeEnd" -f `
                ($cfg.KeyColumns -join ", "), $cfg.Table, $cfg.ScopeColumn
            $null = $keyCmd.Parameters.Add("@ScopeStart", [System.Data.SqlDbType]::Date)
            $null = $keyCmd.Parameters.Add("@ScopeEnd", [System.Data.SqlDbType]::Date)
            $keyCmd.Parameters["@ScopeStart"].Value = $parsed.ScopeStart
            $keyCmd.Parameters["@ScopeEnd"].Value = $parsed.ScopeEnd
            $reader = $null
            try {
                $reader = $keyCmd.ExecuteReader()
                while ($reader.Read()) {
                    [void]$existingKeys.Add((Get-RowKey -Source $reader -KeyColumns $cfg.KeyColumns))
                }
            }
            finally {
                if ($reader -and -not $reader.IsClosed) { $reader.Close() }
            }

            Write-Log ("  Existing rows in {0} for {1:yyyy-MM-dd}: {2}" -f $cfg.Table, $parsed.ScopeStart, $existingKeys.Count)

            $built = ConvertTo-ImportDataTable -Rows $parsed.Rows -ColumnSpec $cfg.ColumnSpec `
                -KeyColumns $cfg.KeyColumns -ExistingKeys $existingKeys -FileName $fileName
            $dataTable = $built.Table
            foreach ($dup in $built.Duplicates) {
                if ($dup.Type -eq "DatabaseDuplicate") { $rowsDuplicateDb++ } else { $rowsDuplicateFile++ }
            }

            # Duplicates: one WARNING summary per file, plus the first few
            # listed individually (a re-dropped file would otherwise log
            # hundreds of lines).
            if ($built.Duplicates.Count -gt 0) {
                Write-Warning ("{0} -- {1} row(s) already in {2} and {3} repeated within the file were skipped." -f `
                    $fileName, $rowsDuplicateDb, $cfg.Table, $rowsDuplicateFile)
                $shown = 0
                foreach ($dup in $built.Duplicates) {
                    if ($shown -ge $MaxDuplicateDetail) { break }
                    $label = $(if ($dup.Type -eq "DatabaseDuplicate") { "already loaded" } else { "repeated in file" })
                    Write-Log ("    Skipped ({0}): {1}" -f $label, (Format-RowSummary $dup.Row))
                    $shown++
                }
                if ($built.Duplicates.Count -gt $shown) {
                    Write-Log ("    ... and {0} more skipped duplicate(s)." -f ($built.Duplicates.Count - $shown))
                }
            }

            if ($dataTable.Rows.Count -gt 0) {
                $bulkCopy = New-Object System.Data.SqlClient.SqlBulkCopy($Connection)
                try {
                    $bulkCopy.DestinationTableName = $cfg.Table
                    foreach ($dbCol in $dataTable.Columns.ColumnName) {
                        [void]$bulkCopy.ColumnMappings.Add($dbCol, $dbCol)
                    }
                    $bulkCopy.WriteToServer($dataTable)
                    $rowsInserted = $dataTable.Rows.Count
                    Write-Log ("  Bulk-loaded {0} row(s) into {1}." -f $rowsInserted, $cfg.Table)
                }
                finally {
                    $bulkCopy.Close()
                }
            }
        }
    }
    catch {
        # Row counts are left as they were when the error hit -- rows that
        # weren't processed are NOT reported as "excluded".
        $status = "Failed"
        $errorMessage = $_.Exception.Message
    }

    return [PSCustomObject]@{
        FileName           = $fileName
        FilePath           = $FilePath
        Type               = $type
        StartTime          = $startTime
        EndTime            = (Get-Date)
        RowsRead           = $rowsRead
        RowsInserted       = $rowsInserted
        RowsDuplicateDb    = $rowsDuplicateDb
        RowsDuplicateFile  = $rowsDuplicateFile
        RowsExcluded       = $rowsExcluded
        Status             = $status
        ErrorMessage       = $errorMessage
    }
}

# ----------------------------------------------------------------------------
# Main -- skipped when the script is dot-sourced (lets the parser be tested
# against sample files without a database).
#
# Task flow (same as the other Task scripts):
#   Start Task -> work (count line per step) -> TaskHeader status ->
#   End Task -> exit 0 (OK) / 1 (anything else).
#   An unexpected error logs TASK FAILED, sets TaskHeader to FAILED (best
#   effort) and exits 1 without an End Task row.
# ----------------------------------------------------------------------------

if ($MyInvocation.InvocationName -eq '.') { return }

$script:TaskSqlEnabled = $true
$IP        = Get-LocalIPv4
$RunStart  = Get-Date
$RunStamp  = $RunStart
$exitCode  = 1
$statusRecorded = $false
$connection = $null

try {
    Write-TaskDetail -Step "Start Task" -Duration "0"
    Write-Log ("===== {0} (Task {1}) started on {2} ({3}) =====" -f $Description, $TaskNumber, $ServerName, $IP)
    Write-Log ("Input: {0} | Processed: {1} | Failed: {2} | Target: {3}/{4}" -f $InputPath, $ArchivePath, $ErrorPath, $SqlServer, $Database)

    # --- Prerequisites ---------------------------------------------------
    if (-not (Test-Path $InputPath)) { throw "Input path not found: $InputPath" }
    foreach ($p in @($ArchivePath, $ErrorPath)) {
        if (-not (Test-Path $p)) {
            New-Item -ItemType Directory -Path $p -Force | Out-Null
            Write-Log "Created folder $p"
        }
    }

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);MultipleActiveResultSets=True;"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()
    Write-Log ("Connected to {0}/{1} as {2}." -f $SqlServer, $Database, $credential.UserName)

    # --- Find files ------------------------------------------------------
    $files = @(if (Test-Path $InputPath -PathType Leaf) {
        Get-Item $InputPath
    }
    else {
        Get-ChildItem -Path $InputPath -Filter "*.csv" -File
    })
    $kinds = $files | ForEach-Object { Get-DriverFileKind $_.Name } | Group-Object -NoElement
    $kindText = $(if ($files.Count -gt 0) { " (" + (($kinds | ForEach-Object { "$($_.Name) $($_.Count)" }) -join ", ") + ")" } else { "" })
    Write-Log ("Files found: {0}{1}" -f $files.Count, $kindText)

    # --- Import each file ------------------------------------------------
    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null
    $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))

        $result = Import-DriverFile -FilePath $file.FullName -ReportDateOverride $ReportDate -Connection $connection
        $results.Add($result)
        if ($result.Status -ne "Failed") { $lastImported = @{ Name = $file.Name; LastWriteTime = $file.LastWriteTime } }

        if ($result.Status -eq "Failed") {
            # One line with the reason, so the cause is on the same row in
            # TaskExecutionLog. A single bulk copy per file, so a failure
            # saves nothing.
            $saved = $(if ($result.RowsInserted -gt 0) { "{0} inserted before the error" -f $result.RowsInserted } else { "nothing was saved" })
            Write-Log ("  Result: FAILED -- {0} (rows read {1}; {2}; file moved to Failed)" -f $result.ErrorMessage, $result.RowsRead, $saved) -Level ERROR
        }
        else {
            Write-Log ("  Result: {0}. Rows read {1}, {2} inserted, duplicates {3} (table) / {4} (file), excluded {5}." -f `
                $result.Status, $result.RowsRead, $result.RowsInserted, $result.RowsDuplicateDb, $result.RowsDuplicateFile, $result.RowsExcluded)
        }

        $destFolder = if ($result.Status -eq "Failed") { $ErrorPath } else { $ArchivePath }
        $baseName = [IO.Path]::GetFileNameWithoutExtension($file.Name) -replace '^(\d{8}_\d{6}_)+', ''
        $destName = "{0}_{1}{2}" -f [datetime]::Now.ToString("yyyyMMdd_HHmmss"), $baseName, $file.Extension
        try {
            Move-Item -Path $file.FullName -Destination (Join-Path $destFolder $destName) -Force
            Write-Log ("  Moved to {0}" -f (Join-Path $destFolder $destName))
        }
        catch {
            Write-Warning "Could not move $($file.Name) to $destFolder (is it open elsewhere?): $($_.Exception.Message)"
        }
    }

    $ok      = @($results | Where-Object { $_.Status -eq "Success" })
    $noData  = @($results | Where-Object { $_.Status -eq "NoData" })
    $failed  = @($results | Where-Object { $_.Status -eq "Failed" })
    $sumOf = { param($list, $prop) $t = 0; foreach ($r in $list) { $t += [int]$r.$prop }; $t }
    $inserted = & $sumOf $results "RowsInserted"
    $dupDb    = & $sumOf $results "RowsDuplicateDb"
    $dupFile  = & $sumOf $results "RowsDuplicateFile"
    $excluded = & $sumOf $results "RowsExcluded"
    Write-Log ("Imports: {0} file(s), {1} OK, {2} no data, {3} failed. Rows: {4} inserted, {5} duplicate (table), {6} duplicate (file), {7} excluded." -f `
        $results.Count, $ok.Count, $noData.Count, $failed.Count, $inserted, $dupDb, $dupFile, $excluded)

    # --- TaskHeader status -------------------------------------------------
    $status = $(if ($failed.Count -gt 0 -or $script:ErrorCount -gt 0) { "FAILED" }
                elseif ($script:WarningCount -gt 0) { "WARNING" }
                else { "OK" })
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} OK, {1} no data, {2} failed. Rows: {3} inserted, {4} duplicate, {5} excluded." -f `
            $ok.Count, $noData.Count, $failed.Count, $inserted, ($dupDb + $dupFile), $excluded })
    if ($script:WarningCount -gt 0) { $message += " $($script:WarningCount) warning(s), see TaskExecutionLog." }

    Set-TaskHeaderStatus -Status $status -Message $message `
        -FileName $(if ($lastImported) { $lastImported.Name } else { $null }) `
        -FileDate $(if ($lastImported) { $lastImported.LastWriteTime } else { $null }) `
        -FileCount $results.Count -RunStamp $RunStamp
    $statusRecorded = $true
    Write-Log ("Status: {0} -- {1}" -f $status, $message) -Level $(if ($status -eq "FAILED") { "ERROR" } elseif ($status -eq "WARNING") { "WARNING" } else { "INFO" })

    # --- End Task ----------------------------------------------------------
    $duration = Format-Duration ((Get-Date) - $RunStart)
    Write-TaskDetail -Step "End Task" -Duration $duration
    Write-Log ("===== {0} finished in {1} =====" -f $Description, $duration)

    $exitCode = $(if ($status -eq "OK") { 0 } else { 1 })
}
catch {
    Write-Log ("TASK FAILED: {0}" -f $_.Exception.Message) -Level ERROR
    if (-not $statusRecorded) {
        try {
            Set-TaskHeaderStatus -Status "FAILED" -Message ("TASK FAILED: " + $_.Exception.Message) `
                -FileName $null -FileDate $null -FileCount 0 -RunStamp $RunStamp
        }
        catch {
            Write-Log ("Could not record FAILED in TaskHeader: {0}" -f $_.Exception.Message) -Level ERROR
        }
    }
    $exitCode = 1
}
finally {
    if ($connection) { try { $connection.Close() } catch { } }
    if ($script:TaskConnection) { try { $script:TaskConnection.Close() } catch { } }
}

exit $exitCode
