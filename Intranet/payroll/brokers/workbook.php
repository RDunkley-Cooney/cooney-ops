<?php
// Broker Pay: opens the pay workbook a unit's sheet was imported from (?f=<file name, as in SourceFile>). The import keeps the copy in
// dbo.BrokerPayFile (imports/broker-pay/05_...sql). Same as payroll/driver-pay/workbook.php. The stored SHA-256 is checked first, so a damaged file is never handed out. Read only (report_ro).
// Read in pieces of 2000 bytes, as payroll/contracts/doc.php does (the FreeTDS driver cannot return a large binary column in one go).
require __DIR__ . '/../../includes/functions.php';
if (!user_can_access_page('payroll-broker-repeats')) require_page_access('payroll-brokers');   // linked from Broker Pay, Compare Pay Sheets and Pay Repeats to Review
$buf = '';
try {
    $pdo = get_pdo();
    $q = $pdo->prepare("SELECT FileName, SizeBytes, Sha256 FROM dbo.BrokerPayFile WHERE FileName = :f");
    $q->execute([':f' => is_string($_GET['f'] ?? null) ? trim($_GET['f']) : '']); $d = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    if (!$d) { http_response_code(404); exit('No copy of this workbook is stored.'); }
    $size = (int)$d['SizeBytes']; $step = 2000;
    $r = $pdo->prepare("SELECT CONVERT(varchar(4000), SUBSTRING(Data, CAST(:o AS int), CAST(:l AS int)), 2) FROM dbo.BrokerPayFile WHERE FileName = :f");
    for ($o = 1; $o <= $size; $o += $step) {
        $r->execute([':o' => $o, ':l' => $step, ':f' => $d['FileName']]); $hex = (string)$r->fetchColumn(); $r->closeCursor();
        $bin = strlen($hex) % 2 === 0 ? hex2bin($hex) : false; if ($bin === false || $bin === '') break; $buf .= $bin;
    }
    if (strlen($buf) !== $size || !hash_equals(strtolower(trim((string)$d['Sha256'])), hash('sha256', $buf))) { http_response_code(500); exit('This workbook failed its integrity check and was not sent. Tell IT.'); }
} catch (Throwable $e) { http_response_code(500); exit('The workbook could not be read: ' . h(safe_err($e))); }
$name = preg_replace(['/^(\d{8}_\d{6}_)+/', '/[^A-Za-z0-9._ -]+/'], ['', '_'], (string)$d['FileName']);   // without the Processed\ time stamp
header('Content-Type: ' . (preg_match('/\.xls$/i', $name) ? 'application/vnd.ms-excel' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')); header('Content-Disposition: attachment; filename="' . $name . '"'); header('Content-Length: ' . $size);
header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
echo $buf;
