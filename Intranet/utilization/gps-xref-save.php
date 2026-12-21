<?php
// JSON POST endpoint for gps-xref.php: save or clear one consignee -> GPS geofence name mapping.
// Writes through get_pdo_fuel() (the fuel_editor login, granted on dbo.GpsLocationXref only by sql/84).
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
if (!user_can_access_page('telematics-locations')) require_page_access_json('utilization-gps-xref');   // also used by the telematics-locations page
header('Content-Type: application/json');

function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }

/** Queue a re-pair of this customer's past deliveries (the Data job runs it). Returns at once; never fails the save. */
function rebuild_customer(PDO $pdo, string $id): array {
    $out = ['queued' => false, 'message' => 'Name saved. Re-pair of past orders queued; updates within a few minutes.'];
    try {
        $m = $pdo->prepare("SELECT CONVERT(varchar(10), MIN(DelDate), 120) FROM dbo.OrderGpsStops WHERE ConsigneeID = :id");
        $m->execute([':id' => $id]);
        $from = $m->fetchColumn();
        $from = (is_string($from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) && $from >= '2025-01-01') ? $from : date('Y-m-d', strtotime('-60 days'));
        $u = function_exists('current_user') ? current_user() : null;
        $by = mb_substr((string)($u['Username'] ?? 'intranet'), 0, 50);
        $q = $pdo->prepare("EXEC dbo.usp_QueueOrderGpsStops @ConsigneeID = ?, @From = ?, @To = ?, @RequestedBy = ?");
        $q->execute([$id, $from, date('Y-m-d'), $by]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        while ($q->nextRowset()) { /* drain */ }
        $out['queued'] = true;
        $out['queue'] = ['id' => $row['QueueID'] ?? null, 'status' => $row['Status'] ?? 'Pending'];
    } catch (Throwable $e) {
        error_log('utilization/gps-xref-save.php queue: ' . $e->getMessage());
        $out['message'] = 'Name saved.';
    }
    try {
        $k = $pdo->prepare("SELECT COUNT(*) AS t, SUM(CASE WHEN MatchType = 'geofence' THEN 1 ELSE 0 END) AS g, SUM(CASE WHEN MatchType = 'position' THEN 1 ELSE 0 END) AS p, SUM(CASE WHEN MatchType = 'stop' THEN 1 ELSE 0 END) AS s FROM dbo.OrderGpsStops WHERE ConsigneeID = :id");
        $k->execute([':id' => $id]);
        $kk = $k->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['counts'] = ['t' => (int)($kk['t'] ?? 0), 'g' => (int)($kk['g'] ?? 0), 'p' => (int)($kk['p'] ?? 0), 's' => (int)($kk['s'] ?? 0)];
        $l = $pdo->prepare("SELECT TOP 1 Status, RequestedAt, FinishedAt, Seconds, RowsPaired, ErrorMessage FROM dbo.OrderGpsStopsQueue WHERE ConsigneeID = ? ORDER BY QueueID DESC");
        $l->execute([$id]);
        $lr = $l->fetch(PDO::FETCH_ASSOC);
        if ($lr) $out['latest'] = $lr;
    } catch (Throwable $e) { error_log('utilization/gps-xref-save.php status: ' . $e->getMessage()); }
    return $out;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); respond(false, 'POST required'); }
$id = trim((string)($_POST['id'] ?? ''));
$action = (string)($_POST['action'] ?? 'save');
if ($id === '' || mb_strlen($id) > 30) { http_response_code(400); respond(false, 'consignee id is required'); }
try {
    $pdo = get_pdo_fuel();
    // One field of the customer's cross-reference row; the row is created on demand and removed again when every field is empty.
    $set = function (array $cols) use ($pdo, $id) {
        $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.GpsLocationXref WHERE ConsigneeID = :id) INSERT INTO dbo.GpsLocationXref (ConsigneeID, UpdatedDate) VALUES (:id2, GETDATE())")->execute([':id' => $id, ':id2' => $id]);
        $sql = []; $par = [':id' => $id];
        foreach ($cols as $c => $v) { $sql[] = "$c = :$c"; $par[":$c"] = $v; }
        $pdo->prepare("UPDATE dbo.GpsLocationXref SET " . implode(', ', $sql) . ", UpdatedDate = GETDATE() WHERE ConsigneeID = :id")->execute($par);
        $pdo->prepare("DELETE FROM dbo.GpsLocationXref WHERE ConsigneeID = :id AND ISNULL(GeofenceName, '') = '' AND ISNULL(DisplayName, '') = '' AND OverrideLat IS NULL AND OverrideLon IS NULL AND MatchRadiusM IS NULL")->execute([':id' => $id]);
    };
    if ($action === 'override') {
        // Manual coordinates for a customer whose TMW / geocoded position is wrong; blank clears them. Also used for position matching.
        $la = trim((string)($_POST['olat'] ?? '')); $lo = trim((string)($_POST['olon'] ?? ''));
        $hasOv = ($la !== '' && $lo !== '');
        if ($hasOv && (!is_numeric($la) || !is_numeric($lo) || abs((float)$la) > 90 || abs((float)$lo) > 180)) { http_response_code(400); respond(false, 'invalid coordinates'); }
        $set(['OverrideLat' => $hasOv ? (float)$la : null, 'OverrideLon' => $hasOv ? (float)$lo : null]);
    } elseif ($action === 'display') {
        $v = trim((string)($_POST['display'] ?? ''));
        if (mb_strlen($v) > 100) { http_response_code(400); respond(false, 'name exceeds 100 characters'); }
        $set(['DisplayName' => $v === '' ? null : $v]);
    } elseif ($action === 'radius') {
        $v = trim((string)($_POST['radius'] ?? ''));
        if ($v !== '' && (!ctype_digit($v) || (int)$v < 20 || (int)$v > 5000)) { http_response_code(400); respond(false, 'radius must be 20 to 5000 metres'); }
        $set(['MatchRadiusM' => $v === '' ? null : (int)$v]);
    } else {
        $geo = trim((string)($_POST['geo'] ?? ''));
        if (mb_strlen($geo) > 100) { http_response_code(400); respond(false, 'geofence name exceeds 100 characters'); }
        $set(['GeofenceName' => $geo === '' ? null : $geo]);
    }
    respond(true, '', rebuild_customer($pdo, $id));
} catch (Throwable $e) {
    error_log('utilization/gps-xref-save.php: ' . $e->getMessage());
    http_response_code(500);
    respond(false, 'database error');
}
