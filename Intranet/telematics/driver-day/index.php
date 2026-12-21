<?php
/**
 * Telematics > Driver Day: a dashboard for ONE driver and ONE day, log-in to log-out of the truck.
 * Pick a terminal, a driver and a date; the page loads ../driver-log/day-data.php (duty status, truck log-ins, violations, truck stops, gate scans, pickups / deliveries, fuel,
 * PNet scorecard, pay) and ../driver-log/gps-data.php?mode=track (the GPS trail). Everything is read only. Not an official HOS record.
 */
$pageTitle = 'Driver Day';
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-driver-day');
$vd = function ($s) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return $d && $d->format('Y-m-d') === $s ? $s : null; };
$day = $vd($_GET['day'] ?? '') ?: date('Y-m-d');
$term = trim((string)($_GET['t'] ?? '')); $drv = trim((string)($_GET['d'] ?? ''));
$drivers = []; $terms = []; $err = '';
try {
    $pdo = get_pdo(); $termOf = [];
    try { foreach ($pdo->query("SELECT DISTINCT DriverIDAlpha AS u, Terminal AS t FROM dbo.PNetDriverData WHERE DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> '' AND Terminal IS NOT NULL AND Terminal <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) { $termOf[strtoupper(trim((string)$r['u']))] = trim((string)$r['t']); $terms[trim((string)$r['t'])] = 1; } } catch (Throwable $e) { }
    ksort($terms, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($pdo->query("SELECT DriverUsername AS u, MAX(DriverFirstName) AS fn, MAX(DriverLastName) AS ln FROM dbo.vPSDriverLog GROUP BY DriverUsername ORDER BY MAX(DriverLastName), MAX(DriverFirstName)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (preg_match('/eld\s*test/i', $r['fn'] . ' ' . $r['ln'] . ' ' . $r['u'])) continue;
        $u = trim((string)$r['u']); $t = $termOf[strtoupper($u)] ?? '';
        if ($term !== '' && $t !== $term && $u !== $drv) continue;
        $drivers[$u] = trim(trim((string)$r['ln']) . ', ' . trim((string)$r['fn']), ' ,') . ' (' . $u . ')';
    }
} catch (Throwable $e) { $err = safe_err($e); }
if ($drv !== '' && !isset($drivers[$drv])) $drv = '';
$prev = date('Y-m-d', strtotime($day . ' -1 day')); $next = date('Y-m-d', strtotime($day . ' +1 day'));
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / Driver Day';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ui.php';
?>
<style>
  main.page{max-width:none !important; width:100%; box-sizing:border-box; padding:0 !important;}
  main.page > header.ui-filters, main.page > form > header.ui-filters{margin-left:0 !important; margin-right:0 !important;}
  .dd-wrap{padding:4px 4px 7px; display:grid; gap:4px;}
  .dd-grid{display:grid; grid-template-columns:minmax(0,300px) minmax(0,1fr) minmax(0,370px); gap:4px; align-items:start;} @media (max-width:1250px){.dd-grid{grid-template-columns:minmax(0,1fr);}}
  .dd-col{display:flex; flex-direction:column; gap:4px; min-width:0;}
  .dd-card{background:var(--panel); border:1px solid var(--line); border-radius:8px; padding:10px 12px; min-width:0;}
  .dd-card h3,.dd-k{margin:0 0 8px; font-size:11px; text-transform:uppercase; letter-spacing:.06em; color:var(--ink-soft); font-weight:700;}
  .dd-click{cursor:pointer; text-decoration:underline dotted; text-underline-offset:3px;} .dd-click:hover{color:var(--accent,#1f5fa8);}
  .di-back{position:fixed; inset:0; background:rgba(14,26,46,.35); z-index:9000; display:flex; align-items:flex-start; justify-content:center; padding-top:90px;}
  .di-box{background:var(--panel,#fff); border:1px solid var(--line,#d7d2c3); border-radius:10px; box-shadow:0 12px 36px rgba(0,0,0,.28); width:min(420px,92vw); max-height:80vh; overflow:auto; padding:14px 16px;}
  .di-box h3{margin:0 0 2px; font-size:17px; text-transform:none; letter-spacing:0; color:var(--ink,#1d2b3a);} .di-x{float:right; border:0; background:none; font-size:20px; line-height:1; cursor:pointer; color:var(--ink-soft,#5b6472);}
  .di-row{display:grid; grid-template-columns:120px 1fr; gap:8px; padding:5px 0; border-top:1px solid var(--line,#e4e0d6); font-size:13px;} .di-row span:first-child{color:var(--ink-soft,#5b6472); font-size:11px; text-transform:uppercase; letter-spacing:.05em; padding-top:2px;} .di-row span:last-child{word-break:break-word; white-space:pre-wrap;}
  .dd-name{font-size:18px; font-weight:700;} .dd-sub{font-size:13px; color:var(--ink-soft); margin-top:2px;}
  .dd-io{display:flex; gap:8px; margin-top:10px;} .dd-io div{flex:1; background:var(--accent-soft); border-radius:6px; padding:5px 10px; display:flex; align-items:center; justify-content:space-between; gap:6px;} .dd-io .dd-k{margin:0; line-height:1;} .dd-io b{line-height:1;} .dd-io b{font-size:16px; font-variant-numeric:tabular-nums;}
  .dd-hg{margin-bottom:8px;} .dd-hl{display:flex; justify-content:space-between; align-items:baseline; font-size:11px; font-weight:700; color:var(--ink);} .dd-lim{font-weight:400; color:var(--ink-soft);} .dd-hv{display:flex; justify-content:space-between; align-items:baseline; margin:1px 0 3px; font-size:10.5px; color:var(--ink-soft);} .dd-hv b{font-size:12px; color:var(--ink); font-variant-numeric:tabular-nums;} .dd-left b{color:var(--ink);} .dd-gauge{height:7px; background:#E6EBF0; border-radius:5px; overflow:hidden;} .dd-gauge i{display:block; height:100%; border-radius:6px; transition:width .4s;}
  .dd-nums{display:grid; grid-template-columns:1fr 1fr; gap:5px 10px; font-size:11px; color:var(--ink-soft);} .dd-nums div{display:flex; align-items:baseline; gap:5px; white-space:nowrap;} .dd-nums b{font-size:13px; color:var(--ink); font-variant-numeric:tabular-nums;}
  .dd-mapc{padding:0; overflow:hidden; position:relative; height:660px;} #ddMap{height:100%;}
  @media (min-width:1251px){
    .dd-grid{grid-template-rows:minmax(500px,calc(100vh - 330px)) 92px; row-gap:0; align-items:stretch;} .dd-grid > .dd-mapc,.dd-grid > .dd-barc,.dd-grid > .dd-act,.dd-grid > .dd-col{align-self:stretch;} #ddMap{position:absolute; inset:0; height:auto;}
    .dd-grid > .dd-col{grid-column:1; grid-row:1 / 3; min-height:0; overflow:hidden;} .dd-col > .dd-card:last-child{flex:1; min-height:0; overflow:hidden;}
    .dd-grid > .dd-mapc{grid-column:2; grid-row:1; height:auto;} .dd-grid > .dd-barc{grid-column:2; grid-row:2; box-sizing:border-box; overflow:hidden; padding-bottom:4px; border-top:0; border-radius:0 0 8px 8px;} .dd-grid > .dd-mapc{border-radius:8px 8px 0 0;}
    .dd-grid > .dd-act{grid-column:3; grid-row:1 / 3; min-height:0; overflow:hidden; display:flex; flex-direction:column; box-sizing:border-box;} .dd-act .dd-feed{flex:1; min-height:0; max-height:none;}
  }
  @media (max-width:1250px){.dd-mapc{height:460px;}}
  .dd-play{font:inherit; font-size:12px; font-weight:700; border:1px solid var(--line); background:var(--accent-soft); color:var(--ink); border-radius:6px; padding:3px 10px; cursor:pointer; white-space:nowrap;} .dd-play:disabled{opacity:.5; cursor:default;} .dd-spd{font:inherit; font-size:12px; border:1px solid var(--line); border-radius:6px; background:#fff; padding:2px 4px;}
  .dd-scrub{position:absolute; left:0; right:0; bottom:0; z-index:500; background:#fff; border:0; border-top:1px solid var(--line); border-radius:0; padding:8px 14px; display:flex; align-items:center; gap:14px; font-size:12px;} .dd-scrub b{font-size:18px; font-variant-numeric:tabular-nums;} .dd-scrub input{flex:1;} .dd-scrub output{color:var(--ink-soft); min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width:48%;}
  .dd-bar{position:relative; height:34px; background:#eef1f5; border:1px solid var(--line); border-radius:4px;} .dd-bar i{position:absolute; top:0; bottom:0;} .dd-bar .dd-cur{position:absolute; top:-5px; bottom:-5px; width:2px; margin-left:-1px; background:#0e1a2e; box-shadow:0 0 0 1px #fff; pointer-events:none; z-index:5;} .dd-bar u{position:absolute; top:-4px; bottom:-4px; width:0; border-left:3px solid; text-decoration:none; cursor:pointer;}
  .dd-ticks{position:relative; height:16px; font-size:10px; color:var(--ink-soft);} .dd-ticks span{position:absolute; transform:translateX(-50%);}
  .dd-leg{display:flex; flex-wrap:wrap; gap:6px 18px; font-size:12px; margin-top:6px;} .dd-leg b{display:inline-block; width:11px; height:11px; border-radius:2px; vertical-align:-1px; margin-right:5px;}
  .dd-feed{max-height:720px; overflow:auto;} .dd-flt{display:flex; flex-wrap:wrap; gap:4px; margin-bottom:4px;} .dd-flt button{font:inherit; font-size:11px; border:1px solid var(--line); background:#fff; border-radius:11px; padding:1px 10px; cursor:pointer;} .dd-flt button.on{background:var(--accent); color:#fff; border-color:var(--accent);}
  .dd-hr{font-size:11px; font-weight:700; color:var(--ink-soft); padding:10px 0 3px; letter-spacing:.06em;}
  .dd-pulse i{display:block; position:relative; width:14px; height:14px; margin:5px; border-radius:50%; background:var(--c); border:2px solid #fff; box-sizing:content-box; margin:3px;} .dd-pulse i::after{content:''; position:absolute; inset:-4px; border-radius:50%; border:3px solid var(--c); animation:ddPulse 1.2s ease-out infinite;}
  @keyframes ddPulse{0%{transform:scale(.8); opacity:.9;} 100%{transform:scale(2.6); opacity:0;}}
  .dd-ev{display:grid; grid-template-columns:16px minmax(0,1fr) auto; gap:10px; padding:7px 4px; border-bottom:1px solid var(--line); font-size:13px; align-items:start; cursor:pointer;} .dd-ev:hover,.dd-ev.hi{background:var(--accent-soft);} .dd-ev i{width:12px; height:12px; border-radius:50%; margin-top:3px;} .dd-ev .dt{color:var(--ink-soft); font-size:12px;} .dd-ev .tm{color:var(--ink-soft); font-variant-numeric:tabular-nums; font-size:12px;} .dd-ev.eld{opacity:.75; font-size:12px;} .dd-ev.eld.hl{opacity:1; font-size:13px;}
  .dd-sc{align-self:start;} .dd-sc summary{list-style:none; cursor:pointer; position:relative; padding-right:22px;} .dd-sc summary::-webkit-details-marker{display:none;} .dd-sc summary::after{content:'\25BE'; position:absolute; right:0; top:0; font-size:16px; color:var(--ink-soft); transition:transform .15s;} .dd-sc[open] summary::after{transform:rotate(180deg);}
  .dd-scg{display:grid; grid-template-columns:1fr auto; gap:2px 14px; margin-top:8px; padding-top:8px; border-top:1px solid var(--line); font-size:12.5px;} .dd-scg span{color:var(--ink-soft);} .dd-scg b{text-align:right; font-variant-numeric:tabular-nums;}
  .dd-mt .mu{font-weight:700; margin:8px 0 2px;} .dd-mt .mu:first-of-type{margin-top:2px;} .dd-mt .mr{display:grid; grid-template-columns:minmax(0,1fr) auto auto; gap:2px 12px; font-size:12.5px; padding:2px 0; border-bottom:1px solid var(--line);} .dd-mt .mr span.s{color:var(--ink-soft);} .dd-mt .bad{color:#b23a2e; font-weight:700;} .dd-mt .wn{color:#9a6b00; font-weight:700;} .dd-mt > .mr:last-child,.dd-mt > .df:last-child{border-bottom:0;} .dd-mt .df{font-size:12px; color:#b23a2e; margin:2px 0;}
  .dd-or{align-self:start;} .dd-or details{border-bottom:1px solid var(--line); padding:4px 0;} .dd-or summary{cursor:pointer; font-size:13px; padding:2px 0;} .dd-or .mu{font-weight:700; margin:8px 0 2px; font-size:12px;} .dd-or .dd-scg{max-height:420px; overflow:auto;}
  .dd-ot{width:100%; border-collapse:collapse; font-size:12.5px;} .dd-ot th{text-align:left; font-size:11px; color:var(--ink-soft); font-weight:600; padding:3px 6px 3px 0; border-bottom:1px solid var(--line);} .dd-ot td{padding:6px 8px 6px 0; border-bottom:1px solid var(--line); vertical-align:top;} .dd-ot td:first-child{width:24px; color:var(--ink-soft);} .dd-ot .bad{color:#b23a2e; font-weight:700;}
  .dd-ot tr.oth td{opacity:.6;}
.dd-cards > .dd-mt{align-self:start !important; height:auto !important;} .dd-mt details.mu{margin:6px 0 0; font-weight:400;} .dd-mt details.mu > summary{cursor:pointer; font-size:14px; font-weight:700; padding:2px 0;} .dd-mt details.mu > summary b{font-size:14px;} .dd-mt details.mu[open] > summary{margin-bottom:2px;}
.dd-mt .mr{grid-template-columns:100px 116px minmax(86px,1fr) 92px 44px !important; column-gap:8px !important;} .dd-mt .mr > span{white-space:nowrap;} .dd-mt .mr > span:nth-child(n+3){text-align:right; font-variant-numeric:tabular-nums;}
  .dd-ot .stw{display:flex; gap:10px; justify-content:space-between; align-items:flex-start;} .dd-ot .str{text-align:right; white-space:nowrap; font-size:12.5px; font-variant-numeric:tabular-nums;} .dd-ot .str .s{color:var(--ink-soft);} .dd-ot .ok{color:#1f7a3d; font-weight:700;} .dd-ot .bad{font-weight:700;}
  .dd-ot .sl{display:grid; grid-template-columns:54px 80px 72px minmax(0,1fr); gap:0 8px; font-variant-numeric:tabular-nums;} .dd-ot .sl .s{color:var(--ink-soft);} .dd-ot .sl > span:nth-child(-n+3){white-space:nowrap;} .dd-ot .sl > span:nth-child(4){white-space:nowrap; font-size:12px;} .dd-ot td:nth-child(2){width:112px;}
  @media (min-width:1251px){.dd-cards{grid-template-columns:repeat(3,minmax(0,1fr)) !important;}}
  .dd-or .car{display:inline-block; width:14px; cursor:pointer; color:var(--ink-soft); user-select:none; transition:transform .12s;} .dd-or .car.open{transform:rotate(90deg);} .dd-or tr.dtl td{padding:2px 0 8px 14px;} .dd-or div.dtl{margin:2px 0 6px 14px;}
  .dd-red{color:#b23a2e;}
  .dd-ex{display:grid; grid-template-columns:18px minmax(0,1fr); gap:6px; padding:6px 0; border-top:1px solid var(--line); font-size:12.5px; cursor:pointer;} .dd-ex:first-of-type{border-top:0;} .dd-ex .dt{color:var(--ink-soft); font-size:12px;}
  @media (min-width:1251px){.dd-col{min-height:0; overflow:hidden;} .dd-col > .dd-card{flex:0 0 auto;} .dd-col > #ddExc{flex:1 1 0; min-height:90px; overflow-y:auto;}}
  .dd-act{padding-right:0 !important;} .dd-act > h3,.dd-act > .dd-flt{margin-right:16px;} .dd-feed > *{margin-right:14px;}
  .dd-cards{display:grid; grid-template-columns:repeat(auto-fit,minmax(380px,1fr)); gap:4px;} .dd-kv{font-size:12.5px; line-height:1.7;} .dd-kv b{font-variant-numeric:tabular-nums;} .dd-note{font-size:12px; color:var(--ink-soft);}
  .dd-mapc .leaflet-bottom{margin-bottom:46px;} .dd-sat{margin-bottom:6px !important; margin-left:12px !important; display:flex; background:#fff; border:1px solid var(--line); border-radius:6px; overflow:hidden; box-shadow:0 1px 4px rgba(0,0,0,.25);} .dd-sat button{font:inherit; font-size:12px; border:0; background:#fff; padding:4px 11px; cursor:pointer; color:var(--ink);} .dd-sat button + button{border-left:1px solid var(--line);} .dd-sat button.on{background:var(--accent); color:#fff;}
  .dd-511{background:#fff; border:1px solid var(--line); border-radius:6px; box-shadow:0 1px 4px rgba(0,0,0,.25); font-size:12px; color:var(--ink); max-width:210px;} .dd-511 > button{font:inherit; font-weight:600; border:0; background:none; padding:5px 10px; cursor:pointer; width:100%; text-align:left; color:var(--ink);}
  .dd-511 .bx{display:none; padding:2px 10px 8px;} .dd-511.open .bx{display:block;} .dd-511 label{display:flex; align-items:center; gap:6px; padding:2px 0; cursor:pointer; white-space:nowrap;} .dd-511 .sw{display:inline-block; width:10px; height:10px; border-radius:2px;} .dd-511 .nt{color:var(--ink-soft); font-size:11px; margin-top:4px; white-space:normal; line-height:1.3;}
  .dd-mk{width:18px; height:18px; border-radius:4px; color:#fff; font:700 10px/18px -apple-system,Segoe UI,Roboto,sans-serif; text-align:center; border:1.5px solid #fff; box-shadow:0 0 3px rgba(0,0,0,.5);}
  .leaflet-tooltip{white-space:normal !important; max-width:300px; width:max-content; line-height:1.35;} .dd-empty{padding:40px 16px; text-align:center; color:var(--ink-soft);}
</style>
<?php
ui_filters([
    ['Terminal', ui_select('t', ['' => 'All terminals'] + array_combine(array_keys($terms), array_keys($terms)), $term)],
    ['Driver', ui_select('d', ['' => 'Pick a driver'] + $drivers, $drv, 'style="min-width:230px"')],
    ['Day', '<button type="button" class="small-btn" id="ddPrev" title="Previous day">&lsaquo;</button> <input type="date" class="date-input" name="day" value="' . h($day) . '"> <button type="button" class="small-btn" id="ddNext" title="Next day">&rsaquo;</button>'],
], ['form' => 'ddForm', 'autosubmit' => true]);
?>
<div class="dd-wrap">
<?php if ($err): ?><div class="load-error"><strong>Couldn't load the driver list.</strong><br><?= h($err) ?></div>
<?php elseif ($drv === ''): ?><div class="dd-card dd-empty">Pick a driver and a day to see his whole day, from log-in to log-out of the truck.</div>
<?php else: ?>
  <div id="ddMsg" class="dd-note">Loading the day&hellip;</div>
  <div class="dd-grid" id="ddGrid" hidden>
    <div class="dd-col">
      <div class="dd-card"><div class="dd-name dd-click" id="ddNameBtn" role="button" tabindex="0" title="Click for the driver's file card"><?= h($drivers[$drv]) ?></div><div class="dd-sub"><?= h(date('l, F j, Y', strtotime($day))) ?> <span id="ddUnits"></span></div>
        <div class="dd-io"><div><span class="dd-k">In</span><b id="sIn">-</b></div><div><span class="dd-k">Out</span><b id="sOut">-</b></div></div><div class="dd-note" id="ddLogged" style="margin-top:8px"></div></div>
      <div class="dd-card"><h3>Hours used today</h3>
        <div class="dd-hg"><div class="dd-hl"><span>Driving</span><span class="dd-lim">of 13 h</span></div><div class="dd-hv"><span><b id="gDr">-</b> used</span><span class="dd-left"><b id="gDrL">-</b> left</span></div><div class="dd-gauge"><i id="gDrB" style="width:0"></i></div></div>
        <div class="dd-hg"><div class="dd-hl"><span>Shift (driving + on duty)</span><span class="dd-lim">of 14 h</span></div><div class="dd-hv"><span><b id="gSh">-</b> used</span><span class="dd-left"><b id="gShL">-</b> left</span></div><div class="dd-gauge"><i id="gShB" style="width:0"></i></div><div class="dd-note" id="ddAvail" style="margin-top:4px" hidden></div></div>
        <div class="dd-hg" style="margin-bottom:0"><div class="dd-hl"><span>Cycle, 7 days</span><span class="dd-lim">of 70 h</span></div><div class="dd-note" id="ddRule" style="font-size:11px; margin:-2px 0 3px"></div><div class="dd-hv"><span><b id="gCy">-</b> used</span><span class="dd-left"><b id="gCyL">-</b> left</span></div><div class="dd-gauge"><i id="gCyB" style="width:0"></i></div></div></div>
      <div class="dd-card"><h3>The day in numbers</h3><div class="dd-nums">
        <div><b id="sOn">-</b>on duty</div><div><b id="sMi">-</b>miles</div><div><b id="sPu">-</b>pickups</div><div><b id="sDe">-</b>deliveries</div>
        <div><b id="sSt">-</b>stops 10+ min</div><div><b id="sGa">-</b>gate scans</div><div><b id="sFu">-</b>fuel (L)</div><div><b id="sVi">-</b>violations</div><div><b id="sSp">-</b>speeding</div><div><b id="sYd">-</b>in our yards</div><div><b id="sPP">-</b>pre / post trip</div></div></div>
      <div class="dd-card" id="ddExc" hidden></div>
    </div>
    <div class="dd-card dd-mapc"><div id="ddMap"></div><div class="dd-scrub"><button type="button" id="ddPlay" class="dd-play" disabled title="Play the day from the start">▶ Play</button><select id="ddSpd" class="dd-spd" title="Speed (minutes of the day per second)"><option value="60">1 min/s</option><option value="180">3 min/s</option><option value="300" selected>5 min/s</option><option value="600">10 min/s</option></select><b id="ddClock">--:--</b><input type="range" id="ddRange" min="0" max="0" value="0" disabled><output id="ddOut">&nbsp;</output></div></div>
    <div class="dd-card dd-act"><h3>Activity</h3><div class="dd-flt" id="ddFlt"></div><div class="dd-feed" id="ddTl"></div></div>
    <div class="dd-card dd-barc"><h3>The day, hour by hour</h3><div class="dd-bar" id="ddBar"></div><div class="dd-ticks" id="ddTicks"></div></div>
  </div>
  <div class="dd-cards" id="ddCards" hidden></div>
<?php endif; ?>
</div>
<script>
(function () {
  var f = document.getElementById('ddForm');
  function go(d) { f.elements.day.value = d; f.submit(); }
  document.getElementById('ddPrev').addEventListener('click', function () { go(<?= json_encode($prev) ?>); });
  document.getElementById('ddNext').addEventListener('click', function () { go(<?= json_encode($next) ?>); });
  f.elements.day.addEventListener('change', function () { f.submit(); });
  f.elements.t.addEventListener('change', function () { f.elements.d.value = ''; });
<?php if ($drv !== ''): ?>
  var DRV = <?= json_encode($drv) ?>, DAY = <?= json_encode($day) ?>, BASE = '../driver-log/';
  // Click the driver's name: a pop-out with his file (Terminal, Emp #, phone, email, hire date, seniority, years of service, comments).
  (function () {
    var nb = document.getElementById('ddNameBtn'); if (!nb) return;
    function fd(v) { if (!v) return '-'; var d = new Date(v + 'T00:00:00'); return isNaN(d) ? v : d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) + ', ' + d.getFullYear(); }
    function close() { var b = document.getElementById('diBack'); if (b) b.remove(); document.removeEventListener('keydown', onKey); }
    function onKey(e) { if (e.key === 'Escape') close(); }
    function row(k, v) { return '<div class="di-row"><span>' + k + '</span><span>' + v + '</span></div>'; }
    function show(html) { close(); var b = document.createElement('div'); b.id = 'diBack'; b.className = 'di-back'; b.innerHTML = '<div class="di-box" role="dialog" aria-label="Driver file"><button type="button" class="di-x" aria-label="Close">&times;</button>' + html + '</div>'; b.addEventListener('click', function (e) {
      var t = e.target;
      if (t === b || t.className === 'di-x') close();
      else if (t.className === 'di-mail') { e.preventDefault(); window.location.href = t.getAttribute('href'); }   // hand the address straight to the computer's mail program
      else if (t.className === 'di-copy') { e.preventDefault(); var em = b.querySelector('.di-mail').textContent.trim(); try { navigator.clipboard.writeText(em); t.textContent = 'Copied'; } catch (x) { window.prompt('Copy the address', em); } }
    }); document.body.appendChild(b); document.addEventListener('keydown', onKey); }
    function open() {
      show('<h3>' + esc(nb.textContent) + '</h3><div class="dd-note">Loading&hellip;</div>');
      var x = new XMLHttpRequest(); x.open('GET', 'driver-info.php?d=' + encodeURIComponent(DRV)); x.onload = function () {
        var j; try { j = JSON.parse(x.responseText); } catch (e) { j = null; }
        if (!j || !j.ok) { show('<h3>' + esc(nb.textContent) + '</h3><div class="dd-note">Could not load the driver file' + (j && j.error ? ': ' + esc(j.error) : '.') + '</div>'); return; }
        if (!j.found) { show('<h3>' + esc(nb.textContent) + '</h3><div class="dd-note">This driver is not on the Drivers list yet, so there is no file to show.</div>'); return; }
        show('<h3>' + esc(j.name) + '</h3>' + (j.left ? '<div class="dd-note" style="color:#b23a2e">No longer employed</div>' : '') +
          row('Terminal', esc(j.terminal) || '-') + row('Emp #', esc(j.emp) || '-') +
          row('Phone', j.phone ? '<a href="tel:' + esc(j.phone) + '">' + esc(j.phone) + '</a>' : '-') +
          row('Email', j.email ? '<a href="mailto:' + esc(j.email.trim()) + '" class="di-mail">' + esc(j.email) + '</a> <a href="#" class="di-copy" style="font-size:11px">Copy</a>' : '-') +
          row('Hire date', fd(j.hire)) + row('Seniority', fd(j.seniority)) + row('Seniority rank', j.rank ? '#' + j.rank + ' of ' + j.of + (j.terminal ? ' at ' + esc(j.terminal) : '') : '-') +
          row('Years of service', j.years == null ? '-' : j.years.toFixed(1) + ' years') + row('Comments', esc(j.comments) || '-'));
      }; x.onerror = function () { show('<h3>' + esc(nb.textContent) + '</h3><div class="dd-note">Could not load the driver file.</div>'); }; x.send();
    }
    nb.addEventListener('click', open); nb.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } });
  })();
  var COL = { Driving: '#2f9e5a', On: '#3b78c4', SleeperBerth: '#7e4cc0', Off: '#b9bfc9' }, LAB = { Driving: 'Driving', On: 'On duty', SleeperBerth: 'Sleeper berth', Off: 'Off duty' };
  var KIND = { login: 'Login', logout: 'Logout', eld: 'Duty', gps: 'Stop', pick: 'Pickup', drop: 'Delivery', gate: 'Gate', viol: 'Violation', spd: 'Speeding', sud: 'Sudden stop/start', ign: 'Ignition', trip: 'Trip', note: 'Note', yard: 'Yard', insp: 'Inspection', trl: 'Trailer', pre: 'Pre-trip', post: 'Post-trip' };
  var MARK = { login: '#0a7d2c', logout: '#c0392b', gps: '#c58a00', pick: '#0e5a85', drop: '#0e5a85', gate: '#4b3a8a', viol: '#b3261e', spd: '#d9480f', sud: '#b3261e', ign: '#2c5f8a', trip: '#0e5a85', yard: '#0f766e', insp: '#8a4b9a', trl: '#a8567a', pre: '#6b7686', post: '#6b7686' };
  var T0 = new Date(DAY + 'T00:00:00').getTime();
  function $(id) { return document.getElementById(id); }
  function esc(x) { return String(x == null ? '' : x).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function ms(t) { return new Date(String(t).replace(' ', 'T')).getTime(); }
  function hm(m) { m = Math.round(m); return Math.floor(m / 60) + ' h ' + ('0' + (m % 60)).slice(-2) + ' m'; }
  function tm(t) { return t ? String(t).slice(11, 16) : ''; }
  function pct(t) { return Math.max(0, Math.min(100, (ms(t) - T0) / 864000)); }
  function stat(id, v) { $(id).textContent = v; }
  var leafletP = null;
  function loadLeaflet() {
    if (window.L) return Promise.resolve(); if (leafletP) return leafletP;
    leafletP = new Promise(function (ok, bad) {
      var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css'; document.head.appendChild(l);
      var s = document.createElement('script'); s.src = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js'; s.onload = ok; s.onerror = bad; document.head.appendChild(s);
    });
    return leafletP;
  }
  var map = null, pts = [], dot = null, stopMk = {}, TL = [];
  function hi(i, on) { var li = $('ddTl').querySelector('.dd-ev[data-i="' + i + '"]'); if (li) li.classList.toggle('hi', on); }
  function drawBar(j) {
    var h = '', dur = {};
    TL.forEach(function (e, i) {
      if (e.k !== 'eld' || !COL[e.sub]) return;
      var a = pct(e.t), b = e.e ? pct(e.e) : 100; if (b <= a) return;
      h += '<i title="' + esc(LAB[e.sub] + ' ' + tm(e.t) + ' - ' + (e.e ? tm(e.e) : '24:00')) + '" style="left:' + a + '%;width:' + (b - a) + '%;background:' + COL[e.sub] + '"></i>';
    });
    TL.forEach(function (e, i) {
      if (!MARK[e.k]) return;
      h += '<u data-i="' + i + '" title="' + esc(tm(e.t) + ' ' + e.title) + '" style="left:' + pct(e.t) + '%;border-color:' + MARK[e.k] + '"></u>';
    });
    $('ddBar').innerHTML = h + '<b class="dd-cur" id="ddCur" hidden></b>'; if (typeof curAt === 'function') curAt();
    var tk = ''; [0, 3, 6, 9, 12, 15, 18, 21, 24].forEach(function (x) { tk += '<span style="left:' + (x / 24 * 100) + '%">' + x + '</span>'; }); $('ddTicks').innerHTML = tk;
    Array.prototype.forEach.call($('ddBar').querySelectorAll('u'), function (u) {
      u.addEventListener('click', function () { var li = $('ddTl').querySelector('.dd-ev[data-i="' + u.dataset.i + '"]'); if (li) { li.scrollIntoView({ block: 'center' }); li.classList.add('hi'); setTimeout(function () { li.classList.remove('hi'); }, 1600); } focus(+u.dataset.i); });
    });
  }
  var pulseMk = null;
  function dotColour(c) { if (dot) dot.setStyle({ fillColor: c || '#0e1a2e' }); }   // the moving truck dot takes the selected activity's colour; navy again once you drag or play
  function pulseAt(i) {   // a dot in the activity's own colour that pulses where the selected event happened
    var e = TL[i]; var ec = e ? (MARK[e.k] || COL[e.sub] || '#9aa4b2') : null; dotColour(ec); if (!map || !window.L) return; if (pulseMk) { map.removeLayer(pulseMk); pulseMk = null; }
    if (!e) return; var ll = e.la != null && e.lo != null ? [e.la, e.lo] : (dot ? dot.getLatLng() : null); if (!ll) return;   // no position of its own: where the truck was at that time
    pulseMk = L.marker(ll, { icon: L.divIcon({ className: 'dd-pulse', html: '<i style="--c:' + ec + '"></i>', iconSize: [24, 24], iconAnchor: [12, 12] }), interactive: false, keyboard: false, zIndexOffset: 1000 }).addTo(map);
  }
  function lastDriving() { for (var j = TL.length - 1; j >= 0; j--) if (TL[j].k === 'eld' && TL[j].sub === 'Driving') return j; return -1; }
  function focus(i) { var e = TL[i]; if (!map || !e) return;
    if (pts.length && i === lastDriving() && (e.la == null || e.lo == null)) {   // the day's last Driving stretch: go to the truck's latest GPS position, not to where that stretch began
      var lp = pts[pts.length - 1], mx = +$('ddRange').max; $('ddRange').value = mx; scrub(mx); map.setView([lp[0], lp[1]], Math.max(map.getZoom(), 14)); pulseAt(i); return; }
    if (e.la != null && e.lo != null) map.setView([e.la, e.lo], Math.max(map.getZoom(), 13)); else scrubTo(e.t); pulseAt(i); }
  var FLT = 'all', FK = { all: null, orders: ['pick', 'drop', 'trl', 'trip'], stops: ['gps', 'gate', 'yard'], alerts: ['viol', 'spd', 'sud', 'note', 'ign'], duty: ['eld', 'login', 'logout', 'pre', 'post', 'insp'] };
  function drawTl() {
    var h = '', last = '';
    TL.forEach(function (e, i) {
      var ks = FK[FLT]; if (ks && ks.indexOf(e.k) < 0 && !(FLT === 'all')) return; if (FLT === 'all' && e.k === 'eld' && !(e.sub === 'Driving' || e.sub === 'On')) { /* keep every change */ }
      var hr = String(e.t).slice(11, 13) + ':00'; if (hr !== last) { h += '<div class="dd-hr">' + hr + '</div>'; last = hr; }
      h += '<div class="dd-ev ' + esc(e.k) + (e.hl ? ' hl' : '') + '" data-i="' + i + '"><i style="background:' + (MARK[e.k] || COL[e.sub] || '#9aa4b2') + '"></i><span><b>' + esc(e.title).replace(/(\d+ defects?(?: \(\d+ major\))?)/, '<span class="dd-red">$1</span>') + '</b><br><span class="dt">' + esc(e.detail).replace(/(\d+ min late)/, '<b class="dd-red">$1</b>') + (e.e ? ' &middot; until ' + esc(tm(e.e)) : '') + '</span>' + (e.pn ? '<br><span class="dt dd-pn">PeopleNet: ' + esc(e.pn) + (e.pnw ? ' &middot; <b class="dd-red">' + esc(e.pnw) + '</b>' : '') + '</span>' : '') + (e.warn ? '<br><span class="dd-red">&#9888; ' + esc(e.warn) + '</span>' : '') + '</span><span class="tm' + (e.late ? ' dd-red' : '') + '">' + esc(tm(e.t)) + '</span></div>';
    });
    $('ddTl').innerHTML = h || '<div class="dd-note">Nothing in this group.</div>';
    Array.prototype.forEach.call($('ddTl').querySelectorAll('.dd-ev'), function (li) { li.addEventListener('click', function () { focus(+li.dataset.i); }); });
  }
  function drawFlt() {
    var L = { all: 'All', orders: 'Orders', stops: 'Stops and gate', alerts: 'Alerts', duty: 'Duty' };
    $('ddFlt').innerHTML = Object.keys(L).map(function (k) { return '<button type="button" data-f="' + k + '" class="' + (k === FLT ? 'on' : '') + '">' + L[k] + '</button>'; }).join('');
    Array.prototype.forEach.call($('ddFlt').children, function (b) { b.addEventListener('click', function () { FLT = b.dataset.f; drawFlt(); drawTl(); }); });
  }
  function statusAt(t) { var s = ms(t), r = ''; TL.forEach(function (e) { if (e.k === 'eld' && ms(e.t) <= s && (!e.e || ms(e.e) > s)) r = LAB[e.sub] || e.title; }); return r; }
  var curT = null;
  function sec(t) { var a = String(t).slice(0, 8).split(':'); return (+a[0]) * 3600 + (+a[1]) * 60 + (+(a[2] || 0)); }
  function hms(v) { v = Math.round(v); var h = Math.floor(v / 3600), m = Math.floor(v % 3600 / 60), x = v % 60; return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m + ':' + (x < 10 ? '0' : '') + x; }
  function scrubTo(t) { if (!pts.length) return; var v = sec(String(t).length > 8 ? String(t).slice(11, 19) : t); v = Math.max(+$('ddRange').min, Math.min(+$('ddRange').max, v)); $('ddRange').value = v; scrub(v); }
  var playRaf = 0, playLast = 0;
  function stopPlay() { if (playRaf) cancelAnimationFrame(playRaf); playRaf = 0; var b = $('ddPlay'); if (b) b.textContent = '\u25B6 ' + (+$('ddRange').value > +$('ddRange').min && +$('ddRange').value < +$('ddRange').max ? 'Resume' : 'Play'); }
  function startPlay() {   // from the very start the first time (and again after the end); otherwise resume where it was paused
    var r = $('ddRange'); if (!pts.length) return; dotColour(null); if (pulseMk && map) { map.removeLayer(pulseMk); pulseMk = null; } if (+r.value >= +r.max - 1 || playFresh) { r.value = r.min; playFresh = false; }
    $('ddPlay').textContent = '\u275A\u275A Pause'; playLast = 0; var pos = +r.value;   // keep our own exact position: the slider rounds its value to its step, which would swallow the small per-frame advance
    var tick = function (ts) {
      if (!playLast) playLast = ts; var dt = Math.min(0.1, (ts - playLast) / 1000); playLast = ts;
      var v = pos + dt * (+$('ddSpd').value); pos = v; if (v >= +r.max) { r.value = r.max; scrub(+r.max); stopPlay(); playFresh = true; return; }
      r.value = v; scrub(v); playRaf = requestAnimationFrame(tick);
    };
    playRaf = requestAnimationFrame(tick);
  }
  var playFresh = true;
  function curAt() { var c = $('ddCur'); if (!c || curT == null) return; c.style.left = pct(DAY + ' ' + curT) + '%'; c.hidden = false; }
  function scrub(v) {   // the slider is TIME (seconds into the day), so the clock, the bar line and the truck all move evenly; the truck glides between pings and waits where it sat when the pings have a long gap
    if (!pts.length || !dot) return; v = +v; var lo = 0, hi = pts.length - 1;
    while (lo < hi) { var mid = (lo + hi + 1) >> 1; if (sec(pts[mid][2]) <= v) lo = mid; else hi = mid - 1; }
    var p = pts[lo], q = pts[lo + 1], la = p[0], ln = p[1];
    if (q) { var t0 = sec(p[2]), t1 = sec(q[2]); if (t1 > t0 && t1 - t0 <= 300 && v > t0) { var f = (v - t0) / (t1 - t0); la = p[0] + (q[0] - p[0]) * f; ln = p[1] + (q[1] - p[1]) * f; } }
    dot.setLatLng([la, ln]); curT = hms(v); curAt();
    $('ddClock').textContent = curT.slice(0, 5); $('ddOut').textContent = (p[3] != null ? Math.round(p[3] * 0.621) + ' mph' : '') + ' \u00b7 ' + (statusAt(DAY + ' ' + curT) || '') + (p[4] ? ' \u00b7 ' + p[4] : '');
    var b = map.getBounds().pad(-0.15); if (!b.contains([la, ln])) map.panTo([la, ln], { animate: false });
  }
  function drawMap(res) {
    pts = (res && res.pts) || []; if (pts.length) { $('ddRange').min = sec(pts[0][2]); $('ddRange').max = sec(pts[pts.length - 1][2]); $('ddRange').step = 20; $('ddRange').value = sec(pts[0][2]); }
    if (!pts.length) { $('ddMap').innerHTML = '<div class="dd-empty">No GPS points for this driver on this day.</div>'; return; }
    map = L.map('ddMap', { zoomControl: true });
    var street = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 }).addTo(map), sat = null;
    var tog = L.control({ position: 'bottomleft' });
    tog.onAdd = function () {
      var d = L.DomUtil.create('div', 'dd-sat'); d.innerHTML = '<button type="button" class="on" data-m="street">Map</button><button type="button" data-m="sat">Satellite</button>'; L.DomEvent.disableClickPropagation(d);
      d.addEventListener('click', function (e) {
        var bt = e.target.closest('button'); if (!bt) return; var m = bt.getAttribute('data-m');
        if (m === 'sat') { if (!sat) sat = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { attribution: 'Tiles &copy; Esri', maxZoom: 19 }); map.removeLayer(street); sat.addTo(map); sat.bringToBack(); } else { if (sat) map.removeLayer(sat); street.addTo(map); street.bringToBack(); }
        Array.prototype.forEach.call(d.children, function (x) { x.classList.toggle('on', x === bt); });
      });
      return d;
    };
    tog.addTo(map);
    // Ontario 511 layers (current 511 data, not the day's history): closures and incidents, roadwork, rest areas, service centres, inspection stations, cameras
    (function () {
      var LYR = [['ev', '#c0392b', 'Closures and incidents'], ['road', '#d98a1c', 'Roadwork / construction'], ['plan', '#9aa3ad', 'Planned roadwork'], ['rest', '#2f8f4e', 'Truck rest areas'], ['svc', '#7b4fb0', 'Service centres'], ['ins', '#d98a1c', 'Inspection stations'], ['cam', '#5c6773', 'Cameras (zoom in)']];
      var g = {}, LY = null, loading = false, camReq = 0;
      LYR.forEach(function (l) { g[l[0]] = L.layerGroup(); });
      var E = function (x) { return String(x == null ? '' : x).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); };
      function mk(cls, ch) { return L.divIcon({ className: '', html: '<div class="dd-mk" style="background:' + cls + '">' + ch + '</div>', iconSize: [18, 18] }); }
      function draw() {
        ['ev', 'road', 'plan', 'rest', 'svc', 'ins'].forEach(function (k) { g[k].clearLayers(); });
        (LY.events || []).forEach(function (e) {
          var grp = !e.cur ? g.plan : (/roadwork/i.test(e.type) && !e.fc ? g.road : g.ev), col = !e.cur ? '#9aa3ad' : (e.fc ? '#c0392b' : '#d98a1c'), ll = e.pts;
          var tip = '<b>' + E(e.road) + (e.fc ? ' - full closure' : '') + '</b><br>' + E(e.desc || e.type) + (e.lanes && String(e.desc).indexOf(e.lanes) < 0 ? '<br>' + E(e.lanes) : '') + (e.planned ? '<br>Planned end ' + E(String(e.planned).slice(5, 16)) : '');
          if (ll.length > 1) L.polyline(ll, { color: col, weight: e.cur ? 6 : 3, opacity: e.cur ? .85 : .6, dashArray: e.cur ? null : '6 6' }).bindTooltip(tip, { sticky: true }).addTo(grp);
          L.circleMarker(ll[0], { radius: e.cur ? 7 : 5, color: '#fff', weight: 1.5, fillColor: col, fillOpacity: 1 }).bindTooltip(tip).addTo(grp);
        });
        (LY.rest || []).forEach(function (s) { L.marker([s.la, s.lo], { icon: mk('#2f8f4e', 'P') }).bindTooltip('<b>' + E(s.n) + '</b><br>' + E((s.rd + ' ' + s.dir + ' ' + s.loc).trim()) + (s.park ? '<br>Truck parking: ' + E(s.park) : '') + (s.fuel ? '<br>Fuel: ' + E(s.fuel) : '') + (s.st ? '<br>' + E(s.st) : '')).addTo(g.rest); });
        (LY.service || []).forEach(function (s) { L.marker([s.la, s.lo], { icon: mk('#7b4fb0', 'S') }).bindTooltip('<b>' + E(s.n) + '</b><br>' + E(s.rd) + (s.park ? '<br>Commercial parking: ' + E(s.park) : '')).addTo(g.svc); });
        (LY.inspect || []).forEach(function (s) { L.marker([s.la, s.lo], { icon: mk('#d98a1c', 'I') }).bindTooltip('<b>' + E(s.n) + '</b><br>' + E((s.rd + ' ' + s.dir).trim()) + (s.loc ? '<br>' + E(s.loc) : '')).addTo(g.ins); });
      }
      function loadCams() {
        if (!map.hasLayer(g.cam)) return;
        if (map.getZoom() < 10) { g.cam.clearLayers(); return; }
        var b = map.getBounds(), mine = ++camReq;
        fetch('../asset-locations/cameras.php?s=' + b.getSouth() + '&w=' + b.getWest() + '&n=' + b.getNorth() + '&e=' + b.getEast(), { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) {
          if (mine !== camReq || !j.success) return; g.cam.clearLayers();
          j.cameras.forEach(function (c) { L.marker([c.la, c.lo], { icon: L.divIcon({ className: '', html: '<div class="dd-mk" style="background:#5c6773;border-radius:50%;width:14px;height:14px;line-height:12px">&#9673;</div>', iconSize: [14, 14] }) }).bindPopup('<b>' + E((c.rd + ' ' + c.dir).trim()) + '</b><br>' + E(c.loc) + (c.url ? '<br><a href="' + E(c.url) + '" target="_blank" rel="noopener">Open the camera</a>' : '')).addTo(g.cam); });
        }).catch(function () {});
      }
      function apply(k, on) {
        if (on) { g[k].addTo(map); if (k === 'cam') loadCams(); } else map.removeLayer(g[k]);
        if (dot && dot.bringToFront) dot.bringToFront();
      }
      var ctl = L.control({ position: 'topright' });
      ctl.onAdd = function () {
        var d = L.DomUtil.create('div', 'dd-511');
        d.innerHTML = '<button type="button">Ontario 511 &#9662;</button><div class="bx">' + LYR.map(function (l) { return '<label><input type="checkbox" data-k="' + l[0] + '"><span class="sw" style="background:' + l[1] + '"></span> ' + l[2] + '</label>'; }).join('') + '<div class="nt">Current 511 information, not the history of the day.</div></div>';
        L.DomEvent.disableClickPropagation(d); L.DomEvent.disableScrollPropagation(d);
        d.querySelector('button').addEventListener('click', function () { d.classList.toggle('open'); });
        Array.prototype.forEach.call(d.querySelectorAll('input'), function (cb) {
          cb.addEventListener('change', function () {
            var k = cb.getAttribute('data-k'), go = function () { apply(k, cb.checked); };
            if (!cb.checked || k === 'cam' || LY) return go();
            if (loading) return; loading = true;   // the 511 layers load once, the first time one is ticked
            fetch('../asset-locations/layers.php', { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) { LY = j; draw(); loading = false; d.querySelectorAll('input').forEach(function (c) { if (c.checked) apply(c.getAttribute('data-k'), true); }); })
              .catch(function () { loading = false; cb.checked = false; });
          });
        });
        return d;
      };
      ctl.addTo(map); map.on('moveend', loadCams);
    })();
    var ll = pts.map(function (p) { return [p[0], p[1]]; }); L.polyline(ll, { color: '#2c5f8a', weight: 3, opacity: .7 }).addTo(map);
    var fitDay = function () { map.invalidateSize(); map.fitBounds(ll, { padding: [24, 24], animate: false }); }; fitDay(); setTimeout(fitDay, 150); setTimeout(fitDay, 600);   // again once the grid has its final size, so the whole day is in view
    L.circleMarker(ll[0], { radius: 7, color: '#fff', weight: 2, fillColor: '#1f7a4d', fillOpacity: 1 }).bindTooltip('Start ' + pts[0][2].slice(0, 5)).addTo(map);
    L.circleMarker(ll[ll.length - 1], { radius: 7, color: '#fff', weight: 2, fillColor: '#b23a2e', fillOpacity: 1 }).bindTooltip('End ' + pts[pts.length - 1][2].slice(0, 5)).addTo(map);
    TL.forEach(function (e, i) { if ((e.k === 'gps' || e.k === 'yard' || e.k === 'pick' || e.k === 'drop' || e.k === 'trl' || e.k === 'spd' || e.k === 'sud' || e.k === 'ign' || e.k === 'trip') && e.la != null) L.circleMarker([e.la, e.lo], { radius: 6, color: '#fff', weight: 2, fillColor: (e.k === 'spd' || e.k === 'sud' || e.k === 'ign' || e.k === 'trip') ? MARK[e.k] : '#c58a00', fillOpacity: 1 }).bindTooltip(tm(e.t) + ' ' + e.title + (e.detail ? ' · ' + e.detail : '')).on('click', function () { var li = $('ddTl').querySelector('.dd-ev[data-i="' + i + '"]'); if (li) li.scrollIntoView({ block: 'center' }); hi(i, true); pulseAt(i); setTimeout(function () { hi(i, false); }, 1600); }).addTo(map); });
    dot = L.circleMarker(ll[0], { radius: 8, color: '#fff', weight: 3, fillColor: '#0e1a2e', fillOpacity: 1 }).addTo(map); $('ddRange').disabled = false; scrub(sec(pts[0][2]));
    $('ddRange').addEventListener('input', function () { stopPlay(); dotColour(null); scrub(+this.value); });
    $('ddPlay').disabled = false; $('ddPlay').addEventListener('click', function () { if (playRaf) stopPlay(); else startPlay(); });
  }
  function cards(j) {
    var h = '', hf = '', hp = '', s = j.stats || {};
    if ((j.fuel || []).length) hf += '<div class="dd-card"><h3>Fuel bought by his truck</h3><div class="dd-kv">' + j.fuel.map(function (x) { return esc(x.loc) + ': <b>' + Math.round(x.l) + ' L</b> <span class="dd-note">(truck ' + esc(x.v) + ')</span>'; }).join('<br>') + '</div><div class="dd-note">The fuel record has a date but no time.</div></div>';
    if ((j.maint || []).length) {
      var MN = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'], fd = function (d) { return d ? MN[+d.slice(5, 7) - 1] + ' ' + d.slice(8, 10) + ' ' + d.slice(0, 4) : 'no date'; }, lastd = function (d) { return d ? 'last ' + fd(d) : ''; }, cls = function (p) { return p == null ? '' : p > 100 ? 'bad' : p >= 90 ? 'wn' : ''; };
      h += '<div class="dd-card dd-mt"><h3>Maintenance: next due</h3>' + j.maint.slice().sort(function (x, y) { return (x.trailer ? 1 : 0) - (y.trailer ? 1 : 0); }).map(function (u) {
        var o = '';
        var left = function (b, m) { return b == null ? '' : b < 0 ? Math.abs(Math.round(b)).toLocaleString() + ' ' + m + ' over' : Math.round(b).toLocaleString() + ' ' + m + ' left'; };
        var row = function (nm, last, b, m, d, p) { return '<div class="mr"><span><b>' + esc(nm) + '</b></span><span class="s">' + (last ? 'last ' + esc(fd(last)) : '') + '</span><span class="s">' + esc(left(b, m)) + '</span><span class="' + cls(p) + '">' + esc(fd(d)) + '</span><span class="' + cls(p) + '">' + (p != null ? Math.round(p) + '%' : '') + '</span></div>'; };
        u.pm.forEach(function (x) { o += row(x.c, x.l, x.b, (x.m || '').toLowerCase(), x.d, x.p); });
        if (u.annual) o += row('Annual safety', u.annual.l, u.annual.b, 'days', u.annual.d, u.annual.p);
        if (!u.pm.length && !u.annual) o += '<div class="dd-note">No PM or annual safety record found.</div>';
        u.defects.forEach(function (d) { o += '<div class="df">' + (d.m ? 'Major defect: ' : 'Open defect: ') + esc(d.c) + (d.d ? ' · ' + esc(d.d) : '') + (d.days != null ? ' · ' + d.days + ' d' : '') + '</div>'; });
        var ps = u.pm.map(function (x) { return x.p; }).concat(u.annual ? [u.annual.p] : []).filter(function (x) { return x != null; }), mx = ps.length ? Math.max.apply(null, ps) : 0, nd = u.defects.length;
        var st = mx > 100 ? '<span class="bad">overdue</span>' : (mx >= 90 || nd) ? '<span class="wn">' + (mx >= 90 ? 'due soon' : 'open defect') + '</span>' : '';
        return '<details class="mu"' + (st ? ' open' : '') + '><summary><b>' + (u.trailer ? 'Trailer ' : 'Truck ') + esc(u.unit) + '</b> ' + st + '</summary>' + o + '</details>';
      }).join('') + '</div>';
    }
    if (j.score && j.score.rows.length) {
      var R = j.score.rows, pick = [], rx = /speed|brak|idle|score|distance/i;
      R.forEach(function (r) { if (pick.length < 4 && rx.test(r[0])) pick.push(r); }); if (!pick.length) pick = R.slice(0, 4);
      h += '<details class="dd-card dd-sc"><summary><h3>PNet scorecard, period of ' + esc(j.score.date) + '</h3><div class="dd-kv">' + pick.map(function (r) { return esc(r[0]) + ' <b>' + esc(r[1]) + '</b>'; }).join(' \u00b7 ') + '</div></summary><div class="dd-scg">' + R.map(function (r) { return '<span>' + esc(r[0]) + '</span><b>' + esc(r[1]) + '</b>'; }).join('') + '</div></details>';
    }
    if ((j.orders || []).length) {
      h += '<div class="dd-card dd-or"><h3>TMW orders</h3>' + (function () { var k = function (o) { var m = ''; o.stops.forEach(function (st) { var t = st.arr || st.dep || st.appt || ''; if (t && (!m || t < m)) m = t; }); return m || '9'; }; return j.orders.slice().sort(function (x, y) { var a = k(x), b = k(y); return a < b ? -1 : a > b ? 1 : 0; }); })().map(function (o, oi) {
        var kv = function (rows) { return '<div class="dd-scg">' + rows.map(function (r) { return '<span>' + esc(r[0]) + '</span><b>' + esc(r[1]) + '</b>'; }).join('') + '</div>'; };
        var MN2 = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
        var dd = function (x) { return x ? MN2[+x.slice(5, 7) - 1] + ' ' + x.slice(8, 10) + ' ' + x.slice(0, 4) : ''; };
        var gt = function (x, ref) { if (!x) return 'GPS none'; var d = ref ? Math.round((new Date(x.replace(' ', 'T')) - new Date(ref.replace(' ', 'T'))) / 60000) : 0; return 'GPS ' + x.slice(11, 16) + (Math.abs(d) >= 5 ? ' (' + (d < 0 ? '\u2212' + Math.abs(d) + 'm' : '+' + d + 'm') + ')' : ''); };
        var sl = function (lbl, x, tm, extra) { return '<div class="sl"><span class="s">' + lbl + '</span><span>' + esc(dd(x)) + '</span><span>' + esc(tm) + '</span><span class="s">' + esc(extra || '') + '</span></div>'; };
        var rows = o.stops.map(function (st, n) { var stt = '';
          if (st.appt) stt += sl('Appt', st.appt, st.appt.slice(11, 16) + (st.appt.length > 19 ? '\u2013' + st.appt.slice(19) : ''), '');
          if (st.arr) stt += sl('Arrived', st.arr, st.arr.slice(11, 16), gt(st.ga, st.arr)); if (st.dep) stt += sl('Departed', st.dep, st.dep.slice(11, 16), gt(st.gd, st.dep)); if (!st.arr && !st.dep) stt += '<div class="sl"><span class="s">Not yet arrived</span></div>';
          return '<tr' + (st.mine ? '' : ' class="oth"') + '><td><span class="car" title="All TMW details for this stop">\u25B8</span>' + (n + 1) + '</td><td><b>' + esc(st.type) + (st.ev ? ' ' + esc(st.ev) : '') + '</b><br>' + esc(st.name) + ((st.trk || st.drv) ? '<br><span class="s">' + (st.trk ? 'Truck ' + esc(st.trk) : '') + (st.drv ? ' \u00b7 ' + esc(st.drv) : '') + (st.mine ? '' : ' \u00b7 not his') + '</span>' : '') + '</td><td><div class="stw"><div class="stl">' + stt + '</div><div class="str">' + (function () { var m = st.os != null ? st.os : (st.arr && st.dep ? Math.round((new Date(st.dep.replace(' ', 'T')) - new Date(st.arr.replace(' ', 'T'))) / 60000) : null), r = ''; if (m != null && m >= 0) r += '<div><span class="s">On site</span> <b>' + (m >= 60 ? Math.floor(m / 60) + 'h ' + (m % 60) + 'm' : m + ' min') + '</b></div>'; if (st.late != null) r += st.late > 0 ? '<div class="bad">' + st.late + ' min late</div>' : '<div class="ok">On time</div>'; return r; })() + '</div></div></td></tr><tr class="dtl" hidden><td colspan="3">' + kv(st.f || []) + '</td></tr>'; }).join('');
        return '<div class="mu" style="margin-top:' + (oi ? 12 : 2) + 'px">Order ' + esc(o.no) + '</div><table class="dd-ot"><thead><tr><th>#</th><th>Name</th><th>Status</th></tr></thead><tbody>' + rows + '</tbody></table>';
      }).join('') + '</div>';
    }
    if (j.pay) hp += '<div class="dd-card"><h3>Pay, period ending ' + esc(j.pay.pe) + '</h3><div class="dd-kv">Status: <b>' + esc(j.pay.status) + '</b>' + (j.pay.wt != null ? '<br>Workbook: <b>$' + j.pay.wt.toFixed(2) + '</b>' : '') + (j.pay.jt != null ? '<br>Paymate: <b>$' + j.pay.jt.toFixed(2) + '</b>' : '') + '<br><a href="' + esc(j.pay.href) + '">Open the pay record</a></div></div>';
    h += hf + hp; $('ddCards').innerHTML = h; Array.prototype.forEach.call($('ddCards').querySelectorAll('.dd-or .car'), function (c) { c.addEventListener('click', function () { var host = c.closest('tr') || c.closest('.mu'), d = host.nextElementSibling; if (d) { d.hidden = !d.hidden; c.classList.toggle('open', !d.hidden); } }); }); $('ddCards').hidden = !h;
  }
  fetch(BASE + 'day-data.php?d=' + encodeURIComponent(DRV) + '&day=' + DAY, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
    if (!j.ok) { $('ddMsg').textContent = j.error || 'Could not load the day.'; return; }
    if (!j.win) { $('ddMsg').textContent = (j.notes || [])[0] || 'No log entries for this day.'; return; }
    TL = j.tl || []; var s = j.stats || {};
    var ex = []; TL.forEach(function (e, i) { if (e.warn) ex.push([i, e]); });
    $('ddExc').hidden = !ex.length;
    $('ddExc').innerHTML = ex.length ? '<h3>Inspection flags <span class="dd-red">(' + ex.length + ')</span></h3>' + ex.map(function (x) { return '<div class="dd-ex" data-i="' + x[0] + '"><span class="dd-red">&#9888;</span><span><b>' + esc(x[1].title.replace(/ \u00b7 \d+ defects?.*$/, '')) + '</b> <span class="dt">' + esc(tm(x[1].t)) + '</span><br>' + esc(x[1].warn) + '</span></div>'; }).join('') : '';
    Array.prototype.forEach.call($('ddExc').querySelectorAll('.dd-ex'), function (d) { d.addEventListener('click', function () { var li = $('ddTl').querySelector('.dd-ev[data-i="' + d.dataset.i + '"]'); if (li) { li.scrollIntoView({ block: 'center' }); li.classList.add('hi'); setTimeout(function () { li.classList.remove('hi'); }, 1600); } }); });
    $('ddMsg').hidden = true; $('ddUnits').textContent = j.units && j.units.length ? ' · Truck ' + j.units.join(', ') : '';
    var logged = (ms(j.win[1]) - ms(j.win[0])) / 60000, dr = s.drive || 0, shift = dr + (s.on || 0), av = j.avail;
    stat('sIn', tm(j.win[0])); stat('sOut', j.active ? '--' : tm(j.win[1])); stat('sOn', hm(s.on || 0)); stat('sMi', s.mi != null ? s.mi : '-'); stat('sPu', s.pickup || 0); stat('sDe', s.deliv || 0);
    stat('sSt', s.stops || 0); stat('sGa', s.gate || 0); stat('sFu', Math.round(s.fuelL || 0)); stat('sVi', s.viol || 0); stat('sSp', s.spd != null ? s.spd : '-'); stat('sYd', hm(s.yard || 0)); stat('sPP', (s.pre != null ? s.pre : '-') + ' / ' + (s.post != null ? s.post : '-') + ' min');
    $('ddLogged').textContent = hm(logged) + (j.active ? ' logged in so far (still in the truck)' : ' logged in');
    function gauge(id, bid, v, lim) { var max = lim * 60, left = Math.max(0, max - v); $(id).textContent = hm(v); $(id + 'L').textContent = hm(left); var p = Math.min(100, v / max * 100), b = $(bid); b.style.width = Math.max(p, v > 0 ? 2 : 0) + '%'; b.style.background = p >= 100 ? '#b23a2e' : p >= 85 ? '#c58a00' : '#2f9e5a'; if (p >= 100) $(id + 'L').parentNode.style.color = '#b23a2e'; }
    gauge('gDr', 'gDrB', dr, 13);
    function lc(el, sec) { el.style.color = sec <= 0 ? '#b23a2e' : sec < 3600 ? '#b23a2e' : sec < 7200 ? '#c58a00' : ''; }
    if (av && av.od != null) {   // Platform Science's own figures: ...Sec for the bar and colours, the h:mm text for display
      var p = Math.min(100, shift / (14 * 60) * 100), b = $('gShB');
      $('gSh').textContent = hm(shift); $('gShL').textContent = av.od <= 0 ? 'over by ' + hm(-av.od / 60) : hm(av.od / 60);
      b.style.width = Math.max(p, shift > 0 ? 2 : 0) + '%'; b.style.background = av.od <= 0 ? '#b23a2e' : av.od < 3600 ? '#b23a2e' : av.od < 7200 ? '#c58a00' : '#2f9e5a'; lc($('gShL').parentNode, av.od);
      var ax = []; if (av.el != null) ax.push('16 h elapsed: ' + (av.el <= 0 ? 'over by ' + hm(-av.el / 60) : hm(av.el / 60) + ' left')); if (av.ns) ax.push('stop by ' + tm(av.ns));
      if (ax.length) { $('ddAvail').textContent = ax.join(' \u00b7 '); $('ddAvail').hidden = false; lc($('ddAvail'), av.el == null ? 99999 : av.el); }
    } else gauge('gSh', 'gShB', shift, 14);
    var cyc = { lim: 70, days: 7 }, rl = (j.cyc && j.cyc.rule) || '';
    $('ddRule').textContent = rl; $('ddRule').hidden = !rl || /canada\s+south\s+of\s+60n?\s+cycle\s*1/i.test(rl);   // only shown when it is not the usual rule set
    if (av && av.cy != null && j.cycle != null) {   // today: Platform Science's hours left, so the bar matches theirs (used = limit - left)
      var cu = Math.max(0, cyc.lim * 60 - av.cy / 60), cb = $('gCyB'); $('gCy').textContent = hm(cu); $('gCyL').textContent = av.cy <= 0 ? 'over by ' + hm(-av.cy / 60) : hm(av.cy / 60);
      cb.style.width = Math.max(Math.min(100, cu / (cyc.lim * 60) * 100), cu > 0 ? 2 : 0) + '%'; cb.style.background = av.cy < 3600 ? '#b23a2e' : av.cy < 7200 ? '#c58a00' : '#2f9e5a'; lc($('gCyL').parentNode, av.cy);
    } else if (j.cycle != null) gauge('gCy', 'gCyB', j.cycle, cyc.lim); else { $('gCy').textContent = 'n/a'; $('gCyL').textContent = 'n/a'; }
    $('ddGrid').hidden = false; drawBar(j); drawFlt(); drawTl(); cards(j);
    return Promise.all([loadLeaflet(), fetch(BASE + 'gps-data.php?mode=track&d=' + encodeURIComponent(DRV) + '&day=' + DAY, { credentials: 'same-origin' }).then(function (r) { return r.json(); })]).then(function (res) { drawMap(res[1]); });
  }).catch(function () { $('ddMsg').textContent = 'Could not load the day.'; });
<?php endif; ?>
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
