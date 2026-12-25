<#
.SYNOPSIS
    Imports the CBS Owner Operator (broker) pay workbook into
    dbo.BrokerPaySettlement / BrokerPayLine / BrokerPayItem / BrokerPayFuel.

.DESCRIPTION
    Task 23, same conventions as the Fuel and Gate imports: ImportExcel
    (EPPlus) to read the workbook, import_svc for the data load, files moved
    to Processed\ or Failed\ with a yyyyMMdd_HHmmss_ prefix. Logging
    (2026-12-02) through the shared import module
    C:\Imports\Lib\CooneyImport.psm1: Task status, the per-file log and one
    FeedRun row per workbook (unit sheets read / loaded / already loaded /
    skipped, SHA-256). TaskUser comes from the DPAPI file -TaskCredentialPath.

    Source: CBS_Owner_Operator_<Month>_<D>-<YYYY>_ppe.xlsx, one worksheet per
    unit (sheet name = unit number). "Template ..." sheets and sheets with no
    unit / driver are skipped. An old-format .xls is converted to a temporary
    .xlsx: with Excel when it is installed, otherwise (2026-12-10) with the
    Access Database Engine, logged as a WARNING to check its totals.

    Every block on a sheet is found by its label, not a fixed row (the rows
    shift from unit to unit):
      header     Company Name: / Driver: / Emp ID: / Business #: / Unit#: /
                 Pay Period End: / To Be Paid:
      revenue    the "Sub-total" row under the Miles - LD / Miles - MT /
                 Cement Gross / Hours / Bonus / Weekend headings ($ amounts)
      earnings   column A items between Sub-total and "Less: Deductions"
                 (Online Training, Payroll Adjustments, Company Truck,
                 Referrals, Misc Reimbursement, Orientation ...); the
                 unlabelled amount above "Less: Deductions" = total earnings
      deductions the "DEDUCTIONS:" list (Amount / HST / Total) down to "Total"
      net pay    "Net Pay"; "Holdback" in column A = holdback balance
      fuel       "CANADIAN FUEL" (Date / Location / Yard / Road litres /
                 vendor), "DEF PURCHASES" (Yard gallons / Road litres),
                 yard and road on one line = two purchases; a second
                 Location / Date after Road (2026-12-07) is the road
                 purchase's own place / day ("Toronto/ Esso" = place / vendor),
                 "FUEL SUMMARY" (litres and price per litre)
      payments   the "Order #" table (Order #, Date/Time, Shipper City,
                 Consignee City, Tractor, Trailer, Gross, Hourly, Bonus,
                 Weekend, Total) down to the first row with no order number.
                 Text typed in an amount cell ("Cancelled Dec 29",
                 "* Tripsheet not submitted") is kept as the line's Note.
      union local "Local 879" in the side notes (columns O onward), saved
                 as UnionLocal (2026-12-25, script 04). The other side notes
                 (repayment schedules) are not imported.

    The file FAILS and nothing is saved when: a unit sheet has no pay period
    end date or no payments table, a formula has no saved value, or the
    workbook can't be opened. Everything else loads with a WARNING:
      - payment lines that don't add up to the sheet's totals
      - total earnings - deductions <> net pay; deduction items <> Total
      - a fuel purchase or order date outside the pay period (typo years)
      - unit on the sheet <> sheet name; pay period differs between sheets
        or from the file name
    Duplicate: a unit + pay period already loaded is skipped (WARNING); the
    others in the file still load. A re-dropped file loads nothing, but fills
    in the union local of settlements that have none, and adds payment lines
    that an earlier version left out (after a split load) (2026-12-25).
    Carried forward: a unit sheet identical to the unit's previous loaded
    settlement (same driver, totals, payment lines and fuel; a sheet payroll
    didn't clear) is loaded with a WARNING and reviewed on the intranet
    (vBrokerPaySettlementRepeat). -SkipRepeats skips it instead. An order
    paid again on a later sheet (missed billing) is normal and loads quietly.
    Order # "-" or "0" = work with no order (stored blank).
    A folder of workbooks loads oldest pay period first.

    *** REQUIRES ***
    - Scripts 01 (tables + grants) and 02 (TaskHeader row 23) on CnySQL1.
    - Script 05 (BrokerPayFile) for the workbook copies the Intranet opens; without it they are skipped.
    - ImportExcel module (Install-Module ImportExcel -Scope AllUsers).
    - C:\Imports\Lib\CooneyImport.psm1 and C:\Imports\taskcred.xml (shared
      module and TaskUser credential; no password in this script).

.EXAMPLE
    .\Import-BrokerPay.ps1
.EXAMPLE
    .\Import-BrokerPay.ps1 -InputPath "C:\Imports\BrokerPay\CBS_Owner_Operator_January_3-2026_ppe.xlsx"
#>

[CmdletBinding()]
param(
    [string]$InputPath = "C:\Imports\BrokerPay",

    [string]$ArchivePath = "C:\Imports\BrokerPay\Processed",

    [string]$ErrorPath = "C:\Imports\BrokerPay\Failed",

    [string]$ConfigPath = "C:\Imports\sqlcred.xml",

    [string]$SqlServer = "CnySQL1",

    [string]$Database = "DBA",

    # Skip unit sheets identical to the previous pay period instead of loading
    # them with a warning (see Test-CarriedForward)
    [switch]$SkipRepeats,

    # Older workbooks run again: only fill in payment lines missing from pay sheets that are loaded.
    # A sheet that is not loaded is left alone, because it may have been deleted on the Intranet.
    [switch]$AddMissingOnly,

    # Load only these units (comma separated), and leave the workbook's other sheets alone. For an older workbook with one sheet that was missed.
    [string]$OnlyUnits,

    # With -OnlyUnits: those units' sheets are for the pay period in the file name, whatever date is typed on them.
    # For a sheet with the wrong date and no loads to show it (875, 2026-09-26: training pay only).
    [switch]$UseFilePeriod,

    [string]$LibPath = "C:\Imports\Lib\CooneyImport.psm1",       # shared import framework

    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"        # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task 23 (logging through CooneyImport). The data load itself uses import_svc (-ConfigPath) against -SqlServer.
# ----------------------------------------------------------------------------

$TaskNumber  = 23
$Description = "ImportBrokerPay"

$Invariant = [System.Globalization.CultureInfo]::InvariantCulture

# ----------------------------------------------------------------------------
# Setup
# ----------------------------------------------------------------------------

$SettlementTable = "dbo.BrokerPaySettlement"
$LineTable       = "dbo.BrokerPayLine"
$ItemTable       = "dbo.BrokerPayItem"
$FuelTable       = "dbo.BrokerPayFuel"

# Sheet size read (the real sheets are under 100 rows / 25 columns; a bigger
# "used range" is formatting, not data).
$MaxReadRows = 400
$MaxReadCols = 40

# HST on fuel / DEF (as on the sheet's fuel summary).
$HstRate = 0.13

# Rounding tolerance for the total checks.
$Tolerance = 0.02

# Deduction / earning name -> category (first match wins).
$DeductionCategories = @(
    @{ Pattern = '(?i)insp|90\s*day|^pm\b';       Category = 'Inspection' }
    @{ Pattern = '(?i)^ins([\s\-:]|$)|insurance|o/o\s*ins'; Category = 'Insurance' }
    @{ Pattern = '(?i)^fuel';                     Category = 'Fuel' }
    @{ Pattern = '(?i)^def';                      Category = 'DEF' }
    @{ Pattern = '(?i)union';                     Category = 'Union Dues' }
    @{ Pattern = '(?i)^lic';                      Category = 'Licence' }
    @{ Pattern = '(?i)repair';                    Category = 'Repairs' }
    @{ Pattern = '(?i)toll';                      Category = 'Tolls' }
    @{ Pattern = '(?i)wash';                      Category = 'Wash' }
    @{ Pattern = '(?i)holdback';                  Category = 'Holdback' }
    @{ Pattern = '(?i)fine';                      Category = 'Fines' }
    @{ Pattern = '(?i)^p\s*/?\s*c';               Category = 'PC' }
    @{ Pattern = '(?i)peoplenet|drivewyze|app\b'; Category = 'Technology' }
)
$EarningCategories = @(
    @{ Pattern = '(?i)train|orientation'; Category = 'Training' }
    @{ Pattern = '(?i)adjust';            Category = 'Payroll Adjustment' }
    @{ Pattern = '(?i)company truck';     Category = 'Company Truck' }
    @{ Pattern = '(?i)referr';            Category = 'Referral' }
    @{ Pattern = '(?i)reimburs';          Category = 'Reimbursement' }
)
# Column A items that are subtotals, not separate earnings.
$EarningSubtotalLabels = @('weekend', 'gross- cement', 'gross - cement', 'gross-cement', 'gross cement')

# ----------------------------------------------------------------------------
# Shared import framework (2026-12-02): logging, Task status, the per-file log and FeedRun counts live in
# C:\Imports\Lib\CooneyImport.psm1 (-LibPath). See that file's header. Until Start-ImportTask runs (e.g. when this
# script is dot-sourced to test the readers), Write-Log only writes to the console. This import keeps its own file
# move: the Processed\ name is chosen before the load, because it is saved as SourceFile.
# ----------------------------------------------------------------------------

if (-not (Test-Path -LiteralPath $LibPath)) { throw "Shared import module not found at $LibPath (copy imports\lib\CooneyImport.psm1 there)." }
Import-Module $LibPath -Force -DisableNameChecking
Initialize-ImportTask -TaskNumber $TaskNumber -Description $Description -TaskCredentialPath $TaskCredentialPath

# ----------------------------------------------------------------------------
# Cell helpers. A sheet is read once into a "grid": a hashtable keyed
# "row,col" -> cell value (EPPlus value: string, double, DateTime, bool).
# The readers below only use the grid, so they can be tested without Excel.
# ----------------------------------------------------------------------------

function Get-Cell {
    param($Sheet, [int]$Row, [int]$Col)
    return $Sheet.Grid["$Row,$Col"]
}

function Get-CellText {
    # Trimmed text, or $null for blank / "-" / "=". Whole numbers come back
    # without decimals (814 -> "814").
    param($Sheet, [int]$Row, [int]$Col)
    $v = Get-Cell $Sheet $Row $Col
    if ($null -eq $v) { return $null }
    if ($v -is [double] -or $v -is [decimal] -or $v -is [int] -or $v -is [long]) {
        $d = [decimal]$v
        if ($d -eq [Math]::Truncate($d)) { return ([long]$d).ToString($Invariant) }
        return $d.ToString($Invariant)
    }
    if ($v -is [datetime]) { return $v.ToString("yyyy-MM-dd HH:mm", $Invariant) }
    $t = ([string]$v).Trim()
    if ($t -eq '' -or $t -eq '-' -or $t -eq '=') { return $null }
    return $t
}

function Get-CellNumber {
    # Decimal, or $null when blank / text.
    param($Sheet, [int]$Row, [int]$Col)
    $v = Get-Cell $Sheet $Row $Col
    if ($null -eq $v) { return $null }
    if ($v -is [double] -or $v -is [decimal] -or $v -is [int] -or $v -is [long]) {
        if ([double]::IsNaN([double]$v)) { return $null }
        return [decimal]$v
    }
    $t = ([string]$v).Trim() -replace '[\$,]', ''
    $d = [decimal]0
    if ([decimal]::TryParse($t, [System.Globalization.NumberStyles]::Number, $Invariant, [ref]$d)) { return $d }
    return $null
}

function Get-CellDate {
    # EPPlus returns dates as DateTime or as OADate doubles; text dates too.
    param($Sheet, [int]$Row, [int]$Col)
    $v = Get-Cell $Sheet $Row $Col
    if ($null -eq $v) { return $null }
    if ($v -is [datetime]) { return $v }
    if ($v -is [double] -or $v -is [decimal] -or $v -is [int]) {
        $d = [double]$v
        if ($d -gt 20000 -and $d -lt 80000) { return [datetime]::FromOADate($d) }
        return $null
    }
    $t = ([string]$v).Trim()
    $dt = [datetime]::MinValue
    foreach ($f in @('yyyy-MM-dd', 'yyyy-MM-dd HH:mm', 'yyyy-MM-dd HH:mm:ss', 'M/d/yyyy', 'M/d/yyyy H:mm', 'M/d/yyyy h:mm:ss tt', 'd-MMM-yy', 'd-MMM-yyyy', 'MMM d, yyyy')) {
        if ([datetime]::TryParseExact($t, $f, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) { return $dt }
    }
    # 2026-12-11: a date with no year ("23-Nov", "1-Dec", "Nov 23"), e.g. a d-mmm cell read as text from an old .xls. The year
    # is the one that puts it closest to the sheet's pay period end ($script:DateYearRef, set per sheet): a "28-Dec" on a
    # sheet ending Jan 3 is last year's, a "2-Jan" on a sheet ending Dec 27 next year's.
    foreach ($f in @('d-MMM', 'dd-MMM', 'd MMM', 'dd MMM', 'MMM d', 'MMM dd', 'MMM-d', 'MMM-dd', 'd/MMM')) {
        if ([datetime]::TryParseExact($t, $f, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) {
            $ref = $(if ($script:DateYearRef) { [datetime]$script:DateYearRef } else { (Get-Date).Date })
            $best = $null
            foreach ($y in @(($ref.Year - 1), $ref.Year, ($ref.Year + 1))) {
                if ($dt.Month -eq 2 -and $dt.Day -eq 29 -and -not [datetime]::IsLeapYear($y)) { continue }
                $c = New-Object DateTime ($y, $dt.Month, $dt.Day)
                if ($null -eq $best -or [Math]::Abs(($c - $ref).TotalDays) -lt [Math]::Abs(($best - $ref).TotalDays)) { $best = $c }
            }
            return $best
        }
    }
    return $null
}

function Find-Label {
    # First cell (by row, then column) whose text matches $Pattern, within
    # the given rows / columns. Returns @{Row; Col} or $null.
    param($Sheet, [string]$Pattern, [int]$FromRow = 1, [int]$ToRow = 0, [int]$FromCol = 1, [int]$ToCol = 0)
    if ($ToRow -le 0) { $ToRow = $Sheet.MaxRow }
    if ($ToCol -le 0) { $ToCol = $Sheet.MaxCol }
    for ($r = $FromRow; $r -le $ToRow; $r++) {
        for ($c = $FromCol; $c -le $ToCol; $c++) {
            $v = Get-Cell $Sheet $r $c
            if ($v -is [string] -and $v.Trim() -match $Pattern) { return @{ Row = $r; Col = $c } }
        }
    }
    return $null
}

function Get-Category {
    param([string]$Name, $Map)
    foreach ($m in $Map) { if ($Name -match $m.Pattern) { return $m.Category } }
    return 'Other'
}

function Round2 {
    param($Value)
    if ($null -eq $Value) { return $null }
    return [Math]::Round([decimal]$Value, 2, [MidpointRounding]::AwayFromZero)
}

function Repair-TypoYear {
    # A December date typed with the new year (2026-12-23 on a pay period
    # ending 2026-01-03) is moved back a year when that lands it in the pay
    # period. Returns @{ Date; Fixed }.
    param($Date, [datetime]$Earliest, [datetime]$Latest)
    if ($null -eq $Date) { return @{ Date = $null; Fixed = $false } }
    $d = [datetime]$Date
    if ($d.Date -gt $Latest.AddDays(31)) {
        $back = $d.AddYears(-1)
        if ($back.Date -ge $Earliest -and $back.Date -le $Latest) { return @{ Date = $back; Fixed = $true } }
        # 2026-12-13: a late charge of last year's fill, typed without a year so Excel gave it this year
        # (870, pay period 2026-03-28: "6-Oct" read as 2026-10-06 for the 2025-10-06 Stinson fill).
        # Only when that lands within ~6 months before the sheet: a month typo (871, 2025-06-21 sheet: Jun 11 typed as
        # Sep 11) is left as typed, with the warning below, rather than moved to 2024.
        if ($back.Date -le $Latest -and $back.Date -ge $Latest.AddDays(-200)) { return @{ Date = $back; Fixed = $true } }
    }
    return @{ Date = $d; Fixed = $false }
}

function Format-Money {
    param($Value)
    if ($null -eq $Value) { return "n/a" }
    return ([decimal]$Value).ToString("N2", $Invariant)
}

# ----------------------------------------------------------------------------
# Workbook -> grids (the only part that needs EPPlus)
# ----------------------------------------------------------------------------

function Get-WorkbookSheets {
    param([string]$Path)
    $sheets = New-Object System.Collections.Generic.List[object]
    $pkg = Open-ExcelPackage -Path $Path
    try {
        foreach ($ws in $pkg.Workbook.Worksheets) {
            $grid = @{}
            $maxRow = 0; $maxCol = 0
            if ($ws.Dimension) {
                $maxRow = [Math]::Min($ws.Dimension.End.Row, $MaxReadRows)
                $maxCol = [Math]::Min($ws.Dimension.End.Column, $MaxReadCols)
            }
            $uncalculated = 0
            for ($r = 1; $r -le $maxRow; $r++) {
                for ($c = 1; $c -le $maxCol; $c++) {
                    $cell = $ws.Cells[$r, $c]
                    $v = $cell.Value
                    if ($null -eq $v -or ($v -is [double] -and [double]::IsNaN($v))) {
                        if ($cell.Formula) { $uncalculated++ }
                        continue
                    }
                    $grid["$r,$c"] = $v
                }
            }
            $sheets.Add([PSCustomObject]@{ Name = $ws.Name; Grid = $grid; MaxRow = $maxRow; MaxCol = $maxCol; Uncalculated = $uncalculated })
        }
    }
    finally {
        Close-ExcelPackage $pkg -NoSave
    }
    return $sheets
}

# ----------------------------------------------------------------------------
# One unit sheet -> settlement, lines, items, fuel. No database access.
# Returns $null for a sheet to skip (template / blank); throws when the
# sheet can't be read.
# ----------------------------------------------------------------------------

function Get-UnionLocal {
    # "Local 879" in the side notes, column O onward: returns "879". $null when the note has no number ("Local  ") or isn't there.
    param($Sheet)
    $f = Find-Label $Sheet '(?i)^local\s*#?\s*\d{1,5}$' 1 0 15 0
    if (-not $f) { return $null }
    return (([string](Get-Cell $Sheet $f.Row $f.Col)) -replace '\D', '')
}

function Read-UnitSheet {
    param($Sheet, [string]$FileName)

    $name = $Sheet.Name
    $where = "$FileName [$name]"
    if ($name -match '(?i)^template') { return $null }
    if ($Sheet.Uncalculated -gt 0) {
        throw ("sheet {0}: {1} formula cell(s) have no saved value. Open the workbook in Excel, save it, and drop it again." -f $name, $Sheet.Uncalculated)
    }

    # --- Header (label in one column, value in the next)
    $hdr = @{}
    foreach ($pair in @(
        @{ Key = 'Company';  Pattern = '(?i)^company\s*name\s*:?$' },
        @{ Key = 'Driver';   Pattern = '(?i)^driver\s*:?$' },
        @{ Key = 'EmpID';    Pattern = '(?i)^emp(loyee)?\s*id\s*:?$' },
        @{ Key = 'Business'; Pattern = '(?i)^business\s*#\s*:?$' },
        @{ Key = 'Unit';     Pattern = '(?i)^unit\s*#\s*:?$' },
        @{ Key = 'PeriodEnd';Pattern = '(?i)^pay\s*period\s*end\s*:?$' },
        @{ Key = 'PayDate';  Pattern = '(?i)^to\s*be\s*paid\s*:?$' })) {
        $hdr[$pair.Key] = Find-Label $Sheet $pair.Pattern 1 10 1 10
    }
    $unit   = if ($hdr.Unit)   { Get-CellText $Sheet $hdr.Unit.Row ($hdr.Unit.Col + 1) } else { $null }
    $driver = if ($hdr.Driver) { Get-CellText $Sheet $hdr.Driver.Row ($hdr.Driver.Col + 1) } else { $null }
    if (-not $unit -and -not $driver) { return $null }   # blank sheet

    if (-not $hdr.PeriodEnd) { throw "sheet ${name}: no 'Pay Period End:' label" }
    $periodEnd = Get-CellDate $Sheet $hdr.PeriodEnd.Row ($hdr.PeriodEnd.Col + 1)
    if (-not $periodEnd) { throw "sheet ${name}: 'Pay Period End:' has no date" }
    $periodEnd = $periodEnd.Date
    $script:DateYearRef = $periodEnd           # the year for dates typed without one (Get-CellDate), 2026-12-11
    $payDate = if ($hdr.PayDate) { $d = Get-CellDate $Sheet $hdr.PayDate.Row ($hdr.PayDate.Col + 1); if ($d) { $d.Date } else { $null } } else { $null }
    if (-not $unit) { $unit = $name.Trim() }
    if ($unit -ne $name.Trim()) {
        Write-Warning ("{0} -- Unit# on the sheet is {1} but the sheet is named {2}; stored as {1}." -f $where, $unit, $name)
    }

    $s = [ordered]@{
        PayPeriodEnd = $periodEnd; PayDate = $payDate; Unit = $unit
        CompanyName = $(if ($hdr.Company) { Get-CellText $Sheet $hdr.Company.Row ($hdr.Company.Col + 1) } else { $null })
        DriverName = $driver
        EmpID = $(if ($hdr.EmpID) { Get-CellText $Sheet $hdr.EmpID.Row ($hdr.EmpID.Col + 1) } else { $null })
        BusinessNumber = $(if ($hdr.Business) { Get-CellText $Sheet $hdr.Business.Row ($hdr.Business.Col + 1) } else { $null })
        MilesLoadedPay = $null; MilesEmptyPay = $null; CementGross = $null; HourlyPay = $null; BonusPay = $null; WeekendPay = $null
        OtherEarnings = [decimal]0; TotalEarnings = $null; Deductions = $null; DeductionsHST = $null; NetPay = $null; HoldbackBalance = $null
        FuelYardLitres = $null; FuelRoadLitres = $null; DEFLitres = $null; FuelPricePerLitre = $null
        FuelYardPrice = $null; FuelRoadPrice = $null; DEFPrice = $null
        FuelYardCost = $null; FuelRoadCost = $null; DEFCost = $null
        PaymentLines = 0; PaymentLinesTotal = $null; SheetName = $name
        UnionLocal = (Get-UnionLocal $Sheet)
    }
    $items = New-Object System.Collections.Generic.List[object]
    $lines = New-Object System.Collections.Generic.List[object]
    $fuel  = New-Object System.Collections.Generic.List[object]

    # --- Revenue: the Sub-total row under the revenue headings
    $sub = Find-Label $Sheet '(?i)^sub-?\s*total$' 1 0 1 2
    $lessDed = Find-Label $Sheet '(?i)^less\s*:?\s*deductions' 1 0 1 2
    if ($sub) {
        $heads = @{ MilesLoadedPay = '(?i)^miles\s*-\s*ld'; MilesEmptyPay = '(?i)^miles\s*-\s*mt'; CementGross = '(?i)^cement\s*gross';
                    HourlyPay = '(?i)^hours?$'; BonusPay = '(?i)^bonus$'; WeekendPay = '(?i)^weekend$' }
        foreach ($k in @($heads.Keys)) {
            $h = Find-Label $Sheet $heads[$k] 1 ($sub.Row - 1) 2 10
            if ($h) { $s[$k] = Round2 (Get-CellNumber $Sheet $sub.Row $h.Col) }
        }
    }
    else {
        Write-Warning "$where -- no 'Sub-total' row; revenue amounts left blank."
    }

    # --- Earnings items and total earnings (column A, between Sub-total and Less: Deductions)
    if ($sub -and $lessDed) {
        for ($r = $sub.Row + 1; $r -lt $lessDed.Row; $r++) {
            $label = Get-CellText $Sheet $r 1
            $amt = Get-CellNumber $Sheet $r 2
            if ($null -eq $amt) { continue }
            if (-not $label) { $s.TotalEarnings = Round2 $amt; continue }
            if ($EarningSubtotalLabels -contains $label.ToLowerInvariant()) { continue }
            if ($amt -ne 0) {
                $items.Add([PSCustomObject]@{ ItemType = 'Earning'; Item = $label; Category = (Get-Category $label $EarningCategories); Amount = (Round2 $amt); HST = $null; Total = (Round2 $amt) })
                $s.OtherEarnings += (Round2 $amt)
            }
        }
    }
    $ld = $null
    if ($lessDed) { $ld = Get-CellNumber $Sheet $lessDed.Row ($lessDed.Col + 1) }
    $net = Find-Label $Sheet '(?i)^net\s*pay$' 1 0 1 2
    if ($net) { $s.NetPay = Round2 (Get-CellNumber $Sheet $net.Row ($net.Col + 1)) }
    $hold = Find-Label $Sheet '(?i)^holdback$' 1 0 1 1
    if ($hold) { $s.HoldbackBalance = Round2 (Get-CellNumber $Sheet $hold.Row 2) }

    # --- Deductions list
    $dh = Find-Label $Sheet '(?i)deductions\s*:' 1 0 3 0
    if ($dh) {
        $nameCol = $dh.Col + 1
        $amtCol = $null; $hstCol = $null; $totCol = $null
        for ($c = $dh.Col; $c -le $dh.Col + 6; $c++) {
            $t = Get-CellText $Sheet $dh.Row $c
            if ($t -match '(?i)^amount$') { $amtCol = $c } elseif ($t -match '(?i)^hst$') { $hstCol = $c } elseif ($t -match '(?i)^total$') { $totCol = $c }
        }
        if (-not $amtCol) { $amtCol = $nameCol + 1; $hstCol = $nameCol + 2; $totCol = $nameCol + 3 }
        $sumItems = [decimal]0
        for ($r = $dh.Row + 1; $r -le [Math]::Min($dh.Row + 40, $Sheet.MaxRow); $r++) {
            $label = Get-CellText $Sheet $r $nameCol
            if (-not $label) { continue }
            if ($label -match '(?i)^total$') {
                $s.Deductions    = Round2 (Get-CellNumber $Sheet $r $totCol)
                $s.DeductionsHST = Round2 (Get-CellNumber $Sheet $r $hstCol)
                break
            }
            $a = Round2 (Get-CellNumber $Sheet $r $amtCol); $h = Round2 (Get-CellNumber $Sheet $r $hstCol); $t = Round2 (Get-CellNumber $Sheet $r $totCol)
            if ($null -eq $t) { $t = [decimal](0 + [decimal]$(if ($a) { $a } else { 0 }) + [decimal]$(if ($h) { $h } else { 0 })) }
            if ($t -ne 0 -or ($a -and $a -ne 0)) {
                $items.Add([PSCustomObject]@{ ItemType = 'Deduction'; Item = $label; Category = (Get-Category $label $DeductionCategories); Amount = $a; HST = $h; Total = $t })
                $sumItems += $t
            }
        }
        if ($null -ne $s.Deductions -and [Math]::Abs($sumItems - $s.Deductions) -gt $Tolerance) {
            Write-Warning ("{0} -- deduction items add up to {1} but the deductions Total is {2}." -f $where, (Format-Money $sumItems), (Format-Money $s.Deductions))
        }
    }
    if ($null -eq $s.Deductions -and $null -ne $ld) { $s.Deductions = Round2 ([Math]::Abs($ld)) }
    if ($null -ne $ld -and $null -ne $s.Deductions -and [Math]::Abs([Math]::Abs($ld) - $s.Deductions) -gt $Tolerance) {
        Write-Warning ("{0} -- 'Less: Deductions' is {1} but the deductions Total is {2}." -f $where, (Format-Money ([Math]::Abs($ld))), (Format-Money $s.Deductions))
    }
    if ($null -eq $s.TotalEarnings -and $null -ne $s.NetPay -and $null -ne $s.Deductions) { $s.TotalEarnings = $s.NetPay + $s.Deductions }
    if ($null -ne $s.TotalEarnings -and $null -ne $s.NetPay -and $null -ne $s.Deductions -and
        [Math]::Abs($s.TotalEarnings - $s.Deductions - $s.NetPay) -gt $Tolerance) {
        Write-Warning ("{0} -- total earnings {1} - deductions {2} is {3}, but Net Pay is {4}." -f $where, (Format-Money $s.TotalEarnings), (Format-Money $s.Deductions), (Format-Money ($s.TotalEarnings - $s.Deductions)), (Format-Money $s.NetPay))
    }

    # --- Fuel and DEF purchases
    $yearFixes = New-Object System.Collections.Generic.List[string]
    $earliest = $periodEnd.AddDays(-45)
    $latest   = $(if ($payDate) { $payDate } else { $periodEnd.AddDays(14) })
    $fuelHead = Find-Label $Sheet '(?i)^canadian\s*fuel$|^fuel\s*purchases$' 1 0 3 0
    $defHead  = Find-Label $Sheet '(?i)^def\s*purchases$' 1 0 3 0
    $sumHead  = Find-Label $Sheet '(?i)^fuel\s*summary$' 1 0 3 0
    foreach ($blk in @(
        @{ Type = 'Diesel'; Head = $fuelHead; End = $(if ($defHead) { $defHead.Row } elseif ($sumHead) { $sumHead.Row } else { 0 }) },
        @{ Type = 'DEF';    Head = $defHead;  End = $(if ($sumHead) { $sumHead.Row } else { 0 }) })) {
        if (-not $blk.Head) { continue }
        $hr = $blk.Head.Row + 1
        $cols = @{}
        for ($c = $blk.Head.Col; $c -le $blk.Head.Col + 8; $c++) {
            $t = Get-CellText $Sheet $hr $c
            if (-not $t) { continue }
            # 2026-12-07: a second Location / Date AFTER the Road column (unit 860, March 14 2026) belongs to the road
            # purchase on that line: yard and road bought on different days at different places
            $afterRoad = ($cols.Road -and $c -gt $cols.Road)
            if ($t -match '(?i)^date$') { if ($afterRoad) { if (-not $cols.RoadDate) { $cols.RoadDate = $c } } elseif (-not $cols.Date) { $cols.Date = $c } }
            elseif ($t -match '(?i)^location$') { if ($afterRoad) { if (-not $cols.RoadLoc) { $cols.RoadLoc = $c } } elseif (-not $cols.Loc) { $cols.Loc = $c } }
            elseif ($t -match '(?i)^yard') { $cols.Yard = $c }
            elseif ($t -match '(?i)^road') { $cols.Road = $c }
        }
        if (-not $cols.Date) { continue }
        # vendor: the unlabelled column after Road; not there when the road purchase has its own Location column
        $vendorCol = $(if ($cols.Road -and -not $cols.RoadLoc -and -not $cols.RoadDate) { $cols.Road + 1 } else { $null })
        if ($blk.Type -eq 'DEF') { $vendorCol = $null }
        $endRow = $(if ($blk.End -gt 0) { $blk.End - 1 } else { [Math]::Min($hr + 15, $Sheet.MaxRow) })
        for ($r = $hr + 1; $r -le $endRow; $r++) {
            $dt  = Get-CellDate $Sheet $r $cols.Date
            $loc = $(if ($cols.Loc) { Get-CellText $Sheet $r $cols.Loc } else { $null })
            $rdt  = $(if ($cols.RoadDate) { Get-CellDate $Sheet $r $cols.RoadDate } else { $null })
            $rloc = $(if ($cols.RoadLoc) { Get-CellText $Sheet $r $cols.RoadLoc } else { $null })
            if (-not $dt -and -not $loc -and -not $rdt -and -not $rloc) { continue }
            $yard = $(if ($cols.Yard) { Round2 (Get-CellNumber $Sheet $r $cols.Yard) } else { $null })
            $road = $(if ($cols.Road) { Round2 (Get-CellNumber $Sheet $r $cols.Road) } else { $null })
            $vc = $vendorCol
            # Litres typed one column right (in the vendor column), vendor after it
            if ($null -eq $road -and $null -eq $yard -and $vc -and $null -ne (Get-CellNumber $Sheet $r $vc)) {
                $road = Round2 (Get-CellNumber $Sheet $r $vc); $vc = $vc + 1
                Write-Warning ("{0} -- {1} purchase {2}: litres were typed in the vendor column; read as road litres." -f $where, $blk.Type, $loc)
            }
            if ((-not $yard) -and (-not $road)) { continue }     # a note, not a purchase
            $fix = Repair-TypoYear $dt $earliest $latest
            if ($fix.Fixed) { $yearFixes.Add(("{0} {1}" -f $blk.Type, $dt.ToString("yyyy-MM-dd"))); $dt = $fix.Date }
            # 2026-12-07: warn for any date after the pay period end (817, Dec 20 2025: Dec 16 typed as Dec 26)
            if ($dt -and ($dt.Date -lt $earliest -or $dt.Date -gt $periodEnd)) {
                Write-Warning ("{0} -- {1} purchase dated {2} ({3}) is outside the pay period ending {4}; stored as typed (a typo?)." -f $where, $blk.Type, $dt.ToString("yyyy-MM-dd"), $loc, $periodEnd.ToString("yyyy-MM-dd"))
            }
            $vendor = $(if ($vc) { Get-CellText $Sheet $r $vc } else { $null })
            $pDate = $(if ($dt) { $dt.Date } else { $null })
            # the road purchase's own date / place when the sheet has them (else the line's); "Toronto/ Esso" = place / vendor
            $rDate = $pDate; $rLoc = $loc
            if ($road -and $rdt) {
                $fx = Repair-TypoYear $rdt $earliest $latest
                if ($fx.Fixed) { $yearFixes.Add(("{0} road {1}" -f $blk.Type, $rdt.ToString("yyyy-MM-dd"))); $rdt = $fx.Date }
                if ($rdt.Date -lt $earliest -or $rdt.Date -gt $periodEnd) {
                    Write-Warning ("{0} -- {1} road purchase dated {2} ({3}) is outside the pay period ending {4}; stored as typed (a typo?)." -f $where, $blk.Type, $rdt.ToString("yyyy-MM-dd"), $rloc, $periodEnd.ToString("yyyy-MM-dd"))
                }
                $rDate = $rdt.Date
            }
            if ($road -and $rloc) {
                $parts = @($rloc -split '/', 2 | ForEach-Object { $_.Trim() })
                $rLoc = $(if ($parts[0]) { $parts[0] } else { $rloc })
                if ($parts.Count -gt 1 -and $parts[1] -and -not $vendor) { $vendor = $parts[1] }
            }
            # Yard and road on the same line are two purchases: one row each
            # (2026-10-20). The vendor column belongs to the road purchase.
            # DEF yard is in gallons (x 3.785 = litres).
            if ($yard) {
                $yl = $(if ($blk.Type -eq 'DEF') { [decimal]$yard * 3.785 } else { [decimal]$yard })
                $fuel.Add([PSCustomObject]@{ FuelType = $blk.Type; PurchaseDate = $pDate; Location = $loc
                    YardQty = $yard; RoadQty = $(if ($road) { [decimal]0 } else { $road }); Litres = (Round2 $yl)
                    Vendor = $(if ($road) { $null } else { $vendor }) })
            }
            if ($road) {
                $fuel.Add([PSCustomObject]@{ FuelType = $blk.Type; PurchaseDate = $rDate; Location = $rLoc
                    YardQty = $(if ($yard) { [decimal]0 } else { $yard }); RoadQty = $road; Litres = (Round2 $road)
                    Vendor = $vendor })
            }
            if ($yard -and $road) {
                Write-Log ("{0} -- {1}: yard {2} ({3} {4}) and road {5} ({6} {7}) on one line; saved as two purchases." -f $where, $blk.Type,
                    $yard, $(if ($pDate) { $pDate.ToString("yyyy-MM-dd") } else { '?' }), $loc,
                    $road, $(if ($rDate) { $rDate.ToString("yyyy-MM-dd") } else { '?' }), $(if ($vendor) { "$rLoc, $vendor" } else { $rLoc }))
            }
        }
    }
    # Fuel summary: litres, price per litre, subtotal, HST, total for Yard /
    # Road / DEF. A type listed twice (835 has two Road rows) is added up.
    if ($sumHead) {
        $c0 = $sumHead.Col
        for ($r = $sumHead.Row + 1; $r -le [Math]::Min($sumHead.Row + 7, $Sheet.MaxRow); $r++) {
            $lbl = Get-CellText $Sheet $r $c0
            if (-not $lbl) { continue }
            $kind = $(switch -regex ($lbl) { '(?i)^yard' { 'FuelYard' } '(?i)^road' { 'FuelRoad' } '(?i)^def' { 'DEF' } default { $null } })
            if (-not $kind) { continue }
            $lit   = Get-CellNumber $Sheet $r ($c0 + 1)
            $price = Get-CellNumber $Sheet $r ($c0 + 2)
            $total = Get-CellNumber $Sheet $r ($c0 + 5)
            if ($null -ne $lit)   { $s[$kind + 'Litres'] = Round2 ([decimal]$(if ($null -ne $s[$kind + 'Litres']) { $s[$kind + 'Litres'] } else { 0 }) + $lit) }
            if ($null -ne $total) { $s[$kind + 'Cost']   = Round2 ([decimal]$(if ($null -ne $s[$kind + 'Cost'])   { $s[$kind + 'Cost'] }   else { 0 }) + $total) }
            if ($null -ne $price -and $null -eq $s[$kind + 'Price']) { $s[$kind + 'Price'] = [Math]::Round($price, 4) }
        }
        $s.FuelPricePerLitre = $(if ($null -ne $s.FuelRoadPrice) { $s.FuelRoadPrice } else { $s.FuelYardPrice })
    }

    # Cost of each purchase at the sheet's price per litre, plus HST
    foreach ($f in $fuel) {
        $sub = [decimal]0; $priceUsed = $null
        if ($f.FuelType -eq 'DEF') {
            if ($null -ne $s.DEFPrice) { $sub = [decimal]$f.Litres * $s.DEFPrice; $priceUsed = $s.DEFPrice }
        }
        else {
            if ($f.YardQty -and $null -ne $s.FuelYardPrice) { $sub += [decimal]$f.YardQty * $s.FuelYardPrice; $priceUsed = $s.FuelYardPrice }
            if ($f.RoadQty -and $null -ne $s.FuelRoadPrice) { $sub += [decimal]$f.RoadQty * $s.FuelRoadPrice; $priceUsed = $s.FuelRoadPrice }
        }
        if ($null -ne $priceUsed) {
            $f | Add-Member -NotePropertyName PricePerLitre -NotePropertyValue $priceUsed
            $f | Add-Member -NotePropertyName Subtotal -NotePropertyValue (Round2 $sub)
            $f | Add-Member -NotePropertyName HST -NotePropertyValue (Round2 ($sub * $HstRate))
            $f | Add-Member -NotePropertyName Total -NotePropertyValue ((Round2 $sub) + (Round2 ($sub * $HstRate)))
        }
        else {
            foreach ($n in @('PricePerLitre', 'Subtotal', 'HST', 'Total')) { $f | Add-Member -NotePropertyName $n -NotePropertyValue $null }
        }
    }

    # The purchases listed should add up to what the fuel summary charges
    foreach ($chk in @(@{ Types = @('Diesel'); Cost = $(if ($null -ne $s.FuelYardCost -or $null -ne $s.FuelRoadCost) { [decimal]$(if ($s.FuelYardCost) { $s.FuelYardCost } else { 0 }) + [decimal]$(if ($s.FuelRoadCost) { $s.FuelRoadCost } else { 0 }) } else { $null }); Label = 'fuel' },
                       @{ Types = @('DEF'); Cost = $s.DEFCost; Label = 'DEF' })) {
        if ($null -eq $chk.Cost) { continue }
        $bought = [decimal]0
        foreach ($f in $fuel) { if ($chk.Types -contains $f.FuelType -and $f.Total) { $bought += $f.Total } }
        if ([Math]::Abs($bought - $chk.Cost) -gt 1) {
            Write-Warning ("{0} -- the {1} purchases listed come to {2} but the fuel summary charges {3} (a purchase left out of the summary?)." -f $where, $chk.Label, (Format-Money $bought), (Format-Money $chk.Cost))
        }
    }

    # The fuel / DEF deductions should equal the fuel summary
    foreach ($chk in @(@{ Cat = 'DEF'; Cost = $s.DEFCost; Label = 'DEF' },
                       @{ Cat = 'Fuel'; Cost = $(if ($null -ne $s.FuelYardCost -or $null -ne $s.FuelRoadCost) { [decimal]$(if ($s.FuelYardCost) { $s.FuelYardCost } else { 0 }) + [decimal]$(if ($s.FuelRoadCost) { $s.FuelRoadCost } else { 0 }) } else { $null }); Label = 'fuel' })) {
        if ($null -eq $chk.Cost) { continue }
        $ded = [decimal]0
        foreach ($it in $items) { if ($it.ItemType -eq 'Deduction' -and $it.Category -eq $chk.Cat -and $it.Total) { $ded += $it.Total } }
        if ([Math]::Abs($ded - $chk.Cost) -gt 1) {
            Write-Warning ("{0} -- {1} in the fuel summary is {2} but the {1} deductions are {3}." -f $where, $chk.Label, (Format-Money $chk.Cost), (Format-Money $ded))
        }
    }

    # --- Payments table
    $oh = Find-Label $Sheet '(?i)^order\s*#$' 1 0 1 3
    if (-not $oh) { throw "sheet ${name}: no 'Order #' payments table" }
    $pc = @{}
    for ($c = 1; $c -le [Math]::Min($Sheet.MaxCol, 20); $c++) {
        $t = Get-CellText $Sheet $oh.Row $c
        if (-not $t) { continue }
        switch -regex ($t) {
            '(?i)^order\s*#$'       { $pc.Order = $c }
            '(?i)^date'             { $pc.Date = $c }
            '(?i)^shipper'          { $pc.Shipper = $c }
            '(?i)^consignee'        { $pc.Consignee = $c }
            '(?i)^tractor'          { $pc.Tractor = $c }
            '(?i)^trailer'          { $pc.Trailer = $c }
            '(?i)^gross$'           { $pc.Gross = $c }
            '(?i)^hourly$'          { $pc.Hourly = $c }
            '(?i)^bonus$'           { $pc.Bonus = $c }
            '(?i)^weekend$'         { $pc.Weekend = $c }
            '(?i)^total$'           { if (-not $pc.Total) { $pc.Total = $c } }
        }
    }
    foreach ($req in @('Order', 'Gross', 'Total')) { if (-not $pc[$req]) { throw "sheet ${name}: payments table has no '$req' column" } }
    $sumGross = [decimal]0; $sumTotal = [decimal]0
    $sheetTotal = $null; $blankRun = 0
    for ($r = $oh.Row + 1; $r -le [Math]::Min($oh.Row + 80, $Sheet.MaxRow); $r++) {
        $order = Get-CellText $Sheet $r $pc.Order
        $dt = $(if ($pc.Date) { Get-CellDate $Sheet $r $pc.Date } else { $null })
        $tractor = $(if ($pc.Tractor) { Get-CellText $Sheet $r $pc.Tractor } else { $null })
        # 2026-12-25: the second stop of a split load has its own row with only the cities and an amount. It is a payment line,
        # not the totals row (which has no cities); before this, the lines below it were left out.
        $split = $(if (-not $order -and -not $dt -and -not $tractor -and $lines.Count -gt 0) {
            (($pc.Shipper -and (Get-CellText $Sheet $r $pc.Shipper)) -or ($pc.Consignee -and (Get-CellText $Sheet $r $pc.Consignee))) -and $null -ne (Get-CellNumber $Sheet $r $pc.Gross) } else { $false })
        if (-not $order -and -not $dt -and -not $tractor -and -not $split) {
            # the totals row (amounts, no order / date / tractor / city) ends the table
            if ($null -ne (Get-CellNumber $Sheet $r $pc.Gross)) { $sheetTotal = Get-CellNumber $Sheet $r $pc.Total; break }
            $blankRun++
            if ($blankRun -ge 5) { break }
            continue
        }
        $blankRun = 0
        $notes = New-Object System.Collections.Generic.List[string]
        if ($split) { $lastOrder = $null; foreach ($pl in $lines) { if ($pl.OrderNumber) { $lastOrder = $pl.OrderNumber } }; $notes.Add($(if ($lastOrder) { "Second stop of order $lastOrder" } else { "Second stop" })) }
        $amt = @{}
        foreach ($k in @('Gross', 'Hourly', 'Bonus', 'Weekend', 'Total')) {
            if (-not $pc[$k]) { continue }
            $n = Get-CellNumber $Sheet $r $pc[$k]
            if ($null -ne $n) { $amt[$k] = Round2 $n }
            else { $t = Get-CellText $Sheet $r $pc[$k]; if ($t) { $notes.Add($t) } }
        }
        $fix = Repair-TypoYear $dt $periodEnd.AddDays(-60) $periodEnd.AddDays(1)
        if ($fix.Fixed) { $yearFixes.Add(("order {0} {1}" -f $(if ($order) { $order } else { '(none)' }), $dt.ToString("yyyy-MM-dd"))); $dt = $fix.Date }
        if ($dt -and $dt.Date -gt $periodEnd.AddDays(1)) {
            Write-Warning ("{0} -- order {1} is dated {2}, after the pay period end {3}." -f $where, $order, $dt.ToString("yyyy-MM-dd"), $periodEnd.ToString("yyyy-MM-dd"))
        }
        $lines.Add([PSCustomObject]@{
            LineNumber = $lines.Count + 1
            OrderNumber = $(if ($order -and $order -match '[1-9]') { $order } else { $null })    # "-" or "0" = work with no order
            OrderDateTime = $dt
            ShipperCity   = $(if ($pc.Shipper)   { $x = Get-CellText $Sheet $r $pc.Shipper;   if ($x) { $x.TrimEnd('/', ' ') } else { $null } } else { $null })
            ConsigneeCity = $(if ($pc.Consignee) { $x = Get-CellText $Sheet $r $pc.Consignee; if ($x) { $x.TrimEnd('/', ' ') } else { $null } } else { $null })
            Tractor = $tractor
            Trailer = $(if ($pc.Trailer) { Get-CellText $Sheet $r $pc.Trailer } else { $null })
            Gross = $amt.Gross; Hourly = $amt.Hourly; Bonus = $amt.Bonus; Weekend = $amt.Weekend; Total = $amt.Total
            Note = $(if ($notes.Count -gt 0) { $j = ($notes -join '; '); $j.Substring(0, [Math]::Min($j.Length, 200)) } else { $null })
        })
        if ($amt.Gross) { $sumGross += $amt.Gross }
        if ($amt.Total) { $sumTotal += $amt.Total }
    }
    if ($yearFixes.Count -gt 0) {
        Write-Warning ("{0} -- {1} date(s) typed with the wrong year were moved back a year: {2}." -f $where, $yearFixes.Count, ($yearFixes -join ', '))
    }
    $s.PaymentLines = $lines.Count
    $s.PaymentLinesTotal = $(if ($null -ne $sheetTotal) { Round2 $sheetTotal } else { Round2 $sumTotal })
    if ($null -ne $sheetTotal -and [Math]::Abs($sumTotal - $sheetTotal) -gt $Tolerance) {
        Write-Warning ("{0} -- payment lines add up to {1} but the payments total is {2}." -f $where, (Format-Money $sumTotal), (Format-Money $sheetTotal))
    }
    if ($null -ne $s.CementGross -and [Math]::Abs($sumGross - $s.CementGross) -gt $Tolerance) {
        Write-Warning ("{0} -- payment lines Gross add up to {1} but Cement Gross is {2}." -f $where, (Format-Money $sumGross), (Format-Money $s.CementGross))
    }

    return [PSCustomObject]@{ Settlement = [PSCustomObject]$s; Lines = $lines; Items = $items; Fuel = $fuel }
}

function Test-OnlyUnit {
    # is this unit named in -OnlyUnits?
    param([string]$Unit)
    return (@($OnlyUnits -split ',' | ForEach-Object { $_.Trim() } | Where-Object { $_ }) -contains $Unit.Trim())
}

function Repair-SheetPeriod {
    # 2026-12-25: a new driver's sheet can keep the pay period end it was first made with (unit 875: 2026-09-12 on four later workbooks),
    # and was then taken for that earlier pay and skipped. Such a sheet gets the workbook's pay period and pay date, with a WARNING, when
    # the file name and at least half of the sheets give that date, and most of the sheet's own loads fall in its 14 days. Any other sheet keeps its date:
    # one that wasn't cleared since an earlier pay still has that pay's loads.
    param($Units, [string]$FileName)
    $fd = Get-FilePeriodDate $FileName
    if (-not $fd) { return }
    $right = @($Units | Where-Object { $_.Settlement.PayPeriodEnd -eq $fd })
    if ($right.Count * 2 -lt $Units.Count) { return }
    foreach ($u in $Units) {
        $s = $u.Settlement
        if ($s.PayPeriodEnd -eq $fd) { continue }
        if ($UseFilePeriod -and (Test-OnlyUnit $s.Unit)) {
            Write-Warning ("{0} [{1}] -- Pay Period End is typed as {2}; saved under {3} (-UseFilePeriod). Correct the date on the sheet." -f $FileName, $s.Unit, $s.PayPeriodEnd.ToString("yyyy-MM-dd"), $fd.ToString("yyyy-MM-dd"))
            $s.PayPeriodEnd = $fd
            $s.PayDate = $right[0].Settlement.PayDate
            continue
        }
        $dates = @($u.Lines | Where-Object { $_.OrderDateTime } | ForEach-Object { ([datetime]$_.OrderDateTime).Date })
        $in = @($dates | Where-Object { $_ -gt $fd.AddDays(-14) -and $_ -le $fd })
        if ($in.Count -eq 0 -or $in.Count * 2 -le $dates.Count) { continue }
        Write-Warning ("{0} [{1}] -- Pay Period End is typed as {2}, but {3} of its {4} dated loads are in the pay period ending {5}; saved under {5}. Correct the date on the sheet." -f `
            $FileName, $s.Unit, $s.PayPeriodEnd.ToString("yyyy-MM-dd"), $in.Count, $dates.Count, $fd.ToString("yyyy-MM-dd"))
        $s.PayPeriodEnd = $fd
        $s.PayDate = $right[0].Settlement.PayDate
    }
}

function Read-BrokerPayWorkbook {
    # All unit sheets of one workbook. Returns @{Units; Skipped; PeriodEnd; Summary}.
    param($Sheets, [string]$FileName)
    $units = New-Object System.Collections.Generic.List[object]
    $skipped = New-Object System.Collections.Generic.List[string]
    foreach ($sh in $Sheets) {
        $u = Read-UnitSheet -Sheet $sh -FileName $FileName
        if ($null -eq $u) { $skipped.Add($sh.Name); continue }
        $units.Add($u)
    }
    if ($units.Count -eq 0) { throw "no unit sheets found (only: $($skipped -join ', '))" }

    Repair-SheetPeriod -Units $units -FileName $FileName
    $periods = @($units | ForEach-Object { $_.Settlement.PayPeriodEnd } | Sort-Object -Unique)
    foreach ($pe in $periods) { Add-ImportDataDay $pe }        # FeedRun DataFrom / DataTo: the pay period end (2026-12-02)
    if ($periods.Count -gt 1) {
        $groups = $units | Group-Object { $_.Settlement.PayPeriodEnd.ToString("yyyy-MM-dd") } | Sort-Object Count
        $detail = ($groups | ForEach-Object { "{0}: units {1}" -f $_.Name, (($_.Group | ForEach-Object { $_.Settlement.Unit }) -join ', ') }) -join '; '
        Write-Warning ("{0} -- the sheets have different pay period end dates ({1}). Each sheet is stored with its own; check the odd one's Pay Period End cell." -f $FileName, $detail)
    }
    # File name date: ..._January_3-2026_ppe.xlsx
    if ($FileName -match '(?i)(?<m>[A-Za-z]+)[_ ](?<d>\d{1,2})[-_ ](?<y>\d{4})') {
        $fd = [datetime]::MinValue
        if ([datetime]::TryParseExact(("{0} {1} {2}" -f $Matches['m'], $Matches['d'], $Matches['y']), 'MMMM d yyyy', $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$fd)) {
            if (-not ($periods -contains $fd.Date)) {
                Write-Warning ("{0} -- the file name says {1} but the sheets' pay period end is {2}." -f $FileName, $fd.ToString("yyyy-MM-dd"), (($periods | ForEach-Object { $_.ToString("yyyy-MM-dd") }) -join ', '))
            }
        }
    }

    $net = [decimal]0; $lineCount = 0; $ded = 0
    foreach ($u in $units) { if ($u.Settlement.NetPay) { $net += $u.Settlement.NetPay }; $lineCount += $u.Lines.Count; $ded += @($u.Items | Where-Object { $_.ItemType -eq 'Deduction' }).Count }
    $summary = ("Pay period ending {0}: {1} unit sheet(s), {2} payment line(s), {3} deduction item(s), net pay {4}; skipped sheets: {5}." -f `
        (($periods | ForEach-Object { $_.ToString("yyyy-MM-dd") }) -join ', '), $units.Count, $lineCount, $ded, (Format-Money $net),
        $(if ($skipped.Count -gt 0) { $skipped -join ', ' } else { 'none' }))
    return [PSCustomObject]@{ Units = $units; Skipped = $skipped; Periods = $periods; Summary = $summary }
}

# ----------------------------------------------------------------------------
# Load
# ----------------------------------------------------------------------------

function Add-SqlParam {
    param($Command, [string]$Name, [System.Data.SqlDbType]$Type, [object]$Value, [int]$Size = 0, [byte]$Precision = 0, [byte]$Scale = 0)
    $p = $Command.Parameters.Add($Name, $Type)
    if ($Size -gt 0) { $p.Size = $Size }
    if ($Precision -gt 0) { $p.Precision = $Precision; $p.Scale = $Scale }
    if ($null -eq $Value) { $p.Value = [DBNull]::Value } else { $p.Value = $Value }
}

function Cut {
    param([object]$Text, [int]$Max)
    if ($null -eq $Text) { return $null }
    $t = [string]$Text
    if ($t.Length -gt $Max) { return $t.Substring(0, $Max) }
    return $t
}

# ----------------------------------------------------------------------------
# Carried-forward check (2026-10-20). A unit sheet that wasn't cleared (the
# driver quit) comes back in the next workbook unchanged. When it is identical
# to the unit's previous loaded settlement it is loaded with a WARNING (the
# intranet reviews repeats; -SkipRepeats skips it instead):
# same driver and Emp ID, same total earnings / deductions / net pay, and the
# same payment lines (order #, date/time, total) and fuel purchases (type,
# date, litres). It needs payment lines or fuel to compare, so an idle unit
# with only its usual deductions is never flagged. Orders paid again on a later
# sheet (missed billing) and no-order work are normal and are not flagged.
# ----------------------------------------------------------------------------

function Get-LineKey {
    param($OrderNumber, $OrderDateTime, $Total)
    $o = $(if ($null -ne $OrderNumber -and $OrderNumber -isnot [DBNull]) { ([string]$OrderNumber).Trim().ToUpperInvariant() } else { '' })
    # nearest minute: Excel times can be a hair under the minute, SQL datetime rounds them
    $d = $(if ($OrderDateTime -is [datetime]) { $OrderDateTime.AddSeconds(30).ToString('yyyy-MM-ddTHH:mm', $Invariant) } else { '' })
    $t = $(if ($null -ne $Total -and $Total -isnot [DBNull]) { ([decimal]$Total).ToString('F2', $Invariant) } else { '0.00' })
    return "$o|$d|$t"
}

function Get-FuelKey {
    param($FuelType, $PurchaseDate, $Litres)
    $d = $(if ($PurchaseDate -is [datetime]) { $PurchaseDate.ToString('yyyy-MM-dd', $Invariant) } else { '' })
    $l = $(if ($null -ne $Litres -and $Litres -isnot [DBNull]) { ([decimal]$Litres).ToString('F2', $Invariant) } else { '0.00' })
    return "$FuelType|$d|$l"
}

function Test-SameMoney {
    param($A, $B)
    $x = $(if ($null -eq $A -or $A -is [DBNull]) { [decimal]0 } else { [decimal]$A })
    $y = $(if ($null -eq $B -or $B -is [DBNull]) { [decimal]0 } else { [decimal]$B })
    return ([Math]::Abs($x - $y) -lt 0.005)
}

function Test-CarriedForward {
    # $Unit: a unit read from the workbook; $Prev: from Get-PreviousSettlement.
    # Returns $true when the sheet is identical to the previous settlement.
    param($Unit, $Prev)
    if ($null -eq $Prev) { return $false }
    $s = $Unit.Settlement
    if ($Unit.Lines.Count -eq 0 -and $Unit.Fuel.Count -eq 0) { return $false }
    if (([string]$s.DriverName).Trim() -ne ([string]$Prev.DriverName).Trim()) { return $false }
    if (([string]$s.EmpID).Trim() -ne ([string]$Prev.EmpID).Trim()) { return $false }
    foreach ($k in @('TotalEarnings', 'Deductions', 'NetPay')) { if (-not (Test-SameMoney $s.$k $Prev.$k)) { return $false } }
    $a = @($Unit.Lines | ForEach-Object { Get-LineKey $_.OrderNumber $_.OrderDateTime $_.Total } | Sort-Object)
    $b = @($Prev.LineKeys | Sort-Object)
    if (($a -join "`n") -ne ($b -join "`n")) { return $false }
    $a = @($Unit.Fuel | ForEach-Object { Get-FuelKey $_.FuelType $_.PurchaseDate $_.Litres } | Sort-Object)
    $b = @($Prev.FuelKeys | Sort-Object)
    if (($a -join "`n") -ne ($b -join "`n")) { return $false }
    return $true
}

function Get-PreviousSettlement {
    # The unit's latest loaded settlement before this pay period, with its line
    # and fuel keys; $null when there is none.
    param($Connection, [string]$Unit, [datetime]$PayPeriodEnd)
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = "SELECT TOP 1 SettlementID, PayPeriodEnd, DriverName, EmpID, TotalEarnings, Deductions, NetPay, PaymentLines, SourceFile FROM $SettlementTable WHERE Unit = @U AND PayPeriodEnd < @P ORDER BY PayPeriodEnd DESC;"
    Add-SqlParam $cmd "@U" ([System.Data.SqlDbType]::VarChar) (Cut $Unit 10) 10
    Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $PayPeriodEnd
    $prev = $null
    $rd = $cmd.ExecuteReader()
    try {
        if ($rd.Read()) {
            $prev = [PSCustomObject]@{
                SettlementID = $rd.GetInt32(0); PayPeriodEnd = $rd.GetDateTime(1)
                DriverName = $rd.GetValue(2); EmpID = $rd.GetValue(3)
                TotalEarnings = $rd.GetValue(4); Deductions = $rd.GetValue(5); NetPay = $rd.GetValue(6)
                PaymentLines = $rd.GetValue(7); SourceFile = $rd.GetValue(8)
                LineKeys = New-Object System.Collections.Generic.List[string]
                FuelKeys = New-Object System.Collections.Generic.List[string]
            }
        }
    } finally { $rd.Close() }
    if ($null -eq $prev) { return $null }

    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = "SELECT OrderNumber, OrderDateTime, Total FROM $LineTable WHERE SettlementID = @S; SELECT FuelType, PurchaseDate, Litres FROM $FuelTable WHERE SettlementID = @S;"
    Add-SqlParam $cmd "@S" ([System.Data.SqlDbType]::Int) $prev.SettlementID
    $rd = $cmd.ExecuteReader()
    try {
        while ($rd.Read()) { $prev.LineKeys.Add((Get-LineKey $rd.GetValue(0) $rd.GetValue(1) $rd.GetValue(2))) }
        if ($rd.NextResult()) { while ($rd.Read()) { $prev.FuelKeys.Add((Get-FuelKey ([string]$rd.GetValue(0)) $rd.GetValue(1) $rd.GetValue(2))) } }
    } finally { $rd.Close() }
    return $prev
}

function Get-FilePeriodDate {
    # Pay period from a CBS_Owner_Operator_<Month>_<D>-<YYYY>_ppe file name, so a
    # folder of workbooks loads oldest first (the carried-forward check compares
    # with the previous period). $null when the name doesn't match.
    param([string]$Name)
    # underscores or spaces: CBS_Owner_Operator_September_26-2026_ppe / CBS Owner Operator September 26-2026 ppe
    if ($Name -match '(?i)[_ ]([a-z]+)[_ ](\d{1,2})-(\d{4})[_ ]ppe') {
        try { return [datetime]::ParseExact(("{0} {1} {2}" -f $Matches[1].Substring(0, 3), $Matches[2], $Matches[3]), 'MMM d yyyy', $Invariant) } catch { }
    }
    return $null
}

function Convert-XlsToXlsx {
    # 2026-12-10: an old-format .xls is copied to a temporary .xlsx so the readers can open it.
    # Excel is used when it is installed; otherwise the Access Database Engine (already needed for the pump database)
    # reads every sheet cell by cell and EPPlus writes the .xlsx. No Excel needed.
    param([string]$Path)
    $tmp = Join-Path $env:TEMP ("brokerpay_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
    $xl = $null
    try { $xl = New-Object -ComObject Excel.Application } catch { $xl = $null }
    if ($xl) {
        $wb = $null
        try {
            $xl.Visible = $false; $xl.DisplayAlerts = $false; $xl.AskToUpdateLinks = $false
            $wb = $xl.Workbooks.Open($Path, 0, $true)
            $wb.SaveAs($tmp, 51)
            return $tmp
        }
        finally {
            if ($wb) { try { $wb.Close($false) } catch { }; [void][Runtime.InteropServices.Marshal]::ReleaseComObject($wb) }
            try { $xl.Quit() } catch { }; [void][Runtime.InteropServices.Marshal]::ReleaseComObject($xl)
            [GC]::Collect(); [GC]::WaitForPendingFinalizers()
        }
    }

    # --- no Excel: read with the Access Database Engine
    $inv = [System.Globalization.CultureInfo]::InvariantCulture
    $conn = $null; $errs = @()
    foreach ($prov in @("Microsoft.ACE.OLEDB.16.0", "Microsoft.ACE.OLEDB.12.0")) {
        try {
            $conn = New-Object System.Data.OleDb.OleDbConnection("Provider=$prov;Data Source=$Path;Extended Properties=`"Excel 8.0;HDR=NO;IMEX=1`";")
            $conn.Open(); break
        }
        catch { $errs += "$prov`: $($_.Exception.Message)"; $conn = $null }
    }
    if (-not $conn) { throw ("this is an old-format .xls and neither Excel nor the Access Database Engine could open it. Open it in Excel, Save As .xlsx, and drop the .xlsx. (" + ($errs -join " | ") + ")") }
    $pkg = $null
    try {
        $schema = $conn.GetOleDbSchemaTable([System.Data.OleDb.OleDbSchemaGuid]::Tables, $null)
        $sheets = @($schema.Rows | ForEach-Object { [string]$_["TABLE_NAME"] } | Where-Object { $_ -match "\$'?$" -and $_ -notmatch '_xlnm' })
        if (-not $sheets.Count) { throw "no sheets found in the .xls." }
        $pkg = New-Object OfficeOpenXml.ExcelPackage
        foreach ($sh in $sheets) {
            $name = $sh.Trim("'").TrimEnd('$')
            $cmd = $conn.CreateCommand()
            $cmd.CommandText = "SELECT * FROM [" + $sh.Trim("'") + "A1:IV65536]"      # anchored at A1 so columns keep their places
            $dt = New-Object System.Data.DataTable
            try { [void](New-Object System.Data.OleDb.OleDbDataAdapter($cmd)).Fill($dt) } catch { continue }
            $ws = $pkg.Workbook.Worksheets.Add($name)
            for ($r = 0; $r -lt $dt.Rows.Count; $r++) {
                for ($c = 0; $c -lt $dt.Columns.Count; $c++) {
                    $v = $dt.Rows[$r][$c]
                    if ($v -is [DBNull] -or $null -eq $v) { continue }
                    $cell = $ws.Cells[($r + 1), ($c + 1)]
                    if ($v -is [datetime]) { $cell.Value = $v; $cell.Style.Numberformat.Format = "yyyy-mm-dd hh:mm:ss"; continue }
                    if ($v -is [string]) {
                        $t = $v.Trim(); if ($t -eq "") { continue }
                        $d = 0.0
                        # numbers come back as text: write them as numbers, except long digit strings (card numbers) and leading zeros
                        if ($t -match '^-?\d+(\.\d+)?$' -and -not ($t -match '^\d{16,}$') -and -not ($t -match '^0\d') -and [double]::TryParse($t, [System.Globalization.NumberStyles]::Float, $inv, [ref]$d)) { $cell.Value = $d }
                        else { $cell.Value = $v }
                        continue
                    }
                    $cell.Value = $v
                }
            }
        }
        if ($pkg.Workbook.Worksheets.Count -eq 0) { throw "no sheet in the .xls could be read." }
        $pkg.SaveAs((New-Object System.IO.FileInfo($tmp)))
        Write-Warning ("{0}: old-format .xls read without Excel (Access Database Engine). Check its totals on the import page; if anything looks off, Save As .xlsx in Excel and drop that instead." -f [IO.Path]::GetFileName($Path))
        return $tmp
    }
    finally {
        if ($pkg) { $pkg.Dispose() }
        # 2026-12-11: close AND release the OLE DB pool, or the .xls stays locked and can't be moved to Processed
        try { $conn.Close(); $conn.Dispose() } catch { }
        [System.Data.OleDb.OleDbConnection]::ReleaseObjectPool()
        [GC]::Collect(); [GC]::WaitForPendingFinalizers()
    }
}

function Save-UnionLocals {
    # Fills BrokerPaySettlement.UnionLocal where it is still empty, for the units just loaded and for those already loaded, so
    # dropping an older workbook in again adds its locals. Never overwrites one. A problem here is a WARNING, never a failed import.
    param($Connection, $Units, [string]$FileName)
    try {
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT CASE WHEN COL_LENGTH('$SettlementTable', 'UnionLocal') IS NULL THEN 0 ELSE 1 END;"
        if ([int]$cmd.ExecuteScalar() -ne 1) { Write-Log "  Union local not saved: run 04_BrokerPay_AddUnionLocal.sql first."; return }
        $set = 0; $none = New-Object System.Collections.Generic.List[string]
        foreach ($u in $Units) {
            $s = $u.Settlement
            if (-not $s.UnionLocal) { $none.Add($s.Unit); continue }
            $cmd = $Connection.CreateCommand()
            $cmd.CommandText = "UPDATE $SettlementTable SET UnionLocal = @L WHERE PayPeriodEnd = @P AND Unit = @U AND UnionLocal IS NULL;"
            Add-SqlParam $cmd "@L" ([System.Data.SqlDbType]::VarChar) (Cut $s.UnionLocal 10) 10
            Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
            Add-SqlParam $cmd "@U" ([System.Data.SqlDbType]::VarChar) (Cut $s.Unit 10) 10
            $set += [int]$cmd.ExecuteNonQuery()
        }
        Write-Log ("  Union local saved for {0} unit(s).{1}" -f $set, $(if ($none.Count -gt 0) { " No local on the sheet: " + ($none -join ', ') + "." } else { "" }))
    }
    catch { Write-Warning ("{0} -- union locals were not saved (the pay itself is not affected): {1}" -f $FileName, $_.Exception.Message) }
}

function Save-WorkbookFiles {
    # 2026-12-25: a copy of each loaded workbook goes in dbo.BrokerPayFile (script 05), so the Intranet can open it. Covers every
    # workbook in BrokerPaySettlement with no copy yet that is still in Processed\, older ones too. A problem here never fails the import.
    param($Connection, [string]$Folder)
    try {
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT CASE WHEN OBJECT_ID('dbo.BrokerPayFile') IS NULL THEN 0 ELSE 1 END;"
        if ([int]$cmd.ExecuteScalar() -eq 0) { Write-Log "Workbook copies: dbo.BrokerPayFile is not there (run script 05); skipped."; return }
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT DISTINCT s.SourceFile FROM dbo.BrokerPaySettlement s WHERE s.SourceFile IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.BrokerPayFile f WHERE f.FileName = s.SourceFile);"
        $names = New-Object System.Collections.Generic.List[string]
        $rd = $cmd.ExecuteReader()
        try { while ($rd.Read()) { $names.Add(([string]$rd.GetValue(0)).Trim()) } } finally { $rd.Close() }
    }
    catch { Write-Warning ("Workbook copies: could not read the list ({0})." -f $_.Exception.Message); return }
    $stored = 0; $missing = 0
    foreach ($n in $names) {
        $path = Join-Path $Folder $n
        if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
            # dropped in again later: Processed\ has the same name with a newer time stamp. The latest one is stored, under the name the pay was loaded with.
            $plain = $n -replace '^(\d{8}_\d{6}_)+', ''
            $again = @(Get-ChildItem -LiteralPath $Folder -File | Where-Object { ($_.Name -replace '^(\d{8}_\d{6}_)+', '') -eq $plain } | Sort-Object Name)
            if ($again.Count -eq 0) { $missing++; Write-Log ("  No copy of {0} found." -f $n); continue }
            $path = $again[-1].FullName
            Write-Log ("  {0}: stored from {1} (dropped in again)." -f $n, $again[-1].Name)
        }
        try {
            $bytes = [IO.File]::ReadAllBytes($path)
            $sha = [System.Security.Cryptography.SHA256]::Create()
            try { $hash = [BitConverter]::ToString($sha.ComputeHash($bytes)).Replace('-', '').ToLowerInvariant() } finally { $sha.Dispose() }
            $cmd = $Connection.CreateCommand()
            $cmd.CommandText = "INSERT INTO dbo.BrokerPayFile (FileName, SizeBytes, Sha256, Data) VALUES (@F, @S, @H, @D);"
            Add-SqlParam $cmd "@F" ([System.Data.SqlDbType]::VarChar) $n 260
            Add-SqlParam $cmd "@S" ([System.Data.SqlDbType]::Int) $bytes.Length
            Add-SqlParam $cmd "@H" ([System.Data.SqlDbType]::Char) $hash 64
            Add-SqlParam $cmd "@D" ([System.Data.SqlDbType]::VarBinary) $bytes
            [void]$cmd.ExecuteNonQuery()
            $stored++
        }
        catch { Write-Warning ("Workbook copy of {0} was not stored: {1}" -f $n, $_.Exception.Message) }
    }
    Write-Log ("Workbook copies: {0} stored for the Intranet, {1} not in {2}." -f $stored, $missing, $Folder)
}

function Add-PaymentLine {
    param($Connection, $Transaction, [int]$SettlementID, $Settlement, $Line, [datetime]$Stamp)
    $s = $Settlement; $l = $Line; $V = [System.Data.SqlDbType]::VarChar; $D = [System.Data.SqlDbType]::Decimal
    $cmd = $Connection.CreateCommand(); $cmd.Transaction = $Transaction
    $cmd.CommandText = "INSERT INTO $LineTable (SettlementID, PayPeriodEnd, Unit, LineNumber, OrderNumber, OrderDateTime, ShipperCity, ConsigneeCity, Tractor, Trailer, Gross, Hourly, Bonus, Weekend, Total, Note, ImportDateTime) VALUES (@SID, @P, @U, @N, @O, @DT, @SC, @CC, @TR, @TL, @G, @H, @B, @W, @T, @NOTE, @IDT);"
    Add-SqlParam $cmd "@SID" ([System.Data.SqlDbType]::Int) $SettlementID
    Add-SqlParam $cmd "@P"   ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
    Add-SqlParam $cmd "@U"   $V (Cut $s.Unit 10) 10
    Add-SqlParam $cmd "@N"   ([System.Data.SqlDbType]::Int) $l.LineNumber
    Add-SqlParam $cmd "@O"   $V (Cut $l.OrderNumber 20) 20
    Add-SqlParam $cmd "@DT"  ([System.Data.SqlDbType]::DateTime) $l.OrderDateTime
    Add-SqlParam $cmd "@SC"  $V (Cut $l.ShipperCity 60) 60
    Add-SqlParam $cmd "@CC"  $V (Cut $l.ConsigneeCity 60) 60
    Add-SqlParam $cmd "@TR"  $V (Cut $l.Tractor 20) 20
    Add-SqlParam $cmd "@TL"  $V (Cut $l.Trailer 20) 20
    Add-SqlParam $cmd "@G"   $D $l.Gross 0 12 2
    Add-SqlParam $cmd "@H"   $D $l.Hourly 0 12 2
    Add-SqlParam $cmd "@B"   $D $l.Bonus 0 12 2
    Add-SqlParam $cmd "@W"   $D $l.Weekend 0 12 2
    Add-SqlParam $cmd "@T"   $D $l.Total 0 12 2
    Add-SqlParam $cmd "@NOTE" $V (Cut $l.Note 200) 200
    Add-SqlParam $cmd "@IDT" ([System.Data.SqlDbType]::DateTime) $Stamp
    [void]$cmd.ExecuteNonQuery()
}

function Add-MissingLines {
    # A settlement already loaded with fewer payment lines than its sheet has: until 2026-12-25 the lines after a split load were left
    # out. Adds the missing ones. Only when the sheet is the same one: same net pay and total earnings, and the lines that are loaded are
    # the sheet's own first lines. Anything else is a WARNING and nothing changes. Returns the number of lines added.
    param($Connection, $Units, [string]$FileName)
    $added = 0
    foreach ($u in $Units) {
        $s = $u.Settlement
        try {
            $cmd = $Connection.CreateCommand()
            $cmd.CommandText = "SELECT S.SettlementID, S.NetPay, S.TotalEarnings, L.LineNumber, L.OrderNumber, L.OrderDateTime, L.Total FROM $SettlementTable S LEFT JOIN $LineTable L ON L.SettlementID = S.SettlementID WHERE S.PayPeriodEnd = @P AND S.Unit = @U ORDER BY L.LineNumber;"
            Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
            Add-SqlParam $cmd "@U" ([System.Data.SqlDbType]::VarChar) (Cut $s.Unit 10) 10
            $sid = $null; $net = $null; $earn = $null; $have = New-Object System.Collections.Generic.List[string]
            $rd = $cmd.ExecuteReader()
            try {
                while ($rd.Read()) {
                    $sid = $rd.GetValue(0); $net = $rd.GetValue(1); $earn = $rd.GetValue(2)
                    if ($rd.GetValue(3) -isnot [DBNull]) { $have.Add((Get-LineKey $rd.GetValue(4) $rd.GetValue(5) $rd.GetValue(6))) }
                }
            } finally { $rd.Close() }
            if ($null -eq $sid -or $have.Count -ge $u.Lines.Count) { continue }
            $same = (Test-SameMoney $s.NetPay $net) -and (Test-SameMoney $s.TotalEarnings $earn)
            for ($i = 0; $same -and $i -lt $have.Count; $i++) { $l = $u.Lines[$i]; if ((Get-LineKey $l.OrderNumber $l.OrderDateTime $l.Total) -ne $have[$i]) { $same = $false } }
            if (-not $same) {
                Write-Warning ("{0} [{1}] -- {2} payment line(s) are loaded and the sheet has {3}, but the sheet has changed since, so nothing was added." -f $FileName, $s.Unit, $have.Count, $u.Lines.Count)
                continue
            }
            $tx = $Connection.BeginTransaction()
            try {
                for ($i = $have.Count; $i -lt $u.Lines.Count; $i++) {
                    Add-PaymentLine -Connection $Connection -Transaction $tx -SettlementID ([int]$sid) -Settlement $s -Line $u.Lines[$i] -Stamp (Get-Date)
                }
                $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
                $cmd.CommandText = "UPDATE $SettlementTable SET PaymentLines = @N, PaymentLinesTotal = @T WHERE SettlementID = @S;"
                Add-SqlParam $cmd "@N" ([System.Data.SqlDbType]::Int) $s.PaymentLines
                Add-SqlParam $cmd "@T" ([System.Data.SqlDbType]::Decimal) $s.PaymentLinesTotal 0 12 2
                Add-SqlParam $cmd "@S" ([System.Data.SqlDbType]::Int) ([int]$sid)
                [void]$cmd.ExecuteNonQuery()
                $tx.Commit()
            }
            catch { try { $tx.Rollback() } catch { }; throw }
            $added += ($u.Lines.Count - $have.Count)
            Write-Log ("  [{0}] {1} payment line(s) added that an earlier import left out." -f $s.Unit, ($u.Lines.Count - $have.Count))
        }
        catch { Write-Warning ("{0} [{1}] -- missing payment lines were not added: {2}" -f $FileName, $s.Unit, $_.Exception.Message) }
    }
    return $added
}

function Import-BrokerPayFile {
    # $StoredName: the name the file is filed under in Processed\ / Failed\
    # (yyyyMMdd_HHmmss_<name>), saved as SourceFile so it points at a real file.
    param([string]$FilePath, $Connection, [string]$StoredName)

    # Saved as SourceFile and used in the log: the name it is filed under
    # (2026-10-25), else the name without any old yyyyMMdd_HHmmss_ stamp.
    $fileName = $(if ($StoredName) { $StoredName } else { [IO.Path]::GetFileName($FilePath) -replace '^(\d{8}_\d{6}_)+', '' })
    $status = "Success"; $errorMessage = $null
    $loaded = 0; $dupes = 0; $repeats = 0; $linesIn = 0; $netLoaded = [decimal]0
    $unitsRead = 0; $repeatsSkipped = 0; $startTime = Get-Date

    $readPath = $FilePath; $tmpXlsx = $null
    try {
        if ([IO.Path]::GetExtension($FilePath) -ieq '.xls') {
            $tmpXlsx = Convert-XlsToXlsx -Path $FilePath
            $readPath = $tmpXlsx
            Write-Log ("  Old-format .xls: converted to a temporary .xlsx to read it (the original is filed as it is).")
        }
        $sheets = Get-WorkbookSheets -Path $readPath
        $wb = Read-BrokerPayWorkbook -Sheets $sheets -FileName $fileName
        Write-Log ("  " + $wb.Summary)
        $unitsRead = $wb.Units.Count

        # Already loaded (unit + period)?
        $existing = New-Object 'System.Collections.Generic.HashSet[string]'
        foreach ($p in $wb.Periods) {
            $cmd = $Connection.CreateCommand()
            $cmd.CommandText = "SELECT Unit FROM $SettlementTable WHERE PayPeriodEnd = @P;"
            Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $p
            $rd = $cmd.ExecuteReader()
            try { while ($rd.Read()) { [void]$existing.Add($p.ToString("yyyy-MM-dd") + "|" + ([string]$rd.GetValue(0)).Trim().ToUpperInvariant()) } }
            finally { $rd.Close() }
        }

        $toLoad = New-Object System.Collections.Generic.List[object]
        $dupList = New-Object System.Collections.Generic.List[string]
        foreach ($u in $wb.Units) {
            $key = $u.Settlement.PayPeriodEnd.ToString("yyyy-MM-dd") + "|" + $u.Settlement.Unit.ToUpperInvariant()
            if ($existing.Contains($key)) { $dupList.Add($u.Settlement.Unit) } else { $toLoad.Add($u) }
        }
        if ($OnlyUnits -and $toLoad.Count -gt 0) {
            $other = @($toLoad | Where-Object { -not (Test-OnlyUnit $_.Settlement.Unit) } | ForEach-Object { $_.Settlement.Unit })
            if ($other.Count -gt 0) { Write-Log ("  -OnlyUnits {0}: {1} other unit(s) in the workbook are not in the pay data and were left out: {2}." -f $OnlyUnits, $other.Count, ($other -join ', ')) }
            $only = New-Object System.Collections.Generic.List[object]
            foreach ($u in $toLoad) { if (Test-OnlyUnit $u.Settlement.Unit) { $only.Add($u) } }
            $toLoad = $only
        }
        $dupes = $dupList.Count
        if ($dupes -gt 0) {
            Write-Warning ("{0} -- {1} unit(s) already loaded for this pay period were skipped: {2}." -f $fileName, $dupes, ($dupList -join ', '))
        }

        # 2026-12-25: a sheet dated differently from its workbook, skipped as already loaded, but with other amounts than that pay:
        # probably this workbook's pay with an old date on it. Nothing is guessed; the WARNING says how to load it.
        $fileDate = Get-FilePeriodDate $fileName
        foreach ($u in $wb.Units) {
            $s = $u.Settlement
            if (-not $fileDate -or $s.PayPeriodEnd -eq $fileDate -or $dupList -notcontains $s.Unit) { continue }
            try {
                $cmd = $Connection.CreateCommand()
                $cmd.CommandText = "SELECT TotalEarnings, NetPay FROM $SettlementTable WHERE PayPeriodEnd = @P AND Unit = @U;"
                Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
                Add-SqlParam $cmd "@U" ([System.Data.SqlDbType]::VarChar) (Cut $s.Unit 10) 10
                $te = $null; $np = $null
                $rd = $cmd.ExecuteReader()
                try { if ($rd.Read()) { $te = $rd.GetValue(0); $np = $rd.GetValue(1) } } finally { $rd.Close() }
                if (-not ((Test-SameMoney $s.TotalEarnings $te) -and (Test-SameMoney $s.NetPay $np))) {
                    Write-Warning ("{0} [{1}] -- NOT LOADED: the sheet is dated {2}, and that pay is already loaded with other amounts (net pay {3}, this sheet {4}). If it is the pay for {5}, load it with -OnlyUnits {1} -UseFilePeriod." -f `
                        $fileName, $s.Unit, $s.PayPeriodEnd.ToString("yyyy-MM-dd"), (Format-Money $np), (Format-Money $s.NetPay), $fileDate.ToString("yyyy-MM-dd"))
                }
            }
            catch { Write-Warning ("{0} [{1}] -- could not compare the sheet with the loaded pay: {2}" -f $fileName, $s.Unit, $_.Exception.Message) }
        }

        if ($AddMissingOnly -and $toLoad.Count -gt 0) {
            Write-Log ("  -AddMissingOnly: {0} unit(s) in the workbook are not in the pay data and were left out (deleted on the Intranet, or never loaded): {1}." -f $toLoad.Count, (@($toLoad | ForEach-Object { $_.Settlement.Unit }) -join ', '))
            $toLoad = New-Object System.Collections.Generic.List[object]
        }

        # Carried forward: identical to the unit's previous settlement? Loaded
        # with a WARNING (reviewed on the intranet), or skipped with -SkipRepeats.
        $keep = New-Object System.Collections.Generic.List[object]
        foreach ($u in $toLoad) {
            $s = $u.Settlement
            $prev = Get-PreviousSettlement -Connection $Connection -Unit $s.Unit -PayPeriodEnd $s.PayPeriodEnd
            if (Test-CarriedForward -Unit $u -Prev $prev) {
                $repeats++
                Write-Warning ("{0} [{1}] -- {2}: identical to the pay period ending {3} ({4}, {5} payment line(s), {6} fuel purchase(s), net pay {7}, file {8}). Possible carried-forward sheet (not cleared); review it on the intranet." -f `
                    $fileName, $s.Unit, $(if ($SkipRepeats) { 'SKIPPED' } else { 'LOADED' }), $prev.PayPeriodEnd.ToString('yyyy-MM-dd'), $s.DriverName, $u.Lines.Count, $u.Fuel.Count, (Format-Money $s.NetPay), $prev.SourceFile)
                if ($SkipRepeats) { $repeatsSkipped++; continue }
            }
            $keep.Add($u)
        }
        $toLoad = $keep

        if ($toLoad.Count -gt 0) {
            $stamp = Get-Date
            $tx = $Connection.BeginTransaction()
            try {
                foreach ($u in $toLoad) {
                    $s = $u.Settlement
                    $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
                    $cmd.CommandText = @"
INSERT INTO $SettlementTable (PayPeriodEnd, PayDate, Unit, CompanyName, DriverName, EmpID, BusinessNumber,
    MilesLoadedPay, MilesEmptyPay, CementGross, HourlyPay, BonusPay, WeekendPay, OtherEarnings, TotalEarnings,
    Deductions, DeductionsHST, NetPay, HoldbackBalance, FuelYardLitres, FuelRoadLitres, DEFLitres, FuelPricePerLitre,
    FuelYardPrice, FuelRoadPrice, DEFPrice, FuelYardCost, FuelRoadCost, DEFCost,
    PaymentLines, PaymentLinesTotal, SourceFile, SheetName, ImportDateTime)
VALUES (@PayPeriodEnd, @PayDate, @Unit, @CompanyName, @DriverName, @EmpID, @BusinessNumber,
    @MilesLoadedPay, @MilesEmptyPay, @CementGross, @HourlyPay, @BonusPay, @WeekendPay, @OtherEarnings, @TotalEarnings,
    @Deductions, @DeductionsHST, @NetPay, @HoldbackBalance, @FuelYardLitres, @FuelRoadLitres, @DEFLitres, @FuelPricePerLitre,
    @FuelYardPrice, @FuelRoadPrice, @DEFPrice, @FuelYardCost, @FuelRoadCost, @DEFCost,
    @PaymentLines, @PaymentLinesTotal, @SourceFile, @SheetName, @ImportDateTime);
SELECT CAST(SCOPE_IDENTITY() AS int);
"@
                    $V = [System.Data.SqlDbType]::VarChar; $D = [System.Data.SqlDbType]::Decimal
                    Add-SqlParam $cmd "@PayPeriodEnd" ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
                    Add-SqlParam $cmd "@PayDate"      ([System.Data.SqlDbType]::Date) $s.PayDate
                    Add-SqlParam $cmd "@Unit"         $V (Cut $s.Unit 10) 10
                    Add-SqlParam $cmd "@CompanyName"  $V (Cut $s.CompanyName 100) 100
                    Add-SqlParam $cmd "@DriverName"   $V (Cut $s.DriverName 100) 100
                    Add-SqlParam $cmd "@EmpID"        $V (Cut $s.EmpID 20) 20
                    Add-SqlParam $cmd "@BusinessNumber" $V (Cut $s.BusinessNumber 30) 30
                    foreach ($k in @('MilesLoadedPay', 'MilesEmptyPay', 'CementGross', 'HourlyPay', 'BonusPay', 'WeekendPay', 'OtherEarnings', 'TotalEarnings',
                                     'Deductions', 'DeductionsHST', 'NetPay', 'HoldbackBalance', 'FuelYardLitres', 'FuelRoadLitres', 'DEFLitres', 'PaymentLinesTotal',
                                     'FuelYardCost', 'FuelRoadCost', 'DEFCost')) {
                        Add-SqlParam $cmd ("@" + $k) $D $s.$k 0 12 2
                    }
                    Add-SqlParam $cmd "@FuelPricePerLitre" $D $s.FuelPricePerLitre 0 8 4
                    Add-SqlParam $cmd "@FuelYardPrice" $D $s.FuelYardPrice 0 8 4
                    Add-SqlParam $cmd "@FuelRoadPrice" $D $s.FuelRoadPrice 0 8 4
                    Add-SqlParam $cmd "@DEFPrice"      $D $s.DEFPrice 0 8 4
                    Add-SqlParam $cmd "@PaymentLines" ([System.Data.SqlDbType]::Int) $s.PaymentLines
                    Add-SqlParam $cmd "@SourceFile"   $V (Cut $fileName 260) 260
                    Add-SqlParam $cmd "@SheetName"    $V (Cut $s.SheetName 50) 50
                    Add-SqlParam $cmd "@ImportDateTime" ([System.Data.SqlDbType]::DateTime) $stamp
                    $sid = [int]$cmd.ExecuteScalar()

                    foreach ($l in $u.Lines) {
                        Add-PaymentLine -Connection $Connection -Transaction $tx -SettlementID $sid -Settlement $s -Line $l -Stamp $stamp
                        $linesIn++
                    }
                    foreach ($it in $u.Items) {
                        $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
                        $cmd.CommandText = "INSERT INTO $ItemTable (SettlementID, PayPeriodEnd, Unit, ItemType, Item, Category, Amount, HST, Total, ImportDateTime) VALUES (@SID, @P, @U, @TY, @I, @C, @A, @H, @T, @IDT);"
                        Add-SqlParam $cmd "@SID" ([System.Data.SqlDbType]::Int) $sid
                        Add-SqlParam $cmd "@P"   ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
                        Add-SqlParam $cmd "@U"   $V (Cut $s.Unit 10) 10
                        Add-SqlParam $cmd "@TY"  $V $it.ItemType 10
                        Add-SqlParam $cmd "@I"   $V (Cut $it.Item 60) 60
                        Add-SqlParam $cmd "@C"   $V (Cut $it.Category 30) 30
                        Add-SqlParam $cmd "@A"   $D $it.Amount 0 12 2
                        Add-SqlParam $cmd "@H"   $D $it.HST 0 12 2
                        Add-SqlParam $cmd "@T"   $D $it.Total 0 12 2
                        Add-SqlParam $cmd "@IDT" ([System.Data.SqlDbType]::DateTime) $stamp
                        [void]$cmd.ExecuteNonQuery()
                    }
                    foreach ($f in $u.Fuel) {
                        $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
                        $cmd.CommandText = "INSERT INTO $FuelTable (SettlementID, PayPeriodEnd, Unit, FuelType, PurchaseDate, Location, YardQty, RoadQty, Litres, Vendor, PricePerLitre, Subtotal, HST, Total, ImportDateTime) VALUES (@SID, @P, @U, @FT, @PD, @L, @Y, @R, @LT, @V, @PR, @ST, @HS, @TT, @IDT);"
                        Add-SqlParam $cmd "@SID" ([System.Data.SqlDbType]::Int) $sid
                        Add-SqlParam $cmd "@P"   ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
                        Add-SqlParam $cmd "@U"   $V (Cut $s.Unit 10) 10
                        Add-SqlParam $cmd "@FT"  $V $f.FuelType 10
                        Add-SqlParam $cmd "@PD"  ([System.Data.SqlDbType]::Date) $f.PurchaseDate
                        Add-SqlParam $cmd "@L"   $V (Cut $f.Location 60) 60
                        Add-SqlParam $cmd "@Y"   $D $f.YardQty 0 12 2
                        Add-SqlParam $cmd "@R"   $D $f.RoadQty 0 12 2
                        Add-SqlParam $cmd "@LT"  $D $f.Litres 0 12 2
                        Add-SqlParam $cmd "@V"   $V (Cut $f.Vendor 60) 60
                        Add-SqlParam $cmd "@PR"  $D $f.PricePerLitre 0 8 4
                        Add-SqlParam $cmd "@ST"  $D $f.Subtotal 0 12 2
                        Add-SqlParam $cmd "@HS"  $D $f.HST 0 12 2
                        Add-SqlParam $cmd "@TT"  $D $f.Total 0 12 2
                        Add-SqlParam $cmd "@IDT" ([System.Data.SqlDbType]::DateTime) $stamp
                        [void]$cmd.ExecuteNonQuery()
                    }
                    $loaded++
                    if ($s.NetPay) { $netLoaded += $s.NetPay }
                }
                $tx.Commit()
            }
            catch {
                try { $tx.Rollback() } catch { }
                $loaded = 0; $linesIn = 0; $netLoaded = 0
                throw
            }
        }
        Save-UnionLocals -Connection $Connection -Units $wb.Units -FileName $fileName
        if ($dupes -gt 0) { [void](Add-MissingLines -Connection $Connection -Units @($wb.Units | Where-Object { $dupList -contains $_.Settlement.Unit }) -FileName $fileName) }
        if ($loaded -eq 0 -and ($dupes + $(if ($SkipRepeats) { $repeats } else { 0 })) -gt 0) { $status = "Duplicate" }
    }
    catch {
        $status = "Failed"
        $lineInfo = if ($_.InvocationInfo -and $_.InvocationInfo.ScriptLineNumber) {
            " [line $($_.InvocationInfo.ScriptLineNumber): $($_.InvocationInfo.Line.Trim())]"
        } else { "" }
        $errorMessage = "$($_.Exception.Message)$lineInfo"
    }
    finally {
        if ($tmpXlsx -and (Test-Path $tmpXlsx)) { Remove-Item $tmpXlsx -Force -ErrorAction SilentlyContinue }
    }

    return [PSCustomObject]@{
        FileName = $fileName; Status = $status; UnitsLoaded = $loaded; UnitsDuplicate = $dupes; UnitsRepeat = $repeats
        LinesInserted = $linesIn; NetPay = $netLoaded; ErrorMessage = $errorMessage
        UnitsRead = $unitsRead; UnitsRepeatSkipped = $repeatsSkipped; StartTime = $startTime
    }
}

# ----------------------------------------------------------------------------
# Main -- skipped when the script is dot-sourced
# ----------------------------------------------------------------------------

if ($MyInvocation.InvocationName -eq '.') { return }

$exitCode  = 1
$connection = $null

try {
    Start-ImportTask
    Write-Log ("Input: {0} | Processed: {1} | Failed: {2} | Target: {3}/{4}" -f $InputPath, $ArchivePath, $ErrorPath, $SqlServer, $Database)

    if (-not (Test-Path $InputPath)) { throw "Input path not found: $InputPath" }
    foreach ($p in @($ArchivePath, $ErrorPath)) {
        if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null; Write-Log "Created folder $p" }
    }
    try { Import-Module ImportExcel -ErrorAction Stop }
    catch { throw "ImportExcel module could not be loaded for account $([Environment]::UserName): $($_.Exception.Message). Install it with: Install-Module ImportExcel -Scope AllUsers" }
    Write-Log ("ImportExcel {0} loaded." -f (Get-Module ImportExcel).Version)

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);MultipleActiveResultSets=True;"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()
    Write-Log ("Connected to {0}/{1} as {2}." -f $SqlServer, $Database, $credential.UserName)

    $files = @(if (Test-Path $InputPath -PathType Leaf) { Get-Item $InputPath }
               else { Get-ChildItem -Path $InputPath -File | Where-Object { $_.Extension -in @('.xlsx', '.xls') -and $_.Name -notlike '~$*' } })
    # Oldest pay period first (from the file name, else the file date), so each
    # unit is compared with the period before it.
    $files = @($files | Sort-Object @{ Expression = { $d = Get-FilePeriodDate $_.Name; if ($d) { $d } else { $_.LastWriteTime } } }, Name)
    Write-Log ("Files found: {0}{1}" -f $files.Count, $(if ($SkipRepeats) { " (-SkipRepeats: carried-forward sheets are skipped)" } else { "" }))

    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null
    $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))
        # The name it will be filed under, decided first so SourceFile matches the
        # file in Processed\ (any old stamp from a moved-back file is replaced).
        $baseName = [IO.Path]::GetFileNameWithoutExtension($file.Name) -replace '^(\d{8}_\d{6}_)+', ''
        $destName = "{0}_{1}{2}" -f [datetime]::Now.ToString("yyyyMMdd_HHmmss"), $baseName, $file.Extension
        $result = Import-BrokerPayFile -FilePath $file.FullName -Connection $connection -StoredName $destName
        $results.Add($result)
        if ($result.Status -ne "Failed") { $lastImported = @{ Name = $result.FileName; LastWriteTime = $file.LastWriteTime } }

        switch ($result.Status) {
            "Failed"    { Write-Log ("  Result: FAILED -- {0} (nothing was saved; file moved to Failed)" -f $result.ErrorMessage) -Level ERROR }
            "Duplicate" { Write-Log ("  Result: Duplicate -- nothing saved ({0} already loaded, {1} carried forward)." -f $result.UnitsDuplicate, $result.UnitsRepeat) }
            default     { Write-Log ("  Result: Success. {0} unit(s) loaded, {1} payment line(s), net pay {2}; {3} already loaded, {4} possibly carried forward." -f $result.UnitsLoaded, $result.LinesInserted, (Format-Money $result.NetPay), $result.UnitsDuplicate, $result.UnitsRepeat) }
        }

        $destFolder = if ($result.Status -eq "Failed") { $ErrorPath } else { $ArchivePath }
        try {
            Move-Item -Path $file.FullName -Destination (Join-Path $destFolder $destName) -Force
            Write-Log ("  Moved to {0}" -f (Join-Path $destFolder $destName))
        }
        catch { Write-Warning "Could not move $($file.Name) to $destFolder (is it open in Excel?): $($_.Exception.Message)" }
        # one per-file log row (Intranet Import Schedule) + its FeedRun row (CooneyImport). Source rows = unit sheets:
        # loaded = Inserted (a carried-forward sheet that is loaded counts here), already loaded = Duplicate,
        # carried forward and skipped (-SkipRepeats) = Skipped.
        $fileDetail = $(if ($result.Status -eq "Failed") { $result.ErrorMessage }
            else { "{0} units ({1} payment lines) inserted, {2} duplicate, {3} possibly carried forward" -f $result.UnitsLoaded, $result.LinesInserted, $result.UnitsDuplicate, $result.UnitsRepeat })
        $counts = $null
        if ($result.Status -ne "Failed") {
            $counts = @{ Received = $result.UnitsRead; Inserted = $result.UnitsLoaded; Updated = 0; Rejected = 0
                         Duplicate = $result.UnitsDuplicate; Skipped = $result.UnitsRepeatSkipped }
        }
        Write-FileLog -File $file -Result $result.Status -Detail $fileDetail -Destination (Join-Path $destFolder $destName) `
            -Counts $counts -StartedAt $result.StartTime
    }

    $ok     = @($results | Where-Object { $_.Status -eq "Success" })
    $dups   = @($results | Where-Object { $_.Status -eq "Duplicate" })
    $failed = @($results | Where-Object { $_.Status -eq "Failed" })
    $units = 0; $lines = 0; $repeatUnits = 0
    foreach ($r in $results) { $units += [int]$r.UnitsLoaded; $lines += [int]$r.LinesInserted; $repeatUnits += [int]$r.UnitsRepeat }
    Write-Log ("Imports: {0} file(s), {1} loaded, {2} duplicate, {3} failed. Units loaded: {4}, payment lines: {5}, possibly carried forward: {6}." -f $results.Count, $ok.Count, $dups.Count, $failed.Count, $units, $lines, $repeatUnits)

    Save-WorkbookFiles -Connection $connection -Folder $ArchivePath

    # --- TaskHeader status, End Task (CooneyImport): FAILED / WARNING / OK from what was logged ---------
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} loaded, {1} duplicate, {2} failed. Units: {3}, payment lines: {4}." -f $ok.Count, $dups.Count, $failed.Count, $units, $lines })
    if ($repeatUnits -gt 0) { $message += " $repeatUnits unit sheet(s) possibly carried forward ($(if ($SkipRepeats) { 'skipped' } else { 'loaded, review on the intranet' }))." }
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
