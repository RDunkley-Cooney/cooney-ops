<?php
// JSON POST endpoint backing maintenance/trailers/index.php's inline editing. Uses
// get_pdo_fuel() (the fuel_editor login) exclusively -- same pattern as
// fuel/pricing/save.php.
//
// Three actions, dispatched on the "action" field:
//   - save (default): upsert one TrailerAssetInfo row. Number is the primary key and
//     can't be changed once a row exists -- pass "originalNumber" matching an existing
//     row to update it, or blank to insert a new one. Changing "number" on a row that
//     already has an "originalNumber" is rejected rather than silently renaming the key.
//   - setActive: set the Active flag (disable/enable) by Number, without touching any
//     other column.
//   - delete: remove a row by Number entirely.

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect,
// or the calling fetch()'s res.json() would throw.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('maintenance-trailers');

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

// Number is always required and always validated the same way, whichever action is
// hitting it -- varchar(10), matching the PK column's width.
function normalize_number(string $raw): string {
    return strtoupper(trim($raw));
}

if ($action === 'setActive') {
    $number = normalize_number((string)($_POST['number'] ?? ''));
    if ($number === '' || strlen($number) > 10) {
        http_response_code(400);
        respond(false, 'a valid trailer number is required');
    }
    $active = (($_POST['active'] ?? '1') === '1') ? 1 : 0;
    try {
        $pdo = get_pdo_fuel();
        $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.TrailerAssetInfo WHERE Number = :number");
        $checkStmt->execute([':number' => $number]);
        if (!$checkStmt->fetchColumn()) {
            http_response_code(404);
            respond(false, 'unknown trailer number');
        }
        $stmt = $pdo->prepare("UPDATE dbo.TrailerAssetInfo SET Active = :active WHERE Number = :number");
        $stmt->execute([':active' => $active, ':number' => $number]);
        respond(true, '', ['active' => (bool)$active]);
    } catch (Throwable $e) {
        http_response_code(500);
        respond(false, 'database error');
    }
}

if ($action === 'delete') {
    $number = normalize_number((string)($_POST['number'] ?? ''));
    if ($number === '') {
        http_response_code(400);
        respond(false, 'a trailer number is required');
    }
    try {
        $pdo = get_pdo_fuel();
        $stmt = $pdo->prepare("DELETE FROM dbo.TrailerAssetInfo WHERE Number = :number");
        $stmt->execute([':number' => $number]);
        respond(true);
    } catch (Throwable $e) {
        http_response_code(500);
        respond(false, 'database error');
    }
}

// ---- save (insert or update) ----

$number = normalize_number((string)($_POST['number'] ?? ''));
$originalNumber = normalize_number((string)($_POST['originalNumber'] ?? ''));
$make = trim((string)($_POST['make'] ?? ''));
$type = trim((string)($_POST['type'] ?? ''));
$yearRaw = trim((string)($_POST['year'] ?? ''));
$axlesRaw = trim((string)($_POST['axles'] ?? ''));
$serial = trim((string)($_POST['serial'] ?? ''));
$inServiceRaw = trim((string)($_POST['inService'] ?? ''));
$owned = trim((string)($_POST['owned'] ?? ''));

if ($number === '') {
    http_response_code(400);
    respond(false, 'trailer number is required');
}
if (strlen($number) > 10) {
    http_response_code(400);
    respond(false, 'trailer number must be 10 characters or fewer');
}
// Number is the primary key -- renaming it on an existing row would mean a DELETE+INSERT,
// which isn't what an inline "edit this field" action should silently do. The UI makes
// the field read-only once a row is saved, but this is enforced server-side too.
if ($originalNumber !== '' && $originalNumber !== $number) {
    http_response_code(400);
    respond(false, 'trailer number can\'t be changed once saved -- remove and re-add instead');
}

foreach (['make' => [$make, 20], 'type' => [$type, 20], 'owned' => [$owned, 20], 'serial' => [$serial, 50]] as $label => $pair) {
    if (mb_strlen($pair[0]) > $pair[1]) {
        http_response_code(400);
        respond(false, ucfirst($label) . ' must be ' . $pair[1] . ' characters or fewer');
    }
}

$year = null;
if ($yearRaw !== '') {
    if (!ctype_digit($yearRaw)) { http_response_code(400); respond(false, 'Year must be a whole number'); }
    $year = (int)$yearRaw;
    if ($year < 1900 || $year > 2100) { http_response_code(400); respond(false, 'Year must be between 1900 and 2100'); }
}
$axles = null;
if ($axlesRaw !== '') {
    if (!ctype_digit($axlesRaw) || (int)$axlesRaw > 255) { http_response_code(400); respond(false, 'Axles must be a whole number from 0 to 255'); }
    $axles = (int)$axlesRaw;
}
$inService = null;
if ($inServiceRaw !== '') {
    $d = DateTime::createFromFormat('Y-m-d', $inServiceRaw);
    if (!$d || $d->format('Y-m-d') !== $inServiceRaw) { http_response_code(400); respond(false, 'In Service must be a valid date'); }
    $inService = $inServiceRaw;
}
$makeValue = $make === '' ? null : $make;
$typeValue = $type === '' ? null : $type;
$ownedValue = $owned === '' ? null : $owned;
$serialValue = $serial === '' ? null : $serial;

try {
    $pdo = get_pdo_fuel();

    if ($originalNumber !== '') {
        $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.TrailerAssetInfo WHERE Number = :number");
        $checkStmt->execute([':number' => $originalNumber]);
        if (!$checkStmt->fetchColumn()) {
            http_response_code(404);
            respond(false, 'unknown trailer number');
        }
        $stmt = $pdo->prepare(
            "UPDATE dbo.TrailerAssetInfo
             SET Make = :make, Axles = :axles, [Type] = :type, [Year] = :year,
                 [Serial Number] = :serial, [In Service] = :inService, Owned = :owned
             WHERE Number = :number"
        );
        $stmt->execute([
            ':make' => $makeValue, ':axles' => $axles, ':type' => $typeValue, ':year' => $year,
            ':serial' => $serialValue, ':inService' => $inService, ':owned' => $ownedValue,
            ':number' => $originalNumber,
        ]);
        respond(true, '', ['number' => $number]);
    } else {
        $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.TrailerAssetInfo WHERE Number = :number");
        $checkStmt->execute([':number' => $number]);
        if ($checkStmt->fetchColumn()) {
            http_response_code(409);
            respond(false, 'a trailer with that number already exists');
        }
        $stmt = $pdo->prepare(
            "INSERT INTO dbo.TrailerAssetInfo (Number, Make, Axles, [Type], [Year], [Serial Number], [In Service], Owned, Active)
             VALUES (:number, :make, :axles, :type, :year, :serial, :inService, :owned, 1)"
        );
        $stmt->execute([
            ':number' => $number, ':make' => $makeValue, ':axles' => $axles, ':type' => $typeValue, ':year' => $year,
            ':serial' => $serialValue, ':inService' => $inService, ':owned' => $ownedValue,
        ]);
        respond(true, '', ['number' => $number]);
    }
} catch (Throwable $e) {
    // 23000 = a CHECK/constraint refused the value (e.g. a Type or Owned the table doesn't allow).
    $constraint = $e instanceof PDOException && (string)$e->getCode() === '23000';
    http_response_code($constraint ? 400 : 500);
    respond(false, $constraint ? 'the database rejected one of the values (check Type, Owned, Year and Axles)' : 'database error');
}
