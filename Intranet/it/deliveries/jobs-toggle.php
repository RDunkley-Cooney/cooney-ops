<?php
/**
 * POST JSON endpoint for IT > Data Check > Job activity: disable or re-enable a scheduled task (dbo.TaskHeader.Active / DisabledDate).
 * Admins only. Writes through fuel_editor (sql/189 grants it UPDATE on those two columns). This only changes how the Intranet reports the task;
 * it does not stop the job on the server that runs it.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-deliveries');
header('Content-Type: application/json');
$u = current_user();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'error' => 'POST required']); exit; }
if (!$u || !(int)$u['IsAdmin']) { http_response_code(403); echo json_encode(['success' => false, 'error' => 'Only an administrator can disable or enable a task']); exit; }
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$no = (int)($in['taskNumber'] ?? 0); $active = !empty($in['active']) ? 1 : 0;
if ($no <= 0) { http_response_code(400); echo json_encode(['success' => false, 'error' => 'Task number required']); exit; }
try {
    $pdo = get_pdo_fuel();
    $st = $pdo->prepare('UPDATE dbo.TaskHeader SET Active = :a, DisabledDate = ' . ($active ? 'NULL' : 'GETDATE()') . ' WHERE taskNumber = :n');
    $st->execute([':a' => $active, ':n' => $no]);
    if ($st->rowCount() < 1) { echo json_encode(['success' => false, 'error' => 'Task not found']); exit; }
    echo json_encode(['success' => true, 'active' => $active]);
} catch (Throwable $e) {
    error_log('it/deliveries/jobs-toggle.php: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['success' => false, 'error' => 'Could not save (has sql/189 been run?)']);
}
