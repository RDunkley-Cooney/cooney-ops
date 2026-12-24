<?php
$pageTitle = 'External Stations';
/**
 * Fuel Reporting > Fuel Pricing > External Stations: what outside suppliers charge per litre at each station (dbo.vFuelStationPrice, one row per
 * Supplier, station, product and day), and our purchases against those prices (dbo.vFuelPriceCheck), for the chosen dates. Through report_ro. Read only.
 * Ultramar's price report and Petro-Canada's Petro-Pass price lists (PetroPass), Ontario and Quebec. Another supplier's prices in the same table show up
 * here by themselves; the weekend rule in dbo.vFuelStationPrice is Ultramar's only.
 * Purchases: dbo.vFuelPriceCheck (Ultramar) and dbo.vFuelPetroPassFill (Petro-Canada). The supplier, province and product lists apply to both tiles.
 * Date Selections as on Fuel Pricing. Same access as Fuel Pricing. Our own rates (dbo.FuelPrice) are on that page and are not touched by these.
 */
require __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/fuel-table.php';
require_page_access('fuel-pricing');
// Date Selections: the same choices as Fuel Pricing, "All Data" included (ft_range has no such preset)
$all = ($_GET['r'] ?? '') === 'all'; [$from, $to, $rng, $mo, $qt] = ft_range('last7');
if ($all && !$mo && !$qt) { $from = ''; $to = ''; $rng = 'all'; }
elseif ($all) $rng = 'custom';
$presets = ['custom' => 'Custom Range', 'all' => 'All Data'] + ft_presets();
$pick = function (string $k, array $list, string $default) { $v = $_GET[$k] ?? null; return is_string($v) && isset($list[$v]) ? $v : $default; };
$provs = ['' => 'ON and QC', 'ON' => 'Ontario', 'QC' => 'Quebec']; $prov = $pick('prov', $provs, '');
$prods = ['Diesel' => 'Diesel', 'DEF' => 'DEF']; $prod = $pick('prod', $prods, 'Diesel');

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / <a href="' . BASE_URL . '/fuel/pricing/">Fuel Pricing</a> / External Stations';
require __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/fuel-shell.php';
fuel_shell_start('fuel-pricing');
fuel_shell_loading();
$err = ''; $rows = []; $fills = []; $used = []; $first = ''; $last = ''; $sups = ['' => 'All suppliers']; $sup = '';
$d1 = $from !== '' ? $from : '2000-01-01'; $d2 = $to !== '' ? $to : '2099-12-31';
try {
    $pdo = get_pdo();
    foreach ($pdo->query("SELECT Supplier, CONVERT(varchar(10), MIN(PriceDate), 120) AS D1, CONVERT(varchar(10), MAX(PriceDate), 120) AS D2 FROM dbo.FuelStationPrice GROUP BY Supplier ORDER BY Supplier")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sups[trim($r['Supplier'])] = trim($r['Supplier']); if ($first === '' || $r['D1'] < $first) $first = $r['D1']; if ($r['D2'] > $last) $last = $r['D2'];
    }
    $sup = $pick('sup', $sups, '');
    // each supplier's last day with prices in the chosen dates, the day before it, and the lowest, highest and average over the dates
    $st = $pdo->prepare("SELECT V.Supplier, V.Site, V.SiteName, V.Province, V.BilledPrice, V.BilledBeforeSalesTax, CONVERT(varchar(10), V.PriceDate, 120) AS PriceDate, CONVERT(varchar(10), V.BilledFrom, 120) AS BilledFrom,
               Y.BilledPrice AS PrevPrice, G.Lo, G.Hi, G.Av
        FROM (SELECT Supplier, MAX(PriceDate) AS D FROM dbo.FuelStationPrice WHERE ProductName = :p1 AND PriceDate BETWEEN CAST(:a1 AS date) AND CAST(:b1 AS date) GROUP BY Supplier) M
        JOIN dbo.vFuelStationPrice V ON V.Supplier = M.Supplier AND V.PriceDate = M.D AND V.ProductName = :p2 AND V.BilledPrice IS NOT NULL
        JOIN (SELECT Supplier, Site, MIN(BilledPrice) AS Lo, MAX(BilledPrice) AS Hi, AVG(BilledPrice) AS Av FROM dbo.vFuelStationPrice
              WHERE ProductName = :p3 AND PriceDate BETWEEN CAST(:a2 AS date) AND CAST(:b2 AS date) GROUP BY Supplier, Site) G ON G.Supplier = V.Supplier AND G.Site = V.Site
        OUTER APPLY (SELECT TOP (1) Z.BilledPrice FROM dbo.vFuelStationPrice Z WHERE Z.Supplier = V.Supplier AND Z.Site = V.Site AND Z.ProductName = V.ProductName AND Z.BilledPrice IS NOT NULL
                       AND Z.PriceDate < V.BilledFrom AND Z.PriceDate >= DATEADD(day, -7, V.BilledFrom) ORDER BY Z.PriceDate DESC) Y   -- lists pulled on weekdays only: Monday against Friday
        ORDER BY V.BilledPrice, V.SiteName");
    $st->execute([':p1' => $prod, ':p2' => $prod, ':p3' => $prod, ':a1' => $d1, ':b1' => $d2, ':a2' => $d1, ':b2' => $d2]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare("SELECT 'Ultramar' AS Supplier, CONVERT(varchar(19), TransDateTime, 120) AS T, RIGHT(CardNumber, 4) AS Card, ProductType, Litres, Site, SiteName, Province, ListPrice, PaidPrice, Diff, PriceStatus
        FROM dbo.vFuelPriceCheck WHERE TransDate BETWEEN CAST(:d1 AS date) AND CAST(:d2 AS date)
        UNION ALL
        SELECT 'PetroPass', ISNULL(CONVERT(varchar(19), TransDateTime, 120), CONVERT(varchar(10), TransDate, 120)), RIGHT(CardNumber, 4), ProductType, Litres, Site, ISNULL(SiteName, Location), Province, ListPrice, PaidPrice, Diff, PriceStatus
        FROM dbo.vFuelPetroPassFill WHERE TransDate BETWEEN CAST(:d3 AS date) AND CAST(:d4 AS date)");
    $st->execute([':d1' => $d1, ':d2' => $d2, ':d3' => $d1, ':d4' => $d2]);
    $fills = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $err = 'The station prices could not be read: ' . safe_err($e); }
$fills = array_values(array_filter($fills, function ($r) use ($sup, $prov, $prod) { return $r['ProductType'] === $prod && ($sup === '' || $r['Supplier'] === $sup) && ($prov === '' || trim((string)$r['Province']) === $prov); }));
foreach ($fills as $r) if (trim((string)$r['Site']) !== '') { $k = $r['Supplier'] . '|' . trim((string)$r['Site']); $used[$k] = ($used[$k] ?? 0) + 1; }
$noList = 0; foreach ($fills as $r) if (trim((string)$r['PriceStatus']) === '') $noList++;   // Petro-Canada purchases no price list covers
$fills = array_values(array_filter($fills, function ($r) { return trim((string)$r['PriceStatus']) !== ''; }));
if ($sup !== '') $rows = array_values(array_filter($rows, function ($r) use ($sup) { return trim((string)$r['Supplier']) === $sup; }));
$by = ['ON' => [], 'QC' => []]; foreach ($rows as $r) $by[trim((string)$r['Province'])][] = (float)$r['BilledPrice'];
if ($prov !== '') $rows = array_values(array_filter($rows, function ($r) use ($prov) { return trim((string)$r['Province']) === $prov; }));
$multi = count($sups) > 2;
$off = array_values(array_filter($fills, function ($r) { return $r['PriceStatus'] !== 'Match'; })); $net = 0.0; foreach ($off as $r) $net += (float)$r['Diff'];
usort($fills, function ($x, $y) { return [$x['PriceStatus'] === 'Match', $y['T']] <=> [$y['PriceStatus'] === 'Match', $x['T']]; });   // the ones to look at first
$opt = function ($list, $sel) { $o = ''; foreach ($list as $k => $l) $o .= '<option value="' . h($k) . '"' . ((string)$k === (string)$sel ? ' selected' : '') . '>' . $l . '</option>'; return $o; };
$months = ['' => 'All Months']; foreach (['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'] as $i => $nm) $months[$i + 1] = $nm;
$quarters = ['' => 'All Quarters', 'Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'];
$clr = "this.form.mo.value=''; this.form.qt.value=''"; $cus = 'onchange="this.form.r.value=\'custom\'; ' . $clr . '"';
$ctl = '<form method="get" id="spForm" class="dbx-ctl"><select name="r" class="month-select" aria-label="Dates" onchange="' . $clr . '">' . $opt($presets, $rng) . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" aria-label="From" value="' . h($from) . '" ' . $cus . '><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" aria-label="To" value="' . h($to) . '" ' . $cus . '>'
     . '<select name="mo" class="month-select" aria-label="Month" onchange="this.form.qt.value=\'\'">' . $opt($months, $mo ?: '') . '</select><select name="qt" class="month-select" aria-label="Quarter" onchange="this.form.mo.value=\'\'">' . $opt($quarters, $qt) . '</select></form>';
fuel_shell_loaded();
fuel_shell_head('External Stations', $ctl);
$usd = function ($v) { return '$' . number_format((float)$v, 4); };
$sgn = function ($v, $n) { return ($v > 0 ? '+' : ($v < 0 ? '-' : '')) . '$' . number_format(abs($v), $n); };
$long = function ($d) { return date('D, M j, Y', strtotime($d)); };
$asOf = []; foreach ($rows as $r) $asOf[trim((string)$r['Supplier'])] = ($multi ? trim((string)$r['Supplier']) . ' ' : 'as of ') . date('M j', strtotime($r['PriceDate'])); ksort($asOf);   // suppliers' lists can be of different days
$bar = [];
foreach (['ON' => 'Ontario', 'QC' => 'Quebec'] as $k => $l) if ($by[$k]) { $bar[] = ["$k lowest", $usd(min($by[$k])), '']; $bar[] = ["$k average", $usd(array_sum($by[$k]) / count($by[$k])), '']; }
$bar[] = ['Fills compared', number_format(count($fills)), '']; $bar[] = ['Price differs', number_format(count($off)), $off ? 'flag' : ''];
if ($off) $bar[] = ['Net difference', $sgn($net, 2), $net > 0 ? 'flag' : ''];
$bar[] = ['Prices to', $last !== '' ? date('D, M j', strtotime($last)) : '-', ''];
?>
<style>
.sp-t{display:flex; align-items:center; gap:8px;} .sp-t .sp{flex:1;} .sp-t select{height:24px; padding:0 6px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--navy,#0e1a2e); font-size:12px; font-weight:500;} .sp-t{white-space:nowrap;} .sp-t a{font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; color:var(--accent,#2b5d8a); text-decoration:none; white-space:nowrap;}
#spStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(108px,1fr)) !important; gap:6px !important; margin:0 !important;} #spStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #spStats .stat .v{font-size:17px !important; white-space:nowrap;}
.sp-flow{display:grid; grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;}
.sp-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; min-height:0; overflow:hidden;}
.sp-t{font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; flex:none;} .sp-t span{font-weight:500; color:#5b6472;} .sp-body{flex:1 1 0; min-height:0; overflow:auto;}
.ft-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px;} .ft-empty{color:#5b6472; padding:12px 4px;}
.ft-t{border-collapse:collapse; width:100%; font-size:12.5px;} .ft-t td,.ft-t th{padding:4px 6px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;} .ft-t td.pl{max-width:165px; overflow:hidden; text-overflow:ellipsis;}
.ft-t th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer; user-select:none; z-index:1;} .ft-t th.asc::after{content:' \25B2'; font-size:8px;} .ft-t th.desc::after{content:' \25BC'; font-size:8px;}
.ft-t .n{text-align:right; font-variant-numeric:tabular-nums;} .ft-t .bad{color:#b23a2e; font-weight:700;} .ft-t .ok{color:#2c6e46;} .ft-t .up{color:#9b2f2a;} .ft-t .dn{color:#1f6b3b;}
</style>
<div class="stat-bar" id="spStats"><?php foreach ($bar as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[2] !== '' ? ' ' . $x[2] : '') . '">' . h($x[1]) . '</span></div>'; ?></div>
<?php fuel_shell_fit_now(); ?>
<div class="sp-flow">
<div class="sp-sec"><div class="sp-t"><?= h($prod) ?> by station <?php if ($rows): ?><span>&middot; <?= h(implode(', ', $asOf)) ?></span><?php endif; ?><i class="sp"></i>
<?php if ($multi): ?><select name="sup" form="spForm" aria-label="Supplier"><?= $opt($sups, $sup) ?></select><?php endif; ?>
<select name="prov" form="spForm" aria-label="Province"><?= $opt($provs, $prov) ?></select><select name="prod" form="spForm" aria-label="Product"><?= $opt($prods, $prod) ?></select>
<a href="<?= BASE_URL ?>/fuel/pricing/">&larr; Our prices</a></div><div class="sp-body">
<?php if ($err !== ''): ?><div class="ft-note"><?= h($err) ?></div>
<?php elseif (!$rows): ?><div class="ft-empty"><?= $last === '' ? 'No price report has been loaded yet.' : 'No prices on file for these choices. Prices run from ' . h($long($first)) . ' to ' . h($long($last)) . '.' ?></div>
<?php else: ?>
<table class="ft-t"><thead><tr><th>Supplier</th><th>Station</th><th>Prov.</th><th class="n" title="Billed per litre, all taxes in, on the last day of the chosen dates that has prices">Price ($/L)</th><th class="n" title="The same price before HST, or GST and QST">Before tax</th><th class="n" title="Against the price before it (up to a week back)">Change</th><th class="n" title="Average over the chosen dates">Average</th><th class="n" title="Lowest and highest over the chosen dates">Low &ndash; high</th><th class="n" title="Our purchases of this product there in the chosen dates">Our fills</th></tr></thead><tbody>
<?php foreach ($rows as $r) {
    $k = trim((string)$r['Site']); $sn = trim((string)$r['Supplier']); $ch = $r['PrevPrice'] !== null ? round((float)$r['BilledPrice'] - (float)$r['PrevPrice'], 4) : null; $u = $used[$sn . '|' . $k] ?? 0; $nm = trim((string)$r['SiteName']) ?: 'Site ' . $k;
    $sat = $r['BilledFrom'] !== $r['PriceDate'] ? ' title="Billed at the price of ' . h($long($r['BilledFrom'])) . '"' : '';
    echo '<tr><td>' . h($sn) . '</td><td class="pl" title="' . h($nm . ' (site ' . $k . ')') . '">' . ($u ? '<b>' . h($nm) . '</b>' : h($nm)) . '</td><td>' . h(trim((string)$r['Province'])) . '</td><td class="n" data-v="' . (float)$r['BilledPrice'] . '"' . $sat . '><b>' . $usd($r['BilledPrice']) . '</b></td>'
       . '<td class="n" data-v="' . (float)$r['BilledBeforeSalesTax'] . '">' . ($r['BilledBeforeSalesTax'] === null ? '' : $usd($r['BilledBeforeSalesTax'])) . '</td>'
       . '<td class="n ' . ($ch > 0 ? 'up' : ($ch < 0 ? 'dn' : '')) . '" data-v="' . (float)$ch . '">' . ($ch === null ? '' : $sgn($ch, 4)) . '</td><td class="n" data-v="' . (float)$r['Av'] . '">' . $usd($r['Av']) . '</td>'
       . '<td class="n" data-v="' . (float)$r['Lo'] . '">' . $usd($r['Lo']) . ' &ndash; ' . $usd($r['Hi']) . '</td><td class="n" data-v="' . $u . '">' . ($u ?: '') . '</td></tr>';
} ?>
</tbody></table>
<?php endif; ?></div></div>
<div class="sp-sec"><div class="sp-t">Our <?= h($sup !== '' ? $sup . ' ' : '') . h($prod) ?> purchases against the price reports <span>&middot; <?= $from === '' ? 'all dates' : h(date('M j, Y', strtotime($from)) . ' to ' . date('M j, Y', strtotime($to))) ?><?= $prov !== '' ? ', ' . h($provs[$prov]) : '' ?><?= $noList ? ' &middot; ' . $noList . ' Petro-Canada fill' . ($noList === 1 ? '' : 's') . ' with no price list for that day' : '' ?></span></div><div class="sp-body">
<?php if ($err === '' && !$fills): ?><div class="ft-empty">No purchases for these choices with a price report for their day.</div>
<?php elseif ($fills): ?>
<table class="ft-t"><thead><tr><th>Date</th><th>Time</th><?php if ($multi): ?><th>Supplier</th><?php endif; ?><th>Result</th><th class="n">Diff.</th><th>Card</th><th>Station</th><th>Product</th><th class="n">Litres</th><th class="n">Paid ($/L)</th><th class="n">Report ($/L)</th></tr></thead><tbody>
<?php foreach ($fills as $r) {
    $t = strtotime($r['T']); $m = $r['PriceStatus'] === 'Match'; $nm = trim((string)$r['SiteName']) ?: 'Site ' . trim((string)$r['Site']);
    echo '<tr><td data-v="' . $t . '">' . h(date('D, M j, Y', $t)) . '</td><td data-v="' . ((int)date('G', $t) * 60 + (int)date('i', $t)) . '">' . (strlen($r['T']) > 10 ? h(date('g:i A', $t)) : '') . '</td>' . ($multi ? '<td>' . h($r['Supplier']) . '</td>' : '') . '<td class="' . ($m ? 'ok' : 'bad') . '">' . ($m ? 'Match' : ($r['PriceStatus'] === 'Over' ? 'Billed over' : 'Billed under')) . '</td>'
       . '<td class="n' . ($m ? '' : ' bad') . '" data-v="' . (float)$r['Diff'] . '">' . ($m ? '' : $sgn((float)$r['Diff'], 2)) . '</td><td>' . h($r['Card']) . '</td><td class="pl" title="' . h($nm) . '">' . h($nm) . '</td><td>' . h($r['ProductType']) . '</td>'
       . '<td class="n" data-v="' . (float)$r['Litres'] . '">' . number_format((float)$r['Litres'], 2) . '</td><td class="n" data-v="' . (float)$r['PaidPrice'] . '">' . $usd($r['PaidPrice']) . '</td><td class="n" data-v="' . (float)$r['ListPrice'] . '">' . $usd($r['ListPrice']) . '</td></tr>';
} ?>
</tbody></table>
<?php endif; ?></div></div>
</div>
<?php
fuel_shell_end();
echo ft_js();
echo '<script>(function () { var f = document.getElementById("spForm"); if (!f) return; Array.prototype.forEach.call(f.elements, function (i) { i.addEventListener("change", function () { f.submit(); }); }); })();</script>';
require __DIR__ . '/../../../includes/footer.php';
