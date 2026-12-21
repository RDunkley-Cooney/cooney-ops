<?php
/**
 * Maintenance Reports hub -- built empty, same pattern as it/index.php (topbar + card list):
 * add a report by putting a new card here, a new page under maintenance/, and a row in a
 * Seed-*-AppPage.sql script (see sql/57_Seed-Maintenance-AppPage.sql for the hub itself).
 */
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('maintenance');
require __DIR__ . '/_asset.php';

$orderedMaintPages = get_ordered_child_pages('maintenance');
$orderedMaintPageKeys = array_column($orderedMaintPages, 'PageKey');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Maintenance</title>
<style>
  :root{
    --navy:#12233d; --amber:#e8964a; --amber2:#c9762c; --green2:#2c6e46;
    --paper:#f4f2ec; --ink:#1b2430; --muted:#5c6b82; --line:#e4e0d6;
  }
  *{box-sizing:border-box;}
  body{
    margin:0; background:var(--paper); color:var(--ink);
    font-family:'Helvetica Neue',Arial,sans-serif;
  }
  /* Same topbar used across Import/Fuel/Gate/Telematics Reports (includes/header.php) -
     a plain div here (not a require) so this hub keeps the same look without pulling in
     header.php's other page-shell assumptions. */
  .topbar{
    background:#17212B; color:#fff; padding:10.5px 24px;
    display:flex; align-items:baseline; gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .topbar-home{ color:#fff; text-decoration:none; font-weight:600; letter-spacing:.01em; }
  .topbar .breadcrumb{ color:#C7D2DB; font-size:13px; }
  .wrap{max-width:1320px; margin:0 auto; padding:40px 24px 30px;}
  h1{
    font-family:'Iowan Old Style','Georgia',serif; font-size:32px; font-weight:700;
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
  .card-title{font-family:'Iowan Old Style','Georgia',serif; font-size:17px; font-weight:700; color:var(--navy); margin-bottom:3px;}
  .card-desc{font-size:13px; color:var(--muted); line-height:1.4;}
  .card-arrow{color:var(--muted); font-size:18px; flex-shrink:0;}
  .badge{display:inline-block; vertical-align:middle; margin-left:6px; background:var(--amber2); color:#fff; font-family:'Helvetica Neue',Arial,sans-serif; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px;}
  .empty{font-size:14px; color:var(--muted); background:#fff; border:1px dashed var(--line); border-radius:14px; padding:24px; text-align:center;}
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
    <nav class="breadcrumb">Maintenance</nav>
</header>
<div class="wrap">
  <div class="hub-3"><div class="hub-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div><div class="hub-mid">
  <h1>Maintenance</h1>
  <p class="subtitle">Maintenance reporting.</p>
  
  <div class="cards">
    <?php if (user_can_access_page('maintenance-annual-safety')): ?>
<a class="card" href="annual-safety/" data-page-key="maintenance-annual-safety">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M12 3l8 3v6c0 4.5-3.2 8.2-8 9-4.8-.8-8-4.5-8-9V6l8-3z"/>
          <path d="M9 12l2 2 4-4"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Annual Safety Status</div>
        <div class="card-desc">Every unit's last annual safety, next due date and how far through its interval it is.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('maintenance-annual-safety-history')): ?>
<a class="card" href="annual-safety-history/" data-page-key="maintenance-annual-safety-history">
      <div class="card-icon" style="background:var(--amber2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="9"/>
          <path d="M12 7v5l3 3"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Annual Safety History</div>
        <div class="card-desc">Completed annual safety work orders by unit and unit type -- days between safeties and days late.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('maintenance-pm-status')): ?>
<a class="card" href="pm-status/" data-page-key="maintenance-pm-status">
      <div class="card-icon" style="background:var(--green2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18v3h3l6.3-6.3a4 4 0 0 0 5.4-5.4l-2.4 2.4-2.1-.6-.6-2.1 2.5-2.7z"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">PM Status</div>
        <div class="card-desc">Preventative maintenance items by unit and component -- last done, next due and how far through each interval.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('maintenance-odometer-exceptions')): ?>
<a class="card" href="odometer-exceptions/" data-page-key="maintenance-odometer-exceptions">
      <div class="card-icon" style="background:var(--green2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Odometer Check</div>
        <div class="card-desc">Each current truck's odometer history in TMT marked OK or Check -- jumps, backwards or double-counted readings that inflate PM Utilization.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('maintenance-open-work-orders')): ?>
<a class="card" href="open-work-orders/" data-page-key="maintenance-open-work-orders">
      <div class="card-icon" style="background:var(--green2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h9"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Open Work Orders</div>
        <div class="card-desc">Every work order not yet closed in TMT, with age and section status, so they can be reviewed and closed.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('maintenance-inspections')): ?>
<a class="card" href="inspections/" data-page-key="maintenance-inspections">
      <div class="card-icon" style="background:var(--amber2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Inspections</div>
        <div class="card-desc">Driver pre-trip, inter-trip and post-trip inspections from Platform Science: open defects, repair status, unit history and driver activity.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>
    <?php if (user_can_access_page('maintenance-pm-history')): ?>
<a class="card" href="pm-history/" data-page-key="maintenance-pm-history">
      <div class="card-icon" style="background:var(--green2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18v3h3l6.3-6.3a4 4 0 0 0 5.4-5.4l-2.4 2.4-2.1-.6-.6-2.1 2.5-2.7z"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">PM History</div>
        <div class="card-desc">Completed preventative maintenance work orders by unit and component -- days between PMs and days late.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>
<?php if (user_can_access_page('maintenance-alarms')): ?>
<a class="card" href="alarms/" data-page-key="maintenance-alarms">
      <div class="card-icon" style="background:var(--fail,#b23a2e);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Truck Alarms</div>
        <div class="card-desc">Alarms from the trucks &mdash; fuel drops, battery, ignition, DPF, DEF and sudden stops &mdash; on a table and a map.</div>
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
IntranetReorder.init('.cards', 'maintenance', '<?= h(BASE_URL) ?>/includes/save-page-order.php', <?= json_encode($orderedMaintPageKeys) ?>);
</script>
</body>
</html>
