<#
.SYNOPSIS
    One-time (2026-12-25): loads unit 875's pays for September 26, October 10, October 24 and November 7, 2026. Their sheets had
    September 12, 2026 as the Pay Period End, so the import took them for that pay and skipped them.
.DESCRIPTION
    Copies the four workbooks from Processed\ to C:\Imports\BrokerPay\Redo and runs Import-BrokerPay.ps1 on that folder with
    -OnlyUnits 875, so no other unit is loaded. Safe to run again. Needs the Import-BrokerPay.ps1 that has -OnlyUnits.
#>
param(
    [string]$Folder = "C:\Imports\BrokerPay",
    [string]$ImportScript = "C:\PS1\Import-BrokerPay.ps1"
)
$ErrorActionPreference = "Stop"
if (-not (Select-String -LiteralPath $ImportScript -Pattern 'Repair-SheetPeriod' -SimpleMatch -Quiet)) {
    Write-Host "STOPPED: $ImportScript is the older one. Copy the new Import-BrokerPay.ps1 there first. Nothing was changed." -ForegroundColor Red
    exit 1
}
$names = @(
    'CBS Owner Operator September 26-2026 ppe.xlsx', 'CBS Owner Operator October 10-2026 ppe.xlsx',
    'CBS Owner Operator October 24-2026 ppe.xlsx',   'CBS Owner Operator November 7-2026 ppe.xlsx'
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
Write-Host "$copied of $($names.Count) workbooks copied. Running the import on them (only unit 875 is loaded)..."
if ($copied -eq 0) { exit 1 }
& powershell.exe -NoProfile -ExecutionPolicy Bypass -File $ImportScript -InputPath $redo -OnlyUnits 875
Write-Host "Done."
exit $LASTEXITCODE
