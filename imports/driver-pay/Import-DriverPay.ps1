<#
.SYNOPSIS
    Imports company (tank) driver payroll: the two payroll workbooks and the Paymate
    payroll journal PDF, then matches them so pay can be checked (vDriverPayCheck).

.DESCRIPTION
    Task 27, same conventions as the Broker Pay import (Task 23): ImportExcel (EPPlus)
    to read the workbooks, import_svc for the data load, files moved to Processed\ or
    Failed\ with a yyyyMMdd_HHmmss_ prefix. Logging (2026-12-02) through the shared
    import module C:\Imports\Lib\CooneyImport.psm1: Task status, the per-file log and one
    FeedRun row per file (drivers / employees read, loaded, already loaded; SHA-256).
    TaskUser comes from the DPAPI file -TaskCredentialPath.

    Drop any of these in C:\Imports\DriverPay (the type is found from the contents):
      U_Tank_DRI_<Month>_<D>_<YYYY>.xlsx   sheets "Drivers" + "Dr Summary"
                                           -> DriverPaySettlement / DriverPayDay / DriverPayItem (Workbook DRI)
      U_TANK_WEST_<Month>_<D>_<YYYY>.xlsx  sheets "wk1" + "wk2" + "summary"
                                           -> the same tables (Workbook WEST)
      TANK-<MM>-<DD>-<YY>-ppe.pdf          Paymate payroll journal, every department
                                           -> PayrollJournal / PayrollJournalLine
      (a .txt made with "pdftotext -layout" from the journal is accepted too)

    DRI workbook
      Drivers     one block per driver: name and date in column A / C, 7 day rows, Week 1,
                  7 day rows, Week 2, TOTAL. Columns found by their headings (Hours,
                  Training, Stat, LD / MT Mls under CDN / US, Tank Unload, Border Cr,
                  TrWash-Day, Wkend-6hr, Wkend+6hr); the column after them is a note.
                  EAST / WEST in column A start a section. TEMPLATE is skipped.
      Dr Summary  two rows per driver: quantities, then $ (union local in column A and
                  LH / P/T in column B of the second row). Vacation, Additions, Deductions,
                  PettyCash, the description (column after PettyCash) and TOTAL.
    WEST workbook
      wk1 / wk2   one row per driver; a "DATE" heading starts each day's 4 columns (Tank
                  miles, Tank B/T miles, US miles, HRS); RATE (+ 3 mile rates), stats, Union.
      summary     period totals: stat, CDN / B/T / US miles, HRS, Reg EI Hours, Overtime
                  HRS, REG / OT / Mileage / Gross pay, A/V, Add, Deduct, Petty Cash,
                  Description, GROSS.
    Each workbook pay amount becomes a DriverPayItem under its Paymate code
    (dbo.DriverPayCodeMap: Hours, Stat, TK Ld Mls, TK Unld, Vac Paid ...). The Additions
    note is split: "n x Sick Day" -> Sickdays (n x 11 hours at the hourly rate),
    "n x Personal Day" -> PerDay, a bonus / road test -> BONUS, the rest -> Payroll Ad.

    Journal PDF (text from pdftotext.exe -layout, Poppler for Windows)
      Pay period / payment date from the page header; one block per employee from the
      "<code> <name> Pay group: ... Dept.: ... EI group: ..." line (names that wrap onto
      2-3 lines are joined) to "Net pay". Lines are "Code (qty unit @ $rate) $amount".
      Side: Earning, Deduction, Employer ("(ER)", PTax1/2, "-CO") or Memo (VacAccrued,
      Vac Owed, Insurable, EI hours). Subtotal / company total pages are skipped.

    After the files: PayrollEmployeeXref gets every journal employee; workbook names are
    matched to journal employees (exact, then close: "BOLDRICK, TED" = "BOLDRICK,
    THEODORE", "DONAHOE" = "DONOHOE"; Manual rows are never changed); broker units come
    from BrokerPaySettlement.EmpID; usp_LinkPayrollDriverAssets links the employee # to
    DriverAssetInfo.[Emp #] (TMW driver ID, PeopleNet ID). Then vDriverPayCheck is read
    for the pay periods touched and every driver whose pay doesn't match is a WARNING.
    2026-11-12: names go to dbo.PayrollEmployeeName (script 05), several spellings per
    employee ("DOWD, ART" / "DOWD, ARTHUR"). Matched per pay period against the TK
    employees paid in it that no name points to yet; last tier = same last name, one left.
    Then the leftovers against employees with no name at all. Rows are only added.
    2026-11-12: cross-reference Dept comes from the latest TKEAST / TKWEST / BROKERS row (CBS-NEW
    and "001" rows don't change it) and is never changed when MatchMethod = 'Manual'.

    The file FAILS and nothing from it is saved when: a workbook's sheets or headings
    can't be found, a needed formula has no saved value, the PDF has no pay period, or
    the file can't be opened. Everything else loads with a WARNING:
      - a workbook driver whose pay lines don't add up to the sheet's total
      - daily rows that don't add up to the summary hours; a driver with no daily rows
      - a journal employee whose lines don't add up to Total payments / deductions / net
    Duplicates: a driver (workbook) or employee (journal) already loaded for the pay
    period is skipped (WARNING); the rest of the file still loads.

    *** REQUIRES ***
    - Scripts 01, 01a, 02, 03 (TaskHeader row 27) on CnySQL1.
    - ImportExcel module (Install-Module ImportExcel -Scope AllUsers).
    - pdftotext.exe from Poppler for Windows at $PdfToTextPath (not the Xpdf one).
    - C:\Imports\Lib\CooneyImport.psm1 and C:\Imports\taskcred.xml (shared module and
      TaskUser credential; no password in this script).

.EXAMPLE
    .\Import-DriverPay.ps1
.EXAMPLE
    .\Import-DriverPay.ps1 -InputPath "C:\Imports\DriverPay\TANK-10-24-26-ppe.pdf"
#>

[CmdletBinding()]
param(
    [string]$InputPath = "C:\Imports\DriverPay",

    [string]$ArchivePath = "C:\Imports\DriverPay\Processed",

    [string]$ErrorPath = "C:\Imports\DriverPay\Failed",

    [string]$ConfigPath = "C:\Imports\sqlcred.xml",

    [string]$SqlServer = "CnySQL1",

    [string]$Database = "DBA",

    # Poppler for Windows (pdftotext.exe -layout): the parser was checked against Poppler's
    # layout. The Xpdf tool of the same name lays the text out differently; avoid it.
    [string]$PdfToTextPath = "C:\Tools\poppler\Library\bin\pdftotext.exe",

    # Hours paid for one sick / personal day (= the Stat hours on the sheets)
    [decimal]$DayHours = 11,

    [string]$LibPath = "C:\Imports\Lib\CooneyImport.psm1",       # shared import framework

    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"        # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task 27 (logging through CooneyImport). The data load itself uses import_svc (-ConfigPath) against -SqlServer.
# ----------------------------------------------------------------------------

$TaskNumber  = 27
$Description = "ImportDriverPay"

$script:UncalcHits = New-Object System.Collections.Generic.List[string]

$Invariant = [System.Globalization.CultureInfo]::InvariantCulture

# ----------------------------------------------------------------------------
# Setup
# ----------------------------------------------------------------------------

$MaxReadRows = 1000        # DRI "Drivers" is ~650 rows
$MaxReadCols = 90          # WEST wk1 runs to column CB
$LabelPattern = '(?i)^(correct(ed|ion)s?|adjust(ed|ments?)|revis(ed|ions?))\b[^,]*$'   # WEST summary column A: a label, not a driver (names have a comma)
$Tolerance   = 0.02

# Workbook column -> Paymate code, used when dbo.DriverPayCodeMap is empty / unreadable.
$DefaultCodeMap = @{
    'DRI|Hours' = 'Hours'; 'DRI|Training' = 'Hr-Train'; 'DRI|Stat' = 'Stat'
    'DRI|LD Mls (CDN)' = 'TK Ld Mls'; 'DRI|MT Mls (CDN)' = 'TK MT Mls'; 'DRI|LD Mls (US)' = 'TK LD US'; 'DRI|MT Mls (US)' = 'TK MT US'
    'DRI|Tank Unload' = 'TK Unld'; 'DRI|Border Cr' = 'Border Cr'; 'DRI|TrWash-Day' = 'TrWash'
    'DRI|Wkend-6hr' = 'Wkend-6-DR'; 'DRI|Wkend+6hr' = 'Wkend+6-DR'; 'DRI|Vacation' = 'Vac Paid'
    'DRI|Sick Day' = 'Sickdays'; 'DRI|Personal Day' = 'PerDay'; 'DRI|Bonus' = 'BONUS'; 'DRI|Road Test' = 'BONUS'; 'DRI|Other' = 'Payroll Ad'
    'WEST|Hours' = 'Hours'; 'WEST|Stat' = 'Stat'; 'WEST|Overtime' = 'Overtime'
    'WEST|Tank Miles' = 'TK Ld Mls'; 'WEST|Tank B/T Miles' = 'TK BT Mls'; 'WEST|US Miles' = 'TK LD US'; 'WEST|A/V' = 'Vac Paid'
    'WEST|Sick Day' = 'Sickdays'; 'WEST|Personal Day' = 'PerDay'; 'WEST|Bonus' = 'BONUS'; 'WEST|Road Test' = 'BONUS'; 'WEST|Other' = 'Payroll Ad'
}
$script:CodeMap = $DefaultCodeMap.Clone()

# Journal line classification
$MemoCodes        = @('VacAccrued', 'Vac Owed', 'Insurable', 'EI hours')
$EmployerPatterns = @('\(ER\)$', '^PTax\d', '-CO$')

# Columns of DriverPaySettlement / DriverPayDay filled from the workbooks
$SettlementQtyFields = @('Hours', 'TrainingHours', 'StatHours', 'OvertimeHours', 'CdnMiles', 'CdnLoadedMiles', 'CdnEmptyMiles',
                         'UsMiles', 'UsLoadedMiles', 'UsEmptyMiles', 'BTrainMiles', 'TankUnloads', 'BorderCrossings',
                         'TruckWashDays', 'WeekendUnder6', 'WeekendOver6', 'MileHours', 'EIHours')
$SettlementMoneyFields = @('Gross', 'VacationPay', 'Additions', 'Deductions', 'PettyCash', 'TotalPay')
$DayFields = @('Hours', 'TrainingHours', 'StatHours', 'CdnMiles', 'CdnLoadedMiles', 'CdnEmptyMiles', 'UsMiles', 'UsLoadedMiles',
               'UsEmptyMiles', 'BTrainMiles', 'TankUnloads', 'BorderCrossings', 'TruckWash', 'WeekendUnder6', 'WeekendOver6')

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
# Cell helpers: a sheet is read once into a grid ("row,col" -> value). A formula
# cell with no saved value is marked in Uncalc; reading one records it and the
# file fails (the workbook was not recalculated / saved in Excel).
# ----------------------------------------------------------------------------

function Get-Cell {
    param($Sheet, [int]$Row, [int]$Col)
    $k = "$Row,$Col"
    if ($Sheet.Uncalc.ContainsKey($k)) { $script:UncalcHits.Add(("{0}!R{1}C{2}" -f $Sheet.Name, $Row, $Col)) }
    return $Sheet.Grid[$k]
}

function Get-CellText {
    param($Sheet, [int]$Row, [int]$Col)
    $v = Get-Cell $Sheet $Row $Col
    if ($null -eq $v) { return $null }
    if ($v -is [double] -or $v -is [decimal] -or $v -is [int] -or $v -is [long]) {
        $d = [decimal]$v
        if ($d -eq [Math]::Truncate($d)) { return ([long]$d).ToString($Invariant) }
        return $d.ToString($Invariant)
    }
    if ($v -is [datetime]) { return $v.ToString("yyyy-MM-dd", $Invariant) }
    $t = ([string]$v).Trim()
    if ($t -eq '' -or $t -eq '-' -or $t -eq '=') { return $null }
    return $t
}

function Get-CellString {
    # Text only (a number or date in the cell returns $null).
    param($Sheet, [int]$Row, [int]$Col)
    $v = Get-Cell $Sheet $Row $Col
    if ($v -is [string]) { $t = $v.Trim(); if ($t -ne '') { return $t } }
    return $null
}

function Get-CellNumber {
    param($Sheet, [int]$Row, [int]$Col)
    $v = Get-Cell $Sheet $Row $Col
    if ($null -eq $v) { return $null }
    if ($v -is [double] -or $v -is [decimal] -or $v -is [int] -or $v -is [long]) {
        if ([double]::IsNaN([double]$v)) { return $null }
        return [decimal]$v
    }
    if ($v -is [datetime] -or $v -is [bool]) { return $null }
    $t = ([string]$v).Trim() -replace '[\$,]', ''
    $d = [decimal]0
    if ([decimal]::TryParse($t, [System.Globalization.NumberStyles]::Number, $Invariant, [ref]$d)) { return $d }
    return $null
}

function Get-CellDate {
    param($Sheet, [int]$Row, [int]$Col)
    $v = Get-Cell $Sheet $Row $Col
    if ($null -eq $v) { return $null }
    if ($v -is [datetime]) { if ($v.Year -lt 1950) { return $null }; return $v.Date }
    if ($v -is [double] -or $v -is [decimal] -or $v -is [int]) {
        $d = [double]$v
        if ($d -gt 20000 -and $d -lt 80000) { return [datetime]::FromOADate($d).Date }
        return $null
    }
    $t = ([string]$v).Trim()
    $dt = [datetime]::MinValue
    foreach ($f in @('yyyy-MM-dd', 'M/d/yyyy', 'd-MMM-yy', 'MMM d, yyyy', 'MMMM d, yyyy')) {
        if ([datetime]::TryParseExact($t, $f, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) { return $dt.Date }
    }
    return $null
}

function Find-Label {
    param($Sheet, [string]$Pattern, [int]$FromRow = 1, [int]$ToRow = 0, [int]$FromCol = 1, [int]$ToCol = 0)
    if ($ToRow -le 0 -or $ToRow -gt $Sheet.MaxRow) { $ToRow = $Sheet.MaxRow }
    if ($ToCol -le 0 -or $ToCol -gt $Sheet.MaxCol) { $ToCol = $Sheet.MaxCol }
    for ($r = $FromRow; $r -le $ToRow; $r++) {
        for ($c = $FromCol; $c -le $ToCol; $c++) {
            $v = $Sheet.Grid["$r,$c"]
            if ($v -is [string] -and $v.Trim() -match $Pattern) { return @{ Row = $r; Col = $c } }
        }
    }
    return $null
}

function Find-DateRightOf {
    # First date in the 4 cells right of a label.
    param($Sheet, $Label)
    if (-not $Label) { return $null }
    for ($c = $Label.Col + 1; $c -le $Label.Col + 4; $c++) {
        $d = Get-CellDate $Sheet $Label.Row $c
        if ($d) { return $d }
    }
    return $null
}

function Round2 {
    param($Value)
    if ($null -eq $Value) { return $null }
    return [Math]::Round([decimal]$Value, 2, [MidpointRounding]::AwayFromZero)
}

function Nz {
    param($Value)
    if ($null -eq $Value -or $Value -is [DBNull]) { return [decimal]0 }
    return [decimal]$Value
}

function Format-Money {
    param($Value)
    if ($null -eq $Value) { return "n/a" }
    return ([decimal]$Value).ToString("N2", $Invariant)
}

function Get-SheetByName {
    param($Sheets, [string]$Name)
    foreach ($s in $Sheets) { if ($s.Name.Trim() -ieq $Name) { return $s } }
    return $null
}

function Get-PayCode {
    param([string]$Workbook, [string]$SheetColumn)
    $k = "$Workbook|$SheetColumn"
    if ($script:CodeMap.ContainsKey($k)) { return $script:CodeMap[$k] }
    return $SheetColumn
}

# Names: "ABBOTT,JOHN" / "JUNEJO, TALIB (ALI)" / "Valente, Jorge" -> "ABBOTT, JOHN" ...
function Get-NormName {
    param([string]$Name)
    if (-not $Name) { return '' }
    $n = $Name.ToUpperInvariant() -replace '[()]', ' ' -replace '[^A-Z,\s\-'']', ' ' -replace '\s*,\s*', ', ' -replace '\s+', ' '
    return $n.Trim().TrimEnd(',')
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
            $grid = @{}; $uncalc = @{}
            $maxRow = 0; $maxCol = 0
            if ($ws.Dimension) {
                $maxRow = [Math]::Min($ws.Dimension.End.Row, $MaxReadRows)
                $maxCol = [Math]::Min($ws.Dimension.End.Column, $MaxReadCols)
            }
            for ($r = 1; $r -le $maxRow; $r++) {
                for ($c = 1; $c -le $maxCol; $c++) {
                    $cell = $ws.Cells[$r, $c]
                    $v = $cell.Value
                    if ($null -eq $v -or ($v -is [double] -and [double]::IsNaN($v))) {
                        if ($cell.Formula) { $uncalc["$r,$c"] = $true }
                        continue
                    }
                    if ($v -is [OfficeOpenXml.ExcelErrorValue]) { continue }    # #REF! etc.
                    $grid["$r,$c"] = $v
                }
            }
            $sheets.Add([PSCustomObject]@{ Name = $ws.Name; Grid = $grid; Uncalc = $uncalc; MaxRow = $maxRow; MaxCol = $maxCol })
        }
    }
    finally {
        Close-ExcelPackage $pkg -NoSave
    }
    return $sheets
}

# ----------------------------------------------------------------------------
# Additions note -> pay codes
#   "1 x Sick Day & Hire Bonus #2" 1335.83 @ 30.53 -> Sickdays 11 h 335.83 + BONUS 1000.00
# ----------------------------------------------------------------------------

function Split-Additions {
    param([string]$Workbook, $Amount, [string]$Note, $Rate)
    $items = New-Object System.Collections.Generic.List[object]
    $amt = Round2 $Amount
    if ($null -eq $amt -or $amt -eq 0) { return $items }
    $left = [decimal]$amt
    if ($Note -and $Rate) {
        # "1 x Sick Day", "2 Personal Days", "Sick Day" (no count: days worked out from the amount)
        $dayPay = $DayHours * [decimal]$Rate
        $uncounted = New-Object System.Collections.Generic.List[string]
        foreach ($m in [regex]::Matches($Note, '(?i)(?:(\d+(?:\.\d+)?)\s*(?:x\s*)?)?\b(sick|personal|per\s*day)')) {
            $kind = $(if ($m.Groups[2].Value -match '(?i)^sick') { 'Sick Day' } else { 'Personal Day' })
            if (-not $m.Groups[1].Success) { $uncounted.Add($kind); continue }
            $days = [decimal]::Parse($m.Groups[1].Value, $Invariant)
            $qty = $days * $DayHours
            $a = Round2 ($qty * [decimal]$Rate)
            $items.Add([PSCustomObject]@{ PayCode = (Get-PayCode $Workbook $kind); SheetColumn = 'Additions'; Quantity = $qty; Rate = [decimal]$Rate; Amount = $a; Note = $Note })
            $left -= $a
        }
        foreach ($kind in ($uncounted | Select-Object -Unique)) {
            if ($dayPay -le 0 -or $left -le 0) { break }
            $days = [Math]::Round($left / $dayPay, 0)
            $only = (@($uncounted | Select-Object -Unique).Count -eq 1)
            if (-not $only -or $days -lt 1 -or [Math]::Abs($left - (Round2 ($days * $dayPay))) -gt $Tolerance) { $days = 1 }
            $qty = $days * $DayHours
            $a = Round2 ($qty * [decimal]$Rate)
            if ($a -gt $left + $Tolerance) { continue }
            $items.Add([PSCustomObject]@{ PayCode = (Get-PayCode $Workbook $kind); SheetColumn = 'Additions'; Quantity = $qty; Rate = [decimal]$Rate; Amount = $a; Note = $Note })
            $left -= $a
        }
    }
    if ([Math]::Abs($left) -gt $Tolerance) {
        $kind = $(if ($Note -match '(?i)bonus') { 'Bonus' } elseif ($Note -match '(?i)road\s*test') { 'Road Test' } else { 'Other' })
        $items.Add([PSCustomObject]@{ PayCode = (Get-PayCode $Workbook $kind); SheetColumn = 'Additions'; Quantity = $null; Rate = $null; Amount = (Round2 $left); Note = $Note })
    }
    return $items
}

function New-Settlement {
    $s = [ordered]@{
        PayPeriodEnd = $null; PayDate = $null; Workbook = $null; Division = $null; DriverName = $null
        UnionLocal = $null; SeniorityDate = $null; RateNote = $null; HourlyRate = $null
        AdditionsNote = $null; DayRows = 0; SheetName = $null
    }
    foreach ($f in $SettlementQtyFields + $SettlementMoneyFields) { $s[$f] = $null }
    return $s
}

function Test-ItemTotal {
    param($Settlement, $Items, [string]$Where)
    $sum = [decimal]0
    foreach ($i in $Items) { $sum += (Nz $i.Amount) }
    if ($null -eq $Settlement.TotalPay) {
        if ($sum -ne 0) { Write-Warning ("{0} -- {1}: no TOTAL on the sheet, pay lines add up to {2}." -f $Where, $Settlement.DriverName, (Format-Money $sum)) }
        return
    }
    if ([Math]::Abs($sum - $Settlement.TotalPay) -gt $Tolerance) {
        Write-Warning ("{0} -- {1}: pay lines add up to {2} but the sheet's total is {3} (difference {4})." -f `
            $Where, $Settlement.DriverName, (Format-Money $sum), (Format-Money $Settlement.TotalPay), (Format-Money ($Settlement.TotalPay - $sum)))
    }
}

# ----------------------------------------------------------------------------
# DRI workbook
# ----------------------------------------------------------------------------

function Get-DriPayColumns {
    # Heading row -> list of @{Col; Name (map key); Field (settlement / day column)}
    param($Sheet, [int]$Row)
    $cols = New-Object System.Collections.Generic.List[object]
    for ($c = 1; $c -le $Sheet.MaxCol; $c++) {
        $t = Get-CellString $Sheet $Row $c
        if (-not $t) { continue }
        $country = Get-CellString $Sheet ($Row - 1) $c
        $us = ($country -match '(?i)^us$')
        $name = $null; $field = $null
        switch -regex ($t) {
            '(?i)^hours$'          { if (-not ($cols | Where-Object { $_.Name -eq 'Hours' })) { $name = 'Hours'; $field = 'Hours' } }
            '(?i)^training'        { $name = 'Training'; $field = 'TrainingHours' }
            '(?i)^stat$'           { $name = 'Stat'; $field = 'StatHours' }
            '(?i)^ld\s*mls'        { if ($us) { $name = 'LD Mls (US)'; $field = 'UsLoadedMiles' } else { $name = 'LD Mls (CDN)'; $field = 'CdnLoadedMiles' } }
            '(?i)^mt\s*mls'        { if ($us) { $name = 'MT Mls (US)'; $field = 'UsEmptyMiles' } else { $name = 'MT Mls (CDN)'; $field = 'CdnEmptyMiles' } }
            '(?i)^tank\s*unl'      { $name = 'Tank Unload'; $field = 'TankUnloads' }
            '(?i)^border'          { $name = 'Border Cr'; $field = 'BorderCrossings' }
            '(?i)wash'             { $name = 'TrWash-Day'; $field = 'TruckWash' }
            '(?i)^wkend\s*-\s*6'   { $name = 'Wkend-6hr'; $field = 'WeekendUnder6' }
            '(?i)^wkend\s*\+\s*6'  { $name = 'Wkend+6hr'; $field = 'WeekendOver6' }
        }
        if ($name) { $cols.Add([PSCustomObject]@{ Col = $c; Name = $name; Field = $field }) }
    }
    return $cols
}

function Read-DriWorkbook {
    param($Sheets, [string]$FileName)
    $drv = Get-SheetByName $Sheets 'Drivers'
    $sum = Get-SheetByName $Sheets 'Dr Summary'
    if (-not $drv -or -not $sum) { throw "DRI workbook needs sheets 'Drivers' and 'Dr Summary'." }

    $periodEnd = Find-DateRightOf $drv (Find-Label $drv '(?i)^pay\s*end$' 1 10)
    if (-not $periodEnd) { throw "Drivers: no 'Pay End' date." }
    $payDate = Find-DateRightOf $drv (Find-Label $drv '(?i)^pay\s*date$' 1 10)
    if (-not $payDate) { $payDate = $periodEnd.AddDays(11) }

    # --- Drivers: daily rows by driver
    $dateHead = Find-Label $drv '(?i)^date$' 1 15 1 5
    $hoursHead = Find-Label $drv '(?i)^hours$' 1 15
    if (-not $dateHead -or -not $hoursHead) { throw "Drivers: no 'Date' / 'Hours' headings." }
    $hr = $hoursHead.Row; $dateCol = $dateHead.Col
    $dayCols = Get-DriPayColumns $drv $hr
    $noteCol = ($dayCols | Measure-Object -Property Col -Maximum).Maximum + 1
    $blocks = @{}
    $section = $null; $cur = $null
    for ($r = 1; $r -le $drv.MaxRow; $r++) {
        $a = Get-CellString $drv $r 1
        if ($a -and $a -match '(?i)^(east|west)$') { $section = $a.ToUpperInvariant(); continue }   # EAST is above the headings
        if ($r -le $hr) { continue }
        $d = Get-CellDate $drv $r $dateCol
        $ct = Get-CellString $drv $r $dateCol
        if ($a -and $d) {
            $cur = $(if ($a -match '(?i)^template') { $null } else { [PSCustomObject]@{ Name = $a; Section = $section; Days = (New-Object System.Collections.Generic.List[object]) } })
            if ($cur) { $bk = Get-NormName $a; $blocks[$bk] = $cur }
        }
        if ($ct -and $ct -match '(?i)^total$') { $cur = $null; continue }
        if (-not $cur -or -not $d) { continue }
        $day = [ordered]@{ WorkDate = $d; Note = $null }
        foreach ($f in $DayFields) { $day[$f] = $null }
        $any = $false
        foreach ($dc in $dayCols) {
            $v = Get-CellNumber $drv $r $dc.Col
            if ($null -ne $v -and $v -ne 0) { $day[$dc.Field] = $v; $any = $true }
        }
        $note = Get-CellText $drv $r $noteCol
        if ($note) { $day.Note = $note; $any = $true }
        if ($any) {
            if ($null -ne $day.CdnLoadedMiles -or $null -ne $day.CdnEmptyMiles) { $day.CdnMiles = (Nz $day.CdnLoadedMiles) + (Nz $day.CdnEmptyMiles) }
            if ($null -ne $day.UsLoadedMiles -or $null -ne $day.UsEmptyMiles)   { $day.UsMiles  = (Nz $day.UsLoadedMiles)  + (Nz $day.UsEmptyMiles) }
            $cur.Days.Add([PSCustomObject]$day)
        }
    }

    # --- Dr Summary: two rows per driver
    $sen = Find-Label $sum '(?i)^seniority$' 1 20 1 3
    if (-not $sen) { throw "Dr Summary: no 'Seniority' heading row." }
    $sr = $sen.Row
    $payCols = Get-DriPayColumns $sum $sr
    $col = @{}
    for ($c = 1; $c -le $sum.MaxCol; $c++) {
        $t = Get-CellString $sum $sr $c
        if (-not $t) { continue }
        switch -regex ($t) {
            '(?i)^total\s*/\s*50$' { $col.MileHours = $c }
            '(?i)^ei\s*hours$'     { $col.EIHours = $c }
            '(?i)^gross$'          { $col.Gross = $c }
            '(?i)^vacation$'       { $col.Vacation = $c }
            '(?i)^additions$'      { $col.Additions = $c }
            '(?i)^deductions$'     { $col.Deductions = $c }
            '(?i)^petty\s*cash$'   { $col.Petty = $c }
            '(?i)^total$'          { $col.Total = $c }
        }
    }
    foreach ($req in @('Gross', 'Total')) { if (-not $col[$req]) { throw "Dr Summary: no '$req' heading." } }
    if ($col.Petty) { $col.Note = $col.Petty + 1 }

    $sumPeriods = @()
    $pe = Find-Label $sum '(?i)^pay\s*end$' 1 10
    while ($pe) {
        $dd = Find-DateRightOf $sum $pe
        if ($dd) { $sumPeriods += $dd }
        $pe = Find-Label $sum '(?i)^pay\s*end$' ($pe.Row + 1) 10
    }
    if ($sumPeriods.Count -gt 0 -and -not ($sumPeriods -contains $periodEnd)) {
        Write-Warning ("{0} -- Dr Summary's Pay End ({1}) differs from the Drivers sheet ({2}); {2} used." -f $FileName, (($sumPeriods | ForEach-Object { $_.ToString('yyyy-MM-dd') }) -join ', '), $periodEnd.ToString('yyyy-MM-dd'))
    }

    $drivers = New-Object System.Collections.Generic.List[object]
    $section = $null; $seen = @{}
    for ($r = $sr + 1; $r -lt $sum.MaxRow; $r++) {
        $a = Get-CellString $sum $r 1
        if ((Get-CellString $sum $r 2) -match '(?i)^total$') { break }
        if ($a -and $a -match '(?i)^cbs\s*-\s*(east|west)') { $section = $Matches[1].ToUpperInvariant(); continue }
        # a driver: name in column A, the $ row below has no name (union local or blank) and has a Gross or TOTAL
        $next = Get-Cell $sum ($r + 1) 1
        if (-not $a -or $next -is [string]) { continue }
        if ($null -eq (Get-CellNumber $sum ($r + 1) $col.Gross) -and $null -eq (Get-CellNumber $sum ($r + 1) $col.Total)) { continue }
        if ($a -match '(?i)^(employee|seniority|full rate|tank\s*-)') { continue }

        $s = New-Settlement
        $s.PayPeriodEnd = $periodEnd; $s.PayDate = $payDate; $s.Workbook = 'DRI'; $s.DriverName = $a; $s.SheetName = $sum.Name
        $s.UnionLocal = Get-CellText $sum ($r + 1) 1
        $s.SeniorityDate = Get-CellDate $sum $r 2
        $s.RateNote = Get-CellString $sum ($r + 1) 2
        $items = New-Object System.Collections.Generic.List[object]
        foreach ($pc in $payCols) {
            $q = Get-CellNumber $sum $r $pc.Col
            $m = Get-CellNumber $sum ($r + 1) $pc.Col
            if ($null -ne $q -and $q -ne 0) { $s[$pc.Field] = $q }
            if ($pc.Field -eq 'TruckWash' -and $null -ne $q -and $q -ne 0) { $s.TruckWashDays = $q }
            if (($null -ne $q -and $q -ne 0) -or ($null -ne $m -and $m -ne 0)) {
                $rate = $(if ($null -ne $q -and $q -ne 0 -and $null -ne $m) { [Math]::Round($m / $q, 4) } else { $null })
                $items.Add([PSCustomObject]@{ PayCode = (Get-PayCode 'DRI' $pc.Name); SheetColumn = $pc.Name; Quantity = $q; Rate = $rate; Amount = (Round2 $m); Note = $null })
            }
        }
        $s.Remove('TruckWash')
        $hrItem = $items | Where-Object { $_.SheetColumn -eq 'Hours' -and $_.Rate } | Select-Object -First 1
        if (-not $hrItem) { $hrItem = $items | Where-Object { $_.SheetColumn -eq 'Stat' -and $_.Rate } | Select-Object -First 1 }
        if ($hrItem) { $s.HourlyRate = $hrItem.Rate }
        if ($null -ne $s.CdnLoadedMiles -or $null -ne $s.CdnEmptyMiles) { $s.CdnMiles = (Nz $s.CdnLoadedMiles) + (Nz $s.CdnEmptyMiles) }
        if ($null -ne $s.UsLoadedMiles -or $null -ne $s.UsEmptyMiles)   { $s.UsMiles  = (Nz $s.UsLoadedMiles)  + (Nz $s.UsEmptyMiles) }
        if ($col.MileHours) { $s.MileHours = Get-CellNumber $sum $r $col.MileHours }
        if ($col.EIHours)   { $s.EIHours   = Get-CellNumber $sum $r $col.EIHours }
        $s.Gross    = Round2 (Get-CellNumber $sum ($r + 1) $col.Gross)
        $s.TotalPay = Round2 (Get-CellNumber $sum ($r + 1) $col.Total)
        foreach ($k in @(@{ F = 'VacationPay'; C = $col.Vacation }, @{ F = 'Additions'; C = $col.Additions }, @{ F = 'Deductions'; C = $col.Deductions }, @{ F = 'PettyCash'; C = $col.Petty })) {
            if (-not $k.C) { continue }
            $v1 = Get-CellNumber $sum $r $k.C; $v2 = Get-CellNumber $sum ($r + 1) $k.C
            if ($null -ne $v1 -or $null -ne $v2) { $s[$k.F] = Round2 ((Nz $v1) + (Nz $v2)) }
        }
        if ($col.Note) {
            $s.AdditionsNote = Get-CellString $sum ($r + 1) $col.Note
            if (-not $s.AdditionsNote) { $s.AdditionsNote = Get-CellString $sum $r $col.Note }
        }
        if ($s.VacationPay) { $items.Add([PSCustomObject]@{ PayCode = (Get-PayCode 'DRI' 'Vacation'); SheetColumn = 'Vacation'; Quantity = $null; Rate = $null; Amount = $s.VacationPay; Note = $null }) }
        foreach ($i in (Split-Additions 'DRI' $s.Additions $s.AdditionsNote $s.HourlyRate)) { $items.Add($i) }

        # daily rows
        $key = Get-NormName $a
        $blk = $blocks[$key]
        $days = New-Object System.Collections.Generic.List[object]
        if ($blk) {
            $seen[$key] = $true
            $s.Division = $(if ($blk.Section) { $blk.Section } else { $section })
            foreach ($d in $blk.Days) { $days.Add($d) }
            $dh = [decimal]0; foreach ($d in $days) { $dh += (Nz $d.Hours) }
            if ([Math]::Abs($dh - (Nz $s.Hours)) -gt 0.01) {
                Write-Warning ("{0} -- {1}: daily hours on Drivers add up to {2} but Dr Summary has {3}." -f $FileName, $a, $dh, (Nz $s.Hours))
            }
        }
        else {
            $s.Division = $section
            if ((Nz $s.TotalPay) -ne 0) { Write-Warning ("{0} -- {1}: on Dr Summary but no block on the Drivers sheet (no daily rows saved)." -f $FileName, $a) }
        }
        $s.DayRows = $days.Count
        Test-ItemTotal $s $items $FileName
        $drivers.Add([PSCustomObject]@{ Settlement = $s; Days = $days; Items = $items })
        $r++   # skip the $ row
    }
    foreach ($k in $blocks.Keys) {
        if (-not $seen[$k] -and $blocks[$k].Days.Count -gt 0) {
            Write-Warning ("{0} -- {1}: has daily rows on the Drivers sheet but no row on Dr Summary (not loaded)." -f $FileName, $blocks[$k].Name)
        }
    }
    if ($drivers.Count -eq 0) { throw "Dr Summary: no drivers found." }
    Add-ImportDataDay $periodEnd                    # FeedRun DataFrom / DataTo: the pay period end (2026-12-02)
    return [PSCustomObject]@{ Workbook = 'DRI'; PeriodEnd = $periodEnd; Drivers = $drivers }
}

# ----------------------------------------------------------------------------
# WEST workbook
# ----------------------------------------------------------------------------

function Read-WestWeek {
    param($Sheet)
    $we = Find-Label $Sheet '(?i)^week\s*end$' 1 6
    $weekEnd = $(if ($we) { Get-CellDate $Sheet $we.Row ($we.Col - 1) } else { $null })
    $emp = Find-Label $Sheet '(?i)^employee$' 1 10 1 2
    if (-not $emp) { throw "$($Sheet.Name): no 'EMPLOYEE' heading." }
    $er = $emp.Row
    $rateCol = $null; $unionCol = $null; $statsCol = $null
    for ($c = 1; $c -le $Sheet.MaxCol; $c++) {
        $t = Get-CellString $Sheet $er $c
        if (-not $t) { continue }
        if ($t -match '(?i)^rate$' -and -not $rateCol) { $rateCol = $c }
        elseif ($t -match '(?i)^union$') { $unionCol = $c }
        elseif ($t -match '(?i)^stats?$') { $statsCol = $c }
    }
    if (-not $rateCol) { throw "$($Sheet.Name): no 'RATE' heading." }
    $groups = New-Object System.Collections.Generic.List[object]
    $dateRow = $(if ($we) { $we.Row } else { 2 })
    for ($c = 1; $c -le $Sheet.MaxCol; $c++) {
        $t = Get-CellString $Sheet $dateRow $c
        if ($t -and $t -match '(?i)^date$') {
            $d = Get-CellDate $Sheet $dateRow ($c + 1)
            if ($d -and (Get-CellString $Sheet $er ($c + 3)) -match '(?i)^hrs$') { $groups.Add(@{ Date = $d; Col = $c }) }
        }
    }
    if ($groups.Count -eq 0) { throw "$($Sheet.Name): no day columns (DATE headings) found." }
    $rows = @{}
    for ($r = $er + 1; $r -le $Sheet.MaxRow; $r++) {
        $name = Get-CellString $Sheet $r 1
        if (-not $name) { continue }
        if ($name -match '(?i)^total') { break }
        $days = New-Object System.Collections.Generic.List[object]
        foreach ($g in $groups) {
            $tank = Get-CellNumber $Sheet $r $g.Col; $bt = Get-CellNumber $Sheet $r ($g.Col + 1)
            $us = Get-CellNumber $Sheet $r ($g.Col + 2); $h = Get-CellNumber $Sheet $r ($g.Col + 3)
            if ((Nz $tank) -eq 0 -and (Nz $bt) -eq 0 -and (Nz $us) -eq 0 -and (Nz $h) -eq 0) { continue }
            $day = [ordered]@{ WorkDate = $g.Date; Note = $null }
            foreach ($f in $DayFields) { $day[$f] = $null }
            if ((Nz $tank) -ne 0) { $day.CdnMiles = $tank }
            if ((Nz $bt) -ne 0)   { $day.BTrainMiles = $bt }
            if ((Nz $us) -ne 0)   { $day.UsMiles = $us }
            if ((Nz $h) -ne 0)    { $day.Hours = $h }
            $days.Add([PSCustomObject]$day)
        }
        $rk = Get-NormName $name
        $rows[$rk] = [PSCustomObject]@{
            Name = $name; Rate = (Get-CellNumber $Sheet $r $rateCol)
            TankRate = (Get-CellNumber $Sheet $r ($rateCol + 1)); BTRate = (Get-CellNumber $Sheet $r ($rateCol + 2)); USRate = (Get-CellNumber $Sheet $r ($rateCol + 3))
            Union = $(if ($unionCol) { Get-CellText $Sheet $r $unionCol } else { $null })
            Stats = $(if ($statsCol) { Get-CellNumber $Sheet $r $statsCol } else { $null })
            Days = $days
        }
    }
    return [PSCustomObject]@{ WeekEnd = $weekEnd; Rows = $rows }
}

function Read-WestWorkbook {
    param($Sheets, [string]$FileName)
    $w1s = Get-SheetByName $Sheets 'wk1'; $w2s = Get-SheetByName $Sheets 'wk2'; $sms = Get-SheetByName $Sheets 'summary'
    if (-not $w1s -or -not $w2s -or -not $sms) { throw "WEST workbook needs sheets 'wk1', 'wk2' and 'summary'." }
    $w1 = Read-WestWeek $w1s
    $w2 = Read-WestWeek $w2s
    $periodEnd = $w1.WeekEnd
    if (-not $periodEnd) { throw "wk1: no 'week end' date." }
    if ($w2.WeekEnd -and $w2.WeekEnd -ne $periodEnd) {
        Write-Warning ("{0} -- wk2's week end ({1}) differs from wk1's ({2}); {2} used as the pay period end." -f $FileName, $w2.WeekEnd.ToString('yyyy-MM-dd'), $periodEnd.ToString('yyyy-MM-dd'))
    }

    $emp = Find-Label $sms '(?i)^employee$' 1 10 1 2
    if (-not $emp) { throw "summary: no 'EMPLOYEE' heading." }
    $er = $emp.Row
    $payDate = Find-DateRightOf $sms (Find-Label $sms '(?i)^pay\s*date$' 1 6)
    if (-not $payDate) { $payDate = $periodEnd.AddDays(11) }
    $col = @{}
    for ($c = 2; $c -le $sms.MaxCol; $c++) {
        $lo = Get-CellString $sms $er $c
        if (-not $lo) { continue }
        $up = Get-CellString $sms ($er - 1) $c
        $up = $(if ($up) { $up } else { '' })
        if ($lo -match '(?i)^stat$') { $col.Stat = $c }
        elseif ($lo -match '(?i)^cdn\s*miles$') { $col.Cdn = $c }
        elseif ($lo -match '(?i)^b/?t\s*miles$') { $col.BT = $c }
        elseif ($lo -match '(?i)^us\s*miles$') { $col.US = $c }
        elseif ($lo -match '(?i)^av@50$') { $col.MileHours = $c }
        elseif ($lo -match '(?i)^hrs$' -and $up -match '(?i)overtime') { $col.OTHours = $c }
        elseif ($lo -match '(?i)^hrs$' -and -not $col.Hours) { $col.Hours = $c }
        elseif ($lo -match '(?i)^hours$' -and $up -match '(?i)ei') { $col.EIHours = $c }
        elseif ($lo -match '(?i)^pay$' -and $up -match '(?i)^ot$') { $col.OTPay = $c }
        elseif ($lo -match '(?i)^pay$' -and $up -match '(?i)^gross$') { $col.Gross = $c }
        elseif ($lo -match '(?i)^a/?v$') { $col.Vac = $c }
        elseif ($lo -match '(?i)^add$') { $col.Add = $c }
        elseif ($lo -match '(?i)^deduct') { $col.Deduct = $c }
        elseif ($lo -match '(?i)^petty') { $col.Petty = $c }
        elseif ($lo -match '(?i)^description$') { $col.Note = $c }
        elseif ($lo -ceq 'GROSS') { $col.Total = $c }
    }
    foreach ($req in @('Hours', 'Stat', 'Gross', 'Total')) { if (-not $col[$req]) { throw "summary: no '$req' column found." } }

    $drivers = New-Object System.Collections.Generic.List[object]
    for ($r = $er + 1; $r -le $sms.MaxRow; $r++) {
        $name = Get-CellString $sms $r 1
        if (-not $name) { continue }
        if ($name -match '(?i)^total') { break }
        if ($name -match $LabelPattern) {           # 2026-12-28: "Corrected" typed in the name column is a label, not a driver
            $lp = $(if ($col.Total) { Get-CellNumber $sms $r $col.Total } else { $null })
            Write-Warning ("{0} -- summary row {1}: '{2}' is a label, not a driver, so it was not loaded. Its total is {3}: check that this pay is on a driver's own row." -f $FileName, $r, $name, (Format-Money $lp))
            continue
        }
        $key = Get-NormName $name
        $a = $w1.Rows[$key]; $b = $w2.Rows[$key]
        if (-not $a) { Write-Warning ("{0} -- {1}: on summary but not on wk1 (no rates or daily rows)." -f $FileName, $name) }
        $rate = $(if ($a) { $a.Rate } elseif ($b) { $b.Rate } else { $null })

        $s = New-Settlement
        $s.PayPeriodEnd = $periodEnd; $s.PayDate = $payDate; $s.Workbook = 'WEST'; $s.Division = 'WEST'; $s.DriverName = $name; $s.SheetName = $sms.Name
        $s.UnionLocal = $(if ($a) { $a.Union } else { $null })
        $s.HourlyRate = $rate
        $g = { param($c) if ($c) { Get-CellNumber $sms $r $c } else { $null } }
        $s.Hours = & $g $col.Hours; $s.StatHours = & $g $col.Stat; $s.OvertimeHours = & $g $col.OTHours
        $s.CdnMiles = & $g $col.Cdn; $s.BTrainMiles = & $g $col.BT; $s.UsMiles = & $g $col.US
        $s.MileHours = & $g $col.MileHours; $s.EIHours = & $g $col.EIHours
        $s.Gross = Round2 (& $g $col.Gross); $s.TotalPay = Round2 (& $g $col.Total)
        $s.VacationPay = Round2 (& $g $col.Vac); $s.Additions = Round2 (& $g $col.Add)
        $s.Deductions = Round2 (& $g $col.Deduct); $s.PettyCash = Round2 (& $g $col.Petty)
        $s.AdditionsNote = $(if ($col.Note) { Get-CellString $sms $r $col.Note } else { $null })
        foreach ($f in @('CdnMiles', 'BTrainMiles', 'UsMiles', 'OvertimeHours')) { if ((Nz $s[$f]) -eq 0) { $s[$f] = $null } }

        $items = New-Object System.Collections.Generic.List[object]
        foreach ($p in @(@{ N = 'Hours'; Q = $s.Hours; R = $rate }, @{ N = 'Stat'; Q = $s.StatHours; R = $rate },
                         @{ N = 'Tank Miles'; Q = $s.CdnMiles; R = $(if ($a) { $a.TankRate }) },
                         @{ N = 'Tank B/T Miles'; Q = $s.BTrainMiles; R = $(if ($a) { $a.BTRate }) },
                         @{ N = 'US Miles'; Q = $s.UsMiles; R = $(if ($a) { $a.USRate }) })) {
            if ((Nz $p.Q) -eq 0) { continue }
            $items.Add([PSCustomObject]@{ PayCode = (Get-PayCode 'WEST' $p.N); SheetColumn = $p.N; Quantity = $p.Q; Rate = $p.R
                                          Amount = $(if ($null -ne $p.R) { Round2 ($p.Q * $p.R) } else { $null }); Note = $null })
        }
        if ((Nz $s.OvertimeHours) -ne 0) {
            $otPay = Round2 (& $g $col.OTPay)
            $items.Add([PSCustomObject]@{ PayCode = (Get-PayCode 'WEST' 'Overtime'); SheetColumn = 'Overtime'; Quantity = $s.OvertimeHours
                                          Rate = $(if ($otPay) { [Math]::Round($otPay / $s.OvertimeHours, 4) } else { $null }); Amount = $otPay; Note = $null })
        }
        if ($s.VacationPay) { $items.Add([PSCustomObject]@{ PayCode = (Get-PayCode 'WEST' 'A/V'); SheetColumn = 'A/V'; Quantity = $null; Rate = $null; Amount = $s.VacationPay; Note = $null }) }
        foreach ($i in (Split-Additions 'WEST' $s.Additions $s.AdditionsNote $rate)) { $items.Add($i) }

        $days = New-Object System.Collections.Generic.List[object]
        foreach ($wk in @($a, $b)) { if ($wk) { foreach ($d in $wk.Days) { $days.Add($d) } } }
        $dh = [decimal]0; foreach ($d in $days) { $dh += (Nz $d.Hours) }
        if ([Math]::Abs($dh - (Nz $s.Hours)) -gt 0.01) {
            Write-Warning ("{0} -- {1}: daily hours on wk1 / wk2 add up to {2} but summary has {3}." -f $FileName, $name, $dh, (Nz $s.Hours))
        }
        $s.DayRows = $days.Count
        # summary's GROSS is gross + A/V + Add (+ Deduct as typed); Petty Cash is paid outside payroll
        Test-ItemTotal $s $items $FileName
        $drivers.Add([PSCustomObject]@{ Settlement = $s; Days = $days; Items = $items })
    }
    if ($drivers.Count -eq 0) { throw "summary: no drivers found." }
    Add-ImportDataDay $periodEnd                    # FeedRun DataFrom / DataTo: the pay period end (2026-12-02)
    return [PSCustomObject]@{ Workbook = 'WEST'; PeriodEnd = $periodEnd; Drivers = $drivers }
}

# ----------------------------------------------------------------------------
# Paymate payroll journal (text from pdftotext -layout)
# ----------------------------------------------------------------------------

$JournalItemRx = [regex]'(?<code>[A-Za-z0-9][A-Za-z0-9 .+/&\-]*?(?: \(ER\))?)\s*(?:\((?<qty>-?[\d,]+\.\d+)\s+(?<unit>[A-Za-z]+)\s+@\s+\$(?<rate>-?[\d,]+\.\d+)\))?\s{2,}(?<amt>-?\$-?[\d,]+\.\d{2}|-?\d[\d,]*\.\d{2})(?=\s|$)'

function Get-JournalLines {
    param([string]$Path)
    if ([IO.Path]::GetExtension($Path) -ieq '.txt') { return @(Get-Content -Path $Path -Encoding UTF8) }
    if (-not (Test-Path $PdfToTextPath)) {
        throw "pdftotext.exe not found at $PdfToTextPath. Install Poppler for Windows (github.com/oschwartz10612/poppler-windows/releases) to C:\Tools\poppler, or pass -PdfToTextPath."
    }
    $tmp = Join-Path $env:TEMP ("driverpay_{0}.txt" -f [guid]::NewGuid().ToString('N'))
    try {
        $out = & $PdfToTextPath -layout -enc UTF-8 $Path $tmp 2>&1
        if ($LASTEXITCODE -ne 0 -or -not (Test-Path $tmp)) { throw "pdftotext failed (exit $LASTEXITCODE): $out" }
        return @(Get-Content -Path $tmp -Encoding UTF8)
    }
    finally {
        if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue }
    }
}

function ConvertTo-JournalDate {
    param([string]$Text)
    $dt = [datetime]::MinValue
    foreach ($f in @('d MMM yyyy', 'dd MMM yyyy')) {
        if ([datetime]::TryParseExact($Text.Trim(), $f, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) { return $dt.Date }
    }
    return $null
}

function ConvertTo-JournalNumber {
    param([string]$Text)
    if (-not $Text) { return $null }
    $t = $Text -replace '[\$,]', ''
    $neg = $t.StartsWith('-')
    $t = $t.TrimStart('-')
    $d = [decimal]::Parse($t, $Invariant)
    if ($neg) { return -$d }
    return $d
}

function Close-JournalEmployee {
    param($Emp, [string]$Where)
    $h = $Emp.Header
    $earn = [decimal]0; $ded = [decimal]0
    foreach ($l in $Emp.Lines) {
        if ($l.Side -eq 'Earning') { $earn += (Nz $l.Amount) }
        elseif ($l.Side -eq 'Deduction') { $ded += (Nz $l.Amount) }
    }
    $who = "{0} {1}" -f $h.EmpCode, $h.EmployeeName
    if ($null -eq $h.TotalPayments) { Write-Warning ("{0} -- {1}: no 'Total payments' line read." -f $Where, $who) }
    elseif ([Math]::Abs($earn - $h.TotalPayments) -gt $Tolerance) {
        Write-Warning ("{0} -- {1}: earning lines read add up to {2} but Total payments is {3} (a line not read?)." -f $Where, $who, (Format-Money $earn), (Format-Money $h.TotalPayments))
    }
    if ($null -ne $h.TotalDeductions -and [Math]::Abs($ded - $h.TotalDeductions) -gt $Tolerance) {
        Write-Warning ("{0} -- {1}: deduction lines read add up to {2} but Total deductions is {3} (a new employer code? see EmployerPatterns)." -f $Where, $who, (Format-Money $ded), (Format-Money $h.TotalDeductions))
    }
    if ($null -ne $h.TotalPayments -and $null -ne $h.TotalDeductions -and $null -ne $h.NetPay -and
        [Math]::Abs($h.TotalPayments - $h.TotalDeductions - $h.NetPay) -gt $Tolerance) {
        Write-Warning ("{0} -- {1}: Total payments - Total deductions <> Net pay." -f $Where, $who)
    }
}

function Read-Journal {
    # An employee block runs from its header ("... Dept.: ... EI group: ...") to the next
    # header or subtotal page, so lines printed after "Net pay" still belong to it (the
    # text tools don't all put "Net pay" last). Header names wrap onto 2-3 lines: the
    # header starts at the last line beginning in column 1 before the "Dept.:" line.
    param([string[]]$Lines, [string]$FileName)
    $period = $null; $start = $null; $end = $null; $payment = $null; $payGroup = $null
    $emps = New-Object System.Collections.Generic.List[object]
    $seen = @{}
    $pending = New-Object System.Collections.Generic.List[string]
    $skip = $false; $cur = $null; $prev = ''

    $finish = {
        if ($null -ne $cur) {
            $code = $cur.Header.EmpCode
            if ($seen.ContainsKey($code)) {
                Write-Warning ("{0} -- employee code {1} appears twice ({2} / {3}); the second block was not loaded." -f $FileName, $code, $seen[$code], $cur.Header.EmployeeName)
            }
            else {
                $seen[$code] = $cur.Header.EmployeeName
                Close-JournalEmployee $cur $FileName
                $emps.Add($cur)
            }
        }
    }

    foreach ($raw in $Lines) {
        $line = $raw.TrimEnd()
        if (-not $payment -and $line -match 'Payment date:\s*(\d{1,2} \w{3} \d{4})') { $payment = ConvertTo-JournalDate $Matches[1] }
        if ($line -match 'Pay period:\s*(\d+)\s*\((.+?)\s+to\s+(.+?)\)') {
            $pp = [int]$Matches[1]; $ps = ConvertTo-JournalDate $Matches[2]; $pe = ConvertTo-JournalDate $Matches[3]
            if (-not $end) { $period = $pp; $start = $ps; $end = $pe }
            elseif ($pe -ne $end) { throw "the journal has more than one pay period ($($end.ToString('yyyy-MM-dd')) and $($pe.ToString('yyyy-MM-dd')))." }
            if (-not $payGroup -and $prev -match 'Pay group:\s*(\S+)') { $payGroup = $Matches[1] }
            $pending.Clear(); $prev = $line; continue
        }
        if ($line.Trim()) { $prev = $line }
        if ($line -match '^\s*Printed on|^\s*Payroll journal\s*$|Page \d+\s*$|Copyright|^\s*COONEY TRANSPORT') { $pending.Clear(); continue }
        if ($line -match 'Subtotals for|Totals for company') { . $finish; $cur = $null; $skip = $true; $pending.Clear(); continue }

        if ($line -match 'Dept\.:\s*(\S+)') {
            . $finish
            $skip = $false
            $dept = $Matches[1]
            $eig = $(if ($line -match 'EI group:\s*(\S+)') { $Matches[1] } else { $null })
            $hdr = New-Object System.Collections.Generic.List[string]
            if ($line -notmatch '^\s') { $hdr.Add($line) }
            else {
                $k = -1
                for ($x = $pending.Count - 1; $x -ge 0; $x--) { if ($pending[$x] -notmatch '^\s') { $k = $x; break } }
                if ($k -lt 0) { $k = 0 }
                for ($x = $k; $x -lt $pending.Count; $x++) { $hdr.Add($pending[$x]) }
                $hdr.Add($line)
            }
            $txt = ($hdr -join ' ') -replace 'Dept\.:.*$', ''
            $txt = $txt -creplace 'Pay(?=[A-Z\s]|$)', ' '
            $txt = $txt -replace 'group:\s*\S+', ' '
            $txt = ($txt -replace '\s+', ' ').Trim()
            # drop stray text in front of the employee code (an amount or code from the line above)
            $tok = @($txt -split ' ')
            $t0 = 0
            while ($t0 -lt $tok.Count - 1 -and $tok[$t0] -notmatch '^(?=.*\d)[A-Za-z0-9]{3,10}$|^[A-Z]{6}$') { $t0++ }
            if ($t0 -gt 0) { $txt = ($tok[$t0..($tok.Count - 1)] -join ' ') }
            $sp = $txt.IndexOf(' ')
            if ($sp -lt 1) { throw "could not read the employee code / name from: $txt" }
            $cur = [PSCustomObject]@{
                Header = [ordered]@{ EmpCode = $txt.Substring(0, $sp); EmployeeName = $txt.Substring($sp + 1).Trim(); Dept = $dept; EIGroup = $eig
                                     TotalPayments = $null; TotalDeductions = $null; NetPay = $null; Insurable = $null; EIHours = $null
                                     VacAccrued = $null; VacPaid = $null; VacOwed = $null }
                Lines = (New-Object System.Collections.Generic.List[object])
            }
            $pending.Clear(); continue
        }
        if ($skip) { if ($line.Trim()) { $pending.Add($line) }; continue }

        $ms = $(if ($null -ne $cur) { $JournalItemRx.Matches($line) } else { $null })
        if ($null -eq $ms -or $ms.Count -eq 0) { if ($line.Trim()) { $pending.Add($line) }; continue }
        $idx = 0
        foreach ($m in $ms) {
            $left = ($idx -eq 0 -and $m.Index -lt 30)
            $idx++
            $code = $m.Groups['code'].Value.Trim()
            $amt = ConvertTo-JournalNumber $m.Groups['amt'].Value
            $qty = $(if ($m.Groups['qty'].Success) { ConvertTo-JournalNumber $m.Groups['qty'].Value } else { $null })
            $rate = $(if ($m.Groups['rate'].Success) { ConvertTo-JournalNumber $m.Groups['rate'].Value } else { $null })
            $unit = $(if ($m.Groups['unit'].Success) { $m.Groups['unit'].Value } else { $null })
            $h = $cur.Header
            if ($code -eq 'Total payments') { $h.TotalPayments = $amt; continue }
            if ($code -eq 'Total deductions') { $h.TotalDeductions = $amt; continue }
            if ($code -eq 'Net pay') { $h.NetPay = $amt; continue }
            $side = $null
            foreach ($pat in $EmployerPatterns) { if ($code -match $pat) { $side = 'Employer' } }
            if (-not $side) {
                if ($MemoCodes -contains $code) { $side = 'Memo' }
                elseif ($left) { $side = 'Earning' }
                else { $side = 'Deduction' }
            }
            switch ($code) {
                'VacAccrued' { $h.VacAccrued = $amt }
                'Vac Paid'   { $h.VacPaid = $amt }
                'Vac Owed'   { $h.VacOwed = $amt }
                'Insurable'  { $h.Insurable = $amt }
                'EI hours'   { $h.EIHours = $amt }
            }
            $cur.Lines.Add([PSCustomObject]@{ Side = $side; Code = $code; Quantity = $qty; Unit = $unit; Rate = $rate; Amount = $amt })
        }
    }
    . $finish
    if (-not $end) { throw "no 'Pay period: nn (d MMM yyyy to d MMM yyyy)' line found. Is this a Paymate payroll journal?" }
    if ($emps.Count -eq 0) { throw "no employees found in the journal." }
    Add-ImportDataDay $end                          # FeedRun DataFrom / DataTo: the period end, as PayrollJournal is dated (2026-12-02)
    return [PSCustomObject]@{ PayPeriodNo = $period; PeriodStart = $start; PeriodEnd = $end; PaymentDate = $payment; PayGroup = $payGroup; Employees = $emps }
}

# ----------------------------------------------------------------------------
# Name matching: workbook name -> journal employee
# ----------------------------------------------------------------------------

function Get-Levenshtein {
    param([string]$A, [string]$B)
    $n = $A.Length; $m = $B.Length
    if ($n -eq 0) { return $m }; if ($m -eq 0) { return $n }
    # two rows instead of a 2-D array (Windows PowerShell 5.1 can't parse $d[$i, ($j - 1)])
    $prev = New-Object int[] ($m + 1)
    $curr = New-Object int[] ($m + 1)
    for ($j = 0; $j -le $m; $j++) { $prev[$j] = $j }
    for ($i = 1; $i -le $n; $i++) {
        $curr[0] = $i
        $ca = $A.Substring($i - 1, 1)
        for ($j = 1; $j -le $m; $j++) {
            $cost = 1
            if ($ca -eq $B.Substring($j - 1, 1)) { $cost = 0 }
            $jm = $j - 1
            $x = $prev[$j] + 1
            $y = $curr[$jm] + 1
            $z = $prev[$jm] + $cost
            $curr[$j] = [Math]::Min([Math]::Min($x, $y), $z)
        }
        $tmp = $prev; $prev = $curr; $curr = $tmp
    }
    return $prev[$m]
}

function Split-Name {
    param([string]$Norm)
    $p = $Norm.Split(',', 2)
    $last = $p[0].Trim()
    $first = $(if ($p.Count -gt 1) { $p[1].Trim() } else { '' })
    return @{ Last = $last; First = $first; FirstWord = ($first -split ' ')[0] }
}

function Find-NameMatches {
    # $Names: objects with Workbook, DriverName, Division. $Cands: EmpCode, EmployeeName, Dept.
    # Returns @{Pairs = list of @{Workbook; DriverName; EmpCode; EmployeeName; Method}; Unmatched = the $Names not matched}
    # -LastName adds a last tier: same last name, one candidate left (used only within one pay
    # period, among the employees paid in it that no workbook name points to yet).
    param($Names, $Cands, [switch]$LastName)
    $pool = New-Object System.Collections.Generic.List[object]
    foreach ($c in $Cands) { $pool.Add([PSCustomObject]@{ EmpCode = $c.EmpCode; EmployeeName = $c.EmployeeName; Dept = $c.Dept; N = (Split-Name (Get-NormName $c.EmployeeName)); Norm = (Get-NormName $c.EmployeeName) }) }
    $pairs = New-Object System.Collections.Generic.List[object]
    $unmatched = New-Object System.Collections.Generic.List[object]
    $tests = @(
        @{ M = 'Exact'; T = { param($w, $c) $w.Norm -eq $c.Norm } },
        @{ M = 'Close'; T = { param($w, $c) $w.N.Last -eq $c.N.Last -and $w.N.FirstWord -and $c.N.FirstWord -and ($c.N.FirstWord.StartsWith($w.N.FirstWord) -or $w.N.FirstWord.StartsWith($c.N.FirstWord)) } },
        @{ M = 'Close'; T = { param($w, $c) $w.N.Last -eq $c.N.Last -and $w.N.FirstWord -and $c.N.FirstWord -and ((@($c.N.First -split ' ') -contains $w.N.FirstWord) -or (@($w.N.First -split ' ') -contains $c.N.FirstWord)) } },
        @{ M = 'Close'; T = { param($w, $c) $w.N.Last -eq $c.N.Last -and $w.N.First -and $c.N.First -and $w.N.First[0] -eq $c.N.First[0] } },
        @{ M = 'Close'; T = { param($w, $c) $w.N.First -and $w.N.First -eq $c.N.First -and (Get-Levenshtein $w.N.Last $c.N.Last) -le 2 } }
    )
    if ($LastName) { $tests += @{ M = 'LastName'; T = { param($w, $c) $w.N.Last -and $w.N.Last -eq $c.N.Last } } }
    # exact matches first for everyone, then the close tiers
    $todo = New-Object System.Collections.Generic.List[object]
    foreach ($n in $Names) { $todo.Add([PSCustomObject]@{ Src = $n; Norm = (Get-NormName $n.DriverName); N = (Split-Name (Get-NormName $n.DriverName)); Done = $false }) }
    foreach ($t in $tests) {
        foreach ($w in $todo) {
            if ($w.Done) { continue }
            $dept = $(if ($w.Src.Division) { 'TK' + $w.Src.Division } else { $null })
            $hits = @($pool | Where-Object { & $t.T $w $_ })
            if ($dept -and $hits.Count -gt 1) { $same = @($hits | Where-Object { $_.Dept -eq $dept }); if ($same.Count -ge 1) { $hits = $same } }
            if ($hits.Count -eq 1) {
                $h = $hits[0]
                $pairs.Add([PSCustomObject]@{ Workbook = $w.Src.Workbook; DriverName = $w.Src.DriverName; EmpCode = $h.EmpCode; EmployeeName = $h.EmployeeName; Method = $t.M })
                [void]$pool.Remove($h); $w.Done = $true
            }
        }
    }
    foreach ($w in $todo) { if (-not $w.Done) { $unmatched.Add($w.Src) } }
    return [PSCustomObject]@{ Pairs = $pairs; Unmatched = $unmatched }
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

function Get-CodeMapFromDb {
    param($Connection)
    try {
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT Workbook, SheetColumn, PayCode FROM dbo.DriverPayCodeMap;"
        $rd = $cmd.ExecuteReader(); $n = 0
        try { while ($rd.Read()) { $mk = "{0}|{1}" -f $rd.GetString(0).Trim(), $rd.GetString(1).Trim(); $script:CodeMap[$mk] = $rd.GetString(2).Trim(); $n++ } }
        finally { $rd.Close() }
        Write-Log ("Pay code map: {0} row(s) from dbo.DriverPayCodeMap." -f $n)
    }
    catch { Write-Warning ("Could not read dbo.DriverPayCodeMap ({0}); built-in codes used." -f $_.Exception.Message) }
}

function Save-Workbook {
    param($Connection, $Wb, [string]$FileName)
    $existing = New-Object 'System.Collections.Generic.HashSet[string]'
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = "SELECT DriverName FROM dbo.DriverPaySettlement WHERE PayPeriodEnd = @P AND Workbook = @W;"
    Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $Wb.PeriodEnd
    Add-SqlParam $cmd "@W" ([System.Data.SqlDbType]::VarChar) $Wb.Workbook 10
    $rd = $cmd.ExecuteReader()
    try { while ($rd.Read()) { [void]$existing.Add(([string]$rd.GetValue(0)).Trim().ToUpperInvariant()) } } finally { $rd.Close() }

    $toLoad = @($Wb.Drivers | Where-Object { -not $existing.Contains($_.Settlement.DriverName.Trim().ToUpperInvariant()) })
    $dupes = $Wb.Drivers.Count - $toLoad.Count
    if ($dupes -gt 0) { Write-Warning ("{0} -- {1} driver(s) already loaded for {2} were skipped." -f $FileName, $dupes, $Wb.PeriodEnd.ToString('yyyy-MM-dd')) }
    $loaded = 0; $total = [decimal]0
    if ($toLoad.Count -eq 0) { return @{ Loaded = 0; Duplicates = $dupes; Total = 0 } }

    $VarT = [System.Data.SqlDbType]::VarChar; $DecT = [System.Data.SqlDbType]::Decimal; $stamp = Get-Date
    $tx = $Connection.BeginTransaction()
    try {
        foreach ($drv in $toLoad) {
            $s = $drv.Settlement
            $cols = @('PayPeriodEnd', 'PayDate', 'Workbook', 'Division', 'DriverName', 'UnionLocal', 'SeniorityDate', 'RateNote', 'HourlyRate') +
                    $SettlementQtyFields + $SettlementMoneyFields + @('AdditionsNote', 'DayRows', 'SourceFile', 'SheetName', 'ImportDateTime')
            $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
            $cmd.CommandText = "INSERT INTO dbo.DriverPaySettlement ({0}) VALUES ({1}); SELECT CAST(SCOPE_IDENTITY() AS int);" -f `
                ($cols -join ', '), (($cols | ForEach-Object { '@' + $_ }) -join ', ')
            Add-SqlParam $cmd "@PayPeriodEnd" ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
            Add-SqlParam $cmd "@PayDate" ([System.Data.SqlDbType]::Date) $s.PayDate
            Add-SqlParam $cmd "@Workbook" $VarT $s.Workbook 10
            Add-SqlParam $cmd "@Division" $VarT (Cut $s.Division 10) 10
            Add-SqlParam $cmd "@DriverName" $VarT (Cut $s.DriverName 100) 100
            Add-SqlParam $cmd "@UnionLocal" $VarT (Cut $s.UnionLocal 10) 10
            Add-SqlParam $cmd "@SeniorityDate" ([System.Data.SqlDbType]::Date) $s.SeniorityDate
            Add-SqlParam $cmd "@RateNote" $VarT (Cut $s.RateNote 20) 20
            Add-SqlParam $cmd "@HourlyRate" $DecT $s.HourlyRate 0 10 4
            foreach ($f in $SettlementQtyFields) { Add-SqlParam $cmd ("@" + $f) $DecT $(if ($null -ne $s[$f]) { [Math]::Round([decimal]$s[$f], 2) } else { $null }) 0 10 2 }
            foreach ($f in $SettlementMoneyFields) { Add-SqlParam $cmd ("@" + $f) $DecT $s[$f] 0 12 2 }
            Add-SqlParam $cmd "@AdditionsNote" $VarT (Cut $s.AdditionsNote 200) 200
            Add-SqlParam $cmd "@DayRows" ([System.Data.SqlDbType]::Int) $s.DayRows
            Add-SqlParam $cmd "@SourceFile" $VarT (Cut $FileName 260) 260
            Add-SqlParam $cmd "@SheetName" $VarT (Cut $s.SheetName 50) 50
            Add-SqlParam $cmd "@ImportDateTime" ([System.Data.SqlDbType]::DateTime) $stamp
            $sid = [int]$cmd.ExecuteScalar()

            foreach ($d in $drv.Days) {
                $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
                $dc = @('SettlementID', 'PayPeriodEnd', 'DriverName', 'WorkDate') + $DayFields + @('Note', 'ImportDateTime')
                $cmd.CommandText = "INSERT INTO dbo.DriverPayDay ({0}) VALUES ({1});" -f ($dc -join ', '), (($dc | ForEach-Object { '@' + $_ }) -join ', ')
                Add-SqlParam $cmd "@SettlementID" ([System.Data.SqlDbType]::Int) $sid
                Add-SqlParam $cmd "@PayPeriodEnd" ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
                Add-SqlParam $cmd "@DriverName" $VarT (Cut $s.DriverName 100) 100
                Add-SqlParam $cmd "@WorkDate" ([System.Data.SqlDbType]::Date) $d.WorkDate
                foreach ($f in $DayFields) { Add-SqlParam $cmd ("@" + $f) $DecT $(if ($null -ne $d.$f) { [Math]::Round([decimal]$d.$f, 2) } else { $null }) 0 10 2 }
                Add-SqlParam $cmd "@Note" $VarT (Cut $d.Note 100) 100
                Add-SqlParam $cmd "@ImportDateTime" ([System.Data.SqlDbType]::DateTime) $stamp
                [void]$cmd.ExecuteNonQuery()
            }
            foreach ($i in $drv.Items) {
                $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
                $cmd.CommandText = "INSERT INTO dbo.DriverPayItem (SettlementID, PayPeriodEnd, DriverName, PayCode, SheetColumn, Quantity, Rate, Amount, Note, ImportDateTime) VALUES (@S, @P, @N, @C, @SC, @Q, @R, @A, @NT, @IDT);"
                Add-SqlParam $cmd "@S" ([System.Data.SqlDbType]::Int) $sid
                Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $s.PayPeriodEnd
                Add-SqlParam $cmd "@N" $VarT (Cut $s.DriverName 100) 100
                Add-SqlParam $cmd "@C" $VarT (Cut $i.PayCode 30) 30
                Add-SqlParam $cmd "@SC" $VarT (Cut $i.SheetColumn 40) 40
                Add-SqlParam $cmd "@Q" $DecT $(if ($null -ne $i.Quantity) { [Math]::Round([decimal]$i.Quantity, 4) } else { $null }) 0 12 4
                Add-SqlParam $cmd "@R" $DecT $i.Rate 0 10 4
                Add-SqlParam $cmd "@A" $DecT $i.Amount 0 12 2
                Add-SqlParam $cmd "@NT" $VarT (Cut $i.Note 200) 200
                Add-SqlParam $cmd "@IDT" ([System.Data.SqlDbType]::DateTime) $stamp
                [void]$cmd.ExecuteNonQuery()
            }
            $loaded++; $total += (Nz $s.TotalPay)
        }
        $tx.Commit()
    }
    catch { try { $tx.Rollback() } catch { }; throw }
    return @{ Loaded = $loaded; Duplicates = $dupes; Total = $total }
}

function Save-Journal {
    param($Connection, $J, [string]$FileName)
    $existing = New-Object 'System.Collections.Generic.HashSet[string]'
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = "SELECT EmpCode FROM dbo.PayrollJournal WHERE PeriodEnd = @P;"
    Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $J.PeriodEnd
    $rd = $cmd.ExecuteReader()
    try { while ($rd.Read()) { [void]$existing.Add(([string]$rd.GetValue(0)).Trim().ToUpperInvariant()) } } finally { $rd.Close() }

    $toLoad = @($J.Employees | Where-Object { -not $existing.Contains($_.Header.EmpCode.ToUpperInvariant()) })
    $dupes = $J.Employees.Count - $toLoad.Count
    if ($dupes -gt 0) { Write-Warning ("{0} -- {1} employee(s) already loaded for {2} were skipped." -f $FileName, $dupes, $J.PeriodEnd.ToString('yyyy-MM-dd')) }
    if ($toLoad.Count -eq 0) { return @{ Loaded = 0; Duplicates = $dupes; Lines = 0; Net = 0 } }

    $VarT = [System.Data.SqlDbType]::VarChar; $DecT = [System.Data.SqlDbType]::Decimal; $stamp = Get-Date
    $loaded = 0; $lines = 0; $net = [decimal]0
    $tx = $Connection.BeginTransaction()
    try {
        foreach ($e in $toLoad) {
            $h = $e.Header
            $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
            $cmd.CommandText = @"
INSERT INTO dbo.PayrollJournal (PayPeriodNo, PeriodStart, PeriodEnd, PaymentDate, PayGroup, EmpCode, EmployeeName, Dept, EIGroup,
    TotalPayments, TotalDeductions, NetPay, Insurable, EIHours, VacAccrued, VacPaid, VacOwed, SourceFile, ImportDateTime)
VALUES (@No, @PS, @PE, @PD, @PG, @EC, @EN, @DP, @EI, @TP, @TD, @NP, @INS, @EIH, @VA, @VP, @VO, @SF, @IDT);
SELECT CAST(SCOPE_IDENTITY() AS int);
"@
            Add-SqlParam $cmd "@No" ([System.Data.SqlDbType]::Int) $J.PayPeriodNo
            Add-SqlParam $cmd "@PS" ([System.Data.SqlDbType]::Date) $J.PeriodStart
            Add-SqlParam $cmd "@PE" ([System.Data.SqlDbType]::Date) $J.PeriodEnd
            Add-SqlParam $cmd "@PD" ([System.Data.SqlDbType]::Date) $J.PaymentDate
            Add-SqlParam $cmd "@PG" $VarT (Cut $J.PayGroup 20) 20
            Add-SqlParam $cmd "@EC" $VarT (Cut $h.EmpCode 20) 20
            Add-SqlParam $cmd "@EN" $VarT (Cut $h.EmployeeName 100) 100
            Add-SqlParam $cmd "@DP" $VarT (Cut $h.Dept 20) 20
            Add-SqlParam $cmd "@EI" $VarT (Cut $h.EIGroup 20) 20
            Add-SqlParam $cmd "@TP" $DecT $h.TotalPayments 0 12 2
            Add-SqlParam $cmd "@TD" $DecT $h.TotalDeductions 0 12 2
            Add-SqlParam $cmd "@NP" $DecT $h.NetPay 0 12 2
            Add-SqlParam $cmd "@INS" $DecT $h.Insurable 0 12 2
            Add-SqlParam $cmd "@EIH" $DecT $h.EIHours 0 9 2
            Add-SqlParam $cmd "@VA" $DecT $h.VacAccrued 0 12 2
            Add-SqlParam $cmd "@VP" $DecT $h.VacPaid 0 12 2
            Add-SqlParam $cmd "@VO" $DecT $h.VacOwed 0 12 2
            Add-SqlParam $cmd "@SF" $VarT (Cut $FileName 260) 260
            Add-SqlParam $cmd "@IDT" ([System.Data.SqlDbType]::DateTime) $stamp
            $jid = [int]$cmd.ExecuteScalar()
            foreach ($l in $e.Lines) {
                $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
                $cmd.CommandText = "INSERT INTO dbo.PayrollJournalLine (JournalID, PeriodEnd, EmpCode, Side, Code, Quantity, Unit, Rate, Amount, ImportDateTime) VALUES (@J, @PE, @EC, @SD, @CD, @Q, @U, @R, @A, @IDT);"
                Add-SqlParam $cmd "@J" ([System.Data.SqlDbType]::Int) $jid
                Add-SqlParam $cmd "@PE" ([System.Data.SqlDbType]::Date) $J.PeriodEnd
                Add-SqlParam $cmd "@EC" $VarT (Cut $h.EmpCode 20) 20
                Add-SqlParam $cmd "@SD" $VarT $l.Side 10
                Add-SqlParam $cmd "@CD" $VarT (Cut $l.Code 30) 30
                Add-SqlParam $cmd "@Q" $DecT $l.Quantity 0 12 4
                Add-SqlParam $cmd "@U" $VarT (Cut $l.Unit 10) 10
                Add-SqlParam $cmd "@R" $DecT $l.Rate 0 10 4
                Add-SqlParam $cmd "@A" $DecT $l.Amount 0 12 2
                Add-SqlParam $cmd "@IDT" ([System.Data.SqlDbType]::DateTime) $stamp
                [void]$cmd.ExecuteNonQuery()
                $lines++
            }
            $loaded++; $net += (Nz $h.NetPay)
        }
        $tx.Commit()
    }
    catch { try { $tx.Rollback() } catch { }; throw }
    return @{ Loaded = $loaded; Duplicates = $dupes; Lines = $lines; Net = $net }
}

function Get-Rows {
    param($Connection, [string]$Sql)
    $cmd = $Connection.CreateCommand(); $cmd.CommandText = $Sql; $cmd.CommandTimeout = 120
    $rows = New-Object System.Collections.Generic.List[object]
    $rd = $cmd.ExecuteReader()
    try {
        while ($rd.Read()) {
            $o = [ordered]@{}
            for ($i = 0; $i -lt $rd.FieldCount; $i++) { $v = $rd.GetValue($i); $o[$rd.GetName($i)] = $(if ($v -is [DBNull]) { $null } else { $v }) }
            $rows.Add([PSCustomObject]$o)
        }
    } finally { $rd.Close() }
    return $rows
}

function Update-EmployeeXref {
    param($Connection)
    # 1. every journal employee, with the latest name / department
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = @"
;WITH L AS (SELECT EmpCode, EmployeeName, Dept,
                   ROW_NUMBER() OVER (PARTITION BY EmpCode ORDER BY CASE WHEN Dept IN ('TKEAST', 'TKWEST', 'BROKERS') THEN 0 ELSE 1 END,
                                                                PeriodEnd DESC, JournalID DESC) AS rn
            FROM dbo.PayrollJournal)
INSERT INTO dbo.PayrollEmployeeXref (EmpCode, EmployeeName, Dept)
SELECT L.EmpCode, L.EmployeeName, L.Dept FROM L
WHERE L.rn = 1 AND NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref X WHERE X.EmpCode = L.EmpCode);
SELECT @@ROWCOUNT;
"@
    $added = [int]$cmd.ExecuteScalar()
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = @"
;WITH L AS (SELECT EmpCode, EmployeeName, Dept, ROW_NUMBER() OVER (PARTITION BY EmpCode ORDER BY PeriodEnd DESC, JournalID DESC) AS rn
            FROM dbo.PayrollJournal)
UPDATE X SET EmployeeName = L.EmployeeName, UpdatedAt = GETDATE()
FROM dbo.PayrollEmployeeXref X JOIN L ON L.EmpCode = X.EmpCode AND L.rn = 1
WHERE X.EmployeeName <> L.EmployeeName;
-- Dept (2026-11-12): from the employee's latest row with a real department (TKEAST / TKWEST / BROKERS), so
-- rows filed under CBS-NEW or the pay group "001" don't change it; never when set by hand (MatchMethod = 'Manual').
;WITH D AS (SELECT EmpCode, Dept, ROW_NUMBER() OVER (PARTITION BY EmpCode ORDER BY PeriodEnd DESC, JournalID DESC) AS rn
            FROM dbo.PayrollJournal WHERE Dept IN ('TKEAST', 'TKWEST', 'BROKERS'))
UPDATE X SET Dept = D.Dept, UpdatedAt = GETDATE()
FROM dbo.PayrollEmployeeXref X JOIN D ON D.EmpCode = X.EmpCode AND D.rn = 1
WHERE ISNULL(X.Dept, '') <> D.Dept AND ISNULL(X.MatchMethod, '') <> 'Manual';
"@
    [void]$cmd.ExecuteNonQuery()
    if ($added -gt 0) { Write-Log ("Employee cross-reference: {0} new employee(s) from the journal." -f $added) }

    # 2. broker units: BrokerPaySettlement.EmpID = Paymate code
    $cmd = $Connection.CreateCommand()
    $cmd.CommandText = @"
IF OBJECT_ID('dbo.BrokerPaySettlement', 'U') IS NOT NULL
    UPDATE X SET BrokerUnit = B.Unit, UpdatedAt = GETDATE()
    FROM dbo.PayrollEmployeeXref X
    CROSS APPLY (SELECT TOP 1 Unit FROM dbo.BrokerPaySettlement S WHERE LTRIM(RTRIM(S.EmpID)) = X.EmpCode ORDER BY S.PayPeriodEnd DESC) B
    WHERE ISNULL(X.BrokerUnit, '') <> B.Unit;
"@
    [void]$cmd.ExecuteNonQuery()

    # 3. workbook names -> journal employees (dbo.PayrollEmployeeName; an employee can have several
    #    spellings, e.g. "DOWD, ART" one period and "DOWD, ARTHUR" another). Rows are only ever added.
    #    a) per pay period: the names not known yet against the TK employees paid in that period
    #       that no workbook name points to yet (exact, close, then same last name)
    #    b) what is left (e.g. $0 drivers, not in the journal) against the TK employees with no name at all
    $names = Get-Rows $Connection @"
SELECT S.PayPeriodEnd, S.Workbook, S.DriverName, S.Division, ABS(ISNULL(S.TotalPay, 0)) AS Pay
FROM dbo.DriverPaySettlement S
WHERE NOT EXISTS (SELECT 1 FROM dbo.vPayrollEmployeeName N WHERE N.Workbook = S.Workbook AND N.WorkbookName = S.DriverName)
  AND EXISTS (SELECT 1 FROM dbo.PayrollJournal J WHERE J.PeriodEnd = S.PayPeriodEnd)     -- that period's journal is in
ORDER BY S.PayPeriodEnd, S.Workbook, S.DriverName;
"@
    if ($names.Count -gt 0) {
        $done = New-Object 'System.Collections.Generic.HashSet[string]'
        $allPairs = New-Object System.Collections.Generic.List[object]
        $saveName = {
            param($p, $period)
            $key = "{0}|{1}" -f $p.Workbook, $p.DriverName.Trim().ToUpperInvariant()
            if (-not $done.Add($key)) { return }
            $cmd = $Connection.CreateCommand()
            $cmd.CommandText = @"
IF NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeName WHERE Workbook = @W AND WorkbookName = @N)
    INSERT INTO dbo.PayrollEmployeeName (Workbook, WorkbookName, EmpCode, MatchMethod, FirstPeriodEnd) VALUES (@W, @N, @E, @M, @P);
UPDATE dbo.PayrollEmployeeXref SET Workbook = @W, WorkbookName = @N, MatchMethod = @M, UpdatedAt = GETDATE()
WHERE EmpCode = @E AND WorkbookName IS NULL AND ISNULL(MatchMethod, '') <> 'Manual'
  AND NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref X2 WHERE X2.Workbook = @W AND X2.WorkbookName = @N);
"@
            Add-SqlParam $cmd "@W" ([System.Data.SqlDbType]::VarChar) $p.Workbook 10
            Add-SqlParam $cmd "@N" ([System.Data.SqlDbType]::VarChar) (Cut $p.DriverName 100) 100
            Add-SqlParam $cmd "@M" ([System.Data.SqlDbType]::VarChar) $p.Method 10
            Add-SqlParam $cmd "@E" ([System.Data.SqlDbType]::VarChar) $p.EmpCode 20
            Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) $period
            [void]$cmd.ExecuteNonQuery()
            $allPairs.Add($p)
            if ($p.Method -ne 'Exact') { Write-Log ("Employee names: '{0}' ({1}) matched to {2} '{3}' ({4} match; if wrong, delete it from PayrollEmployeeName or correct it with MatchMethod = 'Manual')." -f $p.DriverName, $p.Workbook, $p.EmpCode, $p.EmployeeName, $p.Method) }
        }

        # a) per period
        $left = New-Object System.Collections.Generic.List[object]
        foreach ($g in ($names | Group-Object { ([datetime]$_.PayPeriodEnd).ToString('yyyy-MM-dd') })) {
            $ps = $g.Name
            $cands = Get-Rows $Connection @"
SELECT J.EmpCode, J.EmployeeName, J.Dept
FROM dbo.PayrollJournal J
JOIN dbo.PayrollEmployeeXref X ON X.EmpCode = J.EmpCode AND X.Active = 1
WHERE J.PeriodEnd = '$ps' AND (J.Dept IN ('TKEAST', 'TKWEST') OR X.Dept IN ('TKEAST', 'TKWEST'))
  AND NOT EXISTS (SELECT 1 FROM dbo.DriverPaySettlement S
                  JOIN dbo.vPayrollEmployeeName N ON N.Workbook = S.Workbook AND N.WorkbookName = S.DriverName
                  WHERE S.PayPeriodEnd = J.PeriodEnd AND N.EmpCode = J.EmpCode);
"@
            $todo = @($g.Group | Where-Object { -not $done.Contains(("{0}|{1}" -f $_.Workbook, $_.DriverName.Trim().ToUpperInvariant())) })
            if ($cands.Count -gt 0 -and $todo.Count -gt 0) {
                $res = Find-NameMatches $todo $cands -LastName
                foreach ($p in $res.Pairs) { & $saveName $p ([datetime]$ps) }
                foreach ($u in $res.Unmatched) { $left.Add($u) }
            }
            else { foreach ($u in $todo) { $left.Add($u) } }
        }

        # b) the rest, against employees with no workbook name at all (no last-name-only tier here)
        $left = @($left | Where-Object { -not $done.Contains(("{0}|{1}" -f $_.Workbook, $_.DriverName.Trim().ToUpperInvariant())) } |
                  Sort-Object Workbook, DriverName -Unique)
        $unmatched = @()
        if ($left.Count -gt 0) {
            $cands = Get-Rows $Connection @"
SELECT X.EmpCode, X.EmployeeName, X.Dept FROM dbo.PayrollEmployeeXref X
WHERE X.Active = 1 AND X.Dept IN ('TKEAST', 'TKWEST')
  AND NOT EXISTS (SELECT 1 FROM dbo.vPayrollEmployeeName N WHERE N.EmpCode = X.EmpCode);
"@
            if ($cands.Count -gt 0) {
                $res = Find-NameMatches $left $cands
                foreach ($p in $res.Pairs) {
                    $src = @($left | Where-Object { $_.Workbook -eq $p.Workbook -and $_.DriverName -eq $p.DriverName })[0]
                    & $saveName $p ([datetime]$src.PayPeriodEnd)
                }
                $unmatched = @($res.Unmatched)
            }
            else { $unmatched = $left }
        }
        if ($allPairs.Count -gt 0) { Write-Log ("Employee names: {0} workbook name(s) matched to Paymate employees." -f $allPairs.Count) }
        $paid = @($unmatched | Where-Object { $_.Pay -ne 0 })
        $zero = @($unmatched | Where-Object { $_.Pay -eq 0 })
        if ($paid.Count -gt 0) {
            Write-Warning ("Employee names: {0} workbook driver(s) with pay not matched to a Paymate employee (add them to PayrollEmployeeName with MatchMethod = 'Manual'): {1}." -f `
                $paid.Count, (($paid | ForEach-Object { "{0} ({1})" -f $_.DriverName, $_.Workbook }) -join '; '))
        }
        if ($zero.Count -gt 0) { Write-Log ("Employee names: {0} workbook driver(s) with no pay not matched (info only): {1}." -f $zero.Count, (($zero | ForEach-Object { $_.DriverName }) -join '; ')) }
    }

    # 4. employee # -> DriverAssetInfo (TMW driver ID, PeopleNet ID)
    try {
        $missing = Get-Rows $Connection "EXEC dbo.usp_LinkPayrollDriverAssets;"
        $tk = @($missing | Where-Object { $_.Dept -like 'TK*' })
        $br = @($missing | Where-Object { $_.Dept -notlike 'TK*' })
        if ($tk.Count -gt 0) {
            Write-Warning ("DriverAssetInfo: {0} tank driver(s) paid in the journal have no matching [Emp #]: {1}." -f $tk.Count, (($tk | ForEach-Object { "{0} {1} ({2})" -f $_.EmpCode, $_.EmployeeName, $_.Dept }) -join '; '))
        }
        if ($br.Count -gt 0) { Write-Log ("DriverAssetInfo: {0} broker(s) with no matching [Emp #] (info only)." -f $br.Count) }
    }
    catch { Write-Warning ("usp_LinkPayrollDriverAssets failed: {0} (run script 01a)." -f $_.Exception.Message) }
}

function Write-PayCheck {
    # vDriverPayCheck for the pay periods touched: counts, and a WARNING per driver that doesn't match.
    param($Connection, $Periods)
    foreach ($p in ($Periods | Sort-Object -Unique)) {
        $ps = ([datetime]$p).ToString('yyyy-MM-dd')
        $rows = Get-Rows $Connection ("SELECT Status, DriverName, EmployeeName, EmpCode, WorkbookTotal, JournalTotal, Difference, LinesDiffer FROM dbo.vDriverPayCheck WHERE PayPeriodEnd = '{0}';" -f $ps)
        $hasJournal = Get-Rows $Connection ("SELECT COUNT(*) AS N FROM dbo.PayrollJournal WHERE PeriodEnd = '{0}';" -f $ps)
        $hasWb = Get-Rows $Connection ("SELECT COUNT(*) AS N FROM dbo.DriverPaySettlement WHERE PayPeriodEnd = '{0}';" -f $ps)
        if ($hasJournal[0].N -eq 0 -or $hasWb[0].N -eq 0) {
            Write-Log ("Pay check {0}: waiting for the {1} (both the workbooks and the journal are needed)." -f $ps, $(if ($hasJournal[0].N -eq 0) { 'journal PDF' } else { 'workbooks' }))
            continue
        }
        $counts = ($rows | Group-Object Status | Sort-Object Name | ForEach-Object { "{0} {1}" -f $_.Name, $_.Count }) -join ', '
        Write-Log ("Pay check {0}: {1}." -f $ps, $counts)
        foreach ($r in $rows) {
            if ($r.Status -in @('OK', 'Nothing to pay')) { continue }
            $item = ''
            if ($r.LinesDiffer -gt 0 -and $r.EmpCode) {
                $cmd = $Connection.CreateCommand()
                $cmd.CommandText = "SELECT PayCode, Status, WorkbookQty, JournalQty, WorkbookAmount, JournalAmount FROM dbo.vDriverPayItemCheck WHERE PayPeriodEnd = @P AND EmpCode = @E AND Status <> 'OK';"
                Add-SqlParam $cmd "@P" ([System.Data.SqlDbType]::Date) ([datetime]$p)
                Add-SqlParam $cmd "@E" ([System.Data.SqlDbType]::VarChar) $r.EmpCode 20
                $parts = New-Object System.Collections.Generic.List[string]
                $rd = $cmd.ExecuteReader()
                try { while ($rd.Read()) { $parts.Add(("{0}: {1} (workbook {2} / {3}, journal {4} / {5})" -f $rd.GetValue(0), $rd.GetValue(1), $rd.GetValue(2), $rd.GetValue(4), $rd.GetValue(3), $rd.GetValue(5))) } } finally { $rd.Close() }
                if ($parts.Count -gt 0) { $item = " Lines: " + ($parts -join '; ') }
            }
            Write-Warning ("Pay check {0} -- {1}: {2}. Workbook {3}, journal {4}, difference {5}.{6}" -f $ps,
                $(if ($r.DriverName) { $r.DriverName } else { "{0} {1}" -f $r.EmpCode, $r.EmployeeName }), $r.Status,
                (Format-Money $r.WorkbookTotal), (Format-Money $r.JournalTotal), (Format-Money $r.Difference), $item)
        }
    }
}

function Save-WorkbookFiles {
    # 2026-12-25: a copy of each loaded workbook goes in dbo.DriverPayFile (script 06), so the Intranet can open it. Covers every
    # workbook in DriverPaySettlement with no copy yet that is still in Processed\, older ones too. A problem here never fails the import.
    # 2026-12-27: the Paymate journal PDFs (PayrollJournal.SourceFile) are stored the same way.
    param($Connection, [string]$Folder)
    try {
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT CASE WHEN OBJECT_ID('dbo.DriverPayFile') IS NULL THEN 0 ELSE 1 END;"
        if ([int]$cmd.ExecuteScalar() -eq 0) { Write-Log "Workbook copies: dbo.DriverPayFile is not there (run script 06); skipped."; return }
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT s.SourceFile FROM (SELECT SourceFile FROM dbo.DriverPaySettlement UNION SELECT SourceFile FROM dbo.PayrollJournal WHERE SourceFile LIKE '%.pdf') s WHERE s.SourceFile IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.DriverPayFile f WHERE f.FileName = s.SourceFile);"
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
            $cmd.CommandText = "INSERT INTO dbo.DriverPayFile (FileName, SizeBytes, Sha256, Data) VALUES (@F, @S, @H, @D);"
            Add-SqlParam $cmd "@F" ([System.Data.SqlDbType]::VarChar) $n 260
            Add-SqlParam $cmd "@S" ([System.Data.SqlDbType]::Int) $bytes.Length
            Add-SqlParam $cmd "@H" ([System.Data.SqlDbType]::Char) $hash 64
            Add-SqlParam $cmd "@D" ([System.Data.SqlDbType]::VarBinary) $bytes
            [void]$cmd.ExecuteNonQuery()
            $stored++
        }
        catch { Write-Warning ("Workbook copy of {0} was not stored: {1}" -f $n, $_.Exception.Message) }
    }
    Write-Log ("Workbook and PDF copies: {0} stored for the Intranet, {1} not in {2}." -f $stored, $missing, $Folder)
}

function Get-FileKind {
    # DRI / WEST / JOURNAL from the contents; throws when it can't tell.
    param([string]$Path, [ref]$Sheets)
    $ext = [IO.Path]::GetExtension($Path).ToLowerInvariant()
    if ($ext -eq '.pdf' -or $ext -eq '.txt') { return 'JOURNAL' }
    if ($ext -eq '.xls') { throw "this is an old-format .xls workbook, which the import can't read. Open it in Excel, Save As .xlsx, and drop the .xlsx." }
    $sh = Get-WorkbookSheets -Path $Path
    $Sheets.Value = $sh
    if ((Get-SheetByName $sh 'Dr Summary') -and (Get-SheetByName $sh 'Drivers')) { return 'DRI' }
    if ((Get-SheetByName $sh 'wk1') -and (Get-SheetByName $sh 'summary')) { return 'WEST' }
    throw ("not a driver pay workbook (sheets: {0}). Expected 'Drivers' + 'Dr Summary' (DRI) or 'wk1' + 'wk2' + 'summary' (WEST)." -f (($sh | ForEach-Object { $_.Name }) -join ', '))
}

function Import-DriverPayFile {
    param([string]$FilePath, $Connection, [string]$StoredName)
    $fileName = $(if ($StoredName) { $StoredName } else { [IO.Path]::GetFileName($FilePath) })
    $status = "Success"; $errorMessage = $null; $kind = $null; $period = $null
    $loaded = 0; $dupes = 0; $amount = [decimal]0; $read = 0; $startTime = Get-Date
    $warnBefore = Get-ImportWarningCount; $script:JournalText = $null
    try {
        $script:UncalcHits.Clear()
        $sheets = $null
        $kind = Get-FileKind -Path $FilePath -Sheets ([ref]$sheets)
        switch ($kind) {
            'JOURNAL' {
                $script:JournalText = Get-JournalLines $FilePath
                $j = Read-Journal -Lines $script:JournalText -FileName $fileName
                if ((Get-ImportWarningCount) -eq $warnBefore) { $script:JournalText = $null }   # read cleanly: no need to keep the text
                $period = $j.PeriodEnd; $read = $j.Employees.Count
                $depts = ($j.Employees | Group-Object { $_.Header.Dept } | ForEach-Object { "{0} {1}" -f $_.Name, $_.Count }) -join ', '
                Write-Log ("  Journal: pay period {0} ({1} to {2}), paid {3}: {4} employee(s) ({5})." -f $j.PayPeriodNo, $j.PeriodStart.ToString('yyyy-MM-dd'), $j.PeriodEnd.ToString('yyyy-MM-dd'),
                    $(if ($j.PaymentDate) { $j.PaymentDate.ToString('yyyy-MM-dd') } else { '?' }), $j.Employees.Count, $depts)
                $r = Save-Journal -Connection $Connection -J $j -FileName $fileName
                $loaded = $r.Loaded; $dupes = $r.Duplicates; $amount = $r.Net
            }
            default {
                $wb = $(if ($kind -eq 'DRI') { Read-DriWorkbook -Sheets $sheets -FileName $fileName } else { Read-WestWorkbook -Sheets $sheets -FileName $fileName })
                if ($script:UncalcHits.Count -gt 0) {
                    throw ("{0} formula cell(s) used by the import have no saved value (e.g. {1}). Open the workbook in Excel, save it, and drop it again." -f $script:UncalcHits.Count, (($script:UncalcHits | Select-Object -First 3) -join ', '))
                }
                $period = $wb.PeriodEnd; $read = $wb.Drivers.Count
                $t = [decimal]0; foreach ($d in $wb.Drivers) { $t += (Nz $d.Settlement.TotalPay) }
                Write-Log ("  {0} workbook: pay period ending {1}, {2} driver(s), total pay {3}." -f $kind, $wb.PeriodEnd.ToString('yyyy-MM-dd'), $wb.Drivers.Count, (Format-Money $t))
                $r = Save-Workbook -Connection $Connection -Wb $wb -FileName $fileName
                $loaded = $r.Loaded; $dupes = $r.Duplicates; $amount = $r.Total
            }
        }
        if ($loaded -eq 0 -and $dupes -gt 0) { $status = "Duplicate" }
    }
    catch {
        $status = "Failed"
        $lineInfo = if ($_.InvocationInfo -and $_.InvocationInfo.ScriptLineNumber) { " [line $($_.InvocationInfo.ScriptLineNumber): $($_.InvocationInfo.Line.Trim())]" } else { "" }
        $errorMessage = "$($_.Exception.Message)$lineInfo"
    }
    # A journal that failed or warned: keep the extracted text in Failed\ for checking the layout
    if ($script:JournalText -and ($status -eq 'Failed' -or (Get-ImportWarningCount) -gt $warnBefore)) {
        try {
            $txtPath = Join-Path $ErrorPath ([IO.Path]::GetFileNameWithoutExtension($fileName) + '.txt')
            Set-Content -Path $txtPath -Value $script:JournalText -Encoding UTF8
            Write-Log ("  Extracted journal text saved to {0}" -f $txtPath)
        } catch { }
    }
    return [PSCustomObject]@{ FileName = $fileName; Kind = $kind; Period = $period; Status = $status; Loaded = $loaded; Duplicates = $dupes; Amount = $amount; ErrorMessage = $errorMessage
                             Read = $read; StartTime = $startTime }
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

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);MultipleActiveResultSets=True;"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()
    Write-Log ("Connected to {0}/{1} as {2}." -f $SqlServer, $Database, $credential.UserName)
    Get-CodeMapFromDb -Connection $connection

    $files = @(if (Test-Path $InputPath -PathType Leaf) { Get-Item $InputPath }
               else { Get-ChildItem -Path $InputPath -File | Where-Object { $_.Extension -in @('.xlsx', '.xls', '.pdf', '.txt') -and $_.Name -notlike '~$*' } })
    $files = @($files | Sort-Object LastWriteTime, Name)
    Write-Log ("Files found: {0}" -f $files.Count)

    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null; $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))
        $baseName = [IO.Path]::GetFileNameWithoutExtension($file.Name) -replace '^(\d{8}_\d{6}_)+', ''
        $destName = "{0}_{1}{2}" -f [datetime]::Now.ToString("yyyyMMdd_HHmmss"), $baseName, $file.Extension
        $result = Import-DriverPayFile -FilePath $file.FullName -Connection $connection -StoredName $destName
        $results.Add($result)
        if ($result.Status -ne "Failed") { $lastImported = @{ Name = $result.FileName; LastWriteTime = $file.LastWriteTime } }
        switch ($result.Status) {
            "Failed"    { Write-Log ("  Result: FAILED -- {0} (nothing was saved; file moved to Failed)" -f $result.ErrorMessage) -Level ERROR }
            "Duplicate" { Write-Log ("  Result: Duplicate -- nothing saved ({0} already loaded)." -f $result.Duplicates) }
            default     {
                if ($result.Kind -eq 'JOURNAL') { Write-Log ("  Result: Success. {0} employee(s) loaded, net pay {1}; {2} already loaded." -f $result.Loaded, (Format-Money $result.Amount), $result.Duplicates) }
                else { Write-Log ("  Result: Success. {0} driver(s) loaded, total pay {1}; {2} already loaded." -f $result.Loaded, (Format-Money $result.Amount), $result.Duplicates) }
            }
        }
        $destFolder = if ($result.Status -eq "Failed") { $ErrorPath } else { $ArchivePath }
        try {
            Move-Item -Path $file.FullName -Destination (Join-Path $destFolder $destName) -Force
            Write-Log ("  Moved to {0}" -f (Join-Path $destFolder $destName))
        }
        catch { Write-Warning "Could not move $($file.Name) to $destFolder (is it open?): $($_.Exception.Message)" }
        # one TaskExecutionLog row for this file (Intranet Import Schedule)
        $fileDetail = $(if ($result.Status -eq "Failed") { $result.ErrorMessage }
            else { "{0} {1}: {2} {3} inserted, {4} duplicate" -f $result.Kind, $(if ($result.Period) { ([datetime]$result.Period).ToString("yyyy-MM-dd") } else { "" }),
                $result.Loaded, $(if ($result.Kind -eq "JOURNAL") { "employees" } else { "drivers" }), $result.Duplicates })
        # + its FeedRun row (CooneyImport). Source rows = drivers (workbook) or employees (journal).
        $counts = $null
        if ($result.Status -ne "Failed") {
            $counts = @{ Received = $result.Read; Inserted = $result.Loaded; Updated = 0; Rejected = 0; Duplicate = $result.Duplicates; Skipped = 0 }
        }
        Write-FileLog -File $file -Result $result.Status -Detail $fileDetail -Destination (Join-Path $destFolder $destName) `
            -Counts $counts -StartedAt $result.StartTime
    }

    $okFiles = @($results | Where-Object { $_.Status -ne "Failed" })
    if ($okFiles.Count -gt 0) {
        Update-EmployeeXref -Connection $connection
        Write-PayCheck -Connection $connection -Periods @($okFiles | Where-Object { $_.Period } | ForEach-Object { $_.Period })
    }

    Save-WorkbookFiles -Connection $connection -Folder $ArchivePath

    $ok     = @($results | Where-Object { $_.Status -eq "Success" })
    $dups   = @($results | Where-Object { $_.Status -eq "Duplicate" })
    $failed = @($results | Where-Object { $_.Status -eq "Failed" })
    # --- TaskHeader status, End Task (CooneyImport): FAILED / WARNING / OK from what was logged ---------
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} loaded, {1} duplicate, {2} failed." -f $ok.Count, $dups.Count, $failed.Count })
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
