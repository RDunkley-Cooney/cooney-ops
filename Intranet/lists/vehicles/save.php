<?php
// JSON POST endpoint backing maintenance/vehicles/index.php's inline editing. Uses
// get_pdo_fuel() (the fuel_editor login) exclusively -- same pattern as
// fuel/pricing/save.php.
//
// Three actions, dispatched on the "action" field:
//   - save (default): upsert one VehicleAssetInfo row. Number is the primary key and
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
require_page_access_json('fuel-vehicles');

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
// hitting it -- varchar(6), matching the PK column's width.
function normalize_number(string $raw): string {
    return strtoupper(trim($raw));
}

if ($action === 'setActive') {
    $number = normalize_number((string)($_POST['number'] ?? ''));
    if ($number === '' || strlen($number) > 6) {
        http_response_code(400);
        respond(false, 'a valid vehicle number is required');
    }
    $active = (($_POST['active'] ?? '1') === '1') ? 1 : 0;
    try {
        $pdo = get_pdo_fuel();
        $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.VehicleAssetInfo WHERE Number = :number");
        $checkStmt->execute([':number' => $number]);
        if (!$checkStmt->fetchColumn()) {
            http_response_code(404);
            respond(false, 'unknown vehicle number');
        }
        $stmt = $pdo->prepare("UPDATE dbo.VehicleAssetInfo SET Active = :active WHERE Number = :number");
        $stmt->execute([':active' => $active, ':number' => $number]);
        respond(true, '', ['active' => (bool)$active]);
    } catch (Throwable $e) {
        http_response_code(500);
        respond(false, 'database error');
    }
}

if ($action === 'setStatus') {   // Active / Parked / Sold. Active stays in step (1 only for Active) so every page that filters on Active keeps working.
    $number = normalize_number((string)($_POST['number'] ?? ''));
    $status = trim((string)($_POST['status'] ?? ''));
    if ($number === '' || strlen($number) > 6) { http_response_code(400); respond(false, 'a valid vehicle number is required'); }
    if (!in_array($status, ['Active', 'Spare', 'Parked', 'Sold', 'Terminated'], true)) { http_response_code(400); respond(false, 'Status must be Active, Spare, Parked, Sold or Terminated'); }
    try {
        $pdo = get_pdo_fuel();
        $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.VehicleAssetInfo WHERE Number = :number");
        $checkStmt->execute([':number' => $number]);
        if (!$checkStmt->fetchColumn()) { http_response_code(404); respond(false, 'unknown vehicle number'); }
        $hasStatusCol = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Status')")->fetchColumn();
        if (!$hasStatusCol && in_array($status, ['Spare', 'Sold', 'Terminated'], true)) { http_response_code(409); respond(false, 'The Status column is not set up yet - run sql/182 in SSMS first (until then only Active and Parked can be saved).'); }
        $sql = $hasStatusCol ? "UPDATE dbo.VehicleAssetInfo SET Active = :active, Status = :status WHERE Number = :number" : "UPDATE dbo.VehicleAssetInfo SET Active = :active WHERE Number = :number";
        $params = [':active' => in_array($status, ['Active', 'Spare'], true) ? 1 : 0, ':number' => $number]; if ($hasStatusCol) $params[':status'] = $status;
        $pdo->prepare($sql)->execute($params);
        respond(true, '', ['status' => $status]);
    } catch (Throwable $e) { http_response_code(500); respond(false, 'database error'); }
}

if ($action === 'delete') {
    $number = normalize_number((string)($_POST['number'] ?? ''));
    if ($number === '') {
        http_response_code(400);
        respond(false, 'a vehicle number is required');
    }
    try {
        $pdo = get_pdo_fuel();
        $stmt = $pdo->prepare("DELETE FROM dbo.VehicleAssetInfo WHERE Number = :number");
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
$model = trim((string)($_POST['model'] ?? ''));
$type = trim((string)($_POST['type'] ?? ''));
$yearRaw = trim((string)($_POST['year'] ?? ''));
$engineMake = trim((string)($_POST['engineMake'] ?? ''));
$engineModel = trim((string)($_POST['engineModel'] ?? ''));
$owned = trim((string)($_POST['owned'] ?? ''));
$tankSent = array_key_exists('tank', $_POST);
$tankRaw = trim((string)($_POST['tank'] ?? ''));
$datesSent = array_key_exists('inService', $_POST) || array_key_exists('terminated', $_POST);
$inSvcRaw = trim((string)($_POST['inService'] ?? '')); $termRaw = trim((string)($_POST['terminated'] ?? ''));
$domicileSent = array_key_exists('domicile', $_POST);
$domicile = trim((string)($_POST['domicile'] ?? ''));

if ($number === '') {
    http_response_code(400);
    respond(false, 'vehicle number is required');
}
if (strlen($number) > 6) {
    http_response_code(400);
    respond(false, 'vehicle number must be 6 characters or fewer');
}
// Number is the primary key -- renaming it on an existing row would mean a DELETE+INSERT,
// which isn't what an inline "edit this field" action should silently do. The UI makes
// the field read-only once a row is saved, but this is enforced server-side too.
if ($originalNumber !== '' && $originalNumber !== $number) {
    http_response_code(400);
    respond(false, 'vehicle number can\'t be changed once saved -- remove and re-add instead');
}

foreach (['make' => $make, 'model' => $model, 'engineMake' => $engineMake, 'engineModel' => $engineModel] as $label => $val) {
    if (mb_strlen($val) > 20) {
        http_response_code(400);
        respond(false, ucfirst($label) . ' must be 20 characters or fewer');
    }
}

// Type is constrained by CK_VehicleAssetInfo_Type to exactly NULL/'Daycab'/'Bunk'.
if ($type !== '' && $type !== 'Daycab' && $type !== 'Bunk') {
    http_response_code(400);
    respond(false, 'Type must be Daycab, Bunk, or blank');
}
$typeValue = $type === '' ? null : $type;

// Owned is constrained by CK_VehicleAssetInfo_Owned to exactly NULL/'Broker'/'Company'.
if ($owned !== '' && $owned !== 'Broker' && $owned !== 'Company') {
    http_response_code(400);
    respond(false, 'Owned must be Broker, Company, or blank');
}
$ownedValue = $owned === '' ? null : $owned;

// Domicile is a pick list (keep in step with $domList in index.php); matched case-insensitively and stored
// with the list's own spelling.
$domList = ['Belleville', 'Brantford', 'Kingston', 'Montreal', 'Napanee', 'Ottawa', 'Prescott', 'Toronto'];
$domicileValue = null;
if ($domicile !== '') {
    foreach ($domList as $d) { if (strcasecmp($domicile, $d) === 0) { $domicileValue = $d; break; } }
    if ($domicileValue === null) {
        http_response_code(400);
        respond(false, 'Domicile must be one of: ' . implode(', ', $domList));
    }
}

// Year is constrained by CK_VehicleAssetInfo_Year to NULL or 1900-2100.
$year = null;
if ($yearRaw !== '') {
    if (!ctype_digit($yearRaw) && !(is_numeric($yearRaw) && (int)$yearRaw == $yearRaw)) {
        http_response_code(400);
        respond(false, 'Year must be a whole number');
    }
    $year = (int)$yearRaw;
    if ($year < 1900 || $year > 2100) {
        http_response_code(400);
        respond(false, 'Year must be between 1900 and 2100');
    }
}

// Fuel tank size in litres: blank, or a whole number 1-5000.
$inSvcValue = null; $termValue = null;   // In-service / Terminated dates: blank, or a real YYYY-MM-DD
foreach (['inSvcRaw' => 'In Service', 'termRaw' => 'Terminated'] as $dk => $dl) {
    if ($$dk !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $$dk) || !checkdate((int)substr($$dk, 5, 2), (int)substr($$dk, 8, 2), (int)substr($$dk, 0, 4)))) { http_response_code(400); respond(false, $dl . ' must be a valid date'); }
}
if ($inSvcRaw !== '') $inSvcValue = $inSvcRaw; if ($termRaw !== '') $termValue = $termRaw;
if ($inSvcValue !== null && $termValue !== null && $termValue < $inSvcValue) { http_response_code(400); respond(false, 'Terminated cannot be before In Service'); }
$tankValue = null;
if ($tankRaw !== '') {
    if (!ctype_digit($tankRaw) || (int)$tankRaw < 1 || (int)$tankRaw > 5000) { http_response_code(400); respond(false, 'Fuel tank must be a whole number of litres between 1 and 5000'); }
    $tankValue = (int)$tankRaw;
}
$makeValue = $make === '' ? null : $make;
$modelValue = $model === '' ? null : $model;
$engineMakeValue = $engineMake === '' ? null : $engineMake;
$engineModelValue = $engineModel === '' ? null : $engineModel;

try {
    $pdo = get_pdo_fuel();
    // Domicile is only written when the page sent it AND the column exists (sql/67).
    $hasDom = $domicileSent && (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn();
    // Fuel tank is only written when the page sent it AND the column exists (sql/229).
    $hasTank = $tankSent && (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'FuelTankL')")->fetchColumn();
    // The two dates are only written when the page sent them AND both columns exist (sql/248).
    $hasDates = $datesSent && (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'InServiceDate')")->fetchColumn() && (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'TerminationDate')")->fetchColumn();

    if ($originalNumber !== '') {
        $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.VehicleAssetInfo WHERE Number = :number");
        $checkStmt->execute([':number' => $originalNumber]);
        if (!$checkStmt->fetchColumn()) {
            http_response_code(404);
            respond(false, 'unknown vehicle number');
        }
        // Domicile follows the driver's terminal, so it is only taken from the page for a Spare truck.
        if ($hasDom) {
            $hasStCol = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Status')")->fetchColumn();
            $isSpare = $hasStCol && (bool)$pdo->query("SELECT 1 FROM dbo.VehicleAssetInfo WHERE Number = " . $pdo->quote($originalNumber) . " AND Status = 'Spare'")->fetchColumn();
            if (!$isSpare) $hasDom = false;
        }
        $stmt = $pdo->prepare(
            "UPDATE dbo.VehicleAssetInfo
             SET Make = :make, Model = :model, Type = :type, Year = :year,
                 EngineMake = :engineMake, EngineModel = :engineModel, Owned = :owned" . ($hasDom ? ", Domicile = :domicile" : "") . ($hasTank ? ", FuelTankL = :tank" : "") . ($hasDates ? ", InServiceDate = :inSvc, TerminationDate = :termDt" : "") . "
             WHERE Number = :number"
        );
        $params = [
            ':make' => $makeValue, ':model' => $modelValue, ':type' => $typeValue, ':year' => $year,
            ':engineMake' => $engineMakeValue, ':engineModel' => $engineModelValue, ':owned' => $ownedValue,
            ':number' => $originalNumber,
        ];
        if ($hasDom) $params[':domicile'] = $domicileValue;
        if ($hasTank) $params[':tank'] = $tankValue;
        if ($hasDates) { $params[':inSvc'] = $inSvcValue; $params[':termDt'] = $termValue; }
        $stmt->execute($params);
        respond(true, '', ['number' => $number]);
    } else {
        $checkStmt = $pdo->prepare("SELECT 1 FROM dbo.VehicleAssetInfo WHERE Number = :number");
        $checkStmt->execute([':number' => $number]);
        if ($checkStmt->fetchColumn()) {
            http_response_code(409);
            respond(false, 'a vehicle with that number already exists');
        }
        $newStatus = trim((string)($_POST['status'] ?? 'Active')); if (!in_array($newStatus, ['Active', 'Spare', 'Parked', 'Sold', 'Terminated'], true)) $newStatus = 'Active';
        $hasStatusCol = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Status')")->fetchColumn();
        $stmt = $pdo->prepare(
            "INSERT INTO dbo.VehicleAssetInfo (Number, Make, Model, Type, Year, EngineMake, EngineModel, Owned" . ($hasDom ? ", Domicile" : "") . ($hasTank ? ", FuelTankL" : "") . ($hasDates ? ", InServiceDate, TerminationDate" : "") . ", Active" . ($hasStatusCol ? ", Status" : "") . ")
             VALUES (:number, :make, :model, :type, :year, :engineMake, :engineModel, :owned" . ($hasDom ? ", :domicile" : "") . ($hasTank ? ", :tank" : "") . ($hasDates ? ", :inSvc, :termDt" : "") . ", " . (in_array($newStatus, ['Active', 'Spare'], true) ? 1 : 0) . ($hasStatusCol ? ", '" . $newStatus . "'" : "") . ")"
        );
        $params = [
            ':number' => $number, ':make' => $makeValue, ':model' => $modelValue, ':type' => $typeValue, ':year' => $year,
            ':engineMake' => $engineMakeValue, ':engineModel' => $engineModelValue, ':owned' => $ownedValue,
        ];
        if ($hasDom) $params[':domicile'] = $domicileValue;
        if ($hasTank) $params[':tank'] = $tankValue;
        if ($hasDates) { $params[':inSvc'] = $inSvcValue; $params[':termDt'] = $termValue; }
        $stmt->execute($params);
        respond(true, '', ['number' => $number]);
    }
} catch (Throwable $e) {
    http_response_code(500);
    respond(false, 'database error');
}
