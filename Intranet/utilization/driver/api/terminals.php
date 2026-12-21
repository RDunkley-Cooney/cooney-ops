<?php
/**
 * JSON endpoint: each driver's home terminal for the On-Time Delivery filter.
 * GET -> { ok, t: { driver ID: Terminal }, n: { 'first last' (lower case): Terminal }, src: counts }. Source 1: dbo.DriverAssetInfo (Terminal, ID, Driver);
 * source 2 (IDs not found there): the driver scorecard dbo.PNetDriverData.Terminal, most recent non-blank in the last 18 months. Read-only.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_page_access_json('utilization-driver');
header('Content-Type: application/json');
$norm = function ($v) { return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]/', '', strtolower((string)$v)))); };
try {
    $pdo = get_pdo();
    $t = []; $n = []; $src = ['asset' => 0, 'scorecard' => 0];
    // 1. dbo.DriverAssetInfo (the maintained driver list: Terminal, ID, "Last, First"): by driver ID, and by name as a fallback
    try {
        $hasP = false;
        try { $hasP = (bool)$pdo->query("SELECT COL_LENGTH('dbo.DriverAssetInfo', 'PNetDriverID')")->fetchColumn(); } catch (Throwable $e) {}
        foreach ($pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS Emp, " . ($hasP ? "LTRIM(RTRIM(PNetDriverID))" : "CAST(NULL AS varchar(10))") . " AS Pnet, LTRIM(RTRIM([ID])) AS Id, LTRIM(RTRIM(Terminal)) AS Terminal, LTRIM(RTRIM(Driver)) AS Driver, [Last Day] AS LastDay
                              FROM dbo.DriverAssetInfo WHERE Terminal IS NOT NULL AND LTRIM(RTRIM(Terminal)) <> ''
                              ORDER BY CASE WHEN [Last Day] IS NULL THEN 0 ELSE 1 END DESC, [Last Day]")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $term = (string)$r['Terminal'];
            if ((string)$r['Id'] !== '') { $t[(string)$r['Id']] = $term; }
            // Orders (TMW) and GPS (PeopleNet) carry the same letters-based ID, held in PNetDriverID; the Emp # is kept as a fallback key.
            if ((string)$r['Emp'] !== '') { $t[(string)$r['Emp']] = $term; }
            if ((string)$r['Pnet'] !== '') { $t[(string)$r['Pnet']] = $term; }
            $nm = (string)$r['Driver'];
            if (strpos($nm, ',') !== false) { [$ln, $fn] = array_map('trim', explode(',', $nm, 2)); $nm = $fn . ' ' . $ln; }
            if ($norm($nm) !== '') $n[$norm($nm)] = $term;
            $src['asset']++;
        }
    } catch (Throwable $e) { error_log('utilization/driver/api/terminals.php (DriverAssetInfo): ' . $e->getMessage()); }
    // 2. the driver scorecard, for any driver ID not found above
    try {
        $rows = $pdo->query("
            SELECT DriverIDAlpha, Terminal FROM (
                SELECT DriverIDAlpha, Terminal, ROW_NUMBER() OVER (PARTITION BY DriverIDAlpha ORDER BY ReportDate DESC) AS rn
                FROM dbo.PNetDriverData
                WHERE ReportDate >= DATEADD(month, -18, GETDATE()) AND Terminal IS NOT NULL AND LTRIM(RTRIM(Terminal)) <> ''
                  AND DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> '') x
            WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) { $k = trim((string)$r['DriverIDAlpha']); if (!isset($t[$k])) { $t[$k] = trim((string)$r['Terminal']); $src['scorecard']++; } }
    } catch (Throwable $e) { error_log('utilization/driver/api/terminals.php (PNetDriverData): ' . $e->getMessage()); }
    echo json_encode(['ok' => true, 't' => (object)$t, 'n' => (object)$n, 'src' => $src]);
} catch (Throwable $e) {
    error_log('utilization/driver/api/terminals.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Home terminals could not be loaded.']);
}
