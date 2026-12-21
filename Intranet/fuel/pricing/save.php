<?php
// JSON POST endpoint backing fuel/pricing/index.php's inline editing. Uses
// get_pdo_fuel() (the fuel_editor login) exclusively -- same pattern as
// gate/company-xref-save.php's use of get_pdo_gate().
//
// Two actions, dispatched on the "action" field:
//   - save (default): upsert one FuelPrice row (start date, location, price). Pass "id" to
//     update an existing row (blank/omitted inserts a new one and returns its new id).
//   - delete: remove a row by id.

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect,
// or the calling fetch()'s res.json() would throw.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-pricing');   // a user without this page cannot read or save through its endpoint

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

if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        respond(false, 'id is required');
    }
    try {
        $pdo = get_pdo_fuel();
        $stmt = $pdo->prepare("DELETE FROM dbo.FuelPrice WHERE FuelPriceID = :id");
        $stmt->execute([':id' => $id]);
        respond(true);
    } catch (Throwable $e) {
        http_response_code(500);
        respond(false, 'database error');
    }
}

// ---- save (insert or update) ----

$id = (int)($_POST['id'] ?? 0);
$start = trim((string)($_POST['start'] ?? ''));
$location = trim((string)($_POST['location'] ?? ''));
$priceRaw = trim((string)($_POST['price'] ?? ''));

// Expect plain YYYY-MM-DD from <input type="date">.
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || strtotime($start) === false) {
    http_response_code(400);
    respond(false, 'start date is required (YYYY-MM-DD)');
}

// Location must be one of the fixed names the reports look prices up by -- a free-text
// typo would silently never match anything.
$locations = require __DIR__ . '/locations.php';
if (!in_array($location, $locations, true)) {
    http_response_code(400);
    respond(false, 'location must be one of: ' . implode(', ', $locations));
}

if ($priceRaw === '' || !is_numeric($priceRaw)) {
    http_response_code(400);
    respond(false, 'price is required');
}
$price = round((float)$priceRaw, 4);
// numeric(5,4) -- 1 digit before the decimal point, 4 after: 0.0000 to 9.9999.
if ($price < 0 || $price > 9.9999) {
    http_response_code(400);
    respond(false, 'price must be between 0 and 9.9999');
}

try {
    $pdo = get_pdo_fuel();

    // CONVERT(..., 120) on the way in -- binding straight to a DATE column leaves the
    // text-to-date parsing up to the driver/server locale; being explicit avoids a
    // DD-MM-YYYY misread.
    $params = [':start' => $start, ':location' => $location, ':price' => $price];
    if ($id > 0) {
        $stmt = $pdo->prepare("UPDATE dbo.FuelPrice SET StartDate = CONVERT(date, :start, 120), Location = :location, Price = :price WHERE FuelPriceID = :id");
        $stmt->execute($params + [':id' => $id]);
        respond(true, '', ['id' => $id]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO dbo.FuelPrice (StartDate, Location, Price) VALUES (CONVERT(date, :start, 120), :location, :price)");
        $stmt->execute($params);
        // PDO::lastInsertId() isn't reliable over pdo_dblib/FreeTDS for SQL Server --
        // ask the server directly instead (same connection/session).
        $newId = (int)$pdo->query("SELECT SCOPE_IDENTITY()")->fetchColumn();
        respond(true, '', ['id' => $newId]);
    }
} catch (Throwable $e) {
    // UX_FuelPrice_Location_StartDate: one price per location per start date.
    if (stripos($e->getMessage(), 'UX_FuelPrice_Location_StartDate') !== false || strpos($e->getMessage(), '2601') !== false || strpos($e->getMessage(), '2627') !== false) {
        http_response_code(409);
        respond(false, 'a price for that location and start date already exists');
    }
    http_response_code(500);
    respond(false, 'database error');
}
