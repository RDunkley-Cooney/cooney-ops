<?php
/*
 * Asset wash payables upload (Task 25, ImportAssetWashes).
 *
 * Reads a truck or trailer wash log workbook (one sheet per year; columns
 * Date, Truck|Trailer, Invoice, Vendor) and loads it into
 *   dbo.WashVendor  (new vendor names are added)
 *   dbo.WashInvoice (one header per vendor + invoice #; cost blank until keyed / PDF)
 *   dbo.WashLine    (one row per unit washed)
 * Summary sheets ("Trucks", "Trailers") and anything without a Date column are skipped.
 * The workbook is cumulative, so a re-upload only adds what's new; nothing is deleted.
 *
 * No libraries: the .xlsx is read with ZipArchive + SimpleXML (php-zip, php-xml).
 * Rows go to dbo.usp_WashLog_Stage as XML in chunks, then dbo.usp_WashLog_Merge
 * does the set-based load, all in one transaction under the wash_upload login.
 * Logging goes to the shared Task tables (Task 25) like every other routine.
 *
 * Config (/var/www/intranet/config/config.php, next to DB_DSN):
 *   define('WASH_DB_USER', 'wash_upload');
 *   define('WASH_DB_PASS', '...');
 *   define('WASH_ARCHIVE_DIR', '/var/lib/intranet/asset-washes');   // optional copy of each upload
 *
 * PHP 7.4+. pdo_dblib: values go to proc parameters as strings (implicit conversion).
 */

if (!defined('WASH_TASK_NUMBER')) define('WASH_TASK_NUMBER', 25);
if (!defined('WASH_TASK_NAME'))   define('WASH_TASK_NAME', 'ImportAssetWashes');
if (!defined('WASH_MAX_BYTES'))   define('WASH_MAX_BYTES', 20 * 1024 * 1024);
if (!defined('WASH_CHUNK'))       define('WASH_CHUNK', 250);

// ---------------------------------------------------------------------------
// .xlsx reader (same as the PTO rebate upload's)
// ---------------------------------------------------------------------------

function wash_xlsx_read(string $path): array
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
    if ($ss) foreach ($ss->si as $si) $shared[] = wash_xml_text($si);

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
                $col = wash_col_index($m[1]); $r = (int)$m[2];
                $t = (string)$c['t'];
                $hasV = isset($c->v);
                $v = $hasV ? (string)$c->v : null;
                if (!$hasV && isset($c->f) && $t !== 'inlineStr') { $uncalculated++; continue; }
                switch ($t) {
                    case 's':         $val = $shared[(int)$v] ?? ''; break;
                    case 'inlineStr': $val = isset($c->is) ? wash_xml_text($c->is) : ''; break;
                    case 'str':       $val = (string)$v; break;
                    case 'b':         $val = $v === '1' ? 'TRUE' : 'FALSE'; break;
                    case 'e':         $val = null; break;
                    default:
                        if ($v === null || $v === '') { $val = null; break; }
                        $num = (float)$v;
                        $s = (int)$c['s'];
                        $val = !empty($dateStyles[$s]) ? wash_excel_date($num, $date1904) : $num;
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

function wash_xml_text(SimpleXMLElement $node): string
{
    if (isset($node->t) && !isset($node->r)) return (string)$node->t;
    $s = '';
    foreach ($node->r as $run) $s .= (string)$run->t;
    if ($s === '' && isset($node->t)) $s = (string)$node->t;
    return $s;
}

function wash_col_index(string $letters): int
{
    $n = 0;
    for ($i = 0; $i < strlen($letters); $i++) $n = $n * 26 + (ord($letters[$i]) - 64);
    return $n;
}

function wash_excel_date(float $serial, bool $date1904): string
{
    $days = (int)floor($serial);
    $secs = (int)round(($serial - $days) * 86400);
    $base = $date1904 ? new DateTime('1904-01-01') : new DateTime('1899-12-30');
    $base->modify("+$days day");
    if ($secs > 0) { $base->modify("+$secs second"); return $base->format('Y-m-d H:i:s'); }
    return $base->format('Y-m-d');
}

// Cell helpers
function wash_cell(array $sheet, int $r, int $c) { return $sheet['cells'][$r][$c] ?? null; }
function wash_text(array $sheet, int $r, int $c): string { $v = wash_cell($sheet, $r, $c); return is_string($v) ? $v : ($v === null ? '' : (string)$v); }
function wash_num(array $sheet, int $r, int $c)
{
    $v = wash_cell($sheet, $r, $c);
    if (is_float($v) || is_int($v)) return (float)$v;
    if (is_string($v)) { $t = str_replace([',', '$', ' '], '', $v); if ($t !== '' && is_numeric($t)) return (float)$t; }
    return null;
}
function wash_date(array $sheet, int $r, int $c)
{
    $v = wash_cell($sheet, $r, $c);
    if (is_string($v) && preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m)) return $m[1];
    if (is_string($v) && ($ts = strtotime($v)) !== false && preg_match('/\d{4}/', $v)) return date('Y-m-d', $ts);
    return null;
}

// ---------------------------------------------------------------------------
// Wash log parser
// Returns ['rows' => [[AssetType, Sheet, Row, WashDate, Unit, Invoice, Vendor], ...], 'assetTypes' => [...]]
// ---------------------------------------------------------------------------

function wash_serial_from_date(string $ymd): int
{
    // a number Excel shows as a date (unit 2003 formatted d-mmm = 26-Jun-1905)
    $d = new DateTime(substr($ymd, 0, 10));
    return (int)round(($d->getTimestamp() - (new DateTime('1899-12-30'))->getTimestamp()) / 86400);
}

function wash_code($v): ?string
{
    // unit / invoice: whole numbers without ".0", text trimmed
    if ($v === null) return null;
    if (is_float($v) || is_int($v)) return (floor($v) == $v) ? sprintf('%.0f', $v) : rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
    $t = trim(preg_replace('/\s+/u', ' ', (string)$v));
    return $t === '' ? null : $t;
}

function wash_parse_log(array $sheets, string $fileName, array &$log): array
{
    $rows = [];
    $types = [];
    $yearOff = []; $noVendor = 0; $noInvoice = 0; $fixedUnits = [];
    $seen = []; $dupes = [];

    foreach ($sheets as $name => $s) {
        // Header: a row in the first 5 with "Date" and Truck / Trailer / Unit
        $hr = null; $cols = [];
        for ($r = 1; $r <= min(5, $s['maxRow']) && !$hr; $r++) {
            if (!isset($s['cells'][$r])) continue;
            $c = [];
            foreach ($s['cells'][$r] as $col => $v) {
                if (!is_string($v)) continue;
                $t = strtolower(trim($v));
                if ($t === 'date') $c['date'] = $col;
                elseif (in_array($t, ['truck', 'trailer', 'unit', 'unit #', 'unit#'], true)) { $c['unit'] = $col; $c['unitLabel'] = $t; }
                elseif (preg_match('/^invoice/', $t)) $c['inv'] = $col;
                elseif ($t === 'vendor') $c['vendor'] = $col;
            }
            if (isset($c['date'], $c['unit'])) { $hr = $r; $cols = $c; }
        }
        if (!$hr) { if ($s['maxRow'] > 0) $log[] = ['INFO', "Sheet \"$name\": no Date / Truck / Trailer header, skipped (summary sheet)."]; continue; }

        if ($cols['unitLabel'] === 'truck') $type = 'Truck';
        elseif ($cols['unitLabel'] === 'trailer') $type = 'Trailer';
        elseif (preg_match('/trailer/i', $fileName)) $type = 'Trailer';
        elseif (preg_match('/truck|tractor/i', $fileName)) $type = 'Truck';
        else throw new RuntimeException("Sheet \"$name\": the unit column is headed \"Unit\", so it can't tell trucks from trailers. Head it Truck or Trailer.");
        $types[$type] = true;
        $sheetYear = preg_match('/^(19|20)\d{2}$/', trim($name)) ? (int)$name : null;

        $count = 0;
        for ($r = $hr + 1; $r <= $s['maxRow']; $r++) {
            if (!isset($s['cells'][$r])) continue;
            $rawUnit = wash_cell($s, $r, $cols['unit']);
            $date = wash_date($s, $r, $cols['date']);
            if ($rawUnit === null && $date === null) continue;
            if ($rawUnit === null) { $log[] = ['WARNING', "Sheet \"$name\" row $r: a date ($date) with no unit; skipped."]; continue; }
            if ($date === null) { $log[] = ['WARNING', "Sheet \"$name\" row $r: unit " . wash_code($rawUnit) . " with no wash date; skipped."]; continue; }

            if (is_string($rawUnit) && preg_match('/^\d{4}-\d{2}-\d{2}/', $rawUnit)) {
                $unit = (string)wash_serial_from_date($rawUnit);
                $fixedUnits[] = "\"$name\" row $r -> $unit";
            } else $unit = wash_code($rawUnit);
            if ($unit === null || !preg_match('/^[A-Za-z0-9-]{1,10}$/', $unit)) { $log[] = ['WARNING', "Sheet \"$name\" row $r: unit \"$unit\" is not a unit number; skipped."]; continue; }

            $inv = isset($cols['inv']) ? wash_code(wash_cell($s, $r, $cols['inv'])) : null;
            if ($inv !== null && strlen($inv) > 30) { $log[] = ['WARNING', "Sheet \"$name\" row $r: invoice \"$inv\" is longer than 30 characters; cut."]; $inv = substr($inv, 0, 30); }
            $vendor = isset($cols['vendor']) ? wash_code(wash_cell($s, $r, $cols['vendor'])) : null;
            if ($vendor !== null) $vendor = substr($vendor, 0, 100);
            if ($vendor === null) $noVendor++;
            if ($inv === null) $noInvoice++;
            if ($sheetYear && (int)substr($date, 0, 4) !== $sheetYear) $yearOff["$type \"$name\""] = ($yearOff["$type \"$name\""] ?? 0) + 1;

            $key = "$type|$unit|$date|$inv|$vendor";
            if (isset($seen[$key])) $dupes[] = "$type $unit $date invoice " . ($inv ?? '-') . " (\"$name\" rows {$seen[$key]} and $r)";
            else $seen[$key] = $r;

            $rows[] = [$type, (string)$name, $r, $date, $unit, $inv, $vendor];
            $count++;
        }
        $log[] = ['INFO', sprintf('Sheet "%s": %d %s wash line(s).', $name, $count, strtolower($type))];
    }

    if (!$rows) throw new RuntimeException('No wash lines found: the workbook needs sheets with Date and Truck (or Trailer) columns.');
    if ($fixedUnits) $log[] = ['WARNING', 'Unit typed as a date in Excel, read back as the number: ' . implode('; ', $fixedUnits) . '. Check these units.'];
    if ($yearOff) {
        $parts = []; foreach ($yearOff as $k => $n) $parts[] = "$k: $n";
        $log[] = ['INFO', 'Wash dates outside their sheet\'s year (loaded by the wash date): ' . implode(', ', $parts) . '.'];
    }
    if ($noVendor) $log[] = ['INFO', "$noVendor line(s) with no vendor, loaded under vendor \"Unknown\"."];
    if ($noInvoice) $log[] = ['INFO', "$noInvoice line(s) with no invoice #, grouped as NOINV-yyyymmdd (one per vendor per wash date)."];
    if ($dupes) $log[] = ['WARNING', count($dupes) . ' line(s) listed twice (same unit, date, invoice and vendor), loaded as a second wash: ' . implode('; ', array_slice($dupes, 0, 10)) . (count($dupes) > 10 ? '; ...' : '') . '.'];
    return ['rows' => $rows, 'assetTypes' => array_keys($types)];
}

// ---------------------------------------------------------------------------
// Database and Task logging
// ---------------------------------------------------------------------------

function wash_pdo(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        if (!defined('WASH_DB_USER') || !defined('WASH_DB_PASS')) throw new RuntimeException('WASH_DB_USER / WASH_DB_PASS are not set in config.php.');
        $pdo = new PDO(DB_DSN, WASH_DB_USER, WASH_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    }
    return $pdo;
}

function wash_exec(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    foreach ($params as $k => $v) $st->bindValue($k, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->execute();
    $rows = [];
    for ($i = 0; $i < 5; $i++) {
        try { $r = $st->fetchAll(); if ($r) { $rows = $r; break; } } catch (PDOException $e) { }
        try { if (!$st->nextRowset()) break; } catch (PDOException $e) { break; }
    }
    $st->closeCursor();
    return $rows;
}

class WashTaskLog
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
            wash_exec($this->pdo, 'EXEC dbo.InsertTaskExecutionLog ' . (int)WASH_TASK_NUMBER . ', :s, :ip, :lvl, :msg',
                [':s' => $this->server, ':ip' => $this->ip, ':lvl' => $level, ':msg' => mb_substr($msg, 0, 4000)]);
        } catch (Throwable $e) {
            $this->sqlOk = false;
            $this->lines[] = ['WARNING', 'Task logging to SQL failed: ' . $e->getMessage()];
        }
    }
    public function detail(string $step, string $duration): void
    {
        wash_exec($this->pdo, 'EXEC dbo.InsertTaskDetailRecord ' . (int)WASH_TASK_NUMBER . ', :s, :ip, :step, :dur, :d',
            [':s' => $this->server, ':ip' => $this->ip, ':step' => $step, ':dur' => $duration, ':d' => WASH_TASK_NAME]);
    }
    public function header(string $status, string $message, ?string $file, ?string $fileDate, int $count, string $runStamp): void
    {
        wash_exec($this->pdo, 'EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = ' . (int)WASH_TASK_NUMBER . ', @Status = :st, @Message = :m, @FileName = :f, @FileDate = :fd, @FileCount = ' . (int)$count . ', @RunStamp = :rs',
            [':st' => $status, ':m' => mb_substr($message, 0, 4000), ':f' => $file, ':fd' => $fileDate, ':rs' => $runStamp]);
    }
}

function wash_duration(float $secs): string
{
    $h = (int)floor($secs / 3600); $m = (int)floor(($secs % 3600) / 60); $s = (int)floor($secs) % 60; $cs = (int)floor(($secs - floor($secs)) * 100);
    return sprintf('%02d:%02d:%02d.%02d', $h, $m, $s, $cs);
}

function wash_guid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function wash_xml_chunk(array $rows): string
{
    $x = '<r>';
    foreach ($rows as $r) {
        [$type, $sheet, $row, $date, $unit, $inv, $vendor] = $r;
        $e = function ($v) { return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); };
        $x .= '<l t="' . $e($type) . '" s="' . $e($sheet) . '" n="' . (int)$row . '" d="' . $e($date) . '" u="' . $e($unit) . '"'
            . ($inv !== null ? ' i="' . $e($inv) . '"' : '') . ($vendor !== null ? ' v="' . $e($vendor) . '"' : '') . '/>';
    }
    return $x . '</r>';
}

// ---------------------------------------------------------------------------
// The upload. Returns ['status' => OK|WARNING|FAILED, 'message', 'lines' => [[level, text]], 'counts' => [...]]
// ---------------------------------------------------------------------------

function wash_import_upload(string $tmpPath, string $originalName, string $uploadedBy = ''): array
{
    $start = microtime(true);
    $runStamp = date('Y-m-d\TH:i:s');
    $originalName = substr(basename(preg_replace('/[^\w .()&-]+/', '_', $originalName)), 0, 200);
    $storedName = date('Ymd_His') . '_' . preg_replace('/^(\d{8}_\d{6}_)+/', '', $originalName);
    $result = ['status' => 'FAILED', 'message' => '', 'lines' => [], 'counts' => []];

    try { $pdo = wash_pdo(); }
    catch (Throwable $e) { $result['message'] = 'Database connection failed: ' . $e->getMessage(); $result['lines'][] = ['ERROR', $result['message']]; return $result; }

    $task = new WashTaskLog($pdo);
    $headerDone = false;
    try {
        $task->detail('Start Task', '0');
        $task->log('INFO', sprintf('===== %s (Task %d) upload: %s (%s KB)%s =====', WASH_TASK_NAME, WASH_TASK_NUMBER, $originalName,
            number_format(filesize($tmpPath) / 1024), $uploadedBy !== '' ? " by $uploadedBy" : ''));
        if (!preg_match('/\.xlsx$/i', $originalName)) throw new RuntimeException('Only .xlsx files can be uploaded (save an .xls as .xlsx in Excel first).');
        if (filesize($tmpPath) > WASH_MAX_BYTES) throw new RuntimeException('The file is larger than ' . (WASH_MAX_BYTES / 1048576) . ' MB.');

        $parseLog = [];
        $sheets = wash_xlsx_read($tmpPath);
        $parsed = wash_parse_log($sheets, $originalName, $parseLog);
        foreach ($parseLog as $l) $task->log($l[0], $l[1]);
        $rows = $parsed['rows'];
        $task->log('INFO', sprintf('%d wash line(s) read (%s).', count($rows), implode(' + ', $parsed['assetTypes'])));

        $loadId = wash_guid();
        $pdo->beginTransaction();
        try {
            foreach (array_chunk($rows, WASH_CHUNK) as $chunk) {
                wash_exec($pdo, 'EXEC dbo.usp_WashLog_Stage @LoadID = :id, @Xml = :x', [':id' => $loadId, ':x' => wash_xml_chunk($chunk)]);
            }
            $m = wash_exec($pdo, 'EXEC dbo.usp_WashLog_Merge @LoadID = :id, @SourceFile = :f', [':id' => $loadId, ':f' => $storedName]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw new RuntimeException('Saving failed, nothing was saved: ' . $e->getMessage());
        }
        $m = $m[0] ?? [];
        $counts = ['LinesInFile' => (int)($m['LinesInFile'] ?? 0), 'LinesAdded' => (int)($m['LinesAdded'] ?? 0),
                   'LinesAlreadyLoaded' => (int)($m['LinesAlreadyLoaded'] ?? 0), 'InvoicesAdded' => (int)($m['InvoicesAdded'] ?? 0),
                   'VendorsAdded' => (int)($m['VendorsAdded'] ?? 0)];
        if ($counts['VendorsAdded'] > 0)
            $task->log('WARNING', 'New vendor name(s) added to the vendor list: ' . ($m['NewVendors'] ?? '?') . '. Fill in their details, or merge them into an existing vendor if it is another spelling.');

        $msg = sprintf('%s: %d wash line(s), %d new, %d already loaded; %d new invoice(s), %d new vendor(s).', $originalName,
            $counts['LinesInFile'], $counts['LinesAdded'], $counts['LinesAlreadyLoaded'], $counts['InvoicesAdded'], $counts['VendorsAdded']);
        if ($task->warnings > 0) $msg .= " {$task->warnings} warning(s), see TaskExecutionLog.";
        $status = $task->errors > 0 ? 'FAILED' : ($task->warnings > 0 ? 'WARNING' : 'OK');
        $task->header($status, $msg, $storedName, $runStamp, 1, $runStamp);
        $headerDone = true;
        $task->log($status === 'OK' ? 'INFO' : 'WARNING', "Status: $status -- $msg");
        $result = ['status' => $status, 'message' => $msg, 'lines' => [], 'counts' => $counts];
    } catch (Throwable $e) {
        $task->log('ERROR', 'TASK FAILED: ' . $e->getMessage());
        $result['message'] = $e->getMessage();
        if (!$headerDone) {
            try { $task->header('FAILED', 'TASK FAILED: ' . $e->getMessage(), $storedName, null, 1, $runStamp); }
            catch (Throwable $e2) { $task->lines[] = ['ERROR', 'Could not record FAILED in TaskHeader: ' . $e2->getMessage()]; }
        }
    }
    try { $task->detail('End Task', wash_duration(microtime(true) - $start)); } catch (Throwable $e) { $task->lines[] = ['WARNING', 'Could not write End Task: ' . $e->getMessage()]; }
    $result['lines'] = $task->lines;

    if (defined('WASH_ARCHIVE_DIR') && WASH_ARCHIVE_DIR) {
        $dir = rtrim(WASH_ARCHIVE_DIR, '/') . '/' . ($result['status'] === 'FAILED' ? 'Failed' : 'Processed');
        if (!((is_dir($dir) || @mkdir($dir, 0750, true)) && @copy($tmpPath, $dir . '/' . $storedName)))
            $result['lines'][] = ['WARNING', "Could not keep a copy of the file in $dir."];
    }
    return $result;
}
