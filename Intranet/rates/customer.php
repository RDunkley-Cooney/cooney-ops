<?php
/**
 * Customer Rates > one account: the account itself (agreement dates, extended to, still a customer), any number of contacts, its rate schedules (lane rates, mileage tariffs)
 * and the agreement terms. Reads with report_ro; every change goes through save.php (fuel_editor, sql/255) as the page is edited. ?new=1 starts a new account.
 */
$pageTitle = 'Customer Rates';
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
$pdo = get_pdo();
$cid = (int)($_GET['id'] ?? 0); $isNew = !$cid;
if ($cid && isset($_GET['lanesum'])) {   // the Lane summary for ONE rate lane (click a lane in the rate table): that lane's completed loads by year
    header('Content-Type: application/json; charset=utf-8');
    try {
        $tm = $pdo->prepare("SELECT TMWCode FROM dbo.RateCustomer WHERE CustomerID = :c"); $tm->execute([':c' => $cid]); $codes = rates_codes((string)$tm->fetchColumn()); $tm->closeCursor();
        if (!$codes) throw new Exception('This account has no TMW account code.');
        $bx = false; $cx = false; try { $bx = (bool)$pdo->query("SELECT COL_LENGTH('dbo.RateItem', 'BackupOrigin')")->fetchColumn(); $cx = (bool)$pdo->query("SELECT COL_LENGTH('dbo.RateItem', 'TMWConsigneeID')")->fetchColumn(); } catch (Throwable $e) { }
        $it = $pdo->prepare("SELECT t.Origin, t.Destination" . ($bx ? ", t.BackupOrigin" : ", NULL AS BackupOrigin") . ($cx ? ", t.TMWConsigneeID" : ", NULL AS TMWConsigneeID") . " FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE t.ItemID = :i AND s.CustomerID = :c"); $it->execute([':i' => (int)$_GET['lanesum'], ':c' => $cid]); $ln = $it->fetch(); $it->closeCursor();
        if (!$ln) throw new Exception('That lane was not found.');
        $cp = function ($v) { $v = trim((string)$v); $p = strrpos($v, ','); return $p === false ? [$v, ''] : [trim(substr($v, 0, $p)), trim(substr($v, $p + 1))]; };
        [$inT, $bT] = rates_in($codes, 't'); $bind = $bT + [':y0' => (int)date('Y') - 3]; $w = [];
        $sh = []; foreach (array_filter([$ln['Origin'], $ln['BackupOrigin']], function ($x) { return trim((string)$x) !== ''; }) as $k => $og) { [$oc, $op] = $cp($og); $sh[] = "(LTRIM(RTRIM(o.[Shipper City])) = :oc$k AND (:opa$k = '' OR LTRIM(RTRIM(o.[Shipper Province])) = :opb$k))"; $bind[":oc$k"] = $oc; $bind[":opa$k"] = $op; $bind[":opb$k"] = $op; }
        if ($sh) $w[] = '(' . implode(' OR ', $sh) . ')';
        $by = '';
        if (trim((string)$ln['TMWConsigneeID']) !== '') { $w[] = "o.[Consignee ID] = :cn"; $bind[':cn'] = trim((string)$ln['TMWConsigneeID']); $by = 'TMW ' . trim((string)$ln['TMWConsigneeID']); }
        else { [$dc, $dp] = $cp($ln['Destination']); $w[] = "(LTRIM(RTRIM(o.[Consignee City])) = :dc AND (:dpa = '' OR LTRIM(RTRIM(o.[Consignee Province])) = :dpb))"; $bind[':dc'] = $dc; $bind[':dpa'] = $dp; $bind[':dpb'] = $dp; $by = 'destination city'; }
        $st = $pdo->prepare("SELECT o.[Year] AS Y, COUNT(*) AS Orders, SUM(CAST(ISNULL(o.[Billed Miles], 0) AS float)) AS Billed, SUM(CAST(ISNULL(o.[Total Weight], 0) AS float)) AS Wt,
                    SUM(CAST(ISNULL(o.[Line Haul Revenue], 0) AS float)) AS LH, SUM(CAST(ISNULL(o.[Fuel Surcharge], 0) AS float)) AS Fu, SUM(CAST(ISNULL(a.s, 0) AS float)) AS Ac, SUM(CAST(ISNULL(l.m, 0) AS float)) AS Leg
                FROM [DBA].[dbo].[OrdersReporting] o
                OUTER APPLY (SELECT SUM(x.[Amount]) AS s FROM [DBA].[dbo].[OrderAccessorials] x WHERE x.[Order Number] = o.[Order Number] AND x.[Category] = 'Accessorial') a
                OUTER APPLY (SELECT SUM(ISNULL(g.[Loaded Miles], 0) + ISNULL(g.[Empty Miles], 0)) AS m FROM [DBA].[dbo].[OrderLegs] g WHERE g.[Order Number] = o.[Order Number]) l
                WHERE o.[Bill To ID] IN $inT AND o.[Order Status] = 'CMP' AND o.[Year] >= :y0 AND " . implode(' AND ', $w) . "
                GROUP BY o.[Year] ORDER BY o.[Year] DESC");
        $st->execute($bind); $rows = [];
        foreach ($st->fetchAll() as $r) $rows[] = ['y' => (int)$r['Y'], 'n' => (int)$r['Orders'], 'b' => (float)$r['Billed'], 'l' => (float)$r['Leg'], 'w' => (float)$r['Wt'], 'h' => (float)$r['LH'], 'f' => (float)$r['Fu'], 'a' => (float)$r['Ac']];
        echo json_encode(['success' => true, 'lane' => trim((string)$ln['Origin']) . ' → ' . trim((string)$ln['Destination']), 'by' => $by, 'backup' => trim((string)$ln['BackupOrigin']), 'rows' => $rows]);
    } catch (Throwable $e) { echo json_encode(['success' => false, 'error' => safe_err($e)]); }
    exit;
}
$err = ''; $c = null; $linkX = false; $shareOut = []; $allAcct = []; $contacts = []; $sched = []; $terms = []; $stats = []; $docN = 0; $rulesN = 0; $laneX = false; $tmwX = false; $unitX = false;
if (!$isNew) {
    try {
        $st = $pdo->prepare("SELECT CustomerID, Name, TMWCode, RateType, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, CONVERT(varchar(10), ExpiryDate, 23) AS Exp, CONVERT(varchar(10), ExtendedTo, 23) AS Ext, IsActive, CONVERT(varchar(10), InactiveDate, 23) AS InDate, InactiveReason,
                                    Notes, CONVERT(varchar(16), LastUpdated, 120) AS Upd, LastUpdatedBy, CONVERT(varchar(10), CreatedAt, 23) AS Created, CreatedBy
                             FROM dbo.RateCustomer WHERE CustomerID = :c"); $st->execute([':c' => $cid]); $c = $st->fetch();
        if (!$c) $err = 'That account was not found.';
        else {
            $st = $pdo->prepare("SELECT ContactID, Name, Title, Email, Phone, Mobile, IsPrimary, Notes, OwnerID, IsOwner FROM " . rates_contact_src($pdo) . " k WHERE AccountID = :c ORDER BY IsPrimary DESC, SortOrder, ContactID"); $st->execute([':c' => $cid]); $contacts = $st->fetchAll();
            try {   // sharing contacts between accounts (sql/272): who each contact is shared with, who owns the ones shared in, and the accounts it could be shared with
                $linkX = (bool)$pdo->query("SELECT OBJECT_ID('dbo.RateContactLink')")->fetchColumn();
                if ($linkX) {
                    $st = $pdo->prepare("SELECT l.ContactID, l.CustomerID, c2.Name FROM dbo.RateContactLink l JOIN dbo.RateContact k ON k.ContactID = l.ContactID JOIN dbo.RateCustomer c2 ON c2.CustomerID = l.CustomerID WHERE k.CustomerID = :c ORDER BY c2.Name"); $st->execute([':c' => $cid]);
                    foreach ($st->fetchAll() as $r) $shareOut[(int)$r['ContactID']][] = ['id' => (int)$r['CustomerID'], 'name' => $r['Name']];
                    $st = $pdo->query("SELECT CustomerID, Name, IsActive FROM dbo.RateCustomer ORDER BY IsActive DESC, Name"); foreach ($st->fetchAll() as $r) { $allAcct[(int)$r['CustomerID']] = $r['Name']; }
                }
            } catch (Throwable $e) { $linkX = false; }
            $st = $pdo->prepare("SELECT TermID, TermText FROM dbo.RateTerm WHERE CustomerID = :c ORDER BY SortOrder, TermID"); $st->execute([':c' => $cid]); $terms = $st->fetchAll();
            try { require_once __DIR__ . '/rules_lib.php'; $haveR = []; $hq = $pdo->prepare("SELECT RuleCode, Title FROM dbo.RateRuleItem WHERE CustomerID = :c"); $hq->execute([':c' => $cid]); $haveT = []; foreach ($hq->fetchAll(PDO::FETCH_ASSOC) as $hc) { $haveR[$hc['RuleCode']] = true; $haveT[] = strtolower((string)$hc['Title']); }
                foreach (rr_terms_rules(array_map(function ($x) { return trim((string)$x['TermText']); }, $terms), [], $haveT) as $dr) $auRead[$dr['clause']] = (isset($auRead[$dr['clause']]) ? $auRead[$dr['clause']] . ' · ' : (isset($haveR[$dr['code']]) ? 'The audit uses the contract rule for this, not the clause: ' : 'Audit reads: ')) . $dr['text']; } catch (Throwable $e) { }
            try { $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.RateRuleItem WHERE CustomerID = :c"); $st->execute([':c' => $cid]); $rulesN = (int)$st->fetchColumn(); $st->closeCursor(); } catch (Throwable $e) { $rulesN = 0; }   // sql/266 not run yet: no links
            try { $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.RateDocument WHERE CustomerID = :c AND IsCurrent = 1"); $st->execute([':c' => $cid]); $docN = (int)$st->fetchColumn(); } catch (Throwable $e) { $docN = 0; }   // sql/265 not run yet: no count
            // lane summary: this customer's completed orders (Bill To ID = its TMW code) by year and lane, from the Orders data the Customer Summary uses
            if (!empty($c['TMWCode'])) { try {
                [$inT, $bT] = rates_in(rates_codes($c['TMWCode']), 't');
                $st = $pdo->prepare("SELECT o.[Year] AS Y, o.[Shipper City] AS OC, o.[Shipper Province] AS OP, o.[Consignee City] AS DC, o.[Consignee Province] AS DP, COUNT(*) AS Orders, SUM(CAST(ISNULL(o.[Billed Miles], 0) AS float)) AS Billed, SUM(CAST(ISNULL(o.[Total Weight], 0) AS float)) AS Wt,
                        SUM(CAST(ISNULL(o.[Line Haul Revenue], 0) AS float)) AS LH, SUM(CAST(ISNULL(o.[Fuel Surcharge], 0) AS float)) AS Fu, SUM(CAST(ISNULL(a.s, 0) AS float)) AS Ac, SUM(CAST(ISNULL(l.m, 0) AS float)) AS Leg
                    FROM [DBA].[dbo].[OrdersReporting] o
                    OUTER APPLY (SELECT SUM(x.[Amount]) AS s FROM [DBA].[dbo].[OrderAccessorials] x WHERE x.[Order Number] = o.[Order Number] AND x.[Category] = 'Accessorial') a
                    OUTER APPLY (SELECT SUM(ISNULL(g.[Loaded Miles], 0) + ISNULL(g.[Empty Miles], 0)) AS m FROM [DBA].[dbo].[OrderLegs] g WHERE g.[Order Number] = o.[Order Number]) l
                    WHERE o.[Bill To ID] IN $inT AND o.[Order Status] = 'CMP' AND o.[Year] >= :y0
                    GROUP BY o.[Year], o.[Shipper City], o.[Shipper Province], o.[Consignee City], o.[Consignee Province] ORDER BY o.[Year] DESC, SUM(CAST(ISNULL(o.[Line Haul Revenue], 0) AS float)) DESC");
                $st->execute($bT + [':y0' => (int)date('Y') - 3]);
                $nice = function ($city, $prov) { $x = trim((string)$city); if ($x !== '' && $x === strtoupper($x)) $x = ucwords(strtolower($x)); $p = trim((string)$prov); return $p !== '' ? ($x !== '' ? $x . ', ' . strtoupper($p) : strtoupper($p)) : $x; };
                foreach ($st->fetchAll() as $r) $stats[] = ['StatYear' => (int)$r['Y'], 'O' => $nice($r['OC'], $r['OP']), 'D' => $nice($r['DC'], $r['DP']), 'BilledMiles' => $r['Billed'], 'LegMiles' => $r['Leg'], 'Weight' => $r['Wt'], 'Orders' => $r['Orders'], 'LineHaul' => $r['LH'], 'Fuel' => $r['Fu'], 'Accessorial' => $r['Ac'], 'Total' => (float)$r['LH'] + (float)$r['Fu'] + (float)$r['Ac']];
            } catch (Throwable $e) { $stats = []; } }
            $st = $pdo->prepare("SELECT ScheduleID, Kind, Title, RateUnit FROM dbo.RateSchedule WHERE CustomerID = :c ORDER BY SortOrder, ScheduleID"); $st->execute([':c' => $cid]);
            foreach ($st->fetchAll() as $s) { $s['items'] = []; $s['periods'] = []; $sched[(int)$s['ScheduleID']] = $s; }
            if ($sched) {
                try { $laneX = (bool)$pdo->query("SELECT COL_LENGTH('dbo.RateItem', 'BackupRate')")->fetchColumn(); } catch (Throwable $e) { $laneX = false; }
                try { $tmwX = $laneX && (bool)$pdo->query("SELECT COL_LENGTH('dbo.RateItem', 'TMWConsigneeID')")->fetchColumn(); } catch (Throwable $e) { $tmwX = false; }
                try { $unitX = (bool)$pdo->query("SELECT COL_LENGTH('dbo.RateItem', 'RateUnit')")->fetchColumn(); } catch (Throwable $e) { $unitX = false; }   // sql/291: a rate unit on one lane (per hour)   // sql/269: the TMW account of a lane   // sql/266 / 268 not run yet: the lane extras are left out
                $st = $pdo->prepare("SELECT t.ScheduleID, t.ItemID, t.Origin, t.Destination, t.MileFrom, t.MileTo, t.Notes, " . ($laneX ? "t.AllocTons, t.BackupOrigin, t.BackupRate, " : "") . ($tmwX ? "t.TMWConsigneeID, " : "") . ($unitX ? "t.RateUnit AS LaneUnit, " : "") . "CONVERT(varchar(10), t.EffectiveDate, 23) AS Eff, CONVERT(varchar(10), t.ExpiryDate, 23) AS Exp FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = :c ORDER BY t.ScheduleID, t.SortOrder, t.ItemID"); $st->execute([':c' => $cid]);
                foreach ($st->fetchAll() as $t) { $t['p'] = []; $sched[(int)$t['ScheduleID']]['items'][(int)$t['ItemID']] = $t; }
                $st = $pdo->prepare("SELECT t.ScheduleID, p.ItemID, p.Period, p.Rate, CONVERT(varchar(10), p.EffectiveDate, 23) AS Eff FROM dbo.RatePrice p JOIN dbo.RateItem t ON t.ItemID = p.ItemID JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = :c"); $st->execute([':c' => $cid]);
                foreach ($st->fetchAll() as $p) { $sid = (int)$p['ScheduleID']; $sched[$sid]['items'][(int)$p['ItemID']]['p'][$p['Period']] = $p['Rate']; $sched[$sid]['periods'][$p['Period']] = true; if ($p['Eff']) $sched[$sid]['eff'][$p['Period']] = $p['Eff']; }
                foreach ($sched as &$s) { $ps = array_keys($s['periods']); sort($ps, SORT_STRING); $s['periods'] = $ps;
                    // the current column: the latest one that has started (a year starts 1 Jan; a dated column on its date); if none has, the earliest; if none can be dated, the last
                    $today = date('Y-m-d'); $cur = null; $best = null; $first = null; $firstSt = null;
                    foreach ($ps as $pp) { $st = preg_match('/^\d{4}$/', $pp) ? $pp . '-01-01' : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $pp) ? $pp : ($s['eff'][$pp] ?? null)); if ($st === null) continue;
                        if ($firstSt === null || $st < $firstSt) { $firstSt = $st; $first = $pp; } if ($st <= $today && ($best === null || $st >= $best)) { $best = $st; $cur = $pp; } }
                    $s['cur'] = $cur !== null ? $cur : ($first !== null ? $first : ($ps ? end($ps) : null)); } unset($s);
            }
        }
    } catch (Throwable $e) { $err = 'The customer rate tables could not be read -- has sql/255_Create-CustomerRates.sql been run? ' . safe_err($e); }
}
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / ' . ($isNew ? 'New customer' : h($c['Name'] ?? 'Account'));
require __DIR__ . '/../includes/header.php';
rates_shell_start();
$types = rates_types(); $thisY = (int)date('Y'); $act = $c ? (int)$c['IsActive'] : 1;
$endEff = $c ? (($c['Ext'] && (!$c['Exp'] || $c['Ext'] > $c['Exp'])) ? $c['Ext'] : $c['Exp']) : null;
$days = $c ? rates_days($endEff) : null;
$xcls = function ($v) { if (!$v) return ''; $dd = rates_days($v); return $dd < 0 ? ' exp-past' : ($dd <= 90 ? ' exp-soon' : ''); };
$fmtMoney = function ($v) { if ($v === null || $v === '') return ''; $n = (float)$v; $x = number_format(abs($n), 4, '.', ','); while (substr($x, -1) === '0' && strlen($x) - strpos($x, '.') - 1 > 2) $x = substr($x, 0, -1); return ($n < 0 ? '-' : '') . '$' . $x; };
ob_start(); ?>
<div class="dbx-ctl">
<?php if ($c): ?>
    <span class="pill <?= $act ? 'pill-success' : 'pill-nodata' ?>"><span class="pill-dot" aria-hidden="true"></span><?= $act ? 'Active' : 'Former customer' ?></span>
    <?php if ($act && $days !== null): ?><span class="pill <?= $days < 0 ? 'pill-failed' : ($days <= 90 ? 'pill-nodata' : 'pill-success') ?>"><span class="pill-dot" aria-hidden="true"></span><?= $days < 0 ? 'Expired ' . abs($days) . ' days ago' : 'Expires in ' . $days . ' days' ?></span><?php endif; ?>
<?php endif; ?>
<?php if ($c): ?>
    <span class="rc-addwrap"><button type="button" class="fs-xb" id="sOpen">+ Add rate table</button><a class="fs-xb" href="<?= h(BASE_URL) ?>/rates/letter.php?id=<?= (int)$cid ?>" style="margin-left:6px" title="A printable letter showing the current and new rates, ready to send for the yearly rate increase">Rate letter</a><a class="fs-xb" href="<?= h(BASE_URL) ?>/rates/documents.php?id=<?= (int)$cid ?>" style="margin-left:6px" title="Contracts, amendments and policy documents (PDF) for this account">Documents<?= !empty($docN) ? ' (' . (int)$docN . ')' : '' ?></a><?php if (!empty($rulesN)): ?><a class="fs-xb" href="<?= h(BASE_URL) ?>/rates/rules.php?id=<?= (int)$cid ?>" style="margin-left:6px" title="The fuel surcharge program, accessorial policy and business rules from the agreement">Contract rules</a><a class="fs-xb" href="<?= h(BASE_URL) ?>/rates/match.php?id=<?= (int)$cid ?>" style="margin-left:6px" title="Find each lane's receiving company in TMW from its name and street, so the audit can match loads exactly">Match to TMW</a><?php endif; ?><?php if (!empty($rulesN) || !empty($c['TMWCode'])): ?><a class="fs-xb" href="<?= h(BASE_URL) ?>/rates/audit.php?id=<?= (int)$cid ?>" style="margin-left:6px" title="Check this account's TMW orders against its rates and agreement: fuel surcharge, line haul rate, accessorial charges, detention">Contract audit</a><?php endif; ?>
        <div class="rc rc-pop" id="rcAddSched" hidden>
            <label>Title<input type="text" id="sTitle" placeholder="e.g. Point to point rates ex Bowmanville" maxlength="150"></label>
            <label>Type<select id="sKind"><option value="LANE">Lanes (origin to destination)</option><option value="MILEAGE">Mileage tariff (distance bands)</option></select></label>
            <label>Rate unit (optional)<input type="text" id="sUnit" placeholder="e.g. per load, per mile" maxlength="40"></label>
            <div class="rc-bar"><button type="button" class="fs-xb pri" id="sAdd">Add table</button><button type="button" class="fs-xb" id="sCancel">Cancel</button></div>
        </div></span>
<?php endif; ?>
    <a href="<?= h(BASE_URL) ?>/rates/customers.php" style="font-size:12px">&larr; All customers</a>
</div>
<?php $ctl = ob_get_clean();
fuel_shell_head($isNew ? 'New customer' : ($c['Name'] ?? 'Customer'), $ctl);
?>
<style>
.fx-stack.has-open > .fx-card.rc:not(.open), .fx-stack.has-open > .rc-two:not(.has-open-in), .fx-stack.has-open > #rcSched:not(.has-open-in) { display: none !important; }
.rc-two.has-open-in { grid-template-columns: minmax(0, 1fr); } .rc-two.has-open-in > .fx-card:not(.open), #rcSched.has-open-in > .fx-card:not(.open) { display: none !important; }
.rc.open .rc-sc { max-height: none; }
.rc-t th.pc-off, .rc-t td.pc-off { display: none; }
.rc-addwrap { position: relative; display: inline-block; } .rc-pop { position: absolute; right: 0; top: calc(100% + 8px); z-index: 30; width: 340px; background: #fff; border: 1px solid var(--line, #e1e6ef); border-radius: 10px; box-shadow: 0 6px 20px rgba(20,40,70,.18); padding: 10px 12px; display: flex; flex-direction: column; gap: 6px; } .rc-pop[hidden] { display: none; }
.rc-pop label { display: flex; flex-direction: column; gap: 1px; font-size: 9.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #5b6b7f; }
.rc-sch .rc-t thead th:not(:last-child) { cursor: pointer; user-select: none; } .rc-sch .rc-t thead th:not(:last-child):hover { background: #e3ebf6; }
.rc-sch .rc-t th.s-asc::after { content: " \25B2"; font-size: 9px; } .rc-sch .rc-t th.s-desc::after { content: " \25BC"; font-size: 9px; }
.rc-pcs { display: inline-flex; align-items: center; gap: 4px; margin-left: 6px; font: 400 11px/18px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #5b6b7f; white-space: nowrap; } .rc-sch > .rc-h { flex-wrap: wrap; } .rc-pcs { position: relative; } .pcm { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; color: #44506a; cursor: pointer; line-height: 18px; } .pcm:hover, .rc-pcs.open .pcm { background: #eef4fc; border-color: #8fb0d8; } .pcm b { font-weight: 700; color: #2b5d8a; }
.pcpop { display: none; position: absolute; left: 0; top: calc(100% + 4px); z-index: 25; min-width: 150px; background: #fff; border: 1px solid #c9d1de; border-radius: 8px; box-shadow: 0 6px 18px rgba(20,40,70,.18); padding: 4px; flex-direction: column; gap: 2px; } .rc-pcs.open .pcpop { display: flex; }
.rc-t td.chg, .rc-t th.chg { white-space: nowrap; } .rc-t td.chg.up { color: #1f7a4d; } .rc-t td.chg.dn { color: #b23a2e; } .rc-t th.chg.pc-none, .rc-t td.chg.pc-none { display: none; }
.pcpop .syb { display: block; width: 100%; text-align: left; border: 0; border-radius: 5px; background: transparent; padding: 3px 8px 3px 24px; position: relative; font: inherit; font-size: 11px; font-weight: 600; color: #44506a; cursor: pointer; } .pcpop .syb::before { content: ""; position: absolute; left: 6px; top: 5px; width: 10px; height: 10px; border: 1px solid #9aa8bd; border-radius: 2px; background: #fff; } .pcpop .syb.on { background: #e4eef9; color: #12233d; } .pcpop .syb.on::before { background: #2b5d8a; border-color: #2b5d8a; box-shadow: inset 0 0 0 2px #fff; } #stTbl.sy1 .yc { display: none; } #stTbl tr.tot td { border-top: 1px solid #c9d1de; }
.pcpop .pcb { display: block; width: 100%; text-align: left; border: 0; border-radius: 5px; background: transparent; padding: 3px 8px 3px 24px; position: relative; } .pcpop .pcb::before { content: ""; position: absolute; left: 6px; top: 5px; width: 10px; height: 10px; border: 1px solid #9aa8bd; border-radius: 2px; background: #fff; } .pcpop .pcb.on { background: #e4eef9; color: #12233d; } .pcpop .pcb.on::before { background: #2b5d8a; border-color: #2b5d8a; box-shadow: inset 0 0 0 2px #fff; }
.rc-pcs .rt-dim { color: #8b97a9; margin-left: 4px; }
.pcb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; color: #44506a; cursor: pointer; line-height: 18px; } .xfb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; color: #44506a; cursor: pointer; line-height: 18px; margin-left: 6px; } .xfb[hidden] { display: none; } .xfb:hover { background: #eef4fc; } .xfb.on { background: #e4eef9; border-color: #8fb0d8; } .pcb:hover { background: #eef4fc; } .pcb.on { background: #e4eefb; border-color: #2b5d8a; color: #2b5d8a; }
.rc-t td.dt { white-space: nowrap; } .rc-t td.exp-past { color: #b23a2e; font-weight: 600; } .rc-t td.exp-soon { color: #9a6a00; font-weight: 600; }
.rc-t td.nt { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 0; } .rc-sch .rc-t thead th { width: 1%; } .rc-sch .rc-t thead th.ntc, .rc-sch .rc-t td.nt { width: 100%; } .rc-sch .rc-t td.nt { min-width: 140px; } .rc-sch.dts-off th.dc, .rc-sch.dts-off td.dt { display: none; } .rc-sch.dts-off.dts-edit th.dc, .rc-sch.dts-off.dts-edit td.dt { display: table-cell; } .dts-r { font: 400 11px/18px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #5b6b7f; margin-left: 6px; } .rc-sch .rc-t td { padding-top: 1px; padding-bottom: 1px; } .rc-sch .rc-t td[data-f=backup_origin], .rc-sch .rc-t td[data-f=origin], .rc-sch .rc-t td[data-f=destination] { max-width: 130px; overflow: hidden; text-overflow: ellipsis; } .rc-sch .rc-t td.act .fs-xb { padding: 0 7px; line-height: 17px; font-size: 11px; margin-left: 3px; } .rc-t tr.lane-exp td { color: #7b8794; } .rc-t tr.lane-exp td.exp-past { color: #b23a2e; } .rc-t td.act { text-align: right; } .rc-t td.act .fs-xb { margin-left: 4px; } .rc-t td { padding: 3px 6px; }
/* the page fits the window: the tiles share the height and scroll inside themselves, so nothing runs past the bottom */
.fx-stack.fx-fit { overflow-y: auto !important; }
.fx-stack.fx-fit > .rc-two:not(.rc-bot) { flex: none; } .fx-stack.fx-fit .rc-two:not(.rc-bot) .rc-sc { max-height: 130px; } .fx-stack.fx-fit .rc-two:not(.rc-bot) > #rcContacts { display: flex; flex-direction: column; } .fx-stack.fx-fit .rc-two:not(.rc-bot) > #rcContacts > .rc-sc { flex: 1 1 0; min-height: 90px; max-height: none; }   /* the Contacts table fills its tile (the tile is as tall as the one beside it) and scrolls inside it */
.fx-stack.fx-fit > #rcSched.rc-side { flex-direction: row; } .fx-stack.fx-fit > #rcSched.rc-side > .fx-card.rc { min-width: 0; } #rcSched.rc-side .rc-h { flex-wrap: wrap; row-gap: 4px; flex: none; } #rcSched.rc-side .rc-add { margin-left: auto; } #rcSched.rc-side .rc-pcs { flex-wrap: wrap; } #rcSched.rc-side .rc-t td.nt { min-width: 90px; } .fx-stack.fx-fit > #rcSched.rc-nos { display: none !important; } .fx-stack.fx-fit > #rcSched { flex: 3 1 0 !important; min-height: calc(var(--ns, 1) * 120px + (var(--ns, 1) - 1) * 6px); display: flex; flex-direction: column; gap: 6px; }
.fx-stack.fx-fit > #rcSched > .fx-card.rc { flex: 1 1 0 !important; min-height: 120px; display: flex; flex-direction: column; overflow: hidden; }
.fx-stack.fx-fit > .rc-two.rc-bot { flex: 2 1 0 !important; min-height: 120px; } .fx-stack.fx-fit > #rcSched.rc-side > #rcStats.fx-card { flex: 0.8 1 0 !important; } #rcStats .rc-sc { flex: 1 1 auto; min-height: 0; max-height: none; overflow: auto; } .rc-bot > .fx-card { display: flex; flex-direction: column; min-height: 0; overflow: hidden; } .rc-two.rc-bot { grid-template-rows: minmax(0, 1fr); } .rc-two.rc-bot1 { grid-template-columns: minmax(0, 1fr); } .fx-stack.fx-fit .rc-two.rc-bot .rc-sc { max-height: none; flex: 1 1 auto; min-height: 0; overflow: auto; } #stTbl tr.tot td { background: #f3f7fc; font-weight: 600; } #stTbl td { padding: 3px 6px; } #stTbl th { padding: 5px 6px; } .rc-two:not(.rc-bot) > .fx-card > .rc-h { height: 30px; min-height: 30px; box-sizing: border-box; margin: 0 0 4px; align-items: center; flex-wrap: nowrap; } #rcSched.rc-st > .fx-card.rc > .rc-h { height: 30px; min-height: 30px; box-sizing: border-box; margin: 0 0 4px; align-items: center; } #rcSched.rc-st > .fx-card.rc > .rc-h { flex-wrap: nowrap; } #stTbl th { position: sticky; top: 0; z-index: 1; } #stTbl { width: 100%; } #stYear { font: inherit; font-size: 11px; padding: 1px 4px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; color: #44506a; }
.fx-stack.fx-fit #rcTerms { flex: 2 1 0 !important; min-height: 120px; display: flex; flex-direction: column; overflow: hidden; }
.fx-stack.fx-fit .rc-sch .rc-sc { flex: 1 1 auto; min-height: 0; max-height: none; overflow: auto; } .fx-stack.fx-fit #tBody { flex: 1 1 auto; min-height: 0; overflow: auto; }
.fx-stack.fx-fit.has-open > .rc-two.has-open-in, .fx-stack.fx-fit.has-open > #rcSched.has-open-in, .fx-stack.fx-fit.has-open > .fx-card.rc.open { flex: 1 1 0 !important; min-height: 0; }
.fx-stack.fx-fit .rc.open { display: flex; flex-direction: column; min-height: 0; overflow: hidden; } .fx-stack.fx-fit #rcAcct.open { overflow: auto; }
.fx-stack.fx-fit .rc.open .rc-sc { flex: 1 1 auto; min-height: 0; max-height: none; overflow: auto; }
.fx-stack.fx-fit > #rcSched.has-open-in > .fx-card.rc.open { flex: 1 1 auto !important; }
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; text-decoration: none; display: inline-block; line-height: 18px; } .fs-xb:hover { background: #eef4fc; } .fs-xb[hidden] { display: none; }
.fs-xb.pri { background: var(--accent, #2b5d8a); color: #fff; border-color: var(--accent, #2b5d8a); } .fs-xb.del { color: #b23a2e; }
.fx-stack > .fx-card.rc { flex: none !important; min-width: 0; padding: 8px 12px; }
.rc-two { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; align-items: stretch; } @media (max-width: 1100px) { .rc-two { grid-template-columns: minmax(0, 1fr); } }
.rc-two > .fx-card { padding: 8px 12px; min-width: 0; }
.rc-h { display: flex; align-items: center; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; min-height: 26px; margin: 0 0 4px; } .rc-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; } .rc-h .sp { flex: 1; }
.rc-f { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 4px 10px; } @media (max-width: 1100px) { .rc-f { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.rc-f label { display: flex; flex-direction: column; gap: 1px; font-size: 9.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #5b6b7f; }
.rc-f label.w2 { grid-column: span 2; } .rc-f label.wall { grid-column: 1 / -1; }
.rc input[type=text], .rc input[type=email], .rc input[type=date], .rc input[type=number], .rc select, .rc textarea { font: inherit; font-size: 12.5px; color: var(--ink, #1d2b3a); padding: 3px 6px; border: 1px solid #cfd7e4; border-radius: 6px; background: #fff; box-sizing: border-box; width: 100%; text-transform: none; letter-spacing: 0; font-weight: 400; }
.rc textarea { resize: vertical; min-height: 26px; } .rc input:focus, .rc select:focus, .rc textarea:focus { outline: 2px solid #b9d0ee; border-color: #2b5d8a; }
.rc-bar { display: flex; align-items: center; gap: 10px; margin-top: 8px; font-size: 12px; color: #5b6b7f; } .rc-msg { font-weight: 600; } .rc-msg.ok { color: #1f7a4d; } .rc-msg.err { color: #b23a2e; }
.rc-sc { overflow: auto; max-height: 440px; } .rc-sc.open { max-height: none; }
table.rc-t { width: 100%; border-collapse: collapse; } .rc-t th, .rc-t td { padding: 1px 4px; line-height: 18px; white-space: nowrap; font-size: 12px; vertical-align: middle; border-bottom: 1px solid #edf1f7; } .rc-t th { background: #eef3f9; color: #44506a; text-align: left; padding: 3px 4px; position: sticky; top: 0; z-index: 1; }
.rc-t input { padding: 2px 5px !important; font-size: 12px !important; } .rc-t td.n input, .rc-t th.n { text-align: right; } .rc-t th.n { text-align: right; }
.rc-t input.dirty { background: #fff8e1; border-color: #d9a400; } .rc-t td.act { width: 1%; }
.rc-t th .px { cursor: pointer; color: #b23a2e; margin-left: 4px; font-weight: 700; }
.rc-term { display: flex; gap: 8px; align-items: flex-start; margin: 0; padding: 3px 0; border-bottom: 1px solid #edf1f7; } .rc-term:last-child { border-bottom: 0; } .rc-term b { flex: none; width: 22px; text-align: right; color: #5b6b7f; font-size: 12px; line-height: 20px; }
.rc-term { flex-wrap: wrap; } .rc-term .au { flex: 0 0 100%; padding-left: 30px; margin-top: -2px; font-size: 11px; line-height: 15px; color: #2f6b45; }
.rc-term .tx { flex: 1; min-width: 0; font-size: 12.5px; line-height: 20px; white-space: pre-wrap; overflow-wrap: anywhere; } .rc-term textarea { flex: 1; min-height: 26px; line-height: 1.35; overflow: hidden; } .rc-term .act { flex: none; display: flex; gap: 4px; align-items: center; min-height: 20px; }
.rc-note { color: #7b8794; font-size: 12px; margin: 4px 0; }
.rc-add { display: inline-flex; align-items: center; gap: 4px; } .rc-add input { width: 120px !important; padding: 1px 6px !important; }
#rcContacts #kBody tr:not(.ked) input[data-f] { display: none; } #rcContacts .rc-t { table-layout: fixed; width: 100%; } #rcContacts .rc-t th, #rcContacts .rc-t td { overflow: hidden; } #rcContacts .rc-t input[data-f]:not([type=checkbox]) { width: 100%; box-sizing: border-box; } #rcContacts .kv { display: block; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; } #rcContacts .kv[data-for=primary] { text-align: center; color: #1f7a4d; font-weight: 700; } #rcContacts #kBody tr.ked .kv { display: none; } #rcContacts .kv a, #rcContacts .kalso a { color: var(--accent, #2b5d8a); text-decoration: none; } #rcContacts .kv a:hover, #rcContacts .kalso a:hover { text-decoration: underline; } #rcContacts .kalso { font-size: 11px; color: #5b6b7f; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 100%; } #rcContacts select.kact { font: inherit; font-size: 11px; height: 22px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; padding: 0 2px; max-width: 70px; cursor: pointer; } #rcContacts .kedit { display: none; gap: 2px; flex-direction: column; } #rcContacts .kedit .fs-xb { width: 100%; } #rcContacts tr.ked .kedit { display: inline-flex; } #rcContacts tr.ked select.kact { display: none; }
#rcContacts td.ksh { white-space: normal; width: 150px; max-width: 150px; line-height: 1.3; } #rcContacts .kchip { max-width: 138px; display: inline-flex; align-items: center; gap: 2px; margin-right: 4px; padding: 0 2px 0 6px; border: 1px solid #c9d6e8; border-radius: 10px; background: #eef4fc; font-size: 11px; line-height: 17px; } #rcContacts .kchip a { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; } #rcContacts .kchip a, #rcContacts .kin a { color: var(--accent, #2b5d8a); text-decoration: none; } #rcContacts .kchip button { border: 0; background: none; cursor: pointer; color: #7b8794; font-size: 13px; line-height: 15px; padding: 0 3px; } #rcContacts .kchip button:hover { color: #b23a2e; } #rcContacts .kin { font-size: 11px; color: #5b6b7f; } #rcContacts select.kshare { font: inherit; font-size: 11px; height: 20px; border: 1px solid #c9d1de; border-radius: 6px; background: #fff; color: #2b5d8a; width: 76px; }
.rc-sch .rc-t tr.lsel td { background: #dbe8fa !important; } .rc-sch[data-kind=LANE] .rc-t tbody tr[data-id] { cursor: pointer; } #stTbl tr.lrow td { background: #f6faff; } #rcStats .rc-h small b { font-weight: 600; color: #2b5d8a; }
/* the Lane rates and Lane summary boxes sit side by side: same header height, same row height, so the rows line up */
#rcSched .rc-h, #rcStats .rc-h { min-height: 30px; box-sizing: border-box; } #rcSched .rc-h .fs-xb, #rcStats .rc-h .fs-xb, #rcSched .rc-pcs .pcm { height: 22px; box-sizing: border-box; line-height: 18px; padding-top: 0; padding-bottom: 0; }
#rcSched .rc-t th, #rcStats .rc-t th { height: 24px; box-sizing: border-box; padding-top: 0; padding-bottom: 0; } #rcSched .rc-t td, #rcStats .rc-t td { height: 22px; box-sizing: border-box; padding-top: 0; padding-bottom: 0; } #rcSched .rc-t td .fs-xb { height: 20px; line-height: 16px; padding-top: 0; padding-bottom: 0; }
.rc-t td[data-d]::after { content: attr(data-d); font-size: 10px; font-weight: 400; margin-left: 5px; color: #7b8794; } .rc-t td.dup::after { color: #1f7a4d; } .rc-t td.ddn::after { color: #b23a2e; } .rc-t td[data-d] input { vertical-align: middle; }
</style>
<?php if ($err): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div><?php else:
    ?>
<div class="rc-two">
<div class="fx-card rc" id="rcAcct" data-id="<?= (int)$cid ?>">
    <div class="rc-h"><span>Account</span><button type="button" class="fs-xb pri" id="aSave"><?= $isNew ? 'Create customer' : 'Save account' ?></button><span class="rc-msg" id="aMsg"></span><span class="sp"></span><?php if ($c): ?><small>Last updated <?= h(date('M j, Y g:i A', strtotime($c['Upd']))) ?><?= $c['LastUpdatedBy'] ? ' by ' . h($c['LastUpdatedBy']) : '' ?></small><?php endif; ?><?php if ($c): ?><button type="button" class="fs-xb" id="aDel" style="color:#b23a2e" title="Permanently delete this account with its contacts, rate tables and terms">Delete account</button><button type="button" class="fs-xb tx-xb">Expand</button><?php endif; ?></div>
    <div class="rc-f">
        <label class="w2">Customer name<input type="text" id="aName" value="<?= h($c['Name'] ?? '') ?>" maxlength="200"></label>
        <label title="The TMW Bill To ID. An account billed in more than one currency has one per currency: separate them with a comma">TMW account code(s)<input type="text" id="aTmw" value="<?= h($c['TMWCode'] ?? '') ?>" maxlength="30"></label>
        <label>Still a customer?<select id="aAct"><option value="1"<?= $act ? ' selected' : '' ?>>Yes, active</option><option value="0"<?= $act ? '' : ' selected' ?>>No longer a customer</option></select></label>
        <label class="w2">Rate type<select id="aType"><?php foreach ($types as $k => $v): ?><option value="<?= $k ?>"<?= ($c['RateType'] ?? 'A') === $k ? ' selected' : '' ?>><?= h($k . ' - ' . $v) ?></option><?php endforeach; ?></select></label>
        <label>Agreement from<input type="date" id="aEff" value="<?= h($c['Eff'] ?? '') ?>"></label>
        <label>Expires<input type="date" id="aExp" value="<?= h($c['Exp'] ?? '') ?>"></label>
        <label>Extended to<input type="date" id="aExt" value="<?= h($c['Ext'] ?? '') ?>" title="Fill in when the agreement is extended or renewed past the Expires date"></label>
        <label class="ina">No longer a customer since<input type="date" id="aInD" value="<?= h($c['InDate'] ?? '') ?>"></label>
        <label class="ina w2">Reason<input type="text" id="aInR" value="<?= h($c['InactiveReason'] ?? '') ?>" maxlength="300"></label>
        <label class="wall">Notes<textarea id="aNotes" rows="1"><?= h($c['Notes'] ?? '') ?></textarea></label>
    </div>
</div>
<?php if ($isNew): ?>
<div class="fx-card rc"><div class="rc-h"><span>Contacts, rates and terms</span></div><p class="rc-note">Create the customer first, then add any number of contacts, the rate tables and the agreement terms.</p></div>
<?php else: ?>
<div class="fx-card rc" id="rcContacts">
    <div class="rc-h"><span>Contacts <small><?= count($contacts) ?></small></span><span class="sp"></span><button type="button" class="fs-xb" id="kAdd">+ Add contact</button><button type="button" class="fs-xb tx-xb">Expand</button></div>
    <div class="rc-sc"><table class="rc-t"><thead><tr><th style="width:16%">Name</th><th style="width:13%">Title</th><th>Email</th><th style="width:13%">Phone</th><th style="width:13%">Mobile</th><th style="width:54px;padding-left:4px;padding-right:4px;text-align:center" title="The contact shown on the customer list">Primary</th><th style="width:80px"></th></tr></thead><tbody id="kBody">
<?php foreach ($contacts as $k): ?>
<?php $kid = (int)$k['ContactID']; $kOwn = (int)$k['IsOwner'] === 1; $kOut = $shareOut[$kid] ?? []; $kShort = function ($n) { return preg_replace('/^.* - /', '', (string)$n); }; ?>
        <tr data-id="<?= $kid ?>"<?= $kOwn ? '' : ' data-in="1"' ?> data-out="<?= h(implode(', ', array_column($kOut, 'name'))) ?>"><td><input type="text" data-f="name" value="<?= h($k['Name']) ?>" maxlength="150"><span class="kv" data-for="name"></span><?php if (!$kOwn): ?><div class="kalso" title="This contact belongs to <?= h($allAcct[(int)$k['OwnerID']] ?? 'another account') ?>; editing it here changes it there too.">from <a href="?id=<?= (int)$k['OwnerID'] ?>" title="<?= h($allAcct[(int)$k['OwnerID']] ?? '') ?>"><?= h($kShort($allAcct[(int)$k['OwnerID']] ?? 'another account')) ?></a></div><?php elseif ($kOut): ?><div class="kalso" title="Also on these accounts. Edit it on either and it changes on both.">also on <?php foreach ($kOut as $oi => $o): ?><?= $oi ? ', ' : '' ?><a href="?id=<?= (int)$o['id'] ?>" title="<?= h($o['name']) ?>"><?= h($kShort($o['name'])) ?></a><?php endforeach; ?></div><?php endif; ?></td><td><input type="text" data-f="title" value="<?= h($k['Title']) ?>" maxlength="150"><span class="kv" data-for="title"></span></td><td><input type="email" data-f="email" value="<?= h($k['Email']) ?>" maxlength="200"><span class="kv" data-for="email"></span></td><td><input type="text" data-f="phone" value="<?= h($k['Phone']) ?>" maxlength="80"><span class="kv" data-for="phone"></span></td><td><input type="text" data-f="mobile" value="<?= h($k['Mobile']) ?>" maxlength="80"><span class="kv" data-for="mobile"></span></td>
            <td style="text-align:center"><input type="checkbox" data-f="primary" style="width:auto"<?= (int)$k['IsPrimary'] ? ' checked' : '' ?>><span class="kv" data-for="primary"></span></td>
            <td class="act"><select class="kact" title="Edit, share this contact with another account, or delete it"><option value="">Actions</option><option value="edit">Edit</option><?php if ($kOwn && $linkX): $have = array_column($kOut, 'id'); $kopt = []; foreach ($allAcct as $aid => $an) { if ($aid === $cid || in_array($aid, $have, true)) continue; $kopt[$aid] = $an; } if ($kopt): ?><optgroup label="Share with"><?php foreach ($kopt as $aid => $an): ?><option value="share:<?= (int)$aid ?>"><?= h($an) ?></option><?php endforeach; ?></optgroup><?php endif; if ($kOut): ?><optgroup label="Stop sharing with"><?php foreach ($kOut as $o): ?><option value="unshare:<?= (int)$o['id'] ?>"><?= h($o['name']) ?></option><?php endforeach; ?></optgroup><?php endif; endif; ?><option value="del"><?= $kOwn ? 'Delete' : 'Remove from this account' ?></option></select><span class="kedit"><button type="button" class="fs-xb pri ksave">Save</button> <button type="button" class="fs-xb kcancel">Cancel</button></span></td></tr>
<?php endforeach; ?>
    </tbody></table></div>
    <p class="rc-note" id="kNone"<?= $contacts ? ' hidden' : '' ?>>No contacts yet.</p>
</div>
<?php endif; ?>
</div>
<?php if (!$isNew): ?>
<?php
$sy = []; foreach ($stats as $r) $sy[(int)$r['StatYear']][] = $r;
$laneSet = []; foreach ($sched as $sc0) foreach ($sc0['items'] as $it0) { $laneSet[strtolower(trim((string)$it0['Origin'])) . '|' . strtolower(trim((string)$it0['Destination']))] = 1; if (!empty($it0['BackupOrigin'])) $laneSet[strtolower(trim((string)$it0['BackupOrigin'])) . '|' . strtolower(trim((string)$it0['Destination']))] = 1; }
$ny = function ($v, $dec = 0) { return $v === null || $v === '' ? '' : number_format((float)$v, $dec); }; $nm = function ($v, $dec = 0) { return $v === null || $v === '' ? '' : '$' . number_format((float)$v, $dec); };
$avg = function ($a, $b) { return ($a !== null && $b !== null && (float)$b != 0.0) ? '$' . number_format((float)$a / (float)$b, 2) : ''; };
?>
<?php $statsTop = $sy && count($sched) === 1; ob_start(); ?>
<?php if ($sy): ?>
<div class="fx-card rc" id="rcStats">
    <div class="rc-h"><span>Lane summary <small id="stN"></small></span><span class="rc-pcs" title="Choose one or more years to compare"><button type="button" class="pcm">Loads: <b></b> &#9662;</button><span class="pcpop" id="stPop"><?php foreach (array_keys($sy) as $y): ?><button type="button" class="syb" data-y="<?= $y ?>"><?= $y ?></button><?php endforeach; ?></span></span><span class="sp"></span><button type="button" class="fs-xb" id="stReset" hidden title="Go back to the summary of every lane">All lanes</button><button type="button" class="fs-xb tx-xb">Expand</button></div>
    <div class="rc-sc"><table class="rc-t" id="stTbl"><thead><tr><th class="yc">Year</th><th>Lane</th><th class="n">Billed M</th><th class="n">Leg M</th><th class="n">Weight</th><th class="n">Orders</th><th class="n">Line haul</th><th class="n">Fuel</th><th class="n">Acc</th><th class="n">Total</th><th class="n" title="Line haul per ton">$/Ton</th></tr></thead><tbody>
<?php foreach ($sy as $y => $rs):
    $t = ['b' => 0, 'l' => 0, 'w' => 0, 'o' => 0, 'h' => 0, 'f' => 0, 'a' => 0, 't' => 0]; foreach ($rs as $r) { $t['b'] += (float)$r['BilledMiles']; $t['l'] += (float)$r['LegMiles']; $t['w'] += (float)$r['Weight']; $t['o'] += (int)$r['Orders']; $t['h'] += (float)$r['LineHaul']; $t['f'] += (float)$r['Fuel']; $t['a'] += (float)$r['Accessorial']; $t['t'] += (float)$r['Total']; } ?>
<?php if (count($rs) > 1): ?>
        <tr class="tot" data-y="<?= $y ?>"><td class="yc"><b><?= $y ?></b></td><td><b>All lanes</b></td><td class="n"><?= $ny($t['b']) ?></td><td class="n"><?= $ny($t['l']) ?></td><td class="n"><?= $ny($t['w']) ?></td><td class="n"><?= $ny($t['o']) ?></td><td class="n"><?= $nm($t['h']) ?></td><td class="n"><?= $nm($t['f']) ?></td><td class="n"><?= $nm($t['a']) ?></td><td class="n"><?= $nm($t['t']) ?></td><td class="n"><?= $avg($t['h'], $t['w']) ?></td></tr>
<?php endif; ?>
<?php foreach ($rs as $r): ?>
        <?php $lk = strtolower(trim($r['O'])) . '|' . strtolower(trim($r['D'])); ?>
        <tr data-y="<?= $y ?>"><td class="yc"><?= $y ?></td><td title="<?= isset($laneSet[$lk]) ? 'Has a rate lane' : 'No matching rate lane' ?>"><?= h($r['O'] . ($r['D'] !== '' ? ' → ' . $r['D'] : '')) ?><?= isset($laneSet[$lk]) ? '' : ' <span class="rt-dim">&middot;</span>' ?></td><td class="n"><?= $ny($r['BilledMiles']) ?></td><td class="n"><?= $ny($r['LegMiles']) ?></td><td class="n"><?= $ny($r['Weight']) ?></td><td class="n"><?= $ny($r['Orders']) ?></td><td class="n"><?= $nm($r['LineHaul']) ?></td><td class="n"><?= $nm($r['Fuel']) ?></td><td class="n"><?= $nm($r['Accessorial']) ?></td><td class="n"><?= $nm($r['Total']) ?></td><td class="n"><?= $avg($r['LineHaul'], $r['Weight']) ?></td></tr>
<?php endforeach; endforeach; ?>
    </tbody></table></div>
</div>
<?php endif; ?>
<?php $statsHtml = ob_get_clean(); ?>
<div id="rcSched" class="<?= !$sched ? 'rc-nos' : (($statsTop ? 'rc-st ' : '') . (($statsTop || count($sched) === 2 || (($c['RateType'] ?? '') === 'D' && count($sched) >= 2)) ? 'rc-side' : '')) ?>" style="--ns: <?= $statsTop || count($sched) === 2 || ((($c['RateType'] ?? '') === 'D') && count($sched) >= 2) ? 1 : max(1, count($sched)) ?>">
<?php foreach ($sched as $s): $isM = $s['Kind'] === 'MILEAGE'; $ps = $s['periods']; $lx = false; if (!$isM) foreach ($s['items'] as $it1) if (array_key_exists('AllocTons', $it1) && ($it1['AllocTons'] !== null || $it1['BackupRate'] !== null)) { $lx = true; break; } $tx = $lx && $tmwX; ?>
<div class="fx-card rc rc-sch" data-sid="<?= (int)$s['ScheduleID'] ?>" data-kind="<?= h($s['Kind']) ?>">
    <div class="rc-h"><span><?= h($s['Title']) ?> <small><?= count($s['items']) ?> <?= $isM ? 'distance bands' : 'lanes' ?><?= $s['RateUnit'] ? ' &middot; ' . h($s['RateUnit']) : '' ?></small><span class="dts-r" hidden></span></span><?php if (count($ps) > 1): ?><span class="rc-pcs" title="Choose one or more rate columns to show, to compare"><button type="button" class="pcm">Rates: <b></b> &#9662;</button><span class="pcpop"><?php foreach ($ps as $p): ?><button type="button" class="pcb<?= $p === $s['cur'] ? ' on' : '' ?>" data-p="<?= h($p) ?>" title="<?= $p === $s['cur'] ? 'The current rates' : 'Click to show or hide this column, to compare' ?>"><?= h($p) ?><?= $p === $s['cur'] ? ' &middot; current' : '' ?></button><?php endforeach; ?></span></span><?php endif; ?><button type="button" class="xfb" hidden title="Lanes whose Expires date has passed"></button><span class="sp"></span>
        <span class="rc-add"><input type="text" class="pNew" placeholder="2027 or 2027-03-01" hidden><button type="button" class="fs-xb pAdd" title="Add a column of rates for a new year or effective date">+ Rate column</button></span>
        <button type="button" class="fs-xb iAdd"><?= $isM ? '+ Add band' : '+ Add lane' ?></button><button type="button" class="fs-xb tx-xb">Expand</button><button type="button" class="fs-xb sUnitEdit" data-title="<?= h($s['Title']) ?>" data-unit="<?= h((string)$s['RateUnit']) ?>" title="Say what the rates in this table are per: per hour, per load, per ton. The Contract Audit uses it.">Rate unit</button><button type="button" class="fs-xb del sDel" title="Delete this whole rate table">Delete table</button></div>
    <div class="rc-sc"><table class="rc-t"><thead><tr>
<?php if ($isM): ?><th class="n">From</th><th class="n">To</th><?php else: ?><th>Origin</th><th>Destination</th><?php endif; ?>
<?php if ($lx): ?><th class="n" data-lf="alloc_tons" title="Tons awarded under the agreement">Tons</th><?php endif; ?>
<?php foreach ($ps as $p): ?><th class="n<?= $p !== $s['cur'] ? ' pc-off' : '' ?>" data-p="<?= h($p) ?>"><?= h($p) ?><span class="px" title="Delete this column">&times;</span></th><?php endforeach; ?><?php if (count($ps) > 1 || (!$isM && count($ps) === 1 && !$lx)): ?><th class="n chg" title="Change from the previous rate">Chg</th><th class="n chg">%</th><?php endif; ?>
<?php if ($lx): ?><th data-lf="backup_origin" title="Backup plant: the plant a load can come from instead">Backup</th><th class="n" data-lf="backup_rate" title="Backup rate: the rate when the load comes from the backup plant">Bkp rate</th><?php endif; ?>
        <th class="dc">Effective</th><th class="dc">Expires</th><?php if ($tx): ?><th data-lf="tmw_id" title="TMW account #: the TMW Consignee ID of the receiving company (set on Match to TMW)">TMW #</th><?php else: ?><th class="ntc">Notes</th><?php endif; ?><th></th></tr></thead><tbody>
<?php foreach ($s['items'] as $t): ?>
        <tr data-id="<?= (int)$t['ItemID'] ?>">
<?php if ($isM): ?><td class="n" data-f="mile_from"><?= h($t['MileFrom']) ?></td><td class="n" data-f="mile_to"><?= h($t['MileTo']) ?></td>
<?php else: ?><td data-f="origin"><?= h($t['Origin']) ?></td><td data-f="destination"><?= h($t['Destination']) ?></td><?php endif; ?>
<?php if ($lx): ?><td class="n" data-f="alloc_tons"><?= $t['AllocTons'] !== null && $t['AllocTons'] !== '' ? h(number_format((float)$t['AllocTons'])) : '' ?></td><?php endif; ?>
<?php foreach ($ps as $p): ?><td class="n<?= $p !== $s['cur'] ? ' pc-off' : '' ?>" data-p="<?= h($p) ?>"><?= h($fmtMoney($t['p'][$p] ?? null)) ?></td><?php endforeach; ?><?php if (count($ps) > 1 || (!$isM && count($ps) === 1 && !$lx)): ?><td class="n chg"></td><td class="n chg"></td><?php endif; ?>
<?php if ($lx): ?><td data-f="backup_origin" title="<?= h($t['BackupOrigin']) ?>"><?= h($t['BackupOrigin']) ?></td><td class="n" data-f="backup_rate"><?= h($fmtMoney($t['BackupRate'])) ?></td><?php endif; ?>
            <td class="dt" data-f="effective" data-iso="<?= h($t['Eff']) ?>"><?= $t['Eff'] ? h(date('M j, Y', strtotime($t['Eff']))) : '' ?></td><td class="dt<?= $xcls($t['Exp']) ?>" data-f="expires" data-iso="<?= h($t['Exp']) ?>"><?= $t['Exp'] ? h(date('M j, Y', strtotime($t['Exp']))) : '' ?></td>
            <?php if ($tx): ?><td data-f="tmw_id" title="<?= h($t['Notes']) ?>"><?= h($t['TMWConsigneeID'] ?? '') ?></td><?php else: ?><td class="nt" data-f="notes" title="<?= h($t['Notes']) ?>"><?= h($t['Notes']) ?></td><?php endif; ?><td class="act"><?php if (!empty($unitX) && !$isM): $hr = preg_match('/hour|hr/i', (string)($t['LaneUnit'] ?? '')); ?><button type="button" class="fs-xb hrb" data-on="<?= $hr ? 1 : 0 ?>" style="<?= $hr ? 'background:#dbeafe;border-color:#93c5fd;color:#1e40af' : '' ?>" title="<?= $hr ? 'This lane is paid per hour. Click to put it back to the rate table unit.' : 'Mark this lane as paid per hour (its rate is per hour, not per load or per ton)' ?>"><?= $hr ? 'Per hour &#10003;' : 'Per hour' ?></button><?php endif; ?><button type="button" class="fs-xb tedit">Edit</button><button type="button" class="fs-xb del idel">Delete</button></td></tr>
<?php endforeach; ?>
    </tbody></table></div>
</div>
<?php endforeach; ?>
<?php if ($statsTop) echo $statsHtml; ?>
</div>
<div class="rc-two rc-bot<?= ($sy && !$statsTop) ? '' : ' rc-bot1' ?>">
<?php if (!$statsTop) echo $statsHtml; ?>
<div class="fx-card rc" id="rcTerms">
    <div class="rc-h"><span>Agreement terms <small><?= count($terms) ?> clauses<?= $c['Eff'] ? ' &middot; ' . h(date('M j, Y', strtotime($c['Eff']))) . ($c['Exp'] ? ' to ' . h(date('M j, Y', strtotime($c['Exp']))) : '') . ($c['Ext'] && $c['Ext'] > $c['Exp'] ? ' (extended to ' . h(date('M j, Y', strtotime($c['Ext']))) . ')' : '') : '' ?></small></span><span class="sp"></span><button type="button" class="fs-xb" id="tAdd">+ Add clause</button><button type="button" class="fs-xb tx-xb">Expand</button></div>
    <div id="tBody">
<?php foreach ($terms as $i => $t): ?>
        <div class="rc-term" data-id="<?= (int)$t['TermID'] ?>"><b><?= $i + 1 ?>.</b><div class="tx"><?= h($t['TermText']) ?></div><span class="act"><button type="button" class="fs-xb tedit">Edit</button><button type="button" class="fs-xb del tdel">Delete</button></span><?php if (!empty($auRead[$i])): ?><div class="au" title="What the Contract Audit takes from this clause"><?= h($auRead[$i]) ?></div><?php endif; ?></div>
<?php endforeach; ?>
    </div>
    <p class="rc-note" id="tNone"<?= $terms ? ' hidden' : '' ?>>No agreement terms on file.</p>
</div>
</div>
<?php endif; ?>
<script>
(function () {
  var SAVE = <?= json_encode(BASE_URL . '/rates/save.php') ?>, CID = <?= (int)$cid ?>;
  function post(d) { var b = new URLSearchParams(); for (var k in d) if (d[k] !== null && d[k] !== undefined) b.append(k, d[k]);
    return fetch(SAVE, { method: "POST", body: b, credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" } }).then(function (r) { return r.json().catch(function () { return { success: false, error: "The server did not answer (HTTP " + r.status + ")" }; }); })
      .then(function (j) { if (!j.success) throw new Error(j.error || "Not saved"); return j; }); }
  function $(id) { return document.getElementById(id); }
  function say(el, t, ok) { el.textContent = t; el.className = "rc-msg " + (ok ? "ok" : "err"); }
  function fail(e) { alert(e.message || e); }
  // ---- account ----
  function acctToggle() { var inactive = $("aAct").value === "0";
    Array.prototype.forEach.call(document.querySelectorAll("#rcAcct .ina"), function (l) { l.style.display = inactive ? "" : "none"; });
    }
  $("aAct").addEventListener("change", acctToggle); acctToggle();
  if ($("aDel")) $("aDel").addEventListener("click", function () {
    if (!confirm("Permanently delete \"" + $("aName").value + "\" with all its contacts, rate tables, rates and terms? This cannot be undone.\n\n(If it is just no longer a customer, mark it Former instead.)")) return;
    post({ action: "customer_delete", customer_id: CID }).then(function () { location.href = "<?= h(BASE_URL) ?>/rates/customers.php"; }).catch(fail); });
  $("aSave").addEventListener("click", function () {
    var m = $("aMsg"); if (!$("aName").value.trim()) { say(m, "Enter the customer name", false); return; }
    if ($("aAct").value === "0" && !$("aInD").value) $("aInD").value = new Date().toISOString().slice(0, 10);
    post({ action: "customer_save", customer_id: CID || "", name: $("aName").value, tmw: $("aTmw").value, rate_type: $("aType").value, effective: $("aEff").value, expiry: $("aExp").value, extended: $("aExt").value, is_active: $("aAct").value,
           inactive_date: $("aInD").value, inactive_reason: $("aInR").value, notes: $("aNotes").value })
      .then(function (j) { if (!CID) { location.href = <?= json_encode(BASE_URL . '/rates/customer.php?id=') ?> + j.customer_id; return; } say(m, "Saved", true); setTimeout(function () { location.reload(); }, 500); }).catch(function (e) { say(m, e.message, false); }); });
  if (!CID) return;
  // ---- contacts ----
  var kb = $("kBody");
  function kvFill(tr) {   // read mode: show the values as text, with the email as a mail link and the phones as call links
    Array.prototype.forEach.call(tr.querySelectorAll(".kv"), function (kv) { var n = kv.dataset["for"], inp = tr.querySelector('[data-f="' + n + '"]'); if (!inp) return; kv.textContent = ""; kv.removeAttribute("title");
      if (n === "primary") { kv.textContent = inp.checked ? "✓" : ""; return; }
      var v = (inp.value || "").trim(); if (v === "") return; kv.title = v;
      if (n === "email" || n === "phone" || n === "mobile") { var d = n === "email" ? "" : v.split(/\s*(?:x|ext\.?)\s*\d/i)[0].replace(/[^0-9+]/g, ""); if (n === "email" || d.length >= 7) { var a = document.createElement("a"); a.href = (n === "email" ? "mailto:" + v : "tel:" + d); a.textContent = v; kv.appendChild(a); return; } }
      kv.textContent = v; }); }
  function kEdit(tr) { var o = {}; Array.prototype.forEach.call(tr.querySelectorAll("[data-f]"), function (i) { o[i.dataset.f] = i.type === "checkbox" ? i.checked : i.value; }); tr._k = o; tr.classList.add("ked"); var f = tr.querySelector("input[data-f]"); if (f) f.focus(); }
  function kRow(k) { var tr = document.createElement("tr"); tr.dataset.id = k || ""; tr.className = "ked";
    tr.innerHTML = '<td><input type="text" data-f="name" maxlength="150"><span class="kv" data-for="name"></span></td><td><input type="text" data-f="title" maxlength="150"><span class="kv" data-for="title"></span></td><td><input type="email" data-f="email" maxlength="200"><span class="kv" data-for="email"></span></td><td><input type="text" data-f="phone" maxlength="80"><span class="kv" data-for="phone"></span></td><td><input type="text" data-f="mobile" maxlength="80"><span class="kv" data-for="mobile"></span></td><td style="text-align:center"><input type="checkbox" data-f="primary" style="width:auto"><span class="kv" data-for="primary"></span></td><td class="act"><select class="kact"><option value="">Actions</option><option value="edit">Edit</option><option value="del">Delete</option></select><span class="kedit"><button type="button" class="fs-xb pri ksave">Save</button> <button type="button" class="fs-xb kcancel">Cancel</button></span></td>'; return tr; }
  Array.prototype.forEach.call(kb.querySelectorAll("tr"), kvFill);
  $("kAdd").addEventListener("click", function () { var r = kRow(""); kb.appendChild(r); $("kNone").hidden = true; r.querySelector("input").focus(); });
  function kDelete(tr) { if (!tr.dataset.id) { tr.remove(); $("kNone").hidden = kb.children.length > 0; return; } var inb = tr.dataset.in === "1", out = tr.dataset.out || "";
    if (!confirm(inb ? "Take this contact off this account? It stays on the account it belongs to." : (out ? "Delete this contact? It is also shared with " + out + ", so it will be removed from them too." : "Delete this contact?"))) return;
    post({ action: "contact_delete", contact_id: tr.dataset.id, customer_id: CID }).then(function () { tr.remove(); $("kNone").hidden = kb.children.length > 0; }).catch(fail); }
  kb.addEventListener("change", function (e) { if (!e.target.classList.contains("kact")) return; var tr = e.target.closest("tr"), v = e.target.value; e.target.value = ""; if (!v) return;
    if (v === "edit") { kEdit(tr); return; }
    if (v === "del") { kDelete(tr); return; }
    var m = /^(share|unshare):(\d+)$/.exec(v); if (!m || !tr.dataset.id) return;
    if (m[1] === "unshare" && !confirm("Stop sharing this contact with " + e.target.querySelector('option[value="' + v + '"]').textContent + "? It stays on this account.")) return;
    post({ action: m[1] === "share" ? "contact_share" : "contact_unshare", contact_id: tr.dataset.id, customer_id: m[2] }).then(function () { location.reload(); }).catch(fail); });
  kb.addEventListener("click", function (e) { var tr = e.target.closest("tr"); if (!tr) return;
    if (e.target.classList.contains("kcancel")) { if (!tr.dataset.id) { tr.remove(); $("kNone").hidden = kb.children.length > 0; return; } var o = tr._k || {}; Array.prototype.forEach.call(tr.querySelectorAll("[data-f]"), function (i) { if (i.dataset.f in o) { if (i.type === "checkbox") i.checked = !!o[i.dataset.f]; else i.value = o[i.dataset.f]; } }); tr.classList.remove("ked"); kvFill(tr); return; }
    if (e.target.classList.contains("ksave")) { var f = function (n) { return tr.querySelector('[data-f="' + n + '"]'); };
      post({ action: "contact_save", contact_id: tr.dataset.id || "", customer_id: CID, name: f("name").value, title: f("title").value, email: f("email").value, phone: f("phone").value, mobile: f("mobile").value, is_primary: f("primary").checked ? "1" : "0" })
        .then(function (j) { var wasNew = !tr.dataset.id; tr.dataset.id = j.contact_id; if (wasNew && <?= $linkX ? 'true' : 'false' ?>) { location.reload(); return; } if (f("primary").checked) Array.prototype.forEach.call(kb.querySelectorAll("tr"), function (o) { if (o !== tr) { o.querySelector('[data-f="primary"]').checked = false; kvFill(o); } }); tr.classList.remove("ked"); kvFill(tr); }).catch(fail); } });
  // ---- rate tables ----
  var host = $("rcSched");
  function sch(el) { return el.closest(".rc-sch"); }
  function sortCol(sc, th) { var ci = Array.prototype.indexOf.call(th.parentNode.children, th), asc = !th.classList.contains("s-asc"), tb = sc.querySelector("tbody");
    Array.prototype.forEach.call(th.parentNode.children, function (x) { x.classList.remove("s-asc", "s-desc"); }); th.classList.add(asc ? "s-asc" : "s-desc");
    function key(r) { var td = r.children[ci], i = td && td.querySelector("input"), v = ((i ? i.value : (td ? (td.dataset.iso !== undefined ? td.dataset.iso : td.textContent) : "")) || "").trim(); if (v === "") return null; var c = v.replace(/[$,\s]/g, ""); return /^-?\d+(\.\d+)?$/.test(c) ? parseFloat(c) : v.toLowerCase(); }
    var rs = Array.prototype.slice.call(tb.querySelectorAll("tr")).map(function (r, n) { return { r: r, k: key(r), n: n }; });
    rs.sort(function (a, b) { if (a.k === null && b.k === null) return a.n - b.n; if (a.k === null) return 1; if (b.k === null) return -1; var c;
      if (typeof a.k === "number" && typeof b.k === "number") c = a.k - b.k; else { var x = String(a.k), y = String(b.k); c = x < y ? -1 : x > y ? 1 : 0; } return c ? (asc ? c : -c) : a.n - b.n; });
    rs.forEach(function (o) { tb.appendChild(o.r); }); }
  function todayIso() { var n = new Date(); return n.getFullYear() + "-" + ("0" + (n.getMonth() + 1)).slice(-2) + "-" + ("0" + n.getDate()).slice(-2); }
  function showExp(sc) { try { return sessionStorage.getItem("rcxf" + sc.dataset.sid) === "1"; } catch (er) { return false; } }
  function expApply(sc) { var t = todayIso(), n = 0, show = showExp(sc);
    Array.prototype.forEach.call(sc.querySelectorAll("tbody tr"), function (r) { var td = r.querySelector('td[data-f="expires"]'), iso = td ? ((td.querySelector("input") ? td.querySelector("input").value : td.dataset.iso) || "") : "", ex = !!iso && iso < t;
      r.classList.toggle("lane-exp", ex); if (ex) n++; r.hidden = ex && !show && !r.querySelector("input"); });
    var b = sc.querySelector(".xfb"); if (b) { b.hidden = n === 0; b.classList.toggle("on", show); b.textContent = (show ? "Hide expired (" : "Show expired (") + n + ")"; }  dtsApply(sc); }
  function dtsApply(sc) { var e = null, x = null, same = true, n = 0, ed = false;
    Array.prototype.forEach.call(sc.querySelectorAll("tbody tr"), function (r) { var a = r.querySelector('td[data-f="effective"]'), b = r.querySelector('td[data-f="expires"]'); if (!a || !b) return; if (r.querySelector("input")) ed = true;
      var ai = a.querySelector("input"), bi = b.querySelector("input"), av = (ai ? ai.value : a.dataset.iso) || "", bv = (bi ? bi.value : b.dataset.iso) || ""; if (n === 0) { e = av; x = bv; } else if (av !== e || bv !== x) same = false; n++; });
    var off = n > 1 && same && (e || x), lab = sc.querySelector(".dts-r"); sc.classList.toggle("dts-off", !!off); sc.classList.toggle("dts-edit", ed);
    if (lab) { lab.hidden = !off; lab.textContent = off ? "\u00b7 " + (e ? fmtDate(e) : "") + " \u2013 " + (x ? fmtDate(x) : "open") : ""; } }
  Array.prototype.forEach.call(document.querySelectorAll(".rc-sch"), expApply);
  function pcLabel(sc) { var l = Array.prototype.map.call(sc.querySelectorAll(".pcb.on"), function (b) { return b.dataset.p; }), m = sc.querySelector(".pcm b"); if (m) m.textContent = l.length > 2 ? l.length + " columns" : l.join(", "); }
  function numOf(td) { var i = td.querySelector("input"), v = (i ? i.value : td.textContent).replace(/[$,\s]/g, ""); return v === "" || isNaN(v) ? null : parseFloat(v); }
  /* one rate column: each lane is compared with the same lane's earlier rate (the row with the next-older Effective date) */
  function laneChg(sc, ch) { var g = {}, rows = Array.prototype.slice.call(sc.querySelectorAll("tbody tr")); ch[0].textContent = "Chg"; ch[1].textContent = "%";
    Array.prototype.forEach.call(sc.querySelectorAll("th.chg, td.chg"), function (e) { e.classList.remove("pc-none"); });
    function tx(r, f) { var td = r.querySelector('td[data-f="' + f + '"]'), i = td && td.querySelector("input"); return ((i ? i.value : td ? td.textContent : "") || "").trim().toLowerCase(); }
    function iso(r) { var td = r.querySelector('td[data-f="effective"]'), i = td && td.querySelector("input"); return (i ? i.value : td ? td.dataset.iso : "") || ""; }
    rows.forEach(function (r) { var k = tx(r, "origin") + "|" + tx(r, "destination"); (g[k] = g[k] || []).push(r); });
    Object.keys(g).forEach(function (k) { var l = g[k].sort(function (a, b) { return iso(a) < iso(b) ? -1 : iso(a) > iso(b) ? 1 : 0; });
      l.forEach(function (r, n) { var tds = r.querySelectorAll("td.chg"), p = r.querySelector("td[data-p]"); if (tds.length < 2 || !p) return; tds[0].textContent = tds[1].textContent = ""; tds[0].classList.remove("up", "dn"); tds[1].classList.remove("up", "dn");
        if (!n) return; var q = l[n - 1].querySelector("td[data-p]"), a = q ? numOf(q) : null, b = numOf(p); if (a === null || b === null) return;
        var d = b - a, cl = d > 0 ? "up" : d < 0 ? "dn" : ""; if (cl) { tds[0].classList.add(cl); tds[1].classList.add(cl); }
        tds[0].textContent = (d > 0 ? "+" : d < 0 ? "-" : "") + "$" + Math.abs(d).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }); tds[1].textContent = a !== 0 ? (d > 0 ? "+" : d < 0 ? "-" : "") + Math.abs(d / a * 100).toFixed(1) + "%" : ""; }); }); }
  function chgApply(sc) { var hs = sc.querySelectorAll("thead th[data-p]"), ch = sc.querySelectorAll("th.chg"); if (!ch.length) return; if (hs.length === 1 && sc.dataset.kind === "LANE") { laneChg(sc, ch); return; } var last = -1, i;
    for (i = 0; i < hs.length; i++) if (!hs[i].classList.contains("pc-off")) last = i;
    // two or more rate columns showing: each shows its increase over the column before it (shown beside the rate), and the Chg / % columns step aside
    var vis = []; for (i = 0; i < hs.length; i++) if (!hs[i].classList.contains("pc-off")) vis.push(i);
    var money2 = function (v) { return Math.abs(v).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    Array.prototype.forEach.call(sc.querySelectorAll("td[data-d]"), function (td) { td.removeAttribute("data-d"); td.classList.remove("dup", "ddn"); td.removeAttribute("title"); });
    if (vis.length >= 2) { Array.prototype.forEach.call(sc.querySelectorAll("th.chg, td.chg"), function (e) { e.classList.add("pc-none"); });
      Array.prototype.forEach.call(sc.querySelectorAll("tbody tr"), function (r) { var c = r.querySelectorAll("td[data-p]"); if (c.length <= vis[vis.length - 1]) return;
        for (var k = 1; k < vis.length; k++) { var pa = c[vis[k - 1]], pb = c[vis[k]], a = numOf(pa), b = numOf(pb); if (a === null || b === null) continue; var d = b - a, pct = a !== 0 ? d / a * 100 : null, sg = d > 0 ? "+" : d < 0 ? "-" : "";
          pb.dataset.d = d === 0 ? "\u2013" : vis.length > 3 ? (pct === null ? "" : sg + Math.abs(pct).toFixed(1) + "%") : sg + "$" + money2(d) + (pct === null ? "" : " " + Math.abs(pct).toFixed(1) + "%");
          pb.title = "vs " + hs[vis[k - 1]].dataset.p + ": " + (d === 0 ? "no change" : sg + "$" + money2(d) + (pct === null ? "" : " (" + sg + Math.abs(pct).toFixed(1) + "%)") + " from $" + money2(a)); if (d > 0) pb.classList.add("dup"); else if (d < 0) pb.classList.add("ddn"); } });
      return; }
    var on = last > 0; Array.prototype.forEach.call(sc.querySelectorAll("th.chg, td.chg"), function (e) { e.classList.toggle("pc-none", !on); });
    if (!on) return; ch[0].textContent = "Change vs " + hs[last - 1].dataset.p; ch[1].textContent = "%";
    Array.prototype.forEach.call(sc.querySelectorAll("tbody tr"), function (r) { var tds = r.querySelectorAll("td.chg"), c = r.querySelectorAll("td[data-p]"); if (tds.length < 2 || c.length <= last) return;
      var a = numOf(c[last - 1]), b = numOf(c[last]); tds[0].textContent = tds[1].textContent = ""; tds[0].classList.remove("up", "dn"); tds[1].classList.remove("up", "dn");
      if (a === null || b === null) return; var d = b - a, cl = d > 0 ? "up" : d < 0 ? "dn" : ""; if (cl) { tds[0].classList.add(cl); tds[1].classList.add(cl); }
      tds[0].textContent = (d > 0 ? "+" : d < 0 ? "-" : "") + "$" + Math.abs(d).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }); tds[1].textContent = a !== 0 ? (d > 0 ? "+" : d < 0 ? "-" : "") + Math.abs(d / a * 100).toFixed(1) + "%" : ""; }); }
  function pcApply(sc) { pcLabel(sc); var on = {}; Array.prototype.forEach.call(sc.querySelectorAll(".pcb.on"), function (b) { on[b.dataset.p] = 1; }); Array.prototype.forEach.call(sc.querySelectorAll("th[data-p], td[data-p]"), function (e) { e.classList.toggle("pc-off", !on[e.dataset.p]); }); chgApply(sc); }
  function pcList(sc) { return Array.prototype.map.call(sc.querySelectorAll(".pcb.on"), function (b) { return b.dataset.p; }); }
  function pcSave(sc, extra) { try { var l = pcList(sc); if (extra && l.indexOf(extra) < 0) l.push(extra); sessionStorage.setItem("rcpc" + sc.dataset.sid, JSON.stringify(l)); } catch (er) { } }
  Array.prototype.forEach.call(document.querySelectorAll(".rc-sch"), function (sc) { try { var l = JSON.parse(sessionStorage.getItem("rcpc" + sc.dataset.sid) || "null"); if (l && l.length) { var any = false; Array.prototype.forEach.call(sc.querySelectorAll(".pcb"), function (b) { if (l.indexOf(b.dataset.p) >= 0) any = true; }); if (any) { Array.prototype.forEach.call(sc.querySelectorAll(".pcb"), function (b) { b.classList.toggle("on", l.indexOf(b.dataset.p) >= 0); }); pcApply(sc); } } } catch (er) { } });
  Array.prototype.forEach.call(document.querySelectorAll(".rc-sch"), function (sc) { pcLabel(sc); chgApply(sc); });
  document.addEventListener("click", function (e) { var m = e.target.closest ? e.target.closest(".pcm") : null; Array.prototype.forEach.call(document.querySelectorAll(".rc-pcs.open"), function (p) { if (!m || p !== m.parentNode) { if (!(e.target.closest && e.target.closest(".pcpop") && p.contains(e.target))) p.classList.remove("open"); } }); if (m) m.parentNode.classList.toggle("open"); });
  host.addEventListener("keydown", function (e) { var i = e.target; if (!i.classList || !i.classList.contains("pNew")) return; var sc = sch(i); if (e.key === "Enter") { e.preventDefault(); sc.querySelector(".pAdd").click(); } else if (e.key === "Escape") { i.value = ""; i.hidden = true; sc.querySelector(".pAdd").textContent = "+ Rate column"; } });
  var ROWV = '<button type="button" class="fs-xb tedit">Edit</button><button type="button" class="fs-xb del idel">Delete</button>', ROWE = '<button type="button" class="fs-xb pri isave">Save</button><button type="button" class="fs-xb icancel">Cancel</button>';
  function money(v) { v = (v || "").trim(); if (v === "") return ""; var n = parseFloat(v.replace(/[$,]/g, "")); if (isNaN(n)) return v; var x = Math.abs(n).toFixed(4); while (x.slice(-1) === "0" && x.length - x.indexOf(".") - 1 > 2) x = x.slice(0, -1); var q = x.split("."); q[0] = q[0].replace(/\B(?=(\d{3})+(?!\d))/g, ","); return (n < 0 ? "-" : "") + "$" + q.join("."); }
  function fmtDate(iso) { if (!iso) return ""; var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso); if (!m) return iso; return ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][parseInt(m[2], 10) - 1] + " " + parseInt(m[3], 10) + ", " + m[1]; }
  function rowEdit(tr) { Array.prototype.forEach.call(tr.querySelectorAll("td[data-f], td[data-p]"), function (td) { var v = td.textContent, i = document.createElement("input"), nf = td.dataset.f === "alloc_tons" || td.dataset.f === "backup_rate"; i.type = "text"; i.value = (td.hasAttribute("data-p") || nf) ? v.replace(/[$,]/g, "") : v; td._o = v;
      if (td.classList.contains("dt")) { i.type = "date"; i.value = td.dataset.iso || ""; td._iso = td.dataset.iso || ""; i.style.width = "128px"; }
      if (td.classList.contains("dt")) { } else if (td.hasAttribute("data-p") || nf) i.style.width = "78px"; else if (td.dataset.f === "mile_from" || td.dataset.f === "mile_to") i.style.width = "60px"; else i.maxLength = td.dataset.f === "notes" ? 300 : 120; td.textContent = ""; td.appendChild(i); });
    tr.querySelector(".act").innerHTML = ROWE; var f = tr.querySelector("input"); if (f) f.focus(); dtsApply(sch(tr)); }
  function rowView(tr, cancel) { Array.prototype.forEach.call(tr.querySelectorAll("td[data-f], td[data-p]"), function (td) { var i = td.querySelector("input"); if (!i) return; if (td.classList.contains("dt")) { var iso = cancel ? (td._iso || "") : i.value; td.dataset.iso = iso; td.textContent = fmtDate(iso); td.classList.remove("exp-past", "exp-soon"); if (td.dataset.f === "expires" && iso) { var dd = Math.round((new Date(iso + "T00:00:00") - new Date(new Date().toDateString())) / 864e5); if (dd < 0) td.classList.add("exp-past"); else if (dd <= 90) td.classList.add("exp-soon"); } return; }
      td.textContent = cancel ? (td._o || "") : (td.hasAttribute("data-p") || td.dataset.f === "backup_rate" ? money(i.value) : td.dataset.f === "alloc_tons" ? (isNaN(parseFloat(i.value.replace(/,/g, ""))) ? "" : Math.round(parseFloat(i.value.replace(/,/g, ""))).toLocaleString("en-US")) : i.value.trim()); }); tr.querySelector(".act").innerHTML = ROWV; }
  host.addEventListener("click", function (e) { var t = e.target, sc = sch(t); if (!sc) return;
    if (t.closest("thead") && !t.classList.contains("px")) { var sth = t.closest("th"); if (sth && sth.nextElementSibling) sortCol(sc, sth); }
    if (t.classList.contains("pcb")) { var onN = sc.querySelectorAll(".pcb.on").length; if (t.classList.contains("on") && onN < 2) return; t.classList.toggle("on"); pcApply(sc); pcSave(sc); }
    if (t.classList.contains("xfb")) { try { sessionStorage.setItem("rcxf" + sc.dataset.sid, showExp(sc) ? "0" : "1"); } catch (er) { } expApply(sc); }
    if (t.classList.contains("tedit")) rowEdit(t.closest("tr"));
    if (t.classList.contains("icancel")) { var cr = t.closest("tr"); if (!cr.dataset.id) cr.remove(); else { rowView(cr, true); expApply(sc); } }
    if (t.classList.contains("isave")) { var tr2 = t.closest("tr"), d = { action: "item_save", schedule_id: sc.dataset.sid }, ps = [];
      Array.prototype.forEach.call(tr2.querySelectorAll("td[data-f], td[data-p]"), function (td) { var i = td.querySelector("input"); if (!i) return; if (td.hasAttribute("data-p")) ps.push([td.getAttribute("data-p"), i.value, td._o || ""]); else d[td.dataset.f] = i.value; });
      if (!(d.origin || d.destination || d.mile_from)) { alert("Enter the origin and destination, or the mileage band, first"); return; } if (tr2.dataset.id) d.item_id = tr2.dataset.id;
      post(d).then(function (j) { if (!tr2.dataset.id) tr2.dataset.id = j.item_id; var chain = Promise.resolve();
        ps.forEach(function (p) { if (p[1].replace(/[$,\s]/g, "") !== p[2].replace(/[$,\s]/g, "")) chain = chain.then(function () { return post({ action: "price_save", item_id: tr2.dataset.id, period: p[0], rate: p[1] }); }); });
        return chain; }).then(function () { rowView(tr2, false); expApply(sc); chgApply(sc); }).catch(fail); }
    if (t.classList.contains("iAdd")) { var isM = sc.dataset.kind === "MILEAGE", ths = sc.querySelectorAll("thead th[data-p]"), tr = document.createElement("tr"), h = "";
      h += isM ? '<td class="n" data-f="mile_from"></td><td class="n" data-f="mile_to"></td>' : '<td data-f="origin"></td><td data-f="destination"></td>'; if (sc.querySelector("th[data-lf=alloc_tons]")) h += '<td class="n" data-f="alloc_tons"></td>';
      Array.prototype.forEach.call(ths, function (th) { h += '<td class="n' + (th.classList.contains("pc-off") ? " pc-off" : "") + '" data-p="' + th.dataset.p.replace(/"/g, "&quot;") + '"></td>'; }); if (sc.querySelector("th.chg")) h += '<td class="n chg"></td><td class="n chg"></td>'; if (sc.querySelector("th[data-lf=backup_origin]")) h += '<td data-f="backup_origin"></td><td class="n" data-f="backup_rate"></td>';
      var todayIso = new Date().toISOString().slice(0, 10), nowD = new Date(), ti = nowD.getFullYear() + "-" + ("0" + (nowD.getMonth() + 1)).slice(-2) + "-" + ("0" + nowD.getDate()).slice(-2);
      tr.innerHTML = h + '<td class="dt" data-f="effective" data-iso="' + ti + '">' + fmtDate(ti) + '</td><td class="dt" data-f="expires" data-iso=""></td>' + (sc.querySelector("th[data-lf=tmw_id]") ? '<td data-f="tmw_id"></td>' : '<td class="nt" data-f="notes"></td>') + '<td class="act"></td>'; sc.querySelector("tbody").appendChild(tr); rowEdit(tr); }
    if (t.classList.contains("idel")) { var r = t.closest("tr"); if (!r.dataset.id) { r.remove(); return; } if (!confirm("Delete this row and its rates?")) return; post({ action: "item_delete", item_id: r.dataset.id }).then(function () { r.remove(); expApply(sc); }).catch(fail); }
    if (t.classList.contains("pAdd")) { var pn = sc.querySelector(".pNew"); if (pn.hidden) { pn.hidden = false; t.textContent = "Add"; pn.focus(); return; } var v = pn.value.trim(); if (!v) { pn.focus(); return; }
      var eff = /^\d{4}-\d{2}-\d{2}$/.test(v) ? v : ""; pcSave(sc, v); post({ action: "period_add", schedule_id: sc.dataset.sid, period: v, effective: eff }).then(function () { location.reload(); }).catch(fail); }
    if (t.classList.contains("px")) { var th = t.closest("th"); if (!confirm("Delete the " + th.dataset.p + " column of rates?")) return; post({ action: "period_delete", schedule_id: sc.dataset.sid, period: th.dataset.p }).then(function () { location.reload(); }).catch(fail); }
    if (t.classList.contains("hrb")) { var hrw = t.closest("tr"); post({ action: "item_unit", item_id: hrw.dataset.id, rate_unit: t.dataset.on === "1" ? "" : "per hour" }).then(function () { location.reload(); }).catch(fail); }
    if (t.classList.contains("sUnitEdit")) { var nu = prompt("What are the rates in this table per?  For example: per hour, per load, per ton.\nLeave empty for no unit.", t.dataset.unit || ""); if (nu === null) return; post({ action: "schedule_save", schedule_id: sc.dataset.sid, kind: "LANE", title: t.dataset.title, rate_unit: nu.trim() }).then(function () { location.reload(); }).catch(fail); }
    if (t.classList.contains("sDel")) { if (!confirm("Delete this whole rate table and all its rates? This cannot be undone.")) return; post({ action: "schedule_delete", schedule_id: sc.dataset.sid }).then(function () { location.reload(); }).catch(fail); } });
  $("sOpen").addEventListener("click", function () { var pop = $("rcAddSched"); pop.hidden = !pop.hidden; if (!pop.hidden) $("sTitle").focus(); });
  $("sCancel").addEventListener("click", function () { $("rcAddSched").hidden = true; });
  document.addEventListener("click", function (e) { var pop = $("rcAddSched"); if (pop && !pop.hidden && !e.target.closest(".rc-addwrap")) pop.hidden = true; });
  $("sAdd").addEventListener("click", function () { var ti = $("sTitle").value.trim(); if (!ti) { alert("Enter a title for the rate table"); return; }
    post({ action: "schedule_save", customer_id: CID, kind: $("sKind").value, title: ti, rate_unit: $("sUnit").value }).then(function () { location.reload(); }).catch(fail); });
  // tiles: Expand / Collapse (the tile fills the page, the others step aside)
  var stack = document.querySelector(".fx-stack");
  document.addEventListener("click", function (e) { var b = e.target.closest ? e.target.closest(".tx-xb") : null;
    if (b) { var c = b.closest(".fx-card"), on = c.classList.toggle("open"); b.textContent = on ? "Collapse" : "Expand"; stack.classList.toggle("has-open", on);
      if (c.parentNode !== stack) c.parentNode.classList.toggle("has-open-in", on); if (on) window.scrollTo(0, 0); }
  });
  // ---- lane summary: one year at a time ----
  (function () { var pop = $("stPop"); if (!pop) return; var tbl = $("stTbl"), btns = Array.prototype.slice.call(pop.querySelectorAll(".syb")), key = "rcsy" + CID, tb = tbl.querySelector("tbody");
    var rows = Array.prototype.slice.call(tb.querySelectorAll("tr")); rows.forEach(function (r, i) { r._i = i; });
    function sel() { return btns.filter(function (b) { return b.classList.contains("on"); }).map(function (b) { return b.dataset.y; }); }
    function show() { var ys = sel(), multi = ys.length > 1, n = 0, vis = [];
      rows.forEach(function (r) { var on = ys.indexOf(r.dataset.y) >= 0; r.hidden = !on; if (on) vis.push(r); });
      // compare: the totals first (newest year first), then each lane with its years together; one year: as loaded
      vis.sort(function (a, b) { var at = a.classList.contains("tot"), bt = b.classList.contains("tot"); if (at !== bt) return at ? -1 : 1; if (at) return b.dataset.y - a.dataset.y; if (!multi) return a._i - b._i; var la = a.cells[1].textContent, lb = b.cells[1].textContent; return la < lb ? -1 : la > lb ? 1 : b.dataset.y - a.dataset.y; });
      vis.forEach(function (r) { tb.appendChild(r); if (!r.classList.contains("tot")) n++; });
      rows.forEach(function (r) { if (r.hidden) tb.appendChild(r); });
      tbl.classList.toggle("sy1", !multi); $("stN").textContent = (multi ? new Set(vis.filter(function (r) { return !r.classList.contains("tot"); }).map(function (r) { return r.cells[1].textContent; })).size : n) + " lanes";
      var l = $("stN").parentNode.parentNode.querySelector(".pcm b"); if (l) l.textContent = ys.length > 2 ? ys.length + " years" : ys.join(", ");
      try { sessionStorage.setItem(key, JSON.stringify(ys)); } catch (er) { } }
    var saved = null; try { saved = JSON.parse(sessionStorage.getItem(key) || "null"); } catch (er) { }
    btns.forEach(function (b, i) { b.classList.toggle("on", saved && saved.length ? saved.indexOf(b.dataset.y) >= 0 : i === 0); });
    if (!sel().length) btns[0].classList.add("on");
    pop.addEventListener("click", function (e) { var b = e.target.closest ? e.target.closest(".syb") : null; if (!b) return; if (b.classList.contains("on") && sel().length < 2) return; b.classList.toggle("on"); show(); });
    show(); })();
  // ---- click a lane in the rate table: the Lane summary shows that lane only ----
  (function () { var card = $("rcStats"); if (!card) return; var tbl = $("stTbl"), orig = tbl.querySelector("tbody"), lane = document.createElement("tbody"), n = $("stN"), rst = $("stReset"), cur = null, data = null; lane.hidden = true; tbl.appendChild(lane);
    var ny = function (v) { return Number(v).toLocaleString("en-US", { maximumFractionDigits: 0 }); }, nm = function (v) { return "$" + ny(v); };
    function years() { return Array.prototype.map.call(card.querySelectorAll(".syb.on"), function (b) { return b.dataset.y; }); }
    function draw() { if (!data) return; var ys = years(), h = "", k = 0; data.rows.forEach(function (r) { if (ys.indexOf(String(r.y)) < 0) return; k++;
        h += '<tr class="lrow"><td class="yc">' + r.y + '</td><td title="Matched on ' + data.by + (data.backup ? "; also loads from the backup plant " + data.backup : "") + '"></td><td class="n">' + ny(r.b) + '</td><td class="n">' + ny(r.l) + '</td><td class="n">' + ny(r.w) + '</td><td class="n">' + ny(r.n) + '</td><td class="n">' + nm(r.h) + '</td><td class="n">' + nm(r.f) + '</td><td class="n">' + nm(r.a) + '</td><td class="n">' + nm(r.h + r.f + r.a) + '</td><td class="n">' + (r.w ? "$" + (r.h / r.w).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : "") + "</td></tr>"; });
      lane.innerHTML = h || '<tr class="lrow"><td colspan="11" style="color:#7b8794;padding:6px 8px">No completed loads on this lane in the years shown' + (data.rows.length ? " (try another year)" : "") + ".</td></tr>";
      Array.prototype.forEach.call(lane.querySelectorAll("tr.lrow td:nth-child(2)"), function (td) { td.textContent = data.lane; });
      n.innerHTML = "<b>" + data.lane.replace(/&/g, "&amp;").replace(/</g, "&lt;") + "</b> &middot; by " + data.by; }
    function clear() { if (cur) cur.classList.remove("lsel"); cur = null; data = null; lane.hidden = true; lane.innerHTML = ""; orig.hidden = false; rst.hidden = true; var o = n.getAttribute("data-all"); if (o !== null) n.textContent = o; }
    rst.addEventListener("click", clear);
    card.querySelector("#stPop").addEventListener("click", function () { setTimeout(draw, 0); });
    document.addEventListener("click", function (e) { var td = e.target.closest ? e.target.closest(".rc-sch[data-kind=LANE] tbody td") : null; if (!td || e.target.closest("button, a, input, select, textarea")) return;
      var tr = td.parentNode; if (!tr.dataset.id || tr.querySelector("input, select, textarea") || window.getSelection().toString()) return;
      if (tr === cur) { clear(); return; }
      if (n.getAttribute("data-all") === null) n.setAttribute("data-all", n.textContent);
      fetch(location.pathname + "?id=" + CID + "&lanesum=" + encodeURIComponent(tr.dataset.id), { credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (j) { if (!j.success) throw new Error(j.error || "Not found");
        if (cur) cur.classList.remove("lsel"); cur = tr; tr.classList.add("lsel"); data = j; orig.hidden = true; lane.hidden = false; rst.hidden = false; draw(); }).catch(fail); }); })();
  // ---- terms ----
  var tb = $("tBody");
  var VIEW = '<span class="act"><button type="button" class="fs-xb tedit">Edit</button><button type="button" class="fs-xb del tdel">Delete</button></span>', EDIT = '<span class="act"><button type="button" class="fs-xb pri tsave">Save</button><button type="button" class="fs-xb tcancel">Cancel</button></span>';
  function grow(t) { t.style.height = "auto"; t.style.height = (t.scrollHeight + 2) + "px"; }
  function tEdit(d) { var tx = d.querySelector(".tx"); if (!tx) return; var ta = document.createElement("textarea"); ta.value = tx.textContent; d._orig = tx.textContent; tx.replaceWith(ta); d.querySelector(".act").outerHTML = EDIT; grow(ta); ta.focus(); }
  function tView(d, text) { var ta = d.querySelector("textarea"); if (!ta) return; var tx = document.createElement("div"); tx.className = "tx"; tx.textContent = text; ta.replaceWith(tx); d.querySelector(".act").outerHTML = VIEW; }
  function tRow() { var d = document.createElement("div"); d.className = "rc-term"; d.dataset.id = ""; d.innerHTML = '<b></b><div class="tx"></div>' + VIEW; return d; }
  function renum() { Array.prototype.forEach.call(tb.querySelectorAll(".rc-term"), function (d, i) { d.querySelector("b").textContent = (i + 1) + "."; }); $("tNone").hidden = tb.children.length > 0; }
  $("tAdd").addEventListener("click", function () { var d = tRow(); tb.appendChild(d); renum(); tEdit(d); });
  tb.addEventListener("input", function (e) { if (e.target.tagName === "TEXTAREA") grow(e.target); });
  tb.addEventListener("click", function (e) { var d = e.target.closest(".rc-term"); if (!d) return;
    if (e.target.classList.contains("tedit")) tEdit(d);
    if (e.target.classList.contains("tcancel")) { if (!d.dataset.id) { d.remove(); renum(); } else tView(d, d._orig); }
    if (e.target.classList.contains("tsave")) { var v = d.querySelector("textarea").value; post({ action: "term_save", term_id: d.dataset.id || "", customer_id: CID, text: v }).then(function (j) { d.dataset.id = j.term_id; tView(d, v.trim()); }).catch(fail); }
    if (e.target.classList.contains("tdel")) { if (!d.dataset.id) { d.remove(); renum(); return; } if (!confirm("Delete this clause?")) return; post({ action: "term_delete", term_id: d.dataset.id }).then(function () { d.remove(); renum(); }).catch(fail); } });
})();
</script>
<?php endif; ?>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
