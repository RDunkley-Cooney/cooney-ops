<?php
// Notes for the On-Time Delivery report, opened in its own window from the Notes button (index.php). Static text; same access as the report.
require __DIR__ . '/../../includes/functions.php';
require_page_access('utilization-driver');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>On-Time Delivery: Notes</title>
<style>
  :root { --navy:#14233f; --amber:#e8923a; --ink:#27344d; --muted:#667389; --line:#dfe4ec; --bg:#f4f6fa; --card:#fff; --h:#14233f; }
  @media (prefers-color-scheme: dark) { :root { --ink:#dbe2ee; --muted:#9aa8bf; --line:#2c3f61; --bg:#0e1a2e; --card:#14233f; --h:#f2ede1; } }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--ink); font:14px/1.6 'Helvetica Neue',Arial,sans-serif; }
  header { background:var(--navy); color:#f2ede1; padding:16px 28px; border-bottom:3px solid var(--amber); position:sticky; top:0; z-index:5; }
  header h1 { margin:0; font-size:19px; font-weight:600; }
  header p { margin:2px 0 0; color:#b9c5db; font-size:12.5px; }
  main { max-width:900px; margin:0 auto; padding:20px 20px 60px; display:grid; gap:16px; }
  nav { display:flex; flex-wrap:wrap; gap:6px 16px; font-size:12.5px; }
  nav a { color:#c2701c; text-decoration:none; font-weight:600; } nav a:hover { text-decoration:underline; }
  section { background:var(--card); border:1px solid var(--line); border-radius:8px; padding:16px 20px; scroll-margin-top:84px; }
  h2 { margin:0 0 8px; font-size:15px; color:var(--h); }
  h2 i { display:inline-block; width:4px; height:14px; background:var(--amber); margin-right:8px; border-radius:2px; vertical-align:-2px; }
  p { margin:6px 0; } ul { margin:6px 0 6px 18px; padding:0; } li { margin:3px 0; }
  dl { margin:6px 0; display:grid; grid-template-columns:minmax(150px,220px) 1fr; gap:8px 16px; }
  dt { font-weight:600; } dd { margin:0; }
  .tag { font-size:11px; background:rgba(232,146,58,.16); color:#a9631a; border-radius:10px; padding:1px 8px; font-weight:600; white-space:nowrap; margin-left:6px; }
  @media (prefers-color-scheme: dark) { .tag { color:#f0b676; } }
  .note { border-left:3px solid var(--amber); padding:4px 12px; margin:10px 0 2px; color:var(--muted); }
  @media (max-width:640px) { dl { grid-template-columns:1fr; gap:0; } dt { margin-top:8px; } }
  @media print { header { position:static; } body { background:#fff; } }
</style></head><body>
<header><h1>On-Time Delivery: how this report is calculated</h1><p>Notes for the Driver / Truck Utilization report</p></header>
<main>
<nav><a href="#basics">Basics</a><a href="#ontime">On time and late</a><a href="#rank">Rank</a><a href="#site">Time on site</a><a href="#gps">GPS detail</a><a href="#match">GPS matching</a><a href="#check">GPS check</a><a href="#rename">Renaming columns</a></nav>

<section id="basics"><h2><i></i>Basics</h2>
<ul>
<li>Orders are credited to the delivery driver and tractor, by <b>delivery date</b>. A redelivery counts as its own delivery.</li>
<li><b>Home Terminal</b> is the driver's terminal from the drivers list (IT / Drivers). Drivers that are not on that list use the driver scorecard instead (most recent terminal in the last 18 months).</li>
<li><b>Miles</b> are billed (order) miles.</li>
<li><b>Customer ID</b> and <b>City</b> are the receiving customer (consignee) and its city.</li>
</ul></section>

<section id="ontime"><h2><i></i>On time, early and late</h2>
<p>Percentages count completed delivery stops <b>that had an appointment</b>.</p>
<dl>
<dt>On Time or Early %</dt><dd>The share that arrived by the latest appointment time (early plus within window).</dd>
<dt>Early</dt><dd>Arrived more than 15 minutes before the appointment window opened.</dd>
<dt>Within window</dt><dd>Arrived inside the window, or up to 15 minutes before it opens.</dd>
<dt>Late 1-15, 16-30, 31-60, over 60</dt><dd>Minutes after the latest appointment time, each as a % of deliveries with an appointment.</dd>
<dt>Late %</dt><dd>The share that were late. The <b>Late %</b> button beside Columns chooses which late buckets are counted (all four by default).</dd>
<dt>Min Early / Min Late</dt><dd>Minutes the truck arrived before the window opened, and minutes after the latest appointment time (blank if it was not late).</dd>
<dt>Avg Min Early / Late</dt><dd>The average over deliveries that arrived before the window, and over late deliveries.</dd>
</dl></section>

<section id="rank"><h2><i></i>Rank</h2>
<ul>
<li>In the By Driver view, drivers are ordered by the metric chosen in <b>Rank by</b>. Ties share a rank.</li>
<li>Drivers with fewer deliveries with an appointment than <b>min deliveries</b> (10 by default) are not ranked and show a dash. Lowering the minimum ranks more drivers, but with very few deliveries one good or bad week decides the ranking.</li>
</ul></section>

<section id="site"><h2><i></i>Time on site</h2>
<p><b>Minutes on site</b> is arrival to departure at the delivery, as entered on the order. The GPS version is under GPS detail.</p></section>

<section id="gps"><h2><i></i>GPS detail<span class="tag">when GPS pairing has been run for the date range</span></h2>
<p>The truck's GPS is matched to each delivery, and these columns are measured from it:</p>
<dl>
<dt>GPS Min On Site</dt><dd>Time inside the matched stop, geofence or position area.</dd>
<dt>Yard Min Before / After</dt><dd>How long the truck was there before the entered arrival, and after the entered departure.</dd>
<dt>Wait Min Before Window</dt><dd>Time between arriving and the appointment window opening.</dd>
<dt>Stop Before Arrival</dt><dd>The longest stop (15 minutes or more) in the three hours before arriving, which is usually where the truck waited.</dd>
<dt>Left Pickup, Transit, Drive, En-Route Stop</dt><dd>The trip from the pickup departure to the GPS arrival. Transit is the total, drive is moving time, and en-route stops are the stops in between.</dd>
<dt>Late Cause</dt><dd><b>Left pickup too late</b> (driving alone would not have made the appointment) &middot; <b>Stops en route</b> (driving plus stops did not) &middot; <b>GPS on time (entered late)</b> (the entered arrival was late but the GPS shows it arrived in time) &middot; <b>Other / unexplained</b> &middot; <b>No GPS / pickup data</b>.</dd>
</dl>
<p class="note">Click an order to see its GPS detail: the entered arrival and departure (red) beside the GPS ones (green), the appointment window, and every stop and drive in between.</p></section>

<section id="match"><h2><i></i>How a delivery is matched to the GPS</h2>
<p>Set per customer on the <b>GPS Location Cross-Reference</b> page. The first of these that finds the truck is used:</p>
<ol style="margin:6px 0 6px 20px; padding:0;">
<li><b>GPS geofence name</b>: pings whose place name equals the name saved for the customer. It has to be spelled exactly as the GPS shows it.</li>
<li><b>Position</b>: pings within the match radius (250 m by default) of the customer's position. That is your override if one is set, otherwise the position TMW sends with the order. Used when there is no name, or the name matches nothing.</li>
<li><b>Stop</b>: the GPS stop that overlaps the entered arrival and departure times.</li>
</ol>
<p>The customer's <b>Show as</b> name replaces the GPS place text at that site in the order popout. It does not affect matching.</p></section>

<section id="check"><h2><i></i>GPS check</h2>
<ul>
<li>A delivery is flagged <b>Mismatch</b> when the GPS arrival or departure differs from the entered one by more than the minutes set in <b>GPS mismatch over</b> (5 by default).</li>
<li>The <b>Arrival / Departure vs Entered</b> columns show GPS minus entered. Negative means the GPS says earlier.</li>
<li><b>Mismatches only</b> limits the report to the flagged deliveries.</li>
</ul></section>

<section id="rename"><h2><i></i>Renaming columns</h2>
<p>Click the pencil beside a column heading to rename it. The names are saved for you only, and <b>Reset column names</b> brings the originals back.</p></section>
</main></body></html>
