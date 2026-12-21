<?php
/**
 * Broker Rate Scenarios -- what the brokers would be paid for the same completed orders under the 21-Oct-2026 rate table.
 * Each order is placed in a 10-mile distance band by its Billed Miles (pickup to delivery) and paid the band's rate per tonne on its weight,
 * with a minimum of 35 tonnes per order (setting). Five rate columns: Current, +$0.25, +$0.35, +3.10%, and +3.10% then +1.60%.
 * Read-only (report_ro). Orders are placed by pickup date, and by Delivery Tractor to Broker units, as on Broker Chargeback Scenarios.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-broker-rates');
require __DIR__ . '/rates.php';
$pdo = get_pdo();

$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01', strtotime('-11 months'));
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
if ((strtotime($to) - strtotime($from)) > 800 * 86400) $from = date('Y-m-d', strtotime($to . ' -800 days'));
$scope = ($_GET['cb'] ?? '1') === '0' ? 'all' : 'broker';
$minT = isset($_GET['min']) && is_numeric($_GET['min']) ? max(0.0, min(60.0, (float)$_GET['min'])) : 35.0;
$grp = in_array($_GET['g'] ?? '', ['m', 'u', 'b'], true) ? $_GET['g'] : 'm';
$show = ($_GET['s'] ?? '') === 'inc' ? 'inc' : 'amt';
$stat = in_array($_GET['st'] ?? '', ['1', '0'], true) ? $_GET['st'] : '';   // unit status: 1 active, 0 inactive
$loc = trim((string)($_GET['loc'] ?? ''));
$ordQ = substr(trim((string)($_GET['ord'] ?? '')), 0, 30);

$rows = broker_rate_rows(); $cols = $BROKER_RATE_COLS; $NB = count($rows);
$pdExpr = "CAST(ISNULL(o.[Pickup Arrival], ISNULL(o.[Pickup Departure], o.[Delivery Date Only])) AS date)";
$errors = []; $data = [];
try {
    if ((bool)$pdo->query("SELECT COL_LENGTH('dbo.OrdersReporting', 'Pickup Arrival')")->fetchColumn() === false) $pdExpr = "CAST(o.[Delivery Date Only] AS date)";
} catch (Throwable $e) { $pdExpr = "CAST(o.[Delivery Date Only] AS date)"; }
$bandSql = "CASE WHEN ISNULL(o.[Billed Miles], 0) <= 0 THEN -1 ELSE (CAST(CEILING(o.[Billed Miles]) AS int) - 1) / 10 END";
$mnLit = number_format($minT, 2, '.', '');
$hasDom = false; $locs = [];
try {
    $hasDom = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn();
    if ($hasDom) foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM(Domicile)) AS d FROM dbo.VehicleAssetInfo WHERE Owned IN ('Broker'" . ($scope === 'all' ? ", 'Company'" : '') . ") AND Domicile IS NOT NULL AND LTRIM(RTRIM(Domicile)) <> '' ORDER BY 1")->fetchAll(PDO::FETCH_NUM) as $r) $locs[] = (string)$r[0];
} catch (Throwable $e) { $hasDom = false; }
if (!in_array($loc, $locs, true)) $loc = '';
$wtSql = "CASE WHEN ISNULL(o.[Total Weight], 0) < $mnLit THEN $mnLit ELSE o.[Total Weight] END";
if ($scope === 'broker') {
    $unitSql = "CAST(va.Number AS varchar(20))";
    $join = "JOIN dbo.VehicleAssetInfo va ON va.Owned = 'Broker' AND LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(va.Number AS varchar(20)), CAST(va.Number AS varchar(20)) + 'T')";
} else {
    $unitSql = "LTRIM(RTRIM(ISNULL(o.[Delivery Tractor], '')))";
    $join = "OUTER APPLY (SELECT TOP (1) v.Active" . ($hasDom ? ", v.Domicile" : "") . " FROM dbo.VehicleAssetInfo v WHERE v.Owned IN ('Broker', 'Company') AND LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(v.Number AS varchar(20)), CAST(v.Number AS varchar(20)) + 'T')) va";
}
$flt = '';
if ($stat === '1') $flt .= " AND (va.Active IS NULL OR va.Active = 1)";
if ($stat === '0') $flt .= " AND va.Active = 0";
if ($loc !== '' && $hasDom) $flt .= " AND LTRIM(RTRIM(va.Domicile)) = " . $pdo->quote($loc);
$sql = "SELECT $unitSql AS Unit, CONVERT(varchar(7), $pdExpr, 120) AS Mth, $bandSql AS Band, COUNT(*) AS N,
            SUM($wtSql) AS Wt, SUM(ISNULL(o.[Total Weight], 0)) AS ActWt, SUM(CASE WHEN ISNULL(o.[Total Weight], 0) < $mnLit THEN 1 ELSE 0 END) AS Under
        FROM [DBA].[dbo].[OrdersReporting] o $join
        WHERE o.[Order Status] = 'CMP' AND $pdExpr >= '$from' AND $pdExpr < DATEADD(day, 1, '$to')$flt
        GROUP BY $unitSql, CONVERT(varchar(7), $pdExpr, 120), $bandSql";
try {
    $data = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[] = 'Orders could not be read: ' . safe_err($e); }
// A short list of single orders to check the distance against: the typed order number, else the latest orders in the filters.
$chk = [];
try {
    $ordW = $ordQ !== '' ? " AND o.[Order Number] LIKE " . $pdo->quote('%' . $ordQ . '%') : '';
    $chk = $pdo->query("SELECT TOP (25) LTRIM(RTRIM(o.[Order Number])) AS Ord, CONVERT(varchar(10), $pdExpr, 120) AS Pu, $unitSql AS Unit,
            LTRIM(RTRIM(ISNULL(o.[Shipper], ''))) AS Sh, LTRIM(RTRIM(ISNULL(o.[Shipper City], ''))) AS ShC, LTRIM(RTRIM(ISNULL(o.[Shipper Province], ''))) AS ShP,
            LTRIM(RTRIM(ISNULL(o.[Consignee], ''))) AS Co, LTRIM(RTRIM(ISNULL(o.[Consignee City], ''))) AS CoC, LTRIM(RTRIM(ISNULL(o.[Consignee Province], ''))) AS CoP,
            o.[Billed Miles] AS Mi, o.[Total Weight] AS Wt
        FROM [DBA].[dbo].[OrdersReporting] o $join
        WHERE o.[Order Status] = 'CMP' AND $pdExpr >= '$from' AND $pdExpr < DATEADD(day, 1, '$to')$flt$ordW
        ORDER BY $pdExpr DESC, o.[Order Number] DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $chk = []; $errors[] = 'Order check could not be read: ' . safe_err($e); }

// Totals per group key: orders, tonnes paid, five amounts. Unrated orders (no miles, or over 650) are counted but not priced.
$tot = ['n' => 0, 'wt' => 0.0, 'act' => 0.0, 'under' => 0, 'amt' => array_fill(0, 5, 0.0), 'unr' => 0, 'unrWt' => 0.0];
$G = []; $B = []; $BU = [];
foreach ($data as $r) {
    $b = (int)$r['Band']; $n = (int)$r['N']; $wt = (float)$r['Wt'];
    $key = $grp === 'm' ? (string)$r['Mth'] : ($grp === 'u' ? (string)$r['Unit'] : ($b < 0 ? 'No miles' : ($b >= $NB ? 'Over 650' : $rows[$b][0] . '-' . $rows[$b][1])));
    $ord = $grp === 'b' ? ($b < 0 ? 9998 : $b) : 0;
    if (!isset($G[$key])) $G[$key] = ['n' => 0, 'wt' => 0.0, 'amt' => array_fill(0, 5, 0.0), 'unr' => 0, 'ord' => $ord, 'ownRate' => $b >= 0 && $b < $NB && $grp === 'b'];
    $bk = $b < 0 ? -1 : ($b >= $NB ? $NB : $b);
    if (!isset($B[$bk])) $B[$bk] = ['n' => 0, 'wt' => 0.0, 'amt' => array_fill(0, 5, 0.0)];
    $B[$bk]['n'] += $n; $B[$bk]['wt'] += $wt;
    if ($b >= 0 && $b < $NB) { for ($i = 0; $i < 5; $i++) $B[$bk]['amt'][$i] += $wt * $rows[$b][2][$i]; }
    $uk = (string)$r['Unit']; if (!isset($BU[$bk][$uk])) $BU[$bk][$uk] = ['n' => 0, 'wt' => 0.0, 'amt' => array_fill(0, 5, 0.0)];
    $BU[$bk][$uk]['n'] += $n; $BU[$bk][$uk]['wt'] += $wt;
    if ($b >= 0 && $b < $NB) { for ($i = 0; $i < 5; $i++) $BU[$bk][$uk]['amt'][$i] += $wt * $rows[$b][2][$i]; }
    $tot['n'] += $n; $tot['wt'] += $wt; $tot['act'] += (float)$r['ActWt']; $tot['under'] += (int)$r['Under'];
    $G[$key]['n'] += $n; $G[$key]['wt'] += $wt;
    if ($b >= 0 && $b < $NB) {
        for ($i = 0; $i < 5; $i++) { $a = $wt * $rows[$b][2][$i]; $G[$key]['amt'][$i] += $a; $tot['amt'][$i] += $a; }
    } else { $G[$key]['unr'] += $n; $tot['unr'] += $n; $tot['unrWt'] += $wt; }
}
ksort($B);
if ($grp === 'b') uasort($G, function ($x, $y) { return $x['ord'] <=> $y['ord']; });
elseif ($grp === 'u') uksort($G, function ($x, $y) { return strnatcasecmp($x, $y); });
else ksort($G);

$m2 = function ($v) { return ($v < 0 ? '-' : '') . '$' . number_format(abs($v), 2); };
$m0 = function ($v) { return ($v < 0 ? '-' : '') . '$' . number_format(abs($v), 0); };
$tn = function ($v) { return number_format($v, 1); };
$pc = function ($v) { return ($v > 0 ? '+' : '') . number_format($v, 2) . '%'; };
$qs = function (array $o) use ($from, $to, $scope, $minT, $grp, $show, $stat, $loc) { return '?' . http_build_query(array_merge(['st' => $stat, 'loc' => $loc, 'from' => $from, 'to' => $to, 'cb' => $scope === 'all' ? '0' : '1', 'min' => $minT, 'g' => $grp, 's' => $show], $o)); };
$breadcrumb = '<a href="' . BASE_URL . '/what-if/">What If</a> / Broker Rate Scenarios';
$priced = $tot['n'] - $tot['unr'];
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Broker Rate Scenarios</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<style>
  .table-wrap{padding:0 16px 28px;}
  h3{font:700 13px 'Helvetica Neue',Arial,sans-serif; color:var(--navy); margin:22px 0 4px;}
  .sub{font:12px 'Helvetica Neue',Arial,sans-serif; color:var(--muted); margin:0 0 8px; max-width:980px; line-height:1.45;}
  td.l, th.l{text-align:left;} td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;}
  tr.cur td{background:#f3f6fb;} tr.tot td{border-top:2px solid var(--navy); font-weight:700; background:#f6f4ee;}
  td.pos{color:#8e2c27;} td.zero{color:var(--muted);}
  .pc0{--pc:#3f7bd0; --pb:#edf3fc;} .pc1{--pc:#3f9a5a; --pb:#eef7f0;} .pc2{--pc:#d49220; --pb:#fdf5e4;} .pc3{--pc:#9a52a0; --pb:#f7edf7;} .pc4{--pc:#2a9aa6; --pb:#e9f6f7;}
  table th[class*="pc"]{border-top:3px solid var(--pc); background:var(--pb);} td[class*="pc"]{background:var(--pb);}
  .warn{background:#fbf3e1; color:#7a5410; border:1px solid #ecd9a8; border-radius:6px; padding:8px 12px; font:12px 'Helvetica Neue',Arial,sans-serif; margin:10px 0; max-width:980px;}
  details.rt{margin:14px 0; font:12px 'Helvetica Neue',Arial,sans-serif;} details.rt summary{cursor:pointer; color:var(--navy); font-weight:600;} details.rt table{width:auto; margin-top:6px;}
  tr.unitrow td, tr.ubrow td{background:#f8f9fb;} .rcaret{display:inline-block; width:12px; color:#8a97ab; font-size:10px;}
  .pin{width:74px; background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px; padding:4px 6px; font:11.5px 'Helvetica Neue',Arial,sans-serif; text-align:right;}
</style>
</head>
<body data-page="fuel-broker-rates">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <div class="control-group"><span class="control-group-label">Pickup date range</span>
        <div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="<?= h($from) ?>"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="<?= h($to) ?>"></div></div></div>
      <div class="control-group"><span class="control-group-label">Orders</span>
        <div class="control-group-row"><select name="cb" class="unit-select"><option value="1">Broker trucks only</option><option value="0"<?= $scope === 'all' ? ' selected' : '' ?>>All trucks</option></select></div></div>
      <div class="control-group"><span class="control-group-label" title="Orders lighter than this are paid as this many tonnes">Minimum tonnes per order</span>
        <div class="control-group-row"><input type="number" class="pin" name="min" step="0.5" min="0" max="60" value="<?= h((string)$minT) ?>"></div></div>
      <div class="control-group"><span class="control-group-label" title="Active on the asset list (Maintenance > Vehicle Assets)">Unit status</span>
        <div class="control-group-row"><select name="st" class="unit-select"><option value="">All</option><option value="1"<?= $stat === '1' ? ' selected' : '' ?>>Active</option><option value="0"<?= $stat === '0' ? ' selected' : '' ?>>Inactive</option></select></div></div>
<?php if ($locs): ?>      <div class="control-group"><span class="control-group-label" title="The terminal the truck works out of (Domicile on Vehicle Assets)">Location</span>
        <div class="control-group-row"><select name="loc" class="unit-select"><option value="">All</option><?php foreach ($locs as $lc): ?><option value="<?= h($lc) ?>"<?= $lc === $loc ? ' selected' : '' ?>><?= h($lc) ?></option><?php endforeach; ?></select></div></div>
<?php endif; ?>
      <div class="control-group"><span class="control-group-label">Group by</span>
        <div class="control-group-row"><select name="g" class="unit-select"><option value="m"<?= $grp === 'm' ? ' selected' : '' ?>>Month</option><option value="u"<?= $grp === 'u' ? ' selected' : '' ?>>Unit</option><option value="b"<?= $grp === 'b' ? ' selected' : '' ?>>Distance band</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Show</span>
        <div class="control-group-row"><select name="s" class="unit-select"><option value="amt">Amount paid</option><option value="inc"<?= $show === 'inc' ? ' selected' : '' ?>>Increase over Current</option></select></div></div>
      <div class="control-group"><div class="control-group-row"><button type="submit" class="pick-btn">Load</button></div></div>
    </form>
  </header>
  <div class="stat-bar">
    <span>Orders: <b><?= number_format($tot['n']) ?></b></span>
    <span>Priced: <b><?= number_format($priced) ?></b></span>
    <span>Tonnes paid: <b><?= $tn($tot['wt']) ?></b></span>
    <span>Below <?= h((string)$minT) ?> t: <b><?= number_format($tot['under']) ?></b></span>
  </div>
  <div class="body"><div class="table-wrap">
<?php foreach ($errors as $e): ?><div class="load-error"><?= h($e) ?></div><?php endforeach; ?>
<?php if (!$errors && $tot['n'] === 0): ?><div class="empty-state">No completed orders in this date range.</div>
<?php elseif (!$errors): ?>
<?php if ($tot['unr'] > 0): ?><div class="warn"><?= number_format($tot['unr'])  
?> order(s) are not priced because the table has no rate for them: no miles on the order, or over 650 miles. They are left out of every amount below.</div><?php endif; ?>

    <h3>Cost to pay the brokers</h3>
    <p class="sub">The same <?= number_format($priced) ?> orders (<?= $tn($tot['wt'] - $tot['unrWt']) ?> tonnes paid) under each rate column. Each order is paid its distance band's rate per tonne, on the order weight with a minimum of <?= h((string)$minT) ?> tonnes.</p>
    <table style="width:auto"><thead><tr><th class="l">Rate table</th><th class="n">Total paid</th><th class="n">Increase over Current</th><th class="n">%</th><th class="n">Average $/tonne</th></tr></thead><tbody>
<?php foreach ($cols as $i => $cn): $d = $tot['amt'][$i] - $tot['amt'][0]; $avg = ($tot['wt'] - $tot['unrWt']) > 0 ? $tot['amt'][$i] / ($tot['wt'] - $tot['unrWt']) : 0; ?>
      <tr class="pc<?= $i ?><?= $i === 0 ? ' cur' : '' ?>"><td class="l"><b><?= h($cn) ?></b></td><td class="n"><?= $m2($tot['amt'][$i]) ?></td><td class="n <?= $d > 0 ? 'pos' : 'zero' ?>"><?= $i === 0 ? '' : $m2($d) ?></td><td class="n"><?= $i === 0 || $tot['amt'][0] == 0 ? '' : $pc($d / $tot['amt'][0] * 100) ?></td><td class="n"><?= number_format($avg, 2) ?></td></tr>
<?php endforeach; ?>
    </tbody></table>

    <h3>By <?= $grp === 'm' ? 'month' : ($grp === 'u' ? 'unit' : 'distance band') ?><?= $show === 'inc' ? ' (increase over Current)' : '' ?></h3>
    <p class="sub"><?= $grp === 'm' ? 'Month of the pickup date.' : ($grp === 'u' ? 'Delivery Tractor' . ($scope === 'broker' ? ' of each Broker unit.' : '.') : 'Billed Miles from pickup to delivery.') ?></p>
    <table style="width:auto"><thead><tr><th class="l"><?= $grp === 'm' ? 'Month' : ($grp === 'u' ? 'Unit' : 'Miles') ?></th><th class="n">Orders</th><th class="n">Tonnes paid</th>
<?php foreach ($cols as $i => $cn): if ($show === 'inc' && $i === 0) continue; ?><th class="n pc<?= $i ?>"><?= h($cn) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($G as $k => $g): ?>
      <tr><td class="l"><?= h($k) ?></td><td class="n"><?= number_format($g['n']) ?></td><td class="n"><?= $tn($g['wt']) ?></td>
<?php foreach ($cols as $i => $cn): if ($show === 'inc' && $i === 0) continue; $v = $show === 'inc' ? $g['amt'][$i] - $g['amt'][0] : $g['amt'][$i]; ?><td class="n pc<?= $i ?>"><?= $g['unr'] === $g['n'] ? '' : $m2($v) ?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
      <tr class="tot"><td class="l">Total</td><td class="n"><?= number_format($tot['n']) ?></td><td class="n"><?= $tn($tot['wt']) ?></td>
<?php foreach ($cols as $i => $cn): if ($show === 'inc' && $i === 0) continue; $v = $show === 'inc' ? $tot['amt'][$i] - $tot['amt'][0] : $tot['amt'][$i]; ?><td class="n"><?= $m2($v) ?></td><?php endforeach; ?></tr>
    </tbody></table>
    <h3>Amount paid by mileage band</h3>
    <p class="sub">Every band of the rate table that had orders, shortest trips first, whatever the grouping above. Click a band to open the units in it (biggest first); the unit shares are of the whole. Share columns are of the priced orders, tonnes and total paid at Current rates; the bar and Running total show where most of the money goes.</p>
    <table style="width:auto"><thead><tr><th class="l">Miles</th><th class="n">Orders</th><th class="n">% orders</th><th class="n">Tonnes paid</th><th class="n">% tonnes</th><th class="n">Current $/t</th>
<?php foreach ($cols as $i => $cn): ?><th class="n pc<?= $i ?>"><?= h($cn) ?></th><?php endforeach; ?><th class="n">% of total paid (Current)</th><th class="n">Running total</th><th class="l" style="min-width:120px"></th></tr></thead><tbody>
<?php $run = 0.0; $pn = max(1, $priced); $pw = max(0.0001, $tot['wt'] - $tot['unrWt']); $pa = $tot['amt'][0] > 0 ? $tot['amt'][0] : 1; $maxA = 0.0; foreach ($B as $bb) $maxA = max($maxA, $bb['amt'][0]);
foreach ($B as $bk => $bb): $ok = $bk >= 0 && $bk < $NB; if ($ok) $run += $bb['amt'][0]; ?>
      <tr class="bandrow" data-b="<?= $bk ?>" style="cursor:pointer" title="Show the units in this band"><td class="l"><span class="rcaret">&#9656;</span> <?= $bk < 0 ? 'No miles' : ($bk >= $NB ? 'Over 650' : $rows[$bk][0] . '-' . $rows[$bk][1]) ?></td><td class="n"><?= number_format($bb['n']) ?></td><td class="n"><?= $ok ? number_format($bb['n'] / $pn * 100, 1) . '%' : '' ?></td><td class="n"><?= $tn($bb['wt']) ?></td><td class="n"><?= $ok ? number_format($bb['wt'] / $pw * 100, 1) . '%' : '' ?></td><td class="n"><?= $ok ? number_format($rows[$bk][2][0], 2) : '' ?></td>
<?php foreach ($cols as $i => $cn): ?><td class="n pc<?= $i ?>"><?= $ok ? $m2($bb['amt'][$i]) : '' ?></td><?php endforeach; ?><td class="n"><?= $ok ? number_format($bb['amt'][0] / $pa * 100, 1) . '%' : '' ?></td><td class="n"><?= $ok ? number_format($run / $pa * 100, 1) . '%' : '' ?></td><td class="l"><?php if ($ok): ?><div style="height:10px;background:#3f7bd0;border-radius:2px;width:<?= max(1, round($bb['amt'][0] / max(0.01, $maxA) * 120)) ?>px"></div><?php endif; ?></td></tr>
<?php $us = $BU[$bk] ?? []; uasort($us, function ($x, $y) { return $y['amt'][0] <=> $x['amt'][0] ?: $y['wt'] <=> $x['wt']; });
foreach ($us as $un => $uu): ?>
      <tr class="unitrow" data-b="<?= $bk ?>" style="display:none"><td class="l" style="padding-left:30px">Unit <?= h($un === '' ? '(none)' : $un) ?></td><td class="n"><?= number_format($uu['n']) ?></td><td class="n"><?= $ok ? number_format($uu['n'] / $pn * 100, 1) . '%' : '' ?></td><td class="n"><?= $tn($uu['wt']) ?></td><td class="n"><?= $ok ? number_format($uu['wt'] / $pw * 100, 1) . '%' : '' ?></td><td class="n"></td>
<?php foreach ($cols as $i => $cn): ?><td class="n pc<?= $i ?>"><?= $ok ? $m2($uu['amt'][$i]) : '' ?></td><?php endforeach; ?><td class="n"><?= $ok ? number_format($uu['amt'][0] / $pa * 100, 1) . '%' : '' ?></td><td class="n"></td><td></td></tr>
<?php endforeach; ?>
<?php endforeach; ?>
      <tr class="tot"><td class="l">Total</td><td class="n"><?= number_format($tot['n']) ?></td><td class="n"></td><td class="n"><?= $tn($tot['wt']) ?></td><td class="n"></td><td class="n"></td>
<?php foreach ($cols as $i => $cn): ?><td class="n"><?= $m2($tot['amt'][$i]) ?></td><?php endforeach; ?><td class="n"></td><td class="n"></td><td></td></tr>
    </tbody></table>

<?php
$UT = [];   // unit -> totals, and its bands
foreach ($BU as $bk2 => $us2) foreach ($us2 as $un2 => $uu2) {
    if (!isset($UT[$un2])) $UT[$un2] = ['n' => 0, 'wt' => 0.0, 'amt' => array_fill(0, 5, 0.0), 'unr' => 0, 'b' => []];
    $UT[$un2]['n'] += $uu2['n']; $UT[$un2]['wt'] += $uu2['wt']; $UT[$un2]['b'][$bk2] = $uu2;
    if ($bk2 < 0 || $bk2 >= $NB) $UT[$un2]['unr'] += $uu2['n']; else for ($i = 0; $i < 5; $i++) $UT[$un2]['amt'][$i] += $uu2['amt'][$i];
}
uasort($UT, function ($x, $y) { return $y['amt'][0] <=> $x['amt'][0] ?: $y['wt'] <=> $x['wt']; });
$pa2 = $tot['amt'][0] > 0 ? $tot['amt'][0] : 1; $ui = 0;
?>
    <h3>Amount paid by unit, then mileage band</h3>
    <p class="sub">Each unit with its total, biggest Current amount first. Click a unit to open its bands, shortest trips first. % of total paid (Current) is of the whole total.</p>
    <table style="width:auto"><thead><tr><th class="l">Unit / Miles</th><th class="n">Orders</th><th class="n">Tonnes paid</th><th class="n">Current $/t</th>
<?php foreach ($cols as $i => $cn): ?><th class="n pc<?= $i ?>"><?= h($cn) ?></th><?php endforeach; ?><th class="n">% of total paid (Current)</th></tr></thead><tbody>
<?php foreach ($UT as $un => $ut): $ui++; ksort($ut['b']); ?>
      <tr class="ugrp" data-u="<?= $ui ?>" style="cursor:pointer;font-weight:600" title="Show the bands for this unit"><td class="l"><span class="rcaret">&#9656;</span> <?= $scope === 'broker' ? 'Unit ' : '' ?><?= h($un === '' ? '(none)' : $un) ?></td><td class="n"><?= number_format($ut['n']) ?></td><td class="n"><?= $tn($ut['wt']) ?></td><td class="n"></td>
<?php foreach ($cols as $i => $cn): ?><td class="n pc<?= $i ?>"><?= $m2($ut['amt'][$i]) ?></td><?php endforeach; ?><td class="n"><?= number_format($ut['amt'][0] / $pa2 * 100, 1) ?>%</td></tr>
<?php foreach ($ut['b'] as $bk3 => $ub): $ok3 = $bk3 >= 0 && $bk3 < $NB; ?>
      <tr class="ubrow" data-u="<?= $ui ?>" style="display:none"><td class="l" style="padding-left:30px"><?= $bk3 < 0 ? 'No miles' : ($bk3 >= $NB ? 'Over 650' : $rows[$bk3][0] . '-' . $rows[$bk3][1]) ?></td><td class="n"><?= number_format($ub['n']) ?></td><td class="n"><?= $tn($ub['wt']) ?></td><td class="n"><?= $ok3 ? number_format($rows[$bk3][2][0], 2) : '' ?></td>
<?php foreach ($cols as $i => $cn): ?><td class="n pc<?= $i ?>"><?= $ok3 ? $m2($ub['amt'][$i]) : '' ?></td><?php endforeach; ?><td class="n"><?= $ok3 ? number_format($ub['amt'][0] / $pa2 * 100, 1) . '%' : '' ?></td></tr>
<?php endforeach; ?>
<?php endforeach; ?>
      <tr class="tot"><td class="l">Total</td><td class="n"><?= number_format($tot['n']) ?></td><td class="n"><?= $tn($tot['wt']) ?></td><td class="n"></td>
<?php foreach ($cols as $i => $cn): ?><td class="n"><?= $m2($tot['amt'][$i]) ?></td><?php endforeach; ?><td class="n"></td></tr>
    </tbody></table>

    <h3>Check an order</h3>
    <p class="sub">The distance used is the order's Billed Miles. Pickup is the Shipper and destination is the Consignee, so compare the two places with the miles. Shows the latest 25 orders in the filters above, or search an order number.</p>
    <form method="get" style="margin:0 0 8px"><?php foreach (['from' => $from, 'to' => $to, 'cb' => $scope === 'all' ? '0' : '1', 'min' => $minT, 'g' => $grp, 's' => $show, 'st' => $stat, 'loc' => $loc] as $hk => $hv): ?><input type="hidden" name="<?= h($hk) ?>" value="<?= h((string)$hv) ?>"><?php endforeach; ?>
      <input type="text" name="ord" value="<?= h($ordQ) ?>" placeholder="Order number" style="padding:4px 6px;font:12px 'Helvetica Neue',Arial,sans-serif"> <button type="submit" class="pick-btn" style="padding:4px 10px">Find</button></form>
    <table style="width:auto"><thead><tr><th class="l">Order</th><th class="l">Pickup date</th><th class="l">Unit</th><th class="l">Pickup (Shipper)</th><th class="l">Destination (Consignee)</th><th class="n">Billed miles</th><th class="l">Band</th><th class="n">Tonnes</th><th class="n">Tonnes paid</th><th class="n">Current $/t</th><th class="n">Amount (Current)</th></tr></thead><tbody>
<?php foreach ($chk as $c): $mi = (float)$c['Mi']; $bd = $mi <= 0 ? -1 : intdiv((int)ceil($mi) - 1, 10); $ok4 = $bd >= 0 && $bd < $NB; $tw = max((float)$c['Wt'], $minT); ?>
      <tr><td class="l"><?= h($c['Ord']) ?></td><td class="l"><?= h($c['Pu']) ?></td><td class="l"><?= h($c['Unit']) ?></td>
        <td class="l"><?= h(trim($c['Sh'] . ($c['ShC'] !== '' ? ', ' . $c['ShC'] : '') . ($c['ShP'] !== '' ? ' ' . $c['ShP'] : ''), ' ,')) ?></td><td class="l"><?= h(trim($c['Co'] . ($c['CoC'] !== '' ? ', ' . $c['CoC'] : '') . ($c['CoP'] !== '' ? ' ' . $c['CoP'] : ''), ' ,')) ?></td>
        <td class="n"><?= number_format($mi, 1) ?></td><td class="l"><?= $bd < 0 ? 'No miles' : ($bd >= $NB ? 'Over 650' : $rows[$bd][0] . '-' . $rows[$bd][1]) ?></td><td class="n"><?= $tn((float)$c['Wt']) ?></td><td class="n"><?= $tn($tw) ?></td>
        <td class="n"><?= $ok4 ? number_format($rows[$bd][2][0], 2) : '' ?></td><td class="n"><?= $ok4 ? $m2($tw * $rows[$bd][2][0]) : '' ?></td></tr>
<?php endforeach; if (!$chk): ?><tr><td class="l" colspan="11">No orders found.</td></tr><?php endif; ?>
    </tbody></table>

<?php endif; ?>

    <details class="rt"><summary>Rate table used ($ per tonne, 21-Oct-2026)</summary>
      <table><thead><tr><th class="l">Miles</th><?php foreach ($cols as $i => $cn): ?><th class="n pc<?= $i ?>"><?= h($cn) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td class="l"><?= $r[0] ?>-<?= $r[1] ?></td><?php foreach ($r[2] as $i => $v): ?><td class="n pc<?= $i ?>"><?= number_format($v, 2) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
      </tbody></table></details>
  </div></div>
</div>

<script>
(function () {
  var rows = document.querySelectorAll('tr.bandrow');
  for (var i = 0; i < rows.length; i++) rows[i].addEventListener('click', function () {
    var b = this.getAttribute('data-b'), open = !this.classList.contains('open');
    this.classList.toggle('open', open); this.querySelector('.rcaret').innerHTML = open ? '&#9662;' : '&#9656;';
    var k = document.querySelectorAll('tr.unitrow[data-b="' + b + '"]');
    for (var j = 0; j < k.length; j++) k[j].style.display = open ? '' : 'none';
  });
  var ug = document.querySelectorAll('tr.ugrp');
  for (var i2 = 0; i2 < ug.length; i2++) ug[i2].addEventListener('click', function () {
    var u = this.getAttribute('data-u'), open = !this.classList.contains('open');
    this.classList.toggle('open', open); this.querySelector('.rcaret').innerHTML = open ? '&#9662;' : '&#9656;';
    var k = document.querySelectorAll('tr.ubrow[data-u="' + u + '"]');
    for (var j = 0; j < k.length; j++) k[j].style.display = open ? '' : 'none';
  });
})();
</script>
</body>
</html>
