<?php
// JSON POST endpoint backing lists/fuel-locations/index.php's inline editing. Uses get_pdo_fuel()
// (the fuel_editor login) exclusively -- this, together with export-sql.php's
// AppliedDate stamp, are the only writes anywhere in this site. SQL Server 2008 supports
// MERGE, but a plain EXISTS-then-UPDATE-or-INSERT avoids any of MERGE's well-documented
// edge cases and matches the simple conditional style used elsewhere in this codebase
// (e.g. FuelDetail_Index.sql's IF EXISTS ... DROP INDEX pattern).
//
// Three actions, dispatched on the "action" field:
//   - save (default): upsert one (RawName, StandardName) pair, same as always.
//   - applied: set or clear AppliedDate by hand, for a mapping that was applied to
//     FuelDetail some other way (e.g. run manually, or before this tracking existed)
//     without going through the Export SQL button, which stamps it automatically.
//   - delete: remove a raw name from the cross-reference table entirely. The UI only
//     offers this once the raw name has no matching data left in FuelDetail (never
//     reported) -- including an Applied row whose rename has fully rolled through the
//     table, so the raw name legitimately shows no activity any more.

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect,
// or the calling fetch()'s res.json() would throw.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-location-xref');

header('Content-Type: application/json');

function respond(bool $success, string $error = '', array $extra = []) {
    echo json_encode($success ? (['success' => true] + $extra) : ['success' => false, 'error' => $error]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    respond(false, 'POST required');
}

$action = trim((string)($_POST['action'] ?? 'save'));
$raw = trim((string)($_POST['raw'] ?? ''));

if ($raw === '') {
    http_response_code(400);
    respond(false, 'raw name is required');
}
if (mb_strlen($raw) > 100) {
    http_response_code(400);
    respond(false, 'raw name is too long');
}

if ($action === 'applied') {
    $applied = (($_POST['applied'] ?? '1') === '1');
    try {
        $pdo = get_pdo_fuel();
        $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.FuelLocationXref WHERE RawName = :raw");
        $checkStmt->execute([':raw' => $raw]);
        if (!$checkStmt->fetchColumn()) {
            http_response_code(404);
            respond(false, 'unknown raw name');
        }
        $stmt = $pdo->prepare(
            "UPDATE dbo.FuelLocationXref SET AppliedDate = " . ($applied ? 'GETDATE()' : 'NULL') . " WHERE RawName = :raw"
        );
        $stmt->execute([':raw' => $raw]);
        respond(true, '', ['applied' => $applied]);
    } catch (Throwable $e) {
        http_response_code(500);
        respond(false, 'database error');
    }
}

if ($action === 'supplierType') {
    $st = trim((string)($_POST['supplierType'] ?? ''));
    if ($st !== '' && $st !== 'Internal' && $st !== 'External') {
        http_response_code(400);
        respond(false, 'supplier type must be Internal, External or blank');
    }
    $stv = $st === '' ? null : $st;
    try {
        $pdo = get_pdo_fuel();
        $c = $pdo->prepare("SELECT 1 FROM dbo.FuelLocationXref WHERE RawName = :raw");
        $c->execute([':raw' => $raw]);
        if ($c->fetchColumn()) {
            $pdo->prepare("UPDATE dbo.FuelLocationXref SET SupplierType = :st WHERE RawName = :raw")->execute([':st' => $stv, ':raw' => $raw]);
        } else {
            $pdo->prepare("INSERT INTO dbo.FuelLocationXref (RawName, SupplierType) VALUES (:raw, :st)")->execute([':raw' => $raw, ':st' => $stv]);
        }
        respond(true);
    } catch (Throwable $e) {
        error_log('lists/fuel-locations/save.php supplierType: ' . $e->getMessage());
        http_response_code(500);
        respond(false, 'database error');
    }
}

if ($action === 'delete') {
    try {
        $pdo = get_pdo_fuel();
        // Nothing to delete (e.g. a name that only ever existed via the FuelDetail scan,
        // never actually added to FuelLocationXref) is treated as success, not an error --
        // the row won't show up in the xref table either way.
        $stmt = $pdo->prepare("DELETE FROM dbo.FuelLocationXref WHERE RawName = :raw");
        $stmt->execute([':raw' => $raw]);
        respond(true);
    } catch (Throwable $e) {
        http_response_code(500);
        respond(false, 'database error');
    }
}

$standard = trim((string)($_POST['standard'] ?? ''));
if (mb_strlen($standard) > 100) {
    http_response_code(400);
    respond(false, 'standard name is too long');
}

try {
    $pdo = get_pdo_fuel();

    $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.FuelLocationXref WHERE RawName = :raw");
    $checkStmt->execute([':raw' => $raw]);
    $exists = (bool)$checkStmt->fetchColumn();

    $standardValue = $standard === '' ? null : $standard;
    $uc = $pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = 'FuelLocationXref' AND COLUMN_NAME = 'UpdatedDate'")->fetchColumn() > 0;

    if ($exists) {
        // Editing the standard name after a mapping was marked applied means the
        // applied mapping is now stale (it doesn't match what's about to be re-exported),
        // so clear AppliedDate here rather than leave a row that reads "Applied" next to
        // a name that was never actually pushed to FuelDetail.
        $stmt = $pdo->prepare(
            "UPDATE dbo.FuelLocationXref SET StandardName = :standard, " . ($uc ? 'UpdatedDate = GETDATE(), ' : '') . "AppliedDate = NULL WHERE RawName = :raw"
        );
        $stmt->execute([':standard' => $standardValue, ':raw' => $raw]);
    } else {
        $stmt = $pdo->prepare(
            "INSERT INTO dbo.FuelLocationXref (RawName, StandardName" . ($uc ? ", UpdatedDate" : "") . ") VALUES (:raw, :standard" . ($uc ? ", GETDATE()" : "") . ")"
        );
        $stmt->execute([':raw' => $raw, ':standard' => $standardValue]);
    }

    respond(true);
} catch (Throwable $e) {
    http_response_code(500);
    respond(false, 'database error');
}
