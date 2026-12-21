<?php
/**
 * Fuel vs Telematics comparison -- AJAX data endpoint.
 *
 * One row per dbo.FuelTaxData unit/period (the Fuel Reporting grain), with the same
 * unit's telematics for the same period rolled up beside it, so the two sources can be
 * compared directly:
 *
 *   Fuel Report   dbo.FuelTaxData        TotalMiles / TotalKm / TotalLitres / TotalGallons
 *   GPS           dbo.vGPSPosition        odometer travelled in the period = MAX - MIN of
 *                                        GPSOdometer (miles) across the period's pings.
 *   ECM           dbo.vGPSPosition        same, using ECMOdometer (the engine's own odometer).
 *   Telematics   dbo.vTruckData          Only records that fall ENTIRELY inside the tax period
 *                                        (StartDateTime on/after the first day, EndDateTime before
 *                                        the day after the last) are used; ones crossing the edge
 *                                        are counted in 'spanning' and left out (or dropped
 *                                        silently when they have no distance and no fuel).
 *                                        The same driving is often reported by more than one
 *                                        record (rolling / overlapping windows), so fuel is
 *                                        DE-DUPLICATED: records are taken in start-time order and
 *                                        each only gets credit for the share of its odometer range
 *                                        (OdometerStart..OdometerEnd) not already covered by earlier
 *                                        records -- two records spanning the same 85.5 miles count
 *                                        that fuel once, not twice. Records that didn't move (under
 *                                        FTC_MIN_MOVE miles, or no odometer) are de-duplicated on
 *                                        time overlap instead. Distance is MAX(OdometerEnd) -
 *                                        MIN(OdometerStart) over the used records; mpg = that
 *                                        distance / the de-duplicated fuel.
 *                                        See ftc_resolve_records().
 *   The odometer sources are independent; none fills in for another.
 *
 * GPS is by far the heaviest piece (ping-level table), so it can be switched off with
 * gps=0, and sql/54_Create-PNetGPSData-Odometer-Index.sql adds the covering index that
 * lets it seek straight to a unit's pings without key lookups.
 *
 * Params: start, end (YYYY-MM-DD, overlap with the tax period), unit (comma list or ALL),
 * vehicleType (Owned: comma list or ALL), gps (1|0).
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('fuel-telematics-compare');

header('Content-Type: application/json');

const FTC_MAX_DAYS = 400; // a year-plus is plenty; keeps the GPS apply bounded

// PerformX rows (dbo.vTruckData, from 2026-11-11) have no id: key each record by its unit and start instead, so the dedupe and the page's row ids stay unique.
function ftc_rec_id($r) { return $r['id'] !== null ? (int) $r['id'] : 'P|' . $r['StartDT']; }
function ftc_str($v) { return is_string($v) ? trim($v) : ''; }
function ftc_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}
function ftc_multi($raw) {
    $raw = ftc_str($raw);
    if ($raw === '' || $raw === 'ALL') return [];
    $vals = array_filter(array_map('trim', explode(',', $raw)), function ($v) { return $v !== '' && $v !== 'ALL'; });
    return array_values(array_unique($vals));
}
function ftc_in(&$sql, array &$params, $col, $prefix, array $vals) {
    if (!$vals) return;
    $ph = [];
    foreach ($vals as $i => $v) { $k = ":$prefix$i"; $ph[] = $k; $params[$k] = $v; }
    $sql .= " AND $col IN (" . implode(',', $ph) . ')';
}
function ftc_f($v, $dp = 2) { return $v !== null ? round((float) $v, $dp) : null; }

const FTC_MIN_MOVE = 1.0;    // miles; a record that travelled less is treated as stationary
const FTC_DUP_SHARE = 0.05;  // credited share below this => shown as a duplicate
const FTC_PART_SHARE = 0.95; // below this => shown as a partial overlap

// Adds [a,b] to a sorted, disjoint interval list and returns how much of [a,b] was NOT
// already covered by it (the "new" length).
function ftc_cover(array &$ivs, $a, $b) {
    $new = $b - $a;
    foreach ($ivs as $iv) {
        $ov = min($b, $iv[1]) - max($a, $iv[0]);
        if ($ov > 0) $new -= $ov;
    }
    $merged = []; $cur = [$a, $b]; $placed = false;
    foreach ($ivs as $iv) {
        if ($iv[1] < $cur[0]) { $merged[] = $iv; }
        elseif ($iv[0] > $cur[1]) { if (!$placed) { $merged[] = $cur; $placed = true; } $merged[] = $iv; }
        else { $cur = [min($cur[0], $iv[0]), max($cur[1], $iv[1])]; }
    }
    if (!$placed) $merged[] = $cur;
    usort($merged, function ($x, $y) { return $x[0] <=> $y[0]; });
    $ivs = $merged;
    return max(0.0, $new);
}

/**
 * Decides, for one unit's telematics records touching one tax period, which records count
 * and how much of each record's fuel is credited. $recs rows need: id, StartDT, EndDT
 * ('Y-m-d H:i:s'), OdometerStart/End(+Km), FuelG, FuelL. Returns
 *   items[id] => ['status' => used|partial|duplicate|crosses|dropped, 'share' => 0..1]
 *   plus: used (records counted), spanning, odoMi/odoKm (odometer range), fuelG/fuelL
 *   (credited, de-duplicated) and rawG/rawL (before de-duplication).
 */
function ftc_resolve_records(array $recs, $pStartTs, $pNextTs) {
    $out = ['items' => [], 'used' => 0, 'spanning' => 0, 'odoMi' => null, 'odoKm' => null,
            'fuelG' => 0.0, 'fuelL' => 0.0, 'rawG' => 0.0, 'rawL' => 0.0];
    $within = [];
    foreach ($recs as $r) {
        $crosses = $r['StartDT'] < $pStartTs || $r['EndDT'] >= $pNextTs;
        if ($crosses) {
            $zero = ((float) $r['OdometerEnd'] - (float) $r['OdometerStart']) == 0.0 && (float) $r['FuelG'] == 0.0 && (float) $r['FuelL'] == 0.0;
            if ($zero) { $out['items'][$r['id']] = ['status' => 'dropped', 'share' => 0.0]; }
            else { $out['items'][$r['id']] = ['status' => 'crosses', 'share' => 0.0]; $out['spanning']++; }
        } else {
            $within[] = $r;
        }
    }
    usort($within, function ($x, $y) { return strcmp($x['StartDT'], $y['StartDT']) ?: ($x['id'] <=> $y['id']); });
    $odoIv = []; $timeIv = [];
    $minS = null; $maxE = null; $minSKm = null; $maxEKm = null;
    foreach ($within as $r) {
        $os = $r['OdometerStart'] !== null ? (float) $r['OdometerStart'] : null;
        $oe = $r['OdometerEnd'] !== null ? (float) $r['OdometerEnd'] : null;
        $dist = ($os !== null && $oe !== null) ? $oe - $os : null;
        if ($dist !== null && $dist >= FTC_MIN_MOVE) {
            $share = ftc_cover($odoIv, $os, $oe) / $dist;
        } else {
            $ts = strtotime($r['StartDT']); $te = strtotime($r['EndDT']);
            $share = ($te > $ts) ? ftc_cover($timeIv, $ts, $te) / ($te - $ts) : 1.0;
        }
        $share = max(0.0, min(1.0, $share));
        $status = $share < FTC_DUP_SHARE ? 'duplicate' : ($share < FTC_PART_SHARE ? 'partial' : 'used');
        $out['items'][$r['id']] = ['status' => $status, 'share' => round($share, 4)];
        $out['used']++;
        $g = (float) $r['FuelG']; $l = (float) $r['FuelL'];
        $out['rawG'] += $g; $out['rawL'] += $l;
        $out['fuelG'] += $g * $share; $out['fuelL'] += $l * $share;
        if ($os !== null) $minS = $minS === null ? $os : min($minS, $os);
        if ($oe !== null) $maxE = $maxE === null ? $oe : max($maxE, $oe);
        if ($r['OdometerStartKm'] !== null) $minSKm = $minSKm === null ? (float) $r['OdometerStartKm'] : min($minSKm, (float) $r['OdometerStartKm']);
        if ($r['OdometerEndKm'] !== null) $maxEKm = $maxEKm === null ? (float) $r['OdometerEndKm'] : max($maxEKm, (float) $r['OdometerEndKm']);
    }
    if ($minS !== null && $maxE !== null) $out['odoMi'] = max(0.0, $maxE - $minS);
    if ($minSKm !== null && $maxEKm !== null) $out['odoKm'] = max(0.0, $maxEKm - $minSKm);
    return $out;
}


try {

    // MODE: detail -- the underlying records behind one unit/period row: the FuelDetail
    // purchases, the telematics records and a per-day summary of the GPS pings (a month of
    // pings is far too many to list; the per-day first/last odometer shows where the
    // distance came from and where an odometer jumps or goes missing).
    if (ftc_str($_GET['mode'] ?? '') === 'detail') {
        $dUnit = ftc_str($_GET['unit'] ?? '');
        $dStart = ftc_str($_GET['pstart'] ?? '');
        $dEnd = ftc_str($_GET['pend'] ?? '');
        if ($dUnit === '' || !ftc_valid_date($dStart) || !ftc_valid_date($dEnd)) {
            echo json_encode(['ok' => false, 'error' => 'unit, pstart and pend are required.']);
            exit;
        }
        $pdo = get_pdo();
        // Next-day boundary computed here and bound as a plain string (no CAST(:param AS date)
        // inside the SQL), so every driver/parameter-typing quirk is out of the picture.
        $dNext = (new DateTime($dEnd))->modify('+1 day')->format('Y-m-d');
        $dp = [':u' => $dUnit, ':s' => $dStart, ':e' => $dEnd];
        $dpNext = [':u' => $dUnit, ':s' => $dStart, ':e2' => $dNext];
        $cap = 1000;

        $purchases = $pdo->prepare("
            SELECT TOP ($cap) CONVERT(varchar(16), fd.PurchaseDate, 120) AS PurchaseDate, fd.Location,
                   fd.Litres, fd.TotalCost, fd.CostPerLitre
            FROM " . fuel_detail_src() . " fd
            WHERE fd.VehicleNumber = :u AND fd.PurchaseDate >= :s AND fd.PurchaseDate <= :e
            ORDER BY fd.PurchaseDate");
        $purchases->execute($dp);
        $purchaseRows = $purchases->fetchAll(PDO::FETCH_ASSOC);
        // Same predicate as the Fuel Summary report's own purchase drill-down. If it finds
        // nothing, say what FuelDetail does hold for this unit so the cause is visible.
        $diag = null;
        if (!$purchaseRows) {
            $dg = $pdo->prepare("SELECT COUNT(*) AS N, CONVERT(varchar(10), MIN(PurchaseDate), 120) AS MinD, CONVERT(varchar(10), MAX(PurchaseDate), 120) AS MaxD
                                 FROM " . fuel_detail_src() . " WHERE VehicleNumber = :u");
            $dg->execute([':u' => $dUnit]);
            $diag = $dg->fetch(PDO::FETCH_ASSOC);
            $dg2 = $pdo->prepare("SELECT COUNT(*) FROM " . fuel_detail_src() . " WHERE LTRIM(RTRIM(VehicleNumber)) = :u AND PurchaseDate >= :s AND PurchaseDate < :e2");
            $dg2->execute([':u' => $dUnit, ':s' => $dStart, ':e2' => $dNext]);
            $diag['trimmedMatch'] = (int) $dg2->fetchColumn();
        }

        // Every telematics record touching the period, with its odometer span; the page marks
        // which ones the report actually uses (inside the period, not contained in another).
        $trips = $pdo->prepare("
            SELECT TOP ($cap) t.id, CONVERT(varchar(19), t.StartDateTime, 120) AS StartDT,
                   CONVERT(varchar(19), t.EndDateTime, 120) AS EndDT,
                   t.OdometerStart, t.OdometerEnd, t.OdometerStartKm, t.OdometerEndKm,
                   t.MilesCalculated, t.KilometersCalculated, t.FuelG, t.FuelL, t.FuelEconomyMPG
            FROM dbo.vTruckData t
            WHERE t.VehicleNumber = :u AND t.StartDateTime < :e2 AND t.EndDateTime >= :s
            ORDER BY t.StartDateTime, t.id");
        $trips->execute([':u' => $dUnit, ':s' => $dStart, ':e2' => $dNext]);
        $tripRows = $trips->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tripRows as $k => $tr) $tripRows[$k]['id'] = ftc_rec_id($tr);
        $res = ftc_resolve_records($tripRows, $dStart . ' 00:00:00', $dNext . ' 00:00:00');
        // 'dropped' (crossing the edge with no distance and no fuel) records aren't shown at all.
        $tripRows = array_values(array_filter($tripRows, function ($r) use ($res) { return $res['items'][$r['id']]['status'] !== 'dropped'; }));

        $gpsDays = [];
        if (($_GET['gps'] ?? '1') !== '0') {
            $g = $pdo->prepare("
                SELECT CONVERT(varchar(10), p.GPSDateTime, 120) AS Day, COUNT(*) AS Pings,
                       CONVERT(varchar(19), MIN(p.GPSDateTime), 120) AS FirstPing,
                       CONVERT(varchar(19), MAX(p.GPSDateTime), 120) AS LastPing,
                       MIN(p.GPSOdometer) AS GpsMin, MAX(p.GPSOdometer) AS GpsMax,
                       MIN(p.ECMOdometer) AS EcmMin, MAX(p.ECMOdometer) AS EcmMax
                FROM dbo.vGPSPosition p
                WHERE p.VehicleNumber = :u AND p.GPSDateTime >= :s AND p.GPSDateTime < :e2
                GROUP BY CONVERT(varchar(10), p.GPSDateTime, 120)
                ORDER BY CONVERT(varchar(10), p.GPSDateTime, 120)");
            $g->execute($dpNext);
            $gpsDays = array_map(function ($r) {
                return ['day' => $r['Day'], 'pings' => (int) $r['Pings'], 'first' => $r['FirstPing'], 'last' => $r['LastPing'],
                        'gpsMin' => ftc_f($r['GpsMin'], 1), 'gpsMax' => ftc_f($r['GpsMax'], 1),
                        'ecmMin' => ftc_f($r['EcmMin'], 1), 'ecmMax' => ftc_f($r['EcmMax'], 1)];
            }, $g->fetchAll(PDO::FETCH_ASSOC));
        }

        echo json_encode([
            'ok' => true,
            'cap' => $cap,
            'purchaseDiag' => $diag,
            'purchases' => array_map(function ($r) {
                return ['date' => $r['PurchaseDate'], 'location' => $r['Location'], 'litres' => ftc_f($r['Litres'], 1),
                        'totalCost' => ftc_f($r['TotalCost'], 2), 'costPerLitre' => ftc_f($r['CostPerLitre'], 4)];
            }, $purchaseRows),
            'trips' => array_map(function ($r) use ($res) {
                return ['id' => $r['id'], 'start' => $r['StartDT'], 'end' => $r['EndDT'],
                        'odoS' => ftc_f($r['OdometerStart'], 1), 'odoE' => ftc_f($r['OdometerEnd'], 1),
                        'odoSKm' => ftc_f($r['OdometerStartKm'], 1), 'odoEKm' => ftc_f($r['OdometerEndKm'], 1),
                        'mi' => ftc_f($r['MilesCalculated'], 1), 'km' => ftc_f($r['KilometersCalculated'], 1),
                        'g' => ftc_f($r['FuelG'], 2), 'l' => ftc_f($r['FuelL'], 2), 'mpg' => ftc_f($r['FuelEconomyMPG'], 2),
                        'status' => $res['items'][$r['id']]['status'], 'share' => $res['items'][$r['id']]['share']];
            }, $tripRows),
            'tripSummary' => ['used' => $res['used'], 'odoMi' => ftc_f($res['odoMi'], 1), 'odoKm' => ftc_f($res['odoKm'], 1),
                              'fuelG' => round($res['fuelG'], 2), 'fuelL' => round($res['fuelL'], 2),
                              'rawG' => round($res['rawG'], 2), 'rawL' => round($res['rawL'], 2)],
            'gpsDays' => $gpsDays,
        ]);
        exit;
    }

    $start = ftc_str($_GET['start'] ?? '');
    $end   = ftc_str($_GET['end'] ?? '');
    if (!ftc_valid_date($start) || !ftc_valid_date($end)) {
        $start = (new DateTime('first day of last month'))->format('Y-m-d');
        $end   = (new DateTime('last day of last month'))->format('Y-m-d');
    }
    if ($start > $end) { [$start, $end] = [$end, $start]; }
    $days = (int) ((strtotime($end) - strtotime($start)) / 86400) + 1;
    if ($days > FTC_MAX_DAYS) {
        echo json_encode(['ok' => false, 'error' => 'Please choose a range of ' . FTC_MAX_DAYS . ' days or less.']);
        exit;
    }
    $withGps = ($_GET['gps'] ?? '1') !== '0';
    $units = ftc_multi($_GET['unit'] ?? 'ALL');
    $owned = ftc_multi($_GET['vehicleType'] ?? 'ALL');

    $pdo = get_pdo();
    $params = [':startDt' => $start, ':endDt' => $end];
    $where = 'WHERE ftd.PeriodStartDate <= :endDt AND ftd.PeriodEndDate >= :startDt';
    ftc_in($where, $params, 'ftd.VehicleNumber', 'unit', $units);
    ftc_in($where, $params, 'va.Owned', 'owned', $owned);

    $gpsApply = $withGps ? "
        OUTER APPLY (
            SELECT COUNT(*) AS PingCount,
                   MAX(p.GPSOdometer) - MIN(p.GPSOdometer) AS GpsDelta,
                   MAX(p.ECMOdometer) - MIN(p.ECMOdometer) AS EcmDelta,
                   COUNT(p.GPSOdometer) AS GpsReadings
            FROM dbo.vGPSPosition p
            WHERE p.VehicleNumber = ftd.VehicleNumber
              AND p.GPSDateTime >= ftd.PeriodStartDate
              AND p.GPSDateTime < DATEADD(day, 1, ftd.PeriodEndDate)
        ) g" : '';
    $gpsCols = $withGps
        ? 'g.PingCount, g.GpsDelta, g.EcmDelta, g.GpsReadings'
        : 'CAST(NULL AS int) AS PingCount, CAST(NULL AS float) AS GpsDelta, CAST(NULL AS float) AS EcmDelta, CAST(NULL AS int) AS GpsReadings';

    $sql = "
        SELECT ftd.id, ftd.VehicleNumber,
               CONVERT(varchar(10), ftd.PeriodStartDate, 120) AS PeriodStartDate,
               CONVERT(varchar(10), ftd.PeriodEndDate, 120) AS PeriodEndDate,
               ftd.TotalMiles, ftd.TotalKm, ftd.TotalLitres, ftd.TotalGallons,
               va.Owned, va.Active AS AssetActive,
               $gpsCols
        FROM " . fuel_tax_src() . " ftd
        LEFT JOIN dbo.VehicleAssetInfo va ON va.Number = ftd.VehicleNumber
        $gpsApply
        $where
        ORDER BY CASE WHEN ISNUMERIC(ftd.VehicleNumber) = 1 THEN CAST(ftd.VehicleNumber AS INT) ELSE 999999999 END,
                 ftd.VehicleNumber, ftd.PeriodStartDate
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $mainRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Telematics records touching any of these tax periods, grouped per unit + period and
    // resolved (dedup / edge rules) by ftc_resolve_records().
    $recQuery = $pdo->prepare("
        SELECT ftd.VehicleNumber, CONVERT(varchar(10), ftd.PeriodStartDate, 120) AS PStart, CONVERT(varchar(10), ftd.PeriodEndDate, 120) AS PEnd,
               t.id, CONVERT(varchar(19), t.StartDateTime, 120) AS StartDT, CONVERT(varchar(19), t.EndDateTime, 120) AS EndDT,
               t.OdometerStart, t.OdometerEnd, t.OdometerStartKm, t.OdometerEndKm, t.FuelG, t.FuelL
        FROM " . fuel_tax_src() . " ftd
        LEFT JOIN dbo.VehicleAssetInfo va ON va.Number = ftd.VehicleNumber
        JOIN dbo.vTruckData t ON t.VehicleNumber = ftd.VehicleNumber
             AND t.StartDateTime < DATEADD(day, 1, ftd.PeriodEndDate) AND t.EndDateTime >= ftd.PeriodStartDate
        $where
        ORDER BY ftd.VehicleNumber, ftd.PeriodStartDate, t.StartDateTime, t.id");
    $recQuery->execute($params);
    $recsByKey = [];
    while ($rr = $recQuery->fetch(PDO::FETCH_ASSOC)) {
        $rr['id'] = ftc_rec_id($rr);
        $recsByKey[$rr['VehicleNumber'] . '|' . $rr['PStart'] . '|' . $rr['PEnd']][] = $rr;
    }

    $MI_TO_KM = 1.609344;
    $rows = [];
    foreach ($mainRows as $r) {
        $pings = (int) ($r['PingCount'] ?? 0);
        $key = $r['VehicleNumber'] . '|' . $r['PeriodStartDate'] . '|' . $r['PeriodEndDate'];
        $tel = ftc_resolve_records($recsByKey[$key] ?? [], $r['PeriodStartDate'] . ' 00:00:00',
                                   (new DateTime($r['PeriodEndDate']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00');
        $trips = $tel['used'];
        // GPS and ECM odometer distance are separate sources (each is MAX - MIN of its own
        // odometer across the period's pings); neither stands in for the other.
        $gpsMi = ($withGps && $pings > 0 && (int) $r['GpsReadings'] > 0) ? max(0.0, (float) $r['GpsDelta']) : null;
        $ecmMi = ($withGps && $pings > 0 && $r['EcmDelta'] !== null) ? max(0.0, (float) $r['EcmDelta']) : null;
        $rows[] = [
            'id'        => (int) $r['id'],
            'unit'      => $r['VehicleNumber'],
            'owned'     => $r['Owned'],
            'active'    => $r['AssetActive'] === null ? null : (int) $r['AssetActive'],
            'start'     => $r['PeriodStartDate'],
            'end'       => $r['PeriodEndDate'],
            // Fuel Reporting
            'fMi'       => ftc_f($r['TotalMiles'], 1),
            'fKm'       => ftc_f($r['TotalKm'], 1),
            'fL'        => ftc_f($r['TotalLitres'], 1),
            'fG'        => ftc_f($r['TotalGallons'], 1),
            // Telematics: records fully inside the period (see header); null when there are none
            'trips'     => $trips,
            'spanning'  => $tel['spanning'],
            'tMi'       => $trips > 0 && $tel['odoMi'] !== null ? round($tel['odoMi'], 1) : null,
            'tKm'       => $trips > 0 && $tel['odoKm'] !== null ? round($tel['odoKm'], 1) : null,
            'tL'        => $trips > 0 ? round($tel['fuelL'], 1) : null,
            'tG'        => $trips > 0 ? round($tel['fuelG'], 1) : null,
            'tRawL'     => $trips > 0 ? round($tel['rawL'], 1) : null,
            'tRawG'     => $trips > 0 ? round($tel['rawG'], 1) : null,
            // GPS odometer
            'pings'     => $withGps ? $pings : null,
            'gMi'       => $gpsMi !== null ? round($gpsMi, 1) : null,
            'gKm'       => $gpsMi !== null ? round($gpsMi * $MI_TO_KM, 1) : null,
            'eMi'       => $ecmMi !== null ? round($ecmMi, 1) : null,
            'eKm'       => $ecmMi !== null ? round($ecmMi * $MI_TO_KM, 1) : null,
        ];
    }
    echo json_encode(['ok' => true, 'start' => $start, 'end' => $end, 'gps' => $withGps, 'rows' => $rows]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Query failed: ' . safe_err($e)]);
}
