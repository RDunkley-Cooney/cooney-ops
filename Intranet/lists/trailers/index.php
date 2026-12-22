<?php
$pageTitle = 'Trailer Assets';
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-trailers');
$pdo = get_pdo(); // report_ro -- this page only READS through here; writes go through
                   // save.php's separate fuel_editor connection, same split as
                   // fuel/pricing/index.php and save.php (this page used to live under Fuel Reporting).

$rows = $pdo->query("
    SELECT Number, Make, Axles, [Type] AS Type, [Year] AS Year, Owned, Active,
           [Serial Number] AS SerialNumber, CONVERT(varchar(10), [In Service], 120) AS InService
    FROM dbo.TrailerAssetInfo
    ORDER BY Active DESC, Number ASC
")->fetchAll();

require_once __DIR__ . '/../../includes/tmw-last-move.php';
$tmwAll = tmw_last_trailer_moves($pdo, array_column($rows, 'Number')); $tmwMove = $tmwAll['trailer']; $tmwErr = $tmwAll['err'] . (!$tmwMove && !$tmwAll['err'] ? 'No completed stops matched.' : '');   // last completed TMW stop per trailer

$activeCount = 0;
foreach ($rows as $r) { if ($r['Active']) { $activeCount++; } }
$disabledCount = count($rows) - $activeCount;

$typeOpts = []; $ownedOpts = ['Broker', 'Company'];
foreach ($rows as $r) {
    $t = trim((string)$r['Type']); if ($t !== '' && !in_array($t, $typeOpts, true)) $typeOpts[] = $t;
    $o = trim((string)$r['Owned']); if ($o !== '' && !in_array($o, $ownedOpts, true)) $ownedOpts[] = $o;
}
sort($typeOpts, SORT_NATURAL | SORT_FLAG_CASE);
$makeOpts = []; $yearOpts = [];
foreach ($rows as $r) {
    $m = trim((string)$r['Make']); if ($m !== '' && !in_array(strtolower($m), array_map('strtolower', $makeOpts), true)) $makeOpts[] = $m;
    if ($r['Year'] !== null && $r['Year'] !== '') $yearOpts[(int)$r['Year']] = true;
}
sort($makeOpts, SORT_NATURAL | SORT_FLAG_CASE);
krsort($yearOpts);
$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Trailer Assets';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('maintenance-trailers');
ob_start(); ?>
<button type="button" id="addRowBtn" class="fp-primary">+ Add trailer</button>
<select id="fMake" data-lh-label="Make" title="Show only this make"><option value="">All makes</option><?php foreach ($makeOpts as $m): ?><option value="<?= h($m) ?>"><?= h($m) ?></option><?php endforeach; ?></select>
    <select id="fYear" data-lh-label="Year" title="Show only this year"><option value="">All years</option><?php foreach (array_keys($yearOpts) as $y): ?><option value="<?= h((string)$y) ?>"><?= h((string)$y) ?></option><?php endforeach; ?></select>
    <select id="fOwned" data-lh-label="Owned" title="Show only this ownership"><option value="">All owners</option><option value="broker">Broker</option><option value="company">Company</option><option value="__blank__">Not set</option></select>
<?php $ctl = ob_get_clean();
lists_head('Trailers', $ctl, '');
?>

<style>
#lxStats .stat { cursor: pointer; }
/* tighter cells so every column's full value is visible; the table scrolls sideways inside its box when it is wider than the window. */
#vaTable { min-width: 1300px; }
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
        <button type="button" data-s="disabled">Disabled (<span id="disabledCount"><?= h($disabledCount) ?></span>)</button>
        <button type="button" data-s="both">Both</button>
    </div>
<datalist id="typeList"><?php foreach ($typeOpts as $o): ?><option value="<?= h($o) ?>"><?php endforeach; ?></datalist>
<datalist id="ownedList"><?php foreach ($ownedOpts as $o): ?><option value="<?= h($o) ?>"><?php endforeach; ?></datalist>

<?php if (count($rows) === 0): ?>
    <p class="empty">No trailers yet -- use "+ Add trailer" to add the first one.</p>
<?php else: ?>
<?php if (!empty($tmwErr)): ?><div style="background:#fdecea;color:#b23a2e;padding:6px 10px;font-size:12px">Last TMW move could not be loaded: <?= h($tmwErr) ?></div><?php endif; ?>
<div class="lx-scroll" id="vaTableWrap">
<table class="report-table fp-table va-table dt" id="vaTable">
    <colgroup><col style="width:8%"><col style="width:10%"><col style="width:5%"><col style="width:10%"><col style="width:6%"><col style="width:15%"><col style="width:11%"><col style="width:8%"><col style="width:9%"><col style="width:7%"><col style="width:11%"></colgroup>
    <thead>
        <tr>
            <th class="va-number">Number</th>
            <th>Make</th>
            <th class="va-year">Axles</th>
            <th>Type</th>
            <th class="va-year">Year</th>
            <th>Serial Number</th>
            <th>In Service</th>
            <th class="va-owned">Owned</th>
            <th class="va-move" title="Latest completed pickup or drop on a TMW order with this trailer (last 3 years)">Last TMW move</th>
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
        ?>
        <tr data-number="<?= h($r['Number']) ?>" data-saved="1" class="<?= $r['Active'] ? '' : 'va-row-disabled' ?>" <?= $r['Active'] ? '' : 'hidden' ?>>
            <td class="va-number"><input type="text" class="numberInput" maxlength="10" value="<?= h($r['Number']) ?>" readonly></td>
            <td><input type="text" class="makeInput" maxlength="20" value="<?= h((string)$r['Make']) ?>"></td>
            <td class="va-year"><input type="number" class="axlesInput" min="0" max="255" step="1" placeholder="&mdash;" value="<?= $r['Axles'] !== null ? h((string)$r['Axles']) : '' ?>"></td>
            <td><input type="text" class="typeInput" maxlength="20" list="typeList" value="<?= h((string)$r['Type']) ?>"></td>
            <td class="va-year"><input type="number" class="yearInput" min="1900" max="2100" step="1" placeholder="&mdash;" value="<?= $r['Year'] !== null ? h((string)$r['Year']) : '' ?>"></td>
            <td><input type="text" class="serialInput" maxlength="50" value="<?= h((string)$r['SerialNumber']) ?>"></td>
            <td><input type="date" class="inServiceInput" value="<?= h((string)$r['InService']) ?>"></td>
            <td class="va-owned"><input type="text" class="ownedInput" maxlength="20" list="ownedList" value="<?= h((string)$r['Owned']) ?>"></td>
            <?php $mv = $tmwMove[strtoupper(trim((string)$r['Number']))] ?? ''; ?><td class="va-move ro" data-sort="<?= h($mv) ?>"><?= $mv !== '' ? h($mv) : '<span style="color:#9aa">&mdash;</span>' ?></td>
            <td class="va-status-cell">
                <span class="pill <?= $r['Active'] ? 'pill-success' : 'pill-unknown' ?>">
                    <span class="pill-dot"></span><?= $r['Active'] ? 'Active' : 'Disabled' ?>
                </span>
            </td>
            <td class="va-actions">
                <button type="button" class="fp-toggle-btn"><?= $r['Active'] ? 'Disable' : 'Enable' ?></button>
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
  var SAVE_URL = <?= json_encode(BASE_URL . '/lists/trailers/save.php') ?>;
  var tbody = document.getElementById("vaBody");
  var showDisabledChk = document.getElementById("showDisabled");
  var disabledCountEl = document.getElementById("disabledCount");

  function rowValues(tr) {
    return {
      number: tr.querySelector(".numberInput").value.trim().toUpperCase(),
      make: tr.querySelector(".makeInput").value,
      axles: tr.querySelector(".axlesInput").value,
      type: tr.querySelector(".typeInput").value,
      year: tr.querySelector(".yearInput").value,
      serial: tr.querySelector(".serialInput").value,
      inService: tr.querySelector(".inServiceInput").value,
      owned: tr.querySelector(".ownedInput").value,
    };
  }

  function markInvalid(tr, invalid) {
    tr.classList.toggle("fp-row-invalid", invalid);
  }

  function updateDisabledCount() {
    if (!tbody || !disabledCountEl) return;
    var n = tbody.querySelectorAll("tr.va-row-disabled").length;
    disabledCountEl.textContent = String(n);
  }

  var fOwned = document.getElementById("fOwned");
  var fMake = document.getElementById("fMake"), fYear = document.getElementById("fYear"), fStatus = document.getElementById("fStatus"), statusMode = "active";
  function renderStats() {   // summary bar: counts for the rows shown (Active / Disabled count every saved row)
    var bar = document.getElementById("lxStats"); if (!bar || !tbody) return;
    var act = 0, dis = 0, shown = [], rows = Array.prototype.filter.call(tbody.querySelectorAll("tr"), function (tr) { return tr.getAttribute("data-saved") !== "0"; });
    rows.forEach(function (tr) { if (tr.classList.contains("va-row-disabled")) dis++; else act++; if (!tr.hidden) shown.push(tr); });
    var owned = function (tr, v) { var o = tr.querySelector(".ownedInput"); return !!o && o.value.trim().toLowerCase() === v; };
    var tiles = [["Showing", shown.length], ["Active", act], ["Disabled", dis]];
    var defs = [["Company", function (tr) { return owned(tr, "company"); }], ["Broker", function (tr) { return owned(tr, "broker"); }]];
    defs.forEach(function (d) { tiles.push([d[0], shown.filter(d[1]).length]); });
    tiles.push(["Owner not set", shown.filter(function (tr) { var o = tr.querySelector(".ownedInput"); return !o || o.value.trim() === ""; }).length]);
    bar.innerHTML = tiles.map(function (t) { return '<div class="stat' + (tileLit(t[0]) ? ' on' : '') + '" data-t="' + t[0] + '" title="Click to filter"><div class="k">' + t[0] + '</div><div class="v">' + Number(t[1]).toLocaleString() + '</div></div>'; }).join("");
  }
  function applyDisabledFilter() {
    if (!tbody) return;
    var mk = fMake ? fMake.value.toLowerCase() : "", yr = fYear ? fYear.value : "";
    tbody.querySelectorAll("tr").forEach(function (tr) {
      if (tr.getAttribute("data-saved") === "0") { tr.hidden = false; return; }   // a row being added is never hidden
      var dis = tr.classList.contains("va-row-disabled");
      var ok = statusMode === "both" || (statusMode === "active" && !dis) || (statusMode === "disabled" && dis);
      if (ok && mk) { var m = tr.querySelector(".makeInput"); ok = !!m && m.value.trim().toLowerCase() === mk; }
      if (ok && fOwned && fOwned.value) { var ow = tr.querySelector(".ownedInput"), ov = ow ? ow.value.trim().toLowerCase() : ""; ok = fOwned.value === "__blank__" ? ov === "" : ov === fOwned.value; }
      if (ok && yr) { var y = tr.querySelector(".yearInput"); ok = !!y && String(y.value).trim() === yr; }
      tr.hidden = !ok;
    });
    renderStats();
  }

  function setStatusCell(tr, active) {
    var cell = tr.querySelector(".va-status-cell");
    var cls = active ? "pill-success" : "pill-unknown";
    var label = active ? "Active" : "Disabled";
    cell.innerHTML = '<span class="pill ' + cls + '"><span class="pill-dot"></span>' + label + "</span>";
    tr.classList.toggle("va-row-disabled", !active);
    var toggleBtn = tr.querySelector(".fp-toggle-btn");
    if (toggleBtn) toggleBtn.textContent = active ? "Disable" : "Enable";
  }

  function saveRow(tr) {
    var v = rowValues(tr);
    if (v.number === "") return; // incomplete -- nothing to save yet
    if (!/^[A-Za-z0-9-]{1,10}$/.test(v.number)) { markInvalid(tr, true); return; }
    if (v.year !== "") {
      var year = parseInt(v.year, 10);
      if (isNaN(year) || year < 1900 || year > 2100) { markInvalid(tr, true); return; }
    }
    if (v.axles !== "") {
      var ax = parseInt(v.axles, 10);
      if (isNaN(ax) || ax < 0 || ax > 255) { markInvalid(tr, true); return; }
    }
    markInvalid(tr, false);

    var wasSaved = tr.getAttribute("data-saved") === "1";
    var body = new URLSearchParams({
      number: v.number, make: v.make, axles: v.axles, type: v.type, year: v.year,
      serial: v.serial, inService: v.inService, owned: v.owned,
      originalNumber: wasSaved ? tr.getAttribute("data-number") : "",
    });
    var inputs = tr.querySelectorAll("input, select");
    inputs.forEach(function (inp) { inp.classList.remove("saved", "save-error"); });

    fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "save failed");
        tr.setAttribute("data-number", v.number);
        tr.setAttribute("data-saved", "1");
        tr.querySelector(".numberInput").readOnly = true;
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
      saveRow(e.target.closest("tr"));
    },
    true
  );

  tbody.addEventListener("change", function (e) {
    if (!e.target.matches("select")) return;
    saveRow(e.target.closest("tr"));
  });

  tbody.addEventListener("click", function (e) {
    var toggleBtn = e.target.closest(".fp-toggle-btn");
    var removeBtn = e.target.closest(".fp-remove-btn");

    if (toggleBtn) {
      var tr = toggleBtn.closest("tr");
      var number = tr.getAttribute("data-number");
      if (!number) return; // never-saved new row -- nothing to toggle yet
      var activating = tr.classList.contains("va-row-disabled");
      var body = new URLSearchParams({ action: "setActive", number: number, active: activating ? "1" : "0" });
      fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
        .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
        .then(function (r) {
          if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "update failed");
          setStatusCell(tr, activating);
          updateDisabledCount();
          applyDisabledFilter();
        })
        .catch(function (err) {
          console.error("toggle failed", err);
          window.alert("Couldn't update that row — try again.");
        });
      return;
    }

    if (removeBtn) {
      var trR = removeBtn.closest("tr");
      var numberR = trR.getAttribute("data-number");
      if (!numberR) { trR.remove(); return; } // never-saved new row -- nothing on the server yet
      if (!window.confirm("Remove trailer " + numberR + "? This can't be undone.")) return;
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
          window.alert("Couldn't remove that trailer — try again.");
        });
      return;
    }
  });

  // Summary tiles are quick filters: a click clears the filters, then sets the one the tile stands for (clicking the lit tile clears it)
  var TL = {"Company": ["fOwned", "company"], "Broker": ["fOwned", "broker"], "Owner not set": ["fOwned", "__blank__"]};
  var FIDS = ["fMake", "fYear", "fOwned"];
  function fEl(id) { return document.getElementById(id); }
  function othersSet() { return FIDS.filter(function (id) { return fEl(id) && fEl(id).value; }); }
  function tileLit(k) {
    var o = othersSet();
    if (k === "Active") return statusMode === "active" && !o.length;
    if (k === "Disabled") return statusMode === "disabled" && !o.length;
    return !!TL[k] && statusMode === "active" && o.length === 1 && o[0] === TL[k][0] && fEl(TL[k][0]).value === TL[k][1];
  }
  document.getElementById("lxStats").addEventListener("click", function (e) {
    var t = e.target.closest(".stat"); if (!t) return;
    var k = t.getAttribute("data-t"), was = t.classList.contains("on");
    FIDS.forEach(function (id) { if (fEl(id)) fEl(id).value = ""; });
    statusMode = "active";
    if (!was) { if (k === "Disabled") statusMode = "disabled"; else if (TL[k] && fEl(TL[k][0])) fEl(TL[k][0]).value = TL[k][1]; }
    if (fStatus) fStatus.querySelectorAll("button").forEach(function (x) { x.classList.toggle("active", x.getAttribute("data-s") === statusMode); });
    applyDisabledFilter();
  });

  if (fMake) fMake.addEventListener("change", applyDisabledFilter);
  if (fOwned) fOwned.addEventListener("change", applyDisabledFilter);
  if (fYear) fYear.addEventListener("change", applyDisabledFilter);
  if (fStatus) fStatus.addEventListener("click", function (e) {
    var b = e.target.closest("button[data-s]"); if (!b) return;
    statusMode = b.getAttribute("data-s");
    fStatus.querySelectorAll("button").forEach(function (x) { x.classList.toggle("active", x === b); });
    applyDisabledFilter();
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
        '<colgroup><col style="width:8%"><col style="width:10%"><col style="width:5%"><col style="width:10%"><col style="width:6%"><col style="width:15%"><col style="width:11%"><col style="width:8%"><col style="width:9%"><col style="width:7%"><col style="width:11%"></colgroup>' +
        '<thead><tr><th class="va-number">Number</th><th>Make</th><th class="va-year">Axles</th><th>Type</th><th class="va-year">Year</th>' +
        '<th>Serial Number</th><th>In Service</th><th class="va-owned">Owned</th><th class="va-move">Last TMW move</th><th class="va-status">Status</th>' +
        '<th class="va-actions"></th></tr></thead>' +
        '<tbody id="vaBody"></tbody>';
      tableWrap.appendChild(table);
      wrap.appendChild(tableWrap);
      tbody = table.querySelector("#vaBody");
    }
    var tr = document.createElement("tr");
    tr.setAttribute("data-saved", "0");
    tr.innerHTML =
      '<td class="va-number"><input type="text" class="numberInput" maxlength="10" placeholder="Number"></td>' +
      '<td><input type="text" class="makeInput" maxlength="20"></td>' +
      '<td class="va-year"><input type="number" class="axlesInput" min="0" max="255" step="1" placeholder="&mdash;"></td>' +
      '<td><input type="text" class="typeInput" maxlength="20" list="typeList"></td>' +
      '<td class="va-year"><input type="number" class="yearInput" min="1900" max="2100" step="1" placeholder="&mdash;"></td>' +
      '<td><input type="text" class="serialInput" maxlength="50"></td>' +
      '<td><input type="date" class="inServiceInput"></td>' +
      '<td class="va-owned"><input type="text" class="ownedInput" maxlength="20" list="ownedList"></td>' +
      '<td class="va-move ro" data-sort=""></td>' +
      '<td class="va-status-cell"><span class="pill pill-success"><span class="pill-dot"></span>Active</span></td>' +
      '<td class="va-actions"><button type="button" class="fp-toggle-btn">Disable</button><button type="button" class="fp-remove-btn">Remove</button></td>';
    tbody.insertBefore(tr, tbody.firstChild);
    tr.querySelector(".numberInput").focus();
  });


  // ---- click a column heading to sort (again to reverse). Sorts by what is currently in the
  // cells, so edits are respected; blanks always go last; Status sorts Active before Disabled.
  var sortCol = -1, sortDir = 1;
  function cellValue(tr, idx) {
    var td = tr.children[idx];
    if (!td) return "";
    if (td.classList.contains("va-status-cell")) return tr.classList.contains("va-row-disabled") ? "1" : "0";
    if (td.hasAttribute("data-sort")) return td.getAttribute("data-sort");   // a dash sorts as blank (last)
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
