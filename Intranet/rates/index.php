<?php
/**
 * Customer Rates > Overview (the page the card opens on): where the agreements and rates stand, and what is out of date or missing, so it can be fixed quickly.
 * Read only (report_ro). Tables: dbo.RateCustomer, RateContact, RateSchedule, RateItem (sql/255, 259, 262). The full list is Customers (customers.php).
 */
$pageTitle = 'Customer Rates - Overview';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
$pdo = get_pdo();
$breadcrumb = 'Customer Rates';
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-overview');
$today = date('Y-m-d'); $err = ''; $rows = [];
try {
    $ck = rates_contact_src($pdo);
    $rows = $pdo->query("SELECT c.CustomerID, c.Name, c.RateType, CONVERT(varchar(10), c.EffectiveDate, 23) AS Eff, CONVERT(varchar(10), c.ExpiryDate, 23) AS Exp, CONVERT(varchar(10), c.ExtendedTo, 23) AS Ext,
                                c.IsActive, CONVERT(varchar(10), c.LastUpdated, 23) AS Upd, c.LastUpdatedBy,
                                (SELECT COUNT(*) FROM $ck k WHERE k.AccountID = c.CustomerID) AS Contacts,
                                (SELECT COUNT(*) FROM $ck k WHERE k.AccountID = c.CustomerID AND LTRIM(RTRIM(ISNULL(k.Email, ''))) <> '') AS Emails,
                                (SELECT COUNT(*) FROM dbo.RateSchedule s WHERE s.CustomerID = c.CustomerID) AS Tables
                         FROM dbo.RateCustomer c ORDER BY c.Name")->fetchAll();
    $lr = []; try { foreach ($pdo->query("SELECT s.CustomerID, CONVERT(varchar(10), MAX(t.EffectiveDate), 23) AS LastEff, MAX(CASE WHEN p.Period NOT LIKE '%[^0-9]%' AND LEN(p.Period) = 4 THEN p.Period END) AS LastYear
                                         FROM dbo.RateSchedule s JOIN dbo.RateItem t ON t.ScheduleID = s.ScheduleID LEFT JOIN dbo.RatePrice p ON p.ItemID = t.ItemID GROUP BY s.CustomerID")->fetchAll() as $x) $lr[(int)$x['CustomerID']] = $x; } catch (Throwable $e) { $lr = []; }
} catch (Throwable $e) { $err = 'The customer rate tables could not be read -- have sql/255 to sql/262 been run? ' . safe_err($e); }
$d = function (?string $v) { $t = $v ? strtotime($v) : 0; return $t ? date('M j, Y', $t) : ''; };
$types = rates_types(); $S = ['act' => 0, 'former' => 0, 'expired' => 0, 'soon' => 0, 'issues' => 0];
$exp = []; $rev = []; $iss = []; $rec = []; $yearAgo = date('Y-m-d', strtotime('-1 year'));
foreach ($rows as $r) {
    if (!(int)$r['IsActive']) { $S['former']++; continue; }
    $S['act']++; $id = (int)$r['CustomerID'];
    $end = ($r['Ext'] && (!$r['Exp'] || $r['Ext'] > $r['Exp'])) ? $r['Ext'] : $r['Exp']; $days = rates_days($end);
    $r['End'] = $end; $r['days'] = $days;
    if ($days !== null && $days < 0) { $S['expired']++; $exp[] = $r; } elseif ($days !== null && $days <= 90) { $S['soon']++; $exp[] = $r; }
    $x = $lr[$id] ?? null; $last = $x ? ($x['LastEff'] ?: ($x['LastYear'] ? $x['LastYear'] . '-01-01' : null)) : null;
    if ($x && (!$last || $last < $yearAgo)) { $r['Last'] = $last; $rev[] = $r; }
    $p = [];
    if ((int)$r['Contacts'] === 0) $p[] = 'No contact'; elseif ((int)$r['Emails'] === 0) $p[] = 'No email address';
    if (!$r['Eff'] || !$r['Exp']) $p[] = 'Agreement dates missing';
    if ((int)$r['Tables'] === 0 && in_array($r['RateType'], ['A', 'C', 'D', 'E'], true)) $p[] = 'No rate table';
    if ($r['Upd'] && $r['Upd'] < $yearAgo) $p[] = 'Not updated in over a year';
    foreach ($p as $x) $iss[] = [$r, $x];
    if ($p) $S['issues']++;
    $rec[] = $r;
}
usort($rev, function ($a, $b) { return strcmp((string)($a['Last'] ?? ''), (string)($b['Last'] ?? '')); });
usort($exp, function ($a, $b) { return $a['days'] <=> $b['days']; });
usort($rec, function ($a, $b) { return strcmp((string)$b['Upd'], (string)$a['Upd']); }); $rec = array_slice($rec, 0, 15);
fuel_shell_head('Overview', '<a class="fs-xb" href="' . h(BASE_URL) . '/rates/customer.php">+ New customer</a><a class="fs-xb" href="' . h(BASE_URL) . '/rates/customers.php">All customers</a>');
$cust = function (array $r) { return '<a class="cu" href="' . h(BASE_URL) . '/rates/customer.php?id=' . (int)$r['CustomerID'] . '">' . h($r['Name']) . '</a>'; };
?>
<style>
#ovStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
#ovStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important;}
#ovStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; text-transform:uppercase; overflow:hidden; text-overflow:ellipsis; color:#5b6b7f;} #ovStats .stat .v{font-size:16px !important; font-weight:700; display:block;} #ovStats .stat .v.flag{color:#b23a2e;} #ovStats .stat .v.ok{color:#1f7a4d;}
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; }
.ov-grid { flex: 1 1 auto; min-height: 0; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); grid-template-rows: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; }
.ov-grid > .fx-card { display: flex; flex-direction: column; min-height: 0; overflow: hidden; } .ov-grid.has-open { grid-template-columns: minmax(0, 1fr); grid-template-rows: minmax(0, 1fr); } .ov-grid.has-open > .fx-card:not(.open) { display: none; }
@media (max-width: 1100px) { .ov-grid { grid-template-columns: minmax(0, 1fr); grid-template-rows: none; } }
.ov-h { display: flex; align-items: center; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; min-height: 26px; margin: 0 0 4px; flex: none; } .ov-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; } .ov-h .sp { flex: 1; }
.ov-sc { overflow: auto; flex: 1 1 auto; min-height: 0; } .ov-sc thead th { position: sticky; top: 0; z-index: 1; } .ov-t { width: 100%; } .ov-t th, .ov-t td { white-space: nowrap; padding: 3px 8px; font-size: 12px; line-height: 1.25; } .ov-t th { padding: 5px 8px; }
.ov-t a.cu { color: var(--accent, #2b5d8a); text-decoration: none; font-weight: 600; } .ov-t a.cu:hover { text-decoration: underline; } .ov-dim { color: #7b8794; } .ov-bad { color: #b23a2e; font-weight: 600; } .ov-soon { color: #9a6a00; font-weight: 600; } .ov-ok { color: #1f7a4d; font-weight: 600; } .ov-empty { color: #1f7a4d; font-size: 12px; padding: 8px 4px; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div><?php else: ?>
<div class="stat-bar" id="ovStats">
    <div class="stat" title="Customers that are still active"><span class="k">Active customers</span><span class="v"><?= $S['act'] ?></span></div>
    <div class="stat" title="Active customers whose agreement (or its extension) has expired"><span class="k">Expired</span><span class="v<?= $S['expired'] ? ' flag' : ' ok' ?>"><?= $S['expired'] ?></span></div>
    <div class="stat" title="Active customers whose agreement expires within 90 days"><span class="k">Expiring in 90 days</span><span class="v<?= $S['soon'] ? ' flag' : ' ok' ?>"><?= $S['soon'] ?></span></div>
    <div class="stat" title="Active customers with at least one thing to fix (see Needs attention)"><span class="k">Need attention</span><span class="v<?= $S['issues'] ? ' flag' : ' ok' ?>"><?= $S['issues'] ?></span></div>
    <div class="stat" title="Accounts marked as no longer a customer"><span class="k">Former customers</span><span class="v"><?= $S['former'] ?></span></div>
</div>
<div class="ov-grid" id="ovGrid">
    <div class="fx-card"><div class="ov-h"><span>Expired and expiring soon <small><?= count($exp) ?></small></span><span class="sp"></span><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><?php if (!$exp): ?><div class="ov-empty">Nothing has expired or expires in the next 90 days.</div><?php else: ?><table class="report-table ov-t"><thead><tr><th>Customer</th><th>Type</th><th>Expires</th><th>Days</th></tr></thead><tbody>
<?php foreach ($exp as $r): ?><tr><td><?= $cust($r) ?></td><td><?= h($r['RateType']) ?></td><td><?= h($d($r['End'])) ?><?= $r['Ext'] && $r['End'] === $r['Ext'] ? ' <span class="ov-dim">extended</span>' : '' ?></td><td class="<?= $r['days'] < 0 ? 'ov-bad' : 'ov-soon' ?>"><?= $r['days'] < 0 ? 'expired ' . abs($r['days']) . ' d ago' : $r['days'] . ' d' ?></td></tr><?php endforeach; ?>
        </tbody></table><?php endif; ?></div></div>
    <div class="fx-card"><div class="ov-h"><span>Rates due for review <small><?= count($rev) ?></small></span><span class="sp"></span><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><?php if (!$rev): ?><div class="ov-empty">Every customer has had a rate change in the last 12 months.</div><?php else: ?><table class="report-table ov-t"><thead><tr><th>Customer</th><th>Type</th><th>Latest rate effective</th><th>Agreement expires</th></tr></thead><tbody>
<?php foreach ($rev as $r): ?><tr><td><?= $cust($r) ?></td><td><?= h($r['RateType']) ?></td><td class="<?= $r['Last'] ? 'ov-soon' : 'ov-bad' ?>"><?= $r['Last'] ? h($d($r['Last'])) : 'no date' ?></td><td><?= h($d($r['End'])) ?><?= $r['Ext'] && $r['End'] === $r['Ext'] ? ' <span class="ov-dim">extended</span>' : '' ?></td></tr><?php endforeach; ?>
        </tbody></table><?php endif; ?></div></div>
    <div class="fx-card"><div class="ov-h"><span>Needs attention <small><?= count($iss) ?> items</small></span><span class="sp"></span><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><?php if (!$iss): ?><div class="ov-empty">Nothing to fix. Every active customer has a contact with an email, agreement dates, a rate table and recent updates.</div><?php else: ?><table class="report-table ov-t"><thead><tr><th>Customer</th><th>What to fix</th></tr></thead><tbody>
<?php foreach ($iss as [$r, $x]): ?><tr><td><?= $cust($r) ?></td><td class="ov-bad"><?= h($x) ?></td></tr><?php endforeach; ?>
        </tbody></table><?php endif; ?></div></div>
    <div class="fx-card"><div class="ov-h"><span>Recently updated</span><span class="sp"></span><button type="button" class="fs-xb ov-xb">Expand</button></div>
        <div class="ov-sc"><table class="report-table ov-t"><thead><tr><th>Customer</th><th>Updated</th><th>By</th></tr></thead><tbody>
<?php foreach ($rec as $r): ?><tr><td><?= $cust($r) ?></td><td><?= h($d($r['Upd'])) ?></td><td class="ov-dim"><?= h($r['LastUpdatedBy']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div></div>
</div>
<script>(function () { var g = document.getElementById("ovGrid"); g.addEventListener("click", function (e) { var b = e.target.closest ? e.target.closest(".ov-xb") : null; if (!b) return; var c = b.closest(".fx-card"), on = !c.classList.contains("open"); Array.prototype.forEach.call(g.children, function (k) { k.classList.remove("open"); }); if (on) c.classList.add("open"); g.classList.toggle("has-open", on); b.textContent = "Expand"; if (on) b.textContent = "Collapse"; }); })();</script>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
