<?php
$pageTitle = 'Fuel Cards';
/**
 * Fuel Reporting > Fuel Cards: every fuel card and who has really been using it.
 * List: dbo.vFuelCardUsage (one row per card). Click a card for its trucks and drivers (dbo.vFuelCardUnit), its card checks (dbo.vFuelCardCheck),
 * its card-list history (dbo.FuelCardHistory) and its purchases (dbo.vFuelTransaction). Read only.
 * Cards: PetroPass follows the driver; Esso and Stinson follow the truck; Yard is the pump fobs (vehicle or driver).
 * Card numbers show in full (asked for). A card is opened by a short hash in the address, never by its number.
 */
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/fuel-table.php';
require_once __DIR__ . '/../../includes/ui.php';
require_page_access('fuel-cards');
$pdo = get_pdo();
ini_set('max_execution_time', 120); set_time_limit(120);
$CAP = 3000;

$supSel = trim((string)($_GET['sup'] ?? '')); $kindSel = trim((string)($_GET['kind'] ?? '')); $stSel = trim((string)($_GET['st'] ?? '')); $qSel = trim((string)($_GET['q'] ?? '')); $act = ($_GET['act'] ?? '') === '1';
foreach (['supSel', 'kindSel', 'stSel', 'qSel'] as $v) if (strlen($$v) > 60) $$v = substr($$v, 0, 60);
$coSel = in_array($_GET['co'] ?? '', ['transit', 'all'], true) ? $_GET['co'] : '';   // '' = Cooney Transport, how the page opens
$frag = ($_GET['frag'] ?? '') === '1';   // frag=1 returns only the selected card's tiles, for the page to swap in without reloading
$cardKey = preg_match('/^[0-9a-f]{20}$/', $_GET['c'] ?? '') ? $_GET['c'] : '';
$like = function ($s) { return '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $s) . '%'; };
// the key is supplier + card number + whether it is a driver card, so Truck and Vehicle (the same thing, renamed in the views) give the same key and an open list keeps working
$hash = function (array $r) { return substr(sha1(trim((string)$r['Supplier']) . '|' . (stripos((string)$r['CardKind'], 'driver') !== false ? 'D' : 'U') . '|' . trim((string)$r['CardNumber'])), 0, 20); };
$mask = function ($n) { return h(trim((string)$n)); };
$maskT = function ($n) { return trim((string)$n); };
$dt = function ($v) { $t = ft_ts($v); if (!$t) return ''; return date(date('Y', $t) === date('Y') ? 'D, M j' : 'M j, Y', $t); };
$norm = function ($v) { return strtolower(ltrim(trim((string)$v), '0')); };
// names some feeds send in capitals: DAN JACKSON (Cooney Transit) -> Dan Jackson (Cooney Transit). Mixed-case words are left alone
$nm = function ($v) { return preg_replace_callback("/\b[A-Z][A-Z]+\b/", function ($m) { return ucfirst(strtolower($m[0])); }, trim((string)$v)); };
// the 90-day trucks or drivers without the last one, which has its own column
$others = function ($list, $last) { $l = strtolower(trim((string)$last)); $o = []; foreach (explode(',', (string)$list) as $x) { $x = trim($x); if ($x !== '' && $x !== '?' && strtolower($x) !== $l) $o[strtolower($x)] = $x; } return $o ? implode(', ', $o) : null; };
$self = BASE_URL . '/fuel/cards/';

$isTransit = []; $inOther = 0;
$err = ''; $rows = []; $pick = ['Supplier' => [], 'CardKind' => [], 'CardListStatus' => []]; $card = null; $totalN = 0; $cardMissing = false;
$U = $K = $H = $T = $D = []; $kErr = $hErr = $tErr = ''; $hasH = false;
try {
    if (!$frag) {
    $st = $pdo->query("SELECT DISTINCT Supplier, CardKind, CardListStatus FROM dbo.vFuelCardUsage");
    foreach ($st->fetchAll() as $r) foreach ($pick as $k => $_) { $v = trim((string)($r[$k] ?? '')); if ($v !== '') $pick[$k][$v] = $v; }
    $pick['CardListStatus']['Active'] = 'Active'; $pick['CardListStatus']['Inactive'] = 'Inactive';
    foreach ($pick as $k => $_) ksort($pick[$k]);
    $w = '1 = 1'; $p = [];
    if ($supSel !== '') { $w .= " AND Supplier = :sup"; $p[':sup'] = $supSel; }
    if ($kindSel !== '') { $w .= " AND CardKind = :kind"; $p[':kind'] = $kindSel; }
    if ($stSel !== '') { $w .= " AND COALESCE(NULLIF(LTRIM(RTRIM(CAST(CardListStatus AS varchar(40)))), ''), CASE WHEN Purchases90d > 0 THEN 'Active' ELSE 'Inactive' END) = :st"; $p[':st'] = $stSel; }   // the card list's status when it has one, otherwise used in the last 90 days
    if ($act) $w .= " AND Purchases90d > 0";
    if ($qSel !== '') {
        $w .= " AND (LastTruck LIKE :q1 OR Trucks90d LIKE :q2 OR LastDriver LIKE :q3 OR Drivers90d LIKE :q4 OR CAST(CardNumber AS varchar(40)) LIKE :q5)";
        foreach ([1, 2, 3, 4, 5] as $i) $p[':q' . $i] = $like($qSel);
    }
    // Cooney Transit is another company that fuels at our yard: a yard fob is theirs when more than half its fills are by a driver the pump system has down as "(Cooney Transit)"
    $st = $pdo->query("SELECT CardKind, CardNumber FROM dbo.vFuelCardUnit WHERE Supplier = 'Yard' GROUP BY CardKind, CardNumber HAVING 2 * SUM(CASE WHEN DriverName LIKE '%Cooney Transit%' THEN Purchases ELSE 0 END) > SUM(Purchases)");
    foreach ($st->fetchAll() as $r) $isTransit[trim((string)$r['CardKind']) . '|' . trim((string)$r['CardNumber'])] = true;
    if ($coSel !== 'all') {
        $in = []; $tp = []; foreach (array_keys($isTransit) as $i => $key) { $in[] = ':t' . $i; $tp[':t' . $i] = $key; }
        $mine = $in ? "(Supplier = 'Yard' AND CardKind + '|' + CardNumber IN (" . implode(', ', $in) . "))" : '(1 = 0)';
        $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.vFuelCardUsage WHERE $w AND " . ($coSel === 'transit' ? 'NOT ' : '') . $mine); $st->execute($p + $tp); $inOther = (int)$st->fetchColumn();
        $w .= ' AND ' . ($coSel === 'transit' ? '' : 'NOT ') . $mine; $p += $tp;
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.vFuelCardUsage WHERE $w"); $st->execute($p); $totalN = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT TOP ($CAP) * FROM dbo.vFuelCardUsage WHERE $w ORDER BY LastUsed DESC, Supplier, CardNumber"); $st->execute($p); $rows = $st->fetchAll();
    }
    if ($cardKey !== '') {
        foreach ($rows as $r) if ($hash($r) === $cardKey) { $card = $r; break; }
        if (!$card) { $st = $pdo->query("SELECT * FROM dbo.vFuelCardUsage"); foreach ($st->fetchAll() as $r) if ($hash($r) === $cardKey) { $card = $r; break; } }   // a card the filters hide is still shown
        if (!$card) $cardMissing = true;
        else {
            $s = trim((string)$card['Supplier']); $k = trim((string)$card['CardKind']); $n = trim((string)$card['CardNumber']);
            $st = $pdo->prepare("SELECT * FROM dbo.vFuelCardUnit WHERE Supplier = :s AND CardKind = :k AND CardNumber = :n ORDER BY LastUsed DESC"); $st->execute([':s' => $s, ':k' => $k, ':n' => $n]); $U = $st->fetchAll();
            try { $st = $pdo->prepare("SELECT * FROM dbo.vFuelCardCheck WHERE CardNumber = :n"); $st->execute([':n' => $n]); $K = $st->fetchAll(); } catch (Throwable $e) { $kErr = 'The card checks could not be read: ' . safe_err($e); }
            if (in_array(trim($s), ['Ultramar', 'PetroPass'], true)) { try { $pp = trim($s) === 'PetroPass'; $st = $pdo->prepare("SELECT AuthDateTime, ErrorCode AS Reason, " . ($pp ? 'AmountAsked' : 'VehicleKeyed AS UnitKeyed') . ", Location FROM dbo.vFuelCardAuthorization WHERE Supplier = :s AND CardNumber = :n AND Status = 'Denied' ORDER BY AuthDateTime DESC"); $st->execute([':s' => trim($s), ':n' => $pp ? substr('0000' . trim($n), -4) : $n]);   /* PetroPass's report has the last 4 digits */ $D = $st->fetchAll(); } catch (Throwable $e) { safe_err($e); } }   // swipes the supplier refused
            $hasH = stripos($s, 'esso') !== false || stripos($s, 'ultramar') !== false;   // suppliers with a weekly card list
            if ($hasH) { try { $st = $pdo->prepare("SELECT TOP 500 * FROM dbo.FuelCardHistory WHERE CardNumber = :n"); $st->execute([':n' => $n]); $H = $st->fetchAll(); } catch (Throwable $e) { $hErr = 'The card history could not be read: ' . safe_err($e); } }
            try {
                if (stripos($s, 'yard') !== false) { $col = stripos($k, 'driver') !== false ? 'DriverCard' : 'VehicleCard'; $tw = "Source = 'YardPump' AND $col = :n"; }
                else $tw = "Source = :s AND CardNumber = :n";
                $st = $pdo->prepare("SELECT TOP ($CAP) * FROM dbo.vFuelTransaction WHERE $tw ORDER BY TransDate DESC, TransDateTime DESC");
                $st->execute(strpos($tw, ':s') !== false ? [':s' => $s, ':n' => $n] : [':n' => $n]); $T = $st->fetchAll();
            } catch (Throwable $e) { $tErr = 'The purchases could not be read: ' . safe_err($e); }
        }
    }
} catch (Throwable $e) { $err = 'The fuel cards could not be read: ' . safe_err($e); }

$flagOf = function (array $r) use ($norm) {   // what is worth a second look; an Inactive Esso card is not one (they flip with the 30-day auto-disable)
    $f = [];
    $tl = array_filter(array_map('trim', explode(',', (string)($r['Trucks90d'] ?? ''))), 'strlen');
    if (count($tl) > 1) $f[] = '2+ trucks';
    $lt = $norm($r['LastTruck'] ?? '');
    foreach (['CardListTruck', 'AssignedTruck'] as $c) { $v = $norm($r[$c] ?? ''); if ($v !== '' && $lt !== '' && $v !== $lt) { $f[] = 'Not on ' . ($c === 'AssignedTruck' ? 'assigned' : 'listed') . ' truck'; break; } }
    return $f;
};
$cardCols = '/^(CardNumber|Card|CardNo|VehicleCard|DriverCard|PetroPassCard)$/i';
$maskCell = function ($k, $v) use ($mask, $cardCols) { return preg_match($cardCols, (string)$k) && $v !== null && $v !== '' ? $mask($v) : null; };

$q = ['co' => $coSel, 'sup' => $supSel, 'kind' => $kindSel, 'st' => $stSel, 'q' => $qSel, 'act' => $act ? '1' : ''];
$qs = http_build_query(array_filter($q, 'strlen'));
$tbl = function (array $rows, array $extraHide = [], array $head = []) use ($maskCell, $nm) {
    return ft_table($rows, ['hide' => array_merge(['MonthStart', 'MatchedToID', 'MatchedSource', 'ProductName', 'PricingFile', 'Counted'], $extraHide), 'head' => $head, 'cellHtml' => function ($k, $v, $r) use ($maskCell, $nm) { if (in_array($k, ['DriverName', 'CardDriverName'], true)) return h($nm($v)); return preg_match('/status$/i', (string)$k) ? h((string)$v) : $maskCell($k, $v); }]);
};
// Always four tiles: the card list, then (under it) Trucks and drivers, Card checks and history, and Purchases for the selected card.
$cardCo = ''; $infoHtml = ''; $sub = '';
if ($card) {
    foreach (array_keys($card) as $__k) if (preg_match('/^(company|companyname|company_name|account|accountname|account_name|accountholder|customer|customername|entity|legalentity)$/i', $__k)) { $cardCo = trim((string)$card[$__k]); break; }
    $sub = ' <span class="dim" style="font-weight:400">' . h(trim((string)$card['Supplier']) . ' ' . $maskT($card['CardNumber'])) . '</span>';
    $fl = $flagOf($card);
    $bits = [['Card', trim((string)$card['Supplier']) . ' ' . $maskT($card['CardNumber']) . ' (' . trim((string)$card['CardKind']) . ')']];
    if ($cardCo !== '') $bits[] = ['Company', $cardCo];
    $bits[] = ['Last used', $dt($card['LastUsed'] ?? null) ?: '-']; $bits[] = ['Last truck', trim((string)($card['LastTruck'] ?? '')) ?: '-']; $bits[] = ['Last driver', $nm($card['LastDriver'] ?? '') ?: '-'];
    $bits[] = ['Purchases', number_format((int)($card['Purchases'] ?? 0))]; $bits[] = ['Litres', number_format((float)($card['Litres'] ?? 0))];
    $infoHtml = '<div class="fc-info">';
    foreach ($bits as $b) $infoHtml .= '<span><span class="dim">' . h($b[0]) . '</span> <b>' . h($b[1]) . '</b></span>';
    if ($fl) $infoHtml .= '<span class="fc-flag">' . h(implode(', ', $fl)) . '</span>';
    $infoHtml .= '<a class="rc-back fc-clear" style="margin-left:auto" href="' . h($self . ($qs !== '' ? '?' . $qs : '')) . '">Clear</a></div>';
}
$none = function ($msg) { return '<div class="ft-empty">' . h($msg) . '</div>'; };
$pickMsg = $cardMissing ? 'That card was not found. The card list may have changed since this page opened: reload the page.' : 'Click a card in the list above.';
$u = !$card ? $none($pickMsg) : $infoHtml . ($U ? $tbl($U, ['Supplier', 'CardKind', 'CardNumber'], ['Purchases90d' => 'Purch. 90d', 'Litres90d' => 'Litres 90d']) : $none('No truck or driver has used this card.'));
if (!$card) $k = $none($pickMsg);
else {
    $k = '<div class="fc-h">Checks</div>' . ($kErr !== '' ? '<div class="ft-note">' . h($kErr) . '</div>' : ($K ? $tbl($K) : $none('Nothing flagged for this card.')));
    if ($D) $k .= '<div class="fc-h">Declined at the pump</div>' . $tbl($D);
    if ($hasH) $k .= '<div class="fc-h">Card list history (' . h(trim((string)$card['Supplier'])) . ')</div>' . ($hErr !== '' ? '<div class="ft-note">' . h($hErr) . '</div>' : ($H ? $tbl($H) : $none('No history for this card.')));
}
if (!$card) $pb = $none($pickMsg);
elseif ($tErr !== '') $pb = '<div class="ft-note">' . h($tErr) . '</div>';
else {
    $pb = count($T) >= $CAP ? '<div class="ft-note">Showing the latest ' . number_format($CAP) . ' purchases.</div>' : '';
    $emptyCols = []; if ($T) foreach (array_keys($T[0]) as $__k) { $__e = true; foreach ($T as $__r) { if (($__r[$__k] ?? null) !== null && trim((string)$__r[$__k]) !== '') { $__e = false; break; } } if ($__e) $emptyCols[] = $__k; }
    $short = []; if ($T) foreach (array_keys($T[0]) as $__k) {   // shorter column titles, so more columns fit in this tile
        $__h = ft_head($__k); $__n = preg_replace(['/^Fuel Transaction ID$/', '/^Vehicle Number$/', '/^Driver Name$/', '/^Match Status$/', '/^Source$/', '/^Direction$/', '/^Card Number$/', '/^Location Name$/', '/^Price Per (Litre|L)$/i', '/^Unit Price$/', '/^Odometer$/', '/^Transaction/'], ['ID', 'Unit', 'Driver', 'Match', 'Src', 'Dir', 'Card', 'Location', '$/L', '$/L', 'Odo', 'Txn'], $__h);
        if ($__n !== $__h) $short[$__k] = $__n; }
    $pb .= $T ? $tbl($T, array_merge($emptyCols, ['TransDate']), $short) : $none('No purchases on this card.');
}
$tiles = [['fcSecU', 'Trucks and drivers', $u, 1], ['fcSecK', 'Card checks and history', $k, 1], ['fcSecT', 'Purchases', $pb, 2]];
$cols = 4;
$detailHtml = '';
foreach ($tiles as $t) $detailHtml .= '<div class="yc-sec"' . ($t[3] > 1 ? ' style="grid-column:span ' . $t[3] . '"' : '') . ' id="' . $t[0] . '"><div class="yc-bar">' . h($t[1]) . '</div><div class="ft-body">' . $t[2] . '</div></div>';
$rowsDef = 'minmax(0,1fr) minmax(0,1fr)';
if ($frag) { echo $err === '' ? '<div id="fcFrag" data-c="' . $cols . '" data-rows="' . h($rowsDef) . '">' . $detailHtml . '</div>' : ''; exit; }
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Fuel Cards';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-cards');
fuel_shell_loading();
$ctl = '<form method="get" id="fcForm" class="dbx-ctl">' . ($cardKey !== '' ? '<input type="hidden" name="c" value="' . h($cardKey) . '">' : '') . ui_select('co', ['' => 'Cooney Transport', 'transit' => 'Cooney Transit', 'all' => 'Both companies'], $coSel) . ui_select('sup', ['' => 'All suppliers'] + $pick['Supplier'], $supSel) . ui_select('kind', ['' => 'All card types'] + $pick['CardKind'], $kindSel) . ui_select('st', ['' => 'Active and inactive'] + $pick['CardListStatus'], $stSel)
     . '<input type="text" name="q" class="ftTxt" placeholder="Truck, driver or card number" value="' . h($qSel) . '" style="height:26px;box-sizing:border-box;font:inherit;font-size:12px;padding:2px 6px;border:1px solid #c9d1de;border-radius:6px;width:170px;max-width:170px">'
     . '<label style="font-size:12px"><input type="checkbox" name="act" value="1"' . ($act ? ' checked' : '') . '> Used in the last 90 days</label></form>';
fuel_shell_loaded();
fuel_shell_head('Fuel Cards', $ctl);
echo '<script>(function () { var f = document.getElementById("fcForm"); if (!f) return; Array.prototype.forEach.call(f.querySelectorAll("select, input[type=checkbox]"), function (i) { i.addEventListener("change", function () { f.submit(); }); });
  var q = f.querySelector("input.ftTxt"); if (q) q.addEventListener("keydown", function (e) { if (e.key === "Enter") f.submit(); }); })();</script>';
?>
<style>
  .dbx-head .dbx-ctl{align-items:center;}
  .dbx-head .dbx-ctl select, .dbx-head .dbx-ctl input[type=date]{height:26px !important; box-sizing:border-box !important; line-height:1.1 !important;}
  .dbx-head .dbx-ctl{flex-wrap:nowrap; gap:5px; min-width:0;} .dbx-head .dbx-ctl > *{min-width:0; flex:0 1 auto; max-width:112px; font-size:12px !important;} .dbx-head .dbx-ctl > input[type=date]{max-width:118px;} .dbx-head .dbx-ctl > .dim{flex:none;} .dbx-head .dbx-ctl > select[name=co]{flex:none; width:auto; max-width:none;} .dbx-head .dbx-ctl .month-select, .dbx-head .dbx-ctl select{padding:2px 4px !important;}
  .yc-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; margin:0 !important; min-height:0; overflow:hidden;}
  .yc-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:26px; flex:none; user-select:none;} .yc-bar label{font-weight:400; font-size:12px;} .yc-bar input.ftTxt{height:26px; box-sizing:border-box; font:inherit; font-size:12px; padding:2px 6px; border:1px solid #c9d1de; border-radius:6px; width:110px;}
  .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
  .ft-body{flex:1 1 0; min-height:0; overflow:auto;} .ft-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin:0 0 6px;} .ft-empty{color:#5b6472; padding:12px 4px;}
  .ft-tw{overflow:visible; background:#fff;} .ft-t{border-collapse:collapse; width:100%; font-size:12.5px;} .ft-t td,.ft-t th{padding:4px 8px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;}
  .ft-t th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer; user-select:none; z-index:1;} .ft-t th.asc::after{content:' \25B2'; font-size:8px;} .ft-t th.desc::after{content:' \25BC'; font-size:8px;}
  .ft-t .n{text-align:right;} .ft-t tr.dup td{color:#8a8f98; font-style:italic;} .ft-t .bad{color:#b23a2e; font-weight:700;} .ft-t .ok{color:#2c6e46;} .ft-t .amber{color:#b07a00; font-weight:700;}
  .yc-flow.yc-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);} .yc-flow.yc-focus > .yc-sec:not(.yc-xl){display:none !important;} .yc-flow.yc-focus > .yc-xl{grid-row:1 !important; grid-column:1 !important;}
  .yc-flow{display:grid; gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;} .yc-flow > .fc-wide{grid-column:1 / -1;} #fcFlow:not(.yc-focus){grid-template-columns:repeat(var(--c,1),minmax(0,1fr)); grid-template-rows:var(--rows,minmax(0,1fr));}
  #fcStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #fcStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #fcStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #fcStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
  @media (max-width:1500px){ #fcStats{grid-template-columns:repeat(auto-fit,minmax(110px,1fr)) !important;} #fcStats .stat .v{font-size:20px !important;} }
  #fcStats .stat .v.amber{color:#b07a00;}
  .ft-t tr.pick{cursor:pointer;} .ft-t tr.pick:hover td{background:#eef4fc;} .ft-t tr.flag td{background:#fff8e6;} .ft-t tr.flag:hover td{background:#fdf0cf;} .ft-t tr.sel td, .ft-t tr.sel:hover td{background:#dbe8fa;}
  .fc-info{display:flex; flex-wrap:wrap; align-items:center; gap:2px 14px; font-size:12.5px; margin:0 0 6px;} .fc-h{font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; margin:6px 0 2px;} .fc-sel{display:flex; flex-wrap:wrap; align-items:center; gap:4px 16px; background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:5px 12px; font-size:12.5px;} .fc-sel b{font-weight:700;} .yc-flow.yc-focus > .fc-sel, .yc-flow.yc-focus > #fcSecList:not(.yc-xl){display:none !important;}
  /* the card list: each column as wide as what is in it, the last one takes the rest */
  #fcSecList .ft-t th, #fcSecList .ft-t td{width:1%; padding:4px 7px;} #fcSecList .ft-t th:last-child, #fcSecList .ft-t td:last-child{width:auto;} #fcSecList .ft-t .n{font-variant-numeric:tabular-nums;}
  .fc-lst{display:inline-block; max-width:150px; overflow:hidden; text-overflow:ellipsis; vertical-align:bottom;} .fc-flag{color:#b07a00; font-weight:700;}
  .rc-back{font-size:12px; color:var(--accent,#2b5d8a); text-decoration:none; font-weight:600;} .rc-back:hover{text-decoration:underline;}
</style>
<?php
if ($err !== '') { echo '<div class="fx-card" style="padding:12px"><div class="ft-note">' . h($err) . '</div></div>'; fuel_shell_end(); require __DIR__ . '/../../includes/footer.php'; return; }

$nFlag = 0; $n90 = 0; $L90 = 0.0; $show = [];
foreach ($rows as $r) {
    $fl = $flagOf($r); if ($fl) $nFlag++;
    if ((int)($r['Purchases90d'] ?? 0) > 0) $n90++; $L90 += (float)($r['Litres90d'] ?? 0);
    $show[] = ['_key' => $hash($r), '_flag' => $fl, 'Supplier' => $r['Supplier'], 'CardKind' => $r['CardKind'], 'Card' => $r['CardNumber'], 'Company' => $coSel !== 'all' ? null : (isset($isTransit[trim((string)$r['CardKind']) . '|' . trim((string)$r['CardNumber'])]) && trim((string)$r['Supplier']) === 'Yard' ? 'Transit' : 'Transport'), 'Flag' => $fl ? implode(', ', $fl) : null, 'ListStatus' => ($ls = trim((string)($r['CardListStatus'] ?? ''))) !== '' ? $ls : ((int)($r['Purchases90d'] ?? 0) > 0 ? 'Active' : 'Inactive'), '_src' => trim((string)($r['CardListStatus'] ?? '')) !== '' ? 'From the ' . (trim((string)$r['Supplier']) === 'PetroPass' ? 'Petro-Canada driver' : trim((string)$r['Supplier']) . ' card') . ' list' : 'Used in the last 90 days' . ((int)($r['Purchases90d'] ?? 0) > 0 ? '' : ': no, so inactive'), 'LastUsedDate' => $r['LastUsed'] ?? null,
        'LastTruck' => $r['LastTruck'] ?? null, 'LastDriver' => $r['LastDriver'] ?? null, 'Purchases' => $r['Purchases'] ?? null, 'Litres' => $r['Litres'] ?? null, 'Purchases90d' => $r['Purchases90d'] ?? null, 'Litres90d' => $r['Litres90d'] ?? null,
        'Trucks90d' => $others($r['Trucks90d'] ?? '', $r['LastTruck'] ?? ''), 'Drivers90d' => $others($r['Drivers90d'] ?? '', $r['LastDriver'] ?? ''), 'CardListDriver' => $r['CardListDriver'] ?? null,
        'AssignedTruck' => implode(', ', array_filter([trim((string)($r['CardListTruck'] ?? '')) !== '' ? trim((string)$r['CardListTruck']) . ' (List)' : '',
            trim((string)($r['AssignedTruck'] ?? '')) !== '' ? trim((string)$r['AssignedTruck']) . (trim((string)($r['AssignedHow'] ?? '')) !== '' ? ' (' . trim((string)$r['AssignedHow']) . ')' : '') : ''])) ?: null];
}
$bar = [['Cards listed', number_format($totalN)], ['Used in 90 days', number_format($n90)], ['Litres, 90 days', number_format($L90)], ['To look at', number_format($nFlag), $nFlag ? 'amber' : '']];
echo '<div class="stat-bar" id="fcStats" style="--n:' . count($bar) . '">'; foreach ($bar as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' ' . $x[2] : '') . '">' . h($x[1]) . '</span></div>'; echo '</div>';
fuel_shell_fit_now();
$empty = []; if ($show) foreach (['Company', 'ListStatus', 'CardListDriver', 'AssignedTruck', 'LastDriver', 'Trucks90d', 'Drivers90d'] as $c) { $e = true; foreach ($show as $r) if (($r[$c] ?? null) !== null && trim((string)$r[$c]) !== '') { $e = false; break; } if ($e) $empty[] = $c; }

echo '<div class="yc-flow" id="fcFlow" style="--c:' . $cols . '; --rows:' . h($rowsDef) . '">';
echo '<div class="yc-sec fc-wide" id="fcSecList"><div class="yc-bar">Cards <span class="dim" style="font-weight:400;font-size:12px">Newest use first. Amber rows: more than one truck in 90 days, or the truck differs from the card list or assignment. Click a card to see its detail below.</span></div><div class="ft-body">';
if ($totalN > $CAP) echo '<div class="ft-note">Showing the latest ' . number_format($CAP) . ' of ' . number_format($totalN) . ' cards. Pick a supplier or search to see the rest.</div>';
if (!$show && $inOther) echo '<div class="ft-note">Nothing here for Cooney ' . ($coSel === 'transit' ? 'Transit' : 'Transport') . ', but ' . number_format($inOther) . ' card' . ($inOther === 1 ? '' : 's') . ' for Cooney ' . ($coSel === 'transit' ? 'Transport' : 'Transit') . '. Pick Both companies at the top.</div>';
echo ft_table($show, ['text' => ['LastTruck', 'Trucks90d', 'CardListDriver', 'AssignedTruck'], 'dec' => ['Purchases' => 0, 'Purchases90d' => 0, 'Litres' => 2, 'Litres90d' => 2], 'hide' => array_merge(['_key', '_flag', '_src'], $empty), 'head' => ['LastUsedDate' => 'Last used', 'ListStatus' => 'Status', 'CardKind' => 'Type', 'Purchases90d' => 'Purch. 90d', 'Litres90d' => 'Litres 90d', 'Trucks90d' => 'Other trucks', 'Drivers90d' => 'Other drivers', 'CardListDriver' => 'List driver', 'AssignedTruck' => 'Assigned truck', 'LastTruck' => 'Last truck', 'LastDriver' => 'Last driver'],
    'rowClass' => function ($r) use ($cardKey) { return trim(($r['_flag'] ? 'flag ' : '') . ($cardKey !== '' && $r['_key'] === $cardKey ? 'sel' : '')); },
    'link' => function ($r) use ($self, $qs) { return $self . '?c=' . $r['_key'] . ($qs !== '' ? '&' . $qs : ''); },
    'cellHtml' => function ($k, $v, $r) use ($mask, $nm) {
        if (in_array($k, ['LastDriver', 'Drivers90d', 'CardListDriver'], true)) $v = $nm($v);
        if ($k === 'Card') return $mask($v);
        if ($k === 'ListStatus') return '<span title="' . h($r['_src']) . '">' . h((string)$v) . '</span>';
        if (in_array($k, ['Company', 'LastTruck', 'AssignedTruck'], true)) return h((string)$v);   // truck numbers and statuses are text: no thousands commas, and an Inactive Esso card is not shown as a problem
        if ($k === 'Flag') return $v !== null ? '<span class="fc-flag">' . h((string)$v) . '</span>' : '';
        if (in_array($k, ['LastDriver', 'Trucks90d', 'Drivers90d', 'CardListDriver'], true) && $v !== null && $v !== '') return '<span class="fc-lst" title="' . h((string)$v) . '">' . h((string)$v) . '</span>';
        return null; }]);
echo '</div></div>';
echo $detailHtml;
echo '</div>';
fuel_shell_end();
echo ft_js();
echo '<script>(function () {
  var flow = document.getElementById("fcFlow"), list = document.getElementById("fcSecList"); if (!flow) return;
  function addExpand(sec) { var bar = sec.querySelector(".yc-bar"); if (!bar || bar.querySelector(".fs-xb")) return; var bt = document.createElement("button"); bt.type = "button"; bt.className = "fs-xb"; bt.textContent = "Expand";
    bt.addEventListener("click", function () { var on = !sec.classList.contains("yc-xl"), secs = flow.querySelectorAll(".yc-sec"); Array.prototype.forEach.call(secs, function (o) { o.classList.remove("yc-xl"); var b = o.querySelector(".fs-xb"); if (b) b.textContent = "Expand"; });
      if (on) { sec.classList.add("yc-xl"); bt.textContent = "Collapse"; } flow.classList.toggle("yc-focus", on); }); bar.appendChild(bt); }
  Array.prototype.forEach.call(flow.querySelectorAll(".yc-sec"), addExpand);
  function busy(on) { var pl = document.getElementById("fxLoad"); if (pl) pl.classList.toggle("on", on); document.body.classList.toggle("fx-busy", on); }   // the same Loading data pill the page shows when it opens
  function show(fragUrl, url, then) {
    busy(true); fetch(fragUrl, {credentials: "same-origin"}).then(function (r) { return r.text(); }).then(function (t) {
      busy(false); var d = document.createElement("div"); d.innerHTML = t; var f = d.querySelector("#fcFrag"); if (!f) { location.href = url; return; }
      Array.prototype.slice.call(flow.children).forEach(function (c) { if (c !== list) flow.removeChild(c); }); flow.classList.remove("yc-focus"); list.classList.remove("yc-xl"); var lb = list.querySelector(".fs-xb"); if (lb) lb.textContent = "Expand";
      if (window.ftInit) window.ftInit(f); Array.prototype.slice.call(f.children).forEach(function (k) { flow.appendChild(k); if (k.classList.contains("yc-sec")) addExpand(k); });
      if (history.replaceState) history.replaceState(null, "", url); if (then) then();
    }).catch(function () { busy(false); location.href = url; });
  }
  function mark(tr) { Array.prototype.forEach.call(list.querySelectorAll("tr.sel"), function (r) { r.classList.remove("sel"); }); if (tr) tr.classList.add("sel"); }
  // a click on a card swaps its detail into the three tiles under the list; the list keeps its place and nothing reloads
  list.addEventListener("click", function (e) {
    var tr = e.target.closest ? e.target.closest("tr[data-href]") : null; if (!tr || e.target.closest("a,button,input")) return;
    e.preventDefault(); e.stopPropagation(); var url = tr.getAttribute("data-href"); mark(tr); show(url + (url.indexOf("?") > -1 ? "&" : "?") + "frag=1", url);
  }, true);
  flow.addEventListener("click", function (e) { var a = e.target.closest ? e.target.closest("a.fc-clear") : null; if (!a) return; e.preventDefault(); var url = a.getAttribute("href"); mark(null); show(url + (url.indexOf("?") > -1 ? "&" : "?") + "frag=1", url); });
  var sel = flow.querySelector("tr.sel"); if (sel && sel.scrollIntoView) sel.scrollIntoView({block: "nearest"}); })();</script>';
require __DIR__ . '/../../includes/footer.php';
