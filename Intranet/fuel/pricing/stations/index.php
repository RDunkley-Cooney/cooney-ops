<?php
$pageTitle = 'Ultramar Station Prices';
/**
 * Fuel Reporting > Fuel Pricing > Ultramar stations: what Ultramar charges per litre at each Ontario / Quebec station on a day (dbo.vFuelStationPrice),
 * and each purchase against that price (dbo.vFuelPriceCheck). From Ultramar's price report, through report_ro. Read only.
 * Same access as Fuel Pricing. Our own rates (dbo.FuelPrice: broker chargeback, broker pay, surcharges) are on that page and are not touched by these.
 */
require __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/fuel-table.php';
require_page_access('fuel-pricing');
$isD = function ($v) { return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]); };
$provs = ['' => 'Ontario and Quebec', 'ON' => 'Ontario', 'QC' => 'Quebec'];
$prov = isset($_GET['prov']) && is_string($_GET['prov']) && isset($provs[$_GET['prov']]) ? $_GET['prov'] : '';
$prods = ['Diesel' => 'Diesel', 'DEF' => 'DEF'];
$prod = isset($_GET['prod']) && is_string($_GET['prod']) && isset($prods[$_GET['prod']]) ? $_GET['prod'] : 'Diesel';

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / <a href="' . BASE_URL . '/fuel/pricing/">Fuel Pricing</a> / Ultramar Stations';
require __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/fuel-shell.php';
fuel_shell_start('fuel-pricing');
fuel_shell_loading();
$err = ''; $rows = []; $prev = []; $fills = []; $used = []; $first = ''; $last = ''; $day = '';
try {
    $pdo = get_pdo();
    $b = $pdo->query("SELECT CONVERT(varchar(10), MIN(PriceDate), 120) AS D1, CONVERT(varchar(10), MAX(PriceDate), 120) AS D2 FROM dbo.FuelStationPrice")->fetch(PDO::FETCH_ASSOC);
    $first = (string)($b['D1'] ?? ''); $last = (string)($b['D2'] ?? '');
    $day = $isD($_GET['d'] ?? null) ? $_GET['d'] : ($last !== '' ? $last : date('Y-m-d'));
    $st = $pdo->prepare("SELECT Site, SiteName, Province, BilledPrice, BilledBeforeSalesTax, CONVERT(varchar(10), BilledFrom, 120) AS BilledFrom FROM dbo.vFuelStationPrice
        WHERE Supplier = 'Ultramar' AND PriceDate = CAST(:d AS date) AND ProductName = :p AND BilledPrice IS NOT NULL ORDER BY BilledPrice, SiteName");
    $st->execute([':d' => $day, ':p' => $prod]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {   // the price billed the day before the one these come from (Sunday and Monday carry Saturday's)
        $st = $pdo->prepare("SELECT Site, BilledPrice FROM dbo.vFuelStationPrice WHERE Supplier = 'Ultramar' AND PriceDate = CAST(:d AS date) AND ProductName = :p AND BilledPrice IS NOT NULL");
        $st->execute([':d' => date('Y-m-d', strtotime($rows[0]['BilledFrom'] . ' -1 day')), ':p' => $prod]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $prev[trim((string)$r['Site'])] = (float)$r['BilledPrice'];
    }
    $st = $pdo->prepare("SELECT CONVERT(varchar(19), TransDateTime, 120) AS T, RIGHT(CardNumber, 4) AS Card, VehicleNumber, ProductType, Litres, Amount, Site, SiteName, Province, ListPrice, PaidPrice, Diff, PriceStatus
        FROM dbo.vFuelPriceCheck WHERE TransDate BETWEEN DATEADD(day, -29, CAST(:d1 AS date)) AND CAST(:d2 AS date) ORDER BY TransDateTime DESC");
    $st->execute([':d1' => $day, ':d2' => $day]);
    $fills = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $err = 'The station prices could not be read: ' . safe_err($e); }
foreach ($fills as $r) if ($r['ProductType'] === $prod) { $k = trim((string)$r['Site']); $used[$k] = ($used[$k] ?? 0) + 1; }
$by = ['ON' => [], 'QC' => []]; foreach ($rows as $r) $by[trim((string)$r['Province'])][] = (float)$r['BilledPrice'];
if ($prov !== '') {
    $rows = array_values(array_filter($rows, function ($r) use ($prov) { return trim((string)$r['Province']) === $prov; }));
    $fills = array_values(array_filter($fills, function ($r) use ($prov) { return trim((string)$r['Province']) === $prov; }));
}
$off = array_values(array_filter($fills, function ($r) { return $r['PriceStatus'] !== 'Match'; })); $net = 0.0; foreach ($off as $r) $net += (float)$r['Diff'];
usort($fills, function ($x, $y) { return [$x['PriceStatus'] === 'Match', $y['T']] <=> [$y['PriceStatus'] === 'Match', $x['T']]; });   // the ones to look at first
$opt = function ($list, $sel) { $o = ''; foreach ($list as $k => $l) $o .= '<option value="' . h($k) . '"' . ((string)$k === $sel ? ' selected' : '') . '>' . h($l) . '</option>'; return $o; };
$ctl = '<form method="get" id="spForm" class="dbx-ctl"><a class="sp-tab" href="' . BASE_URL . '/fuel/pricing/">Our prices</a><span class="sp-tab on">Ultramar stations</span>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="d" aria-label="Day" value="' . h($day) . '"' . ($first !== '' ? ' min="' . h($first) . '" max="' . h($last) . '"' : '') . '>'
     . '<select name="prov" class="month-select" aria-label="Province">' . $opt($provs, $prov) . '</select><select name="prod" class="month-select" aria-label="Product">' . $opt($prods, $prod) . '</select></form>';
fuel_shell_loaded();
fuel_shell_head('Station Prices', $ctl);
$usd = function ($v) { return '$' . number_format((float)$v, 4); };
$sgn = function ($v, $n) { return ($v > 0 ? '+' : ($v < 0 ? '-' : '')) . '$' . number_format(abs($v), $n); };
$long = function ($d) { return date('D, M j, Y', strtotime($d)); };
$bar = [];
foreach (['ON' => 'Ontario', 'QC' => 'Quebec'] as $k => $l) if (($prov === '' || $prov === $k) && $by[$k]) { $bar[] = ["$l lowest", $usd(min($by[$k])), '']; $bar[] = ["$l average", $usd(array_sum($by[$k]) / count($by[$k])), '']; }
$bar[] = ['Purchases compared', number_format(count($fills)), '']; $bar[] = ['Billed at another price', number_format(count($off)), $off ? 'flag' : ''];
if ($off) $bar[] = ['Net difference', $sgn($net, 2), $net > 0 ? 'flag' : ''];
$bar[] = ['Prices loaded to', $last !== '' ? date('M j, Y', strtotime($last)) : '-', ''];
?>
<style>
.sp-tab{display:inline-flex; align-items:center; height:24px; padding:0 10px; border:1px solid var(--line,#e1e6ef); border-radius:6px; font-size:12px; font-weight:600; color:var(--accent,#2b5d8a); text-decoration:none; white-space:nowrap;} .sp-tab.on{background:var(--navy,#0e1a2e); border-color:var(--navy,#0e1a2e); color:#fff;}
#spStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(140px,1fr)) !important; gap:6px !important; margin:0 !important;} #spStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #spStats .stat .v{font-size:17px !important; white-space:nowrap;}
.sp-flow{display:grid; grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;}
.sp-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; min-height:0; overflow:hidden;}
.sp-t{font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; flex:none;} .sp-t span{font-weight:500; color:#5b6472;} .sp-body{flex:1 1 0; min-height:0; overflow:auto;}
.ft-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px;} .ft-empty{color:#5b6472; padding:12px 4px;}
.ft-t{border-collapse:collapse; width:100%; font-size:12.5px;} .ft-t td,.ft-t th{padding:4px 6px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;} .ft-t td.pl{max-width:180px; overflow:hidden; text-overflow:ellipsis;}
.ft-t th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer; user-select:none; z-index:1;} .ft-t th.asc::after{content:' \25B2'; font-size:8px;} .ft-t th.desc::after{content:' \25BC'; font-size:8px;}
.ft-t .n{text-align:right; font-variant-numeric:tabular-nums;} .ft-t .bad{color:#b23a2e; font-weight:700;} .ft-t .ok{color:#2c6e46;} .ft-t .up{color:#9b2f2a;} .ft-t .dn{color:#1f6b3b;}
</style>
<div class="stat-bar" id="spStats"><?php foreach ($bar as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[2] !== '' ? ' ' . $x[2] : '') . '">' . h($x[1]) . '</span></div>'; ?></div>
<?php fuel_shell_fit_now(); ?>
<div class="sp-flow">
<div class="sp-sec"><div class="sp-t"><?= h($prod) ?> by station <?php if ($rows): ?><span>&middot; <?= h($long($day)) ?><?= $rows[0]['BilledFrom'] !== $day ? ' (Saturday&rsquo;s prices apply)' : '' ?></span><?php endif; ?></div><div class="sp-body">
<?php if ($err !== ''): ?><div class="ft-note"><?= h($err) ?></div>
<?php elseif (!$rows): ?><div class="ft-empty"><?= $last === '' ? 'No Ultramar price report has been loaded yet.' : 'No prices on file for ' . h($long($day)) . '. Prices run from ' . h($long($first)) . ' to ' . h($long($last)) . '.' ?></div>
<?php else: ?>
<table class="ft-t"><thead><tr><th>Station</th><th>Prov.</th><th class="n" title="What Ultramar bills per litre, all taxes in">Price ($/L)</th><th class="n" title="The same price before HST, or GST and QST">Before sales tax</th><th class="n" title="Against the day before">Change</th><th class="n" title="Our purchases of this product there in the 30 days to this day">Our fills</th></tr></thead><tbody>
<?php foreach ($rows as $r) {
    $k = trim((string)$r['Site']); $ch = isset($prev[$k]) ? round((float)$r['BilledPrice'] - $prev[$k], 4) : null; $u = $used[$k] ?? 0; $nm = trim((string)$r['SiteName']) ?: 'Site ' . $k;
    echo '<tr><td class="pl" title="' . h($nm . ' (site ' . $k . ')') . '">' . ($u ? '<b>' . h($nm) . '</b>' : h($nm)) . '</td><td>' . h(trim((string)$r['Province'])) . '</td><td class="n" data-v="' . (float)$r['BilledPrice'] . '"><b>' . $usd($r['BilledPrice']) . '</b></td>'
       . '<td class="n" data-v="' . (float)$r['BilledBeforeSalesTax'] . '">' . ($r['BilledBeforeSalesTax'] === null ? '' : $usd($r['BilledBeforeSalesTax'])) . '</td>'
       . '<td class="n ' . ($ch > 0 ? 'up' : ($ch < 0 ? 'dn' : '')) . '" data-v="' . (float)$ch . '">' . ($ch === null ? '' : $sgn($ch, 4)) . '</td><td class="n" data-v="' . $u . '">' . ($u ?: '') . '</td></tr>';
} ?>
</tbody></table>
<?php endif; ?></div></div>
<div class="sp-sec"><div class="sp-t">Our purchases against the price report <?php if ($day !== ''): ?><span>&middot; 30 days to <?= h($long($day)) ?>, all products</span><?php endif; ?></div><div class="sp-body">
<?php if ($err === '' && !$fills): ?><div class="ft-empty">No purchases with a price report for their day.</div>
<?php elseif ($fills): ?>
<table class="ft-t"><thead><tr><th>Date</th><th>Time</th><th>Result</th><th class="n">Diff.</th><th>Card</th><th>Station</th><th>Product</th><th class="n">Litres</th><th class="n">Paid ($/L)</th><th class="n">Report ($/L)</th></tr></thead><tbody>
<?php foreach ($fills as $r) {
    $t = strtotime($r['T']); $m = $r['PriceStatus'] === 'Match'; $nm = trim((string)$r['SiteName']) ?: 'Site ' . trim((string)$r['Site']);
    echo '<tr><td data-v="' . $t . '">' . h(date('D, M j, Y', $t)) . '</td><td data-v="' . ((int)date('G', $t) * 60 + (int)date('i', $t)) . '">' . h(date('g:i A', $t)) . '</td><td class="' . ($m ? 'ok' : 'bad') . '">' . ($m ? 'Match' : ($r['PriceStatus'] === 'Over' ? 'Billed over' : 'Billed under')) . '</td>'
       . '<td class="n' . ($m ? '' : ' bad') . '" data-v="' . (float)$r['Diff'] . '">' . ($m ? '' : $sgn((float)$r['Diff'], 2)) . '</td><td>' . h($r['Card']) . '</td><td class="pl" title="' . h($nm) . '">' . h($nm) . '</td><td>' . h($r['ProductType']) . '</td>'
       . '<td class="n" data-v="' . (float)$r['Litres'] . '">' . number_format((float)$r['Litres'], 2) . '</td><td class="n" data-v="' . (float)$r['PaidPrice'] . '">' . $usd($r['PaidPrice']) . '</td><td class="n" data-v="' . (float)$r['ListPrice'] . '">' . $usd($r['ListPrice']) . '</td></tr>';
} ?>
</tbody></table>
<?php endif; ?></div></div>
</div>
<?php
fuel_shell_end();
echo ft_js();
echo '<script>(function () { var f = document.getElementById("spForm"); if (!f) return; Array.prototype.forEach.call(f.querySelectorAll("select, input"), function (i) { i.addEventListener("change", function () { f.submit(); }); }); })();</script>';
require __DIR__ . '/../../../includes/footer.php';
