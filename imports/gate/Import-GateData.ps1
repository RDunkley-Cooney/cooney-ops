<#
.SYNOPSIS
    Imports the Cooney gate-log XLSX report exports, and the Brantford card-reader CSV exports, into dbo.GateData.

.DESCRIPTION
    Follows the same conventions as the Driver Summary / Truck import pipelines
    for the DATA load (import_svc, SqlBulkCopy, dedupe), and now follows
    Import-FuelTaxData.ps1 (Task 3) for LOGGING -- see .NOTES below.

    Shape difference from the CSV imports: the source is XLSX, not CSV (read
    via the ImportExcel module), and each file is a GATE LOG, not a per-trip
    or per-driver snapshot. Two files land daily -- one for the Belleville
    yard, one for the Finch (Toronto) yard -- distinguished by the
    "COMPANY NAME:" cell in the file's header block (cell I2), not by
    filename, since that's the more reliable signal (see Resolve-GateLocation).
    Filename is used only as a fallback if that header cell is missing or
    doesn't match a known site.

    Each source row is a SINGLE gate event: exactly one of TIME IN / TIME OUT
    is populated (never both, never neither, confirmed against both sample
    files in full). It maps to one dbo.GateData row with the corresponding
    In_* or Out_* columns populated and the other side left NULL -- this is
    NOT an in/out-pair reconciliation, each row in equals one row out.

    Dedupe key: the source has no natural row ID, so duplicates are detected
    on the composite (Gate_Location, Truck, Trailer, In_DateTime, Out_DateTime),
    with the two datetimes formatted to whole-second precision to avoid
    spurious mismatches between Excel's stored precision and SQL Server's
    datetime rounding. Existing rows are pulled for comparison by filtering
    dbo.GateData on Gate_Location plus the [min, max] date range actually
    present in the file's DATE column (one file can span two calendar days --
    see the sample files' "SEP_16TH_17TH" date range).

    BRANTFORD CARD-READER CSV (2026-11-20): any *.csv in the input folder is read
    as a card-reader export (Import-GateCardFile):
        Date (dd-mm-yy), Time, Event, Name ("Last, First"), BitCount, Credential,
        Operator, Location (the reader: "West Gate" = in, "West Gate (Exit)" = out),
        FloorMask
    The site comes from the reader names ($CardReaderSiteMap: "WEST GATE" ->
    BRANTFORD). Every row (granted, denied, system events) is bulk-loaded into
    dbo.GateCardEvent (a unique index drops rows already loaded), then
    dbo.usp_GateCardLoad (script 09) adds the granted swipes to dbo.GateData
    (Operator CARD, Comment = cardholder, IDVerified = card number) and fills
    Truck / Trailer from the driver's GPS, TMW leg, or the only truck at the gate.

.NOTES
    LOGGING (2026-10-09): switched from dbo.ImportLog/dbo.ImportLogDuplicates
    to the shared Task framework, matched directly against the real
    Import-FuelTaxData.ps1 (Rob supplied it after an initial pass built from
    his written summary alone -- the helpers below are now copied from that
    script almost verbatim, not reconstructed):

      - TaskNumber 7 (Rob's explicit choice -- note his Fuel summary
        document had listed 7 as "BackupDegama (confirm)", i.e. tentative at
        the time that summary was written. Confirm BackupDegama isn't also
        using 7, and that a TaskHeader row for TaskNumber 7 (described as
        "ImportGateData") exists on SQL1/DBA, before this script's first run
        -- UpdateTaskHeaderStatus raises an error without it, and that error
        is NOT swallowed (see Set-TaskHeaderStatus below), so a missing
        TaskHeader row will fail the whole run with TASK FAILED.

      - CREDENTIALS (2026-12-01): no password in this script. TaskUser comes from the DPAPI file
        -TaskCredentialPath (C:\Imports\taskcred.xml, made once with New-TaskCredential.ps1 by the account the
        task runs as); import_svc from -ConfigPath as before. The shared helpers (logging, Task status, file
        moves, per-file log, FeedRun counts, rejected rows) are in C:\Imports\Lib\CooneyImport.psm1 (-LibPath).

      - Two separate SqlClient connections: import_svc -> $SqlServer/
        $Database (unchanged, the actual GateData insert) and TaskUser ->
        SQL1/DBA (Task-framework logging only), the latter opened once per
        run and reopened automatically if it drops (Get-TaskConnection).

      - dbo.ImportLog / dbo.ImportLogDuplicates are NOT written by this
        script at all anymore (Rob's "replace entirely" choice, matching the
        Fuel import). Gate Data import runs no longer appear in the
        portal's Import Reports pages (Daily Summary / Recent Runs /
        Failures), since those read ImportLog. This does NOT affect the
        separate Gate Reports hub (gate/index.php, Company Cross-Reference)
        -- that reads dbo.GateData/GateCompanyXref directly.

      - Per-row duplicate detail is now logged the same way Import-FuelFile
        does it: one Write-Warning summary line per file, then up to
        $MaxDuplicateDetail (10) individual "Skipped (...)" lines via
        Write-Log (INFO, not WARNING -- only the summary line counts toward
        the run's WARNING status), then "... and N more skipped
        duplicate(s)." There's no per-row duplicate table in the Task
        framework.

      - A logging failure (InsertTaskExecutionLog) never stops the import;
        after 3 consecutive failures, SQL logging turns off for the rest of
        the run (console only from then on) -- Write-Log's own try/catch.
        Write-TaskDetail and Set-TaskHeaderStatus, by contrast, do NOT catch
        their own failures (matching Import-FuelTaxData.ps1 exactly) -- a
        failure there is a real problem (e.g. the missing-TaskHeader-row
        case above) and is allowed to propagate to the Main try/catch.

    ASSUMPTIONS made without a source field to confirm them against --
    flagged here and in DEPLOY_NOTES.md so they're easy to revisit:
      - Date_Log is stamped with the import run's timestamp (analogous to
        ImportDateTime in the Driver/Truck imports). The file's own
        "DATE:" header cell (e.g. "SEP_16TH_17TH") is a date RANGE covering
        the whole file, not a per-row value, so it isn't a candidate for
        Date_Log; each row's own DATE column is already captured precisely
        via In_Date/Out_Date instead.
      - Gate_Location values are "Belleville" and "Toronto" (confirmed with
        Rob 2026-09-17; "Toronto" for the Finch-header files, since Finch is
        the street the Toronto yard is on), and "Brantford" for the card-reader
        CSVs (2026-11-20).
      - Card-reader times are the card system's local clock (it resets its
        clock daily, "System Clock Time Set" at 03:00).
      - Card-reader CSVs overlap by design (each export covers the month to
        date), so their skipped duplicates are logged as INFO. Only a CSV with
        no new swipes at all ends WARNING (2026-12-01). The XLSX gate logs keep
        the duplicates WARNING.

    *** REQUIRES ***
    - Run GateData_Index.sql once before the first import (table itself
      already created -- see DEPLOY_NOTES.md).
    - Run 09_GateCardEvent_Brantford.sql before the first card-reader CSV.
    - The ImportExcel PowerShell module must be installed
      (Install-Module ImportExcel -Scope AllUsers).
    - A TaskHeader row for TaskNumber 7 must already exist on SQL1/DBA.
    - C:\Imports\Lib\CooneyImport.psm1 and C:\Imports\taskcred.xml (New-TaskCredential.ps1).

.PARAMETER InputPath
    Path to a single XLSX / CSV file OR a folder to scan for *.xlsx and *.csv
    files. The Belleville and Finch/Toronto daily XLSX files and the Brantford
    card-reader CSVs can all land in the same folder -- each file is routed to
    the correct Gate_Location independently.

.PARAMETER ArchivePath
    Where successfully processed files are moved. Defaults to
    C:\Imports\Gate\Processed.

.PARAMETER ErrorPath
    Where files that fail to process are moved. Defaults to
    C:\Imports\Gate\Failed.

.PARAMETER ConfigPath
    Path to the DPAPI-encrypted credential file for import_svc (the GateData
    data connection). Defaults to C:\Imports\sqlcred.xml.

.PARAMETER SqlServer
    SQL Server instance holding dbo.GateData. Defaults to "CnySQL1".

.PARAMETER Database
    Database holding dbo.GateData. Defaults to DBA.

.EXAMPLE
    .\Import-GateData.ps1
    Runs against the default C:\Imports\Gate folder, routing each file to
    Belleville, Toronto or Brantford.

.EXAMPLE
    .\Import-GateData.ps1 -InputPath "D:\Imports\GateData\COONEY_BELLEVILLE_REPORT_SEP_16TH_17TH.xlsx"

.EXAMPLE
    .\Import-GateData.ps1 -InputPath "C:\Imports\Gate\Jan_1.csv"
#>

[CmdletBinding()]
param(
    [string]$InputPath = "C:\Imports\Gate",

    [string]$ArchivePath = "C:\Imports\Gate\Processed",

    [string]$ErrorPath = "C:\Imports\Gate\Failed",

    [string]$ConfigPath = "C:\Imports\sqlcred.xml",

    [string]$SqlServer = "CnySQL1",

    [string]$Database = "DBA",

    [string]$LibPath = "C:\Imports\Lib\CooneyImport.psm1",       # shared import framework

    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"        # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task logging: Task 7 on SQL1 / DBA as TaskUser, credential from the DPAPI file -TaskCredentialPath (2026-12-01:
# no password in this script). The data load itself uses import_svc (-ConfigPath) against -SqlServer.
# ----------------------------------------------------------------------------
$TaskNumber  = 7
$Description = "ImportGateData"

# Duplicate rows are summarized per file; this many are also listed one by one.
$MaxDuplicateDetail = 10

$Invariant = [System.Globalization.CultureInfo]::InvariantCulture

# ----------------------------------------------------------------------------
# Setup
# ----------------------------------------------------------------------------

$TargetTable = "dbo.GateData"
$SourceSheetName = "COONEY"

# The row that holds the column headers within $SourceSheetName. Data starts
# on the row immediately below. Confirmed against both sample files.
$HeaderRow = 8
$DateColumn = 1   # column A ("DATE:") -- every real data row has this populated

# Some source files carry a wildly inflated worksheet "used range" (e.g.
# reporting A1:I1048576 -- the full sheet -- when real data ends at row 32),
# almost certainly from formatting once applied to whole columns. Reading
# that range with Import-Excel with no upper bound tries to materialize
# well over a million row objects, which is what looks like a hang, not an
# actual infinite loop. So the real last data row is found first via a
# bounded, direct-cell scan (fast: a few thousand cell reads, worst case)
# and Import-Excel is then asked for only that range. $MaxScanRow caps the
# scan itself so a truly pathological file fails fast with a clear error
# instead of also scanning a million rows; $BlankRunToStop rows of no DATE
# value in a row is treated as "past the real data".
$MaxScanRow = 5000
$BlankRunToStop = 50

# The header-block cell that names the yard this file covers
# ("COONEY BELLEVILLE " / "COONEY FINCH" in the samples -- note the observed
# trailing space on the Belleville file, handled by .Trim() below).
$LocationHeaderRow = 2
$LocationHeaderCol = 9   # column I

# Maps the header cell's site name to the Gate_Location value to store.
# Confirmed with Rob 2026-09-17: Finch is the street the Toronto yard sits
# on, so "COONEY FINCH" -> "Toronto", not "Finch". Add new yards here as
# they come online.
$LocationMap = [ordered]@{
    "COONEY BELLEVILLE" = "Belleville"
    "COONEY FINCH"      = "Toronto"
}

# Max length for every varchar-typed destination column, matching
# GateData's CREATE TABLE. Truncated (with a warning) rather than letting
# SqlBulkCopy abort the whole file over one oversized cell -- same pattern
# as the Driver import's VarcharColumnBounds, except every column here is
# safe to truncate (none of them is an identity/key field the way
# DriverIDAlpha is).
$VarcharColumnBounds = @{
    "Company"      = 30
    "Truck"        = 25
    "Trailer"      = 50    # 2026-11-30: widened (free-text notes like "FUEL TANKS/ 12447 & 12447 B"), script 10
    "Operator"     = 5
    "Comment"      = 100
    "IDVerified"   = 20
    "Gate_Location" = 25
}

# --- Card-reader CSV (Brantford, 2026-11-20) ---------------------------------
$CardTargetTable     = "dbo.GateCardEvent"
$CardRequiredHeaders = @("Date", "Time", "Event", "Name", "Credential", "Location")
$CardDateFormat      = "dd-MM-yy HH:mm:ss"      # 19-11-26 = 19 Nov 2026 (confirmed: days run to 31, months to 11)
# Reader name (the Location column, without " (Exit)") -> Gate_Location. Rows from
# anything else (the PC an operator logged in on) take the file's site.
# Add new card-reader yards here.
$CardReaderSiteMap = [ordered]@{
    "WEST GATE" = "BRANTFORD"
}
$CardVarcharBounds = @{
    "EventType"  = 60
    "CardName"   = 60
    "Credential" = 20
    "Operator"   = 30
    "Reader"     = 60
    "SourceFile" = 260
}

# ----------------------------------------------------------------------------
# Shared import framework (2026-12-01): logging, Task status, file moves, the per-file log, FeedRun counts and
# rejected rows all live in C:\Imports\Lib\CooneyImport.psm1 (-LibPath). See that file's header.
# ----------------------------------------------------------------------------
if (-not (Test-Path -LiteralPath $LibPath)) { throw "Shared import module not found at $LibPath (copy imports\lib\CooneyImport.psm1 there)." }
Import-Module $LibPath -Force -DisableNameChecking
Initialize-ImportTask -TaskNumber $TaskNumber -Description $Description -TaskCredentialPath $TaskCredentialPath

# ----------------------------------------------------------------------------
# Value conversion helpers
# ----------------------------------------------------------------------------

# Import-Excel can hand back a date/time cell as a [datetime] (most common,
# when the cell is formatted as a date/time in the workbook), a raw OADate
# double (if formatting metadata is missing), or occasionally a string.
# Normalizes all three to [datetime] or $null.
function ConvertTo-DateTimeValue {
    param([object]$RawValue)
    if ($null -eq $RawValue -or $RawValue -eq '') { return $null }
    if ($RawValue -is [datetime]) { return $RawValue }
    if ($RawValue -is [double] -or $RawValue -is [int]) {
        try { return [datetime]::FromOADate([double]$RawValue) }
        catch { return $null }
    }
    [datetime]$parsed = [datetime]::MinValue
    if ([datetime]::TryParse([string]$RawValue, [ref]$parsed)) { return $parsed }
    return $null
}

# Resolves a TIME IN / TIME OUT cell to a full datetime. In every row seen in
# both sample files the time cell already carries the correct date (verified
# to match the row's DATE column exactly), so this is normally a straight
# passthrough. Defensively falls back to combining the row's DATE column
# with the time cell's time-of-day if the time cell ever comes back as a
# bare Excel time value (OADate epoch 1899-12-30, i.e. year < 1950).
function Resolve-EventDateTime {
    param([object]$RawDateCellValue, [object]$RawTimeCellValue)

    $timeDt = ConvertTo-DateTimeValue $RawTimeCellValue
    if ($null -eq $timeDt) { return $null }

    if ($timeDt.Year -lt 1950) {
        $dateDt = ConvertTo-DateTimeValue $RawDateCellValue
        if ($null -ne $dateDt) {
            return $dateDt.Date.Add($timeDt.TimeOfDay)
        }
    }

    return $timeDt
}

# Builds the composite dedupe key for one row. Datetimes are formatted to
# whole-second precision -- see .DESCRIPTION for why.
#
# NOTE: InDateTime/OutDateTime are deliberately typed [object], not
# [Nullable[datetime]]. A [Nullable[datetime]] parameter looks like it should
# give a real Nullable wrapper with a .Value property inside the function,
# but it doesn't survive being stored in a loosely-typed PowerShell variable:
# per CLR boxing rules, a Nullable<T> with HasValue=true collapses to a plain
# boxed T, and HasValue=false collapses to a real $null -- the Nullable
# wrapper itself never round-trips through an `object`-typed variable. So
# .Value is never valid here; a truthy check plus using the value directly is
# both correct and simpler.
function Get-RowDedupeKey {
    param([string]$GateLocation, [string]$Truck, [string]$Trailer, [object]$InDateTime, [object]$OutDateTime)

    $inStr  = if ($InDateTime)  { $InDateTime.ToString("yyyy-MM-dd HH:mm:ss") }  else { "" }
    $outStr = if ($OutDateTime) { $OutDateTime.ToString("yyyy-MM-dd HH:mm:ss") } else { "" }
    return "{0}|{1}|{2}|{3}|{4}" -f $GateLocation, $Truck, $Trailer, $inStr, $outStr
}

# One-line description of a parsed/duplicate row, for duplicate-skip logging
# (same role as Import-FuelTaxData.ps1's Format-RowSummary).
function Format-GateRowSummary {
    param([string]$Truck, [string]$Trailer, [object]$InDateTime, [object]$OutDateTime)
    $inStr  = if ($InDateTime)  { $InDateTime.ToString("yyyy-MM-dd HH:mm") }  else { "--" }
    $outStr = if ($OutDateTime) { $OutDateTime.ToString("yyyy-MM-dd HH:mm") } else { "--" }
    return "Truck $Truck / Trailer $Trailer, In $inStr, Out $outStr"
}

# Resolves the Gate_Location for a file from its header cell, falling back
# to a filename token match if the header cell is blank or unrecognized.
function Resolve-GateLocation {
    param([string]$HeaderCompanyName, [string]$FileName)

    if (-not [string]::IsNullOrWhiteSpace($HeaderCompanyName)) {
        $normalized = $HeaderCompanyName.Trim().ToUpperInvariant()
        foreach ($k in $LocationMap.Keys) {
            if ($normalized -eq $k -or $normalized.StartsWith($k)) {
                return $LocationMap[$k]
            }
        }
        Write-Warning "Header 'COMPANY NAME:' cell value '$HeaderCompanyName' in $FileName didn't match a known site in `$LocationMap -- falling back to filename."
    }

    $upperName = $FileName.ToUpperInvariant()
    foreach ($k in $LocationMap.Keys) {
        $token = ($k -split ' ')[-1]   # "BELLEVILLE" / "FINCH"
        if ($upperName.Contains($token)) { return $LocationMap[$k] }
    }

    return $null
}

# Finds the real last data row by scanning $DateColumn directly via EPPlus,
# rather than trusting the worksheet's reported Dimension (which can be
# wildly inflated -- see the comment by $MaxScanRow). Returns $HeaderRow if
# no data row is found at all (caller treats that as an empty file).
function Get-LastDataRow {
    param($Worksheet, [int]$FirstDataRow, [int]$DateColumn, [int]$MaxScanRow, [int]$BlankRunToStop)

    $lastDataRow = $FirstDataRow - 1
    $consecutiveBlank = 0
    $hitBlankRun = $false

    for ($r = $FirstDataRow; $r -le $MaxScanRow; $r++) {
        $val = $Worksheet.Cells[$r, $DateColumn].Value
        if ($null -ne $val -and $val -ne '') {
            $lastDataRow = $r
            $consecutiveBlank = 0
        }
        else {
            $consecutiveBlank++
            if ($consecutiveBlank -ge $BlankRunToStop) { $hitBlankRun = $true; break }
        }
    }

    if (-not $hitBlankRun) {
        # Scanned all the way to $MaxScanRow without ever seeing a run of
        # $BlankRunToStop consecutive blanks -- real data may extend further
        # than scanned (or the file is unusually dense). Surface it rather
        # than silently truncating a file that genuinely has this much data.
        Write-Warning "Get-LastDataRow scanned up to row $MaxScanRow without finding a blank run of $BlankRunToStop -- data may extend further than scanned. Increase `$MaxScanRow at the top of the script if this file's real data is genuinely larger than expected."
    }

    return $lastDataRow
}

# ----------------------------------------------------------------------------
# Per-file processing
# ----------------------------------------------------------------------------

function Import-GateDataFile {
    param(
        [string]$FilePath,
        [System.Data.SqlClient.SqlConnection]$Connection
    )

    $fileName  = Split-Path $FilePath -Leaf
    $startTime = Get-Date
    $rowsRead = 0; $rowsInserted = 0; $rowsDuplicateDb = 0; $rowsDuplicateFile = 0; $rowsExcluded = 0; $rowsRejected = 0
    $status = "Success"; $errorMessage = $null
    # Duplicate rows, collected here instead of written one-by-one to
    # dbo.ImportLogDuplicates (no longer used) -- logged the same way
    # Import-FuelFile logs its duplicates (summary Write-Warning + up to
    # $MaxDuplicateDetail Write-Log detail lines). Each entry: @{ Type; Summary }
    $duplicates = New-Object System.Collections.Generic.List[hashtable]

    try {
        # Pull the header-block "COMPANY NAME:" cell, and find the true last
        # data row, directly via the underlying EPPlus package (Import-Excel's
        # row-object output starts at $HeaderRow, so it never sees the header
        # cell; and the worksheet's own Dimension can't be trusted for the
        # last-row question -- see Get-LastDataRow).
        $pkg = Open-ExcelPackage -Path $FilePath
        try {
            if (-not $pkg.Workbook.Worksheets[$SourceSheetName]) {
                throw "Worksheet '$SourceSheetName' not found in $fileName -- found: $(($pkg.Workbook.Worksheets | ForEach-Object { $_.Name }) -join ', ')"
            }
            $ws = $pkg.Workbook.Worksheets[$SourceSheetName]
            $headerCompanyName = $ws.Cells[$LocationHeaderRow, $LocationHeaderCol].Value
            $lastDataRow = Get-LastDataRow -Worksheet $ws -FirstDataRow ($HeaderRow + 1) -DateColumn $DateColumn -MaxScanRow $MaxScanRow -BlankRunToStop $BlankRunToStop
        }
        finally {
            Close-ExcelPackage $pkg -NoSave
        }

        $gateLocation = Resolve-GateLocation -HeaderCompanyName $headerCompanyName -FileName $fileName
        if (-not $gateLocation) {
            throw "Could not determine Gate_Location for '$fileName' -- header 'COMPANY NAME:' cell was '$headerCompanyName' and no known site token was found in the filename either. Add the new site to `$LocationMap if this is a new yard."
        }
        # Upper-cased once here so every downstream use -- the dedupe SQL
        # filter, the dedupe key, and the stored value -- stays consistent.
        $gateLocation = $gateLocation.ToUpperInvariant()
        if ($VarcharColumnBounds["Gate_Location"] -and $gateLocation.Length -gt $VarcharColumnBounds["Gate_Location"]) {
            $gateLocation = $gateLocation.Substring(0, $VarcharColumnBounds["Gate_Location"])
        }

        if ($lastDataRow -le $HeaderRow) {
            $excelRows = @()
        }
        else {
            # Bounded to the real last data row -- NOT the worksheet's
            # reported Dimension, which can be wildly inflated (some files
            # report their used range as the full ~1,048,576-row sheet even
            # though real data ends a few dozen rows in). Reading that
            # unbounded is what looks like a hang.
            # Wrapped in @() so a file with exactly one data row still comes
            # back as an array (a bare single PSCustomObject has no .Count).
            $excelRows = @(Import-Excel -Path $FilePath -WorksheetName $SourceSheetName -StartRow $HeaderRow -EndRow $lastDataRow)
        }
        $rowsRead = $excelRows.Count

        if ($rowsRead -eq 0) {
            $status = "NoData"
        }
        else {
            $dataTable = New-Object System.Data.DataTable
            [void]$dataTable.Columns.Add("In_DateTime")
            [void]$dataTable.Columns.Add("In_Date")
            [void]$dataTable.Columns.Add("In_Time")
            [void]$dataTable.Columns.Add("Out_DateTime")
            [void]$dataTable.Columns.Add("Out_Date")
            [void]$dataTable.Columns.Add("Out_Time")
            [void]$dataTable.Columns.Add("Company")
            [void]$dataTable.Columns.Add("Truck")
            [void]$dataTable.Columns.Add("Trailer")
            [void]$dataTable.Columns.Add("Operator")
            [void]$dataTable.Columns.Add("Comment")
            [void]$dataTable.Columns.Add("IDVerified")
            [void]$dataTable.Columns.Add("Gate_Location")
            [void]$dataTable.Columns.Add("Date_Log")

            # First pass: resolve every row's In/Out datetimes so we know the
            # file's actual date range up front (used to scope the existing-
            # key pull below), and so a per-row parse issue can be logged and
            # skipped without a second pass over the worksheet.
            $resolvedRows = New-Object System.Collections.Generic.List[object]
            $minDate = $null; $maxDate = $null

            $xi = 0
            foreach ($row in $excelRows) {
                $xi++                                   # sheet row = $HeaderRow + $xi
                $inDt  = Resolve-EventDateTime -RawDateCellValue $row.'DATE:' -RawTimeCellValue $row.'TIME IN:'
                $outDt = Resolve-EventDateTime -RawDateCellValue $row.'DATE:' -RawTimeCellValue $row.'TIME OUT:'

                if (-not $inDt -and -not $outDt) {
                    # The worksheet is a fixed ~500-row template, so most
                    # files carry a large block of genuinely blank rows below
                    # the real data (e.g. 21 real rows in a 500-row sheet is
                    # normal, not an error). Only warn when a blank-time row
                    # still has SOME other field populated -- that's a real
                    # data-entry anomaly worth a human's attention, whereas
                    # warning on every fully-blank template row would flood
                    # the log with hundreds of no-op lines per file.
                    $hasOtherData = @($row.CARRIER, $row.'TRUCK#', $row.'TRAILER#', $row.'OPERATOR:', $row.COMMENT, $row.'ID VERIFIED') |
                        Where-Object { -not [string]::IsNullOrWhiteSpace([string]$_) }
                    if ($hasOtherData) {
                        Write-Warning "Row with neither TIME IN nor TIME OUT, but other fields populated (Truck '$($row.'TRUCK#')') in $fileName -- row skipped."
                        $rowsRejected++         # FeedRun: a real row that couldn't be loaded (blank template rows are Skipped)
                        Add-RowException -SourceRow ($HeaderRow + $xi) -RecordKey ([string]$row.'TRUCK#') -FieldName "TIME IN / TIME OUT" `
                            -OriginalValue "" -ErrorCode "NO_TIME" `
                            -ErrorText "Neither TIME IN nor TIME OUT is filled in, so the row wasn't loaded. Add the time on the gate sheet and drop the file again." `
                            -OriginalLine ((@($row.'DATE:', $row.CARRIER, $row.'TRUCK#', $row.'TRAILER#', $row.'OPERATOR:', $row.COMMENT, $row.'ID VERIFIED') |
                                ForEach-Object { [string]$_ }) -join " | ")
                    }
                    $rowsExcluded++
                    continue
                }

                foreach ($d in @($inDt, $outDt)) {
                    if ($d) {
                        if (-not $minDate -or $d.Date -lt $minDate) { $minDate = $d.Date }
                        if (-not $maxDate -or $d.Date -gt $maxDate) { $maxDate = $d.Date }
                    }
                }

                $resolvedRows.Add([PSCustomObject]@{
                    Row   = $row
                    InDt  = $inDt
                    OutDt = $outDt
                })
            }

            # Pull existing keys for this location + date range so re-running
            # the same file (or a file whose range overlaps a prior one) is
            # detected as duplicates rather than double-inserted.
            $existingKeys = New-Object System.Collections.Generic.HashSet[string]

            if ($resolvedRows.Count -gt 0) {
                $keyCmd = $Connection.CreateCommand()
                $keyCmd.CommandText = "SELECT Truck, Trailer, In_DateTime, Out_DateTime FROM $TargetTable WHERE Gate_Location = @Loc AND ((In_Date BETWEEN @MinDate AND @MaxDate) OR (Out_Date BETWEEN @MinDate AND @MaxDate))"
                $null = $keyCmd.Parameters.AddWithValue("@Loc", $gateLocation)
                $null = $keyCmd.Parameters.AddWithValue("@MinDate", $minDate)
                $null = $keyCmd.Parameters.AddWithValue("@MaxDate", $maxDate)
                $reader = $null
                try {
                    $reader = $keyCmd.ExecuteReader()
                    while ($reader.Read()) {
                        $exTruck   = if ($reader["Truck"] -eq [DBNull]::Value) { "" } else { [string]$reader["Truck"] }
                        $exTrailer = if ($reader["Trailer"] -eq [DBNull]::Value) { "" } else { [string]$reader["Trailer"] }
                        $exIn      = if ($reader["In_DateTime"] -eq [DBNull]::Value) { $null } else { [datetime]$reader["In_DateTime"] }
                        $exOut     = if ($reader["Out_DateTime"] -eq [DBNull]::Value) { $null } else { [datetime]$reader["Out_DateTime"] }
                        [void]$existingKeys.Add((Get-RowDedupeKey -GateLocation $gateLocation -Truck $exTruck -Trailer $exTrailer -InDateTime $exIn -OutDateTime $exOut))
                    }
                }
                finally {
                    if ($reader -and -not $reader.IsClosed) { $reader.Close() }
                }
            }

            Write-Log ("  Existing rows in $TargetTable for Gate_Location=$gateLocation, $($minDate.ToString('yyyy-MM-dd'))..$($maxDate.ToString('yyyy-MM-dd')): $($existingKeys.Count)")

            $importStamp = Get-Date
            $seenInFile = New-Object System.Collections.Generic.HashSet[string]

            foreach ($resolved in $resolvedRows) {
                $row = $resolved.Row
                $inDt = $resolved.InDt
                $outDt = $resolved.OutDt

                # All text fields are stored upper-case for consistency (Rob, 2026-09-17).
                $truck   = if ($row.'TRUCK#') { [string]$row.'TRUCK#'.ToString().Trim().ToUpperInvariant() } else { "" }
                $trailer = if ($row.'TRAILER#') { [string]$row.'TRAILER#'.ToString().Trim().ToUpperInvariant() } else { "" }

                $rowKey = Get-RowDedupeKey -GateLocation $gateLocation -Truck $truck -Trailer $trailer -InDateTime $inDt -OutDateTime $outDt

                $isDbDuplicate = $existingKeys.Contains($rowKey)
                $isFileDuplicate = -not $isDbDuplicate -and $seenInFile.Contains($rowKey)

                if ($isDbDuplicate -or $isFileDuplicate) {
                    if ($isDbDuplicate) { $rowsDuplicateDb++ } else { $rowsDuplicateFile++ }
                    $duplicates.Add(@{
                        Type    = if ($isDbDuplicate) { "DatabaseDuplicate" } else { "FileDuplicate" }
                        Summary = (Format-GateRowSummary -Truck $truck -Trailer $trailer -InDateTime $inDt -OutDateTime $outDt)
                    })
                    continue
                }
                [void]$seenInFile.Add($rowKey)

                $dr = $dataTable.NewRow()
                # $inDt/$outDt (from Resolve-EventDateTime) are plain
                # [datetime] values or $null -- never .Value here (see
                # Get-RowDedupeKey's comment for why a Nullable wrapper
                # doesn't survive in a loosely-typed variable anyway).
                $dr["In_DateTime"]  = $(if ($inDt) { $inDt } else { [DBNull]::Value })
                $dr["In_Date"]      = $(if ($inDt) { $inDt.Date } else { [DBNull]::Value })
                $dr["In_Time"]      = $(if ($inDt) { $inDt.ToString("HH:mm") } else { [DBNull]::Value })
                $dr["Out_DateTime"] = $(if ($outDt) { $outDt } else { [DBNull]::Value })
                $dr["Out_Date"]     = $(if ($outDt) { $outDt.Date } else { [DBNull]::Value })
                $dr["Out_Time"]     = $(if ($outDt) { $outDt.ToString("HH:mm") } else { [DBNull]::Value })
                $dr["Company"]      = $(if ([string]::IsNullOrWhiteSpace($row.CARRIER)) { [DBNull]::Value } else { $row.CARRIER.ToString().Trim().ToUpperInvariant() })
                $dr["Truck"]        = $(if ($truck) { $truck } else { [DBNull]::Value })
                $dr["Trailer"]      = $(if ($trailer) { $trailer } else { [DBNull]::Value })
                $dr["Operator"]     = $(if ([string]::IsNullOrWhiteSpace($row.'OPERATOR:')) { [DBNull]::Value } else { $row.'OPERATOR:'.ToString().Trim().ToUpperInvariant() })
                $dr["Comment"]      = $(if ([string]::IsNullOrWhiteSpace($row.COMMENT)) { [DBNull]::Value } else { $row.COMMENT.ToString().Trim().ToUpperInvariant() })
                $dr["IDVerified"]   = $(if ([string]::IsNullOrWhiteSpace($row.'ID VERIFIED')) { [DBNull]::Value } else { $row.'ID VERIFIED'.ToString().Trim().ToUpperInvariant() })
                $dr["Gate_Location"] = $gateLocation
                $dr["Date_Log"]     = $importStamp

                # Truncate any varchar column that would overflow its
                # destination column's length (e.g. an unexpectedly long
                # COMMENT) rather than letting SqlBulkCopy abort the whole
                # file over one oversized cell.
                foreach ($col in $VarcharColumnBounds.Keys) {
                    $val = $dr[$col]
                    if ($null -eq $val -or $val -eq [DBNull]::Value) { continue }
                    $strVal = [string]$val
                    $maxLen = $VarcharColumnBounds[$col]
                    if ($strVal.Length -gt $maxLen) {
                        Write-Warning "Truck $truck in $fileName -- $col value '$strVal' (length $($strVal.Length)) exceeds varchar($maxLen) capacity, truncated to '$($strVal.Substring(0, $maxLen))'. Check the source data / mapping for this value."
                        $dr[$col] = $strVal.Substring(0, $maxLen)
                    }
                }

                $dataTable.Rows.Add($dr)
            }

            if ($dataTable.Rows.Count -gt 0) {
                $bulkCopy = New-Object System.Data.SqlClient.SqlBulkCopy($Connection)
                try {
                    $bulkCopy.DestinationTableName = $TargetTable
                    foreach ($dbCol in $dataTable.Columns.ColumnName) {
                        [void]$bulkCopy.ColumnMappings.Add($dbCol, $dbCol)
                    }
                    $bulkCopy.WriteToServer($dataTable)
                    $rowsInserted = $dataTable.Rows.Count
                    Write-Log ("  Bulk-loaded {0} row(s) into {1}." -f $rowsInserted, $TargetTable)
                }
                finally {
                    $bulkCopy.Close()
                }
            }

            # Duplicates: one WARNING summary per file, plus the first few
            # listed individually (a re-dropped file would otherwise log
            # hundreds of lines) -- same pattern as Import-FuelFile.
            if ($duplicates.Count -gt 0) {
                Write-Warning ("{0} -- {1} row(s) already in {2} and {3} repeated within the file were skipped." -f `
                    $fileName, $rowsDuplicateDb, $TargetTable, $rowsDuplicateFile)
                $shown = 0
                foreach ($dup in $duplicates) {
                    if ($shown -ge $MaxDuplicateDetail) { break }
                    $label = $(if ($dup.Type -eq "DatabaseDuplicate") { "already loaded" } else { "repeated in file" })
                    Write-Log ("    Skipped ({0}): {1}" -f $label, $dup.Summary)
                    $shown++
                }
                if ($duplicates.Count -gt $shown) {
                    Write-Log ("    ... and {0} more skipped duplicate(s)." -f ($duplicates.Count - $shown))
                }
            }
        }
    }
    catch {
        # Row counts are left as they were when the error hit -- rows that
        # weren't processed are NOT reported as "excluded" (matches
        # Import-FuelFile's convention). The failing line number/text is
        # still worth keeping on top of the bare exception message, though
        # -- "You cannot call a method on a null-valued expression" on its
        # own doesn't say WHICH line, and that's proven hard to pin down by
        # inspection alone.
        $status = "Failed"
        $lineInfo = if ($_.InvocationInfo) {
            " [line $($_.InvocationInfo.ScriptLineNumber): $($_.InvocationInfo.Line.Trim())]"
        } else { "" }
        $errorMessage = "$($_.Exception.Message)$lineInfo"
    }

    $endTime = Get-Date

    return [PSCustomObject]@{
        FileName           = $fileName
        FilePath           = $FilePath
        StartTime          = $startTime
        EndTime            = $endTime
        RowsRead           = $rowsRead
        RowsInserted       = $rowsInserted
        RowsDuplicateDb    = $rowsDuplicateDb
        RowsDuplicateFile  = $rowsDuplicateFile
        RowsExcluded       = $rowsExcluded
        RowsRejected       = $rowsRejected      # part of RowsExcluded (the rest are blank template rows: Skipped)
        DataFrom           = $minDate           # 2026-12-02: first / last gate day in the file (FeedRun DataFrom / DataTo)
        DataTo             = $maxDate
        Status             = $status
        ErrorMessage       = $errorMessage
    }
}

# ----------------------------------------------------------------------------
# Card-reader CSV (Brantford): every row -> dbo.GateCardEvent, then
# dbo.usp_GateCardLoad adds the granted swipes to dbo.GateData and fills
# Truck / Trailer. Same result object as Import-GateDataFile; RowsInserted
# = new card-reader rows (the GateData count is in the log line).
# ----------------------------------------------------------------------------

function Get-CardReaderSite {
    # "West Gate (Exit)" -> "WEST GATE" -> $CardReaderSiteMap value, or $null.
    param([string]$Reader)
    $key = ([string]$Reader).Trim().ToUpperInvariant() -replace '\s*\(EXIT\)\s*$', ''
    if ($CardReaderSiteMap.Contains($key)) { return $CardReaderSiteMap[$key] }
    return $null
}

function Get-CardValue {
    # Trimmed text, cut to the column's length, or DBNull when blank.
    param([object]$Value, [string]$Column)
    $s = ([string]$Value).Trim()
    if ($s -eq "") { return [DBNull]::Value }
    $max = $CardVarcharBounds[$Column]
    if ($max -and $s.Length -gt $max) { $s = $s.Substring(0, $max) }
    return $s
}

function Import-GateCardFile {
    param(
        [string]$FilePath,
        [System.Data.SqlClient.SqlConnection]$Connection
    )

    $fileName  = Split-Path $FilePath -Leaf
    $startTime = Get-Date
    $rowsRead = 0; $rowsInserted = 0; $rowsDuplicateDb = 0; $rowsDuplicateFile = 0; $rowsExcluded = 0; $rowsRejected = 0
    $status = "Success"; $errorMessage = $null

    try {
        $csvRows = @(Import-Csv -Path $FilePath)
        $rowsRead = $csvRows.Count

        if ($rowsRead -eq 0) {
            $status = "NoData"
        }
        else {
            $headers = @($csvRows[0].PSObject.Properties | ForEach-Object { $_.Name })
            $missing = @($CardRequiredHeaders | Where-Object { $headers -notcontains $_ })
            if ($missing.Count -gt 0) {
                throw "Not a card-reader export: column(s) $($missing -join ', ') missing (expected Date, Time, Event, Name, BitCount, Credential, Operator, Location, FloorMask)."
            }

            # One site per file, from the readers named in it.
            $sites = @{}
            foreach ($r in $csvRows) {
                $site = Get-CardReaderSite -Reader $r.Location
                if ($site) { $sites[$site] = $true }
            }
            if ($sites.Count -eq 0) {
                throw "No known card reader in $fileName (Location column has: $((@($csvRows | ForEach-Object { ([string]$_.Location).Trim() } | Sort-Object -Unique | Select-Object -First 5)) -join ', ')). Add the reader to `$CardReaderSiteMap."
            }
            if ($sites.Count -gt 1) {
                throw "Readers from more than one site in $fileName ($(@($sites.Keys) -join ', ')); expected one site per file."
            }
            $gateLocation = @($sites.Keys)[0]

            $dt = New-Object System.Data.DataTable
            [void]$dt.Columns.Add("Gate_Location", [string])
            [void]$dt.Columns.Add("EventDateTime", [datetime])
            [void]$dt.Columns.Add("EventType", [string])
            [void]$dt.Columns.Add("Granted", [bool])
            [void]$dt.Columns.Add("Direction", [string])
            [void]$dt.Columns.Add("CardName", [string])
            [void]$dt.Columns.Add("Credential", [string])
            [void]$dt.Columns.Add("BitCount", [int])
            [void]$dt.Columns.Add("Operator", [string])
            [void]$dt.Columns.Add("Reader", [string])
            [void]$dt.Columns.Add("SourceFile", [string])
            [void]$dt.Columns.Add("Date_Log", [datetime])

            $stamp = Get-Date
            $minDt = $null; $maxDt = $null; $badShown = 0
            $seen = New-Object System.Collections.Generic.HashSet[string]

            $ci = 1                                     # line 1 = the header
            foreach ($r in $csvRows) {
                $ci++
                $text = "{0} {1}" -f ([string]$r.Date).Trim(), ([string]$r.Time).Trim()
                $when = [datetime]::MinValue
                if (-not [datetime]::TryParseExact($text, $CardDateFormat, $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$when)) {
                    $rowsExcluded++; $rowsRejected++    # bad date: Rejected; a row with no event: Skipped
                    Add-RowException -SourceRow $ci -RecordKey (([string]$r.Name).Trim() + " / " + ([string]$r.Credential).Trim()) `
                        -FieldName "Date / Time" -OriginalValue $text -ErrorCode "BAD_DATE" `
                        -ErrorText "Date / time isn't dd-mm-yy hh:mm:ss, so the swipe wasn't loaded. Check the card-reader export's date format." `
                        -OriginalLine (($r.PSObject.Properties | ForEach-Object { [string]$_.Value }) -join ",")
                    if ($badShown -lt 5) {
                        Write-Warning "$fileName -- date/time '$text' isn't dd-mm-yy hh:mm:ss; row skipped."
                        $badShown++
                    }
                    continue
                }
                $eventType = ([string]$r.Event).Trim()
                if ($eventType -eq "") { $rowsExcluded++; continue }

                $reader  = ([string]$r.Location).Trim()
                $granted = $eventType -like "Access Granted*"
                $dir = $null
                if ($granted) { $dir = $(if ($reader -match '\(Exit\)\s*$') { "OUT" } else { "IN" }) }

                # Same columns as the table's unique index: repeats in the file are counted, not sent.
                $key = "{0}|{1}|{2}|{3}|{4}|{5}" -f $gateLocation, $when.ToString("yyyy-MM-dd HH:mm:ss"), $reader, $eventType,
                    ([string]$r.Credential).Trim(), ([string]$r.Name).Trim()
                if (-not $seen.Add($key)) { $rowsDuplicateFile++; continue }

                $bits = 0
                $dr = $dt.NewRow()
                $dr["Gate_Location"] = $gateLocation
                $dr["EventDateTime"] = $when
                $dr["EventType"]     = Get-CardValue $eventType "EventType"
                $dr["Granted"]       = [bool]$granted
                $dr["Direction"]     = $(if ($dir) { $dir } else { [DBNull]::Value })
                $dr["CardName"]      = Get-CardValue $r.Name "CardName"
                $dr["Credential"]    = Get-CardValue $r.Credential "Credential"
                $dr["BitCount"]      = $(if ([int]::TryParse(([string]$r.BitCount).Trim(), [ref]$bits)) { $bits } else { [DBNull]::Value })
                $dr["Operator"]      = Get-CardValue $r.Operator "Operator"
                $dr["Reader"]        = Get-CardValue $reader "Reader"
                $dr["SourceFile"]    = Get-CardValue $fileName "SourceFile"
                $dr["Date_Log"]      = $stamp
                $dt.Rows.Add($dr)

                if (-not $minDt -or $when -lt $minDt) { $minDt = $when }
                if (-not $maxDt -or $when -gt $maxDt) { $maxDt = $when }
            }
            if ($rowsExcluded -gt $badShown -and $badShown -gt 0) {
                Write-Log ("    ... {0} row(s) skipped in all (bad date/time or no event)." -f $rowsExcluded)
            }

            if ($dt.Rows.Count -gt 0) {
                # Rows already loaded are dropped by the table's unique index (IGNORE_DUP_KEY):
                # count before and after to know how many were new.
                $countSql = "SELECT COUNT(*) FROM $CardTargetTable WHERE Gate_Location = @Loc AND EventDateTime BETWEEN @Min AND @Max"
                $cmd = $Connection.CreateCommand()
                $cmd.CommandText = $countSql
                $null = $cmd.Parameters.AddWithValue("@Loc", $gateLocation)
                $null = $cmd.Parameters.AddWithValue("@Min", $minDt)
                $null = $cmd.Parameters.AddWithValue("@Max", $maxDt)
                $before = [int]$cmd.ExecuteScalar()

                $bulkCopy = New-Object System.Data.SqlClient.SqlBulkCopy($Connection)
                try {
                    $bulkCopy.DestinationTableName = $CardTargetTable
                    $bulkCopy.BulkCopyTimeout = 300
                    foreach ($dbCol in $dt.Columns.ColumnName) {
                        [void]$bulkCopy.ColumnMappings.Add($dbCol, $dbCol)
                    }
                    $bulkCopy.WriteToServer($dt)
                }
                finally {
                    $bulkCopy.Close()
                }

                $after = [int]$cmd.ExecuteScalar()
                $rowsInserted = $after - $before
                $rowsDuplicateDb = $dt.Rows.Count - $rowsInserted
                Write-Log ("  {0}: {1} card-reader row(s) {2:yyyy-MM-dd}..{3:yyyy-MM-dd}, {4} new in {5}." -f `
                    $gateLocation, $dt.Rows.Count, $minDt, $maxDt, $rowsInserted, $CardTargetTable)
            }

            # The card-reader export covers the month to date, so most rows of each file are already loaded: that is
            # normal and logged as INFO (2026-12-01). Only a file that brings NO new swipes is a WARNING (a stale or
            # re-dropped export).
            if ($rowsDuplicateDb -gt 0 -or $rowsDuplicateFile -gt 0) {
                $dupNote = "{0} -- {1} row(s) already in {2} and {3} repeated within the file were skipped." -f `
                    $fileName, $rowsDuplicateDb, $CardTargetTable, $rowsDuplicateFile
                if ($rowsInserted -eq 0) {
                    Write-Warning ($dupNote + " No new swipes in this file: an old export, or dropped twice?")
                }
                else {
                    Write-Log $dupNote
                }
            }

            # Granted swipes -> GateData, driver / truck / trailer matching. Runs even when
            # nothing was new (recent unmatched swipes are retried as GPS catches up).
            $load = $Connection.CreateCommand()
            $load.CommandText = "EXEC dbo.usp_GateCardLoad @Location = @Loc;"
            $load.CommandTimeout = 900
            $null = $load.Parameters.AddWithValue("@Loc", $gateLocation)
            $reader2 = $load.ExecuteReader()
            try {
                if ($reader2.Read()) {
                    Write-Log ("  {0}: {1} swipe(s) added to {2}, {3} given a truck / trailer. {4} of {5} granted swipes have a truck; {6} cardholder(s) not matched to a driver{7}." -f `
                        $gateLocation, $reader2["GateRowsAdded"], $TargetTable, $reader2["GateRowsGivenTruck"],
                        $reader2["SwipesWithTruck"], $reader2["GrantedSwipes"], $reader2["CardholdersWithoutDriver"],
                        $(if ([bool]$reader2["YardPointFound"]) { "" } else { "; no Brantford yard point in GPSPlace, so the yard-GPS step was skipped" }))
                }
            }
            finally {
                $reader2.Close()
            }
        }
    }
    catch {
        $status = "Failed"
        $lineInfo = if ($_.InvocationInfo) {
            " [line $($_.InvocationInfo.ScriptLineNumber): $($_.InvocationInfo.Line.Trim())]"
        } else { "" }
        $errorMessage = "$($_.Exception.Message)$lineInfo"
    }

    return [PSCustomObject]@{
        FileName           = $fileName
        FilePath           = $FilePath
        StartTime          = $startTime
        EndTime            = (Get-Date)
        RowsRead           = $rowsRead
        RowsInserted       = $rowsInserted
        RowsDuplicateDb    = $rowsDuplicateDb
        RowsDuplicateFile  = $rowsDuplicateFile
        RowsExcluded       = $rowsExcluded
        RowsRejected       = $rowsRejected
        DataFrom           = $(if ($minDt) { $minDt.Date } else { $null })     # 2026-12-02: first / last swipe day in the file
        DataTo             = $(if ($maxDt) { $maxDt.Date } else { $null })
        Status             = $status
        ErrorMessage       = $errorMessage
    }
}

# ----------------------------------------------------------------------------
# Main -- skipped when the script is dot-sourced (lets the parsers be tested
# against sample workbooks without a database)
#
# Task flow (same as the other Task scripts):
#   Start Task -> work (count line per step) -> TaskHeader status -> End
#   Task -> exit 0 (OK) / 1 (anything else). An unexpected error logs TASK
#   FAILED, sets TaskHeader to FAILED (best effort) and exits 1 without an
#   End Task row.
# ----------------------------------------------------------------------------

if ($MyInvocation.InvocationName -eq '.') { return }

$exitCode  = 1
$connection = $null

try {
    Start-ImportTask
    Write-Log ("Input: {0} | Processed: {1} | Failed: {2} | Target: {3}/{4}" -f $InputPath, $ArchivePath, $ErrorPath, $SqlServer, $Database)

    # --- Prerequisites ---------------------------------------------------
    if (-not (Test-Path $InputPath)) { throw "Input path not found: $InputPath" }
    foreach ($p in @($ArchivePath, $ErrorPath)) {
        if (-not (Test-Path $p)) {
            New-Item -ItemType Directory -Path $p -Force | Out-Null
            Write-Log "Created folder $p"
        }
    }

    try {
        Import-Module ImportExcel -ErrorAction Stop
    }
    catch {
        throw "ImportExcel module could not be loaded for account $([Environment]::UserName): $($_.Exception.Message). Install it with: Install-Module ImportExcel -Scope AllUsers"
    }
    Write-Log ("ImportExcel {0} loaded." -f (Get-Module ImportExcel).Version)

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);MultipleActiveResultSets=True;"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()
    Write-Log ("Connected to {0}/{1} as {2}." -f $SqlServer, $Database, $credential.UserName)

    # --- Find files --------------------------------------------------------
    # "~$..." files are Excel lock files for workbooks open on someone's
    # desktop -- never data. The Belleville and Finch/Toronto daily XLSX files
    # and the Brantford card-reader CSVs can land in the same folder; each is
    # routed independently (header cell for XLSX, reader names for CSV).
    $files = @(if (Test-Path $InputPath -PathType Leaf) {
        Get-Item $InputPath
    }
    else {
        Get-ChildItem -Path $InputPath -File |
            Where-Object { ($_.Extension -eq ".xlsx" -or $_.Extension -eq ".csv") -and $_.Name -notlike '~$*' } |
            Sort-Object LastWriteTime
    })
    Write-Log ("Files found: {0}" -f $files.Count)

    # --- Import each file ---------------------------------------------------
    $results = New-Object System.Collections.Generic.List[object]
    $lastImported = $null
    $i = 0
    foreach ($file in $files) {
        $i++
        Write-Log ("File {0} of {1}: {2} ({3:N0} KB, modified {4})" -f $i, $files.Count, $file.Name, ($file.Length / 1KB), $file.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))

        if ($file.Extension -eq ".csv") {
            $result = Import-GateCardFile -FilePath $file.FullName -Connection $connection
        }
        else {
            $result = Import-GateDataFile -FilePath $file.FullName -Connection $connection
        }
        $results.Add($result)
        if ($result.Status -ne "Failed") { $lastImported = @{ Name = $file.Name; LastWriteTime = $file.LastWriteTime } }

        if ($result.Status -eq "Failed") {
            # One line with the reason, so the cause is on the same row in
            # TaskExecutionLog. One bulk copy per file, so a failure saves
            # nothing (no partial-insert case to call out).
            Write-Log ("  Result: FAILED -- {0} (rows read {1}; nothing was saved; file moved to Failed)" -f $result.ErrorMessage, $result.RowsRead) -Level ERROR
        }
        else {
            Write-Log ("  Result: {0}. Rows read {1}, inserted {2}, duplicates {3} (table) / {4} (file), excluded {5}." -f `
                $result.Status, $result.RowsRead, $result.RowsInserted, $result.RowsDuplicateDb, $result.RowsDuplicateFile, $result.RowsExcluded)
        }

        $destFolder = if ($result.Status -eq "Failed") { $ErrorPath } else { $ArchivePath }
        # one TaskExecutionLog row for this file (Intranet Import Schedule) + its FeedRun row and rejected rows
        $fileDetail = $(if ($result.Status -eq "Failed") { $result.ErrorMessage }
            else { "{0} rows inserted, {1} duplicate, {2} excluded" -f $result.RowsInserted, ($result.RowsDuplicateDb + $result.RowsDuplicateFile), $result.RowsExcluded })
        $counts = $null
        if ($result.Status -ne "Failed") {
            $counts = @{ Received = $result.RowsRead; Inserted = $result.RowsInserted; Updated = 0; Rejected = $result.RowsRejected
                         Duplicate = ($result.RowsDuplicateDb + $result.RowsDuplicateFile); Skipped = ($result.RowsExcluded - $result.RowsRejected)
                         DataFrom = $result.DataFrom; DataTo = $result.DataTo }
        }
        [void](Complete-ImportFile -File $file -Folder $destFolder -Result $result.Status -Detail $fileDetail -Counts $counts -StartedAt $result.StartTime)
    }

    $ok      = @($results | Where-Object { $_.Status -eq "Success" })
    $noData  = @($results | Where-Object { $_.Status -eq "NoData" })
    $failed  = @($results | Where-Object { $_.Status -eq "Failed" })
    $sumOf = { param($list, $prop) $t = 0; foreach ($r in $list) { $t += [int]$r.$prop }; $t }
    $inserted = & $sumOf $results "RowsInserted"
    $dupDb    = & $sumOf $results "RowsDuplicateDb"
    $dupFile  = & $sumOf $results "RowsDuplicateFile"
    $excluded = & $sumOf $results "RowsExcluded"
    Write-Log ("Imports: {0} file(s), {1} OK, {2} no data, {3} failed. Rows: {4} inserted, {5} duplicate (table), {6} duplicate (file), {7} excluded." -f `
        $results.Count, $ok.Count, $noData.Count, $failed.Count, $inserted, $dupDb, $dupFile, $excluded)

    # --- TaskHeader status, End Task (CooneyImport): FAILED / WARNING / OK from what was logged ---------
    # LastFileName / LastFileDate = the last file imported (not failed) in this run; LastFileCount = files picked up.
    $message = $(if ($results.Count -eq 0) { "No files to import." } else {
        "Files: {0} OK, {1} no data, {2} failed. Rows: {3} inserted, {4} duplicate, {5} excluded." -f `
            $ok.Count, $noData.Count, $failed.Count, $inserted, ($dupDb + $dupFile), $excluded })
    $exitCode = Complete-ImportTask -Message $message -Failed:($failed.Count -gt 0) `
        -FileName $(if ($lastImported) { $lastImported.Name } else { $null }) `
        -FileDate $(if ($lastImported) { $lastImported.LastWriteTime } else { $null }) `
        -FileCount $results.Count
}
catch {
    $exitCode = Stop-ImportTaskFailed $_
}
finally {
    if ($connection) { try { $connection.Close() } catch { } }
    Close-ImportTask
}

exit $exitCode
