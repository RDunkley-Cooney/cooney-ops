<?php
/**
 * Latest GPS position (dbo.vGPSPosition: Platform Science one-minute breadcrumbs, PeopleNet where there are none) for a list of trucks or drivers.
 * One TOP 1 per key over the last few days, so it uses the vehicle / driver + time index instead of scanning the view. Never throws: on any error it returns [].
 * Key = 'VehicleNumber' (bare unit, e.g. 2001) or 'DriverIDAlpha' (LLLFFF = ELD username). Returns [UPPER(key) => [at, loc, src, sp, ign, mins, unit, drv]].
 */
function gps_latest(PDO $pdo, array $keys, string $col = 'VehicleNumber', int $days = 2): array {
    if (!in_array($col, ['VehicleNumber', 'DriverIDAlpha'], true)) return [];
    $keys = array_values(array_unique(array_filter(array_map(function ($k) { return trim((string)$k); }, $keys), function ($k) { return $k !== '' && strlen($k) <= 20; })));
    require_once __DIR__ . '/../telematics/_places.php';   // the same place naming as the Telematics reports (a record's Name by position)
    $out = [];
    try {
        foreach (array_chunk($keys, 60) as $chunk) {
            $vals = implode(',', array_map(function ($k) use ($pdo) { return '(' . $pdo->quote($k) . ')'; }, $chunk));
            $sql = "SELECT u.k AS k, CONVERT(varchar(19), x.GPSDateTime, 120) AS at, x.Location AS loc, x.Latitude AS la, x.Longitude AS lo, x.LocationSource AS src, x.GPSSpeed AS sp, x.Ignition AS ign,
                           DATEDIFF(MINUTE, x.GPSDateTime, GETDATE()) AS mins, x.VehicleNumber AS unit, x.DriverIDAlpha AS drv
                    FROM (VALUES $vals) AS u(k)
                    CROSS APPLY (SELECT TOP 1 g.GPSDateTime, g.Location, g.Latitude, g.Longitude, g.LocationSource, g.GPSSpeed, g.Ignition, g.VehicleNumber, g.DriverIDAlpha
                                 FROM dbo.vGPSPosition g WHERE g.$col = u.k AND g.GPSDateTime >= DATEADD(day, -$days, GETDATE()) ORDER BY g.GPSDateTime DESC) AS x";
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[strtoupper(trim((string)$r['k']))] = ['at' => (string)$r['at'], 'loc' => ping_place_label(trim((string)$r['loc']), $r['la'], $r['lo']), 'src' => (string)$r['src'], 'sp' => $r['sp'] === null ? null : (int)$r['sp'],
                    'ign' => (string)$r['ign'], 'mins' => $r['mins'] === null ? null : (int)$r['mins'], 'unit' => trim((string)$r['unit']), 'drv' => trim((string)$r['drv'])];
            }
        }
    } catch (Throwable $e) { error_log('gps_latest: ' . $e->getMessage()); return []; }
    return $out;
}
