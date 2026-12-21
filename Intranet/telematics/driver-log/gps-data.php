<?php
/**
 * Driver Log GPS helper (read only, dbo.vGPSPosition). Two modes:
 *   ?mode=locs&d=<driver>&from=Y-m-d&to=Y-m-d   JSON {ChangeID: "GPS location at the start of that status"} for the driver's status rows
 *   ?mode=track&d=<driver>&day=Y-m-d             JSON {pts:[[lat,lon,'HH:MM:SS',mph,place,truck,ignition,driver],...], units:[...]} the driver's GPS track for that log day, evenly sampled to 700
 *   ?mode=range&u=<truck>&a=<start>&b=<end|''>   HTML table of the GPS points of that truck in that time range (end blank = now), evenly sampled to 400
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../_places.php';
if (!user_can_access_page('telematics-driver-day')) require_page_access_json('telematics-driver-log');   // also used by Driver Day
$mode = (string)($_GET['mode'] ?? '');
$vd = function ($s) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return $d && $d->format('Y-m-d') === $s ? $s : null; };
$vt = function ($s) { $d = DateTime::createFromFormat('Y-m-d H:i:s', (string)$s); return $d && $d->format('Y-m-d H:i:s') === $s ? $s : null; };
$place = function ($loc, $lat, $lon) { $loc = trim((string)$loc); $pl = ping_place_label($loc, $lat, $lon); if ($pl !== '') return $pl; return ($lat !== null && $lat !== '' && $lon !== null && $lon !== '') ? number_format((float)$lat, 4, '.', '') . ', ' . number_format((float)$lon, 4, '.', '') : ''; };
try {
    $pdo = get_pdo();
    if ($mode === 'locs') {
        header('Content-Type: application/json; charset=utf-8');
        $d = trim((string)($_GET['d'] ?? '')); $from = $vd($_GET['from'] ?? ''); $to = $vd($_GET['to'] ?? '');
        if ($d === '' || !$from || !$to || strlen($d) > 20) { echo '{}'; exit; }
        $st = $pdo->prepare("SELECT TOP 600 ChangeID AS id, PowerUnit AS unit, CONVERT(varchar(19), EffectiveAtLocal, 120) AS s FROM dbo.vPSDriverLog
                             WHERE DriverUsername = :d AND CONVERT(varchar(10), LogDate, 120) BETWEEN :a AND :b AND PowerUnit IS NOT NULL AND PowerUnit <> '' ORDER BY EffectiveAtLocal");
        $st->execute([':d' => $d, ':a' => $from, ':b' => $to]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC); $out = [];
        foreach (array_chunk($rows, 100) as $ch) {
            $vals = implode(',', array_map(function ($r) use ($pdo) { return '(' . $pdo->quote((string)$r['id']) . ',' . $pdo->quote(trim((string)$r['unit'])) . ",CONVERT(datetime," . $pdo->quote($r['s']) . ',120))'; }, $ch));
            foreach ($pdo->query("SELECT u.id AS id, x.Location AS loc, x.Latitude AS la, x.Longitude AS lo
                FROM (VALUES $vals) AS u(id, unit, s)
                CROSS APPLY (SELECT TOP 1 g.Location, g.Latitude, g.Longitude FROM dbo.vGPSPosition g
                             WHERE g.VehicleNumber = u.unit AND g.GPSDateTime >= u.s AND g.GPSDateTime < DATEADD(MINUTE, 15, u.s) ORDER BY g.GPSDateTime) AS x")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $t = $place($r['loc'], $r['la'], $r['lo']); if ($t !== '') $out[(string)$r['id']] = $t;
            }
        }
        echo json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE); exit;
    }
    if ($mode === 'track') {
        header('Content-Type: application/json; charset=utf-8');
        $d = trim((string)($_GET['d'] ?? '')); $day = $vd($_GET['day'] ?? '');
        if ($d === '' || !$day || strlen($d) > 20) { echo '{"pts":[],"units":[]}'; exit; }
        $d0 = $day . ' 00:00:00'; $d1 = date('Y-m-d H:i:s', strtotime($day) + 86400); $now = date('Y-m-d H:i:s');
        $st = $pdo->prepare("SELECT PowerUnit AS unit, CONVERT(varchar(19), EffectiveAtLocal, 120) AS s, CONVERT(varchar(19), EndAtLocal, 120) AS e FROM dbo.vPSDriverLog
                             WHERE DriverUsername = :d AND RecordKind = 'Status' AND EffectiveAtLocal < :d1 AND ISNULL(EndAtLocal, GETDATE()) > :d0 AND PowerUnit IS NOT NULL AND PowerUnit <> ''");
        $st->execute([':d' => $d, ':d0' => $d0, ':d1' => $d1]);
        $win = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $u = trim((string)$r['unit']); $a = max($d0, (string)$r['s']); $b = min($d1, $r['e'] ?: $now);
            if (!isset($win[$u])) $win[$u] = [$a, $b]; else { $win[$u][0] = min($win[$u][0], $a); $win[$u][1] = max($win[$u][1], $b); }
        }
        $pts = [];
        foreach ($win as $u => [$a, $b]) {
            $q = $pdo->prepare("SELECT COUNT(*) FROM dbo.vGPSPosition WHERE VehicleNumber = :u AND GPSDateTime >= :a AND GPSDateTime <= :b"); $q->execute([':u' => $u, ':a' => $a, ':b' => $b]);
            $k = max(1, (int)ceil(((int)$q->fetchColumn()) / (700 / max(1, count($win)))));
            $q = $pdo->prepare(";WITH x AS (SELECT GPSDateTime AS t, GPSSpeed AS sp, Location AS loc, Ignition AS ign, DriverName AS dn, Latitude AS la, Longitude AS lo, ROW_NUMBER() OVER (ORDER BY GPSDateTime, id) AS rn, COUNT(*) OVER () AS n
                                 FROM dbo.vGPSPosition WHERE VehicleNumber = :u AND GPSDateTime >= :a AND GPSDateTime <= :b AND Latitude IS NOT NULL AND Longitude IS NOT NULL AND Latitude <> 0)
                                SELECT CONVERT(varchar(19), t, 120) AS t, sp, loc, ign, dn, la, lo FROM x WHERE (rn - 1) % $k = 0 OR rn = n ORDER BY rn");
            $q->execute([':u' => $u, ':a' => $a, ':b' => $b]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $pts[] = [round((float)$r['la'], 5), round((float)$r['lo'], 5), substr((string)$r['t'], 11, 8), $r['sp'] === null ? null : (int)$r['sp'], ping_place_label($r['loc'], $r['la'], $r['lo']), $u, trim((string)$r['ign']), trim((string)$r['dn'])];
        }
        usort($pts, function ($x, $y) { return strcmp($x[2], $y[2]); });
        echo json_encode(['pts' => $pts, 'units' => array_keys($win)], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE); exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    $u = trim((string)($_GET['u'] ?? '')); $a = $vt($_GET['a'] ?? ''); $b = ($_GET['b'] ?? '') === '' ? null : $vt($_GET['b']);
    if ($u === '' || strlen($u) > 20 || !$a) { echo '<p class="muted small" style="margin:6px 16px">No time range.</p>'; exit; }
    if ($b === null) $b = date('Y-m-d H:i:s');
    if ($b < $a) $b = $a;
    $p = [':u' => $u, ':a' => $a, ':b' => $b];
    $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.vGPSPosition WHERE VehicleNumber = :u AND GPSDateTime >= :a AND GPSDateTime <= :b"); $st->execute($p); $total = (int)$st->fetchColumn();
    $k = max(1, (int)ceil($total / 400));
    $st = $pdo->prepare(";WITH x AS (SELECT CONVERT(varchar(19), GPSDateTime, 120) AS t, GPSSpeed AS sp, Ignition AS ign, Heading AS hd, Location AS loc, LocationSource AS src, COALESCE(GPSOdometer, ECMOdometer) AS odo, Latitude AS la, Longitude AS lo, DriverIDAlpha AS drv, DutyStatus AS duty,
                           ROW_NUMBER() OVER (ORDER BY GPSDateTime, id) AS rn, COUNT(*) OVER () AS n
                         FROM dbo.vGPSPosition WHERE VehicleNumber = :u AND GPSDateTime >= :a AND GPSDateTime <= :b)
                         SELECT * FROM x WHERE (rn - 1) % $k = 0 OR rn = n ORDER BY rn");
    $st->execute($p); $pts = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('telematics/driver-log/gps-data.php: ' . $e->getMessage());
    if ($mode === 'locs') { echo '{}'; } elseif ($mode === 'track') { echo '{"pts":[],"units":[],"error":1}'; } else { echo '<p class="muted small" style="margin:6px 16px">The GPS points could not be read.</p>'; }
    exit;
}
if (!$pts) { echo '<p class="muted small" style="margin:6px 16px">No GPS points for truck ' . h($u) . ' in this time range.</p>'; exit; }
$src = ['Place' => 'Site', 'Town' => 'Nearest town', 'PNet' => 'PeopleNet'];
?>
<div class="gxw"><div class="muted small" style="margin:2px 0 4px"><?= $total ?> GPS point<?= $total === 1 ? '' : 's' ?> for truck <?= h($u) ?>, <?= h(substr($a, 11, 5)) ?> to <?= h(substr($b, 11, 5)) ?><?= $k > 1 ? ' (every ' . $k . 'th shown)' : '' ?></div>
<table class="gxt"><colgroup><col style="width:9%"><col style="width:7%"><col style="width:11%"><col style="width:8%"><col style="width:11%"><col style="width:9%"><col style="width:30%"><col style="width:15%"></colgroup><thead><tr><th>Time</th><th class="n sph">mph</th><th class="n odh" data-l="GPS odometer" title="The odometer on the GPS / engine feed for this ping; it can differ by a few miles from the driver log odometer on the status row">GPS odometer</th><th>Ignition</th><th>Heading</th><th>Duty</th><th>Location</th><th>Place source</th></tr></thead><tbody>
<?php foreach ($pts as $r): ?>
<tr><td class="nw"><?= h(substr($r['t'], 11, 8)) ?></td><td class="n"<?= $r['sp'] === null ? '' : ' data-mph="' . (int)$r['sp'] . '"' ?>><?= $r['sp'] === null ? '' : h((string)(int)$r['sp']) ?></td><td class="n odp"<?= $r['odo'] === null ? '' : ' data-mi="' . h((string)(float)$r['odo']) . '"' ?>><?= $r['odo'] === null ? '' : h(number_format((float)$r['odo'], 1)) ?></td><td><?= h($r['ign']) ?></td><td><?= h($r['hd']) ?></td><td><?= h((string)$r['duty']) ?></td><td><?= h($place($r['loc'], $r['la'], $r['lo'])) ?></td><td><?= h($src[$r['src']] ?? (string)$r['src']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
