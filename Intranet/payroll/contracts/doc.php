<?php
// Union Contracts: opens one stored PDF (?id=). The stored SHA-256 is checked again first, so a damaged file is never handed out, and the download is logged.
// The file is read in pieces of 2000 bytes, as rates/document.php does (the FreeTDS driver cannot return a large binary column in one go).
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-contracts');
require __DIR__ . '/lib.php';
$id = (int)($_GET['id'] ?? 0); $buf = '';
try {
    $pdo = get_pdo_fuel();
    $q = $pdo->prepare("SELECT DocID, FileName, SizeBytes, Sha256 FROM dbo.UnionContractDocument WHERE DocID = CAST(:i AS int) AND IsComplete = 1"); $q->execute([':i' => $id]); $d = $q->fetch(); $q->closeCursor();
    if (!$d) { http_response_code(404); exit('Document not found'); }
    $size = (int)$d['SizeBytes']; $step = 2000;
    $r = $pdo->prepare("SELECT CONVERT(varchar(4000), SUBSTRING(Data, CAST(:o AS int), CAST(:l AS int)), 2) FROM dbo.UnionContractDocument WHERE DocID = CAST(:i AS int)");
    for ($o = 1; $o <= $size; $o += $step) {
        $r->execute([':o' => $o, ':l' => $step, ':i' => $id]); $hex = (string)$r->fetchColumn(); $r->closeCursor();
        $bin = strlen($hex) % 2 === 0 ? hex2bin($hex) : false; if ($bin === false || $bin === '') break; $buf .= $bin;
    }
    if (strlen($buf) !== $size || !hash_equals(strtolower((string)$d['Sha256']), hash('sha256', $buf))) {
        uc_doc_log($pdo, $id, 'fail', 'Integrity check failed on download'); http_response_code(500); exit('This document failed its integrity check and was not sent. Tell IT.');
    }
    try { uc_doc_log($pdo, $id, 'download', (string)$d['FileName']); } catch (Throwable $e) { /* still opens if the log line cannot be written */ }
} catch (Throwable $e) { http_response_code(500); exit('The document could not be read: ' . h(safe_err($e))); }
header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string)$d['FileName']) . '"'); header('Content-Length: ' . $size);
header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
echo $buf;
