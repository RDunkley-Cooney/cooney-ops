<?php
/**
 * Customer Rates: download one contract document (GET ?id=). Checks the same page access as the rest of Customer Rates, re-checks the stored SHA-256 so a damaged or altered file is never handed out,
 * logs the download, and sends the PDF as an attachment. The file is read from SQL Server in pieces (the FreeTDS driver cannot return a large binary column in one go).
 */
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
$id = (int)($_GET['id'] ?? 0); $pdo = get_pdo_rates();
$q = $pdo->prepare("SELECT DocID, CustomerID, FileName, SizeBytes, Sha256 FROM dbo.RateDocument WHERE DocID = :i"); $q->execute([':i' => $id]); $d = $q->fetch(); $q->closeCursor();
if (!$d) { http_response_code(404); exit('Document not found'); }
$log = function (string $act, string $detail) use ($pdo, $d) { $l = $pdo->prepare("INSERT INTO dbo.RateDocumentLog (DocID, CustomerID, Action, Who, Detail, IP) VALUES (:d, :c, :a, :w, :t, :ip)"); $l->execute([':d' => $d['DocID'], ':c' => $d['CustomerID'], ':a' => $act, ':w' => rates_who(), ':t' => $detail, ':ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]); };
try {
$size = (int)$d['SizeBytes']; $buf = ''; $step = 2000; $ctx = hash_init('sha256');   // 2000 bytes = 4000 hex characters: below the 4096 a FreeTDS connection returns by default, so no text-size setting is needed
$r = $pdo->prepare("SELECT CONVERT(varchar(4000), SUBSTRING(Data, CAST(:o AS int), CAST(:l AS int)), 2) FROM dbo.RateDocument WHERE DocID = CAST(:i AS int)");
for ($o = 1; $o <= $size; $o += $step) {
    $r->execute([':o' => $o, ':l' => $step, ':i' => $id]); $hex = (string)$r->fetchColumn(); $r->closeCursor();
    $bin = strlen($hex) % 2 === 0 ? hex2bin($hex) : false; if ($bin === false || $bin === '') break; hash_update($ctx, $bin); $buf .= $bin;
}
} catch (Throwable $e) { http_response_code(500); exit('The document could not be read from the database: ' . safe_err($e)); }
if (strlen($buf) !== $size || !hash_equals(strtolower((string)$d['Sha256']), hash_final($ctx))) { $log('fail', 'Integrity check failed on download'); http_response_code(500); exit('This document failed its integrity check (stored fingerprint does not match) and was not sent. Tell IT.'); }
try { $log('download', $d['FileName']); } catch (Throwable $e) { /* the download still goes ahead if the log line cannot be written */ }
$name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string)$d['FileName']);
header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $name . '"'); header('Content-Length: ' . $size);
header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
echo $buf;
