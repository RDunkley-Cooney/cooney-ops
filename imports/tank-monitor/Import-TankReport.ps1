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

    Logging: shared Task framework, same helpers as Import-FuelYard.ps1 / Import-GateData.ps1. Data as import_svc.

    *** REQUIRES ***
    - 01_FuelTank_Tables.sql and 02_TaskHeader_Row_TankReport.sql run on CnySQL1 / DBA.
    - pdftotext.exe at -PdfToText.
    - $TaskSqlPassword set to the real TaskUser password.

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
    [string]$Database    = "DBA"
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task logging configuration
# ----------------------------------------------------------------------------
$TaskNumber      = 32
$Description     = "ImportTankReport"
$ServerName      = $env:COMPUTERNAME
if (-not $ServerName) { $ServerName = [Environment]::MachineName }
$TaskSqlServer   = "SQL1"
$TaskSqlDatabase = "DBA"
$TaskSqlUser     = "TaskUser"
$TaskSqlPassword = "Password"       # *** REPLACE with the real TaskUser password ***

$script:TaskSqlEnabled  = $false
$script:TaskConnection  = $null
$script:TaskSqlMessages = New-Object System.Collections.Generic.List[string]
$script:TaskSqlFailures = 0
$script:WarningCount    = 0
$script:ErrorCount      = 0
$IP = $null

$Invariant = [System.Globalization.CultureInfo]::InvariantCulture

# City on the report's address block -> Site stored. Add yards here as their tank monitors start sending.
$SiteMap = [ordered]@{
    "BRANTFORD"  = "BRANTFORD"
    "BELLEVILLE" = "BELLEVILLE"
    "TORONTO"    = "TORONTO"
}

# ----------------------------------------------------------------------------
# Credential / Task framework helpers (copied from Import-GateData.ps1)
# ----------------------------------------------------------------------------
function Get-ImportCredential {
    param([string]$Path)
    if (-not (Test-Path $Path)) { throw "Credential file not found at $Path (import_svc, Export-Clixml)." }
    return Import-Clixml -Path $Path
}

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
    param([object]$Value)
    if ($null -eq $Value -or $Value -eq [DBNull]::Value) { return "NULL" }
    return "'" + ([datetime]$Value).ToString("yyyy-MM-ddTHH:mm:ss", [System.Globalization.CultureInfo]::InvariantCulture) + "'"
}

function Get-TaskConnection {
    if ($null -eq $script:TaskConnection) {
        $cs = "Server=$TaskSqlServer;Database=$TaskSqlDatabase;User Id=$TaskSqlUser;Password=$TaskSqlPassword;Connect Timeout=15;Application Name=$Description"
        $script:TaskConnection = New-Object System.Data.SqlClient.SqlConnection($cs)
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

function Execute-Sql {
    param([string]$Query)
    $conn = Get-TaskConnection
    $script:TaskSqlMessages.Clear()
    $cmd = $conn.CreateCommand()
    $cmd.CommandText = $Query
    $cmd.CommandTimeout = 120
    [void]$cmd.ExecuteNonQuery()
    return @($script:TaskSqlMessages | ForEach-Object { [string]$_ })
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
            Microsoft.PowerShell.Utility\Write-Warning "SQL logging failed: $($_.Exception.Message)"
            if ($script:TaskSqlFailures -ge 3) {
                $script:TaskSqlEnabled = $false
                Microsoft.PowerShell.Utility\Write-Warning "SQL logging disabled for the rest of this run; remaining lines go to the console only."
            }
        }
    }
}

function Write-Warning {
    param([Parameter(Position = 0)][string]$Message)
    Write-Log -Message $Message -Level WARNING
}

function Write-TaskDetail {
    param([string]$Step, [string]$Duration)
    Execute-Sql ("EXEC dbo.InsertTaskDetailRecord {0}, {1}, {2}, {3}, {4}, {5};" -f `
        $TaskNumber, (SqlStr $ServerName), (SqlStr $IP), (SqlStr $Step), (SqlStr $Duration), (SqlStr $Description)) | Out-Null
}

function Set-TaskHeaderStatus {
    param([string]$Status, [string]$Message, [string]$FileName, [object]$FileDate, [int]$FileCount, [datetime]$RunStamp)
    if ($Message -and $Message.Length -gt 4000) { $Message = $Message.Substring(0, 3997) + "..." }
    Execute-Sql ("EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = {0}, @Status = {1}, @Message = {2}, @FileName = {3}, @FileDate = {4}, @FileCount = {5}, @RunStamp = {6};" -f `
        $TaskNumber, (SqlStr $Status), (SqlStr $Message), (SqlStr $FileName), (SqlDate $FileDate), $FileCount, (SqlDate $RunStamp)) | Out-Null
}

function Format-Duration {
    param([TimeSpan]$Span)
    return "{0:00}:{1:00}:{2:00}.{3:00}" -f [Math]::Floor($Span.TotalHours), $Span.Minutes, $Span.Seconds, [Math]::Floor($Span.Milliseconds / 10)
}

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
    $res = @{ Status = "Failed"; Kind = $null; Site = $null; Read = 0; Inserted = 0; Repeats = 0; ErrorMessage = $null }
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
                $res.Inserted += Save-Row -Conn $Conn -Table "dbo.FuelTankDelivery" -KeyCols @("Site", "TankName", "StartTime") -Row $row
            }
        }
        else {
            foreach ($d in $rep.Readings) {
                $row = [ordered]@{ Site = $rep.Site }
                foreach ($k in $d.Keys) { $row[$k] = $d[$k] }
                $row.ReportTime = $(if ($rep.ReportTime) { $rep.ReportTime } else { [DBNull]::Value }); $row.SourceFile = $file
                $res.Read++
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
            $last = $file
            Write-Log ("{0}: {1} report, {2}: {3} row(s), {4} new, {5} already loaded." -f $file.Name, $r.Kind, $r.Site, $r.Read, $r.Inserted, $r.Repeats)
        }
        $dest = $(if ($r.Status -eq "Failed") { $ErrorPath } else { $ArchivePath })
        $destName = "{0}_{1}" -f [datetime]::Now.ToString("yyyyMMdd_HHmmss"), ($file.Name -replace '^(\d{8}_\d{6}_)+', '')
        try { Move-Item -Path $file.FullName -Destination (Join-Path $dest $destName) -Force }
        catch { Write-Warning "Could not move $($file.Name) to $dest`: $($_.Exception.Message)" }
    }

    $failed = @($results | Where-Object { $_.Status -eq "Failed" })
    $sum = { param($p) $t = 0; foreach ($x in $results) { $t += [int]$x.$p }; $t }
    $status = $(if ($failed.Count -gt 0 -or $script:ErrorCount -gt 0) { "FAILED" } elseif ($script:WarningCount -gt 0) { "WARNING" } else { "OK" })
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} ({1} failed). Rows: {2} new, {3} already loaded." -f $results.Count, $failed.Count, (& $sum "Inserted"), (& $sum "Repeats") })

    Set-TaskHeaderStatus -Status $status -Message $message -FileName $(if ($last) { $last.Name } else { $null }) `
        -FileDate $(if ($last) { $last.LastWriteTime } else { $null }) -FileCount $results.Count -RunStamp $RunStamp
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
