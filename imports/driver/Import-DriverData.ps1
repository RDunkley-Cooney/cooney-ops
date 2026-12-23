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
      - Logs through the shared import module C:\Imports\Lib\CooneyImport.psm1
        (Task 14, 2026-12-02): every log line to TaskExecutionLog (and the
        console), Start/End Task rows in TaskDetails, the run result in
        TaskHeader (OK / WARNING / FAILED), one FeedRun row per CSV (rows read /
        inserted / duplicate / rejected / skipped, SHA-256) and the rejected
        rows with their reason (FeedRowException). TaskUser comes from the
        DPAPI file -TaskCredentialPath; no password in this script.
        Exit code 0 only when OK.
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
      - C:\Imports\Lib\CooneyImport.psm1 and C:\Imports\taskcred.xml (the
        shared module and the TaskUser credential, made by the account the
        scheduled task runs as).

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

    [string]$Database = "DBA",

    [string]$LibPath = "C:\Imports\Lib\CooneyImport.psm1",       # shared import framework

    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"        # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task 14 (logging through CooneyImport). The data load itself uses import_svc (-ConfigPath) against -SqlServer.
# ----------------------------------------------------------------------------

$TaskNumber  = 14
$Description = "ImportDriverData"

# Duplicate rows are summarized per file; this many are also listed one by one.
$MaxDuplicateDetail = 10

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
# Shared import framework (2026-12-02): logging, Task status, file moves, the per-file log, FeedRun counts and
# rejected rows live in C:\Imports\Lib\CooneyImport.psm1 (-LibPath). See that file's header. Until Start-ImportTask
# runs (e.g. when this script is dot-sourced to test the parser), Write-Log only writes to the console.
# ----------------------------------------------------------------------------

if (-not (Test-Path -LiteralPath $LibPath)) { throw "Shared import module not found at $LibPath (copy imports\lib\CooneyImport.psm1 there)." }
Import-Module $LibPath -Force -DisableNameChecking
Initialize-ImportTask -TaskNumber $TaskNumber -Description $Description -TaskCredentialPath $TaskCredentialPath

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

    # 2026-11-04: a value without the company name still loses stray leading
    # punctuation (".Prescott" -> "Prescott"), so one terminal never shows twice.
    $cleaned = $trimmed.TrimStart(' ', '.', ',', '-')
    if (-not $cleaned) { return [DBNull]::Value }
    Write-Warning "terminalName value '$trimmed' doesn't start with the expected company name ('$KnownCompanyName') -- stored as '$cleaned'. Update Get-Terminal if the source format has changed."
    return $cleaned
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
        Add-RowException -SourceRow $Row -FieldName "driverId" -ErrorCode "NO_DRIVER_ID" -ErrorText "Blank driverId ($Context)"
        return $null
    }
    $id = ([string]$id).Trim()
    if ($id.Length -gt $DriverIDAlphaMaxLength) {
        Write-Warning "$FileName row $Row -- driverId '$id' exceeds varchar($DriverIDAlphaMaxLength) capacity. Row skipped rather than truncated, since truncating an identity field risks colliding with a different driver's ID."
        Add-RowException -SourceRow $Row -RecordKey $id -FieldName "driverId" -OriginalValue $id -ErrorCode "DRIVER_ID_TOO_LONG" `
            -ErrorText "driverId longer than $DriverIDAlphaMaxLength characters ($Context)"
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
        return @{ Rows = $rows; RowsInFile = 0; RowsExcluded = 0; RowsTest = 0 }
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

    $rowsInFile = 0; $rowsExcluded = 0; $rowsTest = 0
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
            $rowsExcluded++; $rowsTest++         # FeedRun: Skipped (expected), not Rejected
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

    return @{ Rows = $rows; RowsInFile = $rowsInFile; RowsExcluded = $rowsExcluded; RowsTest = $rowsTest }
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
    Add-ImportDataDay $reportDate                   # FeedRun DataFrom / DataTo: the day the summary is for (2026-12-02)
    $parsed = Read-DriverSummary -FilePath $FilePath -ReportDate $reportDate -FileName $fileName
    $summary = "ReportDate={0} Drivers={1}" -f $reportDate.ToString("yyyy-MM-dd"), $parsed.RowsInFile

    return [PSCustomObject]@{
        Type         = $type
        Rows         = $parsed.Rows
        RowsInFile   = $parsed.RowsInFile
        RowsExcluded = $parsed.RowsExcluded
        RowsTest     = $parsed.RowsTest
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

function Test-TerminalsKnown {
    <#
    2026-11-05: warns (once per terminal per file) when a driver's Terminal isn't a
    yard / terminal on the Intranet Locations page (dbo.Places, matched on Name,
    GeofenceName or TmwText, ignoring case and spaces). The import never adds the
    row: a yard needs a position and radius, so someone adds it on the Locations
    page. A check that can't run (no table / no SELECT) is one INFO line and never
    affects the file.
    #>
    param([System.Data.SqlClient.SqlConnection]$Connection, [object]$Rows, [string]$FileName)
    $known = New-Object 'System.Collections.Generic.HashSet[string]' ([StringComparer]::OrdinalIgnoreCase)
    $reader = $null
    try {
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT Name, GeofenceName, TmwText FROM dbo.Places"
        $reader = $cmd.ExecuteReader()
        while ($reader.Read()) {
            for ($i = 0; $i -lt 3; $i++) {
                if (-not $reader.IsDBNull($i)) {
                    $v = ([string]$reader.GetValue($i)).Trim()
                    if ($v) { [void]$known.Add($v) }
                }
            }
        }
    }
    catch {
        Write-Log ("  Terminal check skipped (dbo.Places not readable: {0})" -f $_.Exception.Message)
        return
    }
    finally {
        if ($reader -and -not $reader.IsClosed) { $reader.Close() }
    }

    $missing = @{}
    foreach ($row in $Rows) {
        $t = $row["Terminal"]
        if ($null -eq $t -or $t -eq [DBNull]::Value) { continue }
        $t = ([string]$t).Trim()
        if (-not $t -or $known.Contains($t)) { continue }
        if (-not $missing.ContainsKey($t)) { $missing[$t] = 0 }
        $missing[$t]++
    }
    foreach ($t in ($missing.Keys | Sort-Object)) {
        Write-Warning ("{0} -- terminal '{1}' ({2} driver(s)) is not on the Intranet Locations page (dbo.Places). Add it there with its position so yard matching knows it." -f $FileName, $t, $missing[$t])
    }
}

function Import-DriverFile {
    param(
        [string]$FilePath,
        [Nullable[datetime]]$ReportDateOverride,
        [System.Data.SqlClient.SqlConnection]$Connection
    )

    $fileName  = Split-Path $FilePath -Leaf
    $startTime = Get-Date
    $rowsRead = 0; $rowsInserted = 0; $rowsDuplicateDb = 0; $rowsDuplicateFile = 0; $rowsExcluded = 0; $rowsTest = 0
    $status = "Success"; $errorMessage = $null
    $type = "Unknown"

    try {
        $parsed = Read-DriverFile -FilePath $FilePath -ReportDateOverride $ReportDateOverride
        $type = $parsed.Type
        $cfg = $FileTypes[$type]
        $rowsRead = $parsed.RowsInFile
        $rowsExcluded = $parsed.RowsExcluded
        $rowsTest = [int]$parsed.RowsTest

        Write-Log ("  Type={0} {1}" -f $type, $parsed.Summary)
        if ($rowsRead -gt 0) { Test-TerminalsKnown -Connection $Connection -Rows $parsed.Rows -FileName $fileName }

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
        RowsTest           = $rowsTest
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

$exitCode  = 1
$connection = $null

try {
    Start-ImportTask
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
        # move + one per-file log row (Intranet Import Schedule) + its FeedRun row and rejected rows (CooneyImport)
        $fileDetail = $(if ($result.Status -eq "Failed") { $result.ErrorMessage }
            else { "{0} rows inserted, {1} duplicate, {2} excluded" -f $result.RowsInserted, ($result.RowsDuplicateDb + $result.RowsDuplicateFile), $result.RowsExcluded })
        $counts = $null
        if ($result.Status -ne "Failed") {
            # ELD TEST rows = Skipped (expected); blank / too-long driver ids = Rejected
            $counts = @{ Received = $result.RowsRead; Inserted = $result.RowsInserted; Updated = 0
                         Rejected = ($result.RowsExcluded - $result.RowsTest); Duplicate = ($result.RowsDuplicateDb + $result.RowsDuplicateFile)
                         Skipped = $result.RowsTest }
        }
        [void](Complete-ImportFile -File $file -Folder $destFolder -Result $result.Status -Detail $fileDetail -Counts $counts -StartedAt $result.StartTime)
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

    # --- TaskHeader status, End Task (CooneyImport): FAILED / WARNING / OK from what was logged ---------
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} OK, {1} no data, {2} failed. Rows: {3} inserted, {4} duplicate, {5} excluded." -f `
            $ok.Count, $noData.Count, $failed.Count, $inserted, ($dupDb + $dupFile), $excluded })
    $exitCode = Complete-ImportTask -Message $message -Failed:($failed.Count -gt 0) `
        -FileName $(if ($lastImported) { $lastImported.Name } else { $null }) `
        -FileDate $(if ($lastImported) { $lastImported.LastWriteTime } else { $null }) `
        -FileCount $results.Count
}
catch {
    $exitCode = Stop-ImportTaskFailed $_
}
finally {
    if ($connection) { try { $connection.Close() } catch { } }
    Close-ImportTask
}

exit $exitCode
