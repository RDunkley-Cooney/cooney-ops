<?php
/**
 * The Fuel section's shell: the blue left menu and page card, in the Data Check look (dc_css / dc_side in it/deliveries/nav.php).
 * A Fuel page calls fuel_shell_start('<page key>') right after includes/header.php and fuel_shell_end() before includes/footer.php;
 * fuel_shell_head('Title', $controlsHtml) draws the white header card (title, date, controls on the right). The menu is defined once, here.
 */
require_once __DIR__ . '/../it/deliveries/nav.php';

function fuel_menu(): array {
    $m = [
    ['fuel-dashboard', 'Overview', 'dashboard/', '<path d="M3 3v18h18"/><path d="M8 17v-5"/><path d="M13 17V8"/><path d="M18 17v-3"/>'],
    ['fuel-summary', 'Fuel Summary Report', 'summary/', '<path d="M3 22h12"/><path d="M4 9h10"/><path d="M4 22V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v18"/><path d="M15 8h1a2 2 0 0 1 2 2v1a1 1 0 0 0 1 1 1 1 0 0 0 1-1V7.5a1.5 1.5 0 0 0-.44-1.06L18 4.9"/>'],
    ['fuel-compare', 'Fuel Comparison', 'summary/compare/', '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>'],
    ['fuel-pricing', 'Fuel Pricing', 'pricing/', '<circle cx="12" cy="12" r="9"/><path d="M12 7v10M15 9.5c0-1.4-1.34-2.5-3-2.5s-3 1.1-3 2.5 1.34 2 3 2 3 .6 3 2-1.34 2.5-3 2.5-3-1.1-3-2.5"/>'],
    ['fuel-broker-chargeback', 'Broker Chargeback', 'broker-chargeback/', '<rect x="2" y="7" width="20" height="13" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/><path d="M2 13h20"/><circle cx="12" cy="13" r="2.5"/>'],
    ['fuel-broker-pay-fuel', 'Broker Pay Fuel Check', 'broker-pay-fuel.php', '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>'],
    ['fuel-telematics-compare', 'Fuel vs Telematics', 'telematics-compare/', '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>'],
    ['fuel-pto-rebate', 'PTO Fuel Rebate', 'pto-rebate/', '<path d="M12 3v12M8 11l4 4 4-4"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>'],
    ['fuel-transactions', 'Fuel Transactions', 'transactions/', '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16"/>'],
    ['fuel-reconciliation', 'Fuel Reconciliation', 'reconciliation/', '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9"/>'],
    ['fuel-fraud', 'Fraud Charges', 'fraud/', '<path d="M12 3l9 16H3z"/><path d="M12 10v4M12 17h.01"/>'],
    ['fuel-declined', 'Declined Fuel Cards', 'declined/', '<circle cx="12" cy="12" r="9"/><path d="M6 6l12 12"/>'],
    ['fuel-cards', 'Fuel Cards', 'cards/', '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>'],
    ['fuel-fillups', 'Fuel Fill-ups', 'fill-ups/', '<path d="M3 22h12"/><path d="M4 22V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v18"/><path d="M4 10h8"/><path d="M15 8h1a2 2 0 0 1 2 2v7a1.5 1.5 0 0 0 3 0V8l-3-3"/>'],
    ['fuel-yard-tanks', 'Yard Tanks', 'yard-tanks/', '<rect x="4" y="5" width="16" height="15" rx="3"/><path d="M4 13c3-2 5 2 8 0s5 2 8 0"/>'],
    ['fuel-yard-dips', 'Yard Dips and Deliveries', 'yard-dips/', '<rect x="4" y="5" width="16" height="15" rx="3"/><path d="M4 13c3-2 5 2 8 0s5 2 8 0"/>'],
    ['fuel-yard-check', 'Yard Fuel Check', 'yard-check/', '<path d="M3 22h12"/><path d="M4 22V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v18"/><path d="M4 10h8"/><path d="M9 15l2 2 4-4" transform="translate(7 -1)"/>'],
];
    $out = [];
    foreach ($m as $x) if (user_can_access_page($x[0])) { $x[2] = BASE_URL . '/fuel/' . $x[2]; $out[] = $x; }
    // Overview stays first; everything else is A to Z by name
    $first = []; $rest = [];
    foreach ($out as $x) { if ($x[0] === 'fuel-dashboard') $first[] = $x; else $rest[] = $x; }
    usort($rest, function ($p, $q) { return strcasecmp($p[1], $q[1]); });
    return array_merge($first, $rest);
}
function fuel_shell_start(string $on, ?array $menu = null, string $brand = 'Fuel', ?string $brandIcon = null): void {
    echo '<div class="pp-full"></div>';
    dc_css();
    echo '<style>
.dbx-head { background: var(--panel, #fff); border: 1px solid var(--line, #e1e6ef); border-radius: 10px; padding: 0 16px; box-sizing: border-box; height: 52px; min-height: 52px; flex-wrap: nowrap; } .dbx-head h2 small { font-size: 13px; font-weight: 500; color: var(--ink-soft); margin-left: 6px; } .dbx-ctl { display: flex; gap: 10px; margin: 0; } .dbx-ctl label { font-size: 11px; color: var(--ink-soft); display: flex; align-items: center; gap: 5px; } .dbx-ctl select { font-size: 12px; padding: 3px 6px; }
.dbx-head { display: flex; align-items: center; gap: 12px; flex-wrap: nowrap; } .dbx-head .dbx-ctl { margin-left: auto; } .dbx-head h2 { margin: 0 !important; padding: 0 !important; border: 0 !important; font-size: 18px; line-height: 1.2; } .dbx-head h2::before, .dbx-head h2::after { display: none !important; } .dbx-ttl { display: flex; align-items: baseline; gap: 12px; min-width: 0; } .dbx-head h2 { display: flex !important; align-items: baseline; gap: 8px; } .dbx-head h2 small { margin: 0 !important; line-height: 1.2; } .dbx-head > .dim { line-height: 1.2; } .dbx-hist { background: #fdf0d3; border: 1px solid #e8cf8f; color: #8a5a00; border-radius: 8px; padding: 6px 12px; font-size: 12px; } .dbx-head .dbx-pill { font-size: 12px; padding: 3px 11px; }
.fx-card { background: var(--panel, #fff); border: 1px solid var(--line, #e1e6ef); border-radius: 10px; padding: 10px 16px 14px; box-sizing: border-box; }
.dc-app > .dc-main { display: flex; flex-direction: column; }
.fx-stack { display: flex; flex-direction: column; gap: 6px; padding: 6px 10px 10px; min-width: 0; flex: 1 1 auto; }
.fx-stack > .fx-card { flex: 1 1 auto; }
.fx-stack > .dbx-head, .fx-stack > .stat-bar { flex: none !important; }
.fx-stack > .stat-bar { height: auto !important; overflow: visible !important; }   /* ui-standard.css pins a stat bar to 48px; tiles may wrap to a second row */   /* never squeezed by the tiles below */   /* the white box and the blue menu both run the full height of the window */
.dc-app { min-height: calc(100vh - 120px); margin-top: 0 !important; }
.fx-load { position: fixed; bottom: 26px; left: 50%; transform: translateX(-50%); z-index: 9999; display: none; align-items: center; gap: 8px; background: #fff; color: var(--accent, #2b5d8a); border: 1px solid var(--accent, #2b5d8a); border-radius: 999px; padding: 4px 14px 4px 10px; font: 600 12.5px/1.2 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; box-shadow: 0 3px 12px rgba(20,40,70,.22); }
.fx-load.on { display: inline-flex; }
.fx-load i { width: 10px; height: 10px; border-radius: 50%; background: var(--accent, #2b5d8a); animation: fxpulse 1s ease-in-out infinite; }
@keyframes fxpulse { 0%, 100% { transform: scale(.6); opacity: .45; } 50% { transform: scale(1); opacity: 1; } }
.fx-busy .fx-stack { opacity: .55; transition: opacity .15s; pointer-events: none; }
.fx-stack.fx-fit { height: var(--fxh, auto); flex: none; overflow: hidden; }
.fx-stack.fx-fit > .fx-card { min-height: 0; overflow: auto; }
</style>';
    dc_side($brand, $brandIcon ?? '<path d="M3 22h12"/><path d="M4 22V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v18"/><path d="M4 10h8"/>', $menu ?? fuel_menu(), $on);
    echo '<div class="fx-stack">';
}
/** For a page that is slow to build: call right after fuel_shell_start() and before the queries, so the menu and a "Loading data" pill reach the browser at once; call fuel_shell_loaded() when the page content is about to be written. */
function fuel_shell_loading(): void {
    echo '<div class="fx-load on" id="fxEarly" role="status" aria-live="polite"><i></i>Loading data&hellip;</div>';
    // fix the page height straight away: the normal sizing script sits at the end of the page, so until the whole page has arrived the tiles would be as tall as their content and then shrink to fit
    echo '<script>(function () { var a = document.querySelector(".fx-stack"); if (!a || window.innerWidth < 1100 || window.innerHeight < 620) return; var top = a.getBoundingClientRect().top + window.pageYOffset; a.style.setProperty("--fxh", Math.max(400, window.innerHeight - top - 14) + "px"); a.classList.add("fx-fit"); })();</script>';
    echo str_repeat(' ', 1024) . "\n"; if (function_exists('ob_get_level')) while (ob_get_level() > 0) @ob_end_flush(); @flush();
}
/** Re-fix the page height once the title row and pills are in place (they push the tiles down), so it does not change again when the rest arrives. */
function fuel_shell_fit_now(): void { echo '<script>(function () { var a = document.querySelector(".fx-stack"); if (!a || window.innerWidth < 1100 || window.innerHeight < 620) return; a.classList.remove("fx-fit"); a.style.removeProperty("--fxh"); var top = a.getBoundingClientRect().top + window.pageYOffset; a.style.setProperty("--fxh", Math.max(400, window.innerHeight - top - 14) + "px"); a.classList.add("fx-fit"); })();</script>'; }
/** The pill stays until the browser has finished the whole page (the tab spinner stops), not just until the first tiles are in. */
function fuel_shell_loaded(): void { echo '<script>(function () { function gone() { var e = document.getElementById("fxEarly"); if (e) e.remove(); } if (document.readyState === "complete") gone(); else window.addEventListener("load", function () { setTimeout(gone, 150); }); })();</script>'; }
function fuel_shell_head(string $title, string $controls = '', string $sub = ''): void {
    echo '<div class="dbx-head"><div class="dbx-ttl"><h2>' . htmlspecialchars($title) . ' <small>' . htmlspecialchars(date('l, M j')) . '</small></h2>' . ($sub !== '' ? '<span class="dim">' . htmlspecialchars($sub) . '</span>' : '') . '</div><span style="flex:1"></span>' . $controls . '</div>';
}
function fuel_shell_end(): void {
    echo '</div></div></div>';
    echo '<div class="fx-load" id="fxLoad" role="status" aria-live="polite"><i></i>Loading data&hellip;</div>';
    echo '<script>(function () { var p = document.getElementById("fxLoad"); if (!p) return; function on() { p.classList.add("on"); document.body.classList.add("fx-busy"); } function off() { p.classList.remove("on"); document.body.classList.remove("fx-busy"); }
  var skip = false; document.addEventListener("click", function (e) { var l = e.target.closest ? e.target.closest("a[href]") : null; skip = !!(l && (/^(mailto|tel|sms|callto):/i.test(l.getAttribute("href") || "") || l.hasAttribute("download") || /\/rates\/document\.php\?/.test(l.getAttribute("href") || ""))); if (skip) setTimeout(function () { skip = false; }, 1500); }, true);   // an email / phone link opens another app and a file download (a link with the download attribute, or a Customer Rates document) never leaves the page, so no loading pill for them
  window.addEventListener("beforeunload", function () { if (skip) return; setTimeout(on, 0); setTimeout(off, 20000); }); window.addEventListener("pageshow", off); })();</script>';
    echo '<script>(function () { var a = document.querySelector(".fx-stack"); if (!a) return;
  function fit() { a.classList.remove("fx-fit"); a.style.removeProperty("--fxh"); if (window.innerWidth < 1100 || window.innerHeight < 620) return; var top = a.getBoundingClientRect().top + window.pageYOffset; a.style.setProperty("--fxh", Math.max(400, window.innerHeight - top - 14) + "px"); a.classList.add("fx-fit"); }
  fit(); window.addEventListener("resize", fit); window.addEventListener("load", fit); })();</script>';
}
