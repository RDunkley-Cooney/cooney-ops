<?php
/**
 * Customer Rates > Contacts: every contact on every account in one searchable list. Read only here (report_ro); a contact is added or changed on its customer's page
 * (the Customer link). Tables: dbo.RateContact, RateCustomer (sql/255).
 */
$pageTitle = 'Customer Rates - Contacts';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
$pdo = get_pdo();
$breadcrumb = 'Customer Rates';
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-contacts');
$err = ''; $rows = []; $noContact = 0;
try {
    $ck = rates_contact_src($pdo);
    $rows = $pdo->query("SELECT k.ContactID, k.AccountID AS CustomerID, k.OwnerID, k.IsOwner, o.Name AS OwnerName, k.Name, k.Title, k.Email, k.Phone, k.Mobile, k.IsPrimary, k.Notes, c.Name AS Cust, c.TMWCode, c.RateType, c.IsActive
                         FROM $ck k JOIN dbo.RateCustomer c ON c.CustomerID = k.AccountID JOIN dbo.RateCustomer o ON o.CustomerID = k.OwnerID ORDER BY c.Name, k.IsPrimary DESC, k.SortOrder, k.ContactID")->fetchAll();
    $noContact = (int)$pdo->query("SELECT COUNT(*) FROM dbo.RateCustomer c WHERE c.IsActive = 1 AND NOT EXISTS (SELECT 1 FROM $ck k WHERE k.AccountID = c.CustomerID)")->fetchColumn();
} catch (Throwable $e) { $err = 'The contacts could not be read -- has sql/255_Create-CustomerRates.sql been run? ' . safe_err($e); }
$T = ['all' => 0, 'act' => 0, 'former' => 0, 'noemail' => 0, 'nophone' => 0];
foreach ($rows as $r) {
    $T['all']++;
    if (!(int)$r['IsActive']) { $T['former']++; continue; }
    $T['act']++;
    if (trim((string)$r['Email']) === '') $T['noemail']++;
    if (trim((string)$r['Phone']) === '' && trim((string)$r['Mobile']) === '') $T['nophone']++;
}
$types = rates_types();
ob_start(); ?>
<div class="dbx-ctl">
    <input type="search" id="ctQ" class="rt-q" placeholder="Search name, email, phone or customer&hellip;" style="width:270px">
    <select id="ctStatus" class="month-select" title="Show"><option value="act">Active customers</option><option value="former">Former customers</option><option value="">All</option></select>
    <select id="ctType" class="month-select" title="Rate type"><option value="">All rate types</option><?php foreach ($types as $k => $v): ?><option value="<?= $k ?>"><?= h($k . ' - ' . $v) ?></option><?php endforeach; ?></select>
    <a class="fs-xb" id="ctClear" href="#" hidden>Clear filters</a>
</div>
<?php $ctl = ob_get_clean();
fuel_shell_head('Contacts', $ctl);
?>
<style>
.dbx-ctl input.rt-q { height: 26px; box-sizing: border-box; font: inherit; font-size: 12px; padding: 2px 8px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; color: #1d2b3f; } .dbx-ctl input.rt-q::placeholder { color: #8b97a9; } .dbx-ctl input.rt-q:focus { outline: 2px solid #9db8d8; outline-offset: 0; }
#ctStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
#ctStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important; cursor:pointer;}
#ctStats .stat:hover{background:#f1f5fb !important;} #ctStats .stat.on{border-top-color:#2b5d8a !important; background:#e4eefb !important;}
#ctStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; text-transform:uppercase; overflow:hidden; text-overflow:ellipsis; color:#5b6b7f;} #ctStats .stat .v{font-size:16px !important; font-weight:700; display:block;} #ctStats .stat .v.flag{color:#b23a2e;}
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; } .fs-xb[hidden] { display: none; }
.rt-h { display: flex; align-items: center; justify-content: space-between; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; min-height: 26px; margin: 0 0 4px; } .rt-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; margin-left: 6px; }
.rt-sc { overflow: auto; flex: 1 1 auto; min-height: 0; } .rt-sc thead th { position: sticky; top: 0; z-index: 1; cursor: pointer; user-select: none; }
#ctTbl { width: 100%; } #ctTbl th, #ctTbl td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; font-size: 12px; } #ctTbl th { padding: 5px 8px; }
#ctTbl th.s-asc::after { content: " \25B2"; font-size: 9px; } #ctTbl th.s-desc::after { content: " \25BC"; font-size: 9px; }
#ctTbl td a { color: var(--accent, #2b5d8a); text-decoration: none; } #ctTbl td a.cu { font-weight: 600; } #ctTbl td a:hover { text-decoration: underline; }
#ctTbl tr.former td { color: #7b8794; } .rt-dim { color: #7b8794; font-weight: 400; } .rt-pri { color: #1f7a4d; font-weight: 600; }
#ctTbl td.nt { max-width: 280px; overflow: hidden; text-overflow: ellipsis; }
.fx-stack > .fx-card.rt-main { flex: 1 1 auto; display: flex; flex-direction: column; min-height: 0; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div><?php else: ?>
<div class="stat-bar" id="ctStats">
    <div class="stat" data-f="" title="Contacts on active customers"><span class="k">Contacts (active)</span><span class="v"><?= $T['act'] ?></span></div>
    <div class="stat" data-f="noemail" title="Contacts on active customers with no email address"><span class="k">No email</span><span class="v<?= $T['noemail'] ? ' flag' : '' ?>"><?= $T['noemail'] ?></span></div>
    <div class="stat" data-f="nophone" title="Contacts on active customers with neither a phone nor a mobile number"><span class="k">No phone</span><span class="v<?= $T['nophone'] ? ' flag' : '' ?>"><?= $T['nophone'] ?></span></div>
    <div class="stat" data-f="" data-nolink="1" title="Active customers that have no contact at all. Open Customers to find and fix them."><span class="k">Customers with no contact</span><span class="v<?= $noContact ? ' flag' : '' ?>"><?= $noContact ?></span></div>
    <div class="stat" data-f="former" title="Contacts on accounts marked as no longer a customer"><span class="k">On former customers</span><span class="v"><?= $T['former'] ?></span></div>
</div>
<div class="fx-card rt-main">
    <div class="rt-h"><span>Contacts <small id="ctCount"></small></span></div>
    <div class="rt-sc"><table class="report-table" id="ctTbl"><thead><tr>
        <th>Contact</th><th>Title</th><th>Email</th><th>Phone</th><th>Mobile</th><th>Customer</th><th>TMW code</th><th>Type</th><th>Notes</th></tr></thead><tbody>
<?php foreach ($rows as $r): $act = (int)$r['IsActive'];
    $q = strtolower($r['Name'] . ' ' . $r['Title'] . ' ' . $r['Email'] . ' ' . $r['Phone'] . ' ' . $r['Mobile'] . ' ' . $r['Cust'] . ' ' . $r['TMWCode'] . ' ' . $r['Notes']); ?>
    <tr class="<?= $act ? '' : 'former' ?>" data-act="<?= $act ?>" data-type="<?= h($r['RateType']) ?>" data-ne="<?= trim((string)$r['Email']) === '' ? 1 : 0 ?>" data-np="<?= (trim((string)$r['Phone']) === '' && trim((string)$r['Mobile']) === '') ? 1 : 0 ?>" data-q="<?= h($q) ?>">
        <td data-v="<?= h(strtolower((string)$r['Name'])) ?>"><?= h($r['Name']) ?><?= (int)$r['IsOwner'] ? '' : ' <span class="rt-dim" title="Shared from ' . h($r['OwnerName']) . '">shared</span>' ?><?= (int)$r['IsPrimary'] ? ' <span class="rt-pri" title="Primary contact for this account">&#9733;</span>' : '' ?></td>
        <td><?= h($r['Title']) ?></td>
        <td><?php if (trim((string)$r['Email']) !== ''): ?><a href="mailto:<?= h($r['Email']) ?>"><?= h($r['Email']) ?></a><?php endif; ?></td>
        <td><?php if (trim((string)$r['Phone']) !== ''): ?><a href="tel:<?= h(preg_replace('/[^0-9+]/', '', (string)$r['Phone'])) ?>"><?= h($r['Phone']) ?></a><?php endif; ?></td>
        <td><?php if (trim((string)$r['Mobile']) !== ''): ?><a href="tel:<?= h(preg_replace('/[^0-9+]/', '', (string)$r['Mobile'])) ?>"><?= h($r['Mobile']) ?></a><?php endif; ?></td>
        <td data-v="<?= h(strtolower($r['Cust'])) ?>"><a class="cu" href="<?= h(BASE_URL) ?>/rates/customer.php?id=<?= (int)$r['CustomerID'] ?>"><?= h($r['Cust']) ?></a><?= $act ? '' : ' <span class="rt-dim">former</span>' ?></td>
        <td><?= h($r['TMWCode']) ?></td>
        <td title="<?= h($types[$r['RateType']] ?? '') ?>"><?= h($r['RateType']) ?></td>
        <td class="nt" title="<?= h($r['Notes']) ?>"><?= h($r['Notes']) ?></td>
    </tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="9" class="empty">No contacts yet. Add them on a customer's page.</td></tr><?php endif; ?>
    </tbody></table></div>
</div>
<script>
(function () {
  var q = document.getElementById("ctQ"), sSel = document.getElementById("ctStatus"), tSel = document.getElementById("ctType"), clr = document.getElementById("ctClear"), tb = document.querySelector("#ctTbl tbody"), cnt = document.getElementById("ctCount");
  var pills = Array.prototype.slice.call(document.querySelectorAll("#ctStats .stat")), pill = "";
  function apply() {
    var term = q.value.trim().toLowerCase(), st = sSel.value, ty = tSel.value, n = 0, tot = 0;
    Array.prototype.forEach.call(tb.querySelectorAll("tr[data-act]"), function (r) {
      tot++; var act = r.dataset.act === "1", ok = true;
      if (st === "act" && !act) ok = false; if (st === "former" && act) ok = false;
      if (ty && r.dataset.type !== ty) ok = false;
      if (term && r.dataset.q.indexOf(term) < 0) ok = false;
      if (pill === "noemail" && !(act && r.dataset.ne === "1")) ok = false;
      if (pill === "nophone" && !(act && r.dataset.np === "1")) ok = false;
      if (pill === "former" && act) ok = false;
      r.hidden = !ok; if (ok) n++;
    });
    cnt.textContent = n + " of " + tot;
    pills.forEach(function (p) { p.classList.toggle("on", p.dataset.f === pill && pill !== ""); });
    clr.hidden = !(term || ty || pill || st !== "act");
  }
  pills.forEach(function (p) { p.addEventListener("click", function () {
    if (p.dataset.nolink) { window.location = "<?= h(BASE_URL) ?>/rates/customers.php"; return; }
    var f = p.dataset.f; pill = (pill === f) ? "" : f; if (f === "former") sSel.value = pill ? "" : "act"; else if (pill) sSel.value = "act"; apply(); }); });
  q.addEventListener("input", apply); sSel.addEventListener("change", function () { pill = ""; apply(); }); tSel.addEventListener("change", apply);
  clr.addEventListener("click", function (e) { e.preventDefault(); q.value = ""; sSel.value = "act"; tSel.value = ""; pill = ""; apply(); });
  Array.prototype.forEach.call(document.querySelectorAll("#ctTbl thead th"), function (th, ci) { th.addEventListener("click", function () {
    var asc = !th.classList.contains("s-asc"); Array.prototype.forEach.call(th.parentNode.children, function (x) { x.classList.remove("s-asc", "s-desc"); }); th.classList.add(asc ? "s-asc" : "s-desc");
    var rs = Array.prototype.slice.call(tb.querySelectorAll("tr[data-act]"));
    function val(r) { var c = r.children[ci], v = c.getAttribute("data-v"); return (v !== null ? v : c.textContent).trim().toLowerCase(); }
    rs.sort(function (a, b) { var x = val(a), y = val(b); var c = x < y ? -1 : x > y ? 1 : 0; return asc ? c : -c; });
    rs.forEach(function (r) { tb.appendChild(r); }); }); });
  apply();
})();
</script>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
