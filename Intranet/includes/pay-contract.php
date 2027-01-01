<?php
/**
 * Company driver pay against the union contract (Payroll > Union Contracts: dbo.UnionContract, UnionContractRate, sql/285-286).
 * Used by the Driver Pay list and detail pages. Read only. pay_contract_checks() returns one result per workbook driver covered by a contract we hold.
 * What was paid is Paymate's lines (the workbook's when Paymate has none yet); hours by week come from the workbook's daily rows.
 * A local can have several contracts. A period is checked against the newest one whose rates had started: the previous contract's terms carry on until the next one's rates begin.
 * Results: ok | below (paid less than the contract) | above (paid more: allowed, but worth knowing) | check (a person has to look) | info.
 */
const PC_LABEL = ['ok' => 'OK', 'below' => 'Below contract', 'above' => 'Above contract', 'check' => 'Look at', 'info' => 'Info'];
// Employee numbers that signed in at the Local 879 ratification vote on November 8, 2026: each is owed the $500 signing bonus once (28.1).
const PC_VOTED = ['879' => ['1401', '1531', 'GOW001', '1446', '1514', '1363', '1544']];
// The Local 91 agreement also covers Local 938 (sql/292). Its holidays, overtime, pension and safety allowance differ from Local 879's.
const PC_LOCAL91 = ['91', '938'];
// A lead hand (ticked on Lists > Drivers, sql/287, or LH beside the rate on the East workbook) is paid this much an hour over the contract rate. Local 879: Rob, 2026-12-25 (not in the contract). Locals 91 and 938: 56.02.
const PC_LEAD = ['879' => 1.00, '91' => 1.00, '938' => 1.00];
// The Company pays $1,000 a year for paramedical expenses, half on each of these dates (40.1). Used until the contract's rate list holds it (code PARAMED).
const PC_PARAMED = ['879' => ['amt' => 500.00, 'cl' => '40.1', 'due' => ['06-01', '12-01']]];
const PC_PAID_AFTER = 11;   // a pay period is paid this many days after it ends

function pc_m(float $v): string { return ($v < 0 ? '-$' : '$') . number_format(abs($v), 2); }
function pc_r(float $v): string { $s = number_format($v, 4); while (substr($s, -1) === '0' && strlen($s) - strpos($s, '.') > 3) $s = substr($s, 0, -1); return '$' . $s; }
function pc_q(float $v): string { return rtrim(rtrim(number_format($v, 2), '0'), '.'); }
function pc_d(string $d): string { return date('D, M j', strtotime($d)); }

/** The contract's general holidays (35.1) in a date range: [yyyy-mm-dd => [name, days]]. Local 879 has two half days; Locals 91 and 938 have none, and keep Truth and Reconciliation Day on Family Day. */
function pc_holidays(string $from, string $to, string $local = '879'): array {
    $out = []; $l91 = in_array($local, PC_LOCAL91, true);
    for ($y = (int)substr($from, 0, 4); $y <= (int)substr($to, 0, 4); $y++) {
        $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;   // Easter Sunday
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7; $k = intdiv($a + 11 * $h + 22 * $l, 451); $n = $h + $l - 7 * $k + 114;
        $easter = sprintf('%04d-%02d-%02d', $y, intdiv($n, 31), $n % 31 + 1);
        $all = ["$y-01-01" => ["New Year's Day", 1], date('Y-m-d', strtotime("$easter -2 days")) => ['Good Friday', 1], date('Y-m-d', strtotime('last monday', strtotime("$y-05-25"))) => ['Victoria Day', 1],
            "$y-07-01" => ['Canada Day', 1], date('Y-m-d', strtotime("first monday of august $y")) => ['Civic Holiday', 1], date('Y-m-d', strtotime("first monday of september $y")) => ['Labour Day', 1],
            date('Y-m-d', strtotime("second monday of october $y")) => ['Thanksgiving', 1], "$y-12-24" => ['half day before Christmas', 0.5], "$y-12-25" => ['Christmas Day', 1], "$y-12-26" => ['Boxing Day', 1],
            "$y-12-27" => ['Truth and Reconciliation Day (kept on December 27)', 1], "$y-12-31" => ["half day New Year's Eve", 0.5]];
        if ($l91) { unset($all["$y-12-24"], $all["$y-12-27"], $all["$y-12-31"]); $all[date('Y-m-d', strtotime("third monday of february $y"))] = ['Truth and Reconciliation Day (kept on Family Day)', 1]; }
        foreach ($all as $d => $x) if ($d >= $from && $d <= $to) $out[$d] = $x;
    }
    ksort($out); return $out;
}

/** The contract's amount for a code on a day: the newest rate that has started. Null when none has. */
function pc_rate(array $rates, string $code, string $day): ?array {
    $hit = null; foreach ($rates[$code] ?? [] as $r) if ($r['eff'] === '' || $r['eff'] <= $day) if ($hit === null || $r['eff'] >= $hit['eff']) $hit = $r;
    return $hit;
}

/**
 * [SettlementID => ['local', 'cid', 'assumed' => bool, 'from' => first day the rates apply, 'early' => bool, 'lines' => [[rule, clause, contract, paid, result, note], ...], 'n' => [result => count]]]
 * for the pay periods that end in $from..$to (or one settlement). Null when the contract tables are not there yet.
 */
function pay_contract_checks(PDO $pdo, string $from, string $to, ?int $sid = null): ?array {
    try { $cons = $pdo->query("SELECT ContractID, LTRIM(RTRIM(LocalNo)) AS L, CONVERT(varchar(10), EffectiveDate, 23) AS F, CONVERT(varchar(10), ExpiryDate, 23) AS X FROM dbo.UnionContract ORDER BY EffectiveDate DESC")->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { return null; }
    $rates = [];
    foreach ($pdo->query("SELECT ContractID, RateCode, CONVERT(varchar(10), EffectiveDate, 23) AS E, Amount, ClauseNo FROM dbo.UnionContractRate WHERE Part = 'Driver'")->fetchAll(PDO::FETCH_ASSOC) as $r)
        $rates[(int)$r['ContractID']][trim($r['RateCode'])][] = ['eff' => (string)$r['E'], 'amt' => (float)$r['Amount'], 'cl' => trim((string)$r['ClauseNo'])];
    // West workbook drivers with no local typed beside their name are Local 879 (every West driver is)
    $w = $sid ? "S.SettlementID = CAST(:s AS int)" : "S.PayPeriodEnd BETWEEN CAST(:f AS date) AND CAST(:t AS date)"; $b = $sid ? [':s' => $sid] : [':f' => $from, ':t' => $to];
    $st = $pdo->prepare("SELECT S.SettlementID, LTRIM(RTRIM(S.UnionLocal)) AS L, S.Workbook, S.RateNote, CONVERT(varchar(10), S.PayPeriodEnd, 23) AS PE, S.Hours AS WbHours, S.StatHours, C.JournalID, LTRIM(RTRIM(C.EmpCode)) AS Emp, LTRIM(RTRIM(C.TMWDriverID)) AS Tmw
        FROM dbo.DriverPaySettlement S JOIN dbo.vDriverPayCheck C ON C.SettlementID = S.SettlementID WHERE $w"); $st->execute($b);
    $sets = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $loc = trim((string)$s['L']); $s['assumed'] = $loc === '' && trim((string)$s['Workbook']) === 'WEST'; if ($s['assumed']) $loc = '879';
        $use = null; $on = false;   // $cons is newest first
        foreach ($cons as $c) if (!$on && $loc !== '' && $c['L'] === $loc && $s['PE'] >= $c['F']) { $f = array_column($rates[(int)$c['ContractID']]['HOUR'] ?? [], 'eff'); $on = $f && min($f) <= $s['PE']; if ($on || !$use) $use = $c; }
        if ($use) { $s['local'] = $loc; $s['cid'] = (int)$use['ContractID']; $s['term'] = substr((string)$use['F'], 0, 4) . ' to ' . substr((string)$use['X'], 0, 4); $sets[(int)$s['SettlementID']] = $s; }
    }
    if (!$sets) return [];
    $ids = implode(',', array_keys($sets)); $jids = array_filter(array_map(function ($s) { return (int)$s['JournalID']; }, $sets));
    $days = []; foreach ($pdo->query("SELECT SettlementID, CONVERT(varchar(10), WorkDate, 23) AS D, Hours, TrainingHours, CdnMiles, UsMiles, BTrainMiles, Note FROM dbo.DriverPayDay WHERE SettlementID IN ($ids) ORDER BY WorkDate")->fetchAll(PDO::FETCH_ASSOC) as $r)
        $days[(int)$r['SettlementID']][$r['D']] = [(float)$r['Hours'] + (float)$r['TrainingHours'], (float)$r['CdnMiles'] + (float)$r['UsMiles'] + (float)$r['BTrainMiles'], trim((string)$r['Note'])];
    $pay = []; $co = []; $jr = [];   // earnings lines, the company's pension line and the journal's totals, by JournalID; workbook lines by 's' . SettlementID
    if ($jids) {
        $in = implode(',', $jids);
        foreach ($pdo->query("SELECT JournalID, Side, LTRIM(RTRIM(Code)) AS C, Quantity, Rate, Amount FROM dbo.PayrollJournalLine WHERE JournalID IN ($in) AND (Side = 'Earning' OR LTRIM(RTRIM(Code)) = 'Pension-CO') ORDER BY LineID")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['C'] === 'Pension-CO') $co[(int)$r['JournalID']] = ($co[(int)$r['JournalID']] ?? 0) + (float)$r['Amount'];
            elseif ($r['Side'] === 'Earning') $pay[(int)$r['JournalID']][strtoupper($r['C'])][] = [(float)$r['Quantity'], (float)$r['Rate'], (float)$r['Amount']];
        }
        foreach ($pdo->query("SELECT JournalID, TotalPayments, VacAccrued, VacPaid FROM dbo.PayrollJournal WHERE JournalID IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $r) $jr[(int)$r['JournalID']] = $r;
    }
    if (count($jids) < count($sets)) foreach ($pdo->query("SELECT SettlementID, LTRIM(RTRIM(PayCode)) AS C, Quantity, Rate, Amount FROM dbo.DriverPayItem WHERE SettlementID IN ($ids)")->fetchAll(PDO::FETCH_ASSOC) as $r)
        $pay['s' . (int)$r['SettlementID']][strtoupper($r['C'])][] = [(float)$r['Quantity'], (float)$r['Rate'], (float)$r['Amount']];
    $hire = []; $hireErr = false;   // Lists > Drivers: hire date (or seniority), for the vacation %, probation and holiday pay
    try { foreach ($pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS E, CONVERT(varchar(10), ISNULL([Hire Date], Seniority), 23) AS H, CONVERT(varchar(10), [Last Day], 23) AS L FROM dbo.vDriverAssetInfo")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $e = strtoupper((string)$r['E']); if ($e !== '' && $r['H'] && (!isset($hire[$e]) || !$r['L'])) $hire[$e] = (string)$r['H']; } } catch (Throwable $e) { $hireErr = true; }
    $vac = [];   // hire date for vacation (sql/295), for a driver who moved from another division and keeps the earlier date
    try { foreach ($pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS E, CONVERT(varchar(10), VacationHireDate, 23) AS V, CONVERT(varchar(10), [Last Day], 23) AS L FROM dbo.DriverAssetInfo WHERE VacationHireDate IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $e = strtoupper((string)$r['E']); if ($e !== '' && (!isset($vac[$e]) || !$r['L'])) $vac[$e] = (string)$r['V']; } } catch (Throwable $e) { /* sql/295 not run yet */ }
    $lh = [];   // lead hands on Lists > Drivers, by Emp #: their last day ('' while they work here)
    try { foreach ($pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS E, CONVERT(varchar(10), [Last Day], 23) AS L FROM dbo.DriverAssetInfo WHERE LeadHand = 1")->fetchAll(PDO::FETCH_ASSOC) as $r) if ((string)$r['E'] !== '') $lh[strtoupper((string)$r['E'])] = (string)$r['L']; } catch (Throwable $e) { /* sql/287 not run yet */ }
    $bon = null;   // $500 earnings lines since May 2025 (the first half-year payment date in the pay we hold is June 1, 2025): the signing bonus, or a half-year paramedical payment. One line of $1,000 counts as two.
    try { $bon = []; $bj = [];
        foreach ($pdo->query("SELECT JournalID, LTRIM(RTRIM(EmpCode)) AS E, CONVERT(varchar(10), PeriodEnd, 23) AS PE, Amount FROM dbo.PayrollJournalLine WHERE Side = 'Earning' AND Amount IN (500, 1000) AND LTRIM(RTRIM(Code)) NOT IN ('Hours', 'Stat', 'Overtime') AND PeriodEnd >= CAST('2025-05-01' AS date) ORDER BY PeriodEnd, LineID")->fetchAll(PDO::FETCH_ASSOC) as $r)
            for ($i = 0; $i < ((float)$r['Amount'] > 999 ? 2 : 1); $i++) { $bj[(int)$r['JournalID']] = 1; $bon[strtoupper((string)$r['E'])][] = ['pe' => (string)$r['PE'], 'j' => (int)$r['JournalID'], 'note' => '']; }
        if ($bj) { $nt = []; foreach ($pdo->query("SELECT JournalID, AdditionsNote FROM dbo.vDriverPayCheck WHERE JournalID IN (" . implode(',', array_keys($bj)) . ")")->fetchAll(PDO::FETCH_ASSOC) as $r) $nt[(int)$r['JournalID']] = (string)$r['AdditionsNote'];
            foreach ($bon as &$bl) foreach ($bl as &$bx) $bx['note'] = $nt[$bx['j']] ?? ''; unset($bl, $bx); }
    } catch (Throwable $e) { $bon = null; }
    $shoe = null;   // SafeAllow lines (a minus deduction: money paid to the driver), for the safety shoes
    try { $shoe = []; foreach ($pdo->query("SELECT LTRIM(RTRIM(EmpCode)) AS E, CONVERT(varchar(10), PeriodEnd, 23) AS PE, Amount FROM dbo.PayrollJournalLine WHERE Side = 'Deduction' AND LTRIM(RTRIM(Code)) = 'SafeAllow' AND Amount < 0 ORDER BY PeriodEnd")->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = strtoupper((string)$r['E']); $shoe[$k][(string)$r['PE']] = ($shoe[$k][(string)$r['PE']] ?? 0) - (float)$r['Amount']; } }
    catch (Throwable $e) { $shoe = null; }
    // or a boots / shoes receipt paid back: the workbook's Petty Cash column with the word in its description (Nov 21, 2026: "Work Boots"), when there is no SafeAllow that period
    if ($shoe !== null) try { foreach ($pdo->query("SELECT LTRIM(RTRIM(EmpCode)) AS E, CONVERT(varchar(10), PayPeriodEnd, 23) AS PE, PettyCash FROM dbo.vDriverPayCheck WHERE PettyCash > 0 AND (AdditionsNote LIKE '%boot%' OR AdditionsNote LIKE '%shoe%')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = strtoupper((string)$r['E']); if ($k !== '' && !isset($shoe[$k][(string)$r['PE']])) { $shoe[$k][(string)$r['PE']] = (float)$r['PettyCash']; ksort($shoe[$k]); } } }
    catch (Throwable $e) { error_log('pay-contract shoes: ' . $e->getMessage()); }
    $out = [];
    foreach ($sets as $id => $s) {
        $R = $rates[$s['cid']] ?? []; $emp = strtoupper((string)$s['Emp']); $jid = (int)$s['JournalID'];
        $first = array_column($R['HOUR'] ?? [], 'eff'); $first = $first ? min($first) : '';
        $res = ['local' => $s['local'], 'term' => $s['term'], 'cid' => $s['cid'], 'assumed' => $s['assumed'], 'from' => $first, 'early' => false, 'journal' => $jid > 0, 'lines' => []];
        $ps = date('Y-m-d', strtotime($s['PE'] . ' -13 days'));
        foreach ([$emp, strtoupper((string)$s['Tmw'])] as $k) if (isset($lh[$k]) && ($lh[$k] === '' || $lh[$k] >= $ps)) $s['lead'] = true;
        if (in_array($s['local'], PC_LOCAL91, true) && preg_match('/\bLH\b/i', (string)$s['RateNote'])) $s['lead'] = true;
        $s['vac'] = $vac[$emp] ?? $vac[strtoupper((string)$s['Tmw'])] ?? '';
        if ($first === '' || $s['PE'] < $first) $res['early'] = true;
        else $res['lines'] = pc_lines($R, $s, $ps, $days[$id] ?? [], $pay[$jid ?: 's' . $id] ?? [], $jr[$jid] ?? null, $co[$jid] ?? null, $hire[$emp] ?? $hire[strtoupper((string)$s['Tmw'])] ?? '', $hireErr, $bon, $shoe === null ? null : ($shoe[$emp] ?? []));
        $res['n'] = array_count_values(array_column($res['lines'], 4));
        $out[$id] = $res;
    }
    return $out;
}

/** The dates in a workbook day note ("April 7 - 12", "Sept 21-29", "Mar 30 - Apr 2"): [first, last] as yyyy-mm-dd, or null. The year is the pay period's, or the one before when that would be later than the period. */
function pc_note_days(string $note, string $pe): ?array {
    $mon = '(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)(?:uary|ruary|ch|il|e|y|ust|t|tember|ober|ember)?\.?\s*'; if (!preg_match("/\b$mon(\d{1,2})\b(?:\s*(?:-|to|&)\s*(?:$mon)?(\d{1,2})\b)?/i", $note, $m)) return null;
    $day = function (string $mn, string $d) use ($pe): ?string { $n = date('n', strtotime("1 $mn 2000")); $y = (int)substr($pe, 0, 4); if (!checkdate((int)$n, (int)$d, $y)) return null; $x = sprintf('%04d-%02d-%02d', $y, $n, $d); return $x > $pe ? ($y - 1) . substr($x, 4) : $x; };
    $a = $day($m[1], $m[2]); $b = isset($m[4]) && $m[4] !== '' ? $day($m[3] !== '' ? $m[3] : $m[1], $m[4]) : $a;
    return $a !== null && $b !== null && $a <= $b ? [$a, $b] : null;
}

/** The rules for one driver and pay period. */
function pc_lines(array $R, array $s, string $ps, array $days, array $pay, ?array $jr, ?float $pen, string $hire, bool $hireErr, ?array $bon, ?array $shoe = null): array {
    $pe = $s['PE']; $l91 = in_array($s['local'], PC_LOCAL91, true); $L = []; $emp = strtoupper((string)$s['Emp']);
    $lead = !empty($s['lead']) ? (PC_LEAD[$s['local']] ?? 0) : 0; $leadN = $lead ? 'Lead hand: ' . pc_m($lead) . ' over the contract rate' : '';
    if ($lead) foreach (['HOUR', 'HOUR_TRAIN'] as $c) foreach ($R[$c] ?? [] as $i => $r) $R[$c][$i]['amt'] += $lead;   // $R is this driver's own copy
    $amt = function (string $c) use ($R, $pe) { $r = pc_rate($R, $c, $pe); return $r ? $r['amt'] : null; }; $cl = function (string $c) use ($R, $pe) { $r = pc_rate($R, $c, $pe); return $r ? $r['cl'] : ''; };
    $add = function (string $rule, string $clause, string $con, string $paid, string $res, string $note = '') use (&$L) { $L[] = [$rule, $clause, $con, $paid, $res, $note]; };
    $sum = function (string $code) use ($pay) { $q = $a = 0.0; foreach ($pay[strtoupper($code)] ?? [] as $x) { $q += $x[0]; $a += $x[2]; } return [$q, $a]; };
    $new = $hire !== '' && strtotime($pe) - strtotime($hire) < 280 * 86400;   // 180 working days is about nine months
    // 1. Hourly and mileage rates. A rate that starts inside the period: the old rate is right for part of it.
    $rate = function (string $rule, string $code, array $payCodes, array $also, string $unit, array $prob) use ($R, $amt, $cl, $pay, $pe, $ps, $new, $add, $leadN) {
        $want = $amt($code); if ($want === null) return; $old = pc_rate($R, $code, $ps);
        foreach ($payCodes as $pc) foreach ($pay[strtoupper($pc)] ?? [] as $x) {
            if ($x[0] == 0.0) continue; $got = $x[1] != 0.0 ? $x[1] : $x[2] / $x[0]; $eq = function (?float $v) use ($got) { return $v !== null && abs($v - $got) < 0.0006; };
            $con = pc_r($want) . ' ' . $unit; $paid = pc_r($got) . ' x ' . pc_q($x[0]) . (count($payCodes) > 1 ? ' (' . $pc . ')' : ''); $off = round(($got - $want) * $x[0], 2); $res = 'ok'; $note = '';
            if (!$eq($want)) {
                $res = $got < $want ? 'below' : 'above'; $note = pc_m(abs($off)) . ($off < 0 ? ' short this period' : ' more this period');
                foreach ($also as $c => $why) if ($eq($amt($c))) { $res = 'ok'; $note = $why; }
                foreach ($prob as $c => $why) if ($amt($c) !== null && $eq($want - $amt($c))) { $res = $new ? 'ok' : 'check'; $note = 'The rate for ' . $why . ($new ? '' : '. No recent hire date on Lists > Drivers to confirm it'); }
                if (($old === null || abs($old['amt'] - $want) > 0.00001)) { $st = pc_rate($R, $code, $pe)['eff']; if ($old === null || $eq($old['amt'])) { $res = 'check'; $note = 'The rate changed on ' . pc_d($st) . ', part way through this period'; } }
            }
            if ($code === 'HOUR' && $leadN !== '') $note = $leadN . ($note !== '' ? '. ' . $note : '');
            $add($rule, $cl($code), $con, $paid, $res, $note);
        }
    };
    $rate('Hourly rate', 'HOUR', ['Hours'], ['HOUR_TRAIN' => 'The train rate (' . $cl('HOUR_TRAIN') . ')'], 'an hour', ['PROB90_HOUR' => 'the first 90 working days', 'PROB180_HOUR' => '90 to 180 working days']);
    $rate('Mileage, Canada', 'MILE', ['TK Ld Mls', 'TK MT Mls'], ['MILE_TRAIN' => 'The train rate (' . $cl('MILE_TRAIN') . ')', 'MILE_US' => 'The U.S. rate'], 'a mile', ['PROB90_MILE' => 'the first 90 working days', 'PROB180_MILE' => '90 to 180 working days']);
    $rate('Mileage, U.S.', 'MILE_US', ['TK LD US', 'TK MT US'], [], 'a mile', []);
    $rate('Mileage, train', 'MILE_TRAIN', ['TK BT Mls'], [], 'a mile', []);
    if ($l91) {   // flat rates; the same for a lead hand
        $rate('Unloading', 'UNLOAD', ['TK Unld'], [], 'each', []);
        $rate('Border crossing', 'BORDER', ['Border Cr'], [], 'each', []);
    }
    [$hq, $ha] = $sum('Hours'); $hr = $hq > 0 ? $ha / $hq : (float)$amt('HOUR');   // the driver's own hourly rate this period
    // 2. General holidays: 11 hours for each one in the period. A holiday on a weekend can be moved to another day, so the period it is paid in can differ.
    $hol = pc_holidays($ps, $pe, $s['local']); $per = (float)$amt('STAT_HOURS'); $hd = 0.0; $wk = false; $nm = [];
    foreach ($hol as $d => $x) { $hd += $x[1]; if (date('N', strtotime($d)) >= 6) $wk = true; $nm[] = $x[0] . ' (' . pc_d($d) . ')'; }
    // a holiday just outside the period, on a weekend, could have been moved into it
    foreach (pc_holidays(date('Y-m-d', strtotime("$ps -3 days")), date('Y-m-d', strtotime("$pe +3 days")), $s['local']) as $d => $x) if (!isset($hol[$d]) && date('N', strtotime($d)) >= 6) $wk = true;
    [$sq, $sa] = $sum('Stat');
    // Holiday hours keyed in Paymate under Hours (BOUCHER, Jan 4, 2025: 33): the Hours line is exactly the workbook's worked hours plus the holiday hours Paymate's Stat line lacks
    $miss = round((float)($s['StatHours'] ?? 0) - $sq, 2); $keyed = $miss > 0.01 && $hq > 0 && abs($hq - (float)($s['WbHours'] ?? 0) - $miss) < 0.015; if ($keyed) { $sq += $miss; $sa += $miss * $hr; }
    $due = $hd * $per; $fresh = $hire !== '' && $hol && strtotime(array_keys($hol)[0]) - strtotime($hire) < 90 * 86400;
    if ($per > 0 && ($due > 0 || $sq > 0)) {
        $res = 'ok'; $note = $nm ? implode(', ', $nm) : '';
        if ($fresh) { $res = $sq > 0 ? 'above' : 'ok'; $note = 'Hired ' . pc_d($hire) . ': holiday pay starts after 90 calendar days'; }
        elseif (abs($sq - $due) > 0.01) { $res = $wk || !$hol ? 'check' : ($sq < $due ? 'below' : 'above'); $note = ($hol ? $note : 'No contract holiday falls in this period') . ($wk ? '. A weekend holiday can be kept on another day' : ''); }
        if ($l91 && $res === 'below' && $sq == 0.0 && $hq == 0.0 && !$days) { $res = 'check'; $note .= '. No work this period: not owed after a lay-off of more than 30 days'; }
        if ($keyed) $note .= ($note !== '' ? '. ' : '') . pc_q($miss) . ' of these hours are entered as Hours in Paymate, not Stat';
        $add('Holiday pay', $cl('STAT_HOURS'), $hol ? pc_q($due) . ' hours' : 'None', pc_q($sq) . ' hours', $res, $note);
        if ($sq > 0) { $sr = $sa / $sq; if (abs($sr - $hr) > 0.006) $add('Holiday pay rate', $cl('STAT_HOURS'), pc_r($hr) . ' an hour', pc_r($sr), $sr < $hr ? 'below' : 'above', "The driver's hourly rate this period"); }
    }
    // More than 24 hours on one day: several days entered as one (catch-up pay for another period), or a mistake. Shown to be looked at, and left out of the week's overtime.
    // A row whose note on the workbook gives earlier dates (TOOR, April 13, 2025: "April 7 - 12") is pay for those days: its hours and miles stay out of this period's weeks.
    $late = '';
    foreach ($days as $d => $x) if (($x[2] ?? '') !== '' && $x[0] + $x[1] > 0 && ($nd = pc_note_days($x[2], $pe)) && $nd[1] < $ps) {
        $late = $x[2]; $what = implode(' and ', array_filter([$x[0] > 0 ? pc_q($x[0]) . ' hours' : '', $x[1] > 0 ? pc_q($x[1]) . ' miles' : '']));
        $add('Pay for earlier days', $cl('OT_AFTER'), 'Not in this period', $what, 'info', 'Entered on ' . pc_d($d) . '. The workbook says "' . $x[2] . '", which is before this period. Not counted in the overtime below. Check that the pay before does not have the same days');
        $days[$d][0] = 0.0; $days[$d][1] = 0.0;
    }
    foreach ($days as $d => $x) if ($x[0] > 24.001) {
        $add('Hours on one day', $cl('OT_AFTER'), 'Up to 24 hours', pc_q($x[0]) . ' hours', 'check', pc_d($d) . ': several days entered as one, or a mistake. Open the workbook to see. Not counted in the overtime below' . (($x[2] ?? '') !== '' ? '. The workbook says "' . $x[2] . '"' : ''));
        $days[$d][0] = 0.0;
    }
    // 3. Overtime: hours worked over 60 in a week (Sunday to Saturday). Paymate pays the hours at the regular rate and adds the half here. 50 miles count as an hour, as on the workbook.
    $cap = (float)$amt('OT_AFTER'); $half = (float)$amt('OT_FACTOR') - 1; [$oq, $oa] = $sum('Overtime'); $extra = 0.0; $mid = date('Y-m-d', strtotime("$ps +6 days"));
    $wh = [0.0, 0.0]; $ml = [0.0, 0.0]; foreach ($days as $d => $x) { $i = $d <= $mid ? 0 : 1; $wh[$i] += $x[0] + $x[1] / 50; $ml[$i] += $x[1]; }
    // Locals 91 and 938 (23.01): the holiday hours paid in a week come off its 60, and a combination of miles and flat rates has no overtime
    $caps = [$cap, $cap]; if ($l91 && $sq > 0) foreach ($hol as $d => $x) $caps[$d <= $mid ? 0 : 1] -= $per * $x[1];
    $mix = $l91 && $ml[0] + $ml[1] > 0; $flat = $mix && $sum('TK Unld')[0] + $sum('Border Cr')[0] > 0;
    if ($cap > 0 && $half > 0) {
        if ($flat && $oq == 0.0) { $extra = 0.0; $add('Overtime', $cl('OT_AFTER'), 'None: miles and flat rates', 'None', 'ok', 'Worked ' . pc_q($wh[0]) . ' and ' . pc_q($wh[1]) . ' hours (50 miles = 1 hour)'); }
        elseif (!$days) { if ($hq > 0) $add('Overtime', $cl('OT_AFTER'), 'After ' . pc_q($cap) . ' hours a week', pc_q($oq) . ' hours', 'check', 'No daily hours on the workbook to check it'); }
        else {
            $ot = $flat ? 0.0 : max(0, $wh[0] - $caps[0]) + max(0, $wh[1] - $caps[1]); $extra = $oq - $ot;
            $note = 'Worked ' . pc_q($wh[0]) . ' and ' . pc_q($wh[1]) . ' hours' . ($ml[0] + $ml[1] > 0 ? ' (50 miles = 1 hour)' : '');
            $hw = 0.0; foreach ($hol as $d => $x) $hw += $days[$d][0] ?? 0;
            $res = $extra < -0.01 ? 'below' : ($extra > 0.01 && $extra > $hw + 0.01 ? 'above' : 'ok');
            if ($caps !== [$cap, $cap]) $note .= '. Overtime after ' . pc_q($caps[0]) . ' and ' . pc_q($caps[1]) . ' hours: the holiday hours come off the ' . pc_q($cap);
            if ($res === 'below') $note .= '. ' . pc_m(-$extra * $hr * $half) . ' short';
            if ($res === 'below' && $mix) { $res = 'check'; $note .= ' if the miles took that long: the driving time is an estimate'; }
            if ($res === 'above') $note .= '. ' . pc_q($extra) . ' more hours (' . pc_m($extra * $hr * $half) . ')' . ($sq > 0 ? ': holiday hours look to be counted toward the ' . pc_q($cap) : '');
            if ($res === 'above' && $late !== '') { $res = 'check'; $note .= '. It may be for the earlier days (' . $late . ')'; }
            $add('Overtime', $cl('OT_AFTER'), pc_q($ot) . ' hours', pc_q($oq) . ' hours', $res, $note);
        }
        if ($oq > 0 && abs($oa / $oq - $hr * $half) > 0.006) { $or = $oa / $oq; $add('Overtime rate', $cl('OT_AFTER'), pc_r($hr * $half) . ' on top of the hourly rate', pc_r($or), $or < $hr * $half ? 'below' : 'above'); }
    }
    // 4. Hours worked on a holiday: half the hourly rate on top. Paymate has no code of its own for it, so only half-rate hours beyond the overtime can show it.
    if (($sw = $amt('STAT_WORK')) !== null) foreach ($hol as $d => $x) if (($days[$d][0] ?? 0) > 0) {
        $h = $days[$d][0]; $in = $extra >= $h - 0.01; if ($in) $extra -= $h;
        $add('Worked a holiday', $cl('STAT_WORK'), pc_m($h * $hr * $sw) . ' extra', $in ? pc_m($h * $hr * $sw) . ' in overtime' : 'Not seen', $in ? 'ok' : 'check', pc_q($h) . ' hours on ' . pc_d($d) . ($x[1] < 1 ? ' (a half day holiday: only the hours in that half count)' : '') . ($in ? '' : '. Half the hourly rate is due on top; no pay line shows it'));
    }
    // 5. Call-in: six hours for a day the driver reported, unless they chose to go home
    $min = (float)$amt('CALLIN'); $sh = []; foreach ($days as $d => $x) if ($min > 0 && $x[0] > 0 && $x[0] < $min - 0.001 && $x[1] == 0.0) $sh[] = pc_q($x[0]) . ' h on ' . pc_d($d);
    if ($sh) $add('Call-in minimum', $cl('CALLIN'), pc_q($min) . ' hours a day', implode(', ', $sh), 'check', 'Fine if the driver chose to go home, or was finishing a shift from the day before');
    // 6. Vacation % by years of service
    $vh = ($s['vac'] ?? '') !== '' ? $s['vac'] : $hire;   // the vacation hire date wins, for vacation and the company pension (Rob, 2026-12-28); everything else goes by the normal one
    if ($jr && ($base = (float)$jr['TotalPayments'] - (float)$jr['VacPaid']) > 0 && $amt('VAC_0') !== null) {
        $p = (float)$jr['VacAccrued'] / $base * 100; $paid = number_format($p, 1) . '%';
        if ($vh === '') { $near = false; foreach (['VAC_0', 'VAC_5', 'VAC_8', 'VAC_15'] as $c) if (abs($p - (float)$amt($c)) < 0.15) $near = true;
            $add('Vacation pay', $cl('VAC_0') . ' to ' . $cl('VAC_15'), implode(', ', array_map(function ($c) use ($amt) { return pc_q((float)$amt($c)); }, ['VAC_0', 'VAC_5', 'VAC_8'])) . ' or ' . pc_q((float)$amt('VAC_15')) . '%', $paid, $near ? 'info' : 'check', $hireErr ? 'The hire dates could not be read' : 'Add a hire date on Lists > Drivers to check it'); }
        else {
            $yr = (new DateTime($vh))->diff(new DateTime($pe))->y; $c = $yr >= 15 ? 'VAC_15' : ($yr >= 8 ? 'VAC_8' : ($yr >= 5 ? 'VAC_5' : 'VAC_0')); $w = (float)$amt($c); $dif = $p - $w;
            $yrs = (new DateTime($vh))->diff(new DateTime($ps))->y !== $yr && in_array($yr, [5, 8, 15], true);
            $add('Vacation pay', $cl($c), pc_q($w) . '%', $paid, abs($dif) < 0.15 ? 'ok' : ($yrs ? 'check' : ($dif < 0 ? 'below' : 'above')), $yr . ($yr === 1 ? ' year' : ' years') . ' of service (' . ($vh === $hire ? 'hired ' : 'vacation hire date ') . date('M j, Y', strtotime($vh)) . ')' . ($yrs ? ', reached in this period' : '') . (abs($dif) < 0.15 || $yrs ? '' : '. ' . pc_m(abs($dif) / 100 * $base) . ($dif < 0 ? ' short' : ' more')));
        }
    }
    // 7. Company pension: up to a % of gross. Locals 91 and 938: by hire date and years
    $pc = 'PENSION'; $pn = '';
    if ($l91) { if ($vh !== $hire) $pn = 'By the vacation hire date, ' . date('M j, Y', strtotime($vh)); if ($vh === '') { $pc = 'PENSION_PRE'; $pn = 'The most any driver gets. Add a hire date on Lists > Drivers to check it'; } elseif ($vh < '2007-08-01') $pc = 'PENSION_PRE'; elseif ((new DateTime($vh))->diff(new DateTime($pe))->y < 4) $pc = 'PENSION_NEW'; }
    if ($pen && $jr && (float)$jr['TotalPayments'] > 0 && ($w = $amt($pc)) !== null) { $p = $pen / (float)$jr['TotalPayments'] * 100; $add('Company pension', $cl($pc), 'Up to ' . pc_q($w) . '%', number_format($p, 1) . '%', $p > $w + 0.1 ? 'above' : 'ok', $pn); }
    // 8. Paramedical ($500 due June 1 and December 1) and the signing bonus ($500 once). Both are plain $500 lines, so the workbook's note tells them apart, else the pay date nearest the due date is the paramedical one.
    $left = $bon !== null ? ($bon[$emp] ?? []) : []; $on = function (string $d) { return date('M j, Y', strtotime($d)); }; $paidOn = function (string $d) { return date('Y-m-d', strtotime("$d +" . PC_PAID_AFTER . ' days')); };
    if ($bon !== null && $jr && ($pm = PC_PARAMED[$s['local']] ?? null)) {
        $w = $amt('PARAMED') ?? $pm['amt'];
        for ($y = 2025; $y <= (int)substr($pe, 0, 4); $y++) foreach ($pm['due'] as $md) {
            $due = "$y-$md"; if ($due < '2025-06-01') continue; $best = null; $gap = 0;
            foreach ($left as $i => $x) {
                $d = (strtotime($paidOn($x['pe'])) - strtotime($due)) / 86400; if ($d < -14 || $d > 45) continue;
                $said = preg_match('/para|medic/i', $x['note']); if (!$said && preg_match('/sign|union|hire/i', $x['note'])) continue;
                $g = abs($d) - ($said ? 1000 : 0); if ($best === null || $g < $gap) { $best = $i; $gap = $g; }
            }
            $hit = $best !== null ? $left[$best] : null; if ($best !== null) unset($left[$best]);
            $away = (strtotime($paidOn($pe)) - strtotime($due)) / 86400;   // shown on the pays in the four weeks after it is due
            if ($away < 0 || $away > 27) { if (!$hit || $hit['pe'] !== $pe) continue; }
            $young = $hire !== '' && $due < date('Y-m-d', strtotime("$hire +6 months"));
            $add('Paramedical', $cl('PARAMED') ?: $pm['cl'], pc_m($w) . ' on ' . date('M j', strtotime($due)), $hit ? pc_m(500) : 'Not seen', $hit ? 'ok' : ($young ? 'info' : 'check'),
                $hit ? 'Paid ' . $on($paidOn($hit['pe'])) . ', in the period ending ' . $on($hit['pe']) : ($young ? 'Hired ' . $on($hire) . ': less than six months when it was due' : 'No other $500 line in Paymate around then'));
        }
    }
    // the signing bonus of the 2026 vote: looked for on the pays from its first period on, among the $500 lines since the vote
    if ($bon !== null && $pe >= '2026-11-22' && in_array($emp, PC_VOTED[$s['local']] ?? [], true) && ($w = $amt('SIGNING')) !== null) {
        $g = array_values(array_filter(array_column($left, 'pe'), function ($d) { return $d >= '2026-11-08'; })); $lst = implode(' and ', array_map($on, $g));
        $add('Signing bonus', $cl('SIGNING'), pc_m($w) . ' once', $g ? pc_m($w * count($g)) : 'Not seen', count($g) === 1 ? 'ok' : 'check', $g ? (count($g) > 1 ? 'More than one $500 payment: periods ending ' : 'Paid in the period ending ') . $lst : 'Signed in at the vote. No $500 line in Paymate for it yet. The contract gives no pay date');
    }
    // 9. Safety shoes: $150 toward a pair after a year. Paymate's SafeAllow. The contract does not say how often, so a second one within a year is for a person to look at.
    if ($shoe !== null && $jr && ($w = $amt('SHOES')) !== null) {
        $yr1 = $hire !== '' ? date('Y-m-d', strtotime("$hire +1 year")) : ''; $got = $shoe[$pe] ?? 0.0; $day = function (string $d) { return date('M j, Y', strtotime($d)); };
        $prev = ''; foreach ($shoe as $d => $a) if ($d < $pe) $prev = $d;
        if ($got > 0) {
            $res = $got > $w + 0.005 ? 'above' : ($got < $w - 0.005 ? 'check' : 'ok'); $note = $res === 'check' ? 'Fine if the shoes cost less than ' . pc_m($w) : '';
            if ($yr1 !== '' && $yr1 > $pe) { $res = 'above'; $note = 'Hired ' . $day($hire) . ': starts after a year of employment'; }
            if ($prev !== '' && $prev > date('Y-m-d', strtotime("$pe -350 days"))) { $res = 'check'; $note = 'Also paid ' . pc_m($shoe[$prev]) . ' in the period ending ' . $day($prev); }
            $add('Safety shoes', $cl('SHOES'), 'Up to ' . pc_m($w), pc_m($got), $res, $note);
        } elseif ($yr1 === '' || $yr1 <= $pe) $add('Safety shoes', $cl('SHOES'), 'Up to ' . pc_m($w), 'None this period', 'info', $prev !== '' ? 'Last paid ' . pc_m($shoe[$prev]) . ' in the period ending ' . $day($prev) : 'No safety allowance or boots receipt seen yet');
    }
    // Locals 91 and 938 (42.02): $200 to every full-time employee each June. Paymate's SafeAllow
    if ($shoe !== null && $jr && ($w = $amt('SHOES_JUNE')) !== null) {
        $y = substr($paidOn($pe), 0, 4); $got = $shoe[$pe] ?? 0.0; $pd = $paidOn($pe); $prev = '';
        foreach ($shoe as $d => $a) if ($d < $pe && $paidOn($d) >= "$y-05-15") $prev = $d;
        if ($got > 0) $add('Safety allowance', $cl('SHOES_JUNE'), pc_m($w) . ' each June', pc_m($got), $prev !== '' || $got < $w - 0.005 ? 'check' : ($got > $w + 0.005 ? 'above' : 'ok'), $prev !== '' ? 'Also paid ' . pc_m($shoe[$prev]) . ' in the period ending ' . $on($prev) : '');
        elseif ($pd >= "$y-06-17" && $pd <= "$y-07-14") $add('Safety allowance', $cl('SHOES_JUNE'), pc_m($w) . ' each June', $prev !== '' ? pc_m($shoe[$prev]) : 'Not seen', $prev !== '' ? 'ok' : 'check', $prev !== '' ? 'Paid in the period ending ' . $on($prev) : 'No safety allowance in Paymate yet this June. For full-time employees');
    }
    return $L;
}
