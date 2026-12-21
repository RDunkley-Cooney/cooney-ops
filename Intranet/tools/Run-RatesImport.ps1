<#
 Converts the Customer Rates workbook into a SQL import script. Runs entirely on this computer; nothing is uploaded.

 Put this file next to rates_import.py, then:
     .\Run-RatesImport.ps1 -Workbook "C:\path\Rates for All.xlsx"
     .\Run-RatesImport.ps1 -Workbook "C:\path\Rates for All.xlsx" -Redact      (summary shows sheet numbers, not customer names)

 It writes 256_Import-CustomerRates.sql next to the workbook. Open that in SSMS (database DBA) and run it AFTER sql/255.
 If scripts are blocked:  powershell -ExecutionPolicy Bypass -File .\Run-RatesImport.ps1 -Workbook "..."
#>
param(
    [Parameter(Mandatory = $true)][string]$Workbook,
    [switch]$Redact
)
$ErrorActionPreference = 'Stop'

$script = Join-Path $PSScriptRoot 'rates_import.py'
if (-not (Test-Path $script)) { throw "rates_import.py must be in the same folder as this script ($PSScriptRoot)." }
if (-not (Test-Path $Workbook)) { throw "Workbook not found: $Workbook" }
$Workbook = (Resolve-Path $Workbook).Path

# find Python (py launcher first, then python)
$py = $null
foreach ($c in @('py', 'python', 'python3')) { if (Get-Command $c -ErrorAction SilentlyContinue) { $py = $c; break } }
if (-not $py) { throw 'Python 3 was not found. Install it from python.org (tick "Add to PATH"), then run this again.' }

# make sure openpyxl is present
& $py -c "import openpyxl" 2>$null
if ($LASTEXITCODE -ne 0) {
    Write-Host 'Installing openpyxl (one time)...'
    & $py -m pip install --quiet openpyxl
    if ($LASTEXITCODE -ne 0) { throw 'Could not install openpyxl. Run:  pip install openpyxl' }
}

$out = Join-Path (Split-Path $Workbook -Parent) '256_Import-CustomerRates.sql'
$env:PYTHONUTF8 = '1'
$flag = if ($Redact) { '--redact' } else { '' }

# stdout (the SQL) goes to the file; the summary lines (stderr) stay on screen
cmd /c "`"$py`" `"$script`" $flag `"$Workbook`" > `"$out`""
if ($LASTEXITCODE -ne 0) { throw "The converter stopped with an error (code $LASTEXITCODE)." }

# save with a BOM so SSMS reads accents correctly
$text = [IO.File]::ReadAllText($out, [Text.Encoding]::UTF8)
[IO.File]::WriteAllText($out, $text, (New-Object Text.UTF8Encoding $true))

Write-Host ''
Write-Host "Done. Wrote: $out"
Write-Host 'Next: open it in SSMS on database DBA and run it (after sql/255). It refuses to run if customers already exist.'
