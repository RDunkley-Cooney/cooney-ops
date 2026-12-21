<?php
/**
 * Fuel > Yard Tanks: bulk tank monitor readings (Franklin Electric, imported daily at 4:00 AM, Task 32).
 * Reads dbo.vFuelTankInventory (a reading), dbo.vFuelTankDelivery (a delivery) and dbo.vFuelTankUsage (litres used between readings). Litres, cm, deg C. Net = corrected to 15 C. Read only.
 */
$pageTitle = 'Yard Tanks';
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-yard-tanks');
require_once __DIR__ . '/../../includes/ui.php';
// The SQL driver returns datetimes as 'Nov  1 2026 12:00:00:000AM'; strtotime needs the ':000' dropped first.
function yt_ts($v) {
    $v = trim((string)$v); if ($v === '') return false;
    if (preg_match('/^([A-Za-z]{3})[A-Za-z]*\.?\s+(\d{1,2}),?\s+(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?::\d{3})?\s*([AP]M)?)?/i', $v, $m)) {   // 'Jan  6 2026 12:00:00:000AM'
        $h = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : 0; $ap = strtoupper($m[7] ?? ''); if ($ap === 'PM' && $h < 12) $h += 12; if ($ap === 'AM' && $h === 12) $h = 0;
        $t = strtotime($m[2] . ' ' . $m[1] . ' ' . $m[3]); return $t ? $t + $h * 3600 + (int)($m[5] ?? 0) * 60 + (int)($m[6] ?? 0) : false;
    }
    return strtotime(preg_replace('/:\d{3}(?=\s*[AP]M)/i', '', $v));
}
$isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
$today = date('Y-m-d');
$presets = ['custom' => 'Custom Range', 'today' => 'Today', 'yesterday' => 'Yesterday', 'last7' => 'Last 7 Days', 'last30' => 'Last 30 Days', 'thisweek' => 'This Week', 'thismonth' => 'This Month', 'thisyear' => 'This Year', 'lastyear' => 'Last Year'];
$rng = isset($presets[$_GET['r'] ?? '']) ? $_GET['r'] : ($isDate($_GET['from'] ?? '') ? 'custom' : 'last7');
if ($rng === 'custom') { $to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $today; $from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime($to . ' -6 days')); }
elseif ($rng === 'today') { $from = $to = $today; }
elseif ($rng === 'yesterday') { $from = $to = date('Y-m-d', strtotime('-1 day')); }
elseif ($rng === 'last7') { $to = $today; $from = date('Y-m-d', strtotime('-6 days')); }
elseif ($rng === 'last30') { $to = $today; $from = date('Y-m-d', strtotime('-29 days')); }
elseif ($rng === 'thisweek') { $to = $today; $from = date('Y-m-d', strtotime('monday this week')); }
elseif ($rng === 'thismonth') { $to = $today; $from = date('Y-m-01'); }
elseif ($rng === 'thisyear') { $to = $today; $from = date('Y-01-01'); }
else { $from = date('Y-01-01', strtotime('-1 year')); $to = date('Y-12-31', strtotime('-1 year')); }
$mo = in_array($_GET['mo'] ?? '', array_map('strval', range(1, 12)), true) ? (int)$_GET['mo'] : 0; $qt = in_array($_GET['qt'] ?? '', ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $_GET['qt'] : '';
if ($mo || $qt) {   // narrow to a month or quarter of the year the range ends in
    $Y = (int)substr($to, 0, 4); $m1 = $mo ?: ((int)substr($qt, 1) - 1) * 3 + 1; $m2 = $mo ?: $m1 + 2;
    $from = sprintf('%04d-%02d-01', $Y, $m1); $to = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $Y, $m2))); $rng = 'custom';
}
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
$toX = date('Y-m-d', strtotime($to . ' +1 day'));   // end of the range, exclusive
$siteSel = trim((string)($_GET['site'] ?? '')); if (strlen($siteSel) > 40) $siteSel = substr($siteSel, 0, 40);
$pumpSites = []; $err = ''; $pumpOk = true; $pumpErr = ''; $use = []; $sites = []; $tanks = []; $dayUse = []; $deliv = []; $avgDay = []; $T14 = strtotime('-14 days');
try {
    $pdo = get_pdo();
    foreach ($pdo->query("SELECT DISTINCT Site FROM dbo.vFuelTankInventory WHERE Site IS NOT NULL ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $s) $sites[trim((string)$s)] = trim((string)$s);
    $sw = $siteSel !== '' ? ' AND Site = :s' : ''; $sp = $siteSel !== '' ? [':s' => $siteSel] : [];
    try { foreach ($pdo->query("SELECT DISTINCT LTRIM(RTRIM(Site)) FROM " . fuel_pump_src() . " WHERE Site IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $ps) $pumpSites[] = (string)$ps; } catch (Throwable $e9) { }
    $q = $pdo->prepare("SELECT * FROM (SELECT *, ROW_NUMBER() OVER (PARTITION BY Site, TankName ORDER BY ReadingTime DESC) AS rn FROM dbo.vFuelTankInventory WHERE 1=1$sw) x WHERE rn = 1 ORDER BY Site, TankName");
    $q->execute($sp); $tanks = $q->fetchAll(PDO::FETCH_ASSOC);
    $pumpOk = true;   // litres the yard pumps gave out (dbo.vFuelYardTrans) between each pair of tank readings; if that view cannot be read the page still shows the tank side
    try {
        $q = $pdo->prepare("SELECT u.Site, u.TankName, u.FromTime, u.ToTime, u.Hours, u.FromNetL, u.ToNetL, u.DeliveredNetL, u.Deliveries, u.UsedNetL, (SELECT TOP 1 i.TempC FROM dbo.vFuelTankInventory i WHERE i.Site = u.Site AND i.TankName = u.TankName AND i.ReadingTime = u.FromTime) AS FromTempC, (SELECT TOP 1 i.TempC FROM dbo.vFuelTankInventory i WHERE i.Site = u.Site AND i.TankName = u.TankName AND i.ReadingTime = u.ToTime) AS ToTempC, (SELECT TOP 1 i.GrossL FROM dbo.vFuelTankInventory i WHERE i.Site = u.Site AND i.TankName = u.TankName AND i.ReadingTime = u.FromTime) AS FromGrossL, (SELECT TOP 1 i.GrossL FROM dbo.vFuelTankInventory i WHERE i.Site = u.Site AND i.TankName = u.TankName AND i.ReadingTime = u.ToTime) AS ToGrossL, (SELECT SUM(d.DeliveredGrossL) FROM dbo.vFuelTankDelivery d WHERE d.Site = u.Site AND d.TankName = u.TankName AND d.EndTime > u.FromTime AND d.EndTime <= u.ToTime) AS DelGrossL, (SELECT COALESCE(SUM(t.Litres), 0) FROM " . fuel_pump_src('t') . " WHERE t.ProductType = u.Product AND UPPER(LTRIM(RTRIM(t.Site))) = UPPER(LTRIM(RTRIM(u.Site))) AND t.TransDateTime > u.FromTime AND t.TransDateTime <= u.ToTime) AS PumpL FROM dbo.vFuelTankUsage u WHERE u.ToTime >= :f AND u.ToTime < :t" . str_replace('Site', 'u.Site', $sw) . " ORDER BY u.ToTime");
        $q->execute([':f' => $from, ':t' => $toX] + $sp); $use = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ep) {
        $pumpOk = false; $pumpErr = safe_err($ep);
        $q = $pdo->prepare("SELECT Site, TankName, FromTime, ToTime, Hours, FromNetL, ToNetL, DeliveredNetL, Deliveries, UsedNetL, NULL AS FromTempC, NULL AS ToTempC, NULL AS FromGrossL, NULL AS ToGrossL, NULL AS DelGrossL, NULL AS PumpL FROM dbo.vFuelTankUsage WHERE ToTime >= :f AND ToTime < :t$sw ORDER BY ToTime");
        $q->execute([':f' => $from, ':t' => $toX] + $sp); $use = $q->fetchAll(PDO::FETCH_ASSOC);
    }
    $q = $pdo->prepare("SELECT * FROM dbo.vFuelTankDelivery WHERE EndTime >= :f AND EndTime < :t$sw ORDER BY EndTime DESC");
    $q->execute([':f' => $from, ':t' => $toX] + $sp); $deliv = $q->fetchAll(PDO::FETCH_ASSOC);
    $q = $pdo->prepare("SELECT Site, TankName, SUM(UsedNetL) AS U, SUM(Hours) AS H FROM dbo.vFuelTankUsage WHERE ToTime >= :f$sw GROUP BY Site, TankName");   // last 14 days, for days left
    $q->execute([':f' => date('Y-m-d', $T14)] + $sp);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if ((float)$r['H'] > 0) $avgDay[trim($r['Site']) . '|' . trim($r['TankName'])] = (float)$r['U'] / ((float)$r['H'] / 24);
    foreach ($use as $r) {   // daily litres used, by the date of the later reading
        $t = yt_ts($r['ToTime']); if (!$t) continue; $d = date('Y-m-d', $t);
        if (!isset($dayUse[$d])) $dayUse[$d] = ['u' => 0.0, 'd' => 0.0, 'p' => 0.0];
        $dayUse[$d]['u'] += (float)$r['UsedNetL']; $dayUse[$d]['d'] += (float)$r['DeliveredNetL']; $dayUse[$d]['p'] += (float)$r['PumpL'];
    }
    ksort($dayUse);
} catch (Throwable $e) { $err = safe_err($e); }
// Belleville has no tank monitor: its two tanks are dipped by hand (Fuel > Yard Dips, dbo.vFuelYardDipDaily) and shown here as ONE combined volume, against what the yard pumps gave out between dips.
require_once __DIR__ . '/../yard-dips/lib.php';
$dipAll = []; $dipIn = []; $dipPump = []; $dipErr = '';
// Belleville diesel pump transactions from a date on, as [time, litres] (the time of day when the pump record has one, else midnight), and the litres pumped between two moments.
$loadPumps = function ($fromDate) {
    $o = [];
    foreach (["SELECT CONVERT(varchar(19), TransDateTime, 120) AS T, Litres AS L", "SELECT CONVERT(varchar(10), TransDate, 120) + ' 00:00:00' AS T, Litres AS L"] as $sel) {
        try {
            $q = get_pdo()->prepare($sel . " FROM " . fuel_pump_src() . " WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BELLE%' AND ProductType = 'Diesel' AND TransDate >= :a");
            $q->execute([':a' => $fromDate]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o[] = [strtotime($r['T']), (float)$r['L']]; return $o;
        } catch (Throwable $e) { $o = []; }
    }
    return null;
};
$pumpBetween = function ($pumps, $t0, $t1) { $x = 0.0; foreach ($pumps as $p) if ($p[0] >= $t0 && $p[0] < $t1) $x += $p[1]; return $x; };
$dipAt = function ($d, $tm) { return strtotime($d . ' ' . (!empty($tm) ? $tm : '00:00') . ':00'); };
try {
    $dsel = "SELECT CONVERT(varchar(10), DipDate, 120) AS D, %s Tank1L, Tank2L, TanksKeyed, TotalL, CONVERT(varchar(10), PrevDate, 120) AS PD, %s ChangeL FROM dbo.vFuelYardDipDaily WHERE Site = 'Belleville' ORDER BY DipDate";
    try { $dipAll = get_pdo()->query(sprintf($dsel, "CONVERT(varchar(5), DipTime, 108) AS Tm,", "CONVERT(varchar(5), PrevTime, 108) AS PTm,"))->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e0) { $dipAll = get_pdo()->query(sprintf($dsel, "NULL AS Tm,", "NULL AS PTm,"))->fetchAll(PDO::FETCH_ASSOC); }   // before sql/210
} catch (Throwable $ed) { $dipErr = safe_err($ed); }
$showDip = $dipAll && ($siteSel === '' || strcasecmp($siteSel, 'Belleville') === 0);
if ($showDip) {
    foreach ($dipAll as $r) if ($r['D'] >= $from && $r['D'] <= $to) $dipIn[] = $r;
    $mn0 = null; foreach ($dipIn as $r) if ($r['PD'] && ($mn0 === null || $r['PD'] < $mn0)) $mn0 = $r['PD'];
    if ($mn0 !== null) { $dipPump = $loadPumps($mn0); if ($dipPump === null) $dipErr = 'the pump transactions could not be read'; }
}
$n0 = function ($v) { return $v === null || $v === '' ? '-' : number_format((float)$v); };
$tNet = 0.0; $tCap = 0.0; $oldN = 0; $waterN = 0; $minDays = null; $cards = [];
foreach ($tanks as $r) {
    $key = trim($r['Site']) . '|' . trim($r['TankName']); $rt = yt_ts($r['ReadingTime']); $old = !$rt || $rt < strtotime('-2 days');
    $net = (float)$r['NetL']; $tNet += $net; $tCap += (float)$r['CapacityL']; $water = (float)$r['WaterL'];
    if ($old) $oldN++; if ($water > 0) $waterN++;
    $dl = isset($avgDay[$key]) && $avgDay[$key] > 0 ? $net / $avgDay[$key] : null;
    if ($dl !== null && ($minDays === null || $dl < $minDays)) $minDays = $dl;
    $cards[] = ['r' => $r, 'rt' => $rt, 'old' => $old, 'water' => $water, 'dl' => $dl, 'avg' => $avgDay[$key] ?? null];
}
// Belleville joins the totals: its dips give the litres in the tanks, and each pair of dips gives use, pumped and delivered (a rise in the combined volume that the pumps do not explain is a delivery).
$bEv = []; $bTanks = 0; $bGross = 0.0; $bDelL = 0.0; $bDelN = 0; $lastDip = null; $bAvg = null; $bDl = null;
if ($showDip) {
    foreach (array_reverse($dipAll) as $r) if ((int)$r['TanksKeyed'] === 2) { $lastDip = $r; break; }
    try { $q = get_pdo()->query("SELECT SUM(Litres) FROM " . fuel_pump_src() . " WHERE UPPER(LTRIM(RTRIM(Site))) LIKE 'BELLE%' AND ProductType = 'Diesel' AND TransDate >= DATEADD(day, -14, CAST(GETDATE() AS date)) AND TransDate < CAST(GETDATE() AS date)"); $bs = $q->fetchColumn(); if ($bs !== false && $bs !== null && (float)$bs > 0) $bAvg = (float)$bs / 14; } catch (Throwable $eav) { }
    if ($lastDip) {
        $bTanks = YD_TANK_COUNT; $bGross = (float)$lastDip['TotalL']; $tNet += $bGross; $tCap += YD_TANK_CAPACITY_L * YD_TANK_COUNT;
        $bDl = $bAvg ? $bGross / $bAvg : null; if ($bDl !== null && ($minDays === null || $bDl < $minDays)) $minDays = $bDl;
        if (strtotime($lastDip['D']) < strtotime('-2 days')) $oldN++;
    }
    if (is_array($dipPump)) foreach ($dipIn as $r) {
        if ((int)$r['TanksKeyed'] < 2 || !$r['PD'] || $r['ChangeL'] === null) continue;
        $pu = $pumpBetween($dipPump, $dipAt($r['PD'], $r['PTm'] ?? null), $dipAt($r['D'], $r['Tm'] ?? null)); $ch = (float)$r['ChangeL'];
        $dl = ($ch > 0 && $ch + $pu > 0.05 * max($pu, 1)) ? $ch + $pu : 0.0; $us = $dl > 0 ? $pu : max(0.0, -$ch);
        $use[] = ['Site' => 'BELLEVILLE', 'TankName' => 'Tanks 1 + 2', 'FromTime' => date('Y-m-d H:i:s', $dipAt($r['PD'], $r['PTm'] ?? null)), 'ToTime' => date('Y-m-d H:i:s', $dipAt($r['D'], $r['Tm'] ?? null)), 'Hours' => ($dipAt($r['D'], $r['Tm'] ?? null) - $dipAt($r['PD'], $r['PTm'] ?? null)) / 3600, 'UsedNetL' => $us, 'DeliveredNetL' => $dl, 'PumpL' => $pu, 'FromTempC' => null, 'ToTempC' => null, 'FromGrossL' => null, 'ToGrossL' => null, 'DelGrossL' => null];
        if (!isset($dayUse[$r['D']])) $dayUse[$r['D']] = ['u' => 0.0, 'd' => 0.0, 'p' => 0.0];
        $dayUse[$r['D']]['u'] += $us; $dayUse[$r['D']]['d'] += $dl; $dayUse[$r['D']]['p'] += $pu;
        if ($dl > 0) { $bDelL += $dl; $bDelN++; $bEv[] = ['bd' => $r['PD'], 'bt' => $r['PTm'] ?? null, 'ad' => $r['D'], 'at' => $r['Tm'] ?? null, 'dl' => $dl, 'from' => (float)$r['TotalL'] - $ch, 'to' => (float)$r['TotalL']]; }
    }
    ksort($dayUse);
}
$usedTot = array_sum(array_column($dayUse, 'u')); $pumpTot = array_sum(array_column($dayUse, 'p')); $diffTot = $usedTot - $pumpTot; $delTot = array_sum(array_column(array_map(function ($r) { return ['v' => (float)$r['DeliveredNetL']]; }, $deliv), 'v'));
// Bulk deliveries bought (the yearly Yard Fuel sheet and supplier invoices): checked against the tank monitor, and bought against pumped by month.
$bulk = ['tank' => [], 'inv' => [], 'month' => [], 'price' => []]; $bulkErr = [];
$inRange = function ($r) use ($from, $to) {
    foreach ($r as $k => $v) if (preg_match('/date|month|start|time/i', $k) && $v !== null && $v !== '') { $t = yt_ts($v); return !$t || (date('Y-m-d', $t) >= $from && date('Y-m-d', $t) <= $to); }
    return true;
};
$siteOk = function ($r) use ($siteSel) {
    if ($siteSel === '') return true; foreach ($r as $k => $v) if (strcasecmp($k, 'Site') === 0 && trim((string)$v) !== '') return strcasecmp(trim((string)$v), $siteSel) === 0; return true;
};
foreach (['tank' => 'dbo.vFuelYardDeliveryTankCheck', 'inv' => 'dbo.vFuelYardDeliveryInvoice'] as $bk => $bv) {
    try { foreach (get_pdo()->query("SELECT * FROM $bv")->fetchAll(PDO::FETCH_ASSOC) as $r) if ($inRange($r) && $siteOk($r)) $bulk[$bk][] = $r; usort($bulk[$bk], function ($a, $b) {
        foreach ($a as $k => $v) if (preg_match('/date/i', $k)) return (yt_ts($b[$k]) ?: 0) <=> (yt_ts($a[$k]) ?: 0); return 0; }); }
    catch (Throwable $eb) { $bulkErr[$bk] = safe_err($eb); }
}
try {   // bought (vFuelYardDeliveryMonth) beside pumped (vFuelYardTrans) per month, site and product
    $pm = []; foreach (get_pdo()->query("SELECT CONVERT(char(7), TransDate, 120) AS M, UPPER(LTRIM(RTRIM(Site))) AS S, ProductType AS P, SUM(Litres) AS L FROM " . fuel_pump_src() . " WHERE TransDate >= '" . date('Y-m-01', strtotime($from)) . "' AND TransDate <= '" . $to . "' GROUP BY CONVERT(char(7), TransDate, 120), UPPER(LTRIM(RTRIM(Site))), ProductType")->fetchAll(PDO::FETCH_ASSOC) as $r) $pm[$r['M'] . '|' . $r['S'] . '|' . $r['P']] = (float)$r['L'];
    foreach (get_pdo()->query("SELECT * FROM dbo.vFuelYardDeliveryMonth")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!$inRange($r) || !$siteOk($r)) continue; $mv = null; $lv = null; $st = ''; $pt = ''; $cv = null;
        foreach ($r as $k => $v) { if (preg_match('/^month/i', $k) && $mv === null) $mv = yt_ts($v); elseif (strcasecmp($k, 'Site') === 0) $st = strtoupper(trim((string)$v)); elseif (strcasecmp($k, 'ProductType') === 0) $pt = (string)$v; elseif (strcasecmp($k, 'Litres') === 0) $lv = (float)$v; elseif (strcasecmp($k, 'TotalCost') === 0 || strcasecmp($k, 'Cost') === 0) $cv = (float)$v; }
        if (!$mv) continue; $pk = date('Y-m', $mv) . '|' . $st . '|' . $pt;
        $bulk['month'][] = ['m' => $mv, 's' => $st, 'p' => $pt, 'in' => $lv, 'cost' => $cv, 'out' => $pm[$pk] ?? 0.0];
    }
    usort($bulk['month'], function ($a, $b) { return $b['m'] <=> $a['m'] ?: strcmp($a['s'] . $a['p'], $b['s'] . $b['p']); });
} catch (Throwable $em) { $bulkErr['month'] = safe_err($em); }
if (!isset($bulkErr['inv']) && $bulk['inv']) {   // add the tank monitor's measured delivery (same site, within 3 days) to each sheet/invoice row; tank deliveries with no sheet or invoice are added as their own rows
    try {
        $q = get_pdo()->prepare("SELECT Site, EndTime, DeliveredNetL FROM dbo.vFuelTankDelivery WHERE EndTime >= DATEADD(day, -4, :f) AND EndTime < DATEADD(day, 4, :t)" . ($siteSel !== '' ? ' AND UPPER(LTRIM(RTRIM(Site))) = UPPER(:s)' : ''));
        $q->execute([':f' => $from, ':t' => $toX] + ($siteSel !== '' ? [':s' => $siteSel] : [])); $tk = $q->fetchAll(PDO::FETCH_ASSOC);
        $ci = function ($r, $n) { foreach ($r as $k => $v) if (strcasecmp($k, $n) === 0) return $v; return null; };
        foreach ($bulk['inv'] as $i => $r) {
            $st = strtoupper(trim((string)($ci($r, 'Site') ?: $ci($r, 'InvoiceSite')))); $dts = array_filter([yt_ts($ci($r, 'DeliveryDate')), yt_ts($ci($r, 'InvoiceDate'))]); $best = null; $bd = 99;   // the sheet date can be a few days after the invoice (and the tank), so the nearer of the two dates counts
            if ($dts) foreach ($tk as $j => $t) { if (!empty($t['_u']) || strtoupper(trim((string)$t['Site'])) !== $st) continue; $te = yt_ts($t['EndTime']); if (!$te) continue; $dd = 99; foreach ($dts as $dt) $dd = min($dd, abs(strtotime(date('Y-m-d', $te)) - strtotime(date('Y-m-d', $dt))) / 86400); if ($dd <= 3 && $dd < $bd) { $bd = $dd; $best = $j; } }
            $r['TankDate'] = null; $r['TankEnd'] = null; $r['TankNetL'] = null; $r['TankVsInvoiceL'] = null;
            if ($best !== null) { $tk[$best]['_u'] = 1; $r['TankDate'] = date('Y-m-d', yt_ts($tk[$best]['EndTime'])); $r['TankEnd'] = (int)yt_ts($tk[$best]['EndTime']); $r['TankNetL'] = (float)$tk[$best]['DeliveredNetL']; $ref = $ci($r, 'InvoiceLitres') ?? $ci($r, 'SheetLitres'); if ($ref !== null && $ref !== '') $r['TankVsInvoiceL'] = (float)$tk[$best]['DeliveredNetL'] - (float)$ref; }
            $bulk['inv'][$i] = $r;
        }
        $blank = array_fill_keys(array_keys($bulk['inv'][0]), null);
        foreach ($tk as $t) if (empty($t['_u']) && yt_ts($t['EndTime']) && date('Y-m-d', yt_ts($t['EndTime'])) >= $from && date('Y-m-d', yt_ts($t['EndTime'])) <= $to) {
            $r = $blank; $d = date('Y-m-d', yt_ts($t['EndTime']));
            foreach ($r as $k => $_) { if (strcasecmp($k, 'Site') === 0) $r[$k] = trim((string)$t['Site']); elseif (strcasecmp($k, 'DeliveryDate') === 0) $r[$k] = $d; elseif ($k === 'InvoiceStatus') $r[$k] = 'Tank only'; }
            $r['TankDate'] = $d; $r['TankEnd'] = (int)yt_ts($t['EndTime']); $r['TankNetL'] = (float)$t['DeliveredNetL']; $r['TankVsInvoiceL'] = null; $bulk['inv'][] = $r;
        }
        usort($bulk['inv'], function ($a, $b) use ($ci) { $x = yt_ts($ci($a, 'DeliveryDate') ?: $ci($a, 'InvoiceDate') ?: $a['TankDate']) ?: 0; $y = yt_ts($ci($b, 'DeliveryDate') ?: $ci($b, 'InvoiceDate') ?: $b['TankDate']) ?: 0; return $y <=> $x; });
    } catch (Throwable $et) { $bulkErr['invtank'] = safe_err($et); }
}
// The deliveries ProFuel (the pump system) recorded, with the time they were entered: used to pick the dip window for a Belleville invoice, and as a third source on the Deliveries tab.
$pf = []; $pfErr = ''; $pfByInv = [];
try {
    $q = get_pdo()->prepare("SELECT Site, ProductType, CONVERT(varchar(10), DeliveryDate, 120) AS DeliveryDate, CONVERT(varchar(19), DeliveredAt, 120) AS DeliveredAt, CONVERT(varchar(19), LastEntryAt, 120) AS LastEntryAt, TankEntries, Tanks, Litres, Supplier, InvoiceNo, CONVERT(varchar(10), InvoiceDate, 120) AS InvoiceDate, InvoiceLitres, LitresDiff, InvoiceStatus
        FROM dbo.vFuelYardReceivedDelivery WHERE ProductType = 'Diesel' AND DeliveryDate >= DATEADD(day, -4, :f) AND DeliveryDate < DATEADD(day, 4, :t)" . ($siteSel !== '' ? ' AND UPPER(LTRIM(RTRIM(Site))) = UPPER(:s)' : '') . " ORDER BY DeliveredAt DESC");
    $q->execute([':f' => $from, ':t' => $toX] + ($siteSel !== '' ? [':s' => $siteSel] : [])); $pf = $q->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pf as $k => $r) { $in = strtoupper(trim((string)$r['InvoiceNo'])); if ($in !== '' && !isset($pfByInv[$in])) $pfByInv[$in] = $k; }
} catch (Throwable $epf) { $pfErr = safe_err($epf); $pf = []; }
if ($dipAll && !isset($bulkErr['inv']) && $bulk['inv']) {   // Belleville has no tank monitor: estimate each delivery from the dips either side of it (combined rise + litres pumped in between)
    try {
        $dd0 = []; foreach ($dipAll as $r) if ((int)$r['TanksKeyed'] === 2 && $r['TotalL'] !== null) $dd0[] = ['D' => $r['D'], 'T' => (float)$r['TotalL'], 'At' => $dipAt($r['D'], $r['Tm'] ?? null)];
        $bp = $loadPumps($dd0 ? $dd0[0]['D'] : '2100-01-01'); if ($bp === null) throw new Exception('the pump transactions could not be read');
        $cj = function ($r, $n) { foreach ($r as $k => $v) if (strcasecmp($k, $n) === 0) return $v; return null; };
        // The invoice has a date but no time, so a dip taken later that day may already include the delivery. The window therefore starts at the last dip BEFORE the invoice date and ends at the first dip after the NEXT day; delivered = (after - before) + litres pumped out in between.
        // Invoices that fall in the same window are measured together against the one rise.
        $grp = [];
        foreach ($bulk['inv'] as $i => $r) {
            if ($r['TankNetL'] !== null || stripos(trim((string)($cj($r, 'Site') ?: $cj($r, 'InvoiceSite'))), 'BELLE') !== 0) continue;
            $bef = null; $aft = null; $basis = 'date'; $pk = $pfByInv[strtoupper(trim((string)$cj($r, 'InvoiceNo')))] ?? null;
            if ($pk !== null && strtoupper(trim((string)$pf[$pk]['Site'])) === 'BELLEVILLE' && !empty($pf[$pk]['DeliveredAt'])) {   // ProFuel knows when it was delivered: last dip before that time, first dip after the last tank entry
                $t0 = strtotime($pf[$pk]['DeliveredAt']); $t1 = !empty($pf[$pk]['LastEntryAt']) ? strtotime($pf[$pk]['LastEntryAt']) : $t0; $basis = 'ProFuel';
                foreach ($dd0 as $x) { if ($x['At'] < $t0) $bef = $x; elseif ($x['At'] > $t1) { $aft = $x; break; } }
            } else {
                $t = yt_ts($cj($r, 'DeliveryDate') ?: $cj($r, 'InvoiceDate')); if (!$t) continue; $dd = date('Y-m-d', $t); $nx = date('Y-m-d', strtotime($dd . ' +1 day'));
                foreach ($dd0 as $x) { if ($x['D'] < $dd) $bef = $x; elseif ($x['D'] > $nx) { $aft = $x; break; } }
            }
            if (!$bef || !$aft || (strtotime($aft['D']) - strtotime($bef['D'])) / 86400 > 7) continue;
            $gk = $bef['D'] . ' ' . $bef['At'] . '|' . $aft['D'] . ' ' . $aft['At']; $grp[$gk]['w'] = [$bef, $aft]; $grp[$gk]['i'][] = $i; $grp[$gk]['b'][$i] = $basis;
        }
        foreach ($grp as $g) {
            list($bef, $aft) = $g['w']; $est = $aft['T'] - $bef['T'] + $pumpBetween($bp, $bef['At'], $aft['At']);
            $win = date('M j', strtotime($bef['D'])) . ' to ' . date('M j', strtotime($aft['D'])); $tot = 0.0; $any = false; $nos = [];
            foreach ($g['i'] as $i) { $ref = $cj($bulk['inv'][$i], 'InvoiceLitres') ?? $cj($bulk['inv'][$i], 'SheetLitres'); if ($ref !== null && $ref !== '') { $tot += (float)$ref; $any = true; } $nos[] = trim((string)$cj($bulk['inv'][$i], 'InvoiceNo')); }
            foreach ($g['i'] as $i) {
                $r = $bulk['inv'][$i]; $r['TankNetL'] = $est; $r['TankEst'] = $win; $r['TankBasis'] = $g['b'][$i]; $r['TankVsInvoiceL'] = $any ? $est - $tot : null;
                if (count($g['i']) > 1) { $r['TankShared'] = implode(', ', array_filter($nos)); $r['TankSharedL'] = $tot; $r['TankSharedN'] = count($g['i']); }
                $bulk['inv'][$i] = $r;
            }
        }
    } catch (Throwable $edp) { $bulkErr['dipest'] = safe_err($edp); }
}
try {   // each diesel invoice beside the yard price on dbo.FuelPrice (Fuel Pricing) in effect on the invoice date
    $q = get_pdo()->prepare("SELECT i.*, fp.Price AS YardPrice, fp.StartDate AS YardPriceFrom, i.UnitPrice - fp.Price AS DiffPreTaxPrice, i.PerLitreBeforeHST - fp.Price AS DiffBeforeHSTPrice
        FROM dbo.vFuelYardInvoice i OUTER APPLY (SELECT TOP (1) p.Price, p.StartDate FROM dbo.FuelPrice p WHERE p.StartDate <= i.InvoiceDate AND p.Location LIKE CASE WHEN UPPER(i.Site) LIKE 'BELLE%' THEN 'Belleville Yard' ELSE 'Bran%ford Yard' END ORDER BY p.StartDate DESC) fp
        WHERE i.ProductType = 'Diesel' AND i.InvoiceDate >= :f AND i.InvoiceDate < :t" . ($siteSel !== '' ? ' AND UPPER(LTRIM(RTRIM(i.Site))) = UPPER(:s)' : '') . " ORDER BY i.InvoiceDate DESC");
    $q->execute([':f' => $from, ':t' => $toX] + ($siteSel !== '' ? [':s' => $siteSel] : [])); $bulk['price'] = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) { $bulkErr['price'] = safe_err($ex); }
$ytTable = function ($rows) {   // shows every column of a view: dates as dates, numbers with commas, status words coloured
    if (!$rows) return '<div class="al-note" style="margin:0">Nothing in this range.</div>';
    $cols = array_values(array_diff(array_keys($rows[0]), ['InvoiceStatusRaw', 'FixKind', 'FixedBy', 'FixedAt'])); $o = '<div class="al-tw"><table><thead><tr>';
    foreach ($cols as $k) $o .= '<th' . (is_numeric($rows[0][$k]) ? ' class="n"' : '') . '>' . h(trim(preg_replace(['/^Fuel Yard /', '/^Invoice Status$/'], ['', 'Status'], preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $k)))) . '</th>';
    $o .= '</tr></thead><tbody>';
    foreach ($rows as $r) { $o .= '<tr>'; foreach ($cols as $k) { $v = $r[$k];
        if ($v === null || $v === '') { $o .= '<td></td>'; continue; }
        if (preg_match('/(date|month)/i', $k) && ($t = yt_ts($v))) $o .= '<td>' . h(preg_match('/month/i', $k) ? date('M Y', $t) : date('M j, Y', $t)) . '</td>';
        elseif (is_numeric($v) && !preg_match('/(^|[a-z])(InvoiceNo|BOL|ID)$/', $k)) {
            $money = !preg_match('/pct|litres/i', $k) && preg_match('/cost|price|total|due|FET|PRT|HST|tax/i', $k); $f = (float)$v;
            $o .= '<td class="n">' . h($money ? ($f < 0 ? '-' : '') . '$' . number_format(abs($f), preg_match('/perlitre|unitprice|price/i', $k) ? 4 : 2) : number_format($f, preg_match('/pct/i', $k) ? 2 : 0)) . '</td>'; }
        elseif ($k === 'InvoiceStatus' && isset($r['FuelYardDeliveryID'], $r['FuelYardInvoiceID']) && in_array(trim((string)($r['InvoiceStatusRaw'] ?? $v)), ['Site differs', 'Supplier differs'], true)) {   // the view turns a fixed difference into Match and keeps the original in InvoiceStatusRaw
            $raw = trim((string)($r['InvoiceStatusRaw'] ?? $v)); $dat = 'data-d="' . (int)$r['FuelYardDeliveryID'] . '" data-i="' . (int)$r['FuelYardInvoiceID'] . '" data-s="' . h($raw) . '"';
            if (!empty($r['FixKind'])) { $sh = trim((string)$r['FixKind']) === 'Sheet'; $o .= '<td><span class="ok" title="' . h($raw) . ($sh ? ': the sheet is right, the invoice was to the wrong place' : ': the sheet was wrong, the invoice is right') . '">&#10003; ' . ($sh ? 'Sheet used' : 'Invoice used') . ' &mdash; ' . h(trim((string)$r['FixedBy'])) . '</span> <button type="button" class="cf-btn" data-fix="undo" ' . $dat . '>Undo</button></td>'; }
            else $o .= '<td><span class="bad">' . h($raw) . '</span> <button type="button" class="cf-btn" data-fix="use" ' . $dat . ' title="The invoice is right; the sheet is wrong">Use invoice</button> <button type="button" class="cf-btn" data-fix="sheet" ' . $dat . ' title="The sheet is right; the invoice was to the wrong place">Sheet is right</button></td>';
        }
        elseif (preg_match('/status/i', $k)) $o .= '<td class="' . (in_array(trim((string)$v), ['Match', 'OK'], true) ? 'ok' : 'bad') . '">' . h((string)$v) . '</td>';
        else $o .= '<td>' . h((string)$v) . '</td>'; } $o .= '</tr>'; }
    return $o . '</tbody></table></div>';
};
$breadcrumb = '<a href="' . BASE_URL . '/fuel/">Fuel Reporting</a> / Yard Tanks' . (user_can_access_page('fuel-yard-check') ? ' &nbsp;&middot;&nbsp; <a href="' . BASE_URL . '/fuel/yard-check/">Yard Fuel Check &rarr;</a>' : '');
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
fuel_shell_start('fuel-yard-tanks');
$mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
$qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
$pOpt = ''; foreach ($presets as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$clr = "this.form.mo.value=''; this.form.qt.value=''";
if ($dipAll && !isset($sites['Belleville'])) { $sites['Belleville'] = 'Belleville'; ksort($sites); }
$ctl = '<form method="get" id="ytForm" class="dbx-ctl"><select name="r" class="month-select" onchange="' . $clr . '">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '">'
     . '<select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select>'
     . ui_select('site', ['' => 'All sites'] + $sites, $siteSel) . '</form>';
fuel_shell_head('Yard Tanks', $ctl);
echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#ytForm select, #ytForm input"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); });</script>';
$sb = [['Tanks', count($tanks) + $bTanks, false], ['Litres in tanks', $tNet > 0 ? number_format($tNet) : '-', false], ['Capacity (L)', $tCap > 0 ? number_format($tCap) : '-', false],
       ['Full', $tCap > 0 ? number_format((array_sum(array_map(function ($c) { return (float)$c['r']['GrossL']; }, $cards)) + $bGross) / $tCap * 100, 0) . '%' : '-', false],
       ['Days left (low)', $minDays === null ? '-' : number_format($minDays, 1), $minDays !== null && $minDays < 5],
       ['Used (L net)', $usedTot > 0 ? number_format($usedTot) : '-', false], ['Pumped (L)', $pumpOk && $pumpTot > 0 ? number_format($pumpTot) : '-', false], ['Tank - pumps (L)', $pumpOk && $pumpTot > 0 ? number_format($diffTot) . ' (' . number_format($diffTot / $pumpTot * 100, 1) . '%)' : '-', $pumpOk && $pumpTot > 0 && abs($diffTot / $pumpTot) > 0.05], ['Delivered (L net)', $delTot + $bDelL > 0 ? number_format($delTot + $bDelL) : '-', false],
       ['Deliveries', count($deliv) + $bDelN, false], ['Old readings', $oldN, $oldN > 0], ['Water in tank', $waterN, $waterN > 0]];
echo '<div class="stat-bar" id="ytStats" style="--n:' . count($sb) . '">';
foreach ($sb as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . ($x[2] ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></div>';
echo '</div>';
?>
<style>
  .al-body{padding:10px 16px 14px;} .al-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin-bottom:8px;}
  .yt-h{font-size:13px; font-weight:700; color:var(--navy,#0e1a2e); margin:14px 0 6px; cursor:pointer; user-select:none;}
  .yt-h::before{content:''; display:inline-block; width:0; height:0; margin-right:7px; vertical-align:middle; border-left:5px solid transparent; border-right:5px solid transparent; border-top:6px solid var(--navy,#0e1a2e); transition:transform .15s;}
  .yt-h.shut::before{transform:rotate(-90deg);} .yt-sec.shut{display:none;}
  .yt-cards{display:flex; flex-wrap:wrap; gap:12px;} .yt-card{background:#fff; border:1px solid var(--line,#e4e0d6); border-radius:8px; padding:12px 14px; width:300px; box-sizing:border-box;}
  .yt-card .nm{font-weight:700; color:var(--navy,#0e1a2e);} .yt-card .sub{font-size:11.5px; color:var(--muted,#5b6472);}
  .yt-gauge{height:16px; background:#ece8dc; border-radius:8px; overflow:hidden; margin:8px 0 4px;} .yt-gauge i{display:block; height:100%; background:#2e6db4;} .yt-gauge i.low{background:#b23a2e;}
  .yt-card .big{font-family:'Iowan Old Style',Georgia,serif; font-size:22px; font-weight:700; color:var(--navy,#0e1a2e);}
  .yt-card dl{display:grid; grid-template-columns:auto 1fr; gap:2px 10px; font-size:12px; margin:6px 0 0;} .yt-card dt{color:var(--muted,#5b6472);} .yt-card dd{margin:0; text-align:right;}
  .cf-btn{font:inherit; font-size:11.5px; padding:2px 8px; border:1px solid #2e6db4; border-radius:5px; background:#fff; color:#2e6db4; cursor:pointer;} .cf-btn:hover{background:#eef4fc;}
  .al-tw th.srt{cursor:pointer; user-select:none;} .al-tw th.srt:hover{color:var(--navy,#0e1a2e);} .al-tw th.asc::after{content:' \25B2'; font-size:9px;} .al-tw th.desc::after{content:' \25BC'; font-size:9px;}
  .yt-cmp td,.yt-cmp th{padding:4px 7px;} .yt-cmp .sm{font-size:10.5px; color:var(--muted,#5b6472); font-weight:400;} .yt-cmp .sm.bad{color:#b23a2e;} .yt-cmp td{vertical-align:top;}
  .bad{color:#b23a2e; font-weight:700;} .ok{color:#2c6e46;}
  .al-tw{overflow:auto; border:1px solid var(--line,#e4e0d6); background:#fff; max-height:360px;} .al-tw table{border-collapse:collapse; width:100%; font-size:12.5px;} .al-tw td, .al-tw th{padding:4px 8px; text-align:left; border-bottom:1px solid #ece8dc; white-space:nowrap;} .al-tw th{position:sticky; top:0; background:#f7f5ee; font-size:10.5px; text-transform:uppercase; letter-spacing:.04em; color:var(--muted,#5b6472);} .al-tw .n{text-align:right;}
  .yt-chart{background:#fff; border:1px solid var(--line,#e4e0d6); padding:8px 10px; overflow-x:auto;} .yt-chart svg{display:block; width:100%; height:220px;}
  .yt-top{display:flex; flex-wrap:wrap; gap:14px; align-items:flex-start;} .yt-topbox{min-width:0;} .yt-topbox0{flex:0 1 auto;} .yt-topbox1{flex:1 1 460px;}
  .yt-top .yt-h.plain{cursor:default;} .yt-top .yt-h.plain::before{display:none;} .yt-top .yt-h{margin-top:4px;}
  .yt-top{align-items:stretch;} .yt-topbox{display:flex; flex-direction:column;} .yt-topbox > .yt-sec{flex:1 1 auto; display:flex; flex-direction:column; min-height:0;}
  .yt-top .yt-card{width:290px;} .yt-top .yt-chart{box-sizing:border-box; flex:1 1 auto; position:relative; min-height:200px; overflow:hidden; padding:0;} .yt-top .yt-chart svg{position:absolute; left:10px; top:8px; width:calc(100% - 20px); height:calc(100% - 38px);} .yt-top .yt-chart > div{position:absolute; left:10px; bottom:6px;}
  .yt-tabs{display:flex; flex-wrap:wrap; gap:4px; margin:14px 0 8px; border-bottom:2px solid var(--line,#e4e0d6);}
  .yt-tab{font:inherit; font-size:12.5px; font-weight:700; padding:6px 14px; border:1px solid var(--line,#e4e0d6); border-bottom:0; border-radius:6px 6px 0 0; background:#efece2; color:var(--muted,#5b6472); cursor:pointer; margin-bottom:-2px;}
  .yt-tab.on{background:#fff; color:var(--navy,#0e1a2e); border-bottom:2px solid #fff;} .yt-tab:hover{color:var(--navy,#0e1a2e);}
  #ytStats{margin:0 !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #ytStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important;} #ytStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #ytStats .stat .v{font-size:17px !important;}   /* every tile on one line; wraps to two rows only on a narrow window */
  @media (max-width:1500px){ #ytStats{grid-template-columns:repeat(auto-fit,minmax(150px,1fr)) !important;} #ytStats .stat .v{font-size:20px !important;} }
  #ytStats .stat .v{white-space:nowrap;}
  .yt-flow{display:flex; flex-direction:column; gap:8px; flex:1 1 auto; min-height:0; overflow:auto; padding:0 !important;}   /* each part below is its own white tile */
  .yt-flow .yt-h{display:flex; align-items:center; gap:8px; cursor:default; margin:4px 0 6px;} .yt-flow .yt-h::before{display:none !important;}
  .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;} .fs-xb:hover{background:#eef4fc;}
  .yt-flow.yt-focus > :not(.yt-xl){display:none !important;} .yt-flow.yt-focus > .yt-xl{flex:1 1 auto; min-height:0; display:flex; flex-direction:column;}
  .yt-flow.yt-focus > .yt-top.yt-xl > .yt-xl{flex:1 1 auto; min-height:0;} .yt-flow.yt-focus > .yt-top.yt-xl > :not(.yt-xl){display:none !important;}
  .yt-flow.yt-focus .yt-xl > .yt-sec{flex:1 1 auto !important; min-height:0 !important; overflow:auto;} .yt-flow.yt-focus .yt-xl .yt-cards{align-content:flex-start;}
  .yt-flow > *{flex-shrink:0;} .yt-flow > .yt-tabcard{flex-shrink:0;} .yt-flow .yt-topbox > .yt-sec{min-height:auto !important; flex:0 0 auto !important;} .yt-flow .yt-topbox1 > .yt-sec{flex:1 1 auto !important; min-height:240px !important;} .yt-flow .yt-cards{flex-wrap:wrap;}
  .yt-flow{gap:6px;} .yt-flow > .yt-top{gap:6px;} .yt-flow > .yt-top > .yt-topbox, .yt-flow > .yt-tabcard{padding:6px 12px 8px !important;}
  .yt-flow .yt-h{margin:0 0 4px !important; min-height:20px;} .yt-flow .yt-top .yt-h{margin-top:0 !important;} .yt-flow .yt-tabs{margin:0 0 4px !important;} .yt-tab{padding:4px 12px;}
  .yt-flow .yt-cards{gap:8px;} .yt-flow .yt-card{padding:8px 12px;} .yt-top .yt-card{width:280px;} .yt-flow .yt-card dl{margin-top:4px;}
  .yt-flow > .al-note{margin:0;} .yt-flow > .yt-top{gap:8px;} .yt-flow > .yt-top > .yt-topbox, .yt-flow > .yt-tabcard{background:var(--panel,#fff); border:1px solid var(--line,#e1e6ef); border-radius:10px; padding:10px 16px 14px; box-sizing:border-box;}
  .yt-flow > .yt-tabcard{flex:1 0 320px; display:flex; flex-direction:column; min-height:320px;} .yt-tabcard .yt-tabs{margin-top:0; flex:none;} .yt-tabcard .yt-panes{flex:1 1 0; min-height:0; overflow:auto; border:1px solid var(--line,#e1e6ef); background:#fff;}   /* the table scrolls inside its tile, headings stuck on top */
  .yt-flow .al-tw{max-height:none !important; overflow:visible !important; border:0;} .yt-flow .al-tw th{top:0;}
  .al-body .al-tw thead th{font-size:10.5px !important; font-weight:700 !important; text-transform:uppercase !important; letter-spacing:.04em !important; line-height:normal !important; font-family:inherit !important;}   /* same heading size as the Yard Check tables, whatever else the page picks up */
  .yt-flow.yt-pre{visibility:hidden;}   /* the tables are tucked into tabs by a script at the end of the page: stay hidden until that has run, so nothing is shown at full size and then shrinks */
  .fx-card.al-body .al-tw{max-height:none !important; overflow:visible !important;} .fx-card.al-body .al-tw th{top:-1px;}   /* one scrollbar: the white box scrolls, headings stick to it */
</style>
<div class="al-body yt-flow yt-pre">
<?php if (!$pumpOk): ?><div class="al-note">The pump side could not be read (<?= h($pumpErr) ?>), so only the tank is shown.</div><?php endif; ?>
<?php if ($err !== ''): ?><div class="al-note">Could not load the tank data: <?= h($err) ?></div><?php endif; ?>
<div class="yt-h">Tanks</div>
<div class="yt-cards">
<?php foreach ($cards as $c): $r = $c['r']; $pct = (float)$r['PctFull']; if ($pct <= 1.5) $pct *= 100; $pct = max(0, min(100, $pct)); ?>
  <div class="yt-card">
    <div class="nm"><?= h(trim($r['Site'])) ?> &middot; <?= h(trim($r['TankName'])) ?></div><div class="sub"><?= h(trim((string)$r['Product'])) ?></div>
    <div class="yt-gauge"><i class="<?= $pct < 20 ? 'low' : '' ?>" style="width:<?= round($pct, 1) ?>%"></i></div>
    <div class="big"><?= h($n0($r['NetL'])) ?> L <span class="sub">net &middot; <?= h(number_format($pct, 0)) ?>% full</span></div>
    <dl>
      <dt>Reading</dt><dd class="<?= $c['old'] ? 'bad' : '' ?>"><?= $c['rt'] ? h(date('M j, Y g:i A', $c['rt'])) : '-' ?><?= $c['old'] ? ' (old reading)' : '' ?></dd>
      <dt>Gross / capacity</dt><dd><?= h($n0($r['GrossL'])) ?> / <?= h($n0($r['CapacityL'])) ?> L</dd>
      <dt>Room left</dt><dd><?= h($n0($r['UllageL'])) ?> L</dd>
      <dt>Level / temp</dt><dd><?= h(number_format((float)$r['LevelCm'], 1)) ?> cm / <?= h(number_format((float)$r['TempC'], 1)) ?> &deg;C</dd>
      <dt>Average use, 14 days</dt><dd><?= $c['avg'] !== null ? h(number_format($c['avg'])) . ' L/day' : '-' ?></dd>
      <dt>Days left</dt><dd class="<?= $c['dl'] !== null && $c['dl'] < 5 ? 'bad' : '' ?>"><?= $c['dl'] !== null ? h(number_format($c['dl'], 1)) : '-' ?></dd>
      <?php if ($c['water'] > 0): ?><dt>Water</dt><dd class="bad"><?= h(number_format($c['water'], 1)) ?> L<?= (float)$r['WaterCm'] > 0 ? ' / ' . h(number_format((float)$r['WaterCm'], 1)) . ' cm' : '' ?></dd><?php endif; ?>
    </dl>
  </div>
<?php endforeach;
if ($showDip && $lastDip): $ld = $lastDip; $ch = $ld['ChangeL']; ?>
  <div class="yt-card">
    <div class="nm">BELLEVILLE &middot; Tanks 1 + 2</div><div class="sub">Diesel</div>
    <?php $dcap = YD_TANK_CAPACITY_L * YD_TANK_COUNT; $dpct = max(0, min(100, (float)$ld['TotalL'] / $dcap * 100));
    $dOld = strtotime($ld['D']) < strtotime('-2 days'); ?>
    <div class="yt-gauge"><i class="<?= $dpct < 20 ? 'low' : '' ?>" style="width:<?= round($dpct, 1) ?>%"></i></div>
    <div class="big"><?= h($n0($ld['TotalL'])) ?> L <span class="sub">combined &middot; <?= h(number_format($dpct, 0)) ?>% full</span></div>
    <dl>
      <dt>Dip</dt><dd class="<?= $dOld ? 'bad' : '' ?>"><?= h(date('M j, Y', strtotime($ld['D']))) ?><?= !empty($ld['Tm']) ? ' ' . h(date('g:i A', strtotime('2000-01-01 ' . $ld['Tm']))) : '' ?><?= $dOld ? ' (old dip)' : '' ?></dd>
      <dt>Combined / capacity</dt><dd><?= h($n0($ld['TotalL'])) ?> / <?= h(number_format($dcap)) ?> L</dd>
      <dt>Room left</dt><dd><?= h(number_format(max(0, $dcap - (float)$ld['TotalL']))) ?> L</dd>
      <dt>Tank 1 / Tank 2</dt><dd><?= h($n0($ld['Tank1L'])) ?> / <?= h($n0($ld['Tank2L'])) ?> L</dd>
      <dt>Average use, 14 days</dt><dd><?= $bAvg !== null ? h(number_format($bAvg)) . ' L/day' : '-' ?></dd>
      <dt>Days left</dt><dd class="<?= $bDl !== null && $bDl < 5 ? 'bad' : '' ?>"><?= $bDl !== null ? h(number_format($bDl, 1)) : '-' ?></dd>
    </dl>
  </div>
<?php endif; if (!$cards && !$showDip && $err === ''): ?><div class="al-note">No tank readings yet.</div><?php endif; ?>
</div>
<div class="yt-h">Tank use against pumps, per day (L)<?= $dayUse ? '' : ' &mdash; usage starts after the second daily reading' ?></div>
<div class="yt-chart" id="ytChart"><?php
if ($dayUse) {
    $W = max(600, count($dayUse) * 26 + 60); $H = 220; $pl = 50; $pb = 28; $pt = 12; $mx = 1; foreach ($dayUse as $v) $mx = max($mx, $v['u'], $v['p']);
    $step = pow(10, floor(log10($mx))); foreach ([1, 2, 2.5, 5, 10] as $m) if ($m * $step >= $mx) { $mx = $m * $step; break; }
    $bw = ($W - $pl - 10) / count($dayUse); $i = 0;
    echo '<svg viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="none" role="img" aria-label="Litres used per day">';
    foreach ([0, .5, 1] as $g) { $y = $pt + ($H - $pt - $pb) * (1 - $g); echo '<line x1="' . $pl . '" x2="' . ($W - 6) . '" y1="' . $y . '" y2="' . $y . '" stroke="#e4e0d6"/><text x="' . ($pl - 6) . '" y="' . ($y + 4) . '" text-anchor="end" font-size="10" fill="#5b6472">' . number_format($mx * $g) . '</text>'; }
    foreach ($dayUse as $d => $v) {
        $x = $pl + $i * $bw; $h = ($H - $pt - $pb) * ($v['u'] / $mx); $y = $H - $pb - $h;
        $hp = ($H - $pt - $pb) * ($v['p'] / $mx); $half = max(2, round(($bw - 4) / 2, 1));
        echo '<g><title>' . h(date('M j', strtotime($d)) . ': tank ' . number_format($v['u']) . ' L, pumps ' . number_format($v['p']) . ' L' . ($v['d'] > 0 ? ', ' . number_format($v['d']) . ' L delivered' : '')) . '</title><rect x="' . round($x + 2, 1) . '" y="' . round($y, 1) . '" width="' . $half . '" height="' . round($h, 1) . '" fill="#2e6db4" rx="2"/><rect x="' . round($x + 2 + $half, 1) . '" y="' . round($H - $pb - $hp, 1) . '" width="' . $half . '" height="' . round($hp, 1) . '" fill="#d98a1f" rx="2"/>';
        if ($v['d'] > 0) echo '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($pt + 8) . '" text-anchor="middle" font-size="11" fill="#2c6e46">&#9660;</text>';
        if (count($dayUse) <= 40 || $i % ceil(count($dayUse) / 30) === 0) echo '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($H - 10) . '" text-anchor="middle" font-size="9.5" fill="#5b6472">' . date('M j', strtotime($d)) . '</text>';
        echo '</g>'; $i++;
    }
    echo '</svg><div class="sub" style="font-size:11px;color:#5b6472"><span style="color:#2e6db4">&#9632;</span> Tank use &nbsp; <span style="color:#d98a1f">&#9632;</span> Yard pumps &nbsp; <span style="color:#2c6e46">&#9660;</span> a delivery arrived between the two readings.</div>';
}
?></div>
<div class="yt-h">Reconcile: each reading to the next &mdash; tank use against pumps</div>
<div class="al-tw"><table><thead><tr><th>Tank</th><th>From</th><th>To</th><th class="n">Hours</th><th class="n">Temp &deg;C<br>from &rarr; to</th><th class="n">Tank used<br>net (L)</th><th class="n">Tank used<br>gross (L)</th><th class="n">Pumped (L)</th><th class="n">Net &minus; pumps (L)</th><th class="n">Net diff %</th><th class="n">Gross &minus; pumps (L)</th><th class="n">Gross diff %</th><th class="n">Running net &minus; pumps (L)</th><th class="n">Running %</th><th>Delivery</th></tr></thead><tbody>
<?php
$rows = []; $cumD = []; $cumP = [];
foreach ($use as $r) {   // oldest first, so the running totals build up; shown newest first
    $k = trim($r['Site']) . '|' . trim($r['TankName']); $u = (float)$r['UsedNetL']; $pu = $r['PumpL'] === null ? null : (float)$r['PumpL'];
    if ($pu !== null) { $cumD[$k] = ($cumD[$k] ?? 0) + $u - $pu; $cumP[$k] = ($cumP[$k] ?? 0) + $pu; }
    $gu = ($r['FromGrossL'] !== null && $r['ToGrossL'] !== null) ? (float)$r['FromGrossL'] + (float)$r['DelGrossL'] - (float)$r['ToGrossL'] : null;
    $rows[] = ['r' => $r, 'u' => $u, 'pu' => $pu, 'gu' => $gu, 'cd' => $pu !== null ? $cumD[$k] : null, 'cp' => $pu !== null ? $cumP[$k] : null];
}
usort($rows, function ($p, $q) { return (yt_ts($q['r']['ToTime']) ?: 0) <=> (yt_ts($p['r']['ToTime']) ?: 0); });   // newest first, both sites together
foreach ($rows as $x): $r = $x['r']; $a = yt_ts($r['FromTime']); $b = yt_ts($r['ToTime']); $u = $x['u']; $pu = $x['pu']; $gu = $x['gu'];
    $df = $pu === null ? null : $u - $pu; $dp = $pu > 0 ? $df / $pu * 100 : null; $gd = ($pu === null || $gu === null) ? null : $gu - $pu; $gp = $pu > 0 && $gd !== null ? $gd / $pu * 100 : null;
    $cp = $x['cp'] > 0 ? $x['cd'] / $x['cp'] * 100 : null; $dd = (float)$r['DeliveredNetL'] > 0; $bigD = $dp !== null && abs($dp) > 5; $bigG = $gp !== null && abs($gp) > 5; ?>
<tr><td><?= h(ucwords(strtolower(trim($r['Site']))) . ' · ' . trim($r['TankName'])) ?></td><td data-v="<?= (int)$a ?>"><?= $a ? h(date('M j g:i A', $a)) : '' ?></td><td data-v="<?= (int)$b ?>"><?= $b ? h(date('M j g:i A', $b)) : '' ?></td><td class="n"><?= h(number_format((float)$r['Hours'], 1)) ?></td><td class="n"><?= $r['FromTempC'] === null ? '-' : h(number_format((float)$r['FromTempC'], 1)) ?> &rarr; <?= $r['ToTempC'] === null ? '-' : h(number_format((float)$r['ToTempC'], 1)) ?></td><td class="n"><?= h($n0($u)) ?></td><td class="n"><?= $gu === null ? '-' : h($n0($gu)) ?></td><td class="n"><?= $pu === null ? '-' : h($n0($pu)) ?></td><td class="n <?= $bigD ? 'bad' : '' ?>"><?= $df === null ? '-' : h(number_format($df)) ?></td><td class="n <?= $bigD ? 'bad' : '' ?>"><?= $dp === null ? '-' : h(number_format($dp, 1)) . '%' ?></td><td class="n <?= $bigG ? 'bad' : '' ?>"><?= $gd === null ? '-' : h(number_format($gd)) ?></td><td class="n <?= $bigG ? 'bad' : '' ?>"><?= $gp === null ? '-' : h(number_format($gp, 1)) . '%' ?></td><td class="n"><?= $x['cd'] === null ? '-' : h(number_format($x['cd'])) ?></td><td class="n"><?= $cp === null ? '-' : h(number_format($cp, 1)) . '%' ?></td><td><?= $dd ? '&#9660; ' . h($n0($r['DeliveredNetL'])) . ' L in' : '' ?></td></tr>
<?php endforeach; if (!$use): ?><tr><td colspan="15" style="color:#5b6472">Nothing to compare yet: use starts after the second daily reading.</td></tr><?php endif; ?>
</tbody></table></div>
<div class="yt-h">Deliveries against supplier invoices and the tank</div>
<?php if (isset($bulkErr['inv'])): ?><div class="al-note">Could not read the invoice check: <?= h($bulkErr['inv']) ?></div><?php else: ?>
<?php
$gv = function ($r, $n) { foreach ($r as $k => $v) if (strcasecmp($k, $n) === 0) return $v; return null; };
$L = function ($v) { return $v === null || $v === '' ? '' : number_format((float)$v); };
$D = function ($v) { return $v === null || $v === '' ? '' : ($v < 0 ? '-' : '') . '$' . number_format(abs((float)$v), 2); };
?>
<div class="al-tw"><table class="yt-cmp"><thead><tr><th>Date</th><th>Site</th><th>Supplier</th><th>Invoice #</th><th class="n">Sheet L</th><th class="n">Invoice L</th><th class="n">Tank L</th><th>Tank time</th><th class="n">Tank &minus; Invoice</th><th class="n">Invoice $</th><th class="n">$ / L</th><th class="n">$ diff</th><th>Status</th></tr></thead><tbody>
<?php foreach ($bulk['inv'] as $r):
    $dt = yt_ts($gv($r, 'DeliveryDate') ?: $gv($r, 'InvoiceDate') ?: $gv($r, 'TankDate')); $idt = yt_ts($gv($r, 'InvoiceDate'));
    $site = trim((string)$gv($r, 'Site')); $isite = trim((string)$gv($r, 'InvoiceSite')); $sup = trim((string)$gv($r, 'Supplier')); $isup = trim((string)$gv($r, 'InvoiceSupplier'));
    $raw = trim((string)($gv($r, 'InvoiceStatusRaw') ?? $gv($r, 'InvoiceStatus'))); $stt = trim((string)$gv($r, 'InvoiceStatus')); $did = (int)$gv($r, 'FuelYardDeliveryID'); $iid = (int)$gv($r, 'FuelYardInvoiceID');
    $diffs = in_array($raw, ['Site differs', 'Supplier differs'], true) && $did > 0 && $iid > 0; $fk = trim((string)$gv($r, 'FixKind'));
    $tv = $gv($r, 'TankVsInvoiceL'); $cd = $gv($r, 'CostDiff'); $il = $gv($r, 'InvoiceLitres'); $it = $gv($r, 'InvoiceTotal'); $ip = $gv($r, 'InvoicePrice'); ?>
<tr>
<td data-v="<?= (int)$dt ?>"><?= $dt ? h(date('M j, Y', $dt)) : '' ?><?php if ($idt && $dt && date('Y-m-d', $idt) !== date('Y-m-d', $dt)): ?><div class="sm">invoiced <?= h(date('M j', $idt)) ?></div><?php endif; ?></td>
<td><?= h($site !== '' ? $site : $isite) ?><?php if ($site !== '' && $isite !== '' && strcasecmp($site, $isite) !== 0): ?><div class="sm bad">invoice: <?= h($isite) ?></div><?php endif; ?></td>
<td><?= h($sup !== '' ? $sup : $isup) ?><?php if ($sup !== '' && $isup !== '' && strcasecmp($sup, $isup) !== 0): ?><div class="sm bad">invoice: <?= h($isup) ?></div><?php endif; ?></td>
<td><?= h((string)$gv($r, 'InvoiceNo')) ?></td>
<td class="n"><?= h($L($gv($r, 'SheetLitres'))) ?></td><td class="n"><?= h($L($il)) ?></td><td class="n"><?= h($L($gv($r, 'TankNetL'))) ?></td><td data-v="<?= (int)$gv($r, 'TankEnd') ?>" style="white-space:nowrap"><?= $gv($r, 'TankEnd') ? h(date('M j g:i A', (int)$gv($r, 'TankEnd'))) : ($gv($r, 'TankEst') ? '<span class="sm" title="' . ($gv($r, 'TankShared') ? 'Shared by ' . (int)$gv($r, 'TankSharedN') . ' invoices in this window (' . h($gv($r, 'TankShared')) . '): the one rise is measured against their combined ' . h(number_format((float)$gv($r, 'TankSharedL'))) . ' L. ' : '') . '' . ($gv($r, 'TankBasis') === 'ProFuel' ? 'Window from the time ProFuel recorded the delivery: the last dip before it and the first dip after its last tank entry' : 'Window from the invoice date (no ProFuel delivery matched): the last dip before that date and the first dip after the next day') . ', plus the litres pumped out in between">dips ' . h($gv($r, 'TankEst')) . ($gv($r, 'TankBasis') === 'ProFuel' ? ' &middot; ProFuel' : '') . ($gv($r, 'TankShared') ? ' &middot; shared by ' . (int)$gv($r, 'TankSharedN') : '') . '</span>' : '') ?></td>
<td class="n <?= $tv !== null && abs((float)$tv) > 100 ? 'bad' : '' ?>"><?= $tv === null ? '' : h(number_format((float)$tv)) ?></td>
<td class="n"><?= h($D($it)) ?></td><td class="n"><?= $ip === null || $ip === '' ? '' : h('$' . number_format((float)$ip, 4)) ?></td>
<td class="n <?= $cd !== null && abs((float)$cd) >= 0.01 ? 'bad' : '' ?>"><?= $cd === null || $cd === '' ? '' : h($D($cd)) ?></td>
<td><?php
    if ($diffs && $fk !== '') { $sh = $fk === 'Sheet'; echo '<span class="ok" title="' . h($raw) . '">&#10003; ' . ($sh ? 'Sheet used' : 'Invoice used') . ' &mdash; ' . h(trim((string)$gv($r, 'FixedBy'))) . '</span> <button type="button" class="cf-btn" data-fix="undo" data-d="' . $did . '" data-i="' . $iid . '" data-s="' . h($raw) . '">Undo</button>'; }
    elseif ($diffs) echo '<span class="bad">' . h($raw) . '</span> <button type="button" class="cf-btn" data-fix="use" data-d="' . $did . '" data-i="' . $iid . '" data-s="' . h($raw) . '" title="The invoice is right; the sheet is wrong">Use invoice</button> <button type="button" class="cf-btn" data-fix="sheet" data-d="' . $did . '" data-i="' . $iid . '" data-s="' . h($raw) . '" title="The sheet is right; the invoice was to the wrong place">Sheet is right</button>';
    else echo '<span class="' . (in_array($stt, ['Match', 'OK'], true) ? 'ok' : 'bad') . '">' . h($stt) . '</span>'; ?></td>
</tr>
<?php endforeach; if (!$bulk['inv']): ?><tr><td colspan="13" style="color:#5b6472">Nothing in this range.</td></tr><?php endif; ?>
</tbody></table></div>
<?php endif; ?>
<?php if (isset($bulkErr['dipest'])): ?><div class="al-note">Could not estimate the Belleville deliveries from the dips: <?= h($bulkErr['dipest']) ?></div><?php endif; ?>
<?php if (isset($bulkErr['invtank'])): ?><div class="al-note">Could not add the tank deliveries: <?= h($bulkErr['invtank']) ?></div><?php endif; ?>
<div id="ytMsg" class="sub" style="font-size:12px;color:#b23a2e"></div>
<div class="yt-h">Invoice price against the yard price on Fuel Pricing</div>
<?php if (isset($bulkErr['price'])): ?><div class="al-note">Could not compare the prices: <?= h($bulkErr['price']) ?></div><?php else: ?>
<?php   // the price columns plus the tax columns that explain the gap
$keep = ['InvoiceDate', 'InvoiceNo', 'Supplier', 'Vendor', 'VendorName', 'SupplierName', 'Site', 'Litres', 'UnitPrice', 'FET', 'PRT', 'OtherTax', 'HST', 'TaxTotal', 'PerLitreBeforeHST', 'YardPrice', 'DiffPreTaxPrice', 'DiffBeforeHSTPrice'];
$pr = []; foreach ($bulk['price'] as $r) { $o = []; foreach ($keep as $k) foreach ($r as $rk => $rv) if (strcasecmp($rk, $k) === 0) { $o[$rk] = $rv; break; } $pr[] = $o; }
// the vendor beside the invoice number: from the invoice view when it has one, otherwise from the same invoice on the Invoices vs tank tab
if ($pr && !array_intersect(['supplier', 'vendor', 'vendorname', 'suppliername'], array_map('strtolower', array_keys($pr[0])))) {
    $vmap = []; foreach ($bulk['inv'] ?? [] as $ir) { $iv = trim((string)$gv($ir, 'InvoiceNo')); $sv = trim((string)($gv($ir, 'InvoiceSupplier') ?? $gv($ir, 'Supplier'))); if ($iv !== '' && $sv !== '' && !isset($vmap[$iv])) $vmap[$iv] = $sv; }
    if ($vmap) foreach ($pr as $i => $r) { $n = []; foreach ($r as $rk => $rv) { $n[$rk] = $rv; if (strcasecmp($rk, 'InvoiceNo') === 0) $n['Supplier'] = $vmap[trim((string)$rv)] ?? ''; } $pr[$i] = $n; }
}
echo $ytTable($pr); ?>
<?php endif; ?>
<div class="yt-h">Bought against pumped, by month</div>
<?php if (isset($bulkErr['month'])): ?><div class="al-note">Could not read the monthly deliveries: <?= h($bulkErr['month']) ?></div><?php else: ?>
<div class="al-tw"><table><thead><tr><th>Month</th><th>Site</th><th>Product</th><th class="n">Bought (L)</th><th class="n">Cost</th><th class="n">Cost / L</th><th class="n">Pumped (L)</th><th class="n">Bought &minus; pumped (L)</th></tr></thead><tbody>
<?php foreach ($bulk['month'] as $x): ?><tr><td><?= h(date('M Y', $x['m'])) ?></td><td><?= h($x['s']) ?></td><td><?= h($x['p']) ?></td><td class="n"><?= $x['in'] === null ? '' : h(number_format($x['in'])) ?></td><td class="n"><?= $x['cost'] === null ? '' : h('$' . number_format($x['cost'], 2)) ?></td><td class="n"><?= $x['cost'] !== null && $x['in'] > 0 ? h('$' . number_format($x['cost'] / $x['in'], 4)) : '' ?></td><td class="n"><?= h(number_format($x['out'])) ?></td><td class="n"><?= $x['in'] === null ? '' : h(number_format($x['in'] - $x['out'])) ?></td></tr>
<?php endforeach; if (!$bulk['month']): ?><tr><td colspan="8" style="color:#5b6472">Nothing in this range.</td></tr><?php endif; ?>
</tbody></table></div>
<?php endif; ?>
<?php
// ProFuel deliveries joined to the tank-monitor rows and the dip rows: the same site within a day of each other is one delivery, shown once with both figures; ProFuel deliveries with nothing to join are their own rows.
$pfUsed = []; $pfT = function ($r, $k) { return !empty($r[$k]) ? (int)strtotime((string)$r[$k]) : 0; };
$pfFor = function ($site, $t0, $t1) use (&$pf, &$pfUsed, $pfT) {
    $best = null; $bd = PHP_INT_MAX;
    foreach ($pf as $k => $r) { if (isset($pfUsed[$k]) || strtoupper(trim((string)$r['Site'])) !== $site) continue; $t = $pfT($r, 'DeliveredAt'); if (!$t) continue; $d = $t < $t0 ? $t0 - $t : ($t > $t1 ? $t - $t1 : 0); if ($d <= 86400 && $d < $bd) { $bd = $d; $best = $k; } }
    if ($best !== null) $pfUsed[$best] = 1; return $best;
};
$pfOfTank = []; foreach ($deliv as $di => $r) { $en0 = yt_ts($r['EndTime']); $st0 = yt_ts($r['StartTime']) ?: $en0; if ($en0) { $k = $pfFor(strtoupper(trim((string)$r['Site'])), $st0, $en0); if ($k !== null) $pfOfTank[$di] = $k; } }
$bEvR = array_reverse($bEv); $pfOfDip = []; foreach ($bEvR as $bi => $e) { $k = $pfFor('BELLEVILLE', $dipAt($e['bd'], $e['bt']), $dipAt($e['ad'], $e['at'])); if ($k !== null) $pfOfDip[$bi] = $k; }
$pfAlone = []; foreach ($pf as $k => $r) if (!isset($pfUsed[$k]) && $r['DeliveryDate'] >= $from && $r['DeliveryDate'] <= $to) $pfAlone[] = $k;
$invByTank = []; foreach ($bulk['inv'] as $ir0) { $te = (int)$gv($ir0, 'TankEnd'); $in0 = trim((string)$gv($ir0, 'InvoiceNo')); if ($te && $in0 !== '' && !isset($invByTank[$te])) $invByTank[$te] = $ir0; }   // the invoice the Invoices vs tank tab matched to each tank-monitor delivery: used when ProFuel has no row for it
$pfNoInv = []; foreach ($pf as $r) if (trim((string)$r['InvoiceStatus']) === 'No invoice found' && $r['DeliveryDate'] >= $from && $r['DeliveryDate'] <= $to) $pfNoInv[] = $r;
$tkShort = function ($t) { $o = []; foreach (preg_split('/\s*(?:,|\+)\s*/', trim((string)$t)) as $p) { $p = trim(preg_replace('/\s+/', ' ', preg_replace('/\b(BELLEVILLE|BRANTFORD)\b/i', '', preg_replace('/^\s*(Tank|DIESEL|DEF)\s+/i', '', $p)))); if ($p !== '') $o[] = $p; } return $o ? implode(' + ', $o) : trim((string)$t); };   // "Tank 1 + Tank 2" or "DIESEL N BELLEVILLE, DIESEL S BELLEVILLE" -> "1 + 2" / "N + S"
$pfCell = function ($r) use ($tkShort) { $t = strtotime((string)$r['DeliveredAt']); return '<span style="white-space:nowrap" title="When the delivery was entered in ProFuel (the first tank entry), which may be after the truck left. Tanks: ' . h(trim((string)$r['Tanks'])) . '">' . h($t ? date('M j g:i A', $t) : '') . ' &middot; ' . h(number_format((float)$r['Litres'])) . ' L</span>'; };
$pfInv = function ($r) { $in = trim((string)$r['InvoiceNo']); $st = trim((string)$r['InvoiceStatus']); if ($in !== '' && $st !== 'No invoice found') return [h(trim((string)$r['Supplier'])), h($in . ($r['InvoiceLitres'] !== null && $r['InvoiceLitres'] !== '' ? ' · ' . number_format((float)$r['InvoiceLitres']) . ' L' : ''))]; return ['', '<span class="bad">no invoice found</span>']; };
?>
<div class="yt-h">Deliveries &mdash; <?= count($deliv) + count($bEv) + count($pfAlone) ?></div>
<?php if ($pfErr !== '' && stripos($pfErr, 'FuelYardReceivedDelivery') === false): ?><div class="al-note">Could not read the ProFuel deliveries: <?= h($pfErr) ?></div><?php endif; ?>
<?php if ($pfNoInv): ?><div class="al-note"><?= count($pfNoInv) ?> ProFuel deliver<?= count($pfNoInv) === 1 ? 'y has' : 'ies have' ?> no invoice yet: <?= h(implode('; ', array_map(function ($r) { return date('M j', strtotime($r['DeliveryDate'])) . ' ' . ucfirst(strtolower(trim((string)$r['Site']))) . ' ' . number_format((float)$r['Litres']) . ' L'; }, array_slice($pfNoInv, 0, 8)))) ?><?= count($pfNoInv) > 8 ? '; and ' . (count($pfNoInv) - 8) . ' more' : '' ?>.</div><?php endif; ?>
<div class="al-tw"><table><thead><tr><th>Date</th><th>Site</th><th>Tank</th><th>Start</th><th>End</th><th class="n">Minutes</th><th class="n">Delivered net (L)</th><th class="n">Delivered gross (L)</th><th class="n">% full before</th><th class="n">% full after</th><th title="The delivery as ProFuel (the pump system) recorded it: when it was entered, the litres and the tanks">ProFuel</th><th>Supplier</th><th>Invoice</th></tr></thead><tbody>
<?php foreach ($deliv as $di => $r): $st = yt_ts($r['StartTime']); $en = yt_ts($r['EndTime']); $pc = function ($v) { $v = (float)$v; return number_format($v <= 1.5 ? $v * 100 : $v, 0) . '%'; }; ?>
<tr><td data-v="<?= (int)(yt_ts($r['DeliveryDate']) ?: ($en ?: 0)) ?>"><?= h(date('M j, Y', yt_ts($r['DeliveryDate']) ?: ($en ?: 0))) ?></td><td><?= h(trim($r['Site'])) ?></td><td><?= h(trim($r['TankName'])) ?></td><td><?= $st ? h(date('g:i A', $st)) : '' ?></td><td><?= $en ? h(date('g:i A', $en)) : '' ?></td><td class="n"><?= h($n0($r['Minutes'])) ?></td><td class="n"><?= h($n0($r['DeliveredNetL'])) ?></td><td class="n"><?= h($n0($r['DeliveredGrossL'])) ?></td><td class="n"><?= h($pc($r['StartPctFull'])) ?></td><td class="n"><?= h($pc($r['EndPctFull'])) ?></td><?php if (isset($pfOfTank[$di])): $pr = $pf[$pfOfTank[$di]]; $pi = $pfInv($pr); ?><td><?= $pfCell($pr) ?></td><td><?= $pi[0] ?></td><td><?= $pi[1] ?></td><?php elseif (isset($invByTank[(int)$en])): $iv0 = $invByTank[(int)$en]; $ivl0 = $gv($iv0, 'InvoiceLitres'); ?><td></td><td><?= h(trim((string)($gv($iv0, 'InvoiceSupplier') ?? $gv($iv0, 'Supplier')))) ?></td><td title="Matched on Invoices vs tank (same site, within 3 days)"><?= h(trim((string)$gv($iv0, 'InvoiceNo')) . ($ivl0 !== null && $ivl0 !== '' ? ' · ' . number_format((float)$ivl0) . ' L' : '')) ?></td><?php else: ?><td></td><td></td><td></td><?php endif; ?></tr>
<?php endforeach;
// Belleville has no tank monitor: a delivery is a rise in the combined dip volume that the pumps do not explain, matched to the supplier invoice dated within 3 days of the two dips.
$bInvUsed = [];
foreach ($bEvR as $bi => $e):
    $bt = $dipAt($e['bd'], $e['bt']); $at = $dipAt($e['ad'], $e['at']); $inv = null; $best = 99;
    foreach ($bulk['inv'] as $k => $ir) {
        if (isset($bInvUsed[$k])) continue; $gvv = function ($n) use ($ir) { foreach ($ir as $kk => $vv) if (strcasecmp($kk, $n) === 0) return $vv; return null; };
        if (stripos(trim((string)($gvv('Site') ?: $gvv('InvoiceSite'))), 'BELLE') !== 0) continue;
        $it = yt_ts($gvv('DeliveryDate') ?: $gvv('InvoiceDate')); if (!$it) continue;
        $dd = min(abs($it - $at), abs($it - $bt)) / 86400; if ($it >= $bt - 3 * 86400 && $it <= $at + 3 * 86400 && $dd < $best) { $best = $dd; $inv = $k; }
    }
    if ($inv !== null) $bInvUsed[$inv] = 1; $ir = $inv !== null ? $bulk['inv'][$inv] : null;
    $ivn = $ir ? trim((string)(isset($ir['InvoiceNo']) ? $ir['InvoiceNo'] : '')) : ''; $ivl = $ir && isset($ir['InvoiceLitres']) && $ir['InvoiceLitres'] !== '' ? $ir['InvoiceLitres'] : null;
    $pr = isset($pfOfDip[$bi]) ? $pf[$pfOfDip[$bi]] : null; $pi = $pr ? $pfInv($pr) : null; ?>
<tr><td data-v="<?= (int)$at ?>"><?= h(date('M j, Y', $at)) ?></td><td>BELLEVILLE</td><td>Tanks 1 + 2 (dips)</td><td data-v="<?= (int)$bt ?>" style="white-space:nowrap"><?= h(date('M j', $bt) . (!empty($e['bt']) ? ' ' . date('g:i A', $bt) : '')) ?></td><td data-v="<?= (int)$at ?>" style="white-space:nowrap"><?= h(date('M j', $at) . (!empty($e['at']) ? ' ' . date('g:i A', $at) : '')) ?></td><td class="n"><?= h(number_format(($at - $bt) / 60)) ?></td><td class="n" title="Rise in the combined dip volume plus the litres pumped between the two dips"><?= h(number_format($e['dl'])) ?></td><td class="n"></td><td class="n"><?= h(number_format($e['from'] / ($dcapAll = YD_TANK_CAPACITY_L * YD_TANK_COUNT) * 100, 0)) ?>%</td><td class="n"><?= h(number_format($e['to'] / $dcapAll * 100, 0)) ?>%</td>
<td><?= $pr ? $pfCell($pr) : '' ?></td><?php if ($pi && $pi[0] !== ''): ?><td><?= $pi[0] ?></td><td><?= $pi[1] ?></td><?php else: ?><td><?= $ir ? h(trim((string)($gv($ir, 'InvoiceSupplier') ?? $gv($ir, 'Supplier')))) : '' ?></td><td><?= $ir ? h($ivn . ($ivl !== null ? ' · ' . number_format((float)$ivl) . ' L' : '')) : '<span class="bad">no invoice found</span>' ?></td><?php endif; ?></tr>
<?php endforeach;
foreach ($pfAlone as $k): $pr = $pf[$k]; $pi = $pfInv($pr); $t0 = $pfT($pr, 'DeliveredAt'); $t1 = $pfT($pr, 'LastEntryAt'); ?>
<tr><td data-v="<?= (int)$t0 ?>"><?= h(date('M j, Y', strtotime($pr['DeliveryDate']))) ?></td><td><?= h(trim((string)$pr['Site'])) ?></td><td title="<?= h(trim((string)$pr['Tanks'])) ?>"><?= h((substr_count($tkShort($pr['Tanks']), '+') ? 'Tanks ' : 'Tank ') . $tkShort($pr['Tanks'])) ?> (ProFuel)</td><td data-v="<?= (int)$t0 ?>" style="white-space:nowrap"><?= $t0 ? h(date('g:i A', $t0)) : '' ?></td><td></td><td class="n"></td><td class="n"></td><td class="n"></td><td class="n"></td><td class="n"></td><td><?= $pfCell($pr) ?></td><td><?= $pi[0] ?></td><td><?= $pi[1] ?></td></tr>
<?php endforeach; if (!$deliv && !$bEv && !$pfAlone): ?><tr><td colspan="13" style="color:#5b6472">No deliveries in this range.</td></tr><?php endif; ?>
</tbody></table></div>
</div>
<?php fuel_shell_end(); ?>
<script>
document.addEventListener('click', function (e) {   // "Use invoice" / Undo on a site or supplier difference
  var b = e.target.closest ? e.target.closest('.cf-btn[data-fix]') : null; if (!b) return;
  var m = document.getElementById('ytMsg'); if (m) m.textContent = ''; b.disabled = true;
  fetch('fix.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({action: b.dataset.fix, items: [{d: +b.dataset.d, i: +b.dataset.i, s: b.dataset.s}]})})
    .then(function (r) { return r.json(); }).then(function (j) { if (j && j.success) location.reload(); else { b.disabled = false; if (m) m.textContent = (j && j.error) || 'Could not save.'; } })
    .catch(function () { b.disabled = false; if (m) m.textContent = 'Could not reach the server.'; });
});
</script>
<script>
(function () {   // click a column heading to sort that table; click again to reverse
  function key(td) {
    if (td.dataset && td.dataset.v !== undefined && td.dataset.v !== '') return {n: parseFloat(td.dataset.v)};
    var t = (td.textContent || '').replace(/\s+/g, ' ').trim(); if (t === '' || t === '-') return null;
    var c = t.replace(/[$,%\s]/g, ''); if (/^-?\d+(\.\d+)?$/.test(c)) return {n: parseFloat(c)};
    if (/^[A-Za-z]{3} \d{1,2},? \d{4}/.test(t)) { var d = Date.parse(t.replace(/^([A-Za-z]{3}) (\d{1,2}),? (\d{4}).*$/, '$1 $2 $3')); if (!isNaN(d)) return {n: d}; }
    if (/^[A-Za-z]{3} \d{4}$/.test(t)) { var m = Date.parse('1 ' + t); if (!isNaN(m)) return {n: m}; }
    var tm = t.match(/^(\d{1,2}):(\d{2}) ([AP]M)$/); if (tm) return {n: ((+tm[1] % 12) + (tm[3] === 'PM' ? 12 : 0)) * 60 + +tm[2]};
    return {s: t.toLowerCase()};
  }
  Array.prototype.forEach.call(document.querySelectorAll('.al-tw table'), function (tb) {
    var heads = tb.querySelectorAll('thead th'), body = tb.tBodies[0]; if (!body) return;
    Array.prototype.forEach.call(heads, function (th, ci) {
      th.classList.add('srt'); th.title = 'Click to sort';
      th.addEventListener('click', function () {
        var dir = th.classList.contains('asc') ? -1 : 1;
        Array.prototype.forEach.call(heads, function (o) { o.classList.remove('asc', 'desc'); }); th.classList.add(dir === 1 ? 'asc' : 'desc');
        var rows = Array.prototype.slice.call(body.rows).filter(function (r) { return r.cells.length > ci; });
        if (rows.length < 2) return;
        var keyed = rows.map(function (r, i) { return {r: r, k: key(r.cells[ci]), i: i}; });
        keyed.sort(function (a, b) {
          if (!a.k && !b.k) return a.i - b.i; if (!a.k) return 1; if (!b.k) return -1;   // blanks last
          var x = a.k.n !== undefined ? a.k.n : a.k.s, y = b.k.n !== undefined ? b.k.n : b.k.s;
          if (typeof x !== typeof y) { x = String(x); y = String(y); }
          return (x < y ? -1 : x > y ? 1 : a.i - b.i) * dir;
        });
        keyed.forEach(function (o) { body.appendChild(o.r); });
      });
    });
  });
})();
</script>
<script>
(function () {   // dashboard layout: the tank cards and the use chart sit side by side at the top; every table is a tab underneath, one at a time
  var body = document.querySelector('.al-body'); if (!body) return; var KEY = 'ytTab';
  function ready() { body.classList.remove('yt-pre'); try { window.dispatchEvent(new Event('resize')); } catch (e) { } }   // un-hide, and let the page fit its height to the finished layout
  setTimeout(ready, 4000);   // never leave the page hidden if something below fails
  try {
  var heads = Array.prototype.slice.call(body.querySelectorAll(':scope > .yt-h')); if (heads.length < 3) return;
  var secs = heads.map(function (h) {
    var sec = document.createElement('div'); sec.className = 'yt-sec'; h.parentNode.insertBefore(sec, h.nextSibling);
    while (sec.nextSibling && !(sec.nextSibling.classList && sec.nextSibling.classList.contains('yt-h')) && sec.nextSibling.tagName !== 'SCRIPT') sec.appendChild(sec.nextSibling);
    return sec;
  });
  var top = document.createElement('div'); top.className = 'yt-top'; body.insertBefore(top, heads[0]);
  [0, 1].forEach(function (i) { var box = document.createElement('div'); box.className = 'yt-topbox yt-topbox' + i; heads[i].classList.add('plain'); box.appendChild(heads[i]); box.appendChild(secs[i]); top.appendChild(box); });
  var bar = document.createElement('div'); bar.className = 'yt-tabs'; top.parentNode.insertBefore(bar, top.nextSibling);
  var panes = document.createElement('div'); panes.className = 'yt-panes'; bar.parentNode.insertBefore(panes, bar.nextSibling);
  var tc = document.createElement('div'); tc.className = 'yt-tabcard'; bar.parentNode.insertBefore(tc, bar); tc.appendChild(bar); tc.appendChild(panes);
  var th = document.createElement('div'); th.className = 'yt-h'; th.textContent = 'Reconcile and invoice checks'; tc.insertBefore(th, bar);
  // each tile has an Expand button (as on Feed status): that tile fills the page, the others hide; Collapse brings them back
  var tiles = [[heads[0], top.children[0]], [heads[1], top.children[1]], [th, tc]];
  function relayout() { var inTop = !!(top.querySelector('.yt-xl')), any = inTop || tc.classList.contains('yt-xl'); top.classList.toggle('yt-xl', inTop); body.classList.toggle('yt-focus', any); }
  tiles.forEach(function (p) {
    var h = p[0], box = p[1], bt = document.createElement('button'); h.classList.remove('plain'); bt.type = 'button'; bt.className = 'fs-xb'; bt.textContent = 'Expand'; bt.title = 'Show this block at full size';
    bt.addEventListener('click', function () { var on = !box.classList.contains('yt-xl');
      tiles.forEach(function (o) { o[1].classList.remove('yt-xl'); o[0].querySelector('.fs-xb').textContent = 'Expand'; });
      if (on) { box.classList.add('yt-xl'); bt.textContent = 'Collapse'; } relayout(); try { sessionStorage.setItem('ytXl', on ? String(tiles.indexOf(p)) : ''); } catch (e) { } });
    h.appendChild(bt); });
  try { var xs = sessionStorage.getItem('ytXl'); if (xs !== null && xs !== '' && tiles[+xs]) tiles[+xs][0].querySelector('.fs-xb').click(); } catch (e) { }   // a filter change reloads the page: keep the expanded tile expanded
  var NAMES = [[/^Reconcile/, 'Reconcile'], [/^Belleville dips/, 'Belleville dips'], [/^Deliveries against/, 'Invoices vs tank'], [/^Invoice price/, 'Price check'], [/^Bought/, 'Bought vs pumped'], [/^Deliveries/, null]];
  var btns = [];
  for (var k = 2; k < heads.length; k++) (function (h, sec) {
    var t = h.textContent.trim(), name = t;
    NAMES.some(function (n) { if (n[0].test(t)) { name = n[1] === null ? t.replace(/\s*[—-]\s*/, ' (') + ')' : n[1]; return true; } });
    var b = document.createElement('button'); b.type = 'button'; b.className = 'yt-tab'; b.textContent = name; b.title = t; bar.appendChild(b);
    h.style.display = 'none'; sec.classList.add('yt-pane'); panes.appendChild(h); panes.appendChild(sec); btns.push({b: b, sec: sec, id: name.replace(/ \(.*$/, '')});
  })(heads[k], secs[k]);
  function show(id) { var any = false; btns.forEach(function (x) { var on = x.id === id; any = any || on; x.b.classList.toggle('on', on); x.sec.style.display = on ? '' : 'none'; }); if (!any && btns.length) show(btns[0].id); else try { localStorage.setItem(KEY, id); } catch (e) { } }
  btns.forEach(function (x) { x.b.addEventListener('click', function () { show(x.id); }); });
  var saved = ''; try { saved = localStorage.getItem(KEY) || ''; } catch (e) { }
  show(saved);
  // heading size: set straight on each heading cell as well, so no other style on the page can enlarge it (the same 10.5px as the Yard Check tables)
  Array.prototype.forEach.call(body.querySelectorAll('.al-tw thead th'), function (c) { c.style.setProperty('font-size', '10.5px', 'important'); c.style.setProperty('font-weight', '700', 'important'); c.style.setProperty('letter-spacing', '.04em', 'important'); });
  } finally { ready(); }
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
