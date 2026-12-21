<?php
/**
 * JSON endpoint for Driver Utilization: fuel cost per tractor per month (the Fuel Summary's "Combined" rate).
 *
 * GET start, end (Y-m-d) -> { ok, rows: [ { unit, month, cost, litres } ] }, one row per unit and purchase month.
 * The cost expression is the Combined one from fuel/summary/api/data.php (fuel_cost_expr('Combined'): an External
 * location uses the recorded cost, else litres x the Fuel Pricing rate; a yard purchase is litres x the yard rate),
 * copied here because that file is an endpoint, not a library -- keep the two in step if the pricing rules change.
 * The page spreads each unit-month's cost over the orders that unit delivered that month.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('utilization-driver');
header('Content-Type: application/json');

function util_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', (string)$s);
    return $d && $d->format('Y-m-d') === $s;
}
$start = $_GET['start'] ?? '';
$end = $_GET['end'] ?? '';
if (!util_valid_date($start) || !util_valid_date($end) || $end < $start) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'start and end (Y-m-d) are required']);
    exit;
}

// Rate columns of dbo.FuelPrice in effect on the purchase date (same lookup as the Fuel Summary).
$locs = ['BellevilleYard' => 'Belleville Yard', 'BrantfordYard' => 'Branford Yard', 'FCAPrice' => 'FCA Weekly'];
$cols = [];
foreach ($locs as $col => $loc) {
    $cols[] = "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = '$loc' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC) AS $col";
}
$loc = "COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location)";
$yardRate = "(CASE WHEN $loc LIKE '%Belleville%' THEN pr.BellevilleYard WHEN $loc LIKE '%Bran%ford%' THEN pr.BrantfordYard ELSE COALESCE(pr.BellevilleYard, pr.BrantfordYard) END)";
$yard = "fd.Litres * $yardRate";
$ext = "COALESCE(NULLIF(fd.TotalCost, 0), fd.Litres * COALESCE(NULLIF(fd.CostPerLitre, 0), pr.FCAPrice))";
$cost = "CASE WHEN flx.SupplierType = 'External' THEN $ext ELSE $yard END";

try {
    $stmt = get_pdo()->prepare("
        SELECT LTRIM(RTRIM(CAST(fd.VehicleNumber AS varchar(20)))) AS Unit,
               CONVERT(varchar(7), fd.PurchaseDate, 120) AS Mth,
               SUM($cost) AS Cost, SUM(fd.Litres) AS Litres
        FROM " . fuel_detail_src() . " fd
        LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
        OUTER APPLY (SELECT " . implode(', ', $cols) . ") pr
        WHERE fd.PurchaseDate >= :pstart AND fd.PurchaseDate < DATEADD(day, 1, CAST(:pend AS date))
        GROUP BY LTRIM(RTRIM(CAST(fd.VehicleNumber AS varchar(20)))), CONVERT(varchar(7), fd.PurchaseDate, 120)");
    $stmt->execute([':pstart' => $start, ':pend' => $end]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = ['unit' => (string)$r['Unit'], 'month' => (string)$r['Mth'],
                   'cost' => $r['Cost'] === null ? null : round((float)$r['Cost'], 2),
                   'litres' => $r['Litres'] === null ? 0 : round((float)$r['Litres'], 1)];
    }
    echo json_encode(['ok' => true, 'rows' => $rows]);
} catch (Throwable $e) {
    error_log('utilization/driver/api/fuelcost.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Fuel cost could not be loaded.']);
}
