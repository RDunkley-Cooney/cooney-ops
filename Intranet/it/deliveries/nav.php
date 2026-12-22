<?php
require_once __DIR__ . '/../../includes/functions.php';   // a direct request for this file needs a login too
/**
 * Left-hand menu shared by every Data Check page. dc_start() goes right after <div class="pp-full"></div> (opens the layout and draws the menu),
 * dc_end() goes before the footer (closes it). dc_tabs() is kept so old calls do nothing.
 */
function dc_tabs(string $on): void { }
/**
 * dbo.vDataHealthCheckStatus counts every open item: also the ones cleared with a note (dbo.DataHealthNote) and the old ones of a disabled check.
 * Count them the way Data Health does: a disabled check has none, and a check whose items are all cleared gets the status Cleared.
 * Run it after the 90-second cache, so clearing an item shows at once.
 */
function dc_drop_cleared(PDO $pdo, array $checks): array {
    $clr = [];
    try {   // matched here, not in SQL, exactly as Data Health matches them
        $note = []; foreach ($pdo->query("SELECT CheckID, ItemType, ItemID, Message FROM dbo.DataHealthNote")->fetchAll(PDO::FETCH_ASSOC) as $r) $note[$r['CheckID'] . '|' . $r['ItemType'] . '|' . $r['ItemID'] . '|' . $r['Message']] = true;
        if ($note) foreach ($pdo->query("SELECT CheckID, ItemType, ItemID, Message FROM dbo.vDataHealthWorkList")->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($note[$r['CheckID'] . '|' . $r['ItemType'] . '|' . $r['ItemID'] . '|' . $r['Message']])) $clr[(string)$r['CheckID']] = ($clr[(string)$r['CheckID']] ?? 0) + 1;
    } catch (Throwable $e) { $clr = []; error_log('dc_drop_cleared: ' . $e->getMessage()); }   // no notes: count everything
    foreach ($checks as $i => $c) { $st = (string)($c['Status'] ?? ''); $n = $clr[(string)($c['CheckID'] ?? '')] ?? 0;
        if ($st === 'Disabled') { $checks[$i]['OpenItems'] = 0; continue; }
        if (!$n || $st !== 'Fired') continue;
        $checks[$i]['OpenItems'] = max(0, (int)($c['OpenItems'] ?? 0) - $n); if ($checks[$i]['OpenItems'] === 0) $checks[$i]['Status'] = 'Cleared'; }
    return $checks;
}
/** Sources that only get a row when something happens (a fuel drop), so a gap is normal. Whether their report arrives is checked on Feed status. */
function dc_event_source(string $feed): bool { $f = trim($feed); return strncasecmp($f, 'Tank delivery:', 14) === 0 || strcasecmp($f, 'Fuel: TankMonitor') === 0; }   // TankMonitor = the same drops in FuelTransaction
/**
 * Is each data source late? [source name => ['late' => bool, 'why' => text]] from the verdict of its own feed and of the file that fills it
 * (dbo.vFeedLastSeen: the agreed schedule plus the feed's history), so this page, Feed status and Data Health agree.
 * A source with no active feed is not in the list: the page goes by DC_SOURCE_DAYS.
 */
const DC_SOURCE_DAYS = 2;
function dc_source_verdicts(PDO $pdo): array {
    $out = [];
    try {
        $rows = $pdo->query("SELECT X.Match AS Feed, L.Health, L.Reason
              FROM dbo.FeedExpectation X JOIN dbo.vFeedLastSeen L ON L.ExpectID = X.ExpectID WHERE X.Active = 1 AND X.Kind = 'Data'
            UNION ALL
            SELECT C.Feed, L.Health, L.Reason
              FROM dbo.FeedFileCoverSource C JOIN dbo.FeedExpectation X ON X.Kind = 'File' AND X.Match = C.FileMatch AND X.TaskNumber = C.TaskNumber
              JOIN dbo.vFeedLastSeen L ON L.ExpectID = X.ExpectID WHERE X.Active = 1 AND C.Active = 1")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) { $k = strtolower(trim((string)$r['Feed'])); $late = in_array(trim((string)$r['Health']), ['Failed', 'Overdue', 'Behind'], true);
            if (!isset($out[$k])) $out[$k] = ['late' => false, 'why' => ''];
            if ($late) { $out[$k]['late'] = true; $out[$k]['why'] = trim($out[$k]['why'] . ' ' . (string)$r['Reason']); } }
    } catch (Throwable $e) { error_log('dc_source_verdicts: ' . $e->getMessage()); return []; }   // everything falls back to DC_SOURCE_DAYS
    return $out;
}
/** The verdict for one source; $age = days since its last data day. */
function dc_source_verdict(array $all, string $feed, ?int $age): array {
    $v = $all[strtolower(trim($feed))] ?? null;
    if ($v !== null) return $v;
    if (dc_event_source($feed)) return ['late' => false, 'why' => 'Only gets a row when fuel is delivered, so a gap is normal'];
    return ['late' => $age !== null && $age > DC_SOURCE_DAYS, 'why' => 'No schedule set up for this source: behind after ' . DC_SOURCE_DAYS . ' days'];
}
function dc_end(): void { if (!empty($GLOBALS['dc_open'])) {
    if (!empty($GLOBALS['dc_title'])) echo '<script>(function () { var c = document.querySelector(".dc-main header.ui-filters .controls"); if (!c || c.querySelector(".dc-title")) return; var h = document.createElement("h2"); h.className = "dc-title"; h.textContent = ' . json_encode($GLOBALS['dc_title']) . '; var w = document.createElement("div"); w.className = "dc-ttl"; c.insertBefore(w, c.firstChild); w.appendChild(h); var q = new URLSearchParams(location.search), ok = function (v) { return /^\\d{4}-\\d{2}-\\d{2}$/.test(v || "") ? new Date(v + "T12:00:00") : null; }, to = ok(q.get("to")) || ok(q.get("asof")) || new Date(), fr = ok(q.get("from")), f1 = function (d, y) { return d.toLocaleDateString("en-US", y ? { month: "short", day: "numeric", year: "numeric" } : { month: "short", day: "numeric" }); }, sm = document.createElement("small"); sm.className = "dc-date"; var upd = function () { var di = c.querySelectorAll("input[type=date]"), a = fr, b = to; if (di.length >= 2 && ok(di[0].value) && ok(di[1].value)) { a = ok(di[0].value); b = ok(di[1].value); } sm.textContent = a && a < b ? f1(a) + " to " + f1(b, 1) : b.toLocaleDateString("en-US", { weekday: "long", month: "short", day: "numeric" }); }; upd(); c.addEventListener("change", upd); window.addEventListener("load", upd); setTimeout(upd, 300); w.appendChild(sm); var gs = Array.prototype.slice.call(c.querySelectorAll(":scope > .control-group")), ds = gs.filter(function (g) { var l = g.querySelector(".control-group-label"); return g.querySelector("input[type=date]") || (l && /^(Period|From|Last file from|Date selections|Run history)$/i.test(l.textContent.trim())); }); ds.forEach(function (g) { g.classList.add("dc-dates"); }); (gs.filter(function (g) { return ds.indexOf(g) < 0; })[0] || ds[0] || w).classList.add("dc-right"); })();</script>';
    echo '</div></div>'; $GLOBALS['dc_open'] = false; } }
function dc_css(): void {
    echo '<style>
.dc-app{display:flex;flex-wrap:nowrap;align-items:stretch;min-height:calc(100vh - 120px);padding:8px 0 8px 0;margin-left:-4px;gap:0}
.dc-side{width:192px;flex:none;align-self:stretch;margin-top:8px;margin-bottom:13px;background:var(--navy,#12233d);color:#f2ede1;border:1px solid var(--line,#e1e6ef);border-radius:8px;box-shadow:0 1px 3px rgba(20,40,70,.08);padding:12px 10px;display:flex;flex-direction:column;gap:2px}
.dc-brand{display:flex;align-items:center;gap:10px;color:inherit;font-weight:700;font-size:15px;padding:2px 8px 14px}
.dc-brand i{width:28px;height:28px;border-radius:7px;background:var(--amber,#e8964a);display:flex;align-items:center;justify-content:center}
.dc-nav{display:flex;align-items:center;gap:10px;padding:9px 10px;border-radius:7px;color:inherit;text-decoration:none;font-weight:500;font-size:13px;border-left:3px solid transparent}
.dc-nav:hover{background:rgba(128,128,128,.16)}.dc-nav.on{background:rgba(128,128,128,.24);font-weight:700;border-left-color:var(--amber,#e8964a)}.dc-nav svg{width:17px;height:17px;flex:none;opacity:.9}
.dc-navh{font-size:10.5px;letter-spacing:.08em;text-transform:uppercase;opacity:.65;padding:16px 10px 6px}
.dc-run{margin-top:10px;padding:12px 10px 4px;border-top:1px solid rgba(128,128,128,.35);display:flex;flex-direction:column;gap:6px}.dc-run button{font:inherit;font-size:12px;font-weight:600;padding:5px 10px;border:1px solid currentColor;border-radius:6px;background:transparent;color:inherit;cursor:pointer}.dc-run button:hover{background:rgba(128,128,128,.18)}.dc-run button:disabled{opacity:.55;cursor:default}#dcRunMsg{font-size:11px;line-height:1.35;opacity:.9}
.dc-main{flex:1;min-width:0}
/* ---- one look for every Data Check page: the Overview filter card, stat tiles and type scale ---- */
.dc-main{font-size:12.5px}
.dc-main table,.dc-main th,.dc-main td,.dc-main p,.dc-main label,.dc-main li,.dc-main select,.dc-main input,.dc-main .dim,.dc-main a{font-size:12.5px}
.dc-main th,.dc-main td,.dc-main label,.dc-main select,.dc-main input,.dc-main button{font-family:inherit}
.dc-main .dv-pill,.dc-main .dbx-pill,.dc-main .dbx-chip,.dc-main .shx-pill{font-size:11px}
/* the site-wide .warn notice box (padding, margin, border) must not leak into the amber pill */
.dc-main .dv-pill.warn{margin:0;border:0;padding:1px 8px;border-radius:9px;background:#fbeabd;color:#7a5300;font-family:inherit;font-weight:700;font-size:11px;line-height:inherit}
/* one box header and one table header height on every Data Check page */
.dc-main [class$="-pane"] > h3,.dc-main .dbx-card > h3{box-sizing:border-box!important;height:26px!important;min-height:26px!important;margin:0 0 6px!important;padding:0!important;font-size:12.5px!important;line-height:1.2!important;display:flex!important;align-items:center!important;gap:8px!important;flex:none!important}
.dc-main [class$="-pane"] > h3 .dv-pill{display:inline-flex!important;align-items:center!important;height:18px!important;padding:0 8px!important;font-size:11px!important;line-height:1!important;white-space:nowrap!important;vertical-align:middle!important}
.dc-main [class$="-pane"] > h3 [class$="-xb"],.dc-main .dbx-card > h3 [class$="-xb"]{display:inline-flex!important;align-items:center!important;height:20px!important;padding:0 8px!important;font-size:11px!important;line-height:1!important;float:none!important;margin-left:auto!important;box-sizing:border-box!important}
.dc-main [class$="-pane"] table:not(.dv-grid) thead th{box-sizing:border-box!important;height:24px!important;padding:2px 8px!important;font-size:12.5px!important;line-height:1.2!important;white-space:nowrap!important;vertical-align:middle!important}
/* every list in a box: the header row stays put while the rows scroll (not the small tables inside a row) */
.dc-main .table-scroll > table > thead > tr > th{position:sticky!important;top:0;z-index:3;background:#eef2f9;box-shadow:0 1px 0 var(--ink-soft,#6b7686)}
.dc-main .dc-title{margin:0!important;padding:0!important;border:0!important;font-size:18px!important;line-height:1.2!important;font-weight:700;white-space:nowrap}
.dc-main [class*="-panes"] > [class*="-pane"]:last-child:nth-child(odd){grid-column:1 / -1}
.dc-main .dc-ttl{display:flex;align-items:baseline;gap:12px;white-space:nowrap}
.dc-main .dc-date{font-size:13px;font-weight:500;color:var(--ink-soft);white-space:nowrap}
.dc-main header.ui-filters .controls>.dc-dates{order:99}
.dc-main header.ui-filters .controls>.dc-right{margin-left:auto!important}
.dc-main .dc-title::before,.dc-main .dc-title::after{display:none!important}
.dc-main header.ui-filters{background:var(--panel,#fff)!important;border:1px solid var(--line,#e1e6ef)!important;border-radius:10px!important;box-shadow:none!important;margin:8px 12px 0!important;padding:0 16px!important;box-sizing:border-box!important;height:52px!important;min-height:52px!important;display:flex!important;align-items:center!important}
.dc-main header.ui-filters .controls{flex:1 1 auto!important;width:100%!important;flex-wrap:nowrap!important;min-width:0!important}
.dc-main header.ui-filters .filters-toggle{display:none!important}
.dc-main header.ui-filters .controls{display:flex!important;flex-wrap:wrap!important;align-items:center!important;gap:10px 14px!important}
.dc-main header.ui-filters .control-group{display:flex!important;flex-direction:row!important;align-items:center!important;align-self:center!important;gap:5px!important;padding:0!important;background:none!important;border:0!important;box-shadow:none!important}
.dc-main header.ui-filters .control-group-label{font-size:11px!important;line-height:1.2!important;font-weight:400!important;letter-spacing:0!important;text-transform:none!important;color:var(--ink-soft)!important;height:auto!important;margin:0!important}
.dc-main header.ui-filters .control-group-row{display:flex!important;align-items:center!important;gap:6px!important}
.dc-main header.ui-filters select,.dc-main header.ui-filters input[type=text],.dc-main header.ui-filters input[type=date],.dc-main .dbx-head select,.dc-main .dbx-head input[type=date],.dc-main .dbx-head input[type=text]{font-size:12px!important;line-height:1.2!important;padding:0 8px!important;height:28px!important;min-height:28px!important;box-sizing:border-box!important;margin:0!important;vertical-align:middle}
.dc-main .stat-bar{display:grid!important;grid-template-columns:repeat(auto-fit,minmax(118px,1fr))!important;gap:8px!important;background:none!important;border:0!important;margin:8px 12px 0!important;padding:0!important;overflow:visible!important}
.dc-main .stat-bar .stat{display:block!important;box-sizing:border-box!important;min-width:0!important;background:#fff!important;border:1px solid var(--line,#e1e6ef)!important;border-top:3px solid #cfd7e4!important;border-radius:8px!important;padding:3px 12px 4px!important;box-shadow:0 1px 3px rgba(20,40,70,.08)!important;text-decoration:none!important}
.dc-main .stat-bar .stat:hover{box-shadow:0 3px 10px rgba(20,40,70,.16)!important;background:#fff!important}
.dc-main .stat-bar .stat.on{box-shadow:0 0 0 2px var(--accent,#2b5d8a)!important;background:#fff!important}
.dc-main .stat-bar .stat:has(.v.flag){border-top-color:#d64535!important}.dc-main .stat-bar .stat:has(.v.amber){border-top-color:#e0a100!important}
.dc-main .stat-bar .stat .k{display:block!important;font-size:10px!important;font-weight:700!important;text-transform:uppercase!important;letter-spacing:.05em!important;line-height:1.3!important;color:var(--ink-soft)!important}
.dc-main .stat-bar .stat .v{display:inline!important;font-size:20px!important;line-height:1.2!important;font-weight:700!important;font-family:inherit!important;font-variant-numeric:tabular-nums}
.dc-main .stat-bar .stat .v.flag{color:#b23a2e!important}.dc-main .stat-bar .stat .v.amber{color:#9a6c00!important}
.dc-main .stat-bar .stat .s{display:inline!important;margin-left:6px!important;font-size:11px!important}

@media (max-width:900px){.dc-side{display:none}}
</style>';
}
/** The blue left menu on its own, for a section that is not Data Check (Fuel): $items = [[key, label, url, svg inner], ...], $on = the key lit. Opens .dc-app and .dc-main; the page closes both. */
function dc_side(string $brand, string $brandIcon, array $items, string $on): void {
    echo '<div class="dc-app"><header class="dc-side"><div class="dc-brand"><i><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">' . $brandIcon . '</svg></i>' . htmlspecialchars($brand) . '</div>';
    foreach ($items as $it) { if ($it[0] === '-') { echo '<div class="dc-grp">' . htmlspecialchars($it[1]) . '</div>'; continue; } echo '<a class="dc-nav' . ($it[0] === $on ? ' on' : '') . '" href="' . htmlspecialchars($it[2]) . '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $it[3] . '</svg>' . htmlspecialchars($it[1]) . '</a>'; }
    echo '</header><div class="dc-main">';
}
function dc_start(): void {
    $GLOBALS['dc_open'] = true;
    $b = BASE_URL . '/it/deliveries/';
    $f = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $on = ['index.php' => 'overview', '' => 'overview', 'calendar.php' => 'calendar', 'files.php' => 'files', 'feeds.php' => 'feeds', 'runs.php' => 'runs', 'run.php' => 'runs', 'exceptions.php' => 'exceptions',
           'validation.php' => 'validation', 'reporting.php' => 'reporting', 'health.php' => 'health', 'jobs.php' => 'jobs', 'settings.php' => 'settings'][$f] ?? 'overview';
    $ic = [
        'overview' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'feeds' => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
        'runs' => '<path d="M5 4h14M5 9h14M5 14h9M5 19h6"/>',
        'files' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'exceptions' => '<path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18v.5"/>',
        'validation' => '<path d="M9 12l2 2 4-4"/><circle cx="12" cy="12" r="9"/>',
        'reporting' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'health' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
        'jobs' => '<rect x="3" y="4" width="18" height="6" rx="1"/><rect x="3" y="14" width="18" height="6" rx="1"/><path d="M7 7h.01M7 17h.01"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/>'];
    $items = [['overview', 'Overview', ''], ['feeds', 'Feed status', 'feeds.php'], ['runs', 'Import runs', 'runs.php'], ['files', 'Files received', 'files.php'], ['exceptions', 'Exceptions', 'exceptions.php'], ['validation', 'Validation & reconciliation', 'validation.php'], ['calendar', 'Calendar', 'calendar.php'], ['reporting', 'Reporting', 'reporting.php'], ['health', 'Server health', 'health.php'], ['jobs', 'Job activity', 'jobs.php'], null, ['settings', 'Import configuration', 'settings.php']];
    dc_css();
    echo '<div class="dc-app"><header class="dc-side"><div class="dc-brand"><i><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0l-4-4m4 4l4-4M5 19h14"/></svg></i>Data Check</div>';
    foreach ($items as $it) {
        if ($it === null) { echo '<div class="dc-navh">Setup</div>'; continue; }
        echo '<a class="dc-nav' . ($it[0] === $on ? ' on' : '') . '" href="' . htmlspecialchars($b . $it[2]) . '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $ic[$it[0]] . '</svg>' . htmlspecialchars($it[1]) . '</a>';
    }
    $titles = ['overview' => 'Overview', 'calendar' => 'Calendar', 'files' => 'Files received', 'feeds' => 'Feed status', 'runs' => 'Import runs', 'exceptions' => 'Exceptions', 'validation' => 'Validation & reconciliation', 'reporting' => 'Reporting', 'health' => 'Server health', 'jobs' => 'Job activity', 'settings' => 'Import configuration'];
    $GLOBALS['dc_title'] = $titles[$on] ?? '';
    if (in_array($on, ['overview', 'feeds', 'runs', 'files', 'exceptions', 'validation', 'calendar', 'reporting'], true)) {   // these pages read the feed status the Data side recalculates at :15 each hour
        echo '<div class="dc-run"><button type="button" id="dcRun" title="Recalculate the import status now instead of waiting for the next hourly run (:15)">Run now</button><span id="dcRunMsg"></span></div>';
        echo '<script>(function () { var btn = document.getElementById("dcRun"), msg = document.getElementById("dcRunMsg"), busy = false; if (!btn) return;
  btn.addEventListener("click", function () {
    if (busy) return; busy = true; var t0 = Date.now(), tick; btn.disabled = true;
    function show() { msg.style.color = ""; msg.textContent = "Running… " + Math.round((Date.now() - t0) / 1000) + "s"; }
    function done(text, bad) { clearInterval(tick); busy = false; btn.disabled = false; msg.style.color = bad ? "#d64545" : ""; msg.textContent = text; }
    show(); tick = setInterval(show, 1000);
    var ctl = window.AbortController ? new AbortController() : null, to = setTimeout(function () { if (ctl) ctl.abort(); }, 330000);
    fetch(' . json_encode($b . 'status-run.php') . ', { method: "POST", credentials: "same-origin", signal: ctl ? ctl.signal : undefined, body: new URLSearchParams({}) })
      .then(function (r) { return r.json(); }).then(function (j) {
        clearTimeout(to);
        if (!j.success) { done(j.error || "The run could not be started.", true); return; }
        if (j.status === "Done") { done("Done" + (j.feeds !== null ? ": " + j.feeds + " feeds" : "") + (j.seconds !== null ? ", " + j.seconds + "s" : "") + ". Reloading…", false); setTimeout(function () { location.reload(); }, 800); }
        else if (j.status === "Busy") done((j.message || "A run is already going.") + " Try again in a minute.", true);
        else done((j.status || "Failed") + ": " + (j.message || "the run did not finish."), true);
      }).catch(function () { clearTimeout(to); done("No answer in time. It may still be running: reload in a minute.", true); });
  });
})();</script>';
    }
    echo '</header><div class="dc-main">';
}
