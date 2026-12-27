<?php
// Payroll > Driver Pay > one driver's pay for a period, laid out like a Broker Pay unit page: a strip with the period and driver arrows and the key figures, then
// Pay lines (workbook against Paymate), Journal deductions and the workbook's Daily rows. Section headings shrink / expand (remembered).
// ?s=<SettlementID> (a workbook driver) or ?j=<JournalID> (a journal employee not on a workbook). Read only (report_ro).
$pageTitle = 'Driver Pay Detail';
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-driver-pay');
$pdo = get_pdo();
$sid = (int)($_GET['s'] ?? 0); $jid = (int)($_GET['j'] ?? 0);
$err = ''; $wbUrl = ''; $pdfs = []; $chk = null; $set = null; $items = []; $days = []; $ded = []; $jr = null; $nav = ['prev' => null, 'next' => null]; $dnav = ['prev' => null, 'next' => null, 'pos' => 0, 'n' => 0];
$self = BASE_URL . '/payroll/driver-pay/detail.php';
function dp_key(array $r): string { return !empty($r['SettlementID']) ? 's=' . (int)$r['SettlementID'] : 'j=' . (int)$r['JournalID']; }
try {
    $st = $pdo->prepare("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS PayPeriodEnd, CONVERT(varchar(10), PayDate, 23) AS PayDate, Workbook, Division, DriverName, EmpCode, EmployeeName, Dept, TMWDriverID, PNetDriverID, WorkbookTotal, JournalTotal, Difference,
            WorkbookVacation, JournalVacation, AdditionsNote, PettyCash, TotalDeductions, NetPay, VacOwed, LinesDiffer, Status, SettlementID, JournalID FROM dbo.vDriverPayCheck WHERE " . ($sid ? 'SettlementID = :i' : 'JournalID = :i'));
    $st->execute([':i' => $sid ?: $jid]);
    $chk = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$chk) $err = 'That driver was not found.';
    else {
        $sid = (int)$chk['SettlementID']; $jid = (int)$chk['JournalID'];
        if ($sid) {
            $st = $pdo->prepare("SELECT * FROM dbo.DriverPaySettlement WHERE SettlementID = :i"); $st->execute([':i' => $sid]); $set = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            $st = $pdo->prepare("SELECT CONVERT(varchar(10), WorkDate, 23) AS WorkDate, Hours, TrainingHours, StatHours, CdnMiles, CdnLoadedMiles, CdnEmptyMiles, UsMiles, UsLoadedMiles, UsEmptyMiles, BTrainMiles, TankUnloads, BorderCrossings, TruckWash, WeekendUnder6, WeekendOver6, Note
                                 FROM dbo.DriverPayDay WHERE SettlementID = :i ORDER BY WorkDate"); $st->execute([':i' => $sid]); $days = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        if (!empty($set['SourceFile'])) try {   // is a copy of the workbook stored (imports/driver-pay/06)? Then its name opens it.
            $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.DriverPayFile WHERE FileName = :f"); $st->execute([':f' => $set['SourceFile']]);
            if ((int)$st->fetchColumn() > 0) $wbUrl = BASE_URL . '/payroll/driver-pay/workbook.php?s=' . $sid;
        } catch (Throwable $e7) {}
        if (!empty(current_user()['IsAdmin'])) try {   // the Paymate PDF for this pay period, by date so it is there even when Paymate did not pay the driver. Every department is in it: administrators only (workbook.php checks too)
            $st = $pdo->prepare("SELECT f.FileName, f.Sha256 FROM dbo.DriverPayFile f WHERE f.FileName LIKE '%.pdf' AND EXISTS (SELECT 1 FROM dbo.PayrollJournal j WHERE j.SourceFile = f.FileName AND j.PeriodEnd = CAST(:p AS date)) ORDER BY f.FileName");
            $st->execute([':p' => $chk['PayPeriodEnd']]); foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r8) $pdfs[strtolower(trim((string)$r8['Sha256']))] = $pdfs[strtolower(trim((string)$r8['Sha256']))] ?? $r8['FileName']; $pdfs = array_values($pdfs);   // the same PDF imported twice is listed once
        } catch (Throwable $e8) {}
        $st = $pdo->prepare("SELECT PayCode, WorkbookQty, WorkbookRate, WorkbookAmount, JournalQty, JournalRate, JournalAmount, AmountDiff, Status FROM dbo.vDriverPayItemCheck WHERE " . ($sid ? 'SettlementID = :i' : 'JournalID = :i') . " ORDER BY PayCode");
        $st->execute([':i' => $sid ?: $jid]); $items = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($jid) {
            $st = $pdo->prepare("SELECT TotalPayments, TotalDeductions, NetPay, VacAccrued, VacPaid, VacOwed, EIHours, PayGroup FROM dbo.PayrollJournal WHERE JournalID = :i"); $st->execute([':i' => $jid]); $jr = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            $st = $pdo->prepare("SELECT Code, Quantity, Unit, Rate, Amount FROM dbo.PayrollJournalLine WHERE JournalID = :i AND Side = 'Deduction' ORDER BY LineID"); $st->execute([':i' => $jid]); $ded = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        try {   // the same driver's previous / next pay period
            foreach (['prev' => ['<', 'DESC'], 'next' => ['>', 'ASC']] as $k => $d) {
                $st = $pdo->prepare("SELECT TOP (1) SettlementID, JournalID, CONVERT(varchar(10), PayPeriodEnd, 23) AS PE FROM dbo.vDriverPayCheck
                    WHERE PayPeriodEnd {$d[0]} CAST(:p AS date) AND ((:e1 <> '' AND EmpCode = :e2) OR (:n1 <> '' AND DriverName = :n2 AND Workbook = :w)) ORDER BY PayPeriodEnd {$d[1]}");
                $st->execute([':p' => $chk['PayPeriodEnd'], ':e1' => trim((string)$chk['EmpCode']), ':e2' => trim((string)$chk['EmpCode']), ':n1' => trim((string)$chk['DriverName']), ':n2' => trim((string)$chk['DriverName']), ':w' => (string)$chk['Workbook']]);
                $nav[$k] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
        } catch (Throwable $e7) {}
        try {   // the other drivers in the same pay period, in list order
            $st = $pdo->prepare("SELECT SettlementID, JournalID, DriverName, EmployeeName FROM dbo.vDriverPayCheck WHERE PayPeriodEnd = CAST(:p AS date) ORDER BY DriverName, EmployeeName");
            $st->execute([':p' => $chk['PayPeriodEnd']]); $sib = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($sib as $i => $x) if ((int)$x['SettlementID'] === $sid && (int)$x['JournalID'] === $jid) { $dnav = ['prev' => $sib[$i - 1] ?? null, 'next' => $sib[$i + 1] ?? null, 'pos' => $i + 1, 'n' => count($sib)]; break; }
        } catch (Throwable $e7) {}
    }
} catch (Throwable $e) { $err = safe_err($e); }
// "Total OK, lines differ" where the lines that do not pair up carry the same dollars on both sides: reconciled (same rule as the list page).
$stat = $chk ? trim((string)$chk['Status']) : '';
$vacIns = $stat === 'Vacation used for insurance';   // no workbook pay; Paymate paid vacation only to cover the group insurance: correct, nothing to match
require_once __DIR__ . '/../../includes/paycode-links.php';   // pay codes linked on Lists > Payroll > Codes (sql/280)
$lk = dp_code_links($pdo);
// Lines assigned by hand to the Paymate code that paid them (dbo.DriverPayLineAssign, imports/driver-pay/07b); null = the script has not been run. The view already counts them under that code.
$asg = null; $asgN = []; $raw = $items;
if ($chk && $sid && $jid) { try {
    $st = $pdo->prepare("SELECT FromCode, ToCode, ToSide, AssignedBy, CONVERT(varchar(16), AssignedAt, 120) AS At FROM dbo.DriverPayLineAssign WHERE PayPeriodEnd = CAST(:p AS date) AND Workbook = :w AND EmpCode = :e");
    $st->execute([':p' => d10($chk['PayPeriodEnd']), ':w' => $chk['Workbook'], ':e' => $chk['EmpCode']]); $asg = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) { $asg[dp_code_key($x['ToCode'])][] = $x; if ($x['ToSide'] === 'Deduction') $asgN[] = trim((string)$x['ToCode']); }
} catch (Throwable $e8) { $asg = null; } }
$items = dp_merge_items($items, $lk['same']);   // codes named differently on the workbook and Paymate that are the same pay: one line
$nonCash = function ($c) use ($lk): bool { return isset($lk['notpaid'][dp_code_key($c)]); };   // a taxable benefit Paymate adds to the earnings that is not paid out: not part of the pay lines total
// What a workbook-only line can be assigned to: Paymate earnings on this pay that do not agree yet, and minus deductions (Medical -$150.00 pays the driver)
$asgTo = [];
if ($asg !== null) {
    foreach ($raw as $it) if ($it['JournalAmount'] !== null && in_array($it['Status'], ['Only in journal', 'Amount differs'], true) && !$nonCash($it['PayCode']) && !in_array(trim((string)$it['PayCode']), $asgN, true)) { $gap = round((float)$it['JournalAmount'] - (float)$it['WorkbookAmount'], 2); if ($gap > 0) $asgTo[] = ['Earning', trim((string)$it['PayCode']), $gap, $it['WorkbookAmount'] !== null]; }
    $dm = []; foreach ($ded as $l) if ((float)$l['Amount'] < 0) { $dc = trim((string)$l['Code']); $dm[$dc] = ($dm[$dc] ?? 0) - (float)$l['Amount']; }
    foreach ($dm as $dc => $da) if (!in_array((string)$dc, $asgN, true)) $asgTo[] = ['Deduction', (string)$dc, round($da, 2), false];
}
$ncN = 0; $ldN = 0; foreach ($items as $it) { if ($it['Status'] === 'OK') continue; if ($nonCash($it['PayCode'])) $ncN++; else $ldN++; }
if ($chk && $stat === 'Total OK, lines differ') { $sw = 0.0; $sj = 0.0; foreach ($items as $it) { if ($it['Status'] === 'OK' || $nonCash($it['PayCode'])) continue; $sw += (float)$it['WorkbookAmount']; $sj += (float)$it['JournalAmount']; } if (abs($sw - $sj) < 0.02) $stat = 'OK, lines reconciled'; }
if ($stat === 'OK, lines reconciled') $asgTo = [];   // one workbook line paid as two codes already adds up; assigning it to one of them would not
// The workbook's Petty Cash column (receipts paid back, and the yearly safety allowance): which Paymate line paid them.
require_once __DIR__ . '/../../includes/pay-reimburse.php';
$reimb = $chk && (float)$chk['PettyCash'] > 0 ? dp_reimb_check((float)$chk['PettyCash'], (string)$chk['EmpCode'], d10($chk['PayPeriodEnd']), $jid > 0, dp_reimb_lines($pdo, trim((string)$chk['EmpCode']))) : null;
// When it was paid as it should be, the Deductions line says what it is (dp_reimb_what) and nothing shows at the top; the top note is for the rest.
$topNote = !$reimb || ($reimb['ok'] === true && $reimb['codes'] !== 'Payroll Ad') ? '' : ($reimb['codes'] === 'Payroll Ad'
    ? m($chk['PettyCash']) . ' is in the workbook\'s Petty Cash column; Paymate paid it as earnings (Payroll Ad).'
    : dp_reimb_label($reimb['codes']) . ' of ' . m($chk['PettyCash']) . ' on the workbook: ' . $reimb['text']);
$wbNote = $chk ? dp_note_extra(trim((string)$chk['AdditionsNote']), array_column($items, 'PayCode')) : '';
// This driver's pay against their union contract (null = contract tables not there; no entry = no contract held for their local)
require_once __DIR__ . '/../../includes/pay-contract.php';
$pc = null; $pcErr = '';
if ($chk && $sid) { try { $pcAll = pay_contract_checks($pdo, d10($chk['PayPeriodEnd']), d10($chk['PayPeriodEnd']), $sid); $pc = $pcAll[$sid] ?? null; } catch (Throwable $ep) { $pcErr = safe_err($ep); } }
// Sign-off (dbo.DriverPayReview, sql/227): counts only while both totals are what they were when it was ticked.
$rvKey = $chk ? ($sid ? 's' . $sid : 'j' . $jid) : ''; $rv = null; $rvOk = false; $rvErr = false;
if ($chk) { try { $st = $pdo->prepare("SELECT *, CONVERT(varchar(16), ReviewedAt, 120) AS At FROM dbo.DriverPayReview WHERE ReviewKey = :k"); $st->execute([':k' => $rvKey]); $rv = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($rv) $rvOk = abs((float)$rv['WorkbookTotal'] - (float)$chk['WorkbookTotal']) < 0.005 && abs((float)$rv['JournalTotal'] - (float)$chk['JournalTotal']) < 0.005; } catch (Throwable $er) { $rvErr = true; } }
require_once __DIR__ . '/../../includes/pay-explain.php';   // a pay that does not match needs a reason when it is marked reviewed (sql/289); it shows on Payroll > Pay Explanations
$rvNeed = $chk && dp_needs_reason((string)$chk['Status'], dp_line_gap($raw, $lk['notpaid'])); $rvNote = $rv ? trim((string)($rv['Note'] ?? '')) : '';
function m($v) { return $v === null || $v === '' ? '' : ((float)$v < 0 ? '-$' : '$') . number_format(abs((float)$v), 2); }
function q($v) { return $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 2), '0'), '.'); }
function d10($v) { return $v ? substr((string)$v, 0, 10) : ''; }
$name = $chk ? (trim((string)$chk['DriverName']) !== '' ? trim((string)$chk['DriverName']) : trim((string)$chk['EmployeeName'])) : '';
$pe = $chk ? d10($chk['PayPeriodEnd']) : '';
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / <a href="' . BASE_URL . '/payroll/driver-pay/' . ($pe ? '?p=' . h($pe) : '') . '">Driver Pay</a> / ' . h($name !== '' ? $name : 'Detail');
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';

payroll_shell_start('payroll-driver-pay');
$diff = $chk && $chk['Difference'] !== null ? (float)$chk['Difference'] : null; $bad = $diff !== null && abs($diff) >= 0.02 && !$vacIns;
$pcls = $chk ? (in_array($stat, ['OK', 'OK, lines reconciled', 'Vacation used for insurance'], true) ? 'pill-success' : ($chk['Status'] === 'Nothing to pay' ? 'pill-nodata' : (in_array($chk['Status'], ['Total OK, lines differ', 'No employee match'], true) ? 'pill-nodata' : 'pill-failed'))) : '';
ob_start(); ?>
<div class="dbx-ctl">
<?php if ($chk): ?>
    <span class="bp-nav" aria-label="Same driver, other pay period"><small title="Same driver, previous / next pay period">Period</small><?php foreach (['prev' => ['&lsaquo;', 'Previous pay period'], 'next' => ['&rsaquo;', 'Next pay period']] as $k => $lbl): $t = $nav[$k]; ?><?php if ($t): ?><a href="<?= h($self) ?>?<?= dp_key($t) ?>" title="<?= h($lbl[1]) ?>: <?= h(date('M j, Y', strtotime($t['PE']))) ?>"><?= $lbl[0] ?></a><?php else: ?><span title="<?= h($lbl[1]) ?>: none" aria-disabled="true"><?= $lbl[0] ?></span><?php endif; ?><?php endforeach; ?></span>
    <?php if ($dnav['n'] > 1): ?><span class="bp-nav" aria-label="Other drivers, same pay period"><small title="Other drivers paid in this pay period"><?= (int)$dnav['pos'] ?> of <?= (int)$dnav['n'] ?> drivers</small><?php foreach (['prev' => ['&lsaquo;', 'Previous driver'], 'next' => ['&rsaquo;', 'Next driver']] as $k => $lbl): $t = $dnav[$k]; ?><?php if ($t): ?><a href="<?= h($self) ?>?<?= dp_key($t) ?>" title="<?= h($lbl[1]) ?>: <?= h(trim((string)$t['DriverName']) !== '' ? $t['DriverName'] : $t['EmployeeName']) ?>"><?= $lbl[0] ?></a><?php else: ?><span title="<?= h($lbl[1]) ?>: none" aria-disabled="true"><?= $lbl[0] ?></span><?php endif; ?><?php endforeach; ?></span><?php endif; ?>
    <?php if ($chk['Status'] !== 'Nothing to pay'): ?>
    <span id="rvBox" class="rv-box" data-key="<?= h($rvKey) ?>" data-next="<?= $dnav['next'] ? h(dp_key($dnav['next'])) : '' ?>">
        <?php if ($rvErr): ?><span class="dim" title="Run sql/227_Create-DriverPayReview.sql">Review not set up yet</span>
        <?php else: ?>
        <span id="rvState" class="pill <?= $rvOk ? 'pill-success' : ($rv ? 'pill-nodata' : '') ?>" <?= $rv ? '' : 'hidden' ?>><span class="pill-dot" aria-hidden="true"></span><span id="rvTxt"><?= $rv ? ($rvOk ? 'Reviewed by ' : 'Changed since ') . h($rv['ReviewedBy']) . ', ' . h(date('M j, g:i A', strtotime($rv['At']))) : '' ?></span></span>
        <?php if ($rvNeed): ?><input type="text" id="rvWhy" class="rv-why" maxlength="200" value="<?= h($rvNote) ?>" placeholder="Reason it is correct" title="Why this pay is correct. It shows on Payroll > Pay Explanations." aria-label="Reason" <?= $rvOk && $rvNote !== '' ? 'hidden' : '' ?>><button type="button" class="fs-xb" id="rvAdd" <?= $rvOk && $rvNote === '' ? '' : 'hidden' ?>>Save reason</button><?php endif; ?>
        <button type="button" class="fs-xb" id="rvOn" <?= $rvOk ? 'hidden' : '' ?>><?= $rv ? 'Review again' : 'Mark reviewed' ?></button>
        <?php if ($dnav['next']): ?><button type="button" class="fs-xb" id="rvNext" <?= $rvOk ? 'hidden' : '' ?> title="Mark reviewed and go to the next driver">Mark reviewed &amp; next &rsaquo;</button><?php endif; ?>
        <button type="button" class="fs-xb" id="rvOff" <?= $rvOk ? '' : 'hidden' ?>>Undo</button>
        <?php endif; ?>
    </span><?php endif; ?>
<?php endif; ?>
    <a href="<?= h(BASE_URL . '/payroll/driver-pay/' . ($pe ? '?p=' . $pe : '')) ?>" style="font-size:12px">&larr; All drivers<?= $pe ? ' for ' . h(date('M j, Y', strtotime($pe))) : '' ?></a>
</div>
<?php $ctl = ob_get_clean();
payroll_shell_head('Driver Pay' . ($name !== '' ? ': ' . $name : ' Detail'), $ctl);
?>
<style>
.dim { color: var(--ink-soft); }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; font-size: 12px; }
.bp-table th { padding: 5px 8px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-table td.bad, .bp-table tr.bad td { color: var(--fail); font-weight: 600; }
.bp-table { width: 100%; }
.bp-table thead th { position: sticky; top: 0; z-index: 2; }
.bp-table thead tr.bp-total td { position: sticky; top: var(--dt-th, 27px); z-index: 2; background: #fff; box-shadow: inset 0 -2px 0 var(--ink); font-weight: 700; border: 0; }
.bp-table tr.bp-total td { font-weight: 700; border-top: 2px solid var(--ink); }
.bp-table .pill { padding: 1px 8px 1px 6px; font-size: 12px; }
.bp-nav { display: inline-flex; gap: 4px; align-items: center; }
.bp-nav small { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: #5b6b7f; margin-right: 2px; white-space: nowrap; }
.bp-nav a, .bp-nav span { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; box-sizing: border-box; font-size: 18px; line-height: 1; border: 1px solid #b8c4d4; background: #fff; color: #1d2b3a; text-decoration: none; border-radius: 5px; } .bp-nav span { opacity: .4; }
.dp-as { font: inherit; font-size: 11px; font-weight: 600; width: 96px; padding: 0 2px; height: 20px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); } .dp-un { line-height: 14px; }
.dbx-ctl .rv-why { font: inherit; font-size: 12px !important; width: 190px; height: 26px !important; box-sizing: border-box; padding: 2px 8px !important; border: 1px solid #c9d1de !important; border-radius: 6px !important; background: #fff !important; } .rv-why.need { border-color: #b3261e !important; box-shadow: 0 0 0 2px #fbe3e1; }
.rv-box { display: inline-flex; align-items: center; gap: 6px; } .rv-box [hidden] { display: none !important; }
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; } .fs-xb:hover { background: #eef4fc; }
#dtStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(110px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
#dtStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important;}
#dtStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #dtStats .stat .v{font-size:16px !important; font-family:inherit !important;} #dtStats .stat .v.flag{color:#b23a2e;}
.fx-stack > .fx-card.dt-info, .dt-two > .fx-card { flex: none !important; min-width: 0; padding: 8px 12px; box-sizing: border-box; }
.dt-info { display: flex; flex-wrap: wrap; gap: 6px 28px; align-items: flex-start; }
.dt-info > div { display: flex; flex-direction: column; min-width: 0; }
.dt-info b { font-size: 9.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #5b6b7f; white-space: nowrap; line-height: 1.3; }
.dt-info span { font-size: 13px; font-weight: 600; white-space: nowrap; line-height: 1.4; }
.dt-info .dt-who span { font-size: 17px; font-weight: 700; } .dt-info em { font-style: normal; font-size: 12px; font-weight: 600; color: #5b6b7f; }
.dt-note { font-size: 12px; color: #5b6b7f; margin: 6px 0 0; } .dt-info .dt-note b { font-size: 12px; font-weight: 700; text-transform: none; letter-spacing: 0; color: #1f2937; }
.dt-con td.wrap { white-space: normal; min-width: 160px; }
.pc-p { display: inline-block; font-size: 11px; font-weight: 600; padding: 1px 10px; border-radius: 10px; background: #e6e8ec; color: #5b6472; } .pc-ok { background: #dcefe3; color: #1f6b3a; } .pc-below { background: #fbe3e1; color: #a3231d; } .pc-above, .pc-check { background: #fdf0d5; color: #8a5a00; }
.dt-two { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 10px; align-items: stretch; }
.dt-one { grid-template-columns: minmax(0, 1fr); }
@media (max-width: 1100px) { .dt-two { grid-template-columns: minmax(0, 1fr); } }
.dt-two > .fx-card { display: flex; flex-direction: column; }
.dt-h { display: flex; align-items: center; justify-content: space-between; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--navy, #0e1a2e); min-height: 26px; margin: 0 0 4px; }
.dt-h > span { white-space: nowrap; flex: none; } .dt-h .dt-hn { flex: 1 1 0; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; } .dt-h button { flex: none; }   /* a tile's note sits beside its title, shortened when narrow (hover shows it all) */
.dt-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; margin-left: 6px; }
.dt-sc { overflow: auto; max-height: 340px; flex: 1 1 auto; min-height: 0; }
.dt-days .dt-sc { max-height: calc(100vh - 470px); min-height: 200px; }
.fx-stack.has-open > :not(.open):not(.has-open-in):not(#dtStats):not(.dbx-head) { display: none; }
.dt-two.has-open-in { grid-template-columns: minmax(0, 1fr); }
.dt-two.has-open-in > .fx-card:not(.open) { display: none; }
.fx-stack .fx-card.open { height: calc(100vh - 250px); display: flex; flex-direction: column; }
.fx-stack .fx-card.open .dt-sc { max-height: none; }
.fx-stack.fx-fit { padding-bottom: 13px; }   /* level with the bottom of the menu */
/* In a normal window the page ends where the menu does: the sections share the room that is left and scroll inside. A small window scrolls the whole page as before. */
.fx-stack.fx-fit > .dt-two { flex: 0 1 auto !important; min-height: 104px; } .fx-stack.fx-fit > .dt-two.dt-low { flex: 1 1 auto !important; }
.fx-stack.fx-fit > .dt-two { grid-template-rows: minmax(0, 1fr); } .fx-stack.fx-fit > .dt-two > .fx-card { min-height: 0; overflow: hidden; }
.fx-stack.fx-fit .dt-h, .fx-stack.fx-fit .dt-note { flex: none; } .fx-stack.fx-fit .dt-sc { max-height: none; min-height: 0; }
.fx-stack.fx-fit > .dt-two.has-open-in { flex: 1 1 0 !important; height: auto; } .fx-stack.fx-fit > .dt-two > .fx-card.open { height: auto; }
.fx-stack.fx-fit.has-open > :not(.open):not(.has-open-in):not(#dtStats):not(.dbx-head) { display: none; }
</style>
<?php if ($err !== ''): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div><?php endif; ?>
<?php if ($chk):
    $tw = $tj = 0.0; foreach ($items as $i) { if ($nonCash($i['PayCode'])) continue; $tw += (float)$i['WorkbookAmount']; $tj += (float)$i['JournalAmount']; }
    $statItems = [['Workbook total', m($chk['WorkbookTotal'])], ['Paymate total', m($chk['JournalTotal'])], ['Difference', m($chk['Difference']), $bad], ['Deductions', m($chk['TotalDeductions'])], ['Net pay', m($chk['NetPay'])], ['Vacation (wkbk / Paymate)', m($chk['WorkbookVacation']) . ' / ' . m($chk['JournalVacation'])], ['Vacation owed', m($chk['VacOwed'])]];
    echo '<div class="stat-bar" id="dtStats">'; foreach ($statItems as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></div>'; echo '</div>'; ?>
<div class="fx-card dt-info">
    <div class="dt-who"><b>Driver</b><span><?= h($name) ?> <em><?= h(trim($chk['EmpCode'] . ($chk['Dept'] ? ' · ' . $chk['Dept'] : ''))) ?></em></span></div>
    <div><b>Workbook</b><span style="font-weight:400"><?= h(trim($chk['Workbook'] . ' ' . ($chk['Division'] ? '(' . $chk['Division'] . ')' : ''))) ?><?= $set && !empty($set['SourceFile']) ? ' · ' . ($wbUrl !== '' ? '<a href="' . h($wbUrl) . '" download title="Open this workbook in Excel">' . h($set['SourceFile']) . '</a>' : h($set['SourceFile'])) : '' ?></span></div>
    <?php if ($pdfs): ?><div><b>Paymate PDF</b><span style="font-weight:400"><?php foreach ($pdfs as $i => $f): ?><?= $i ? ' · ' : '' ?><a href="<?= h(BASE_URL . '/payroll/driver-pay/workbook.php?j=' . rawurlencode($f)) ?>" target="_blank" rel="noopener" title="Open the Paymate journal for this pay period in a new tab: <?= h($f) ?>"><?= h(preg_replace('/^(\d{8}_\d{6}_)+/', '', $f)) ?></a><?php endforeach; ?></span></div><?php endif; ?>
    <div><b>Pay period / paid</b><span><?= h(date('M j', strtotime($pe . ' -13 days'))) ?> - <?= h(date('M j, Y', strtotime($pe))) ?> <span style="font-weight:400;color:#5b6b7f">/ <?= h(date('M j', strtotime($chk['PayDate'] ?: $pe))) ?></span></span></div>
    <div><b>TMW / PNet</b><span><?= h(trim($chk['TMWDriverID'] . ' / ' . $chk['PNetDriverID'], ' /')) ?></span></div>
    <div><b>Status</b><span><span class="pill <?= $pcls ?>"><span class="pill-dot" aria-hidden="true"></span><?= h($stat) ?></span><?php if ($chk['LinesDiffer'] && $stat === 'Total OK, lines differ'): ?> <span class="dim" style="font-weight:400"><?= $ldN ?> line<?= $ldN === 1 ? '' : 's' ?> differ</span><?php endif; ?></span></div>
    <?php if ($rvOk && $rvNote !== ''): ?><div id="rvSaid"><b>Reason</b><span style="font-weight:400;white-space:normal"><?= h($rvNote) ?></span></div><?php endif; ?>
    <?php if ($wbNote !== '' || $topNote !== ''): ?><div style="flex-basis:100%"><span class="dt-note" style="font-weight:400">
        <?php if ($wbNote !== ''): ?>Workbook note: <b><?= h($wbNote) ?></b><?= $topNote !== '' ? ' &middot; ' : '' ?><?php endif; ?><?php if ($topNote !== ''): ?><span style="font-size:12px;<?= $reimb['ok'] === false ? 'color:#b3261e;font-weight:700' : 'font-weight:400' ?>"><?= h($topNote) ?></span><?php endif; ?></span></div><?php endif; ?>
</div>

<div class="dt-two<?= $jr ? '' : ' dt-one' ?>">
<div class="fx-card"><?php $nt = 'Earnings and Vac Paid only. Deductions and taxes exist only in Paymate.' . ($ncN ? ' A code marked Not paid out (Lists > Payroll > Codes, Treat as) is shown but left out of the total.' : '') . ($asgN ? ' ' . implode(' and ', array_unique($asgN)) . ' is a deduction that pays the driver: a workbook line is assigned to it, so it is counted here on both sides.' : '') . ($vacIns ? ' There was no pay on the workbook: Paymate paid out vacation to cover the group insurance, so there is nothing to match.' : ''); ?><div class="dt-h"><span>Pay lines: workbook against Paymate</span><small class="dt-hn" title="<?= h($nt) ?>"><?= h($nt) ?></small><button type="button" class="fs-xb dt-xb">Expand</button></div>
<?php if (!$items): ?><p class="dim" style="margin:2px 0">None.</p><?php else: ?>
<div class="dt-sc"><table class="report-table bp-table js-sort"><thead><tr><th>Pay code</th><th class="num">Workbook qty</th><th class="num">Rate</th><th class="num">Amount</th><th class="num">Paymate qty</th><th class="num">Rate</th><th class="num">Amount</th><th class="num">Difference</th><th>Status</th></tr>
    <tr class="bp-total"><td>Total</td><td></td><td></td><td class="num"><?= h(m($tw)) ?></td><td></td><td></td><td class="num"><?= h(m($tj)) ?></td><td class="num"><?= h(m(round($tw - $tj, 2))) ?></td><td></td></tr></thead><tbody>
<?php foreach ($items as $i): $ik = trim((string)$i['PayCode']); $ia = $asg[dp_code_key($ik)] ?? []; $can = $i['Status'] === 'Only on workbook' && !$nonCash($ik) && empty($i['_from']) && !$ia ? $asgTo : [];
    if ($can) { $wa = round((float)$i['WorkbookAmount'], 2); usort($can, fn($a, $b) => abs($a[2] - $wa) <=> abs($b[2] - $wa)); } ?>
    <tr class="<?= ($i['Status'] === 'OK' || $vacIns || $nonCash($i['PayCode'])) ? '' : 'bad' ?>"><td><?= h($ik) ?><?php foreach ($ia as $x): ?> <span class="dim" style="font-weight:400" title="Assigned by <?= h($x['AssignedBy']) ?>, <?= h(date('M j, Y, g:i A', strtotime($x['At']))) ?>">&middot; was <?= h(trim($x['FromCode'])) ?></span> <button type="button" class="fs-xb dp-un" data-f="<?= h(trim($x['FromCode'])) ?>" title="Put this line back under <?= h(trim($x['FromCode'])) ?>">Undo</button><?php endforeach; ?></td><td class="num"><?= q($i['WorkbookQty']) ?></td><td class="num"><?= h(m($i['WorkbookRate'])) ?></td><td class="num"><?= h(m($i['WorkbookAmount'])) ?></td><td class="num"><?= q($i['JournalQty']) ?></td><td class="num"><?= h(m($i['JournalRate'])) ?></td><td class="num"><?= h(m($i['JournalAmount'])) ?></td><td class="num"><?= $nonCash($i['PayCode']) ? '' : h(m($i['AmountDiff'])) ?></td><td><?= $nonCash($i['PayCode']) ? '<span class="dim" title="Set on Lists > Payroll > Codes: Paymate adds this to the earnings but it is not paid out, so it is left out of the total">Not paid out</span>' : h($vacIns && $i['Status'] !== 'OK' ? $stat : $i['Status']) ?><?php if ($can): ?> <select class="dp-as" data-f="<?= h($ik) ?>" aria-label="Assign <?= h($ik) ?> to a Paymate code" title="Choose the Paymate code that paid this line"><option value="">Assign to&hellip;</option><?php foreach ($can as $x): ?><option value="<?= h($x[0] . '|' . $x[1]) ?>"><?= h($x[1] . ' ' . m($x[2]) . ($x[3] ? ' still to match' : '') . ($x[0] === 'Deduction' ? ', paid as a deduction' : '') . (abs($x[2] - $wa) < 0.005 ? ' (same amount)' : '')) ?></option><?php endforeach; ?></select><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>
<?php if ($jr): ?>
<div class="fx-card"><?php $nt = 'Vacation accrued ' . m($jr['VacAccrued']) . ', paid ' . m($jr['VacPaid']) . ', owed ' . m($jr['VacOwed']) . '. EI hours ' . q($jr['EIHours']) . '.'; ?><div class="dt-h"><span>Deductions (Paymate journal)</span><small class="dt-hn" title="<?= h($nt) ?>"><?= h($nt) ?></small><button type="button" class="fs-xb dt-xb">Expand</button></div>
<div class="dt-sc"><table class="report-table bp-table js-sort"><thead><tr><th>Code</th><th class="num">Rate</th><th class="num">Amount</th></tr>
    <tr class="bp-total"><td>Total deductions</td><td></td><td class="num"><?= h(m($jr['TotalDeductions'])) ?></td></tr></thead><tbody>
<?php foreach ($ded as $l): ?>
    <tr><td style="white-space:normal"><?= h(trim($l['Code'])) ?><?php if ((float)$l['Amount'] < 0 && ($w = dp_reimb_what((string)$l['Code'])) !== ''): ?> <span class="dim">&middot; <?= h($w) ?>, added to net pay</span><?php endif; ?></td><td class="num"><?= h(m($l['Rate'])) ?></td><td class="num"><?= h(m($l['Amount'])) ?></td></tr>
<?php endforeach; ?>
    <tr class="keep"><td>Total payments</td><td></td><td class="num"><?= h(m($jr['TotalPayments'])) ?></td></tr>
    <tr class="bp-total keep"><td>Net pay</td><td></td><td class="num"><?= h(m($jr['NetPay'])) ?></td></tr>
</tbody></table></div>
</div>
<?php endif; ?>
</div>

<?php // Contract check and Daily rows side by side (one alone takes the full width). Daily shows only the columns that hold something in this period.
$hasCon = $pcErr !== '' || $pc; $dCols = [];
foreach (['Hours' => 'Hours', 'TrainingHours' => 'Training', 'StatHours' => 'Stat', 'CdnMiles' => 'CDN mi', 'CdnLoadedMiles' => 'CDN loaded', 'CdnEmptyMiles' => 'CDN empty', 'UsMiles' => 'US mi', 'UsLoadedMiles' => 'US loaded', 'UsEmptyMiles' => 'US empty', 'BTrainMiles' => 'B-train mi', 'TankUnloads' => 'Unloads', 'BorderCrossings' => 'Border', 'TruckWash' => 'Wash', 'WeekendUnder6' => 'Wkend <6', 'WeekendOver6' => 'Wkend >6'] as $c => $t)
    foreach ($days as $d) if ((float)$d[$c] != 0.0) { $dCols[$c] = $t; break; }
$dNote = (bool)array_filter($days, fn($d) => trim((string)$d['Note']) !== '');
if ($hasCon || $days): ?><div class="dt-two dt-low<?= $hasCon && $days ? '' : ' dt-one' ?>">
<?php endif; ?>
<?php if ($pcErr !== ''): ?><div class="fx-card dt-con"><div class="dt-h"><span>Contract check</span></div><p class="dt-note">Couldn't check this pay against the contract. <?= h($pcErr) ?></p></div>
<?php elseif ($pc): $cu = BASE_URL . '/payroll/contracts/?c=' . $pc['cid']; ?>
<div class="fx-card dt-con"><div class="dt-h"><span>Contract check: Local <?= h($pc['local']) ?> <small><?= h($pc['term']) ?> contract &middot; <?= $pc['assumed'] ? 'no local on the workbook, checked as a West driver &middot; ' : '' ?><?= $pc['journal'] ? '' : 'not in Paymate yet, so the workbook is checked &middot; ' ?><a href="<?= h($cu) ?>">Open the contract</a></small></span><?php if ($pc['lines']): ?><small class="dt-hn" title="Not checked, because the pay data doesn't show it: layovers, meals, drops and hooks, inspections and bereavement.">Not checked, because the pay data doesn't show it: layovers, meals, drops and hooks, inspections and bereavement.</small><button type="button" class="fs-xb dt-xb">Expand</button><?php endif; ?></div>
<?php if ($pc['early']): ?><p class="dt-note"><?= $pc['from'] !== '' ? 'The contract\'s rates start ' . h(date('D, M j, Y', strtotime($pc['from']))) . ', after this pay period, so it is not checked.' : 'The contract has no driver rates yet.' ?></p>
<?php else: ?><div class="dt-sc"><table class="report-table bp-table js-sort"><thead><tr><th>Rule</th><th data-t="text">Clause</th><th>Contract</th><th>Paid</th><th>Result</th><th>Note</th></tr></thead><tbody>
<?php foreach ($pc['lines'] as $l): ?>
    <tr><td><?= h($l[0]) ?></td><td><a href="<?= h($cu . '&q=' . urlencode(preg_match('/^(?:[0-9.]+|[A-Z]-[0-9]+)/', $l[1], $pcM) ? $pcM[0] : '')) ?>"><?= h(preg_replace('/^([0-9.]+) [A-Z].*$/', '$1', $l[1])) ?></a></td><td><?= h($l[2]) ?></td><td class="wrap"><?= h($l[3]) ?></td><td data-s="<?= array_search($l[4], ['below', 'check', 'above', 'info', 'ok'], true) ?>"><span class="pc-p pc-<?= h($l[4]) ?>"><?= h(PC_LABEL[$l[4]]) ?></span></td><td class="wrap"><?= h($l[5]) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>
<?php endif; ?>
<?php if ($days): ?>
<div class="fx-card dt-days"><div class="dt-h"><span>Daily rows from the workbook <small><?= count($days) ?> days</small></span><?php if ($wbUrl !== ''): ?><a href="<?= h($wbUrl) ?>" download style="font-weight:400">Open workbook</a><?php endif; ?><button type="button" class="fs-xb dt-xb">Expand</button></div>
<div class="dt-sc"><table class="report-table bp-table js-sort"><thead><tr><th>Date</th><?php foreach ($dCols as $t): ?><th class="num"><?= h($t) ?></th><?php endforeach; ?><?php if ($dNote): ?><th>Note</th><?php endif; ?></tr>
    <?php if ($dCols): ?><tr class="bp-total"><td>Total</td><?php foreach ($dCols as $c => $t): ?><td class="num"><?= q(array_sum(array_map('floatval', array_column($days, $c)))) ?></td><?php endforeach; ?><?php if ($dNote): ?><td></td><?php endif; ?></tr><?php endif; ?></thead><tbody>
<?php foreach ($days as $d): ?>
    <tr><td data-s="<?= h(str_replace('-', '', d10($d['WorkDate']))) ?>"><?= h(date('D, M j', strtotime(d10($d['WorkDate'])))) ?></td><?php foreach ($dCols as $c => $t): ?><td class="num"><?= q($d[$c]) ?></td><?php endforeach; ?><?php if ($dNote): ?><td><?= h($d['Note']) ?></td><?php endif; ?></tr>
<?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php if ($hasCon || $days): ?></div><?php endif; ?>

<script>
(function () {   // Expand pills: the tile fills the page; Collapse brings the others back
  Array.prototype.forEach.call(document.querySelectorAll(".dt-xb"), function (b) { b.addEventListener("click", function () {
    var c = b.closest(".fx-card"), on = c.classList.toggle("open"); b.textContent = on ? "Collapse" : "Expand";
    var two = c.closest(".dt-two"); if (two) two.classList.toggle("has-open-in", on);
    var st = c.closest(".fx-stack"); if (st) st.classList.toggle("has-open", on);
  }); });
  Array.prototype.forEach.call(document.querySelectorAll(".dt-sc table"), function (t) { var th = t.querySelector("thead th"); if (th) t.style.setProperty("--dt-th", th.offsetHeight + "px"); });
})();
</script>
<script>
(function () {   // Assign a workbook-only line to the Paymate code that paid it, or undo it; the page reloads with the checks worked out again
  "use strict";
  function send(el, body) {
    var x = new XMLHttpRequest(); el.disabled = true; x.open("POST", "assign-save.php"); x.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
    function fail(m) { alert(m || "Could not save."); el.disabled = false; if (el.tagName === "SELECT") el.value = ""; }
    x.onload = function () { var j = null; try { j = JSON.parse(x.responseText); } catch (e) { } if (j && j.success) location.reload(); else fail(j && j.error); };
    x.onerror = function () { fail(); };
    x.send("s=<?= (int)$sid ?>&from=" + encodeURIComponent(el.getAttribute("data-f")) + body);
  }
  Array.prototype.forEach.call(document.querySelectorAll(".dp-as"), function (s) { s.addEventListener("change", function () { var i = s.value.indexOf("|"); if (i > 0) send(s, "&side=" + s.value.slice(0, i) + "&to=" + encodeURIComponent(s.value.slice(i + 1))); }); });
  Array.prototype.forEach.call(document.querySelectorAll(".dp-un"), function (b) { b.addEventListener("click", function () { send(b, "&undo=1"); }); });
})();
</script>
<script>
(function () {   // Reviewed: sign off / clear this driver's pay (the server reads the totals itself)
  "use strict";
  var box = document.getElementById("rvBox"); if (!box) return;
  var on = document.getElementById("rvOn"), nx = document.getElementById("rvNext"), off = document.getElementById("rvOff"), st = document.getElementById("rvState"), tx = document.getElementById("rvTxt");
  if (!on || !off) return;
  var why = document.getElementById("rvWhy"), add = document.getElementById("rvAdd");
  function send(checked, then) {
    var t = why ? why.value.trim() : ""; if (checked && why && !t) { why.hidden = false; why.classList.add("need"); why.placeholder = "Type the reason first"; why.focus(); return; }
    var x = new XMLHttpRequest(); x.open("POST", "review-save.php"); x.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
    x.onload = function () {
      var j = null; try { j = JSON.parse(x.responseText); } catch (e) { }
      if (!j || !j.success) { alert((j && j.error) || "Could not save."); return; }
      if (then) { then(); return; } if (why) { location.reload(); return; }
      if (checked) { tx.textContent = "Reviewed by " + j.rev.by + ", " + j.rev.at; st.className = "pill pill-success"; st.hidden = false; on.hidden = true; if (nx) nx.hidden = true; off.hidden = false; }
      else { st.hidden = true; on.hidden = false; on.textContent = "Mark reviewed"; if (nx) nx.hidden = false; off.hidden = true; }
    };
    x.onerror = function () { alert("Could not save."); };
    x.send("key=" + encodeURIComponent(box.dataset.key) + "&checked=" + (checked ? 1 : 0) + "&note=" + encodeURIComponent(t));
  }
  if (why) { why.addEventListener("input", function () { why.classList.remove("need"); }); why.addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); send(true); } }); }
  if (add) add.addEventListener("click", function () { send(true); });
  on.addEventListener("click", function () { send(true); });
  off.addEventListener("click", function () { send(false); });
  if (nx) nx.addEventListener("click", function () { send(true, function () { location.href = "detail.php?" + box.dataset.next; }); });
})();
</script>
<?php endif; ?>
<?php payroll_shell_end(); ?>
<script src="<?= BASE_URL ?>/assets/table-sort.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/table-sort.js') ?>"></script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
