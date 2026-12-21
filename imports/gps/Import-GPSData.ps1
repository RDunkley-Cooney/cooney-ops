<#
.SYNOPSIS
    Imports PNet "GPS Location" CSV exports into dbo.PNetGPSData.

.DESCRIPTION
    Rebuilt on the same pattern as Import-DriverData.ps1 / Import-TruckData.ps1
    ("new format"):
      - Column spec drives the DataTable types, SqlBulkCopy column
        mappings, rounding to scale and varchar truncation
        (ConvertTo-ImportDataTable).
      - Dedup key: the seven fields of the legacy SQL cleanup query --
        (VehicleNumber, DriverIDAlpha, GPSDateTime, GPSSpeed, ECMSpeed,
        Heading, Location). Same vehicle + timestamp is still imported when
        any of the seven differs. Looked up with one parameterized query
        scoped to the file's GPSDateTime range (no IN-lists), using the same
        normalized-key matching as the other imports (Get-RowKey).
      - Logs through the shared Task framework (Task 16): every log line to
        TaskExecutionLog (and the console), Start/End Task rows in
        TaskDetails, and the run result in TaskHeader (OK / WARNING /
        FAILED). Exit code 0 only when OK.
        *** dbo.ImportLog / ImportLogDuplicates are NO LONGER WRITTEN by this
        import. *** GPS was the last import using them; the tables are left
        in place.
      - Moves processed files to Processed, failed files to Failed, with a
        yyyyMMdd_HHmmss_ prefix (existing prefixes stripped on retry).

    Source-specific handling kept from the original GPS import:
      - TIMESTAMP is "M/d/yyyy H:mm". A timestamp that doesn't parse fails
        the whole file (nothing is saved), as before.
      - Blank or unparseable numbers stay NULL -- NOT zero-filled like the
        other imports. A 0 speed or a 0,0 position would be wrong, and the
        existing rows were loaded this way, so dedup keys keep matching.
      - Text values are stored as exported (not trimmed); blank -> NULL.
      - Placeholder rows: VEHICLE_ID blank AND VEHICLE_NAME in
        $ExcludedVehicleNames -> excluded (counted, no warning). A blank
        VEHICLE_ID with any other name is imported with a NULL VehicleNumber.
      - Not imported: VEHICLE_NAME (exclusion rule only), TERMINAL, Textbox4,
        ENGINE_FUEL_USED_VALUE, ENGINE_IDLE_VALUE, FUEL_TANK_1/2_PERCENT.

    Changed from the original:
      - VEHICLE_ID / DRIVER_ID longer than 6 characters -> row skipped with a
        warning (identity fields; never truncated). Previously cut to 6
        silently.
      - Other text longer than its column is truncated WITH a warning (one
        summary line per column per file). Previously silent.
      - A file with no data rows is NoData, not Failed.

    *** REQUIRES ***
      - 01_Add-LatLong-Columns.sql run once (Latitude / Longitude columns).
      - A TaskHeader row for TaskNumber 16 created before the first run
        (UpdateTaskHeaderStatus raises an error without it).
      - $TaskSqlPassword below set to the real TaskUser password.
      - Network access from the machine running this script to SQL1 as
        TaskUser (logging uses .NET SqlClient; no sqlcmd.exe needed).

.PARAMETER InputPath
    Path to a single CSV file OR a folder to scan for *.csv files.

.PARAMETER ArchivePath
    Where successfully processed files are moved. Defaults to C:\Imports\GPS\Processed.

.PARAMETER ErrorPath
    Where files that fail to process are moved. Defaults to C:\Imports\GPS\Failed.

.PARAMETER ConfigPath
    Path to the DPAPI-encrypted credential file for import_svc. Defaults to
    C:\Imports\sqlcred.xml (created by New-SqlCredentialFile.ps1).

.PARAMETER SqlServer
    SQL Server instance name (the data-load target, not the Task logging
    server). Defaults to "CnySQL1".

.PARAMETER Database
    Target database. Defaults to DBA.

.EXAMPLE
    .\Import-GPSData.ps1
    Imports every GPS Location CSV in C:\Imports\GPS.

.EXAMPLE
    .\Import-GPSData.ps1 -InputPath "C:\Imports\GPS\GPS Location-Tanks November 14 2025.csv"
#>

[CmdletBinding()]
param(
    [string]$InputPath = "C:\Imports\GPS",

    [string]$ArchivePath = "C:\Imports\GPS\Processed",

    [string]$ErrorPath = "C:\Imports\GPS\Failed",

    [string]$ConfigPath = "C:\Imports\sqlcred.xml",

    [string]$SqlServer = "CnySQL1",

    [string]$Database = "DBA"
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task logging configuration (shared Task framework -- see Import-DriverData.ps1
# / Import-TruckData.ps1). The data load itself uses import_svc
# (-ConfigPath) against -SqlServer; these settings are only for the Task
# tables on SQL1.
# ----------------------------------------------------------------------------

$TaskNumber      = 16
$Description     = "ImportGPSData"
$ServerName      = $env:COMPUTERNAME
if (-not $ServerName) { $ServerName = [Environment]::MachineName }
$TaskSqlServer   = "SQL1"
$TaskSqlDatabase = "DBA"
$TaskSqlUser     = "TaskUser"
$TaskSqlPassword = "Password"       # same TaskUser login as the other Task scripts

# Duplicate rows are summarized per file; this many are also listed one by one.
# (Truncation warnings use the same cap: one summary line per column, plus
# this many examples.)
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
# Destination schema -- keep in sync with PNetGPSData_Create.sql (confirmed
# against the live table's INFORMATION_SCHEMA output, 2026-10-09: all 17
# data columns match). The spec drives the DataTable column types,
# SqlBulkCopy column mappings, rounding to scale and varchar truncation.
# ----------------------------------------------------------------------------

$GpsColumnSpec = [ordered]@{
    "VehicleNumber"  = @{ Type = "varchar";  Length = 6 }
    "DriverIDAlpha"  = @{ Type = "varchar";  Length = 6 }
    "DriverName"     = @{ Type = "varchar";  Length = 50 }
    "GPSDateTime"    = @{ Type = "datetime" }
    "GPSDate"        = @{ Type = "date" }
    "GPSTime"        = @{ Type = "varchar";  Length = 5 }
    "GPSSpeed"       = @{ Type = "int" }
    "ECMSpeed"       = @{ Type = "int" }
    "GPSOdometer"    = @{ Type = "decimal";  Precision = 11; Scale = 1 }
    "ECMOdometer"    = @{ Type = "decimal";  Precision = 11; Scale = 1 }
    "Heading"        = @{ Type = "varchar";  Length = 15 }
    "Ignition"       = @{ Type = "varchar";  Length = 3 }
    "GPSQuality"     = @{ Type = "varchar";  Length = 10 }
    "Location"       = @{ Type = "varchar";  Length = 150 }
    "Latitude"       = @{ Type = "decimal";  Precision = 9;  Scale = 6 }
    "Longitude"      = @{ Type = "decimal";  Precision = 10; Scale = 6 }
    "ImportDateTime" = @{ Type = "datetime" }
}

# Identity fields -- rows whose value won't fit are skipped with a warning,
# never truncated (same reasoning as the Truck/Driver/Fuel imports).
$IdentityColumns = @("VehicleNumber", "DriverIDAlpha")

# Rows are excluded when VEHICLE_ID is blank AND VEHICLE_NAME is one of these.
$ExcludedVehicleNames = @(
    "Vehicle_Name",
    "Vehicle Chevy",
    "Vehicle Training",
    "Vehicle Dodge",
    "Vehicle Instinct"
)

# --- GPS Location CSV field handling ---------------------------------------
# Kind: Text (as exported, blank -> NULL), Int / Decimal (blank or
# unparseable -> NULL). TIMESTAMP is handled separately.
$FieldMap = @(
    @{ Csv = "VEHICLE_ID";            Db = "VehicleNumber"; Kind = "Text" }
    @{ Csv = "DRIVER_ID";             Db = "DriverIDAlpha"; Kind = "Text" }
    @{ Csv = "DRIVER_NAME";           Db = "DriverName";    Kind = "Text" }
    @{ Csv = "GPS_SPEED_MPH";         Db = "GPSSpeed";      Kind = "Int" }
    @{ Csv = "ENGINE_SPEED_VALUE";    Db = "ECMSpeed";      Kind = "Int" }
    @{ Csv = "GPS_ODOMETER_VALUE";    Db = "GPSOdometer";   Kind = "Decimal" }
    @{ Csv = "ENGINE_ODOMETER_VALUE"; Db = "ECMOdometer";   Kind = "Decimal" }
    @{ Csv = "HEADING";               Db = "Heading";       Kind = "Text" }
    @{ Csv = "IGNITION_STATE";        Db = "Ignition";      Kind = "Text" }
    @{ Csv = "GPS_QUALITY";           Db = "GPSQuality";    Kind = "Text" }
    @{ Csv = "LOCATION";              Db = "Location";      Kind = "Text" }
    @{ Csv = "LATITUDE";              Db = "Latitude";      Kind = "Decimal" }
    @{ Csv = "LONGITUDE";             Db = "Longitude";     Kind = "Decimal" }
)
$GpsRequiredHeaders = @("VEHICLE_NAME", "VEHICLE_ID", "TIMESTAMP")
# Headers known to be in the export but deliberately not imported.
$GpsIgnoredHeaders  = @("TERMINAL", "Textbox4", "ENGINE_FUEL_USED_VALUE", "ENGINE_IDLE_VALUE",
                        "FUEL_TANK_1_PERCENT", "FUEL_TANK_2_PERCENT")
$GpsTimestampFormat = "M/d/yyyy H:mm"

# Per-type settings used by the shared load path (same shape as the other
# imports' $FileTypes). ScopeColumn is a datetime here, so the lookup is
# parameterized as DateTime rather than Date.
$FileTypes = @{
    "GPS" = @{
        ImportName  = "GPSData"
        Label       = "GPS Location"
        Table       = "dbo.PNetGPSData"
        ColumnSpec  = $GpsColumnSpec
        ScopeColumn = "GPSDateTime"
        KeyColumns  = @("VehicleNumber", "DriverIDAlpha", "GPSDateTime", "GPSSpeed", "ECMSpeed", "Heading", "Location")
    }
}

# ----------------------------------------------------------------------------
# Credential handling (DPAPI, created by New-SqlCredentialFile.ps1; shared by all imports)
# ----------------------------------------------------------------------------

function Get-ImportCredential {
    param([string]$Path)

    if (-not (Test-Path $Path)) {
        throw "Credential file not found at $Path. Run the credential-provisioning step for import_svc first (see GPS import DEPLOY_NOTES for the Export-Clixml step)."
    }

    return Import-Clixml -Path $Path
}

# ----------------------------------------------------------------------------
# Task framework helpers -- identical to Import-DriverData.ps1:
#   Write-Log        console + InsertTaskExecutionLog (a SQL logging
#                    failure never stops the task). No local log file.
#   Execute-Sql      one statement, throws on failure
#   Execute-SqlBatch a multi-statement batch; returns its PRINT output
#   Both go over one System.Data.SqlClient connection to SQL1 as TaskUser,
#   so sqlcmd.exe isn't needed on the machine that runs the import.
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

# Every Write-Warning in this script (row-level data warnings, overflow
# clamps, etc.) goes through Write-Log, so it lands in TaskExecutionLog and
# counts toward the run's WARNING status.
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
    return ("Vehicle {0} | Driver {1} | {2:yyyy-MM-dd HH:mm} | Speed {3}/{4} | Heading {5} | {6} (row {7})" -f `
        $Row["VehicleNumber"], $Row["DriverIDAlpha"], $Row["GPSDateTime"], $Row["GPSSpeed"], $Row["ECMSpeed"], $Row["Heading"], $Row["Location"], $Row["_SourceRow"])
}

# ----------------------------------------------------------------------------
# Value conversion helpers -- GPS keeps NULL for blank/unparseable numbers
# (see .DESCRIPTION), unlike the zero-fill used by the other imports.
# ----------------------------------------------------------------------------

function Test-BlankCell {
    param([object]$Value)
    if ($null -eq $Value) { return $true }
    if ($Value -is [string] -and [string]::IsNullOrWhiteSpace($Value)) { return $true }
    return $false
}

function ConvertTo-NullableDecimal {
    # Blank / unparseable -> DBNull. A stray "%" is ignored.
    param([object]$Value)
    if (Test-BlankCell $Value) { return [DBNull]::Value }
    $s = ([string]$Value).Trim() -replace '%', ''
    [decimal]$d = 0
    if ([decimal]::TryParse($s, [System.Globalization.NumberStyles]::Any, $Invariant, [ref]$d)) { return $d }
    return [DBNull]::Value
}

function ConvertTo-NullableInt {
    # Whole numbers only (as before): blank / unparseable / "13.5" -> DBNull.
    param([object]$Value)
    if (Test-BlankCell $Value) { return [DBNull]::Value }
    [int]$i = 0
    if ([int]::TryParse(([string]$Value).Trim(), [System.Globalization.NumberStyles]::Integer, $Invariant, [ref]$i)) { return $i }
    return [DBNull]::Value
}

function ConvertTo-RawText {
    # Stored exactly as exported (no trimming -- matches the rows already
    # loaded); blank -> DBNull.
    param([object]$Value)
    if (Test-BlankCell $Value) { return [DBNull]::Value }
    return [string]$Value
}

function ConvertTo-FieldValue {
    param([object]$Value, [string]$Kind)
    switch ($Kind) {
        "Int"     { return ConvertTo-NullableInt $Value }
        "Decimal" { return ConvertTo-NullableDecimal $Value }
        default   { return ConvertTo-RawText $Value }
    }
}

function Get-DecimalColumnMax {
    param([int]$Precision, [int]$Scale)
    $intPart = "9" * ($Precision - $Scale)
    $str = if ($Scale -gt 0) { "$intPart." + ("9" * $Scale) } else { $intPart }
    return [decimal]::Parse($str, $Invariant)
}

function Get-FileNameInfo {
    # File type from the filename, after stripping any yyyyMMdd_HHmmss_
    # retry prefixes: "GPS Location-<group> <Month> <DD> <YYYY>.csv"
    # (space or underscore separated).
    param([string]$FileName)
    $base = [IO.Path]::GetFileNameWithoutExtension($FileName) -replace '^(\d{8}_\d{6}_)+', ''
    $info = @{ Type = $null }
    if ($base -match '(?i)^GPS[ _]?Location') { $info.Type = "GPS" }
    return $info
}

function Get-GPSFileKind {
    param([string]$FileName)
    $t = (Get-FileNameInfo $FileName).Type
    if ($t) { return $t } else { return "Unknown" }
}

# ----------------------------------------------------------------------------
# CSV parsing -- no database access here (kept separate so it can be tested
# against a sample file without a database)
# ----------------------------------------------------------------------------

function Read-GPSLocation {
    param([string]$FilePath, [string]$FileName)

    $csvRows = @(Import-Csv -Path $FilePath)
    $rows = New-Object System.Collections.Generic.List[hashtable]
    if ($csvRows.Count -eq 0) {
        return @{ Rows = $rows; RowsInFile = 0; RowsExcluded = 0; Vehicles = 0; ScopeStart = $null; ScopeEnd = $null }
    }

    # --- Check headers ---------------------------------------------------
    $actualHeaders = @($csvRows[0].PSObject.Properties | ForEach-Object { $_.Name })
    $missing = @($GpsRequiredHeaders | Where-Object { $actualHeaders -notcontains $_ })
    if ($missing.Count -gt 0) { throw "Required column(s) missing from the CSV header: $($missing -join ', ')." }
    $known = @($GpsRequiredHeaders) + @($GpsIgnoredHeaders) + @($FieldMap | ForEach-Object { $_.Csv })
    foreach ($h in $actualHeaders) {
        if ($known -notcontains $h) {
            Write-Warning "$FileName -- unrecognized column header '$h' ignored. Add it to `$FieldMap if it should be imported."
        }
    }
    $absent = @($FieldMap | Where-Object { $actualHeaders -notcontains $_.Csv } | ForEach-Object { $_.Csv })
    if ($absent.Count -gt 0) {
        Write-Warning "$FileName -- column(s) not in this export, left NULL: $($absent -join ', ')."
    }

    $rowsInFile = 0; $rowsExcluded = 0
    $vehicles = New-Object System.Collections.Generic.HashSet[string]
    $minTs = $null; $maxTs = $null
    $r = 1   # header is row 1 of the file; first data row is row 2
    foreach ($csvRow in $csvRows) {
        $r++
        $rowsInFile++

        # Placeholder vehicles: blank VEHICLE_ID + a known placeholder name.
        if ((Test-BlankCell $csvRow.VEHICLE_ID) -and ($ExcludedVehicleNames -contains $csvRow.VEHICLE_NAME)) {
            $rowsExcluded++
            continue
        }

        # Timestamp: a bad one fails the file (as before), with the row number.
        $tsRaw = [string]$csvRow.TIMESTAMP
        [datetime]$ts = [datetime]::MinValue
        if (-not [datetime]::TryParseExact($tsRaw.Trim(), $GpsTimestampFormat, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$ts)) {
            throw "Row $r -- TIMESTAMP '$tsRaw' doesn't match the expected format '$GpsTimestampFormat'. Nothing from this file was saved."
        }

        $row = @{}
        $row["_SourceRow"] = $r
        foreach ($f in $FieldMap) {
            $row[$f.Db] = ConvertTo-FieldValue -Value $csvRow.($f.Csv) -Kind $f.Kind
        }

        # Identity fields: skipped, never truncated.
        $tooLong = $null
        foreach ($idCol in $IdentityColumns) {
            $v = $row[$idCol]
            $max = $GpsColumnSpec[$idCol].Length
            if ($v -ne [DBNull]::Value -and ([string]$v).Length -gt $max) { $tooLong = "$idCol '$v' exceeds varchar($max)"; break }
        }
        if ($tooLong) {
            Write-Warning "$FileName row $r -- $tooLong. Row skipped rather than truncated, since truncating an identity field risks colliding with a different vehicle's or driver's ID."
            $rowsExcluded++
            continue
        }

        $row["GPSDateTime"] = $ts
        $row["GPSDate"]     = $ts.Date
        $row["GPSTime"]     = $ts.ToString("HH:mm", $Invariant)

        if (-not $minTs -or $ts -lt $minTs) { $minTs = $ts }
        if (-not $maxTs -or $ts -gt $maxTs) { $maxTs = $ts }
        if ($row["VehicleNumber"] -ne [DBNull]::Value) { [void]$vehicles.Add([string]$row["VehicleNumber"]) }
        $rows.Add($row)
    }

    return @{
        Rows         = $rows
        RowsInFile   = $rowsInFile
        RowsExcluded = $rowsExcluded
        Vehicles     = $vehicles.Count
        ScopeStart   = $minTs
        ScopeEnd     = $maxTs
    }
}

function Read-GPSFile {
    <#
    Determines the file's type, then parses it. Returns a PSCustomObject:
    Type ("GPS"), Rows (hashtables keyed by destination column, plus
    _SourceRow), RowsInFile, RowsExcluded, Summary (console text),
    ScopeStart / ScopeEnd (GPSDateTime range for the existing-key lookup).
    Throws on structural problems -- the caller fails the file.
    #>
    param([string]$FilePath)

    $fileName = Split-Path $FilePath -Leaf
    $type = (Get-FileNameInfo $fileName).Type
    if ($type -ne "GPS") {
        throw "Can't tell what kind of file this is: the filename doesn't start with 'GPS Location'."
    }

    $parsed = Read-GPSLocation -FilePath $FilePath -FileName $fileName
    $range = $(if ($parsed.ScopeStart) { "{0:yyyy-MM-dd HH:mm} to {1:yyyy-MM-dd HH:mm}" -f $parsed.ScopeStart, $parsed.ScopeEnd } else { "none" })
    $summary = "Rows={0} Vehicles={1} Timestamps={2}" -f $parsed.RowsInFile, $parsed.Vehicles, $range

    return [PSCustomObject]@{
        Type         = $type
        Rows         = $parsed.Rows
        RowsInFile   = $parsed.RowsInFile
        RowsExcluded = $parsed.RowsExcluded
        Summary      = $summary
        ScopeStart   = $parsed.ScopeStart
        ScopeEnd     = $parsed.ScopeEnd
    }
}

# ----------------------------------------------------------------------------
# Loading helpers -- same as Import-DriverData.ps1 / Import-TruckData.ps1,
# except that truncation and overflow warnings are summarized per column
# (a GPS file has 9-12k rows, so one warning per row could flood the log).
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
    Truncation / overflow warnings are collected per column and written as
    one summary line each (first $MaxDuplicateDetail examples listed).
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
    $issues = [ordered]@{}   # "column|kind" -> list of example strings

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
                    $k = "$name|decimal($($spec.Precision),$($spec.Scale)) overflow, stored as NULL"
                    if (-not $issues.Contains($k)) { $issues[$k] = New-Object System.Collections.Generic.List[string] }
                    $issues[$k].Add("row $($row['_SourceRow']) '$val'")
                    $val = [DBNull]::Value
                }
                else { $val = $num }
            }
            elseif ($spec.Type -eq "int" -and $val -ne [DBNull]::Value) {
                $val = [int]$val
            }
            elseif ($spec.Type -eq "varchar" -and $val -ne [DBNull]::Value) {
                $s = [string]$val
                if ($s.Length -gt $spec.Length) {
                    $k = "$name|longer than varchar($($spec.Length)), truncated"
                    if (-not $issues.Contains($k)) { $issues[$k] = New-Object System.Collections.Generic.List[string] }
                    $issues[$k].Add("row $($row['_SourceRow']) '$s'")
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

    foreach ($k in $issues.Keys) {
        $col, $what = $k -split '\|', 2
        $list = $issues[$k]
        $examples = ($list | Select-Object -First $MaxDuplicateDetail) -join "; "
        $more = $(if ($list.Count -gt $MaxDuplicateDetail) { " ... and $($list.Count - $MaxDuplicateDetail) more" } else { "" })
        Write-Warning "$FileName -- $col $what on $($list.Count) row(s): $examples$more"
    }

    return @{ Table = $dataTable; Duplicates = $duplicates }
}

# ----------------------------------------------------------------------------
# Per-file processing
# ----------------------------------------------------------------------------

function Import-GPSFile {
    param(
        [string]$FilePath,
        [System.Data.SqlClient.SqlConnection]$Connection
    )

    $fileName  = Split-Path $FilePath -Leaf
    $startTime = Get-Date
    $rowsRead = 0; $rowsInserted = 0; $rowsDuplicateDb = 0; $rowsDuplicateFile = 0; $rowsExcluded = 0
    $status = "Success"; $errorMessage = $null
    $type = "Unknown"

    try {
        $parsed = Read-GPSFile -FilePath $FilePath
        $type = $parsed.Type
        $cfg = $FileTypes[$type]
        $rowsRead = $parsed.RowsInFile
        $rowsExcluded = $parsed.RowsExcluded

        Write-Log ("  Type={0} {1}" -f $type, $parsed.Summary)

        if ($rowsRead -eq 0 -or $parsed.Rows.Count -eq 0) {
            $status = "NoData"
        }
        else {
            # Existing keys for this file's GPSDateTime range only -- a single
            # parameterized lookup, no IN-list. (Also catches re-dropped rows
            # with a blank VEHICLE_ID, which the old vehicle IN-list missed.)
            $existingKeys = New-Object System.Collections.Generic.HashSet[string]
            $keyCmd = $Connection.CreateCommand()
            $keyCmd.CommandTimeout = 120
            $keyCmd.CommandText = "SELECT {0} FROM {1} WHERE {2} BETWEEN @ScopeStart AND @ScopeEnd" -f `
                ($cfg.KeyColumns -join ", "), $cfg.Table, $cfg.ScopeColumn
            $null = $keyCmd.Parameters.Add("@ScopeStart", [System.Data.SqlDbType]::DateTime)
            $null = $keyCmd.Parameters.Add("@ScopeEnd", [System.Data.SqlDbType]::DateTime)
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

            Write-Log ("  Existing rows in {0} for {1:yyyy-MM-dd HH:mm}..{2:yyyy-MM-dd HH:mm}: {3}" -f $cfg.Table, $parsed.ScopeStart, $parsed.ScopeEnd, $existingKeys.Count)

            $built = ConvertTo-ImportDataTable -Rows $parsed.Rows -ColumnSpec $cfg.ColumnSpec `
                -KeyColumns $cfg.KeyColumns -ExistingKeys $existingKeys -FileName $fileName
            $dataTable = $built.Table
            foreach ($dup in $built.Duplicates) {
                if ($dup.Type -eq "DatabaseDuplicate") { $rowsDuplicateDb++ } else { $rowsDuplicateFile++ }
            }

            # Duplicates: one summary line per file, plus the first few listed
            # individually. Repeated readings WITHIN a file are routine in the
            # GPS export (a couple of hundred per file), so on their own they
            # log as INFO and don't affect the run status. Rows already in the
            # table (a re-dropped or overlapping file) are a WARNING.
            if ($built.Duplicates.Count -gt 0) {
                $dupMessage = "{0} -- {1} row(s) already in {2} and {3} repeated within the file were skipped." -f `
                    $fileName, $rowsDuplicateDb, $cfg.Table, $rowsDuplicateFile
                if ($rowsDuplicateDb -gt 0) { Write-Warning $dupMessage } else { Write-Log $dupMessage }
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
                    $bulkCopy.BatchSize = 5000
                    $bulkCopy.BulkCopyTimeout = 300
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
    # "~$..." files are Excel lock files for a CSV open on someone's desktop.
    $files = @(if (Test-Path $InputPath -PathType Leaf) {
        Get-Item $InputPath
    }
    else {
        Get-ChildItem -Path $InputPath -Filter "*.csv" -File | Where-Object { $_.Name -notlike '~$*' }
    })
    $kinds = $files | ForEach-Object { Get-GPSFileKind $_.Name } | Group-Object -NoElement
    $kindText = $(if ($files.Count -gt 0) { " (" + (($kinds | ForEach-Object { "$($_.Name) $($_.Count)" }) -join ", ") + ")" } else { "" })
    Write-Log ("Files found: {0}{1}" -f $files.Count, $kindText)

    # --- Import each file ------------------------------------------------
    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null
    $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))

        $result = Import-GPSFile -FilePath $file.FullName -Connection $connection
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
