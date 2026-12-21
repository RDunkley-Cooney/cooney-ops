<?php
// JSON POST endpoint behind the PIN buttons on lists/fuel-cards/ (Lists > Fuel cards). Needs the "View fuel card PINs" page permission.
// PINs are encrypted in dbo.FuelCardPin and only reachable through two procedures, which log every call (dbo.FuelCardPinLog, never the PIN itself).
// The PIN is never put in a page, a list, an export or a cache: it comes back in the response to one POST, for one card, and the page clears it after about 30 seconds.
// Errors never carry the database's text (the driver can echo the values it was sent, PIN included): a reference goes to the server log instead, and only the exception class and code with it.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-card-pins');
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
header('Expires: 0');

function respond(bool $ok, string $err = '', array $extra = []): void {
    echo json_encode($ok ? (['success' => true] + $extra) : ['success' => false, 'error' => $err]);
    exit;
}
function fail_safe(Throwable $e, string $what): void {
    $ref = strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    error_log('lists/fuel-cards/pin.php ' . $what . ' failed [ref ' . $ref . ']: ' . get_class($e) . ' code ' . $e->getCode());   // not the message: it can hold the PIN
    http_response_code(500);
    respond(false, 'That could not be done (ref ' . $ref . '). If it keeps happening, check that the Data side has granted EXECUTE on the PIN procedures to the fuel_editor login.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); respond(false, 'POST required'); }
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_POST;
$action = (string)($in['action'] ?? '');
$u = current_user();
$by = $u ? (trim((string)($u['Username'] ?? '')) !== '' ? trim((string)$u['Username']) : trim((string)($u['DisplayName'] ?? ''))) : '';
if ($by === '') { http_response_code(401); respond(false, 'Sign in again.'); }   // always the signed-in person, never a shared name
$id = (isset($in['id']) && (is_int($in['id']) || ctype_digit((string)$in['id']))) ? (int)$in['id'] : 0;

if ($action === 'log') {
    try {
        $rows = get_pdo()->query("SELECT TOP 200 CONVERT(varchar(19), LoggedAt, 120) AS LoggedAt, Action, Supplier, CardLast6, ByUser, Note FROM dbo.FuelCardPinLog ORDER BY LoggedAt DESC")->fetchAll(PDO::FETCH_ASSOC);
        respond(true, '', ['log' => $rows]);
    } catch (Throwable $e) { fail_safe($e, 'log'); }
}
if ($id <= 0) { http_response_code(400); respond(false, 'Pick a card.'); }

if ($action === 'view') {
    try {
        $st = get_pdo_fuel()->prepare('EXEC dbo.usp_FuelCardPinGet @FuelCardRegisterID = :id, @ViewedBy = :by');
        $st->execute([':id' => $id, ':by' => $by]);
        $row = null;
        do { $r = $st->columnCount() ? $st->fetch(PDO::FETCH_ASSOC) : false; if ($r) { $row = $r; break; } } while ($st->nextRowset());
        if (!$row) respond(false, 'No PIN is stored for this card.');
        $g = function ($k) use ($row) { foreach ($row as $kk => $v) if (strcasecmp($kk, $k) === 0) return $v; return null; };
        $pin = $g('Pin');
        if ($pin === null || trim((string)$pin) === '') respond(false, 'No PIN is stored for this card.');
        respond(true, '', ['card' => trim((string)$g('Supplier') . ' ' . (string)$g('CardLast6')), 'holder' => (string)$g('HolderName'), 'pin' => (string)$pin, 'oldPin' => (string)($g('OldPin') ?? ''), 'by' => (string)($g('PinUpdatedBy') ?? ''), 'at' => (string)($g('PinUpdatedAt') ?? '')]);
    } catch (Throwable $e) { fail_safe($e, 'view'); }
}
if ($action === 'set') {
    $pin = trim((string)($in['pin'] ?? '')); $old = trim((string)($in['oldPin'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9]{3,12}$/', $pin)) respond(false, 'The new PIN must be 3 to 12 letters or digits.');
    if ($old !== '' && !preg_match('/^[A-Za-z0-9]{3,12}$/', $old)) respond(false, 'The old PIN must be 3 to 12 letters or digits, or left blank.');
    try {
        $c = get_pdo()->prepare('SELECT Supplier, CardNumber FROM dbo.vFuelCardRegister WHERE FuelCardRegisterID = :id'); $c->execute([':id' => $id]); $card = $c->fetch(PDO::FETCH_ASSOC);   // the full number stays on the server
        if (!$card) respond(false, 'That card is not in the register.');
        $st = get_pdo_fuel()->prepare('EXEC dbo.usp_FuelCardPinSet @Supplier = :s, @CardNumber = :n, @Pin = :p, @OldPin = :o, @By = :by, @Source = :src');
        $st->execute([':s' => $card['Supplier'], ':n' => $card['CardNumber'], ':p' => $pin, ':o' => $old !== '' ? $old : null, ':by' => $by, ':src' => 'Intranet']);
        $res = '';
        do { $r = $st->columnCount() ? $st->fetch(PDO::FETCH_NUM) : false; if ($r) { $res = (string)$r[0]; break; } } while ($st->nextRowset());
        $pin = ''; $old = '';
        if (strcasecmp($res, 'No card') === 0) respond(false, 'The card was not found when saving.');
        respond(true, '', ['result' => $res !== '' ? $res : 'Changed']);
    } catch (Throwable $e) { $pin = ''; $old = ''; fail_safe($e, 'set'); }
}
http_response_code(400); respond(false, 'Unknown action.');
