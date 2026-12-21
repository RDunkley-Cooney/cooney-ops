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
    $yards = $pdo->query("SELECT PlaceID AS id, Name AS name, Latitude AS lat, Longitude AS lon, RadiusM AS radius, GeofenceName AS gps, TmwText AS tmw FROM dbo.Places WHERE Active = 1 AND PlaceType IN ('Yard', 'Terminal') ORDER BY Name")->fetchAll(PDO::FETCH_ASSOC);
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
        foreach ($pdo->query("SELECT LTRIM(RTRIM(Number)) AS n" . ($hasDom ? ", Domicile AS d" : ", NULL AS d") . " FROM dbo.VehicleAssetInfo WHERE ISNULL(Active, 1) <> 0 AND Number IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $u) if ($u['n'] !== '') $units[] = ['n' => $u['n'], 't' => 'Tractor', 'd' => trim((string)$u['d'])];
        foreach ($pdo->query("SELECT LTRIM(RTRIM(Number)) AS n FROM dbo.TrailerAssetInfo WHERE ISNULL(Active, 1) <> 0 AND Number IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $u) if ($u['n'] !== '') $units[] = ['n' => $u['n'], 't' => 'Trailer', 'd' => ''];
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

    // A yard from a TMW company name: the yard's TMW company text when set, otherwise a Cooney company whose name holds the yard's name
    $tmwYard = function ($co) use ($yards, $has) {
        foreach ($yards as $y) { if ($has($co, $y['tmw'])) return $y['name']; }
        foreach ($yards as $y) { if ($has($co, 'cooney') && $has($co, $y['name'])) return $y['name']; }
        foreach ($yards as $y) { $short = trim(preg_replace('/\b(yard|terminal|depot|shop)\b/i', '', (string)$y['name'])); if (strlen($short) >= 4 && $has($co, 'cooney') && $has($co, $short)) return $y['name']; }
        return null;
    };
    // The names the Locations page shows (its "Show as" names) in place of the TMW company names, found through the customer ID
    $showAs = [];
    try {
        foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM(o.[Consignee ID])) AS id, o.[Consignee] AS n, LTRIM(RTRIM(x.ConsigneeID)) AS xid, x.DisplayName AS dn
            FROM dbo.GpsLocationXref x JOIN dbo.OrdersReporting o ON LTRIM(RTRIM(o.[Consignee ID])) = LTRIM(RTRIM(x.ConsigneeID))
            WHERE ISNULL(x.DisplayName, '') <> ''")->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $n = strtoupper(trim((string)$x['n'])); if ($n !== '') $showAs[$n] = trim((string)$x['dn']);
        }
    } catch (Throwable $e) { $errors[] = 'The Locations names could not be read, so TMW company names are shown: ' . safe_err($e); }
    // A TMW company that is one of our yards shows the yard's Locations name; other customers show their Show-as name
    $shown = function ($name) use ($showAs, $tmwYard) { return $showAs[strtoupper(trim((string)$name))] ?? $tmwYard($name); };
    // Started orders: who it was picked up from, when it left there, and who it is going to (dbo.OrdersReporting)
    $ordInfo = [];
    try {
        $ords = [];
        foreach ($std as $o) { $o = trim((string)$o); if ($o !== '') $ords[$o] = $pdo->quote($o); }
        foreach (array_chunk(array_values($ords), 200) as $chunk) {
            foreach ($pdo->query("SELECT LTRIM(RTRIM(o.[Order Number])) AS o, o.[Shipper] AS sh, o.[Shipper City] AS shc, o.[Consignee] AS co, o.[Consignee City] AS cc,
                    CONVERT(varchar(16), o.[Pickup Departure], 120) AS pd
                FROM dbo.OrdersReporting o WHERE LTRIM(RTRIM(o.[Order Number])) IN (" . implode(',', $chunk) . ")")->fetchAll(PDO::FETCH_ASSOC) as $x) $ordInfo[$x['o']] = $x;
        }
    } catch (Throwable $e) { $errors[] = 'Order pickup and delivery details could not be read: ' . safe_err($e); }
    $place = function ($loc, $la, $lo) { $loc = trim((string)$loc); if ($loc !== '') return $loc; return ($la !== null && $lo !== null) ? number_format((float)$la, 4, '.', '') . ', ' . number_format((float)$lo, 4, '.', '') : ''; };
    $now = time();
    foreach ($units as $u) {
        $k = $unitKey($u['n']); $isT = $u['t'] === 'Tractor';
        $outOrd = $std[$u['t'] . '|' . $k] ?? null;
        $l = $last[$u['t'] . '|' . $k] ?? null;
        $byTmw = null; $status = ''; $with = ''; $pl = ''; $at = ''; $basis = ''; $la = null; $lo = null; $speed = null; $ageH = null;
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
                $basis = 'TMW last stop (no tractor GPS within 3 hours of the drop)'; $byTmw = $tmwYard($l['co']);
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
        $tw = $l ? ($shown($l['co']) ?? (trim((string)$l['co']) . (trim((string)$l['pr']) !== '' ? ', ' . trim((string)$l['pr']) : ''))) : ''; $twAt = $l ? $l['t'] : ''; $twOrd = $l ? trim((string)$l['o']) : ''; $next = '';
        $oi = $outOrd ? ($ordInfo[trim((string)$outOrd)] ?? null) : null;
        if ($oi) {
            $cityOf = function ($n, $c) use ($shown) { $sa = $shown($n); if ($sa !== null) return $sa; $n = trim((string)$n); $c = trim((string)$c); return $n . ($c !== '' ? ', ' . $c : ''); };
            if (trim((string)$oi['pd']) !== '') { $tw = $cityOf($oi['sh'], $oi['shc']); $twAt = (string)$oi['pd']; $twOrd = trim((string)$outOrd); }
            $next = 'Delivering to ' . $cityOf($oi['co'], $oi['cc']) . ($due !== '' ? ', due ' . substr($due, 0, 16) : '');
        }
        $rows[] = ['trk' => $isT ? $u['n'] : $with, 'unit' => $u['n'], 'type' => $u['t'], 'dom' => $u['d'], 'status' => $status, 'with' => $with, 'place' => $la !== null ? ping_place_label($pl) : $pl, 'yard' => $yard, 'at' => $at, 'basis' => $basis, 'lat' => $la !== null && $lo !== null ? (float)$la : null, 'lon' => $la !== null && $lo !== null ? (float)$lo : null,
            'speed' => $speed, 'tmwWhere' => $tw, 'tmwAt' => $twAt, 'tmwOrder' => $twOrd, 'next' => $next, 'note' => $note, 'login' => ''];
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
                    'place' => '', 'yard' => '', 'at' => '', 'basis' => '', 'lat' => null, 'lon' => null, 'speed' => null, 'tmwWhere' => '', 'tmwAt' => '', 'tmwOrder' => '', 'next' => '', 'note' => ''];
                if ($tk !== '' && isset($byTractor[$tk])) {
                    $t = $rows[$byTractor[$tk]];
                    foreach (['place', 'yard', 'at', 'lat', 'lon', 'speed', 'tmwWhere', 'tmwAt', 'tmwOrder', 'next'] as $f) $row[$f] = $t[$f];
                    $row['basis'] = 'In truck ' . $tu . ($t['basis'] !== '' ? ' (' . $t['basis'] . ')' : '');
                } else {
                    $row['place'] = trim(trim((string)$d['city']) . (trim((string)$d['prov']) !== '' ? ', ' . trim((string)$d['prov']) : ''), ' ,');
                    $row['basis'] = $row['place'] !== '' ? 'ELD status city' : '';
                }
                $rows[] = $row;
            }
        }
    } catch (Throwable $e) { $errors[] = 'Drivers could not be read: ' . safe_err($e); }
    usort($rows, function ($a, $b) { return [$a['type'], (is_numeric($a['unit']) ? sprintf('%09d', $a['unit']) : $a['unit'])] <=> [$b['type'], (is_numeric($b['unit']) ? sprintf('%09d', $b['unit']) : $b['unit'])]; });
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
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;}
  th[data-k]{cursor:pointer; user-select:none;} th.sorted::after{content:' \25B2'; font-size:10px; color:#000;} th.sorted.desc::after{content:' \25BC';}
  .chk{color:#8a5314; font-weight:600;} .muted{color:var(--muted);}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer;}
  .yards{margin:12px 16px; background:#fff; border:1px solid #d9dfe8; border-radius:8px; padding:10px 14px; font-size:13px;} .yards summary{cursor:pointer; font-weight:600;}
  .yards table{width:auto; margin:8px 0;} .yards input{padding:4px 6px; border:1px solid #c5ccd6; border-radius:5px; font-size:12px;} .yards .err{color:var(--red); margin-left:8px;}
  td .mapbtn{padding:0 8px; height:18px; line-height:16px; font-size:11px; display:block; margin:-1px 0;}
  .mapbox, .mapbox button, .mapbox .leaflet-container, .leaflet-popup-content, .leaflet-tooltip{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
  .maphead h2{font-size:13px; font-weight:700;} .mapsum{font-size:11.5px;} .mapbox .btn{font-size:11.5px;} .leaflet-popup-content, .leaflet-tooltip{font-size:11.5px;} .leaflet-popup-content{margin:10px 14px; line-height:1.4;}
  .mapback{display:none; position:fixed; inset:0; z-index:5000; background:rgba(10,20,38,.55); align-items:center; justify-content:center; padding:20px;} .mapback.open{display:flex;}
  .mapbox{background:#fff; border-radius:8px; width:min(1000px,100%); max-height:92vh; display:flex; flex-direction:column; overflow:hidden;} .maphead{display:flex; align-items:center; gap:12px; padding:10px 16px; border-bottom:1px solid #ddd;} .maphead h2{margin:0; font-size:15px; flex:1;}
  .mapsum{padding:8px 16px; font-size:12.5px; border-bottom:1px solid #ddd;} #amap{height:520px; width:100%; position:relative;}
  .tip{font-size:12px; color:var(--muted); margin:4px 0 8px;}
</style>
</head>
<body data-page="yard-check">
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
    </button>
    <div class="controls">
      <div class="control-group"><span class="control-group-label">Yard</span><div class="control-group-row"><select id="fYard" class="unit-select"><option value="">All</option><option value="__none__">Not in a yard</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Type</span><div class="control-group-row"><select id="fType" class="unit-select"><option value="">All</option><option>Driver</option><option>Tractor</option><option>Trailer</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Hooked / Dropped</span><div class="control-group-row"><select id="fStatus" class="unit-select"><option value="">All</option><option>Dropped</option><option>Hooked</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Check</span><div class="control-group-row"><select id="fNote" class="unit-select"><option value="">All</option><option value="note">Needs a look</option><option value="ok">No issue</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="fQ" class="text-input" style="width:260px" placeholder="unit, driver, place, yard, customer, order"></div></div>
    </div>
  </header>
  <div class="stat-bar" id="stats"></div>
  <?php foreach ($errors as $e): ?><div class="load-error" style="margin:8px 16px"><?= h($e) ?></div><?php endforeach; ?>
  <div class="body"><div class="table-wrap">
    <table id="tbl"><thead><tr>
        <th data-k="unit">Asset</th><th data-k="type">Type</th><th data-k="status">Hooked / Dropped</th><th data-k="with">With</th><th data-k="duty">Duty status</th><th data-k="login">Logged in</th><th data-k="yard">Yard</th><th data-k="place">Current location</th><th data-k="at">Position time</th><th data-k="basis">Based on</th><th data-k="tmwWhere">TMW last stop</th><th data-k="tmwAt">TMW ended</th><th data-k="next">Next stop</th><th data-k="tmwOrder">Order</th><th data-k="note">Check</th><th>Map</th></tr></thead><tbody></tbody></table>
      <div class="empty-state" id="empty" style="display:none">No units match.</div>
  </div></div>
</div>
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
  function when(t) { return t ? t.slice(0, 16) : ''; }
  function rowHtml(r, idx) {
    return '<tr><td>' + esc(r.unit) + '</td><td>' + esc(r.type) + '</td><td>' + esc(r.status) + '</td><td>' + esc(r.with) + '</td><td>' + esc(r.duty) + '</td><td>' + esc(r.login || '') + '</td><td>' + esc(r.yard) + '</td>' +
      '<td>' + esc(r.place) + (r.speed ? ' <span class="muted">(' + Math.round(r.speed) + ' km/h)</span>' : '') + '</td><td>' + esc(when(r.at)) + '</td><td class="muted">' + esc(r.basis) + '</td>' +
      '<td>' + esc(r.tmwWhere) + '</td><td>' + esc(when(r.tmwAt)) + '</td><td>' + esc(r.next) + '</td><td>' + esc(r.tmwOrder) + '</td><td class="chk">' + esc(r.note) + '</td><td>' + (r.lat != null ? '<button type="button" class="btn mapbtn" data-i="' + idx + '">Map</button>' : '') + '</td></tr>';
  }
  function filtered() {
    var y = $('fYard').value, t = $('fType').value, st = $('fStatus').value, n = $('fNote').value, q = $('fQ').value.trim().toLowerCase();
    return ALL.filter(function (r) {
      if (y === '__none__') { if (r.yard) return false; } else if (y && r.yard !== y) return false;
      if (t && r.type !== t) return false; if (st && r.status !== st) return false;
      if (n === 'note' && !r.note) return false; if (n === 'ok' && r.note) return false;
      if (q && (r.unit + ' ' + r.place + ' ' + r.tmwWhere + ' ' + r.tmwOrder + ' ' + r.yard + ' ' + r.with + ' ' + r.next + ' ' + r.duty + ' ' + (r.login || '')).toLowerCase().indexOf(q) < 0) return false;
      return true;
    });
  }
  function num(s) { return /^\d+$/.test(s) ? parseInt(s, 10) : null; }
  function render() {
    view = filtered(); var k = sortKey, d = sortDir;
    view.sort(function (a, b) {
      var x = a[k], y = b[k]; if (x == null) x = ''; if (y == null) y = '';
      if (k === 'type') { var o = {Tractor: 0, Trailer: 1, Driver: 2}; var c0 = (o[a.type] - o[b.type]); if (c0) return c0 * d; }
      var c = (k === 'unit' && num(String(x)) != null && num(String(y)) != null) ? num(String(x)) - num(String(y)) : String(x).localeCompare(String(y), undefined, {numeric: true});
      if (!c) c = String(a.unit).localeCompare(String(b.unit), undefined, {numeric: true});
      return c * d;
    });
    var by = {}, tr = 0, tl = 0, dv = 0, hk = 0, dr = 0, iy = 0, nt = 0;
    view.forEach(function (r) {
      if (r.type === 'Tractor') tr++; else if (r.type === 'Trailer') tl++; else dv++;
      if (r.status === 'Hooked') hk++; else if (r.status === 'Dropped') dr++;
      if (r.yard) { iy++; by[r.yard] = by[r.yard] || {a: 0, b: 0}; if (r.type === 'Tractor') by[r.yard].a++; else by[r.yard].b++; }
      if (r.note) nt++;
    });
    var h = '<div class="stat"><span class="k">Assets</span><span class="v">' + view.length + '</span></div><div class="stat"><span class="k">Tractors</span><span class="v">' + tr + '</span></div><div class="stat"><span class="k">Trailers</span><span class="v">' + tl + '</span></div><div class="stat"><span class="k">Drivers</span><span class="v">' + dv + '</span></div><div class="stat"><span class="k">Hooked</span><span class="v">' + hk + '</span></div><div class="stat"><span class="k">Dropped</span><span class="v">' + dr + '</span></div><div class="stat"><span class="k">In a yard</span><span class="v">' + iy + '</span></div><div class="stat"><span class="k">Need a look</span><span class="v' + (nt ? ' flag' : '') + '">' + nt + '</span></div>';
    $('stats').innerHTML = h;
    $('tbl').tBodies[0].innerHTML = view.map(function (r, i) { return rowHtml(r, i); }).join('');
    $('empty').style.display = view.length ? 'none' : 'block';
    document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === sortKey); th.classList.toggle('desc', th.dataset.k === sortKey && sortDir < 0); });
  }
  document.querySelectorAll('#tbl th[data-k]').forEach(function (th) { th.addEventListener('click', function () { if (sortKey === th.dataset.k) sortDir = -sortDir; else { sortKey = th.dataset.k; sortDir = 1; } render(); }); });
  ['fYard', 'fType', 'fStatus', 'fNote'].forEach(function (id) { $(id).addEventListener('change', render); }); $('fQ').addEventListener('input', render);
  var am = null, amk = null, trail = null, reqId = 0;
  function openMap(r) {
    $('mapBack').classList.add('open');
    $('mapTitle').textContent = r.type + ' ' + r.unit + (r.status ? ' - ' + r.status.toLowerCase() + (r.with ? ' (' + r.with + ')' : '') : '');
    $('mapSum').textContent = (r.place || '') + (r.at ? '   |   ' + when(r.at) : '') + (r.basis ? '   |   ' + r.basis : '') + '   |   ' + r.lat.toFixed(5) + ', ' + r.lon.toFixed(5);
    if (typeof L === 'undefined') { $('mapSum').textContent += '   (the map library could not be loaded)'; return; }
    if (!am) {
      am = L.map('amap').setView([r.lat, r.lon], 15);
      var tl = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(am), loaded = false, swapped = false;
      tl.on('load', function () { loaded = true; });
      tl.on('tileerror', function () { if (loaded || swapped) return false; swapped = true; am.removeLayer(tl); L.tileLayer('https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', { subdomains: 'abcd', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors &copy; CARTO' }).addTo(am); });
    }
    if (amk) am.removeLayer(amk);
    if (trail) { am.removeLayer(trail); trail = null; }
    amk = L.marker([r.lat, r.lon]).addTo(am).bindPopup(esc(r.unit) + (r.place ? '<br>' + esc(r.place) : '')).openPopup();
    setTimeout(function () { am.invalidateSize(); am.setView([r.lat, r.lon], 15); }, 50);
    var sum = $('mapSum'), base = sum.textContent, mine = ++reqId;
    if (String(r.basis).indexOf('ELD') === 0) { sum.textContent = base + '   |   no GPS trail (position is from the ELD)'; return; }
    if (!r.trk || !r.at) return;
    sum.textContent = base + '   |   loading the last 30 minutes...';
    fetch('trail.php?unit=' + encodeURIComponent(r.trk) + '&to=' + encodeURIComponent(r.at), { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) {
      if (mine !== reqId) return;
      if (!j.success) { sum.textContent = base + '   |   trail: ' + (j.error || 'failed'); return; }
      var pts = j.points || [];
      if (!pts.length) { sum.textContent = base + '   |   no GPS pings in the 30 minutes before this position'; return; }
      trail = L.layerGroup().addTo(am);
      var ll = pts.map(function (p) { return [p.la, p.lo]; });
      L.polyline(ll, { color: '#2e6db4', weight: 4, opacity: .8 }).addTo(trail);
      pts.forEach(function (p, i) { L.circleMarker([p.la, p.lo], { radius: i === 0 ? 6 : 3, color: '#2e6db4', weight: 1, fillColor: i === 0 ? '#fff' : '#2e6db4', fillOpacity: 1 }).bindTooltip(p.t.slice(11, 16) + (p.sp != null ? ' - ' + Math.round(p.sp) + ' km/h' : '') + (i === 0 ? ' (30 min before)' : '')).addTo(trail); });
      sum.textContent = base + '   |   trail: ' + pts.length + ' pings, ' + pts[0].t.slice(11, 16) + ' to ' + pts[pts.length - 1].t.slice(11, 16);
      am.fitBounds(L.latLngBounds(ll.concat([[r.lat, r.lon]])), { padding: [40, 40], maxZoom: 15 });
    }).catch(function () { if (mine === reqId) sum.textContent = base + '   |   the trail could not be loaded'; });
  }
  $('tbl').addEventListener('click', function (e) { var b = e.target.closest('.mapbtn'); if (b && view[+b.dataset.i]) openMap(view[+b.dataset.i]); });
  $('mapClose').addEventListener('click', function () { $('mapBack').classList.remove('open'); });
  $('mapBack').addEventListener('click', function (e) { if (e.target === $('mapBack')) $('mapBack').classList.remove('open'); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') $('mapBack').classList.remove('open'); });
  render();
})();
</script>
</body>
</html>
