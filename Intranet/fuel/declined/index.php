<?php
$pageTitle = 'Declined Fuel Cards';
/**
 * Fuel Reporting > Declined Fuel Cards: every swipe refused, from Ultramar's authorization report and Petro-Canada's declined transaction report (dbo.vFuelCardAuthorization, through report_ro).
 * Top tile: one row per card and reason. Bottom tile: every declined swipe. The red bar on the Fuel hub (includes/fuel-declined.php) opens this page.
 * Cards show their last 4 digits. Read only.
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
    foreach (get_pdo()->query("SELECT Supplier, MAX(AuthDateTime) AS T FROM dbo.FuelCardAuthorization GROUP BY Supplier")->fetchAll(PDO::FETCH_ASSOC) as $r) $thru[trim((string)$r['Supplier'])] = (int)ft_ts($r['T']);
} catch (Throwable $e) { $err = 'The declined swipes could not be read: ' . safe_err($e); }
if ($q !== '') $rows = array_values(array_filter($rows, function ($r) use ($q) {
    foreach (['CardLast4', 'HolderName', 'VehicleKeyed', 'ErrorCode', 'Location', 'Site'] as $k) if (stripos((string)$r[$k], $q) !== false) return true;
    return false;
}));
if ($sup !== '') $rows = array_values(array_filter($rows, function ($r) use ($sup) { return trim((string)$r['Supplier']) === $sup; }));
$cards = fuel_declined_cards($rows);
$nSwipes = count($rows); $distinct = $stuck = $okd = [];   // the pills count everything the dates, supplier and search leave; the fill filter (fill=no / yes, from the pills) only narrows the lists
foreach ($cards as $c) { $k = $c['Supplier'] . $c['Card']; $distinct[$k] = 1; if ($c['Worked']) $okd[$k] = 1; else $stuck[$k] = 1; }
$fill = in_array($_GET['fill'] ?? '', ['no', 'yes'], true) ? $_GET['fill'] : '';
if ($fill !== '') {
    $cards = array_values(array_filter($cards, function ($c) use ($fill) { return $c['Worked'] === ($fill === 'yes'); }));
    $keep = []; foreach ($cards as $c) $keep[$c['Supplier'] . '|' . $c['Card'] . '|' . $c['Reason']] = 1;
    $rows = array_values(array_filter($rows, function ($r) use ($keep) { return isset($keep[trim((string)$r['Supplier']) . '|' . trim((string)$r['CardLast4']) . '|' . (trim((string)$r['ErrorCode']) ?: 'No reason given')]); }));
}

$pOpt = ''; foreach (ft_presets() as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$sOpt = ''; foreach ($sups as $k => $l) $sOpt .= '<option value="' . h($k) . '"' . ($sup === (string)$k ? ' selected' : '') . '>' . h($l) . '</option>';
$ctl = '<form method="get" id="fdForm" class="dbx-ctl"><select name="r" class="month-select" aria-label="Dates">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" aria-label="From" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" aria-label="To" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'">'
     . '<select name="sup" class="month-select" aria-label="Supplier">' . $sOpt . '</select><input type="text" class="ftTxt" name="q" placeholder="Search" title="Card, driver, truck, reason or place" value="' . h($q) . '" style="width:110px"><input type="hidden" name="fill" value="' . h($fill) . '"></form>';
fuel_shell_loaded();
fuel_shell_head('Declined Cards', $ctl);
$link = function (array $set) use ($rng, $from, $to, $q, $sup, $fill) {   // this page with the same dates and search, and the clicked pill's filter
    $p = array_merge(['r' => $rng, 'from' => $rng === 'custom' ? $from : '', 'to' => $rng === 'custom' ? $to : '', 'q' => $q, 'sup' => $sup, 'fill' => $fill], $set);
    return '?' . http_build_query(array_filter($p, function ($v) { return (string)$v !== ''; }));
};
$at = function ($n) use ($thru) { return isset($thru[$n]) ? date('M j, g:i A', $thru[$n]) : '-'; };
// label, value, colour, link, on, tooltip. A second click on a pill that is on turns it off.
$bar = [
    ['Declined, ' . number_format(count($distinct)) . ' card' . (count($distinct) === 1 ? '' : 's'), number_format($nSwipes), $nSwipes ? 'flag' : '', $link(['sup' => '', 'fill' => '']), $sup === '' && $fill === '', 'Show all of them'],
    ['No fill since', number_format(count($stuck)), $stuck ? 'flag' : '', $link(['fill' => $fill === 'no' ? '' : 'no']), $fill === 'no', 'Only the cards that have not worked since they were refused'],
    ['Worked since', number_format(count($okd)), '', $link(['fill' => $fill === 'yes' ? '' : 'yes']), $fill === 'yes', 'Only the cards that have filled up after they were refused'],
    ['Ultramar report to', $at('Ultramar'), '', $link(['sup' => $sup === 'Ultramar' ? '' : 'Ultramar']), $sup === 'Ultramar', 'Only Ultramar cards'],
    ['PetroPass newest', $at('PetroPass'), '', $link(['sup' => $sup === 'PetroPass' ? '' : 'PetroPass']), $sup === 'PetroPass', 'Only PetroPass (Petro-Canada) cards'],
];
$day = function ($t) { return $t ? '<td data-v="' . $t . '">' . h(date('D, M j, Y', $t)) . '</td>' : '<td></td>'; };
$tim = function ($t) { return $t ? '<td data-v="' . ((int)date('G', $t) * 60 + (int)date('i', $t)) . '">' . h(date('g:i A', $t)) . '</td>' : '<td></td>'; };
$td = function ($v, $c = '') { return '<td' . ($c !== '' ? ' class="' . $c . '"' : '') . '>' . h((string)$v) . '</td>'; };
?>
<style>
.dbx-head h2 { white-space: nowrap; } .dbx-head h2 small { display: none; }   /* room for the supplier choice */
#fdStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)) !important; gap:6px !important; margin:0 !important;} #fdStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #fdStats .stat .v{font-size:17px !important; white-space:nowrap;} #fdStats a.stat{text-decoration:none; color:inherit; cursor:pointer;} #fdStats a.stat:hover{background:#eef2f8 !important;} #fdStats a.stat.on{box-shadow:inset 0 0 0 2px var(--navy,#0e1a2e) !important;}
.fd-flow{display:grid; grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;}
.fd-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; min-height:0; overflow:hidden;}
.fd-t{font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; flex:none;} .fd-body{flex:1 1 0; min-height:0; overflow:auto;}
.ft-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px;} .ft-empty{color:#5b6472; padding:12px 4px;}
.ft-t{border-collapse:collapse; width:100%; font-size:12.5px;} .ft-t td,.ft-t th{padding:4px 8px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;}
.ft-t th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer; user-select:none; z-index:1;} .ft-t th.asc::after{content:' \25B2'; font-size:8px;} .ft-t th.desc::after{content:' \25BC'; font-size:8px;}
.ft-t .n{text-align:right;} .ft-t .bad{color:#b23a2e; font-weight:700;} .ft-t .ok{color:#2c6e46;}
</style>
<div class="stat-bar" id="fdStats"><?php foreach ($bar as $x) echo '<a class="stat' . ($x[4] ? ' on' : '') . '" href="' . h($x[3]) . '" title="' . h($x[5]) . '"' . ($x[4] ? ' aria-current="true"' : '') . '><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[2] !== '' ? ' ' . $x[2] : '') . '">' . h($x[1]) . '</span></a>'; ?></div>
<?php fuel_shell_fit_now(); ?>
<div class="fd-flow">
<div class="fd-sec"><div class="fd-t">By card and reason</div><div class="fd-body">
<?php if ($err !== ''): ?><div class="ft-note"><?= h($err) ?></div>
<?php elseif (!$cards): ?><div class="ft-empty">No declined swipes for these dates and choices.</div>
<?php else: ?>
<table class="ft-t"><thead><tr><th>Supplier</th><th>Card</th><th>Driver</th><th>Reason</th><th class="n">Swipes</th><th>Filled up since?</th><th>Last date</th><th>Last time</th><th>Unit keyed</th><th>Station</th><th>Card list status</th></tr></thead><tbody>
<?php foreach ($cards as $c) echo '<tr>' . $td($c['Supplier']) . $td($c['Card']) . $td($c['Holder']) . $td($c['Reason'], 'bad') . '<td class="n" data-v="' . $c['Swipes'] . '">' . $c['Swipes'] . '</td>'
    . '<td class="' . ($c['Worked'] ? 'ok' : 'bad') . '" data-v="' . ($c['Worked'] ? $c['OkTs'] : 0) . '">' . ($c['Worked'] ? 'Yes, last ' . h(date('D, M j, Y', $c['OkTs'])) : 'No') . '</td>' . $day($c['LastTs']) . $tim($c['LastTs']) . $td(implode(', ', $c['Trucks'])) . $td(implode('; ', $c['Places'])) . $td($c['ListStatus']) . '</tr>'; ?>
</tbody></table>
<?php endif; ?></div></div>
<div class="fd-sec"><div class="fd-t">Every declined swipe</div><div class="fd-body">
<?php if ($err === '' && !$rows): ?><div class="ft-empty">Nothing to show.</div>
<?php elseif ($rows): ?>
<table class="ft-t"><thead><tr><th>Date</th><th>Time</th><th>Supplier</th><th>Card</th><th>Driver</th><th>Reason</th><th>Station</th><th>Unit keyed</th><th>Product</th></tr></thead><tbody>
<?php foreach ($rows as $r) echo '<tr>' . $day($r['_ts']) . $tim($r['_ts']) . $td(trim((string)$r['Supplier'])) . $td(trim((string)$r['CardLast4'])) . $td($r['HolderName']) . $td($r['ErrorCode'], 'bad') . $td(trim((string)$r['Location']) ?: 'Site ' . trim((string)$r['Site'])) . $td($r['VehicleKeyed']) . $td($r['ProductType']) . '</tr>'; ?>
</tbody></table>
<?php endif; ?></div></div>
</div>
<?php
fuel_shell_end();
echo ft_js();
echo '<script>(function () { var f = document.getElementById("fdForm"); if (!f) return; Array.prototype.forEach.call(f.querySelectorAll("select, input[type=date]"), function (i) { i.addEventListener("change", function () { if (i.name === "r") { if (i.value === "custom") return; f.from.disabled = f.to.disabled = true; } f.submit(); }); }); })();</script>';
require __DIR__ . '/../../includes/footer.php';
