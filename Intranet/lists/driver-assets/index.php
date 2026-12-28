<?php
$pageTitle = 'Drivers';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-drivers');
$pdo = get_pdo(); // report_ro reads; edits go through save.php (fuel_editor)

$domList = ['Belleville', 'Brantford', 'Kingston', 'Montreal', 'Napanee', 'Ottawa', 'Prescott', 'Toronto'];
$err = '';
$rows = [];
try {
    $base = "SELECT v.[Emp #] AS Emp, v.Terminal, v.Truck, v.Driver, v.ID, v.USA, v.BID, v.Works, v.Drives, v.[Type] AS DType, v.Phone, v.Email,
               CONVERT(varchar(10), v.Birthdate, 23) AS Birthdate, v.Age,
               CONVERT(varchar(10), v.[Hire Date], 23) AS HireDate,
               CONVERT(varchar(10), v.Seniority, 23) AS Seniority,
               CONVERT(varchar(10), v.[Last Day], 23) AS LastDay,
               v.Years, v.Comments, v.Notices, v.[Employment Status] AS Emp_Status, v.[Truck Type] AS TruckType";
    $payOf = []; $payOfP = []; $payErr = '';   // Paymate link (dbo.PayrollEmployeeXref, matched on Emp #): the workbook and the name on it; blank if the table is not there
    try { foreach ($pdo->query("SELECT LTRIM(RTRIM(EmpCode)) AS E, LTRIM(RTRIM(TMWDriverID)) AS T, LTRIM(RTRIM(PNetDriverID)) AS P, DriverAssetMatch AS M, Workbook, WorkbookName, Dept FROM dbo.PayrollEmployeeXref")->fetchAll() as $px) {
        // the link to Driver Assets is the TMW driver ID (= Emp # here); the import also matches by Paymate employee # or by name, so key on both
        if ((int)$px['M'] === 1 && (string)$px['T'] !== '' && !isset($payOf[(string)$px['T']])) $payOf[(string)$px['T']] = $px;
        if (!isset($payOf[(string)$px['E']])) $payOf[(string)$px['E']] = $px;
        if ((string)$px['P'] !== '' && !isset($payOfP[(string)$px['P']])) $payOfP[(string)$px['P']] = $px;   // a driver whose Emp # is not the Paymate code is found by the PeopleNet ID
    } } catch (Throwable $ep) { $payOf = []; $payErr = 'The Pay book / Pay name link could not be read (is SELECT granted to report_ro on dbo.PayrollEmployeeXref?): ' . safe_err($ep); }
    try {
        // PeopleNet ID (sql/88) and the last day the GPS data shows that ID.
        $rows = $pdo->query($base . ",
               v.PNetDriverID AS PNet, gp.D AS LastGps
        FROM dbo.vDriverAssetInfo v
        OUTER APPLY (SELECT TOP 1 CONVERT(varchar(10), g.GPSDateTime, 23) AS D FROM dbo.vGPSPosition g WHERE g.DriverIDAlpha = v.PNetDriverID ORDER BY g.GPSDateTime DESC) gp
        ORDER BY CASE WHEN v.[Employment Status] = 'Active' THEN 0 ELSE 1 END, v.Driver")->fetchAll();
    } catch (Throwable $e1) {
        // sql/88 not run yet: the page still works, without the PeopleNet ID columns
        $rows = $pdo->query($base . ", CAST(NULL AS varchar(10)) AS PNet, CAST(NULL AS varchar(10)) AS LastGps
        FROM dbo.vDriverAssetInfo v
        ORDER BY CASE WHEN v.[Employment Status] = 'Active' THEN 0 ELSE 1 END, v.Driver")->fetchAll();
        $err = 'The PeopleNet ID column is not set up yet -- run sql/88. ' . safe_err($e1);
    }
} catch (Throwable $e) {
    $err = 'The driver table could not be read -- has sql/68 been run, and sql/66 (grants)? ' . safe_err($e);
}
// Pick lists (keep in step with save.php)
$LISTS = [
    'id' => ['Yes', 'No'], 'usa' => ['Yes', 'No'],
    'bid' => ['DAYCAB', 'BUNK', 'DNS'],
    'works' => ['Part Time', 'DAYCAB', 'BUNK', 'NLE'],
    'type' => ['Company', 'Driver Service', 'IC', 'IC Employee'],
];
function dr_select(string $cls, array $list, string $cur): string {
    $o = '<option value="">&mdash;</option>'; $cur = trim($cur); $f = false;
    foreach ($list as $v) { $sel = strcasecmp($cur, $v) === 0; if ($sel) $f = true; $o .= '<option value="' . h($v) . '"' . ($sel ? ' selected' : '') . '>' . h($v) . '</option>'; }
    if ($cur !== '' && !$f) $o .= '<option value="' . h($cur) . '" selected>' . h($cur) . '</option>';
    return '<select class="' . $cls . '">' . $o . '</select>';
}
$aliasOf = [];   // other workbook spellings of each employee's name (dbo.PayrollEmployeeName, sql/172), keyed by the Paymate employee #
try { foreach ($pdo->query("SELECT LTRIM(RTRIM(EmpCode)) AS E, Workbook, WorkbookName, MatchMethod FROM dbo.PayrollEmployeeName")->fetchAll(PDO::FETCH_ASSOC) as $al) $aliasOf[(string)$al['E']][] = ['wb' => trim((string)$al['Workbook']), 'n' => trim((string)$al['WorkbookName']), 'how' => trim((string)$al['MatchMethod'])]; } catch (Throwable $eal) { $aliasErr = 'Other pay names need sql/172.'; }
$unlinkedNames = []; $unlinkedPairs = [];
try { foreach ($pdo->query("SELECT DISTINCT S.Workbook, S.DriverName FROM dbo.DriverPaySettlement S WHERE NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref X WHERE X.Workbook = S.Workbook AND X.WorkbookName = S.DriverName) ORDER BY S.DriverName")->fetchAll(PDO::FETCH_ASSOC) as $un) { $unlinkedNames[] = trim((string)$un['DriverName']); $unlinkedPairs[] = [trim((string)$un['Workbook']), trim((string)$un['DriverName'])]; } } catch (Throwable $eu) {}
$allNames = [];   // every workbook name (so a driver whose name is already linked somewhere can still be picked); the unlinked ones come first
try { foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM(DriverName)) AS N FROM dbo.DriverPaySettlement WHERE ISNULL(DriverName, '') <> '' ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC) as $an) { $allNames[] = (string)$an['N']; } } catch (Throwable $ea) {}
foreach ($rows as &$rw) { $px = $payOf[trim((string)$rw['Emp'])] ?? (trim((string)($rw['PNet'] ?? '')) !== '' ? ($payOfP[trim((string)$rw['PNet'])] ?? null) : null); $rw['PayWb'] = $px ? trim((string)$px['Workbook']) : ''; $rw['PayName'] = $px ? trim((string)$px['WorkbookName']) : ''; $rw['HasPay'] = $px ? 1 : 0; $rw['PayEmp'] = $px ? (string)$px['E'] : ''; $rw['PayDept'] = $px ? trim((string)($px['Dept'] ?? '')) : '';
    $rw['Aliases'] = array_values(array_filter($aliasOf[$rw['PayEmp']] ?? [], fn($a) => strcasecmp(preg_replace('/\s+/', ' ', $a['n']), preg_replace('/\s+/', ' ', trim($rw['PayName']))) !== 0)); }
unset($rw);
require_once __DIR__ . '/../../includes/tmw-last-move.php';
$tmwAll = tmw_last_moves($pdo); $tmwMove = $tmwAll['driver']; $tmwErr = $tmwAll['err'] . (!$tmwMove && !$tmwAll['err'] ? 'No completed stops matched.' : '');   // last completed TMW stop per driver (matched on the PNet ID = TMW driver ID)
$LEAVE = ['Terminated', 'Resigned', 'Retired', 'Other'];   // why a driver left (sql/181 adds dbo.DriverAssetInfo.LeaveReason); keep in step with save.php
$leaveOf = [];
try { foreach ($pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS E, LeaveReason AS R FROM dbo.DriverAssetInfo WHERE LeaveReason IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $lv) $leaveOf[(string)$lv['E']] = (string)$lv['R']; } catch (Throwable $el) { /* sql/181 not run yet */ }
$leadOf = []; $leadOk = true;   // lead hands (sql/287), used by the contract check on Payroll > Driver Pay
try { foreach ($pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS E FROM dbo.DriverAssetInfo WHERE LeadHand = 1")->fetchAll(PDO::FETCH_ASSOC) as $lv) $leadOf[(string)$lv['E']] = 1; } catch (Throwable $el) { $leadOk = false; }
$vacOf = []; $vacOk = true;   // hire date for vacation (sql/295), when it differs from Hire Date; used by the contract check on Payroll > Driver Pay
try { foreach ($pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS E, CONVERT(varchar(10), VacationHireDate, 23) AS D FROM dbo.DriverAssetInfo WHERE VacationHireDate IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $lv) $vacOf[(string)$lv['E']] = (string)$lv['D']; } catch (Throwable $el) { $vacOk = false; }
$terminated = 0;
foreach ($rows as $r) { if ($r['Emp_Status'] !== 'Active') $terminated++; }

$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Drivers';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('it-drivers');
lists_head('Drivers', '<button type="button" id="addRowBtn" class="fp-primary">+ Add driver</button><input type="search" id="drSearch" class="dr-search" placeholder="Search drivers" title="Search name, Emp #, truck, phone, pay name" style="width:170px">'
    . '<span id="drF-status" style="display:contents"></span><span id="drF-who" style="display:contents"></span>'
    . '<button type="button" id="payMatchBtn" style="display:none" title="Fill Pay book and Pay name for unlinked drivers from the imported payroll names (only clear, one-to-one matches)">Match pay names</button>'
    . '<button type="button" class="pay-tgl" title="Show or hide PNet ID and the pay columns (Pay book, Pay name, Dept, Lead, Other pay names)">Pay info &#9656;</button>'
    . '<button type="button" id="drClear" title="Reset all filters">Clear filters</button>'
    . '<span id="drF-hid" style="display:none"></span><span id="drCount" style="display:none"></span>', '');
?>
<style>
#lxStats .stat { cursor: pointer; }
.dbx-head button, .dbx-head select, .dbx-ttl { white-space: nowrap; }
#drTable { table-layout: fixed; width: 100%; min-width: 0; }
#drTable th, #drTable td { padding: 3px 0 !important; overflow: hidden; }
#drTable td input, #drTable td select { width: calc(100% - 2px) !important; margin: 0 1px !important; }
/* Pay info: the Pay book / Pay name / Dept / Lead / Other pay names columns (PNet ID and the pay columns, 24-29; the Pay info button is in the filter bar) stay folded away until a Pay info button is pressed */
#drTable:not(.pay-open) th:nth-child(n+24):nth-child(-n+29), #drTable:not(.pay-open) td:nth-child(n+24):nth-child(-n+29) { display: none; }
#drTable:not(.pay-open) col:nth-child(n+24):nth-child(-n+29) { display: none; }
#drTable.pay-open { min-width: 2200px; }
.pay-tgl { font-size: 11px; padding: 1px 5px; cursor: pointer; border: 1px solid #9bb0cc; background: #eef3fa; color: #1f3d6b; border-radius: 3px; white-space: nowrap; }
#drTable thead th { font-size: 11px; cursor: pointer; user-select: none; white-space: nowrap; text-overflow: ellipsis; }
#drTable thead th:hover { text-decoration: underline; }
/* Emp #, Terminal, Truck and Driver stay in view when the table is scrolled sideways; lockCols() below measures where columns 2 to 4 start */
#drTable th:nth-child(-n+4), #drTable td:nth-child(-n+4) { position: sticky; left: 0; z-index: 2; } #drTable td:nth-child(-n+4) { background: inherit; }
#drTable th:nth-child(2), #drTable td:nth-child(2) { left: var(--l2, 0); } #drTable th:nth-child(3), #drTable td:nth-child(3) { left: var(--l3, 0); } #drTable th:nth-child(4), #drTable td:nth-child(4) { left: var(--l4, 0); box-shadow: 1px 0 0 #b9c7da; }
#drTable thead th:nth-child(-n+4) { z-index: 5; }
#drTable th.sorted::after { content: " \25BC"; font-size: 10px; color: #000; }
#drTable th.sorted.asc::after { content: " \25B2"; }
#drTable input, #drTable select { font-size: 11px; padding: 3px 1px; width: 100%; min-width: 0; box-sizing: border-box; }
#drTable td input, #drTable td select { padding-left: 3px !important; padding-right: 3px !important; font-size: 11px !important; }
#drTable td select { padding-right: 13px !important; background-position: right 3px center !important; background-size: 9px !important; }
#drTable td input[type=date] { padding-left: 1px !important; padding-right: 0 !important; letter-spacing: -.2px; }
#drTable td.p-al { white-space: normal; } #drTable .a-chip { display: inline-block; font-size: 10px; padding: 0 5px; margin: 0 3px 2px 0; border-radius: 8px; background: #e6edf6; color: #1f2937; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: top; } #drTable .a-chip .a-x { color: #a3231d; text-decoration: none; font-weight: 700; margin-left: 3px; } #drTable .dim { color: #6b7686; font-size: 10px; }
#drTable input[type=date]::-webkit-calendar-picker-indicator { display: none; }
#drTable td.ro { font-size: 11px; white-space: nowrap; }
#drTable th, #drTable td, #drTable input, #drTable select { text-align: center; text-align-last: center; }
#drTable th, #drTable td { vertical-align: middle; }
#drTable tr.dr-term input, #drTable tr.dr-term select { color: #7a8594; }
.dr-filter { max-width: 150px; }
.fp-toolbar { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin: 0 0 8px; flex: none; }




</style>
<div class="stat-bar" id="lxStats"></div>
<div class="fx-card lx-card">
<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>
<?php if (!empty($payErr)): ?><p class="empty"><?= h($payErr) ?></p><?php endif; ?>

<div class="lx-scroll">
<?php if (!empty($tmwErr)): ?><div style="background:#fdecea;color:#b23a2e;padding:6px 10px;font-size:12px">Last TMW move could not be loaded: <?= h($tmwErr) ?></div><?php endif; ?>
<table class="report-table fp-table" id="drTable">
<colgroup><col style="width:2.37%"><col style="width:3.65%"><col style="width:2.53%"><col style="width:5.48%"><col style="width:2.33%"><col style="width:2.33%"><col style="width:3.45%"><col style="width:3.25%"><col style="width:2.64%"><col style="width:3.25%"><col style="width:5.17%"><col style="width:6.71%"><col style="width:4.46%"><col style="width:1.83%"><col style="width:4.46%"><col style="width:4.46%"><col style="width:4.46%"><col style="width:4.46%"><col style="width:4.4%"><col style="width:1.93%"><col style="width:4.6%"><col style="width:4.26%"><col style="width:3.45%"><col style="width:3.04%"><col style="width:2.84%"><col style="width:6.29%"><col style="width:3.65%"><col style="width:2.6%"><col style="width:6.92%"><col style="width:2.2%"></colgroup>
<thead><tr>
    <th>Emp #</th><th>Terminal</th><th>Truck</th><th>Driver</th><th>ID</th><th>USA</th><th>BID</th><th>Works</th><th>Drives</th><th>Type</th>
    <th>Phone</th><th>Email</th><th>Birthdate</th><th>Age</th><th>Hire Date</th><th title="Hire date for vacation and the company pension: for a driver who moved from another division and keeps the earlier date. Leave blank to use Hire Date">Vac. Hire</th><th>Seniority</th><th>Last Day</th><th title="Why the driver left (feeds the Recruiting page): Terminated, Resigned, Retired or Other">Left because</th><th>Years</th><th title="Latest completed stop on a TMW order for this driver (last 3 years)">Last TMW move</th><th>Comments</th><th>Notices</th><th title="PeopleNet driver ID (the ID the driver signs in to the ELD with)">PNet ID</th><th title="Which payroll workbook pays this driver (DRI or WEST)">Pay book</th><th title="The driver's name exactly as on that payroll workbook">Pay name</th><th title="TKEAST or TKWEST = company driver on Company Driver Pay; BROKERS = independent contractor">Dept</th><th title="Lead hand: paid $1.00 an hour over the union contract rate (used by the contract check on Payroll > Driver Pay)">Lead</th><th title="Other spellings of this driver's name on the payroll workbooks">Other pay names</th><th></th>
</tr></thead>
<tbody id="drBody">
<?php foreach ($rows as $r):
    $term = $r['Emp_Status'] !== 'Active';
    $tv = trim((string)$r['Terminal']); $tf = false; ?>
<tr data-emp="<?= h($r['Emp']) ?>" data-payemp="<?= h($r['PayEmp']) ?>" data-saved="1" class="<?= $term ? 'dr-term' : '' ?>" <?= $term ? 'hidden' : '' ?>>
    <td><input class="f-emp" maxlength="10" value="<?= h($r['Emp']) ?>" readonly></td>
    <td><select class="f-terminal"><option value="">&mdash;</option>
        <?php foreach ($domList as $d): $sel = strcasecmp($tv, $d) === 0; if ($sel) $tf = true; ?><option value="<?= h($d) ?>" <?= $sel ? 'selected' : '' ?>><?= h($d) ?></option><?php endforeach; ?>
        <?php if ($tv !== '' && !$tf): ?><option value="<?= h($tv) ?>" selected><?= h($tv) ?></option><?php endif; ?></select></td>
    <td><input class="f-truck" maxlength="10" value="<?= h((string)$r['Truck']) ?>"></td>
    <td><input class="f-driver" maxlength="100" value="<?= h((string)$r['Driver']) ?>"></td>
    <td><?= dr_select('f-id', $LISTS['id'], (string)$r['ID']) ?></td>
    <td><?= dr_select('f-usa', $LISTS['usa'], (string)$r['USA']) ?></td>
    <td><?= dr_select('f-bid', $LISTS['bid'], (string)$r['BID']) ?></td>
    <td><?= dr_select('f-works', $LISTS['works'], (string)$r['Works']) ?></td>
    <td class="ro"><?= h((string)$r['TruckType']) ?></td>
    <td><?= dr_select('f-type', $LISTS['type'], (string)$r['DType']) ?></td>
    <td><input class="f-phone" maxlength="30" value="<?= h((string)$r['Phone']) ?>"></td>
    <td><input class="f-email" maxlength="150" value="<?= h((string)$r['Email']) ?>"></td>
    <td><input type="date" class="f-birthdate" value="<?= h((string)$r['Birthdate']) ?>"></td>
    <td class="ro age"><?= h((string)$r['Age']) ?></td>
    <td><input type="date" class="f-hiredate" value="<?= h((string)$r['HireDate']) ?>"></td>
    <td><input type="date" class="f-vachire" value="<?= h($vacOf[trim((string)$r['Emp'])] ?? '') ?>"<?= $vacOk ? '' : ' disabled title="Run sql/295 to turn this on"' ?>></td>
    <td><input type="date" class="f-seniority" value="<?= h((string)$r['Seniority']) ?>"></td>
    <td><input type="date" class="f-lastday" value="<?= h((string)$r['LastDay']) ?>"></td>
    <td><?= dr_select('f-leavereason', $LEAVE, (string)($leaveOf[trim((string)$r['Emp'])] ?? '')) ?></td>
    <td class="ro yrs"><?= h((string)$r['Years']) ?></td>
    <?php $mv = $tmwMove[strtoupper(trim((string)$r['PNet']))] ?? ''; ?><td class="ro mv" style="font-size:11px"><?= $mv !== '' ? h($mv) : '<span style="color:#9aa">&mdash;</span>' ?></td>
    <td><input class="f-comments" maxlength="1000" value="<?= h((string)$r['Comments']) ?>"></td>
    <td><input class="f-notices" maxlength="1000" value="<?= h((string)$r['Notices']) ?>"></td>
    <td><input class="f-pnet" maxlength="10" value="<?= h((string)$r['PNet']) ?>"></td>
    <td><select class="p-wb"<?= $r['HasPay'] ? '' : ' title="No Paymate employee is linked to this driver yet"' ?>><option value="">&mdash;</option><option<?= $r['PayWb'] === 'DRI' ? ' selected' : '' ?>>DRI</option><option<?= $r['PayWb'] === 'WEST' ? ' selected' : '' ?>>WEST</option></select></td>
    <td><input class="p-wn" list="wnList" maxlength="100" value="<?= h($r['PayName']) ?>"></td>
    <?php $dOpts = ['TKEAST', 'TKWEST', 'BROKERS']; if ($r['PayDept'] !== '' && !in_array($r['PayDept'], $dOpts, true)) $dOpts[] = $r['PayDept']; ?>
    <td><select class="p-dept"<?= $r['HasPay'] ? '' : ' disabled title="No Paymate employee is linked to this driver yet"' ?>><?php foreach ($dOpts as $dv): ?><option<?= $dv === $r['PayDept'] ? ' selected' : '' ?>><?= h($dv) ?></option><?php endforeach; ?></select></td>
    <td><select class="f-leadhand"<?= $leadOk ? '' : ' disabled title="Run sql/287 to turn this on"' ?>><option value="">&mdash;</option><option<?= isset($leadOf[trim((string)$r['Emp'])]) ? ' selected' : '' ?>>Yes</option></select></td>
    <td class="p-al" data-alias="<?= h(json_encode($r['Aliases'], JSON_UNESCAPED_UNICODE)) ?>"><span class="a-list"></span><?php if ($r['HasPay'] && empty($aliasErr)): ?><input class="a-new" list="wnList" maxlength="100" placeholder="add a spelling"><?php elseif (!empty($aliasErr)): ?><span class="dim"><?= h($aliasErr) ?></span><?php endif; ?></td>
    <td class="ctr"><button type="button" class="dr-del" title="Delete this driver" style="border:0;background:none;color:#b23a2e;cursor:pointer;font-size:15px;line-height:1">&#10005;</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<datalist id="wnList"></datalist>
</div>
</div>

<script>
(function () {
  "use strict";
  var LISTS = <?= json_encode($LISTS) ?>;
  var DOM = <?= json_encode($domList) ?>, LEAVE = <?= json_encode($LEAVE) ?>;
  var SAVE = <?= json_encode(BASE_URL . '/lists/driver-assets/save.php') ?>;
  var tbody = document.getElementById("drBody");
  var search = document.getElementById("drSearch");
  var FIELDS = ["terminal","truck","driver","id","usa","bid","works","type","leadhand","phone","email","birthdate","hiredate","vachire","seniority","lastday","leavereason","comments","notices","pnet"];

  function q(tr, k) { return tr.querySelector(".f-" + k); }

  // ---- filters: Status (default Active), Terminal, Works, Type, BID, Drives, ID, USA + the search box
  var FILTERS = [
    { key: "status",   label: "Status",   get: function (tr) { return tr.classList.contains("dr-term") ? "Terminated" : "Active"; }, fixed: ["Active", "Terminated"], all: "All drivers", def: "Active" },
    { key: "terminal", label: "Terminal", get: function (tr) { return q(tr, "terminal").value; }, fixed: DOM, all: "All terminals" },
    { key: "works",    label: "Works",    get: function (tr) { return q(tr, "works").value; }, fixed: LISTS.works, all: "All Works" },
    { key: "type",     label: "Type",     get: function (tr) { return q(tr, "type").value; }, fixed: LISTS.type, all: "All types" },
    { key: "leadhand", label: "Lead hand", get: function (tr) { return q(tr, "leadhand").value; }, fixed: ["Yes"], all: "All drivers (lead hand)" },
    { key: "paylink",  label: "Pay link", get: function (tr) { var w = tr.querySelector(".p-wb"), n = tr.querySelector(".p-wn"); if (w && w.value !== "" && n.value.trim() !== "") return "Linked"; var ty = q(tr, "type").value; return ty === "" || ty === "Company" ? "Not linked" : "Not needed"; /* brokers (IC), their employees and driver services are not on the DRI / WEST workbooks */ }, fixed: ["Linked", "Not linked", "Not needed"], all: "All pay links" },
    { key: "hireyr",   label: "Year of hire", get: function (tr) { return (q(tr, "hiredate").value || "").slice(0, 4); }, fixed: [], all: "Hired", desc: true },
    { key: "lastyr",   label: "Year of last day", get: function (tr) { return (q(tr, "lastday").value || "").slice(0, 4); }, fixed: [], all: "Last Day", desc: true }
  ];
  var filterVals = {};
  function buildFilters() {
    var hostOf = { status: "drF-status", terminal: "drF-who", works: "drF-who", type: "drF-hid", leadhand: "drF-hid", paylink: "drF-hid", hireyr: "drF-hid", lastyr: "drF-hid" };
    FILTERS.forEach(function (f) {
      var host = document.getElementById(hostOf[f.key] || "drF-flags");
      var seen = {}, opts = [];
      function add(v) { var k = String(v).toLowerCase(); if (v !== "" && !seen[k]) { seen[k] = 1; opts.push(v); } }
      f.fixed.forEach(add);
      if (f.key !== "status") tbody.querySelectorAll("tr").forEach(function (tr) { add(f.get(tr)); });
      if (f.key !== "status") opts.sort(function (a, b) { return (f.desc ? -1 : 1) * a.localeCompare(b, undefined, { sensitivity: "base" }); });
      var sel = document.createElement("select");
      sel.className = "dr-filter"; sel.id = "drf-" + f.key; sel.title = f.label;
      var h = '<option value="">' + f.all + '</option>';
      if (f.key !== "status") h += '<option value="__blank__">(blank)</option>';
      sel.innerHTML = h + opts.map(function (o) { return '<option value="' + o.replace(/"/g, "&quot;") + '">' + o + '</option>'; }).join("");
      filterVals[f.key] = f.def || "";
      sel.value = filterVals[f.key];
      sel.addEventListener("change", function () { filterVals[f.key] = sel.value; applyFilter(); });
      host.appendChild(sel);
    });
  }
  function applyFilter() {
    var s = search.value.trim().toLowerCase(), shown = 0, total = 0;
    tbody.querySelectorAll("tr").forEach(function (tr) {
      if (tr.getAttribute("data-saved") === "0") { tr.hidden = false; return; }
      total++;
      var hide = false;
      FILTERS.forEach(function (f) {
        var want = filterVals[f.key];
        if (hide || !want) return;
        var have = f.get(tr);
        if (want === "__blank__") { if (have !== "") hide = true; }
        else if (String(have).toLowerCase() !== want.toLowerCase()) hide = true;
      });
      if (!hide && s) {
        var hay = ["emp","truck","driver","phone","email","terminal"].map(function (k) { return q(tr, k).value; }).concat([(tr.querySelector(".p-wn") || {}).value || ""]).join(" ").toLowerCase();
        hide = hay.indexOf(s) < 0;
      }
      tr.hidden = hide;
      if (!hide) shown++;
    });
    document.getElementById("drCount").textContent = "Showing " + shown + " of " + total;
    renderStats();
  }
  // Summary bar: counts for the rows shown; each tile is a quick filter (a click resets the filters, then sets the one the tile stands for; the lit tile clears it)
  var TILE_TYPES = ["Company", "IC", "IC Employee", "Driver Service"];
  function fdef(key) { return FILTERS.filter(function (f) { return f.key === key; })[0]; }
  function setCount(key) { return FILTERS.filter(function (f) { return f.key !== "status" && filterVals[f.key]; }).map(function (f) { return f.key; }); }
  function tileLit(k) {
    var o = setCount(), st = filterVals.status;
    if (k === "Active") return st === "Active" && !o.length;
    if (k === "Terminated") return st === "Terminated" && !o.length;
    if (k === "Pay not linked") return st === "Active" && o.length === 1 && o[0] === "paylink" && filterVals.paylink === "Not linked";
    if (k === "Lead hands") return st === "Active" && o.length === 1 && o[0] === "leadhand";
    return TILE_TYPES.indexOf(k) >= 0 && st === "Active" && o.length === 1 && o[0] === "type" && filterVals.type === k;
  }
  function renderStats() {
    var bar = document.getElementById("lxStats"); if (!bar) return;
    var act = 0, term = 0, sh = [];
    tbody.querySelectorAll("tr").forEach(function (tr) { if (tr.getAttribute("data-saved") === "0") return; if (tr.classList.contains("dr-term")) term++; else act++; if (!tr.hidden) sh.push(tr); });
    var tiles = [["Showing", sh.length], ["Active", act], ["Terminated", term]];
    TILE_TYPES.forEach(function (t) { tiles.push([t, sh.filter(function (tr) { return q(tr, "type").value === t; }).length]); });
    tiles.push(["Lead hands", sh.filter(function (tr) { return q(tr, "leadhand").value === "Yes"; }).length]);
    var pl = fdef("paylink"); tiles.push(["Pay not linked", sh.filter(function (tr) { return pl.get(tr) === "Not linked"; }).length]);
    bar.innerHTML = tiles.map(function (t) { return '<div class="stat' + (tileLit(t[0]) ? " on" : "") + '" data-t="' + t[0] + '" title="' + (t[0] === "Pay not linked" ? "Company drivers (or no Type yet) without a Pay book and Pay name. Click to filter" : "Click to filter") + '"><div class="k">' + t[0] + '</div><div class="v">' + Number(t[1]).toLocaleString() + "</div></div>"; }).join("");
  }
  document.getElementById("lxStats").addEventListener("click", function (e) {
    var t = e.target.closest(".stat"); if (!t) return;
    var k = t.getAttribute("data-t"), was = t.classList.contains("on");
    search.value = "";
    FILTERS.forEach(function (f) { filterVals[f.key] = f.def || ""; document.getElementById("drf-" + f.key).value = filterVals[f.key]; });
    function put(key, v) { filterVals[key] = v; document.getElementById("drf-" + key).value = v; }
    if (!was) { if (k === "Terminated") put("status", "Terminated"); else if (k === "Lead hands") put("leadhand", "Yes"); else if (k === "Pay not linked") put("paylink", "Not linked"); else if (TILE_TYPES.indexOf(k) >= 0) put("type", k); }
    applyFilter();
  });
  document.addEventListener("click", function (e) {   // Pay info buttons: fold the pay columns in or out for the whole table
    var b = e.target.closest && e.target.closest(".pay-tgl"); if (!b) return;
    e.stopPropagation(); e.preventDefault();
    var t = document.getElementById("drTable"); var open = t.classList.toggle("pay-open"); var mb = document.getElementById("payMatchBtn"); if (mb) mb.style.display = open ? "" : "none";
    Array.prototype.forEach.call(t.querySelectorAll(".pay-tgl"), function (x) { x.innerHTML = open ? "Pay info &#9666;" : "Pay info &#9656;"; });
    fitCols();
  }, true);
  // the column widths are percentages; with the pay columns folded away, scale the visible ones back up to 100% so the space is used
  function fitCols() {
    var t = document.getElementById("drTable"), open = t.classList.contains("pay-open");
    var cols = t.querySelectorAll("colgroup col"), sum = 0, i, w;
    for (i = 0; i < cols.length; i++) { if (!cols[i].dataset.w) cols[i].dataset.w = parseFloat(cols[i].style.width) || 0; if (open || i < 23 || i > 28) sum += +cols[i].dataset.w; }
    for (i = 0; i < cols.length; i++) { w = +cols[i].dataset.w; cols[i].style.width = (open ? w : w * 100 / sum) + "%"; }
    lockCols();
  }
  function lockCols() {   // left edge of the locked columns 2 to 4 (the widths change with the window and with Pay info)
    var t = document.getElementById("drTable"), th = t.querySelectorAll("thead th"), x = 0, i;
    for (i = 0; i < 3; i++) { x += th[i].getBoundingClientRect().width; t.style.setProperty("--l" + (i + 2), Math.floor(x) + "px"); }
  }
  fitCols();
  if (window.ResizeObserver) new ResizeObserver(lockCols).observe(document.getElementById("drTable")); else window.addEventListener("resize", lockCols);
  document.getElementById("drClear").addEventListener("click", function () {
    search.value = "";
    FILTERS.forEach(function (f) { filterVals[f.key] = f.def || ""; document.getElementById("drf-" + f.key).value = filterVals[f.key]; });
    applyFilter();
  });

  function updateTermState(tr) {
    var ld = q(tr, "lastday").value;
    var today = new Date().toISOString().slice(0, 10);
    tr.classList.toggle("dr-term", ld !== "" && ld <= today);
    // Age and Years are worked out by the database view; keep them current here after an edit without a reload
    var bd = q(tr, "birthdate").value, hd = q(tr, "hiredate").value, ageTd = tr.querySelector("td.age"), yrTd = tr.querySelector("td.yrs");
    if (ageTd) {
      if (bd === "") ageTd.textContent = "";
      else { var b = new Date(bd + "T00:00:00"), n = new Date(), a = n.getFullYear() - b.getFullYear(); if (n.getMonth() < b.getMonth() || (n.getMonth() === b.getMonth() && n.getDate() < b.getDate())) a--; ageTd.textContent = a; }
    }
    if (yrTd) {
      if (hd === "") yrTd.textContent = "";
      else { var h0 = new Date(hd + "T00:00:00"), e0 = ld !== "" ? new Date(ld + "T00:00:00") : new Date(); yrTd.textContent = (Math.round((e0 - h0) / 86400000 / 365.25 * 10) / 10).toFixed(1); }
    }
    applyFilter();
  }

  function save(tr) {
    var emp = q(tr, "emp").value.trim();
    if (emp === "") return;
    if (q(tr, "driver").value.trim() === "") { tr.classList.add("fp-row-invalid"); return; }
    tr.classList.remove("fp-row-invalid");
    // A date box reports a complete date while the year is still being typed (year 0002, 0020, 0202 ...). Wait until it is a real year.
    var dateBad = false;
    tr.querySelectorAll("input[type=date]").forEach(function (d) { if (d.value !== "" && (d.value.slice(0, 4) < "1900" || d.value.slice(0, 4) > "2100")) dateBad = true; });
    if (dateBad) return;
    var body = new URLSearchParams({ emp: emp, originalEmp: tr.getAttribute("data-saved") === "1" ? tr.getAttribute("data-emp") : "" });
    FIELDS.forEach(function (k) { body.set(k, q(tr, k).value); });
    var inputs = tr.querySelectorAll("input, select");
    inputs.forEach(function (i) { i.classList.remove("saved", "save-error"); });
    fetch(SAVE, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, b: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.b || !r.b.success) throw new Error((r.b && r.b.error) || "save failed");
        tr.setAttribute("data-emp", emp);
        tr.setAttribute("data-saved", "1");
        q(tr, "emp").readOnly = true;
        updateTermState(tr);
        inputs.forEach(function (i) { i.classList.add("saved"); setTimeout(function () { i.classList.remove("saved"); }, 900); });
      })
      .catch(function (err) {
        inputs.forEach(function (i) { i.classList.add("save-error"); });
        window.alert("Couldn't save that row — " + err.message);
      });
  }

  tbody.addEventListener("click", function (e) {
    var b = e.target.closest(".dr-del");
    if (!b) return;
    var tr = b.closest("tr"), emp = q(tr, "emp").value.trim();
    if (tr.getAttribute("data-saved") !== "1") { tr.remove(); return; }
    if (!window.confirm("Delete driver " + emp + " " + q(tr, "driver").value + " from Driver Assets?\n\nThis removes the row for good. To keep the history, set a Last Day instead.")) return;
    fetch(SAVE, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: new URLSearchParams({ action: "delete", emp: tr.getAttribute("data-emp") }).toString() })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, b: j }; }); })
      .then(function (r) { if (!r.ok || !r.b || !r.b.success) throw new Error((r.b && r.b.error) || "delete failed"); tr.remove(); })
      .catch(function (err) { window.alert("Couldn't delete that driver — " + err.message); });
  });

  // Pay book / Pay name save to the Paymate link (pay-save.php), separately from the driver row
  var PAYSAVE = <?= json_encode(BASE_URL . '/lists/driver-assets/pay-save.php') ?>;
  function savePay(tr) {
    var w = tr.querySelector(".p-wb"), n = tr.querySelector(".p-wn"); if (!w) return;
    var wb = w.value, nm = n.value.trim();
    if ((wb === "") !== (nm === "")) { tr.classList.add("fp-row-invalid"); return; }
    tr.classList.remove("fp-row-invalid");
    if (tr.getAttribute("data-paywb") === wb && tr.getAttribute("data-paywn") === nm) return;
    fetch(PAYSAVE, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: new URLSearchParams({ emp: tr.getAttribute("data-payemp") || tr.getAttribute("data-emp"), pnet: (tr.querySelector(".f-pnet") || {}).value || "", workbook: wb, name: nm }).toString() })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, b: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.b || !r.b.success) throw new Error((r.b && r.b.error) || "save failed");
        tr.setAttribute("data-paywb", wb); tr.setAttribute("data-paywn", nm);
        [w, n].forEach(function (i) { i.classList.add("saved"); setTimeout(function () { i.classList.remove("saved"); }, 900); });
        applyFilter();
      })
      .catch(function (err) { [w, n].forEach(function (i) { i.classList.add("save-error"); }); window.alert("Couldn't save the pay link \u2014 " + err.message); });
  }
  Array.prototype.forEach.call(tbody.querySelectorAll("tr[data-emp]"), function (tr) { var w = tr.querySelector(".p-wb"), n = tr.querySelector(".p-wn"); if (w) { tr.setAttribute("data-paywb", w.value); tr.setAttribute("data-paywn", n.value.trim()); } });
  // Dept (company driver or independent contractor) and other pay-name spellings save to the Paymate link, separately from the driver row
  var DEPTSAVE = <?= json_encode(BASE_URL . '/lists/driver-assets/dept-save.php') ?>, ALIASSAVE = <?= json_encode(BASE_URL . '/lists/driver-assets/alias-save.php') ?>;
  function post(url, o) {
    return fetch(url, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: new URLSearchParams(o).toString() })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok || !j || !j.success) throw new Error((j && j.error) || "save failed"); return j; }); });
  }
  var DEPT_SAVED = {};
  function saveDept(tr) {
    var s = tr.querySelector(".p-dept"); if (!s || s.disabled) return;
    post(DEPTSAVE, { emp: tr.getAttribute("data-payemp"), dept: s.value })
      .then(function () { s.classList.add("saved"); setTimeout(function () { s.classList.remove("saved"); }, 900); })
      .catch(function (err) { s.classList.add("save-error"); window.alert("Couldn't save the department \u2014 " + err.message); });
  }
  function aliasList(tr) { var td = tr.querySelector(".p-al"); try { return JSON.parse(td.getAttribute("data-alias") || "[]"); } catch (e) { return []; } }
  function aliasDraw(tr) {
    var td = tr.querySelector(".p-al"), box = td && td.querySelector(".a-list"); if (!box) return;
    box.innerHTML = "";
    aliasList(tr).forEach(function (a) {
      var c = document.createElement("span"); c.className = "a-chip"; c.title = a.wb + " " + a.n + (a.how ? " (" + a.how + ")" : ""); c.textContent = a.n;
      if (a.how === "Manual") { var x = document.createElement("a"); x.href = "#"; x.className = "a-x"; x.textContent = "\u00d7"; x.title = "Remove this spelling"; x.addEventListener("click", function (ev) { ev.preventDefault(); removeAlias(tr, a); }); c.appendChild(x); }
      box.appendChild(c);
    });
  }
  function addAlias(tr) {
    var inp = tr.querySelector(".a-new"); if (!inp) return; var nm = inp.value.trim(); if (nm === "") return;
    var wb = (tr.querySelector(".p-wb") || {}).value || "";
    if (wb === "") { window.alert("Set this driver's Pay book (DRI or WEST) first."); inp.value = ""; return; }
    post(ALIASSAVE, { action: "add", emp: tr.getAttribute("data-payemp"), workbook: wb, name: nm })
      .then(function () { var l = aliasList(tr); l.push({ wb: wb, n: nm, how: "Manual" }); tr.querySelector(".p-al").setAttribute("data-alias", JSON.stringify(l)); inp.value = ""; aliasDraw(tr); })
      .catch(function (err) { window.alert("Couldn't add that spelling \u2014 " + err.message); });
  }
  function removeAlias(tr, a) {
    if (!window.confirm("Remove this spelling?\n\n" + a.wb + "  " + a.n + "\n\nPay sheets using it will stop matching this driver.")) return;
    post(ALIASSAVE, { action: "remove", emp: tr.getAttribute("data-payemp"), workbook: a.wb, name: a.n })
      .then(function () { var l = aliasList(tr).filter(function (x) { return !(x.wb === a.wb && x.n === a.n); }); tr.querySelector(".p-al").setAttribute("data-alias", JSON.stringify(l)); aliasDraw(tr); })
      .catch(function (err) { window.alert("Couldn't remove it \u2014 " + err.message); });
  }
  Array.prototype.forEach.call(tbody.querySelectorAll("tr[data-emp]"), aliasDraw);
  tbody.addEventListener("keydown", function (e) { if (e.key === "Enter" && e.target.classList.contains("a-new")) { e.preventDefault(); addAlias(e.target.closest("tr")); } });
  // suggestions: workbook names no employee is linked to yet
  var WNAMES = <?= json_encode($unlinkedNames ?? [], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>, WALL = <?= json_encode($allNames ?? [], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  (function () { var un = {}, h = ""; WNAMES.forEach(function (n) { un[n] = 1; h += '<option value="' + String(n).replace(/"/g, "&quot;") + '"></option>'; });
    WALL.forEach(function (n) { if (!un[n]) h += '<option value="' + String(n).replace(/"/g, "&quot;") + '" label="' + String(n).replace(/"/g, "&quot;") + ' (already linked)"></option>'; });
    document.getElementById("wnList").innerHTML = h; })();

  // Match pay names: for drivers with a Paymate record but no Pay book / Pay name, fill from the imported payroll names nobody is linked to.
  // Clear matches only: every word of the driver's last name is in the pay name, the first name (or a nickname) matches, and exactly one name qualifies. Anything else is left for you.
  var WPAIRS = <?= json_encode($unlinkedPairs ?? [], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  function nameWords(x) { return String(x || "").toUpperCase().split(/[^A-Z0-9]+/).filter(Boolean); }
  function firstOk(a, b) { return a === b || (a.length >= 3 && b.indexOf(a) === 0) || (b.length >= 3 && a.indexOf(b) === 0); }
  document.getElementById("payMatchBtn").addEventListener("click", function () {
    var rows = Array.prototype.filter.call(tbody.querySelectorAll("tr[data-emp]"), function (tr) { var w = tr.querySelector(".p-wb"), n = tr.querySelector(".p-wn"); return w && w.value === "" && n.value.trim() === "" && !tr.classList.contains("dr-term"); });
    var used = {}, todo = [], skipped = 0;
    rows.forEach(function (tr) {
      var p = String(q(tr, "driver").value || "").split(","), lw = nameWords(p[0]), fw = nameWords(p[1] || ""); if (!lw.length || !fw.length) { skipped++; return; }
      var hits = WPAIRS.filter(function (pr) {
        if (pr[0] !== "DRI" && pr[0] !== "WEST") return false;
        var w = nameWords(pr[1]); if (lw.some(function (x) { return w.indexOf(x) < 0; })) return false;
        var rest = w.filter(function (x) { return lw.indexOf(x) < 0; });
        return fw.some(function (f) { return rest.some(function (x) { return firstOk(f, x); }); });
      });
      if (hits.length === 1 && !used[hits[0][0] + "|" + hits[0][1]]) { used[hits[0][0] + "|" + hits[0][1]] = 1; todo.push([tr, hits[0]]); } else skipped++;
    });
    if (!todo.length) { window.alert("No clear matches found. " + skipped + " driver(s) without a pay link were left for you."); return; }
    if (!window.confirm("Fill the pay link for " + todo.length + " driver(s)?\n\n" + todo.slice(0, 12).map(function (x) { return q(x[0], "driver").value + "  ->  " + x[1][0] + " / " + x[1][1]; }).join("\n") + (todo.length > 12 ? "\n...and " + (todo.length - 12) + " more" : "") + "\n\n" + skipped + " other driver(s) are left for you.")) return;
    todo.forEach(function (x) { var w = x[0].querySelector(".p-wb"), n = x[0].querySelector(".p-wn"); w.value = x[1][0]; n.value = x[1][1]; savePay(x[0]); });
  });
  tbody.addEventListener("blur", function (e) { if (e.target.classList.contains("a-new")) { addAlias(e.target.closest("tr")); return; } if (e.target.classList.contains("p-wn")) { savePay(e.target.closest("tr")); return; } if (e.target.matches("input")) save(e.target.closest("tr")); }, true);
  tbody.addEventListener("change", function (e) {
    var t = e.target, tr = t.closest("tr");
    if (t.classList.contains("f-lastday") && t.value !== "") {
      // Last Day filled in -> Works becomes NLE
      var w = q(tr, "works");
      if (!Array.prototype.some.call(w.options, function (o) { return o.value === "NLE"; })) w.add(new Option("NLE", "NLE"));
      w.value = "NLE";
    }
    if (t.classList.contains("p-wb")) { savePay(tr); return; }
    if (t.classList.contains("p-dept")) { saveDept(tr); return; }
    if (t.classList.contains("a-new")) { return; }
    if (t.matches("select, input[type=date]")) save(tr);
  });

  document.getElementById("addRowBtn").addEventListener("click", function () {
    var tr = document.createElement("tr");
    tr.setAttribute("data-saved", "0");
    var opts = '<option value="">—</option>' + DOM.map(function (d) { return '<option value="' + d + '">' + d + '</option>'; }).join("");
    function sel(k, list) { return '<td><select class="f-' + k + '"><option value="">\u2014</option>' + list.map(function (d) { return '<option value="' + d + '">' + d + '</option>'; }).join("") + '</select></td>'; }
    function inp(k, w, extra) { return '<td><input class="f-' + k + '" ' + (extra || "") + '></td>'; }
    tr.innerHTML =
      inp("emp", 70, 'maxlength="10" placeholder="Emp #"') +
      '<td><select class="f-terminal">' + opts + '</select></td>' +
      inp("truck", 70, 'maxlength="10"') + inp("driver", 170, 'maxlength="100" placeholder="Last, First"') +
      sel("id", LISTS.id) + sel("usa", LISTS.usa) + sel("bid", LISTS.bid) +
      sel("works", LISTS.works) + '<td class="ro"></td>' + sel("type", LISTS.type) +
      inp("phone", 100, 'maxlength="30"') + inp("email", 150, 'maxlength="150"') +
      '<td><input type="date" class="f-birthdate"></td><td class="ro age"></td>' +
      '<td><input type="date" class="f-hiredate"></td><td><input type="date" class="f-vachire"></td><td><input type="date" class="f-seniority"></td><td><input type="date" class="f-lastday"></td>' + sel("leavereason", LEAVE) + '<td class="ro yrs"></td><td class="ro mv"></td>' +
      inp("comments", 220, 'maxlength="1000"') + inp("notices", 220, 'maxlength="1000"') + inp("pnet", 70, 'maxlength="10"') + '<td class="ro"></td><td class="ro"></td><td class="ro"></td>' + sel("leadhand", ["Yes"]) + '<td class="ro"></td>' +
      '<td class="ctr"><button type="button" class="dr-del" title="Remove this new row" style="border:0;background:none;color:#b23a2e;cursor:pointer;font-size:15px;line-height:1">&#10005;</button></td>' +
      '';
    tbody.insertBefore(tr, tbody.firstChild);
    q(tr, "emp").focus();
  });

  search.addEventListener("input", applyFilter);

  // click a heading to sort (again to reverse); blanks last
  var sc = -1, sd = 1;
  document.querySelector("#drTable thead").addEventListener("click", function (e) {
    var th = e.target.closest("th");
    if (!th || false) return;
    var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
    if (sc === idx) sd = -sd; else { sc = idx; sd = 1; }
    Array.prototype.forEach.call(th.parentNode.children, function (h) { h.classList.remove("sorted", "asc"); });
    th.classList.add("sorted"); if (sd > 0) th.classList.add("asc");
    function val(tr) { var td = tr.children[idx]; var f = td.querySelector("input,select"); return (f ? f.value : td.textContent).trim(); }
    Array.prototype.slice.call(tbody.children).sort(function (a, b) {
      var x = val(a), y = val(b);
      if (x === "" && y === "") return 0; if (x === "") return 1; if (y === "") return -1;
      var nx = Number(x), ny = Number(y);
      return ((!isNaN(nx) && !isNaN(ny)) ? nx - ny : x.localeCompare(y, undefined, { numeric: true, sensitivity: "base" })) * sd;
    }).forEach(function (tr) { tbody.appendChild(tr); });
  });

  buildFilters();
  applyFilter();
})();
</script>
<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
