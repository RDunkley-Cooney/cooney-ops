<?php
/**
 * Payables hub -- same pattern as maintenance/index.php (topbar + card list). Add a payables area by putting a new
 * card here, a new page under payables/, and a row in an AppPages seed script (see sql/111 for IT Payables).
 */
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('payables');
$orderedPayPages = get_ordered_child_pages('payables');
$orderedPayPageKeys = array_column($orderedPayPages, 'PageKey');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Payables</title>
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
    <nav class="breadcrumb">Payables</nav>
</header>
<div class="wrap">
  <div class="hub-3"><div class="hub-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div><div class="hub-mid">
  <h1>Payables</h1>
  <p class="subtitle">Vendor and contract driver invoices and the rates we pay.</p>
  
  <div class="cards">
    <?php if (user_can_access_page('payables-it')): ?>
<a class="card" href="it/" data-page-key="payables-it">
      <div class="card-icon" style="background:var(--amber2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="4" y="3" width="16" height="18" rx="2"/>
          <path d="M8 8h8M8 12h8M8 16h5"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">IT Payables</div>
        <div class="card-desc">IT vendor invoices since 2020 -- vendors and accounts, services with their rates, and every invoice with its line items.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>
    <?php if (user_can_access_page('payables-washes')): ?>
<a class="card" href="washes/" data-page-key="payables-washes">
      <div class="card-icon" style="background:var(--green2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Wash Payables</div>
        <div class="card-desc">Truck and trailer wash invoices -- enter the cost, check it against the vendor's rates, manage vendors and see one unit's wash history.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>
    <?php if (user_can_access_page('utilization-service-invoices')): ?>
<a class="card" href="service-drivers/invoices.php" data-page-key="utilization-service-invoices">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6"/><path d="M9 14l2 2 4-4"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Service Driver Invoices</div>
        <div class="card-desc">Contract driver invoices checked shift by shift against the TMW orders and the PeopleNet GPS.</div>
      </div>
      <div class="card-arrow">&rarr;</div>
    </a>
<?php endif; ?>
    <?php if (user_can_access_page('utilization-service-revenue')): ?>
<a class="card" href="service-drivers/revenue.php" data-page-key="utilization-service-revenue">
      <div class="card-icon" style="background:var(--navy);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Service Driver Revenue vs Cost</div>
        <div class="card-desc">What the contract drivers invoiced against the order revenue they delivered, by driver, week, invoice and shift.</div>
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
IntranetReorder.init('.cards', 'payables', '<?= h(BASE_URL) ?>/includes/save-page-order.php', <?= json_encode($orderedPayPageKeys) ?>);
</script>
</body>
</html>
