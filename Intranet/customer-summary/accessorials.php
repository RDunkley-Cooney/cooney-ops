<?php
/**
 * Accessorial analysis (standalone).
 *
 * True accessorials = dbo.OrderAccessorials lines with [Category] = 'Accessorial' (no tax, fuel, minimum or line haul),
 * joined to dbo.OrdersReporting on [Order Number] and filtered by the order's delivery date. S-invoice lines are
 * loaded under their parent order, so they are included; [Link Method] separates "on the order" from "S invoice".
 * Server-side and read-only (report_ro). Header filters follow the other Customer Summary pages (Customer
 * Selections, Date Selections, Currency); the page itself is a GET form, so every view is a bookmarkable URL.
 */
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-summary');
require_page_access('cs-accessorials');
require __DIR__ . '/lib.php';

function ac_date($s, $fallback) {
    $d = DateTime::createFromFormat('Y-m-d', (string)$s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : $fallback;
}
function ac_day($v) {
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
function ac_money($v) { return ($v < 0 ? '-$' : '$') . number_format(abs((float)$v), 2); }
function ac_money0($v) { return ($v < 0 ? '-$' : '$') . number_format(abs((float)$v), 0); }
function ac_list($k) {
    $v = $_GET[$k] ?? [];
    if (!is_array($v)) $v = [$v];
    $out = [];
    foreach ($v as $x) { $x = trim((string)$x); if ($x !== '') $out[$x] = true; }
    return array_slice(array_keys($out), 0, 500);
}

$thisYear = (int)date('Y');
$year = (string)($_GET['year'] ?? (string)$thisYear);
if ($year !== 'all' && $year !== 'custom' && !preg_match('/^20\d\d$/', $year)) $year = (string)$thisYear;
$month = (string)($_GET['month'] ?? 'all');
if ($month !== 'all' && !(ctype_digit($month) && (int)$month >= 1 && (int)$month <= 12)) $month = 'all';
$quarter = (string)($_GET['quarter'] ?? 'all');
if (!in_array($quarter, ['all', 'Q1', 'Q2', 'Q3', 'Q4'], true)) $quarter = 'all';
$from = ac_date($_GET['from'] ?? '', date('Y-m-01'));
$to = ac_date($_GET['to'] ?? '', date('Y-m-d'));
$currency = (string)($_GET['currency'] ?? 'all');
if (!in_array($currency, ['all', 'CAD', 'USD'], true)) $currency = 'all';
$billTo = ac_list('bill');
$code = trim((string)($_GET['code'] ?? ''));
$src = (string)($_GET['source'] ?? 'all');
if (!in_array($src, ['all', 'order', 'sinv'], true)) $src = 'all';
$export = ($_GET['export'] ?? '') === 'csv';
$incFuel = ($_GET['fuel'] ?? '0') === '1';
$incTax = ($_GET['tax'] ?? '0') === '1';
$cats = ['Accessorial'];
if ($incFuel) $cats[] = 'Fuel';
if ($incTax) $cats[] = 'Tax';
$catSql = "'" . implode("','", $cats) . "'";      // fixed literals only, never user text

$error = null; $hasLink = true;
$tot = ['amt' => 0, 'lines' => 0, 'orders' => 0, 'sinv' => 0]; $allOrders = 0; $lineHaul = 0.0;
$detail = []; $custAll = []; $linesCut = false;
$optBill = []; $optCodes = [];

try {
    $pdo = get_pdo();
    [$db, $schema, $oname] = cs_split_table(cs_orders_table());
    $pre = ($db ? "[$db]." : '') . "[$schema].";
    $O = $pre . "[$oname]";
    $A = $pre . '[' . CS_ACCESSORIALS_TABLE . ']';

    $chk = $pdo->query("SELECT COL_LENGTH('" . str_replace("'", "''", $A) . "', 'Link Method') AS c")->fetch(PDO::FETCH_ASSOC);
    $hasLink = $chk && $chk['c'] !== null;
    $isS = $hasLink ? "CASE WHEN A.[Link Method] = 'Order' THEN 0 ELSE 1 END" : '0';

    // Orders-side filter (delivery date + customer selections + currency)
    $ow = "O.[Order Status] = 'CMP'"; $op = [];
    if ($year === 'custom') {
        $ow .= ' AND O.[Delivery Date Only] >= :f AND O.[Delivery Date Only] <= :t';
        $op[':f'] = $from; $op[':t'] = $to;
    } else {
        if ($year !== 'all') { $ow .= ' AND YEAR(O.[Delivery Date Only]) = :y'; $op[':y'] = (int)$year; }
        if ($month !== 'all') { $ow .= ' AND MONTH(O.[Delivery Date Only]) = :m'; $op[':m'] = (int)$month; }
        if ($quarter !== 'all') { $ow .= ' AND DATEPART(quarter, O.[Delivery Date Only]) = :q'; $op[':q'] = (int)substr($quarter, 1); }
    }
    if ($currency !== 'all') { $ow .= ' AND O.[Currency] = :cur'; $op[':cur'] = $currency; }
    foreach (['bill' => ['Bill To', $billTo]] as $k => [$col, $vals]) {
        if (!$vals) continue;
        $ph = [];
        foreach ($vals as $i => $v) { $ph[] = ":{$k}{$i}"; $op[":{$k}{$i}"] = $v; }
        $ow .= " AND O.[$col] IN (" . implode(',', $ph) . ')';
    }

    // Accessorial-side filter
    $aw = $ow . " AND A.[Category] IN ($catSql)";
    $ap = $op;
    if ($code !== '') { $aw .= ' AND A.[Charge Code] = :code'; $ap[':code'] = $code; }
    if ($hasLink && $src === 'order') $aw .= " AND A.[Link Method] = 'Order'";
    if ($hasLink && $src === 'sinv') $aw .= " AND A.[Link Method] <> 'Order'";
    $join = "$A A INNER JOIN $O O ON A.[Order Number] = O.[Order Number]";

    $q = function ($sql, $p) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };

    $r = $q("SELECT COUNT(*) AS n, COUNT(DISTINCT O.[Order Number]) AS ord, SUM(A.[Amount]) AS amt, SUM(CASE WHEN $isS = 1 THEN A.[Amount] ELSE 0 END) AS sinv FROM $join WHERE $aw", $ap)[0];
    $tot = ['amt' => (float)$r['amt'], 'lines' => (int)$r['n'], 'orders' => (int)$r['ord'], 'sinv' => (float)$r['sinv']];

    $r = $q("SELECT COUNT(*) AS n, SUM(O.[Line Haul Revenue]) AS lh FROM $O O WHERE $ow", $op)[0];
    $allOrders = (int)$r['n']; $lineHaul = (float)$r['lh'];

    // Per-customer order counts and line haul (for the Attach / % of line haul columns on the Bill To level)
    $custAll = [];
    foreach ($q("SELECT O.[Bill To] AS cust, COUNT(*) AS n, SUM(O.[Line Haul Revenue]) AS lh FROM $O O WHERE $ow GROUP BY O.[Bill To]", $op) as $c) {
        $custAll[trim((string)$c['cust'])] = [(int)$c['n'], round((float)$c['lh'], 2)];
    }

    // Every matching charge line (capped); the page groups and sorts them in the browser
    $cols = "O.[Delivery Date Only] AS dd, O.[Order Number] AS ord, O.[Bill To] AS cust, A.[Invoice Number] AS inv, A.[Charge Code] AS code, A.[Charge Description] AS descr, A.[Category] AS cat, A.[Quantity] AS qty, A.[Rate] AS rate, A.[Amount] AS amt" . ($hasLink ? ", A.[Link Method] AS lm, A.[Source Invoice] AS sinv" : ", '' AS lm, '' AS sinv");
    $linesCut = false;
    $detail = $q("SELECT TOP " . ($export ? 50000 : 20001) . " $cols FROM $join WHERE $aw ORDER BY O.[Delivery Date Only] DESC, O.[Order Number], A.[Line Seq]", $ap);
    if (!$export && count($detail) > 20000) { $linesCut = true; array_pop($detail); }

    if (!$export) {
        // Option lists for the header filters (all data, like the other pages)
        $col = function ($sql) use ($pdo) { try { return array_map('trim', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { return []; } };
        $optBill = $col("SELECT DISTINCT TOP 3000 [Bill To] FROM $O WHERE [Bill To] IS NOT NULL ORDER BY 1");
        $optCodes = $col("SELECT DISTINCT [Charge Code] FROM $A WHERE [Category] IN ($catSql) ORDER BY 1");
    }
} catch (Throwable $e) {
    error_log('customer-summary/accessorials.php: ' . $e->getMessage());
    $error = 'Could not read dbo.OrderAccessorials / OrdersReporting. The Orders refresh with the new tables may not be deployed, or report_ro lacks SELECT on OrderAccessorials (sql/75).';
}

if ($export && !$error) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="accessorials_' . date('Ymd') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Delivery date', 'Order', 'Bill to', 'Invoice', 'Code', 'Description', 'Category', 'Qty', 'Rate', 'Amount', 'Link method', 'S invoice']);
    foreach ($detail as $d) fputcsv($o, [ac_day($d['dd']), trim($d['ord']), $d['cust'], $d['inv'], trim($d['code']), $d['descr'], $d['cat'], $d['qty'], $d['rate'], $d['amt'], $d['lm'], $d['sinv']]);
    fclose($o);
    exit;
}

$avg = $tot['orders'] ? $tot['amt'] / $tot['orders'] : 0;
$attach = $allOrders ? 100 * $tot['orders'] / $allOrders : 0;
$pctLh = $lineHaul ? 100 * $tot['amt'] / $lineHaul : 0;
$jsLines = [];
foreach ($detail as $d) {
    $jsLines[] = [ac_day($d['dd']), trim((string)$d['ord']), trim((string)$d['cust']), trim((string)$d['inv']), trim((string)$d['code']),
                  trim((string)$d['descr']), (float)$d['qty'], (float)$d['rate'], (float)$d['amt'],
                  ($d['lm'] === 'Order' || $d['lm'] === '') ? 'Order' : 'S ' . trim((string)$d['sinv']) . ' (' . $d['lm'] . ')',
                  trim((string)$d['cat'])];
}
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$cur = ['year' => $year, 'month' => $month, 'quarter' => $quarter, 'from' => $from, 'to' => $to, 'currency' => $currency,
        'bill' => $billTo, 'code' => $code, 'source' => $src, 'fuel' => $incFuel ? '1' : '0', 'tax' => $incTax ? '1' : '0'];
$qs = function (array $o = []) use ($cur) { return '?' . http_build_query(array_merge($cur, $o)); };
$monthNames = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
$multi = [
    ['bill', 'Bill To', $optBill, $billTo],
];
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Accessorial Analysis</title>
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
    <nav class="breadcrumb"><a href="./">Customer Summary</a> &rsaquo; Accessorial Analysis</nav>
  </div>
  <form method="get" id="f" style="display:contents;">
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Customer Selections</span>
          <a class="reset-link" href="accessorials.php">Reset</a>
        </div>
        <?php foreach ($multi as [$key, $label, $opts, $sel]): ?>
        <div class="control-group-row">
          <div class="columns-filter" data-label="<?= h($label) ?>">
            <button type="button" class="columns-btn"><?= h($label) ?>: All &#9662;</button>
            <div class="columns-panel">
              <div class="columns-panel-actions">
                <button type="button" data-act="all">Select all</button>
                <button type="button" data-act="none">Clear</button>
              </div>
              <?php foreach ($opts as $o): ?>
                <label class="columns-option"><input type="checkbox" name="<?= h($key) ?>[]" value="<?= h($o) ?>" <?= in_array($o, $sel, true) ? 'checked' : '' ?>><span><?= h($o) ?></span></label>
              <?php endforeach; ?>
              <?php foreach ($sel as $o) if (!in_array($o, $opts, true)): ?>
                <label class="columns-option"><input type="checkbox" name="<?= h($key) ?>[]" value="<?= h($o) ?>" checked><span><?= h($o) ?></span></label>
              <?php endif; ?>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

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
        <span class="control-group-label">Currency</span>
        <div class="control-group-row">
          <input type="hidden" name="currency" id="currencyInput" value="<?= h($currency) ?>">
          <div class="seg" id="currencySeg">
            <button type="button" data-v="all" class="<?= $currency === 'all' ? 'active' : '' ?>">Both</button>
            <button type="button" data-v="CAD" class="<?= $currency === 'CAD' ? 'active' : '' ?>">CA$</button>
            <button type="button" data-v="USD" class="<?= $currency === 'USD' ? 'active' : '' ?>">US$</button>
          </div>
        </div>
      </div>

      <div class="control-group">
        <span class="control-group-label">Charge</span>
        <div class="control-group-row">
          <select name="code" class="month-select" data-submit>
            <option value="">All Codes</option>
            <?php foreach ($optCodes as $c): ?><option value="<?= h($c) ?>" <?= $c === $code ? 'selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
            <?php if ($code !== '' && !in_array($code, $optCodes, true)): ?><option value="<?= h($code) ?>" selected><?= h($code) ?></option><?php endif; ?>
          </select>
          <input type="hidden" name="source" id="sourceInput" value="<?= h($src) ?>">
          <div class="seg" id="sourceSeg">
            <button type="button" data-v="all" class="<?= $src === 'all' ? 'active' : '' ?>">All</button>
            <button type="button" data-v="order" class="<?= $src === 'order' ? 'active' : '' ?>">On Order</button>
            <button type="button" data-v="sinv" class="<?= $src === 'sinv' ? 'active' : '' ?>">S Invoices</button>
          </div>
        </div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Include</span>
        <div class="control-group-row">
          <input type="hidden" name="fuel" id="fuelInput" value="<?= $incFuel ? '1' : '0' ?>">
          <input type="hidden" name="tax" id="taxInput" value="<?= $incTax ? '1' : '0' ?>">
          <button type="button" class="toggle-chip<?= $incFuel ? ' active' : '' ?>" data-inc="fuelInput">Fuel</button>
          <button type="button" class="toggle-chip<?= $incTax ? ' active' : '' ?>" data-inc="taxInput">Tax</button>
        </div>
      </div>
    </div>
  </header>
  </form>

  <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
  <?php if (!$error): ?>
  <?php if (!$hasLink): ?><div class="err">The [Link Method] column is not on OrderAccessorials yet, so the S-invoice split and Source filter are unavailable.</div><?php endif; ?>
  <div class="stat-bar">
    <div class="stat"><div class="k"><?= ($incFuel || $incTax) ? 'Charges' : 'Accessorials' ?></div><div class="v"><?= ac_money($tot['amt']) ?></div></div>
    <div class="stat"><div class="k">of which S invoices</div><div class="v"><?= ac_money($tot['sinv']) ?></div></div>
    <div class="stat"><div class="k">Orders with accessorials</div><div class="v"><?= number_format($tot['orders']) ?> <small>of <?= number_format($allOrders) ?></small></div></div>
    <div class="stat"><div class="k">Attach rate</div><div class="v"><?= number_format($attach, 1) ?>%</div></div>
    <div class="stat"><div class="k">Avg / order with</div><div class="v"><?= ac_money($avg) ?></div></div>
    <div class="stat"><div class="k">% of line haul</div><div class="v"><?= number_format($pctLh, 2) ?>%</div></div>
    <div class="stat"><div class="k">Charge lines</div><div class="v"><?= number_format($tot['lines']) ?></div></div>
  </div>
  <div class="main">
  <?php if (!$tot['lines']): ?>
    <div class="empty-state">No accessorial charges for this selection.</div>
  <?php else: ?>
  <div class="tools">
    <div class="seg" id="expSeg"><button type="button" id="expAll">+ All</button><button type="button" id="colAll">- All</button></div>
    <div class="seg" id="viewSeg">
      <button type="button" data-view="bill" class="active">Bill To</button>
      <button type="button" data-view="month">Month</button>
      <button type="button" data-view="code">Charge Code</button>
    </div>
    <span class="trail" id="trail"></span>
    <a class="tool-btn" href="<?= h($qs(['export' => 'csv'])) ?>">Export to CSV</a>
  </div>
  <?php if ($linesCut): ?><p class="note">More than 20,000 charge lines match, so only the newest 20,000 are shown here (the totals above cover everything). Narrow the filters, or use Export to CSV for up to 50,000.</p><?php endif; ?>
  <div id="tree" data-lines="<?= h(json_encode($jsLines, $jsonFlags)) ?>" data-cust="<?= h(json_encode((object)$custAll, $jsonFlags)) ?>" data-lh="<?= h((string)round($lineHaul, 2)) ?>"></div>
  <?php endif; ?>
  </div>
  <?php endif; ?>

<script>
(function () {
  "use strict";
  var form = document.getElementById('f');
  var header = document.getElementById('reportHeader');
  var tog = document.getElementById('filtersToggle');
  var KEY = 'customer-summary-accessorials-filters-collapsed';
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
        return;                       // wait for Apply
      }
      form.submit();
    });
  }
  document.querySelectorAll('.toggle-chip[data-inc]').forEach(function (b) {
    b.addEventListener('click', function () { var i = document.getElementById(b.getAttribute('data-inc')); i.value = i.value === '1' ? '0' : '1'; form.submit(); });
  });
  seg('yearSeg', 'yearInput', true); seg('currencySeg', 'currencyInput'); seg('sourceSeg', 'sourceInput');
  document.querySelectorAll('.date-input').forEach(function (el) {
    el.addEventListener('change', function () {
      var f = form.elements['from'].value, t = form.elements['to'].value;
      if (f && t) form.submit();
    });
  });
  document.querySelectorAll('[data-submit]').forEach(function (el) { el.addEventListener('change', function () { form.submit(); }); });

  document.querySelectorAll('.columns-filter').forEach(function (box) {
    var btn = box.querySelector('.columns-btn'), panel = box.querySelector('.columns-panel');
    var label = box.getAttribute('data-label');
    function boxes() { return panel.querySelectorAll('input[type=checkbox]'); }
    function refresh() {
      var on = Array.prototype.filter.call(boxes(), function (c) { return c.checked; });
      var t = on.length === 0 ? 'All' : on.length === 1 ? on[0].value : on.length + ' selected';
      if (t.length > 26) t = t.slice(0, 25) + '…';
      btn.innerHTML = label + ': ' + t.replace(/&/g, '&amp;').replace(/</g, '&lt;') + ' &#9662;';
    }
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      document.querySelectorAll('.columns-panel.open').forEach(function (p) { if (p !== panel) p.classList.remove('open'); });
      panel.classList.toggle('open');
    });
    panel.addEventListener('click', function (e) { e.stopPropagation(); });
    var timer = null;
    function queue() { clearTimeout(timer); timer = setTimeout(function () { form.submit(); }, 700); }   // applies after the last tick
    panel.addEventListener('change', function () { refresh(); queue(); });
    panel.querySelector('[data-act=all]').addEventListener('click', function () { boxes().forEach(function (c) { c.checked = true; }); refresh(); queue(); });
    panel.querySelector('[data-act=none]').addEventListener('click', function () { boxes().forEach(function (c) { c.checked = false; }); refresh(); queue(); });
    refresh();
  });

  // ---- Drill-down tree: Bill To > Code, Month > Bill To > Code, Code > Bill To > Month, then the charge lines ----
  var tree = document.getElementById('tree');
  if (tree) {
    var L = JSON.parse(tree.getAttribute('data-lines') || '[]');   // [day, order, billTo, invoice, code, descr, qty, rate, amt, source]
    var CA = JSON.parse(tree.getAttribute('data-cust') || '{}');   // billTo -> [all orders, line haul]
    var D = { dd: 0, ord: 1, cust: 2, inv: 3, code: 4, descr: 5, qty: 6, rate: 7, amt: 8, src: 9, cat: 10 };
    var DIMS = {
      bill:  { name: 'Bill To', key: function (r) { return r[2]; } },
      month: { name: 'Month',   key: function (r) { return r[0].slice(0, 7); } },
      code:  { name: 'Code',    key: function (r) { return r[4]; } }
    };
    var VIEWS = { bill: ['bill', 'code', 'month'], month: ['month', 'bill', 'code'], code: ['code', 'bill', 'month'] };
    var view = 'bill';
    try { var sv = localStorage.getItem('customer-summary-accessorials-view'); if (VIEWS[sv]) view = sv; } catch (e) {}
    var sorts = {};                      // "view:depth" -> {k, dir}
    var total = 0; L.forEach(function (r) { total += r[8]; });
    var LH = parseFloat(tree.getAttribute('data-lh')) || 0;

    function esc(t) { return String(t == null ? '' : t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
    function money(v, d) { var n = Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d }); return (v < 0 ? '-$' : '$') + n; }
    function num(v) { return v.toLocaleString('en-US'); }
    function monthLabel(ym) {            // 2026-01 -> "Jan 2026" (sorting still uses the YYYY-MM key)
      var m = /^(\d{4})-(\d{2})/.exec(ym || ''); if (!m) return ym || '';
      return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m[2] - 1] + ' ' + m[1];
    }
    function dayLabel(iso) {            // 2026-10-01 -> "Thu, Oct 1" (sorting still uses the ISO date)
      var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ''); if (!m) return iso || '';
      return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
    }
    function trimNum(v) { return String(Math.round(v * 10000) / 10000); }

    function groupBy(rows, dim) {
      var m = {}, out = [];
      rows.forEach(function (r) {
        var k = DIMS[dim].key(r), g = m[k];
        if (!g) { g = m[k] = { label: k, rows: [], ords: {}, descr: '' }; out.push(g); }
        g.rows.push(r); g.ords[r[1]] = 1; if (!g.descr && dim === 'code') g.descr = r[5];
      });
      out.forEach(function (g) {
        g.orders = Object.keys(g.ords).length; g.lines = g.rows.length;
        g.amt = g.rows.reduce(function (a, r) { return a + r[8]; }, 0);
        g.avg = g.orders ? g.amt / g.orders : 0;
        g.share = total ? 100 * g.amt / total : 0;
        if (dim === 'bill') { var c = CA[g.label] || [0, 0]; g.all = c[0]; g.attach = c[0] ? 100 * g.orders / c[0] : 0; g.pctlh = c[1] ? 100 * g.amt / c[1] : 0; }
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

    function groupCols(dim, depth) {
      var c = [{ k: 'label', t: DIMS[dim].name, l: 1 }, { k: 'orders', t: 'Orders' }];
      if (dim === 'bill' && depth === 0) c.push({ k: 'all', t: 'All Orders' }, { k: 'attach', t: 'Attach' });
      c.push({ k: 'lines', t: 'Lines' }, { k: 'amt', t: 'Accessorials' }, { k: 'avg', t: 'Avg / Order' }, { k: 'share', t: 'Share' });
      if (dim === 'bill' && depth === 0) c.push({ k: 'pctlh', t: '% of Line Haul' });
      return c;
    }
    function groupCell(g, c, dim) {
      switch (c.k) {
        case 'label': return esc(dim === 'month' ? monthLabel(g.label) : g.label) + (dim === 'code' && g.descr ? ' <span class="dsc">' + esc(g.descr) + '</span>' : '');
        case 'orders': case 'all': case 'lines': return num(g[c.k]);
        case 'attach': case 'share': return g[c.k].toFixed(1) + '%';
        case 'pctlh': return g.all ? g.pctlh.toFixed(2) + '%' : '-';
        case 'amt': case 'avg': return money(g[c.k], 2);
      }
      return '';
    }

    function renderGroups(rows, levels, depth, host) {
      var dim = levels[depth], cols = groupCols(dim, depth);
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

    function toggle(tr, g, levels, depth, force) {
      var nx = tr.nextElementSibling, cell = nx.firstElementChild;
      var open = force === undefined ? !tr.classList.contains('open') : force;
      tr.classList.toggle('open', open); nx.style.display = open ? '' : 'none';
      if (open && !cell.firstChild) {
        if (depth + 1 < levels.length) renderGroups(g.rows, levels, depth + 1, cell); else renderDetails(g.rows, cell);
      }
      return cell;
    }

    var DCOLS = [['dd', 'Delivered', 1], ['ord', 'Order', 1], ['cust', 'Bill To', 1], ['inv', 'Invoice', 1], ['code', 'Code', 1], ['descr', 'Description', 1], ['cat', 'Category', 1], ['qty', 'Qty'], ['rate', 'Rate'], ['amt', 'Amount'], ['src', 'Source', 1]];
    function renderDetails(rows, host) {
      var st = sortOf('d', { k: 'dd', dir: 'desc' });
      var idx = D[st.k], dir = st.dir === 'asc' ? 1 : -1;
      var sorted = rows.slice().sort(function (a, b) {
        var x = a[idx], y = b[idx];
        var r = typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true });
        return r * dir;
      });
      var h = '<table class="inner"><thead><tr>';
      DCOLS.forEach(function (c) { h += '<th class="' + (c[2] ? 'l ' : '') + 'srt' + (c[0] === st.k ? ' sorted ' + st.dir : '') + '" data-k="' + c[0] + '">' + c[1] + '</th>'; });
      h += '</tr></thead><tbody>';
      sorted.forEach(function (r) {
        h += '<tr><td class="l">' + esc(dayLabel(r[0])) + '</td><td class="l">' + esc(r[1]) + '</td><td class="l">' + esc(r[2]) + '</td><td class="l">' + esc(r[3]) + '</td><td class="l">' + esc(r[4]) + '</td><td class="l">' + esc(r[5]) +
             '</td><td class="l">' + esc(r[10]) + '</td><td>' + trimNum(r[6]) + '</td><td>' + trimNum(r[7]) + '</td><td class="' + (r[8] < 0 ? 'neg' : '') + '">' + money(r[8], 2) + '</td><td class="l">' + esc(r[9]) + '</td></tr>';
      });
      host.innerHTML = h + '</tbody></table>';
      host.querySelectorAll('th.srt').forEach(function (th) {
        th.addEventListener('click', function () {
          var k = th.getAttribute('data-k'), cur = sorts[view + ':d'];
          sorts[view + ':d'] = { k: k, dir: cur.k === k && cur.dir === 'desc' ? 'asc' : (cur.k === k ? 'desc' : (['qty', 'rate', 'amt'].indexOf(k) < 0 ? 'asc' : 'desc')) };
          renderDetails(rows, host);
        });
      });
    }

    function expandAll(open) {
      var levels = VIEWS[view];
      // Opens every group level (not the charge lines, which can be thousands of rows).
      var pending = Array.prototype.slice.call(tree.querySelectorAll('tr.grow'));
      var guard = 0;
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
      try { localStorage.setItem('customer-summary-accessorials-view', view); } catch (e) {}
    }
    document.getElementById('viewSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) { view = b.getAttribute('data-view'); draw(); } });
    document.getElementById('expAll').addEventListener('click', function () { expandAll(true); });
    document.getElementById('colAll').addEventListener('click', function () { expandAll(false); });
    draw();
  }

  // A fully ticked list means "no filter" (also keeps the URL and the IN list short).
  form.addEventListener('submit', function () {
    document.querySelectorAll('.columns-panel').forEach(function (p) {
      var all = p.querySelectorAll('input[type=checkbox]');
      var on = Array.prototype.filter.call(all, function (c) { return c.checked; });
      if (all.length && on.length === all.length) all.forEach(function (c) { c.checked = false; });
    });
  });
  document.addEventListener('click', function () { document.querySelectorAll('.columns-panel.open').forEach(function (p) { p.classList.remove('open'); }); });
})();
</script>
</body>
</html>
