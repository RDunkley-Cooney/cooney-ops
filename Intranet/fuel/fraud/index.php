<?php
$pageTitle = 'Fraud Charges';
/**
 * Fuel Reporting > Fraud Charges: mark fuel charges as fraud so they drop out of all reporting, and unmark them again.
 * Top tile: find charges in dbo.vFuelTransaction (dates, source, card / truck / driver / document search) and tick the fraudulent ones.
 * Bottom tile: the charges already marked, read from dbo.FuelTransactionFraud (sql/276), which keeps its own copy of each charge, so a marked charge stays listed here
 * even though the fuel views leave it out. save.php writes the table through fuel_editor and also marks the duplicate rows of the same purchase.
 */
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/fuel-table.php';
require_once __DIR__ . '/../../includes/ui.php';
require_page_access('fuel-fraud');
$pdo = get_pdo();
ini_set('max_execution_time', 120); set_time_limit(120);
$CAP = 400;
[$from, $to, $rng, $mo, $qt] = ft_range('thismonth');
$srcSel = trim((string)($_GET['src'] ?? '')); $q = trim((string)($_GET['q'] ?? '')); $all = ($_GET['all'] ?? '') === '1';
if (strlen($srcSel) > 40) $srcSel = substr($srcSel, 0, 40); if (strlen($q) > 60) $q = substr($q, 0, 60);
$like = function ($s) { return '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $s) . '%'; };
$fd = function ($s) { $t = strtotime((string)$s); return $t ? date('D, M j', $t) . (date('Y', $t) !== date('Y') ? ', ' . date('Y', $t) : '') : ''; };
$n0 = function ($v) { return $v === null || $v === '' ? '' : number_format((float)$v); };
$m2 = function ($v) { return $v === null || $v === '' ? '' : number_format((float)$v, 2); };

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Fraud Charges';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-fraud');
fuel_shell_loading();
$matchBy = []; $err = ''; $noTable = false; $rows = []; $marked = []; $pickSrc = []; $linkedN = 0; $total = 0;
try {
    $noTable = !$pdo->query("SELECT OBJECT_ID('dbo.FuelTransactionFraud')")->fetchColumn();
    $where = "TransDate >= :a AND TransDate < DATEADD(day, 1, :b)"; $p = [':a' => $from, ':b' => $to];
    if (!$all) $where .= " AND Counted = 1";
    // a range of transaction IDs typed in the search (54655-54664): those rows, whatever the dates and whether or not they are the counted copy
    $idRange = null; if (preg_match('/^#?(\d{3,9})\s*(?:-|\x{2013}|\x{2014}|to)\s*#?(\d{3,9})$/iu', $q, $im) && (int)$im[2] >= (int)$im[1] && (int)$im[2] - (int)$im[1] <= 500) $idRange = [(int)$im[1], (int)$im[2]];
    if ($idRange) { $where = "FuelTransactionID >= :ida AND FuelTransactionID <= :idb"; $p = [':ida' => $idRange[0], ':idb' => $idRange[1]]; }
    if (!$noTable) $where .= " AND FuelTransactionID NOT IN (SELECT FuelTransactionID FROM dbo.FuelTransactionFraud)";
    $st = $pdo->prepare("SELECT DISTINCT Source FROM dbo.vFuelTransaction WHERE $where"); $st->execute($p); foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) if ($s !== null && $s !== '') $pickSrc[$s] = $s;
    if ($srcSel !== '') { $where .= " AND Source = :src"; $p[':src'] = $srcSel; }
    if (preg_match('/^card\s+([0-9.]{3,20})$/i', $q, $cm)) { $where .= " AND CardNumber LIKE :q1"; $p[':q1'] = '%' . $cm[1]; }   // "card 0170": only cards ending so (the Check charges link on Declined Fuel Cards)
    elseif ($q !== '' && !$idRange) { $idOne = preg_match('/^#?(\d{4,9})$/', $q, $io) ? (int)$io[1] : 0; $where .= " AND (CardNumber LIKE :q1 OR VehicleNumber LIKE :q2 OR DriverName LIKE :q3 OR DocumentNo LIKE :q4 OR Location LIKE :q6 OR City LIKE :q7" . ($idOne ? ' OR FuelTransactionID = :q5' : '') . ")"; foreach (['q1', 'q2', 'q3', 'q4', 'q6', 'q7'] as $k) $p[':' . $k] = $like($q); if ($idOne) $p[':q5'] = $idOne; }
    $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.vFuelTransaction WHERE $where"); $st->execute($p); $total = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT TOP ($CAP) FuelTransactionID, Source, Counted, CONVERT(varchar(10), TransDate, 120) AS TransDate, CONVERT(varchar(19), TransDateTime, 120) AS TransDateTime, CardNumber, VehicleNumber, DriverName, DocumentNo, Account, ProductType, Litres, Amount, Site, Location, City, Province
        FROM dbo.vFuelTransaction WHERE $where ORDER BY TransDate DESC, TransDateTime DESC"); $st->execute($p); $rows = $st->fetchAll();
    if (!$noTable) {
        $marked = $pdo->query("SELECT FraudID, FuelTransactionID, Source, CONVERT(varchar(10), TransDate, 120) AS TransDate, CONVERT(varchar(19), TransDateTime, 120) AS TransDateTime, CardNumber, VehicleNumber, DriverName, DocumentNo, ProductType, Litres, Amount, Reason, MarkedBy, CONVERT(varchar(19), MarkedAt, 120) AS MarkedAt FROM dbo.FuelTransactionFraud WHERE LinkedToID IS NULL ORDER BY MarkedAt DESC, FraudID DESC")->fetchAll();
        $linkedN = (int)$pdo->query("SELECT COUNT(*) FROM dbo.FuelTransactionFraud WHERE LinkedToID IS NOT NULL")->fetchColumn();
        try {   // does each marked charge still match a row in the current fuel data? (the Data side's view; blank until its scripts have run)
            foreach ($pdo->query("SELECT * FROM dbo.vFuelTransactionFraudMatch")->fetchAll() as $mr) {
                $kf = ft_ci($mr, 'FraudID'); $kt = ft_ci($mr, 'FuelTransactionID'); $kb = ft_ci($mr, 'MatchedBy'); $kc = ft_ci($mr, 'CurrentID');
                $key = $kf !== null ? 'F' . $mr[$kf] : ($kt !== null ? 'T' . $mr[$kt] : null); if ($key !== null && $kb !== null) $matchBy[$key] = [(string)$mr[$kb], $kc !== null ? $mr[$kc] : null];
            }
        } catch (Throwable $em) { $matchBy = []; }
    }
} catch (Throwable $e) { $err = 'The fuel charges could not be read: ' . safe_err($e); }

// where the fuel was bought: the supplier's station (address, city), or our yard
$station = function (array $r) {
    $loc = trim((string)$r['Location']); $city = trim((string)$r['City']); $prov = trim((string)$r['Province']); $site = trim((string)$r['Site']);
    if ($loc === '' && $city === '') return $site !== '' ? $site . ' yard' : '';
    if ($city !== '' && stripos($loc, $city) === false) $loc .= ($loc !== '' ? ', ' : '') . $city;
    return $loc . ($prov !== '' && !preg_match('/[ ,]' . preg_quote($prov, '/') . '$/i', $loc) ? ', ' . $prov : '');
};
// one card in the list: how it is normally used, and days since its visit before. A visit is the charges of one card at one station on one day (diesel and DEF are often two)
$pat = null; $gap = []; $rare = [];
$byCard = []; foreach (array_reverse($rows) as $r) if ((int)$r['Counted'] === 1 && trim((string)$r['CardNumber']) !== '') $byCard[trim((string)$r['Source']) . '|' . trim((string)$r['CardNumber'])][] = $r;
foreach ($byCard as $list) { $prev = null; $cur = null; foreach ($list as $r) { $d = (string)$r['TransDate']; if ($d !== $cur) { $prev = $cur; $cur = $d; } if ($prev !== null) $gap[$r['FuelTransactionID']] = (int)round((strtotime($cur) - strtotime($prev)) / 86400); } }
if (count($byCard) === 1) {
    $list = reset($byCard); $vis = $at = $trk = $mins = [];
    foreach ($list as $r) { $s = $station($r) ?: 'Station not given'; $vis[$s . '|' . $r['TransDate']] = $s; $v = trim((string)$r['VehicleNumber']); if ($v !== '') $trk[$v] = $v; $t = strtotime((string)$r['TransDateTime']); if ($t) $mins[] = (int)date('G', $t) * 60 + (int)date('i', $t); }
    foreach ($vis as $s) $at[$s] = ($at[$s] ?? 0) + 1;
    arsort($at);
    if (count($vis) >= 5) foreach ($at as $s => $n) if ($n === 1 && $s !== 'Station not given') $rare[$s] = 1;   // stands out only when the card has a habit to compare with
    $clock = function ($m) { return date('g:i A', mktime(intdiv($m, 60), $m % 60)); };
    $pat = ['card' => trim((string)$list[0]['Source']) . ' ' . trim((string)$list[0]['CardNumber']), 'visits' => count($vis), 'at' => $at, 'trucks' => $trk, 'times' => $mins ? (min($mins) === max($mins) ? 'at ' . $clock(min($mins)) : 'between ' . $clock(min($mins)) . ' and ' . $clock(max($mins))) : ''];
}

$pOpt = ''; foreach (ft_presets() as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$ctl = '<form method="get" id="fzForm" class="dbx-ctl"><select name="r" class="month-select">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'">'
     . ui_select('src', ['' => 'All sources'] + $pickSrc, $srcSel)
     . '<input type="text" class="ftTxt" name="q" placeholder="Card, truck, driver, station, document or ID (54655-54664)" value="' . h($q) . '" style="width:300px">'
     . '<label><input type="checkbox" name="all" value="1"' . ($all ? ' checked' : '') . '> Show uncounted duplicates</label></form>';
fuel_shell_loaded();
fuel_shell_head('Fraud Charges', $ctl);
$mL = 0.0; $mA = 0.0; $cards = []; foreach ($marked as $r) { $mL += (float)$r['Litres']; $mA += (float)$r['Amount']; if (trim((string)$r['CardNumber']) !== '') $cards[$r['CardNumber']] = 1; }
$last = $marked ? $marked[0]['MarkedAt'] : null;
$matchOf = function (array $r) use ($matchBy) { return $matchBy['F' . $r['FraudID']] ?? ($matchBy['T' . $r['FuelTransactionID']] ?? null); };
$notFound = 0; foreach ($marked as $r) { $mm = $matchOf($r); if ($mm && strcasecmp($mm[0], 'Not found') === 0) $notFound++; }
$bar = [['Marked as fraud', number_format(count($marked)), $marked ? 'flag' : ''], ['Litres', number_format($mL)], ['Amount', '$' . number_format($mA, 2)], ['Cards involved', number_format(count($cards))],
        ['Duplicate rows also hidden', number_format($linkedN)], ['Last marked', $last ? date('D, M j', strtotime($last)) : '-'], ['Not found in fuel data', number_format($notFound), $notFound ? 'flag' : ''], ['Found in these dates', number_format($total)]];
$sT = function (array $x) { return '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' ' . $x[2] : '') . '">' . h((string)$x[1]) . '</span></div>'; };
?>
<style>
#fzStats{display:grid !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #fzStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; min-width:0;}
@media (max-width:1200px){ #fzStats{grid-template-columns:repeat(auto-fit,minmax(130px,1fr)) !important;} }
.fz-flow{display:grid; grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1.25fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;}
.fz-flow > .fx-card{min-height:0; overflow:auto !important; display:flex; flex-direction:column; flex:none !important;} .fz-flow .table-fill{flex:1 1 0; min-height:0; max-height:none !important;}
.fz-flow > .fx-card:nth-child(1){border-top:3px solid #2e6db4;} .fz-flow > .fx-card:nth-child(2){border-top:3px solid #b23a2e;}
.fz-h{display:flex; align-items:center; gap:8px; font-size:13px; font-weight:700; color:var(--navy,#0e1a2e); margin:2px 0 4px;} .fz-h .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;}
.fz-flow.fz-focus > .fx-card:not(.fz-xl){display:none;} .fz-flow.fz-focus{grid-template-rows:minmax(0,1fr);}
.fz-t{border-collapse:collapse; font-size:12.5px;} .fz-t th,.fz-t td{padding:3px 8px; border-bottom:1px solid #e3dfd0; white-space:nowrap;} .fz-t th{position:sticky; top:0; background:#f7f5ee; text-align:left; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; z-index:1;} .fz-t .n{text-align:right;} .fz-t th.srt{cursor:pointer; user-select:none;} .fz-t th.srt:hover{text-decoration:underline;} .fz-t th[data-dir=asc]:after{content:" \25B2"; font-size:9px;} .fz-t th[data-dir=desc]:after{content:" \25BC"; font-size:9px;} .fz-t tr.dup td{color:#8a8f98; font-style:italic;}
.fz-act{display:flex; align-items:center; gap:8px; flex:none; margin:6px 0 0;} .fz-act input[type=text]{height:24px; width:300px; padding:0 8px; border:1px solid #c9c4b3; border-radius:4px; font:inherit;} .fz-btn{height:24px; padding:0 14px; border:0; border-radius:4px; background:#b23a2e; color:#fff; font-weight:700; cursor:pointer;} .fz-btn.alt{background:#e8e4d6; color:#1b2230;} .fz-btn:disabled{opacity:.5; cursor:default;} .fz-msg{font-size:12px;}
.fz-pat{flex:none; display:flex; flex-wrap:wrap; gap:4px 8px; align-items:center; font-size:12.5px; margin:0 0 5px;} .fz-pat .pl{border:1px solid var(--line,#e1e6ef); border-radius:999px; padding:0 9px; background:var(--panel,#fff);} .fz-pat .pl.one,.fz-t .one{color:#8a5a00; background:#fdf0d3;} .fz-pat .pl.one{border-color:#e8cf8f;}
</style>
<?php
if ($err !== '') { echo '<div class="fx-card" style="padding:12px">' . h($err) . '</div>'; fuel_shell_end(); require __DIR__ . '/../../includes/footer.php'; return; }
if ($noTable) { echo '<div class="fx-card" style="padding:12px">The fraud table is not set up yet. Run <b>sql/276_Create-FuelTransactionFraud.sql</b> in the DBA database, then reload this page.</div>'; fuel_shell_end(); require __DIR__ . '/../../includes/footer.php'; return; }
echo '<div class="stat-bar" id="fzStats" style="margin:0 !important; --n:' . count($bar) . '">'; foreach ($bar as $x) echo $sT($x); echo '</div>';
fuel_shell_fit_now();
?>
<div class="fz-flow" id="fzFlow">
<div class="fx-card" id="fzFind">
<div class="fz-h">Find fraudulent charges &mdash; <?= number_format($total) ?><?= !empty($idRange) ? ' with IDs ' . (int)$idRange[0] . ' to ' . (int)$idRange[1] . ' (dates ignored)' : '' ?><?= $total > $CAP ? ' (showing the latest ' . $CAP . '; narrow the dates, source or search)' : '' ?></div>
<?php if ($pat): ?><div class="fz-pat"><b>Pattern for card <?= h($pat['card']) ?>:</b> <?= $pat['visits'] ?> visit<?= $pat['visits'] === 1 ? '' : 's' ?> at <?= count($pat['at']) ?> station<?= count($pat['at']) === 1 ? '' : 's' ?>
<?php foreach (array_slice($pat['at'], 0, 8, true) as $s => $n): ?><span class="pl<?= isset($rare[$s]) ? ' one' : '' ?>"<?= isset($rare[$s]) ? ' title="Only once in these dates"' : '' ?>><?= h($s) ?> <b><?= $n ?></b></span><?php endforeach; ?><?= count($pat['at']) > 8 ? 'and ' . (count($pat['at']) - 8) . ' more' : '' ?>
<?php if ($pat['times'] !== ''): ?><span>&middot; <?= h($pat['times']) ?></span><?php endif; ?><?php if ($pat['trucks']): ?><span>&middot; truck<?= count($pat['trucks']) === 1 ? '' : 's' ?> <?= h(implode(', ', $pat['trucks'])) ?></span><?php endif; ?></div><?php endif; ?>
<?php if ($rows): ?><div class="table-fill"><table class="fz-t" id="fzTbl">
<thead><tr><th><input type="checkbox" id="fzAll" title="Tick or untick every row in the list"></th><th title="The transaction's ID. Type an ID, or a range such as 54655-54664, in the search to find it.">ID</th><th>Date</th><th>Time</th><th>Station</th><th class="n" title="Days since this card was used before, in these dates">Days since</th><th>Source</th><th>Card</th><th>Truck</th><th>Driver</th><th>Document</th><th>Product</th><th class="n">Litres</th><th class="n">Amount</th></tr></thead><tbody>
<?php foreach ($rows as $r): $t = strtotime((string)$r['TransDateTime']); ?>
<tr<?= (int)$r['Counted'] === 1 ? '' : ' class="dup" title="An uncounted duplicate of a counted row. Marking the counted row marks this one too."' ?>><td><input type="checkbox" class="fzPick" value="<?= (int)$r['FuelTransactionID'] ?>" data-l="<?= h((float)$r['Litres']) ?>" data-a="<?= h((float)$r['Amount']) ?>"></td><td class="dim"><?= (int)$r['FuelTransactionID'] ?></td><td data-v="<?= (int)strtotime((string)$r['TransDate']) ?>"><?= h($fd($r['TransDate'])) ?></td><td<?= $t ? ' data-v="' . (int)$t . '"' : '' ?>><?= $t ? h(date('g:i A', $t)) : '' ?></td><?php $s = $station($r); ?><td<?= isset($rare[$s]) ? ' class="one" title="This card was only here once in these dates"' : '' ?>><?= h($s) ?></td><td class="n"><?= $gap[$r['FuelTransactionID']] ?? '' ?></td><td><?= h($r['Source']) ?></td><td><?= h($r['CardNumber']) ?></td><td><?= h($r['VehicleNumber']) ?></td><td><?= h($r['DriverName']) ?></td><td><?= h($r['DocumentNo']) ?></td><td><?= h($r['ProductType']) ?></td><td class="n"><?= h($n0($r['Litres'])) ?></td><td class="n"><?= h($m2($r['Amount'])) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<div class="fz-act"><span id="fzCnt" class="fz-msg" style="min-width:230px">0 ticked</span><input type="text" id="fzReason" maxlength="300" placeholder="Reason, for example: stolen card, reported Dec 8"><button type="button" class="fz-btn" id="fzMark" disabled>Mark as fraud</button><span id="fzMsg" class="fz-msg"></span></div>
<?php else: ?><p class="empty">No charges in these dates<?= $q !== '' || $srcSel !== '' ? ' for this search' : '' ?>. Marked charges are not listed here; they are in the box below.</p><?php endif; ?>
</div>
<div class="fx-card" id="fzDone">
<div class="fz-h">Marked as fraud &mdash; <?= count($marked) ?></div>
<?php if ($marked): ?><div class="table-fill"><table class="fz-t">
<thead><tr><th></th><th>Date</th><th>Source</th><th>Card</th><th>Truck</th><th>Driver</th><th>Document</th><th class="n">Litres</th><th class="n">Amount</th><th>Reason</th><th>Marked by</th><th>Marked</th><th title="How the marked charge was found in the current fuel data: by its ID, by its details (card, date, litres, amount), or Not found">Match</th></tr></thead><tbody>
<?php foreach ($marked as $r): $mm = $matchOf($r); ?>
<tr><td><input type="checkbox" class="fzUn" value="<?= (int)$r['FraudID'] ?>"></td><td data-v="<?= (int)strtotime((string)$r['TransDate']) ?>"><?= h($fd($r['TransDate'])) ?></td><td><?= h($r['Source']) ?></td><td><?= h($r['CardNumber']) ?></td><td><?= h($r['VehicleNumber']) ?></td><td><?= h($r['DriverName']) ?></td><td><?= h($r['DocumentNo']) ?></td><td class="n"><?= h($n0($r['Litres'])) ?></td><td class="n"><?= h($m2($r['Amount'])) ?></td><td title="<?= h($r['Reason']) ?>"><?= h(strlen((string)$r['Reason']) > 40 ? substr((string)$r['Reason'], 0, 40) . '…' : (string)$r['Reason']) ?></td><td><?= h($r['MarkedBy']) ?></td><td data-v="<?= (int)strtotime((string)$r['MarkedAt']) ?>"><?= h($fd($r['MarkedAt'])) ?></td><td><?php if ($mm && strcasecmp($mm[0], 'Not found') === 0): ?><span style="color:#b23a2e;font-weight:700" title="This charge can no longer be found in the fuel data, so it may still be counted in the reports. Check it, or mark it again from the list above.">Not found</span><?php else: ?><?= h($mm ? $mm[0] : '') ?><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<div class="fz-act"><span id="fzUnCnt" class="fz-msg">0 ticked</span><button type="button" class="fz-btn alt" id="fzUnmark" disabled>Unmark (put back in reports)</button><span id="fzUnMsg" class="fz-msg"></span></div>
<?php else: ?><p class="empty">Nothing is marked as fraud.</p><?php endif; ?>
</div>
</div>
<script>(function () {
  var url = "<?= h(BASE_URL) ?>/fuel/fraud/save.php";
  function boxes(c) { return Array.prototype.slice.call(document.querySelectorAll("input." + c + ":checked")); }
  function money(v) { return "$" + v.toLocaleString("en-US", {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
  function wire(cls, cnt, btn) { var b = document.getElementById(btn), c = document.getElementById(cnt); if (!b) return;
    var f = function () { var on = boxes(cls), n = on.length, l = 0, a = 0; on.forEach(function (i) { l += parseFloat(i.getAttribute("data-l")) || 0; a += parseFloat(i.getAttribute("data-a")) || 0; });
      c.textContent = n + " ticked" + (n && cls === "fzPick" ? " \u00b7 " + Math.round(l).toLocaleString("en-US") + " L \u00b7 " + money(a) : ""); b.disabled = n === 0; };
    Array.prototype.forEach.call(document.querySelectorAll("input." + cls), function (i) { i.addEventListener("change", f); });
    if (cls === "fzPick") { var all = document.getElementById("fzAll"); if (all) all.addEventListener("change", function () { Array.prototype.forEach.call(document.querySelectorAll("input.fzPick"), function (i) { i.checked = all.checked; }); f(); }); } }
  function post(body, msg, done) { msg.textContent = "Saving..."; var x = new XMLHttpRequest(); x.open("POST", url); x.setRequestHeader("Content-Type", "application/json");
    x.onload = function () { var r = {}; try { r = JSON.parse(x.responseText); } catch (e) {} if (r.success) { done(r); } else { msg.textContent = r.error || "Could not save"; } }; x.onerror = function () { msg.textContent = "Could not reach the server"; }; x.send(JSON.stringify(body)); }
  wire("fzPick", "fzCnt", "fzMark"); wire("fzUn", "fzUnCnt", "fzUnmark");
  var m = document.getElementById("fzMark"); if (m) m.addEventListener("click", function () {
    var ids = boxes("fzPick").map(function (i) { return parseInt(i.value, 10); }), why = document.getElementById("fzReason").value.trim(), msg = document.getElementById("fzMsg");
    if (!why) { msg.textContent = "Give a reason first"; document.getElementById("fzReason").focus(); return; }
    if (!confirm("Mark " + ids.length + " charge" + (ids.length === 1 ? "" : "s") + " as fraud? They will be left out of the fuel reports.")) return;
    post({action: "mark", ids: ids, reason: why}, msg, function (r) { if (r.applied === false) alert("Marked. The reports will change within the hour (the immediate update did not run)."); location.reload(); }); });
  var u = document.getElementById("fzUnmark"); if (u) u.addEventListener("click", function () {
    var ids = boxes("fzUn").map(function (i) { return parseInt(i.value, 10); }), msg = document.getElementById("fzUnMsg");
    if (!confirm("Put " + ids.length + " charge" + (ids.length === 1 ? "" : "s") + " back into the fuel reports?")) return;
    post({action: "unmark", ids: ids}, msg, function (r) { if (r.applied === false) alert("Unmarked. The reports will change within the hour (the immediate update did not run)."); location.reload(); }); });
  var f = document.getElementById("fzForm"); if (f) Array.prototype.forEach.call(f.querySelectorAll("select, input[type=date], input[type=checkbox]"), function (i) { i.addEventListener("change", function () { var p = document.getElementById("fxLoad"); if (p) p.classList.add("on"); setTimeout(function () { f.submit(); }, 60); }); });
  var q = f && f.querySelector("input.ftTxt"); if (q) q.addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); f.submit(); } });
  var flow = document.getElementById("fzFlow"); if (flow) Array.prototype.forEach.call(flow.querySelectorAll(":scope > .fx-card"), function (card) {
    var h = card.querySelector(".fz-h"); if (!h) return; var b = document.createElement("button"); b.type = "button"; b.className = "fs-xb"; b.textContent = "Expand";
    b.addEventListener("click", function () { var on = !card.classList.contains("fz-xl"); Array.prototype.forEach.call(flow.children, function (c) { c.classList.remove("fz-xl"); var x = c.querySelector(".fs-xb"); if (x) x.textContent = "Expand"; }); if (on) { card.classList.add("fz-xl"); b.textContent = "Collapse"; } flow.classList.toggle("fz-focus", on); });
    h.appendChild(b); });
})();</script>
<script>(function () {   // every column of both tables sorts: click a heading, click again to reverse
  function key(td) {
    if (!td) return null; var dv = td.getAttribute("data-v"); if (dv !== null && dv !== "") { var n0 = parseFloat(dv); return isNaN(n0) ? {s: dv.toLowerCase()} : {n: n0}; }
    var t = (td.textContent || "").replace(/\s+/g, " ").trim(); if (t === "") return null;
    var c = t.replace(/[$,%\s]/g, ""); if (/^-?\d+(\.\d+)?$/.test(c)) return {n: parseFloat(c)};
    return {s: t.toLowerCase()};
  }
  Array.prototype.forEach.call(document.querySelectorAll("table.fz-t"), function (tb) {
    var heads = tb.querySelectorAll("thead th"), body = tb.tBodies[0]; if (!body) return;
    Array.prototype.forEach.call(heads, function (th, ci) {
      if (th.querySelector("input") || (th.textContent || "").trim() === "") return;   // the tick-box column
      th.classList.add("srt");
      th.addEventListener("click", function () {
        var dir = th.getAttribute("data-dir") === "asc" ? -1 : 1;
        Array.prototype.forEach.call(heads, function (o) { o.removeAttribute("data-dir"); }); th.setAttribute("data-dir", dir === 1 ? "asc" : "desc");
        var keyed = Array.prototype.map.call(body.rows, function (r, i) { return {r: r, k: key(r.cells[ci]), i: i}; });
        keyed.sort(function (a, b) {
          if (!a.k && !b.k) return a.i - b.i; if (!a.k) return 1; if (!b.k) return -1;
          var x = a.k.n !== undefined ? a.k.n : a.k.s, y = b.k.n !== undefined ? b.k.n : b.k.s; if (typeof x !== typeof y) { x = String(x); y = String(y); }
          return (x < y ? -1 : x > y ? 1 : a.i - b.i) * dir;
        });
        keyed.forEach(function (o) { body.appendChild(o.r); });
      });
    });
  });
})();</script>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
