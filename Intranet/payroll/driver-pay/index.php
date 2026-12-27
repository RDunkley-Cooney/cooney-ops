<?php
// Payroll > Driver Pay (company driver pay: payroll workbooks vs what Paymate paid, Task 27).
// One row per driver per pay period (dbo.vDriverPayCheck); click a row to see its pay lines (dbo.vDriverPayItemCheck). Read only (report_ro).
$pageTitle = 'Driver Pay';
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-driver-pay');
$pdo = get_pdo();

$err = ''; $periods = []; $rows = []; $items = []; $period = '';
$yExplicit = isset($_GET['y']); $fy = $yExplicit ? ((string)$_GET['y'] === 'all' ? 0 : (int)$_GET['y']) : (int)date('Y'); $fm = (int)($_GET['m'] ?? 0);   // this year unless another (or All years, y=all) is picked   // Year and Month narrow the pay periods listed
try {
    $periods = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P, MAX(CONVERT(varchar(10), PayDate, 23)) AS PD FROM dbo.vDriverPayCheck GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC")->fetchAll(PDO::FETCH_ASSOC);
    $allPeriods = $periods;
    if (!$yExplicit && $fy && !array_filter($periods, fn($p) => (int)substr($p['P'], 0, 4) === $fy)) $fy = 0;   // nothing paid yet this year: show every year
    $periods = array_values(array_filter($periods, fn($p) => (!$fy || (int)substr($p['P'], 0, 4) === $fy) && (!$fm || (int)substr($p['P'], 5, 2) === $fm)));
    $want = (string)($_GET['p'] ?? '');
    if ($want === 'all') $period = 'all';
    foreach ($periods as $p) if ($p['P'] === $want) $period = $want;
    if ($period === '' && $periods) $period = (($yExplicit && $fy) || $fm) ? 'all' : $periods[0]['P'];
    if ($period !== '' && $periods) {
        $pw = $period === 'all' ? "PayPeriodEnd IN (" . implode(',', array_map(fn($p) => "CAST('" . $p['P'] . "' AS date)", $periods)) . ")" : "PayPeriodEnd = CAST(:p AS date)";
        $pb = $period === 'all' ? [] : [':p' => $period];
        $st = $pdo->prepare("SELECT CONVERT(varchar(10), C.PayPeriodEnd, 23) AS PE, da.Terminal AS Terminal, C.SettlementID, C.JournalID, C.Workbook, C.Division, C.DriverName, C.EmpCode, C.EmployeeName, C.Dept, C.TMWDriverID,
                C.WorkbookTotal, C.JournalTotal, C.Difference, C.WorkbookVacation, C.JournalVacation, C.AdditionsNote, C.PettyCash, C.TotalDeductions, C.NetPay, C.VacOwed, C.LinesDiffer, C.Status
            FROM dbo.vDriverPayCheck C OUTER APPLY (SELECT TOP 1 v.Terminal FROM dbo.vDriverAssetInfo v
                WHERE ISNULL(LTRIM(RTRIM(v.Terminal)), '') <> '' AND (LTRIM(RTRIM(v.[Emp #])) IN (LTRIM(RTRIM(C.TMWDriverID)), LTRIM(RTRIM(C.EmpCode))) OR LTRIM(RTRIM(v.Driver)) = LTRIM(RTRIM(C.DriverName)))
                ORDER BY CASE WHEN LTRIM(RTRIM(v.[Emp #])) IN (LTRIM(RTRIM(C.TMWDriverID)), LTRIM(RTRIM(C.EmpCode))) THEN 0 ELSE 1 END, CASE WHEN v.[Last Day] IS NULL THEN 0 ELSE 1 END) da
            WHERE C.$pw ORDER BY C.DriverName, C.EmployeeName");
        $st->execute($pb);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = $r['SettlementID'] !== null ? 's' . $r['SettlementID'] : 'j' . $r['JournalID'];
            $name = trim((string)$r['DriverName']) !== '' ? trim((string)$r['DriverName']) : trim((string)$r['EmployeeName']);
            $rows[] = ['pe' => $r['PE'], 'term' => trim((string)$r['Terminal']), 'k' => $key, 'sid' => $r['SettlementID'] !== null ? (int)$r['SettlementID'] : null, 'jid' => $r['JournalID'] !== null ? (int)$r['JournalID'] : null,
                'wb' => trim((string)$r['Workbook']), 'div' => trim((string)$r['Division']), 'name' => $name, 'emp' => trim((string)$r['EmpCode']), 'dept' => trim((string)$r['Dept']), 'tmw' => trim((string)$r['TMWDriverID']),
                'wt' => $r['WorkbookTotal'] === null ? null : (float)$r['WorkbookTotal'], 'jt' => $r['JournalTotal'] === null ? null : (float)$r['JournalTotal'], 'diff' => $r['Difference'] === null ? null : (float)$r['Difference'],
                'wv' => $r['WorkbookVacation'] === null ? null : (float)$r['WorkbookVacation'], 'jv' => $r['JournalVacation'] === null ? null : (float)$r['JournalVacation'],
                'note' => trim((string)$r['AdditionsNote']), 'petty' => $r['PettyCash'] === null ? null : (float)$r['PettyCash'], 'ded' => $r['TotalDeductions'] === null ? null : (float)$r['TotalDeductions'],
                'net' => $r['NetPay'] === null ? null : (float)$r['NetPay'], 'ld' => (int)$r['LinesDiffer'], 'status' => trim((string)$r['Status'])];
        }
        $st = $pdo->prepare("SELECT SettlementID, JournalID, PayCode, WorkbookQty, WorkbookRate, WorkbookAmount, JournalQty, JournalRate, JournalAmount, AmountDiff, Status
            FROM dbo.vDriverPayItemCheck WHERE $pw ORDER BY PayCode");
        $st->execute($pb);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $key = $i['SettlementID'] !== null ? 's' . $i['SettlementID'] : 'j' . $i['JournalID'];
            $f = function ($v) { return $v === null ? null : (float)$v; };
            $items[$key][] = [trim((string)$i['PayCode']), $f($i['WorkbookQty']), $f($i['WorkbookRate']), $f($i['WorkbookAmount']), $f($i['JournalQty']), $f($i['JournalRate']), $f($i['JournalAmount']), $f($i['AmountDiff']), trim((string)$i['Status'])];
        }
    }
} catch (Throwable $e) { $err = safe_err($e); }
// "Total OK, lines differ" where the lines that do not pair up carry the same dollars on both sides (a code named differently, or one code split in two): reconciled, nothing to chase.
require_once __DIR__ . '/../../includes/paycode-links.php'; $lkNP = dp_code_links($pdo)['notpaid'];
foreach ($rows as &$rw) {
    if ($rw['status'] !== 'Total OK, lines differ') continue;
    $sw = 0.0; $sj = 0.0; foreach ($items[$rw['k']] ?? [] as $it) { if ($it[8] === 'OK' || isset($lkNP[dp_code_key($it[0])])) continue; $sw += (float)$it[3]; $sj += (float)$it[6]; }   // a code marked Not paid out on Lists > Payroll > Codes (sql/280)
    if (abs($sw - $sj) < 0.02) $rw['status'] = 'OK, lines reconciled';
}
unset($rw);
// The workbook's Petty Cash column (receipts paid back, and the yearly safety allowance): which Paymate line paid them.
require_once __DIR__ . '/../../includes/pay-reimburse.php'; $rbL = array_filter($rows, fn($r) => $r['petty'] > 0) ? dp_reimb_lines($pdo) : [];
foreach ($rows as &$rw) if ($rw['petty'] > 0) $rw['rb'] = dp_reimb_check($rw['petty'], $rw['emp'], $rw['pe'], $rw['jid'] !== null, $rbL);
foreach ($rows as &$rw) if (isset($rw['rb'])) $rw['rb']['label'] = strtolower(dp_reimb_label($rw['rb']['codes']));
unset($rw);
// Pay against the union contract, for the locals we hold one for: con = [local, below, look at or above, checked]
require_once __DIR__ . '/../../includes/pay-contract.php'; $conAny = false;
if ($rows) { try { $pes = array_column($rows, 'pe'); $pc = pay_contract_checks($pdo, min($pes), max($pes)) ?? [];
    foreach ($rows as &$rw) if ($rw['sid'] !== null && isset($pc[$rw['sid']])) { $x = $pc[$rw['sid']]; if ($x['early']) continue; $conAny = true; $rw['con'] = [$x['local'], $x['n']['below'] ?? 0, ($x['n']['check'] ?? 0) + ($x['n']['above'] ?? 0)]; }
    unset($rw); } catch (Throwable $ep) { error_log('driver-pay contract check: ' . $ep->getMessage()); } }
// Sign-offs (dbo.DriverPayReview, sql/227): a tick counts only while both totals are what they were when it was made.
$revOf = []; $revErr = '';
try { foreach ($pdo->query("SELECT *, CONVERT(varchar(16), ReviewedAt, 120) AS At FROM dbo.DriverPayReview")->fetchAll(PDO::FETCH_ASSOC) as $rv) $revOf[$rv['ReviewKey']] = $rv; } catch (Throwable $er) { $revErr = 'sql/227 has not been run, so Reviewed ticks cannot be saved yet.'; }
foreach ($rows as &$rw) {
    $rv = $revOf[$rw['k']] ?? null; $rw['rev'] = ''; $rw['revOk'] = 0; $rw['why'] = '';
    if ($rv) {
        $rw['rev'] = $rv['ReviewedBy'] . ', ' . date('M j, g:i A', strtotime($rv['At']));
        $rw['why'] = trim((string)($rv['Note'] ?? ''));
        $rw['revOk'] = (abs((float)$rv['WorkbookTotal'] - (float)$rw['wt']) < 0.005 && abs((float)$rv['JournalTotal'] - (float)$rw['jt']) < 0.005) ? 1 : 0;
    }
}
unset($rw);
$yrs = array_values(array_unique(array_map(fn($p) => (int)substr($p['P'], 0, 4), $allPeriods ?? $periods)));
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / Driver Pay';
$statuses = ['OK', 'OK, lines reconciled', 'Total OK, lines differ', 'Different', 'Not in journal', 'Not on workbook', 'No employee match', 'Vacation used for insurance', 'Nothing to pay'];
?>
<?php
$pageTitle = 'Driver Pay';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';
payroll_shell_start('payroll-driver-pay');
ob_start(); ?>
<div class="dbx-ctl dp-ctl">
<select id="fY" class="month-select" title="Year"><option value="all"<?= !$fy ? ' selected' : '' ?>>All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
<select id="fM" class="month-select" title="Month"><option value="">All months</option><?php foreach (['January','February','March','April','May','June','July','August','September','October','November','December'] as $i => $mn): ?><option value="<?= $i + 1 ?>"<?= $i + 1 === $fm ? ' selected' : '' ?>><?= $mn ?></option><?php endforeach; ?></select>
<select id="fP" class="month-select" title="Pay period"><option value="all"<?= $period === 'all' ? ' selected' : '' ?>>All periods<?= ($fy || $fm) ? ' in range' : '' ?></option><?php foreach ($periods as $p): ?><option value="<?= h($p['P']) ?>"<?= $p['P'] === $period ? ' selected' : '' ?>><?= h($p['P']) ?> (paid <?= h($p['PD']) ?>)</option><?php endforeach; ?></select>
<span hidden><select id="fTm"><option value="">All</option></select><select id="fDiv"><option value="">All</option></select></span>   <?php /* Terminal and Division are chosen in the summary tile (the selects stay, hidden, for its clicks) */ ?>
<span hidden><select id="fWb" ><option value="">All</option></select></span>
<span hidden><select id="fSt" ><option value="">All</option><option value="review">Needs review</option><option value="__rev">Reviewed</option><option value="__con">Contract: below or to look at</option><?php foreach ($statuses as $s): ?><option><?= h($s) ?></option><?php endforeach; ?></select></span>
<input type="text" id="fQ" class="text-input" style="width:140px" title="Search" placeholder="driver, employee #">
</div>
<?php $ctl = ob_get_clean();
payroll_shell_head('Driver Pay', $ctl);
?>
<style>
  .dbx-head .dbx-ctl{flex-wrap:nowrap; gap:5px; min-width:0; align-items:center;} .dbx-head .dbx-ctl > *{min-width:0; flex:0 1 auto; max-width:128px; font-size:12px !important;} .dbx-head .dbx-ctl select, .dbx-head .dbx-ctl input{height:26px !important; box-sizing:border-box !important; padding:2px 4px !important;}
  #stats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(110px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
  #stats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important;}
  #stats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #stats .stat .v{font-size:16px !important; font-family:inherit !important;} #stats .stat .v.flag{color:#b23a2e;}
  .dp-tiles{display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:6px; flex:none;} .dp-tiles > .fx-card{flex:none !important;} .dp-sumcard{padding:2px 12px 8px !important; height:210px; overflow:auto !important; min-height:0;}   /* the same height whatever the data */ .dp-sumcard .dp-sh{margin:6px 0 2px;} .dp-sumcard thead th{position:sticky; top:0; z-index:2;} .dp-main{min-height:0;}
  .dbx-head .dbx-ctl input#fQ{background:#fff !important; color:var(--ink,#1b2430) !important; border:1px solid #c9d1de !important; border-radius:6px !important; font:inherit; font-size:12px !important; height:26px !important; padding:2px 8px !important; width:140px;} .dbx-head .dbx-ctl input#fQ::placeholder{color:#8a93a3;}
  /* row heights as the Fuel tables (fuel/broker-pay-fuel.php .bf-table) */
  #tbl th, #tbl td{white-space:nowrap; padding:3px 8px; line-height:1.25;} #tbl th{padding:5px 8px;} #tbl td:last-child{max-width:280px; overflow:hidden; text-overflow:ellipsis;}
  #tbl tr.drv td{height:auto;} #tbl .sp{line-height:1.25; padding:0 10px;} #tbl input.rvb{margin:0; vertical-align:middle;}
  .dp-sh{height:20px; line-height:20px; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--ink-soft); margin:8px 0 2px;} .dp-sh .dim{font-weight:400; text-transform:none; letter-spacing:0; margin-left:6px;} .dp-sum{width:100%;} .dp-sum td:first-child{max-width:120px; overflow:hidden; text-overflow:ellipsis;} .dp-sum tr.dp-all td{border-bottom:1px solid var(--line,#e1e6ef); font-weight:700;}
  .dp-sum th,.dp-sum td{padding:2px 8px; font-size:12.5px; white-space:nowrap;} .dp-sum tbody tr{cursor:pointer;} .dp-sum tbody tr:hover td{background:#f1f5fb;} .dp-sum tbody tr.on td{background:#e4eefb; font-weight:700;}
  .dp-main{padding:0 !important; overflow:auto !important;} .dp-main .table-wrap{padding:0 12px 12px;}
  .dp-bar{display:flex; align-items:center; justify-content:space-between; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); min-height:26px; padding:6px 12px 0; margin:0 0 4px;} .dp-bar .dim{font-weight:400; font-size:12px; margin-left:6px; color:var(--ink-soft);}
  .fs-xb{font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;} .dp-main thead th{position:sticky; top:0; z-index:2;}
  .controls{display:flex; flex-wrap:wrap; gap:6px 16px; align-items:flex-end; margin:0 0 6px;} .control-group{display:flex; flex-direction:column; align-items:flex-start; gap:2px;}
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;} td.n,th.n{text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap;}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:9px;} th.sorted.desc::after{content:' \25BC';}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
  .sp{display:inline-block; font-size:11px; font-weight:600; padding:1px 10px; border-radius:10px; background:#e6e8ec; color:#5b6472; white-space:nowrap;}
  .sp.ok{background:#dcefe3; color:#1f6b3a;} .sp.bad{background:#fbe3e1; color:#a3231d;} .sp.warn{margin:0; background:#fdf0d5; color:#8a5a00;} .sp.mute{background:#eceff3; color:#7a8594;}
  td.diff.bad{color:#b3261e; font-weight:700;} tr.drv{cursor:pointer;} tr.drv:hover td{background:#f1f5fb;} tr.sub td{background:#f6f8fc; padding:6px 16px 12px 40px;}
  table.items{border-collapse:collapse; font-size:12px;} table.items th,table.items td{padding:3px 12px 3px 0; border:0; background:none;} table.items tr.bad td{color:#b3261e; font-weight:600;}
  a.dl{color:var(--accent,#2b5d8a); font-weight:600; text-decoration:none;} a.dl:hover{text-decoration:underline;} .muted{color:#7a8594;} .rbx{color:#b3261e; font-weight:700;} .tw{font-size:12px; color:var(--muted); margin-top:4px;}
</style>
  <div class="stat-bar" id="stats"></div>
  <?php if ($revErr): ?><div class="load-error" style="margin:8px 16px"><?= h($revErr) ?></div><?php endif; ?>
<div id="reportHeader" hidden><button type="button" id="filtersToggle"></button></div>   <?php /* maintenance/_common.js wires this filter-collapse button; the filters now live in the page header */ ?>
<div class="dp-tiles">
<?php foreach (['Tm' => ['By terminal', 'Terminal'], 'Dv' => ['By division', 'Division'], 'St' => ['By status', 'Status']] as $tk => [$tl, $th]): ?><div class="fx-card dp-sumcard"><div class="dp-sh"><?= h($tl) ?> <span class="dim" id="dpn<?= $tk ?>"></span></div><table class="report-table dp-sum" id="dps<?= $tk ?>"><thead><tr><th><?= h($th) ?></th><th class="n">Drivers</th><th class="n" title="Workbook total">Workbook</th><th class="n" title="Paymate total">Paymate</th><th class="n" title="Workbook total less Paymate total">Difference</th><th class="n" title="Drivers to look at: not OK and not yet reviewed">Look</th></tr></thead><tbody></tbody></table></div><?php endforeach; ?>
</div>
<div class="fx-card dp-main"><div class="dp-bar"><span>Drivers <span class="dim" id="dpCount"></span></span><button type="button" class="fs-xb" id="dpXp">Expand</button></div><div class="table-wrap">
  <?php if ($err): ?><div class="load-error"><strong>Couldn't load driver pay.</strong><br><?= h($err) ?></div>
  <?php elseif (!$rows): ?><div class="empty-state">No driver pay for those filters (or none imported yet: Task 27, ImportDriverPay).</div>
  <?php else: ?>
    <table id="tbl" class="report-table"><thead><tr>
      <th data-k="pe" id="thPe">Pay period</th><th data-k="name">Driver</th><th data-k="term">Terminal</th><th data-k="wb">Workbook</th><th data-k="div">Division</th><th data-k="emp">Employee #</th>
      <th data-k="wt" class="n">Workbook total</th><th data-k="jt" class="n">Paymate total</th><th data-k="diff" class="n">Difference</th>
      <th data-k="ded" class="n">Deductions</th><th data-k="net" class="n">Net pay</th><th data-k="status">Status</th><?php if ($conAny): ?><th data-k="conS" title="Pay against the union contract. Open the driver to see each rule">Contract</th><?php endif; ?><th data-k="revOk" title="Tick when you have checked this driver's pay">Reviewed</th><th data-k="note">Additions</th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="empty" style="display:none">No drivers match.</div>
  <?php endif; ?>
  </div></div>
<?php payroll_shell_end(); ?>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../../maintenance/_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var ITEMS = <?= json_encode((object)$items, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function money(v) { return v == null ? '' : v.toLocaleString('en-CA', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
  function qty(v) { return v == null ? '' : (Math.round(v * 100) / 100).toLocaleString('en-CA'); }
  function reload(keepP) { var q = []; if ($('fY').value) q.push('y=' + $('fY').value); if ($('fM').value) q.push('m=' + $('fM').value); if (keepP) q.push('p=' + $('fP').value); location.search = q.length ? '?' + q.join('&') : ''; }
  $('fY').addEventListener('change', function () { reload(false); }); $('fM').addEventListener('change', function () { reload(false); }); $('fP').addEventListener('change', function () { reload(true); });
  if (!$('tbl')) return;
  var sortKey = 'name', sortDir = 1, view = [], open = {};
  function uniq(f) { var o = {}; ALL.forEach(function (r) { if (r[f]) o[r[f]] = 1; }); return Object.keys(o).sort(); }
  uniq('div').forEach(function (v) { var o = document.createElement('option'); o.textContent = v; $('fDiv').appendChild(o); });
  uniq('term').forEach(function (v) { var o = document.createElement('option'); o.textContent = v; $('fTm').appendChild(o); });
  uniq('wb').forEach(function (v) { var o = document.createElement('option'); o.textContent = v; $('fWb').appendChild(o); });
  function isOk(s) { return s === 'OK' || s === 'OK, lines reconciled' || s === 'Vacation used for insurance'; }
  function cls(s) { return isOk(s) ? 'ok' : (s === 'Nothing to pay' ? 'mute' : (s === 'Total OK, lines differ' || s === 'No employee match' ? 'warn' : 'bad')); }
  function icls(s) { return s === 'OK' ? '' : 'bad'; }
  function href(r) { return 'detail.php?' + (r.sid ? 's=' + r.sid : 'j=' + r.jid); }
  var CON = <?= $conAny ? 'true' : 'false' ?>;
  function conBad(r) { return !!r.con && (r.con[1] + r.con[2]) > 0; }
  ALL.forEach(function (r) { r.conS = r.con ? -(r.con[1] * 100 + r.con[2]) : null; });   // sorts the most to look at first, drivers with no contract last
  function conPill(r) { if (!r.con) return ''; var b = r.con[1], c = r.con[2]; return '<a class="dl" style="text-decoration:none" href="' + href(r) + '" title="Local ' + esc(r.con[0]) + ' contract"><span class="sp ' + (b ? 'bad' : c ? 'warn' : 'ok') + '">' + (b ? b + ' below' + (c ? ', ' + c + ' to look at' : '') : c ? c + ' to look at' : 'OK') + '</span></a>'; }
  function passes(r, skip) {
    var st = $('fSt').value, tm = $('fTm').value, dv = $('fDiv').value, wb = $('fWb').value, q = $('fQ').value.trim().toLowerCase();
    if (skip !== 'St' && (st === 'review' ? (isOk(r.status) || r.status === 'Nothing to pay' || r.revOk) : (st === '__rev' ? !r.revOk : st === '__con' ? !conBad(r) : (st && r.status !== st)))) return false;
    if (skip !== 'Tm' && tm && r.term !== tm) return false; if (skip !== 'Dv' && dv && r.div !== dv) return false; if (wb && r.wb !== wb) return false;
    return !q || (r.name + ' ' + r.emp + ' ' + r.tmw).toLowerCase().indexOf(q) >= 0;
  }
  var SK = ['', 'n', 'wt', 'jt', 'd', 'look'], sumSort = {};   // tile headers: column -> what it sorts by; sumSort[tile] = [column, direction]
  var SUMS = { Tm: ['term', 'fTm'], Dv: ['div', 'fDiv'], St: ['status', 'fSt'] };
  function dol(v) { return '$' + Math.round(v).toLocaleString('en-CA'); }   // whole dollars: the tiles are narrow
  function summaries() {   // By terminal / division / status: the drivers that pass every filter except that one; click a row to filter by it (click again, or All, to clear)
    Object.keys(SUMS).forEach(function (k) {
      var f = SUMS[k][0], sel = $(SUMS[k][1]), g = {}, tot = { n: 0, wt: 0, jt: 0, look: 0 };
      function add(o, r) { o.n++; o.wt += r.wt || 0; o.jt += r.jt || 0; if (!isOk(r.status) && r.status !== 'Nothing to pay' && !r.revOk) o.look++; }
      ALL.forEach(function (r) { if (!passes(r, k)) return; var v = r[f] || '(none)'; add(g[v] || (g[v] = { n: 0, wt: 0, jt: 0, look: 0 }), r); add(tot, r); });
      var keys = Object.keys(g).sort(function (a, b) { return g[b].n - g[a].n || a.localeCompare(b); }), cur = sel.value, ss = sumSort[k];
      if (ss) keys.sort(function (a, b) { function v(o) { return ss[0] === 4 ? Math.round((o.wt - o.jt) * 100) : o[SK[ss[0]]]; } return (ss[0] === 0 ? a.localeCompare(b) : v(g[a]) - v(g[b])) * ss[1] || a.localeCompare(b); });
      [].forEach.call($('dps' + k).tHead.rows[0].cells, function (th, i) { th.classList.toggle('sorted', !!ss && ss[0] === i); th.classList.toggle('desc', !!ss && ss[0] === i && ss[1] < 0); });
      function line(label, o, v, on, cls) { var d = Math.round((o.wt - o.jt) * 100) / 100;
        return '<tr data-v="' + esc(v) + '" class="' + (on ? 'on ' : '') + (cls || '') + '"><td title="' + esc(label) + '">' + esc(label) + '</td><td class="n">' + o.n + '</td><td class="n">' + dol(o.wt) + '</td><td class="n">' + dol(o.jt) + '</td><td class="n' + (Math.abs(d) >= 0.02 ? ' diff bad' : '') + '">' + money(d) + '</td><td class="n' + (o.look ? ' diff bad' : '') + '">' + (o.look || '') + '</td></tr>'; }
      var h = line(k === 'Tm' ? 'All terminals' : k === 'Dv' ? 'All divisions' : 'All statuses', tot, '', cur === '', 'dp-all');
      if (k === 'St') { var nr = { n: 0, wt: 0, jt: 0, look: 0 }, rv = { n: 0, wt: 0, jt: 0, look: 0 };
        ALL.forEach(function (r) { if (!passes(r, k)) return; if (!(isOk(r.status) || r.status === 'Nothing to pay' || r.revOk)) add(nr, r); if (r.revOk) add(rv, r); });
        h += line('Needs review', nr, 'review', cur === 'review', 'dp-all') + line('Reviewed', rv, '__rev', cur === '__rev', 'dp-all');
        if (CON) { var cn = { n: 0, wt: 0, jt: 0, look: 0 }; ALL.forEach(function (r) { if (passes(r, k) && conBad(r)) add(cn, r); }); h += line('Contract check', cn, '__con', cur === '__con', 'dp-all'); } }
      keys.forEach(function (v) { h += line(v, g[v], v === '(none)' ? '' : v, cur !== '' && cur === v); });
      $('dps' + k).tBodies[0].innerHTML = h; $('dpn' + k).textContent = '';
    });
  }
  var xp = $('dpXp'); if (xp) xp.addEventListener('click', function () {   // Expand / Collapse every driver's pay lines
    var on = xp.textContent === 'Expand'; open = {}; if (on) view.forEach(function (r) { open[r.k] = true; }); xp.textContent = on ? 'Collapse' : 'Expand'; render();
  });
  Object.keys(SUMS).forEach(function (k) { $('dps' + k).tBodies[0].addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-v]'); if (!tr) return; var sel = $(SUMS[k][1]), v = tr.getAttribute('data-v');
    if (tr.classList.contains('dp-all') && v === '' || (v === '' && tr.querySelector('td') && /^All /.test(tr.querySelector('td').textContent))) { ['fTm', 'fDiv', 'fSt'].forEach(function (id) { $(id).value = ''; }); render(); return; }   // an All row lists everything again
    sel.value = (sel.value === v) ? '' : v; if (sel.value !== v && v !== '') sel.value = ''; render();
  }); });
  Object.keys(SUMS).forEach(function (k) { [].forEach.call($('dps' + k).tHead.rows[0].cells, function (th, i) { th.style.cursor = 'pointer'; th.addEventListener('click', function () { var s = sumSort[k]; sumSort[k] = s && s[0] === i ? [i, -s[1]] : [i, i === 0 ? 1 : -1]; summaries(); }); }); });   // the All / Needs review rows stay on top
  function render() {
    var st = $('fSt').value, tm = $('fTm').value, dv = $('fDiv').value, wb = $('fWb').value, q = $('fQ').value.trim().toLowerCase();
    view = ALL.filter(function (r) {
      if (st === 'review' ? (isOk(r.status) || r.status === 'Nothing to pay' || r.revOk) : (st === '__rev' ? !r.revOk : st === '__con' ? !conBad(r) : (st && r.status !== st))) return false;
      if (tm && r.term !== tm) return false; if (dv && r.div !== dv) return false; if (wb && r.wb !== wb) return false;
      return !q || (r.name + ' ' + r.emp + ' ' + r.tmw).toLowerCase().indexOf(q) >= 0;
    });
    view.sort(function (a, b) { var x = a[sortKey], y = b[sortKey]; if (x == null || x === '') return 1; if (y == null || y === '') return -1; return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true})) * sortDir; });
    var ok = 0, bad = 0, wt = 0, jt = 0;
    var rvd = 0;
    view.forEach(function (r) { if (r.revOk) rvd++; if (isOk(r.status)) ok++; else if (r.status !== 'Nothing to pay' && !r.revOk) bad++; wt += r.wt || 0; jt += r.jt || 0; });
    $('stats').innerHTML = '<div class="stat"><span class="k">Drivers</span><span class="v">' + view.length + '</span></div><div class="stat"><span class="k">OK</span><span class="v">' + ok + '</span></div><div class="stat"><span class="k">Reviewed</span><span class="v">' + rvd + '</span></div><div class="stat"><span class="k">Differences</span><span class="v' + (bad ? ' flag' : '') + '">' + bad + '</span></div>' +
      '<div class="stat"><span class="k">Workbook total</span><span class="v">' + money(wt) + '</span></div><div class="stat"><span class="k">Paymate total</span><span class="v">' + money(jt) + '</span></div><div class="stat"><span class="k">Difference</span><span class="v' + (Math.abs(wt - jt) >= 0.02 ? ' flag' : '') + '">' + money(Math.round((wt - jt) * 100) / 100) + '</span></div>';
    summaries();
    if ($('dpCount')) $('dpCount').textContent = view.length + ' shown';
    var h = '';
    view.forEach(function (r, i) {
      h += '<tr class="drv" data-i="' + i + '"><td class="nw">' + esc(r.pe) + '</td><td><a class="dl" href="' + href(r) + '">' + esc(r.name) + '</a></td><td>' + esc(r.term) + '</td><td>' + esc(r.wb) + '</td><td>' + esc(r.div) + '</td><td>' + esc(r.emp) + '</td><td class="n">' + money(r.wt) + '</td><td class="n">' + money(r.jt) + '</td>' +
        '<td class="n diff' + (r.diff != null && Math.abs(r.diff) >= 0.02 && r.status !== 'Vacation used for insurance' ? ' bad' : '') + '">' + money(r.diff) + '</td><td class="n">' + money(r.ded) + '</td><td class="n">' + money(r.net) + '</td><td><span class="sp ' + cls(r.status) + '">' + esc(r.status) + '</span>' + (r.ld && r.status !== 'Vacation used for insurance' ? ' <span class="muted">(' + r.ld + ' line' + (r.ld > 1 ? 's' : '') + ')</span>' : '') + '</td>' + (CON ? '<td>' + conPill(r) + '</td>' : '') + '<td class="rv">' + (r.status === 'Nothing to pay' ? '' : '<label title="' + esc(r.revOk ? 'Reviewed by ' + r.rev + (r.why ? ': ' + r.why : '') : (r.rev ? 'Changed since ' + r.rev + ': check it again' : 'Tick when you have checked this pay')) + '"><input type="checkbox" class="rvb" data-k="' + esc(r.k) + '"' + (r.revOk ? ' checked' : '') + '>' + (r.rev && !r.revOk ? ' <span class="sp warn">changed</span>' : '') + '</label>') + '</td><td>' + esc(r.note) + (r.rb ? ' <span class="' + (r.rb.ok === false ? 'rbx' : 'muted') + '" title="' + esc(r.rb.text) + '">' + esc(r.rb.label) + ' ' + money(r.petty) + (r.rb.ok === false ? ': check' : (r.rb.codes ? ' (' + esc(r.rb.codes) + ')' : '')) + '</span>' : '') + '</td></tr>';
      if (open[r.k]) {
        var it = ITEMS[r.k] || [];
        h += '<tr class="sub"><td colspan="' + (CON ? 15 : 14) + '">' + (it.length ? '<table class="items"><thead><tr><th>Pay code</th><th class="n">Workbook qty</th><th class="n">Rate</th><th class="n">Amount</th><th class="n">Paymate qty</th><th class="n">Rate</th><th class="n">Amount</th><th class="n">Diff</th><th>Status</th></tr></thead><tbody>' +
          it.map(function (x) { return '<tr class="' + (r.status === 'Vacation used for insurance' ? '' : icls(x[8])) + '"><td>' + esc(x[0]) + '</td><td class="n">' + qty(x[1]) + '</td><td class="n">' + money(x[2]) + '</td><td class="n">' + money(x[3]) + '</td><td class="n">' + qty(x[4]) + '</td><td class="n">' + money(x[5]) + '</td><td class="n">' + money(x[6]) + '</td><td class="n">' + money(x[7]) + '</td><td>' + esc(r.status === 'Vacation used for insurance' && x[8] !== 'OK' ? r.status : x[8]) + '</td></tr>'; }).join('') + '</tbody></table>' : '<span class="muted">No pay lines.</span>') + '</td></tr>';
      }
    });
    $('tbl').tBodies[0].innerHTML = h;
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0); });
  }
  $('tbl').tBodies[0].addEventListener('click', function (e) {
    var cb = e.target.closest('input.rvb');
    if (cb) {   // sign off / clear one driver's pay; the server reads the totals itself
      var key = cb.dataset.k, on = cb.checked, row = ALL.filter(function (x) { return x.k === key; })[0], why = '';
      if (on && row && !isOk(row.status)) { why = (window.prompt('Why is this pay correct? The reason shows on Payroll > Pay Explanations.', row.why || '') || '').trim(); if (!why) { cb.checked = false; return; } }
      var body = 'key=' + encodeURIComponent(key) + '&checked=' + (on ? 1 : 0) + '&note=' + encodeURIComponent(why);
      var x = new XMLHttpRequest(); x.open('POST', 'review-save.php'); x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
      x.onload = function () { var j = null; try { j = JSON.parse(x.responseText); } catch (er) { } if (!j || !j.success) { cb.checked = !on; alert((j && j.error) || 'Could not save the tick.'); return; } if (row) { row.revOk = on ? 1 : 0; row.why = on ? why : ''; row.rev = on && j.rev ? j.rev.by + ', ' + j.rev.at : ''; } render(); };
      x.onerror = function () { cb.checked = !on; alert('Could not save the tick.'); }; x.send(body); return;
    }
    if (e.target.closest('a') || e.target.closest('label')) return;
    var tr = e.target.closest('tr.drv'); if (!tr) return;
    var r = view[+tr.dataset.i]; open[r.k] = !open[r.k]; render();
  });
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; } render(); }); });
  ['fSt', 'fTm', 'fDiv', 'fWb'].forEach(function (id) { $(id).addEventListener('change', render); }); $('fQ').addEventListener('input', render);
  render();
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
