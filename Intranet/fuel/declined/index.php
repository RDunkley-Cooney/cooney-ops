<?php
$pageTitle = 'Declined Fuel Cards';
/**
 * Fuel Reporting > Declined Fuel Cards: every swipe refused, from Ultramar's authorization report and Petro-Canada's declined transaction report (dbo.vFuelCardAuthorization, through report_ro),
 * and the purchases Petro-Canada flagged in its Exception Monitoring Report (Status 'Alert').
 * Top tile: one row per card and reason. Bottom tile: every declined swipe. The red bar on the Fuel hub (includes/fuel-declined.php) opens this page.
 * Cards show their last 4 digits. Clear / Undo (clear.php) is for people who have the Fraud Charges page.
 */
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/fuel-table.php';
require_once __DIR__ . '/../../includes/fuel-declined.php';
require_page_access('fuel-declined');
[$from, $to, $rng, $mo, $qt] = ft_range('last30');
$q = substr(trim((string)($_GET['q'] ?? '')), 0, 60);

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Declined Fuel Cards';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-declined');
fuel_shell_loading();
$rows = []; $err = ''; $thru = []; $sups = ['' => 'All suppliers', 'PetroPass' => 'PetroPass', 'Ultramar' => 'Ultramar'];
$sup = is_string($_GET['sup'] ?? null) && isset($sups[$_GET['sup']]) ? $_GET['sup'] : '';
try {
    $rows = fuel_declined_rows($from, $to);
    foreach (get_pdo()->query("SELECT Supplier, MAX(AuthDateTime) AS T FROM dbo.FuelCardAuthorization WHERE Status <> 'Alert' GROUP BY Supplier")->fetchAll(PDO::FETCH_ASSOC) as $r) $thru[trim((string)$r['Supplier'])] = (int)ft_ts($r['T']);
} catch (Throwable $e) { $err = 'The declined swipes could not be read: ' . safe_err($e); }
if ($q !== '') $rows = array_values(array_filter($rows, function ($r) use ($q) {
    foreach (['CardLast4', 'HolderName', 'VehicleKeyed', 'ErrorCode', 'Location', 'Site'] as $k) if (stripos((string)$r[$k], $q) !== false) return true;
    return false;
}));
if ($sup !== '') $rows = array_values(array_filter($rows, function ($r) use ($sup) { return trim((string)$r['Supplier']) === $sup; }));
$cards = fuel_declined_cards($rows);
$nSwipes = count(array_filter($rows, function ($r) { return trim((string)$r['Status']) !== 'Alert'; })); $nAlerts = count($rows) - $nSwipes; $alFlag = false; $distinct = $stuck = $okd = $mis = [];   // the pills count everything the dates, supplier and search leave; the pill filters (fill=no / yes, mis=1, al=1) only narrow the lists
foreach ($cards as $c) { if ($c['Alert']) { $alFlag = $alFlag || (!$c['GpsOk'] && !$c['ClearID']); continue; } $k = $c['Supplier'] . $c['Card']; $distinct[$k] = 1; if ($c['Worked']) $okd[$k] = 1; else $stuck[$k] = 1; if ($c['Misuse'] !== '') $mis[$k] = 1; }
$fill = in_array($_GET['fill'] ?? '', ['no', 'yes'], true) ? $_GET['fill'] : '';
$misSel = ($_GET['mis'] ?? '') === '1'; $alSel = ($_GET['al'] ?? '') === '1';
if ($fill !== '' || $misSel || $alSel) {
    $cards = array_values(array_filter($cards, function ($c) use ($fill, $misSel, $alSel) { return (!$alSel || $c['Alert']) && ($fill === '' || (!$c['Alert'] && $c['Worked'] === ($fill === 'yes'))) && (!$misSel || $c['Misuse'] !== ''); }));
    $keep = []; foreach ($cards as $c) $keep[$c['Supplier'] . '|' . $c['Card'] . '|' . $c['Reason']] = 1;
    $rows = array_values(array_filter($rows, function ($r) use ($keep) { return isset($keep[trim((string)$r['Supplier']) . '|' . trim((string)$r['CardLast4']) . '|' . (trim((string)$r['ErrorCode']) ?: 'No reason given')]); }));
}

$pOpt = ''; foreach (ft_presets() as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$sOpt = ''; foreach ($sups as $k => $l) $sOpt .= '<option value="' . h($k) . '"' . ($sup === (string)$k ? ' selected' : '') . '>' . h($l) . '</option>';
$ctl = '<form method="get" id="fdForm" class="dbx-ctl"><select name="r" class="month-select" aria-label="Dates">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" aria-label="From" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" aria-label="To" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'">'
     . '<select name="sup" class="month-select" aria-label="Supplier">' . $sOpt . '</select><input type="text" class="ftTxt" name="q" placeholder="Search" title="Card, driver, truck, reason or place" value="' . h($q) . '" style="width:110px"><input type="hidden" name="fill" value="' . h($fill) . '"><input type="hidden" name="mis" value="' . ($misSel ? '1' : '') . '"><input type="hidden" name="al" value="' . ($alSel ? '1' : '') . '"></form>';
fuel_shell_loaded();
fuel_shell_head('Declined Cards', $ctl);
$link = function (array $set) use ($rng, $from, $to, $q, $sup, $fill, $misSel, $alSel) {   // this page with the same dates and search, and the clicked pill's filter
    $p = array_merge(['r' => $rng, 'from' => $rng === 'custom' ? $from : '', 'to' => $rng === 'custom' ? $to : '', 'q' => $q, 'sup' => $sup, 'fill' => $fill, 'mis' => $misSel ? '1' : '', 'al' => $alSel ? '1' : ''], $set);
    return '?' . http_build_query(array_filter($p, function ($v) { return (string)$v !== ''; }));
};
$at = function ($n) use ($thru) { return isset($thru[$n]) ? date('D, M j', $thru[$n]) : '-'; };
$atT = function ($n) use ($thru) { return isset($thru[$n]) ? '. Newest swipe loaded: ' . date('D, M j, Y, g:i A', $thru[$n]) : ''; };
// label, value, colour, link, on, tooltip. A second click on a pill that is on turns it off.
$bar = [
    ['Declined, ' . number_format(count($distinct)) . ' card' . (count($distinct) === 1 ? '' : 's'), number_format($nSwipes), $nSwipes ? 'flag' : '', $link(['sup' => '', 'fill' => '', 'mis' => '', 'al' => '']), $sup === '' && $fill === '' && !$misSel && !$alSel, 'Show all of them, alerts included'],
    ['No fill since', number_format(count($stuck)), $stuck ? 'flag' : '', $link(['al' => '', 'fill' => $fill === 'no' ? '' : 'no']), $fill === 'no', 'Only the cards that have not worked since they were refused'],
    ['Worked since', number_format(count($okd)), '', $link(['al' => '', 'fill' => $fill === 'yes' ? '' : 'yes']), $fill === 'yes', 'Only the cards that have filled up after they were refused'],
    ['Possible misuse', number_format(count($mis)), $mis ? 'flag' : '', $link(['al' => '', 'mis' => $misSel ? '' : '1']), $misSel, 'Only cards with 3 or more wrong PINs in a day, or tried after the card was turned off'],
    ['Card alerts', number_format($nAlerts), $alFlag ? 'flag' : '', $link(['fill' => '', 'mis' => '', 'al' => $alSel ? '' : '1']), $alSel, 'Only the purchases Petro-Canada flagged as unusual'],
    ['Ultramar to', $at('Ultramar'), '', $link(['sup' => $sup === 'Ultramar' ? '' : 'Ultramar']), $sup === 'Ultramar', 'Only Ultramar cards' . $atT('Ultramar')],
    ['PetroPass to', $at('PetroPass'), '', $link(['sup' => $sup === 'PetroPass' ? '' : 'PetroPass']), $sup === 'PetroPass', 'Only PetroPass (Petro-Canada) cards' . $atT('PetroPass')],
];
// a card's purchases on Fraud Charges, from 90 days before its first refusal here (to see its pattern) to a week after the last; only for people who have that page
$fraud = user_can_access_page('fuel-fraud');
$chk = function (array $c) use ($fraud) {
    if (!$fraud) return '';
    $u = BASE_URL . '/fuel/fraud/?' . http_build_query(['r' => 'custom', 'from' => date('Y-m-d', strtotime('-90 days', $c['FirstTs'])), 'to' => min(date('Y-m-d'), date('Y-m-d', strtotime('+7 days', $c['LastTs']))), 'src' => $c['Supplier'], 'q' => 'card ' . $c['Card']]);
    $done = $c['ClearID']
        ? '<button type="button" class="fd-btn" data-undo="' . $c['ClearID'] . '" title="Put it back on the list to check">Undo</button>'
        : '<button type="button" class="fd-btn" data-clear="' . $c['NewestID'] . '" data-card="' . h($c['Supplier'] . ' ' . $c['Card']) . '" title="Looked into it: not fraud">Clear</button>';
    return '<td><a class="fd-chk" href="' . h($u) . '" title="This card\'s purchases on Fraud Charges, from 90 days before">Check charges</a> ' . $done . '</td>';
};
$why = function (array $c) { return '<td class="bad">' . h($c['Reason']) . ($c['Alert'] ? ' <span class="fd-mis" title="The purchase went through; Petro-Canada flagged it as unusual">Petro-Canada alert</span>' . ($c['Gps'] !== '' ? ' <span class="' . ($c['GpsOk'] ? 'fd-ok' : 'fd-no') . '" title="From the trucks\' GPS at the time of the purchase">' . h($c['Gps']) . '</span>' : '') : '') . ($c['Misuse'] !== '' ? ' <span class="fd-mis" title="' . h($c['Misuse']) . '">Possible misuse</span>' : '')
    . ($c['ClearID'] ? ' <span class="fd-ok" title="' . h('Cleared by ' . $c['ClearedBy'] . ', ' . date('D, M j, Y, g:i A', $c['ClearedTs']) . ($c['ClearedNote'] !== '' ? ': ' . $c['ClearedNote'] : '')) . '">Cleared</span>' : '') . '</td>'; };
$day = function ($t) { return $t ? '<td data-v="' . $t . '">' . h(date('D, M j, Y', $t)) . '</td>' : '<td></td>'; };
$tim = function ($t) { return $t ? '<td data-v="' . ((int)date('G', $t) * 60 + (int)date('i', $t)) . '">' . h(date('g:i A', $t)) . '</td>' : '<td></td>'; };
$td = function ($v, $c = '') { return '<td' . ($c !== '' ? ' class="' . $c . '"' : '') . '>' . h((string)$v) . '</td>'; };
?>
<style>
.dbx-head h2 { white-space: nowrap; } .dbx-head h2 small { display: none; }   /* room for the supplier choice */
#fdStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(108px,1fr)) !important; gap:6px !important; margin:0 !important;} #fdStats .stat{padding:3px 6px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #fdStats .stat .k{white-space:nowrap;} #fdStats .stat .v{font-size:16px !important; white-space:nowrap;} #fdStats a.stat{text-decoration:none; color:inherit; cursor:pointer;} #fdStats a.stat:hover{background:#eef2f8 !important;} #fdStats a.stat.on{box-shadow:inset 0 0 0 2px var(--navy,#0e1a2e) !important;}
.fd-flow{display:grid; grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;}
.fd-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; min-height:0; overflow:hidden;}
.fd-t{font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; flex:none;} .fd-body{flex:1 1 0; min-height:0; overflow:auto;}
.ft-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px;} .ft-empty{color:#5b6472; padding:12px 4px;}
.ft-t{border-collapse:collapse; width:100%; font-size:12.5px;} .ft-t td,.ft-t th{padding:4px 8px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;}
.ft-t th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer; user-select:none; z-index:1;} .ft-t th.asc::after{content:' \25B2'; font-size:8px;} .ft-t th.desc::after{content:' \25BC'; font-size:8px;}
.ft-t .n{text-align:right;} .ft-t .bad{color:#b23a2e; font-weight:700;} .ft-t .ok{color:#2c6e46;} .fd-chk{color:var(--accent,#2b5d8a); font-weight:600;} .fd-mis{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:999px; padding:0 7px; font-size:11px; font-weight:600; margin-left:4px;} .fd-no{background:#fbe4e1; color:#b23a2e; border:1px solid #f0beb7; border-radius:999px; padding:0 7px; font-size:11px; font-weight:600; margin-left:4px;} .fd-ok{background:#e3f1e8; color:#2c6e46; border:1px solid #b9dcc6; border-radius:999px; padding:0 7px; font-size:11px; font-weight:600; margin-left:4px;}
.fd-btn{font:600 11.5px/18px inherit; font-family:inherit; font-size:11.5px; line-height:18px; padding:0 8px; margin-left:6px; border:1px solid var(--line,#cfd7e4); border-radius:6px; background:#fff; color:var(--navy,#0e1a2e); cursor:pointer;} .fd-btn:hover{background:#eef2f8;}
</style>
<div class="stat-bar" id="fdStats"><?php foreach ($bar as $x) echo '<a class="stat' . ($x[4] ? ' on' : '') . '" href="' . h($x[3]) . '" title="' . h($x[5]) . '"' . ($x[4] ? ' aria-current="true"' : '') . '><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[2] !== '' ? ' ' . $x[2] : '') . '">' . h($x[1]) . '</span></a>'; ?></div>
<?php fuel_shell_fit_now(); ?>
<div class="fd-flow">
<div class="fd-sec"><div class="fd-t">By card and reason</div><div class="fd-body">
<?php if ($err !== ''): ?><div class="ft-note"><?= h($err) ?></div>
<?php elseif (!$cards): ?><div class="ft-empty">No declined swipes or alerts for these dates and choices.</div>
<?php else: ?>
<table class="ft-t"><thead><tr><th>Supplier</th><th>Card</th><th>Driver</th><th>Reason</th><?php if ($fraud): ?><th>Charges</th><?php endif; ?><th class="n">Swipes</th><th>Filled up since?</th><th>Last date</th><th>Last time</th><th>Unit keyed</th><th>Station</th><th>Card list status</th></tr></thead><tbody>
<?php foreach ($cards as $c) echo '<tr>' . $td($c['Supplier']) . $td($c['Card']) . $td($c['Holder']) . $why($c) . $chk($c) . '<td class="n" data-v="' . $c['Swipes'] . '">' . $c['Swipes'] . '</td>'
    . ($c['Alert'] ? '<td data-v="' . $c['LastTs'] . '">Went through' . ($c['Bought'] !== '' ? ': ' . h($c['Bought']) : '') . ($c['UsedTs'] ? '. Used before on ' . h(date('D, M j, Y', $c['UsedTs'])) : '') . '</td>' : '<td class="' . ($c['Worked'] ? 'ok' : 'bad') . '" data-v="' . ($c['Worked'] ? $c['OkTs'] : 0) . '">' . ($c['Worked'] ? 'Yes, last ' . h(date('D, M j, Y', $c['OkTs'])) : 'No') . '</td>') . $day($c['LastTs']) . $tim($c['LastTs']) . $td(implode(', ', $c['Trucks'])) . $td(implode('; ', $c['Places'])) . $td($c['ListStatus']) . '</tr>'; ?>
</tbody></table>
<?php endif; ?></div></div>
<div class="fd-sec"><div class="fd-t">Every declined swipe and alert</div><div class="fd-body">
<?php if ($err === '' && !$rows): ?><div class="ft-empty">Nothing to show.</div>
<?php elseif ($rows): ?>
<table class="ft-t"><thead><tr><th>Date</th><th>Time</th><th>Supplier</th><th>Card</th><th>Driver</th><th>Reason</th><th>Station</th><th>Unit keyed</th><th>Product</th></tr></thead><tbody>
<?php foreach ($rows as $r) echo '<tr>' . $day($r['_ts']) . $tim($r['_ts']) . $td(trim((string)$r['Supplier'])) . $td(trim((string)$r['CardLast4'])) . $td($r['HolderName']) . $td($r['ErrorCode'] . (trim((string)$r['Status']) === 'Alert' ? ' (alert, ' . fuel_alert_bought($r) . ')' : ''), 'bad') . $td(trim((string)$r['Location']) ?: 'Site ' . trim((string)$r['Site'])) . $td($r['VehicleKeyed']) . $td($r['ProductType']) . '</tr>'; ?>
</tbody></table>
<?php endif; ?></div></div>
</div>
<?php
fuel_shell_end();
echo ft_js();
if ($fraud) echo '<script>(function () { var url = ' . json_encode(BASE_URL . '/fuel/declined/clear.php') . ';
  function post(b, body) { b.disabled = true; var x = new XMLHttpRequest(); x.open("POST", url); x.setRequestHeader("Content-Type", "application/json");
    x.onload = function () { var r = {}; try { r = JSON.parse(x.responseText); } catch (e) {} if (r.success) location.reload(); else { b.disabled = false; alert(r.error || "Could not save"); } };
    x.onerror = function () { b.disabled = false; alert("Could not reach the server"); }; x.send(JSON.stringify(body)); }
  document.addEventListener("click", function (e) { var b = e.target.closest ? e.target.closest(".fd-btn") : null; if (!b) return;
    if (b.dataset.undo) { post(b, {action: "undo", id: +b.dataset.undo}); return; }
    var n = prompt("Clear " + b.dataset.card + ": looked into it, not fraud. Note (optional), for example: driver forgot the PIN", ""); if (n === null) return;
    post(b, {action: "clear", id: +b.dataset.clear, note: n}); }); })();</script>';
echo '<script>(function () { var f = document.getElementById("fdForm"); if (!f) return; Array.prototype.forEach.call(f.querySelectorAll("select, input[type=date]"), function (i) { i.addEventListener("change", function () { if (i.name === "r") { if (i.value === "custom") return; f.from.disabled = f.to.disabled = true; } f.submit(); }); }); })();</script>';
require __DIR__ . '/../../includes/footer.php';
