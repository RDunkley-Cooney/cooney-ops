<?php
/**
 * Customer Rates > Contract Compare: pick the customers and which parts of their contract to compare (agreement terms, fuel surcharge program, accessorial policy, business rules).
 * The chosen customers are the columns; each term or rule is a row, lined up by name across the customers (a gap shows where a customer has nothing for that row).
 * Read with report_ro (dbo.RateCustomer, RateTerm, RateFuelProgram, RateFuelStep, RateRuleItem). The arrows put a customer's terms or rules in a new order (save.php: term_move / rule_move; accessorial rules are matched to TMW charge lines in order, first match wins).
 */
$pageTitle = 'Customer Rates - Contract Compare';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
require_once __DIR__ . '/rules_lib.php';
$pdo = get_pdo();
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / Contract Compare';
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-compare');
$secs = ['terms' => 'Agreement terms', 'fuel' => 'Fuel surcharge program', 'acc' => 'Accessorial policy', 'biz' => 'Business rules'];
$pickC = []; foreach ((array)($_GET['c'] ?? []) as $v) { $v = (int)$v; if ($v > 0 && !in_array($v, $pickC, true)) $pickC[] = $v; }
$pickS = []; foreach ((array)($_GET['s'] ?? []) as $v) if (isset($secs[(string)$v])) $pickS[(string)$v] = true;
if (!$pickS) $pickS = array_fill_keys(array_keys($secs), true);   // nothing ticked: all four
$err = ''; $cust = []; $terms = []; $prog = []; $rules = [];
try {
    $cust = $pdo->query("SELECT CustomerID, Name, RateType, IsActive, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, CONVERT(varchar(10), ExpiryDate, 23) AS Exp, CONVERT(varchar(10), ExtendedTo, 23) AS Ext FROM dbo.RateCustomer ORDER BY Name")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pdo->query("SELECT CustomerID, TermID, TermText FROM dbo.RateTerm ORDER BY CustomerID, SortOrder, TermID")->fetchAll(PDO::FETCH_ASSOC) as $r) $terms[(int)$r['CustomerID']][] = $r;
    foreach ($pdo->query("SELECT p.CustomerID, p.ProgramID, p.Title, p.BasePrice, p.FuelPortion, p.PriceSource, p.Timing, p.AppliesTo, p.Tolerance, p.SourceRef, (SELECT COUNT(*) FROM dbo.RateFuelStep s WHERE s.ProgramID = p.ProgramID) AS Steps FROM dbo.RateFuelProgram p ORDER BY p.CustomerID, p.ProgramID")->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($prog[(int)$r['CustomerID']])) $prog[(int)$r['CustomerID']] = $r;
    foreach ($pdo->query("SELECT CustomerID, RuleID, Kind, RuleCode, Title, Charge, ChargeUnit, FreeMinutes, IncrementMinutes, IncrementCharge, MaxHours, Body, MatchWords, AuditMode, SourceRef FROM dbo.RateRuleItem ORDER BY CustomerID, Kind, SortOrder, RuleID")->fetchAll(PDO::FETCH_ASSOC) as $r) $rules[(int)$r['CustomerID']][$r['Kind'] === 'ACCESSORIAL' ? 'acc' : 'biz'][] = $r;
} catch (Throwable $e) { $err = 'The contract rules could not be read: ' . safe_err($e); }
$d = function (?string $v) { $t = $v ? strtotime($v) : 0; return $t ? date('M j, Y', $t) : ''; };
$num = function ($v, int $dec = 2) { return rtrim(rtrim(number_format((float)$v, $dec), '0'), '.'); };
$ruleLine = function (array $r) use ($num) {   // a rule's figures in one line
    $u = (string)$r['ChargeUnit']; $c = $r['Charge'] !== null ? (float)$r['Charge'] : null; $x = [];
    if ($c !== null) $x[] = $u === 'PCT_RATE' ? $num($c) . '% of the line haul' : '$' . number_format($c, 2) . ($u === 'HOUR' ? ' per hour' : ($u === 'MILE' ? ' per mile' : ' per occurrence'));
    if ($r['FreeMinutes']) $x[] = rr_hours((float)$r['FreeMinutes'] / 60) . ' free';
    if ($r['IncrementMinutes']) $x[] = 'in ' . (int)$r['IncrementMinutes'] . '-min steps' . ($r['IncrementCharge'] !== null ? ' ($' . number_format((float)$r['IncrementCharge'], 2) . ')' : '');
    if ($r['MaxHours'] !== null) $x[] = 'max ' . rr_hours((float)$r['MaxHours']);
    return implode(' · ', $x);
};
$fuelLine = function (array $p) use ($num) {
    if (in_array($p['PriceSource'], ['FCATL', 'FCAHEAVY', 'FCALTL'], true)) return [$num($p['FuelPortion'], 3) . "% of the previous month's average FCA " . ['FCATL' => 'TL', 'FCAHEAVY' => 'Heavy TL', 'FCALTL' => 'LTL'][$p['PriceSource']] . ' surcharge %', 'On the line haul'];
    return ['Fuel share ' . $num($p['FuelPortion'], 3) . '% against a base of $' . number_format((float)$p['BasePrice'], 2) . '/L (' . $p['PriceSource'] . ')', ((int)$p['Steps'] ? (int)$p['Steps'] . ' price steps · ' : '') . ($p['Timing'] === 'AVGPRIOR' ? 'average of the previous month' : 'price from the last Thursday of the previous month') . ' · ' . $p['AppliesTo']];
};
$norm = function (string $s) { return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($s))); };
$cols = []; foreach ($pickC as $id) foreach ($cust as $c) if ((int)$c['CustomerID'] === $id) $cols[] = $c;
$grid = ['terms' => [], 'acc' => [], 'biz' => []];   // key => ['label' =>, 'cells' => [customerId => [items]]]
$add = function (string $sec, string $key, string $label, int $cid, array $item) use (&$grid) { if (!isset($grid[$sec][$key])) $grid[$sec][$key] = ['key' => $key, 'label' => $label, 'lab' => false, 'cells' => []]; if (!empty($item['islab'])) $grid[$sec][$key]['lab'] = true; $grid[$sec][$key]['cells'][$cid][] = $item; };
$codeName = ['LOAD_DET' => 'Loading detention', 'UNLOAD_DET' => 'Unloading detention', 'HOLSUN' => 'Sunday / holiday premium', 'SATURDAY' => 'Saturday premium'];
foreach ($cols as $c) { $k = (int)$c['CustomerID'];
    foreach ($terms[$k] ?? [] as $i => $t) { $tx = trim((string)$t['TermText']); $pos = strpos($tx, ':'); $lab = ($pos !== false && $pos > 0 && $pos <= 45) ? trim(substr($tx, 0, $pos)) : ''; $isLab = $lab !== ''; $body = $lab !== '' ? trim(substr($tx, $pos + 1)) : $tx;
        if ($lab === '') { $w = preg_split('/\s+/', $tx); $lab = implode(' ', array_slice($w, 0, 4)) . (count($w) > 4 ? '…' : ''); }
        $add('terms', $norm($lab) ?: 'clause ' . ($i + 1), $lab, $k, ['id' => (int)$t['TermID'], 'text' => $body, 'full' => $tx, 'islab' => $isLab]); }
    foreach ($rules[$k]['acc'] ?? [] as $r) { $key = isset($codeName[$r['RuleCode']]) ? $r['RuleCode'] : $norm($r['Title']); $add('acc', $key, $codeName[$r['RuleCode']] ?? $r['Title'], $k, ['id' => (int)$r['RuleID'], 'text' => $ruleLine($r), 'words' => trim((string)$r['MatchWords']), 'src' => $r['SourceRef'], 'r' => $r]); }
    foreach ($rules[$k]['biz'] ?? [] as $r) $add('biz', $norm($r['Title']), $r['Title'], $k, ['id' => (int)$r['RuleID'], 'text' => trim((string)$r['Body']), 'mode' => $r['AuditMode'], 'r' => $r]);
}
$termsTxt = []; $progBy = []; foreach ($cols as $c) { $k = (int)$c['CustomerID']; $termsTxt[$k] = array_map(function ($t) { return trim((string)$t['TermText']); }, $terms[$k] ?? []); if (!empty($prog[$k]) && in_array($prog[$k]['PriceSource'], ['FCATL', 'FCAHEAVY', 'FCALTL'], true)) $progBy[$k] = ['share' => (float)$prog[$k]['FuelPortion'], 'series' => $prog[$k]['PriceSource'], 'tol' => (float)$prog[$k]['Tolerance']]; }
$words = []; try { foreach ($pdo->query("SELECT RuleCode, MatchWords, COUNT(*) AS N FROM dbo.RateRuleItem WHERE Kind = 'ACCESSORIAL' AND RuleCode IN ('LOAD_DET', 'UNLOAD_DET', 'HOLSUN') AND MatchWords IS NOT NULL AND LTRIM(RTRIM(MatchWords)) <> '' GROUP BY RuleCode, MatchWords ORDER BY COUNT(*) DESC")->fetchAll(PDO::FETCH_ASSOC) as $w0) if (!isset($words[$w0['RuleCode']])) $words[$w0['RuleCode']] = trim((string)$w0['MatchWords']); } catch (Throwable $e) { }   // the words other accounts use for these charges
$nc = count($cols); $minW = 150 + 250 * max($nc, 1);
$cell = function (string $sec, int $cid, ?array $items, string $rowKey, string $rowLab = '') use ($codeName) {   // one cell: the text, the arrows and the edit buttons
    $kind = $sec === 'biz' ? 'BUSINESS' : (isset($codeName[$rowKey]) ? $rowKey : 'OTHER');
    $add = $sec === 'terms' ? '<button type="button" class="fs-xb cmE" data-k="term" data-id="0" data-cid="' . $cid . '"' . ($rowLab !== '' ? ' data-text="' . h($rowLab . ': ') . '" title="The clause starts with the row name so it lines up here"' : '') . '>+ Add</button>' : '<button type="button" class="fs-xb cmE" data-k="ruleadd" data-t="' . h($kind) . '" data-cid="' . $cid . '">+ Add</button>';
    if (!$items) return '<td class="cm-gap" data-t="">&mdash;<br>' . $add . '</td>';
    $out = '<td data-t="' . h(strtolower(implode('|', array_map(function ($x) { return $x['text'] . '~' . ($x['words'] ?? ''); }, $items)))) . '" data-list="' . ($sec === 'terms' ? 'term' : 'rule') . '">';
    foreach ($items as $x) {
        $ed = '';
        if ($sec === 'terms') $ed = '<button type="button" class="fs-xb cmE" data-k="term" data-id="' . (int)$x['id'] . '" data-cid="' . $cid . '" data-text="' . h($x['full']) . '">Edit</button>';
        elseif (stripos((string)$x['r']['SourceRef'], 'Agreement terms') === 0) { $r = $x['r']; $ed = '<button type="button" class="fs-xb cmE" data-k="rule" data-cid="' . $cid . '" data-r="' . h(json_encode(['id' => (int)$r['RuleID'], 'code' => $r['RuleCode'], 'kind' => $r['Kind'], 'title' => $r['Title'], 'charge' => $r['Charge'], 'unit' => $r['ChargeUnit'], 'free' => $r['FreeMinutes'], 'inc' => $r['IncrementMinutes'], 'incc' => $r['IncrementCharge'], 'max' => $r['MaxHours'], 'body' => $r['Body'], 'words' => $r['MatchWords'], 'src' => $r['SourceRef']])) . '">Edit</button>'; }
        else $ed = '<span class="cm-dim" title="Loaded from a contract: changed by Data, not here">contract</span>';
        $out .= '<div class="ci" data-id="' . (int)$x['id'] . '"><span class="tx">' . h($x['text']) . (($x['words'] ?? '') !== '' ? '<br><span class="w">TMW charge words: ' . h($x['words']) . '</span>' : '') . ((($x['mode'] ?? '') !== '') ? ' <span class="pillx' . ($x['mode'] === 'AUTO' ? ' auto' : '') . '">' . ($x['mode'] === 'AUTO' ? 'Automatic' : 'Reference') . '</span>' : '') . '<br>' . $ed . '</span></div>';
    }
    return $out . '</td>';
};
?>
<style>
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; }
.fs-xb.pri { background: var(--accent, #2b5d8a); color: #fff; border-color: var(--accent, #2b5d8a); padding: 3px 14px; font-size: 12px; }
.fx-stack > .fx-card.cm-main { flex: 1 1 auto; display: flex; flex-direction: column; min-height: 0; min-width: 0; }
.cm-pick { margin: 0 0 8px; } .cm-pick > summary { cursor: pointer; font: 700 13px/22px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #0e1a2e; } .cm-pick > summary small { font-weight: 400; color: #5b6b7f; font-size: 11.5px; }
.cm-form { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 1fr); gap: 14px; margin-top: 6px; } .cm-form h4 { margin: 0 0 4px; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: #5b6b7f; }
.cm-list { columns: 3 190px; column-gap: 12px; max-height: 190px; overflow: auto; border: 1px solid #dbe2ee; border-radius: 6px; padding: 6px 10px; background: #fff; font-size: 12px; } .cm-list label, .cm-opts label { display: block; break-inside: avoid; padding: 1px 0; cursor: pointer; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; } .cm-list label.former { color: #7b8794; }
.cm-opts label { font-size: 12.5px; padding: 3px 0; } .cm-tools { display: flex; gap: 8px; align-items: center; margin: 5px 0 0; font-size: 12px; } .cm-tools input[type=search] { height: 24px; box-sizing: border-box; font: inherit; font-size: 12px; padding: 2px 8px; border: 1px solid #c9d1de; border-radius: 6px; width: 180px; }
.cm-sc { overflow: auto; flex: 1 1 auto; min-height: 0; border-top: 1px solid #e1e6ef; }
#cmTbl { table-layout: fixed; border-collapse: separate; border-spacing: 0; width: 100%; } #cmTbl th, #cmTbl td { padding: 6px 10px; vertical-align: top; font-size: 12px; line-height: 1.4; border-bottom: 1px solid #e3e8f0; border-left: 1px solid #eef1f6; overflow-wrap: anywhere; }
#cmTbl thead th { position: sticky; top: 0; z-index: 3; text-align: left; background: #eef3f9; border-bottom: 2px solid #c9d6e6; } #cmTbl thead th a { color: var(--accent, #2b5d8a); font-weight: 700; text-decoration: none; font-size: 13px; } #cmTbl thead th a:hover { text-decoration: underline; }
#cmTbl .cm-l { position: sticky; left: 0; z-index: 2; background: #f8f9fc; font-weight: 600; color: #27344d; border-left: 0; } #cmTbl thead th.cm-l { z-index: 4; background: #eef3f9; }
#cmTbl tr.cm-sec td { background: #dfe8f4; font-weight: 700; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: #27415f; padding: 4px 10px; position: static; border-left: 0; }
.cm-dim { color: #7b8794; font-weight: 400; font-size: 11px; } .cm-gap { color: #b4bcc9; text-align: center; background: #fbfbfd; } .cm-bad { color: #b23a2e; font-weight: 700; }
.ci { display: flex; gap: 5px; align-items: flex-start; padding: 0 0 3px; } .ci + .ci { border-top: 1px dotted #dfe5ee; padding-top: 3px; } .ci .tx { flex: 1 1 auto; min-width: 0; }
.ci .ar { display: none; flex: none; display: flex; flex-direction: column; gap: 1px; opacity: .35; } td:hover .ci .ar { opacity: 1; } .ci .ar button { font: inherit; font-size: 9px; line-height: 1; width: 16px; height: 12px; padding: 0; border: 1px solid #d3dae6; border-radius: 3px; background: #fff; color: #2b5d8a; cursor: pointer; } .ci .ar button:hover { background: #eef4fc; } .ci .ar button:disabled { opacity: .3; cursor: default; }
.rar { float: right; display: flex; flex-direction: column; gap: 1px; margin: 0 0 0 4px; } .rar button { font: inherit; font-size: 9px; line-height: 1; width: 16px; height: 12px; padding: 0; border: 1px solid #d3dae6; border-radius: 3px; background: #fff; color: #2b5d8a; cursor: pointer; } .rar button:hover { background: #eef4fc; }
.w { color: #5b6b7f; font-size: 11px; } .pillx { display: inline-block; padding: 0 6px; border-radius: 9px; font-size: 10px; font-weight: 600; background: #e5e7eb; color: #4b5563; } .pillx.auto { background: #dcefe3; color: #245c3a; }
.ci .tx .cmE { margin-top: 2px; font-size: 10px; line-height: 14px; padding: 0 6px; } .cm-gap .cmE { margin-top: 3px; font-size: 10px; line-height: 14px; padding: 0 6px; }
#rmBg { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(14, 26, 46, .45); z-index: 9000; align-items: center; justify-content: center; } #rmBg.on { display: flex; }
.rm { background: #fff; border-radius: 10px; width: 520px; max-width: 94vw; max-height: 92vh; overflow: auto; padding: 14px 18px 16px; box-shadow: 0 10px 40px rgba(0,0,0,.3); font-size: 12.5px; }
.rm h3 { margin: 0 0 8px; font-size: 14px; } .rm label { display: block; margin: 7px 0 0; color: #5b6b7f; font-size: 11.5px; } .rm label.i { display: inline-block; vertical-align: top; width: 48%; margin-right: 1%; }
.rm input, .rm select, .rm textarea { display: block; width: 100%; box-sizing: border-box; font: inherit; font-size: 12.5px; padding: 3px 6px; border: 1px solid #c9d1de; border-radius: 5px; color: #1b2230; background: #fff; } .rm textarea { min-height: 60px; resize: vertical; }
.rm .hint { color: #7b8794; font-size: 11px; margin: 2px 0 0; } .rm .btns { display: flex; gap: 8px; margin-top: 12px; align-items: center; } .rm .btns .msg { color: #b23a2e; font-size: 12px; flex: 1; text-align: right; }
.rm .pri { background: #1f5fae; color: #fff; border: 0; border-radius: 5px; padding: 4px 16px; font-weight: 700; cursor: pointer; } .rm .sec { background: #fff; border: 1px solid #c9d1de; border-radius: 5px; padding: 4px 12px; cursor: pointer; } .rm .del { color: #b23a2e; border-color: #e3b5b0; }
.cm-msg { padding: 26px 14px; color: #5b6b7f; font-size: 13px; text-align: center; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div><?php else: ?>
<div class="fx-card cm-main">
<details class="cm-pick"<?= $cols ? '' : ' open' ?>><summary>Choose what to compare <small><?= $cols ? count($cols) . ' customer' . (count($cols) === 1 ? '' : 's') . ' &middot; ' . h(implode(', ', array_intersect_key($secs, $pickS))) : 'tick the customers and the parts of the contract, then press Compare' ?></small></summary>
<form method="get" action="" id="cmForm"><div class="cm-form">
  <div><h4>Customers</h4><div class="cm-list" id="cmList"><?php foreach ($cust as $c): ?><label class="<?= (int)$c['IsActive'] ? '' : 'former' ?>" data-n="<?= h(strtolower($c['Name'])) ?>" data-act="<?= (int)$c['IsActive'] ?>"><input type="checkbox" name="c[]" value="<?= (int)$c['CustomerID'] ?>"<?= in_array((int)$c['CustomerID'], $pickC, true) ? ' checked' : '' ?>> <?= h($c['Name']) ?><?= (int)$c['IsActive'] ? '' : ' (former)' ?></label><?php endforeach; ?></div>
    <div class="cm-tools"><input type="search" id="cmQ" placeholder="Find a customer&hellip;"><a href="#" class="fs-xb" id="cmAll">Tick all shown</a><a href="#" class="fs-xb" id="cmNone">Clear</a></div></div>
  <div class="cm-opts"><h4>Compare</h4><?php foreach ($secs as $k => $lab): ?><label><input type="checkbox" name="s[]" value="<?= $k ?>"<?= isset($pickS[$k]) ? ' checked' : '' ?>> <?= h($lab) ?></label><?php endforeach; ?>
    <label style="margin-top:6px"><input type="checkbox" id="cmDiff"> Only rows that differ</label><div class="cm-tools"><button type="submit" class="fs-xb pri">Compare</button></div></div>
</div></form></details>
<?php if (!$cols): ?><div class="cm-msg">No customers chosen yet. Tick two or more customers above and press Compare.</div>
<?php else: ?>
<div id="cmBar" style="display:none; margin:0 0 6px; padding:6px 12px; background:#fff4d6; border:1px solid #e8cf8f; border-radius:6px; font-size:12.5px; align-items:center; gap:12px"><span id="cmBarTx" style="flex:1 1 auto"></span><button type="button" class="fs-xb pri" id="cmBarSave">Save this order</button><button type="button" class="fs-xb" id="cmBarCancel">Discard</button></div>
<div class="cm-sc"><table class="report-table" id="cmTbl" style="min-width:<?= $minW ?>px"><colgroup><col style="width:150px"><?php foreach ($cols as $c): ?><col><?php endforeach; ?></colgroup>
<thead><tr><th class="cm-l"></th><?php foreach ($cols as $c): $end = ($c['Ext'] && (!$c['Exp'] || $c['Ext'] > $c['Exp'])) ? $c['Ext'] : $c['Exp']; ?><th data-cid="<?= (int)$c['CustomerID'] ?>"><a href="<?= h(BASE_URL) ?>/rates/customer.php?id=<?= (int)$c['CustomerID'] ?>"><?= h($c['Name']) ?></a><br><span class="cm-dim"><?= h($c['RateType']) ?> &middot; <?= $c['Eff'] ? h($d($c['Eff'])) . ' to ' . ($end ? h($d($end)) : 'no end date') : 'no dates' ?><?= (int)$c['IsActive'] ? '' : ' &middot; former' ?></span><br><span class="cm-dim"><a href="<?= h(BASE_URL) ?>/rates/rules.php?id=<?= (int)$c['CustomerID'] ?>" style="font-size:11px">Rules</a> &middot; <a href="<?= h(BASE_URL) ?>/rates/audit.php?id=<?= (int)$c['CustomerID'] ?>" style="font-size:11px">Audit</a></span></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach (['terms', 'fuel', 'acc', 'biz'] as $sec): if (!isset($pickS[$sec])) continue; ?>
<tr class="cm-sec"><td colspan="<?= $nc + 1 ?>"><?= h($secs[$sec]) ?><?php if ($sec !== 'fuel'): ?><span class="cm-dim cmHint" style="text-transform:none; letter-spacing:0; margin-left:10px">Use the arrows beside a name to put the rows in the order every customer should have, then save the order</span><?php endif; ?></td></tr>
<?php if ($sec === 'fuel'): ?>
<tr class="cm-r"><td class="cm-l">Fuel surcharge</td><?php foreach ($cols as $c): $P = $prog[(int)$c['CustomerID']] ?? null; if (!$P): ?><td class="cm-bad" data-t="">None<br><button type="button" class="fs-xb cmE" data-k="fuel" data-cid="<?= (int)$c['CustomerID'] ?>">Set from agreement</button></td><?php else: [$f1, $f2] = $fuelLine($P); ?><td data-t="<?= h(strtolower($f1 . '|' . $f2)) ?>"><b><?= h($f1) ?></b><br><span class="cm-dim"><?= h($f2) ?></span><?php if (isset($progBy[(int)$c['CustomerID']])): ?><br><button type="button" class="fs-xb cmE" data-k="fuel" data-cid="<?= (int)$c['CustomerID'] ?>">Change</button><?php endif; ?></td><?php endif; endforeach; ?></tr>
<?php else: if (!$grid[$sec]): ?><tr><td class="cm-l"></td><td colspan="<?= $nc ?>" class="cm-gap" style="text-align:left">Nothing on file for these customers.</td></tr><?php endif;
    foreach ($grid[$sec] as $row): ?>
<tr class="cm-r" data-sec="<?= $sec ?>"><td class="cm-l"><span class="rar"><button type="button" class="rup" title="Move this row up">&#9650;</button><button type="button" class="rdn" title="Move this row down">&#9660;</button></span><?= h($row['label']) ?></td><?php foreach ($cols as $c) echo $cell($sec, (int)$c['CustomerID'], $row['cells'][(int)$c['CustomerID']] ?? null, (string)$row['key'], $sec === 'terms' && !empty($row['lab']) ? (string)$row['label'] : ''); ?></tr>
<?php endforeach; endif; endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>
<script>
(function () {
  var q = document.getElementById("cmQ"), list = document.getElementById("cmList");
  function labs() { return Array.prototype.slice.call(list.querySelectorAll("label")); }
  q.addEventListener("input", function () { var t = q.value.trim().toLowerCase(); labs().forEach(function (l) { l.style.display = !t || l.getAttribute("data-n").indexOf(t) >= 0 ? "" : "none"; }); });
  q.addEventListener("keydown", function (e) { if (e.key === "Enter") e.preventDefault(); });
  document.getElementById("cmAll").addEventListener("click", function (e) { e.preventDefault(); labs().forEach(function (l) { if (l.style.display !== "none" && l.getAttribute("data-act") === "1") l.querySelector("input").checked = true; }); });
  document.getElementById("cmNone").addEventListener("click", function (e) { e.preventDefault(); labs().forEach(function (l) { l.querySelector("input").checked = false; }); });
  var tbl = document.getElementById("cmTbl"); if (!tbl) return;
  // only rows that differ: hide a row when every customer has it and the text is the same
  document.getElementById("cmDiff").addEventListener("change", function () { var on = this.checked;
    Array.prototype.forEach.call(tbl.querySelectorAll("tr.cm-r"), function (r) { var c = Array.prototype.slice.call(r.children, 1).map(function (x) { return x.getAttribute("data-t"); }); var same = c.length > 1 && c.every(function (v) { return v !== "" && v === c[0]; }); r.style.display = on && same ? "none" : ""; }); });
  // the arrows beside a row name: the row moves on the screen; Save then gives every chosen customer that order (a customer's other terms or rules keep their place after these)
  var changed = {}, names = { terms: "Agreement terms", acc: "Accessorial policy", biz: "Business rules" }, bar = document.getElementById("cmBar"), nCust = tbl.querySelectorAll("thead th[data-cid]").length;
  function dirty(sec) { changed[sec] = true; var l = Object.keys(changed).map(function (k) { return names[k]; }).join(", "); document.getElementById("cmBarTx").textContent = "You moved rows in " + l + ". Save this order for all " + nCust + " customer" + (nCust === 1 ? "" : "s") + "?"; bar.style.display = "flex"; }
  tbl.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".rar button") : null; if (!b) return;
    var tr = b.closest("tr"), up = b.classList.contains("rup"), o = up ? tr.previousElementSibling : tr.nextElementSibling; if (!o || !o.classList.contains("cm-r") || o.getAttribute("data-sec") !== tr.getAttribute("data-sec")) return; tr.parentNode.insertBefore(up ? tr : o, up ? o : tr); dirty(tr.getAttribute("data-sec"));
  });
  document.getElementById("cmBarCancel").addEventListener("click", function () { location.reload(); });
  document.getElementById("cmBarSave").addEventListener("click", function () {
    var btn = this, secs = Object.keys(changed); btn.disabled = true; btn.textContent = "Saving...";
    function one(n) { if (n >= secs.length) { location.reload(); return; } var sec = secs[n], orders = {};
      Array.prototype.forEach.call(tbl.querySelectorAll("thead th[data-cid]"), function (th, j) { var ids = []; Array.prototype.forEach.call(tbl.querySelectorAll('tr.cm-r[data-sec="' + sec + '"]'), function (r) { Array.prototype.forEach.call(r.children[j + 1].querySelectorAll(".ci"), function (ci) { ids.push(ci.getAttribute("data-id")); }); }); orders[th.getAttribute("data-cid")] = ids; });
      var b = new URLSearchParams(); b.append("action", "order_save"); b.append("kind", sec); b.append("orders", JSON.stringify(orders));
      fetch("<?= h(BASE_URL) ?>/rates/save.php", { method: "POST", body: b, credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" } }).then(function (r) { return r.json().catch(function () { return { success: false, error: "The server did not answer properly (HTTP " + r.status + ")" }; }); })
        .then(function (j) { if (j && j.success) one(n + 1); else { alert("Not saved: " + ((j && j.error) || "unknown error")); btn.disabled = false; btn.textContent = "Save this order"; } }).catch(function (er) { alert("Not saved: " + er.message); btn.disabled = false; btn.textContent = "Save this order"; });
    }
    one(0);
  });
})();
</script>
<?php if ($cols): ?>
<div id="rmBg"><div class="rm" id="rmRule" style="display:none">
  <h3 id="rmTitle">Add rule</h3>
  <details id="rmTerms" style="margin:0 0 4px;display:none"><summary style="cursor:pointer;color:#2b5d8a;font-size:12px">Agreement terms of this customer</summary><ol id="rmTermsOl" style="margin:4px 0 0;padding-left:20px;font-size:11.5px;color:#27344d"></ol></details>
  <label>Kind of rule<select id="rmKind"><option value="LOAD_DET">Loading detention</option><option value="UNLOAD_DET">Unloading detention</option><option value="HOLSUN">Sunday / holiday premium (% of line haul)</option><option value="SATURDAY">Saturday premium (% of line haul)</option><option value="MIN_HOURS">Hourly lanes: minimum hours and billing blocks</option><option value="OTHER">Other accessorial charge</option><option value="BUSINESS">Business rule (for reference)</option></select></label>
  <label>Title<input type="text" id="rmTtl" maxlength="200" placeholder="e.g. Demurrage"></label>
  <div id="rmAcc">
    <label class="i" id="rmChLbl">Charge ($ per hour)<input type="text" id="rmCharge" inputmode="decimal"></label><label class="i" id="rmUnitW">Charged<select id="rmUnit"><option value="EACH">per occurrence</option><option value="HOUR">per hour</option><option value="MILE">per mile</option></select></label>
    <label class="i tm">Free time (in hours; 1.5 = 1 h 30 m)<input type="text" id="rmFree" inputmode="decimal" placeholder="e.g. 1"></label><label class="i tm">Maximum (in hours; 1.5 = 1 h 30 m)<input type="text" id="rmMax" inputmode="decimal" placeholder="blank = no limit"></label>
    <label class="i tm">Billed in steps of (minutes)<input type="text" id="rmInc" inputmode="numeric" placeholder="e.g. 15"></label><label class="i tm">Charge per step ($)<input type="text" id="rmIncC" inputmode="decimal" placeholder="blank = rate / hour x step"></label>
    <p class="hint tm">Example: $110.00 per hour, $27.50 per quarter hour, one hour free: charge 110, free time 1, step 15 minutes, charge per step 27.50.</p>
    <label id="rmWordsW">TMW charge words<input type="text" id="rmWords" maxlength="300" placeholder="e.g. DEMURRAGE, DETENTION (the words TMW uses for the charge, comma separated)"></label>
  </div>
  <p class="hint" id="rmAuto" style="display:none"></p>
  <label>Agreement clause to copy from<select id="rmClause"><option value="">(pick a clause to fill in the text below)</option></select></label>
  <label>What the agreement says<textarea id="rmBody" maxlength="2000"></textarea></label>
  <label>Source<input type="text" id="rmSrc" maxlength="200" value="Agreement terms"></label>
  <div class="btns"><button type="button" class="pri" id="rmSave">Save</button><button type="button" class="sec" id="rmCancel">Cancel</button><button type="button" class="sec del" id="rmDel" style="display:none">Delete</button><span class="msg" id="rmMsg"></span></div>
</div>
<div class="rm" id="rmFuel" style="display:none">
  <h3>Fuel surcharge from the agreement</h3>
  <label>Share of the FCA surcharge (%)<input type="text" id="fsShare" inputmode="decimal" value="75"></label>
  <label>FCA series<select id="fsSeries"><option value="FCATL">TL (truckload)</option><option value="FCAHEAVY">Heavy TL</option><option value="FCALTL">LTL</option></select></label>
  <label>Match tolerance (points of surcharge %)<input type="text" id="fsTol" inputmode="decimal" value="0.15"></label>
  <p class="hint">The surcharge is this share of the previous month's average FCA surcharge %, applied to the line haul. The agreement dates come from the account.</p>
  <div class="btns"><button type="button" class="pri" id="fsSave">Save</button><button type="button" class="sec" id="fsCancel">Cancel</button><span class="msg" id="fsMsg"></span></div>
</div>
<div class="rm" id="rmTerm" style="display:none"><h3 id="tmTitle">Change clause</h3><label>Clause text<textarea id="tmText" style="min-height:120px" maxlength="4000"></textarea></label><div class="btns"><button type="button" class="pri" id="tmSave">Save</button><button type="button" class="sec" id="tmCancel">Cancel</button><button type="button" class="sec del" id="tmDel" style="display:none">Delete</button><span class="msg" id="tmMsg"></span></div></div>
</div>
<script>(function () {
  var CID = 0, TERMS = [], TERMS_BY = <?= json_encode((object)$termsTxt) ?>, WORDS = <?= json_encode((object)$words) ?>, PROG = null, PROG_BY = <?= json_encode((object)$progBy) ?>, URL = "<?= h(BASE_URL) ?>/rates/save.php";
  var $ = function (id) { return document.getElementById(id); }, bg = $("rmBg"), cur = null;
  function post(data, msgEl) {   // the same way the customer page posts; any problem is shown in the form and in a message box
    var b = new URLSearchParams(); for (var k in data) if (data[k] !== null && data[k] !== undefined) b.append(k, data[k]);
    msgEl.style.color = ""; msgEl.textContent = "Saving...";
    function fail(t) { msgEl.style.color = "#b23a2e"; msgEl.textContent = t; alert("Not saved: " + t); }
    fetch(URL, { method: "POST", body: b, credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" } }).then(function (r) { return r.json().catch(function () { return { success: false, error: "The server did not answer properly (HTTP " + r.status + ")" }; }); })
      .then(function (j) { if (j && j.success) location.reload(); else fail((j && j.error) || "Not saved"); }).catch(function (e) { fail("Could not reach the server (" + e.message + ")"); });
  }
  function close() { bg.classList.remove("on"); $("rmRule").style.display = "none"; $("rmFuel").style.display = "none"; $("rmTerm").style.display = "none"; }
  function scan(TERMS, kind) {
    var o = { used: [] }, ld = kind === "LOAD_DET";
    if (kind === "HOLSUN" || kind === "SATURDAY") { TERMS.forEach(function (t, i) { var m = t.match(kind === "SATURDAY" ? /(\d+(?:\.\d+)?)\s*%[^%]*?\bSaturdays?\b/i : /(\d+(?:\.\d+)?)\s*%[^%]*?\b(?:Sundays?|holidays?)\b/i); if (m && o.rate === undefined) { o.rate = m[1]; o.used.push(i); } }); return o; }
    if (kind === "MIN_HOURS") { TERMS.forEach(function (t, i) { var hit = false, m = t.match(/minimum[^.\d]{0,40}?(\d+(?:\.\d+)?)\s*(?:hours?|hrs?)\b/i); if (m && o.rate === undefined) { o.rate = m[1]; hit = true; }
        m = t.match(/(\d+)[\s-]*min(?:ute)?s?\b[^.]{0,30}?\b(?:blocks?|increments?|intervals?|steps?)\b|\bquarter[\s-]*hours?\b/i); if (m && o.inc === undefined) { o.inc = m[1] || 15; hit = true; } if (hit) o.used.push(i); }); return o; }
    var wordsNum = { one: 1, two: 2, three: 3, four: 4, half: 0.5 };
    TERMS.forEach(function (t, i) {
      var m, hit = false;
      m = t.match(ld ? /\((\d+(?:\.\d+)?)\)\s*hours?[^()$]*?\bloading\b/i : /\((\d+(?:\.\d+)?)\)\s*hours?[^()$]*?\bunloading\b/i);
      if (m && /free/i.test(t) && o.free === undefined) { o.free = m[1]; hit = true; }
      m = t.match(/\$\s*([\d,]+(?:\.\d+)?)[^$]*?\bper\s+hour\b/i); if (m && o.rate === undefined) { o.rate = m[1].replace(/,/g, ""); hit = true; }
      m = t.match(/\$\s*([\d,]+(?:\.\d+)?)[^$]*?\bper\s+(quarter|half)[\s-]*hour\b/i); if (m && o.incc === undefined) { o.incc = m[1].replace(/,/g, ""); o.inc = m[2].toLowerCase() === "quarter" ? 15 : 30; hit = true; }
      if (hit) o.used.push(i);
    });
    return o;
  }
  function autofill() {
    var k = $("rmKind").value; if (cur || ["LOAD_DET", "UNLOAD_DET", "HOLSUN", "SATURDAY", "MIN_HOURS"].indexOf(k) < 0) { $("rmAuto").style.display = "none"; return; }
    var o = scan(TERMS, k), n = 0; $("rmFree").value = o.free !== undefined ? o.free : ""; $("rmCharge").value = o.rate !== undefined ? o.rate : ""; $("rmIncC").value = o.incc !== undefined ? o.incc : ""; $("rmInc").value = o.inc !== undefined ? o.inc : ""; $("rmWords").value = k === "SATURDAY" ? "" : (WORDS[k] || ""); if (k === "MIN_HOURS" && $("rmInc").value === "") $("rmInc").value = "15";
    if (o.used.length) { $("rmBody").value = o.used.map(function (i) { return TERMS[i]; }).join(" "); $("rmSrc").value = "Agreement terms, clause" + (o.used.length > 1 ? "s " : " ") + o.used.map(function (i) { return i + 1; }).join(" and "); }
    var a = $("rmAuto"); a.style.display = ""; a.textContent = o.used.length ? "Filled in from the agreement terms (clause" + (o.used.length > 1 ? "s " : " ") + o.used.map(function (i) { return i + 1; }).join(" and ") + "): check the figures before saving." + (WORDS[k] ? " The TMW charge words are the ones the other accounts use." : "") : "No figures could be read from the agreement terms: enter them below.";
  }
  function sync() {
    var k = $("rmKind").value, mh = k === "MIN_HOURS", acc = k !== "BUSINESS", det = k === "LOAD_DET" || k === "UNLOAD_DET", pr = k === "HOLSUN" || k === "SATURDAY"; $("rmAcc").style.display = acc ? "" : "none"; $("rmUnitW").style.display = det || pr || mh ? "none" : ""; $("rmChLbl").firstChild.nodeValue = mh ? "Minimum hours billed" : (pr ? "Premium (% of the line haul)" : (det ? "Rate ($ per hour)" : "Charge ($)")); $("rmInc").parentNode.firstChild.nodeValue = mh ? "Then billed in blocks of (minutes)" : "Billed in steps of (minutes)";
    Array.prototype.forEach.call(document.querySelectorAll("#rmAcc .tm"), function (e) { e.style.display = pr || mh ? "none" : ""; }); if (mh) $("rmInc").parentNode.style.display = ""; $("rmWordsW").style.display = k === "SATURDAY" || mh ? "none" : "";
    if (!cur && (det || pr || mh)) $("rmTtl").value = {LOAD_DET: "Loading detention", UNLOAD_DET: "Unloading detention", HOLSUN: "Sunday and holiday premium", SATURDAY: "Saturday premium", MIN_HOURS: "Hourly lanes: minimum hours and billing blocks"}[k];
  }
  var cl = $("rmClause");
  function fillClauses() { while (cl.options.length > 1) cl.remove(1); var ol = $("rmTermsOl"); ol.innerHTML = ""; TERMS.forEach(function (t, i) { var o = document.createElement("option"); o.value = i; o.textContent = (i + 1) + ". " + (t.length > 70 ? t.slice(0, 70) + "..." : t); cl.appendChild(o); var li = document.createElement("li"); li.style.margin = "0 0 3px"; li.textContent = t; ol.appendChild(li); }); $("rmTerms").style.display = TERMS.length ? "" : "none"; }
  cl.addEventListener("change", function () { if (cl.value === "") return; var i = +cl.value; $("rmBody").value = TERMS[i]; $("rmSrc").value = "Agreement terms, clause " + (i + 1); });
  $("rmKind").addEventListener("change", function () { sync(); autofill(); });
  function openRule(t, r, cid) {
    CID = cid; TERMS = TERMS_BY[cid] || []; fillClauses(); cur = r; $("rmMsg").textContent = ""; cl.value = ""; $("rmTitle").textContent = r ? "Change rule" : "Add rule"; $("rmDel").style.display = r ? "" : "none";
    var kind = r ? (r.code === "MIN_HOURS" ? "MIN_HOURS" : (r.kind === "BUSINESS" ? "BUSINESS" : (["LOAD_DET", "UNLOAD_DET", "HOLSUN", "SATURDAY"].indexOf(r.code) >= 0 ? r.code : "OTHER"))) : (t === "BUSINESS" ? "BUSINESS" : (["LOAD_DET", "UNLOAD_DET", "HOLSUN", "SATURDAY", "OTHER", "MIN_HOURS"].indexOf(t) >= 0 ? t : "LOAD_DET"));
    $("rmKind").value = kind; $("rmKind").disabled = !!r;
    $("rmTtl").value = r ? r.title || "" : ""; $("rmCharge").value = r && r.charge !== null ? r.charge : ""; $("rmUnit").value = r && r.unit ? r.unit : "EACH";
    $("rmFree").value = r && r.free !== null && r.free !== undefined ? String(+r.free / 60) : ""; $("rmMax").value = r && r.max !== null && r.max !== undefined ? r.max : ""; $("rmInc").value = r && r.inc ? r.inc : ""; $("rmIncC").value = r && r.incc !== null && r.incc !== undefined ? r.incc : "";
    $("rmWords").value = r && r.words ? r.words : ""; $("rmBody").value = r ? r.body || "" : ""; $("rmSrc").value = r ? r.src || "Agreement terms" : "Agreement terms"; sync(); $("rmAuto").style.display = "none"; if (!r) autofill();
    bg.classList.add("on"); $("rmRule").style.display = ""; $("rmFuel").style.display = "none"; $("rmTerm").style.display = "none";
  }
  $("rmCancel").addEventListener("click", close); bg.addEventListener("mousedown", function (e) { if (e.target === bg) close(); });
  $("rmSave").addEventListener("click", function () {
    post({ action: "rule_save", rule_id: cur ? cur.id : "", customer_id: CID, rule_type: $("rmKind").value, title: $("rmTtl").value, charge: $("rmCharge").value, charge_unit: $("rmUnit").value, free_hours: $("rmFree").value, max_hours: $("rmMax").value,
      increment_minutes: $("rmInc").value, increment_charge: $("rmIncC").value, match_words: $("rmWords").value, body: $("rmBody").value, source: $("rmSrc").value }, $("rmMsg"));
  });
  $("rmDel").addEventListener("click", function () { if (cur && confirm("Delete this rule? The audit will stop checking it.")) post({ action: "rule_delete", rule_id: cur.id }, $("rmMsg")); });
  function openFuel(cid) { CID = cid; PROG = PROG_BY[cid] || null; $("fsMsg").textContent = ""; if (PROG) { $("fsShare").value = PROG.share; $("fsSeries").value = PROG.series; $("fsTol").value = PROG.tol; } else { $("fsShare").value = 75; $("fsSeries").value = "FCATL"; $("fsTol").value = 0.15; } bg.classList.add("on"); $("rmRule").style.display = "none"; $("rmTerm").style.display = "none"; $("rmFuel").style.display = ""; }
  $("fsCancel").addEventListener("click", close);
  $("fsSave").addEventListener("click", function () { post({ action: "fuel_share_save", customer_id: CID, share: $("fsShare").value, series: $("fsSeries").value, tolerance: $("fsTol").value }, $("fsMsg")); });
  document.addEventListener("keydown", function (e) { if (e.key === "Escape") close(); });
  function openTerm(cid, id, text) { CID = cid; tcur = id; $("tmTitle").textContent = id ? "Change clause" : "Add clause"; $("tmText").value = text || ""; $("tmDel").style.display = id ? "" : "none"; $("tmMsg").textContent = ""; bg.classList.add("on"); $("rmRule").style.display = "none"; $("rmFuel").style.display = "none"; $("rmTerm").style.display = ""; $("tmText").focus(); }
  var tcur = 0; $("tmCancel").addEventListener("click", close);
  $("tmSave").addEventListener("click", function () { post({ action: "term_save", term_id: tcur || "", customer_id: CID, text: $("tmText").value }, $("tmMsg")); });
  $("tmDel").addEventListener("click", function () { if (tcur && confirm("Delete this clause?")) post({ action: "term_delete", term_id: tcur }, $("tmMsg")); });
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".cmE") : null; if (!b) return; e.preventDefault(); var cid = +b.getAttribute("data-cid"), k = b.getAttribute("data-k");
    if (k === "term") openTerm(cid, +b.getAttribute("data-id") || 0, b.getAttribute("data-text") || ""); else if (k === "rule") openRule("", JSON.parse(b.getAttribute("data-r")), cid); else if (k === "ruleadd") openRule(b.getAttribute("data-t"), null, cid); else if (k === "fuel") openFuel(cid);
  });
})();</script>
<?php endif; ?>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
