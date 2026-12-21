<?php
/**
 * Fuel Broker Chargeback Scenarios -- compares different ways of charging Broker-owned trucks for fuel.
 *
 * The same four building blocks as Broker Chargeback (fuel/broker-chargeback), read once for a date range:
 *   - the litres each Broker unit bought, at a yard-type or a cardlock-type location (dbo.FuelDetail),
 *   - what that fuel costs us (yard rate from Fuel Pricing; cardlock = the price actually paid, else the FCA price),
 *   - what it is charged to the broker today (Broker Yard / Broker Cardlock rates in Fuel Pricing),
 *   - the Fuel Surcharge billed to customers on the orders the unit delivered (dbo.OrdersReporting).
 * The scenarios themselves (and their settings) are worked out in the browser, so changing a setting does not reload the page.
 * A second section checks the customer contract's fuel surcharge method (Amrize / Lafarge) against the surcharge actually billed.
 *
 * Read-only: everything goes through report_ro, nothing is written.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-broker-scenarios');
$pdo = get_pdo();

$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01', strtotime('-11 months'));
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
if ((strtotime($to) - strtotime($from)) > 800 * 86400) $from = date('Y-m-d', strtotime($to . ' -800 days'));   // keep the page quick: about two years at most
$billText = substr(trim((string)($_GET['bill'] ?? 'amrize, lafarge')), 0, 80);
$billTerms = array_slice(array_values(array_filter(array_map('trim', explode(',', $billText)), 'strlen')), 0, 5);
$brokerOnly = ($_GET['cb'] ?? '') === '1';

// The fuel surcharge rate on an order is set by its PICKUP date, so orders are placed in the date range and the month by pickup date: the day the driver arrived at the pickup
// (there is no pickup 'date only' column). An order with no pickup times falls back to its delivery date.
$pdExpr = "CAST(ISNULL(o.[Pickup Arrival], ISNULL(o.[Pickup Departure], o.[Delivery Date Only])) AS date)";
try {
    $hasPA = (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrdersReporting', 'Pickup Arrival')")->fetchColumn() && (bool)$pdo->query("SELECT COL_LENGTH('dbo.OrdersReporting', 'Pickup Departure')")->fetchColumn();
    if (!$hasPA) $pdExpr = "CAST(o.[Delivery Date Only] AS date)";
} catch (Throwable $e) { $pdExpr = "CAST(o.[Delivery Date Only] AS date)"; }
$errors = []; $fuelRows = []; $orderRows = []; $cRows = []; $cNames = [];

// 1) Fuel by Broker unit and month: litres, and the cost at the Broker rate and at our rate, split by yard and cardlock purchases.
//    Same per-purchase pricing as Broker Chargeback (latest price whose start date is on or before the purchase date).
$fuelSql = "
        SELECT va.Number AS Unit, CONVERT(varchar(7), fd.PurchaseDate, 120) AS Mth,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN 0 ELSE fd.Litres END) AS YardL,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN fd.Litres ELSE 0 END) AS CardL,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN 0 ELSE fd.Litres * pr.BrokerYard END) AS BrokerYardCost,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN fd.Litres * pr.BrokerCardlock ELSE 0 END) AS BrokerCardCost,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN 0
                     ELSE fd.Litres * (CASE WHEN COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) LIKE '%Belleville%' THEN pr.BellevilleYard
                           WHEN COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) LIKE '%Bran%ford%' THEN pr.BrantfordYard
                           ELSE COALESCE(pr.BellevilleYard, pr.BrantfordYard) END) END) AS CompanyYardCost,
            SUM(CASE WHEN flx.SupplierType = 'External' THEN COALESCE(NULLIF(fd.TotalCost, 0), fd.Litres * COALESCE(NULLIF(fd.CostPerLitre, 0), pr.FCAPrice)) ELSE 0 END) AS CompanyCardCost
        FROM " . fuel_detail_src() . " fd
        JOIN dbo.VehicleAssetInfo va ON va.Number = fd.VehicleNumber AND va.Owned = 'Broker'
        LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
        OUTER APPLY (SELECT (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrokerYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Cardlock' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrokerCardlock,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Branford Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BrantfordYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Belleville Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS BellevilleYard,
            (SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'FCA Weekly' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS FCAPrice) pr
        WHERE fd.PurchaseDate >= '$from' AND fd.PurchaseDate < DATEADD(day, 1, '$to')
        GROUP BY va.Number, CONVERT(varchar(7), fd.PurchaseDate, 120)
    ";
try { $fuelRows = $pdo->query($fuelSql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $errors[] = 'Fuel purchases could not be read: ' . safe_err($e); }
// the same fuel read for the Company-owned trucks (what the admin fee is compared with)
$coFuel = []; $coOrders = [];
try { $coFuel = $pdo->query(str_replace("va.Owned = 'Broker'", "va.Owned = 'Company'", $fuelSql))->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $errors[] = 'Company truck fuel could not be read: ' . safe_err($e); }

// Where each Company truck is parked at the end of its shift: the location of its last GPS ping each day, and the one it was at most often
$coPark = [];
try {
    $coPark = $pdo->query("
        SELECT Unit, Loc, Days, Tot FROM (
            SELECT Unit, Loc, Days, SUM(Days) OVER (PARTITION BY Unit) AS Tot, ROW_NUMBER() OVER (PARTITION BY Unit ORDER BY Days DESC, Loc) AS rn FROM (
                SELECT Unit, Loc, COUNT(*) AS Days FROM (
                    SELECT CAST(va.Number AS varchar(20)) AS Unit, LTRIM(RTRIM(g.Location)) AS Loc,
                           ROW_NUMBER() OVER (PARTITION BY va.Number, CAST(g.GPSDateTime AS date) ORDER BY g.GPSDateTime DESC, g.id DESC) AS d
                    FROM dbo.vGPSPosition g
                    JOIN dbo.VehicleAssetInfo va ON va.Owned = 'Company' AND LTRIM(RTRIM(g.VehicleNumber)) IN (CAST(va.Number AS varchar(20)), CAST(va.Number AS varchar(20)) + 'T')
                    WHERE g.GPSDateTime >= '$from' AND g.GPSDateTime < DATEADD(day, 1, '$to') AND g.Location IS NOT NULL AND LTRIM(RTRIM(g.Location)) <> ''
                ) x WHERE d = 1 GROUP BY Unit, Loc
            ) y
        ) z WHERE rn = 1
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[] = 'Company truck parking locations could not be read: ' . safe_err($e); }

// 2) Fuel Surcharge and line haul billed on the orders each Broker unit delivered (Delivery Tractor, with or without the trailing T).
$orderSql = "
        SELECT va.Number AS Unit, CONVERT(varchar(7), $pdExpr, 120) AS Mth,
            SUM(o.[Fuel Surcharge]) AS Fsc, SUM(o.[Line Haul Revenue]) AS Lh, COUNT(*) AS N
        FROM [DBA].[dbo].[OrdersReporting] o
        JOIN dbo.VehicleAssetInfo va ON va.Owned = 'Broker'
         AND LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(va.Number AS varchar(20)), CAST(va.Number AS varchar(20)) + 'T')
        WHERE o.[Order Status] = 'CMP' AND $pdExpr >= '$from' AND $pdExpr < DATEADD(day, 1, '$to')
        GROUP BY va.Number, CONVERT(varchar(7), $pdExpr, 120)
    ";
try { $orderRows = $pdo->query($orderSql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $errors[] = 'Order fuel surcharge could not be read: ' . safe_err($e); }
try { $coOrders = $pdo->query(str_replace("va.Owned = 'Broker'", "va.Owned = 'Company'", $orderSql))->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $errors[] = 'Company truck orders could not be read: ' . safe_err($e); }

// 3) The contract customer's orders by month (Bill To contains any of the words typed), for the contract surcharge check.
if ($billTerms) {
    $like = []; $bind = [];
    foreach ($billTerms as $i => $tm) { $like[] = "o.[Bill To] LIKE :b$i"; $bind[":b$i"] = '%' . $tm . '%'; }
    $scope = $brokerOnly ? " AND EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo va WHERE va.Owned = 'Broker' AND LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(va.Number AS varchar(20)), CAST(va.Number AS varchar(20)) + 'T'))" : '';
    $where = "o.[Order Status] = 'CMP' AND (" . implode(' OR ', $like) . ") AND $pdExpr >= '$from' AND $pdExpr < DATEADD(day, 1, '$to')" . $scope;
    try {
        $st = $pdo->prepare("SELECT CONVERT(varchar(10), $pdExpr, 120) AS Mth, COUNT(*) AS N, SUM(o.[Line Haul Revenue]) AS Lh, SUM(o.[Fuel Surcharge]) AS Fsc, SUM(o.[Total Weight]) AS Wt
            FROM [DBA].[dbo].[OrdersReporting] o WHERE $where GROUP BY CONVERT(varchar(10), $pdExpr, 120)");
        $st->execute($bind); $cRows = $st->fetchAll(PDO::FETCH_ASSOC);
        $st = $pdo->prepare("SELECT TOP 8 LTRIM(RTRIM(o.[Bill To])) AS Name, COUNT(*) AS N FROM [DBA].[dbo].[OrdersReporting] o WHERE $where GROUP BY LTRIM(RTRIM(o.[Bill To])) ORDER BY COUNT(*) DESC");
        $st->execute($bind); $cNames = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $errors[] = 'Contract customer orders could not be read: ' . safe_err($e); }
}

// Months in the range, and the average price per month for the locations the contract check can use as its fuel price.
$months = [];
for ($d = strtotime(substr($from, 0, 7) . '-01'); $d <= strtotime($to); $d = strtotime('+1 month', $d)) $months[] = date('Y-m', $d);
$prices = []; $dayPrices = [];
try {
    $byLoc = [];
    foreach ($pdo->query("SELECT Location, CONVERT(varchar(10), StartDate, 120) AS S, Price FROM dbo.FuelPrice ORDER BY Location, StartDate")->fetchAll(PDO::FETCH_ASSOC) as $p) $byLoc[$p['Location']][] = [$p['S'], (float)$p['Price']];
    // The contract price for a month is the average of the FCA weeks that touch the PREVIOUS month (see amrize-contract/lib.php): October is priced at September's weeks
    require_once __DIR__ . '/../../rates/amrize-contract/lib.php'; $fcaWeeks = []; try { $fcaWeeks = fca_weeks($pdo); } catch (Throwable $e) { }
    foreach (['FCA' => 'FCA Monthly', 'FCA Weekly' => 'FCA Weekly', 'Belleville Yard' => 'Belleville Yard', 'Branford Yard' => 'Branford Yard', 'Broker Cardlock' => 'Broker Cardlock', 'Broker Yard' => 'Broker Yard'] as $loc => $dbLoc) {   // the FCA monthly average and the weekly FCA price are separate Locations in Fuel Pricing
        if (empty($byLoc[$dbLoc])) continue;
        if ($loc === 'FCA') {   // always from the FCA weekly prices (never the FCA Monthly rows)
            if (!$fcaWeeks) continue;
            foreach ($months as $mth) {
                $fm = fca_rate_month($fcaWeeks, $mth); if ($fm['avg'] === null) continue;
                $prices['FCA'][$mth] = round($fm['avg'], 6); $last = min(date('Y-m-t', strtotime($mth . '-01')), $to);
                for ($dd = max($mth . '-01', $from); $dd <= $last; $dd = date('Y-m-d', strtotime($dd . ' +1 day'))) $dayPrices['FCA'][$dd] = $prices['FCA'][$mth];
            }
            continue;
        }
        foreach ($months as $mth) {   // average of the price in force on each day of the month (up to today or the range end)
            $sum = 0; $n = 0; $last = min(date('Y-m-t', strtotime($mth . '-01')), $to);
            for ($dd = max($mth . '-01', $from); $dd <= $last; $dd = date('Y-m-d', strtotime($dd . ' +1 day'))) {
                $pv = null; foreach ($byLoc[$dbLoc] as $r) { if ($r[0] <= $dd) $pv = $r[1]; else break; }
                if ($pv !== null) { $sum += $pv; $n++; $dayPrices[$loc][$dd] = $pv; }
            }
            if ($n) $prices[$loc][$mth] = round($sum / $n, 4);
        }
    }
} catch (Throwable $e) { $errors[] = 'Fuel prices could not be read: ' . safe_err($e); }

$num = function ($v) { return $v === null ? 0.0 : (float)$v; };
// Each Broker unit's terminal (Domicile on Maintenance > Vehicle Assets), for the Location filter. The page still works without the column.
$dom = [];
try {
    if ($pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn())
        foreach ($pdo->query("SELECT CAST(Number AS varchar(20)) AS Unit, LTRIM(RTRIM(Domicile)) AS Dom FROM dbo.VehicleAssetInfo WHERE Owned IN ('Broker', 'Company')")->fetchAll(PDO::FETCH_ASSOC) as $r) $dom[(string)$r['Unit']] = (string)$r['Dom'];
} catch (Throwable $e) { }
// Active / inactive per Broker unit (Active on the asset list). A unit with no value counts as active, as on Broker Chargeback.
$act = [];
try {
    foreach ($pdo->query("SELECT CAST(Number AS varchar(20)) AS Unit, Active FROM dbo.VehicleAssetInfo WHERE Owned IN ('Broker', 'Company')")->fetchAll(PDO::FETCH_ASSOC) as $r) $act[(string)$r['Unit']] = ($r['Active'] === null || (int)$r['Active'] === 1) ? 1 : 0;
} catch (Throwable $e) { }
$data = ['co' => ['fuel' => [], 'orders' => [], 'park' => new stdClass()], 'act' => $act, 'dom' => $dom, 'fuel' => [], 'orders' => [], 'contract' => [], 'prices' => $prices, 'dayPrices' => $dayPrices, 'months' => $months];
foreach ($fuelRows as $r) $data['fuel'][] = [(string)$r['Unit'], $r['Mth'], $num($r['YardL']), $num($r['CardL']), $num($r['BrokerYardCost']) + $num($r['BrokerCardCost']), $num($r['CompanyYardCost']) + $num($r['CompanyCardCost']), $num($r['CompanyYardCost']), $num($r['CompanyCardCost'])];
foreach ($coFuel as $r) $data['co']['fuel'][] = [(string)$r['Unit'], $r['Mth'], $num($r['YardL']), $num($r['CardL']), $num($r['CompanyYardCost']), $num($r['CompanyCardCost'])];
foreach ($coOrders as $r) $data['co']['orders'][] = [(string)$r['Unit'], $r['Mth'], $num($r['Fsc']), $num($r['Lh']), (int)$r['N']];
$parkMap = []; foreach ($coPark as $r) $parkMap[(string)$r['Unit']] = [(string)$r['Loc'], (int)$r['Days'], (int)$r['Tot']]; if ($parkMap) $data['co']['park'] = $parkMap;
foreach ($orderRows as $r) $data['orders'][] = [(string)$r['Unit'], $r['Mth'], $num($r['Fsc']), $num($r['Lh']), (int)$r['N']];
foreach ($cRows as $r) $data['contract'][$r['Mth']] = [   // keyed by pickup day
   (int)$r['N'], $num($r['Lh']), $num($r['Fsc']), $num($r['Wt'])];
$breadcrumb = '<a href="' . BASE_URL . '/what-if/">What If</a> / Broker Chargeback Scenarios';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Broker Chargeback Scenarios</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<style>
  .table-wrap{padding:0 16px 28px;}
  h3.sec{cursor:pointer; user-select:none;} h3.sec:before{content:'\25BE'; display:inline-block; width:16px; color:var(--muted);} h3.sec.shut:before{content:'\25B8';}
  div.secbody.shut{display:none;}
  h3{font:700 13px 'Helvetica Neue',Arial,sans-serif; color:var(--navy); margin:22px 0 4px;}
  .sub{font:12px 'Helvetica Neue',Arial,sans-serif; color:var(--muted); margin:0 0 8px; max-width:none; line-height:1.45;}
  td.l, th.l{text-align:left;} td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;}
  .muted{color:var(--muted);}
  td.pos{color:#2c6e46;} td.neg{color:#8e2c27;}
  tr.cur td{background:#f3f6fb;} tr.tot td{border-top:2px solid var(--navy); font-weight:700; background:#f6f4ee;}
  /* one soft colour per plan so the scenarios read apart in every table */
  .pc0{--pc:#3f7bd0; --pb:#edf3fc;} .pc1{--pc:#3f9a5a; --pb:#eef7f0;} .pc2{--pc:#d49220; --pb:#fdf5e4;} .pc3{--pc:#9a52a0; --pb:#f7edf7;} .pc4{--pc:#2a9aa6; --pb:#e9f6f7;} .pc5{--pc:#cf5a52; --pb:#fceeed;}
  table th[class*="pc"]{border-top:3px solid var(--pc); background:var(--pb);}
  #sensTbl td[class*="pc"], #scTbl tr[class*="pc"] td, #adNeed td[class*="pc"], #coTbl td[class*="pc"], #mpTbl td[class*="pc"], #dtTbl td[class*="pc"]{background:var(--pb);}
  /* the same line between scenarios as the Broker trucks table has, in every table (plan 6's yard and cardlock columns stay together) */
  #adNeed td[class*="pc"], #coTbl td[class*="pc"], #sensTbl td[class*="pc"], #mpTbl td[class*="pc"]{border-left:1px solid var(--pc);}
  #adNeed td.pc5 + td.pc5, #coTbl td.pc5 + td.pc5, #sensTbl td.pc5 + td.pc5, #mpTbl td.pc5 + td.pc5{border-left:0;}
  #adNeed td.pc5 + td.pc5.cmb, #coTbl td.pc5 + td.pc5.cmb, #sensTbl td.pc5 + td.pc5.cmb, #mpTbl td.pc5 + td.pc5.cmb{border-left:1px dotted var(--pc);}
  #dtTbl td.pc0.f, #dtTbl td.pc1.f, #dtTbl td.pc2.f, #dtTbl td.pc3.f, #dtTbl td.pc4.f, #dtTbl td.pc5.f{border-left:1px solid var(--pc);}
  #scTbl tr.sc0 td:first-child{box-shadow:inset 4px 0 0 #3f7bd0;} #scTbl tr.sc1 td:first-child{box-shadow:inset 4px 0 0 #3f9a5a;} #scTbl tr.sc2 td:first-child{box-shadow:inset 4px 0 0 #d49220;} #scTbl tr.sc3 td:first-child{box-shadow:inset 4px 0 0 #9a52a0;} #scTbl tr.sc4 td:first-child{box-shadow:inset 4px 0 0 #2a9aa6;} #scTbl tr.sc5 td:first-child{box-shadow:inset 4px 0 0 #cf5a52;}
  /* the breakdown tables share one column grid: a wide first column, then equal-width number columns */
  #adNeed, #coTbl, #sensTbl, #mpTbl, #dtTbl, #coUnits{table-layout:fixed; border-collapse:separate; border-spacing:0;} #adNeed th, #adNeed td, #coTbl th, #coTbl td, #sensTbl th, #sensTbl td, #mpTbl th, #mpTbl td, #dtTbl th, #dtTbl td{box-sizing:border-box;}
  #adNeed th, #adNeed td, #coTbl th, #coTbl td, #sensTbl th, #sensTbl td, #mpTbl th, #mpTbl td, #dtTbl th, #dtTbl td, #coUnits th, #coUnits td{overflow:hidden; text-overflow:clip;}
  #adNeed th:first-child, #adNeed td:first-child, #coTbl th:first-child, #coTbl td:first-child, #sensTbl th:first-child, #sensTbl td:first-child, #mpTbl th:first-child, #mpTbl td:first-child, #dtTbl th:first-child, #dtTbl td:first-child, #coUnits th:first-child, #coUnits td:first-child{width:300px;}
  #coUnits th:nth-child(2), #coUnits td:nth-child(2){width:300px;}
  /* Broker trucks by unit: the unit details on the left are kept narrow so the plan columns fit on screen */
  #adNeed td, #coTbl td, #sensTbl td, #mpTbl td, #dtTbl td{font-size:11.5px;} #dtTbl td[class*="pc"], #dtTbl th[class*="pc"]{padding-left:4px; padding-right:4px;}
  #dtTbl td:nth-child(-n+6), #dtTbl thead tr:first-child th:nth-child(-n+6){padding-left:6px; padding-right:6px;}
  #dtTbl th.srt, #coUnits th.srt{cursor:pointer; user-select:none;} #dtTbl th.srt:hover, #coUnits th.srt:hover{text-decoration:underline;}
  #sensTbl tr.sx{cursor:pointer;} #sensTbl tr.sx:hover td{filter:brightness(.96);} #sensTbl tr.cur td{font-weight:700; box-shadow:inset 0 2px 0 #12233d, inset 0 -2px 0 #12233d;}
  tr.dgp{cursor:pointer;} tr.dgp td{font-weight:600;} tr.dch td{background:#f8f9fb;} tr.dch td.l{padding-left:28px;} .rcaret{display:inline-block; width:12px; color:#8a97ab; font-size:10px;}
  .pin{width:74px; background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px; padding:4px 6px; font:11.5px 'Helvetica Neue',Arial,sans-serif; text-align:right;}
  .ctl-note{font:10.5px 'Helvetica Neue',Arial,sans-serif; color:#9aa5bb;}
  details.sched{margin:6px 0 10px; font:12px 'Helvetica Neue',Arial,sans-serif;} details.sched summary{cursor:pointer; color:var(--navy); font-weight:600;}
  details.sched table{width:auto; margin-top:6px;}
  .warn{background:#fbf3e1; color:#7a5410; border:1px solid #ecd9a8; border-radius:6px; padding:8px 12px; font:12px 'Helvetica Neue',Arial,sans-serif; margin:10px 0; max-width:980px;}
  details.mdd{position:relative;} details.mdd summary{cursor:pointer; list-style:none; min-width:130px; background:#0e1a2e; color:#f2ede1; border:1px solid #33507a; border-radius:5px; padding:4px 22px 4px 8px; font:11.5px 'Helvetica Neue',Arial,sans-serif; white-space:nowrap; position:relative;}
  details.mdd summary::-webkit-details-marker{display:none;} details.mdd summary:after{content:'\25BE'; position:absolute; right:7px; top:4px;}
  .mddl{position:absolute; z-index:50; top:100%; left:0; margin-top:2px; min-width:100%; max-height:300px; overflow:auto; background:#fff; border:1px solid #cdd3dc; border-radius:6px; box-shadow:0 4px 14px rgba(0,0,0,.18); padding:4px 0;}
  .mddl label{display:flex; align-items:center; gap:7px; padding:4px 12px; color:#1b2430; font:12px 'Helvetica Neue',Arial,sans-serif; white-space:nowrap; cursor:pointer;} .mddl label:hover{background:#f0f4fa;}
  .chk{display:flex; align-items:center; gap:6px; color:#d8dee8; font:11.5px 'Helvetica Neue',Arial,sans-serif;}
</style>
</head>
<body data-page="fuel-broker-scenarios">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <script>
    (function () {
      var header = document.getElementById('reportHeader'), btn = document.getElementById('filtersToggle'), KEY = 'fuel-broker-scenarios-filters-collapsed';
      function setCollapsed(c) {
        header.classList.toggle('collapsed', c); btn.title = c ? 'Show filters' : 'Hide filters'; btn.setAttribute('aria-label', btn.title);
        try { localStorage.setItem(KEY, c ? '1' : '0'); } catch (e) { }
      }
      btn.addEventListener('click', function () { setCollapsed(!header.classList.contains('collapsed')); });
      try { if (localStorage.getItem(KEY) === '1') setCollapsed(true); } catch (e) { }
    })();
    </script>
    <form method="get" class="controls" id="f">
      <div class="control-group"><span class="control-group-label">Date range</span>
        <div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="<?= h($from) ?>"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="<?= h($to) ?>"></div></div></div>
      <div class="control-group"><span class="control-group-label">Contract customer (Bill To contains)</span>
        <div class="control-group-row"><input type="text" name="bill" class="text-input" value="<?= h($billText) ?>" placeholder="amrize, lafarge"></div></div>
      <div class="control-group"><span class="control-group-label">Contract orders</span>
        <div class="control-group-row"><select name="cb" class="unit-select"><option value="">All trucks</option><option value="1"<?= $brokerOnly ? ' selected' : '' ?>>Broker trucks only</option></select></div></div>
      <noscript><div class="control-group"><div class="control-group-row"><button type="submit" class="pick-btn">Load</button></div></div></noscript>
    </form>
    <div class="controls" id="params">
      <div class="control-group"><span class="control-group-label">Cost plus: markup &cent;/L</span><div class="control-group-row"><input type="number" class="pin" id="pMk" step="0.1" value="3.0"></div></div>
      <div class="control-group"><span class="control-group-label" title="Plan 4: the share of the fuel surcharge we keep. The rest is given back to the broker as a lower rate per litre.">Surcharge rebate: share we keep %</span><div class="control-group-row"><input type="number" class="pin" id="pSh" step="1" value="75"></div></div>
      <div class="control-group"><span class="control-group-label" title="Plan 6: one flat price for fuel bought in our yards and one for fuel bought at a cardlock">Flat $/L: yard</span><div class="control-group-row"><input type="number" class="pin" id="pFy" step="0.01" placeholder="e.g. 1.30"></div></div>
      <div class="control-group"><span class="control-group-label">Flat $/L: cardlock</span><div class="control-group-row"><input type="number" class="pin" id="pFc" step="0.01" placeholder="e.g. 1.55"></div></div>
      <div class="control-group"><span class="control-group-label" title="What if the fuel price moves by this much, held for the period? Our fuel cost moves with it; flat prices and today's Broker rates stay as set.">Fuel price change %</span><div class="control-group-row"><input type="number" class="pin" id="pX" step="5" value="0"></div></div>
      <div class="control-group"><span class="control-group-label">With a price change</span><div class="control-group-row"><label class="chk"><input type="checkbox" id="pXs" checked> surcharge moves with price</label> <label class="chk"><input type="checkbox" id="pXb" checked> Broker and flat rates move too</label></div></div>
      <div class="control-group"><span class="control-group-label">Flat charge $/L</span><div class="control-group-row"><input type="number" class="pin" id="pFl" step="0.01" placeholder="e.g. 1.45"></div></div>
      <div class="control-group" id="actBox" style="display:none"><span class="control-group-label" title="Active on the asset list (Maintenance > Vehicle Assets)">Unit Status</span><div class="control-group-row"><select id="fAct" class="unit-select"><option value="">Both</option><option value="1">Active</option><option value="0">Inactive</option></select></div></div>
      <div class="control-group" id="locBox" style="display:none"><span class="control-group-label" title="The terminal the truck works out of (Domicile on Vehicle Assets)">Location</span><div class="control-group-row"><details id="fLoc" class="mdd"><summary id="fLocS">All</summary><div id="fLocL" class="mddl"></div></details></div></div>
      <div class="control-group"><span class="control-group-label">Group by</span><div class="control-group-row"><div class="seg" id="gSeg"><button type="button" data-g="">No Grouping</button><button type="button" data-g="u" class="active">By Unit</button><button type="button" data-g="m">By Month</button><button type="button" data-g="l" id="gLocBtn" style="display:none">By Location</button></div></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <div class="body"><div class="table-wrap" id="out">
<?php foreach ($errors as $e): ?><div class="load-error"><?= h($e) ?></div><?php endforeach; ?>
<?php if (!$data['fuel'] && !$errors): ?><div class="empty-state">No fuel purchases by Broker-owned units in this date range.</div><?php endif; ?>
    <div class="controls" style="margin:0 0 8px;color:#1b2430" id="adShow"><span class="ctl-note" style="color:#5c6b82">Show plans in every table:</span>
      <label class="ctl-note" style="color:#5c6b82"><input type="checkbox" data-p="0" checked> 1. Today</label><label class="ctl-note" style="color:#5c6b82"><input type="checkbox" data-p="1" checked> 2. At our cost</label><label class="ctl-note" style="color:#5c6b82"><input type="checkbox" data-p="2" checked> 3. Cost plus</label><label class="ctl-note" style="color:#5c6b82"><input type="checkbox" data-p="3" checked> 4. Surcharge rebate</label><label class="ctl-note" style="color:#5c6b82"><input type="checkbox" data-p="4" checked> 5. Flat per litre</label><label class="ctl-note" style="color:#5c6b82"><input type="checkbox" data-p="5" checked> 6. Flat yard / cardlock</label></div>
    <h3>Scenarios compared</h3>
    <p class="sub">Every plan is applied to the same fuel and the same orders for the dates above. The first row is how brokers are charged today (the Broker Yard and Broker Cardlock rates on Fuel Pricing). <b>Our fuel cost</b> is what the fuel actually cost us. Net is what is charged, plus the surcharge we bill customers on those units' orders, less our fuel cost.</p>
    <table id="scTbl"><thead><tr><th class="l">Plan</th><th class="l">How the broker is charged</th><th class="n">Charged to brokers</th><th class="n" title="The Fuel Surcharge billed to customers on the orders these units delivered">Fuel surcharge we bill</th><th class="n">$ per litre</th><th class="n">Yard fuel cost</th><th class="n">Cardlock fuel cost</th><th class="n">Total fuel cost</th><th class="n">Charge less cost</th><th class="n">Net</th><th class="n">Brokers pay vs today</th></tr></thead><tbody></tbody></table>
    <h3>If the fuel price changes</h3>
    <p class="sub">The same fuel, orders and settings for the dates above, with the fuel price moved up or down and held there for the period. Each cell is what is left over for that plan (and as a percent of our fuel cost). Our fuel cost moves with the price; the surcharge moves by the contract formula below (untick &ldquo;surcharge moves with price&rdquo; above to hold it); today&rsquo;s Broker rates and the flat prices (plans 5 and 6) move by the same percent as the fuel price unless &ldquo;Broker and flat rates move too&rdquo; above is unticked. <b>Click a row</b> to see every table below at that price (it fills the Fuel price change box above); click the same row again to go back to the current price.</p>
    <table id="sensTbl"><thead></thead><tbody></tbody></table>
    <h3>By month and plan</h3>
    <p class="sub">What each plan would charge the broker each month. Plans 2 to 4 follow our fuel cost, so the rate moves from month to month.</p>
    <div class="seg" id="mpSeg" style="margin-bottom:8px"><button type="button" data-m="rate" class="active">Rate per litre</button><button type="button" data-m="amt">Amount charged</button><button type="button" data-m="pct">Admin fee %</button></div>
    <table id="mpTbl"><thead></thead><tbody></tbody></table>
    <h3>Admin fee: what is left over</h3>
    <p class="sub" id="adSub"></p>
    <table id="adNeed"><thead></thead><tbody></tbody></table>
    <h3>Broker trucks by unit <span id="gLbl"></span></h3>
    <div class="seg" style="margin-bottom:8px"><button type="button" id="dtAll">Expand all</button><button type="button" id="dtNone">Collapse all</button><button type="button" id="dtTot">Show totals only</button></div>
    <p class="sub">What each plan would charge for each month or unit. Orders are matched to a unit by Delivery Tractor and placed in the month of their pickup date (the date the fuel surcharge rate is set by); fuel by purchase date.</p>
    <table id="dtTbl"><thead></thead><tbody></tbody></table>
    <h3>Company trucks: how much of it the admin fee pays</h3>
    <p class="sub" id="coSub"></p>
    <table id="coTbl"><thead></thead><tbody></tbody></table>
    <h4 style="margin:14px 0 4px">Company trucks by unit</h4>
    <div class="seg" style="margin-bottom:8px"><button type="button" id="coTgl">Show totals only</button></div>
    <table id="coUnits"><thead></thead><tbody></tbody></table>

    <h3>Customer contract fuel surcharge (Amrize / Lafarge)</h3>
    <p class="sub" id="ctNone" style="display:none"><b>No contract customer is typed above.</b> The surcharge in every table is what was billed on each order, and a fuel price change does not move it. Type a customer (Bill To) above to compare the contract formula with what was billed.</p>
    <p class="sub">The contract adjusts the freight rate for the fuel price: a fuel portion of the rate (25%) moves with the price per litre against a base price of $0.90, so the surcharge percent is <b>fuel portion &times; (price &minus; base) &divide; base</b>, and it continues by the same method above and below the table. The rate follows the <b>pickup date</b> of each order, so every pickup day is priced at that day&rsquo;s fuel price and the days are added up by month. This checks that formula against the surcharge actually billed on the customer's orders. Change the settings if the contract changes.</p>
    <div class="controls" style="margin:6px 0 10px;color:#1b2430">
      <label class="ctl-note" style="color:#5c6b82">Base price $/L <input type="number" class="pin" id="cBase" step="0.01" value="0.90" style="background:#fff;color:#1b2430;border-color:#cdd3dc"></label>
      <label class="ctl-note" style="color:#5c6b82">Fuel portion % <input type="number" class="pin" id="cPor" step="1" value="25" style="background:#fff;color:#1b2430;border-color:#cdd3dc"></label>
      <label class="ctl-note" style="color:#5c6b82">Fuel price used
        <select id="cBasis" class="unit-select" style="background:#fff;color:#1b2430;border-color:#cdd3dc"><option value="FCA">FCA (average of last month&rsquo;s weeks)</option><option value="FCA Weekly">FCA weekly price</option><option value="Belleville Yard">Belleville yard price</option><option value="Branford Yard">Brantford yard price</option><option value="Broker Cardlock">Broker cardlock price</option><option value="typed">Typed price</option></select></label>
      <label class="ctl-note" style="color:#5c6b82">Typed price $/L <input type="number" class="pin" id="cTyped" step="0.01" placeholder="1.50" style="background:#fff;color:#1b2430;border-color:#cdd3dc"></label>
    </div>
<?php if ($billTerms && !$cNames && !$errors): ?><div class="warn">No orders found with a Bill To containing <?= h(implode(' or ', $billTerms)) ?> in these dates. Change the contract customer above (words separated by commas).</div>
<?php elseif ($cNames): ?><p class="sub">Orders counted are billed to: <?= h(implode('; ', array_map(function ($n) { return $n['Name'] . ' (' . (int)$n['N'] . ')'; }, $cNames))) ?>.</p><?php endif; ?>
    <table id="ctTbl"><thead><tr><th class="l">Month</th><th class="n">Orders</th><th class="n">Line haul</th><th class="n">Fuel price $/L</th><th class="n">Contract surcharge %</th><th class="n">Billed % of line haul</th><th class="n" title="Billed % minus contract %, in percentage points">Difference (points)</th><th class="n">Contract surcharge $</th><th class="n">Surcharge billed</th><th class="n">Billed less contract $</th></tr></thead><tbody></tbody></table>
    <details class="sched"><summary>Contract schedule (price per litre and its surcharge)</summary><table id="schTbl"><thead><tr><th class="n">Price $/L</th><th class="n">Price change %</th><th class="n">Surcharge %</th></tr></thead><tbody></tbody></table>
      <p class="sub">The same table as in the contract (Exhibit, fuel surcharge calculation method), worked out from the base price and fuel portion above. Prices below the base give a negative surcharge.</p></details>
    <p class="sub">Currency is not converted: amounts are added as they appear on the orders. Prices are those entered on Fuel Pricing; a month uses the average of the price in force each day.</p>
  </div></div>
</div>
<script>
(function () {
  "use strict";
  var D = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?>;
  var $ = function (i) { return document.getElementById(i); }, GRP = ['u'], DN = {u: 'Unit', m: 'Month', l: 'Location'};
  function money2(v) { if (v === null || !isFinite(v)) return ''; return (v < 0 ? '-' : '') + '$' + Math.abs(v).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }   // with cents: rates only
  function money(v) { return money0(v); }   // amounts are shown in whole dollars
  function money0(v) { if (v === null || !isFinite(v)) return ''; return (v < 0 ? '-' : '') + '$' + Math.abs(v).toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits: 0}); }   // whole dollars, for totals
  function rate(v) { return isFinite(v) ? '$' + v.toFixed(5) : ''; }
  function lit(v) { return Math.round(v).toLocaleString('en-US'); }
  function pct(v) { return isFinite(v) ? (v * 100).toFixed(2) + '%' : ''; }
  function pts(v) { return isFinite(v) ? (v > 0 ? '+' : '') + (v * 100).toFixed(2) : ''; }
  function cls(v) { return v > 0.005 ? 'pos' : (v < -0.005 ? 'neg' : ''); }
  function monthName(m) { var p = m.split('-'); return ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][parseInt(p[1], 10) - 1] + ' ' + p[0]; }
  function pv(id, d) { var v = parseFloat($(id).value); return isFinite(v) ? v : d; }

  // Merge fuel and orders into one row per unit and month.
  var map = {};
  function slot(u, m) { var k = u + '|' + m; return map[k] || (map[k] = {u: u, m: m, yl: 0, cl: 0, broker: 0, cost: 0, yc: 0, cc: 0, fsc: 0, lh: 0, n: 0}); }
  D.fuel.forEach(function (r) { var s = slot(r[0], r[1]); s.yl += r[2]; s.cl += r[3]; s.broker += r[4]; s.cost += r[5]; s.yc += r[6]; s.cc += r[7]; });
  D.orders.forEach(function (r) { var s = slot(r[0], r[1]); s.fsc += r[2]; s.lh += r[3]; s.n += r[4]; });
  var ALLROWS = Object.keys(map).map(function (k) { return map[k]; }), ROWS = ALLROWS;
  // Location filter: the terminal each Broker unit works out of
  function isActive(u) { return !D.act || D.act[u] === undefined || D.act[u] === 1; }
  if (D.act && Object.keys(D.act).length && ALLROWS.some(function (r) { return !isActive(r.u); })) $('actBox').style.display = '';
  // Fuel price scenario: what the same fuel, orders and plans look like if the price moves by x (0.2 = +20%).
  //  - our fuel cost (yard and cardlock) moves with the price
  //  - the surcharge billed to customers moves by the contract formula: line haul x fuel portion x (change in price) / base price (box below; price from the chosen basis)
  //  - today's Broker rates move only when ticked; flat prices never move
  var BASE = [];
  function monthPrice(m) {
    var basis = $('cBasis').value, pr = basis === 'typed' ? parseFloat($('cTyped').value) : (D.prices[basis] || {})[m];
    if (!isFinite(pr)) { var all = Object.keys(D.prices[basis] || {}).map(function (k) { return D.prices[basis][k]; }); pr = all.length ? all.reduce(function (a, b) { return a + b; }, 0) / all.length : NaN; }
    return pr;
  }
  function curFF() { return $('pXb').checked ? 1 + pv('pX', 0) / 100 : 1; }   // how far the flat prices typed above have moved
  // With no contract customer typed there is no contract formula to apply: the surcharge used is what was billed on each order, and it is not moved by a price change
  function hasContract() { var f = $('f'); return !!(f && f.elements.bill && f.elements.bill.value.trim() !== ''); }
  function adjust(rows, x) {
    if (!x) return rows;
    var base = pv('cBase', 0.9), por = pv('cPor', 25) / 100, fol = $('pXb').checked, sur = $('pXs').checked && hasContract();
    return rows.map(function (r) {
      var o = {}, k; for (k in r) o[k] = r[k];
      o.cost = r.cost * (1 + x); o.yc = r.yc * (1 + x); o.cc = r.cc * (1 + x);
      if (fol) { o.broker = r.broker * (1 + x); o.ff = 1 + x; }   // ff: the factor flat prices move by
      if (sur) { var pr = monthPrice(r.m); if (isFinite(pr) && base > 0) o.fsc = r.fsc + r.lh * por * x * pr / base; }
      return o;
    });
  }
  // Location filter: any number of locations can be ticked; none ticked means all
  var LSEL = [];
  function locFilter() { return LSEL; }
  function locPass(r, lf) { return !lf.length || lf.indexOf(locOf(r.u) || '(none)') >= 0; }
  function locSummary() { $('fLocS').textContent = !LSEL.length ? 'All' : (LSEL.length <= 2 ? LSEL.join(', ') : LSEL.length + ' locations'); }
  // The parked-at-end-of-shift location text from GPS, as the terminal it belongs to
  function termOf(t) {
    var m = [[/belleville/i, 'Belleville'], [/brantford|branford/i, 'Brantford'], [/prescott/i, 'Prescott'], [/york mills/i, 'Toronto'], [/cooney transit|napanee/i, 'Napanee'], [/kingston/i, 'Kingston'], [/amrize kanata|kanata|moodie|thermo king|alfred|station road/i, 'Ottawa'], [/montreal/i, 'Montreal'], [/toronto|york mills/i, 'Toronto']];
    for (var k = 0; k < m.length; k++) if (m[k][0].test(t || '')) return m[k][1];
    var y = /^(.+?)\s+yard\s*\(yard\)/i.exec(t || ''); if (y) return y[1];   // any other "<City> Yard (Yard)" is that city
    return t || '';
  }
  // Company trucks are placed by where they are parked at the end of their shift (the terminal it belongs to); anything else, or no GPS, uses the asset list's Domicile
  var COSET = null;
  function isCo(u) { if (!COSET) { COSET = {}; ((D.co && D.co.fuel) || []).concat((D.co && D.co.orders) || []).forEach(function (r) { COSET[r[0]] = 1; }); } return !!COSET[u]; }
  // a Company truck with no parked location (no GPS) is put at Belleville
  function locOf(u) { var p = D.co && D.co.park && D.co.park[u]; return (p ? termOf(p[0]) : '') || (D.dom && D.dom[u]) || (isCo(u) ? 'Belleville' : ''); }
  (function () {
    var seen = {}; ALLROWS.forEach(function (r) { seen[locOf(r.u) || '(none)'] = 1; });
    ((D.co && D.co.fuel) || []).concat((D.co && D.co.orders) || []).forEach(function (r) { seen[locOf(r[0]) || '(none)'] = 1; });
    var ks = Object.keys(seen).sort();
    if (!D.dom || !Object.keys(D.dom).length || ks.length < 2 && ks[0] === '(none)') return;
    $('fLocL').innerHTML = ks.map(function (k) { var e = k.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;'); return '<label><input type="checkbox" value="' + e + '"> ' + e + '</label>'; }).join('');
    $('locBox').style.display = ''; $('gLocBtn').style.display = '';
  })();

  // a plan's charge for some rows, and what is left over: the charge plus the surcharge we bill, less our fuel cost
  function pair(rr, p, i, whole) {
    var mo = whole ? money0 : money;
    if (i === 5) {   // plan 6: yard charge, cardlock charge, then left over
      var fy = parseFloat($('pFy').value), fc = parseFloat($('pFc').value);
      if (!isFinite(fy) || !isFinite(fc)) return '<td class="n pc5 f">&ndash;</td><td class="n pc5">&ndash;</td><td class="n pc5">&ndash;</td>';
      var yv = sum(rr, function (r) { return r.yl * fy * (r.ff || 1); }), kv = sum(rr, function (r) { return r.cl * fc * (r.ff || 1); }), c6 = sum(rr, function (r) { return r.cost; }), d6 = yv + kv + sum(rr, function (r) { return r.fsc; }) - c6;
      return '<td class="n pc5 f">' + mo(yv) + '</td><td class="n pc5">' + mo(kv) + '</td><td class="n pc5 ' + cls(d6) + '"><b>' + mo(d6) + '</b>' + (c6 > 0 ? ' <span class="muted">(' + (d6 / c6 * 100).toFixed(1) + '%)</span>' : '') + '</td>';
    }
    var v = sum(rr, p.f); if (v === null) return '<td class="n pc' + i + ' f">&ndash;</td><td class="n pc' + i + '">&ndash;</td>';
    var c = sum(rr, function (r) { return r.cost; }), d = v + sum(rr, function (r) { return r.fsc; }) - c;
    return '<td class="n pc' + i + ' f">' + mo(v) + '</td><td class="n pc' + i + ' ' + cls(d) + '"><b>' + mo(d) + '</b>' + (c > 0 ? ' <span class="muted">(' + (d / c * 100).toFixed(1) + '%)</span>' : '') + '</td>';
  }
  // Sorting the Detail table: click a heading. Rows are sorted within their group, and so are the months (or units) opened under them.
  var DSORT = {k: 'label', dir: 1}, DP = [], DTOT = false;
  function dval(rr, k, label) {
    if (k === 'label') return label;
    if (k === 'loc') { var ls = rr.map(function (r) { return locOf(r.u); }).filter(function (v, i, a) { return a.indexOf(v) === i; }); return ls.length === 1 ? ls[0] : ''; }
    var m = /^p(\d+)([cdyk])$/.exec(k);
    if (m && (m[2] === 'y' || m[2] === 'k')) { var fy = parseFloat($('pFy').value), fc = parseFloat($('pFc').value); return isFinite(fy) && isFinite(fc) ? sum(rr, function (r) { return (m[2] === 'y' ? r.yl * fy : r.cl * fc) * (r.ff || 1); }) : null; }
    if (m) { var v = sum(rr, DP[+m[1]].f); if (v === null) return null; return m[2] === 'c' ? v : v + sum(rr, function (r) { return r.fsc; }) - sum(rr, function (r) { return r.cost; }); }
    return sum(rr, function (r) { return k === 'litres' ? r.yl + r.cl : (k === 'yc' ? r.yc : (k === 'cc' ? r.cc : r.fsc)); });
  }
  function sortKeys(map, numLabel) {
    var ks = Object.keys(map), d = DSORT.dir;
    return ks.sort(function (a, b) {
      var x = dval(map[a], DSORT.k, a), y = dval(map[b], DSORT.k, b), r;
      if (x === null || y === null) r = x === y ? 0 : (x === null ? 1 : -1) * d;   // plans with no price typed go last
      else if (typeof x === 'string') r = x.localeCompare(y, undefined, {numeric: numLabel}) * d;
      else r = (x - y) * d;
      return r || a.localeCompare(b, undefined, {numeric: numLabel});
    });
  }
  // The Show boxes pick which plans appear in every table
  function shown(i) { var c = document.querySelector('#adShow input[data-p="' + i + '"]'); return !c || c.checked; }
  var DOPEN = {};   // detail groups opened to show their months (or units)
  function plans() {
    var mk = pv('pMk', 0) / 100, sh = 1 - pv('pSh', 75) / 100, fl = parseFloat($('pFl').value), hasFlat = isFinite(fl), fy = parseFloat($('pFy').value), fc = parseFloat($('pFc').value), hasF2 = isFinite(fy) && isFinite(fc);
    return [
      {k: 'cur', n: '1. Today: Broker rates', d: 'Broker Yard and Broker Cardlock rates from Fuel Pricing', f: function (r) { return r.broker; }},
      {k: 'cost', n: '2. At our cost', d: 'What the fuel cost us: yard rate at the yard, price paid at the cardlock', f: function (r) { return r.cost; }},
      {k: 'plus', n: '3. Cost plus', d: 'Our cost plus ' + (mk * 100).toFixed(1) + ' cents per litre', f: function (r) { return r.cost + (r.yl + r.cl) * mk; }},
      {k: 'fsc', n: '4. Surcharge rebate', d: 'Our cost plus ' + (mk * 100).toFixed(1) + ' cents per litre, less a rebate of ' + (sh * 100).toFixed(0) + '% of the fuel surcharge billed on the unit’s orders', f: function (r) { return r.cost + (r.yl + r.cl) * mk - r.fsc * sh; }},
      {k: 'flat', n: '5. Flat per litre', d: hasFlat ? money2(fl * curFF()) + ' per litre of fuel bought' : 'Type a flat $/L above to see this plan', f: function (r) { return hasFlat ? (r.yl + r.cl) * fl * (r.ff || 1) : null; }},
      {k: 'flat2', n: '6. Flat yard / cardlock', d: hasF2 ? 'Yard fuel at ' + money2(fy * curFF()) + ' per litre, cardlock fuel at ' + money2(fc * curFF()) + ' per litre' : 'Type a flat yard $/L and a flat cardlock $/L above to see this plan', f: function (r) { return hasF2 ? (r.yl * fy + r.cl * fc) * (r.ff || 1) : null; }}
    ];
  }
  function sum(rows, f) { var t = 0, any = false; rows.forEach(function (r) { var v = f(r); if (v !== null) { t += v; any = true; } }); return any ? t : null; }

  // Admin fee: what is left once our fuel cost is covered by the broker charge plus the fuel surcharge we bill the customer (every plan gets the surcharge).
  // It is shown as a percent of our fuel cost.
  var mpMode = 'rate';
  // Company-owned trucks: their fuel cost, set against the admin fee (left over) each plan makes on the Broker trucks
  var COROWS = (function () {
    var m = {};
    function sl(u, mo) { var k = u + '|' + mo; return m[k] || (m[k] = {u: u, m: mo, yl: 0, cl: 0, broker: 0, cost: 0, yc: 0, cc: 0, fsc: 0, lh: 0, n: 0}); }
    ((D.co && D.co.fuel) || []).forEach(function (r) { var o = sl(r[0], r[1]); o.yl += r[2]; o.cl += r[3]; o.yc += r[4]; o.cc += r[5]; o.cost += r[4] + r[5]; });
    ((D.co && D.co.orders) || []).forEach(function (r) { var o = sl(r[0], r[1]); o.fsc += r[2]; o.lh += r[3]; o.n += r[4]; });
    return Object.keys(m).map(function (k) { return m[k]; });
  })();
  var CSORT = {k: 'u', dir: 1}, COCOL = false;
  function parkOf(u) { var p = D.co && D.co.park && D.co.park[u]; return p ? [p[0], p[1], p[2]] : ['', 0, 0]; }
  function coSection(P, tl, tc, tf) {
    var lf = locFilter(), af = $('fAct').value;
    var cb = COROWS.filter(function (r) { return locPass(r, lf) && (af === '' || (isActive(r.u) ? '1' : '0') === af); });
    var R = adjust(cb, pv('pX', 0) / 100), idx = P.map(function (p, i) { return i; }).filter(shown);
    var cl = sum(R, function (r) { return r.yl + r.cl; }) || 0, cy = sum(R, function (r) { return r.yc; }) || 0, ck = sum(R, function (r) { return r.cc; }) || 0, cf = sum(R, function (r) { return r.fsc; }) || 0, cc = cy + ck, net = cc - cf;
    function pc(v, c) { return c > 0 ? (v / c * 100).toFixed(1) + '%' : '&ndash;'; }
    $('coSub').innerHTML = 'Trucks marked <b>Company</b> on the asset list. Their fuel costs <b>' + money(cc) + '</b> (yard ' + money(cy) + ', cardlock ' + money(ck) + '); the customers pay <b>' + money(cf) + '</b> in fuel surcharge on the orders they delivered, leaving <b>' + money(net) + '</b> of fuel cost to cover. Each plan\'s left over (the admin fee on the Broker trucks) is set against that. Follows the Location, Unit Status and fuel price settings above.';
    $('coTbl').tHead.innerHTML = '<tr><th class="l">&nbsp;</th>' + idx.map(function (i) { return i === 5 ? '<th class="n pc5">6. Flat: yard</th><th class="n pc5">6. Flat: cardlock</th><th class="n pc5 cmb">6. Flat: combined</th>' : '<th class="n pc' + i + '">' + P[i].n + '</th>'; }).join('') + '</tr>';
    function lo(i) { var v = sum(ROWS, P[i].f); return v === null ? null : v + tf - tc; }
    // plan 6 is shown as its yard and cardlock parts: the admin fee earned on that kind of fuel against the company fuel of that kind (surcharge shared by litres)
    var cyl = sum(R, function (r) { return r.yl; }) || 0, ccl = sum(R, function (r) { return r.cl; }) || 0;
    function part(k) {
      var l = left6(ROWS, k), y = k === 'y', cost = y ? cy : ck, sur = cyl + ccl > 0 ? cf * (y ? cyl : ccl) / (cyl + ccl) : 0;
      return {fee: l ? l.v : null, cost: cost, sur: sur, net: cost - sur};
    }
    function row(lbl, f, cl0, split) {
      return '<tr' + (cl0 ? ' class="' + cl0 + '"' : '') + '><td class="l">' + lbl + '</td>' + idx.map(function (i) {
        if (i === 5 && split) return '<td class="n pc5">' + split(part('y')) + '</td><td class="n pc5">' + split(part('c')) + '</td><td class="n pc5 cmb">' + f(i) + '</td>';
        if (i === 5) return '<td class="n pc5" colspan="2"></td><td class="n pc5 cmb">' + f(i) + '</td>';
        return '<td class="n pc' + i + '">' + f(i) + '</td>';
      }).join('') + '</tr>';
    }
    $('coTbl').tBodies[0].innerHTML = [
      row('Admin fee (left over on Broker trucks)', function (i) { var v = lo(i); return v === null ? '&ndash;' : '<span class="' + cls(v) + '">' + money(v) + '</span>'; }, '', function (o) { return o.fee === null ? '&ndash;' : '<span class="' + cls(o.fee) + '">' + money(o.fee) + '</span>'; }),
      row('Company truck fuel cost', function () { return money(cc); }, '', function (o) { return money(o.cost); }),
      row('&minus; Fuel surcharge billed on their orders', function () { return money(cf); }, '', function (o) { return money(o.sur); }),
      row('= Company fuel cost still to cover', function () { return money(net); }, 'tot', function (o) { return money(o.net); }),
      row('Admin fee pays, % of company fuel cost', function (i) { var v = lo(i); return v === null ? '&ndash;' : '<b>' + pc(v, cc) + '</b>'; }, '', function (o) { return o.fee === null ? '&ndash;' : '<b>' + pc(o.fee, o.cost) + '</b>'; }),
      row('Admin fee pays, % of cost still to cover', function (i) { var v = lo(i); return v === null ? '&ndash;' : '<b>' + pc(v, net) + '</b>'; }, '', function (o) { return o.fee === null ? '&ndash;' : '<b>' + pc(o.fee, o.net) + '</b>'; }),
      row('= Admin fee remaining in the pot after company costs', function (i) { var v = lo(i); if (v === null) return '&ndash;'; var u = v - net; return '<span class="' + cls(u) + '">' + money(u) + '</span>'; }, 'tot', function (o) { if (o.fee === null) return '&ndash;'; var u = o.fee - o.net; return '<span class="' + cls(u) + '">' + money(u) + '</span>'; })
    ].join('');
    var byU = {}; R.forEach(function (r) { (byU[r.u] = byU[r.u] || []).push(r); });
    var COLS = [['u', 'Unit', 'l'], ['park', 'Location (where parked at end of shift)', 'l'], ['lit', 'Litres', 'n'], ['y', 'Yard fuel cost', 'n'], ['k', 'Cardlock fuel cost', 'n'], ['c', 'Fuel cost', 'n'], ['f', 'Surcharge billed', 'n'], ['net', 'Still to cover', 'n']];
    $('coUnits').tHead.innerHTML = '<tr>' + COLS.map(function (c) { var on = CSORT.k === c[0]; return '<th class="' + c[2] + ' srt' + (on ? ' sorted' : '') + '" data-s="' + c[0] + '">' + c[1] + (on ? (CSORT.dir > 0 ? ' &#9650;' : ' &#9660;') : '') + '</th>'; }).join('') + '</tr>';
    function cv(u, k) {
      var rr = byU[u]; if (k === 'u') return u; if (k === 'park') return locOf(u);
      var y = sum(rr, function (r) { return r.yc; }) || 0, kk = sum(rr, function (r) { return r.cc; }) || 0, f = sum(rr, function (r) { return r.fsc; }) || 0;
      return k === 'lit' ? (sum(rr, function (r) { return r.yl + r.cl; }) || 0) : k === 'y' ? y : k === 'k' ? kk : k === 'c' ? y + kk : k === 'f' ? f : y + kk - f;
    }
    var us = Object.keys(byU).sort(function (a, b) {
      var x = cv(a, CSORT.k), y = cv(b, CSORT.k), r = typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, {numeric: true});
      return (r || a.localeCompare(b, undefined, {numeric: true})) * CSORT.dir;
    });
    $('coTgl').textContent = COCOL ? 'Show trucks' : 'Show totals only';
    $('coUnits').tBodies[0].innerHTML = (COCOL ? [] : us).map(function (u) {
      var rr = byU[u], y = sum(rr, function (r) { return r.yc; }) || 0, k = sum(rr, function (r) { return r.cc; }) || 0, f = sum(rr, function (r) { return r.fsc; }) || 0;
      return '<tr><td class="l">' + u + '</td><td class="l">' + (function () { var p = parkOf(u); var nm = locOf(u).replace(/&/g, '&amp;').replace(/</g, '&lt;'); return p[0] ? '<span title="' + p[0].replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;') + '">' + nm + '</span> <span class="muted">(' + p[1] + ' of ' + p[2] + ' days)</span>' : nm; })() + '</td><td class="n">' + lit(sum(rr, function (r) { return r.yl + r.cl; }) || 0) + '</td><td class="n">' + money(y) + '</td><td class="n">' + money(k) + '</td><td class="n">' + money(y + k) + '</td><td class="n">' + money(f) + '</td><td class="n">' + money(y + k - f) + '</td></tr>';
    }).join('') + (us.length ? '<tr class="tot"><td class="l">Total</td><td></td><td class="n">' + lit(cl) + '</td><td class="n">' + money(cy) + '</td><td class="n">' + money(ck) + '</td><td class="n">' + money(cc) + '</td><td class="n">' + money(cf) + '</td><td class="n">' + money(net) + '</td></tr>' : '<tr><td class="l" colspan="8"><span class="muted">No Company-owned truck fuel found for these dates and filters.</span></td></tr>');
  }
  // Plan 6 left over split into its yard and cardlock parts: what each part is charged, less its own fuel cost, plus the surcharge shared by litres
  function left6(rr, k) {
    var fy = parseFloat($('pFy').value), fc = parseFloat($('pFc').value); if (!isFinite(fy) || !isFinite(fc)) return null;
    var yl = sum(rr, function (r) { return r.yl; }) || 0, cl = sum(rr, function (r) { return r.cl; }) || 0, f = sum(rr, function (r) { return r.fsc; }) || 0, y = k === 'y';
    var charge = sum(rr, function (r) { return (y ? r.yl * fy : r.cl * fc) * (r.ff || 1); }) || 0, cost = sum(rr, function (r) { return y ? r.yc : r.cc; }) || 0;
    return {v: charge - cost + (yl + cl > 0 ? f * (y ? yl : cl) / (yl + cl) : 0), cost: cost};
  }
  function leftTxt(o, withPct) { return o ? '<span class="' + cls(o.v) + '">' + money0(o.v) + (withPct && o.cost > 0 ? ' <span class="muted">(' + (o.v / o.cost * 100).toFixed(1) + '%)</span>' : '') + '</span>' : '&ndash;'; }
  function admin(P, tl, tc, tf, cur, tyc, tcc) {
    function pc(v, c) { return c > 0 ? (v / c * 100).toFixed(1) + '%' : ''; }
    $('adSub').innerHTML = 'We are paid the fuel surcharge by the customer in every plan (<b>' + money(tf) + '</b> on these orders). What the brokers are charged plus that surcharge, less our fuel cost (<b>' + money(tc) + '</b>), is what is left over. Shown as a percent of our fuel cost, that is the admin fee each plan would make. Change the markup, share or flat price above to try other settings.';
    var flt = parseFloat($('pFl').value), none = '<span class="muted">none</span>';
    var T = [rate(tl ? cur / tl : NaN) + '/L: Broker rates on Fuel Pricing', 'Charges our cost', pv('pMk', 0).toFixed(1) + ' &cent;/L markup', 'Cost + ' + pv('pMk', 0).toFixed(1) + ' &cent;/L, less ' + (100 - pv('pSh', 75)).toFixed(0) + '% of the surcharge given back', isFinite(flt) ? rate(flt * curFF()) + ' per litre' : none, isFinite(parseFloat($('pFy').value)) && isFinite(parseFloat($('pFc').value)) ? 'Yard ' + rate(parseFloat($('pFy').value) * curFF()) + ', cardlock ' + rate(parseFloat($('pFc').value) * curFF()) + ' per litre' : none];
    var idx = P.map(function (p, i) { return i; }).filter(shown);
    // plan 6 has two prices, so its column is split in two (yard, cardlock) where the numbers differ
    var fyv = parseFloat($('pFy').value), fcv = parseFloat($('pFc').value), has6 = isFinite(fyv) && isFinite(fcv), ffc = curFF(), tyl = sum(ROWS, function (r) { return r.yl; }) || 0, tcl = sum(ROWS, function (r) { return r.cl; }) || 0;
    $('adNeed').tHead.innerHTML = '<tr><th class="l">&nbsp;</th>' + idx.map(function (i) { return i === 5 ? '<th class="n pc5">6. Flat: yard</th><th class="n pc5">6. Flat: cardlock</th><th class="n pc5 cmb">6. Flat: combined</th>' : '<th class="n pc' + i + '">' + P[i].n + '</th>'; }).join('') + '</tr>';
    // row(label, value for a plan, class, split): split is a function(part) giving plan 6's yard ('y') and cardlock ('c') values; without it plan 6 uses one cell across both
    function row(lbl, f, cl, split) {
      return '<tr' + (cl ? ' class="' + cl + '"' : '') + '><td class="l">' + lbl + '</td>' + idx.map(function (i) {
        if (i === 5 && split) return '<td class="n pc5" style="white-space:normal">' + split('y') + '</td><td class="n pc5" style="white-space:normal">' + split('c') + '</td><td class="n pc5 cmb" style="white-space:normal">' + f(i) + '</td>';
        if (i === 5) return '<td class="n pc5" colspan="2"></td><td class="n pc5 cmb" style="white-space:normal">' + f(i) + '</td>';
        return '<td class="n pc' + i + '" style="white-space:normal">' + f(i) + '</td>';
      }).join('') + '</tr>';
    }
    function ch(i) { return sum(ROWS, P[i].f); }
    var rows = [
      row('Setting', function (i) { return T[i]; }, '', function (k) { var v = (k === 'y' ? fyv : fcv) * ffc; return isFinite(v) ? rate(v) + ' per litre' : none; }),
      row('Litres', function () { return lit(tl); }, '', function (k) { return lit(k === 'y' ? tyl : tcl); }),
      row('Charged to brokers', function (i) { var v = ch(i); return v === null ? '&ndash;' : money(v); }, '', function (k) { return has6 ? money((k === 'y' ? tyl * fyv : tcl * fcv) * ffc) : '&ndash;'; }),
      row('Rate charged per litre', function (i) { var v = ch(i); return v === null || !tl ? '&ndash;' : '<b>' + rate(v / tl) + '</b>'; }, '', function (k) { var v = (k === 'y' ? fyv : fcv) * ffc; return isFinite(v) ? '<b>' + rate(v) + '</b>' : '&ndash;'; }),
      row('+ Fuel surcharge we bill the customers', function () { return money(tf); }),
      row('&minus; Yard fuel cost', function () { return money(tyc); }, '', function (k) { return k === 'y' ? money(tyc) : ''; }),
      row('&minus; Cardlock fuel cost', function () { return money(tcc); }, '', function (k) { return k === 'c' ? money(tcc) : ''; }),
      row('= Left over (admin fee)', function (i) { var v = ch(i); return v === null ? '&ndash;' : '<span class="' + cls(v + tf - tc) + '">' + money(v + tf - tc) + (tc > 0 ? ' (' + ((v + tf - tc) / tc * 100).toFixed(1) + '%)' : '') + '</span>'; }, 'cur', function (k) { return leftTxt(left6(ROWS, k), true); }),
      row('Admin fee, % of our fuel cost', function (i) { var v = ch(i); return v === null ? '&ndash;' : '<span class="' + cls(v + tf - tc) + '"><b>' + pc(v + tf - tc, tc) + '</b></span>'; }, 'tot', function (k) { var o = left6(ROWS, k); return o ? '<span class="' + cls(o.v) + '"><b>' + pc(o.v, o.cost) + '</b></span>' : '&ndash;'; })
    ];
    $('adNeed').tBodies[0].innerHTML = rows.join('');
    // price sensitivity grid
    var xs = [-40, -30, -20, -10, 0, 10, 20, 30, 40, 50, 75, 100], xcur = pv('pX', 0);
    $('sensTbl').tHead.innerHTML = '<tr><th class="l">Fuel price</th>' + idx.map(function (i) { return i === 5 ? '<th class="n pc5">6. Flat: yard</th><th class="n pc5">6. Flat: cardlock</th><th class="n pc5 cmb">6. Flat: combined</th>' : '<th class="n pc' + i + '">' + P[i].n + '</th>'; }).join('') + '</tr>';
    $('sensTbl').tBodies[0].innerHTML = xs.map(function (xv) {
      var R = adjust(BASE, xv / 100), c = sum(R, function (r) { return r.cost; }) || 0, f = sum(R, function (r) { return r.fsc; }) || 0;
      return '<tr data-x="' + xv + '" class="sx' + (xv === xcur ? ' cur' : '') + '"><td class="l"><b>' + (xv > 0 ? '+' : '') + xv + '%</b>' + (xv === 0 ? ' (as now)' : '') + '</td>' + idx.map(function (i) {
        if (i === 5) { var ly = left6(R, 'y'), lk = left6(R, 'c'); var v5 = sum(R, P[5].f), d5 = v5 === null ? null : v5 + f - c; return '<td class="n pc5">' + leftTxt(ly, true) + '</td><td class="n pc5">' + leftTxt(lk, true) + '</td><td class="n pc5 cmb">' + (d5 === null ? '&ndash;' : leftTxt({v: d5, cost: c}, true)) + '</td>'; }
        var v = sum(R, P[i].f); if (v === null) return '<td class="n pc' + i + '">&ndash;</td>';
        var d = v + f - c; return '<td class="n pc' + i + ' ' + cls(d) + '">' + money0(d) + (c > 0 ? ' <span class="muted">(' + (d / c * 100).toFixed(1) + '%)</span>' : '') + '</td>';
      }).join('') + '</tr>';
    }).join('');
    // by month and plan
    var byM = {}; ROWS.forEach(function (r) { (byM[r.m] = byM[r.m] || []).push(r); });
    function cell(rs, i) {
      var v = sum(rs, P[i].f), l = sum(rs, function (r) { return r.yl + r.cl; }), c = sum(rs, function (r) { return r.cost; }), f = sum(rs, function (r) { return r.fsc; });
      if (v === null) return '&ndash;';
      if (mpMode === 'rate') return l ? rate(v / l) : '';
      if (mpMode === 'amt') return rs === ROWS ? money0(v) : money(v);
      var d = v + f - c; return c ? '<span class="' + cls(d) + '">' + (d / c * 100).toFixed(1) + '%</span>' : '';
    }
    // plan 6 has two prices, so it is split into yard and cardlock columns (the percent is for both together)
    function cells(rs, i) {
      if (i !== 5) return '<td class="n pc' + i + '">' + cell(rs, i) + '</td>';
      var fy = parseFloat($('pFy').value), fc = parseFloat($('pFc').value);
      if (!isFinite(fy) || !isFinite(fc)) return '<td class="n pc5" colspan="3">&ndash;</td>';
      var cb = '<td class="n pc5 cmb">' + cell(rs, 5) + '</td>';
      if (mpMode === 'pct') { var ly = left6(rs, 'y'), lk = left6(rs, 'c'); var pp = function (o) { return o && o.cost > 0 ? '<span class="' + cls(o.v) + '">' + (o.v / o.cost * 100).toFixed(1) + '%</span>' : ''; }; return '<td class="n pc5">' + pp(ly) + '</td><td class="n pc5">' + pp(lk) + '</td>' + cb; }
      if (mpMode === 'rate') return '<td class="n pc5">' + rate(fy * curFF()) + '</td><td class="n pc5">' + rate(fc * curFF()) + '</td>' + cb;
      var yv = sum(rs, function (r) { return r.yl * fy * (r.ff || 1); }), kv = sum(rs, function (r) { return r.cl * fc * (r.ff || 1); }), mo = rs === ROWS ? money0 : money;
      return '<td class="n pc5">' + mo(yv) + '</td><td class="n pc5">' + mo(kv) + '</td>' + cb;
    }
    $('mpTbl').tHead.innerHTML = '<tr><th class="l">Month</th>' + idx.map(function (i) { return i === 5 ? '<th class="n pc5">6. Flat: yard</th><th class="n pc5">6. Flat: cardlock</th><th class="n pc5 cmb">6. Flat: combined</th>' : '<th class="n pc' + i + '">' + P[i].n + '</th>'; }).join('') + '</tr>';
    $('mpTbl').tBodies[0].innerHTML = Object.keys(byM).sort().map(function (m) { return '<tr><td class="l">' + monthName(m) + '</td>' + idx.map(function (i) { return cells(byM[m], i); }).join('') + '</tr>'; }).join('') +
      '<tr class="tot"><td class="l">Total</td>' + idx.map(function (i) { return cells(ROWS, i); }).join('') + '</tr>';
  }

  // One shared grid so the scenarios line up from table to table: the unit details on the left of Broker trucks by unit (470px) are as wide as the
  // first column of the others, and a plan is 200px in all of them (Charged + Left over of 100px each there). The grid is then stretched to the page width.
  var LEFT = [64, 84, 78, 78, 78, 88], GRIDIDS = ['adNeed', 'coTbl', 'sensTbl', 'mpTbl', 'dtTbl'];
  function fitGrid() {
    var base = {}, maxTot = 0;
    GRIDIDS.forEach(function (id) {
      var t = $(id), r = t.tHead && t.tHead.rows[0]; if (!r) return;
      var ws = [], tot = 0;
      Array.prototype.forEach.call(r.cells, function (c, k) {
        var w = id === 'dtTbl' ? (k < 6 ? LEFT[k] : 100 * (c.colSpan || 1)) : (k === 0 ? 470 : (/pc5/.test(c.className) ? 100 : 200));
        ws.push(w); tot += w;
      });
      base[id] = ws; if (tot > maxTot) maxTot = tot;
    });
    var avail = ($('out').clientWidth || 0) - 32, k = maxTot ? Math.max(1, avail / maxTot) : 1;
    GRIDIDS.forEach(function (id) {
      if (!base[id]) return;
      var t = $(id), cum = 0, prev = 0;   // boundaries are rounded, so the same base position is the same pixel in every table
      Array.prototype.forEach.call(t.tHead.rows[0].cells, function (c, j) { cum += base[id][j]; var e = Math.round(cum * k); c.style.width = (e - prev) + 'px'; prev = e; });
      t.style.width = prev + 'px';
    });
    var cu = $('coUnits'); if (cu.tHead.rows[0]) cu.style.width = '100%';
  }
  window.addEventListener('resize', fitGrid);
  // Hover help on every column heading: what the column represents
  var TIPS = {
    'plan': 'The charging plan being tried. Each plan is applied to the same fuel, orders and settings.',
    'how the broker is charged': 'How the plan works out what a broker truck is charged for its fuel.',
    'charged to brokers': 'What the brokers would be charged for the fuel they bought under this plan. For the surcharge rebate plan it is after the rebate, so it can be negative.',
    'fuel surcharge we bill': 'The Fuel Surcharge billed to customers on the orders these units delivered (by pickup date). It is counted in every plan.',
    '$ per litre': 'What the plan charges per litre of fuel: the charge divided by litres.',
    'yard fuel cost': 'What the fuel bought in our own yards cost us (the yard price for each purchase date).',
    'cardlock fuel cost': 'What the fuel bought at cardlocks cost us (the price paid).',
    'fuel cost': 'Our total fuel cost: yard plus cardlock.',
    'total fuel cost': 'Our total fuel cost for these units: yard plus cardlock fuel. It is the same in every plan, because the plans only change what the brokers are charged.',
    'charge less cost': 'What the brokers are charged less our fuel cost, before the customer surcharge.',
    'net': 'What is left over: charged to brokers, plus the surcharge we bill, less our fuel cost, with the percent of our fuel cost (the admin fee).',
    'brokers pay vs today': 'How much more or less the brokers would pay under this plan than at today\'s Broker rates.',
    'fuel price': 'The fuel price change being tried, held for the whole period. Click a row to apply it to every table.',
    'month': 'The month. Fuel is by purchase date; orders and the surcharge are by pickup date.',
    'unit': 'The truck number. Click to sort.',
    'location': 'The terminal the truck works out of (Domicile on Vehicle Assets).',
    'location (where parked at end of shift)': 'The terminal the truck is parked at when its shift ends: the place of its last GPS ping each day it was most often at, with how many days that was.',
    'litres': 'Litres of fuel bought in the period (yard plus cardlock).',
    'surcharge billed': 'The Fuel Surcharge billed to customers on the orders this truck delivered, by pickup date.',
    'still to cover': 'Fuel cost less the surcharge billed on the orders the truck delivered.',
    'charged': 'What the broker would be charged for the fuel under this plan.',
    'left over': 'Charged, plus the surcharge billed, less our fuel cost: what is left as the admin fee, with its percent of our fuel cost.',
    'yard charged': 'What yard fuel would be charged at the flat yard price.',
    'cardlock charged': 'What cardlock fuel would be charged at the flat cardlock price.',
    'orders': 'Number of completed orders.',
    'line haul': 'Line Haul Revenue billed on the orders.',
    'fuel price $/l': 'The fuel price per litre used for the surcharge, on the pickup day.',
    'contract surcharge %': 'The surcharge percent the contract formula gives for that fuel price.',
    'billed % of line haul': 'Surcharge billed divided by line haul.',
    'contract surcharge $': 'What the contract formula says the surcharge should be.',
    'surcharge billed ': 'The Fuel Surcharge actually billed.',
    'billed less contract $': 'Surcharge billed less the contract surcharge: positive means billed more than the contract.',
    'price $/l': 'A fuel price per litre in the contract schedule.',
    'price change %': 'How far that price is from the base price.',
    'surcharge %': 'The surcharge percent the contract gives at that price.'
  };
  function applyTips(P) {
    var mpT = {rate: 'the rate per litre the plan charges each month', amt: 'the amount the plan charges each month', pct: 'the admin fee percent (left over / our fuel cost) each month'};
    Array.prototype.forEach.call(document.querySelectorAll('#out table, #stats'), function (t) {
      Array.prototype.forEach.call(t.querySelectorAll('th'), function (th) {
        var txt = th.textContent.replace(/[▲▼]/g, '').replace(/\s+/g, ' ').trim(), key = txt.toLowerCase(), m = /pc(\d)/.exec(th.className), id = t.id, tip = '';
        if (m && P && P[+m[1]]) {
          var pl = P[+m[1]], nm = pl.n;
          if (+m[1] === 5 && /combined$/i.test(txt)) nm += ' (yard and cardlock fuel together)'; else if (+m[1] === 5 && /yard$/i.test(txt)) nm += ' (yard fuel)'; else if (+m[1] === 5 && /cardlock$/i.test(txt)) nm += ' (cardlock fuel)';
          var what = {
            sensTbl: 'What is left over (the admin fee, and its percent of our fuel cost) under this plan at each fuel price change.',
            adNeed: 'How this plan works out, line by line, down to what is left over for the admin fee.',
            coTbl: 'The admin fee this plan leaves over on the Broker trucks, set against the company trucks\' fuel cost.',
            mpTbl: 'For each month: ' + mpT[mpMode] + ' under this plan.',
            dtTbl: 'What this plan charges, and what it leaves over, for each row.'
          }[id] || '';
          tip = nm + ': ' + pl.d + '. ' + what;
        } else if (th.getAttribute('data-s') === 'label') tip = 'The rows are grouped in the order of the Group by buttons (and Unit then Month underneath). Click to sort.';
        else if (key.indexOf('location (where') === 0) tip = TIPS['location (where parked at end of shift)'];
        else if (key === 'unit' && id === 'dtTbl') tip = TIPS.unit;
        else tip = TIPS[key] || TIPS[key + ' '] || '';
        if (tip && !th.getAttribute('title')) th.setAttribute('title', tip);
      });
    });
  }
  function render() {
    var lf = locFilter(), af = $('fAct').value; BASE = ALLROWS.filter(function (r) { return locPass(r, lf) && (af === '' || (isActive(r.u) ? '1' : '0') === af); });
    ROWS = adjust(BASE, pv('pX', 0) / 100);
    var P = plans(), addF = true, tl = sum(ROWS, function (r) { return r.yl + r.cl; }), tc = sum(ROWS, function (r) { return r.cost; }), tf = sum(ROWS, function (r) { return r.fsc; }), tyc = sum(ROWS, function (r) { return r.yc; }), tcc = sum(ROWS, function (r) { return r.cc; });
    var cur = sum(ROWS, P[0].f);
    // stat bar
    var xnow = pv('pX', 0), sb = [['Litres', lit(tl || 0)], ['Yard fuel cost', money0(tyc || 0)], ['Cardlock fuel cost', money0(tcc || 0)], ['Charged today', money0(cur || 0)], ['Surcharge billed on orders', money0(tf || 0)], ['Units', String(new Set(ROWS.filter(function (r) { return r.yl + r.cl > 0; }).map(function (r) { return r.u; })).size)]];
    if (xnow) sb.unshift(['Fuel price scenario', (xnow > 0 ? '+' : '') + xnow + '%']);
    $('stats').innerHTML = sb.map(function (s) { return '<div class="stat"><div class="k">' + s[0] + '</div><div class="v">' + s[1] + '</div></div>'; }).join('');
    // scenario summary
    $('scTbl').tBodies[0].innerHTML = P.map(function (p, i) {
      if (!shown(i)) return '';
      var ch = sum(ROWS, p.f), net = ch === null ? null : ch - (tc || 0) + (addF ? (tf || 0) : 0), vs = ch === null ? null : ch - (cur || 0);
      return '<tr class="sc' + i + ' pc' + i + '"><td class="l"><b>' + p.n + '</b></td><td class="l" style="white-space:normal">' + p.d + '</td><td class="n">' + (ch === null ? '&ndash;' : money(ch)) + '</td><td class="n">' + money(tf || 0) + '</td><td class="n">' + (ch === null || !tl ? '' : rate(ch / tl)) + '</td><td class="n">' + money(tyc || 0) + '</td><td class="n">' + money(tcc || 0) + '</td><td class="n"><b>' + money(tc || 0) +
        '</b></td><td class="n ' + (ch === null ? '' : cls(ch - (tc || 0))) + '">' + (ch === null ? '' : money(ch - (tc || 0))) + '</td><td class="n ' + (net === null ? '' : cls(net)) + '"><b>' + (net === null ? '' : money(net) + (tc > 0 ? ' (' + (net / tc * 100).toFixed(1) + '%)' : '')) + '</b></td><td class="n">' + (vs === null ? '' : (i === 0 ? '' : money(vs))) + '</td></tr>';
    }).join('');
    // detail: the groups picked (in the order picked), then the unit / month rows underneath
    DP = P;
    var paths = [], rem = ['u', 'm'].filter(function (d) { return GRP.indexOf(d) < 0; });
    function gk(r, d) { return d === 'm' ? r.m : (d === 'l' ? (locOf(r.u) || '(none)') : r.u); }
    function gl(k, d) { return d === 'm' ? monthName(k) : k; }
    function uloc(rr) { var ls = rr.map(function (r) { return locOf(r.u); }).filter(function (v, i, a) { return a.indexOf(v) === i; }); return ls.length === 1 ? ls[0] : ''; }
    function th(k, lbl, extra, cx) { var on = DSORT.k === k; return '<th class="n srt' + (cx ? ' ' + cx : '') + (on ? ' sorted' : '') + '" data-s="' + k + '"' + (extra || '') + '>' + lbl + (on ? (DSORT.dir > 0 ? ' &#9650;' : ' &#9660;') : '') + '</th>'; }
    $('dtTbl').tHead.innerHTML = '<tr>' + th('label', GRP.length ? GRP.map(function (d) { return DN[d]; }).join(' › ') : 'Unit · Month', ' rowspan="2" style="text-align:left"') + th('loc', 'Location', ' rowspan="2" style="text-align:left"') + th('litres', 'Litres', ' rowspan="2"') + th('yc', 'Yard fuel cost', ' rowspan="2"') + th('cc', 'Cardlock fuel cost', ' rowspan="2"') + th('fsc', 'Surcharge billed', ' rowspan="2"') + P.map(function (p, i) { return !shown(i) ? '' : '<th class="n pc' + i + '" colspan="' + (i === 5 ? 3 : 2) + '" style="text-align:center" title=""' + p.d.replace(/"/g, '') + '">' + p.n + '</th>'; }).join('') + '</tr><tr>' + P.map(function (p, i) { return !shown(i) ? '' : (i === 5 ? th('p5y', 'Yard charged', '', 'pc5') + th('p5k', 'Cardlock charged', '', 'pc5') : th('p' + i + 'c', 'Charged', '', 'pc' + i)) + th('p' + i + 'd', 'Left over', '', 'pc' + i); }).join('') + '</tr>';
    function line(label, rr, cls0, attr, caret, loc, depth) {
      return '<tr class="' + cls0 + '"' + attr + '><td class="l" style="padding-left:' + (8 + depth * 20) + 'px">' + caret + label + '</td><td class="l">' + (loc || '') + '</td><td class="n">' + lit(sum(rr, function (r) { return r.yl + r.cl; })) + '</td><td class="n">' + money(sum(rr, function (r) { return r.yc; })) + '</td><td class="n">' + money(sum(rr, function (r) { return r.cc; })) + '</td><td class="n">' + money(sum(rr, function (r) { return r.fsc; })) + '</td>' +
        P.map(function (p, i) { return shown(i) ? pair(rr, p, i) : ''; }).join('') + '</tr>';
    }
    function build(rows, lvl, pk, depth) {
      var g = {}, keys, d = GRP[lvl];
      if (lvl >= GRP.length) {   // the unit / month rows under the last group
        rows.forEach(function (r) { g[rem.length === 1 ? gk(r, rem[0]) : r.u + '|' + r.m] = [r]; });
        return sortKeys(g, true).map(function (k) { var r = g[k][0]; return line(rem.length === 1 ? gl(k, rem[0]) : r.u + ' · ' + monthName(r.m), g[k], 'dch', '', '<span class="rcaret"></span> ', locOf(r.u), depth); }).join('');
      }
      rows.forEach(function (r) { var k = gk(r, d); (g[k] = g[k] || []).push(r); });
      return sortKeys(g, d === 'u').map(function (k) {
        var rr = g[k], path = pk + '/' + d + ':' + k, exp = lvl < GRP.length - 1 || rem.length > 0, open = exp && !!DOPEN[path];
        if (exp) paths.push(path);
        return line(gl(k, d), rr, exp ? 'dgp' : 'dch', exp ? ' data-k="' + encodeURIComponent(path) + '"' : '', '<span class="rcaret">' + (exp ? (open ? '&#9662;' : '&#9656;') : '') + '</span> ', d === 'l' ? '' : uloc(rr), depth) + (open ? build(rr, lvl + 1, path, depth + 1) : '');
      }).join('');
    }
    var DR = ROWS.filter(function (r) { return r.yl + r.cl > 0 || r.fsc > 0; });
    $('gLbl').textContent = GRP.length ? '(grouped by ' + GRP.map(function (d) { return DN[d].toLowerCase(); }).join(' › ') + ')' : '';
    var body = [DTOT ? '' : build(DR, 0, '', 0)];
    $('dtTot').textContent = DTOT ? 'Show units' : 'Show totals only';
    body.push('<tr class="tot"><td class="l">Total</td><td></td><td class="n">' + lit(tl || 0) + '</td><td class="n">' + money0(tyc || 0) + '</td><td class="n">' + money0(tcc || 0) + '</td><td class="n">' + money0(tf || 0) + '</td>' + P.map(function (p, i) { return shown(i) ? pair(ROWS, p, i, true) : ''; }).join('') + '</tr>');
    $('dtTbl').tBodies[0].innerHTML = body.join('');
    $('dtTbl').setAttribute('data-keys', JSON.stringify(paths.map(encodeURIComponent)));
    Array.prototype.forEach.call($('gSeg').querySelectorAll('button'), function (b) { var d = b.dataset.g, n = GRP.indexOf(d); b.classList.toggle('active', d === '' ? !GRP.length : n >= 0); if (d) b.textContent = 'By ' + DN[d] + (n >= 0 && GRP.length > 1 ? ' ' + (n + 1) : ''); });
    admin(P, tl || 0, tc || 0, tf || 0, cur || 0, tyc || 0, tcc || 0);
    coSection(P, tl || 0, tc || 0, tf || 0);
    var hc = hasContract(); $('pXs').disabled = !hc; $('pXs').parentNode.title = hc ? '' : 'No contract customer is typed above, so the surcharge stays as it was billed on each order.';
    $('ctNone').style.display = hc ? 'none' : '';
    fitGrid();
    contract();
    applyTips(P);
    saveState();
  }

  function contract() {
    var base = pv('cBase', 0.9), por = pv('cPor', 25) / 100, basis = $('cBasis').value, typed = parseFloat($('cTyped').value);
    function sc(price) { return base > 0 ? por * (price - base) / base : NaN; }
    // The contract surcharge follows the PICKUP date: each pickup day is priced at that day's fuel price, then added up by month.
    var tl = 0, tb = 0, tn = 0, tcs = 0, byMon = {};
    Object.keys(D.contract).sort().forEach(function (day) {
      var c = D.contract[day], m = day.slice(0, 7), o = byMon[m] || (byMon[m] = {n: 0, lh: 0, fsc: 0, cs: 0, lhp: 0, lhPx: 0, ok: false}),
          price = basis === 'typed' ? typed : (D.dayPrices[basis] || {})[day];
      o.n += c[0]; o.lh += c[1]; o.fsc += c[2];
      if (isFinite(price)) { o.ok = true; o.cs += c[1] * sc(price); o.lhp += c[1]; o.lhPx += c[1] * price; }
    });
    var html = D.months.filter(function (m) { return byMon[m]; }).map(function (m) {
      var c = [byMon[m].n, byMon[m].lh, byMon[m].fsc], o = byMon[m], ok = o.ok, price = o.lhp ? o.lhPx / o.lhp : NaN, cs = ok ? o.cs : NaN, s = ok && c[1] ? cs / c[1] : NaN;
      tl += c[1]; tb += c[2]; tn += c[0]; if (ok) tcs += cs;
      return '<tr><td class="l">' + monthName(m) + '</td><td class="n">' + c[0] + '</td><td class="n">' + money(c[1]) + '</td><td class="n">' + (ok ? rate(price) : '<span class="muted">no price</span>') + '</td><td class="n">' + (ok ? pct(s) : '') + '</td><td class="n">' + (c[1] ? pct(c[2] / c[1]) : '') + '</td><td class="n ' + (ok && c[1] ? cls(c[2] / c[1] - s) : '') + '">' + (ok && c[1] ? pts(c[2] / c[1] - s) : '') + '</td><td class="n">' + (ok ? money(cs) : '') + '</td><td class="n">' + money(c[2]) + '</td><td class="n ' + (ok ? cls(c[2] - cs) : '') + '">' + (ok ? money(c[2] - cs) : '') + '</td></tr>';
    });
    if (html.length) html.push('<tr class="tot"><td class="l">Total</td><td class="n">' + tn + '</td><td class="n">' + money(tl) + '</td><td></td><td class="n">' + (tl ? pct(tcs / tl) : '') + '</td><td class="n">' + (tl ? pct(tb / tl) : '') + '</td><td class="n ' + (tl ? cls(tb / tl - tcs / tl) : '') + '">' + (tl ? pts(tb / tl - tcs / tl) : '') + '</td><td class="n">' + money(tcs) + '</td><td class="n">' + money(tb) + '</td><td class="n">' + money(tb - tcs) + '</td></tr>');
    else html.push('<tr><td class="l muted" colspan="10">No orders for this customer in the dates chosen.</td></tr>');
    $('ctTbl').tBodies[0].innerHTML = html.join('');
    var sch = [], i;
    for (i = 70; i <= 250; i += 5) { var p = i / 100, v = (p - base) / base; sch.push('<tr' + (Math.abs(p - base) < 0.0001 ? ' class="cur"' : '') + '><td class="n">$' + p.toFixed(2) + '</td><td class="n">' + (v * 100).toFixed(2) + '%</td><td class="n">' + (v * por * 100).toFixed(2) + '%</td></tr>'); }
    $('schTbl').tBodies[0].innerHTML = sch.join('');
  }

  // Changing the date range reloads the page, so every setting and view choice is kept in this browser tab and put back: the page just recalculates
  var SKEY = 'fuel-broker-scenarios-state', SIDS = ['fAct', 'pX', 'pXs', 'pXb', 'pMk', 'pSh', 'pFl', 'pFy', 'pFc', 'cBase', 'cPor', 'cBasis', 'cTyped'];
  function saveState() {
    try {
      var o = {l: LSEL, i: {}, p: {}, g: GRP, mp: mpMode, d: DOPEN, ds: DSORT, cs: CSORT, co: COCOL, dt: DTOT};
      SIDS.forEach(function (id) { var e = $(id); if (e) o.i[id] = e.type === 'checkbox' ? e.checked : e.value; });
      Array.prototype.forEach.call(document.querySelectorAll('#adShow input'), function (e) { o.p[e.getAttribute('data-p')] = e.checked; });
      sessionStorage.setItem(SKEY, JSON.stringify(o));
    } catch (e) { }
  }
  (function () {
    var o; try { o = JSON.parse(sessionStorage.getItem(SKEY) || 'null'); } catch (e) { o = null; } if (!o) return;
    if (Array.isArray(o.l)) { LSEL = o.l.filter(function (v) { return Array.prototype.some.call($('fLocL').querySelectorAll('input'), function (c) { return c.value === v; }); }); Array.prototype.forEach.call($('fLocL').querySelectorAll('input'), function (c) { c.checked = LSEL.indexOf(c.value) >= 0; }); locSummary(); }
    Object.keys(o.i || {}).forEach(function (id) {
      var e = $(id); if (!e) return; var v = o.i[id];
      if (e.type === 'checkbox') e.checked = !!v;
      else if (e.tagName === 'SELECT') { for (var k = 0; k < e.options.length; k++) if (e.options[k].value === v || e.options[k].text === v) { e.selectedIndex = k; break; } }
      else e.value = v;
    });
    Array.prototype.forEach.call(document.querySelectorAll('#adShow input'), function (e) { var v = (o.p || {})[e.getAttribute('data-p')]; if (v !== undefined) e.checked = !!v; });
    if (Array.isArray(o.g)) GRP = o.g; if (o.mp) { mpMode = o.mp; Array.prototype.forEach.call($('mpSeg').children, function (x) { x.classList.toggle('active', x.dataset.m === mpMode); }); }
    if (o.d) DOPEN = o.d; if (o.ds) DSORT = o.ds; if (o.cs) CSORT = o.cs; COCOL = !!o.co; DTOT = !!o.dt;
  })();
  ['fAct', 'pX', 'pXs', 'pXb', 'pMk', 'pSh', 'pFl', 'pFy', 'pFc', 'cBase', 'cPor', 'cBasis', 'cTyped'].forEach(function (id) { $(id).addEventListener('input', render); $(id).addEventListener('change', render); });
  $('fLocL').addEventListener('change', function () { LSEL = Array.prototype.filter.call($('fLocL').querySelectorAll('input'), function (c) { return c.checked; }).map(function (c) { return c.value; }); locSummary(); render(); });
  document.addEventListener('click', function (e) { if (!$('fLoc').contains(e.target)) $('fLoc').removeAttribute('open'); });
  $('sensTbl').addEventListener('click', function (e) { var tr = e.target.closest('tr[data-x]'); if (!tr) return; var x = parseFloat(tr.getAttribute('data-x')); $('pX').value = (pv('pX', 0) === x && x !== 0) ? 0 : x; render(); });
  $('mpSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; mpMode = b.dataset.m; Array.prototype.forEach.call($('mpSeg').children, function (x) { x.classList.toggle('active', x === b); }); render(); });
  Array.prototype.forEach.call(document.querySelectorAll('#adShow input'), function (e) { e.addEventListener('change', render); });
  $('dtTbl').addEventListener('click', function (e) { var tr = e.target.closest('tr.dgp'); if (!tr) return; var k = decodeURIComponent(tr.getAttribute('data-k')); DOPEN[k] = !DOPEN[k]; render(); });
  $('coTgl').addEventListener('click', function () { COCOL = !COCOL; render(); });
  $('coUnits').tHead.addEventListener('click', function (e) { var h = e.target.closest('th[data-s]'); if (!h) return; var k = h.getAttribute('data-s'); CSORT = CSORT.k === k ? {k: k, dir: -CSORT.dir} : {k: k, dir: k === 'u' || k === 'park' ? 1 : -1}; render(); });
  $('dtTbl').tHead.addEventListener('click', function (e) { var h = e.target.closest('th[data-s]'); if (!h) return; var k = h.getAttribute('data-s'); DSORT = DSORT.k === k ? {k: k, dir: -DSORT.dir} : {k: k, dir: k === 'label' ? 1 : -1}; render(); });
  $('dtAll').addEventListener('click', function () { DTOT = false; render(); for (var n = 0; n < 4; n++) { var ks = JSON.parse($('dtTbl').getAttribute('data-keys') || '[]'), more = false; ks.forEach(function (k) { k = decodeURIComponent(k); if (!DOPEN[k]) { DOPEN[k] = true; more = true; } }); if (!more) break; render(); } render(); });
  $('dtNone').addEventListener('click', function () { DOPEN = {}; DTOT = false; render(); });
  $('dtTot').addEventListener('click', function () { DTOT = !DTOT; render(); });
  $('gSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; var d = b.dataset.g, i = GRP.indexOf(d); if (d === '') GRP = []; else if (i >= 0) GRP.splice(i, 1); else GRP.push(d); render(); });
  render();
  // the date range, contract customer and truck scope reload the page by themselves: no Load button
  (function () {
    var f = $('f'), t = null, last = new URLSearchParams(new FormData(f)).toString();
    function go() { var q = new URLSearchParams(new FormData(f)).toString(); if (q === last) return; var fr = f.elements.from.value, to = f.elements.to.value; if (!fr || !to) return; last = q; f.submit(); }
    function later() { clearTimeout(t); t = setTimeout(go, 700); }
    Array.prototype.forEach.call(f.elements, function (el) { el.addEventListener('change', later); if (el.type === 'text') el.addEventListener('input', later); });
    f.addEventListener('submit', function () { last = new URLSearchParams(new FormData(f)).toString(); });
  })();
})();
</script>
<script>
// every section can be collapsed to just its title
(function () {
  var out = document.getElementById('out'); if (!out) return;
  Array.prototype.slice.call(out.children).filter(function (e) { return e.tagName === 'H3'; }).forEach(function (h) {
    var body = document.createElement('div'); body.className = 'secbody';
    while (h.nextElementSibling && h.nextElementSibling.tagName !== 'H3') body.appendChild(h.nextElementSibling);
    h.parentNode.insertBefore(body, h.nextSibling);
    h.className += ' sec'; h.title = 'Click to collapse or expand';
    var KEY = 'fuel-broker-scenarios-shut', name = h.textContent.replace(/\s+/g, ' ').trim().slice(0, 24), shut = [];
    try { shut = JSON.parse(sessionStorage.getItem(KEY) || '[]'); } catch (e) { }
    function set(c) { body.classList.toggle('shut', c); h.classList.toggle('shut', c); }
    if (shut.indexOf(name) >= 0) set(true);
    h.addEventListener('click', function () {
      var c = !body.classList.contains('shut'); set(c);
      try { var a = JSON.parse(sessionStorage.getItem(KEY) || '[]').filter(function (x) { return x !== name; }); if (c) a.push(name); sessionStorage.setItem(KEY, JSON.stringify(a)); } catch (e) { }
    });
  });
})();
</script>
</body>
</html>
