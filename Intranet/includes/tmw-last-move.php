<?php
/**
 * Last TMW move: the latest completed (DNE) stop on an order, by truck and by driver.
 * Pickup stops use the order's Pickup tractor/driver, drop stops the Delivery tractor/driver.
 * Returns ['truck' => [UNIT => 'Y-m-d'], 'driver' => [EMPID => 'Y-m-d']]; empty arrays when it can't be read.
 */
function tmw_last_moves(PDO $pdo, int $months = 36): array
{
    $strip = function (string $c): string {
        return "UPPER(CASE WHEN RIGHT(LTRIM(RTRIM($c)),1) IN ('T','t') AND LEN(LTRIM(RTRIM($c))) > 1 THEN LEFT(LTRIM(RTRIM($c)), LEN(LTRIM(RTRIM($c))) - 1) ELSE LTRIM(RTRIM($c)) END)";
    };
    $out = ['truck' => [], 'driver' => [], 'err' => ''];
    $join = "FROM dbo.OrdersReporting o JOIN dbo.OrderStops s ON s.[Order Number] = o.[Order Number] AND s.[Stop Status] = 'DNE' AND s.[Stop Type] = ";
    $when = " AND ISNULL(s.[Departure], s.[Arrival]) >= DATEADD(month, -" . (int)$months . ", GETDATE()) AND ISNULL(s.[Departure], s.[Arrival]) <= GETDATE()";
    $sets = [
        'truck'  => [[$strip('o.[Delivery Tractor]'), 'DRP', 'o.[Delivery Tractor]'], [$strip('o.[Pickup Tractor]'), 'PUP', 'o.[Pickup Tractor]']],
        'driver' => [['LTRIM(RTRIM(o.[Delivery DriverID]))', 'DRP', 'o.[Delivery DriverID]'], ['LTRIM(RTRIM(o.[Pickup DriverID]))', 'PUP', 'o.[Pickup DriverID]']],
    ];
    foreach ($sets as $k => $parts) {
        $sql = [];
        foreach ($parts as $p) {
            $sql[] = "SELECT CAST($p[0] AS varchar(20)) AS K, MAX(ISNULL(s.[Departure], s.[Arrival])) AS D $join'$p[1]' WHERE ISNULL(LTRIM(RTRIM($p[2])), '') <> ''$when GROUP BY $p[0]";
        }
        try {
            $q = $pdo->query('SELECT K, MAX(D) AS D FROM (' . implode(' UNION ALL ', $sql) . ') x GROUP BY K');
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['D'] !== null) $out[$k][strtoupper(trim((string)$r['K']))] = substr((string)$r['D'], 0, 10);
            }
        } catch (Throwable $e) { $out['err'] .= $k . ': ' . safe_err($e) . ' '; }
    }
    return $out;
}
