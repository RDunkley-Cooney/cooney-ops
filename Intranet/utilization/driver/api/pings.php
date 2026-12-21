<?php
/**
 * JSON endpoint: the GPS pings behind one delivery, for the order drill-down in On-Time Delivery.
 * GET order -> { ok, order, veh, arr, dep, ae, al, pd, pings: [ { t, sp, ig, loc, la, lo } ] }
 *   arr / dep entered arrival / departure of the delivery stop, ae / al appointment earliest / latest, pd pickup departure.
 *   pings (v = tractor, d = driver per GPS): dbo.vGPSPosition for the order's delivery tractor and, when different, its pickup tractor (bare unit number or with the trailing T), from the
 *   pickup departure (at most 48 h before arrival) to 30 min after the delivery departure; capped at 8000 pings. Read-only.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../telematics/_places.php';   // the same place naming as the Telematics reports
require_page_access_json('utilization-driver');
header('Content-Type: application/json');

$order = trim((string)($_GET['order'] ?? ''));
if ($order === '' || strlen($order) > 30) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'order is required']);
    exit;
}
try {
    $pdo = get_pdo();
    $q = $pdo->prepare("
        SELECT TOP 1 CAST(CASE WHEN RIGHT(LTRIM(RTRIM(o.[Delivery Tractor])), 1) IN ('T','t')
                               THEN LEFT(LTRIM(RTRIM(o.[Delivery Tractor])), LEN(LTRIM(RTRIM(o.[Delivery Tractor]))) - 1)
                               ELSE LTRIM(RTRIM(o.[Delivery Tractor])) END AS varchar(6)) AS Veh,
               CAST(CASE WHEN RIGHT(LTRIM(RTRIM(o.[Pickup Tractor])), 1) IN ('T','t')
                         THEN LEFT(LTRIM(RTRIM(o.[Pickup Tractor])), LEN(LTRIM(RTRIM(o.[Pickup Tractor]))) - 1)
                         ELSE LTRIM(RTRIM(o.[Pickup Tractor])) END AS varchar(6)) AS PVeh,
               o.[Pickup DriverName] AS PDrv, o.[Delivery DriverName] AS DDrv,
               CONVERT(varchar(19), s.[Arrival], 120) AS Arr, CONVERT(varchar(19), s.[Departure], 120) AS Dep,
               CONVERT(varchar(19), s.[Appt Earliest], 120) AS ApptE, CONVERT(varchar(19), s.[Appt Latest], 120) AS ApptL,
               CONVERT(varchar(19), (SELECT MAX(pu.[Departure]) FROM dbo.OrderStops pu
                                      WHERE pu.[Order Number] = o.[Order Number] AND pu.[Stop Type] = 'PUP' AND pu.[Stop Status] = 'DNE'
                                        AND pu.[Departure] <= s.[Arrival]), 120) AS PickDep
        FROM dbo.OrdersReporting o
        JOIN dbo.OrderStops s ON s.[Order Number] = o.[Order Number] AND s.[Stop Type] = 'DRP' AND s.[Stop Status] = 'DNE' AND s.[Arrival] IS NOT NULL
        WHERE o.[Order Status] = 'CMP' AND LTRIM(RTRIM(o.[Order Number])) = :ord
        ORDER BY s.[Arrival] DESC");
    $q->execute([':ord' => $order]);
    $d = $q->fetch(PDO::FETCH_ASSOC);
    if (!$d || trim((string)$d['Veh']) === '') {
        echo json_encode(['ok' => true, 'order' => $order, 'veh' => null, 'pings' => []]);
        exit;
    }
    $veh = trim((string)$d['Veh']);
    $from = $d['PickDep'] ? "CASE WHEN CAST(:pd AS datetime) > DATEADD(hour, -48, CAST(:a1 AS datetime)) THEN CAST(:pd2 AS datetime) ELSE DATEADD(hour, -6, CAST(:a2 AS datetime)) END"
                          : "DATEADD(hour, -6, CAST(:a2 AS datetime))";
    $pveh = trim((string)($d['PVeh'] ?? ''));
    if ($pveh === '' || $pveh === $veh) $pveh = $veh;
    $bind = [':v1' => $veh, ':v2' => $veh . 'T', ':v3' => $pveh, ':v4' => $pveh . 'T', ':a2' => $d['Arr'], ':e' => $d['Dep'] ?: $d['Arr']];
    if ($d['PickDep']) { $bind[':pd'] = $d['PickDep']; $bind[':pd2'] = $d['PickDep']; $bind[':a1'] = $d['Arr']; }
    $p = $pdo->prepare("
        SELECT TOP 8000 g.VehicleNumber AS Veh, g.DriverIDAlpha AS DrvId, g.DriverName AS DrvName, CONVERT(varchar(19), g.GPSDateTime, 120) AS T, g.GPSSpeed AS Sp, g.Ignition AS Ig, g.Location AS Loc, g.Latitude AS La, g.Longitude AS Lo
        FROM dbo.vGPSPosition g
        WHERE g.VehicleNumber IN (CAST(:v1 AS varchar(6)), CAST(:v2 AS varchar(6)), CAST(:v3 AS varchar(6)), CAST(:v4 AS varchar(6)))
          AND g.GPSDateTime >= ($from) AND g.GPSDateTime <= DATEADD(minute, 30, CAST(:e AS datetime))
        ORDER BY g.GPSDateTime, g.id");
    $p->execute($bind);
    $pings = [];
    foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $vn = trim((string)$r['Veh']); if (strtoupper(substr($vn, -1)) === 'T') $vn = substr($vn, 0, -1);
        $pings[] = ['v' => $vn, 'd' => trim((string)$r['DrvName']) !== '' ? trim((string)$r['DrvName']) : trim((string)$r['DrvId']), 't' => $r['T'], 'sp' => $r['Sp'] === null ? null : (float)$r['Sp'], 'ig' => trim((string)$r['Ig']), 'loc' => ping_place_label(trim((string)$r['Loc']), $r['La'], $r['Lo']),
                    'la' => $r['La'] === null ? null : round((float)$r['La'], 5), 'lo' => $r['Lo'] === null ? null : round((float)$r['Lo'], 5)];
    }
    echo json_encode(['ok' => true, 'order' => $order, 'veh' => $veh, 'pveh' => $pveh, 'pdrv' => trim((string)$d['PDrv']), 'ddrv' => trim((string)$d['DDrv']), 'arr' => $d['Arr'], 'dep' => $d['Dep'], 'ae' => $d['ApptE'], 'al' => $d['ApptL'], 'pd' => $d['PickDep'], 'pings' => $pings]);
} catch (Throwable $e) {
    error_log('utilization/driver/api/pings.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'GPS pings could not be loaded.']);
}
