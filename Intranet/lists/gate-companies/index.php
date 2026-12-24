<?php
$pageTitle = 'Company Cross-Reference';
require __DIR__ . '/../../includes/functions.php';
require_page_access('gate-xref');
$pdo = get_pdo(); // report_ro -- this page only READS through here; writes go through
                   // company-xref-save.php's separate gate_editor connection.

// Every raw Company value ever logged in GateData, unioned with every RawName already
// in the cross-reference table (covers names seeded or added by hand that haven't shown
// up in an import yet), so nothing already reviewed silently drops off the list.
$raw = $pdo->query("
    SELECT RawName FROM (
        SELECT DISTINCT Company AS RawName FROM dbo.GateData WHERE Company IS NOT NULL AND Company <> ''
        UNION
        SELECT RawName FROM dbo.GateCompanyXref
    ) AS Combined
    ORDER BY RawName
")->fetchAll(PDO::FETCH_COLUMN);

$xrefRows = $pdo->query("SELECT RawName, StandardName, AppliedDate FROM dbo.GateCompanyXref")->fetchAll();
$xrefMap = [];
foreach ($xrefRows as $r) {
    $xrefMap[$r['RawName']] = ['standard' => $r['StandardName'], 'applied' => $r['AppliedDate']];
}

// Most recent date each raw name actually shows up in the gate log, so a stale/renamed
// name is easy to spot. Reads from both In_* and Out_* -- same data-quality gap as the
// Gate Activity report (In_DateTime/Out_DateTime are often null even when the Date+Time
// columns are populated), unioned per side rather than combined per row since we only need
// a per-company max, not a matched in/out pair.
$lastReportedRows = $pdo->query("
    SELECT Company AS RawName, MAX(EventDate) AS LastReported
    FROM (
        SELECT Company,
            COALESCE(
                In_DateTime,
                CASE WHEN In_Date IS NOT NULL AND In_Time LIKE '[0-2][0-9]:[0-5][0-9]'
                    THEN CAST(CONVERT(varchar(10), In_Date, 120) + ' ' + In_Time AS DATETIME)
                    ELSE In_Date
                END
            ) AS EventDate
        FROM dbo.GateData
        WHERE Company IS NOT NULL AND Company <> ''
        UNION ALL
        SELECT Company,
            COALESCE(
                Out_DateTime,
                CASE WHEN Out_Date IS NOT NULL AND Out_Time LIKE '[0-2][0-9]:[0-5][0-9]'
                    THEN CAST(CONVERT(varchar(10), Out_Date, 120) + ' ' + Out_Time AS DATETIME)
                    ELSE Out_Date
                END
            ) AS EventDate
        FROM dbo.GateData
        WHERE Company IS NOT NULL AND Company <> ''
    ) AS Events
    WHERE EventDate IS NOT NULL
    GROUP BY Company
")->fetchAll();
$lastReportedMap = [];
foreach ($lastReportedRows as $r) {
    $lastReportedMap[$r['RawName']] = $r['LastReported'];
}

$companies = array_map(function ($rawName) use ($xrefMap, $lastReportedMap) {
    $entry = $xrefMap[$rawName] ?? ['standard' => '', 'applied' => null];
    return [
        'raw' => $rawName,
        'standard' => $entry['standard'] ?? '',
        'applied' => $entry['applied'],
        'lastReported' => $lastReportedMap[$rawName] ?? null,
    ];
}, $raw);

$total = count($companies);
$mapped = count(array_filter($companies, fn($c) => trim((string)$c['standard']) !== ''));
$applied = count(array_filter($companies, fn($c) => $c['applied'] !== null));

$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Gate Companies';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('gate-xref');
ob_start(); ?>
<label class="xref-search"><input type="text" id="searchInput" placeholder="Filter by raw or standard name&hellip;" autocomplete="off" style="width:240px"></label>
<button type="button" id="addRowBtn">+ Add name</button>
<a href="<?= h(BASE_URL) ?>/lists/gate-companies/export-sql.php" class="xref-export btn" title="Download a .sql script that applies every mapped, not-yet-applied standard name below onto dbo.GateData.Company, and marks those rows Applied" style="display:inline-flex;align-items:center;text-decoration:none">Export SQL&hellip;</a>
<?php lists_head('Gate companies', ob_get_clean(), ''); ?>
<style>
#lxStats .stat { cursor: pointer; }
#statusFilterSeg { display: none !important; }   /* the pills above already filter by these (a click on a pill sets it); the buttons stay in the page only because the script drives them */#xrefTable { width: 100%; }
#xrefTable td, #xrefTable th, #xrefTable .xref-raw, #xrefTable .xref-last-reported, #xrefTable .xref-standard input, #xrefTable .pill, #xrefTable .xref-applied-toggle { font-family: Helvetica, Arial, sans-serif !important; font-size: 12px !important; }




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
</div>

<div class="xref-bulkbar" id="bulkBar">
    <span><strong id="bulkCount">0</strong> selected</span>
    <input type="text" id="bulkInput" placeholder="Standard name to apply…">
    <button type="button" id="bulkApplyBtn" class="xref-primary">Apply to selected</button>
    <button type="button" id="bulkSameBtn" title="Gives each ticked row its own raw name as the standard name. Rows that already have a standard name are left alone.">Same as raw</button>
    <button type="button" id="bulkClearBtn">Clear</button>
</div>

<?php if ($total === 0): ?>
    <p class="empty">No carrier names yet — they'll appear here once GateData has rows, or use "+ Add name" to seed one by hand.</p>
<?php else: ?>
<div class="lx-scroll">
<table class="report-table xref-table dt" id="xrefTable">
    <thead>
        <tr>
            <th class="xref-check"><input type="checkbox" id="selectAll"></th>
            <th class="sortable" data-sort="raw">Raw name (gate log)</th>
            <th class="sortable" data-sort="lastReported">Last reported</th>
            <th class="sortable" data-sort="standard">Standard name</th>
            <th class="sortable" data-sort="status">Status</th>
            <th class="sortable" data-sort="applied">Applied</th>
            <th></th>
        </tr>
    </thead>
    <tbody id="xrefBody">
        <?php foreach ($companies as $c):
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
                    <span title="<?= h(format_dt($c['lastReported'])) ?>"><?= h(date('M j, Y', strtotime((string)$c['lastReported']))) ?></span>
                <?php else: ?>
                    <span class="xref-never">Never</span>
                <?php endif; ?>
            </td>
            <td class="xref-standard"><input type="text" class="standardInput" value="<?= h($c['standard']) ?>" placeholder="Enter standard name…"></td>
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
                    <button type="button" class="xref-remove-btn" title="No matching data in GateData -- safe to remove.">Remove</button>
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
  var SAVE_URL = <?= json_encode(BASE_URL . '/lists/gate-companies/save.php') ?>;

  var tbody = document.getElementById("xrefBody");
  var searchInput = document.getElementById("searchInput");
  var statusFilterSeg = document.getElementById("statusFilterSeg");
  var statusFilter = "unmapped"; // opens focused on what's left to do; see applyRowFilter()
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

  function updateStats() {   // counts bar: each tile is a quick filter (a click clears the search and sets the status filter; the lit tile goes back to All)
    var rows = tbody.querySelectorAll("tr");
    var total = rows.length, mapped = 0, applied = 0, pending = 0;
    rows.forEach(function (tr) {
      var m = tr.querySelector(".standardInput").value.trim() !== "", a = tr.getAttribute("data-applied") === "1";
      if (m) mapped++; if (a) applied++; if (m && !a) pending++;
    });
    var tiles = [["Total", total, "all"], ["Unmapped", total - mapped, "unmapped"], ["Mapped, not applied", pending, "mapped"], ["Applied", applied, "applied"]];
    document.getElementById("lxStats").innerHTML = tiles.map(function (t) {
      var on = statusFilter === t[2] && !searchInput.value.trim();
      return '<div class="stat' + (on ? " on" : "") + '" data-f="' + t[2] + '" title="Click to filter"><div class="k">' + t[0] + '</div><div class="v">' + Number(t[1]).toLocaleString() + "</div></div>";
    }).join("");
  }
  document.getElementById("lxStats").addEventListener("click", function (e) {
    var t = e.target.closest(".stat"); if (!t) return;
    var f = t.getAttribute("data-f"), was = t.classList.contains("on");
    searchInput.value = "";
    statusFilter = was ? "all" : f;
    [...statusFilterSeg.children].forEach(function (b) { b.classList.toggle("active", b.dataset.filter === statusFilter); });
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

  // A row is safe to remove once there's no actual gate-log data behind the raw name --
  // an orphaned, renamed-away, or hand-added entry. Applied status doesn't block this:
  // once a rename has fully rolled through GateData, the raw name legitimately shows
  // "Never" too, and this is how those get cleaned up. Re-checked whenever Applied
  // changes, though Last Reported itself only changes on a fresh page load.
  function updateRemoveCell(tr) {
    var cell = tr.querySelector(".xref-remove-cell");
    if (!cell) return;
    var neverReported = !tr.getAttribute("data-last-reported");
    cell.innerHTML = neverReported
      ? '<button type="button" class="xref-remove-btn" title="No matching data in GateData -- safe to remove.">Remove</button>'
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
        // company-xref-save.php) since the applied mapping no longer matches what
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
    if (!e.target.classList.contains("rowcheck")) return;
    var raw = e.target.closest("tr").getAttribute("data-raw");
    if (e.target.checked) selected.add(raw); else selected.delete(raw);
    updateBulkBar();
  });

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
  // Same as raw: each ticked row without a standard name gets its own raw name. One at a time, and a row only counts as
  // mapped once it is saved, so one that fails stays in view, still ticked.
  document.getElementById("bulkSameBtn").addEventListener("click", function () {
    var btn = this, todo = [], had = 0, failed = 0;
    function untick(tr, raw) { selected.delete(raw); tr.querySelector(".rowcheck").checked = false; }
    selected.forEach(function (raw) {
      var tr = tbody.querySelector('tr[data-raw="' + CSS.escape(raw) + '"]'); if (!tr) return;
      if (tr.querySelector(".standardInput").value.trim() !== "") { had++; untick(tr, raw); } else todo.push(tr);
    });
    var total = todo.length;
    if (!total) { updateBulkBar(); window.alert("Every ticked row already has a standard name, so nothing was changed."); return; }
    if (!window.confirm("Use the raw name as the standard name for " + total + (total === 1 ? " row?" : " rows?") + (had ? "\n\n" + had + " ticked " + (had === 1 ? "row already has a standard name and is" : "rows already have a standard name and are") + " left alone." : ""))) { updateBulkBar(); return; }
    btn.disabled = true;
    function next() {
      var tr = todo.shift();
      if (!tr) {
        btn.disabled = false; btn.textContent = "Same as raw"; selectAllBox.checked = false; applyRowFilter(); updateBulkBar();
        if (failed) window.alert(failed + " of " + total + " could not be saved. They are still ticked, so you can try again.");
        return;
      }
      var raw = tr.getAttribute("data-raw"), input = tr.querySelector(".standardInput");
      btn.textContent = "Saving " + (total - todo.length) + " of " + total;
      fetch(SAVE_URL, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: new URLSearchParams({ raw: raw, standard: raw }).toString() })
        .then(function (res) { return res.json().then(function (j) { if (!res.ok || !j || !j.success) throw new Error((j && j.error) || "save failed"); }); })
        .then(function () { input.value = raw; input.classList.remove("save-error"); setStatus(tr, true); untick(tr, raw); })
        .catch(function (err) { console.error("save failed", err); failed++; input.classList.add("save-error"); })
        .then(next);
    }
    next();
  });
  document.getElementById("bulkClearBtn").addEventListener("click", function () {
    selected.clear();
    tbody.querySelectorAll(".rowcheck").forEach(function (b) { b.checked = false; });
    selectAllBox.checked = false;
    updateBulkBar();
  });

  document.getElementById("addRowBtn").addEventListener("click", function () {
    var raw = window.prompt("Raw name as it appears in the gate logs:");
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
      '<td class="xref-last-reported"><span class="xref-never">Never</span></td>' + // added by hand -- no gate log rows yet
      '<td class="xref-standard"><input type="text" class="standardInput" value="" placeholder="Enter standard name…"></td>' +
      '<td class="xref-status"><span class="pill pill-nodata"><span class="pill-dot"></span>Unmapped</span></td>' +
      '<td class="xref-applied-cell"><button type="button" class="xref-applied-toggle" data-applied="0" style="display:none;">Mark applied</button></td>' +
      '<td class="xref-remove-cell"><button type="button" class="xref-remove-btn" title="No matching data in GateData -- safe to remove.">Remove</button></td>';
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
  function applyRowFilter() {
    var q = searchInput.value.trim().toUpperCase();
    tbody.querySelectorAll("tr").forEach(function (tr) {
      var raw = tr.getAttribute("data-raw").toUpperCase();
      var std = tr.querySelector(".standardInput").value.toUpperCase();
      var matchesSearch = !q || raw.indexOf(q) !== -1 || std.indexOf(q) !== -1;
      var typing = document.activeElement && document.activeElement.classList.contains("standardInput") && tr.contains(document.activeElement);   // never hide the row being typed in
      tr.style.display = (typing || (matchesSearch && matchesStatusFilter(tr))) ? "" : "none";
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
