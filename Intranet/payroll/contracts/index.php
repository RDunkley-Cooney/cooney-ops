<?php
/**
 * Payroll > Union Contracts: a local's contract split into its articles and clauses, the rates it sets, and the PDF copies.
 * ?c=<ContractID>, ?t=text | driver | broker | docs | all (every contract we hold, current and previous). Read only (report_ro): dbo.UnionContract, UnionContractClause, UnionContractRate, UnionContractDocument (sql/285, 286).
 * &d=1 on the agreement highlights what changed between this contract and the next one (or, on the newest, the one before it): compare.php.
 * PDFs are opened through doc.php and stored through doc-save.php.
 */
$pageTitle = 'Union Contracts';
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-contracts');
require __DIR__ . '/lib.php';
$err = ''; $cons = []; $con = null; $clauses = []; $rates = ['Driver' => [], 'Broker' => []]; $docs = []; $sum = []; $nDoc = []; $newer = null; $ext = []; $other = null; $dif = null; $base = 'new';
$tabs = ['text' => 'Agreement', 'driver' => 'Company driver rates', 'broker' => 'Broker rates', 'docs' => 'Documents', 'all' => 'All contracts'];
$tab = isset($tabs[$_GET['t'] ?? '']) ? $_GET['t'] : 'text';
try {
    $pdo = get_pdo();
    $cons = $pdo->query("SELECT ContractID, LocalNo, UnionName, Terminal, Status, StartsConfirmed, Notes, CONVERT(varchar(10), RatifiedDate, 23) AS Rat, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, CONVERT(varchar(10), ExpiryDate, 23) AS Ex
        FROM dbo.UnionContract ORDER BY LocalNo, EffectiveDate DESC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cons as $x) if ((int)$x['ContractID'] === (int)($_GET['c'] ?? 0)) $con = $x;
    if (!$con && $cons) $con = $cons[0];
    if ($con) {
        $cid = (int)$con['ContractID'];
        // A contract's rates carry on past its end date until the next contract's rates start (Rob, 2026-12-25): the last day they apply
        $st = []; foreach ($pdo->query("SELECT ContractID, CONVERT(varchar(10), MIN(EffectiveDate), 23) AS D FROM dbo.UnionContractRate WHERE Part = 'Driver' AND RateCode = 'HOUR' GROUP BY ContractID")->fetchAll(PDO::FETCH_ASSOC) as $r) $st[(int)$r['ContractID']] = $r['D'];
        $nx = []; foreach ($cons as $x) { $d = $st[$nx[$x['LocalNo']] ?? 0] ?? ''; if ($d !== '' && $x['Ex'] && ($d = date('Y-m-d', strtotime("$d -1 day"))) > $x['Ex']) $ext[(int)$x['ContractID']] = $d; $nx[$x['LocalNo']] = (int)$x['ContractID']; }
        foreach ($cons as $x) if ($x['LocalNo'] === $con['LocalNo'] && $x['Eff'] > $con['Eff']) { $newer = $x; break; }   // newest first: the local's current contract
        if ($tab === 'text') {
            $clauses = uc_clauses($pdo, $cid);
            // the contract to compare with: the next one, or for the newest contract the one before it
            $mine = array_values(array_filter($cons, function ($x) use ($con) { return $x['LocalNo'] === $con['LocalNo']; })); $at = array_search($con, $mine, true);
            $other = $mine[$at - 1] ?? ($mine[$at + 1] ?? null);
            if ($other && ($_GET['d'] ?? '') === '1') {
                require __DIR__ . '/compare.php'; $base = isset($mine[$at - 1]) ? 'old' : 'new'; $oc = uc_clauses($pdo, (int)$other['ContractID']);
                $dif = $base === 'old' ? ucd_compare($clauses, $oc, 'old') : ucd_compare($oc, $clauses, 'new');
            }
        } elseif ($tab === 'all') {
            foreach ($pdo->query("SELECT ContractID, RateCode, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, Amount FROM dbo.UnionContractRate WHERE Part = 'Driver' AND RateCode IN ('HOUR', 'MILE') ORDER BY EffectiveDate")->fetchAll(PDO::FETCH_ASSOC) as $r) $sum[(int)$r['ContractID']][trim($r['RateCode'])][] = $r;
            foreach ($pdo->query("SELECT ContractID, COUNT(*) AS N FROM dbo.UnionContractDocument WHERE IsComplete = 1 AND IsCurrent = 1 GROUP BY ContractID")->fetchAll(PDO::FETCH_ASSOC) as $r) $nDoc[(int)$r['ContractID']] = (int)$r['N'];
        } elseif ($tab === 'docs') {
            $docs = $pdo->query("SELECT DocID, Title, FileName, SizeBytes, IsCurrent, UploadedBy, CONVERT(varchar(10), UploadedAt, 23) AS At FROM dbo.UnionContractDocument WHERE ContractID = $cid AND IsComplete = 1 ORDER BY IsCurrent DESC, DocID DESC")->fetchAll(PDO::FETCH_ASSOC);
        } else {
            foreach ($pdo->query("SELECT Part, RateCode, Title, Period, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, Amount, Unit, MilesFrom, ClauseNo, Note FROM dbo.UnionContractRate WHERE ContractID = $cid ORDER BY SortOrder")->fetchAll(PDO::FETCH_ASSOC) as $r) $rates[$r['Part']][] = $r;
        }
    }
} catch (Throwable $e) { $err = safe_err($e); }
$msg = ''; if (!empty($_SESSION['uc_err'])) { $msg = (string)$_SESSION['uc_err']; unset($_SESSION['uc_err']); }
$ok = ['upload' => 'Document stored.', 'retire' => 'Document retired. The copy is kept.'][$_GET['done'] ?? ''] ?? '';
$self = BASE_URL . '/payroll/contracts/';
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / Union Contracts';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';
payroll_shell_start('payroll-contracts');
$ctl = '';
if (count($cons) > 1) {
    $ctl = '<div class="dbx-ctl"><select id="ucC" style="width:auto;min-width:210px" class="month-select" title="Contract">';
    foreach ($cons as $x) $ctl .= '<option value="' . (int)$x['ContractID'] . '"' . ($x === $con ? ' selected' : '') . '>Local ' . h($x['LocalNo']) . ' (' . h(substr((string)$x['Eff'], 0, 4) . ' to ' . substr((string)$x['Ex'], 0, 4)) . ')</option>';
    $ctl .= '</select></div>';
}
payroll_shell_head('Union Contracts', $ctl);
// the start date of a rate; a date the contract leaves open is marked until payroll confirms it
$start = function (?string $d) use ($con) { if (!$d) return 'Start date not set'; $s = 'From ' . uc_date($d); return $con && !(int)$con['StartsConfirmed'] && (!$con['Rat'] || $d === $con['Rat']) ? $s . ' (assumed)' : $s; };
// One table for rates that change by period: a row per rate, a column per period
$periodTable = function (array $list, string $first) use ($start) {
    $cols = []; $rows = [];
    foreach ($list as $r) { $cols[$r['Period']] = $r['Eff']; $k = $r['RateCode'] . '|' . $r['Title']; if (!isset($rows[$k])) $rows[$k] = ['t' => $r['Title'], 'cl' => $r['ClauseNo'], 'note' => '', 'v' => []]; $rows[$k]['v'][$r['Period']] = uc_amount($r['Amount'], $r['MilesFrom'] !== null ? 'each' : $r['Unit']); if ($r['Note']) $rows[$k]['note'] = $r['Note']; }
    $band = $list[0]['MilesFrom'] !== null;
    echo '<table class="report-table uc-t js-sort"><thead><tr><th>' . h($first) . '</th>';
    foreach ($cols as $p => $d) echo '<th class="n">' . h($p) . '<small>' . h($p === 'Previous' ? 'Before this contract' : $start($d)) . '</small></th>';
    echo ($band ? '' : '<th data-t="text">Clause</th>') . '<th>Note</th></tr></thead><tbody>';
    foreach ($rows as $r) { echo '<tr><td>' . h($r['t']) . '</td>'; foreach ($cols as $p => $d) echo '<td class="n">' . h($r['v'][$p] ?? '') . '</td>'; echo ($band ? '' : '<td>' . h($r['cl']) . '</td>') . '<td class="dim">' . h($r['note']) . '</td></tr>'; }
    echo '</tbody></table>';
};
?>
<style>
  .uc-strip{flex:none !important; display:flex; flex-wrap:wrap; gap:4px 26px; align-items:baseline; padding:8px 16px !important; font-size:13px;} .uc-strip b{font-size:15px; color:var(--navy);} .uc-strip span{white-space:nowrap;} .uc-strip .dim,.uc-t .dim,.uc-m{color:var(--ink-soft);}
  .uc-pill{display:inline-block; font-size:11px; font-weight:600; padding:1px 10px; border-radius:10px; background:#fdf0d5; color:#8a5a00;} .uc-pill.ok{background:#dcefe3; color:#1f6b3a;}
  .uc-tabs{flex:none; display:flex; flex-wrap:wrap; gap:6px; align-items:center;} .uc-tabs a{padding:4px 14px; border:1px solid var(--line); border-radius:6px; background:var(--panel,#fff); color:var(--accent); font-size:13px; font-weight:600; text-decoration:none;} .uc-tabs a.on{background:var(--accent); border-color:var(--accent); color:#fff;}
  .uc-tabs .sp{flex:1;} .uc-tabs input[type=text]{width:220px; height:28px; box-sizing:border-box; padding:2px 8px; border:1px solid #c9d1de; border-radius:6px; font:inherit; font-size:13px; background:#fff; color:#1b2430;} .uc-tabs label{font-size:13px; display:inline-flex; gap:5px; align-items:center;}
  .uc-two{display:grid; grid-template-columns:290px minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0;} .uc-two > .fx-card{overflow:auto; min-height:0;}
  .uc-list{padding:4px 6px 12px !important;} .uc-list h4{margin:12px 8px 3px; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--ink-soft);} .uc-list a{display:flex; gap:8px; padding:3px 8px; border-radius:6px; font-size:13px; line-height:1.35; color:inherit; text-decoration:none;} .uc-list a i{font-style:normal; min-width:20px; color:var(--ink-soft); font-variant-numeric:tabular-nums;} .uc-list a:hover{background:#f1f5fb;} .uc-list a.on{background:#e4eefb; font-weight:700;}
  .uc-art{max-width:860px; margin:0 0 26px;} .uc-art h3{margin:4px 0 8px; font-size:16px; color:var(--navy);} .uc-cl{display:grid; grid-template-columns:120px minmax(0,1fr); gap:10px; padding:8px 0; border-top:1px solid var(--line); font-size:14px; line-height:1.5;} .uc-cl .no{font-weight:700;} .uc-cl .no small{display:block; font-weight:400; color:var(--ink-soft); font-size:11.5px;} .uc-cl p{margin:0 0 7px;} .uc-cl p:last-child{margin:0;} .uc-cl p.in{padding-left:18px;}
  .uc-tabs a.uc-dif{border-color:var(--amber); color:var(--navy);} .uc-tabs a.uc-dif.on{background:var(--amber); border-color:var(--amber); color:var(--navy);}
  .uc-key{flex:0 0 auto !important; min-height:0; overflow:visible; font-size:13px; display:flex; flex-wrap:wrap; gap:4px 18px; padding:8px 16px;} .uc-cl ins,.uc-key ins{background:#d9f2e1; color:#14532d; text-decoration:none; border-radius:2px; padding:0 1px;} .uc-cl del,.uc-key del{background:#fbe3e0; color:#8f2a1f; text-decoration:line-through; border-radius:2px; padding:0 1px;}
  .uc-st{display:inline-block; font-size:10.5px; font-weight:700; padding:0 7px; border-radius:8px; background:#fdf0d5; color:#8a5a00;} .uc-st.added{background:#d9f2e1; color:#14532d;} .uc-st.removed{background:#fbe3e0; color:#8f2a1f;} .uc-list a b{margin-left:auto; align-self:center; font-size:11px; padding:0 7px; border-radius:8px; background:#fdf0d5; color:#8a5a00;}
  .uc-pay{display:inline-block; font-size:10.5px; font-weight:700; padding:0 7px; border-radius:8px; background:#e4eefb; color:#2b5d8a;} mark{background:#ffe9a8; color:inherit; padding:0;}
  .uc-main{overflow:auto; min-height:0;} .uc-main h3{margin:16px 0 6px; font-size:14px; color:var(--navy);} .uc-main h3:first-child{margin-top:2px;} .uc-t{border-collapse:collapse;} .uc-t th,.uc-t td{padding:4px 14px 4px 8px; font-size:13px; text-align:left; vertical-align:top;} .uc-t th.n,.uc-t td.n{text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums;} .uc-t th small{display:block; font-weight:400; text-transform:none; letter-spacing:0;}
  .uc-f{max-width:460px;} .uc-f label{display:block; font-size:12px; font-weight:600; margin:8px 0 2px;} .uc-f input[type=text],.uc-f select{width:100%; box-sizing:border-box; font:inherit; font-size:13px; padding:4px 6px; border:1px solid #c9d1de; border-radius:6px;} .uc-b{font:inherit; font-size:12px; font-weight:600; padding:3px 12px; border:1px solid var(--accent); border-radius:6px; background:var(--accent); color:#fff; cursor:pointer;} .uc-b.l{background:none; color:#b23a2e; border-color:#d9b1ab; padding:0 8px;}
  .uc-msg{flex:none; padding:6px 12px; border-radius:6px; font-size:13px; background:#e7f5ee; color:#1f7a4d;} .uc-msg.bad{background:#fbeaea; color:#b23a2e;}
  @media (max-width:900px){ .uc-two{grid-template-columns:1fr;} .uc-list{max-height:240px;} .uc-cl{grid-template-columns:1fr; gap:2px;} }
</style>
<?php if ($err): ?><div class="fx-card"><div class="load-error"><strong>Couldn't load the contracts.</strong><br><?= h($err) ?></div></div>
<?php elseif (!$con): ?><div class="fx-card"><div class="empty-state">No contracts yet. Run sql/286 (Local 879) and sql/292 (Locals 91 and 938).</div></div>
<?php else: ?>
<div class="fx-card uc-strip"><b>Local <?= h($con['LocalNo']) ?></b><span><?= h($con['UnionName']) ?></span><?php if ($con['Terminal']): ?><span><span class="dim">Terminal</span> <?= h($con['Terminal']) ?></span><?php endif; ?>
  <span><span class="dim">In effect</span> <?= h(uc_date($con['Eff'])) ?> to <?= h(uc_date($con['Ex'])) ?></span><?php if (isset($ext[$cid])): ?><span><span class="dim">Rates extended to</span> <?= h(uc_date($ext[$cid])) ?></span><?php endif; ?><span class="uc-pill<?= $con['Status'] === 'Signed' ? ' ok' : '' ?>"><?= h($con['Status']) ?><?= $con['Status'] === 'Voted in' ? ', signed copy to come' : '' ?></span><?php if ($con['Rat']): ?><span><span class="dim">Voted in</span> <?= h(uc_date($con['Rat'])) ?></span><?php endif; ?><?php if ($newer): ?><span>Previous contract. <a href="<?= h($self . '?c=' . (int)$newer['ContractID'] . '&t=' . $tab) ?>">Open the current one</a></span><?php endif; ?></div>
<?php if ($msg !== ''): ?><div class="uc-msg bad"><?= h($msg) ?></div><?php elseif ($ok !== ''): ?><div class="uc-msg"><?= h($ok) ?></div><?php endif; ?>
<div class="uc-tabs"><?php foreach ($tabs as $k => $v): ?><a href="<?= h($self . '?c=' . $cid . '&t=' . $k) ?>"<?= $k === $tab ? ' class="on"' : '' ?>><?= h($v) ?></a><?php endforeach; ?>
  <?php if ($tab === 'text'): ?><span class="sp"></span><?php if ($other): $yr = substr((string)$other['Eff'], 0, 4) . ' to ' . substr((string)$other['Ex'], 0, 4); ?><a class="uc-dif<?= $dif ? ' on' : '' ?>" id="ucD" href="<?= h($self . '?c=' . $cid . ($dif ? '' : '&d=1')) ?>" title="Compare the wording with the <?= h($yr) ?> contract"><?= $dif ? 'Hide changes' : 'Highlight changes' ?></a><?php endif; ?><?php if ($dif): ?><label><input type="checkbox" id="ucO" checked> Changed clauses only</label><?php endif; ?><label><input type="checkbox" id="ucP"> Pay clauses only</label><input type="text" id="ucQ" placeholder="Search words or clause number" title="Search"><?php endif; ?></div>
<?php if ($dif): $n = ['changed' => 0, 'added' => 0, 'removed' => 0]; foreach ($dif as $x) foreach ($x['c'] as $c) if (isset($n[$c['state']])) $n[$c['state']]++; $hasB = function (array $l) { return in_array('Broker', array_column($l, 'part'), true); }; $no = $hasB($clauses) !== $hasB($oc); ?>
<div class="fx-card uc-key"><b><?= $base === 'old' ? 'What changes in the ' . h($yr) . ' contract' : 'What changed from the ' . h($yr) . ' contract' ?>:</b><span><?= $n['changed'] ?> changed, <?= $n['added'] ?> new, <?= $n['removed'] ?> removed</span><span><ins>New wording</ins></span><span><del>Old wording</del></span><span class="dim">A new clause number alone is not a change.<?= $no ? ' Appendix B (brokers) is not compared: our copy of the older contract has no broker terms.' : '' ?></span></div>
<?php endif; ?>
<?php if ($tab === 'text'): ?>
<div class="uc-two">
  <nav class="fx-card uc-list" id="ucL" aria-label="Articles"><?php
    $bySec = []; $show = $dif ?? $clauses; foreach ($show as $a => $x) $bySec[$x['section']][$a] = $x;
    $ord = array_flip(['Pay and hours', 'Vacation, holidays and leave', 'Pension, benefits and allowances', 'Seniority, dispatch and jobs', 'Union and grievances', 'Discipline and termination', 'Safety and equipment', 'General']);   // pay first; anything else (the appendices) after
    uksort($bySec, function ($p, $q) use ($ord) { return ($ord[$p] ?? 99) - ($ord[$q] ?? 99); });
    foreach ($bySec as $s => $list): ?><div class="g"><h4><?= h($s) ?></h4><?php foreach ($list as $a => $x): ?><a href="#a<?= h($a) ?>" data-a="<?= h($a) ?>"><i><?= h(ltrim((string)$a, 'x')) ?></i><span><?= h($x['title']) ?></span><?= !empty($x['n']) ? '<b title="Clauses with changes">' . (int)$x['n'] . '</b>' : '' ?></a><?php endforeach; ?></div><?php endforeach; ?></nav>
  <div class="fx-card" id="ucT"><?php if ($dif): foreach ($dif as $a => $x): ?><section class="uc-art" id="a<?= h($a) ?>" data-a="<?= h($a) ?>" data-t="<?= h($x['title']) ?>"><h3><?= is_numeric(ltrim((string)$a, 'x')) ? 'Article ' . h(ltrim((string)$a, 'x')) . ': ' : '' ?><?= h($x['title']) ?><?= $x['only'] !== '' ? ($base === 'old' ? ' (only in the new contract)' : ' (not in this contract)') : '' ?></h3><?php foreach ($x['c'] as $c): $chg = in_array($c['state'], ['changed', 'added', 'removed'], true); ?><div class="uc-cl" data-p="<?= $c['pay'] ?>" data-ch="<?= $chg ? 1 : 0 ?>"><div class="no"><span><?= h($c['no']) ?></span><small><?php if ($chg): ?><span class="uc-st <?= h($c['state']) ?>"><?= ['changed' => 'Changed', 'added' => 'New', 'removed' => 'Removed'][$c['state']] ?></span> <?php endif; ?><?php if ($c['pay']): ?><span class="uc-pay">Pay</span> <?php endif; ?><?= $c['was'] !== '' && $c['was'] !== $c['no'] ? ($base === 'old' ? 'Now ' : 'Was ') . h($c['was']) : '' ?></small></div><div class="tx"><?= ucd_html($c['ops'], $base) ?></div></div><?php endforeach; ?></section><?php endforeach; else: ?><?php foreach ($clauses as $a => $x): ?><section class="uc-art" id="a<?= h($a) ?>" data-a="<?= h($a) ?>" data-t="<?= h($x['title']) ?>"><h3><?= is_numeric($a) ? 'Article ' . h($a) . ': ' : '' ?><?= h($x['title']) ?></h3><?php foreach ($x['c'] as $n => $c): ?><div class="uc-cl" data-p="<?= $c['pay'] ?>"><div class="no"><span><?= h($n) ?></span><small><?php if ($c['pay']): ?><span class="uc-pay">Pay</span> <?php endif; ?><?= $c['page'] ? 'Page ' . h($c['page']) : '' ?></small></div><div class="tx"><?php foreach (explode("\n", $c['body']) as $p): ?><p<?= preg_match(UC_INDENT, $p) ? ' class="in"' : '' ?>><?= h($p) ?></p><?php endforeach; ?></div></div><?php endforeach; ?></section><?php endforeach; ?><?php endif; ?>
    <div class="empty-state" id="ucE" style="display:none">No clause matches.</div></div>
</div>
<?php elseif ($tab === 'all'): $r2 = function ($id, $code, $unit) use ($sum) { $l = $sum[$id][$code] ?? []; if (!$l) return ''; $a = uc_amount($l[0]['Amount'], $unit); $b = uc_amount(end($l)['Amount'], $unit); return $a === $b ? $a : str_replace(' / ' . $unit, '', $a) . ' to ' . $b; }; $seen = []; ?>
<div class="fx-card uc-main">
  <h3>Current and previous contracts</h3>
  <table class="report-table uc-t js-sort"><thead><tr><th data-t="text">Local</th><th>In effect</th><th>Status</th><th class="n">Driver hourly rate</th><th class="n">Driver mileage</th><th class="n">Documents</th><th>Note</th></tr></thead><tbody><?php foreach ($cons as $x): $i = (int)$x['ContractID']; $cur = !isset($seen[$x['LocalNo']]); $seen[$x['LocalNo']] = 1; ?><tr><td><a href="<?= h($self . '?c=' . $i) ?>">Local <?= h($x['LocalNo']) ?></a><?= $x['Terminal'] ? ' <span class="dim">' . h($x['Terminal']) . '</span>' : '' ?></td><td data-s="<?= h(str_replace('-', '', (string)$x['Eff'])) ?>"><?= h(uc_date($x['Eff'])) ?> to <?= h(uc_date($x['Ex'])) ?><?= isset($ext[$i]) ? '<br><span class="dim">Rates extended to ' . h(uc_date($ext[$i])) . '</span>' : '' ?></td><td><?= $cur ? 'Current: ' . h(lcfirst($x['Status'])) : h($x['Status']) ?></td><td class="n"><?= h($r2($i, 'HOUR', 'hour')) ?></td><td class="n"><?= h($r2($i, 'MILE', 'mile')) ?></td><td class="n"><a href="<?= h($self . '?c=' . $i . '&t=docs') ?>"><?= (int)($nDoc[$i] ?? 0) ?></a></td><td class="dim"><?= h($x['Notes']) ?></td></tr><?php endforeach; ?></tbody></table>
</div>
<?php elseif ($tab === 'docs'): ?>
<div class="fx-card uc-main">
  <h3>Copies of the contract</h3>
  <?php if (!$docs): ?><p class="uc-m">No PDF has been added yet.</p><?php else: ?><table class="report-table uc-t js-sort"><thead><tr><th>Document</th><th>File</th><th class="n">Size</th><th>Added</th><th>By</th><th></th></tr></thead><tbody><?php foreach ($docs as $d): ?><tr><td><a href="doc.php?id=<?= (int)$d['DocID'] ?>" download><?= h($d['Title']) ?></a><?= (int)$d['IsCurrent'] ? '' : ' <span class="dim">(retired)</span>' ?></td><td class="dim"><?= h($d['FileName']) ?></td><td class="n"><?= number_format($d['SizeBytes'] / 1024) ?> KB</td><td data-s="<?= h(str_replace('-', '', (string)$d['At'])) ?>"><?= h(uc_date($d['At'])) ?></td><td><?= h($d['UploadedBy']) ?></td><td><?php if ((int)$d['IsCurrent']): ?><form method="post" action="doc-save.php" onsubmit="return confirm('Retire this copy? It is kept, but no longer shown as current.');"><input type="hidden" name="c" value="<?= $cid ?>"><input type="hidden" name="do" value="retire"><input type="hidden" name="doc" value="<?= (int)$d['DocID'] ?>"><button class="uc-b l" type="submit">Retire</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
  <h3>Add a PDF</h3>
  <form class="uc-f" method="post" action="doc-save.php" enctype="multipart/form-data"><input type="hidden" name="c" value="<?= $cid ?>"><input type="hidden" name="do" value="upload">
    <label for="uf">File (PDF, 15 MB or less)</label><input id="uf" type="file" name="file" accept="application/pdf,.pdf" required>
    <label for="ut">Title</label><input id="ut" type="text" name="title" maxlength="200" placeholder="Local 879 agreement, signed" required>
    <label for="ur">Replaces</label><select id="ur" name="replaces"><option value="0">Nothing, it is a new document</option><?php foreach ($docs as $d) if ((int)$d['IsCurrent']): ?><option value="<?= (int)$d['DocID'] ?>"><?= h($d['Title']) ?></option><?php endif; ?></select>
    <p style="margin:12px 0 0"><button class="uc-b" type="submit">Add the PDF</button></p></form>
</div>
<?php else: $list = $rates[$tab === 'driver' ? 'Driver' : 'Broker'];
    $per = array_values(array_filter($list, function ($r) { return $r['Period'] !== '' && $r['MilesFrom'] === null; })); $band = array_values(array_filter($list, function ($r) { return $r['MilesFrom'] !== null; })); $one = array_values(array_filter($list, function ($r) { return $r['Period'] === ''; })); ?>
<div class="fx-card uc-main">
  <?php if (!$list): ?><p class="uc-m"><?= $tab === 'broker' ? 'This copy of the contract has no broker terms.' : 'This contract has no rates here.' ?></p><?php endif; ?>
  <?php if ($per): ?><h3>Hourly and mileage rates</h3><?php $periodTable($per, 'Rate'); endif; ?>
  <?php if ($one): ?><h3><?= $tab === 'driver' ? 'Other pay rules' : 'Rates, fuel and deductions' ?></h3><table class="report-table uc-t js-sort"><thead><tr><th>Item</th><th class="n">Amount</th><th data-t="text">Clause</th><th>Note</th></tr></thead><tbody><?php foreach ($one as $r): ?><tr><td><?= h($r['Title']) ?></td><td class="n"><?= h(uc_amount($r['Amount'], $r['Unit'])) ?></td><td><?= h($r['ClauseNo']) ?></td><td class="dim"><?= h($r['Note']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
  <?php if ($band): ?><h3>Load rates, $ per tonne by distance</h3><?php $periodTable($band, 'Distance'); endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
<?php payroll_shell_end(); ?>
<script src="<?= BASE_URL ?>/assets/table-sort.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/table-sort.js') ?>"></script>
<script>
(function () {
  var c = document.getElementById('ucC'); if (c) c.onchange = function () { location.href = '?c=' + c.value + '&t=<?= h($tab) ?>'; };
  var T = document.getElementById('ucT'), L = document.getElementById('ucL'), Q = document.getElementById('ucQ'), P = document.getElementById('ucP'), O = document.getElementById('ucO'), E = document.getElementById('ucE'); if (!T) return;
  var arts = [].slice.call(T.querySelectorAll('.uc-art')), links = {};
  [].forEach.call(L.querySelectorAll('a'), function (a) { links[a.getAttribute('data-a')] = a; });
  arts.forEach(function (s) { s._c = [].slice.call(s.querySelectorAll('.uc-cl')).map(function (el) { var ps = [].slice.call(el.querySelectorAll('.tx p')); return { el: el, no: el.querySelector('.no span').textContent.toLowerCase(), ps: ps, raw: ps.map(function (p) { return p.textContent; }), pay: el.getAttribute('data-p') === '1', ch: el.getAttribute('data-ch') === '1', hit: false }; }); });
  function paint(c, q) {   // marks the search words; text nodes only, so nothing in the contract is read as HTML
    c.ps.forEach(function (p, i) {
      if (p.querySelector('ins, del')) return;   // keep the highlighted changes
      var t = c.raw[i], low = t.toLowerCase(), at = 0, k; p.textContent = '';
      while (q && (k = low.indexOf(q, at)) >= 0) { p.appendChild(document.createTextNode(t.slice(at, k))); var m = document.createElement('mark'); m.textContent = t.slice(k, k + q.length); p.appendChild(m); at = k + q.length; }
      p.appendChild(document.createTextNode(t.slice(at)));
    }); c.hit = !!q;
  }
  function run() {
    var q = Q.value.trim().toLowerCase(), isNo = /^\d+(\.\d*)?$/.test(q), isAp = /^[a-z]-\d+$/.test(q), n = 0;   // isAp: an appendix clause, like B-4
    arts.forEach(function (s) {
      var ttl = !isNo && q !== '' && s.getAttribute('data-t').toLowerCase().indexOf(q) >= 0, any = false;
      s._c.forEach(function (c) {
        var byNo = isAp ? (c.no + ' ').indexOf(q + ' ') === 0 : isNo && (q.indexOf('.') < 0 ? c.no.split('.')[0] === q : (c.no + ' ').indexOf(q.replace(/\.$/, '') + (/\.$/.test(q) ? '.' : ' ')) === 0);
        var txt = c.raw.join('\n').toLowerCase().indexOf(q) >= 0, show = (q === '' || byNo || ttl || txt) && (!P.checked || c.pay) && (!O || !O.checked || c.ch);
        if (c.hit || q) paint(c, txt ? q : ''); c.el.style.display = show ? '' : 'none'; if (show) { any = true; n++; }
      });
      s.style.display = any ? '' : 'none'; var a = links[s.getAttribute('data-a')]; if (a) a.style.display = any ? '' : 'none';
    });
    [].forEach.call(L.querySelectorAll('.g'), function (g) { g.style.display = [].some.call(g.querySelectorAll('a'), function (a) { return a.style.display !== 'none'; }) ? '' : 'none'; });
    E.style.display = n ? 'none' : ''; if (q) T.scrollTop = 0; spy();
  }
  function spy() { var top = T.getBoundingClientRect().top + 60, on = null; arts.forEach(function (s) { if (s.style.display !== 'none' && (!on || s.getBoundingClientRect().top <= top)) on = s; }); for (var k in links) links[k].className = on && on.getAttribute('data-a') === k ? 'on' : ''; }
  Q.oninput = run; P.onchange = run; if (O) O.onchange = run; T.onscroll = spy;
  var q0 = new URLSearchParams(location.search).get('q'); if (q0) Q.value = q0; if (q0 || O) run(); else spy();   // ?q=24.1 opens on that clause (links from the pay pages)
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
