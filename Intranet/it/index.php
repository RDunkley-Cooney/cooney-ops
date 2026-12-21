<?php
/**
 * IT Reports hub -- built empty, matching the telematics/index.php and fuel/index.php
 * landing-page pattern (topbar + card list), ready for report pages to be added under it
 * the same way fuel/location-xref.php was added under fuel/index.php: a new card here,
 * a new file, and a row in a Seed-*-AppPage.sql script (see sql/34_Seed-IT-AppPage.sql).
 */
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('it');
$orderedItPages = get_ordered_child_pages('it');
$orderedItPageKeys = array_column($orderedItPages, 'PageKey');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>IT Reports</title>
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
    <nav class="breadcrumb">IT Reports</nav>
</header>
<div class="wrap">
  <div class="hub-3"><div class="hub-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div><div class="hub-mid">
  <h1>IT Reports</h1>
  <p class="subtitle">Reports for internal IT use.</p>
  
  <div class="cards">
    <?php if (user_can_access_page('it-logins')): ?>
<a class="card" href="logins/" data-page-key="it-logins">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="4" y="4" width="16" height="16" rx="2"/>
          <path d="M9 8h6M9 12h6M9 16h4"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Login Activity Report</div>
        <div class="card-desc">Domain login/logoff sessions by user and machine -- who's on now, session history, and anything unusual.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>



    <?php if (user_can_access_page('it-data-health')): ?>
<a class="card" href="data-health/" data-page-key="it-data-health">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 12h4l3-8 4 16 3-8h4"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Data Health</div>
        <div class="card-desc">The morning work list: every failing data check in one place, with a note to clear what is known.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('it-deliveries')): ?>
<a class="card" href="deliveries/" data-page-key="it-deliveries">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="5" width="18" height="15" rx="2"/><path d="M3 10h18M8 3v4M16 3v4M8 14l2 2 4-4"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Data Check</div>
        <div class="card-desc">One page to see whether your data loaded and is correct: what needs you, import history, exceptions, validation and reporting.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('it-phone-calls')): ?>
<a class="card" href="phone-calls/" data-page-key="it-phone-calls">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Phone Calls</div>
        <div class="card-desc">Inbound, outbound and missed calls from the phone system: volume, answered %, missed calls, ring groups and extensions. Data is through yesterday.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

    <?php if (user_can_access_page('it-lists')): ?>
<a class="card" href="<?= h(BASE_URL) ?>/lists/" data-page-key="it-lists">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/>
          <circle cx="3.5" cy="6" r="1"/><circle cx="3.5" cy="12" r="1"/><circle cx="3.5" cy="18" r="1"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Lists</div>
        <div class="card-desc">Every cross-reference and master list in one place -- locations, customer GPS names, fuel and gate names, service drivers, vehicles and trailers.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>

  </div>
  </div>
  <div class="hub-right"><?php if (function_exists('hub_side')) { try { hub_side(); } catch (Throwable $e) { /* side panel is optional */ } } ?></div>
  </div>
  <?php if (empty($orderedItPages)): ?>
    <p class="empty">No reports here yet -- this section is ready for the first one to be added.</p>
  <?php endif; ?>
</div>
<script src="<?= h(BASE_URL) ?>/assets/reorder.js"></script>
<script>
IntranetReorder.init('.cards', 'it', '<?= h(BASE_URL) ?>/includes/save-page-order.php', <?= json_encode($orderedItPageKeys) ?>);
</script>
</body>
</html>
