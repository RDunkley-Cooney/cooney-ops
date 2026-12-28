<?php
// JSON POST endpoint backing lists/driver-assets/index.php inline editing. Writes through get_pdo_fuel()
// (fuel_editor), same split as maintenance/vehicles/save.php.
//   save (default): upsert one DriverAssetInfo row. [Emp #] is the key and can't be changed once saved.
//   delete: remove one DriverAssetInfo row (the page asks for confirmation first); a Service Driver ID Map row linked to it is un-linked.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-drivers');
header('Content-Type: application/json');

function respond(bool $success, string $error = '', array $extra = []) {
    echo json_encode($success ? (['success' => true] + $extra) : ['success' => false, 'error' => $error]);
    exit;
}
function bad(string $msg, int $code = 400) { http_response_code($code); respond(false, $msg); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);

$action = trim((string)($_POST['action'] ?? 'save'));
$emp = trim((string)($_POST['emp'] ?? ''));
if ($emp === '' || mb_strlen($emp) > 10) bad('a valid Emp # (10 characters or fewer) is required');

$me = function_exists('current_user') ? current_user() : null;
$by = $me ? (string)($me['Username'] ?? '') : '';

if ($action === 'delete') {
    try {
        $pdo = get_pdo_fuel();
        try {   // un-link any Service Driver ID Map row (best effort: map or EmpNo column may not exist)
            $pdo->prepare("UPDATE dbo.ServiceDriverMap SET EmpNo = NULL, FullName = NULL, TMWDriverID = NULL, PNetDriverID = NULL WHERE EmpNo = :e")->execute([':e' => $emp]);
        } catch (Throwable $e2) { }
        $st = $pdo->prepare("DELETE FROM dbo.DriverAssetInfo WHERE [Emp #] = :e");
        $st->execute([':e' => $emp]);
        error_log('lists/driver-assets/save.php: driver ' . $emp . ' deleted by ' . $by);
        respond(true, '', ['deleted' => $st->rowCount()]);
    } catch (Throwable $e) {
        error_log('lists/driver-assets/save.php delete: ' . $e->getMessage());
        bad('database error', 500);
    }
}

$originalEmp = trim((string)($_POST['originalEmp'] ?? ''));
if ($originalEmp !== '' && $originalEmp !== $emp) bad("Emp # can't be changed once saved -- remove and re-add instead");

$domList = ['Belleville', 'Brantford', 'Kingston', 'Montreal', 'Napanee', 'Ottawa', 'Prescott', 'Toronto'];

// text fields: POST name => [column, max length]
$text = [
    'terminal' => ['Terminal', 30], 'truck' => ['Truck', 10], 'driver' => ['Driver', 100],
    'id' => ['ID', 10], 'usa' => ['USA', 10], 'bid' => ['BID', 20], 'works' => ['Works', 20],
    'type' => ['Type', 20], 'phone' => ['Phone', 30], 'email' => ['Email', 150],
    'comments' => ['Comments', 1000], 'notices' => ['Notices', 1000],
    'pnet' => ['PNetDriverID', 10],     // PeopleNet ID (sql/88); [Emp #] is the TMW driver ID
];
$vals = [];
foreach ($text as $k => [$col, $max]) {
    $v = trim((string)($_POST[$k] ?? ''));
    if (mb_strlen($v) > $max) bad("$col must be $max characters or fewer");
    $vals[$col] = $v === '' ? null : $v;
}
if ($vals['Driver'] === null) bad('Driver name is required');
if ($vals['PNetDriverID'] !== null) { if (preg_match('/\s/', $vals['PNetDriverID'])) bad('PeopleNet ID cannot contain spaces'); $vals['PNetDriverID'] = strtoupper($vals['PNetDriverID']); }

// Pick lists (keep in step with lists/driver-assets/index.php). A value already stored on the row that isn't on the list
// (older imported data) is allowed to stay as it is; anything newly typed must be on the list.
$lists = [
    'ID' => ['Yes', 'No'], 'USA' => ['Yes', 'No'],
    'BID' => ['DAYCAB', 'BUNK', 'DNS'],
    'Works' => ['Part Time', 'DAYCAB', 'BUNK', 'NLE'],
    'Type' => ['Company', 'Driver Service', 'IC', 'IC Employee'],
];
if ($vals['Email'] !== null && !preg_match('/^[^@\s]+@[^@\s]+$/', $vals['Email'])) bad('Email address is not valid');
if ($vals['Terminal'] !== null) {
    foreach ($domList as $d) { if (strcasecmp($vals['Terminal'], $d) === 0) { $vals['Terminal'] = $d; break; } }
}

// date fields: yyyy-mm-dd from <input type=date>
$dates = ['birthdate' => 'Birthdate', 'hiredate' => 'Hire Date', 'vachire' => 'VacationHireDate', 'seniority' => 'Seniority', 'lastday' => 'Last Day'];
if (!isset($_POST['vachire'])) unset($dates['vachire']);   // a page opened before sql/295: leave the stored date alone
foreach ($dates as $k => $col) {
    $v = trim((string)($_POST[$k] ?? ''));
    if ($v === '') { $vals[$col] = null; continue; }
    $d = DateTime::createFromFormat('Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v || (int)$d->format('Y') < 1900 || (int)$d->format('Y') > 2100) bad("$col is not a valid date");
    $vals[$col] = $v;
}

// Why the driver left (dbo.DriverAssetInfo.LeaveReason, sql/181). Only written once the column exists; cleared when there is no Last Day.
$leave = trim((string)($_POST['leavereason'] ?? ''));
if ($leave !== '' && !in_array($leave, ['Terminated', 'Resigned', 'Retired', 'Other'], true)) bad('Left because must be Terminated, Resigned, Retired or Other');
$leaveVal = ($vals['Last Day'] === null || $leave === '') ? null : $leave;

// A driver with a Last Day no longer works for us: Works becomes NLE.
if ($vals['Last Day'] !== null) $vals['Works'] = 'NLE';

try {
    $pdo = get_pdo_fuel();
    $exists = $pdo->prepare("SELECT 1 FROM dbo.DriverAssetInfo WHERE [Emp #] = :e");
    $exists->execute([':e' => $emp]);
    $found = (bool)$exists->fetchColumn();
    // Match pick-list columns case-insensitively and store the list's own spelling.
    $current = [];
    if ($found) {
        $cs = $pdo->prepare("SELECT [ID],[USA],[BID],[Works],[Type] FROM dbo.DriverAssetInfo WHERE [Emp #] = :e");
        $cs->execute([':e' => $emp]);
        $current = $cs->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    foreach ($lists as $col => $allowed) {
        if ($vals[$col] === null) continue;
        $hit = null;
        foreach ($allowed as $a) { if (strcasecmp($vals[$col], $a) === 0) { $hit = $a; break; } }
        if ($hit !== null) { $vals[$col] = $hit; continue; }
        if (isset($current[$col]) && $current[$col] === $vals[$col]) continue; // unchanged legacy value
        bad("$col must be one of: " . implode(', ', $allowed));
    }
    try { if ((int)$pdo->query("SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID('dbo.DriverAssetInfo') AND name = 'LeaveReason'")->fetchColumn() > 0) $vals['LeaveReason'] = $leaveVal; } catch (Throwable $e3) { }
    if (isset($_POST['leadhand'])) {   // Lead hand (sql/287): used by the contract check on Payroll > Driver Pay
        $lead = strcasecmp(trim((string)$_POST['leadhand']), 'Yes') === 0;
        if ($pdo->query("SELECT COL_LENGTH('dbo.DriverAssetInfo', 'LeadHand')")->fetchColumn()) $vals['LeadHand'] = $lead ? '1' : '0';
        elseif ($lead) bad('The lead hand flag is not set up yet (run sql/287)');
    }
    if (array_key_exists('VacationHireDate', $vals) && !$pdo->query("SELECT COL_LENGTH('dbo.DriverAssetInfo', 'VacationHireDate')")->fetchColumn()) {   // hire date for vacation (sql/295)
        if ($vals['VacationHireDate'] !== null) bad('The vacation hire date is not set up yet (run sql/295)');
        unset($vals['VacationHireDate']);
    }
    $cols = array_keys($vals);

    if ($originalEmp !== '') {
        if (!$found) bad('unknown Emp #', 404);
        $set = [];
        foreach ($cols as $i => $c) $set[] = "[$c] = :p$i";
        $sql = "UPDATE dbo.DriverAssetInfo SET " . implode(', ', $set) . ", [UpdatedBy] = :by, [UpdatedAt] = SYSDATETIME() WHERE [Emp #] = :e";
    } else {
        if ($found) bad('a driver with that Emp # already exists', 409);
        $names = array_map(fn($c) => "[$c]", $cols);
        $ph = [];
        foreach ($cols as $i => $c) $ph[] = ":p$i";
        $sql = "INSERT INTO dbo.DriverAssetInfo ([Emp #], " . implode(', ', $names) . ", [UpdatedBy]) VALUES (:e, " . implode(', ', $ph) . ", :by)";
    }
    $st = $pdo->prepare($sql);
    foreach ($cols as $i => $c) $st->bindValue(":p$i", $vals[$c], $vals[$c] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->bindValue(':e', $emp);
    $st->bindValue(':by', $by === '' ? null : $by, $by === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $st->execute();
    // Keep the Service Driver ID Map's copies of the TMW / PeopleNet IDs in step. Best effort: never fails the save.
    try {
        $pdo->prepare("UPDATE m SET m.FullName = d.[Driver], m.PNetDriverID = d.PNetDriverID, m.TMWDriverID = d.PNetDriverID FROM dbo.ServiceDriverMap m JOIN dbo.DriverAssetInfo d ON d.[Emp #] = m.EmpNo WHERE d.[Emp #] = :e")->execute([':e' => $emp]);
    } catch (Throwable $e2) { /* map not set up, or no UPDATE grant yet */ }
    // The truck's domicile follows its driver's terminal (not for a Spare truck, whose domicile is set by hand). Best effort: never fails the save.
    try {
        if ($vals['Truck'] !== null && $vals['Terminal'] !== null && $vals['Works'] !== 'NLE' && $vals['Last Day'] === null && (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Domicile')")->fetchColumn()) {
            $hasSt = (bool)$pdo->query("SELECT COL_LENGTH('dbo.VehicleAssetInfo', 'Status')")->fetchColumn();
            $pdo->prepare("UPDATE dbo.VehicleAssetInfo SET Domicile = :t WHERE UPPER(LTRIM(RTRIM(Number))) = UPPER(:n)" . ($hasSt ? " AND ISNULL(Status, '') <> 'Spare'" : ""))->execute([':t' => $vals['Terminal'], ':n' => $vals['Truck']]);
        }
    } catch (Throwable $e4) { }
    respond(true, '', ['emp' => $emp]);
} catch (Throwable $e) {
    bad('database error', 500);
}
