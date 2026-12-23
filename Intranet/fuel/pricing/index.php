<?php
$pageTitle = 'Fuel Pricing';
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-pricing');
$pdo = get_pdo(); // report_ro -- this page only READS through here; writes go through
                   // save.php's separate fuel_editor connection.
$locations = require __DIR__ . '/locations.php';

// CONVERT(..., 120) forces a clean ISO 'YYYY-MM-DD' string out of the plain SQL Server
// DATE column -- pdo_dblib/FreeTDS doesn't reliably hand back DATE columns as that format
// on its own, and <input type="date"> requires exactly that format or it silently shows
// blank instead of the stored value.
$rows = $pdo->query("
    SELECT FuelPriceID,
        CONVERT(varchar(10), StartDate, 120) AS StartDate,
        Location,
        Price
    FROM dbo.FuelPrice
    ORDER BY StartDate DESC, Location ASC, FuelPriceID DESC
")->fetchAll();

$today = date('Y-m-d');

// A price row has no end date: it applies from its start date until the next row FOR THE
// SAME LOCATION starts. So per location, "Current" is the row with the latest start date on
// or before today; later start dates are Upcoming, earlier ones Superseded. (Rows are
// newest-first, so the first row seen per location with a start <= today is its Current.)
$currentIds = [];
$seenCurrent = [];
foreach ($rows as $r) {
    if ($r['StartDate'] <= $today && !isset($seenCurrent[$r['Location']])) {
        $seenCurrent[$r['Location']] = true;
        $currentIds[$r['FuelPriceID']] = true;
    }
}

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Fuel Pricing';
require __DIR__ . '/../../includes/header.php';

function fp_location_select(array $locations, string $selected): string {
    $out = '<select class="locationInput">';
    if ($selected !== '' && !in_array($selected, $locations, true)) {
        $out .= '<option value="' . h($selected) . '" selected>' . h($selected) . ' (unrecognized)</option>';
    }
    foreach ($locations as $loc) {
        $out .= '<option value="' . h($loc) . '"' . ($loc === $selected ? ' selected' : '') . '>' . h($loc) . '</option>';
    }
    return $out . '</select>';
}
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-pricing');
$colFor = ['Belleville Yard' => 'bellevilleYard', 'Branford Yard' => 'brantfordYard', 'FCA Monthly' => 'fcaPrice', 'FCA Weekly' => 'fcaWeekly', 'Broker Yard' => 'brokerYard', 'Broker Cardlock' => 'brokerCardlock'];
// One point per date a price changed, with every location's rate in effect on that date (a price holds until the next change for the same location)
$asc = $rows; usort($asc, function ($x, $y) { return [$x['StartDate'], $x['FuelPriceID']] <=> [$y['StartDate'], $y['FuelPriceID']]; });
$dates = []; $changesByDate = [];
foreach ($asc as $r) { if (!isset($colFor[$r['Location']])) continue; $dates[$r['StartDate']] = true; $changesByDate[$r['StartDate']][$colFor[$r['Location']]] = (float)number_format((float)$r['Price'], 4, '.', ''); }
$dates = array_keys($dates); sort($dates);
// The FCA surcharge % published with each weekly price (Canada TL / Heavy TL / LTL, from the fuel import's dbo.FuelPriceFcaDetail): shown beside the FCA price; null where the weekly file has none
$fcaPct = []; try { foreach ($pdo->query("SELECT CONVERT(varchar(10), EffectiveDate, 120) AS D, CanadaTLPct AS Tl, CanadaHeavyTLPct AS Hv, CanadaLTLPct AS Lt FROM dbo.FuelPriceFcaDetail ORDER BY EffectiveDate")->fetchAll(PDO::FETCH_ASSOC) as $r) $fcaPct[] = $r; } catch (Throwable $e) { $fcaPct = []; }
$fcaPctAt = function (string $day) use ($fcaPct) { $v = null; foreach ($fcaPct as $r) { if ($r['D'] <= $day) $v = $r; else break; } return $v; };
$curPrice = array_fill_keys(array_values($colFor), null); $chartData = [];
foreach ($dates as $i => $d) {
    foreach ($changesByDate[$d] as $col => $price) $curPrice[$col] = $price;
    $end = $i + 1 < count($dates) ? date('Y-m-d', strtotime($dates[$i + 1] . ' -1 day')) : '9999-12-31';
    $pw = $fcaPctAt($d); $pctCols = ['fcaTl' => ($pw && $pw['Tl'] !== null) ? (float)$pw['Tl'] : null, 'fcaHeavy' => ($pw && $pw['Hv'] !== null) ? (float)$pw['Hv'] : null, 'fcaLtl' => ($pw && $pw['Lt'] !== null) ? (float)$pw['Lt'] : null];
    $chartData[] = ['start' => $d, 'end' => $end, 'changed' => array_keys($changesByDate[$d])] + $curPrice + $pctCols;
}
$isD = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)); };
// Date Selections, as on Fuel Fill-ups and the old history report: a preset, a custom From/To, or a month / quarter of the year the range ends in. Default: last 7 days.
$presets = ['custom' => 'Custom Range', 'all' => 'All Data', 'today' => 'Today', 'yesterday' => 'Yesterday', 'last7' => 'Last 7 Days', 'last30' => 'Last 30 Days', 'thisweek' => 'This Week', 'thismonth' => 'This Month', 'thisyear' => 'This Year', 'lastyear' => 'Last Year'];
$rng = isset($presets[$_GET['r'] ?? '']) ? $_GET['r'] : ($isD($_GET['from'] ?? '') ? 'custom' : 'last7');
if ($rng === 'custom') { $to = $isD($_GET['to'] ?? '') ? $_GET['to'] : $today; $from = $isD($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime($to . ' -6 days')); }
elseif ($rng === 'all') { $from = ''; $to = ''; }
elseif ($rng === 'today') { $from = $to = $today; }
elseif ($rng === 'yesterday') { $from = $to = date('Y-m-d', strtotime('-1 day')); }
elseif ($rng === 'last7') { $to = $today; $from = date('Y-m-d', strtotime('-6 days')); }
elseif ($rng === 'last30') { $to = $today; $from = date('Y-m-d', strtotime('-29 days')); }
elseif ($rng === 'thisweek') { $to = $today; $from = date('Y-m-d', strtotime('monday this week')); }
elseif ($rng === 'thismonth') { $to = $today; $from = date('Y-m-01'); }
elseif ($rng === 'thisyear') { $to = $today; $from = date('Y-01-01'); }
else { $from = date('Y-01-01', strtotime('-1 year')); $to = date('Y-12-31', strtotime('-1 year')); }
$mo = in_array($_GET['mo'] ?? '', array_map('strval', range(1, 12)), true) ? (int)$_GET['mo'] : 0; $qt = in_array($_GET['qt'] ?? '', ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $_GET['qt'] : '';
if ($mo || $qt) {
    $Y = (int)substr($to !== '' ? $to : $today, 0, 4); $m1 = $mo ?: ((int)substr($qt, 1) - 1) * 3 + 1; $m2 = $mo ?: $m1 + 2;
    $from = sprintf('%04d-%02d-01', $Y, $m1); $to = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $Y, $m2))); $rng = 'custom';
}
if ($from !== '' && $to !== '' && $from > $to) { $t = $from; $from = $to; $to = $t; }
$locSel = (string)($_GET['loc'] ?? ''); if (!in_array($locSel, $locations, true)) $locSel = '';
$nextStart = []; $byLoc = [];
foreach ($rows as $r) $byLoc[$r['Location']][] = $r;
foreach ($byLoc as $lc => $lr) { usort($lr, function ($x, $y) { return [$x['StartDate'], $x['FuelPriceID']] <=> [$y['StartDate'], $y['FuelPriceID']]; }); foreach ($lr as $i => $r) { $nx = null; for ($j = $i + 1; $j < count($lr); $j++) if ($lr[$j]['StartDate'] > $r['StartDate']) { $nx = $lr[$j]['StartDate']; break; } $nextStart[$r['FuelPriceID']] = $nx; } }
// A price runs from its start date until the next start date for the same location, so it is shown when it was in effect at some time between From and To.
$shown = array_values(array_filter($rows, function ($r) use ($from, $to, $locSel, $nextStart) { $nx = $nextStart[$r['FuelPriceID']] ?? null; return ($to === '' || $r['StartDate'] <= $to) && ($from === '' || $nx === null || $nx > $from) && ($locSel === '' || $r['Location'] === $locSel); }));
$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach ($presets as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$clr = "this.form.mo.value=''; this.form.qt.value=''";
$ctl = '<form method="get" id="fpRange" class="dbx-ctl"><select name="r" class="month-select" onchange="' . $clr . '">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '">'
     . '<select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select>'
     . '<select name="loc" class="month-select" title="Show only one location\'s prices"><option value="">All locations</option>';
foreach ($locations as $loc) $ctl .= '<option value="' . h($loc) . '"' . ($loc === $locSel ? ' selected' : '') . '>' . h($loc) . '</option>';
$ctl .= '</select></form>';
fuel_shell_head('Fuel Pricing', $ctl);
$nCur = 0; $nUp = 0; $nOld = 0; $curSum = 0.0; $latestStart = ''; $locSeen = [];
foreach ($rows as $r) {
    $locSeen[$r['Location']] = 1;
    if (isset($currentIds[$r['FuelPriceID']])) { $nCur++; $curSum += (float)$r['Price']; if ($r['StartDate'] > $latestStart) $latestStart = $r['StartDate']; }
    elseif ($r['StartDate'] > $today) $nUp++; else $nOld++;
}
$sT = function (string $k, string $v, string $cls = '', string $sub = '') { return '<div class="stat"><span class="k">' . h($k) . '</span><span class="v' . ($cls !== '' ? ' ' . $cls : '') . '">' . h($v) . ($sub !== '' ? ' <small>' . h($sub) . '</small>' : '') . '</span></div>'; };
$missing = max(0, count($locations) - count(array_intersect(array_keys($locSeen), $locations)));
$fd = function ($d) { return $d ? date('D, M j, Y', strtotime($d)) : ''; };
// Per-location summary: the price in effect today, what it replaced, the next one coming, and how much it moved in the chosen dates
$refDay = ($to !== '' && $to < $today) ? $to : (($to !== '') ? $to : $today); $sum = []; $biggest = null; $hiCur = null; $loCur = null; $nextChange = null; $oldestCur = null; $chgInRange = 0;
foreach ($locations as $loc) {
    $lr = $byLoc[$loc] ?? []; usort($lr, function ($x, $y) { return [$x['StartDate'], $x['FuelPriceID']] <=> [$y['StartDate'], $y['FuelPriceID']]; });
    $c = null; $pv = null; $up = null; $lo = null; $hi = null; $nch = 0;
    foreach ($lr as $i => $r) {
        if ($r['StartDate'] <= $refDay) { $c = $r; $pv = $i > 0 ? $lr[$i - 1] : null; }   // the price in effect on the last day of the chosen dates
        elseif ($up === null) $up = $r;   // the first change after that day
        if (($to === '' || $r['StartDate'] <= $to) && ($from === '' || ($nextStart[$r['FuelPriceID']] ?? null) === null || $nextStart[$r['FuelPriceID']] > $from)) { $p = (float)$r['Price']; $lo = $lo === null ? $p : min($lo, $p); $hi = $hi === null ? $p : max($hi, $p); }
        if (($from === '' || $r['StartDate'] >= $from) && ($to === '' || $r['StartDate'] <= $to) && $i > 0) { $nch++; $dlt = (float)$r['Price'] - (float)$lr[$i - 1]['Price']; if ($biggest === null || abs($dlt) > abs($biggest['d'])) $biggest = ['d' => $dlt, 'loc' => $loc]; }
    }
    $chgInRange += $nch;
    foreach ($lr as $r) if (isset($currentIds[$r['FuelPriceID']])) { $pcur = (float)$r['Price']; if ($hiCur === null || $pcur > $hiCur['p']) $hiCur = ['p' => $pcur, 'loc' => $loc]; if ($loCur === null || $pcur < $loCur['p']) $loCur = ['p' => $pcur, 'loc' => $loc]; }
    foreach ($lr as $r) if ($r['StartDate'] > $today) { if ($nextChange === null || $r['StartDate'] < $nextChange['StartDate']) $nextChange = $r + ['Loc' => $loc]; break; }
    foreach ($lr as $r) if (isset($currentIds[$r['FuelPriceID']]) && ($oldestCur === null || $r['StartDate'] < $oldestCur['StartDate'])) $oldestCur = $r;
    $sum[$loc] = ['c' => $c, 'pv' => $pv, 'up' => $up, 'lo' => $lo, 'hi' => $hi, 'n' => $nch];
}
$curP = function ($loc) use ($sum) { return $sum[$loc]['c'] ? (float)$sum[$loc]['c']['Price'] : null; };
$days = function ($d) use ($today) { return (int)floor((strtotime($today) - strtotime($d)) / 86400); };
echo '<div class="stat-bar" id="fpStats" style="--n:10">' . $sT('Locations priced', count($locSeen) . ' of ' . count($locations), $missing > 0 ? 'amber' : '') . $sT('Prices on file', (string)count($rows)) . $sT('Current', (string)$nCur) . $sT('Upcoming', (string)$nUp) . $sT('Superseded', (string)$nOld)
   . $sT('Avg current price', $nCur ? '$' . number_format($curSum / $nCur, 4) : '-') . $sT('Latest change', $latestStart !== '' ? date('M j, Y', strtotime($latestStart)) : '-')
   . $sT('Highest current', $hiCur ? '$' . number_format($hiCur['p'], 4) : '-', '', $hiCur ? $hiCur['loc'] : '') . $sT('Lowest current', $loCur ? '$' . number_format($loCur['p'], 4) : '-', '', $loCur ? $loCur['loc'] : '')
   . $sT('Biggest move (range)', $biggest ? ($biggest['d'] > 0 ? '+' : '-') . '$' . number_format(abs($biggest['d']), 4) : 'none', $biggest && abs($biggest['d']) > 0 ? ($biggest['d'] > 0 ? 'flag' : '') : '', $biggest ? $biggest['loc'] : '') . '</div>';
?>
<script src="<?= BASE_URL ?>/assets/vendor/chart.umd.min.js"></script>
<style>
.yd-form { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; margin:4px 0 8px; padding:8px 12px; background:#f5f3ea; border:1px solid #d9d4c2; border-radius:8px; flex:none; }
.yd-form label { display:flex; flex-direction:column; gap:3px; font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#5d6575; font-weight:700; }
.yd-form input, .yd-form select { height:24px; box-sizing:border-box; padding:0 6px; border:1px solid #c9c4b3; border-radius:4px; font-size:13px; background:#fff; color:#1b2230; }
.yd-form input[type=number] { width:120px; text-align:right; }
.yd-btn { height:24px; padding:0 14px; border:0; border-radius:4px; background:#1f5fae; color:#fff; font-weight:700; cursor:pointer; } .yd-btn.alt { background:#e8e4d6; color:#1b2230; }
.yd-msg { font-size:12px; margin-left:6px; align-self:center; }
.yd-t { border-collapse:collapse; font-size:13px; width:100%; } .yd-t th, .yd-t td { padding:4px 10px; border-bottom:1px solid #e3dfd0; white-space:nowrap; } .yd-t th { text-align:left; font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#5d6575; position:sticky; top:0; background:#f7f5ee; z-index:2; }
.yd-t .n { text-align:right; } .yd-t .cur { color:#1f6b3b; font-weight:700; } .yd-t .up { color:#8a5a00; font-weight:700; } .yd-t .old { color:#7a8594; }
.yd-t a { color:#1f5fae; cursor:pointer; text-decoration:underline; margin-left:8px; }
#fpStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #fpStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #fpStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #fpStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;} #fpStats .stat .v small{font-size:10px; font-weight:600; color:#5d6575;}
@media (max-width:1500px){ #fpStats{grid-template-columns:repeat(auto-fit,minmax(130px,1fr)) !important;} #fpStats .stat .v{font-size:20px !important;} }
.fp-sum{flex:1 1 auto; min-height:0; overflow:hidden; display:flex; flex-direction:column; gap:8px;} .fp-sum .yd-t{font-size:12px; width:100%; flex:none;} .fp-sum .yd-t th, .fp-sum .yd-t td{padding:2px 8px;} .fp-sum .yd-t tbody td{vertical-align:middle;} .fp-2{display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1.5fr); gap:12px; flex:1 1 auto; min-height:0; overflow:hidden;} .fp-2 h4{margin:0 0 3px; font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:#5d6575;} .fp-2 .yd-t th{font-size:10px;} .fp-sum .yd-t th{position:static;}
.fp-spreads{display:flex; flex-wrap:wrap; gap:4px 6px; align-items:center; font-size:11.5px;} .fp-spreads .lbl{font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:#5d6575; margin-right:2px;} .fp-spreads .chip{background:#f5f3ea; border:1px solid #d9d4c2; border-radius:999px; padding:1px 9px; white-space:nowrap;}
.fp-flow{display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); grid-template-rows:repeat(2,minmax(0,1fr)); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;}
@media (max-width:1100px){ .fp-flow{grid-template-columns:minmax(0,1fr); grid-template-rows:none; grid-auto-rows:minmax(300px,auto); overflow:auto;} }
.fp-tile{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; min-height:0; min-width:0; overflow:hidden;}
.fp-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:20px; flex:none; position:relative;}
.fp-bar .sp{flex:1;} .fp-bar{height:28px !important; min-height:28px !important; box-sizing:border-box; margin:0 0 6px !important;} .fp-bar .fs-xb, .fp-bar #trendMetricGroup{height:24px; box-sizing:border-box; display:inline-flex; align-items:center; margin:0;} .fp-bar #trendMetricGroup{position:relative;} .fp-bar #trendMetricGroup .fs-xb{height:24px;}
.fs-xb{font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
.chart-wrap{position:relative; flex:1 1 0; min-height:0;} .chart-wrap canvas{position:absolute; inset:0; width:100% !important; height:100% !important;} .chart-empty{padding:20px; color:#5b6472;}
#trendMetricGroup{position:relative;} .columns-popover{position:absolute; top:26px; right:0; z-index:20; background:#fff; border:1px solid var(--line,#e1e6ef); border-radius:8px; box-shadow:0 6px 18px rgba(20,40,70,.18); padding:6px 8px; min-width:200px;} .columns-popover label{display:flex; align-items:center; gap:7px; font-size:12.5px; padding:3px 4px; font-weight:400; cursor:pointer;}
.table-wrap{flex:1 1 0; min-height:0; overflow:auto; border:1px solid var(--line,#e1e6ef); background:#fff;} .empty-state{padding:12px; color:#5b6472; margin:0;}
#priceTable{border-collapse:collapse; font-size:12.5px; width:100%;} #priceTable th, #priceTable td{padding:4px 8px; border-bottom:1px solid #e3dfd0; white-space:nowrap; text-align:left;} #priceTable th{position:sticky; top:0; z-index:2; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5d6575; cursor:pointer; user-select:none;} #priceTable .sort-arrow{font-size:9px; margin-left:3px;}
.rate-diff-pos{color:#9b2f2a;} .rate-diff-neg{color:#1f6b3b;}
#tEdit .table-fill{flex:1 1 0; min-height:0; overflow:auto; border:1px solid var(--line,#e1e6ef); background:#fff; max-height:none !important;}
.fp-flow.fp-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);} .fp-flow.fp-focus > .fp-tile:not(.fp-xl){display:none;} .fp-flow.fp-focus > .fp-xl{grid-column:1; grid-row:1;}
</style>
<div class="fp-flow" id="fpFlow">
<div class="fp-tile" id="tChart"><div class="fp-bar">Price trend<span class="sp"></span>
  <div id="trendMetricGroup"><button type="button" id="trendMetricBtn" class="fs-xb">Metrics&hellip;</button><div class="columns-popover" id="trendMetricPopover" style="display:none;"></div></div></div>
  <div class="chart-wrap"><div id="chartMessage" class="chart-empty" style="display:none;"></div><canvas id="priceChartCanvas"></canvas></div></div>
<div class="fp-tile" id="tSum"><div class="fp-bar">Summary by location &middot; <span style="font-weight:500;color:var(--ink-soft)">as of <?= h(date('M j, Y', strtotime($refDay))) ?></span><span class="sp"></span><a class="fs-xb" style="display:inline-flex; align-items:center; text-decoration:none; white-space:nowrap" href="<?= BASE_URL ?>/fuel/pricing/stations/" title="What outside suppliers charge at each station, and our purchases against it">External Stations</a></div>
<div class="fp-sum">
<table class="yd-t"><thead><tr><th>Location</th><th class="n" title="The price in effect on the last day of the chosen dates">Price</th><th title="When this price started">Since</th><th class="n" title="How long this price has been in effect">Days</th><th class="n" title="This price minus the one it replaced">Change</th><th class="n" title="Price changes that started inside the chosen dates">Changes</th><th title="The first price change after that day">Next change</th><th class="n" title="Lowest to highest price in effect in the chosen dates">Range</th></tr></thead><tbody>
<?php foreach ($sum as $loc => $x): $c = $x['c']; $pv = $x['pv']; $up = $x['up']; $ch = ($c && $pv) ? (float)$c['Price'] - (float)$pv['Price'] : null; ?>
<tr><td><?= h($loc) ?></td>
<?php if ($c): ?><td class="n"><b>$<?= h(number_format((float)$c['Price'], 4)) ?></b></td><td title="<?= $days($c['StartDate']) ?> days ago"><?= h(date(substr($c['StartDate'], 0, 4) === date('Y') ? 'M j' : 'M j, Y', strtotime($c['StartDate']))) ?></td>
<td class="n"><?= h((string)max(0, $days($c['StartDate']))) ?></td>
<td class="n" style="<?= $ch === null ? '' : ($ch > 0 ? 'color:#9b2f2a' : ($ch < 0 ? 'color:#1f6b3b' : '')) ?>"><?= $ch === null ? '' : h(($ch > 0 ? '+' : ($ch < 0 ? '-' : '')) . '$' . number_format(abs($ch), 4)) . ($pv && (float)$pv['Price'] > 0 ? ' (' . h(number_format($ch / (float)$pv['Price'] * 100, 1)) . '%)' : '') ?></td>
<?php else: ?><td class="n" colspan="4" style="color:#8a5a00">No price on this date</td><?php endif; ?>
<td class="n"><?= (int)$x['n'] ?></td>
<td><?= $up ? h(date('M j', strtotime($up['StartDate']))) . ' &rarr; $' . h(number_format((float)$up['Price'], 4)) : '' ?></td>
<td class="n"><?= $x['lo'] === null ? '' : '$' . h(number_format($x['lo'], 4)) . ($x['hi'] !== $x['lo'] ? ' &ndash; $' . h(number_format($x['hi'], 4)) : '') ?></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php $sp = [['FCA Weekly &minus; Branford', 'FCA Weekly', 'Branford Yard'], ['FCA Weekly &minus; Belleville', 'FCA Weekly', 'Belleville Yard'], ['Broker Yard &minus; Branford', 'Broker Yard', 'Branford Yard'], ['Broker Yard &minus; Belleville', 'Broker Yard', 'Belleville Yard'], ['Broker Cardlock &minus; FCA Weekly', 'Broker Cardlock', 'FCA Weekly']];
$ev = []; foreach ($byLoc as $lc => $lr) { usort($lr, function ($x, $y) { return [$x['StartDate'], $x['FuelPriceID']] <=> [$y['StartDate'], $y['FuelPriceID']]; }); foreach ($lr as $i => $r) if ($i > 0 && $r['StartDate'] <= $refDay && $r['StartDate'] !== $lr[$i - 1]['StartDate']) $ev[] = ['d' => $r['StartDate'], 'loc' => $lc, 'from' => (float)$lr[$i - 1]['Price'], 'to' => (float)$r['Price']]; }
usort($ev, function ($x, $y) { return [$y['d'], $x['loc']] <=> [$x['d'], $y['loc']]; }); $ev = array_slice($ev, 0, 4);
$colr = function ($d) { return $d > 0 ? 'color:#9b2f2a' : ($d < 0 ? 'color:#1f6b3b' : ''); }; ?>
<div class="fp-2">
<div><h4>Spread between prices (as of <?= h(date('M j', strtotime($refDay))) ?>)</h4>
<table class="yd-t"><thead><tr><th>Pair</th><th class="n">Spread</th><th class="n">%</th></tr></thead><tbody>
<?php foreach ($sp as [$lbl, $x1, $x2]): $p1 = $curP($x1); $p2 = $curP($x2); if ($p1 === null || $p2 === null) continue; $d = $p1 - $p2; ?>
<tr><td><?= $lbl ?></td><td class="n" style="<?= $colr($d) ?>"><?= h(($d > 0 ? '+' : ($d < 0 ? '-' : '')) . '$' . number_format(abs($d), 4)) ?></td><td class="n" style="<?= $colr($d) ?>"><?= $p2 > 0 ? h(number_format($d / $p2 * 100, 1)) . '%' : '' ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<div><h4>Latest price changes (up to as-of date)</h4>
<table class="yd-t"><thead><tr><th>Date</th><th>Location</th><th class="n">From</th><th class="n">To</th><th class="n">Change</th></tr></thead><tbody>
<?php foreach ($ev as $e): $d = $e['to'] - $e['from']; ?>
<tr><td><?= h(date('M j, Y', strtotime($e['d']))) ?></td><td><?= h($e['loc']) ?></td><td class="n">$<?= h(number_format($e['from'], 4)) ?></td><td class="n">$<?= h(number_format($e['to'], 4)) ?></td><td class="n" style="<?= $colr($d) ?>"><?= h(($d > 0 ? '+' : ($d < 0 ? '-' : '')) . '$' . number_format(abs($d), 4)) ?></td></tr>
<?php endforeach; if (!$ev): ?><tr><td colspan="5" style="color:#8a5a00">No price changes on file</td></tr><?php endif; ?>
</tbody></table></div>
</div></div></div>
<div class="fp-tile" id="tHist"><div class="fp-bar">Price history<span class="sp"></span></div>
  <div class="table-wrap"><table id="priceTable"><thead><tr id="priceTableHeadRow">
    <th data-sort-key="start">Start date<span class="sort-arrow"></span></th><th data-sort-key="brantfordYard">Branford Yard<span class="sort-arrow"></span></th><th data-sort-key="bellevilleYard">Belleville Yard<span class="sort-arrow"></span></th>
    <th data-sort-key="fcaWeekly" title="FCA Weekly">FCA Wk.<span class="sort-arrow"></span></th><th data-sort-key="fcaTl" title="FCA fuel surcharge %, truckload (10,000 to 54,999 lb), for that FCA week">TL %<span class="sort-arrow"></span></th><th data-sort-key="fcaHeavy" title="FCA fuel surcharge %, heavy truckload (55,000 lb or more)">Hvy TL %<span class="sort-arrow"></span></th><th data-sort-key="fcaLtl" title="FCA fuel surcharge %, less than truckload (under 10,000 lb)">LTL %<span class="sort-arrow"></span></th><th data-sort-key="fcaBrantfordDiff" title="FCA minus Branford">FCA &minus; Bra.<span class="sort-arrow"></span></th><th data-sort-key="fcaBellevilleDiff" title="FCA minus Belleville">FCA &minus; Bel.<span class="sort-arrow"></span></th>
    <th data-sort-key="brokerYard">Broker Yard<span class="sort-arrow"></span></th><th data-sort-key="brokerCardlock">Broker Cardlock<span class="sort-arrow"></span></th>
    <th data-sort-key="brokerYardBrantfordDiff" title="Broker Yard minus Branford">B.Yd &minus; Bra.<span class="sort-arrow"></span></th><th data-sort-key="brokerYardBellevilleDiff" title="Broker Yard minus Belleville">B.Yd &minus; Bel.<span class="sort-arrow"></span></th><th data-sort-key="brokerCardlockDiff" title="Broker Cardlock minus FCA">B.Card &minus; FCA<span class="sort-arrow"></span></th>
    <th data-sort-key="status">Status<span class="sort-arrow"></span></th></tr></thead><tbody id="priceTableBody"></tbody></table></div></div>
<div class="fp-tile" id="tEdit"><div class="fp-bar">Edit prices<span class="sp"></span></div>
<form class="yd-form" id="fpForm" autocomplete="off">
    <input type="hidden" id="fpId" value="">
    <label>Start date<input type="date" id="fpStart" value="<?= h($today) ?>"></label>
    <label>Location<select id="fpLoc"><?php foreach ($locations as $loc): ?><option value="<?= h($loc) ?>"><?= h($loc) ?></option><?php endforeach; ?></select></label>
    <label>Price ($/L)<input type="number" id="fpPrice" step="0.0001" min="0" max="9.9999" placeholder="0.0000" inputmode="decimal"></label>
    <button type="submit" class="yd-btn" id="fpSave">Save price</button><button type="button" class="yd-btn alt" id="fpCancel" style="display:none">Cancel edit</button>
    <span class="yd-msg" id="fpMsg"></span>
</form>
<?php if ($shown): ?>
<div class="table-fill"><table class="yd-t" id="fpTable">
<thead><tr><th>Start date</th><th>Location</th><th class="n">Price ($/L)</th><th>Status</th><th title="The next price for this location starts on this date">Until</th><th></th></tr></thead>
<tbody>
<?php foreach ($shown as $r): $isCurrent = isset($currentIds[$r['FuelPriceID']]); $isUp = $r['StartDate'] > $today; $nx = $nextStart[$r['FuelPriceID']] ?? null; ?>
<tr data-id="<?= h($r['FuelPriceID']) ?>" data-start="<?= h($r['StartDate']) ?>" data-loc="<?= h($r['Location']) ?>" data-price="<?= h(number_format((float)$r['Price'], 4, '.', '')) ?>">
    <td><?= h($fd($r['StartDate'])) ?></td><td><?= h($r['Location']) ?></td><td class="n"><?= h(number_format((float)$r['Price'], 4)) ?></td>
    <td class="<?= $isCurrent ? 'cur' : ($isUp ? 'up' : 'old') ?>"><?= $isCurrent ? 'Current' : ($isUp ? 'Upcoming' : 'Superseded') ?></td>
    <td><?= $nx ? h($fd($nx)) : '' ?></td>
    <td><a class="fpEdit">Edit</a><a class="fpDel">Delete</a></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php elseif (count($rows) === 0): ?><p class="empty-state">No fuel prices yet -- use the form above to add the first one.</p>
<?php else: ?><p class="empty-state">No prices were in effect for these dates.</p><?php endif; ?>
</div>
</div>
<script>
(function () {
  "use strict";
  var SAVE = <?= json_encode(BASE_URL . '/fuel/pricing/save.php') ?>;
  var $ = function (i) { return document.getElementById(i); };
  var idEl = $("fpId"), st = $("fpStart"), lc = $("fpLoc"), pr = $("fpPrice"), msg = $("fpMsg"), cancel = $("fpCancel");
  function say(t, bad) { msg.textContent = t; msg.style.color = bad ? "#9b2f2a" : "#1f6b3b"; }
  function post(data, ok) {
    fetch(SAVE, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: new URLSearchParams(data).toString() })
      .then(function (r) { return r.json().catch(function () { return { success: false, error: "Could not save" }; }); })
      .then(function (j) { if (j.success) ok(); else say(j.error || "Could not save", true); })
      .catch(function () { say("Could not save", true); });
  }
  function reset() { idEl.value = ""; pr.value = ""; cancel.style.display = "none"; $("fpSave").textContent = "Save price"; }
  cancel.addEventListener("click", function () { reset(); say("", false); });
  $("fpForm").addEventListener("submit", function (e) {
    e.preventDefault(); var p = parseFloat(pr.value);
    if (!st.value || pr.value === "") { say("Enter a start date and a price", true); return; }
    if (isNaN(p) || p < 0 || p > 9.9999) { say("The price must be between 0 and 9.9999", true); return; }
    say("Saving...", false);
    post({ id: idEl.value, start: st.value, location: lc.value, price: pr.value }, function () { say("Saved", false); location.reload(); });
  });
  var tb = $("fpTable");
  if (tb) tb.addEventListener("click", function (e) {
    var tr = e.target.closest("tr[data-id]"); if (!tr) return;
    if (e.target.classList.contains("fpEdit")) { idEl.value = tr.getAttribute("data-id"); st.value = tr.getAttribute("data-start"); lc.value = tr.getAttribute("data-loc"); pr.value = tr.getAttribute("data-price"); cancel.style.display = ""; $("fpSave").textContent = "Update price"; say("Editing - change the price or date and press Update price", false); pr.focus(); }
    if (e.target.classList.contains("fpDel")) { if (confirm("Remove this price? This can't be undone.")) post({ action: "delete", id: tr.getAttribute("data-id") }, function () { location.reload(); }); }
  });
})();
</script>
<script>
(function () {
  "use strict";
  var ALL_ROWS = <?= json_encode($chartData) ?>;
  var FILTER_FROM = <?= json_encode($from !== '' ? $from : '2000-01-01') ?>, FILTER_TO = <?= json_encode($to !== '' ? $to : '9999-12-31') ?>;
  var currentLocation = <?= json_encode($locSel !== '' ? $colFor[$locSel] : 'all') ?>;
  var chartInstance = null;
  function todayStr(){ return new Date().toISOString().slice(0, 10); }
  // Location filter -- "All Locations" is every price change with every location's rate in
  // effect (the pivot built server-side). Picking one location keeps only the dates THAT
  // location's price changed, blanks every other location's rate, and re-derives each row's
  // end date from that location's own next change (so Status/Current is right per location).
  var LOCATION_KEYS = ['bellevilleYard', 'brantfordYard', 'fcaPrice', 'fcaWeekly', 'brokerYard', 'brokerCardlock'];
  function sourceRows(){
    if (currentLocation === 'all') return ALL_ROWS;
    var mine = ALL_ROWS.filter(function (r) { return r.changed.indexOf(currentLocation) !== -1; });
    return mine.map(function (r, i) {
      var copy = { start: r.start, changed: r.changed };
      LOCATION_KEYS.forEach(function (k) { copy[k] = (k === currentLocation) ? r[k] : null; });
      if (i + 1 < mine.length) {
        var d = new Date(mine[i + 1].start + 'T00:00:00Z');
        d.setUTCDate(d.getUTCDate() - 1);
        copy.end = d.toISOString().slice(0, 10);
      } else {
        copy.end = '9999-12-31';
      }
      return copy;
    });
  }

  // A price period "falls within" the selected range if it overlaps it at all --
  // matches how a reader would expect "2023" to include a period that started in
  // Dec 2022 and ran into Jan 2023, not just periods fully contained in the year.
  function rowsInRange(start, end){
    return sourceRows().filter(function (r) { return r.start <= end && start <= r.end; });
  }

  // Signed rate difference between a broker price and the rate it's compared against --
  // null (not 0) whenever either side isn't set for that period, so a period missing one
  // of the two reads as "can't tell" rather than "no difference". 4-decimal precision,
  // same as the raw per-gallon rates themselves (these are rate diffs, not dollar
  // totals, so they don't follow the Fuel Summary Report's 2-decimal cost-diff format).
  function rateDiff(a, b){
    if (a === null || b === null) return null;
    return a - b;
  }
  function fmtRateDiff(diff){
    if (diff === null) return '&mdash;';
    var amount = '$' + Math.abs(diff).toFixed(4);
    if (diff > 0) return '<span class="rate-diff-pos">+' + amount + '</span>';
    if (diff < 0) return '<span class="rate-diff-neg">&minus;' + amount + '</span>';
    return amount;
  }

  function monthLabel(dateStr){
    var parts = dateStr.split('-');
    var d = new Date(Date.UTC(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, 1));
    return d.toLocaleString('en-US', { month: 'short', year: 'numeric', timeZone: 'UTC' });
  }

  // =====================================================================
  // Price Trend metric picker -- same idea as the Fuel Summary Report's Trend Chart
  // "Metrics..." checkbox popover: a fixed list of possible lines, a Set of which are
  // currently checked, and a popover of checkboxes to toggle them. Only metrics with at
  // least one real value SOMEWHERE in the full history are offered at all (checking a
  // box for a rate that's never been set anywhere wouldn't do anything), computed once
  // against ALL_ROWS rather than the currently-filtered rows so the checklist itself
  // doesn't change shape as the date filter changes.
  // =====================================================================
  var TREND_METRICS = [
    { key: 'brantfordYard', label: 'Branford Yard', color: '#e8964a', getVal: function (r) { return r.brantfordYard; } },
    { key: 'bellevilleYard', label: 'Belleville Yard', color: '#b5651d', getVal: function (r) { return r.bellevilleYard; } },
    { key: 'fcaWeekly', label: 'FCA Weekly', color: '#12233d', getVal: function (r) { return r.fcaWeekly; } },
    { key: 'fcaPrice', label: 'FCA Monthly', color: '#6b7fa3', getVal: function (r) { return r.fcaPrice; } },
    { key: 'fcaBrantfordDiff', label: 'FCA − Branford', color: '#2a78d6', getVal: function (r) { return rateDiff(r.fcaWeekly, r.brantfordYard); }, isDiff: true },
    { key: 'fcaBellevilleDiff', label: 'FCA − Belleville', color: '#5aa0e6', getVal: function (r) { return rateDiff(r.fcaWeekly, r.bellevilleYard); }, isDiff: true },
    { key: 'brokerYard', label: 'Broker Yard', color: '#1baf7a', getVal: function (r) { return r.brokerYard; } },
    { key: 'brokerCardlock', label: 'Broker Cardlock', color: '#e87ba4', getVal: function (r) { return r.brokerCardlock; } },
    { key: 'brokerYardBrantfordDiff', label: 'Broker Yard − Branford', color: '#eda100', getVal: function (r) { return rateDiff(r.brokerYard, r.brantfordYard); }, isDiff: true },
    { key: 'brokerYardBellevilleDiff', label: 'Broker Yard − Belleville', color: '#c98a14', getVal: function (r) { return rateDiff(r.brokerYard, r.bellevilleYard); }, isDiff: true },
    { key: 'brokerCardlockDiff', label: 'Broker Cardlock − FCA', color: '#4a3aa7', getVal: function (r) { return rateDiff(r.brokerCardlock, r.fcaWeekly); }, isDiff: true },
    // FCA fuel surcharge %, on its own right-hand axis (isPct). Offered in the list but
    // not ticked by default, so the chart keeps showing dollars per litre until asked.
    { key: 'fcaTl', label: 'FCA TL %', color: '#0f766e', getVal: function (r) { return r.fcaTl; }, isPct: true },
    { key: 'fcaHeavy', label: 'FCA Heavy TL %', color: '#7c3aed', getVal: function (r) { return r.fcaHeavy; }, isPct: true },
    { key: 'fcaLtl', label: 'FCA LTL %', color: '#b45309', getVal: function (r) { return r.fcaLtl; }, isPct: true },
  ];
  var AVAILABLE_METRICS = [];
  var trendSelectedMetrics = new Set();
  // Recomputed whenever the Location filter changes (a metric is offered only if the
  // current location view has at least one real value for it). Default selection: every
  // available metric.
  function updateAvailableMetrics(){
    var rows = sourceRows();
    AVAILABLE_METRICS = TREND_METRICS.filter(function (m) {
      return rows.some(function (r) { return m.getVal(r) !== null; });
    });
    trendSelectedMetrics = new Set(AVAILABLE_METRICS.filter(function (m) { return !m.isPct; }).map(function (m) { return m.key; }));
  }
  updateAvailableMetrics();
  var lastRenderedRows = [];

  function renderTrendMetricPopover(){
    var pop = document.getElementById('trendMetricPopover');
    pop.innerHTML = AVAILABLE_METRICS.map(function (m) {
      var checked = trendSelectedMetrics.has(m.key) ? ' checked' : '';
      return '<label><input type="checkbox" data-trend-metric-key="' + m.key + '"' + checked + '>' +
        '<span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:' + m.color + ';flex-shrink:0;"></span>' +
        m.label + '</label>';
    }).join('');
  }
  document.getElementById('trendMetricBtn').addEventListener('click', function (e) {
    e.stopPropagation();
    var pop = document.getElementById('trendMetricPopover');
    pop.style.display = pop.style.display === 'none' ? 'block' : 'none';
  });
  document.getElementById('trendMetricPopover').addEventListener('change', function (e) {
    var key = e.target.dataset.trendMetricKey;
    if (!key) return;
    if (e.target.checked) trendSelectedMetrics.add(key); else trendSelectedMetrics.delete(key);
    renderChart(lastRenderedRows);
  });
  document.addEventListener('click', function (e) {
    var group = document.getElementById('trendMetricGroup');
    if (!group.contains(e.target)) document.getElementById('trendMetricPopover').style.display = 'none';
  });

  function renderChart(rows){
    lastRenderedRows = rows;
    var canvas = document.getElementById('priceChartCanvas');
    var msgEl = document.getElementById('chartMessage');

    if (typeof Chart === 'undefined') {
      msgEl.textContent = 'Chart library failed to load (Chart.js from cdnjs.cloudflare.com) -- check that your network/firewall allows that CDN, then reload the page.';
      msgEl.style.display = 'block';
      canvas.style.display = 'none';
      return;
    }

    if (chartInstance) { chartInstance.destroy(); chartInstance = null; }

    if (rows.length === 0) {
      msgEl.textContent = 'No fuel prices in this date range.';
      msgEl.style.display = 'block';
      canvas.style.display = 'none';
      return;
    }
    msgEl.style.display = 'none';
    canvas.style.display = '';

    var labels = rows.map(function (r) { return monthLabel(r.start); });
    var activeMetrics = AVAILABLE_METRICS.filter(function (m) { return trendSelectedMetrics.has(m.key); });
    if (!activeMetrics.length) {
      msgEl.textContent = 'Select at least one metric (top right of the chart) to see a trend.';
      msgEl.style.display = 'block';
      canvas.style.display = 'none';
      return;
    }
    // A legend only earns its place once there are 2+ series to tell apart -- Yard
    // Price alone (the common case before any other rates are picked) doesn't need one.
    var hasAnySecondary = activeMetrics.length > 1;

    // Null points leave a gap in a line (spanGaps defaults to false) rather than
    // drawing through periods where that rate (or, for a diff line, one side of it)
    // wasn't set. Diff lines are dashed so they read as a derived comparison rather
    // than another raw rate, even though they share the same $ axis as the rest.
    var datasets = activeMetrics.map(function (m) {
      return {
        label: m.label,
        // Price holds for the whole date range rather than varying continuously,
        // so a stepped line represents it more honestly than an interpolated one.
        data: rows.map(function (r) { return m.getVal(r); }),
        borderColor: m.color,
        backgroundColor: m.color,
        borderWidth: 2,
        borderDash: m.isDiff ? [5, 3] : undefined,
        pointRadius: rows.length > 40 ? 0 : 2,
        pointHoverRadius: 5,
        stepped: true,
        tension: 0,
        isDiff: !!m.isDiff,
        isPct: !!m.isPct,
        yAxisID: m.isPct ? 'y2' : 'y',
      };
    });

    try {
      chartInstance = new Chart(canvas, {
        type: 'line',
        data: {
          labels: labels,
          datasets: datasets,
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          interaction: { mode: 'index', intersect: false },
          plugins: {
            // A legend only earns its place once there are 2+ series to tell apart --
            // Yard Price alone (the common case before any other rates exist) doesn't need one.
            legend: { display: hasAnySecondary, position: 'top', labels: { boxWidth: 12, font: { size: 11 } } },
            tooltip: {
              callbacks: {
                label: function (ctx) {
                  if (ctx.parsed.y === null || ctx.parsed.y === undefined) return ctx.dataset.label + ': no data';
                  // Diff lines can be negative -- sign goes before the $, not inside it
                  // ("-$0.0500", not "$-0.0500"), matching fmtRateDiff()'s table formatting.
                  if (ctx.dataset.isPct) return ctx.dataset.label + ': ' + Number(ctx.parsed.y).toFixed(1) + '%';
                  if (ctx.dataset.isDiff) {
                    var v = ctx.parsed.y;
                    return ctx.dataset.label + ': ' + (v < 0 ? '-$' : '$') + Math.abs(v).toFixed(4);
                  }
                  return ctx.dataset.label + ': $' + ctx.parsed.y.toFixed(4);
                },
              },
            },
          },
          scales: {
            x: { grid: { color: '#efece2' }, ticks: { color: '#6b7686', font: { size: 10 }, maxRotation: 0, autoSkip: true } },
            y: { grid: { color: '#efece2' }, ticks: { color: '#6b7686', font: { size: 10 }, callback: function (v) { return '$' + Number(v).toFixed(2); } } },
            y2: { display: datasets.some(function (d) { return d.isPct; }), position: 'right', grid: { drawOnChartArea: false }, ticks: { color: '#6b7686', font: { size: 10 }, callback: function (v) { return Number(v).toFixed(0) + '%'; } }, title: { display: true, text: 'FCA surcharge %', color: '#6b7686', font: { size: 10 } } },
          },
        },
      });
    } catch (err) {
      console.error(err);
      msgEl.textContent = 'Chart failed to render: ' + err.message;
      msgEl.style.display = 'block';
      canvas.style.display = 'none';
    }
  }

  // =====================================================================
  // Table sorting -- click a header to sort by that column; click it again to flip
  // direction. One value-getter per sortable column (the raw rate for a price column,
  // the same rateDiff() used in the cells for a diff column, and a Current/Upcoming/
  // Expired rank for Status) so the comparator stays generic. Nulls (a rate that isn't
  // set for that period) always sort to the bottom regardless of direction, rather than
  // jumping to the top on a descending sort, since "unset" isn't a high or low value.
  // =====================================================================
  var SORT_VALUE_GETTERS = {
    start: function (r) { return r.start; },
    brantfordYard: function (r) { return r.brantfordYard; },
    bellevilleYard: function (r) { return r.bellevilleYard; },
    fcaWeekly: function (r) { return r.fcaWeekly; },
    fcaTl: function (r) { return r.fcaTl; },
    fcaHeavy: function (r) { return r.fcaHeavy; },
    fcaLtl: function (r) { return r.fcaLtl; },
    fcaBrantfordDiff: function (r) { return rateDiff(r.fcaWeekly, r.brantfordYard); },
    fcaBellevilleDiff: function (r) { return rateDiff(r.fcaWeekly, r.bellevilleYard); },
    brokerYard: function (r) { return r.brokerYard; },
    brokerCardlock: function (r) { return r.brokerCardlock; },
    brokerYardBrantfordDiff: function (r) { return rateDiff(r.brokerYard, r.brantfordYard); },
    brokerYardBellevilleDiff: function (r) { return rateDiff(r.brokerYard, r.bellevilleYard); },
    brokerCardlockDiff: function (r) { return rateDiff(r.brokerCardlock, r.fcaWeekly); },
    status: function (r) {
      var today = todayStr();
      if (r.start > today) return 1; // Upcoming
      if (r.start <= today && today <= r.end) return 0; // Current
      return 2; // Expired
    },
  };
  // Default matches the table's original fixed order: newest period first.
  var sortState = { key: 'start', dir: 'desc' };
  var lastTableRows = [];

  function sortRows(rows){
    var getVal = SORT_VALUE_GETTERS[sortState.key];
    var dir = sortState.dir === 'desc' ? -1 : 1;
    return rows.slice().sort(function (a, b) {
      var va = getVal(a), vb = getVal(b);
      if (va === null && vb === null) return 0;
      if (va === null) return 1; // nulls last, either direction
      if (vb === null) return -1;
      if (va < vb) return -1 * dir;
      if (va > vb) return 1 * dir;
      return 0;
    });
  }

  document.getElementById('priceTableHeadRow').addEventListener('click', function (e) {
    var th = e.target.closest('th[data-sort-key]');
    if (!th) return;
    var key = th.dataset.sortKey;
    if (sortState.key === key) {
      sortState.dir = sortState.dir === 'asc' ? 'desc' : 'asc';
    } else {
      sortState.key = key;
      sortState.dir = 'asc';
    }
    renderTable(lastTableRows);
  });

  function updateSortIndicators(){
    var ths = document.querySelectorAll('#priceTableHeadRow th[data-sort-key]');
    ths.forEach(function (th) {
      var active = th.dataset.sortKey === sortState.key;
      th.classList.toggle('sorted', active);
      th.querySelector('.sort-arrow').textContent = active ? (sortState.dir === 'asc' ? '▲' : '▼') : '';
    });
  }

  function renderTable(rows){
    lastTableRows = rows;
    var tbody = document.getElementById('priceTableBody');
    if (rows.length === 0) {
      tbody.innerHTML = '';
      document.getElementById('priceTable').style.display = 'none';
      var wrap = document.querySelector('.table-wrap');
      if (!wrap.querySelector('.empty-state')) {
        var p = document.createElement('p');
        p.className = 'empty-state';
        p.textContent = 'No fuel prices in this date range.';
        wrap.appendChild(p);
      }
      return;
    }
    var existingEmpty = document.querySelector('.table-wrap .empty-state');
    if (existingEmpty) existingEmpty.remove();
    document.getElementById('priceTable').style.display = '';

    var today = todayStr();
    var sorted = sortRows(rows);
    updateSortIndicators();
    tbody.innerHTML = sorted.map(function (r) {
      var isCurrent = r.start <= today && today <= r.end;
      var isUpcoming = r.start > today;
      var cls = isCurrent ? 'pill-success' : (isUpcoming ? 'pill-nodata' : 'pill-unknown');
      var label = isCurrent ? 'Current' : (isUpcoming ? 'Upcoming' : 'Superseded');
      function rate(v) { return v !== null ? '$' + v.toFixed(4) : '—'; }
      function pctv(v) { return v !== null && v !== undefined ? v.toFixed(1) + '%' : '—'; }
      return '<tr>' +
        '<td>' + r.start + '</td>' +
        '<td>' + rate(r.brantfordYard) + '</td>' +
        '<td>' + rate(r.bellevilleYard) + '</td>' +
        '<td>' + rate(r.fcaWeekly) + '</td>' +
        '<td>' + pctv(r.fcaTl) + '</td><td>' + pctv(r.fcaHeavy) + '</td><td>' + pctv(r.fcaLtl) + '</td>' +
        '<td>' + fmtRateDiff(rateDiff(r.fcaWeekly, r.brantfordYard)) + '</td>' +
        '<td>' + fmtRateDiff(rateDiff(r.fcaWeekly, r.bellevilleYard)) + '</td>' +
        '<td>' + rate(r.brokerYard) + '</td>' +
        '<td>' + rate(r.brokerCardlock) + '</td>' +
        '<td>' + fmtRateDiff(rateDiff(r.brokerYard, r.brantfordYard)) + '</td>' +
        '<td>' + fmtRateDiff(rateDiff(r.brokerYard, r.bellevilleYard)) + '</td>' +
        '<td>' + fmtRateDiff(rateDiff(r.brokerCardlock, r.fcaWeekly)) + '</td>' +
        '<td><span class="pill ' + cls + '"><span class="pill-dot"></span>' + label + '</span></td>' +
        '</tr>';
    }).join('');
    hideEmptyColumns();
  }

  // With a single location picked, every other location's columns (and the diffs that need
  // them) are all "—" -- hide any column with no value in the rows shown. "All Locations"
  // always shows every column, as before.
  function hideEmptyColumns(){
    var headCells = document.querySelectorAll('#priceTableHeadRow th');
    var bodyRows = document.querySelectorAll('#priceTableBody tr');
    headCells.forEach(function (th, i) {
      var hide = false;
      if (currentLocation !== 'all' && th.dataset.sortKey !== 'start' && th.dataset.sortKey !== 'status') {
        hide = Array.prototype.every.call(bodyRows, function (tr) { return tr.children[i].textContent.trim() === '—'; });
      }
      th.style.display = hide ? 'none' : '';
      Array.prototype.forEach.call(bodyRows, function (tr) { tr.children[i].style.display = hide ? 'none' : ''; });
    });
  }


  function applyDateRange(start, end){
    var rows = rowsInRange(start, end);
    renderChart(rows);
    renderTable(rows);
  }
  updateAvailableMetrics();
  renderTrendMetricPopover();
  applyDateRange(FILTER_FROM, FILTER_TO);
})();
</script>
<script>(function () { var f = document.getElementById("fpRange"); if (f) Array.prototype.forEach.call(f.querySelectorAll("input, select"), function (i) { i.addEventListener("change", function () { f.submit(); }); }); })();</script>
<script>(function () {   // each tile has an Expand button (as on Fill-ups); a filter change reloads the page and keeps the tile expanded
  var flow = document.getElementById("fpFlow"), tiles = Array.prototype.slice.call(flow.querySelectorAll(".fp-tile"));
  tiles.forEach(function (t) {
    var bar = t.querySelector(".fp-bar"), b = document.createElement("button"); b.type = "button"; b.className = "fs-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !t.classList.contains("fp-xl");
      tiles.forEach(function (o) { o.classList.remove("fp-xl"); o.querySelector(".fs-xb:last-child").textContent = "Expand"; });
      if (on) { t.classList.add("fp-xl"); b.textContent = "Collapse"; } flow.classList.toggle("fp-focus", on);
      try { sessionStorage.setItem("fpXl", on ? t.id : ""); } catch (e) { } });
    bar.appendChild(b); });
  try { var xs = sessionStorage.getItem("fpXl"); if (xs && document.getElementById(xs)) document.getElementById(xs).querySelector(".fp-bar > .fs-xb:last-child").click(); } catch (e) { }
})();</script>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
