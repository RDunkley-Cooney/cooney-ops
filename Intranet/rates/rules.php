<?php
/**
 * Customer Rates > one account > Contract Rules: the rules taken from the agreement -- the fuel surcharge program and its schedule, the accessorial policy and the business rules -- each with the contract
 * section it came from. Read with report_ro (sql/266, 267). The only thing editable here is the "TMW charge words" of each accessorial charge (what the charge is called on the TMW accessorial lines),
 * which the Contract Audit (audit.php) uses to recognise the charge; it is saved through save.php (rule_match_save).
 * Accounts with no formal contract: rules can be entered from the agreement terms (Add rule / Edit on the tiles, Set from agreement on the fuel tile). Those rules carry the source "Agreement terms"
 * and are saved through save.php (rule_save / rule_delete / fuel_share_save); the rules loaded from a contract are not changed by these forms.
 */
$pageTitle = 'Customer Rates - Contract Rules';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
require __DIR__ . '/rules_lib.php';
$pdo = get_pdo(); $cid = (int)($_GET['id'] ?? 0); $err = ''; $c = null;
try { $st = $pdo->prepare("SELECT CustomerID, Name, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, CONVERT(varchar(10), ExpiryDate, 23) AS Exp FROM dbo.RateCustomer WHERE CustomerID = :c"); $st->execute([':c' => $cid]); $c = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); }
catch (Throwable $e) { $err = 'The customer could not be read: ' . safe_err($e); }
if (!$c && !$err) { http_response_code(404); exit('Customer not found'); }
$R = rr_load($pdo, $cid); if ($R['error']) $err = 'The contract rules could not be read -- have sql/266 and sql/267 been run? ' . safe_err(new RuntimeException($R['error']));
$prog = $R['program']; $rules = $R['rules']; $steps = $R['steps'];
$terms = []; try { $st = $pdo->prepare("SELECT TermText FROM dbo.RateTerm WHERE CustomerID = :c ORDER BY SortOrder, TermID"); $st->execute([':c' => $cid]); foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $tx) $terms[] = trim((string)$tx); } catch (Throwable $e) { }
$words = []; try { foreach ($pdo->query("SELECT RuleCode, MatchWords, COUNT(*) AS N FROM dbo.RateRuleItem WHERE Kind = 'ACCESSORIAL' AND RuleCode IN ('LOAD_DET', 'UNLOAD_DET', 'HOLSUN') AND MatchWords IS NOT NULL AND LTRIM(RTRIM(MatchWords)) <> '' GROUP BY RuleCode, MatchWords ORDER BY COUNT(*) DESC")->fetchAll(PDO::FETCH_ASSOC) as $w0) if (!isset($words[$w0['RuleCode']])) $words[$w0['RuleCode']] = trim((string)$w0['MatchWords']); } catch (Throwable $e) { }   // the words the other accounts use for loading / unloading detention (the most common set)
$isAgr = function (array $r) { return empty($r['Derived']) && stripos((string)$r['SourceRef'], 'Agreement terms') === 0; };
// the checks the agreement terms give by their wording (as the Contract Audit reads them), unless the account has a rule for the same thing
$have = []; foreach ($rules as $r0) $have[$r0['RuleCode']] = true; $titles = []; foreach ($rules as $r0) if ($r0['Kind'] === 'ACCESSORIAL') $titles[] = strtolower((string)$r0['Title']); foreach (rr_terms_rules($terms, $words, $titles) as $dr) if (empty($have[$dr['code']])) $rules[] = $dr['row'];
$acc = array_values(array_filter($rules, function ($r) { return $r['Kind'] === 'ACCESSORIAL'; })); $biz = array_values(array_filter($rules, function ($r) { return $r['Kind'] === 'BUSINESS'; }));
$d = function (?string $v) { $t = $v ? strtotime($v) : 0; return $t ? date('M j, Y', $t) : ''; };
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / <a href="' . BASE_URL . '/rates/customer.php?id=' . (int)$cid . '">' . h($c['Name'] ?? 'Account') . '</a> / Contract Rules';
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-rates');
$ctl = '<a class="fs-xb" href="' . h(BASE_URL) . '/rates/audit.php?id=' . (int)$cid . '">Contract Audit</a><a class="fs-xb" href="' . h(BASE_URL) . '/rates/documents.php?id=' . (int)$cid . '">Documents</a><a class="fs-xb" href="' . h(BASE_URL) . '/rates/customer.php?id=' . (int)$cid . '">Back to customer</a>';
fuel_shell_head('Contract Rules', $ctl, ($c['Name'] ?? '') . ($c && $c['Eff'] ? ' · ' . $d($c['Eff']) . ' to ' . $d($c['Exp']) : ''));
$unit = function (array $r) {
    $u = (string)$r['ChargeUnit']; $cc = $r['Charge'] !== null ? (float)$r['Charge'] : null; if ($cc === null) return '';
    $n = rtrim(rtrim(number_format($cc, 2), '0'), '.'); if ($u === 'TON') return $n . ' tons'; return $u === 'PCT_RATE' ? $n . '% of rate per ton' : '$' . $n . ($u === 'HOUR' ? ' per hour' : ($u === 'MILE' ? ' per mile' : ' per occurrence'));
};
$mins = function (?string $m) { if ($m === null || $m === '') return ''; $v = (int)$m; return rr_hours($v / 60); };
?>
<style>
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; }
.ov-grid { flex: 1 1 auto; min-height: 0; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); grid-template-rows: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; }
.ov-grid > .fx-card { display: flex; flex-direction: column; min-height: 0; overflow: hidden; } .ov-grid.has-open { grid-template-columns: minmax(0, 1fr); grid-template-rows: minmax(0, 1fr); } .ov-grid.has-open > .fx-card:not(.open) { display: none; }
@media (max-width: 1100px) { .ov-grid { grid-template-columns: minmax(0, 1fr); grid-template-rows: none; } }
.ov-h { display: flex; align-items: center; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; min-height: 26px; margin: 0 0 4px; flex: none; } .ov-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; } .ov-h .sp { flex: 1; }
.ov-sc { overflow: auto; flex: 1 1 auto; min-height: 0; } .ov-sc thead th { position: sticky; top: 0; z-index: 1; } .ov-t { width: 100%; } .ov-t th, .ov-t td { padding: 3px 8px; font-size: 12px; line-height: 1.3; vertical-align: top; } .ov-t th { padding: 5px 8px; white-space: nowrap; }
.ov-t td.n, .ov-t th.n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; } .ov-t td.nw { white-space: nowrap; } .ov-dim { color: #7b8794; } .ov-bad { color: #b23a2e; font-weight: 600; } .ov-empty { color: #7b8794; font-size: 12px; padding: 8px 4px; }
.pillx { display: inline-block; padding: 0 7px; border-radius: 9px; font-size: 10.5px; font-weight: 600; background: #e5e7eb; color: #4b5563; } .pillx.auto { background: #dcefe3; color: #245c3a; }
.kv { display: grid; grid-template-columns: max-content 1fr; gap: 3px 14px; font-size: 12px; padding: 2px 4px 8px; } .kv dt { color: #5b6b7f; } .kv dd { margin: 0; } .fp-body { font-size: 12px; line-height: 1.5; padding: 4px; color: #27344d; }
.ov-t .sm { font-size: 10.5px; } .fs-sch td { padding: 1px 8px; } .fs-sch td:nth-child(2n), .fs-sch th:nth-child(2n) { border-right: 1px solid #dbe2ee; }
.mw { width: 100%; min-width: 150px; max-width: 190px; font: inherit; font-size: 11.5px; padding: 1px 4px; border: 1px solid var(--line, #e1e6ef); border-radius: 5px; box-sizing: border-box; } .mw.sv { border-color: #1f7a4d; background: #f1faf5; } .mw.er { border-color: #b23a2e; background: #fdf1f0; }
.ov-t td.c1 { width: 160px; }
#rmBg { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(14, 26, 46, .45); z-index: 9000; align-items: center; justify-content: center; } #rmBg.on { display: flex; }
.rm { background: #fff; border-radius: 10px; width: 520px; max-width: 94vw; max-height: 92vh; overflow: auto; padding: 14px 18px 16px; box-shadow: 0 10px 40px rgba(0,0,0,.3); font-size: 12.5px; }
.rm h3 { margin: 0 0 8px; font-size: 14px; } .rm label { display: block; margin: 7px 0 0; color: #5b6b7f; font-size: 11.5px; } .rm label.i { display: inline-block; vertical-align: top; width: 48%; margin-right: 1%; }
.rm input, .rm select, .rm textarea { display: block; width: 100%; box-sizing: border-box; font: inherit; font-size: 12.5px; padding: 3px 6px; border: 1px solid #c9d1de; border-radius: 5px; color: #1b2230; background: #fff; } .rm textarea { min-height: 60px; resize: vertical; }
.rm .hint { color: #7b8794; font-size: 11px; margin: 2px 0 0; } .rm .btns { display: flex; gap: 8px; margin-top: 12px; align-items: center; } .rm .btns .msg { color: #b23a2e; font-size: 12px; flex: 1; text-align: right; }
.rm .pri { background: #1f5fae; color: #fff; border: 0; border-radius: 5px; padding: 4px 16px; font-weight: 700; cursor: pointer; } .rm .sec { background: #fff; border: 1px solid #c9d1de; border-radius: 5px; padding: 4px 12px; cursor: pointer; } .rm .del { color: #b23a2e; border-color: #e3b5b0; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div>
<?php else: ?>
<div class="ov-grid" id="ovGrid">
    <div class="fx-card"><div class="ov-h"><span>Fuel surcharge program</span><span class="sp"></span><?php if (!$prog || in_array($prog['PriceSource'], ['FCATL', 'FCAHEAVY', 'FCALTL'], true)): ?><button type="button" class="fs-xb" id="fuelBtn" title="For an account with no contract: the surcharge is a share of the previous month's average FCA surcharge %"><?= $prog ? 'Change' : 'Set from agreement' ?></button><?php endif; ?><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><?php if (!$prog): ?><div class="ov-empty">No fuel surcharge program on file. If the agreement terms set one (a share of the FCA surcharge, say), use Set from agreement.</div><?php else: ?>
        <dl class="kv"><dt>Program</dt><dd><?= h($prog['Title']) ?></dd>
<?php if (in_array($prog['PriceSource'], ['FCATL', 'FCAHEAVY', 'FCALTL'], true)): $pl = ['FCATL' => 'TL', 'FCAHEAVY' => 'Heavy TL', 'FCALTL' => 'LTL'][$prog['PriceSource']]; ?>
            <dt>Formula</dt><dd><?= h(rtrim(rtrim(number_format((float)$prog['FuelPortion'], 3), '0'), '.')) ?>% of the previous month's average FCA <?= h($pl) ?> surcharge %, applied to the line haul</dd>
            <dt>Price used</dt><dd>The FCA weekly surcharge table (<?= h($pl) ?> %), averaged over the month before the pickup</dd>
<?php else: ?>
            <dt>Base price</dt><dd>$<?= h(number_format((float)$prog['BasePrice'], 2)) ?> per litre: no surcharge at this price</dd>
            <dt>Fuel share</dt><dd><?= h(rtrim(rtrim(number_format((float)$prog['FuelPortion'], 3), '0'), '.')) ?>% of total costs</dd>
            <dt>Formula</dt><dd>(price &minus; $<?= h(number_format((float)$prog['BasePrice'], 2)) ?>) &divide; $<?= h(number_format((float)$prog['BasePrice'], 2)) ?> &times; <?= h(rtrim(rtrim(number_format((float)$prog['FuelPortion'], 3), '0'), '.')) ?> = surcharge %</dd>
<?php if (($prog['Timing'] ?? '') === 'AVGPRIOR'): ?>
            <dt>Price used</dt><dd><?= h($prog['PriceSource']) ?> (Freight Carriers Association of Canada), per litre without GST: the same price as Amrize's ECAN fuel table (their sheet when it has the month, otherwise the average of the weekly prices that start in the previous month)</dd>
<?php else: ?>
            <dt>Price used</dt><dd><?= h($prog['PriceSource']) ?> (Freight Carriers Association of Canada), per litre without GST, as issued the last Thursday of the previous month</dd>
<?php endif; ?>
<?php endif; ?>
            <dt>In effect</dt><dd>The whole month, from its first day</dd>
            <dt>Charged on</dt><dd><?= h($prog['AppliesTo']) ?></dd>
            <dt>Agreement</dt><dd><?= h($d($prog['Eff'])) ?> to <?= h($d($prog['Exp'])) ?></dd>
            <dt>Match tolerance</dt><dd><?= h(rtrim(rtrim(number_format((float)$prog['Tolerance'], 3), '0'), '.')) ?> points of surcharge % (the audit treats an order within this as matching)</dd>
            <dt>Source</dt><dd><?= h($prog['SourceRef']) ?></dd></dl>
        <div class="fp-body"><?= h($prog['Body']) ?></div><?php endif; ?></div></div>
    <div class="fx-card"><div class="ov-h"><span>Fuel schedule <small><?= count($steps) ?> prices</small></span><span class="sp"></span><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><?php if (!$steps): ?><div class="ov-empty">No schedule on file.</div><?php else: $ks = array_keys($steps); $per = (int)ceil(count($ks) / 4); $noted = array_keys($R['stepNotes']); ?><table class="report-table ov-t fs-sch"><thead><tr><?php for ($q = 0; $q < 4; $q++): ?><th class="n">$/L</th><th class="n">Surcharge</th><?php endfor; ?></tr></thead><tbody>
<?php for ($i = 0; $i < $per; $i++): ?>            <tr><?php for ($q = 0; $q < 4; $q++): $k = $ks[$q * $per + $i] ?? null; if ($k === null) { echo '<td></td><td></td>'; continue; } $p = $steps[$k]; ?><td class="n"><?= h(number_format($k / 100, 2)) ?></td><td class="n <?= $p < 0 ? 'ov-bad' : '' ?>"><?= h(number_format($p, 1)) ?>%<?= isset($R['stepNotes'][$k]) ? '*' : '' ?></td><?php endfor; ?></tr>
<?php endfor; ?>
        </tbody></table><?php if ($noted): ?><p class="ov-dim" style="font-size:11px;padding:4px 8px;margin:0">* <?= h(reset($R['stepNotes'])) ?> ($<?= h(number_format(min($noted) / 100, 2)) ?> to $<?= h(number_format(max($noted) / 100, 2)) ?>.)</p><?php endif; endif; ?></div></div>
    <div class="fx-card"><div class="ov-h"><span>Accessorial policy <small><?= count($acc) ?></small></span><span class="sp"></span><button type="button" class="fs-xb ruleAdd" data-t="ACC" title="Enter a charge from the agreement terms: detention, waiting time and so on">Add rule</button><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><?php if (!$acc): ?><div class="ov-empty">No accessorial charges. They are read from the agreement terms (see the customer page), or use Add rule for one the wording cannot give.</div><?php else: ?><table class="report-table ov-t"><thead><tr><th>Charge</th><th>Contract</th><th style="width:100%">The rule</th><th title="The words that identify this charge in the TMW Charge Code or Charge Description, comma separated. The Contract Audit uses them; save with Enter or by leaving the box.">TMW charge words</th></tr></thead><tbody>
<?php foreach ($acc as $r): ?>            <tr><td class="c1"><b><?= h($r['Title']) ?></b><br><span class="ov-dim sm"><?= h($r['SourceRef']) ?></span><?php if ($isAgr($r)): ?><br><button type="button" class="fs-xb ruleEdit" data-r="<?= h(json_encode(['id' => (int)$r['RuleID'], 'code' => $r['RuleCode'], 'kind' => $r['Kind'], 'title' => $r['Title'], 'charge' => $r['Charge'], 'unit' => $r['ChargeUnit'], 'free' => $r['FreeMinutes'], 'inc' => $r['IncrementMinutes'], 'incc' => $r['IncrementCharge'], 'max' => $r['MaxHours'], 'body' => $r['Body'], 'words' => $r['MatchWords'], 'src' => $r['SourceRef']])) ?>">Edit</button><?php endif; ?></td><td class="nw"><?= h($unit($r)) ?><?= $r['IncrementMinutes'] ? '<br><span class="ov-dim sm">in ' . (int)$r['IncrementMinutes'] . '-min steps' . ($r['IncrementCharge'] !== null ? ' ($' . h(number_format((float)$r['IncrementCharge'], 2)) . ')' : '') . '</span>' : '' ?><?= $r['FreeMinutes'] ? '<br><span class="ov-dim sm">' . h($mins($r['FreeMinutes'])) . ' free' . ($r['MaxHours'] !== null ? ', max ' . h(rtrim(rtrim(number_format((float)$r['MaxHours'], 2), '0'), '.')) . ' h' : '') . '</span>' : '' ?></td><td><?= h($r['Body']) ?></td>
                <td><input class="mw" type="text" maxlength="300" data-id="<?= (int)$r['RuleID'] ?>" data-v="<?= h((string)$r['MatchWords']) ?>" value="<?= h((string)$r['MatchWords']) ?>" placeholder="e.g. DETENTION, WAIT TIME"></td></tr>
<?php endforeach; ?>
        </tbody></table><?php endif; ?></div></div>
    <div class="fx-card"><div class="ov-h"><span>Business rules <small><?= count($biz) ?></small></span><span class="sp"></span><button type="button" class="fs-xb ruleAdd" data-t="BUSINESS" title="Enter a rule from the agreement terms that people should know about (shown for reference)">Add rule</button><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><?php if (!$biz): ?><div class="ov-empty">No business rules. Use Add rule to add one from the agreement terms.</div><?php else: ?><table class="report-table ov-t"><thead><tr><th>Rule</th><th style="width:100%">What the contract says</th><th>Audit</th></tr></thead><tbody>
<?php foreach ($biz as $r): ?>            <tr><td class="c1"><b><?= h($r['Title']) ?></b><br><span class="ov-dim sm"><?= h($r['SourceRef']) ?></span><?php if ($isAgr($r)): ?><br><button type="button" class="fs-xb ruleEdit" data-r="<?= h(json_encode(['id' => (int)$r['RuleID'], 'code' => $r['RuleCode'], 'kind' => $r['Kind'], 'title' => $r['Title'], 'charge' => $r['Charge'], 'inc' => $r['IncrementMinutes'], 'body' => $r['Body'], 'src' => $r['SourceRef']])) ?>">Edit</button><?php endif; ?></td><td><?= h($r['Body']) ?></td><td class="nw"><span class="pillx<?= $r['AuditMode'] === 'AUTO' ? ' auto' : '' ?>"><?= $r['AuditMode'] === 'AUTO' ? 'Automatic' : 'Reference' ?></span></td></tr>
<?php endforeach; ?>
        </tbody></table><?php endif; ?></div></div>
</div>
<script>(function () {
  var g = document.getElementById("ovGrid"); g.addEventListener("click", function (e) { var b = e.target.closest ? e.target.closest(".ov-xb") : null; if (!b) return; var c = b.closest(".fx-card"), on = !c.classList.contains("open"); Array.prototype.forEach.call(g.children, function (k) { k.classList.remove("open"); var x = k.querySelector(".ov-xb"); if (x) x.textContent = "Expand"; }); if (on) { c.classList.add("open"); b.textContent = "Collapse"; } g.classList.toggle("has-open", on); });
  function save(inp) {
    if (inp.value === inp.dataset.v) return; var fd = new FormData(); fd.append("action", "rule_match_save"); fd.append("rule_id", inp.dataset.id); fd.append("match_words", inp.value);
    fetch("<?= h(BASE_URL) ?>/rates/save.php", { method: "POST", body: fd, credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.success) { inp.dataset.v = inp.value; inp.className = "mw sv"; setTimeout(function () { inp.className = "mw"; }, 1500); } else { inp.className = "mw er"; inp.title = (j && j.error) || "Not saved"; }
    }).catch(function () { inp.className = "mw er"; inp.title = "Not saved"; });
  }
  Array.prototype.forEach.call(document.querySelectorAll(".mw"), function (i) { i.addEventListener("change", function () { save(i); }); i.addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); save(i); } }); });
})();</script>

<div id="rmBg"><div class="rm" id="rmRule" style="display:none">
  <h3 id="rmTitle">Add rule</h3>
  <?php if ($terms): ?><details id="rmTerms" style="margin:0 0 4px"><summary style="cursor:pointer;color:#2b5d8a;font-size:12px">Agreement terms (<?= count($terms) ?> clauses)</summary><ol style="margin:4px 0 0;padding-left:20px;font-size:11.5px;color:#27344d"><?php foreach ($terms as $t0): ?><li style="margin:0 0 3px"><?= h($t0) ?></li><?php endforeach; ?></ol></details><?php endif; ?>
  <label>Kind of rule<select id="rmKind"><option value="LOAD_DET">Loading detention</option><option value="UNLOAD_DET">Unloading detention</option><option value="HOLSUN">Sunday / holiday premium (% of line haul)</option><option value="SATURDAY">Saturday premium (% of line haul)</option><option value="MIN_HOURS">Hourly lanes: minimum hours and billing blocks</option><option value="OTHER">Other accessorial charge</option><option value="BUSINESS">Business rule (for reference)</option></select></label>
  <label>Title<input type="text" id="rmTtl" maxlength="200" placeholder="e.g. Demurrage"></label>
  <div id="rmAcc">
    <label class="i" id="rmChLbl">Charge ($ per hour)<input type="text" id="rmCharge" inputmode="decimal"></label><label class="i" id="rmUnitW">Charged<select id="rmUnit"><option value="EACH">per occurrence</option><option value="HOUR">per hour</option><option value="MILE">per mile</option></select></label>
    <label class="i tm">Free time (in hours; 1.5 = 1 h 30 m)<input type="text" id="rmFree" inputmode="decimal" placeholder="e.g. 1"></label><label class="i tm">Maximum (in hours; 1.5 = 1 h 30 m)<input type="text" id="rmMax" inputmode="decimal" placeholder="blank = no limit"></label>
    <label class="i tm">Billed in steps of (minutes)<input type="text" id="rmInc" inputmode="numeric" placeholder="e.g. 15"></label><label class="i tm">Charge per step ($)<input type="text" id="rmIncC" inputmode="decimal" placeholder="blank = rate / hour x step"></label>
    <p class="hint tm">Example: $110.00 per hour, $27.50 per quarter hour, one hour free: charge 110, free time 1, step 15 minutes, charge per step 27.50.</p>
    <label id="rmWordsW">TMW charge words<input type="text" id="rmWords" maxlength="300" placeholder="e.g. DEMURRAGE, DETENTION (the words TMW uses for the charge, comma separated)"></label>
  </div>
  <p class="hint" id="rmAuto" style="display:none"></p>
  <label>Agreement clause to copy from<select id="rmClause"><option value="">(pick a clause to fill in the text below)</option></select></label>
  <label>What the agreement says<textarea id="rmBody" maxlength="2000"></textarea></label>
  <label>Source<input type="text" id="rmSrc" maxlength="200" value="Agreement terms"></label>
  <div class="btns"><button type="button" class="pri" id="rmSave">Save</button><button type="button" class="sec" id="rmCancel">Cancel</button><button type="button" class="sec del" id="rmDel" style="display:none">Delete</button><span class="msg" id="rmMsg"></span></div>
</div>
<div class="rm" id="rmFuel" style="display:none">
  <h3>Fuel surcharge from the agreement</h3>
  <label>Share of the FCA surcharge (%)<input type="text" id="fsShare" inputmode="decimal" value="75"></label>
  <label>FCA series<select id="fsSeries"><option value="FCATL">TL (truckload)</option><option value="FCAHEAVY">Heavy TL</option><option value="FCALTL">LTL</option></select></label>
  <label>Match tolerance (points of surcharge %)<input type="text" id="fsTol" inputmode="decimal" value="0.15"></label>
  <p class="hint">The surcharge is this share of the previous month's average FCA surcharge %, applied to the line haul. The agreement dates come from the account.</p>
  <div class="btns"><button type="button" class="pri" id="fsSave">Save</button><button type="button" class="sec" id="fsCancel">Cancel</button><span class="msg" id="fsMsg"></span></div>
</div></div>
<script>(function () {
  var CID = <?= (int)$cid ?>, TERMS = <?= json_encode($terms) ?>, WORDS = <?= json_encode((object)$words) ?>, PROG = <?= json_encode($prog ? ['share' => (float)$prog['FuelPortion'], 'series' => $prog['PriceSource'], 'tol' => (float)$prog['Tolerance']] : null) ?>, URL = "<?= h(BASE_URL) ?>/rates/save.php";
  var $ = function (id) { return document.getElementById(id); }, bg = $("rmBg"), cur = null;
  function post(data, msgEl) {
    var fd = new FormData(); for (var k in data) if (data[k] !== null && data[k] !== undefined) fd.append(k, data[k]);
    msgEl.textContent = "Saving...";
    fetch(URL, { method: "POST", body: fd, credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (j) { if (j && j.success) location.reload(); else msgEl.textContent = (j && j.error) || "Not saved"; }).catch(function () { msgEl.textContent = "Not saved"; });
  }
  function close() { bg.classList.remove("on"); $("rmRule").style.display = "none"; $("rmFuel").style.display = "none"; }
  function scan(TERMS, kind) {
    var o = { used: [] }, ld = kind === "LOAD_DET";
    if (kind === "HOLSUN" || kind === "SATURDAY") { TERMS.forEach(function (t, i) { var m = t.match(kind === "SATURDAY" ? /(\d+(?:\.\d+)?)\s*%[^%]*?\bSaturdays?\b/i : /(\d+(?:\.\d+)?)\s*%[^%]*?\b(?:Sundays?|holidays?)\b/i); if (m && o.rate === undefined) { o.rate = m[1]; o.used.push(i); } }); return o; }
    if (kind === "MIN_HOURS") { TERMS.forEach(function (t, i) { var hit = false, m = t.match(/minimum[^.\d]{0,40}?(\d+(?:\.\d+)?)\s*(?:hours?|hrs?)\b/i); if (m && o.rate === undefined) { o.rate = m[1]; hit = true; }
        m = t.match(/(\d+)[\s-]*min(?:ute)?s?\b[^.]{0,30}?\b(?:blocks?|increments?|intervals?|steps?)\b|\bquarter[\s-]*hours?\b/i); if (m && o.inc === undefined) { o.inc = m[1] || 15; hit = true; } if (hit) o.used.push(i); }); return o; }
    var wordsNum = { one: 1, two: 2, three: 3, four: 4, half: 0.5 };
    TERMS.forEach(function (t, i) {
      var m, hit = false;
      m = t.match(ld ? /\((\d+(?:\.\d+)?)\)\s*hours?[^()$]*?\bloading\b/i : /\((\d+(?:\.\d+)?)\)\s*hours?[^()$]*?\bunloading\b/i);
      if (m && /free/i.test(t) && o.free === undefined) { o.free = m[1]; hit = true; }
      m = t.match(/\$\s*([\d,]+(?:\.\d+)?)[^$]*?\bper\s+hour\b/i); if (m && o.rate === undefined) { o.rate = m[1].replace(/,/g, ""); hit = true; }
      m = t.match(/\$\s*([\d,]+(?:\.\d+)?)[^$]*?\bper\s+(quarter|half)[\s-]*hour\b/i); if (m && o.incc === undefined) { o.incc = m[1].replace(/,/g, ""); o.inc = m[2].toLowerCase() === "quarter" ? 15 : 30; hit = true; }
      if (hit) o.used.push(i);
    });
    return o;
  }
  function autofill() {
    var k = $("rmKind").value; if (cur || ["LOAD_DET", "UNLOAD_DET", "HOLSUN", "SATURDAY", "MIN_HOURS"].indexOf(k) < 0) { $("rmAuto").style.display = "none"; return; }
    var o = scan(TERMS, k), n = 0; $("rmFree").value = o.free !== undefined ? o.free : ""; $("rmCharge").value = o.rate !== undefined ? o.rate : ""; $("rmIncC").value = o.incc !== undefined ? o.incc : ""; $("rmInc").value = o.inc !== undefined ? o.inc : ""; $("rmWords").value = k === "SATURDAY" ? "" : (WORDS[k] || ""); if (k === "MIN_HOURS" && $("rmInc").value === "") $("rmInc").value = "15";
    if (o.used.length) { $("rmBody").value = o.used.map(function (i) { return TERMS[i]; }).join(" "); $("rmSrc").value = "Agreement terms, clause" + (o.used.length > 1 ? "s " : " ") + o.used.map(function (i) { return i + 1; }).join(" and "); }
    var a = $("rmAuto"); a.style.display = ""; a.textContent = o.used.length ? "Filled in from the agreement terms (clause" + (o.used.length > 1 ? "s " : " ") + o.used.map(function (i) { return i + 1; }).join(" and ") + "): check the figures before saving." + (WORDS[k] ? " The TMW charge words are the ones the other accounts use." : "") : "No figures could be read from the agreement terms: enter them below.";
  }
  function sync() {
    var k = $("rmKind").value, mh = k === "MIN_HOURS", acc = k !== "BUSINESS", det = k === "LOAD_DET" || k === "UNLOAD_DET", pr = k === "HOLSUN" || k === "SATURDAY"; $("rmAcc").style.display = acc ? "" : "none"; $("rmUnitW").style.display = det || pr || mh ? "none" : ""; $("rmChLbl").firstChild.nodeValue = mh ? "Minimum hours billed" : (pr ? "Premium (% of the line haul)" : (det ? "Rate ($ per hour)" : "Charge ($)")); $("rmInc").parentNode.firstChild.nodeValue = mh ? "Then billed in blocks of (minutes)" : "Billed in steps of (minutes)";
    Array.prototype.forEach.call(document.querySelectorAll("#rmAcc .tm"), function (e) { e.style.display = pr || mh ? "none" : ""; }); if (mh) $("rmInc").parentNode.style.display = ""; $("rmWordsW").style.display = k === "SATURDAY" || mh ? "none" : "";
    if (!cur && (det || pr || mh)) $("rmTtl").value = {LOAD_DET: "Loading detention", UNLOAD_DET: "Unloading detention", HOLSUN: "Sunday and holiday premium", SATURDAY: "Saturday premium", MIN_HOURS: "Hourly lanes: minimum hours and billing blocks"}[k];
  }
  var cl = $("rmClause"); TERMS.forEach(function (t, i) { var o = document.createElement("option"); o.value = i; o.textContent = (i + 1) + ". " + (t.length > 70 ? t.slice(0, 70) + "..." : t); cl.appendChild(o); });
  cl.addEventListener("change", function () { if (cl.value === "") return; var i = +cl.value; $("rmBody").value = TERMS[i]; $("rmSrc").value = "Agreement terms, clause " + (i + 1); });
  $("rmKind").addEventListener("change", function () { sync(); autofill(); });
  function openRule(t, r) {
    cur = r; $("rmMsg").textContent = ""; cl.value = ""; $("rmTitle").textContent = r ? "Change rule" : "Add rule"; $("rmDel").style.display = r ? "" : "none";
    var kind = r ? (r.code === "MIN_HOURS" ? "MIN_HOURS" : (r.kind === "BUSINESS" ? "BUSINESS" : (["LOAD_DET", "UNLOAD_DET", "HOLSUN", "SATURDAY"].indexOf(r.code) >= 0 ? r.code : "OTHER"))) : (t === "BUSINESS" ? "BUSINESS" : "LOAD_DET");
    $("rmKind").value = kind; $("rmKind").disabled = !!r;
    $("rmTtl").value = r ? r.title || "" : ""; $("rmCharge").value = r && r.charge !== null ? r.charge : ""; $("rmUnit").value = r && r.unit ? r.unit : "EACH";
    $("rmFree").value = r && r.free !== null && r.free !== undefined ? String(+r.free / 60) : ""; $("rmMax").value = r && r.max !== null && r.max !== undefined ? r.max : ""; $("rmInc").value = r && r.inc ? r.inc : ""; $("rmIncC").value = r && r.incc !== null && r.incc !== undefined ? r.incc : "";
    $("rmWords").value = r && r.words ? r.words : ""; $("rmBody").value = r ? r.body || "" : ""; $("rmSrc").value = r ? r.src || "Agreement terms" : "Agreement terms"; sync(); $("rmAuto").style.display = "none"; if (!r) autofill();
    bg.classList.add("on"); $("rmRule").style.display = ""; $("rmFuel").style.display = "none";
  }
  Array.prototype.forEach.call(document.querySelectorAll(".ruleAdd"), function (b) { b.addEventListener("click", function () { openRule(b.getAttribute("data-t"), null); }); });
  Array.prototype.forEach.call(document.querySelectorAll(".ruleEdit"), function (b) { b.addEventListener("click", function () { openRule("", JSON.parse(b.getAttribute("data-r"))); }); });
  $("rmCancel").addEventListener("click", close); bg.addEventListener("mousedown", function (e) { if (e.target === bg) close(); });
  $("rmSave").addEventListener("click", function () {
    post({ action: "rule_save", rule_id: cur ? cur.id : "", customer_id: CID, rule_type: $("rmKind").value, title: $("rmTtl").value, charge: $("rmCharge").value, charge_unit: $("rmUnit").value, free_hours: $("rmFree").value, max_hours: $("rmMax").value,
      increment_minutes: $("rmInc").value, increment_charge: $("rmIncC").value, match_words: $("rmWords").value, body: $("rmBody").value, source: $("rmSrc").value }, $("rmMsg"));
  });
  $("rmDel").addEventListener("click", function () { if (cur && confirm("Delete this rule? The audit will stop checking it.")) post({ action: "rule_delete", rule_id: cur.id }, $("rmMsg")); });
  var fb = $("fuelBtn"); if (fb) fb.addEventListener("click", function () { $("fsMsg").textContent = ""; if (PROG) { $("fsShare").value = PROG.share; $("fsSeries").value = PROG.series; $("fsTol").value = PROG.tol; } bg.classList.add("on"); $("rmRule").style.display = "none"; $("rmFuel").style.display = ""; });
  $("fsCancel").addEventListener("click", close);
  $("fsSave").addEventListener("click", function () { post({ action: "fuel_share_save", customer_id: CID, share: $("fsShare").value, series: $("fsSeries").value, tolerance: $("fsTol").value }, $("fsMsg")); });
  document.addEventListener("keydown", function (e) { if (e.key === "Escape") close(); });
})();</script>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
