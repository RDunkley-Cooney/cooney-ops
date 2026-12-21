<#
    New-SqlCredentialFile.ps1

    Run this ONCE, logged in as the same Windows account that your Scheduled Task(s) will
    run as (see step 4 in README.md). It prompts for the SQL login's username/password
    and saves them encrypted to disk using Windows DPAPI.

    Since import_svc is a single account shared across all your import scripts, other
    import scripts can point at this same credential file instead of creating their own —
    just set the same $CredentialFile path in each script's config.

    DPAPI encryption is tied to both the machine and the Windows account that created
    the file — only that same account, on that same machine, can decrypt it later.
    That means:
      - You must run this as the actual service/task account, not just an admin account
      - The credential file can't simply be copied to another machine and reused
#>

$CredentialFile = "C:\Imports\sqlcred.xml"

$cred = Get-Credential -Message "Enter the SQL login for imports (e.g. import_svc)"

$folder = Split-Path $CredentialFile -Parent
if (-not (Test-Path $folder)) { New-Item -ItemType Directory -Path $folder -Force | Out-Null }

$cred | Export-Clixml -Path $CredentialFile

Write-Host "Credential saved to $CredentialFile"
Write-Host "This file is only usable by the Windows account that just ran this script, on this machine."
