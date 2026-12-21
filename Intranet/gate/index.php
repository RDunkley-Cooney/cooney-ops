<?php
/**
 * Gate Reports hub - restyled to match the telematics/index.php and
 * fuel/index.php landing-page pattern (topbar + card list) instead of the
 * older includes/header.php + status-strip + report-links layout.
 */
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('gate');
$pdo = get_pdo();
$orderedGatePages = get_ordered_child_pages('gate');
$orderedGatePageKeys = array_column($orderedGatePages, 'PageKey');

// At-a-glance counts for the subtitle below -- how much gate data exists and
// how much of the carrier-name cleanup is still outstanding.
$gateStats = ['rows' => 0, 'unmapped' => 0, 'last' => null];
try {
    $gateStats['rows'] = (int)$pdo->query("SELECT COUNT(*) FROM dbo.GateData")->fetchColumn();
    $gateStats['unmapped'] = (int)$pdo->query(
        "SELECT COUNT(*) FROM dbo.GateCompanyXref WHERE StandardName IS NULL OR StandardName = ''"
    )->fetchColumn();
} catch (Throwable $e) {
    // Section still loads without the counts if either table isn't there yet.
}
// Date and time of the newest gate record: the later of the latest in / out event. Same In/Out date + time fallback as
// the Gate Activity report (In_DateTime / Out_DateTime are often null while the Date + Time columns are filled).
try {
    $evt = function (string $dt, string $d, string $t) {
        return "COALESCE($dt, CASE WHEN $d IS NOT NULL AND $t LIKE '[0-2][0-9]:[0-5][0-9]'
                    THEN CAST(CONVERT(varchar(10), $d, 120) + ' ' + $t AS DATETIME) ELSE $d END)";
    };
    $row = $pdo->query("SELECT CONVERT(varchar(19), MAX(" . $evt('In_DateTime', 'In_Date', 'In_Time') . "), 120) AS LastIn,
                               CONVERT(varchar(19), MAX(" . $evt('Out_DateTime', 'Out_Date', 'Out_Time') . "), 120) AS LastOut
                        FROM dbo.GateData")->fetch(PDO::FETCH_ASSOC);
    $gateStats['last'] = max((string)($row['LastIn'] ?? ''), (string)($row['LastOut'] ?? '')) ?: null;
} catch (Throwable $e) {
    // The last-record time is optional.
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Gate Reports</title>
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
  /* Same topbar used across Import/Fuel/Telematics Reports (includes/header.php) -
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
  .status-strip{
    list-style:none; display:flex; flex-wrap:wrap; gap:10px 24px; margin:0 0 24px; padding:0;
    font-size:13px; color:var(--muted);
  }
  .status-strip strong{color:var(--ink);}
  .status-strip li{display:flex; align-items:center; gap:6px;}
  .pill{
    display:inline-flex; align-items:center; gap:6px; font-size:13px; font-weight:600;
    padding:3px 9px 3px 7px; border-radius:3px;
  }
  .pill-dot{width:7px; height:7px; border-radius:50%; display:inline-block;}
  .pill-success{background:#E5F3EC; color:#1F7A4D;}
  .pill-success .pill-dot{background:#1F7A4D;}
  .pill-failed{background:#FBEAE8; color:#B23A2E;}
  .pill-failed .pill-dot{background:#B23A2E;}
  .pill-nodata{background:#FBF3E1; color:#9C6B12;}
  .pill-nodata .pill-dot{background:#9C6B12;}
  .pill-unknown{background:#EEF1F3; color:#4B5A6B;}
  .pill-unknown .pill-dot{background:#4B5A6B;}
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
    <nav class="breadcrumb">Gate Reports</nav>
</header>
<div class="wrap">
  <div class="hub-3"><div class="hub-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div><div class="hub-mid">
  <h1>Gate Reports</h1>
  <p class="subtitle">Gate entry/exit activity and carrier-name cleanup.</p>

  <ul class="status-strip">
    <li>Gate log rows: <strong><?= h(number_format($gateStats['rows'])) ?></strong></li>
    <?php if ($gateStats['last']): ?><li>Last gate record: <strong><?= h(date('M j, Y g:i A', strtotime($gateStats['last']))) ?></strong></li><?php endif; ?>
    <li><?= $gateStats['unmapped'] > 0 ? status_pill('Failed') : status_pill('Success') ?>
        <strong><?= h($gateStats['unmapped']) ?></strong> carrier name<?= $gateStats['unmapped'] === 1 ? '' : 's' ?> unmapped</li>
  </ul>
  
  <div class="cards">
    <?php if (user_can_access_page('gate-activity')): ?>
<a class="card" href="activity/" data-page-key="gate-activity">
      <div class="card-icon" style="background:var(--amber2);">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="11" width="18" height="10" rx="2"/>
          <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
        </svg>
      </div>
      <div class="card-body">
        <div class="card-title">Gate Activity Report</div>
        <div class="card-desc">Gate events by company, location, or day -- in/out times, duration, and who's still on site.</div>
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
IntranetReorder.init('.cards', 'gate', '<?= h(BASE_URL) ?>/includes/save-page-order.php', <?= json_encode($orderedGatePageKeys) ?>);
</script>
</body>
</html>
