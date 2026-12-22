<?php
/**
 * IT > Data Check > Validation: the checks that say whether loaded data is correct (the Data chat's dbo.vDataHealthCheckStatus, the same list as Data Health)
 * and a reconciliation of each data source: what it holds, up to which day, and when it last loaded (dbo.vFeedDataSource). Read only (report_ro).
 */
$pageTitle = 'Data Check - Validation';
$dvBuild = 'build 1939';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
require __DIR__ . '/../../payroll/brokers/lib.php';   // bp_sort_js()
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$today = date('Y-m-d');
$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$g = function (array $r, array $names, $def = '') { $lc = []; foreach ($r as $k => $v) $lc[strtolower($k)] = $v; foreach ($names as $n) if (array_key_exists(strtolower($n), $lc) && $lc[strtolower($n)] !== null) return $lc[strtolower($n)]; return $def; };
$errs = []; $checks = []; $src = [];
// the two views are slow, so a result is kept for 90 seconds (add ?fresh=1 to skip it); clicking a tile no longer reloads the page
$kept = function ($key, callable $load) { $f = rtrim(sys_get_temp_dir(), '/\\') . '/intranet_dc_' . $key . '.json'; if (($_GET['fresh'] ?? '') !== '1' && is_file($f) && time() - (int)filemtime($f) < 90) { $d = json_decode((string)@file_get_contents($f), true); if (is_array($d)) return $d; } $d = $load(); @file_put_contents($f, json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX); return $d; };
try { $checks = $kept('checks', function () use ($pdo) { try { return $pdo->query("SELECT * FROM dbo.vDataHealthCheckStatus ORDER BY SortOrder, CheckID")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return $pdo->query("SELECT * FROM dbo.vDataHealthCheckStatus")->fetchAll(PDO::FETCH_ASSOC); } }); }
catch (Throwable $e2) { $errs[] = 'The checks could not be read (' . $dvBuild . '): ' . safe_err($e2); }
try { $src = $kept('sources', function () use ($pdo) { return $pdo->query("SELECT * FROM dbo.vFeedDataSource")->fetchAll(PDO::FETCH_ASSOC); }); }
catch (Throwable $e) { $errs[] = 'The data sources could not be read (' . $dvBuild . '): ' . safe_err($e) . ' (If it says permission denied, run sql/239.)'; }
$checks = dc_drop_cleared($pdo, $checks); $nOpen = 0; $nBad = 0;
foreach ($checks as $i => $c) { $st = strtolower(trim((string)$g($c, ['Status', 'CheckStatus', 'State'])));
    $open = (int)$g($c, ['OpenItems', 'Open', 'ItemCount', 'Items'], 0); $checks[$i]['_open'] = $open; $checks[$i]['_st'] = $st;
    $isBad = $open > 0 || in_array($st, ['fired', 'broken', 'error', 'failed'], true); $checks[$i]['_bad'] = $isBad; if ($isBad) { $nBad++; $nOpen += $open; } }
$nStale = 0; $srcDays = dc_source_days($pdo);
foreach ($src as $i => $r) { $last = $toTime($g($r, ['LastDate'])); $age = $last ? (int)floor((strtotime($today) - strtotime(date('Y-m-d', $last))) / 86400) : null; $src[$i]['_age'] = $age; $src[$i]['_ev'] = dc_event_source((string)$g($r, ['Feed'])); $src[$i]['_max'] = $srcDays[strtolower(trim((string)$g($r, ['Feed'])))] ?? DC_SOURCE_DAYS; $src[$i]['_late'] = $age !== null && $age > $src[$i]['_max'] && !$src[$i]['_ev']; if ($src[$i]['_late']) $nStale++; }
usort($src, function ($a, $b) use ($g) { return strcmp((string)$g($a, ['Feed']), (string)$g($b, ['Feed'])); });
$fV = in_array($_GET['f'] ?? '', ['bad', 'stale'], true) ? $_GET['f'] : '';   // a tile filters the rows; the boxes stay
$nChecks = count($checks); $nSrc = count($src);
$dh = BASE_URL . '/it/data-health/';
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Validation';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); } .bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; } .bp-table td.msg { white-space: normal; min-width: 260px; max-width: 520px; }
.bp-table th { padding: 5px 8px; cursor: pointer; user-select: none; } .bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.dv-pill { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; } .dv-pill.ok { background: #cfe9d8; color: #1f5f3a; } .dv-pill.bad { background: #f6cfc9; color: #8f2a20; } .dv-pill.warn { background: #fbeabd; color: #7a5300; }
.fl-panes { display: grid; grid-template-columns: minmax(0, 1fr); gap: 8px; align-items: stretch; padding: 8px 12px 14px; grid-auto-rows: var(--ph, 40vh); }
.fl-pane { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; min-width: 0; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.fl-pane .table-scroll { flex: 1 1 auto; min-height: 0; max-height: none !important; height: auto !important; overflow-x: hidden; overflow-y: auto; }
.fl-pane h3 { margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 8px; } .fl-pane h3 .dv-pill { text-transform: none; letter-spacing: 0; }
.fl-xb { margin-left: auto; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .fl-xb:hover { background: var(--accent-soft, #E5EDF3); }
.fl-panes.fl-focus { grid-auto-rows: var(--pf, 80vh); } .fl-panes.fl-focus .fl-pane:not(.fl-xl) { display: none; }
.fl-pane .bp-table { width: 100%; table-layout: auto; } .fl-pane .bp-table th, .fl-pane .bp-table td { white-space: normal; vertical-align: top; }
.fl-pane .bp-table thead th { white-space: nowrap; padding: 2px 8px; line-height: 1.2; height: 22px; } .fl-pane .bp-table td.msg { min-width: 0; max-width: none; }
.dv-pill.na { background: #eceff3; color: #5b6472; }
.fl-pane .dv-pill { white-space: nowrap; display: inline-flex; align-items: center; height: 17px; line-height: 1; padding-top: 0; padding-bottom: 0; vertical-align: top; overflow: hidden; } .fl-pane .bp-table tbody td { height: 23px; } .fl-pane .bp-table td { line-height: 1.25; } #sTbl td:first-child, #sTbl th:first-child { white-space: nowrap; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
foreach ($errs as $e) echo '<p class="bad" style="margin:6px 16px">' . h($e) . '</p>';
$tile = function ($label, $val, $cls, $f, $tip) use ($fV, $self) { $on = $f !== '' && $fV === $f; $href = $self . 'validation.php' . (($f !== '' && !$on) ? '?f=' . $f : ''); return '<a class="stat' . ($on ? ' on' : '') . '" data-f="' . $f . '" href="' . h($href) . '" title="' . h($on ? 'Show everything again' : $tip) . '" style="text-decoration:none;color:inherit;cursor:pointer"><span class="k">' . $label . '</span><span class="v' . $cls . '">' . $val . '</span></a>'; };
echo '<div class="stat-bar">' . $tile('Checks', $nChecks, '', '', 'Show every check and source') . $tile('Checks with open items', $nBad, $nBad ? ' flag' : '', 'bad', 'Show only checks with open items') . $tile('Open items', $nOpen, $nOpen ? ' flag' : '', 'bad', 'Show only checks with open items') . $tile('Data sources', $nSrc, '', '', 'Show every check and source') . $tile('Sources behind', $nStale, $nStale ? ' amber' : '', 'stale', 'Show only sources behind their usual schedule') . '</div>';
dc_tabs('validation');
?>
<div class="fl-panes" id="vPanes" style="--ph: calc((100vh - 250px - 8px) / 2); --pf: calc(100vh - 250px);">
<div class="fl-pane"><h3>Validation checks <span class="dim">&middot; <?= $nChecks ?> check<?= $nChecks === 1 ? '' : 's' ?></span> <span id="pillC"><?= $nBad ? '<span class="dv-pill bad">' . $nBad . ' need' . ($nBad === 1 ? 's' : '') . ' attention</span>' : '<span class="dv-pill ok">&#10003; All good</span>' ?></span></h3>
<?php if (!$nChecks): ?><p class="dim">No checks to show.</p><?php else: ?>
<div class="table-scroll"><table class="report-table bp-table" id="cTbl"><thead><tr><th>Result</th><th>Check</th><th>Area</th><th>Owner</th><th class="num">Open items</th><th>What it checks</th></tr></thead><tbody>
<tr id="cNone" style="display:none"><td colspan="6" class="dim">Nothing matches.</td></tr>
<?php foreach ($checks as $c): $bad = $c['_bad']; ?>
<tr data-b="<?= $bad ? 1 : 0 ?>"><td><span class="dv-pill <?= $bad ? 'bad' : ($c['_st'] === 'disabled' ? 'warn' : 'ok') ?>"><?= $bad ? '&#10005; Open items' : ($c['_st'] === 'disabled' ? 'Disabled' : ($c['_st'] === 'cleared' ? '&#10003; Cleared' : '&#10003; OK')) ?></span></td><td><a class="bp-link" href="<?= h($dh . '?' . http_build_query(['chk' => (string)$g($c, ['CheckID']), 'sev' => 3])) ?>"><?= h((string)$g($c, ['CheckName', 'CheckID'])) ?></a></td><td><?= h((string)$g($c, ['Area'])) ?></td><td><?= h((string)$g($c, ['Owner'])) ?></td><td class="num"><?= (int)$c['_open'] ?></td><td class="msg"><?= h((string)$g($c, ['Description', 'CheckDescription', 'Message', 'Note'])) ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php bp_sort_js(['cTbl']); endif; ?></div>
<div class="fl-pane"><h3>Reconciliation of data sources <span class="dim">&middot; <?= $nSrc ?> source<?= $nSrc === 1 ? '' : 's' ?></span> <span id="pillS"><?= $nStale ? '<span class="dv-pill warn">' . $nStale . ' behind</span>' : '<span class="dv-pill ok">&#10003; All good</span>' ?></span></h3>
<?php if (!$nSrc): ?><p class="dim">No data sources to show.</p><?php else: ?>
<div class="table-scroll"><table class="report-table bp-table" id="sTbl"><thead><tr><th>Result</th><th>Source</th><th>First day</th><th>Last day</th><th class="num">Days behind</th><th class="num">Rows</th><th>Last loaded</th></tr></thead><tbody>
<tr id="sNone" style="display:none"><td colspan="7" class="dim">Nothing matches.</td></tr>
<?php foreach ($src as $r): $age = $r['_age']; $ll = $toTime($g($r, ['LastLoadedAt'])); $fd = $toTime($g($r, ['FirstDate'])); $ld = $toTime($g($r, ['LastDate'])); ?>
<tr data-s="<?= $r['_late'] ? 1 : 0 ?>"><td><span class="dv-pill <?= $age === null || $r['_late'] ? 'warn' : 'ok' ?>"<?= $r['_ev'] ? ' title="Only gets a row when fuel is delivered, so a gap is normal"' : ' title="Behind when the data is more than ' . (int)$r['_max'] . ' days old"' ?>><?= $age === null ? 'No days' : ($r['_late'] ? '<span style="font-size:10px;line-height:1">&#9888;</span>&nbsp;' . (int)$age . ' days behind' : ($r['_ev'] && $age > 2 ? '&#10003; No new delivery' : '&#10003; Up to date')) ?></span></td><td><b><?= h((string)$g($r, ['Feed'])) ?></b></td><td><?= h($fd ? date('M j, Y', $fd) : '') ?></td><td><?= h($ld ? date('M j, Y', $ld) : '') ?></td><td class="num"><?= $age === null ? '' : (int)$age ?></td><td class="num"><?= number_format((int)$g($r, ['ItemRows'], 0)) ?></td><td><?= h($ll ? date('D, M j, g:i A', $ll) : '') ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php bp_sort_js(['sTbl']); endif; ?></div>
</div>
<script>(function () { var g = document.getElementById("vPanes"); if (!g) return;
  Array.prototype.forEach.call(g.querySelectorAll(".fl-pane"), function (p) { var h = p.querySelector("h3"), b = document.createElement("button"); b.type = "button"; b.className = "fl-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !p.classList.contains("fl-xl"); Array.prototype.forEach.call(g.querySelectorAll(".fl-pane"), function (o) { o.classList.remove("fl-xl"); var ob = o.querySelector(".fl-xb"); if (ob) ob.textContent = "Expand"; }); if (on) { p.classList.add("fl-xl"); b.textContent = "Collapse"; } g.classList.toggle("fl-focus", on); fit(); }); h.appendChild(b); });
  function fit() { g.style.removeProperty("--ph"); g.style.removeProperty("--pf"); var n = g.children.length, top = g.getBoundingClientRect().top + window.pageYOffset, H = Math.max(360, window.innerHeight - top - 16);
    g.style.setProperty("--ph", Math.max(180, Math.floor((H - (n - 1) * 8 - 22) / n)) + "px"); g.style.setProperty("--pf", (H - 22) + "px"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<script>(function () {
  var cur = <?= json_encode($fV) ?>, tiles = document.querySelectorAll(".stat-bar a.stat"), ct = document.getElementById("cTbl"), st = document.getElementById("sTbl"), pc = document.getElementById("pillC"), ps = document.getElementById("pillS"), defC = pc ? pc.innerHTML : "", defS = ps ? ps.innerHTML : "";
  function pill(n, cls) { return n ? '<span class="dv-pill ' + cls + '">' + n + ' match' + (n === 1 ? '' : 'es') + '</span>' : '<span class="dv-pill na">None</span>'; }
  function apply(f) { cur = f;
    if (ct) { var n = 0; Array.prototype.forEach.call(ct.tBodies[0].rows, function (r) { if (r.id === "cNone") return; var show = f !== "bad" || r.getAttribute("data-b") === "1"; r.style.display = show ? "" : "none"; if (show) n++; }); document.getElementById("cNone").style.display = n ? "none" : ""; if (pc) pc.innerHTML = f === "bad" ? pill(n, "bad") : defC; }
    if (st) { var m = 0; Array.prototype.forEach.call(st.tBodies[0].rows, function (r) { if (r.id === "sNone") return; var show = f !== "stale" || r.getAttribute("data-s") === "1"; r.style.display = show ? "" : "none"; if (show) m++; }); document.getElementById("sNone").style.display = m ? "none" : ""; if (ps) ps.innerHTML = f === "stale" ? pill(m, "warn") : defS; }
    Array.prototype.forEach.call(tiles, function (a) { var tf = a.getAttribute("data-f"), on = tf !== "" && tf === f; a.classList.toggle("on", on); a.title = on ? "Show everything again" : a.getAttribute("data-tip"); });
    try { history.replaceState(null, "", f ? "?f=" + f : location.pathname); } catch (e) {} }
  Array.prototype.forEach.call(tiles, function (a) { a.setAttribute("data-tip", a.title); a.addEventListener("click", function (e) { e.preventDefault(); var tf = a.getAttribute("data-f"); apply(tf !== "" && cur !== tf ? tf : ""); }); });
  apply(cur);
})();</script>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
