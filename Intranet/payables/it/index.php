<?php
/**
 * IT Payables (read-only viewer). Data comes from the one-time import of IT_Payables.xlsx (sql/111 + sql/112):
 *   dbo.ITVendor -> dbo.ITAccount (one per Company ID) -> dbo.ITService (+ dbo.ITServiceRate history)
 *   dbo.ITInvoice -> dbo.ITInvoiceLine
 * Tabs: Invoices, Vendors & accounts, Services & rates.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('payables-it');

$tab = in_array($_GET['tab'] ?? '', ['inv', 'acct', 'svc', 'ren'], true) ? $_GET['tab'] : 'inv';
$show = ($_GET['show'] ?? '') === 'upcoming' ? 'upcoming' : 'all';
$year = preg_match('/^\d{4}$/', (string)($_GET['year'] ?? '')) ? (int)$_GET['year'] : 0;
$ast = in_array($_GET['ast'] ?? '', ['all', 'active', 'inactive'], true) ? $_GET['ast'] : 'active';
$month = max(0, min(12, (int)($_GET['month'] ?? 0)));
$groupSel = [];   // grouping levels, in the order they were picked (e.g. vendor,year)
foreach (explode(',', (string)($_GET['group'] ?? '')) as $gx) { if (in_array($gx, ['year', 'month', 'vendor', 'account'], true) && !in_array($gx, $groupSel, true)) $groupSel[] = $gx; }
$group = implode(',', $groupSel);
$sgSel = [];   // grouping levels on the Services & rates tab
foreach (explode(',', (string)($_GET['sg'] ?? '')) as $gx) { if (in_array($gx, ['vendor', 'account', 'billing', 'status'], true) && !in_array($gx, $sgSel, true)) $sgSel[] = $gx; }
$sg = implode(',', $sgSel);
$bt = in_array($_GET['bt'] ?? '', ['Fixed', 'Variable', 'Usage'], true) ? $_GET['bt'] : '';
$vendor = (int)($_GET['vendor'] ?? 0);
$acctQ = substr(trim((string)($_GET['acct'] ?? '')), 0, 20);
$stype = substr(trim((string)($_GET['stype'] ?? '')), 0, 60);
$q = substr(trim((string)($_GET['q'] ?? '')), 0, 60);
// date selector (same presets as the telematics reports, without Today / Yesterday): dr = preset, df / dt = the range
$okD = function ($v) { $d = DateTime::createFromFormat('Y-m-d', (string)$v); return $d && $d->format('Y-m-d') === $v ? $v : ''; };
$dr = in_array($_GET['dr'] ?? '', ['custom', 'thisweek', 'thismonth', 'thisyear', 'lastyear'], true) ? $_GET['dr'] : '';
$dFrom = $okD($_GET['df'] ?? ''); $dTo = $okD($_GET['dt'] ?? '');
$tzT = new DateTimeZone('America/Toronto'); $todayT = new DateTime('now', $tzT);
if ($dr === 'thisweek') { $dFrom = (clone $todayT)->modify('monday this week')->format('Y-m-d'); $dTo = $todayT->format('Y-m-d'); }
elseif ($dr === 'thismonth') { $dFrom = $todayT->format('Y-m-01'); $dTo = $todayT->format('Y-m-d'); }
elseif ($dr === 'thisyear') { $dFrom = $todayT->format('Y-01-01'); $dTo = $todayT->format('Y-m-d'); }
elseif ($dr === 'lastyear') { $ly = (int)$todayT->format('Y') - 1; $dFrom = $ly . '-01-01'; $dTo = $ly . '-12-31'; }
elseif ($dFrom !== '' || $dTo !== '') $dr = 'custom';
$loadError = null; $vendors = []; $accts = []; $years = []; $stypes = [];
$trend = []; $invoices = []; $lines = []; $tot = ['n' => 0, 'sub' => 0, 'tax' => 0, 'total' => 0];
$services = []; $rates = []; $steps = []; $lastInv = []; $addSvc = []; $addHist = []; $addLast = []; $hasTerm = false; $lastBill = [];
$LIMIT = 500; $truncated = false;

try {
    $pdo = get_pdo();
    $hasFN = (int)$pdo->query("SELECT ISNULL(COL_LENGTH('dbo.ITVendor', 'FormerNames'), 0)")->fetchColumn() > 0;   // sql/167 adds ITVendor.FormerNames
    $siteSql = "CASE WHEN LEFT(LTRIM(a.Site), 1) = '.' THEN LTRIM(SUBSTRING(LTRIM(a.Site), 2, 200)) ELSE LTRIM(RTRIM(a.Site)) END";   // 'Prescott' and '.Prescott' show as one site
    $vendors = $pdo->query("SELECT VendorID, VendorName, RemitAddress, Notes, Active, " . ($hasFN ? "FormerNames" : "CAST(NULL AS nvarchar(400)) AS FormerNames") . " FROM dbo.ITVendor ORDER BY VendorName")->fetchAll(PDO::FETCH_ASSOC);
    $accts = $pdo->query("SELECT a.AccountCode, a.VendorID, v.VendorName, " . $siteSql . " AS Site, a.ServiceType, a.AccountNumber, a.ServiceAddress, a.Notes, a.Active, " . ($hasFN ? "v.FormerNames" : "CAST(NULL AS nvarchar(400))") . " AS FormerNames
                          FROM dbo.ITAccount a JOIN dbo.ITVendor v ON v.VendorID = a.VendorID ORDER BY v.VendorName, a.AccountCode")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pdo->query("SELECT DISTINCT YEAR(InvoiceDate) AS Y FROM dbo.ITInvoice ORDER BY Y DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) $years[] = (int)$r['Y'];
    foreach ($accts as $a) { $t = trim((string)$a['ServiceType']); if ($t !== '') $stypes[$t] = true; }
    ksort($stypes);
    foreach ($pdo->query("SELECT AccountCode, CONVERT(varchar(10), MAX(InvoiceDate), 120) AS LastDate, COUNT(*) AS N, SUM(Total) AS Tot FROM dbo.ITInvoice GROUP BY AccountCode")->fetchAll(PDO::FETCH_ASSOC) as $r) $lastInv[$r['AccountCode']] = $r;

    if ($tab === 'inv') {
        $where = []; $par = [];
        if ($year) { $where[] = 'YEAR(i.InvoiceDate) = ?'; $par[] = $year; }
        if ($month) { $where[] = 'MONTH(i.InvoiceDate) = ?'; $par[] = $month; }
        if ($dFrom !== '') { $where[] = 'i.InvoiceDate >= ?'; $par[] = $dFrom; }
        if ($dTo !== '') { $where[] = 'i.InvoiceDate < DATEADD(day, 1, CAST(? AS date))'; $par[] = $dTo; }
        if ($ast === 'active') $where[] = 'a.Active = 1';
        if ($ast === 'inactive') $where[] = 'a.Active = 0';
        if ($vendor) { $where[] = 'a.VendorID = ?'; $par[] = $vendor; }
        if ($acctQ !== '') { $where[] = 'i.AccountCode = ?'; $par[] = $acctQ; }
        if ($stype !== '') { $where[] = 'a.ServiceType = ?'; $par[] = $stype; }
        if ($q !== '') { $where[] = '(i.InvoiceNumber LIKE ? OR i.AccountCode LIKE ? OR v.VendorName LIKE ? OR a.Site LIKE ?' . ($hasFN ? ' OR v.FormerNames LIKE ?' : '') . ' OR EXISTS (SELECT 1 FROM dbo.ITInvoiceLine l WHERE l.InvoiceID = i.InvoiceID AND l.ServiceName LIKE ?))';
            $like = '%' . $q . '%'; array_push($par, $like, $like, $like, $like); if ($hasFN) $par[] = $like; $par[] = $like; }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $fromBase = " FROM dbo.ITInvoice i JOIN dbo.ITAccount a ON a.AccountCode = i.AccountCode JOIN dbo.ITVendor v ON v.VendorID = a.VendorID";
        $from = $fromBase . $w;
        $st = $pdo->prepare("SELECT COUNT(*) AS N, ISNULL(SUM(i.SubTotal),0) AS Sub, ISNULL(SUM(i.Tax),0) AS Tax, ISNULL(SUM(i.Total),0) AS Total" . $from);
        $st->execute($par); $t = $st->fetch(PDO::FETCH_ASSOC);
        $tot = ['n' => (int)$t['N'], 'sub' => (float)$t['Sub'], 'tax' => (float)$t['Tax'], 'total' => (float)$t['Total']];
        $truncated = !$group && $tot['n'] > $LIMIT;
        $lim = $group ? 5000 : $LIMIT;
        $st = $pdo->prepare("SELECT TOP $lim i.InvoiceID, CONVERT(varchar(10), i.InvoiceDate, 120) AS InvoiceDate, i.InvoiceNumber, i.AccountCode, v.VendorName, " . $siteSql . " AS Site, a.ServiceType,
                                    i.SubTotal, i.Tax, i.Total, i.SourceSheet, pv.PrevTotal" . $fromBase
                                  . " LEFT JOIN (SELECT InvoiceID, LAG(Total) OVER (PARTITION BY AccountCode ORDER BY InvoiceDate, InvoiceID) AS PrevTotal FROM dbo.ITInvoice) pv ON pv.InvoiceID = i.InvoiceID" . $w
                                  . " ORDER BY i.InvoiceDate DESC, i.InvoiceID DESC");
        $st->execute($par); $invoices = $st->fetchAll(PDO::FETCH_ASSOC);
        // trend chart: totals per month (the chart derives the yearly view from these), same filters, every invoice
        $st = $pdo->prepare("SELECT YEAR(i.InvoiceDate) AS Y, MONTH(i.InvoiceDate) AS M, COUNT(*) AS N, SUM(i.SubTotal) AS Sub, SUM(i.Tax) AS Tax, SUM(i.Total) AS Total" . $from . " GROUP BY YEAR(i.InvoiceDate), MONTH(i.InvoiceDate) ORDER BY Y, M");
        $st->execute($par);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) $trend[] = [(int)$t['Y'], (int)$t['M'], (int)$t['N'], round((float)$t['Sub'], 2), round((float)$t['Tax'], 2), round((float)$t['Total'], 2)];
        if ($invoices) {
            $ids = implode(',', array_map(function ($r) { return (int)$r['InvoiceID']; }, $invoices));
            foreach ($pdo->query("SELECT LineID, InvoiceID, LineSeq, ServiceID, ServiceName, Quantity, UnitRate, Amount, IsInformational FROM dbo.ITInvoiceLine WHERE InvoiceID IN ($ids) ORDER BY InvoiceID, LineSeq")->fetchAll(PDO::FETCH_ASSOC) as $l)
                $lines[(int)$l['InvoiceID']][] = $l;
        }
        try {   // the services on each account with today's rate, to prefill the Add invoice form
            foreach ($pdo->query("SELECT s.ServiceID, s.AccountCode, s.ServiceName, s.BillingType,
                                         (SELECT TOP 1 r.Rate FROM dbo.ITServiceRate r WHERE r.ServiceID = s.ServiceID AND (r.EffectiveFrom IS NULL OR r.EffectiveFrom <= CAST(GETDATE() AS date)) AND (r.EffectiveTo IS NULL OR r.EffectiveTo >= CAST(GETDATE() AS date)) ORDER BY r.EffectiveFrom DESC) AS Rate
                                  FROM dbo.ITService s WHERE s.Active = 1 ORDER BY s.AccountCode, s.SortOrder, s.ServiceName")->fetchAll(PDO::FETCH_ASSOC) as $r)
                $addSvc[$r['AccountCode']][] = ['id' => (int)$r['ServiceID'], 'n' => $r['ServiceName'], 'b' => $r['BillingType'], 'r' => $r['Rate'] === null ? null : round((float)$r['Rate'], 2)];
        } catch (Throwable $e) { $addSvc = []; }
        try {   // the charge lines on each account's last 6 invoices (one entry per different service + amount, newest first), to pick a line from when adding an invoice
            $seenH = [];
            foreach ($pdo->query("WITH R AS (SELECT InvoiceID, AccountCode, InvoiceDate, ROW_NUMBER() OVER (PARTITION BY AccountCode ORDER BY InvoiceDate DESC, InvoiceID DESC) AS rn FROM dbo.ITInvoice)
                                  SELECT R.AccountCode, R.rn AS Rn, l.ServiceID, l.ServiceName, l.Amount, CONVERT(varchar(10), R.InvoiceDate, 120) AS D
                                  FROM R JOIN dbo.ITInvoiceLine l ON l.InvoiceID = R.InvoiceID
                                  WHERE R.rn <= 6 AND l.IsInformational = 0
                                  ORDER BY R.AccountCode, R.InvoiceDate DESC, R.InvoiceID DESC, l.LineSeq")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $amt = round((float)$r['Amount'], 2);
                if ((int)$r['Rn'] === 1) $addLast[$r['AccountCode']][] = ['id' => $r['ServiceID'] === null ? 0 : (int)$r['ServiceID'], 'n' => (string)$r['ServiceName'], 'a' => $amt, 'd' => $r['D']];   // every line of the newest invoice, to copy as a starting point
                $k = $r['AccountCode'] . '|' . (int)$r['ServiceID'] . '|' . $r['ServiceName'] . '|' . $amt;
                if (isset($seenH[$k])) { $addHist[$r['AccountCode']][$seenH[$k]]['c']++; continue; }
                $seenH[$k] = isset($addHist[$r['AccountCode']]) ? count($addHist[$r['AccountCode']]) : 0;
                $addHist[$r['AccountCode']][] = ['id' => $r['ServiceID'] === null ? 0 : (int)$r['ServiceID'], 'n' => (string)$r['ServiceName'], 'a' => $amt, 'd' => $r['D'], 'c' => 1];
            }
        } catch (Throwable $e) { $addHist = []; $addLast = []; }
    } elseif ($tab === 'svc' || $tab === 'ren') {
        $hasTerm = (bool)$pdo->query("SELECT COL_LENGTH('dbo.ITService', 'TermEnd')")->fetchColumn();   // sql/133
        $services = $pdo->query("SELECT s.ServiceID, s.AccountCode, a.VendorID, a.Active AS AcctActive, v.VendorName, " . $siteSql . " AS Site, s.ServiceName, s.BillingType, s.Active, s.Notes,
                                 " . ($hasTerm ? "CONVERT(varchar(10), s.TermStart, 120) AS TermStart, CONVERT(varchar(10), s.TermEnd, 120) AS TermEnd" : "CAST(NULL AS varchar(10)) AS TermStart, CAST(NULL AS varchar(10)) AS TermEnd") . "
                                 FROM dbo.ITService s JOIN dbo.ITAccount a ON a.AccountCode = s.AccountCode JOIN dbo.ITVendor v ON v.VendorID = a.VendorID
                                 ORDER BY v.VendorName, s.AccountCode, s.SortOrder, s.ServiceName")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($pdo->query("SELECT RateID, ServiceID, Rate, RateUnit, CONVERT(varchar(10), EffectiveFrom, 120) AS F, CONVERT(varchar(10), EffectiveTo, 120) AS T, Comment, Source
                              FROM dbo.ITServiceRate ORDER BY ServiceID, ISNULL(EffectiveFrom, '1900-01-01'), RateID")->fetchAll(PDO::FETCH_ASSOC) as $r) $rates[(int)$r['ServiceID']][] = $r;
        if ($tab === 'ren') {   // what each service was last billed, as its current cost when no rate is stored
            foreach ($pdo->query("SELECT ServiceID, Amount, D FROM (SELECT l.ServiceID, l.Amount, CONVERT(varchar(10), i.InvoiceDate, 120) AS D,
                                         ROW_NUMBER() OVER (PARTITION BY l.ServiceID ORDER BY i.InvoiceDate DESC, i.InvoiceID DESC, l.LineID DESC) AS rn
                                  FROM dbo.ITInvoiceLine l JOIN dbo.ITInvoice i ON i.InvoiceID = l.InvoiceID WHERE l.ServiceID IS NOT NULL AND l.IsInformational = 0) x WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC) as $r)
                $lastBill[(int)$r['ServiceID']] = ['a' => (float)$r['Amount'], 'd' => $r['D']];
        }
        // Billed history for fixed-price services: each time the amount on the invoices changes (ignoring tiny drift).
        $prev = []; 
        foreach ($pdo->query("SELECT l.ServiceID, CONVERT(varchar(10), i.InvoiceDate, 120) AS D, l.Amount
                              FROM dbo.ITInvoiceLine l JOIN dbo.ITInvoice i ON i.InvoiceID = l.InvoiceID
                              JOIN dbo.ITService s ON s.ServiceID = l.ServiceID
                              WHERE s.BillingType = 'Fixed' AND l.IsInformational = 0 AND l.Amount IS NOT NULL
                              ORDER BY l.ServiceID, i.InvoiceDate, l.LineID")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sid = (int)$r['ServiceID']; $amt = (float)$r['Amount'];
            if (!isset($prev[$sid])) { $prev[$sid] = $amt; $steps[$sid][] = ['d' => $r['D'], 'a' => $amt]; continue; }
            $p = $prev[$sid];
            if (abs($amt - $p) >= max(0.5, 0.01 * abs($p))) { $steps[$sid][] = ['d' => $r['D'], 'a' => $amt]; $prev[$sid] = $amt; }
        }
    }
} catch (Throwable $e) {
    $loadError = safe_err($e);
}
$allServices = $services;
if ($tab === 'ren') $ast = 'all';   // the Renewals tab also lists past and inactive services
if ($tab === 'svc' || $tab === 'ren') {
    $services = array_values(array_filter($services, function ($s) use ($ast, $vendor, $acctQ, $bt, $q) {
        $on = (int)$s['Active'] !== 0 && (int)$s['AcctActive'] !== 0;   // a service is active when it and its account are
        if ($ast === 'active' && !$on) return false;
        if ($ast === 'inactive' && $on) return false;
        if ($vendor && (int)$s['VendorID'] !== $vendor) return false;
        if ($acctQ !== '' && $s['AccountCode'] !== $acctQ) return false;
        if ($bt !== '' && $s['BillingType'] !== $bt) return false;
        if ($q !== '' && stripos($s['ServiceName'] . ' ' . $s['AccountCode'] . ' ' . $s['VendorName'] . ' ' . $s['Site'], $q) === false) return false;
        return true;
    }));
}
$acctShown = $accts;
if ($tab === 'acct') {
    $acctShown = array_values(array_filter($accts, function ($a) use ($ast, $vendor, $stype, $q) {
        if ($ast === 'active' && (int)$a['Active'] === 0) return false;
        if ($ast === 'inactive' && (int)$a['Active'] !== 0) return false;
        if ($vendor && (int)$a['VendorID'] !== $vendor) return false;
        if ($stype !== '' && trim((string)$a['ServiceType']) !== $stype) return false;
        if ($q !== '' && stripos($a['AccountCode'] . ' ' . $a['VendorName'] . ' ' . $a['Site'] . ' ' . $a['ServiceType'] . ' ' . $a['AccountNumber'] . ' ' . $a['ServiceAddress'] . ' ' . $a['FormerNames'], $q) === false) return false;
        return true;
    }));
}
$m = function ($v) { if ($v === null || $v === '') return ''; $f = (float)$v; return ($f < 0 ? '-' : '') . '$' . number_format(abs($f), 2); };
// Rates keep their precision (per-minute rates are like $0.03722398) but never show fewer than 2 decimals.
$rate = function ($v) { if ($v === null || $v === '') return ''; $f = (float)$v; $t = rtrim(number_format(abs($f), 8, '.', ','), '0'); $d = strlen($t) - strpos($t, '.') - 1; if ($d < 2) $t .= str_repeat('0', 2 - $d); return ($f < 0 ? '-' : '') . '$' . $t; };
// change from the previous invoice on the same account: +$12.00 / +1.2%
$chgOf = function ($r) use ($rate) {
    if ($r['PrevTotal'] === null) return ['', ''];
    $d = (float)$r['Total'] - (float)$r['PrevTotal'];
    if (abs($d) < 0.005) return ['', ''];
    $sg = $d > 0 ? '+' : '-';
    return [$sg . '$' . number_format(abs($d), 2), (float)$r['PrevTotal'] != 0 ? $sg . number_format(abs($d) / abs((float)$r['PrevTotal']) * 100, 1) . '%' : ''];
};
$rateRaw = function ($v) { $t = rtrim(number_format((float)$v, 8, '.', ''), '0'); $d = strlen($t) - strpos($t, '.') - 1; return $d < 2 ? $t . str_repeat('0', 2 - $d) : $t; };
$rateRows = [];
if ($tab === 'svc') {
    $dayBefore = function ($d) { return date('Y-m-d', strtotime($d . ' -1 day')); };
    foreach ($services as $sv) {
        $sid = (int)$sv['ServiceID']; $base = ['sid' => $sid, 'v' => $sv['VendorName'], 'a' => $sv['AccountCode'], 'n' => $sv['ServiceName'], 'b' => $sv['BillingType'], 'off' => (int)$sv['Active'] === 0 ? 1 : 0];
        $mine = [];
        $st = $rates[$sid] ?? [];
        foreach ($st as $i => $r) {
            $to = $r['T'];
            if (!$to && isset($st[$i + 1]) && $st[$i + 1]['F']) $to = $dayBefore($st[$i + 1]['F']);
            $mine[] = $base + ['rate' => $rate($r['Rate']), 'unit' => (string)$r['RateUnit'], 'from' => (string)$r['F'], 'to' => (string)$to, 'src' => $r['Source'] ? (string)$r['Source'] : 'Rate', 'der' => 0, 'cm' => (string)$r['Comment'], 'num' => (float)$r['Rate'], 'rid' => (int)$r['RateID'], 'raw' => $rateRaw($r['Rate']), 'rto' => (string)$r['T'], 'ruser' => $r['T'] ? 1 : 0];
        }
        $ds = $steps[$sid] ?? [];
        foreach ($st as $sr) if (($sr['Source'] ?? '') === 'Invoice history') { $ds = []; break; }   // already stored as real rate lines (sql/114)
        foreach ($ds as $i => $p) {
            $mine[] = $base + ['num' => (float)$p['a'], 'rate' => $m($p['a']), 'unit' => 'billed', 'from' => $p['d'], 'to' => isset($ds[$i + 1]) ? $dayBefore($ds[$i + 1]['d']) : '', 'src' => 'Invoices', 'der' => 1, 'cm' => ''];
        }
        if (!$mine) $mine[] = $base + ['rate' => '', 'unit' => '', 'from' => '', 'to' => '', 'src' => 'No rate yet', 'der' => 1, 'cm' => ''];
        usort($mine, function ($x, $y) { $c = strcmp($y['from'] ?: '0000', $x['from'] ?: '0000'); return $c ?: ($x['der'] <=> $y['der']); });
        // change from the previous (older) rate of the same service and unit
        foreach ($mine as $k => $r) {
            $mine[$k]['chg'] = ''; $mine[$k]['pct'] = '';
            if (!isset($r['num'])) continue;
            for ($o = $k + 1; $o < count($mine); $o++) {
                if (!isset($mine[$o]['num']) || $mine[$o]['unit'] !== $r['unit']) continue;
                $diff = $r['num'] - $mine[$o]['num'];
                if (abs($diff) < 0.0000001) break;
                $mine[$k]['chg'] = ($diff > 0 ? '+' : '-') . $rate(abs($diff));
                $mine[$k]['pct'] = $mine[$o]['num'] != 0 ? ($diff > 0 ? '+' : '-') . number_format(abs($diff) / abs($mine[$o]['num']) * 100, 1) . '%' : '';
                break;
            }
        }
        foreach ($mine as $r) $rateRows[] = $r;
    }
}
$breadcrumb = '<a href="' . BASE_URL . '/payables/">Payables</a> / IT Payables';
$tabUrl = function ($t) { return '?tab=' . $t; };
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>IT Payables</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<style>
  .table-wrap{padding:0 4px 24px;} td,th{text-align:left;}
  td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;}
  .tabs{display:flex; gap:6px; padding:10px 16px 0;}
  .tabs a{padding:6px 14px; border:1px solid var(--line); border-bottom:none; border-radius:6px 6px 0 0; background:#eef0f4; color:var(--navy); text-decoration:none; font:600 12.5px 'Helvetica Neue',Arial,sans-serif;}
  .tabs a.on{background:#fff; border-color:var(--navy);}
  tr.inv, tr.drill{cursor:pointer;}
  tr.gdet > td{padding:4px 8px 10px 28px; background:#f6f4ee; white-space:normal;}
  .ord{display:inline-block; background:#fff; color:#12233d; border-radius:8px; padding:0 5px; margin-left:4px; font-size:10px; font-weight:700;} .ln{display:flex; justify-content:space-between; gap:24px; max-width:560px; padding:2px 0; border-bottom:1px solid #e8e4d8;} .ln.info{color:var(--muted); font-style:italic;}
  tr.lines td{background:#faf8f2; padding:6px 8px 10px 36px; white-space:normal;}
  tr.lines table{width:auto; min-width:460px;}
  tr.lines td.inner{padding:3px 10px; border-top:1px solid #e8e4d8; background:transparent;}
  .info{color:var(--muted); font-style:italic;}
  .muted{color:var(--muted);}
  .tag{display:inline-block; font-size:10.5px; padding:1px 7px; border-radius:10px; background:#e6e8ec; color:#5b6472;}
  .tag.off{background:#fdf0dc; color:#8a5314;}
  .step{display:inline-block; margin:1px 10px 1px 0; white-space:nowrap;}
  .note{font:12px 'Helvetica Neue',Arial,sans-serif; color:var(--muted); margin:8px 0;}
  .num-in{width:90px;}
  th{cursor:pointer; user-select:none;} th[data-dir=asc]::after{content:' \25B2'; font-size:8px;} th[data-dir=desc]::after{content:' \25BC'; font-size:8px;}
  tr.acc, tr.rr{cursor:pointer;}
  td.up{color:#8e2c27;} td.dn{color:#2c6e46;}
  #trendBox{background:#fff; border-bottom:1px solid var(--line); padding:10px 16px 14px; position:relative; font-family:'Helvetica Neue',Arial,sans-serif;}
  #trendBox .tb-head{display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-bottom:6px;}
  .linkbtn{background:none; border:none; color:var(--navy); text-decoration:underline; cursor:pointer; font-size:12px;}
  #trendChart svg{display:block; max-width:100%;}
  #trendChart .bar{fill:#2a4a7a;} #trendChart .bar:hover, #trendChart .bar.on{fill:#e8964a;}
  #trendChart .grid{stroke:#e4e0d6; stroke-width:1;} #trendChart text{font:11px 'Helvetica Neue',Arial,sans-serif; fill:#5c6b82;}
  #trendTip{position:absolute; pointer-events:none; background:#12233d; color:#fff; font-size:12px; line-height:1.45; padding:7px 10px; border-radius:6px; z-index:5; white-space:nowrap;}
  #trendTable table{width:auto; min-width:520px;}
  td.up{color:#8e2c27;} td.dn{color:#2c6e46;}   /* a price increase is red, a decrease green */
  tr.der td{color:#55606f;} tr.der td strong{font-weight:500;}
  .addbtn{float:right; padding:6px 14px; border-radius:5px; border:1px solid var(--navy); background:var(--navy); color:#fff; cursor:pointer; font:600 12px 'Helvetica Neue',Arial,sans-serif;}
  #shade{position:fixed; inset:0; background:rgba(18,35,61,.35); z-index:50;}
  #drawer{position:fixed; top:0; right:0; bottom:0; width:430px; max-width:100%; background:#fff; z-index:51; box-shadow:-6px 0 20px rgba(18,35,61,.25); display:flex; flex-direction:column; font-family:'Helvetica Neue',Arial,sans-serif;}
  .lnbtn{display:inline-block; margin:0 0 0 8px; padding:0 7px; line-height:15px; height:16px; box-sizing:border-box; border:1px solid var(--navy); border-radius:4px; background:#fff; color:var(--navy); font:600 10px 'Helvetica Neue',Arial,sans-serif; cursor:pointer; text-decoration:none; vertical-align:baseline; position:relative; top:-1px;} .lnbtn:hover{background:var(--navy); color:#fff;}
  #drawer[hidden], #shade[hidden]{display:none;}
  #drawer .dh{display:flex; justify-content:space-between; align-items:center; padding:14px 18px; background:var(--navy); color:#fff; font-size:15px;}
  #drawer .dh button{background:none; border:none; color:#fff; font-size:24px; cursor:pointer; line-height:1;}
  #drawer .db{padding:14px 18px 24px; overflow:auto; font-size:12.5px;}
  #drawer label{display:block; margin-bottom:10px; color:var(--muted); font-size:11px; text-transform:uppercase; letter-spacing:.04em;}
  #drawer input, #drawer select, #drawer textarea{display:block; width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cdd3dc; border-radius:5px; font:13px 'Helvetica Neue',Arial,sans-serif; color:var(--ink); text-transform:none; letter-spacing:0;}
  #drawer .hint{color:var(--muted); font-size:11.5px; margin:0 0 12px;}
  #drawer .btns{display:flex; gap:8px; align-items:center; margin-bottom:6px;}
  #drawer .btns button{padding:6px 16px; border-radius:5px; border:1px solid #cdd3dc; background:#fff; cursor:pointer; font-size:12.5px;}
  #drawer .btns button.primary{background:var(--navy); color:#fff; border-color:var(--navy);}
  #dMsg{font-size:12px; color:#8e2c27;}
  #drawer h4{margin:16px 0 6px; color:var(--navy); font-size:13px;}
  .hist .he{padding:6px 0; border-top:1px solid var(--line); line-height:1.4; white-space:normal;} .hist .he b{color:var(--navy);} .hist .old{color:#8e2c27;} .hist .new{color:#2c6e46;}
  .pill{display:inline-block; font-size:11px; font-weight:600; padding:1px 9px; border-radius:10px;}
  .pill.on{background:#e3f3e8; color:#2c6e46;} .pill.off{background:#e6e8ec; color:#5b6472;}
  button.tgl{visibility:hidden; margin-left:6px; font-size:11px; padding:2px 8px; border:1px solid var(--line); border-radius:5px; background:#fff; color:var(--navy); cursor:pointer;}
  tr:hover button.tgl, button.tgl:focus{visibility:visible;}
  button.tgl:disabled{opacity:.5;}
  /* stats bar styled like the Lists pages' counts bar: beige strip, small uppercase labels, bold 16px values */
  .stat-bar{display:flex !important; flex-wrap:nowrap; gap:0 !important; align-items:stretch; background:#efece2 !important; border:0 !important; border-bottom:1px solid #d7d2c3 !important; padding:0 !important; height:auto !important; box-sizing:border-box !important; margin:0 !important; overflow-x:auto; min-height:49px !important;}
  .stat-bar .stat{display:block !important; padding:6.75px 18px !important; border:0 !important; border-right:1px solid #d7d2c3 !important; background:none !important; min-width:110px !important; flex-shrink:0;}
  .stat-bar .stat .k{display:block; font-size:9.5px !important; text-transform:uppercase !important; letter-spacing:.07em !important; color:#6b7686 !important; margin:0 !important;}
  .stat-bar .stat .v{display:block; font:700 16px/1.3 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif !important; color:#12233d !important; margin:0 !important;}
  .stat-bar .stat .v.flag{color:#c0392b !important;}
  html body .stat-bar{background:#efece2 !important; border-bottom-color:#d7d2c3 !important;}   /* beats the per-user colour theme, as on the Lists pages */
  html body .stat-bar .stat{border-right-color:#d7d2c3 !important;}
  html body .stat-bar .stat .k{color:#6b7686 !important;} html body .stat-bar .stat .v{color:#12233d !important;}
  #f select.unit-select, #f input.unit-select{height:30px !important; box-sizing:border-box !important; padding-top:0 !important; padding-bottom:0 !important; line-height:normal; font-size:11.5px !important; font-family:'Helvetica Neue',Arial,sans-serif;}   /* search box and date boxes the same height as the dropdowns */
  .stat-bar .stat.tile{cursor:pointer;} .stat-bar .stat.tile:hover{background:#e6e2d4 !important;} .stat-bar .stat.tile.on{background:#dfe8f5 !important; box-shadow:inset 0 -3px 0 #12233d;}
  a.stat.tile{text-decoration:none; color:inherit;}
</style>
</head>
<body data-page="it-payables">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <div class="tabs">
    <a href="<?= $tabUrl('inv') ?>" class="<?= $tab === 'inv' ? 'on' : '' ?>">Invoices</a>
    <a href="<?= $tabUrl('acct') ?>" class="<?= $tab === 'acct' ? 'on' : '' ?>">Vendors &amp; accounts</a>
    <a href="<?= $tabUrl('svc') ?>" class="<?= $tab === 'svc' ? 'on' : '' ?>">Services &amp; rates</a>
    <a href="<?= $tabUrl('ren') ?>" class="<?= $tab === 'ren' ? 'on' : '' ?>">Renewals</a>
  </div>
<?php if ($tab === 'acct'): ?>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <input type="hidden" name="tab" value="acct">
      <div class="control-group"><span class="control-group-label">Search</span>
        <div class="control-group-row"><input type="text" name="q" class="unit-select" style="width:170px;cursor:text" value="<?= h($q) ?>" placeholder="account, site, address"></div></div>
      <div class="control-group"><span class="control-group-label">Status</span>
        <div class="control-group-row"><select name="ast" class="unit-select">
          <option value="active"<?= $ast === 'active' ? ' selected' : '' ?>>Active accounts</option>
          <option value="inactive"<?= $ast === 'inactive' ? ' selected' : '' ?>>Inactive accounts</option>
          <option value="all"<?= $ast === 'all' ? ' selected' : '' ?>>All accounts</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Vendor</span>
        <div class="control-group-row"><select name="vendor" class="unit-select"><option value="">All vendors</option>
          <?php foreach ($vendors as $v): ?><option value="<?= (int)$v['VendorID'] ?>"<?= (int)$v['VendorID'] === $vendor ? ' selected' : '' ?>><?= h($v['VendorName']) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Service type</span>
        <div class="control-group-row"><select name="stype" class="unit-select"><option value="">All types</option>
          <?php foreach (array_keys($stypes) as $t): ?><option value="<?= h($t) ?>"<?= $t === $stype ? ' selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select></div></div>
    </form>
  </header>
<?php
    $cA = 0; $cI = 0; $vSet = []; $nNum = 0;   // tiles count every status (but follow the vendor, type and search filters); each tile sets the Status filter
    foreach ($accts as $ac) {
        if ($vendor && (int)$ac['VendorID'] !== $vendor) continue;
        if ($stype !== '' && trim((string)$ac['ServiceType']) !== $stype) continue;
        if ($q !== '' && stripos($ac['AccountCode'] . ' ' . $ac['VendorName'] . ' ' . $ac['Site'] . ' ' . $ac['ServiceType'] . ' ' . $ac['AccountNumber'] . ' ' . $ac['ServiceAddress'] . ' ' . $ac['FormerNames'], $q) === false) continue;
        if ((int)$ac['Active'] === 0) $cI++; else $cA++;
    }
    foreach ($acctShown as $ac) { $vSet[(int)$ac['VendorID']] = 1; if (trim((string)$ac['AccountNumber']) === '') $nNum++; }
    $tileUrl = function ($st) { $g = $_GET; $g['tab'] = 'acct'; $g['ast'] = $st; return '?' . http_build_query($g); };
?>
  <div class="stat-bar" id="acctStats">
    <a class="stat tile<?= $ast === 'all' ? ' on' : '' ?>" href="<?= h($tileUrl('all')) ?>" title="Show active and inactive accounts"><span class="k">Accounts</span><span class="v"><?= $cA + $cI ?></span></a>
    <a class="stat tile<?= $ast === 'active' ? ' on' : '' ?>" href="<?= h($tileUrl('active')) ?>" title="Click to filter"><span class="k">Active</span><span class="v"><?= $cA ?></span></a>
    <a class="stat tile<?= $ast === 'inactive' ? ' on' : '' ?>" href="<?= h($tileUrl('inactive')) ?>" title="Click to filter"><span class="k">Inactive</span><span class="v<?= $cI ? ' flag' : '' ?>"><?= $cI ?></span></a>
    <div class="stat"><span class="k">Vendors shown</span><span class="v"><?= count($vSet) ?></span></div>
    <div class="stat"><span class="k">Missing account #</span><span class="v<?= $nNum ? ' flag' : '' ?>"><?= $nNum ?></span></div>
  </div>
<?php endif; ?>
<?php if ($tab === 'ren'):
    // monthly and yearly cost from an amount and its unit; a "billed" amount covers the term it was billed for, so it is spread over that term
    $perMY = function ($amt, $unit, $from, $to) {
        if ($amt === null || $amt === '') return [null, null]; $a = (float)$amt; $u = strtolower(trim((string)$unit));
        if ($u === 'per month') return [$a, $a * 12]; if ($u === 'per year') return [$a / 12, $a]; if ($u === 'per quarter') return [$a / 3, $a * 4]; if ($u === 'per week') return [$a * 52 / 12, $a * 52];
        if (($u === 'billed' || $u === 'per invoice') && $from && $to) { $d = (strtotime($to) - strtotime($from)) / 86400 + 1; if ($d >= 28) { $mths = max(1, round($d / 30.4375)); return [$a / $mths, $a / $mths * 12]; } }
        return [null, null];
    };
    $today = strtotime(date('Y-m-d')); $byV = []; $nExp = 0; $nSoon = 0; $nTracked = 0; $nCat = []; $totMo = 0.0; $totYr = 0.0;
    $dayBefore2 = function ($d) { return date('Y-m-d', strtotime($d . ' -1 day')); };
    foreach ($services as $sv) {
        if (empty($sv['TermStart']) && empty($sv['TermEnd'])) continue;
        $sid = (int)$sv['ServiceID']; $dl = !empty($sv['TermEnd']) ? (int)round((strtotime($sv['TermEnd']) - $today) / 86400) : null;
        $past = ($dl !== null && $dl < 0) || (int)$sv['Active'] === 0;
        if ($show === 'upcoming' && $past) continue;
        // current cost: the stored rate in effect today, else the newest stored rate, else what it was last billed
        $cost = ''; $cur = null; $olds = []; $mo = null; $yr = null;
        $st = $rates[$sid] ?? [];
        foreach ($st as $r) { $f = $r['F'] ?: '0000-00-00'; $t = $r['T'] ?: '9999-12-31'; if ($f <= date('Y-m-d') && $t >= date('Y-m-d')) $cur = $r; }
        if (!$cur && $st) { $cur = $st[count($st) - 1]; }
        if ($cur) { $cost = $rate($cur['Rate']) . ' ' . $cur['RateUnit']; list($mo, $yr) = $perMY($cur['Rate'], $cur['RateUnit'], (string)$sv['TermStart'], (string)$sv['TermEnd']); }
        elseif (isset($lastBill[$sid])) { $cost = $m($lastBill[$sid]['a']) . ' billed ' . $lastBill[$sid]['d']; list($mo, $yr) = $perMY($lastBill[$sid]['a'], 'billed', (string)$sv['TermStart'], (string)$sv['TermEnd']); }
        foreach (array_reverse($st) as $r) { if ($cur && (int)$r['RateID'] === (int)$cur['RateID']) continue; $olds[] = ['f' => (string)$r['F'], 't' => (string)$r['T'], 'c' => $rate($r['Rate']) . ' ' . $r['RateUnit'], 'mo' => $perMY($r['Rate'], $r['RateUnit'], (string)$r['F'], (string)$r['T'])[0], 'yr' => $perMY($r['Rate'], $r['RateUnit'], (string)$r['F'], (string)$r['T'])[1]]; }
        if (!$st && !empty($steps[$sid]) && count($steps[$sid]) > 1) {   // no stored rates: the earlier billed amounts stand in for past periods
            $ds = $steps[$sid]; for ($k = count($ds) - 2; $k >= 0; $k--) $olds[] = ['f' => $ds[$k]['d'], 't' => $dayBefore2($ds[$k + 1]['d']), 'c' => $m($ds[$k]['a']) . ' billed', 'mo' => $perMY($ds[$k]['a'], 'billed', $ds[$k]['d'], $dayBefore2($ds[$k + 1]['d']))[0], 'yr' => $perMY($ds[$k]['a'], 'billed', $ds[$k]['d'], $dayBefore2($ds[$k + 1]['d']))[1]];
        }
        $byV[(int)$sv['VendorID']]['name'] = $sv['VendorName'];
        $byV[(int)$sv['VendorID']]['svcs'][] = ['sv' => $sv, 'dl' => $dl, 'past' => $past, 'cost' => $cost, 'olds' => $olds, 'mo' => $mo, 'yr' => $yr];
        $nTracked++; if ($dl !== null && $dl < 0) $nExp++; elseif ($dl !== null && $dl <= 90) $nSoon++;
        $cat = $dl === null ? 'nodate' : ($dl < 0 ? 'exp' : ($dl <= 30 ? 's30' : ($dl <= 90 ? 's90' : 'later'))); $nCat[$cat] = ($nCat[$cat] ?? 0) + 1;
        $byV[(int)$sv['VendorID']]['svcs'][count($byV[(int)$sv['VendorID']]['svcs']) - 1]['cat'] = $cat;
        if (!$past && $mo !== null) { $totMo += $mo; $totYr += $yr; }
    }
    foreach ($byV as $vid => &$g) {   // soonest first; past ones last
        usort($g['svcs'], function ($x, $y) { if ($x['past'] !== $y['past']) return $x['past'] ? 1 : -1; return strcmp((string)$x['sv']['TermEnd'] ?: '9999', (string)$y['sv']['TermEnd'] ?: '9999'); });
        $nx = null; foreach ($g['svcs'] as $s2) if (!$s2['past'] && $s2['dl'] !== null) { $nx = $s2; break; }
        $g['mo'] = 0; $g['yr'] = 0; $g['nm'] = 0; foreach ($g['svcs'] as $s3) if (!$s3['past'] && $s3['mo'] !== null) { $g['mo'] += $s3['mo']; $g['yr'] += $s3['yr']; $g['nm']++; }
        $g['next'] = $nx; $g['npast'] = count(array_filter($g['svcs'], function ($s2) { return $s2['past']; }));
    } unset($g);
    uasort($byV, function ($x, $y) { $a1 = $x['next'] ? $x['next']['sv']['TermEnd'] : '9999-99'; $b1 = $y['next'] ? $y['next']['sv']['TermEnd'] : '9999-99'; return strcmp($a1, $b1) ?: strcasecmp($x['name'], $y['name']); });
    $dlCol = function ($dl) { return $dl === null ? '#5b6472' : ($dl < 0 ? '#8e2c27' : ($dl <= 30 ? '#b3261e' : ($dl <= 90 ? '#a65f00' : '#2f6b3a'))); };
    $dlTxt = function ($dl) { return $dl === null ? '' : ($dl < 0 ? 'expired ' . abs($dl) . ' days ago' : ($dl === 0 ? 'today' : $dl . ' days')); };
?>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <input type="hidden" name="tab" value="ren">
      <div class="control-group"><span class="control-group-label">Search</span>
        <div class="control-group-row"><input type="text" name="q" class="unit-select" style="width:170px;cursor:text" value="<?= h($q) ?>" placeholder="service, account"></div></div>
      <div class="control-group"><span class="control-group-label">Vendor</span>
        <div class="control-group-row"><select name="vendor" class="unit-select"><option value="">All vendors</option>
          <?php foreach ($vendors as $v): ?><option value="<?= (int)$v['VendorID'] ?>"<?= (int)$v['VendorID'] === $vendor ? ' selected' : '' ?>><?= h($v['VendorName']) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Show</span>
        <div class="control-group-row"><select name="show" class="unit-select"><option value="all"<?= $show === 'all' ? ' selected' : '' ?>>Current and past</option><option value="upcoming"<?= $show === 'upcoming' ? ' selected' : '' ?>>Current only</option></select></div></div>
    </form>
  </header>
  <div class="stat-bar" id="renStats">
    <div class="stat tile on" data-cat="" title="Show everything"><span class="k">Tracked</span><span class="v"><?= (int)$nTracked ?></span></div>
    <div class="stat tile" data-cat="exp" title="Click to filter"><span class="k">Expired</span><span class="v<?= !empty($nCat['exp']) ? ' flag' : '' ?>"><?= (int)($nCat['exp'] ?? 0) ?></span></div>
    <div class="stat tile" data-cat="s30" title="Click to filter"><span class="k">Next 30 days</span><span class="v"><?= (int)($nCat['s30'] ?? 0) ?></span></div>
    <div class="stat tile" data-cat="s90" title="Click to filter"><span class="k">31 &ndash; 90 days</span><span class="v"><?= (int)($nCat['s90'] ?? 0) ?></span></div>
    <div class="stat tile" data-cat="later" title="Click to filter"><span class="k">Over 90 days</span><span class="v"><?= (int)($nCat['later'] ?? 0) ?></span></div>
    <div class="stat tile" data-cat="nodate" title="Click to filter"><span class="k">No end date</span><span class="v"><?= (int)($nCat['nodate'] ?? 0) ?></span></div>
    <div class="stat"><span class="k">Current per month</span><span class="v"><?= h($m($totMo)) ?></span></div>
    <div class="stat"><span class="k">Current per year</span><span class="v"><?= h($m($totYr)) ?></span></div>
    <div style="margin-left:auto;display:flex;align-items:center;padding:0 14px;flex-shrink:0"><button type="button" id="tmNew" class="addbtn" style="float:none;margin:0">+ Set a renewal date</button></div>
  </div>
  <div class="body"><div class="table-wrap" style="padding:0 4px">
    <?php if (!$hasTerm): ?><p class="muted" style="font-size:12px">Run sql/133 to turn on renewal tracking.</p><?php endif; ?>
    <div id="tmBox" style="display:none;border:1px solid #cdd3dc;border-radius:8px;background:#fff;padding:0 16px 12px;margin:10px 0 14px;max-width:980px">
      <div id="tmForm" style="display:none;margin-top:12px;padding-top:10px;border-top:1px solid #e3e8ef">
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
          <label style="font-size:11px">Vendor<br><select id="tmVend" class="unit-select" style="min-width:200px"><option value="">Choose&hellip;</option><option value="new">+ A new vendor</option>
            <?php foreach ($vendors as $vd): ?><option value="<?= (int)$vd['VendorID'] ?>"><?= h($vd['VendorName']) ?></option><?php endforeach; ?></select></label>
          <label style="font-size:11px">Service<br><select id="tmSvc" class="unit-select" style="min-width:300px" disabled><option value="">Choose the vendor first</option></select></label>
          <label style="font-size:11px">Started<br><input type="date" id="tmS" class="text-input"></label>
          <label style="font-size:11px">Renews / expires<br><input type="date" id="tmE" class="text-input"></label>
          <button type="button" id="tmSave" class="addbtn" style="float:none">Save</button><button type="button" id="tmCancel" class="linkbtn">Cancel</button><span id="tmMsg" style="font-size:12.5px;color:#8e2c27"></span>
        </div>
        <div id="tmNewV" style="display:none;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-top:8px">
          <label style="font-size:11px">New vendor name<br><input id="tmVName" class="text-input" style="width:240px" maxlength="100" placeholder="e.g. Bell"></label>
          <label style="font-size:11px">Account code (up to 20 letters, numbers or -)<br><input id="tmACode" class="text-input" style="width:200px" maxlength="20" placeholder="e.g. BELL-INT"></label>
        </div>
        <div id="tmNewRow" style="display:none;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-top:8px">
          <label style="font-size:11px">Account<br><select id="tmAcct" class="unit-select" style="min-width:230px"></select></label>
          <label style="font-size:11px">Service name<br><input id="tmName" class="text-input" style="width:260px" maxlength="200" placeholder="e.g. Hardware support renewal"></label>
          <label style="font-size:11px">Billing<br><select id="tmBill" class="unit-select"><option value="Fixed">Fixed</option><option value="Variable">Variable</option><option value="Usage">Usage</option></select></label>
        </div>
        <?php $tmData = ['svcs' => array_map(function ($sv) { return ['id' => (int)$sv['ServiceID'], 'vid' => (int)$sv['VendorID'], 'a' => $sv['AccountCode'], 'n' => $sv['ServiceName'], 'off' => (int)$sv['Active'] === 0 ? 1 : 0, 'ts' => (string)($sv['TermStart'] ?? ''), 'te' => (string)($sv['TermEnd'] ?? '')]; }, $allServices),
            'accts' => array_map(function ($ac) { return ['c' => $ac['AccountCode'], 'vid' => (int)$ac['VendorID'], 'site' => (string)$ac['Site']]; }, $accts)]; ?>
        <script id="tmData" type="application/json"><?= json_encode($tmData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
        <p class="muted" style="font-size:11.5px;margin:8px 0 0">Clear both dates to stop tracking a service. The rates themselves keep their own From and To dates in the table below.</p>
      </div>
    </div>
    <table id="renTbl"><thead><tr><th>Vendor</th><th class="n">Tracked</th><th>Next renewal / expiry</th><th class="n">Days left</th><th>Next service</th><th>Current cost</th><th class="n">Per month</th><th class="n">Per year</th></tr></thead><tbody>
    <?php foreach ($byV as $vid => $g): $nx = $g['next']; $cur2 = count($g['svcs']) - $g['npast']; ?>
      <tr class="rv" data-v="<?= (int)$vid ?>" data-cats="<?= h(implode(' ', array_unique(array_map(function ($x) { return $x['cat'] ?? ''; }, $g['svcs'])))) ?>" style="cursor:pointer"><td><b><?= h($g['name']) ?></b> <span class="muted" style="font-size:11px">&#9656;</span></td><td class="n"><?= $cur2 ?><?= $g['npast'] ? ' <span class="muted">+ ' . $g['npast'] . ' past</span>' : '' ?></td>
        <td data-v="<?= $nx ? h($nx['sv']['TermEnd']) : '9999-99' ?>"><?= $nx ? h($nx['sv']['TermEnd']) : '<span class="muted">none current</span>' ?></td><td class="n" data-v="<?= $nx && $nx['dl'] !== null ? (int)$nx['dl'] : 999999 ?>" style="color:<?= $dlCol($nx ? $nx['dl'] : null) ?>;font-weight:600"><?= $nx ? h($dlTxt($nx['dl'])) : '' ?></td>
        <td style="white-space:normal"><?= $nx ? h($nx['sv']['ServiceName']) : '' ?></td><td><?= $nx ? h($nx['cost']) : '' ?></td><td class="n" data-v="<?= round($g['mo'], 2) ?>"><?= $g['nm'] ? h($m($g['mo'])) : '' ?></td><td class="n" data-v="<?= round($g['yr'], 2) ?>"><?= $g['nm'] ? h($m($g['yr'])) : '' ?></td></tr>
      <tr class="rvd" hidden><td colspan="8" style="background:#f6f8fb;padding:8px 14px 12px">
        <table style="width:100%"><thead><tr><th>Account</th><th>Service</th><th>Started</th><th>Renews / expires</th><th class="n">Days left</th><th>Current cost</th><th></th><th class="n">Per month</th><th class="n">Per year</th><th></th></tr></thead><tbody>
        <?php foreach ($g['svcs'] as $s2): $sv = $s2['sv']; ?>
          <tr class="rs" data-c="<?= h($s2['cat'] ?? '') ?>"<?= $s2['past'] ? ' style="color:#6b7482"' : '' ?>><td><?= h($sv['AccountCode']) ?></td><td style="white-space:normal"><?= h($sv['ServiceName']) ?><?= $s2['past'] ? ' <span class="tag">' . ((int)$sv['Active'] === 0 ? 'inactive' : 'past') . '</span>' : '' ?><?= $s2['olds'] ? ' <button type="button" class="linkbtn oldTgl" style="font-size:11px">&#9656; ' . count($s2['olds']) . ' earlier</button>' : '' ?></td>
            <td><?= h((string)$sv['TermStart']) ?></td><td data-v="<?= h((string)$sv['TermEnd'] ?: '9999-99') ?>"><?= h((string)$sv['TermEnd']) ?></td><td class="n" data-v="<?= $s2['dl'] !== null ? (int)$s2['dl'] : 999999 ?>" style="color:<?= $dlCol($s2['dl']) ?>;font-weight:600"><?= h($dlTxt($s2['dl'])) ?></td><td><?= h($s2['cost']) ?></td><td style="white-space:nowrap"><a href="?tab=svc&amp;rate=<?= (int)$sv['ServiceID'] ?>" style="font-size:11px">Edit amount</a></td><td class="n" data-v="<?= $s2['mo'] !== null ? round($s2['mo'], 2) : '' ?>"><?= $s2['mo'] !== null ? h($m($s2['mo'])) : '<span class="muted">&ndash;</span>' ?></td><td class="n" data-v="<?= $s2['yr'] !== null ? round($s2['yr'], 2) : '' ?>"><?= $s2['yr'] !== null ? h($m($s2['yr'])) : '<span class="muted">&ndash;</span>' ?></td>
            <td><button type="button" class="linkbtn tmEdit" data-sid="<?= (int)$sv['ServiceID'] ?>" data-s="<?= h((string)$sv['TermStart']) ?>" data-e="<?= h((string)$sv['TermEnd']) ?>">Edit</button></td></tr>
          <?php foreach ($s2['olds'] as $o2): ?>
          <tr class="oldp" hidden style="color:#6b7482;font-size:12px"><td></td><td style="padding-left:22px">&#8627; earlier period</td><td><?= h($o2['f']) ?></td><td><?= h($o2['t']) ?></td><td></td><td><?= h($o2['c']) ?></td><td></td><td class="n"><?= $o2['mo'] !== null ? h($m($o2['mo'])) : '' ?></td><td class="n"><?= $o2['yr'] !== null ? h($m($o2['yr'])) : '' ?></td><td></td></tr>
          <?php endforeach; ?>
        <?php endforeach; ?></tbody></table></td></tr>
    <?php endforeach; if (!$byV): ?><tr><td colspan="8" class="muted">Nothing tracked yet. Use Set a renewal date to add the start and expiry of a subscription, support contract or phone plan.</td></tr><?php endif; ?>
    </tbody></table>
  </div></div>
<?php endif; ?>
<?php if ($tab === 'svc'): ?>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <input type="hidden" name="tab" value="svc"><input type="hidden" name="sg" id="sgIn" value="<?= h($sg) ?>">
      <div class="control-group"><span class="control-group-label">Search</span>
        <div class="control-group-row"><input type="text" name="q" class="unit-select" style="width:170px;cursor:text" value="<?= h($q) ?>" placeholder="service, account, site"></div></div>
      <div class="control-group"><span class="control-group-label">Status</span>
        <div class="control-group-row"><select name="ast" class="unit-select">
          <option value="active"<?= $ast === 'active' ? ' selected' : '' ?>>Active services</option>
          <option value="inactive"<?= $ast === 'inactive' ? ' selected' : '' ?>>Inactive services</option>
          <option value="all"<?= $ast === 'all' ? ' selected' : '' ?>>All services</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Vendor</span>
        <div class="control-group-row"><select name="vendor" class="unit-select"><option value="">All vendors</option>
          <?php foreach ($vendors as $v): ?><option value="<?= (int)$v['VendorID'] ?>"<?= (int)$v['VendorID'] === $vendor ? ' selected' : '' ?>><?= h($v['VendorName']) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Account</span>
        <div class="control-group-row"><select name="acct" class="unit-select"><option value="">All accounts</option>
          <?php foreach ($accts as $a): ?><option value="<?= h($a['AccountCode']) ?>"<?= $a['AccountCode'] === $acctQ ? ' selected' : '' ?>><?= h($a['AccountCode']) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Billing</span>
        <div class="control-group-row"><select name="bt" class="unit-select"><option value="">All billing types</option>
          <option value="Fixed"<?= $bt === 'Fixed' ? ' selected' : '' ?>>Fixed</option><option value="Variable"<?= $bt === 'Variable' ? ' selected' : '' ?>>Variable</option><option value="Usage"<?= $bt === 'Usage' ? ' selected' : '' ?>>Usage</option></select></div></div>
    </form>
  </header>
<?php endif; ?>
<?php if ($tab === 'inv'): ?>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <input type="hidden" name="tab" value="inv">
      <div class="control-group"><span class="control-group-label">Search</span>
        <div class="control-group-row"><input type="text" name="q" class="unit-select" style="width:170px;cursor:text" value="<?= h($q) ?>" placeholder="invoice #, site, service"></div></div>
            <div class="control-group"><span class="control-group-label">Status</span>
        <div class="control-group-row"><select name="ast" class="unit-select">
          <option value="active"<?= $ast === 'active' ? ' selected' : '' ?>>Active accounts</option>
          <option value="inactive"<?= $ast === 'inactive' ? ' selected' : '' ?>>Inactive accounts</option>
          <option value="all"<?= $ast === 'all' ? ' selected' : '' ?>>All accounts</option></select></div></div>
      <div class="control-group"><span class="control-group-label">Date Selections</span>
        <div class="control-group-row"><select name="dr" id="drSel" class="unit-select">
          <option value="">All dates</option>
          <option value="custom"<?= $dr === 'custom' ? ' selected' : '' ?>>Custom Range</option>
          <option value="thisweek"<?= $dr === 'thisweek' ? ' selected' : '' ?>>This Week</option>
          <option value="thismonth"<?= $dr === 'thismonth' ? ' selected' : '' ?>>This Month</option>
          <option value="thisyear"<?= $dr === 'thisyear' ? ' selected' : '' ?>>This Year</option>
          <option value="lastyear"<?= $dr === 'lastyear' ? ' selected' : '' ?>>Last Year</option></select></div>
        <div class="control-group-row"><input type="date" name="df" id="dfIn" class="unit-select" value="<?= h($dFrom) ?>"> <span class="muted">to</span> <input type="date" name="dt" id="dtIn" class="unit-select" value="<?= h($dTo) ?>"></div></div>
      <div class="control-group"><span class="control-group-label">Vendor</span>
        <div class="control-group-row"><select name="vendor" class="unit-select"><option value="">All vendors</option>
          <?php foreach ($vendors as $v): ?><option value="<?= (int)$v['VendorID'] ?>"<?= (int)$v['VendorID'] === $vendor ? ' selected' : '' ?>><?= h($v['VendorName']) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Account</span>
        <div class="control-group-row"><select name="acct" class="unit-select"><option value="">All accounts</option>
          <?php foreach ($accts as $a): ?><option value="<?= h($a['AccountCode']) ?>"<?= $a['AccountCode'] === $acctQ ? ' selected' : '' ?>><?= h($a['AccountCode']) ?></option><?php endforeach; ?></select></div></div>
      <div class="control-group"><span class="control-group-label">Service type</span>
        <div class="control-group-row"><select name="stype" class="unit-select"><option value="">All types</option>
          <?php foreach (array_keys($stypes) as $t): ?><option value="<?= h($t) ?>"<?= $t === $stype ? ' selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select></div></div>
<input type="hidden" name="group" id="groupIn" value="<?= h($group) ?>">
    </form>
  </header>
  <div class="stat-bar">
    <div class="stat"><span class="k">Invoices</span><span class="v"><?= number_format($tot['n']) ?></span></div>
    <div class="stat"><span class="k">Sub-total</span><span class="v"><?= $m($tot['sub']) ?></span></div>
    <div class="stat"><span class="k">Tax</span><span class="v"><?= $m($tot['tax']) ?></span></div>
    <div class="stat"><span class="k">Total</span><span class="v"><?= $m($tot['total']) ?></span></div>
  </div>
  <div class="table-search">
    <div class="seg small" id="groupSeg">
      <button type="button" data-g=""<?= $group === '' ? ' class="active"' : '' ?>>All Invoices</button>
      <?php foreach (['year' => 'Year', 'month' => 'Month', 'vendor' => 'Vendor', 'account' => 'Account'] as $gk => $gl): $pos = array_search($gk, $groupSel, true); ?><button type="button" data-g="<?= $gk ?>"<?= $pos !== false ? ' class="active"' : '' ?>>By <?= $gl ?><?= $pos !== false && count($groupSel) > 1 ? ' <span class="ord">' . ($pos + 1) . '</span>' : '' ?></button><?php endforeach; ?>
    </div>
    <button type="button" id="addInvBtn" class="addbtn" style="margin-left:auto">+ Add invoice</button>
    <button type="button" id="trendBtn" class="addbtn" style="margin-left:8px">Trend chart</button>
  </div>
  <div id="addInv" style="display:none;border:1px solid #cdd3dc;border-radius:8px;background:#fff;padding:14px 16px;margin:10px 0;max-width:820px">
    <strong>Add an invoice</strong>
    <p class="muted" style="font-size:12px;margin:4px 0 10px">Pick the account, then add only the lines on the invoice: click a charge in the Pick a line list to copy it from the last 6 invoices, or use + Add a new line for anything else (pick one of the account's services, or type a name). The sub-total adds up the lines, the tax is 13% of it and the total adds them up; type over any of them if the invoice differs.</p>
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
      <label style="font-size:11px">Account<br><select id="aiAcct" class="unit-select" style="min-width:230px;max-width:460px"><option value="">Choose&hellip;</option>
        <?php foreach ($accts as $ac): if (!(int)$ac['Active']) continue;   /* active accounts only */ ?><option value="<?= h($ac['AccountCode']) ?>"><?= h($ac['AccountCode'] . ' — ' . $ac['VendorName'] . ($ac['Site'] ? ' (' . $ac['Site'] . ')' : '') . (trim((string)$ac['AccountNumber']) !== '' ? ' — Acct # ' . trim((string)$ac['AccountNumber']) : '')) ?></option><?php endforeach; ?></select></label>
      <label style="font-size:11px">Invoice #<br><input id="aiNum" class="text-input" style="width:120px" maxlength="50"></label>
      <label style="font-size:11px">Invoice date<br><input type="date" id="aiDate" class="text-input"></label>
    </div>
    <table style="margin:10px 0 4px;max-width:640px;width:100%;table-layout:fixed"><thead><tr><th style="text-align:left">Service</th><th class="n" style="width:140px">Amount</th><th style="width:34px"></th></tr></thead><tbody id="aiLines"></tbody></table>
    <div id="aiPastWrap" style="margin:8px 0 2px"><span style="font-size:11px;font-weight:600;color:#5b6472;text-transform:uppercase;letter-spacing:.04em">Pick a line to copy from the last 6 invoices</span>
      <div id="aiPastList" style="display:flex;flex-direction:column;gap:4px;margin:6px 0;max-width:640px"><span class="muted" style="font-size:12px">Choose an account first.</span></div></div>
    <button type="button" id="aiCopyLast" class="linkbtn" style="display:none"></button> <button type="button" id="aiAddLine" class="linkbtn">+ Add a new line</button>
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-top:10px">
      <label style="font-size:11px">Sub-total<br><input id="aiSub" class="text-input" inputmode="decimal" style="width:100px"></label>
      <label style="font-size:11px">Tax (HST 13%)<br><input id="aiTax" class="text-input" inputmode="decimal" style="width:90px"></label>
      <label style="font-size:11px">Total<br><input id="aiTot" class="text-input" inputmode="decimal" style="width:100px"></label>
      <label style="font-size:11px">Notes<br><input id="aiNotes" class="text-input" style="width:220px" maxlength="500"></label>
      <button type="button" id="aiSave" class="addbtn" style="float:none">Save invoice</button><button type="button" id="aiCancel" class="linkbtn">Cancel</button><span id="aiMsg" style="font-size:12.5px;color:#8e2c27"></span>
    </div>
  </div>
  <script>
  (function () {
    var SV = <?= json_encode($addSvc, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>, HIST = <?= json_encode($addHist, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>, LAST = <?= json_encode($addLast, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>, $ = function (i) { return document.getElementById(i); };
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
    function n0(v) { return parseFloat(String(v).replace(/[$,\s]/g, '')) || 0; }
    function calc(src) {   // sub-total = the lines, tax = 13%, total = both, until you type over them
      if (src === 'aiSub' || src === 'aiTax' || src === 'aiTot') $(src).dataset.m = $(src).value.trim() === '' ? '' : '1';
      if (src !== 'aiSub' && !$('aiSub').dataset.m) { var s = 0, any = false; document.querySelectorAll('#aiLines .am').forEach(function (i) { if (i.value.trim() !== '') { s += n0(i.value); any = true; } }); $('aiSub').value = any ? s.toFixed(2) : ''; }
      if (src !== 'aiTax' && !$('aiTax').dataset.m) $('aiTax').value = $('aiSub').value.trim() === '' ? '' : (n0($('aiSub').value) * 0.13).toFixed(2);
      if (src !== 'aiTot' && !$('aiTot').dataset.m) $('aiTot').value = $('aiSub').value.trim() === '' ? '' : (n0($('aiSub').value) + n0($('aiTax').value)).toFixed(2);
    }
    function lineRow(sv, amt, name) {
      var tr = document.createElement('tr'), acct = $('aiAcct').value, opts = (SV[acct] || []).map(function (x) { return '<option value="' + x.id + '"' + (sv && sv.id === x.id ? ' selected' : '') + '>' + esc(x.n) + '</option>'; }).join('');
      tr.innerHTML = '<td style="vertical-align:top"><select class="sv text-input" style="display:block;width:100%;box-sizing:border-box"><option value="0">Other charge (type the name)</option>' + opts + '</select><input class="nm text-input" placeholder="Name of the charge" maxlength="200" value="' + esc(name || '') + '" style="display:' + (sv ? 'none' : 'block') + ';width:100%;box-sizing:border-box;margin-top:4px"><label class="nsl" style="display:' + (sv ? 'none' : 'block') + ';font-size:11.5px;margin-top:4px;text-transform:none"><input type="checkbox" class="nsv"> Also add this charge as a new service (so its renewal can be tracked)</label></td>' +
        '<td style="vertical-align:top"><input class="am text-input" inputmode="decimal" style="display:block;width:120px;box-sizing:border-box;text-align:right" value="' + (amt == null ? '' : esc(amt)) + '"></td><td><button type="button" class="rm linkbtn" title="Remove this line">&times;</button></td>';
      tr.querySelector('.sv').addEventListener('change', function () { var o = this.value === '0'; tr.querySelector('.nm').style.display = o ? 'block' : 'none'; tr.querySelector('.nsl').style.display = o ? 'block' : 'none'; });
      tr.querySelector('.am').addEventListener('input', function () { calc('line'); });
      tr.querySelector('.rm').addEventListener('click', function () { tr.remove(); calc('line'); });
      $('aiLines').appendChild(tr); return tr;
    }
    function fill() {   // the account's active services at today's rate; variable services start blank
      $('aiLines').innerHTML = ''; ['aiSub', 'aiTax', 'aiTot'].forEach(function (i) { $(i).dataset.m = ''; });
      // starts empty: add the lines you need from the Pick a line list or + Add a new line
      var pl = $('aiPastList'), hs = HIST[$('aiAcct').value] || []; pl.innerHTML = '';
      if (!hs.length) pl.innerHTML = '<span class="muted" style="font-size:12px">' + ($('aiAcct').value ? 'No earlier invoices on this account.' : 'Choose an account first.') + '</span>';
      hs.forEach(function (h, i) {
        var b = document.createElement('button'); b.type = 'button'; b.dataset.i = i;
        b.style.cssText = 'display:flex;justify-content:space-between;gap:12px;text-align:left;padding:6px 10px;border:1px solid #cdd3dc;border-radius:5px;background:#f6f8fb;cursor:pointer;font:13px "Helvetica Neue",Arial,sans-serif;color:inherit';
        b.innerHTML = '<span>+ ' + esc(h.n) + '</span><span style="white-space:nowrap;color:#5b6472">$' + h.a.toFixed(2) + ' &middot; ' + esc(h.d) + (h.c > 1 ? ' &middot; ' + h.c + ' times' : '') + '</span>';
        pl.appendChild(b);
      });
      var cl = LAST[$('aiAcct').value] || [], cb = $('aiCopyLast');
      cb.style.display = cl.length ? '' : 'none'; cb.textContent = cl.length ? 'Copy all ' + cl.length + ' line' + (cl.length === 1 ? '' : 's') + ' from the last invoice (' + cl[0].d + ')' : '';
      calc('line');
    }
    $('aiCopyLast').addEventListener('click', function () {   // duplicate every line of the account's newest invoice; change any amount or service afterwards
      var cl = LAST[$('aiAcct').value] || []; if (!cl.length) return;
      $('aiLines').innerHTML = ''; ['aiSub', 'aiTax', 'aiTot'].forEach(function (i) { $(i).dataset.m = ''; });
      cl.forEach(function (h) { var sv = h.id ? (SV[$('aiAcct').value] || []).filter(function (x) { return x.id === h.id; })[0] : null; lineRow(sv || null, h.a.toFixed(2), sv ? '' : h.n); });
      calc('line');
    });
    $('aiPastList').addEventListener('click', function (e) {   // copy the clicked charge as a new line
      var b = e.target.closest('button[data-i]'); if (!b) return;
      var h = (HIST[$('aiAcct').value] || [])[parseInt(b.dataset.i, 10)]; if (!h) return;
      var sv = h.id ? (SV[$('aiAcct').value] || []).filter(function (x) { return x.id === h.id; })[0] : null;
      lineRow(sv || null, h.a.toFixed(2), sv ? '' : h.n); calc('line');
    });
    $('addInvBtn').addEventListener('click', function () { var b = $('addInv'); b.style.display = b.style.display === 'none' ? '' : 'none'; });
    $('aiCancel').addEventListener('click', function () { $('addInv').style.display = 'none'; });
    $('aiAcct').addEventListener('change', fill);
    $('aiAddLine').addEventListener('click', function () { if (!$('aiAcct').value) { $('aiMsg').textContent = 'Choose the account first'; return; } lineRow(null, ''); });
    ['aiSub', 'aiTax', 'aiTot'].forEach(function (id) { $(id).addEventListener('input', function () { calc(id); }); });
    $('aiSave').addEventListener('click', function () {
      var m = $('aiMsg'); m.textContent = '';
      if (!$('aiAcct').value || !$('aiDate').value) { m.textContent = 'Choose the account and enter the invoice date'; return; }
      var lines = []; document.querySelectorAll('#aiLines tr').forEach(function (tr) { var a = tr.querySelector('.am').value.trim(); if (a === '') return; var sv = tr.querySelector('.sv').value; lines.push({service: sv, name: sv === '0' ? tr.querySelector('.nm').value : '', amount: a, newSvc: sv === '0' && tr.querySelector('.nsv').checked ? 1 : 0}); });
      if ($('aiSub').value.trim() === '') { m.textContent = 'Enter at least one line amount, or the sub-total'; return; }
      m.textContent = 'Saving…';
      fetch('save.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams({action: 'addInvoice', account: $('aiAcct').value, number: $('aiNum').value, date: $('aiDate').value, notes: $('aiNotes').value, subtotal: $('aiSub').value, tax: $('aiTax').value, total: $('aiTot').value, lines: JSON.stringify(lines)}).toString()})
        .then(function (r) { return r.json().catch(function () { return {success: false, error: 'Unexpected reply from the server'}; }); })
        .then(function (j) { if (!j.success) { m.textContent = j.error || 'Not saved'; return; } m.style.color = '#2f6b3a'; m.textContent = 'Saved with ' + (j.lines || 0) + ' line' + (j.lines === 1 ? '' : 's') + '. Reloading…'; setTimeout(function () { location.reload(); }, 1500); });   // the page address carries the filters and grouping, so they stay
    });
  })();
  </script>
  <div id="trendBox" hidden>
    <div class="tb-head">
      <div class="seg small" id="trendSeg"><button type="button" data-t="year" class="active">By Year</button><button type="button" data-t="month">By Month</button></div>
      <div class="seg small" id="trendMeas"><button type="button" data-m="total" class="active">Total</button><button type="button" data-m="sub">Sub-total</button><button type="button" data-m="tax">Tax</button></div>
      <button type="button" id="trendTbl" class="linkbtn">Show table</button>
      <span class="muted" style="font-size:11px">Uses the filters above.</span>
    </div>
    <div id="trendChart"></div><div id="trendTable" hidden></div><div id="trendTip" hidden></div>
    <script id="tdata" type="application/json"><?= json_encode($trend, JSON_UNESCAPED_UNICODE) ?></script>
  </div>
<?php endif; ?>
<?php if ($tab !== 'ren'): ?>  <div class="body"><div class="table-wrap"><?php endif; ?>
<?php if ($loadError): ?>
    <div class="load-error"><strong>Couldn't load IT Payables.</strong><br><?= h($loadError) ?><br><br>
    If this mentions an unknown object or a denied permission, run <code>sql/111_Create-ITPayables.sql</code>, then <code>sql/112_Import-ITPayables.sql</code>.</div>
<?php elseif ($tab === 'inv'): ?>
    <?php if ($truncated): ?><p class="note">Showing the newest <?= $LIMIT ?> of <?= number_format($tot['n']) ?> invoices &mdash; narrow the filters to see the rest. The totals above cover all <?= number_format($tot['n']) ?>.</p><?php endif; ?>
<?php if ($group):
    $gj = [];
    foreach ($invoices as $r) { $id = (int)$r['InvoiceID'];
        $ls = []; foreach ($lines[$id] ?? [] as $l) $ls[] = [$l['ServiceName'], $l['Amount'] === null ? null : (float)$l['Amount'], (int)$l['IsInformational'], (int)$l['LineID'], $l['ServiceID'] === null ? 0 : (int)$l['ServiceID']];
        $gj[] = ['id' => $id, 'd' => $r['InvoiceDate'], 'n' => (string)$r['InvoiceNumber'], 'v' => $r['VendorName'], 'a' => $r['AccountCode'], 's' => (string)$r['Site'], 't' => (string)$r['ServiceType'],
                 'sub' => (float)$r['SubTotal'], 'tax' => (float)$r['Tax'], 'tot' => (float)$r['Total'], 'c' => $chgOf($r)[0], 'p' => $chgOf($r)[1], 'l' => $ls]; } ?>
    <p class="note">Grouped by <?= h(implode(' > ', $groupSel)) ?>. Click a row to open it; click an invoice to see its lines.</p>
    <div id="gv"></div>
    <script id="gdata" type="application/json"><?= json_encode($gj, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <?php else: ?>
    <table class="sortable"><thead><tr><th>Vendor</th><th>Account</th><th>Date</th><th>Invoice #</th><th>Site</th><th>Service type</th><th class="n">Sub-total</th><th class="n">Tax</th><th class="n">Total</th><th class="n">Change $</th><th class="n">Change %</th></tr></thead><tbody>
    <?php foreach ($invoices as $r): $id = (int)$r['InvoiceID']; ?>
      <tr class="inv" data-id="<?= $id ?>"><td><?= h($r['VendorName']) ?></td><td><?= h($r['AccountCode']) ?></td><td><?= h($r['InvoiceDate']) ?></td><td><?= h($r['InvoiceNumber']) ?><?= count($lines[$id] ?? []) > 1 ? ' <span class="tag">' . count($lines[$id]) . ' lines</span>' : '' ?></td>
        <td><?= h($r['Site']) ?></td><td><?= h($r['ServiceType']) ?></td><td class="n"><?= $m($r['SubTotal']) ?></td><td class="n"><?= $m($r['Tax']) ?></td><td class="n"><?= $m($r['Total']) ?></td><?php $ch = $chgOf($r); ?><td class="n <?= $ch[0] === '' ? '' : ($ch[0][0] === '+' ? 'up' : 'dn') ?>"><?= h($ch[0]) ?></td><td class="n <?= $ch[1] === '' ? '' : ($ch[1][0] === '+' ? 'up' : 'dn') ?>"><?= h($ch[1]) ?></td></tr>
      <tr class="lines" id="l<?= $id ?>" hidden><td colspan="11">
        <?php if (empty($lines[$id])): ?><span class="muted">No line detail.</span><?php else: ?>
        <table><thead><tr><th>Service</th><th class="n">Qty</th><th class="n">Rate</th><th class="n">Amount</th></tr></thead><tbody>
        <?php foreach ($lines[$id] as $l): ?>
          <tr<?= $l['IsInformational'] ? ' class="info"' : '' ?>><td class="inner"><?= h($l['ServiceName']) ?><?= $l['IsInformational'] ? ' (information only, not in sub-total)' : '' ?><?php if ($l['ServiceID'] === null && !$l['IsInformational']): ?> <button type="button" class="lnbtn asvc" data-line="<?= (int)$l['LineID'] ?>" data-acct="<?= h($r['AccountCode']) ?>">Add as a service</button><?php elseif ($l['ServiceID'] !== null && !$l['IsInformational']): ?> <a class="lnbtn" href="?tab=ren&amp;term=<?= (int)$l['ServiceID'] ?>">Set renewal</a><?php endif; ?></td>
            <td class="inner n"><?= $l['Quantity'] === null ? '' : h(rtrim(rtrim(number_format((float)$l['Quantity'], 4, '.', ','), '0'), '.')) ?></td>
            <td class="inner n"><?= $l['UnitRate'] === null ? '' : h($rate($l['UnitRate'])) ?></td>
            <td class="inner n"><?= $m($l['Amount']) ?></td></tr>
        <?php endforeach; ?></tbody></table><?php endif; ?>
        <div style="margin-top:8px"><button type="button" class="lnbtn editInv" style="margin-left:0" data-id="<?= $id ?>">Edit lines</button> <button type="button" class="lnbtn delInv" style="color:#8e2c27;border-color:#8e2c27" data-id="<?= $id ?>" data-d="<?= h($r['AccountCode'] . ' ' . $r['InvoiceDate'] . ($r['InvoiceNumber'] ? ' #' . $r['InvoiceNumber'] : '')) ?>">Delete invoice</button></div>
      </td></tr>
    <?php endforeach; if (!$invoices): ?><tr><td colspan="11" class="muted">No invoices match.</td></tr><?php endif; ?>
    </tbody></table>
    <?php endif; ?>
<?php elseif ($tab === 'acct'): ?>
    <p class="note"><?= count($acctShown) ?> of <?= count($accts) ?> accounts shown. Each account is one Company ID from the old Company Profile sheet. Click a row to edit it or mark it inactive (its invoices stay). Changed details are logged with the old value.</p>
    <table class="sortable"><thead><tr><th>Status</th><th>Vendor</th><th>Account</th><th>Site</th><th>Service type</th><th>Account number</th><th>Service address</th><th>Remit address</th><th class="n">Invoices</th><th>Last invoice</th><th class="n">Total billed</th></tr></thead><tbody>
    <?php $vmap = []; foreach ($vendors as $v) $vmap[(int)$v['VendorID']] = $v;
    foreach ($acctShown as $a): $li = $lastInv[$a['AccountCode']] ?? null; $off = (int)$a['Active'] === 0; ?>
      <tr class="acc<?= $off ? ' info' : '' ?>" data-account="<?= h($a['AccountCode']) ?>"><td class="stc" style="white-space:nowrap"><span class="pill <?= $off ? 'off' : 'on' ?>"><?= $off ? 'Inactive' : 'Active' ?></span></td><td><?= h($a['VendorName']) ?><?php if ($q !== '' && trim((string)$a['FormerNames']) !== '' && stripos($a['FormerNames'], $q) !== false && stripos($a['VendorName'], $q) === false): ?> <span class="muted" style="font-size:10.5px">(formerly <?= h($a['FormerNames']) ?>)</span><?php endif; ?> <a class="vinv" href="?tab=inv&amp;ast=all&amp;vendor=<?= (int)$a['VendorID'] ?>" title="All of this vendor's invoices" style="margin-left:6px;font-size:11px;white-space:nowrap">Invoices &raquo;</a></td><td style="white-space:nowrap"><?= h($a['AccountCode']) ?> <a class="vinv" href="?tab=inv&amp;ast=all&amp;acct=<?= urlencode($a['AccountCode']) ?>" title="Show this account's invoices" style="margin-left:6px;font-size:11px">Invoices &raquo;</a></td><td><?= h($a['Site']) ?></td><td><?= h($a['ServiceType']) ?></td>
        <td><?= h($a['AccountNumber']) ?></td><td style="white-space:normal"><?= h($a['ServiceAddress']) ?></td><td style="white-space:normal"><?= h($vmap[(int)$a['VendorID']]['RemitAddress'] ?? '') ?></td>
        <td class="n"><?= $li ? (int)$li['N'] : 0 ?></td><td style="white-space:nowrap"><?= $li ? h(substr((string)$li['LastDate'], 0, 10)) : '' ?></td><td class="n"><?= $li ? $m($li['Tot']) : '' ?></td></tr>
    <?php endforeach; if (!$acctShown): ?><tr><td colspan="11" class="muted">No accounts match.</td></tr><?php endif; ?></tbody></table>
    <?php $aj = []; foreach ($acctShown as $a) $aj[$a['AccountCode']] = ['vendor' => $a['VendorName'], 'former' => (string)$a['FormerNames'], 'site' => (string)$a['Site'], 'stype' => (string)$a['ServiceType'], 'acctnum' => (string)$a['AccountNumber'],
        'svcaddr' => (string)$a['ServiceAddress'], 'notes' => (string)$a['Notes'], 'active' => (int)$a['Active'] !== 0, 'remit' => (string)($vmap[(int)$a['VendorID']]['RemitAddress'] ?? '')]; ?>
    <script id="adata" type="application/json"><?= json_encode($aj, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <div id="shade" hidden></div>
    <aside id="drawer" hidden>
      <div class="dh"><strong id="dTitle"></strong><button type="button" id="dClose" title="Close">&times;</button></div>
      <div class="db">
        <label>Vendor name<input id="fVName" maxlength="100"></label>
        <label>Former names <span style="text-transform:none;letter-spacing:0">(searched too; separate with ;)</span><input id="fFormer" maxlength="400"></label>
        <label>Status<select id="fActive"><option value="1">Active</option><option value="0">Inactive</option></select></label>
        <label>Site<input id="fSite" maxlength="100"></label>
        <label>Service type<input id="fStype" maxlength="50"></label>
        <label>Account number<input id="fNum" maxlength="50"></label>
        <label>Service address<textarea id="fSvc" rows="2" maxlength="300"></textarea></label>
        <label><span id="fRemitLbl">Remit address</span><textarea id="fRemit" rows="2" maxlength="300"></textarea></label>
        <label>Notes<textarea id="fNotes" rows="2" maxlength="500"></textarea></label>
        <label>Changes take effect on<input type="date" id="fEff"></label>
        <div class="btns"><button type="button" id="dSave" class="primary">Save</button><button type="button" id="dCancel">Cancel</button><span id="dMsg"></span></div>
        <h4>History</h4><div id="dHist" class="hist muted">Loading&hellip;</div>
      </div>
    </aside>
    <?php elseif ($tab === 'svc'): ?>
    <div class="seg small" id="sgSeg" style="display:inline-flex; margin-bottom:8px">
      <button type="button" data-g=""<?= $sg === '' ? ' class="active"' : '' ?>>All Services</button>
      <?php foreach (['vendor' => 'Vendor', 'account' => 'Account', 'billing' => 'Billing', 'status' => 'Status'] as $gk => $gl): $pos = array_search($gk, $sgSel, true); ?><button type="button" data-g="<?= $gk ?>"<?= $pos !== false ? ' class="active"' : '' ?>>By <?= $gl ?><?= $pos !== false && count($sgSel) > 1 ? ' <span class="ord">' . ($pos + 1) . '</span>' : '' ?></button><?php endforeach; ?>
    </div>
    <button type="button" id="rAdd" class="addbtn">+ Add rate</button>
    <?php if ($rateRows):
        $sj = array_map(function ($r) { return ['sid' => $r['sid'], 'rid' => $r['rid'] ?? 0, 'v' => $r['v'], 'a' => $r['a'], 'n' => $r['n'], 'b' => $r['b'], 'off' => $r['off'], 'rate' => $r['rate'], 'chg' => $r['chg'] ?? '', 'pct' => $r['pct'] ?? '', 'raw' => $r['raw'] ?? '', 'unit' => $r['unit'], 'from' => $r['from'], 'to' => $r['to'], 'rto' => $r['rto'] ?? '', 'cm' => $r['cm'], 'src' => $r['src'], 'der' => $r['der'], 'num' => $r['num'] ?? '']; }, $rateRows); endif; ?>
    <div id="sv"><?php if (!$sg): ?>
    <table><thead><tr><th>Vendor</th><th>Account</th><th>Service</th><th>Billing</th><th class="n">Rate</th><th class="n">Change $</th><th class="n">Change %</th><th>Unit</th><th>From</th><th>To</th><th>Source</th></tr></thead><tbody>
    <?php foreach ($rateRows as $r): ?>
      <tr class="rr<?= $r['off'] ? ' info' : '' ?><?= $r['der'] ? ' der' : '' ?>" data-sid="<?= (int)$r['sid'] ?>" data-rid="<?= (int)($r['rid'] ?? 0) ?>" data-from="<?= h($r['from']) ?>"><td><?= h($r['v']) ?></td><td><?= h($r['a']) ?></td><td style="white-space:normal"><?= h($r['n']) ?></td><td><?= h($r['b']) ?></td>
        <td class="n"><strong><?= h($r['rate']) ?></strong></td><td class="n <?= ($r['chg'] ?? '') !== '' ? ($r['chg'][0] === '+' ? 'up' : 'dn') : '' ?>"><?= h($r['chg'] ?? '') ?></td><td class="n <?= ($r['pct'] ?? '') !== '' ? ($r['pct'][0] === '+' ? 'up' : 'dn') : '' ?>"><?= h($r['pct'] ?? '') ?></td><td><?= h($r['unit']) ?></td><td><?= $r['from'] === '' ? '&mdash;' : h($r['from']) ?></td><td><?= $r['to'] === '' ? ($r['rate'] === '' ? '' : 'current') : h($r['to']) ?></td><td class="muted"><?= h($r['src']) ?></td></tr>
    <?php endforeach; if (!$rateRows): ?><tr><td colspan="11" class="muted">No services match.</td></tr><?php endif; ?></tbody></table>
    <?php endif; ?></div>
    <script id="sdata" type="application/json"><?= json_encode($sj ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <?php $so = []; foreach ($allServices as $sv) $so[] = ['id' => (int)$sv['ServiceID'], 'l' => $sv['VendorName'] . ' / ' . $sv['AccountCode'] . ' / ' . $sv['ServiceName'], 'b' => $sv['BillingType'], 'ts' => (string)($sv['TermStart'] ?? ''), 'te' => (string)($sv['TermEnd'] ?? '')]; ?>
    <script id="sopts" type="application/json"><?= json_encode($so, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <div id="shade" hidden></div>
    <aside id="drawer" hidden>
      <div class="dh"><strong id="rTitle">Add a rate</strong><button type="button" id="rClose" title="Close">&times;</button></div>
      <div class="db">
        <label>Service<select id="rSvc"></select></label>
        <label>Billing<select id="rBill"><option value="Fixed">Fixed cost (same each time)</option><option value="Variable">Variable cost (changes each invoice)</option><option value="Usage">Usage (rate x quantity)</option></select></label>
        <label>Rate ($) &mdash; leave blank or 0 for a variable cost<input id="rRate" inputmode="decimal" placeholder="e.g. 95.00 or 0.0372"></label>
        <label>Unit<input id="rUnit" list="rUnits" maxlength="20"><datalist id="rUnits"><option value="per month"><option value="per year"><option value="per quarter"><option value="per invoice"><option value="per minute"><option value="per text"><option value="per user"></datalist></label>
        <label>Starts on<input type="date" id="rEff"></label>
        <label id="rToLbl" hidden>Ends on (blank = current)<input type="date" id="rTo"></label>
        <label>Comment<input id="rCm" maxlength="200" placeholder="optional, e.g. contract renewal"></label>
        <p class="hint">The rate that was current on that date ends the day before, so each rate keeps its own dates. Rows marked Invoices are worked out from the invoices and cannot be edited; click any other row to edit or delete it.</p>
        <div class="btns"><button type="button" id="rSave" class="primary">Save</button><button type="button" id="rCancel">Cancel</button><button type="button" id="rDel" hidden style="margin-left:auto;color:#8e2c27">Delete</button><span id="rMsg"></span></div>
      </div>
    </aside>
<?php endif; ?>
<?php if ($tab !== 'ren'): ?>  </div></div><?php endif; ?>
</div>
<script>
(function () {
  var f = document.getElementById('f');
  if (f) {
    var t = null;
    f.querySelectorAll('select').forEach(function (e) { e.addEventListener('change', function () { f.submit(); }); });
    var drS = document.getElementById('drSel'), dfI = document.getElementById('dfIn'), dtI = document.getElementById('dtIn');
    if (drS) {   // a preset fills the dates on the server; picking dates by hand switches the selector to Custom Range
      drS.addEventListener('change', function () { if (drS.value !== 'custom') { dfI.value = ''; dtI.value = ''; } });
      [dfI, dtI].forEach(function (e) { e.addEventListener('change', function () { drS.value = (dfI.value || dtI.value) ? 'custom' : ''; f.submit(); }); });
    }
    f.querySelectorAll('input[type=text]').forEach(function (e) { e.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { f.submit(); }, 700); }); });
  }
  var gIn = document.getElementById('groupIn');
  document.querySelectorAll('#groupSeg button').forEach(function (b) {
    b.addEventListener('click', function () {
      var cur = gIn.value ? gIn.value.split(',') : [], g = b.dataset.g;
      if (g === '') cur = []; else { var k = cur.indexOf(g); if (k >= 0) cur.splice(k, 1); else cur.push(g); }
      gIn.value = cur.join(','); f.submit();
    });
  });
  var gd = document.getElementById('gdata');
  if (gd) {
    var data = JSON.parse(gd.textContent), levels = gIn.value.split(','), box = document.getElementById('gv');
    var MON = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    var KEY = {year: function (r) { return r.d.slice(0, 4); }, month: function (r) { return r.d.slice(0, 7); }, vendor: function (r) { return r.v; }, account: function (r) { return r.a; }};
    var NAME = {year: 'Year', month: 'Month', vendor: 'Vendor', account: 'Account'};
    function esc(x) { return String(x == null ? '' : x).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
    function money(v) { if (v === null || v === '') return ''; return (v < 0 ? '-' : '') + '$' + Math.abs(v).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
    function label(lv, k) { return lv === 'month' ? MON[parseInt(k.slice(5), 10) - 1] + ' ' + k.slice(0, 4) : k; }
    function invTable(items) {
      var h = '<table><thead><tr><th>Vendor</th><th>Account</th><th>Date</th><th>Invoice #</th><th>Site</th><th>Service type</th><th class="n">Sub-total</th><th class="n">Tax</th><th class="n">Total</th><th class="n">Change $</th><th class="n">Change %</th></tr></thead><tbody>';
      items.forEach(function (r) {
        h += '<tr class="inv" data-id="' + r.id + '"><td>' + esc(r.v) + '</td><td>' + esc(r.a) + '</td><td>' + esc(r.d) + '</td><td>' + esc(r.n) + (r.l.length > 1 ? ' <span class="tag">' + r.l.length + ' lines</span>' : '') + '</td><td>' + esc(r.s) + '</td><td>' + esc(r.t) + '</td><td class="n">' + money(r.sub) + '</td><td class="n">' + money(r.tax) + '</td><td class="n">' + money(r.tot) + '</td><td class="n ' + (r.c ? (r.c[0] === '+' ? 'up' : 'dn') : '') + '">' + esc(r.c) + '</td><td class="n ' + (r.p ? (r.p[0] === '+' ? 'up' : 'dn') : '') + '">' + esc(r.p) + '</td></tr>';
        h += '<tr class="lines" hidden><td colspan="11">' + (r.l.length ? r.l.map(function (l) { return '<div class="ln' + (l[2] ? ' info' : '') + '"><span>' + esc(l[0]) + (l[2] ? ' (information only)' : '') + (!l[2] && l[3] && !l[4] ? ' <button type="button" class="lnbtn asvc" data-line="' + l[3] + '" data-acct="' + esc(r.a) + '">Add as a service</button>' : '') + (!l[2] && l[4] ? ' <a class="lnbtn" href="?tab=ren&term=' + l[4] + '">Set renewal</a>' : '') + '</span><span class="n">' + money(l[1]) + '</span></div>'; }).join('') : '<span class="muted">No line detail.</span>') + '<div style="margin-top:8px"><button type="button" class="lnbtn editInv" style="margin-left:0" data-id="' + r.id + '">Edit lines</button> <button type="button" class="lnbtn delInv" style="color:#8e2c27;border-color:#8e2c27" data-id="' + r.id + '" data-d="' + esc(r.a + ' ' + r.d + (r.n ? ' #' + r.n : '')) + '">Delete invoice</button></div></td></tr>';
      });
      return h + '</tbody></table>';
    }
    function build(items, lvls) {
      if (!lvls.length) { var iw = document.createElement('div'); iw.innerHTML = invTable(items); return iw.firstChild; }
      var lv = lvls[0], g = {}, order = [];
      items.forEach(function (r) { var k = KEY[lv](r); if (!g[k]) { g[k] = []; order.push(k); } g[k].push(r); });
      order.sort(function (a, b) { return (lv === 'year' || lv === 'month') ? (a < b ? 1 : -1) : a.localeCompare(b, undefined, {numeric: true}); });
      var h = '<table class="grp"><thead><tr><th>' + NAME[lv] + '</th><th class="n">Invoices</th><th class="n">Sub-total</th><th class="n">Tax</th><th class="n">Total</th></tr></thead><tbody>';
      order.forEach(function (k, i) {
        var a = g[k], sub = 0, tax = 0, tot = 0; a.forEach(function (r) { sub += r.sub; tax += r.tax; tot += r.tot; });
        h += '<tr class="drill" data-i="' + i + '"><td>' + esc(label(lv, k)) + '</td><td class="n">' + a.length + '</td><td class="n">' + money(sub) + '</td><td class="n">' + money(tax) + '</td><td class="n">' + money(tot) + '</td></tr><tr class="gdet" hidden><td colspan="5"></td></tr>';
      });
      var wrap = document.createElement('div'); wrap.innerHTML = h + '</tbody></table>';
      wrap.querySelectorAll('tr.drill').forEach(function (tr) {
        tr.addEventListener('click', function () {
          var det = tr.nextElementSibling, cell = det.firstChild;
          if (!cell.firstChild) cell.appendChild(build(g[order[+tr.dataset.i]], lvls.slice(1)));
          det.hidden = !det.hidden;
        });
      });
      return wrap.firstChild;
    }
    var root = build(data, levels);
    box.appendChild(root);
  }
  var ad = document.getElementById('adata');
  if (ad) {
    var accts = JSON.parse(ad.textContent), cur = null, $ = function (id) { return document.getElementById(id); };
    function esc2(x) { return String(x == null ? '' : x).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
    function post(data) { return fetch('save.php', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams(data).toString()}).then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.success) throw new Error(j.error || 'failed'); return j; }); }); }
    function closeDrawer() { $('drawer').hidden = true; $('shade').hidden = true; cur = null; }
    function loadHist() {
      post({action: 'history', account: cur}).then(function (j) {
        $('dHist').className = 'hist';
        $('dHist').innerHTML = j.history.length ? j.history.map(function (h) {
          var f = h.FieldName === 'Active' ? 'Status' : h.FieldName === 'VendorName' ? 'name' : h.FieldName === 'FormerNames' ? 'former names' : h.FieldName, o = h.FieldName === 'Active' ? (h.OldValue === '1' ? 'Active' : 'Inactive') : h.OldValue, n = h.FieldName === 'Active' ? (h.NewValue === '1' ? 'Active' : 'Inactive') : h.NewValue;
          return '<div class="he"><b>' + esc2(h.EntityType === 'Vendor' ? 'Vendor ' + f : f) + '</b> from ' + esc2(h.EffectiveFrom) + '<br><span class="old">was: ' + esc2(o || '(blank)') + '</span><br><span class="new">now: ' + esc2(n || '(blank)') + '</span><br><span class="muted">saved ' + esc2(h.ChangedAt) + (h.ChangedBy ? ' by ' + esc2(h.ChangedBy) : '') + '</span></div>';
        }).join('') : 'No changes yet.';
      }).catch(function (e) { $('dHist').className = 'hist muted'; $('dHist').textContent = 'Could not load history (' + e.message + ').'; });
    }
    document.querySelectorAll('tr.acc').forEach(function (tr) {
      tr.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('a.vinv')) return;
        cur = tr.dataset.account; var a = accts[cur];
        $('dTitle').textContent = cur + ' \u2014 ' + a.vendor;
        $('fVName').value = a.vendor; $('fFormer').value = a.former || ''; $('fActive').value = a.active ? '1' : '0'; $('fSite').value = a.site; $('fStype').value = a.stype; $('fNum').value = a.acctnum; $('fSvc').value = a.svcaddr; $('fRemit').value = a.remit; $('fNotes').value = a.notes;
        $('fRemitLbl').textContent = 'Remit address (' + a.vendor + ')';
        $('fEff').value = new Date().toISOString().slice(0, 10); $('dMsg').textContent = ''; $('dHist').className = 'hist muted'; $('dHist').textContent = 'Loading\u2026';
        $('drawer').hidden = false; $('shade').hidden = false; loadHist();
      });
    });
    $('dClose').addEventListener('click', closeDrawer); $('dCancel').addEventListener('click', closeDrawer); $('shade').addEventListener('click', closeDrawer);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && cur) closeDrawer(); });
    $('dSave').addEventListener('click', function () {
      $('dMsg').textContent = 'Saving\u2026';
      post({action: 'saveAccount', account: cur, vname: $('fVName').value, former: $('fFormer').value, active: $('fActive').value, site: $('fSite').value, stype: $('fStype').value, acctnum: $('fNum').value, svcaddr: $('fSvc').value, remit: $('fRemit').value, notes: $('fNotes').value, effective: $('fEff').value})
        .then(function () { location.reload(); })
        .catch(function (e) { $('dMsg').textContent = "Couldn't save: " + e.message; });
    });
  }
  var sd = document.getElementById('sgSeg');
  if (sd) {
    var sIn = document.getElementById('sgIn');
    sd.querySelectorAll('button').forEach(function (b) {
      b.addEventListener('click', function () {
        var cur = sIn.value ? sIn.value.split(',') : [], g = b.dataset.g;
        if (g === '') cur = []; else { var k = cur.indexOf(g); if (k >= 0) cur.splice(k, 1); else cur.push(g); }
        sIn.value = cur.join(','); document.getElementById('f').submit();
      });
    });
    var sdata = document.getElementById('sdata');
    if (sdata && sIn && sIn.value) {
      var rows = JSON.parse(sdata.textContent), lv = sIn.value.split(',');
      var SK = {vendor: function (r) { return r.v; }, account: function (r) { return r.a; }, billing: function (r) { return r.b; }, status: function (r) { return r.off ? 'Inactive (not on profile)' : 'Active'; }};
      var SN = {vendor: 'Vendor', account: 'Account', billing: 'Billing', status: 'Status'};
      var esc3 = function (x) { return String(x == null ? '' : x).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); };
      var sbuild = function (items, lvls) {
        var w = document.createElement('div');
        if (!lvls.length) {
          w.innerHTML = '<table><thead><tr><th>Vendor</th><th>Account</th><th>Service</th><th>Billing</th><th class="n">Rate</th><th class="n">Change $</th><th class="n">Change %</th><th>Unit</th><th>From</th><th>To</th><th>Source</th></tr></thead><tbody>' + items.map(function (r) {
            return '<tr class="rr' + (r.off ? ' info' : '') + (r.der ? ' der' : '') + '" data-sid="' + r.sid + '" data-rid="' + (r.rid || 0) + '"><td>' + esc3(r.v) + '</td><td>' + esc3(r.a) + '</td><td style="white-space:normal">' + esc3(r.n) + '</td><td>' + esc3(r.b) + '</td><td class="n"><strong>' + esc3(r.rate) + '</strong></td><td class="n ' + (r.chg ? (r.chg[0] === '+' ? 'up' : 'dn') : '') + '">' + esc3(r.chg) + '</td><td class="n ' + (r.pct ? (r.pct[0] === '+' ? 'up' : 'dn') : '') + '">' + esc3(r.pct) + '</td><td>' + esc3(r.unit) + '</td><td>' + (r.from ? esc3(r.from) : '&mdash;') + '</td><td>' + (r.to ? esc3(r.to) : (r.rate ? 'current' : '')) + '</td><td class="muted">' + esc3(r.src) + '</td></tr>'; }).join('') + '</tbody></table>';
          return w.firstChild;
        }
        var l = lvls[0], g = {}, order = [];
        items.forEach(function (r) { var k = SK[l](r); if (!g[k]) { g[k] = []; order.push(k); } g[k].push(r); });
        order.sort(function (a, b) { return a.localeCompare(b, undefined, {numeric: true}); });
        w.innerHTML = '<table class="grp"><thead><tr><th>' + SN[l] + '</th><th class="n">Rate lines</th></tr></thead><tbody>' + order.map(function (k, i) {
          return '<tr class="drill" data-i="' + i + '"><td>' + esc3(k) + '</td><td class="n">' + g[k].length + '</td></tr><tr class="gdet" hidden><td colspan="2"></td></tr>'; }).join('') + '</tbody></table>';
        w.querySelectorAll('tr.drill').forEach(function (tr) {
          tr.addEventListener('click', function () { var det = tr.nextElementSibling, cell = det.firstChild; if (!cell.firstChild) cell.appendChild(sbuild(g[order[+tr.dataset.i]], lvls.slice(1))); det.hidden = !det.hidden; });
        });
        return w.firstChild;
      };
      document.getElementById('sv').appendChild(sbuild(rows, lv));
    }
  }
  (function () {   // Renewals & expiry panel: pick the vendor, then one of its services (or a new one)
    var nw = document.getElementById('tmNew'); if (!nw) return;
    var $t = function (i) { return document.getElementById(i); }, D = JSON.parse($t('tmData').textContent);
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
    function fillSvc(vid, pick) {
      var sel = $t('tmSvc'), nv = vid === 'new'; sel.disabled = !vid || nv;
      $t('tmNewV').style.display = nv ? 'flex' : 'none'; $t('tmAcct').closest('label').style.display = nv ? 'none' : '';
      if (nv) { sel.innerHTML = '<option value="new">+ A new service for the new vendor</option>'; sel.value = 'new'; $t('tmNewRow').style.display = 'flex'; return; }
      if (!vid) { sel.innerHTML = '<option value="">Choose the vendor first</option>'; $t('tmNewRow').style.display = 'none'; return; }
      sel.innerHTML = '<option value="">Choose a service&hellip;</option><option value="new">+ A new service for this vendor</option>' + D.svcs.filter(function (s) { return String(s.vid) === String(vid); })
        .map(function (s) { return '<option value="' + s.id + '">' + esc(s.a + ' \u2014 ' + s.n + (s.off ? ' (inactive)' : '')) + '</option>'; }).join('');
      $t('tmAcct').innerHTML = D.accts.filter(function (c) { return String(c.vid) === String(vid); }).map(function (c) { return '<option value="' + esc(c.c) + '">' + esc(c.c + (c.site ? ' (' + c.site + ')' : '')) + '</option>'; }).join('');
      sel.value = pick || ''; $t('tmNewRow').style.display = sel.value === 'new' ? 'flex' : 'none';
    }
    function open(sid, s, e) {
      var sv = sid ? D.svcs.filter(function (x) { return String(x.id) === String(sid); })[0] : null;
      $t('tmBox').style.display = ''; $t('tmForm').style.display = ''; $t('tmVend').value = sv ? sv.vid : ''; fillSvc(sv ? sv.vid : '', sid || '');
      $t('tmS').value = s || ''; $t('tmE').value = e || ''; $t('tmMsg').textContent = '';
    }
    nw.addEventListener('click', function () { open('', '', ''); });
    document.querySelectorAll('.tmEdit').forEach(function (b) { b.addEventListener('click', function () { open(b.dataset.sid, b.dataset.s, b.dataset.e); $t('tmForm').scrollIntoView({block: 'nearest'}); }); });
    $t('tmCancel').addEventListener('click', function () { $t('tmForm').style.display = 'none'; $t('tmBox').style.display = 'none'; });
    $t('tmVend').addEventListener('change', function () { fillSvc(this.value, ''); });
    $t('tmSvc').addEventListener('change', function () { $t('tmNewRow').style.display = this.value === 'new' ? 'flex' : 'none'; });
    $t('tmSave').addEventListener('click', function () {
      var m = $t('tmMsg'), v = $t('tmSvc').value, d = {start: $t('tmS').value, end: $t('tmE').value};
      if (!$t('tmVend').value) { m.textContent = 'Choose the vendor'; return; }
      if (!v) { m.textContent = 'Choose the service'; return; }
      if (v === 'new' && $t('tmVend').value === 'new') {
        var vn = $t('tmVName').value.trim(), ac = $t('tmACode').value.trim().toUpperCase();
        if (!vn || !/^[A-Z0-9][A-Z0-9 _-]{0,19}$/.test(ac) || !$t('tmName').value.trim()) { m.textContent = 'Enter the vendor name, an account code and the service name'; return; }
        Object.assign(d, {action: 'addService', newvendor: vn, account: ac, name: $t('tmName').value, billing: $t('tmBill').value});
      }
      else if (v === 'new') { if (!$t('tmAcct').value || !$t('tmName').value.trim()) { m.textContent = 'Choose the account and enter the service name'; return; } Object.assign(d, {action: 'addService', account: $t('tmAcct').value, name: $t('tmName').value, billing: $t('tmBill').value}); }
      else Object.assign(d, {action: 'setTerm', service: v});
      m.textContent = 'Saving\u2026';
      fetch('save.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams(d).toString()})
        .then(function (r) { return r.json().catch(function () { return {success: false, error: 'Unexpected reply from the server'}; }); })
        .then(function (j) { if (j.success) { var u = new URL(location.href); u.searchParams.delete('term'); location.href = u.toString(); } else m.textContent = j.error || 'Not saved'; });   // drop ?term= so the form does not reopen
    });
    var tp = new URLSearchParams(location.search).get('term');   // arriving from "Set renewal" on an invoice line: open the form on that service
    if (tp) { var tsv = D.svcs.filter(function (x) { return String(x.id) === tp; })[0]; if (tsv) { open(tp, tsv.ts, tsv.te); $t('tmForm').scrollIntoView({block: 'nearest'}); } }
  })();
  var rAdd = document.getElementById('rAdd');
  if (rAdd) {
    var opts = JSON.parse(document.getElementById('sopts').textContent), $r = function (id) { return document.getElementById(id); };
    var sel = $r('rSvc'); opts.forEach(function (o) { var op = document.createElement('option'); op.value = o.id; op.textContent = o.l; op.dataset.b = o.b; sel.appendChild(op); });
    var rowsAll = JSON.parse(document.getElementById('sdata').textContent), byRid = {}, editing = 0;
    rowsAll.forEach(function (r) { if (r.rid) byRid[r.rid] = r; });
    function prefillRate() {   // a new rate starts from the service's newest rate (amount and unit) and its renewal dates, so only what changed needs typing
      var sv = opts.filter(function (x) { return String(x.id) === String(sel.value); })[0] || {}, last = rowsAll.filter(function (x) { return String(x.sid) === String(sel.value) && x.rate !== ''; })[0];
      var b = $r('rBill').value, amt = last ? (last.raw || String(last.rate).replace(/[$,]/g, '')) : '';
      $r('rRate').value = amt; $r('rCm').value = '';
      var u = last && last.unit && last.unit !== 'billed' ? last.unit : (sv.te ? 'per year' : (b === 'Usage' ? 'per minute' : (b === 'Variable' ? 'per invoice' : 'per month')));
      $r('rUnit').value = u; $r('rEff').value = sv.ts || new Date().toISOString().slice(0, 10); $r('rTo').value = sv.te || '';
    }
    function openRate(sid, rid, from) {
      editing = rid || 0; var r = rid ? byRid[rid] : null;
      var dr = !rid && from ? rowsAll.filter(function (x) { return String(x.sid) === String(sid) && x.der && x.from === from && x.num !== ''; })[0] : null;   // a row derived from the invoices: start from that row, not the newest rate
      if (sid) sel.value = sid;
      $r('rBill').value = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].dataset.b : 'Fixed';
      sel.disabled = !!r; $r('rTitle').textContent = r ? 'Edit rate' : 'Add a rate'; $r('rToLbl').hidden = false; $r('rDel').hidden = !r;
      if (r) { $r('rRate').value = r.raw; $r('rUnit').value = r.unit; $r('rEff').value = r.from; $r('rTo').value = r.rto; $r('rCm').value = r.cm; }
      else if (dr) {
        var us = rowsAll.filter(function (x) { return String(x.sid) === String(sid) && !x.der && x.unit; })[0];
        $r('rRate').value = String(dr.num); $r('rUnit').value = us ? us.unit : 'per month'; $r('rEff').value = dr.from; $r('rTo').value = dr.to || ''; $r('rCm').value = 'From the invoices'; $r('rTitle').textContent = 'Add this billed amount as a rate';
      }
      else if (sid) prefillRate();
      else { $r('rRate').value = ''; $r('rCm').value = ''; $r('rEff').value = new Date().toISOString().slice(0, 10); $r('rTo').value = ''; $r('rUnit').value = 'per month'; }
      $r('rMsg').textContent = ''; $r('drawer').hidden = false; $r('shade').hidden = false; $r('rRate').focus();
    }
    var billChanged = false;
    function closeRate() { $r('drawer').hidden = true; $r('shade').hidden = true; if (billChanged) location.reload(); }
    function post(d) { return fetch('save.php', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams(d).toString()}).then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.success) throw new Error(j.error || 'failed'); return j; }); }); }
    sel.addEventListener('change', function () { $r('rBill').value = sel.options[sel.selectedIndex].dataset.b; if (!editing) prefillRate(); });
    $r('rBill').addEventListener('change', function () {
      var o = sel.options[sel.selectedIndex]; $r('rMsg').textContent = 'Saving billing\u2026';
      post({action: 'setBilling', service: sel.value, billing: $r('rBill').value})
        .then(function () { o.dataset.b = $r('rBill').value; billChanged = true; $r('rMsg').textContent = 'Billing saved.'; })
        .catch(function (e) { $r('rBill').value = o.dataset.b; $r('rMsg').textContent = "Couldn't save billing: " + e.message; });
    });
    rAdd.addEventListener('click', function () { openRate(null, 0); });
    document.addEventListener('click', function (e) { var tr = e.target.closest && e.target.closest('tr.rr'); if (tr) openRate(tr.dataset.sid, parseInt(tr.dataset.rid, 10) || 0, tr.dataset.from || ''); });
    $r('rClose').addEventListener('click', closeRate); $r('rCancel').addEventListener('click', closeRate); $r('shade').addEventListener('click', closeRate);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeRate(); });
    var rp = new URLSearchParams(location.search).get('rate');   // arriving from Edit amount on Renewals: open that service's newest rate
    if (rp) { var rr = rowsAll.filter(function (x) { return String(x.sid) === rp; })[0]; if (rr && rr.rid) openRate(rp, rr.rid); else if (rr && rr.der) openRate(rp, 0, rr.from); else openRate(rp, 0); }
    $r('rSave').addEventListener('click', function () {
      $r('rMsg').textContent = 'Saving\u2026';
      var d = editing ? {action: 'updateRate', rateid: editing, rate: $r('rRate').value, unit: $r('rUnit').value, from: $r('rEff').value, to: $r('rTo').value, comment: $r('rCm').value}
                      : {action: 'addRate', service: sel.value, rate: $r('rRate').value, unit: $r('rUnit').value, effective: $r('rEff').value, to: $r('rTo').value, comment: $r('rCm').value};
      post(d).then(function () { location.reload(); }).catch(function (e) { $r('rMsg').textContent = "Couldn't save: " + e.message; });
    });
    $r('rDel').addEventListener('click', function () {
      if (!editing || !window.confirm('Delete this rate line? It is recorded in the change log.')) return;
      post({action: 'deleteRate', rateid: editing}).then(function () { location.reload(); }).catch(function (e) { $r('rMsg').textContent = "Couldn't delete: " + e.message; });
    });
  }
  var tbtn = document.getElementById('trendBtn');
  if (tbtn) {
    var T = JSON.parse(document.getElementById('tdata').textContent), tMode = 'year', tMeas = 'total', box = document.getElementById('trendBox'), tip = document.getElementById('trendTip');
    var MN = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'], MI = {total: 5, sub: 3, tax: 4};
    function cur(v) { return '$' + Math.round(v).toLocaleString('en-US'); }
    function cur2(v) { return '$' + v.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
    function series() {
      var m = {}, order = [];
      T.forEach(function (r) {
        var k = tMode === 'year' ? String(r[0]) : r[0] + '-' + (r[1] < 10 ? '0' : '') + r[1];
        if (!m[k]) { m[k] = {k: k, n: 0, sub: 0, tax: 0, total: 0}; order.push(k); }
        m[k].n += r[2]; m[k].sub += r[3]; m[k].tax += r[4]; m[k].total += r[5];
      });
      return order.map(function (k) { return m[k]; });
    }
    function lab(k) { return tMode === 'year' ? k : MN[parseInt(k.slice(5), 10) - 1] + " '" + k.slice(2, 4); }
    function niceMax(v) { if (v <= 0) return 1; var p = Math.pow(10, Math.floor(Math.log10(v))), f = v / p; return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p; }
    function draw() {
      var ch = document.getElementById('trendChart'), d = series(), W = Math.max(480, ch.clientWidth || 1000), H = 260, L = 64, R = 10, Tp = 10, B = 30;
      if (!d.length) { ch.innerHTML = '<p class="muted">No invoices match the filters.</p>'; document.getElementById('trendTable').innerHTML = ''; return; }
      var mx = niceMax(Math.max.apply(null, d.map(function (x) { return x[tMeas]; })) || 1), pw = W - L - R, bw = pw / d.length, gap = Math.min(8, bw * 0.25), svg = '<svg viewBox="0 0 ' + W + ' ' + H + '" width="' + W + '" height="' + H + '">';
      for (var i = 0; i <= 4; i++) { var y = Tp + (H - Tp - B) * (1 - i / 4); svg += '<line class="grid" x1="' + L + '" x2="' + (W - R) + '" y1="' + y + '" y2="' + y + '"/><text x="' + (L - 6) + '" y="' + (y + 4) + '" text-anchor="end">' + cur(mx * i / 4) + '</text>'; }
      var every = Math.ceil(d.length / 24);
      d.forEach(function (x, i) {
        var h = (H - Tp - B) * x[tMeas] / mx, bx = L + i * bw + gap / 2, by = H - B - h, w = Math.max(2, bw - gap);
        svg += '<path class="bar" data-i="' + i + '" d="M' + bx + ',' + (H - B) + ' V' + (by + Math.min(4, h)) + ' Q' + bx + ',' + by + ' ' + (bx + Math.min(4, w / 2)) + ',' + by + ' H' + (bx + w - Math.min(4, w / 2)) + ' Q' + (bx + w) + ',' + by + ' ' + (bx + w) + ',' + (by + Math.min(4, h)) + ' V' + (H - B) + ' Z"/>';
        if (i % every === 0) svg += '<text x="' + (bx + w / 2) + '" y="' + (H - 10) + '" text-anchor="middle">' + lab(x.k) + '</text>';
      });
      ch.innerHTML = svg + '</svg>';
      ch.querySelectorAll('.bar').forEach(function (b) {
        b.addEventListener('mousemove', function (e) {
          var x = d[+b.dataset.i], r = box.getBoundingClientRect();
          tip.innerHTML = '<strong>' + lab(x.k) + '</strong><br>Total ' + cur2(x.total) + '<br>Sub-total ' + cur2(x.sub) + '<br>Tax ' + cur2(x.tax) + '<br>' + x.n + ' invoice' + (x.n === 1 ? '' : 's');
          tip.hidden = false; tip.style.left = Math.min(e.clientX - r.left + 14, r.width - 170) + 'px'; tip.style.top = (e.clientY - r.top + 14) + 'px';
        });
        b.addEventListener('mouseleave', function () { tip.hidden = true; });
      });
      var th = '<table><thead><tr><th>' + (tMode === 'year' ? 'Year' : 'Month') + '</th><th class="n">Invoices</th><th class="n">Sub-total</th><th class="n">Tax</th><th class="n">Total</th></tr></thead><tbody>';
      d.slice().reverse().forEach(function (x) { th += '<tr><td>' + lab(x.k) + '</td><td class="n">' + x.n + '</td><td class="n">' + cur2(x.sub) + '</td><td class="n">' + cur2(x.tax) + '</td><td class="n">' + cur2(x.total) + '</td></tr>'; });
      document.getElementById('trendTable').innerHTML = th + '</tbody></table>';
    }
    tbtn.addEventListener('click', function () { box.hidden = !box.hidden; tbtn.textContent = box.hidden ? 'Trend chart' : 'Hide chart'; if (!box.hidden) draw(); try { sessionStorage.setItem('itpTrend', box.hidden ? '' : '1'); } catch (e) {} });
    document.getElementById('trendSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; tMode = b.dataset.t; [].forEach.call(this.children, function (x) { x.classList.toggle('active', x === b); }); draw(); });
    document.getElementById('trendMeas').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; tMeas = b.dataset.m; [].forEach.call(this.children, function (x) { x.classList.toggle('active', x === b); }); draw(); });
    document.getElementById('trendTbl').addEventListener('click', function () { var t = document.getElementById('trendTable'), c = document.getElementById('trendChart'); t.hidden = !t.hidden; c.hidden = !t.hidden; this.textContent = t.hidden ? 'Show table' : 'Show chart'; });
    try { if (sessionStorage.getItem('itpTrend') === '1') { box.hidden = false; tbtn.textContent = 'Hide chart'; draw(); } } catch (e) {}
  }
  // "Add as a service" on an invoice line that has no service yet: creates the service on the invoice's account and links the line to it.
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('button.asvc'); if (!b) return;
    var box = b.nextElementSibling && b.nextElementSibling.classList.contains('asvcBox') ? b.nextElementSibling : null;
    if (box) { box.remove(); return; }
    box = document.createElement('span'); box.className = 'asvcBox'; box.style.cssText = 'display:inline-flex;gap:8px;align-items:center;flex-wrap:wrap;margin-left:10px;font-size:12px';
    box.innerHTML = 'Billing <select class="bl"><option value="Fixed">Fixed</option><option value="Variable">Variable</option><option value="Usage">Usage</option></select> Renews / expires (optional) <input type="date" class="en"> <button type="button" class="linkbtn go" style="font-weight:600">Save</button> <span class="am" style="color:#8e2c27"></span>';
    b.insertAdjacentElement('afterend', box);
    box.querySelector('.go').addEventListener('click', function () {
      var m = box.querySelector('.am'); m.textContent = 'Saving\u2026';
      fetch('save.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams({action: 'serviceFromLine', line: b.dataset.line, billing: box.querySelector('.bl').value, end: box.querySelector('.en').value}).toString()})
        .then(function (r) { return r.json().catch(function () { return {success: false, error: 'Unexpected reply from the server'}; }); })
        .then(function (j) { if (j.success) { b.remove(); box.innerHTML = '<span style="color:#2f6b3a">Added as a service' + (j.linked ? ' (linked to the existing one)' : '') + '. It is on the Services &amp; rates tab.</span>'; } else m.textContent = j.error || 'Not saved'; });
    });
  });
  document.addEventListener('click', function (e) {   // Renewals: show or hide a service's earlier periods
    var t = e.target.closest && e.target.closest('button.oldTgl'); if (!t) return;
    var r = t.closest('tr').nextElementSibling, open = null;
    while (r && r.classList.contains('oldp')) { if (open === null) open = !r.hidden; r.hidden = open; r = r.nextElementSibling; }
    t.innerHTML = (open ? '&#9656; ' : '&#9662; ') + t.textContent.replace(/[^0-9]/g, '') + ' earlier';
  });
  (function () {   // Renewals stat tiles: click one to show only the renewals in that group (click again, or Tracked, to clear); matching vendors open
    var bar = document.getElementById('renStats'); if (!bar) return;
    bar.addEventListener('click', function (e) {
      var t = e.target.closest('.stat.tile'); if (!t) return;
      var cat = t.classList.contains('on') ? '' : t.getAttribute('data-cat');
      bar.querySelectorAll('.stat.tile').forEach(function (x) { x.classList.toggle('on', x.getAttribute('data-cat') === cat); });
      document.querySelectorAll('#renTbl tr.rv').forEach(function (rv) {
        var d = rv.nextElementSibling, match = !cat || (' ' + rv.getAttribute('data-cats') + ' ').indexOf(' ' + cat + ' ') >= 0;
        rv.style.display = match ? '' : 'none';
        if (d) {
          if (d.dataset.was === undefined) d.dataset.was = d.hidden ? '1' : '0';
          d.style.display = match ? '' : 'none';
          d.hidden = cat ? !match : d.dataset.was === '1';
          if (!cat) delete d.dataset.was;
          d.querySelectorAll('tr.rs').forEach(function (r) {
            var show = !cat || r.getAttribute('data-c') === cat; r.style.display = show ? '' : 'none';
            var n = r.nextElementSibling; while (n && n.classList.contains('oldp')) { n.style.display = show ? '' : 'none'; n = n.nextElementSibling; }
          });
        }
      });
    });
  })();
  document.addEventListener('click', function (e) {   // Renewals tab: click a vendor to open or close all of its renewals and subscriptions
    var tr = e.target.closest && e.target.closest('tr.rv'); if (!tr || !tr.nextElementSibling) return;
    tr.nextElementSibling.hidden = !tr.nextElementSibling.hidden;
  });
  document.addEventListener('click', function (e) {   // Edit lines: change, add or remove the lines of an invoice and fix its totals
    var b = e.target.closest && e.target.closest('button.editInv'); if (!b) return;
    var td = b.closest('td'), orig = td.innerHTML, id = b.dataset.id;
    b.disabled = true; b.textContent = 'Loading…';
    function post(d) { return fetch('save.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams(d).toString()}).then(function (r) { return r.json().catch(function () { return {success: false, error: 'Unexpected reply from the server'}; }); }); }
    function esc2(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
    post({action: 'invoiceLines', invoice: id}).then(function (j) {
      if (!j.success) { b.disabled = false; b.textContent = 'Edit lines'; window.alert(j.error || 'Could not load the invoice'); return; }
      var SVC = j.services, inf = j.lines.filter(function (l) { return l.info; }), editable = j.lines.filter(function (l) { return !l.info; });
      td.innerHTML = '<div class="edInv" style="max-width:760px"><table><thead><tr><th>Service</th><th class="n">Amount</th><th></th></tr></thead><tbody></tbody></table>' +
        (inf.length ? '<div class="muted" style="font-size:11.5px;margin:4px 0">Information-only lines (not edited here): ' + inf.map(function (l) { return esc2(l.name); }).join(', ') + '</div>' : '') +
        '<div style="margin:6px 0"><button type="button" class="lnbtn edAdd" style="margin-left:0">+ Add a line</button></div>' +
        '<div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin:8px 0"><label style="font-size:11px">Sub-total<br><input class="edSub text-input" inputmode="decimal" style="width:110px;text-align:right"></label>' +
        '<label style="font-size:11px">Tax<br><input class="edTax text-input" inputmode="decimal" style="width:100px;text-align:right"></label><label style="font-size:11px">Total<br><input class="edTot text-input" inputmode="decimal" style="width:110px;text-align:right"></label>' +
        '<button type="button" class="addbtn edSave" style="float:none">Save</button><button type="button" class="linkbtn edCancel">Cancel</button><span class="edMsg" style="font-size:12.5px;color:#8e2c27"></span></div>' +
        '<div class="muted" style="font-size:11.5px">Changing an amount updates the sub-total (and the tax at 13% and total) unless you type over them. Usage lines keep their quantity and rate as imported.</div></div>';
      var box = td.querySelector('.edInv'), tbody = box.querySelector('tbody'), q = function (s) { return box.querySelector(s); };
      var sub = q('.edSub'), tax = q('.edTax'), tot = q('.edTot'), r2 = function (x) { return Math.round((x + 1e-9) * 100) / 100; };
      function sumLines() { var s = 0; tbody.querySelectorAll('.am').forEach(function (i) { var v = parseFloat(i.value.replace(/[$,]/g, '')); if (!isNaN(v)) s += v; }); return r2(s); }
      var autoSub = Math.abs(j.invoice.sub - r2(editable.reduce(function (s, l) { return s + l.amt; }, 0))) < 0.005, autoTax = Math.abs(j.invoice.tax - r2(j.invoice.sub * 0.13)) < 0.011, autoTot = Math.abs(j.invoice.total - r2(j.invoice.sub + j.invoice.tax)) < 0.005;
      sub.value = j.invoice.sub.toFixed(2); tax.value = j.invoice.tax.toFixed(2); tot.value = j.invoice.total.toFixed(2);
      function recalc(from) {
        if (from === 'line' && autoSub) sub.value = sumLines().toFixed(2);
        if ((from === 'line' || from === 'sub') && autoTax) tax.value = r2((parseFloat(sub.value) || 0) * 0.13).toFixed(2);
        if (from !== 'tot' && autoTot) tot.value = r2((parseFloat(sub.value) || 0) + (parseFloat(tax.value) || 0)).toFixed(2);
      }
      function addRow(l) {
        var tr = document.createElement('tr'), cur = l ? l.sid : 0;
        tr.dataset.id = l ? l.id : 0; tr.dataset.sid = l ? l.sid : 0; tr.dataset.name = l ? l.name : '';
        tr.innerHTML = '<td style="vertical-align:top"><select class="sv text-input" style="display:block;width:100%;box-sizing:border-box"><option value="0">Other charge (type the name)</option>' + SVC.map(function (s) { return '<option value="' + s.id + '"' + (s.id === cur ? ' selected' : '') + '>' + esc2(s.n) + '</option>'; }).join('') + '</select>' +
          '<input class="nm text-input" maxlength="200" placeholder="Name of the charge" value="' + esc2(cur ? '' : (l ? l.name : '')) + '" style="display:' + (cur ? 'none' : 'block') + ';width:100%;box-sizing:border-box;margin-top:4px"></td>' +
          '<td style="vertical-align:top"><input class="am text-input" inputmode="decimal" style="width:110px;text-align:right" value="' + (l ? l.amt.toFixed(2) : '') + '"></td><td><button type="button" class="rm linkbtn" title="Remove this line">&times;</button></td>';
        tr.querySelector('.sv').addEventListener('change', function () { tr.querySelector('.nm').style.display = this.value === '0' ? 'block' : 'none'; });
        tr.querySelector('.am').addEventListener('input', function () { recalc('line'); });
        tr.querySelector('.rm').addEventListener('click', function () { tr.remove(); recalc('line'); });
        tbody.appendChild(tr);
      }
      editable.forEach(addRow);
      q('.edAdd').addEventListener('click', function () { addRow(null); });
      sub.addEventListener('input', function () { autoSub = false; recalc('sub'); }); tax.addEventListener('input', function () { autoTax = false; recalc('tax'); }); tot.addEventListener('input', function () { autoTot = false; });
      q('.edCancel').addEventListener('click', function () { td.innerHTML = orig; });
      q('.edSave').addEventListener('click', function () {
        var m = q('.edMsg'); m.style.color = '#8e2c27'; m.textContent = '';
        var ls = []; tbody.querySelectorAll('tr').forEach(function (tr) {
          var a = tr.querySelector('.am').value.trim(); if (a === '') return;
          var sv = tr.querySelector('.sv').value, nm = sv === '0' ? tr.querySelector('.nm').value : (sv === tr.dataset.sid ? tr.dataset.name : '');
          ls.push({id: tr.dataset.id, service: sv, name: nm, amount: a});
        });
        if (sub.value.trim() === '') { m.textContent = 'Enter the sub-total'; return; }
        m.textContent = 'Saving…';
        post({action: 'updateInvoice', invoice: id, lines: JSON.stringify(ls), subtotal: sub.value, tax: tax.value, total: tot.value}).then(function (r) {
          if (!r.success) { m.textContent = r.error || 'Not saved'; return; } m.style.color = '#2f6b3a'; m.textContent = 'Saved. Reloading…'; setTimeout(function () { location.reload(); }, 500);
        });
      });
    });
  });
  document.addEventListener('click', function (e) {   // Delete invoice (an invoice keyed in by mistake): asks first, then removes it and its lines
    var b = e.target.closest && e.target.closest('button.delInv'); if (!b) return;
    if (!window.confirm('Delete invoice ' + b.dataset.d + ' and all of its lines? This cannot be undone.')) return;
    b.disabled = true; b.textContent = 'Deleting\u2026';
    fetch('save.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams({action: 'deleteInvoice', invoice: b.dataset.id}).toString()})
      .then(function (r) { return r.json().catch(function () { return {success: false, error: 'Unexpected reply from the server'}; }); })
      .then(function (j) { if (j.success) location.reload(); else { b.disabled = false; b.textContent = 'Delete invoice'; window.alert(j.error || 'Not deleted'); } });
  });
  // Click an invoice row to open or close its lines.
  document.addEventListener('click', function (e) {
    var tr = e.target.closest && e.target.closest('tr.inv');
    if (tr && tr.nextElementSibling && tr.nextElementSibling.classList.contains('lines')) tr.nextElementSibling.hidden = !tr.nextElementSibling.hidden;
  });
  // Click any column heading to sort that table (again to reverse). A row that has a companion row after it
  // (an invoice's lines, a group's detail) travels with it.
  document.addEventListener('click', function (e) {
    var th = e.target.closest && e.target.closest('th');
    if (!th) return;
    var tb = th.closest('table'); if (!tb || !tb.tBodies[0] || tb.closest('tr.lines')) return;
    var body = tb.tBodies[0], idx = th.cellIndex, num = th.classList.contains('n'), dir = (tb.dataset.sc == idx && tb.dataset.sd === 'asc') ? 'desc' : 'asc';
    var units = [];
    Array.prototype.slice.call(body.children).forEach(function (r) {
      if ((r.classList.contains('lines') || r.classList.contains('gdet') || r.classList.contains('rvd') || r.classList.contains('oldp')) && units.length) units[units.length - 1].push(r); else units.push([r]);
    });
    function val(u) { var c = u[0].cells[idx]; var t = c ? (c.dataset.v !== undefined ? c.dataset.v : c.textContent.trim()) : ''; if (num) { var f = parseFloat(t.replace(/[$,]/g, '')); return isNaN(f) ? -Infinity : f; } return t; }
    units.sort(function (a, c) {
      var x = val(a), y = val(c), r = num ? (x - y) || 0 : String(x).localeCompare(String(y), undefined, {numeric: true, sensitivity: 'base'});
      return dir === 'asc' ? r : -r;
    });
    units.forEach(function (u) { u.forEach(function (r) { body.appendChild(r); }); });
    tb.dataset.sc = idx; tb.dataset.sd = dir;
    tb.querySelectorAll(':scope > thead th').forEach(function (h) { h.removeAttribute('data-dir'); });
    th.setAttribute('data-dir', dir);
  });
})();
</script>
</body>
</html>
