<?php
/**
 * JSON endpoint: the orders behind one Broker Chargeback row (one Broker unit, one month).
 *
 * GET id -- dbo.FuelTaxData.id. Returns the [DBA].[dbo].[OrdersReporting] orders whose
 * Delivery Tractor OR Pickup Tractor is that unit (unit number, or number + 'T') and whose
 * delivery date falls in the row's period. "counted" marks the orders whose DELIVERY tractor
 * matches -- exactly the orders summed into the report's Order Fuel Surcharge column -- so
 * pickup-only orders can be shown but not double counted.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-broker-chargeback');

header('Content-Type: application/json');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Missing id']);
    exit;
}

const OD_LIMIT = 500;

try {
    $pdo = get_pdo();

    // Everything happens in SQL (joined to the FuelTaxData row by id) -- the same comparison the
    // report's Order Fuel Surcharge column uses -- so no date/unit values are round-tripped
    // through PHP and re-bound as strings.
    $from = "dbo.FuelTaxData f
         JOIN dbo.VehicleAssetInfo va ON va.Number = f.VehicleNumber AND va.Owned = 'Broker'
         JOIN [DBA].[dbo].[OrdersReporting] o
           ON (LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(f.VehicleNumber AS varchar(20)), CAST(f.VehicleNumber AS varchar(20)) + 'T')
            OR LTRIM(RTRIM(o.[Pickup Tractor]))   IN (CAST(f.VehicleNumber AS varchar(20)), CAST(f.VehicleNumber AS varchar(20)) + 'T'))
          AND o.[Delivery Date Only] >= f.PeriodStartDate
          AND o.[Delivery Date Only] < DATEADD(day, 1, f.PeriodEndDate)
         WHERE f.id = :id AND o.[Order Status] = 'CMP'";

    $cnt = $pdo->prepare("SELECT COUNT(*) FROM $from");
    $cnt->execute([':id' => $id]);
    $total = (int)$cnt->fetchColumn();

    $q = $pdo->prepare(
        "SELECT TOP " . OD_LIMIT . "
            CONVERT(varchar(10), o.[Delivery Date Only], 120) AS DeliveryDate,
            LTRIM(RTRIM(o.[Order Number]))     AS OrderNumber,
            o.[Total Weight]                   AS Weight,
            o.[Billed Miles]                   AS Miles,
            o.[Line Haul Revenue]              AS Revenue,
            o.[Fuel Surcharge]                 AS Fuel,
            o.[Currency]                       AS Currency,
            LTRIM(RTRIM(o.[Pickup Tractor]))   AS PickupUnit,
            LTRIM(RTRIM(o.[Delivery Tractor])) AS DeliveryUnit,
            LTRIM(RTRIM(o.[Trailer]))          AS Trailer,
            CASE WHEN LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(f.VehicleNumber AS varchar(20)), CAST(f.VehicleNumber AS varchar(20)) + 'T') THEN 1 ELSE 0 END AS Counted
         FROM $from
         ORDER BY o.[Delivery Date Only], o.[Order Number]"
    );
    $q->execute([':id' => $id]);

    $num = function ($v) { return $v === null ? null : (float)$v; };
    $rows = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'date'    => $r['DeliveryDate'],
            'order'   => $r['OrderNumber'],
            'weight'  => $num($r['Weight']),
            'miles'   => $num($r['Miles']),
            'revenue' => $num($r['Revenue']),
            'fuel'    => $num($r['Fuel']),
            'currency'=> $r['Currency'],
            'pickupUnit'      => $r['PickupUnit'],
            'deliveryUnit'    => $r['DeliveryUnit'],
            'trailer'         => $r['Trailer'],
            'counted' => (int)$r['Counted'] === 1,
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $rows, 'total' => $total, 'truncated' => $total > count($rows)]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load orders: ' . safe_err($e)]);
}
