<?php
/**
 * Fuel Reporting > Amrize Contract Check.
 *
 * Verifies, from the data, how the Amrize (Lafarge) contract rates are worked out:
 *   1) the FCA fuel price for each month: orders picked up in a month are priced at the average of the FCA weekly prices of the weeks that touch the PREVIOUS month
 *      (a week runs Monday to Sunday, so Mon Sep 28 counts in September: the October price is the September average, see lib.php);
 *   2) the yearly freight-rate (CPI) adjustment on May 1: the change in the average Ontario CPI without energy over the latest 12 months against the 12 before, with the
 *      factor applied to an increase (cpi.php downloads Statistics Canada table 18-10-0004-01);
 *   3) the fuel surcharge billed on every order against the surcharge the contract formula gives:
 *         contract surcharge % = fuel portion x (price - base price) / base price.
 * Read-only: everything goes through report_ro, nothing is written.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-amrize-contract');
$pdo = get_pdo();
require __DIR__ . '/cpi.php';
require __DIR__ . '/lib.php';
$sheet = require __DIR__ . '/amrize-sheet.php';

$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01', strtotime('-11 months'));
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
if ((strtotime($to) - strtotime($from)) > 800 * 86400) $from = date('Y-m-d', strtotime($to . ' -800 days'));
$billText = substr(trim((string)($_GET['bill'] ?? 'amrize, lafarge')), 0, 80);
$billTerms = array_slice(array_values(array_filter(array_map('trim', explode(',', $billText)), 'strlen')), 0, 5);
$brokerOnly = ($_GET['cb'] ?? '') === '1';
$numGet = function ($k, $def) { $v = $_GET[$k] ?? ''; return is_numeric($v) ? (float)$v : $def; };
$base = $numGet('base', 0.90); $por = $numGet('por', 25) / 100; $tol = max(0.0, $numGet('tol', 0.05)); $fac = $numGet('fac', 0.75); $rate0 = $numGet('kb', 12.50);
$wd = in_array($_GET['wt'] ?? '1000', ['1000', '2204.62', '1'], true) ? (float)($_GET['wt'] ?? 1000) : 1000.0;   // what the order weight is in: kilograms, pounds or tonnes
$YEARS = [2025, 2026, 2027];
$RULES = ['touch' => 'any day of the week falls in the month', 'wed' => 'the week\'s Wednesday falls in the month', 'mon' => 'the week starts (its Monday) in the month'];
$rule = isset($RULES[$_GET['rule'] ?? '']) ? $_GET['rule'] : 'touch';
$errors = [];

// ---- FCA weekly prices
$weeks = []; try { $weeks = fca_weeks($pdo); } catch (Throwable $e) { $errors[] = 'FCA prices could not be read: ' . safe_err($e); }
$fcaLast = $weeks ? end($weeks)[0] : null;
$sc = function ($price) use ($base, $por) { return $base > 0 ? $por * ($price - $base) / $base * 100 : null; };   // surcharge % for a price in $/L

// ---- CPI adjustments (May 1): current 12 months (May to April) against the 12 before that
$cpi = cpi_load(($_GET['cpi'] ?? '') === 'refresh');
$cpiRefresh = '?' . http_build_query(array_merge(array_diff_key($_GET, ['cpi' => 1]), ['cpi' => 'refresh']));
$adj = []; $ix = 1.0; $rate = $rate0;
foreach ($YEARS as $y) {
    $cur = []; $prev = []; $ok = true;
    for ($i = 0; $i < 12; $i++) {
        $c = date('Y-m', strtotime(($y - 1) . '-05-01 +' . $i . ' month')); $p = date('Y-m', strtotime(($y - 2) . '-05-01 +' . $i . ' month'));
        if (!isset($cpi['months'][$c]) || !isset($cpi['months'][$p])) { $ok = false; }
        $cur[$c] = $cpi['months'][$c] ?? null; $prev[$p] = $cpi['months'][$p] ?? null;
    }
    $a1 = $ok ? array_sum($cur) / 12 : null; $a0 = $ok ? array_sum($prev) / 12 : null;
    $chg = $ok && $a0 > 0 ? ($a1 / $a0 - 1) * 100 : null;
    $ov = $_GET['c' . $y] ?? ''; $typed = is_numeric($ov) ? (float)$ov : null;
    $use = $typed !== null ? $typed : $chg;
    $app = $use === null ? null : ($use > 0 ? $use * $fac : $use);   // the factor is for an increase; a decrease is applied as it is
    $before = $rate;
    if ($app !== null) { $ix *= 1 + $app / 100; $rate = $rate0 * $ix; }
    $adj[$y] = ['cur' => $cur, 'prev' => $prev, 'a1' => $a1, 'a0' => $a0, 'chg' => $chg, 'typed' => $typed, 'app' => $app, 'ix' => $app === null ? null : $ix, 'rate' => $app === null ? null : $rate, 'before' => $before];
}
$cpiIdx = function ($day) use ($adj, $YEARS) { $i = 1.0; foreach ($YEARS as $y) { if ($day >= $y . '-05-01' && $adj[$y]['app'] !== null) $i *= 1 + $adj[$y]['app'] / 100; } return $i; };

// ---- the contract customer's completed orders, by pickup date (the day the driver arrived at the pickup)
$pdExpr = "CAST(ISNULL(o.[Pickup Arrival], ISNULL(o.[Pickup Departure], o.[Delivery Date Only])) AS date)";
try {
    $hasPA = (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrdersReporting', 'Pickup Arrival')")->fetchColumn() && (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrdersReporting', 'Pickup Departure')")->fetchColumn();
    if (!$hasPA) $pdExpr = "CAST(o.[Delivery Date Only] AS date)";
} catch (Throwable $e) { $pdExpr = "CAST(o.[Delivery Date Only] AS date)"; }
$orders = [];
if ($billTerms) {
    $like = []; $bind = [];
    foreach ($billTerms as $i => $tm) { $like[] = "o.[Bill To] LIKE :b$i"; $bind[":b$i"] = '%' . $tm . '%'; }
    $scope = $brokerOnly ? " AND EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo va WHERE va.Owned = 'Broker' AND LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(va.Number AS varchar(20)), CAST(va.Number AS varchar(20)) + 'T'))" : '';
    try {
        $st = $pdo->prepare("SELECT o.[Order Number] AS Ord, CONVERT(varchar(10), $pdExpr, 120) AS Pu, LTRIM(RTRIM(o.[Bill To])) AS Bill, o.[Line Haul Revenue] AS Lh, o.[Fuel Surcharge] AS Fsc, o.[Total Weight] AS Wt
            FROM [DBA].[dbo].[OrdersReporting] o
            WHERE o.[Order Status] = 'CMP' AND (" . implode(' OR ', $like) . ") AND $pdExpr >= '$from' AND $pdExpr < DATEADD(day, 1, '$to')" . $scope . " ORDER BY $pdExpr, o.[Order Number]");
        $st->execute($bind); $orders = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $errors[] = 'Contract customer orders could not be read: ' . safe_err($e); }
}

// ---- the rate for each order month, and each order checked against it
// the FCA surcharge % published with each week (TL = truckload, from the fuel import's dbo.FuelPriceFcaDetail), shown beside the contract's own % for reference
$tlBy = []; try { foreach ($pdo->query("SELECT CONVERT(varchar(10), EffectiveDate, 120) AS D, CanadaTLPct AS Tl FROM dbo.FuelPriceFcaDetail WHERE CanadaTLPct IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $x) $tlBy[$x['D']] = (float)$x['Tl']; } catch (Throwable $e) { $tlBy = []; }
$rm = []; $monthsAll = [];
for ($d = strtotime(substr($from, 0, 7) . '-01'); $d <= strtotime($to); $d = strtotime('+1 month', $d)) $monthsAll[] = date('Y-m', $d);
foreach ($monthsAll as $m) { $r = fca_rate_month($weeks, $m, $rule); $r['pct'] = $r['avg'] !== null ? $sc($r['avg']) : null; $rm[$m] = $r; }
$rowsOut = []; $mon = [];
foreach ($orders as $o) {
    $lh = (float)$o['Lh']; $fsc = (float)$o['Fsc']; $m = substr($o['Pu'], 0, 7); $wt = (float)$o['Wt'];
    $bp = $lh > 0 ? $fsc / $lh * 100 : null;
    $cp = ($rm[$m]['pct'] ?? null);
    $wp = fca_week_price($weeks, $o['Pu']); $wc = $wp !== null ? $sc($wp) : null;
    $ok = $bp !== null && $cp !== null && abs($bp - $cp) <= $tol; $okW = $bp !== null && $wc !== null && abs($bp - $wc) <= $tol;
    $rowsOut[] = ['ord' => $o['Ord'], 'pu' => $o['Pu'], 'm' => $m, 'bill' => $o['Bill'], 'wt' => $wt, 'lh' => $lh, 'fsc' => $fsc, 'bp' => $bp, 'cp' => $cp, 'wc' => $wc, 'ok' => $ok, 'okW' => $okW];
    $x = &$mon[$m]; if (!isset($x)) $x = ['n' => 0, 'lh' => 0.0, 'fsc' => 0.0, 'wt' => 0.0, 'exp' => 0.0, 'ok' => 0, 'okW' => 0, 'pre' => 0.0, 'modes' => []];
    $x['n']++; $x['lh'] += $lh; $x['fsc'] += $fsc; $x['wt'] += $wt; $x['pre'] += $lh / $cpiIdx($o['Pu']);
    if ($cp !== null) $x['exp'] += $lh * $cp / 100;
    if ($ok) $x['ok']++; if ($okW) $x['okW']++;
    if ($bp !== null) { $k = number_format(round($bp, 1), 1, '.', ''); $x['modes'][$k] = ($x['modes'][$k] ?? 0) + 1; }
    unset($x);
}
ksort($mon);

$money = function ($v) { return $v === null ? '' : ($v < 0 ? '-$' : '$') . number_format(abs((float)$v), 2); };
$pct = function ($v, $d = 3) { return $v === null ? '' : number_format((float)$v, $d) . '%'; };
$cents = function ($v) { return $v === null ? '' : number_format((float)$v * 100, 2); };
$mname = function ($m) { return date('M Y', strtotime($m . '-01')); };
$dshort = function ($d) { return date('M j', strtotime($d)); };
$qs = http_build_query(array_filter(['from' => $from, 'to' => $to, 'bill' => $billText, 'cb' => $brokerOnly ? '1' : ''], 'strlen'));
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / Amrize Contract Check';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Amrize Contract Check</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<style>
  .table-wrap{padding:0 16px 28px;}
  h3{font:700 13px 'Helvetica Neue',Arial,sans-serif; color:var(--navy); margin:22px 0 4px;}
  .sub{font:12px 'Helvetica Neue',Arial,sans-serif; color:var(--muted); margin:0 0 8px; max-width:none; line-height:1.45;}
  td.l, th.l{text-align:left;} td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;} td{font-size:11.5px;} td.nw{white-space:nowrap;} td.wk{white-space:normal; font-size:11px; color:#4b5565;}
  .muted{color:var(--muted);} td.pos{color:#2c6e46;} td.neg{color:#8e2c27;}
  tr.tot td{border-top:2px solid var(--navy); font-weight:700; background:#f6f4ee;} tr.bad td{background:#fdf1f0;}
  .pill{display:inline-block; padding:1px 7px; border-radius:9px; font:600 10.5px 'Helvetica Neue',Arial,sans-serif; background:#e5e7eb; color:#4b5563;} .pill.ok{background:#dcefe3; color:#245c3a;} .pill.bad{background:#fbeae8; color:#8e2c27;} .pill.warn{background:#fbf3e1; color:#7a5410;}
  th.srt{cursor:pointer; user-select:none;} th.srt:hover{text-decoration:underline;}
  .pin{width:74px; background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px; padding:4px 6px; font:11.5px 'Helvetica Neue',Arial,sans-serif; text-align:right;}
  .ctl-note{font:10.5px 'Helvetica Neue',Arial,sans-serif; color:#5c6b82;}
  .warnbox{background:#fbf3e1; color:#7a5410; border:1px solid #ecd9a8; border-radius:6px; padding:8px 12px; font:12px 'Helvetica Neue',Arial,sans-serif; margin:10px 0;}
  details.sched{margin:6px 0 10px; font:12px 'Helvetica Neue',Arial,sans-serif;} details.sched summary{cursor:pointer; color:var(--navy); font-weight:600;} details.sched table{width:auto; margin-top:6px;}
</style>
</head>
<body data-page="fuel-amrize-contract">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <div class="control-group"><span class="control-group-label">Date range (pickup date)</span>
        <div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="<?= h($from) ?>"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="<?= h($to) ?>"></div></div></div>
      <div class="control-group"><span class="control-group-label">Contract customer (Bill To contains)</span>
        <div class="control-group-row"><input type="text" name="bill" class="text-input" value="<?= h($billText) ?>" placeholder="amrize, lafarge"></div></div>
      <div class="control-group"><span class="control-group-label">Contract orders</span>
        <div class="control-group-row"><select name="cb" class="unit-select"><option value="">All trucks</option><option value="1"<?= $brokerOnly ? ' selected' : '' ?>>Broker trucks only</option></select></div></div>
      <div class="control-group"><span class="control-group-label" title="Which FCA weeks make up a month's average">A week counts in a month when</span><div class="control-group-row"><select name="rule" class="unit-select"><?php foreach ($RULES as $k => $lbl): ?><option value="<?= h($k) ?>"<?= $k === $rule ? ' selected' : '' ?>><?= h(ucfirst($lbl)) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Base price $/L</span><div class="control-group-row"><input type="number" class="pin" name="base" step="0.01" value="<?= h((string)$base) ?>"></div></div>
      <div class="control-group"><span class="control-group-label">Fuel portion %</span><div class="control-group-row"><input type="number" class="pin" name="por" step="1" value="<?= h((string)($por * 100)) ?>"></div></div>
      <div class="control-group"><span class="control-group-label" title="A billed % within this many points of the contract % counts as matching">Tolerance (points)</span><div class="control-group-row"><input type="number" class="pin" name="tol" step="0.01" value="<?= h((string)$tol) ?>"></div></div>
      <div class="control-group"><span class="control-group-label" title="Applied to a CPI increase (a decrease is applied as it is)">CPI factor</span><div class="control-group-row"><input type="number" class="pin" name="fac" step="0.01" value="<?= h((string)$fac) ?>"></div></div>
      <div class="control-group"><span class="control-group-label">Base freight rate $/MT (example)</span><div class="control-group-row"><input type="number" class="pin" name="kb" step="0.01" value="<?= h((string)$rate0) ?>"></div></div>
      <?php foreach ($YEARS as $y): ?><div class="control-group"><span class="control-group-label" title="Leave empty to use Statistics Canada's figure">CPI change May 1, <?= $y ?> % (override)</span><div class="control-group-row"><input type="number" class="pin" name="c<?= $y ?>" step="0.01" value="<?= $adj[$y]['typed'] !== null ? h((string)$adj[$y]['typed']) : '' ?>"></div></div><?php endforeach; ?>
      <div class="control-group"><span class="control-group-label">Weight is in</span><div class="control-group-row"><select name="wt" class="unit-select"><option value="1000"<?= $wd == 1000 ? ' selected' : '' ?>>kilograms</option><option value="2204.62"<?= $wd == 2204.62 ? ' selected' : '' ?>>pounds</option><option value="1"<?= $wd == 1 ? ' selected' : '' ?>>tonnes</option></select></div></div>
      <div class="control-group"><div class="control-group-row"><button type="submit" class="pick-btn">Load</button></div></div>
    </form>
  </header>
  <div class="body"><div class="table-wrap" id="out">
<?php foreach ($errors as $e): ?><div class="load-error"><?= h($e) ?></div><?php endforeach; ?>
<?php if ($fcaLast !== null && (strtotime('today') - strtotime($fcaLast)) > 14 * 86400): ?><div class="warnbox">FCA prices not updated since the week of <?= h(date('D, M j, Y', strtotime($fcaLast))) ?>. The FCA file is dropped about weekly; later months show &ldquo;so far&rdquo; or no price.</div><?php endif; ?>

    <h3>1. FCA price by month</h3>
    <p class="sub">A week of FCA prices runs Monday to Sunday. Orders picked up in a month are priced at the <b>average of the weeks that count in the previous month</b>: the October price is the September average. Which weeks count in a month is set at the top (now: <b>a week counts when <?= h($RULES[$rule]) ?></b>); with &ldquo;any day&rdquo;, the week of Mon Sep 28 (Sep 28 to Oct 4) counts in September. The contract surcharge % is fuel portion &times; (price &minus; base) &divide; base.</p>
    <table id="fTbl"><thead><tr><th class="l">Orders picked up in</th><th class="l">Priced from</th><th class="l">Weeks counted (week of: &cent;/L)</th><th class="n">Weeks</th><th class="n">Average &cent;/L</th><th class="n">Average $/L</th><th class="n">Contract surcharge %</th><th class="n" title="Average of the FCA's own published truckload (TL) surcharge % for the weeks counted. For reference: the Amrize contract % is worked out from the price.">FCA TL % (avg)</th></tr></thead><tbody>
<?php foreach (array_reverse($monthsAll) as $m): $r = $rm[$m]; $tlv = []; foreach ($r['weeks'] as $w) if (isset($tlBy[$w[0]])) $tlv[] = $tlBy[$w[0]]; ?>
      <tr><td class="l nw"><?= h($mname($m)) ?></td><td class="l nw"><?= h($mname($r['basis'])) ?><?= $r['partial'] ? ' <span class="pill warn" title="The latest FCA week does not reach the end of the month yet">so far</span>' : '' ?></td>
        <td class="l wk"><?= $r['weeks'] ? h(implode(', ', array_map(function ($w) use ($dshort, $cents) { return $dshort($w[0]) . ': ' . $cents($w[1]); }, $r['weeks']))) : '<span class="muted">no FCA weeks</span>' ?></td>
        <td class="n"><?= count($r['weeks']) ?></td><td class="n"><?= $r['avg'] !== null ? h(number_format($r['avg'] * 100, 3)) : '' ?></td><td class="n"><?= $r['avg'] !== null ? h(number_format($r['avg'], 5)) : '' ?></td><td class="n"><?= h($pct($r['pct'])) ?></td><td class="n"><?= $tlv ? h(number_format(array_sum($tlv) / count($tlv), 1)) . '%' . (count($tlv) < count($r['weeks']) ? ' <span class="muted" title="Some weeks have no TL % yet">*</span>' : '') : '' ?></td></tr>
<?php endforeach; ?>
    </tbody></table>

    <h3>2. Amrize&rsquo;s sheet compared with ours</h3>
    <p class="sub">Amrize&rsquo;s own fuel surcharge sheet (supplied <?= h(date('M j, Y', strtotime($sheet['as_of']))) ?>; Freight Carriers Association of Canada prices, .90 fuel program) against this page. <b>Amrize math</b> works their surcharge % out again from their own price with the formula (portion &times; (price &minus; base) &divide; base): a difference there would be an error in their sheet. <b>Our price</b> is the average of the FCA weeks in our data under the rule chosen at the top. The last three columns show whether each rule reproduces their price (within 0.1 &cent;), so you can see which way of counting the weeks their sheet follows. The surcharge actually billed (from table 5&rsquo;s orders, when the dates include them) is compared with their %.</p>
<?php
$tolP = 0.06; $mt = []; foreach ($sheet['months'] as $ym => $sv) {
    $ours = fca_rate_month($weeks, $ym, $rule); $rr = [];
    foreach (array_keys($RULES) as $k) { $o2 = fca_rate_month($weeks, $ym, $k); $rr[$k] = $o2['avg'] !== null ? $o2['avg'] * 100 : null; }
    $mt[$ym] = ['sv' => $sv, 'ours' => $ours, 'rr' => $rr];
} ?>
    <table id="sTbl"><thead><tr><th class="l">Orders picked up in</th><th class="n">Amrize price &cent;/L</th><th class="n">Amrize surcharge %</th><th class="n" title="Their price put through the formula">Amrize math %</th><th class="n" title="Amrize&rsquo;s % minus the formula on their own price, in points">Their error (points)</th><th class="n">Our price &cent;/L</th><th class="n">Our surcharge %</th><th class="n" title="Our price minus Amrize&rsquo;s, in cents per litre">Price difference &cent;/L</th><th class="n" title="Our surcharge % minus Amrize&rsquo;s, in points">% difference (points)</th><th class="n">Billed %</th><th class="n" title="Billed % minus Amrize&rsquo;s %, in points">Billed &minus; Amrize (points)</th><th class="l" title="Does counting the weeks this way reproduce Amrize&rsquo;s price?">Any day</th><th class="l">Wednesday</th><th class="l">Monday</th></tr></thead><tbody>
<?php foreach ($mt as $ym => $x): $ap = $x['sv'][0]; $apc = $x['sv'][1]; $am = $sc($ap / 100); $op = $x['ours']['avg'] !== null ? $x['ours']['avg'] * 100 : null; $oc = $op !== null ? $sc($op / 100) : null;
    $bpm = isset($mon[$ym]) && $mon[$ym]['lh'] > 0 ? $mon[$ym]['fsc'] / $mon[$ym]['lh'] * 100 : null; ?>
      <tr><td class="l nw"><?= h($mname($ym)) ?></td><td class="n"><?= h(number_format($ap, 1)) ?></td><td class="n"><?= $apc !== null ? h($pct($apc)) : '<span class="muted">not shown</span>' ?></td><td class="n"><?= h($pct($am)) ?></td>
        <td class="n <?= $apc === null ? '' : (abs($apc - $am) <= 0.006 ? 'pos' : 'neg') ?>"><?= $apc !== null ? h(number_format($apc - $am, 3)) : '' ?></td>
        <td class="n"><?= $op !== null ? h(number_format($op, 3)) . ($x['ours']['partial'] ? ' <span class="muted">so far</span>' : '') : '<span class="muted">no weeks</span>' ?></td><td class="n"><?= h($pct($oc)) ?></td>
        <td class="n <?= $op === null ? '' : (abs($op - $ap) <= $tolP ? 'pos' : 'neg') ?>"><?= $op !== null ? h(number_format($op - $ap, 3)) : '' ?></td><td class="n <?= $oc === null || $apc === null ? '' : (abs($oc - $apc) <= 0.05 ? 'pos' : 'neg') ?>"><?= $oc !== null && $apc !== null ? h(number_format($oc - $apc, 3)) : '' ?></td>
        <td class="n"><?= h($pct($bpm)) ?></td><td class="n <?= $bpm === null || $apc === null ? '' : (abs($bpm - $apc) <= $tol ? 'pos' : 'neg') ?>"><?= $bpm !== null && $apc !== null ? h(number_format($bpm - $apc, 3)) : '' ?></td>
<?php foreach (['touch', 'wed', 'mon'] as $k): $v = $x['rr'][$k]; ?>        <td class="l nw"><?php if ($v === null): ?><span class="muted">&mdash;</span><?php elseif (abs($v - $ap) <= $tolP): ?><span class="pill ok">Yes <?= h(number_format($v, 2)) ?></span><?php else: ?><span class="pill bad">No <?= h(number_format($v, 2)) ?></span><?php endif; ?></td>
<?php endforeach; ?>      </tr>
<?php endforeach; ?>
    </tbody></table>
    <details class="sched"><summary>Amrize&rsquo;s weekly prices against ours</summary><table><thead><tr><th class="l">Week of</th><th class="n">Amrize &cent;/L</th><th class="n">Ours &cent;/L</th><th class="n">Difference</th></tr></thead><tbody>
<?php $ourW = []; foreach ($weeks as $w) $ourW[$w[0]] = $w[1] * 100; foreach ($sheet['weeks'] as $d => $ap): $op = $ourW[$d] ?? null; ?>
      <tr><td class="l nw"><?= h(date('D, M j, Y', strtotime($d))) ?></td><td class="n"><?= h(number_format($ap, 2)) ?></td><td class="n"><?= $op !== null ? h(number_format($op, 2)) : '<span class="muted">not in our data</span>' ?></td><td class="n <?= $op === null ? '' : (abs($op - $ap) <= 0.006 ? 'pos' : 'neg') ?>"><?= $op !== null ? h(number_format($op - $ap, 2)) : '' ?></td></tr>
<?php endforeach; ?>
    </tbody></table></details>

    <h3>3. Freight-rate adjustment (CPI), each May 1</h3>
    <p class="sub">On May 1 the freight rates move by the percent change in the average Ontario CPI without energy over the latest 12 months (May to April) compared with the 12 months before that. The factor (<?= h((string)$fac) ?>) is applied when the change is an increase. The index values are Statistics Canada&rsquo;s table 18-10-0004-01, Ontario, all-items excluding energy<?= $cpi['months'] ? ' (latest month ' . h(array_key_last($cpi['months'])) . ', downloaded ' . h(date('Y-m-d', (int)$cpi['fetched'])) . ')' : '' ?>. <?php if ($cpi['error']): ?><span style="color:#8e2c27"><?= h($cpi['error']) ?>.</span> <?php endif; ?><a href="<?= h($cpiRefresh) ?>">Refresh now</a></p>
    <table id="cTbl"><thead><tr><th class="l">Adjustment date</th><th class="n" title="Average of the 12 index values, May of the year before to April">Average, latest 12 months</th><th class="n">Average, the 12 before</th><th class="n">CPI change</th><th class="n">Applied (after factor)</th><th class="n">Index since May 2024</th><th class="n">Rate $/MT (example)</th><th class="n">Change $/MT</th></tr></thead><tbody>
      <tr><td class="l">May 1, 2024 (base)</td><td></td><td></td><td></td><td></td><td class="n">1.0000</td><td class="n"><?= h($money($rate0)) ?></td><td></td></tr>
<?php foreach ($YEARS as $y): $a = $adj[$y]; ?>
<?php if ($a['app'] === null): ?>      <tr><td class="l">May 1, <?= $y ?></td><td class="n muted" colspan="7">Not enough index months yet (needs May <?= $y - 2 ?> to April <?= $y ?>). Type a CPI change above to use it.</td></tr>
<?php else: ?>      <tr><td class="l">May 1, <?= $y ?></td><td class="n"><?= $a['a1'] !== null ? h(number_format($a['a1'], 3)) : '' ?></td><td class="n"><?= $a['a0'] !== null ? h(number_format($a['a0'], 3)) : '' ?></td><td class="n"><?= h($pct($a['typed'] !== null ? $a['typed'] : $a['chg'])) ?><?= $a['typed'] !== null ? ' <span class="muted">typed</span>' : '' ?></td><td class="n"><?= h($pct($a['app'])) ?></td><td class="n"><?= h(number_format($a['ix'], 4)) ?></td><td class="n"><?= h($money($a['rate'])) ?></td><td class="n"><?= h($money($a['rate'] - $a['before'])) ?></td></tr>
<?php endif; endforeach; ?>
    </tbody></table>
<?php foreach ($YEARS as $y): $a = $adj[$y]; if ($a['a1'] === null) continue; ?>
    <details class="sched"><summary>The 24 index values behind May 1, <?= $y ?></summary><table><thead><tr><th class="l">Latest 12 months</th><th class="n">Index</th><th class="l">The 12 before</th><th class="n">Index</th></tr></thead><tbody>
<?php $cu = array_keys($a['cur']); $pr = array_keys($a['prev']); for ($i = 0; $i < 12; $i++): ?>
      <tr><td class="l"><?= h($mname($cu[$i])) ?></td><td class="n"><?= h(number_format($a['cur'][$cu[$i]], 1)) ?></td><td class="l"><?= h($mname($pr[$i])) ?></td><td class="n"><?= h(number_format($a['prev'][$pr[$i]], 1)) ?></td></tr>
<?php endfor; ?>
      <tr class="tot"><td class="l">Average</td><td class="n"><?= h(number_format($a['a1'], 3)) ?></td><td class="l">Average</td><td class="n"><?= h(number_format($a['a0'], 3)) ?></td></tr>
    </tbody></table></details>
<?php endforeach; ?>

<?php if (!$billTerms): ?><div class="warnbox">No contract customer is typed above.</div>
<?php elseif (!$orders && !$errors): ?><div class="warnbox">No completed orders found with a Bill To containing <?= h(implode(' or ', $billTerms)) ?> and a pickup date in these dates.</div><?php endif; ?>
<?php if ($orders): ?>
    <h3>4. Fuel surcharge by month</h3>
    <p class="sub">Each order&rsquo;s billed % (surcharge &divide; line haul) against the contract % for its pickup month from table 1. <b>Orders matching</b> counts the orders within the tolerance. <b>Most common billed %</b> is the billed percent (to 0.1) on most orders. <b>CPI index</b> is the freight-rate index from table 2 and <b>Billed % of pre-CPI line haul</b> is the surcharge &divide; the line haul before those adjustments, in case the surcharge is worked on the unadjusted rate.</p>
    <table id="mTbl"><thead><tr><th class="l">Month</th><th class="n">Orders</th><th class="n">Line haul</th><th class="n" title="Line haul divided by the order weight, in tonnes">Line haul $/tonne</th><th class="n">CPI index</th><th class="n">FCA price $/L</th><th class="n">Contract surcharge %</th><th class="n">Billed %</th><th class="n">Billed % of pre-CPI line haul</th><th class="n" title="Billed % minus the contract %, in points">Difference (points)</th><th class="n">Most common billed %</th><th class="n">Orders matching</th><th class="n">Contract surcharge $</th><th class="n">Surcharge billed</th><th class="n" title="Surcharge billed less the contract surcharge: positive means billed more than the contract">Billed less contract $</th></tr></thead><tbody>
<?php $T = ['n' => 0, 'lh' => 0.0, 'fsc' => 0.0, 'exp' => 0.0, 'ok' => 0];
foreach ($mon as $m => $x):
    $cp = $rm[$m]['pct'] ?? null; $bp = $x['lh'] > 0 ? $x['fsc'] / $x['lh'] * 100 : null; $diff = $bp !== null && $cp !== null ? $bp - $cp : null;
    $ixm = $x['pre'] > 0 ? $x['lh'] / $x['pre'] : 1; arsort($x['modes']); $mode = $x['modes'] ? array_key_first($x['modes']) : null;
    foreach (['n', 'lh', 'fsc', 'exp', 'ok'] as $k) $T[$k] += $x[$k]; ?>
      <tr><td class="l nw"><?= h($mname($m)) ?></td><td class="n"><?= (int)$x['n'] ?></td><td class="n"><?= h($money($x['lh'])) ?></td><td class="n"><?= $x['wt'] > 0 ? h($money($x['lh'] / ($x['wt'] / $wd))) : '' ?></td><td class="n"><?= abs($ixm - 1) > 1e-9 ? h(number_format($ixm, 4)) : '' ?></td>
        <td class="n"><?= isset($rm[$m]['avg']) ? h(number_format($rm[$m]['avg'], 5)) . ($rm[$m]['partial'] ? ' <span class="muted">so far</span>' : '') : '<span class="muted">no price</span>' ?></td><td class="n"><?= h($pct($cp)) ?></td><td class="n"><?= h($pct($bp)) ?></td>
        <td class="n"><?= $bp !== null && abs($ixm - 1) > 1e-9 && $x['pre'] > 0 ? h($pct($x['fsc'] / $x['pre'] * 100)) : '' ?></td>
        <td class="n <?= $diff === null ? '' : (abs($diff) <= $tol ? 'pos' : 'neg') ?>"><?= $diff === null ? '' : h(number_format($diff, 3)) ?></td><td class="n"><?= $mode !== null ? h($mode . '% (' . $x['modes'][$mode] . ')') : '' ?></td><td class="n"><?= (int)$x['ok'] ?> of <?= (int)$x['n'] ?></td>
        <td class="n"><?= $cp !== null ? h($money($x['exp'])) : '' ?></td><td class="n"><?= h($money($x['fsc'])) ?></td><td class="n <?= $cp === null || abs($x['fsc'] - $x['exp']) < 0.5 ? '' : ($x['fsc'] > $x['exp'] ? 'pos' : 'neg') ?>"><?= $cp !== null ? h($money($x['fsc'] - $x['exp'])) : '' ?></td></tr>
<?php endforeach; ?>
      <tr class="tot"><td class="l">Total</td><td class="n"><?= (int)$T['n'] ?></td><td class="n"><?= h($money($T['lh'])) ?></td><td></td><td></td><td></td><td></td><td class="n"><?= $T['lh'] > 0 ? h($pct($T['fsc'] / $T['lh'] * 100)) : '' ?></td><td></td><td></td><td></td><td class="n"><?= (int)$T['ok'] ?> of <?= (int)$T['n'] ?></td><td class="n"><?= h($money($T['exp'])) ?></td><td class="n"><?= h($money($T['fsc'])) ?></td><td class="n"><?= h($money($T['fsc'] - $T['exp'])) ?></td></tr>
    </tbody></table>

    <h3>5. All orders</h3>
    <p class="sub">One row per completed order, by pickup date. <b>Contract %</b> is for the order&rsquo;s pickup month (table 1). For reference, <b>That week&rsquo;s %</b> is what the FCA price of the week of the pickup would give. Click a heading to sort.</p>
    <div class="controls" style="margin:4px 0 8px;color:#1b2430">
      <label class="ctl-note">Show <select id="oShow" class="unit-select" style="background:#fff;color:#1b2430;border-color:#cdd3dc"><option value="">All orders</option><option value="nomatch">Billed % does not match the contract %</option><option value="nolh">No line haul on the order</option><option value="noprice">No FCA price for the month</option></select></label>
      <label class="ctl-note">Search <input type="text" id="oQ" class="text-input" placeholder="order or customer" style="background:#fff;color:#1b2430;border-color:#cdd3dc"></label>
      <span class="ctl-note" id="oCount"></span>
    </div>
    <table id="oTbl"><thead><tr><th class="l srt">Pickup date</th><th class="l srt">Order</th><th class="l srt">Bill To</th><th class="n srt" title="Order weight in tonnes">Weight (t)</th><th class="n srt">Line haul</th><th class="n srt">Surcharge billed</th><th class="n srt" title="Surcharge billed divided by line haul">Billed %</th><th class="n srt" title="Contract surcharge % for the pickup month (table 1)">Contract %</th><th class="n srt" title="Billed % minus the contract %, in points">Difference (points)</th><th class="n srt" title="Surcharge billed less line haul x the contract %">Billed less contract $</th><th class="n srt" title="The % the FCA price of the week of the pickup would give, for reference">That week&rsquo;s %</th><th class="l srt">Result</th></tr></thead><tbody>
<?php foreach ($rowsOut as $r):
    $dd = $r['bp'] !== null && $r['cp'] !== null ? $r['bp'] - $r['cp'] : null; $dm = $r['cp'] !== null ? $r['fsc'] - $r['lh'] * $r['cp'] / 100 : null;
    $flag = $r['lh'] <= 0 ? 'nolh' : ($r['cp'] === null ? 'noprice' : (!$r['ok'] ? 'nomatch' : '')); ?>
      <tr data-f="<?= h($flag) ?>" data-q="<?= h(strtolower($r['ord'] . ' ' . $r['bill'])) ?>"<?= ($flag === 'nomatch' || $flag === 'nolh') ? ' class="bad"' : '' ?>>
        <td class="l nw" data-v="<?= h($r['pu']) ?>"><?= h(date('D, M j, Y', strtotime($r['pu']))) ?></td><td class="l nw"><?= h($r['ord']) ?></td><td class="l"><?= h($r['bill']) ?></td>
        <td class="n" data-v="<?= $r['wt'] / $wd ?>"><?= $r['wt'] > 0 ? h(number_format($r['wt'] / $wd, 2)) : '' ?></td><td class="n" data-v="<?= $r['lh'] ?>"><?= h($money($r['lh'])) ?></td><td class="n" data-v="<?= $r['fsc'] ?>"><?= h($money($r['fsc'])) ?></td>
        <td class="n" data-v="<?= $r['bp'] ?>"><?= h($pct($r['bp'])) ?></td><td class="n" data-v="<?= $r['cp'] ?>"><?= $r['cp'] !== null ? h($pct($r['cp'])) : '<span class="muted">no price</span>' ?></td>
        <td class="n <?= $dd === null ? '' : (abs($dd) <= $tol ? 'pos' : 'neg') ?>" data-v="<?= $dd ?>"><?= $dd === null ? '' : h(number_format($dd, 3)) ?></td>
        <td class="n <?= $dm === null || abs($dm) < 0.005 ? '' : ($dm > 0 ? 'pos' : 'neg') ?>" data-v="<?= $dm ?>"><?= h($money($dm)) ?></td><td class="n" data-v="<?= $r['wc'] ?>"><?= h($pct($r['wc'])) ?></td>
        <td class="l nw"><?php if ($r['lh'] <= 0): ?><span class="pill warn">No line haul</span><?php elseif ($r['cp'] === null): ?><span class="pill warn">No price</span><?php elseif ($r['ok']): ?><span class="pill ok">Matches</span><?php else: ?><span class="pill bad">Differs</span><?php endif; ?></td></tr>
<?php endforeach; ?>
    </tbody></table>
    <p class="sub">Currency is not converted: amounts are added as they appear on the orders.</p>
<?php endif; ?>
  </div></div>
</div>
<script>
(function () {
  "use strict";
  var $ = function (i) { return document.getElementById(i); }, tbl = $('oTbl'); if (!tbl) return;
  var rows = Array.prototype.slice.call(tbl.tBodies[0].rows);
  function show() {
    var f = $('oShow').value, q = $('oQ').value.trim().toLowerCase(), n = 0;
    rows.forEach(function (r) { var ok = (!f || r.dataset.f === f) && (!q || r.dataset.q.indexOf(q) >= 0); r.hidden = !ok; if (ok) n++; });
    $('oCount').textContent = n + ' of ' + rows.length + ' orders';
  }
  $('oShow').addEventListener('change', show); $('oQ').addEventListener('input', show); show();
  tbl.tHead.addEventListener('click', function (e) {
    var th = e.target.closest('th'); if (!th) return; var i = th.cellIndex, num = th.classList.contains('n'), dir = (tbl.dataset.sc == i && tbl.dataset.sd === 'asc') ? 'desc' : 'asc';
    function v(r) { var c = r.cells[i], t = c.dataset.v !== undefined ? c.dataset.v : c.textContent.trim(); return num ? (t === '' ? -1e18 : parseFloat(t)) : t; }
    rows.sort(function (a, b) { var x = v(a), y = v(b), r = num ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true, sensitivity: 'base'}); return dir === 'asc' ? r : -r; });
    rows.forEach(function (r) { tbl.tBodies[0].appendChild(r); }); tbl.dataset.sc = i; tbl.dataset.sd = dir;
  });
})();
</script>
</body>
</html>
