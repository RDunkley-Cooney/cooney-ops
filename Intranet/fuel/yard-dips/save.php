<?php
// JSON POST endpoint backing fuel/yard-dips/index.php. Writes through get_pdo_fuel() (fuel_editor).
//   save: date, t1, t2 (litres; a blank tank is left as it is), note  -> upsert one row per tank for that date.
//   delete: date  -> remove both tanks' readings for that date.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('fuel-yard-dips');
require __DIR__ . '/lib.php';
header('Content-Type: application/json');
const YD_SITE = 'Belleville';

function respond(bool $ok, string $error = '') { echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => $error]); exit; }
function bad(string $m, int $c = 400) { http_response_code($c); respond(false, $m); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$date = (string)($_POST['date'] ?? '');
$dt = DateTime::createFromFormat('Y-m-d', $date);
if (!$dt || $dt->format('Y-m-d') !== $date) bad('a valid date is required');
if ($date > date('Y-m-d', strtotime('+1 day'))) bad('that date is in the future');
$action = (string)($_POST['action'] ?? 'save');
$me = function_exists('current_user') ? current_user() : null;
$by = $me ? (string)($me['DisplayName'] ?? $me['Username'] ?? '') : '';

try {
    $pdo = get_pdo_fuel();
    if ($action === 'delete') {
        $pdo->prepare("DELETE FROM dbo.FuelYardDip WHERE Site = :s AND DipDate = :d")->execute([':s' => YD_SITE, ':d' => $date]);
        respond(true);
    }
    $tm = trim((string)($_POST['time'] ?? '')); if ($tm !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $tm)) bad('the time must look like 14:30'); $tmv = $tm !== '' ? $tm . ':00' : null;
    $note = trim((string)($_POST['note'] ?? '')); if (strlen($note) > 200) $note = substr($note, 0, 200);
    $n = 0;
    $pdo->beginTransaction();
    foreach ([1 => 't1', 2 => 't2'] as $tank => $f) {
        $v = trim(str_replace(',', '', (string)($_POST[$f] ?? '')));
        if ($v === '') continue;
        if (!is_numeric($v) || (float)$v < 0) { $pdo->rollBack(); bad('Tank ' . $tank . ' must be a number of litres, 0 or more'); }
        if ((float)$v > YD_TANK_CAPACITY_L) { $pdo->rollBack(); bad('Tank ' . $tank . ' holds ' . number_format(YD_TANK_CAPACITY_L) . ' L at most'); }
        $up = $pdo->prepare("UPDATE dbo.FuelYardDip SET Litres = :l, Note = :n, DipTime = :tm, EnteredBy = :b, EnteredAt = SYSDATETIME() WHERE Site = :s AND DipDate = :d AND TankNo = :t");
        $up->execute([':l' => $v, ':n' => $note !== '' ? $note : null, ':tm' => $tmv, ':b' => $by, ':s' => YD_SITE, ':d' => $date, ':t' => $tank]);
        if ($up->rowCount() === 0) {
            $pdo->prepare("INSERT INTO dbo.FuelYardDip (Site, DipDate, TankNo, Litres, Note, DipTime, EnteredBy) VALUES (:s, :d, :t, :l, :n, :tm, :b)")
                ->execute([':s' => YD_SITE, ':d' => $date, ':t' => $tank, ':l' => $v, ':n' => $note !== '' ? $note : null, ':tm' => $tmv, ':b' => $by]);
        }
        $n++;
    }
    if ($n === 0) { $pdo->rollBack(); bad('key in at least one tank'); }
    if ($note !== '') $pdo->prepare("UPDATE dbo.FuelYardDip SET Note = :n WHERE Site = :s AND DipDate = :d")->execute([':n' => $note, ':s' => YD_SITE, ':d' => $date]);
    $pdo->commit();
    respond(true);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('fuel/yard-dips/save.php: ' . $e->getMessage());
    bad('Could not save (have sql/209 and sql/210 been run?)', 500);
}
