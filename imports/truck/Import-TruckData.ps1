<#
.SYNOPSIS
    Imports PNet "Vehicle Management" CSV exports into dbo.PNetTruckData.

.DESCRIPTION
    Rebuilt on the same pattern as Import-DriverData.ps1 / Import-FuelTaxData.ps1
    ("new format"):
      - Column spec drives the DataTable types, SqlBulkCopy column
        mappings, rounding to scale, decimal/int-overflow clamping and
        varchar truncation (ConvertTo-ImportDataTable).
      - Dedup key (VehicleNumber, StartDateTime) is looked up with one
        parameterized query scoped to the file's StartDate range (no
        IN-lists), using the same normalized-key matching as the Fuel and
        Driver imports (Get-RowKey).
      - Logs through the shared Task framework (Task 15): every log line to
        TaskExecutionLog (and the console), Start/End Task rows in
        TaskDetails, and the run result in TaskHeader (OK / WARNING /
        FAILED). Exit code 0 only when OK.
        *** dbo.ImportLog / ImportLogDuplicates are NO LONGER USED by this
        import *** -- that was the old format. They're still used by the GPS
        import; leave those tables and grants alone.
      - Moves processed files to Processed, failed files to Failed, with a
        yyyyMMdd_HHmmss_ prefix (existing prefixes stripped on retry).
      - Numeric blanks are zero-filled; text and date blanks stay NULL.

    Source-specific handling kept from the original Truck import:
      - Duration columns are H:MM:SS strings ("4:16:37") -> *Seconds ints,
        with *Minutes derived (rounded). Hours can exceed 24 ("31:49:34")
        on a multi-day export -- parsed directly, not via [TimeSpan], which
        rejects hours > 23 (the old script stored those as 0).
      - Percent columns arrive as "45.04%" strings -- % stripped.
      - OrgUnit -> VehicleType: plain ("Day Cabs"), comma-compound
        ("Cooney Transport Ltd., Day Cabs, Company Owned, ...") and
        hyphen-compound ("Cooney Transport Ltd. - Day Cabs - ...") styles
        are all handled; company-name-only -> NULL silently; anything else
        -> warning + truncated to 10.
      - VEHICLE_ID not purely numeric ("Test", "Dodge") or longer than 6
        characters -> row skipped with a warning, never truncated (identity
        field).
      - A START_TIME that can't be parsed -> row skipped with a warning
        (it's half of the dedup key).
      - Metric counterparts: gallons -> litres (x 3.785411784), MPG ->
        L/100km (235.214583 / MPG, 0 when MPG is 0), miles -> km
        (x 1.609344), brake applications per mile -> per km (/ 1.609344).
      - MovingFuelEconomy is stored as text (varchar(100)); its L/100km is
        derived from a parsed copy.

    *** REQUIRES ***
      - PNetTruckData_Create.sql / PNetTruckData_Index.sql run once (table
        schema is unchanged).
      - A TaskHeader row for TaskNumber 15 created before the first run
        (UpdateTaskHeaderStatus raises an error without it).
      - $TaskSqlPassword below set to the real TaskUser password.
      - Network access from the machine running this script to SQL1 as
        TaskUser (logging uses .NET SqlClient; no sqlcmd.exe needed).

.PARAMETER InputPath
    Path to a single CSV file OR a folder to scan for *.csv files. Day Cabs,
    Bunks and Owner Operators exports can all sit in the same folder --
    VehicleType comes from each row's OrgUnit, not the filename.

.PARAMETER VehicleCompany
    3-character company code written to every row. Defaults to "CTL".

.PARAMETER ArchivePath
    Where successfully processed files are moved. Defaults to C:\Imports\Truck\Processed.

.PARAMETER ErrorPath
    Where files that fail to process are moved. Defaults to C:\Imports\Truck\Failed.

.PARAMETER ConfigPath
    Path to the DPAPI-encrypted credential file for import_svc. Defaults to
    C:\Imports\sqlcred.xml.

.PARAMETER SqlServer
    SQL Server instance name (the data-load target, not the Task logging
    server). Defaults to "CnySQL1".

.PARAMETER Database
    Target database. Defaults to DBA.

.EXAMPLE
    .\Import-TruckData.ps1
    Imports every Vehicle Management CSV in C:\Imports\Truck.

.EXAMPLE
    .\Import-TruckData.ps1 -InputPath "C:\Imports\Truck\Vehicle_Management-Tanks__Day_Cabs__July_22_2026.csv"
#>

[CmdletBinding()]
param(
    [string]$InputPath = "C:\Imports\Truck",

    [string]$VehicleCompany = "CTL",

    [string]$ArchivePath = "C:\Imports\Truck\Processed",

    [string]$ErrorPath = "C:\Imports\Truck\Failed",

    [string]$ConfigPath = "C:\Imports\sqlcred.xml",

    [string]$SqlServer = "CnySQL1",

    [string]$Database = "DBA"
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task logging configuration (shared Task framework -- see Import-DriverData.ps1
# / Import-FuelTaxData.ps1). The data load itself uses import_svc
# (-ConfigPath) against -SqlServer; these settings are only for the Task
# tables on SQL1.
# ----------------------------------------------------------------------------

$TaskNumber      = 15
$Description     = "ImportTruckData"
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
# Destination schema -- keep in sync with PNetTruckData_Create.sql (all 72
# non-identity columns). The spec drives the DataTable column types, the
# SqlBulkCopy column mappings, rounding to scale, decimal/int-overflow
# clamping, and varchar truncation.
# ----------------------------------------------------------------------------

$TruckColumnSpec = [ordered]@{
    "VehicleNumber"                 = @{ Type = "varchar"; Length = 6 }
    "VehicleCompany"                = @{ Type = "varchar"; Length = 3 }
    "VehicleType"                   = @{ Type = "varchar"; Length = 10 }
    "StartDateTime"                 = @{ Type = "datetime" }
    "StartDate"                     = @{ Type = "date" }
    "EndDateTime"                   = @{ Type = "datetime" }
    "EndDate"                       = @{ Type = "date" }
    "OdometerStart"                 = @{ Type = "decimal"; Precision = 10; Scale = 1 }
    "OdometerStartKm"               = @{ Type = "decimal"; Precision = 10; Scale = 1 }
    "OdometerEnd"                   = @{ Type = "decimal"; Precision = 10; Scale = 1 }
    "OdometerEndKm"                 = @{ Type = "decimal"; Precision = 10; Scale = 1 }
    "MilesCalculated"               = @{ Type = "decimal"; Precision = 8; Scale = 1 }
    "KilometersCalculated"          = @{ Type = "decimal"; Precision = 8; Scale = 1 }
    "FuelG"                         = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "FuelL"                         = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "MovingFuelUsedGallons"         = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "MovingFuelUsedLitres"          = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "PTOFuelG"                      = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "PTOFuelL"                      = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "ShortIdleFuelG"                = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "ShortIdleFuelL"                = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "LongIdleFuelG"                 = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "LongIdleFuelL"                 = @{ Type = "decimal"; Precision = 8; Scale = 3 }
    "FuelEconomyMPG"                = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "FuelEconomyL100km"             = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "MovingFuelEconomyMPG"          = @{ Type = "varchar"; Length = 100 }
    "MovingFuelEconomyL100km"       = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "TopGearFuelEconomyMPG"         = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "TopGearFuelEconomyL100km"      = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "CruiseFuelEconomyMPG"          = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "CruiseFuelEconomyL100km"       = @{ Type = "decimal"; Precision = 8; Scale = 2 }
    "MovingTimeSeconds"             = @{ Type = "int" }
    "MovingTimeMinutes"             = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "MovingTimePercent"             = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "EngineTimeSeconds"             = @{ Type = "int" }
    "EngineTimeMinutes"             = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "EngineTimePercent"             = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "ShortIdleTimeSeconds"          = @{ Type = "int" }
    "ShortIdleTimeMinutes"          = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "ShortIdlePercent"              = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "LongIdleTimeSeconds"           = @{ Type = "int" }
    "LongIdleTimeMinutes"           = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "LongIdlePercent"               = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "TotalIdleTimeSeconds"          = @{ Type = "int" }
    "TotalIdleTimeMinutes"          = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "TotalIdlePercent"              = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "PTOTimeSeconds"                = @{ Type = "int" }
    "PTOTimeMinutes"                = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "PTOPercent"                    = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "OverSpeedTimeSeconds"          = @{ Type = "int" }
    "OverSpeedTimeMinutes"          = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "OverSpeedPercent"              = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "ExcessSpeedTimeSeconds"        = @{ Type = "int" }
    "ExcessSpeedTimeMinutes"        = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "ExcessSpeedPercent"            = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "OverRpmTimeSeconds"            = @{ Type = "int" }
    "OverRpmTimeMinutes"            = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "OverRpmPercent"                = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "TopGearTimeSeconds"            = @{ Type = "int" }
    "TopGearTimeMinutes"            = @{ Type = "decimal"; Precision = 5; Scale = 0 }
    "TopGearTimePercent"            = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "CruiseTimePercent"             = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "BrakeApplications"             = @{ Type = "int" }
    "BrakeAppliedMile"              = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "BrakeAppliedKm"                = @{ Type = "decimal"; Precision = 5; Scale = 2 }
    "SeatBeltPercent"               = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "SeatBeltReportedPercent"       = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "FuelLevel1Percent"             = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "FuelLevel2Percent"             = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "ExhaustFuelTankLevelPercent"   = @{ Type = "decimal"; Precision = 6; Scale = 2 }
    "Notes"                         = @{ Type = "varchar"; Length = 500 }
    "ImportDateTime"                = @{ Type = "datetime" }
}

# VehicleNumber is an identity field -- rows whose ID won't fit are skipped,
# not truncated (same reasoning as the Fuel/Driver imports).
$VehicleNumberMaxLength = 6

# OrgUnit (source) -> VehicleType (dest, varchar(10)). Short codes where the
# source name doesn't fit.
$VehicleTypeMap = @{
    "Day Cabs"        = "Day Cabs"
    "Bunks"           = "Bunks"
    "Owner Operators" = "Broker"
    "Maintenance"     = "Maint"     # 11 chars, doesn't fit varchar(10)
    "Training Unit"   = "Training"  # 13 chars, doesn't fit varchar(10)
}

# Used to tell "legitimate OrgUnit with no category segment yet" apart from
# "genuinely unrecognized OrgUnit" in Get-VehicleType.
$KnownCompanyName = "Cooney Transport Ltd."

# --- Vehicle Management CSV field handling ---------------------------------
# Direct mappings. Kind drives the conversion of the raw CSV string:
#   Text     - passed through as-is (blank -> NULL)
#   Decimal  - parsed as decimal (blank/unparseable -> 0)
#   Int      - parsed as int (blank/unparseable -> 0)
#   Percent  - trailing % stripped, then decimal
#   Duration - "H:MM:SS" -> total whole seconds (int)
# VEHICLE_ID, OrgUnit, START_TIME and END_TIME are handled separately
# (identity / lookup / date logic). Not mapped, intentionally: VEHICLE_NAME
# (redundant with VEHICLE_ID) and Tag (blank in every sample seen so far).
$FieldMap = @(
    @{ Csv = "ODOMETER_START";                Db = "OdometerStart";               Kind = "Decimal" }
    @{ Csv = "ODOMETER_END";                  Db = "OdometerEnd";                 Kind = "Decimal" }
    @{ Csv = "DISTANCE";                      Db = "MilesCalculated";             Kind = "Decimal" }
    @{ Csv = "FUEL_USED";                     Db = "FuelG";                       Kind = "Decimal" }
    @{ Csv = "FuelEconomy";                   Db = "FuelEconomyMPG";              Kind = "Decimal" }
    @{ Csv = "MovingFuelUsed";                Db = "MovingFuelUsedGallons";       Kind = "Decimal" }
    @{ Csv = "MovingFuelEconomy";             Db = "MovingFuelEconomyMPG";        Kind = "Text" }
    @{ Csv = "CruisePct";                     Db = "CruiseTimePercent";           Kind = "Percent" }
    @{ Csv = "CruiseFuelEconomy";             Db = "CruiseFuelEconomyMPG";        Kind = "Decimal" }
    @{ Csv = "TOP_GEAR_TIME";                 Db = "TopGearTimeSeconds";          Kind = "Duration" }
    @{ Csv = "TopGearPct";                    Db = "TopGearTimePercent";          Kind = "Percent" }
    @{ Csv = "TopGearFuelEconomy";            Db = "TopGearFuelEconomyMPG";       Kind = "Decimal" }
    @{ Csv = "ENGINE_TIME";                   Db = "EngineTimeSeconds";           Kind = "Duration" }
    @{ Csv = "EnginePct";                     Db = "EngineTimePercent";           Kind = "Percent" }
    @{ Csv = "MOVING_TIME";                   Db = "MovingTimeSeconds";           Kind = "Duration" }
    @{ Csv = "MovingPct";                     Db = "MovingTimePercent";           Kind = "Percent" }
    @{ Csv = "LONG_IDLE_TIME";                Db = "LongIdleTimeSeconds";         Kind = "Duration" }
    @{ Csv = "LONG_IDLE_FUEL_USED";           Db = "LongIdleFuelG";               Kind = "Decimal" }
    @{ Csv = "LongIdlePct";                   Db = "LongIdlePercent";             Kind = "Percent" }
    @{ Csv = "SHORT_IDLE_TIME";               Db = "ShortIdleTimeSeconds";        Kind = "Duration" }
    @{ Csv = "SHORT_IDLE_FUEL_USED";          Db = "ShortIdleFuelG";              Kind = "Decimal" }
    @{ Csv = "ShortIdlePct";                  Db = "ShortIdlePercent";            Kind = "Percent" }
    @{ Csv = "TOTAL_IDLE_TIME";               Db = "TotalIdleTimeSeconds";        Kind = "Duration" }
    @{ Csv = "TOTAL_IDLE_PCT";                Db = "TotalIdlePercent";            Kind = "Percent" }
    @{ Csv = "PTO_TIME";                      Db = "PTOTimeSeconds";              Kind = "Duration" }
    @{ Csv = "PTO_FUEL_USED";                 Db = "PTOFuelG";                    Kind = "Decimal" }
    @{ Csv = "PTOPct";                        Db = "PTOPercent";                  Kind = "Percent" }
    @{ Csv = "OVER_SPEED_TIME";               Db = "OverSpeedTimeSeconds";        Kind = "Duration" }
    @{ Csv = "OverSpeedPct";                  Db = "OverSpeedPercent";            Kind = "Percent" }
    @{ Csv = "EXCESS_SPEED_TIME";             Db = "ExcessSpeedTimeSeconds";      Kind = "Duration" }
    @{ Csv = "ExcessSpeedPct";                Db = "ExcessSpeedPercent";          Kind = "Percent" }
    @{ Csv = "OVER_RPM_TIME";                 Db = "OverRpmTimeSeconds";          Kind = "Duration" }
    @{ Csv = "OverRpmPct";                    Db = "OverRpmPercent";              Kind = "Percent" }
    @{ Csv = "SeatBeltPct";                   Db = "SeatBeltPercent";             Kind = "Percent" }
    @{ Csv = "SeatBeltReported";              Db = "SeatBeltReportedPercent";     Kind = "Percent" }
    @{ Csv = "BRAKE_APPLICATIONS";            Db = "BrakeApplications";           Kind = "Int" }
    @{ Csv = "BrakePerDistance";              Db = "BrakeAppliedMile";            Kind = "Decimal" }
    @{ Csv = "FUEL_LEVEL_1_PCT";              Db = "FuelLevel1Percent";           Kind = "Percent" }
    @{ Csv = "FUEL_LEVEL_2_PCT";              Db = "FuelLevel2Percent";           Kind = "Percent" }
    @{ Csv = "EXHAUST_FUEL_TANK_LEVEL_PCT";   Db = "ExhaustFuelTankLevelPercent"; Kind = "Percent" }
    @{ Csv = "Notes";                         Db = "Notes";                       Kind = "Text" }
)
$TruckRequiredHeaders = @("VEHICLE_ID", "OrgUnit", "START_TIME", "END_TIME")
# Headers known to be in the export but deliberately not imported.
$TruckIgnoredHeaders  = @("VEHICLE_NAME", "Tag")

# *Seconds columns that also get a derived *Minutes column (rounded).
$SecondsToMinutesColumns = @(
    "TopGearTimeSeconds", "EngineTimeSeconds", "MovingTimeSeconds",
    "LongIdleTimeSeconds", "ShortIdleTimeSeconds", "TotalIdleTimeSeconds",
    "PTOTimeSeconds", "OverSpeedTimeSeconds", "ExcessSpeedTimeSeconds",
    "OverRpmTimeSeconds"
)

# Gallons -> litres (x 3.785411784).
$GallonsToLitresPairs = [ordered]@{
    "FuelG"                 = "FuelL"
    "PTOFuelG"              = "PTOFuelL"
    "ShortIdleFuelG"        = "ShortIdleFuelL"
    "LongIdleFuelG"         = "LongIdleFuelL"
    "MovingFuelUsedGallons" = "MovingFuelUsedLitres"
}

# MPG -> L/100km (235.214583 / MPG). MovingFuelEconomyMPG is text, so its
# L/100km is handled separately from a parsed copy.
$MpgToL100kmPairs = [ordered]@{
    "FuelEconomyMPG"        = "FuelEconomyL100km"
    "TopGearFuelEconomyMPG" = "TopGearFuelEconomyL100km"
    "CruiseFuelEconomyMPG"  = "CruiseFuelEconomyL100km"
}

# Miles -> km (x 1.609344).
$MilesToKmDistancePairs = [ordered]@{
    "OdometerStart"   = "OdometerStartKm"
    "OdometerEnd"     = "OdometerEndKm"
    "MilesCalculated" = "KilometersCalculated"
}

# Per-mile rate -> per-km rate (/ 1.609344).
$MilesRateToKmRatePairs = [ordered]@{
    "BrakeAppliedMile" = "BrakeAppliedKm"
}

# Per-type settings used by the shared load path (same shape as the Fuel /
# Driver imports' $FileTypes).
$FileTypes = @{
    "Truck" = @{
        ImportName  = "TruckData"
        Label       = "Vehicle Management"
        Table       = "dbo.PNetTruckData"
        ColumnSpec  = $TruckColumnSpec
        ScopeColumn = "StartDate"
        KeyColumns  = @("VehicleNumber", "StartDateTime")
    }
}

# ----------------------------------------------------------------------------
# Credential handling (DPAPI, same pattern as GPS / Fuel / Driver imports)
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
    return ("Vehicle {0} @ {1:yyyy-MM-dd HH:mm} (row {2})" -f $Row["VehicleNumber"], $Row["StartDateTime"], $Row["_SourceRow"])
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
    # Blank / unparseable -> 0 (zero-fill convention).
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
    # "45.04%" -> 45.04. Blank / unparseable -> 0.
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
    if ($d -gt [int]::MaxValue -or $d -lt [int]::MinValue) { return [int]0 }
    return [int][Math]::Round($d, 0, [MidpointRounding]::AwayFromZero)
}

function ConvertTo-Seconds {
    # "H:MM:SS" -> total whole seconds. Hours may exceed 23 ("31:49:34" on
    # a multi-day export), which [TimeSpan]::TryParse rejects -- so the
    # parts are parsed directly. Blank / unparseable -> 0.
    param([object]$Value)
    if (Test-BlankCell $Value) { return [int]0 }
    $s = ([string]$Value).Trim()
    if ($s -match '^(\d+):(\d{1,2}):(\d{1,2})$') {
        $total = [long]$Matches[1] * 3600 + [long]$Matches[2] * 60 + [long]$Matches[3]
        if ($total -le [int]::MaxValue) { return [int]$total }
    }
    return [int]0
}

function ConvertTo-TextValue {
    # Blank -> DBNull; everything else trimmed text.
    param([object]$Value)
    if (Test-BlankCell $Value) { return [DBNull]::Value }
    return ([string]$Value).Trim()
}

function ConvertTo-FieldValue {
    param([object]$Value, [string]$Kind)
    switch ($Kind) {
        "Decimal"  { return ConvertTo-DecimalValue $Value }
        "Int"      { return ConvertTo-IntValue $Value }
        "Percent"  { return ConvertTo-PercentDecimal $Value }
        "Duration" { return ConvertTo-Seconds $Value }
        default    { return ConvertTo-TextValue $Value }
    }
}

function ConvertTo-DateTimeValue {
    # PNet export timestamps ("1/22/2026 0:11"). Returns $null if unreadable.
    param([object]$Value)
    if (Test-BlankCell $Value) { return $null }
    [datetime]$d = [datetime]::MinValue
    if ([datetime]::TryParse(([string]$Value).Trim(), $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { return $d }
    return $null
}

function ConvertTo-Litres {
    param([object]$GallonsValue)
    if ($null -eq $GallonsValue -or $GallonsValue -eq [DBNull]::Value) { return [decimal]0 }
    return [Math]::Round([decimal]$GallonsValue * [decimal]3.785411784, 3)
}

function ConvertTo-L100km {
    # L/100km = 235.214583 / MPG(US gallons). 0 when MPG is 0.
    param([object]$MpgValue)
    if ($null -eq $MpgValue -or $MpgValue -eq [DBNull]::Value) { return [decimal]0 }
    [decimal]$mpg = [decimal]$MpgValue
    if ($mpg -eq 0) { return [decimal]0 }
    return [Math]::Round([decimal]235.214583 / $mpg, 2)
}

function ConvertTo-Kilometers {
    # 1 mile = 1.609344 km.
    param([object]$MilesValue)
    if ($null -eq $MilesValue -or $MilesValue -eq [DBNull]::Value) { return [decimal]0 }
    return [Math]::Round([decimal]$MilesValue * [decimal]1.609344, 1)
}

function ConvertTo-PerKmRate {
    param([object]$PerMileValue)
    if ($null -eq $PerMileValue -or $PerMileValue -eq [DBNull]::Value) { return [decimal]0 }
    return [Math]::Round([decimal]$PerMileValue / [decimal]1.609344, 2)
}

function Get-DecimalColumnMax {
    param([int]$Precision, [int]$Scale)
    $intPart = "9" * ($Precision - $Scale)
    $str = if ($Scale -gt 0) { "$intPart." + ("9" * $Scale) } else { $intPart }
    return [decimal]::Parse($str, $Invariant)
}

function Get-VehicleType {
    param([object]$OrgUnit)
    if (Test-BlankCell $OrgUnit) { return [DBNull]::Value }

    $trimmed = ([string]$OrgUnit).Trim()

    # Plain style: OrgUnit is exactly the category.
    if ($VehicleTypeMap.ContainsKey($trimmed)) { return $VehicleTypeMap[$trimmed] }

    # Compound styles: comma-separated or space-hyphen-space separated; the
    # category can sit in any segment, so check every one.
    $segments = $trimmed -split "\s*,\s*|\s+-\s+"
    foreach ($segment in $segments) {
        $seg = $segment.Trim()
        if ($VehicleTypeMap.ContainsKey($seg)) { return $VehicleTypeMap[$seg] }
    }

    # Company name only: legitimate, just not categorized yet -> NULL, no warning.
    if ($trimmed -like "*$KnownCompanyName*") { return [DBNull]::Value }

    Write-Warning "Unrecognized OrgUnit value '$trimmed' -- no known category found and it doesn't contain the expected company name. Truncating to 10 chars. Add the correct category to `$VehicleTypeMap if this recurs."
    return $trimmed.Substring(0, [Math]::Min(10, $trimmed.Length))
}

function Get-FileNameInfo {
    # File type from the filename, after stripping any yyyyMMdd_HHmmss_
    # retry prefixes: Vehicle_Management-<group>_<Month>_<DD>_<YYYY>.csv.
    param([string]$FileName)
    $base = [IO.Path]::GetFileNameWithoutExtension($FileName) -replace '^(\d{8}_\d{6}_)+', ''
    $info = @{ Type = $null }
    if ($base -match '(?i)^Vehicle[ _]?Management') { $info.Type = "Truck" }
    return $info
}

function Get-TruckFileKind {
    param([string]$FileName)
    $t = (Get-FileNameInfo $FileName).Type
    if ($t) { return $t } else { return "Unknown" }
}

# ----------------------------------------------------------------------------
# CSV parsing -- no database access here (kept separate so it can be tested
# against a sample file without a database)
# ----------------------------------------------------------------------------

function Read-VehicleManagement {
    param([string]$FilePath, [string]$FileName)

    $csvRows = @(Import-Csv -Path $FilePath)
    $rows = New-Object System.Collections.Generic.List[hashtable]
    if ($csvRows.Count -eq 0) {
        return @{ Rows = $rows; RowsInFile = 0; RowsExcluded = 0; Vehicles = 0; ScopeStart = $null; ScopeEnd = $null }
    }

    # --- Check headers ---------------------------------------------------
    $actualHeaders = @($csvRows[0].PSObject.Properties | ForEach-Object { $_.Name })
    $missing = @($TruckRequiredHeaders | Where-Object { $actualHeaders -notcontains $_ })
    if ($missing.Count -gt 0) { throw "Required column(s) missing from the CSV header: $($missing -join ', ')." }
    $known = @($TruckRequiredHeaders) + @($TruckIgnoredHeaders) + @($FieldMap | ForEach-Object { $_.Csv })
    foreach ($h in $actualHeaders) {
        if ($known -notcontains $h) {
            Write-Warning "$FileName -- unrecognized column header '$h' ignored. Add it to `$FieldMap if it should be imported."
        }
    }
    $absent = @($FieldMap | Where-Object { $actualHeaders -notcontains $_.Csv } | ForEach-Object { $_.Csv })
    if ($absent.Count -gt 0) {
        Write-Warning "$FileName -- column(s) not in this export, zero-filled / left NULL: $($absent -join ', ')."
    }

    $rowsInFile = 0; $rowsExcluded = 0
    $vehicles = New-Object System.Collections.Generic.HashSet[string]
    $minDate = $null; $maxDate = $null
    $r = 1   # header is row 1 of the file; first data row is row 2
    foreach ($csvRow in $csvRows) {
        $r++
        $rowsInFile++

        $vehicleRaw = $csvRow.VEHICLE_ID
        $startRaw   = $csvRow.START_TIME

        # Real vehicle IDs are purely numeric (814, 2001...). "Test",
        # "Dodge" etc. are placeholder rows in the source, not vehicles.
        $vehicle = $(if (Test-BlankCell $vehicleRaw) { "" } else { ([string]$vehicleRaw).Trim() })
        if ($vehicle -notmatch '^\d+$') {
            Write-Warning "$FileName row $r -- Vehicle ID '$vehicleRaw' @ $startRaw is not a valid number. Row skipped (likely a test/placeholder entry in the source data)."
            $rowsExcluded++
            continue
        }
        # Identity field -- skipped, not truncated.
        if ($vehicle.Length -gt $VehicleNumberMaxLength) {
            Write-Warning "$FileName row $r -- Vehicle ID '$vehicle' @ $startRaw exceeds varchar($VehicleNumberMaxLength). Row skipped rather than truncated, since truncating an identity field risks colliding with a different vehicle's ID."
            $rowsExcluded++
            continue
        }

        $start = ConvertTo-DateTimeValue $startRaw
        if ($null -eq $start) {
            Write-Warning "$FileName row $r -- Vehicle $vehicle has a blank or unreadable START_TIME ('$startRaw'). Row skipped (it's part of the dedup key)."
            $rowsExcluded++
            continue
        }
        $end = ConvertTo-DateTimeValue $csvRow.END_TIME

        $row = @{}
        $row["_SourceRow"]     = $r
        $row["VehicleNumber"]  = $vehicle
        $row["VehicleCompany"] = $VehicleCompany
        $row["VehicleType"]    = Get-VehicleType $csvRow.OrgUnit
        $row["StartDateTime"]  = $start
        $row["StartDate"]      = $start.Date
        $row["EndDateTime"]    = $(if ($end) { $end } else { [DBNull]::Value })
        $row["EndDate"]        = $(if ($end) { $end.Date } else { [DBNull]::Value })

        foreach ($f in $FieldMap) {
            $row[$f.Db] = ConvertTo-FieldValue -Value $csvRow.($f.Csv) -Kind $f.Kind
        }

        # Derived columns.
        foreach ($secCol in $SecondsToMinutesColumns) {
            $row[($secCol -replace "Seconds$", "Minutes")] = [Math]::Round([decimal]$row[$secCol] / 60, 0, [MidpointRounding]::AwayFromZero)
        }
        foreach ($g in $GallonsToLitresPairs.Keys)    { $row[$GallonsToLitresPairs[$g]]    = ConvertTo-Litres $row[$g] }
        foreach ($m in $MpgToL100kmPairs.Keys)        { $row[$MpgToL100kmPairs[$m]]        = ConvertTo-L100km $row[$m] }
        $row["MovingFuelEconomyL100km"] = ConvertTo-L100km (ConvertTo-DecimalValue $csvRow.MovingFuelEconomy)
        foreach ($mi in $MilesToKmDistancePairs.Keys) { $row[$MilesToKmDistancePairs[$mi]] = ConvertTo-Kilometers $row[$mi] }
        foreach ($rc in $MilesRateToKmRatePairs.Keys) { $row[$MilesRateToKmRatePairs[$rc]] = ConvertTo-PerKmRate $row[$rc] }

        if (-not $minDate -or $start.Date -lt $minDate) { $minDate = $start.Date }
        if (-not $maxDate -or $start.Date -gt $maxDate) { $maxDate = $start.Date }
        [void]$vehicles.Add($vehicle)
        $rows.Add($row)
    }

    return @{
        Rows         = $rows
        RowsInFile   = $rowsInFile
        RowsExcluded = $rowsExcluded
        Vehicles     = $vehicles.Count
        ScopeStart   = $minDate
        ScopeEnd     = $maxDate
    }
}

function Read-TruckFile {
    <#
    Determines the file's type, then parses it. Returns a PSCustomObject:
    Type ("Truck"), Rows (hashtables keyed by destination column, plus
    _SourceRow), RowsInFile, RowsExcluded, Summary (console text),
    ScopeStart / ScopeEnd (StartDate range for the existing-key lookup).
    Throws on structural problems -- the caller fails the file.
    #>
    param([string]$FilePath)

    $fileName = Split-Path $FilePath -Leaf
    $type = (Get-FileNameInfo $fileName).Type
    if ($type -ne "Truck") {
        throw "Can't tell what kind of file this is: the filename doesn't start with 'Vehicle_Management'."
    }

    $parsed = Read-VehicleManagement -FilePath $FilePath -FileName $fileName
    $range = $(if ($parsed.ScopeStart) { "{0:yyyy-MM-dd} to {1:yyyy-MM-dd}" -f $parsed.ScopeStart, $parsed.ScopeEnd } else { "none" })
    $summary = "Rows={0} Vehicles={1} StartDates={2}" -f $parsed.RowsInFile, $parsed.Vehicles, $range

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
# Loading helpers -- identical to Import-DriverData.ps1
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
                    Write-Warning "Vehicle $($row['VehicleNumber']) (row $($row['_SourceRow'])) in $FileName -- $name value '$val' exceeds decimal($($spec.Precision),$($spec.Scale)) capacity, clamped to 0. Check the source file."
                    $num = [decimal]0
                }
                $val = $num
            }
            elseif ($spec.Type -eq "int" -and $val -ne [DBNull]::Value) {
                $num = [Math]::Round([decimal]$val, 0, [MidpointRounding]::AwayFromZero)
                if ($num -gt [int]::MaxValue -or $num -lt [int]::MinValue) {
                    Write-Warning "Vehicle $($row['VehicleNumber']) (row $($row['_SourceRow'])) in $FileName -- $name value '$val' exceeds int capacity, clamped to 0. Check the source file."
                    $num = 0
                }
                $val = [int]$num
            }
            elseif ($spec.Type -eq "varchar" -and $val -ne [DBNull]::Value) {
                $s = [string]$val
                if ($s.Length -gt $spec.Length) {
                    Write-Warning "Vehicle $($row['VehicleNumber']) (row $($row['_SourceRow'])) in $FileName -- $name value '$s' (length $($s.Length)) exceeds varchar($($spec.Length)), truncated to '$($s.Substring(0, $spec.Length))'."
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

function Import-TruckFile {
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
        $parsed = Read-TruckFile -FilePath $FilePath
        $type = $parsed.Type
        $cfg = $FileTypes[$type]
        $rowsRead = $parsed.RowsInFile
        $rowsExcluded = $parsed.RowsExcluded

        Write-Log ("  Type={0} {1}" -f $type, $parsed.Summary)

        if ($rowsRead -eq 0 -or $parsed.Rows.Count -eq 0) {
            $status = "NoData"
        }
        else {
            # Existing keys for this file's StartDate range only -- a single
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

            Write-Log ("  Existing rows in {0} for {1:yyyy-MM-dd}..{2:yyyy-MM-dd}: {3}" -f $cfg.Table, $parsed.ScopeStart, $parsed.ScopeEnd, $existingKeys.Count)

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
    # "~$..." files are Excel lock files for a CSV open on someone's desktop.
    $files = @(if (Test-Path $InputPath -PathType Leaf) {
        Get-Item $InputPath
    }
    else {
        Get-ChildItem -Path $InputPath -Filter "*.csv" -File | Where-Object { $_.Name -notlike '~$*' }
    })
    $kinds = $files | ForEach-Object { Get-TruckFileKind $_.Name } | Group-Object -NoElement
    $kindText = $(if ($files.Count -gt 0) { " (" + (($kinds | ForEach-Object { "$($_.Name) $($_.Count)" }) -join ", ") + ")" } else { "" })
    Write-Log ("Files found: {0}{1}" -f $files.Count, $kindText)

    # --- Import each file ------------------------------------------------
    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null
    $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))

        $result = Import-TruckFile -FilePath $file.FullName -Connection $connection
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
