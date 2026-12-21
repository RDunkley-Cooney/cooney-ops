<?php
// JSON POST endpoint for map.php: save the driver (chosen by Driver Assets Emp #), TMW driver ID, PeopleNet ID, Active flag and Notes of one
// dbo.ServiceDriverMap row (Vendor + name on the invoice is the key and is never changed here). No insert, no delete:
// the import adds the names. Writes through get_pdo_fuel() (fuel_editor, granted on this table by sql/87).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('utilization-service-map');
header('Content-Type: application/json');

function respond(bool $ok, string $err = '', array $extra = []) { echo json_encode($ok ? ['success' => true] + $extra : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$vendor = trim((string)($_POST['vendor'] ?? ''));
$name = trim((string)($_POST['name'] ?? ''));
if ($vendor === '' || $name === '') bad('vendor and name are required');

$emp = trim((string)($_POST['emp'] ?? ''));
$full = trim((string)($_POST['full'] ?? ''));
$tmw = trim((string)($_POST['tmw'] ?? ''));
$pnet = trim((string)($_POST['pnet'] ?? ''));
$notes = trim((string)($_POST['notes'] ?? ''));
$active = ((string)($_POST['active'] ?? '1')) === '1' ? 1 : 0;
if (mb_strlen($full) > 100) bad('Full name must be 100 characters or fewer');
if (mb_strlen($tmw) > 20) bad('TMW driver ID must be 20 characters or fewer');
if (mb_strlen($pnet) > 6) bad('PeopleNet ID must be 6 characters or fewer');
if (mb_strlen($notes) > 200) bad('Notes must be 200 characters or fewer');
if (preg_match('/[\s]/', $tmw . $pnet)) bad('IDs cannot contain spaces');
$tmw = strtoupper($tmw); $pnet = strtoupper($pnet);

try {
    $pdo = get_pdo_fuel();
    // The driver is chosen by Emp # (two drivers can share a name). Everything about the driver comes from Driver Assets:
    // name, TMW driver ID (= Emp #) and PeopleNet ID (sql/88). "__keep__" leaves an older, typed name and IDs as they are; blank clears the driver.
    $empNo = null; $setEmp = ($emp !== '__keep__');
    if ($emp === '__keep__') {
        $ck = $pdo->prepare("SELECT 1 FROM dbo.ServiceDriverMap WHERE Vendor = :v AND DriverName = :d");
        $ck->execute([':v' => $vendor, ':d' => $name]);
        if (!$ck->fetchColumn()) bad('unknown driver', 404);
    } elseif ($emp !== '') {
        try {
            $em = $pdo->prepare("SELECT [Driver], [Emp #], PNetDriverID FROM dbo.DriverAssetInfo WHERE [Emp #] = :e");
            $em->execute([':e' => $emp]);
            $ad = $em->fetch(PDO::FETCH_NUM);
        } catch (Throwable $e3) {   // sql/88 not run yet: no PeopleNet ID column
            $em = $pdo->prepare("SELECT [Driver], [Emp #], CAST(NULL AS varchar(10)) FROM dbo.DriverAssetInfo WHERE [Emp #] = :e");
            $em->execute([':e' => $emp]);
            $ad = $em->fetch(PDO::FETCH_NUM);
        }
        if (!$ad) bad('That driver is not on the Driver Assets list');
        // TMW and PeopleNet use the same ID (not the Emp #): it comes from Driver Assets' PNetDriverID.
        $full = trim((string)$ad[0]); $empNo = trim((string)$ad[1]); $pnet = strtoupper(trim((string)$ad[2])); $tmw = $pnet;
    } else {
        $full = ''; $empNo = null;
    }
    $nul = function ($x) { return $x === '' ? null : $x; };
    $run = function (bool $withEmp) use ($pdo, $setEmp, $empNo, $full, $tmw, $pnet, $active, $notes, $vendor, $name, $nul) {
        $st = $pdo->prepare("UPDATE dbo.ServiceDriverMap SET FullName = :f, TMWDriverID = :t, PNetDriverID = :p, Active = :a, Notes = :n" . ($withEmp ? ", EmpNo = :e" : "") . " WHERE Vendor = :v AND DriverName = :d");
        $st->bindValue(':f', $nul($full), $full === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':t', $nul($tmw), $tmw === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':p', $nul($pnet), $pnet === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':a', $active, PDO::PARAM_INT);
        $st->bindValue(':n', $nul($notes), $notes === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        if ($withEmp) $st->bindValue(':e', $empNo, $empNo === null || $empNo === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $st->bindValue(':v', $vendor);
        $st->bindValue(':d', $name);
        $st->execute();
        return $st->rowCount();
    };
    try { $n = $run($setEmp); } catch (Throwable $e4) { $n = $setEmp ? $run(false) : 0; }   // EmpNo column missing: sql/92 not run yet
    if ($n < 1) bad('unknown driver', 404);
    respond(true, '', ['tmw' => $tmw, 'pnet' => $pnet]);
} catch (Throwable $e) {
    error_log('utilization/service-drivers/map-save.php: ' . $e->getMessage());
    bad('database error', 500);
}
