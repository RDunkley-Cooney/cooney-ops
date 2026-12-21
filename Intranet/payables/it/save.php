<?php
// JSON POST endpoint for IT Payables edits. Uses get_pdo_fuel() (the fuel_editor login, same as maintenance/vehicles/save.php);
// sql/113 grants it what it needs and creates dbo.ITChangeLog.
//   action=saveAccount  account, site, stype, acctnum, svcaddr, notes, active(1|0), remit (the vendor's remit address), effective (YYYY-MM-DD)
//   action=history      account  -- change log for the account and its vendor
//   action=setBilling   service, billing (Fixed|Variable|Usage)
//   action=updateRate   rateid, rate, unit, from, to, comment -- edit one stored rate line
//   action=deleteRate   rateid -- remove one stored rate line (logged)
//   action=addRate      service, rate, unit, effective (YYYY-MM-DD), comment -- a new rate line for a service
// Every changed field is logged with its old value and the date the change took effect.
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payables-it');
header('Content-Type: application/json');

function respond(bool $ok, string $error = '', array $extra = []) {
    echo json_encode($ok ? (['success' => true] + $extra) : ['success' => false, 'error' => $error]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); respond(false, 'POST required'); }

$action = trim((string)($_POST['action'] ?? ''));
$u = current_user();
$by = $u ? (string)($u['Username'] ?? '') : '';

if ($action === 'addRate') {
    // A new rate for a service from an effective date. The rate that was current on that date is closed the day before,
    // and the new one ends the day before the next later rate (if any), so the history stays one rate at a time.
    $sid = (int)($_POST['service'] ?? 0);
    $rateRaw = str_replace([',', '$', ' '], '', (string)($_POST['rate'] ?? ''));
    if ($rateRaw === '') $rateRaw = '0';   // a variable-cost service has no fixed rate: blank saves as $0.00
    $eff = (string)($_POST['effective'] ?? '');
    if ($sid <= 0) { http_response_code(400); respond(false, 'pick a service'); }
    if ($rateRaw === '' || !is_numeric($rateRaw) || (float)$rateRaw < 0 || (float)$rateRaw > 1000000) { http_response_code(400); respond(false, 'enter a valid rate'); }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eff)) { http_response_code(400); respond(false, 'enter the date the rate starts'); }
    $unit = mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 20); if ($unit === '') $unit = 'per invoice';
    $comment = mb_substr(trim((string)($_POST['comment'] ?? '')), 0, 200); if ($comment === '') $comment = null;
    try {
        $pdo = get_pdo_fuel();
        $chk = $pdo->prepare("SELECT 1 FROM dbo.ITService WHERE ServiceID = :s");
        $chk->execute([':s' => $sid]);
        if (!$chk->fetchColumn()) { http_response_code(404); respond(false, 'unknown service'); }
        $pdo->beginTransaction();
        try {
            // close whatever was open or running past the new start date
            $pdo->prepare("UPDATE dbo.ITServiceRate SET EffectiveTo = DATEADD(day, -1, CAST(:e AS date))
                           WHERE ServiceID = :s AND (EffectiveFrom IS NULL OR EffectiveFrom < CAST(:e2 AS date)) AND (EffectiveTo IS NULL OR EffectiveTo >= CAST(:e3 AS date))")
                ->execute([':e' => $eff, ':e2' => $eff, ':e3' => $eff, ':s' => $sid]);
            $nx = $pdo->prepare("SELECT CONVERT(varchar(10), MIN(EffectiveFrom), 120) FROM dbo.ITServiceRate WHERE ServiceID = :s AND EffectiveFrom > CAST(:e AS date)");
            $nx->execute([':s' => $sid, ':e' => $eff]);
            $next = $nx->fetchColumn();
            $toD = trim((string)($_POST['to'] ?? ''));   // optional end date (e.g. the contract's renewal date); it may not run past the day before the next later rate
            if ($toD !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $toD) || $toD < $eff)) throw new InvalidArgumentException('the end date must be on or after the start date');
            if ($toD !== '' && $next && $toD >= $next) $toD = '';   // the next rate already ends it
            $pdo->prepare("INSERT INTO dbo.ITServiceRate (ServiceID, Rate, RateUnit, EffectiveFrom, EffectiveTo, Comment, Source, CreatedBy)
                           VALUES (:s, :r, :u, :e, " . ($toD !== '' ? "CAST(:t AS date)" : ($next ? "DATEADD(day, -1, CAST(:n AS date))" : "NULL")) . ", :c, 'Added on page', :by)")
                ->execute(array_merge([':s' => $sid, ':r' => $rateRaw, ':u' => $unit, ':e' => $eff, ':c' => $comment, ':by' => $by], $toD !== '' ? [':t' => $toD] : ($next ? [':n' => $next] : [])));
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        respond(true);
    } catch (Throwable $e) {
        http_response_code(500); respond(false, 'database error -- run sql/113 if you have not');
    }
}

if ($action === 'invoiceLines') {
    // What the line editor on an invoice needs: the invoice header, its lines, and the services on its account.
    $iid = (int)($_POST['invoice'] ?? 0); if ($iid <= 0) { http_response_code(400); respond(false, 'choose an invoice'); }
    try {
        $pdo = get_pdo_fuel();
        $g = $pdo->prepare("SELECT InvoiceID, AccountCode, CONVERT(varchar(10), InvoiceDate, 120) AS D, InvoiceNumber, SubTotal, Tax, Total FROM dbo.ITInvoice WHERE InvoiceID = :i"); $g->execute([':i' => $iid]); $inv = $g->fetch(PDO::FETCH_ASSOC);
        if (!$inv) { http_response_code(404); respond(false, 'that invoice was not found'); }
        $l = $pdo->prepare("SELECT LineID, ServiceID, ServiceName, Amount, IsInformational FROM dbo.ITInvoiceLine WHERE InvoiceID = :i ORDER BY LineSeq, LineID"); $l->execute([':i' => $iid]); $lineRows = $l->fetchAll(PDO::FETCH_ASSOC);   // read the lines before running the next query: the dblib connection allows one open result at a time
        $sv = $pdo->prepare("SELECT ServiceID, ServiceName FROM dbo.ITService WHERE AccountCode = :a ORDER BY Active DESC, SortOrder, ServiceName"); $sv->execute([':a' => $inv['AccountCode']]); $svcRows = $sv->fetchAll(PDO::FETCH_ASSOC);
        respond(true, '', ['invoice' => ['id' => (int)$inv['InvoiceID'], 'sub' => (float)$inv['SubTotal'], 'tax' => (float)$inv['Tax'], 'total' => (float)$inv['Total']],
            'lines' => array_map(function ($r) { return ['id' => (int)$r['LineID'], 'sid' => $r['ServiceID'] === null ? 0 : (int)$r['ServiceID'], 'name' => (string)$r['ServiceName'], 'amt' => (float)$r['Amount'], 'info' => (int)$r['IsInformational']]; }, $lineRows),
            'services' => array_map(function ($r) { return ['id' => (int)$r['ServiceID'], 'n' => (string)$r['ServiceName']]; }, $svcRows)]);
    } catch (Throwable $e) {
        error_log('payables/it/save.php invoiceLines: ' . $e->getMessage());
        http_response_code(500); respond(false, 'Could not load the invoice: ' . substr(trim(safe_err($e)), 0, 300));
    }
}

if ($action === 'updateInvoice') {
    // Edit the lines of an invoice: change a line, add one, remove one (information-only lines are left alone), then save the sub-total, tax and total.
    $iid = (int)($_POST['invoice'] ?? 0); if ($iid <= 0) { http_response_code(400); respond(false, 'choose an invoice'); }
    $num = function ($v) { $v = str_replace([',', '$', ' '], '', (string)$v); return ($v !== '' && is_numeric($v) && abs((float)$v) <= 10000000) ? number_format((float)$v, 4, '.', '') : null; };
    $sub = $num($_POST['subtotal'] ?? ''); $tax = $num($_POST['tax'] ?? ''); $total = $num($_POST['total'] ?? '');
    if ($sub === null) { http_response_code(400); respond(false, 'enter the sub-total'); }
    if ($tax === null) $tax = '0.0000'; if ($total === null) $total = number_format((float)$sub + (float)$tax, 4, '.', '');
    $lines = json_decode((string)($_POST['lines'] ?? '[]'), true); if (!is_array($lines) || count($lines) > 100) { http_response_code(400); respond(false, 'the lines could not be read'); }
    try {
        $pdo = get_pdo_fuel();
        $pdo->exec('SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON');
        $g = $pdo->prepare("SELECT AccountCode, SubTotal, Total FROM dbo.ITInvoice WHERE InvoiceID = :i"); $g->execute([':i' => $iid]); $inv = $g->fetch(PDO::FETCH_ASSOC);
        if (!$inv) { http_response_code(404); respond(false, 'that invoice was not found'); }
        $acct = $inv['AccountCode'];
        $ex = $pdo->prepare("SELECT LineID, IsInformational FROM dbo.ITInvoiceLine WHERE InvoiceID = :i"); $ex->execute([':i' => $iid]);
        $have = []; foreach ($ex->fetchAll(PDO::FETCH_ASSOC) as $r) $have[(int)$r['LineID']] = (int)$r['IsInformational'];
        $svc = $pdo->prepare("SELECT ServiceName FROM dbo.ITService WHERE ServiceID = :s AND AccountCode = :a");
        $pdo->beginTransaction();
        try {
            $keep = [];
            $seq = (int)$pdo->query("SELECT ISNULL(MAX(LineSeq), 0) FROM dbo.ITInvoiceLine WHERE InvoiceID = " . $iid)->fetchColumn();
            $up = $pdo->prepare("UPDATE dbo.ITInvoiceLine SET ServiceID = :s, ServiceName = :n, Amount = :a WHERE LineID = :l AND InvoiceID = :i");
            $in = $pdo->prepare("INSERT INTO dbo.ITInvoiceLine (InvoiceID, LineSeq, ServiceID, ServiceName, Amount, IsInformational) VALUES (:i, :q, :s, :n, :a, 0)");
            foreach ($lines as $l) {
                $amt = $num($l['amount'] ?? ''); if ($amt === null) continue;
                $sid = (int)($l['service'] ?? 0); $name = mb_substr(trim((string)($l['name'] ?? '')), 0, 200); $lid = (int)($l['id'] ?? 0);
                if ($sid > 0) { $svc->execute([':s' => $sid, ':a' => $acct]); $nm = $svc->fetchColumn(); if ($nm === false) $sid = 0; elseif ($name === '' || !empty($l['useSvcName'])) $name = (string)$nm; }
                if ($name === '') $name = 'Charge';
                $sv = $sid > 0 ? $sid : null; $st = $sid > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL;
                if ($lid > 0 && isset($have[$lid]) && !$have[$lid]) {
                    $up->bindValue(':s', $sv, $st); $up->bindValue(':n', $name); $up->bindValue(':a', $amt); $up->bindValue(':l', $lid, PDO::PARAM_INT); $up->bindValue(':i', $iid, PDO::PARAM_INT); $up->execute(); $keep[$lid] = 1;
                } else {
                    $in->bindValue(':i', $iid, PDO::PARAM_INT); $in->bindValue(':q', ++$seq, PDO::PARAM_INT); $in->bindValue(':s', $sv, $st); $in->bindValue(':n', $name); $in->bindValue(':a', $amt); $in->execute();
                }
            }
            $del = $pdo->prepare("DELETE FROM dbo.ITInvoiceLine WHERE LineID = :l AND InvoiceID = :i AND IsInformational = 0");
            foreach ($have as $lid => $info) if (!$info && !isset($keep[$lid])) { $del->execute([':l' => $lid, ':i' => $iid]); }
            $pdo->prepare("UPDATE dbo.ITInvoice SET SubTotal = :s, Tax = :t, Total = :tt, ModifiedAt = GETDATE(), ModifiedBy = :by WHERE InvoiceID = :i")->execute([':s' => $sub, ':t' => $tax, ':tt' => $total, ':by' => $by, ':i' => $iid]);
            try {
                $pdo->prepare("INSERT INTO dbo.ITChangeLog (EntityType, EntityKey, FieldName, OldValue, NewValue, EffectiveFrom, ChangedBy) VALUES ('Invoice', :k, 'Lines edited', :o, :n, CAST(GETDATE() AS date), :by)")
                    ->execute([':k' => (string)$iid, ':o' => 'sub-total ' . $inv['SubTotal'] . ', total ' . $inv['Total'], ':n' => 'sub-total ' . $sub . ', total ' . $total, ':by' => $by]);
            } catch (Throwable $e) { }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        respond(true);
    } catch (Throwable $e) {
        error_log('payables/it/save.php updateInvoice: ' . $e->getMessage());
        http_response_code(500); respond(false, 'Not saved: ' . substr(trim(safe_err($e)), 0, 300) . ' (has sql/132 been run?)');
    }
}

if ($action === 'deleteInvoice') {
    // Removes one invoice and its lines (the invoice is written to dbo.ITChangeLog first, with its account, date, number and total).
    $iid = (int)($_POST['invoice'] ?? 0); if ($iid <= 0) { http_response_code(400); respond(false, 'choose an invoice'); }
    try {
        $pdo = get_pdo_fuel();
        $pdo->exec('SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON');
        $g = $pdo->prepare("SELECT AccountCode, CONVERT(varchar(10), InvoiceDate, 120) AS D, InvoiceNumber, Total FROM dbo.ITInvoice WHERE InvoiceID = :i"); $g->execute([':i' => $iid]); $row = $g->fetch(PDO::FETCH_ASSOC);
        if (!$row) { http_response_code(404); respond(false, 'that invoice was not found'); }
        $pdo->beginTransaction();
        try {
            try {
                $pdo->prepare("INSERT INTO dbo.ITChangeLog (EntityType, EntityKey, FieldName, OldValue, NewValue, EffectiveFrom, ChangedBy) VALUES ('Invoice', :k, 'Deleted', :o, NULL, CAST(GETDATE() AS date), :by)")
                    ->execute([':k' => (string)$iid, ':o' => mb_substr($row['AccountCode'] . ' ' . $row['D'] . ' #' . $row['InvoiceNumber'] . ' total ' . $row['Total'], 0, 400), ':by' => $by]);
            } catch (Throwable $e) { }   // the log is a courtesy: a log failure must not block the delete
            $pdo->prepare("DELETE FROM dbo.ITInvoiceLine WHERE InvoiceID = :i")->execute([':i' => $iid]);
            $pdo->prepare("DELETE FROM dbo.ITInvoice WHERE InvoiceID = :i")->execute([':i' => $iid]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        respond(true);
    } catch (Throwable $e) {
        error_log('payables/it/save.php deleteInvoice: ' . $e->getMessage());
        http_response_code(500); respond(false, 'Not deleted: ' . substr(trim(safe_err($e)), 0, 300) . ' (has sql/132 been run?)');
    }
}

if ($action === 'addInvoice') {
    // A new invoice keyed by hand: account, date, number, its lines (service + amount), sub-total, tax, total.
    $acct = trim((string)($_POST['account'] ?? '')); $date = trim((string)($_POST['date'] ?? '')); $num = mb_substr(trim((string)($_POST['number'] ?? '')), 0, 50);
    $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500);
    $money = function ($k) { $v = str_replace([',', '$', ' '], '', (string)($_POST[$k] ?? '')); if ($v === '') return null; if (!is_numeric($v) || abs((float)$v) > 10000000) { http_response_code(400); respond(false, 'enter a valid amount for ' . $k); } return number_format((float)$v, 4, '.', ''); };
    if ($acct === '' || strlen($acct) > 20) { http_response_code(400); respond(false, 'choose the account'); }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { http_response_code(400); respond(false, 'enter the invoice date'); }
    $sub = $money('subtotal'); $tax = $money('tax'); $total = $money('total');
    if ($sub === null) { http_response_code(400); respond(false, 'enter the sub-total'); }
    if ($tax === null) $tax = '0.0000'; if ($total === null) $total = number_format((float)$sub + (float)$tax, 4, '.', '');
    $lines = json_decode((string)($_POST['lines'] ?? '[]'), true); if (!is_array($lines) || count($lines) > 60) $lines = [];
    try {
        $pdo = get_pdo_fuel();
        $pdo->exec('SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON');   // the connection has these off, and a table with an index or indexed view refuses the INSERT otherwise
        $ck = $pdo->prepare("SELECT 1 FROM dbo.ITAccount WHERE AccountCode = :a"); $ck->execute([':a' => $acct]);
        if (!$ck->fetchColumn()) { http_response_code(404); respond(false, 'unknown account'); }
        $dup = $pdo->prepare("SELECT 1 FROM dbo.ITInvoice WHERE AccountCode = :a AND InvoiceDate = :d AND ISNULL(InvoiceNumber, '') = :n");
        $dup->execute([':a' => $acct, ':d' => $date, ':n' => $num]);
        if ($dup->fetchColumn()) { http_response_code(409); respond(false, 'that invoice is already on the list (same account, date and number)'); }
        $svc = $pdo->prepare("SELECT ServiceID, ServiceName FROM dbo.ITService WHERE ServiceID = :s AND AccountCode = :a");
        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare("INSERT INTO dbo.ITInvoice (AccountCode, InvoiceDate, InvoiceNumber, SubTotal, Tax, Total, SourceSheet, Notes, CreatedBy)
                                  VALUES (:a, :d, :n, :s, :t, :tt, 'Keyed', :no, :by)");
            $ins->bindValue(':a', $acct); $ins->bindValue(':d', $date); $ins->bindValue(':n', $num === '' ? null : $num, $num === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $ins->bindValue(':s', $sub); $ins->bindValue(':t', $tax); $ins->bindValue(':tt', $total);
            $ins->bindValue(':no', $notes === '' ? null : $notes, $notes === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $ins->bindValue(':by', $by);
            $ins->execute();
            $g = $pdo->prepare("SELECT MAX(InvoiceID) FROM dbo.ITInvoice WHERE AccountCode = :a AND InvoiceDate = :d AND ISNULL(InvoiceNumber, '') = :n");   // the id of the row just added (SCOPE_IDENTITY is not reliable across separate statements here)
            $g->execute([':a' => $acct, ':d' => $date, ':n' => $num]); $id = (int)$g->fetchColumn();
            if ($id <= 0) throw new RuntimeException('the new invoice could not be found after it was added');
            $li = $pdo->prepare("INSERT INTO dbo.ITInvoiceLine (InvoiceID, LineSeq, ServiceID, ServiceName, Amount, IsInformational) VALUES (:i, :q, :s, :n, :a, 0)");
            $seq = 0; $n = 0;
            foreach ($lines as $l) {
                $amt = str_replace([',', '$', ' '], '', (string)($l['amount'] ?? '')); if ($amt === '' || !is_numeric($amt)) continue;
                $sid = (int)($l['service'] ?? 0); $name = mb_substr(trim((string)($l['name'] ?? '')), 0, 200);
                if ($sid <= 0 && !empty($l['newSvc']) && $name !== '') {   // "also add as a new service": reuse a service of that name on the account, else create it
                    $fs = $pdo->prepare("SELECT ServiceID FROM dbo.ITService WHERE AccountCode = :a AND ServiceName = :n"); $fs->execute([':a' => $acct, ':n' => $name]); $sid = (int)$fs->fetchColumn();
                    if ($sid <= 0) {
                        $is = $pdo->prepare("INSERT INTO dbo.ITService (AccountCode, ServiceName, SortOrder, BillingType, Active, CreatedBy) VALUES (:a, :n, ISNULL((SELECT MAX(SortOrder) FROM dbo.ITService WHERE AccountCode = :a2), 0) + 10, 'Fixed', 1, :by)");
                        $is->execute([':a' => $acct, ':a2' => $acct, ':n' => $name, ':by' => $by]); $fs->execute([':a' => $acct, ':n' => $name]); $sid = (int)$fs->fetchColumn();
                    }
                }
                if ($sid > 0) { $svc->execute([':s' => $sid, ':a' => $acct]); $sr = $svc->fetch(PDO::FETCH_ASSOC); if ($sr) { $name = $name !== '' ? $name : (string)$sr['ServiceName']; } else { $sid = 0; } }
                if ($name === '') $name = 'Charge';
                $li->bindValue(':i', $id, PDO::PARAM_INT); $li->bindValue(':q', ++$seq, PDO::PARAM_INT);
                $li->bindValue(':s', $sid > 0 ? $sid : null, $sid > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL); $li->bindValue(':n', $name); $li->bindValue(':a', number_format((float)$amt, 4, '.', ''));
                $li->execute(); $n++;
            }
            if (count($lines) > 0 && $n === 0) {   // lines were sent but none could be saved: undo the invoice instead of leaving one with no lines
                error_log('payables/it/save.php addInvoice: no usable lines in ' . substr((string)($_POST['lines'] ?? ''), 0, 500));
                throw new RuntimeException('none of the ' . count($lines) . ' line(s) had a usable amount, so nothing was saved');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        respond(true, '', ['id' => $id, 'lines' => $n]);
    } catch (Throwable $e) {
        error_log('payables/it/save.php addInvoice: ' . $e->getMessage());
        $why = trim(safe_err($e)); if (strlen($why) > 450) $why = substr($why, 0, 450);
        http_response_code(500); respond(false, 'Not saved: ' . $why . ' (has sql/132 been run?)');
    }
}

if ($action === 'serviceFromLine') {
    // An invoice line that has no service yet becomes one (on the invoice's account) and the line is linked to it; an existing service of the same name is reused.
    $line = (int)($_POST['line'] ?? 0); $bt = (string)($_POST['billing'] ?? 'Fixed'); $end = trim((string)($_POST['end'] ?? ''));
    if ($line <= 0) { http_response_code(400); respond(false, 'choose a line'); }
    if (!in_array($bt, ['Fixed', 'Variable', 'Usage'], true)) $bt = 'Fixed';
    if ($end !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) { http_response_code(400); respond(false, 'enter the expiry as a date'); }
    try {
        $pdo = get_pdo_fuel();
        $pdo->exec('SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON');
        $g = $pdo->prepare("SELECT l.ServiceID, l.ServiceName, i.AccountCode FROM dbo.ITInvoiceLine l JOIN dbo.ITInvoice i ON i.InvoiceID = l.InvoiceID WHERE l.LineID = :l");
        $g->execute([':l' => $line]); $r = $g->fetch(PDO::FETCH_ASSOC);
        if (!$r) { http_response_code(404); respond(false, 'unknown line'); }
        if ($r['ServiceID'] !== null) respond(true, '', ['linked' => true]);
        $name = mb_substr(trim((string)$r['ServiceName']), 0, 200); if ($name === '') { http_response_code(400); respond(false, 'the line has no name to use'); }
        $pdo->beginTransaction();
        try {
            $f = $pdo->prepare("SELECT ServiceID FROM dbo.ITService WHERE AccountCode = :a AND ServiceName = :n"); $f->execute([':a' => $r['AccountCode'], ':n' => $name]);
            $sid = (int)$f->fetchColumn(); $linked = $sid > 0;
            if (!$linked) {
                $ins = $pdo->prepare("INSERT INTO dbo.ITService (AccountCode, ServiceName, SortOrder, BillingType, Active, TermEnd, CreatedBy)
                                      VALUES (:a, :n, ISNULL((SELECT MAX(SortOrder) FROM dbo.ITService WHERE AccountCode = :a2), 0) + 10, :b, 1, :e, :by)");
                $ins->bindValue(':a', $r['AccountCode']); $ins->bindValue(':a2', $r['AccountCode']); $ins->bindValue(':n', $name); $ins->bindValue(':b', $bt);
                $ins->bindValue(':e', $end === '' ? null : $end, $end === '' ? PDO::PARAM_NULL : PDO::PARAM_STR); $ins->bindValue(':by', $by); $ins->execute();
                $f->execute([':a' => $r['AccountCode'], ':n' => $name]); $sid = (int)$f->fetchColumn();
            }
            if ($sid <= 0) throw new RuntimeException('the new service could not be found after it was added');
            $up = $pdo->prepare("UPDATE dbo.ITInvoiceLine SET ServiceID = :s WHERE LineID = :l AND ServiceID IS NULL");
            $up->bindValue(':s', $sid, PDO::PARAM_INT); $up->bindValue(':l', $line, PDO::PARAM_INT); $up->execute();
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        respond(true, '', ['linked' => $linked, 'service' => $sid]);
    } catch (Throwable $e) {
        error_log('payables/it/save.php serviceFromLine: ' . $e->getMessage());
        http_response_code(500); respond(false, 'Not saved: ' . substr(trim(safe_err($e)), 0, 300) . ' (have sql/132 and sql/133 been run?)');
    }
}

if ($action === 'setTerm' || $action === 'addService') {
    // Renewal tracking on a service (sql/133): when it started and when it renews / expires. addService also creates the service on an account.
    $d = function ($k) { $v = trim((string)($_POST[$k] ?? '')); if ($v === '') return null; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { http_response_code(400); respond(false, 'enter ' . $k . ' as a date'); } return $v; };
    $start = $d('start'); $end = $d('end');
    if ($start !== null && $end !== null && $end < $start) { http_response_code(400); respond(false, 'the expiry date is before the start date'); }
    try {
        $pdo = get_pdo_fuel();
        $pdo->exec('SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON');
        $nv = function ($st, $k, $v) { $st->bindValue($k, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR); };
        if ($action === 'setTerm') {
            $sid = (int)($_POST['service'] ?? 0); if ($sid <= 0) { http_response_code(400); respond(false, 'pick a service'); }
            $st = $pdo->prepare("UPDATE dbo.ITService SET TermStart = :s, TermEnd = :e, ModifiedAt = GETDATE(), ModifiedBy = :by WHERE ServiceID = :id");
            $nv($st, ':s', $start); $nv($st, ':e', $end); $st->bindValue(':by', $by); $st->bindValue(':id', $sid, PDO::PARAM_INT); $st->execute();
            if ($st->rowCount() < 1) { http_response_code(404); respond(false, 'unknown service'); }
            respond(true);
        }
        $acct = trim((string)($_POST['account'] ?? '')); $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 200); $bt = (string)($_POST['billing'] ?? 'Fixed');
        $newV = mb_substr(trim((string)($_POST['newvendor'] ?? '')), 0, 100);
        if ($newV !== '') {   // a vendor that is not on the list yet: create it and its first account, then the service below
            $acct = strtoupper($acct);
            if (!preg_match('/^[A-Z0-9][A-Z0-9 _-]{0,19}$/', $acct)) { http_response_code(400); respond(false, 'the account code can have up to 20 letters, numbers, spaces or -'); }
            $ca = $pdo->prepare("SELECT 1 FROM dbo.ITAccount WHERE AccountCode = :a"); $ca->execute([':a' => $acct]);
            if ($ca->fetchColumn()) { http_response_code(409); respond(false, 'that account code is already in use'); }
            $pdo->beginTransaction();
            try {
                $cv = $pdo->prepare("SELECT VendorID FROM dbo.ITVendor WHERE VendorName = :n"); $cv->execute([':n' => $newV]); $vid = (int)$cv->fetchColumn();
                if (!$vid) {
                    $pdo->prepare("INSERT INTO dbo.ITVendor (VendorName, Active, CreatedBy) VALUES (:n, 1, :by)")->execute([':n' => $newV, ':by' => $by]);
                    $cv->execute([':n' => $newV]); $vid = (int)$cv->fetchColumn();
                }
                if (!$vid) throw new RuntimeException('the vendor could not be created');
                $pdo->prepare("INSERT INTO dbo.ITAccount (AccountCode, VendorID, Active, CreatedBy) VALUES (:a, :v, 1, :by)")->execute([':a' => $acct, ':v' => $vid, ':by' => $by]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        }
        if ($acct === '' || $name === '') { http_response_code(400); respond(false, 'choose the account and enter the service name'); }
        if (!in_array($bt, ['Fixed', 'Variable', 'Usage'], true)) $bt = 'Fixed';
        $ck = $pdo->prepare("SELECT 1 FROM dbo.ITAccount WHERE AccountCode = :a"); $ck->execute([':a' => $acct]); if (!$ck->fetchColumn()) { http_response_code(404); respond(false, 'unknown account'); }
        $dup = $pdo->prepare("SELECT ServiceID FROM dbo.ITService WHERE AccountCode = :a AND ServiceName = :n"); $dup->execute([':a' => $acct, ':n' => $name]);
        if ($dup->fetchColumn()) { http_response_code(409); respond(false, 'that service is already on the account; pick it from the list instead'); }
        $st = $pdo->prepare("INSERT INTO dbo.ITService (AccountCode, ServiceName, SortOrder, BillingType, Active, TermStart, TermEnd, CreatedBy)
                             VALUES (:a, :n, ISNULL((SELECT MAX(SortOrder) FROM dbo.ITService WHERE AccountCode = :a2), 0) + 10, :b, 1, :s, :e, :by)");
        $st->bindValue(':a', $acct); $st->bindValue(':a2', $acct); $st->bindValue(':n', $name); $st->bindValue(':b', $bt); $nv($st, ':s', $start); $nv($st, ':e', $end); $st->bindValue(':by', $by);
        $st->execute();
        respond(true);
    } catch (Throwable $e) {
        error_log('payables/it/save.php ' . $action . ': ' . $e->getMessage());
        http_response_code(500); respond(false, 'Not saved: ' . substr(trim(safe_err($e)), 0, 300) . ' (has sql/133 and sql/135 been run?)');
    }
}

if ($action === 'setBilling') {
    // How a service is billed: Fixed (same amount each time), Variable (amount changes every invoice) or Usage (rate x quantity). Logged.
    $sid = (int)($_POST['service'] ?? 0);
    $bt = (string)($_POST['billing'] ?? '');
    if ($sid <= 0 || !in_array($bt, ['Fixed', 'Variable', 'Usage'], true)) { http_response_code(400); respond(false, 'pick a service and a billing type'); }
    try {
        $pdo = get_pdo_fuel();
        $g = $pdo->prepare("SELECT BillingType FROM dbo.ITService WHERE ServiceID = :s");
        $g->execute([':s' => $sid]);
        $old = $g->fetchColumn();
        if ($old === false) { http_response_code(404); respond(false, 'unknown service'); }
        if ((string)$old !== $bt) {
            $pdo->beginTransaction();
            try {
                $pdo->prepare("UPDATE dbo.ITService SET BillingType = :b, ModifiedAt = GETDATE(), ModifiedBy = :by WHERE ServiceID = :s")->execute([':b' => $bt, ':by' => $by, ':s' => $sid]);
                $pdo->prepare("INSERT INTO dbo.ITChangeLog (EntityType, EntityKey, FieldName, OldValue, NewValue, EffectiveFrom, ChangedBy) VALUES ('Service', :k, 'BillingType', :o, :n, CAST(GETDATE() AS date), :by)")
                    ->execute([':k' => (string)$sid, ':o' => (string)$old, ':n' => $bt, ':by' => $by]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        }
        respond(true);
    } catch (Throwable $e) {
        http_response_code(500); respond(false, 'database error -- run sql/113 if you have not');
    }
}

if ($action === 'updateRate' || $action === 'deleteRate') {
    // Edit or remove one stored rate line (not the ones worked out from invoices). Dates are saved exactly as entered.
    // Every change is written to dbo.ITChangeLog (EntityType 'Rate', key = RateID) with the old value.
    $rid = (int)($_POST['rateid'] ?? 0);
    if ($rid <= 0) { http_response_code(400); respond(false, 'unknown rate'); }
    try {
        $pdo = get_pdo_fuel();
        $g = $pdo->prepare("SELECT ServiceID, Rate, RateUnit, CONVERT(varchar(10), EffectiveFrom, 120) AS F, CONVERT(varchar(10), EffectiveTo, 120) AS T, Comment FROM dbo.ITServiceRate WHERE RateID = :r");
        $g->execute([':r' => $rid]);
        $old = $g->fetch(PDO::FETCH_ASSOC);
        if (!$old) { http_response_code(404); respond(false, 'unknown rate'); }
        $log = $pdo->prepare("INSERT INTO dbo.ITChangeLog (EntityType, EntityKey, FieldName, OldValue, NewValue, EffectiveFrom, ChangedBy) VALUES ('Rate', :k, :f, :o, :n, CAST(GETDATE() AS date), :by)");
        $fmt = function ($v) { $v = (string)$v; return $v; };
        if ($action === 'deleteRate') {
            $pdo->beginTransaction();
            try {
                $log->execute([':k' => (string)$rid, ':f' => 'Deleted', ':o' => 'service ' . $old['ServiceID'] . ': ' . rtrim(rtrim((string)$old['Rate'], '0'), '.') . ' ' . $old['RateUnit'] . ' from ' . ($old['F'] ?: 'start') . ' to ' . ($old['T'] ?: 'current'), ':n' => null, ':by' => $by]);
                $pdo->prepare("DELETE FROM dbo.ITServiceRate WHERE RateID = :r")->execute([':r' => $rid]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            respond(true);
        }
        $rateRaw = str_replace([',', '$', ' '], '', (string)($_POST['rate'] ?? ''));
    if ($rateRaw === '') $rateRaw = '0';   // a variable-cost service has no fixed rate: blank saves as $0.00
        if ($rateRaw === '' || !is_numeric($rateRaw) || (float)$rateRaw < 0 || (float)$rateRaw > 1000000) { http_response_code(400); respond(false, 'enter a valid rate'); }
        $from = trim((string)($_POST['from'] ?? '')); $to = trim((string)($_POST['to'] ?? ''));
        foreach ([$from, $to] as $d) if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { http_response_code(400); respond(false, 'dates must be valid'); }
        if ($from !== '' && $to !== '' && $to < $from) { http_response_code(400); respond(false, 'the end date is before the start date'); }
        $unit = mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 20); if ($unit === '') $unit = 'per invoice';
        $comment = mb_substr(trim((string)($_POST['comment'] ?? '')), 0, 200);
        $new = ['Rate' => (string)(float)$rateRaw, 'RateUnit' => $unit, 'EffectiveFrom' => $from, 'EffectiveTo' => $to, 'Comment' => $comment];
        $was = ['Rate' => (string)(float)$old['Rate'], 'RateUnit' => (string)$old['RateUnit'], 'EffectiveFrom' => (string)$old['F'], 'EffectiveTo' => (string)$old['T'], 'Comment' => (string)$old['Comment']];
        $pdo->beginTransaction();
        try {
            $n = 0;
            foreach ($new as $f => $nv) { if ($nv === $was[$f]) continue; $n++; $log->execute([':k' => (string)$rid, ':f' => $f, ':o' => $was[$f] === '' ? null : $was[$f], ':n' => $nv === '' ? null : $nv, ':by' => $by]); }
            if ($n) {
                $pdo->prepare("UPDATE dbo.ITServiceRate SET Rate = :r, RateUnit = :u, EffectiveFrom = " . ($from === '' ? 'NULL' : 'CAST(:f AS date)') . ", EffectiveTo = " . ($to === '' ? 'NULL' : 'CAST(:t AS date)') . ", Comment = :c WHERE RateID = :id")
                    ->execute(array_merge([':r' => $rateRaw, ':u' => $unit, ':c' => $comment === '' ? null : $comment, ':id' => $rid], $from === '' ? [] : [':f' => $from], $to === '' ? [] : [':t' => $to]));
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        respond(true, '', ['changed' => $n]);
    } catch (Throwable $e) {
        http_response_code(500); respond(false, 'database error -- run sql/113 if you have not');
    }
}

$code = trim((string)($_POST['account'] ?? ''));
if ($code === '' || strlen($code) > 20) { http_response_code(400); respond(false, 'a valid account is required'); }

function clean($v, int $max) { $v = trim((string)$v); return $v === '' ? null : mb_substr($v, 0, $max); }

try {
    $pdo = get_pdo_fuel();
    $hasFN = (int)$pdo->query("SELECT ISNULL(COL_LENGTH('dbo.ITVendor', 'FormerNames'), 0)")->fetchColumn() > 0;   // sql/167
    $st = $pdo->prepare("SELECT a.AccountCode, a.VendorID, a.Site, a.ServiceType, a.AccountNumber, a.ServiceAddress, a.Notes, a.Active, v.RemitAddress, v.VendorName, " . ($hasFN ? "v.FormerNames" : "CAST(NULL AS nvarchar(400))") . " AS FormerNames
                         FROM dbo.ITAccount a JOIN dbo.ITVendor v ON v.VendorID = a.VendorID WHERE a.AccountCode = :c");
    $st->execute([':c' => $code]);
    $cur = $st->fetch(PDO::FETCH_ASSOC);
    if (!$cur) { http_response_code(404); respond(false, 'unknown account'); }

    if ($action === 'history') {
        $h = $pdo->prepare("SELECT EntityType, FieldName, OldValue, NewValue, CONVERT(varchar(10), EffectiveFrom, 120) AS EffectiveFrom, CONVERT(varchar(16), ChangedAt, 120) AS ChangedAt, ChangedBy
                            FROM dbo.ITChangeLog WHERE (EntityType = 'Account' AND EntityKey = :c) OR (EntityType = 'Vendor' AND EntityKey = :v)
                            ORDER BY ChangedAt DESC, ChangeID DESC");
        $h->execute([':c' => $code, ':v' => (string)$cur['VendorID']]);
        respond(true, '', ['history' => $h->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($action === 'saveAccount') {
        $eff = (string)($_POST['effective'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eff)) $eff = date('Y-m-d');
        $new = [
            'Site'           => clean($_POST['site'] ?? '', 100),
            'ServiceType'    => clean($_POST['stype'] ?? '', 50),
            'AccountNumber'  => clean($_POST['acctnum'] ?? '', 50),
            'ServiceAddress' => clean($_POST['svcaddr'] ?? '', 300),
            'Notes'          => clean($_POST['notes'] ?? '', 500),
            'Active'         => (($_POST['active'] ?? '1') === '1') ? 1 : 0,
        ];
        $newRemit = clean($_POST['remit'] ?? '', 300);
        $log = $pdo->prepare("INSERT INTO dbo.ITChangeLog (EntityType, EntityKey, FieldName, OldValue, NewValue, EffectiveFrom, ChangedBy) VALUES (:t, :k, :f, :o, :n, :e, :by)");
        $pdo->beginTransaction();
        try {
            $changed = 0;
            foreach ($new as $f => $nv) {
                $ov = $cur[$f];
                if ($f === 'Active') { $ov = (int)$ov; } else { $ov = ($ov === null || trim((string)$ov) === '') ? null : trim((string)$ov); }
                if ($ov === $nv) continue;
                $changed++;
                $log->execute([':t' => 'Account', ':k' => $code, ':f' => $f, ':o' => $ov === null ? null : (string)$ov, ':n' => $nv === null ? null : (string)$nv, ':e' => $eff, ':by' => $by]);
            }
            if ($changed) {
                $up = $pdo->prepare("UPDATE dbo.ITAccount SET Site = :s, ServiceType = :t, AccountNumber = :n, ServiceAddress = :a, Notes = :no, Active = :ac, ModifiedAt = GETDATE(), ModifiedBy = :by WHERE AccountCode = :c");
                $up->execute([':s' => $new['Site'], ':t' => $new['ServiceType'], ':n' => $new['AccountNumber'], ':a' => $new['ServiceAddress'], ':no' => $new['Notes'], ':ac' => $new['Active'], ':by' => $by, ':c' => $code]);
            }
            $oldRemit = ($cur['RemitAddress'] === null || trim((string)$cur['RemitAddress']) === '') ? null : trim((string)$cur['RemitAddress']);
            if ($oldRemit !== $newRemit) {
                $changed++;
                $log->execute([':t' => 'Vendor', ':k' => (string)$cur['VendorID'], ':f' => 'RemitAddress', ':o' => $oldRemit, ':n' => $newRemit, ':e' => $eff, ':by' => $by]);
                $pdo->prepare("UPDATE dbo.ITVendor SET RemitAddress = :r, ModifiedAt = GETDATE(), ModifiedBy = :by WHERE VendorID = :v")
                    ->execute([':r' => $newRemit, ':by' => $by, ':v' => $cur['VendorID']]);
            }
            // vendor name and former names (shared by all of the vendor's accounts); a rename keeps the old name in the former names
            $newName = clean($_POST['vname'] ?? '', 100); $oldName = (string)$cur['VendorName'];
            $oldFormer = ($cur['FormerNames'] === null || trim((string)$cur['FormerNames']) === '') ? null : trim((string)$cur['FormerNames']);
            $newFormer = clean($_POST['former'] ?? '', 400); $typedFormer = $newFormer;   // what you typed; the automatic add of the old name on a rename is not logged separately
            if ($newName !== null && $newName !== $oldName) {
                if (!$hasFN) throw new RuntimeException('run sql/167 first');
                $dup = $pdo->prepare("SELECT COUNT(*) FROM dbo.ITVendor WHERE VendorName = :n AND VendorID <> :v"); $dup->execute([':n' => $newName, ':v' => $cur['VendorID']]);
                if ((int)$dup->fetchColumn() > 0) { $pdo->rollBack(); http_response_code(409); respond(false, 'another vendor is already called ' . $newName); }
                $have = array_map('trim', explode(';', (string)$newFormer)); $seen = false; foreach ($have as $hn) if (strcasecmp($hn, $oldName) === 0) $seen = true;
                if (!$seen) $newFormer = mb_substr(trim(($newFormer !== null ? $newFormer . '; ' : '') . $oldName), 0, 400);
                $log->execute([':t' => 'Vendor', ':k' => (string)$cur['VendorID'], ':f' => 'VendorName', ':o' => $oldName, ':n' => $newName, ':e' => $eff, ':by' => $by]);
                $pdo->prepare("UPDATE dbo.ITVendor SET VendorName = :n, ModifiedAt = GETDATE(), ModifiedBy = :by WHERE VendorID = :v")->execute([':n' => $newName, ':by' => $by, ':v' => $cur['VendorID']]);
                $changed++;
            }
            if ($hasFN && $newFormer !== $oldFormer) {
                if ($typedFormer !== $oldFormer) $log->execute([':t' => 'Vendor', ':k' => (string)$cur['VendorID'], ':f' => 'FormerNames', ':o' => $oldFormer, ':n' => $newFormer, ':e' => $eff, ':by' => $by]);
                $pdo->prepare("UPDATE dbo.ITVendor SET FormerNames = :f, ModifiedAt = GETDATE(), ModifiedBy = :by WHERE VendorID = :v")->execute([':f' => $newFormer, ':by' => $by, ':v' => $cur['VendorID']]);
                $changed++;
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        respond(true, '', ['changed' => $changed]);
    }
    http_response_code(400);
    respond(false, 'unknown action');
} catch (Throwable $e) {
    http_response_code(500);
    respond(false, 'database error -- run sql/113 and sql/167 if you have not');
}
