<#
.SYNOPSIS
    Imports driver service (contract driver) invoice PDFs into
    dbo.ServiceDriverInvoice / dbo.ServiceDriverShift.

.DESCRIPTION
    Task 21, same conventions as the Gate and Fuel imports: import_svc for
    the data load, files moved to Processed\ or Failed\ with a
    yyyyMMdd_HHmmss_ prefix. Logging (2026-12-02) through the shared import
    module C:\Imports\Lib\CooneyImport.psm1: Task status, the per-file log and
    one FeedRun row per PDF (shift lines read / inserted / duplicate,
    SHA-256). TaskUser comes from the DPAPI file -TaskCredentialPath.

    Source: the invoice PDF (made in Excel), first seen as Under The Leaf
    Transport Business Solutions invoice AR110. The PDF's text is read with
    pdftotext.exe (Poppler, -layout) and parsed line by line:
      - vendor        first line, the text before "INVOICE"; mapped to a short
                      code by $VendorMap (unknown vendor -> the printed name,
                      upper case, with a warning)
      - invoice # / date   the line under "INVOICE #   DATE"
      - due / terms        the line under "Due   TERMS" (last date + text)
      - bill to            must mention Cooney, else the file fails
      - shift lines   [date] driver start end hours, e.g.
                        2026-08-24  Qasim  2:00:00 AM  2:45:00 PM  12:45:00
                        10-19-2026  Qasim  4:45:00 AM  4:45:00 PM  12:00:00
                      a line without a date belongs to the date above it.
                      Rows of 0:00:00 only (blank template rows) are ignored.
      - Bonus: $600.00, Total Hours, Total Amount, HST, TOTAL
    Dates: yyyy-MM-dd, M/d/yyyy, yyyy/MM/dd, and (2026-11-10, AR114) M-d-yyyy
    with dashes (10-19-2026 = Oct 19; read as month-day like the slash dates,
    day-month only when the first number is over 12).
    One invoice header + one row per shift, loaded in ONE transaction.

    Checks (the file FAILS and nothing is saved):
      - no invoice number or a date that can't be read, bill-to not Cooney,
        no shift lines, no "Total Hours" line
      - a line with two AM/PM times that could not be read as a shift
    Checks that only WARN (the invoice is still loaded):
      - shift lines don't add up to Total Hours. The difference is stored as
        AdjustmentHours, with the note lines (missing hours from an earlier
        invoice etc.) in Notes
      - a line's hours differ from end - start
      - HST is not 13% of Total Amount; TOTAL is not Amount + HST (or + bonus
        when the bonus is added after HST, as on AR067)
      - a work date after the invoice date, or out of order (AR097 typo)
      - the invoice number in the file name differs from the printed one
      - the same driver twice on the same day
      - drivers not yet in dbo.ServiceDriverMap (added with blank IDs) or
        still without a TMW / PeopleNet ID
    Notes: any other line between the table and Total Hours. Dollar amounts
    on them (hotel, meals, training, orientation) are OtherCharges.
    Invoice numbers are normalized: AR97 = AR097.
    Duplicate: an invoice already loaded (same vendor + invoice number) is
    skipped with a warning and moved to Processed\.

    Times are local. A shift whose end is not after its start ends the next
    day (Overnight = 1). HourlyRate = (Total Amount - OtherCharges - bonus
    when it is inside Total Amount) / Total Hours.

    *** REQUIRES ***
    - Scripts 01 (tables + grants), 01a (2026-10-16 columns) and 02
      (TaskHeader row 21) run on CnySQL1.
    - pdftotext.exe from Poppler for Windows at -PdfToTextPath (free:
      https://github.com/oschwartz10612/poppler-windows/releases). NOT the
      Xpdf build: its -layout output splits the invoice lines differently
      and the file fails on the hours check (seen 2026-10-16).
    - C:\Imports\Lib\CooneyImport.psm1 and C:\Imports\taskcred.xml (shared
      module and TaskUser credential; no password in this script).

.PARAMETER InputPath
    A single PDF, or a folder whose *.pdf files are imported (root only).
.PARAMETER ArchivePath
    Where imported (and duplicate) files are moved.
.PARAMETER ErrorPath
    Where files that fail are moved.
.PARAMETER ConfigPath
    DPAPI credential file for import_svc.
.PARAMETER SqlServer
    SQL Server holding the tables. Defaults to CnySQL1.
.PARAMETER Database
    Database holding the tables. Defaults to DBA.
.PARAMETER PdfToTextPath
    Full path to pdftotext.exe.

.EXAMPLE
    .\Import-ServiceDriverInvoice.ps1
.EXAMPLE
    .\Import-ServiceDriverInvoice.ps1 -InputPath "C:\Imports\ServiceDrivers\Invoice._AR110.pdf"
#>

[CmdletBinding()]
param(
    [string]$InputPath = "C:\Imports\ServiceDrivers",

    [string]$ArchivePath = "C:\Imports\ServiceDrivers\Processed",

    [string]$ErrorPath = "C:\Imports\ServiceDrivers\Failed",

    [string]$ConfigPath = "C:\Imports\sqlcred.xml",

    [string]$SqlServer = "CnySQL1",

    [string]$Database = "DBA",

    [string]$PdfToTextPath = "C:\Tools\poppler\Library\bin\pdftotext.exe",

    [string]$LibPath = "C:\Imports\Lib\CooneyImport.psm1",       # shared import framework

    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"        # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task 21 (logging through CooneyImport). The data load itself uses import_svc (-ConfigPath) against -SqlServer.
# ----------------------------------------------------------------------------

$TaskNumber  = 21
$Description = "ImportServiceDrivers"

$Invariant = [System.Globalization.CultureInfo]::InvariantCulture

# ----------------------------------------------------------------------------
# Setup
# ----------------------------------------------------------------------------

$InvoiceTable = "dbo.ServiceDriverInvoice"
$ShiftTable   = "dbo.ServiceDriverShift"
$MapTable     = "dbo.ServiceDriverMap"

# Printed vendor name (matched as "contains", case-insensitive) -> Vendor code
# stored in the tables and used in ServiceDriverMap. Add new services here.
$VendorMap = [ordered]@{
    "UNDER THE LEAF" = "UNDER THE LEAF"
}

# HST rate expected on the invoice (warning only when it differs).
$HstRate = 0.13

# Line hours may differ from end - start by this much (minutes) without a warning.
$HoursToleranceMinutes = 1

# Column limits, matching script 01.
$MaxLen = @{ Vendor = 50; VendorName = 100; InvoiceNumber = 20; Terms = 50; DriverName = 50; SourceFile = 260; Notes = 1000 }

# ----------------------------------------------------------------------------
# Shared import framework (2026-12-02): logging, Task status, file moves, the per-file log and FeedRun counts live
# in C:\Imports\Lib\CooneyImport.psm1 (-LibPath). See that file's header. Until Start-ImportTask runs (e.g. when
# this script is dot-sourced to test the reader), Write-Log only writes to the console.
# ----------------------------------------------------------------------------

if (-not (Test-Path -LiteralPath $LibPath)) { throw "Shared import module not found at $LibPath (copy imports\lib\CooneyImport.psm1 there)." }
Import-Module $LibPath -Force -DisableNameChecking
Initialize-ImportTask -TaskNumber $TaskNumber -Description $Description -TaskCredentialPath $TaskCredentialPath

# ----------------------------------------------------------------------------
# Value conversion helpers
# ----------------------------------------------------------------------------

# Month-day first for the dash dates, like the slash dates (10-19-2026 = Oct 19);
# day-month (19-10-2026) only when the first number can't be a month.
$DateFormats = [string[]]@('yyyy-MM-dd', 'yyyy-M-d', 'M/d/yyyy', 'MM/dd/yyyy', 'yyyy/MM/dd', 'M-d-yyyy', 'MM-dd-yyyy', 'd-M-yyyy')
$DatePattern = '\d{4}-\d{1,2}-\d{1,2}|\d{1,2}/\d{1,2}/\d{4}|\d{4}/\d{1,2}/\d{1,2}|\d{1,2}-\d{1,2}-\d{4}'
$TimeFormats = [string[]]@('h:mm:ss tt', 'hh:mm:ss tt', 'h:mm tt', 'hh:mm tt')
# Header dates can also be written out: "18th March,26", "March 18, 2026" (AR097).
$MonthPattern = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\.?'
$HeaderDatePattern = $DatePattern + '|\d{1,2}(?:st|nd|rd|th)?\s+' + $MonthPattern + ',?\s*\d{2,4}|' + $MonthPattern + '\s+\d{1,2}(?:st|nd|rd|th)?,?\s*\d{2,4}'
$TimePattern = '\d{1,2}:\d{2}(?::\d{2})?\s*[AaPp][Mm]'
$HoursPattern = '\d{1,3}:\d{2}(?::\d{2})?'

function ConvertTo-DateValue {
    # Invoice date text -> [datetime] (date only), or $null.
    param([string]$Text)
    if ([string]::IsNullOrWhiteSpace($Text)) { return $null }
    $d = [datetime]::MinValue
    # one format at a time, in order, so month-day wins over day-month
    foreach ($f in $DateFormats) {
        if ([datetime]::TryParseExact($Text.Trim(), $f, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) {
            return $d.Date
        }
    }
    # Written-out dates: "18th March,26", "March 18, 2026", "18 Mar 2026"
    $day = $null; $mon = $null; $yr = $null
    if ($Text -match '^\s*(?<d>\d{1,2})(?:st|nd|rd|th)?\s+(?<m>[A-Za-z]+)\.?,?\s*(?<y>\d{2,4})\s*$') { $day = $Matches['d']; $mon = $Matches['m']; $yr = $Matches['y'] }
    elseif ($Text -match '^\s*(?<m>[A-Za-z]+)\.?\s+(?<d>\d{1,2})(?:st|nd|rd|th)?,?\s*(?<y>\d{2,4})\s*$') { $day = $Matches['d']; $mon = $Matches['m']; $yr = $Matches['y'] }
    if ($day) {
        $m3 = $mon.Substring(0, [Math]::Min(3, $mon.Length))
        $y = [int]$yr; if ($y -lt 100) { $y += 2000 }
        if ([datetime]::TryParseExact(("{0} {1} {2}" -f [int]$day, $m3, $y), 'd MMM yyyy', $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) {
            return $d.Date
        }
    }
    return $null
}

function ConvertTo-InvoiceNumber {
    # "AR97" / "ar097" / "AR-097" -> "AR097": letters + number padded to 3 digits,
    # so the same invoice is matched however it is written.
    param([string]$Text)
    $t = ([string]$Text).Trim().ToUpperInvariant()
    if ($t -match '^(?<p>[A-Z]+)-?0*(?<n>\d+)$') { return ("{0}{1}" -f $Matches['p'], $Matches['n'].PadLeft(3, '0')) }
    return $t
}

function ConvertTo-TimeOfDay {
    # "2:00:00 AM" / "2:00AM" -> [TimeSpan], or $null.
    param([string]$Text)
    if ([string]::IsNullOrWhiteSpace($Text)) { return $null }
    $t = ($Text.Trim() -replace '(\d)\s*([AaPp][Mm])$', '$1 $2').ToUpperInvariant()
    $d = [datetime]::MinValue
    if ([datetime]::TryParseExact($t, $TimeFormats, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) {
        return $d.TimeOfDay
    }
    return $null
}

function ConvertTo-HoursValue {
    # "12:45:00" / "461:30:00" / "7:45" -> decimal hours (12.75), or $null.
    param([string]$Text)
    if ($Text -notmatch '^\s*(\d+):(\d{2})(?::(\d{2}))?\s*$') { return $null }
    $h = [decimal]$Matches[1]
    $m = [decimal]$Matches[2]
    $s = if ($Matches[3]) { [decimal]$Matches[3] } else { [decimal]0 }
    return [Math]::Round($h + $m / 60 + $s / 3600, 2)
}

function ConvertTo-MoneyValue {
    # "$19,060.00" -> 19060.00, or $null.
    param([string]$Text)
    if ([string]::IsNullOrWhiteSpace($Text)) { return $null }
    $clean = $Text -replace '[\$,\s]', ''
    $v = [decimal]0
    if ([decimal]::TryParse($clean, [System.Globalization.NumberStyles]::Number, $Invariant, [ref]$v)) { return $v }
    return $null
}

function Format-Hours {
    # 461.5 -> "461:30"
    param([decimal]$Hours)
    $totalMin = [int][Math]::Round($Hours * 60)
    return "{0}:{1:00}" -f [Math]::Floor($totalMin / 60), ($totalMin % 60)
}

function Get-VendorCode {
    param([string]$PrintedName)
    $upper = ([string]$PrintedName).ToUpperInvariant()
    foreach ($key in $VendorMap.Keys) {
        if ($upper.Contains($key)) { return $VendorMap[$key] }
    }
    return $null
}

# ----------------------------------------------------------------------------
# PDF text
# ----------------------------------------------------------------------------

function Get-PdfLines {
    # Runs pdftotext -layout and returns the text as lines (page breaks removed).
    param([string]$PdfPath)

    $tmp = [IO.Path]::Combine([IO.Path]::GetTempPath(), ("sdinv_{0}.txt" -f [guid]::NewGuid().ToString("N")))
    try {
        # A native exe writing to stderr would throw under "Stop" -- switch to
        # Continue around the call and check the exit code instead.
        $prev = $ErrorActionPreference
        $ErrorActionPreference = "Continue"
        try {
            $out = & $PdfToTextPath -layout -enc UTF-8 -q $PdfPath $tmp 2>&1
            $code = $LASTEXITCODE
        }
        finally {
            $ErrorActionPreference = $prev
        }
        if ($code -ne 0 -or -not (Test-Path $tmp)) {
            throw ("pdftotext could not read the PDF (exit code {0}){1}" -f $code, $(if ($out) { ": " + (($out | ForEach-Object { [string]$_ }) -join ' ') } else { "" }))
        }
        $text = [IO.File]::ReadAllText($tmp, [Text.Encoding]::UTF8)
    }
    finally {
        if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue }
    }
    $text = $text.Replace("`f", "`n").Replace("`r", "")
    return @($text -split "`n")
}

# ----------------------------------------------------------------------------
# Invoice reader -- no database access. Returns the header, the shifts and
# a summary line; throws (with every reason) when the file must fail.
# ----------------------------------------------------------------------------

function Read-ServiceInvoice {
    param([string[]]$Lines, [string]$FileName)

    $problems = New-Object System.Collections.Generic.List[string]
    $nonBlank = @($Lines | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
    if ($nonBlank.Count -eq 0) { throw "The PDF has no text (a scanned image?). Nothing to read." }

    # --- Vendor: first line, text before "INVOICE"
    $first = $nonBlank[0]
    $vendorName = ($first -replace '\s+INVOICE\s*$', '').Trim() -replace '\s{2,}', ' '
    $vendor = Get-VendorCode $vendorName
    if (-not $vendor) {
        $vendor = $vendorName.ToUpperInvariant()
        Write-Warning ("{0} -- vendor '{1}' is not in `$VendorMap; stored as '{2}'. Add it to `$VendorMap at the top of the script." -f $FileName, $vendorName, $vendor)
    }

    # --- Invoice # and date: the line(s) under "INVOICE #"; due / terms under "Due  TERMS"
    $invoiceNumber = $null; $invoiceDate = $null; $invoiceDateText = $null
    $dueDate = $null; $terms = $null
    for ($i = 0; $i -lt $Lines.Count; $i++) {
        if (-not $invoiceNumber -and $Lines[$i] -match 'INVOICE\s*#') {
            for ($j = $i + 1; $j -lt [Math]::Min($i + 4, $Lines.Count); $j++) {
                if ($Lines[$j] -match ('(?:^|\s)(?<num>[A-Za-z]{1,5}-?\d+[A-Za-z0-9\-]*)\s+(?<date>' + $HeaderDatePattern + ')\s*$')) {
                    $invoiceNumber = ConvertTo-InvoiceNumber $Matches['num']
                    $invoiceDateText = $Matches['date']
                    $invoiceDate = ConvertTo-DateValue $invoiceDateText
                    break
                }
            }
        }
        if (-not $dueDate -and $Lines[$i] -match '\bDue\b.*\bTERMS\b') {
            for ($j = $i + 1; $j -lt [Math]::Min($i + 4, $Lines.Count); $j++) {
                if ($Lines[$j] -match ('(?<due>' + $HeaderDatePattern + ')\s+(?<terms>\S.*?)\s*$')) {
                    $dueDate = ConvertTo-DateValue $Matches['due']
                    $terms = $Matches['terms'] -replace '\s{2,}', ' '
                    break
                }
            }
        }
    }
    if (-not $invoiceNumber) { $problems.Add("no invoice number found under 'INVOICE #'") }
    elseif (-not $invoiceDate) { $problems.Add(("invoice date '{0}' could not be read" -f $invoiceDateText)) }

    # The invoice number in the file name should match the one printed on it.
    # (last match in the name, so a timestamp or other prefix is ignored)
    $nameMatches = [regex]::Matches([IO.Path]::GetFileNameWithoutExtension($FileName), '(?i)(?<![A-Za-z0-9])(?<fn>[A-Za-z]{2,5}-?\d{2,})(?![0-9])')
    if ($invoiceNumber -and $nameMatches.Count -gt 0) {
        $fromName = ConvertTo-InvoiceNumber $nameMatches[$nameMatches.Count - 1].Groups['fn'].Value
        if ($fromName -ne $invoiceNumber) {
            Write-Warning ("{0} -- the file name says {1} but the invoice printed in it is {2} (stored as {2})." -f $FileName, $fromName, $invoiceNumber)
        }
    }

    # --- Layout markers
    $billToStart = -1; $tableStart = -1; $totalsStart = -1
    for ($i = 0; $i -lt $Lines.Count; $i++) {
        if ($billToStart -lt 0 -and $Lines[$i] -match '\bBILL\s+TO\b') { $billToStart = $i }
        if ($tableStart -lt 0 -and $Lines[$i] -match '\bDate\b.*\bDrivers?\b.*\bStart\b.*\bEnd\b.*\bHours\b') { $tableStart = $i }
        if ($totalsStart -lt 0 -and $Lines[$i] -match '(?i)\bTotal\s+Hours\b') { $totalsStart = $i }
    }
    if ($billToStart -lt 0) {
        $problems.Add("no 'BILL TO' block")
    }
    else {
        $billEnd = if ($tableStart -gt $billToStart) { $tableStart } else { [Math]::Min($billToStart + 8, $Lines.Count) }
        $billText = ($Lines[$billToStart..($billEnd - 1)] -join ' ')
        if ($billText -notmatch 'COONEY') { $problems.Add("the invoice is not billed to Cooney") }
    }

    # --- Shift lines and notes (everything else between the table header and Total Hours)
    $shiftRegex = '^\s*(?:(?<date>' + $DatePattern + ')\s+)?(?<name>[A-Za-z][A-Za-z.''/\- ]*?)\s+(?<start>' + $TimePattern + ')\s+(?<end>' + $TimePattern + ')\s+(?<hours>' + $HoursPattern + ')\s*$'
    $bonusRegex = '(?i)\bBonus\s*:?\s*\$?\s*(?<amt>[\d,]+(?:\.\d{1,2})?)'
    $shifts = New-Object System.Collections.Generic.List[object]
    $notes  = New-Object System.Collections.Generic.List[string]
    $otherCharges = [decimal]0
    $bonus = [decimal]0
    $currentDate = $null; $previousDate = $null
    $seen = New-Object 'System.Collections.Generic.HashSet[string]'
    $from = if ($tableStart -ge 0) { $tableStart + 1 } else { 0 }
    $to   = if ($totalsStart -ge 0) { $totalsStart } else { $Lines.Count }
    for ($i = $from; $i -lt $to; $i++) {
        $line = $Lines[$i]
        if ([string]::IsNullOrWhiteSpace($line)) { continue }
        if ($line -match ('^\s*(' + $HoursPattern + ')\s*$') -and (ConvertTo-HoursValue $Matches[1]) -eq 0) { continue }   # 0:00:00 filler
        if ($line -match ('^\s*(' + $DatePattern + ')\s*$')) { $currentDate = ConvertTo-DateValue $Matches[1]; continue }

        if ($line -match $bonusRegex) {
            $bonus += (ConvertTo-MoneyValue $Matches['amt'])
            continue
        }

        if ($line -match $shiftRegex) {
            if ($Matches['date']) { $currentDate = ConvertTo-DateValue $Matches['date'] }
            $name  = ($Matches['name'].Trim() -replace '\s{2,}', ' ').ToUpperInvariant()
            $start = ConvertTo-TimeOfDay $Matches['start']
            $end   = ConvertTo-TimeOfDay $Matches['end']
            $hours = ConvertTo-HoursValue $Matches['hours']
            if (-not $currentDate) { $problems.Add(("line {0} has no work date above it: '{1}'" -f ($i + 1), $line.Trim())); continue }
            if ($null -eq $start -or $null -eq $end -or $null -eq $hours) { $problems.Add(("line {0} could not be read: '{1}'" -f ($i + 1), $line.Trim())); continue }
            if ($name.Length -gt $MaxLen.DriverName) { $problems.Add(("line {0}: driver name longer than {1} characters: '{2}'" -f ($i + 1), $MaxLen.DriverName, $name)); continue }

            $dateText = $currentDate.ToString("yyyy-MM-dd")
            if ($previousDate -and $currentDate -lt $previousDate -and $Matches['date']) {
                Write-Warning ("{0} -- work date {1} is listed after {2} (out of order; a typo?)." -f $FileName, $dateText, $previousDate.ToString("yyyy-MM-dd"))
            }
            if ($invoiceDate -and $currentDate -gt $invoiceDate -and $Matches['date']) {
                Write-Warning ("{0} -- work date {1} is after the invoice date {2} (a typo?)." -f $FileName, $dateText, $invoiceDate.ToString("yyyy-MM-dd"))
            }
            if ($Matches['date']) { $previousDate = $currentDate }

            $shiftStart = $currentDate.Add($start)
            $shiftEnd   = $currentDate.Add($end)
            $overnight  = $false
            if ($shiftEnd -le $shiftStart) { $shiftEnd = $shiftEnd.AddDays(1); $overnight = $true }
            $calc = [Math]::Round([decimal](($shiftEnd - $shiftStart).TotalMinutes) / 60, 2)
            if ([Math]::Abs(($calc - $hours) * 60) -gt $HoursToleranceMinutes) {
                Write-Warning ("{0} -- {1} {2}: invoiced {3} but {4} to {5} is {6}." -f $FileName, $dateText, $name, (Format-Hours $hours), $shiftStart.ToString("HH:mm"), $shiftEnd.ToString("HH:mm"), (Format-Hours $calc))
            }
            if (-not $seen.Add($dateText + "|" + $name)) {
                Write-Warning ("{0} -- {1} is on {2} more than once (both shifts loaded)." -f $FileName, $name, $dateText)
            }

            $shifts.Add([PSCustomObject]@{
                LineNumber      = $shifts.Count + 1
                WorkDate        = $currentDate
                DriverName      = $name
                ShiftStart      = $shiftStart
                ShiftEnd        = $shiftEnd
                Overnight       = $overnight
                Hours           = $hours
                HoursCalculated = $calc
            })
            continue
        }

        # A line with two clock times that is not a shift would be silently lost.
        if (([regex]::Matches($line, $TimePattern)).Count -ge 2) {
            $problems.Add(("line {0} looks like a shift but could not be read: '{1}'" -f ($i + 1), $line.Trim()))
            continue
        }

        # Anything else is a note: missing / carried-over hours, expenses,
        # training or orientation charges. Dollar amounts on these lines are
        # Other Charges (part of Total Amount, not hours).
        $text = ($line.Trim() -replace '\s{2,}', '  ')
        $notes.Add($text)
        foreach ($m in [regex]::Matches($line, '\$\s*(?<amt>[\d,]+(?:\.\d{1,2})?)')) { $otherCharges += (ConvertTo-MoneyValue $m.Groups['amt'].Value) }
    }
    if ($shifts.Count -eq 0) { $problems.Add("no shift lines found") }

    # --- Totals (the bonus can also sit below the table, e.g. "Bonus: $600.00")
    $totalHours = $null; $amount = $null; $hst = $null; $total = $null
    for ($i = [Math]::Max($to, 0); $i -lt $Lines.Count; $i++) {
        if ($Lines[$i] -match $bonusRegex -and $Lines[$i] -notmatch '(?i)Total') { $bonus += (ConvertTo-MoneyValue $Matches['amt']) }
    }
    if ($totalsStart -lt 0) {
        # bonus line above the table header in an odd layout
        foreach ($m in [regex]::Matches(($Lines[0..([Math]::Max($from - 1, 0))] -join "`n"), $bonusRegex)) { $bonus += (ConvertTo-MoneyValue $m.Groups['amt'].Value) }
    }
    $all = $Lines -join "`n"
    if ($all -match ('(?im)\bTotal\s+Hours\s+(?<h>' + $HoursPattern + ')')) { $totalHours = ConvertTo-HoursValue $Matches['h'] }
    if ($all -match '(?im)\bTotal\s+Amount\s+\$?\s*(?<a>[\d,]+\.\d{2})')       { $amount = ConvertTo-MoneyValue $Matches['a'] }
    if ($all -match '(?m)^\s*HST\s+\$?\s*(?<a>[\d,]+\.\d{2})')                  { $hst = ConvertTo-MoneyValue $Matches['a'] }
    if ($all -cmatch '(?m)^\s*TOTAL\s+\$?\s*(?<a>[\d,]+\.\d{2})')               { $total = ConvertTo-MoneyValue $Matches['a'] }

    $shiftHours = [decimal]0
    foreach ($s in $shifts) { $shiftHours += $s.Hours }
    $adjustment = $null
    if ($null -eq $totalHours) {
        $problems.Add("no 'Total Hours' line")
    }
    else {
        $adjustment = $totalHours - $shiftHours
        if ($shifts.Count -gt 0 -and [Math]::Abs($adjustment) -gt 0.02) {
            $sign = if ($adjustment -gt 0) { "+" } else { "-" }
            Write-Warning ("{0} -- shift lines add up to {1} but Total Hours is {2} ({3}{4} not on a shift line){5}" -f `
                $FileName, (Format-Hours $shiftHours), (Format-Hours $totalHours), $sign, (Format-Hours ([Math]::Abs($adjustment))),
                $(if ($notes.Count -gt 0) { ". Notes: " + ($notes -join ' | ') } else { "; no note explains it" }))
        }
    }

    # Bonus: inside Total Amount (AR110) or added after HST (AR067).
    $bonusInAmount = $true
    if ($null -ne $amount -and $null -ne $hst -and $null -ne $total) {
        if ([Math]::Abs($amount + $hst - $total) -le 0.01) { $bonusInAmount = $true }
        elseif ($bonus -gt 0 -and [Math]::Abs($amount + $hst + $bonus - $total) -le 0.01) { $bonusInAmount = $false }
        else {
            Write-Warning ("{0} -- TOTAL {1:N2} is not Total Amount + HST ({2:N2}){3}." -f $FileName, $total, ($amount + $hst),
                $(if ($bonus -gt 0) { " or Amount + HST + Bonus ({0:N2})" -f ($amount + $hst + $bonus) } else { "" }))
        }
    }
    if ($null -eq $amount) { Write-Warning "$FileName -- no 'Total Amount' line." }
    if ($null -ne $amount -and $null -ne $hst -and [Math]::Abs([Math]::Round($amount * $HstRate, 2) - $hst) -gt 0.01) {
        Write-Warning ("{0} -- HST {1:N2} is not {2:0.##}% of {3:N2} ({4:N2})." -f $FileName, $hst, ($HstRate * 100), $amount, [Math]::Round($amount * $HstRate, 2))
    }
    $rate = $null
    if ($null -ne $amount -and $totalHours -gt 0) {
        $labour = $amount - $otherCharges - $(if ($bonusInAmount) { $bonus } else { 0 })
        $rate = [Math]::Round($labour / $totalHours, 2)
    }

    if ($invoiceNumber -and $invoiceNumber.Length -gt $MaxLen.InvoiceNumber) { $problems.Add("invoice number longer than $($MaxLen.InvoiceNumber) characters: $invoiceNumber") }

    if ($problems.Count -gt 0) {
        throw ("{0} problem(s): {1}" -f $problems.Count, ($problems -join '; '))
    }

    $noteText = $(if ($notes.Count -gt 0) { $notes -join ' | ' } else { $null })
    if ($noteText -and $noteText.Length -gt $MaxLen.Notes) { $noteText = $noteText.Substring(0, $MaxLen.Notes - 3) + "..." }
    $dates = @($shifts | ForEach-Object { $_.WorkDate } | Sort-Object)
    if ($dates.Count -gt 0) { Add-ImportDataDay $dates[0]; Add-ImportDataDay $dates[-1] }     # FeedRun DataFrom / DataTo (2026-12-02)
    $header = [PSCustomObject]@{
        Vendor          = $vendor.Substring(0, [Math]::Min($vendor.Length, $MaxLen.Vendor))
        VendorName      = $vendorName.Substring(0, [Math]::Min($vendorName.Length, $MaxLen.VendorName))
        InvoiceNumber   = $invoiceNumber
        InvoiceDate     = $invoiceDate
        DueDate         = $dueDate
        Terms           = $(if ($terms) { $terms.Substring(0, [Math]::Min($terms.Length, $MaxLen.Terms)) } else { $null })
        PeriodStart     = $dates[0]
        PeriodEnd       = $dates[-1]
        ShiftCount      = $shifts.Count
        TotalHours      = $totalHours
        ShiftHours      = $shiftHours
        AdjustmentHours = $adjustment
        Bonus           = $bonus
        BonusInAmount   = $bonusInAmount
        OtherCharges    = $otherCharges
        Amount          = $amount
        HourlyRate      = $rate
        HST             = $hst
        Total           = $total
        Notes           = $noteText
    }
    $summary = ("Invoice {0} ({1}) dated {2}: {3} shift(s), {4} to {5}, {6} h on shift lines, Total Hours {7}; amount {8:N2} (bonus {9:N2}{10}, other charges {11:N2}), HST {12:N2}, total {13:N2}; rate {14:N2}/h." -f `
        $header.InvoiceNumber, $header.Vendor, $header.InvoiceDate.ToString("yyyy-MM-dd"), $header.ShiftCount,
        $header.PeriodStart.ToString("yyyy-MM-dd"), $header.PeriodEnd.ToString("yyyy-MM-dd"), (Format-Hours $shiftHours), (Format-Hours $totalHours),
        $header.Amount, $header.Bonus, $(if ($bonusInAmount) { "" } else { " added after HST" }), $header.OtherCharges, $header.HST, $header.Total, $header.HourlyRate)

    return [PSCustomObject]@{ Header = $header; Shifts = $shifts; Summary = $summary }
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

function Import-ServiceInvoiceFile {
    param([string]$FilePath, $Connection)

    $fileName = [IO.Path]::GetFileName($FilePath)
    $status = "Success"; $errorMessage = $null
    $shiftsInserted = 0; $invoiceNumber = $null; $total = $null; $hours = $null; $invoiceId = $null
    $lines = $null; $shiftCount = 0; $startTime = Get-Date

    try {
        $lines = Get-PdfLines -PdfPath $FilePath
        $inv = Read-ServiceInvoice -Lines $lines -FileName $fileName
        $h = $inv.Header
        $invoiceNumber = $h.InvoiceNumber; $total = $h.Total; $hours = $h.TotalHours; $shiftCount = $inv.Shifts.Count
        Write-Log ("  " + $inv.Summary)

        # Already loaded?
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT InvoiceID FROM $InvoiceTable WHERE Vendor = @Vendor AND InvoiceNumber = @InvoiceNumber;"
        Add-SqlParam $cmd "@Vendor" ([System.Data.SqlDbType]::VarChar) $h.Vendor 50
        Add-SqlParam $cmd "@InvoiceNumber" ([System.Data.SqlDbType]::VarChar) $h.InvoiceNumber 20
        $existing = $cmd.ExecuteScalar()
        if ($null -ne $existing -and $existing -ne [DBNull]::Value) {
            $status = "Duplicate"; $invoiceId = [int]$existing
            Write-Warning ("{0} -- invoice {1} ({2}) is already loaded (InvoiceID {3}); skipped." -f $fileName, $h.InvoiceNumber, $h.Vendor, $invoiceId)
        }
        else {
            $tx = $Connection.BeginTransaction()
            try {
                $cmd = $Connection.CreateCommand()
                $cmd.Transaction = $tx
                $cmd.CommandText = @"
INSERT INTO $InvoiceTable (Vendor, VendorName, InvoiceNumber, InvoiceDate, DueDate, Terms, PeriodStart, PeriodEnd,
    ShiftCount, TotalHours, ShiftHours, AdjustmentHours, Bonus, BonusInAmount, OtherCharges, Amount, HourlyRate, HST, Total,
    Notes, SourceFile, ImportDateTime)
VALUES (@Vendor, @VendorName, @InvoiceNumber, @InvoiceDate, @DueDate, @Terms, @PeriodStart, @PeriodEnd,
    @ShiftCount, @TotalHours, @ShiftHours, @AdjustmentHours, @Bonus, @BonusInAmount, @OtherCharges, @Amount, @HourlyRate, @HST, @Total,
    @Notes, @SourceFile, @ImportDateTime);
SELECT CAST(SCOPE_IDENTITY() AS int);
"@
                $stamp = Get-Date
                Add-SqlParam $cmd "@Vendor"        ([System.Data.SqlDbType]::VarChar) $h.Vendor 50
                Add-SqlParam $cmd "@VendorName"    ([System.Data.SqlDbType]::VarChar) $h.VendorName 100
                Add-SqlParam $cmd "@InvoiceNumber" ([System.Data.SqlDbType]::VarChar) $h.InvoiceNumber 20
                Add-SqlParam $cmd "@InvoiceDate"   ([System.Data.SqlDbType]::Date) $h.InvoiceDate
                Add-SqlParam $cmd "@DueDate"       ([System.Data.SqlDbType]::Date) $h.DueDate
                Add-SqlParam $cmd "@Terms"         ([System.Data.SqlDbType]::VarChar) $h.Terms 50
                Add-SqlParam $cmd "@PeriodStart"   ([System.Data.SqlDbType]::Date) $h.PeriodStart
                Add-SqlParam $cmd "@PeriodEnd"     ([System.Data.SqlDbType]::Date) $h.PeriodEnd
                Add-SqlParam $cmd "@ShiftCount"    ([System.Data.SqlDbType]::Int) $h.ShiftCount
                Add-SqlParam $cmd "@TotalHours"    ([System.Data.SqlDbType]::Decimal) $h.TotalHours 0 8 2
                Add-SqlParam $cmd "@Bonus"         ([System.Data.SqlDbType]::Decimal) $h.Bonus 0 12 2
                Add-SqlParam $cmd "@ShiftHours"    ([System.Data.SqlDbType]::Decimal) $h.ShiftHours 0 8 2
                Add-SqlParam $cmd "@AdjustmentHours" ([System.Data.SqlDbType]::Decimal) $h.AdjustmentHours 0 8 2
                Add-SqlParam $cmd "@BonusInAmount" ([System.Data.SqlDbType]::Bit) ([bool]$h.BonusInAmount)
                Add-SqlParam $cmd "@OtherCharges"  ([System.Data.SqlDbType]::Decimal) $h.OtherCharges 0 12 2
                Add-SqlParam $cmd "@Notes"         ([System.Data.SqlDbType]::VarChar) $h.Notes 1000
                Add-SqlParam $cmd "@Amount"        ([System.Data.SqlDbType]::Decimal) $h.Amount 0 12 2
                Add-SqlParam $cmd "@HourlyRate"    ([System.Data.SqlDbType]::Decimal) $h.HourlyRate 0 8 2
                Add-SqlParam $cmd "@HST"           ([System.Data.SqlDbType]::Decimal) $h.HST 0 12 2
                Add-SqlParam $cmd "@Total"         ([System.Data.SqlDbType]::Decimal) $h.Total 0 12 2
                Add-SqlParam $cmd "@SourceFile"    ([System.Data.SqlDbType]::VarChar) $fileName.Substring(0, [Math]::Min($fileName.Length, 260)) 260
                Add-SqlParam $cmd "@ImportDateTime" ([System.Data.SqlDbType]::DateTime) $stamp
                $invoiceId = [int]$cmd.ExecuteScalar()

                foreach ($s in $inv.Shifts) {
                    $cmd = $Connection.CreateCommand()
                    $cmd.Transaction = $tx
                    $cmd.CommandText = @"
INSERT INTO $ShiftTable (InvoiceID, Vendor, InvoiceNumber, LineNumber, WorkDate, DriverName, ShiftStart, ShiftEnd,
    Overnight, Hours, HoursCalculated, ImportDateTime)
VALUES (@InvoiceID, @Vendor, @InvoiceNumber, @LineNumber, @WorkDate, @DriverName, @ShiftStart, @ShiftEnd,
    @Overnight, @Hours, @HoursCalculated, @ImportDateTime);
"@
                    Add-SqlParam $cmd "@InvoiceID"       ([System.Data.SqlDbType]::Int) $invoiceId
                    Add-SqlParam $cmd "@Vendor"          ([System.Data.SqlDbType]::VarChar) $h.Vendor 50
                    Add-SqlParam $cmd "@InvoiceNumber"   ([System.Data.SqlDbType]::VarChar) $h.InvoiceNumber 20
                    Add-SqlParam $cmd "@LineNumber"      ([System.Data.SqlDbType]::Int) $s.LineNumber
                    Add-SqlParam $cmd "@WorkDate"        ([System.Data.SqlDbType]::Date) $s.WorkDate
                    Add-SqlParam $cmd "@DriverName"      ([System.Data.SqlDbType]::VarChar) $s.DriverName 50
                    Add-SqlParam $cmd "@ShiftStart"      ([System.Data.SqlDbType]::DateTime) $s.ShiftStart
                    Add-SqlParam $cmd "@ShiftEnd"        ([System.Data.SqlDbType]::DateTime) $s.ShiftEnd
                    Add-SqlParam $cmd "@Overnight"       ([System.Data.SqlDbType]::Bit) ([bool]$s.Overnight)
                    Add-SqlParam $cmd "@Hours"           ([System.Data.SqlDbType]::Decimal) $s.Hours 0 6 2
                    Add-SqlParam $cmd "@HoursCalculated" ([System.Data.SqlDbType]::Decimal) $s.HoursCalculated 0 6 2
                    Add-SqlParam $cmd "@ImportDateTime"  ([System.Data.SqlDbType]::DateTime) $stamp
                    [void]$cmd.ExecuteNonQuery()
                    $shiftsInserted++
                }

                # New driver names go into the map with blank IDs, to be filled in.
                $added = New-Object System.Collections.Generic.List[string]
                foreach ($name in @($inv.Shifts | ForEach-Object { $_.DriverName } | Sort-Object -Unique)) {
                    $cmd = $Connection.CreateCommand()
                    $cmd.Transaction = $tx
                    $cmd.CommandText = "IF NOT EXISTS (SELECT 1 FROM $MapTable WHERE Vendor = @Vendor AND DriverName = @DriverName) BEGIN INSERT INTO $MapTable (Vendor, DriverName) VALUES (@Vendor, @DriverName); SELECT 1; END"
                    Add-SqlParam $cmd "@Vendor"     ([System.Data.SqlDbType]::VarChar) $h.Vendor 50
                    Add-SqlParam $cmd "@DriverName" ([System.Data.SqlDbType]::VarChar) $name 50
                    $r = $cmd.ExecuteScalar()
                    if ($null -ne $r) { $added.Add($name) }
                }

                $tx.Commit()
            }
            catch {
                try { $tx.Rollback() } catch { }
                $shiftsInserted = 0
                throw
            }
            Write-Log ("  Loaded invoice {0} as InvoiceID {1} with {2} shift(s)." -f $h.InvoiceNumber, $invoiceId, $shiftsInserted)
            if ($added.Count -gt 0) {
                Write-Log ("  Added to {0} (IDs blank): {1}" -f $MapTable, ($added -join ', '))
            }
        }

        # Drivers on this invoice that can't be matched to orders / GPS yet.
        $cmd = $Connection.CreateCommand()
        $cmd.CommandText = "SELECT DriverName FROM $MapTable WHERE Vendor = @Vendor AND TMWDriverID IS NULL AND PNetDriverID IS NULL ORDER BY DriverName;"
        Add-SqlParam $cmd "@Vendor" ([System.Data.SqlDbType]::VarChar) $h.Vendor 50
        $reader = $cmd.ExecuteReader()
        $unmapped = New-Object System.Collections.Generic.List[string]
        $onInvoice = @($inv.Shifts | ForEach-Object { $_.DriverName })
        try {
            while ($reader.Read()) {
                $n = [string]$reader.GetValue(0)
                if ($onInvoice -contains $n) { $unmapped.Add($n) }
            }
        }
        finally { $reader.Close() }
        if ($unmapped.Count -gt 0) {
            Write-Warning ("{0} -- driver(s) with no TMW or PeopleNet ID in {1}: {2}. Fill them in so the shifts can be checked against orders and GPS." -f $fileName, $MapTable, ($unmapped -join ', '))
        }
    }
    catch {
        $status = "Failed"
        # Keep the text pdftotext produced next to the failed file, so the
        # layout can be checked without re-running anything.
        if ($lines) {
            try {
                $txtPath = Join-Path $ErrorPath ("{0}_{1}_text.txt" -f [datetime]::Now.ToString("yyyyMMdd_HHmmss"), [IO.Path]::GetFileNameWithoutExtension($fileName))
                [IO.File]::WriteAllLines($txtPath, [string[]]$lines, [Text.Encoding]::UTF8)
                Write-Log ("  PDF text saved to {0}" -f $txtPath)
            }
            catch { }
        }
        $lineInfo = if ($_.InvocationInfo -and $_.InvocationInfo.ScriptLineNumber) {
            " [line $($_.InvocationInfo.ScriptLineNumber): $($_.InvocationInfo.Line.Trim())]"
        } else { "" }
        $errorMessage = "$($_.Exception.Message)$lineInfo"
    }

    return [PSCustomObject]@{
        FileName       = $fileName
        Status         = $status
        InvoiceNumber  = $invoiceNumber
        InvoiceID      = $invoiceId
        ShiftsInserted = $shiftsInserted
        ShiftCount     = $shiftCount
        StartTime      = $startTime
        TotalHours     = $hours
        Total          = $total
        ErrorMessage   = $errorMessage
    }
}

# ----------------------------------------------------------------------------
# Main -- skipped when the script is dot-sourced (lets the reader be tested
# against sample PDFs without a database)
#
# Task flow (same as the other Task scripts):
#   Start Task -> work -> TaskHeader status -> End Task -> exit 0 (OK) /
#   1 (anything else). An unexpected error logs TASK FAILED, sets TaskHeader
#   to FAILED (best effort) and exits 1 without an End Task row.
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
    if (-not (Test-Path $PdfToTextPath -PathType Leaf)) {
        throw "pdftotext.exe not found at $PdfToTextPath. Install Poppler for Windows (https://github.com/oschwartz10612/poppler-windows/releases) and set -PdfToTextPath."
    }
    Write-Log ("PDF reader: {0}" -f $PdfToTextPath)

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);MultipleActiveResultSets=True;"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()
    Write-Log ("Connected to {0}/{1} as {2}." -f $SqlServer, $Database, $credential.UserName)

    # --- Find files --------------------------------------------------------
    $files = @(if (Test-Path $InputPath -PathType Leaf) {
        Get-Item $InputPath
    }
    else {
        Get-ChildItem -Path $InputPath -Filter "*.pdf" -File
    })
    Write-Log ("Files found: {0}" -f $files.Count)

    # --- Import each file ---------------------------------------------------
    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null
    $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))

        $result = Import-ServiceInvoiceFile -FilePath $file.FullName -Connection $connection
        $results.Add($result)
        if ($result.Status -ne "Failed") { $lastImported = @{ Name = $file.Name; LastWriteTime = $file.LastWriteTime } }

        switch ($result.Status) {
            "Failed"    { Write-Log ("  Result: FAILED -- {0} (nothing was saved; file moved to Failed)" -f $result.ErrorMessage) -Level ERROR }
            "Duplicate" { Write-Log ("  Result: Duplicate -- invoice {0} already loaded; nothing saved." -f $result.InvoiceNumber) }
            default     { Write-Log ("  Result: Success. Invoice {0}: {1} shift(s), {2} h, total {3:N2}." -f $result.InvoiceNumber, $result.ShiftsInserted, $result.TotalHours, $result.Total) }
        }

        $destFolder = if ($result.Status -eq "Failed") { $ErrorPath } else { $ArchivePath }
        # move + one per-file log row (Intranet Import Schedule) + its FeedRun row (CooneyImport)
        $fileDetail = $(switch ($result.Status) {
            "Failed"    { $result.ErrorMessage }
            "Duplicate" { "invoice {0} already loaded: 0 shift rows inserted, {1} duplicate" -f $result.InvoiceNumber, $result.ShiftCount }
            default     { "invoice {0}: {1} shift rows inserted, 0 duplicate, total {2:N2}" -f $result.InvoiceNumber, $result.ShiftsInserted, $result.Total } })
        # source rows = the invoice's shift lines (a bad line fails the whole file, so nothing is rejected row by row)
        $counts = $null
        if ($result.Status -eq "Duplicate") {
            $counts = @{ Received = $result.ShiftCount; Inserted = 0; Updated = 0; Rejected = 0; Duplicate = $result.ShiftCount; Skipped = 0 }
        }
        elseif ($result.Status -ne "Failed") {
            $counts = @{ Received = $result.ShiftCount; Inserted = $result.ShiftsInserted; Updated = 0; Rejected = 0; Duplicate = 0
                         Skipped = ($result.ShiftCount - $result.ShiftsInserted) }
        }
        [void](Complete-ImportFile -File $file -Folder $destFolder -Result $result.Status -Detail $fileDetail -Counts $counts -StartedAt $result.StartTime)
    }

    $ok     = @($results | Where-Object { $_.Status -eq "Success" })
    $dups   = @($results | Where-Object { $_.Status -eq "Duplicate" })
    $failed = @($results | Where-Object { $_.Status -eq "Failed" })
    $shiftTotal = 0
    foreach ($r in $results) { $shiftTotal += [int]$r.ShiftsInserted }
    Write-Log ("Imports: {0} file(s), {1} loaded, {2} duplicate, {3} failed. Shifts inserted: {4}." -f `
        $results.Count, $ok.Count, $dups.Count, $failed.Count, $shiftTotal)

    # --- TaskHeader status, End Task (CooneyImport): FAILED / WARNING / OK from what was logged ---------
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Invoices: {0} loaded, {1} duplicate, {2} failed. Shifts: {3} inserted." -f $ok.Count, $dups.Count, $failed.Count, $shiftTotal })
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
