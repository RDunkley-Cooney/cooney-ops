<?php
// Driver / Truck Utilization > Service Driver ID Map: ties each driver name as invoiced to the TMW driver ID and the PeopleNet
// driver ID, so the invoice check can find the orders and GPS. Reads with report_ro; saves go through map-save.php (fuel_editor).
$pageTitle = 'Service Driver ID Map';
require __DIR__ . '/../../includes/functions.php';
require_page_access('utilization-service-map');
$pdo = get_pdo();

$err = '';
$rows = [];
// The map keeps copies of each driver's name and PeopleNet ID from Driver Assets (the driver is linked by Emp #; TMW and PeopleNet use the same driver ID) so the invoice check can use them; bring them up to date.
try {
    get_pdo_fuel()->exec("UPDATE m SET m.FullName = d.[Driver], m.PNetDriverID = d.PNetDriverID, m.TMWDriverID = d.PNetDriverID FROM dbo.ServiceDriverMap m JOIN dbo.DriverAssetInfo d ON d.[Emp #] = m.EmpNo
                          WHERE ISNULL(m.FullName, '') <> d.[Driver] OR ISNULL(m.PNetDriverID, '') <> ISNULL(d.PNetDriverID, '') OR ISNULL(m.TMWDriverID, '') <> ISNULL(d.PNetDriverID, '')");
} catch (Throwable $e) { /* sql/88 not run yet, or no UPDATE grant: the page still shows what is stored */ }
try {
    $rows = $pdo->query("
        SELECT m.Vendor, m.DriverName, m.FullName, m.EmpNo, m.TMWDriverID, m.PNetDriverID, m.Active, m.Notes,
               CONVERT(varchar(10), m.AddedAt, 23) AS AddedAt,
               (SELECT COUNT(*) FROM dbo.ServiceDriverShift s WHERE s.Vendor = m.Vendor AND s.DriverName = m.DriverName) AS Shifts,
               (SELECT CONVERT(varchar(10), MAX(s.WorkDate), 23) FROM dbo.ServiceDriverShift s WHERE s.Vendor = m.Vendor AND s.DriverName = m.DriverName) AS LastShift
        FROM dbo.ServiceDriverMap m
        ORDER BY CASE WHEN ISNULL(m.TMWDriverID, '') = '' OR ISNULL(m.PNetDriverID, '') = '' THEN 0 ELSE 1 END, m.Vendor, m.DriverName")->fetchAll();
} catch (Throwable $e) {
  try {   // sql/92 not run yet: no EmpNo column
    $rows = $pdo->query("
        SELECT m.Vendor, m.DriverName, m.FullName, CAST(NULL AS varchar(10)) AS EmpNo, m.TMWDriverID, m.PNetDriverID, m.Active, m.Notes,
               CONVERT(varchar(10), m.AddedAt, 23) AS AddedAt,
               (SELECT COUNT(*) FROM dbo.ServiceDriverShift s WHERE s.Vendor = m.Vendor AND s.DriverName = m.DriverName) AS Shifts,
               (SELECT CONVERT(varchar(10), MAX(s.WorkDate), 23) FROM dbo.ServiceDriverShift s WHERE s.Vendor = m.Vendor AND s.DriverName = m.DriverName) AS LastShift
        FROM dbo.ServiceDriverMap m
        ORDER BY CASE WHEN ISNULL(m.TMWDriverID, '') = '' OR ISNULL(m.PNetDriverID, '') = '' THEN 0 ELSE 1 END, m.Vendor, m.DriverName")->fetchAll();
  } catch (Throwable $e9) {
    $err = 'The driver map could not be read -- has the service driver import (Task 21) been set up, and SELECT granted to report_ro? ' . safe_err($e);
  }
}
// Names to pick from: the Driver Assets list (IT > Driver Assets). Driver Service people first, then everyone else.
$assetDrivers = [];
try {
    try {
        $ad = $pdo->query("SELECT [Emp #] AS Emp, [Driver] AS Name, ISNULL([Type], '') AS DType, [Employment Status] AS Status, PNetDriverID AS PNet FROM dbo.vDriverAssetInfo WHERE ISNULL([Driver], '') <> '' ORDER BY [Driver]")->fetchAll();
    } catch (Throwable $e0) {   // sql/88 not run yet
        $ad = $pdo->query("SELECT [Emp #] AS Emp, [Driver] AS Name, ISNULL([Type], '') AS DType, [Employment Status] AS Status, CAST(NULL AS varchar(10)) AS PNet FROM dbo.vDriverAssetInfo WHERE ISNULL([Driver], '') <> '' ORDER BY [Driver]")->fetchAll();
    }
    foreach ($ad as $d) {
        $assetDrivers[] = ['n' => (string)$d['Name'], 'e' => (string)$d['Emp'], 'p' => trim((string)$d['PNet']), 's' => $d['DType'] === 'Driver Service' ? 0 : 1, 'a' => $d['Status'] === 'Active' ? 1 : 0];
    }
} catch (Throwable $e) {
    $err = ($err !== '' ? $err . ' ' : '') . 'The Driver Assets list could not be read: ' . safe_err($e);
}
$needs = 0;
foreach ($rows as $r) { if (trim((string)$r['TMWDriverID']) === '' || trim((string)$r['PNetDriverID']) === '') $needs++; }

$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Service Driver IDs';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('utilization-service-map');
lists_head('Service driver IDs', '<input type="search" id="mpSearch" placeholder="Search name or ID..." style="min-width:200px"><label style="font-size:12px;display:flex;align-items:center;gap:4px"><input type="checkbox" id="mpAllDrivers"> list all drivers, not just Driver Service</label>', '');
?>
<style>
#lxStats .stat { cursor: pointer; }
#mpTable { table-layout: fixed; width: 100%; min-width: 900px; }
#mpTable select { width: 100%; box-sizing: border-box; font: inherit; border: 1px solid var(--line); background: var(--panel); }
#mpTable select.saved { border-color: var(--success); }
#mpTable select.save-error { border-color: var(--fail); }
#mpTable input[type=text] { width: 100%; box-sizing: border-box; font: inherit; border: 1px solid var(--line); background: var(--panel); }
#mpTable input.saved { border-color: var(--success); }
#mpTable input.save-error { border-color: var(--fail); }
#mpTable td.ro { white-space: nowrap; }
#mpTable tr.mp-need td:first-child { box-shadow: inset 3px 0 0 var(--nodata); }
#mpTable tr.mp-off td { color: var(--ink-soft); }
#mpTable td.ctr, #mpTable th.ctr { text-align: center; }
.mp-bar { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; margin: 0 0 12px; font-size: 13px; }
.mp-bar select, .mp-bar input { font: inherit; font-size: 13px; padding: 5px 8px; }
.mp-msg { font-size: 12px; color: var(--fail); } .mp-msg:empty { display: none; } .mp-msg { padding: 0 16px 6px; }





</style>
<div class="stat-bar" id="lxStats"></div>
<div class="fx-card lx-card">
<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>
<div id="mpMsg" class="mp-msg"></div>
<div class="lx-scroll">
<table class="report-table fp-table dt" id="mpTable">
<colgroup><col style="width:13%"><col style="width:11%"><col style="width:17%"><col style="width:10%"><col style="width:10%"><col style="width:6%"><col style="width:19%"><col style="width:5%"><col style="width:9%"></colgroup>
<thead><tr><th>Vendor</th><th>Name on Invoice</th><th>Driver (from Driver Assets)</th><th>Driver ID (TMW + PeopleNet)</th><th>PeopleNet ID</th><th class="ctr">Active</th><th>Notes</th><th class="ctr">Shifts</th><th>Last Shift</th></tr></thead>
<tbody id="mpBody">
<?php foreach ($rows as $r):
    $need = trim((string)$r['TMWDriverID']) === '' || trim((string)$r['PNetDriverID']) === ''; ?>
<tr data-vendor="<?= h($r['Vendor']) ?>" data-name="<?= h($r['DriverName']) ?>" data-need="<?= $need ? 1 : 0 ?>" class="<?= $need ? 'mp-need' : '' ?> <?= $r['Active'] ? '' : 'mp-off' ?>">
    <td class="ro"><?= h($r['Vendor']) ?></td>
    <td class="ro"><b><?= h($r['DriverName']) ?></b></td>
    <td><select class="f-full" data-emp="<?= h(trim((string)$r['EmpNo'])) ?>" data-fullname="<?= h((string)$r['FullName']) ?>"><option value=""><?= h((string)$r['FullName']) ?></option></select></td>
    <td><input type="text" class="f-tmw" maxlength="20" value="<?= h((string)$r['TMWDriverID']) ?>"></td>
    <td><input type="text" class="f-pnet" maxlength="6" value="<?= h((string)$r['PNetDriverID']) ?>"></td>
    <td class="ctr"><input type="checkbox" class="f-active" <?= $r['Active'] ? 'checked' : '' ?>></td>
    <td><input type="text" class="f-notes" maxlength="200" value="<?= h((string)$r['Notes']) ?>"></td>
    <td class="ro ctr"><?= (int)$r['Shifts'] ?></td>
    <td class="ro"><?= h((string)$r['LastShift']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
</div>
<script>
(function () {
  "use strict";
  var ASSET = <?= json_encode($assetDrivers) ?>;
  var SAVE = <?= json_encode(BASE_URL . '/lists/service-drivers/save.php') ?>;
  var body = document.getElementById("mpBody"), show = { value: "need" }, search = document.getElementById("mpSearch"), msg = document.getElementById("mpMsg");
  var allBox = document.getElementById("mpAllDrivers");
  var INFO = {}; ASSET.forEach(function (d) { INFO[d.e] = d; });
  function esc(t) { return String(t).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/"/g, "&quot;"); }
  // The driver is chosen by Emp #, because two drivers can share a name. A row saved before that is matched by name when only one driver has it.
  function initialPick(sel) {
    var emp = sel.getAttribute("data-emp") || "", nm = sel.getAttribute("data-fullname") || "";
    if (emp && INFO[emp]) return emp;
    if (nm) { var m = ASSET.filter(function (d) { return d.n === nm; }); if (m.length === 1) return m[0].e; return "__keep__"; }
    return emp ? "__keep__" : "";
  }
  function fillSelect(sel) {
    var cur = sel.getAttribute("data-cur"), all = allBox.checked, html = '<option value="">&mdash; not set &mdash;</option>';
    ASSET.forEach(function (d) {
      if (!all && d.s !== 0 && d.e !== cur) return;
      html += '<option value="' + esc(d.e) + '"' + (d.e === cur ? " selected" : "") + ">" + esc(d.n) + " (" + esc(d.e) + (d.a ? "" : ", terminated") + ")</option>";
    });
    if (cur === "__keep__") html += '<option value="__keep__" selected>' + esc(sel.getAttribute("data-fullname") || sel.getAttribute("data-emp") || "") + " (not on Driver Assets)</option>";
    sel.innerHTML = html;
    sel.value = cur;
  }
  function fillAll() {
    body.querySelectorAll("select.f-full").forEach(function (s) { if (!s.hasAttribute("data-cur")) s.setAttribute("data-cur", initialPick(s)); else s.setAttribute("data-cur", s.value); fillSelect(s); });
  }
  allBox.addEventListener("change", fillAll);
  function q(tr, k) { return tr.querySelector(".f-" + k); }
  function apply() {
    var s = search.value.trim().toLowerCase(), n = 0, rows = body.querySelectorAll("tr"), needN = 0, actN = 0;
    rows.forEach(function (tr) {
      var hide = false;
      if (tr.getAttribute("data-need") === "1") needN++; if (q(tr, "active").checked) actN++;
      if (show.value === "need") hide = tr.getAttribute("data-need") !== "1";
      else if (show.value === "active") hide = !q(tr, "active").checked;
      if (!hide && s) hide = (tr.getAttribute("data-name") + " " + q(tr, "full").options[q(tr, "full").selectedIndex].text + " " + q(tr, "tmw").value + " " + q(tr, "pnet").value).toLowerCase().indexOf(s) < 0;
      tr.hidden = hide;
      if (!hide) n++;
    });
    var tiles = [["Showing", n, ""], ["Needs an ID", needN, "need"], ["All drivers", rows.length, "all"], ["Active only", actN, "active"]];   // the last three are quick filters
    document.getElementById("lxStats").innerHTML = tiles.map(function (t) {
      return '<div class="stat' + (t[2] && show.value === t[2] && !s ? " on" : "") + '"' + (t[2] ? ' data-f="' + t[2] + '" title="Click to filter"' : ' style="cursor:default"') + '><div class="k">' + t[0] + '</div><div class="v' + (t[2] === "need" && needN ? " flag" : "") + '">' + Number(t[1]).toLocaleString() + "</div></div>";
    }).join("");
  }
  document.getElementById("lxStats").addEventListener("click", function (e) {   // a tile clears the search and sets the view; the lit tile goes back to All drivers
    var t = e.target.closest(".stat[data-f]"); if (!t) return;
    var was = t.classList.contains("on"); search.value = ""; show.value = was ? "all" : t.getAttribute("data-f"); apply();
  });
  // TMW and PeopleNet use the same driver ID (not the Emp #); it comes from Driver Assets' PeopleNet ID: shown for the chosen driver and not typed.
  function syncTmw(tr) {
    var v = q(tr, "full").value, t = q(tr, "tmw"), pn = q(tr, "pnet"), d = INFO[v];
    if (d) {
      t.value = d.p; pn.value = d.p; t.readOnly = pn.readOnly = true;
      t.title = d.p ? "Same ID for TMW orders and PeopleNet, from Driver Assets" : "Not set: enter it on IT / Driver Assets"; pn.title = d.p ? "PeopleNet ID from Driver Assets" : "Not set: enter it on IT / Driver Assets";
    } else { t.readOnly = pn.readOnly = false; t.title = pn.title = ""; }
  }
  function refreshNeed(tr) {
    var need = q(tr, "tmw").value.trim() === "" || q(tr, "pnet").value.trim() === "";
    tr.setAttribute("data-need", need ? "1" : "0");
    tr.classList.toggle("mp-need", need);
    tr.classList.toggle("mp-off", !q(tr, "active").checked);
  }
  function save(tr) {
    var fields = tr.querySelectorAll("input, select");
    var b = new URLSearchParams({ vendor: tr.getAttribute("data-vendor"), name: tr.getAttribute("data-name"), emp: q(tr, "full").value, full: q(tr, "full").getAttribute("data-fullname") || "", tmw: q(tr, "tmw").value, pnet: q(tr, "pnet").value, notes: q(tr, "notes").value, active: q(tr, "active").checked ? "1" : "0" });
    fields.forEach(function (i) { i.classList.remove("saved", "save-error"); });
    msg.textContent = "";
    fetch(SAVE, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: b.toString() })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, b: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.b || !r.b.success) throw new Error((r.b && r.b.error) || "save failed");
        q(tr, "tmw").value = r.b.tmw; q(tr, "pnet").value = r.b.pnet;
        refreshNeed(tr);
        fields.forEach(function (i) { i.classList.add("saved"); setTimeout(function () { i.classList.remove("saved"); }, 900); });
      })
      .catch(function (err) {
        fields.forEach(function (i) { i.classList.add("save-error"); });
        msg.textContent = "Couldn't save " + tr.getAttribute("data-name") + ": " + err.message;
      });
  }
  var orig = new WeakMap();
  body.addEventListener("focusin", function (e) { if (e.target.matches("input[type=text]")) orig.set(e.target, e.target.value); });
  body.addEventListener("focusout", function (e) {
    if (e.target.matches("input[type=text]") && orig.get(e.target) !== e.target.value) save(e.target.closest("tr"));   // only when changed; the row stays listed until the filter is re-applied
  });
  body.addEventListener("change", function (e) { if (e.target.matches("select.f-full")) { e.target.setAttribute("data-cur", e.target.value); var rr = e.target.closest("tr"); syncTmw(rr); refreshNeed(rr); save(e.target.closest("tr")); return; } if (e.target.matches("input[type=checkbox]")) { refreshNeed(e.target.closest("tr")); save(e.target.closest("tr")); } });
  search.addEventListener("input", apply);
  fillAll();
  body.querySelectorAll("tr").forEach(function (tr) { var was = q(tr, "tmw").value + "|" + q(tr, "pnet").value + "|" + (q(tr, "full").getAttribute("data-emp") || ""); syncTmw(tr); var emp0 = q(tr, "full").getAttribute("data-emp") || ""; if (q(tr, "tmw").value + "|" + q(tr, "pnet").value + "|" + (INFO[q(tr, "full").value] ? q(tr, "full").value : emp0) !== was) { refreshNeed(tr); save(tr); } });   // a driver picked earlier whose ID was still blank
  apply();
})();
</script>
<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
