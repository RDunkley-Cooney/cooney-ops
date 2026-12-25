<#
.SYNOPSIS
    One-time (2026-12-25): runs 18 older broker pay workbooks through the import again, to fill in the payment lines that were
    left out after a split load.
.DESCRIPTION
    Copies each workbook from Processed\ to C:\Imports\BrokerPay\Redo and runs Import-BrokerPay.ps1 on that folder with
    -AddMissingOnly, so nothing loads twice and a pay sheet deleted on the Intranet does not come back. Safe to run again.
    Needs the Import-BrokerPay.ps1 that has -AddMissingOnly.
#>
param(
    [string]$Folder = "C:\Imports\BrokerPay",
    [string]$ImportScript = "C:\PS1\Import-BrokerPay.ps1"
)
$ErrorActionPreference = "Stop"
if (-not (Select-String -LiteralPath $ImportScript -Pattern 'AddMissingOnly' -SimpleMatch -Quiet)) {
    Write-Host "STOPPED: $ImportScript is the older one. Copy the new Import-BrokerPay.ps1 there first. Nothing was changed." -ForegroundColor Red
    exit 1
}
$names = @(
    'CBS Owner Operator Dec 21-2024 ppe.xlsx',     'CBS Owner Operator Jan 18-2025 ppe.xlsx',    'CBS Owner Operator Feb 1-2025 ppe.xlsx',
    'CBS Owner Operator March 1-2025 ppe.xlsx',    'CBS Owner Operator March 15-2025 ppe.xlsx',  'CBS Owner Operator March 29-2025 ppe.xlsx',
    'CBS Owner Operator April 12-2025 ppe.xlsx',   'CBS Owner Operator April 26-2025 ppe.xlsx',  'CBS Owner Operator May 10-2025 ppe.xlsx',
    'CBS Owner Operator May 24-2025 ppe.xlsx',     'CBS Owner Operator July 5-2025 ppe.xlsx',    'CBS Owner Operator August 16-2025 ppe.xlsx',
    'CBS Owner Operator August 30-2025 ppe.xlsx',  'CBS Owner Operator October 11-2025 ppe.xlsx', 'CBS Owner Operator March 14-2026 ppe.xlsx',
    'CBS Owner Operator April 11-2026 ppe.xlsx',   'CBS Owner Operator June 20-2026 ppe.xlsx',   'CBS Owner Operator November 7-2026 ppe.xlsx'
)
$redo = Join-Path $Folder 'Redo'
if (-not (Test-Path -LiteralPath $redo)) { New-Item -ItemType Directory -Path $redo | Out-Null }
$processed = @(Get-ChildItem -LiteralPath (Join-Path $Folder 'Processed') -File)
$copied = 0
foreach ($n in $names) {
    $f = @($processed | Where-Object { ($_.Name -replace '^(\d{8}_\d{6}_)+', '') -eq $n } | Sort-Object Name)
    if ($f.Count -eq 0) { Write-Host "Not found in Processed: $n" -ForegroundColor Yellow; continue }
    Copy-Item -LiteralPath $f[-1].FullName -Destination (Join-Path $redo $n) -Force
    $copied++
}
Write-Host "$copied of $($names.Count) workbooks copied. Running the import on them (nothing new is loaded)..."
if ($copied -eq 0) { exit 1 }
& powershell.exe -NoProfile -ExecutionPolicy Bypass -File $ImportScript -InputPath $redo -AddMissingOnly
Write-Host "Done. Now run 04_BrokerPay_AddUnionLocal.sql again in SSMS."
exit $LASTEXITCODE
