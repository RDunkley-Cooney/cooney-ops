<?php
// JSON endpoint for the Ontario 511 map and the Asset Locations pop-ups: active events (with their points), truck rest areas, service centres,
// inspection stations and the 511 alerts / feed status. Read-only (report_ro). GET only=stops returns just rest areas, service centres and inspection stations.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
if (!user_can_access_page('telematics-driver-day')) require_page_access_json('telematics-yard-check');   // also used by the Driver Day map
header('Content-Type: application/json');
function out($d) { echo json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE); exit; }
$only = (string)($_GET['only'] ?? '');
$res = ['success' => true, 'events' => [], 'rest' => [], 'service' => [], 'inspect' => [], 'alerts' => [], 'stale' => '', 'errors' => []];
try {
    $pdo = get_pdo();
    $f = function ($v) { return $v === null ? null : (float)$v; };
    $t = function ($v) { $v = trim((string)$v); return $v === '' ? '' : $v; };
    try {
        foreach ($pdo->query("SELECT Name, Roadway, Direction, Location, Type, Status, OpenHours, TruckParking, Fuel, FoodServices, Lavatory, Comments, Latitude, Longitude FROM dbo.Ontario511TruckRestArea WHERE Latitude IS NOT NULL AND Longitude IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $res['rest'][] = ['n' => $t($r['Name']), 'rd' => $t($r['Roadway']), 'dir' => $t($r['Direction']), 'loc' => $t($r['Location']), 'type' => $t($r['Type']), 'st' => $t($r['Status']), 'hrs' => $t($r['OpenHours']), 'park' => $t($r['TruckParking']), 'fuel' => $t($r['Fuel']), 'food' => $t($r['FoodServices']), 'wc' => $t($r['Lavatory']), 'cm' => $t($r['Comments']), 'la' => $f($r['Latitude']), 'lo' => $f($r['Longitude'])];
    } catch (Throwable $e) { $res['errors'][] = 'Truck rest areas: ' . safe_err($e); }
    try {
        foreach ($pdo->query("SELECT Name, Title, Roadway, CommercialParking, AccessVia, FoodServices, Amenities, FuelProvider, Website, Latitude, Longitude FROM dbo.Ontario511ServiceCentre WHERE Latitude IS NOT NULL AND Longitude IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $res['service'][] = ['n' => $t($r['Title']) !== '' ? $t($r['Title']) : $t($r['Name']), 'rd' => $t($r['Roadway']), 'park' => $t($r['CommercialParking']), 'via' => $t($r['AccessVia']), 'food' => $t($r['FoodServices']), 'am' => $t($r['Amenities']), 'fuel' => $t($r['FuelProvider']), 'web' => $t($r['Website']), 'la' => $f($r['Latitude']), 'lo' => $f($r['Longitude'])];
    } catch (Throwable $e) { $res['errors'][] = 'Service centres: ' . safe_err($e); }
    try {
        foreach ($pdo->query("SELECT Name, Highway, Direction, Location, ContactInformation, Latitude, Longitude FROM dbo.Ontario511InspectionStation WHERE Latitude IS NOT NULL AND Longitude IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $res['inspect'][] = ['n' => $t($r['Name']), 'rd' => $t($r['Highway']), 'dir' => $t($r['Direction']), 'loc' => $t($r['Location']), 'ct' => $t($r['ContactInformation']), 'la' => $f($r['Latitude']), 'lo' => $f($r['Longitude'])];
    } catch (Throwable $e) { $res['errors'][] = 'Inspection stations: ' . safe_err($e); }
    if ($only === 'stops') out($res);
    try {
        $ev = [];
        foreach ($pdo->query("SELECT CAST(EventID AS varchar(60)) AS id, RoadwayName AS rd, DirectionOfTravel AS dir, EventType AS type, Description AS descr, LanesAffected AS ln, IsFullClosure AS fc, IsCurrent AS cur,
                CONVERT(varchar(19), PlannedEndAt, 120) AS pe, Latitude AS la, Longitude AS lo FROM dbo.vOntario511EventActive")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $road = $t($r['rd']); if ($road !== '' && ctype_digit($road)) $road = 'HWY ' . $road;
            $ev[$r['id']] = ['id' => $r['id'], 'road' => trim($road . ' ' . $t($r['dir'])), 'type' => $t($r['type']), 'desc' => $t($r['descr']), 'lanes' => $t($r['ln']), 'fc' => (int)$r['fc'], 'cur' => (int)$r['cur'], 'planned' => (string)$r['pe'], 'la' => $f($r['la']), 'lo' => $f($r['lo']), 'pts' => []];
        }
        foreach ($pdo->query("SELECT CAST(p.EventID AS varchar(60)) AS id, p.Latitude AS la, p.Longitude AS lo FROM dbo.Ontario511EventPoint p JOIN dbo.vOntario511EventActive a ON a.EventID = p.EventID ORDER BY p.EventID, p.Seq")->fetchAll(PDO::FETCH_NUM) as $p)
            if (isset($ev[$p[0]])) $ev[$p[0]]['pts'][] = [round((float)$p[1], 5), round((float)$p[2], 5)];
        foreach ($ev as &$e) {
            $n = count($e['pts']);
            if ($n > 40) { $step = (int)ceil($n / 40); $keep = []; for ($i = 0; $i < $n; $i += $step) $keep[] = $e['pts'][$i]; $keep[] = $e['pts'][$n - 1]; $e['pts'] = $keep; }
            elseif ($n === 0 && $e['la'] !== null) $e['pts'] = [[$e['la'], $e['lo']]];
        }
        unset($e);
        $res['events'] = array_values(array_filter($ev, function ($e) { return count($e['pts']) > 0; }));
    } catch (Throwable $e) { $res['errors'][] = 'Events: ' . safe_err($e); }
    try {
        foreach ($pdo->query("SELECT Message, Regions, HighImportance FROM dbo.vOntario511AlertActive WHERE IsCurrent = 1")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $res['alerts'][] = ['m' => $t($r['Message']), 'rg' => $t($r['Regions']), 'hi' => (int)$r['HighImportance']];
        $st = '';
        foreach ($pdo->query("SELECT Feed, MinutesSinceSuccess AS m FROM dbo.vOntario511FeedStatus WHERE IsStale = 1 AND Feed IN ('event','roadconditions')")->fetchAll(PDO::FETCH_ASSOC) as $r) $st .= ($st !== '' ? '; ' : '') . $r['Feed'] . ' last updated ' . ($r['m'] === null ? 'a long time' : (int)$r['m'] . ' min') . ' ago';
        $res['stale'] = $st;
    } catch (Throwable $e) { $res['errors'][] = 'Alerts: ' . safe_err($e); }
} catch (Throwable $e) { $res['success'] = false; $res['errors'][] = safe_err($e); }
out($res);
