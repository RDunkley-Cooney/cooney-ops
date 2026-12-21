<?php
$pageTitle = 'Fuel Transactions';
/**
 * Fuel Reporting > Fuel Transactions: every fuel purchase and yard draw from the one table, dbo.vFuelTransaction.
 * Sources: PetroPass, CardFile, YardPump, YardSheet, Invoice, TankMonitor. Direction is Truck or Tank. Counted = 1 rows are the ones that add up;
 * the rest are duplicates of a row that is counted (a daily row later covered by the monthly one, say) and are hidden unless asked for.
 * Tab 2 is the monthly summary from dbo.vFuelTransactionMonth. Read only.
 */
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/fuel-table.php';
require_once __DIR__ . '/../../includes/ui.php';
require_page_access('fuel-transactions');
$pdo = get_pdo();
ini_set('max_execution_time', 120); set_time_limit(120);
$CAP = 5000;

[$from, $to, $rng, $mo, $qt] = ft_range('thismonth');
$srcSel = trim((string)($_GET['src'] ?? '')); $dirSel = trim((string)($_GET['dir'] ?? '')); $prodSel = trim((string)($_GET['p'] ?? '')); $siteSel = trim((string)($_GET['site'] ?? ''));
$unitSel = trim((string)($_GET['unit'] ?? '')); $drvSel = trim((string)($_GET['drv'] ?? '')); $all = ($_GET['all'] ?? '') === '1';
foreach (['srcSel', 'dirSel', 'prodSel', 'siteSel', 'unitSel', 'drvSel'] as $v) if (strlen($$v) > 80) $$v = substr($$v, 0, 80);
$like = function ($s) { return '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $s) . '%'; };

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Fuel Transactions';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-transactions');
fuel_shell_loading();   // the page shows its menu and a Loading pill while the queries below run
$err = ''; $rows = []; $agg = []; $pick = ['Source' => [], 'Direction' => [], 'ProductType' => [], 'Site' => []]; $month = []; $monthErr = '';
$where = "TransDate >= :a AND TransDate < DATEADD(day, 1, :b)"; $p = [':a' => $from, ':b' => $to];
if (!$all) $where .= " AND Counted = 1";
$w2 = $where;
try {   // pick lists come from the chosen dates only
    $st = $pdo->prepare("SELECT DISTINCT Source, Direction, ProductType, Site FROM dbo.vFuelTransaction WHERE $where"); $st->execute($p);
    foreach ($st->fetchAll() as $r) foreach ($pick as $k => $_) { $v = trim((string)($r[$k] ?? '')); if ($v !== '') $pick[$k][$v] = $v; }
    foreach ($pick as $k => $_) ksort($pick[$k]);
    if ($srcSel !== '') { $w2 .= " AND Source = :src"; $p[':src'] = $srcSel; }
    if ($dirSel !== '') { $w2 .= " AND Direction = :dir"; $p[':dir'] = $dirSel; }
    if ($prodSel !== '') { $w2 .= " AND ProductType = :prod"; $p[':prod'] = $prodSel; }
    if ($siteSel !== '') { $w2 .= " AND Site = :site"; $p[':site'] = $siteSel; }
    if ($unitSel !== '') { $w2 .= " AND VehicleNumber LIKE :unit"; $p[':unit'] = $like($unitSel); }
    if ($drvSel !== '') { $w2 .= " AND DriverName LIKE :drv"; $p[':drv'] = $like($drvSel); }
    $st = $pdo->prepare("SELECT COUNT(*) AS N, SUM(CASE WHEN Counted = 1 THEN 1 ELSE 0 END) AS NC, SUM(CASE WHEN Counted = 1 THEN Litres ELSE 0 END) AS L, SUM(CASE WHEN Counted = 1 THEN Amount ELSE 0 END) AS A,
        SUM(CASE WHEN Counted = 1 AND Direction = 'Truck' THEN Litres ELSE 0 END) AS TL, SUM(CASE WHEN Counted = 1 AND Direction = 'Tank' THEN Litres ELSE 0 END) AS KL,
        COUNT(DISTINCT CASE WHEN Counted = 1 AND Direction = 'Truck' THEN VehicleNumber END) AS Trucks FROM dbo.vFuelTransaction WHERE $w2");
    $st->execute($p); $agg = $st->fetch() ?: [];
    $taxAgg = []; $taxMonth = [];
    try {   // PetroPass sales tax (HST / PST added on top; FET, PRT, carbon and urban tax are already inside the price, so never added)
        $st = $pdo->prepare("SELECT SUM(CASE WHEN Counted = 1 THEN HST ELSE 0 END) AS H, SUM(CASE WHEN Counted = 1 THEN PST ELSE 0 END) AS P FROM dbo.vFuelTransaction WHERE $w2"); $st->execute($p); $taxAgg = $st->fetch() ?: [];
        {
            $st = $pdo->prepare("SELECT MonthStart, SUM(HST) AS HST, SUM(PST) AS PST, SUM(HST) + SUM(PST) AS TaxTotal, SUM(SubTotal) AS SubTotal FROM dbo.vFuelTransaction WHERE $w2 AND Counted = 1 AND (HST IS NOT NULL OR PST IS NOT NULL) GROUP BY MonthStart ORDER BY MonthStart DESC"); $st->execute($p); $taxMonth = $st->fetchAll();
        }
    } catch (Throwable $e) { $taxAgg = []; $taxMonth = []; }
    {
        $st = $pdo->prepare("SELECT TOP ($CAP) * FROM dbo.vFuelTransaction WHERE $w2 ORDER BY TransDate DESC, TransDateTime DESC"); $st->execute($p); $rows = $st->fetchAll();
    }
    {
        try {
            $st = $pdo->prepare("SELECT * FROM dbo.vFuelTransactionMonth WHERE MonthStart >= DATEADD(month, DATEDIFF(month, 0, :a), 0) AND MonthStart < DATEADD(month, 1, DATEADD(month, DATEDIFF(month, 0, :b), 0)) ORDER BY MonthStart DESC");
            $st->execute([':a' => $from, ':b' => $to]); $month = $st->fetchAll();
            if ($month) {   // same filters as the other tab, applied to whichever of these columns the view has
                foreach (['Direction' => $dirSel, 'Source' => $srcSel, 'ProductType' => $prodSel, 'Product' => $prodSel, 'Site' => $siteSel] as $col => $val) {
                    $k = ft_ci($month[0], $col); if ($val !== '' && $k !== null) $month = array_values(array_filter($month, function ($r) use ($k, $val) { return trim((string)$r[$k]) === $val; }));
                }
            }
        } catch (Throwable $e) { $monthErr = 'The monthly summary could not be read: ' . safe_err($e); }
    }
} catch (Throwable $e) { $err = 'The fuel transactions could not be read: ' . safe_err($e); }

$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach (ft_presets() as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$clr = "this.form.mo.value=''; this.form.qt.value=''";
$ctl = '<form method="get" id="ftForm" class="dbx-ctl"><select name="r" class="month-select" onchange="' . $clr . '">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '">'
     . '<select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select>'
     . ui_select('src', ['' => 'All sources'] + $pick['Source'], $srcSel) . ui_select('dir', ['' => 'Trucks and tanks'] + $pick['Direction'], $dirSel) . ui_select('p', ['' => 'All products'] + $pick['ProductType'], $prodSel) . ui_select('site', ['' => 'All sites'] + $pick['Site'], $siteSel) . '</form>';
fuel_shell_loaded();
fuel_shell_head('Fuel Transactions', $ctl);
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#ftForm select, #ftForm input[type=date], input[form=ftForm][type=checkbox]"), function (i) { i.addEventListener("change", function () { var p = document.getElementById("fxLoad"); if (p) p.classList.add("on"); document.body.classList.add("fx-busy"); setTimeout(function () { document.getElementById("ftForm").submit(); }, 60); }); });
Array.prototype.forEach.call(document.querySelectorAll("input.ftTxt"), function (i) { var f = document.getElementById("ftForm"); i.addEventListener("keydown", function (e) { if (e.key === "Enter") { var p = document.getElementById("fxLoad"); if (p) p.classList.add("on"); setTimeout(function () { f.submit(); }, 60); } }); i.addEventListener("blur", function () { if (i.defaultValue !== i.value) { var p = document.getElementById("fxLoad"); if (p) p.classList.add("on"); setTimeout(function () { f.submit(); }, 60); } }); });</script>';
?>
<style>
  #ftStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #ftStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #ftStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #ftStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
  @media (max-width:1500px){ #ftStats{grid-template-columns:repeat(auto-fit,minmax(110px,1fr)) !important;} #ftStats .stat .v{font-size:20px !important;} }
  #ftStats .stat .v.amber{color:#b07a00;}
  .dbx-head .dbx-ctl{align-items:center;}
  .dbx-head .dbx-ctl select, .dbx-head .dbx-ctl input[type=date]{height:26px !important; box-sizing:border-box !important; line-height:1.1 !important;}
  .dbx-head .dbx-ctl{flex-wrap:nowrap; gap:5px; min-width:0;} .dbx-head .dbx-ctl > *{min-width:0; flex:0 1 auto; max-width:112px; font-size:12px !important;} .dbx-head .dbx-ctl > input[type=date]{max-width:118px;} .dbx-head .dbx-ctl > .dim{flex:none;} .dbx-head .dbx-ctl .month-select, .dbx-head .dbx-ctl select{padding:2px 4px !important;}
  .yc-flow{display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); grid-template-rows:minmax(0,3fr) minmax(0,2fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;} .yc-flow > .ft-wide{grid-column:1 / -1;} #ftSecT{grid-row:1;} #ftSecM, #ftSecX{grid-row:2;}   /* the small tiles come first in the page source so they appear at once; the big table, which the browser takes a moment to build, comes last */
  .yc-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; margin:0 !important; min-height:0; overflow:hidden;}
  .yc-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:26px; flex:none; user-select:none;} .yc-bar label{font-weight:400; font-size:12px;} .yc-bar input.ftTxt{height:26px; box-sizing:border-box; font:inherit; font-size:12px; padding:2px 6px; border:1px solid #c9d1de; border-radius:6px; width:110px;}
  .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
  .ft-body{flex:1 1 0; min-height:0; overflow:auto;} .ft-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin:0 0 6px;} .ft-empty{color:#5b6472; padding:12px 4px;}
  .ft-tw{overflow:visible; background:#fff;} .ft-t{border-collapse:collapse; width:100%; font-size:12.5px;} .ft-t td,.ft-t th{padding:4px 8px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;}
  .ft-t th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer; user-select:none; z-index:1;} .ft-t th.asc::after{content:' \25B2'; font-size:8px;} .ft-t th.desc::after{content:' \25BC'; font-size:8px;}
  .ft-t .n{text-align:right;} .ft-t tr.dup td{color:#8a8f98; font-style:italic;} .ft-t .bad{color:#b23a2e; font-weight:700;} .ft-t .ok{color:#2c6e46;} .ft-t .amber{color:#b07a00; font-weight:700;}
  .yc-flow.yc-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);} .yc-flow.yc-focus > .yc-sec:not(.yc-xl){display:none !important;} .yc-flow.yc-focus > .yc-xl{grid-row:1 !important; grid-column:1 !important;}
</style>
<?php
if ($err !== '') { echo '<div class="fx-card" style="padding:12px"><div class="ft-note">' . h($err) . '</div></div>'; fuel_shell_end(); require __DIR__ . '/../../includes/footer.php'; return; }

$L = (float)($agg['L'] ?? 0); $A = (float)($agg['A'] ?? 0);
$bar = [['Rows counted', number_format((int)($agg['NC'] ?? 0))], ['Litres', number_format($L)], ['Amount', '$' . number_format($A)], ['Cost per litre', $L > 0 ? '$' . number_format($A / $L, 4) : '-'],
    ['Truck litres', number_format((float)($agg['TL'] ?? 0))], ['Tank litres', number_format((float)($agg['KL'] ?? 0))], ['Trucks', number_format((int)($agg['Trucks'] ?? 0))]];
if (isset($taxAgg['H']) && ((float)$taxAgg['H'] != 0 || (float)($taxAgg['P'] ?? 0) != 0)) { $bar[] = ['HST', '$' . number_format((float)$taxAgg['H'])]; $bar[] = ['PST', '$' . number_format((float)($taxAgg['P'] ?? 0))]; }
if ($all) $bar[] = ['Uncounted shown', number_format((int)($agg['N'] ?? 0) - (int)($agg['NC'] ?? 0)), 'amber'];
echo '<div class="stat-bar" id="ftStats" style="--n:' . count($bar) . '">'; foreach ($bar as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' ' . $x[2] : '') . '">' . h((string)$x[1]) . '</span></div>'; echo '</div>';
fuel_shell_fit_now();
?>
<div class="yc-flow" id="ftFlow">
<div class="yc-sec<?= $taxMonth ? '' : ' ft-wide' ?>" id="ftSecM"><div class="yc-bar">Monthly summary</div><div class="ft-body">
<?= $monthErr !== '' ? '<div class="ft-note">' . h($monthErr) . '</div>' : ft_table($month, ['hide' => ['TransDate']]) ?></div></div>
<?php if ($taxMonth): ?><div class="yc-sec" id="ftSecX"><div class="yc-bar" title="HST and PST are added on top of the price. FET, PRT, carbon and urban tax are already inside it and are not added.">Sales tax by month (counted rows)</div><div class="ft-body"><?= ft_table($taxMonth) ?></div></div><?php endif; ?>
<div class="yc-sec ft-wide" id="ftSecT"><div class="yc-bar">Transactions
    <input type="text" form="ftForm" name="unit" class="ftTxt" placeholder="Truck" value="<?= h($unitSel) ?>"><input type="text" form="ftForm" name="drv" class="ftTxt" placeholder="Driver" value="<?= h($drvSel) ?>">
    <label><input type="checkbox" form="ftForm" name="all" value="1"<?= $all ? ' checked' : '' ?>> Show uncounted duplicates</label></div>
<div class="ft-body">
<?php
if ((int)($agg['N'] ?? 0) > $CAP) echo '<div class="ft-note">Showing the latest ' . number_format($CAP) . ' of ' . number_format((int)$agg['N']) . ' rows. Narrow the dates or pick a source, site or truck to see the rest. The figures above add up all of them.</div>';
$emptyCols = []; if ($rows) foreach (array_keys($rows[0]) as $__k) { $__e = true; foreach ($rows as $__r) { if (($__r[$__k] ?? null) !== null && trim((string)$__r[$__k]) !== '') { $__e = false; break; } } if ($__e) $emptyCols[] = $__k; }   // columns nothing fills in this view (e.g. the tax columns on yard rows) are left out
echo ft_table($rows, ['hide' => array_merge($emptyCols, ['TransDate', 'MonthStart', 'MatchedToID', 'MatchedSource', 'CardNumber', 'ProductName', 'PricingFile'], $all ? [] : ['Counted']), 'head' => ['FuelTransactionID' => 'ID', 'VehicleNumber' => 'Unit', 'DriverName' => 'Driver', 'MatchStatus' => 'Match'], 'rowClass' => function ($r) { return isset($r['Counted']) && !(int)$r['Counted'] ? 'dup' : ''; }]);
?></div></div>
</div>
<?php
fuel_shell_end();
echo ft_js();
echo '<script>(function () { var flow = document.getElementById("ftFlow"); if (!flow) return; var secs = Array.prototype.slice.call(flow.querySelectorAll(".yc-sec"));
  secs.forEach(function (sec) { var bar = sec.querySelector(".yc-bar"), bt = document.createElement("button"); bt.type = "button"; bt.className = "fs-xb"; bt.textContent = "Expand";
    bt.addEventListener("click", function () { var on = !sec.classList.contains("yc-xl"); secs.forEach(function (o) { o.classList.remove("yc-xl"); o.querySelector(".fs-xb").textContent = "Expand"; });
      if (on) { sec.classList.add("yc-xl"); bt.textContent = "Collapse"; } flow.classList.toggle("yc-focus", on); }); bar.appendChild(bt); }); })();</script>';
require __DIR__ . '/../../includes/footer.php';
