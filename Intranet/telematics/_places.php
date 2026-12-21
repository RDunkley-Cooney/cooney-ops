<?php
/**
 * ping_place_label($text) -- the name the Locations page shows for a GPS place text.
 * Yards: a ping whose place text contains the yard's GPS place name (dbo.Places) shows the yard's name.
 * Customers: a ping whose place text contains the customer's GPS place name (dbo.GpsLocationXref) shows its Show-as name, when one is set.
 * With a position (lat, lon) a ping inside a place's radius shows the place's Name first, even when its ping text names some other geofence: yards and terminals, then every customer and origin on the Locations page
 * (Show-as name, else the TMW name; override position, else the address geocode; its radius, 250 m unless set). The closest place wins.
 * Anything that matches nothing is returned unchanged. The lists are read once per request; on any error the text is returned unchanged.
 */
/**
 * places_customer_index() -- every customer and origin the Locations page lists, with the Name it shows and its position: [id => [tmwName, lat, lon]].
 * The orders + address geocodes are slow to read, so this part is kept in a temp file for an hour. The Show-as name, override position and radius are read live (places_xref_rows()).
 */
function places_customer_index() {
    static $idx = null;
    if ($idx !== null) return $idx;
    $f = sys_get_temp_dir() . '/intranet_places_customer_index.json';
    if (is_file($f) && filemtime($f) > time() - 3600) { $c = json_decode((string)@file_get_contents($f), true); if (is_array($c)) return $idx = $c; }
    $idx = [];
    try {
        require_once __DIR__ . '/../customer-summary/lib.php';
        [$db, $schema, ] = cs_split_table(cs_orders_table());
        $pre = ($db ? "[$db]." : '') . "[$schema].";
        $cache = cs_effective_geocode_cache();
        foreach (['Consignee', 'Shipper'] as $pf) {
            $q = get_pdo()->query("SELECT Id, Nm, Street, City, Prov, Postal FROM (
                    SELECT LTRIM(RTRIM([{$pf} ID])) AS Id, [{$pf}] AS Nm, [{$pf} Street Address] AS Street, [{$pf} City] AS City, [{$pf} Province] AS Prov, [{$pf} Postal] AS Postal,
                           ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM([{$pf} ID])) ORDER BY [Delivery Date Only] DESC) AS rn
                    FROM {$pre}[OrdersReporting] WHERE [Order Status] = 'CMP' AND [Delivery Date Only] >= DATEADD(month, -12, GETDATE()) AND [{$pf} ID] IS NOT NULL) x WHERE rn = 1");
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $k = trim((string)$a['Id']); if ($k === '' || isset($idx[$k])) continue;
                $g = $cache[cs_build_geocode_query($a['Street'], $a['City'], $a['Prov'], $a['Postal'])] ?? null;
                $idx[$k] = [trim((string)$a['Nm']), $g ? (float)$g['lat'] : null, $g ? (float)$g['lon'] : null];
            }
        }
        @file_put_contents($f, json_encode($idx, JSON_INVALID_UTF8_SUBSTITUTE));
    } catch (Throwable $e) { error_log('telematics/_places.php customer index: ' . $e->getMessage()); }
    return $idx;
}

function ping_place_label($text, $lat = null, $lon = null) {
    static $needles = null, $yards = null;
    $text = trim((string)$text);
    if ($yards === null) {   // company yards and terminals with a position: a ping inside one is at that yard whatever its place text says (an old or second geofence name such as LAFARGE)
        $yards = [];
        try { foreach (get_pdo()->query("SELECT Name, Latitude, Longitude, RadiusM FROM dbo.Places WHERE Active = 1 AND PlaceType IN ('Yard', 'Terminal') AND Latitude IS NOT NULL AND Longitude IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $y) $yards[] = [trim((string)$y['Name']), (float)$y['Latitude'], (float)$y['Longitude'], max(50.0, (float)($y['RadiusM'] ?: 250)), 1]; } catch (Throwable $e) { error_log('telematics/_places.php yards: ' . $e->getMessage()); }
        // every customer and origin on the Locations page: the Name it shows there (Show-as, else the TMW name) at its position (override, else the address geocode), within its radius (250 m unless set)
        try {
            $cx = places_customer_index(); $seen = [];
            foreach (get_pdo()->query("SELECT LTRIM(RTRIM(ConsigneeID)) AS Id, DisplayName, OverrideLat, OverrideLon, MatchRadiusM FROM dbo.GpsLocationXref")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $k = (string)$x['Id']; $seen[$k] = 1; $c = $cx[$k] ?? null;
                $nm = trim((string)$x['DisplayName']); if ($nm === '' && $c) $nm = $c[0];
                $la = $x['OverrideLat'] !== null ? (float)$x['OverrideLat'] : ($c ? $c[1] : null); $lo = $x['OverrideLon'] !== null ? (float)$x['OverrideLon'] : ($c ? $c[2] : null);
                if ($nm !== '' && $la !== null && $lo !== null) $yards[] = [$nm, $la, $lo, max(50.0, (float)($x['MatchRadiusM'] ?: 250)), 0];
            }
            foreach ($cx as $k => $c) if (!isset($seen[$k]) && $c[0] !== '' && $c[1] !== null) $yards[] = [$c[0], $c[1], $c[2], 250.0, 0];
        } catch (Throwable $e) { error_log('telematics/_places.php customer positions: ' . $e->getMessage()); }
    }
    if ($lat !== null && $lat !== '' && $lon !== null && $lon !== '' && $yards) {
        $la = (float)$lat; $lo = (float)$lon; $best = null; $bd = 1e12; $bt = 9;
        foreach ($yards as $y) {
            if (abs($la - $y[1]) > 0.02 || abs($lo - $y[2]) > 0.03) continue;   // far outside any radius: skip the trig
            $dl = deg2rad($la - $y[1]); $dn = deg2rad($lo - $y[2]);
            $a = sin($dl / 2) ** 2 + cos(deg2rad($la)) * cos(deg2rad($y[1])) * sin($dn / 2) ** 2;
            $m = 2 * 6371000 * asin(min(1, sqrt($a)));
            if ($m <= $y[3] && ($y[4] < $bt || ($y[4] === $bt && $m < $bd))) { $bt = $y[4]; $bd = $m; $best = $y[0]; }   // a customer / origin record beats a yard record at the same spot; otherwise the closest
        }
        if ($best !== null) return $best;
    }
    if ($text === '') return $text;
    if ($needles === null) {
        $needles = [];
        try {
            $pdo = get_pdo();
            foreach ($pdo->query("SELECT Name AS d, GeofenceName AS g FROM dbo.Places WHERE Active = 1 AND ISNULL(GeofenceName, '') <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) $needles[] = [strtoupper(trim((string)$r['g'])), trim((string)$r['d'])];
            foreach ($pdo->query("SELECT DisplayName AS d, GeofenceName AS g FROM dbo.GpsLocationXref WHERE ISNULL(DisplayName, '') <> '' AND ISNULL(GeofenceName, '') <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) $needles[] = [strtoupper(trim((string)$r['g'])), trim((string)$r['d'])];
            $needles = array_values(array_filter($needles, function ($n) { return strlen($n[0]) >= 5 && $n[1] !== ''; }));
            usort($needles, function ($a, $b) { return strlen($b[0]) <=> strlen($a[0]); });   // longest place name first
        } catch (Throwable $e) { error_log('telematics/_places.php: ' . $e->getMessage()); $needles = []; }
    }
    $u = strtoupper($text);
    foreach ($needles as $n) if (strpos($u, $n[0]) !== false) return $n[1];
    return $text;
}
