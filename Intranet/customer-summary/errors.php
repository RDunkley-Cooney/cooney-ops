<?php
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-summary');
require_page_access('cs-errors');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Error Reports</title>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --red:#c1443f; --green:#3f8f5f;
  }
  *{box-sizing:border-box;}
  body{margin:0; background:var(--paper); color:var(--ink); font-family:'Helvetica Neue',Arial,sans-serif;}
  /* Same topbar used across Import/Gate/Telematics Reports (includes/header.php) - a plain
     div (not a <header> element) so it doesn't pick up the report header{} rules below. */
  .topbar{
    background:#17212B; color:#fff; padding:10.5px 24px;
    display:flex; align-items:baseline; gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .topbar-home{ color:#fff; text-decoration:none; font-weight:600; letter-spacing:.01em; }
  .topbar .breadcrumb{ color:#C7D2DB; font-size:13px; }
  .topbar .breadcrumb a{ color:#C7D2DB; text-decoration:none; }
  .topbar .breadcrumb a:hover{ text-decoration:underline; }
  header{
    padding:18px 24px; background:var(--navy); color:#f2ede1;
    display:flex; align-items:center; gap:16px; flex-wrap:wrap; border-bottom:3px solid var(--amber);
  }
  header a{color:#c8cfdb; text-decoration:none; font-size:13px;}
  header a:hover{color:#fff;}
  header h1{margin:0; font-size:17px; font-weight:600; font-family:'Iowan Old Style','Georgia',serif;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:7px 14px; font-size:12px;
    cursor:pointer; letter-spacing:.02em; font-family:inherit; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  #dateSeg{margin-left:auto;}
  .anom-bar{display:flex; align-items:center; gap:14px; margin:0 0 12px; font-size:13px;} .anom-bar input{font:inherit; padding:3px 6px;} .anom-bar .hint{color:var(--muted); font-size:12px;}
  .wrap{max-width:1300px; margin:0 auto; padding:24px;}
  .summary{display:flex; gap:14px; margin-bottom:20px; flex-wrap:wrap;}
  .summary .stat{
    background:#fff; border:1px solid var(--line); border-radius:10px; padding:14px 20px; min-width:160px;
  }
  .summary .stat .n{font-size:24px; font-weight:700; color:var(--red); font-family:'Iowan Old Style','Georgia',serif;}
  .summary .stat .l{font-size:11.5px; color:var(--muted); margin-top:2px;}
  table{width:100%; border-collapse:collapse; background:#fff; font-size:13px;}
  th{
    text-align:left; padding:8px 10px; font-size:11px;
    text-transform:uppercase; letter-spacing:.03em; font-weight:700; color:var(--navy);
    border-bottom:2px solid var(--line);
  }
  td{padding:7px 10px; border-bottom:1px solid #f0eee6; vertical-align:top;}
  th.num, td.num{text-align:right;}
  .flat-table{border:1px solid var(--line); border-radius:10px; overflow:clip;}
  .flat-table th{background:var(--navy); color:#e8e4d8; border-bottom:none;}
  .flat-table tr:hover td{background:#faf8f2;}
  td.err{color:var(--red); font-weight:600;}
  .company-group{margin-bottom:22px; border:1px solid var(--line); border-radius:10px; overflow:clip; background:#fff;}
  .company-header{
    display:flex; align-items:baseline; justify-content:space-between; padding:10px 14px;
    background:#f0ede3; border-bottom:1px solid var(--line);
  }
  .company-header .name{font-weight:700; font-size:14px; color:var(--navy);}
  .company-header .count{font-style:italic; font-size:12px; color:var(--muted);}
  .company-group table{border-radius:0;}
  .company-group th{padding:8px 10px 6px;}
  .empty-state{
    text-align:center; padding:60px 20px; color:var(--muted); background:#fff;
    border:1px solid var(--line); border-radius:10px;
  }
  .empty-state .big{font-size:32px; margin-bottom:10px;}
  .loading{text-align:center; padding:60px; color:var(--muted); font-size:13px;}
  td.anomaly-cell{cursor:pointer; position:relative;}
  td.anomaly-cell:hover{outline:2px solid var(--amber2); outline-offset:-2px;}
  .modal-overlay{
    display:none; position:fixed; inset:0; background:rgba(18,35,61,.55); z-index:1000;
    align-items:center; justify-content:center; padding:20px;
  }
  .modal-overlay.open{display:flex;}
  .modal-box{
    background:#fff; border-radius:10px; max-width:720px; width:100%; max-height:85vh;
    overflow:auto; box-shadow:0 10px 40px rgba(0,0,0,.3);
  }
  .modal-header{
    display:flex; align-items:baseline; justify-content:space-between; gap:12px;
    padding:16px 20px; background:var(--navy); color:#f2ede1; border-bottom:3px solid var(--amber);
    position:sticky; top:0;
  }
  .modal-header h2{margin:0; font-size:15px; font-weight:600; font-family:'Iowan Old Style','Georgia',serif;}
  .modal-header .sub{font-size:11.5px; color:#c8cfdb; margin-top:3px;}
  .modal-close{
    background:none; border:none; color:#e8e4d8; font-size:20px; line-height:1; cursor:pointer;
    padding:2px 6px; border-radius:4px;
  }
  .modal-close:hover{background:rgba(255,255,255,.15);}
  .modal-body{padding:16px 20px;}
  .modal-body table{font-size:12.5px;}
  .modal-body th{background:#f0ede3; border-bottom:2px solid var(--line);}
  .modal-body tr.current-order td{background:#fff59d; font-weight:700;}
  .modal-summary{font-size:12.5px; color:var(--muted); margin-bottom:12px; line-height:1.5;}
  .modal-summary b{color:var(--ink);}
  /* the top bar and the report selector stay put, and every table's column headings stick just under them (clip, not hidden, so sticky still works inside the rounded boxes) */
  .topbar{position:sticky; top:0; z-index:40;}
  header{position:sticky; top:var(--tbH,40px); z-index:39;}
  .company-group th, .flat-table th{position:sticky; top:var(--stH,96px); z-index:5; background:#f6f4ee;}
  .flat-table th{background:var(--navy);}
</style>
</head>
<body>
  <div class="topbar">
    <a class="topbar-home" href="../">Intranet</a>
    <nav class="breadcrumb"><a href="./">Customer Summary</a> &rsaquo; Error Reports</nav>
  </div>
  <header>
    <div class="seg" id="reportSeg">
      <button data-report="miles" class="active">Zero Miles</button>
      <button data-report="revenue">Zero Revenue</button>
      <button data-report="weight">Weight &lt; 5 MT</button>
      <button data-report="anomalies">Anomalies</button>
    </div>
    <div class="seg" id="dateSeg">
      <button data-range="yesterday" class="active">Yesterday</button>
      <button data-range="thisweek">This Week</button>
      <button data-range="thismonth">This Month</button>
      <button data-range="lastmonth">Last Month</button>
      <button data-range="thisyear">This Year</button>
    </div>
  </header>
  <div class="wrap">
    <div id="loading" class="loading">Loading&hellip;</div>
    <div id="content" style="display:none;">
      <div class="summary">
        <div class="stat"><div class="n" id="statCount">0</div><div class="l" id="statLabel">Orders with 0 miles</div></div>
      </div>
      <div id="tableContainer"></div>
    </div>
  </div>

  <div class="modal-overlay" id="anomalyModalOverlay">
    <div class="modal-box">
      <div class="modal-header">
        <div>
          <h2 id="anomalyModalTitle">Anomaly detail</h2>
          <div class="sub" id="anomalyModalSub"></div>
        </div>
        <button class="modal-close" id="anomalyModalClose" aria-label="Close">&times;</button>
      </div>
      <div class="modal-body" id="anomalyModalBody"></div>
    </div>
  </div>

<script>
function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function fmtMoney(n){ return '$' + (Number(n) || 0).toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2}); }
function fmtWeight(n){ return (Number(n) || 0).toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2}); }
function fmtNum(n){ return (Number(n) || 0).toLocaleString('en-US'); }
function fmtShortDate(dateStr){
  const d = new Date(dateStr + 'T00:00:00Z');
  if (isNaN(d.getTime())) return dateStr;
  return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
}

function getDateStrOffset(daysAgo){
  const d = new Date();
  d.setUTCDate(d.getUTCDate() - daysAgo);
  return d.toISOString().slice(0, 10);
}
function getThisWeekRange(){
  const today = new Date();
  const dayOfWeek = today.getUTCDay();
  const daysSinceMonday = (dayOfWeek + 6) % 7;
  const monday = new Date(today);
  monday.setUTCDate(today.getUTCDate() - daysSinceMonday);
  return { start: monday.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function getThisMonthRange(){
  const today = new Date();
  const firstOfMonth = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), 1));
  return { start: firstOfMonth.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function getLastMonthRange(){
  const today = new Date();
  const first = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth() - 1, 1));
  const last = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), 0));
  return { start: first.toISOString().slice(0, 10), end: last.toISOString().slice(0, 10) };
}
function getThisYearRange(){
  const today = new Date();
  const firstOfYear = new Date(Date.UTC(today.getUTCFullYear(), 0, 1));
  return { start: firstOfYear.toISOString().slice(0, 10), end: today.toISOString().slice(0, 10) };
}
function getRangeFor(preset){
  if (preset === 'yesterday') { const d = getDateStrOffset(1); return { start: d, end: d }; }
  if (preset === 'thisweek') return getThisWeekRange();
  if (preset === 'thismonth') return getThisMonthRange();
  if (preset === 'lastmonth') return getLastMonthRange();
  return getThisYearRange();
}

let allRows = [];
let currentPreset = 'yesterday';
let currentReport = 'miles';

// Sort order for the order rows within each Bill To group in the grouped reports
// (Revenue/Weight/Anomalies): Origin, then Destination, then Order number.
function compareByOriginDestOrder(a, b){
  const originA = (a.ShipperCity || '') + (a.ShipperProvince || '');
  const originB = (b.ShipperCity || '') + (b.ShipperProvince || '');
  if (originA !== originB) return originA.localeCompare(originB);
  const destA = (a.ConsigneeCity || '') + (a.ConsigneeProvince || '');
  const destB = (b.ConsigneeCity || '') + (b.ConsigneeProvince || '');
  if (destA !== destB) return destA.localeCompare(destB);
  return (Number(a.OrderNumber) || 0) - (Number(b.OrderNumber) || 0);
}

// ---- Anomaly detection (ported from customer-summary/daily.html's "Anomalies Only" toggle) ----
// For each (Customer, Origin) pair with 2+ orders in a trailing 60-day baseline, flags orders
// whose Miles or Revenue/MT deviates by more than anomalyPct (default 0 = any difference) from that pair's median for the metric.
// Grouping by origin as well as customer matters because miles naturally vary a lot depending on
// which origin is shipping to a given customer - comparing across origins would flag perfectly
// normal long-haul orders just because they differ from that customer's typical short-haul lane.
// The baseline is always the trailing 60 days from today, independent of whichever date range
// (Yesterday/This Week/etc.) is currently selected in the picker - a single day rarely gives a
// customer enough orders to compute a meaningful median against. Returns a Map of
// OrderNumber -> {miles, revPerMt, milesValue, milesMedian, revPerMtValue, revPerMtMedian}.
function median(values){
  const sorted = [...values].sort((a, b) => a - b);
  const n = sorted.length;
  const mid = Math.floor(n / 2);
  return n % 2 !== 0 ? sorted[mid] : (sorted[mid - 1] + sorted[mid]) / 2;
}
// anomalyPct is the allowed deviation in percent (0 = exact: any difference at the precision shown, miles to 0.1 and Rev/T to the cent).
let anomalyPct = 0;
try { const v = parseFloat(localStorage.getItem('csAnomalyPct')); if (isFinite(v) && v >= 0) anomalyPct = v; } catch (e) {}
function computeOrderAnomalies(rows){
  const byOrder = new Map();
  rows.forEach(r => {
    if (!byOrder.has(r.OrderNumber)) byOrder.set(r.OrderNumber, []);
    byOrder.get(r.OrderNumber).push(r);
  });
  const byCustomerOrigin = new Map(); // "ConsigneeID|ShipperID" -> [{orderNumber, miles, revPerMt}]
  byOrder.forEach((orderRows, orderNumber) => {
    const r0 = orderRows[0];
    const miles = orderRows.reduce((sum, r) => sum + r.Miles, 0);
    const revenue = orderRows.reduce((sum, r) => sum + r.Revenue, 0);
    const weight = orderRows.reduce((sum, r) => sum + r.Weight, 0);
    const key = r0.ConsigneeID + '|' + r0.ShipperID;
    if (!byCustomerOrigin.has(key)) byCustomerOrigin.set(key, []);
    byCustomerOrigin.get(key).push({
      orderNumber, miles,
      revPerMt: revenue / Math.max(weight, 35),
    });
  });
  const flagged = new Map();
  byCustomerOrigin.forEach(orders => {
    if (orders.length < 2) return; // no baseline to compare against
    const milesMedian = median(orders.map(o => o.miles));
    const revMedian = median(orders.map(o => o.revPerMt));
    orders.forEach(o => {
      const differs = (v, m, dp) => { const f = Math.pow(10, dp), a = Math.round(v * f) / f, b = Math.round(m * f) / f;
        return b > 0 && Math.abs(a - b) > (anomalyPct / 100) * b + 1e-9; };
      const milesFlag = differs(o.miles, milesMedian, 1);
      const revFlag = differs(o.revPerMt, revMedian, 2);
      if (milesFlag || revFlag) {
        flagged.set(o.orderNumber, {
          miles: milesFlag, revPerMt: revFlag,
          milesValue: o.miles, milesMedian,
          revPerMtValue: o.revPerMt, revPerMtMedian: revMedian,
          // The full customer/origin baseline population (every order that went into computing
          // the medians above, this one included), so the popout can show exactly what was
          // compared against rather than just the two numbers.
          baseline: orders,
        });
      }
    });
  });
  return flagged;
}
let baselineRows = [];
let orderAnomalies = new Map(); // computed once per load() from the full trailing-60-day baseline

async function load(){
  document.getElementById('loading').style.display = 'block';
  document.getElementById('content').style.display = 'none';
  try {
    const res = await fetch('api/rows.php');
    if (!res.ok) throw new Error('Could not load data from the server.');
    const rawRows = await res.json();
    allRows = rawRows.map(r => ({
      OrderNumber: r['Order Number'],
      BillTo: r['Bill To'],
      ShipperID: r['Shipper ID'],
      ShipperCity: r['Shipper City'],
      ShipperProvince: r['Shipper Province'] || '',
      ConsigneeID: r['Consignee ID'],
      ConsigneeCity: r['Consignee City'],
      ConsigneeProvince: r['Consignee Province'] || '',
      Miles: Number(r['Billed Miles']) || 0,
      Weight: Number(r['Total Weight']) || 0,
      Currency: r['Currency'] || 'CA$',
      Revenue: Number(r['Line Haul Revenue']) || 0,
      Fuel: Number(r['Fuel Surcharge']) || 0,
      DateStr: new Date(r['Delivery Date Only']).toISOString().slice(0, 10),
    }));
    // 60 days, or back to the 1st of last month when that is a day further (e.g. on Jan 31), so Last Month is always complete
    const baselineCutoff = [getDateStrOffset(60), getLastMonthRange().start].sort()[0];
    baselineRows = allRows.filter(r => r.DateStr >= baselineCutoff);
    orderAnomalies = computeOrderAnomalies(baselineRows);
    render();
  } catch (err) {
    document.getElementById('tableContainer').innerHTML = '<div class="empty-state">Could not load data: ' + esc(err.message) + '</div>';
  } finally {
    document.getElementById('loading').style.display = 'none';
    document.getElementById('content').style.display = 'block';
  }
}

function render(){
  if (currentReport === 'miles') renderZeroMiles();
  else if (currentReport === 'revenue') renderGroupedReport(r => r.Revenue === 0, 'Orders with $0 revenue', 'No zero-revenue orders in this period.', 'revenue');
  else if (currentReport === 'weight') renderGroupedReport(r => r.Weight < 5, 'Orders with weight under 5 MT', 'No under-5-MT orders in this period.', 'weight');
  else renderAnomalies();
}

function renderAnomalies(){
  const range = getRangeFor(currentPreset);
  const list = allRows.filter(r => orderAnomalies.has(r.OrderNumber) && r.DateStr >= range.start && r.DateStr <= range.end);

  document.getElementById('statCount').textContent = list.length.toLocaleString();
  document.getElementById('statLabel').textContent = 'Orders flagged vs. customer/origin baseline';

  const container = document.getElementById('tableContainer');
  const bar = `<div class="anom-bar"><label>Flag when Miles or Rev/T differ from the median by more than
      <input type="number" id="anomPct" min="0" step="0.1" value="${anomalyPct}" style="width:70px"> %</label>
      <span class="hint">${anomalyPct === 0 ? 'Exact: any difference counts (miles to 0.1, Rev/T to the cent).' : 'Differences up to ' + anomalyPct + '% are ignored.'}</span></div>`;
  if (!list.length) {
    container.innerHTML = bar + '<div class="empty-state"><div class="big">&#10003;</div>No anomalies flagged in this period.</div>';
    return;
  }

  const byCompany = new Map();
  list.forEach(r => {
    const key = r.BillTo || '(No Bill To)';
    if (!byCompany.has(key)) byCompany.set(key, []);
    byCompany.get(key).push(r);
  });
  const companies = [...byCompany.keys()].sort((a, b) => a.localeCompare(b));

  let html = bar;
  companies.forEach(company => {
    const orders = byCompany.get(company).sort(compareByOriginDestOrder);
    html += `<div class="company-group">
      <div class="company-header"><span class="name">${esc(company)}</span><span class="count">Order Count - ${orders.length}</span></div>
      <table><thead><tr>
        <th>Order</th><th>Origin</th><th>Destination</th><th>Date</th>
        <th class="num">Miles</th><th class="num">Weight</th><th>Cur</th>
        <th class="num">Line Haul</th><th class="num">Rev / T</th><th>Issue</th>
      </tr></thead><tbody>`;
    orders.forEach(r => {
      const anomaly = orderAnomalies.get(r.OrderNumber);
      const revPerTonne = r.Revenue / Math.max(r.Weight, 35);
      const issues = [];
      let milesCell = `<td class="num">${fmtNum(r.Miles)}</td>`;
      let revCell = `<td class="num">${fmtMoney(revPerTonne)}</td>`;
      if (anomaly && anomaly.miles) {
        milesCell = `<td class="num anomaly-cell" style="background:#fff59d;" data-order="${esc(r.OrderNumber)}" data-metric="miles">${fmtNum(r.Miles)}</td>`;
        issues.push('Miles');
      }
      if (anomaly && anomaly.revPerMt) {
        revCell = `<td class="num anomaly-cell" style="background:#fff59d;" data-order="${esc(r.OrderNumber)}" data-metric="revPerMt">${fmtMoney(revPerTonne)}</td>`;
        issues.push('Rev/T');
      }
      html += `<tr>
        <td>${esc(r.OrderNumber)}</td>
        <td>${esc(r.ShipperCity)}${r.ShipperProvince ? ', ' + esc(r.ShipperProvince) : ''}</td>
        <td>${esc(r.ConsigneeCity)}${r.ConsigneeProvince ? ', ' + esc(r.ConsigneeProvince) : ''} (${esc(r.ConsigneeID)})</td>
        <td>${fmtShortDate(r.DateStr)}</td>
        ${milesCell}
        <td class="num">${fmtWeight(r.Weight)}</td>
        <td>${esc(r.Currency)}</td>
        <td class="num">${fmtMoney(r.Revenue)}</td>
        ${revCell}
        <td class="err">${esc(issues.join(', '))}</td>
      </tr>`;
    });
    html += '</tbody></table></div>';
  });
  container.innerHTML = html;
}

// Looks up the display info (date/origin/destination) for one order, for the anomaly modal's
// baseline table. Aggregates across line-item rows the same way computeOrderAnomalies does,
// since an order can have more than one row in allRows.
// orderAnomalies keys and allRows.OrderNumber values come from parsed JSON, so they may be numbers,
// while data-order (an HTML attribute) is always a string -- compare with String() everywhere here
// to avoid the same strict-equality mismatch fixed earlier on the Year picker.
function findAnomaly(orderNumber){
  for (const [k, v] of orderAnomalies) if (String(k) === String(orderNumber)) return v;
  return null;
}
function getOrderSummary(orderNumber){
  const rows = allRows.filter(r => String(r.OrderNumber) === String(orderNumber));
  if (!rows.length) return null;
  const r0 = rows[0];
  return {
    orderNumber,
    dateStr: r0.DateStr,
    destCity: r0.ConsigneeCity, destProvince: r0.ConsigneeProvince,
  };
}

// Click-to-open popout for a flagged Miles/Rev-per-tonne cell in the Anomalies tab, replacing the
// old hover tooltip. Shows the full customer/origin baseline population (all orders in the trailing
// 60-day window for that customer+origin) that the flagged order's median was computed from, with
// the current order and the flagged metric highlighted.
function openAnomalyModal(orderNumber, metric){
  const anomaly = findAnomaly(orderNumber);
  if (!anomaly || !anomaly.baseline) return;
  const isMiles = metric === 'miles';
  const value = isMiles ? anomaly.milesValue : anomaly.revPerMtValue;
  const medianVal = isMiles ? anomaly.milesMedian : anomaly.revPerMtMedian;
  const pct = medianVal > 0 ? Math.round((value - medianVal) / medianVal * 10000) / 100 : 0;
  const fmt = isMiles ? fmtNum : fmtMoney;
  const metricLabel = isMiles ? 'Miles' : 'Revenue / Tonne';

  const orderRow = allRows.find(r => String(r.OrderNumber) === String(orderNumber));
  const custLabel = orderRow ? `${esc(orderRow.BillTo || 'Unknown customer')} from ${esc(orderRow.ShipperCity)}${orderRow.ShipperProvince ? ', ' + esc(orderRow.ShipperProvince) : ''}` : '';

  document.getElementById('anomalyModalTitle').textContent = `Order ${orderNumber} — ${metricLabel} anomaly`;
  document.getElementById('anomalyModalSub').innerHTML = custLabel;

  const baseline = [...anomaly.baseline].sort((a, b) => (Number(a.orderNumber) || 0) - (Number(b.orderNumber) || 0));

  let rowsHtml = '';
  baseline.forEach(b => {
    const summary = getOrderSummary(b.orderNumber);
    const isCurrent = String(b.orderNumber) === String(orderNumber);
    const metricVal = isMiles ? b.miles : b.revPerMt;
    rowsHtml += `<tr${isCurrent ? ' class="current-order"' : ''}>
      <td>${esc(b.orderNumber)}${isCurrent ? ' (this order)' : ''}</td>
      <td>${summary ? fmtShortDate(summary.dateStr) : ''}</td>
      <td>${summary ? esc(summary.destCity) + (summary.destProvince ? ', ' + esc(summary.destProvince) : '') : ''}</td>
      <td class="num">${fmt(metricVal)}</td>
    </tr>`;
  });

  document.getElementById('anomalyModalBody').innerHTML = `
    <div class="modal-summary">
      This order's <b>${esc(metricLabel)}</b> is <b>${fmt(value)}</b>, vs. a median of <b>${fmt(medianVal)}</b>
      across ${baseline.length} order${baseline.length === 1 ? '' : 's'} for this customer/origin over the
      trailing 60 days — a deviation of <b>${pct > 0 ? '+' : ''}${pct}%</b> (${anomalyPct === 0 ? 'orders are flagged on any difference' : 'orders are flagged past &plusmn;' + anomalyPct + '%'}).
    </div>
    <table><thead><tr>
      <th>Order</th><th>Date</th><th>Destination</th><th class="num">${esc(metricLabel)}</th>
    </tr></thead><tbody>${rowsHtml}</tbody></table>`;

  document.getElementById('anomalyModalOverlay').classList.add('open');
}
function closeAnomalyModal(){
  document.getElementById('anomalyModalOverlay').classList.remove('open');
}
document.getElementById('anomalyModalClose').addEventListener('click', closeAnomalyModal);
document.getElementById('anomalyModalOverlay').addEventListener('click', e => {
  if (e.target.id === 'anomalyModalOverlay') closeAnomalyModal();
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape') closeAnomalyModal();
});
document.getElementById('tableContainer').addEventListener('click', e => {
  const cell = e.target.closest('.anomaly-cell');
  if (!cell) return;
  openAnomalyModal(cell.dataset.order, cell.dataset.metric);
});

function renderZeroMiles(){
  const range = getRangeFor(currentPreset);
  const list = allRows
    .filter(r => r.Miles === 0 && r.DateStr >= range.start && r.DateStr <= range.end)
    .sort((a, b) => (Number(a.OrderNumber) || 0) - (Number(b.OrderNumber) || 0));

  document.getElementById('statCount').textContent = list.length.toLocaleString();
  document.getElementById('statLabel').textContent = 'Orders with 0 miles';

  const container = document.getElementById('tableContainer');
  if (!list.length) {
    container.innerHTML = '<div class="empty-state"><div class="big">&#10003;</div>No zero-mile orders in this period.</div>';
    return;
  }
  let html = '<div class="flat-table"><table><thead><tr><th>Order</th><th>Company</th><th>Shipper ID</th><th>City</th><th>Consignee ID</th><th>City</th><th class="num">Miles</th></tr></thead><tbody>';
  list.forEach(r => {
    html += `<tr>
      <td>${esc(r.OrderNumber)}</td>
      <td>${esc(r.BillTo)}</td>
      <td>${esc(r.ShipperID)}</td>
      <td>${esc(r.ShipperCity)}</td>
      <td>${esc(r.ConsigneeID)}</td>
      <td>${esc(r.ConsigneeCity)}</td>
      <td class="num err">${fmtNum(r.Miles)}</td>
    </tr>`;
  });
  html += '</tbody></table></div>';
  container.innerHTML = html;
}

function renderGroupedReport(filterFn, statLabel, emptyMessage, errorField){
  const range = getRangeFor(currentPreset);
  const list = allRows.filter(r => filterFn(r) && r.DateStr >= range.start && r.DateStr <= range.end);

  document.getElementById('statCount').textContent = list.length.toLocaleString();
  document.getElementById('statLabel').textContent = statLabel;

  const container = document.getElementById('tableContainer');
  if (!list.length) {
    container.innerHTML = '<div class="empty-state"><div class="big">&#10003;</div>' + esc(emptyMessage) + '</div>';
    return;
  }

  const byCompany = new Map();
  list.forEach(r => {
    const key = r.BillTo || '(No Bill To)';
    if (!byCompany.has(key)) byCompany.set(key, []);
    byCompany.get(key).push(r);
  });
  const companies = [...byCompany.keys()].sort((a, b) => a.localeCompare(b));

  let html = '';
  companies.forEach(company => {
    const orders = byCompany.get(company).sort(compareByOriginDestOrder);
    html += `<div class="company-group">
      <div class="company-header"><span class="name">${esc(company)}</span><span class="count">Order Count - ${orders.length}</span></div>
      <table><thead><tr>
        <th>Order</th><th>Origin</th><th>Destination</th><th>Date</th>
        <th class="num">Miles</th><th class="num">Weight</th><th>Cur</th>
        <th class="num">Line Haul</th><th class="num">Fuel</th><th class="num">%</th>
        <th class="num">Total</th><th class="num">Rev / T</th><th class="num">Rev / M</th>
      </tr></thead><tbody>`;
    orders.forEach(r => {
      const total = r.Revenue + r.Fuel;
      const revPerTonne = r.Revenue / Math.max(r.Weight, 35);
      const revPerMile = r.Miles > 0 ? r.Revenue / r.Miles : 0;
      const pct = r.Revenue > 0 ? Math.round((r.Fuel / r.Revenue) * 100).toLocaleString('en-US') + '%' : '#Error';
      const revErr = errorField === 'revenue' ? ' err' : '';
      const weightErr = errorField === 'weight' ? ' err' : '';
      html += `<tr>
        <td>${esc(r.OrderNumber)}</td>
        <td>${esc(r.ShipperCity)}${r.ShipperProvince ? ', ' + esc(r.ShipperProvince) : ''}</td>
        <td>${esc(r.ConsigneeCity)}${r.ConsigneeProvince ? ', ' + esc(r.ConsigneeProvince) : ''} (${esc(r.ConsigneeID)})</td>
        <td>${fmtShortDate(r.DateStr)}</td>
        <td class="num">${fmtNum(r.Miles)}</td>
        <td class="num${weightErr}">${fmtWeight(r.Weight)}</td>
        <td>${esc(r.Currency)}</td>
        <td class="num${revErr}">${fmtMoney(r.Revenue)}</td>
        <td class="num">${fmtMoney(r.Fuel)}</td>
        <td class="num${pct === '#Error' ? ' err' : ''}">${pct}</td>
        <td class="num${revErr}">${fmtMoney(total)}</td>
        <td class="num${revErr}">${fmtMoney(revPerTonne)}</td>
        <td class="num${revErr}">${fmtMoney(revPerMile)}</td>
      </tr>`;
    });
    html += '</tbody></table></div>';
  });
  container.innerHTML = html;
}

document.getElementById('dateSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.range) return;
  currentPreset = e.target.dataset.range;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  render();
});
document.getElementById('reportSeg').addEventListener('click', e => {
  if (e.target.tagName !== 'BUTTON' || !e.target.dataset.report) return;
  currentReport = e.target.dataset.report;
  [...e.currentTarget.children].forEach(b => b.classList.remove('active'));
  e.target.classList.add('active');
  render();
});

document.getElementById('tableContainer').addEventListener('change', e => {
  if (e.target.id !== 'anomPct') return;
  const v = parseFloat(e.target.value);
  anomalyPct = isFinite(v) && v >= 0 ? v : 0;
  try { localStorage.setItem('csAnomalyPct', String(anomalyPct)); } catch (err) {}
  orderAnomalies = computeOrderAnomalies(baselineRows);
  render();
});

load();
</script>
<script>
(function () {   // measure the sticky bars so the column headings sit right beneath them
  function m() {
    var t = document.querySelector('.topbar'), h = document.querySelector('body > header'); if (!t || !h) return;
    var th = t.getBoundingClientRect().height, hh = h.getBoundingClientRect().height;
    document.documentElement.style.setProperty('--tbH', th + 'px'); document.documentElement.style.setProperty('--stH', (th + hh) + 'px');
  }
  m(); window.addEventListener('resize', m); window.addEventListener('load', m); setTimeout(m, 400);
})();
</script>
</body>
</html>
