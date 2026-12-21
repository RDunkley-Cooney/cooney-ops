<?php
// Pay code links (dbo.PayrollCodeLink, sql/280), set on Lists > Payroll > Codes:
//   Not paid out : a code Paymate adds to the earnings that is not paid (a taxable benefit): left out of the Pay lines total and the line checks.
//   Same pay as  : a code the workbook and Paymate name differently: its amounts are added to the linked code's line.
// Without the table nothing is linked and the pages behave as before.
function dp_code_key($c): string { return strtoupper(preg_replace('/\s+/', ' ', trim((string)$c))); }
/** ['notpaid' => [KEY => true], 'same' => [KEY => TARGETKEY], 'label' => [KEY => code as typed]] */
function dp_code_links($pdo): array {
    static $r = null; if ($r !== null) return $r;
    $r = ['notpaid' => [], 'same' => [], 'label' => []];
    try {
        foreach ($pdo->query("SELECT LTRIM(RTRIM(Code)) AS C, Kind, LTRIM(RTRIM(LinkedCode)) AS L FROM dbo.PayrollCodeLink")->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $k = dp_code_key($x['C']);
            if ($x['Kind'] === 'NotPaid') $r['notpaid'][$k] = true;
            elseif ($x['Kind'] === 'SameAs' && (string)$x['L'] !== '') { $r['same'][$k] = dp_code_key($x['L']); $r['label'][dp_code_key($x['L'])] = trim((string)$x['L']); }
        }
    } catch (Throwable $e) { /* sql/280 not run: nothing is linked */ }
    return $r;
}
/** Detail page: fold each linked code's line into the code it is the same pay as (amounts and quantities added, difference and status worked out again). */
function dp_merge_items(array $items, array $same): array {
    if (!$same) return $items;
    $out = []; $at = [];
    foreach ($items as $it) {
        $k = dp_code_key($it['PayCode']); $t = $same[$k] ?? $k;
        if (!isset($at[$t])) { $at[$t] = count($out); $out[] = $it + ['_from' => []]; if ($t !== $k) $out[$at[$t]]['_from'][] = trim((string)$it['PayCode']); continue; }
        $o =& $out[$at[$t]];
        foreach (['WorkbookQty', 'WorkbookAmount', 'JournalQty', 'JournalAmount'] as $f) if ($it[$f] !== null) $o[$f] = (float)($o[$f] ?? 0) + (float)$it[$f];
        foreach (['WorkbookRate', 'JournalRate'] as $f) if ($o[$f] === null && $it[$f] !== null) $o[$f] = $it[$f];
        if ($t !== $k) $o['_from'][] = trim((string)$it['PayCode']); else { $o['PayCode'] = $it['PayCode']; }
        unset($o);
    }
    foreach ($out as &$o) if ($o['_from']) {
        $d = (float)($o['WorkbookAmount'] ?? 0) - (float)($o['JournalAmount'] ?? 0);
        $o['AmountDiff'] = $d; $o['Status'] = abs($d) < 0.005 ? 'OK' : ($o['WorkbookAmount'] === null ? 'Only in journal' : ($o['JournalAmount'] === null ? 'Only on workbook' : 'Different'));
        $o['PayCode'] = trim((string)$o['PayCode']) . ' (+ ' . implode(', ', $o['_from']) . ')';
    }
    unset($o);
    return $out;
}
