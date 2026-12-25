<?php
// Union Contracts > Documents: stores a PDF for a contract, or retires one (POST only). Written as fuel_editor. Nothing is deleted: a replaced copy is retired.
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-contracts');
require __DIR__ . '/lib.php';
$cid = (int)($_POST['c'] ?? 0); $do = (string)($_POST['do'] ?? ''); $err = '';
$back = BASE_URL . '/payroll/contracts/?c=' . $cid . '&t=docs';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Location: ' . $back); exit; }
@set_time_limit(300);
try {
    $pdo = get_pdo_fuel(); $who = mb_substr(uc_who(), 0, 100);
    if ($do === 'retire') {
        $doc = (int)($_POST['doc'] ?? 0);
        $u = $pdo->prepare("UPDATE dbo.UnionContractDocument SET IsCurrent = 0, RetiredBy = :w, RetiredAt = GETDATE() WHERE DocID = CAST(:d AS int) AND ContractID = CAST(:c AS int) AND IsCurrent = 1");
        $u->execute([':w' => $who, ':d' => $doc, ':c' => $cid]); uc_doc_log($pdo, $doc, 'retire', 'Retired (kept)');
    } elseif ($do === 'upload') {
        $f = $_FILES['file'] ?? null; $title = trim((string)($_POST['title'] ?? '')); $rep = (int)($_POST['replaces'] ?? 0);
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('No file was received. It may be larger than the server allows.');
        if ($title === '') throw new RuntimeException('Give the document a title.');
        $size = (int)$f['size']; if ($size < 100 || $size > 15 * 1024 * 1024) throw new RuntimeException('The file must be a PDF of 15 MB or less.');
        if ((string)file_get_contents($f['tmp_name'], false, null, 0, 5) !== '%PDF-') throw new RuntimeException('Only PDF files are accepted.');
        $sha = hash_file('sha256', $f['tmp_name']); $name = mb_substr(preg_replace('/[^A-Za-z0-9._ ()-]+/', '_', basename((string)$f['name'])), 0, 200);
        $q = $pdo->prepare("SELECT TOP (1) Title FROM dbo.UnionContractDocument WHERE ContractID = CAST(:c AS int) AND Sha256 = :s AND IsComplete = 1 AND IsCurrent = 1"); $q->execute([':c' => $cid, ':s' => $sha]); $dup = $q->fetchColumn(); $q->closeCursor();
        if ($dup !== false) throw new RuntimeException('This exact file is already stored as "' . $dup . '".');
        $i = $pdo->prepare("INSERT INTO dbo.UnionContractDocument (ContractID, Title, FileName, SizeBytes, Sha256, Data, UploadedBy) VALUES (CAST(:c AS int), :t, :f, CAST(:z AS int), :s, 0x, :w)");
        $i->execute([':c' => $cid, ':t' => mb_substr($title, 0, 200), ':f' => $name, ':z' => $size, ':s' => $sha, ':w' => $who]);
        $doc = (int)$pdo->query("SELECT CAST(@@IDENTITY AS int)")->fetchColumn();
        $fh = fopen($f['tmp_name'], 'rb'); $u = $pdo->prepare("UPDATE dbo.UnionContractDocument SET Data = ISNULL(Data, 0x) + CONVERT(varbinary(max), CAST(:h AS varchar(max)), 1) WHERE DocID = CAST(:d AS int)");
        while (!feof($fh)) { $chunk = fread($fh, 60000); if ($chunk === '' || $chunk === false) break; $u->execute([':h' => '0x' . bin2hex($chunk), ':d' => $doc]); }
        fclose($fh);
        $len = (int)$pdo->query("SELECT DATALENGTH(Data) FROM dbo.UnionContractDocument WHERE DocID = " . $doc)->fetchColumn();
        if ($len !== $size) {   // left incomplete, so it is never listed or handed out
            uc_doc_log($pdo, $doc, 'fail', 'Upload stored ' . $len . ' of ' . $size . ' bytes'); throw new RuntimeException('The file did not store completely. Try again, and tell IT if it keeps happening.');
        }
        $pdo->exec("UPDATE dbo.UnionContractDocument SET IsComplete = 1 WHERE DocID = " . $doc);
        if ($rep > 0) { $u = $pdo->prepare("UPDATE dbo.UnionContractDocument SET IsCurrent = 0, RetiredBy = :w, RetiredAt = GETDATE() WHERE DocID = CAST(:d AS int) AND ContractID = CAST(:c AS int) AND IsCurrent = 1"); $u->execute([':w' => $who, ':d' => $rep, ':c' => $cid]); }
        uc_doc_log($pdo, $doc, 'upload', $name . ' (' . number_format($size) . ' bytes)' . ($rep > 0 ? ', replaces #' . $rep : ''));
    }
} catch (Throwable $e) { $err = safe_err($e); }   // the plain messages above are shown as they are, a database error only as a reference
if ($err !== '') $_SESSION['uc_err'] = $err;
header('Location: ' . $back . ($err === '' ? '&done=' . ($do === 'retire' ? 'retire' : 'upload') : '')); exit;
