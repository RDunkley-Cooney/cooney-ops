<?php
$pageTitle = 'Fuel Reconciliation';
/**
 * Fuel Reporting > Fuel Reconciliation: month by month, are the fuel channels telling the same story?
 * List: dbo.vFuelMonth (one row per month: Status, what matched, what differs, what is waiting). Click a month to open it.
 * A month is five tiles on the fuel shell: Month proof (vFuelReconProof), Channels (vFuelReconMonth), Exceptions (vFuelReconDetail), Trucks (vFuelReconTruck + DEF), Yard tanks (vFuelReconTank + pool + DEF).
 * Mark reconciled / Close month / Reopen call dbo.usp_FuelMonthSet through fuel_editor (set.php). Read only otherwise.
 */
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/fuel-table.php';
require_page_access('fuel-reconciliation');
$pdo = get_pdo();
ini_set('max_execution_time', 120); set_time_limit(120);

[$from, $to, $rng, $mo, $qt] = ft_range('thisyear');
$m = preg_match('/^\d{4}-\d{2}-01$/', $_GET['m'] ?? '') ? $_GET['m'] : '';
$showMonthly = ($_GET['mo1'] ?? '') === '1';
$self = BASE_URL . '/fuel/reconciliation/';
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / ' . ($m !== '' ? '<a href="' . h($self) . '">Fuel Reconciliation</a> / ' . h(date('F Y', strtotime($m))) : 'Fuel Reconciliation');
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-reconciliation');
fuel_shell_loading();
$err = ''; $list = []; $cur = null; $R = ['p' => [], 'c' => [], 'e' => [], 't' => [], 'y' => []]; $defT = []; $defY = []; $poolRows = [];
try {
    $st = $pdo->prepare("SELECT * FROM dbo.vFuelMonth WHERE MonthStart >= DATEADD(month, DATEDIFF(month, 0, :a), 0) AND MonthStart < DATEADD(month, 1, DATEADD(month, DATEDIFF(month, 0, :b), 0)) ORDER BY MonthStart DESC");
    $st->execute([':a' => $from, ':b' => $to]); $list = $st->fetchAll();
    if ($m !== '') {
        $st = $pdo->prepare("SELECT * FROM dbo.vFuelMonth WHERE MonthStart = :m"); $st->execute([':m' => $m]); $cur = $st->fetch() ?: null;
        $q = ['p' => "SELECT * FROM dbo.vFuelReconProof WHERE MonthStart = :m ORDER BY Sort",
              'c' => "SELECT * FROM dbo.vFuelReconMonth WHERE MonthStart = :m",
              'e' => "SELECT * FROM dbo.vFuelReconDetail WHERE MonthStart = :m AND ReconStatus IN ('Daily only', 'Qty differs', 'Cost differs'" . ($showMonthly ? ", 'Monthly only'" : '') . ")",
              'y' => "SELECT * FROM dbo.vFuelReconTank WHERE MonthStart = :m"];
        foreach ($q as $k => $sql) { $st = $pdo->prepare($sql); $st->execute([':m' => $m]); $R[$k] = $st->fetchAll(); }
        $inFleet = "EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo v WHERE CAST(v.Number AS varchar(20)) = LTRIM(RTRIM(CAST(VehicleNumber AS varchar(30)))))";
        $st = $pdo->prepare("SELECT * FROM dbo.vFuelReconTruck WHERE MonthStart = :m"); $st->execute([':m' => $m]); $R['t'] = $st->fetchAll();
        try { $st = $pdo->prepare("SELECT * FROM dbo.vFuelReconTruck WHERE MonthStart = :m AND $inFleet"); $st->execute([':m' => $m]); $R['t'] = $st->fetchAll(); } catch (Throwable $e) { /* keep the unfiltered rows: pool fuel is not a truck's fuel */ }
        try { $st = $pdo->prepare("SELECT * FROM dbo.vFuelReconPool WHERE MonthStart = :m ORDER BY Site, ProductType, PoolGroup"); $st->execute([':m' => $m]); $poolRows = $st->fetchAll(); } catch (Throwable $e) { $poolRows = []; }
        try { $st = $pdo->prepare("SELECT * FROM dbo.vFuelReconTankDEF WHERE MonthStart = :m"); $st->execute([':m' => $m]); $defY = $st->fetchAll(); } catch (Throwable $e) { $defY = []; }   // DEF views; a page without them still works
        try { $st = $pdo->prepare("SELECT * FROM dbo.vFuelReconTruckDEF WHERE MonthStart = :m AND $inFleet ORDER BY VehicleNumber"); $st->execute([':m' => $m]); $defT = $st->fetchAll(); } catch (Throwable $e) { $defT = []; }
    }
} catch (Throwable $e) { $err = 'The reconciliation could not be read: ' . safe_err($e); }

$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach (ft_presets() as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$clr = "this.form.mo.value=''; this.form.qt.value=''";
$g = function ($k) use ($cur) { if (!$cur) return null; $c = ft_ci($cur, $k); return $c === null ? null : $cur[$c]; };
$status = (string)($g('Status') ?? 'Open'); $cardIn = (int)($g('CardFileIn') ?? 0); $toRev = (int)($g('ToReview') ?? 0);
$btn = function ($label, $st, $dis = false) { return '<button type="button" class="fs-xb rc-set" style="margin-left:0" data-s="' . $st . '"' . ($dis ? ' disabled' : '') . '>' . h($label) . '</button>'; };
if ($m === '') {
    $ctl = '<form method="get" id="rcForm" class="dbx-ctl"><select name="r" class="month-select" onchange="' . $clr . '">' . $pOpt . '</select>'
         . '<input type="date" class="month-select" style="padding:2px 6px" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '">'
         . '<select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select></form>';
    $title = 'Fuel Reconciliation';
} else {
    $ctl = '<div class="dbx-ctl"><a class="rc-back" href="' . h($self) . '">&larr; All months</a>'
         . (user_can_access_page('fuel-transactions') ? '<a class="rc-back" href="' . BASE_URL . '/fuel/transactions/?from=' . $m . '&amp;to=' . date('Y-m-t', strtotime($m)) . '">Fuel Transactions for this month</a>' : '')
         . ($cur ? ($status === 'Closed' ? $btn('Reopen', 'Open') : $btn('Mark reconciled', 'Reconciled', $status === 'Reconciled') . $btn('Close month', 'Closed', !$cardIn)) : '') . '</div>';
    $title = 'Fuel Reconciliation: ' . date('F Y', strtotime($m));
}
fuel_shell_loaded();
fuel_shell_head($title, $ctl);
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#rcForm select, #rcForm input[type=date]"), function (i) { i.addEventListener("change", function () { var p = document.getElementById("fxLoad"); if (p) p.classList.add("on"); document.body.classList.add("fx-busy"); setTimeout(function () { document.getElementById("rcForm").submit(); }, 60); }); });</script>';
?>
<style>
  #rcStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #rcStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #rcStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #rcStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
  @media (max-width:1500px){ #rcStats{grid-template-columns:repeat(auto-fit,minmax(110px,1fr)) !important;} #rcStats .stat .v{font-size:20px !important;} }
  #rcStats .stat .v.amber{color:#b07a00;}
  .dbx-head .dbx-ctl{align-items:center; flex-wrap:nowrap; gap:5px; min-width:0;}
  .dbx-head .dbx-ctl select, .dbx-head .dbx-ctl input[type=date]{height:26px !important; box-sizing:border-box !important; line-height:1.1 !important;}
  #rcForm > *{min-width:0; flex:0 1 auto; max-width:112px; font-size:12px !important;} #rcForm > input[type=date]{max-width:118px;} #rcForm > .dim{flex:none;} #rcForm .month-select, #rcForm select{padding:2px 4px !important;}
  .rc-back{font-size:12px; color:var(--accent,#2b5d8a); text-decoration:none; padding:3px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; white-space:nowrap;} .rc-back:hover{background:#eef4fc;}
  .dbx-head .fs-xb[disabled]{opacity:.45; cursor:default;}
  .yc-flow{display:grid; gap:6px; flex:1 1 auto; min-height:0; overflow:hidden; grid-template-columns:minmax(0,1fr) minmax(0,1fr); grid-template-rows:repeat(3,minmax(0,1fr));}
  .yc-flow.rc-list{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);}
  #rcSecP{grid-column:1; grid-row:1 / span 2;} #rcSecC{grid-column:2; grid-row:1;} #rcSecE{grid-column:2; grid-row:2;} #rcSecT{grid-column:1; grid-row:3;} #rcSecY{grid-column:2; grid-row:3;}
  .yc-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; margin:0 !important; min-height:0; overflow:hidden;}
  .yc-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:26px; flex:none; user-select:none;} .yc-bar a{font-weight:400; font-size:12px; color:var(--accent,#2b5d8a);}
  .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
  .ft-body{flex:1 1 0; min-height:0; overflow:auto;} .ft-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin:0 0 6px;} .ft-empty{color:#5b6472; padding:12px 4px;}
  .ft-tw{overflow:visible; background:#fff; border:0 !important;} .ft-t{border-collapse:collapse; width:100%; font-size:12.5px;} .ft-t td,.ft-t th{padding:4px 8px; text-align:left; border-bottom:1px solid #eceff4; white-space:nowrap;}
  .ft-t th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:#5b6472; cursor:pointer; user-select:none; z-index:1;} .ft-t th.asc::after{content:' \25B2'; font-size:8px;} .ft-t th.desc::after{content:' \25BC'; font-size:8px;}
  .ft-t .n{text-align:right;} .ft-t tr.dim td{color:#9aa3ad;} .ft-t tr.pick{cursor:pointer;} .ft-t tr.pick:hover td{background:#f1f5fb;} .ft-t .bad{color:#b23a2e; font-weight:700;} .ft-t .ok{color:#2c6e46;} .ft-t .amber{color:#b07a00; font-weight:700;}
  .rc-sec-h{cursor:pointer; background:#e9eef6; font-weight:700} .rc-sec-h td{padding-top:8px} .rc-caret{display:inline-block; width:14px; transition:transform .12s} .rc-sec.open .rc-caret{transform:rotate(90deg)} .rc-sec:not(.open) .rc-body{display:none} .rc-ok{color:#1a7f37; font-weight:700; margin-left:8px} .rc-bad{color:#b3261e; font-weight:700; margin-left:8px}
  .ft-h3{margin:12px 0 4px; font-size:12.5px; font-weight:700;}
  .yc-flow.yc-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);} .yc-flow.yc-focus > .yc-sec:not(.yc-xl){display:none !important;} .yc-flow.yc-focus > .yc-xl{grid-row:1 !important; grid-column:1 !important;}
</style>
<?php
if ($err !== '') { echo '<div class="fx-card" style="padding:12px"><div class="ft-note">' . h($err) . '</div></div>'; fuel_shell_end(); require __DIR__ . '/../../includes/footer.php'; return; }

if ($m === '') {   // ---- the months
    $open = 0; $review = 0; foreach ($list as $r) { $s = $r[ft_ci($r, 'Status') ?? ''] ?? ''; if ($s !== 'Closed') $open++; $review += (int)($r[ft_ci($r, 'ToReview') ?? ''] ?? 0); }
    $bar = [['Months', count($list)], ['Not closed', $open], ['To review', number_format($review), $review > 0 ? 'amber' : '']];
    echo '<div class="stat-bar" id="rcStats" style="--n:' . count($bar) . '">'; foreach ($bar as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' ' . $x[2] : '') . '">' . h((string)$x[1]) . '</span></div>'; echo '</div>';
    fuel_shell_fit_now();
    $mv = function ($r) { $k = ft_ci($r, 'MonthStart'); return $k ? ft_ymd($r[$k]) : ''; };
    echo '<div class="yc-flow rc-list"><div class="yc-sec"><div class="yc-bar">Months</div><div class="ft-body">';
    echo ft_table($list, ['link' => function ($r) use ($self, $mv) { return $self . '?m=' . $mv($r); },
        'cellClass' => function ($k, $v, $r) { return strcasecmp($k, 'ToReview') === 0 && (int)$v > 0 ? 'amber' : ''; }]);
    echo '</div></div></div>';
    fuel_shell_end(); echo ft_js(); require __DIR__ . '/../../includes/footer.php'; return;
}
// ---- one month
$n0 = function ($v) { return $v === null || $v === '' ? '-' : number_format((float)$v); };
$bar = [['Status', $status], ['Card file in', $cardIn ? 'Yes' : 'No', $cardIn ? '' : 'amber'], ['Tax grid in', (int)($g('TaxGridIn') ?? 0) ? 'Yes' : 'No'], ['Matched', $n0($g('Matched'))], ['Qty differs', $n0($g('QtyDiffers'))], ['Cost differs', $n0($g('CostDiffers'))],
    ['Waiting for monthly', $n0($g('WaitingForMonthly'))], ['To review', $n0($g('ToReview')), $toRev > 0 ? 'amber' : ''], ['Truck litres', $n0($g('TruckLitresCounted'))],
    ['Truck amount', ($v = $g('TruckAmountCounted')) === null ? '-' : '$' . number_format((float)$v, 2)], ['Tank litres', $n0($g('TankLitresCounted'))]];
if ($g('ClosedBy')) $bar[] = ['Closed by', $g('ClosedBy')];
echo '<div class="stat-bar" id="rcStats" style="--n:' . count($bar) . '">'; foreach ($bar as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' ' . $x[2] : '') . '">' . h((string)$x[1]) . '</span></div>'; echo '</div>';
fuel_shell_fit_now();
$emptyCols = function (array $d) { $h = []; if ($d) foreach (array_keys($d[0]) as $k) { $any = false; foreach ($d as $r) if ($r[$k] !== null && $r[$k] !== '') { $any = true; break; } if (!$any) $h[] = $k; } return $h; };
$defTable = function (array $d, array $o = []) {   // hides columns that are empty on every row (the tank monitor columns, mostly)
    $hide = ['MonthStart'];
    if ($d) foreach (array_keys($d[0]) as $k) { $any = false; foreach ($d as $r) if ($r[$k] !== null && $r[$k] !== '') { $any = true; break; } if (!$any) $hide[] = $k; }
    return ft_table($d, ['hide' => $hide] + $o);
};
if (!$cur) echo '<div class="ft-note">That month is not in the list.</div>';
?>
<div class="yc-flow" id="rcFlow">
<div class="yc-sec" id="rcSecP"><div class="yc-bar">Month proof</div><div class="ft-body">
<?php
    // The proof: the monthly fuel tax file owns the fuel; every daily row should be accounted for against it. Checks read 0 when it ties.
    if (!$R['p']) echo '<div class="ft-empty">No fuel for that month.</div>';
    else {
        // a group is green when every check line in it ties (or it has none and nothing is flagged red); green groups start rolled up
        $bySec = []; foreach ($R['p'] as $r) $bySec[$r['Section']][] = $r;
        $isOk = function ($r) { return abs((float)$r['Litres']) < 1 && abs((float)$r['Amount']) < 1; };
        $secOk = []; foreach ($bySec as $name => $rs) { $good = true; $hasCheck = false;
            foreach ($rs as $r) { if ($r['Kind'] === 'check') { $hasCheck = true; if (!$isOk($r)) $good = false; } if (preg_match('/Daily only/', $r['Line']) && (int)$r['Rows'] > 0) $good = false; }
            $secOk[$name] = $good && $hasCheck; }
        echo '<div class="ft-tw"><table class="ft-t"><thead><tr><th>Line</th><th class="n">Rows</th><th class="n">Litres</th><th class="n">Amount</th></tr></thead>';
        $sn = 0;
        foreach ($bySec as $name => $rs) {
            $sn++; $good = $secOk[$name];
            echo '<tbody class="rc-sec' . ($good ? '' : ' open') . '"><tr class="rc-sec-h" data-sec="' . $sn . '"><td colspan="4"><span class="rc-caret">&#9656;</span>' . h($name) . ($good ? '<span class="rc-ok">&#10003; all checks tie</span>' : '<span class="rc-bad">needs attention</span>') . '</td></tr>';
            foreach ($rs as $r) {
                $k = $r['Kind']; $L = (float)$r['Litres']; $A = (float)$r['Amount']; $N = (int)$r['Rows'];
                $col = ''; $tie = abs($L) < 1 && abs($A) < 1;
                if ($k === 'check') $col = $tie ? 'color:#1a7f37; font-weight:700' : 'color:#b3261e; font-weight:700';
                if (preg_match('/Daily only/', $r['Line']) && $N > 0) $col = 'color:#b3261e; font-weight:700';
                $lbl = ($k === 'sub' ? '&nbsp;&nbsp;&nbsp;&nbsp;' : '') . h($r['Line']) . ($k === 'check' && $tie ? ' &#10003;' : '');
                $st = ($k === 'line' ? 'font-weight:700;' : '') . $col;
                echo '<tr class="rc-body"' . ($st !== '' ? ' style="' . h($st) . '"' : '') . '><td>' . $lbl . '</td><td class="n">' . number_format($N) . '</td><td class="n">' . number_format($L, 1) . '</td><td class="n">' . ($A < 0 ? '-$' . number_format(-$A, 2) : '$' . number_format($A, 2)) . '</td></tr>';
            }
            echo '</tbody>';
        }
        echo '</table></div>';
        echo '<div class="ft-note" style="margin-top:8px">The monthly fuel tax file is the owner of the fuel. A month is fully reconciled when every daily row is on a monthly line, the matched lines agree in litres and dollars, and the checks above all read 0. &ldquo;Monthly only&rdquo; is fuel on the tax file that has no daily record yet (usually a daily feed that was not imported). Yard pump lines carry no cost on the monthly file, so dollars only compare for the cardlock purchases. DEF and the pool are not on the tax file and are shown separately. Fuel and DEF that went into Broker-owned trucks has to be charged back to the broker: the broker group compares what went into broker trucks with the litres actually charged on the imported broker pay sheets, and shows the dollars deducted. A difference there is fuel or DEF that was used but not charged (or charged but not found in the fuel records).</div>';
    }
?></div></div>
<div class="yc-sec" id="rcSecC"><div class="yc-bar">Channels</div><div class="ft-body">
<?php
echo ft_table($R['c'], ['hide' => array_merge(['MonthStart'], $emptyCols($R['c'])), 'rowClass' => function ($r) { $k = ft_ci($r, 'HasDailyFeed'); return $k !== null && !(int)$r[$k] ? 'dim' : ''; }]);
echo '<div class="ft-note" style="margin-top:8px">Greyed rows have no daily feed, so only the monthly file is expected for them.</div>';
?></div></div>
<div class="yc-sec" id="rcSecE"><div class="yc-bar">Exceptions <a href="<?= h($self . '?m=' . $m . ($showMonthly ? '' : '&mo1=1')) ?>"><?= $showMonthly ? 'Hide' : 'Show' ?> Monthly only rows</a></div><div class="ft-body">
<?= ft_table($R['e'], ['hide' => ['MonthStart']]) ?></div></div>
<div class="yc-sec" id="rcSecT"><div class="yc-bar">Trucks</div><div class="ft-body">
<?php
echo ft_table($R['t'], ['hide' => array_merge(['MonthStart'], $emptyCols($R['t'])), 'cellClass' => function ($k, $v, $r) { return preg_match('/BoughtVsBurnedPct/i', $k) && $v !== null && $v !== '' && abs((float)$v) > 10 ? 'bad' : ''; }]);
echo '<div class="ft-note" style="margin-top:8px">Bought against burned is red when it is outside 10% either way: fuel bought that the truck did not burn, or the other way round.</div>';
echo '<div class="ft-h3">DEF by truck</div>' . $defTable($defT, ['cellClass' => function ($k, $v, $r) { return preg_match('/DefPctOfDiesel/i', $k) && $v !== null && $v !== '' && ((float)$v > 6 || (float)$v < 1) ? 'bad' : ''; }]);
echo '<div class="ft-note" style="margin-top:8px">DEF is normally about 2 to 3% of the truck\'s diesel. Well under that suggests DEF bought somewhere we do not see; well over it is worth a look. Red is below 1% or above 6%.</div>';
?></div></div>
<div class="yc-sec" id="rcSecY"><div class="yc-bar">Yard tanks</div><div class="ft-body">
<?php
echo ft_table($R['y'], ['hide' => array_merge(['MonthStart'], $emptyCols($R['y']))]);
echo '<div class="ft-h3">Pool: pump fuel that is not a Cooney truck</div>' . ($poolRows ? ft_table($poolRows, ['hide' => ['MonthStart']]) : '<div class="ft-empty">Nothing in the pool this month.</div>');
echo '<div class="ft-note" style="margin-top:8px">Yard pump fills with &ldquo;Cooney Transit&rdquo; in the driver name, then fills whose vehicle number is blank or not in the vehicle asset list (Shunt, Grader and the like). They are already part of the litres pumped above; this shows how much of it went to the pool rather than to Cooney trucks. The pool is not compared with any truck&rsquo;s burn, and the Trucks tile leaves it out.</div>';
echo '<div class="ft-h3">DEF</div>' . $defTable($defY, ['cellClass' => function ($k, $v, $r) { return preg_match('/DifferencePct/i', $k) && $v !== null && $v !== '' && abs((float)$v) > 10 ? 'bad' : ''; }]);
echo '<div class="ft-note" style="margin-top:8px">Difference is delivered minus pumped: positive means more came in than went out (stock built up, or a pump fill not recorded); negative means more went out than came in (stock drawn down, or a delivery missing). Red is more than 10% either way. A single month swings with when deliveries land, so read three months together.</div>';
?></div></div>
</div>
<?php
fuel_shell_end();
echo ft_js();
?>
<script>
(function () {
  var month = <?= json_encode($m) ?>, label = <?= json_encode(date('F Y', strtotime($m))) ?>;
  Array.prototype.forEach.call(document.querySelectorAll('.rc-sec-h'), function (h) { h.addEventListener('click', function () { h.parentNode.classList.toggle('open'); }); });
  Array.prototype.forEach.call(document.querySelectorAll('.rc-set'), function (b) {
    b.addEventListener('click', function () {
      var s = b.getAttribute('data-s'); if (b.disabled) return;
      if (s === 'Closed' && !confirm('Close ' + label + '? Closing marks the month as final.')) return;
      var notes = ''; if (s !== 'Open') { var n = prompt('Notes for ' + label + ' (optional):', ''); if (n === null) return; notes = n; }
      b.disabled = true;
      fetch('set.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({month: month, status: s, notes: notes})})
        .then(function (r) { return r.json().catch(function () { return {success: false, error: 'Unexpected reply'}; }); })
        .then(function (j) { if (j.success) location.reload(); else { alert(j.error || 'Could not save'); b.disabled = false; } })
        .catch(function () { alert('Could not reach the server'); b.disabled = false; });
    });
  });
  var flow = document.getElementById('rcFlow'); if (!flow) return; var secs = Array.prototype.slice.call(flow.querySelectorAll('.yc-sec'));
  secs.forEach(function (sec) { var bar = sec.querySelector('.yc-bar'), bt = document.createElement('button'); bt.type = 'button'; bt.className = 'fs-xb'; bt.textContent = 'Expand';
    bt.addEventListener('click', function () { var on = !sec.classList.contains('yc-xl'); secs.forEach(function (o) { o.classList.remove('yc-xl'); o.querySelector('.fs-xb').textContent = 'Expand'; });
      if (on) { sec.classList.add('yc-xl'); bt.textContent = 'Collapse'; } flow.classList.toggle('yc-focus', on); }); bar.appendChild(bt); });
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php';
