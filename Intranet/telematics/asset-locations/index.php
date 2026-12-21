<?php
/**
 * Asset Locations (was Yard Check) -- every Active tractor and trailer with where it is now.
 *   Tractor  its latest Platform Science GPS ping (dbo.vGPSPosition, last 7 days); the ELD position is the fallback
 *   Hooked   a trailer on a started TMW leg: it is where its tractor is now. A tractor on a started leg shows the trailer it has.
 *   Dropped  a trailer not on a started leg: where its last tractor was (GPS ping within 3 hours of the end of the trailer's last finished leg)
 * The Yard column names the company yard (Locations page, dbo.Places) a position falls in; the Yard filter lists the yards, All shows everything. Read-only.
 */
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../_places.php';
require_page_access('telematics-yard-check');

$unitKey = function ($v) { return preg_replace('/(?<=\d)(TK|T)$/', '', strtoupper(trim((string)$v))); };
$dist = function ($la1, $lo1, $la2, $lo2) {
    $r = 6371000; $p1 = deg2rad($la1); $p2 = deg2rad($la2); $dp = $p2 - $p1; $dl = deg2rad($lo2 - $lo1);
    $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
};
$has = function ($hay, $needle) { $needle = trim((string)$needle); return $needle !== '' && stripos((string)$hay, $needle) !== false; };

$errors = []; $yards = []; $rows = []; $stats = ['tractors' => 0, 'trailers' => 0, 'gpsAsOf' => ''];
try {
    $pdo = get_pdo();
    $hasTid = (bool)$pdo->query("SELECT COL_LENGTH('dbo.Places', 'TmwCompanyID')")->fetchColumn();   // sql/158: each yard's TMW company ID
    $yards = $pdo->query("SELECT PlaceID AS id, Name AS name, Latitude AS lat, Longitude AS lon, RadiusM AS radius, GeofenceName AS gps, " . ($hasTid ? "TmwCompanyID" : "CAST(NULL AS varchar(20))") . " AS tid FROM dbo.Places WHERE Active = 1 AND PlaceType IN ('Yard', 'Terminal') ORDER BY Name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[] = 'The yard list could not be read (run sql/147_Create-Places-Locations-AppPage.sql): ' . safe_err($e); }

{
    $gpsYard = function ($lat, $lon, $loc) use ($yards, $dist, $has) {
        foreach ($yards as $y) {
            if ($y['lat'] !== null && $y['lon'] !== null && $lat !== null && $lon !== null && $dist((float)$lat, (float)$lon, (float)$y['lat'], (float)$y['lon']) <= ($y['radius'] ? (int)$y['radius'] : 300)) return $y['name'];
            if ($has($loc, $y['gps'])) return $y['name'];
        }
        return null;
    };

    // Units: every Active tractor and trailer
    $units = [];
    try {
        $hasDom = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn();
        // the column holding the equipment type (Daycab / Bunk for tractors), found by name: the first of these that the table has
        $typeCol = function ($table) use ($pdo) {
            $have = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = '$table'")->fetchAll(PDO::FETCH_COLUMN);
            $map = []; foreach ($have as $c) $map[strtolower(str_replace([' ', '_'], '', $c))] = $c;
            foreach (['type', 'vehicletype', 'assettype', 'equipmenttype', 'trailertype', 'cabtype', 'tractortype', 'cab', 'sleeper', 'class', 'category', 'style'] as $w) if (isset($map[$w])) return '[' . str_replace(']', ']]', $map[$w]) . ']';
            return null;
        };
        $vtc = $typeCol('VehicleAssetInfo'); $ttc = $typeCol('TrailerAssetInfo');
        foreach ($pdo->query("SELECT LTRIM(RTRIM(Number)) AS n" . ($hasDom ? ", Domicile AS d" : ", NULL AS d") . ", " . ($vtc ?: "NULL") . " AS vt FROM dbo.VehicleAssetInfo WHERE ISNULL(Active, 1) <> 0 AND Number IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $u) if ($u['n'] !== '') $units[] = ['n' => $u['n'], 't' => 'Tractor', 'd' => trim((string)$u['d']), 'vt' => trim((string)$u['vt'])];
        foreach ($pdo->query("SELECT LTRIM(RTRIM(Number)) AS n, " . ($ttc ?: "NULL") . " AS vt FROM dbo.TrailerAssetInfo WHERE ISNULL(Active, 1) <> 0 AND Number IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $u) if ($u['n'] !== '') $units[] = ['n' => $u['n'], 't' => 'Trailer', 'd' => '', 'vt' => trim((string)$u['vt'])];
    } catch (Throwable $e) { $errors[] = 'The asset lists could not be read: ' . safe_err($e); }

    // Latest GPS ping per tractor (last 7 days)
    $gps = [];
    try {
        foreach ($pdo->query("SELECT VehicleNumber AS u, Latitude AS la, Longitude AS lo, Location AS loc, GPSSpeed AS sp, CONVERT(varchar(19), GPSDateTime, 120) AS t
            FROM (SELECT VehicleNumber, Latitude, Longitude, Location, GPSSpeed, GPSDateTime, ROW_NUMBER() OVER (PARTITION BY VehicleNumber ORDER BY GPSDateTime DESC) AS rn
                  FROM dbo.vGPSPosition WHERE GPSDateTime >= DATEADD(day, -7, GETDATE()) AND VehicleNumber IS NOT NULL AND VehicleNumber <> '') x WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $gps[$unitKey($g['u'])] = $g; if ($g['t'] > $stats['gpsAsOf']) $stats['gpsAsOf'] = $g['t'];
        }
    } catch (Throwable $e) { $errors[] = 'GPS pings could not be read: ' . safe_err($e); }

    // ELD: a tractor's newest logged position, used only when it has no GPS ping in the last 7 days
    $eld = [];
    try {
        if ($pdo->query("SELECT OBJECT_ID('dbo.vPSDriverLog', 'V')")->fetchColumn()) {
            foreach ($pdo->query("SELECT PowerUnit AS u, Latitude AS la, Longitude AS lo, CONVERT(varchar(19), EffectiveAtLocal, 120) AS t, City AS city, StateCode AS pr
                FROM (SELECT PowerUnit, Latitude, Longitude, EffectiveAtLocal, City, StateCode, ROW_NUMBER() OVER (PARTITION BY PowerUnit ORDER BY EffectiveAtLocal DESC) AS rn
                      FROM dbo.vPSDriverLog WHERE EffectiveAtLocal >= DATEADD(day, -14, GETDATE()) AND PowerUnit IS NOT NULL AND PowerUnit <> '' AND Latitude IS NOT NULL AND Longitude IS NOT NULL) x WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC) as $e) $eld[$unitKey($e['u'])] = $e;
        }
    } catch (Throwable $e) { $errors[] = 'ELD data could not be read: ' . safe_err($e); }

    // TMW: started legs = hooked (a leg marked STD whose end time has already passed is treated as completed) (tractor with trailer); last finished leg per unit = where a trailer was last dropped, and by which tractor
    // Second trailer on a leg (pups / doubles): find the TMW column holding it, if dbo.OrderLegs has one
    $t2 = "'' AS [Trailer2]";
    try {
        $c2 = $pdo->query("SELECT TOP 1 COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'OrderLegs' AND REPLACE(REPLACE(COLUMN_NAME, ' ', ''), '_', '') IN ('Trailer2', 'SecondTrailer', 'Trailer2ID') ORDER BY CASE WHEN REPLACE(COLUMN_NAME, ' ', '') = 'Trailer2' THEN 0 ELSE 1 END")->fetchColumn();
        if ($c2) $t2 = '[' . str_replace(']', ']]', $c2) . '] AS [Trailer2]';
    } catch (Throwable $e) { /* single trailer only */ }
    $std = []; $stdEnd = []; $stdDue = []; $last = []; $trailerTractor = []; $tractorTrailer = [];
    try {
        foreach ($pdo->query("SELECT [Tractor], [Trailer], $t2, [Order Number] AS o, [End Company] AS ec, CONVERT(varchar(19), [Leg End], 120) AS le FROM dbo.OrderLegs WHERE [Status] = 'STD' AND ([Leg End] IS NULL OR [Leg End] > GETDATE()) AND [Leg Start] >= DATEADD(DAY, -14, GETDATE())")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $tr = trim((string)$l['Tractor']); $tl = trim((string)$l['Trailer']); $tl2 = trim((string)$l['Trailer2']);
            if ($tl2 !== '') { $k2 = $unitKey($tl2); $std['Trailer|' . $k2] = $l['o']; $stdEnd['Trailer|' . $k2] = $l['ec']; $stdDue['Trailer|' . $k2] = $l['le']; if ($tr !== '' && !isset($trailerTractor[$k2])) $trailerTractor[$k2] = $tr; }
            if ($tr !== '') { $std['Tractor|' . $unitKey($tr)] = $l['o']; $stdEnd['Tractor|' . $unitKey($tr)] = $l['ec']; $stdDue['Tractor|' . $unitKey($tr)] = $l['le']; if ($tl !== '' && !isset($tractorTrailer[$unitKey($tr)])) $tractorTrailer[$unitKey($tr)] = $tl; }
            if ($tl !== '') { $std['Trailer|' . $unitKey($tl)] = $l['o']; $stdEnd['Trailer|' . $unitKey($tl)] = $l['ec']; $stdDue['Trailer|' . $unitKey($tl)] = $l['le']; if ($tr !== '' && !isset($trailerTractor[$unitKey($tl)])) $trailerTractor[$unitKey($tl)] = $tr; }
        }
        foreach ($pdo->query("SELECT [Tractor], [Trailer], $t2, [Order Number] AS o, [End Company] AS co, [End Province] AS pr, CONVERT(varchar(16), COALESCE([Leg End], [Leg Start]), 120) AS t
            FROM dbo.OrderLegs WHERE ([Status] <> 'STD' OR [Leg End] <= GETDATE()) AND [Leg Start] <= GETDATE() AND COALESCE([Leg End], [Leg Start]) >= DATEADD(DAY, -60, GETDATE()) ORDER BY COALESCE([Leg End], [Leg Start]) DESC")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            foreach (['Tractor' => 'Tractor', 'Trailer' => 'Trailer', 'Trailer2' => 'Trailer'] as $c => $pfx) { $v = trim((string)$l[$c]); if ($v !== '' && !isset($last[$pfx . '|' . $unitKey($v)])) $last[$pfx . '|' . $unitKey($v)] = $l; }
        }
    } catch (Throwable $e) { $errors[] = 'TMW legs (dbo.OrderLegs) could not be read: ' . safe_err($e); }

    // Days idle: each tractor's, trailer's and driver's latest FINISHED TMW leg over the last year (the 60-day list above is too short for units parked for months)
    $idleLeg = ['Tractor' => [], 'Trailer' => [], 'Driver' => [], 'DriverId' => []];
    $nameKey = function ($n) { $w = preg_split('/[^A-Z0-9]+/', strtoupper((string)$n), -1, PREG_SPLIT_NO_EMPTY); sort($w); return implode(' ', $w); };   // "Last, First" and "First Last" give the same key
    try {
        foreach (['Tractor' => '[Tractor]', 'Trailer' => '[Trailer]', 'Driver' => '[Driver Name]'] as $kind => $col) {
            foreach ($pdo->query("SELECT k, did, co, cid, pr, o, t FROM (SELECT LTRIM(RTRIM($col)) AS k, " . ($kind === 'Driver' ? "LTRIM(RTRIM([Driver ID]))" : "''") . " AS did, [End Company] AS co, LTRIM(RTRIM([End Company ID])) AS cid, [End Province] AS pr, [Order Number] AS o, CONVERT(varchar(16), COALESCE([Leg End], [Leg Start]), 120) AS t,
                        ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM($col)) ORDER BY COALESCE([Leg End], [Leg Start]) DESC) AS rn
                    FROM dbo.OrderLegs WHERE $col IS NOT NULL AND LTRIM(RTRIM($col)) <> '' AND ([Status] <> 'STD' OR [Leg End] <= GETDATE()) AND [Leg Start] <= GETDATE() AND COALESCE([Leg End], [Leg Start]) >= DATEADD(DAY, -400, GETDATE())) x WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC) as $l) {
                if ($kind === 'Driver') { $w = preg_split('/[^A-Z0-9]+/', strtoupper((string)$l['k']), -1, PREG_SPLIT_NO_EMPTY); if ($w) { foreach ($w as $x) $idleLeg['Driver'][$x][] = [$w, $l]; $di = strtoupper((string)$l['did']); if ($di !== '' && (!isset($idleLeg['DriverId'][$di]) || strcmp((string)$l['t'], (string)$idleLeg['DriverId'][$di]['t']) > 0)) $idleLeg['DriverId'][$di] = $l; } }   // TMW holds "THEODORE  (TED) BOLDRICK": filed under the last word, with the other words kept for the first-name check
                else $idleLeg[$kind][$unitKey($l['k'])] = $l;
            }
        }
    } catch (Throwable $e) { $errors[] = 'Days idle could not be worked out: ' . safe_err($e); }
    $idleOf = function ($kind, $key, $onLeg, $pnet = '') use ($idleLeg) {   // [days, leg] ; days null when on a started leg or no finished leg in a year
        if ($onLeg) return [null, null, false];
        $l = null;
        if ($kind === 'Driver' && $pnet !== '' && isset($idleLeg['DriverId'][strtoupper(trim((string)$pnet))])) $l = $idleLeg['DriverId'][strtoupper(trim((string)$pnet))];   // PNet ID = TMW driver ID: exact match first
        elseif ($kind === 'Driver') {   // no ID match, so by name: $key = "Last, First" from the ELD; TMW's name may carry a legal first name and a nickname, so the ELD first name has to match any one of them
            $p = explode(',', (string)$key, 2);
            $lw = preg_split('/[^A-Z0-9]+/', strtoupper($p[0]), -1, PREG_SPLIT_NO_EMPTY); $fw = preg_split('/[^A-Z0-9]+/', strtoupper($p[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            $di = strtoupper(substr(implode('', $lw), 0, 3) . substr(implode('', array_slice($fw, 0, 1)), 0, 3));   // usual TMW driver ID shape (BOLTED, PARRAN); not reliable alone (SINGU1, SINGU2, numbers)
            $best = null; $bestScore = 0;
            foreach ($idleLeg['Driver'][end($lw) ?: ''] ?? [] as $c) {
                if (array_diff($lw, $c[0])) continue;   // every word of the ELD last name must be in the TMW name, in any order
                $score = 1;   // last name matches
                $first = array_values(array_diff($c[0], $lw));
                foreach ($fw as $f) foreach ($first as $w) if ($w === $f || (strlen($f) >= 3 && strpos($w, $f) === 0) || (strlen($w) >= 3 && strpos($f, $w) === 0)) $score = max($score, 3);   // first name or nickname matches
                if ($score < 3 && $di !== '' && strpos(strtoupper((string)$c[1]['did']), $di) === 0) $score = 2;   // else the ID shape matches
                if ($score >= 2 && ($score > $bestScore || ($score === $bestScore && strcmp((string)$c[1]['t'], (string)$best['t']) > 0))) { $best = $c[1]; $bestScore = $score; }
            }
            $l = $best;
        } else $l = $idleLeg[$kind][$key] ?? null;
        if (!$l) return [null, null, true];
        return [max(0, (int)floor((time() - strtotime((string)$l['t'])) / 86400)), $l, false];
    };

    // Last driver per tractor and trailer: the driver on the most recent TMW leg that has started (shown when hovering the asset number)
    $lastDrv = ['Tractor' => [], 'Trailer' => []];
    try {
        foreach (['Tractor' => '[Tractor]', 'Trailer' => '[Trailer]'] as $kind => $col) {
            foreach ($pdo->query("SELECT k, d, t FROM (SELECT LTRIM(RTRIM($col)) AS k, LTRIM(RTRIM([Driver Name])) AS d, CONVERT(varchar(16), COALESCE([Leg End], [Leg Start]), 120) AS t,
                        ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM($col)) ORDER BY [Leg Start] DESC) AS rn
                    FROM dbo.OrderLegs WHERE $col IS NOT NULL AND LTRIM(RTRIM($col)) <> '' AND [Driver Name] IS NOT NULL AND LTRIM(RTRIM([Driver Name])) <> '' AND [Leg Start] <= GETDATE() AND [Leg Start] >= DATEADD(DAY, -400, GETDATE())) x WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $lastDrv[$kind][$unitKey($l['k'])] = 'Last driver: ' . preg_replace('/\s+/', ' ', trim((string)$l['d'])) . ($l['t'] ? ' (' . substr((string)$l['t'], 0, 10) . ')' : '');
            }
        }
    } catch (Throwable $e) { $errors[] = 'Last driver could not be read: ' . safe_err($e); }

    // Dropped trailers: the dropping tractor's GPS ping nearest before the end of that trailer's last finished leg (one batched lookup)
    $drop = [];
    try {
        $pairs = [];
        foreach ($units as $u) {
            if ($u['t'] !== 'Trailer') continue;
            $k = $unitKey($u['n']);
            if (isset($std['Trailer|' . $k]) || empty($last['Trailer|' . $k])) continue;
            $l = $last['Trailer|' . $k]; $tr = trim((string)$l['Tractor']);
            if ($tr === '' || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', (string)$l['t'])) continue;
            $tk = $unitKey($tr);
            $pairs[] = '(' . $pdo->quote($k) . ', ' . $pdo->quote($tk) . ', ' . $pdo->quote($tk . 'T') . ', ' . $pdo->quote($tr) . ', ' . $pdo->quote($l['t'] . ':00') . ')';
        }
        foreach (array_chunk($pairs, 80) as $chunk) {
            foreach ($pdo->query("SELECT p.k, g.la, g.lo, g.loc, g.t FROM (VALUES " . implode(',', $chunk) . ") AS p(k, u, u2, u3, t)
                CROSS APPLY (SELECT TOP 1 v.Latitude AS la, v.Longitude AS lo, v.Location AS loc, CONVERT(varchar(19), v.GPSDateTime, 120) AS t FROM dbo.vGPSPosition v
                             WHERE v.VehicleNumber IN (p.u, p.u2, p.u3) AND v.GPSDateTime <= DATEADD(hour, 3, CAST(p.t AS datetime)) AND v.GPSDateTime >= DATEADD(hour, -3, CAST(p.t AS datetime)) AND v.Latitude IS NOT NULL
                             ORDER BY ABS(DATEDIFF(second, v.GPSDateTime, CAST(p.t AS datetime))) ASC) g")->fetchAll(PDO::FETCH_ASSOC) as $d) $drop[$d['k']] = $d;
        }
    } catch (Throwable $e) { $errors[] = 'Where dropped trailers were left could not be looked up: ' . safe_err($e); }

    // A yard from a TMW company name: the yard's TMW company ID, otherwise a Cooney company whose name holds the yard's name
    // TMW company name -> company ID, from the end companies on recent legs (only when dbo.OrderLegs has an End Company ID column; a name that carries two IDs is skipped)
    $coId = [];
    try {
        $ce = $pdo->query("SELECT TOP 1 COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'OrderLegs' AND REPLACE(REPLACE(COLUMN_NAME, ' ', ''), '_', '') IN ('EndCompanyID', 'EndCompanyCode', 'EndCompanyId')")->fetchColumn();
        if ($ce && array_filter(array_column($yards, 'tid'))) {
            $cq = '[' . str_replace(']', ']]', $ce) . ']';
            foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM([End Company])) AS n, LTRIM(RTRIM($cq)) AS i FROM dbo.OrderLegs WHERE [Leg Start] >= DATEADD(DAY, -400, GETDATE()) AND [End Company] IS NOT NULL AND $cq IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $kn = strtoupper((string)$x['n']);
                if (isset($coId[$kn]) && $coId[$kn] !== strtoupper((string)$x['i'])) $coId[$kn] = ''; else $coId[$kn] = strtoupper((string)$x['i']);
            }
        }
    } catch (Throwable $e) { /* ID matching off: the TMW company text is used */ }
    $yardById = function ($id) use ($yards) { $id = strtoupper(trim((string)$id)); if ($id !== '') foreach ($yards as $y) { if (strtoupper(trim((string)$y['tid'])) === $id) return $y['name']; } return null; };   // a yard from a TMW company ID
    $tmwYard = function ($co) use ($yards, $has, $coId) {
        $cid = $coId[strtoupper(trim((string)$co))] ?? '';
        if ($cid !== '') foreach ($yards as $y) { if (strtoupper(trim((string)$y['tid'])) === $cid) return $y['name']; }
        foreach ($yards as $y) { if ($has($co, 'cooney') && $has($co, $y['name'])) return $y['name']; }
        foreach ($yards as $y) { $short = trim(preg_replace('/\b(yard|terminal|depot|shop)\b/i', '', (string)$y['name'])); if (strlen($short) >= 4 && $has($co, 'cooney') && $has($co, $short)) return $y['name']; }
        return null;
    };
    // The names the Locations page shows (its "Show as" names) in place of the TMW company names, found through the customer ID
    $showAs = []; $showAsNP = []; $showAsN = []; $dnById = [];   // by company name + province (two customers can share a TMW name, e.g. LEHIGH in Picton and in Rochester); the name alone is used only when every record with that name has the same Show-as name
    try {
        foreach ($pdo->query("SELECT DISTINCT UPPER(LTRIM(RTRIM(t.n))) AS n, UPPER(LTRIM(RTRIM(ISNULL(t.pv, '')))) AS pv, t.dn FROM (
                SELECT o.[Consignee] AS n, o.[Consignee Province] AS pv, x.DisplayName AS dn FROM dbo.GpsLocationXref x JOIN dbo.OrdersReporting o ON LTRIM(RTRIM(o.[Consignee ID])) = LTRIM(RTRIM(x.ConsigneeID)) WHERE ISNULL(x.DisplayName, '') <> ''
                UNION ALL
                SELECT o.[Shipper], o.[Shipper Province], x.DisplayName FROM dbo.GpsLocationXref x JOIN dbo.OrdersReporting o ON LTRIM(RTRIM(o.[Shipper ID])) = LTRIM(RTRIM(x.ConsigneeID)) WHERE ISNULL(x.DisplayName, '') <> '') t")->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $n = (string)$x['n']; if ($n === '') continue; $dn = trim((string)$x['dn']);
            $showAsNP[$n . '|' . $x['pv']] = $dn; $showAsN[$n][$dn] = 1;
        }
        foreach ($showAsN as $n => $set) if (count($set) === 1) $showAs[$n] = (string)array_key_first($set);
        foreach ($pdo->query("SELECT LTRIM(RTRIM(ConsigneeID)) AS id, DisplayName AS dn FROM dbo.GpsLocationXref WHERE ISNULL(DisplayName, '') <> ''")->fetchAll(PDO::FETCH_ASSOC) as $x) $dnById[(string)$x['id']] = trim((string)$x['dn']);
    } catch (Throwable $e) { $errors[] = 'The Locations names could not be read, so TMW company names are shown: ' . safe_err($e); }
    // A TMW company that is one of our yards shows the yard's Locations name; other customers show their Show-as name
    // $ord: the leg's order number. The customer is then found by ID (the order's consignee or shipper whose name is this company), which cannot confuse two customers with the same name in different cities.
    $shown = function ($name, $prov = '', $ord = '') use ($showAs, $showAsNP, $tmwYard, &$ordInfo, $dnById) {
        $n = strtoupper(trim((string)$name));
        $oi0 = $ord !== '' ? ($ordInfo[$ord] ?? null) : null;
        if ($oi0) foreach ([['co', 'cid'], ['sh', 'sid']] as $pr) if (strtoupper(trim((string)$oi0[$pr[0]])) === $n) return $dnById[(string)$oi0[$pr[1]]] ?? $tmwYard($name);   // found by customer ID: its own Show-as name, never another customer's
        $k = $n . '|' . strtoupper(trim((string)$prov)); return $showAsNP[$k] ?? $showAs[$n] ?? $tmwYard($name);
    };
    // Started orders: who it was picked up from, when it left there, and who it is going to (dbo.OrdersReporting)
    $ordInfo = []; $ordDue = [];
    try {
        $ords = [];
        foreach ($std as $o) { $o = trim((string)$o); if ($o !== '') $ords[$o] = $pdo->quote($o); }
        foreach ($last as $lg0) { $o = trim((string)($lg0['o'] ?? '')); if ($o !== '') $ords[$o] = $pdo->quote($o); }   // the last finished leg's order too, to find its customer ID
        foreach (array_chunk(array_values($ords), 200) as $chunk) {
            foreach ($pdo->query("SELECT LTRIM(RTRIM(o.[Order Number])) AS o, LTRIM(RTRIM(o.[Shipper ID])) AS sid, LTRIM(RTRIM(o.[Consignee ID])) AS cid, o.[Shipper] AS sh, o.[Shipper City] AS shc, o.[Shipper Province] AS shp, o.[Consignee] AS co, o.[Consignee City] AS cc, o.[Consignee Province] AS cp,
                    CONVERT(varchar(16), o.[Pickup Departure], 120) AS pd
                FROM dbo.OrdersReporting o WHERE LTRIM(RTRIM(o.[Order Number])) IN (" . implode(',', $chunk) . ")")->fetchAll(PDO::FETCH_ASSOC) as $x) $ordInfo[$x['o']] = $x;
        }
        // the delivery is due at the order's last leg end (the current leg may only end at a yard on the way)
        foreach (array_chunk(array_values($ords), 200) as $chunk) {
            foreach ($pdo->query("SELECT LTRIM(RTRIM([Order Number])) AS o, CONVERT(varchar(19), MAX([Leg End]), 120) AS le FROM dbo.OrderLegs WHERE LTRIM(RTRIM([Order Number])) IN (" . implode(',', $chunk) . ") GROUP BY LTRIM(RTRIM([Order Number]))")->fetchAll(PDO::FETCH_ASSOC) as $x) $ordDue[$x['o']] = (string)$x['le'];
        }
    } catch (Throwable $e) { $errors[] = 'Order pickup and delivery details could not be read: ' . safe_err($e); }
    $place = function ($loc, $la, $lo) { $loc = trim((string)$loc); if ($loc !== '') return $loc; return ($la !== null && $lo !== null) ? number_format((float)$la, 4, '.', '') . ', ' . number_format((float)$lo, 4, '.', '') : ''; };
    // "Now" on the same clock as the TMW / GPS times (the database's local time). time() is real UTC while strtotime() reads those local
    // times as UTC, which made every on-time / late figure 5 hours (4 in summer) out.
    $now = time(); try { $nw = strtotime((string)$pdo->query("SELECT CONVERT(varchar(19), GETDATE(), 120)")->fetchColumn()); if ($nw) $now = $nw; } catch (Throwable $e) { /* keep time() */ }
    // On-time estimate: where each started order is going (the consignee's position: the Locations override, else its address geocode) and a simple drive-time estimate from the unit's GPS position
    $destPos = [];
    try {
        $cx = places_customer_index();
        foreach ($cx as $cid => $c) if ($c[1] !== null && $c[2] !== null) $destPos[(string)$cid] = [$c[1], $c[2]];
        foreach ($pdo->query("SELECT LTRIM(RTRIM(ConsigneeID)) AS id, OverrideLat AS la, OverrideLon AS lo FROM dbo.GpsLocationXref WHERE OverrideLat IS NOT NULL AND OverrideLon IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $x) $destPos[(string)$x['id']] = [(float)$x['la'], (float)$x['lo']];
    } catch (Throwable $e) { $errors[] = 'Delivery positions could not be read, so On Time is blank: ' . safe_err($e); }
    $ROAD = 1.25; $KMH = 70; $TIGHT = 30;   // straight line x 1.25 for road distance, 70 km/h average, "tight" when under 30 minutes spare
    $routeJobs = [];
    foreach ($units as $u) {
        $k = $unitKey($u['n']); $isT = $u['t'] === 'Tractor';
        $outOrd = $std[$u['t'] . '|' . $k] ?? null;
        $l = $last[$u['t'] . '|' . $k] ?? null;
        $byTmw = null; $plShow = null; $status = ''; $with = ''; $pl = ''; $at = ''; $basis = ''; $la = null; $lo = null; $speed = null; $ageH = null;
        if ($isT) {
            $with = $tractorTrailer[$k] ?? '';
            if ($with !== '') $status = 'Hooked';
            if (isset($gps[$k])) { $g = $gps[$k]; $la = $g['la']; $lo = $g['lo']; $pl = $place($g['loc'], $la, $lo); $at = $g['t']; $basis = 'GPS'; $speed = $g['sp'] !== null ? (float)$g['sp'] : null; }
            elseif (isset($eld[$k])) { $e = $eld[$k]; $la = $e['la']; $lo = $e['lo']; $pl = trim(trim((string)$e['city']) . ', ' . trim((string)$e['pr']), ', '); if ($pl === '') $pl = $place('', $la, $lo); $at = $e['t']; $basis = 'ELD (no GPS in 7 days)'; }
        } elseif ($outOrd) {
            $status = 'Hooked'; $tr = $trailerTractor[$k] ?? ''; $with = $tr;
            if ($tr !== '' && isset($gps[$unitKey($tr)])) { $g = $gps[$unitKey($tr)]; $la = $g['la']; $lo = $g['lo']; $pl = $place($g['loc'], $la, $lo); $at = $g['t']; $basis = 'Tractor ' . $tr . ' now'; $speed = $g['sp'] !== null ? (float)$g['sp'] : null; }
            else $basis = $tr !== '' ? 'Tractor ' . $tr . ' has no GPS in 7 days' : 'On a started leg, no tractor listed';
        } else {
            $status = 'Dropped';
            if ($l) $with = trim((string)$l['Tractor']);
            if (isset($drop[$k])) { $d = $drop[$k]; $la = $d['la']; $lo = $d['lo']; $pl = $place($d['loc'], $la, $lo); $at = $d['t']; $basis = 'Dropped by tractor ' . $with; }
            elseif ($l) {
                $pl = trim((string)$l['co']) . (trim((string)$l['pr']) !== '' ? ', ' . trim((string)$l['pr']) : ''); $at = (string)$l['t'];
                $basis = 'TMW last stop (no tractor GPS within 3 hours of the drop)'; $byTmw = $tmwYard($l['co']); $plShow = $shown($l['co'], $l['pr'], trim((string)$l['o']));   // the record's Name, as on Locations
            }
            else $basis = 'No TMW leg in 60 days';
        }
        $yard = $byTmw ?: (($la !== null && $lo !== null || $pl !== '') ? ($gpsYard($la, $lo, $pl) ?: '') : '');
        if ($at !== '' && $basis !== '' && ($isT || $outOrd)) $ageH = max(0, (int)round(($now - strtotime($at)) / 3600));
        $note = '';
        $due = (string)($stdDue[$u['t'] . '|' . $k] ?? '');
        if ($yard !== '' && $outOrd && $due !== '' && substr($due, 0, 10) > date('Y-m-d')) $note = '';   // loaded in the yard overnight for a delivery on a later day: nothing to flag
        elseif ($yard !== '' && $outOrd) $note = ($tmwYard($stdEnd[$u['t'] . '|' . $k] ?? '') === $yard) ? 'At the yard, arrival not recorded in TMW yet (order ' . trim((string)$outOrd) . ')' : 'In the yard but TMW has it on a started leg (order ' . trim((string)$outOrd) . ')';
        elseif ($ageH !== null && $ageH > 24) $note = 'Position is ' . $ageH . ' hours old';
        $tw = $l ? ($shown($l['co'], $l['pr'], trim((string)$l['o'])) ?? (trim((string)$l['co']) . (trim((string)$l['pr']) !== '' ? ', ' . trim((string)$l['pr']) : ''))) : ''; $twAt = $l ? $l['t'] : ''; $twOrd = $l ? trim((string)$l['o']) : ''; $next = '';
        [$idleDays, $idleLeg1, $idleNone] = $idleOf($u['t'], $k, (bool)$outOrd);
        $idleYard = $idleLeg1 ? $yardById($idleLeg1['cid'] ?? '') : null;
        if ($tw === '' && $idleLeg1) { $tw = $idleYard ?? $shown($idleLeg1['co'], $idleLeg1['pr'], trim((string)$idleLeg1['o'])) ?? (trim((string)$idleLeg1['co']) . (trim((string)$idleLeg1['pr']) !== '' ? ', ' . trim((string)$idleLeg1['pr']) : '')); $twAt = (string)$idleLeg1['t']; $twOrd = trim((string)$idleLeg1['o']); }
        if ($isT && $idleYard !== null && $la === null && $lo === null && $pl === '') { $pl = $idleYard; $at = (string)$idleLeg1['t']; $basis = 'TMW last stop (no GPS or ELD position in 7 days)'; $yard = $idleYard; }   // nothing else says where it is: the yard TMW last had it at
        $oi = $outOrd ? ($ordInfo[trim((string)$outOrd)] ?? null) : null; $ot = ''; $otCls = ''; $otMin = null;
        if ($oi) {
            $cityOf = function ($n, $c, $pv = '', $id = '') use ($shown, $dnById) { $sa = ($id !== '' && isset($dnById[$id])) ? $dnById[$id] : $shown($n, $pv); if ($sa !== null) return $sa; $n = trim((string)$n); $c = trim((string)$c); return $n . ($c !== '' ? ', ' . $c : ''); };
            // the order's pickup is the last stop only when no later finished TMW leg exists for this unit (e.g. a hook at another yard after the pickup)
            if (trim((string)$oi['pd']) !== '' && !($l && (string)$l['t'] > substr((string)$oi['pd'], 0, 16))) { $tw = $cityOf($oi['sh'], $oi['shc'], $oi['shp'], (string)$oi['sid']); $twAt = (string)$oi['pd']; $twOrd = trim((string)$outOrd); }
            $dueFin = (string)($ordDue[trim((string)$outOrd)] ?? ''); if ($dueFin < $due) $dueFin = $due;   // delivery due: the order's last leg end
            $dp = $destPos[(string)$oi['cid']] ?? null;
            if ($dp && $la !== null && $lo !== null && $dueFin !== '' && strtotime($dueFin)) {
                $km = $dist((float)$la, (float)$lo, $dp[0], $dp[1]) / 1000;
                if ($km <= 0.5) { $ot = 'At the delivery'; $otCls = 'ok'; $otMin = 99998; }
                else {
                    $etaMin = (int)round($km * $ROAD / $KMH * 60); $slack = (int)round((strtotime($dueFin) - $now) / 60) - $etaMin;
                    $fmt = function ($m) { $m = abs($m); return $m >= 60 ? intdiv($m, 60) . ' h ' . ($m % 60) . ' m' : $m . ' m'; };
                    $otMin = $slack;
                    if ($slack >= $TIGHT) { $ot = 'On time, ' . $fmt($slack) . ' spare'; $otCls = 'ok'; }
                    elseif ($slack >= 0) { $ot = 'Tight, ' . $fmt($slack) . ' spare'; $otCls = 'tight'; }
                    else { $ot = 'Late by ' . $fmt($slack); $otCls = 'late'; }
                    $ot .= ' (' . round($km) . ' km to go)';
                }
            }
            $next = 'Delivering to ' . $cityOf($oi['co'], $oi['cc'], $oi['cp'], (string)$oi['cid']) . ($dueFin !== '' ? ', due ' . substr($dueFin, 5, 11) : '');
        }
        if ($oi && !empty($dp) && $la !== null && $lo !== null) $routeJobs[count($rows)] = [(float)$la, (float)$lo, (float)$dp[0], (float)$dp[1]];
        $rows[] = ['trk' => $isT ? $u['n'] : $with, 'unit' => $u['n'], 'lastDrv' => $lastDrv[$u['t']][$unitKey($u['n'])] ?? '', 'type' => $u['t'], 'dom' => $u['d'], 'status' => $status, 'with' => $with, 'place' => $plShow ?? ($la !== null ? ping_place_label($pl, $la, $lo) : $pl), 'yard' => $yard, 'at' => $at, 'basis' => $basis, 'lat' => $la !== null && $lo !== null ? (float)$la : null, 'lon' => $la !== null && $lo !== null ? (float)$lo : null,
            'speed' => $speed, 'tmwWhere' => $tw, 'tmwAt' => $twAt, 'tmwOrder' => $twOrd, 'next' => $next, 'ontime' => $ot, 'otCls' => $otCls, 'otMin' => $otMin, 'note' => $note, 'vtype' => (string)($u['vt'] ?? ''), 'idle' => $idleDays, 'idleNone' => $idleNone, 'login' => '', 'route' => '', 'routeCls' => '', 'roadc' => '', 'evs' => [], 'dla' => (!empty($dp) && $oi) ? (float)$dp[0] : null, 'dlo' => (!empty($dp) && $oi) ? (float)$dp[1] : null];
    }
    // Who is logged in to each tractor (Platform Science login feed, dbo.vPSUnitDriverNow)
    try {
        if ($pdo->query("SELECT OBJECT_ID('dbo.vPSUnitDriverNow', 'V')")->fetchColumn()) {
            $lg = [];
            foreach ($pdo->query("SELECT PowerUnit, LoggedIn, DriverFirstName, DriverLastName, LastEventLocal FROM dbo.vPSUnitDriverNow")->fetchAll(PDO::FETCH_ASSOC) as $d) {
                $kk = preg_replace('/(?<=\d)T$/', '', strtoupper(trim((string)$d['PowerUnit'])));
                $nm = trim(trim((string)$d['DriverFirstName']) . ' ' . trim((string)$d['DriverLastName']));
                $ts = $d['LastEventLocal'] ? date('m-d H:i', strtotime((string)$d['LastEventLocal'])) : '';
                $lg[$kk] = $d['LoggedIn'] ? ($nm !== '' ? $nm : 'Logged in') . ($ts !== '' ? ' since ' . $ts : '') : 'Empty' . ($ts !== '' ? ' since ' . $ts : '') . ($nm !== '' ? ' (last: ' . $nm . ')' : '');
            }
            foreach ($rows as &$rw) { if ($rw['type'] === 'Tractor') $rw['login'] = $lg[preg_replace('/(?<=\d)T$/', '', strtoupper(trim((string)$rw['unit'])))] ?? ''; }
            unset($rw);
        }
    } catch (Throwable $e) { /* login feed not available: column stays blank */ }
    // Drivers (Platform Science ELD status, dbo.vPSDriverStatusNow): each driver sits where the truck they are logged in to sits
    try {
        if ($pdo->query("SELECT OBJECT_ID('dbo.vPSDriverStatusNow', 'V')")->fetchColumn()) {
            $byTractor = [];
            foreach ($rows as $i => $rw) if ($rw['type'] === 'Tractor') $byTractor[$unitKey($rw['unit'])] = $i;
            foreach ($pdo->query("SELECT DriverUsername AS u, DriverFirstName AS fn, DriverLastName AS ln, StatusLabel AS lbl, CONVERT(varchar(16), SinceLocal, 120) AS since,
                    PowerUnit AS unit, City AS city, StateCode AS prov FROM dbo.vPSDriverStatusNow")->fetchAll(PDO::FETCH_ASSOC) as $d) {
                if (preg_match('/eld\s*test/i', $d['fn'] . ' ' . $d['ln'] . ' ' . $d['u']) || in_array(strtolower(trim((string)$d['unit'])), ['instinct', 'test'], true)) continue;
                $name = trim(trim((string)$d['ln']) . ', ' . trim((string)$d['fn']), ' ,'); if ($name === '') $name = trim((string)$d['u']);
                $tu = trim((string)$d['unit']); $tk = $tu !== '' ? $unitKey($tu) : '';
                $row = ['trk' => $tu, 'unit' => $name, 'type' => 'Driver', 'dom' => '', 'status' => '', 'with' => $tu, 'duty' => trim((string)$d['lbl']) . ($d['since'] ? ' since ' . substr((string)$d['since'], 5, 11) : ''),
                    'place' => '', 'yard' => '', 'at' => '', 'basis' => '', 'lat' => null, 'lon' => null, 'speed' => null, 'tmwWhere' => '', 'tmwAt' => '', 'tmwOrder' => '', 'next' => '', 'ontime' => '', 'otCls' => '', 'otMin' => null, 'note' => '', 'vtype' => '', 'idle' => null, 'idleNone' => false, 'route' => '', 'routeCls' => '', 'roadc' => '', 'evs' => []];
                $onLeg = false; if ($tk !== '' && isset($byTractor[$tk])) $onLeg = trim((string)$rows[$byTractor[$tk]]['next']) !== '';
                [$row['idle'], , $row['idleNone']] = $idleOf('Driver', $name, $onLeg, (string)$d['u']);
                if ($tk !== '' && isset($byTractor[$tk])) {
                    $t = $rows[$byTractor[$tk]];
                    foreach (['place', 'yard', 'at', 'lat', 'lon', 'speed', 'tmwWhere', 'tmwAt', 'tmwOrder', 'next', 'ontime', 'otCls', 'otMin', 'route', 'routeCls', 'roadc', 'evs', 'dla', 'dlo'] as $f) $row[$f] = $t[$f] ?? null;
                    $row['basis'] = 'In truck ' . $tu . ($t['basis'] !== '' ? ' (' . $t['basis'] . ')' : '');
                } else {
                    $row['place'] = trim(trim((string)$d['city']) . (trim((string)$d['prov']) !== '' ? ', ' . trim((string)$d['prov']) : ''), ' ,');
                    $row['basis'] = $row['place'] !== '' ? 'ELD status city' : '';
                }
                $rows[] = $row;
            }
        }
    } catch (Throwable $e) { $errors[] = 'Drivers could not be read: ' . safe_err($e); }
    // Ontario 511 (dbo.fn_Ontario511*, loaded every 5 minutes): events on the line truck -> delivery, and the road condition where the truck is
    try {
        if ($pdo->query("SELECT OBJECT_ID('dbo.fn_Ontario511EventsNearLine', 'IF')")->fetchColumn()) {
            $st511 = '';
            foreach ($pdo->query("SELECT Feed, MinutesSinceSuccess AS m, IsStale AS s FROM dbo.vOntario511FeedStatus WHERE Feed IN ('event','roadconditions')")->fetchAll(PDO::FETCH_ASSOC) as $f) {
                if ((int)$f['s'] === 1) { $st511 .= ($st511 !== '' ? '; ' : '') . ($f['Feed'] === 'event' ? 'events' : 'road conditions') . ' last updated ' . ($f['m'] === null ? 'a long time' : (int)$f['m'] . ' min') . ' ago'; }
            }
            if ($st511 !== '') $errors[] = 'Ontario 511 data is stale (' . $st511 . '); route and road notes may be out of date.';
            $qe = $pdo->prepare("SELECT TOP 3 A.EventID AS id, A.RoadwayName AS rd, A.DirectionOfTravel AS dr, A.EventType AS et, A.LanesAffected AS ln, A.IsFullClosure AS fc, N.AlongKm AS al
                FROM dbo.fn_Ontario511EventsNearLine(CAST(? AS float), CAST(? AS float), CAST(? AS float), CAST(? AS float), 2) N
                JOIN dbo.vOntario511EventActive A ON A.EventID = N.EventID
                WHERE A.IsCurrent = 1 AND N.AlongKm >= 0 ORDER BY A.IsFullClosure DESC, N.AlongKm");
            $qr = $pdo->prepare("SELECT TOP 1 R.RoadwayName AS rd, R.Condition AS cn, R.Visibility AS vi, R.Drifting AS dr
                FROM dbo.fn_Ontario511RoadConditionNear(CAST(? AS float), CAST(? AS float), 10) N
                JOIN dbo.vOntario511RoadConditionNow R ON R.RoadConditionID = N.RoadConditionID ORDER BY N.DistanceKm");
            $rdCache = [];
            foreach ($rows as $ri => $rw) {
                if ($rw['lat'] === null || $rw['type'] === 'Driver') continue;
                $ck = round($rw['lat'], 2) . ',' . round($rw['lon'], 2);
                if (!array_key_exists($ck, $rdCache)) {
                    $qr->execute([$rw['lat'], $rw['lon']]); $r = $qr->fetch(PDO::FETCH_ASSOC); $qr->closeCursor();
                    $txt = '';
                    if ($r) {
                        $parts = [];
                        foreach (explode(';', (string)$r['cn']) as $c) { $c = trim($c); if ($c !== '' && !preg_match('/^(bare and (dry|wet) road|dry|wet|no report)$/i', $c)) $parts[] = $c; }
                        $vi = trim((string)$r['vi']); if ($vi !== '' && !preg_match('/^(good|no report)$/i', $vi)) $parts[] = 'visibility ' . $vi;
                        $dr = trim((string)$r['dr']); if ($dr !== '' && !preg_match('/^(no|none|no report)$/i', $dr)) $parts[] = 'drifting ' . $dr;
                        if ($parts) $txt = 'Hwy ' . trim((string)$r['rd']) . ': ' . implode(', ', $parts);
                    }
                    $rdCache[$ck] = $txt;
                }
                $rows[$ri]['roadc'] = $rdCache[$ck];
            }
            foreach ($routeJobs as $ri => $j) {
                $rows[$ri]['dla'] = $j[2]; $rows[$ri]['dlo'] = $j[3];
                $dla = $j[2] - $j[0]; $dlo = ($j[3] - $j[1]) * cos(deg2rad($j[0]));
                $want = abs($dla) >= abs($dlo) ? ($dla >= 0 ? 'north' : 'south') : ($dlo >= 0 ? 'east' : 'west');
                $opp = ['north' => 'south', 'south' => 'north', 'east' => 'west', 'west' => 'east'][$want];
                $qe->execute([$j[0], $j[1], $j[2], $j[3]]); $ev = $qe->fetchAll(PDO::FETCH_ASSOC); $qe->closeCursor();
                $out = []; $evs = []; $cls = '';
                foreach ($ev as $e) {
                    $dr = strtolower((string)$e['dr']);
                    if ($dr !== '' && strpos($dr, $opp) === 0) continue;   // the other direction of travel
                    $abbr = ['north' => 'NB', 'south' => 'SB', 'east' => 'EB', 'west' => 'WB'];
                    $d2 = ''; foreach ($abbr as $w => $ab) if (strpos($dr, $w) === 0) $d2 = ' ' . $ab;
                    $road = trim((string)$e['rd']); if ($road !== '' && ctype_digit($road)) $road = 'HWY ' . $road;
                    $what = (int)$e['fc'] === 1 ? 'full closure' : (trim((string)$e['ln']) !== '' ? trim((string)$e['ln']) : trim((string)$e['et']));
                    $out[] = trim($road . $d2) . ', ' . $what . ', ' . round((float)$e['al']) . ' km ahead'; $evs[] = ['id' => (string)$e['id'], 't' => end($out)];
                    if ((int)$e['fc'] === 1) $cls = 'late'; elseif ($cls === '') $cls = 'tight';
                }
                if ($out) { $rows[$ri]['route'] = implode('; ', array_slice($out, 0, 2)) . (count($out) > 2 ? ' (+' . (count($out) - 2) . ' more)' : ''); $rows[$ri]['routeCls'] = $cls; $rows[$ri]['evs'] = array_slice($evs, 0, 2); $rows[$ri]['evMore'] = max(0, count($out) - 2); }
            }
        }
            $bt = []; foreach ($rows as $ri => $rw) if ($rw['type'] === 'Tractor') $bt[$unitKey($rw['unit'])] = $ri;
            foreach ($rows as $ri => $rw) if ($rw['type'] === 'Driver' && trim((string)$rw['with']) !== '' && isset($bt[$unitKey($rw['with'])])) { $t = $rows[$bt[$unitKey($rw['with'])]]; $rows[$ri]['route'] = $t['route']; $rows[$ri]['routeCls'] = $t['routeCls']; $rows[$ri]['roadc'] = $t['roadc']; $rows[$ri]['evs'] = $t['evs']; $rows[$ri]['dla'] = $t['dla'] ?? null; $rows[$ri]['dlo'] = $t['dlo'] ?? null; $rows[$ri]['evMore'] = $t['evMore'] ?? 0; }
    } catch (Throwable $e) { $errors[] = 'Ontario 511 notes could not be read: ' . safe_err($e); }
    // Duty status and who is logged in: a tractor shows the driver's duty status; a trailer that is hooked shows its tractor's (so a hooked trailer in motion shows who is pulling it)
    $dutyOf = []; $loginOf = [];
    foreach ($rows as $rw) {
        if ($rw['type'] === 'Driver' && trim((string)$rw['with']) !== '' && trim((string)($rw['duty'] ?? '')) !== '') $dutyOf[$unitKey($rw['with'])] = $rw['duty'];
        if ($rw['type'] === 'Tractor') $loginOf[$unitKey($rw['unit'])] = $rw['login'] ?? '';
    }
    foreach ($rows as &$rw) {
        if ($rw['type'] === 'Tractor') { if (trim((string)($rw['duty'] ?? '')) === '') $rw['duty'] = $dutyOf[$unitKey($rw['unit'])] ?? ''; }
        elseif ($rw['type'] === 'Trailer' && $rw['status'] === 'Hooked' && trim((string)$rw['with']) !== '') {
            $tk2 = $unitKey($rw['with']);
            if (trim((string)($rw['duty'] ?? '')) === '') $rw['duty'] = $dutyOf[$tk2] ?? '';
            if (trim((string)($rw['login'] ?? '')) === '') $rw['login'] = $loginOf[$tk2] ?? '';
        }
    }
    unset($rw);
    usort($rows, function ($a, $b) { return [$a['type'], (is_numeric($a['unit']) ? sprintf('%09d', $a['unit']) : $a['unit'])] <=> [$b['type'], (is_numeric($b['unit']) ? sprintf('%09d', $b['unit']) : $b['unit'])]; });
}
if (isset($_GET['rows'])) {   // JSON for the Ontario 511 map: the tractors with their positions, duty, On time and 511 notes
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'rows' => array_values(array_filter($rows, function ($r) { return $r['type'] === 'Tractor' && $r['lat'] !== null; })), 'errors' => $errors, 'gpsAsOf' => $stats['gpsAsOf']], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    exit;
}
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / Asset Locations';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Asset Locations</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<?php require __DIR__ . '/../_filters.php'; ?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<style>
  .table-wrap{padding:0 16px 24px; overflow-x:auto;} td,th{text-align:left;}
  /* The first column (Asset) stays in view when scrolling sideways */
  #tbl th:first-child, #tbl td:first-child{position:sticky; left:0; z-index:2; box-shadow:2px 0 0 rgba(0,0,0,.08);}
  #tbl td:first-child{background:var(--paper, #f7f5ee);} #tbl th:first-child{z-index:3; background-color:var(--paper, #f7f5ee);}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:10px; color:#000;} th.sorted.desc::after{content:' \25BC';}
  #tbl.hide511 .c511{display:none;} a.evlink{color:inherit; text-decoration:underline dotted; cursor:pointer;} #evmap{height:60vh; min-height:380px;} .evtools{display:flex; gap:10px; align-items:center; padding:6px 16px; font-size:11.5px;} .evtools select{font-size:11.5px; padding:2px 4px;}
  .ot-ok{color:#1f6b3a;} .ot-tight{color:#8a5314; font-weight:600;} .ot-late{color:#c0392b; font-weight:700;}
  .chk{color:#8a5314; font-weight:600;} .muted{color:var(--muted);}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
  .yards{margin:12px 16px; background:#fff; border:1px solid #d9dfe8; border-radius:8px; padding:10px 14px; font-size:13px;} .yards summary{cursor:pointer; font-weight:600;}
  .yards table{width:auto; margin:8px 0;} .yards input{padding:4px 6px; border:1px solid #c5ccd6; border-radius:5px; font-size:12px;} .yards .err{color:var(--red); margin-left:8px;}
  td .mapbtn{padding:0 8px; height:18px; line-height:16px; font-size:11px; display:block; margin:-1px 0;}
  .stat-bar{display:flex; gap:0; background:#efece2; border-bottom:1px solid var(--line, #d7d2c3); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; overflow-x:auto;}
  .stat{padding:6.75px 18px; border-right:1px solid var(--line, #d7d2c3); flex-shrink:0; min-width:110px;}
  .stat .k{font-size:9.5px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted, #6b7686);}
  .stat .v{font-size:16px; font-weight:700; color:var(--navy, #12233d); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .stat .v.flag{color:#c0392b;}
  .stat.tile{cursor:pointer;} .stat.tile:hover{background:#e6e2d4;} .stat.tile.on{background:#dfe8f5; box-shadow:inset 0 -3px 0 var(--navy, #12233d);}
  .mapbox, .mapbox button, .mapbox .leaflet-container, .leaflet-popup-content, .leaflet-tooltip{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .maphead h2{font-size:13px; font-weight:700;} .mapsum{font-size:11.5px;} .mapbox .btn{font-size:11.5px;} .leaflet-popup-content, .leaflet-tooltip{font-size:11.5px;} .leaflet-popup-content{margin:10px 14px; line-height:1.4;}
  .mapback{display:none; position:fixed; inset:0; z-index:5000; background:rgba(10,20,38,.55); align-items:center; justify-content:center; padding:20px;} .mapback.open{display:flex;}
  .mapbox{background:#fff; border-radius:8px; width:min(1000px,100%); max-height:92vh; display:flex; flex-direction:column; overflow:hidden;} .maphead{display:flex; align-items:center; gap:12px; padding:10px 16px; border-bottom:1px solid #ddd;} .maphead h2{margin:0; font-size:15px; flex:1;}
  .mapsum{padding:10px 16px; border-bottom:1px solid #ddd;}
  .ms-grid{display:grid; grid-template-columns:92px 1fr; gap:4px 14px; align-items:baseline; font-size:12.5px; line-height:1.4;}
  .ms-k{color:#6b7686; font-size:10.5px; text-transform:uppercase; letter-spacing:.06em;} .ms-v .muted{color:#6b7686;}
  .ms-ok{color:#1f7a4d; font-weight:700;} .ms-tight{color:#9c6b12; font-weight:700;} .ms-late{color:#c0392b; font-weight:700;} #amap{height:520px; width:100%; position:relative;}
  .tip{font-size:12px; color:var(--muted); margin:4px 0 8px;}
</style>
</head>
<body data-page="asset-locations">
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Yard</span><div class="control-group-row"><select id="fYard" class="unit-select"><option value="">All</option><option value="__any__">In a yard</option><option value="__none__">Not in a yard</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Type</span><div class="control-group-row"><select id="fType" class="unit-select"><option value="">All</option><option>Driver</option><option>Tractor</option><option>Trailer</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Hooked / Dropped</span><div class="control-group-row"><select id="fStatus" class="unit-select"><option value="">All</option><option>Dropped</option><option>Hooked</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Duty Status</span><div class="control-group-row"><select id="fDuty" class="unit-select"><option value="">All</option><option value="__none__">No duty status</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Days idle</span><div class="control-group-row"><select id="fIdle" class="unit-select"><option value="">All</option><option value="3">3+ days</option><option value="7">7+ days</option><option value="14">14+ days</option><option value="30">30+ days</option><option value="none">No TMW leg in a year</option></select></div></div>
      <div class="control-group"><span class="control-group-label">On time</span><div class="control-group-row"><select id="fOt" class="unit-select"><option value="">All</option><option value="ok">On time</option><option value="tight">Tight</option><option value="late">Late</option><option value="risk">Tight or late</option><option value="none">No estimate</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Ontario 511</span><div class="control-group-row"><select id="f511" class="unit-select"><option value="">Show columns</option><option value="hide">Hide columns</option><option value="only">Only units with a 511 notice</option><option value="closed">Only full closure ahead</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Check</span><div class="control-group-row"><select id="fNote" class="unit-select"><option value="">All</option><option value="note">Needs a look</option><option value="ok">No issue</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:260px" placeholder="unit, driver, place, yard, customer, order"></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <?php foreach ($errors as $e): ?><div class="load-error" style="margin:8px 16px"><?= h($e) ?></div><?php endforeach; ?>
  <div class="body"><div class="table-wrap">
    <table id="tbl"><thead><tr>
        <th data-k="unit">Asset</th><th data-k="type">Type</th><th data-k="vtype" title="Equipment type from the asset list (for example Daycab or Bunk for tractors)">Equipment</th><th data-k="status">Hooked / Dropped</th><th data-k="with">With</th><th data-k="duty">Duty status</th><th data-k="login">Logged in</th><th data-k="yard">Yard</th><th>Map</th><th data-k="place">Current location</th><th data-k="at">Position time</th><th data-k="basis">Based on</th><th data-k="tmwWhere">TMW last stop</th><th data-k="tmwAt">TMW ended</th><th data-k="idle" title="Days since the last finished TMW leg (tractors, trailers) or since the driver's last finished TMW leg. Blank while on a started leg. Looks back one year.">Days idle</th><th data-k="next">Next stop</th><th data-k="ontime" title="Estimated from the GPS position: straight-line distance to the delivery x 1.25 at 70 km/h, against the due time. A guide only; it ignores traffic, breaks and driver hours.">On time</th><th data-k="route" class="c511" title="Ontario 511 events within 2 km of the line from the truck to the delivery. A full closure ahead is shown in red.">Route ahead</th><th data-k="roadc" class="c511" title="Ontario 511 road condition at the truck, shown only when not dry.">Road condition</th><th data-k="tmwOrder">Order</th><th data-k="note">Check</th></tr></thead><tbody></tbody></table>
      <div class="empty-state" id="empty" style="display:none">No units match.</div>
  </div></div>
</div>
<div class="mapback" id="evBack"><div class="mapbox" role="dialog" aria-modal="true"><div class="maphead"><h2 id="evTitle">511 event</h2><button type="button" class="btn" id="evClose">Close</button></div><div class="mapsum" id="evSum"></div><div class="evtools"><label>Trucks within <select id="evRad"><option value="10">10 km</option><option value="25" selected>25 km</option><option value="50">50 km</option><option value="100">100 km</option></select></label><span class="muted">Red = has this event on its route ahead. Dashed blue line = anticipated route (straight line to the delivery). Blue = other tractors. Grey = no GPS fix in the last hour.</span></div><div id="evmap"></div></div></div>
<div class="mapback" id="mapBack"><div class="mapbox" role="dialog" aria-modal="true"><div class="maphead"><h2 id="mapTitle">Map</h2><button type="button" class="btn" id="mapClose">Close</button></div><div class="mapsum" id="mapSum"></div><div id="amap"></div></div></div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../../maintenance/_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var YARDS = <?= json_encode($yards, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var GPSASOF = <?= json_encode($stats['gpsAsOf']) ?>;
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  var sortKey = 'type', sortDir = 1, view = [];

  YARDS.slice().sort(function (a, b) { return String(a.name).localeCompare(String(b.name), undefined, {sensitivity: 'base'}); }).forEach(function (y) { var o = document.createElement('option'); o.value = o.textContent = y.name; $('fYard').appendChild(o); });
  function dutyBase(r) { return String(r.duty || '').replace(/\s+since\s.*$/, '').trim(); }
  (function () { var seen = {}; ALL.forEach(function (r) { var d = dutyBase(r); if (d) seen[d] = 1; }); Object.keys(seen).sort().forEach(function (d) { var o = document.createElement('option'); o.value = o.textContent = d; $('fDuty').appendChild(o); }); })();
  var TODAY = (function () { var d = new Date(); return ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); })();
  function shortAt(s) { return String(s).replace(/(\d\d-\d\d) (\d\d:\d\d)/g, function (m, d, t) { return d === TODAY ? t : m; }); }
  function shortDuty(v) { return v ? shortAt(String(v).replace(/^Off duty/, 'Off').replace(/^On duty/, 'On').replace(/ since /, ' ')) : ''; }
  function shortLogin(v, duty) {
    if (!v) return '';
    var t = shortAt(String(v).replace(/ since /, ' ').replace(/\(last: /, '(was ')), d = shortDuty(duty), rx = /(\d\d-\d\d )?\d\d:\d\d/;
    var a = rx.exec(t), b = rx.exec(d);
    if (a && b && a[0] === b[0]) t = t.replace(' ' + a[0], '');   // same moment as the duty status: say it once
    return t;
  }
  function when(t) { return t ? t.slice(5, 16) : ''; }
  function rowHtml(r, idx) {
    return '<tr><td' + (r.lastDrv ? ' title="' + esc(r.lastDrv) + '"' : '') + '>' + esc(r.unit) + '</td><td>' + esc(r.type) + '</td><td>' + esc(r.vtype || '') + '</td><td>' + esc(r.status) + '</td><td>' + esc(r.with) + '</td><td title="' + esc(r.duty || '') + '">' + esc(shortDuty(r.duty)) + '</td><td title="' + esc(r.login || '') + '">' + esc(shortLogin(r.login, r.duty)) + '</td><td>' + esc(r.yard) + '</td>' +
      '<td>' + (r.lat != null ? '<button type="button" class="btn mapbtn" data-i="' + idx + '">Map</button>' : '') + '</td><td>' + esc(r.place) + (r.speed ? ' <span class="muted">(' + Math.round(r.speed) + ' km/h)</span>' : '') + '</td><td>' + esc(when(r.at)) + '</td><td class="muted">' + esc(r.basis) + '</td>' +
      '<td>' + esc(r.tmwWhere) + '</td><td>' + esc(when(r.tmwAt)) + '</td><td class="' + (r.idle != null && r.idle >= 30 ? 'ot-late' : r.idle != null && r.idle >= 7 ? 'ot-tight' : '') + '">' + (r.idle != null ? esc(r.idle) : (r.idleNone ? '<span class="muted" title="No finished TMW leg in the last year">none</span>' : '')) + '</td><td>' + esc(r.next) + '</td><td class="ot-' + esc(r.otCls || '') + '">' + esc(r.ontime || '') + '</td><td class="c511 ot-' + esc(r.routeCls || '') + '">' + (r.evs && r.evs.length ? r.evs.map(function (e) { return '<a href="#" class="evlink" data-i="' + idx + '" data-ev="' + esc(e.id) + '">' + esc(e.t) + '</a>'; }).join('; ') + (r.evMore ? ' (+' + r.evMore + ' more)' : '') : esc(r.route || '')) + '</td><td class="c511">' + esc(r.roadc || '') + '</td><td>' + esc(r.tmwOrder) + '</td><td class="chk">' + esc(r.note) + '</td></tr>';
  }
  function flag(r) { return !!r.note || r.otCls === 'tight' || r.otCls === 'late'; }
  function filtered() {
    var y = $('fYard').value, t = $('fType').value, st = $('fStatus').value, n = $('fNote').value, du = $('fDuty').value, f5 = $('f511').value, ot = $('fOt').value, idl = $('fIdle').value, q = $('fQ').value.trim().toLowerCase();
    return ALL.filter(function (r) {
      if (y === '__none__') { if (r.yard) return false; } else if (y === '__any__') { if (!r.yard) return false; } else if (y && r.yard !== y) return false;
      if (t && r.type !== t) return false; if (st && r.status !== st) return false;
      if (du === '__none__') { if (dutyBase(r)) return false; } else if (du && dutyBase(r) !== du) return false;
      if (ot === 'none') { if (r.otCls) return false; } else if (ot === 'risk') { if (r.otCls !== 'tight' && r.otCls !== 'late') return false; } else if (ot && r.otCls !== ot) return false;
      if (idl === 'none') { if (!r.idleNone) return false; } else if (idl && !(r.idle != null && r.idle >= +idl)) return false;
      if (f5 === 'only' && !r.route && !r.roadc) return false; if (f5 === 'closed' && r.routeCls !== 'late') return false;
      if (n === 'note' && !flag(r)) return false; if (n === 'ok' && flag(r)) return false;
      if (q && (r.unit + ' ' + r.place + ' ' + r.tmwWhere + ' ' + r.tmwOrder + ' ' + r.yard + ' ' + r.with + ' ' + r.next + ' ' + r.duty + ' ' + (r.login || '')).toLowerCase().indexOf(q) < 0) return false;
      return true;
    });
  }
  function num(s) { return /^\d+$/.test(s) ? parseInt(s, 10) : null; }
  function render() {
    view = filtered(); var k = sortKey, d = sortDir;
    view.sort(function (a, b) {
      var x = a[k], y = b[k]; if (x == null) x = ''; if (y == null) y = '';
      if (k === 'ontime') { var m1 = a.otMin == null ? 999999 : a.otMin, m2 = b.otMin == null ? 999999 : b.otMin; if (m1 !== m2) return (m1 - m2) * d; }
      if (k === 'idle') { var i1 = a.idle == null ? -1 : a.idle, i2 = b.idle == null ? -1 : b.idle; if (i1 !== i2) return (i1 - i2) * d; }
      if (k === 'type') { var o = {Tractor: 0, Trailer: 1, Driver: 2}; var c0 = (o[a.type] - o[b.type]); if (c0) return c0 * d; }
      var c = (k === 'unit' && num(String(x)) != null && num(String(y)) != null) ? num(String(x)) - num(String(y)) : String(x).localeCompare(String(y), undefined, {numeric: true});
      if (!c) c = String(a.unit).localeCompare(String(b.unit), undefined, {numeric: true});
      return c * d;
    });
    var by = {}, tr = 0, tl = 0, dv = 0, hk = 0, dr = 0, iy = 0, nt = 0, id7 = 0;
    view.forEach(function (r) {
      if (r.type === 'Tractor') tr++; else if (r.type === 'Trailer') tl++; else dv++;
      if (r.status === 'Hooked') hk++; else if (r.status === 'Dropped') dr++;
      if (r.yard) { iy++; by[r.yard] = by[r.yard] || {a: 0, b: 0}; if (r.type === 'Tractor') by[r.yard].a++; else by[r.yard].b++; }
      if (flag(r)) nt++; if (r.idle != null && r.idle >= 7) id7++;
    });
    var TL = {'Tractors': ['fType', 'Tractor'], 'Trailers': ['fType', 'Trailer'], 'Drivers': ['fType', 'Driver'], 'Hooked': ['fStatus', 'Hooked'], 'Dropped': ['fStatus', 'Dropped'], 'In a yard': ['fYard', '__any__'], 'Idle 7+ days': ['fIdle', '7'], 'Need a look': ['fNote', 'note']};
    var setF = ['fYard', 'fType', 'fStatus', 'fDuty', 'fNote', 'fOt', 'fIdle'].filter(function (id) { return $(id).value; });
    function tAct(k) { return (k === 'Assets' ? !setF.length && !$('fQ').value.trim() : TL[k] && setF.length === 1 && !$('fQ').value.trim() && setF[0] === TL[k][0] && $(TL[k][0]).value === TL[k][1]) ? ' on' : ''; }
    var h = '<div class="stat tile' + tAct('Assets') + '" data-t="Assets" title="Click to filter"><div class="k">Assets</div><div class="v">' + view.length + '</div></div><div class="stat tile' + tAct('Tractors') + '" data-t="Tractors" title="Click to filter"><div class="k">Tractors</div><div class="v">' + tr + '</div></div><div class="stat tile' + tAct('Trailers') + '" data-t="Trailers" title="Click to filter"><div class="k">Trailers</div><div class="v">' + tl + '</div></div><div class="stat tile' + tAct('Drivers') + '" data-t="Drivers" title="Click to filter"><div class="k">Drivers</div><div class="v">' + dv + '</div></div><div class="stat tile' + tAct('Hooked') + '" data-t="Hooked" title="Click to filter"><div class="k">Hooked</div><div class="v">' + hk + '</div></div><div class="stat tile' + tAct('Dropped') + '" data-t="Dropped" title="Click to filter"><div class="k">Dropped</div><div class="v">' + dr + '</div></div><div class="stat tile' + tAct('In a yard') + '" data-t="In a yard" title="Click to filter"><div class="k">In a yard</div><div class="v">' + iy + '</div></div><div class="stat tile' + tAct('Idle 7+ days') + '" data-t="Idle 7+ days" title="Click to filter"><div class="k">Idle 7+ days</div><div class="v">' + id7 + '</div></div><div class="stat tile' + tAct('Need a look') + '" data-t="Need a look" title="Click to filter"><div class="k">Need a look</div><div class="v' + (nt ? ' flag' : '') + '">' + nt + '</div></div>';
    $('stats').innerHTML = h;
    $('tbl').tBodies[0].innerHTML = view.map(function (r, i) { return rowHtml(r, i); }).join('');
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0); });
  }
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; } render(); }); });
  ['fYard', 'fType', 'fStatus', 'fDuty', 'fNote', 'fOt', 'fIdle', 'f511'].forEach(function (id) { $(id).addEventListener('change', function () { $('tbl').classList.toggle('hide511', $('f511').value === 'hide'); render(); }); }); $('fQ').addEventListener('input', render);
  $('stats').addEventListener('click', function (e) {   // a stat tile is a quick filter: clear the filters, then set the one it stands for (clicking the lit tile clears it)
    var t = e.target.closest('.tile'); if (!t) return;
    var k = t.dataset.t, M = {'Tractors': ['fType', 'Tractor'], 'Trailers': ['fType', 'Trailer'], 'Drivers': ['fType', 'Driver'], 'Hooked': ['fStatus', 'Hooked'], 'Dropped': ['fStatus', 'Dropped'], 'In a yard': ['fYard', '__any__'], 'Idle 7+ days': ['fIdle', '7'], 'Need a look': ['fNote', 'note']}, was = t.classList.contains('on');
    ['fYard', 'fType', 'fStatus', 'fDuty', 'fNote', 'fOt', 'fIdle'].forEach(function (id) { $(id).value = ''; }); $('fQ').value = '';
    if (M[k] && !was) $(M[k][0]).value = M[k][1];
    render();
  });
  var STOPS = null;
  function stopsFor(la, lo, cb) {
    function go() {
      var all = []; (STOPS.rest || []).forEach(function (s) { all.push([hav(la, lo, s.la, s.lo), s, 'Truck rest area']); }); (STOPS.service || []).forEach(function (s) { all.push([hav(la, lo, s.la, s.lo), s, 'Service centre']); });
      all.sort(function (a, b) { return a[0] - b[0]; });
      cb(all.slice(0, 2).map(function (x) { return 'Nearest ' + x[2].toLowerCase() + ': ' + x[1].n + (x[1].rd ? ' on ' + x[1].rd : '') + ', ' + Math.round(x[0]) + ' km' + (x[1].park ? (/^(y|yes)$/i.test(x[1].park) ? ' (truck parking)' : ' (parking ' + x[1].park + ')') : ''); }).join('   |   '));
    }
    if (STOPS) return go();
    fetch('layers.php?only=stops', { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) { STOPS = j; go(); }).catch(function () {});
  }
  var am = null, amk = null, trail = null, legLy = null, reqId = 0;
  // Map header: labelled lines (Position / Current leg / Nearby / Trail) instead of one long run of text
  var MS = {};
  function drawSum() {
    var rows = [];
    function row(k, v, cls) { if (v) rows.push('<div class="ms-k">' + k + '</div><div class="ms-v' + (cls ? ' ' + cls : '') + '">' + v + '</div>'); }
    row('Position', MS.pos);
    row('Updated', MS.upd);
    if (MS.leg) {
      row('Current leg', MS.leg.route);
      row('To go', MS.leg.togo);
      row('Status', MS.leg.status, MS.leg.cls);
    }
    (MS.near || []).forEach(function (t, i) { row(i === 0 ? 'Nearby' : '', t); });
    row('Trail', MS.trail);
    row('', MS.note);
    $('mapSum').innerHTML = '<div class="ms-grid">' + rows.join('') + '</div>';
  }
  function openMap(r) {
    $('mapBack').classList.add('open');
    $('mapTitle').textContent = r.type + ' ' + r.unit + (r.status ? ' - ' + r.status.toLowerCase() + (r.with ? ' (' + r.with + ')' : '') : '');
    MS = { pos: (r.place && !/^-?\d+\.\d+,\s*-?\d+\.\d+$/.test(String(r.place).trim()) ? '<b>' + esc(r.place) + '</b> &nbsp;<span class="muted">' : '<span class="muted">') + r.lat.toFixed(5) + ', ' + r.lon.toFixed(5) + '</span>',
           upd: (r.at ? esc(when(r.at)) : '') + (r.basis ? ' &nbsp;<span class="muted">' + esc(r.basis) + '</span>' : ''), leg: null, near: [], trail: '', note: '' };
    drawSum();
    if (typeof L === 'undefined') { MS.note = 'The map library could not be loaded.'; drawSum(); return; }
    if (!am) {
      am = L.map('amap').setView([r.lat, r.lon], 15);
      var tl = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(am), loaded = false, swapped = false;
      tl.on('load', function () { loaded = true; });
      tl.on('tileerror', function () { if (loaded || swapped) return false; swapped = true; am.removeLayer(tl); L.tileLayer('https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', { subdomains: 'abcd', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors &copy; CARTO' }).addTo(am); });
    }
    if (amk) am.removeLayer(amk);
    if (trail) { am.removeLayer(trail); trail = null; }
    if (legLy) { am.removeLayer(legLy); legLy = null; }
    var hasLeg = r.dla != null && r.dlo != null;
    if (hasLeg) {   // the current leg: where he is delivering to, a line from his position, and how far it is (straight line)
      var rad = Math.PI / 180, dLa = (r.dla - r.lat) * rad, dLo = (r.dlo - r.lon) * rad;
      var hv = Math.sin(dLa / 2) * Math.sin(dLa / 2) + Math.cos(r.lat * rad) * Math.cos(r.dla * rad) * Math.sin(dLo / 2) * Math.sin(dLo / 2);
      var legKm = 12742 * Math.asin(Math.sqrt(hv)), dest = String(r.next || '').replace(/^Delivering to /, '');
      legLy = L.layerGroup().addTo(am);
      L.polyline([[r.lat, r.lon], [r.dla, r.dlo]], { color: '#c0392b', weight: 3, opacity: .85, dashArray: '8 6' }).bindTooltip(Math.round(legKm) + ' km straight line').addTo(legLy);
      L.circleMarker([r.dla, r.dlo], { radius: 8, color: '#fff', weight: 2, fillColor: '#c0392b', fillOpacity: 1 }).bindPopup('Delivery<br>' + esc(dest)).addTo(legLy);
      var ot = String(r.ontime || ''), km = ot.match(/\((\d+) km to go\)/);
      MS.leg = { route: (r.tmwWhere ? esc(r.tmwWhere) + ' &rarr; ' : '&rarr; ') + '<b>' + esc(dest.replace(/,\s*due .*$/, '')) + '</b>' + (/due /.test(dest) ? ' &nbsp;<span class="muted">due ' + esc(dest.replace(/^.*due /, '')) + '</span>' : ''),
                 togo: Math.round(legKm) + ' km straight line' + (km ? ' &nbsp;<span class="muted">(about ' + km[1] + ' km by road)</span>' : ''),
                 status: esc(ot.replace(/\s*\(.*$/, '')), cls: r.otCls === 'late' ? 'ms-late' : r.otCls === 'tight' ? 'ms-tight' : r.otCls === 'ok' ? 'ms-ok' : '' };
      drawSum();
    }
    amk = L.marker([r.lat, r.lon]).addTo(am).bindPopup(esc(r.unit) + (r.place ? '<br>' + esc(r.place) : '')).openPopup();
    setTimeout(function () { am.invalidateSize(); if (hasLeg) am.fitBounds(L.latLngBounds([[r.lat, r.lon], [r.dla, r.dlo]]), { paddingTopLeft: [70, 120], paddingBottomRight: [70, 70], maxZoom: 15 }); else am.setView([r.lat, r.lon], 15); }, 50);
    var mine = ++reqId;
    stopsFor(r.lat, r.lon, function (txt) { if (mine === reqId && txt) { MS.near = txt.split('   |   ').map(function (t) { return esc(t.replace(/^Nearest /, '')); }); drawSum(); } });
    if (String(r.basis).indexOf('ELD') === 0) { MS.trail = 'no GPS trail (position is from the ELD)'; drawSum(); return; }
    if (!r.trk || !r.at) return;
    MS.trail = 'loading the last 30 minutes...'; drawSum();
    fetch('trail.php?unit=' + encodeURIComponent(r.trk) + '&to=' + encodeURIComponent(r.at), { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) {
      if (mine !== reqId) return;
      if (!j.success) { MS.trail = 'failed: ' + (j.error || ''); drawSum(); return; }
      var pts = j.points || [];
      if (!pts.length) { MS.trail = 'no GPS pings in the 30 minutes before this position'; drawSum(); return; }
      trail = L.layerGroup().addTo(am);
      var ll = pts.map(function (p) { return [p.la, p.lo]; });
      L.polyline(ll, { color: '#2e6db4', weight: 4, opacity: .8 }).addTo(trail);
      pts.forEach(function (p, i) { L.circleMarker([p.la, p.lo], { radius: i === 0 ? 6 : 3, color: '#2e6db4', weight: 1, fillColor: i === 0 ? '#fff' : '#2e6db4', fillOpacity: 1 }).bindTooltip(p.t.slice(11, 16) + (p.sp != null ? ' - ' + Math.round(p.sp) + ' km/h' : '') + (i === 0 ? ' (30 min before)' : '')).addTo(trail); });
      MS.trail = pts.length + ' GPS pings, ' + pts[0].t.slice(11, 16) + ' to ' + pts[pts.length - 1].t.slice(11, 16) + ' (last 30 minutes)'; drawSum();
      am.fitBounds(L.latLngBounds(ll.concat([[r.lat, r.lon]]).concat(hasLeg ? [[r.dla, r.dlo]] : [])), { paddingTopLeft: [70, 120], paddingBottomRight: [70, 70], maxZoom: 15 });
    }).catch(function () { if (mine === reqId) MS.trail = 'the trail could not be loaded'; drawSum(); });
  }
  $('tbl').addEventListener('click', function (e) { var b = e.target.closest('.mapbtn'); if (b && view[+b.dataset.i]) openMap(view[+b.dataset.i]); });

  // ---- 511 event map: the event and the tractors around it ----
  var evRow = null, em = null, evLayer = null, evCur = null, evReq = 0;
  function key(v) { return String(v || '').toUpperCase().replace(/(\d)(TK|T)$/, '$1'); }
  function hav(a, b, c, d) { var R = 6371, p = Math.PI / 180, x = Math.sin((c - a) * p / 2) ** 2 + Math.cos(a * p) * Math.cos(c * p) * Math.sin((d - b) * p / 2) ** 2; return 2 * R * Math.asin(Math.min(1, Math.sqrt(x))); }
  function drawEv() {
    if (!evCur || !em) return;
    var rad = +$('evRad').value, pts = evCur.points, ev = evCur.event;
    if (evLayer) em.removeLayer(evLayer); evLayer = L.layerGroup().addTo(em);
    var ll = pts.map(function (p) { return [p.la, p.lo]; }), col = +ev.fc === 1 ? '#c0392b' : '#d98a1c';
    if (ll.length > 1) L.polyline(ll, { color: col, weight: 6, opacity: .85 }).addTo(evLayer);
    L.circleMarker(ll[0], { radius: 8, color: '#fff', weight: 2, fillColor: col, fillOpacity: 1 }).bindPopup('<b>' + esc(ev.road) + '</b><br>' + esc(ev.desc || ev.type || '')).addTo(evLayer);
    function routeLine(r, main) {
      if (!r || r.lat == null || r.dla == null) return;
      L.polyline([[r.lat, r.lon], [r.dla, r.dlo]], { color: '#2e6db4', weight: main ? 4 : 2, opacity: main ? .9 : .5, dashArray: main ? '8 6' : '4 6' }).bindTooltip('Anticipated route: ' + r.unit + ' to ' + String(r.next || '').replace(/^Delivering to /, '')).addTo(evLayer);
      if (main) { L.marker([r.dla, r.dlo]).bindPopup('Delivery<br>' + esc(String(r.next || '').replace(/^Delivering to /, ''))).addTo(evLayer); bounds.extend([r.dla, r.dlo]); bounds.extend([r.lat, r.lon]); }
    }
    var names = {}; ALL.forEach(function (r) { if (r.type === 'Driver' && r.with) names[key(r.with)] = r.unit; });
    var n = 0, aff = 0, bounds = L.latLngBounds(ll);
    ALL.forEach(function (r) {
      if (r.type !== 'Tractor' || r.lat == null) return;
      var dmin = 1e9; for (var i = 0; i < ll.length; i++) { var d = hav(r.lat, r.lon, ll[i][0], ll[i][1]); if (d < dmin) dmin = d; }
      if (dmin > rad) return;
      var mine = (r.evs || []).some(function (e) { return e.id === evCur.id; }), old = r.at && (Date.now() - new Date(String(r.at).replace(' ', 'T')).getTime()) > 3600000;
      n++; if (mine) aff++;
      var c = mine ? '#c0392b' : (old ? '#8a93a0' : '#2e6db4');
      L.circleMarker([r.lat, r.lon], { radius: mine ? 8 : 6, color: '#fff', weight: 1.5, fillColor: c, fillOpacity: 1 })
        .bindPopup('<b>' + esc(r.unit) + '</b>' + (names[key(r.unit)] ? ' - ' + esc(names[key(r.unit)]) : '') + '<br>' + esc(r.place || '') + '<br>' + Math.round(dmin) + ' km from the event' + (r.duty ? '<br>' + esc(r.duty) : '') + (r.with ? '<br>Hooked to ' + esc(r.with) : '') + (r.next ? '<br>' + esc(r.next) : '') + (r.ontime ? '<br>' + esc(r.ontime) : ''))
        .addTo(evLayer);
      bounds.extend([r.lat, r.lon]);
      if (mine) routeLine(r, false);
    });
    routeLine(evRow, true);
    if (evCur.cams === undefined) {
      evCur.cams = null; var cur = evCur;
      fetch('cameras.php?lat=' + ll[0][0] + '&lon=' + ll[0][1] + '&km=5', { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) { cur.cams = j.success ? j.cameras : []; if (evCur === cur) drawEv(); }).catch(function () { cur.cams = []; });
    }
    (evCur.cams || []).forEach(function (c) { L.circleMarker([c.la, c.lo], { radius: 5, color: '#fff', weight: 1.5, fillColor: '#5c6773', fillOpacity: 1 }).bindPopup('<b>Camera</b><br>' + esc((c.rd + ' ' + c.dir + ' ' + c.loc).trim()) + (c.url ? '<br><a href="' + esc(c.url) + '" target="_blank" rel="noopener">Open the camera</a>' : '')).addTo(evLayer); });
    if (evRow && evRow.lat != null) L.circleMarker([evRow.lat, evRow.lon], { radius: 10, color: '#2e6db4', weight: 3, fillOpacity: 0 }).bindPopup('<b>' + esc(evRow.unit) + '</b>').addTo(evLayer);
    $('evSum').textContent = (ev.desc || ev.type || '') + (ev.planned ? '   |   planned end ' + ev.planned.slice(5, 16) : '') + (ev.lanes && String(ev.desc || '').indexOf(ev.lanes) < 0 ? '   |   ' + ev.lanes : '') + '   |   ' + n + ' tractors within ' + rad + ' km, ' + aff + ' with this on their route' + (evCur.cams && evCur.cams.length ? '   |   ' + evCur.cams.length + ' cameras within 5 km (grey dots)' : '');
    setTimeout(function () { em.invalidateSize(); em.fitBounds(bounds, { padding: [40, 40], maxZoom: 12 }); }, 50);
  }
  function openEv(id, row) {
    evRow = row || null;
    $('evBack').classList.add('open'); $('evTitle').textContent = '511 event'; $('evSum').textContent = 'Loading...'; evCur = null;
    if (typeof L === 'undefined') { $('evSum').textContent = 'The map library could not be loaded.'; return; }
    if (!em) {
      em = L.map('evmap').setView([44, -79.5], 8);
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(em);
    }
    var mine = ++evReq;
    fetch('event.php?id=' + encodeURIComponent(id), { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) {
      if (mine !== evReq) return;
      if (!j.success) { $('evSum').textContent = j.error || 'The event could not be loaded.'; return; }
      evCur = { id: id, event: j.event, points: j.points };
      $('evTitle').textContent = '511: ' + j.event.road + (+j.event.fc === 1 ? ' - full closure' : '');
      drawEv();
    }).catch(function () { if (mine === evReq) $('evSum').textContent = 'The event could not be loaded.'; });
  }
  $('tbl').addEventListener('click', function (e) { var a = e.target.closest('.evlink'); if (a) { e.preventDefault(); openEv(a.dataset.ev, view[+a.dataset.i]); } });
  $('evRad').addEventListener('change', drawEv);
  $('evClose').addEventListener('click', function () { $('evBack').classList.remove('open'); });
  $('evBack').addEventListener('click', function (e) { if (e.target === $('evBack')) $('evBack').classList.remove('open'); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') $('evBack').classList.remove('open'); });
  $('mapClose').addEventListener('click', function () { $('mapBack').classList.remove('open'); });
  $('mapBack').addEventListener('click', function (e) { if (e.target === $('mapBack')) $('mapBack').classList.remove('open'); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') $('mapBack').classList.remove('open'); });
  render();
})();
</script>
</body>
</html>
