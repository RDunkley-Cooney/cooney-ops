<?php
/**
 * JSON endpoint for Driver Utilization: the completed pickup / delivery stops of orders delivered in a date range
 * (dbo.OrderStops, joined to the order on [Order Number]; see the Orders handoff of 2026-10-14).
 *
 * GET start, end (Y-m-d, delivery date of the order) -> { ok, stops: [ { o, t, l, n, s, a } ] }
 *   o order number, t stop type (PUP / DRP), l minutes late (arrival minus latest appointment; negative = early),
 *   n on time (1 / 0, null when there is no appointment), s minutes on site, a 1 when the stop had an appointment,
 *   ae / al appointment earliest / latest, ar / dp actual arrival / departure ('Y-m-d H:i').
 * Only completed DELIVERY stops ([Stop Type] = 'DRP', [Stop Status] = 'DNE') are returned: before a stop is done,
 * arrival / departure are TMW's planned times. A redelivery is its own stop, so on-time is by delivery attempt.
 * Stops are not tied to a driver here; the page credits each to the order's delivery driver. Read-only (report_ro needs SELECT on OrderStops: sql/82).
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('utilization-driver');
require __DIR__ . '/../../../customer-summary/lib.php';
header('Content-Type: application/json');

$okDate = function ($s) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return $d && $d->format('Y-m-d') === $s; };
$start = $_GET['start'] ?? ''; $end = $_GET['end'] ?? '';
if (!$okDate($start) || !$okDate($end) || $end < $start) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'start and end (Y-m-d) are required']);
    exit;
}
try {
    [$db, $schema, ] = cs_split_table(cs_orders_table());
    $pre = ($db ? "[$db]." : '') . "[$schema].";
    $stmt = get_pdo()->prepare("
        SELECT LTRIM(RTRIM(s.[Order Number])) AS OrderNumber, s.[Stop Type] AS StopType,
               s.[Minutes Late] AS MinLate, s.[On Time] AS OnTime, s.[Minutes On Site] AS OnSite,
               CASE WHEN s.[Appt Latest] IS NULL THEN 0 ELSE 1 END AS HasAppt,
               CONVERT(varchar(16), s.[Appt Earliest], 120) AS ApptE, CONVERT(varchar(16), s.[Appt Latest], 120) AS ApptL,
               CONVERT(varchar(16), s.[Arrival], 120) AS Arr, CONVERT(varchar(16), s.[Departure], 120) AS Dep
        FROM {$pre}[OrderStops] s
        JOIN {$pre}[OrdersReporting] o ON o.[Order Number] = s.[Order Number]
        WHERE s.[Stop Status] = 'DNE' AND s.[Stop Type] = 'DRP' AND o.[Order Status] = 'CMP'
          AND o.[Delivery Date Only] >= :pstart AND o.[Delivery Date Only] < DATEADD(day, 1, CAST(:pend AS date))");
    $stmt->execute([':pstart' => $start, ':pend' => $end]);
    $stops = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $appt = (int)$r['HasAppt'];
        $stops[] = ['o' => $r['OrderNumber'], 't' => trim((string)$r['StopType']),
                    'l' => ($appt && $r['MinLate'] !== null) ? (int)$r['MinLate'] : null,
                    'n' => ($appt && $r['OnTime'] !== null) ? ((int)$r['OnTime'] ? 1 : 0) : null,
                    's' => $r['OnSite'] === null ? null : (int)$r['OnSite'], 'a' => $appt,
                    'ae' => $appt ? $r['ApptE'] : null, 'al' => $appt ? $r['ApptL'] : null, 'ar' => $r['Arr'], 'dp' => $r['Dep']];
    }
    echo json_encode(['ok' => true, 'stops' => $stops]);
} catch (Throwable $e) {
    error_log('utilization/driver/api/stops.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Stop times could not be loaded.']);
}
