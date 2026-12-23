<#
.SYNOPSIS
    Downloads the E-MetroTel UCX's daily call records (CDR) and loads them into CnySQL1 / DBA (Task 33).

.DESCRIPTION
    Each run (scheduled daily at 05:00):
      1. Download: yesterday's CDR Report (all calls, all statuses) as C:\Imports\Phones\CDR_yyyy-MM-dd.csv, the date
         being the day the calls happened. Also any of the last -CatchUpDays days that isn't loaded yet (the PC was off,
         the UCX didn't answer). -Date re-pulls one day; -NoDownload skips this step.
      2. Import: every CDR_*.csv in -InputPath. Each file holds one whole day, so it REPLACES that day's rows in
         dbo.PhoneCall (the CSV has no unique call ID). A header-only file (no calls) is recorded as an empty day.
         Files move to Processed / Failed; one FeedRun row per file.

    The CSV (UCX CDR Report export):
      "Date","Source","Calling Number","Calling Name","DID","Ring Group","Destination","Src. Channel","Account Code",
      "Dst. Channel","Status","Duration",          <- every line ends with a comma (an empty 13th column)
    Date is yyyy-MM-dd HH:mm:ss; Duration is "7s" or "120s (2m 0s)". A ring group call has one line per extension it
    rang, all with the same Src. Channel (stored as CallKey). Worked out per line:
      Direction     Src. Channel SIP/... (the trunk) = Inbound; from an extension to the trunk / an outside number =
                    Outbound; to a * code = Feature; extension to extension = Internal
      Src/DstExtension  UCX/242@242-0000146c -> 242
      ExternalNumber    the outside number, 10 digits (the trunk's leading 9 and the country 1 removed)

    UCX login: Windows DPAPI file -UcxCredentialPath (made with -Setup), readable only by the Windows account that made
    it, on this PC: run -Setup as the account the scheduled task runs under. The password is never logged.
    The UCX has a self-signed certificate: certificate errors are accepted ONLY for -UcxHost (and, if -CertThumbprint
    is set, only for that certificate).

    Logging: the shared import module C:\Imports\Lib\CooneyImport.psm1 (Task status, file moves, the per-file log,
    FeedRun). TaskUser from C:\Imports\taskcred.xml; data as import_svc (C:\Imports\sqlcred.xml). No passwords here.

    *** REQUIRES ***
    - sql/01_PhoneCall.sql and sql/02_TaskHeader_Row_PhoneCdr.sql run on CnySQL1 / DBA.
    - C:\Imports\Lib\CooneyImport.psm1, C:\Imports\taskcred.xml, C:\Imports\sqlcred.xml (already there).
    - -Setup run once, as the scheduled task's account.

.EXAMPLE
    .\Import-PhoneCdr.ps1 -Setup                 # once, as the task account: save the UCX login
    .\Import-PhoneCdr.ps1                        # the scheduled run
    .\Import-PhoneCdr.ps1 -Date 2026-12-08       # re-pull and reload one day
    .\Import-PhoneCdr.ps1 -NoDownload            # only load the files already in the folder
#>

[CmdletBinding()]
param(
    [switch]$Setup,
    [Nullable[datetime]]$Date = $null,               # re-pull this one day (replaces it)
    [switch]$NoDownload,
    [int]$CatchUpDays = 7,                            # also fetch any of the last N days not loaded yet
    [string]$UcxHost     = "192.168.164.1",
    [string]$CertThumbprint = "",                     # optional: pin the UCX certificate
    [string]$UcxCredentialPath = "C:\Imports\ucxcred.xml",
    [string]$InputPath   = "C:\Imports\Phones",
    [string]$ArchivePath = "C:\Imports\Phones\Processed",
    [string]$ErrorPath   = "C:\Imports\Phones\Failed",
    [string]$ConfigPath  = "C:\Imports\sqlcred.xml",
    [string]$SqlServer   = "CnySQL1",
    [string]$Database    = "DBA",
    [string]$LibPath     = "C:\Imports\Lib\CooneyImport.psm1",     # shared import framework
    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"       # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# One-time setup: the UCX login, encrypted for this Windows account (no SQL, no logging)
# ----------------------------------------------------------------------------
if ($Setup) {
    $cred = Get-Credential -Message "UCX Supervisor login for the CDR export (read-only user)"
    if (-not $cred) { throw "No credential entered." }
    $dir = Split-Path -Parent $UcxCredentialPath
    if ($dir -and -not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
    $cred | Export-Clixml -Path $UcxCredentialPath
    Write-Host "Saved the encrypted UCX login to $UcxCredentialPath for $env:USERDOMAIN\$env:USERNAME."
    Write-Host "Only this Windows account can read it: the scheduled task must run as $env:USERDOMAIN\$env:USERNAME."
    return
}

# ----------------------------------------------------------------------------
# Task 33 (logging through CooneyImport)
# ----------------------------------------------------------------------------
$TaskNumber  = 33
$Description = "ImportPhoneCdr"

$Invariant = [System.Globalization.CultureInfo]::InvariantCulture
$Headers = @("Date", "Source", "Calling Number", "Calling Name", "DID", "Ring Group", "Destination", "Src. Channel",
             "Account Code", "Dst. Channel", "Status", "Duration")

if (-not (Test-Path -LiteralPath $LibPath)) { throw "Shared import module not found at $LibPath (copy imports\lib\CooneyImport.psm1 there)." }
Import-Module $LibPath -Force -DisableNameChecking
Initialize-ImportTask -TaskNumber $TaskNumber -Description $Description -TaskCredentialPath $TaskCredentialPath

# ----------------------------------------------------------------------------
# Download from the UCX
# ----------------------------------------------------------------------------
function Enable-UcxCertTrust {
    # Accept the UCX's self-signed certificate, for that host only (and only that cert if a thumbprint is given).
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    if (-not ('UcxCertTrust' -as [type])) {
        Add-Type -TypeDefinition @"
using System;
using System.Net;
using System.Net.Security;
using System.Security.Cryptography.X509Certificates;
public static class UcxCertTrust {
    private static string _host;
    private static string _thumb;
    public static void Enable(string host, string thumb) {
        _host = host;
        _thumb = (thumb ?? "").Replace(" ", "").ToUpperInvariant();
        ServicePointManager.ServerCertificateValidationCallback = Validate;
    }
    private static bool Validate(object sender, X509Certificate cert, X509Chain chain, SslPolicyErrors errors) {
        if (errors == SslPolicyErrors.None) return true;
        HttpWebRequest req = sender as HttpWebRequest;
        if (req == null || !string.Equals(req.RequestUri.Host, _host, StringComparison.OrdinalIgnoreCase)) return false;
        if (_thumb.Length == 0) return true;
        return cert != null && string.Equals(cert.GetCertHashString(), _thumb, StringComparison.OrdinalIgnoreCase);
    }
}
"@
    }
    [UcxCertTrust]::Enable($UcxHost, $CertThumbprint)
}

function Get-UcxCdrFiles {
    # Logs in once, downloads each day in $Days to $InputPath\CDR_yyyy-MM-dd.csv (a temp file moved into place, so the
    # import never sees half a file), logs out. Returns the number saved. A day that fails is a WARNING, not a stop.
    param([datetime[]]$Days)
    if ($Days.Count -eq 0) { return 0 }
    if (-not (Test-Path -LiteralPath $UcxCredentialPath)) {
        Write-Warning "UCX login file not found at ${UcxCredentialPath}: run Import-PhoneCdr.ps1 -Setup once, as the account this task runs under. Nothing downloaded."
        return 0
    }
    try { $cred = Import-Clixml -Path $UcxCredentialPath }
    catch {
        Write-Warning "UCX login file $UcxCredentialPath can't be read by $env:USERDOMAIN\$env:USERNAME (made by another account?): re-run -Setup as this account. Nothing downloaded."
        return 0
    }
    Enable-UcxCertTrust
    $base = "https://$UcxHost/index.php"
    $iwr = @{ UseBasicParsing = $true }
    $session = $null
    $saved = 0
    try {
        $null = Invoke-WebRequest -Uri $base -Method Get -SessionVariable session @iwr
        $body = @{ input_user = $cred.UserName; input_pass = $cred.GetNetworkCredential().Password; submit_login = "" }
        $login = Invoke-WebRequest -Uri $base -Method Post -Body $body -WebSession $session @iwr
        if ($login.Content -match 'name="input_pass"') {
            Write-Warning "UCX login failed (the login page came back): check the user and password, then re-run -Setup. Nothing downloaded."
            return 0
        }
        foreach ($day in $Days) {
            $tmp = $null
            try {
                $d = $day.ToString("dd MMM yyyy", $Invariant).Replace(" ", "+")         # 11+Dec+2026
                $url = $base + "?menu=cdrreport&date_start=$d&date_end=$d&field_name=dst&field_pattern=&status=ALL&ringgroup=&exportcsv=yes&rawmode=yes"
                $name = "CDR_{0}.csv" -f $day.ToString("yyyy-MM-dd", $Invariant)
                $tmp = Join-Path $InputPath ("download_{0}.tmp" -f [guid]::NewGuid().ToString("N"))
                Invoke-WebRequest -Uri $url -Method Get -WebSession $session -OutFile $tmp @iwr
                $head = (Get-Content -LiteralPath $tmp -TotalCount 3 -ErrorAction SilentlyContinue) -join "`n"
                if ([string]::IsNullOrWhiteSpace($head)) { throw "the download was empty (not even a header row)" }
                if ($head -match '<html|<!DOCTYPE|<head|<body') { throw "the UCX sent a web page, not a CSV (session expired or the user lacks the CDR Report permission)" }
                if ($head -notmatch '^\W*"?Date"?,') { throw "the file doesn't start with the CDR Report header" }
                $lines = @(Get-Content -LiteralPath $tmp).Count
                Move-Item -LiteralPath $tmp -Destination (Join-Path $InputPath $name) -Force
                $tmp = $null
                Write-Log ("Downloaded {0} ({1} call line(s))." -f $name, [Math]::Max(0, $lines - 1))
                $saved++
            }
            catch { Write-Warning ("UCX download for {0:yyyy-MM-dd} failed: {1}" -f $day, $_.Exception.Message) }
            finally { if ($tmp -and (Test-Path -LiteralPath $tmp)) { Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue } }
        }
    }
    catch { Write-Warning ("UCX not reachable at {0}: {1}" -f $UcxHost, $_.Exception.Message) }
    finally {
        if ($session) { try { $null = Invoke-WebRequest -Uri ($base + "?logout=yes") -Method Get -WebSession $session @iwr } catch { } }
    }
    return $saved
}

# ----------------------------------------------------------------------------
# Reading a CDR file
# ----------------------------------------------------------------------------
function Get-Extension {
    # UCX/242@242-0000146c -> 242; SIP/Digium_Gateway-000006bb -> $null
    param([string]$Channel)
    if ($Channel -match '^(?:UCX|SIP|PJSIP|IAX2)/(\d{2,6})(?:[@-]|$)') { return $Matches[1] }
    return $null
}

function Get-ExternalNumber {
    # 95193492233 -> 5193492233; 916135516994 -> 6135516994; 6138857327 -> 6138857327; 9Anonymous -> $null
    param([string]$Number)
    $n = ($Number -replace '[^\d]', '')
    if ($n.Length -eq 0) { return $null }
    if ($n.Length -ge 11 -and $n.StartsWith("9")) { $n = $n.Substring(1) }          # trunk access 9
    if ($n.Length -eq 11 -and $n.StartsWith("1")) { $n = $n.Substring(1) }          # country code
    if ($n.Length -lt 7) { return $null }                                            # an extension, not a phone number
    if ($n.Length -gt 20) { $n = $n.Substring(0, 20) }
    return $n
}

function Read-CdrFile {
    # Returns @{ Day; Rows (DataTable); Read; Rejected }
    param([System.IO.FileInfo]$File)
    Add-Type -AssemblyName Microsoft.VisualBasic
    $day = $null
    if ($File.Name -match '(\d{4}-\d{2}-\d{2})') {
        $d = [datetime]::MinValue
        if ([datetime]::TryParseExact($Matches[1], "yyyy-MM-dd", $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { $day = $d.Date }
    }

    $t = New-Object System.Data.DataTable
    foreach ($c in @(@("CdrDate", [datetime]), @("CallTime", [datetime]), @("Source", [string]), @("CallingNumber", [string]),
                     @("CallingName", [string]), @("DID", [string]), @("RingGroup", [string]), @("Destination", [string]),
                     @("SrcChannel", [string]), @("AccountCode", [string]), @("DstChannel", [string]), @("Status", [string]),
                     @("DurationSec", [int]), @("CallKey", [string]), @("Direction", [string]), @("SrcExtension", [string]),
                     @("DstExtension", [string]), @("ExternalNumber", [string]), @("SourceFile", [string]), @("SourceRow", [int]))) {
        [void]$t.Columns.Add($c[0], $c[1])
    }

    $p = New-Object Microsoft.VisualBasic.FileIO.TextFieldParser($File.FullName, [System.Text.Encoding]::UTF8)
    $read = 0; $rejected = 0; $rowNo = 0
    $parsed = New-Object System.Collections.Generic.List[object]
    try {
        $p.TextFieldType = [Microsoft.VisualBasic.FileIO.FieldType]::Delimited
        $p.SetDelimiters(",")
        $p.HasFieldsEnclosedInQuotes = $true
        if ($p.EndOfData) { throw "The file is empty (no header row)." }
        $hdr = @($p.ReadFields() | ForEach-Object { $_.Trim() })
        $col = @{}
        for ($i = 0; $i -lt $hdr.Count; $i++) { if ($hdr[$i] -and -not $col.ContainsKey($hdr[$i])) { $col[$hdr[$i]] = $i } }
        $missing = @($Headers | Where-Object { -not $col.ContainsKey($_) })
        if ($missing.Count) { throw ("Not a UCX CDR Report export: column(s) {0} missing. Header: {1}" -f ($missing -join ", "), ($hdr -join ",")) }

        while (-not $p.EndOfData) {
            $rowNo++
            $line = $p.ReadFields()
            if ($null -eq $line -or (@($line | Where-Object { $_ }).Count -eq 0)) { continue }       # blank line
            $read++
            $get = { param($n) $i = $col[$n]; if ($i -lt $line.Count) { ([string]$line[$i]).Trim() } else { "" } }
            $when = [datetime]::MinValue
            if (-not [datetime]::TryParseExact((& $get "Date"), "yyyy-MM-dd HH:mm:ss", $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$when)) {
                $rejected++
                Add-RowException -SourceRow ($rowNo + 1) -FieldName "Date" -OriginalValue (& $get "Date") -ErrorCode "BAD_DATE" `
                    -ErrorText "Call date/time not yyyy-MM-dd HH:mm:ss" -OriginalLine ($line -join ",")
                continue
            }
            $dur = $null
            if ((& $get "Duration") -match '^(\d+)\s*s') { $dur = [int]$Matches[1] }
            $parsed.Add(@{ When = $when; Row = $rowNo + 1; Dur = $dur
                           Src = (& $get "Source"); CallingNumber = (& $get "Calling Number"); CallingName = (& $get "Calling Name")
                           DID = (& $get "DID"); RingGroup = (& $get "Ring Group"); Destination = (& $get "Destination")
                           SrcChannel = (& $get "Src. Channel"); AccountCode = (& $get "Account Code")
                           DstChannel = (& $get "Dst. Channel"); Status = (& $get "Status").ToUpperInvariant() })
        }
    }
    finally { $p.Close() }

    if (-not $day) {
        # no date in the file name: the calls' own day (a file holds one day)
        if ($parsed.Count -eq 0) { throw "No date in the file name (CDR_yyyy-MM-dd.csv) and no calls to take it from." }
        $day = ($parsed | ForEach-Object { $_.When.Date } | Sort-Object | Select-Object -First 1)
    }
    $other = @($parsed | Where-Object { $_.When.Date -ne $day }).Count
    if ($other -gt 0) { Write-Warning ("{0}: {1} call line(s) dated outside {2:yyyy-MM-dd}; loaded under that day." -f $File.Name, $other, $day) }

    foreach ($x in $parsed) {
        $srcExt = Get-Extension $x.SrcChannel
        $dstExt = Get-Extension $x.DstChannel
        $fromTrunk = ($x.SrcChannel -match '^(SIP|PJSIP|DAHDI|IAX2)/' -and -not $srcExt)
        $toTrunk   = ($x.DstChannel -match '^(SIP|PJSIP|DAHDI|IAX2)/' -and -not $dstExt)
        $direction = $(if ($fromTrunk) { "Inbound" }
                       elseif ($x.Destination.StartsWith("*")) { "Feature" }
                       elseif ($toTrunk -or ($x.Destination -replace '[^\d]', '').Length -ge 7) { "Outbound" }
                       elseif ($srcExt) { "Internal" }
                       else { "Other" })
        $ext = $(if ($direction -eq "Inbound") { Get-ExternalNumber $x.CallingNumber }
                 elseif ($direction -eq "Outbound") { Get-ExternalNumber $x.Destination }
                 else { $null })
        $key = $(if ($x.SrcChannel) { $x.SrcChannel } else { "row{0}" -f $x.Row })
        $r = $t.NewRow()
        $r.CdrDate = $day; $r.CallTime = $x.When
        $cut = { param($v, $n) if ([string]::IsNullOrEmpty($v)) { [DBNull]::Value } elseif ($v.Length -gt $n) { $v.Substring(0, $n) } else { $v } }
        $r.Source = & $cut $x.Src 40; $r.CallingNumber = & $cut $x.CallingNumber 40; $r.CallingName = & $cut $x.CallingName 100
        $r.DID = & $cut $x.DID 20; $r.RingGroup = & $cut $x.RingGroup 60; $r.Destination = & $cut $x.Destination 40
        $r.SrcChannel = & $cut $x.SrcChannel 100; $r.AccountCode = & $cut $x.AccountCode 40; $r.DstChannel = & $cut $x.DstChannel 100
        $r.Status = $(if ($x.Status) { & $cut $x.Status 20 } else { "UNKNOWN" })
        $r.DurationSec = $(if ($null -ne $x.Dur) { $x.Dur } else { [DBNull]::Value })
        $r.CallKey = & $cut $key 100; $r.Direction = $direction
        $r.SrcExtension = $(if ($srcExt) { $srcExt } else { [DBNull]::Value })
        $r.DstExtension = $(if ($dstExt) { $dstExt } else { [DBNull]::Value })
        $r.ExternalNumber = $(if ($ext) { $ext } else { [DBNull]::Value })
        $r.SourceFile = $File.Name; $r.SourceRow = $x.Row
        $t.Rows.Add($r)
    }
    return @{ Day = $day; Rows = $t; Read = $read; Rejected = $rejected }
}

function Import-CdrFile {
    # Replaces the file's day in dbo.PhoneCall (one transaction) and records it in dbo.PhoneCallDay.
    param([System.IO.FileInfo]$File, $Conn)
    $res = @{ Status = "Failed"; Day = $null; Read = 0; Inserted = 0; Rejected = 0; Replaced = 0; ErrorMessage = $null; StartTime = (Get-Date) }
    $tran = $null
    try {
        $f = Read-CdrFile -File $File
        $res.Day = $f.Day; $res.Read = $f.Read; $res.Rejected = $f.Rejected
        Add-ImportDataDay $f.Day                         # FeedRun DataFrom / DataTo: the day, calls or not

        $tran = $Conn.BeginTransaction()
        $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran; $cmd.CommandTimeout = 300
        $cmd.CommandText = "DELETE FROM dbo.PhoneCall WHERE CdrDate = @d;"
        [void]$cmd.Parameters.AddWithValue("@d", $f.Day)
        $res.Replaced = $cmd.ExecuteNonQuery()

        if ($f.Rows.Rows.Count -gt 0) {
            $bc = New-Object System.Data.SqlClient.SqlBulkCopy($Conn, [System.Data.SqlClient.SqlBulkCopyOptions]::CheckConstraints, $tran)
            $bc.DestinationTableName = "dbo.PhoneCall"
            $bc.BulkCopyTimeout = 300
            foreach ($c in $f.Rows.Columns) { [void]$bc.ColumnMappings.Add($c.ColumnName, $c.ColumnName) }
            $bc.WriteToServer($f.Rows)
            $bc.Close()
        }
        $res.Inserted = $f.Rows.Rows.Count

        $cmd2 = $Conn.CreateCommand(); $cmd2.Transaction = $tran
        $cmd2.CommandText = @"
IF EXISTS (SELECT 1 FROM dbo.PhoneCallDay WHERE CdrDate = @d)
    UPDATE dbo.PhoneCallDay SET Calls = @n, SourceFile = @f, LoadedAt = GETDATE(), Loads = Loads + 1 WHERE CdrDate = @d;
ELSE
    INSERT INTO dbo.PhoneCallDay (CdrDate, Calls, SourceFile) VALUES (@d, @n, @f);
"@
        [void]$cmd2.Parameters.AddWithValue("@d", $f.Day)
        [void]$cmd2.Parameters.AddWithValue("@n", $res.Inserted)
        [void]$cmd2.Parameters.AddWithValue("@f", $File.Name)
        [void]$cmd2.ExecuteNonQuery()
        $tran.Commit(); $tran = $null

        $res.Status = $(if ($res.Inserted -eq 0) { "NoData" } else { "Success" })
    }
    catch {
        $res.ErrorMessage = $_.Exception.Message
        if ($tran) { try { $tran.Rollback() } catch { } }
    }
    return $res
}

function Get-LoadedDays {
    param($Conn, [datetime]$From)
    $days = @{}
    $cmd = $Conn.CreateCommand()
    $cmd.CommandText = "SELECT CdrDate FROM dbo.PhoneCallDay WHERE CdrDate >= @f;"
    [void]$cmd.Parameters.AddWithValue("@f", $From)
    $rd = $cmd.ExecuteReader()
    try { while ($rd.Read()) { $days[$rd.GetDateTime(0).ToString("yyyy-MM-dd")] = $true } } finally { $rd.Close() }
    return $days
}

# ----------------------------------------------------------------------------
# Main
# ----------------------------------------------------------------------------
if ($MyInvocation.InvocationName -eq '.') { return }

$exitCode   = 1
$connection = $null

try {
    Start-ImportTask
    Write-Log ("Input: {0} | Processed: {1} | Failed: {2} | UCX: {3} | Target: {4}/{5}" -f $InputPath, $ArchivePath, $ErrorPath, $UcxHost, $SqlServer, $Database)
    foreach ($p in @($InputPath, $ArchivePath, $ErrorPath)) { if (-not (Test-Path -LiteralPath $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()

    # 1. Download
    if (-not $NoDownload) {
        $want = @()
        if ($Date) { $want = @(([datetime]$Date).Date) }
        else {
            $yesterday = (Get-Date).Date.AddDays(-1)
            $loaded = Get-LoadedDays -Conn $connection -From $yesterday.AddDays(1 - [Math]::Max(1, $CatchUpDays))
            $waiting = @{}
            foreach ($f in @(Get-ChildItem -LiteralPath $InputPath -File -Filter "CDR_*.csv")) {
                if ($f.Name -match '(\d{4}-\d{2}-\d{2})') { $waiting[$Matches[1]] = $true }
            }
            for ($i = [Math]::Max(1, $CatchUpDays) - 1; $i -ge 0; $i--) {
                $d = $yesterday.AddDays(-$i)
                $k = $d.ToString("yyyy-MM-dd")
                if (-not $loaded.ContainsKey($k) -and -not $waiting.ContainsKey($k)) { $want += $d }
            }
        }
        if ($want.Count) {
            Write-Log ("Downloading from the UCX: {0}" -f (($want | ForEach-Object { $_.ToString("yyyy-MM-dd") }) -join ", "))
            [void](Get-UcxCdrFiles -Days $want)
        }
        else { Write-Log "Download: the last $CatchUpDays day(s) are already loaded." }
    }

    # 2. Import (oldest day first)
    $files = @(Get-ChildItem -LiteralPath $InputPath -File -Filter "CDR_*.csv" | Sort-Object Name)
    Write-Log ("Files found: {0}" -f $files.Count)

    $results = New-Object System.Collections.Generic.List[object]
    $last = $null
    foreach ($file in $files) {
        $r = Import-CdrFile -File $file -Conn $connection
        $results.Add($r)
        if ($r.Status -eq "Failed") {
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $r.ErrorMessage) -Level ERROR
            $detail = $r.ErrorMessage
        }
        else {
            $last = @{ Name = $file.Name; LastWriteTime = $file.LastWriteTime }
            $detail = "{0:yyyy-MM-dd}: {1} call line(s) loaded" -f $r.Day, $r.Inserted
            if ($r.Rejected) { $detail += ", $($r.Rejected) rejected" }
            if ($r.Replaced) { $detail += " (replaced $($r.Replaced) loaded before)" }
            if ($r.Rejected) { Write-Warning ("{0}: {1} line(s) rejected (bad date); see the import's rejected rows." -f $file.Name, $r.Rejected) }
            Write-Log ("{0}: {1}." -f $file.Name, $detail)
        }
        $counts = $null
        if ($r.Status -ne "Failed") {
            $counts = @{ Received = $r.Read; Inserted = $r.Inserted; Updated = 0; Rejected = $r.Rejected; Duplicate = 0; Skipped = 0 }
        }
        $dest = $(if ($r.Status -eq "Failed") { $ErrorPath } else { $ArchivePath })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $r.Status -Detail $detail -Counts $counts -StartedAt $r.StartTime)
    }

    # 3. Caller names from the driver list (dbo.PhoneContact, 03_PhoneContact.sql): rebuilt every run so a phone
    #    number added to DriverAssetInfo names its calls, old ones too. A failure here is a warning only.
    try {
        $rc = $connection.CreateCommand()
        $rc.CommandTimeout = 120
        $rc.CommandText = "IF OBJECT_ID('dbo.usp_PhoneContactRefresh', 'P') IS NOT NULL EXEC dbo.usp_PhoneContactRefresh;"
        $rd = $rc.ExecuteReader()
        try { if ($rd.Read()) { Write-Log ("Caller names: {0} ({1} driver number(s), {2} learned from caller ID)." -f $rd.GetValue(0), $rd.GetValue(1), $(if ($rd.FieldCount -gt 2) { $rd.GetValue(2) } else { 0 })) } } finally { $rd.Close() }
    }
    catch { Write-Warning ("Caller name refresh (usp_PhoneContactRefresh) failed: {0}" -f $_.Exception.Message) }

    $failed = @($results | Where-Object { $_.Status -eq "Failed" })
    $lines = 0; foreach ($x in $results) { $lines += [int]$x.Inserted }
    $message = $(if ($results.Count -eq 0) { "No CDR files to import." } else {
        "Days: {0} ({1} failed). Call lines loaded: {2}." -f $results.Count, $failed.Count, $lines })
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
