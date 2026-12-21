<?php
/**
 * Telematics hub - lists the sub-reports living under /telematics/
 * (GPS vehicle activity, Truck trip summary, Driver activity summary),
 * styled to match the Operational Metrics index pattern used elsewhere
 * in the portal.
 */
require __DIR__ . '/../includes/functions.php';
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
    font-family:'Helvetica Neue',Arial,sans-serif;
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
  .wrap{max-width:760px; margin:0 auto; padding:40px 24px 30px;}
  h1{
    font-family:'Iowan Old Style','Georgia',serif; font-size:32px; font-weight:700;
    margin:0 0 6px; color:var(--navy);
  }
  .subtitle{font-size:14px; color:var(--muted); margin:0 0 28px;}
  .cards{display:flex; flex-direction:column; gap:16px;}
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
  <div class="cards">
    <a class="card" href="gps/">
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

    <a class="card" href="truck/">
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

    <a class="card" href="driver/">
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

    <a class="card" href="pings/">
      <div class="card-icon" style="background:#5c6b82;">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="3"/>
          <path d="M12 2v4M12 18v4M2 12h4M18 12h4M5 5l2.5 2.5M16.5 16.5 19 19M19 5l-2.5 2.5M7.5 16.5 5 19"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">GPS Pings</div>
        <div class="card-desc">Raw ping-level data across drivers and units together, with a map and a sortable, filterable table.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>

    <a class="card" href="combined/">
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
  </div>
</div>
</body>
</html>
