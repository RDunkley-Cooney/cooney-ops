<?php
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-summary');
$orderedCsPages = get_ordered_child_pages('customer-summary');
$orderedCsPageKeys = array_column($orderedCsPages, 'PageKey');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Customer Summary</title>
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
  /* Same topbar used across Import/Fuel/Telematics Reports (includes/header.php). */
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
    width:44px; height:44px; border-radius:10px; flex-shrink:0; font-size:20px;
    display:flex; align-items:center; justify-content:center;
  }
  .card-icon.map{background:var(--navy); color:#f2ede1;}
  .card-icon.failures{background:var(--amber); color:#241300;}
  .card > div:nth-child(2){flex:1; min-width:0;}
  .card-title{font-family:'Iowan Old Style','Georgia',serif; font-size:17px; font-weight:700; color:var(--navy); margin:0 0 3px;}
  .card-desc{font-size:13px; color:var(--muted); line-height:1.4; margin:0;}
  .card-arrow{color:var(--muted); font-size:18px; flex-shrink:0;}
  footer{margin-top:28px; font-size:11px; color:var(--muted); text-align:center;}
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
    <a class="topbar-home" href="../">Intranet</a>
    <nav class="breadcrumb">Customer Summary</nav>
  </header>
  <div class="wrap">
  <div class="hub-3"><div class="hub-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div><div class="hub-mid">
    <h1>Customer Summary</h1>
    <p class="subtitle">Bulk Tank Operations visualization</p>
  
  <div class="cards" id="csCards" data-save-url="<?= h(BASE_URL) ?>/includes/save-page-order.php" data-order="<?= h(json_encode($orderedCsPageKeys)) ?>">
      <?php if (user_can_access_page('cs-map')): ?>
      <a class="card" href="map.php" data-page-key="cs-map">
        <div class="card-icon map">&#128506;</div>
        <div>
          <p class="card-title">Customer Hotspot Summary</p>
          <p class="card-desc">Interactive origin/destination map with filters, YoY breakdowns, and charts.</p>
        </div>
        <div class="card-arrow">&rarr;</div>
      </a>
      <?php endif; ?>
      <?php if (user_can_access_page('cs-lanes')): ?>
      <a class="card" href="lanes.php" data-page-key="cs-lanes">
        <div class="card-icon map" style="background:var(--amber2);">&#8644;</div>
        <div>
          <p class="card-title">Lane Analysis</p>
          <p class="card-desc">Pick an origin and see every destination it ships to, with volume/revenue per lane.</p>
        </div>
        <div class="card-arrow">&rarr;</div>
      </a>
      <?php endif; ?>
      <?php if (user_can_access_page('cs-daily')): ?>
      <a class="card" href="daily.php" data-page-key="cs-daily">
        <div class="card-icon map" style="background:#3f8f5f;">&#128197;</div>
        <div>
          <p class="card-title">Day / Week / Month Summary</p>
          <p class="card-desc">Same hotspot view for Yesterday, This Week, This Month, or Last Month, with drill-down to individual orders and automatic flagging of unusual miles or revenue per MT.</p>
        </div>
        <div class="card-arrow">&rarr;</div>
      </a>
      <?php endif; ?>
            <?php if (user_can_access_page('cs-errors')): ?>
      <a class="card" href="errors.php" data-page-key="cs-errors">
        <div class="card-icon failures" style="background:#c1443f;">&#9888;</div>
        <div>
          <p class="card-title">Error Reports</p>
          <p class="card-desc">Orders with $0 revenue, 0 billed miles, or weight under 5 MT, for Yesterday, This Week, This Month, Last Month, or This Year.</p>
        </div>
        <div class="card-arrow">&rarr;</div>
      </a>
      <?php endif; ?>
      <?php if (user_can_access_page('cs-accessorials')): ?>
      <a class="card" href="accessorials.php" data-page-key="cs-accessorials">
        <div class="card-icon failures" style="background:#9C6B12;">$</div>
        <div>
          <p class="card-title">Accessorial Analysis</p>
          <p class="card-desc">True accessorials by charge code, month and customer, with attach rate, S-invoice split and line detail.</p>
        </div>
        <div class="card-arrow">&rarr;</div>
      </a>
      <?php endif; ?>
      <?php if (in_array('cs-open', $orderedCsPageKeys, true) && user_can_access_page('cs-open')): ?>   <?php /* shown once sql/139 has registered the page: a card with no AppPages row cannot be reordered or saved */ ?>
      <a class="card" href="open.php" data-page-key="cs-open">
        <div class="card-icon failures" style="background:#c9762c;">&#9719;</div>
        <div>
          <p class="card-title">Open Orders</p>
          <p class="card-desc">Orders still in progress with their stage, status, driver and tractor. Add completed and transferred orders if needed.</p>
        </div>
        <div class="card-arrow">&rarr;</div>
      </a>
      <?php endif; ?>
      <?php if (user_can_access_page('cs-unlinked')): ?>
      <a class="card" href="unlinked.php" data-page-key="cs-unlinked">
        <div class="card-icon failures" style="background:#9C6B12;">$</div>
        <div>
          <p class="card-title">Unlinked S-invoice Charges</p>
          <p class="card-desc">Extra accessorials billed on S invoices that could not be matched to a parent order, so they are not in any customer report.</p>
        </div>
        <div class="card-arrow">&rarr;</div>
      </a>
      <?php endif; ?>
      <?php if (user_can_access_page('cs-regions')): ?>
      <a class="card" href="regions.php" data-page-key="cs-regions">
        <div class="card-icon map" style="background:#5f7fb8;">&#128506;</div>
        <div>
          <p class="card-title">Regions</p>
          <p class="card-desc">See which cities and destinations fall into each Ontario region, with a map, per-region tables, and the customers shipping to each city.</p>
        </div>
        <div class="card-arrow">&rarr;</div>
      </a>
      <?php endif; ?>
    </div>
  </div>
  <div class="hub-right"><?php if (function_exists('hub_side')) { try { hub_side(); } catch (Throwable $e) { /* side panel is optional */ } } ?></div>
  </div>
    <footer id="footerNote">Data refreshes automatically from the orders database</footer>
  </div>
  <script src="<?= h(BASE_URL) ?>/assets/reorder.js"></script>
  <script>
    (function () {
      const c = document.getElementById('csCards');
      IntranetReorder.init('.cards', 'customer-summary', c.dataset.saveUrl, JSON.parse(c.dataset.order || '[]'));
    })();
  </script>
  <script>
    fetch('api/meta.php').then(r => r.json()).then(meta => {
      if (!meta) return;
      const parts = [];
      let shownLatest = false;
      if (meta.latest_delivery_at) {   // local server time, no zone
        const L = new Date(meta.latest_delivery_at);
        if (!isNaN(L.getTime())) {
          parts.push('Latest delivery in data: ' + L.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' }) +
            ' at ' + L.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }));
          shownLatest = true;
        }
      }
      if (!shownLatest && meta.file_modified) {
        const d = new Date(meta.file_modified);
        if (!isNaN(d.getTime())) {
          parts.push('Latest delivery date in data: ' + d.toLocaleDateString('en-US', {
            year: 'numeric', month: 'short', day: 'numeric', timeZone: 'UTC',
          }));
        }
      }
      if (meta.loaded_at) {
        const r = new Date(meta.loaded_at);
        if (!isNaN(r.getTime())) {
          parts.push('Data last refreshed: ' + r.toLocaleDateString('en-US', {
            year: 'numeric', month: 'short', day: 'numeric',
          }) + ' at ' + r.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }));
        }
      }
      if (!parts.length) return;
      const el = document.getElementById('footerNote');
      el.textContent = '';
      parts.forEach((t, i) => { if (i) el.appendChild(document.createElement('br')); el.appendChild(document.createTextNode(t)); });
      if (meta.refresh_error) {
        el.appendChild(document.createElement('br'));
        const w = document.createElement('span');
        w.style.color = '#b3261e';
        w.textContent = 'The latest refresh attempt failed; showing the previous data.';
        el.appendChild(w);
      }
    }).catch(() => { /* leave the default footer text if this fails */ });
  </script>
</body>
</html>
