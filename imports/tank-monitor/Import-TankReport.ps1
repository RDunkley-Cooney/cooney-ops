<#
.SYNOPSIS
    Imports the Franklin Electric tank monitor's daily PDF reports (yard bulk tanks, Brantford first) into
    CnySQL1 / DBA (Task 32).

.DESCRIPTION
    Two reports, sent daily (e.g. Delivery_History_112326_400a.m..pdf, Inventory_112326_400a.m..pdf), dropped in
    -InputPath. The report type comes from the first line, not the file name:
      DELIVERY REPORT   per tank: "Product : X   Capacity : N L", then Start / End rows (time, gross, net, product
                        level, water level, temperature, water volume, ullage) and a Delivered row (gross, net)
                        -> dbo.FuelTankDelivery   (key Site + TankName + StartTime)
      INVENTORY REPORT  one row per tank: time, name, product, capacity, gross, net, level, temperature, ullage,
                        water volume, water level
                        -> dbo.FuelTankInventory  (key Site + TankName + ReadingTime)
    The site comes from the address block (the "Brantford, ON" line) through $SiteMap.
    Dates in the rows are MM/dd/yy (11/23/26); the report time is "Nov 23, 2026, 4:00:05 AM".
    The delivery report shows the last delivery until there is a new one, so repeats are skipped (logged INFO,
    not WARNING). A file with nothing recognisable fails and moves to Failed.

    PDF text comes from pdftotext.exe -layout, Poppler for Windows: the same install the driver pay import uses
    (C:\Tools\poppler\Library\bin). The parser was checked against Poppler's layout; the Xpdf tool of the same name
    lays text out differently.

    Logging (2026-12-02): the shared import module C:\Imports\Lib\CooneyImport.psm1 (-LibPath): Task status, file
    moves, the per-file log and one FeedRun row per file (rows read / new / already loaded, SHA-256). TaskUser comes
    from the DPAPI file -TaskCredentialPath; no password in this script. Data as import_svc (-ConfigPath).

    *** REQUIRES ***
    - 01_FuelTank_Tables.sql and 02_TaskHeader_Row_TankReport.sql run on CnySQL1 / DBA.
    - pdftotext.exe at -PdfToText.
    - C:\Imports\Lib\CooneyImport.psm1 and C:\Imports\taskcred.xml (already there for the gate and fuel yard imports).

.EXAMPLE
    .\Import-TankReport.ps1
#>

[CmdletBinding()]
param(
    [string]$InputPath   = "C:\Imports\TankReport",
    [string]$ArchivePath = "C:\Imports\TankReport\Processed",
    [string]$ErrorPath   = "C:\Imports\TankReport\Failed",
    [string]$PdfToText   = "C:\Tools\poppler\Library\bin\pdftotext.exe",    # same Poppler install as the driver pay import
    [string]$ConfigPath  = "C:\Imports\sqlcred.xml",
    [string]$SqlServer   = "CnySQL1",
    [string]$Database    = "DBA",
    [string]$LibPath     = "C:\Imports\Lib\CooneyImport.psm1",     # shared import framework
    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"       # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task 32 (logging through CooneyImport)
# ----------------------------------------------------------------------------
$TaskNumber  = 32
$Description = "ImportTankReport"

$Invariant = [System.Globalization.CultureInfo]::InvariantCulture

# City on the report's address block -> Site stored. Add yards here as their tank monitors start sending.
$SiteMap = [ordered]@{
    "BRANTFORD"  = "BRANTFORD"
    "BELLEVILLE" = "BELLEVILLE"
    "TORONTO"    = "TORONTO"
}

# ----------------------------------------------------------------------------
# Shared import framework (2026-12-02): logging, Task status, file moves, the per-file log and FeedRun counts live
# in C:\Imports\Lib\CooneyImport.psm1 (-LibPath). See that file's header.
# ----------------------------------------------------------------------------
if (-not (Test-Path -LiteralPath $LibPath)) { throw "Shared import module not found at $LibPath (copy imports\lib\CooneyImport.psm1 there)." }
Import-Module $LibPath -Force -DisableNameChecking
Initialize-ImportTask -TaskNumber $TaskNumber -Description $Description -TaskCredentialPath $TaskCredentialPath

# ----------------------------------------------------------------------------
# PDF parsing
# ----------------------------------------------------------------------------
$Num = '(-?[\d,]+(?:\.\d+)?)'

function ConvertTo-Num {
    param([string]$Text)
    if ([string]::IsNullOrWhiteSpace($Text)) { return [DBNull]::Value }
    return [decimal]::Parse($Text.Replace(",", ""), $Invariant)
}

function ConvertTo-RowTime {
    # Row date/time: 11/23/26 04:00 (MM/dd/yy). Also takes 4-digit years, seconds and AM/PM. When the day is
    # over 12 it can only be dd/MM; when both orders are valid, the one closest to (not after) the report time wins.
    param([string]$Text, [object]$ReportTime)
    $t = ($Text -replace '\s+', ' ').Trim()
    $md = @("M/d/yy H:mm", "M/d/yy H:mm:ss", "M/d/yy h:mm tt", "M/d/yy h:mm:ss tt",
            "M/d/yyyy H:mm", "M/d/yyyy H:mm:ss", "M/d/yyyy h:mm tt", "M/d/yyyy h:mm:ss tt")
    $dm = @($md | ForEach-Object { $_ -replace '^M/d', 'd/M' })
    $styles = [System.Globalization.DateTimeStyles]::AllowWhiteSpaces
    $found = @()
    foreach ($set in @($md, $dm)) {
        $dt = [datetime]::MinValue
        foreach ($f in $set) {
            if ([datetime]::TryParseExact($t, $f, $Invariant, $styles, [ref]$dt)) { $found += $dt; break }
        }
    }
    if ($found.Count -eq 0) { throw "Row date/time not recognised: '$t'" }
    if ($found.Count -eq 1 -or $null -eq $ReportTime -or $ReportTime -eq [DBNull]::Value) { return $found[0] }
    $rt = [datetime]$ReportTime
    $ok = @($found | Where-Object { $_ -le $rt.AddDays(1) } | Sort-Object { ($rt - $_).Duration() })
    if ($ok.Count) { return $ok[0] }
    return $found[0]
}

function Get-PdfLines {
    param([string]$Path)
    $out = Join-Path $env:TEMP ("tankreport_{0}.txt" -f [guid]::NewGuid().ToString("N"))
    try {
        # pdftotext prints warnings about damaged streams to stderr (this invoice does); with
        # ErrorActionPreference = Stop, PowerShell 5.1 would turn the first one into an error, so relax it here.
        $eap = $ErrorActionPreference; $ErrorActionPreference = "Continue"
        try { & $PdfToText -layout -enc UTF-8 $Path $out 2>&1 | Out-Null } finally { $ErrorActionPreference = $eap }
        if ($LASTEXITCODE -ne 0 -or -not (Test-Path $out)) { throw "pdftotext failed (exit $LASTEXITCODE)." }
        return @(Get-Content -Path $out -Encoding UTF8)
    }
    finally { if (Test-Path $out) { Remove-Item $out -Force -ErrorAction SilentlyContinue } }
}

function Read-TankReport {
    # Returns @{ Kind; Site; City; ReportTime; Deliveries (list); Readings (list) }
    param([string[]]$Lines)
    $r = @{ Kind = $null; Site = $null; City = $null; ReportTime = $null
            Deliveries = New-Object System.Collections.Generic.List[object]
            Readings   = New-Object System.Collections.Generic.List[object] }

    foreach ($ln in $Lines) {
        if ($ln -match '^\s*DELIVERY REPORT') { $r.Kind = "Delivery"; break }
        if ($ln -match '^\s*INVENTORY REPORT') { $r.Kind = "Inventory"; break }
        if ($ln.Trim()) { break }
    }
    foreach ($ln in $Lines) {
        if (-not $r.ReportTime -and $ln -match '([A-Z][a-z]{2} \d{1,2}, \d{4}, \d{1,2}:\d{2}:\d{2} [AP]M)') {
            $rtv = [datetime]::MinValue
            if ([datetime]::TryParseExact($Matches[1], "MMM d, yyyy, h:mm:ss tt", $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$rtv)) { $r.ReportTime = $rtv }
        }
        if (-not $r.City -and $ln -match "^\s*([A-Za-z][A-Za-z .'-]+),\s*(ON|QC|NB|NS|MB|AB|SK|BC|PE|NL)\b") {
            $r.City = $Matches[1].Trim()
        }
    }
    if ($r.City) {
        $key = $r.City.ToUpperInvariant()
        if ($SiteMap.Contains($key)) { $r.Site = $SiteMap[$key] }
    }

    if ($r.Kind -eq "Delivery") {
        $tank = $null; $product = $null; $capacity = [DBNull]::Value; $cur = $null; $prev = ""
        foreach ($ln in $Lines) {
            if ($ln -match ('^\s*Product\s*:\s*(.+?)\s{2,}Capacity\s*:\s*' + $Num)) {
                $product = $Matches[1].Trim(); $capacity = ConvertTo-Num $Matches[2]
                $tank = $(if ($prev -and $prev -notmatch ':|Copyright|Page \d|REPORT') { $prev } else { $product })
            }
            elseif ($ln -match '^\s*(Start|End)\s+(\d{1,2}/\d{1,2}/\d{2,4}\s+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AaPp][Mm])?)\s+(.*)$') {
                $which = $Matches[1]; $time = ConvertTo-RowTime $Matches[2] $r.ReportTime
                $v = @([regex]::Matches($Matches[3], $Num) | ForEach-Object { $_.Value })
                if ($v.Count -lt 7) { throw "Delivery $which row has $($v.Count) numbers, expected 7: $($ln.Trim())" }
                if ($which -eq "Start") {
                    $cur = [ordered]@{ TankName = $tank; Product = $product; CapacityL = $capacity; StartTime = $time; EndTime = [DBNull]::Value
                        StartGrossL = ConvertTo-Num $v[0]; StartNetL = ConvertTo-Num $v[1]; StartLevelCm = ConvertTo-Num $v[2]; StartWaterCm = ConvertTo-Num $v[3]
                        StartTempC = ConvertTo-Num $v[4]; StartWaterL = ConvertTo-Num $v[5]; StartUllageL = ConvertTo-Num $v[6]
                        EndGrossL = [DBNull]::Value; EndNetL = [DBNull]::Value; EndLevelCm = [DBNull]::Value; EndWaterCm = [DBNull]::Value
                        EndTempC = [DBNull]::Value; EndWaterL = [DBNull]::Value; EndUllageL = [DBNull]::Value
                        DeliveredGrossL = [DBNull]::Value; DeliveredNetL = [DBNull]::Value }
                    $r.Deliveries.Add($cur)
                }
                elseif ($cur) {
                    $cur.EndTime = $time
                    $cur.EndGrossL = ConvertTo-Num $v[0]; $cur.EndNetL = ConvertTo-Num $v[1]; $cur.EndLevelCm = ConvertTo-Num $v[2]; $cur.EndWaterCm = ConvertTo-Num $v[3]
                    $cur.EndTempC = ConvertTo-Num $v[4]; $cur.EndWaterL = ConvertTo-Num $v[5]; $cur.EndUllageL = ConvertTo-Num $v[6]
                }
            }
            elseif ($ln -match ('^\s*Delivered\s+' + $Num + '\s+' + $Num) -and $cur) {
                $cur.DeliveredGrossL = ConvertTo-Num $Matches[1]; $cur.DeliveredNetL = ConvertTo-Num $Matches[2]
            }
            if ($ln.Trim()) { $prev = $ln.Trim() }
        }
    }
    elseif ($r.Kind -eq "Inventory") {
        foreach ($ln in $Lines) {
            if ($ln -notmatch '^\s*(\d{1,2}/\d{1,2}/\d{2,4}\s+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AaPp][Mm])?)\s+(.*)$') { continue }
            $time = ConvertTo-RowTime $Matches[1] $r.ReportTime
            $parts = @([regex]::Split($Matches[2].Trim(), '\s{2,}'))
            if ($parts.Count -lt 9) { throw "Inventory row has $($parts.Count) columns, expected 10: $($ln.Trim())" }
            $n = $parts[($parts.Count - 8)..($parts.Count - 1)]
            $names = @($parts[0..($parts.Count - 9)])
            $name = $names[0]; $product = $(if ($names.Count -gt 1) { ($names[1..($names.Count - 1)] -join " ") } else { $names[0] })
            $r.Readings.Add([ordered]@{ TankName = $name; Product = $product; ReadingTime = $time
                CapacityL = ConvertTo-Num $n[0]; GrossL = ConvertTo-Num $n[1]; NetL = ConvertTo-Num $n[2]; LevelCm = ConvertTo-Num $n[3]
                TempC = ConvertTo-Num $n[4]; UllageL = ConvertTo-Num $n[5]; WaterL = ConvertTo-Num $n[6]; WaterCm = ConvertTo-Num $n[7] })
        }
    }
    return $r
}

function Save-Row {
    # INSERT ... WHERE NOT EXISTS (key); returns 1 if inserted, 0 if already there
    param($Conn, [string]$Table, [string[]]$KeyCols, [System.Collections.IDictionary]$Row)
    $cols = @($Row.Keys)
    $cmd = $Conn.CreateCommand()
    $i = 0
    $names = @()
    foreach ($c in $cols) {
        $p = "@p$i"; $names += $p
        $v = $Row[$c]; if ($null -eq $v) { $v = [DBNull]::Value }
        [void]$cmd.Parameters.AddWithValue($p, $v)
        $i++
    }
    $where = @($KeyCols | ForEach-Object { "T.[$_] = " + $names[[array]::IndexOf($cols, $_)] }) -join " AND "
    $cmd.CommandText = "INSERT INTO $Table (" + (@($cols | ForEach-Object { "[$_]" }) -join ", ") + ") SELECT " + ($names -join ", ") +
                       " WHERE NOT EXISTS (SELECT 1 FROM $Table AS T WHERE $where);"
    return $cmd.ExecuteNonQuery()
}

function Import-TankReportFile {
    param([string]$FilePath, $Conn)
    $lines = $null
    $res = @{ Status = "Failed"; Kind = $null; Site = $null; Read = 0; Inserted = 0; Repeats = 0; ErrorMessage = $null; StartTime = (Get-Date) }
    try {
        $lines = Get-PdfLines -Path $FilePath
        $rep = Read-TankReport -Lines $lines
        $res.Kind = $rep.Kind; $res.Site = $rep.Site
        if (-not $rep.Kind) { throw "Not a DELIVERY REPORT or INVENTORY REPORT (first line)." }
        if (-not $rep.Site) { throw ("Site not recognised (address city '{0}'): add it to `$SiteMap." -f $rep.City) }
        $file = [IO.Path]::GetFileName($FilePath)
        if ($rep.Kind -eq "Delivery") {
            foreach ($d in $rep.Deliveries) {
                $row = [ordered]@{ Site = $rep.Site }
                foreach ($k in $d.Keys) { $row[$k] = $d[$k] }
                $row.ReportTime = $(if ($rep.ReportTime) { $rep.ReportTime } else { [DBNull]::Value }); $row.SourceFile = $file
                $res.Read++
                Add-ImportDataDay $row.StartTime          # FeedRun DataFrom / DataTo (2026-12-02)
                $res.Inserted += Save-Row -Conn $Conn -Table "dbo.FuelTankDelivery" -KeyCols @("Site", "TankName", "StartTime") -Row $row
            }
        }
        else {
            foreach ($d in $rep.Readings) {
                $row = [ordered]@{ Site = $rep.Site }
                foreach ($k in $d.Keys) { $row[$k] = $d[$k] }
                $row.ReportTime = $(if ($rep.ReportTime) { $rep.ReportTime } else { [DBNull]::Value }); $row.SourceFile = $file
                $res.Read++
                Add-ImportDataDay $row.ReadingTime        # FeedRun DataFrom / DataTo (2026-12-02)
                $res.Inserted += Save-Row -Conn $Conn -Table "dbo.FuelTankInventory" -KeyCols @("Site", "TankName", "ReadingTime") -Row $row
            }
        }
        $res.Repeats = $res.Read - $res.Inserted
        $res.Status = $(if ($res.Read -eq 0) { "NoData" } else { "Success" })
    }
    catch {
        $res.ErrorMessage = $_.Exception.Message
        # the PDF's text next to the failed file, to see what it looked like
        if ($lines) {
            try { $lines | Set-Content -Path (Join-Path $ErrorPath ([IO.Path]::GetFileNameWithoutExtension($FilePath) + "_text.txt")) -Encoding UTF8 } catch { }
        }
    }
    return $res
}

# ----------------------------------------------------------------------------
# Main
# ----------------------------------------------------------------------------
if ($MyInvocation.InvocationName -eq '.') { return }

$exitCode   = 1
$connection = $null

try {
    Start-ImportTask
    Write-Log ("Input: {0} | Processed: {1} | Failed: {2} | Target: {3}/{4}" -f $InputPath, $ArchivePath, $ErrorPath, $SqlServer, $Database)

    if (-not (Test-Path $InputPath)) { throw "Input path not found: $InputPath" }
    if (-not (Test-Path $PdfToText)) { throw "pdftotext.exe not found at $PdfToText (Poppler for Windows, as used by Import-DriverPay.ps1, or pass -PdfToText)." }
    foreach ($p in @($ArchivePath, $ErrorPath)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()

    $files = @(Get-ChildItem -Path $InputPath -File -Filter *.pdf | Sort-Object LastWriteTime)
    Write-Log ("Files found: {0}" -f $files.Count)

    $results = New-Object System.Collections.Generic.List[object]
    $last = $null
    foreach ($file in $files) {
        $r = Import-TankReportFile -FilePath $file.FullName -Conn $connection
        $results.Add($r)
        if ($r.Status -eq "Failed") {
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $r.ErrorMessage) -Level ERROR
        }
        else {
            $last = @{ Name = $file.Name; LastWriteTime = $file.LastWriteTime }
            Write-Log ("{0}: {1} report, {2}: {3} row(s), {4} new, {5} already loaded." -f $file.Name, $r.Kind, $r.Site, $r.Read, $r.Inserted, $r.Repeats)
        }
        # move + one per-file log row (Intranet Import Schedule) + its FeedRun row (counts, SHA-256)
        $dest = $(if ($r.Status -eq "Failed") { $ErrorPath } else { $ArchivePath })
        $fileDetail = $(if ($r.Status -eq "Failed") { $r.ErrorMessage }
            else { "{0} report, {1}: {2} rows inserted, {3} duplicate" -f $r.Kind, $r.Site, $r.Inserted, $r.Repeats })
        $counts = $null
        if ($r.Status -ne "Failed") {
            $counts = @{ Received = $r.Read; Inserted = $r.Inserted; Updated = 0; Rejected = 0; Duplicate = $r.Repeats; Skipped = 0 }
        }
        [void](Complete-ImportFile -File $file -Folder $dest -Result $r.Status -Detail $fileDetail -Counts $counts -StartedAt $r.StartTime)
    }

    $failed = @($results | Where-Object { $_.Status -eq "Failed" })
    $sum = { param($p) $t = 0; foreach ($x in $results) { $t += [int]$x.$p }; $t }
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} ({1} failed). Rows: {2} new, {3} already loaded." -f $results.Count, $failed.Count, (& $sum "Inserted"), (& $sum "Repeats") })
    $exitCode = Complete-ImportTask -Message $message -Failed:($failed.Count -gt 0) `
        -FileName $(if ($last) { $last.Name } else { $null }) `
        -FileDate $(if ($last) { $last.LastWriteTime } else { $null }) `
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
