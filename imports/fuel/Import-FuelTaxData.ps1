<#
.SYNOPSIS
    Imports the fuel workbooks into SQL Server:
      - "Unit Tax Grid"      (TAX_CDN_8069_2026Jun.xlsx)     -> dbo.FuelTaxData
      - "Fuel Detail Report" (Fuel_Details_August2026.xlsx)  -> dbo.FuelDetail
      - FCA Historical Data  (FCA_Historical_Data_...xlsx)   -> dbo.FuelPrice, Location = 'FCA Weekly'
                                                               (every week) and 'FCA Monthly' (monthly average)
      - FCA weekly e-mail    (Fuel Update Effective 2026-08-03.msg / .eml, 2026-12-05): the same rows, one week
                                                               per e-mail. Drag the e-mail from Outlook into the folder.
      - FCA surcharge detail (2026-12-09, both the export and the e-mail) -> dbo.FuelPriceFcaDetail: per week the
                                                               LTL / TL / Heavy TL Est. cost impact %, change over base,
                                                               and the Canada-USA set.
    Drop them in the one fuel drop folder, C:\Imports\FuelYard\Inbox (2026-12-25): the fuel yard import (Task 31) sorts
    them into this script's three folders, FuelYard\FuelTax, FuelYard\FuelDetails and FuelYard\FCA, each with its own
    Processed and Failed. The old C:\Imports\Fuel is still read, so a file dropped there isn't missed.
    Each file is routed by its filename (TAX_... / Fuel_Details... / FCA_...), or by its title row /
    sheet name if the name doesn't say, whichever folder it is in.

.DESCRIPTION
    Follows the same conventions as Import-TruckData.ps1 / Import-GPSData.ps1:
      - Runs as import_svc using a DPAPI-encrypted stored credential
      - Bulk-loads rows via SqlBulkCopy
      - Dedupes against rows already in the table and rows seen earlier in
        the same file:
          FuelTaxData: (PeriodStartDate, VehicleNumber, FuelType)
          FuelDetail:  (VehicleNumber, PurchaseDate, Quantity, StateProvince,
                        Location, Invoice) -- the export has no transaction ID
      - Logs through the shared import module C:\Imports\Lib\CooneyImport.psm1 (Task 3, 2026-12-02): every log
        line to TaskExecutionLog (and the console), Start/End Task rows in TaskDetails, the run result in
        TaskHeader (OK / WARNING / FAILED), one FeedRun row per workbook (rows read / inserted / updated /
        rejected / duplicate, SHA-256) and the rejected rows with their reason (FeedRowException).
        TaskUser comes from the DPAPI file -TaskCredentialPath; no password in this script. Exit code 0 only when OK.
        Only files in the root of each folder are imported; Processed\
        and Failed\ are never scanned or recorded.
      - Moves processed files to Processed, failed files to Failed, under the folder of the file's type, with a
        yyyyMMdd_HHmmss_ prefix (existing prefixes stripped on retry)
      - Numeric blanks are zero-filled; text blanks stay NULL

    Shared workbook handling:
      - Read with the ImportExcel module's bundled EPPlus (Open-ExcelPackage)
        so the title rows above the grid can be read too.
      - The report month / range is in the title rows (A3) and is
        cross-checked against the filename; a disagreement fails the file
        rather than guessing.
      - The header row is located by searching for "Unit #" / "Unit", not a
        fixed row.
      - Formula cells are imported from their saved (cached) values. A
        formula with no saved value fails the file (workbook never
        calculated -- open in Excel, save, re-drop).

    Tax grid specifics:
      - Not imported, skipped without a warning: Division, Tax Type,
        "Exchange", and every dollar column (any header containing "$").
      - Km / miles / litres / gallons / KPL / MPG / Imp. MPG are imported,
        plus a derived L/100km.
      - The unlabelled totals row is not imported; it's a reconciliation
        check (Kms / Litres), mismatches reported via Write-Warning.

    Fuel Detail specifics (one row per fuel purchase):
      - Not imported, skipped without a warning: Card #, Driver Name,
        Supplier, Entry Type, Tax Type.
      - Cost is stored as TotalCost; CostPerLitre = TotalCost / Litres
        (0 when either is 0). Neither is part of the dedup key.
      - A3 holds a range ("August 2026 to August 2026"). Purchases dated
        outside it are still imported, with a warning.
      - Litres is derived from Quantity + Measure (Litres as-is, US gallons
        x 3.785411784), so volumes can be summed even if a supplier ever
        reports in gallons. An unrecognized Measure leaves Litres at 0, with
        a warning.
      - A row with no Unit or no parseable Purchase Date is skipped (both
        are part of the dedup key).

    FCA price specifics (2026-11-02: maintains two sets of rows in dbo.FuelPrice):
      - 'FCA Weekly': one row per week in the file, every week (current month
        included), StartDate = Effective Date, Price = Canada Price / 100.
        Missing -> INSERT, different -> UPDATE, same -> left alone.
      - 'FCA Monthly': the monthly average, exactly as below (these rows were
        Location = 'FCA' before 2026-11-02; FuelPrice_FCA_Rename.sql renamed them).
    Monthly average rules:
      - Only "Effective Date" and "Canada Price" are read; every other
        column in the export is ignored.
      - dbo.FuelPrice (FuelPriceID, StartDate, Location, Price) holds one
        Location = 'FCA Monthly' row per month: StartDate = 1st of the month,
        Price = the average of that month's weekly Canada Prices, converted
        from cents to dollars per litre (/ 100), rounded to numeric(5,4).
      - Only COMPLETE months are written. The export is weekly (Mondays): a
        month is complete when the file reaches past it (last week + 7 days
        is after the month end) and starts before it (first week - 7 days is
        before the month start). The current month waits until next month's
        first week appears; a partial month at the start of the file (e.g.
        a lone Dec 30) is never written.
      - Complete month with no 'FCA Monthly' row -> INSERT. With one row whose Price
        differs -> UPDATE (logged old -> new). Matching -> left alone. More
        than one 'FCA Monthly' row in the same month -> warned, not touched.
      - Rows for any other Location (yard prices) are never read or changed.
      - A complete month with fewer than 4 weeks in the file is warned about
        (a week may be missing from the export) but still written.
      - A week with no readable date or no price is skipped with a warning;
        the same date twice keeps the first and warns if the prices differ.
      - All inserts/updates for a file run in one transaction.

    *** REQUIRES ***
    ImportExcel module installed for the account that runs the script
    (Install-Module ImportExcel -Scope AllUsers), C:\Imports\Lib\CooneyImport.psm1 and
    C:\Imports\taskcred.xml (the shared module and TaskUser credential), a
    TaskHeader row for TaskNumber 3, and the Create / Index / Grant scripts
    run once (see DEPLOY_NOTES.md).

.PARAMETER InputPath
    Leave out for normal runs (the three type folders and the old folder are read). A single file OR another
    folder: only that is read. The old folder's own path counts as left out.

.PARAMETER TaxPath
    Unit Tax Grid workbooks. Defaults to C:\Imports\FuelYard\FuelTax.

.PARAMETER DetailPath
    Fuel Detail Report workbooks. Defaults to C:\Imports\FuelYard\FuelDetails.

.PARAMETER FcaPath
    FCA price exports and weekly e-mails. Defaults to C:\Imports\FuelYard\FCA.

.PARAMETER OldInputPath
    The one folder used before 2026-12-25, still read. Defaults to C:\Imports\Fuel.

.PARAMETER VehicleCompany
    3-character company code written to every row. Defaults to "CTL".

.PARAMETER ArchivePath
    Where successfully processed files are moved. Leave out for Processed under the folder of the file's type.

.PARAMETER ErrorPath
    Where files that fail to process are moved. Leave out for Failed under the folder of the file's type
    (or under the folder it was found in, when the type can't be told).

.PARAMETER ConfigPath
    Path to the DPAPI-encrypted credential file for import_svc. Defaults to
    C:\Imports\sqlcred.xml.

.PARAMETER SqlServer
    SQL Server instance name. Defaults to "CnySQL1".

.PARAMETER Database
    Target database. Defaults to DBA.

.EXAMPLE
    .\Import-FuelTaxData.ps1
    Imports every file in FuelYard\FuelTax, FuelYard\FuelDetails and FuelYard\FCA (and the old C:\Imports\Fuel).

.EXAMPLE
    .\Import-FuelTaxData.ps1 -InputPath "C:\Imports\FuelYard\FuelDetails\Fuel_Details_August2026.xlsx"
#>

[CmdletBinding()]
param(
    [string]$InputPath = "",                                      # only this file or folder; blank = the folders below

    [string]$TaxPath    = "C:\Imports\FuelYard\FuelTax",          # Unit Tax Grid (TAX_CDN_...xlsx)

    [string]$DetailPath = "C:\Imports\FuelYard\FuelDetails",      # Fuel Detail Report (Fuel_Details_...xlsx)

    [string]$FcaPath    = "C:\Imports\FuelYard\FCA",              # FCA price export (.xlsx) and weekly e-mail (.msg / .eml)

    [string]$OldInputPath = "C:\Imports\Fuel",                   # the old folder: still read, so nothing left there is missed

    [string]$VehicleCompany = "CTL",

    [string]$ArchivePath = "",

    [string]$ErrorPath = "",

    [string]$ConfigPath = "C:\Imports\sqlcred.xml",

    [string]$SqlServer = "CnySQL1",

    [string]$Database = "DBA",

    [string]$LibPath = "C:\Imports\Lib\CooneyImport.psm1",       # shared import framework

    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"        # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task 3 (logging through CooneyImport). The data load itself uses import_svc (-ConfigPath) against -SqlServer.
# ----------------------------------------------------------------------------

$TaskNumber  = 3
$Description = "ImportFuelData"

# Duplicate rows are summarized per file; this many are also listed one by one.
$MaxDuplicateDetail = 10

$Invariant   = [System.Globalization.CultureInfo]::InvariantCulture

# ----------------------------------------------------------------------------
# Destination schemas -- keep in sync with the *_Create.sql scripts.
# Each spec drives the DataTable column types, the SqlBulkCopy column
# mappings, rounding to scale, decimal-overflow clamping, and varchar
# truncation.
# ----------------------------------------------------------------------------

$TaxColumnSpec = [ordered]@{
    "VehicleNumber"      = @{ Type = "varchar";  Length = 10 }
    "VehicleCompany"     = @{ Type = "varchar";  Length = 3 }
    "FuelType"           = @{ Type = "varchar";  Length = 20 }
    "PeriodStartDate"    = @{ Type = "date" }
    "PeriodEndDate"      = @{ Type = "date" }
    "TotalKm"            = @{ Type = "decimal";  Precision = 10; Scale = 1 }
    "TotalMiles"         = @{ Type = "decimal";  Precision = 10; Scale = 1 }
    "TotalLitres"        = @{ Type = "decimal";  Precision = 10; Scale = 1 }
    "TotalGallons"       = @{ Type = "decimal";  Precision = 10; Scale = 1 }
    "KmPerLitre"         = @{ Type = "decimal";  Precision = 8;  Scale = 2 }
    "FuelEconomyMPG"     = @{ Type = "decimal";  Precision = 8;  Scale = 2 }
    "FuelEconomyImpMPG"  = @{ Type = "decimal";  Precision = 8;  Scale = 2 }
    "FuelEconomyL100km"  = @{ Type = "decimal";  Precision = 8;  Scale = 2 }
    "SourceFileName"     = @{ Type = "varchar";  Length = 260 }
    "ImportDateTime"     = @{ Type = "datetime" }
}

$DetailColumnSpec = [ordered]@{
    "VehicleNumber"      = @{ Type = "varchar";  Length = 10 }
    "VehicleCompany"     = @{ Type = "varchar";  Length = 3 }
    "PurchaseDate"       = @{ Type = "date" }
    "Quantity"           = @{ Type = "decimal";  Precision = 10; Scale = 2 }
    "Measure"            = @{ Type = "varchar";  Length = 10 }
    "Litres"             = @{ Type = "decimal";  Precision = 10; Scale = 2 }
    "TotalCost"          = @{ Type = "decimal";  Precision = 12; Scale = 2 }
    "CostPerLitre"       = @{ Type = "decimal";  Precision = 7;  Scale = 4 }
    "Location"           = @{ Type = "varchar";  Length = 100 }
    "StateProvince"      = @{ Type = "varchar";  Length = 3 }
    "Invoice"            = @{ Type = "varchar";  Length = 30 }
    "FuelType"           = @{ Type = "varchar";  Length = 20 }
    "SourceFileName"     = @{ Type = "varchar";  Length = 260 }
    "ImportDateTime"     = @{ Type = "datetime" }
}

# Unit # is an identity field -- rows whose unit won't fit are skipped, not
# truncated (same reasoning as the Truck import).
$VehicleNumberMaxLength = 10

# --- Tax grid header handling ----------------------------------------------
# Normalized header ("(...)" suffixes removed, whitespace collapsed,
# lower-cased) -> destination column.
$TaxHeaderMap = @{
    "unit #"        = "VehicleNumber"
    "fuel type"     = "FuelType"
    "total kms"     = "TotalKm"
    "total litres"  = "TotalLitres"
    "kpl"           = "KmPerLitre"
    "total miles"   = "TotalMiles"
    "total gallons" = "TotalGallons"
    "mpg"           = "FuelEconomyMPG"
    "imp. mpg"      = "FuelEconomyImpMPG"
}
# Not imported. Any header whose raw text contains "$" is skipped as well.
$TaxIgnoredHeaders    = @("division", "tax type", "exchange")
$TaxRequiredColumns   = @("VehicleNumber", "FuelType", "TotalKm", "TotalLitres")
$TaxTextColumns       = @("VehicleNumber", "FuelType")
$TaxReconcileColumns  = @("TotalKm", "TotalLitres")

# --- Fuel Detail header handling -------------------------------------------
$DetailHeaderMap = @{
    "unit"          = "VehicleNumber"
    "unit #"        = "VehicleNumber"
    "purchase date" = "PurchaseDate"
    "quantity"      = "Quantity"
    "measure"       = "Measure"
    "cost"          = "TotalCost"
    "location"      = "Location"
    "st/prov"       = "StateProvince"
    "invoice"       = "Invoice"
    "fuel type"     = "FuelType"
}
# Not imported -- skipped without a warning.
$DetailIgnoredHeaders  = @("card #", "driver name", "supplier", "entry type", "tax type", "division")
$DetailRequiredColumns = @("VehicleNumber", "PurchaseDate", "Quantity", "StateProvince")
$DetailTextColumns     = @("Measure", "Location", "StateProvince", "Invoice", "FuelType")
$DetailNumericColumns  = @("Quantity", "TotalCost")

# Measure (lower-cased) -> multiplier to litres.
$MeasureToLitres = @{
    "litres" = [decimal]1;  "liters" = [decimal]1;  "litre" = [decimal]1;  "liter" = [decimal]1;  "l" = [decimal]1
    "gallons" = [decimal]3.785411784; "gallon" = [decimal]3.785411784; "gal" = [decimal]3.785411784; "us gallons" = [decimal]3.785411784
}

# --- FCA price history header handling -------------------------------------
# Only these two columns are read; every other header is ignored quietly.
$FcaHeaderMap = @{
    "effective date" = "EffectiveDate"
    "canada price"   = "CanadaPrice"
}
# dbo.FuelPrice.Price is numeric(5,4), dollars per litre; the export is in
# cents per litre. FCA rows are identified by this Location value.
$FcaLocation       = "FCA Monthly"    # monthly average rows (were "FCA" until 2026-11-02)
$FcaWeeklyLocation = "FCA Weekly"     # every weekly price in the file (2026-11-02)
$FcaPriceScale   = 4
$FcaCentsPerUnit = [decimal]100
$FcaMinWeeks     = 4

# FCA surcharge detail (2026-12-09) -> dbo.FuelPriceFcaDetail, one row per week: the Est. cost impact % for LTL / TL /
# Heavy TL (Canada, and Canada-USA), the change over base and the combined impact. Read from the export's columns
# (optional: a file without them still loads the price) and from the e-mail's two tables. Destination column -> export header.
$FcaDetailHeaderMap = [ordered]@{
    "CanadaChangeOverBase" = "canada change over base"
    "CanadaLTLPct"         = "canada ltl %"
    "CanadaTLPct"          = "canada tl %"
    "CanadaHeavyTLPct"     = "canada heavy tl %"
    "USPrice"              = "canada-usa price"
    "USChangeOverBase"     = "canada-usa change over base"
    "CombinedImpactPct"    = "canada-usa combined impact"
    "USLTLPct"             = "canada-usa ltl %"
    "USTLPct"              = "canada-usa tl %"
    "USHeavyTLPct"         = "canada-usa heavy tl %"
}
$FcaDetailTable = "dbo.FuelPriceFcaDetail"

# Per-type settings used by the shared load path. The existing-key lookup is
# scoped to rows whose ScopeColumn falls in the file's range; KeyColumns
# identify a row within that scope.
$FileTypes = @{
    "Tax" = @{
        ImportName   = "FuelTax"
        Label        = "Tax grid"
        Table        = "dbo.FuelTaxData"
        ColumnSpec   = $TaxColumnSpec
        ScopeColumn  = "PeriodStartDate"
        KeyColumns   = @("VehicleNumber", "FuelType")
    }
    "Detail" = @{
        ImportName   = "FuelDetail"
        Label        = "Fuel Detail"
        Table        = "dbo.FuelDetail"
        ColumnSpec   = $DetailColumnSpec
        ScopeColumn  = "PurchaseDate"
        KeyColumns   = @("VehicleNumber", "PurchaseDate", "Quantity", "StateProvince", "Location", "Invoice")
    }
    # FCA doesn't use the shared insert path -- it updates dbo.FuelPrice
    # (see Update-FuelPriceFca). Listed here for routing / logging only.
    "FCA" = @{
        ImportName   = "FCAPrice"
        Label        = "FCA price history"
        Table        = "dbo.FuelPrice"
    }
}

# ----------------------------------------------------------------------------
# Shared import framework (2026-12-02): logging, Task status, file moves, the per-file log, FeedRun counts and
# rejected rows live in C:\Imports\Lib\CooneyImport.psm1 (-LibPath). See that file's header. Until Start-ImportTask
# runs (e.g. when this script is dot-sourced to test the parsers), Write-Log only writes to the console.
# ----------------------------------------------------------------------------

if (-not (Test-Path -LiteralPath $LibPath)) { throw "Shared import module not found at $LibPath (copy imports\lib\CooneyImport.psm1 there)." }
Import-Module $LibPath -Force -DisableNameChecking
Initialize-ImportTask -TaskNumber $TaskNumber -Description $Description -TaskCredentialPath $TaskCredentialPath

function Get-FuelFileKind {
    # Tax / Detail / FCA from the filename (retry prefixes ignored), else Unknown.
    param([string]$FileName)
    $t = (Get-FileNameInfo $FileName).Type
    if ($t) { return $t } else { return "Unknown" }
}

function Get-FuelTypeFolder {
    # The folder of a file's type (Processed\ and Failed\ are under it); type not known -> the folder it was found in.
    param([string]$Type, [System.IO.FileInfo]$File)
    switch ($Type) {
        "Tax"    { return $TaxPath }
        "Detail" { return $DetailPath }
        "FCA"    { return $FcaPath }
    }
    return $File.DirectoryName
}

function Format-RowSummary {
    # One-line description of a parsed row, for duplicate / skip logging.
    param([hashtable]$Row)
    if ($Row.ContainsKey("PurchaseDate")) {
        $invoice = $(if ($Row["Invoice"] -eq [DBNull]::Value -or $null -eq $Row["Invoice"]) { "" } else { ", invoice " + $Row["Invoice"] })
        return ("Unit {0} {1:yyyy-MM-dd} {2} {3} @ {4} {5}{6} (row {7})" -f `
            $Row["VehicleNumber"], $Row["PurchaseDate"], $Row["Quantity"], $Row["Measure"], $Row["Location"], $Row["StateProvince"], $invoice, $Row["_SourceRow"])
    }
    return ("Unit {0} {1} @ {2:yyyy-MM} (row {3})" -f $Row["VehicleNumber"], $Row["FuelType"], $Row["PeriodStartDate"], $Row["_SourceRow"])
}

# ----------------------------------------------------------------------------
# Value conversion helpers (EPPlus returns double / string / DateTime / null)
# ----------------------------------------------------------------------------

function Test-BlankCell {
    param([object]$Value)
    if ($null -eq $Value) { return $true }
    if ($Value -is [string] -and [string]::IsNullOrWhiteSpace($Value)) { return $true }
    return $false
}

function ConvertTo-DecimalValue {
    # Blank / unparseable -> 0 (zero-fill convention, same as Truck import).
    # Accepts accounting-style text too: "1,234.50", "(12.00)" -> -12.00.
    param([object]$Value)
    if (Test-BlankCell $Value) { return [decimal]0 }
    if ($Value -is [double] -and ([double]::IsNaN($Value) -or [double]::IsInfinity($Value))) { return [decimal]0 }
    if ($Value -is [double] -or $Value -is [int] -or $Value -is [decimal] -or $Value -is [single] -or $Value -is [long]) {
        return [decimal]$Value
    }
    $s = ([string]$Value).Trim()
    $negative = $false
    if ($s -match '^\((.*)\)$') { $negative = $true; $s = $Matches[1] }
    $s = $s -replace '[\$,\s]', ''
    [decimal]$d = 0
    if ([decimal]::TryParse($s, [System.Globalization.NumberStyles]::Any, $Invariant, [ref]$d)) {
        if ($negative) { return -$d } else { return $d }
    }
    return [decimal]0
}

function ConvertTo-TextValue {
    # Blank -> DBNull. Whole-number doubles (e.g. a Unit # typed as a number
    # instead of text) come back as "160", not "160.0" / "1.6E+2".
    param([object]$Value)
    if (Test-BlankCell $Value) { return [DBNull]::Value }
    if ($Value -is [double]) {
        if ($Value -eq [Math]::Floor($Value)) { return ([long]$Value).ToString($Invariant) }
        return $Value.ToString($Invariant)
    }
    return ([string]$Value).Trim()
}

function Get-NormalizedHeader {
    param([string]$Header)
    if ([string]::IsNullOrWhiteSpace($Header)) { return "" }
    $h = $Header -replace '\s*\([^)]*\)', ''   # drop "($CDN)", "($US)", "(@ 1.4040)"
    $h = $h -replace '\s+', ' '
    return $h.Trim().ToLowerInvariant()
}

function ConvertTo-PeriodStart {
    # Title-row period cell: EPPlus usually returns the OADate double for a
    # date-formatted cell, but handle DateTime and "June 2026" text as well.
    param([object]$Value)
    if (Test-BlankCell $Value) { return $null }
    if ($Value -is [datetime]) { return New-Object DateTime($Value.Year, $Value.Month, 1) }
    if ($Value -is [double]) {
        # Plausible OADate range 2000-01-01 .. 2100-01-01.
        if ($Value -ge 36526 -and $Value -le 73051) {
            $d = [DateTime]::FromOADate($Value)
            return New-Object DateTime($d.Year, $d.Month, 1)
        }
        return $null
    }
    if ($Value -is [string]) {
        [datetime]$d = [datetime]::MinValue
        if ([datetime]::TryParse($Value.Trim(), $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) {
            return New-Object DateTime($d.Year, $d.Month, 1)
        }
    }
    return $null
}

function Get-FileNameInfo {
    # File type and month from the filename, after stripping any
    # yyyyMMdd_HHmmss_ retry prefixes. Missing pieces come back $null.
    #   TAX_<CUR>_<ACCOUNT>_<yyyyMMM>[anything].xlsx  -> Tax,    month
    #   Fuel_Details_<MonthName><yyyy>[anything].xlsx -> Detail, month
    param([string]$FileName)
    $base = [IO.Path]::GetFileNameWithoutExtension($FileName) -replace '^(\d{8}_\d{6}_)+', ''
    $info = @{ Type = $null; Period = $null }
    [datetime]$d = [datetime]::MinValue
    if ($FileName -match '(?i)\.(msg|eml)$') { $info.Type = "FCA"; return $info }     # the FCA weekly e-mail (2026-12-05)
    if ($base -match '^TAX_') {
        $info.Type = "Tax"
        if ($base -match '^TAX_[A-Za-z]{2,3}_\d+_(\d{4})([A-Za-z]{3})') {
            if ([datetime]::TryParseExact($Matches[1] + $Matches[2], "yyyyMMM", $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) {
                $info.Period = $d
            }
        }
    }
    elseif ($base -match '^(?i)FCA[ _-]') {
        $info.Type = "FCA"
    }
    elseif ($base -match '^(?i)Fuel[ _-]?Details?') {
        $info.Type = "Detail"
        if ($base -match '(?i)([A-Za-z]{3,9})[ _-]?(\d{4})') {
            $formats = [string[]]@("MMMMyyyy", "MMMyyyy")
            if ([datetime]::TryParseExact($Matches[1] + $Matches[2], $formats, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) {
                $info.Period = $d
            }
        }
    }
    return $info
}

function Get-DecimalColumnMax {
    param([int]$Precision, [int]$Scale)
    $intPart = "9" * ($Precision - $Scale)
    $str = if ($Scale -gt 0) { "$intPart." + ("9" * $Scale) } else { $intPart }
    return [decimal]::Parse($str, $Invariant)
}

# ----------------------------------------------------------------------------
# Workbook parsing -- no database access here (kept separate so it can be
# tested against a sample file on its own)
# ----------------------------------------------------------------------------

function Get-TitleFileType {
    # Title row text -> file type.
    param([object]$Worksheet)
    for ($r = 1; $r -le 4; $r++) {
        $v = $Worksheet.Cells[$r, 1].Value
        if ($v -is [string]) {
            if ($v -match 'Tax Grid')  { return "Tax" }
            if ($v -match 'Fuel Detail') { return "Detail" }
        }
    }
    # The FCA export has no title line: recognize it by sheet name
    # ("FCA Historical Data ...") or a "Canada Price" header near the top.
    if ($Worksheet.Name -match '^\s*FCA\b') { return "FCA" }
    $lastCol = [Math]::Min($Worksheet.Dimension.End.Column, 30)
    for ($r = 1; $r -le 6; $r++) {
        for ($c = 1; $c -le $lastCol; $c++) {
            $v = $Worksheet.Cells[$r, $c].Value
            if ($v -is [string] -and (Get-NormalizedHeader $v) -eq "canada price") { return "FCA" }
        }
    }
    return $null
}

function Find-HeaderRow {
    # First row containing any of $Labels (normalized header text).
    param([object]$Worksheet, [string[]]$Labels = @("unit #", "unit"))
    $lastCol = $Worksheet.Dimension.End.Column
    $scanTo = [Math]::Min($Worksheet.Dimension.End.Row, 30)
    for ($r = 1; $r -le $scanTo; $r++) {
        for ($c = 1; $c -le $lastCol; $c++) {
            $v = $Worksheet.Cells[$r, $c].Value
            if ($v -is [string] -and $Labels -contains (Get-NormalizedHeader $v)) { return $r }
        }
    }
    throw "Could not find the header row (no $(($Labels | ForEach-Object { "'$_'" }) -join ' / ') cell in the first $scanTo rows)."
}

function Get-ReportPeriod {
    # Month from the title rows, cross-checked against the filename.
    param([object]$Worksheet, [int]$HeaderRow, [string]$FileName)
    $titlePeriod = $null
    $lastCol = [Math]::Min($Worksheet.Dimension.End.Column, 5)
    for ($r = 1; $r -lt $HeaderRow -and $null -eq $titlePeriod; $r++) {
        for ($c = 1; $c -le $lastCol; $c++) {
            $p = ConvertTo-PeriodStart $Worksheet.Cells[$r, $c].Value
            if ($null -ne $p) { $titlePeriod = $p; break }
        }
    }

    $fn = Get-FileNameInfo $FileName
    if ($titlePeriod -and $fn.Period -and $titlePeriod -ne $fn.Period) {
        throw "Report period in the sheet ($($titlePeriod.ToString('MMMM yyyy'))) doesn't match the filename ($($fn.Period.ToString('MMMM yyyy'))). Fix the file or its name, then re-drop."
    }
    $periodStart = $(if ($titlePeriod) { $titlePeriod } else { $fn.Period })
    if (-not $periodStart) { throw "Could not determine the report period from the title rows or the filename (expected TAX_<CUR>_<ACCOUNT>_<yyyyMMM>.xlsx)." }
    return $periodStart
}

function ConvertTo-DateValue {
    # A single date cell -> DateTime (date part only), or $null. EPPlus may
    # return the OADate double, a DateTime, or text.
    param([object]$Value)
    if (Test-BlankCell $Value) { return $null }
    if ($Value -is [datetime]) { return $Value.Date }
    if ($Value -is [double]) {
        if ($Value -ge 36526 -and $Value -le 73051) { return [DateTime]::FromOADate($Value).Date }
        return $null
    }
    [datetime]$d = [datetime]::MinValue
    if ([datetime]::TryParse(([string]$Value).Trim(), $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { return $d.Date }
    return $null
}

function Get-DetailReportRange {
    # Fuel Detail title row: "August 2026 to August 2026" -> first day of the
    # start month .. last day of the end month. Cross-checked against the
    # filename month, which must fall inside the range.
    param([object]$Worksheet, [int]$HeaderRow, [string]$FileName)
    $start = $null; $end = $null
    for ($r = 1; $r -lt $HeaderRow -and $null -eq $start; $r++) {
        $v = $Worksheet.Cells[$r, 1].Value
        if ($v -is [string] -and $v -match '^\s*(.+?)\s+to\s+(.+?)\s*$') {
            $fromText = $Matches[1]; $toText = $Matches[2]
            $a = ConvertTo-PeriodStart $fromText
            $b = ConvertTo-PeriodStart $toText
            if ($a -and $b) { $start = $a; $end = $b.AddMonths(1).AddDays(-1) }
        }
        elseif ($null -eq $start) {
            $p = ConvertTo-PeriodStart $v
            if ($p) { $start = $p; $end = $p.AddMonths(1).AddDays(-1) }
        }
    }

    $fn = Get-FileNameInfo $FileName
    if ($start -and $fn.Period -and ($fn.Period -lt $start -or $fn.Period -gt $end)) {
        throw "Report range in the sheet ($($start.ToString('MMMM yyyy')) to $($end.ToString('MMMM yyyy'))) doesn't include the month in the filename ($($fn.Period.ToString('MMMM yyyy'))). Fix the file or its name, then re-drop."
    }
    if (-not $start -and $fn.Period) { $start = $fn.Period; $end = $fn.Period.AddMonths(1).AddDays(-1) }
    if (-not $start) { throw "Could not determine the report range from the title rows or the filename (expected e.g. 'August 2026 to August 2026' in A3, or Fuel_Details_August2026.xlsx)." }
    return @{ Start = $start; End = $end }
}

function Assert-CellsCalculated {
    # Fail loudly on any formula cell Excel never calculated -- its value
    # would silently import as 0 otherwise.
    param([object]$Worksheet, [int]$Row, [int[]]$Columns)
    foreach ($c in $Columns) {
        $cell = $Worksheet.Cells[$Row, $c]
        if ([string]::IsNullOrEmpty($cell.Formula)) { continue }
        $cv = $cell.Value
        if (($null -eq $cv) -or ($cv -is [double] -and [double]::IsNaN($cv)) -or ($cv -is [string] -and $cv -eq "")) {
            throw "Cell $($cell.Address) is a formula with no calculated value -- the workbook was saved without calculating. Open it in Excel, save, and re-drop."
        }
    }
}

function Test-TotalsRow {
    # The Tax grid's totals row: blank unit + fuel type, or a unit cell
    # that's a "... Totals" label.
    param([object]$UnitValue, [object]$FuelTypeValue)
    if ((Test-BlankCell $UnitValue) -and (Test-BlankCell $FuelTypeValue)) { return $true }
    if ($UnitValue -is [string] -and $UnitValue -match '(?i)\btotals?\b') { return $true }
    return $false
}

function Test-VehicleNumber {
    # Returns the cleaned unit number, or $null (after warning) if the row
    # must be skipped.
    param([object]$Value, [string]$FileName, [int]$Row, [string]$Context)
    $vehicle = ConvertTo-TextValue $Value
    if ($vehicle -eq [DBNull]::Value) {
        Write-Warning "$FileName row $Row -- blank Unit # ($Context). Row skipped."
        Add-RowException -SourceRow $Row -FieldName "Unit #" -ErrorCode "NO_UNIT" -ErrorText "Blank Unit # ($Context)"
        return $null
    }
    if ($vehicle.Length -gt $VehicleNumberMaxLength) {
        Write-Warning "$FileName row $Row -- Unit # '$vehicle' exceeds varchar($VehicleNumberMaxLength). Row skipped rather than truncated."
        Add-RowException -SourceRow $Row -RecordKey $vehicle -FieldName "Unit #" -OriginalValue $vehicle -ErrorCode "UNIT_TOO_LONG" `
            -ErrorText "Unit # longer than $VehicleNumberMaxLength characters ($Context)"
        return $null
    }
    return $vehicle
}

function Read-FuelTaxGrid {
    param([object]$Worksheet, [int]$HeaderRow, [datetime]$PeriodStart, [string]$FileName)

    $ws = $Worksheet
    $lastRow = $ws.Dimension.End.Row
    $lastCol = $ws.Dimension.End.Column
    $periodEnd = $PeriodStart.AddMonths(1).AddDays(-1)

    # --- Map header columns ----------------------------------------------
    $colMap = @{}          # sheet column index -> destination column
    for ($c = 1; $c -le $lastCol; $c++) {
        $raw = $ws.Cells[$HeaderRow, $c].Value
        if (Test-BlankCell $raw) { continue }
        $rawText = ([string]$raw).Trim()
        $norm = Get-NormalizedHeader $rawText

        # Dollar columns, Division, Tax Type, Exchange: skipped quietly.
        if ($rawText -match '\$' -or $TaxIgnoredHeaders -contains $norm) { continue }

        if ($TaxHeaderMap.ContainsKey($norm)) { $colMap[$c] = $TaxHeaderMap[$norm]; continue }

        Write-Warning "$FileName -- unrecognized column header '$rawText' (column $c) ignored. Add it to `$TaxHeaderMap if it should be imported."
    }

    $mapped = @($colMap.Values)
    $missing = @($TaxRequiredColumns | Where-Object { $mapped -notcontains $_ })
    if ($missing.Count -gt 0) { throw "Required column(s) missing from header row $($HeaderRow): $($missing -join ', ')." }

    # --- Data rows -------------------------------------------------------
    $rows = New-Object System.Collections.Generic.List[hashtable]
    $rowsInFile = 0; $rowsExcluded = 0
    $sourceSums = @{}; foreach ($rc in $TaxReconcileColumns) { $sourceSums[$rc] = [decimal]0 }
    $footer = $null

    for ($r = $HeaderRow + 1; $r -le $lastRow; $r++) {
        Assert-CellsCalculated -Worksheet $ws -Row $r -Columns @($colMap.Keys)

        $values = @{}
        $anyValue = $false
        foreach ($c in $colMap.Keys) {
            $v = $ws.Cells[$r, $c].Value
            $values[$colMap[$c]] = $v
            if (-not (Test-BlankCell $v)) { $anyValue = $true }
        }
        if (-not $anyValue) { continue }   # blank spacer row

        if (Test-TotalsRow $values["VehicleNumber"] $values["FuelType"]) {
            if ($null -eq $footer) { $footer = @{ Row = $r; Values = $values } }
            else { Write-Warning "$FileName row $r -- a second totals-style row was found and ignored." }
            continue
        }

        $rowsInFile++
        foreach ($rc in $TaxReconcileColumns) { $sourceSums[$rc] += (ConvertTo-DecimalValue $values[$rc]) }

        $vehicle = Test-VehicleNumber -Value $values["VehicleNumber"] -FileName $FileName -Row $r `
            -Context "Fuel Type '$($values['FuelType'])', Total Kms $($values['TotalKm'])"
        if ($null -eq $vehicle) { $rowsExcluded++; continue }

        $row = @{}
        $row["_SourceRow"]      = $r
        $row["VehicleNumber"]   = $vehicle
        $row["VehicleCompany"]  = $VehicleCompany
        $row["PeriodStartDate"] = $PeriodStart
        $row["PeriodEndDate"]   = $periodEnd
        $row["SourceFileName"]  = $FileName

        foreach ($c in $colMap.Keys) {
            $dest = $colMap[$c]
            if ($dest -eq "VehicleNumber") { continue }
            if ($TaxTextColumns -contains $dest) { $row[$dest] = ConvertTo-TextValue $values[$dest] }
            else { $row[$dest] = ConvertTo-DecimalValue $values[$dest] }
        }

        # Zero-fill any numeric column this month's file doesn't carry.
        foreach ($name in $TaxColumnSpec.Keys) {
            if (-not $row.ContainsKey($name)) {
                if ($TaxColumnSpec[$name].Type -eq "decimal") { $row[$name] = [decimal]0 }
                elseif ($TaxColumnSpec[$name].Type -eq "varchar") { $row[$name] = [DBNull]::Value }
            }
        }

        # Derived: L/100km from the reported km and litres. 0 when either is 0.
        $km = [decimal]$row["TotalKm"]; $litres = [decimal]$row["TotalLitres"]
        $row["FuelEconomyL100km"] = $(if ($km -gt 0 -and $litres -gt 0) { $litres / $km * 100 } else { [decimal]0 })

        $rows.Add($row)
    }

    # --- Reconcile against the totals row --------------------------------
    if ($footer) {
        foreach ($rc in $TaxReconcileColumns) {
            $fv = $footer.Values[$rc]
            if (Test-BlankCell $fv) { continue }
            $expected = ConvertTo-DecimalValue $fv
            if ([Math]::Abs($expected - $sourceSums[$rc]) -gt 0.01) {
                Write-Warning "$FileName -- $rc across data rows sums to $($sourceSums[$rc]) but the totals row (row $($footer.Row)) shows $expected. Check the workbook for hidden or edited rows."
            }
        }
    }
    else {
        Write-Warning "$FileName -- no totals row found under the grid; reconciliation check skipped."
    }

    return @{ Rows = $rows; RowsInFile = $rowsInFile; RowsExcluded = $rowsExcluded }
}

function Read-FuelDetailReport {
    param([object]$Worksheet, [int]$HeaderRow, [datetime]$RangeStart, [datetime]$RangeEnd, [string]$FileName)

    $ws = $Worksheet
    $lastRow = $ws.Dimension.End.Row
    $lastCol = $ws.Dimension.End.Column

    # --- Map header columns ----------------------------------------------
    $colMap = @{}          # sheet column index -> destination column
    for ($c = 1; $c -le $lastCol; $c++) {
        $raw = $ws.Cells[$HeaderRow, $c].Value
        if (Test-BlankCell $raw) { continue }
        $rawText = ([string]$raw).Trim()
        $norm = Get-NormalizedHeader $rawText

        if ($DetailIgnoredHeaders -contains $norm) { continue }
        if ($DetailHeaderMap.ContainsKey($norm)) {
            $dest = $DetailHeaderMap[$norm]
            if (@($colMap.Values) -contains $dest) { throw "Column '$rawText' appears twice in header row $HeaderRow." }
            $colMap[$c] = $dest
            continue
        }

        Write-Warning "$FileName -- unrecognized column header '$rawText' (column $c) ignored. Add it to `$DetailHeaderMap if it should be imported."
    }

    $mapped = @($colMap.Values)
    $missing = @($DetailRequiredColumns | Where-Object { $mapped -notcontains $_ })
    if ($missing.Count -gt 0) { throw "Required column(s) missing from header row $($HeaderRow): $($missing -join ', ')." }

    # --- Data rows -------------------------------------------------------
    $rows = New-Object System.Collections.Generic.List[hashtable]
    $rowsInFile = 0; $rowsExcluded = 0
    $units = New-Object System.Collections.Generic.HashSet[string]
    $outOfRange = 0; $firstOutOfRange = $null
    $unknownMeasures = @{}
    $totalLitres = [decimal]0

    for ($r = $HeaderRow + 1; $r -le $lastRow; $r++) {
        Assert-CellsCalculated -Worksheet $ws -Row $r -Columns @($colMap.Keys)

        $values = @{}
        $anyValue = $false
        foreach ($c in $colMap.Keys) {
            $v = $ws.Cells[$r, $c].Value
            $values[$colMap[$c]] = $v
            if (-not (Test-BlankCell $v)) { $anyValue = $true }
        }
        if (-not $anyValue) { continue }   # blank spacer row

        # A summary/total line (if the export ever adds one): no unit and no
        # date, or a "Total" label in the unit column.
        $unitRaw = $values["VehicleNumber"]
        if (((Test-BlankCell $unitRaw) -and (Test-BlankCell $values["PurchaseDate"])) -or
            ($unitRaw -is [string] -and $unitRaw -match '(?i)\btotals?\b')) {
            Write-Warning "$FileName row $r -- looks like a total/summary line (no Unit and no Purchase Date, or a 'Total' label). Ignored."
            continue
        }

        $rowsInFile++

        $dateForMsg = ConvertTo-DateValue $values["PurchaseDate"]
        $dateForMsg = $(if ($dateForMsg) { $dateForMsg.ToString("yyyy-MM-dd") } else { "blank" })
        $vehicle = Test-VehicleNumber -Value $unitRaw -FileName $FileName -Row $r `
            -Context "Purchase Date $dateForMsg, Quantity $($values['Quantity'])"
        if ($null -eq $vehicle) { $rowsExcluded++; continue }

        $purchaseDate = ConvertTo-DateValue $values["PurchaseDate"]
        if ($null -eq $purchaseDate) {
            Write-Warning "$FileName row $r -- Unit $vehicle has a blank or unreadable Purchase Date ('$($values['PurchaseDate'])'). Row skipped."
            Add-RowException -SourceRow $r -RecordKey $vehicle -FieldName "Purchase Date" -OriginalValue ([string]$values['PurchaseDate']) `
                -ErrorCode "BAD_DATE" -ErrorText ("Blank or unreadable Purchase Date (Quantity {0})" -f $values['Quantity'])
            $rowsExcluded++
            continue
        }
        if ($purchaseDate -lt $RangeStart -or $purchaseDate -gt $RangeEnd) {
            $outOfRange++
            if ($null -eq $firstOutOfRange) { $firstOutOfRange = "row $r, Unit $vehicle, $($purchaseDate.ToString('yyyy-MM-dd'))" }
        }

        $row = @{}
        $row["_SourceRow"]     = $r
        $row["VehicleNumber"]  = $vehicle
        $row["VehicleCompany"] = $VehicleCompany
        $row["PurchaseDate"]   = $purchaseDate
        $row["SourceFileName"] = $FileName
        foreach ($name in $DetailTextColumns)    { $row[$name] = ConvertTo-TextValue $values[$name] }
        foreach ($name in $DetailNumericColumns) { $row[$name] = ConvertTo-DecimalValue $values[$name] }
        if ($row["StateProvince"] -ne [DBNull]::Value) { $row["StateProvince"] = ([string]$row["StateProvince"]).ToUpperInvariant() }

        # Derived: Litres from Quantity + Measure.
        $measureKey = $(if ($row["Measure"] -eq [DBNull]::Value) { "" } else { ([string]$row["Measure"]).Trim().ToLowerInvariant() })
        if ($MeasureToLitres.ContainsKey($measureKey)) {
            $row["Litres"] = [decimal]$row["Quantity"] * $MeasureToLitres[$measureKey]
        }
        else {
            $row["Litres"] = [decimal]0
            if (-not $unknownMeasures.ContainsKey($measureKey)) { $unknownMeasures[$measureKey] = 0 }
            $unknownMeasures[$measureKey]++
        }
        $totalLitres += [decimal]$row["Litres"]

        # Derived: CostPerLitre = TotalCost / Litres. 0 when either is 0
        # (yard fills and some supplier rows carry no cost).
        $cost = [decimal]$row["TotalCost"]; $ltr = [decimal]$row["Litres"]
        $row["CostPerLitre"] = $(if ($cost -ne 0 -and $ltr -ne 0) { $cost / $ltr } else { [decimal]0 })

        [void]$units.Add($vehicle)
        $rows.Add($row)
    }

    if ($outOfRange -gt 0) {
        Write-Warning "$FileName -- $outOfRange purchase(s) dated outside the report range $($RangeStart.ToString('yyyy-MM-dd')) to $($RangeEnd.ToString('yyyy-MM-dd')) (first: $firstOutOfRange). Imported anyway."
    }
    foreach ($m in $unknownMeasures.Keys) {
        $label = $(if ($m -eq "") { "(blank)" } else { "'$m'" })
        Write-Warning "$FileName -- Measure $label on $($unknownMeasures[$m]) row(s) isn't a known unit, so Litres was left at 0 for those rows. Add it to `$MeasureToLitres if it's valid."
    }

    $dates = @($rows | ForEach-Object { $_["PurchaseDate"] })
    return @{
        Rows         = $rows
        RowsInFile   = $rowsInFile
        RowsExcluded = $rowsExcluded
        Units        = $units.Count
        TotalLitres  = $totalLitres
        ScopeStart   = $(if ($dates.Count -gt 0) { ($dates | Measure-Object -Minimum).Minimum } else { $RangeStart })
        ScopeEnd     = $(if ($dates.Count -gt 0) { ($dates | Measure-Object -Maximum).Maximum } else { $RangeEnd })
    }
}

function Read-FcaHistory {
    # Weekly Effective Date + Canada Price rows from the FCA export.
    # Returns @{ Weeks = list of @{ EffectiveDate; CanadaPrice; _SourceRow };
    #           RowsInFile; RowsExcluded; RowsDuplicateFile }
    param([object]$Worksheet, [int]$HeaderRow, [string]$FileName)

    $ws = $Worksheet
    $lastRow = $ws.Dimension.End.Row
    $lastCol = $ws.Dimension.End.Column

    $dateCol = 0; $priceCol = 0
    for ($c = 1; $c -le $lastCol; $c++) {
        $raw = $ws.Cells[$HeaderRow, $c].Value
        if (Test-BlankCell $raw) { continue }
        $norm = Get-NormalizedHeader ([string]$raw)
        if (-not $FcaHeaderMap.ContainsKey($norm)) { continue }   # every other column: not read
        if ($FcaHeaderMap[$norm] -eq "EffectiveDate") {
            if ($dateCol -gt 0) { throw "'Effective Date' appears twice in header row $HeaderRow." }
            $dateCol = $c
        }
        else {
            if ($priceCol -gt 0) { throw "'Canada Price' appears twice in header row $HeaderRow." }
            $priceCol = $c
        }
    }
    # surcharge detail columns (optional, 2026-12-09)
    $detailCols = @{}
    for ($c = 1; $c -le $lastCol; $c++) {
        $raw = $ws.Cells[$HeaderRow, $c].Value
        if (Test-BlankCell $raw) { continue }
        $norm = Get-NormalizedHeader ([string]$raw)
        foreach ($k in $FcaDetailHeaderMap.Keys) { if ($FcaDetailHeaderMap[$k] -eq $norm -and -not $detailCols.ContainsKey($k)) { $detailCols[$k] = $c } }
    }
    if ($detailCols.Count -lt $FcaDetailHeaderMap.Count) {
        $absent = @($FcaDetailHeaderMap.Keys | Where-Object { -not $detailCols.ContainsKey($_) } | ForEach-Object { $FcaDetailHeaderMap[$_] })
        Write-Log ("  FCA export: no column(s) {0}; those values are left blank." -f ($absent -join ", "))
    }

    $missing = @()
    if ($dateCol -eq 0)  { $missing += "Effective Date" }
    if ($priceCol -eq 0) { $missing += "Canada Price" }
    if ($missing.Count -gt 0) { throw "Required column(s) missing from header row $($HeaderRow): $($missing -join ', ')." }

    $weeks = New-Object System.Collections.Generic.List[hashtable]
    $byDate = @{}
    $rowsInFile = 0; $rowsExcluded = 0; $rowsDuplicate = 0

    for ($r = $HeaderRow + 1; $r -le $lastRow; $r++) {
        Assert-CellsCalculated -Worksheet $ws -Row $r -Columns @($dateCol, $priceCol)

        $dateRaw  = $ws.Cells[$r, $dateCol].Value
        $priceRaw = $ws.Cells[$r, $priceCol].Value
        if ((Test-BlankCell $dateRaw) -and (Test-BlankCell $priceRaw)) { continue }

        $effective = ConvertTo-DateValue $dateRaw
        # Text under the date column with no price (e.g. a footnote) isn't a data row.
        if ($null -eq $effective -and (Test-BlankCell $priceRaw)) { continue }

        $rowsInFile++
        if ($null -eq $effective) {
            Write-Warning "$FileName row $r -- Effective Date '$dateRaw' isn't a readable date (Canada Price $priceRaw). Row skipped."
            Add-RowException -SourceRow $r -FieldName "Effective Date" -OriginalValue ([string]$dateRaw) -ErrorCode "BAD_DATE" `
                -ErrorText "Effective Date isn't a readable date (Canada Price $priceRaw)"
            $rowsExcluded++; continue
        }
        if (Test-BlankCell $priceRaw) {
            Write-Warning "$FileName row $r -- week of $($effective.ToString('yyyy-MM-dd')) has no Canada Price. Row skipped (a 0 would distort the average)."
            Add-RowException -SourceRow $r -RecordKey $effective.ToString('yyyy-MM-dd') -FieldName "Canada Price" -ErrorCode "NO_PRICE" `
                -ErrorText "Week has no Canada Price"
            $rowsExcluded++; continue
        }
        $price = ConvertTo-DecimalValue $priceRaw

        $key = $effective.ToString("yyyy-MM-dd")
        if ($byDate.ContainsKey($key)) {
            $rowsDuplicate++
            $first = $byDate[$key]
            if ($first.CanadaPrice -ne $price) {
                Write-Warning "$FileName row $r -- week of $key appears again with Canada Price $price (row $($first._SourceRow) has $($first.CanadaPrice)). Using row $($first._SourceRow)."
            }
            continue
        }

        $week = @{ EffectiveDate = $effective; CanadaPrice = $price; _SourceRow = $r }
        foreach ($k in $detailCols.Keys) {
            $dv = $ws.Cells[$r, $detailCols[$k]].Value
            $week[$k] = $(if (Test-BlankCell $dv) { $null } else { ConvertTo-DecimalValue $dv })
        }
        $byDate[$key] = $week
        $weeks.Add($week)
    }

    return @{ Weeks = $weeks; RowsInFile = $rowsInFile; RowsExcluded = $rowsExcluded; RowsDuplicateFile = $rowsDuplicate }
}

function Get-FcaMonthlyAverages {
    <#
    Pure calculation, no database access. Groups the weekly prices by the
    calendar month of their EffectiveDate and returns, oldest first, a list
    of @{ MonthStart; MonthEnd; Weeks; AvgCents; Price; Complete; Reason }.
    Price is dollars per litre at numeric(5,4) scale.

    Complete = the file covers the whole month on the weekly cadence:
      last week in the file + 7 days > month end   (no more weeks to come), and
      first week in the file - 7 days < month start (no earlier weeks missing).
    #>
    param([System.Collections.Generic.List[hashtable]]$Weeks)

    $results = New-Object System.Collections.Generic.List[object]
    if ($Weeks.Count -eq 0) { return , $results }

    $dates = @($Weeks | ForEach-Object { $_.EffectiveDate })
    $first = ($dates | Measure-Object -Minimum).Minimum
    $last  = ($dates | Measure-Object -Maximum).Maximum

    $groups = $Weeks | Group-Object { $_.EffectiveDate.ToString("yyyy-MM") } | Sort-Object Name
    foreach ($g in $groups) {
        $monthStart = [datetime]::ParseExact($g.Name + "-01", "yyyy-MM-dd", $Invariant)
        $monthEnd   = $monthStart.AddMonths(1).AddDays(-1)

        $sum = [decimal]0
        foreach ($w in $g.Group) { $sum += [decimal]$w.CanadaPrice }
        $avgCents = $sum / $g.Count
        $price = [Math]::Round($avgCents / $FcaCentsPerUnit, $FcaPriceScale, [MidpointRounding]::AwayFromZero)

        $reachesEnd  = $last.AddDays(7) -gt $monthEnd
        $coversStart = $first.AddDays(-7) -lt $monthStart
        $reason = $(if (-not $reachesEnd) { "month still in progress (latest week {0:yyyy-MM-dd})" -f $last }
                    elseif (-not $coversStart) { "file starts part-way through the month ({0:yyyy-MM-dd})" -f $first }
                    else { "" })

        $results.Add(@{
            MonthStart = $monthStart
            MonthEnd   = $monthEnd
            Weeks      = $g.Count
            AvgCents   = $avgCents
            Price      = $price
            Complete   = ($reachesEnd -and $coversStart)
            Reason     = $reason
        })
    }
    return , $results
}

# ----------------------------------------------------------------------------
# FCA weekly e-mail (2026-12-05): "Fuel Update Effective 2026-08-03" from info@fcafuel.org, saved from Outlook as
# .msg (drag it into the folder) or .eml. The body holds:
#     Effective Date / August 3, 2026 / ... / Domestic (Canada) / 202.0 / per litre
# -> one FCA week: Effective Date, Canada Price 202.0 (cents per litre), the same as one row of the FCA export.
# A .msg is an Outlook (OLE compound) file: Read-MsgBody reads its plain-text body stream (__substg1.0_1000001F)
# and subject (__substg1.0_0037001F) without Outlook.
# ----------------------------------------------------------------------------

function Read-CfbStreams {
    # Top-level streams of an OLE compound file (an Outlook .msg) -> @{ name = byte[] }, only the names asked for.
    param([byte[]]$B, [string[]]$Names)
    $u16 = { param($o) [BitConverter]::ToUInt16($B, $o) }
    $u32 = { param($o) [BitConverter]::ToUInt32($B, $o) }
    if ($B.Length -lt 512 -or [BitConverter]::ToUInt64($B, 0) -ne [uint64]::Parse("E11AB1A1E011CFD0", "AllowHexSpecifier")) {
        throw "not an Outlook .msg file (no compound file header)."
    }
    $ss = 1 -shl (& $u16 30); $mss = 1 -shl (& $u16 32)
    $end = [uint32]4294967290                              # >= this: end of chain / free / special
    $secOff = { param($sid) ([int64]$sid + 1) * $ss }
    # FAT sector list: 109 in the header, then the DIFAT chain
    $fatSecs = New-Object System.Collections.Generic.List[uint32]
    for ($i = 0; $i -lt 109; $i++) { $v = & $u32 (76 + 4 * $i); if ($v -lt $end) { $fatSecs.Add($v) } }
    $dif = & $u32 68; $guard = 0
    while ($dif -lt $end -and $guard -lt 10000) {
        $o = & $secOff $dif
        for ($i = 0; $i -lt ($ss / 4 - 1); $i++) { $v = & $u32 ($o + 4 * $i); if ($v -lt $end) { $fatSecs.Add($v) } }
        $dif = & $u32 ($o + $ss - 4); $guard++
    }
    $fat = New-Object System.Collections.Generic.List[uint32]
    foreach ($fs in $fatSecs) { $o = & $secOff $fs; for ($i = 0; $i -lt $ss / 4; $i++) { $fat.Add((& $u32 ($o + 4 * $i))) } }
    $chain = {
        param([uint32]$start)
        $ms = New-Object System.IO.MemoryStream; $sid = $start; $n = 0
        while ($sid -lt $end -and $n -lt 1000000) {
            $o = & $secOff $sid
            if ($o + $ss -gt $B.Length) { break }
            $ms.Write($B, [int]$o, $ss); $sid = $fat[[int]$sid]; $n++
        }
        , $ms.ToArray()
    }
    $dir = & $chain (& $u32 48)
    $entries = @()
    for ($o = 0; $o + 128 -le $dir.Length; $o += 128) {
        $nl = [BitConverter]::ToUInt16($dir, $o + 64)
        $entries += [PSCustomObject]@{
            Name  = $(if ($nl -ge 2) { [Text.Encoding]::Unicode.GetString($dir, $o, $nl - 2) } else { "" })
            Type  = $dir[$o + 66]
            Left  = [BitConverter]::ToUInt32($dir, $o + 68); Right = [BitConverter]::ToUInt32($dir, $o + 72)
            Child = [BitConverter]::ToUInt32($dir, $o + 76)
            Start = [BitConverter]::ToUInt32($dir, $o + 116); Size = [BitConverter]::ToUInt32($dir, $o + 120) }
    }
    $root = $entries[0]
    $mini = & $chain $root.Start
    $miniFat = New-Object System.Collections.Generic.List[uint32]
    $mfb = & $chain (& $u32 60)
    for ($i = 0; $i + 4 -le $mfb.Length; $i += 4) { $miniFat.Add([BitConverter]::ToUInt32($mfb, $i)) }
    $cutoff = & $u32 56
    # the root's own children (the message's properties, not those of attachments / recipients)
    $kids = New-Object System.Collections.Generic.List[object]
    $stack = New-Object System.Collections.Generic.Stack[uint32]
    if ($root.Child -lt $end) { $stack.Push($root.Child) }
    while ($stack.Count -gt 0) {
        $e = $entries[[int]$stack.Pop()]; $kids.Add($e)
        if ($e.Left -lt $end) { $stack.Push($e.Left) }; if ($e.Right -lt $end) { $stack.Push($e.Right) }
    }
    $out = @{}
    foreach ($e in $kids) {
        if ($e.Type -ne 2 -or $Names -notcontains $e.Name) { continue }
        if ($e.Size -lt $cutoff) {
            $ms = New-Object System.IO.MemoryStream; $sid = $e.Start; $n = 0
            while ($sid -lt $end -and $n -lt 100000) {
                $o = [int64]$sid * $mss
                if ($o + $mss -gt $mini.Length) { break }
                $ms.Write($mini, [int]$o, $mss); $sid = $miniFat[[int]$sid]; $n++
            }
            $data = $ms.ToArray()
        }
        else { $data = & $chain $e.Start }
        $len = [Math]::Min([int]$e.Size, $data.Length)
        $buf = New-Object byte[] $len; [Array]::Copy($data, $buf, $len)
        $out[$e.Name] = $buf
    }
    return $out
}

function Read-FcaEmail {
    # The FCA weekly e-mail -> the same object Read-FuelWorkbook returns for an FCA export, with one week.
    param([string]$FilePath)
    $fileName = Split-Path $FilePath -Leaf
    $body = $null; $subject = $null
    if ($FilePath -match '(?i)\.msg$') {
        $st = Read-CfbStreams -B ([IO.File]::ReadAllBytes($FilePath)) -Names @("__substg1.0_1000001F", "__substg1.0_0037001F")
        if ($st["__substg1.0_1000001F"]) { $body = [Text.Encoding]::Unicode.GetString($st["__substg1.0_1000001F"]).TrimEnd([char]0) }
        if ($st["__substg1.0_0037001F"]) { $subject = [Text.Encoding]::Unicode.GetString($st["__substg1.0_0037001F"]).TrimEnd([char]0) }
        if (-not $body) { throw "the e-mail has no plain-text body (open it in Outlook and save it again, or save it as .eml)." }
    }
    else {
        $raw = [IO.File]::ReadAllText($FilePath)
        if ($raw -match '(?im)^Subject:\s*(.+)$') { $subject = $Matches[1].Trim() }
        $text = $raw
        if ($raw -match '(?i)quoted-printable') {                        # =\r\n soft breaks, =XX bytes (UTF-8)
            $t = $raw -replace '=\r?\n', ''
            $bytes = New-Object System.Collections.Generic.List[byte]
            for ($i = 0; $i -lt $t.Length; $i++) {
                if ($t[$i] -eq '=' -and $i + 2 -lt $t.Length -and $t.Substring($i + 1, 2) -match '^[0-9A-Fa-f]{2}$') {
                    $bytes.Add([Convert]::ToByte($t.Substring($i + 1, 2), 16)); $i += 2
                }
                else { foreach ($x in [Text.Encoding]::UTF8.GetBytes([string]$t[$i])) { $bytes.Add($x) } }
            }
            $text = [Text.Encoding]::UTF8.GetString($bytes.ToArray())
        }
        $body = [System.Net.WebUtility]::HtmlDecode(($text -replace '(?s)<style.*?</style>', ' ' -replace '<[^>]+>', ' '))
    }
    $flat = ($body -replace '\s+', ' ')

    $eff = $null
    if ($flat -match '(?i)Effective Date\s+([A-Za-z]+\s+\d{1,2},\s*\d{4})') {
        $d = [datetime]::MinValue
        if ([datetime]::TryParseExact(($Matches[1] -replace '\s+', ' ' -replace ',\s*', ', '), "MMMM d, yyyy", $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { $eff = $d.Date }
    }
    $subjDate = $null
    if ($subject -match 'Effective\s+(\d{4}-\d{2}-\d{2})') { $subjDate = [datetime]::ParseExact($Matches[1], "yyyy-MM-dd", $Invariant) }
    if (-not $eff) { $eff = $subjDate }
    if (-not $eff) { throw "no 'Effective Date' found in the e-mail. Is this an FCA 'Fuel Update' e-mail?" }
    if ($subjDate -and $subjDate -ne $eff) {
        throw ("the subject says effective {0} but the body says {1}." -f $subjDate.ToString("yyyy-MM-dd"), $eff.ToString("yyyy-MM-dd"))
    }
    if ($flat -notmatch '(?i)Domestic \(Canada\)\s+([\d,]+(?:\.\d+)?)\s*(?:\S{0,3}\s*)?per litre') {
        throw "no 'Domestic (Canada) ... per litre' price found in the e-mail."
    }
    $cents = [decimal]::Parse($Matches[1].Replace(",", ""), $Invariant)
    if ($cents -lt 50 -or $cents -gt 500) { throw ("Canada price {0} cents per litre is outside 50 - 500; not loaded." -f $cents) }
    if ($eff.DayOfWeek -ne [DayOfWeek]::Monday) { Write-Warning ("{0} -- effective date {1} is a {2}, not a Monday." -f $fileName, $eff.ToString("yyyy-MM-dd"), $eff.DayOfWeek) }

    # Surcharge tables (2026-12-09): "417.9% change over base ... LTL2 8.8% 36.8% TL3 20.7% 86.5% Heavy TL4 23.2% 97.0%"
    # for Canada, then "USA 531.3 per gallon ... 374.4% change over base 391.8% combined ..." and the same three rows.
    # The second % on each row is the Est. cost impact (the surcharge). A value not found is left blank (WARNING).
    $week = @{ EffectiveDate = $eff; CanadaPrice = $cents; _SourceRow = 1 }
    $usAt = [regex]::Match($flat, '(?i)\bUSA\s+([\d,]+(?:\.\d+)?)\s*(?:\S{0,3}\s*)?per gallon')
    $caPart = $(if ($usAt.Success) { $flat.Substring(0, $usAt.Index) } else { $flat })
    $usPart = $(if ($usAt.Success) { $flat.Substring($usAt.Index) } else { "" })
    $pick = { param($text, $rx) $m = [regex]::Match($text, $rx); if ($m.Success) { [decimal]::Parse($m.Groups[1].Value.Replace(",", ""), $Invariant) } else { $null } }
    $rxCob = '(?i)([\d.]+)\s*%\s*change over base'
    $rxLtl = '(?i)\bLTL\d?\s+[\d.]+\s*%\s+([\d.]+)\s*%'
    $rxTl  = '(?i)(?<!Heavy )\bTL\d?\s+[\d.]+\s*%\s+([\d.]+)\s*%'
    $rxHtl = '(?i)Heavy TL\d?\s+[\d.]+\s*%\s+([\d.]+)\s*%'
    $week.CanadaChangeOverBase = & $pick $caPart $rxCob
    $week.CanadaLTLPct     = & $pick $caPart $rxLtl
    $week.CanadaTLPct      = & $pick $caPart $rxTl
    $week.CanadaHeavyTLPct = & $pick $caPart $rxHtl
    if ($usAt.Success) {
        $week.USPrice           = [decimal]::Parse($usAt.Groups[1].Value.Replace(",", ""), $Invariant)
        $week.USChangeOverBase  = & $pick $usPart $rxCob
        $week.CombinedImpactPct = & $pick $usPart '(?i)([\d.]+)\s*%\s*combined'
        $week.USLTLPct          = & $pick $usPart $rxLtl
        $week.USTLPct           = & $pick $usPart $rxTl
        $week.USHeavyTLPct      = & $pick $usPart $rxHtl
    }
    $notFound = @($FcaDetailHeaderMap.Keys | Where-Object { $null -eq $week[$_] })
    if ($notFound.Count) { Write-Warning ("{0} -- surcharge value(s) not found in the e-mail, left blank: {1}." -f $fileName, ($notFound -join ", ")) }

    $weeks = New-Object System.Collections.Generic.List[hashtable]
    $weeks.Add($week)
    return [PSCustomObject]@{
        Type = "FCA"; Weeks = $weeks; RowsInFile = 1; RowsExcluded = 0; RowsDuplicateFile = 0
        Summary = ("FCA e-mail: effective {0}, Canada {1} cents per litre, TL {2}%" -f $eff.ToString("yyyy-MM-dd"), $cents, $week.CanadaTLPct)
        ScopeStart = $eff; ScopeEnd = $eff
    }
}

function Get-FcaWeeksFromDb {
    # Every 'FCA Weekly' row, as weeks (cents per litre), so the monthly averages come from all the weeks loaded,
    # not only the ones in this file (an e-mail brings one week).
    param([System.Data.SqlClient.SqlConnection]$Connection)
    $weeks = New-Object System.Collections.Generic.List[hashtable]
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = "SELECT StartDate, Price FROM dbo.FuelPrice WHERE Location = @Location ORDER BY StartDate"
    $null = $cmd.Parameters.Add("@Location", [System.Data.SqlDbType]::VarChar, 50)
    $cmd.Parameters["@Location"].Value = $FcaWeeklyLocation
    $reader = $cmd.ExecuteReader()
    try {
        while ($reader.Read()) {
            $weeks.Add(@{ EffectiveDate = ([datetime]$reader["StartDate"]).Date; CanadaPrice = ([decimal]$reader["Price"] * $FcaCentsPerUnit); _SourceRow = 0 })
        }
    }
    finally { $reader.Close() }
    return , $weeks
}

function Read-FuelWorkbook {
    <#
    Opens the workbook, determines its type (filename, else title row),
    finds the header row and report month/range, and hands off to the
    type-specific reader. Returns a PSCustomObject:
      Type ("Tax" / "Detail"), Rows (hashtables keyed by destination column,
      plus _SourceRow), RowsInFile, RowsExcluded, Summary (console text),
      ScopeStart / ScopeEnd (range for the existing-key lookup)
    Throws on structural problems -- the caller fails the file.
    #>
    param([string]$FilePath, [string]$Type)

    $fileName = Split-Path $FilePath -Leaf
    $pkg = $null
    try {
        $pkg = Open-ExcelPackage -Path $FilePath
        $ws = $pkg.Workbook.Worksheets[1]
        if ($pkg.Workbook.Worksheets.Count -gt 1) {
            Write-Warning "$fileName has $($pkg.Workbook.Worksheets.Count) worksheets -- only the first ('$($ws.Name)') is imported."
        }
        if ($null -eq $ws.Dimension) { throw "Worksheet '$($ws.Name)' is empty." }

        $titleType = Get-TitleFileType $ws
        if (-not $Type) { $Type = $titleType }
        if (-not $Type) { throw "Can't tell what kind of file this is: the filename doesn't start with TAX_ / Fuel_Details / FCA_, and the sheet doesn't look like a Unit Tax Grid, Fuel Detail Report or FCA price history." }
        if ($titleType -and $titleType -ne $Type) {
            throw "Filename says this is a $($FileTypes[$Type].Label) file but the title row says $($FileTypes[$titleType].Label). Rename the file, then re-drop."
        }

        if ($Type -eq "FCA") {
            $headerRow = Find-HeaderRow -Worksheet $ws -Labels @("effective date")
            $fca = Read-FcaHistory -Worksheet $ws -HeaderRow $headerRow -FileName $fileName
            $dates = @($fca.Weeks | ForEach-Object { $_.EffectiveDate })
            $first = $(if ($dates.Count -gt 0) { ($dates | Measure-Object -Minimum).Minimum } else { $null })
            $last  = $(if ($dates.Count -gt 0) { ($dates | Measure-Object -Maximum).Maximum } else { $null })
            $summary = $(if ($first) { "Weeks={0} ({1} to {2})" -f $dates.Count, $first.ToString("yyyy-MM-dd"), $last.ToString("yyyy-MM-dd") } else { "Weeks=0" })
            Add-ImportDataDay $first; Add-ImportDataDay $last          # FeedRun DataFrom / DataTo (2026-12-02)
            return [PSCustomObject]@{
                Type              = $Type
                Weeks             = $fca.Weeks
                RowsInFile        = $fca.RowsInFile
                RowsExcluded      = $fca.RowsExcluded
                RowsDuplicateFile = $fca.RowsDuplicateFile
                Summary           = $summary
                ScopeStart        = $first
                ScopeEnd          = $last
            }
        }

        $headerRow = Find-HeaderRow $ws

        if ($Type -eq "Tax") {
            $periodStart = Get-ReportPeriod -Worksheet $ws -HeaderRow $headerRow -FileName $fileName
            $grid = Read-FuelTaxGrid -Worksheet $ws -HeaderRow $headerRow -PeriodStart $periodStart -FileName $fileName
            $summary = "Period={0} Units={1}" -f $periodStart.ToString("MMMM yyyy"), $grid.RowsInFile
            $scopeStart = $periodStart; $scopeEnd = $periodStart
            Add-ImportDataDay $periodStart; Add-ImportDataDay $periodStart.AddMonths(1).AddDays(-1)   # the whole month (2026-12-02)
        }
        else {
            $range = Get-DetailReportRange -Worksheet $ws -HeaderRow $headerRow -FileName $fileName
            $grid = Read-FuelDetailReport -Worksheet $ws -HeaderRow $headerRow -RangeStart $range.Start -RangeEnd $range.End -FileName $fileName
            $summary = "Range={0} to {1} Purchases={2} Units={3} Litres={4:N2}" -f `
                $range.Start.ToString("yyyy-MM-dd"), $range.End.ToString("yyyy-MM-dd"), $grid.RowsInFile, $grid.Units, $grid.TotalLitres
            $scopeStart = $grid.ScopeStart; $scopeEnd = $grid.ScopeEnd
            Add-ImportDataDay $range.Start; Add-ImportDataDay $range.End    # the report's range: quiet days count too (2026-12-02)
        }

        return [PSCustomObject]@{
            Type          = $Type
            Rows          = $grid.Rows
            RowsInFile    = $grid.RowsInFile
            RowsExcluded  = $grid.RowsExcluded
            Summary       = $summary
            ScopeStart    = $scopeStart
            ScopeEnd      = $scopeEnd
        }
    }
    finally {
        if ($pkg) { Close-ExcelPackage -ExcelPackage $pkg -NoSave }
    }
}

# ----------------------------------------------------------------------------
# Loading helpers
# ----------------------------------------------------------------------------

function Get-RowKey {
    # Case-insensitive dedup key from any indexable source (hashtable row or
    # SqlDataReader). Values are normalized so a row built from the workbook
    # and the same row read back from SQL produce the same key: numbers drop
    # trailing zeros (220.1 vs decimal(10,2) 220.10), dates use a fixed
    # format, text is trimmed and upper-cased, NULL/blank is "".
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

    # Typed DataTable (unlike the Truck import's all-string table) so decimal
    # rounding/clamping works on real numbers.
    $dataTable = New-Object System.Data.DataTable
    foreach ($name in $ColumnSpec.Keys) {
        $t = switch ($ColumnSpec[$name].Type) {
            "varchar"  { [string] }
            "decimal"  { [decimal] }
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
                    Write-Warning "Unit $($row['VehicleNumber']) (row $($row['_SourceRow'])) in $FileName -- $name value '$val' exceeds decimal($($spec.Precision),$($spec.Scale)) capacity, clamped to 0. Check the source workbook."
                    $num = [decimal]0
                }
                $val = $num
            }
            elseif ($spec.Type -eq "varchar" -and $val -ne [DBNull]::Value) {
                $s = [string]$val
                if ($s.Length -gt $spec.Length) {
                    Write-Warning "Unit $($row['VehicleNumber']) (row $($row['_SourceRow'])) in $FileName -- $name value '$s' (length $($s.Length)) exceeds varchar($($spec.Length)), truncated to '$($s.Substring(0, $spec.Length))'."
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

function Update-FuelPriceFca {
    <#
    Maintains the Location = 'FCA Monthly' rows ($FcaLocation) in dbo.FuelPrice for the complete
    months in the file: inserts missing months, updates changed ones -- all
    in one transaction. Other locations are never read or touched.
    Returns @{ Inserted; Updated; Unchanged; Incomplete; Skipped }.
    #>
    param([System.Data.SqlClient.SqlConnection]$Connection, [object]$Parsed, [string]$FileName)

    $months = Get-FcaMonthlyAverages -Weeks $Parsed.Weeks
    $complete   = @($months | Where-Object { $_.Complete })
    $incomplete = @($months | Where-Object { -not $_.Complete })
    Write-Log ("  FCA months (all weekly rows): {0} ({1} complete, {2} not yet complete)" -f $months.Count, $complete.Count, $incomplete.Count)
    foreach ($m in $incomplete) {
        Write-Log ("  FCA {0:yyyy-MM}: not written -- {1} ({2} week(s) so far, average {3})" -f $m.MonthStart, $m.Reason, $m.Weeks, $m.Price)
    }
    foreach ($m in $complete) {
        if ($m.Weeks -lt $FcaMinWeeks) {
            Write-Warning ("{0} -- FCA {1:yyyy-MM} has only {2} week(s) in the file; a week may be missing from the export. Written anyway." -f $FileName, $m.MonthStart, $m.Weeks)
        }
    }

    $result = @{ Inserted = 0; Updated = 0; Unchanged = 0; Incomplete = $incomplete.Count; Skipped = 0 }
    if ($complete.Count -eq 0) { return $result }

    # Existing FCA rows for the complete months' range, grouped by month.
    $rangeStart = ($complete | ForEach-Object { $_.MonthStart } | Measure-Object -Minimum).Minimum
    $rangeEnd   = ($complete | ForEach-Object { $_.MonthEnd } | Measure-Object -Maximum).Maximum
    $existing = @{}
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = "SELECT FuelPriceID, StartDate, Price FROM dbo.FuelPrice WHERE Location = @Location AND StartDate >= @First AND StartDate <= @Last"
    $null = $cmd.Parameters.Add("@Location", [System.Data.SqlDbType]::VarChar, 50)
    $cmd.Parameters["@Location"].Value = $FcaLocation
    $null = $cmd.Parameters.Add("@First", [System.Data.SqlDbType]::Date)
    $null = $cmd.Parameters.Add("@Last", [System.Data.SqlDbType]::Date)
    $cmd.Parameters["@First"].Value = $rangeStart
    $cmd.Parameters["@Last"].Value  = $rangeEnd
    $reader = $null
    try {
        $reader = $cmd.ExecuteReader()
        while ($reader.Read()) {
            $sd = ([datetime]$reader["StartDate"]).Date
            $key = $sd.ToString("yyyy-MM")
            if (-not $existing.ContainsKey($key)) { $existing[$key] = New-Object System.Collections.Generic.List[object] }
            $existing[$key].Add(@{ FuelPriceID = [int]$reader["FuelPriceID"]; StartDate = $sd; Price = [decimal]$reader["Price"] })
        }
    }
    finally {
        if ($reader -and -not $reader.IsClosed) { $reader.Close() }
    }
    Write-Log ("  Existing '{0}' rows for {1:yyyy-MM} to {2:yyyy-MM}: {3}" -f $FcaLocation, $rangeStart, $rangeEnd, (($existing.Values | ForEach-Object { $_.Count }) | Measure-Object -Sum).Sum)

    # Work out the actions first, then apply them in one transaction.
    $actions = New-Object System.Collections.Generic.List[object]
    foreach ($m in $complete) {
        $key = $m.MonthStart.ToString("yyyy-MM")
        # @( ) and not $( ) (2026-12-25): a month with one row came back as that row itself, whose Count is its 3 fields, so it
        # was reported as "3 rows" and a changed price was never updated. The same for the weeks below.
        $rows = @(if ($existing.ContainsKey($key)) { $existing[$key] })
        if ($rows.Count -eq 0) {
            $actions.Add(@{ Action = "Insert"; Month = $m })
        }
        elseif ($rows.Count -gt 1) {
            $ids = ($rows | ForEach-Object { $_.FuelPriceID }) -join ", "
            Write-Warning ("{0} -- FCA {1:yyyy-MM} has {2} '{3}' rows in dbo.FuelPrice (FuelPriceID {4}); none changed. Remove the extra row(s)." -f $FileName, $m.MonthStart, $rows.Count, $FcaLocation, $ids)
            $result.Skipped++
        }
        elseif ($rows[0].Price -ne $m.Price) {
            $actions.Add(@{ Action = "Update"; Month = $m; Row = $rows[0] })
        }
        else {
            $result.Unchanged++
        }
    }

    if ($actions.Count -gt 0) {
        $tx = $Connection.BeginTransaction()
        try {
            foreach ($a in $actions) {
                $c = $Connection.CreateCommand()
                $c.Transaction = $tx
                $pp = $c.Parameters.Add("@Price", [System.Data.SqlDbType]::Decimal)
                $pp.Precision = 5; $pp.Scale = $FcaPriceScale
                $pp.Value = $a.Month.Price
                if ($a.Action -eq "Insert") {
                    $c.CommandText = "INSERT INTO dbo.FuelPrice (StartDate, Location, Price) VALUES (@StartDate, @Location, @Price)"
                    $null = $c.Parameters.Add("@StartDate", [System.Data.SqlDbType]::Date)
                    $c.Parameters["@StartDate"].Value = $a.Month.MonthStart
                    $null = $c.Parameters.Add("@Location", [System.Data.SqlDbType]::VarChar, 50)
                    $c.Parameters["@Location"].Value = $FcaLocation
                    $c.ExecuteNonQuery() | Out-Null
                    $result.Inserted++
                    Write-Log ("  FCA {0:yyyy-MM}: inserted Price {1} ({2} weeks, average {3:0.00} cents)" -f $a.Month.MonthStart, $a.Month.Price, $a.Month.Weeks, $a.Month.AvgCents)
                }
                else {
                    # Location is in the WHERE clause too, as a guard: only ever an FCA row.
                    $c.CommandText = "UPDATE dbo.FuelPrice SET Price = @Price WHERE FuelPriceID = @FuelPriceID AND Location = @Location"
                    $null = $c.Parameters.Add("@FuelPriceID", [System.Data.SqlDbType]::Int)
                    $c.Parameters["@FuelPriceID"].Value = $a.Row.FuelPriceID
                    $null = $c.Parameters.Add("@Location", [System.Data.SqlDbType]::VarChar, 50)
                    $c.Parameters["@Location"].Value = $FcaLocation
                    $c.ExecuteNonQuery() | Out-Null
                    $result.Updated++
                    Write-Log ("  FCA {0:yyyy-MM}: updated FuelPriceID {1} Price {2} -> {3} ({4} weeks)" -f $a.Month.MonthStart, $a.Row.FuelPriceID, $a.Row.Price, $a.Month.Price, $a.Month.Weeks)
                }
            }
            $tx.Commit()
        }
        catch {
            try { $tx.Rollback() } catch { }
            throw
        }
    }
    return $result
}

function Update-FuelPriceFcaWeekly {
    <#
    Maintains the Location = 'FCA Weekly' rows in dbo.FuelPrice: one row per
    weekly FCA price in the file (every week, including the current month's),
    StartDate = the week's Effective Date, Price = Canada Price / 100 at
    numeric(5,4). Inserts missing weeks and updates changed ones, all in one
    transaction. Other locations are never read or touched.
    Returns @{ Inserted; Updated; Unchanged; Skipped }.
    #>
    param([System.Data.SqlClient.SqlConnection]$Connection, [object]$Parsed, [string]$FileName)

    $result = @{ Inserted = 0; Updated = 0; Unchanged = 0; Skipped = 0 }
    if ($Parsed.Weeks.Count -eq 0) { return $result }

    $dates = @($Parsed.Weeks | ForEach-Object { $_.EffectiveDate })
    $first = ($dates | Measure-Object -Minimum).Minimum
    $last  = ($dates | Measure-Object -Maximum).Maximum

    # Existing FCA Weekly rows in the file's range, by date.
    $existing = @{}
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = "SELECT FuelPriceID, StartDate, Price FROM dbo.FuelPrice WHERE Location = @Location AND StartDate >= @First AND StartDate <= @Last"
    $null = $cmd.Parameters.Add("@Location", [System.Data.SqlDbType]::VarChar, 50)
    $cmd.Parameters["@Location"].Value = $FcaWeeklyLocation
    $null = $cmd.Parameters.Add("@First", [System.Data.SqlDbType]::Date)
    $null = $cmd.Parameters.Add("@Last", [System.Data.SqlDbType]::Date)
    $cmd.Parameters["@First"].Value = $first
    $cmd.Parameters["@Last"].Value  = $last
    $reader = $null
    try {
        $reader = $cmd.ExecuteReader()
        while ($reader.Read()) {
            $key = ([datetime]$reader["StartDate"]).Date.ToString("yyyy-MM-dd")
            if (-not $existing.ContainsKey($key)) { $existing[$key] = New-Object System.Collections.Generic.List[object] }
            $existing[$key].Add(@{ FuelPriceID = [int]$reader["FuelPriceID"]; Price = [decimal]$reader["Price"] })
        }
    }
    finally {
        if ($reader -and -not $reader.IsClosed) { $reader.Close() }
    }
    Write-Log ("  Existing '{0}' rows for {1:yyyy-MM-dd} to {2:yyyy-MM-dd}: {3}" -f $FcaWeeklyLocation, $first, $last, [int](($existing.Values | ForEach-Object { $_.Count }) | Measure-Object -Sum).Sum)

    $actions = New-Object System.Collections.Generic.List[object]
    foreach ($w in ($Parsed.Weeks | Sort-Object { $_.EffectiveDate })) {
        $price = [Math]::Round([decimal]$w.CanadaPrice / $FcaCentsPerUnit, $FcaPriceScale, [MidpointRounding]::AwayFromZero)
        $key = $w.EffectiveDate.ToString("yyyy-MM-dd")
        $rows = @(if ($existing.ContainsKey($key)) { $existing[$key] })
        if ($rows.Count -eq 0) {
            $actions.Add(@{ Action = "Insert"; Date = $w.EffectiveDate; Price = $price; Cents = $w.CanadaPrice })
        }
        elseif ($rows.Count -gt 1) {
            $ids = ($rows | ForEach-Object { $_.FuelPriceID }) -join ", "
            Write-Warning ("{0} -- FCA week {1} has {2} '{3}' rows in dbo.FuelPrice (FuelPriceID {4}); none changed. Remove the extra row(s)." -f $FileName, $key, $rows.Count, $FcaWeeklyLocation, $ids)
            $result.Skipped++
        }
        elseif ($rows[0].Price -ne $price) {
            $actions.Add(@{ Action = "Update"; Date = $w.EffectiveDate; Price = $price; Cents = $w.CanadaPrice; Row = $rows[0] })
        }
        else {
            $result.Unchanged++
        }
    }

    if ($actions.Count -gt 0) {
        $tx = $Connection.BeginTransaction()
        try {
            foreach ($a in $actions) {
                $c = $Connection.CreateCommand()
                $c.Transaction = $tx
                $pp = $c.Parameters.Add("@Price", [System.Data.SqlDbType]::Decimal)
                $pp.Precision = 5; $pp.Scale = $FcaPriceScale
                $pp.Value = $a.Price
                $null = $c.Parameters.Add("@Location", [System.Data.SqlDbType]::VarChar, 50)
                $c.Parameters["@Location"].Value = $FcaWeeklyLocation
                if ($a.Action -eq "Insert") {
                    $c.CommandText = "INSERT INTO dbo.FuelPrice (StartDate, Location, Price) VALUES (@StartDate, @Location, @Price)"
                    $null = $c.Parameters.Add("@StartDate", [System.Data.SqlDbType]::Date)
                    $c.Parameters["@StartDate"].Value = $a.Date
                    $c.ExecuteNonQuery() | Out-Null
                    $result.Inserted++
                }
                else {
                    # Location in the WHERE clause too, as a guard: only ever an FCA Weekly row.
                    $c.CommandText = "UPDATE dbo.FuelPrice SET Price = @Price WHERE FuelPriceID = @FuelPriceID AND Location = @Location"
                    $null = $c.Parameters.Add("@FuelPriceID", [System.Data.SqlDbType]::Int)
                    $c.Parameters["@FuelPriceID"].Value = $a.Row.FuelPriceID
                    $c.ExecuteNonQuery() | Out-Null
                    $result.Updated++
                    Write-Log ("  FCA week {0:yyyy-MM-dd}: updated FuelPriceID {1} Price {2} -> {3}" -f $a.Date, $a.Row.FuelPriceID, $a.Row.Price, $a.Price)
                }
            }
            $tx.Commit()
        }
        catch {
            try { $tx.Rollback() } catch { }
            throw
        }
    }
    return $result
}

function Update-FuelPriceFcaDetail {
    <#
    2026-12-09: the surcharge detail of each week -> dbo.FuelPriceFcaDetail (EffectiveDate key): Canada price and the
    LTL / TL / Heavy TL Est. cost impact %, change over base, and the Canada-USA set. Missing week -> INSERT; a week
    already there is updated where this file has a value (a blank never wipes a stored value). One transaction.
    Skipped with a WARNING when the table isn't there yet (FuelPriceFcaDetail_Create.sql).
    Returns @{ Inserted; Updated; Unchanged }.
    #>
    param([System.Data.SqlClient.SqlConnection]$Connection, [object]$Parsed, [string]$FileName)
    $result = @{ Inserted = 0; Updated = 0; Unchanged = 0 }
    $chk = $Connection.CreateCommand(); $chk.CommandText = "SELECT OBJECT_ID('$FcaDetailTable', 'U')"
    if ($chk.ExecuteScalar() -eq [DBNull]::Value) {
        Write-Warning ("{0} -- {1} doesn't exist yet: the TL % / surcharge detail wasn't saved (run FuelPriceFcaDetail_Create.sql)." -f $FileName, $FcaDetailTable)
        return $result
    }
    $cols = @("CanadaPrice") + @($FcaDetailHeaderMap.Keys)
    $setList = ($cols | ForEach-Object { "$_ = COALESCE(@$_, $_)" }) -join ", "
    $diff = ($cols | ForEach-Object { "(@$_ IS NOT NULL AND ($_ IS NULL OR $_ <> @$_))" }) -join " OR "
    $sql = @"
IF NOT EXISTS (SELECT 1 FROM $FcaDetailTable WHERE EffectiveDate = @EffectiveDate)
BEGIN
    INSERT INTO $FcaDetailTable (EffectiveDate, $($cols -join ', '), SourceFile) VALUES (@EffectiveDate, $(($cols | ForEach-Object { "@$_" }) -join ', '), @SourceFile);
    SELECT 1;
END
ELSE IF EXISTS (SELECT 1 FROM $FcaDetailTable WHERE EffectiveDate = @EffectiveDate AND ($diff))
BEGIN
    UPDATE $FcaDetailTable SET $setList, SourceFile = @SourceFile, UpdatedAt = GETDATE() WHERE EffectiveDate = @EffectiveDate;
    SELECT 2;
END
ELSE SELECT 0;
"@
    $tx = $Connection.BeginTransaction()
    try {
        foreach ($w in $Parsed.Weeks) {
            $c = $Connection.CreateCommand(); $c.Transaction = $tx; $c.CommandText = $sql
            $null = $c.Parameters.Add("@EffectiveDate", [System.Data.SqlDbType]::Date); $c.Parameters["@EffectiveDate"].Value = $w.EffectiveDate
            foreach ($k in $cols) {
                $pp = $c.Parameters.Add("@$k", [System.Data.SqlDbType]::Decimal); $pp.Precision = 7; $pp.Scale = 1
                $v = $w[$k]; $pp.Value = $(if ($null -eq $v) { [DBNull]::Value } else { [Math]::Round([decimal]$v, 1, [MidpointRounding]::AwayFromZero) })
            }
            $null = $c.Parameters.Add("@SourceFile", [System.Data.SqlDbType]::VarChar, 260); $c.Parameters["@SourceFile"].Value = $FileName
            switch ([int]$c.ExecuteScalar()) { 1 { $result.Inserted++ } 2 { $result.Updated++ } default { $result.Unchanged++ } }
        }
        $tx.Commit()
    }
    catch { try { $tx.Rollback() } catch { }; throw }
    return $result
}

function Import-FuelFile {
    param(
        [string]$FilePath,
        [string]$Type,
        [System.Data.SqlClient.SqlConnection]$Connection
    )

    $fileName  = Split-Path $FilePath -Leaf
    $startTime = Get-Date
    $rowsRead = 0; $rowsInserted = 0; $rowsDuplicateDb = 0; $rowsDuplicateFile = 0; $rowsExcluded = 0
    $status = "Success"; $errorMessage = $null
    $fcaWeeks = $null; $fcaMonths = $null       # FCA: the weekly and monthly results, for the FeedRun counts

    try {
        $parsed = $(if ($FilePath -match '(?i)\.(msg|eml)$') { Read-FcaEmail -FilePath $FilePath }
                    else { Read-FuelWorkbook -FilePath $FilePath -Type $Type })
        $Type = $parsed.Type
        $cfg = $FileTypes[$Type]
        $rowsRead = $parsed.RowsInFile
        $rowsExcluded = $parsed.RowsExcluded

        Write-Log ("  Type={0} {1}" -f $Type, $parsed.Summary)

        if ($Type -eq "FCA") {
            # Maintains the Location = 'FCA Weekly' and 'FCA Monthly' rows in dbo.FuelPrice.
            # RowsInserted = FCA weeks + months inserted or updated.
            $rowsDuplicateFile = $parsed.RowsDuplicateFile
            if ($parsed.Weeks.Count -eq 0) {
                $status = "NoData"
            }
            else {
                # Every week -> 'FCA Weekly', then the complete months' averages -> 'FCA Monthly'.
                $wk = Update-FuelPriceFcaWeekly -Connection $Connection -Parsed $parsed -FileName $fileName
                Write-Log ("  FCA weeks: {0} inserted, {1} updated, {2} already current, {3} skipped (duplicate rows)" -f `
                    $wk.Inserted, $wk.Updated, $wk.Unchanged, $wk.Skipped)
                # monthly averages from every weekly row loaded (2026-12-05: an e-mail brings one week, so the file alone
                # can't complete a month); months already right are left alone
                $fca = Update-FuelPriceFca -Connection $Connection -Parsed @{ Weeks = (Get-FcaWeeksFromDb -Connection $Connection) } -FileName $fileName
                $fcaWeeks = $wk; $fcaMonths = $fca
                $det = Update-FuelPriceFcaDetail -Connection $Connection -Parsed $parsed -FileName $fileName
                Write-Log ("  FCA surcharge detail (TL % ...): {0} inserted, {1} updated, {2} already current" -f $det.Inserted, $det.Updated, $det.Unchanged)
                $rowsInserted = $fca.Inserted + $fca.Updated + $wk.Inserted + $wk.Updated
                Write-Log ("  FCA months: {0} inserted, {1} updated, {2} already current, {3} not yet complete, {4} skipped (duplicate rows)" -f `
                    $fca.Inserted, $fca.Updated, $fca.Unchanged, $fca.Incomplete, $fca.Skipped)
            }
        }
        elseif ($rowsRead -eq 0) {
            $status = "NoData"
        }
        else {
            # Existing keys for this file's date range only -- a single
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
        Type               = $Type
        StartTime          = $startTime
        EndTime            = (Get-Date)
        RowsRead           = $rowsRead
        RowsInserted       = $rowsInserted
        RowsDuplicateDb    = $rowsDuplicateDb
        RowsDuplicateFile  = $rowsDuplicateFile
        RowsExcluded       = $rowsExcluded
        Status             = $status
        ErrorMessage       = $errorMessage
        FcaWeeks           = $fcaWeeks
        FcaMonths          = $fcaMonths
    }
}

# ----------------------------------------------------------------------------
# Main -- skipped when the script is dot-sourced (lets the parsers be tested
# against sample workbooks without a database)
#
# Task flow (same as the other Task scripts):
#   Start Task -> work (count line per step) -> file recording ->
#   TaskHeader status -> End Task -> exit 0 (OK) / 1 (anything else).
#   An unexpected error logs TASK FAILED, sets TaskHeader to FAILED (best
#   effort) and exits 1 without an End Task row.
# ----------------------------------------------------------------------------

if ($MyInvocation.InvocationName -eq '.') { return }

$exitCode  = 1
$connection = $null

try {
    Start-ImportTask
    # a job that still passes the old folder as -InputPath gets the normal run, not the old folder only
    if ($InputPath -and $InputPath.TrimEnd('\') -eq $OldInputPath.TrimEnd('\')) { $InputPath = "" }
    $sources = @($(if ($InputPath) { $InputPath } else { $TaxPath; $DetailPath; $FcaPath; $OldInputPath }))
    Write-Log ("Input: {0} | Target: {1}/{2}" -f ($sources -join ", "), $SqlServer, $Database)

    # --- Prerequisites ---------------------------------------------------
    if ($InputPath -and -not (Test-Path $InputPath)) { throw "Input path not found: $InputPath" }
    foreach ($p in @($TaxPath, $DetailPath, $FcaPath)) {
        if (-not (Test-Path $p)) {
            New-Item -ItemType Directory -Path $p -Force | Out-Null
            Write-Log "Created folder $p"
        }
    }

    try {
        Import-Module ImportExcel -ErrorAction Stop
    }
    catch {
        throw "ImportExcel module could not be loaded for account $([Environment]::UserName): $($_.Exception.Message). Install it with: Install-Module ImportExcel -Scope AllUsers"
    }
    Write-Log ("ImportExcel {0} loaded." -f (Get-Module ImportExcel).Version)

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);MultipleActiveResultSets=True;"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()
    Write-Log ("Connected to {0}/{1} as {2}." -f $SqlServer, $Database, $credential.UserName)

    # --- Find files ------------------------------------------------------
    # "~$..." files are Excel lock files for workbooks open on someone's
    # desktop -- never data.
    $files = @(foreach ($src in $sources) {
        if (-not (Test-Path $src)) { continue }          # the old folder may be gone
        if (Test-Path $src -PathType Leaf) { Get-Item $src }
        else { Get-ChildItem -Path $src -File | Where-Object { $_.Extension -in @(".xlsx", ".msg", ".eml") -and $_.Name -notlike '~$*' } }
    })
    $kinds = $files | ForEach-Object { Get-FuelFileKind $_.Name } | Group-Object -NoElement
    $kindText = $(if ($files.Count -gt 0) { " (" + (($kinds | ForEach-Object { "$($_.Name) $($_.Count)" }) -join ", ") + ")" } else { "" })
    Write-Log ("Files found: {0}{1}" -f $files.Count, $kindText)

    # --- Import each file ------------------------------------------------
    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null
    $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))

        $type = (Get-FileNameInfo $file.Name).Type
        $result = Import-FuelFile -FilePath $file.FullName -Type $type -Connection $connection
        $results.Add($result)
        if ($result.Status -ne "Failed") { $lastImported = @{ Name = $file.Name; LastWriteTime = $file.LastWriteTime } }

        $what = $(if ($result.Type -eq "FCA") { "FCA weeks + months inserted/updated" } else { "inserted" })
        if ($result.Status -eq "Failed") {
            # One line with the reason, so the cause is on the same row in
            # TaskExecutionLog. Tax/Detail loads are a single bulk copy and
            # FCA updates run in one transaction, so a failure saves nothing.
            $saved = $(if ($result.RowsInserted -gt 0) { "{0} {1} before the error" -f $result.RowsInserted, $what } else { "nothing was saved" })
            Write-Log ("  Result: FAILED -- {0} (rows read {1}; {2}; file moved to Failed)" -f $result.ErrorMessage, $result.RowsRead, $saved) -Level ERROR
        }
        else {
            Write-Log ("  Result: {0}. Rows read {1}, {2} {3}, duplicates {4} (table) / {5} (file), excluded {6}." -f `
                $result.Status, $result.RowsRead, $result.RowsInserted, $what, $result.RowsDuplicateDb, $result.RowsDuplicateFile, $result.RowsExcluded)
        }

        $typeFolder = Get-FuelTypeFolder -Type $result.Type -File $file
        $destFolder = $(if ($result.Status -eq "Failed") { if ($ErrorPath) { $ErrorPath } else { Join-Path $typeFolder "Failed" } }
                        else { if ($ArchivePath) { $ArchivePath } else { Join-Path $typeFolder "Processed" } })
        # move + one per-file log row (Intranet Import Schedule) + its FeedRun row and rejected rows (CooneyImport)
        $fileDetail = $(if ($result.Status -eq "Failed") { $result.ErrorMessage }
            elseif ($result.Type -eq "FCA") { "{0} FCA weeks + months inserted / updated" -f $result.RowsInserted }
            else { "{0} rows inserted, {1} duplicate, {2} excluded" -f $result.RowsInserted, ($result.RowsDuplicateDb + $result.RowsDuplicateFile), $result.RowsExcluded })
        $counts = $null
        if ($result.Status -ne "Failed") {
            if ($result.Type -eq "FCA") {
                # source rows = weeks: new week Inserted, changed Updated, same Duplicate (also repeats in the file),
                # 2+ rows in FuelPrice Skipped. The monthly averages are derived rows: in the Detail only.
                $wk = $(if ($result.FcaWeeks) { $result.FcaWeeks } else { @{ Inserted = 0; Updated = 0; Unchanged = 0; Skipped = 0 } })
                $counts = @{ Received = $result.RowsRead; Inserted = $wk.Inserted; Updated = $wk.Updated; Rejected = $result.RowsExcluded
                             Duplicate = ($wk.Unchanged + $result.RowsDuplicateFile); Skipped = $wk.Skipped }
                if ($result.FcaMonths) {
                    $fileDetail += "; months: {0} inserted, {1} updated, {2} not yet complete" -f $result.FcaMonths.Inserted, $result.FcaMonths.Updated, $result.FcaMonths.Incomplete
                }
            }
            else {
                $counts = @{ Received = $result.RowsRead; Inserted = $result.RowsInserted; Updated = 0; Rejected = $result.RowsExcluded
                             Duplicate = ($result.RowsDuplicateDb + $result.RowsDuplicateFile); Skipped = 0 }
            }
        }
        [void](Complete-ImportFile -File $file -Folder $destFolder -Result $result.Status -Detail $fileDetail -Counts $counts -StartedAt $result.StartTime)
    }

    $ok      = @($results | Where-Object { $_.Status -eq "Success" })
    $noData  = @($results | Where-Object { $_.Status -eq "NoData" })
    $failed  = @($results | Where-Object { $_.Status -eq "Failed" })
    $sumOf = { param($list, $prop) $t = 0; foreach ($r in $list) { $t += [int]$r.$prop }; $t }
    $loadResults = @($results | Where-Object { $_.Type -ne "FCA" })
    $fcaResults  = @($results | Where-Object { $_.Type -eq "FCA" })
    $inserted = & $sumOf $loadResults "RowsInserted"
    $dupDb    = & $sumOf $results "RowsDuplicateDb"
    $dupFile  = & $sumOf $results "RowsDuplicateFile"
    $excluded = & $sumOf $results "RowsExcluded"
    $fcaUpd   = & $sumOf $fcaResults "RowsInserted"
    Write-Log ("Imports: {0} file(s), {1} OK, {2} no data, {3} failed. Rows: {4} inserted, {5} duplicate (table), {6} duplicate (file), {7} excluded. FCA weeks + months: {8} inserted/updated." -f `
        $results.Count, $ok.Count, $noData.Count, $failed.Count, $inserted, $dupDb, $dupFile, $excluded, $fcaUpd)

    # 2026-12-11: new card file / tax grid rows reach the fuel reports (FuelTransaction, Broker Pay Fuel Check, reconciliation)
    # through usp_FuelTransactionRefresh (script 07), which otherwise only runs with the hourly fuel yard import (Task 31).
    if ($inserted -gt 0 -and $connection) {
        try {
            $rc = $connection.CreateCommand()
            # the yard pump <-> card file *YF* pairs first (usp_FuelYardMatch, script 03), or a yard fill shows twice
            # (pump row + card file row) until the next fuel yard run
            $rc.CommandText = "IF OBJECT_ID('dbo.usp_FuelYardMatch', 'P') IS NOT NULL EXEC dbo.usp_FuelYardMatch; IF OBJECT_ID('dbo.usp_FuelTransactionRefresh', 'P') IS NOT NULL EXEC dbo.usp_FuelTransactionRefresh;"
            $rc.CommandTimeout = 1800
            $t0 = Get-Date
            [void]$rc.ExecuteNonQuery()
            Write-Log ("Fuel reports refreshed (usp_FuelYardMatch + usp_FuelTransactionRefresh) in {0:N0} s." -f ((Get-Date) - $t0).TotalSeconds)
        }
        catch { Write-Warning ("Fuel report refresh failed: {0}. The hourly fuel yard run (Task 31) will pick the new rows up." -f $_.Exception.Message) }
    }

    # --- TaskHeader status, End Task (CooneyImport): FAILED / WARNING / OK from what was logged ---------
    # LastFileName / LastFileDate = the last workbook imported (not failed) in this run; LastFileCount = files picked up.
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} OK, {1} no data, {2} failed. Rows: {3} inserted, {4} duplicate, {5} excluded. FCA weeks + months: {6} inserted/updated." -f `
            $ok.Count, $noData.Count, $failed.Count, $inserted, ($dupDb + $dupFile), $excluded, $fcaUpd })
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
