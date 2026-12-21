<?php
// JSON endpoint for Payables > Wash Payables.
//   GET  action=invoice  vendor, number   -> the invoice header (WashInvoice) and its unit lines (vWashLineCost)   [report_ro]
//   POST action=setCost  vendor, number, date, amount, fuel, tax, total, notes -> usp_WashInvoice_SetCost (CostSource 'Keyed')
//   POST action=saveVendor  id (blank = add), name, address1, address2, city, province, postal, contact, phone, email, truck, trailer, active, notes
//   POST action=mergeVendor from, to      -> usp_WashVendor_Merge
define('API_ENDPOINT', true);
ini_set('display_errors', '0');   // a stray PHP warning must never break the JSON reply
ob_start();
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payables-washes');
require __DIR__ . '/_lib.php';
header('Content-Type: application/json');

function respond(bool $ok, string $error = '', array $extra = [], int $code = 200) {
    $stray = ob_get_level() ? trim((string)ob_get_clean()) : '';
    if ($stray !== '') error_log('payables/washes/api.php stray output: ' . substr($stray, 0, 500));
    http_response_code($code);
    echo json_encode($ok ? (['success' => true] + $extra) : ['success' => false, 'error' => $error], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    exit;
}
function wclean($k, int $max = 100): string { return mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max); }
function wmoney($k, bool $required = false): ?string {
    $s = str_replace([',', '$', ' '], '', (string)($_POST[$k] ?? ''));
    if ($s === '') { if ($required) respond(false, 'Enter the ' . $k, [], 400); return null; }
    if (!is_numeric($s) || (float)$s < 0 || (float)$s > 10000000) respond(false, 'Enter a valid amount for ' . $k, [], 400);
    return number_format((float)$s, 2, '.', '');
}
/** True when the column exists (the optional SQL scripts add some). */
function wash_has_col(string $table, string $col): bool { try { return get_pdo()->query("SELECT COL_LENGTH('" . $table . "', '" . $col . "') AS L")->fetch()['L'] !== null; } catch (Throwable $e) { return false; } }
function dbmsg(Throwable $e): string { $m = trim(preg_replace('/^.*\]\s*/', '', safe_err($e))); return $m !== '' ? $m : trim(safe_err($e)); }

/** The first pages of a PDF as small JPEG data URLs, so the invoice can be looked at beside the numbers ([] when they cannot be made). Needs pdftoppm (poppler-utils, installed with pdftotext). */
function wash_pdf_pages(string $pdfPath, int $max = 4): array {
    $base = tempnam(sys_get_temp_dir(), 'washimg'); $out = [];
    try {
        $proc = @proc_open(['timeout', '40', 'pdftoppm', '-r', '85', '-jpeg', '-jpegopt', 'quality=70', '-f', '1', '-l', (string)$max, $pdfPath, $base], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) { stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($proc); }
        $files = glob($base . '-*.jpg') ?: []; sort($files, SORT_NATURAL);
        foreach ($files as $f) { $b = (string)@file_get_contents($f); if ($b !== '' && strlen($b) < 1200000) $out[] = 'data:image/jpeg;base64,' . base64_encode($b); }
    } finally { @unlink($base); foreach (glob($base . '-*.jpg') ?: [] as $f) @unlink($f); }
    return $out;
}

/** Run a command and return [stdout, exit code, stderr]. */
function wash_run(array $cmd): array {
    $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return ['', 127, 'could not start'];
    $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    return [$o, proc_close($proc), $e];
}

/** True when the bytes are a JPEG or PNG picture (a photo or scan of a paper invoice). */
function wash_is_image(string $b): bool { return strncmp($b, "\xFF\xD8\xFF", 3) === 0 || strncmp($b, "\x89PNG", 4) === 0; }

/** The text of a photo of an invoice, read by OCR (tesseract, after ImageMagick has cleaned the picture up), and a small copy of the picture to show. Returns [text, pages, error]. */
function wash_image_text(string $bytes): array {
    $tmp = tempnam(sys_get_temp_dir(), 'washocr'); $clean = $tmp . '.png'; $pages = [];
    try {
        file_put_contents($tmp, $bytes);
        [$o, $c] = wash_run(['timeout', '60', 'convert', $tmp . '[0]', '-auto-orient', '-colorspace', 'Gray', '-resize', '150%', '-lat', '40x40-6%', '-negate', '-negate', $clean]);
        if ($c === 127 || !is_file($clean)) return ['', [], $c === 127 ? 'ImageMagick is not installed on the server (sudo apt install imagemagick)' : 'The picture could not be read'];
        [$text, $c2, $e2] = wash_run(['timeout', '90', 'tesseract', $clean, 'stdout', '--psm', '6']);
        if ($c2 === 127) return ['', [], 'tesseract is not installed on the server (sudo apt install tesseract-ocr)'];
        [$jpg] = wash_run(['timeout', '30', 'convert', $tmp . '[0]', '-auto-orient', '-resize', '1000x', '-quality', '70', 'jpg:-']);
        if ($jpg !== '' && strlen($jpg) < 1200000) $pages[] = 'data:image/jpeg;base64,' . base64_encode($jpg);
        return [$text, $pages, ''];
    } finally { @unlink($tmp); @unlink($clean); }
}

/** The Anthropic API key (define('ANTHROPIC_API_KEY', '...'); in config/config.php). Without it photos are read by OCR only. */
function wash_ai_key(): string { return defined('ANTHROPIC_API_KEY') ? trim((string)ANTHROPIC_API_KEY) : ''; }

/** Turn what Claude returned for a photo of an invoice (decoded JSON) into the same array the PDF readers return. */
function wash_ai_build(array $j): array {
    $num = function ($v) { return is_numeric($v) ? round((float)$v, 2) : null; };
    $iso = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($v)) && checkdate((int)substr(trim($v), 5, 2), (int)substr(trim($v), 8, 2), (int)substr(trim($v), 0, 4)) ? trim($v) : ''; };
    $unit = function ($u) { $u = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string)$u)); return preg_match('/^\d{1,5}[A-Z]{0,2}$/', $u) ? $u : ''; };
    $out = ['vendorText' => trim((string)($j['vendor'] ?? '')), 'number' => trim((string)($j['invoice_number'] ?? '')), 'date' => $iso($j['invoice_date'] ?? ''), 'dueDate' => '', 'serviceDates' => [],
            'subtotal' => $num($j['subtotal'] ?? null), 'fuel' => null, 'tax' => $num($j['tax'] ?? null), 'total' => $num($j['total'] ?? null), 'rows' => [], 'uncertain' => [], 'vendorAddress' => trim((string)($j['vendor_address'] ?? ''))];
    foreach ((array)($j['uncertain'] ?? []) as $u) if (is_string($u) && trim($u) !== '') $out['uncertain'][] = trim($u);
    $sum = 0.0; $any = false;
    foreach ((array)($j['lines'] ?? []) as $ln) {
        if (!is_array($ln)) continue;
        $d = $iso($ln['date'] ?? '') ?: $out['date'];
        $tr = array_values(array_unique(array_filter(array_map($unit, (array)($ln['units'] ?? [])), 'strlen')));
        $tl = array_values(array_unique(array_filter(array_map($unit, (array)($ln['trailers'] ?? [])), 'strlen')));
        $n = count($tr) + count($tl); if (!$n) continue;
        $amt = $num($ln['amount'] ?? null); if ($d !== '' && !in_array($d, $out['serviceDates'], true)) $out['serviceDates'][] = $d;
        foreach ([[$tr, 'Truck'], [$tl, 'Trailer']] as [$us, $type]) {
            if (!$us) continue; $a = $amt === null ? null : round($amt * count($us) / $n, 2);
            $out['rows'][] = ['activity' => 'Wash', 'desc' => trim((string)($ln['description'] ?? '')), 'date' => $d, 'qty' => count($us), 'rate' => $a === null ? null : round($a / count($us), 2), 'amount' => $a ?? 0.0, 'units' => $us, 'assetType' => $type];
            if ($a !== null) { $sum += $a; $any = true; }
        }
    }
    sort($out['serviceDates']);
    if ($out['subtotal'] === null && $any) $out['subtotal'] = round($sum, 2);
    if ($out['subtotal'] !== null && !$any && $out['rows']) { $u = 0; foreach ($out['rows'] as $r) $u += $r['qty']; foreach ($out['rows'] as $i => $r) { $a = round($out['subtotal'] * $r['qty'] / $u, 2); $out['rows'][$i]['amount'] = $a; $out['rows'][$i]['rate'] = round($a / $r['qty'], 2); } }
    if ($out['date'] === '' && $out['serviceDates']) $out['date'] = end($out['serviceDates']);
    if ($out['total'] === null && $out['subtotal'] !== null) $out['total'] = round($out['subtotal'] + ($out['tax'] ?? 0), 2);
    return $out;
}

/** Ask Claude to read a photo of an invoice (handwriting included). Returns [parsed array | null, small preview data-URL list, error text]. */
function wash_ai_read(string $bytes): array {
    $key = wash_ai_key(); if ($key === '') return [null, [], 'No API key'];
    $tmp = tempnam(sys_get_temp_dir(), 'washai'); $big = $tmp . '-b.jpg'; $small = $tmp . '-s.jpg'; $pages = [];
    try {
        file_put_contents($tmp, $bytes);
        wash_run(['timeout', '40', 'convert', $tmp . '[0]', '-auto-orient', '-resize', '1800x1800>', '-quality', '85', $big]);
        wash_run(['timeout', '30', 'convert', $tmp . '[0]', '-auto-orient', '-resize', '1000x', '-quality', '70', $small]);
        $img = is_file($big) ? (string)file_get_contents($big) : $bytes; $mime = is_file($big) ? 'image/jpeg' : (strncmp($bytes, "\x89PNG", 4) === 0 ? 'image/png' : 'image/jpeg');
        if (is_file($small) && filesize($small) < 1200000) $pages[] = 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents($small));
        if (strlen($img) > 4800000) return [null, $pages, 'The picture is too large to send'];
        $prompt = "This is a photo of a vendor's invoice or receipt (often handwritten) addressed to Cooney Transport, a bulk tanker trucking company. The vendor washes tractors (unit numbers usually 4 digits such as 2362, a few 3 digits) and tanker trailers (usually 3 digits such as 351). "
                . "Read it and reply with ONLY a JSON object, no other text: {\"vendor\": string, \"vendor_address\": string|null, \"invoice_number\": string|null, \"invoice_date\": \"YYYY-MM-DD\"|null, "
                . "\"lines\": [{\"date\": \"YYYY-MM-DD\"|null, \"units\": [tractor/truck unit numbers as written], \"trailers\": [trailer unit numbers, only when the invoice says trailer], \"amount\": number|null, \"description\": string|null}], "
                . "\"subtotal\": number|null, \"tax\": number|null, \"total\": number|null, \"uncertain\": [short notes on any digits or words you could not read with confidence, naming the unit or value]}. "
                . "One entry in lines per date or per row of the invoice. A handwritten date such as 'Oct 10-26' means 10 October 2026; if only a month or year is given use null. Never guess a unit number: leave a unit out and mention it under uncertain if it is unreadable. Amounts are plain numbers without $ or commas.";
        $body = json_encode(['model' => (defined('ANTHROPIC_MODEL') && ANTHROPIC_MODEL) ? ANTHROPIC_MODEL : 'claude-sonnet-5-5', 'max_tokens' => 3000, 'messages' => [['role' => 'user', 'content' => [
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($img)]], ['type' => 'text', 'text' => $prompt]]]]]);
        $hdr = ['content-type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01']; $resp = false; $code = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init('https://api.anthropic.com/v1/messages'); curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 15]);
            $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
            if ($resp === false) return [null, $pages, 'Could not reach the AI service: ' . $cerr];
        } else {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $hdr), 'content' => $body, 'timeout' => 120, 'ignore_errors' => true]]);
            $resp = @file_get_contents('https://api.anthropic.com/v1/messages', false, $ctx);
            if ($resp === false) return [null, $pages, 'Could not reach the AI service (is outbound HTTPS allowed from the server?)'];
            $code = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $mm) ? (int)$mm[1] : 0;
        }
        $r = json_decode((string)$resp, true);
        if ($code !== 200 || !is_array($r)) return [null, $pages, 'The AI service answered ' . ($code ?: 'nothing') . (is_array($r) && isset($r['error']['message']) ? ': ' . $r['error']['message'] : '')];
        $txt = ''; foreach ((array)($r['content'] ?? []) as $blk) if (($blk['type'] ?? '') === 'text') $txt .= $blk['text'];
        if (preg_match('/\{.*\}/s', $txt, $mm)) $txt = $mm[0];
        $j = json_decode($txt, true);
        if (!is_array($j)) return [null, $pages, 'The AI reply could not be understood'];
        return [wash_ai_build($j), $pages, ''];
    } finally { @unlink($tmp); @unlink($big); @unlink($small); }
}

/** Read one invoice PDF (its bytes) with pdftotext and match it to the vendor / saved invoice. Returns the scan, or ['error' => ..., 'code' => ...]. */
function wash_scan_bytes(string $pdfBytes, string $name): array {
    $tmp = tempnam(sys_get_temp_dir(), 'wash'); file_put_contents($tmp, $pdfBytes);
    $text = ''; $err = ''; $pages = []; $ocr = wash_is_image($pdfBytes);
    $ai = null; $aiNote = '';
    if ($ocr && wash_ai_key() !== '') { [$ai, $aiPages, $aiErr] = wash_ai_read($pdfBytes); if ($ai) { $pages = $aiPages; $text = $ai['vendorText']; } else $aiNote = $aiErr; }   // Claude reads the photo, handwriting included; OCR only if that fails
    if ($ocr && !$ai) { [$text, $pages, $err] = wash_image_text($pdfBytes); @unlink($tmp); }
    elseif ($ocr) { @unlink($tmp); }
    else try {
        $proc = @proc_open(['timeout', '30', 'pdftotext', '-layout', '-enc', 'UTF-8', $tmp, '-'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) $err = 'The PDF reader (pdftotext) could not be started on the server';
        else { $text = stream_get_contents($pipes[1]); $errText = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($proc);
               if ($code !== 0 && trim($text) === '') $err = ($code === 127 || stripos($errText, 'not found') !== false) ? 'pdftotext is not installed on the server (sudo apt install poppler-utils)' : 'The PDF could not be read'; }
        if ($err === '') $pages = wash_pdf_pages($tmp);   // the invoice itself, to look at beside the numbers
    } finally { @unlink($tmp); }
    if ($err !== '') return ['error' => $err, 'code' => 500];
    if (!$ai && strlen(trim($text)) < 30) return ['error' => 'No text found in that PDF. It looks like a scanned picture; scanned invoices cannot be read yet, so key the cost on the Wash invoices tab.', 'code' => 422];
    if ($ai) { $p = $ai; $p['style'] = 'photo'; }
    else $p = wash_pdf_parse($text, $ocr ? 'simple' : '');   // a picture has no layout to go by: use the simple one-line layout
    if ($p['number'] === '' && preg_match('/^Invoice[_ #-]*([A-Za-z0-9\-]+?)(?:[_ ]from\b|\.pdf$)/i', $name, $fm)) $p['number'] = $fm[1];   // the file name usually carries it
    $ro = get_pdo();
    $vs = []; foreach ($ro->query("SELECT VendorID, VendorName FROM dbo.WashVendor")->fetchAll() as $v) $vs[(int)$v['VendorID']] = ['id' => (int)$v['VendorID'], 'name' => trim((string)$v['VendorName']), 'aliases' => []];
    foreach ($ro->query("SELECT AliasName, VendorID FROM dbo.WashVendorAlias")->fetchAll() as $a) if (isset($vs[(int)$a['VendorID']])) $vs[(int)$a['VendorID']]['aliases'][] = trim((string)$a['AliasName']);
    $head = ($p['vendorText'] ?? '') . ' ' . implode(' ', array_slice(array_filter(array_map('trim', explode("\n", $text))), 0, 14));   // the name the layout read, then the top of the page (the e-mail address in the header counts too)
    $vid = wash_match_vendor(array_values($vs), $head);
    $detected = $p['style']; $vStyle = '';
    if ($vid) {   // a layout set on the vendor wins over what the PDF looks like (sql/120 adds the column)
        try {
            if ($ro->query("SELECT COL_LENGTH('dbo.WashVendor', 'InvoiceStyle') AS L")->fetch()['L'] !== null) {
                $st = $ro->prepare("SELECT InvoiceStyle FROM dbo.WashVendor WHERE VendorID = :v"); $st->execute([':v' => (string)$vid]); $vStyle = trim((string)($st->fetch()['InvoiceStyle'] ?? ''));
            }
        } catch (Throwable $e) { $vStyle = ''; }
        if (isset(wash_invoice_styles()[$vStyle]) && $vStyle !== $p['style']) { $num0 = $p['number']; $p = wash_pdf_parse($text, $vStyle); if ($p['number'] === '') $p['number'] = $num0; }
    }
    $existing = null; $logUnits = [];
    if ($vid && $p['number'] !== '') {
        $st = $ro->prepare("SELECT i.InvoiceID, CONVERT(varchar(10), i.InvoiceDate, 120) AS InvoiceDate, i.Amount, i.FuelSurcharge, i.Tax, i.Total, i.CostSource, i.Notes, i.UnitCount,
                                   CONVERT(varchar(10), i.FirstWashDate, 120) AS FirstWash, CONVERT(varchar(10), i.LastWashDate, 120) AS LastWash
                            FROM dbo.WashInvoice i WHERE i.VendorID = :v AND i.InvoiceNumber = :n");
        $st->execute([':v' => (string)$vid, ':n' => $p['number']]); $existing = $st->fetch() ?: null;
        if ($existing) {
            $st = $ro->prepare("SELECT AssetType, LTRIM(RTRIM(Unit)) AS Unit, CONVERT(varchar(10), WashDate, 120) AS WashDate FROM dbo.WashLine WHERE InvoiceID = :i ORDER BY AssetType, Unit");
            $st->execute([':i' => (string)$existing['InvoiceID']]); $logUnits = $st->fetchAll();
        }
    }
    return ['parsed' => $p, 'vendorId' => $vid, 'vendorName' => $vid ? $vs[$vid]['name'] : '', 'existing' => $existing, 'logUnits' => $logUnits, 'file' => $name,
            'style' => $p['style'], 'styleLabel' => wash_invoice_styles()[$p['style']], 'styleDetected' => $detected, 'styleFromVendor' => $vStyle !== '' && isset(wash_invoice_styles()[$vStyle]), 'pages' => $pages, 'ocr' => $ocr, 'ai' => (bool)$ai, 'aiNote' => $aiNote, 'uncertain' => $ai['uncertain'] ?? []];
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$u = current_user(); $by = $u ? (string)($u['Username'] ?? '') : '';

function wash_rate_steps_for(PDO $pdo, int $vid): array {   // the price per wash a vendor has been charging, worked out from its invoices
    $pts = ['Truck' => [], 'Bunk' => [], 'Trailer' => []]; $used = 0; $skipped = 0;
    $st = $pdo->prepare("SELECT i.InvoiceID, i.Amount, CONVERT(varchar(10), MIN(l.[Wash Date]), 120) AS d, COUNT(*) AS n, MIN(l.[Rate Class]) AS c1, MAX(l.[Rate Class]) AS c2
                         FROM dbo.vWashLineCost l JOIN dbo.WashInvoice i ON i.InvoiceID = l.InvoiceID
                         WHERE l.VendorID = :v AND i.Amount IS NOT NULL AND i.Amount > 0 GROUP BY i.InvoiceID, i.Amount");
    $st->execute([':v' => (string)$vid]);
    foreach ($st->fetchAll() as $r) {
        if ($r['c1'] !== $r['c2'] || !isset($pts[$r['c1']]) || (int)$r['n'] < 1) { $skipped++; continue; }   // a mix of truck types: cannot tell the rates apart
        $pts[$r['c1']][] = ['d' => (string)$r['d'], 'rate' => (float)$r['Amount'] / (int)$r['n']]; $used++;
    }
    $out = []; foreach ($pts as $cls => $p) $out[$cls] = wash_rate_steps($p);
    return ['steps' => $out, 'used' => $used, 'skipped' => $skipped];
}
if ($method === 'GET' && ($_GET['action'] ?? '') === 'rateSuggest') {
    $vid = (int)($_GET['vendorId'] ?? 0); if ($vid <= 0) respond(false, 'Choose a vendor', [], 400);
    try { respond(true, '', wash_rate_steps_for(get_pdo(), $vid)); }
    catch (Throwable $e) {
        error_log('payables/washes/api.php rateSuggest: ' . $e->getMessage());
        respond(false, 'Could not work out the rates: ' . dbmsg($e) . ' (has sql/122 been run?)', [], 500);
    }
}
if ($method === 'GET' && ($_GET['action'] ?? '') === 'unitTypes') {   // truck or trailer: a unit on dbo.VehicleAssetInfo is a truck, one on dbo.TrailerAssetInfo is a trailer
    $us = array_values(array_unique(array_filter(array_map(function ($x) { return strtoupper(trim($x)); }, explode(',', (string)($_GET['units'] ?? ''))), function ($x) { return preg_match('/^[0-9A-Z\-]{1,10}$/', $x); })));
    if (!$us || count($us) > 200) respond(true, '', ['types' => new stdClass()]);
    $tk = []; $tl = []; $err = [];
    $pdo = get_pdo();
    $cand = []; foreach ($us as $u) { $cand[$u] = 1; $cand[$u . 'T'] = 1; if (substr($u, -1) === 'T') $cand[substr($u, 0, -1)] = 1; }   // OrdersReporting writes a tractor as 2404T
    $c2 = []; foreach ($us as $u) { $c2[$u] = 1; $c2[$u . 'TK'] = 1; if (substr($u, -2) === 'TK') $c2[substr($u, 0, -2)] = 1; }   // trailers are listed with TK on the end (351TK); it is added for the lookup, not typed
    $found = ['dbo.VehicleAssetInfo' => [], 'dbo.TrailerAssetInfo' => []];
    foreach ([['dbo.VehicleAssetInfo', array_keys($cand)], ['dbo.TrailerAssetInfo', array_keys($c2)]] as $q) {
        try {
            $st = $pdo->prepare("SELECT 1 AS ok FROM $q[0] WHERE LTRIM(RTRIM(CAST(Number AS varchar(30)))) = :n");
            foreach ($q[1] as $c) { $st->execute([':n' => $c]); if ($st->fetch()) $found[$q[0]][$c] = 1; $st->closeCursor(); }
        } catch (Throwable $e) {
            error_log('payables/washes/api.php unitTypes ' . $q[0] . ': ' . $e->getMessage()); $err[] = $q[0] . ': ' . dbmsg($e);
        }
    }
    $tk = $found['dbo.VehicleAssetInfo']; $tl = $found['dbo.TrailerAssetInfo'];
    $out = [];
    foreach ($us as $u) {
        $isT = isset($tk[$u]) || isset($tk[$u . 'T']) || (substr($u, -1) === 'T' && isset($tk[substr($u, 0, -1)]));
        $isL = isset($tl[$u]) || isset($tl[$u . 'TK']) || (substr($u, -2) === 'TK' && isset($tl[substr($u, 0, -2)]));
        if (!$isT && !$isL) continue;
        $out[$u] = ['type' => $isT && $isL ? null : ($isT ? 'Truck' : 'Trailer')];   // on both lists: the caller keeps what was typed
    }
    respond(true, '', ['types' => (object)$out, 'err' => implode('; ', $err)]);
}
if ($method === 'GET') {
    $vendor = trim((string)($_GET['vendor'] ?? '')); $num = trim((string)($_GET['number'] ?? ''));
    if ($vendor === '' || $num === '') respond(false, 'vendor and number are required', [], 400);
    try {
        $pdo = get_pdo();
        $st = $pdo->prepare("SELECT i.InvoiceID, CONVERT(varchar(10), i.InvoiceDate, 120) AS InvoiceDate, i.Amount, i.FuelSurcharge, i.Tax, i.Total, i.CostSource, i.Notes,
                                    i.NoInvoiceNumber, i.TruckUnits, i.TrailerUnits, i.UnitCount, CONVERT(varchar(10), i.FirstWashDate, 120) AS FirstWash, CONVERT(varchar(10), i.LastWashDate, 120) AS LastWash,
                                    i.CostEnteredBy, CONVERT(varchar(16), i.CostEnteredOn, 120) AS CostEnteredOn, i.SourceFile, v.TruckRate, v.TrailerRate
                             FROM dbo.WashInvoice i JOIN dbo.WashVendor v ON v.VendorID = i.VendorID WHERE v.VendorName = :v AND i.InvoiceNumber = :n");
        $st->execute([':v' => $vendor, ':n' => $num]);
        $inv = $st->fetch();
        if (!$inv) respond(false, 'That invoice was not found', [], 404);
        $st = $pdo->prepare("SELECT LineID AS id, [Asset Type] AS atype, [Rate Class] AS rc, LTRIM(RTRIM(Unit)) AS unit, CONVERT(varchar(10), [Wash Date], 120) AS d, [Split Method] AS sm,
                                    [Wash Amount] AS wa, [Fuel Surcharge] AS fs, [Tax] AS tx, [Total] AS t, [Has Cost] AS hc
                             FROM dbo.vWashLineCost WHERE [Vendor] = :v AND [Invoice Number] = :n ORDER BY [Wash Date], [Asset Type], Unit");
        $st->execute([':v' => $vendor, ':n' => $num]);
        $lines = $st->fetchAll(); $bv = wash_bunk_vendors($pdo);
        foreach ($lines as &$ln) { if (trim((string)$ln['rc']) === 'Bunk' && !isset($bv[trim((string)$vendor)]) && !isset($bv[trim((string)($inv['VendorName'] ?? ''))])) $ln['rc'] = 'Truck'; } unset($ln);
        respond(true, '', ['invoice' => $inv, 'lines' => $lines]);
    } catch (Throwable $e) {
        error_log('payables/washes/api.php GET: ' . $e->getMessage());
        respond(false, 'Could not load the invoice: ' . dbmsg($e), [], 500);
    }
}
if ($method !== 'POST') respond(false, 'POST required', [], 405);
$action = trim((string)($_POST['action'] ?? ''));

try {
    if ($action === 'setCost') {
        $vendor = wclean('vendor'); $num = wclean('number', 30);
        if ($vendor === '' || $num === '') respond(false, 'vendor and number are required', [], 400);
        $date = wclean('date', 10);
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) respond(false, 'Enter the invoice date as a date', [], 400);
        $amount = wmoney('amount', true); $fuel = wmoney('fuel'); $tax = wmoney('tax'); $total = wmoney('total');   // blank stays blank (NULL), not $0.00, so the view's tax check only runs when tax was keyed
        $notes = wclean('notes', 500);
        $pdo = wash_write_pdo();
        $st = $pdo->prepare("EXEC dbo.usp_WashInvoice_SetCost @VendorName = :v, @InvoiceNumber = :n, @InvoiceDate = :d, @Amount = :a, @FuelSurcharge = :f, @Tax = :t, @Total = :tt, @CostSource = 'Keyed', @Notes = :no, @EnteredBy = :by" . (wash_has_col('dbo.WashInvoice', 'RateConfirmed') ? ', @RateConfirmed = 1' : ''));   // saving here confirms the cost (sql/121)
        $st->bindValue(':v', $vendor); $st->bindValue(':n', $num);
        $st->bindValue(':d', $date === '' ? null : $date, $date === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':a', $amount);
        $st->bindValue(':f', $fuel, $fuel === null ? PDO::PARAM_NULL : PDO::PARAM_STR); $st->bindValue(':t', $tax, $tax === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':tt', $total, $total === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':no', $notes === '' ? null : $notes, $notes === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $st->bindValue(':by', $by);
        $st->execute();
        $res = []; try { $res = $st->fetch() ?: []; } catch (Throwable $e) {}
        // The refreshed row for the invoice, so the page can update in place.
        $row = null;
        foreach (get_pdo()->query(wash_inv_sql())->fetchAll() as $r) { $x = wash_inv_row($r); if ($x['v'] === $vendor && $x['n'] === $num) { $row = $x; break; } }
        respond(true, '', ['row' => $row, 'action' => $res['Action'] ?? null]);
    }
    if ($action === 'deleteInvoice') {   // the whole invoice and its wash lines (sql/125)
        $vendor = wclean('vendor'); $num = wclean('number', 30);
        if ($vendor === '' || $num === '') respond(false, 'vendor and number are required', [], 400);
        try {
            $st = wash_write_pdo()->prepare("EXEC dbo.usp_WashInvoice_Delete @VendorName = :v, @InvoiceNumber = :n");
            $st->bindValue(':v', $vendor); $st->bindValue(':n', $num); $st->execute();
        } catch (Throwable $e) {
            error_log('payables/washes/api.php deleteInvoice: ' . $e->getMessage());
            respond(false, 'Could not delete the invoice: ' . dbmsg($e) . ' (has sql/125 been run?)', [], 500);
        }
        respond(true);
    }
    if ($action === 'addUnits') {   // add trucks / trailers to an invoice that is already saved (usp_WashInvoice_AddLines)
        $vendor = wclean('vendor'); $num = wclean('number', 30);
        $units = json_decode((string)($_POST['units'] ?? '[]'), true);
        if ($vendor === '' || $num === '' || !is_array($units) || !$units || count($units) > 100) respond(false, 'Enter the unit to add', [], 400);
        $ck = get_pdo()->prepare("SELECT 1 AS ok FROM dbo.WashInvoice i JOIN dbo.WashVendor v ON v.VendorID = i.VendorID WHERE v.VendorName = :v AND i.InvoiceNumber = :n");
        $ck->execute([':v' => $vendor, ':n' => $num]); if (!$ck->fetch()) respond(false, 'That invoice was not found', [], 404);
        $byDate = []; $seen = [];
        foreach ($units as $uu) {
            $t = (string)($uu['t'] ?? ''); $un = strtoupper(trim((string)($uu['u'] ?? ''))); $ud = trim((string)($uu['d'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ud)) respond(false, 'Enter the date the unit was washed', [], 400);
            if (!in_array($t, ['Truck', 'Trailer'], true) || !preg_match('/^[0-9A-Z\-]{1,10}$/', $un)) respond(false, 'Check the unit number "' . $un . '"', [], 400);
            if (isset($seen[$ud . $t . $un])) continue; $seen[$ud . $t . $un] = 1; $byDate[$ud][] = '<l t="' . $t . '" u="' . htmlspecialchars($un, ENT_QUOTES) . '"/>';
        }
        $pdo = wash_write_pdo(); $added = 0;
        try {
            foreach ($byDate as $ud => $ls) {
                $st = $pdo->prepare("EXEC dbo.usp_WashInvoice_AddLines @VendorName = :v, @InvoiceNumber = :n, @WashDate = :w, @UnitsXml = :x, @SourceFile = :f");
                $st->bindValue(':v', $vendor); $st->bindValue(':n', $num); $st->bindValue(':w', $ud); $st->bindValue(':x', '<r>' . implode('', $ls) . '</r>'); $st->bindValue(':f', 'Added by hand');
                $st->execute(); $r = $st->fetch(); $added += (int)($r['LinesAdded'] ?? 0); while ($st->nextRowset()) { }
            }
        } catch (Throwable $e) {
            error_log('payables/washes/api.php addUnits: ' . $e->getMessage());
            respond(false, 'Could not add the unit: ' . dbmsg($e), [], 500);
        }
        respond(true, '', ['added' => $added]);
    }
    if ($action === 'setAmounts') {   // type the wash amount of each unit instead of splitting the invoice evenly (sql/134); an empty list goes back to the automatic split
        $vendor = wclean('vendor'); $num = wclean('number', 30);
        $am = json_decode((string)($_POST['amounts'] ?? '{}'), true);
        if ($vendor === '' || $num === '' || !is_array($am) || count($am) > 300) respond(false, 'Enter the amounts for the units', [], 400);
        $ro = get_pdo();
        $iv = $ro->prepare("SELECT i.Amount FROM dbo.WashInvoice i JOIN dbo.WashVendor v ON v.VendorID = i.VendorID WHERE v.VendorName = :v AND i.InvoiceNumber = :n");
        $iv->execute([':v' => $vendor, ':n' => $num]); $inv = $iv->fetch(); if (!$inv) respond(false, 'That invoice was not found', [], 404);
        $own = []; $ck = $ro->prepare("SELECT LineID FROM dbo.vWashLineCost WHERE [Vendor] = :v AND [Invoice Number] = :n"); $ck->execute([':v' => $vendor, ':n' => $num]);
        foreach ($ck->fetchAll() as $r) $own[(int)$r['LineID']] = 1;
        $xml = ''; $sum = 0.0; $cnt = 0;
        foreach ($am as $id => $a) {
            $id = (int)$id; $s = str_replace([',', '$', ' '], '', (string)$a); if ($s === '') continue;
            if (!isset($own[$id])) respond(false, 'A unit does not belong to this invoice', [], 400);
            if (!is_numeric($s) || (float)$s < 0 || (float)$s > 1000000) respond(false, 'Enter a valid amount for each unit', [], 400);
            $xml .= '<l id="' . $id . '" a="' . number_format((float)$s, 2, '.', '') . '"/>'; $sum += round((float)$s, 2); $cnt++;
        }
        if ($cnt) {
            if ($inv['Amount'] === null || $inv['Amount'] === '') respond(false, 'Save the invoice amount first; the unit amounts are checked against it', [], 400);
            $total = (float)$inv['Amount'];
            if ($sum > $total + 0.005) respond(false, 'The unit amounts add up to ' . number_format($sum, 2) . ', more than the invoice amount of ' . number_format($total, 2), [], 400);
            if ($cnt === count($own) && abs($sum - $total) > 0.005) respond(false, 'With every unit given an amount they must add up to the invoice amount of ' . number_format($total, 2) . ' (now ' . number_format($sum, 2) . ')', [], 400);
        }
        try {
            $st = wash_write_pdo()->prepare("EXEC dbo.usp_WashLine_SetAmounts @VendorName = :v, @InvoiceNumber = :n, @AmountsXml = :x");
            $st->bindValue(':v', $vendor); $st->bindValue(':n', $num); $st->bindValue(':x', $cnt ? '<r>' . $xml . '</r>' : '');
            $st->execute(); while ($st->nextRowset()) { }
        } catch (Throwable $e) {
            error_log('payables/washes/api.php setAmounts: ' . $e->getMessage());
            respond(false, 'Could not save the amounts: ' . dbmsg($e) . ' (has sql/134 been run?)', [], 500);
        }
        respond(true, '', ['count' => $cnt]);
    }
    if ($action === 'deleteLines') {   // remove trucks / trailers from an invoice (sql/124)
        $vendor = wclean('vendor'); $num = wclean('number', 30);
        $ids = json_decode((string)($_POST['ids'] ?? '[]'), true);
        if ($vendor === '' || $num === '' || !is_array($ids) || !$ids || count($ids) > 200) respond(false, 'Choose the units to remove', [], 400);
        $ro = get_pdo(); $pdo = wash_write_pdo(); $gone = 0;
        $chk = $ro->prepare("SELECT 1 AS ok FROM dbo.vWashLineCost WHERE LineID = :id AND [Vendor] = :v AND [Invoice Number] = :n");   // only lines that belong to this invoice
        try {
            foreach ($ids as $id) {
                $id = (int)$id; if ($id <= 0) continue;
                $chk->execute([':id' => (string)$id, ':v' => $vendor, ':n' => $num]); if (!$chk->fetch()) continue;
                $st = $pdo->prepare("EXEC dbo.usp_WashLine_Delete @LineID = :id"); $st->bindValue(':id', (string)$id); $st->execute(); $gone++;
            }
        } catch (Throwable $e) {
            error_log('payables/washes/api.php deleteLines: ' . $e->getMessage());
            respond(false, 'Could not remove the units: ' . dbmsg($e) . ' (has sql/124 been run?)', [], 500);
        }
        $row = null;
        foreach (get_pdo()->query(wash_inv_sql())->fetchAll() as $r) { $x = wash_inv_row($r); if ($x['v'] === $vendor && $x['n'] === $num) { $row = $x; break; } }
        respond(true, '', ['removed' => $gone, 'row' => $row]);
    }
    if ($action === 'fixFuel') {   // invoices whose total shows a fuel surcharge that was never saved: fill it in from the total
        $items = json_decode((string)($_POST['items'] ?? '[]'), true);
        if (!is_array($items) || !$items || count($items) > 300) respond(false, 'Choose the invoices to fix', [], 400);
        $ro = get_pdo(); $pdo = wash_write_pdo(); $fixed = 0; $skipped = 0;
        $has = wash_has_col('dbo.WashInvoice', 'RateConfirmed');
        $q = $ro->prepare("SELECT [Vendor], [Invoice Number], CONVERT(varchar(10), [Invoice Date], 120) AS d, [Amount], [Fuel Surcharge] AS f, [Tax], [Total], [Cost Source] AS src, [Notes] FROM dbo.vWashInvoiceCheck WHERE [Vendor] = :v AND [Invoice Number] = :n");
        foreach ($items as $it) {
            $v = trim((string)($it['v'] ?? '')); $n = trim((string)($it['n'] ?? ''));
            $q->execute([':v' => $v, ':n' => $n]); $r = $q->fetch();
            if (!$r || $r['Amount'] === null || $r['Total'] === null || $r['Tax'] === null || (float)($r['f'] ?? 0) > 0.005) { $skipped++; continue; }
            $a = (float)$r['Amount']; $t = (float)$r['Tax']; $tot = (float)$r['Total']; $f = round($tot - $a - $t, 2);
            if ($f < 0.05 || abs($t - round(($a + $f) * 0.13, 2)) > 0.05) { $skipped++; continue; }   // the total must explain the tax as 13% of amount plus fuel
            $st = $pdo->prepare("EXEC dbo.usp_WashInvoice_SetCost @VendorName = :v, @InvoiceNumber = :n, @InvoiceDate = :d, @Amount = :a, @FuelSurcharge = :f, @Tax = :t, @Total = :tt, @CostSource = :src, @Notes = :no, @EnteredBy = :by" . ($has ? ', @RateConfirmed = 0' : ''));
            $st->bindValue(':v', $v); $st->bindValue(':n', $n); $d = (string)$r['d'];
            $st->bindValue(':d', $d === '' ? null : $d, $d === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            foreach ([':a' => $a, ':f' => $f, ':t' => $t, ':tt' => $tot] as $k => $x) $st->bindValue($k, number_format($x, 2, '.', ''));
            $st->bindValue(':src', in_array($r['src'], ['PDF', 'Keyed'], true) ? $r['src'] : 'Keyed');
            $no = trim((string)($r['Notes'] ?? '')); $st->bindValue(':no', $no === '' ? null : $no, $no === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $st->bindValue(':by', $by);
            try { $st->execute(); $fixed++; } catch (Throwable $e) { error_log('payables/washes/api.php fixFuel: ' . $e->getMessage()); $skipped++; }
        }
        respond(true, '', ['fixed' => $fixed, 'skipped' => $skipped]);
    }
    if ($action === 'scanPdf') {
        $f = $_FILES['pdf'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) respond(false, 'Choose a PDF file to upload', [], 400);
        $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
        if ($ext === 'msg') {   // an Outlook e-mail: scan every PDF attached to it
            if ($f['size'] > 40 * 1024 * 1024) respond(false, 'That e-mail file is over 40 MB', [], 400);
            $atts = wash_msg_attachments((string)file_get_contents($f['tmp_name']));
            if ($atts === null) respond(false, 'That does not look like an Outlook .msg file', [], 400);
            $items = []; $failed = []; $pdfs = 0; $extraPages = [];
            usort($atts, function ($x, $y) { return (strncmp($y['data'], '%PDF-', 5) === 0 ? 1 : 0) <=> (strncmp($x['data'], '%PDF-', 5) === 0 ? 1 : 0); });   // PDFs first, then pictures
            foreach ($atts as $at) {
                if (strncmp($at['data'], '%PDF-', 5) !== 0 && !wash_is_image($at['data'])) continue;
                if ($items && strncmp($at['data'], '%PDF-', 5) !== 0 && wash_is_image($at['data'])) continue;   // a picture of the receipt that was also attached as a PDF that read fine
                $pdfs++;
                $label = (string)$f['name'] . ' > ' . $at['name'];
                if (strlen($at['data']) > 10 * 1024 * 1024) { $failed[] = $label . ': over 10 MB'; continue; }
                $r = wash_scan_bytes($at['data'], $at['name']);
                if (isset($r['error'])) {
                    $failed[] = $label . ': ' . $r['error'];
                    if (stripos($r['error'], 'No text found') !== false && strncmp($at['data'], '%PDF-', 5) === 0) {   // a picture-only PDF (handwritten work tickets): kept to look at beside the invoice
                        $tp = tempnam(sys_get_temp_dir(), 'washx'); file_put_contents($tp, $at['data']); foreach (wash_pdf_pages($tp, 6) as $pg) $extraPages[] = $pg; @unlink($tp);
                    }
                } else { $r['file'] = $label; $items[] = $r; }
            }
            if (!$pdfs) respond(false, 'No PDF or picture attachment was found in that e-mail', [], 422);
            if ($items && $extraPages) { $items[0]['pages'] = array_merge($items[0]['pages'] ?? [], $extraPages); }   // the picture pages show under the first invoice
            if ($items) $failed = array_values(array_filter($failed, function ($m) { return stripos($m, 'No text found') === false; }));   // pictures of work tickets that ride along with the invoice are not an error
            respond(true, '', ['items' => $items, 'failed' => $failed]);
        }
        if ($f['size'] > 10 * 1024 * 1024) respond(false, 'That file is over 10 MB', [], 400);
        $head = (string)file_get_contents($f['tmp_name'], false, null, 0, 5);
        if (!($ext === 'pdf' && $head === '%PDF-') && !(in_array($ext, ['jpg', 'jpeg', 'png'], true) && wash_is_image($head))) respond(false, 'That is not a PDF, JPEG, PNG or Outlook .msg file', [], 400);
        $r = wash_scan_bytes((string)file_get_contents($f['tmp_name']), (string)$f['name']);
        if (isset($r['error'])) respond(false, $r['error'], [], (int)($r['code'] ?? 500));
        respond(true, '', $r);
    }
    if ($action === 'importCost') {
        $mode = wclean('mode', 10);
        if (!in_array($mode, ['new', 'replace', 'update', 'skip'], true)) respond(false, 'Choose Replace, Update or Skip', [], 400);
        if ($mode === 'skip') respond(true, '', ['skipped' => true]);
        $vendor = wclean('vendor'); $num = wclean('number', 30);
        if ($vendor === '' || $num === '') respond(false, 'vendor and number are required', [], 400);
        $date = wclean('date', 10);
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) respond(false, 'Enter the invoice date as a date', [], 400);
        $amount = wmoney('amount', true); $fuel = wmoney('fuel'); $tax = wmoney('tax'); $total = wmoney('total'); $notes = wclean('notes', 500);
        $st = get_pdo()->prepare("SELECT i.CostSource, CONVERT(varchar(10), i.InvoiceDate, 120) AS InvoiceDate, i.Amount, i.FuelSurcharge, i.Tax, i.Total, i.Notes
                                  FROM dbo.WashInvoice i JOIN dbo.WashVendor v ON v.VendorID = i.VendorID WHERE v.VendorName = :v AND i.InvoiceNumber = :n");
        $st->execute([':v' => $vendor, ':n' => $num]); $ex = $st->fetch() ?: null;
        $hasCost = $ex && $ex['CostSource'] !== null && $ex['CostSource'] !== '';
        if ($hasCost && !in_array($mode, ['replace', 'update'], true)) respond(false, 'That invoice already has a cost saved. Choose Replace, Update or Skip.', [], 409);
        $source = wclean('src', 10) === 'Keyed' ? 'Keyed' : 'PDF';   // the Add invoice form on the invoice list keys it by hand
        if ($hasCost && $mode === 'update') {   // fill only what is blank; whatever is already saved stays
            $keep = function ($old, $new) { return ($old !== null && $old !== '') ? number_format((float)$old, 2, '.', '') : $new; };
            $amount = $keep($ex['Amount'], $amount); $fuel = $keep($ex['FuelSurcharge'], $fuel); $tax = $keep($ex['Tax'], $tax); $total = $keep($ex['Total'], $total);
            if (!empty($ex['InvoiceDate'])) $date = (string)$ex['InvoiceDate'];
            if ($notes === '' || !empty($ex['Notes'])) $notes = (string)($ex['Notes'] ?? '');
        }
        $pdo = wash_write_pdo();
        $linesAdded = 0; $invAdded = false;
        if (($_POST['addLines'] ?? '') === '1') {   // create wash records for units that are not on the wash log yet
            $wd = wclean('washDate', 10);
            $units = json_decode((string)($_POST['units'] ?? '[]'), true); $byDate = []; $seen = [];
            if (!is_array($units)) $units = [];
            foreach ($units as $uu) {
                $t = is_array($uu) ? (string)($uu['t'] ?? '') : ''; $un = is_array($uu) ? strtoupper(trim((string)($uu['u'] ?? ''))) : '';
                $ud = is_array($uu) ? trim((string)($uu['d'] ?? '')) : ''; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ud)) $ud = $wd;   // a unit's own invoice-line date, else the one date
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ud)) respond(false, 'Enter the date the units were washed', [], 400);
                if (!in_array($t, ['Truck', 'Trailer'], true) || !preg_match('/^[0-9A-Z\-]{1,10}$/', $un) || wash_unit_skipped($un) || isset($seen[$ud . $t . $un])) continue;
                $seen[$ud . $t . $un] = 1; $byDate[$ud][] = '<l t="' . $t . '" u="' . htmlspecialchars($un, ENT_QUOTES) . '"/>';
                if (count($seen) > 500) break;
            }
            foreach ($byDate as $ud => $ls) {
                $st = $pdo->prepare("EXEC dbo.usp_WashInvoice_AddLines @VendorName = :v, @InvoiceNumber = :n, @WashDate = :w, @UnitsXml = :x, @SourceFile = :f");
                $st->bindValue(':v', $vendor); $st->bindValue(':n', $num); $st->bindValue(':w', $ud); $st->bindValue(':x', '<r>' . implode('', $ls) . '</r>');
                $sf = wclean('file', 260); $st->bindValue(':f', $sf === '' ? null : $sf, $sf === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $st->execute(); $r = $st->fetch(); $linesAdded += (int)($r['LinesAdded'] ?? 0); $invAdded = $invAdded || !empty($r['InvoiceAdded']);
                while ($st->nextRowset()) { }
            }
        }
        $st = $pdo->prepare("EXEC dbo.usp_WashInvoice_SetCost @VendorName = :v, @InvoiceNumber = :n, @InvoiceDate = :d, @Amount = :a, @FuelSurcharge = :f, @Tax = :t, @Total = :tt, @CostSource = :src, @Notes = :no, @EnteredBy = :by" . (wash_has_col('dbo.WashInvoice', 'RateConfirmed') ? ', @RateConfirmed = 0' : ''));   // new numbers from a PDF are not reviewed yet (sql/121)
        $st->bindValue(':v', $vendor); $st->bindValue(':n', $num);
        $st->bindValue(':d', $date === '' ? null : $date, $date === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':a', $amount);
        $st->bindValue(':f', $fuel, $fuel === null ? PDO::PARAM_NULL : PDO::PARAM_STR); $st->bindValue(':t', $tax, $tax === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':tt', $total, $total === null ? PDO::PARAM_NULL : PDO::PARAM_STR); $st->bindValue(':src', $source);
        $st->bindValue(':no', $notes === '' ? null : $notes, $notes === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $st->bindValue(':by', $by);
        $st->execute();
        respond(true, '', ['mode' => $mode, 'linesAdded' => $linesAdded]);
    }
    if ($action === 'rateSave' || $action === 'rateApply' || $action === 'rateDelete' || $action === 'rateScanAll') {   // vendor rates over time (sql/122)
        $pdo = wash_write_pdo();
        $one = function (array $d) use ($pdo, $by) {
            $cls = (string)($d['class'] ?? ''); $rate = str_replace([',', '$', ' '], '', (string)($d['rate'] ?? '')); $from = trim((string)($d['from'] ?? '')); $to = trim((string)($d['to'] ?? ''));
            $vid = (int)($d['vendorId'] ?? 0); $rid = (int)($d['rateId'] ?? 0); $cm = mb_substr(trim((string)($d['comment'] ?? '')), 0, 200); $src = mb_substr(trim((string)($d['source'] ?? 'Keyed')), 0, 30) ?: 'Keyed';
            if ($vid <= 0) throw new InvalidArgumentException('Choose a vendor');
            if (!in_array($cls, ['Truck', 'Bunk', 'Trailer'], true)) throw new InvalidArgumentException('Choose Truck, Bunk or Trailer');
            if ($rate === '' || !is_numeric($rate) || (float)$rate < 0 || (float)$rate > 100000) throw new InvalidArgumentException('Enter the rate');
            if ($from !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) throw new InvalidArgumentException('Enter the start date as a date');
            if ($to !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) throw new InvalidArgumentException('Enter the end date as a date');
            if ($to !== '' && $from !== '' && $to < $from) throw new InvalidArgumentException('The end date cannot be before the start date');
            $hasTo = wash_has_col('dbo.WashVendorRate', 'EffectiveTo');   // sql/123
            $st = $pdo->prepare("EXEC dbo.usp_WashVendorRate_Save @RateID = :id, @VendorID = :v, @RateClass = :c, @Rate = :r, @EffectiveFrom = :f" . ($hasTo ? ", @EffectiveTo = :to" : "") . ", @Comment = :cm, @Source = :s, @EnteredBy = :by");
            $st->bindValue(':id', $rid > 0 ? (string)$rid : null, $rid > 0 ? PDO::PARAM_STR : PDO::PARAM_NULL); $st->bindValue(':v', (string)$vid); $st->bindValue(':c', $cls);
            $st->bindValue(':r', number_format((float)$rate, 2, '.', '')); $st->bindValue(':f', $from === '' ? null : $from, $from === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            if ($hasTo) $st->bindValue(':to', $to === '' ? null : $to, $to === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $st->bindValue(':cm', $cm === '' ? null : $cm, $cm === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $st->bindValue(':s', $src); $st->bindValue(':by', $by);
            $st->execute();
        };
        try {
            if ($action === 'rateSave') { $one($_POST); respond(true); }
            if ($action === 'rateDelete') {
                $rid = (int)($_POST['rateId'] ?? 0); if ($rid <= 0) respond(false, 'No rate chosen', [], 400);
                $st = $pdo->prepare("EXEC dbo.usp_WashVendorRate_Delete @RateID = :id"); $st->bindValue(':id', (string)$rid); $st->execute(); respond(true);
            }
            if ($action === 'rateScanAll') {   // every vendor: add the price steps found on its invoices that are not already on file
                $ro = get_pdo(); $have = [];
                foreach ($ro->query("SELECT VendorID, RateClass, Rate, CONVERT(varchar(10), EffectiveFrom, 120) AS f FROM dbo.WashVendorRate")->fetchAll() as $r) $have[$r['VendorID'] . '|' . $r['RateClass']][] = ['f' => (string)$r['f'], 'r' => (float)$r['Rate']];
                $added = 0; $vendors = 0;
                foreach ($ro->query("SELECT VendorID FROM dbo.WashVendor WHERE Active = 1")->fetchAll() as $v) {
                    $vid = (int)$v['VendorID']; $got = wash_rate_steps_for($ro, $vid); $any = false;
                    foreach ($got['steps'] as $cls => $steps) {
                        $ex = $have[$vid . '|' . $cls] ?? [];
                        foreach ($steps as $i => $s) {
                            $from = ($i === 0 && !$ex) ? '' : (string)($s['from'] ?? $s['first']);
                            $dup = false; foreach ($ex as $e) { if ($e['f'] === $from || (abs($e['r'] - $s['rate']) < 0.005 && $e['f'] <= ($from === '' ? '9999' : $from))) $dup = true; }
                            if ($dup || ($i > 0 && $from === '')) continue;
                            $one(['vendorId' => $vid, 'class' => $cls, 'rate' => number_format($s['rate'], 2, '.', ''), 'from' => $from, 'source' => 'Invoice history']);
                            $ex[] = ['f' => $from, 'r' => (float)$s['rate']]; $added++; $any = true;
                        }
                        $have[$vid . '|' . $cls] = $ex;
                    }
                    if ($any) $vendors++;
                }
                respond(true, '', ['added' => $added, 'vendors' => $vendors]);
            }
            $rows = json_decode((string)($_POST['rows'] ?? '[]'), true); if (!is_array($rows) || !$rows || count($rows) > 100) respond(false, 'Choose the rates to add', [], 400);
            $n = 0; foreach ($rows as $d) { if (!is_array($d)) continue; $d['source'] = 'Invoice history'; try { $one($d); $n++; } catch (InvalidArgumentException $e) { throw $e; } catch (Throwable $e) { if (stripos($e->getMessage(), 'already has a rate') === false) throw $e; } }   // a rate that is already there is left alone
            respond(true, '', ['added' => $n]);
        } catch (InvalidArgumentException $e) { respond(false, safe_err($e), [], 400); }
    }
    if ($action === 'saveVendor') {
        $id = (int)($_POST['id'] ?? 0); $name = wclean('name');
        if ($name === '') respond(false, 'Enter the vendor name', [], 400);
        $post = strtoupper(wclean('postal', 10)); $ph = wclean('phone', 30);
        if ($post !== '' && !preg_match('/^[A-Z]\d[A-Z] \d[A-Z]\d$/', $post)) respond(false, 'Enter the postal code like A1A 1A1', [], 400);
        if ($ph !== '' && !preg_match('/^\d{3}-\d{3}-\d{4}$/', $ph)) respond(false, 'Enter the phone number like 519-555-1234', [], 400);
        $pdo = wash_write_pdo();
        $hasBunk = get_pdo()->query("SELECT COL_LENGTH('dbo.WashVendor', 'BunkRate') AS L")->fetch()['L'] !== null;   // sql/118 adds it
        $hasStyle = get_pdo()->query("SELECT COL_LENGTH('dbo.WashVendor', 'InvoiceStyle') AS L")->fetch()['L'] !== null;   // sql/120 adds it
        $st = $pdo->prepare("EXEC dbo.usp_WashVendor_Save @VendorID = :id, @VendorName = :n, @Address1 = :a1, @Address2 = :a2, @City = :c, @Province = :p, @PostalCode = :pc, @ContactName = :cn, @Phone = :ph, @Email = :em, @TruckRate = :tr, @TrailerRate = :tl, @Active = :ac, @Notes = :no, @UpdatedBy = :by" . ($hasBunk ? ", @BunkRate = :bk" : "") . ($hasStyle ? ", @InvoiceStyle = :is" : ""));
        if ($hasStyle) { $is = wclean('style', 20); if ($is !== '' && !isset(wash_invoice_styles()[$is])) respond(false, 'Choose one of the listed invoice layouts', [], 400); $st->bindValue(':is', $is === '' ? null : $is, $is === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); }
        if ($hasBunk) { $bk = wmoney('bunk'); $st->bindValue(':bk', $bk, $bk === null ? PDO::PARAM_NULL : PDO::PARAM_STR); }
        $opt = function (string $k, int $max = 100) { $v = wclean($k, $max); return $v === '' ? null : $v; };
        $st->bindValue(':id', $id > 0 ? (string)$id : null, $id > 0 ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $st->bindValue(':n', $name);
        foreach ([':a1' => $opt('address1'), ':a2' => $opt('address2'), ':c' => $opt('city', 60), ':p' => $opt('province', 20), ':pc' => ($post === '' ? null : $post), ':cn' => $opt('contact'), ':ph' => $opt('phone', 30), ':em' => $opt('email'), ':no' => $opt('notes', 500),
                 ':tr' => wmoney('truck'), ':tl' => wmoney('trailer')] as $k => $v) $st->bindValue($k, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':ac', ($_POST['active'] ?? '1') === '0' ? '0' : '1'); $st->bindValue(':by', $by);
        $st->execute();
        respond(true);
    }
    if ($action === 'mergeVendor') {
        $from = (int)($_POST['from'] ?? 0); $to = (int)($_POST['to'] ?? 0);
        if ($from <= 0 || $to <= 0 || $from === $to) respond(false, 'Pick a different vendor to merge into', [], 400);
        $pdo = wash_write_pdo();
        $st = $pdo->prepare("EXEC dbo.usp_WashVendor_Merge @FromVendorID = :f, @ToVendorID = :t");
        $st->bindValue(':f', (string)$from); $st->bindValue(':t', (string)$to); $st->execute();
        respond(true);
    }
    respond(false, 'Unknown action', [], 400);
} catch (Throwable $e) {
    error_log('payables/washes/api.php ' . $action . ': ' . $e->getMessage());
    respond(false, 'Could not save: ' . dbmsg($e), [], 500);
}
