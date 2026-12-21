<?php
/**
 * Open Work Orders -- every repair order in TMT (TMWAMS.dbo.VIEW_REPAIRORDER_SUMMARY, one row per order) that is not
 * CLOSED, listed on its own so they can be reviewed and closed. Read straight from TMT, so it does not depend on the
 * outside job that fills dbo.OpenWorkOrders. Sections come from TMWAMS.dbo.VIEW_REPAIRORDER (one row per section).
 * Only units that are in the asset tables (tractors: dbo.VehicleAssetInfo, trailers: dbo.TrailerAssetInfo) and Active
 * are listed; Missing Assets 'Exclude' decisions are honoured. No PM or Annual Safety columns. Read-only.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-open-work-orders');
require __DIR__ . '/../_asset.php';

/** TMT stores section comments as RTF ({\rtf1 ... \par ...}); return the plain text. Plain (non-RTF) text is returned as is. */
function rtf_to_text(string $rtf): string {
    $rtf = trim($rtf);
    if (strncmp($rtf, '{\\rtf', 5) !== 0) return $rtf;
    $out = ''; $n = strlen($rtf); $depth = 0; $skipDepth = null; $uc = 1;
    for ($i = 0; $i < $n; $i++) {
        $c = $rtf[$i];
        if ($c === '{') { $depth++; continue; }
        if ($c === '}') { if ($skipDepth !== null && $depth <= $skipDepth) $skipDepth = null; $depth--; continue; }
        if ($c === "\r" || $c === "\n") continue;
        if ($c !== '\\') { if ($skipDepth === null) $out .= $c; continue; }
        $i++; if ($i >= $n) break;
        $d = $rtf[$i];
        if ($d === '\\' || $d === '{' || $d === '}') { if ($skipDepth === null) $out .= $d; continue; }
        if ($d === '*') { if ($skipDepth === null) $skipDepth = $depth; continue; }
        if ($d === "'") { $hex = substr($rtf, $i + 1, 2); $i += 2; if ($skipDepth === null && ctype_xdigit($hex)) $out .= mb_convert_encoding(chr(hexdec($hex)), 'UTF-8', 'Windows-1252'); continue; }
        if (!ctype_alpha($d)) continue;
        $j = $i; while ($j < $n && ctype_alpha($rtf[$j])) $j++;
        $word = substr($rtf, $i, $j - $i);
        $k = $j; if ($k < $n && ($rtf[$k] === '-' || ctype_digit($rtf[$k]))) { $k++; while ($k < $n && ctype_digit($rtf[$k])) $k++; }
        $num = $k > $j ? (int)substr($rtf, $j, $k - $j) : null;
        $i = $k; if ($i < $n && $rtf[$i] === ' ') $i++; $i--;
        if ($skipDepth === null && in_array($word, ['fonttbl', 'colortbl', 'stylesheet', 'info', 'pict'], true)) { $skipDepth = $depth; continue; }
        if ($skipDepth !== null) continue;
        if ($word === 'par' || $word === 'line') $out .= "\n";
        elseif ($word === 'tab') $out .= "\t";
        elseif ($word === 'u' && $num !== null) { $out .= mb_chr($num < 0 ? $num + 65536 : $num, 'UTF-8'); $i += $uc; }
        elseif ($word === 'uc' && $num !== null) $uc = $num;
    }
    return trim(preg_replace("/[ \t]+\n|\n{3,}/", "\n\n", $out));
}

$loadError = null; $rows = [];
try {
    $pdo = get_pdo();
    // $w = the summary row. Not closed + a current asset.
    $cond = "UPPER(LTRIM(RTRIM(ISNULL(w.STATUS, '')))) <> 'CLOSED'
         AND (EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo v WHERE (v.Number = LTRIM(RTRIM(w.UNITNUMBER)) OR v.Number + 'T' = LTRIM(RTRIM(w.UNITNUMBER))) AND ISNULL(v.Active, 1) <> 0)
           OR EXISTS (SELECT 1 FROM dbo.TrailerAssetInfo t WHERE t.Number = LTRIM(RTRIM(w.UNITNUMBER)) AND ISNULL(t.Active, 1) <> 0))
         AND NOT EXISTS (SELECT 1 FROM dbo.AssetExceptions x WHERE x.Unit = LTRIM(RTRIM(w.UNITNUMBER)) AND x.Decision = 'Exclude')";
    $st = $pdo->query("SELECT LTRIM(RTRIM(w.ORDERNUM)) AS wo, LTRIM(RTRIM(w.UNITNUMBER)) AS unit, LTRIM(RTRIM(w.UNITTYPE)) AS utype,
                              LTRIM(RTRIM(w.STATUS)) AS status, LTRIM(RTRIM(w.SHOPID)) AS shop, LTRIM(RTRIM(w.ROTYPE)) AS rotype,
                              LTRIM(RTRIM(w.VENDOR)) AS vendor, w.PRIORITY AS priority,
                              CONVERT(varchar(10), w.OPENED, 120) AS opened, DATEDIFF(day, w.OPENED, GETDATE()) AS days,
                              w.LINETOTAL AS total, CONVERT(varchar(10), w.COMPLTDATE, 120) AS completed, LTRIM(RTRIM(w.COMPLTBY)) AS completedBy,
                              LTRIM(RTRIM(w.CREATEDBY)) AS createdBy,
                              LTRIM(RTRIM(w.MAKE)) AS make, LTRIM(RTRIM(w.MODEL)) AS model, w.MODELYEAR AS myear, LTRIM(RTRIM(w.METERTYPE)) AS meter, w.READING AS reading,
                              LTRIM(RTRIM(w.PHYLOCATION)) AS loc, LTRIM(RTRIM(w.PONUMBER)) AS po, LTRIM(RTRIM(w.REFINVOICE)) AS refInv, LTRIM(RTRIM(w.REPCLASS)) AS repClass
                       FROM TMWAMS.dbo.VIEW_REPAIRORDER_SUMMARY w
                       WHERE $cond ORDER BY w.OPENED, w.ORDERNUM");
    $byWo = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['days'] = $r['days'] === null ? null : (int)$r['days'];
        $r['priority'] = $r['priority'] === null ? null : (int)$r['priority'];
        $r['total'] = $r['total'] === null ? null : (float)$r['total']; $r['reading'] = $r['reading'] === null ? null : (float)$r['reading'];
        $r['sections'] = 0; $r['secStatus'] = ''; $r['secList'] = []; $r['modified'] = ''; $r['modBy'] = '';
        $byWo[$r['wo']] = count($rows); $rows[] = $r;
    }
    // One row per section (the view may repeat a section; keep one status per order+section and the newest change).
    $secs = [];
    $st = $pdo->query("SELECT LTRIM(RTRIM(r.ORDERNUM)) AS wo, r.SECTIONNUM AS sec, LTRIM(RTRIM(r.SECSTATUS)) AS ss,
                              LTRIM(RTRIM(r.COMPLAINT)) AS complaint, LTRIM(RTRIM(r.COMPCODE)) AS code, LTRIM(RTRIM(r.REPREASON)) AS reason,
                              CAST(r.SECCOMMENT AS varchar(4000)) AS comment, CONVERT(varchar(10), r.COMPLTDATE, 120) AS done, LTRIM(RTRIM(r.BILLABLE)) AS billable,
                              LTRIM(RTRIM(r.INVOICENO)) AS invno,
                              CONVERT(varchar(16), r.MODIFIED, 120) AS modified, LTRIM(RTRIM(r.MODIFIEDBY)) AS modBy
                       FROM TMWAMS.dbo.VIEW_REPAIRORDER r
                       WHERE EXISTS (SELECT 1 FROM TMWAMS.dbo.VIEW_REPAIRORDER_SUMMARY w WHERE w.ORDERNUM = r.ORDERNUM AND $cond)");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $i = $byWo[$s['wo']] ?? null; if ($i === null) continue;
        $secs[$s['wo']][(string)$s['sec']] = (string)$s['ss'];
        $rows[$i]['secList'][(string)$s['sec']] = ['n' => (int)$s['sec'], 'status' => (string)$s['ss'], 'complaint' => (string)$s['complaint'], 'code' => (string)$s['code'],
            'reason' => (string)$s['reason'], 'comment' => rtf_to_text((string)$s['comment']), 'done' => (string)$s['done'], 'billable' => (string)$s['billable'], 'invno' => (string)$s['invno'], 'by' => (string)$s['modBy']];
        if ($s['modified'] !== null && $s['modified'] > $rows[$i]['modified']) { $rows[$i]['modified'] = $s['modified']; $rows[$i]['modBy'] = (string)$s['modBy']; }
    }
    foreach ($secs as $wo => $list) {
        $i = $byWo[$wo]; $sl = array_values($rows[$i]['secList']); usort($sl, function ($a, $b) { return $a['n'] <=> $b['n']; }); $rows[$i]['secList'] = $sl; $rows[$i]['sections'] = count($list);
        $cnt = array_count_values(array_map(function ($v) { return $v === '' ? '(none)' : $v; }, array_values($list)));
        ksort($cnt);
        $parts = []; foreach ($cnt as $k => $n) $parts[] = $k . ($n > 1 ? ' x' . $n : '');
        $rows[$i]['secStatus'] = implode(', ', $parts);
    }
} catch (Throwable $e) {
    $loadError = safe_err($e);
}
$breadcrumb = '<a href="' . BASE_URL . '/maintenance/">Maintenance</a> / Open Work Orders';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Open Work Orders</title>
<?php require __DIR__ . '/../_style.php'; ?>
<style>
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;}
  td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:9px;} th.sorted.desc::after{content:' \25BC';}
  .st{display:inline-block; font-size:11px; font-weight:600; padding:1px 9px; border-radius:10px; background:#e6e8ec; color:#5b6472;}
  .st.open{background:#e3eefa; color:#1f4f8f;} .st.pend{background:#fdf0dc; color:#8a5314;}
  .old{color:var(--red); font-weight:600;}
  .num-in{width:70px;}
  tr.wo{cursor:pointer;} tr.wo:hover td{background:#f3f6fa;} tr.wo td:first-child::before{content:'\25B8'; color:#7b8696; margin-right:6px; display:inline-block;} tr.wo.open td:first-child::before{content:'\25BE';}
  tr.det > td{background:#f7f9fc; padding:10px 16px 14px 34px; border-bottom:1px solid #d9dfe8;}
  .kv{display:flex; flex-wrap:wrap; gap:6px 28px; margin-bottom:10px; font-size:12px;} .kv span{color:var(--muted);} .kv b{color:var(--ink); font-weight:600;}
  table.sub{width:auto; min-width:70%; font-size:12px;} table.sub th{position:static;}
  tr.grp{cursor:pointer;} tr.grp > td{background:#e8edf5; font-weight:600; color:var(--navy); padding-left:calc(10px + var(--lvl) * 22px); border-top:1px solid #cfd7e3;}
  tr.grp:hover > td{background:#dde5f0;} tr.grp > td::before{content:'\25BE'; margin-right:7px; color:#5b6472;} tr.grp.coll > td::before{content:'\25B8';}
  tr.grp .gl{font-weight:400; font-size:11px; color:#5b6472; text-transform:uppercase; letter-spacing:.04em; margin-right:4px;} tr.grp .gc{font-weight:400; font-size:12px; color:#5b6472; margin-left:10px;}
  details.ms{position:relative; display:inline-block; min-width:130px;} details.ms > summary{list-style:none; cursor:pointer; padding:5px 22px 5px 9px; border:1px solid #c5ccd6; border-radius:6px; background:#fff; font-size:13px; white-space:nowrap;}
  details.ms > summary::-webkit-details-marker{display:none;} details.ms > summary::after{content:'\25BE'; position:absolute; right:8px; color:#5b6472;}
  details.ms .msb{position:absolute; z-index:50; top:100%; left:0; min-width:100%; margin-top:2px; background:#fff; border:1px solid #c5ccd6; border-radius:6px; box-shadow:0 4px 14px rgba(0,0,0,.15); padding:4px 0; max-height:260px; overflow:auto;}
  details.ms label{display:flex; gap:7px; align-items:center; padding:3px 12px; font-size:13px; cursor:pointer; white-space:nowrap;} details.ms label:hover{background:#f3f6fa;}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
</style>
</head>
<body data-page="open-work-orders">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Order status</span>
        <div class="control-group-row"><details class="ms" id="fStatus"><summary>All</summary><div class="msb"></div></details></div></div>
      <div class="control-group"><span class="control-group-label" title="Orders that have at least one section with this status">Section status</span>
        <div class="control-group-row"><details class="ms" id="fSec"><summary>All</summary><div class="msb"></div></details></div></div>
      <div class="control-group"><span class="control-group-label">Shop</span>
        <div class="control-group-row"><select id="fShop" class="unit-select"><option value="">All</option></select></div></div>
      <div class="control-group"><span class="control-group-label" title="Only orders open at least this many days">Open at least (days)</span>
        <div class="control-group-row"><input type="number" id="fDays" class="text-input num-in" min="0" step="10" value="0"></div></div>
      <div class="control-group"><span class="control-group-label">Unit Type</span>
        <div class="control-group-row"><select id="fUType" class="unit-select"><option value="">All</option></select></div></div>
      <div class="control-group"><span class="control-group-label">RO type</span>
        <div class="control-group-row"><select id="fType" class="unit-select"><option value="">All</option></select></div></div>
      <div class="control-group"><span class="control-group-label" title="Orders with no sections on them">No sections</span>
        <div class="control-group-row"><select id="fEmpty" class="unit-select"><option value="">Show</option><option value="only">Only these</option><option value="hide">Hide these</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span>
        <div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:140px" placeholder="unit, order, vendor"></div></div>
      <div class="control-group"><span class="control-group-label">&nbsp;</span>
        <div class="control-group-row"><button type="button" class="btn" id="csvBtn">Export CSV</button></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div class="body">
    <div class="table-search">
      <div class="seg small" id="grpSeg" title="Click to add a level, click a lit one again to remove it. The order you click is the nesting order.">
        <button type="button" data-g="" class="active">No Grouping</button>
        <button type="button" data-g="vendor">By Vendor</button>
        <button type="button" data-g="unit">By Unit</button>
        <button type="button" data-g="month">By Opened (Month)</button>
      </div>
      <span id="foldBtns" style="display:none;gap:6px;">
        <button type="button" class="small-btn" id="expandAllBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Expand all</button>
        <button type="button" class="small-btn" id="collapseAllBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Collapse all</button>
      </span>
    </div>
    <div class="table-wrap">
    <?php if ($loadError): ?>
      <div class="load-error"><strong>Couldn't load Open Work Orders.</strong><br><?= h($loadError) ?><br><br>If this mentions a denied permission or an unknown object, run <code>sql/116_Seed-Maintenance-OpenWorkOrders.sql</code>.</div>
    <?php else: ?>
      <table id="tbl"><thead><tr>
        <th data-k="wo">Work order</th><th data-k="unit">Unit</th><th data-k="status">Order status</th><th data-k="shop">Shop</th><th data-k="rotype">RO type</th><th data-k="vendor">Vendor</th>
        <th data-k="opened">Opened</th><th data-k="days" class="n">Days open</th><th data-k="sections" class="n">Sections</th><th data-k="secStatus">Section status</th>
        <th data-k="total" class="n">Total</th><th data-k="completed">Completed</th><th data-k="createdBy">Created by</th><th data-k="modified">Last modified</th><th data-k="modBy">Modified by</th></tr></thead><tbody></tbody></table>
      <div class="empty-state" id="empty" style="display:none">No work orders match.</div>
    <?php endif; ?>
    </div>
  </div>
</div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../_common.js'); ?>

  if (<?= $loadError ? 'true' : 'false' ?>) return;
  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var $ = function (id) { return document.getElementById(id); };
  var sortKey = 'days', sortDir = -1, view = [];
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function fill(sel, key) {
    var seen = {}; ALL.forEach(function (r) { if (r[key]) seen[r[key]] = 1; });
    Object.keys(seen).sort().forEach(function (v) { var o = document.createElement('option'); o.value = v; o.textContent = v; sel.appendChild(o); });
  }
  // Multi-select drop-down: tick any number of values; nothing ticked = All.
  function msFill(el, values) {
    el.querySelector('.msb').innerHTML = values.sort().map(function (v) { return '<label><input type="checkbox" value="' + esc(v) + '"> ' + esc(v) + '</label>'; }).join('');
    el.addEventListener('change', function () { var n = msVals(el).length; el.querySelector('summary').textContent = n === 0 ? 'All' : (n === 1 ? msVals(el)[0] : n + ' selected'); render(); });
  }
  function msVals(el) { return Array.prototype.map.call(el.querySelectorAll('input:checked'), function (c) { return c.value; }); }
  document.addEventListener('click', function (e) { document.querySelectorAll('details.ms[open]').forEach(function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); }); });
  (function () { var seen = {}, seen2 = {};
    ALL.forEach(function (r) { if (r.status) seen2[r.status] = 1; r.secList.forEach(function (s) { seen[s.status || '(none)'] = 1; }); });
    msFill($('fSec'), Object.keys(seen)); msFill($('fStatus'), Object.keys(seen2)); })();
  function hasSec(r, vs) { return r.secList.some(function (s) { return vs.indexOf(s.status || '(none)') >= 0; }); } fill($('fShop'), 'shop'); fill($('fType'), 'rotype'); fill($('fUType'), 'utype');
  function rowHtml(r) {
      var sc = /pend/i.test(r.status) ? ' pend' : (/open/i.test(r.status) ? ' open' : '');
      return '<tr class="wo' + (OPEN[r.wo] ? ' open' : '') + '" data-wo="' + esc(r.wo) + '"><td>' + esc(r.wo) + '</td><td>' + esc(r.unit) + '</td><td><span class="st' + sc + '">' + esc(r.status) + '</span></td><td>' + esc(r.shop) + '</td><td>' + esc(r.rotype) + '</td><td>' + esc(r.vendor) + '</td>' +
        '<td>' + esc(r.opened) + '</td><td class="n' + (r.days > 90 ? ' old' : '') + '" >' + (r.days == null ? '' : r.days) + '</td>' +
        '<td class="n">' + r.sections + '</td><td>' + esc(r.secStatus) + '</td>' +
        '<td class="n">' + (r.total == null ? '' : r.total.toLocaleString(undefined, {style: 'currency', currency: 'USD'})) + '</td><td>' + esc(r.completed) + '</td>' +
        '<td>' + esc(r.createdBy) + '</td><td>' + esc(r.modified) + '</td><td>' + esc(r.modBy) + '</td></tr>' + (OPEN[r.wo] ? detail(r) : '');
  }
  var GROUPS = [], COLL = {};
  var GLABEL = {vendor: 'Vendor', unit: 'Unit', month: 'Opened (month)'};
  function gkey(r, g) { return g === 'vendor' ? (r.vendor || '(no vendor)') : g === 'unit' ? (r.unit || '(no unit)') : (r.opened ? r.opened.slice(0, 7) : '(no date)'); }
  function groupHtml(list, lvl, path) {
    if (lvl >= GROUPS.length) return list.map(rowHtml).join('');
    var g = GROUPS[lvl], map = {}, keys = [];
    list.forEach(function (r) { var k = gkey(r, g); if (!map[k]) { map[k] = []; keys.push(k); } map[k].push(r); });
    // keys are in order of first appearance in the sorted list, so groups follow the column sort (e.g. Days open puts the unit with the oldest order first)
    return keys.map(function (k) {
      var items = map[k], p = path + '|' + g + ':' + k, coll = COLL[p], oldest = 0, sec0 = 0;
      items.forEach(function (r) { if (r.days != null) oldest = Math.max(oldest, r.days); });
      var h = '<tr class="grp' + (coll ? ' coll' : '') + '" data-p="' + esc(p) + '" style="--lvl:' + lvl + '"><td colspan="15"><span class="gl">' + esc(GLABEL[g]) + '</span> ' + esc(k) +
        ' <span class="gc">' + items.length + ' order' + (items.length === 1 ? '' : 's') + ' &middot; oldest ' + oldest + (oldest === 1 ? ' day' : ' days') + '</span></td></tr>';
      return h + (coll ? '' : groupHtml(items, lvl + 1, p));
    }).join('');
  }
  var OPEN = {};
  function kv(k, v) { return v == null || v === '' ? '' : '<div><span>' + k + ':</span> <b>' + esc(v) + '</b></div>'; }
  function detail(r) {
    var veh = [r.myear, r.make, r.model].filter(Boolean).join(' ');
    var h = '<tr class="det"><td colspan="15"><div class="kv">' + kv('Unit', r.unit + (r.utype ? ' (' + r.utype + ')' : '')) + kv('Vehicle', veh) + kv('Meter', r.meter && r.reading != null ? r.meter + ' ' + r.reading.toLocaleString() : '') +
      kv('Location', r.loc) + kv('Priority', r.priority) + kv('Class', r.repClass) + kv('PO', r.po) + kv('Ref invoice', r.refInv) + kv('Completed by', r.completedBy) + '</div>';
    if (!r.secList.length) return h + '<em>No sections on this order.</em></td></tr>';
    h += '<table class="sub"><thead><tr><th class="n">Section</th><th>Status</th><th>Complaint</th><th>Code</th><th>Reason</th><th>Comment</th><th>Completed</th><th>Billable</th><th>Invoice</th><th>Last changed by</th></tr></thead><tbody>';
    r.secList.forEach(function (s) {
      h += '<tr><td class="n">' + s.n + '</td><td>' + esc(s.status) + '</td><td>' + esc(s.complaint) + '</td><td>' + esc(s.code) + '</td><td>' + esc(s.reason) + '</td><td style="white-space:pre-wrap; min-width:220px">' + esc(s.comment) + '</td><td>' + esc(s.done) + '</td><td>' + esc(s.billable) + '</td><td>' + esc(s.invno) + '</td><td>' + esc(s.by) + '</td></tr>';
    });
    return h + '</tbody></table></td></tr>';
  }
  function isEmpty(r) { return !r.sections; }
  function filtered() {
    var st = msVals($('fStatus')), sc = msVals($('fSec')), ty = $('fType').value, ut = $('fUType').value, sh = $('fShop').value, d = parseInt($('fDays').value, 10) || 0, em = $('fEmpty').value, q = $('fQ').value.trim().toLowerCase();
    return ALL.filter(function (r) {
      if (st.length && st.indexOf(r.status) < 0) return false;
      if (sc.length && !hasSec(r, sc)) return false;
      if (sh && r.shop !== sh) return false;
      if (ty && r.rotype !== ty) return false;
      if (ut && r.utype !== ut) return false;
      if (d && (r.days == null || r.days < d)) return false;
      if (em === 'only' && !isEmpty(r)) return false;
      if (em === 'hide' && isEmpty(r)) return false;
      if (q && (r.wo + ' ' + r.unit + ' ' + r.createdBy + ' ' + r.modBy + ' ' + r.shop + ' ' + r.vendor).toLowerCase().indexOf(q) < 0) return false;
      return true;
    });
  }
  function render() {
    view = filtered();
    var k = sortKey, dir = sortDir;
    view.sort(function (a, b) {
      var x = a[k], y = b[k];
      if (x == null || x === '') return 1; if (y == null || y === '') return -1;
      var c = typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true});
      return c * dir;
    });
    var units = {}, oldest = 0, sum = 0, n = 0, by = {}, bys = {}, nsec = 0;
    view.forEach(function (r) { units[r.unit] = 1; if (r.days != null) { oldest = Math.max(oldest, r.days); sum += r.days; n++; } by[r.status || '(none)'] = (by[r.status || '(none)'] || 0) + 1;
      r.secList.forEach(function (s) { var k2 = s.status || '(none)'; bys[k2] = (bys[k2] || 0) + 1; nsec++; }); });
    var h = '<div class="stat"><span class="k">Work orders</span><span class="v">' + view.length + '</span></div>' +
            '<div class="stat"><span class="k">Units</span><span class="v">' + Object.keys(units).length + '</span></div>' +
            '<div class="stat"><span class="k">Oldest (days)</span><span class="v' + (oldest > 90 ? ' flag' : '') + '">' + oldest + '</span></div>' +
            '<div class="stat"><span class="k">Average age (days)</span><span class="v">' + (n ? Math.round(sum / n) : 0) + '</span></div>';
    Object.keys(by).sort().forEach(function (s) { h += '<div class="stat"><span class="k">Order: ' + esc(s) + '</span><span class="v">' + by[s] + '</span></div>'; });
    h += '<div class="stat"><span class="k">Sections</span><span class="v">' + nsec + '</span></div>';
    Object.keys(bys).sort().forEach(function (s) { h += '<div class="stat"><span class="k">Section: ' + esc(s) + '</span><span class="v">' + bys[s] + '</span></div>'; });
    $('stats').innerHTML = h;
    $('tbl').tBodies[0].innerHTML = GROUPS.length ? groupHtml(view, 0, '') : view.map(rowHtml).join('');
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) {
      th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0);
    });
  }
  $('tbl').tBodies[0].addEventListener('click', function (e) {
    var gr = e.target.closest('tr.grp');
    if (gr) { COLL[gr.dataset.p] = !COLL[gr.dataset.p]; render(); return; }
    var tr = e.target.closest('tr.wo'); if (!tr) return;
    var w = tr.dataset.wo; if (OPEN[w]) delete OPEN[w]; else OPEN[w] = 1;
    render();
  });
  var LBL = {vendor: 'By Vendor', unit: 'By Unit', month: 'By Opened (Month)'};
  function paintGroups() {
    document.querySelectorAll('#grpSeg button').forEach(function (x) {
      var g = x.dataset.g, n = GROUPS.indexOf(g);
      x.classList.toggle('active', g === '' ? !GROUPS.length : n >= 0);
      if (g) x.textContent = LBL[g] + (n >= 0 && GROUPS.length > 1 ? ' ' + (n + 1) : '');
    });
    $('foldBtns').style.display = GROUPS.length ? 'inline-flex' : 'none';
  }
  $('grpSeg').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-g]'); if (!b) return;
    var g = b.dataset.g, i = GROUPS.indexOf(g);
    if (g === '') GROUPS = []; else if (i >= 0) GROUPS.splice(i, 1); else GROUPS.push(g);
    COLL = {}; paintGroups(); render();
  });
  $('expandAllBtn').addEventListener('click', function () { COLL = {}; render(); });
  $('collapseAllBtn').addEventListener('click', function () {
    COLL = {}; document.querySelectorAll('tr.grp').forEach(function (r) { COLL[r.dataset.p] = true; });
    // collapse every level that exists, not just the visible ones
    (function walk(list, lvl, path) { if (lvl >= GROUPS.length) return; var g = GROUPS[lvl], m = {};
      list.forEach(function (r) { (m[gkey(r, g)] = m[gkey(r, g)] || []).push(r); });
      Object.keys(m).forEach(function (k) { var p = path + '|' + g + ':' + k; COLL[p] = lvl === 0; if (lvl === 0) return; walk(m[k], lvl + 1, p); }); })(view, 0, '');
    render();
  });
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) {
    th.addEventListener('click', function () {
      if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; }
      render();
    });
  });
  ['fShop', 'fUType', 'fType', 'fEmpty', 'fDays'].forEach(function (id) { $(id).addEventListener('change', render); });
  $('fDays').addEventListener('input', render); $('fQ').addEventListener('input', render);
  $('csvBtn').addEventListener('click', function () {
    downloadCsv('open-work-orders.csv', ['Work order','Unit','Order status','Shop','RO type','Vendor','Unit type','Priority','Opened','Days open','Sections','Section status','Total','Completed','Completed by','Created by','Last modified','Modified by'],
      view.map(function (r) { return [r.wo, r.unit, r.status, r.shop, r.rotype, r.vendor, r.utype, r.priority, r.opened, r.days, r.sections, r.secStatus, r.total, r.completed, r.completedBy, r.createdBy, r.modified, r.modBy]; }));
  });
  render();
})();
</script>
</body>
</html>
