<?php
/**
 * IT > Data Check > Server Health: patching, configuration and secure-coding checks for the Intranet's LAMP server.
 * Reads /var/lib/intranet-health/status.json, which /usr/local/sbin/intranet-health.php (root, hourly) writes. This page runs no commands and changes nothing.
 * The checks are grouped the way the OWASP Top 10 groups them: a guide to good practice, not a certification.
 */
$pageTitle = 'Data Check - Server health';
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
$self = BASE_URL . '/it/deliveries/';
const HEALTH_FILE = '/var/lib/intranet-health/status.json';
$d = null; $msg = '';
if (!is_file(HEALTH_FILE)) $msg = 'The health collector has not run yet on this server. See HEALTH_SETUP.md (install steps) and run it once by hand.';
elseif (!is_readable(HEALTH_FILE)) $msg = 'The health file exists but the web server cannot read it. Run: sudo chgrp www-data /var/lib/intranet-health /var/lib/intranet-health/status.json && sudo chmod 750 /var/lib/intranet-health && sudo chmod 640 /var/lib/intranet-health/status.json';
else { $d = json_decode((string)file_get_contents(HEALTH_FILE), true); if (!is_array($d)) { $d = null; $msg = 'The health file could not be read (it may be part-written). Reload in a minute.'; } }
$age = $d ? time() - (int)strtotime((string)($d['generated'] ?? '')) : 0; $stale = $d && $age > 3 * 3600;
$bad = (int)($d['counts']['bad'] ?? 0); $warn = (int)($d['counts']['warn'] ?? 0); $ok = (int)($d['counts']['ok'] ?? 0);
$verdict = !$d ? ['', 'Not set up'] : ($bad ? ['bad', $bad . ' to fix'] : ($warn ? ['warn', $warn . ' to check'] : ['ok', 'All good']));
$groups = []; foreach (($d['checks'] ?? []) as $c) $groups[(string)$c['group']][] = $c;
$lbl = ['ok' => 'OK', 'warn' => 'Check', 'bad' => 'Fix', 'info' => 'Note'];
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / <a href="' . h($self) . '">Data Check</a> / Server health';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dbx-pill { font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 9px; white-space: nowrap; display: inline-block; } .dbx-pill.bad { background: #f6cfc9; color: #8f2a20; } .dbx-pill.warn { background: #fbeabd; color: #7a5300; } .dbx-pill.ok { background: #cfe9d8; color: #1f5f3a; }
.dbx-head { background: var(--panel, #fff); border: 1px solid var(--line, #e1e6ef); border-radius: 10px; padding: 12px 16px; } .dbx-head h2 small { font-size: 13px; font-weight: 500; color: var(--ink-soft); margin-left: 6px; } .dbx-ctl { display: flex; gap: 10px; margin: 0; } .dbx-ctl label { font-size: 11px; color: var(--ink-soft); display: flex; align-items: center; gap: 5px; } .dbx-ctl select { font-size: 12px; padding: 3px 6px; }
.dbx-head { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; } .dbx-head h2 { margin: 0 !important; padding: 0 !important; border: 0 !important; font-size: 18px; line-height: 1.2; } .dbx-head h2::before, .dbx-head h2::after { display: none !important; } .dbx-hist { background: #fdf0d3; border: 1px solid #e8cf8f; color: #8a5a00; border-radius: 8px; padding: 6px 12px; font-size: 12px; } .dbx-head .dbx-pill { font-size: 12px; padding: 3px 11px; }
.dbx-kpis { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 8px; } @media (max-width: 1000px) { .dbx-kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
.dbx-kpi { all: unset; box-sizing: border-box; display: block; cursor: pointer; background: #fff; border: 1px solid var(--line); border-top: 3px solid #cfd7e4; border-radius: 8px; padding: 3px 12px 4px; box-shadow: 0 1px 3px rgba(20,40,70,.08); }
.dbx-kpi .k { display: block; font-size: 10px; line-height: 1.3; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); }
.dbx-kpi .v { display: inline; font-size: 20px; line-height: 1.2; font-weight: 700; font-variant-numeric: tabular-nums; } .dbx-kpi .d { display: inline; margin-left: 6px; font-size: 11px; color: var(--ink-soft); }
.dbx-kpi.run { border-top-color: #3b6fd4; } .dbx-kpi.run .v { color: #1f4fa8; } .dbx-kpi.ok { border-top-color: #1f9d55; } .dbx-kpi.ok .v { color: #1f7a4a; } .dbx-kpi.warn { border-top-color: #e0a100; } .dbx-kpi.warn .v { color: #9a6c00; } .dbx-kpi.bad { border-top-color: #d64535; } .dbx-kpi.bad .v { color: #b23a2e; }
#sh .dbx-kpi { cursor: default; } #sh .dbx-kpi:hover { box-shadow: 0 1px 3px rgba(20,40,70,.08); } #sh .dbx-kpi[data-c] { cursor: pointer; } #sh .dbx-kpi[data-c]:hover { box-shadow: 0 3px 10px rgba(20,40,70,.16); } #sh .dbx-kpi[data-c]:focus-visible { outline: 2px solid var(--accent); } #sh .dbx-kpi.on { box-shadow: 0 0 0 2px var(--accent); }
#sh .sh-pill { min-width: 54px; text-align: center; box-sizing: border-box; }
#sh { display: flex; flex-direction: column; gap: 8px; padding: 8px 12px 14px; box-sizing: border-box; }
.sh-pill { display: inline-block; font-size: 12px; font-weight: 700; padding: 3px 11px; border-radius: 11px; background: #e4e1d8; color: #444; } .sh-pill.s-ok { background: #cfe9d8; color: #1f5f3a; } .sh-pill.s-warn { background: #fbeabd; color: #7a5300; } .sh-pill.s-bad { background: #f6cfc9; color: #8a2a20; } .sh-pill.s-info { background: #dfe6f3; color: #2a4a86; }

.sh-msg { padding: 12px 16px; border: 1px solid var(--line, #d9d4c7); border-radius: 10px; background: var(--panel, #fff); }
.shx-grid { display: grid; gap: 8px; grid-template-columns: minmax(0, 1fr); }
@media (min-width: 1100px) { .shx-grid { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } }
.shx-card { background: var(--panel, #fff); border: 1px solid var(--line, #d9d4c7); border-radius: 8px; padding: 0 12px 8px; min-width: 0; min-height: 0; overflow: auto; max-height: 460px; }
.shx-card h3 { position: sticky; top: 0; z-index: 2; background: var(--panel, #fff); margin: 0 -12px 4px; padding: 10px 12px 6px; font-size: 12px; font-weight: 700; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; border-bottom: 1px solid var(--line, #eee9dc); }
.shx-card h3 small { text-transform: none; letter-spacing: 0; font-weight: 400; margin-left: 6px; }
.shx-xb { float: right; margin-left: 8px; font: inherit; font-size: 11px; font-weight: 600; text-transform: none; letter-spacing: 0; padding: 1px 8px; border: 1px solid var(--line, #d9d4c7); border-radius: 6px; background: var(--panel, #fff); color: var(--accent); cursor: pointer; } .shx-xb:hover { background: var(--accent-soft, #E5EDF3); }
.sh-row { display: grid; grid-template-columns: 58px 1fr; gap: 4px 10px; padding: 7px 0; border-bottom: 1px solid var(--line, #eee9dc); align-items: start; font-size: 13px; } .sh-row:last-child { border-bottom: 0; }
.sh-row .t { font-weight: 600; } .sh-row .d { grid-column: 2; color: var(--ink); } .sh-ref { font-weight: 400; font-size: 11px; color: var(--ink-soft); margin-left: 6px; }
.sh-f { padding: 7px 0; border-bottom: 1px solid var(--line, #eee9dc); font-size: 13px; } .sh-f:last-child { border-bottom: 0; } .sh-f summary { cursor: pointer; display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; } .sh-f .why { color: var(--ink-soft); margin: 6px 0 4px 0; }
.sh-it { font-family: var(--font-mono, monospace); font-size: 12px; padding: 2px 0; word-break: break-all; } .sh-it code { color: var(--ink-soft); } .sh-new { background: #fbeabd; color: #7a5300; font-size: 10px; font-weight: 700; padding: 0 5px; border-radius: 6px; margin-left: 6px; }
#sh.shx-fit { height: var(--shh, auto); overflow: hidden; } #sh.shx-fit > * { flex: none; }
#sh.shx-fit > .shx-grid { flex: 1 1 0; min-height: 0; grid-template-rows: minmax(0, 1fr) minmax(0, 1fr); } #sh.shx-fit .shx-card { max-height: none; }
#sh.shx-focus .shx-card:not(.shx-xl) { display: none; } #sh.shx-focus .shx-grid { grid-template-columns: minmax(0, 1fr) !important; grid-template-rows: minmax(0, 1fr) !important; } #sh .shx-xl { max-height: none; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . '/nav.php'; dc_start(); ?>
<div id="sh">
<div class="dbx-head"><h2>Server health<?php if ($d): ?> <small>checked <?= h(date('D, M j, g:i A', (int)strtotime((string)$d['generated']))) ?></small><?php endif; ?></h2><span class="dbx-pill <?= $verdict[0] === 'ok' ? 'ok' : ($verdict[0] === 'bad' ? 'bad' : 'warn') ?>"><?= $verdict[0] === 'ok' ? '&#10003; All good' : ($verdict[0] === 'bad' ? '&#10005; ' : ($verdict[0] === 'warn' ? '&#9888; ' : '')) . h($verdict[1]) ?></span><?php if ($d): ?><span class="dim"><?= $bad + $warn + $ok ?> checks &middot; <?= (int)($d['pages_scanned'] ?? 0) ?> pages scanned &middot; on <?= h((string)($d['host'] ?? '')) ?></span><?php endif; ?><span style="margin-left:auto;display:inline-flex;align-items:center;gap:8px"><span id="shRunMsg" class="dim" style="font-size:12px" aria-live="polite"></span><button type="button" id="shRun" title="Run the server health scan now instead of waiting for the hourly run" style="font-size:12px;padding:3px 12px;cursor:pointer">Run now</button></span></div>
<?php if ($d): ?>
<div class="dbx-kpis">
<?php
$tile = function (string $k, string $v, string $sub, string $cls, int $card = -1) { return '<div class="dbx-kpi ' . $cls . '"' . ($card >= 0 ? ' data-c="' . $card . '" role="button" tabindex="0" title="Click to show only this block below; click again to show all."' : '') . '><span class="k">' . h($k) . '</span><span class="v">' . h($v) . '</span><span class="d">' . h($sub) . '</span></div>'; };
$gi = 0;
echo $tile('Pages scanned', (string)(int)($d['pages_scanned'] ?? 0), 'by the code scan', 'run', count($groups));
foreach ($groups as $g => $rows) { $b2 = 0; $w2 = 0; foreach ($rows as $c) { if ($c['status'] === 'bad') $b2++; elseif ($c['status'] === 'warn') $w2++; } $n2 = $b2 + $w2;
    echo $tile(preg_replace('/,.*$/', '', $g), $n2 === 0 ? '✓' : (string)$n2, count($rows) . ' checks' . ($n2 ? ', ' . $n2 . ($n2 === 1 ? ' item' : ' items') : ' · All good'), $b2 ? 'bad' : ($w2 ? 'warn' : 'ok'), $gi++); }
$cb = 0; $cw = 0; $cn = 0; foreach (($d['findings'] ?? []) as $f) { $cn++; if ($f['status'] === 'bad') $cb++; elseif ($f['status'] === 'warn') $cw++; } $cx = $cb + $cw;
echo $tile('Code scan', $cx === 0 ? '✓' : (string)$cx, $cn . ' rules' . ($cx ? ', ' . $cx . ($cx === 1 ? ' item' : ' items') : ' · All good'), $cb ? 'bad' : ($cw ? 'warn' : 'ok'), count($groups));
echo $tile('Checks passing', (string)$ok, 'of ' . ($bad + $warn + $ok), 'ok');
?>
</div>
<?php endif; ?>
<?php if ($msg !== ''): ?><div class="sh-msg"><?= h($msg) ?></div><?php endif; ?>
<?php if ($stale): ?><div class="sh-msg" style="border-color:#e0a100">This report is <?= (int)round($age / 3600) ?> hours old. The hourly job may have stopped: check <code>/etc/cron.d/intranet-health</code> and run <code>sudo php /usr/local/sbin/intranet-health.php</code> by hand.</div><?php endif; ?>
<?php if ($d): ?>
<div class="shx-grid">
<?php foreach ($groups as $g => $rows): $gb = 0; $gw = 0; foreach ($rows as $c) { if ($c['status'] === 'bad') $gb++; elseif ($c['status'] === 'warn') $gw++; } ?>
<div class="shx-card"><h3><?= h($g) ?><small><?= $gb ? $gb . ' to fix' : ($gw ? $gw . ' to check' : 'All good') ?></small></h3>
<?php foreach ($rows as $c): $s = (string)$c['status']; ?>
    <details class="sh-f">
        <summary><span class="sh-pill s-<?= h($s) ?>"><?= h($lbl[$s] ?? $s) ?></span><b><?= h((string)$c['title']) ?></b><?php if (!empty($c['ref'])): ?><span class="sh-ref"><?= h((string)$c['ref']) ?></span><?php endif; ?></summary>
        <div class="why" style="color:var(--ink)"><?= h((string)$c['detail']) ?></div>
    </details>
<?php endforeach; ?></div>
<?php endforeach; ?>
<?php $fb = 0; $fw = 0; foreach (($d['findings'] ?? []) as $f) { if ($f['status'] === 'bad') $fb++; elseif ($f['status'] === 'warn') $fw++; } ?>
<div class="shx-card"><h3>Secure-coding scan of the pages<small><?= $fb ? $fb . ' to fix' : ($fw ? $fw . ' to check' : 'All good') ?> &middot; pages changed in the last 7 days are marked NEW</small></h3>
<?php foreach (($d['findings'] ?? []) as $f): $s = (string)$f['status']; $n = (int)$f['count']; ?>
    <details class="sh-f"<?= $n ? '' : ' style="opacity:.8"' ?>>
        <summary><span class="sh-pill s-<?= h($s) ?>"><?= $n ? h($lbl[$s] ?? $s) : 'OK' ?></span><b><?= h((string)$f['title']) ?></b><span class="dim"><?= $n ? $n . ' found' : 'none found' ?><?= !empty($f['accepted']) ? ' &middot; ' . (int)$f['accepted'] . ' reviewed and accepted' : '' ?></span><span class="sh-ref"><?= h((string)$f['ref']) ?></span></summary>
        <div class="why"><?= h((string)$f['why']) ?></div>
        <?php foreach ($f['items'] as $i): ?><div class="sh-it"><?= h((string)$i['f']) ?><?= (int)$i['l'] > 0 ? ':' . (int)$i['l'] : '' ?><?= !empty($i['new']) ? '<span class="sh-new">NEW</span>' : '' ?><?php if (!empty($i['t'])): ?><br><code><?= h((string)$i['t']) ?></code><?php endif; ?></div><?php endforeach; ?>
        <?php if ($n > count($f['items'])): ?><div class="sh-it dim">&hellip; and <?= $n - count($f['items']) ?> more.</div><?php endif; ?>
    </details>
<?php endforeach; ?>
<p class="dim" style="margin:8px 0 0">Reviewed an item and it is fine? Add a line such as <code>noperm:days-off/api.php</code> to <code>/etc/intranet/health-accepted.txt</code> on the server; it counts as accepted at the next hourly check.</p>
</div>
</div>
<?php endif; ?>
</div>
<script>(function () { var sh = document.getElementById("sh"); if (!sh) return;
  Array.prototype.forEach.call(sh.querySelectorAll(".shx-card"), function (c) { var h = c.querySelector("h3"); if (!h) return; var b = document.createElement("button"); b.type = "button"; b.className = "shx-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { Array.prototype.forEach.call(sh.querySelectorAll(".shx-xl"), function (o) { if (o !== c) { o.classList.remove("shx-xl"); var ob = o.querySelector(".shx-xb"); if (ob) ob.textContent = "Expand"; } }); var on = c.classList.toggle("shx-xl"); sh.classList.toggle("shx-focus", on); b.textContent = on ? "Collapse" : "Expand"; if (on) c.scrollTop = 0; }); h.insertBefore(b, h.firstChild); });
  var tiles = sh.querySelectorAll(".dbx-kpi[data-c]"), cards = sh.querySelectorAll(".shx-card");
  function sync() { Array.prototype.forEach.call(tiles, function (t) { var c = cards[+t.getAttribute("data-c")]; t.classList.toggle("on", !!(c && c.classList.contains("shx-xl"))); }); }
  Array.prototype.forEach.call(tiles, function (t) { function go() { var c = cards[+t.getAttribute("data-c")]; var b = c && c.querySelector(".shx-xb"); if (b) { b.click(); } } t.addEventListener("click", go); t.addEventListener("keydown", function (e) { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); go(); } }); });
  Array.prototype.forEach.call(sh.querySelectorAll(".shx-xb"), function (b) { b.addEventListener("click", function () { setTimeout(sync, 0); }); });
  function fit() { if (window.innerWidth >= 1100 && window.innerHeight >= 620) { sh.classList.remove("shx-fit"); sh.style.removeProperty("--shh"); var top = sh.getBoundingClientRect().top + window.pageYOffset; sh.style.setProperty("--shh", Math.max(520, window.innerHeight - top - 14) + "px"); sh.classList.add("shx-fit"); } else { sh.classList.remove("shx-fit"); } }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>
<script>(function () {   // Run now: ask for a scan, then watch status.json until it is newer and reload
  var URL1 = <?= json_encode($self . 'health-run.php') ?>, btn = document.getElementById('shRun'), msg = document.getElementById('shRunMsg'), gen0 = <?= json_encode((string)($d['generated'] ?? '')) ?>, busy = false;
  if (!btn) return;
  function say(t, bad) { msg.style.color = bad ? 'var(--fail)' : ''; msg.textContent = t; }
  btn.addEventListener('click', function () {
    if (busy) return; busy = true; btn.disabled = true; var t0 = Date.now(); say('Asking for a scan …');
    fetch(URL1, { method: 'POST', credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.success) { busy = false; btn.disabled = false; say(j.error || 'The scan could not be requested.', true); return; }
      var poll = function () {
        if (Date.now() - t0 > 240000) { busy = false; btn.disabled = false; say('No new results yet. The scan may still be running: reload in a minute.', true); return; }
        say('Scanning … ' + Math.round((Date.now() - t0) / 1000) + 's');
        fetch(URL1 + '?status=1&_=' + Date.now(), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (s) {
          if (s.success && s.generated && s.generated !== gen0) { say('Done. Reloading …'); setTimeout(function () { location.reload(); }, 500); } else setTimeout(poll, 3000);
        }).catch(function () { setTimeout(poll, 3000); });
      };
      poll();
    }).catch(function () { busy = false; btn.disabled = false; say('The request did not go through.', true); });
  });
})();</script>
<?php dc_end(); require __DIR__ . '/../../includes/footer.php'; ?>
