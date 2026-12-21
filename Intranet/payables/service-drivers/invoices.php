<?php
// Driver / Truck Utilization > Service Driver Invoices.
// No id: the list of imported invoices. With ?id=<InvoiceID>: that invoice's shifts checked against TMW orders and PeopleNet GPS
// (dbo.vServiceDriverShiftCheck), and a per-driver summary. Read only (report_ro).
$pageTitle = 'Service Driver Invoices';
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
if (!user_can_access_page('utilization-service-revenue')) require_page_access('utilization-service-invoices');   // also used by the utilization-service-revenue page
require __DIR__ . '/lib.php';
$pdo = get_pdo();

$err = '';
$id = (int)($_GET['id'] ?? 0);
$invoices = [];
$inv = null;
$shifts = [];
$checkedAt = '';
$counts = [];      // list: saved check counts per "vendor|invoice"
$note = '';
// Invoice adjustment / charge columns (added with the movement columns); older tables lack them.
$newInv = false;
try { $newInv = (bool)$pdo->query("SELECT COL_LENGTH('dbo.ServiceDriverInvoice', 'AdjustmentHours')")->fetchColumn(); } catch (Throwable $e) {}
$INV_X = $newInv ? "ShiftHours, AdjustmentHours, BonusInAmount, OtherCharges, Notes"
                 : "CAST(NULL AS decimal(8,2)) AS ShiftHours, CAST(NULL AS decimal(8,2)) AS AdjustmentHours, CAST(NULL AS bit) AS BonusInAmount, CAST(NULL AS decimal(12,2)) AS OtherCharges, CAST(NULL AS varchar(1000)) AS Notes";

// TMW legs per shift (saved by sql/90 from dbo.OrderLegs). Older saved copies lack the columns: the page then shows blanks.
$LEGS_SNAP = ", [Leg Count] AS LegCount, [Leg Loaded Mi] AS LegLoaded, [Leg Empty Mi] AS LegEmpty, CONVERT(varchar(19), [Leg First Start], 120) AS LegFirst, CONVERT(varchar(19), [Leg Last End], 120) AS LegLast, [Leg Start Gap Min] AS LegStartGap, [Leg End Gap Min] AS LegEndGap";
$LEGS_NULL = ", CAST(NULL AS int) AS LegCount, CAST(NULL AS int) AS LegLoaded, CAST(NULL AS int) AS LegEmpty, CAST(NULL AS varchar(19)) AS LegFirst, CAST(NULL AS varchar(19)) AS LegLast, CAST(NULL AS int) AS LegStartGap, CAST(NULL AS int) AS LegEndGap";
// The shift check (orders + GPS per shift) is slow to calculate, so it is saved per invoice (sql/90) and only recalculated when needed.
$SC = "ShiftID, CONVERT(varchar(10), [Work Date], 23) AS WorkDate, [Driver] AS Driver, [Full Name] AS FullName,
       [TMW Driver ID] AS TmwId, [PNet Driver ID] AS PnetId,
       CONVERT(varchar(19), [Shift Start], 120) AS ShiftStart, CONVERT(varchar(19), [Shift End], 120) AS ShiftEnd, Overnight, Hours,
       [Stops In Shift] AS StopsIn, [Stops Outside Shift] AS StopsOut, Pickups, Deliveries,
       CONVERT(varchar(19), [First Stop], 120) AS FirstStop, CONVERT(varchar(19), [Last Stop], 120) AS LastStop, Tractor,
       CONVERT(varchar(19), [GPS First], 120) AS GpsFirst, CONVERT(varchar(19), [GPS Last], 120) AS GpsLast,
       [GPS Records] AS GpsRecords, [GPS Vehicles] AS GpsVehicles, [GPS Hours] AS GpsHours, [Hours Over GPS] AS OverGps,
       [Start Gap Min] AS StartGap, [End Gap Min] AS EndGap, [Check Status] AS CheckStatus,
       CONVERT(varchar(19), [First Moving], 120) AS FirstMoving, CONVERT(varchar(19), [Last Moving], 120) AS LastMoving, [Pre-trip Min] AS PreTrip, [Post-trip Min] AS PostTrip,
       [Start To Moving Min] AS StartToMoving, [Stopped To End Min] AS StoppedToEnd, [Driving Span Hours] AS DrivingSpan";

/** Ontario statutory holidays for a year (Y-m-d => name); a holiday on a weekend is also taken on the next weekday. Nobody bills these, so they never count as a missing day. */
function sd_holidays(int $y): array {
    $h = [];
    $add = function ($d, $n) use (&$h) { $h[$d] = $n; };
    $nth = function ($m, $dow, $n) use ($y) { $t = strtotime(sprintf('%04d-%02d-01', $y, $m)); $c = 0; for ($i = 0; $i < 31; $i++) { $x = strtotime("+$i day", $t); if ((int)date('n', $x) !== $m) break; if ((int)date('w', $x) === $dow && ++$c === $n) return date('Y-m-d', $x); } return null; };
    $fixed = [[1, 1, "New Year's Day"], [7, 1, 'Canada Day'], [12, 25, 'Christmas Day'], [12, 26, 'Boxing Day']];
    foreach ($fixed as [$m, $d, $n]) {
        $t = strtotime(sprintf('%04d-%02d-%02d', $y, $m, $d)); $add(date('Y-m-d', $t), $n);
        $w = (int)date('w', $t);
        if ($w === 6) $add(date('Y-m-d', strtotime('+2 day', $t)), $n); elseif ($w === 0) $add(date('Y-m-d', strtotime('+1 day', $t)), $n);
        if ($m === 12 && $d === 26 && $w >= 5) $add(date('Y-m-d', strtotime('+2 day', $t)), $n);   // Boxing Day Fri/Sat: Christmas takes the Monday
    }
    $add($nth(2, 1, 3), 'Family Day'); $add($nth(8, 1, 1), 'Civic Holiday'); $add($nth(9, 1, 1), 'Labour Day'); $add($nth(10, 1, 2), 'Thanksgiving');
    $vd = strtotime("$y-05-24"); while ((int)date('w', $vd) !== 1) $vd = strtotime('-1 day', $vd); $add(date('Y-m-d', $vd), 'Victoria Day');
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
    $hh = (19 * $a + $b - $d - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $hh - $k) % 7; $m2 = intdiv($a + 11 * $hh + 22 * $l, 451);
    $mo = intdiv($hh + $l - 7 * $m2 + 114, 31); $da = (($hh + $l - 7 * $m2 + 114) % 31) + 1;
    $add(date('Y-m-d', strtotime(sprintf('%04d-%02d-%02d', $y, $mo, $da) . ' -2 day')), 'Good Friday');
    return $h;
}
function sd_nonbilling_day(string $d): bool {
    static $cache = []; $y = (int)substr($d, 0, 4);
    if (!isset($cache[$y])) $cache[$y] = sd_holidays($y);
    return (int)date('w', strtotime($d)) === 0 || isset($cache[$y][$d]);
}
/** True when the saved copy of this invoice's check is missing or out of date. */
function sd_snapshot_stale(PDO $ro, array $inv): bool {
    $c = $ro->prepare("
        SELECT (SELECT COUNT(*) FROM dbo.ServiceDriverShiftCheckSnap WHERE Vendor = :v1 AND InvoiceNumber = :n1) AS Snap,
               (SELECT COUNT(*) FROM dbo.ServiceDriverShift WHERE InvoiceID = :i1) AS Shifts,
               (SELECT DATEDIFF(hour, MAX(CheckedAt), SYSDATETIME()) FROM dbo.ServiceDriverShiftCheckSnap WHERE Vendor = :v2 AND InvoiceNumber = :n2) AS AgeH,
               (SELECT COUNT(*) FROM dbo.ServiceDriverShiftCheckSnap s JOIN dbo.ServiceDriverMap m ON m.Vendor = s.Vendor AND m.DriverName = s.[Driver]
                 WHERE s.Vendor = :v3 AND s.InvoiceNumber = :n3
                   AND (ISNULL(s.[TMW Driver ID], '') <> ISNULL(m.TMWDriverID, '') OR ISNULL(s.[PNet Driver ID], '') <> ISNULL(m.PNetDriverID, ''))) AS MapDiff,
               (SELECT COUNT(*) FROM sys.objects o WHERE o.object_id = OBJECT_ID('dbo.vServiceDriverShiftCheck')
                 AND o.modify_date > (SELECT MAX(CheckedAt) FROM dbo.ServiceDriverShiftCheckSnap WHERE Vendor = :v4 AND InvoiceNumber = :n4)) AS ViewNewer");
    $c->execute([':v1' => $inv['Vendor'], ':n1' => $inv['InvoiceNumber'], ':i1' => (int)$inv['InvoiceID'], ':v2' => $inv['Vendor'], ':n2' => $inv['InvoiceNumber'], ':v3' => $inv['Vendor'], ':n3' => $inv['InvoiceNumber'], ':v4' => $inv['Vendor'], ':n4' => $inv['InvoiceNumber']]);
    $r = $c->fetch() ?: [];
    if ((int)($r['Snap'] ?? 0) === 0 || (int)$r['Snap'] !== (int)$r['Shifts'] || (int)$r['MapDiff'] > 0 || (int)($r['ViewNewer'] ?? 0) > 0) return true;   // ViewNewer: the check view's rules were changed after this copy was made
    $recent = $inv['PeriodEnd'] !== null && $inv['PeriodEnd'] !== '' && strtotime($inv['PeriodEnd']) >= time() - 30 * 86400;
    return $recent && (int)$r['AgeH'] >= 6;   // orders and GPS are still arriving for a recent period
}

try {
    if ($id > 0) {
        $st = $pdo->prepare("
            SELECT InvoiceID, Vendor, VendorName, InvoiceNumber, CONVERT(varchar(10), InvoiceDate, 23) AS InvoiceDate, CONVERT(varchar(10), DueDate, 23) AS DueDate,
                   Terms, CONVERT(varchar(10), PeriodStart, 23) AS PeriodStart, CONVERT(varchar(10), PeriodEnd, 23) AS PeriodEnd,
                   ShiftCount, TotalHours, Bonus, Amount, HourlyRate, HST, Total, SourceFile, $INV_X
            FROM dbo.ServiceDriverInvoice WHERE InvoiceID = :id");
        $st->execute([':id' => $id]);
        $inv = $st->fetch() ?: null;
        if ($inv) {
            $done = false;
            try {
                $force = isset($_GET['recheck']);
                if ($force || sd_snapshot_stale($pdo, $inv)) {
                    get_pdo_fuel()->exec("EXEC dbo.RefreshServiceDriverShiftCheck @InvoiceID = " . (int)$inv['InvoiceID']);
                }
                try {
                    $st = $pdo->prepare("SELECT $SC$LEGS_SNAP FROM dbo.ServiceDriverShiftCheckSnap WHERE Vendor = :v AND InvoiceNumber = :n ORDER BY [Work Date], [Driver], [Shift Start]");
                    $st->execute([':v' => $inv['Vendor'], ':n' => $inv['InvoiceNumber']]);
                } catch (Throwable $e6) {   // saved copy made before the legs columns (re-run sql/90)
                    $st = $pdo->prepare("SELECT $SC$LEGS_NULL FROM dbo.ServiceDriverShiftCheckSnap WHERE Vendor = :v AND InvoiceNumber = :n ORDER BY [Work Date], [Driver], [Shift Start]");
                    $st->execute([':v' => $inv['Vendor'], ':n' => $inv['InvoiceNumber']]);
                }
                $shifts = $st->fetchAll();
                $ca = $pdo->prepare("SELECT CONVERT(varchar(19), MAX(CheckedAt), 120) FROM dbo.ServiceDriverShiftCheckSnap WHERE Vendor = :v AND InvoiceNumber = :n");
                $ca->execute([':v' => $inv['Vendor'], ':n' => $inv['InvoiceNumber']]);
                $checkedAt = (string)$ca->fetchColumn();
                $done = true;
            } catch (Throwable $e1) {
                $note = 'The saved shift check is not set up yet (run sql/90), so it is being calculated live, which is slow. ' . safe_err($e1);
            }
            if (!$done) {
                // Live view: the view looks up GPS for every row it returns, so it is always filtered on the invoice.
                $st = $pdo->prepare("SELECT $SC$LEGS_NULL FROM dbo.vServiceDriverShiftCheck WHERE Vendor = :v AND InvoiceNumber = :n ORDER BY [Work Date], [Driver], [Shift Start]");
                $st->execute([':v' => $inv['Vendor'], ':n' => $inv['InvoiceNumber']]);
                $shifts = $st->fetchAll();
            }
        } else {
            $err = 'That invoice was not found.';
        }
    }
    if ($id <= 0 || !$inv) {
        $invoices = $pdo->query("
            SELECT InvoiceID, Vendor, VendorName, InvoiceNumber, CONVERT(varchar(10), InvoiceDate, 23) AS InvoiceDate, CONVERT(varchar(10), DueDate, 23) AS DueDate,
                   CONVERT(varchar(10), PeriodStart, 23) AS PeriodStart, CONVERT(varchar(10), PeriodEnd, 23) AS PeriodEnd,
                   ShiftCount, TotalHours, Bonus, Amount, HourlyRate, HST, Total, $INV_X
            FROM dbo.ServiceDriverInvoice ORDER BY PeriodEnd DESC, InvoiceID DESC")->fetchAll();
        try {   // saved counts: no recalculation here, so the list is always quick
            try {   // a shift marked correct (sql/126) no longer counts as one to look at
                $cr = $pdo->query("
                    SELECT s.Vendor, s.InvoiceNumber, COUNT(*) AS Total, SUM(CASE WHEN s.[Check Status] = 'OK' OR r.ReviewID IS NOT NULL THEN 1 ELSE 0 END) AS Ok,
                           SUM(CASE WHEN s.[Check Status] = 'Review' AND r.ReviewID IS NULL THEN 1 ELSE 0 END) AS Review, SUM(CASE WHEN s.[Check Status] = 'Not mapped' AND r.ReviewID IS NULL THEN 1 ELSE 0 END) AS NotMapped
                    FROM dbo.ServiceDriverShiftCheckSnap s
                    LEFT JOIN dbo.ServiceDriverShiftReview r ON r.Vendor = s.Vendor AND r.InvoiceNumber = s.InvoiceNumber AND r.Driver = s.[Driver] AND r.WorkDate = s.[Work Date] AND r.ShiftStart = ISNULL(s.[Shift Start], '19000101')
                    GROUP BY s.Vendor, s.InvoiceNumber")->fetchAll();
            } catch (Throwable $e7) {
                $cr = $pdo->query("
                    SELECT Vendor, InvoiceNumber, COUNT(*) AS Total, SUM(CASE WHEN [Check Status] = 'OK' THEN 1 ELSE 0 END) AS Ok,
                           SUM(CASE WHEN [Check Status] = 'Review' THEN 1 ELSE 0 END) AS Review, SUM(CASE WHEN [Check Status] = 'Not mapped' THEN 1 ELSE 0 END) AS NotMapped
                    FROM dbo.ServiceDriverShiftCheckSnap GROUP BY Vendor, InvoiceNumber")->fetchAll();
            }
            foreach ($cr as $c) {
                $counts[$c['Vendor'] . '|' . $c['InvoiceNumber']] = $c;
            }
        } catch (Throwable $e2) { $note = 'The saved shift check is not set up yet (run sql/90).'; }
    }
} catch (Throwable $e) {
    $err = 'The service driver tables could not be read -- has the service driver import (Task 21) been set up, and SELECT granted to report_ro? ' . safe_err($e);
}

// ---- TMW legs per shift, worked out here from dbo.OrderLegs when the saved check carries none (older sql/90 has no leg columns)
if ($inv && $shifts) {
    $anyLeg = false; foreach ($shifts as $s_) { if ($s_['LegCount'] !== null && $s_['LegCount'] !== '') { $anyLeg = true; break; } }
    if (!$anyLeg) {
        try {
            $byDrv = [];
            foreach ($shifts as $s_) { $t_ = trim((string)$s_['TmwId']); if ($t_ !== '') $byDrv[$t_] = true; }
            $lo = null; $hi = null;
            foreach ($shifts as $s_) { $a_ = strtotime((string)$s_['ShiftStart']); $b_ = strtotime((string)$s_['ShiftEnd']); if ($a_) $lo = $lo === null ? $a_ : min($lo, $a_); if ($b_) $hi = $hi === null ? $b_ : max($hi, $b_); }
            if ($byDrv && $lo !== null && $hi !== null) {
                $ids = array_keys($byDrv); $ph = []; $bind = [':ws' => date('Y-m-d H:i:s', $lo - 86400), ':we' => date('Y-m-d H:i:s', $hi + 86400)];
                foreach ($ids as $i_ => $d_) { $ph[] = ':d' . $i_; $bind[':d' . $i_] = $d_; }
                $lq = $pdo->prepare("SELECT [Driver ID] AS Drv, CONVERT(varchar(19), [Leg Start], 120) AS LS, CONVERT(varchar(19), [Leg End], 120) AS LE, [Loaded Miles] AS LM, [Empty Miles] AS EM
                                     FROM dbo.OrderLegs WHERE [Status] IN ('STD','CMP') AND [Driver ID] IN (" . implode(',', $ph) . ") AND [Leg Start] < :we AND ISNULL([Leg End], SYSDATETIME()) > :ws");
                $lq->execute($bind);
                $legsBy = [];
                foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $l_) $legsBy[trim($l_['Drv'])][] = $l_;
                foreach ($shifts as &$s_) {
                    $a_ = strtotime((string)$s_['ShiftStart']); $b_ = strtotime((string)$s_['ShiftEnd']);
                    $t_ = trim((string)$s_['TmwId']);
                    if ($t_ === '' || !$a_ || !$b_) continue;
                    $n_ = 0; $lm_ = 0.0; $em_ = 0.0; $f_ = null; $e_ = null;
                    foreach ($legsBy[$t_] ?? [] as $l_) {
                        $ls_ = strtotime($l_['LS']); $le_ = $l_['LE'] ? strtotime($l_['LE']) : time();
                        if ($ls_ < $b_ && $le_ > $a_) { $n_++; $lm_ += (float)$l_['LM']; $em_ += (float)$l_['EM']; if ($f_ === null || $ls_ < $f_) $f_ = $ls_; if ($e_ === null || $le_ > $e_) $e_ = $le_; }
                    }
                    $s_['LegCount'] = $n_; $s_['LegLoaded'] = (int)round($lm_); $s_['LegEmpty'] = (int)round($em_);
                    $s_['LegFirst'] = $f_ ? date('Y-m-d H:i:s', $f_) : null; $s_['LegLast'] = $e_ ? date('Y-m-d H:i:s', $e_) : null;
                    $s_['LegStartGap'] = $f_ ? (int)round(($f_ - $a_) / 60) : null; $s_['LegEndGap'] = $e_ ? (int)round(($b_ - $e_) / 60) : null;
                }
                unset($s_);
            }
        } catch (Throwable $eL) { /* no SELECT on dbo.OrderLegs (sql/93): leg columns stay blank */ }
    }
}

// ---- shifts marked correct (sql/126): the check status stays as calculated, the review sits beside it
$reviewsOn = false; $reviewKey = function (array $s) { return $s['Driver'] . '|' . $s['WorkDate'] . '|' . ($s['ShiftStart'] ?: '1900-01-01 00:00:00'); };
if ($inv && $shifts) {
    try {
        $rs = $pdo->prepare("SELECT Driver, CONVERT(varchar(10), WorkDate, 23) AS WorkDate, CONVERT(varchar(19), ShiftStart, 120) AS ShiftStart, StatusAtReview, Note, ReviewedBy, CONVERT(varchar(16), ReviewedOn, 120) AS ReviewedOn
                             FROM dbo.ServiceDriverShiftReview WHERE Vendor = :v AND InvoiceNumber = :n");
        $rs->execute([':v' => $inv['Vendor'], ':n' => $inv['InvoiceNumber']]);
        $revs = []; foreach ($rs->fetchAll() as $r) $revs[$reviewKey($r)] = $r;
        $reviewsOn = true;
        foreach ($shifts as &$sx) { $sx['Rev'] = $revs[$reviewKey($sx)] ?? null; } unset($sx);
    } catch (Throwable $e8) { $reviewsOn = false; }
}

// ---- per-driver summary and invoice reconciliation (detail view)
$drivers = [];
$sumHours = 0.0; $sumShifts = count($shifts); $statusCount = [];
foreach ($shifts as $s) {
    $d = $s['Driver'];
    if (!isset($drivers[$d])) $drivers[$d] = ['name' => $d, 'full' => (string)$s['FullName'], 'shifts' => 0, 'hours' => 0.0, 'gps' => 0.0, 'gpsN' => 0, 'stops' => 0, 'review' => 0, 'attn' => 0, 'over' => 0.0, 'days' => []];
    $drivers[$d]['shifts']++;
    $drivers[$d]['hours'] += (float)$s['Hours'];
    if ($s['GpsHours'] !== null && $s['GpsHours'] !== '') { $drivers[$d]['gps'] += (float)$s['GpsHours']; $drivers[$d]['gpsN']++; }
    $drivers[$d]['stops'] += (int)$s['StopsIn'];
    $isRev = !empty($s['Rev']) && $s['CheckStatus'] !== 'OK';
    if ($s['CheckStatus'] === 'Review' && !$isRev) $drivers[$d]['review']++;
    if ($s['CheckStatus'] !== 'OK' && !$isRev) $drivers[$d]['attn']++;
    if ($s['OverGps'] !== null && $s['OverGps'] !== '' && (float)$s['OverGps'] > 0) $drivers[$d]['over'] += (float)$s['OverGps'];
    $sumHours += (float)$s['Hours'];
    $sk = $isRev ? 'Reviewed' : $s['CheckStatus'];
    $statusCount[$sk] = ($statusCount[$sk] ?? 0) + 1;
}
ksort($drivers);

$breadcrumb = '<a href="' . BASE_URL . '/payables/">Payables</a> / '
    . ($inv ? '<a href="' . BASE_URL . '/payables/service-drivers/invoices.php">Service Driver Invoices</a> / ' . h($inv['InvoiceNumber']) : 'Service Driver Invoices');
require __DIR__ . '/../../includes/header.php';
?>
<style>
.topbar { background: #17212B; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; } .topbar .breadcrumb a { text-decoration: none; } .topbar .breadcrumb a:hover { text-decoration: underline; }
.page { max-width: none; padding-top: 0; }
.dim { color: var(--ink-soft); }
.sd-cards { display: flex; flex-wrap: wrap; gap: 4px 24px; margin: 0 0 8px; }
.sd-cards div { min-width: 90px; }
.sd-cards b { display: block; font-size: 10px; font-weight: 600; color: var(--ink-soft); text-transform: uppercase; letter-spacing: .04em; }
.sd-cards span { font-size: 14px; font-weight: 600; font-variant-numeric: tabular-nums; }
.sd-recon { font-size: 12.5px; margin: 0 0 8px; padding: 4px 10px; border-left: 3px solid var(--success); background: var(--success-soft); }
.sd-recon.bad { border-left-color: var(--fail); background: var(--fail-soft); }
.sd-tabrow { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 0 18px; margin: 0 0 8px; border-bottom: 1px solid var(--line); }
.sd-tabs { display: flex; gap: 4px; margin: 0; }
.sd-tabs button { font: inherit; font-size: 14px; font-weight: 600; padding: 5px 14px; background: none; border: 1px solid transparent; border-bottom: none; color: var(--ink-soft); cursor: pointer; margin-bottom: -1px; }
.sd-tabs button.on { background: var(--panel); border-color: var(--line); color: var(--ink); }
.sd-hdr[hidden] { display: none; }
/* filter bars: the Telematics reports' header, same classes and measurements (maintenance/_style.php) */
.sd-hdr { --navy: #12233d; --navy2: #1c3457; --amber: #e8964a; position: relative; min-height: 44px; box-sizing: border-box; padding: 14px 44px 12px 20px; margin: 0 -24px 8px; background: var(--navy); color: #f2ede1; display: flex; flex-direction: column; gap: 10px; justify-content: center; border-bottom: 3px solid var(--amber); font-family: 'Helvetica Neue', Arial, sans-serif; font-size: 11.5px; line-height: normal; }
.sd-hdr.collapsed { padding-top: 10px; padding-bottom: 10px; } .sd-hdr.collapsed .controls { display: none; }
.sd-hdr .filters-toggle { position: absolute; top: 50%; right: 14px; transform: translateY(-50%); width: 26px; height: 26px; padding: 0; background: rgba(255,255,255,.08); border: 1px solid #33507a; border-radius: 6px; color: #d8dee8; cursor: pointer; display: flex; align-items: center; justify-content: center; }
.sd-hdr .filters-toggle:hover { background: rgba(255,255,255,.16); } .sd-hdr .filters-toggle svg { width: 13px; height: 13px; transition: transform .15s ease; } .sd-hdr.collapsed .filters-toggle svg { transform: rotate(180deg); }
.sd-hdr .controls { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 10px; }
.sd-hdr .control-group { display: flex; flex-direction: column; align-items: center; justify-content: flex-start; gap: 4px; padding: 6px 10px; border: 1px solid #33507a; border-radius: 8px; background: rgba(28,52,87,.35); }
.sd-hdr .control-group-label { font-size: 9px; text-transform: uppercase; letter-spacing: .07em; color: #9aa5bb; white-space: nowrap; text-align: center; }
.sd-hdr .control-group-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; justify-content: center; }
.sd-hdr .unit-select { background: var(--navy2); color: #d8dee8; border: 1px solid #33507a; border-radius: 6px; padding: 4px 8px; font-size: 11.5px; font-family: 'Helvetica Neue', Arial, sans-serif; cursor: pointer; max-width: 200px; }
.sd-hdr .text-input { background: #0e1a2e; color: #f2ede1; border: 1px solid #33507a; border-radius: 5px; padding: 4px 8px; font-size: 11.5px; font-family: 'Helvetica Neue', Arial, sans-serif; min-width: 150px; }
.sd-hdr .text-input::placeholder { color: #7f8ba3; }
.sd-hdr .small-btn { background: var(--navy2); color: #d8dee8; border: 1px solid #33507a; border-radius: 6px; padding: 5px 8px; font-size: 11px; font-weight: 700; cursor: pointer; font-family: 'Helvetica Neue', Arial, sans-serif; }
.sd-hdr .count-note { font-size: 11px; color: #9aa5bb; }
.sd-hdr select:focus, .sd-hdr input:focus, .sd-hdr button:focus { outline: 2px solid var(--amber); }
.sd-hdr .sd-cols summary { background: var(--navy2); color: #d8dee8; border: 1px solid #33507a; border-radius: 6px; padding: 4px 8px; font-size: 11.5px; cursor: pointer; list-style: none; }
.sd-hdr .sd-cols > div { color: #1b2430; font-size: 12.5px; text-transform: none; letter-spacing: 0; }
.sd-cols { position: relative; }
.sd-cols summary { cursor: pointer; font-size: 13px; padding: 5px 10px; border: 1px solid var(--line); background: var(--panel); list-style: none; }
.sd-cols summary::after { content: " \25BE"; }
.sd-cols > div { position: absolute; z-index: 30; top: 100%; left: 0; margin-top: 2px; padding: 8px 12px; background: var(--panel); border: 1px solid var(--line); box-shadow: 0 4px 14px rgba(0,0,0,.18); white-space: nowrap; display: flex; flex-direction: column; gap: 6px; }
#shTable.hide-ord .g-ord, #shTable.hide-gps .g-gps, #shTable.hide-leg .g-leg, #shTable.hide-gap .g-gap { display: none; }
#shTable .mv { display: none; }
#shTable.show-mv .mv { display: table-cell; }
.sd-table td { padding: 3px 8px; line-height: 1.25; vertical-align: middle; }
.sd-table th { padding: 5px 8px; }
.sd-table .pill { padding: 1px 8px 1px 6px; font-size: 12px; }
.sd-table td.num, .sd-table th.num { text-align: right; font-family: var(--font-mono); }
.sd-table td.ctr, .sd-table th.ctr { text-align: center; }
.sd-table td.bad { color: var(--fail); font-weight: 600; }
.sd-gap-ok td { background: var(--success-soft) !important; color: var(--ink-soft) !important; border-top-color: var(--success) !important; border-bottom-color: var(--success) !important; }
.sd-gap td { background: var(--fail-soft); color: var(--fail); padding: 5px 12px; font-size: 12.5px; border-top: 1px dashed var(--fail); border-bottom: 1px dashed var(--fail); }
.sd-table td.warn { color: var(--nodata); font-weight: 600; }
.sd-table td.dim { color: var(--ink-soft); }
.sd-table thead th { cursor: pointer; user-select: none; }
/* column groups on the shift table: billed | orders | GPS logged in | GPS moving | gaps */
#shTable .g1 { border-left: 2px solid var(--line); }
#shTable thead th.g-bill { box-shadow: inset 0 -3px 0 #3b78c8; } #shTable thead th.g-ord { box-shadow: inset 0 -3px 0 #7b5ea7; }
#shTable thead th.g-gps { box-shadow: inset 0 -3px 0 #5b8f7b; } #shTable thead th.g-mov { box-shadow: inset 0 -3px 0 #2e8b57; } #shTable thead th.g-leg { box-shadow: inset 0 -3px 0 #3a8fb7; } #shTable td.g-leg { background: rgba(58, 143, 183, .07); }
#shTable thead th.g-gap { box-shadow: inset 0 -3px 0 #d6a028; }
#shTable td.g-bill { background: rgba(59, 120, 200, .06); } #shTable td.g-ord { background: rgba(123, 94, 167, .06); } #shTable td.g-gps { background: rgba(91, 143, 123, .07); }
#shTable td.g-mov { background: rgba(46, 139, 87, .07); } #shTable td.g-gap { background: rgba(214, 160, 40, .08); }
.sd-groups { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 12px; color: var(--ink-soft); margin: 0 0 4px; }
.sd-groups i { display: inline-block; width: 18px; height: 4px; margin-right: 4px; vertical-align: 2px; }
/* billed / orders / GPS on one time axis, inside the GPS layer */
.tl { position: relative; margin: 2px 0 10px; max-width: 1100px; }
.tl-axis { position: relative; height: 16px; margin-left: 130px; font-size: 10.5px; color: var(--ink-soft); }
.tl-axis span { position: absolute; transform: translateX(-50%); white-space: nowrap; }
.tl-row { display: flex; align-items: center; height: 26px; }
.tl-name { width: 130px; flex: none; font-size: 12px; font-weight: 600; line-height: 1.1; }
.tl-name .dim { font-weight: 400; font-size: 10.5px; display: block; }
.tl-track { position: relative; flex: 1; height: 20px; }
.tl-bar { position: absolute; top: 0; height: 20px; border-radius: 3px; opacity: .85; }
.tl-bar.bill { background: #3b78c8; } .tl-bar.ord { background: #7b5ea7; } .tl-bar.gps { background: #5b8f7b; } .tl-bar.mov { background: #2e8b57; } .tl-bar.legL { background: #7b5ea7; } .tl-bar.legE { background: #9aa5b1; }
.sg-legs { margin: 0 0 8px; max-width: 1100px; max-height: 150px; overflow: auto; border: 1px solid var(--line); }
.sg-table tr.sg-empty td { color: var(--ink-soft); }
.tl-bar.out { background: #d6a028; }
.tl-lab { z-index: 2; position: absolute; top: 3px; padding: 0 5px; font-size: 11.5px; font-weight: 600; white-space: nowrap; color: #fff; text-shadow: 0 0 3px rgba(0,0,0,.6); }
.tl-lab.r { text-align: right; }
.tl-bar.trip { background: repeating-linear-gradient(45deg, rgba(255,255,255,.5) 0 4px, rgba(0,0,0,.32) 4px 8px); opacity: 1; border-radius: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.tl-bar.trip span { font-size: 11px; font-weight: 700; color: #fff; background: rgba(0,0,0,.55); padding: 0 4px; border-radius: 2px; white-space: nowrap; }
.tl-note { font-size: 11px; color: var(--ink-soft); margin: 2px 0 0 130px; }
.tl-lab.dk { color: var(--ink); text-shadow: none; font-weight: 600; }
.tl-grid { position: absolute; top: 16px; bottom: 0; width: 1px; background: var(--line); opacity: .6; pointer-events: none; }
.tl-edge { position: absolute; top: 16px; bottom: 0; width: 0; border-left: 2px dashed #3b78c8; pointer-events: none; }
.sd-table thead th:hover { text-decoration: underline; }
.sd-table thead th.s-asc::after { content: " \25B2"; font-size: 9px; }
.sd-table thead th.s-desc::after { content: " \25BC"; font-size: 9px; }
.sd-table tr.sd-open > td { background: rgba(60, 120, 200, .10); }
.sd-table tr.sd-detail > td { padding: 6px 10px 10px 24px; white-space: normal; background: var(--panel); border-bottom: 2px solid var(--line); }
.sg-head { display: flex; justify-content: space-between; align-items: center; font-size: 12.5px; margin: 0 0 4px; position: sticky; left: 0; }
.sg-wrap { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-start; }
.sg-map { flex: 1 1 380px; min-width: 340px; height: 262px; border: 1px solid var(--line); background: #e8ecef; }
.sg-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; vertical-align: 0; border: 1px solid #fff; box-shadow: 0 0 0 1px rgba(0,0,0,.25); }
.sg-dot.trip { background: repeating-linear-gradient(45deg, #fff 0 2px, #6b7280 2px 4px); }
.sg-cov { white-space: nowrap; }
.sg-cov .sg-dot { margin-right: 3px; }
.sg-table tr.sg-row { cursor: pointer; }
.sg-table tr.sg-row:hover td { background: rgba(60, 120, 200, .14); }
.sg-map-btn { font-size: 12.5px; font-weight: 600; padding: 2px 12px; border: 1px solid var(--line); border-radius: 4px; text-decoration: none; background: var(--panel); }
.sg-scroll { max-height: 260px; overflow: auto; border: 1px solid var(--line); flex: 0 1 auto; max-width: 100%; }
.sg-table { width: 100%; }
.sg-table th { position: sticky; top: 0; background: var(--panel); z-index: 1; }
.sg-table th, .sg-table td { padding: 2px 8px; line-height: 1.2; white-space: nowrap; font-size: 12px; }
.sg-table td.num, .sg-table th.num { text-align: right; }
.sg-table td.bad { color: var(--fail); font-weight: 600; }
.sg-table tr.sg-out td { background: rgba(214, 160, 40, .16); }
.sd-table tr.sd-total td { font-weight: 700; border-top: 2px solid var(--ink); }
.sd-table tbody tr.sd-link { cursor: pointer; }
.sd-table tbody tr.sd-link:hover td { background: var(--accent-soft); }
.sd-link-a { color: var(--accent); font-weight: 600; text-decoration: none; }
.sd-red { color: var(--fail); }
.rv-btn { font: inherit; font-size: 11.5px; padding: 1px 8px; margin-left: 4px; border: 1px solid var(--line); background: var(--panel); border-radius: 3px; cursor: pointer; }
.rv-note { font-size: 11.5px; margin-left: 4px; }
#rvPanel { position: fixed; z-index: 60; width: 340px; max-width: 94vw; padding: 12px 14px; background: var(--panel); border: 1px solid var(--line); box-shadow: 0 6px 22px rgba(0,0,0,.28); font-size: 13px; }
#gpPanel { position: fixed; z-index: 60; width: 340px; max-width: 94vw; padding: 12px 14px; background: var(--panel); border: 1px solid var(--line); box-shadow: 0 6px 22px rgba(0,0,0,.28); font-size: 13px; }
#rvPanel[hidden] { display: none; }
#gpPanel[hidden] { display: none; }
#rvPanel textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 5px 8px; margin: 6px 0; }
#gpPanel textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 13px; padding: 5px 8px; margin: 6px 0; }
#rvPanel .rv-btns { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; } #rvPanel .rv-msg { color: var(--fail); font-size: 12px; }
#gpPanel .rv-btns { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; } #gpPanel .rv-msg { color: var(--fail); font-size: 12px; }
.sd-note { font-size: 12px; color: var(--ink-soft); margin: 8px 0 0; }
</style>

<?php if ($err !== ''): ?><p class="empty"><?= h($err) ?></p><?php endif; ?>
<?php if ($note !== ''): ?><p class="sd-note"><?= h($note) ?></p><?php endif; ?>

<script>
// Click a column heading to sort (again to reverse). Cells sort by data-v when present, else by what they show (h:mm, +26 m, $1,234.50, 7:48 AM, text). Blanks last.
window.sdSortable = function (table, before) {
  "use strict";
  var sc = -1, sd = 1;
  function val(td) {
    if (!td) return null;
    var v = td.hasAttribute("data-v") ? td.getAttribute("data-v") : td.textContent.trim();
    if (v === "") return null;
    var m;
    if ((m = /^([+-]?)(\d+):(\d\d) (AM|PM)(?: ([+-]1))?$/.exec(v))) { var h = parseInt(m[2], 10) % 12 + (m[4] === "PM" ? 12 : 0); return h * 60 + parseInt(m[3], 10) + (m[5] ? parseInt(m[5], 10) * 1440 : 0); }
    if ((m = /^([+-]?)(\d+):(\d\d)$/.exec(v))) return (m[1] === "-" ? -1 : 1) * (parseInt(m[2], 10) * 60 + parseInt(m[3], 10));
    if ((m = /^[+-]?\$?-?[\d,]*\.?\d+/.exec(v)) && /^[+\-$\d]/.test(v) && !/^\d{4}-\d\d-\d\d/.test(v)) { var n = parseFloat(m[0].replace(/[$,+]/g, "")); if (!isNaN(n)) return n; }
    return v.toLowerCase();
  }
  table.tHead.addEventListener("click", function (e) {
    var th = e.target.closest("th"); if (!th) return;
    var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
    sd = (sc === idx) ? -sd : 1; sc = idx;
    Array.prototype.forEach.call(th.parentNode.children, function (t) { t.classList.remove("s-asc", "s-desc"); });
    th.classList.add(sd === 1 ? "s-asc" : "s-desc");
    if (before) before();
    var tb = table.tBodies[0], all = Array.prototype.slice.call(tb.children);
    var tail = all.filter(function (r) { return r.classList.contains("sd-total"); });
    all.forEach(function (r) { if (r.classList.contains("sd-gap")) { r.setAttribute("data-away", "1"); } });   // the missing-invoice lines only make sense in period order
    var rs = all.filter(function (r) { return tail.indexOf(r) < 0 && !r.classList.contains("sd-detail") && !r.classList.contains("sd-gap"); });
    var keyed = rs.map(function (r, i) { return { r: r, i: i, v: val(r.children[idx]) }; });
    keyed.sort(function (a, b) {
      if (a.v === null || b.v === null) return a.v === b.v ? a.i - b.i : (a.v === null ? 1 : -1);
      var c = (typeof a.v === "number" && typeof b.v === "number") ? a.v - b.v : String(a.v).localeCompare(String(b.v), undefined, { numeric: true });
      return c ? c * sd : a.i - b.i;
    });
    keyed.forEach(function (k) { tb.appendChild(k.r); });
    tail.forEach(function (r) { tb.appendChild(r); });
  });
};
</script>
<?php if (!$inv): ?>
<?php if (!$invoices && $err === ''): ?><p class="empty">No invoices have been imported yet.</p><?php endif; ?>
<?php if ($invoices):
    $vendors = []; $months = [];
    foreach ($invoices as $r) {
        $vendors[(string)$r['Vendor']] = (string)($r['VendorName'] ?: $r['Vendor']);
        if ($r['PeriodStart'] && $r['PeriodEnd']) {
            for ($m = strtotime(substr($r['PeriodStart'], 0, 7) . '-01'); $m <= strtotime($r['PeriodEnd']); $m = strtotime('+1 month', $m)) $months[date('Y-m', $m)] = date('M Y', $m);
        }
    }
    asort($vendors); krsort($months);
    // Missing invoices: for each vendor, the days between one invoice's period end and the next invoice's period start that no invoice covers.
    // Keyed by the later invoice so the line sits just below it in the newest-first list.
    $gaps = []; $byV = [];
    foreach ($invoices as $r) { if ($r['PeriodStart'] && $r['PeriodEnd']) $byV[(string)$r['Vendor']][] = $r; }
    foreach ($byV as $v => $list) {
        usort($list, function ($a, $b) { return strcmp($a['PeriodStart'], $b['PeriodStart']) ?: strcmp($a['PeriodEnd'], $b['PeriodEnd']); });
        $reach = null;   // the furthest period end seen so far, so an overlapping or long invoice does not leave a false gap
        foreach ($list as $r) {
            if ($reach !== null && strtotime($r['PeriodStart']) - strtotime($reach) > 86400 * 1.5) {
                $from = date('Y-m-d', strtotime($reach . ' +1 day')); $to = date('Y-m-d', strtotime($r['PeriodStart'] . ' -1 day'));
                // Sundays and statutory holidays are not billed, so one at either edge of the gap (Saturday-ending week, Monday-starting week) is not a missing day
                while ($from <= $to && sd_nonbilling_day($from)) $from = date('Y-m-d', strtotime($from . ' +1 day'));
                while ($from <= $to && sd_nonbilling_day($to)) $to = date('Y-m-d', strtotime($to . ' -1 day'));
                if ($from > $to) { if ($reach === null || strcmp($r['PeriodEnd'], $reach) > 0) $reach = $r['PeriodEnd']; continue; }
                $gaps[(int)$r['InvoiceID']] = ['vendor' => $v, 'name' => (string)($r['VendorName'] ?: $r['Vendor']), 'from' => $from, 'to' => $to, 'days' => (int)round((strtotime($to) - strtotime($from)) / 86400) + 1];
            }
            if ($reach === null || strcmp($r['PeriodEnd'], $reach) > 0) $reach = $r['PeriodEnd'];
        }
    }
    // Gaps marked fine (sql/127): a mark for the same vendor that covers every day of the gap
    $gapOkOn = false; $gapsOpen = count($gaps);
    try {
        $okRows = $pdo->query("SELECT Vendor, CONVERT(varchar(10), FromDate, 23) AS F, CONVERT(varchar(10), ToDate, 23) AS T, Note, ReviewedBy, CONVERT(varchar(16), ReviewedOn, 120) AS ReviewedOn FROM dbo.ServiceDriverGapOK")->fetchAll();
        $gapOkOn = true;
        foreach ($gaps as $k_ => &$g_) {
            foreach ($okRows as $o_) { if ((string)$o_['Vendor'] === (string)$g_['vendor'] && $o_['F'] <= $g_['from'] && $o_['T'] >= $g_['to']) { $g_['ok'] = $o_; break; } }
        }
        unset($g_);
        $gapsOpen = 0; foreach ($gaps as $g_) { if (empty($g_['ok'])) $gapsOpen++; }
    } catch (Throwable $eg) {}
    ?>
<?php if (!empty($gapOkOn)): ?>
<div id="gpPanel" hidden>
    <b id="gpTitle"></b>
    <textarea id="gpNote" rows="3" maxlength="300" placeholder="Why no invoice is needed (optional), e.g. no service drivers used"></textarea>
    <div class="rv-btns"><button type="button" class="btn" id="gpSave">Mark OK</button><button type="button" id="gpClear" hidden>Remove mark</button><button type="button" id="gpCancel">Cancel</button><span class="rv-msg" id="gpMsg"></span></div>
</div>
<?php endif; ?>
<header class="sd-hdr" id="lsBar">
<button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>
<div class="controls">
<div class="control-group"><span class="control-group-label">Search</span><div class="control-group-row"><input type="text" id="lsSearch" class="text-input" style="width:210px" placeholder="Invoice #, vendor..."></div></div>
<div class="control-group"><span class="control-group-label">Vendor</span><div class="control-group-row"><select id="lsVendor" class="unit-select"><option value="">All vendors</option><?php foreach ($vendors as $k => $nm): ?><option value="<?= h($k) ?>"><?= h($nm) ?></option><?php endforeach; ?></select></div></div>
<div class="control-group"><span class="control-group-label">Period</span><div class="control-group-row"><select id="lsPeriod" class="unit-select"><option value="">Any period</option><?php foreach ($months as $k => $nm): ?><option value="<?= h($k) ?>"><?= h($nm) ?></option><?php endforeach; ?></select></div></div>
<div class="control-group"><span class="control-group-label">Checks</span><div class="control-group-row"><select id="lsCheck" class="unit-select"><option value="">All</option><option value="attn">Shifts to look at</option><option value="none">Not checked yet</option><?php if ($gaps): ?><option value="gap">Missing invoices (<?= (int)$gapsOpen ?>)</option><?php endif; ?></select></div></div>
<div class="control-group"><span class="control-group-label">&nbsp;</span><div class="control-group-row" style="min-height:24px !important"><button type="button" id="lsClear" class="small-btn">Clear</button> <span id="lsCount" class="count-note"></span></div></div>
</div>
</header>
<div class="table-scroll table-fill" data-fit-below>
<table class="report-table sd-table" id="sdList">
<thead><tr>
    <th>Vendor</th><th>Invoice #</th><th>Invoice Date</th><th>Period</th><th class="num">Shifts</th><th class="num">Hours</th><th class="num" title="Hours billed but not on a shift line (negative: the shift lines add up to more than Total Hours)">Adjust</th>
    <th class="num">Rate</th><th class="num">Bonus</th><th class="num" title="Hotel, meals, training and similar charges from the invoice notes">Other</th><th class="num">Amount</th><th class="num">HST</th><th class="num">Total</th><th>Shifts to look at</th>
</tr></thead>
<tbody>
<?php foreach ($invoices as $r): $href = '?id=' . (int)$r['InvoiceID']; ?>
<?php $cc = $counts[$r['Vendor'] . '|' . $r['InvoiceNumber']] ?? null; ?>
<tr class="sd-link" data-href="<?= h($href) ?>" data-id="<?= (int)$r['InvoiceID'] ?>" data-vendor="<?= h($r['Vendor']) ?>" data-pstart="<?= h(substr((string)$r['PeriodStart'], 0, 7)) ?>" data-pend="<?= h(substr((string)$r['PeriodEnd'], 0, 7)) ?>" data-chk="<?= !$cc ? 'none' : (((int)$cc['Total'] - (int)$cc['Ok']) > 0 ? 'attn' : 'ok') ?>" data-q="<?= h(strtolower($r['InvoiceNumber'] . ' ' . $r['VendorName'] . ' ' . $r['Vendor'])) ?>">
    <td><?= h($r['VendorName'] ?: $r['Vendor']) ?></td>
    <td><a class="sd-link-a" href="<?= h($href) ?>"<?= trim((string)$r['Notes']) !== '' ? ' title="' . h($r['Notes']) . '"' : '' ?>><?= h($r['InvoiceNumber']) ?></a><?= trim((string)$r['Notes']) !== '' ? ' <span class="dim" title="' . h($r['Notes']) . '">&#9432;</span>' : '' ?></td>
    <td data-v="<?= h($r['InvoiceDate']) ?>"><?= h(sd_date($r['InvoiceDate'])) ?></td>
    <td data-v="<?= h($r['PeriodEnd']) ?>"><?= h(sd_date($r['PeriodStart'], false)) ?> &ndash; <?= h(sd_date($r['PeriodEnd'])) ?></td>
    <td class="num"><?= h($r['ShiftCount']) ?></td>
    <td class="num"><?= h(sd_hm($r['TotalHours'])) ?></td>
    <?php $adj = ($r['AdjustmentHours'] !== null && $r['AdjustmentHours'] !== '') ? (float)$r['AdjustmentHours'] : null; ?>
    <td class="num <?= $adj !== null && $adj < -0.005 ? 'bad' : ($adj !== null && $adj > 0.005 ? 'warn' : '') ?>" title="<?= $adj !== null && $adj < -0.005 ? 'The shift lines add up to more than Total Hours: a billing error to query' : ($adj !== null && $adj > 0.005 ? 'Hours billed that are not on a shift line' : '') ?>"><?= $adj !== null && abs($adj) > 0.005 ? h(sd_hm($adj, true)) : '' ?></td>
    <td class="num"><?= h(sd_money($r['HourlyRate'])) ?></td>
    <td class="num"><?= $r['Bonus'] !== null && (float)$r['Bonus'] != 0 ? h(sd_money($r['Bonus'])) : '' ?></td>
    <td class="num"><?= $r['OtherCharges'] !== null && (float)$r['OtherCharges'] != 0 ? h(sd_money($r['OtherCharges'])) : '' ?></td>
    <td class="num"><?= h(sd_money($r['Amount'])) ?></td>
    <td class="num"><?= h(sd_money($r['HST'])) ?></td>
    <td class="num"><?= h(sd_money($r['Total'])) ?></td>
    <?php $c = $counts[$r['Vendor'] . '|' . $r['InvoiceNumber']] ?? null; ?>
    <td class="sd-cnt"<?= $c ? ' data-v="' . ((int)$c['Total'] - (int)$c['Ok']) . '"' : '' ?>>
        <?php
        if (!$c): ?><span class="dim">not checked yet</span>
        <?php else: $bad = (int)$c['Total'] - (int)$c['Ok'];
            if ($bad === 0): ?><span class="pill pill-success"><span class="pill-dot" aria-hidden="true"></span>All <?= (int)$c['Total'] ?> OK</span>
            <?php else: ?><span class="pill <?= (int)$c['Review'] > 0 ? 'pill-failed' : 'pill-nodata' ?>"><span class="pill-dot" aria-hidden="true"></span><?= $bad ?> of <?= (int)$c['Total'] ?></span>
                <?php if ((int)$c['Review'] > 0): ?> <span class="dim"><?= (int)$c['Review'] ?> to review</span><?php endif; ?><?php if ((int)$c['NotMapped'] > 0): ?> <span class="dim"><?= (int)$c['NotMapped'] ?> not mapped</span><?php endif; ?>
            <?php endif; endif; ?></td>
</tr>
<?php if (isset($gaps[(int)$r['InvoiceID']])): $g = $gaps[(int)$r['InvoiceID']]; ?>
<?php $gok = $g['ok'] ?? null; $gnote = $gok ? trim((string)$gok['Note']) : ''; ?>
<tr class="sd-gap<?= $gok ? ' sd-gap-ok' : '' ?>" data-vendor="<?= h($g['vendor']) ?>" data-pstart="<?= h(substr($g['from'], 0, 7)) ?>" data-pend="<?= h(substr($g['to'], 0, 7)) ?>" data-chk="gap" data-ok="<?= $gok ? '1' : '0' ?>" data-q="">
    <td colspan="14"><?php if ($gok): ?>&#10003; <b>No invoice needed</b> &mdash; <?= h($g['name']) ?>: <?= h(sd_date($g['from'], false)) ?> &ndash; <?= h(sd_date($g['to'])) ?> (<?= (int)$g['days'] ?> day<?= $g['days'] === 1 ? '' : 's' ?>)<?= $gnote !== '' ? ' &mdash; ' . h($gnote) : '' ?> <span class="dim" title="<?= h('Marked by ' . $gok['ReviewedBy'] . ' on ' . $gok['ReviewedOn']) ?>">(<?= h($gok['ReviewedBy']) ?>)</span><?php else: ?>&#9888; <b>Missing invoice</b> &mdash; <?= h($g['name']) ?>: nothing covers <?= h(sd_date($g['from'], false)) ?> &ndash; <?= h(sd_date($g['to'])) ?> (<?= (int)$g['days'] ?> day<?= $g['days'] === 1 ? '' : 's' ?>)<?php endif; ?>
        <?php if ($gapOkOn): ?><button type="button" class="rv-btn gp-btn" data-vendor="<?= h($g['vendor']) ?>" data-from="<?= h($g['from']) ?>" data-to="<?= h($g['to']) ?>" data-note="<?= h($gok['Note'] ?? '') ?>" data-has="<?= $gok ? '1' : '0' ?>"><?= $gok ? 'Edit' : 'Mark OK' ?></button><?php endif; ?></td>
</tr>
<?php endif; ?>
<?php endforeach; ?>
</tbody>
</table>
</div>
<p class="sd-note">A red <b>Missing invoice</b> line is a stretch of days between two of a vendor's invoices that no invoice period covers. The lines show in the newest-first order only; sorting by a column hides them until the page is reloaded. Click an invoice to see each shift checked against the TMW orders and the PeopleNet GPS. The check is saved the first time an invoice is opened, so the list stays quick.</p>
<script>
(function () {
  "use strict";
  var allRows = Array.prototype.slice.call(document.querySelectorAll("#sdList tbody tr")), rows = allRows.filter(function (tr) { return !tr.classList.contains("sd-gap"); });
  var gapRows = allRows.filter(function (tr) { return tr.classList.contains("sd-gap"); });
  rows.forEach(function (tr) { tr.addEventListener("click", function (e) { if (!e.target.closest("a")) location.href = tr.getAttribute("data-href"); }); });
  window.sdSortable(document.getElementById("sdList"), function () { gapRows.forEach(function (tr) { tr.setAttribute("data-away", "1"); }); lsApply(); });
  var lsS = document.getElementById("lsSearch"), lsV = document.getElementById("lsVendor"), lsP = document.getElementById("lsPeriod"), lsC = document.getElementById("lsCheck");
  function lsApply() {
    var q = lsS.value.trim().toLowerCase(), n = 0;
    rows.forEach(function (tr) {
      var hide = (q && tr.getAttribute("data-q").indexOf(q) < 0) || (lsV.value && tr.getAttribute("data-vendor") !== lsV.value)
        || (lsP.value && !(tr.getAttribute("data-pstart") <= lsP.value && lsP.value <= tr.getAttribute("data-pend")))
        || (lsC.value && lsC.value !== "gap" && tr.getAttribute("data-chk") !== lsC.value);
      tr.hidden = !!hide; if (!hide) n++;
    });
    var gn = 0;
    gapRows.forEach(function (tr) {
      var away = tr.getAttribute("data-away") === "1";
      var hide = away || q || (lsV.value && tr.getAttribute("data-vendor") !== lsV.value)
        || (lsP.value && !(tr.getAttribute("data-pstart") <= lsP.value && lsP.value <= tr.getAttribute("data-pend")))
        || (lsC.value && (lsC.value !== "gap" || tr.getAttribute("data-ok") === "1"));
      tr.hidden = !!hide; if (!hide && tr.getAttribute("data-ok") !== "1") gn++;
    });
    if (lsC.value === "gap") { rows.forEach(function (tr) { tr.hidden = true; }); n = 0; }
    document.getElementById("lsCount").textContent = lsC.value === "gap" ? gn + " missing invoice" + (gn === 1 ? "" : "s") : "Showing " + n + " of " + rows.length + (gn ? " \u00b7 " + gn + " missing" : "");
  }
  [lsS, lsV, lsP, lsC].forEach(function (c) { c.addEventListener(c === lsS ? "input" : "change", lsApply); });
  document.getElementById("lsClear").addEventListener("click", function () { lsS.value = ""; lsV.value = ""; lsP.value = ""; lsC.value = ""; lsApply(); });
  lsApply();
  (function () {   // mark a missing-invoice gap as fine (sql/127)
    var pn = document.getElementById("gpPanel"); if (!pn) return;
    var t = document.getElementById("gpNote"), m = document.getElementById("gpMsg"), clr = document.getElementById("gpClear"), cur = null;
    function close() { pn.hidden = true; cur = null; }
    document.getElementById("sdList").addEventListener("click", function (e) {
      var b = e.target.closest(".gp-btn"); if (!b) return;
      cur = b; t.value = b.getAttribute("data-note") || ""; m.textContent = ""; clr.hidden = b.getAttribute("data-has") !== "1";
      document.getElementById("gpTitle").textContent = b.getAttribute("data-vendor") + " \u00b7 " + b.getAttribute("data-from") + " to " + b.getAttribute("data-to");
      var r = b.getBoundingClientRect(); pn.hidden = false;
      pn.style.top = Math.max(8, Math.min(r.bottom + 4, window.innerHeight - pn.offsetHeight - 8)) + "px"; pn.style.left = Math.max(8, Math.min(r.left, window.innerWidth - 350)) + "px";
      t.focus();
    });
    function send(action) {
      if (!cur) return; m.textContent = "Saving\u2026";
      var f = new URLSearchParams({action: action, vendor: cur.getAttribute("data-vendor"), from: cur.getAttribute("data-from"), to: cur.getAttribute("data-to"), note: t.value});
      fetch("gap-save.php", {method: "POST", credentials: "same-origin", headers: {"Content-Type": "application/x-www-form-urlencoded"}, body: f.toString()})
        .then(function (r) { return r.json().then(function (j) { return j; }, function () { return {success: false, error: "Unexpected reply from the server"}; }); }, function () { return {success: false, error: "Could not reach the server"}; })
        .then(function (j) { if (!j.success) { m.textContent = j.error || "Not saved"; return; } window.location.reload(); });
    }
    document.getElementById("gpSave").addEventListener("click", function () { send("save"); });
    clr.addEventListener("click", function () { send("clear"); });
    document.getElementById("gpCancel").addEventListener("click", close);
    document.addEventListener("keydown", function (e) { if (e.key === "Escape") close(); });
  })();
})();
</script>
<?php endif; ?>

<?php else:
    $vend = $inv['VendorName'] ?: $inv['Vendor'];
    // The shifts should add up to the invoice's own shift lines; Total Hours can differ by an adjustment (hours billed but not on a shift line).
    $lineHours = ($inv['ShiftHours'] !== null && $inv['ShiftHours'] !== '') ? (float)$inv['ShiftHours'] : (float)$inv['TotalHours'];
    $adjH = ($inv['AdjustmentHours'] !== null && $inv['AdjustmentHours'] !== '') ? (float)$inv['AdjustmentHours'] : 0.0;
    $diffH = abs($sumHours - $lineHours);
    $okRecon = ($diffH < 0.01 && $sumShifts === (int)$inv['ShiftCount'] && $adjH >= -0.005);
?>
<div class="sd-cards">
    <div><b>Vendor</b><span><?= h($vend) ?></span></div>
    <div><b>Invoice</b><span><?= h($inv['InvoiceNumber']) ?></span></div>
    <div><b>Period</b><span><?= h(sd_date($inv['PeriodStart'], false)) ?> &ndash; <?= h(sd_date($inv['PeriodEnd'])) ?></span></div>
    <div><b>Invoice date</b><span><?= h(sd_date($inv['InvoiceDate'])) ?></span></div>
    <div><b>Due</b><span><?= h(sd_date($inv['DueDate'])) ?></span></div>
    <div><b>Shifts</b><span><?= h($inv['ShiftCount']) ?></span></div>
    <div><b>Hours</b><span><?= h(sd_hm($inv['TotalHours'])) ?></span></div>
    <?php if ($inv['AdjustmentHours'] !== null && abs((float)$inv['AdjustmentHours']) > 0.005): ?><div><b>Adjustment</b><span class="<?= (float)$inv['AdjustmentHours'] < 0 ? 'sd-red' : '' ?>"><?= h(sd_hm($inv['AdjustmentHours'], true)) ?></span></div><?php endif; ?>
    <div><b>Rate</b><span><?= h(sd_money($inv['HourlyRate'])) ?>/h</span></div>
    <?php if ($inv['Bonus'] !== null && (float)$inv['Bonus'] != 0): ?><div><b>Bonus</b><span><?= h(sd_money($inv['Bonus'])) ?></span><?php if ($inv['BonusInAmount'] !== null): ?><small class="dim"><?= $inv['BonusInAmount'] ? ' in Amount' : ' after HST' ?></small><?php endif; ?></div><?php endif; ?>
    <?php if ($inv['OtherCharges'] !== null && (float)$inv['OtherCharges'] != 0): ?><div><b>Other charges</b><span><?= h(sd_money($inv['OtherCharges'])) ?></span></div><?php endif; ?>
    <div><b>Amount</b><span><?= h(sd_money($inv['Amount'])) ?></span></div>
    <div><b>Total with HST</b><span><?= h(sd_money($inv['Total'])) ?></span></div>
</div>
<p class="sd-recon<?= $okRecon ? '' : ' bad' ?>">
    <span style="float:right"><?= $checkedAt !== '' ? 'Checked ' . h(sd_date($checkedAt, false)) . ' ' . h(sd_time($checkedAt)) . ' &middot; ' : 'Not checked yet &middot; ' ?><a href="?id=<?= (int)$inv['InvoiceID'] ?>&amp;recheck=1" title="Recalculate this invoice's orders and GPS now">Recheck now</a></span>
    <?php if ($diffH < 0.01 && $sumShifts === (int)$inv['ShiftCount']): ?>The <?= (int)$sumShifts ?> shifts add up to the invoice's shift lines: <?= h(sd_hm($sumHours)) ?> hours.
    <?php else: ?>The shifts do not add up to the invoice's shift lines: <?= (int)$sumShifts ?> shifts and <?= h(sd_hm($sumHours)) ?> hours here, against <?= h($inv['ShiftCount']) ?> shifts and <?= h(sd_hm($lineHours)) ?> hours on the invoice.<?php endif; ?>
    <?php if ($adjH > 0.005): ?> Total Hours is <?= h(sd_hm($inv['TotalHours'])) ?>: <?= h(sd_hm($adjH)) ?> hours are billed that are not on a shift line.<?php elseif ($adjH < -0.005): ?> <b>The shift lines exceed Total Hours by <?= h(sd_hm(-$adjH)) ?>: a billing error to query.</b><?php endif; ?>
    <?php $bits = []; foreach (['OK', 'Reviewed', 'Review', 'No orders', 'No GPS', 'No orders or GPS', 'Not mapped'] as $k) { if (!empty($statusCount[$k])) $bits[] = $statusCount[$k] . ' ' . $k; } if ($bits) echo ' Checks: ' . h(implode(', ', $bits)) . '.'; ?>
</p>

<?php if (trim((string)$inv['Notes']) !== ''): ?><p class="sd-note" style="margin:0 0 8px"><b>Invoice notes:</b> <?= h($inv['Notes']) ?></p><?php endif; ?>
<div class="sd-tabrow"><div class="sd-tabs"><button type="button" class="on" data-tab="shifts">Shifts</button><button type="button" data-tab="drivers">Drivers</button></div>
</div>
<header class="sd-hdr" id="shBar">
<button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>
<div class="controls">
<div class="control-group"><span class="control-group-label">Status</span><div class="control-group-row"><select id="fStatus" class="unit-select"><option value="">All</option><option value="__attn__">Needs a look (not OK)</option>
        <?php foreach ($statusCount as $k => $n): ?><option value="<?= h($k) ?>"><?= h($k) ?> (<?= (int)$n ?>)</option><?php endforeach; ?></select></div></div>
<div class="control-group"><span class="control-group-label">Driver</span><div class="control-group-row"><select id="fDriver" class="unit-select"><option value="">All</option><?php foreach ($drivers as $d): ?><option value="<?= h($d['name']) ?>"><?= h($d['name']) ?></option><?php endforeach; ?></select></div></div>
<div class="control-group"><span class="control-group-label">Sort</span><div class="control-group-row"><select id="fSort" class="unit-select"><option value="date">Date, then driver</option><option value="driver">Driver, then date</option></select></div></div>
<div class="control-group"><span class="control-group-label">Columns</span><div class="control-group-row"><details class="sd-cols" id="fCols"><summary>Column blocks</summary><div>
        <label><input type="checkbox" data-blk="ord" checked> Orders (TMW stops)</label>
        <label><input type="checkbox" data-blk="gps" checked> GPS logged in</label>
        <label><input type="checkbox" data-blk="mov" id="fMove"> Movement detail (first / last moving, pre- / post-trip)</label>
        <label><input type="checkbox" data-blk="leg" checked> TMW legs</label>
        <label><input type="checkbox" data-blk="gap" checked> Gaps vs billed</label>
    </div></details></div></div>
<div class="control-group"><span class="control-group-label">&nbsp;</span><div class="control-group-row" style="min-height:24px !important"><span id="shCount" class="count-note"></span></div></div>
</div>
</header>


<div id="tab-shifts">
<div class="sd-groups"><span><i style="background:#3b78c8"></i>Billed</span><span><i style="background:#7b5ea7"></i>Orders (TMW)</span><span><i style="background:#5b8f7b"></i>GPS logged in</span><span><i style="background:#2e8b57"></i>GPS moving</span><span><i style="background:#3a8fb7"></i>TMW legs</span><span><i style="background:#d6a028"></i>Billed vs GPS / legs</span><span>Click a driver to see the day on one timeline</span></div>
<div class="table-scroll table-fill" data-fit-below>
<table class="report-table sd-table" id="shTable">
<thead><tr>
    <th>Date</th><th>Driver</th><th>Billed Start</th><th>Billed End</th><th class="num">Billed Hours</th>
    <th class="num">Stops</th><th>First Stop</th><th>Last Stop</th><th>Tractor</th>
    <th>GPS First</th><th>GPS Last</th><th class="num">GPS Hours</th>
    <th class="mv" title="First GPS record with speed above 0">First Moving</th><th class="mv" title="Last GPS record with speed above 0">Last Moving</th>
    <th class="num mv" title="On the truck (logged in) before it first moved">Pre-trip</th><th class="num mv" title="Logged in after the last movement">Post-trip</th>
    <th class="num mv" title="First movement to last movement, stops included">Driving Hours</th>
    <th class="num mv" title="Billed start to first movement">Start To Moving</th><th class="num mv" title="Last movement to billed end">Stopped To End</th>
    <th class="num" title="TMW legs the driver ran in the shift (loaded and empty)">Legs</th><th class="num" title="Loaded miles on those legs">Loaded mi</th><th class="num" title="Empty miles on those legs">Empty mi</th>
    <th title="Start of the first TMW leg">First Leg</th><th title="End of the last TMW leg">Last Leg</th>
    <th class="num" title="Minutes from the billed start to the first GPS record. Positive: GPS started later than billed.">Start Gap</th>
    <th class="num" title="Minutes from the last GPS record to the billed end. Positive: billed after the last GPS record.">End Gap</th>
    <th class="num" title="Billed hours minus GPS hours. Positive: more hours billed than GPS shows.">Over GPS</th>
    <th class="num" title="Minutes from the billed start to the first TMW leg. Positive: legs started later than billed.">Leg Start Gap</th><th class="num" title="Minutes from the last TMW leg end to the billed end. Positive: billed after the last leg ended.">Leg End Gap</th>
    <th>Check</th>
</tr></thead>
<tbody id="shBody">
<?php foreach ($shifts as $s):
    $wd = $s['WorkDate'];
    $sg = ($s['StartGap'] !== null && $s['StartGap'] !== '') ? (int)$s['StartGap'] : null;
    $eg = ($s['EndGap'] !== null && $s['EndGap'] !== '') ? (int)$s['EndGap'] : null;
    $og = ($s['OverGps'] !== null && $s['OverGps'] !== '') ? (float)$s['OverGps'] : null;
    $stopTxt = (int)$s['StopsIn'] . ((int)$s['StopsOut'] > 0 ? ' (+' . (int)$s['StopsOut'] . ' outside)' : '');
?>
<?php $isRev = !empty($s['Rev']) && $s['CheckStatus'] !== 'OK'; ?>
<tr data-status="<?= h($isRev ? 'Reviewed' : $s['CheckStatus']) ?>" data-driver="<?= h($s['Driver']) ?>" data-date="<?= h($wd) ?>" data-start="<?= h($s['ShiftStart']) ?>">
    <td data-v="<?= h($wd) ?>"><?= h(sd_date($wd, false)) ?></td>
    <td title="<?= h(trim($s['FullName'] . ' ' . ($s['TmwId'] ? 'TMW ' . $s['TmwId'] : '') . ' ' . ($s['PnetId'] ? 'PNet ' . $s['PnetId'] : ''))) ?>"><a class="sd-link-a" href="gps.php?shift=<?= (int)$s['ShiftID'] ?>" data-shift="<?= (int)$s['ShiftID'] ?>" title="Show this driver's GPS records for the day"><?= h($s['Driver']) ?></a></td>
    <td data-v="<?= h($s['ShiftStart']) ?>"><?= h(sd_time($s['ShiftStart'], $wd)) ?></td>
    <td data-v="<?= h($s['ShiftEnd']) ?>"><?= h(sd_time($s['ShiftEnd'], $wd)) ?></td>
    <td class="num"><?= h(sd_hm($s['Hours'])) ?></td>
    <td class="num" title="Pickups <?= (int)$s['Pickups'] ?>, deliveries <?= (int)$s['Deliveries'] ?>"><?= h($stopTxt) ?></td>
    <td class="dim" data-v="<?= h($s['FirstStop']) ?>"><?= h(sd_time($s['FirstStop'], $wd)) ?></td>
    <td class="dim" data-v="<?= h($s['LastStop']) ?>"><?= h(sd_time($s['LastStop'], $wd)) ?></td>
    <td class="dim"><?= h($s['Tractor']) ?></td>
    <td class="dim" data-v="<?= h($s['GpsFirst']) ?>"><?= h(sd_time($s['GpsFirst'], $wd)) ?></td>
    <td class="dim" data-v="<?= h($s['GpsLast']) ?>"><?= h(sd_time($s['GpsLast'], $wd)) ?></td>
    <td class="num"><?= h(sd_hm($s['GpsHours'])) ?></td>
    <td class="dim mv" data-v="<?= h($s['FirstMoving']) ?>"><?= h(sd_time($s['FirstMoving'], $wd)) ?></td>
    <td class="dim mv" data-v="<?= h($s['LastMoving']) ?>"><?= h(sd_time($s['LastMoving'], $wd)) ?></td>
    <td class="num mv"><?= $s['PreTrip'] === null || $s['PreTrip'] === '' ? '' : h((int)$s['PreTrip'] . ' m') ?></td>
    <td class="num mv"><?= $s['PostTrip'] === null || $s['PostTrip'] === '' ? '' : h((int)$s['PostTrip'] . ' m') ?></td>
    <td class="num mv"><?= h(sd_hm($s['DrivingSpan'])) ?></td>
    <td class="num mv"><?= $s['StartToMoving'] === null || $s['StartToMoving'] === '' ? '' : h(((int)$s['StartToMoving'] > 0 ? '+' : '') . (int)$s['StartToMoving'] . ' m') ?></td>
    <td class="num mv"><?= $s['StoppedToEnd'] === null || $s['StoppedToEnd'] === '' ? '' : h(((int)$s['StoppedToEnd'] > 0 ? '+' : '') . (int)$s['StoppedToEnd'] . ' m') ?></td>
    <?php $lcn = ($s['LegCount'] !== null && $s['LegCount'] !== '') ? (int)$s['LegCount'] : null;
          $lsg = ($s['LegStartGap'] !== null && $s['LegStartGap'] !== '') ? (int)$s['LegStartGap'] : null; $leg_ = ($s['LegEndGap'] !== null && $s['LegEndGap'] !== '') ? (int)$s['LegEndGap'] : null; ?>
    <td class="num <?= $lcn === 0 && (float)$s['Hours'] > 0 ? 'bad' : '' ?>"<?= $lcn === 0 ? ' title="Billed, but TMW shows no legs for this driver in the shift"' : '' ?>><?= $lcn === null ? '' : $lcn ?></td>
    <td class="num"><?= $lcn ? h((int)$s['LegLoaded']) : '' ?></td>
    <td class="num"><?= $lcn ? h((int)$s['LegEmpty']) : '' ?></td>
    <td class="dim" data-v="<?= h($s['LegFirst']) ?>"><?= h(sd_time($s['LegFirst'], $wd)) ?></td>
    <td class="dim" data-v="<?= h($s['LegLast']) ?>"><?= h(sd_time($s['LegLast'], $wd)) ?></td>
    <td class="num <?= $sg !== null && $sg > 60 ? 'bad' : ($sg !== null && $sg < -60 ? 'warn' : '') ?>" <?= $sg !== null && $sg < -60 ? 'title="On GPS more than an hour before the billed start"' : '' ?>><?= $sg === null ? '' : h(($sg > 0 ? '+' : '') . $sg . ' m') ?></td>
    <td class="num <?= $eg !== null && $eg > 60 ? 'bad' : ($eg !== null && $eg < -60 ? 'warn' : '') ?>" <?= $eg !== null && $eg < -60 ? 'title="On GPS more than an hour after the billed end"' : '' ?>><?= $eg === null ? '' : h(($eg > 0 ? '+' : '') . $eg . ' m') ?></td>
    <td class="num <?= $og !== null && $og > 1 ? 'bad' : ($og !== null && ($og > 0.5 || $og < -1) ? 'warn' : '') ?>" <?= $og !== null && $og < -1 ? 'title="GPS shows over an hour more than was billed"' : '' ?>><?= $og === null ? '' : h(sd_hm($og, true)) ?></td>
    <td class="num <?= $lsg !== null && $lsg > 60 ? 'bad' : ($lsg !== null && $lsg < -60 ? 'warn' : '') ?>"><?= $lsg === null ? '' : h(($lsg > 0 ? '+' : '') . $lsg . ' m') ?></td>
    <td class="num <?= $leg_ !== null && $leg_ > 60 ? 'bad' : ($leg_ !== null && $leg_ < -60 ? 'warn' : '') ?>"><?= $leg_ === null ? '' : h(($leg_ > 0 ? '+' : '') . $leg_ . ' m') ?></td>
    <td class="rv-cell"><span class="rv-orig"<?= (!empty($s['Rev']) && $reviewsOn && $s['CheckStatus'] !== 'OK') ? ' hidden' : '' ?>><?= sd_status_pill($s['CheckStatus']) ?></span>
<?php if ($reviewsOn && $s['CheckStatus'] !== 'OK'): $rv = $s['Rev'] ?? null; ?>
        <?php if ($rv): ?><span class="pill pill-success rv-ok" title="<?= h('Marked correct by ' . $rv['ReviewedBy'] . ' on ' . $rv['ReviewedOn'] . ($rv['Note'] !== null && $rv['Note'] !== '' ? ': ' . $rv['Note'] : '')) ?>"><span class="pill-dot" aria-hidden="true"></span>OK</span><?php if (trim((string)$rv['Note']) !== ''): ?> <span class="dim rv-note"><?= h($rv['Note']) ?></span><?php endif; ?><?php endif; ?>
        <button type="button" class="rv-btn" data-driver="<?= h($s['Driver']) ?>" data-date="<?= h($wd) ?>" data-start="<?= h($s['ShiftStart']) ?>" data-status="<?= h($s['CheckStatus']) ?>" data-note="<?= h($rv['Note'] ?? '') ?>" data-has="<?= $rv ? '1' : '0' ?>"><?= $rv ? 'Edit' : 'Mark correct' ?></button>
<?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
</div>

<?php if ($reviewsOn): ?>
<div id="rvPanel" hidden>
    <b id="rvTitle"></b>
    <textarea id="rvNote" rows="3" maxlength="300" placeholder="Why this is correct (optional)"></textarea>
    <div class="rv-btns"><button type="button" class="btn" id="rvSave">Mark correct</button><button type="button" id="rvClear" hidden>Remove review</button><button type="button" id="rvCancel">Cancel</button><span class="rv-msg" id="rvMsg"></span></div>
</div>
<?php endif; ?>
<div id="tab-drivers" hidden>
<div class="table-scroll table-fill" data-fit-below>
<table class="report-table sd-table" id="drTbl">
<thead><tr>
    <th>Driver</th><th>Full Name</th><th class="num">Shifts</th><th class="num">Billed Hours</th><th class="num">GPS Hours</th><th class="num">Billed Over GPS</th>
    <th class="num">Stops</th><th class="num">To Review</th><th class="num">Not OK</th>
</tr></thead>
<tbody>
<?php $tot = ['shifts' => 0, 'hours' => 0.0, 'gps' => 0.0, 'over' => 0.0, 'stops' => 0, 'review' => 0, 'attn' => 0];
foreach ($drivers as $d): foreach ($tot as $k => $_) $tot[$k] += $d[$k]; ?>
<tr data-drv="<?= h($d['name']) ?>">
    <td><a class="sd-link-a" href="#" data-driver="<?= h($d['name']) ?>"><?= h($d['name']) ?></a></td>
    <td><?= h($d['full']) ?></td>
    <td class="num"><?= (int)$d['shifts'] ?></td>
    <td class="num"><?= h(sd_hm($d['hours'])) ?></td>
    <td class="num"><?= $d['gpsN'] > 0 ? h(sd_hm($d['gps'])) : '' ?></td>
    <td class="num <?= $d['over'] > 1 ? 'bad' : '' ?>"><?= $d['gpsN'] > 0 ? h(sd_hm($d['over'])) : '' ?></td>
    <td class="num"><?= (int)$d['stops'] ?></td>
    <td class="num c-rev <?= $d['review'] > 0 ? 'bad' : '' ?>"><?= (int)$d['review'] ?></td>
    <td class="num c-att <?= $d['attn'] > 0 ? 'warn' : '' ?>"><?= (int)$d['attn'] ?></td>
</tr>
<?php endforeach; ?>
<tr class="sd-total">
    <td>Total</td><td></td><td class="num"><?= (int)$tot['shifts'] ?></td><td class="num"><?= h(sd_hm($tot['hours'])) ?></td><td class="num"><?= h(sd_hm($tot['gps'])) ?></td>
    <td class="num"><?= h(sd_hm($tot['over'])) ?></td><td class="num"><?= (int)$tot['stops'] ?></td><td class="num" id="drTotRev"><?= (int)$tot['review'] ?></td><td class="num" id="drTotAtt"><?= (int)$tot['attn'] ?></td>
</tr>
</tbody>
</table>
</div>
<p class="sd-note">Billed Over GPS adds up only the shifts where more hours were billed than GPS shows. Click a driver to see that driver's shifts.</p>
</div>

<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<script>
(function () {
  "use strict";
  var body = document.getElementById("shBody");
  var fStatus = document.getElementById("fStatus"), fDriver = document.getElementById("fDriver"), fSort = document.getElementById("fSort");
  var rows = Array.prototype.slice.call(body.children);
  function apply() {
    var shown = 0;
    closeDetails();
    rows.forEach(function (tr) {
      var st = tr.getAttribute("data-status"), hide = false;
      if (fStatus.value === "__attn__") hide = st === "OK" || st === "Reviewed";
      else if (fStatus.value) hide = st !== fStatus.value;
      if (!hide && fDriver.value && tr.getAttribute("data-driver") !== fDriver.value) hide = true;
      tr.hidden = hide;
      if (!hide) shown++;
    });
    document.getElementById("shCount").textContent = "Showing " + shown + " of " + rows.length;
  }
  // The route map beside a shift's GPS records: first record green, last red, in-shift blue, outside the billed hours amber. Click a row to find it.
  function initMap(scope) {
    var el = scope.querySelector(".sg-map");
    if (!el || typeof L === "undefined") { if (el) el.textContent = "The map could not be loaded."; return; }
    var P = JSON.parse(el.getAttribute("data-pts") || "[]"), map = L.map(el), mk = {}, all = [], prev = null, fi = -1, li = -1;
    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", { subdomains: "abc", attribution: "&copy; OpenStreetMap", maxZoom: 19 }).addTo(map);
    P.forEach(function (p, i) {
      if (p.la === null) return;
      var ll = [p.la, p.lo]; all.push(ll); if (fi < 0) fi = i; li = i;
      if (prev) L.polyline([prev.ll, ll], { color: p["in"] && prev["in"] ? "#3b78c8" : "#d6a028", weight: 3, opacity: .85 }).addTo(map);
      prev = { ll: ll, "in": p["in"] };
    });
    P.forEach(function (p, i) {
      if (p.la === null) return;
      var end = i === fi || i === li, col = i === fi ? "#2e8b57" : (i === li ? "#b23a2e" : (p["in"] ? "#3b78c8" : "#d6a028"));
      var m = L.circleMarker([p.la, p.lo], { radius: end ? 7 : (p.mv ? 4 : 3), color: "#fff", weight: 1, fillColor: col, fillOpacity: 1 }).addTo(map);
      m.bindPopup("<b>" + p.t + "</b><br>" + (p.mv ? "Moving" : "Stopped") + (p.l ? "<br>" + p.l.replace(/&/g, "&amp;").replace(/</g, "&lt;") : ""));
      mk[i] = m;
    });
    if (all.length) map.fitBounds(all, { padding: [16, 16], maxZoom: 15 });
    scope.querySelector(".sg-scroll .sg-table tbody").addEventListener("click", function (e) {
      var tr = e.target.closest("tr"); if (!tr) return; var m = mk[tr.getAttribute("data-i")];
      if (m) { map.setView(m.getLatLng(), Math.max(map.getZoom(), 13)); m.openPopup(); }
    });
    setTimeout(function () { map.invalidateSize(); if (all.length) map.fitBounds(all, { padding: [16, 16], maxZoom: 15 }); }, 50);
  }
  function closeDetails() { body.querySelectorAll("tr.sd-detail").forEach(function (d) { d.remove(); }); body.querySelectorAll("tr.sd-open").forEach(function (t) { t.classList.remove("sd-open"); }); }
  // Click a driver: open that day's GPS records as a layer under the row (click again to close). The Map button in the layer opens the route map.
  body.addEventListener("click", function (e) {
    var a = e.target.closest("a[data-shift]");
    if (!a) return;
    e.preventDefault();
    var tr = a.closest("tr"), nx = tr.nextElementSibling;
    if (nx && nx.classList.contains("sd-detail")) { nx.remove(); tr.classList.remove("sd-open"); window.dispatchEvent(new Event("resize")); return; }
    var d = document.createElement("tr"), td = document.createElement("td");
    d.className = "sd-detail"; td.colSpan = tr.children.length; td.textContent = "Loading GPS records..."; d.appendChild(td);
    tr.parentNode.insertBefore(d, tr.nextSibling); tr.classList.add("sd-open");
    fetch("gps-rows.php?shift=" + encodeURIComponent(a.getAttribute("data-shift")) + "&_=" + Date.now(), { credentials: "same-origin", cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
      .then(function (h) { td.innerHTML = h; initMap(td); window.dispatchEvent(new Event("resize")); })
      .catch(function () { td.textContent = "The GPS records could not be loaded."; });
  });
  window.sdSortable(document.getElementById("shTable"), closeDetails);
  (function () {   // colour-group the columns so billed, orders and GPS can be read across
    var G = [[0, 5, "bill"], [5, 9, "ord"], [9, 12, "gps"], [12, 19, "mov"], [19, 24, "leg"], [24, 29, "gap"]];
    var tbl = document.getElementById("shTable");
    Array.prototype.forEach.call(tbl.querySelectorAll("tr"), function (tr) {
      if (tr.classList.contains("sd-detail")) return;
      G.forEach(function (g) { for (var i = g[0]; i < g[1]; i++) { var c = tr.children[i]; if (!c) continue; c.classList.add("g-" + g[2]); if (i === g[0] && i > 0) c.classList.add("g1"); } });
    });
  })();
  function sortRows() {
    closeDetails();
    var byDriver = fSort.value === "driver";
    rows.sort(function (a, b) {
      var ad = a.getAttribute("data-date"), bd = b.getAttribute("data-date"), an = a.getAttribute("data-driver"), bn = b.getAttribute("data-driver");
      var c = byDriver ? (an.localeCompare(bn) || ad.localeCompare(bd)) : (ad.localeCompare(bd) || an.localeCompare(bn));
      return c || a.getAttribute("data-start").localeCompare(b.getAttribute("data-start"));
    }).forEach(function (tr) { body.appendChild(tr); });
  }
  // Mark a flagged shift correct, with a note (saved in dbo.ServiceDriverShiftReview, sql/126)
  var rvPanel = document.getElementById("rvPanel"), rvCur = null;
  if (rvPanel) {
    var rvT = document.getElementById("rvNote"), rvM = document.getElementById("rvMsg"), rvClear = document.getElementById("rvClear");
    function rvClose() { rvPanel.hidden = true; rvCur = null; }
    body.addEventListener("click", function (e) {
      var b = e.target.closest(".rv-btn"); if (!b) return;
      rvCur = b; rvT.value = b.getAttribute("data-note") || ""; rvM.textContent = ""; rvClear.hidden = b.getAttribute("data-has") !== "1";
      document.getElementById("rvTitle").textContent = b.getAttribute("data-driver") + " \u00b7 " + b.getAttribute("data-date") + " \u00b7 " + b.getAttribute("data-status");
      var r = b.getBoundingClientRect(); rvPanel.hidden = false;
      rvPanel.style.top = Math.max(8, Math.min(r.bottom + 4, window.innerHeight - rvPanel.offsetHeight - 8)) + "px"; rvPanel.style.left = Math.max(8, Math.min(r.left, window.innerWidth - 350)) + "px";
      rvT.focus();
    });
    document.getElementById("rvCancel").addEventListener("click", rvClose);
    function rvSend(action) {
      var b = rvCur; if (!b) return; rvM.textContent = "Saving\u2026";
      var f = new URLSearchParams({action: action, vendor: <?= json_encode($inv['Vendor'] ?? '') ?>, invoice: <?= json_encode($inv['InvoiceNumber'] ?? '') ?>, driver: b.getAttribute("data-driver"), date: b.getAttribute("data-date"), start: b.getAttribute("data-start") || "", status: b.getAttribute("data-status"), note: rvT.value});
      fetch("review-save.php", {method: "POST", credentials: "same-origin", headers: {"Content-Type": "application/x-www-form-urlencoded"}, body: f.toString()})
        .then(function (r) { return r.json().then(function (j) { return j; }, function () { return {success: false, error: "Unexpected reply from the server"}; }); }, function () { return {success: false, error: "Could not reach the server"}; })
        .then(function (j) {
          if (!j.success) { rvM.textContent = j.error || "Not saved"; return; }
          var tr = b.closest("tr"), cell = b.closest("td"), on = action === "save", note = rvT.value.trim();
          tr.setAttribute("data-status", on ? "Reviewed" : b.getAttribute("data-status"));
          Array.prototype.forEach.call(cell.querySelectorAll(".rv-ok, .rv-note"), function (x) { x.parentNode.removeChild(x); });
          var og = cell.querySelector(".rv-orig"); if (og) og.hidden = on;
          if (on) {
            var ok = document.createElement("span"); ok.className = "pill pill-success rv-ok"; ok.title = "Marked correct" + (note ? ": " + note : ""); ok.innerHTML = '<span class="pill-dot" aria-hidden="true"></span>OK';
            b.parentNode.insertBefore(ok, b);
            if (note) { var n = document.createElement("span"); n.className = "dim rv-note"; n.textContent = note; b.parentNode.insertBefore(n, b); }
          }
          b.setAttribute("data-note", on ? note : ""); b.setAttribute("data-has", on ? "1" : "0"); b.textContent = on ? "Edit" : "Mark correct";
          rvClose(); apply(); updDrv();
        });
    }
    // keep the Drivers tab's To Review / Not OK counts in step with the shift rows after a review is saved or removed
    function updDrv() {
      var cnt = {}, tr = 0, ta = 0;
      Array.prototype.forEach.call(body.querySelectorAll("tr[data-driver]"), function (r) {
        var d = r.getAttribute("data-driver"), st = r.getAttribute("data-status"), c = cnt[d] || (cnt[d] = {rev: 0, att: 0});
        if (st === "Review") c.rev++; if (st !== "OK" && st !== "Reviewed") c.att++;
      });
      Array.prototype.forEach.call(document.querySelectorAll("#drTbl tr[data-drv]"), function (r) {
        var c = cnt[r.getAttribute("data-drv")] || {rev: 0, att: 0}, a = r.querySelector(".c-rev"), b = r.querySelector(".c-att");
        a.textContent = c.rev; a.classList.toggle("bad", c.rev > 0); b.textContent = c.att; b.classList.toggle("warn", c.att > 0); tr += c.rev; ta += c.att;
      });
      document.getElementById("drTotRev").textContent = tr; document.getElementById("drTotAtt").textContent = ta;
    }
    document.getElementById("rvSave").addEventListener("click", function () { rvSend("save"); });
    rvClear.addEventListener("click", function () { rvSend("clear"); });
    document.addEventListener("keydown", function (e) { if (e.key === "Escape") rvClose(); });
  }
  [fStatus, fDriver].forEach(function (s) { s.addEventListener("change", apply); });
  fSort.addEventListener("change", sortRows);
  // Column blocks: add or remove whole groups of columns. The choice is remembered in this browser.
  (function () {
    var tbl = document.getElementById("shTable"), boxes = Array.prototype.slice.call(document.querySelectorAll("#fCols input[data-blk]")), saved = null;
    try { saved = JSON.parse(localStorage.getItem("sdColBlocks") || "null"); } catch (e) {}
    function applyBlk(b) {
      if (b.getAttribute("data-blk") === "mov") tbl.classList.toggle("show-mv", b.checked);
      else tbl.classList.toggle("hide-" + b.getAttribute("data-blk"), !b.checked);
    }
    boxes.forEach(function (b) {
      if (saved && saved[b.getAttribute("data-blk")] !== undefined) b.checked = !!saved[b.getAttribute("data-blk")];
      applyBlk(b);
      b.addEventListener("change", function () {
        applyBlk(b);
        try { var o = {}; boxes.forEach(function (x) { o[x.getAttribute("data-blk")] = x.checked; }); localStorage.setItem("sdColBlocks", JSON.stringify(o)); } catch (e) {}
        window.dispatchEvent(new Event("resize"));
      });
    });
    document.addEventListener("click", function (e) { var d = document.getElementById("fCols"); if (d && d.open && !d.contains(e.target)) d.open = false; });
  })();
  apply();

  var tabs = document.querySelectorAll(".sd-tabs button");
  function show(name) {
    tabs.forEach(function (b) { b.classList.toggle("on", b.getAttribute("data-tab") === name); });
    document.getElementById("tab-shifts").hidden = name !== "shifts";
    document.getElementById("tab-drivers").hidden = name !== "drivers";
    document.getElementById("shBar").hidden = name !== "shifts";
    window.dispatchEvent(new Event("resize"));   // let the scrolling tables re-measure now that they are visible
  }
  window.sdSortable(document.getElementById("drTbl"));
  tabs.forEach(function (b) { b.addEventListener("click", function () { show(b.getAttribute("data-tab")); }); });
  document.getElementById("tab-drivers").addEventListener("click", function (e) {
    var a = e.target.closest("a[data-driver]");
    if (!a) return;
    e.preventDefault();
    fDriver.value = a.getAttribute("data-driver"); fStatus.value = ""; apply(); show("shifts");
  });
})();
</script>
<?php endif; ?>
<script>
document.querySelectorAll('.sd-hdr .filters-toggle').forEach(function (b) { b.addEventListener('click', function () { var h = b.closest('.sd-hdr'); h.classList.toggle('collapsed'); b.title = h.classList.contains('collapsed') ? 'Show filters' : 'Hide filters'; }); });   // collapse arrow, as on the Telematics reports
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
