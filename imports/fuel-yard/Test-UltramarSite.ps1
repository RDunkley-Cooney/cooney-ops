<#
.SYNOPSIS
    One-off test (2026-12-27): does the Ultramar card site (pipelinecommercial.com) let a script on this PC open its
    sign-in page?

.DESCRIPTION
    Opens the public pages only, first with a plain web request, then with Microsoft Edge in the background (its own
    temporary profile, not yours). It never asks for, reads or sends a user name or password, and changes nothing on the site.
    Lists each page's links and form fields (names only, no values), which is what a sign-in script would need.
    Writes the same text to -OutPath\UltramarTest.txt, and Edge's picture of the page to UltramarTest.png.
    Nothing is loaded into SQL. Works in PowerShell 5.1.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File C:\PS1\Test-UltramarSite.ps1
#>
[CmdletBinding()]
param(
    [string]$Url      = "https://www.pipelinecommercial.com/",
    [string]$OutPath  = "C:\Imports\FuelYard\UltramarTest",
    [string]$EdgePath = "",                                     # blank: look in the usual places
    [int]$TimeoutSec  = 45
)

$ErrorActionPreference = "Stop"
$ProgressPreference    = "SilentlyContinue"
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

if (-not (Test-Path $OutPath)) { New-Item -ItemType Directory -Path $OutPath -Force | Out-Null }
$report = Join-Path $OutPath "UltramarTest.txt"
Set-Content -Path $report -Value ("Ultramar site test, {0:yyyy-MM-dd HH:mm}" -f (Get-Date)) -Encoding UTF8

function Say([string]$Text) { Write-Host $Text; Add-Content -Path $report -Value $Text -Encoding UTF8 }

# web addresses can carry session codes: long values after the ? are hidden
function Hide-Codes([string]$Address) { [regex]::Replace($Address, '(?i)(=|;jsessionid=)[^&;#?]{13,}', '$1(hidden)') }

function Get-Attr([string]$Tag, [string]$Name) {
    $m = [regex]::Match($Tag, '(?is)\s' + $Name + '\s*=\s*(?:"([^"]*)"|''([^'']*)''|([^\s>]+))')
    if (-not $m.Success) { return "" }
    [Net.WebUtility]::HtmlDecode($m.Groups[1].Value + $m.Groups[2].Value + $m.Groups[3].Value).Trim()
}

function Get-PageLinks([string]$Html) {
    foreach ($m in [regex]::Matches($Html, '(?is)(<a\s[^>]*>)(.*?)</a>')) {
        $text = [Net.WebUtility]::HtmlDecode([regex]::Replace($m.Groups[2].Value, '<[^>]+>', ' '))
        New-Object PSObject -Property @{ Text = [regex]::Replace($text, '\s+', ' ').Trim(); Href = (Get-Attr $m.Groups[1].Value 'href') }
    }
}

function Show-Page([string]$Html) {
    $t = [regex]::Match($Html, '(?is)<title[^>]*>(.*?)</title>').Groups[1].Value.Trim()
    Say ("  Title: {0}   Size: {1} characters" -f $t, $Html.Length)
    foreach ($m in [regex]::Matches($Html, '(?is)<form\b[^>]*>')) { Say ("  Form: sends to '{0}'" -f (Hide-Codes (Get-Attr $m.Value 'action'))) }
    foreach ($m in [regex]::Matches($Html, '(?is)<(input|button|select)\b[^>]*>')) {
        Say ("  Field: {0} type='{1}' name='{2}' id='{3}'" -f $m.Groups[1].Value.ToLower(), (Get-Attr $m.Value 'type'), (Get-Attr $m.Value 'name'), (Get-Attr $m.Value 'id'))
    }
    foreach ($l in @(Get-PageLinks $Html | Select-Object -First 25)) { Say ("  Link: '{0}' -> {1}" -f $l.Text, (Hide-Codes $l.Href)) }
    foreach ($m in [regex]::Matches($Html, '(?is)<i?frame\b[^>]*>')) { Say ("  Frame: {0}" -f (Hide-Codes (Get-Attr $m.Value 'src'))) }
    if ($Html -match '(?i)captcha|turnstile|cf-challenge|are you a robot') { Say "  NOTE: the page mentions a robot check" }
}

function Open-Page([string]$Address, $Session) {
    $status = 0; $html = ""; $final = $Address
    try {
        $r = Invoke-WebRequest -Uri $Address -WebSession $Session -UseBasicParsing -TimeoutSec $TimeoutSec
        $status = [int]$r.StatusCode
        $html = [string]$r.Content
        if ($r.BaseResponse.ResponseUri) { $final = $r.BaseResponse.ResponseUri.AbsoluteUri }
        elseif ($r.BaseResponse.RequestMessage) { $final = $r.BaseResponse.RequestMessage.RequestUri.AbsoluteUri }
    }
    catch {
        if ($_.Exception.Response) { $status = [int]$_.Exception.Response.StatusCode }
        Say ("  Failed: {0}" -f $_.Exception.Message)
    }
    Say ("  Status: {0}   Page: {1}" -f $status, (Hide-Codes $final))
    New-Object PSObject -Property @{ Status = $status; Html = $html; Url = $final }
}

# 1. plain web request, then the English link
Say ""; Say "1. PLAIN REQUEST"
$session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
$page = Open-Page $Url $session
$plainOk = ($page.Status -eq 200)
$target = $Url
if ($plainOk) {
    Show-Page $page.Html
    $en = @(Get-PageLinks $page.Html | Where-Object { $_.Text -match '(?i)english' -and $_.Href -and $_.Href -notmatch '(?i)^(#|javascript:)' })
    if ($en.Count -gt 0) {
        $target = (New-Object Uri((New-Object Uri($page.Url)), $en[0].Href)).AbsoluteUri
        Say ""; Say "   ENGLISH PAGE"
        $page = Open-Page $target $session
        if ($page.Status -eq 200) { Show-Page $page.Html }
    }
    else { Say "  No plain 'English' link found (it may be a button or a picture)." }
}

# 2. the same page in Edge, in the background
Say ""; Say "2. EDGE IN THE BACKGROUND"
if (-not $EdgePath) {
    $EdgePath = @("${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe", "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe") |
        Where-Object { Test-Path $_ } | Select-Object -First 1
}
$edgeHtml = ""
if (-not $EdgePath) { Say "  Edge not found on this PC." }
else {
    $work = Join-Path ([IO.Path]::GetTempPath()) ("UltramarTest_" + [guid]::NewGuid().ToString("N"))
    New-Item -ItemType Directory -Path $work | Out-Null
    $png = Join-Path $OutPath "UltramarTest.png"
    if (Test-Path $png) { Remove-Item $png }
    try {
        # one run for the page's content, one for its picture
        foreach ($what in @("--dump-dom", ('--screenshot="{0}"' -f $png))) {
            $out = Join-Path $work "out.txt"
            $edgeArgs = @("--headless", "--disable-gpu", "--no-first-run", "--window-size=1200,900", "--virtual-time-budget=8000",
                ('--user-data-dir="{0}"' -f (Join-Path $work "profile")), $what, ('"{0}"' -f $target))
            $p = Start-Process -FilePath $EdgePath -ArgumentList $edgeArgs -PassThru -RedirectStandardOutput $out -RedirectStandardError (Join-Path $work "err.txt")
            if (-not $p.WaitForExit($TimeoutSec * 1000)) { $p.Kill(); Say ("  Edge did not finish in {0} seconds; stopped." -f $TimeoutSec) }
            if ($what -eq "--dump-dom") { $edgeHtml = [string](Get-Content -Path $out -Raw -Encoding UTF8) }
        }
        if ($edgeHtml.Trim()) { Show-Page $edgeHtml } else { Say "  Edge returned no page." }
        if (Test-Path $png) { Say ("  Picture: {0}" -f $png) }
    }
    catch { Say ("  Failed: {0}" -f $_.Exception.Message) }
    finally { Start-Sleep -Seconds 1; Remove-Item -Path $work -Recurse -Force -ErrorAction SilentlyContinue }
}
$edgeOk = ($edgeHtml.Trim() -ne "") -and ($edgeHtml -notmatch '(?i)<title>[^<]*(403|forbidden|access denied|blocked)') -and ($edgeHtml -notmatch '(?i)id="main-frame-error"')

Say ""; Say "RESULT"
Say ("  Plain request: {0}" -f $(if ($plainOk) { "page opened" } else { "REFUSED or failed" }))
Say ("  Edge:          {0}" -f $(if ($edgeOk) { "page opened (check the picture)" } else { "REFUSED or failed" }))
Say ("  Saved in {0}" -f $report)
