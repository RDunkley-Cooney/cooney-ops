<?php
// JSON endpoint behind the repair-order pop-out on Maintenance > Inspections: one TMT repair order (any status) and its sections,
// read straight from TMWAMS.dbo.VIEW_REPAIRORDER_SUMMARY / VIEW_REPAIRORDER, as the Open Work Orders page does.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('maintenance-inspections');
header('Content-Type: application/json');

/** TMT stores section comments as RTF ({\rtf1 ... \par ...}); return the plain text. Plain (non-RTF) text is returned as is. */
function wo_rtf_to_text(string $rtf): string {
    $rtf = trim($rtf);
    if (strncmp($rtf, '{\\rtf', 5) !== 0) return $rtf;
    $out = ''; $n = strlen($rtf); $depth = 0; $skipDepth = null; $uc = 1;
    for ($i = 0; $i < $n; $i++) {
        $c = $rtf[$i];
        if ($c === '{') { $depth++; continue; }
        if ($c === '}') { if ($skipDepth !== null && $depth <= $skipDepth) $skipDepth = null; $depth--; continue; }
        if ($c === "\r" || $c === "\n") continue;
        if ($c !== '\\') { if ($skipDepth === null) $out .= $c; continue; }
        $i++; if ($i >= $n) break;
        $d = $rtf[$i];
        if ($d === '\\' || $d === '{' || $d === '}') { if ($skipDepth === null) $out .= $d; continue; }
        if ($d === '*') { if ($skipDepth === null) $skipDepth = $depth; continue; }
        if ($d === "'") { $hex = substr($rtf, $i + 1, 2); $i += 2; if ($skipDepth === null && ctype_xdigit($hex)) $out .= mb_convert_encoding(chr(hexdec($hex)), 'UTF-8', 'Windows-1252'); continue; }
        if (!ctype_alpha($d)) continue;
        $j = $i; while ($j < $n && ctype_alpha($rtf[$j])) $j++;
        $word = substr($rtf, $i, $j - $i);
        $k = $j; if ($k < $n && ($rtf[$k] === '-' || ctype_digit($rtf[$k]))) { $k++; while ($k < $n && ctype_digit($rtf[$k])) $k++; }
        $num = $k > $j ? (int)substr($rtf, $j, $k - $j) : null;
        $i = $k; if ($i < $n && $rtf[$i] === ' ') $i++; $i--;
        if ($skipDepth === null && in_array($word, ['fonttbl', 'colortbl', 'stylesheet', 'info', 'pict'], true)) { $skipDepth = $depth; continue; }
        if ($skipDepth !== null) continue;
        if ($word === 'par' || $word === 'line') $out .= "\n";
        elseif ($word === 'tab') $out .= "\t";
        elseif ($word === 'u' && $num !== null) { $out .= mb_chr($num < 0 ? $num + 65536 : $num, 'UTF-8'); $i += $uc; }
        elseif ($word === 'uc' && $num !== null) $uc = $num;
    }
    return trim(preg_replace("/[ \t]+\n|\n{3,}/", "\n\n", $out));
}


$wo = trim((string)($_GET['wo'] ?? ''));
if ($wo === '' || strlen($wo) > 30) { http_response_code(400); echo json_encode(['success' => false, 'error' => 'repair order required']); exit; }
$flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE;
try {
    $pdo = get_pdo();
    // The number may be typed with a prefix (BEL-44969) and may be missing its leading zeros (44969 for 0044969): try it as written, its digits,
    // and the digits padded with zeros to every plausible width.
    $cands = [$wo];
    if (preg_match('/(\d+)\s*$/', $wo, $m)) {
        $dg = $m[1]; $cands[] = $dg; $core = ltrim($dg, '0'); if ($core === '') $core = '0';
        $cands[] = $core;
        for ($w = strlen($core) + 1; $w <= 12; $w++) $cands[] = str_pad($core, $w, '0', STR_PAD_LEFT);
        // keep the prefix and put the zeros after it: BEL-44969 -> BEL-044969, BEL-0044969 ...
        $pre = substr(rtrim($wo), 0, strlen(rtrim($wo)) - strlen($dg));
        if ($pre !== '') { $cands[] = $pre . $core; for ($w = strlen($core) + 1; $w <= 12; $w++) $cands[] = $pre . str_pad($core, $w, '0', STR_PAD_LEFT); }
    }
    $cands = array_values(array_unique($cands));
    $ph = []; $bind = [];
    foreach ($cands as $i => $c) { $ph[] = ":c$i"; $bind[":c$i"] = $c; }
    $st = $pdo->prepare("SELECT TOP 1 LTRIM(RTRIM(w.ORDERNUM)) AS wo, LTRIM(RTRIM(w.UNITNUMBER)) AS unit, LTRIM(RTRIM(w.UNITTYPE)) AS utype, LTRIM(RTRIM(w.STATUS)) AS status,
            LTRIM(RTRIM(w.SHOPID)) AS shop, LTRIM(RTRIM(w.ROTYPE)) AS rotype, LTRIM(RTRIM(w.VENDOR)) AS vendor, w.PRIORITY AS priority,
            CONVERT(varchar(10), w.OPENED, 120) AS opened, w.LINETOTAL AS total, CONVERT(varchar(10), w.COMPLTDATE, 120) AS completed, LTRIM(RTRIM(w.COMPLTBY)) AS completedBy,
            LTRIM(RTRIM(w.CREATEDBY)) AS createdBy, LTRIM(RTRIM(w.MAKE)) AS make, LTRIM(RTRIM(w.MODEL)) AS model, w.MODELYEAR AS myear,
            LTRIM(RTRIM(w.METERTYPE)) AS meter, w.READING AS reading, LTRIM(RTRIM(w.PHYLOCATION)) AS loc, LTRIM(RTRIM(w.PONUMBER)) AS po
        FROM TMWAMS.dbo.VIEW_REPAIRORDER_SUMMARY w WHERE LTRIM(RTRIM(w.ORDERNUM)) IN (" . implode(',', $ph) . ") ORDER BY w.OPENED DESC");
    $st->execute($bind);
    $h = $st->fetch(PDO::FETCH_ASSOC);
    $used = $h ? trim((string)$h['wo']) : null;
    if (!$h) { echo json_encode(['success' => true, 'found' => false, 'wo' => $wo], $flags); exit; }
    $st = $pdo->prepare("SELECT r.SECTIONNUM AS sec, LTRIM(RTRIM(r.SECSTATUS)) AS status, LTRIM(RTRIM(r.COMPLAINT)) AS complaint, LTRIM(RTRIM(r.COMPCODE)) AS code,
            LTRIM(RTRIM(r.REPREASON)) AS reason, CAST(r.SECCOMMENT AS varchar(4000)) AS comment, CONVERT(varchar(10), r.COMPLTDATE, 120) AS done,
            CONVERT(varchar(16), r.MODIFIED, 120) AS modified, LTRIM(RTRIM(r.MODIFIEDBY)) AS modBy
        FROM TMWAMS.dbo.VIEW_REPAIRORDER r WHERE LTRIM(RTRIM(r.ORDERNUM)) = :w ORDER BY r.SECTIONNUM");
    $st->execute([':w' => $used]);
    $secs = []; $seen = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if (isset($seen[$s['sec']])) continue; $seen[$s['sec']] = 1;   // the view may repeat a section
        $s['comment'] = wo_rtf_to_text((string)$s['comment']); $secs[] = $s;
    }
    foreach ($h as $k => $v) if (is_string($v)) $h[$k] = trim($v);
    echo json_encode(['success' => true, 'found' => true, 'wo' => $h, 'sections' => $secs], $flags);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not load the repair order: ' . safe_err($e)]);
}
