<?php
/**
 * Telematics hub - lists the sub-reports living under /telematics/
 * (GPS vehicle activity, Truck trip summary, Driver activity summary),
 * styled to match the Operational Metrics index pattern used elsewhere
 * in the portal.
 */
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('telematics');
$orderedTelematicsPages = get_ordered_child_pages('telematics');
$orderedTelematicsPageKeys = array_column($orderedTelematicsPages, 'PageKey');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Telematics</title>
<style>
  :root{
    --navy:#12233d; --amber:#e8964a; --amber2:#c9762c; --green2:#2c6e46;
    --paper:#f4f2ec; --ink:#1b2430; --muted:#5c6b82; --line:#e4e0d6;
  }
  *{box-sizing:border-box;}
  body{
    margin:0; background:var(--paper); color:var(--ink);
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  /* Same topbar used across Import/Gate Reports (includes/header.php), reused here
     so every section of the Intranet has the same Home + breadcrumb bar. */
  .topbar{
    background:#17212B; color:#fff; padding:10.5px 24px;
    display:flex; align-items:baseline; gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .topbar-home{ color:#fff; text-decoration:none; font-weight:600; letter-spacing:.01em; }
  .topbar .breadcrumb{ color:#C7D2DB; font-size:13px; }
  .wrap{max-width:1320px; margin:0 auto; padding:40px 24px 30px;}
  h1{
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:32px; font-weight:700;
    margin:0 0 6px; color:var(--navy);
  }
  .subtitle{font-size:14px; color:var(--muted); margin:0 0 28px;}
  .cards{display:grid; grid-template-columns:repeat(3, 1fr); gap:16px;}
  @media (max-width:1000px){ .cards{grid-template-columns:repeat(2, 1fr);} }
  @media (max-width:640px){ .cards{grid-template-columns:1fr;} }
  .card{
    display:flex; align-items:center; gap:16px; background:#fff; border-radius:14px;
    padding:18px 20px; box-shadow:0 1px 3px rgba(18,35,61,.08); text-decoration:none; color:inherit;
    border:1px solid transparent; transition:box-shadow .15s ease, border-color .15s ease, transform .15s ease;
  }
  .card:hover{box-shadow:0 6px 16px rgba(18,35,61,.12); border-color:var(--line); transform:translateY(-1px);}
  .card-icon{
    width:44px; height:44px; border-radius:10px; flex-shrink:0;
    display:flex; align-items:center; justify-content:center;
  }
  .card-icon svg{width:22px; height:22px;}
  .card-body{flex:1; min-width:0;}
  .card-title{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; font-size:17px; font-weight:700; color:var(--navy); margin-bottom:3px;}
  .card-desc{font-size:13px; color:var(--muted); line-height:1.4;}
  .card-arrow{color:var(--muted); font-size:18px; flex-shrink:0;}
  /* Hub cards at two-thirds size, all the same height as the Home page cards */
  .cards{grid-template-columns:repeat(3, minmax(0,1fr)); gap:14px; max-width:900px;}
  @media (max-width:800px){ .cards{grid-template-columns:repeat(2, minmax(0,1fr));} }
  @media (max-width:520px){ .cards{grid-template-columns:1fr;} }
  .card{height:96px; padding:0 16px; gap:12px; border-radius:8px; border:1px solid var(--line); overflow:hidden;}
  .card-icon{width:30px; height:30px; border-radius:7px;}
  .card-icon svg{width:16px; height:16px;}
  .card-title{font-size:14px; margin-bottom:2px;}
  .card-desc{font-size:12px; line-height:1.35; display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden;}
  .card-arrow{font-size:14px;}
  /* Three panels like the Home page: 1/4 (free), 1/2 (cards), 1/4 (checklist and My pages) */
  .wrap{max-width:none !important;}
  .hub-3{display:grid; grid-template-columns:minmax(0,0.75fr) minmax(0,2.25fr) minmax(0,0.75fr); gap:24px; align-items:start;}
  .hub-3 .cards{max-width:none;}
  .hub-left h1,.hub-mid h1{margin-top:0;} .hub-left .subtitle{margin-bottom:12px;}
  @media (max-width:1000px){ .hub-3{grid-template-columns:minmax(0,1fr);} .hub-right{order:2;} }
  /* one font throughout (the headings used a serif) */
  h1, h2, h3, .card-title{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
</style>
</head>
<body>
<header class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb">Telematics Reports</nav>
</header>
<div class="wrap">
  <div class="hub-3"><div class="hub-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div><div class="hub-mid">
  <h1>Telematics Reports</h1>
  <p class="subtitle">Truck and driver reports from the ELD, GPS and PeopleNet data.</p>
  <div class="cards">
    <?php if (user_can_access_page('telematics-gps')): ?>
<a class="card" href="gps/" data-page-key="telematics-gps">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/>
          <circle cx="12" cy="10" r="3"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">GPS Reports</div>
        <div class="card-desc">Live map, ping log, trip start/stop detection, and breadcrumb trails from the imported GPS data.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-truck')): ?>
<a class="card" href="truck/" data-page-key="telematics-truck">
      <div class="card-icon" style="background:var(--amber2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M1 3h13v13H1z"/>
          <path d="M14 8h4l4 4v4h-8V8Z"/>
          <circle cx="6" cy="18" r="2"/>
          <circle cx="17.5" cy="18" r="2"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Truck Reports</div>
        <div class="card-desc">Trip-level fuel economy, idle time, and speed compliance from the truck import.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-driver')): ?>
<a class="card" href="driver/" data-page-key="telematics-driver">
      <div class="card-icon" style="background:var(--green2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="8" r="4"/>
          <path d="M4 21c0-4.4 3.6-8 8-8s8 3.6 8 8"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Driver Reports</div>
        <div class="card-desc">Per-driver daily activity, distance, and speed rolled up from the GPS data.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-driver-log')): ?>
<a class="card" href="driver-log/" data-page-key="telematics-driver-log">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Driver Log</div>
        <div class="card-desc">One driver's ELD log for a day: a 24-hour bar, every status change with truck and city, and the notes on each.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-driver-day')): ?>
<a class="card" href="driver-day/" data-page-key="telematics-driver-day">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Driver Day</div>
        <div class="card-desc">One driver's whole day on one screen: duty status, route, stops, deliveries, gate, fuel, violations and pay.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-hours-available')): ?>
<a class="card" href="hours-available/" data-page-key="telematics-hours-available">
      <div class="card-icon" style="background:var(--green2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/><path d="M12 3v2"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Driver Hours &amp; Logins</div>
        <div class="card-desc">Driving, shift, break and cycle time each driver has left under the hours-of-service rules, when they last logged in and out of a truck, and every login and logout.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-speedgauge')): ?>
<a class="card" href="speedgauge/" data-page-key="telematics-speedgauge">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M4 17a8 8 0 1 1 16 0"/><path d="M12 17l4-5"/><circle cx="12" cy="17" r="1"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">SpeedGauge</div>
        <div class="card-desc">Speeding incidents with a map, driver and truck rankings, Safety Scores, and Cooney against other Canadian fleets.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-speedgauge-dashboard')): ?>
<a class="card" href="speedgauge-dashboard/" data-page-key="telematics-speedgauge-dashboard">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="12" width="4" height="8"/><rect x="10" y="6" width="4" height="14"/><rect x="17" y="9" width="4" height="11"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">SpeedGauge Dashboard</div>
        <div class="card-desc">Fleet speeding at a glance: every driver ranked, then a one-driver dashboard with score, weekly trend, speed groups, highway vs city and a map.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-violations')): ?>
<a class="card" href="violations/" data-page-key="telematics-violations">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M12 3 2 20h20L12 3Z"/><path d="M12 10v4"/><path d="M12 17h.01"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Violations</div>
        <div class="card-desc">Hours-of-service violations and warnings, actual and probable, by driver, with open ones and driving done in violation.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-yard-check')): ?>
<a class="card" href="asset-locations/" data-page-key="telematics-yard-check">
      <div class="card-icon" style="background:#5c6b82;">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M12 21s-6-5.6-6-10a6 6 0 0 1 12 0c0 4.4-6 10-6 10z"/><circle cx="12" cy="11" r="2"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Asset Locations</div>
        <div class="card-desc">Every active tractor, trailer and driver with where it is now, and whether each trailer is hooked or dropped.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('telematics-511-map')): ?>
<a class="card" href="ontario-511/" data-page-key="telematics-511-map">
      <div class="card-icon" style="background:#c0392b;">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 4 3 6.5v13L9 17l6 3 6-2.5v-13L15 7 9 4z"/><path d="M9 4v13M15 7v13"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Ontario 511 Map</div>
        <div class="card-desc">Tractors and Ontario 511 closures, roadwork, cameras, truck rest areas, service centres and inspection stations on one map.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>


    <?php if (user_can_access_page('telematics-combined')): ?>
<a class="card" href="combined/" data-page-key="telematics-combined">
      <div class="card-icon" style="background:#8a2e2e;">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="3" width="7" height="7" rx="1.5"/>
          <rect x="14" y="3" width="7" height="7" rx="1.5"/>
          <rect x="3" y="14" width="7" height="7" rx="1.5"/>
          <path d="M17.5 14v7M14 17.5h7"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Combined Report</div>
        <div class="card-desc">Truck trips, driver scorecards, and GPS pings merged into one report, with a Driver-Day / Unit-Day toggle and pings as a drill-down.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>
  </div>
  </div>
  <div class="hub-right"><?php if (function_exists('hub_side')) { try { hub_side(); } catch (Throwable $e) { /* side panel is optional */ } } ?></div>
  </div>
</div>
<script src="<?= h(BASE_URL) ?>/assets/reorder.js"></script>
<script>
IntranetReorder.init('.cards', 'telematics', '<?= h(BASE_URL) ?>/includes/save-page-order.php', <?= json_encode($orderedTelematicsPageKeys) ?>);
</script>
</body>
</html>
