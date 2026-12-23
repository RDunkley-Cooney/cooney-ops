<#
.SYNOPSIS
    Collects what is really running (scripts, scheduled tasks, SQL set-up) into one zip, so it can be compared with the repo.
    Read-only: nothing on the PC or the server is changed. It only writes the zip and a temporary folder.

.DESCRIPTION
    Run it on SYSTEMS-PC with your own Windows login. In the zip:
      files\           the scripts in C:\PS1 and C:\Imports (ps1, psm1, bat, cmd, py, vbs, sql), with passwords replaced by REMOVED.
                       Credential files (.xml, .env) are never copied.
      samples\         the two newest Esso Invoice*.xlsx already processed
      tasks.csv        Windows scheduled tasks
      sql_*.csv        CnySQL1: table columns, Task list, Task 31 log (3 weeks), Data Health checks, feed schedules, SQL Agent jobs
    A part that can't be read is noted in notes.txt and the rest still runs. PowerShell 5.1.
#>
[CmdletBinding()]
param(
    [string[]]$Folders = @("C:\PS1", "C:\Imports"),
    [string]$FuelYard  = "C:\Imports\FuelYard",
    [string]$OutZip    = "",
    [string]$ConnString = "Server=CnySQL1;Database=DBA;Integrated Security=SSPI;Application Name=Export-LiveSnapshot"
)
$ErrorActionPreference = "Stop"
if (-not $OutZip) { $OutZip = Join-Path ([Environment]::GetFolderPath("Desktop")) "live_snapshot.zip" }
$work = Join-Path ([IO.Path]::GetTempPath()) ("snap_" + [guid]::NewGuid().ToString("N"))
[void](New-Item -ItemType Directory -Path $work -Force)
$notes = New-Object System.Collections.Generic.List[string]
$script:masked = 0

function Hide-Secrets {
    param([string]$Text)
    $rules = @(
        @('(?i)((?:password|passwd|pwd|secret|token|api_?key)\w*["'']?\s*[=:]\s*)(?:N?"[^"$\r\n]+"|N?''[^''$\r\n]+'')', '$1"REMOVED"'),
        @('(?i)((?:password|pwd)\s*=\s*)(?![$"''{%])[^;"''\s$(){}]+(?=[;"''])', '$1REMOVED'),
        @('(?i)(ConvertTo-SecureString\s+(?:-String\s+)?)(?:"[^"$\r\n]+"|''[^''$\r\n]+'')', '$1"REMOVED"'),
        @('(?i)(-AsPlainText\s+(?:-Force\s+)?(?:-String\s+)?)(?:"[^"$\r\n]+"|''[^''$\r\n]+'')', '$1"REMOVED"'),
        @('(?i)(\$(?:env:)?\w*(?<!petro)pass\w*\s*=\s*)(?:"[^"$\r\n]+"|''[^''$\r\n]+'')', '$1"REMOVED"'),
        @('(?i)((?:sqlcmd|bcp|osql)\b[^\r\n]*?\s-P\s*)(?:"[^"]+"|[^\s"$]+)', '$1REMOVED'),
        @('(?i)(net\s+use\b[^\r\n]*?\s)[^\s/\\*]+(\s+/user:)', '$1REMOVED$2')
    )
    foreach ($r in $rules) {
        $n = [regex]::Matches($Text, $r[0]).Count
        if ($n) { $script:masked += $n; $Text = [regex]::Replace($Text, $r[0], $r[1]) }
    }
    return $Text
}

# --- scripts
$types = @(".ps1", ".psm1", ".psd1", ".bat", ".cmd", ".py", ".vbs", ".sql")
$count = 0
foreach ($folder in $Folders) {
    if (-not (Test-Path -LiteralPath $folder)) { $notes.Add("folder not found: $folder"); continue }
    foreach ($f in @(Get-ChildItem -LiteralPath $folder -Recurse -File -Force -ErrorAction SilentlyContinue)) {
        if ($types -notcontains $f.Extension.ToLower() -or $f.Length -gt 5MB) { continue }
        try {
            $to = Join-Path (Join-Path $work "files") ($f.FullName -replace '^[A-Za-z]:', '')
            [void](New-Item -ItemType Directory -Path (Split-Path -Parent $to) -Force)
            [IO.File]::WriteAllText($to, (Hide-Secrets ([IO.File]::ReadAllText($f.FullName))))
            (Get-Item -LiteralPath $to).LastWriteTime = $f.LastWriteTime
            $count++
        }
        catch { $notes.Add("not copied: $($f.FullName): $($_.Exception.Message)") }
    }
}
"Scripts: $count"

# --- Esso invoice samples
$inv = @(Get-ChildItem -LiteralPath $FuelYard -Recurse -File -Filter "*Invoice*.xlsx" -ErrorAction SilentlyContinue |
         Where-Object { $_.Name -notlike '~$*' } | Sort-Object LastWriteTime -Descending | Select-Object -First 2)
foreach ($f in $inv) {
    [void](New-Item -ItemType Directory -Path (Join-Path $work "samples") -Force)
    Copy-Item -LiteralPath $f.FullName -Destination (Join-Path $work "samples")
    $notes.Add("sample: $($f.FullName)")
}
"Esso invoice samples: $($inv.Count)"

# --- scheduled tasks
try {
    $tasks = @(Get-ScheduledTask | Where-Object { $_.TaskPath -notlike "\Microsoft\*" } | ForEach-Object {
        $a = @($_.Actions | ForEach-Object { "$($_.Execute) $($_.Arguments)" }) -join " ; "
        New-Object PSObject -Property @{ Name = $_.TaskName; Path = $_.TaskPath; State = "$($_.State)"; Action = (Hide-Secrets $a) }
    })
    $tasks | Export-Csv -Path (Join-Path $work "tasks.csv") -NoTypeInformation -Encoding UTF8
    "Scheduled tasks: $($tasks.Count)"
}
catch { $notes.Add("scheduled tasks: $($_.Exception.Message)"); "Scheduled tasks: not read" }

# --- SQL (SELECT only)
$queries = @(
    @("sql_columns", "SELECT TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS ORDER BY TABLE_NAME, ORDINAL_POSITION"),
    @("sql_tasks", "SELECT taskNumber, Name, LastStatus, LastChecked FROM dbo.TaskHeader ORDER BY taskNumber"),
    @("sql_task31_log", "SELECT LogDateTime, LogMessage FROM dbo.TaskExecutionLog WHERE TaskNumber = 31 AND LogDateTime >= DATEADD(day, -21, GETDATE()) ORDER BY LogDateTime"),
    @("sql_health_checks", "SELECT * FROM dbo.DataHealthCheck ORDER BY CheckID"),
    @("sql_feeds", "SELECT * FROM dbo.FeedExpectation ORDER BY ExpectID"),
    @("sql_agent_jobs", "SELECT J.name AS JobName, J.enabled, S.step_id, S.step_name, S.subsystem, S.database_name, S.command FROM msdb.dbo.sysjobs J JOIN msdb.dbo.sysjobsteps S ON S.job_id = J.job_id ORDER BY J.name, S.step_id")
)
$conn = $null
try { $conn = New-Object System.Data.SqlClient.SqlConnection($ConnString); $conn.Open() }
catch { $notes.Add("SQL connection: $($_.Exception.Message)"); $conn = $null; "SQL: could not connect" }
if ($conn) {
    foreach ($q in $queries) {
        try {
            $cmd = $conn.CreateCommand(); $cmd.CommandTimeout = 120; $cmd.CommandText = $q[1]
            $t = New-Object System.Data.DataTable
            [void](New-Object System.Data.SqlClient.SqlDataAdapter($cmd)).Fill($t)
            foreach ($row in $t.Rows) {
                foreach ($c in $t.Columns) {
                    if ($c.DataType -ne [string] -or $row[$c] -is [DBNull]) { continue }
                    $v = Hide-Secrets ([string]$row[$c])
                    $v = [regex]::Replace($v, '\d{6,13}(?=\d{6}(?!\d))', '...')          # card numbers: last 6 digits only
                    if ($v -cne [string]$row[$c]) { $c.ReadOnly = $false; $row[$c] = $v }
                }
            }
            $t | Export-Csv -Path (Join-Path $work ($q[0] + ".csv")) -NoTypeInformation -Encoding UTF8
            "$($q[0]): $($t.Rows.Count) rows"
        }
        catch { $notes.Add("$($q[0]): $($_.Exception.Message)"); "$($q[0]): not read" }
    }
    $conn.Close()
}
$notes.Add("passwords removed: $($script:masked)")
[IO.File]::WriteAllLines((Join-Path $work "notes.txt"), $notes.ToArray())

Add-Type -AssemblyName System.IO.Compression.FileSystem
if (Test-Path -LiteralPath $OutZip) { $OutZip = $OutZip -replace '\.zip$', ("_" + (Get-Date -Format "yyyyMMdd_HHmmss") + ".zip") }
[IO.Compression.ZipFile]::CreateFromDirectory($work, $OutZip)
Remove-Item -LiteralPath $work -Recurse -Force
"Passwords removed: $($script:masked)"
"Done: $OutZip"
