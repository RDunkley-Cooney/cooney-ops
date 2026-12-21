<?php
/**
 * Fuel Broker Chargeback -- a billing-ready statement of what each Broker-owned truck
 * (dbo.VehicleAssetInfo.Owned = 'Broker') should be charged for its fuel, at the Broker
 * rate table (dbo.FuelPrice.BrokerYard/BrokerCardlock) rather than the Company one.
 *
 * Split out from the Fuel Summary Report (which also shows a "Broker Cost" column, for
 * at-a-glance visibility) because this is a different job: a chargeback statement scoped
 * to ONLY the trucks it's actually meant to be billed against, broken down by how much
 * was bought at a yard-type location vs a cardlock-type one (each billed at its own
 * Broker rate), not a side-by-side comparison of pricing modes across the whole fleet.
 *
 * Same per-purchase rate logic as fuel_price_mode_expr('Broker') in
 * ../summary/api/data.php: a purchase at an External-flagged location
 * (dbo.FuelLocationXref.SupplierType) is billed at BrokerCardlock, everything else at
 * BrokerYard. Computed directly here (not by calling that file) since this page needs
 * the yard/cardlock split broken out, not just the combined total that function returns.
 *
 * One row per Unit/Month (dbo.FuelTaxData's own grain, same as the main report), with
 * each row expandable to its individual dbo.FuelDetail purchases -- reusing
 * ../summary/api/data.php?mode=detail for that drill-down rather than duplicating it,
 * since that endpoint already returns Broker unit price/cost per purchase (see this
 * project's fuel_price_mode_expr() for 'Broker').
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-broker-chargeback');
$pdo = get_pdo(); // report_ro -- read-only page, no writes here at all.

// Broker-only rows across all of history -- small dataset (one row per Broker-owned
// unit per month it has fuel tax data for, not per purchase), so like Fuel Price
// History this embeds everything once and filters/sorts client-side rather than
// round-tripping to the server per filter change. The OUTER APPLY mirrors
// fuel_cost_apply_sql()'s tie-break (latest StartDate wins on an overlapping range) but
// only computes the Broker rate, split by purchase type.
$orderFuelError = null;
$brokerSql = "
    SELECT
        FuelTaxData.id,
        FuelTaxData.VehicleNumber,
        CONVERT(varchar(10), FuelTaxData.PeriodStartDate, 120) AS PeriodStartDate,
        CONVERT(varchar(10), FuelTaxData.PeriodEndDate, 120) AS PeriodEndDate,
        FuelTaxData.TotalLitres,
        FuelTaxData.TotalMiles,
        FuelTaxData.TotalKm,
        FuelTaxData.TotalGallons,
        FuelTaxData.FuelEconomyMPG,
        FuelTaxData.FuelEconomyL100km,
        bc.YardLitres, bc.YardCost, bc.YardCostCompany, bc.CardlockLitres, bc.CardlockCost, bc.CardlockCostCompany/*DOM_COL*//*DRV_COL*//*ORDER_COLS*/
    FROM " . fuel_tax_src() . " AS FuelTaxData
    JOIN dbo.VehicleAssetInfo va ON va.Number = FuelTaxData.VehicleNumber AND va.Owned = 'Broker'
    OUTER APPLY (
        SELECT
            SUM(CASE WHEN flx.SupplierType = 'External' THEN 0 ELSE fd.Litres END) AS YardLitres,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN fd.Litres * pr.BrokerCardlock ELSE fd.Litres * pr.BrokerYard END
                ) - SUM(CASE WHEN flx.SupplierType = 'External' THEN fd.Litres * pr.BrokerCardlock ELSE 0 END) AS YardCost,
            -- Same yard/cardlock split as YardCost/CardlockCost above, but the Company side
            -- (the figure the Difference column subtracts from the Broker amount): yard
            -- fuel is ALWAYS litres x the Fuel Pricing yard-rate lookup (BellevilleYard/BrantfordYard by location); an External
            -- (cardlock) purchase uses its recorded " . fuel_detail_src() . " price when it has one
            -- (TotalCost, else litres x CostPerLitre) and the FCAPrice lookup otherwise.
            -- Same rule as the Combined mode in fuel/summary/api/data.php's fuel_cost_expr().
            SUM(CASE WHEN flx.SupplierType = 'External'
                     THEN COALESCE(NULLIF(fd.TotalCost, 0), fd.Litres * COALESCE(NULLIF(fd.CostPerLitre, 0), pr.FCAPrice))
                     ELSE fd.Litres * (CASE WHEN COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) LIKE '%Belleville%' THEN pr.BellevilleYard
                           WHEN COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) LIKE '%Bran%ford%' THEN pr.BrantfordYard
                           ELSE COALESCE(pr.BellevilleYard, pr.BrantfordYard) END) END)
                - SUM(CASE WHEN flx.SupplierType = 'External' THEN COALESCE(NULLIF(fd.TotalCost, 0), fd.Litres * COALESCE(NULLIF(fd.CostPerLitre, 0), pr.FCAPrice)) ELSE 0 END) AS YardCostCompany,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN fd.Litres ELSE 0 END) AS CardlockLitres,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN fd.Litres * pr.BrokerCardlock ELSE 0 END) AS CardlockCost,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN COALESCE(NULLIF(fd.TotalCost, 0), fd.Litres * COALESCE(NULLIF(fd.CostPerLitre, 0), pr.FCAPrice)) ELSE 0 END) AS CardlockCostCompany
        FROM " . fuel_detail_src() . " fd
        LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
        OUTER APPLY (SELECT (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrokerYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Cardlock' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrokerCardlock,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Branford Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrantfordYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Belleville Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BellevilleYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'FCA Monthly' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS FCAPrice) pr
        WHERE fd.VehicleNumber = FuelTaxData.VehicleNumber
          AND fd.PurchaseDate >= FuelTaxData.PeriodStartDate AND fd.PurchaseDate <= FuelTaxData.PeriodEndDate
    ) bc
    /*DRV_APPLY*/
    /*ORDER_APPLY*/
    ORDER BY FuelTaxData.VehicleNumber, FuelTaxData.PeriodStartDate
";
// Order Fuel Surcharge: the Fuel Surcharge billed on customer orders (dbo.OrdersReporting) whose
// Delivery Tractor is this unit and whose Delivery Date falls inside this unit's period (month).
// OrdersReporting stores tractors with a trailing "T" (e.g. 2404T) while FuelTaxData/VehicleAssetInfo
// use the bare number, so both spellings are accepted. If the report_ro login can't read that view
// the page still loads, just without this column's figures.
// Domicile (dbo.VehicleAssetInfo.Domicile, sql/67). The page still loads without the column.
$hasDomicile = false;
try { $hasDomicile = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn(); } catch (Throwable $e) { }
$brokerSql = str_replace('/*DOM_COL*/', ', va.Active AS AssetActive' . ($hasDomicile ? ', va.Domicile AS Domicile' : ''), $brokerSql);
// Driver name (dbo.DriverAssetInfo, sql/68): the driver whose Truck is this unit -- a current driver (no Last Day,
// or a Last Day still ahead) wins, otherwise the most recently departed. The page still loads without the table
// or without SELECT on it (run sql/66); the column is simply left out.
$hasDriver = false;
try { $hasDriver = (bool)$pdo->query("SELECT CASE WHEN OBJECT_ID('dbo.DriverAssetInfo','U') IS NOT NULL AND HAS_PERMS_BY_NAME('dbo.DriverAssetInfo','OBJECT','SELECT') = 1 THEN 1 ELSE 0 END")->fetchColumn(); } catch (Throwable $e) { }
$drvCol = $hasDriver ? ', drv.DriverName' : '';
$drvApply = $hasDriver ? "
    OUTER APPLY (
        SELECT TOP (1) di.[Driver] AS DriverName
        FROM dbo.DriverAssetInfo di
        WHERE di.[Truck] = FuelTaxData.VehicleNumber
        ORDER BY CASE WHEN di.[Last Day] IS NULL OR di.[Last Day] > CAST(GETDATE() AS date) THEN 0 ELSE 1 END, di.[Last Day] DESC, di.[Hire Date] DESC
    ) drv" : '';
$brokerSql = str_replace(['/*DRV_COL*/', '/*DRV_APPLY*/'], [$drvCol, $drvApply], $brokerSql);
$orderCols = ", oc.OrderFuel, oc.OrderCount";
$orderApply = "
    OUTER APPLY (
        SELECT SUM(o.[Fuel Surcharge]) AS OrderFuel, COUNT(*) AS OrderCount
        FROM [DBA].[dbo].[OrdersReporting] o
        WHERE o.[Order Status] = 'CMP' AND LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(FuelTaxData.VehicleNumber AS varchar(20)), CAST(FuelTaxData.VehicleNumber AS varchar(20)) + 'T')
          AND o.[Delivery Date Only] >= FuelTaxData.PeriodStartDate
          AND o.[Delivery Date Only] < DATEADD(day, 1, FuelTaxData.PeriodEndDate)
    ) oc";
try {
    $rows = $pdo->query(str_replace(['/*ORDER_COLS*/', '/*ORDER_APPLY*/'], [$orderCols, $orderApply], $brokerSql))->fetchAll();
} catch (PDOException $e) {
    $orderFuelError = 'Order fuel surcharge unavailable: ' . safe_err($e);
    $rows = $pdo->query(str_replace(['/*ORDER_COLS*/', '/*ORDER_APPLY*/'], '', $brokerSql))->fetchAll();
}

$chartData = array_map(function ($r) {
    $yardCost = $r['YardCost'] !== null ? (float) $r['YardCost'] : null;
    $cardlockCost = $r['CardlockCost'] !== null ? (float) $r['CardlockCost'] : null;
    $totalCost = ($yardCost !== null || $cardlockCost !== null) ? round((float) $yardCost + (float) $cardlockCost, 2) : null;
    return [
        'id' => (int) $r['id'],
        'unit' => $r['VehicleNumber'],
        'active' => !isset($r['AssetActive']) || $r['AssetActive'] === null ? true : ((int) $r['AssetActive'] === 1),
        'driver' => isset($r['DriverName']) && trim((string)$r['DriverName']) !== '' ? trim((string)$r['DriverName']) : null,
        'domicile' => isset($r['Domicile']) && trim((string)$r['Domicile']) !== '' ? trim((string)$r['Domicile']) : null,
        'start' => $r['PeriodStartDate'],
        'end' => $r['PeriodEndDate'],
        'litres' => $r['TotalLitres'] !== null ? (float) $r['TotalLitres'] : null,
        'gallons' => $r['TotalGallons'] !== null ? (float) $r['TotalGallons'] : null,
        'distance' => $r['TotalMiles'] !== null ? (float) $r['TotalMiles'] : null,
        'km' => $r['TotalKm'] !== null ? (float) $r['TotalKm'] : null,
        'economy' => $r['FuelEconomyMPG'] !== null ? (float) $r['FuelEconomyMPG'] : null,
        'economyL100km' => $r['FuelEconomyL100km'] !== null ? (float) $r['FuelEconomyL100km'] : null,
        'yardLitres' => $r['YardLitres'] !== null ? (float) $r['YardLitres'] : 0.0,
        'yardCost' => $yardCost,
        'yardCostCompany' => $r['YardCostCompany'] !== null ? (float) $r['YardCostCompany'] : null,
        'cardlockLitres' => $r['CardlockLitres'] !== null ? (float) $r['CardlockLitres'] : 0.0,
        'cardlockCost' => $cardlockCost,
        'cardlockCostCompany' => $r['CardlockCostCompany'] !== null ? (float) $r['CardlockCostCompany'] : null,
        'totalCost' => $totalCost,
        'orderFuel' => isset($r['OrderFuel']) && $r['OrderFuel'] !== null ? (float) $r['OrderFuel'] : null,
        'orderCount' => isset($r['OrderCount']) ? (int) $r['OrderCount'] : 0,
    ];
}, $rows);

// This user's saved column names (dbo.UserColumnNames, see sql/55). If the table doesn't exist yet
// (script not run) or can't be read, the page still works and keeps names in this browser only.
$colNamesServer = false;
$savedColNames = [];
try {
    $cu = current_user();
    $stNames = $pdo->prepare('SELECT ColumnKey, DisplayName FROM dbo.UserColumnNames WHERE UserID = :u AND PageKey = :p');
    $stNames->execute([':u' => (int)$cu['UserID'], ':p' => 'fuel-broker-chargeback']);
    foreach ($stNames->fetchAll() as $nr) {
        $savedColNames[$nr['ColumnKey']] = $nr['DisplayName'];
    }
    $colNamesServer = true;
} catch (Throwable $e) {
    $colNamesServer = false;
}

// This user's saved column order (dbo.UserColumnOrder, see sql/56). Same fallback as the names above.
$colOrderServer = false;
$savedColOrder = [];
try {
    $stOrder = $pdo->prepare('SELECT ColumnOrder FROM dbo.UserColumnOrder WHERE UserID = :u AND PageKey = :p');
    $stOrder->execute([':u' => (int)$cu['UserID'], ':p' => 'fuel-broker-chargeback']);
    $orderRow = $stOrder->fetch();
    if ($orderRow && $orderRow['ColumnOrder'] !== null && $orderRow['ColumnOrder'] !== '') {
        $savedColOrder = array_values(array_filter(explode(',', $orderRow['ColumnOrder']), 'strlen'));
    }
    $colOrderServer = true;
} catch (Throwable $e) {
    $colOrderServer = false;
}

$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Broker Chargeback';
$pageTitle = 'Broker Chargeback';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
?>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f5f8fc; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#e1e6ef; --green:#3f8f5f; --green2:#2c6e46; --red:#c1443f;
  }
  *{box-sizing:border-box;}
  .controls{display:flex; flex-wrap:wrap; align-items:flex-start; gap:10px; font-family:'Helvetica Neue',Arial,sans-serif;}
  .control-group{
    display:flex; flex-direction:column; align-items:center; gap:5px; padding:6px 10px;
    border:1px solid #33507a; border-radius:8px; background:rgba(28,52,87,.35);
  }
  .control-group.mbox{align-items:stretch; gap:5px;}
  .mbox > .control-group-label{text-align:left; font-weight:700;}
  .mbox .mrow{display:flex; align-items:center; justify-content:space-between; gap:12px;}
  .mbox .mrow .control-group-label{min-width:62px; text-align:left;}
  .control-group-label{
    font-size:9px; text-transform:uppercase; letter-spacing:.07em; color:#9aa5bb;
    white-space:nowrap; text-align:center;
  }
  .control-group-row{display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 12px; font-size:11.5px;
    cursor:pointer; letter-spacing:.02em; font-family:'Helvetica Neue',Arial,sans-serif; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .month-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer; max-width:160px;
  }
  .month-select:disabled{opacity:.45; cursor:not-allowed;}
  .month-select:focus{outline:2px solid var(--amber);}
  .date-range-box{
    display:flex; align-items:center; gap:6px; background:var(--navy2); border:1px solid #33507a;
    border-radius:6px; padding:5px 8px;
  }
  .date-input{
    background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px;
    padding:4px 6px; font-size:11px; font-family:'Helvetica Neue',Arial,sans-serif; color-scheme:dark;
  }
  .date-range-sep{color:#9aa5bb; font-size:10.5px;}
  .pick-btn, .small-btn{
    background:var(--amber); color:#241300; border:none; border-radius:5px; padding:5px 10px;
    font-size:11px; font-weight:700; cursor:pointer; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .small-btn{background:var(--navy2); color:#d8dee8; padding:5px 8px;}
  .unit-select{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:6px 10px; font-size:11.5px; font-family:'Helvetica Neue',Arial,sans-serif; cursor:pointer; max-width:200px;
  }

  /* This report's stat bar mirrors every $ column in the table below it (Yard/CL/Total
     x Company/Broker/Difference, plus the per-unit-of-fuel rates), so it runs many more
     tiles than the other Fuel reports' stat bars -- tighter padding, a narrower
     min-width and smaller type are what keep all of them on one line instead of
     wrapping or spilling past the window edge. */
  .stat-bar{display:flex; flex-wrap:nowrap; gap:0; background:#eef2f8; border-bottom:1px solid var(--line); font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat{padding:4px 5px; border-right:1px solid var(--line); flex:1 1 0; min-width:0; overflow:hidden;}
  .stat .k{font-size:6.8px; text-transform:uppercase; letter-spacing:.02em; color:var(--muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
  .stat .v{font-size:10.5px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style',Georgia,serif; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
  .stat .v.flag{color:var(--red);}

  /* Column selector -- a small checklist popover anchored under its button, same idea as
     the Fuel Summary Report's own Choose Columns popover. Lets the person show/hide any
     of the 17 data columns (Distance/Fuel/Economy/Yard+CL+Total $ triplets/the three
     per-fuel-unit rates) on the main table. Unit/Period stay fixed (not offered here)
     since they're the row's identity, not data to toggle off. */
  .columns-popover{
    position:absolute; top:calc(100% + 6px); left:0; z-index:900;
    background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 20px rgba(18,35,61,0.28);
    width:190px; padding:6px; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  /* Lives in the table toolbar (table-search), pinned to the right edge of that row --
     right-aligned so the popover opens under the button instead of running off the right
     side of the page. */
  .columns-popover.right-align{ left:auto; right:0; }
  #columnsGroup.in-table-toolbar{
    margin-left:auto; flex-direction:row; align-items:center; gap:8px;
    padding:0; border:none; background:none;
  }
  #columnsGroup.in-table-toolbar .control-group-label{ display:none; }
  .columns-popover label{
    display:flex; align-items:center; gap:7px; padding:5px 8px; border-radius:5px; cursor:pointer;
    font-size:12px; color:var(--ink);
  }
  .columns-popover label:hover{background:#f2f0e8;}
  .columns-popover input{margin:0; cursor:pointer;}
  .columns-popover-divider{height:1px; background:var(--line); margin:4px 2px;}

  /* A rate/cost recorded on the purchase itself (FuelDetail.TotalCost/CostPerLitre) rather
     than calculated off the Fuel Pricing table -- bold with an amber tint and a left bar. */
  .actual-val{font-weight:700; background:#fdf1d8; box-shadow:inset 3px 0 0 var(--amber2, #c98a14);}
  .body{flex:1; display:flex; flex-direction:column; min-height:0; background:#fff;}
  /* Column selector visibility -- a hidden column's cells (header or body, main table or
     a nested group/leaf drill-down table, since they all share these same data-col
     markers) collapse to nothing rather than just being blanked, so the remaining
     visible columns reclaim the space. A nested detail row's own <td colspan="N"> still
     lines up correctly: hidden columns contribute zero width, so the colspan simply ends
     up spanning exactly the visible columns' combined width. */
  .hide-col-distance [data-col="distance"],
  .hide-col-litres [data-col="litres"],
  .hide-col-economy [data-col="economy"],
  .hide-col-yardLitres [data-col="yardLitres"],
  .hide-col-yardCostCompany [data-col="yardCostCompany"],
  .hide-col-yardCost [data-col="yardCost"],
  .hide-col-yardDiff [data-col="yardDiff"],
  .hide-col-cardlockLitres [data-col="cardlockLitres"],
  .hide-col-cardlockCostCompany [data-col="cardlockCostCompany"],
  .hide-col-cardlockCost [data-col="cardlockCost"],
  .hide-col-cardlockDiff [data-col="cardlockDiff"],
  .hide-col-totalCost [data-col="totalCost"],
  .hide-col-totalCostCompany [data-col="totalCostCompany"],
  .hide-col-totalDiff [data-col="totalDiff"],
  .hide-col-orderFuel [data-col="orderFuel"],
  .hide-col-recouped [data-col="recouped"],
  .hide-col-companyRate [data-col="companyRate"],
  .hide-col-brokerRate [data-col="brokerRate"],
  .hide-col-rateDiff [data-col="rateDiff"]{
    display:none;
  }
  /* Same .table-search / .seg.small pattern as the Fuel Summary Report's in-table
     toolbar (its #groupBySeg) -- kept pixel-for-pixel identical for consistency
     across the two reports. */
  .table-search{
    padding:8px 14px; border-bottom:1px solid var(--line); display:flex; gap:8px; flex-wrap:wrap;
    align-items:center; flex-shrink:0; font-family:'Helvetica Neue',Arial,sans-serif;
  }
  .table-search .seg.small button{padding:5px 10px; font-size:10.5px;}
  .table-wrap{flex:1; overflow:auto;}
  table{width:auto; min-width:100%; border-collapse:collapse; font-size:11px; font-family:'Helvetica Neue',Arial,sans-serif;}
  /* This report has far more columns than the other Fuel reports (the Yard/Cardlock
     Company/Broker/Difference breakdown roughly doubles the usual column count), so
     unlike the single-line nowrap headers used elsewhere, headers here are allowed to
     wrap onto two lines -- a narrow column with a two-word header (e.g. "Yard
     Difference") is far narrower wrapped than forced onto one line, and that's what
     keeps the whole table from needing horizontal scrolling at normal window widths. */
  th{
    text-align:right; padding:5px 6px; background:#f5f8fc; color:var(--navy); font-size:8.5px;
    text-transform:uppercase; letter-spacing:.02em; font-weight:700; position:sticky; top:0;
    border-bottom:1px solid var(--line); white-space:normal; line-height:1.25; vertical-align:bottom;
  }
  th:first-child{text-align:left;}
  th[data-sort-key]{cursor:pointer; user-select:none;}
  th[data-sort-key]:hover{background:#eef2f8;}
  th.sorted{color:var(--amber2);}
  .sort-arrow{display:inline-block; width:9px; margin-left:2px; font-size:9px;}
  /* Editable column names: a pencil appears on a header on hover; clicking it swaps the label for a text box. */
  .th-edit{display:inline-block; margin-left:3px; font-size:9px; opacity:0; cursor:text; color:var(--muted);}
  th:hover .th-edit{opacity:.75;}
  .th-edit:hover{opacity:1; color:var(--amber2);}
  .th-edit-input{width:96%; min-width:60px; font:inherit; text-transform:inherit; letter-spacing:inherit; color:var(--navy);
    border:1px solid var(--amber2); border-radius:3px; padding:1px 3px; background:#fff;}
  /* Column drag-to-reorder: headers are draggable; the amber bar shows where the dragged column will land. */
  th.col-dragging{opacity:.4;}
  th.drop-before{box-shadow:inset 3px 0 0 var(--amber2);}
  th.drop-after{box-shadow:inset -3px 0 0 var(--amber2);}
  .columns-popover{width:240px;}
  .columns-popover .col-row{display:flex; align-items:center;}
  .columns-popover .col-row label{flex:1; min-width:0;}
  .columns-popover .col-move{display:flex; gap:2px; padding-right:2px;}
  .columns-popover .col-move button{width:20px; height:20px; padding:0; border:1px solid var(--line); border-radius:4px; background:#fff; color:var(--navy); font-size:9px; cursor:pointer; line-height:1;}
  .columns-popover .col-move button:hover:not(:disabled){background:#f2f0e8; border-color:var(--amber2);}
  .columns-popover .col-move button:disabled{opacity:.3; cursor:default;}
  .cb-toast{position:fixed; right:18px; bottom:18px; z-index:9999; background:#17212B; color:#fff; padding:8px 14px; border-radius:6px; font:12px 'Helvetica Neue',Arial,sans-serif; box-shadow:0 2px 8px rgba(0,0,0,.3);}
  .cb-toast.bad{background:#8b2f2b;}
  .columns-popover .cols-reset{padding:4px 8px 2px; font-size:11px;}
  .columns-popover .cols-reset a{color:var(--amber2); cursor:pointer; text-decoration:underline;}
  td{padding:4px 6px; border-top:1px solid var(--line); text-align:right; white-space:nowrap;}
  td:first-child{text-align:left;}
  tr.ub-row{cursor:pointer;}
  tr.ub-row:hover td{background:#f1f5fb;}
  tr.grp-row{cursor:pointer; font-weight:700;}
  tr.grp-row td{border-top:2px solid var(--line);}
  tr.grp-row:hover td{background:#f1f5fb;}
  tr.total-row td{border-top:2px solid var(--navy); font-weight:700; background:#f5f8fc;}
  .empty-state{text-align:center; padding:60px 20px; color:var(--muted); font-size:13px;}
  .chevron{display:inline-block; width:10px; color:var(--amber2); transition:transform .12s; flex-shrink:0;}
  tr.ub-row.expanded .chevron, tr.grp-row.expanded .chevron{transform:rotate(90deg);}
  /* The generic `table` rule above sets min-width:100% so a normal table always fills
     its container -- but this NESTED table is deliberately narrower than its container
     (indented by the 18px left margin below), so that min-width:100% would force it back
     out to the full container width and push the whole thing 18px past the edge. Without
     this override it's exactly the 18px of indentation that kept creeping back as
     unwanted horizontal scroll on every expanded group/unit row. */
  .detail-wrap table{margin:8px 0 8px 18px; width:calc(100% - 18px); min-width:0; box-shadow:inset 0 0 0 1px var(--line);}
  .detail-wrap th{position:static; background:#fff; color:var(--muted);}
  /* Grouped views: the group table and the unit/month table nested under each group row
     share ONE column grid (identical <colgroup> widths, fixed layout, no indent margin) so
     every number column from Miles rightward lines up exactly between the two title rows.
     The nested table's single lead cell (Period or Unit) spans the group table's three lead
     columns (Group/Units/Months); its indent is padding inside that cell instead of a margin
     on the table, which would shift every column. min-width keeps the fixed columns from
     being squeezed too narrow on a small window. */
  #cbGroupTable, .grp-detail-row > td > .detail-wrap > table{table-layout:fixed; width:100%; min-width:1400px;}
  .grp-detail-row > td{padding:0;}
  .grp-detail-row > td > .detail-wrap > table{margin:8px 0;}
  td.nested-lead, th.nested-lead{padding-left:24px; text-align:left;}
  .dsec{margin:6px 0 10px 18px;}
  .dsec-head{display:flex; align-items:center; gap:6px; padding:6px 10px; background:#f6f3ec; border:1px solid var(--line); border-radius:6px; cursor:pointer; user-select:none; font-weight:600; font-size:12px; color:var(--ink,#222);}
  .dsec-head:hover{background:#efe9dc;}
  .dsec-count{color:var(--muted); font-weight:400;}
  .dsec:not(.collapsed) > .dsec-head .chevron{transform:rotate(90deg);}
  .dsec.collapsed > .dsec-body{display:none;}
  .dsec .detail-wrap table, .dsec-body table{margin:6px 0 4px 0; width:100%;}
  .grp-detail-row > td > .detail-wrap .dsec-body table{table-layout:auto; min-width:0; width:100%;}
  .orders-table tr.pickup-only td{opacity:.5; font-style:italic;}
  .orders-table tfoot td{font-weight:700; border-top:2px solid var(--line);}
  .detail-empty, .detail-loading, .detail-note{padding:10px 18px; color:var(--muted); font-size:12px;}
  .num-bad{color:var(--red); font-weight:600;}
  /* ---- fuel shell: light filter panel, pills and a table card like the other Fuel pages ---- */
  #cbFilters_unused{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:8px 12px; flex:none; position:relative;}
  #cbFilters.collapsed{display:none;}
  #cbFilters .control-group{border:1px solid var(--line); background:#f8fafd;}
  .control-group-label, .cb-group-label, .control-group-hint, .date-range-sep{color:var(--muted);}
  .seg{border-color:var(--line);} .seg button{background:#fff; color:var(--ink); border-right-color:var(--line);} .seg button.active{background:var(--navy); color:#fff;} .seg button:hover:not(.active){background:#eef4fc;}
  .month-select, .unit-select, .small-btn, .date-range-box{background:#fff; color:var(--ink); border-color:var(--line);} .small-btn{border:1px solid var(--line);}
  .date-input{background:#fff; color:var(--ink); border-color:var(--line); color-scheme:light;}
  #cbStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(96px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important; align-content:start;}
  #cbStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important; overflow:visible !important;}
  #cbStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;}
  #cbStats .stat .v{font-size:16px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; font-family:inherit !important;}
  .yc-flow{display:grid; gap:6px; flex:1 1 auto; min-height:0; overflow:hidden; grid-template-columns:minmax(0,1fr); grid-template-rows:auto minmax(0,1fr);}
  .yc-flow.no-dom{grid-template-rows:minmax(0,1fr);}
  .yc-sec{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:6px 12px 8px; box-sizing:border-box; display:flex; flex-direction:column; margin:0 !important; min-height:0; overflow:hidden;}
  .yc-bar{display:flex; align-items:center; gap:8px; font:700 13px/20px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:var(--navy,#0e1a2e); margin:0 0 4px; min-height:26px; flex:none; user-select:none;}
  .yc-flow.yc-focus{grid-template-rows:minmax(0,1fr);} .yc-flow.yc-focus > .yc-sec:not(.yc-xl){display:none !important;} .yc-flow.yc-focus > .yc-xl{grid-row:1 !important; grid-column:1 !important;}
  .cb-hint{font-weight:400; font-size:11.5px; color:var(--muted,#6b7686);} .cb-tag{font-weight:600; color:var(--accent,#2b5d8a);} .cb-tag a{font-weight:400; font-size:11.5px; margin-left:8px; cursor:pointer; text-decoration:underline;}
  #cbDom tbody tr{cursor:pointer;} #cbDom tbody tr:hover td{background:#eef4fc;} #cbDom tbody tr.sel td{background:#dfe8f5 !important; font-weight:700;}
  .dbx-head .dbx-ctl{align-items:center; flex-wrap:nowrap; gap:6px; min-width:0;}
  .dbx-head .dbx-ctl select, .dbx-head .dbx-ctl input[type=date]{height:26px !important; box-sizing:border-box !important; font-size:12px !important; padding:2px 6px !important; line-height:1.1 !important;}
  .dbx-head .dbx-ctl > *{min-width:0; flex:0 1 auto; max-width:112px; font-size:12px !important;} .dbx-head .dbx-ctl > input[type=date]{max-width:118px;} .dbx-head .dbx-ctl > #unitSelect{max-width:140px;} .dbx-head .dbx-ctl > .dim{flex:none;}
  .dbx-head .dbx-ctl .seg button{height:26px; padding:0 10px; font-size:12px;}
  .dbx-head .dbx-ctl .date-range-box{height:26px; padding:0 6px; gap:5px;} .dbx-head .dbx-ctl .date-range-box .date-input{height:22px; max-width:118px;} .dbx-head .dbx-ctl .pick-btn, .dbx-head .dbx-ctl .small-btn{height:22px; padding:0 8px;}
  #cbSecT > .yc-bar{flex-wrap:nowrap; gap:12px;} #cbSecT > .yc-bar > .table-search{flex:1 1 auto; min-width:0; padding:0; border:0; margin:0;} #cbSecT > .yc-bar .cb-tag{white-space:nowrap;} #cbSecT > .yc-bar .fs-xb{margin-left:0 !important; flex:none;}
  #cbBody{padding:0; background:transparent; flex:1 1 0; min-height:0;}
  .ft-body{flex:1 1 0; min-height:0; overflow:auto;}
  #cbSecD:not(.yc-xl) #cbDom{flex:0 1 auto; max-height:42vh;}
  #cbDom table{width:100%; min-width:0; border-collapse:collapse; font-size:12px;}
  #cbDom th{height:25px; box-sizing:border-box; padding:4px 8px; background:#f5f8fc; color:#5b6472; font-size:10px; letter-spacing:.03em; border-bottom:1px solid #eceff4; cursor:default;}
  #cbDom td{padding:4px 8px; border-top:0; border-bottom:1px solid #eceff4; font-size:12px;}
  #cbDom thead td{position:sticky; top:25px; z-index:9; background:#fff; font-weight:700; border-bottom:0; box-shadow:inset 0 -2px 0 #12233d;}
  #cbDom td:first-child, #cbDom th:first-child{text-align:left; border-right:0;}
  #cbBody .table-search{padding:0 0 6px; border-bottom:0;}
  #cbBody th{padding:4px 6px; background:#f5f8fc; color:#5b6472; font-size:10px; letter-spacing:.03em; border-bottom:1px solid #eceff4;}
  #cbBody th[data-sort-key]:hover{background:#eef1f6;}
  #cbBody td{padding:4px 6px; border-top:0; border-bottom:1px solid #eceff4; font-size:12px;}
  .fx-stack{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  #unitsGroup.in-table-toolbar{margin-left:auto; flex-direction:row; align-items:center; gap:8px; padding:0; border:none; background:none;}
  #unitsGroup.in-table-toolbar > .control-group-label, #unitsGroup.in-table-toolbar .mrow .control-group-label{display:none;}
  #unitsGroup.in-table-toolbar .mrow{gap:0;}
  #unitsGroup + #columnsGroup{margin-left:0 !important;}
  .fs-xb{font:inherit; font-size:11px; font-weight:600; padding:3px 10px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
</style>
<?php
fuel_shell_start('fuel-broker-chargeback');
require_once __DIR__ . '/../../includes/fuel-table.php';
$rangeOpts = '<option value="all">All Data</option>'; foreach (ft_presets() as $k => $l) $rangeOpts .= '<option value="' . $k . '"' . ($k === 'thisyear' ? ' selected' : '') . '>' . h($l) . '</option>';
fuel_shell_head('Broker Chargeback', '<div class="dbx-ctl" id="cbCtl"><select id="rangeSel" class="month-select">' . $rangeOpts . '</select><input type="date" id="startDateInput" class="month-select" style="padding:2px 6px"><span class="dim">to</span><input type="date" id="endDateInput" class="month-select" style="padding:2px 6px"> <select id="monthSelect" class="month-select"> <option value="all">All Months</option> <option value="1">January</option> <option value="2">February</option> <option value="3">March</option> <option value="4">April</option> <option value="5">May</option> <option value="6">June</option> <option value="7">July</option> <option value="8">August</option> <option value="9">September</option> <option value="10">October</option> <option value="11">November</option> <option value="12">December</option> </select> <select id="quarterSelect" class="month-select"> <option value="all">All Quarters</option> <option value="Q1">Q1 (Jan&ndash;Mar)</option> <option value="Q2">Q2 (Apr&ndash;Jun)</option> <option value="Q3">Q3 (Jul&ndash;Sep)</option> <option value="Q4">Q4 (Oct&ndash;Dec)</option> </select><select id="unitSelect" class="month-select"> <option value="">All Broker Units</option> </select><select id="activeSelect" class="month-select"> <option value="">Both</option> <option value="1">Active</option> <option value="0">Inactive</option> </select></div>');
?>
  <div class="stat-bar" id="cbStats"></div>

  <div class="yc-flow" id="cbFlow">
<div class="yc-sec" id="cbSecD" style="display:none"><div class="yc-bar" title="The domicile is set per unit on Maintenance &gt; Vehicle Assets. Follows the date, unit and status filters.">Chargeback by domicile <span class="cb-hint">click a domicile to filter the units below</span></div><div class="ft-body" id="cbDom"></div></div>
<div class="yc-sec" id="cbSecT"><div class="yc-bar">Chargeback by unit<span id="cbUnitTag" class="cb-tag"></span>
    <div class="table-search">
      <div class="seg small" id="expandCollapseSeg">
        <button data-action="all">+ All</button>
        <button data-action="none">&minus; All</button>
      </div>
      <div class="seg small" id="groupBySeg">
        <button data-group="none" class="active">All Rows</button>
        <button data-group="unit">By Unit</button>
        <button data-group="month">By Month</button>
      </div>
      <div class="control-group mbox in-table-toolbar" id="unitsGroup">
        <span class="control-group-label">Units</span>
        <div class="mrow">
          <span class="control-group-label">Distance</span>
          <div class="seg" id="distanceUnitSeg">
            <button data-unit="mi" class="active">Miles</button>
            <button data-unit="km">Km</button>
          </div>
        </div>
        <div class="mrow">
          <span class="control-group-label">Fuel</span>
          <div class="seg" id="fuelUnitSeg">
            <button data-unit="gal" class="active">Gallons</button>
            <button data-unit="l">Litres</button>
          </div>
        </div>
        <div class="mrow">
          <span class="control-group-label">Fuel Economy</span>
          <div class="seg" id="economyUnitSeg">
            <button data-unit="mpg" class="active">Mpg</button>
            <button data-unit="l100km">L/100km</button>
          </div>
        </div>
      </div>
      <div class="control-group in-table-toolbar" id="columnsGroup" style="position:relative;">
        <div class="control-group-row">
          <button type="button" id="columnsBtn" class="small-btn">Choose Columns&hellip;</button>
        </div>
        <div class="columns-popover right-align" id="columnsPopover" style="display:none;"></div>
      </div>
    </div>
</div>
<div class="body" id="cbBody">
    <div class="table-wrap">
      <table id="cbTable">
        <thead>
          <tr id="cbTableHeadRow">
            <th data-sort-key="unit" style="text-align:left;">Unit<span class="sort-arrow"></span></th>
            <th data-sort-key="start">Period<span class="sort-arrow"></span></th>
            <th data-sort-key="distance" data-col="distance" id="thDistance"><span class="th-label">Distance</span><span class="sort-arrow"></span></th>
            <th data-sort-key="litres" data-col="litres" id="thLitres"><span class="th-label">Litres</span><span class="sort-arrow"></span></th>
            <th data-sort-key="economy" data-col="economy" id="thEconomy"><span class="th-label">Economy</span><span class="sort-arrow"></span></th>
            <th data-sort-key="yardLitres" data-col="yardLitres" id="thYardLitres"><span class="th-label">Yard Litres</span><span class="sort-arrow"></span></th>
            <th data-sort-key="yardCostCompany" data-col="yardCostCompany"><span class="th-label">Yard $ (Company)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="yardCost" data-col="yardCost"><span class="th-label">Yard $ (Broker)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="yardDiff" data-col="yardDiff"><span class="th-label">Yard Difference</span><span class="sort-arrow"></span></th>
            <th data-sort-key="cardlockLitres" data-col="cardlockLitres" id="thCardlockLitres"><span class="th-label">CL Litres</span><span class="sort-arrow"></span></th>
            <th data-sort-key="cardlockCostCompany" data-col="cardlockCostCompany"><span class="th-label">CL $ (Company)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="cardlockCost" data-col="cardlockCost"><span class="th-label">CL $ (Broker)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="cardlockDiff" data-col="cardlockDiff"><span class="th-label">CL Difference</span><span class="sort-arrow"></span></th>
            <th data-sort-key="totalCost" data-col="totalCost"><span class="th-label">Total Owed</span><span class="sort-arrow"></span></th>
            <th data-sort-key="totalCostCompany" data-col="totalCostCompany"><span class="th-label">Total $ (Company)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="totalDiff" data-col="totalDiff" title="Total Recouped minus Total $ (Company)"><span class="th-label">Total Difference</span><span class="sort-arrow"></span></th>
            <th data-sort-key="orderFuel" data-col="orderFuel" title="Fuel Surcharge on customer orders delivered by this unit (Delivery Tractor) in the month, from OrdersReporting"><span class="th-label">Order Fuel Surcharge</span><span class="sort-arrow"></span></th>
            <th data-sort-key="recouped" data-col="recouped" title="Total Owed (the chargeback to the broker) plus the Order Fuel Surcharge billed on the unit's customer orders"><span class="th-label">Total Recouped</span><span class="sort-arrow"></span></th>
            <th data-sort-key="companyRate" data-col="companyRate" id="thCompanyRate"><span class="th-label">Company $/Gallon</span><span class="sort-arrow"></span></th>
            <th data-sort-key="brokerRate" data-col="brokerRate" id="thBrokerRate"><span class="th-label">Broker $/Gallon</span><span class="sort-arrow"></span></th>
            <th data-sort-key="rateDiff" data-col="rateDiff" id="thRateDiff"><span class="th-label">$/Gallon Diff</span><span class="sort-arrow"></span></th>
          </tr>
        </thead>
        <tbody id="cbTableBody"></tbody>
      </table>
      <table id="cbGroupTable" style="display:none;">
        <thead>
          <tr id="cbGroupTableHeadRow">
            <th data-sort-key="label" style="text-align:left;">Group<span class="sort-arrow"></span></th>
            <th data-sort-key="unitCount">Units<span class="sort-arrow"></span></th>
            <th data-sort-key="rowCount">Months<span class="sort-arrow"></span></th>
            <th data-sort-key="distance" data-col="distance" id="thDistanceGrp"><span class="th-label">Distance</span><span class="sort-arrow"></span></th>
            <th data-sort-key="litres" data-col="litres" id="thLitresGrp"><span class="th-label">Litres</span><span class="sort-arrow"></span></th>
            <th data-sort-key="economy" data-col="economy" id="thEconomyGrp"><span class="th-label">Economy</span><span class="sort-arrow"></span></th>
            <th data-sort-key="yardLitres" data-col="yardLitres" id="thYardLitresGrp"><span class="th-label">Yard Litres</span><span class="sort-arrow"></span></th>
            <th data-sort-key="yardCostCompany" data-col="yardCostCompany"><span class="th-label">Yard $ (Company)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="yardCost" data-col="yardCost"><span class="th-label">Yard $ (Broker)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="yardDiff" data-col="yardDiff"><span class="th-label">Yard Difference</span><span class="sort-arrow"></span></th>
            <th data-sort-key="cardlockLitres" data-col="cardlockLitres" id="thCardlockLitresGrp"><span class="th-label">CL Litres</span><span class="sort-arrow"></span></th>
            <th data-sort-key="cardlockCostCompany" data-col="cardlockCostCompany"><span class="th-label">CL $ (Company)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="cardlockCost" data-col="cardlockCost"><span class="th-label">CL $ (Broker)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="cardlockDiff" data-col="cardlockDiff"><span class="th-label">CL Difference</span><span class="sort-arrow"></span></th>
            <th data-sort-key="totalCost" data-col="totalCost"><span class="th-label">Total Owed</span><span class="sort-arrow"></span></th>
            <th data-sort-key="totalCostCompany" data-col="totalCostCompany"><span class="th-label">Total $ (Company)</span><span class="sort-arrow"></span></th>
            <th data-sort-key="totalDiff" data-col="totalDiff" title="Total Recouped minus Total $ (Company)"><span class="th-label">Total Difference</span><span class="sort-arrow"></span></th>
            <th data-sort-key="orderFuel" data-col="orderFuel" title="Fuel Surcharge on customer orders delivered by this unit (Delivery Tractor) in the month, from OrdersReporting"><span class="th-label">Order Fuel Surcharge</span><span class="sort-arrow"></span></th>
            <th data-sort-key="recouped" data-col="recouped" title="Total Owed (the chargeback to the broker) plus the Order Fuel Surcharge billed on the unit's customer orders"><span class="th-label">Total Recouped</span><span class="sort-arrow"></span></th>
            <th data-sort-key="companyRate" data-col="companyRate" id="thCompanyRateGrp"><span class="th-label">Company $/Gallon</span><span class="sort-arrow"></span></th>
            <th data-sort-key="brokerRate" data-col="brokerRate" id="thBrokerRateGrp"><span class="th-label">Broker $/Gallon</span><span class="sort-arrow"></span></th>
            <th data-sort-key="rateDiff" data-col="rateDiff" id="thRateDiffGrp"><span class="th-label">$/Gallon Diff</span><span class="sort-arrow"></span></th>
          </tr>
        </thead>
        <tbody id="cbGroupTableBody"></tbody>
      </table>
    </div>
  </div>
</div>
</div>
<?php fuel_shell_end(); ?>
<script>(function () { var b = document.getElementById('cbStats'); if (b && window.ResizeObserver) new ResizeObserver(function () { window.dispatchEvent(new Event('resize')); }).observe(b); })();</script>
<script>
(function () {
  "use strict";

  // One row per Broker-owned Unit/Month -- bounded by fleet size x months of history,
  // not purchase volume, so (like Fuel Price History) it's simplest to embed everything
  // once and filter/sort client-side. Each row's individual FuelDetail purchases are
  // fetched lazily on expand (loadPurchases below), straight from the main report's own
  // API, since that endpoint already computes Broker unit price/cost per purchase.
  var ALL_ROWS = <?= json_encode($chartData) ?>;
  var COLUMN_NAMES_SERVER = <?= json_encode($colNamesServer) ?>;
  var SAVED_COLUMN_NAMES = <?= json_encode((object) $savedColNames) ?>;
  var COLUMN_NAMES_URL = <?= json_encode(BASE_URL . '/fuel/broker-chargeback/column-names-save.php') ?>;
  var COLUMN_ORDER_SERVER = <?= json_encode($colOrderServer) ?>;
  var SAVED_COLUMN_ORDER = <?= json_encode($savedColOrder) ?>;
  var COLUMN_ORDER_URL = <?= json_encode(BASE_URL . '/fuel/broker-chargeback/column-order-save.php') ?>;
  var ORDER_FUEL_ERROR = <?= json_encode($orderFuelError) ?>;
  var DETAIL_API_URL = <?= json_encode(BASE_URL . '/fuel/summary/api/data.php') ?>;
  var detailCache = {};
  var ORDERS_DETAIL_URL = <?= json_encode(BASE_URL . '/fuel/broker-chargeback/orders-detail.php') ?>;

  var currentYear = 'all', currentMonth = 'all', currentQuarter = 'all', dateRangeActive = false;
  var currentUnit = '';
  var currentDomicile = '', NO_DOM = '\u0001none', lastDomBase = [];
  var currentActive = '';   // '' both, '1' active, '0' inactive (VehicleAssetInfo.Active)
  var currentGroupBy = 'none';

  function esc(s){
    if (s === null || s === undefined) return '';
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // =====================================================================
  // Unit toggles -- same Distance (Miles/Km), Fuel (Gallons/Litres) and Fuel
  // Economy (Mpg/L100km) controls as the Fuel Comparison report, kept in the
  // same shape (a state object plus a label/val getter pair per metric) for
  // consistency. Distance/Fuel pick between the two already-stored totals
  // (TotalMiles/TotalKm, TotalGallons/TotalLitres) rather than converting on
  // the fly; Economy likewise picks the already-computed MPG/L100km ratio.
  // Broker $/Mile-or-Km is the one figure with no stored counterpart, so it's
  // always computed from totalCost over whichever distance is selected.
  var distanceUnit = 'mi', fuelUnit = 'gal', economyUnit = 'mpg';
  var LITRES_PER_GALLON = 3.785411784;

  function distLabel(){ return distanceUnit === 'km' ? 'Km' : 'Miles'; }
  function distVal(r){ return distanceUnit === 'km' ? r.km : r.distance; }
  function fuelLabel(){ return fuelUnit === 'l' ? 'Litres' : 'Gallons'; }
  // The main Litres column has its own stored Gallons total (TotalGallons), but the
  // Yard/Cardlock sub-splits only ever exist in litres (summed straight from
  // FuelDetail.Litres), so those convert through LITRES_PER_GALLON instead.
  function fuelVal(r){ return fuelUnit === 'l' ? r.litres : r.gallons; }
  function fuelSubVal(litresAmount){
    if (litresAmount === null || litresAmount === undefined) return litresAmount;
    return fuelUnit === 'l' ? litresAmount : litresAmount / LITRES_PER_GALLON;
  }
  function economyLabel(){ return economyUnit === 'l100km' ? 'L/100km' : 'Mpg'; }
  function economyVal(r){ return economyUnit === 'l100km' ? r.economyL100km : r.economy; }
  // Per-unit-of-fuel rate (replaces the old $/Mile figure) -- the Company and Broker
  // rate spread over the ACTUAL priced volume (Yard+Cardlock litres/gallons, the same
  // volume totalCost/totalCostCompany are built from), not the full TotalLitres,
  // since any unpriced litres contribute no cost either way and would dilute the rate.
  function fuelRateUnitLabel(){ return fuelUnit === 'l' ? 'Litre' : 'Gallon'; }
  function fuelRateVolumeVal(r){
    return fuelSubVal((r.yardLitres || 0) + (r.cardlockLitres || 0));
  }
  function companyRateLabel(){ return 'Company $/' + fuelRateUnitLabel(); }
  function companyRateVal(r){
    var totalCompany = totalCostCompanyVal(r);
    var vol = fuelRateVolumeVal(r);
    if (totalCompany === null || totalCompany === undefined || !vol) return null;
    return totalCompany / vol;
  }
  function brokerRateLabel(){ return 'Broker $/' + fuelRateUnitLabel(); }
  function brokerRateVal(r){
    var vol = fuelRateVolumeVal(r);
    if (r.totalCost === null || r.totalCost === undefined || !vol) return null;
    return r.totalCost / vol;
  }
  function rateDiffLabel(){ return '$/' + fuelRateUnitLabel() + ' Diff'; }
  function rateDiffVal(r){
    var company = companyRateVal(r), broker = brokerRateVal(r);
    if (company === null || company === undefined || broker === null || broker === undefined) return null;
    return broker - company;
  }
  // Difference = what the Broker is actually charged minus what the same fuel would
  // have cost at the Company's own rate -- the markup on a Broker-owned unit's fuel.
  // Dollar amounts, so (unlike the litre-denominated columns) these need no
  // fuelSubVal() conversion.
  function yardDiffVal(r){
    if (r.yardCost === null || r.yardCost === undefined || r.yardCostCompany === null || r.yardCostCompany === undefined) return null;
    return r.yardCost - r.yardCostCompany;
  }
  function cardlockDiffVal(r){
    if (r.cardlockCost === null || r.cardlockCost === undefined || r.cardlockCostCompany === null || r.cardlockCostCompany === undefined) return null;
    return r.cardlockCost - r.cardlockCostCompany;
  }
  // Total Company/Difference -- same Yard+Cardlock combination totalCost itself uses,
  // just at the Company rate instead of the Broker rate. Works unchanged on a group
  // object too, since yardCostCompany/cardlockCostCompany are summed under the same
  // field names in buildGroups().
  function totalCostCompanyVal(r){
    if (r.yardCostCompany === null || r.yardCostCompany === undefined || r.cardlockCostCompany === null || r.cardlockCostCompany === undefined) return null;
    return r.yardCostCompany + r.cardlockCostCompany;
  }
  // Total Recouped = Total Owed (chargeback) + Order Fuel Surcharge; works on a row or a group object.
  function recoupedVal(r){
    var a = (r.totalCost === null || r.totalCost === undefined) ? null : r.totalCost;
    var b = (r.orderFuel === null || r.orderFuel === undefined) ? null : r.orderFuel;
    return (a === null && b === null) ? null : (a || 0) + (b || 0);
  }
  // Total Difference = Total Recouped (Total Owed + Order Fuel Surcharge) - Total $ (Company).
  function totalDiffVal(r){
    var totalCompany = totalCostCompanyVal(r);
    var rec = recoupedVal(r);
    if (rec === null || totalCompany === null || totalCompany === undefined) return null;
    return rec - totalCompany;
  }

  function updateHeaderLabels(){
    ['thDistance', 'thDistanceGrp'].forEach(function (id) { document.querySelector('#' + id + ' .th-label').textContent = distLabel(); });
    ['thLitres', 'thLitresGrp'].forEach(function (id) { document.querySelector('#' + id + ' .th-label').textContent = fuelLabel(); });
    ['thEconomy', 'thEconomyGrp'].forEach(function (id) { document.querySelector('#' + id + ' .th-label').textContent = economyLabel(); });
    ['thYardLitres', 'thYardLitresGrp'].forEach(function (id) { document.querySelector('#' + id + ' .th-label').textContent = 'Yard ' + fuelLabel(); });
    ['thCardlockLitres', 'thCardlockLitresGrp'].forEach(function (id) { document.querySelector('#' + id + ' .th-label').textContent = 'CL ' + fuelLabel(); });
    ['thCompanyRate', 'thCompanyRateGrp'].forEach(function (id) { document.querySelector('#' + id + ' .th-label').textContent = companyRateLabel(); });
    ['thBrokerRate', 'thBrokerRateGrp'].forEach(function (id) { document.querySelector('#' + id + ' .th-label').textContent = brokerRateLabel(); });
    ['thRateDiff', 'thRateDiffGrp'].forEach(function (id) { document.querySelector('#' + id + ' .th-label').textContent = rateDiffLabel(); });
    applyColumnNames();
  }

  function reRenderCurrent(){
    renderDomicile(lastDomBase);
    renderStats(lastTableRows);
    renderTable(lastTableRows);
  }

  document.getElementById('distanceUnitSeg').addEventListener('click', function (e) {
    if (e.target.tagName !== 'BUTTON') return;
    distanceUnit = e.target.dataset.unit;
    [].forEach.call(document.getElementById('distanceUnitSeg').children, function (b) { b.classList.remove('active'); });
    e.target.classList.add('active');
    updateHeaderLabels();
    reRenderCurrent();
  });
  document.getElementById('fuelUnitSeg').addEventListener('click', function (e) {
    if (e.target.tagName !== 'BUTTON') return;
    fuelUnit = e.target.dataset.unit;
    [].forEach.call(document.getElementById('fuelUnitSeg').children, function (b) { b.classList.remove('active'); });
    e.target.classList.add('active');
    updateHeaderLabels();
    reRenderCurrent();
  });
  document.getElementById('economyUnitSeg').addEventListener('click', function (e) {
    if (e.target.tagName !== 'BUTTON') return;
    economyUnit = e.target.dataset.unit;
    [].forEach.call(document.getElementById('economyUnitSeg').children, function (b) { b.classList.remove('active'); });
    e.target.classList.add('active');
    updateHeaderLabels();
    reRenderCurrent();
  });

  // =====================================================================
  // Date Selections -- same Year/Month/Quarter/Custom Range picker as the Fuel Summary
  // Report and Fuel Price History.
  // =====================================================================
  var QUARTER_MONTHS = { Q1: [1, 3], Q2: [4, 6], Q3: [7, 9], Q4: [10, 12] };
  function todayStr(){ return new Date().toISOString().slice(0, 10); }
  function lastDayOfMonth(year, month){
    return new Date(Date.UTC(year, month, 0)).getUTCDate();
  }
  function yearRangeFor(year){
    if(year === 'all') return { start: '2000-01-01', end: todayStr() };
    var y = Number(year);
    var isYTD = y === new Date().getUTCFullYear();
    return { start: y + '-01-01', end: isYTD ? todayStr() : (y + '-12-31') };
  }
  function monthRangeFor(year, month){
    var y = Number(year), m = Number(month);
    var last = String(lastDayOfMonth(y, m)).padStart(2, '0');
    return { start: y + '-' + String(m).padStart(2, '0') + '-01', end: y + '-' + String(m).padStart(2, '0') + '-' + last };
  }
  function quarterRangeFor(year, quarter){
    var y = Number(year);
    var m1 = QUARTER_MONTHS[quarter][0], m2 = QUARTER_MONTHS[quarter][1];
    var last = String(lastDayOfMonth(y, m2)).padStart(2, '0');
    return { start: y + '-' + String(m1).padStart(2, '0') + '-01', end: y + '-' + String(m2).padStart(2, '0') + '-' + last };
  }
  // The range comes from the header: a preset (This Year by default), the two dates, or a month / quarter.
  var rangeState = { start: '', end: '' };
  function pad2(n){ return String(n).padStart(2, '0'); }
  function ymd(d){ return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()); }
  function presetRange(k){
    var t = new Date(); t.setHours(12, 0, 0, 0); var y = t.getFullYear(), m = t.getMonth();
    function off(n){ var d = new Date(t); d.setDate(d.getDate() + n); return ymd(d); }
    switch (k) {
      case 'today': return { start: ymd(t), end: ymd(t) };
      case 'yesterday': return { start: off(-1), end: off(-1) };
      case 'last7': return { start: off(-6), end: ymd(t) };
      case 'last30': return { start: off(-29), end: ymd(t) };
      case 'thisweek': var dow = (t.getDay() + 6) % 7; return { start: off(-dow), end: ymd(t) };
      case 'thismonth': return { start: y + '-' + pad2(m + 1) + '-01', end: ymd(t) };
      case 'lastyear': return { start: (y - 1) + '-01-01', end: (y - 1) + '-12-31' };
      case 'all': return { start: '2000-01-01', end: ymd(t) };
      default: return { start: y + '-01-01', end: ymd(t) };   // thisyear
    }
  }
  function computeSelectedRange(){ return rangeState; }
  function updateMonthQuarterEnabled(){}
  function setupYearButtons(){}
  function setRange(r, preset){
    rangeState = r;
    document.getElementById('startDateInput').value = r.start; document.getElementById('endDateInput').value = r.end;
    if (preset) document.getElementById('rangeSel').value = preset;
  }

  // A row "falls within" the selected range if its period overlaps it at all -- same
  // "any overlap counts" rule Fuel Price History uses for its own date rows.
  function rowsInRange(start, end, ignoreDom){
    return ALL_ROWS.filter(function (r) {
      return r.start <= end && start <= r.end && (!currentUnit || r.unit === currentUnit) && (ignoreDom || !currentDomicile || (currentDomicile === NO_DOM ? !r.domicile : r.domicile === currentDomicile)) && (currentActive === '' || (currentActive === '1') === r.active);
    });
  }

  function setupUnitSelect(){
    var units = [];
    var drivers = {};
    ALL_ROWS.forEach(function (r) { if (units.indexOf(r.unit) === -1) units.push(r.unit); if (r.driver) drivers[r.unit] = r.driver; });
    units.sort(function (a, b) { return (parseFloat(a) || 0) - (parseFloat(b) || 0) || String(a).localeCompare(String(b)); });
    var sel = document.getElementById('unitSelect');
    units.forEach(function (u) {
      var opt = document.createElement('option');
      opt.value = u; opt.textContent = 'Unit ' + u + (drivers[u] ? ' \u2014 ' + drivers[u] : '');
      sel.appendChild(opt);
    });
  }

  // Domicile filter: only shown once at least one broker unit has a domicile on Maintenance > Vehicle Assets.
  function fmtMoney(v){
    if (v === null || v === undefined) return '&mdash;';
    return '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function fmtNum(v, decimals){
    if (v === null || v === undefined || isNaN(v)) return '&mdash;';
    return Number(v).toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
  }
  function formatPeriodLabel(start){
    var parts = start.split('-');
    var d = new Date(Date.UTC(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, 1));
    return d.toLocaleString('en-US', { month: 'short', year: 'numeric', timeZone: 'UTC' });
  }

  // =====================================================================
  // Stat bar -- fleet-wide totals for whatever's currently in range.
  // =====================================================================
  function renderStats(rows){
    var units = {}; rows.forEach(function (r) { units[r.unit] = true; });
    var totalFuel = 0, totalDistance = 0, totalYardLitres = 0, totalYardCost = 0, totalYardCostCompany = 0,
        totalCardlockLitres = 0, totalCardlockCost = 0, totalCardlockCostCompany = 0, totalOwed = 0;
    var anyOwed = false, totalOrderFuel = 0, anyOrderFuel = false, sumMiles = 0, sumKm = 0, sumGal = 0, sumLit = 0;
    rows.forEach(function (r) {
      if (r.orderFuel !== null && r.orderFuel !== undefined) { totalOrderFuel += r.orderFuel; anyOrderFuel = true; }
      totalFuel += fuelVal(r) || 0;
      sumMiles += r.distance || 0; sumKm += r.km || 0; sumGal += r.gallons || 0; sumLit += r.litres || 0;
      totalDistance += distVal(r) || 0;
      totalYardLitres += r.yardLitres || 0;
      totalYardCost += r.yardCost || 0;
      totalYardCostCompany += r.yardCostCompany || 0;
      totalCardlockLitres += r.cardlockLitres || 0;
      totalCardlockCost += r.cardlockCost || 0;
      totalCardlockCostCompany += r.cardlockCostCompany || 0;
      if (r.totalCost !== null) { totalOwed += r.totalCost; anyOwed = true; }
    });
    // Fleet-wide per-unit-of-fuel rate is a true ratio of the totals above (Company and
    // Broker cost over the same priced Yard+Cardlock volume), never an average of each
    // row's own ratio -- same convention as the Summary/Compare reports.
    var totalPricedVol = fuelSubVal(totalYardLitres + totalCardlockLitres);
    var totalCompanyCost = totalYardCostCompany + totalCardlockCostCompany;
    var avgCompanyRate = totalPricedVol > 0 ? totalCompanyCost / totalPricedVol : null;
    var avgBrokerRate = (anyOwed && totalPricedVol > 0) ? totalOwed / totalPricedVol : null;
    var avgRateDiff = (avgCompanyRate !== null && avgBrokerRate !== null) ? avgBrokerRate - avgCompanyRate : null;
    // True sums of each row's own Difference -- same "never average the ratios"
    // convention as avgCompanyRate/avgBrokerRate above.
    var totalYardDiff = totalYardCost - totalYardCostCompany;
    var totalCardlockDiff = totalCardlockCost - totalCardlockCostCompany;
    var totalDiff = (anyOwed || anyOrderFuel) ? ((anyOwed ? totalOwed : 0) + (anyOrderFuel ? totalOrderFuel : 0) - totalCompanyCost) : null;
    // Tiles mirror the table's own column set/labels one-for-one (Volume, $
    // (Company), $ (Broker), Difference for both Yard and Cardlock, then the Total and
    // per-unit-of-fuel rate figures) so the stat bar is a fleet-wide roll-up of exactly
    // what the table below it shows, not a separate abbreviated summary.
    // Fleet-wide economy is a true ratio of the totals (never an average of each row's own economy).
    var fleetEconomy = economyUnit === 'l100km'
      ? (sumKm > 0 ? sumLit / sumKm * 100 : null)
      : (sumGal > 0 ? sumMiles / sumGal : null);
    // Third element: the column a tile belongs to. A tile is shown only while its column is
    // ticked in Choose Columns, so the stat bar always matches the columns on screen; the two
    // count tiles have no column and always show.
    // The pills are the handful of figures the report is for: how much fuel, what it cost Cooney,
    // what was charged to the brokers (chargeback + order fuel surcharge) and whether that covers the cost.
    // Everything else (yard / cardlock splits, per-gallon rates) stays in the table below.
    var diffTxt = totalDiff !== null ? fmtMoney(totalDiff) : '&mdash;';
    if (totalDiff !== null && totalDiff < 0) diffTxt = '<span style="color:#b23a2e">' + diffTxt + '</span>';
    var tiles = [
      ['Broker Units', Object.keys(units).length.toLocaleString(), null],
      ['Total ' + fuelLabel(), fmtNum(totalFuel, 0), 'litres'],
      [colName('totalCostCompany'), anyOwed ? fmtMoney(totalCompanyCost) : '&mdash;', 'totalCostCompany'],
      [colName('totalCost'), anyOwed ? fmtMoney(totalOwed) : '&mdash;', 'totalCost'],
      [colName('orderFuel'), anyOrderFuel ? fmtMoney(totalOrderFuel) : (ORDER_FUEL_ERROR ? '<span title="' + esc(ORDER_FUEL_ERROR) + '">unavailable</span>' : '&mdash;'), 'orderFuel'],
      [colName('recouped'), (anyOwed || anyOrderFuel) ? fmtMoney((anyOwed ? totalOwed : 0) + (anyOrderFuel ? totalOrderFuel : 0)) : '&mdash;', 'recouped'],
      [colName('totalDiff'), diffTxt, 'totalDiff'],
    ].filter(function (t) { return !t[2] || !hiddenColumns.has(t[2]); });
    // Tiles follow the column order too (stable: the two count tiles stay first, tiles that share
    // no column keep their relative order).
    tiles = tiles.map(function (t, i) { return { t: t, i: i, o: t[2] ? columnOrder.indexOf(t[2]) : -1 }; })
      .sort(function (a, b) { return (a.o - b.o) || (a.i - b.i); })
      .map(function (x) { return x.t; });
    document.getElementById('cbStats').innerHTML = tiles.map(function (t) {
      return '<div class="stat"><div class="k">' + t[0] + '</div><div class="v">' + t[1] + '</div></div>';
    }).join('');
  }

  // The same figures as the pills, split by the unit's domicile (Maintenance > Vehicle Assets). Follows the filters.
  function renderDomicile(rows){
    var host = document.getElementById('cbDom'), sec = document.getElementById('cbSecD'), flow = document.getElementById('cbFlow');
    if (!host || !sec) return;
    var any = ALL_ROWS.some(function (r) { return r.domicile; });
    sec.style.display = any ? '' : 'none'; flow.classList.toggle('no-dom', !any);
    if (!any) { host.innerHTML = ''; return; }
    var g = {}, order = [];
    rows.forEach(function (r) {
      var k = r.domicile || 'No domicile';
      if (!g[k]) { g[k] = { k: k, units: {}, fuel: 0, co: 0, owed: 0, fsc: 0, anyOwed: false, anyFsc: false }; order.push(k); }
      var o = g[k]; o.units[r.unit] = 1; o.fuel += fuelVal(r) || 0;
      o.co += (r.yardCostCompany || 0) + (r.cardlockCostCompany || 0);
      if (r.totalCost !== null && r.totalCost !== undefined) { o.owed += r.totalCost; o.anyOwed = true; }
      if (r.orderFuel !== null && r.orderFuel !== undefined) { o.fsc += r.orderFuel; o.anyFsc = true; }
    });
    var list = order.map(function (k) { return g[k]; }).sort(function (a, b) { return (a.k === 'No domicile') - (b.k === 'No domicile') || b.owed - a.owed; });
    var tot = { k: 'All domiciles', units: {}, fuel: 0, co: 0, owed: 0, fsc: 0, anyOwed: false, anyFsc: false };
    list.forEach(function (o) { Object.keys(o.units).forEach(function (u) { tot.units[u] = 1; }); tot.fuel += o.fuel; tot.co += o.co; tot.owed += o.owed; tot.fsc += o.fsc; tot.anyOwed = tot.anyOwed || o.anyOwed; tot.anyFsc = tot.anyFsc || o.anyFsc; });
    function rowKey(o) { return o.k === 'All domiciles' ? '' : (o.k === 'No domicile' ? NO_DOM : o.k); }
    function cells(o) {
      var rec = o.owed + o.fsc, diff = rec - o.co, has = o.anyOwed || o.anyFsc;
      return '<td>' + esc(o.k) + '</td><td>' + Object.keys(o.units).length.toLocaleString() + '</td><td>' + fmtNum(o.fuel, 0) + '</td>'
        + '<td>' + fmtMoney(o.co) + '</td><td>' + (o.anyOwed ? fmtMoney(o.owed) : '&mdash;') + '</td><td>' + (o.anyFsc ? fmtMoney(o.fsc) : '&mdash;') + '</td>'
        + '<td>' + (has ? fmtMoney(rec) : '&mdash;') + '</td><td' + (has && diff < 0 ? ' style="color:#b23a2e"' : '') + '>' + (has ? fmtMoney(diff) : '&mdash;') + '</td>';
    }
    host.innerHTML = '<table><thead><tr><th>Domicile</th><th>Units</th><th>Total ' + fuelLabel() + '</th><th>' + esc(colName('totalCostCompany')) + '</th><th>' + esc(colName('totalCost')) + '</th><th>' + esc(colName('orderFuel')) + '</th><th>' + esc(colName('recouped')) + '</th><th>' + esc(colName('totalDiff')) + '</th></tr>'
      + '<tr data-dom="" class="' + (currentDomicile === '' ? 'sel' : '') + '">' + cells(tot) + '</tr></thead><tbody>' + list.map(function (o) { return '<tr data-dom="' + esc(rowKey(o)) + '"' + (rowKey(o) === currentDomicile ? ' class="sel"' : '') + '>' + cells(o) + '</tr>'; }).join('') + '</tbody></table>';
    var tag = document.getElementById('cbUnitTag');
    if (tag) tag.innerHTML = currentDomicile === '' ? '' : ' &middot; ' + esc(currentDomicile === NO_DOM ? 'No domicile' : currentDomicile) + '';
  }

  // =====================================================================
  // Table -- sortable, same pattern as Fuel Price History's priceTableHeadRow.
  // =====================================================================
  var SORT_VALUE_GETTERS = {
    unit: function (r) { return parseFloat(r.unit); },
    start: function (r) { return r.start; },
    distance: function (r) { return distVal(r); },
    litres: function (r) { return fuelVal(r); },
    economy: function (r) { return economyVal(r); },
    yardLitres: function (r) { return r.yardLitres; },
    yardCostCompany: function (r) { return r.yardCostCompany; },
    yardCost: function (r) { return r.yardCost; },
    yardDiff: function (r) { return yardDiffVal(r); },
    cardlockLitres: function (r) { return r.cardlockLitres; },
    cardlockCostCompany: function (r) { return r.cardlockCostCompany; },
    cardlockCost: function (r) { return r.cardlockCost; },
    cardlockDiff: function (r) { return cardlockDiffVal(r); },
    totalCost: function (r) { return r.totalCost; },
    totalCostCompany: function (r) { return totalCostCompanyVal(r); },
    totalDiff: function (r) { return totalDiffVal(r); },
    orderFuel: function (r) { return r.orderFuel; },
    recouped: function (r) { return recoupedVal(r); },
    companyRate: function (r) { return companyRateVal(r); },
    brokerRate: function (r) { return brokerRateVal(r); },
    rateDiff: function (r) { return rateDiffVal(r); },
  };
  var sortState = { key: 'unit', dir: 'asc' };
  var lastTableRows = [];

  // Column selector -- "Choose Columns..." popover, same pattern as the Fuel Summary
  // Report's. Persisted in localStorage so a chosen set of columns survives a reload.
  var COLUMN_DEFS = [
    { key: 'distance', label: function () { return distLabel(); } },
    { key: 'litres', label: function () { return fuelLabel(); } },
    { key: 'economy', label: function () { return economyLabel(); } },
    { key: 'yardLitres', label: function () { return 'Yard ' + fuelLabel(); } },
    { key: 'yardCostCompany', label: 'Yard $ (Company)' },
    { key: 'yardCost', label: 'Yard $ (Broker)' },
    { key: 'yardDiff', label: 'Yard Difference' },
    { key: 'cardlockLitres', label: function () { return 'CL ' + fuelLabel(); } },
    { key: 'cardlockCostCompany', label: 'CL $ (Company)' },
    { key: 'cardlockCost', label: 'CL $ (Broker)' },
    { key: 'cardlockDiff', label: 'CL Difference' },
    { key: 'totalCost', label: 'Total Owed' },
    { key: 'totalCostCompany', label: 'Total $ (Company)' },
    { key: 'totalDiff', label: 'Total Difference' },
    { key: 'orderFuel', label: 'Order Fuel Surcharge' },
    { key: 'recouped', label: 'Total Recouped' },
    { key: 'companyRate', label: function () { return companyRateLabel(); } },
    { key: 'brokerRate', label: function () { return brokerRateLabel(); } },
    { key: 'rateDiff', label: function () { return rateDiffLabel(); } },
  ];
  // Shared column grid for the group table and its nested tables: `leadCount` lead columns
  // (3 on the group table: Group/Units/Months; 1 on a nested table, whose one lead cell
  // spans them) holding the same total width, then one equal-width <col> per data column.
  // The data <col>s carry data-col so the column selector hides them with the cells.
  var LEAD_WIDTHS = [12, 4, 4]; // % -- Group, Units, Months
  // Visible data columns share what the lead columns leave, equally. Widths are written
  // explicitly (and refreshed whenever columns are hidden/shown) so the outer and nested
  // tables resolve to identical pixel columns regardless of how the browser would
  // otherwise distribute the leftover space.
  function leadW(){ return currentGroupBy === 'unit' ? [14, 0, 4] : LEAD_WIDTHS; } // By Unit has no Units column
  function dataColWidth(){
    var leadTotal = leadW().reduce(function (a, b) { return a + b; }, 0);
    var hidden = (typeof hiddenColumns !== 'undefined' && hiddenColumns) ? hiddenColumns : null;
    var visible = COLUMN_DEFS.filter(function (c) { return !(hidden && hidden.has(c.key)); }).length || 1;
    return (100 - leadTotal) / visible;
  }
  function colgroupHTML(leadCount){
    var LW = leadW();
    var leadTotal = LW.reduce(function (a, b) { return a + b; }, 0);
    var lead = leadCount === 1
      ? '<col style="width:' + leadTotal + '%">'
      : LW.map(function (w) { return '<col style="width:' + w + '%">'; }).join('');
    var dataW = dataColWidth();
    return '<colgroup>' + lead + COLUMN_DEFS.map(function (c) {
      return '<col data-col="' + c.key + '" style="width:' + dataW.toFixed(4) + '%">';
    }).join('') + '</colgroup>';
  }
  (function () {
    var groupTable = document.getElementById('cbGroupTable');
    groupTable.insertAdjacentHTML('afterbegin', colgroupHTML(3));
  })();
  var HIDDEN_COLUMNS_KEY = 'fuel-broker-chargeback-hidden-columns';
  var hiddenColumns = new Set();
  try {
    var savedHidden = JSON.parse(localStorage.getItem(HIDDEN_COLUMNS_KEY) || '[]');
    if (Array.isArray(savedHidden)) {
      hiddenColumns = new Set(savedHidden.filter(function (k) {
        return COLUMN_DEFS.some(function (c) { return c.key === k; });
      }));
    }
  } catch (e) { /* private mode, corrupt value, etc -- fine to start with everything shown */ }
  function saveHiddenColumns(){
    try { localStorage.setItem(HIDDEN_COLUMNS_KEY, JSON.stringify(Array.from(hiddenColumns))); } catch (e) { /* ignore */ }
  }
  // ---- Editable column names. Click the pencil that appears on a header (hover) to rename it;
  // Enter saves, Esc cancels, saving an empty name restores the default. Stored per browser in
  // localStorage (same as the Choose Columns selection) and applied everywhere the column's name
  // shows up: the table and group headers, the nested drill-down headers, the stat bar tiles and
  // the Choose Columns list.
  var COLUMN_NAMES_KEY = 'fuel-broker-chargeback-column-names';
  var customNames = {};
  function cleanNames(obj){
    var out = {};
    if (obj && typeof obj === 'object') {
      Object.keys(obj).forEach(function (k) {
        if (typeof obj[k] === 'string' && obj[k].trim() && COLUMN_DEFS.some(function (c) { return c.key === k; })) out[k] = obj[k].trim();
      });
    }
    return out;
  }
  var localNames = {};
  try { localNames = cleanNames(JSON.parse(localStorage.getItem(COLUMN_NAMES_KEY) || '{}')); } catch (e) { /* private mode, corrupt value, etc */ }
  // Names live in the user's account (dbo.UserColumnNames) so they follow the user to any
  // computer. This browser's localStorage is only the fallback when the server table isn't
  // available, and the one-time source for names a user had already set before accounts stored them.
  var needsMigrate = false;
  if (COLUMN_NAMES_SERVER) {
    customNames = cleanNames(SAVED_COLUMN_NAMES);
    if (!Object.keys(customNames).length && Object.keys(localNames).length) { customNames = localNames; needsMigrate = true; }
  } else {
    customNames = localNames;
  }
  var toastTimer = null;
  function toast(msg, bad){
    var t = document.getElementById('cbToast');
    if (!t) { t = document.createElement('div'); t.id = 'cbToast'; document.body.appendChild(t); }
    t.textContent = msg; t.className = 'cb-toast' + (bad ? ' bad' : ''); t.style.display = 'block';
    clearTimeout(toastTimer); toastTimer = setTimeout(function () { t.style.display = 'none'; }, bad ? 6000 : 1800);
  }
  function saveColumnNames(){
    try { localStorage.setItem(COLUMN_NAMES_KEY, JSON.stringify(customNames)); } catch (e) { /* ignore */ }
    if (!COLUMN_NAMES_SERVER) return;
    fetch(COLUMN_NAMES_URL, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ names: JSON.stringify(customNames) }).toString(),
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (d && d.ok) toast(Object.keys(customNames).length ? 'Column names saved to your account' : 'Column names reset to the defaults');
      else toast('Could not save column names to your account' + (d && d.error ? ' (' + d.error + ')' : '') + ' - kept in this browser only', true);
    }).catch(function () { toast('Could not save column names to your account - kept in this browser only', true); });
  }
  if (needsMigrate) saveColumnNames();
  function defaultColName(key){
    for (var i = 0; i < COLUMN_DEFS.length; i++) {
      if (COLUMN_DEFS[i].key === key) { var l = COLUMN_DEFS[i].label; return typeof l === 'function' ? l() : l; }
    }
    return key;
  }
  function colName(key){ return customNames[key] || defaultColName(key); }
  function applyColumnNames(){
    [].forEach.call(document.querySelectorAll('th[data-col]'), function (th) {
      var key = th.dataset.col;
      var name = colName(key);
      var lab = th.querySelector('.th-label');
      if (lab) {
        if (!lab.querySelector('input') && lab.textContent !== name) lab.textContent = name;
        // pencil only on the top-level sortable headers (the nested drill-down headers just show the name)
        if (th.hasAttribute('data-sort-key') && !th.querySelector('input')) th.draggable = true;
        if (th.hasAttribute('data-sort-key') && !th.querySelector('.th-edit')) {
          var pen = document.createElement('span');
          pen.className = 'th-edit'; pen.title = 'Rename this column'; pen.textContent = '\u270E';
          lab.insertAdjacentElement('afterend', pen);
        }
      } else if (th.textContent !== name) {
        th.textContent = name; // nested drill-down header: plain text cell
      }
    });
  }
  function refreshAfterRename(){
    applyColumnNames();
    renderStats(lastTableRows);
    var pop = document.getElementById('columnsPopover');
    if (pop && pop.style.display !== 'none') renderColumnsPopover();
  }
  function startRename(th){
    var key = th.dataset.col, lab = th.querySelector('.th-label');
    if (!lab || lab.querySelector('input')) return;
    var input = document.createElement('input');
    th.draggable = false; // a draggable ancestor would stop text selection inside the box
    input.type = 'text'; input.className = 'th-edit-input'; input.value = colName(key); input.maxLength = 60;
    input.title = 'Enter to save, Esc to cancel, empty to restore the default name';
    var done = false;
    function finish(save){
      if (done) return; done = true;
      if (save) {
        var v = input.value.trim();
        if (!v || v === defaultColName(key)) delete customNames[key]; else customNames[key] = v;
        saveColumnNames();
      }
      lab.textContent = colName(key);
      refreshAfterRename();
    }
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); finish(true); }
      else if (e.key === 'Escape') { e.preventDefault(); finish(false); }
    });
    input.addEventListener('blur', function () { finish(true); });
    lab.textContent = '';
    lab.appendChild(input);
    input.focus(); input.select();
  }
  // Capture phase so a click on the pencil / the text box never reaches the header's own sort handler.
  document.addEventListener('click', function (e) {
    var pen = e.target.closest && e.target.closest('.th-edit');
    if (pen) { e.stopPropagation(); e.preventDefault(); startRename(pen.closest('th')); return; }
    if (e.target.classList && e.target.classList.contains('th-edit-input')) e.stopPropagation();
  }, true);
  // ---- Column order. Drag a header onto another header (an amber bar shows where it will land), or use
  // the arrows in Choose Columns. The order applies to every table on the page (flat, group and the
  // nested drill-down tables) and to the stat bar tiles, is saved to the user's account
  // (dbo.UserColumnOrder), and "Reset column order" in Choose Columns restores the default.
  var COLUMN_ORDER_KEY = 'fuel-broker-chargeback-column-order';
  var DEFAULT_ORDER = COLUMN_DEFS.map(function (c) { return c.key; });
  function normalizeOrder(arr){
    var out = [];
    (Array.isArray(arr) ? arr : []).forEach(function (k) {
      if (DEFAULT_ORDER.indexOf(k) !== -1 && out.indexOf(k) === -1) out.push(k);
    });
    // any column the saved list doesn't know about (e.g. one added later) goes at the end
    DEFAULT_ORDER.forEach(function (k) { if (out.indexOf(k) === -1) out.push(k); });
    return out;
  }
  function isDefaultOrder(arr){ return arr.every(function (k, i) { return k === DEFAULT_ORDER[i]; }); }
  var columnOrder = DEFAULT_ORDER.slice();
  var localOrder = null;
  try { var lo = JSON.parse(localStorage.getItem(COLUMN_ORDER_KEY) || 'null'); if (Array.isArray(lo) && lo.length) localOrder = normalizeOrder(lo); } catch (e) { /* ignore */ }
  var orderNeedsMigrate = false;
  if (COLUMN_ORDER_SERVER) {
    if (SAVED_COLUMN_ORDER && SAVED_COLUMN_ORDER.length) columnOrder = normalizeOrder(SAVED_COLUMN_ORDER);
    else if (localOrder) { columnOrder = localOrder; orderNeedsMigrate = true; }
  } else if (localOrder) {
    columnOrder = localOrder;
  }
  function saveColumnOrder(){
    var toSave = isDefaultOrder(columnOrder) ? [] : columnOrder;
    try { localStorage.setItem(COLUMN_ORDER_KEY, JSON.stringify(toSave)); } catch (e) { /* ignore */ }
    if (!COLUMN_ORDER_SERVER) return;
    fetch(COLUMN_ORDER_URL, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ order: JSON.stringify(toSave) }).toString(),
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (d && d.ok) toast(toSave.length ? 'Column order saved to your account' : 'Column order reset to the default');
      else toast('Could not save column order to your account' + (d && d.error ? ' (' + d.error + ')' : '') + ' - kept in this browser only', true);
    }).catch(function () { toast('Could not save column order to your account - kept in this browser only', true); });
  }
  // Moves each row's data cells (and the colgroup's <col>s) into columnOrder. The lead cells
  // (Unit/Period/Group...) have no data-col and stay first; the data cells are always the last
  // cells of a row, so re-appending them in order is enough. Rows already in order are untouched.
  function reorderChildren(parent){
    var cells = [].filter.call(parent.children, function (c) { return c.dataset && c.dataset.col; });
    if (cells.length < 2) return;
    var sorted = cells.slice().sort(function (a, b) { return columnOrder.indexOf(a.dataset.col) - columnOrder.indexOf(b.dataset.col); });
    var inOrder = sorted.every(function (c, i) { return c === cells[i]; });
    if (inOrder) return;
    sorted.forEach(function (c) { parent.appendChild(c); });
  }
  function applyColumnOrder(){
    [].forEach.call(document.querySelectorAll('tr, colgroup'), reorderChildren);
  }
  function refreshAfterReorder(){
    applyColumnOrder();
    renderStats(lastTableRows);
    var pop = document.getElementById('columnsPopover');
    if (pop && pop.style.display !== 'none') renderColumnsPopover();
  }
  function moveColumn(fromKey, toKey, after){
    if (fromKey === toKey) return;
    var next = columnOrder.filter(function (k) { return k !== fromKey; });
    var at = next.indexOf(toKey);
    if (at === -1) return;
    next.splice(after ? at + 1 : at, 0, fromKey);
    columnOrder = next;
    saveColumnOrder();
    refreshAfterReorder();
  }
  function stepColumn(key, delta){
    var i = columnOrder.indexOf(key), j = i + delta;
    if (i === -1 || j < 0 || j >= columnOrder.length) return;
    var next = columnOrder.slice(); next.splice(i, 1); next.splice(j, 0, key);
    columnOrder = next;
    saveColumnOrder();
    refreshAfterReorder();
  }
  var dragKey = null;
  function clearDropMarks(){ [].forEach.call(document.querySelectorAll('th.drop-before, th.drop-after, th.col-dragging'), function (t) { t.classList.remove('drop-before', 'drop-after', 'col-dragging'); }); }
  document.addEventListener('dragstart', function (e) {
    var th = e.target.closest && e.target.closest('th[data-sort-key][data-col]');
    if (!th || th.querySelector('input')) { return; }
    dragKey = th.dataset.col;
    th.classList.add('col-dragging');
    try { e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', dragKey); } catch (err) { /* ignore */ }
  });
  document.addEventListener('dragover', function (e) {
    if (!dragKey) return;
    var th = e.target.closest && e.target.closest('th[data-sort-key][data-col]');
    if (!th || th.dataset.col === dragKey) return;
    e.preventDefault();
    var r = th.getBoundingClientRect(), after = e.clientX > r.left + r.width / 2;
    [].forEach.call(document.querySelectorAll('th.drop-before, th.drop-after'), function (t) { t.classList.remove('drop-before', 'drop-after'); });
    th.classList.add(after ? 'drop-after' : 'drop-before');
  });
  document.addEventListener('drop', function (e) {
    if (!dragKey) return;
    var th = e.target.closest && e.target.closest('th[data-sort-key][data-col]');
    if (!th) return;
    e.preventDefault();
    var r = th.getBoundingClientRect(), after = e.clientX > r.left + r.width / 2;
    var from = dragKey; dragKey = null; clearDropMarks();
    moveColumn(from, th.dataset.col, after);
  });
  document.addEventListener('dragend', function () { dragKey = null; clearDropMarks(); });
  if (orderNeedsMigrate) saveColumnOrder();

  function applyColumnVisibility(){
    var body = document.getElementById('cbBody');
    COLUMN_DEFS.forEach(function (c) { body.classList.toggle('hide-col-' + c.key, hiddenColumns.has(c.key)); });
    var w = dataColWidth().toFixed(4) + '%';
    [].forEach.call(body.querySelectorAll('colgroup > col[data-col]'), function (col) { col.style.width = w; });
  }
  function renderColumnsPopover(){
    var defs = {}; COLUMN_DEFS.forEach(function (c) { defs[c.key] = c; });
    var rowsHTML = columnOrder.map(function (key, i) {
      var checked = hiddenColumns.has(key) ? '' : 'checked';
      return '<div class="col-row"><label><input type="checkbox" data-col-key="' + key + '" ' + checked + '>' + esc(colName(key)) + '</label>' +
        '<span class="col-move"><button type="button" data-move-key="' + key + '" data-move="-1" title="Move left"' + (i === 0 ? ' disabled' : '') + '>&#9650;</button>' +
        '<button type="button" data-move-key="' + key + '" data-move="1" title="Move right"' + (i === columnOrder.length - 1 ? ' disabled' : '') + '>&#9660;</button></span></div>';
    }).join('');
    var resets = [];
    if (Object.keys(customNames).length) resets.push('<a id="resetColNames">Reset column names</a>');
    if (!isDefaultOrder(columnOrder)) resets.push('<a id="resetColOrder">Reset column order</a>');
    document.getElementById('columnsPopover').innerHTML = rowsHTML +
      (resets.length ? '<div class="columns-popover-divider"></div><div class="cols-reset">' + resets.join('<br>') + '</div>' : '');
  }
  document.getElementById('columnsBtn').addEventListener('click', function (e) {
    e.stopPropagation();
    var pop = document.getElementById('columnsPopover');
    var opening = pop.style.display === 'none';
    if (opening) renderColumnsPopover();
    pop.style.display = opening ? 'block' : 'none';
  });
  document.getElementById('columnsPopover').addEventListener('click', function (e) {
    e.stopPropagation();
    if (e.target.id === 'resetColNames') { customNames = {}; saveColumnNames(); refreshAfterRename(); renderColumnsPopover(); }
    if (e.target.id === 'resetColOrder') { columnOrder = DEFAULT_ORDER.slice(); saveColumnOrder(); refreshAfterReorder(); }
    var mv = e.target.closest && e.target.closest('button[data-move-key]');
    if (mv && !mv.disabled) stepColumn(mv.dataset.moveKey, parseInt(mv.dataset.move, 10));
  });
  document.getElementById('columnsPopover').addEventListener('change', function (e) {
    var key = e.target.dataset.colKey;
    if (!key) return;
    if (e.target.checked) hiddenColumns.delete(key); else hiddenColumns.add(key);
    saveHiddenColumns();
    applyColumnVisibility();
    renderStats(lastTableRows);
  });
  document.addEventListener('click', function () { document.getElementById('columnsPopover').style.display = 'none'; });

  function sortRows(rows){
    var getVal = SORT_VALUE_GETTERS[sortState.key];
    var dir = sortState.dir === 'desc' ? -1 : 1;
    return rows.slice().sort(function (a, b) {
      var va = getVal(a), vb = getVal(b);
      if ((va === null || va === undefined || isNaN(va)) && (vb === null || vb === undefined || isNaN(vb))) return 0;
      if (va === null || va === undefined || isNaN(va)) return 1; // nulls last, either direction
      if (vb === null || vb === undefined || isNaN(vb)) return -1;
      if (va < vb) return -1 * dir;
      if (va > vb) return 1 * dir;
      // Secondary sort by period within a unit (or vice versa) so equal keys don't
      // reorder arbitrarily on every re-sort.
      if (sortState.key !== 'start' && a.unit === b.unit) return a.start < b.start ? -1 : (a.start > b.start ? 1 : 0);
      return 0;
    });
  }

  document.getElementById('cbTableHeadRow').addEventListener('click', function (e) {
    var th = e.target.closest('th[data-sort-key]');
    if (!th) return;
    var key = th.dataset.sortKey;
    if (sortState.key === key) {
      sortState.dir = sortState.dir === 'asc' ? 'desc' : 'asc';
    } else {
      sortState.key = key;
      sortState.dir = 'asc';
    }
    renderTable(lastTableRows);
  });

  function updateSortIndicators(){
    var ths = document.querySelectorAll('#cbTableHeadRow th[data-sort-key]');
    ths.forEach(function (th) {
      var active = th.dataset.sortKey === sortState.key;
      th.classList.toggle('sorted', active);
      th.querySelector('.sort-arrow').textContent = active ? (sortState.dir === 'asc' ? '▲' : '▼') : '';
    });
  }

  // ---- Purchase drill-down -- reuses ../summary/api/data.php?mode=detail, same
  // endpoint and cache-by-id pattern the main report's row-expand uses.
  function purchaseDetailTableHTML(data){
    if(!data.rows.length){
      return '<div class="detail-empty">No individual purchases found for this unit in this period.</div>';
    }
    // unitPrice*/cost* come from the API as $/Litre -- converting a rate to $/Gallon
    // means multiplying, not dividing, by the same factor fuelSubVal() divides
    // quantities by. The API's "Combined" mode is exactly this report's Company rate:
    // FuelPrice.FCAPrice for an External-flagged location, YardPrice otherwise -- the
    // same per-purchase split used for Broker (BrokerCardlock/BrokerYard), so the two
    // line up purchase-for-purchase and Difference is just Broker minus Company.
    function priceDisplay(unitPrice){
      if (unitPrice == null) return '&mdash;';
      var v = fuelUnit === 'l' ? Number(unitPrice) : Number(unitPrice) * LITRES_PER_GALLON;
      return '$' + v.toFixed(4);
    }
    function costDisplay(cost){
      return cost != null
        ? fmtMoney(cost)
        : '<span class="num-bad" title="This purchase\'s date falls outside every Fuel Pricing date range on file">no pricing</span>';
    }
    var rowsHTML = data.rows.map(function (p) {
      var litres = p.litres != null ? fuelSubVal(Number(p.litres)) : null;
      var actualCls = p.isActualCombined ? ' class="actual-val" title="Recorded on the purchase (Fuel Detail), not calculated from the pricing table"' : '';
      var diff = (p.costBroker != null && p.costCombined != null) ? (p.costBroker - p.costCombined) : null;
      return '<tr>' +
        '<td style="text-align:left;">' + p.purchaseDate + '</td>' +
        '<td>' + fmtNum(litres, 2) + '</td>' +
        '<td style="text-align:left;">' + (p.location || '') + '</td>' +
        '<td' + actualCls + '>' + priceDisplay(p.unitPriceCombined) + '</td>' +
        '<td' + actualCls + '>' + costDisplay(p.costCombined) + '</td>' +
        '<td>' + priceDisplay(p.unitPriceBroker) + '</td>' +
        '<td>' + costDisplay(p.costBroker) + '</td>' +
        '<td>' + (diff != null ? fmtMoney(diff) : '&mdash;') + '</td>' +
        '</tr>';
    }).join('');
    var html = '<table><thead><tr>' +
      '<th style="text-align:left;">Date</th><th>' + esc(fuelLabel()) + '</th><th style="text-align:left;">Location</th>' +
      '<th>Company Rate</th><th>Company $</th><th>Broker Rate</th><th>Broker $</th><th>Difference</th>' +
      '</tr></thead><tbody>' + rowsHTML + '</tbody></table>';
    if (data.truncated) {
      html += '<div class="detail-note">Showing the first ' + data.rows.length.toLocaleString() + ' of ' + data.total.toLocaleString() + ' purchases.</div>';
    }
    return html;
  }
  function loadPurchases(taxId, bodyEl){
    bodyEl.innerHTML = '<div class="detail-loading">Loading purchases&hellip;</div>';
    var params = new URLSearchParams({ mode: 'detail', id: taxId });
    fetch(DETAIL_API_URL + '?' + params.toString())
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if(!data.ok){ bodyEl.innerHTML = '<div class="detail-note">Couldn\'t load: ' + esc(data.error) + '</div>'; return; }
        detailCache[taxId] = data;
        bodyEl.innerHTML = purchaseDetailTableHTML(data);
        setSecCount(bodyEl, data.total != null ? data.total : data.rows.length);
      })
      .catch(function (err) { bodyEl.innerHTML = '<div class="detail-note">Couldn\'t load purchases.</div>'; console.error(err); });
  }

  // ---- Orders drill-down (second section) -- orders delivered OR picked up by this unit in
  // this row's period, from orders-detail.php. Only orders whose DELIVERY unit matches are
  // included in the Order Fuel Surcharge column, so pickup-only orders are dimmed and left
  // out of the totals line.
  function ordersDetailTableHTML(data){
    if(!data.rows.length){
      return '<div class="detail-empty">No orders found for this unit in this period.</div>';
    }
    var tw = 0, tm = 0, trv = 0, tf = 0, pickupOnly = 0;
    var rowsHTML = data.rows.map(function (o) {
      if(o.counted){ tw += o.weight || 0; tm += o.miles || 0; trv += o.revenue || 0; tf += o.fuel || 0; }
      else pickupOnly++;
      return '<tr' + (o.counted ? '' : ' class="pickup-only" title="Picked up by this unit but delivered by another -- not in Order Fuel Surcharge"') + '>' +
        '<td style="text-align:left;">' + esc(o.date || '') + '</td>' +
        '<td style="text-align:left;">' + esc(o.order || '') + '</td>' +
        '<td>' + fmtNum(o.weight, 0) + '</td>' +
        '<td>' + fmtNum(o.miles, 0) + '</td>' +
        '<td>' + fmtMoney(o.revenue) + '</td>' +
        '<td>' + fmtMoney(o.fuel) + '</td>' +
        '<td style="text-align:left;">' + esc(o.pickupUnit || '') + '</td>' +
        '<td style="text-align:left;">' + esc(o.deliveryUnit || '') + '</td>' +
        '<td style="text-align:left;">' + esc(o.trailer || '') + '</td>' +
        '</tr>';
    }).join('');
    var html = '<table class="orders-table"><thead><tr>' +
      '<th style="text-align:left;">Delivered</th><th style="text-align:left;">Order #</th><th>Weight</th><th>Miles</th><th>Revenue</th><th>Fuel Surcharge</th>' +
      '<th style="text-align:left;">Pickup Unit #</th><th style="text-align:left;">Delivery Unit #</th><th style="text-align:left;">Trailer #</th>' +
      '</tr></thead><tbody>' + rowsHTML + '</tbody><tfoot><tr class="orders-total">' +
      '<td style="text-align:left;" colspan="2">Total (delivered by this unit)</td><td>' + fmtNum(tw, 0) + '</td><td>' + fmtNum(tm, 0) + '</td><td>' + fmtMoney(trv) + '</td><td>' + fmtMoney(tf) + '</td><td colspan="3"></td>' +
      '</tr></tfoot></table>';
    if (pickupOnly) html += '<div class="detail-note">Dimmed rows (' + pickupOnly + ') were picked up by this unit but delivered by another, so they are not in the totals or the Order Fuel Surcharge column.</div>';
    if (data.truncated) html += '<div class="detail-note">Showing the first ' + data.rows.length.toLocaleString() + ' of ' + data.total.toLocaleString() + ' orders.</div>';
    return html;
  }
  var orderCache = {};
  function loadOrders(taxId, bodyEl){
    bodyEl.innerHTML = '<div class="detail-loading">Loading orders&hellip;</div>';
    fetch(ORDERS_DETAIL_URL + '?id=' + encodeURIComponent(taxId))
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if(!data.ok){ bodyEl.innerHTML = '<div class="detail-note">Couldn\'t load: ' + esc(data.error) + '</div>'; return; }
        orderCache[taxId] = data;
        bodyEl.innerHTML = ordersDetailTableHTML(data);
        setSecCount(bodyEl, data.total);
      })
      .catch(function (err) { bodyEl.innerHTML = '<div class="detail-note">Couldn\'t load orders.</div>'; console.error(err); });
  }

  // ---- Collapsible sections inside a drill-down. The collapsed/expanded choice is
  // remembered per browser for each section type (not per row).
  var SEC_STORE_KEY = 'fuel-broker-chargeback-detail-collapsed';
  var collapsedSecs = (function () {
    try { var v = JSON.parse(localStorage.getItem(SEC_STORE_KEY) || '{}'); return (v && typeof v === 'object') ? v : {}; }
    catch (e) { return {}; }
  })();
  function saveCollapsedSecs(){ try { localStorage.setItem(SEC_STORE_KEY, JSON.stringify(collapsedSecs)); } catch (e) {} }
  function setSecCount(bodyEl, n){
    var sec = bodyEl.closest('.dsec');
    var c = sec && sec.querySelector('.dsec-count');
    if(c) c.textContent = '(' + Number(n).toLocaleString() + ')';
  }
  function secHTML(key, title){
    var collapsed = !!collapsedSecs[key];
    return '<div class="dsec' + (collapsed ? ' collapsed' : '') + '" data-sec="' + key + '">' +
      '<div class="dsec-head" role="button" tabindex="0" aria-expanded="' + (collapsed ? 'false' : 'true') + '">' +
      '<span class="chevron">&#9656;</span><span class="dsec-title">' + title + '</span><span class="dsec-count"></span></div>' +
      '<div class="dsec-body"></div></div>';
  }
  function toggleSec(head){
    var sec = head.closest('.dsec');
    var collapsed = sec.classList.toggle('collapsed');
    head.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    collapsedSecs[sec.dataset.sec] = collapsed;
    saveCollapsedSecs();
  }
  document.addEventListener('click', function (e) {
    var head = e.target.closest('.dsec-head');
    if(head) toggleSec(head);
  });
  document.addEventListener('keydown', function (e) {
    if(e.key !== 'Enter' && e.key !== ' ') return;
    var head = e.target.closest && e.target.closest('.dsec-head');
    if(head){ e.preventDefault(); toggleSec(head); }
  });
  function fillDetail(id, wrapEl){
    if(!wrapEl.querySelector('.dsec')){
      wrapEl.innerHTML = secHTML('purchases', 'Fuel purchases') + secHTML('orders', 'Orders');
    }
    var pBody = wrapEl.querySelector('.dsec[data-sec="purchases"] .dsec-body');
    var oBody = wrapEl.querySelector('.dsec[data-sec="orders"] .dsec-body');
    if(detailCache[id]){
      pBody.innerHTML = purchaseDetailTableHTML(detailCache[id]);
      setSecCount(pBody, detailCache[id].total != null ? detailCache[id].total : detailCache[id].rows.length);
    } else loadPurchases(id, pBody);
    if(orderCache[id]){
      oBody.innerHTML = ordersDetailTableHTML(orderCache[id]);
      setSecCount(oBody, orderCache[id].total);
    } else loadOrders(id, oBody);
  }
  function toggleRow(row){
    // The matching detail row is always the very next sibling rowHTML() emits it as
    // (never a document-wide lookup by id) -- a grouped view's nested unit/month
    // table shares the exact same rowHTML() markup, and a document-wide
    // `.detail-row[data-detail-for="ID"]` lookup can find a different, hidden copy
    // of the same id left over in the (now-hidden) flat table instead of the one
    // actually under this click.
    var id = row.dataset.id;
    var detailRow = row.nextElementSibling;
    if (!detailRow || !detailRow.classList.contains('detail-row')) return;
    var opening = detailRow.style.display === 'none';
    detailRow.style.display = opening ? 'table-row' : 'none';
    row.classList.toggle('expanded', opening);
    if(!opening) return;
    fillDetail(id, detailRow.querySelector('.detail-wrap'));
  }
  document.getElementById('cbTableBody').addEventListener('click', function (e) {
    var row = e.target.closest('tr.ub-row');
    if(row) toggleRow(row);
  });

  // hideCol lets a nested group table skip whichever leading column is already implied
  // by its own group header -- 'unit' when grouped By Unit (every nested row IS that
  // unit), 'period' when grouped By Month (every nested row IS that month) -- so it's
  // never shown twice. The flat table and a By-??? group's own un-grouped rows (groupBy
  // 'none') pass nothing and show both as always.
  function rowHTML(r, hideCol){
    var companyRate = companyRateVal(r);
    var brokerRate = brokerRateVal(r);
    var rateDiff = rateDiffVal(r);
    var yardDiff = yardDiffVal(r);
    var cardlockDiff = cardlockDiffVal(r);
    var totalCompany = totalCostCompanyVal(r);
    var totalDiff = totalDiffVal(r);
    var leadCells = [];
    if (hideCol !== 'unit') leadCells.push(esc(r.unit) + (r.driver ? ' <span style="font-weight:400;color:#8a8576;">&middot; ' + esc(r.driver) + '</span>' : ''));
    if (hideCol !== 'period') leadCells.push(formatPeriodLabel(r.start));
    // Nested under a group row (hideCol set) there is exactly one lead cell, spanning the group
    // table's three lead columns so the data columns line up with it (see .nested-lead).
    var leadHTML = leadCells.map(function (text, i) {
      var nested = hideCol ? ' colspan="3" class="nested-lead"' : '';
      return '<td' + nested + '>' + (i === 0 ? '<span class="chevron">&#9656;</span>' : '') + text + '</td>';
    }).join('');
    var colspan = hideCol ? 22 : 21;
    return '<tr class="ub-row" data-id="' + r.id + '">' +
      leadHTML +
      '<td data-col="distance">' + fmtNum(distVal(r), 0) + '</td>' +
      '<td data-col="litres">' + fmtNum(fuelVal(r), 0) + '</td>' +
      '<td data-col="economy">' + fmtNum(economyVal(r), 2) + '</td>' +
      '<td data-col="yardLitres">' + fmtNum(fuelSubVal(r.yardLitres), 0) + '</td>' +
      '<td data-col="yardCostCompany">' + fmtMoney(r.yardCostCompany) + '</td>' +
      '<td data-col="yardCost">' + fmtMoney(r.yardCost) + '</td>' +
      '<td data-col="yardDiff">' + fmtMoney(yardDiff) + '</td>' +
      '<td data-col="cardlockLitres">' + fmtNum(fuelSubVal(r.cardlockLitres), 0) + '</td>' +
      '<td data-col="cardlockCostCompany">' + fmtMoney(r.cardlockCostCompany) + '</td>' +
      '<td data-col="cardlockCost">' + fmtMoney(r.cardlockCost) + '</td>' +
      '<td data-col="cardlockDiff">' + fmtMoney(cardlockDiff) + '</td>' +
      '<td data-col="totalCost">' + fmtMoney(r.totalCost) + '</td>' +
      '<td data-col="totalCostCompany">' + fmtMoney(totalCompany) + '</td>' +
      '<td data-col="totalDiff">' + fmtMoney(totalDiff) + '</td>' +
      '<td data-col="orderFuel" title="' + (r.orderCount || 0) + ' order(s) delivered by this unit in the period">' + fmtMoney(r.orderFuel) + '</td>' +
      '<td data-col="recouped">' + fmtMoney(recoupedVal(r)) + '</td>' +
      '<td data-col="companyRate">' + (companyRate !== null && companyRate !== undefined ? '$' + companyRate.toFixed(3) : '&mdash;') + '</td>' +
      '<td data-col="brokerRate">' + (brokerRate !== null && brokerRate !== undefined ? '$' + brokerRate.toFixed(3) : '&mdash;') + '</td>' +
      '<td data-col="rateDiff">' + (rateDiff !== null && rateDiff !== undefined ? '$' + rateDiff.toFixed(3) : '&mdash;') + '</td>' +
      '</tr>' +
      '<tr class="detail-row" data-detail-for="' + r.id + '" style="display:none;">' +
      '<td colspan="' + colspan + '"><div class="detail-wrap"></div></td>' +
      '</tr>';
  }

  // =====================================================================
  // Grouping -- All Rows/By Unit/By Month, computed entirely client-side (one
  // level, no further sub-grouping) since this report's whole dataset is
  // already embedded and bounded by Broker fleet size x months, not purchase
  // volume. A group's totals are true sums of its rows, and Economy is
  // SUM(distance)/SUM(gallons) over the group -- never an average of each
  // row's own Economy -- same convention fuel_cost_select_cols()'s callers use
  // everywhere else in Fuel Reporting.
  var GROUP_DEFS = {
    unit: {
      keyFn: function (r) { return String(r.unit); },
      labelFn: function (r) { return r.unit + (r.driver ? ' \u00b7 ' + r.driver : ''); },
    },
    month: {
      keyFn: function (r) { return r.start.slice(0, 7); },
      labelFn: function (r) { return formatPeriodLabel(r.start); },
    },
  };

  function buildGroups(rows, groupBy){
    var def = GROUP_DEFS[groupBy];
    var map = {}, order = [];
    rows.forEach(function (r) {
      var key = def.keyFn(r);
      if (!map[key]) { map[key] = { key: key, label: def.labelFn(r), rows: [] }; order.push(key); }
      map[key].rows.push(r);
    });
    return order.map(function (key) {
      var g = map[key];
      var units = {};
      // Every raw total a group needs (distance in both units, fuel in both units, the
      // litre-only sub-splits) is summed here; distVal()/fuelVal()/economyVal() then work
      // on a group object exactly as they do on a plain row, since the field names match.
      var totalMiles = 0, totalKm = 0, totalLitres = 0, totalGallons = 0, totalYardLitres = 0, totalYardCost = 0, totalYardCostCompany = 0,
          totalCardlockLitres = 0, totalCardlockCost = 0, totalCardlockCostCompany = 0, totalOwed = 0, anyOwed = false,
          totalOrderFuel = 0, anyOrderFuel = false, totalOrderCount = 0;
      g.rows.forEach(function (r) {
        units[r.unit] = true;
        totalMiles += r.distance || 0;
        totalKm += r.km || 0;
        totalLitres += r.litres || 0;
        totalGallons += r.gallons || 0;
        totalYardLitres += r.yardLitres || 0;
        totalYardCost += r.yardCost || 0;
        totalYardCostCompany += r.yardCostCompany || 0;
        totalCardlockLitres += r.cardlockLitres || 0;
        totalCardlockCost += r.cardlockCost || 0;
        totalCardlockCostCompany += r.cardlockCostCompany || 0;
        if (r.totalCost !== null) { totalOwed += r.totalCost; anyOwed = true; }
        if (r.orderFuel !== null && r.orderFuel !== undefined) { totalOrderFuel += r.orderFuel; anyOrderFuel = true; }
        totalOrderCount += r.orderCount || 0;
      });
      return {
        key: g.key, label: g.label, rows: g.rows,
        unitCount: Object.keys(units).length,
        rowCount: g.rows.length,
        distance: totalMiles,
        km: totalKm,
        litres: totalLitres,
        gallons: totalGallons,
        economy: totalGallons > 0 ? (totalMiles / totalGallons) : null,
        economyL100km: totalKm > 0 ? (totalLitres / totalKm * 100) : null,
        yardLitres: totalYardLitres,
        yardCost: totalYardCost,
        yardCostCompany: totalYardCostCompany,
        cardlockLitres: totalCardlockLitres,
        cardlockCost: totalCardlockCost,
        cardlockCostCompany: totalCardlockCostCompany,
        totalCost: anyOwed ? totalOwed : null,
        orderFuel: anyOrderFuel ? totalOrderFuel : null,
        orderCount: totalOrderCount,
      };
    });
  }

  var GROUP_SORT_VALUE_GETTERS = {
    label: function (g) { return g.label; },
    unitCount: function (g) { return g.unitCount; },
    rowCount: function (g) { return g.rowCount; },
    distance: function (g) { return distVal(g); },
    litres: function (g) { return fuelVal(g); },
    economy: function (g) { return economyVal(g); },
    yardLitres: function (g) { return g.yardLitres; },
    yardCostCompany: function (g) { return g.yardCostCompany; },
    yardCost: function (g) { return g.yardCost; },
    yardDiff: function (g) { return yardDiffVal(g); },
    cardlockLitres: function (g) { return g.cardlockLitres; },
    cardlockCostCompany: function (g) { return g.cardlockCostCompany; },
    cardlockCost: function (g) { return g.cardlockCost; },
    cardlockDiff: function (g) { return cardlockDiffVal(g); },
    totalCost: function (g) { return g.totalCost; },
    totalCostCompany: function (g) { return totalCostCompanyVal(g); },
    totalDiff: function (g) { return totalDiffVal(g); },
    orderFuel: function (g) { return g.orderFuel; },
    recouped: function (g) { return recoupedVal(g); },
    companyRate: function (g) { return companyRateVal(g); },
    brokerRate: function (g) { return brokerRateVal(g); },
    rateDiff: function (g) { return rateDiffVal(g); },
  };
  var groupSortState = { key: 'label', dir: 'asc' };
  var lastGroupRows = [];

  function sortGroups(groups){
    var getVal = GROUP_SORT_VALUE_GETTERS[groupSortState.key];
    var dir = groupSortState.dir === 'desc' ? -1 : 1;
    return groups.slice().sort(function (a, b) {
      var va = getVal(a), vb = getVal(b);
      if (typeof va === 'string' || typeof vb === 'string') {
        va = (va === null || va === undefined) ? '' : String(va);
        vb = (vb === null || vb === undefined) ? '' : String(vb);
        if (va < vb) return -1 * dir;
        if (va > vb) return 1 * dir;
        return 0;
      }
      if ((va === null || va === undefined || isNaN(va)) && (vb === null || vb === undefined || isNaN(vb))) return 0;
      if (va === null || va === undefined || isNaN(va)) return 1; // nulls last, either direction
      if (vb === null || vb === undefined || isNaN(vb)) return -1;
      if (va < vb) return -1 * dir;
      if (va > vb) return 1 * dir;
      return 0;
    });
  }

  document.getElementById('cbGroupTableHeadRow').addEventListener('click', function (e) {
    var th = e.target.closest('th[data-sort-key]');
    if (!th) return;
    var key = th.dataset.sortKey;
    if (groupSortState.key === key) {
      groupSortState.dir = groupSortState.dir === 'asc' ? 'desc' : 'asc';
    } else {
      groupSortState.key = key;
      groupSortState.dir = key === 'label' ? 'asc' : 'desc';
    }
    renderGroupTable(lastTableRows);
  });

  function updateGroupSortIndicators(){
    var ths = document.querySelectorAll('#cbGroupTableHeadRow th[data-sort-key]');
    ths.forEach(function (th) {
      var active = th.dataset.sortKey === groupSortState.key;
      th.classList.toggle('sorted', active);
      th.querySelector('.sort-arrow').textContent = active ? (groupSortState.dir === 'asc' ? '▲' : '▼') : '';
    });
  }

  function toggleGroupRow(row){
    // Same adjacent-sibling pattern as toggleRow(), for the same reason -- avoids a
    // document-wide id lookup ever resolving to the wrong row.
    var detailRow = row.nextElementSibling;
    if (!detailRow || !detailRow.classList.contains('grp-detail-row')) return;
    var opening = detailRow.style.display === 'none';
    detailRow.style.display = opening ? 'table-row' : 'none';
    row.classList.toggle('expanded', opening);
  }

  document.getElementById('cbGroupTableBody').addEventListener('click', function (e) {
    var ubRow = e.target.closest('tr.ub-row');
    if (ubRow) { toggleRow(ubRow); return; }
    var grpRow = e.target.closest('tr.grp-row');
    if (grpRow) toggleGroupRow(grpRow);
  });

  function groupRowHTML(g, idx){
    var gid = 'grp' + idx;
    // Every nested row already shares this group's own Unit (grouped By Unit) or Month
    // (grouped By Month), so that one column would just repeat the group header's own
    // label on every leaf row -- rowHTML()'s hideCol drops it there.
    var hideCol = currentGroupBy === 'unit' ? 'unit' : (currentGroupBy === 'month' ? 'period' : null);
    var nestedRowsHTML = g.rows.slice().sort(function (a, b) {
      return (parseFloat(a.unit) - parseFloat(b.unit)) || (a.start < b.start ? -1 : (a.start > b.start ? 1 : 0));
    }).map(function (r) { return rowHTML(r, hideCol); }).join('');
    var companyRate = companyRateVal(g);
    var brokerRate = brokerRateVal(g);
    var rateDiff = rateDiffVal(g);
    var yardDiff = yardDiffVal(g);
    var cardlockDiff = cardlockDiffVal(g);
    var totalCompany = totalCostCompanyVal(g);
    var totalDiff = totalDiffVal(g);
    return '<tr class="grp-row" data-gid="' + gid + '">' +
      '<td style="text-align:left;"><span class="chevron">&#9656;</span>' + esc(g.label) + '</td>' +
      (currentGroupBy === 'unit' ? '' : '<td>' + g.unitCount.toLocaleString() + '</td>') +
      '<td>' + g.rowCount.toLocaleString() + '</td>' +
      '<td data-col="distance">' + fmtNum(distVal(g), 0) + '</td>' +
      '<td data-col="litres">' + fmtNum(fuelVal(g), 0) + '</td>' +
      '<td data-col="economy">' + fmtNum(economyVal(g), 2) + '</td>' +
      '<td data-col="yardLitres">' + fmtNum(fuelSubVal(g.yardLitres), 0) + '</td>' +
      '<td data-col="yardCostCompany">' + fmtMoney(g.yardCostCompany) + '</td>' +
      '<td data-col="yardCost">' + fmtMoney(g.yardCost) + '</td>' +
      '<td data-col="yardDiff">' + fmtMoney(yardDiff) + '</td>' +
      '<td data-col="cardlockLitres">' + fmtNum(fuelSubVal(g.cardlockLitres), 0) + '</td>' +
      '<td data-col="cardlockCostCompany">' + fmtMoney(g.cardlockCostCompany) + '</td>' +
      '<td data-col="cardlockCost">' + fmtMoney(g.cardlockCost) + '</td>' +
      '<td data-col="cardlockDiff">' + fmtMoney(cardlockDiff) + '</td>' +
      '<td data-col="totalCost">' + fmtMoney(g.totalCost) + '</td>' +
      '<td data-col="totalCostCompany">' + fmtMoney(totalCompany) + '</td>' +
      '<td data-col="totalDiff">' + fmtMoney(totalDiff) + '</td>' +
      '<td data-col="orderFuel" title="' + (g.orderCount || 0) + ' order(s)">' + fmtMoney(g.orderFuel) + '</td>' +
      '<td data-col="recouped">' + fmtMoney(recoupedVal(g)) + '</td>' +
      '<td data-col="companyRate">' + (companyRate !== null && companyRate !== undefined ? '$' + companyRate.toFixed(3) : '&mdash;') + '</td>' +
      '<td data-col="brokerRate">' + (brokerRate !== null && brokerRate !== undefined ? '$' + brokerRate.toFixed(3) : '&mdash;') + '</td>' +
      '<td data-col="rateDiff">' + (rateDiff !== null && rateDiff !== undefined ? '$' + rateDiff.toFixed(3) : '&mdash;') + '</td>' +
      '</tr>' +
      '<tr class="grp-detail-row" data-grp-detail-for="' + gid + '" style="display:none;">' +
      '<td colspan="22"><div class="detail-wrap"><table>' + colgroupHTML(3) + '<thead><tr>' +
      (hideCol === 'unit' ? '' : '<th colspan="3" class="nested-lead">Unit</th>') +
      (hideCol === 'period' ? '' : '<th colspan="3" class="nested-lead">Period</th>') +
      '<th data-col="distance">' + esc(distLabel()) + '</th><th data-col="litres">' + esc(fuelLabel()) + '</th><th data-col="economy">' + esc(economyLabel()) + '</th>' +
      '<th data-col="yardLitres">Yard ' + esc(fuelLabel()) + '</th><th data-col="yardCostCompany">Yard $ (Company)</th><th data-col="yardCost">Yard $ (Broker)</th><th data-col="yardDiff">Yard Difference</th>' +
      '<th data-col="cardlockLitres">CL ' + esc(fuelLabel()) + '</th><th data-col="cardlockCostCompany">CL $ (Company)</th><th data-col="cardlockCost">CL $ (Broker)</th><th data-col="cardlockDiff">CL Difference</th>' +
      '<th data-col="totalCost">Total Owed</th><th data-col="totalCostCompany">Total $ (Company)</th><th data-col="totalDiff" title="Total Recouped minus Total $ (Company)">Total Difference</th><th data-col="orderFuel">Order Fuel Surcharge</th><th data-col="recouped">Total Recouped</th>' +
      '<th data-col="companyRate">' + esc(companyRateLabel()) + '</th><th data-col="brokerRate">' + esc(brokerRateLabel()) + '</th><th data-col="rateDiff">' + esc(rateDiffLabel()) + '</th>' +
      '</tr></thead><tbody>' + nestedRowsHTML + '</tbody></table></div></td>' +
      '</tr>';
  }

  function renderGroupTable(rows){
    var groups = buildGroups(rows, currentGroupBy);
    // Grouped By Unit every group is exactly one unit (Units would always be 1), so drop the
    // column and give its width to Months so the data columns stay lined up with the nested tables.
    var uTh = document.querySelector('#cbGroupTableHeadRow th[data-sort-key="unitCount"]');
    var byUnit = currentGroupBy === 'unit';
    if (uTh) uTh.style.display = byUnit ? 'none' : '';
    var gcols = document.querySelectorAll('#cbGroupTable > colgroup > col');
    var LW = leadW();
    if (gcols.length > 2) { gcols[1].style.display = byUnit ? 'none' : ''; for (var gi = 0; gi < 3; gi++) gcols[gi].style.width = LW[gi] + '%'; }
    var gTh = document.querySelector('#cbGroupTableHeadRow th[data-sort-key="label"]');
    if (gTh) gTh.firstChild.nodeValue = byUnit ? 'Unit' : (currentGroupBy === 'month' ? 'Month' : 'Group');
    applyColumnVisibility();
    lastGroupRows = groups;
    var sorted = sortGroups(groups);
    updateGroupSortIndicators();
    document.getElementById('cbGroupTableBody').innerHTML = sorted.map(groupRowHTML).join('');
    // Re-apply the user's column names and order to the freshly built rows. Without this, clicking a group
    // heading to sort rebuilt the rows in the default column order while the headings kept the saved order,
    // so every value sat under the wrong heading whenever the columns had been rearranged.
    applyColumnNames();
    applyColumnOrder();
  }

  function renderTable(rows){
    lastTableRows = rows;
    var wrap = document.querySelector('.table-wrap');
    var existingEmpty = wrap.querySelector('.empty-state');
    if (existingEmpty) existingEmpty.remove();

    if (rows.length === 0) {
      document.getElementById('cbTableBody').innerHTML = '';
      document.getElementById('cbGroupTableBody').innerHTML = '';
      document.getElementById('cbTable').style.display = 'none';
      document.getElementById('cbGroupTable').style.display = 'none';
      var p = document.createElement('p');
      p.className = 'empty-state';
      p.textContent = 'No Broker-owned unit has fuel tax data in this date range.';
      wrap.appendChild(p);
      return;
    }

    if (currentGroupBy === 'none') {
      document.getElementById('cbGroupTable').style.display = 'none';
      document.getElementById('cbTable').style.display = '';
      var sorted = sortRows(rows);
      updateSortIndicators();
      document.getElementById('cbTableBody').innerHTML = sorted.map(function (r) { return rowHTML(r); }).join('') /* NOT .map(rowHTML): map's index would arrive as rowHTML's hideCol argument and give every row after the first the nested-table lead-cell layout */;
    } else {
      document.getElementById('cbTable').style.display = 'none';
      document.getElementById('cbGroupTable').style.display = '';
      renderGroupTable(rows);
    }
    applyColumnNames();
    applyColumnOrder();
  }

  document.getElementById('groupBySeg').addEventListener('click', function (e) {
    if (e.target.tagName !== 'BUTTON' || !e.target.dataset.group) return;
    currentGroupBy = e.target.dataset.group;
    [].forEach.call(document.getElementById('groupBySeg').children, function (b) { b.classList.remove('active'); });
    e.target.classList.add('active');
    renderTable(lastTableRows);
  });

  // Same "+ All / - All" pattern as the Fuel Summary Report's #expandCollapseSeg --
  // a no-op in All Rows (there's no group row to expand) and, when grouped, only
  // the top-level group rows -- never the nested unit/month rows' own purchase
  // drill-down, which would mean an unbounded number of purchase-detail fetches.
  document.getElementById('expandCollapseSeg').addEventListener('click', function (e) {
    var btn = e.target.closest('button');
    if (!btn || currentGroupBy === 'none') return;
    var expand = btn.dataset.action === 'all';
    document.querySelectorAll('#cbGroupTableBody > tr.grp-row').forEach(function (row) {
      var detailRow = row.nextElementSibling;
      if (!detailRow || !detailRow.classList.contains('grp-detail-row')) return;
      var alreadyOpen = detailRow.style.display !== 'none';
      if (expand && !alreadyOpen) toggleGroupRow(row);
      if (!expand && alreadyOpen) toggleGroupRow(row);
    });
  });

  function applyDateRange(start, end){
    var rows = rowsInRange(start, end);
    lastDomBase = rowsInRange(start, end, true);
    renderDomicile(lastDomBase);
    renderStats(rows);
    renderTable(rows);
  }

  function applyHeaderRange(){ var r = computeSelectedRange(); applyDateRange(r.start, r.end); }
  document.getElementById('rangeSel').addEventListener('change', function (e) {
    document.getElementById('monthSelect').value = 'all'; document.getElementById('quarterSelect').value = 'all';
    if (e.target.value === 'custom') return;          // the dates are typed in; nothing to load yet
    setRange(presetRange(e.target.value)); applyHeaderRange();
  });
  ['startDateInput', 'endDateInput'].forEach(function (id) {
    document.getElementById(id).addEventListener('change', function () {
      var s = document.getElementById('startDateInput').value, en = document.getElementById('endDateInput').value;
      document.getElementById('rangeSel').value = 'custom';
      document.getElementById('monthSelect').value = 'all'; document.getElementById('quarterSelect').value = 'all';
      if (!s || !en) return;
      rangeState = { start: s, end: en }; applyHeaderRange();
    });
  });
  function monthQuarterChange(which){
    var m = document.getElementById('monthSelect').value, q = document.getElementById('quarterSelect').value;
    if (which === 'm' && m !== 'all') document.getElementById('quarterSelect').value = q = 'all';
    if (which === 'q' && q !== 'all') document.getElementById('monthSelect').value = m = 'all';
    var yr = Number((rangeState.start || todayStr()).slice(0, 4));
    if (m !== 'all') setRange(monthRangeFor(yr, m), 'custom');
    else if (q !== 'all') setRange(quarterRangeFor(yr, q), 'custom');
    else { var k = document.getElementById('rangeSel').value; setRange(presetRange(k === 'custom' ? 'thisyear' : k), k === 'custom' ? 'thisyear' : k); }
    applyHeaderRange();
  }
  document.getElementById('monthSelect').addEventListener('change', function () { monthQuarterChange('m'); });
  document.getElementById('quarterSelect').addEventListener('change', function () { monthQuarterChange('q'); });
  document.getElementById('unitSelect').addEventListener('change', function (e) {
    currentUnit = e.target.value;
    var r = computeSelectedRange();
    applyDateRange(r.start, r.end);
  });

  document.getElementById('activeSelect').addEventListener('change', function (e) {
    currentActive = e.target.value;
    var r = computeSelectedRange();
    applyDateRange(r.start, r.end);
  });


  document.getElementById('cbDom').addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-dom]'); if (!tr) return;
    var v = tr.getAttribute('data-dom'); currentDomicile = (v === currentDomicile) ? '' : v;
    var r = computeSelectedRange(); applyDateRange(r.start, r.end);
  });

  setupYearButtons();
  updateMonthQuarterEnabled();
  setupUnitSelect();
  updateHeaderLabels();
  applyColumnVisibility();
  setRange(presetRange('thisyear'), 'thisyear');
  var initial = computeSelectedRange();
  applyDateRange(initial.start, initial.end);
})();
</script>
<script>(function () { var flow = document.getElementById("cbFlow"); if (!flow) return; var secs = Array.prototype.slice.call(flow.querySelectorAll(".yc-sec"));
  secs.forEach(function (sec) { var bar = sec.querySelector(".yc-bar"), bt = document.createElement("button"); bt.type = "button"; bt.className = "fs-xb"; bt.style.marginLeft = "auto"; bt.textContent = "Expand";
    bt.addEventListener("click", function () { var on = !sec.classList.contains("yc-xl"); secs.forEach(function (o) { o.classList.remove("yc-xl"); o.querySelector(".fs-xb").textContent = "Expand"; });
      if (on) { sec.classList.add("yc-xl"); bt.textContent = "Collapse"; } flow.classList.toggle("yc-focus", on); }); bar.appendChild(bt); }); })();</script>
<?php require __DIR__ . '/../../includes/footer.php';
