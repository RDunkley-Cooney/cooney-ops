<#
.SYNOPSIS
    Imports the CBS Owner Operator (broker) pay workbook into
    dbo.BrokerPaySettlement / BrokerPayLine / BrokerPayItem / BrokerPayFuel.

.DESCRIPTION
    Task 23, same conventions as the Fuel and Gate imports: ImportExcel
    (EPPlus) to read the workbook, import_svc for the data load, the shared
    Task tables for logging, files moved to Processed\ or Failed\ with a
    yyyyMMdd_HHmmss_ prefix.

    Source: CBS_Owner_Operator_<Month>_<D>-<YYYY>_ppe.xlsx, one worksheet per
    unit (sheet name = unit number). "Template ..." sheets and sheets with no
    unit / driver are skipped. Payroll saves the workbook as .xlsx (an .xls
    fails with a note to re-save it; EPPlus can't read .xls).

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
                 "FUEL SUMMARY" (litres and price per litre)
      payments   the "Order #" table (Order #, Date/Time, Shipper City,
                 Consignee City, Tractor, Trailer, Gross, Hourly, Bonus,
                 Weekend, Total) down to the first row with no order number.
                 Text typed in an amount cell ("Cancelled Dec 29",
                 "* Tripsheet not submitted") is kept as the line's Note.
      The side notes in columns O onward (union local, repayment schedules)
      are not imported.

    The file FAILS and nothing is saved when: a unit sheet has no pay period
    end date or no payments table, a formula has no saved value, or the
    workbook can't be opened. Everything else loads with a WARNING:
      - payment lines that don't add up to the sheet's totals
      - total earnings - deductions <> net pay; deduction items <> Total
      - a fuel purchase or order date outside the pay period (typo years)
      - unit on the sheet <> sheet name; pay period differs between sheets
        or from the file name
    Duplicate: a unit + pay period already loaded is skipped (WARNING); the
    others in the file still load. A re-dropped file loads nothing.

    *** REQUIRES ***
    - Scripts 01 (tables + grants) and 02 (TaskHeader row 23) on CnySQL1.
    - ImportExcel module (Install-Module ImportExcel -Scope AllUsers).
    - $TaskSqlPassword below set to the real TaskUser password.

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

    [string]$Database = "DBA"
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task logging configuration (shared Task framework). SQL1 = CnySQL1.
# ----------------------------------------------------------------------------

$TaskNumber      = 23
$Description     = "ImportBrokerPay"
$ServerName      = $env:COMPUTERNAME
if (-not $ServerName) { $ServerName = [Environment]::MachineName }
$TaskSqlServer   = "SQL1"
$TaskSqlDatabase = "DBA"
$TaskSqlUser     = "TaskUser"
$TaskSqlPassword = "Password"       # *** REPLACE with the real TaskUser password ***

$MaxDuplicateDetail = 10

$script:TaskSqlEnabled  = $false
$script:TaskConnection  = $null
$script:TaskSqlMessages = New-Object System.Collections.Generic.List[string]
$script:TaskSqlFailures = 0
$script:WarningCount    = 0
$script:ErrorCount      = 0
$IP = $null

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
# Credential handling (DPAPI, same pattern as the other imports) + Task helpers
# ----------------------------------------------------------------------------

function Get-ImportCredential {
    param([string]$Path)

    if (-not (Test-Path $Path)) {
        throw "Credential file not found at $Path. Run the credential-provisioning step for import_svc first (see GPS import DEPLOY_NOTES for the Export-Clixml step)."
    }

    return Import-Clixml -Path $Path
}

# ----------------------------------------------------------------------------
# Task framework helpers -- copied from Import-FuelTaxData.ps1 (same pattern
# as BackupDegama.ps1):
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
        # PRINT output (the RESULT|new|missing line) arrives as info messages.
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
    # three failures in a row it stops trying for the rest of the run (each
    # attempt could otherwise wait on a connection timeout).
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
# parsers, overflow clamps, etc.) goes through Write-Log, so it lands in
# TaskExecutionLog and counts toward the run's WARNING status.
function Write-Warning {
    param([Parameter(Position = 0)][string]$Message)
    Write-Log -Message $Message -Level WARNING
}

function Write-TaskDetail {
    # 'Start Task' (Duration 0) / 'End Task' (Duration hh:mm:ss.cc) in TaskDetails.
    # Deliberately does NOT catch its own failures (same as
    # Import-FuelTaxData.ps1) -- e.g. a missing TaskHeader row for
    # $TaskNumber is a real problem, not something to silently swallow.
    param([string]$Step, [string]$Duration)
    Execute-Sql ("EXEC dbo.InsertTaskDetailRecord {0}, {1}, {2}, {3}, {4}, {5};" -f `
        $TaskNumber, (SqlStr $ServerName), (SqlStr $IP), (SqlStr $Step), (SqlStr $Duration), (SqlStr $Description)) | Out-Null
}

function Set-TaskHeaderStatus {
    # Throws if the TaskHeader row for $TaskNumber is missing (the procedure
    # raises an error) -- the caller decides what to do with that. Also
    # deliberately does NOT catch its own failures.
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
    foreach ($f in @('yyyy-MM-dd', 'yyyy-MM-dd HH:mm', 'M/d/yyyy', 'M/d/yyyy H:mm', 'd-MMM-yy', 'MMM d, yyyy')) {
        if ([datetime]::TryParseExact($t, $f, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) { return $dt }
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
            if ($t -match '(?i)^date$') { $cols.Date = $c }
            elseif ($t -match '(?i)^location$') { $cols.Loc = $c }
            elseif ($t -match '(?i)^yard') { $cols.Yard = $c }
            elseif ($t -match '(?i)^road') { $cols.Road = $c }
        }
        if (-not $cols.Date) { continue }
        $vendorCol = $(if ($cols.Road) { $cols.Road + 1 } else { $null })
        if ($blk.Type -eq 'DEF') { $vendorCol = $null }
        $endRow = $(if ($blk.End -gt 0) { $blk.End - 1 } else { [Math]::Min($hr + 15, $Sheet.MaxRow) })
        for ($r = $hr + 1; $r -le $endRow; $r++) {
            $dt  = Get-CellDate $Sheet $r $cols.Date
            $loc = $(if ($cols.Loc) { Get-CellText $Sheet $r $cols.Loc } else { $null })
            if (-not $dt -and -not $loc) { continue }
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
            $litres = $(if ($blk.Type -eq 'DEF') { [decimal]$(if ($yard) { $yard * 3.785 } else { 0 }) + [decimal]$(if ($road) { $road } else { 0 }) }
                        else { [decimal]$(if ($yard) { $yard } else { 0 }) + [decimal]$(if ($road) { $road } else { 0 }) })
            if ($dt -and ($dt.Date -lt $earliest -or $dt.Date -gt $latest)) {
                Write-Warning ("{0} -- {1} purchase dated {2} ({3}) is outside the pay period ending {4}; stored as typed (a typo year?)." -f $where, $blk.Type, $dt.ToString("yyyy-MM-dd"), $loc, $periodEnd.ToString("yyyy-MM-dd"))
            }
            $fuel.Add([PSCustomObject]@{ FuelType = $blk.Type; PurchaseDate = $(if ($dt) { $dt.Date } else { $null }); Location = $loc
                YardQty = $yard; RoadQty = $road; Litres = (Round2 $litres)
                Vendor = $(if ($vc) { Get-CellText $Sheet $r $vc } else { $null }) })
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
        if (-not $order -and -not $dt -and -not $tractor) {
            # the totals row (amounts, no order / date / tractor) ends the table
            if ($null -ne (Get-CellNumber $Sheet $r $pc.Gross)) { $sheetTotal = Get-CellNumber $Sheet $r $pc.Total; break }
            $blankRun++
            if ($blankRun -ge 5) { break }
            continue
        }
        $blankRun = 0
        $notes = New-Object System.Collections.Generic.List[string]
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
            OrderNumber = $(if ($order -and $order -match '\d') { $order } else { $null })      # "-" = pay with no order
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

    $periods = @($units | ForEach-Object { $_.Settlement.PayPeriodEnd } | Sort-Object -Unique)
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

function Import-BrokerPayFile {
    param([string]$FilePath, $Connection)

    $fileName = [IO.Path]::GetFileName($FilePath)
    $status = "Success"; $errorMessage = $null
    $loaded = 0; $dupes = 0; $linesIn = 0; $netLoaded = [decimal]0

    try {
        if ([IO.Path]::GetExtension($FilePath) -ieq '.xls') {
            throw "this is an old-format .xls workbook, which the import can't read. Open it in Excel, Save As .xlsx, and drop the .xlsx."
        }
        $sheets = Get-WorkbookSheets -Path $FilePath
        $wb = Read-BrokerPayWorkbook -Sheets $sheets -FileName $fileName
        Write-Log ("  " + $wb.Summary)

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
        $dupes = $dupList.Count
        if ($dupes -gt 0) {
            Write-Warning ("{0} -- {1} unit(s) already loaded for this pay period were skipped: {2}." -f $fileName, $dupes, ($dupList -join ', '))
        }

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
                        $cmd = $Connection.CreateCommand(); $cmd.Transaction = $tx
                        $cmd.CommandText = "INSERT INTO $LineTable (SettlementID, PayPeriodEnd, Unit, LineNumber, OrderNumber, OrderDateTime, ShipperCity, ConsigneeCity, Tractor, Trailer, Gross, Hourly, Bonus, Weekend, Total, Note, ImportDateTime) VALUES (@SID, @P, @U, @N, @O, @DT, @SC, @CC, @TR, @TL, @G, @H, @B, @W, @T, @NOTE, @IDT);"
                        Add-SqlParam $cmd "@SID" ([System.Data.SqlDbType]::Int) $sid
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
                        Add-SqlParam $cmd "@IDT" ([System.Data.SqlDbType]::DateTime) $stamp
                        [void]$cmd.ExecuteNonQuery()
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
        if ($loaded -eq 0 -and $dupes -gt 0) { $status = "Duplicate" }
    }
    catch {
        $status = "Failed"
        $lineInfo = if ($_.InvocationInfo -and $_.InvocationInfo.ScriptLineNumber) {
            " [line $($_.InvocationInfo.ScriptLineNumber): $($_.InvocationInfo.Line.Trim())]"
        } else { "" }
        $errorMessage = "$($_.Exception.Message)$lineInfo"
    }

    return [PSCustomObject]@{
        FileName = $fileName; Status = $status; UnitsLoaded = $loaded; UnitsDuplicate = $dupes
        LinesInserted = $linesIn; NetPay = $netLoaded; ErrorMessage = $errorMessage
    }
}

# ----------------------------------------------------------------------------
# Main -- skipped when the script is dot-sourced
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
    Write-Log ("Files found: {0}" -f $files.Count)

    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null
    $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))
        $result = Import-BrokerPayFile -FilePath $file.FullName -Connection $connection
        $results.Add($result)
        if ($result.Status -ne "Failed") { $lastImported = @{ Name = $file.Name; LastWriteTime = $file.LastWriteTime } }

        switch ($result.Status) {
            "Failed"    { Write-Log ("  Result: FAILED -- {0} (nothing was saved; file moved to Failed)" -f $result.ErrorMessage) -Level ERROR }
            "Duplicate" { Write-Log ("  Result: Duplicate -- every unit was already loaded; nothing saved.") }
            default     { Write-Log ("  Result: Success. {0} unit(s) loaded, {1} payment line(s), net pay {2}; {3} already loaded." -f $result.UnitsLoaded, $result.LinesInserted, (Format-Money $result.NetPay), $result.UnitsDuplicate) }
        }

        $destFolder = if ($result.Status -eq "Failed") { $ErrorPath } else { $ArchivePath }
        $baseName = [IO.Path]::GetFileNameWithoutExtension($file.Name) -replace '^(\d{8}_\d{6}_)+', ''
        $destName = "{0}_{1}{2}" -f [datetime]::Now.ToString("yyyyMMdd_HHmmss"), $baseName, $file.Extension
        try {
            Move-Item -Path $file.FullName -Destination (Join-Path $destFolder $destName) -Force
            Write-Log ("  Moved to {0}" -f (Join-Path $destFolder $destName))
        }
        catch { Write-Warning "Could not move $($file.Name) to $destFolder (is it open in Excel?): $($_.Exception.Message)" }
    }

    $ok     = @($results | Where-Object { $_.Status -eq "Success" })
    $dups   = @($results | Where-Object { $_.Status -eq "Duplicate" })
    $failed = @($results | Where-Object { $_.Status -eq "Failed" })
    $units = 0; $lines = 0
    foreach ($r in $results) { $units += [int]$r.UnitsLoaded; $lines += [int]$r.LinesInserted }
    Write-Log ("Imports: {0} file(s), {1} loaded, {2} duplicate, {3} failed. Units loaded: {4}, payment lines: {5}." -f $results.Count, $ok.Count, $dups.Count, $failed.Count, $units, $lines)

    $status = $(if ($failed.Count -gt 0 -or $script:ErrorCount -gt 0) { "FAILED" } elseif ($script:WarningCount -gt 0) { "WARNING" } else { "OK" })
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} loaded, {1} duplicate, {2} failed. Units: {3}, payment lines: {4}." -f $ok.Count, $dups.Count, $failed.Count, $units, $lines })
    if ($script:WarningCount -gt 0) { $message += " $($script:WarningCount) warning(s), see TaskExecutionLog." }

    Set-TaskHeaderStatus -Status $status -Message $message `
        -FileName $(if ($lastImported) { $lastImported.Name } else { $null }) `
        -FileDate $(if ($lastImported) { $lastImported.LastWriteTime } else { $null }) `
        -FileCount $results.Count -RunStamp $RunStamp
    $statusRecorded = $true
    Write-Log ("Status: {0} -- {1}" -f $status, $message) -Level $(if ($status -eq "FAILED") { "ERROR" } elseif ($status -eq "WARNING") { "WARNING" } else { "INFO" })

    $duration = Format-Duration ((Get-Date) - $RunStart)
    Write-TaskDetail -Step "End Task" -Duration $duration
    Write-Log ("===== {0} finished in {1} =====" -f $Description, $duration)
    $exitCode = $(if ($status -eq "OK") { 0 } else { 1 })
}
catch {
    Write-Log ("TASK FAILED: {0}" -f $_.Exception.Message) -Level ERROR
    if (-not $statusRecorded) {
        try { Set-TaskHeaderStatus -Status "FAILED" -Message ("TASK FAILED: " + $_.Exception.Message) -FileName $null -FileDate $null -FileCount 0 -RunStamp $RunStamp }
        catch { Write-Log ("Could not record FAILED in TaskHeader: {0}" -f $_.Exception.Message) -Level ERROR }
    }
    $exitCode = 1
}
finally {
    if ($connection) { try { $connection.Close() } catch { } }
    if ($script:TaskConnection) { try { $script:TaskConnection.Close() } catch { } }
}

exit $exitCode
