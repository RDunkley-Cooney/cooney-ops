<?php
$pageTitle = 'Vehicle Assets';
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-vehicles');
$pdo = get_pdo(); // report_ro -- this page only READS through here; writes go through
                   // save.php's separate fuel_editor connection, same split as
                   // fuel/pricing/index.php and save.php (this page used to live under Fuel Reporting).

// Domicile is a newer column (sql/67); the page still works, without that column, until it has been added.
// The domiciles you can pick (alphabetical). Add a city here (and in save.php) to extend the list.
$domList = ['Belleville', 'Brantford', 'Kingston', 'Montreal', 'Napanee', 'Ottawa', 'Prescott', 'Toronto'];
$hasDom = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn();
// Fuel tank size in litres is a newer column (sql/229); the page works without it until it has been added.
$hasTank = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'FuelTankL')")->fetchColumn();
// Status (Active / Parked / Sold) is a newer column (sql/182); until it is added, Active shows as Active and everything else as Parked.
$hasStatus = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Status')")->fetchColumn();
// In-service and Terminated dates are newer columns (sql/248); the page works without them until they have been added.
$hasDates = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'TerminationDate')")->fetchColumn() && (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'InServiceDate')")->fetchColumn();
// [In Service] and [Retired] come from TMW (TMT when TMW has no in-service date), filled nightly; Retired NULL = still in service. Read-only here.
$hasTmwDates = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'In Service')")->fetchColumn() && (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Retired')")->fetchColumn();
$STATUSES = ['Active', 'Spare', 'Parked', 'Sold', 'Terminated'];   // Spare is still an Active truck (Active flag stays 1), it just has no driver of its own
$rows = $pdo->query("
    SELECT Number, Make, Model, Type, Year, EngineMake, EngineModel, " . ($hasTank ? 'FuelTankL' : 'CAST(NULL AS int) AS FuelTankL') . ", " . ($hasDates ? "CONVERT(varchar(10), InServiceDate, 120) AS InServiceDate, CONVERT(varchar(10), TerminationDate, 120) AS TerminationDate" : "CAST(NULL AS varchar(10)) AS InServiceDate, CAST(NULL AS varchar(10)) AS TerminationDate") . ", " . ($hasTmwDates ? "CONVERT(varchar(10), [In Service], 23) AS TmwIn, CONVERT(varchar(10), [Retired], 23) AS TmwRet" : "CAST(NULL AS varchar(10)) AS TmwIn, CAST(NULL AS varchar(10)) AS TmwRet") . ", Owned, " . ($hasDom ? 'Domicile' : 'CAST(NULL AS varchar(30)) AS Domicile') . ", Active,
           " . ($hasStatus ? "CASE WHEN Active = 1 THEN (CASE WHEN Status = 'Spare' THEN 'Spare' ELSE 'Active' END) WHEN Status IN ('Parked', 'Sold', 'Terminated') THEN Status ELSE 'Parked' END" : "CASE WHEN Active = 1 THEN 'Active' ELSE 'Parked' END") . " AS Status
    FROM dbo.VehicleAssetInfo
    ORDER BY Active DESC, Number ASC
")->fetchAll();

// A truck's domicile follows its driver's terminal (Lists > Drivers). Only a Spare truck's domicile is set by hand here.
$drvTerm = [];
try {
    $dtq = $pdo->query("SELECT UPPER(LTRIM(RTRIM(Truck))) AS T, LTRIM(RTRIM(Terminal)) AS Term, Works, [Hire Date] AS H FROM dbo.DriverAssetInfo WHERE ISNULL(LTRIM(RTRIM(Truck)), '') <> '' AND ISNULL(LTRIM(RTRIM(Terminal)), '') <> '' AND ([Last Day] IS NULL OR [Last Day] > CAST(GETDATE() AS date)) ORDER BY CASE WHEN Works = 'Part Time' THEN 1 ELSE 0 END, [Hire Date]");
    foreach ($dtq->fetchAll(PDO::FETCH_ASSOC) as $dt) if (!isset($drvTerm[$dt['T']])) $drvTerm[$dt['T']] = $dt['Term'];
} catch (Throwable $e) { $drvTerm = []; }
require_once __DIR__ . '/../../includes/tmw-last-move.php';
$tmwAll = tmw_last_moves($pdo); $tmwMove = $tmwAll['truck']; $tmwErr = $tmwAll['err'] . (!$tmwMove && !$tmwAll['err'] ? 'No completed stops matched.' : '');   // last completed TMW stop per truck
$drvNames = [];   // who is driving each truck (active drivers on Lists > Drivers, matched on the truck number)
try {
    foreach ($pdo->query("SELECT UPPER(LTRIM(RTRIM(Truck))) AS T, Driver, [Type] AS DT, Works FROM dbo.DriverAssetInfo WHERE ISNULL(LTRIM(RTRIM(Truck)), '') <> '' AND ([Last Day] IS NULL OR [Last Day] > CAST(GETDATE() AS date)) ORDER BY CASE WHEN Works = 'Part Time' THEN 1 ELSE 0 END, [Hire Date]")->fetchAll(PDO::FETCH_ASSOC) as $dn) $drvNames[$dn['T']][] = trim((string)$dn['Driver']) . (trim((string)$dn['Works']) === 'Part Time' ? ' (part time)' : '');
} catch (Throwable $e) { $drvNames = []; }
foreach ($rows as &$rw) { $k = strtoupper(trim((string)$rw['Number'])); if ($rw['Status'] !== 'Spare' && isset($drvTerm[$k])) $rw['Domicile'] = $drvTerm[$k]; }
unset($rw);

$activeCount = 0;
foreach ($rows as $r) { if ($r['Active']) { $activeCount++; } }
$parkedCount = 0; $soldCount = 0; $termCount = 0; $spareCount = 0;
foreach ($rows as $r) { if ($r['Status'] === 'Parked') $parkedCount++; elseif ($r['Status'] === 'Sold') $soldCount++; elseif ($r['Status'] === 'Terminated') $termCount++; elseif ($r['Status'] === 'Spare') $spareCount++; }

$makeOpts = []; $yearOpts = [];
foreach ($rows as $r) {
    $m = trim((string)$r['Make']); if ($m !== '' && !in_array(strtolower($m), array_map('strtolower', $makeOpts), true)) $makeOpts[] = $m;
    if ($r['Year'] !== null && $r['Year'] !== '') $yearOpts[(int)$r['Year']] = true;
}
sort($makeOpts, SORT_NATURAL | SORT_FLAG_CASE);
krsort($yearOpts);
$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Vehicle Assets';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('fuel-vehicles');
ob_start(); ?>
    <button type="button" id="addRowBtn" class="fp-primary">+ Add vehicle</button>
    <select id="fMake" data-lh-label="Make" title="Show only this make"><option value="">All makes</option><?php foreach ($makeOpts as $m): ?><option value="<?= h($m) ?>"><?= h($m) ?></option><?php endforeach; ?></select>
    <select id="fYear" data-lh-label="Year" title="Show only this year"><option value="">All years</option><?php foreach (array_keys($yearOpts) as $y): ?><option value="<?= h((string)$y) ?>"><?= h((string)$y) ?></option><?php endforeach; ?></select>
    <select id="fType" data-lh-label="Type" title="Show only this type"><option value="">All types</option><option value="daycab">Daycab</option><option value="bunk">Bunk</option><option value="__blank__">Not set</option></select>
    <select id="fOwned" data-lh-label="Owned" title="Show only this ownership"><option value="">All owners</option><option value="broker">Broker</option><option value="company">Company</option><option value="__blank__">Not set</option></select>
    <?php if ($hasDom): ?><select id="fDom" data-lh-label="Domicile" title="Show only this domicile"><option value="">All domiciles</option><?php foreach ($domList as $d): ?><option value="<?= h(strtolower($d)) ?>"><?= h($d) ?></option><?php endforeach; ?><option value="__blank__">Not set</option></select><?php endif; ?>
<?php $ctl = ob_get_clean();
lists_head('Vehicles', $ctl, '');
?>

<style>
#lxStats .stat { cursor: pointer; }
/* tighter cells so every column's full value is visible; the table scrolls sideways inside its box when it is wider than the window. */
#vaTable { min-width: 1700px; } #vaTable .va-tmwin, #vaTable .va-tmwret { white-space: nowrap; min-width: 96px; } #vaTable .va-indate, #vaTable .va-termdate { min-width: 130px; } #vaTable .va-indate input, #vaTable .va-termdate input { width: 100%; min-width: 124px; box-sizing: border-box; padding: 4px 2px; font-size: 12.5px; } #vaTable td.va-driver { white-space: normal; font-size: 12.5px; }
#vaTable .va-actions button { display: inline-block; width: auto; margin: 0 4px 0 0; }
#vaTable .va-status-cell { overflow: visible; text-overflow: clip; }
/* Number stays in view when the table is scrolled sideways (it is the only way to tell the rows apart) */
#vaTable th.va-number, #vaTable td.va-number { position: sticky; left: 0; background: #fff; box-shadow: 1px 0 0 #d5dce6; z-index: 2; }
#vaTable thead th.va-number { background: #e6edf6; z-index: 5; }
#fStatus { display: inline-flex; border: 1px solid var(--line); }
#fStatus button { border: 0; border-right: 1px solid var(--line); border-radius: 0; margin: 0; } #fStatus button:last-child { border-right: 0; }
#fStatus button.active { background: var(--accent); color: #fff; border-color: var(--accent); }



</style>
<div class="stat-bar" id="lxStats"></div>
<div class="fx-card lx-card">
<div class="va-seg" id="fStatus" style="display:none">
        <button type="button" data-s="active" class="active">Active</button>
        <button type="button" data-s="spare">Spare (<span id="spareCount"><?= h($spareCount) ?></span>)</button>
        <button type="button" data-s="parked">Parked (<span id="parkedCount"><?= h($parkedCount) ?></span>)</button>
        <button type="button" data-s="sold">Sold (<span id="soldCount"><?= h($soldCount) ?></span>)</button>
        <button type="button" data-s="terminated">Terminated (<span id="termCount"><?= h($termCount) ?></span>)</button>
        <button type="button" data-s="both">All</button>
    </div>
<?php if ($hasDates): $noTerm = []; foreach ($rows as $r) if ($r['Status'] === 'Terminated' && trim((string)$r['TerminationDate']) === '') $noTerm[] = $r['Number']; if ($noTerm): ?>
<div style="background:#fdf0d3;color:#8a5a00;border:1px solid #e8cf8f;border-radius:6px;padding:5px 10px;font-size:12.5px;margin:4px 0">To fix: <?= count($noTerm) ?> terminated unit<?= count($noTerm) === 1 ? ' has' : 's have' ?> no Terminated date (<?= h(implode(', ', array_slice($noTerm, 0, 40))) ?><?= count($noTerm) > 40 ? ', ...' : '' ?>). <a href="#" onclick="var b=document.querySelector('#fStatus button[data-s=terminated]'); if (b) b.click(); return false;">Show the terminated units</a> and fill in each Terminated date, so fuel checks know when each unit stopped.</div>
<?php endif; endif; ?>

<?php if (count($rows) === 0): ?>
    <p class="empty">No vehicles yet -- use "+ Add vehicle" to add the first one.</p>
<?php else: ?>
<?php if (!empty($tmwErr)): ?><div style="background:#fdecea;color:#b23a2e;padding:6px 10px;font-size:12px">Last TMW move could not be loaded: <?= h($tmwErr) ?></div><?php endif; ?>
<div class="lx-scroll" id="vaTableWrap">
<table class="report-table fp-table va-table dt" id="vaTable">
    <colgroup><?php /* one col per heading below, in the same order: a missing one squeezes Status and the buttons to nothing */ ?>
        <col style="width:62px"><col style="width:95px"><col style="width:95px"><col style="width:80px"><col style="width:62px"><col style="width:100px"><col style="width:95px">
        <?php if ($hasTank): ?><col style="width:110px"><?php endif; ?>
        <col style="width:95px">
        <?php if ($hasDom): ?><col style="width:100px"><?php endif; ?>
        <col style="width:140px"><col style="width:115px">
        <?php if ($hasTmwDates): ?><col style="width:125px"><col style="width:110px"><?php endif; ?>
        <?php if ($hasDates): ?><col style="width:130px"><col style="width:130px"><?php endif; ?>
        <col style="width:105px"><col style="width:150px">
    </colgroup>
    <thead>
        <tr>
            <th class="va-number">Number</th>
            <th>Make</th>
            <th>Model</th>
            <th class="va-type">Type</th>
            <th class="va-year">Year</th>
            <th>Engine Make</th>
            <th>Engine Model</th>
            <?php if ($hasTank): ?><th class="va-tank" title="Usable fuel tank size in litres: what a fill from empty to full really takes (not the rated size). Used to check fuel-ups.">Usable Tank (L)</th><?php endif; ?>
            <th class="va-owned">Owned</th>
            <?php if ($hasDom): ?><th class="va-domicile">Domicile</th><?php endif; ?>
            <th class="va-driver">Driver</th>
            <th class="va-move" title="Latest completed stop on a TMW order for this truck (last 3 years)">Last TMW move</th>
            <?php if ($hasTmwDates): ?><th class="va-tmwin" title="When the unit went into service, from TMW (TMT when TMW has none). Filled nightly; read only.">In service (TMW)</th><th class="va-tmwret" title="When the unit was retired, from TMW. Blank means still in service. Filled nightly; read only.">Retired (TMW)</th><?php endif; ?>
            <?php if ($hasDates): ?><th class="va-indate" title="First day this unit could fuel (leave blank if unknown)">In Service</th><th class="va-termdate" title="Last day this unit could fuel. Fuel checks only treat a fill as being on a terminated unit when it is after this date.">Terminated</th><?php endif; ?>
            <th class="va-status">Status</th>
            <th class="va-actions"></th>
        </tr>
    </thead>
    <tbody id="vaBody">
        <?php foreach ($rows as $r):
            // Case/whitespace-tolerant match against the dropdown's canonical values --
            // dbo.VehicleAssetInfo's CHECK constraints (CK_VehicleAssetInfo_Type/_Owned)
            // compare under SQL Server's default case-insensitive collation, so existing
            // rows entered before this editor existed can legally hold 'DAYCAB', 'daycab ',
            // etc. A strict PHP === against 'Daycab' missed those and always fell back to
            // the blank option, even though the column genuinely had a value. Trimming and
            // lowercasing before comparing fixes the dropdown; the value itself is left
            // exactly as stored until the row is next saved, which then writes back the
            // dropdown's canonical casing.
            $typeNorm = $r['Type'] !== null ? strtolower(trim($r['Type'])) : null;
            $ownedNorm = $r['Owned'] !== null ? strtolower(trim($r['Owned'])) : null;
        ?>
        <tr data-number="<?= h($r['Number']) ?>" data-saved="1" data-status="<?= h($r['Status']) ?>" class="<?= $r['Active'] ? '' : 'va-row-disabled' ?>" <?= $r['Active'] ? '' : 'hidden' ?>>
            <td class="va-number"><input type="text" class="numberInput" maxlength="6" value="<?= h($r['Number']) ?>" readonly></td>
            <td><input type="text" class="makeInput" maxlength="20" value="<?= h((string)$r['Make']) ?>"></td>
            <td><input type="text" class="modelInput" maxlength="20" value="<?= h((string)$r['Model']) ?>"></td>
            <td class="va-type">
                <select class="typeInput">
                    <option value="" <?= $typeNorm === null ? 'selected' : '' ?>>&mdash;</option>
                    <option value="Daycab" <?= $typeNorm === 'daycab' ? 'selected' : '' ?>>Daycab</option>
                    <option value="Bunk" <?= $typeNorm === 'bunk' ? 'selected' : '' ?>>Bunk</option>
                </select>
            </td>
            <td class="va-year"><input type="number" class="yearInput" min="1900" max="2100" step="1" placeholder="&mdash;" value="<?= $r['Year'] !== null ? h((string)$r['Year']) : '' ?>"></td>
            <td><input type="text" class="engineMakeInput" maxlength="20" value="<?= h((string)$r['EngineMake']) ?>"></td>
            <td><input type="text" class="engineModelInput" maxlength="20" value="<?= h((string)$r['EngineModel']) ?>"></td>
            <?php if ($hasTank): ?><td class="va-tank"><input type="number" class="tankInput" min="1" max="5000" step="1" placeholder="&mdash;" value="<?= $r['FuelTankL'] !== null ? h((string)(int)$r['FuelTankL']) : '' ?>"></td><?php endif; ?>
            <td class="va-owned">
                <select class="ownedInput">
                    <option value="" <?= $ownedNorm === null ? 'selected' : '' ?>>&mdash;</option>
                    <option value="Broker" <?= $ownedNorm === 'broker' ? 'selected' : '' ?>>Broker</option>
                    <option value="Company" <?= $ownedNorm === 'company' ? 'selected' : '' ?>>Company</option>
                </select>
            </td>
            <?php if ($hasDom): ?><td class="va-domicile"><select class="domicileInput"<?= $r['Status'] === 'Spare' ? '' : ' disabled title="Follows the driver\'s terminal. Only a Spare truck\'s domicile can be changed here."' ?>>
                <option value="">&mdash;</option>
                <?php $dv = trim((string)$r['Domicile']); $found = false; foreach ($domList as $d): $sel = strcasecmp($dv, $d) === 0; if ($sel) $found = true; ?>
                <option value="<?= h($d) ?>" <?= $sel ? 'selected' : '' ?>><?= h($d) ?></option>
                <?php endforeach; ?>
                <?php if ($dv !== '' && !$found): ?><option value="<?= h($dv) ?>" selected><?= h($dv) ?></option><?php endif; ?>
            </select></td><?php endif; ?>
            <td class="va-driver ro" title="The active driver on this truck, from Lists &gt; Drivers"><?= h(implode(' / ', $drvNames[strtoupper(trim((string)$r['Number']))] ?? [])) ?></td>
            <?php $mv = $tmwMove[strtoupper(trim((string)$r['Number']))] ?? ''; ?><td class="va-move ro" data-sort="<?= h($mv) ?>"><?= $mv !== '' ? h($mv) : '<span style="color:#9aa">&mdash;</span>' ?></td>
            <?php if ($hasTmwDates): $ti = trim((string)($r['TmwIn'] ?? '')); $tr2 = trim((string)($r['TmwRet'] ?? '')); ?><td class="va-tmwin ro" data-sort="<?= h($ti) ?>"><?= $ti !== '' ? h($ti) : '<span style="color:#9aa">&mdash;</span>' ?></td><td class="va-tmwret ro" data-sort="<?= h($tr2) ?>"><?= $tr2 !== '' ? h($tr2) : '<span style="color:#9aa" title="Still in service">&mdash;</span>' ?></td><?php endif; ?>
            <?php if ($hasDates): ?><td class="va-indate"><input type="date" class="inSvcInput" value="<?= h((string)$r['InServiceDate']) ?>"></td><td class="va-termdate"><input type="date" class="termInput" value="<?= h((string)$r['TerminationDate']) ?>"></td><?php endif; ?>
            <td class="va-status-cell"><select class="statusInput"><?php foreach ($STATUSES as $sv): ?><option value="<?= h($sv) ?>"<?= $sv === $r['Status'] ? ' selected' : '' ?>><?= h($sv) ?></option><?php endforeach; ?></select></td>
            <td class="va-actions">
                <button type="button" class="fp-dup-btn" title="Add a new vehicle starting from this one (make, model, type, year, engine, owner, domicile)">Duplicate</button>
                <button type="button" class="fp-remove-btn">Remove</button>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php endif; ?>
</div>
<script>
(function () {
  "use strict";
  var DOM_LIST = <?= json_encode($domList) ?>;
  var HAS_DOM = <?= $hasDom ? 'true' : 'false' ?>;
  var HAS_TANK = <?= $hasTank ? 'true' : 'false' ?>;
  var HAS_DATES = <?= $hasDates ? 'true' : 'false' ?>;
  var HAS_TMW_DATES = <?= $hasTmwDates ? 'true' : 'false' ?>;
  var SAVE_URL = <?= json_encode(BASE_URL . '/lists/vehicles/save.php') ?>;
  var tbody = document.getElementById("vaBody");
  var showDisabledChk = document.getElementById("showDisabled");
  var parkedCountEl = document.getElementById("parkedCount"), soldCountEl = document.getElementById("soldCount"), termCountEl = document.getElementById("termCount"), spareCountEl = document.getElementById("spareCount");
  function isLive(st) { return st === "Active" || st === "Spare"; }
  var STATUSES = <?= json_encode($STATUSES) ?>;
  function rowStatus(tr) { var s = tr.getAttribute("data-status"); return s || "Active"; }

  function rowValues(tr) {
    return {
      number: tr.querySelector(".numberInput").value.trim().toUpperCase(),
      make: tr.querySelector(".makeInput").value,
      model: tr.querySelector(".modelInput").value,
      type: tr.querySelector(".typeInput").value,
      year: tr.querySelector(".yearInput").value,
      engineMake: tr.querySelector(".engineMakeInput").value,
      engineModel: tr.querySelector(".engineModelInput").value,
      tank: tr.querySelector(".tankInput") ? tr.querySelector(".tankInput").value : null,
      owned: tr.querySelector(".ownedInput").value,
      inService: tr.querySelector(".inSvcInput") ? tr.querySelector(".inSvcInput").value : null,
      terminated: tr.querySelector(".termInput") ? tr.querySelector(".termInput").value : null,
      domicile: tr.querySelector(".domicileInput") ? tr.querySelector(".domicileInput").value : null,
    };
  }

  function markInvalid(tr, invalid) {
    tr.classList.toggle("fp-row-invalid", invalid);
  }

  function updateDisabledCount() {
    if (!tbody) return;
    var rs = Array.prototype.filter.call(tbody.querySelectorAll("tr"), function (tr) { return tr.getAttribute("data-saved") !== "0"; });
    if (parkedCountEl) parkedCountEl.textContent = String(rs.filter(function (tr) { return rowStatus(tr) === "Parked"; }).length);
    if (soldCountEl) soldCountEl.textContent = String(rs.filter(function (tr) { return rowStatus(tr) === "Sold"; }).length);
    if (spareCountEl) spareCountEl.textContent = String(rs.filter(function (tr) { return rowStatus(tr) === "Spare"; }).length);
    if (termCountEl) termCountEl.textContent = String(rs.filter(function (tr) { return rowStatus(tr) === "Terminated"; }).length);
  }
  var fOwned = document.getElementById("fOwned"), fDom = document.getElementById("fDom"); var fType = document.getElementById("fType");
  var fMake = document.getElementById("fMake"), fYear = document.getElementById("fYear"), fStatus = document.getElementById("fStatus"), statusMode = "active";
  function renderStats() {   // summary bar: counts for the rows shown (Active / Disabled count every saved row)
    var bar = document.getElementById("lxStats"); if (!bar || !tbody) return;
    var act = 0, spr = 0, prk = 0, sld = 0, trm = 0, shown = [], rows = Array.prototype.filter.call(tbody.querySelectorAll("tr"), function (tr) { return tr.getAttribute("data-saved") !== "0"; });
    rows.forEach(function (tr) { var st = rowStatus(tr); if (st === "Parked") prk++; else if (st === "Sold") sld++; else if (st === "Terminated") trm++; else if (st === "Spare") { spr++; act++; } else act++; if (!tr.hidden) shown.push(tr); });
    var owned = function (tr, v) { var o = tr.querySelector(".ownedInput"); return !!o && o.value.trim().toLowerCase() === v; };
    var tiles = [["Showing", shown.length], ["Active", act], ["Spare", spr], ["Parked", prk], ["Sold", sld], ["Terminated", trm]];
    var defs = [['Daycab', function (tr) { var t = tr.querySelector('.typeInput'); return t && t.value.trim().toLowerCase() === 'daycab'; }], ['Bunk', function (tr) { var t = tr.querySelector('.typeInput'); return t && t.value.trim().toLowerCase() === 'bunk'; }], ["Company", function (tr) { return owned(tr, "company"); }], ["Broker", function (tr) { return owned(tr, "broker"); }]];
    defs.forEach(function (d) { tiles.push([d[0], shown.filter(d[1]).length]); });
    tiles.push(["Owner not set", shown.filter(function (tr) { var o = tr.querySelector(".ownedInput"); return !o || o.value.trim() === ""; }).length]);
    bar.innerHTML = tiles.map(function (t) { return '<div class="stat' + (tileLit(t[0]) ? ' on' : '') + '" data-t="' + t[0] + '" title="Click to filter"><div class="k">' + t[0] + '</div><div class="v">' + Number(t[1]).toLocaleString() + '</div></div>'; }).join("");
  }
  function applyDisabledFilter() {
    if (!tbody) return;
    var mk = fMake ? fMake.value.toLowerCase() : "", yr = fYear ? fYear.value : "";
    tbody.querySelectorAll("tr").forEach(function (tr) {
      if (tr.getAttribute("data-saved") === "0") { tr.hidden = false; return; }   // a row being added is never hidden
      var rsx = rowStatus(tr), ok = statusMode === "both" || rsx.toLowerCase() === statusMode || (statusMode === "active" && rsx === "Spare");   // Active also shows the spares
      if (ok && mk) { var m = tr.querySelector(".makeInput"); ok = !!m && m.value.trim().toLowerCase() === mk; }
      if (ok && yr) { var y = tr.querySelector(".yearInput"); ok = !!y && String(y.value).trim() === yr; }
      if (ok && fType && fType.value) { var tp = tr.querySelector(".typeInput"), tv = tp ? tp.value.trim().toLowerCase() : ""; ok = fType.value === "__blank__" ? tv === "" : tv === fType.value; }
      if (ok && fOwned && fOwned.value) { var ow = tr.querySelector(".ownedInput"), ov = ow ? ow.value.trim().toLowerCase() : ""; ok = fOwned.value === "__blank__" ? ov === "" : ov === fOwned.value; }
      if (ok && fDom && fDom.value) { var dm = tr.querySelector(".domicileInput"), dv2 = dm ? dm.value.trim().toLowerCase() : ""; ok = fDom.value === "__blank__" ? dv2 === "" : dv2 === fDom.value; }
      tr.hidden = !ok;
    });
    renderStats();
  }

  function setStatusCell(tr, status) {
    tr.setAttribute("data-status", status);
    var sel = tr.querySelector(".statusInput"); if (sel) sel.value = status;
    tr.classList.toggle("va-row-disabled", !isLive(status));
    var dm = tr.querySelector(".domicileInput"); if (dm) dm.disabled = status !== "Spare";   // only a Spare truck's domicile can be changed by hand
  }

  function saveRow(tr) {
    var v = rowValues(tr);
    if (v.number === "") return; // incomplete -- nothing to save yet
    if (!/^[A-Za-z0-9-]{1,6}$/.test(v.number)) { markInvalid(tr, true); return; }
    if (v.year !== "") {
      var year = parseInt(v.year, 10);
      if (isNaN(year) || year < 1900 || year > 2100) { markInvalid(tr, true); return; }
    }
    markInvalid(tr, false);

    var wasSaved = tr.getAttribute("data-saved") === "1";
    var body = new URLSearchParams({
      number: v.number, make: v.make, model: v.model, type: v.type, year: v.year,
      engineMake: v.engineMake, engineModel: v.engineModel, owned: v.owned,
      originalNumber: wasSaved ? tr.getAttribute("data-number") : "",
    });
    if (v.domicile !== null) body.set("domicile", v.domicile);
    if (v.tank !== null) body.set("tank", v.tank);
    if (v.inService !== null) body.set("inService", v.inService);
    if (v.terminated !== null) body.set("terminated", v.terminated);
    if (!wasSaved) body.set("status", rowStatus(tr));
    var inputs = tr.querySelectorAll("input, select");
    inputs.forEach(function (inp) { inp.classList.remove("saved", "save-error"); });

    fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "save failed");
        tr.setAttribute("data-number", v.number);
        tr.setAttribute("data-saved", "1");
        tr.querySelector(".numberInput").readOnly = true;
        if (!wasSaved) { var dm0 = tr.querySelector(".domicileInput"); if (dm0 && rowStatus(tr) !== "Spare") dm0.disabled = true; }
        inputs.forEach(function (inp) {
          inp.classList.add("saved");
          setTimeout(function () { inp.classList.remove("saved"); }, 900);
        });
      })
      .catch(function (err) {
        console.error("save failed", err);
        inputs.forEach(function (inp) { inp.classList.add("save-error"); });
        window.alert("Couldn't save that row — " + err.message);
      });
  }

  tbody.addEventListener("input", function (e) {
    if (!e.target.matches("input, select")) return;
  });

  tbody.addEventListener(
    "blur",
    function (e) {
      if (!e.target.matches("input, select")) return;
      if (e.target.classList.contains("statusInput") && e.target.closest("tr").getAttribute("data-saved") === "1") return;   // Status saves itself
      saveRow(e.target.closest("tr"));
    },
    true
  );

  tbody.addEventListener("change", function (e) {
    if (!e.target.matches("select")) return;
    if (e.target.classList.contains("statusInput") && e.target.closest("tr").getAttribute("data-saved") === "1") return;   // Status saves itself
    saveRow(e.target.closest("tr"));
  });

  tbody.addEventListener("change", function (e) {   // Status dropdown: saved at once (Active / Parked / Sold)
    var sel = e.target.closest(".statusInput"); if (!sel) return;
    var tr = sel.closest("tr"), number = tr.getAttribute("data-number"), prev = rowStatus(tr);   // (a saved row's data-status still holds the old value here)
    if (!number) { tr.setAttribute("data-status", sel.value); return; }   // never-saved new row: saved with the row
    var body = new URLSearchParams({ action: "setStatus", number: number, status: sel.value });
    fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "update failed");
        setStatusCell(tr, sel.value); updateDisabledCount(); applyDisabledFilter();
      })
      .catch(function (err) { console.error("status failed", err); sel.value = prev; window.alert("Couldn't update that row: " + err.message); });
  });

  tbody.addEventListener("click", function (e) {
    var removeBtn = e.target.closest(".fp-remove-btn");

    if (removeBtn) {
      var trR = removeBtn.closest("tr");
      var numberR = trR.getAttribute("data-number");
      if (!numberR) { trR.remove(); return; } // never-saved new row -- nothing on the server yet
      if (!window.confirm("Remove vehicle " + numberR + "? This can't be undone.")) return;
      var bodyR = new URLSearchParams({ action: "delete", number: numberR });
      fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: bodyR.toString() })
        .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
        .then(function (r) {
          if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "delete failed");
          trR.remove();
          updateDisabledCount();
        })
        .catch(function (err) {
          console.error("delete failed", err);
          window.alert("Couldn't remove that vehicle — try again.");
        });
      return;
    }
  });

  // Summary tiles are quick filters: a click clears the filters, then sets the one the tile stands for (clicking the lit tile clears it)
  var TL = {"Daycab": ["fType", "daycab"], "Bunk": ["fType", "bunk"], "Company": ["fOwned", "company"], "Broker": ["fOwned", "broker"], "Owner not set": ["fOwned", "__blank__"]};
  var FIDS = ["fMake", "fYear", "fOwned", "fDom", "fType"];
  function fEl(id) { return document.getElementById(id); }
  function othersSet() { return FIDS.filter(function (id) { return fEl(id) && fEl(id).value; }); }
  function tileLit(k) {
    var o = othersSet();
    if (k === "Active") return statusMode === "active" && !o.length;
    if (k === "Spare") return statusMode === "spare" && !o.length;
    if (k === "Parked") return statusMode === "parked" && !o.length;
    if (k === "Sold") return statusMode === "sold" && !o.length;
    if (k === "Terminated") return statusMode === "terminated" && !o.length;
    return !!TL[k] && statusMode === "active" && o.length === 1 && o[0] === TL[k][0] && fEl(TL[k][0]).value === TL[k][1];
  }
  document.getElementById("lxStats").addEventListener("click", function (e) {
    var t = e.target.closest(".stat"); if (!t) return;
    var k = t.getAttribute("data-t"), was = t.classList.contains("on");
    FIDS.forEach(function (id) { if (fEl(id)) fEl(id).value = ""; });
    statusMode = "active";
    if (!was) { if (k === "Spare") statusMode = "spare"; else if (k === "Parked") statusMode = "parked"; else if (k === "Sold") statusMode = "sold"; else if (k === "Terminated") statusMode = "terminated"; else if (TL[k] && fEl(TL[k][0])) fEl(TL[k][0]).value = TL[k][1]; }
    if (fStatus) fStatus.querySelectorAll("button").forEach(function (x) { x.classList.toggle("active", x.getAttribute("data-s") === statusMode); });
    applyDisabledFilter();
  });

  if (fMake) fMake.addEventListener("change", applyDisabledFilter);
  if (fYear) fYear.addEventListener("change", applyDisabledFilter);
  if (fOwned) fOwned.addEventListener("change", applyDisabledFilter);
  if (fType) fType.addEventListener("change", applyDisabledFilter);
  if (fDom) fDom.addEventListener("change", applyDisabledFilter);
  if (fStatus) fStatus.addEventListener("click", function (e) {
    var b = e.target.closest("button[data-s]"); if (!b) return;
    statusMode = b.getAttribute("data-s");
    fStatus.querySelectorAll("button").forEach(function (x) { x.classList.toggle("active", x === b); });
    applyDisabledFilter();
  });

  // Duplicate: add a new row pre-filled from an existing vehicle; only the Number has to be typed.
  document.addEventListener("click", function (e) {
    var d = e.target.closest(".fp-dup-btn"); if (!d) return;
    var src = d.closest("tr"); if (!src) return;
    document.getElementById("addRowBtn").click();
    var nt = tbody.firstChild; if (!nt) return;
    [".makeInput", ".modelInput", ".typeInput", ".yearInput", ".engineMakeInput", ".engineModelInput", ".tankInput", ".ownedInput", ".domicileInput"].forEach(function (c) {
      var a = src.querySelector(c), b = nt.querySelector(c);
      if (a && b) b.value = a.value;
    });
    var n = nt.querySelector(".numberInput"); n.focus(); n.select();
  });

  document.getElementById("addRowBtn").addEventListener("click", function () {
    var table = document.getElementById("vaTable");
    if (!table) {
      // Empty-state case -- build the table shell the first time a row is added.
      var wrap = document.querySelector(".lx-card");
      var empty = wrap.querySelector(".empty");
      if (empty) empty.remove();
      var tableWrap = document.createElement("div");
      tableWrap.className = "lx-scroll";
      tableWrap.id = "vaTableWrap";
      table = document.createElement("table");
      table.className = "report-table fp-table va-table dt";
      table.id = "vaTable";
      table.innerHTML =
        '<colgroup><col style="width:7%"><col style="width:13%"><col style="width:13%">' +
        '<col style="width:7%"><col style="width:9%"><col style="width:12%"><col style="width:10%">' +
        '<col style="width:9%">' + (HAS_DOM ? '<col style="width:9%">' : '') + '<col style="width:14%"><col style="width:9%"><col style="width:8%"><col style="width:12%"></colgroup>' +
        '<thead><tr><th class="va-number">Number</th><th>Make</th><th>Model</th>' +
        '<th class="va-type">Type</th><th class="va-year">Year</th><th>Engine Make</th>' +
        '<th>Engine Model</th><th class="va-owned">Owned</th>' + (HAS_DOM ? '<th class="va-domicile">Domicile</th>' : '') + '<th class="va-driver">Driver</th><th class="va-move">Last TMW move</th><th class="va-status">Status</th>' +
        '<th class="va-actions"></th></tr></thead>' +
        '<tbody id="vaBody"></tbody>';
      tableWrap.appendChild(table);
      wrap.appendChild(tableWrap);
      tbody = table.querySelector("#vaBody");
    }
    var tr = document.createElement("tr");
    tr.setAttribute("data-saved", "0");
    tr.innerHTML =
      '<td class="va-number"><input type="text" class="numberInput" maxlength="6" placeholder="Number"></td>' +
      '<td><input type="text" class="makeInput" maxlength="20"></td>' +
      '<td><input type="text" class="modelInput" maxlength="20"></td>' +
      '<td class="va-type"><select class="typeInput"><option value="">&mdash;</option><option value="Daycab">Daycab</option><option value="Bunk">Bunk</option></select></td>' +
      '<td class="va-year"><input type="number" class="yearInput" min="1900" max="2100" step="1" placeholder="&mdash;"></td>' +
      '<td><input type="text" class="engineMakeInput" maxlength="20"></td>' +
      '<td><input type="text" class="engineModelInput" maxlength="20"></td>' +
      (HAS_TANK ? '<td class="va-tank"><input type="number" class="tankInput" min="1" max="5000" step="1" placeholder="&mdash;"></td>' : '') +
      '<td class="va-owned"><select class="ownedInput"><option value="">&mdash;</option><option value="Broker">Broker</option><option value="Company">Company</option></select></td>' +
      (HAS_DOM ? '<td class="va-domicile"><select class="domicileInput"><option value="">&mdash;</option>' + DOM_LIST.map(function (d) { return '<option value="' + d + '">' + d + '</option>'; }).join('') + '</select></td>' : '') +
      '<td class="va-driver ro"></td><td class="va-move ro"></td>' + (HAS_TMW_DATES ? '<td class="va-tmwin ro"></td><td class="va-tmwret ro"></td>' : '') +
      (HAS_DATES ? '<td class="va-indate"><input type="date" class="inSvcInput"></td><td class="va-termdate"><input type="date" class="termInput"></td>' : '') +
      '<td class="va-status-cell"><select class="statusInput">' + STATUSES.map(function (d) { return '<option value="' + d + '">' + d + '</option>'; }).join('') + '</select></td>' +
      '<td class="va-actions"><button type="button" class="fp-remove-btn">Remove</button></td>';
    tr.setAttribute("data-status", "Active");
    tbody.insertBefore(tr, tbody.firstChild);
    tr.querySelector(".numberInput").focus();
  });


  // ---- click a column heading to sort (again to reverse). Sorts by what is currently in the
  // cells, so edits are respected; blanks always go last; Status sorts Active before Disabled.
  var sortCol = -1, sortDir = 1;
  function cellValue(tr, idx) {
    var td = tr.children[idx];
    if (!td) return "";
    if (td.classList.contains("va-status-cell")) return String(Math.max(0, STATUSES.indexOf(rowStatus(tr))));
    var f = td.querySelector("input, select");
    return f ? String(f.value).trim() : td.textContent.trim();
  }
  function sortBy(idx) {
    var table = document.getElementById("vaTable");
    if (!table || !tbody) return;
    if (sortCol === idx) sortDir = -sortDir; else { sortCol = idx; sortDir = 1; }
    var rows = Array.prototype.slice.call(tbody.children);
    rows.sort(function (a, b) {
      var x = cellValue(a, idx), y = cellValue(b, idx);
      if (x === "" && y === "") return 0;
      if (x === "") return 1;
      if (y === "") return -1;
      var nx = Number(x), ny = Number(y);
      var r = (!isNaN(nx) && !isNaN(ny)) ? nx - ny : x.localeCompare(y, undefined, { numeric: true, sensitivity: "base" });
      return r * sortDir;
    });
    rows.forEach(function (tr) { tbody.appendChild(tr); });
    table.querySelectorAll("thead th").forEach(function (th, i) {
      var arrow = th.querySelector(".va-sort-arrow");
      if (!arrow) { arrow = document.createElement("span"); arrow.className = "va-sort-arrow"; th.appendChild(arrow); }
      arrow.textContent = i === idx ? (sortDir > 0 ? " \u25B2" : " \u25BC") : "";
    });
  }
  document.addEventListener("click", function (e) {
    var th = e.target.closest("#vaTable thead th");
    if (!th || th.classList.contains("va-actions")) return;
    sortBy(Array.prototype.indexOf.call(th.parentNode.children, th));
  });
  (function () { var st = document.createElement("style"); st.textContent = "#vaTable thead th:not(.va-actions){cursor:pointer;user-select:none;} #vaTable thead th:not(.va-actions):hover{text-decoration:underline;}"; document.head.appendChild(st); })();

  updateDisabledCount();
  applyDisabledFilter();
})();
</script>

<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
