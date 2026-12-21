<#
.SYNOPSIS
    Writes every view, procedure, function and trigger in a database to db/live/<database>/<type>/<schema>.<name>.sql,
    so the repo always has what is really on the server. Read-only: it only SELECTs from sys.sql_modules.

.EXAMPLE
    .\tools\Export-DbObjects.ps1                       # CnySQL1 / DBA, Windows login
    .\tools\Export-DbObjects.ps1 -Database TMWAMS
#>
[CmdletBinding()]
param(
    [string]$SqlServer = "CnySQL1",
    [string]$Database  = "DBA",
    [string]$OutPath   = ""
)
$ErrorActionPreference = "Stop"
# Default: <repo>\db\live. Worked out here, not in param(): PowerShell 5.1 can leave $PSScriptRoot empty there.
if (-not $OutPath) {
    $here = $PSScriptRoot
    if (-not $here) { $here = Split-Path -Parent $MyInvocation.MyCommand.Path }
    $OutPath = Join-Path (Split-Path -Parent $here) "db\live"
}
$conn = New-Object System.Data.SqlClient.SqlConnection("Server=$SqlServer;Database=$Database;Integrated Security=SSPI;Application Name=Export-DbObjects")
$conn.Open()
try {
    $cmd = $conn.CreateCommand()
    $cmd.CommandTimeout = 300
    $cmd.CommandText = @"
SELECT S.name AS SchemaName, O.name AS ObjectName,
       CASE O.type WHEN 'V' THEN 'views' WHEN 'P' THEN 'procedures' WHEN 'TR' THEN 'triggers' ELSE 'functions' END AS Folder,
       M.definition
FROM sys.sql_modules M
JOIN sys.objects O ON O.object_id = M.object_id
JOIN sys.schemas S ON S.schema_id = O.schema_id
WHERE O.is_ms_shipped = 0
ORDER BY Folder, S.name, O.name;
"@
    $t = New-Object System.Data.DataTable
    [void](New-Object System.Data.SqlClient.SqlDataAdapter($cmd)).Fill($t)
    $root = Join-Path $OutPath $Database
    if (Test-Path $root) { Remove-Item $root -Recurse -Force }      # objects dropped on the server disappear here too
    $utf8 = New-Object System.Text.UTF8Encoding($false)
    foreach ($r in $t.Rows) {
        $dir = Join-Path $root $r.Folder
        if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
        $file = Join-Path $dir ("{0}.{1}.sql" -f $r.SchemaName, $r.ObjectName)
        $text = ([string]$r.definition).Trim() -replace "`r?`n", "`r`n"
        [IO.File]::WriteAllText($file, $text + "`r`nGO`r`n", $utf8)
    }
    Write-Host ("{0} objects written to {1}" -f $t.Rows.Count, $root)
}
finally { $conn.Close() }
