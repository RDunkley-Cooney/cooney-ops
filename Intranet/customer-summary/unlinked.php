<?php
/**
 * Unlinked S-invoice charges.
 *
 * "S orders" are TMW MISC invoices (S + invoice number) carrying extra accessorials: wait time, unloading,
 * cancelled loads... The Orders refresh links each one to its parent order (remark "ORIG PRO#", else same BL#,
 * same bill-to) and loads its lines into dbo.OrderAccessorials under the parent's [Order Number]. Lines it
 * could not link are kept under the S number itself with [Link Method] = 'Unlinked' -- they join to no order, so
 * they never reach the customer reports. This page lists them (read-only) so someone can match them by hand.
 * Same layout as accessorials.php: header filters that apply on change, a stat bar, and sortable drill-downs.
 */
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-summary');
require_page_access('cs-unlinked');
require __DIR__ . '/lib.php';

function ul_day($v) {
    // SQL Server / PDO can hand a date back as "2026-09-30", "2026-09-30 00:00:00", or "Sep 30 2026 12:00:00:AM" (note the colon
    // before AM, which strtotime() rejects) -- keep just the day, as YYYY-MM-DD.
    $s = trim((string)$v);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) return "$m[1]-$m[2]-$m[3]";
    if (preg_match('/^([A-Za-z]{3})[a-z]*\.?\s+(\d{1,2}),?\s+(\d{4})/', $s, $m)) {
        $mon = array_search(strtolower($m[1]), ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true);
        if ($mon !== false) return sprintf('%04d-%02d-%02d', $m[3], $mon + 1, $m[2]);
    }
    $t = strtotime($s);
    return $t ? date('Y-m-d', $t) : $s;
}
function ul_date($s, $fallback) {
    $d = DateTime::createFromFormat('Y-m-d', (string)$s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : $fallback;
}
function ul_list($k) {
    $v = $_GET[$k] ?? [];
    if (!is_array($v)) $v = [$v];
    $out = [];
    foreach ($v as $x) { $x = trim((string)$x); if ($x !== '') $out[$x] = true; }
    return array_slice(array_keys($out), 0, 500);
}
function ul_money($v) { return ($v < 0 ? '-$' : '$') . number_format(abs((float)$v), 2); }

$thisYear = (int)date('Y');
$year = (string)($_GET['year'] ?? (string)$thisYear);
if ($year !== 'all' && $year !== 'custom' && !preg_match('/^20\d\d$/', $year)) $year = (string)$thisYear;
$month = (string)($_GET['month'] ?? 'all');
if ($month !== 'all' && !(ctype_digit($month) && (int)$month >= 1 && (int)$month <= 12)) $month = 'all';
$quarter = (string)($_GET['quarter'] ?? 'all');
if (!in_array($quarter, ['all', 'Q1', 'Q2', 'Q3', 'Q4'], true)) $quarter = 'all';
$from = ul_date($_GET['from'] ?? '', date('Y-m-01'));
$to = ul_date($_GET['to'] ?? '', date('Y-m-d'));
$cat = trim((string)($_GET['category'] ?? 'all'));
$allowedCats = ['all', 'Accessorial', 'Tax', 'Fuel', 'Minimum', 'Line Haul'];
if (!in_array($cat, $allowedCats, true)) $cat = 'all';
$export = ($_GET['export'] ?? '') === 'csv';
$billTo = ul_list('bill'); $optBill = [];

$rows = [];
$error = null; $cut = false; $hasBill = false;
try {
    $pdo = get_pdo();
    [$db, $schema, ] = cs_split_table(cs_orders_table());
    $tbl = ($db ? "[$db]." : '') . "[$schema].[" . CS_ACCESSORIALS_TABLE . "]";
    // [Bill To] is not on OrderAccessorials yet (the data side has to add the S invoice's bill-to); use it as soon as it exists.
    $chk = $pdo->query("SELECT COL_LENGTH('" . str_replace("'", "''", $tbl) . "', 'Bill To') AS c")->fetch(PDO::FETCH_ASSOC);
    $hasBill = $chk && $chk['c'] !== null;
    $where = "[Link Method] = 'Unlinked'"; $params = [];
    if ($year === 'custom') {
        $where .= ' AND [Bill Date] >= :f AND [Bill Date] <= :t';
        $params[':f'] = $from; $params[':t'] = $to;
    } else {
        if ($year !== 'all') { $where .= ' AND YEAR([Bill Date]) = :y'; $params[':y'] = (int)$year; }
        if ($month !== 'all') { $where .= ' AND MONTH([Bill Date]) = :m'; $params[':m'] = (int)$month; }
        if ($quarter !== 'all') { $where .= ' AND DATEPART(quarter, [Bill Date]) = :q'; $params[':q'] = (int)substr($quarter, 1); }
    }
    if ($cat !== 'all') { $where .= ' AND [Category] = :c'; $params[':c'] = $cat; }
    if ($hasBill && $billTo) {
        $ph = [];
        foreach ($billTo as $i => $v) { $ph[] = ":b$i"; $params[":b$i"] = $v; }
        $where .= ' AND [Bill To] IN (' . implode(',', $ph) . ')';
    }
    $limit = $export ? 50000 : 20001;
    $stmt = $pdo->prepare(
        "SELECT TOP $limit " . ($hasBill ? "[Bill To]" : "'' AS [Bill To]") . ", [Source Invoice], [Order Number], [Invoice Type], [Invoice Status], [Bill Date], [Line Seq], " .
        "[Charge Code], [Charge Description], [Category], [Quantity], [Rate], [Amount], [Currency] FROM $tbl WHERE $where " .
        "ORDER BY [Bill Date] DESC, [Source Invoice], [Line Seq]"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($hasBill && !$export) {
        try { $optBill = array_map('trim', $pdo->query("SELECT DISTINCT TOP 3000 [Bill To] FROM $tbl WHERE [Link Method] = 'Unlinked' AND [Bill To] IS NOT NULL ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { $optBill = []; }
    }
    if (!$export && count($rows) > 20000) { $cut = true; array_pop($rows); }
} catch (Throwable $e) {
    error_log('customer-summary/unlinked.php: ' . $e->getMessage());
    $error = 'Could not read dbo.OrderAccessorials (or its [Source Invoice] / [Link Method] columns). '
           . 'The Orders refresh with S-invoice linking may not be deployed yet, or report_ro lacks SELECT on the table.';
}

if ($export && !$error) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="unlinked_s_invoices_' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Bill date', 'S invoice', 'Bill to', 'Type', 'Status', 'Code', 'Description', 'Category', 'Qty', 'Rate', 'Amount', 'Currency']);
    foreach ($rows as $r) fputcsv($o, [ul_day($r['Bill Date']), trim((string)($r['Source Invoice'] ?? $r['Order Number'])), trim((string)$r['Bill To']), $r['Invoice Type'], $r['Invoice Status'], trim((string)$r['Charge Code']), $r['Charge Description'], $r['Category'], $r['Quantity'], $r['Rate'], $r['Amount'], $r['Currency']]);
    fclose($o);
    exit;
}

$invoices = []; $accTotal = 0.0; $allTotal = 0.0; $js = [];
foreach ($rows as $r) {
    $amt = (float)$r['Amount'];
    $inv = trim((string)($r['Source Invoice'] ?? $r['Order Number']));
    $allTotal += $amt;
    $invoices[$inv] = true;
    if ($r['Category'] === 'Accessorial') $accTotal += $amt;
    $js[] = [ul_day($r['Bill Date']), $inv, trim((string)$r['Invoice Type']), trim((string)$r['Invoice Status']), trim((string)$r['Charge Code']),
             trim((string)$r['Charge Description']), trim((string)$r['Category']), $amt, trim((string)$r['Currency']), trim((string)$r['Bill To'])];
}
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$cur = ['year' => $year, 'month' => $month, 'quarter' => $quarter, 'from' => $from, 'to' => $to, 'category' => $cat, 'bill' => $billTo];
$qs = function (array $o = []) use ($cur) { return '?' . http_build_query(array_merge($cur, $o)); };
$monthNames = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Unlinked S-invoice Charges</title>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --green:#3f8f5f; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  html,body{height:100%; margin:0;}
  body{background:var(--paper); color:var(--ink); font-family:'Helvetica Neue',Arial,sans-serif; display:flex; flex-direction:column;}
  .topbar{
    background:#17212B; color:#fff; padding:10.5px 24px; flex-shrink:0;
    display:flex; align-items:baseline; gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .topbar-home{ color:#fff; text-decoration:none; font-weight:600; letter-spacing:.01em; }
  .topbar .breadcrumb{ color:#C7D2DB; font-size:13px; }
  .topbar .breadcrumb a{ color:#C7D2DB; text-decoration:none; }
  .topbar .breadcrumb a:hover{ text-decoration:underline; }
  header{
    padding:14px 52px 12px 20px; background:var(--navy); color:#f2ede1; position:relative; flex-shrink:0;
    display:flex; flex-direction:column; align-items:stretch; gap:10px; border-bottom:3px solid var(--amber);
  }
  header.collapsed{padding-top:10px; padding-bottom:10px;}
  header.collapsed .controls{display:none;}
  .filters-toggle{
    position:absolute; top:50%; right:14px; transform:translateY(-50%); width:26px; height:26px; padding:0;
    background:rgba(255,255,255,.08); border:1px solid #33507a; border-radius:6px; color:#d8dee8; cursor:pointer;
    display:flex; align-items:center; justify-content:center;
  }
  .filters-toggle:hover{background:rgba(255,255,255,.16);}
  .filters-toggle svg{width:13px; height:13px; transition:transform .15s ease;}
  header.collapsed .filters-toggle svg{transform:rotate(180deg);}
  header .title-block{display:flex; flex-direction:column; gap:2px;}
  header h1{margin:0; font-size:18px; letter-spacing:.03em; font-weight:600; font-family:'Iowan Old Style','Georgia',serif;}
  header .sub{font-size:11.5px; color:#c8cfdb; letter-spacing:.02em;}
  .controls{display:flex; gap:8px; flex-wrap:wrap; align-items:stretch; font-size:12.5px;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
  }
  .control-group-label{font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb; white-space:nowrap; text-align:center;}
  .control-group-row{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 12px; font-size:11.5px; cursor:pointer;
    letter-spacing:.02em; font-family:inherit; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:inherit; cursor:pointer;
  }
  .month-select:focus{outline:2px solid var(--amber);}
  .date-range-box{display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a; border-radius:6px; padding:5px 8px;}
  .date-input{background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px; padding:4px 6px; font-size:11px; font-family:inherit; color-scheme:dark;}
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}
  .toggle-chip{display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a; border-radius:6px; padding:6px 12px; font-size:11.5px; color:#d8dee8; cursor:pointer; font-family:inherit;}
  .toggle-chip:hover{border-color:var(--amber);}
  .toggle-chip.active{background:var(--green); border-color:#2c6e46; color:#eafff0; font-weight:700;}
  .pick-btn{background:var(--amber); color:#241300; border:none; border-radius:6px; padding:6px 14px; font-size:11.5px; font-weight:700; cursor:pointer; font-family:inherit;}
  .pick-btn:hover{background:var(--amber2);}
  .reset-link{color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline; background:none; border:none; cursor:pointer; font-family:inherit; padding:0;}
  .columns-btn{
    background:var(--navy2); border:1px solid #33507a; border-radius:6px; padding:6px 12px;
    font-size:11.5px; font-family:inherit; cursor:pointer; color:#d8dee8; white-space:nowrap;
  }
  .columns-btn:hover{border-color:var(--amber);}
  .columns-filter{position:relative;}
  .columns-panel{
    display:none; position:absolute; top:calc(100% + 4px); left:0; z-index:2000;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 18px rgba(18,35,61,.15);
    padding:8px; min-width:190px; max-width:420px; width:max-content; text-align:left; max-height:320px; overflow-y:auto; overflow-x:hidden; color:var(--ink);
  }
  .columns-panel.open{display:block;}
  .columns-panel-actions{display:flex; gap:8px; margin-bottom:6px; padding-bottom:6px; border-bottom:1px solid var(--line);}
  .columns-panel-actions button{background:none; border:none; color:var(--navy); font-size:10.5px; font-weight:700; cursor:pointer; text-decoration:underline; padding:2px 4px; font-family:inherit;}
  .columns-option{display:flex; flex-direction:row; align-items:center; justify-content:flex-start; gap:7px; padding:4px 2px; font-size:11.5px; border-radius:5px; cursor:pointer; text-align:left; color:var(--ink); width:100%;}
  .columns-option:hover{background:#faf8f2;}
  .columns-option input{margin:0; flex-shrink:0; width:14px; height:14px;}

  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line); flex-shrink:0;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line); flex-shrink:0; min-width:120px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif;}
  .stat .v small{font-size:11px; font-weight:400; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif;}
  .chips{padding:8px 18px; background:#fff; border-bottom:1px solid var(--line); font-size:11.5px; color:var(--muted); flex-shrink:0;}
  .chip{display:inline-block; background:#efece2; border:1px solid var(--line); border-radius:12px; padding:2px 10px; margin-right:8px; color:var(--ink);}
  .chip a{color:var(--amber2); text-decoration:none; font-weight:700;}
  .main{flex:1; overflow:auto; background:#fff; min-height:0;}
  .grid{display:grid; grid-template-columns:1fr 1fr; gap:0; border-bottom:1px solid var(--line);}
  .grid > div{border-right:1px solid var(--line); min-width:0;} .grid > div:last-child{border-right:0;}
  @media(max-width:900px){.grid{grid-template-columns:1fr;} .grid > div{border-right:0;}}
  .sec-h{margin:0; padding:10px 18px; background:#f6f4ee; border-bottom:1px solid var(--line); font-size:10.5px; text-transform:uppercase; letter-spacing:.05em; color:var(--navy); font-weight:700; display:flex; justify-content:space-between; align-items:center;}
  .sec-h a{color:var(--navy); text-transform:none; letter-spacing:0; font-weight:600; font-size:11.5px;}
  .tools{display:flex; gap:10px; align-items:center; flex-wrap:wrap; padding:10px 18px; background:#fff; border-bottom:1px solid var(--line);}
  .tools .seg button{padding:7px 14px;}
  .trail{flex:1; color:var(--muted); font-size:11.5px; letter-spacing:.02em;}
  th.srt{cursor:pointer; user-select:none;} th.srt:hover{background:#efece2;}
  th.srt.sorted.asc::after{content:' \25b4'; color:var(--amber2);} th.srt.sorted.desc::after{content:' \25be'; color:var(--amber2);}
  .dsc{color:var(--muted); font-size:11.5px; margin-left:6px;}
  table.lvl{table-layout:auto;} td.dcell table.lvl td:first-child{padding-left:14px;}
  .tool-btn{background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px; padding:7px 14px; font-size:11.5px; text-decoration:none; white-space:nowrap;}
  .tool-btn:hover{border-color:var(--amber);}
  tr.grow{cursor:pointer;} .rcaret{display:inline-block; width:14px; color:var(--amber2); transition:transform .15s ease;}
  tr.grow.open .rcaret{transform:rotate(90deg);}
  td.dcell{padding:0 0 0 28px; background:#faf8f2; text-align:left; white-space:normal;}
  table.inner{font-size:12px;} table.inner th{background:#efece2;}
  .dnone{padding:10px 14px; color:var(--muted); font-size:11.5px;}
  table{width:100%; border-collapse:collapse; font-size:12.5px;}
  th{text-align:right; padding:8px 12px; background:#f6f4ee; color:var(--navy); font-size:10.5px; text-transform:uppercase; letter-spacing:.03em; font-weight:700; border-bottom:1px solid var(--line);}
  th.l, td.l{text-align:left;}
  td{padding:7px 12px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  td.l{white-space:normal;}
  tr:hover td{background:#faf8f2;}
  .neg{color:var(--red);}
  a.nm{color:var(--navy); font-weight:600; text-decoration:none;} a.nm:hover{text-decoration:underline;}
  .bar{height:10px; background:var(--amber); border-radius:2px; min-width:1px;} td.barcell{width:30%; text-align:left;}
  .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .err{padding:10px 18px; background:#fbeed9; color:#5a3b12; border-bottom:1px solid var(--line); font-size:12px;}
  .note{padding:10px 18px; color:var(--muted); font-size:11.5px; margin:0;}
</style>
</head>
<body>
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><a href="./">Customer Summary</a> &rsaquo; Unlinked S-invoice Charges</nav>
  </div>
  <form method="get" id="f" style="display:contents;">
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <?php if ($hasBill): ?>
      <div class="control-group">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Customer Selections</span>
          <a class="reset-link" href="unlinked.php">Reset</a>
        </div>
        <div class="control-group-row">
          <div class="columns-filter" data-label="Bill To">
            <button type="button" class="columns-btn">Bill To: All &#9662;</button>
            <div class="columns-panel">
              <div class="columns-panel-actions">
                <button type="button" data-act="all">Select all</button>
                <button type="button" data-act="none">Clear</button>
              </div>
              <?php foreach ($optBill as $o): ?>
                <label class="columns-option"><input type="checkbox" name="bill[]" value="<?= h($o) ?>" <?= in_array($o, $billTo, true) ? 'checked' : '' ?>><span><?= h($o) ?></span></label>
              <?php endforeach; ?>
              <?php foreach ($billTo as $o) if (!in_array($o, $optBill, true)): ?>
                <label class="columns-option"><input type="checkbox" name="bill[]" value="<?= h($o) ?>" checked><span><?= h($o) ?></span></label>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
      <?php endif; ?>
      <div class="control-group">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row">
          <input type="hidden" name="year" id="yearInput" value="<?= h($year) ?>">
          <div class="seg" id="yearSeg">
            <button type="button" data-year="all" class="<?= $year === 'all' ? 'active' : '' ?>">All Data</button>
            <button type="button" data-year="<?= $thisYear - 1 ?>" class="<?= $year === (string)($thisYear - 1) ? 'active' : '' ?>"><?= $thisYear - 1 ?></button>
            <button type="button" data-year="<?= $thisYear ?>" class="<?= $year === (string)$thisYear ? 'active' : '' ?>"><?= $thisYear ?> YTD</button>
            <button type="button" data-year="custom" class="<?= $year === 'custom' ? 'active' : '' ?>">Custom Range</button>
          </div>
          <div class="date-range-box" id="dateRangeBox" style="<?= $year === 'custom' ? '' : 'display:none;' ?>">
            <input type="date" name="from" class="date-input" value="<?= h($from) ?>">
            <span class="date-range-sep">to</span>
            <input type="date" name="to" class="date-input" value="<?= h($to) ?>">
          </div>
        </div>
        <div class="control-group-row">
          <select name="month" class="month-select" data-submit>
            <option value="all">All Months</option>
            <?php foreach ($monthNames as $n => $nm): ?><option value="<?= $n ?>" <?= $month === (string)$n ? 'selected' : '' ?>><?= $nm ?></option><?php endforeach; ?>
          </select>
          <select name="quarter" class="month-select" data-submit>
            <option value="all">All Quarters</option>
            <option value="Q1" <?= $quarter === 'Q1' ? 'selected' : '' ?>>Q1 (Jan&ndash;Mar)</option>
            <option value="Q2" <?= $quarter === 'Q2' ? 'selected' : '' ?>>Q2 (Apr&ndash;Jun)</option>
            <option value="Q3" <?= $quarter === 'Q3' ? 'selected' : '' ?>>Q3 (Jul&ndash;Sep)</option>
            <option value="Q4" <?= $quarter === 'Q4' ? 'selected' : '' ?>>Q4 (Oct&ndash;Dec)</option>
          </select>
        </div>
      </div>


      <div class="control-group">
        <span class="control-group-label">Category</span>
        <div class="control-group-row">
          <input type="hidden" name="category" id="catInput" value="<?= h($cat) ?>">
          <div class="seg" id="catSeg">
            <?php foreach ($allowedCats as $c): ?>
              <button type="button" data-v="<?= h($c) ?>" class="<?= $c === $cat ? 'active' : '' ?>"><?= $c === 'all' ? 'All' : h($c) ?></button>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
  </header>
  </form>

  <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
  <?php if (!$error && !$hasBill): ?><div class="err">Bill To is not on dbo.OrderAccessorials yet, so it can't be shown. It will appear here (column, grouping and CSV) once the Orders refresh adds a [Bill To] column for S invoices.</div><?php endif; ?>
  <?php if (!$error): ?>
  <div class="stat-bar">
    <div class="stat"><div class="k">S invoices</div><div class="v"><?= number_format(count($invoices)) ?></div></div>
    <div class="stat"><div class="k">Charge lines</div><div class="v"><?= number_format(count($rows)) ?></div></div>
    <div class="stat"><div class="k">Accessorials (unlinked)</div><div class="v"><?= ul_money($accTotal) ?></div></div>
    <div class="stat"><div class="k">All lines shown</div><div class="v"><?= ul_money($allTotal) ?></div></div>
  </div>
  <div class="main">
  <?php if (!$rows): ?>
    <div class="empty-state">No unlinked S-invoice charges for this selection.</div>
  <?php else: ?>
  <div class="tools">
    <div class="seg" id="expSeg"><button type="button" id="expAll">+ All</button><button type="button" id="colAll">- All</button></div>
    <div class="seg" id="viewSeg">
      <?php if ($hasBill): ?><button type="button" data-view="bill">Bill To</button><?php endif; ?>
      <button type="button" data-view="inv" class="active">S Invoice</button>
      <button type="button" data-view="month">Month</button>
      <button type="button" data-view="code">Charge Code</button>
    </div>
    <span class="trail" id="trail"></span>
    <a class="tool-btn" href="<?= h($qs(['export' => 'csv'])) ?>">Export to CSV</a>
  </div>
  <?php if ($cut): ?><p class="note">More than 20,000 charge lines match, so only the newest 20,000 are shown here. Narrow the filters, or use Export to CSV for up to 50,000.</p><?php endif; ?>
  <div id="tree" data-bill="<?= $hasBill ? '1' : '0' ?>" data-lines="<?= h(json_encode($js, $jsonFlags)) ?>"></div>
  <?php endif; ?>
  </div>
  <?php endif; ?>

<script>
(function () {
  "use strict";
  var form = document.getElementById('f');
  var header = document.getElementById('reportHeader');
  var tog = document.getElementById('filtersToggle');
  var KEY = 'customer-summary-unlinked-filters-collapsed';
  function setCollapsed(c) {
    header.classList.toggle('collapsed', c);
    tog.title = c ? 'Show filters' : 'Hide filters'; tog.setAttribute('aria-label', tog.title);
    try { localStorage.setItem(KEY, c ? '1' : '0'); } catch (e) {}
  }
  tog.addEventListener('click', function () { setCollapsed(!header.classList.contains('collapsed')); });
  try { if (localStorage.getItem(KEY) === '1') setCollapsed(true); } catch (e) {}

  function seg(id, inputId, custom) {
    var s = document.getElementById(id), inp = document.getElementById(inputId);
    s.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      var v = b.getAttribute('data-year') || b.getAttribute('data-v');
      inp.value = v;
      if (custom && v === 'custom') {
        document.getElementById('dateRangeBox').style.display = 'flex';
        s.querySelectorAll('button').forEach(function (x) { x.classList.toggle('active', x === b); });
        return;                       // wait for both dates
      }
      form.submit();
    });
  }
  seg('yearSeg', 'yearInput', true); seg('catSeg', 'catInput');
  document.querySelectorAll('.date-input').forEach(function (el) {
    el.addEventListener('change', function () { if (form.elements['from'].value && form.elements['to'].value) form.submit(); });
  });
  document.querySelectorAll('[data-submit]').forEach(function (el) { el.addEventListener('change', function () { form.submit(); }); });

  document.querySelectorAll('.columns-filter').forEach(function (box) {
    var btn = box.querySelector('.columns-btn'), panel = box.querySelector('.columns-panel'), label = box.getAttribute('data-label');
    function boxes() { return panel.querySelectorAll('input[type=checkbox]'); }
    function refresh() {
      var on = Array.prototype.filter.call(boxes(), function (c) { return c.checked; });
      var t = on.length === 0 ? 'All' : on.length === 1 ? on[0].value : on.length + ' selected';
      if (t.length > 26) t = t.slice(0, 25) + '\u2026';
      btn.innerHTML = label + ': ' + t.replace(/&/g, '&amp;').replace(/</g, '&lt;') + ' &#9662;';
    }
    var timer = null;
    function queue() { clearTimeout(timer); timer = setTimeout(function () { form.submit(); }, 700); }   // applies after the last tick
    btn.addEventListener('click', function (e) { e.stopPropagation(); panel.classList.toggle('open'); });
    panel.addEventListener('click', function (e) { e.stopPropagation(); });
    panel.addEventListener('change', function () { refresh(); queue(); });
    panel.querySelector('[data-act=all]').addEventListener('click', function () { boxes().forEach(function (c) { c.checked = true; }); refresh(); queue(); });
    panel.querySelector('[data-act=none]').addEventListener('click', function () { boxes().forEach(function (c) { c.checked = false; }); refresh(); queue(); });
    refresh();
  });
  form.addEventListener('submit', function () {      // a fully ticked list means "no filter"
    document.querySelectorAll('.columns-panel').forEach(function (p) {
      var all = p.querySelectorAll('input[type=checkbox]');
      var on = Array.prototype.filter.call(all, function (c) { return c.checked; });
      if (all.length && on.length === all.length) all.forEach(function (c) { c.checked = false; });
    });
  });
  document.addEventListener('click', function () { document.querySelectorAll('.columns-panel.open').forEach(function (p) { p.classList.remove('open'); }); });

  // ---- Drill-down tree: S Invoice > Code, Month > S Invoice > Code, Code > S Invoice > Month, then the charge lines ----
  var tree = document.getElementById('tree');
  if (tree) {
    var L = JSON.parse(tree.getAttribute('data-lines') || '[]');   // [day, invoice, type, status, code, descr, category, amount, currency, billTo]
    var D = { dd: 0, inv: 1, type: 2, status: 3, code: 4, descr: 5, cat: 6, amt: 7, cur: 8, bill: 9 };
    var HB = tree.getAttribute('data-bill') === '1';
    var DIMS = {
      bill:  { name: 'Bill To',   key: function (r) { return r[9] || '(none)'; } },
      inv:   { name: 'S Invoice', key: function (r) { return r[1]; } },
      month: { name: 'Month',     key: function (r) { return r[0].slice(0, 7); } },
      code:  { name: 'Code',      key: function (r) { return r[4]; } }
    };
    var VIEWS = { inv: ['inv', 'code'], month: ['month', 'inv', 'code'], code: ['code', 'inv', 'month'] };
    if (HB) { VIEWS = { bill: ['bill', 'inv', 'code'], inv: ['inv', 'code'], month: ['month', 'bill', 'inv', 'code'], code: ['code', 'bill', 'inv', 'month'] }; }
    var view = HB ? 'bill' : 'inv';
    try { var sv = localStorage.getItem('customer-summary-unlinked-view'); if (VIEWS[sv]) view = sv; } catch (e) {}
    var sorts = {};
    var total = 0; L.forEach(function (r) { total += r[7]; });

    function esc(t) { return String(t == null ? '' : t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
    function money(v) { return (v < 0 ? '-$' : '$') + Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function num(v) { return v.toLocaleString('en-US'); }
    function monthLabel(ym) {
      var m = /^(\d{4})-(\d{2})/.exec(ym || ''); if (!m) return ym || '';
      return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m[2] - 1] + ' ' + m[1];
    }
    function dayLabel(iso) {
      var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ''); if (!m) return iso || '';
      return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
    }

    function groupBy(rows, dim) {
      var m = {}, out = [];
      rows.forEach(function (r) {
        var k = DIMS[dim].key(r), g = m[k];
        if (!g) { g = m[k] = { label: k, rows: [], invs: {}, descr: '', bill: '' }; out.push(g); }
        if (!g.bill && r[9]) g.bill = r[9];
        g.rows.push(r); g.invs[r[1]] = 1; if (!g.descr && dim === 'code') g.descr = r[5];
      });
      out.forEach(function (g) {
        g.invoices = Object.keys(g.invs).length; g.lines = g.rows.length;
        g.amt = g.rows.reduce(function (a, r) { return a + r[7]; }, 0);
        g.avg = g.invoices ? g.amt / g.invoices : 0;
        g.share = total ? 100 * g.amt / total : 0;
      });
      return out;
    }
    function cmp(k, dir) {
      return function (a, b) {
        var x = a[k], y = b[k], r;
        if (typeof x === 'number' && typeof y === 'number') r = x - y; else r = String(x).localeCompare(String(y), undefined, { numeric: true });
        return dir === 'asc' ? r : -r;
      };
    }
    function sortOf(depth, dflt) { var id = view + ':' + depth; if (!sorts[id]) sorts[id] = dflt; return sorts[id]; }

    function groupCols(dim) {
      var c = [{ k: 'label', t: DIMS[dim].name, l: 1 }];
      if (HB && dim === 'inv') c.push({ k: 'bill', t: 'Bill To', l: 1 });
      return c.concat([{ k: 'invoices', t: 'S Invoices' }, { k: 'lines', t: 'Lines' },
              { k: 'amt', t: 'Amount' }, { k: 'avg', t: 'Avg / Invoice' }, { k: 'share', t: 'Share' }]);
    }
    function groupCell(g, c, dim) {
      switch (c.k) {
        case 'label': return esc(dim === 'month' ? monthLabel(g.label) : g.label) + (dim === 'code' && g.descr ? ' <span class="dsc">' + esc(g.descr) + '</span>' : '');
        case 'bill': return esc(g.bill);
        case 'invoices': case 'lines': return num(g[c.k]);
        case 'share': return g.share.toFixed(1) + '%';
        case 'amt': case 'avg': return money(g[c.k]);
      }
      return '';
    }

    function renderGroups(rows, levels, depth, host) {
      var dim = levels[depth], cols = groupCols(dim);
      var st = sortOf(depth, dim === 'month' ? { k: 'label', dir: 'desc' } : { k: 'amt', dir: 'desc' });
      var groups = groupBy(rows, dim).sort(cmp(st.k, st.dir));
      var h = '<table class="lvl" data-depth="' + depth + '"><thead><tr>';
      cols.forEach(function (c) { h += '<th class="' + (c.l ? 'l ' : '') + 'srt' + (c.k === st.k ? ' sorted ' + st.dir : '') + '" data-k="' + c.k + '">' + c.t + '</th>'; });
      h += '</tr></thead><tbody>';
      groups.forEach(function (g, i) {
        h += '<tr class="grow" data-i="' + i + '">';
        cols.forEach(function (c, ci) {
          var neg = (c.k === 'amt' || c.k === 'avg') && g[c.k] < 0 ? ' neg' : '';
          h += '<td class="' + (c.l ? 'l' : '') + neg + '">' + (ci === 0 ? '<span class="rcaret">&#9656;</span>' : '') + groupCell(g, c, dim) + '</td>';
        });
        h += '</tr><tr class="drow" style="display:none;"><td colspan="' + cols.length + '" class="dcell"></td></tr>';
      });
      host.innerHTML = h + '</tbody></table>';
      host.querySelectorAll('th.srt').forEach(function (th) {
        th.addEventListener('click', function () {
          var k = th.getAttribute('data-k'), cur = sorts[view + ':' + depth];
          sorts[view + ':' + depth] = { k: k, dir: cur.k === k && cur.dir === 'desc' ? 'asc' : (cur.k === k ? 'desc' : (k === 'label' ? 'asc' : 'desc')) };
          renderGroups(rows, levels, depth, host);
        });
      });
      host.querySelectorAll('tr.grow').forEach(function (tr) {
        tr.addEventListener('click', function () { toggle(tr, groups[+tr.getAttribute('data-i')], levels, depth); });
      });
    }
    function toggle(tr, g, levels, depth) {
      var nx = tr.nextElementSibling, cell = nx.firstElementChild;
      var open = !tr.classList.contains('open');
      tr.classList.toggle('open', open); nx.style.display = open ? '' : 'none';
      if (open && !cell.firstChild) {
        if (depth + 1 < levels.length) renderGroups(g.rows, levels, depth + 1, cell); else renderDetails(g.rows, cell);
      }
    }

    var DCOLS = [['dd', 'Bill Date', 1], ['inv', 'S Invoice', 1]].concat(HB ? [['bill', 'Bill To', 1]] : []).concat([['type', 'Type', 1], ['status', 'Status', 1], ['code', 'Code', 1], ['descr', 'Description', 1], ['cat', 'Category', 1], ['amt', 'Amount'], ['cur', 'Cur.', 1]]);
    function renderDetails(rows, host) {
      var st = sortOf('d', { k: 'dd', dir: 'desc' });
      var idx = D[st.k], dir = st.dir === 'asc' ? 1 : -1;
      var sorted = rows.slice().sort(function (a, b) {
        var x = a[idx], y = b[idx];
        return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true })) * dir;
      });
      var h = '<table class="inner"><thead><tr>';
      DCOLS.forEach(function (c) { h += '<th class="' + (c[2] ? 'l ' : '') + 'srt' + (c[0] === st.k ? ' sorted ' + st.dir : '') + '" data-k="' + c[0] + '">' + c[1] + '</th>'; });
      h += '</tr></thead><tbody>';
      sorted.forEach(function (r) {
        h += '<tr><td class="l">' + esc(dayLabel(r[0])) + '</td><td class="l">' + esc(r[1]) + '</td>' + (HB ? '<td class="l">' + esc(r[9]) + '</td>' : '') + '<td class="l">' + esc(r[2]) + '</td><td class="l">' + esc(r[3]) +
             '</td><td class="l">' + esc(r[4]) + '</td><td class="l">' + esc(r[5]) + '</td><td class="l">' + esc(r[6]) + '</td><td class="' + (r[7] < 0 ? 'neg' : '') + '">' + money(r[7]) + '</td><td class="l">' + esc(r[8]) + '</td></tr>';
      });
      host.innerHTML = h + '</tbody></table>';
      host.querySelectorAll('th.srt').forEach(function (th) {
        th.addEventListener('click', function () {
          var k = th.getAttribute('data-k'), cur = sorts[view + ':d'];
          sorts[view + ':d'] = { k: k, dir: cur.k === k && cur.dir === 'desc' ? 'asc' : (cur.k === k ? 'desc' : (k === 'amt' ? 'desc' : 'asc')) };
          renderDetails(rows, host);
        });
      });
    }

    function expandAll(open) {
      var levels = VIEWS[view], pending = Array.prototype.slice.call(tree.querySelectorAll('tr.grow')), guard = 0;
      while (pending.length && guard++ < 5000) {
        var tr = pending.shift();
        if (!open) { tr.classList.remove('open'); tr.nextElementSibling.style.display = 'none'; continue; }
        var depth = +tr.closest('table').getAttribute('data-depth');
        if (depth + 1 >= levels.length) continue;                 // next level would be the charge lines
        tr.click(); if (!tr.classList.contains('open')) tr.click();
        tr.nextElementSibling.querySelectorAll('tr.grow').forEach(function (t) { pending.push(t); });
      }
    }
    function draw() {
      var levels = VIEWS[view];
      document.getElementById('viewSeg').querySelectorAll('button').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-view') === view); });
      document.getElementById('trail').textContent = levels.map(function (d) { return DIMS[d].name; }).concat(['Charge lines']).join(' › ');
      renderGroups(L, levels, 0, tree);
      try { localStorage.setItem('customer-summary-unlinked-view', view); } catch (e) {}
    }
    document.getElementById('viewSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) { view = b.getAttribute('data-view'); draw(); } });
    document.getElementById('expAll').addEventListener('click', function () { expandAll(true); });
    document.getElementById('colAll').addEventListener('click', function () { expandAll(false); });
    draw();
  }
})();
</script>
</body>
</html>
