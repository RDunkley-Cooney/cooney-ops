<#
.SYNOPSIS
    Imports driver service (contract driver) invoice PDFs into
    dbo.ServiceDriverInvoice / dbo.ServiceDriverShift.

.DESCRIPTION
    Task 21, same conventions as the Gate and Fuel imports: import_svc for
    the data load, the shared Task tables for logging, files moved to
    Processed\ or Failed\ with a yyyyMMdd_HHmmss_ prefix.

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
                      a line without a date belongs to the date above it.
                      Rows of 0:00:00 only (blank template rows) are ignored.
      - Bonus: $600.00, Total Hours, Total Amount, HST, TOTAL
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
    - $TaskSqlPassword below set to the real TaskUser password.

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

    [string]$PdfToTextPath = "C:\Tools\poppler\Library\bin\pdftotext.exe"
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task logging configuration (shared Task framework -- same as the Gate and
# Fuel imports). SQL1 and CnySQL1 are the same server.
# ----------------------------------------------------------------------------

$TaskNumber      = 21
$Description     = "ImportServiceDrivers"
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
# Credential handling (DPAPI, same pattern as the other imports)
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
# Value conversion helpers
# ----------------------------------------------------------------------------

$DateFormats = [string[]]@('yyyy-MM-dd', 'yyyy-M-d', 'M/d/yyyy', 'MM/dd/yyyy', 'yyyy/MM/dd')
$TimeFormats = [string[]]@('h:mm:ss tt', 'hh:mm:ss tt', 'h:mm tt', 'hh:mm tt')
$DatePattern = '\d{4}-\d{1,2}-\d{1,2}|\d{1,2}/\d{1,2}/\d{4}|\d{4}/\d{1,2}/\d{1,2}'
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
    if ([datetime]::TryParseExact($Text.Trim(), $DateFormats, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) {
        return $d.Date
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
    $lines = $null

    try {
        $lines = Get-PdfLines -PdfPath $FilePath
        $inv = Read-ServiceInvoice -Lines $lines -FileName $fileName
        $h = $inv.Header
        $invoiceNumber = $h.InvoiceNumber; $total = $h.Total; $hours = $h.TotalHours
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
        $baseName = [IO.Path]::GetFileNameWithoutExtension($file.Name) -replace '^(\d{8}_\d{6}_)+', ''
        $destName = "{0}_{1}{2}" -f [datetime]::Now.ToString("yyyyMMdd_HHmmss"), $baseName, $file.Extension
        try {
            Move-Item -Path $file.FullName -Destination (Join-Path $destFolder $destName) -Force
            Write-Log ("  Moved to {0}" -f (Join-Path $destFolder $destName))
        }
        catch {
            Write-Warning "Could not move $($file.Name) to $destFolder (is it open?): $($_.Exception.Message)"
        }
    }

    $ok     = @($results | Where-Object { $_.Status -eq "Success" })
    $dups   = @($results | Where-Object { $_.Status -eq "Duplicate" })
    $failed = @($results | Where-Object { $_.Status -eq "Failed" })
    $shiftTotal = 0
    foreach ($r in $results) { $shiftTotal += [int]$r.ShiftsInserted }
    Write-Log ("Imports: {0} file(s), {1} loaded, {2} duplicate, {3} failed. Shifts inserted: {4}." -f `
        $results.Count, $ok.Count, $dups.Count, $failed.Count, $shiftTotal)

    # --- TaskHeader status -------------------------------------------------
    $status = $(if ($failed.Count -gt 0 -or $script:ErrorCount -gt 0) { "FAILED" }
                elseif ($script:WarningCount -gt 0) { "WARNING" }
                else { "OK" })
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Invoices: {0} loaded, {1} duplicate, {2} failed. Shifts: {3} inserted." -f $ok.Count, $dups.Count, $failed.Count, $shiftTotal })
    if ($script:WarningCount -gt 0) { $message += " $($script:WarningCount) warning(s), see TaskExecutionLog." }

    Set-TaskHeaderStatus -Status $status -Message $message `
        -FileName $(if ($lastImported) { $lastImported.Name } else { $null }) `
        -FileDate $(if ($lastImported) { $lastImported.LastWriteTime } else { $null }) `
        -FileCount $results.Count -RunStamp $RunStamp
    $statusRecorded = $true
    Write-Log ("Status: {0} -- {1}" -f $status, $message) -Level $(if ($status -eq "FAILED") { "ERROR" } elseif ($status -eq "WARNING") { "WARNING" } else { "INFO" })

    # --- End Task ------------------------------------------------------------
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
