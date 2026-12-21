# ============================================================
# CleanupEDI.ps1
# Windows Server 2012 / PowerShell compatible
# ============================================================

$ErrorActionPreference = "Stop"

# ------------------------------------------------------------
# Configuration
# ------------------------------------------------------------
$TaskNumber       = 2
$ServerName       = "CnyEDI"
$ServerIPAddress  = "192.168.64.10"
$Description      = "Delete from EDI Archives"

$SqlServer        = "SQL1"
$SqlDatabase      = "DBA"
$SqlUser          = "TaskUser"
$SqlPassword      = "Password"

$LogFile           = "C:\CleanupScripts\CleanupEDI.log"

# ------------------------------------------------------------
# Write local + SQL log
# SQL logging failure will NOT stop the cleanup task.
# ------------------------------------------------------------
function Write-Log {
    param (
        [string]$Message,
        [string]$Level = "INFO"
    )

    $TimeStamp = Get-Date -Format "yyyy-MM-dd HH:mm:ss"

    # Local text log
    Add-Content -Path $LogFile `
        -Value "$TimeStamp - $Level - $Message"

    # SQL detailed log
    try {
        $SafeMessage = $Message.Replace("'", "''")
        $SafeServerName = $ServerName.Replace("'", "''")
        $SafeIP = $ServerIPAddress.Replace("'", "''")

        $SQL = @"
EXEC dbo.InsertTaskExecutionLog
    $TaskNumber,
    '$SafeServerName',
    '$SafeIP',
    '$Level',
    '$SafeMessage'
"@

        & sqlcmd.exe `
            -S $SqlServer `
            -U $SqlUser `
            -P $SqlPassword `
            -d $SqlDatabase `
            -Q $SQL `
            -b `
            2>&1 | Out-Null

        if ($LASTEXITCODE -ne 0) {
            throw "sqlcmd exit code $LASTEXITCODE"
        }
    }
    catch {
        # Preserve local logging even if SQL logging fails.
        Add-Content -Path $LogFile `
            -Value "$TimeStamp - ERROR - SQL detailed logging failed: $($_.Exception.Message)"
    }
}

# ------------------------------------------------------------
# Execute SQL and stop on SQL failure
# ------------------------------------------------------------
function Execute-Sql {
    param (
        [string]$Query
    )

    & sqlcmd.exe `
        -S $SqlServer `
        -U $SqlUser `
        -P $SqlPassword `
        -d $SqlDatabase `
        -Q $Query `
        -b

    if ($LASTEXITCODE -ne 0) {
        throw "SQLCMD failed. Exit code: $LASTEXITCODE"
    }
}

# ------------------------------------------------------------
# Start
# ------------------------------------------------------------
$StartTime = Get-Date

Write-Log "=========================================="
Write-Log "Task $TaskNumber started"
Write-Log "Server: $ServerName"
Write-Log "Description: $Description"

try {

    # --------------------------------------------------------
    # Record START TASK in existing task-detail table
    # --------------------------------------------------------
    $StartSQL = @"
EXEC InsertTaskDetailRecord
    $TaskNumber,
    '$ServerName',
    '$ServerIPAddress',
    'Start Task',
    0,
    '$Description'
"@

    Write-Log "Recording Start Task in SQL"
    Execute-Sql $StartSQL
    Write-Log "Start Task recorded successfully"

    # --------------------------------------------------------
    # Delete files older than 30 days
    # --------------------------------------------------------
    $CutoffDate = (Get-Date).AddDays(-30)

    $Directories = @(
        "C:\AceEDI\transportaceedifiles\archive",
        "C:\EDI\Export\ARCH_210",
        "C:\EDI\Export\ARCH_214",
        "C:\EDI\Export\ARCH_990",
        "C:\EDI\Import\Arch",
        "C:\997\archive"
    )

    foreach ($Directory in $Directories) {

        Write-Log "Checking: $Directory"

        if (Test-Path -LiteralPath $Directory) {

            $Files = @(Get-ChildItem `
                -LiteralPath $Directory `
                -File `
                -Recurse `
                -ErrorAction Stop |
                Where-Object {
                    $_.LastWriteTime -lt $CutoffDate
                })

            $Count = $Files.Count

            Write-Log "Found $Count files older than 30 days"

            foreach ($File in $Files) {
                try {
                    Remove-Item `
                        -LiteralPath $File.FullName `
                        -Force `
                        -ErrorAction Stop

                    Write-Log "Deleted: $($File.FullName)"
                }
                catch {
                    Write-Log "ERROR deleting: $($File.FullName)" "ERROR"
                    Write-Log "ERROR: $($_.Exception.Message)" "ERROR"
                    throw
                }
            }
        }
        else {
            Write-Log "Directory does not exist: $Directory" "WARNING"
        }
    }

    # --------------------------------------------------------
    # Calculate duration
    # --------------------------------------------------------
    $EndTime = Get-Date
    $Duration = $EndTime - $StartTime

    $DurationText = "{0:00}:{1:00}:{2:00}.{3:00}" -f `
        [int]$Duration.TotalHours,
        $Duration.Minutes,
        $Duration.Seconds,
        [int]($Duration.Milliseconds / 10)

    Write-Log "Duration: $DurationText"

    # --------------------------------------------------------
    # Record END TASK in existing task-detail table
    # --------------------------------------------------------
    $EndSQL = @"
EXEC InsertTaskDetailRecord
    $TaskNumber,
    '$ServerName',
    '$ServerIPAddress',
    'End Task',
    '$DurationText',
    '$Description'
"@

    Write-Log "Recording End Task in SQL"
    Execute-Sql $EndSQL
    Write-Log "End Task recorded successfully"

    Write-Log "Task completed successfully"
    Write-Log "=========================================="

    exit 0
}
catch {

    Write-Log "***************************************" "ERROR"
    Write-Log "TASK FAILED" "ERROR"
    Write-Log "ERROR: $($_.Exception.Message)" "ERROR"
    Write-Log "***************************************" "ERROR"

    exit 1
}

