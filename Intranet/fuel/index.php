<?php
/**
 * Fuel Reporting hub - new branch off the primary Intranet index, added at
 * the user's request. No reports live under here yet -- this landing page
 * follows the same hub pattern as telematics/index.php (topbar + card list)
 * so the first Fuel report just gets dropped in as another <a class="card">
 * once there's a data source and a report to build.
 */
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_once __DIR__ . '/../includes/fuel-declined.php';
require_page_access('fuel');
$orderedFuelPages = get_ordered_child_pages('fuel');
$orderedFuelPageKeys = array_column($orderedFuelPages, 'PageKey');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Fuel Reporting</title>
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
  /* Same topbar used across Import/Gate/Telematics Reports (includes/header.php) -
     a plain div here (not a require) so this hub keeps the same look without
     pulling in header.php's other page-shell assumptions. */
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
  .empty-state{
    background:#fff; border:1px dashed var(--line); border-radius:14px;
    padding:28px 24px; text-align:center; color:var(--muted); font-size:13.5px; line-height:1.5;
  }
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
    <nav class="breadcrumb">Fuel Reporting</nav>
</header>
<div class="wrap">
  <?php fuel_declined_banner(); ?>
  <div class="hub-3"><div class="hub-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div><div class="hub-mid">
  <h1>Fuel Reporting</h1>
  <p class="subtitle">Fuel purchase, consumption, and cost reporting.</p>
  
  <div class="cards">
    <?php if (user_can_access_page('fuel-dashboard')): ?>
<a class="card" href="dashboard/" data-page-key="fuel-dashboard">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 3v18h18"/><path d="M8 17v-5"/><path d="M13 17V8"/><path d="M18 17v-3"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Overview</div>
        <div class="card-desc">Litres, cost and L/100 km at a glance, with litres bought checked against engine fuel by truck.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>
    <?php if (user_can_access_page('fuel-compare')): ?>
<a class="card" href="summary/compare/" data-page-key="fuel-compare">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Fuel Comparison</div>
        <div class="card-desc">Side-by-side fuel totals, trend, and truck-by-truck breakdown across two or more sets of filters.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('fuel-telematics-compare')): ?>
<a class="card" href="telematics-compare/" data-page-key="fuel-telematics-compare">
      <div class="card-icon" style="background:var(--navy2, #1c3457);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Fuel vs Telematics</div>
        <div class="card-desc">Fuel Reporting miles and fuel compared with telematics trips and the GPS odometer, per unit and period.</div>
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
IntranetReorder.init('.cards', 'fuel', '<?= h(BASE_URL) ?>/includes/save-page-order.php', <?= json_encode($orderedFuelPageKeys) ?>);
</script>
</body>
</html>
