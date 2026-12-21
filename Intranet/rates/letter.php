<?php
/**
 * Customer Rates > Rate Letter (its own menu item): a printable letter for one account showing the current rates beside the new ones (with the change in $ and %), ready to send for the yearly rate increase.
 * Pick the customer, set the options on the left (the preview on the right updates), then Print / Save as PDF: that opens the clean letter on its own page and the print box. Reads with report_ro; nothing is written. Tables: dbo.RateCustomer, RateContact, RateSchedule, RateItem, RatePrice, RateTerm (sql/255).
 */
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
$pdo = get_pdo();
$cid = (int)($_GET['id'] ?? 0); $printMode = isset($_GET['print']) && $cid > 0; $list = [];
$c = null; $contacts = []; $sched = []; $terms = []; $err = '';
if ($cid === 0) { try { $list = $pdo->query("SELECT CustomerID, Name, TMWCode, RateType, CONVERT(varchar(10), ExpiryDate, 23) AS Exp, CONVERT(varchar(10), ExtendedTo, 23) AS Ext FROM dbo.RateCustomer WHERE IsActive = 1 ORDER BY Name")->fetchAll(); } catch (Throwable $e) { $err = 'The customers could not be read -- ' . safe_err($e); } }
try {
  if ($cid > 0) {
    $st = $pdo->prepare("SELECT CustomerID, Name, TMWCode, RateType FROM dbo.RateCustomer WHERE CustomerID = :c"); $st->execute([':c' => $cid]); $c = $st->fetch();
    if (!$c) $err = 'That account was not found.';
    else {
        $st = $pdo->prepare("SELECT ContactID, Name, Title, Email FROM " . rates_contact_src($pdo) . " k WHERE AccountID = :c ORDER BY IsPrimary DESC, SortOrder, ContactID"); $st->execute([':c' => $cid]); $contacts = $st->fetchAll();
        $st = $pdo->prepare("SELECT TermText FROM dbo.RateTerm WHERE CustomerID = :c ORDER BY SortOrder, TermID"); $st->execute([':c' => $cid]); $terms = $st->fetchAll(PDO::FETCH_COLUMN);
        $st = $pdo->prepare("SELECT ScheduleID, Kind, Title, RateUnit FROM dbo.RateSchedule WHERE CustomerID = :c ORDER BY SortOrder, ScheduleID"); $st->execute([':c' => $cid]);
        foreach ($st->fetchAll() as $s) { $s['items'] = []; $s['periods'] = []; $s['eff'] = []; $sched[(int)$s['ScheduleID']] = $s; }
        if ($sched) {
            $st = $pdo->prepare("SELECT t.ScheduleID, t.ItemID, t.Origin, t.Destination, t.MileFrom, t.MileTo, CONVERT(varchar(10), t.ExpiryDate, 23) AS Exp FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = :c ORDER BY t.ScheduleID, t.SortOrder, t.ItemID"); $st->execute([':c' => $cid]);
            foreach ($st->fetchAll() as $t) { $t['p'] = []; $sched[(int)$t['ScheduleID']]['items'][(int)$t['ItemID']] = $t; }
            $st = $pdo->prepare("SELECT t.ScheduleID, p.ItemID, p.Period, p.Rate, CONVERT(varchar(10), p.EffectiveDate, 23) AS Eff FROM dbo.RatePrice p JOIN dbo.RateItem t ON t.ItemID = p.ItemID JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = :c"); $st->execute([':c' => $cid]);
            foreach ($st->fetchAll() as $p) { $sid = (int)$p['ScheduleID']; $sched[$sid]['items'][(int)$p['ItemID']]['p'][$p['Period']] = $p['Rate']; $sched[$sid]['periods'][$p['Period']] = true; if ($p['Eff']) $sched[$sid]['eff'][$p['Period']] = $p['Eff']; }
            foreach ($sched as &$s) { $ps = array_map('strval', array_keys($s['periods'])); sort($ps, SORT_STRING); $s['periods'] = $ps; $s['cur'] = rates_current_period($ps, $s['eff']);
                // the new column: the one asked for, else the newest that starts after the current one
                $s['new'] = null; $cs = $s['cur'] !== null ? rates_period_start($s['cur'], $s['eff']) : null; $bn = null;
                foreach ($ps as $pp) { $x = rates_period_start($pp, $s['eff']); if ($x !== null && $cs !== null && $x > $cs && ($bn === null || $x >= $bn)) { $bn = $x; $s['new'] = $pp; } } } unset($s);
        }
    }
  }
} catch (Throwable $e) { $err = 'The rates could not be read -- ' . safe_err($e); }

$q = function (string $k, string $d = '') { return isset($_GET[$k]) ? trim((string)$_GET[$k]) : $d; };
$posted = isset($_GET['go']);
$fromSel = $q('from'); $toSel = $q('to');
$allP = []; foreach ($sched as $s) foreach ($s['periods'] as $p) $allP[$p] = true; $allP = array_map('strval', array_keys($allP)); sort($allP, SORT_STRING);
// resolve each table's two columns
foreach ($sched as &$s) { if ($fromSel !== '' && in_array($fromSel, $s['periods'], true)) $s['cur'] = $fromSel; if ($toSel !== '') $s['new'] = in_array($toSel, $s['periods'], true) ? $toSel : null; if ($s['new'] === $s['cur']) $s['new'] = null; } unset($s);
$firstNew = null; foreach ($sched as $s) if ($s['new'] !== null) { $firstNew = rates_period_start($s['new'], $s['eff']); break; }
$effDate = $q('eff', $firstNew ?: '');
$letterDate = $q('date', date('Y-m-d'));
$pick = $posted ? array_map('intval', (array)($_GET['t'] ?? [])) : array_keys($sched);
$ctSel = $posted ? (int)($_GET['contact'] ?? 0) : ($contacts ? (int)$contacts[0]['ContactID'] : 0);
$contact = null; foreach ($contacts as $k) if ((int)$k['ContactID'] === $ctSel) $contact = $k;
$showChg = $posted ? isset($_GET['chg']) : true; $showTerms = $posted ? isset($_GET['terms']) : true;
$longD = function (?string $d) { $t = $d ? strtotime($d) : 0; return $t ? date('F j, Y', $t) : ''; };
$effLong = $longD($effDate) ?: '[effective date]';
$name = $c['Name'] ?? '';
$intro = $q('intro', "Please be advised that, effective [effective date], the following rates will apply to the services Cooney Transport Ltd. provides to $name. Your current rates are shown for reference.");
$closing = $q('closing', "If you have any questions about these rates, please contact us. We value your business and look forward to continuing to serve you.");
$signer = $q('signer', $posted ? '' : rates_who()); $signTitle = $q('stitle'); $lh = rates_letterhead($pdo);
$pct = function ($a, $b) { return ($a !== null && $b !== null && (float)$a != 0.0) ? ((float)$b - (float)$a) / (float)$a * 100 : null; };
$chg = function ($a, $b) { if ($a === null || $b === null) return ''; $d = (float)$b - (float)$a; return ($d > 0 ? '+' : ($d < 0 ? '-' : '')) . rates_money(abs($d)); };
$chgP = function ($p) { return $p === null ? '' : (($p > 0 ? '+' : '') . number_format($p, 1) . '%'); };
$docTitle = 'Cooney Transport - Rate adjustment - ' . $name . ($effDate ? ' - ' . $effDate : '');

// ---- the letter itself (used for the preview and for the printed page)
$paperCss = '
.paper { background: #fff; max-width: 8.5in; margin: 0 auto; padding: .55in .65in; box-sizing: border-box; font: 12px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #1d2b3a; }
.paper .lh { border-bottom: 2px solid #2b5d8a; padding-bottom: 8px; margin-bottom: 18px; } .paper .lh b { display: block; font-size: 22px; color: #12233d; letter-spacing: .01em; } .paper .lh span { color: #5b6b7f; font-size: 11.5px; }
.paper .meta { display: flex; justify-content: space-between; gap: 20px; margin-bottom: 14px; } .paper .meta .to { white-space: pre-line; }
.paper .re { font-weight: 700; margin: 0 0 10px; } .paper p { margin: 0 0 10px; white-space: pre-line; }
.paper .tbs { display: flex; gap: 16px; align-items: flex-start; } .paper .tbs > .tb { flex: 1 1 0; min-width: 0; } .paper .tbs table.rt th, .paper .tbs table.rt td { font-size: 10.5px; padding: 3px 4px; } .paper .tbs h3 { margin-top: 12px; }
.paper h3 { font-size: 13px; margin: 16px 0 2px; page-break-after: avoid; } .paper .unit { color: #5b6b7f; font-size: 11px; margin: 0 0 4px; page-break-after: avoid; }
.paper table.rt { width: 100%; border-collapse: collapse; margin: 0 0 6px; } .paper table.rt thead { display: table-header-group; } .paper table.rt th { background: #eef3f9; color: #44506a; text-align: left; font-size: 11px; padding: 4px 6px; border-bottom: 1px solid #c9d1de; } .paper table.rt th.n { text-align: right; } .paper table.rt td { padding: 3px 6px; border-bottom: 1px solid #edf1f7; font-size: 11.5px; } .paper table.rt tr { page-break-inside: avoid; }
.paper .n { text-align: right; white-space: nowrap; } .paper .up { color: #b23a2e; } .paper .dn { color: #1f7a4d; }
.paper .terms { margin: 6px 0 0; padding-left: 18px; font-size: 11px; } .paper .terms li { margin: 0 0 3px; }
.paper .sig { margin-top: 26px; page-break-inside: avoid; } .paper .sig .line { margin-top: 34px; border-top: 1px solid #1d2b3a; width: 240px; padding-top: 3px; }';
ob_start(); ?>
<div class="paper">
    <div class="lh"><b>Cooney Transport Ltd.</b><?php if ($lh !== ''): ?><span><?= nl2br(h($lh)) ?></span><?php endif; ?></div>
    <div class="meta">
        <div class="to"><?= h(implode("\n", array_filter([$contact['Name'] ?? '', $contact['Title'] ?? '', $name], function ($x) { return $x !== ''; }))) ?></div>
        <div><?= h($longD($letterDate)) ?></div>
    </div>
    <p class="re">Re: Rate adjustment effective <?= h($effLong) ?></p>
    <p><?= h($contact && $contact['Name'] ? 'Dear ' . $contact['Name'] . ',' : 'To whom it may concern,') ?></p>
    <p><?= h(str_replace('[effective date]', $effLong, $intro)) ?></p>
<?php $blocks = []; foreach ($sched as $sid => $s): if (!in_array($sid, $pick, true)) continue; $isM = $s['Kind'] === 'MILEAGE'; $cur = $s['cur']; $new = $s['new']; $both = $new !== null && $showChg;
    $rows = []; $cutoff = $effDate !== '' ? $effDate : date('Y-m-d'); foreach ($s['items'] as $t) { if ($t['Exp'] && $t['Exp'] < $cutoff) continue; $a = $cur !== null ? ($t['p'][$cur] ?? null) : null; $b = $new !== null ? ($t['p'][$new] ?? null) : null; if ($a === null && $b === null) continue; $rows[] = [$t, $a, $b]; }
    if (!$rows) continue; ob_start(); ?>
    <div class="tb"><h3><?= h(preg_match('/^\s*(carrier|lane)\s+rates?\b/i', $s['Title']) ? 'Rate' : $s['Title']) ?></h3><?php if ($s['RateUnit']): ?><div class="unit"><?= h($s['RateUnit']) ?></div><?php endif; ?>
    <table class="rt"><thead><tr><?php if ($isM): ?><th class="n">From (mi)</th><th class="n">To (mi)</th><?php else: ?><th>Origin</th><th>Destination</th><?php endif; ?>
        <th class="n">Current<?= $cur !== null ? ' (' . h($cur) . ')' : '' ?></th><?php if ($new !== null): ?><th class="n">New<?= ' (' . h($new) . ')' ?></th><?php endif; ?><?php if ($both): ?><th class="n">Change</th><th class="n">%</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as [$t, $a, $b]): $pp = $pct($a, $b); $cls = $pp === null ? '' : ($pp > 0 ? 'up' : ($pp < 0 ? 'dn' : '')); ?>
        <tr><?php if ($isM): ?><td class="n"><?= h($t['MileFrom']) ?></td><td class="n"><?= h($t['MileTo']) ?></td><?php else: ?><td><?= h($t['Origin']) ?></td><td><?= h($t['Destination']) ?></td><?php endif; ?>
            <td class="n"><?= h(rates_money($a)) ?></td><?php if ($new !== null): ?><td class="n"><b><?= h(rates_money($b)) ?></b></td><?php endif; ?><?php if ($both): ?><td class="n <?= $cls ?>"><?= h($chg($a, $b)) ?></td><td class="n <?= $cls ?>"><?= h($chgP($pp)) ?></td><?php endif; ?></tr>
<?php endforeach; ?>
    </tbody></table></div>
<?php $blocks[] = ob_get_clean(); endforeach; ?>
<?php if (count($blocks) === 2): ?><div class="tbs"><?= implode('', $blocks) ?></div><?php else: echo implode('', $blocks); endif; ?>
<?php if ($showTerms && $terms): ?>
    <h3>Agreement terms<?= $effDate ? ' effective ' . h($effLong) : '' ?></h3><ol class="terms"><?php foreach ($terms as $tx): ?><li><?= h($tx) ?></li><?php endforeach; ?></ol>
<?php endif; ?>
    <p style="margin-top:14px"><?= h($closing) ?></p>
    <div class="sig">Sincerely,<div class="line"><?= h($signer) ?><?= $signTitle !== '' ? '<br>' . h($signTitle) : '' ?><br>Cooney Transport Ltd.</div></div>
</div>
<?php $paperHtml = ob_get_clean();

// ---- printed page: the letter alone, then the print box
if ($printMode && !$err && $c) { ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><title><?= h($docTitle) ?></title>
<style>
body { margin: 0; background: #eef1f6; } .pbar { background: #fff; border-bottom: 1px solid #e1e6ef; padding: 8px 16px; font: 12px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; display: flex; gap: 8px; align-items: center; }
.pbtn { font: inherit; font-weight: 600; padding: 4px 12px; border: 1px solid #cfd7e4; border-radius: 6px; background: #fff; color: #2b5d8a; cursor: pointer; } .pbtn.pri { background: #2b5d8a; color: #fff; border-color: #2b5d8a; }
.sheet { margin: 14px auto 30px; max-width: 8.5in; box-shadow: 0 1px 8px rgba(20,40,70,.18); }
<?= $paperCss ?>
@page { size: letter; margin: 0; }   /* no margin = the browser prints no date / title / address in the page edges; the spacers below give the .5in margins instead */
table.pg { width: 100%; border-collapse: collapse; } table.pg > thead > tr > td, table.pg > tfoot > tr > td { padding: 0; height: 0; } table.pg > tbody > tr > td { padding: 0; vertical-align: top; }
@media print { table.pg > thead > tr > td, table.pg > tfoot > tr > td { height: .5in; } table.pg > tbody > tr > td { padding: 0 .55in; } body { background: #fff; } .pbar { display: none; } .sheet { box-shadow: none; margin: 0; max-width: none; } .paper { padding: 0; max-width: none; } .paper table.rt th { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
</style></head><body>
<div class="pbar"><button type="button" class="pbtn pri" onclick="window.print()">Print / Save as PDF</button><button type="button" class="pbtn" onclick="window.close()">Close</button><span style="color:#5b6b7f">Choose &ldquo;Save as PDF&rdquo; as the printer to make a PDF file.</span></div>
<div class="sheet"><table class="pg"><thead><tr><td></td></tr></thead><tbody><tr><td><?= $paperHtml ?></td></tr></tbody><tfoot><tr><td></td></tr></tfoot></table></div>
<script>window.addEventListener("load", function () { setTimeout(function () { window.print(); }, 350); });</script>
</body></html>
<?php exit; }

// ---- the page, inside the Customer Rates menu
$pageTitle = 'Rate Letter';
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / Rate Letter';
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-letter');
$types = rates_types();
$d = function (?string $v) { $t = $v ? strtotime($v) : 0; return $t ? date('M j, Y', $t) : ''; };
ob_start(); ?>
<div class="dbx-ctl">
<?php if ($c): ?>
    <a class="fs-xb" href="<?= h(BASE_URL) ?>/rates/letter.php">Choose another customer</a>
    <a class="fs-xb" href="<?= h(BASE_URL) ?>/rates/customer.php?id=<?= (int)$cid ?>">&larr; <?= h($name) ?></a>
<?php endif; ?>
</div>
<?php $ctl = ob_get_clean();
fuel_shell_head('Rate Letter', $ctl, $c ? $name : '');
?>
<style>
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; } .fs-xb.pri { background: var(--accent, #2b5d8a); color: #fff; border-color: var(--accent, #2b5d8a); }
.fx-stack.fx-fit > .lt-two { flex: 1 1 0; min-height: 0; } .lt-two { display: flex; gap: 10px; align-items: stretch; min-width: 0; }
.fx-stack > .lt-two > .fx-card { padding: 8px 12px; min-width: 0; overflow: auto; } .lt-opt { flex: none; width: 440px; } .lt-pre { flex: 1 1 auto; background: #dfe5ee !important; }
@media (max-width: 1100px) { .lt-two { flex-direction: column; } .lt-opt { width: auto; } }
.lt-h { font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; margin: 0 0 6px; }
.lt-f { display: flex; flex-direction: column; gap: 6px; } .lt-f label { display: flex; flex-direction: column; gap: 1px; font-size: 9.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #5b6b7f; } .lt-f label.chk { flex-direction: row; align-items: center; gap: 5px; text-transform: none; letter-spacing: 0; font-size: 12px; font-weight: 400; color: #1d2b3a; }
.lt-f input[type=text], .lt-f input[type=date], .lt-f select, .lt-f textarea { font: inherit; font-size: 12.5px; color: #1d2b3a; padding: 3px 6px; border: 1px solid #cfd7e4; border-radius: 6px; background: #fff; box-sizing: border-box; width: 100%; text-transform: none; letter-spacing: 0; font-weight: 400; } .lt-f textarea { height: 70px; resize: vertical; } .lt-f textarea[name=intro] { height: 150px; } .lt-f textarea[name=closing] { height: 100px; }
.lt-f .two { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 8px; } .lt-f .sub { font-size: 9.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #5b6b7f; margin-top: 2px; }
.lt-bar { display: flex; gap: 6px; margin-top: 4px; position: sticky; bottom: 0; background: #fff; padding: 6px 0 2px; }
.lt-warn { color: #9a6a00; font-size: 11.5px; margin: 0; }
.lt-pre .paper { box-shadow: 0 1px 8px rgba(20,40,70,.2); }
.lt-sc { overflow: auto; } #ltTbl { width: 100%; } #ltTbl th, #ltTbl td { white-space: nowrap; padding: 3px 8px; font-size: 12px; } #ltTbl a { color: var(--accent, #2b5d8a); font-weight: 600; text-decoration: none; } .rt-dim { color: #7b8794; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div>
<?php elseif (!$c): ?>
<div class="fx-card" style="padding:8px 12px">
    <div class="lt-h">Choose a customer <span class="rt-dim" style="font-weight:400;font-size:11px"><?= count($list) ?> active</span></div>
    <input type="search" id="ltQ" placeholder="Search customer or TMW code&hellip;" style="height:26px;box-sizing:border-box;font:inherit;font-size:12px;padding:2px 8px;border:1px solid #c9d1de;border-radius:6px;width:260px;margin:0 0 6px">
    <div class="lt-sc"><table class="report-table" id="ltTbl"><thead><tr><th>Customer</th><th>Type</th><th>Expires</th><th></th></tr></thead><tbody>
<?php foreach ($list as $r): $end = ($r['Ext'] && (!$r['Exp'] || $r['Ext'] > $r['Exp'])) ? $r['Ext'] : $r['Exp']; ?>
        <tr data-q="<?= h(strtolower($r['Name'] . ' ' . $r['TMWCode'])) ?>"><td><a href="?id=<?= (int)$r['CustomerID'] ?>"><?= h($r['Name']) ?></a></td><td title="<?= h($types[$r['RateType']] ?? '') ?>"><?= h($r['RateType']) ?></td><td><?= $end ? h($d($end)) : '<span class="rt-dim">No end date</span>' ?></td><td><a class="fs-xb" href="?id=<?= (int)$r['CustomerID'] ?>">Create letter</a></td></tr>
<?php endforeach; ?>
    </tbody></table></div>
</div>
<script>(function () { var q = document.getElementById("ltQ"); q.addEventListener("input", function () { var t = q.value.trim().toLowerCase(); Array.prototype.forEach.call(document.querySelectorAll("#ltTbl tbody tr"), function (r) { r.hidden = t && r.dataset.q.indexOf(t) < 0; }); }); })();</script>
<?php else: ?>
<div class="lt-two">
<div class="fx-card lt-opt"><form method="get" action="" id="ltForm" class="lt-f"><input type="hidden" name="id" value="<?= (int)$cid ?>"><input type="hidden" name="go" value="1">
    <div class="lt-h">Letter options</div>
    <label>Addressed to<select name="contact"><option value="0">(no contact)</option><?php foreach ($contacts as $k): ?><option value="<?= (int)$k['ContactID'] ?>"<?= (int)$k['ContactID'] === $ctSel ? ' selected' : '' ?>><?= h(trim($k['Name'] . ($k['Title'] ? ', ' . $k['Title'] : ''))) ?></option><?php endforeach; ?></select></label>
    <div class="two"><label>Letter date<input type="date" name="date" value="<?= h($letterDate) ?>"></label><label>New rates effective<input type="date" name="eff" value="<?= h($effDate) ?>"></label></div>
    <div class="two"><label>Current rates column<select name="from"><option value="">Automatic</option><?php foreach ($allP as $p): ?><option value="<?= h($p) ?>"<?= $fromSel === $p ? ' selected' : '' ?>><?= h($p) ?></option><?php endforeach; ?></select></label>
        <label>New rates column<select name="to"><option value="">Automatic</option><?php foreach ($allP as $p): ?><option value="<?= h($p) ?>"<?= $toSel === $p ? ' selected' : '' ?>><?= h($p) ?></option><?php endforeach; ?></select></label></div>
<?php if ($sched): ?><div class="sub">Rate tables to include</div><?php foreach ($sched as $sid => $s): ?><label class="chk"><input type="checkbox" name="t[]" value="<?= (int)$sid ?>"<?= in_array($sid, $pick, true) ? ' checked' : '' ?>> <?= h($s['Title']) ?></label><?php endforeach; ?><?php endif; ?>
    <label class="chk"><input type="checkbox" name="chg" value="1"<?= $showChg ? ' checked' : '' ?>> Show the change ($ and %)</label>
    <label class="chk"><input type="checkbox" name="terms" value="1"<?= $showTerms ? ' checked' : '' ?>> Include the agreement terms</label>
    <label>Opening paragraph<textarea name="intro" rows="9"><?= h($intro) ?></textarea></label>
    <label>Closing paragraph<textarea name="closing" rows="6"><?= h($closing) ?></textarea></label>
    <div class="two"><label>Signed by<input type="text" name="signer" value="<?= h($signer) ?>"></label><label>Title<input type="text" name="stitle" value="<?= h($signTitle) ?>"></label></div>
    <div class="sub">Letterhead: <a href="<?= h(BASE_URL) ?>/rates/letterhead.php">edit the letterhead address</a></div>
<?php foreach ($sched as $sid => $s): if (in_array($sid, $pick, true) && $s['new'] === null && $showChg): ?><p class="lt-warn"><?= h($s['Title']) ?> has no newer rates column, so only its current rates show. Add a rate column (for example 2027) on the customer page.</p><?php endif; endforeach; ?>
    <div class="lt-bar"><button type="submit" class="fs-xb">Update</button><button type="submit" class="fs-xb pri" name="print" value="1" formtarget="_blank">Print / Save as PDF</button></div>
</form></div>
<div class="fx-card lt-pre"><style><?= $paperCss ?></style><?= $paperHtml ?></div>
</div>
<script>(function () { var f = document.getElementById("ltForm"); Array.prototype.forEach.call(f.querySelectorAll("select, textarea, input[type=checkbox]"), function (e) { e.addEventListener("change", function () { f.submit(); }); });
  /* dates: typing a date fires a change for every digit (year 0002, 0020 ...), so wait until the typing stops and the year is sensible */
  Array.prototype.forEach.call(f.querySelectorAll("input[type=date]"), function (e) { var tm = null; function go() { clearTimeout(tm); var v = e.value; if (v === "" || (/^\d{4}-\d{2}-\d{2}$/.test(v) && +v.slice(0, 4) >= 1990 && +v.slice(0, 4) <= 2100)) f.submit(); }
    e.addEventListener("change", function () { clearTimeout(tm); tm = setTimeout(go, 1500); }); e.addEventListener("blur", function () { if (tm) go(); }); e.addEventListener("keydown", function (ev) { if (ev.key === "Enter") { ev.preventDefault(); go(); } }); }); })();</script>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
