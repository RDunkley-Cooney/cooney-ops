<?php
$pageTitle = 'Location Cross-Reference';

// STOPGAP (2026-09-28): FuelDetail has grown large enough that the scans below can run
// past both PHP's default script timeout and FreeTDS's default command timeout, even with
// an index in place -- see sql/33_Create-FuelDetail-Location-Index.sql's comment. This
// buys the page more time to actually finish loading while a real structural fix (a
// small pre-aggregated summary table, refreshed on import, instead of scanning FuelDetail
// live on every page view) gets built. Remove this once that lands.
ini_set('max_execution_time', 120);
set_time_limit(120);

require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-location-xref');
$pdo = get_pdo(); // report_ro -- this page only READS through here; writes go through
                   // location-xref-save.php's separate fuel_editor connection.
$pdo->setAttribute(PDO::ATTR_TIMEOUT, 120); // best-effort: pdo_dblib may or may not honor
                                             // this per-statement, but it costs nothing to set.

// Every raw Location value ever logged in FuelDetail, unioned with every RawName already
// in the cross-reference table (covers names seeded or added by hand that haven't shown
// up in an import yet), so nothing already reviewed silently drops off the list.
$raw = $pdo->query("
    SELECT RawName FROM (
        SELECT DISTINCT Location AS RawName FROM dbo.FuelDetail WHERE Location IS NOT NULL AND Location <> ''
        UNION
        SELECT RawName FROM dbo.FuelLocationXref
    ) AS Combined
    ORDER BY RawName
")->fetchAll(PDO::FETCH_COLUMN);

$xrefRows = $pdo->query("SELECT RawName, StandardName, AppliedDate, SupplierType FROM dbo.FuelLocationXref")->fetchAll();
$xrefMap = [];
foreach ($xrefRows as $r) {
    $xrefMap[strtolower(trim((string)$r['RawName']))] = ['standard' => $r['StandardName'], 'applied' => $r['AppliedDate'], 'supplierType' => $r['SupplierType']];
}

// Most recent purchase date each raw location actually shows up in FuelDetail, so a
// stale/renamed location is easy to spot -- much simpler than Gate's in/out juggling
// since FuelDetail only has the one PurchaseDate field per row.
$lastReportedRows = $pdo->query("
    SELECT Location AS RawName, CONVERT(varchar(10), MAX(PurchaseDate), 23) AS LastReported
    FROM dbo.FuelDetail
    WHERE Location IS NOT NULL AND Location <> ''
    GROUP BY Location
")->fetchAll();
$lastReportedMap = [];
foreach ($lastReportedRows as $r) {
    $lk = strtolower(trim((string)$r['RawName']));   // SQL Server ignores case and trailing spaces here, so the match must too
    if (!isset($lastReportedMap[$lk]) || (string)$r['LastReported'] > (string)$lastReportedMap[$lk]) $lastReportedMap[$lk] = $r['LastReported'];
}

$locations = array_map(function ($rawName) use ($xrefMap, $lastReportedMap) {
    $kk = strtolower(trim((string)$rawName));
    $entry = $xrefMap[$kk] ?? ['standard' => '', 'applied' => null, 'supplierType' => null];
    return [
        'raw' => $rawName,
        'standard' => $entry['standard'] ?? '',
        'applied' => $entry['applied'],
        'supplierType' => $entry['supplierType'] ?? '',
        'lastReported' => $lastReportedMap[$kk] ?? null,
    ];
}, $raw);

// A row whose raw name is just the standard name another row maps to, with no fuel of its own, is the same location
// again: it stays in the table but is not shown, so a location is one row (raw name -> standard name).
$stdNames = [];
foreach ($locations as $c) { $sn = strtolower(trim((string)$c['standard'])); if ($sn !== '' && strtolower(trim((string)$c['raw'])) !== $sn) $stdNames[$sn] = true; }
$echoHidden = 0;
$locations = array_values(array_filter($locations, function ($c) use ($stdNames, &$echoHidden) {
    $k = strtolower(trim((string)$c['raw']));
    if ($c['lastReported'] === null && trim((string)$c['standard']) === '' && isset($stdNames[$k])) { $echoHidden++; return false; }
    return true;
}));
$total = count($locations);
$mapped = count(array_filter($locations, fn($c) => trim((string)$c['standard']) !== ''));
$applied = count(array_filter($locations, fn($c) => $c['applied'] !== null));

$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Fuel Locations';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('fuel-location-xref');
ob_start(); ?>
<label class="xref-search"><input type="text" id="searchInput" placeholder="Filter by raw or standard name&hellip;" autocomplete="off" style="width:240px"></label>
<button type="button" id="addRowBtn">+ Add name</button>
<a href="<?= h(BASE_URL) ?>/lists/fuel-locations/export-sql.php" class="xref-export btn" title="Download a .sql script that applies every mapped, not-yet-applied standard name below onto dbo.FuelDetail.Location, and marks those rows Applied" style="display:inline-flex;align-items:center;text-decoration:none">Export SQL&hellip;</a>
<?php lists_head('Fuel locations', ob_get_clean(), ''); ?>
<style>
#lxStats .stat { cursor: pointer; }
#statusFilterSeg, #supplierFilterSeg { display: none !important; }   /* the pills above already filter by these (a click on a pill sets it); the buttons stay in the page only because the script drives them */
#xrefTable { width: 100%; }





#xrefTable td, #xrefTable th, #xrefTable .xref-raw, #xrefTable .xref-last-reported, #xrefTable .xref-standard input, #xrefTable .pill, #xrefTable .xref-applied-toggle, #xrefTable select { font-family: Helvetica, Arial, sans-serif !important; font-size: 12px !important; }
</style>
<?php
?>

<div class="stat-bar" id="lxStats"></div>
<div class="fx-card lx-card">
<div class="xref-toolbar lx-bar">
    <div class="xref-filter-seg" id="statusFilterSeg">
        <button type="button" data-filter="unmapped" class="active">Unmapped</button>
        <button type="button" data-filter="mapped">Mapped, not applied</button>
        <button type="button" data-filter="applied">Applied</button>
        <button type="button" data-filter="all">All</button>
    </div>
    <div class="xref-filter-seg" id="supplierFilterSeg">
        <button type="button" data-supplier-filter="all" class="active">Any supplier</button>
        <button type="button" data-supplier-filter="Internal">Internal</button>
        <button type="button" data-supplier-filter="External">External</button>
        <button type="button" data-supplier-filter="unset">Unclassified</button>
    </div>
    <?php if ($echoHidden): ?><span class="dim"><?= (int)$echoHidden ?> name<?= $echoHidden === 1 ? '' : 's' ?> not shown: already the standard name of a row in the list.</span><?php endif; ?>
</div>

<div class="xref-bulkbar" id="bulkBar">
    <span><strong id="bulkCount">0</strong> selected</span>
    <input type="text" id="bulkInput" placeholder="Standard name to apply…">
    <button type="button" id="bulkApplyBtn" class="xref-primary">Apply to selected</button>
    <button type="button" id="bulkClearBtn">Clear</button>
</div>

<?php if ($total === 0): ?>
    <p class="empty">No fuel purchase locations yet — they'll appear here once FuelDetail has rows, or use "+ Add name" to seed one by hand.</p>
<?php else: ?>
<div class="lx-scroll">
<table class="report-table xref-table dt" id="xrefTable">
    <thead>
        <tr>
            <th class="xref-check"><input type="checkbox" id="selectAll"></th>
            <th class="sortable" data-sort="raw">Raw location (fuel detail)</th>
            <th class="sortable" data-sort="lastReported">Last reported</th>
            <th class="sortable" data-sort="standard">Standard name</th>
            <th class="sortable" data-sort="supplierType">Supplier type</th>
            <th class="sortable" data-sort="status">Status</th>
            <th class="sortable" data-sort="applied">Applied</th>
            <th></th>
        </tr>
    </thead>
    <tbody id="xrefBody">
        <?php foreach ($locations as $c):
            $isMapped = trim((string)$c['standard']) !== '';
            $isApplied = $c['applied'] !== null;
        ?>
        <tr data-raw="<?= h($c['raw']) ?>" data-applied="<?= $isApplied ? '1' : '0' ?>"
            data-last-reported="<?= h($c['lastReported'] ?? '') ?>"
            data-applied-date="<?= h($isApplied ? $c['applied'] : '') ?>"
            class="<?= $isApplied ? 'xref-row-applied' : '' ?>">
            <td class="xref-check"><input type="checkbox" class="rowcheck"></td>
            <td class="xref-raw"><span class="xref-swatch"></span><?= h($c['raw']) ?></td>
            <td class="xref-last-reported">
                <?php if ($c['lastReported']): ?>
                    <?php $lrT = strtotime((string)$c['lastReported']); ?><span title="<?= h((string)$c['lastReported']) ?>"><?= $lrT ? h(date('M j, Y', $lrT)) : h((string)$c['lastReported']) ?></span>
                <?php else: ?>
                    <span class="xref-never">Never</span>
                <?php endif; ?>
            </td>
            <td class="xref-standard"><input type="text" class="standardInput" value="<?= h($c['standard']) ?>" placeholder="Enter standard name…"></td>
            <td class="xref-supplier">
                <select class="supplierTypeSelect">
                    <option value="" <?= $c['supplierType'] === '' ? 'selected' : '' ?>>&mdash;</option>
                    <option value="Internal" <?= $c['supplierType'] === 'Internal' ? 'selected' : '' ?>>Internal</option>
                    <option value="External" <?= $c['supplierType'] === 'External' ? 'selected' : '' ?>>External</option>
                </select>
            </td>
            <td class="xref-status"><span class="pill <?= $isMapped ? 'pill-success' : 'pill-nodata' ?>"><span class="pill-dot"></span><?= $isMapped ? 'Mapped' : 'Unmapped' ?></span></td>
            <td class="xref-applied-cell">
                <?php if ($isApplied): ?>
                    <span class="pill pill-unknown xref-applied-pill" title="Applied <?= h(format_dt($c['applied'])) ?>">Applied <?= h(date('M j', strtotime((string)$c['applied']))) ?></span>
                    <button type="button" class="xref-applied-toggle" data-applied="1">Un-apply</button>
                <?php else: ?>
                    <button type="button" class="xref-applied-toggle" data-applied="0" style="<?= $isMapped ? '' : 'display:none;' ?>">Mark applied</button>
                <?php endif; ?>
            </td>
            <td class="xref-remove-cell">
                <?php if (!$c['lastReported']): ?>
                    <button type="button" class="xref-remove-btn" title="No matching data in FuelDetail -- safe to remove.">Remove</button>
                <?php endif; ?>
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
  var SAVE_URL = <?= json_encode(BASE_URL . '/lists/fuel-locations/save.php') ?>;

  var tbody = document.getElementById("xrefBody");
  var searchInput = document.getElementById("searchInput");
  var statusFilterSeg = document.getElementById("statusFilterSeg");
  var statusFilter = "unmapped"; // opens focused on what's left to do; see applyRowFilter()
  var supplierFilterSeg = document.getElementById("supplierFilterSeg");
  var supplierFilter = "all";
  var selectAllBox = document.getElementById("selectAll");
  var bulkBar = document.getElementById("bulkBar");
  var bulkCount = document.getElementById("bulkCount");
  var bulkInput = document.getElementById("bulkInput");
  var selected = new Set();
  var saveTimers = new Map();

  if (!tbody) return; // empty state -- nothing to wire up

  // ---- similarity clustering: purely a visual aid for finding typo variants next to
  // each other, never writes or suggests a value on its own. ----
  function normalize(s) { return (s || "").toUpperCase().replace(/[^A-Z0-9]/g, ""); }
  function levenshtein(a, b) {
    var m = a.length, n = b.length;
    if (m === 0) return n;
    if (n === 0) return m;
    var prev = []; for (var j = 0; j <= n; j++) prev[j] = j;
    for (var i = 1; i <= m; i++) {
      var cur = [i];
      for (var k = 1; k <= n; k++) {
        var cost = a[i - 1] === b[k - 1] ? 0 : 1;
        cur[k] = Math.min(prev[k] + 1, cur[k - 1] + 1, prev[k - 1] + cost);
      }
      prev = cur;
    }
    return prev[n];
  }
  function applyClusterColors() {
    var rows = Array.prototype.slice.call(tbody.querySelectorAll("tr"));
    var norm = rows.map(function (tr) { return normalize(tr.getAttribute("data-raw")); });
    var parent = rows.map(function (_, i) { return i; });
    function find(x) { while (parent[x] !== x) { parent[x] = parent[parent[x]]; x = parent[x]; } return x; }
    function union(a, b) { var ra = find(a), rb = find(b); if (ra !== rb) parent[ra] = rb; }
    for (var i = 0; i < rows.length; i++) {
      for (var j = i + 1; j < rows.length; j++) {
        var a = norm[i], b = norm[j];
        if (!a || !b) continue;
        var prefixLen = Math.min(4, a.length, b.length);
        var sharesPrefix = a.slice(0, prefixLen) === b.slice(0, prefixLen);
        var dist = levenshtein(a, b);
        if ((sharesPrefix && dist <= 2 && Math.max(a.length, b.length) >= 4) || dist <= 1) union(i, j);
      }
    }
    var groups = new Map();
    rows.forEach(function (tr, i) {
      var root = find(i);
      if (!groups.has(root)) groups.set(root, []);
      groups.get(root).push(tr);
    });
    var swatches = ["#2B5B84", "#1F7A4D", "#9C6B12", "#7A4FB2", "#B23A2E", "#1B8C96"];
    var ci = 0;
    groups.forEach(function (g) {
      if (g.length < 2) return;
      var color = swatches[ci % swatches.length]; ci++;
      g.forEach(function (tr) {
        var sw = tr.querySelector(".xref-swatch");
        if (sw) sw.style.background = color;
      });
    });
  }
  applyClusterColors();

  function updateStats() {   // counts bar: each tile is a quick filter (a click clears the search and the other filters, then sets its own; the lit tile goes back to All)
    var rows = tbody.querySelectorAll("tr");
    var total = rows.length, mapped = 0, applied = 0, pending = 0, sup = { Internal: 0, External: 0, unset: 0 };
    rows.forEach(function (tr) {
      var m = tr.querySelector(".standardInput").value.trim() !== "", a = tr.getAttribute("data-applied") === "1", v = tr.querySelector(".supplierTypeSelect").value;
      if (m) mapped++; if (a) applied++; if (m && !a) pending++;
      if (v === "Internal") sup.Internal++; else if (v === "External") sup.External++; else sup.unset++;
    });
    var noSup = supplierFilter === "all" && !searchInput.value.trim();
    var tiles = [["Total", total, "s", "all"], ["Unmapped", total - mapped, "s", "unmapped"], ["Mapped, not applied", pending, "s", "mapped"], ["Applied", applied, "s", "applied"],
      ["Internal", sup.Internal, "p", "Internal"], ["External", sup.External, "p", "External"], ["Unclassified", sup.unset, "p", "unset"]];
    document.getElementById("lxStats").innerHTML = tiles.map(function (t) {
      var on = t[2] === "s" ? (statusFilter === t[3] && noSup) : (supplierFilter === t[3] && statusFilter === "all" && !searchInput.value.trim());
      return '<div class="stat' + (on ? " on" : "") + '" data-k="' + t[2] + '" data-f="' + t[3] + '" title="Click to filter"><div class="k">' + t[0] + '</div><div class="v">' + Number(t[1]).toLocaleString() + "</div></div>";
    }).join("");
  }
  document.getElementById("lxStats").addEventListener("click", function (e) {
    var t = e.target.closest(".stat"); if (!t) return;
    var was = t.classList.contains("on"), k = t.getAttribute("data-k"), f = t.getAttribute("data-f");
    searchInput.value = ""; statusFilter = "all"; supplierFilter = "all";
    if (!was) { if (k === "s") statusFilter = f; else supplierFilter = f; }
    [...statusFilterSeg.children].forEach(function (b) { b.classList.toggle("active", b.dataset.filter === statusFilter); });
    [...supplierFilterSeg.children].forEach(function (b) { b.classList.toggle("active", b.dataset.supplierFilter === supplierFilter); });
    applyRowFilter();
  });

  function setStatus(tr, mapped) {
    var pill = tr.querySelector(".xref-status .pill");
    if (!pill) return;
    pill.className = "pill " + (mapped ? "pill-success" : "pill-nodata");
    pill.innerHTML = '<span class="pill-dot"></span>' + (mapped ? "Mapped" : "Unmapped");
    // A "Mark applied" button only makes sense once there's actually a standard name to
    // apply; it stays hidden for unmapped rows and for rows already marked Applied.
    var markBtn = tr.querySelector('.xref-applied-toggle[data-applied="0"]');
    if (markBtn) markBtn.style.display = mapped ? "" : "none";
  }

  // A row is safe to remove once there's no actual fuel-detail data behind the raw name --
  // an orphaned, renamed-away, or hand-added entry. Applied status doesn't block this:
  // once a rename has fully rolled through FuelDetail, the raw name legitimately shows
  // "Never" too, and this is how those get cleaned up. Re-checked whenever Applied
  // changes, though Last Reported itself only changes on a fresh page load.
  function updateRemoveCell(tr) {
    var cell = tr.querySelector(".xref-remove-cell");
    if (!cell) return;
    var neverReported = !tr.getAttribute("data-last-reported");
    cell.innerHTML = neverReported
      ? '<button type="button" class="xref-remove-btn" title="No matching data in FuelDetail -- safe to remove.">Remove</button>'
      : "";
  }

  function setApplied(tr, applied, appliedDateLabel) {
    tr.setAttribute("data-applied", applied ? "1" : "0");
    tr.setAttribute("data-applied-date", applied ? new Date().toISOString() : "");
    tr.classList.toggle("xref-row-applied", applied);
    var cell = tr.querySelector(".xref-applied-cell");
    if (cell) {
      if (applied) {
        cell.innerHTML =
          '<span class="pill pill-unknown xref-applied-pill">Applied' + (appliedDateLabel ? " " + appliedDateLabel : "") + '</span>' +
          '<button type="button" class="xref-applied-toggle" data-applied="1">Un-apply</button>';
      } else {
        var mapped = tr.querySelector(".standardInput").value.trim() !== "";
        cell.innerHTML =
          '<button type="button" class="xref-applied-toggle" data-applied="0" style="' + (mapped ? "" : "display:none;") + '">Mark applied</button>';
      }
    }
    updateRemoveCell(tr);
    updateStats();
  }

  function saveOne(raw, standard, inputEl) {
    var body = new URLSearchParams({ raw: raw, standard: standard });
    fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "save failed");
        if (inputEl && inputEl.isConnected) {
          inputEl.classList.add("saved");
          setTimeout(function () { inputEl.classList.remove("saved"); }, 900);
        }
        // Editing the standard name clears AppliedDate server-side (see
        // location-xref-save.php) since the applied mapping no longer matches what
        // was exported -- mirror that here rather than waiting for a reload.
        var tr = inputEl && inputEl.closest ? inputEl.closest("tr") : null;
        if (tr && tr.getAttribute("data-applied") === "1") setApplied(tr, false);
      })
      .catch(function (err) {
        console.error("save failed", err);
        if (inputEl && inputEl.isConnected) inputEl.classList.add("save-error");
      });
  }

  function toggleApplied(tr, makeApplied) {
    var raw = tr.getAttribute("data-raw");
    var body = new URLSearchParams({ action: "applied", raw: raw, applied: makeApplied ? "1" : "0" });
    fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "update failed");
        setApplied(tr, makeApplied, makeApplied ? "just now" : null);
        applyRowFilter();
      })
      .catch(function (err) {
        console.error("applied toggle failed", err);
        window.alert("Couldn't update the applied status — try again.");
      });
  }

  function deleteRow(tr) {
    var raw = tr.getAttribute("data-raw");
    if (!window.confirm('Remove "' + raw + '" from the cross-reference list? This can\'t be undone.')) return;
    var body = new URLSearchParams({ action: "delete", raw: raw });
    fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "delete failed");
        selected.delete(raw);
        tr.remove();
        updateStats();
        updateBulkBar();
      })
      .catch(function (err) {
        console.error("delete failed", err);
        window.alert("Couldn't remove that row — try again.");
      });
  }

  tbody.addEventListener("input", function (e) {
    if (!e.target.classList.contains("standardInput")) return;
    var tr = e.target.closest("tr");
    var raw = tr.getAttribute("data-raw");
    var val = e.target.value;
    e.target.classList.remove("saved", "save-error");
    setStatus(tr, val.trim() !== "");
    updateStats();
    applyRowFilter();
    if (saveTimers.has(raw)) clearTimeout(saveTimers.get(raw));
    saveTimers.set(raw, setTimeout(function () { saveOne(raw, val, e.target); }, 600));
  });
  tbody.addEventListener(
    "blur",
    function (e) {
      if (!e.target.classList.contains("standardInput")) return;
      var tr = e.target.closest("tr");
      var raw = tr.getAttribute("data-raw");
      if (saveTimers.has(raw)) { clearTimeout(saveTimers.get(raw)); saveTimers.delete(raw); }
      saveOne(raw, e.target.value, e.target);
      setTimeout(applyRowFilter, 250);   // the row was kept while it was typed in; now it can leave the view
    },
    true
  );

  tbody.addEventListener("change", function (e) {
    if (e.target.classList.contains("rowcheck")) {
      var raw = e.target.closest("tr").getAttribute("data-raw");
      if (e.target.checked) selected.add(raw); else selected.delete(raw);
      updateBulkBar();
      return;
    }
    if (e.target.classList.contains("supplierTypeSelect")) {
      var tr = e.target.closest("tr");
      saveSupplierType(tr.getAttribute("data-raw"), e.target.value, e.target);
      applyRowFilter();
    }
  });

  function saveSupplierType(raw, value, selectEl) {
    var body = new URLSearchParams({ action: "supplierType", raw: raw, supplierType: value });
    fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body.toString() })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || "save failed");
        if (selectEl && selectEl.isConnected) {
          selectEl.classList.add("saved");
          setTimeout(function () { selectEl.classList.remove("saved"); }, 900);
        }
      })
      .catch(function (err) {
        console.error("supplier type save failed", err);
        if (selectEl && selectEl.isConnected) selectEl.classList.add("save-error");
      });
  }

  tbody.addEventListener("click", function (e) {
    var appliedBtn = e.target.closest(".xref-applied-toggle");
    if (appliedBtn) {
      var tr = appliedBtn.closest("tr");
      var makeApplied = appliedBtn.getAttribute("data-applied") === "0"; // button shows the ACTION, not current state
      toggleApplied(tr, makeApplied);
      return;
    }
    var removeBtn = e.target.closest(".xref-remove-btn");
    if (removeBtn) {
      deleteRow(removeBtn.closest("tr"));
    }
  });

  function updateBulkBar() {
    bulkCount.textContent = selected.size;
    bulkBar.classList.toggle("show", selected.size > 0);
  }

  selectAllBox.addEventListener("change", function () {
    tbody.querySelectorAll("tr").forEach(function (tr) {
      var visible = tr.style.display !== "none";
      var box = tr.querySelector(".rowcheck");
      var raw = tr.getAttribute("data-raw");
      if (!visible) return;
      box.checked = selectAllBox.checked;
      if (selectAllBox.checked) selected.add(raw); else selected.delete(raw);
    });
    updateBulkBar();
  });

  document.getElementById("bulkApplyBtn").addEventListener("click", function () {
    var val = bulkInput.value.trim();
    if (!val || selected.size === 0) return;
    var targets = Array.from(selected);
    var pending = targets.length;
    targets.forEach(function (raw) {
      var tr = tbody.querySelector('tr[data-raw="' + CSS.escape(raw) + '"]');
      var input = tr ? tr.querySelector(".standardInput") : null;
      if (input) { input.value = val; setStatus(tr, true); }
      saveOne(raw, val, input);
    });
    updateStats();
    applyRowFilter();
    bulkInput.value = "";
    selected.clear();
    tbody.querySelectorAll(".rowcheck").forEach(function (b) { b.checked = false; });
    selectAllBox.checked = false;
    updateBulkBar();
  });
  document.getElementById("bulkClearBtn").addEventListener("click", function () {
    selected.clear();
    tbody.querySelectorAll(".rowcheck").forEach(function (b) { b.checked = false; });
    selectAllBox.checked = false;
    updateBulkBar();
  });

  document.getElementById("addRowBtn").addEventListener("click", function () {
    var raw = window.prompt("Raw location as it appears in the fuel detail import:");
    if (!raw || !raw.trim()) return;
    raw = raw.trim().toUpperCase();
    if (tbody.querySelector('tr[data-raw="' + CSS.escape(raw) + '"]')) {
      window.alert("That raw name is already in the list.");
      return;
    }
    saveOne(raw, "", null);
    var tr = document.createElement("tr");
    tr.setAttribute("data-raw", raw);
    tr.setAttribute("data-applied", "0");
    tr.setAttribute("data-last-reported", "");
    tr.setAttribute("data-applied-date", "");
    tr.innerHTML =
      '<td class="xref-check"><input type="checkbox" class="rowcheck"></td>' +
      '<td class="xref-raw"><span class="xref-swatch"></span>' + raw.replace(/[&<>"]/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]; }) + "</td>" +
      '<td class="xref-last-reported"><span class="xref-never">Never</span></td>' + // added by hand -- no fuel detail rows yet
      '<td class="xref-standard"><input type="text" class="standardInput" value="" placeholder="Enter standard name…"></td>' +
      '<td class="xref-supplier"><select class="supplierTypeSelect"><option value="" selected>&mdash;</option><option value="Internal">Internal</option><option value="External">External</option></select></td>' +
      '<td class="xref-status"><span class="pill pill-nodata"><span class="pill-dot"></span>Unmapped</span></td>' +
      '<td class="xref-applied-cell"><button type="button" class="xref-applied-toggle" data-applied="0" style="display:none;">Mark applied</button></td>' +
      '<td class="xref-remove-cell"><button type="button" class="xref-remove-btn" title="No matching data in FuelDetail -- safe to remove.">Remove</button></td>';
    tbody.appendChild(tr);
    updateStats();
    applyRowFilter();
  });

  function matchesStatusFilter(tr) {
    var mapped = tr.querySelector(".standardInput").value.trim() !== "";
    var applied = tr.getAttribute("data-applied") === "1";
    switch (statusFilter) {
      case "unmapped": return !mapped;
      case "mapped": return mapped && !applied; // mapped but not yet exported/applied
      case "applied": return applied;
      default: return true; // "all"
    }
  }
  function matchesSupplierFilter(tr) {
    var val = tr.querySelector(".supplierTypeSelect").value;
    switch (supplierFilter) {
      case "Internal": return val === "Internal";
      case "External": return val === "External";
      case "unset": return val === "";
      default: return true; // "all"
    }
  }
  function applyRowFilter() {
    var q = searchInput.value.trim().toUpperCase();
    tbody.querySelectorAll("tr").forEach(function (tr) {
      var raw = tr.getAttribute("data-raw").toUpperCase();
      var std = tr.querySelector(".standardInput").value.toUpperCase();
      var matchesSearch = !q || raw.indexOf(q) !== -1 || std.indexOf(q) !== -1;
      var typing = document.activeElement && document.activeElement.classList.contains("standardInput") && tr.contains(document.activeElement);   // never hide the row being typed in
      tr.style.display = (typing || (matchesSearch && matchesStatusFilter(tr) && matchesSupplierFilter(tr))) ? "" : "none";
    });
    updateStats();
  }
  searchInput.addEventListener("input", applyRowFilter);
  statusFilterSeg.addEventListener("click", function (e) {
    var btn = e.target.closest("button");
    if (!btn) return;
    [...statusFilterSeg.children].forEach(function (b) { b.classList.remove("active"); });
    btn.classList.add("active");
    statusFilter = btn.dataset.filter;
    applyRowFilter();
  });
  supplierFilterSeg.addEventListener("click", function (e) {
    var btn = e.target.closest("button");
    if (!btn) return;
    [...supplierFilterSeg.children].forEach(function (b) { b.classList.remove("active"); });
    btn.classList.add("active");
    supplierFilter = btn.dataset.supplierFilter;
    applyRowFilter();
  });
  applyRowFilter(); // apply the default "Unmapped" filter on load

  // ---- Column sorting -- reorders the actual <tr> elements in place, so filtering,
  // event delegation, and everything else above keeps working unchanged. ----
  var xrefThead = document.querySelector("#xrefTable thead");
  var xrefSort = { key: null, dir: "asc" };
  function xrefSortValue(tr, key) {
    switch (key) {
      case "raw": return tr.getAttribute("data-raw") || "";
      case "lastReported": return tr.getAttribute("data-last-reported") || "";
      case "standard": return tr.querySelector(".standardInput").value || "";
      case "supplierType": return tr.querySelector(".supplierTypeSelect").value || "";
      case "status": return tr.querySelector(".standardInput").value.trim() !== "" ? 1 : 0;
      case "applied": return tr.getAttribute("data-applied-date") || "";
      default: return "";
    }
  }
  function compareXrefRows(a, b, key, dir) {
    var va = xrefSortValue(a, key), vb = xrefSortValue(b, key);
    var cmp;
    if (typeof va === "number" && typeof vb === "number") cmp = va - vb;
    else cmp = String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: "base" });
    return dir === "asc" ? cmp : -cmp;
  }
  function markSortedHeader() {
    xrefThead.querySelectorAll("th[data-sort]").forEach(function (th) {
      th.classList.remove("sorted", "asc");
      if (th.dataset.sort === xrefSort.key) {
        th.classList.add("sorted");
        if (xrefSort.dir === "asc") th.classList.add("asc");
      }
    });
  }
  xrefThead.addEventListener("click", function (e) {
    var th = e.target.closest("th[data-sort]");
    if (!th) return;
    var key = th.dataset.sort;
    if (xrefSort.key === key) xrefSort.dir = xrefSort.dir === "asc" ? "desc" : "asc";
    else { xrefSort.key = key; xrefSort.dir = "asc"; }
    var rows = Array.prototype.slice.call(tbody.querySelectorAll("tr"));
    rows.sort(function (a, b) { return compareXrefRows(a, b, key, xrefSort.dir); });
    rows.forEach(function (tr) { tbody.appendChild(tr); });
    markSortedHeader();
  });
})();
</script>

<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
