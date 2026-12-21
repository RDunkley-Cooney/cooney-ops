<?php
/**
 * Customer Rates > Customers (customers.php; the Overview is index.php): every account (customer, or 3rd party carrier) with its contract dates, whether it is still a customer, whether its rates are held for next year,
 * its primary contact and when it was last updated. Read only here (report_ro); changes are made on customer.php. Tables: dbo.RateCustomer, RateContact (sql/255).
 */
$pageTitle = 'Customer Rates - Customers';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
$pdo = get_pdo();
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / Customers';
require __DIR__ . '/../includes/header.php';
rates_shell_start();
$err = ''; $rows = [];
$nextY = (int)date('Y') + 1; $today = date('Y-m-d');
$ck = rates_contact_src($pdo);
try {
    $rows = $pdo->query("SELECT c.CustomerID, c.Name, c.TMWCode, c.RateType, CONVERT(varchar(10), c.EffectiveDate, 23) AS Eff, CONVERT(varchar(10), c.ExpiryDate, 23) AS Exp, CONVERT(varchar(10), c.ExtendedTo, 23) AS Ext, c.IsActive, CONVERT(varchar(10), c.InactiveDate, 23) AS InDate,
                                CONVERT(varchar(16), c.LastUpdated, 120) AS Upd, c.LastUpdatedBy,
                                (SELECT TOP (1) ISNULL(k.Name, ISNULL(k.Email, k.Phone)) FROM $ck k WHERE k.AccountID = c.CustomerID ORDER BY k.IsPrimary DESC, k.SortOrder, k.ContactID) AS Contact,
                                (SELECT COUNT(*) FROM $ck k WHERE k.AccountID = c.CustomerID) AS Contacts
                         FROM dbo.RateCustomer c ORDER BY c.Name")->fetchAll();
} catch (Throwable $e) { $err = 'The customer rate tables could not be read -- has sql/255_Create-CustomerRates.sql been run? ' . safe_err($e); }
$T = ['all' => 0, 'act' => 0, 'former' => 0, 'expired' => 0, 'soon' => 0];
foreach ($rows as &$r) {
    $r['End'] = ($r['Ext'] && (!$r['Exp'] || $r['Ext'] > $r['Exp'])) ? $r['Ext'] : $r['Exp']; $r['days'] = rates_days($r['End']);
    $T['all']++;
    if (!(int)$r['IsActive']) { $T['former']++; continue; }
    $T['act']++;
    if ($r['days'] !== null && $r['days'] < 0) $T['expired']++; elseif ($r['days'] !== null && $r['days'] <= 90) $T['soon']++;
}
unset($r);
$types = rates_types();
$d = function (?string $v) { $t = $v ? strtotime($v) : 0; return $t ? date('M j, Y', $t) : ''; };
ob_start(); ?>
<div class="dbx-ctl">
    <input type="search" id="rtQ" class="rt-q" placeholder="Search customer, TMW code or contact&hellip;" style="width:250px">
    <select id="rtStatus" class="month-select" title="Show"><option value="act">Active customers</option><option value="former">Former customers</option><option value="">All</option></select>
    <select id="rtType" class="month-select" title="Rate type"><option value="">All rate types</option><?php foreach ($types as $k => $v): ?><option value="<?= $k ?>"><?= h($k . ' - ' . $v) ?></option><?php endforeach; ?></select>
    <a class="fs-xb" id="rtClear" href="#" hidden>Clear filters</a>
    <a class="fs-xb rt-add" href="<?= h(BASE_URL) ?>/rates/customer.php?new=1">+ Add customer</a>
</div>
<?php $ctl = ob_get_clean();
fuel_shell_head('Customers', $ctl);
?>
<style>
.dbx-ctl input.rt-q { height: 26px; box-sizing: border-box; font: inherit; font-size: 12px; padding: 2px 8px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; color: #1d2b3f; } .dbx-ctl input.rt-q::placeholder { color: #8b97a9; } .dbx-ctl input.rt-q:focus { outline: 2px solid #9db8d8; outline-offset: 0; }
#rtStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
#rtStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important; cursor:pointer;}
#rtStats .stat:hover{background:#f1f5fb !important;} #rtStats .stat.on{border-top-color:#2b5d8a !important; background:#e4eefb !important;}
#rtStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; text-transform:uppercase; overflow:hidden; text-overflow:ellipsis; color:#5b6b7f;} #rtStats .stat .v{font-size:16px !important; font-weight:700; display:block;} #rtStats .stat .v.flag{color:#b23a2e;}
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; } .fs-xb[hidden] { display: none; }
.rt-add { background: var(--accent, #2b5d8a); color: #fff; border-color: var(--accent, #2b5d8a); } .rt-add:hover { background: #244f77; }
.rt-h { display: flex; align-items: center; justify-content: space-between; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; min-height: 26px; margin: 0 0 4px; } .rt-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; margin-left: 6px; }
.rt-sc { overflow: auto; flex: 1 1 auto; min-height: 0; } .rt-sc thead th { position: sticky; top: 0; z-index: 1; cursor: pointer; user-select: none; }
#rtTbl { width: 100%; } #rtTbl th, #rtTbl td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; font-size: 12px; } #rtTbl th { padding: 5px 8px; }
#rtTbl th.s-asc::after { content: " \25B2"; font-size: 9px; } #rtTbl th.s-desc::after { content: " \25BC"; font-size: 9px; }
#rtTbl td a { color: var(--accent, #2b5d8a); font-weight: 600; text-decoration: none; } #rtTbl td a:hover { text-decoration: underline; }
#rtTbl tr.former td { color: #7b8794; } .rt-bad { color: #b23a2e; font-weight: 600; } .rt-warn { color: #9a6a00; font-weight: 600; } .rt-ok { color: #1f7a4d; font-weight: 600; } .rt-dim { color: #7b8794; font-weight: 400; }
.fx-stack > .fx-card.rt-main { flex: 1 1 auto; display: flex; flex-direction: column; min-height: 0; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div><?php else: ?>
<div class="stat-bar" id="rtStats">
    <div class="stat" data-f="" title="Every active customer"><span class="k">Active customers</span><span class="v"><?= $T['act'] ?></span></div>
    <div class="stat" data-f="soon" title="Active accounts whose agreement ends within 90 days"><span class="k">Expiring in 90 days</span><span class="v<?= $T['soon'] ? ' flag' : '' ?>"><?= $T['soon'] ?></span></div>
    <div class="stat" data-f="expired" title="Active accounts whose agreement end date has passed"><span class="k">Expired</span><span class="v<?= $T['expired'] ? ' flag' : '' ?>"><?= $T['expired'] ?></span></div>
    <div class="stat" data-f="former" title="Accounts marked as no longer a customer"><span class="k">Former customers</span><span class="v"><?= $T['former'] ?></span></div>
</div>
<div class="fx-card rt-main">
    <div class="rt-h"><span>Customers <small id="rtCount"></small></span></div>
    <div class="rt-sc"><table class="report-table" id="rtTbl"><thead><tr>
        <th>Customer</th><th>Type</th><th>Agreement from</th><th>Expires</th><th>Status</th><th>Primary contact</th><th>Last updated</th></tr></thead><tbody>
<?php foreach ($rows as $r): $dy = $r['days']; $act = (int)$r['IsActive'];
    $q = strtolower($r['Name'] . ' ' . $r['TMWCode'] . ' ' . $r['Contact']); ?>
    <tr class="<?= $act ? '' : 'former' ?>" data-act="<?= $act ?>" data-type="<?= h($r['RateType']) ?>" data-days="<?= $dy === null ? '' : $dy ?>" data-q="<?= h($q) ?>">
        <td data-v="<?= h(strtolower($r['Name'])) ?>"><a href="<?= h(BASE_URL) ?>/rates/customer.php?id=<?= (int)$r['CustomerID'] ?>"><?= h($r['Name']) ?></a></td>
        <td title="<?= h($types[$r['RateType']] ?? '') ?>"><?= h($r['RateType']) ?></td>
        <td data-v="<?= h($r['Eff']) ?>"><?= h($d($r['Eff'])) ?></td>
        <td data-v="<?= h($r['End'] ?: '9999-99-99') ?>"><?php if (!$r['End']): ?><span class="rt-dim">No end date</span><?php else: ?><?= h($d($r['End'])) ?> <span class="<?= !$act ? 'rt-dim' : ($dy < 0 ? 'rt-bad' : ($dy <= 90 ? 'rt-warn' : 'rt-dim')) ?>"><?= $dy < 0 ? 'expired ' . abs($dy) . ' d ago' : ($dy === 0 ? 'today' : 'in ' . $dy . ' d') ?></span><?= ($r['Ext'] && $r['Ext'] > $r['Exp']) ? ' <span class="rt-dim" title="Agreement expired ' . h($d($r['Exp'])) . ', extended to ' . h($d($r['Ext'])) . '">extended</span>' : '' ?><?php endif; ?></td>
        <td><?= $act ? 'Active' : 'Former' . ($r['InDate'] ? ' <span class="rt-dim">' . h($d($r['InDate'])) . '</span>' : '') ?></td>
        <td><?= h($r['Contact']) ?><?= (int)$r['Contacts'] > 1 ? ' <span class="rt-dim">+' . ((int)$r['Contacts'] - 1) . '</span>' : '' ?></td>
        <td data-v="<?= h($r['Upd']) ?>"><?= h($d($r['Upd'])) ?><?= $r['LastUpdatedBy'] ? ' <span class="rt-dim">' . h($r['LastUpdatedBy']) . '</span>' : '' ?></td>
    </tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="8" class="empty">No customers yet. Add one, or load the rates workbook.</td></tr><?php endif; ?>
    </tbody></table></div>
</div>
<script>
(function () {
  var q = document.getElementById("rtQ"), sSel = document.getElementById("rtStatus"), tSel = document.getElementById("rtType"), clr = document.getElementById("rtClear"), tb = document.querySelector("#rtTbl tbody"), cnt = document.getElementById("rtCount");
  var pills = Array.prototype.slice.call(document.querySelectorAll("#rtStats .stat")), pill = "";
  function apply() {
    var term = q.value.trim().toLowerCase(), st = sSel.value, ty = tSel.value, n = 0, tot = 0;
    Array.prototype.forEach.call(tb.querySelectorAll("tr[data-act]"), function (r) {
      tot++; var act = r.dataset.act === "1", d = r.dataset.days === "" ? null : parseInt(r.dataset.days, 10), ok = true;
      if (st === "act" && !act) ok = false; if (st === "former" && act) ok = false;
      if (ty && r.dataset.type !== ty) ok = false;
      if (term && r.dataset.q.indexOf(term) < 0) ok = false;
      if (pill === "soon" && !(act && d !== null && d >= 0 && d <= 90)) ok = false;
      if (pill === "expired" && !(act && d !== null && d < 0)) ok = false;
      if (pill === "former" && act) ok = false;
      r.hidden = !ok; if (ok) n++;
    });
    cnt.textContent = n + " of " + tot;
    pills.forEach(function (p) { p.classList.toggle("on", p.dataset.f === pill && pill !== ""); });
    clr.hidden = !(term || ty || pill || st !== "act");
  }
  pills.forEach(function (p) { p.addEventListener("click", function () {
    var f = p.dataset.f; pill = (pill === f) ? "" : f; if (f === "former") sSel.value = pill ? "" : "act"; else if (pill) sSel.value = "act"; apply(); }); });
  q.addEventListener("input", apply); sSel.addEventListener("change", function () { pill = ""; apply(); }); tSel.addEventListener("change", apply);
  clr.addEventListener("click", function (e) { e.preventDefault(); q.value = ""; sSel.value = "act"; tSel.value = ""; pill = ""; apply(); });
  Array.prototype.forEach.call(document.querySelectorAll("#rtTbl thead th"), function (th, ci) { th.addEventListener("click", function () {
    var asc = !th.classList.contains("s-asc"); Array.prototype.forEach.call(th.parentNode.children, function (x) { x.classList.remove("s-asc", "s-desc"); }); th.classList.add(asc ? "s-asc" : "s-desc");
    var rs = Array.prototype.slice.call(tb.querySelectorAll("tr[data-act]"));
    function val(r) { var c = r.children[ci], v = c.getAttribute("data-v"); return (v !== null ? v : c.textContent).trim().toLowerCase(); }
    rs.sort(function (a, b) { var x = val(a), y = val(b), nx = parseFloat(x), ny = parseFloat(y); var c = (!isNaN(nx) && !isNaN(ny) && /^[-\d.]+$/.test(x) && /^[-\d.]+$/.test(y)) ? nx - ny : (x < y ? -1 : x > y ? 1 : 0); return asc ? c : -c; });
    rs.forEach(function (r) { tb.appendChild(r); }); }); });
  apply();
})();
</script>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
