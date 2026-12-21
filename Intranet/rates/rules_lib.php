<?php
/**
 * Customer Rates > contract rules: loading them (dbo.RateFuelProgram / RateFuelStep / RateRuleItem / RateItem lanes, sql/266) and the checks the Contract Audit runs against TMW orders.
 * The checks are plain functions (no database) so they can be tested on their own. Written for PHP 8.2; the SQL is SQL Server 2008 compatible.
 */

/** the rules of one customer: ['program' => row|null, 'steps' => [cents => pct], 'stepNotes' => [cents => note], 'rules' => [row...], 'lanes' => [lane...]] */
function rr_load(PDO $pdo, int $cid): array {
    $out = ['program' => null, 'steps' => [], 'stepNotes' => [], 'rules' => [], 'lanes' => [], 'addons' => [], 'bands' => [], 'error' => ''];
    try {
        $st = $pdo->prepare("SELECT TOP (1) ProgramID, Title, BasePrice, FuelPortion, PriceSource, Timing, AppliesTo, Tolerance, CONVERT(varchar(10), EffectiveDate, 23) AS Eff, CONVERT(varchar(10), ExpiryDate, 23) AS Exp, Body, SourceRef
                             FROM dbo.RateFuelProgram WHERE CustomerID = :c ORDER BY ProgramID");
        $st->execute([':c' => $cid]); $p = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if ($p) {
            $out['program'] = $p;
            $st = $pdo->prepare("SELECT Price, Pct, Notes FROM dbo.RateFuelStep WHERE ProgramID = :p ORDER BY Price"); $st->execute([':p' => (int)$p['ProgramID']]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = (int)round((float)$r['Price'] * 100); $out['steps'][$k] = (float)$r['Pct']; if (!empty($r['Notes'])) $out['stepNotes'][$k] = $r['Notes']; }
            ksort($out['steps']);
        }
        $st = $pdo->prepare("SELECT RuleID, Kind, RuleCode, Title, Charge, ChargeUnit, FreeMinutes, IncrementMinutes, IncrementCharge, MaxHours, Body, MatchWords, AuditMode, SourceRef, SortOrder
                             FROM dbo.RateRuleItem WHERE CustomerID = :c ORDER BY Kind, SortOrder, RuleID");
        $st->execute([':c' => $cid]); $out['rules'] = $st->fetchAll(PDO::FETCH_ASSOC);
        $hasU = false; try { $hasU = (bool)$pdo->query("SELECT COL_LENGTH('dbo.RateItem', 'RateUnit')")->fetchColumn(); } catch (Throwable $e) { }   // sql/291: a rate unit on one lane
        $uExpr = $hasU ? "COALESCE(NULLIF(LTRIM(RTRIM(t.RateUnit)), ''), s.RateUnit)" : "s.RateUnit";
        $hasT = false; try { $hasT = (bool)$pdo->query("SELECT COL_LENGTH('dbo.RateItem', 'TMWConsigneeID')")->fetchColumn(); } catch (Throwable $e) { }
        $st = $pdo->prepare("SELECT t.ItemID, " . ($hasT ? "t.TMWConsigneeID" : "CAST(NULL AS varchar(30)) AS TMWConsigneeID") . ", t.Origin, t.Destination, " . $uExpr . " AS TblUnit, t.ConsigneeName, t.ExtRef, t.AllocTons, t.LaneRole, t.BackupOrigin, t.BackupRate, CONVERT(varchar(10), t.EffectiveDate, 23) AS Eff, CONVERT(varchar(10), t.ExpiryDate, 23) AS Exp
                             FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = :c AND s.Kind = 'LANE' AND t.LaneRole IS NOT NULL ORDER BY t.ScheduleID, t.SortOrder, t.ItemID");
        $st->execute([':c' => $cid]); $lanes = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) { $l['prices'] = []; $lanes[(int)$l['ItemID']] = $l; }
        // the add-on lanes: lane rates on the account that are not part of the awarded agreement (no lane role), a flat rate per load unless the table's rate unit says per ton
        $st = $pdo->prepare("SELECT t.ItemID, t.Origin, t.Destination, s.Title, " . $uExpr . " AS RateUnit, CONVERT(varchar(10), t.EffectiveDate, 23) AS Eff, CONVERT(varchar(10), t.ExpiryDate, 23) AS Exp
                             FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = :c AND s.Kind = 'LANE' AND t.LaneRole IS NULL AND t.Destination IS NOT NULL ORDER BY t.ScheduleID, t.SortOrder, t.ItemID");
        $st->execute([':c' => $cid]); $addons = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) { $l['prices'] = []; $addons[(int)$l['ItemID']] = $l; }
        // the mileage tariffs: rate by distance band (miles from / to), per ton unless the table's rate unit says per load
        $st = $pdo->prepare("SELECT t.ItemID, t.MileFrom, t.MileTo, s.Title, s.RateUnit FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = :c AND s.Kind = 'MILEAGE' ORDER BY t.ScheduleID, t.MileFrom, t.ItemID");
        $st->execute([':c' => $cid]); $bands = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) { $l['prices'] = []; $bands[(int)$l['ItemID']] = $l; }
        if ($lanes || $addons || $bands) {
            $st = $pdo->prepare("SELECT p.ItemID, p.Period, p.Rate, CONVERT(varchar(10), p.EffectiveDate, 23) AS Eff FROM dbo.RatePrice p JOIN dbo.RateItem t ON t.ItemID = p.ItemID JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = :c AND p.Rate IS NOT NULL");
            $st->execute([':c' => $cid]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $id = (int)$r['ItemID']; if (!isset($lanes[$id]) && !isset($addons[$id]) && !isset($bands[$id])) continue;
                $start = preg_match('/^\d{4}$/', $r['Period']) ? $r['Period'] . '-01-01' : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['Period']) ? $r['Period'] : $r['Eff']);
                if ($start) { if (isset($lanes[$id])) $lanes[$id]['prices'][$start] = (float)$r['Rate']; elseif (isset($addons[$id])) $addons[$id]['prices'][$start] = (float)$r['Rate']; else $bands[$id]['prices'][$start] = (float)$r['Rate']; } }
            foreach ($lanes as &$l) ksort($l['prices']); unset($l); foreach ($addons as &$l) ksort($l['prices']); unset($l); foreach ($bands as &$l) ksort($l['prices']); unset($l);
        }
        $out['lanes'] = array_values($lanes); $out['addons'] = array_values($addons); $out['bands'] = array_values($bands);
    } catch (Throwable $e) { $out['error'] = safe_err($e); }
    return $out;
}

// ------------------------------------------------------------------------------------------------ fuel surcharge
/** the contract formula: (price - base) / base x fuel portion, in percent (not rounded) */
function rr_fsc_formula(float $price, float $base, float $portion): float { return $base > 0 ? ($price - $base) / $base * $portion : 0.0; }
/** the surcharge % for an FCA price: the schedule's line for the price to the cent; outside the schedule the formula, rounded to 0.1. Returns [pct, 'table'|'formula']. */
function rr_fsc_pct(array $steps, float $price, float $base, float $portion): array {
    $k = (int)round($price * 100);
    if (isset($steps[$k])) return [(float)$steps[$k], 'table'];
    return [round(rr_fsc_formula($price, $base, $portion), 1), 'formula'];
}
/** the last Thursday of a month ('Y-m') as 'Y-m-d' */
function rr_last_thursday(string $ym): string {
    $t = strtotime(date('Y-m-t', strtotime($ym . '-01'))); $back = ((int)date('N', $t) - 4 + 7) % 7;
    return date('Y-m-d', strtotime('-' . $back . ' days', $t));
}
/** the FCA week in force on a day: [week start 'Y-m-d', price $/L]; the latest week starting on or before the day. Null before the first week. */
function rr_fca_week(array $weeks, string $day): ?array { $pv = null; foreach ($weeks as $w) { if ($w[0] <= $day) $pv = $w; else break; } return $pv; }
/** [[StartDate, price], ...] oldest first, from the fuel import (dbo.FuelPrice, Location 'FCA Weekly') */
function rr_fca_weeks(PDO $pdo): array {
    $o = []; foreach ($pdo->query("SELECT CONVERT(varchar(10), StartDate, 120) AS S, Price FROM dbo.FuelPrice WHERE Location = 'FCA Weekly' ORDER BY StartDate")->fetchAll(PDO::FETCH_ASSOC) as $r) $o[] = [$r['S'], (float)$r['Price']];
    return $o;
}
/**
 * The surcharge the contract gives for an order picked up on $pickup: the surcharge of a month is read from the FCA price issued the last Thursday of the month before.
 * $mode 'cur' = the FCA week that contains that Thursday; 'next' = the week after it (in case the Thursday release is the price for the following week).
 * Returns ['month','thu','week','price','pct','src'] ; price / pct null when there is no FCA price for it.
 */
function rr_order_fsc(array $weeks, array $steps, float $base, float $portion, string $pickup, string $mode = 'cur'): array {
    $ym = substr($pickup, 0, 7); $prev = date('Y-m', strtotime($ym . '-01 -1 month')); $thu = rr_last_thursday($prev);
    $day = $mode === 'next' ? date('Y-m-d', strtotime($thu . ' +4 days')) : $thu;
    $w = rr_fca_week($weeks, $day); $r = ['month' => $ym, 'thu' => $thu, 'week' => $w ? $w[0] : null, 'price' => $w ? $w[1] : null, 'pct' => null, 'src' => null];
    if ($w) { [$r['pct'], $r['src']] = rr_fsc_pct($steps, $w[1], $base, $portion); }
    return $r;
}

/** Amrize's own monthly FCA prices, from the sheet the Amrize Contract Check page uses (rates/amrize-contract/amrize-sheet.php): ['YYYY-MM' of the order month => price in $/L]. Empty when the sheet cannot be read. */
function rr_amrize_months(): array {
    $o = []; try { $f = __DIR__ . '/amrize-contract/amrize-sheet.php'; if (is_file($f)) { $sh = include $f; foreach (($sh['months'] ?? []) as $ym => $v) if (isset($v[0]) && (float)$v[0] > 0) $o[$ym] = (float)$v[0] / 100; } } catch (Throwable $e) { }
    return $o;
}
/**
 * A contract that follows Amrize's ECAN fuel table: 25% x (price - $0.90) / $0.90 on a price per litre worked from the FCA weeks of the month before the pickup.
 * The price is Amrize's own for the month when their sheet has it (so the two accounts always agree); otherwise the average of the FCA weeks that START in the previous month. Same shape as rr_order_fsc.
 */
function rr_order_fsc_avg(array $weeks, float $base, float $portion, string $pickup, array $sheet = []): array {
    $ym = substr($pickup, 0, 7); $prev = date('Y-m', strtotime($ym . '-01 -1 month')); $a = $prev . '-01'; $b = date('Y-m-t', strtotime($a)); $sum = 0.0; $n = 0; $first = null;
    foreach ($weeks as $w) { if ($w[0] >= $a && $w[0] <= $b) { $sum += $w[1]; $n++; if ($first === null) $first = $w[0]; } }
    $r = ['month' => $ym, 'thu' => $a, 'week' => $first, 'price' => null, 'pct' => null, 'src' => null, 'prior' => $prev, 'weeks' => $n];
    if (isset($sheet[$ym])) { $r['price'] = $sheet[$ym]; $r['src'] = 'Amrize sheet'; $r['week'] = $first ?? $a; }
    elseif ($n > 0) { $r['price'] = $sum / $n; $r['src'] = 'average of ' . $n . ' weeks'; }
    if ($r['price'] !== null) $r['pct'] = round(rr_fsc_formula($r['price'], $base, $portion), 2);
    return $r;
}
/** monthly average of one of the FCA surcharge-% series (dbo.FuelPriceFcaDetail, one row per week keyed on its Monday): ['YYYY-MM' => ['w' => weeks, 'p' => average %]]. $col is CanadaTLPct, CanadaHeavyTLPct or CanadaLTLPct. */
function rr_fca_pct_months(PDO $pdo, string $col = 'CanadaTLPct'): array {
    if (!in_array($col, ['CanadaTLPct', 'CanadaHeavyTLPct', 'CanadaLTLPct'], true)) $col = 'CanadaTLPct';
    $o = []; foreach ($pdo->query("SELECT CONVERT(varchar(7), EffectiveDate, 120) AS M, COUNT(*) AS W, AVG(CAST($col AS float)) AS P FROM dbo.FuelPriceFcaDetail WHERE $col IS NOT NULL GROUP BY CONVERT(varchar(7), EffectiveDate, 120)")->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['M']] = ['w' => (int)$r['W'], 'p' => (float)$r['P']];
    return $o;
}
/** a contract that sets the surcharge to a share of the FCA surcharge %: an order picked up in a month gets $sharePct % of the PREVIOUS month's average FCA %. Same shape as rr_order_fsc ('price' is the average FCA %). */
function rr_order_fsc_pct(array $months, float $sharePct, string $pickup): array {
    $ym = substr($pickup, 0, 7); $prev = date('Y-m', strtotime($ym . '-01 -1 month')); $m = $months[$prev] ?? null;
    return ['month' => $ym, 'thu' => $prev . '-01', 'week' => null, 'price' => $m ? $m['p'] : null, 'pct' => $m ? $m['p'] * $sharePct / 100 : null, 'src' => $m ? 'average of ' . $m['w'] . ' weeks' : null, 'prior' => $prev, 'weeks' => $m ? $m['w'] : 0];
}

// ------------------------------------------------------------------------------------------------ holidays
/** Easter Sunday of a year ('Y-m-d'), Gregorian calendar */
function rr_easter(int $y): string {
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $mo = intdiv($h + $l - 7 * $m + 114, 31); $da = (($h + $l - 7 * $m + 114) % 31) + 1;
    return sprintf('%04d-%02d-%02d', $y, $mo, $da);
}
/** the n-th (1-based) weekday ('monday' ...) of a month */
function rr_nth_dow(int $y, int $m, string $dow, int $n): string {
    $names = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth']; return date('Y-m-d', strtotime($names[$n] . ' ' . $dow . ' of ' . date('F', strtotime(sprintf('%04d-%02d-01', $y, $m))) . ' ' . $y));
}
/** the holidays the contract defines for a province ('ON' or 'QC'): [date => name]; any other province has none (Sundays still count) */
function rr_holidays(int $y, string $prov): array {
    $prov = rr_prov($prov); if ($prov === '') return [];
    $easter = rr_easter($y); $day = function ($s, $n) { return date('Y-m-d', strtotime($s . ' ' . ($n >= 0 ? '+' : '') . $n . ' days')); };
    $vic = strtotime($y . '-05-24'); while ((int)date('N', $vic) !== 1) $vic = strtotime('-1 day', $vic);
    $h = [$y . '-01-01' => "New Year's Day", date('Y-m-d', $vic) => 'Victoria Day', $y . '-07-01' => 'Canada Day', rr_nth_dow($y, 9, 'monday', 1) => 'Labour Day', rr_nth_dow($y, 10, 'monday', 2) => 'Thanksgiving',
          $y . '-12-25' => 'Christmas Day', $y . '-12-26' => 'Boxing Day'];
    if ($prov === 'ON') { $h[rr_nth_dow($y, 2, 'monday', 3)] = 'Family Day'; $h[$day($easter, -2)] = 'Good Friday'; $h[rr_nth_dow($y, 8, 'monday', 1)] = 'Civic Holiday'; }
    if ($prov === 'QC') { $h[$day($easter, 1)] = 'Easter Monday'; $h[$y . '-06-24'] = 'St-Jean-Baptiste Day'; }
    ksort($h); return $h;
}
function rr_prov(string $p): string {
    $p = strtoupper(trim($p)); if (in_array($p, ['ON', 'ONT', 'ONTARIO'], true)) return 'ON'; if (in_array($p, ['QC', 'PQ', 'QUE', 'QUEBEC', 'QUÉBEC'], true)) return 'QC'; return '';
}
/** why a delivery day earns the Holiday & Sunday premium: 'Sunday', the holiday's name, or '' */
function rr_premium_day(string $day, string $prov): string {
    $t = strtotime($day); if (!$t) return ''; if ((int)date('N', $t) === 7) return 'Sunday';
    $h = rr_holidays((int)date('Y', $t), $prov); return $h[date('Y-m-d', $t)] ?? '';
}

// ------------------------------------------------------------------------------------------------ TMW charge lines
/** does one of the comma-separated words appear (as a whole word, spaces and hyphens flexible) in the text? */
function rr_words_match(string $text, ?string $words): bool {
    if ($words === null || trim($words) === '') return false; $t = ' ' . strtoupper(preg_replace('/[^A-Za-z0-9]+/', ' ', $text)) . ' ';
    foreach (explode(',', $words) as $w) { $w = trim(strtoupper(preg_replace('/[^A-Za-z0-9]+/', ' ', $w))); if ($w !== '' && strpos($t, ' ' . $w . ' ') !== false) return true; }
    return false;
}
/** the accessorial rule a TMW charge line belongs to (the first rule, in contract order, whose words appear in the charge code or description); null = not in the contract */
function rr_rule_for_line(array $rules, ?string $code, ?string $desc): ?array {
    $txt = trim((string)$code . ' ' . (string)$desc);
    foreach ($rules as $r) { if ($r['Kind'] === 'ACCESSORIAL' && rr_words_match($txt, $r['MatchWords'] ?? '')) return $r; }
    return null;
}
/**
 * Checks one TMW accessorial line against its rule. $line = ['qty' => float|null, 'rate' => float|null, 'amt' => float]; $lh = the order's line haul.
 * Returns a list of ['what' => text, 'diff' => billed less contract in dollars | null]. A positive diff = billed more than the contract allows.
 */
function rr_check_line(array $rule, array $line, float $lh): array {
    $out = []; $amt = (float)$line['amt']; $qty = $line['qty']; $rate = $line['rate']; $c = $rule['Charge'] !== null ? (float)$rule['Charge'] : null; $unit = (string)$rule['ChargeUnit'];
    $fmt = function ($v) { return '$' . number_format((float)$v, 2); };
    if ($unit === 'HOUR' && $c !== null) {
        $incc = $rule['IncrementCharge'] !== null ? (float)$rule['IncrementCharge'] : null; $quarter = $incc !== null && $rate !== null && abs($rate - $incc) < 0.005;   // billed per quarter hour
        if ($quarter) { $hrs = $qty !== null ? $qty / 4 : null; $hourly = $rate * 4; }
        elseif ($rate !== null && $rate > 0) { $hrs = $qty; $hourly = $rate; }
        else { $hrs = $qty; $hourly = ($qty !== null && $qty > 0) ? $amt / $qty : null; }
        if ($hourly !== null && $hrs !== null && $hrs > 0) {
            if ($hourly > $c + 0.005) $out[] = ['what' => 'Hourly rate ' . $fmt($hourly) . ' is above the contract ' . $fmt($c), 'diff' => ($hourly - $c) * $hrs];
            elseif ($hourly < $c - 0.005) $out[] = ['what' => 'Hourly rate ' . $fmt($hourly) . ' is below the contract ' . $fmt($c), 'diff' => ($hourly - $c) * $hrs];
        }
        $max = $rule['MaxHours'] !== null ? (float)$rule['MaxHours'] : null;
        if ($max !== null && $hrs !== null && $hrs > $max + 0.001) $out[] = ['what' => rr_hours($hrs) . ' billed, the contract maximum is ' . rr_hours($max), 'diff' => max(0.0, $amt - $max * $c)];
        if ($hrs !== null && $hrs > 0 && abs($hrs * 4 - round($hrs * 4)) > 0.01) $out[] = ['what' => 'Time is not in quarter-hour steps (' . rr_hours($hrs) . ')', 'diff' => null];
        if ($rate !== null && $qty !== null && abs($amt - $qty * $rate) > 0.05) $out[] = ['what' => 'Amount ' . $fmt($amt) . ' is not quantity x rate (' . $fmt($qty * $rate) . ')', 'diff' => $amt - $qty * $rate];
    } elseif ($unit === 'EACH' && $c !== null) {
        $n = ($qty !== null && $qty > 0) ? $qty : 1.0; $exp = $c * $n;
        if (abs($amt - $exp) > 0.05) $out[] = ['what' => 'Billed ' . $fmt($amt) . ', the contract is ' . $fmt($c) . ($n != 1.0 ? ' x ' . rtrim(rtrim(number_format($n, 2), '0'), '.') : ' per occurrence'), 'diff' => $amt - $exp];
    } elseif ($unit === 'MILE' && $c !== null) {
        if ($rate !== null && $rate > 0) { if (abs($rate - $c) > 0.005) $out[] = ['what' => 'Rate ' . $fmt($rate) . ' per mile, the contract is ' . $fmt($c), 'diff' => ($rate - $c) * ($qty ?? 1.0)]; }
        elseif ($qty !== null && $qty > 0 && abs($amt - $c * $qty) > 0.05) $out[] = ['what' => 'Billed ' . $fmt($amt) . ' for ' . rtrim(rtrim(number_format($qty, 1), '0'), '.') . ' miles, the contract gives ' . $fmt($c * $qty), 'diff' => $amt - $c * $qty];
    } elseif ($unit === 'PCT_RATE' && $c !== null && $lh > 0) {
        $max = $c / 100 * $lh; if ($amt > $max + 1.0) $out[] = ['what' => 'Billed ' . $fmt($amt) . ', more than ' . rtrim(rtrim(number_format($c, 1), '0'), '.') . '% of the order line haul (' . $fmt($max) . ')', 'diff' => $amt - $max];
    }
    return $out;
}

// ------------------------------------------------------------------------------------------------ lanes
function rr_norm(?string $s): string { $s = strtoupper((string)$s); $s = preg_replace('/[^A-Z0-9]+/', ' ', $s); $s = preg_replace(['/\bSAINTE\b/', '/\bSAINT\b/'], ['STE', 'ST'], $s) ?? $s; return trim(preg_replace('/\b(INC|LTD|LIMITED|LIMITE|CO|CORP|THE)\b/', ' ', $s) ?? $s); }   // Saint / Sainte are St / Ste, so SAINT-PIE and St. Pie are the same place
/** does a TMW consignee name look like a lane's plant name: one contains the other, or most of the words are shared */
function rr_name_like(?string $a, ?string $b): bool {
    $x = preg_replace('/\s+/', ' ', rr_norm($a)); $y = preg_replace('/\s+/', ' ', rr_norm($b)); if ($x === '' || $y === '') return false;
    if ($x === $y || strpos($x, $y) !== false || strpos($y, $x) !== false) return true;
    $tx = array_unique(explode(' ', $x)); $ty = array_unique(explode(' ', $y)); $i = count(array_intersect($tx, $ty)); $u = count(array_unique(array_merge($tx, $ty)));
    return $u > 0 && $i / $u >= 0.6;
}
function rr_city_of(?string $place): string { $p = (string)$place; $k = strrpos($p, ','); return rr_norm($k === false ? $p : substr($p, 0, $k)); }
/** a province as TMW writes it (two letters): the old abbreviations and the full names too, so a lane saved as "Laval, PQ" matches a load to "QC" */
function rr_prov_norm(?string $v): string { $v = strtoupper(trim((string)$v)); $m = ['PQ' => 'QC', 'QUE' => 'QC', 'QUEBEC' => 'QC', 'QUÉBEC' => 'QC', 'ONT' => 'ON', 'ONTARIO' => 'ON', 'NF' => 'NL', 'NFLD' => 'NL', 'LB' => 'NL', 'NEWFOUNDLAND' => 'NL', 'NB' => 'NB', 'N.B.' => 'NB', 'NS' => 'NS', 'N.S.' => 'NS', 'PEI' => 'PE', 'MAN' => 'MB', 'SASK' => 'SK', 'ALTA' => 'AB', 'ALB' => 'AB', 'BRITISH COLUMBIA' => 'BC', 'YK' => 'YT']; return $m[$v] ?? $v; }
function rr_prov_of(?string $place): string { $p = (string)$place; $k = strrpos($p, ','); return $k === false ? '' : rr_prov_norm(substr($p, $k + 1)); }
function rr_lane_price(array $lane, string $day): ?float { $pv = null; foreach ($lane['prices'] as $st => $r) { if ($st <= $day) $pv = $r; } if ($pv === null && $lane['prices']) $pv = reset($lane['prices']); return $pv; }
/**
 * The contract rate(s) for a load: which lane it is (the plant's name and city) and which plant it came from (primary or backup rate).
 * Returns ['rates' => [distinct $/ton...], 'how' => 'plant'|'city'|'none', 'plant' => 'primary'|'backup'|'either', 'refs' => [lane item numbers]]
 */
function rr_find_rate(array $lanes, ?string $consignee, ?string $dcity, ?string $dprov, ?string $shipCity, string $day, ?string $cnId = null): array {
    $none = ['rates' => [], 'how' => 'none', 'plant' => '', 'refs' => [], 'hourly' => false];
    $byCity = []; $dc = rr_norm($dcity); $dp = rr_prov_norm($dprov);
    foreach ($lanes as $l) { if ($l['LaneRole'] !== 'PRIMARY') continue; if (rr_city_of($l['Destination']) !== $dc) continue; $lp = rr_prov_of($l['Destination']); if ($dp !== '' && $lp !== '' && $lp !== $dp) continue; $byCity[] = $l; }
    $cid = strtoupper(trim((string)$cnId)); $byId = [];
    if ($cid !== '') foreach ($lanes as $l) { if ($l['LaneRole'] === 'PRIMARY' && strtoupper(trim((string)($l['TMWConsigneeID'] ?? ''))) === $cid) $byId[] = $l; }
    if (!$byCity && !$byId) return $none;
    $named = array_values(array_filter($byCity, function ($l) use ($consignee) { return rr_name_like($consignee, $l['ConsigneeName']); }));
    $cand = $byId ?: ($named ?: $byCity); $how = $byId ? 'tmw' : ($named ? 'plant' : 'city');
    $sc = rr_norm($shipCity); $rates = []; $refs = []; $plant = '';
    foreach ($cand as $l) {
        $pc = rr_city_of($l['Origin']); $bo = (string)($l['BackupOrigin'] ?? ''); $bc = rr_city_of($bo); $hasB = $l['BackupRate'] !== null && $l['BackupRate'] !== '';
        $p1 = rr_lane_price($l, $day); $p2 = $hasB ? (float)$l['BackupRate'] : null;
        if ($sc !== '' && $sc === $pc) { $use = [$p1]; $plant = $plant === '' || $plant === 'primary' ? 'primary' : 'either'; }
        elseif ($hasB && $sc !== '' && ($sc === $bc || strpos(rr_norm($bo), 'BACKUP') === 0)) { $use = [$p2]; $plant = $plant === '' || $plant === 'backup' ? 'backup' : 'either'; }
        else { $use = [$p1, $p2]; $plant = 'either'; }
        foreach ($use as $v) if ($v !== null) $rates[] = round($v, 4);
        $refs[] = $l['ExtRef'];
    }
    $rates = array_values(array_unique($rates)); sort($rates);
    $hourly = false; foreach ($cand as $l) if (rr_unit_of($l['TblUnit'] ?? '') === 'hour') $hourly = true;
    return ['rates' => $rates, 'how' => $rates ? $how : 'none', 'plant' => $plant, 'refs' => $refs, 'hourly' => $hourly];
}

/** a street address reduced to comparable words: abbreviations spelled out, ordinals and punctuation dropped */
function rr_street_norm(?string $s): string {
    $s = strtoupper((string)$s); $s = preg_replace('/(\d)(ST|ND|RD|TH)\b/', '$1', $s); $s = preg_replace('/[^A-Z0-9]+/', ' ', $s);
    $m = ['DR' => 'DRIVE', 'RD' => 'ROAD', 'AVE' => 'AVENUE', 'AV' => 'AVENUE', 'BLVD' => 'BOULEVARD', 'ST' => 'STREET', 'CRES' => 'CRESCENT', 'CT' => 'COURT', 'HWY' => 'HIGHWAY', 'PKWY' => 'PARKWAY', 'LN' => 'LANE', 'CIR' => 'CIRCLE', 'N' => 'NORTH', 'S' => 'SOUTH', 'E' => 'EAST', 'W' => 'WEST', 'UNIT' => '', 'SUITE' => ''];
    $w = []; foreach (explode(' ', trim($s)) as $t) { if ($t === '') continue; $w[] = $m[$t] ?? $t; } return trim(implode(' ', array_filter($w, 'strlen')));
}
/** how well a TMW consignee (Name, Street, City, Prov) fits a lane (ConsigneeName, Destination, street): 0..1, 0 when the city differs */
function rr_match_score(string $laneName, string $laneStreet, string $laneDest, array $c): array {
    $cityOk = rr_city_of($laneDest) === rr_norm($c['City'] ?? ''); $lp = rr_prov_of($laneDest); $cp = strtoupper(trim((string)($c['Prov'] ?? '')));
    if (!$cityOk || ($lp !== '' && $cp !== '' && $lp !== $cp)) return ['score' => 0.0, 'name' => 0.0, 'street' => 0.0];
    $x = preg_replace('/\s+/', ' ', rr_norm($laneName)); $y = preg_replace('/\s+/', ' ', rr_norm($c['Name'] ?? ''));
    $tx = array_unique(array_filter(explode(' ', $x), 'strlen')); $ty = array_unique(array_filter(explode(' ', $y), 'strlen')); $u = count(array_unique(array_merge($tx, $ty)));
    $name = $u ? count(array_intersect($tx, $ty)) / $u : 0.0; if ($x !== '' && $y !== '' && ($x === $y || strpos($x, $y) !== false || strpos($y, $x) !== false)) $name = max($name, 0.9); if ($x === $y && $x !== '') $name = 1.0;
    $street = -1.0; $ls = rr_street_norm($laneStreet); $cs = rr_street_norm($c['Street'] ?? '');
    if ($ls !== '' && $cs !== '') { $a = explode(' ', $ls); $b = explode(' ', $cs); $numOk = is_numeric($a[0]) && $a[0] === $b[0];
        $wa = array_slice($a, is_numeric($a[0]) ? 1 : 0); $wb = array_slice($b, is_numeric($b[0]) ? 1 : 0); $uw = count(array_unique(array_merge($wa, $wb))); $ov = $uw ? count(array_intersect($wa, $wb)) / $uw : 0;
        $street = ($numOk ? 0.5 : 0.0) + 0.5 * $ov; if ($ls === $cs) $street = 1.0; }
    $score = $street < 0 ? $name * 0.9 : 0.5 * $name + 0.5 * $street; if ($street >= 0.9) $score = max($score, 0.85);
    return ['score' => round($score, 3), 'name' => round($name, 3), 'street' => round($street, 3)];
}

/** minutes as "2 h 05 m" */
/** hours (a decimal such as 5.49) as hours and minutes: "5 h 29 m", "5 h", "45 m" */
function rr_hours($h): string { $m = (int)round((float)$h * 60); $hh = intdiv($m, 60); $mm = $m % 60; return $hh === 0 ? $mm . ' m' : ($mm === 0 ? $hh . ' h' : $hh . ' h ' . $mm . ' m'); }
function rr_hm($m): string { $m = (int)round((float)$m); return intdiv($m, 60) . ' h ' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT) . ' m'; }
/**
 * Detention owed under a contract rule (free minutes, increment minutes and charge, maximum hours): $arr / $dep = the on-site times ("Y-m-d H:i:s"); $appt = the appointment, for unloading, when the time runs from
 * the appointment unless the truck arrived later. Returns null when a time is missing or the departure is before the arrival, else
 * ['min' => minutes counted, 'over' => minutes past the free time (capped at the maximum), 'amt' => dollars owed, 'start' => the time counted from, 'fromAppt' => counted from the appointment].
 */
function rr_detention(array $rule, ?string $arr, ?string $dep, ?string $appt = null): ?array {
    $a = $arr ? strtotime($arr) : false; $b = $dep ? strtotime($dep) : false; if ($a === false || $b === false || $b < $a) return null;
    $ap = $appt ? strtotime($appt) : false; $from = ($ap !== false && $ap > $a) ? $ap : $a; if ($b < $from) $from = $b;
    $min = (int)floor(($b - $from) / 60); $free = (int)($rule['FreeMinutes'] ?? 0); $inc = (int)($rule['IncrementMinutes'] ?? 15); if ($inc < 1) $inc = 15;
    $incc = $rule['IncrementCharge'] !== null ? (float)$rule['IncrementCharge'] : ($rule['Charge'] !== null ? (float)$rule['Charge'] * $inc / 60 : 0.0);
    $over = max(0, $min - $free); $cap = $rule['MaxHours'] !== null ? (int)round((float)$rule['MaxHours'] * 60) : 0; if ($cap > 0 && $over > $cap) $over = $cap;
    return ['min' => $min, 'over' => $over, 'amt' => round(ceil($over / $inc) * $incc, 2), 'start' => date('Y-m-d H:i:s', $from), 'fromAppt' => ($ap !== false && $ap > $a)];
}

/**
 * The add-on lane for a load (a lane rate outside the awarded agreement): the destination city (and state / province when both have one), from the pickup city. Returns
 * ['rate' => float|null, 'unit' => 'load'|'ton', 'lane' => the lane, 'originMiss' => true when the destination is on file but not from this pickup city, 'from' => the pickup cities on file].
 */
/** the mileage-tariff band for a load: miles rounded up to a whole mile, the band whose From..To holds it (To empty = no upper limit). A table titled "... Ex <origin>" only applies to loads from that origin. Returns ['rate','unit' ('ton'|'load'|'auto'),'band'] or null */
function rr_find_band(array $bands, ?float $miles, ?string $shipCity, string $day): ?array {
    if ($miles === null || $miles <= 0) return null; $m = (int)ceil($miles - 0.0001); $sc = rr_norm($shipCity);
    foreach ($bands as $b) {
        if ($b['MileFrom'] === null || $m < (int)$b['MileFrom'] || ($b['MileTo'] !== null && $m > (int)$b['MileTo'])) continue;
        if (preg_match('/\bEx\s+(.+)$/i', (string)$b['Title'], $mm)) { $ex = rr_norm($mm[1]); if ($ex !== '' && $sc !== '' && strpos($sc, $ex) === false && strpos($ex, $sc) === false) continue; }
        $p = rr_lane_price($b, $day); if ($p === null) continue;
        return ['rate' => $p, 'unit' => stripos((string)$b['RateUnit'], 'ton') !== false ? 'ton' : (preg_match('/load|trip|flat|haul/i', (string)$b['RateUnit']) ? 'load' : 'auto'), 'band' => $b];
    }
    return null;
}
/** the rate unit a rate table's title / unit text means: 'ton', 'hour', 'load' (per load / trip / flat), or 'auto' when it does not say */
function rr_unit_of(?string $u): string { $u = (string)$u; return stripos($u, 'ton') !== false ? 'ton' : (preg_match('/\bhour|\bhr\b|hourly|per hr/i', $u) ? 'hour' : (preg_match('/load|trip|flat|haul/i', $u) ? 'load' : 'auto')); }
function rr_find_addon(array $addons, ?string $dcity, ?string $dprov, ?string $shipCity, string $day): array {
    $none = ['rate' => null, 'unit' => 'load', 'lane' => null, 'originMiss' => false, 'from' => []]; $dc = rr_norm($dcity); $dp = rr_prov_norm($dprov); $sc = rr_norm($shipCity); $byDest = [];
    foreach ($addons as $l) { if (rr_city_of($l['Destination']) !== $dc) continue; $lp = rr_prov_of($l['Destination']); if ($dp !== '' && $lp !== '' && $lp !== $dp) continue;
        if ((!empty($l['Eff']) && $day < $l['Eff']) || (!empty($l['Exp']) && $day > $l['Exp'])) continue;   // a lane row only applies between its Effective and Expires dates (an old row of the same lane has an older rate)
        $byDest[] = $l; }
    if (!$byDest) return $none;
    foreach ($byDest as $l) { $oc = rr_norm((string)$l['Origin']); if ($oc === '' || $sc === '' || $oc === $sc || strpos($sc, $oc) === 0 || strpos($oc, $sc) === 0) { $p = rr_lane_price($l, $day); if ($p !== null) return ['rate' => $p, 'unit' => rr_unit_of($l['RateUnit']), 'lane' => $l, 'originMiss' => false, 'from' => []]; } }
    $none['originMiss'] = true; $none['from'] = array_values(array_unique(array_map(function ($l) { return trim((string)$l['Origin']); }, $byDest))); return $none;
}

/**
 * The checks an account's AGREEMENT TERMS give the audit, read from the wording of the clauses (for accounts with no formal contract loaded):
 * loading / unloading detention (free time + $ per hour + $ per quarter / half hour), Saturday and Sunday / holiday premiums (% of line haul), minimum tons, minimum hours.
 * Returns a list of ['code', 'clause' (0-based), 'row' => a RateRuleItem-shaped rule, 'text' => one line saying what was understood]. $words = [code => the TMW charge words].
 */
function rr_terms_rules(array $terms, array $words = [], array $skipTitles = []): array {
    $out = []; $num = function ($v) { return (float)str_replace(',', '', (string)$v); };
    $mk = function (string $code, string $title, ?float $charge, string $unit, ?int $free, ?int $inc, ?float $incc, int $clause, string $text, array $x = []) use (&$out, $words) {
        $ref = in_array($code, ['MIN_TONS', 'MIN_HOURS'], true);   // the minimums are read by code, not matched to a billed charge line
        $out[$code] = ['code' => $code, 'clause' => $clause, 'text' => $text, 'row' => ['RuleID' => -(count($out) + 1), 'Kind' => $ref ? 'BUSINESS' : 'ACCESSORIAL', 'RuleCode' => $code, 'Title' => $title, 'Charge' => $charge, 'ChargeUnit' => $unit, 'FreeMinutes' => $free,
            'IncrementMinutes' => $inc, 'IncrementCharge' => $incc, 'MaxHours' => null, 'Body' => $text, 'MatchWords' => in_array($code, ['LOAD_DET', 'UNLOAD_DET', 'HOLSUN'], true) ? ($words[$code] ?? null) : null, 'AuditMode' => $ref ? 'REFERENCE' : 'AUTO',
            'SourceRef' => 'Agreement terms, clause ' . ($clause + 1) . ' (read automatically)', 'Derived' => true, 'SortOrder' => 9000 + count($out)] + []];
        if ($x) $out[$code]['row'] = array_merge($out[$code]['row'], $x);
    };
    // the rate and the quarter-hour step may sit in a different clause from the free time
    $rate = null; $rateAt = null; $incc = null; $inc = null;
    foreach ($terms as $i => $t) {
        if ($rate === null && preg_match('/\$\s*([\d,]+(?:\.\d+)?)[^$]*?\bper\s+hour\b/i', $t, $m)) { $rate = $num($m[1]); $rateAt = $i; }
        if ($incc === null && preg_match('/\$\s*([\d,]+(?:\.\d+)?)[^$]*?\bper\s+(quarter|half)[\s-]*hour\b/i', $t, $m)) { $incc = $num($m[1]); $inc = strtolower($m[2]) === 'quarter' ? 15 : 30; }
    }
    foreach ($terms as $i => $t) {
        foreach (['unloading' => 'UNLOAD_DET', 'loading' => 'LOAD_DET'] as $w => $code) {
            if (isset($out[$code]) || $rate === null || !preg_match('/free/i', $t)) continue;
            if (preg_match('/(?:\((\d+(?:\.\d+)?)\)|(?<![\d.])(\d+(?:\.\d+)?))\s*(?:hours?|hrs?)\b[^()$]*?(?<!un)\b' . $w . '\b/i', $t, $m) || preg_match('/(?<!un)\b' . $w . '\b[^()$]*?(?:\((\d+(?:\.\d+)?)\)|(?<![\d.])(\d+(?:\.\d+)?))\s*(?:hours?|hrs?)\s+free/i', $t, $m)) {
                $fh = (float)($m[1] !== '' ? $m[1] : $m[2]); $free = (int)round($fh * 60);
                $shr = (bool)preg_match('/\b(combined|in total|total of|shared|together|aggregate)\b/i', $t) && preg_match('/\bunloading\b/i', $t) && preg_match('/(?<!un)\bloading\b/i', $t);   // one free time for the loading and the unloading together
                $mk($code, $code === 'LOAD_DET' ? 'Loading detention' : 'Unloading detention', $rate, 'HOUR', $free, $inc ?? 15, $incc, $i, ucfirst($w) . ' detention: ' . rr_hours($fh) . ' free' . ($shr ? ' (one free time shared by loading and unloading)' : '') . ', $' . rtrim(rtrim(number_format($rate, 2), '0'), '.') . ' per hour' . ($incc !== null ? ', billed in ' . ($inc ?? 15) . ' minute steps ($' . number_format($incc, 2) . ')' : ''),
                    $shr ? ['Shared' => true, 'MatchWords' => implode(', ', array_unique(array_filter(array_map('trim', explode(',', ($words[$code] ?? '') . ', WAIT, WAITING, DEMURRAGE')))))] : ['Shared' => false]);   // one shared free time is billed as a single waiting-time line (TMW code WAIT)
            }
        }
        // a flat charge: "Cancellation Charge: $500.00 (only if ...)", "Drop Charge (...): $300.00 per day". The TMW wording is guessed from the clause's name (and a few usual synonyms)
        if (preg_match('/^\s*([A-Za-z][^:$%(]{2,60}?)\s*(?:\([^)]*\))?\s*[:\x{2013}-]\s*\$\s*([\d,]+(?:\.\d+)?)(.*)$/su', $t, $m) && preg_match('/\b(charge|fee|fine|penalty|surcharge)s?\s*$/i', trim($m[1])) && !preg_match('/fuel|payment|accessorial|demurrage|detention|minimum|premium|free/i', $m[1]) && !preg_match('/^\s*(?:cad|canadian)?\s*per\s+(?:hour|quarter|half)/i', $m[3]) && !isset($out['AGT' . ($i + 1)])) {
            $lab = trim(preg_replace('/\s+/', ' ', $m[1])); $amt = $num($m[2]); $noun = trim(preg_replace('/\b(charge|fee|fine|penalty|surcharge)s?\b/i', '', $lab)); $skip = false;
            foreach ($skipTitles as $st0) if ($noun !== '' && stripos($st0, $noun) !== false) $skip = true;
            if (!$skip && $amt > 0) {
                $syn = ['cancellation' => 'CANCELLED, CANCELED, CANCEL, TONU', 'cancel' => 'CANCELLED, CANCELED, CANCELLATION, TONU', 'drop' => 'DROPPED, DROP FEE', 'layover' => 'LAYOVER, LAY OVER', 'tarp' => 'TARP, TARPING', 'storage' => 'STORAGE', 'redelivery' => 'REDELIVERY, RE DELIVERY']; $w2 = [strtoupper($lab)]; if ($noun !== '') { $w2[] = strtoupper($noun); if (isset($syn[strtolower($noun)])) $w2[] = $syn[strtolower($noun)]; }
                $per = preg_match('/^\s*(?:cad|canadian)?\s*per\s+(day|week|stop|load|occurrence|hour)/i', $m[3], $pm) ? strtolower($pm[1]) : 'time';
                $mk('AGT' . ($i + 1), $lab, $amt, 'EACH', null, null, null, $i, $lab . ': $' . number_format($amt, 2) . ' ' . ($per === 'time' ? 'each time' : 'per ' . $per) . ', matched to TMW lines worded ' . implode(' / ', array_slice(array_map('ucfirst', array_map('strtolower', preg_split('/,\s*/', implode(', ', $w2)))), 0, 4)), ['MatchWords' => implode(', ', $w2)]);
            }
        }
        if (!isset($out['SATURDAY']) && preg_match('/(\d+(?:\.\d+)?)\s*%[^%]*?\bSaturdays?\b/i', $t, $m) && (float)$m[1] > 0 && (float)$m[1] <= 100) $mk('SATURDAY', 'Saturday premium', (float)$m[1], 'PCT_RATE', null, null, null, $i, 'Saturday premium: ' . $m[1] . '% of the line haul');
        if (!isset($out['HOLSUN']) && preg_match('/(\d+(?:\.\d+)?)\s*%[^%]*?\b(?:Sundays?|holidays?)\b/i', $t, $m) && (float)$m[1] > 0 && (float)$m[1] <= 100) $mk('HOLSUN', 'Sunday and holiday premium', (float)$m[1], 'PCT_RATE', null, null, null, $i, 'Sunday / holiday premium: ' . $m[1] . '% of the line haul');
        if (!isset($out['MIN_TONS']) && preg_match('/minimum\s+(?:tonnage|weight)[^.\d]{0,60}?(\d+(?:\.\d+)?)\s*(?:metric\s+)?(?:tons?|tonnes?)\b/i', $t, $m) && (float)$m[1] > 0) $mk('MIN_TONS', 'Minimum tonnage', (float)$m[1], 'TON', null, null, null, $i, 'Minimum ' . rtrim(rtrim(number_format((float)$m[1], 2), '0'), '.') . ' tons charged per load');
        if (!isset($out['MIN_HOURS']) && preg_match('/minimum[^.\d]{0,40}?(\d+(?:\.\d+)?)\s*(?:hours?|hrs?)\b/i', $t, $m) && (float)$m[1] > 0 && (float)$m[1] <= 24) $mk('MIN_HOURS', 'Minimum hours', (float)$m[1], 'HOUR', null, 15, null, $i, 'Minimum ' . rr_hours((float)$m[1]) . ' on an hourly lane, billed in 15 minute blocks');
    }
    return array_values($out);
}
/** the TMW charge words the other accounts use for detention / Sunday-holiday premiums (the most common set per code) */
function rr_common_words(PDO $pdo): array {
    $w = []; try { foreach ($pdo->query("SELECT RuleCode, MatchWords, COUNT(*) AS N FROM dbo.RateRuleItem WHERE Kind = 'ACCESSORIAL' AND RuleCode IN ('LOAD_DET', 'UNLOAD_DET', 'HOLSUN') AND MatchWords IS NOT NULL AND LTRIM(RTRIM(MatchWords)) <> '' GROUP BY RuleCode, MatchWords ORDER BY COUNT(*) DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($w[$r['RuleCode']])) $w[$r['RuleCode']] = trim((string)$r['MatchWords']); } catch (Throwable $e) { }
    return $w;
}
/** the account's terms as plain texts, in clause order */
function rr_term_texts(PDO $pdo, int $cid): array {
    try { $q = $pdo->prepare("SELECT TermText FROM dbo.RateTerm WHERE CustomerID = :c ORDER BY SortOrder, TermID"); $q->execute([':c' => $cid]); return array_map(function ($v) { return trim((string)$v); }, $q->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { return []; }
}
