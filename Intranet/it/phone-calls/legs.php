<?php
// JSON endpoint behind a click on a call in it/phone-calls/ (Call search): the legs of one call (dbo.vPhoneCallLeg, one row per CDR line) by CdrDate + CallKey.
// Phone numbers follow the same rule as the page: last four digits unless the person has the "Phone Calls - full numbers" page.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('it-phone-calls');
header('Content-Type: application/json');
$d = (string)($_GET['d'] ?? ''); $k = (string)($_GET['k'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $k === '' || strlen($k) > 120) { http_response_code(400); echo json_encode(['success' => false, 'error' => 'invalid call']); exit; }
$canNum = user_can_access_page('it-phone-calls-detail');
$mk = function ($n) use ($canNum) { $n = trim((string)$n); if ($n === '' || $canNum) return $n; $dg = preg_replace('/\D+/', '', $n); return strlen($dg) > 4 ? '••• ' . substr($dg, -4) : $n; };   // an extension (3-4 digits) shows as it is
try {
    $st = get_pdo()->prepare("SELECT CONVERT(varchar(8), CallTime, 108) AS T, Status, DurationSec, CallingNumber, SrcExtension, SrcName, DstExtension, DstName, Destination, RingGroup FROM dbo.vPhoneCallLeg WHERE CdrDate = :d AND CallKey = :k ORDER BY CallTime, PhoneCallID");
    $st->execute([':d' => $d, ':k' => $k]); $legs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $from = trim((string)($r['SrcName'] ?? '')) !== '' ? trim($r['SrcName']) . (trim((string)$r['SrcExtension']) !== '' ? ' (' . trim($r['SrcExtension']) . ')' : '') : ($r['SrcExtension'] !== '' && $r['SrcExtension'] !== null ? $r['SrcExtension'] : $mk($r['CallingNumber']));
        $to = trim((string)($r['DstName'] ?? '')) !== '' ? trim($r['DstName']) . (trim((string)$r['DstExtension']) !== '' ? ' (' . trim($r['DstExtension']) . ')' : '') : ($r['DstExtension'] !== '' && $r['DstExtension'] !== null ? $r['DstExtension'] : $mk($r['Destination']));
        $legs[] = ['t' => (string)$r['T'], 'status' => (string)$r['Status'], 'sec' => $r['DurationSec'] === null ? '' : (int)$r['DurationSec'], 'from' => $from, 'to' => $to, 'rg' => (string)($r['RingGroup'] ?? '')];
    }
    echo json_encode(['success' => true, 'legs' => $legs]);
} catch (Throwable $e) { error_log('it/phone-calls/legs.php: ' . $e->getMessage()); http_response_code(500); echo json_encode(['success' => false, 'error' => safe_err($e)]); }
