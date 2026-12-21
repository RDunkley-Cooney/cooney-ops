<?php
/**
 * Customer Rates > one account > Documents: the signed contract, amendments, rate sheets and policy documents for the account (PDF only), kept in SQL Server (dbo.RateDocument, sql/265) so they are
 * covered by the database backups. Anyone with Customer Rates access can open them. Every upload, download and retire is logged (dbo.RateDocumentLog), each file carries its SHA-256 fingerprint,
 * a replaced document stays as an older version, and nothing is deleted. Downloads go through document.php.
 */
$pageTitle = 'Customer Rates - Documents';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
$cid = (int)($_GET['id'] ?? $_POST['id'] ?? 0); $pdo = get_pdo_rates(); $msg = ''; $err = '';
$q = $pdo->prepare("SELECT CustomerID, Name FROM dbo.RateCustomer WHERE CustomerID = :c"); $q->execute([':c' => $cid]); $cust = $q->fetch(); $q->closeCursor();
if (!$cust) { http_response_code(404); exit('Customer not found'); }
$types = ['Contract' => 'Contract', 'Amendment' => 'Amendment', 'Rate sheet' => 'Rate sheet', 'Fuel surcharge' => 'Fuel surcharge program', 'Accessorials' => 'Accessorial policy', 'Business rules' => 'Business rules', 'Other' => 'Other'];
$who = rates_who(); $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
$log = function (?int $doc, string $act, string $detail) use ($pdo, $cid, $who, $ip) { $l = $pdo->prepare("INSERT INTO dbo.RateDocumentLog (DocID, CustomerID, Action, Who, Detail, IP) VALUES (:d, :c, :a, :w, :t, :ip)"); $l->execute([':d' => $doc, ':c' => $cid, ':a' => $act, ':w' => $who, ':t' => mb_substr($detail, 0, 300), ':ip' => $ip]); };
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    @set_time_limit(300);
    $do = (string)($_POST['do'] ?? '');
    try {
        if ($do === 'retire') {
            $docId = (int)($_POST['doc'] ?? 0);
            $u = $pdo->prepare("UPDATE dbo.RateDocument SET IsCurrent = 0, RetiredBy = :w, RetiredAt = GETDATE() WHERE DocID = :d AND CustomerID = :c AND IsCurrent = 1"); $u->execute([':w' => $who, ':d' => $docId, ':c' => $cid]);
            if ($u->rowCount()) { $log($docId, 'retire', 'Retired (kept, no longer current)'); $msg = 'Document retired. It is kept and can still be downloaded from the older versions list.'; }
        } elseif ($do === 'edit') {
            $docId = (int)($_POST['doc'] ?? 0); $title = trim((string)($_POST['title'] ?? '')); $type = (string)($_POST['dtype'] ?? 'Other'); $eff = trim((string)($_POST['eff'] ?? '')); $notes = trim((string)($_POST['notes'] ?? ''));
            if (!isset($types[$type])) throw new RuntimeException('Pick a document type');
            if ($title === '') throw new RuntimeException('Give the document a title');
            if ($eff !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eff) || !strtotime($eff))) throw new RuntimeException('The effective date is not a valid date');
            $o = $pdo->prepare("SELECT Title, DocType, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, Notes FROM dbo.RateDocument WHERE DocID = :d AND CustomerID = :c"); $o->execute([':d' => $docId, ':c' => $cid]); $old = $o->fetch(); $o->closeCursor();
            if (!$old) throw new RuntimeException('That document was not found');
            $u = $pdo->prepare("UPDATE dbo.RateDocument SET Title = :t, DocType = :y, EffectiveDate = :e, Notes = :n WHERE DocID = :d AND CustomerID = :c");
            $u->execute([':t' => mb_substr($title, 0, 200), ':y' => $type, ':e' => $eff !== '' ? $eff : null, ':n' => $notes !== '' ? mb_substr($notes, 0, 1000) : null, ':d' => $docId, ':c' => $cid]);
            $ch = []; if ((string)$old['Title'] !== $title) $ch[] = 'title "' . $old['Title'] . '" to "' . $title . '"'; if ((string)$old['DocType'] !== $type) $ch[] = 'type ' . $old['DocType'] . ' to ' . $type; if ((string)$old['Eff'] !== $eff) $ch[] = 'effective date ' . ($old['Eff'] ?: 'none') . ' to ' . ($eff ?: 'none'); if (trim((string)$old['Notes']) !== $notes) $ch[] = 'notes';
            if ($ch) { $log($docId, 'edit', 'Changed ' . implode('; ', $ch)); $msg = 'Document details saved. The PDF itself is unchanged.'; } else $msg = 'Nothing was changed.';
        } elseif ($do === 'upload') {
            $f = $_FILES['file'] ?? null; $title = trim((string)($_POST['title'] ?? '')); $type = (string)($_POST['dtype'] ?? 'Other'); $eff = trim((string)($_POST['eff'] ?? '')); $notes = trim((string)($_POST['notes'] ?? '')); $rep = (int)($_POST['replaces'] ?? 0);
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('No file was received (' . ($f ? 'upload error ' . $f['error'] : 'none chosen') . '). The server limit may be smaller than the file.');
            if (!isset($types[$type])) throw new RuntimeException('Pick a document type');
            if ($title === '') throw new RuntimeException('Give the document a title');
            if ($eff !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eff) || !strtotime($eff))) throw new RuntimeException('The effective date is not a valid date');
            $size = (int)$f['size']; if ($size < 100 || $size > 15 * 1024 * 1024) throw new RuntimeException('The file must be a PDF between 100 bytes and 15 MB');
            $head = (string)file_get_contents($f['tmp_name'], false, null, 0, 5); if ($head !== '%PDF-') throw new RuntimeException('Only PDF files are accepted');
            $sha = hash_file('sha256', $f['tmp_name']); $name = mb_substr(preg_replace('/[^A-Za-z0-9._ ()-]+/', '_', basename((string)$f['name'])), 0, 200);
            $dup = $pdo->prepare("SELECT TOP (1) Title FROM dbo.RateDocument WHERE CustomerID = :c AND Sha256 = :s"); $dup->execute([':c' => $cid, ':s' => $sha]); $dt = $dup->fetchColumn(); $dup->closeCursor();
            if ($dt !== false) throw new RuntimeException('This exact file is already stored for this customer ("' . $dt . '")');
            $ins = $pdo->prepare("INSERT INTO dbo.RateDocument (CustomerID, Title, DocType, EffectiveDate, Notes, FileName, SizeBytes, Sha256, Data, ReplacesDocID, UploadedBy) VALUES (:c, :t, :y, :e, :n, :f, :z, :s, 0x, :r, :w)");
            $ins->execute([':c' => $cid, ':t' => mb_substr($title, 0, 200), ':y' => $type, ':e' => $eff !== '' ? $eff : null, ':n' => $notes !== '' ? mb_substr($notes, 0, 1000) : null, ':f' => $name, ':z' => $size, ':s' => $sha, ':r' => $rep > 0 ? $rep : null, ':w' => $who]);
            $docId = (int)$pdo->query("SELECT CAST(@@IDENTITY AS int)")->fetchColumn();
            $fh = fopen($f['tmp_name'], 'rb'); $ok = true;
            while (!feof($fh)) { $chunk = fread($fh, 60000); if ($chunk === '' || $chunk === false) break;
                $u = $pdo->prepare("UPDATE dbo.RateDocument SET Data = ISNULL(Data, 0x) + CONVERT(varbinary(max), CAST(:h AS varchar(max)), 1) WHERE DocID = :d"); $u->execute([':h' => '0x' . bin2hex($chunk), ':d' => $docId]); }
            fclose($fh);
            $len = (int)$pdo->query("SELECT DATALENGTH(Data) FROM dbo.RateDocument WHERE DocID = " . $docId)->fetchColumn();
            if ($len !== $size) { $pdo->exec("DELETE FROM dbo.RateDocument WHERE DocID = " . $docId); $log(null, 'fail', 'Upload of ' . $name . ' stored ' . $len . ' of ' . $size . ' bytes and was removed'); throw new RuntimeException('The file did not store completely (' . $len . ' of ' . $size . ' bytes), so nothing was kept. Try again, and tell IT if it keeps happening.'); }
            if ($rep > 0) { $u = $pdo->prepare("UPDATE dbo.RateDocument SET IsCurrent = 0, RetiredBy = :w, RetiredAt = GETDATE() WHERE DocID = :d AND CustomerID = :c AND IsCurrent = 1"); $u->execute([':w' => $who, ':d' => $rep, ':c' => $cid]); }
            $log($docId, 'upload', $name . ' (' . number_format($size) . ' bytes, sha256 ' . substr($sha, 0, 12) . ')' . ($rep > 0 ? ', replaces #' . $rep : ''));
            $msg = 'Stored "' . $title . '" (' . number_format($size / 1024, 0) . ' KB). Fingerprint ' . substr($sha, 0, 12) . '...';
        }
        if ($msg !== '' && !headers_sent()) { header('Location: ' . BASE_URL . '/rates/documents.php?id=' . $cid . '&done=' . ($do === 'upload' ? 'upload' : ($do === 'edit' ? 'edit' : 'retire'))); exit; }   // so a refresh does not send the form again
    } catch (Throwable $e) { $err = $e instanceof RuntimeException ? safe_err($e) : 'The document could not be saved: ' . safe_err($e); }
}
if (($_GET['done'] ?? '') === 'upload') $msg = 'Document stored. Its fingerprint is in the activity log.'; elseif (($_GET['done'] ?? '') === 'edit') $msg = 'Document details saved. The PDF itself is unchanged.'; elseif (($_GET['done'] ?? '') === 'retire') $msg = 'Document retired. It is kept and can still be downloaded from the older versions list.';
$docs = []; $logs = []; $dbErr = '';
try {
    $q = $pdo->prepare("SELECT DocID, Title, DocType, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, Notes, FileName, SizeBytes, Sha256, ReplacesDocID, IsCurrent, UploadedBy, CONVERT(varchar(16), UploadedAt, 120) AS UpAt, RetiredBy, CONVERT(varchar(16), RetiredAt, 120) AS RetAt FROM dbo.RateDocument WHERE CustomerID = :c ORDER BY IsCurrent DESC, UploadedAt DESC"); $q->execute([':c' => $cid]); $docs = $q->fetchAll();
    $q = $pdo->prepare("SELECT TOP (60) l.DocID, l.Action, l.Who, l.Detail, l.IP, CONVERT(varchar(16), l.At, 120) AS At FROM dbo.RateDocumentLog l WHERE l.CustomerID = :c ORDER BY l.At DESC, l.LogID DESC"); $q->execute([':c' => $cid]); $logs = $q->fetchAll();
} catch (Throwable $e) { $dbErr = 'The document tables could not be read -- has sql/265 been run? ' . safe_err($e); }
$d = function (?string $v) { $t = $v ? strtotime($v) : 0; return $t ? date('M j, Y', $t) : ''; };
$dt = function (?string $v) { $t = $v ? strtotime($v) : 0; return $t ? date('M j, Y g:i A', $t) : ''; };
$cur = array_values(array_filter($docs, function ($x) { return (int)$x['IsCurrent'] === 1; })); $old = array_values(array_filter($docs, function ($x) { return (int)$x['IsCurrent'] !== 1; }));
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / <a href="' . BASE_URL . '/rates/customer.php?id=' . $cid . '">' . h($cust['Name']) . '</a> / Documents';
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-rates');
fuel_shell_head('Documents - ' . $cust['Name'], '<a class="fs-xb" href="' . h(BASE_URL) . '/rates/customer.php?id=' . $cid . '">Back to customer</a>');
$row = function (array $x) use ($d, $dt, $cid, $types) {
    $ed = ''; if ((int)$x['IsCurrent'] === 1) { $o = ''; foreach ($types as $k => $v) $o .= '<option value="' . h($k) . '"' . ($k === $x['DocType'] ? ' selected' : '') . '>' . h($v) . '</option>';
        $ed = '<tr class="dm-ed" hidden><td colspan="6"><form method="post" class="ed-f"><input type="hidden" name="id" value="' . $cid . '"><input type="hidden" name="do" value="edit"><input type="hidden" name="doc" value="' . (int)$x['DocID'] . '">'
            . '<label>Title</label><input type="text" name="title" maxlength="200" value="' . h($x['Title']) . '" required><label>Type</label><select name="dtype">' . $o . '</select><label>Effective date</label><input type="date" name="eff" value="' . h((string)$x['Eff']) . '"><label>Notes</label><textarea name="notes" rows="2" maxlength="1000">' . h((string)$x['Notes']) . '</textarea>'
            . '<p style="margin:8px 0 0"><button class="fs-xb pri" type="submit">Save</button> <button class="fs-xb ed-x" type="button">Cancel</button> <span class="dm">Changes the details only. To change the PDF itself, add a new one under Add a document and pick this one in Replaces.</span></p></form></td></tr>'; }
    return '<tr><td><b>' . h($x['Title']) . '</b>' . ($x['Notes'] ? '<br><span class="dm">' . h($x['Notes']) . '</span>' : '') . '</td><td>' . h($x['DocType']) . '</td><td>' . h($d($x['Eff'])) . '</td><td class="dm">' . h($x['FileName']) . '<br>' . number_format($x['SizeBytes'] / 1024, 0) . ' KB &middot; <span title="' . h($x['Sha256']) . '">' . h(substr($x['Sha256'], 0, 12)) . '&hellip;</span></td><td>' . h($x['UploadedBy']) . '<br><span class="dm">' . h($dt($x['UpAt'])) . '</span></td><td><a class="fs-xb" download href="' . h(BASE_URL) . '/rates/document.php?id=' . (int)$x['DocID'] . '">Download</a>' . ((int)$x['IsCurrent'] === 1 ? ' <button class="fs-xb ed-b" type="button">Edit</button>' : '')
    . ((int)$x['IsCurrent'] === 1 ? '<form method="post" style="display:inline" onsubmit="return confirm(\'Retire this document? It is kept, but is no longer shown as current.\');"><input type="hidden" name="id" value="' . $cid . '"><input type="hidden" name="do" value="retire"><input type="hidden" name="doc" value="' . (int)$x['DocID'] . '"><button class="fs-xb del" type="submit">Retire</button></form>' : '<br><span class="dm">retired ' . h($dt($x['RetAt'])) . ' by ' . h($x['RetiredBy']) . '</span>') . '</td></tr>' . $ed; };
?>
<style>
  .ed-f { background: #f5f8fc; border: 1px solid #d9e2ee; border-radius: 6px; padding: 8px 10px; } .ed-f label { display: block; font-size: 11px; font-weight: 600; color: #5b6b7f; text-transform: uppercase; margin: 6px 0 2px; } .ed-f input[type=text], .ed-f input[type=date], .ed-f select, .ed-f textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 12px; padding: 3px 5px; border: 1px solid #c4cfdd; border-radius: 4px; }
.dc2 { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 10px; flex: 1 1 auto; min-height: 0; } .dc2 > div { display: flex; flex-direction: column; gap: 10px; min-height: 0; } .dc2 .fx-card { overflow: auto; min-height: 0; flex: 1 1 0; } .dc2 td { word-break: break-word; }
.dc2 h3 { margin: 0 0 6px; font-size: 13px; } .dc2 table { width: 100%; border-collapse: collapse; } .dc2 th, .dc2 td { text-align: left; padding: 4px 6px; font-size: 12px; vertical-align: top; border-bottom: 1px solid #edf0f5; } .dc2 th { background: #eef3f9; } .dm { color: #7b8794; font-size: 11px; }
.dc2 label { display: block; font-size: 11px; font-weight: 600; color: #5b6b7f; text-transform: uppercase; margin: 6px 0 2px; } .dc2 input[type=text], .dc2 input[type=date], .dc2 select, .dc2 textarea { width: 100%; box-sizing: border-box; font: inherit; font-size: 12.5px; padding: 4px 6px; border: 1px solid #cfd7e4; border-radius: 6px; }
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; }
.fs-xb.pri { background: var(--accent, #2b5d8a); color: #fff; border-color: var(--accent, #2b5d8a); }
.dc2 .fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; color: #2b5d8a; cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; margin-right: 4px; } .dc2 .fs-xb.del { color: #b23a2e; } .dc2 .fs-xb.pri { background: #2b5d8a; color: #fff; border-color: #2b5d8a; }
.dmsg { padding: 6px 10px; border-radius: 6px; font-size: 12px; margin-bottom: 8px; } .dmsg.ok { background: #e7f5ee; color: #1f7a4d; } .dmsg.bad { background: #fbeaea; color: #b23a2e; }
</style>
<?php if ($msg): ?><div class="dmsg ok"><?= h($msg) ?></div><?php endif; ?><?php if ($err): ?><div class="dmsg bad"><?= h($err) ?></div><?php endif; ?><?php if ($dbErr): ?><div class="dmsg bad"><?= h($dbErr) ?></div><?php endif; ?>
<div class="dc2">
  <div>
    <div class="fx-card"><h3>Current documents <small class="dm"><?= count($cur) ?></small></h3>
      <?php if (!$cur): ?><p class="dm">Nothing uploaded yet.</p><?php else: ?><table><thead><tr><th>Document</th><th>Type</th><th>Effective</th><th>File</th><th>Uploaded</th><th></th></tr></thead><tbody><?php foreach ($cur as $x) echo $row($x); ?></tbody></table><?php endif; ?>
      <?php if ($old): ?><h3 style="margin-top:14px">Older versions and retired <small class="dm"><?= count($old) ?></small></h3><table><tbody><?php foreach ($old as $x) echo $row($x); ?></tbody></table><?php endif; ?></div>
    <div class="fx-card"><h3>Activity log</h3>
      <?php if (!$logs): ?><p class="dm">No activity yet.</p><?php else: ?><table><thead><tr><th>When</th><th>Who</th><th>Action</th><th>Detail</th></tr></thead><tbody><?php foreach ($logs as $l): ?><tr><td class="dm"><?= h($dt($l['At'])) ?></td><td><?= h($l['Who']) ?></td><td><?= h($l['Action']) ?></td><td class="dm"><?= h($l['Detail']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div>
  </div>
  <div><div class="fx-card"><h3>Add a document</h3>
    <form method="post" enctype="multipart/form-data"><input type="hidden" name="id" value="<?= $cid ?>"><input type="hidden" name="do" value="upload">
      <label>PDF file (max 15 MB)</label><input type="file" name="file" accept="application/pdf,.pdf" required>
      <label>Title</label><input type="text" name="title" maxlength="200" placeholder="e.g. Transportation agreement 2026" required>
      <label>Type</label><select name="dtype"><?php foreach ($types as $k => $v): ?><option value="<?= h($k) ?>"><?= h($v) ?></option><?php endforeach; ?></select>
      <label>Effective date</label><input type="date" name="eff">
      <label>Replaces (optional)</label><select name="replaces"><option value="0">Nothing -- a new document</option><?php foreach ($cur as $x): ?><option value="<?= (int)$x['DocID'] ?>"><?= h($x['Title']) ?></option><?php endforeach; ?></select>
      <label>Notes</label><textarea name="notes" rows="3" maxlength="1000"></textarea>
      <p style="margin:10px 0 0"><button class="fs-xb pri" type="submit">Upload</button></p>
      <p class="dm">The file is stored in the database (so it is backed up with it) and fingerprinted. Every upload and download is logged. Replacing a document keeps the old version.</p>
    </form></div></div>
</div>
<script>(function () {
  Array.prototype.forEach.call(document.querySelectorAll(".ed-b"), function (b) { b.addEventListener("click", function () { var tr = b.closest("tr").nextElementSibling; if (tr && tr.classList.contains("dm-ed")) tr.hidden = !tr.hidden; }); });
  Array.prototype.forEach.call(document.querySelectorAll(".ed-x"), function (b) { b.addEventListener("click", function () { b.closest("tr").hidden = true; }); });
})();</script>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
