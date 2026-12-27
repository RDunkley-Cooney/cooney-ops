<?php
// Driver Pay: opens the payroll workbook a driver's pay was imported from (?s=<SettlementID>). The import keeps the copy in dbo.DriverPayFile
// (imports/driver-pay/06_...sql). The stored SHA-256 is checked first, so a damaged file is never handed out. Read only (report_ro).
// ?j=<file name> opens a Paymate payroll journal PDF instead (dbo.PayrollJournal.SourceFile). It holds every department's pay, so administrators only.
// Read in pieces of 2000 bytes, as payroll/contracts/doc.php does (the FreeTDS driver cannot return a large binary column in one go).
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-driver-pay');
$buf = ''; $pdf = isset($_GET['j']); $what = $pdf ? 'PDF' : 'workbook';
if ($pdf && empty(current_user()['IsAdmin'])) { http_response_code(403); exit('The Paymate PDF holds every department\'s pay, so only administrators can open it.'); }
try {
    $pdo = get_pdo();
    if ($pdf) { $q = $pdo->prepare("SELECT f.FileName, f.SizeBytes, f.Sha256 FROM dbo.DriverPayFile f WHERE f.FileName = :i AND f.FileName LIKE '%.pdf' AND EXISTS (SELECT 1 FROM dbo.PayrollJournal j WHERE j.SourceFile = f.FileName)"); $key = is_string($_GET['j']) ? $_GET['j'] : ''; }
    else { $key = (int)($_GET['s'] ?? 0); $q = $pdo->prepare("SELECT f.FileName, f.SizeBytes, f.Sha256 FROM dbo.DriverPaySettlement s JOIN dbo.DriverPayFile f ON f.FileName = s.SourceFile WHERE s.SettlementID = CAST(:i AS int)"); }
    $q->execute([':i' => $key]); $d = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    if (!$d) { http_response_code(404); exit("No copy of this $what is stored."); }
    $size = (int)$d['SizeBytes']; $step = 2000;
    $r = $pdo->prepare("SELECT CONVERT(varchar(4000), SUBSTRING(Data, CAST(:o AS int), CAST(:l AS int)), 2) FROM dbo.DriverPayFile WHERE FileName = :f");
    for ($o = 1; $o <= $size; $o += $step) {
        $r->execute([':o' => $o, ':l' => $step, ':f' => $d['FileName']]); $hex = (string)$r->fetchColumn(); $r->closeCursor();
        $bin = strlen($hex) % 2 === 0 ? hex2bin($hex) : false; if ($bin === false || $bin === '') break; $buf .= $bin;
    }
    if (strlen($buf) !== $size || !hash_equals(strtolower(trim((string)$d['Sha256'])), hash('sha256', $buf))) { http_response_code(500); exit("This $what failed its integrity check and was not sent. Tell IT."); }
} catch (Throwable $e) { http_response_code(500); exit("The $what could not be read: " . h(safe_err($e))); }
$name = preg_replace(['/^(\d{8}_\d{6}_)+/', '/[^A-Za-z0-9._ -]+/'], ['', '_'], (string)$d['FileName']);   // without the Processed\ time stamp
header('Content-Type: ' . ($pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')); header('Content-Disposition: ' . ($pdf ? 'inline' : 'attachment') . '; filename="' . $name . '"'); header('Content-Length: ' . $size);
header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
echo $buf;
