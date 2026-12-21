<?php
/**
 * The Lists section's shell: the same blue menu, title card and tiles as the Fuel and Customer Rates pages, with the lists grouped (Places, Names, People, Payroll, Assets).
 * A list page calls lists_shell_start('<page key>') right after includes/header.php, lists_head('Title', $controls) for the white title card (it adds the Export to Excel button),
 * and lists_shell_end() before includes/footer.php. The Overview (/lists/) uses the same menu. The lists are defined once, here.
 */
require_once __DIR__ . '/fuel-shell.php';

/** key (the page key the list's own page checks), label, group, path, short description, icon paths */
function lists_defs(): array {
    return [
        ['telematics-locations',       'Locations',         'Places',  '/lists/locations/',        'Customers, origins, yards and terminals as one place list, with their GPS names and geofences.', '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>'],
        ['fuel-location-xref',         'Fuel locations',    'Names',   '/lists/fuel-locations/',   'Standard names for fuel purchase locations, matched to the names in the fuel files.', '<path d="M3 22h12"/><path d="M4 22V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v18"/><path d="M4 10h8"/>'],
        ['gate-xref',                  'Gate companies',    'Names',   '/lists/gate-companies/',   'Standard names for carriers in the gate log.', '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>'],
        ['it-drivers',                 'Drivers',           'People',  '/lists/driver-assets/',    'The driver list.', '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>'],
        ['utilization-service-map',    'Service driver IDs','People',  '/lists/service-drivers/',  'Matching invoice names to TMW and PeopleNet drivers.', '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>'],
        ['payroll-codes',              'Codes',             'Payroll', '/lists/payroll-codes/',    'The plain-English name beside each Paymate pay code and deduction code.', '<path d="M4 6h16M4 12h16M4 18h10"/>'],
        ['days-off-reasons',           'Days-off reasons',  'Payroll', '/lists/days-off-reasons/', 'The reasons offered on the driver days-off calendar.', '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>'],
        ['fuel-vehicles',              'Vehicles',          'Assets',  '/lists/vehicles/',         'One row per vehicle: tank sizes, in-service and terminated dates, status.', '<rect x="2" y="7" width="13" height="9" rx="1"/><path d="M15 10h4l3 3v3h-7"/><circle cx="7" cy="18" r="2"/><circle cx="18" cy="18" r="2"/>'],
        ['fuel-card-register',         'Fuel cards',        'Assets',  '/lists/fuel-cards/',       'The fuel card register: who holds each card, which truck, its status, and what needs attention.', '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>'],
        ['maintenance-trailers',       'Trailers',          'Assets',  '/lists/trailers/',         'One row per trailer.', '<rect x="2" y="6" width="20" height="10" rx="1"/><circle cx="7" cy="19" r="2"/><circle cx="17" cy="19" r="2"/>'],
        ['maintenance-missing-assets', 'Missing assets',    'Assets',  '/lists/missing-assets/',   'Units in the maintenance data that are not in the asset lists.', '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/>'],
    ];
}
/** the lists this person may open (they need all of the list's own page permission) */
function lists_visible(): array {
    $out = [];
    foreach (lists_defs() as $d) if (user_can_access_page($d[0])) $out[] = $d;
    return $out;
}
/** the menu: Overview, then the lists under their group headings (a heading is an item whose key is "-") */
function lists_menu(): array {
    $m = [['lists-home', 'Overview', BASE_URL . '/lists/', '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>']];
    $g = null;
    foreach (lists_visible() as $d) {
        if ($d[2] !== $g) { $g = $d[2]; $m[] = ['-', $g, '', '']; }
        $m[] = [$d[0], $d[1], BASE_URL . $d[3], $d[5]];
    }
    return $m;
}
function lists_shell_start(string $on): void {
    // the same look every list had in the old tab page: one control height, compact tables, a light header row
    echo '<style>
.dc-grp { font: 700 9px/1 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; text-transform: uppercase; letter-spacing: .08em; opacity: .65; padding: 12px 10px 4px; }
.fx-stack input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]), .fx-stack select { height: 30px; box-sizing: border-box; font-size: 13px; padding: 0 10px; border: 1px solid #b9c7da; border-radius: 6px; background-color: #fff; color: #1f2937; box-shadow: none; }
.fx-stack select { -webkit-appearance: none; appearance: none; background-image: url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'12\' height=\'12\' viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'%234a5a70\' stroke-width=\'3\' stroke-linecap=\'round\' stroke-linejoin=\'round\'%3E%3Cpath d=\'M6 9l6 6 6-6\'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 9px center; background-size: 12px; padding-right: 30px; cursor: pointer; }
.fx-stack td input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]), .fx-stack td select { height: 22px; font-size: 12px; padding-top: 0; padding-bottom: 0; }
.fx-stack td select { padding-right: 26px; }
.fx-stack button, .fx-stack .btn { height: 30px; box-sizing: border-box; font-size: 13px; padding: 0 12px; border: 1px solid #b9c7da; border-radius: 6px; background-color: #fff; color: #1f2937; box-shadow: none; cursor: pointer; }
.fx-stack td button, .fx-stack td .btn { height: 22px; font-size: 12px; padding: 0 8px; }
.fx-stack .dbx-head input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]), .fx-stack .dbx-head select, .fx-stack .dbx-head button, .fx-stack .dbx-head .btn { height: 26px; font-size: 12px; }
/* stat pills: the same size, spacing and equal columns as the Fuel pages (they set this per page; here it is for every list) */
.dc-main .fx-stack > .stat-bar { margin: 0 !important; display: grid !important; grid-auto-flow: column !important; grid-auto-columns: minmax(0, 1fr) !important; grid-template-columns: none !important; gap: 6px !important; }
.dc-main .fx-stack > .stat-bar .stat { padding: 3px 8px 4px !important; height: auto !important; min-height: 0 !important; overflow: visible !important; }
.dc-main .fx-stack > .stat-bar .stat .k { white-space: nowrap !important; font-size: 9.5px !important; letter-spacing: .03em !important; overflow: hidden; text-overflow: ellipsis; }
.dc-main .fx-stack > .stat-bar .stat .v { font-size: 17px !important; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
@media (max-width: 1500px) { .dc-main .fx-stack > .stat-bar { grid-auto-flow: row !important; grid-auto-columns: auto !important; grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)) !important; } .dc-main .fx-stack > .stat-bar .stat .v { font-size: 20px !important; } }
.fx-stack .dbx-head .dbx-ctl select { padding-right: 28px; min-width: 112px; } .fx-stack .dbx-head .lx-btn { white-space: nowrap; }
.fx-stack .dbx-head .lx-btn { font-weight: 600; padding: 0 10px; color: var(--accent, #2b5d8a); border-color: var(--line, #e1e6ef); background: var(--panel, #fff); } .fx-stack .dbx-head .lx-btn:hover { border-color: var(--accent, #2b5d8a); }
.fx-stack [class*=-seg], .fx-stack .seg { display: inline-flex; align-items: stretch; height: 30px; box-sizing: border-box; border: 1px solid #b9c7da; border-radius: 6px; overflow: hidden; background: #fff; padding: 0; margin: 0; }
.fx-stack [class*=-seg] > button, .fx-stack .seg > button { height: 100%; border: 0; border-radius: 0; border-right: 1px solid #d5dde9; display: inline-flex; align-items: center; line-height: 1; padding: 0 12px; background: #fff; color: #1f2937; } .fx-stack [class*=-seg] > button:last-child, .fx-stack .seg > button:last-child { border-right: 0; }
.fx-stack [class*=-seg] > button.active, .fx-stack .seg > button.active { background: #2e6db4; color: #fff; font-weight: 600; }
.fx-stack .xref-bulkbar { display: none; flex-wrap: wrap; gap: 8px; align-items: center; flex: none; } .fx-stack button.xref-primary, .fx-stack button.fp-primary { background: #2e6db4; color: #fff; border-color: #2e6db4; }
.fx-stack table { font-size: 12px; border-collapse: collapse; background: #fff; }
.fx-stack th { background: #e6edf6; color: #1f2937; font-size: 12px; font-weight: 600; text-transform: none; letter-spacing: 0; text-align: left; height: 30px; box-sizing: border-box; padding: 0 6px; vertical-align: middle; white-space: nowrap; border-bottom: 1px solid #e2e7ef; line-height: 1.25; position: sticky; top: 0; z-index: 1; }
.fx-stack td { padding: 1px 6px; font-size: 12px; line-height: 1.25; border-bottom: 1px solid #e2e7ef; vertical-align: middle; color: #1f2937; }
.fx-stack tbody tr, .fx-stack tbody tr:nth-child(odd), .fx-stack tbody tr:nth-child(even) { background: #fff; height: auto; } .fx-stack tbody tr:hover { background: #f3f7fc; }
.fx-stack table input[type=checkbox] { width: 16px; height: 16px; margin: 0; cursor: pointer; vertical-align: middle; }
.fx-stack th:not(:empty):not(:has(input[type=checkbox])) { cursor: pointer; user-select: none; } .fx-stack th:not(:empty):not(:has(input[type=checkbox])):hover { text-decoration: underline; }
.fx-stack .page, .fx-stack main.page { max-width: none; width: auto; margin: 0; padding: 0; }
.fx-stack .status-strip { margin: 0 0 6px; padding: 6px 12px; } .fx-stack .xref-toolbar { margin-bottom: 6px; gap: 8px; align-items: center; } .fx-stack .xref-bulkbar { margin-bottom: 6px; } .fx-stack .xref-bulkbar.show { display: flex; }   /* shown only while rows are ticked (the page script sets .show) */
.fx-stack .stat-bar { margin: 0; }
.fx-stack .fp-toolbar { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin: 0 0 8px; flex: none; }
.fx-card .table-fill, .fx-card .table-scroll { margin-left: 0; margin-right: 0; }
.fx-stack > .fx-card.lx-card { display: flex; flex-direction: column; overflow: hidden; min-height: 0; } .lx-scroll { flex: 1 1 auto; min-height: 0; overflow: auto; } .lx-scroll > table { width: 100%; } .lx-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 0 0 8px; flex: none; } .lx-msg { min-height: 18px; font-size: 13px; flex: none; } .lx-msg.err { color: #b23a2e; } .lx-msg.ok { color: #2c6e46; }
.lx-m { position: fixed; inset: 0; background: rgba(20,30,45,.45); z-index: 9000; display: none; align-items: center; justify-content: center; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; } .lx-m.on { display: flex; }
.lx-m .bx { background: #fff; border-radius: 10px; width: min(460px, 92vw); max-height: 84vh; display: flex; flex-direction: column; box-shadow: 0 10px 40px rgba(0,0,0,.35); } .lx-m h3 { margin: 0; padding: 14px 18px 4px; font-size: 16px; } .lx-m .sub { padding: 0 18px 8px; color: #5d6b82; font-size: 12.5px; }
.lx-m .qa { padding: 0 18px 6px; font-size: 12.5px; } .lx-m .qa a { color: #2e6db4; cursor: pointer; margin-right: 12px; } .lx-m .fl { overflow: auto; padding: 4px 18px; border-top: 1px solid #e4e8ee; border-bottom: 1px solid #e4e8ee; } .lx-m .fl label { display: block; padding: 3px 0; font-size: 13px; }
.lx-m .ft { display: flex; justify-content: flex-end; gap: 8px; padding: 12px 18px; } .lx-m .ft .go { background: #2e6db4; color: #fff; border-color: #2e6db4; }
</style>';
    fuel_shell_start($on, lists_menu(), 'Lists', '<path d="M4 6h16M4 12h16M4 18h10"/>');
}
/** the white title card; the Export to Excel button sits with the page's own controls */
function lists_head(string $title, string $controls = '', string $sub = '', bool $export = true): void {
    $x = $export ? '<button type="button" class="lx-btn" id="lxBtn" title="Save the table below as an Excel file, ticking the fields you want">Export to Excel</button>' : '';
    fuel_shell_head($title, '<div class="dbx-ctl">' . $controls . $x . '</div>', $sub);
}
/** closes the page: the Export to Excel box and its script, then the shell */
function lists_shell_end(): void {
    echo '<div class="lx-m" id="lxM"><div class="bx"><h3>Export to Excel</h3><div class="sub" id="lxSub"></div><div class="qa"><a id="lxAll">Select all</a><a id="lxNone">Clear</a></div><div class="fl" id="lxFl"></div><div class="ft"><button type="button" id="lxCancel">Cancel</button><button type="button" class="go" id="lxGo">Export</button></div></div></div>';
    echo '<script>(function () {
  var b = document.getElementById("lxBtn"); if (!b) return;
  var M = document.getElementById("lxM"), FL = document.getElementById("lxFl"), cols = [], rows = [], name = "List";
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;" }[c]; }); }
  function grab() {   // the biggest table on the page, only the rows left after its filters
    var best = null, bn = 0; Array.prototype.forEach.call(document.querySelectorAll(".fx-stack table"), function (t) { var n = t.tBodies.length ? t.tBodies[0].rows.length : 0; if (n > bn) { bn = n; best = t; } });
    if (!best || !best.tHead) return null;
    var cs = []; Array.prototype.slice.call(best.tHead.rows[best.tHead.rows.length - 1].cells).forEach(function (h, i) { var t = (h.innerText || h.textContent || "").replace(/[▲▼]/g, "").replace(/\s+/g, " ").trim(); if (t) cs.push({ i: i, name: t }); });
    var rs = []; Array.prototype.forEach.call(best.tBodies[0].rows, function (r) {
      if (r.style.display === "none" || r.hidden || (r.offsetParent === null && r.getClientRects().length === 0)) return;
      var o = []; cs.forEach(function (c) { var td = r.cells[c.i], v = ""; if (td) { var f = td.querySelector("select, input:not([type=checkbox])"); v = f ? (f.tagName === "SELECT" ? (f.options[f.selectedIndex] ? f.options[f.selectedIndex].text : "") : f.value) : (td.innerText || td.textContent || ""); v = String(v).replace(/\s+/g, " ").trim(); } o.push(v); }); rs.push(o);
    });
    return { cols: cs, rows: rs };
  }
  b.addEventListener("click", function () {
    var g = grab(); if (!g || !g.cols.length) { alert("There is no table on this page to export."); return; }
    cols = g.cols; rows = g.rows; var h = document.querySelector(".dbx-head h2"); name = h ? h.firstChild.textContent.replace(/\s+/g, " ").trim() : "List";
    document.getElementById("lxSub").textContent = name + " - " + rows.length + " rows (as filtered on the page). Tick the fields to include.";
    FL.innerHTML = cols.map(function (c, k) { return "<label><input type=\"checkbox\" data-k=\"" + k + "\" checked> " + esc(c.name) + "</label>"; }).join(""); M.classList.add("on");
  });
  function go() {
    var keep = Array.prototype.map.call(FL.querySelectorAll("input:checked"), function (c) { return +c.dataset.k; }); if (!keep.length) { alert("Tick at least one field."); return; }
    function run() {
      var aoa = [keep.map(function (k) { return cols[k].name; })];
      rows.forEach(function (r) { aoa.push(keep.map(function (k) { var v = r[k]; return /^-?(0|[1-9]\d{0,14})(\.\d+)?$/.test(v) ? parseFloat(v) : v; })); });
      var ws = XLSX.utils.aoa_to_sheet(aoa), wb = XLSX.utils.book_new(); ws["!cols"] = keep.map(function (k) { var w = cols[k].name.length; rows.slice(0, 200).forEach(function (r) { w = Math.max(w, String(r[k]).length); }); return { wch: Math.min(60, w + 2) }; });
      XLSX.utils.book_append_sheet(wb, ws, name.replace(/[\\\/?*\[\]:]/g, " ").slice(0, 31) || "List"); XLSX.writeFile(wb, name.replace(/[^\w -]+/g, "").trim().replace(/\s+/g, "-") + "-" + new Date().toISOString().slice(0, 10) + ".xlsx"); M.classList.remove("on");
    }
    if (window.XLSX) run(); else { var sc = document.createElement("script"); sc.src = "' . BASE_URL . '/assets/vendor/xlsx.full.min.js"; sc.onload = run; sc.onerror = function () { alert("Could not load the Excel library."); }; document.head.appendChild(sc); }
  }
  document.getElementById("lxGo").addEventListener("click", go); document.getElementById("lxCancel").addEventListener("click", function () { M.classList.remove("on"); }); M.addEventListener("click", function (e) { if (e.target === M) M.classList.remove("on"); });
  document.getElementById("lxAll").addEventListener("click", function () { Array.prototype.forEach.call(FL.querySelectorAll("input"), function (c) { c.checked = true; }); });
  document.getElementById("lxNone").addEventListener("click", function () { Array.prototype.forEach.call(FL.querySelectorAll("input"), function (c) { c.checked = false; }); });
})();</script>';
    fuel_shell_end();
}
