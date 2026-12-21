# Builds 263_Import-LaneStats.sql (the yearly lane summary: loads, miles, revenue) from the rates workbook. Runs on this computer; nothing is uploaded.
#   .\Run-RatesStats.ps1 -Workbook ".\Rates for All.xlsx"
# Needs rates_import.py in the same folder as this script (or in the folder you run it from).
param([Parameter(Mandatory = $true)][string]$Workbook)
$ErrorActionPreference = 'Stop'
$py = $null
foreach ($cand in @('py', 'python', 'python3')) {
    try { $v = & $cand -c "import sys; print(sys.version_info[0])" 2>$null; if ("$v".Trim() -eq '3') { $py = $cand; break } } catch { }
}
if (-not $py) { throw 'Python 3 was not found. Install it from python.org (tick "Add to PATH"), then run this again.' }
$ok = $false; try { & $py -c "import openpyxl" 2>$null; if ($LASTEXITCODE -eq 0) { $ok = $true } } catch { }
if (-not $ok) { Write-Host 'Installing openpyxl...'; & $py -m pip install openpyxl | Out-Null }
$script = Join-Path $PSScriptRoot 'rates_import.py'; if (-not (Test-Path $script)) { $script = Join-Path (Get-Location) 'rates_import.py' }
if (-not (Test-Path $script)) { throw 'rates_import.py was not found next to this script.' }
$out = Join-Path (Get-Location) '263_Import-LaneStats.sql'
$sql = & $py $script --stats $Workbook
[System.IO.File]::WriteAllText($out, ($sql -join "`r`n"), (New-Object System.Text.UTF8Encoding($true)))
Write-Host "Wrote $out. Open it in SSMS (database DBA) and run it after sql/263_Create-RateLaneStat.sql."
