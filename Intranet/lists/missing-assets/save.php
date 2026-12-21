<?php
// JSON POST endpoint behind Maintenance > Missing Assets: record Include / Exclude (and an optional
// note) for one unit that is not in the asset tables yet. Uses the fuel_editor login, like
// maintenance/vehicles/save.php. An empty decision AND empty note removes the row (back to Pending).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('maintenance-missing-assets');

header('Content-Type: application/json');
function respond(bool $ok, string $error = '', array $extra = []) {
    echo json_encode($ok ? (['success' => true] + $extra) : ['success' => false, 'error' => $error]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); respond(false, 'POST required'); }

// ---- bulk: set the Decision for many units at once (notes are left as they are) ----
if (isset($_POST['units']) && is_array($_POST['units'])) {
    $decision = trim((string)($_POST['decision'] ?? ''));
    if ($decision !== '' && $decision !== 'Include' && $decision !== 'Exclude') { http_response_code(400); respond(false, 'Decision must be Include, Exclude, or blank'); }
    $units = [];
    foreach ($_POST['units'] as $u) { $u = trim((string)$u); if ($u !== '' && strlen($u) <= 20) $units[$u] = true; }
    $units = array_keys($units);
    if (!$units || count($units) > 2000) { http_response_code(400); respond(false, 'select between 1 and 2000 units'); }
    $user = current_user();
    $by = $user ? (string)($user['DisplayName'] ?: $user['Username']) : null;
    try {
        $pdo = get_pdo_fuel();
        $pdo->beginTransaction();
        $upd = $pdo->prepare("UPDATE dbo.AssetExceptions SET Decision = :d, UpdatedBy = :b, UpdatedAt = SYSDATETIME() WHERE Unit = :u");
        $ins = $pdo->prepare("INSERT INTO dbo.AssetExceptions (Unit, Decision, UpdatedBy) VALUES (:u, :d, :b)");
        $del = $pdo->prepare("DELETE FROM dbo.AssetExceptions WHERE Unit = :u AND Decision IS NULL AND Note IS NULL");
        foreach ($units as $u) {
            $d = $decision === '' ? null : $decision;
            $upd->execute([':d' => $d, ':b' => $by, ':u' => $u]);
            if ($upd->rowCount() === 0 && $d !== null) $ins->execute([':u' => $u, ':d' => $d, ':b' => $by]);
            if ($d === null) $del->execute([':u' => $u]);
        }
        $pdo->commit();
        respond(true, '', ['count' => count($units), 'updatedBy' => $by, 'updatedAt' => date('Y-m-d H:i')]);
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        respond(false, 'database error');
    }
}

$unit = trim((string)($_POST['unit'] ?? ''));
$decision = trim((string)($_POST['decision'] ?? ''));
$note = trim((string)($_POST['note'] ?? ''));
if ($unit === '' || strlen($unit) > 20) { http_response_code(400); respond(false, 'a valid unit is required'); }
if ($decision !== '' && $decision !== 'Include' && $decision !== 'Exclude') { http_response_code(400); respond(false, 'Decision must be Include, Exclude, or blank'); }
if (mb_strlen($note) > 200) { http_response_code(400); respond(false, 'Note must be 200 characters or fewer'); }

$user = current_user();
$by = $user ? (string)($user['DisplayName'] ?: $user['Username']) : null;

try {
    $pdo = get_pdo_fuel();
    if ($decision === '' && $note === '') {
        $pdo->prepare("DELETE FROM dbo.AssetExceptions WHERE Unit = :u")->execute([':u' => $unit]);
        respond(true, '', ['updatedBy' => null, 'updatedAt' => null]);
    }
    $args = [':d' => $decision === '' ? null : $decision, ':n' => $note === '' ? null : $note, ':b' => $by, ':u' => $unit];
    $upd = $pdo->prepare("UPDATE dbo.AssetExceptions SET Decision = :d, Note = :n, UpdatedBy = :b, UpdatedAt = SYSDATETIME() WHERE Unit = :u");
    $upd->execute($args);
    if ($upd->rowCount() === 0) {
        $pdo->prepare("INSERT INTO dbo.AssetExceptions (Unit, Decision, Note, UpdatedBy) VALUES (:u, :d, :n, :b)")
            ->execute([':u' => $unit, ':d' => $args[':d'], ':n' => $args[':n'], ':b' => $by]);
    }
    respond(true, '', ['updatedBy' => $by, 'updatedAt' => date('Y-m-d H:i')]);
} catch (Throwable $e) {
    http_response_code(500);
    respond(false, 'database error');
}
