<?php
/**
 * JSON endpoint for the map on gps-xref.php: where a customer (consignee) is, and where the truck's GPS was at that customer's deliveries.
 * GET id (Consignee ID) -> { ok, cons: { name, addr, lat, lon } | null, pts: [ { la, lo, loc, t, o } ] }
 *   cons: the customer's address from its latest order, looked up in the Customer Summary geocode cache (null if not geocoded yet); lat / lon are the manual override when one is saved (ov = true).
 *   pts: up to 3 GPS pings (place name, time, order) from each of the customer's last 10 GPS-matched deliveries (dbo.OrderGpsStops).
 * Read-only.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
if (!user_can_access_page('telematics-locations')) require_page_access_json('utilization-gps-xref');   // also used by the telematics-locations page
require __DIR__ . '/../customer-summary/lib.php';
header('Content-Type: application/json');

$id = trim((string)($_GET['id'] ?? ''));
if ($id === '' || strlen($id) > 30) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'id is required']); exit; }
try {
    $pdo = get_pdo();
    [$db, $schema, ] = cs_split_table(cs_orders_table());
    $pre = ($db ? "[$db]." : '') . "[$schema].";
    $q = $pdo->prepare("SELECT TOP 1 [Consignee], [Consignee Street Address] AS Street, [Consignee City] AS City, [Consignee Province] AS Prov, [Consignee Postal] AS Postal
                        FROM {$pre}[OrdersReporting] WHERE [Order Status] = 'CMP' AND LTRIM(RTRIM([Consignee ID])) = :id ORDER BY [Delivery Date Only] DESC");
    $q->execute([':id' => $id]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    $cons = null;
    if ($c) {
        $query = cs_build_geocode_query($c['Street'], $c['City'], $c['Prov'], $c['Postal']);
        $cache = cs_effective_geocode_cache();
        $g = $cache[$query] ?? null;
        $ov = $pdo->prepare("SELECT OverrideLat, OverrideLon FROM dbo.GpsLocationXref WHERE ConsigneeID = :id");
        $ov->execute([':id' => $id]);
        $o = $ov->fetch(PDO::FETCH_ASSOC);
        if ($o && $o['OverrideLat'] !== null && $o['OverrideLon'] !== null) $g = ['lat' => (float)$o['OverrideLat'], 'lon' => (float)$o['OverrideLon'], 'ov' => true];
        $cons = ['ov' => (bool)($g['ov'] ?? false), 'name' => trim((string)$c['Consignee']), 'addr' => $query, 'src' => ($g['src'] ?? '') === 'order' ? 'order' : (($g['ov'] ?? false) ? 'override' : 'geocode'), 'lat' => $g ? (float)$g['lat'] : null, 'lon' => $g ? (float)$g['lon'] : null];
    }
    $st = $pdo->prepare("SELECT TOP 10 OrderNo, Veh, CONVERT(varchar(19), GpsArrive, 120) AS Ga, CONVERT(varchar(19), GpsDepart, 120) AS Gd
                         FROM dbo.OrderGpsStops WHERE ConsigneeID = :id AND MatchType <> 'none' AND GpsArrive IS NOT NULL ORDER BY DelDate DESC, GpsArrive DESC");
    $st->execute([':id' => $id]);
    $pp = $pdo->prepare("SELECT TOP 3 CONVERT(varchar(19), g.GPSDateTime, 120) AS T, g.Location AS Loc, g.Latitude AS La, g.Longitude AS Lo
                         FROM dbo.vGPSPosition g
                         WHERE g.VehicleNumber IN (CAST(:v1 AS varchar(6)), CAST(:v2 AS varchar(6))) AND g.GPSDateTime >= CAST(:a AS datetime) AND g.GPSDateTime <= CAST(:b AS datetime)
                           AND g.Latitude IS NOT NULL AND g.Longitude IS NOT NULL
                         ORDER BY g.GPSDateTime");
    $pts = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $veh = trim((string)$r['Veh']);
        $pp->execute([':v1' => $veh, ':v2' => $veh . 'T', ':a' => $r['Ga'], ':b' => $r['Gd'] ?: $r['Ga']]);
        foreach ($pp->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $pts[] = ['la' => round((float)$p['La'], 5), 'lo' => round((float)$p['Lo'], 5), 'loc' => trim((string)$p['Loc']), 't' => $p['T'], 'o' => trim((string)$r['OrderNo'])];
        }
    }
    echo json_encode(['ok' => true, 'cons' => $cons, 'pts' => $pts]);
} catch (Throwable $e) {
    error_log('utilization/gps-xref-map.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Map data could not be loaded.']);
}
