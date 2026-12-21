<?php
/*
 * PTO fuel rebate upload (Task 24, ImportPTORebate).
 *
 * Reads one uploaded workbook from Holly Transportation Services and saves it:
 *   Rebate_per_unit_per_Month.xlsx -> dbo.PTORebateMonthly (unit x month, every sheet)
 *   Client_Status.xlsx (top table)  -> dbo.PTORebateClaim   (one row per claim period)
 * The file type is recognised from its content, not its name.
 *
 * No libraries: the .xlsx is read with ZipArchive + SimpleXML (php-zip, php-xml).
 * Saves go through dbo.usp_PTORebate_Save / dbo.usp_PTORebateClaim_Save in one
 * transaction (all or nothing), under the pto_upload login. Logging goes to the
 * shared Task tables (TaskDetails Start / End Task, TaskExecutionLog lines,
 * TaskHeader status) like every other routine.
 *
 * PHP 7.4+ (no PHP 8-only functions). pdo_dblib note: bound parameters arrive
 * as quoted strings, so every value is passed to a proc parameter (implicit
 * conversion) and never used in arithmetic.
 *
 * Config (in /etc/ops-reports/config.php, next to DB_DSN):
 *   define('PTO_DB_USER', 'pto_upload');
 *   define('PTO_DB_PASS', '...');
 *   define('PTO_ARCHIVE_DIR', '/var/lib/ops-reports/pto-rebate');   // optional: keeps a copy of each upload
 */

if (!defined('PTO_TASK_NUMBER'))   define('PTO_TASK_NUMBER', 24);
if (!defined('PTO_TASK_NAME'))     define('PTO_TASK_NAME', 'ImportPTORebate');
if (!defined('PTO_MAX_BYTES'))     define('PTO_MAX_BYTES', 10 * 1024 * 1024);
if (!defined('PTO_TOLERANCE'))     define('PTO_TOLERANCE', 0.01);

// ---------------------------------------------------------------------------
// .xlsx reader
// Returns [ sheetName => ['cells' => [row => [col => value]], 'maxRow' => n, 'maxCol' => n] ]
// Values: string, float, or a 'Y-m-d' / 'Y-m-d H:i:s' string for date-formatted
// numbers. Throws when a formula has no saved value (open and save in Excel).
// ---------------------------------------------------------------------------

function pto_xlsx_read(string $path): array
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('PHP zip extension is not installed (apt-get install php-zip).');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('The file is not a readable .xlsx workbook (an old .xls? Open it in Excel and save as .xlsx).');

    $read = function ($name) use ($zip) {
        $xml = $zip->getFromName($name);
        if ($xml === false) return null;
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        libxml_use_internal_errors($prev);
        return $doc === false ? null : $doc;
    };

    $wb = $read('xl/workbook.xml');
    if (!$wb) { $zip->close(); throw new RuntimeException('The workbook has no xl/workbook.xml (not an Excel .xlsx file).'); }
    $date1904 = isset($wb->workbookPr) && in_array((string)$wb->workbookPr['date1904'], ['1', 'true'], true);

    // Sheet name -> part path
    $rels = [];
    $relDoc = $read('xl/_rels/workbook.xml.rels');
    if ($relDoc) foreach ($relDoc->Relationship as $r) {
        $t = (string)$r['Target'];
        $t = ($t !== '' && $t[0] === '/') ? ltrim($t, '/') : 'xl/' . $t;
        $rels[(string)$r['Id']] = $t;
    }
    $rNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    // Shared strings
    $shared = [];
    $ss = $read('xl/sharedStrings.xml');
    if ($ss) foreach ($ss->si as $si) $shared[] = pto_xml_text($si);

    // Styles: which cell formats are dates
    $dateStyles = [];
    $st = $read('xl/styles.xml');
    if ($st) {
        $custom = [];
        if (isset($st->numFmts)) foreach ($st->numFmts->numFmt as $nf) $custom[(int)$nf['numFmtId']] = (string)$nf['formatCode'];
        $i = 0;
        if (isset($st->cellXfs)) foreach ($st->cellXfs->xf as $xf) {
            $id = (int)$xf['numFmtId'];
            $isDate = ($id >= 14 && $id <= 22) || ($id >= 45 && $id <= 47) || ($id >= 27 && $id <= 36) || ($id >= 50 && $id <= 58);
            if (!$isDate && isset($custom[$id])) {
                $code = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', $custom[$id]);   // drop literals, colours, escapes
                $isDate = (bool)preg_match('/[dmyhs]/i', $code) && !preg_match('/^[#0.,%\s-]*$/', $code);
            }
            $dateStyles[$i++] = $isDate;
        }
    }

    $sheets = [];
    $uncalculated = 0;
    foreach ($wb->sheets->sheet as $sh) {
        $name = (string)$sh['name'];
        $rid = (string)$sh->attributes($rNs)['id'];
        if (!isset($rels[$rid])) continue;
        $doc = $read($rels[$rid]);
        if (!$doc || !isset($doc->sheetData)) { $sheets[$name] = ['cells' => [], 'maxRow' => 0, 'maxCol' => 0]; continue; }
        $cells = []; $maxRow = 0; $maxCol = 0;
        foreach ($doc->sheetData->row as $row) {
            foreach ($row->c as $c) {
                $ref = (string)$c['r'];
                if (!preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) continue;
                $col = pto_col_index($m[1]); $r = (int)$m[2];
                $t = (string)$c['t'];
                $hasV = isset($c->v);
                $v = $hasV ? (string)$c->v : null;
                if (!$hasV && isset($c->f) && $t !== 'inlineStr') { $uncalculated++; continue; }
                switch ($t) {
                    case 's':         $val = $shared[(int)$v] ?? ''; break;
                    case 'inlineStr': $val = isset($c->is) ? pto_xml_text($c->is) : ''; break;
                    case 'str':       $val = (string)$v; break;
                    case 'b':         $val = $v === '1' ? 'TRUE' : 'FALSE'; break;
                    case 'e':         $val = null; break;
                    default:
                        if ($v === null || $v === '') { $val = null; break; }
                        $num = (float)$v;
                        $s = (int)$c['s'];
                        $val = !empty($dateStyles[$s]) ? pto_excel_date($num, $date1904) : $num;
                }
                if ($val === null || $val === '') continue;
                if (is_string($val)) { $val = trim(preg_replace('/\s+/u', ' ', $val)); if ($val === '') continue; }
                $cells[$r][$col] = $val;
                if ($r > $maxRow) $maxRow = $r;
                if ($col > $maxCol) $maxCol = $col;
            }
        }
        $sheets[$name] = ['cells' => $cells, 'maxRow' => $maxRow, 'maxCol' => $maxCol];
    }
    $zip->close();
    if ($uncalculated > 0) throw new RuntimeException("$uncalculated formula cell(s) have no saved value. Open the file in Excel, save it, and upload it again.");
    if (!$sheets) throw new RuntimeException('The workbook has no worksheets.');
    return $sheets;
}

function pto_xml_text(SimpleXMLElement $node): string
{
    if (isset($node->t) && !isset($node->r)) return (string)$node->t;
    $s = '';
    foreach ($node->r as $run) $s .= (string)$run->t;
    if ($s === '' && isset($node->t)) $s = (string)$node->t;
    return $s;
}

function pto_col_index(string $letters): int
{
    $n = 0;
    for ($i = 0; $i < strlen($letters); $i++) $n = $n * 26 + (ord($letters[$i]) - 64);
    return $n;
}

function pto_excel_date(float $serial, bool $date1904): string
{
    $days = (int)floor($serial);
    $secs = (int)round(($serial - $days) * 86400);
    $base = $date1904 ? new DateTime('1904-01-01') : new DateTime('1899-12-30');
    $base->modify("+$days day");
    if ($secs > 0) { $base->modify("+$secs second"); return $base->format('Y-m-d H:i:s'); }
    return $base->format('Y-m-d');
}

// Cell helpers
function pto_cell(array $sheet, int $r, int $c) { return $sheet['cells'][$r][$c] ?? null; }
function pto_text(array $sheet, int $r, int $c): string { $v = pto_cell($sheet, $r, $c); return is_string($v) ? $v : ($v === null ? '' : (string)$v); }
function pto_num(array $sheet, int $r, int $c)
{
    $v = pto_cell($sheet, $r, $c);
    if (is_float($v) || is_int($v)) return (float)$v;
    if (is_string($v)) { $t = str_replace([',', '$', ' '], '', $v); if ($t !== '' && is_numeric($t)) return (float)$t; }
    return null;
}
function pto_date(array $sheet, int $r, int $c)
{
    $v = pto_cell($sheet, $r, $c);
    if (is_string($v) && preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m)) return $m[1];
    if (is_string($v) && ($ts = strtotime($v)) !== false && preg_match('/\d{4}/', $v)) return date('Y-m-d', $ts);
    return null;
}
function pto_find(array $sheet, string $pattern, int $maxRow = 0): ?array
{
    $limit = $maxRow > 0 ? min($maxRow, $sheet['maxRow']) : $sheet['maxRow'];
    for ($r = 1; $r <= $limit; $r++) {
        if (!isset($sheet['cells'][$r])) continue;
        foreach ($sheet['cells'][$r] as $c => $v) if (is_string($v) && preg_match($pattern, $v)) return [$r, $c];
    }
    return null;
}
function pto_month_number(string $text): ?int
{
    $t = strtolower(trim($text));
    if (!preg_match('/^([a-z]{3})[a-z]*\.?$/', $t, $m)) return null;
    $map = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    return $map[$m[1]] ?? null;
}
function pto_unit($v): ?string
{
    if (is_float($v) || is_int($v)) return (floor($v) == $v) ? (string)(int)$v : null;
    $t = trim((string)$v);
    if (preg_match('/^\d+\.0+$/', $t)) $t = (string)(int)$t;
    return preg_match('/^[A-Za-z0-9-]{1,10}$/', $t) ? $t : null;
}
function pto_money($v): string { return $v === null ? '-' : '$' . number_format((float)$v, 2); }

// ---------------------------------------------------------------------------
// File type
// ---------------------------------------------------------------------------

function pto_detect_type(array $sheets): string
{
    foreach ($sheets as $s) if (pto_find($s, '/^submission date range$/i', 60)) return 'status';
    foreach ($sheets as $s) {
        $h = pto_find($s, '/^unit$/i', 10);
        if ($h) for ($c = $h[1] + 1; $c <= $s['maxCol']; $c++)
            if (pto_month_number(pto_text($s, $h[0], $c)) || pto_month_number(pto_text($s, $h[0] + 1, $c))) return 'rebate';
    }
    throw new RuntimeException('This is not a PTO rebate file: no "Unit" / month table (rebate per unit) and no "Submission Date Range" table (client status) was found.');
}

// ---------------------------------------------------------------------------
// Rebate per unit per month: one sheet per claim period, e.g. "January to June, 2026".
// Row "Unit" (+ "Number" under it), month names on that row or the next, a
// "Total" column and a "Total" row. Blank cells are not stored; a 0 is.
// ---------------------------------------------------------------------------

function pto_parse_rebate(array $sheets, array &$log): array
{
    $rows = []; $seen = [];
    foreach ($sheets as $name => $s) {
        $h = pto_find($s, '/^unit$/i', 10);
        if (!$h) { if ($s['maxRow'] > 0) $log[] = ['INFO', "Sheet \"$name\": no Unit table, skipped."]; continue; }
        [$hr, $unitCol] = $h;

        // Year and period from the sheet name ("Jully to December, 2025")
        if (!preg_match('/(20\d{2})/', $name, $ym)) throw new RuntimeException("Sheet \"$name\": no year in the sheet name.");
        $year = (int)$ym[1];
        $nameMonths = [];
        foreach (preg_split('/[^A-Za-z]+/', $name) as $w) if ($w !== '' && ($n = pto_month_number($w))) $nameMonths[] = $n;

        // Month and Total columns (header row or the row under it)
        $monthCols = []; $totalCol = null;
        for ($c = $unitCol + 1; $c <= $s['maxCol']; $c++) {
            foreach ([$hr, $hr + 1] as $r) {
                $t = pto_text($s, $r, $c);
                if ($t === '') continue;
                if (($n = pto_month_number($t))) { $monthCols[$c] = $n; break; }
                if (preg_match('/^total/i', $t)) { $totalCol = $c; break; }
            }
        }
        if (!$monthCols) throw new RuntimeException("Sheet \"$name\": no month columns next to Unit.");
        $first = min($monthCols); $last = max($monthCols);
        if ($nameMonths) {
            $pStart = min($nameMonths); $pEnd = max($nameMonths);
            if ($first < $pStart || $last > $pEnd)
                $log[] = ['WARNING', "Sheet \"$name\": the month columns run " . date('F', mktime(0, 0, 0, $first, 1)) . ' to ' . date('F', mktime(0, 0, 0, $last, 1)) . ', outside the period in the sheet name.'];
            $first = min($first, $pStart); $last = max($last, $pEnd);
        }
        $periodStart = sprintf('%04d-%02d-01', $year, $first);
        $periodEnd = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $last)));

        // Unit rows down to "Total"
        $colSums = array_fill_keys(array_keys($monthCols), 0.0);
        $totalRow = null; $units = 0; $values = 0;
        for ($r = $hr + 1; $r <= $s['maxRow']; $r++) {
            $a = pto_cell($s, $r, $unitCol);
            if ($a === null) continue;
            if (is_string($a) && preg_match('/^total/i', $a)) { $totalRow = $r; break; }
            if (is_string($a) && preg_match('/^number$/i', $a)) continue;
            $unit = pto_unit($a);
            if ($unit === null) { $log[] = ['WARNING', "Sheet \"$name\" row $r: unit \"$a\" is not a unit number; row skipped."]; continue; }
            $units++; $rowSum = 0.0;
            foreach ($monthCols as $c => $mn) {
                $raw = pto_cell($s, $r, $c);
                if ($raw === null) continue;
                $v = pto_num($s, $r, $c);
                if ($v === null) { $log[] = ['WARNING', "Sheet \"$name\" unit $unit: \"$raw\" in " . date('F', mktime(0, 0, 0, $mn, 1)) . ' is not an amount; skipped.']; continue; }
                $month = sprintf('%04d-%02d-01', $year, $mn);
                $key = "$unit|$month";
                if (isset($seen[$key])) { $log[] = ['WARNING', "Unit $unit " . date('M Y', strtotime($month)) . " is on sheet \"{$seen[$key]}\" and \"$name\"; the first is kept."]; continue; }
                $seen[$key] = $name;
                $rows[] = ['Unit' => $unit, 'RebateMonth' => $month, 'Rebate' => $v, 'ClaimPeriodStart' => $periodStart, 'ClaimPeriodEnd' => $periodEnd, 'SheetName' => $name];
                $rowSum += $v; $colSums[$c] += $v; $values++;
            }
            if ($totalCol !== null && ($t = pto_num($s, $r, $totalCol)) !== null && abs($t - $rowSum) > PTO_TOLERANCE)
                $log[] = ['WARNING', "Sheet \"$name\" unit $unit: the months add up to " . pto_money($rowSum) . ' but the Total column is ' . pto_money($t) . '.'];
        }

        $sheetTotal = array_sum($colSums);
        if ($totalRow !== null) {
            foreach ($monthCols as $c => $mn) {
                $t = pto_num($s, $totalRow, $c);
                if ($t !== null && abs($t - $colSums[$c]) > PTO_TOLERANCE)
                    $log[] = ['WARNING', "Sheet \"$name\": " . date('F', mktime(0, 0, 0, $mn, 1)) . ' units add up to ' . pto_money($colSums[$c]) . ' but the Total row is ' . pto_money($t) . '.'];
            }
            if ($totalCol !== null && ($t = pto_num($s, $totalRow, $totalCol)) !== null && abs($t - $sheetTotal) > PTO_TOLERANCE)
                $log[] = ['WARNING', "Sheet \"$name\": the units add up to " . pto_money($sheetTotal) . ' but the sheet total is ' . pto_money($t) . '.'];
        } else {
            $log[] = ['WARNING', "Sheet \"$name\": no Total row, so the sheet could not be checked."];
        }
        $log[] = ['INFO', sprintf('Sheet "%s": %s to %s, %d units, %d unit-months, total %s.', $name, $periodStart, $periodEnd, $units, $values, pto_money($sheetTotal))];
    }
    if (!$rows) throw new RuntimeException('No rebate amounts were found in the workbook.');
    return $rows;
}

// ---------------------------------------------------------------------------
// Client status: only the top table ("Submission Date Range" .. "Total Rebate
// Recovered"): from / to dates, claim type, Pending, Received. "Updated On:".
// ---------------------------------------------------------------------------

function pto_parse_status(array $sheets, array &$log): array
{
    $s = null; $name = null;
    foreach ($sheets as $n => $sh) if (pto_find($sh, '/^submission date range$/i', 60)) { $s = $sh; $name = $n; break; }
    [$hr, $startCol] = pto_find($s, '/^submission date range$/i', 60);

    $typeCol = $pendCol = $recvCol = null;
    foreach ($s['cells'][$hr] as $c => $v) {
        if (!is_string($v)) continue;
        if (preg_match('/^claim type$/i', $v)) $typeCol = $c;
        elseif (preg_match('/^pending$/i', $v)) $pendCol = $c;
        elseif (preg_match('/^received$/i', $v)) $recvCol = $c;
    }
    if (!$typeCol || (!$pendCol && !$recvCol)) throw new RuntimeException('Client status: the table header needs Claim Type and Pending / Received columns.');

    $updatedOn = null;
    if (($u = pto_find($s, '/^updated on/i', $hr))) {
        for ($c = $u[1] + 1; $c <= $u[1] + 4 && !$updatedOn; $c++) $updatedOn = pto_date($s, $u[0], $c);
    }
    if (!$updatedOn) $log[] = ['WARNING', 'Client status: no "Updated On:" date found; an older sheet could overwrite newer statuses.'];

    $rows = []; $sumPend = 0.0; $sumRecv = 0.0; $totalRow = null;
    for ($r = $hr + 1; $r <= $s['maxRow']; $r++) {
        $a = pto_cell($s, $r, $startCol);
        if (is_string($a) && preg_match('/^total/i', $a)) { $totalRow = $r; break; }
        if (!isset($s['cells'][$r])) continue;
        $from = pto_date($s, $r, $startCol);
        $to = null;
        for ($c = $startCol + 1; $c < $typeCol && !$to; $c++) $to = pto_date($s, $r, $c);
        $type = pto_text($s, $r, $typeCol);
        if (!$from && !$to && $type === '') continue;
        if (!$from || !$to) {
            if (is_string($a) && $a !== '' && !$from) break;      // next section heading
            $log[] = ['WARNING', "Client status row $r: the date range is incomplete; row skipped."]; continue;
        }
        if ($type === '') { $log[] = ['WARNING', "Client status row $r ($from to $to): no claim type; row skipped."]; continue; }
        $pend = $pendCol ? pto_num($s, $r, $pendCol) : null;
        $recv = $recvCol ? pto_num($s, $r, $recvCol) : null;
        $status = ($recv !== null && $recv != 0) ? 'Received' : 'Pending';
        if ($pend !== null && $recv !== null && $pend != 0 && $recv != 0) $log[] = ['WARNING', "Client status $from to $to: both Pending and Received have amounts; saved as Received."];
        if ($pend === null && $recv === null) $log[] = ['WARNING', "Client status $from to $to: no amount; saved as Pending with no amount."];
        $rows[] = ['PeriodStart' => $from, 'PeriodEnd' => $to, 'ClaimType' => substr($type, 0, 50), 'Status' => $status,
                   'PendingAmount' => $pend === null ? null : round($pend, 2), 'ReceivedAmount' => $recv === null ? null : round($recv, 2),
                   'StatusUpdatedOn' => $updatedOn];
        $sumPend += (float)$pend; $sumRecv += (float)$recv;
    }
    if (!$rows) throw new RuntimeException('Client status: no claim rows under "Submission Date Range".');
    if ($totalRow !== null) {
        if ($pendCol && ($t = pto_num($s, $totalRow, $pendCol)) !== null && abs($t - $sumPend) > PTO_TOLERANCE)
            $log[] = ['WARNING', 'Client status: Pending adds up to ' . pto_money($sumPend) . ' but the total is ' . pto_money($t) . '.'];
        if ($recvCol && ($t = pto_num($s, $totalRow, $recvCol)) !== null && abs($t - $sumRecv) > PTO_TOLERANCE)
            $log[] = ['WARNING', 'Client status: Received adds up to ' . pto_money($sumRecv) . ' but the total is ' . pto_money($t) . '.'];
    }
    $log[] = ['INFO', sprintf('Client status (sheet "%s", updated %s): %d claim periods, pending %s, received %s.', $name, $updatedOn ?: '?', count($rows), pto_money($sumPend), pto_money($sumRecv))];
    return ['rows' => $rows, 'updatedOn' => $updatedOn];
}

// ---------------------------------------------------------------------------
// Database and Task logging
// ---------------------------------------------------------------------------

function pto_pdo(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        if (!defined('PTO_DB_USER') || !defined('PTO_DB_PASS')) throw new RuntimeException('PTO_DB_USER / PTO_DB_PASS are not set in config.php.');
        $pdo = new PDO(DB_DSN, PTO_DB_USER, PTO_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }
    return $pdo;
}

function pto_exec(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    foreach ($params as $k => $v) $st->bindValue($k, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->execute();
    // The procs return one result set (SET NOCOUNT ON); the Task procs may return none.
    $rows = [];
    for ($i = 0; $i < 5; $i++) {
        try { $r = $st->fetchAll(); if ($r) { $rows = $r; break; } } catch (PDOException $e) { }
        try { if (!$st->nextRowset()) break; } catch (PDOException $e) { break; }
    }
    $st->closeCursor();
    return $rows;
}

class PtoTaskLog
{
    public $warnings = 0; public $errors = 0; public $lines = [];
    private $pdo; private $server; private $ip; private $sqlOk = true;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->server = substr(gethostname() ?: 'Intranet', 0, 100);
        $this->ip = $_SERVER['SERVER_ADDR'] ?? (gethostbyname($this->server) ?: null);
    }
    public function log(string $level, string $msg): void
    {
        if ($level === 'WARNING') $this->warnings++;
        if ($level === 'ERROR') $this->errors++;
        $this->lines[] = [$level, $msg];
        if (!$this->sqlOk) return;
        try {
            pto_exec($this->pdo, 'EXEC dbo.InsertTaskExecutionLog ' . (int)PTO_TASK_NUMBER . ', :s, :ip, :lvl, :msg',
                [':s' => $this->server, ':ip' => $this->ip, ':lvl' => $level, ':msg' => mb_substr($msg, 0, 4000)]);
        } catch (Throwable $e) {
            $this->sqlOk = false;
            $this->lines[] = ['WARNING', 'Task logging to SQL failed: ' . $e->getMessage()];
        }
    }
    public function detail(string $step, string $duration): void
    {
        pto_exec($this->pdo, 'EXEC dbo.InsertTaskDetailRecord ' . (int)PTO_TASK_NUMBER . ', :s, :ip, :step, :dur, :d',
            [':s' => $this->server, ':ip' => $this->ip, ':step' => $step, ':dur' => $duration, ':d' => PTO_TASK_NAME]);
    }
    public function header(string $status, string $message, ?string $file, ?string $fileDate, int $count, string $runStamp): void
    {
        pto_exec($this->pdo, 'EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = ' . (int)PTO_TASK_NUMBER . ', @Status = :st, @Message = :m, @FileName = :f, @FileDate = :fd, @FileCount = ' . (int)$count . ', @RunStamp = :rs',
            [':st' => $status, ':m' => mb_substr($message, 0, 4000), ':f' => $file, ':fd' => $fileDate, ':rs' => $runStamp]);
    }
}

function pto_duration(float $secs): string
{
    $h = (int)floor($secs / 3600); $m = (int)floor(($secs % 3600) / 60); $s = (int)floor($secs) % 60; $cs = (int)floor(($secs - floor($secs)) * 100);
    return sprintf('%02d:%02d:%02d.%02d', $h, $m, $s, $cs);
}

// ---------------------------------------------------------------------------
// The upload: parse, save in one transaction, log. Returns
// ['status' => OK|WARNING|FAILED, 'type' => rebate|status|null, 'message' => ..., 'lines' => [[level, msg]], 'counts' => [...]]
// ---------------------------------------------------------------------------

function pto_import_upload(string $tmpPath, string $originalName, string $uploadedBy = ''): array
{
    $start = microtime(true);
    $runStamp = date('Y-m-d\TH:i:s');
    $originalName = substr(basename(preg_replace('/[^\w .()-]+/', '_', $originalName)), 0, 200);
    $result = ['status' => 'FAILED', 'type' => null, 'message' => '', 'lines' => [], 'counts' => []];

    try { $pdo = pto_pdo(); }
    catch (Throwable $e) { $result['message'] = 'Database connection failed: ' . $e->getMessage(); $result['lines'][] = ['ERROR', $result['message']]; return $result; }

    $task = new PtoTaskLog($pdo);
    $headerDone = false;
    try {
        $task->detail('Start Task', '0');
        $task->log('INFO', sprintf('===== %s (Task %d) upload: %s (%s KB)%s =====', PTO_TASK_NAME, PTO_TASK_NUMBER, $originalName,
            number_format(filesize($tmpPath) / 1024), $uploadedBy !== '' ? " by $uploadedBy" : ''));

        if (!preg_match('/\.xlsx$/i', $originalName)) throw new RuntimeException('Only .xlsx files can be uploaded (an .xls must be saved as .xlsx in Excel first).');
        if (filesize($tmpPath) > PTO_MAX_BYTES) throw new RuntimeException('The file is larger than ' . (PTO_MAX_BYTES / 1048576) . ' MB.');

        $parseLog = [];
        $sheets = pto_xlsx_read($tmpPath);
        $type = pto_detect_type($sheets);
        $result['type'] = $type;
        $task->log('INFO', 'Recognised as: ' . ($type === 'rebate' ? 'rebate per unit per month' : 'client status'));

        if ($type === 'rebate') {
            $rows = pto_parse_rebate($sheets, $parseLog);
        } else {
            $st = pto_parse_status($sheets, $parseLog);
            $rows = $st['rows'];
        }
        foreach ($parseLog as $l) $task->log($l[0], $l[1]);

        $counts = ['Inserted' => 0, 'Updated' => 0, 'Unchanged' => 0, 'Older' => 0];
        $changes = [];
        $pdo->beginTransaction();
        try {
            foreach ($rows as $row) {
                if ($type === 'rebate') {
                    $r = pto_exec($pdo, 'EXEC dbo.usp_PTORebate_Save @Unit = :u, @RebateMonth = :m, @Rebate = :r, @ClaimPeriodStart = :ps, @ClaimPeriodEnd = :pe, @SheetName = :sh, @SourceFile = :f', [
                        ':u' => $row['Unit'], ':m' => $row['RebateMonth'], ':r' => sprintf('%.6F', $row['Rebate']),
                        ':ps' => $row['ClaimPeriodStart'], ':pe' => $row['ClaimPeriodEnd'], ':sh' => substr($row['SheetName'], 0, 50), ':f' => $originalName]);
                    $action = $r[0]['Action'] ?? 'Unchanged';
                    if ($action === 'Updated' && count($changes) < 25)
                        $changes[] = sprintf('Unit %s %s: %s -> %s', $row['Unit'], date('M Y', strtotime($row['RebateMonth'])), pto_money($r[0]['OldRebate']), pto_money($row['Rebate']));
                } else {
                    $r = pto_exec($pdo, 'EXEC dbo.usp_PTORebateClaim_Save @PeriodStart = :ps, @PeriodEnd = :pe, @ClaimType = :t, @Status = :st, @PendingAmount = :pa, @ReceivedAmount = :ra, @StatusUpdatedOn = :u, @SourceFile = :f', [
                        ':ps' => $row['PeriodStart'], ':pe' => $row['PeriodEnd'], ':t' => $row['ClaimType'], ':st' => $row['Status'],
                        ':pa' => $row['PendingAmount'] === null ? null : sprintf('%.2F', $row['PendingAmount']),
                        ':ra' => $row['ReceivedAmount'] === null ? null : sprintf('%.2F', $row['ReceivedAmount']),
                        ':u' => $row['StatusUpdatedOn'], ':f' => $originalName]);
                    $action = $r[0]['Action'] ?? 'Unchanged';
                    $label = sprintf('%s to %s %s', $row['PeriodStart'], $row['PeriodEnd'], $row['ClaimType']);
                    if ($action === 'Updated')
                        $changes[] = sprintf('%s: %s %s -> %s %s', $label, $r[0]['OldStatus'], pto_money($r[0]['OldReceived'] ?? $r[0]['OldPending']),
                            $row['Status'], pto_money($row['ReceivedAmount'] ?? $row['PendingAmount']));
                    if ($action === 'Older')
                        $changes[] = sprintf('%s: not changed, this sheet (updated %s) is older than the one already loaded (updated %s).', $label, $row['StatusUpdatedOn'], $r[0]['OldUpdatedOn']);
                }
                $counts[$action] = ($counts[$action] ?? 0) + 1;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw new RuntimeException('Saving failed, nothing was saved: ' . $e->getMessage());
        }

        foreach ($changes as $c) $task->log(strpos($c, 'older than') !== false ? 'WARNING' : 'INFO', $c);
        $what = $type === 'rebate' ? 'unit-months' : 'claim periods';
        $msg = sprintf('%s: %d %s, %d new, %d changed, %d unchanged%s.', $originalName, count($rows), $what, $counts['Inserted'], $counts['Updated'], $counts['Unchanged'],
            $counts['Older'] ? ", {$counts['Older']} skipped (older sheet)" : '');
        if ($task->warnings > 0) $msg .= " {$task->warnings} warning(s), see TaskExecutionLog.";
        $status = $task->errors > 0 ? 'FAILED' : ($task->warnings > 0 ? 'WARNING' : 'OK');

        $fileDate = ($type === 'status' && !empty($st['updatedOn'])) ? $st['updatedOn'] . 'T00:00:00' : $runStamp;
        $task->header($status, $msg, $originalName, $fileDate, 1, $runStamp);
        $headerDone = true;
        $task->log($status === 'OK' ? 'INFO' : 'WARNING', "Status: $status -- $msg");
        $result = ['status' => $status, 'type' => $type, 'message' => $msg, 'lines' => [], 'counts' => $counts + ['Rows' => count($rows)]];
    } catch (Throwable $e) {
        $task->log('ERROR', 'TASK FAILED: ' . $e->getMessage());
        $result['message'] = $e->getMessage();
        if (!$headerDone) {
            try { $task->header('FAILED', 'TASK FAILED: ' . $e->getMessage(), $originalName, null, 1, $runStamp); }
            catch (Throwable $e2) { $task->lines[] = ['ERROR', 'Could not record FAILED in TaskHeader: ' . $e2->getMessage()]; }
        }
    }
    try { $task->detail('End Task', pto_duration(microtime(true) - $start)); } catch (Throwable $e) { $task->lines[] = ['WARNING', 'Could not write End Task: ' . $e->getMessage()]; }
    $result['lines'] = $task->lines;

    // Keep a copy: <archive>/Processed or /Failed/yyyyMMdd_HHmmss_<name>
    if (defined('PTO_ARCHIVE_DIR') && PTO_ARCHIVE_DIR) {
        $dir = rtrim(PTO_ARCHIVE_DIR, '/') . '/' . ($result['status'] === 'FAILED' ? 'Failed' : 'Processed');
        if ((is_dir($dir) || @mkdir($dir, 0750, true)) && @copy($tmpPath, $dir . '/' . date('Ymd_His') . '_' . preg_replace('/^(\d{8}_\d{6}_)+/', '', $originalName))) { }
        else $result['lines'][] = ['WARNING', "Could not keep a copy of the file in $dir."];
    }
    return $result;
}
