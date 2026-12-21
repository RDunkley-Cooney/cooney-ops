<?php
/**
 * Wash Payables -- truck and trailer washes, set up like IT Payables. Tabs:
 *   Invoices      dbo.vWashInvoiceCheck, "No cost" first so the backlog shows; click an invoice for its units and the cost form
 *   Vendors       dbo.WashVendor with an edit drawer, Add, and Merge into...
 *   Unit history  one truck or trailer: every wash with its share of the invoice cost, and a count/cost per month or year
 *   Cost analysis cost per wash by vendor / type / asset / terminal: price trend by year, fair-price comparison across vendors, per-asset change
 * Reads use report_ro; saves go through api.php (stored procedures, pto_upload login). The wash log itself is uploaded on /asset-washes/.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('payables-washes');
require __DIR__ . '/_lib.php';

$tab = in_array($_GET['tab'] ?? '', ['inv', 'ven', 'rat', 'unit', 'ana', 'imp'], true) ? $_GET['tab'] : 'inv';
$at = ($_GET['at'] ?? '') === 'Trailer' ? 'Trailer' : 'Truck';
$unitQ = substr(trim((string)($_GET['unit'] ?? '')), 0, 10);
$ana = []; $vcity = []; $hasBunk = false; $hasStyle = false; $rates = []; $ratesMissing = false; $hasTo = false; $loadError = null; $inv = []; $vendors = []; $vendorOpts = []; $lines = []; $units = [];
try {
    $pdo = get_pdo();
    if ($tab === 'inv') {
        foreach ($pdo->query(wash_inv_sql())->fetchAll() as $r) $inv[] = wash_inv_row($r);
        $vendorOpts = array_values(array_unique(array_column($inv, 'v'))); sort($vendorOpts);
        try { $vendors = $pdo->query("SELECT VendorID, VendorName FROM dbo.WashVendor ORDER BY VendorName")->fetchAll(); } catch (Throwable $e) { $vendors = []; }
        $um = [];   // the units on each invoice, for grouping by unit
        foreach ($pdo->query("SELECT [Vendor] AS v, [Invoice Number] AS n, LTRIM(RTRIM(Unit)) AS u FROM dbo.vWashLineCost")->fetchAll() as $r) $um[trim((string)$r['v']) . '|' . trim((string)$r['n'])][trim((string)$r['u'])] = 1;
        foreach ($inv as &$ir) { $ir['us'] = array_keys($um[$ir['v'] . '|' . $ir['n']] ?? []); } unset($ir);
    } elseif ($tab === 'ven') {
        $hasBunk = $pdo->query("SELECT COL_LENGTH('dbo.WashVendor', 'BunkRate') AS L")->fetch()['L'] !== null;   // sql/118
        $hasStyle = $pdo->query("SELECT COL_LENGTH('dbo.WashVendor', 'InvoiceStyle') AS L")->fetch()['L'] !== null;   // sql/120
        $hasRateTbl = $pdo->query("SELECT OBJECT_ID('dbo.WashVendorRate', 'U') AS O")->fetch()['O'] !== null;   // sql/122
        $vendors = $pdo->query("SELECT v.VendorID, v.VendorName, v.Address1, v.Address2, v.City, v.Province, v.PostalCode, v.ContactName, v.Phone, v.Email, v.TruckRate, " . ($hasBunk ? 'v.BunkRate' : 'CAST(NULL AS decimal(10,2)) AS BunkRate') . ", v.TrailerRate, v.Active, v.Notes, " . ($hasStyle ? 'v.InvoiceStyle' : 'CAST(NULL AS varchar(20)) AS InvoiceStyle') . ",
                                       CONVERT(varchar(16), v.UpdatedDateTime, 120) AS Updated, v.UpdatedBy,
                                       " . ($hasRateTbl ? "(SELECT COUNT(*) FROM dbo.WashVendorRate r WHERE r.VendorID = v.VendorID AND r.RateClass = 'Truck') AS HistTruck, (SELECT COUNT(*) FROM dbo.WashVendorRate r WHERE r.VendorID = v.VendorID AND r.RateClass = 'Bunk') AS HistBunk, (SELECT COUNT(*) FROM dbo.WashVendorRate r WHERE r.VendorID = v.VendorID AND r.RateClass = 'Trailer') AS HistTrailer," : "0 AS HistTruck, 0 AS HistBunk, 0 AS HistTrailer,") . "
                                       (SELECT COUNT(*) FROM dbo.WashInvoice i WHERE i.VendorID = v.VendorID) AS Invoices,
                                       (SELECT COUNT(*) FROM dbo.WashInvoice i WHERE i.VendorID = v.VendorID AND i.CostSource IS NULL) AS NoCost
                                FROM dbo.WashVendor v ORDER BY v.VendorName")->fetchAll();
    } elseif ($tab === 'rat') {
        $vendors = $pdo->query("SELECT VendorID, VendorName, Active FROM dbo.WashVendor ORDER BY VendorName")->fetchAll();
        if ($pdo->query("SELECT OBJECT_ID('dbo.WashVendorRate', 'U') AS O")->fetch()['O'] === null) $ratesMissing = true;   // sql/122
        else { $hasTo = $pdo->query("SELECT COL_LENGTH('dbo.WashVendorRate', 'EffectiveTo') AS L")->fetch()['L'] !== null;   // sql/123
        $rates = $pdo->query("SELECT r.RateID, r.VendorID, r.RateClass, r.Rate, CONVERT(varchar(10), r.EffectiveFrom, 120) AS EffFrom, " . ($hasTo ? "CONVERT(varchar(10), r.EffectiveTo, 120)" : "CAST(NULL AS varchar(10))") . " AS EffTo, r.Comment, r.Source,
                                          CONVERT(varchar(16), COALESCE(r.UpdatedOn, r.CreatedOn), 120) AS Changed, COALESCE(r.UpdatedBy, r.CreatedBy) AS ChangedBy
                                   FROM dbo.WashVendorRate r ORDER BY r.VendorID, r.RateClass, r.EffectiveFrom")->fetchAll(); }
    } elseif ($tab === 'ana') {
        $hasDom = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn();   // sql/67: the truck's terminal
        $bunkV = wash_bunk_vendors($pdo);
        $u = "LTRIM(RTRIM(Z.Unit))";
        $dom = $hasDom ? "(SELECT TOP 1 A.Domicile FROM dbo.VehicleAssetInfo A WHERE Z.[Asset Type] = 'Truck' AND (A.Number = $u OR A.Number + 'T' = $u))" : "CAST(NULL AS varchar(30))";
        foreach ($pdo->query("SELECT Z.[Vendor] AS v, Z.[Invoice Number] AS n, Z.[Rate Class] AS c, $u AS u, CONVERT(varchar(10), Z.[Wash Date], 120) AS d, Z.[Wash Amount] AS w, Z.[Fuel Surcharge] AS f, Z.[Total] AS t, $dom AS l, CASE WHEN CAST(Z.[Wash Date] AS date) = CAST(Z.[Invoice Date] AS date) THEN 1 ELSE 0 END AS x
                              FROM dbo.vWashLineCost Z WHERE Z.[Has Cost] = 1 AND Z.[Wash Date] IS NOT NULL")->fetchAll() as $r)
            $ana[] = [trim((string)$r['v']), (trim((string)$r['c']) === 'Bunk' && !isset($bunkV[trim((string)$r['v'])])) ? 'Truck' : trim((string)$r['c']), (string)$r['u'], (string)$r['d'], wash_num($r['w']), wash_num($r['f']), wash_num($r['t']), trim((string)$r['l']) ?: null, (int)$r['x'], trim((string)$r['n'])];
        try { foreach ($pdo->query("SELECT VendorName, City FROM dbo.WashVendor")->fetchAll() as $r) $vcity[trim((string)$r['VendorName'])] = trim((string)$r['City']); } catch (Throwable $e) { }
    } elseif ($tab === 'imp') {
        $vendors = $pdo->query("SELECT VendorID, VendorName FROM dbo.WashVendor ORDER BY VendorName")->fetchAll();
    } else {
        $st = $pdo->prepare("SELECT DISTINCT LTRIM(RTRIM(Unit)) AS Unit FROM dbo.WashLine WHERE AssetType = :t ORDER BY 1");
        $st->execute([':t' => $at]); $units = array_column($st->fetchAll(), 'Unit');
        if ($unitQ !== '') {
            $st = $pdo->prepare("SELECT [Vendor] AS v, [Invoice Number] AS n, CONVERT(varchar(10), [Invoice Date], 120) AS idate, CONVERT(varchar(10), [Wash Date], 120) AS d,
                                        [Units On Invoice] AS uo, [Split Method] AS sm, [Wash Amount] AS wa, [Fuel Surcharge] AS fs, [Tax] AS tx, [Total] AS t, [Has Cost] AS hc
                                 FROM dbo.vWashLineCost WHERE [Asset Type] = :t AND LTRIM(RTRIM(Unit)) = :u ORDER BY [Wash Date] DESC, [Vendor]");
            $st->execute([':t' => $at, ':u' => $unitQ]);
            foreach ($st->fetchAll() as $r) $lines[] = ['v' => trim((string)$r['v']), 'n' => trim((string)$r['n']), 'idate' => (string)$r['idate'], 'd' => (string)$r['d'], 'uo' => (int)$r['uo'], 'sm' => (string)$r['sm'],
                'wa' => wash_num($r['wa']), 'fs' => wash_num($r['fs']), 'tx' => wash_num($r['tx']), 't' => wash_num($r['t']), 'hc' => (int)$r['hc']];
        }
    }
} catch (Throwable $e) {
    $loadError = safe_err($e);
}
$breadcrumb = '<a href="' . BASE_URL . '/payables/">Payables</a> / Wash Payables';
$tabUrl = function ($t) { return '?tab=' . $t; };
$J = JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Wash Payables</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<style>
  .table-wrap{padding:0 4px 24px;} td,th{text-align:left;}
  td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;}
  .tabs{display:flex; gap:6px; padding:10px 16px 0;}
  .tabs a{padding:6px 14px; border:1px solid var(--line); border-bottom:none; border-radius:6px 6px 0 0; background:#eef0f4; color:var(--navy); text-decoration:none; font:600 12.5px 'Helvetica Neue',Arial,sans-serif;}
  .tabs a.on{background:#fff; border-color:var(--navy);}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:8px;} th.sorted.desc::after{content:' \25BC'; font-size:8px;}
  tr.inv, tr.ven{cursor:pointer;} tr.inv:hover > td, tr.ven:hover > td{background:#f3f6fa;}
  tr.inv > td:first-child::before{content:'\25B8'; color:#7b8696; margin-right:6px;} tr.inv.open > td:first-child::before{content:'\25BE';}
  tr.det > td{background:#f7f9fc; padding:12px 16px 16px 34px; border-bottom:1px solid #d9dfe8; white-space:normal;}
  .st{display:inline-block; font-size:11px; font-weight:600; padding:1px 9px; border-radius:10px; white-space:nowrap;}
  .st.nocost{background:#fdf0dc; color:#8a5314;} .st.check{background:#f7e3e1; color:#8e2c27;} .st.ok{background:#e3f3e8; color:#2c6e46;} .st.off{background:#e6e8ec; color:#5b6472;}
  .muted{color:var(--muted);} .bad{color:#8e2c27; font-weight:600;}
  tr.grp{cursor:pointer;} tr.grp > td{background:#e8edf5; font-weight:600; color:var(--navy); padding-left:calc(10px + var(--lvl) * 22px); border-top:1px solid #cfd7e3;}
  tr.grp:hover > td{background:#dde5f0;} tr.grp > td::before{content:'\25BE'; margin-right:7px; color:#5b6472;} tr.grp.coll > td::before{content:'\25B8';}
  tr.grp .gl{font-weight:400; font-size:11px; color:#5b6472; text-transform:uppercase; letter-spacing:.04em; margin-right:4px;} tr.grp .gc{font-weight:400; font-size:12px; color:#5b6472; margin-left:10px;}
  tr.inv > td:first-child{padding-left:calc(10px + var(--lvl, 0) * 22px);} tr.det > td{padding-left:calc(34px + var(--lvl, 0) * 22px);}
  .num-in{width:90px;} .note{font:12px 'Helvetica Neue',Arial,sans-serif; color:var(--muted); margin:8px 0;}
  .cost{display:flex; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; margin-bottom:8px;}
  .cost label{font-size:11px; color:var(--muted); text-transform:uppercase; letter-spacing:.04em; display:block;}
  .cost input, .cost textarea{display:block; margin-top:3px; padding:6px 8px; border:1px solid #cdd3dc; border-radius:5px; font:13px 'Helvetica Neue',Arial,sans-serif; width:110px;}
  .cost input.w2{width:200px;} .cost .hint{font-size:11.5px; color:var(--muted); align-self:center;}
  .btn{padding:6px 16px; border-radius:5px; border:1px solid #cdd3dc; background:#fff; cursor:pointer; font-size:12.5px;} .btn.primary{background:var(--navy); color:#fff; border-color:var(--navy);}
  .msg{font-size:12px; color:#8e2c27; margin-left:8px;} .msg.ok{color:#2c6e46;}
  table.sub{width:auto; min-width:560px; font-size:11.5px;} table.sub th{position:static; cursor:default;}
  .imp-box{max-width:980px;} .impcard{background:#fff; border:1px solid var(--line); border-radius:8px; padding:14px 18px 16px; margin:14px 0; max-width:980px;}
  .impcard h3{margin:0 0 8px; font:600 14px 'Helvetica Neue',Arial,sans-serif; color:var(--navy);} .impcard table{width:auto; min-width:420px; font-size:11.5px;} .impcard th{position:static; cursor:default;}
  .skipu{text-decoration:line-through; color:#8e2c27;} .okbox{background:#eef6f0; border:1px solid #cfe5d6; border-radius:6px; padding:8px 12px; font-size:12.5px; margin:8px 0;} .warnbox{background:#fdf0dc; border:1px solid #f0d3a4; border-radius:6px; padding:8px 12px; font-size:12.5px; margin:8px 0;}
  .modes{display:flex; gap:18px; margin:8px 0 12px; font-size:13px;} .modes label{display:flex; gap:6px; align-items:center; text-transform:none; letter-spacing:0; color:var(--ink); font-size:13px;}
  .addbtn{float:right; padding:6px 14px; border-radius:5px; border:1px solid var(--navy); background:var(--navy); color:#fff; cursor:pointer; font:600 12px 'Helvetica Neue',Arial,sans-serif;}
  #shade{position:fixed; inset:0; background:rgba(18,35,61,.35); z-index:50;}
  #drawer{position:fixed; top:0; right:0; bottom:0; width:430px; max-width:100%; background:#fff; z-index:51; box-shadow:-6px 0 20px rgba(18,35,61,.25); display:flex; flex-direction:column; font-family:'Helvetica Neue',Arial,sans-serif;}
  #drawer[hidden], #shade[hidden]{display:none;}
  #drawer .dh{display:flex; justify-content:space-between; align-items:center; padding:14px 18px; background:var(--navy); color:#fff; font-size:15px;}
  #drawer .dh button{background:none; border:none; color:#fff; font-size:24px; cursor:pointer; line-height:1;}
  #drawer .db{padding:14px 18px 24px; overflow:auto; font-size:12.5px;}
  #drawer label{display:block; margin-bottom:10px; color:var(--muted); font-size:11px; text-transform:uppercase; letter-spacing:.04em;}
  #drawer input, #drawer select, #drawer textarea{display:block; width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cdd3dc; border-radius:5px; font:13px 'Helvetica Neue',Arial,sans-serif; color:var(--ink); text-transform:none; letter-spacing:0;}
  #drawer .two{display:grid; grid-template-columns:1fr 1fr; gap:0 10px;}
  #drawer .btns{display:flex; gap:8px; align-items:center; margin:10px 0 6px;}
  .mny{position:relative; display:block;} .mny::before{content:'$'; position:absolute; left:9px; top:50%; transform:translateY(-35%); color:var(--muted); font-size:13px;} #drawer .mny input{padding-left:20px;}
  #drawer h4{margin:18px 0 6px; color:var(--navy); font-size:13px;}
  .up{color:#b3261e; font-weight:600;} .dn{color:#1b7a3a;} #aTbl td.sub{color:var(--muted);}
  /* stats bar styled like the Lists pages' counts bar: beige strip, small uppercase labels, bold 16px values */
  .stat-bar{display:flex !important; flex-wrap:nowrap; gap:0 !important; align-items:stretch; background:#efece2 !important; border:0 !important; border-bottom:1px solid #d7d2c3 !important; padding:0 !important; height:auto !important; box-sizing:border-box !important; margin:0 !important; overflow-x:auto; min-height:49px !important;}
  .stat-bar .stat{display:block !important; padding:6.75px 18px !important; border:0 !important; border-right:1px solid #d7d2c3 !important; background:none !important; min-width:110px !important; flex-shrink:0;}
  .stat-bar .stat .k{display:block; font-size:9.5px !important; text-transform:uppercase !important; letter-spacing:.07em !important; color:#6b7686 !important; margin:0 !important;}
  .stat-bar .stat .v{display:block; font:700 16px/1.3 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif !important; color:#12233d !important; margin:0 !important;}
  .stat-bar .stat .v.flag{color:#c0392b !important;}
  html body .stat-bar{background:#efece2 !important; border-bottom-color:#d7d2c3 !important;}   /* beats the per-user colour theme, as on the Lists pages */
  html body .stat-bar .stat{border-right-color:#d7d2c3 !important;}
  html body .stat-bar .stat .k{color:#6b7686 !important;} html body .stat-bar .stat .v{color:#12233d !important;}
  #reportHeader .controls select, #reportHeader .controls input[type=text], #reportHeader .controls input[type=date]{height:30px !important; box-sizing:border-box !important; padding-top:0 !important; padding-bottom:0 !important; line-height:normal; font-size:11.5px !important; font-family:'Helvetica Neue',Arial,sans-serif;}   /* every filter box the same height, as on IT Payables */
  .stat-bar .stat.tile{cursor:pointer;} .stat-bar .stat.tile:hover{background:#e6e2d4 !important;} .stat-bar .stat.tile.on{background:#dfe8f5 !important; box-shadow:inset 0 -3px 0 #12233d;}   /* stat tiles that filter, as on the telematics pages */
  td .btn{padding:1px 9px; font-size:11px; line-height:1.4; border-radius:4px;} td .st{line-height:1.4; padding:0 9px;} td b{line-height:1.4;}   /* buttons and status pills inside table rows no longer make those rows taller than the rest */
</style>
<script>
// Date Selections (same presets as IT Payables and the telematics reports, without Today / Yesterday): a preset fills the two date boxes; typing a date switches to Custom Range
window.wireDates = function (selId, fId, tId, onChange) {
  var sel = document.getElementById(selId), f = document.getElementById(fId), t = document.getElementById(tId);
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function range(p) {
    var n = new Date(), y = n.getFullYear();
    if (p === 'thisweek') { var m = new Date(n); m.setDate(n.getDate() - ((n.getDay() + 6) % 7)); return [iso(m), iso(n)]; }
    if (p === 'thismonth') return [y + '-' + String(n.getMonth() + 1).padStart(2, '0') + '-01', iso(n)];
    if (p === 'thisyear') return [y + '-01-01', iso(n)];
    if (p === 'lastyear') return [(y - 1) + '-01-01', (y - 1) + '-12-31'];
    return ['', ''];
  }
  sel.addEventListener('change', function () { if (sel.value !== 'custom') { var r = range(sel.value); f.value = r[0]; t.value = r[1]; } onChange(); });
  [f, t].forEach(function (e) { e.addEventListener('change', function () { sel.value = (f.value || t.value) ? 'custom' : ''; onChange(); }); });
};
</script>
</head>
<body data-page="wash-payables">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <div class="tabs">
    <a href="<?= $tabUrl('inv') ?>" class="<?= $tab === 'inv' ? 'on' : '' ?>">Wash invoices</a>
    <a href="<?= $tabUrl('ven') ?>" class="<?= $tab === 'ven' ? 'on' : '' ?>">Vendors</a>
    <a href="<?= $tabUrl('rat') ?>" class="<?= $tab === 'rat' ? 'on' : '' ?>">Vendor rates</a>
    <a href="<?= $tabUrl('unit') ?>" class="<?= $tab === 'unit' ? 'on' : '' ?>">Unit wash history</a>
    <a href="<?= $tabUrl('ana') ?>" class="<?= $tab === 'ana' ? 'on' : '' ?>">Cost analysis</a>
    <a href="<?= $tabUrl('imp') ?>" class="<?= $tab === 'imp' ? 'on' : '' ?>">Import invoice PDF</a>
  </div>
<?php if ($loadError): ?>
  <div class="body"><div class="table-wrap"><div class="load-error"><strong>Couldn't load Wash Payables.</strong><br><?= h($loadError) ?><br><br>
    If this mentions a denied permission or an unknown object, run <code>sql/117_Seed-Payables-Washes.sql</code>.</div></div></div>
<?php elseif ($tab === 'inv'): ?>
  <header id="reportHeader">
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Search</span>
        <div class="control-group-row"><input type="text" id="fQ" class="unit-select" style="width:170px;cursor:text" placeholder="invoice #"></div></div>
      <div class="control-group"><span class="control-group-label">Vendor</span>
        <div class="control-group-row"><select id="fV" class="unit-select"><option value="">All vendors</option>
          <?php foreach ($vendorOpts as $v): ?><option value="<?= h($v) ?>"><?= h($v) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Cost status</span>
        <div class="control-group-row"><select id="fS" class="unit-select"><option value="">All</option><option value="No cost">No cost</option><option value="Check">Check</option><option value="Rate" title="Amount is more than $1 away from the rate in effect on the wash dates, including costs already confirmed">Off the rate</option><option value="OK">OK</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Date Selections</span>
        <div class="control-group-row"><select id="fDR" class="unit-select"><option value="">All dates</option><option value="custom">Custom Range</option><option value="thisweek">This Week</option><option value="thismonth">This Month</option><option value="thisyear">This Year</option><option value="lastyear">Last Year</option></select></div>
        <div class="control-group-row"><input type="date" id="fDF" class="unit-select"> <span class="muted">to</span> <input type="date" id="fDT" class="unit-select"></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div class="body">
    <div class="table-search">
      <div class="seg small" id="grpSeg" title="Click to add a level, click a lit one again to remove it. The order you click is the nesting order.">
        <button type="button" data-g="" class="active">No Grouping</button>
        <button type="button" data-g="vendor">By Vendor</button>
        <button type="button" data-g="year">By Year</button>
        <button type="button" data-g="month">By Month</button>
        <button type="button" data-g="unit">By Unit</button>
      </div>
      <button type="button" id="addBtn" title="Key in an invoice by hand" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Add invoice</button>
      <button type="button" id="fuelBtn" title="Find invoices whose total includes a fuel surcharge that was not saved" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Find missing fuel</button>
      <span id="foldBtns" style="display:inline-flex;gap:6px;">
        <button type="button" id="expandAllBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Expand all</button>
        <button type="button" id="collapseAllBtn" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Collapse all</button>
      </span>
      <span class="count-note" id="grpNote"></span>
    </div>
  <div id="addBox" class="impcard" style="display:none;max-width:none;margin:10px 0">
    <h3 style="margin-top:0">Add an invoice</h3>
    <p class="note" style="margin:0 0 8px">Pick the vendor and type the invoice details. To create wash records too, type one line per wash date, for example <code>Oct 3: 2254, 2353, t351</code> (each unit is looked up to see if it is a truck (on the Vehicle Assets list) or a trailer (on the Trailer Assets list, where numbers end in TK; leave the TK off); a <b>t</b> in front only matters for a unit that is on neither list). Leave the lines empty to add just the cost.</p>
    <div class="cost" style="align-items:flex-end">
      <label>Vendor<select id="aV" class="text-input" style="min-width:200px"><option value="">Choose&hellip;</option><?php foreach ($vendors as $v): ?><option value="<?= h($v['VendorName']) ?>"><?= h($v['VendorName']) ?></option><?php endforeach; ?></select></label>
      <label>Invoice #<input id="aN" style="width:110px"></label><label>Invoice date<input type="date" id="aD"></label><label>Year of the lines<input id="aY" style="width:70px" inputmode="numeric" value="<?= (int)date('Y') ?>"></label>
    </div>
    <textarea id="aL" rows="5" style="width:100%;max-width:640px;box-sizing:border-box;margin:8px 0;font:13px 'Helvetica Neue',Arial,sans-serif;padding:6px 8px;border:1px solid #cdd3dc;border-radius:5px" placeholder="Sep 26: 2502, 2362, 2405&#10;Oct 3: 2254, 2353, t351"></textarea>
    <div class="cost" style="align-items:flex-end">
      <label>Amount<input id="aA" inputmode="decimal" style="width:90px"></label><label>Fuel<input id="aF" inputmode="decimal" style="width:80px"></label><label>Tax (HST 13%)<input id="aT" inputmode="decimal" style="width:80px"></label><label>Total<input id="aTot" inputmode="decimal" style="width:90px"></label>
      <label>Notes<input id="aNo" style="width:200px" maxlength="500"></label>
      <button type="button" class="btn primary" id="aGo">Save invoice</button> <button type="button" class="btn" id="aX">Cancel</button><span class="msg" id="aMsg"></span>
    </div>
  </div>
  <div class="table-wrap">
    <div id="fuelOut"></div>
    <table id="tbl"><thead><tr>
      <th data-k="st">Status</th><th data-k="v">Vendor</th><th data-k="n">Invoice #</th><th data-k="id">Invoice date</th><th data-k="l">Washed</th>
      <th data-k="tr" class="n">Trucks</th><th data-k="tl" class="n">Trailers</th><th data-k="a" class="n">Amount</th><th data-k="fs" class="n">Fuel</th><th data-k="tx" class="n">Tax</th>
      <th data-k="t" class="n">Total</th><th data-k="pu" class="n">Per unit</th><th data-k="re" class="n" title="What the vendor's rates say the washes should cost">Rate expected</th><th data-k="rd" class="n">Difference</th><th data-k="src">Source</th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="empty" style="display:none">No invoices match.</div>
  </div></div>
<?php elseif ($tab === 'ven'): ?>
  <header id="reportHeader">
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Search</span>
        <div class="control-group-row"><input type="text" id="vQ" class="unit-select" style="width:170px;cursor:text" placeholder="name, city, contact"></div></div>
      <div class="control-group"><span class="control-group-label">Status</span>
        <div class="control-group-row"><select id="vS" class="unit-select"><option value="1">Active vendors</option><option value="0">Inactive vendors</option><option value="">All vendors</option></select></div></div>
    </div>
  </header>
  <div class="stat-bar"><div id="stats" style="display:flex;align-items:stretch"></div>
    <div style="margin-left:auto;display:flex;align-items:center;padding:0 14px;flex-shrink:0"><button type="button" class="addbtn" id="addV" style="float:none;margin:0">+ Add vendor</button></div></div>
  <div class="body"><div class="table-wrap">
    <table id="tbl"><thead><tr><th data-k="VendorName">Vendor</th><th data-k="City">City</th><th data-k="ContactName">Contact</th><th data-k="Phone">Phone</th>
      <th data-k="TruckRate" class="n" title="Daycab / standard truck">Truck rate</th><th data-k="BunkRate" class="n" title="Bunk truck; blank = same as the truck rate">Bunk rate</th><th data-k="TrailerRate" class="n">Trailer rate</th><th data-k="InvoiceStyle" title="The invoice PDF layout the Import tab uses for this vendor">PDF layout</th><th data-k="Invoices" class="n">Invoices</th><th data-k="NoCost" class="n">No cost yet</th><th data-k="Active">Status</th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="empty" style="display:none">No vendors match.</div>
  </div></div>
  <div id="shade" hidden></div>
  <aside id="drawer" hidden>
    <div class="dh"><span id="dTitle">Vendor</span><button type="button" id="dClose" aria-label="Close">&times;</button></div>
    <div class="db">
      <label>Vendor name<input id="dName" maxlength="100"></label>
      <label>Address<input id="dA1" maxlength="100"></label>
      <label>Address 2<input id="dA2" maxlength="100"></label>
      <div class="two"><label>City<input id="dCity" maxlength="60"></label><label>Province<select id="dProv"><option value="">&mdash;</option><option value="AB">Alberta</option><option value="BC">British Columbia</option><option value="MB">Manitoba</option><option value="NB">New Brunswick</option><option value="NL">Newfoundland and Labrador</option><option value="NS">Nova Scotia</option><option value="NT">Northwest Territories</option><option value="NU">Nunavut</option><option value="ON">Ontario</option><option value="PE">Prince Edward Island</option><option value="QC">Quebec</option><option value="SK">Saskatchewan</option><option value="YT">Yukon</option></select></label></div>
      <div class="two"><label>Postal code<input id="dPost" maxlength="7" placeholder="A1A 1A1" autocomplete="off"></label><label>Phone<input id="dPhone" maxlength="12" inputmode="tel" placeholder="519-555-1234" autocomplete="off"></label></div>
      <div class="two"><label>Contact<input id="dContact" maxlength="100"></label><label>Email<input id="dEmail" maxlength="100"></label></div>
      <div class="two"><label>Truck rate (daycab)<span class="mny"><input id="dTruck" inputmode="decimal" placeholder="0.00"></span></label><label>Trailer rate<span class="mny"><input id="dTrailer" inputmode="decimal" placeholder="0.00"></span></label></div>
      <p class="note" id="dRateNote" style="display:none;margin:-4px 0 10px">These rates change over time. Use the Vendor rates tab to add an increase or fix a rate; the boxes here show the rate in effect today.</p>
      <label id="dBunkRow">Bunk truck rate (blank = same as the truck rate)<span class="mny"><input id="dBunk" inputmode="decimal" placeholder="0.00"></span></label>
      <label id="dStyleRow">Invoice PDF layout (for the Import tab)<select id="dStyle"><option value="">Work it out from the PDF</option>
        <?php foreach (wash_invoice_styles() as $k => $lbl): ?><option value="<?= h($k) ?>"><?= h($lbl) ?></option><?php endforeach; ?></select></label>
      <label>Status<select id="dActive"><option value="1">Active</option><option value="0">Inactive</option></select></label>
      <label>Notes<textarea id="dNotes" rows="3" maxlength="500"></textarea></label>
      <div class="btns"><button type="button" class="btn primary" id="dSave">Save</button><button type="button" class="btn" id="dCancel">Cancel</button><span class="msg" id="dMsg"></span></div>
      <div id="mergeBox">
        <h4>Merge into another vendor</h4>
        <p class="note" style="margin-top:0">Use this when one vendor was spelled two ways. Its invoices move to the other vendor and this name is kept as an alias, so the wash log still matches.</p>
        <label>Merge this vendor into<select id="dMerge"></select></label>
        <div class="btns"><button type="button" class="btn" id="dMergeGo">Merge</button><span class="msg" id="mMsg"></span></div>
      </div>
    </div>
  </aside>
<?php elseif ($tab === 'rat'): ?>
  <header id="reportHeader">
    <div class="controls" id="f">
      <div class="control-group"><span class="control-group-label">Vendor</span>
        <div class="control-group-row"><select id="rV" class="unit-select" style="min-width:200px"><option value="">All vendors</option>
          <?php foreach ($vendors as $v): ?><option value="<?= h($v['VendorID']) ?>"><?= h($v['VendorName']) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Type</span>
        <div class="control-group-row"><select id="rC" class="unit-select"><option value="">All</option><option>Truck</option><option>Bunk</option><option>Trailer</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Show</span>
        <div class="control-group-row"><select id="rCur" class="unit-select"><option value="">Every rate</option><option value="1">Rate in effect today</option></select></div></div>
    </div>
  </header>
  <div class="body"><div class="table-wrap">
<?php if ($ratesMissing): ?>
    <div class="load-error"><strong>Vendor rates are not set up yet.</strong><br>Run <code>sql/122_Create-WashVendorRate.sql</code> in SSMS, then reload this page.</div>
<?php else: ?>
    <button type="button" class="addbtn" id="rAdd">+ Add rate</button>
    <button type="button" class="addbtn" id="rScan" style="margin-right:8px;background:#fff;color:var(--navy)" title="Look at every active vendor and add the price increases found on its invoices">Scan all vendors</button>
    <button type="button" class="addbtn" id="rRun" style="margin-right:8px;background:#fff;color:var(--navy)" title="Work out the rate steps a vendor has actually been invoiced">Run through invoices</button>
    <div id="rForm" class="impcard" hidden style="max-width:760px">
      <h3 id="rFormT">Add rate</h3>
      <div class="cost">
        <label>Vendor<select id="fVend" class="text-input" style="margin-top:3px;min-width:200px"><?php foreach ($vendors as $v): ?><option value="<?= h($v['VendorID']) ?>"><?= h($v['VendorName']) ?></option><?php endforeach; ?></select></label>
        <label>Type<select id="fCls" style="margin-top:3px;padding:6px 8px;border:1px solid #cdd3dc;border-radius:5px"><option>Truck</option><option>Bunk</option><option>Trailer</option></select></label>
        <label>Rate $<input id="fRate" inputmode="decimal" placeholder="0.00"></label>
        <label>Starts<input id="fFrom" type="date" style="width:150px"></label>
        <label id="fToRow">Ends<input id="fTo" type="date" style="width:150px"></label>
        <label>Comment<input id="fCom" class="w2" maxlength="200"></label>
      </div>
      <p class="note" style="margin-top:0">Leave Starts blank for the vendor's original rate (it applies from the beginning). Leave Ends blank and the rate runs to now, or until a later rate starts. Truck is a daycab or standard truck; a Bunk truck with no Bunk rate uses the Truck rate.</p>
      <button type="button" class="btn primary" id="fSave">Save</button> <button type="button" class="btn" id="fCancel">Cancel</button><span class="msg" id="fMsg"></span>
    </div>
    <div id="sugOut"></div>
    <table id="tbl"><thead><tr><th data-k="Vendor">Vendor</th><th data-k="RateClass">Type</th><th data-k="Rate" class="n">Rate</th><th data-k="EffFrom">From</th><th data-k="To">To</th><th class="n">Change $</th><th class="n">Change %</th><th data-k="Source">Source</th><th data-k="Comment">Comment</th><th></th></tr></thead><tbody></tbody></table>
    <div class="empty-state" id="empty" style="display:none">No rates match.</div>
<?php endif; ?>
  </div></div>
<?php elseif ($tab === 'ana'): ?>
  <header id="reportHeader">
    <div class="controls">
      <div class="control-group"><span class="control-group-label">View</span>
        <div class="control-group-row"><select id="aView" class="unit-select"><option value="trend">Price trend by year</option><option value="fair">Fair price across vendors</option><option value="asset">By asset</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Type</span>
        <div class="control-group-row"><select id="aC" class="unit-select"><option value="">All</option><option>Truck</option><option>Bunk</option><option>Trailer</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Vendor</span>
        <div class="control-group-row"><select id="aV" class="unit-select"><option value="">All vendors</option></select></div></div>
      <div class="control-group"><span class="control-group-label" title="The truck's Domicile on Maintenance > Vehicle Assets. Trailers have no terminal recorded.">Terminal</span>
        <div class="control-group-row"><select id="aL" class="unit-select"><option value="">All</option></select></div></div>
      <div class="control-group"><span class="control-group-label" title="How often each asset was washed in the dates chosen: the average days between its washes">Frequency</span>
        <div class="control-group-row"><select id="aQ" class="unit-select"><option value="">All</option><option>Weekly</option><option>Biweekly</option><option>Monthly</option><option>Less often</option><option>Once</option><option>Invoice date only</option></select></div></div>
      <div class="control-group"><span class="control-group-label" title="Monthly invoices often carry one date for every wash. A wash dated the same as its invoice is not treated as a real wash date.">Frequency from</span>
        <div class="control-group-row"><select id="aFB" class="unit-select"><option value="real">Actual wash dates</option><option value="all">All dates, invoice dates too</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Date Selections</span>
        <div class="control-group-row"><select id="aDR" class="unit-select"><option value="">All dates</option><option value="custom">Custom Range</option><option value="thisweek">This Week</option><option value="thismonth">This Month</option><option value="thisyear">This Year</option><option value="lastyear">Last Year</option></select></div>
        <div class="control-group-row"><input type="date" id="aF" class="unit-select"> <span class="muted">to</span> <input type="date" id="aT" class="unit-select"></div></div>
      <div class="control-group"><span class="control-group-label">Price</span>
        <div class="control-group-row"><select id="aB" class="unit-select"><option value="w">Wash only</option><option value="wf">Wash + fuel surcharge</option><option value="t">Total with fuel and tax</option></select></div></div>
      <div class="control-group" id="gLoc"><span class="control-group-label">Compare</span>
        <div class="control-group-row"><label style="font-size:12px"><input type="checkbox" id="aLoc"> within the same terminal</label></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div class="body">
    <div class="table-search" style="display:flex;flex-wrap:nowrap;align-items:center;gap:8px;width:100%;box-sizing:border-box">
      <span id="aGW" style="display:inline-flex;flex-wrap:nowrap;align-items:center;gap:8px">
      <div class="seg small" id="aSeg" title="Click to add a level, click a lit one again to remove it. The order you click is the nesting order.">
        <button type="button" data-g="">No Grouping</button>
        <button type="button" data-g="v" class="active">By Vendor</button>
        <button type="button" data-g="c" class="active">By Type</button>
        <button type="button" data-g="l">By Terminal</button>
        <button type="button" data-g="u">By Asset</button>
      </div>
      <span id="aEx" style="display:inline-flex;gap:6px;">
        <button type="button" id="aExp" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Expand all</button>
        <button type="button" id="aCol" style="background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Collapse all</button>
      </span>
      </span>
      <button type="button" id="aCsv" style="margin-left:auto;background:var(--navy2);color:#d8dee8;border:none;border-radius:5px;padding:6px 10px;font-size:11px;cursor:pointer;">Download CSV</button>
    </div>
  <div class="table-wrap">
    <p class="note" id="aNote" style="margin-top:0"></p>
    <table id="aTbl"></table>
    <div class="empty-state" id="empty" style="display:none">No washes with a saved cost match these filters.</div>
  </div></div>
<?php elseif ($tab === 'imp'): ?>
  <div class="body"><div class="table-wrap">
    <div class="imp-box">
      <p class="note" style="margin-top:12px">Upload one or more vendor invoices (PDF, or a JPEG or PNG photo or scan of a paper invoice), or Outlook e-mails (.msg) with the invoice attached (hold Ctrl or Shift to pick several). Each PDF is read for the vendor, invoice number, date, amount, fuel surcharge and tax, and shown here one at a time to check before anything is saved. Units numbered 800 to 899 are not imported. If the invoice already has a cost saved you choose to replace it, update it (fill in only what is blank) or skip it.</p>
      <div class="cost" style="align-items:center">
        <input type="file" id="pdfFile" accept=".pdf,.jpg,.jpeg,.png,.msg,application/pdf,image/jpeg,image/png" multiple style="width:auto">
        <button type="button" class="btn primary" id="scanBtn">Scan PDF</button><span class="msg" id="scanMsg"></span>
      </div>
    </div>
    <div id="impOut"></div>
  </div></div>
<?php else: ?>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <input type="hidden" name="tab" value="unit">
      <div class="control-group"><span class="control-group-label">Asset</span>
        <div class="control-group-row"><select name="at" class="unit-select"><option value="Truck"<?= $at === 'Truck' ? ' selected' : '' ?>>Truck</option><option value="Trailer"<?= $at === 'Trailer' ? ' selected' : '' ?>>Trailer</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Unit</span>
        <div class="control-group-row"><input type="text" name="unit" class="unit-select" style="width:100px" list="unitList" value="<?= h($unitQ) ?>" placeholder="e.g. 2054" autocomplete="off">
          <datalist id="unitList"><?php foreach ($units as $u): ?><option value="<?= h($u) ?>"><?php endforeach; ?></datalist>
          <button type="submit" class="btn primary">Show</button></div></div>
    </form>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div class="body"><div class="table-wrap">
  <?php if ($unitQ === ''): ?><p class="note">Pick Truck or Trailer and a unit (as on the wash log, e.g. 2054 or 298) to see every wash with its share of the invoice cost.</p>
  <?php elseif (!$lines): ?><div class="empty-state" style="display:block">No washes found for <?= h($at) ?> <?= h($unitQ) ?>.</div>
  <?php else: ?>
    <div style="margin:8px 0"><button type="button" class="btn" id="uExp">Expand all</button> <button type="button" class="btn" id="uCol">Collapse all</button> <span class="muted" style="font-size:12px;margin-left:8px">Year, then month, then each wash. Click a year or month to open it.</span></div>
    <table id="sumTbl" style="width:100%"><thead><tr><th>Year / month / day</th><th>Vendor and invoice</th><th class="n">Washes</th><th class="n">Wash</th><th class="n">Fuel</th><th class="n">Tax</th><th class="n">Total</th><th class="n">Avg total</th></tr></thead><tbody></tbody></table>
    <h3 style="margin:22px 0 6px;font:600 14px 'Helvetica Neue',Arial,sans-serif;color:var(--navy)">Every wash</h3>
    <table id="tbl"><thead><tr><th data-k="d">Wash date</th><th data-k="v">Vendor</th><th data-k="n">Invoice #</th><th data-k="idate">Invoice date</th><th data-k="uo" class="n">Units on invoice</th><th data-k="sm">Split</th>
      <th data-k="wa" class="n">Wash</th><th data-k="fs" class="n">Fuel</th><th data-k="tx" class="n">Tax</th><th data-k="t" class="n">Share of total</th></tr></thead><tbody></tbody></table>
    <p class="note">The cost is this unit's share of the invoice: the vendor's rate when it has one for every asset type on the invoice, otherwise the invoice split evenly across its units. Washes on invoices with no cost entered yet show no cost.</p>
  <?php endif; ?>
  </div></div>
<?php endif; ?>
</div>
<script>
(function () {
  "use strict";
  var $ = function (id) { return document.getElementById(id); };
  var TAB = <?= json_encode($tab) ?>, MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function money(v) { if (v === null || v === undefined || v === '') return ''; v = +v; return (v < 0 ? '-' : '') + '$' + Math.abs(v).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
  function fdate(s) { if (!s) return ''; var p = String(s).slice(0, 10).split('-'); return p.length === 3 ? MON[+p[1] - 1] + ' ' + (+p[2]) + ', ' + p[0] : s; }
  // ---- a typed list of wash lines ("Oct 3: 2254, 2353 = 75") for the Add invoice form
  function hwParse(o) {
    var MN = {jan: 1, feb: 2, mar: 3, apr: 4, may: 5, jun: 6, jul: 7, aug: 8, sep: 9, sept: 9, oct: 10, nov: 11, dec: 12}, rows = [], dates = [], bad = [], year = +o.year || (new Date()).getFullYear();
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    o = Object.assign({}, o);
    String(o.lines || '').split(/\n/).forEach(function (ln) {
      ln = ln.trim(); if (!ln) return;
      var hm = ln.match(/^(invoice|inv|number|date|invoice date|hst|tax|total|amount|subtotal|year|vendor)\s*(?:#|no\.?)?\s*[:=]\s*(.*)$/i);   // header lines: Invoice: 151801, Date: 2026-10-17, HST: 74.75 ...
      if (hm) {
        var hk = hm[1].toLowerCase(), hv = hm[2].trim().replace(/^\$/, '').replace(/,/g, '');
        if (hk === 'invoice' || hk === 'inv' || hk === 'number') o.num = hv; else if (hk === 'date' || hk === 'invoice date') o.date = hv; else if (hk === 'hst' || hk === 'tax') o.tax = hv;
        else if (hk === 'total') o.tot = hv; else if (hk === 'amount' || hk === 'subtotal') o.sub = hv; else if (hk === 'year') { year = +hv || year; o.year = hv; }
        return;
      }
      var m, mo, d, y = year, rest;
      if ((m = ln.match(/^(\d{4})-(\d{1,2})-(\d{1,2})\s*[:\-]?\s*(.*)$/))) { y = +m[1]; mo = +m[2]; d = +m[3]; rest = m[4]; }
      else if ((m = ln.match(/^([A-Za-z]{3,4})\.?\s*(\d{1,2})\s*[:\-]?\s*(.*)$/)) && MN[m[1].toLowerCase()]) { mo = MN[m[1].toLowerCase()]; d = +m[2]; rest = m[3]; }
      else if ((m = ln.match(/^(\d{1,2})[\/\-](\d{1,2})(?:[\/\-](\d{2,4}))?\s*[:\-]?\s*(.*)$/))) { mo = +m[1]; d = +m[2]; if (m[3]) y = +m[3] < 100 ? 2000 + +m[3] : +m[3]; rest = m[4]; }
      else { bad.push(ln); return; }
      if (mo < 1 || mo > 12 || d < 1 || d > 31) { bad.push(ln); return; }
      var iso = y + '-' + pad(mo) + '-' + pad(d), amt = null;
      if ((m = rest.match(/(?:=|\$|@)\s*\$?\s*([\d,]+(?:\.\d{1,2})?)\s*$/))) { amt = parseFloat(m[1].replace(/,/g, '')); rest = rest.slice(0, m.index); }
      var tr = [], tl = [], seen = {};
      rest.split(/[\s,;]+/).forEach(function (t) {
        if (!t) return; var k = t.match(/^([tT]?)(\d{1,5}[A-Za-z]{0,2})$/); if (!k) { bad.push(ln + ' (' + t + ')'); return; }
        var u = k[2].toUpperCase(), key = (k[1] ? 'T' : 'K') + u; if (seen[key]) return; seen[key] = 1; (k[1] ? tl : tr).push(u);
      });
      var n = tr.length + tl.length; if (!n) { bad.push(ln); return; }
      if (dates.indexOf(iso) < 0) dates.push(iso);
      [[tr, 'Truck'], [tl, 'Trailer']].forEach(function (g) {
        if (!g[0].length) return; var a = amt === null ? null : Math.round(amt * g[0].length / n * 100) / 100;
        rows.push({activity: 'Wash', desc: '', date: iso, qty: g[0].length, rate: a === null ? null : Math.round(a / g[0].length * 100) / 100, amount: a === null ? 0 : a, units: g[0], assetType: g[1]});
      });
    });
    var sub = o.sub !== '' && o.sub != null ? parseFloat(o.sub) : null, sum = 0, units = 0; rows.forEach(function (r) { sum += r.amount; units += r.qty; });
    if (sub === null && sum > 0) sub = Math.round(sum * 100) / 100;
    if (sub !== null && !(sum > 0)) rows.forEach(function (r) { r.amount = Math.round(sub * r.qty / units * 100) / 100; r.rate = Math.round(r.amount / r.qty * 100) / 100; });   // only a total was given: share it out by units
    var tax = o.tax !== '' && o.tax != null ? parseFloat(o.tax) : null, tot = o.tot !== '' && o.tot != null ? parseFloat(o.tot) : (sub !== null ? Math.round((sub + (tax || 0)) * 100) / 100 : null);
    dates.sort();
    return {bad: bad, parsed: {vendorText: '', number: String(o.num || '').trim(), date: o.date || (dates.length ? dates[dates.length - 1] : ''), dueDate: '', serviceDates: dates, subtotal: sub, fuel: null, tax: tax, total: tot, rows: rows, style: 'typed'}};
  }
  function api(method, data) {
    var opt = {method: method, credentials: 'same-origin'};
    var url = 'api.php';
    if (method === 'GET') url += '?' + new URLSearchParams(data).toString();
    else { opt.headers = {'Content-Type': 'application/x-www-form-urlencoded'}; opt.body = new URLSearchParams(data).toString(); }
    return fetch(url, opt).then(function (r) { return r.json().then(function (j) { return j; }, function () { return {success: false, error: 'Unexpected reply from the server'}; }); }, function () { return {success: false, error: 'Could not reach the server'}; });
  }
  function sortRows(rows, key, dir, rank) {
    return rows.slice().sort(function (a, b) {
      var x = rank ? rank(a, key) : a[key], y = rank ? rank(b, key) : b[key];
      if (x == null || x === '') return 1; if (y == null || y === '') return -1;
      var c = typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true});
      return c * dir;
    });
  }
  function headSort(tbl, state, redraw) {
    tbl.querySelectorAll('th[data-k]').forEach(function (th) {
      th.addEventListener('click', function () {
        if (state.key === th.dataset.k) state.dir = -state.dir; else { state.key = th.dataset.k; state.dir = 1; }
        redraw();
      });
    });
  }
  function paintHead(tbl, state) { tbl.querySelectorAll('th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === state.key); th.classList.toggle('desc', th.dataset.k === state.key && state.dir < 0); }); }
  function stat(k, v, flag, tile, on) { return '<div class="stat' + (tile !== undefined ? ' tile' + (on ? ' on' : '') + '" data-f="' + tile + '" title="Click to filter' : '') + '"><span class="k">' + k + '</span><span class="v' + (flag ? ' flag' : '') + '">' + v + '</span></div>'; }

<?php if (!$loadError && $tab === 'inv'): ?>
  var ALL = <?= json_encode($inv, $J) ?>, OPEN = {}, state = {key: 'st', dir: 1};
  var RANK = {'No cost': 0, 'Check': 1, 'OK': 2};
  function stClass(s) { return s === 'No cost' ? 'nocost' : s === 'Check' ? 'check' : s === 'OK' ? 'ok' : 'off'; }
  function ikey(r) { return r.v + '|' + r.n; }
  function filtered(noStatus) {
    var v = $('fV').value, s = noStatus ? '' : $('fS').value, df = $('fDF').value, dt = $('fDT').value, q = $('fQ').value.trim().toLowerCase();
    return ALL.filter(function (r) {
      if (v && r.v !== v) return false; if (s === 'Rate') { if (r.rd == null || Math.abs(r.rd) <= 1) return false; } else if (s && r.st !== s) return false;
      var d = r.id || r.f || ''; if (df && d.slice(0, 10) < df) return false; if (dt && d.slice(0, 10) > dt) return false;   // invoice date (the first wash date when there is none)
      if (q && (r.n + ' ' + r.v).toLowerCase().indexOf(q) < 0) return false;
      return true;
    });
  }
  var drawn = {}, GROUPS = [], COLL = {}, view = [];
  function saveView(openKey) {   // keeps the filters, grouping, folds, sort and open invoices across the page reload after adding a unit or an invoice
    try {
      var f = {}; ['fV', 'fS', 'fDR', 'fDF', 'fDT', 'fQ'].forEach(function (id) { f[id] = $(id).value; });
      var op = {}; Object.keys(OPEN).forEach(function (k) { if (OPEN[k]) op[k] = true; }); if (openKey) op[openKey] = true;
      sessionStorage.setItem('washView', JSON.stringify({f: f, g: GROUPS, c: COLL, s: state, o: op, y: window.pageYOffset}));
    } catch (e) { }
  }
  function rowHtml(r) {
    var o = OPEN[ikey(r)] && !drawn[ikey(r)]; if (o) drawn[ikey(r)] = 1;   // an invoice listed under several units opens in its first place only
    var h = '<tr class="inv' + (o ? ' open' : '') + '" style="--lvl:' + GROUPS.length + '" data-k="' + esc(ikey(r)) + '"><td><span class="st ' + stClass(r.st) + '">' + esc(r.st || '-') + '</span></td><td>' + esc(r.v) + '</td><td>' + esc(r.n) + '</td><td>' + fdate(r.id) + '</td>' +
      '<td>' + (r.f ? fdate(r.f) + (r.l && r.l !== r.f ? ' &ndash; ' + fdate(r.l) : '') : '') + '</td><td class="n">' + r.tr + '</td><td class="n">' + r.tl + '</td><td class="n">' + money(r.a) + '</td><td class="n">' + money(r.fs) + '</td><td class="n">' + money(r.tx) + '</td>' +
      '<td class="n">' + money(r.t) + '</td><td class="n">' + money(r.pu) + '</td><td class="n">' + money(r.re) + '</td><td class="n' + (r.rd != null && Math.abs(r.rd) > 1 ? ' bad' : '') + '">' + money(r.rd) + '</td><td>' + esc(r.src) + '</td></tr>';
    if (o) h += '<tr class="det" style="--lvl:' + GROUPS.length + '" data-d="' + esc(ikey(r)) + '"><td colspan="15">Loading&hellip;</td></tr>';
    return h;
  }
  var GLABEL = {vendor: 'Vendor', year: 'Year', month: 'Month', unit: 'Unit'}, LBL = {vendor: 'By Vendor', year: 'By Year', month: 'By Month', unit: 'By Unit'};
  function gkeys(r, g) {
    var d = r.id || r.f || '';
    if (g === 'vendor') return [r.v || '(no vendor)'];
    if (g === 'year') return [d ? d.slice(0, 4) : '(no date)'];
    if (g === 'month') return [d ? d.slice(0, 7) : '(no date)'];
    return r.us && r.us.length ? r.us : ['(no units)'];
  }
  function glabel(g, k) { return g === 'month' && /^\d{4}-\d{2}$/.test(k) ? MON[+k.slice(5) - 1] + ' ' + k.slice(0, 4) : k; }
  function isColl(p, g) { return p in COLL ? COLL[p] : g === 'year'; }   // years start folded until opened
  function groupHtml(list, lvl, path) {
    if (lvl >= GROUPS.length) return list.map(rowHtml).join('');
    var g = GROUPS[lvl], map = {}, keys = [];
    list.forEach(function (r) { gkeys(r, g).forEach(function (k) { if (!map[k]) { map[k] = []; keys.push(k); } map[k].push(r); }); });   // groups follow the column sort (order of first appearance)
    if (g === 'unit' || g === 'vendor') {   // units and vendors list in order (units as numbers, no units last); the other levels follow the column sort
      var dir = g === 'vendor' && state.key === 'v' ? state.dir : 1;
      keys.sort(function (x, y) { var nx = /^\(/.test(x), ny = /^\(/.test(y); if (nx !== ny) return nx ? 1 : -1; return String(x).localeCompare(String(y), undefined, {numeric: true}) * dir; });
    }
    var money_ = GROUPS.indexOf('unit') < 0;
    return keys.map(function (k) {
      var items = map[k], p = path + '|' + g + ':' + k, coll = isColl(p, g), sum = 0, nc = 0;
      items.forEach(function (r) { if (r.t) sum += r.t; if (r.st === 'No cost') nc++; });
      var h = '<tr class="grp' + (coll ? ' coll' : '') + '" data-p="' + esc(p) + '" style="--lvl:' + lvl + '"><td colspan="15"><span class="gl">' + GLABEL[g] + '</span> ' + esc(glabel(g, k)) +
        ' <span class="gc">' + items.length + ' invoice' + (items.length === 1 ? '' : 's') + (nc ? ' &middot; ' + nc + ' no cost' : '') + (money_ ? ' &middot; ' + money(sum) : '') + '</span></td></tr>';
      return h + (coll ? '' : groupHtml(items, lvl + 1, p));
    }).join('');
  }
  function paintGroups() {
    document.querySelectorAll('#grpSeg button').forEach(function (x) {
      var g = x.dataset.g, n = GROUPS.indexOf(g);
      x.classList.toggle('active', g === '' ? !GROUPS.length : n >= 0);
      if (g) x.textContent = LBL[g] + (n >= 0 && GROUPS.length > 1 ? ' ' + (n + 1) : '');
    });
    $('foldBtns').style.display = 'inline-flex';
  }
  function draw() {
    var base = filtered(true), sf = $('fS').value;   // the tiles count every status, so they stay put when one is chosen
    var rows = sortRows(filtered(), state.key, state.dir, state.key === 'st' ? function (r) { return RANK[r.st] != null ? RANK[r.st] : 3; } : null);
    if (state.key === 'st') rows.sort(function (a, b) { var x = RANK[a.st] != null ? RANK[a.st] : 3, y = RANK[b.st] != null ? RANK[b.st] : 3; return (x - y) * state.dir || (b.l || '').localeCompare(a.l || ''); });
    var nc = 0, ck = 0, tot = 0, units = 0;
    base.forEach(function (r) { if (r.st === 'No cost') nc++; if (r.st === 'Check') ck++; });
    rows.forEach(function (r) { if (r.t) tot += r.t; units += r.u; });
    $('stats').innerHTML = stat('Invoices', base.length, 0, '', sf === '') + stat('No cost yet', nc, nc, 'No cost', sf === 'No cost') + stat('Check', ck, ck, 'Check', sf === 'Check') + stat('Units washed', units.toLocaleString()) + stat('Total cost', money(tot));
    view = rows; drawn = {};
    $('tbl').tBodies[0].innerHTML = GROUPS.length ? groupHtml(rows, 0, '') : rows.map(rowHtml).join('');
    $('grpNote').textContent = GROUPS.indexOf('unit') >= 0 ? 'An invoice is listed under each unit on it, so group counts overlap.' : '';
    $('empty').style.display = rows.length ? 'none' : 'block';
    paintHead($('tbl'), state);
    Object.keys(OPEN).forEach(function (k) { if (OPEN[k]) loadDetail(k); });
  }
  var byKey = {}; ALL.forEach(function (r) { byKey[ikey(r)] = r; });
  function r2(x) { return Math.round((x + 1e-9) * 100) / 100; }
  function loadDetail(k) {
    var r = byKey[k], cell = document.querySelector('tr.det[data-d="' + CSS.escape(k) + '"] > td'); if (!cell) return;
    OPEN[k] = 'loading';
    api('GET', {action: 'invoice', vendor: r.v, number: r.n}).then(function (j) {
      if (!j.success) { cell.innerHTML = '<span class="bad">' + esc(j.error) + '</span>'; OPEN[k] = true; return; }
      OPEN[k] = 'done'; renderDetail(cell, r, j.invoice, j.lines);
    });
  }
  function renderDetail(cell, r, inv, lines) {
    var has = inv.CostSource != null && inv.CostSource !== '';
    var amount = has ? inv.Amount : '', fuel = has ? inv.FuelSurcharge : '', tax = has ? inv.Tax : '', total = has ? inv.Total : '';
    var f = function (v) { return v === '' || v == null ? '' : (+v).toFixed(2); };
    var h = '<div class="cost">' +
      '<label>Invoice date<input type="date" id="cDate" value="' + esc(inv.InvoiceDate || '') + '"></label>' +
      '<label>Units<input id="cUnits" inputmode="numeric" style="width:60px" value="' + lines.length + '" title="How many units the amount is for; the price each is worked out from it"></label>' +
      '<label>Amount (washes)<input id="cAmt" inputmode="decimal" value="' + f(amount) + '" placeholder="0.00"></label>' +
      '<span class="hint" id="cEach"></span>' +
      (r.re != null ? '<span class="hint">Rate expected ' + money(r.re) + (r.rd != null ? ' (difference ' + money(r.rd) + ')' : '') + '</span>' : '') +
      '<label>Fuel surcharge<input id="cFuel" inputmode="decimal" value="' + f(fuel) + '" placeholder="0.00"></label>' +
      '<label>Tax (HST 13%)<input id="cTax" inputmode="decimal" value="' + f(tax) + '" placeholder="0.00"></label>' +
      '<label>Total<input id="cTot" inputmode="decimal" value="' + f(total) + '" placeholder="0.00"></label>' +
      '<label>Notes<input class="w2" id="cNotes" maxlength="500" value="' + esc(inv.Notes || '') + '"></label>' +
      '<button type="button" class="btn primary" id="cSave">Save cost</button><span class="msg" id="cMsg"></span></div>' +
      '<div class="muted" style="font-size:11.5px;margin-bottom:10px">' + (has ? 'Cost ' + esc(inv.CostSource || '') + (inv.CostEnteredBy ? ' by ' + esc(inv.CostEnteredBy) : '') + (inv.CostEnteredOn ? ' on ' + fdate(inv.CostEnteredOn) : '') + '. ' : 'No cost entered yet. ') +
      'Tax fills in at 13% of amount plus fuel and the total adds them up; type over either one if the invoice differs. Saving confirms the cost, so an amount that differs from the vendor rates no longer shows Check.' + (inv.SourceFile ? ' First listed on ' + esc(inv.SourceFile) + '.' : '') + '</div>';
    h += '<table class="sub"><thead><tr><th title="Tick units to remove from this invoice"></th><th>Unit</th><th>Type</th><th>Wash date</th><th>Split</th><th class="n">Wash</th><th class="n">Fuel</th><th class="n">Tax</th><th class="n">Share of total</th></tr></thead><tbody>' +
      lines.map(function (l) { return '<tr><td><input type="checkbox" class="lnX" data-id="' + esc(l.id) + '"></td><td>' + esc(l.unit) + '</td><td>' + esc(l.rc || l.atype) + '</td><td>' + fdate(l.d) + '</td><td>' + esc(l.sm) + '</td><td class="n wa" data-id="' + esc(l.id) + '" data-v="' + (l.wa == null ? '' : (+l.wa).toFixed(2)) + '">' + money(l.wa) + '</td><td class="n">' + money(l.fs) + '</td><td class="n">' + money(l.tx) + '</td><td class="n">' + money(l.t) + '</td></tr>'; }).join('') +
      '</tbody></table><p style="margin:8px 0 0"><button type="button" class="btn" id="amEdit" title="Type the wash amount for each unit instead of the even split">Set amounts by unit</button> <span id="amBar" style="display:none"><button type="button" class="btn primary" id="amSave">Save amounts</button> <button type="button" class="btn" id="amEven" title="Clear the typed amounts and split the invoice automatically again">Back to the automatic split</button> <button type="button" class="btn" id="amCancel">Cancel</button> <span id="amSum" class="hint"></span></span> <span style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap;margin-right:14px">Add unit <select id="auT" title="Used only when the unit is not on the Vehicle or Trailer Assets list" style="width:auto;padding:4px 6px"><option>Truck</option><option>Trailer</option></select><input id="auU" maxlength="10" placeholder="Unit #" style="width:80px;padding:4px 6px"><input type="date" id="auD" value="' + esc((lines.length ? String(lines[0].d || '').slice(0, 10) : '')) + '" style="width:auto;padding:4px 6px"><button type="button" class="btn" id="auGo">Add</button></span><button type="button" class="btn" id="lnDel" disabled>Remove ticked units</button><span class="msg" id="lnMsg"></span> <button type="button" class="btn" id="invDel" style="float:right;color:#8e2c27;border-color:#e3b9b6">Delete invoice</button></p>';
    cell.innerHTML = h;
    cell.querySelector('#invDel').addEventListener('click', function () {
      var hasCost = inv.CostSource != null && inv.CostSource !== '';
      if (!window.confirm('Delete invoice ' + r.n + ' for ' + r.v + '? This removes the invoice and its ' + lines.length + ' unit' + (lines.length === 1 ? '' : 's') + (hasCost ? ' and the cost entered on it' : '') + '. It cannot be undone here, and uploading a wash log that lists the units again would create it again.')) return;
      var m = cell.querySelector('#lnMsg'); m.className = 'msg'; m.textContent = 'Deleting…';
      api('POST', {action: 'deleteInvoice', vendor: r.v, number: r.n}).then(function (j) {
        if (!j.success) { m.textContent = j.error || 'Not deleted'; return; }
        var i = ALL.indexOf(r); if (i >= 0) ALL.splice(i, 1); delete byKey[ikey(r)]; delete OPEN[ikey(r)]; draw();
      });
    });
    cell.querySelector('#auGo').addEventListener('click', function () {
      var m = cell.querySelector('#lnMsg'), u = cell.querySelector('#auU').value.trim().toUpperCase(), d = cell.querySelector('#auD').value; m.className = 'msg';
      if (!/^[0-9A-Z\-]{1,10}$/.test(u)) { m.textContent = 'Enter the unit number'; return; }
      if (!d) { m.textContent = 'Enter the wash date'; return; }
      m.textContent = 'Adding…';
      unitTypes([u]).then(function (ty) {   // the asset list decides truck or trailer; the picker is only used when the unit is not on it
        var t = ty[u] && ty[u].type ? ty[u].type : cell.querySelector('#auT').value;
        return api('POST', {action: 'addUnits', vendor: r.v, number: r.n, units: JSON.stringify([{t: t, u: u, d: d}])});
      }).then(function (j) {
        if (!j.success) { m.textContent = j.error || 'Not added'; return; }
        if (!j.added) { m.textContent = 'That unit is already on this invoice for that date'; return; }
        saveView(ikey(r));
        location.reload();
      });
    });
    cell.querySelector('table.sub').addEventListener('change', function () { var n = cell.querySelectorAll('.lnX:checked').length; var b = cell.querySelector('#lnDel'); b.disabled = !n; b.textContent = n ? 'Remove ' + n + ' ticked unit' + (n === 1 ? '' : 's') : 'Remove ticked units'; });
    cell.querySelector('#lnDel').addEventListener('click', function () {
      var ids = [], us = []; cell.querySelectorAll('.lnX:checked').forEach(function (c) { ids.push(c.dataset.id); });
      if (!ids.length) return;
      if (!window.confirm('Remove ' + ids.length + ' unit' + (ids.length === 1 ? '' : 's') + ' from invoice ' + r.n + '? The invoice cost is not changed.')) return;
      var m = cell.querySelector('#lnMsg'); m.className = 'msg'; m.textContent = 'Removing…';
      api('POST', {action: 'deleteLines', vendor: r.v, number: r.n, ids: JSON.stringify(ids)}).then(function (j) {
        if (!j.success) { m.textContent = j.error || 'Not removed'; return; }
        var gone = {}; ids.forEach(function (i) { gone[i] = 1; });
        var keep = lines.filter(function (l) { return !gone[String(l.id)]; }); keep.forEach(function (l) { us.push(String(l.unit).trim()); });
        if (j.row) { j.row.us = us.filter(function (x, i) { return us.indexOf(x) === i; }); var i2 = ALL.indexOf(r); ALL[i2] = j.row; byKey[ikey(r)] = j.row; }
        OPEN[ikey(r)] = true; draw();
      });
    });
    (function () {   // type each unit's wash amount instead of the even split; the units you have not typed take up the rest evenly
      var q = function (s) { return cell.querySelector(s); }, m = q('#lnMsg'), edited = {}, total = inv.Amount == null || inv.Amount === '' ? null : Math.round(parseFloat(inv.Amount) * 100) / 100;
      var cells = function () { return Array.prototype.slice.call(cell.querySelectorAll('td.wa')); };
      function sum() { var s = 0; cells().forEach(function (c) { s += parseFloat(c.querySelector('input').value) || 0; }); return Math.round(s * 100) / 100; }
      function show() { var s = sum(), d = Math.round((total - s) * 100) / 100; q('#amSum').textContent = 'Units add up to ' + money(s) + ' of ' + money(total) + (Math.abs(d) < 0.005 ? '.' : ' (' + (d > 0 ? money(d) + ' left' : money(-d) + ' over') + ').'); }
      function spread() {   // the units not typed share what is left of the amount; the last takes the rounding
        var typed = 0, free = []; cells().forEach(function (c) { var i = c.querySelector('input'); if (edited[c.dataset.id]) typed += parseFloat(i.value) || 0; else free.push(i); });
        var rest = Math.round((total - typed) * 100) / 100; if (!free.length) return;
        var each = Math.floor(rest / free.length * 100) / 100, used = 0;
        free.forEach(function (i, k) { var v = k === free.length - 1 ? Math.round((rest - used) * 100) / 100 : each; used += v; i.value = v.toFixed(2); });
      }
      function reload() { api('GET', {action: 'invoice', vendor: r.v, number: r.n}).then(function (j) { if (j.success) renderDetail(cell, r, j.invoice, j.lines); }); }
      function save(map, msg) {
        m.className = 'msg'; m.textContent = 'Saving…';
        api('POST', {action: 'setAmounts', vendor: r.v, number: r.n, amounts: JSON.stringify(map)}).then(function (j) { if (!j.success) { m.textContent = j.error || 'Not saved'; return; } reload(); });
      }
      q('#amEdit').addEventListener('click', function () {
        if (total === null) { m.className = 'msg'; m.textContent = 'Save the invoice amount first'; return; }
        cells().forEach(function (c) { c.innerHTML = '<input type="text" inputmode="decimal" style="width:84px;text-align:right;padding:3px 6px" value="' + esc(c.dataset.v) + '">'; });
        q('#amEdit').style.display = 'none'; q('#amBar').style.display = ''; edited = {}; show();
      });
      cell.addEventListener('input', function (e) {
        var c = e.target.closest && e.target.closest('td.wa'); if (!c) return;
        edited[c.dataset.id] = true; spread(); show();
      });
      q('#amCancel').addEventListener('click', function () { renderDetail(cell, r, inv, lines); });
      q('#amSave').addEventListener('click', function () {
        var map = {}; cells().forEach(function (c) { map[c.dataset.id] = c.querySelector('input').value; });
        if (Math.abs(sum() - total) > 0.005) { m.className = 'msg'; m.textContent = 'The unit amounts must add up to ' + money(total); return; }
        save(map);
      });
      q('#amEven').addEventListener('click', function () { save({}); });
    })();
    var dirtyTax = has, dirtyTot = has;
    var num = function (id) { var v = parseFloat(String(cell.querySelector('#' + id).value).replace(/[$,\s]/g, '')); return isNaN(v) ? 0 : v; };
    function calc(from) {
      if (from === 'tax') dirtyTax = true; if (from === 'tot') dirtyTot = true;
      if (!dirtyTax) cell.querySelector('#cTax').value = r2((num('cAmt') + num('cFuel')) * 0.13).toFixed(2);
      if (!dirtyTot) cell.querySelector('#cTot').value = r2(num('cAmt') + num('cFuel') + num('cTax')).toFixed(2);
    }
    function each() { var n = parseInt(cell.querySelector('#cUnits').value, 10), a = num('cAmt'), e = cell.querySelector('#cEach');
      e.textContent = n > 0 && a > 0 ? n + ' units, ' + money(a) + ' = ' + money(r2(a / n)) + ' each' : ''; }
    cell.querySelector('#cUnits').addEventListener('input', each); cell.querySelector('#cAmt').addEventListener('input', each); each();
    (function () {   // a blank invoice date and amount are filled in from the units: the last wash date, and the vendor rates added up
      var q = function (id) { return cell.querySelector('#' + id); }, did = [];
      if (!q('cDate').value && (r.l || r.f)) { q('cDate').value = r.l || r.f; did.push('date'); }
      if (String(q('cAmt').value).trim() === '' && r.re != null) {
        q('cAmt').value = (+r.re).toFixed(2); did.push('amount');
        if (String(q('cTax').value).trim() === '') dirtyTax = false; if (String(q('cTot').value).trim() === '') dirtyTot = false;
        calc(); each();
      }
      if (did.length) { var m = q('cMsg'); m.className = 'msg'; m.textContent = 'The ' + did.join(' and ') + ' came from the units (last wash date, vendor rates). Check against the invoice, adjust and Save.'; }
    })();
    cell.querySelector('#cAmt').addEventListener('input', function () { dirtyTax = false; dirtyTot = false; calc(); });   // a new amount or fuel surcharge re-works the tax and total, even on a saved cost
    cell.querySelector('#cFuel').addEventListener('input', function () { dirtyTax = false; dirtyTot = false; calc(); });
    cell.querySelector('#cTax').addEventListener('input', function () { dirtyTax = true; dirtyTot = false; calc(); });   // typing the tax re-works the total
    cell.querySelector('#cTot').addEventListener('input', function () { dirtyTot = true; });
    cell.querySelector('#cSave').addEventListener('click', function () {
      var msg = cell.querySelector('#cMsg'), v = function (id) { return cell.querySelector('#' + id).value; };
      if (String(v('cAmt')).trim() === '') { msg.className = 'msg'; msg.textContent = 'Enter the amount'; return; }
      msg.className = 'msg'; msg.textContent = 'Saving…';
      api('POST', {action: 'setCost', vendor: r.v, number: r.n, date: v('cDate'), amount: v('cAmt'), fuel: v('cFuel'), tax: v('cTax'), total: v('cTot'), notes: v('cNotes')}).then(function (j) {
        if (!j.success) { msg.textContent = j.error || 'Not saved'; return; }
        if (j.row) { j.row.us = r.us; var i = ALL.indexOf(r); ALL[i] = j.row; byKey[k(r)] = j.row; }   // keep the unit list the By Unit grouping uses
        msg.className = 'msg ok'; msg.textContent = 'Saved';
        setTimeout(function () { delete OPEN[ikey(r)]; draw(); }, 400);   // the saved invoice folds up
      });
    });
    function k(x) { return ikey(x); }
  }
  $('tbl').tBodies[0].addEventListener('click', function (e) {
    var gr = e.target.closest('tr.grp');
    if (gr) { var gp = gr.dataset.p, gg = gp.slice(gp.lastIndexOf('|') + 1).split(':')[0]; COLL[gp] = !isColl(gp, gg); draw(); return; }
    var tr = e.target.closest('tr.inv'); if (!tr) return;
    var k = tr.dataset.k; if (OPEN[k]) delete OPEN[k]; else OPEN[k] = true; draw();
  });
  $('grpSeg').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-g]'); if (!b) return;
    var g = b.dataset.g, i = GROUPS.indexOf(g);
    if (g === '') GROUPS = []; else if (i >= 0) GROUPS.splice(i, 1); else GROUPS.push(g);
    COLL = {}; paintGroups(); draw();
  });
  function setFold(fold) {   // fold(level) -> true to fold that level; writes an explicit state for every group so the year default no longer applies
    COLL = {};
    (function walk(list, lvl, path) { if (lvl >= GROUPS.length) return; var g = GROUPS[lvl], m = {};
      list.forEach(function (r) { gkeys(r, g).forEach(function (k) { (m[k] = m[k] || []).push(r); }); });
      Object.keys(m).forEach(function (k) { var p = path + '|' + g + ':' + k; COLL[p] = fold(lvl); walk(m[k], lvl + 1, p); }); })(view, 0, '');
    draw();
  }
  function fuelCands() {   // the total less amount and tax is a fuel surcharge that explains the tax as 13%
    var v = $('fV').value, out = [];
    ALL.forEach(function (r) { if (v && r.v !== v) return; if (r.a == null || r.t == null || r.tx == null || (+r.fs || 0) > 0.005) return;
      var f = Math.round((r.t - r.a - r.tx) * 100) / 100; if (f < 0.05 || Math.abs(r.tx - Math.round((r.a + f) * 13) / 100) > 0.05) return; out.push({r: r, f: f}); });
    return out;
  }
  $('addBtn').addEventListener('click', function () { var b = $('addBox'); b.style.display = b.style.display === 'none' ? '' : 'none'; if (b.style.display === '') $('aV').focus(); });
  var HST = 0.13;   // Ontario HST; the tax and total fill in from the amount until you type over them
  function num0(id) { return parseFloat(String($(id).value).replace(/[$,\s]/g, '')) || 0; }
  function aCalc(src) {
    if (src === 'aT') $('aT').dataset.m = $('aT').value.trim() === '' ? '' : '1';
    if (src === 'aTot') $('aTot').dataset.m = $('aTot').value.trim() === '' ? '' : '1';
    if (src === 'aA' || src === 'aF') { if (!$('aT').dataset.m) $('aT').value = ($('aA').value.trim() === '' && $('aF').value.trim() === '') ? '' : ((num0('aA') + num0('aF')) * HST).toFixed(2); }
    if (src !== 'aTot' && !$('aTot').dataset.m) $('aTot').value = ($('aA').value.trim() === '') ? '' : (num0('aA') + num0('aF') + num0('aT')).toFixed(2);
  }
  ['aA', 'aF', 'aT', 'aTot'].forEach(function (id) { $(id).addEventListener('input', function () { aCalc(id); }); });
  var typeErr = '';
  function unitTypes(us) {   // truck or trailer for each unit from the asset lists: {unit: {type}}; empty when the list cannot be read
    var seen = {}; us.forEach(function (u) { seen[u] = 1; });
    if (!Object.keys(seen).length) return Promise.resolve({});
    return api('GET', {action: 'unitTypes', units: Object.keys(seen).join(',')}).then(function (j) { typeErr = j.success ? (j.err || '') : (j.error || 'The asset lists could not be read'); return j.success && j.types ? j.types : {}; });
  }
  $('aD').addEventListener('change', function () { if (/^\d{4}-/.test(this.value)) { $('aY').value = this.value.slice(0, 4); $('aY').dataset.m = ''; } });   // the lines are in the invoice's year
  $('aY').addEventListener('input', function () { this.dataset.m = '1'; });
  $('aX').addEventListener('click', function () { $('addBox').style.display = 'none'; });
  $('aGo').addEventListener('click', function () {
    var m = $('aMsg'); m.className = 'msg'; m.textContent = '';
    var vend = $('aV').value, num = $('aN').value.trim();
    if (!vend || !num) { m.textContent = 'Choose the vendor and enter the invoice number'; return; }
    if (/^\d{4}-/.test($('aD').value) && !$('aY').dataset.m) $('aY').value = $('aD').value.slice(0, 4);
    var r = hwParse({lines: $('aL').value, num: num, date: $('aD').value, year: $('aY').value, sub: $('aA').value, tax: $('aT').value, tot: $('aTot').value});
    if (r.bad.length) { m.textContent = 'Could not read: ' + r.bad.slice(0, 2).join(' | '); return; }
    var p = r.parsed, amt = $('aA').value.trim() !== '' ? $('aA').value : (p.subtotal !== null ? String(p.subtotal) : '');
    if (amt === '') { m.textContent = 'Enter the amount'; return; }
    if ($('aA').value.trim() === '') { $('aA').value = amt; aCalc('aA'); }   // the amount came from the typed lines
    var fuel = $('aF').value.trim(), tax = $('aT').value.trim(), tot = $('aTot').value.trim();
    if (tot === '') tot = ((+String(amt).replace(/,/g, '') || 0) + (+fuel.replace(/,/g, '') || 0) + (+tax.replace(/,/g, '') || 0)).toFixed(2);
    var us = []; p.rows.forEach(function (rw) { rw.units.forEach(function (u) { us.push({t: rw.assetType, u: u, d: rw.date}); }); });
    var post = {action: 'importCost', mode: 'new', src: 'Keyed', vendor: vend, number: num, date: $('aD').value, amount: amt, fuel: fuel, tax: tax, total: tot, notes: $('aNo').value};
    m.textContent = 'Checking the units…';
    unitTypes(us.map(function (x) { return x.u; })).then(function (ty) {
      var nf = [], tr = [];
      us.forEach(function (x) { if (ty[x.u]) { if (ty[x.u].type) { if (ty[x.u].type !== x.t) tr.push(x.u); x.t = ty[x.u].type; } } else nf.push(x.u); });   // the asset list decides; a unit not on it keeps what was typed (t = trailer)
      if (us.length) { post.addLines = '1'; post.washDate = p.serviceDates[p.serviceDates.length - 1]; post.units = JSON.stringify(us); post.file = 'Keyed by hand'; }
      m.textContent = 'Saving…';
      return api('POST', post).then(function (j) {
        if (!j.success) { m.textContent = j.error || 'Not saved'; return; }
        m.textContent = 'Saved' + (j.linesAdded ? ' (' + j.linesAdded + ' wash record' + (j.linesAdded === 1 ? '' : 's') + ' created)' : '') + (typeErr ? '. The asset lists could not be read (' + typeErr + '), so units were entered as typed' : nf.length ? '. Not on the Vehicle or Trailer asset list, so entered as typed: ' + nf.join(', ') : '') + '. Reloading…';
        saveView(vend + '|' + num); setTimeout(function () { location.reload(); }, nf.length || typeErr ? 6000 : 600);
      });
    });
  });
  $('fuelBtn').addEventListener('click', function () {
    var c = fuelCands(), box = $('fuelOut');
    if (!c.length) { box.innerHTML = '<div class="okbox">No invoices found with a fuel surcharge missing' + ($('fV').value ? ' for this vendor' : '') + '.</div>'; return; }
    box.innerHTML = '<div class="impcard" style="max-width:none"><h3>Fuel surcharge missing on ' + c.length + ' invoice' + (c.length === 1 ? '' : 's') + '</h3><p class="note" style="margin-top:0">On these the total is more than amount plus tax, and the tax is 13% of amount plus the difference, so the difference is a fuel surcharge that was never saved. Untick any you do not want changed.</p>' +
      '<table class="sub"><thead><tr><th></th><th>Vendor</th><th>Invoice #</th><th class="n">Amount</th><th class="n">Tax</th><th class="n">Total</th><th class="n">Fuel to add</th></tr></thead><tbody>' +
      c.map(function (x, i) { return '<tr><td><input type="checkbox" data-i="' + i + '" checked></td><td>' + esc(x.r.v) + '</td><td>' + esc(x.r.n) + '</td><td class="n">' + money(x.r.a) + '</td><td class="n">' + money(x.r.tx) + '</td><td class="n">' + money(x.r.t) + '</td><td class="n"><b>' + money(x.f) + '</b></td></tr>'; }).join('') +
      '</tbody></table><p style="margin:10px 0 0"><button type="button" class="btn primary" id="fuelGo">Add fuel to ticked invoices</button> <button type="button" class="btn" id="fuelX">Close</button><span class="msg" id="fuelMsg"></span></p></div>';
    $('fuelX').addEventListener('click', function () { box.innerHTML = ''; });
    $('fuelGo').addEventListener('click', function () {
      var items = []; box.querySelectorAll('input[data-i]:checked').forEach(function (k) { var x = c[+k.dataset.i]; items.push({v: x.r.v, n: x.r.n}); });
      if (!items.length) { $('fuelMsg').textContent = 'Tick at least one'; return; }
      $('fuelMsg').textContent = 'Saving…';
      api('POST', {action: 'fixFuel', items: JSON.stringify(items)}).then(function (j) { if (j.success) { $('fuelMsg').textContent = j.fixed + ' fixed' + (j.skipped ? ', ' + j.skipped + ' skipped' : '') + '. Reloading…'; setTimeout(function () { location.reload(); }, 900); } else $('fuelMsg').textContent = j.error || 'Not saved'; });
    });
  });
  $('expandAllBtn').addEventListener('click', function () {   // opens every group and the invoices listed (the first 40, each one is read from the server)
    if (GROUPS.length) setFold(function () { return false; });
    view.slice(0, 40).forEach(function (r) { OPEN[ikey(r)] = true; }); draw();
    $('grpNote').textContent = view.length > 40 ? 'Opened the first 40 of ' + view.length + ' invoices; filter to see the rest.' : '';
  });
  $('collapseAllBtn').addEventListener('click', function () {
    OPEN = {}; if (GROUPS.length) setFold(function (lvl) { return lvl === 0; }); else draw();
  });
  headSort($('tbl'), state, draw);
  $('fV').addEventListener('change', draw); $('fS').addEventListener('change', draw); wireDates('fDR', 'fDF', 'fDT', draw); $('fQ').addEventListener('input', draw);
  $('stats').addEventListener('click', function (e) { var t = e.target.closest('.stat.tile'); if (!t) return; var f = t.getAttribute('data-f'); $('fS').value = (f && $('fS').value === f) ? '' : f; draw(); });   // a stat tile sets the Cost status filter (click the lit one to clear)
  (function () {   // arriving from the Vendors tab: show only that vendor
    var pv = new URLSearchParams(location.search).get('vendor');
    if (pv) { var opt = Array.prototype.filter.call($('fV').options, function (x) { return x.value === pv; })[0]; if (opt) $('fV').value = pv; else $('fQ').value = pv; }
  })();
  try {   // put the view back as it was before the reload
    var wv = sessionStorage.getItem('washView');
    if (wv) {
      sessionStorage.removeItem('washView'); wv = JSON.parse(wv);
      Object.keys(wv.f || {}).forEach(function (id) { if ($(id)) $(id).value = wv.f[id]; });
      GROUPS = wv.g || []; COLL = wv.c || {}; if (wv.s) Object.assign(state, wv.s); OPEN = wv.o || {}; paintGroups();
      if (wv.y) setTimeout(function () { window.scrollTo(0, wv.y); }, 400);
    }
  } catch (e) { }
  (function () {   // arriving from Cost analysis: find that invoice and open it
    var q = new URLSearchParams(location.search), pi = q.get('invoice'), pv = q.get('vendor');
    if (!pi) return;
    $('fQ').value = pi;
    var hit = ALL.filter(function (x) { return String(x.n) === pi && (!pv || x.v === pv); })[0];
    if (hit) OPEN[ikey(hit)] = true;
  })();
  draw();
<?php elseif (!$loadError && $tab === 'ven'): ?>
  var HAS_STYLE = <?= $hasStyle ? 'true' : 'false' ?>, STYLES = <?= json_encode(array_map(function ($t) { return preg_replace('/\s*\(.*$/', '', preg_replace('/:.*$/', '', $t)); }, wash_invoice_styles()), $J) ?>, HAS_BUNK = <?= $hasBunk ? 'true' : 'false' ?>, V = <?= json_encode($vendors, $J) ?>, vstate = {key: 'VendorName', dir: 1}, cur = null;
  var VNC = false;
  function vfiltered() { var s = $('vS').value, q = $('vQ').value.trim().toLowerCase();
    return V.filter(function (r) { if (s !== '' && String(+r.Active) !== s) return false; if (VNC && !(+r.NoCost > 0)) return false; if (q && [r.VendorName, r.City, r.ContactName, r.Email].join(' ').toLowerCase().indexOf(q) < 0) return false; return true; }); }
  function vdraw() {
    var rows = sortRows(vfiltered().map(function (r) { var o = Object.assign({}, r); o.TruckRate = o.TruckRate === null ? null : +o.TruckRate; o.BunkRate = o.BunkRate === null ? null : +o.BunkRate; o.TrailerRate = o.TrailerRate === null ? null : +o.TrailerRate; o.Invoices = +o.Invoices; o.NoCost = +o.NoCost; return o; }), vstate.key, vstate.dir);
    var nc = 0; rows.forEach(function (r) { nc += r.NoCost; });
    $('stats').innerHTML = stat('Vendors', rows.length, 0, '', !VNC) + stat('Invoices', rows.reduce(function (a, r) { return a + r.Invoices; }, 0).toLocaleString()) + stat('No cost yet', nc, nc, 'nc', VNC);
    $('tbl').tBodies[0].innerHTML = rows.map(function (r) {
      return '<tr class="ven" data-id="' + r.VendorID + '"><td>' + esc(r.VendorName) + ' <a class="vinv" href="?tab=inv&amp;vendor=' + encodeURIComponent(r.VendorName) + '" title="Show this vendor\'s invoices" style="margin-left:8px;font-size:11.5px;white-space:nowrap">Invoices &raquo;</a></td><td>' + esc(r.City) + '</td><td>' + esc(r.ContactName) + '</td><td>' + esc(fmtPhone(r.Phone) || r.Phone) + '</td><td class="n">' + money(r.TruckRate) + '</td><td class="n">' + money(r.BunkRate) + '</td><td class="n">' + money(r.TrailerRate) + '</td><td>' + esc(STYLES[r.InvoiceStyle] || '') + '</td>' +
        '<td class="n">' + r.Invoices + '</td><td class="n' + (r.NoCost ? ' bad' : '') + '">' + r.NoCost + '</td><td><span class="st ' + (+r.Active ? 'ok' : 'off') + '">' + (+r.Active ? 'Active' : 'Inactive') + '</span></td></tr>';
    }).join('');
    $('empty').style.display = rows.length ? 'none' : 'block'; paintHead($('tbl'), vstate);
  }
  function fmtPhone(v) { var d = String(v || '').replace(/\D/g, ''); if (d.length === 11 && d.charAt(0) === '1') d = d.slice(1); d = d.slice(0, 10);
    return d.length > 6 ? d.slice(0, 3) + '-' + d.slice(3, 6) + '-' + d.slice(6) : d.length > 3 ? d.slice(0, 3) + '-' + d.slice(3) : d; }
  function fmtPostal(v) { var c = String(v || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6); return c.length > 3 ? c.slice(0, 3) + ' ' + c.slice(3) : c; }
  function fmtRate(v) { v = String(v || '').replace(/[^0-9.]/g, ''); var n = parseFloat(v); return v === '' || isNaN(n) ? '' : n.toFixed(2); }
  $('dPhone').addEventListener('input', function () { this.value = fmtPhone(this.value); });
  $('dPost').addEventListener('input', function () { this.value = fmtPostal(this.value); });
  ['dTruck', 'dBunk', 'dTrailer'].forEach(function (id) { $(id).addEventListener('blur', function () { this.value = fmtRate(this.value); }); });
  function setProv(p) {   // a province already stored in another form is kept as an extra choice until changed
    var sel = $('dProv'); Array.prototype.slice.call(sel.options).forEach(function (o) { if (o.dataset.extra) sel.removeChild(o); });
    p = String(p || '').trim(); if (p && !Array.prototype.some.call(sel.options, function (o) { return o.value === p; })) { var o = document.createElement('option'); o.value = p; o.textContent = p; o.dataset.extra = '1'; sel.appendChild(o); }
    sel.value = p;
  }
  function openDrawer(r) {
    cur = r; var nw = !r;
    $('dTitle').textContent = nw ? 'Add vendor' : r.VendorName; r = r || {Active: 1};
    $('dName').value = r.VendorName || ''; $('dA1').value = r.Address1 || ''; $('dA2').value = r.Address2 || ''; $('dCity').value = r.City || ''; setProv(r.Province);
    $('dPost').value = fmtPostal(r.PostalCode); $('dPhone').value = fmtPhone(r.Phone); $('dContact').value = r.ContactName || ''; $('dEmail').value = r.Email || '';
    $('dTruck').value = r.TruckRate != null ? (+r.TruckRate).toFixed(2) : ''; $('dTrailer').value = r.TrailerRate != null ? (+r.TrailerRate).toFixed(2) : '';
    $('dBunk').value = r.BunkRate != null ? (+r.BunkRate).toFixed(2) : ''; $('dBunkRow').style.display = HAS_BUNK ? '' : 'none'; $('dStyle').value = r.InvoiceStyle || ''; $('dStyleRow').style.display = HAS_STYLE ? '' : 'none';
    $('dTruck').disabled = +r.HistTruck > 0; $('dBunk').disabled = +r.HistBunk > 0; $('dTrailer').disabled = +r.HistTrailer > 0; $('dRateNote').style.display = (+r.HistTruck + +r.HistBunk + +r.HistTrailer) > 0 ? '' : 'none';
    $('dActive').value = +r.Active ? '1' : '0'; $('dNotes').value = r.Notes || ''; $('dMsg').textContent = ''; $('mMsg').textContent = '';
    $('mergeBox').style.display = nw ? 'none' : '';
    $('dMerge').innerHTML = '<option value="">Choose a vendor&hellip;</option>' + V.filter(function (x) { return !r.VendorID || x.VendorID !== r.VendorID; }).map(function (x) { return '<option value="' + x.VendorID + '">' + esc(x.VendorName) + '</option>'; }).join('');
    $('drawer').hidden = false; $('shade').hidden = false; $('dName').focus();
  }
  function closeDrawer() { $('drawer').hidden = true; $('shade').hidden = true; }
  $('tbl').tBodies[0].addEventListener('click', function (e) { if (e.target.closest('a.vinv')) return; var tr = e.target.closest('tr.ven'); if (!tr) return; openDrawer(V.filter(function (x) { return String(x.VendorID) === tr.dataset.id; })[0]); });
  $('addV').addEventListener('click', function () { openDrawer(null); });
  $('dClose').addEventListener('click', closeDrawer); $('dCancel').addEventListener('click', closeDrawer); $('shade').addEventListener('click', closeDrawer);
  $('dSave').addEventListener('click', function () {
    var v = function (id) { return $(id).value; };
    if (v('dName').trim() === '') { $('dMsg').textContent = 'Enter the vendor name'; return; }
    if (v('dPost') !== '' && !/^[A-Z]\d[A-Z] \d[A-Z]\d$/.test(v('dPost'))) { $('dMsg').textContent = 'Enter the postal code like A1A 1A1'; return; }
    if (v('dPhone') !== '' && !/^\d{3}-\d{3}-\d{4}$/.test(v('dPhone'))) { $('dMsg').textContent = 'Enter the phone number like 519-555-1234'; return; }
    $('dMsg').textContent = 'Saving…';
    api('POST', {action: 'saveVendor', id: cur ? cur.VendorID : '', name: v('dName'), address1: v('dA1'), address2: v('dA2'), city: v('dCity'), province: v('dProv'), postal: v('dPost'), contact: v('dContact'), phone: v('dPhone'), email: v('dEmail'),
      truck: v('dTruck'), bunk: v('dBunk'), style: v('dStyle'), trailer: v('dTrailer'), active: v('dActive'), notes: v('dNotes')}).then(function (j) { if (j.success) location.reload(); else $('dMsg').textContent = j.error || 'Not saved'; });
  });
  $('dMergeGo').addEventListener('click', function () {
    var to = $('dMerge').value; if (!to) { $('mMsg').textContent = 'Choose the vendor to merge into'; return; }
    var name = $('dMerge').options[$('dMerge').selectedIndex].text;
    if (!window.confirm('Merge "' + cur.VendorName + '" into "' + name + '"? Its invoices move to ' + name + ' and this name is kept as an alias. This cannot be undone here.')) return;
    $('mMsg').textContent = 'Merging…';
    api('POST', {action: 'mergeVendor', from: cur.VendorID, to: to}).then(function (j) { if (j.success) location.reload(); else $('mMsg').textContent = j.error || 'Not merged'; });
  });
  headSort($('tbl'), vstate, vdraw); $('vS').addEventListener('change', vdraw); $('vQ').addEventListener('input', vdraw);
  $('stats').addEventListener('click', function (e) { var t = e.target.closest('.stat.tile'); if (!t) return; var f = t.getAttribute('data-f'); VNC = f === 'nc' && !VNC; vdraw(); });   // No cost yet tile: only vendors with invoices still to cost; Vendors tile clears it
  vdraw();
<?php elseif (!$loadError && $tab === 'rat' && !$ratesMissing): ?>
  var VEND = <?= json_encode($vendors, $J) ?>, HAS_TO = <?= $hasTo ? 'true' : 'false' ?>, RATES = <?= json_encode($rates, $J) ?>, rstate = {key: 'Vendor', dir: 1}, editId = 0, VN = {};
  VEND.forEach(function (v) { VN[v.VendorID] = v.VendorName; });
  function dayBefore(d) { var t = new Date(d + 'T00:00:00Z'); t.setUTCDate(t.getUTCDate() - 1); return t.toISOString().slice(0, 10); }
  function decorate() {   // To date, and the change from the rate before
    var g = {}; RATES.forEach(function (r) { r.Vendor = VN[r.VendorID] || ('#' + r.VendorID); r.Rate = +r.Rate; (g[r.VendorID + '|' + r.RateClass] = g[r.VendorID + '|' + r.RateClass] || []).push(r); });
    var today = new Date().toISOString().slice(0, 10);
    Object.keys(g).forEach(function (k) { var a = g[k].sort(function (x, y) { return (x.EffFrom || '') < (y.EffFrom || '') ? -1 : (x.EffFrom || '') > (y.EffFrom || '') ? 1 : 0; });
      a.forEach(function (r, i) { var nx = a[i + 1]; r.Auto = nx ? dayBefore(nx.EffFrom) : ''; r.To = r.EffTo || r.Auto; r.Prev = i ? a[i - 1].Rate : null; r.Cur = !nx || nx.EffFrom > today ? (!r.EffFrom || r.EffFrom <= today ? 1 : 0) : 0; });
      var cur = null; a.forEach(function (r) { if (!r.EffFrom || r.EffFrom <= today) cur = r; }); a.forEach(function (r) { r.Cur = r === cur ? 1 : 0; }); });
  }
  decorate();
  function rview() { var v = $('rV').value, c = $('rC').value, cur = $('rCur').value;
    return RATES.filter(function (r) { return (!v || String(r.VendorID) === v) && (!c || r.RateClass === c) && (!cur || r.Cur); }); }
  function rdraw() {
    var rows = sortRows(rview(), rstate.key, rstate.dir); paintHead($('tbl'), rstate);
    $('empty').style.display = rows.length ? 'none' : 'block'; $('tbl').style.display = rows.length ? '' : 'none';
    $('tbl').tBodies[0].innerHTML = rows.map(function (r) {
      var ch = r.Prev == null ? '' : r.Rate - r.Prev, pc = r.Prev ? (r.Rate - r.Prev) / r.Prev * 100 : null;
      return '<tr data-id="' + r.RateID + '"><td>' + esc(r.Vendor) + '</td><td>' + esc(r.RateClass) + '</td><td class="n"><b>' + money(r.Rate) + '</b>' + (r.Cur ? ' <span class="st ok">current</span>' : '') + '</td><td>' + (r.EffFrom ? fdate(r.EffFrom) : '<span class="muted">Beginning</span>') + '</td><td>' + (r.To ? fdate(r.To) + (r.EffTo ? '' : ' <span class="muted" title="until the next rate starts">(auto)</span>') : '<span class="muted">' + (r.Cur ? 'Now' : '') + '</span>') + '</td>' +
        '<td class="n' + (ch > 0 ? ' bad' : '') + '">' + (ch === '' ? '' : (ch > 0 ? '+' : '') + money(ch)) + '</td><td class="n">' + (pc == null ? '' : (pc > 0 ? '+' : '') + pc.toFixed(1) + '%') + '</td><td>' + esc(r.Source) + '</td><td>' + esc(r.Comment) + '</td>' +
        '<td style="white-space:nowrap"><button type="button" class="btn" data-ed="' + r.RateID + '">Edit</button> <button type="button" class="btn" data-del="' + r.RateID + '">Delete</button></td></tr>';
    }).join('');
  }
  function openForm(r, pre) {
    editId = r ? +r.RateID : 0; pre = pre || {}; $('rFormT').textContent = r ? 'Edit rate' : 'Add rate';
    $('fVend').value = r ? r.VendorID : (pre.vendorId || $('rV').value || VEND[0].VendorID); $('fVend').disabled = !!r; $('fCls').value = r ? r.RateClass : (pre.cls || $('rC').value || 'Truck'); $('fCls').disabled = !!r;
    $('fRate').value = r ? r.Rate.toFixed(2) : ''; $('fFrom').value = r ? (r.EffFrom || '') : ''; $('fTo').value = r ? (r.EffTo || '') : ''; $('fToRow').style.display = HAS_TO ? '' : 'none'; $('fCom').value = r ? (r.Comment || '') : ''; $('fMsg').textContent = '';
    $('rForm').hidden = false; $('fRate').focus();
  }
  $('rAdd').addEventListener('click', function () { openForm(null); });
  $('fCancel').addEventListener('click', function () { $('rForm').hidden = true; });
  $('fRate').addEventListener('blur', function () { var n = parseFloat(String(this.value).replace(/[^0-9.]/g, '')); this.value = isNaN(n) ? '' : n.toFixed(2); });
  $('fSave').addEventListener('click', function () {
    var cur = editId ? RATES.filter(function (x) { return +x.RateID === editId; })[0] : null;
    if ($('fRate').value === '') { $('fMsg').textContent = 'Enter the rate'; return; }
    if ($('fTo').value && $('fFrom').value && $('fTo').value < $('fFrom').value) { $('fMsg').textContent = 'The end date cannot be before the start date'; return; }
    var clash = RATES.filter(function (x) { return String(x.VendorID) === $('fVend').value && x.RateClass === $('fCls').value && (x.EffFrom || '') === $('fFrom').value && +x.RateID !== editId; })[0];
    if (clash) { $('fMsg').textContent = 'There is already a ' + $('fCls').value + ' rate of ' + money(clash.Rate) + ' starting ' + ($('fFrom').value ? fdate($('fFrom').value) : 'at the beginning') + '. Edit that one, or change this start date.'; return; }
    $('fMsg').textContent = 'Saving…';
    api('POST', {action: 'rateSave', rateId: editId || '', vendorId: $('fVend').value, class: $('fCls').value, rate: $('fRate').value, from: $('fFrom').value, to: $('fTo').value, comment: $('fCom').value, source: cur ? (cur.Source || 'Keyed') : 'Keyed'}).then(function (j) { if (j.success) location.reload(); else $('fMsg').textContent = j.error || 'Not saved'; });
  });
  $('tbl').tBodies[0].addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    if (b.dataset.ed) openForm(RATES.filter(function (x) { return String(x.RateID) === b.dataset.ed; })[0]);
    else if (b.dataset.del) { var r = RATES.filter(function (x) { return String(x.RateID) === b.dataset.del; })[0];
      if (window.confirm('Delete the ' + r.RateClass + ' rate of ' + money(r.Rate) + ' for ' + r.Vendor + (r.EffFrom ? ' from ' + fdate(r.EffFrom) : '') + '? Invoices washed in that period will be checked against the rate before it.')) api('POST', {action: 'rateDelete', rateId: r.RateID}).then(function (j) { if (j.success) location.reload(); else window.alert(j.error || 'Not deleted'); }); }
  });
  var SUG = [];
  $('rScan').addEventListener('click', function () {
    if (!window.confirm('Scan the invoices of every active vendor and add the price increases found? They are added to the list below marked Invoice history, and you can then change or delete any of them.')) return;
    var b = this; b.disabled = true; $('sugOut').innerHTML = '<p class="note">Scanning the invoices&hellip; this can take a minute.</p>';
    api('POST', {action: 'rateScanAll'}).then(function (j) { b.disabled = false;
      if (!j.success) { $('sugOut').innerHTML = '<div class="warnbox">' + esc(j.error || 'Scan failed') + '</div>'; return; }
      $('sugOut').innerHTML = '<div class="okbox">' + (j.added ? j.added + ' rate' + (j.added === 1 ? '' : 's') + ' added for ' + j.vendors + ' vendor' + (j.vendors === 1 ? '' : 's') + '. Reloading so you can review them&hellip;' : 'No new rates found; everything the invoices show is already on file.') + '</div>';
      if (j.added) setTimeout(function () { location.reload(); }, 1500); });
  });
  $('rRun').addEventListener('click', function () {
    var vid = $('rV').value; if (!vid) { $('sugOut').innerHTML = '<div class="warnbox">Choose a vendor in the Vendor filter first.</div>'; return; }
    $('sugOut').innerHTML = '<p class="note">Reading the invoices&hellip;</p>';
    api('GET', {action: 'rateSuggest', vendorId: vid}).then(function (j) {
      if (!j.success) { $('sugOut').innerHTML = '<div class="warnbox">' + esc(j.error || 'Could not work out the rates') + '</div>'; return; }
      SUG = []; var h = '<div class="impcard"><h3>' + esc(VN[vid]) + ' &mdash; rates from invoice history</h3><p class="note" style="margin-top:0">Worked out from ' + j.used + ' invoices (amount before fuel and tax divided by the units washed)' + (j.skipped ? '; ' + j.skipped + ' skipped because they mix truck types or have no amount' : '') + '. Tick the steps to add. The first step is the original rate and applies from the beginning.</p>';
      var any = false;
      ['Truck', 'Bunk', 'Trailer'].forEach(function (cls) { var st = (j.steps || {})[cls] || []; if (!st.length) return; any = true;
        var have = RATES.filter(function (r) { return String(r.VendorID) === vid && r.RateClass === cls; });
        h += '<table class="sub"><thead><tr><th></th><th>' + cls + '</th><th class="n">Rate</th><th>From</th><th class="n">Invoices</th><th>Seen</th><th></th></tr></thead><tbody>';
        st.forEach(function (s, i) { var from = i === 0 && !have.length ? '' : (s.from || s.first); var dup = have.some(function (r) { return (r.EffFrom || '') === (from || '') || (+r.Rate === +s.rate && (r.EffFrom || '') <= (from || '9999') && (!r.To || r.To >= (from || ''))); });
          var id = SUG.push({vendorId: vid, class: cls, rate: (+s.rate).toFixed(2), from: from}) - 1;
          h += '<tr><td><input type="checkbox" data-s="' + id + '"' + (dup ? ' disabled' : ' checked') + '></td><td></td><td class="n"><b>' + money(s.rate) + '</b></td><td>' + (from ? fdate(from) : 'Beginning') + '</td><td class="n">' + s.invoices + '</td><td>' + fdate(s.first) + ' to ' + fdate(s.last) + (s.min !== s.max ? ' <span class="muted">(' + money(s.min) + '&ndash;' + money(s.max) + ')</span>' : '') + '</td><td>' + (dup ? '<span class="muted">already on file</span>' : '') + '</td></tr>'; });
        h += '</tbody></table>'; });
      if (!any) h += '<p class="note">No invoices with an amount and a single truck type were found, so no steps could be worked out.</p>';
      else h += '<p style="margin:10px 0 0"><button type="button" class="btn primary" id="sugApply">Add ticked rates</button> <button type="button" class="btn" id="sugClose">Close</button><span class="msg" id="sugMsg"></span></p>';
      $('sugOut').innerHTML = h + '</div>';
      if ($('sugClose')) $('sugClose').addEventListener('click', function () { $('sugOut').innerHTML = ''; });
      if ($('sugApply')) $('sugApply').addEventListener('click', function () {
        var rows = []; $('sugOut').querySelectorAll('input[data-s]:checked').forEach(function (c) { rows.push(SUG[+c.dataset.s]); });
        if (!rows.length) { $('sugMsg').textContent = 'Tick at least one'; return; }
        $('sugMsg').textContent = 'Saving…';
        api('POST', {action: 'rateApply', rows: JSON.stringify(rows)}).then(function (r) { if (r.success) location.reload(); else $('sugMsg').textContent = r.error || 'Not saved'; });
      });
    });
  });
  headSort($('tbl'), rstate, rdraw); ['rV', 'rC', 'rCur'].forEach(function (id) { $(id).addEventListener('change', rdraw); }); rdraw();
<?php elseif (!$loadError && $tab === 'ana'): ?>
  var D = <?= json_encode($ana, $J) ?>.map(function (r) { return {v: r[0], c: r[1], u: r[2], d: r[3], w: r[4] || 0, f: r[5] || 0, t: r[6] || 0, l: r[7] || '(none)', x: r[8] ? 1 : 0, n: r[9] || ''}; }),
      VC = <?= json_encode($vcity, $J) ?>, SO = {k: null, dir: -1}, CUR = {cols: [], rows: []}, MINN = 3, GR = ['v', 'c'], GL = {v: 'By Vendor', c: 'By Type', l: 'By Terminal', u: 'By Asset'};
  var DIMS = {v: ['Vendor', function (r) { return r.v; }], c: ['Type', function (r) { return r.c; }], l: ['Terminal', function (r) { return r.l; }], u: ['Asset', function (r) { return r.u; }]}, OPENG = {};   // groups start folded; OPENG holds the ones opened
  function uniq(k) { var m = {}; D.forEach(function (r) { m[r[k]] = 1; }); return Object.keys(m).sort(); }
  function fill(id, vals) { vals.forEach(function (x) { var o = document.createElement('option'); o.value = o.textContent = x; $(id).appendChild(o); }); }
  fill('aV', uniq('v')); fill('aL', uniq('l'));
  function pc(a, b) { return b ? (a - b) / b * 100 : null; }
  function dayN(d) { return Math.round(Date.parse(d + 'T00:00:00Z') / 86400000); }
  function gapOf(U) {   // U: {asset: [dates]} -> {avg days between washes, count of gaps}; same-day repeats are ignored
    var s = 0, n = 0; Object.keys(U).forEach(function (k) { var d = U[k].map(dayN).sort(function (x, y) { return x - y; }); for (var i = 1; i < d.length; i++) if (d[i] - d[i - 1] >= 1) { s += d[i] - d[i - 1]; n++; } });
    return n ? s / n : null;
  }
  function realD(r) { return r.x ? $('aFB').value === 'all' : true; }   // a wash dated the same as its invoice is the invoice date, not a known wash date
  function cadOf(g, has) { return has === false ? 'Invoice date only' : g === null ? 'Once' : g <= 9 ? 'Weekly' : g <= 18 ? 'Biweekly' : g <= 45 ? 'Monthly' : 'Less often'; }
  function amt(r) { var b = $('aB').value; return b === 'w' ? r.w : b === 'wf' ? r.w + r.f : r.t; }
  function fmt(f, v) { if (v === null || v === undefined || v === '') return ''; return f === 'm' ? money(v) : f === 'p' ? (v > 0 ? '+' : '') + v.toFixed(1) + '%' : f === 'd' ? v.toFixed(1) : f === 's' ? esc(v) : String(v); }
  function detHtml(W) {   // the washes under a row, each with a link that opens its invoice (in a new tab) so a wash booked to the wrong asset can be fixed
    var L = W.slice().sort(function (x, y) { return x.d < y.d ? 1 : x.d > y.d ? -1 : 0; });
    return '<div style="max-height:340px;overflow:auto"><table style="width:auto;min-width:640px"><thead><tr><th>Wash date</th><th>Vendor</th><th>Invoice</th><th>Asset</th><th>Type</th><th class="n">Cost</th><th></th></tr></thead><tbody>' +
      L.map(function (r) { return '<tr><td>' + fdate(r.d) + (r.x ? ' <span class="hint" title="Same date as the invoice">(invoice date)</span>' : '') + '</td><td>' + esc(r.v) + '</td><td>' + esc(r.n) + '</td><td>' + esc(r.u) + '</td><td>' + esc(r.c) + '</td><td class="n">' + money(amt(r)) + '</td>' +
        '<td><a href="?tab=inv&amp;vendor=' + encodeURIComponent(r.v) + '&amp;invoice=' + encodeURIComponent(r.n) + '" target="_blank" rel="noopener">Open invoice</a></td></tr>'; }).join('') + '</tbody></table></div>';
  }
  function show(cols, rows, tree) {
    CUR = {cols: cols, rows: rows};
    var k = SO.k, out = rows;
    if (k && !tree) out = rows.slice().sort(function (a, b) { var x = a[k], y = b[k]; if (x == null || x === '') return 1; if (y == null || y === '') return -1; return (x < y ? -1 : x > y ? 1 : 0) * SO.dir; });
    if (tree) out = rows.filter(function (r) { return !r._h; });
    var wd = [], det = function (W) { return {_det: detHtml(W)}; };
    out.forEach(function (r) { wd.push(r); if (r._W && OPENG[r._id]) wd.push(det(r._W)); }); out = wd;
    $('aTbl').innerHTML = '<thead><tr>' + cols.map(function (c) { return '<th data-k="' + c.k + '" class="' + (c.f === 's' ? '' : 'n') + (k === c.k ? ' sorted' + (SO.dir < 0 ? ' desc' : '') : '') + '">' + esc(c.t) + '</th>'; }).join('') + '</tr></thead><tbody>' +
      out.map(function (r) {
        if (r._det) return '<tr><td colspan="' + cols.length + '" style="background:#f7f9fc;padding:6px 16px 12px 40px;font-weight:400">' + r._det + '</td></tr>';
        return '<tr' + (r._id ? ' data-id="' + esc(r._id) + '" style="cursor:pointer;' + (r._W ? '' : 'font-weight:600;background:#f3f5f9') + '"' : '') + '>' + cols.map(function (c, ci) {
          var v = r[c.k], cl = c.f === 's' ? '' : 'n'; if (c.f === 'p' && v != null && v !== '') cl += v > 0.5 ? ' up' : v < -0.5 ? ' dn' : '';
          return '<td' + (cl ? ' class="' + cl + '"' : '') + '>' + (r._id && c.k === (r._mk || 'k' + r._d) ? (OPENG[r._id] ? '&#9662; ' : '&#9656; ') : '') + fmt(c.f, v) + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody>';
    $('empty').style.display = rows.length ? 'none' : '';
  }
  function trend(F) {
    var lv = GR.slice(), yrs = {}, root = {ch: {}};
    F.forEach(function (r) {
      var y = r.d.slice(0, 4), a = amt(r), node = root, path = '';
      yrs[y] = 1;
      lv.forEach(function (d, i) {
        var lab = DIMS[d][1](r); path += '|' + lab;
        var x = node.ch[lab] = node.ch[lab] || {lab: lab, id: path, d: i, ch: {}, Y: {}, n: 0, s: 0, U: {}}; var o = x.Y[y] = x.Y[y] || {n: 0, s: 0}; o.n++; o.s += a; x.n++; x.s += a; if (realD(r)) (x.U[r.c + '|' + r.u] = x.U[r.c + '|' + r.u] || []).push(r.d); if (i === lv.length - 1) (x.W = x.W || []).push(r); node = x;
      });
      if (!lv.length) { var x = root.all = root.all || {lab: 'All', id: '|all', d: 0, ch: {}, Y: {}, n: 0, s: 0, U: {}}, o = x.Y[y] = x.Y[y] || {n: 0, s: 0}; o.n++; o.s += a; x.n++; x.s += a; if (realD(r)) (x.U[r.c + '|' + r.u] = x.U[r.c + '|' + r.u] || []).push(r.d); (x.W = x.W || []).push(r); }
    });
    if (!lv.length) root.ch = {All: root.all};
    var Ys = Object.keys(yrs).sort(), L = Math.max(lv.length, 1);
    var cols = []; for (var i = 0; i < L; i++) cols.push({k: 'k' + i, t: lv.length ? DIMS[lv[i]][0] : 'All', f: 's'});
    cols = cols.concat([{k: 'n', t: 'Washes', f: 'i'}, {k: 'as', t: 'Assets', f: 'i'}, {k: 'gap', t: 'Days between washes', f: 'd'}, {k: 'cad', t: 'Frequency', f: 's'}], Ys.map(function (y) { return {k: 'y' + y, t: y + ' avg', f: 'm'}; }),
      [{k: 'dm', t: 'Latest change $', f: 'm'}, {k: 'dp', t: 'Latest change %', f: 'p'}, {k: 'tp', t: 'First to latest %', f: 'p'}, {k: 'av', t: 'Avg overall', f: 'm'}]);
    var rows = [];
    function row(x, hidden) {
      var g = gapOf(x.U), r = {n: x.n, av: x.s / x.n, _d: x.d, as: Object.keys(x.U).length, gap: g, cad: cadOf(g, Object.keys(x.U).length > 0)}, have = [];
      for (var j = 0; j < x.d; j++) r['k' + j] = '';
      r['k' + x.d] = x.lab;
      Ys.forEach(function (y) { if (x.Y[y]) { r['y' + y] = x.Y[y].s / x.Y[y].n; have.push(r['y' + y]); } });
      if (have.length > 1) { var a = have[have.length - 2], b = have[have.length - 1]; r.dm = b - a; r.dp = pc(b, a); r.tp = pc(b, have[0]); }
      r._h = hidden; return r;
    }
    function walk(node, hidden) {
      var kids = Object.keys(node.ch).map(function (k) { return node.ch[k]; }), sk = SO.k, rk = {};
      kids.forEach(function (x) { rk[x.lab] = row(x, hidden); });
      kids.sort(function (p, q) { var a = rk[p.lab][sk === 'k0' || sk === 'k1' || sk === 'k2' ? 'k' + p.d : sk], b = rk[q.lab][sk === 'k0' || sk === 'k1' || sk === 'k2' ? 'k' + q.d : sk]; if (a == null || a === '') return 1; if (b == null || b === '') return -1; return (a < b ? -1 : a > b ? 1 : 0) * SO.dir; });
      kids.forEach(function (x) {
        var r = rk[x.lab], has = Object.keys(x.ch).length > 0; r._id = x.id; if (!has) r._W = x.W; rows.push(r);
        if (has) walk(x, hidden || !OPENG[x.id]);
      });
    }
    if (!SO.k) SO = {k: 'dp', dir: -1};
    walk(root, false);
    $('aEx').style.display = lv.length > 1 ? 'inline-flex' : 'none';
    $('aNote').textContent = '';
    show(cols, rows, true);
  }
  function fair(F) {
    var P = {}, byLoc = $('aLoc').checked;
    F.forEach(function (r) {
      var p = r.c + (byLoc ? ' · ' + r.l : ''), a = amt(r), pg = P[p] = P[p] || {n: 0, s: 0, V: {}}, v = pg.V[r.v] = pg.V[r.v] || {n: 0, s: 0, mn: 1e12, mx: -1e12, U: {}};
      pg.n++; pg.s += a; v.n++; v.s += a; v.mn = Math.min(v.mn, a); v.mx = Math.max(v.mx, a); v.U[r.u] = 1;
    });
    var rows = [];
    Object.keys(P).sort().forEach(function (p) {
      var pg = P[p], names = Object.keys(pg.V), low = null, lowV = '';
      names.forEach(function (n) { var v = pg.V[n]; if (v.n >= MINN && (low === null || v.s / v.n < low)) { low = v.s / v.n; lowV = n; } });
      if (low === null) names.forEach(function (n) { var v = pg.V[n]; if (low === null || v.s / v.n < low) { low = v.s / v.n; lowV = n; } });
      names.forEach(function (n) {
        var v = pg.V[n], av = v.s / v.n;
        rows.push({p: p, v: n, city: VC[n] || '', n: v.n, u: Object.keys(v.U).length, av: av, mn: v.mn, mx: v.mx, pa: pg.s / pg.n, vp: pc(av, pg.s / pg.n), vl: n === lowV ? 0 : pc(av, low), lv: n === lowV ? '(cheapest)' : lowV, ex: v.n >= MINN && n !== lowV ? (av - low) * v.n : null});
      });
    });
    if (!SO.k) SO = {k: 'ex', dir: -1};
    $('aNote').textContent = 'Each vendor against the others for the same kind of wash' + (byLoc ? ' at the same terminal' : '') + ' in the filtered period. "Vs market" is against the average paid across all vendors; "vs cheapest" is against the lowest-average vendor with at least ' + MINN + ' washes; "Over cheapest $" is what the washes would have cost less at the cheapest vendor average. Costs on invoices with several units are each unit share of the invoice, so the per-wash figures are only as exact as the split.';
    show([{k: 'p', t: 'Compared with', f: 's'}, {k: 'v', t: 'Vendor', f: 's'}, {k: 'city', t: 'Vendor city', f: 's'}, {k: 'n', t: 'Washes', f: 'i'}, {k: 'u', t: 'Assets', f: 'i'}, {k: 'av', t: 'Avg', f: 'm'}, {k: 'mn', t: 'Lowest', f: 'm'}, {k: 'mx', t: 'Highest', f: 'm'},
      {k: 'pa', t: 'Market avg', f: 'm'}, {k: 'vp', t: 'Vs market', f: 'p'}, {k: 'lv', t: 'Cheapest vendor', f: 's'}, {k: 'vl', t: 'Vs cheapest', f: 'p'}, {k: 'ex', t: 'Over cheapest $', f: 'm'}], rows);
  }
  function assets(F) {
    var U = {}, C = {};
    F.forEach(function (r) {
      var a = amt(r), id = r.c + '|' + r.u, g = U[id] = U[id] || {c: r.c, u: r.u, l: r.l, L: [], W: [], V: {}, s: 0}, c = C[r.c] = C[r.c] || {n: 0, s: 0};
      g.L.push({d: r.d, a: a, k: realD(r)}); g.W.push(r); g.V[r.v] = 1; g.s += a; c.n++; c.s += a;
    });
    var rows = Object.keys(U).map(function (id) {
      var g = U[id]; g.L.sort(function (x, y) { return x.d < y.d ? -1 : x.d > y.d ? 1 : 0; });
      var first = g.L[0], last = g.L[g.L.length - 1], av = g.s / g.L.length, ca = C[g.c].s / C[g.c].n;
      var rd = g.L.filter(function (z) { return z.k; }).map(function (z) { return z.d; }), gp = gapOf({x: rd});
      return {_id: 'a|' + id, _mk: 'u', _W: g.W, u: /^\d+$/.test(g.u) ? +g.u : g.u, c: g.c, l: g.l, n: g.L.length, gap: gp, cad: cadOf(gp, rd.length > 0), vn: Object.keys(g.V).sort().join(', '), fd: first.d, fp: first.a, lp: last.a, ch: g.L.length > 1 ? pc(last.a, first.a) : null, av: av, ca: ca, vc: pc(av, ca)};
    });
    if (!SO.k) SO = {k: 'ch', dir: -1};
    $('aNote').textContent = 'Every unit with its first and latest wash price, the change between them, and its average against the average for its type. Washes on invoices where the cost is not saved yet are left out.';
    show([{k: 'u', t: 'Unit', f: 's'}, {k: 'c', t: 'Type', f: 's'}, {k: 'l', t: 'Terminal', f: 's'}, {k: 'n', t: 'Washes', f: 'i'}, {k: 'gap', t: 'Days between washes', f: 'd'}, {k: 'cad', t: 'Frequency', f: 's'}, {k: 'vn', t: 'Vendors', f: 's'}, {k: 'fd', t: 'First wash', f: 's'}, {k: 'fp', t: 'First price', f: 'm'}, {k: 'lp', t: 'Latest price', f: 'm'},
      {k: 'ch', t: 'Change %', f: 'p'}, {k: 'av', t: 'Avg', f: 'm'}, {k: 'ca', t: 'Type avg', f: 'm'}, {k: 'vc', t: 'Vs type avg', f: 'p'}], rows);
  }
  function go() {
    var c = $('aC').value, v = $('aV').value, l = $('aL').value, f = $('aF').value, t = $('aT').value, view = $('aView').value;
    $('aGW').style.display = view === 'trend' ? 'inline-flex' : 'none'; $('gLoc').style.display = view === 'fair' ? '' : 'none';
    var F = D.filter(function (r) { return (!c || r.c === c) && (!v || r.v === v) && (!l || r.l === l) && (!f || r.d >= f) && (!t || r.d <= t); });
    var q = $('aQ').value;
    if (q) {   // keep only the assets washed at that frequency within the dates chosen
      var UD = {}, AK = {}; F.forEach(function (r) { var k = r.c + '|' + r.u; AK[k] = 1; if (realD(r)) (UD[k] = UD[k] || []).push(r.d); });
      var ok = {}; Object.keys(AK).forEach(function (k) { var o = {}; o[k] = UD[k] || []; if (cadOf(gapOf(o), !!UD[k]) === q) ok[k] = 1; });
      F = F.filter(function (r) { return ok[r.c + '|' + r.u]; });
    }
    var s = 0, vs = {}; F.forEach(function (r) { s += amt(r); vs[r.v] = 1; });
    $('stats').innerHTML = stat('Washes with a cost', F.length) + stat('Vendors', Object.keys(vs).length) + stat('Average per wash', F.length ? money(s / F.length) : '') + stat('Total', money(s));
    (view === 'fair' ? fair : view === 'asset' ? assets : trend)(F);
  }
  ['aView', 'aQ', 'aFB', 'aC', 'aV', 'aL', 'aB', 'aLoc'].forEach(function (id) { $(id).addEventListener('change', function () { if (id === 'aView') SO = {k: null, dir: -1}; go(); }); });
  wireDates('aDR', 'aF', 'aT', go);
  $('aTbl').addEventListener('click', function (e) { var th = e.target.closest('th[data-k]'); if (!th) return; SO = {k: th.dataset.k, dir: SO.k === th.dataset.k ? -SO.dir : (th.classList.contains('n') ? -1 : 1)}; go(); });
  $('aCsv').addEventListener('click', function () {
    var q = function (v) { v = v == null ? '' : String(v); return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
    var csv = CUR.cols.map(function (c) { return q(c.t); }).join(',') + '\n' + CUR.rows.map(function (r) { return CUR.cols.map(function (c) { var v = r[c.k]; return q(typeof v === 'number' && c.f !== 'i' ? v.toFixed(2) : v); }).join(','); }).join('\n');
    var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], {type: 'text/csv'})); a.download = 'wash-cost-analysis.csv'; a.click();
  });
  function paintG() {
    document.querySelectorAll('#aSeg button').forEach(function (x) { var g = x.dataset.g, n = GR.indexOf(g); x.classList.toggle('active', g === '' ? !GR.length : n >= 0); if (g) x.textContent = GL[g] + (n >= 0 && GR.length > 1 ? ' ' + (n + 1) : ''); });
  }
  $('aSeg').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-g]'); if (!b) return;
    var g = b.dataset.g, i = GR.indexOf(g);
    if (g === '') GR = []; else if (i >= 0) GR.splice(i, 1); else GR.push(g);
    OPENG = {}; paintG(); go();
  });
  paintG();
  $('aTbl').addEventListener('click', function (e) { var tr = e.target.closest('tr[data-id]'); if (!tr) return; OPENG[tr.dataset.id] = !OPENG[tr.dataset.id]; go(); });
  $('aCol').addEventListener('click', function () { OPENG = {}; go(); });
  $('aExp').addEventListener('click', function () { CUR.rows.forEach(function (r) { if (r._id && !r._W) OPENG[r._id] = true; }); go(); });
  go();
<?php elseif (!$loadError && $tab === 'imp'): ?>
  var VENDORS = <?= json_encode($vendors, $J) ?>, scan = null, ex = null, exLines = [];
  function r2(x) { return Math.round((x + 1e-9) * 100) / 100; }
  function fnum(v) { return v === null || v === undefined || v === '' ? '' : (+v).toFixed(2); }
  function postFile(fd) { return fetch('api.php', {method: 'POST', credentials: 'same-origin', body: fd}).then(function (r) { return r.text().then(function (t) { try { return JSON.parse(t); } catch (e) { return {success: false, error: 'Unexpected reply from the server (HTTP ' + r.status + '): ' + t.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200)}; } }); }, function () { return {success: false, error: 'Could not reach the server'}; }); }
  var queue = [], qi = 0, qFail = [], qSaved = 0, qSkipped = 0, qLines = 0, lnOn = true, lnDate = '', lnU = {};
  $('scanBtn').addEventListener('click', function () {
    var files = Array.prototype.slice.call($('pdfFile').files), msg = $('scanMsg'); msg.className = 'msg';
    if (!files.length) { msg.textContent = 'Choose a PDF, picture or .msg file first'; return; }
    $('impOut').innerHTML = ''; queue = []; qi = 0; qFail = []; qSaved = 0; qSkipped = 0; qLines = 0; $('scanBtn').disabled = true;
    var i = 0;
    (function next() {
      if (i >= files.length) {
        $('scanBtn').disabled = false; msg.textContent = '';
        if (queue.length) showCurrent(); else finish();
        return;
      }
      var f = files[i++]; msg.textContent = 'Reading ' + i + ' of ' + files.length + '\u2026';
      var fd = new FormData(); fd.append('action', 'scanPdf'); fd.append('pdf', f);
      postFile(fd).then(function (j) {
        if (j.success && j.items) { j.items.forEach(function (it) { queue.push(it); }); (j.failed || []).forEach(function (x) { qFail.push(x); }); }   // an e-mail can hold several PDFs
        else if (j.success) queue.push(j); else qFail.push(f.name + ': ' + (j.error || 'could not be read'));
        next();
      });
    })();
  });
  function showCurrent() { scan = queue[qi]; lnOn = true; lnU = {}; lnDate = (scan.parsed.serviceDates && scan.parsed.serviceDates[0]) || scan.parsed.date || ''; ex = scan.existing; exLines = scan.logUnits || []; render(); }
  function advance(saved) {
    if (saved === 'saved') qSaved++; else qSkipped++;
    qi++; if (qi < queue.length) showCurrent(); else finish();
  }
  function finish() {
    var h = '<div class="impcard"><div class="okbox" style="margin:0">' + (queue.length ? 'Done: ' + qSaved + ' saved, ' + qSkipped + ' skipped' + (qLines ? ', ' + qLines + ' wash record' + (qLines === 1 ? '' : 's') + ' created' : '') + '.' : 'Nothing could be imported.') + '</div>';
    if (qFail.length) h += '<div class="warnbox">Could not be read:<br>' + qFail.map(esc).join('<br>') + '</div>';
    $('impOut').innerHTML = h + '<p style="margin:10px 0 0"><a href="?tab=imp">Import more PDFs</a> &nbsp;&middot;&nbsp; <a href="?tab=inv">Wash invoices</a></p></div>';
    $('pdfFile').value = ''; scan = null;
  }
  function skippedInfo(p) {
    var skippedAmt = 0, kept = [], skipped = [];
    p.rows.forEach(function (r) { var n = r.units.length, sk = 0; r.units.forEach(function (u) { if (/^8\d\d[A-Z]{0,2}$/.test(u)) { skipped.push(u); sk++; } else kept.push({u: u, t: r.assetType, d: r.date || ''}); });
      if (n) skippedAmt += r.amount * sk / n; });
    return {amt: r2(skippedAmt), kept: kept, skipped: skipped};
  }
  function unitsCell(r) {
    return r.units.length ? r.units.map(function (u) { return /^8\d\d[A-Z]{0,2}$/.test(u) ? '<span class="skipu" title="Units 800-899 are not imported">' + esc(u) + '</span>' : esc(u); }).join(', ') : '<span class="muted">none picked</span>';
  }
  function unitsLeft(p, n) { var c = $('iSk'); return c && c.checked ? Math.max(0, n - skippedInfo(p).skipped.length) : n; }   // 'leave out skipped units' also takes them off the Units count
  function skBoxHtml(sk) {
    var was = $('iSk') && $('iSk').checked;
    return sk.amt > 0 ? '<label style="font-size:12.5px;text-transform:none;letter-spacing:0;color:var(--ink);display:flex;gap:6px;align-items:center;margin-bottom:8px"><input type="checkbox" id="iSk" style="width:auto;margin:0"' + (was ? ' checked' : '') + '> Leave out the amount for the skipped 800&ndash;899 units (' + money(sk.amt) + ') &mdash; tax and total are recalculated</label>' : '';
  }
  function isFuelRow(r) { return r.fuel || r.addon || /fuel|surcharge/i.test(r.activity + ' ' + r.desc); }   // fuel lines and add-ons (extra axles ...) are not units
  function needRows(p) { var o = []; p.rows.forEach(function (r, i) { if (!isFuelRow(r) && (r.qty > 0 || r.manual) && !r.units.length) o.push(i); }); return o; }   // rows the PDF gave no units for
  function needHtml(p) {
    var idx = needRows(p); if (!idx.length) return '';
    var ros = p.roster || [], h = '';
    idx.forEach(function (i) {
      var r = p.rows[i];
      h += '<div class="needu okbox" style="background:#fff8ec;border-color:#f0d3a4" data-i="' + i + '"><div style="margin-bottom:6px"><strong>' + (r.manual ? 'No trucks were read from this invoice. Add the units that were washed' : 'Which units were washed?') + '</strong> ' + (r.manual ? '' : esc(r.activity)) + ' &mdash; <span class="cnt"></span>' + (r.manual ? '' : ' <button type="button" class="btn nrm" style="float:right;padding:2px 9px;font-size:12px" title="Take this line off the import (it was not washed, or does not belong on this invoice)">Remove this line</button>') +
        (r.manual ? ' <select class="nt" style="margin-left:10px;padding:3px 6px;border:1px solid #cdd3dc;border-radius:5px;font-size:12.5px"><option>Truck</option><option>Trailer</option></select>' : '') + '</div>' +
        '<input type="text" class="nu" style="width:60%;min-width:220px;padding:5px 8px;border:1px solid #cdd3dc;border-radius:5px;font:13px \'Helvetica Neue\',Arial,sans-serif" placeholder="Unit numbers, separated by commas">' +
        (ros.length ? '<div class="chips" style="margin-top:8px;display:flex;flex-wrap:wrap;gap:6px">' + ros.map(function (u) { return '<button type="button" class="btn chip" data-u="' + esc(u.unit) + '" style="padding:3px 9px;font-size:12px' + (u.noWash ? ';opacity:.55' : '') + '" title="' + esc(u.make + ' - ' + u.often) + '">' + esc(u.unit) + (u.noWash ? ' (do not wash)' : '') + '</button>'; }).join('') + '</div>' +
          '<div class="muted" style="font-size:11.5px;margin-top:6px">The trucks on the roster page. Tick the ones marked washed on the page.</div>' : '') + '<div class="nlog" style="margin-top:8px"></div><div style="clear:both"></div></div>';
    });
    return h;
  }
  function chipToggle(u) {   // no unit picker on screen: a wash log unit is added to (or taken off) the PDF's units, and the quantity and rate follow
    var p = scan.parsed, ri = -1; p.rows.forEach(function (r, i) { if (ri < 0 && !isFuelRow(r) && r.units.length) ri = i; }); if (ri < 0) p.rows.forEach(function (r, i) { if (ri < 0 && !isFuelRow(r)) ri = i; }); if (ri < 0) return;
    var r = p.rows[ri], k = r.units.indexOf(u); if (k >= 0) r.units.splice(k, 1); else r.units.push(u);
    r.qty = r.units.length; if (r.qty) r.rate = r2(r.amount / r.qty);
    var set = function (cls, v) { var c = document.querySelector('td.' + cls + '[data-i="' + ri + '"]'); if (c) c.innerHTML = v; };
    set('ru', unitsCell(r)); set('rq', r.qty || ''); set('rr', money(r.rate));
    var tot = 0; p.rows.forEach(function (x) { if (!isFuelRow(x)) tot += x.units.length; }); if ($('iUn')) { $('iUn').value = unitsLeft(p, tot); $('iUn').dispatchEvent(new Event('input')); }
    $('iSkBox').innerHTML = skBoxHtml(skippedInfo(p)); renderEx();
  }
  // The wash log's units for this invoice, offered inside each "Which units were washed?" box: a click picks that unit for that line, so a truck washed on
  // several dates (Lavage Multi, Done-Rite) can be picked once per line. A line whose date matches the log's units exactly is filled in for you.
  function fillNeedLog(p) {
    var box = $('iNeed'); if (!box) return;
    var logs = (exLines || []).filter(function (l) { return !/^8\d\d[A-Z]{0,2}$/.test(String(l.Unit).trim()); });
    box.querySelectorAll('.needu').forEach(function (blk) {
      var i = +blk.dataset.i, r = p.rows[i], host = blk.querySelector('.nlog'); if (!host) return;
      if (!r.autoLog && !r.manual && r.date && !r.units.length) {
        var same = logs.filter(function (l) { return l.WashDate === r.date; }), us = [];
        same.forEach(function (l) { var u = String(l.Unit).trim(); if (us.indexOf(u) < 0) us.push(u); });
        r.autoLog = true;
        if (us.length && us.length === r.qty) { r.units = us; blk.querySelector('.nu').value = us.join(', '); blk.querySelector('.nu').dispatchEvent(new Event('input')); return; }
      }
      if (!logs.length) { host.innerHTML = ''; return; }
      host.innerHTML = '<div class="muted" style="font-size:11.5px;margin-bottom:4px">On the wash log for this invoice' + (r.date ? ' (this line is ' + esc(fdate(r.date)) + ')' : '') + ' &mdash; click to pick for this line:</div><div style="display:flex;flex-wrap:wrap;gap:6px">' +
        logs.map(function (l) { var u = String(l.Unit).trim(), hit = r.date && l.WashDate === r.date, on = r.units.indexOf(u) >= 0 && (!r.date || !l.WashDate || hit);   // lit only on the chip for this line's own date
          return '<button type="button" class="btn nlc' + (on ? ' primary' : '') + '" data-u="' + esc(u) + '" style="padding:3px 9px;font-size:12px' + (hit && !on ? ';border-color:#2c6e46;font-weight:600' : '') + '">' + esc(u) + (l.WashDate ? ' <span class="muted" style="font-size:11px' + (on ? ';color:inherit' : '') + '">' + esc(fdate(l.WashDate)) + '</span>' : '') + '</button>'; }).join('') + '</div>';
      host.querySelectorAll('.nlc').forEach(function (c) { c.addEventListener('click', function () {
        var u = c.dataset.u, k = r.units.indexOf(u); if (k >= 0) r.units.splice(k, 1); else r.units.push(u);
        blk.querySelector('.nu').value = r.units.join(', '); blk.querySelector('.nu').dispatchEvent(new Event('input')); }); });
    });
  }
  var needToggle = null;   // set while the unit picker is on screen: adds or removes a unit in the first row that needs units
  function wireNeed(p) {
    var box = $('iNeed'); needToggle = null; if (!box) return;
    function sync(blk, fromText) {
      var i = +blk.dataset.i, r = p.rows[i], inp = blk.querySelector('.nu');
      if (fromText) { var seen = {}; r.units = inp.value.toUpperCase().split(/[\s,;]+/).filter(function (u) { if (!u || seen[u]) return false; seen[u] = 1; return true; }); }
      blk.querySelectorAll('.chip').forEach(function (c) { var on = r.units.indexOf(c.dataset.u) >= 0; c.classList.toggle('primary', on); });
      var n = r.units.length, c = blk.querySelector('.cnt');
      if (r.manual) { c.textContent = n + ' unit' + (n === 1 ? '' : 's'); c.style.color = n ? '#2c6e46' : '#6b7686'; document.querySelector('td.rq[data-i="' + i + '"]').textContent = n || ''; }
      else { c.textContent = n + ' of ' + r.qty + ' picked'; c.style.color = n === r.qty ? '#2c6e46' : '#8e2c27'; }
      document.querySelector('td.ru[data-i="' + i + '"]').innerHTML = unitsCell(r);
      var sk = skippedInfo(p); $('iSkBox').innerHTML = skBoxHtml(sk); renderEx();
    }
    var first = box.querySelector('.needu');
    if (first) needToggle = function (u) { var r = p.rows[+first.dataset.i], k = r.units.indexOf(u); if (k >= 0) r.units.splice(k, 1); else r.units.push(u); first.querySelector('.nu').value = r.units.join(', '); first.querySelector('.nu').dispatchEvent(new Event('input')); };
    box.querySelectorAll('.needu').forEach(function (blk) {
      var r = p.rows[+blk.dataset.i]; blk.querySelector('.nu').value = r.units.join(', ');
      var rm = blk.querySelector('.nrm');
      if (rm) rm.addEventListener('click', function () {   // drop this line from the import; what was typed in the fields stays, and the amount is left as it is
        var keep = {}; ['iV', 'iN', 'iD', 'iA', 'iF', 'iT', 'iTot', 'iNotes'].forEach(function (id) { if ($(id)) keep[id] = $(id).value; });
        p.rows.splice(+blk.dataset.i, 1); render();
        Object.keys(keep).forEach(function (id) { if ($(id)) { $(id).value = keep[id]; $(id).dispatchEvent(new Event('input')); $(id).dispatchEvent(new Event('change')); } });
        var tot = 0; p.rows.forEach(function (x) { if (!isFuelRow(x)) tot += x.units.length || (x.qty > 0 ? 0 : 0); }); if ($('iUn')) { $('iUn').value = unitsLeft(p, tot || p.rows.filter(function (x) { return !isFuelRow(x); }).length); $('iUn').dispatchEvent(new Event('input')); }
      });
      blk.querySelector('.nu').addEventListener('input', function () { sync(blk, true); });
      if (blk.querySelector('.nt')) blk.querySelector('.nt').addEventListener('change', function () { r.assetType = this.value; sync(blk, false); });
      blk.querySelectorAll('.chip').forEach(function (c) { c.addEventListener('click', function () {
        var u = c.dataset.u, k = r.units.indexOf(u); if (k >= 0) r.units.splice(k, 1); else r.units.push(u); blk.querySelector('.nu').value = r.units.join(', '); sync(blk, false); }); });
      sync(blk, false);
    });
  }
  function render() {
    var p = scan.parsed, fuel = p.fuel || 0, baseAmt = r2((p.subtotal != null ? p.subtotal : 0) - fuel);
    if (!p.rows.some(function (r) { return !isFuelRow(r); })) p.rows.push({manual: true, activity: 'Washed (added by you)', desc: '', qty: 0, rate: null, amount: baseAmt, units: [], assetType: 'Truck'});   // no wash line was read: let the units be typed in
    var sk = skippedInfo(p);
    var vopts = '<option value="">Choose the vendor&hellip;</option>' + VENDORS.map(function (v) { return '<option value="' + esc(v.VendorName) + '"' + (+v.VendorID === +scan.vendorId ? ' selected' : '') + '>' + esc(v.VendorName) + '</option>'; }).join('');
    var h = '<div class="impcard"><h3>' + (queue.length > 1 ? 'Invoice ' + (qi + 1) + ' of ' + queue.length + ' &mdash; ' : '') + esc(scan.file) + '</h3>';
    h += '<div class="cost"><label>Vendor<select id="iV" style="display:block;margin-top:3px;padding:6px 8px;border:1px solid #cdd3dc;border-radius:5px;font:13px \'Helvetica Neue\',Arial,sans-serif;width:260px">' + vopts + '</select></label>' +
      '<label>Invoice #<input id="iN" value="' + esc(p.number) + '"></label><label>Invoice date<input type="date" id="iD" value="' + esc(p.date) + '"></label>' +
      '<label>Units<input id="iUn" inputmode="numeric" style="width:60px" value="' + (p.rows || []).reduce(function (n, x) { return isFuelRow(x) ? n : n + (+x.qty || 0); }, 0) + '" title="How many units the amount is for"></label>' +
      '<label>Amount (washes)<input id="iA" inputmode="decimal" value="' + fnum(baseAmt) + '"></label><span class="hint" id="iEach"></span><label>Fuel surcharge<input id="iF" inputmode="decimal" value="' + fnum(p.fuel) + '"></label>' +
      '<label>Tax (HST)<input id="iT" inputmode="decimal" value="' + fnum(p.tax) + '"></label><label>Total<input id="iTot" inputmode="decimal" value="' + fnum(p.total) + '"></label>' +
      '<label>Notes<input class="w2" id="iNotes" maxlength="500" value="' + esc('PDF ' + scan.file) + '"></label></div>';
    if (p.serviceDates.length) h += '<div class="muted" style="font-size:12px;margin-bottom:6px">Service date' + (p.serviceDates.length > 1 ? 's' : '') + ': ' + p.serviceDates.map(fdate).join(', ') + '</div>';
    h += '<div id="iSkBox"></div>';
    if (scan.ai) h += '<div class="warnbox">This photo was read by AI, handwriting included, and can make mistakes. Check the invoice number, date, amount and every unit number against the picture below before saving.' + ((scan.uncertain || []).length ? '<br><b>It was not sure about:</b> ' + scan.uncertain.map(esc).join('; ') : '') + '</div>';
    else if (scan.ocr) h += '<div class="warnbox">This invoice is a picture, so its text was read by the computer and may have mistakes. Check the invoice number, date, amount and every unit number against the picture below before saving.' + (scan.aiNote ? '<br>The AI reader was not used: ' + esc(scan.aiNote) : '') + '</div>';
    h += '<div class="muted" style="font-size:12px;margin-bottom:6px">Invoice layout: ' + esc(scan.styleLabel || '') + (scan.styleFromVendor ? ' (set on the vendor)' : ' (worked out from the PDF)') + '</div>';
    h += '<table><thead><tr><th>Activity</th><th>Units</th><th class="n">Qty</th><th class="n">Rate</th><th class="n">Amount</th></tr></thead><tbody>' + p.rows.map(function (r, ri) {
      return '<tr><td>' + esc(r.activity) + '</td><td class="ru" data-i="' + ri + '">' + unitsCell(r) + '</td><td class="n rq" data-i="' + ri + '">' + (r.manual ? '' : r.qty) + '</td><td class="n rr" data-i="' + ri + '">' + money(r.rate) + '</td><td class="n">' + money(r.amount) + '</td></tr>'; }).join('') + '</tbody></table>';
    if (sk.skipped.length) h += '<div class="muted" style="font-size:12px;margin-top:6px">Not imported (800&ndash;899): ' + sk.skipped.map(esc).join(', ') + '.</div>';
    var viewer = '';
    if (scan.pages && scan.pages.length) viewer = '<details class="invview" open style="margin:14px 0 4px;border-top:1px solid var(--line);padding-top:10px"><summary style="cursor:pointer;font-size:12.5px;color:var(--navy);font-weight:600">View the invoice (' + scan.pages.length + ' page' + (scan.pages.length === 1 ? '' : 's') + ')</summary><div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:6px">' +
      scan.pages.map(function (src, i) { return '<img class="pgimg" src="' + src + '" alt="Page ' + (i + 1) + '" title="Page ' + (i + 1) + ' - click to enlarge" style="width:240px;border:1px solid #cdd3dc;border-radius:4px;cursor:zoom-in;background:#fff">'; }).join('') + '</div></details>';
    h += '<div id="iNeed">' + needHtml(p) + '</div><div id="iEx"></div><div id="iLn"></div><div id="iSave"></div>' + viewer + '</div>';  // the invoice images sit at the bottom

    $('impOut').innerHTML = h;
    ['iV', 'iN'].forEach(function (id) { $(id).addEventListener('change', checkEx); });
    $('iSkBox').innerHTML = skBoxHtml(sk);
    $('iSkBox').addEventListener('change', function (e) {   // leave out (or put back) the amount for the 800-899 units
      if (e.target.id !== 'iSk') return;
      var sk2 = skippedInfo(p), a = baseAmt - (e.target.checked ? sk2.amt : 0), f = p.fuel || 0; $('iA').value = fnum(a); $('iT').value = fnum(r2((a + f) * 0.13)); $('iTot').value = fnum(r2(a + f + r2((a + f) * 0.13)));
      var un = parseInt($('iUn').value, 10) || 0; $('iUn').value = Math.max(0, un + (e.target.checked ? -1 : 1) * sk2.skipped.length); $('iUn').dispatchEvent(new Event('input'));   // Units follows the amount
      renderEx();
    });
    document.querySelectorAll('.pgimg').forEach(function (im) { im.addEventListener('click', function () { var big = im.style.width !== '240px'; im.style.width = big ? '240px' : '760px'; im.style.cursor = big ? 'zoom-in' : 'zoom-out'; im.style.maxWidth = '100%'; }); });
    wireNeed(p);
    function num(id) { var x = parseFloat(String($(id).value).replace(/[$,\s]/g, '')); return isNaN(x) ? 0 : x; }
    function eachI() { var n = parseInt($('iUn').value, 10), a = num('iA'); $('iEach').textContent = n > 0 && a > 0 ? n + ' units, ' + money(a) + ' = ' + money(r2(a / n)) + ' each' : ''; }
    $('iUn').addEventListener('input', eachI); $('iA').addEventListener('input', eachI); eachI();
    ['iA', 'iF'].forEach(function (id) { $(id).addEventListener('input', function () {   // typing a new amount or fuel surcharge re-works the tax (13%) and total
      var t = r2((num('iA') + num('iF')) * 0.13); $('iT').value = fnum(t); $('iTot').value = fnum(r2(num('iA') + num('iF') + t)); renderEx(); }); });
    $('iT').addEventListener('input', function () { $('iTot').value = fnum(r2(num('iA') + num('iF') + num('iT'))); renderEx(); });   // typing the tax re-works the total
    ['iTot', 'iD'].forEach(function (id) { $(id).addEventListener('input', renderEx); });
    renderEx();
  }
  function checkEx() {
    var v = $('iV').value, n = $('iN').value.trim(); ex = null; exLines = [];
    if (!v || !n) { renderEx(); return; }
    api('GET', {action: 'invoice', vendor: v, number: n}).then(function (j) { if (j.success) { ex = j.invoice; exLines = j.lines.map(function (l) { return {AssetType: l.atype, Unit: l.unit, WashDate: l.d}; }); } renderEx(); });
  }
  function renderEx() {
    var p = scan.parsed, sk = skippedInfo(p), cur = document.querySelector('input[name=iMode]:checked'), keepMode = cur ? cur.value : '';
    var hasCost = ex && ex.CostSource != null && ex.CostSource !== '', h = '';
    var kept = sk.kept.map(function (k) { return k.u; }), logu = exLines.map(function (l) { return String(l.Unit).trim(); }).filter(function (u) { return !/^8\d\d[A-Z]{0,2}$/.test(u); });
    // a unit washed on two dates (Done-Rite lists the same trucks twice) is only on the log for a date if that date is there too
    var same = function (k, l) { return String(l.Unit).trim() === k.u && (!k.d || !l.WashDate || l.WashDate === k.d); };
    var onLog = function (k) { return exLines.some(function (l) { return same(k, l); }); };
    if (!$('iV').value) h += '<div class="warnbox">Choose the vendor this invoice is from.</div>';
    else if (!ex) h += '<div class="warnbox">This invoice (vendor + number) is not on the wash log yet. The cost will be saved against a new invoice with no units; the units appear when the wash log that lists them is uploaded.</div>';
    else {
      var missing = sk.kept.filter(function (k) { return !onLog(k); }).map(function (k) { return k.u + (k.d ? ' (' + fdate(k.d) + ')' : ''); }), extra = logu.filter(function (u, i) { var l = exLines.filter(function (x) { return String(x.Unit).trim() === u; }); return !sk.kept.some(function (k) { return l.some(function (x) { return same(k, x); }); }); });
      h += '<div class="' + (missing.length || extra.length ? 'warnbox' : 'okbox') + '">On the wash log: ' + logu.length + ' unit' + (logu.length === 1 ? '' : 's') + ' (' + (ex.FirstWash ? fdate(ex.FirstWash) + (ex.LastWash && ex.LastWash !== ex.FirstWash ? ' &ndash; ' + fdate(ex.LastWash) : '') : 'no dates') + '). The PDF lists ' + kept.length + ' to import. ' +
        (missing.length || extra.length ? (missing.length ? 'On the PDF but not on the log: ' + missing.map(esc).join(', ') + '. ' : '') + (extra.length ? 'On the log but not on the PDF: ' + extra.map(esc).join(', ') + '.' : '') : 'They match.') + '</div>';
      if (exLines.length) {
        var onPdf = {}; kept.forEach(function (u) { onPdf[u] = 1; }); var pick = !!$('iNeed') && !!$('iNeed').querySelector('.needu');
        h += '<div style="margin:6px 0 10px"><div class="muted" style="font-size:12px;margin-bottom:4px">Already on the wash log for this invoice (' + exLines.length + ')' + (pick ? ' &mdash; click one to add it to the units washed above' : ' &mdash; click one to add it to or take it off the PDF units') + ':</div><div style="display:flex;flex-wrap:wrap;gap:6px">' +
          exLines.map(function (l) { var u = String(l.Unit).trim(), sk8 = /^8\d\d[A-Z]{0,2}$/.test(u), m = sk.kept.some(function (k) { return same(k, l); }) ? 1 : 0;
            return '<button type="button" class="btn logchip" data-u="' + esc(u) + '" style="padding:3px 9px;font-size:12px;' + (m ? 'background:#e3f3e8;border-color:#b9dcc6;' : sk8 ? 'opacity:.55;' : 'background:#fdf0dc;border-color:#f0d3a4;') + '" title="' + esc((l.AssetType || '') + (l.WashDate ? ', washed ' + fdate(l.WashDate) : '') + (m ? ' - on the PDF' : sk8 ? ' - 800-899, not imported' : ' - not on the PDF')) + '">' + esc(u) + (l.WashDate ? ' <span class="muted" style="font-size:11px">' + fdate(l.WashDate) + '</span>' : '') + '</button>'; }).join('') + '</div></div>';
      }
      if (hasCost) {
        var cell = function (v) { return v == null || v === '' ? '<span class="muted">blank</span>' : money(v); };
        h += '<div class="warnbox" style="margin-bottom:6px"><strong>This invoice already has a cost saved</strong> (' + esc(ex.CostSource) + (ex.CostEnteredBy ? ' by ' + esc(ex.CostEnteredBy) : '') + (ex.CostEnteredOn ? ' on ' + fdate(ex.CostEnteredOn) : '') + ').</div>' +
          '<table><thead><tr><th></th><th>Invoice date</th><th class="n">Amount</th><th class="n">Fuel</th><th class="n">Tax</th><th class="n">Total</th></tr></thead><tbody>' +
          '<tr><td>Saved</td><td>' + (ex.InvoiceDate ? fdate(ex.InvoiceDate) : '<span class="muted">blank</span>') + '</td><td class="n">' + cell(ex.Amount) + '</td><td class="n">' + cell(ex.FuelSurcharge) + '</td><td class="n">' + cell(ex.Tax) + '</td><td class="n">' + cell(ex.Total) + '</td></tr>' +
          '<tr><td>From the PDF</td><td>' + ($('iD').value ? fdate($('iD').value) : '') + '</td><td class="n">' + cell($('iA').value) + '</td><td class="n">' + cell($('iF').value) + '</td><td class="n">' + cell($('iT').value) + '</td><td class="n">' + cell($('iTot').value) + '</td></tr></tbody></table>' +
          '<div class="modes"><label><input type="radio" name="iMode" value="replace"' + (keepMode === 'replace' ? ' checked' : '') + '> Replace the saved cost</label><label><input type="radio" name="iMode" value="update"' + (keepMode === 'update' ? ' checked' : '') + '> Update (fill in only what is blank)</label><label><input type="radio" name="iMode" value="skip"' + (keepMode === 'skip' ? ' checked' : '') + '> Skip this invoice</label></div>';
      }
    }
    $('iEx').innerHTML = h;
    $('iEx').querySelectorAll('.logchip').forEach(function (c) { c.addEventListener('click', function () { if (needToggle) needToggle(c.dataset.u); else chipToggle(c.dataset.u); }); });
    fillNeedLog(p);
    var ln = $('iLn');
    if ($('iLnOn')) { lnOn = $('iLnOn').checked; lnDate = $('iLnD').value; document.querySelectorAll('#iLn .lu').forEach(function (r) { lnU[r.dataset.o] = {on: r.querySelector('input[type=checkbox]').checked, v: r.querySelector('input[type=text]').value}; }); }
    var miss = $('iV').value ? sk.kept.filter(function (k) { return !onLog(k); }) : [];
    if (miss.length) {
      var multi = p.serviceDates && p.serviceDates.length > 1;
      ln.innerHTML = '<div class="okbox" style="background:#f3f6fb;border-color:#d4dded"><label style="display:flex;gap:6px;align-items:center;text-transform:none;letter-spacing:0;color:var(--ink);font-size:13px"><input type="checkbox" id="iLnOn" style="width:auto;margin:0"' + (lnOn ? ' checked' : '') + '> Create wash records for units not on the wash log</label>' +
        '<div style="margin:8px 0 2px;font-size:12.5px">' + miss.map(function (k) { var st = lnU[k.u + '|' + k.d] || {on: true, v: k.u};
          return '<div class="lu" data-o="' + esc(k.u + '|' + k.d) + '" data-t="' + esc(k.t) + '" style="display:flex;gap:8px;align-items:center;margin:3px 0"><input type="checkbox" style="width:auto;margin:0"' + (st.on ? ' checked' : '') + '><span class="muted" style="width:50px">' + esc(k.t) + '</span><input type="text" maxlength="10" value="' + esc(st.v) + '" style="width:90px;padding:4px 6px" title="Correct the unit number here if the PDF has it wrong">' + (k.d ? '<input type="date" class="lud" value="' + esc(k.d) + '" style="width:auto;padding:4px 6px" title="The date on this invoice line">' : '') + '</div>'; }).join('') + '</div>' +
        '<div style="margin-top:6px;font-size:12.5px">Washed on <input type="date" id="iLnD" value="' + esc(lnDate) + '" style="width:auto;display:inline-block;padding:4px 6px"> ' + (multi ? '<span class="muted">The PDF shows several service dates (' + p.serviceDates.map(fdate).join(', ') + '); units with their own date above use it, the rest use this one.</span>' : '<span class="muted">Used for every unit above. Untick a unit to leave it out, or type over its number to correct it.</span>') + '</div></div>';
    } else ln.innerHTML = '';
    $('iSave').innerHTML = '<button type="button" class="btn primary" id="iGo"' + (hasCost ? ' disabled' : '') + '>' + (hasCost ? 'Apply' : 'Save cost') + '</button> <button type="button" class="btn" id="iNo">Skip this file</button><span class="msg" id="iMsg"></span>';
    $('iNo').addEventListener('click', function () { advance('skipped'); });
    document.querySelectorAll('input[name=iMode]').forEach(function (r) { r.addEventListener('change', function () { $('iGo').disabled = false; var sel = this.value; $('iGo').textContent = sel === 'skip' ? 'Skip' : sel === 'update' ? 'Update' : 'Replace'; }); });
    if (keepMode) { $('iGo').disabled = false; $('iGo').textContent = keepMode === 'skip' ? 'Skip' : keepMode === 'update' ? 'Update' : 'Replace'; }
    $('iGo').addEventListener('click', function () {
      var m = $('iMsg'), v = function (id) { return $(id).value; }, mode = hasCost ? (document.querySelector('input[name=iMode]:checked') || {}).value : 'new';
      if (!v('iV') || !v('iN').trim()) { m.className = 'msg'; m.textContent = 'Choose the vendor and enter the invoice number'; return; }
      if (mode !== 'skip' && String(v('iA')).trim() === '') { m.className = 'msg'; m.textContent = 'Enter the amount'; return; }
      var post = {action: 'importCost', mode: mode, vendor: v('iV'), number: v('iN').trim(), date: v('iD'), amount: v('iA'), fuel: v('iF'), tax: v('iT'), total: v('iTot'), notes: v('iNotes')};
      if (mode !== 'skip' && $('iLnOn') && $('iLnOn').checked) {
        var needD = false; document.querySelectorAll('#iLn .lu').forEach(function (r) { var lu = r.querySelector('.lud'); if (r.querySelector('input[type=checkbox]').checked && !(lu && lu.value)) needD = true; });
        if (needD && !$('iLnD').value) { m.className = 'msg'; m.textContent = 'Enter the date the units were washed'; return; }
        post.addLines = '1'; post.washDate = $('iLnD').value; post.file = scan.file;
        var us = [], bad = '';
        document.querySelectorAll('#iLn .lu').forEach(function (r) { if (!r.querySelector('input[type=checkbox]').checked) return; var u = r.querySelector('input[type=text]').value.trim().toUpperCase(); if (!/^[0-9A-Z\-]{1,10}$/.test(u)) bad = 'Check the unit number "' + u + '"'; else { var lu = r.querySelector('.lud'); us.push({t: r.dataset.t, u: u, d: lu ? lu.value : ''}); } });
        if (bad) { m.className = 'msg'; m.textContent = bad; return; }
        post.units = JSON.stringify(us); if (!us.length) delete post.addLines;
      }
      m.className = 'msg'; m.textContent = 'Saving…';
      api('POST', post).then(function (j) {
        if (!j.success) { m.textContent = j.error || 'Not saved'; return; }
        qLines += +j.linesAdded || 0;
        advance(mode === 'skip' ? 'skipped' : 'saved');
      });
    });
  }
<?php elseif (!$loadError): ?>
  var L = <?= json_encode($lines, $J) ?>, ustate = {key: 'd', dir: -1};
  var costed = L.filter(function (r) { return r.hc && r.t != null; }), sum = 0; costed.forEach(function (r) { sum += r.t; });
  $('stats').innerHTML = L.length ? stat('Washes', L.length) + stat('With a cost', costed.length) + stat('No cost yet', L.length - costed.length, L.length - costed.length) + stat('Total cost', money(sum)) + stat('Average per wash', costed.length ? money(sum / costed.length) : '') +
    stat('First wash', fdate(L[L.length - 1].d)) + stat('Last wash', fdate(L[0].d)) : '';
  var UC = {};   // open year / month keys; everything starts folded
  function sumDraw() {
    var Y = {}, yo = [];
    L.forEach(function (r) { var y = r.d.slice(0, 4), m = r.d.slice(0, 7); var Yg = Y[y] = Y[y] || {n: 0, c: 0, cn: 0, wa: 0, fs: 0, tx: 0, M: {}, mo: []}; var Mg = Yg.M[m];
      if (!Mg) { Mg = Yg.M[m] = {n: 0, c: 0, cn: 0, wa: 0, fs: 0, tx: 0, D: []}; Yg.mo.push(m); }
      [Yg, Mg].forEach(function (g) { g.n++; if (r.hc && r.t != null) { g.c += r.t; g.cn++; g.wa += +r.wa || 0; g.fs += +r.fs || 0; g.tx += +r.tx || 0; } }); Mg.D.push(r); });
    var h = '', tot = function (g) { return '<td class="n">' + g.n + '</td><td class="n">' + (g.cn ? money(g.wa) : '') + '</td><td class="n">' + (g.cn ? money(g.fs) : '') + '</td><td class="n">' + (g.cn ? money(g.tx) : '') + '</td><td class="n"><b>' + (g.cn ? money(g.c) : '') + '</b></td><td class="n">' + (g.cn ? money(g.c / g.cn) : '') + '</td>'; };
    Object.keys(Y).sort().reverse().forEach(function (y) { var Yg = Y[y], yOpen = !!UC[y];
      h += '<tr class="grp' + (yOpen ? '' : ' coll') + '" style="--lvl:0" data-k="' + y + '"><td colspan="2">' + y + '</td>' + tot(Yg) + '</tr>';
      if (!yOpen) return;
      Yg.mo.sort().reverse().forEach(function (m) { var Mg = Yg.M[m], mOpen = !!UC[m];
        h += '<tr class="grp' + (mOpen ? '' : ' coll') + '" style="--lvl:1" data-k="' + m + '"><td colspan="2">' + MON[+m.slice(5) - 1] + ' ' + y + '</td>' + tot(Mg) + '</tr>';
        if (!mOpen) return;
        Mg.D.slice().sort(function (a, b) { return a.d < b.d ? 1 : a.d > b.d ? -1 : 0; }).forEach(function (r) {
          h += '<tr><td style="padding-left:' + (10 + 2 * 22 + 14) + 'px">' + fdate(r.d) + '</td><td>' + esc(r.v) + (r.n ? ' &middot; #' + esc(r.n) : '') + '</td><td class="n">1</td>' + (r.hc && r.t != null ? '<td class="n">' + money(r.wa) + '</td><td class="n">' + money(r.fs) + '</td><td class="n">' + money(r.tx) + '</td><td class="n"><b>' + money(r.t) + '</b></td>' : '<td class="n muted" colspan="4">no cost yet</td>') + '<td></td></tr>'; }); }); });
    $('sumTbl').tBodies[0].innerHTML = h;
  }
  function lDraw() {
    $('tbl').tBodies[0].innerHTML = sortRows(L, ustate.key, ustate.dir).map(function (r) {
      return '<tr><td>' + fdate(r.d) + '</td><td>' + esc(r.v) + '</td><td>' + esc(r.n) + '</td><td>' + fdate(r.idate) + '</td><td class="n">' + r.uo + '</td><td>' + esc(r.sm) + '</td>' +
        '<td class="n">' + (r.hc ? money(r.wa) : '') + '</td><td class="n">' + (r.hc ? money(r.fs) : '') + '</td><td class="n">' + (r.hc ? money(r.tx) : '') + '</td><td class="n">' + (r.hc ? money(r.t) : '<span class="muted">no cost yet</span>') + '</td></tr>'; }).join('');
    paintHead($('tbl'), ustate);
  }
  if ($('tbl')) {
    headSort($('tbl'), ustate, lDraw); lDraw(); sumDraw();
    $('sumTbl').tBodies[0].addEventListener('click', function (e) { var tr = e.target.closest('tr.grp'); if (!tr) return; UC[tr.dataset.k] = !UC[tr.dataset.k]; sumDraw(); });
    $('uExp').addEventListener('click', function () { L.forEach(function (r) { UC[r.d.slice(0, 4)] = UC[r.d.slice(0, 7)] = true; }); sumDraw(); });
    $('uCol').addEventListener('click', function () { UC = {}; sumDraw(); });
  }
<?php endif; ?>
})();
</script>
</body>
</html>
