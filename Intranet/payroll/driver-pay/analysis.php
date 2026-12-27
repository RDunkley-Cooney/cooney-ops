<?php
// Payroll > Driver Pay Analysis: totals and trends across the company driver pay periods (workbook against Paymate).
// Four tiles shown together: Pay periods (chart + table), Drivers, Pay codes, Differences. Filters (Year, Month, Pay period) sit in the header. Read only (report_ro).
// Tables: view dbo.vDriverPayCheck (one row per driver per pay period), dbo.vDriverPayItemCheck (pay lines), dbo.DriverPayReview (sign-offs, sql/227; optional).
$pageTitle = 'Driver Pay Analysis';
$anBuild = 'build 20261227e';   // shown in any error so a stale copy on the server is obvious
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('payroll-driver-pay-analysis');
require __DIR__ . '/../brokers/lib.php';   // bp_money(), bp_date(), bp_sort_js()
$pdo = get_pdo();

$validDate = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d$/', $v) && strtotime($v)) ? $v : ''; };
$err = ''; $from = ''; $to = '';
$fy = isset($_GET['y']) ? (int)$_GET['y'] : (int)date('Y'); $fm = (int)($_GET['m'] ?? 0); $fp = $validDate($_GET['period'] ?? '');   // Year, Month and one Pay period narrow the range; the year defaults to this one
$allP = []; try { $allP = $pdo->query("SELECT CONVERT(varchar(10), PayPeriodEnd, 23) AS P FROM dbo.vDriverPayCheck GROUP BY PayPeriodEnd ORDER BY PayPeriodEnd DESC")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { $err = 'The driver pay tables could not be read -- has the driver pay import (Task 27) been set up, and SELECT granted to report_ro? ' . safe_err($e); }
$inRange = fn() => array_values(array_filter($allP, fn($d) => (!$fy || (int)substr($d, 0, 4) === $fy) && (!$fm || (int)substr($d, 5, 2) === $fm)));
$periodsIn = $inRange();
if (!isset($_GET['y']) && $fy && !$periodsIn) { $fy = 0; $periodsIn = $inRange(); }   // nothing paid yet this year: show every year
if ($fp !== '' && !in_array($fp, $periodsIn, true)) $fp = '';
if ($fp !== '') { $from = $fp; $to = $fp; }
elseif ($fy || $fm) { if ($periodsIn) { $from = end($periodsIn); $to = $periodsIn[0]; } else { $from = '1900-01-01'; $to = '1900-01-02'; } }
$RANGE = " WHERE 1 = 1" . ($from !== '' ? " AND C.PayPeriodEnd >= CAST(:f AS date)" : '') . ($to !== '' ? " AND C.PayPeriodEnd <= CAST(:t AS date)" : '');
$bind = []; if ($from !== '') $bind[':f'] = $from; if ($to !== '') $bind[':t'] = $to;
$run = function (string $sql) use ($pdo) { $st = $pdo->prepare($sql); $st->execute(); return $st->fetchAll(PDO::FETCH_ASSOC); };
// Drivers still to look at: not OK, not "lines reconciled" (the unpaired lines carry the same dollars both sides) and not signed off as Reviewed while the totals are unchanged.
$recon = "NOT (C.Status = 'Total OK, lines differ' AND ABS(ISNULL((SELECT SUM(ISNULL(I2.WorkbookAmount, 0) - ISNULL(I2.JournalAmount, 0)) FROM dbo.vDriverPayItemCheck I2 WHERE I2.Status <> 'OK' AND ((C.SettlementID IS NOT NULL AND I2.SettlementID = C.SettlementID) OR (C.SettlementID IS NULL AND I2.JournalID = C.JournalID))), 0)) < 0.02)";
$reconNP = "NOT (C.Status = 'Total OK, lines differ' AND ABS(ISNULL((SELECT SUM(ISNULL(I2.WorkbookAmount, 0) - ISNULL(I2.JournalAmount, 0)) FROM dbo.vDriverPayItemCheck I2 WHERE I2.Status <> 'OK' AND NOT EXISTS (SELECT 1 FROM dbo.PayrollCodeLink PL WHERE PL.Kind = 'NotPaid' AND UPPER(LTRIM(RTRIM(PL.Code))) = UPPER(LTRIM(RTRIM(I2.PayCode)))) AND ((C.SettlementID IS NOT NULL AND I2.SettlementID = C.SettlementID) OR (C.SettlementID IS NULL AND I2.JournalID = C.JournalID))), 0)) < 0.02)";
$revd = "NOT EXISTS (SELECT 1 FROM dbo.DriverPayReview R WHERE R.ReviewKey = CASE WHEN C.SettlementID IS NOT NULL THEN 's' + CAST(C.SettlementID AS varchar(12)) ELSE 'j' + CAST(C.JournalID AS varchar(12)) END AND ABS(ISNULL(R.WorkbookTotal, 0) - ISNULL(C.WorkbookTotal, 0)) < 0.005 AND ABS(ISNULL(R.JournalTotal, 0) - ISNULL(C.JournalTotal, 0)) < 0.005)";
$open = null;   // the SQL condition that leaves only the drivers still to look at (tried with and without the Reviewed table)
$byP = $byD = $byK = $diffs = [];
if ($err === '') try {
    foreach (["$reconNP AND $revd", $reconNP, "$recon AND $revd", $recon, "1 = 1"] as $cand) { try { $pdo->query("SELECT TOP 1 1 AS X FROM dbo.vDriverPayCheck C WHERE $cand")->fetchAll(); $open = $cand; break; } catch (Throwable $eo) { } }
    $open = $open ?? '1 = 1';
    // the drivers still to look at, flagged per row first (SQL Server cannot SUM an expression holding a subquery)
    // Explained: a pay marked Reviewed (totals unchanged since) or read as "Vacation used for insurance". Its difference has a reason, so it reads "explained" instead of a dollar difference and is not counted (Ex = the amount)
    $rvX = '0'; try { $pdo->query("SELECT TOP 1 ReviewKey FROM dbo.DriverPayReview")->fetchAll(); $rvX = "CASE WHEN $revd THEN 0 ELSE 1 END"; } catch (Throwable $er) { }
    // read the check view ONCE into a temp table (the per-driver "to look at" test is the slow part), then build all four tiles from it
    $pdo->exec("IF OBJECT_ID('tempdb..#dpa') IS NOT NULL DROP TABLE #dpa");
    $stx = $pdo->prepare("SELECT C.*, CASE WHEN C.Status NOT IN ('OK', 'Nothing to pay', 'Vacation used for insurance') AND $open THEN 1 ELSE 0 END AS Tl, $rvX AS Rv INTO #dpa FROM dbo.vDriverPayCheck C $RANGE"); $stx->execute($bind); $stx->closeCursor();
    $base = "#dpa";
    {
        $byP = $run("SELECT CONVERT(varchar(10), C.PayPeriodEnd, 23) AS P, SUM(CASE WHEN C.Status <> 'Nothing to pay' THEN 1 ELSE 0 END) AS Drivers, SUM(ISNULL(C.WorkbookTotal, 0)) AS Wb, SUM(ISNULL(C.JournalTotal, 0)) AS Jn,
                            SUM(ISNULL(C.TotalDeductions, 0)) AS Ded, SUM(ISNULL(C.NetPay, 0)) AS Net,
                            SUM(CASE WHEN C.Rv = 1 OR C.Status = 'Vacation used for insurance' THEN ISNULL(C.WorkbookTotal, 0) - ISNULL(C.JournalTotal, 0) ELSE 0 END) AS Ex, SUM(C.Tl) AS ToLook
                     FROM #dpa C GROUP BY C.PayPeriodEnd ORDER BY C.PayPeriodEnd");
    }
    {
        $byD = $run("SELECT ISNULL(NULLIF(LTRIM(RTRIM(C.EmpCode)), ''), LTRIM(RTRIM(ISNULL(C.DriverName, '')))) AS K, MAX(LTRIM(RTRIM(CASE WHEN ISNULL(C.DriverName, '') <> '' THEN C.DriverName ELSE C.EmployeeName END))) AS Name, MAX(LTRIM(RTRIM(ISNULL(C.EmpCode, '')))) AS Emp,
                            COUNT(*) AS Periods, SUM(ISNULL(C.WorkbookTotal, 0)) AS Wb, SUM(ISNULL(C.JournalTotal, 0)) AS Jn, SUM(ISNULL(C.TotalDeductions, 0)) AS Ded, SUM(ISNULL(C.NetPay, 0)) AS Net,
                            SUM(CASE WHEN C.Rv = 1 OR C.Status = 'Vacation used for insurance' THEN ISNULL(C.WorkbookTotal, 0) - ISNULL(C.JournalTotal, 0) ELSE 0 END) AS Ex, SUM(C.Tl) AS ToLook
                     FROM #dpa C WHERE C.Status <> 'Nothing to pay' GROUP BY ISNULL(NULLIF(LTRIM(RTRIM(C.EmpCode)), ''), LTRIM(RTRIM(ISNULL(C.DriverName, ''))))");
    }
    {
        // one row per pay code and pay sheet; the Pay codes tile adds them up, a click on a code shows its drivers and a click on a driver the pays
        // Lines reconciled: a driver whose totals agree and whose unpaired lines carry the same dollars on both sides (Payroll Ad on the workbook, BERMNT + PerDay in Paymate) is counted
        // under Paymate's codes on both sides, so neither code shows a difference that is not one. Same test as Driver Pay; codes marked "not paid out" are left as they are.
        $pdo->exec("IF OBJECT_ID('tempdb..#dpi') IS NOT NULL DROP TABLE #dpi");
        $pdo->exec("SELECT I.SettlementID, C.PayPeriodEnd, LTRIM(RTRIM(I.PayCode)) AS PayCode, I.WorkbookQty, I.JournalQty, I.WorkbookAmount, I.JournalAmount, I.AmountDiff, I.Status, C.Status AS SheetStatus, C.Rv,
                           ISNULL(NULLIF(LTRIM(RTRIM(C.EmpCode)), ''), LTRIM(RTRIM(ISNULL(C.DriverName, '')))) AS K, LTRIM(RTRIM(CASE WHEN ISNULL(C.DriverName, '') <> '' THEN C.DriverName ELSE C.EmployeeName END)) AS Name, LTRIM(RTRIM(ISNULL(C.EmpCode, ''))) AS Emp
                    INTO #dpi FROM dbo.vDriverPayItemCheck I JOIN #dpa C ON C.SettlementID = I.SettlementID");
        $np = ''; try { $pdo->query("SELECT TOP 1 Code FROM dbo.PayrollCodeLink")->fetchAll(); $np = " AND NOT EXISTS (SELECT 1 FROM dbo.PayrollCodeLink PL WHERE PL.Kind = 'NotPaid' AND UPPER(LTRIM(RTRIM(PL.Code))) = UPPER(X.PayCode))"; } catch (Throwable $en) { }
        $kd = $run("SELECT I.PayCode AS Code, I.K, I.Name, I.Emp, I.SettlementID AS Sid, CONVERT(varchar(10), I.PayPeriodEnd, 23) AS P, ISNULL(I.Wb, 0) AS Wb, ISNULL(I.Jn, 0) AS Jn, ISNULL(I.Wb, 0) - ISNULL(I.Jn, 0) AS Diff,
                           CASE WHEN I.Rec = 1 THEN 'Reconciled' WHEN I.Status <> 'OK' AND I.SheetStatus = 'Vacation used for insurance' THEN I.SheetStatus WHEN I.Status <> 'OK' AND I.Rv = 1 THEN I.Status + ' (reviewed)' ELSE I.Status END AS St, CASE WHEN I.Status <> 'OK' AND I.Rec = 0 AND I.Rv = 0 AND I.SheetStatus <> 'Vacation used for insurance' THEN 1 ELSE 0 END AS NotOk, CASE WHEN I.Status <> 'OK' AND I.Rec = 0 AND (I.Rv = 1 OR I.SheetStatus = 'Vacation used for insurance') THEN ISNULL(I.Wb, 0) - ISNULL(I.Jn, 0) ELSE 0 END AS Ex, ISNULL(I.Qty, 0) AS Qty, CASE WHEN ISNULL(I.Qty, 0) <> 0 THEN ISNULL(I.Wb, ISNULL(I.Jn, 0)) ELSE 0 END AS QtyAmt
                    FROM (SELECT X.*, CASE WHEN X.Rec = 1 THEN X.JournalAmount ELSE X.WorkbookAmount END AS Wb, X.JournalAmount AS Jn, CASE WHEN X.Rec = 1 THEN X.JournalQty ELSE ISNULL(X.WorkbookQty, X.JournalQty) END AS Qty
                          FROM (SELECT X.*, CASE WHEN R.SettlementID IS NOT NULL AND X.Status <> 'OK'$np THEN 1 ELSE 0 END AS Rec
                                FROM #dpi X LEFT JOIN (SELECT X.SettlementID FROM #dpi X WHERE X.SheetStatus = 'Total OK, lines differ' AND X.Status <> 'OK'$np
                                                       GROUP BY X.SettlementID HAVING ABS(SUM(ISNULL(X.WorkbookAmount, 0) - ISNULL(X.JournalAmount, 0))) < 0.02) R ON R.SettlementID = X.SettlementID) X) I
                    WHERE NOT (I.Rec = 1 AND I.Jn IS NULL)
                    ORDER BY I.PayPeriodEnd DESC, I.PayCode");
        // codes marked "Not paid out" (Lists > Payroll > Codes) are not pay: left out of the totals and differences, and the ones with the same description (TaxBenefit, TXBenefit) are one line
        require_once __DIR__ . '/../../includes/paycode-links.php'; $npC = dp_code_links($pdo)['notpaid']; $npD = [];
        if ($npC) try { foreach ($pdo->query("SELECT LTRIM(RTRIM(Code)) AS C, LTRIM(RTRIM(Description)) AS D FROM dbo.PayrollCodeDescription")->fetchAll(PDO::FETCH_ASSOC) as $r) $npD[dp_code_key($r['C'])] = (string)$r['D']; } catch (Throwable $ed) { }
        foreach ($kd as $r) {
            $ck = dp_code_key($r['Code']); $isNp = isset($npC[$ck]); $lab = $isNp && ($npD[$ck] ?? '') !== '' ? $npD[$ck] : $r['Code']; $code = (string)$r['Code'];
            if ($isNp) { $ck = 'NP|' . dp_code_key($lab); $r['Diff'] = 0.0; $r['Ex'] = 0.0; $r['NotOk'] = 0; $r['St'] = 'Not paid out'; }
            $byK[$ck] ??= ['Code' => $lab, 'Codes' => [], 'Np' => $isNp, 'Lines' => 0, 'Wb' => 0.0, 'Jn' => 0.0, 'Diff' => 0.0, 'Ex' => 0.0, 'NotOk' => 0, 'D' => []];
            $dk = strtoupper((string)$r['K']); $byK[$ck]['Codes'][$code] = $code; $byK[$ck]['Lines']++;
            $byK[$ck]['D'][$dk] ??= ['Name' => $r['Name'], 'Emp' => $r['Emp'], 'Wb' => 0.0, 'Jn' => 0.0, 'Diff' => 0.0, 'Ex' => 0.0, 'NotOk' => 0, 'Qty' => 0.0, 'QtyAmt' => 0.0, 'S' => []];
            foreach (['Wb', 'Jn', 'Diff', 'Ex', 'NotOk'] as $f) { $byK[$ck][$f] += $r[$f]; $byK[$ck]['D'][$dk][$f] += $r[$f]; }
            $byK[$ck]['D'][$dk]['Qty'] += $r['Qty']; $byK[$ck]['D'][$dk]['QtyAmt'] += $r['QtyAmt']; $byK[$ck]['D'][$dk]['S'][] = $r;
        }
        $byK = array_values($byK);
    }
    {
        $diffs = $run("SELECT CONVERT(varchar(10), C.PayPeriodEnd, 23) AS P, LTRIM(RTRIM(CASE WHEN ISNULL(C.DriverName, '') <> '' THEN C.DriverName ELSE C.EmployeeName END)) AS Name, LTRIM(RTRIM(ISNULL(C.EmpCode, ''))) AS Emp,
                              C.WorkbookTotal AS Wb, C.JournalTotal AS Jn, C.Difference AS Diff, C.Status, C.LinesDiffer AS Ld, C.SettlementID AS Sid, C.JournalID AS Jid
                       FROM #dpa C WHERE C.Tl = 1 ORDER BY C.PayPeriodEnd DESC, 2");
    }
} catch (Throwable $e) { $err = 'The driver pay tables could not be read (' . $anBuild . '): ' . safe_err($e); }

// Paymate's code is not always a number (DUNROD, GOO001). For those, show the Emp # from the driver list (DriverAssetInfo, linked by the TMW ID on the cross-reference); Paymate's code stays on hover.
$empNo = [];
if ($err === '') try {
    foreach ($pdo->query("SELECT UPPER(LTRIM(RTRIM(X.EmpCode))) AS Code, LTRIM(RTRIM(CAST(D.[Emp #] AS varchar(30)))) AS EmpNo
                          FROM dbo.PayrollEmployeeXref X JOIN dbo.DriverAssetInfo D ON UPPER(LTRIM(RTRIM(CAST(D.ID AS varchar(30))))) = UPPER(LTRIM(RTRIM(X.TMWDriverID)))
                          WHERE X.EmpCode LIKE '%[^0-9 ]%' AND LTRIM(RTRIM(ISNULL(X.TMWDriverID, ''))) <> ''
                          ORDER BY CASE WHEN D.[Last Day] IS NULL THEN 0 ELSE 1 END, D.[Hire Date] DESC")->fetchAll(PDO::FETCH_ASSOC) as $r)
        if (ctype_digit((string)$r['EmpNo']) && !isset($empNo[$r['Code']])) $empNo[$r['Code']] = (string)$r['EmpNo'];
} catch (Throwable $eE) { $empNo = []; }   // no link: Paymate's code as before
$emp = fn($c) => $empNo[strtoupper(trim((string)$c))] ?? (string)$c;
$empTip = fn($c) => isset($empNo[strtoupper(trim((string)$c))]) ? 'Paymate code: ' . trim((string)$c) : '';
$empTd = fn($c) => '<td' . ($empTip($c) !== '' ? ' title="' . h($empTip($c)) . '"' : '') . '>' . h($emp($c)) . '</td>';

$self = BASE_URL . '/payroll/driver-pay/analysis.php';
$qs = function (array $x = []) use ($fy, $fm, $fp) { $q = array_merge(['y' => $fy ?: (isset($_GET['y']) ? 'all' : ''), 'm' => $fm ?: '', 'period' => $fp], $x); return http_build_query(array_filter($q, fn($v) => $v !== '')); };
$breadcrumb = '<a href="' . BASE_URL . '/payroll/">Payroll</a> / <a href="' . BASE_URL . '/payroll/driver-pay/">Driver Pay</a> / Analysis';
require __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/payroll-shell.php';
payroll_shell_start('payroll-driver-pay-analysis');
$sum = function (array $rows, string $k) { $t = 0.0; foreach ($rows as $r) $t += (float)$r[$k]; return $t; };
$div = fn($a, $b) => $b ? $a / $b : null;
$m = fn($v) => $v === null ? '' : bp_money($v);
$yrs = array_values(array_unique(array_map(fn($d) => (int)substr($d, 0, 4), $allP))); $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
$pi = array_search($fp, $periodsIn, true);
$stepU = function (?string $to) use ($self, $fy, $fm) { if ($to === null) return null; $q = ['period' => $to]; $q['y'] = $fy ? (int)substr($to, 0, 4) : 'all'; if ($fm && (int)substr($to, 5, 2) === $fm) $q['m'] = $fm; return $self . '?' . http_build_query($q); };
$ctl = '';
if (!$err && $allP) {
ob_start(); ?>
<form method="get" id="anForm" class="dbx-ctl">
    <select class="month-select" name="y" data-reset="period" title="Year"><option value="all">All years</option><?php foreach ($yrs as $y): ?><option value="<?= $y ?>"<?= $y === $fy ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
    <select class="month-select" name="m" data-reset="period" title="Month"><option value="">All months</option><?php foreach ($mn as $i => $nm): ?><option value="<?= $i + 1 ?>"<?= $fm === $i + 1 ? ' selected' : '' ?>><?= h($nm) ?></option><?php endforeach; ?></select>
    <select class="month-select" name="period" title="Pay period"><option value="">All periods<?= ($fy || $fm) ? ' in range' : '' ?></option><?php foreach ($periodsIn as $p): ?><option value="<?= h($p) ?>"<?= $p === $fp ? ' selected' : '' ?>><?= h(bp_date($p)) ?></option><?php endforeach; ?></select>
    <span class="bp-nav bp-step" aria-label="Pay period"><?php foreach ([['&lsaquo;', 'Previous pay period', $pi !== false ? ($periodsIn[$pi + 1] ?? null) : null], ['&rsaquo;', 'Next pay period', $pi !== false && $pi > 0 ? $periodsIn[$pi - 1] : null]] as [$sym, $ttl, $to2]): $u = $stepU($to2); ?><?php if ($u): ?><a href="<?= h($u) ?>" title="<?= h($ttl . ': ' . bp_date($to2)) ?>" aria-label="<?= h($ttl) ?>"><?= $sym ?></a><?php else: ?><span title="<?= h($pi === false ? 'Choose a pay period first' : 'No ' . strtolower($ttl)) ?>"><?= $sym ?></span><?php endif; ?><?php endforeach; ?></span>
    <?php if ($fy || $fm || $fp !== ''): ?><a class="fs-xb" href="<?= h($self . '?y=all') ?>">Clear filters</a><?php endif; ?>
    <noscript><button type="submit">Show</button></noscript>
</form>
<?php $ctl = ob_get_clean(); }
payroll_shell_head('Driver Pay Analysis', $ctl);
?>
<style>
.dim { color: var(--ink-soft); }
#anStats{display:grid !important; grid-template-columns:repeat(auto-fit,minmax(110px,1fr)); gap:6px !important; background:none !important; border:0 !important; margin:0 !important; padding:0 !important; height:auto !important; min-height:0 !important;}
#anStats .stat{display:block !important; box-sizing:border-box !important; background:#fff !important; border:1px solid var(--line,#e1e6ef) !important; border-top:3px solid #cfd7e4 !important; border-radius:8px !important; box-shadow:0 1px 3px rgba(20,40,70,.08) !important; padding:3px 8px 4px !important; min-width:0 !important; height:auto !important; min-height:0 !important; flex:none !important;}
#anStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #anStats .stat .v{font-size:16px !important; font-family:inherit !important;} #anStats .stat .v.flag{color:#b23a2e;}
.an-grid { --an-h: max(340px, calc((100vh - 250px) / 2)); display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; align-items: start; }
@media (max-width: 1100px) { .an-grid { grid-template-columns: minmax(0, 1fr); } }
.an-grid > .fx-card { flex: none !important; min-width: 0; display: flex; flex-direction: column; padding: 8px 10px; height: var(--an-h); box-sizing: border-box; overflow: hidden; }
.an-grid.has-open > .fx-card:not(.open) { display: none; }
.an-grid > .fx-card.open { grid-column: 1 / -1; height: max(420px, calc(100vh - 250px)); }
.fx-fit > .an-grid { flex: 1 1 0; min-height: 0; margin-bottom: 3px; grid-template-rows: minmax(0, 1fr) minmax(0, 1fr); align-items: stretch; }   /* the four tiles share the room down to the bottom of the menu */
.fx-fit > .an-grid > .fx-card, .fx-fit > .an-grid > .fx-card.open { height: auto; min-height: 0; }
.fx-fit > .an-grid.has-open { grid-template-rows: minmax(0, 1fr); }
.an-grid > .fx-card:not(.open) .x { display: none; }   /* only when the tile is expanded */
.an-code { font: inherit; font-weight: 600; color: var(--accent, #2b5d8a); background: none; border: 0; padding: 0; margin: 0; cursor: pointer; } .an-code:hover { text-decoration: underline; }
.an-sc[hidden] { display: none; }
.an-h { display: flex; align-items: center; justify-content: space-between; gap: 8px; font: 700 13px/20px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--navy, #0e1a2e); min-height: 26px; margin: 0 0 4px; }
.an-h small { font-weight: 400; color: #5b6b7f; font-size: 11px; margin-left: 6px; }
.fs-xb { font: inherit; font-size: 11px; font-weight: 600; padding: 1px 8px; border: 1px solid var(--line, #e1e6ef); border-radius: 6px; background: var(--panel, #fff); color: var(--accent, #2b5d8a); cursor: pointer; } .fs-xb:hover { background: #eef4fc; }
.an-sc { overflow: auto; flex: 1 1 auto; min-height: 0; }
.an-sc thead th { position: sticky; top: 0; z-index: 1; }
.bp-table { width: 100%; }
.bp-table th, .bp-table td { white-space: nowrap; padding: 3px 6px; line-height: 1.25; font-size: 12px; }
.bp-table th { padding: 5px 6px; cursor: pointer; user-select: none; }
.bp-table th:hover { text-decoration: underline; }
.bp-table th.s-asc::after { content: " \25B2"; font-size: 9px; } .bp-table th.s-desc::after { content: " \25BC"; font-size: 9px; }
.bp-table td.num, .bp-table th.num { text-align: right; font-family: var(--font-mono); }
.bp-table td.bad { color: var(--fail); font-weight: 600; }
.bp-table thead tr.bp-total td { position: sticky; top: var(--an-th, 27px); z-index: 1; background: #fff; box-shadow: inset 0 -2px 0 var(--ink); font-weight: 700; border: 0; }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.bp-nav { display: inline-flex; gap: 4px; align-items: center; }
.bp-nav a, .bp-nav span { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; box-sizing: border-box; font-size: 18px; line-height: 1; border: 1px solid #b8c4d4; background: #fff; color: #1d2b3a; text-decoration: none; border-radius: 5px; } .bp-nav span { opacity: .4; }
.an-chart { margin: 8px 0 0; flex: none; }
.an-chart h2 { font-size: 12px; margin: 0 0 2px; padding: 0; border: 0; font-weight: 600; cursor: pointer; user-select: none; }
.an-cc { display: inline-block; width: 14px; transition: transform .12s; } .an-chart.shut .an-cc { transform: rotate(-90deg); } .an-chart.shut > :not(h2) { display: none; }
.an-chart svg { width: 100%; height: auto; display: block; }
.an-chart .gl { stroke: var(--line); stroke-width: 1; } .an-chart .ax { fill: var(--ink-soft); font-size: 11px; }
.an-chart .b1 { fill: var(--accent); } .an-chart .b2 { fill: var(--ink); opacity: .35; } .an-chart rect:hover { opacity: .75; }
.an-key { font-size: 12px; color: var(--ink-soft); margin: 0 0 4px; } .an-key i { display: inline-block; width: 10px; height: 10px; margin: 0 4px 0 10px; vertical-align: -1px; } .an-key i:first-child { margin-left: 0; }
</style>
<?php
// A Diff cell: what still has no reason. A difference that is all explained reads "explained"; part of it explained: the rest shows, and hovering tells how much was.
$xTip = fn($ex) => 'Explained: ' . ($ex < 0 ? 'Paymate paid ' . bp_money(abs($ex)) . ' more than the workbook' : 'the workbook has ' . bp_money($ex) . ' more than Paymate') . ', on a pay marked Reviewed or where vacation was used for insurance';
$dTd = function ($wb, $jn, $ex, bool $red = true) use ($xTip): string {
    $ex = round((float)$ex, 2); $d = round((float)$wb - (float)$jn - $ex, 2) + 0.0; $x = abs($ex) >= 0.02;
    if ($x && abs($d) < 0.02) return '<td class="num dim" data-v="0" title="' . h($xTip($ex)) . '">explained</td>';
    return '<td class="num' . ($red && abs($d) >= 0.02 ? ' bad' : '') . '"' . ($x ? ' data-v="' . $d . '" title="' . h($xTip($ex)) . '"' : '') . '>' . h(bp_money($d)) . '</td>';
};
if ($err): ?><div class="fx-card"><p class="bad"><?= h($err) ?></p></div><?php elseif (!$allP): ?><div class="fx-card"><p class="dim">No company driver pay has been imported yet.</p></div><?php else:
    // totals for each tile
    $n = count($byP); $pW = $sum($byP, 'Wb'); $pJ = $sum($byP, 'Jn'); $pD = $sum($byP, 'Ded'); $pN = $sum($byP, 'Net'); $pX = $sum($byP, 'Ex'); $pO = (int)$sum($byP, 'ToLook'); $pDr = (int)$sum($byP, 'Drivers');
    usort($byD, fn($a, $b) => (float)$b['Net'] <=> (float)$a['Net']);
    $dW = $sum($byD, 'Wb'); $dJ = $sum($byD, 'Jn'); $dN = $sum($byD, 'Net'); $dD = $sum($byD, 'Ded'); $dP = (int)$sum($byD, 'Periods'); $dO = (int)$sum($byD, 'ToLook');
    usort($byK, fn($a, $b) => (float)$b['Wb'] + (float)$b['Jn'] <=> (float)$a['Wb'] + (float)$a['Jn']);
    $kP = array_values(array_filter($byK, fn($r) => empty($r['Np'])));   // pay only: not the codes that are not paid out
    $kW = $sum($kP, 'Wb'); $kJ = $sum($kP, 'Jn'); $kL = (int)$sum($kP, 'Lines'); $kF = (int)$sum($kP, 'NotOk');
    $xW = $sum($diffs, 'Wb'); $xJ = $sum($diffs, 'Jn'); $aw = 0.0; foreach ($diffs as $r) $aw += abs((float)$r['Diff']);
    $W = 1400; $H = 130; $L = 64; $B = 26; $T = 8; $mx = 0; foreach ($byP as $r) $mx = max($mx, (float)$r['Wb'], (float)$r['Jn']);
    $mx = $mx > 0 ? $mx : 1; $mag = pow(10, floor(log10($mx))); $step = $mag; foreach ([1, 2, 2.5, 5, 10] as $f) { if ($mx / ($f * $mag) <= 5) { $step = $f * $mag; break; } }
    $top = ceil($mx / $step) * $step; $slot = $n ? ($W - $L - 8) / $n : 1; $bw = max(2, min(22, $slot / 2 - 2)); $ph = $H - $B - $T;
    $stat = function (array $items): void { echo '<div class="stat-bar" id="anStats">'; foreach ($items as $x) echo '<div class="stat"><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' flag' : '') . '">' . h((string)$x[1]) . '</span></div>'; echo '</div>'; };
    $stat([['Pay periods', $n], ['Drivers paid', count($byD)], ['Workbook total', bp_money($pW)], ['Paymate total', bp_money($pJ)], ['Difference', bp_money(round($pW - $pJ - $pX, 2) + 0.0), abs($pW - $pJ - $pX) >= 0.02], ['Deductions', bp_money($pD)], ['Net pay', bp_money($pN)], ['Avg net per driver', $m($div($pN, count($byD)))], ['To look at', $pO, $pO > 0]]); ?>
<div class="an-grid">
<div class="fx-card"><div class="an-h"><span>Pay periods <small><?= $n ?> in range</small></span><button type="button" class="fs-xb an-xb" data-open="0">Expand</button></div>
<?php if (!$byP): ?><p class="dim">No pay periods in that range.</p><?php else: ?>
<div class="an-sc"><table class="report-table bp-table" id="anP"><thead><tr>
    <th>Pay period ending</th><th class="num">Drivers</th><th class="num" title="Workbook total">Workbook</th><th class="num" title="Paymate total">Paymate</th><th class="num" title="Difference">Diff</th><th class="num">Deductions</th><th class="num">Net pay</th><th class="num" title="Avg net per driver">Avg/driver</th><th class="num" title="Drivers whose pay differs, is missing, or has not been reviewed">Look</th></tr>
<tr class="bp-total"><td>Total</td><td class="num"><?= $pDr ?></td><td class="num"><?= h(bp_money($pW)) ?></td><td class="num"><?= h(bp_money($pJ)) ?></td><?= $dTd($pW, $pJ, $pX, false) ?><td class="num"><?= h(bp_money($pD)) ?></td><td class="num"><?= h(bp_money($pN)) ?></td><td class="num"><?= h($m($div($pN, $pDr))) ?></td><td class="num"><?= $pO ?: '' ?></td></tr></thead><tbody>
<?php foreach (array_reverse($byP) as $r): ?>
    <tr><td data-v="<?= h($r['P']) ?>"><a class="bp-link" href="<?= h(BASE_URL) ?>/payroll/driver-pay/?p=<?= h($r['P']) ?>"><?= h(bp_date($r['P'])) ?></a></td><td class="num"><?= (int)$r['Drivers'] ?></td><td class="num"><?= h(bp_money($r['Wb'])) ?></td><td class="num"><?= h(bp_money($r['Jn'])) ?></td>
        <?= $dTd($r['Wb'], $r['Jn'], $r['Ex']) ?><td class="num"><?= h(bp_money($r['Ded'])) ?></td><td class="num"><?= h(bp_money($r['Net'])) ?></td><td class="num"><?= h($m($div((float)$r['Net'], (int)$r['Drivers']))) ?></td><td class="num<?= (int)$r['ToLook'] ? ' bad' : '' ?>"><?= (int)$r['ToLook'] ?: '' ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<div class="an-chart" id="anChart"><h2 id="anChartH" title="Click to shrink or expand the chart"><span class="an-cc" aria-hidden="true">&#9662;</span> Workbook total and Paymate total by pay period</h2>
<div class="an-key"><i style="background:var(--accent)"></i>Workbook<i style="background:var(--ink);opacity:.35"></i>Paymate</div>
<svg viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="Workbook total and Paymate total by pay period">
<?php for ($g = 0; $g <= $top + 0.001; $g += $step): $y = $T + $ph - $ph * $g / $top; ?>
    <line class="gl" x1="<?= $L ?>" x2="<?= $W ?>" y1="<?= round($y, 1) ?>" y2="<?= round($y, 1) ?>"/><text class="ax" x="<?= $L - 6 ?>" y="<?= round($y + 4, 1) ?>" text-anchor="end">$<?= h(number_format($g)) ?></text>
<?php endfor; foreach ($byP as $i => $r): $x = $L + $slot * $i + ($slot - 2 * $bw - 2) / 2; $hw = $ph * max(0, (float)$r['Wb']) / $top; $hj = $ph * max(0, (float)$r['Jn']) / $top; ?>
    <rect class="b1" x="<?= round($x, 1) ?>" y="<?= round($T + $ph - $hw, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round($hw, 1) ?>" rx="2"><title><?= h(bp_date($r['P']) . ': workbook ' . bp_money($r['Wb']) . ', Paymate ' . bp_money($r['Jn']) . ', ' . (int)$r['Drivers'] . ' drivers') ?></title></rect>
    <rect class="b2" x="<?= round($x + $bw + 2, 1) ?>" y="<?= round($T + $ph - $hj, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round($hj, 1) ?>" rx="2"><title><?= h(bp_date($r['P']) . ': Paymate ' . bp_money($r['Jn'])) ?></title></rect>
<?php if ($n <= 14 || $i % max(1, (int)ceil($n / 14)) === 0): ?><text class="ax" x="<?= round($x + $bw + 1, 1) ?>" y="<?= $H - 8 ?>" text-anchor="middle"><?= h(date('M j', strtotime($r['P']))) ?></text><?php endif; ?>
<?php endforeach; ?>
</svg></div>
<?php endif; ?></div>

<div class="fx-card"><div class="an-h"><span>Drivers <small><?= count($byD) ?> paid</small></span><button type="button" class="fs-xb an-xb" data-open="0">Expand</button></div>
<?php if (!$byD): ?><p class="dim">No drivers paid in that range.</p><?php else: ?>
<div class="an-sc"><table class="report-table bp-table" id="anD"><thead><tr>
    <th>Driver</th><th>Emp #</th><th class="num" title="Pay periods">Periods</th><th class="num" title="Workbook total">Workbook</th><th class="num" title="Paymate total">Paymate</th><th class="num" title="Difference">Diff</th><th class="num">Deductions</th><th class="num">Net pay</th><th class="num" title="Avg net per period">Avg/period</th><th class="num" title="To look at">Look</th></tr>
<tr class="bp-total"><td>Total</td><td></td><td class="num"><?= $dP ?></td><td class="num"><?= h(bp_money($dW)) ?></td><td class="num"><?= h(bp_money($dJ)) ?></td><?= $dTd($dW, $dJ, $sum($byD, 'Ex'), false) ?><td class="num"><?= h(bp_money($dD)) ?></td><td class="num"><?= h(bp_money($dN)) ?></td><td class="num"><?= h($m($div($dN, $dP))) ?></td><td class="num"><?= $dO ?: '' ?></td></tr></thead><tbody>
<?php foreach ($byD as $r): ?>
    <tr><td><?= h($r['Name']) ?></td><?= $empTd($r['Emp']) ?><td class="num"><?= (int)$r['Periods'] ?></td><td class="num"><?= h(bp_money($r['Wb'])) ?></td><td class="num"><?= h(bp_money($r['Jn'])) ?></td><?= $dTd($r['Wb'], $r['Jn'], $r['Ex']) ?>
        <td class="num"><?= h(bp_money($r['Ded'])) ?></td><td class="num"><?= h(bp_money($r['Net'])) ?></td><td class="num"><?= h($m($div((float)$r['Net'], (int)$r['Periods']))) ?></td><td class="num<?= (int)$r['ToLook'] ? ' bad' : '' ?>"><?= (int)$r['ToLook'] ?: '' ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?></div>

<div class="fx-card" id="anKC"><div class="an-h"><span id="anKT">Pay codes <small><?= count($byK) ?> codes · <?= $kF ?> lines differ · click a code to see its drivers</small></span><button type="button" class="fs-xb" id="anKB" style="margin-left:auto" hidden>&lsaquo; All pay codes</button><button type="button" class="fs-xb an-xb" data-open="0">Expand</button></div>
<?php if (!$byK): ?><p class="dim">No pay lines in that range.</p><?php else: ?>
<div class="an-sc" id="anKS"><table class="report-table bp-table" id="anK"><thead><tr>
    <th>Pay code</th><th class="num">Lines</th><th class="num" title="Workbook amount">Workbook</th><th class="num" title="Paymate amount">Paymate</th><th class="num" title="Difference">Diff</th><th class="num" title="Lines where the workbook and Paymate do not agree on the amount or one side is missing">Differ</th></tr>
<tr class="bp-total"><td>Total</td><td class="num"><?= $kL ?></td><td class="num"><?= h(bp_money($kW)) ?></td><td class="num"><?= h(bp_money($kJ)) ?></td><?= $dTd($kW, $kJ, $sum($kP, 'Ex'), false) ?><td class="num"><?= $kF ?: '' ?></td></tr></thead><tbody>
<?php foreach ($byK as $ki => $r): ?>
    <tr><td data-v="<?= h($r['Code']) ?>"><button type="button" class="an-code" data-k="<?= $ki ?>" title="<?= !empty($r['Np']) ? 'Not paid out: ' . h(implode(', ', $r['Codes'])) . '. ' : '' ?>Show the drivers paid this code"><?= h($r['Code']) ?></button><?= !empty($r['Np']) ? ' <span class="dim">not paid out</span>' : '' ?></td><td class="num"><?= (int)$r['Lines'] ?></td><td class="num"><?= h(bp_money($r['Wb'])) ?></td><td class="num"><?= h(bp_money($r['Jn'])) ?></td><?= empty($r['Np']) ? $dTd($r['Wb'], $r['Jn'], $r['Ex'], (int)$r['NotOk'] > 0) : '<td class="num"></td>' ?><td class="num<?= (int)$r['NotOk'] ? ' bad' : '' ?>"><?= (int)$r['NotOk'] ?: '' ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<div class="an-sc" id="anKDS" hidden><table class="report-table bp-table" id="anKD"><thead><tr>
    <th>Driver</th><th class="x">Emp #</th><th class="num" title="Pay periods with this code">Periods</th><th class="num" title="Hours, miles or count, from the workbook (from Paymate when the workbook has none)">Quantity</th><th class="num" title="Amount divided by quantity">Avg rate</th><th class="num" title="Workbook amount">Workbook</th><th class="num" title="Paymate amount">Paymate</th><th class="num" title="Difference">Diff</th><th class="num" title="Lines where the workbook and Paymate do not agree or one side is missing">Differ</th></tr>
<tr class="bp-total" id="anKDT"></tr></thead><tbody></tbody></table></div>
<div class="an-sc" id="anKPS" hidden><table class="report-table bp-table" id="anKP"><thead><tr>
    <th>Pay period ending</th><th class="num">Quantity</th><th class="num" title="Amount divided by quantity">Rate</th><th class="num" title="Workbook amount">Workbook</th><th class="num" title="Paymate amount">Paymate</th><th class="num" title="Difference">Diff</th><th>Status</th></tr>
<tr class="bp-total" id="anKPT"></tr></thead><tbody></tbody></table></div>
<?php   // the drivers of each code, ready for the click: [name, emp, periods, quantity, avg rate, workbook, Paymate, difference, lines that differ, Paymate code for the hover, the pays [pay detail id, period, quantity, amount for the rate, workbook, Paymate, status, differs]]
    $kq = fn($v) => abs((float)$v) < 0.005 ? '' : rtrim(rtrim(number_format((float)$v, 2), '0'), '.'); $kr = fn($r) => abs((float)$r['Qty']) < 0.005 ? '' : '$' . number_format((float)$r['QtyAmt'] / (float)$r['Qty'], 4);
    $kRow = fn($r, $np) => [$kq($r['Qty']), $kr($r), bp_money($r['Wb']), bp_money($r['Jn']), $np ? '' : (abs((float)$r['Ex']) >= 0.02 && abs((float)$r['Diff'] - (float)$r['Ex']) < 0.02 ? 'explained' : bp_money(round((float)$r['Diff'] - (float)$r['Ex'], 2) + 0.0)), (int)$r['NotOk'] ?: ''];
    $kSt = []; $kS = function ($v) use (&$kSt) { $v = (string)$v; if (!isset($kSt[$v])) $kSt[$v] = count($kSt); return $kSt[$v]; };   // each status text once
    $kj = []; foreach ($byK as $r) { $ds = array_values($r['D']); $np = !empty($r['Np']); usort($ds, fn($a, $b) => max((float)$b['Wb'], (float)$b['Jn']) <=> max((float)$a['Wb'], (float)$a['Jn']));
        $kj[] = ['c' => (string)$r['Code'], 't' => $kRow($r + ['Qty' => $sum($ds, 'Qty'), 'QtyAmt' => $sum($ds, 'QtyAmt')], $np), 'np' => $np ? implode(', ', $r['Codes']) : '', 'd' => array_map(fn($x) => array_merge([(string)$x['Name'], $emp($x['Emp']), count(array_unique(array_column($x['S'], 'P')))], $kRow($x, $np), [$empTip($x['Emp']), array_map(fn($y) => [(int)$y['Sid'], $y['P'], round((float)$y['Qty'], 2), round((float)$y['QtyAmt'], 2), round((float)$y['Wb'], 2), round((float)$y['Jn'], 2), $kS($y['St']), (int)$y['NotOk'], abs((float)$y['Ex']) >= 0.02 ? 1 : 0], $x['S']), abs((float)$x['Ex']) >= 0.02 ? $xTip(round((float)$x['Ex'], 2)) : '']), $ds)]; } ?>
<script>
(function () {   // click a pay code: the same tile shows its drivers for the periods chosen at the top; a driver paid it on several pays then shows those pays
  var K = <?= json_encode($kj, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>, U = <?= json_encode(BASE_URL . '/payroll/driver-pay/detail.php?s=', JSON_HEX_TAG) ?>, R = <?= json_encode($fp !== '' ? bp_date($fp) : $n . ($n === 1 ? ' pay period' : ' pay periods'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
      P = <?= json_encode(array_combine($allP, array_map('bp_date', $allP)), JSON_HEX_TAG) ?>, S = <?= json_encode(array_keys($kSt), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var g = function (i) { return document.getElementById(i); }, T = g("anKT"), H = T.innerHTML, B = g("anKB"), BH = B.textContent, cur = -1, at = 0, inPays = false;
  function cell(tr, v, c) { var d = tr.insertCell(); d.textContent = v; if (c) d.className = c; return d; }
  function link(td, v, href, go, tip) { var a = document.createElement(href ? "a" : "button"); if (href) { a.href = href; a.className = "bp-link"; } else { a.type = "button"; a.className = "an-code"; a.addEventListener("click", go); } a.textContent = v; a.title = tip; td.textContent = ""; td.appendChild(a); td.setAttribute("data-v", v); return a; }
  function expl(td, v, tip) { if (v === "explained") { td.classList.add("dim"); td.setAttribute("data-v", "0"); } if (tip) td.title = tip; }
  function money(v) { return (v < 0 ? "-" : "") + "$" + Math.abs(v).toLocaleString("en-CA", { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function only(id) { ["anKS", "anKDS", "anKPS"].forEach(function (x) { g(x).hidden = x !== id; }); }
  function start(t, tot) { t.tBodies[0].textContent = ""; tot.textContent = ""; Array.prototype.forEach.call(t.tHead.rows[0].cells, function (h) { h.classList.remove("s-asc", "s-desc"); }); }
  function title(a, b) { T.textContent = a + " "; var m = document.createElement("small"); m.textContent = b; T.appendChild(m); }
  function shown(t) { t.style.setProperty("--an-th", t.tHead.rows[0].cells[0].offsetHeight + "px"); }
  function drivers() { var k = K[cur]; inPays = false; only("anKDS"); B.hidden = false; B.textContent = BH; title(k.c, k.d.length + (k.d.length === 1 ? " driver" : " drivers") + " \u00b7 " + R + (k.np ? " \u00b7 not paid out: " + k.np : "")); shown(g("anKD")); }
  function show(i) {
    var k = K[i], t = g("anKD"), tot = g("anKDT"); cur = i; start(t, tot);
    cell(tot, "Total"); cell(tot, "", "x"); cell(tot, ""); k.t.forEach(function (v) { expl(cell(tot, v, "num"), v, ""); });
    k.d.forEach(function (r) {
      var tr = t.tBodies[0].insertRow(), s = r[10], off = s.filter(function (y) { return y[7]; }), one = s.length === 1, go = function () { pays(r); }, d;
      link(cell(tr, ""), r[0], one ? U + s[0][0] : "", go, one ? "Open the pay detail" : "Show the " + s.length + " pays with this code");
      cell(tr, r[1], "x").title = r[9]; cell(tr, r[2], "num"); for (var j = 3; j < 7; j++) cell(tr, r[j], "num");
      for (j = 7; j < 9; j++) { d = cell(tr, r[j], "num"); if (j === 7) expl(d, r[j], r[11]); if (off.length && r[j] !== "") { d.className += " bad"; link(d, r[j], off.length === 1 ? U + off[0][0] : "", go, off.length === 1 ? "Open the pay that differs: " + P[off[0][1]] : "Show the pays that differ").style.color = "inherit"; } }
    });
    drivers(); g("anKDS").scrollTop = 0;
  }
  function pays(r) {
    var k = K[cur], t = g("anKP"), tot = g("anKPT"), s = r[10].slice().sort(function (a, b) { return b[7] - a[7] || (a[1] < b[1] ? 1 : a[1] > b[1] ? -1 : 0); }); start(t, tot); at = g("anKDS").scrollTop;
    cell(tot, "Total"); [r[3], r[4], r[5], r[6], r[7]].forEach(function (v) { expl(cell(tot, v, "num"), v, ""); }); cell(tot, "");
    s.forEach(function (y) {
      var tr = t.tBodies[0].insertRow(), d = Math.round((y[4] - y[5]) * 100) / 100, c = y[7] ? " bad" : "";
      link(cell(tr, ""), P[y[1]] || y[1], U + y[0], null, "Open the pay detail").parentNode.setAttribute("data-v", y[1]);
      cell(tr, y[2] ? y[2].toLocaleString("en-CA", { maximumFractionDigits: 2 }) : "", "num"); cell(tr, y[2] ? "$" + (y[3] / y[2]).toFixed(4) : "", "num"); cell(tr, money(y[4]), "num"); cell(tr, money(y[5]), "num"); if (y[8]) expl(cell(tr, "explained", "num"), "explained", (d < 0 ? "Paymate paid " + money(-d) + " more than the workbook" : "The workbook has " + money(d) + " more than Paymate")); else cell(tr, k.np ? "" : money(d), "num" + c); cell(tr, S[y[6]], c.trim());
    });
    inPays = true; only("anKPS"); B.textContent = "\u2039 " + k.c; title(r[0], k.c + " \u00b7 " + s.length + " pays"); g("anKPS").scrollTop = 0; shown(t);
  }
  g("anK").addEventListener("click", function (e) { var b = e.target.closest(".an-code"); if (b) show(+b.getAttribute("data-k")); });
  B.addEventListener("click", function () { if (inPays) { drivers(); g("anKDS").scrollTop = at; } else { only("anKS"); B.hidden = true; T.innerHTML = H; } });
})();
</script>
<?php endif; ?></div>

<div class="fx-card"><div class="an-h"><span>Differences <small><?= count($diffs) ?> to look at · total <?= h(bp_money($aw)) ?></small></span><button type="button" class="fs-xb an-xb" data-open="0">Expand</button></div>
<?php if (!$diffs): ?><p class="dim">Nothing to look at in that range: every driver's pay agrees, is reconciled or has been marked Reviewed.</p><?php else: ?>
<div class="an-sc"><table class="report-table bp-table" id="anX"><thead><tr>
    <th>Pay period ending</th><th>Driver</th><th>Emp #</th><th class="num" title="Workbook total">Workbook</th><th class="num" title="Paymate total">Paymate</th><th class="num" title="Difference">Diff</th><th>Status</th><th class="num">Lines</th></tr>
<tr class="bp-total"><td>Total</td><td class="num"><?= count($diffs) ?></td><td></td><td class="num"><?= h(bp_money($xW)) ?></td><td class="num"><?= h(bp_money($xJ)) ?></td><td class="num"><?= h(bp_money(round($xW - $xJ, 2))) ?></td><td></td><td class="num"><?= (int)$sum($diffs, 'Ld') ?: '' ?></td></tr></thead><tbody>
<?php foreach ($diffs as $r): $d = $r['Diff'] === null ? null : round((float)$r['Diff'], 2); ?>
    <tr><td data-v="<?= h($r['P']) ?>"><?= h(bp_date($r['P'])) ?></td><td><a class="bp-link" href="<?= h(BASE_URL) ?>/payroll/driver-pay/detail.php?<?= $r['Sid'] ? 's=' . (int)$r['Sid'] : 'j=' . (int)$r['Jid'] ?>"><?= h($r['Name']) ?></a></td><?= $empTd($r['Emp']) ?>
        <td class="num"><?= h($m($r['Wb'] === null ? null : (float)$r['Wb'])) ?></td><td class="num"><?= h($m($r['Jn'] === null ? null : (float)$r['Jn'])) ?></td><td class="num<?= $d !== null && abs($d) >= 0.02 ? ' bad' : '' ?>"><?= h($m($d)) ?></td><td><?= h($r['Status']) ?></td><td class="num"><?= (int)$r['Ld'] ?: '' ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?></div>
</div>
<script>Array.prototype.forEach.call(document.querySelectorAll("#anForm select"), function (s) { s.addEventListener("change", function () { if (s.getAttribute("data-reset")) { var pp = s.form.elements["period"]; if (pp) pp.value = ""; } document.getElementById("anForm").submit(); }); });</script>
<script>
(function () {   // the chart's heading shrinks / expands it (remembered)
  var c = document.getElementById("anChart"), h = document.getElementById("anChartH"); if (!c || !h) return;
  try { if (localStorage.getItem("dpChartShut") === "1") c.classList.add("shut"); } catch (e) { }
  h.addEventListener("click", function () { var on = c.classList.toggle("shut"); try { localStorage.setItem("dpChartShut", on ? "1" : "0"); } catch (e) { } });
})();
</script>
<script>
Array.prototype.forEach.call(document.querySelectorAll(".an-sc table"), function (t) { var th = t.querySelector("thead th"); if (th) t.style.setProperty("--an-th", th.offsetHeight + "px"); });
Array.prototype.forEach.call(document.querySelectorAll(".an-xb"), function (b) { b.addEventListener("click", function () { var c = b.closest(".fx-card"), on = c.classList.toggle("open"); b.textContent = on ? "Collapse" : "Expand"; c.parentNode.classList.toggle("has-open", on); }); });
</script>
<?php bp_sort_js(['anP', 'anD', 'anK', 'anKD', 'anKP', 'anX']); ?>
<?php endif; ?>
<?php payroll_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
