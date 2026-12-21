<?php
/**
 * Recruiting > Trucks and drivers: every truck in service, who drives it, and the seats we still have to fill, by truck type and driver type.
 * Trucks: dbo.VehicleAssetInfo (Number, Type Daycab/Bunk, Owned Company/Broker, Domicile, Status Active/Parked/Sold from sql/182). Drivers: dbo.DriverAssetInfo
 * (Truck = the unit number, Type, Works, Terminal, Last Day). A truck "to fill" is an Active truck with no active driver on it. Read only.
 */
$pageTitle = 'Recruiting - Trucks';
require __DIR__ . '/../../includes/functions.php';
require_page_access('recruiting-trucks');
$term = trim((string)($_GET['t'] ?? '')); $ttype = trim((string)($_GET['tt'] ?? '')); $owned = trim((string)($_GET['o'] ?? '')); $seat = trim((string)($_GET['s'] ?? ''));
$err = ''; $trucks = []; $unseated = []; $termOpts = []; $today = date('Y-m-d');
try {
    $pdo = get_pdo();
    $hasDom = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn();
    $hasStatus = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Status')")->fetchColumn();
    $vr = $pdo->query("SELECT UPPER(LTRIM(RTRIM(Number))) AS Num, ISNULL(Make, '') AS Make, ISNULL(Model, '') AS Model, ISNULL(Type, '') AS TType, Year, ISNULL(Owned, '') AS Owned, "
        . ($hasDom ? "ISNULL(LTRIM(RTRIM(Domicile)), '')" : "''") . " AS Dom, "
        . ($hasStatus ? "CASE WHEN Active = 1 THEN (CASE WHEN Status = 'Spare' THEN 'Spare' ELSE 'Active' END) WHEN Status IN ('Parked', 'Sold', 'Terminated') THEN Status ELSE 'Parked' END" : "CASE WHEN Active = 1 THEN 'Active' ELSE 'Parked' END") . " AS Status FROM dbo.VehicleAssetInfo")->fetchAll(PDO::FETCH_ASSOC);
    $dr = $pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS Emp, Driver, UPPER(LTRIM(RTRIM(ISNULL(Truck, '')))) AS Truck, ISNULL(LTRIM(RTRIM([Type])), '') AS DType, ISNULL(LTRIM(RTRIM(Works)), '') AS Works, ISNULL(LTRIM(RTRIM(Terminal)), '') AS Terminal,
                              CONVERT(varchar(10), [Last Day], 23) AS LastDay FROM dbo.DriverAssetInfo")->fetchAll(PDO::FETCH_ASSOC);
    $by = [];
    foreach ($dr as $d) {
        if ($d['LastDay'] && $d['LastDay'] <= $today) continue;   // left already
        if ($d['Truck'] === '') { $unseated[] = $d; continue; }
        $by[$d['Truck']][] = $d;
    }
    foreach ($vr as $v) {
        $v['TType'] = ucfirst(strtolower(trim((string)$v['TType']))); $v['Owned'] = ucfirst(strtolower(trim((string)$v['Owned'])));   // Bunk / BUNK / bunk are one type
        if ($v['Status'] !== 'Active' && $v['Status'] !== 'Spare') { $v['Drivers'] = []; $trucks[] = $v; continue; }
        $v['Drivers'] = $by[$v['Num']] ?? []; unset($by[$v['Num']]);
        if ($v['Status'] !== 'Spare') { foreach ($v['Drivers'] as $dd) { if ($dd['Terminal'] !== '') { $v['Dom'] = $dd['Terminal']; break; } } }   // a truck's terminal is its driver's terminal (a Spare truck keeps the one set on the Vehicles list)
        $trucks[] = $v;
    }
    foreach ($by as $num => $list) foreach ($list as $d) { $d['BadTruck'] = $num; $unseated[] = $d; }   // driver on a truck number that is parked, sold or not in the vehicle list
    foreach ($trucks as $t) if ($t['Dom'] !== '') $termOpts[$t['Dom']] = $t['Dom'];
    ksort($termOpts, SORT_NATURAL | SORT_FLAG_CASE);
} catch (Throwable $e) { $err = safe_err($e); }

$parked = 0; $sold = 0; $termd = 0; $rows = [];
foreach ($trucks as $t) {
    if ($t['Status'] === 'Parked') $parked++; elseif ($t['Status'] === 'Sold') $sold++; elseif ($t['Status'] === 'Terminated') $termd++;
    if ($t['Status'] !== 'Active' && $t['Status'] !== 'Spare') continue;
    if ($term !== '' && strcasecmp($t['Dom'], $term) !== 0) continue;
    if ($ttype !== '' && strcasecmp($t['TType'], $ttype === '__none' ? '' : $ttype) !== 0) continue;
    if ($owned !== '' && strcasecmp($t['Owned'], $owned === '__none' ? '' : $owned) !== 0) continue;
    $t['Spare'] = $t['Status'] === 'Spare'; $t['Open'] = !$t['Spare'] && count($t['Drivers']) === 0;   // a spare truck is not a seat to fill
    if ($seat === 'open' && !$t['Open']) continue;
    if ($seat === 'filled' && ($t['Open'] || $t['Spare'])) continue;
    if ($seat === 'spare' && !$t['Spare']) continue;
    $rows[] = $t;
}
usort($rows, function ($a, $b) { return ($b['Open'] <=> $a['Open']) ?: strnatcasecmp($a['Num'], $b['Num']); });
$nSpare = count(array_filter($rows, function ($r) { return $r['Spare']; })); $nTrucks = count($rows) - $nSpare; $nOpen = count(array_filter($rows, function ($r) { return $r['Open']; })); $nFilled = $nTrucks - $nOpen;
$nDrivers = 0; foreach ($rows as $r) $nDrivers += count($r['Drivers']);
// breakdowns
$bd = function ($key, $labels) use ($rows) { $o = []; foreach ($labels as $l) $o[$l] = ['t' => 0, 'f' => 0, 'o' => 0, 's' => 0]; foreach ($rows as $r) { $k = $r[$key] === '' ? 'Not set' : $r[$key]; if (!isset($o[$k])) $o[$k] = ['t' => 0, 'f' => 0, 'o' => 0, 's' => 0]; if ($r['Spare']) { $o[$k]['s']++; continue; } $o[$k]['t']++; $o[$k][$r['Open'] ? 'o' : 'f']++; } return array_filter($o, function ($x) { return $x['t'] + $x['s'] > 0; }); };
$byType = $bd('TType', ['Daycab', 'Bunk']); $byOwned = $bd('Owned', ['Company', 'Broker']);
$byDom = $bd('Dom', []); ksort($byDom, SORT_NATURAL | SORT_FLAG_CASE);
$matrix = []; $dTypes = [];   // driver type (Company / IC / ...) by truck type, for the drivers now in the trucks
foreach ($rows as $r) foreach ($r['Drivers'] as $d) { $dt = $d['DType'] === '' ? 'Not set' : $d['DType']; $tt = $r['TType'] === '' ? 'Not set' : $r['TType']; $matrix[$dt][$tt] = ($matrix[$dt][$tt] ?? 0) + 1; $dTypes[$tt] = 1; }
ksort($matrix, SORT_NATURAL | SORT_FLAG_CASE); $cols = array_keys($dTypes); sort($cols);
$free = array_values(array_filter($unseated, function ($d) use ($term, $owned) { if ($owned === 'Company' && strcasecmp($d['DType'], 'IC') === 0) return false; return $term === '' || strcasecmp($d['Terminal'], $term) === 0; }));   // with Owned = Company, owner-operators (IC) bring their own truck so they are left out usort($free, function ($a, $b) { return strcasecmp($a['Driver'], $b['Driver']); });
// Plan moves: every working driver and every truck that can be driven, whatever the filters say
$brokerNo = []; foreach ($trucks as $t) if (strcasecmp($t['Owned'], 'Broker') === 0) $brokerNo[$t['Num']] = 1;   // broker trucks are not ours to hand out
$planD = []; foreach ($dr ?? [] as $d) { if ($d['LastDay'] && $d['LastDay'] <= $today) continue; if (strcasecmp($d['DType'], 'IC') === 0 || ($d['Truck'] !== '' && isset($brokerNo[$d['Truck']]))) continue; $planD[] = ['e' => $d['Emp'], 'n' => trim((string)$d['Driver']), 'ty' => $d['DType'], 'w' => $d['Works'], 'tm' => $d['Terminal'] !== '' ? $d['Terminal'] : 'No terminal', 't' => $d['Truck']]; }
usort($planD, function ($a, $b) { return strcasecmp($a['n'], $b['n']); });
$planT = []; foreach ($trucks as $t) { if (($t['Status'] !== 'Active' && $t['Status'] !== 'Spare') || isset($brokerNo[$t['Num']])) continue; $planT[] = ['n' => $t['Num'], 'ty' => $t['TType'] === '' ? 'Not set' : $t['TType'], 'o' => $t['Owned'], 'd' => $t['Dom'] !== '' ? $t['Dom'] : 'No terminal', 'sp' => $t['Status'] === 'Spare', 'ds' => trim(($t['Year'] ?: '') . ' ' . trim($t['Make'] . ' ' . $t['Model']))]; }
usort($planT, function ($a, $b) { return strnatcasecmp($a['n'], $b['n']); });
$savedPlans = []; $plansErr = '';
try { foreach (get_pdo()->query("SELECT PlanID, Name, Moves, CreatedBy, CONVERT(varchar(16), ISNULL(UpdatedAt, CreatedAt), 120) AS Saved FROM dbo.TruckPlan ORDER BY Name")->fetchAll(PDO::FETCH_ASSOC) as $pl) $savedPlans[] = ['id' => (int)$pl['PlanID'], 'name' => $pl['Name'], 'moves' => json_decode((string)$pl['Moves'], true) ?: [], 'by' => $pl['CreatedBy'], 'at' => $pl['Saved']]; } catch (Throwable $e) { $plansErr = 'Saved plans are not set up yet (run sql/186).'; }
$planTerms = ['Belleville', 'Brantford', 'Kingston', 'Montreal', 'Napanee', 'Ottawa', 'Prescott', 'Toronto'];   // same pick list as Lists > Vehicles
$canApply = user_can_access_page('it-drivers');
$breadcrumb = '<a href="' . BASE_URL . '/recruiting/">Recruiting</a> / Trucks and drivers';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ui.php';
$to = function ($arr) { return ['' => 'All'] + $arr; };
ui_filters([['Terminal', ui_select('t', $to($termOpts), $term)], ['Truck Type', ui_select('tt', ['' => 'All', 'Daycab' => 'Daycab', 'Bunk' => 'Bunk', '__none' => 'Not set'], $ttype)], ['Owned', ui_select('o', ['' => 'All', 'Company' => 'Company', 'Broker' => 'Broker', '__none' => 'Not set'], $owned)], ['Seats', ui_select('s', ['' => 'All trucks', 'open' => 'To fill', 'filled' => 'Filled', 'spare' => 'Spare'], $seat)]], ['form' => 'rtForm', 'method' => 'get', 'autosubmit' => true]);
if (!function_exists('page_stat_bar')) { function page_stat_bar(array $items): void {   // the standard stat bar (styled by assets/ui-standard.css), same markup as the other reports
    echo '<div class="stat-bar">';
    foreach ($items as $x) echo '<div class="stat"><div class="k">' . h((string)$x[0]) . '</div><div class="v' . (!empty($x[2]['flag']) ? ' flag' : '') . '">' . h((string)$x[1]) . '</div></div>';
    echo '</div>';
} }
page_stat_bar([['Trucks in service', $nTrucks], ['Filled', $nFilled], ['To fill', $nOpen, ['flag' => $nOpen > 0]], ['Spare', $nSpare], ['Drivers in trucks', $nDrivers], ['Drivers with no truck', count($free)], ['Parked', $parked], ['Sold', $sold], ['Terminated', $termd]]);
$pct = function ($a, $b) { return $b > 0 ? round($a / $b * 100) . '%' : ''; };
?>
<style>
  main.page{max-width:none !important; width:100%; box-sizing:border-box; padding:0 !important;}
  main.page > header.ui-filters, main.page > form > header.ui-filters{margin-left:0 !important; margin-right:0 !important;}
  main.page .ui-stats{margin-left:0 !important; margin-right:0 !important;}
  .rc-body{padding:12px 16px 30px;} .rc-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin-bottom:10px;}
  .rc-nav{display:flex; gap:6px; margin-bottom:10px; align-items:center; flex-wrap:wrap;} #pmTools{display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-left:auto;} #pmTools[hidden]{display:none;} #pmTools input[type=search]{padding:4px 8px; border:1px solid #cfd6df; border-radius:6px; font-size:13px; width:170px;} .rc-nav a{padding:5px 14px; border:1px solid #cfd6df; border-radius:16px; text-decoration:none; color:#44505f; font-size:13px; background:#fff;} .rc-nav a.on{background:#12233d; color:#fff; border-color:#12233d; font-weight:600;}
  .rc-grid{display:grid; gap:12px; grid-template-columns:minmax(0,1fr);} @media (min-width:1000px){.rc-grid{grid-template-columns:repeat(4,minmax(0,1fr));} .rc-wide{grid-column:1 / -1;} .rc-two{grid-column:span 3;}}
  .rc-card{background:#fff; border:1px solid var(--line, #e4e0d6); border-radius:8px; padding:10px 14px; min-width:0;} .rc-card h3{margin:0 0 8px; font-size:12px; font-weight:700; color:#5c6b82; text-transform:uppercase; letter-spacing:.04em;}
  table.rc{width:100%; border-collapse:collapse; font-size:13px;} table.rc th{text-align:left; font-weight:600; color:#5c6b82; padding:5px 8px; border-bottom:1px solid #e4e8ee; white-space:nowrap;} table.rc td{padding:4px 8px; border-bottom:1px solid #eef1f5; vertical-align:top;} table.rc .n{text-align:right; font-variant-numeric:tabular-nums;} table.rc tr.tot td{font-weight:700; border-top:2px solid #cfd6df;}
  table.srt th{cursor:pointer; user-select:none;} table.srt th.asc::after{content:' \25B2'; font-size:9px;} table.srt th.desc::after{content:' \25BC'; font-size:9px;}
  .rc-scroll{max-height:560px; overflow:auto;} .rc-scroll th{position:sticky; top:0; background:#fff;} .rc-sub{color:#5c6b82; font-size:12px;}
  .chip{display:inline-block; padding:1px 9px; border-radius:10px; font-size:11.5px; font-weight:600;} .chip.open{background:#f6cfc9; color:#8a2a20;} .chip.sp{background:#e3e8f4; color:#34456b;} .chip.ok{background:#d8efe0; color:#1f6b40;}
  .pm-btn{padding:5px 12px; border:1px solid #cfd6df; border-radius:16px; background:#fff; color:#44505f; font-size:13px; cursor:pointer;} .pm-btn:hover{background:#eef2f8;} .pm-btn.pm-go{background:#12233d; color:#fff; border-color:#12233d; font-weight:600;} .pm-btn[disabled]{opacity:.45; cursor:default;}
  .pm-bar{display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:10px;} .pm-grid{display:grid; gap:12px; grid-template-columns:minmax(0,1fr) 380px;} .pm-side{display:grid; gap:12px; align-content:start;} #pm .rc-scroll{max-height:none;}
  #pmHead th{cursor:pointer; user-select:none;} #pmHead th.asc::after{content:' \25B2'; font-size:9px;} #pmHead th.desc::after{content:' \25BC'; font-size:9px;}
  #pmRows tr.pm-grp td{background:#eef2f8; font-weight:700; color:#12233d;} #pmRows select{max-width:340px;} #pmRows td{white-space:nowrap;} #pmRows td:last-child{white-space:normal; min-width:150px;}
  #pmRows tr.chg td{background:#fff6dc;} #pmRows tr.chg td:first-child{box-shadow:inset 3px 0 0 #c58a00;} #pmRows select{max-width:340px; padding:2px 4px; font-size:12.5px;} .pm-warn{color:#8a2a20; font-size:11.5px;} .pm-sw{font-size:11px; padding:1px 8px;}
  .bar{display:inline-block; height:8px; border-radius:2px; vertical-align:middle; margin-right:4px;}
</style>
<div class="rc-body" id="rcBody">
<div class="rc-nav"><a href="<?= h(BASE_URL) ?>/recruiting/">Hiring</a><a class="on" href="<?= h(BASE_URL) ?>/recruiting/trucks/">Trucks and drivers</a><span id="pmTools" hidden><input type="search" id="pmFind" placeholder="Find truck or driver..."><label class="rc-sub"><input type="checkbox" id="pmChg"> only changed</label>
    <select id="pmPlans" title="Saved plans"></select><button type="button" id="pmLoad" class="pm-btn">Load</button><button type="button" id="pmSave" class="pm-btn">Save plan</button><button type="button" id="pmDel" class="pm-btn">Delete</button>
    <button type="button" id="pmAdd" class="pm-btn">Add driver</button><button type="button" id="pmPdf" class="pm-btn" title="Print, or choose Save as PDF as the printer">Print / PDF</button><span id="pmCount" class="chip sp">0 changes</span><button type="button" id="pmReset" class="pm-btn">Reset</button>
    <?php if ($canApply): ?><button type="button" id="pmApply" class="pm-btn pm-go" disabled>Apply changes</button><?php else: ?><span class="rc-sub">You can plan, but only Drivers list editors can apply.</span><?php endif; ?>
    <button type="button" id="pmClose" class="pm-btn">Close</button></span><button type="button" id="pmOpen" class="pm-btn" style="margin-left:auto">Plan moves</button></div>
<div id="pm" hidden>
  <?php if ($plansErr !== ''): ?><div class="pm-bar"><span class="pm-warn"><?= h($plansErr) ?></span></div><?php endif; ?>
  <div id="pmAddF" class="pm-bar" hidden><span class="rc-sub" id="pmAlab">A planned driver (not on the Drivers list, never saved to it):</span><input type="text" id="pmAn" placeholder="Name, e.g. New hire 1" maxlength="40"><select id="pmAm"></select><select id="pmAt"></select><button type="button" id="pmAok" class="pm-btn pm-go">Add</button><button type="button" id="pmAcancel" class="pm-btn">Cancel</button></div>
  <div class="pm-grid">
    <div class="rc-card"><h3>Trucks</h3><div class="rc-scroll" id="pmScroll"><table class="rc"><thead id="pmHead"><tr><th>Truck</th><th>Driver now</th><th>Plan</th><th>Driver type</th><th>Make / model / year</th><th>Truck type</th><th>Terminal now</th><th>Terminal planned</th><th></th></tr></thead><tbody id="pmRows"></tbody></table></div></div>
    <div class="pm-side">
      <div class="rc-card"><h3>Seats, now and as planned</h3><table class="rc" id="pmSum"></table></div>
      <div class="rc-card"><h3>Driver type by truck type, as planned</h3><table class="rc" id="pmMat"></table></div>
      <div class="rc-card"><h3>Drivers with no truck, as planned</h3><div class="rc-scroll" style="max-height:260px"><table class="rc" id="pmFree"></table></div></div>
    </div>
  </div>
</div>
<div id="rcMain">
<?php if ($err !== ''): ?><div class="rc-note">Could not read the truck or driver list: <?= h($err) ?></div><?php endif; ?>
<div class="rc-grid">
  <div class="rc-card"><h3>By truck type</h3><table class="rc"><thead><tr><th></th><th class="n">Trucks</th><th class="n">Filled</th><th class="n">To fill</th><th class="n">Spare</th></tr></thead><tbody>
    <?php foreach ($byType as $k => $x): ?><tr><td><?= h($k) ?></td><td class="n"><?= $x['t'] ?></td><td class="n"><?= $x['f'] ?></td><td class="n"><b><?= $x['o'] ?></b></td><td class="n"><?= $x['s'] ?></td></tr><?php endforeach; ?>
    <tr class="tot"><td>Total</td><td class="n"><?= $nTrucks ?></td><td class="n"><?= $nFilled ?></td><td class="n"><?= $nOpen ?></td><td class="n"><?= $nSpare ?></td></tr></tbody></table></div>
  <div class="rc-card"><h3>By who owns the truck</h3><table class="rc"><thead><tr><th></th><th class="n">Trucks</th><th class="n">Filled</th><th class="n">To fill</th><th class="n">Spare</th></tr></thead><tbody>
    <?php foreach ($byOwned as $k => $x): ?><tr><td><?= h($k) ?></td><td class="n"><?= $x['t'] ?></td><td class="n"><?= $x['f'] ?></td><td class="n"><b><?= $x['o'] ?></b></td><td class="n"><?= $x['s'] ?></td></tr><?php endforeach; ?></tbody></table>
    </div>
  <div class="rc-card"><h3>By terminal (truck's domicile)</h3><table class="rc"><thead><tr><th></th><th class="n">Trucks</th><th class="n">Filled</th><th class="n">To fill</th><th class="n">Spare</th></tr></thead><tbody>
    <?php foreach ($byDom as $k => $x): ?><tr><td><?= h($k) ?></td><td class="n"><?= $x['t'] ?></td><td class="n"><?= $x['f'] ?></td><td class="n"><b><?= $x['o'] ?></b></td><td class="n"><?= $x['s'] ?></td></tr><?php endforeach; ?></tbody></table></div>
  <div class="rc-card"><h3>Who is driving what &mdash; driver type by truck type</h3>
    <?php if ($matrix): ?><table class="rc"><thead><tr><th>Driver type</th><?php foreach ($cols as $c): ?><th class="n"><?= h($c) ?></th><?php endforeach; ?><th class="n">Total</th></tr></thead><tbody>
    <?php foreach ($matrix as $dt => $m): ?><tr><td><?= h($dt) ?></td><?php $sum = 0; foreach ($cols as $c): $sum += $m[$c] ?? 0; ?><td class="n"><?= $m[$c] ?? 0 ?></td><?php endforeach; ?><td class="n"><b><?= $sum ?></b></td></tr><?php endforeach; ?></tbody></table>
    <?php else: ?><span class="rc-sub">No drivers are assigned to a truck.</span><?php endif; ?></div>
  <div class="rc-card rc-two"><h3>Trucks in service (<?= $nTrucks ?>)</h3>
    <div class="rc-scroll"><table class="rc srt"><thead><tr><th>Truck</th><th>Type</th><th>Owned</th><th>Terminal</th><th>Make / year</th><th>Seat</th><th>Driver</th><th>Driver type</th><th>Works</th></tr></thead><tbody>
    <?php foreach ($rows as $r):
        $ds = $r['Drivers'] ?: [['Driver' => '', 'DType' => '', 'Works' => '']];
        foreach ($ds as $i => $d): ?>
      <tr><td><b><?= h($r['Num']) ?></b></td><td><?= h($r['TType']) ?></td><td><?= h($r['Owned']) ?></td><td><?= h($r['Dom']) ?></td><td><?= h(trim($r['Make'] . ' ' . ($r['Year'] ?: ''))) ?></td>
      <td><?= ($r['Spare'] ? '<span class="chip sp">Spare</span>' : ($r['Open'] ? '<span class="chip open">To fill</span>' : '<span class="chip ok">Filled</span>')) ?></td>
      <td><?= h($d['Driver']) ?></td><td><?= h($d['DType']) ?></td><td><?= h($d['Works']) ?></td></tr>
    <?php endforeach; endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="9" class="rc-sub">No trucks match.</td></tr><?php endif; ?></tbody></table></div></div>
  <div class="rc-card"><h3>Drivers with no truck (<?= count($free) ?>)</h3>
    <div class="rc-scroll"><table class="rc srt"><thead><tr><th>Driver</th><th>Terminal</th><th>Type</th><th>Truck on file</th></tr></thead><tbody>
    <?php foreach ($free as $d): ?><tr><td><?= h($d['Driver']) ?></td><td><?= h($d['Terminal']) ?></td><td><?= h($d['DType']) ?></td><td><?= h($d['BadTruck'] ?? '') ?></td></tr><?php endforeach; ?>
    <?php if (!$free): ?><tr><td colspan="4" class="rc-sub">None.</td></tr><?php endif; ?></tbody></table></div></div>
</div>
</div>
</div>
<script>
(function () {   // click a heading to sort that list (again to reverse)
  function val(td) { var t = (td.textContent || '').trim(); if (t === '') return null; var n = parseFloat(t.replace(/,/g, '')); if (!isNaN(n) && /^-?[\d.,]+$/.test(t)) return n; return t.toLowerCase(); }
  Array.prototype.forEach.call(document.querySelectorAll('table.srt'), function (tb) {
    var ths = tb.tHead.rows[0].cells, tbody = tb.tBodies[0];
    Array.prototype.forEach.call(ths, function (th, i) { th.addEventListener('click', function () {
      var dir = th.classList.contains('asc') ? -1 : 1; Array.prototype.forEach.call(ths, function (h) { h.classList.remove('asc', 'desc'); }); th.classList.add(dir === 1 ? 'asc' : 'desc');
      var rs = Array.prototype.slice.call(tbody.rows).filter(function (r) { return r.cells.length > i; });
      rs.sort(function (a, b) { var x = val(a.cells[i]), y = val(b.cells[i]); if (x === null && y === null) return 0; if (x === null) return 1; if (y === null) return -1; return (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y))) * dir; });
      rs.forEach(function (r) { tbody.appendChild(r); });
    }); });
  });
})();
</script>
<script>
(function () {   // Plan moves, truck first: every truck of ours and who is on it; change the driver, add a planned driver or make it a spare, then apply together
  var D = <?= json_encode($planD, JSON_UNESCAPED_UNICODE) ?>, T = <?= json_encode($planT, JSON_UNESCAPED_UNICODE) ?>, CAN = <?= $canApply ? 'true' : 'false' ?>, URL = <?= json_encode(BASE_URL . '/recruiting/trucks/assign.php') ?>, TERMS = <?= json_encode($planTerms) ?>;
  function $(id) { return document.getElementById(id); } function esc(x) { return String(x == null ? '' : x).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  var sortCol = 0, sortDir = 1, TK = {}, plan = {}, now = {}, ps = {}, pk = {}, tpos = {}, tnow = {}, nx = 0, pend = '';   // plan/now: driver -> truck; ps: planned spare flag; tpos: planned terminal of a spare; pend: truck a new planned driver is for
  T.forEach(function (t) { TK[t.n] = t; ps[t.n] = t.sp; pk[t.n] = false; tnow[t.n] = t.d; tpos[t.n] = t.d; });
  D.forEach(function (d) { now[d.e] = d.t; plan[d.e] = d.t; });
  function tmOf(t) { return ps[t.n] ? tpos[t.n] : t.d; }
  function occ(src) { var o = {}; D.forEach(function (d) { var t = src[d.e]; if (t) (o[t] = o[t] || []).push(d); }); return o; }
  function first(n) { return String(n).split(' ')[0]; }
  function drvChanges() { return D.filter(function (d) { return !d.x && plan[d.e] !== now[d.e]; }); }
  function trkChanges() { return T.filter(function (t) { return pk[t.n] || ps[t.n] !== t.sp || (ps[t.n] && tpos[t.n] !== tnow[t.n]); }); }
  function nplanned() { return D.filter(function (d) { return d.x; }).length; }
  function nchanges() { return drvChanges().length + trkChanges().length; }
  function save() { try { var o = {}; drvChanges().forEach(function (d) { o[d.e] = { f: now[d.e], t: plan[d.e] }; }); localStorage.setItem('rtPlan', JSON.stringify(o)); } catch (e) { } }
  try { var sv = JSON.parse(localStorage.getItem('rtPlan') || '{}'); D.forEach(function (d) { if (sv[d.e] && sv[d.e].f === d.t && (sv[d.e].t === '' || TK[sv[d.e].t])) plan[d.e] = sv[d.e].t; }); } catch (e) { }
  function tdesc(n) { var t = TK[n]; return t ? n + (t.ds ? ' (' + t.ds + ')' : '') : n; }
  function dopts() {   // every driver, grouped by his terminal, with where he is now
    var g = {}; D.forEach(function (d) { (g[d.tm] = g[d.tm] || []).push(d); });
    return Object.keys(g).sort(function (a, b) { return a === 'No terminal' ? 1 : b === 'No terminal' ? -1 : a.localeCompare(b); }).map(function (k) { return '<optgroup label="' + esc(k) + ' drivers">' + g[k].map(function (d) { return '<option value="' + esc(d.e) + '">' + esc(d.n + (d.ty ? ' · ' + d.ty : '') + (d.x ? ' · planned' : (now[d.e] ? ' · on ' + now[d.e] : ' · no truck'))) + '</option>'; }).join('') + '</optgroup>'; }).join('');
  }
  function names(list) { return list.map(function (d) { return d.n; }).join(', '); }
  function ptm(t, cur) { return ps[t.n] ? tpos[t.n] : (!pk[t.n] && cur.length && cur[0].tm && cur[0].tm !== 'No terminal' ? cur[0].tm : t.d); }   // a truck sits where its driver is based; a spare where you put it
  function sortVals(x) { var t = x.t; return [t.n, x.was.length ? names(x.was) : (t.sp ? 'Spare' : 'To fill'), pk[t.n] ? 'Parked' : ps[t.n] ? 'Spare' : (x.cur.length ? names(x.cur) : 'To fill'), ps[t.n] || pk[t.n] ? '' : x.cur.map(function (d) { return d.ty || 'Not set'; }).join(', '), t.ds || '', t.ty, t.d, ptm(t, x.cur)]; }
  function cmpRows(a, b) { var p = sortVals(a)[sortCol], q = sortVals(b)[sortCol], r = String(p).localeCompare(String(q), undefined, { numeric: true, sensitivity: 'base' }) * sortDir; return r || a.t.n.localeCompare(b.t.n, undefined, { numeric: true, sensitivity: 'base' }); }
  function rows() {
    var o = occ(plan), no = occ(now), q = $('pmFind').value.trim().toLowerCase(), only = $('pmChg').checked, base = '<option value="">(no driver – to fill)</option><option value="__spare">Make it a spare</option><option value="__park">Park it (no driver, for now)</option><option value="__new">+ New planned driver...</option>' + dopts(), g = [];
    T.forEach(function (t) {
      var cur = o[t.n] || [], was = no[t.n] || [], ids = function (a) { return a.map(function (d) { return d.e; }).sort().join('|'); };
      var chg = ids(cur) !== ids(was) || pk[t.n] || ps[t.n] !== t.sp || (ps[t.n] && tpos[t.n] !== tnow[t.n]);
      if (only && !chg) return; if (q && (t.n.toLowerCase().indexOf(q) < 0 && names(cur).toLowerCase().indexOf(q) < 0 && names(was).toLowerCase().indexOf(q) < 0 && (t.ds || '').toLowerCase().indexOf(q) < 0)) return;
      g.push({ t: t, cur: cur, was: was, chg: chg });
    });
    var h = '';
    g.sort(cmpRows);
    Array.prototype.forEach.call(document.querySelectorAll('#pmHead th'), function (th, i) { th.classList.toggle('asc', i === sortCol && sortDir === 1); th.classList.toggle('desc', i === sortCol && sortDir === -1); });
    g.forEach(function (x) {
      var t = x.t, sp = ps[t.n], pkd = pk[t.n], pv = pkd ? '__park' : sp ? '__spare' : (x.cur[0] ? x.cur[0].e : ''), now1 = t.sp ? 'Spare' : (x.was.length ? esc(names(x.was)) : '<span class="chip open">To fill</span>');
      var sel = base.replace('value="' + esc(pv) + '"', 'value="' + esc(pv) + '" selected'), note = [];
      if (x.cur.length > 1 && !sp && !pkd) note.push('also: ' + esc(names(x.cur.slice(1))));
      x.was.forEach(function (d) { if (!plan[d.e]) note.push('<span class="pm-warn">' + esc(d.n) + ' would have no truck</span>'); });
      h += '<tr class="' + (x.chg ? 'chg' : '') + '"><td><b>' + esc(t.n) + '</b>' + (sp ? ' <span class="chip sp">Spare</span>' : '') + (pkd ? ' <span class="chip open">Parked</span>' : '') + '</td><td>' + now1 + '</td><td><select data-t="' + esc(t.n) + '">' + sel + '</select>'
        + (sp ? ' <select data-st="' + esc(t.n) + '" title="Terminal">' + TERMS.map(function (z) { return '<option' + (z === tpos[t.n] ? ' selected' : '') + '>' + esc(z) + '</option>'; }).join('') + '</select>' : '') + '</td><td>' + esc(sp || pkd ? '' : x.cur.map(function (d) { return d.ty || 'Not set'; }).join(', ')) + '</td><td>' + esc(t.ds) + '</td><td>' + esc(t.ty) + '</td><td>' + esc(t.d) + '</td><td>' + (ptm(t, x.cur) !== t.d ? '<b style="color:#8a5a00">' + esc(ptm(t, x.cur)) + '</b>' : esc(ptm(t, x.cur))) + '</td><td>' + note.join('<br>') + '</td></tr>';
    });
    var sc = $('pmScroll').scrollTop; $('pmRows').innerHTML = h || '<tr><td colspan="9" class="rc-sub">No trucks match.</td></tr>'; $('pmScroll').scrollTop = sc;
  }
  function seats(sp) { var o = occ(plan), r = {}; T.forEach(function (t) { var k = t.ty; r[k] = r[k] || { t: 0, f: 0, o: 0, s: 0, p: 0 }; if (pk[t.n]) { r[k].p++; return; } if (sp(t)) { r[k].s++; return; } r[k].t++; r[k][o[t.n] ? 'f' : 'o']++; }); return r; }
  function nowSeats() { var o = occ(now), r = {}; T.forEach(function (t) { var k = t.ty; r[k] = r[k] || { t: 0, f: 0, o: 0, s: 0, p: 0 }; if (t.sp) { r[k].s++; return; } r[k].t++; r[k][o[t.n] ? 'f' : 'o']++; }); return r; }
  function side() {
    var a = nowSeats(), b = seats(function (t) { return ps[t.n]; }), ks = Object.keys(b).sort(), h = '<thead><tr><th></th><th class="n">Filled</th><th class="n">To fill</th><th class="n">Spare</th><th class="n">Parked</th></tr></thead><tbody>';
    function cell(x, y, bad) { return '<td class="n">' + (x === y ? y : x + ' &rarr; <b' + (bad && y > x ? ' style="color:#b23a2e"' : '') + '>' + y + '</b>') + '</td>'; }
    ks.forEach(function (k) { var x = a[k] || { f: 0, o: 0, s: 0, p: 0 }, y = b[k]; h += '<tr><td>' + esc(k) + '</td>' + cell(x.f, y.f) + cell(x.o, y.o, true) + cell(x.s, y.s) + cell(x.p, y.p) + '</tr>'; });
    var free = D.filter(function (d) { return !plan[d.e]; }), freeNow = D.filter(function (d) { return !now[d.e] && !d.x; });
    $('pmSum').innerHTML = h + '<tr class="tot"><td>Drivers with no truck</td><td class="n" colspan="4">' + (freeNow.length === free.length ? free.length : freeNow.length + ' &rarr; <b>' + free.length + '</b>') + '</td></tr></tbody>';
    var m = {}, cols = {}, o = occ(plan); T.forEach(function (t) { (o[t.n] || []).forEach(function (d) { var dt = d.ty || 'Not set'; m[dt] = m[dt] || {}; m[dt][t.ty] = (m[dt][t.ty] || 0) + 1; cols[t.ty] = 1; }); });
    var cs = Object.keys(cols).sort(), mh = '<thead><tr><th>Driver type</th>' + cs.map(function (c) { return '<th class="n">' + esc(c) + '</th>'; }).join('') + '</tr></thead><tbody>';
    Object.keys(m).sort().forEach(function (dt) { mh += '<tr><td>' + esc(dt) + '</td>' + cs.map(function (c) { return '<td class="n">' + (m[dt][c] || 0) + '</td>'; }).join('') + '</tr>'; });
    $('pmMat').innerHTML = mh + '</tbody>';
    $('pmFree').innerHTML = free.length ? '<thead><tr><th>Driver</th><th>Type</th><th>Terminal</th><th>Was on</th></tr></thead><tbody>' + free.map(function (d) { return '<tr><td>' + esc(d.n) + '</td><td>' + esc(d.ty) + '</td><td>' + esc(d.tm) + '</td><td>' + esc(now[d.e] || '') + '</td></tr>'; }).join('') + '</tbody>' : '<tbody><tr><td class="rc-sub">Every driver has a truck.</td></tr></tbody>';
    var c = nchanges(), np = nplanned(); $('pmCount').textContent = c + (c === 1 ? ' change' : ' changes') + (np ? ' + ' + np + ' planned driver' + (np === 1 ? '' : 's') : ''); if ($('pmApply')) $('pmApply').disabled = !c;
  }
  function all() { rows(); side(); save(); }
  function clearTruck(n, except) { D.forEach(function (d) { if (plan[d.e] === n && d.e !== except) plan[d.e] = ''; }); }
  function addDriver(id, name, ty, tm, truck) { D.push({ e: id, n: name, ty: ty, w: '', tm: tm, t: '', x: true }); now[id] = ''; plan[id] = truck || ''; D.sort(function (a, b) { return a.n.localeCompare(b.n); }); }
  function reset() { D = D.filter(function (d) { return !d.x; }); D.forEach(function (d) { plan[d.e] = now[d.e]; }); T.forEach(function (t) { ps[t.n] = t.sp; pk[t.n] = false; tpos[t.n] = tnow[t.n]; }); }
  $('pmRows').addEventListener('change', function (ev) {
    var s = ev.target, n = s.getAttribute('data-t'), st = s.getAttribute('data-st');
    if (st) { tpos[st] = s.value; all(); return; }
    if (!n) return; var v = s.value, o = occ(plan)[n] || [];
    if (v === '__new') { pend = n; $('pmAlab').textContent = 'New planned driver for truck ' + n + ' (never saved to the Drivers list):'; $('pmAt').value = TK[n].d && TERMS.indexOf(TK[n].d) >= 0 ? TK[n].d : TERMS[0]; $('pmAddF').hidden = false; $('pmAn').focus(); rows(); return; }
    if (v === '__park') { clearTruck(n, ''); ps[n] = false; pk[n] = true; }
    else if (v === '__spare') { clearTruck(n, ''); pk[n] = false; if (!ps[n]) { ps[n] = true; if (TERMS.indexOf(tpos[n]) < 0) tpos[n] = TERMS[0]; } }
    else if (v === '') { clearTruck(n, ''); ps[n] = false; pk[n] = false; }
    else { ps[n] = false; pk[n] = false; if (o[0] && o[0].e !== v) plan[o[0].e] = ''; plan[v] = n; }
    all();
  });
  $('pmHead').addEventListener('click', function (ev) { var th = ev.target.closest ? ev.target.closest('th') : null; if (!th) return; var i = Array.prototype.indexOf.call(th.parentNode.children, th); if (i > 7) return; if (i === sortCol) sortDir = -sortDir; else { sortCol = i; sortDir = 1; } rows(); });
  $('pmFind').addEventListener('input', rows); $('pmChg').addEventListener('change', rows);
  $('pmReset').addEventListener('click', function () { reset(); all(); });
  var types = {}; D.forEach(function (d) { if (d.ty) types[d.ty] = 1; }); ['Company'].forEach(function (x) { types[x] = types[x] || 1; }); delete types.IC;
  $('pmAm').innerHTML = Object.keys(types).sort().map(function (x) { return '<option>' + esc(x) + '</option>'; }).join(''); $('pmAt').innerHTML = TERMS.map(function (x) { return '<option>' + esc(x) + '</option>'; }).join('');
  $('pmAdd').addEventListener('click', function () { pend = ''; $('pmAlab').textContent = 'A planned driver with no truck yet (never saved to the Drivers list):'; $('pmAddF').hidden = false; $('pmAn').focus(); });
  $('pmAcancel').addEventListener('click', function () { $('pmAddF').hidden = true; pend = ''; });
  $('pmAok').addEventListener('click', function () { nx++; var id = 'NEW' + nx + '-' + Date.now().toString(36), nm = $('pmAn').value.trim() || ('New hire ' + nx); addDriver(id, nm, $('pmAm').value, $('pmAt').value, ''); if (pend) { ps[pend] = false; pk[pend] = false; var cur = occ(plan)[pend] || []; if (cur[0]) plan[cur[0].e] = ''; plan[id] = pend; } $('pmAn').value = ''; $('pmAddF').hidden = true; pend = ''; all(); });
  $('pmOpen').addEventListener('click', function () { $('pm').hidden = false; $('rcMain').hidden = true; $('pmOpen').hidden = true; $('pmTools').hidden = false; all(); window.dispatchEvent(new Event('resize')); });
  $('pmClose').addEventListener('click', function () { $('pm').hidden = true; $('rcMain').hidden = false; $('pmOpen').hidden = false; $('pmTools').hidden = true; $('pmAddF').hidden = true; window.dispatchEvent(new Event('resize')); });
  $('pmPdf').addEventListener('click', function () {   // a printable report, before and after the shuffle: trucks that will be active on one list, parked / spare / unseated trucks on another (choose Save as PDF as the printer)
    var o = occ(plan), no = occ(now), cur = PL.filter(function (x) { return x.id === curPlan; })[0], act = '', oth = '', na = 0, no2 = 0;
    T.map(function (t) { return { t: t, cur: o[t.n] || [], was: no[t.n] || [] }; }).sort(cmpRows).forEach(function (it) {   // in the order the list is sorted
      var t = it.t, was = it.was, now2 = it.cur, active = !pk[t.n] && !ps[t.n] && now2.length > 0,
        after = pk[t.n] ? 'PARKED (no driver)' : ps[t.n] ? 'SPARE' : (now2.length ? now2.map(function (d) { return d.n + (d.x ? ' (planned)' : ''); }).join(', ') : 'UNSEATED (to fill)'),
        before = t.sp ? 'Spare' : (was.length ? was.map(function (d) { return d.n; }).join(', ') : 'To fill'), tmA = ptm(t, now2), tmB = t.d || '',
        chg = was.map(function (d) { return d.e; }).sort().join('|') !== now2.map(function (d) { return d.e; }).sort().join('|') || pk[t.n] || ps[t.n] !== t.sp || tmA !== tmB,
        left = '<tr' + (chg ? ' class="c"' : '') + '><td><b>' + esc(t.n) + '</b></td><td>' + esc(t.ds) + '</td><td>' + esc(t.ty) + '</td><td>' + esc(before) + '</td><td>' + esc(tmB) + '</td>';
      if (active) { na++; act += left + '<td class="a">' + (chg ? esc(after) : '') + '</td><td class="a">' + (chg ? esc(tmA) : '') + '</td></tr>'; }
      else { no2++; oth += left + '<td class="a">' + esc(after) + '</td><td class="a">' + esc(pk[t.n] ? tmB : tmA) + '</td></tr>'; }
    });
    var free = D.filter(function (d) { return !plan[d.e]; }), fh = free.length ? '<h2>Drivers with no truck after the shuffle (' + free.length + ')</h2><p>' + free.map(function (d) { return esc(d.n) + (d.tm ? ' (' + esc(d.tm) + ')' : '') + (d.x ? ' planned' : ''); }).join('; ') + '</p>' : '';
    function tbl(first, body, hd) { return '<table><thead><tr><th>Truck</th><th>Make / model / year</th><th>Type</th><th>Driver now</th><th>Terminal now</th><th class="a">' + hd[0] + '</th><th class="a">' + hd[1] + '</th></tr></thead><tbody>' + body + '</tbody></table>'; }
    var w = window.open('', '_blank'); if (!w) { window.alert('Allow pop-ups for this site to print the report.'); return; }
    w.document.write('<!doctype html><html><head><meta charset="utf-8"><title>Truck plan</title><style>body{font-family:Arial,Helvetica,sans-serif; font-size:11px; color:#111; margin:18px;} h1{font-size:18px; margin:0 0 6px;} h2{font-size:13px; margin:16px 0 4px;} h2.pb{page-break-before:always; margin-top:0;} table{border-collapse:collapse; width:100%;} th{background:#12233d; color:#fff; text-align:left; padding:4px 6px; font-size:10.5px;} td{padding:3px 6px; border-bottom:1px solid #ddd;} th.a{background:#8a5a00;} td.a{background:#fff6dc;} tr.c td{font-weight:700;} tr.c td.a{background:#ffe9a8;} thead{display:table-header-group;} tr{page-break-inside:avoid;} @page{size:landscape; margin:12mm;} @media print{body{margin:0; -webkit-print-color-adjust:exact; print-color-adjust:exact;}}</style></head><body><h1>Truck plan: before and after</h1>'
      + '<h2>Active trucks, with a driver after the shuffle (' + na + ')</h2>' + tbl(0, act || '<tr><td colspan="7">None</td></tr>', ['Driver after', 'Terminal after'])
      + '<h2 class="pb">Parked, spare and unseated trucks after the shuffle (' + no2 + ')</h2>' + tbl(1, oth || '<tr><td colspan="7">None</td></tr>', ['Status after', 'Terminal after']) + fh + '</body></html>');
    w.document.close(); w.focus(); setTimeout(function () { w.print(); }, 400);
  });
  function spareMoves() { return trkChanges().map(function (t) { return { truck: t.n, fsp: t.sp ? 1 : 0, fd: tnow[t.n], tsp: ps[t.n] ? 1 : 0, tpk: pk[t.n] ? 1 : 0, td: tpos[t.n] }; }); }
  if ($('pmApply')) $('pmApply').addEventListener('click', function () {
    var ch = drvChanges(), tc = trkChanges(); if (!ch.length && !tc.length) return;
    var lines = ch.slice(0, 12).map(function (d) { return d.n + ': ' + (now[d.e] || 'none') + ' -> ' + (plan[d.e] || 'none'); }).concat(tc.map(function (t) { return 'Truck ' + t.n + ': ' + (t.sp ? 'spare at ' + tnow[t.n] : 'active') + ' -> ' + (pk[t.n] ? 'PARKED' : ps[t.n] ? 'spare at ' + tpos[t.n] : 'active'); }));
    if (!window.confirm('Save ' + ch.length + ' driver truck change' + (ch.length === 1 ? '' : 's') + (tc.length ? ' and ' + tc.length + ' truck status change' + (tc.length === 1 ? '' : 's') : '') + '?' + (nplanned() ? '\n\n(Planned drivers are not saved to the Drivers list.)' : '') + '\n\n' + lines.join('\n') + (ch.length > 12 ? '\n...and ' + (ch.length - 12) + ' more' : ''))) return;
    var fd = new FormData(); fd.append('moves', JSON.stringify(ch.map(function (d) { return { emp: d.e, from: now[d.e], to: plan[d.e] }; }))); fd.append('spares', JSON.stringify(spareMoves()));
    $('pmApply').disabled = true;
    fetch(URL, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.success) { window.alert('Not saved: ' + (j.error || 'unknown error')); $('pmApply').disabled = false; return; }
      try { localStorage.removeItem('rtPlan'); } catch (e) { }
      window.alert(j.done + ' saved' + (j.skipped && j.skipped.length ? '\n\nSkipped:\n' + j.skipped.join('\n') : '')); location.reload();
    }).catch(function () { window.alert('Not saved: could not reach the server.'); $('pmApply').disabled = false; });
  });
  var PL = <?= json_encode($savedPlans, JSON_UNESCAPED_UNICODE) ?>, curPlan = 0;
  function post(fd) { return fetch(URL, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function plist() { $('pmPlans').innerHTML = '<option value="0">Saved plans' + (PL.length ? ' (' + PL.length + ')' : '') + '...</option>' + PL.map(function (p) { return '<option value="' + p.id + '">' + esc(p.name + ' · ' + p.at) + '</option>'; }).join(''); $('pmPlans').value = String(curPlan); $('pmDel').disabled = !curPlan; }
  function movesNow() { return drvChanges().map(function (d) { return { emp: d.e, name: d.n, from: now[d.e], to: plan[d.e] }; }).concat(D.filter(function (d) { return d.x; }).map(function (d) { return { emp: d.e, name: d.n, x: 1, ty: d.ty, tm: d.tm, from: '', to: plan[d.e] }; })).concat(spareMoves()); }
  $('pmPlans').addEventListener('change', function () { curPlan = +this.value; $('pmDel').disabled = !curPlan; });
  $('pmLoad').addEventListener('click', function () {
    var p = PL.filter(function (x) { return x.id === curPlan; })[0]; if (!p) { window.alert('Pick a saved plan first.'); return; }
    reset(); var bad = 0, late = [];
    p.moves.forEach(function (m) {
      if (m.truck) {
        var t = TK[m.truck]; if (!t) { bad++; return; }
        if (m.fsp === undefined) { if (t.sp) tpos[m.truck] = m.to; else bad++; return; }   // plans saved by the earlier version: terminal of a spare
        if ((t.sp ? 1 : 0) !== m.fsp) { bad++; return; } ps[m.truck] = !!m.tsp; pk[m.truck] = !!m.tpk; tpos[m.truck] = m.td || tpos[m.truck]; return;
      }
      if (m.x) { late.push(m); return; }
      if (now[m.emp] === undefined || now[m.emp] !== m.from || (m.to !== '' && !TK[m.to])) { bad++; return; } plan[m.emp] = m.to;
    });
    late.forEach(function (m) { addDriver(m.emp, m.name, m.ty, m.tm, m.to && TK[m.to] ? m.to : ''); });
    all(); if (bad) window.alert(bad + ' move' + (bad === 1 ? '' : 's') + ' in this plan no longer apply (the driver or truck has changed since it was saved) and ' + (bad === 1 ? 'was' : 'were') + ' left out.');
  });
  $('pmSave').addEventListener('click', function () {
    var mv = movesNow(); if (!mv.length) { window.alert('There are no changes to save.'); return; }
    var cur = PL.filter(function (x) { return x.id === curPlan; })[0], nm = window.prompt(cur ? 'Plan name (keep it to replace "' + cur.name + '", or type a new name to save a copy):' : 'Name this plan:', cur ? cur.name : ''); if (nm === null) return; nm = nm.trim(); if (!nm) return;
    var id = cur && nm === cur.name ? cur.id : 0, fd = new FormData(); fd.append('action', 'plan_save'); fd.append('id', id); fd.append('name', nm); fd.append('moves', JSON.stringify(mv));
    post(fd).then(function (j) { if (!j.success) { window.alert('Not saved: ' + (j.error || 'unknown error')); return; } var at = new Date().toISOString().slice(0, 16).replace('T', ' '), e = PL.filter(function (x) { return x.id === j.id; })[0]; if (e) { e.name = nm; e.moves = mv; e.at = at; } else PL.push({ id: j.id, name: nm, moves: mv, by: '', at: at }); PL.sort(function (a, b) { return a.name.localeCompare(b.name); }); curPlan = j.id; plist(); })
      .catch(function () { window.alert('Not saved: could not reach the server.'); });
  });
  $('pmDel').addEventListener('click', function () {
    var cur = PL.filter(function (x) { return x.id === curPlan; })[0]; if (!cur || !window.confirm('Delete the saved plan "' + cur.name + '"?')) return;
    var fd = new FormData(); fd.append('action', 'plan_delete'); fd.append('id', cur.id);
    post(fd).then(function (j) { if (!j.success) { window.alert('Not deleted: ' + (j.error || 'unknown error')); return; } PL = PL.filter(function (x) { return x.id !== cur.id; }); curPlan = 0; plist(); });
  });
  plist();
  if (drvChanges().length) { $('pmOpen').textContent = 'Plan moves (' + drvChanges().length + ' pending)'; }
})();
</script>
<script>
(function () {   // the page itself never scrolls: filter bar and stats bar stay put, only the area under them scrolls
  function lock() {
    var b = document.getElementById('rcBody'); if (!b) return; var f = document.querySelector('footer'), fh = f ? f.offsetHeight : 0;
    b.style.height = Math.max(240, window.innerHeight - b.getBoundingClientRect().top - fh) + 'px'; b.style.overflow = 'auto'; b.style.boxSizing = 'border-box';
    document.documentElement.style.overflow = 'hidden'; document.body.style.overflow = 'hidden';
  }
  lock(); window.addEventListener('resize', lock); window.addEventListener('load', lock); setTimeout(lock, 300);
  var hdr = document.querySelector('header.ui-filters'); if (hdr) { var t = hdr.querySelector('.filters-toggle'); if (t) t.addEventListener('click', function () { setTimeout(lock, 50); setTimeout(lock, 250); }); }
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
