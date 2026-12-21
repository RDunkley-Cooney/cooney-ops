<?php
/**
 * Customer Rates > one account > Match to TMW: finds, for each contract lane, the receiving company in TMW. The lane's company name, street (from its Notes) and destination city are compared with the
 * consignees on TMW's orders (dbo.OrdersReporting: Consignee ID, name, street, city, province, postal) and the best matches are offered. Accepting one saves the TMW Consignee ID on the lane
 * (RateItem.TMWConsigneeID, sql/269, through save.php lane_tmw_save); the Contract Audit then finds that lane for a load by the ID instead of by the plant name. Read with report_ro.
 */
$pageTitle = 'Customer Rates - Match to TMW';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
require __DIR__ . '/rules_lib.php';
$pdo = get_pdo(); $cid = (int)($_GET['id'] ?? 0); $err = ''; $c = null; $rows = []; $hasCol = false; $det = [];
/** one TMW consignee by its ID: the details to show beside a matched lane */
$tmwDetail = function (array $ids) use ($pdo): array {
    $out = []; $ids = array_values(array_unique(array_filter(array_map('trim', $ids), 'strlen'))); if (!$ids) return $out;
    $ph = []; $b = []; foreach ($ids as $n => $v) { $ph[] = ':i' . $n; $b[':i' . $n] = $v; }
    $st = $pdo->prepare("SELECT LTRIM(RTRIM([Consignee ID])) AS Id, MAX([Consignee]) AS Name, MAX([Consignee Street Address]) AS Street, MAX([Consignee City]) AS City, MAX([Consignee Province]) AS Prov, MAX([Consignee Postal]) AS Postal, COUNT(*) AS N
                         FROM [DBA].[dbo].[OrdersReporting] WHERE LTRIM(RTRIM([Consignee ID])) IN (" . implode(',', $ph) . ") GROUP BY LTRIM(RTRIM([Consignee ID]))");
    $st->execute($b); foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[strtoupper($r['Id'])] = $r; $st->closeCursor(); return $out;
};
if (isset($_GET['lookup'])) {   // the details of a typed TMW ID, for the page's own script
    header('Content-Type: application/json'); $r = []; try { $r = $tmwDetail([(string)$_GET['lookup']]); } catch (Throwable $e) { }
    echo json_encode(['found' => (bool)$r, 'd' => $r ? reset($r) : null]); exit;
}
try { $st = $pdo->prepare("SELECT CustomerID, Name, TMWCode FROM dbo.RateCustomer WHERE CustomerID = :c"); $st->execute([':c' => $cid]); $c = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); }
catch (Throwable $e) { $err = 'The customer could not be read: ' . safe_err($e); }
if (!$c && !$err) { http_response_code(404); exit('Customer not found'); }
if (!$err) {
    try {
        $hasCol = (bool)$pdo->query("SELECT COL_LENGTH('dbo.RateItem', 'TMWConsigneeID')")->fetchColumn();
        if (!$hasCol) throw new RuntimeException('sql/269_RateItem-TMW-Consignee.sql has not been run yet');
        $st = $pdo->prepare("SELECT t.ItemID, t.Destination, t.ConsigneeName, t.ExtRef, t.Notes, t.TMWConsigneeID FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID
                             WHERE s.CustomerID = :c AND s.Kind = 'LANE' AND t.ConsigneeName IS NOT NULL AND (t.LaneRole IS NULL OR t.LaneRole = 'PRIMARY') ORDER BY t.ScheduleID, t.SortOrder, t.ItemID");
        $st->execute([':c' => $cid]); $rows = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor();
        $cities = []; foreach ($rows as $r) { $k = trim(substr((string)$r['Destination'], 0, max(0, (int)strrpos((string)$r['Destination'], ',') ?: strlen((string)$r['Destination'])))); if ($k !== '') $cities[strtoupper($k)] = $k; }
        $cands = [];
        if ($cities) {
            [$inM, $bM] = rates_in(rates_codes($c['TMWCode'] ?? ''), 't'); $ph = []; $bind = $bM + [':d' => date('Y-m-d', strtotime('-3 years'))]; $n = 0; foreach ($cities as $k) { $ph[] = ':c' . $n; $bind[':c' . $n] = $k; $n++; }
            $st = $pdo->prepare("SELECT LTRIM(RTRIM([Consignee ID])) AS Id, MAX([Consignee]) AS Name, MAX([Consignee Street Address]) AS Street, [Consignee City] AS City, MAX([Consignee Province]) AS Prov, MAX([Consignee Postal]) AS Postal,
                                        COUNT(*) AS N, SUM(CASE WHEN [Bill To ID] IN $inM THEN 1 ELSE 0 END) AS Mine
                                 FROM [DBA].[dbo].[OrdersReporting] WHERE [Consignee City] IN (" . implode(',', $ph) . ") AND [Delivery Date Only] >= :d AND [Consignee ID] IS NOT NULL
                                 GROUP BY LTRIM(RTRIM([Consignee ID])), [Consignee City]");
            $st->execute($bind); $cands = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor();
        }
        $det = $tmwDetail(array_column($rows, 'TMWConsigneeID'));
        foreach ($rows as $k => $r) {
            $parts = array_map('trim', explode('·', (string)$r['Notes'])); $street = count($parts) >= 3 ? $parts[2] : '';
            $rows[$k]['street'] = $street; $best = [];
            foreach ($cands as $cd) { $m = rr_match_score((string)$r['ConsigneeName'], $street, (string)$r['Destination'], $cd); if ($m['score'] >= 0.3) $best[] = ['c' => $cd, 'm' => $m]; }
            usort($best, function ($a, $b) { return $b['m']['score'] <=> $a['m']['score'] ?: ((int)$b['c']['Mine'] <=> (int)$a['c']['Mine']); });
            $rows[$k]['best'] = array_slice($best, 0, 4);
        }
    } catch (Throwable $e) { $err = 'The TMW consignees could not be read: ' . safe_err($e); }
}
$nm = 0; $nh = 0; foreach ($rows as $r) { if (!empty($r['TMWConsigneeID'])) $nm++; elseif ($r['best'] && $r['best'][0]['m']['score'] >= 0.8) $nh++; }
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / <a href="' . BASE_URL . '/rates/customer.php?id=' . (int)$cid . '">' . h($c['Name'] ?? 'Account') . '</a> / Match to TMW';
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-rates');
$ctl = '<a class="fs-xb" href="' . h(BASE_URL) . '/rates/customer.php?id=' . (int)$cid . '">Back to account</a><a class="fs-xb" href="' . h(BASE_URL) . '/rates/audit.php?id=' . (int)$cid . '">Contract Audit</a>';
fuel_shell_head('Match to TMW', $ctl, ($c['Name'] ?? '') . ' · ' . $nm . ' of ' . count($rows) . ' lanes matched');
?>
<style>
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; } .fs-xb.pri { background: #2b5d8a; color: #fff; border-color: #2b5d8a; }
.mt-card { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; } .mt-sc { overflow: auto; flex: 1 1 auto; min-height: 0; } .mt-sc thead th { position: sticky; top: 0; z-index: 1; }
.mt-h { display: flex; align-items: center; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; margin: 0 0 4px; flex: none; } .mt-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; } .mt-h .sp { flex: 1; }
.mt-t { width: 100%; border-collapse: collapse; } .mt-t th, .mt-t td { padding: 2px 6px; font-size: 12px; line-height: 18px; vertical-align: middle; border-bottom: 1px solid #edf1f7; white-space: nowrap; } .mt-t th { background: #eef3f9; color: #44506a; text-align: left; padding: 4px 6px; }
.mt-t td.co { max-width: 260px; overflow: hidden; text-overflow: ellipsis; } .mt-t select { font: inherit; font-size: 11.5px; padding: 1px 3px; border: 1px solid var(--line, #e1e6ef); border-radius: 5px; } .mt-t input.idx { width: 90px; font: inherit; font-size: 11.5px; padding: 1px 4px; border: 1px solid var(--line, #e1e6ef); border-radius: 5px; }
.pillx { display: inline-block; padding: 0 7px; border-radius: 9px; font-size: 10.5px; font-weight: 600; background: #e5e7eb; color: #4b5563; } .pillx.hi { background: #dcefe3; color: #245c3a; } .pillx.md { background: #fdf3d8; color: #8a6100; } .pillx.ok { background: #dbe9f9; color: #1d4f82; }
.mt-dim { color: #7b8794; font-weight: 400; } .mt-ok { color: #1f7a4d; font-weight: 600; } .mt-er { color: #b23a2e; font-weight: 600; } .mt-empty { color: #7b8794; font-size: 12px; padding: 8px 4px; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div>
<?php elseif (!$rows): ?><div class="fx-card"><p class="empty">This account's lanes have no company name or street in their notes, so there is nothing to match. This page is for contract lanes that name a plant, such as the Heidelberg ones. Lanes that only have an origin and a destination, like these, are matched to orders by their cities.</p></div>
<?php else: ?>
<div class="fx-card mt-card">
    <div class="mt-h"><span>Contract lane to TMW company <small><?= count($rows) ?> lanes &middot; <?= $nm ?> matched<?= empty($c['TMWCode']) ? ' &middot; no TMW code on the account, so orders from other customers count the same' : '' ?></small></span><span class="sp"></span>
        <?php if ($nh): ?><button type="button" class="fs-xb pri" id="accAll" title="Save every suggested match that fits on both name and street">Accept all strong matches (<?= $nh ?>)</button><?php endif; ?></div>
    <div class="mt-sc"><table class="mt-t"><thead><tr><th>Item</th><th>Contract company</th><th>Street</th><th>City</th><th>TMW company</th><th>Fit</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): $has = !empty($r['TMWConsigneeID']); $b0 = $r['best'] ? $r['best'][0] : null; $sc = $b0 ? $b0['m']['score'] : 0; ?>
        <tr data-id="<?= (int)$r['ItemID'] ?>" data-strong="<?= !$has && $sc >= 0.8 ? '1' : '0' ?>">
            <td><?= h($r['ExtRef']) ?></td><td class="co" title="<?= h($r['ConsigneeName']) ?>"><?= h($r['ConsigneeName']) ?></td><td class="co" title="<?= h($r['street']) ?>"><?= h($r['street']) ?></td><td><?= h($r['Destination']) ?></td>
            <td><select class="pick"><option value="">- none -</option>
<?php foreach ($r['best'] as $o): $cd = $o['c']; $sel = $has ? ((string)$r['TMWConsigneeID'] === (string)$cd['Id']) : ($o === $b0 && $sc >= 0.5); ?>
                <option value="<?= h($cd['Id']) ?>" data-n="<?= h($cd['Name']) ?>" data-s="<?= h($cd['Street']) ?>" data-c="<?= h(trim($cd['City'] . ', ' . $cd['Prov'] . ' ' . $cd['Postal'], ', ')) ?>" data-o="<?= (int)$cd['N'] ?>"<?= $sel ? ' selected' : '' ?>><?= h($cd['Id'] . ' · ' . $cd['Name'] . ' · ' . $cd['Street'] . ', ' . trim($cd['City'] . ', ' . $cd['Prov'] . ' ' . $cd['Postal'], ', ') . ' · ' . (int)$cd['N'] . ' orders' . ((int)$cd['Mine'] > 0 ? ' (this customer ' . (int)$cd['Mine'] . ')' : '')) ?></option>
<?php endforeach; if ($has && !in_array((string)$r['TMWConsigneeID'], array_map(function ($o) { return (string)$o['c']['Id']; }, $r['best']), true)): ?><?php $sd = $det[strtoupper(trim((string)$r['TMWConsigneeID']))] ?? null; ?><option value="<?= h($r['TMWConsigneeID']) ?>" data-n="<?= h($sd['Name'] ?? '') ?>" data-s="<?= h($sd['Street'] ?? '') ?>" data-c="<?= h($sd ? trim($sd['City'] . ', ' . $sd['Prov'] . ' ' . $sd['Postal'], ', ') : '') ?>" data-o="<?= (int)($sd['N'] ?? 0) ?>" selected><?= h($r['TMWConsigneeID'] . ($sd ? ' · ' . $sd['Name'] . ' · ' . $sd['Street'] . ', ' . trim($sd['City'] . ', ' . $sd['Prov'] . ' ' . $sd['Postal'], ', ') . ' · ' . (int)$sd['N'] . ' orders' : '')) ?></option><?php endif; ?>
                </select> <input type="text" class="idx" maxlength="30" placeholder="or TMW ID" title="Type a TMW Consignee ID if the right company is not in the list"></td>
            <td><?php if ($has): ?><span class="pillx ok">Matched</span><?php elseif ($sc >= 0.8): ?><span class="pillx hi">Strong</span><?php elseif ($sc >= 0.5): ?><span class="pillx md">Check</span><?php else: ?><span class="pillx">No match</span><?php endif; ?></td>
            <td><button type="button" class="fs-xb sv">Save</button> <span class="msg"></span></td></tr>
<?php endforeach; ?>
    </tbody></table></div>
</div>
<script>(function () {
  var URL = "<?= h(BASE_URL) ?>/rates/save.php";
  function esc(x) { return String(x == null ? "" : x).replace(/[&<>"]/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]; }); }
  function show(tr, d) { var sel = tr.querySelector(".pick"), o = sel.options[sel.selectedIndex]; if (!o || !o.value || !d) return; o.dataset.n = d.n; o.dataset.s = d.s; o.dataset.c = d.c; o.dataset.o = d.o; o.textContent = o.value + " \u00b7 " + d.n + " \u00b7 " + d.s + ", " + d.c + " \u00b7 " + d.o + " orders"; }
  function details(tr, v) { if (!v) return Promise.resolve(); var sel = tr.querySelector(".pick"), o = sel.querySelector('option[value="' + v.replace(/"/g, "") + '"]');
    if (!o) { o = document.createElement("option"); o.value = v; o.textContent = v; sel.appendChild(o); } sel.value = v; if (o.dataset.n) { show(tr, { n: o.dataset.n, s: o.dataset.s, c: o.dataset.c, o: o.dataset.o }); return Promise.resolve(); }
    return fetch("<?= h(BASE_URL) ?>/rates/match.php?id=<?= (int)$cid ?>&lookup=" + encodeURIComponent(v), { credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.found) show(tr, { n: j.d.Name, s: j.d.Street, c: (j.d.City + ", " + j.d.Prov + " " + (j.d.Postal || "")).trim(), o: j.d.N }); else o.textContent = v + " \u00b7 not found on TMW orders"; }).catch(function () { }); }
  Array.prototype.forEach.call(document.querySelectorAll(".pick"), function (sl) { sl.addEventListener("change", function () { var tr = sl.closest("tr"); tr.querySelector(".idx").value = ""; details(tr, sl.value); }); });
  Array.prototype.forEach.call(document.querySelectorAll(".idx"), function (ix) { ix.addEventListener("change", function () { details(ix.closest("tr"), ix.value.trim() || ix.closest("tr").querySelector(".pick").value); }); });
  function save(tr) { var sel = tr.querySelector(".pick"), ix = tr.querySelector(".idx"), v = (ix.value.trim() || sel.value), m = tr.querySelector(".msg"), fd = new FormData();
    fd.append("action", "lane_tmw_save"); fd.append("item_id", tr.dataset.id); fd.append("tmw_id", v); m.className = "msg"; m.textContent = "";
    return fetch(URL, { method: "POST", body: fd, credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.success) { details(tr, v); m.className = "msg mt-ok"; m.textContent = v ? "Saved" : "Cleared"; var p = tr.querySelector(".pillx"); p.className = "pillx" + (v ? " ok" : ""); p.textContent = v ? "Matched" : "No match"; tr.dataset.strong = "0"; ix.value = ""; }
      else { m.className = "msg mt-er"; m.textContent = (j && j.error) || "Not saved"; } }).catch(function () { m.className = "msg mt-er"; m.textContent = "Not saved"; }); }
  Array.prototype.forEach.call(document.querySelectorAll(".sv"), function (b) { b.addEventListener("click", function () { save(b.closest("tr")); }); });
  var a = document.getElementById("accAll"); if (a) a.addEventListener("click", function () { a.disabled = true; var chain = Promise.resolve();
    Array.prototype.forEach.call(document.querySelectorAll('tr[data-strong="1"]'), function (tr) { if (tr.querySelector(".pick").value) chain = chain.then(function () { return save(tr); }); }); chain.then(function () { a.hidden = true; }); });
})();</script>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
