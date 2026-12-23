<#
    New-TaskCredential.ps1   (2026-12-01)   Run ONCE on SYSTEMS-PC, as the Windows account the scheduled imports run under.

    Saves the TaskUser SQL login (Task logging on SQL1 / DBA) to C:\Imports\taskcred.xml, encrypted with Windows DPAPI:
    only that Windows account, on this PC, can read it back. The imports (CooneyImport.psm1) read it; no script holds
    the password any more. Same method as the import_svc file C:\Imports\sqlcred.xml.

    If the tasks run as a service account, open PowerShell as that account first, e.g.:
        runas /user:DOMAIN\svc_imports powershell.exe
    then run this script in that window. Re-run it whenever the TaskUser password changes.
#>
param([string]$Path = "C:\Imports\taskcred.xml", [string]$UserName = "TaskUser", [string]$SqlServer = "CnySQL1", [string]$Database = "DBA")

$cred = Get-Credential -UserName $UserName -Message "SQL login used for Task logging ($SqlServer / $Database)"
if (-not $cred) { throw "Cancelled." }

# check it works before saving
$b = New-Object System.Data.SqlClient.SqlConnectionStringBuilder
$b["Data Source"] = $SqlServer; $b["Initial Catalog"] = $Database; $b["User ID"] = $cred.UserName
$b["Password"] = $cred.GetNetworkCredential().Password; $b["Connect Timeout"] = 15
$c = New-Object System.Data.SqlClient.SqlConnection($b.ConnectionString)
try { $c.Open(); Write-Host "Login OK on $SqlServer / $Database." -ForegroundColor Green }
catch { throw "Login failed, nothing saved: $($_.Exception.Message)" }
finally { $c.Close() }

$dir = Split-Path $Path -Parent
if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
$cred | Export-Clixml -Path $Path
Write-Host ("Saved for Windows account {0}\{1}: {2}" -f $env:USERDOMAIN, $env:USERNAME, $Path) -ForegroundColor Green
