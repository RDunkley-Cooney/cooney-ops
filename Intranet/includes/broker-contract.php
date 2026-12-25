<?php
/**
 * Broker (owner-operator) pay against the union contract's independent contractor terms (dbo.UnionContractRate, Part 'Broker').
 * Used by Payroll > Broker Pay. Read only. Same result words as pay-contract.php, seen from the broker's side:
 * ok | below (the broker got less, or was charged more, than the contract) | above (the reverse) | check (a person has to look) | info.
 * The local comes from the "Local 879" side note on the unit's sheet (BrokerPaySettlement.UnionLocal, imports/broker-pay/04).
 * The load pay (Gross) is the order's tonnes in TMW, 35 at least, times the contract's rate for its billed miles on the delivery date.
 * Not checked: point to point and by-the-mile pay, waiting time, weekend pay and leave of absence costs.
 */
require_once __DIR__ . '/pay-contract.php';
// Emp IDs of the brokers owed the $500 signing bonus once: they signed in at the Local 879 vote on November 8, 2026 (units 865, 868, 871).
const BC_VOTED = ['879' => ['1331', '1484', '1485']];

/**
 * [SettlementID => ['local', 'cid', 'term', 'lines' => [[rule, clause, contract, paid, result, note], ...], 'n' => [result => count], 'loads' => [the loads that differ]]]
 * for the sheets of a local we hold broker rates for. Null when the contract tables or the UnionLocal column are not there yet.
 */
function broker_contract_checks(PDO $pdo, string $from, string $to, ?int $sid = null): ?array {
    try {
        $cons = $pdo->query("SELECT ContractID, LTRIM(RTRIM(LocalNo)) AS L, CONVERT(varchar(10), EffectiveDate, 23) AS F, CONVERT(varchar(10), ExpiryDate, 23) AS X FROM dbo.UnionContract ORDER BY EffectiveDate DESC")->fetchAll(PDO::FETCH_ASSOC);
        $rates = [];
        foreach ($pdo->query("SELECT ContractID, RateCode, CONVERT(varchar(10), EffectiveDate, 23) AS E, Amount, ClauseNo FROM dbo.UnionContractRate WHERE Part = 'Broker' AND RateCode <> 'LOAD'")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $rates[(int)$r['ContractID']][trim($r['RateCode'])][] = ['eff' => (string)$r['E'], 'amt' => (float)$r['Amount'], 'cl' => trim((string)$r['ClauseNo'])];
        $starts = []; foreach ($rates as $cid => $R) { $f = array_filter(array_column($R['INS'] ?? [], 'eff')); if ($f) $starts[$cid] = min($f); }
        if (!$starts) return [];
        // every sheet of these units since the first broker rate started: the fund and the bonus are followed from one pay to the next
        $st = $pdo->prepare("SELECT SettlementID, LTRIM(RTRIM(Unit)) AS Unit, LTRIM(RTRIM(EmpID)) AS Emp, LTRIM(RTRIM(UnionLocal)) AS L, CONVERT(varchar(10), PayPeriodEnd, 23) AS PE, TotalEarnings, OtherEarnings, NetPay,
                FuelYardLitres, FuelRoadLitres, DEFLitres, FuelYardPrice, FuelRoadPrice, DEFPrice
            FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd >= CAST(:f AS date) AND UnionLocal IS NOT NULL ORDER BY PayPeriodEnd, SettlementID");
        $st->execute([':f' => min($starts)]);
    } catch (Throwable $e) { return null; }
    $all = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) foreach ($cons as $c) if ($c['L'] === (string)$s['L'] && isset($starts[(int)$c['ContractID']]) && $s['PE'] >= $starts[(int)$c['ContractID']]) {
        $s['cid'] = (int)$c['ContractID']; $s['term'] = substr((string)$c['F'], 0, 4) . ' to ' . substr((string)$c['X'], 0, 4); $all[(int)$s['SettlementID']] = $s; break;
    }
    $want = array_filter($all, function ($s) use ($from, $to, $sid) { return $sid ? (int)$s['SettlementID'] === $sid : $s['PE'] >= $from && $s['PE'] <= $to; });
    if (!$want) return [];
    $ids = implode(',', array_keys($all));
    $gone = []; try { foreach ($pdo->query("SELECT ItemID FROM dbo.BrokerPayItemCarried")->fetchAll(PDO::FETCH_ASSOC) as $r) $gone[(int)$r['ItemID']] = 1; } catch (Throwable $e) {}   // marked "Carried forward": not taken on that pay (sql/237)
    $items = []; foreach ($pdo->query("SELECT ItemID, SettlementID, ItemType, Item, Amount, HST FROM dbo.BrokerPayItem WHERE SettlementID IN ($ids)")->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($gone[(int)$r['ItemID']])) $items[(int)$r['SettlementID']][] = $r;
    $sum = []; $zero = [];
    foreach ($pdo->query("SELECT SettlementID, OrderNumber, Gross, Total FROM dbo.BrokerPayLine WHERE SettlementID IN (" . implode(',', array_keys($want)) . ")")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $i = (int)$r['SettlementID']; $sum[$i] = ($sum[$i] ?? 0) + (float)$r['Total'];
        if ((float)$r['Gross'] > 0 && (float)$r['Total'] == 0.0) $zero[$i][] = trim((string)$r['OrderNumber']) . ' (' . pc_m((float)$r['Gross']) . ')';
    }
    foreach ($all as $id => &$s) {   // the fund and the signing bonus on each sheet
        $s['earn'] = round((float)$s['TotalEarnings'] - (float)$s['OtherEarnings'], 2); $s['idle'] = (float)$s['TotalEarnings'] == 0.0 && (float)$s['NetPay'] == 0.0;   // nothing paid: deductions listed are only a note for the next pay
        $s['fund'] = $s['fundHst'] = 0.0; $s['ins'] = null; $s['bonus'] = 0;
        foreach ($items[$id] ?? [] as $it) {
            $n = (string)$it['Item']; $a = (float)$it['Amount'];
            if ($it['ItemType'] === 'Deduction') {
                if (!$s['idle'] && preg_match('/safety\s*fund/i', $n)) { $s['fund'] += $a; $s['fundHst'] += (float)$it['HST']; }
                if (preg_match('/^\s*ins\b.*%/i', $n)) $s['ins'] = ($s['ins'] ?? 0) + $a;
            } elseif (preg_match('/misc|sign|bonus/i', $n) && abs($a - 500) < 0.005) $s['bonus']++;
        }
    } unset($s);
    $loads = bc_load_checks($pdo, array_intersect_key($all, $want));
    $out = [];
    foreach ($want as $id => $x) {
        $s = $all[$id]; $R = $rates[$s['cid']]; $pe = $s['PE']; $L = [];
        $r = function (string $c) use ($R, $pe) { return pc_rate($R, $c, $pe); };
        $add = function (string $rule, array $rt, string $con, string $paid, string $res, string $note = '') use (&$L) { $L[] = [$rule, $rt['cl'], $con, $paid, $res, $note]; };
        // 1. The loads and hours paid, against the earnings on the sheet
        if ($s['earn'] > 0 && ($ld = $r('MIN_TONNES') ?? $r('INS'))) {
            $d = round($s['earn'] - ($sum[$id] ?? 0), 2);
            if (abs($d) > 1) $add('Loads add up', $ld, pc_m($sum[$id] ?? 0) . ' in the payment lines', pc_m($s['earn']) . ' in the earnings', 'check', pc_m(abs($d)) . ($d > 0 ? ' more' : ' less') . ' paid than the payment lines total' . (!empty($zero[$id]) ? '. Order ' . implode(', ', $zero[$id]) . ' has a Gross but a Total of $0' : ''));
        }
        // The rate per tonne by miles, load by load
        $lc = $loads[$id] ?? null;
        if ($lc && $lc['n'] && ($mt = $r('MIN_TONNES'))) {
            $by = []; $why = [];
            foreach ($lc['diff'] as $f) { $by[$f['res']] = 1; $g = $f['why']; if (!isset($why[$g])) $why[$g] = [0, 0.0]; $why[$g][0]++; $why[$g][1] += (float)$f['off']; }
            $t = []; foreach ($why as $g => $v) $t[] = $v[0] . ' ' . $g . (abs($v[1]) >= 0.005 ? ' (' . pc_m(abs($v[1])) . ($v[1] < 0 ? ' less' : ' more') . ' than the contract)' : '');
            $add('Load pay', ['cl' => $lc['cl'] ?: $mt['cl']], 'Tonnes (' . pc_q($mt['amt']) . ' at least) x the rate for the miles', $lc['ok'] . ' of ' . $lc['n'] . ' loads match', isset($by['below']) ? 'below' : (isset($by['check']) ? 'check' : (isset($by['above']) ? 'above' : 'ok')), $t ? implode('. ', $t) . '. Listed below' : '');
        }
        // 2. Insurance: a percentage of the load, hourly and weekend pay
        if ($i = $r('INS')) {
            $pay = function (float $p) use ($s) { return round($s['earn'] * $p / 100, 2); }; $acc = $r('INS_ACC'); $con = pc_q($i['amt']) . '% = ' . pc_m($pay($i['amt']));
            if ($s['earn'] <= 0) { if ($s['ins']) $add('Insurance', $i, 'None: no work', pc_m($s['ins']), 'check'); }
            elseif ($s['ins'] === null) $add('Insurance', $i, $con, 'Not deducted', 'check', 'No insurance percentage on this sheet');
            else {
                $g = $s['ins'] / $s['earn'] * 100; $off = round($s['ins'] - $pay($i['amt']), 2); $res = 'ok'; $note = '';
                if (abs($off) > 0.02) {
                    if ($acc && abs($s['ins'] - $pay($acc['amt'])) <= 0.02) { $res = 'check'; $note = 'The rate after a preventable accident. ' . pc_m($off) . ' more than at ' . pc_q($i['amt']) . '%'; }
                    else { $res = $off > 0 ? 'below' : 'above'; $note = pc_m(abs($off)) . ($off > 0 ? ' too much deducted' : ' less deducted than the contract'); }
                }
                $add('Insurance', $i, $con, pc_q($g) . '% = ' . pc_m($s['ins']), $res, $note);
            }
        }
        // 3. Safety fund: an amount every pay period. A period without work is caught up on the next pay.
        if ($f = $r('FUND')) {
            $due = $had = 0.0; $n = 0; $open = [];
            foreach ($all as $o) if ($o['Unit'] === $s['Unit'] && $o['cid'] === $s['cid'] && $o['PE'] <= $pe) {
                $amt = pc_rate($R, 'FUND', $o['PE'])['amt'] ?? 0; $due += $amt; if ($o['PE'] < $pe) { $had += $o['fund']; if ($due - $had > 0.005) $open[] = pc_d($o['PE']); }
            }
            $left = round($due - $had, 2); $off = round($s['fund'] - $left, 2); $res = 'ok'; $note = $left > $f['amt'] + 0.005 && $s['fund'] > $f['amt'] + 0.005 && $open ? 'This pay and the one ending ' . implode(', ', $open) : '';
            if ($s['idle']) { $res = 'info'; $note = 'Nothing was paid this period, so it comes off the next pay'; }
            elseif (abs($off) > 0.005) { $res = $off > 0 ? 'below' : 'check'; $note = $off > 0 ? pc_m($off) . ' too much deducted' : pc_m(-$off) . ' still to come off' . ($open ? ', counting the pay ending ' . implode(', ', $open) : ''); }
            if ($s['fundHst'] > 0.005) { if ($res === 'ok') $res = 'check'; $note .= ($note !== '' ? '. ' : '') . pc_m($s['fundHst']) . ' HST was added. The contract gives the amount with no mention of HST'; }
            $add('Safety fund', $f, pc_m($left), $s['idle'] ? 'Not deducted' : pc_m($s['fund']) . ($s['fundHst'] > 0.005 ? ' + ' . pc_m($s['fundHst']) . ' HST' : ''), $res, $note);
        }
        // 4. Fuel and DEF price per litre
        foreach ([['Fuel, yard', 'FUEL_YARD', 'FuelYard'], ['Fuel, cardlock', 'FUEL_ROAD', 'FuelRoad'], ['DEF', 'FUEL_DEF', 'DEF']] as [$t, $code, $col]) {
            $q = (float)$s[$col . 'Litres']; $c = $r($code); if (!$c || $q <= 0) continue;
            if ($s[$col . 'Price'] === null) { $add($t, $c, pc_r($c['amt']) . ' a litre', pc_q($q) . ' L', 'check', 'No price on the sheet'); continue; }
            $p = (float)$s[$col . 'Price']; $off = round(($p - $c['amt']) * $q, 2);
            $add($t, $c, pc_r($c['amt']) . ' a litre', pc_r($p) . ' x ' . pc_q($q) . ' L', abs($p - $c['amt']) < 0.00005 ? 'ok' : ($p > $c['amt'] ? 'below' : 'above'), abs($p - $c['amt']) < 0.00005 ? '' : pc_m(abs($off)) . ($off > 0 ? ' too much charged' : ' less charged') . ', before HST');
        }
        // 5. Signing bonus: once, to the members who voted
        if ($b = $r('SIGNING')) {
            $voted = in_array((string)$s['Emp'], BC_VOTED[$s['L']] ?? [], true); $before = $after = [];
            foreach ($all as $o) if ($o['Emp'] === $s['Emp'] && $o['cid'] === $s['cid'] && $o['bonus']) { if ($o['PE'] < $pe) $before[] = pc_d($o['PE']); elseif ($o['PE'] > $pe) $after[] = pc_d($o['PE']); }
            $once = pc_m($b['amt']) . ' once';
            if ($s['bonus']) {
                $twice = $before || $s['bonus'] > 1;
                $add('Signing bonus', $b, $voted ? $once : 'None: not on the list of voters', pc_m(500 * $s['bonus']), $twice ? 'above' : ($voted ? 'ok' : 'check'), $twice ? 'Already paid' . ($before ? ' on the pay ending ' . implode(', ', $before) : ': on this sheet twice') : ($voted ? 'Voted on November 8, 2026' : 'A $500 Misc earning: the signing bonus, or something else?'));
            } elseif ($voted && !$before) $add('Signing bonus', $b, $once, 'Not on this pay', $after ? 'info' : 'check', $after ? 'Paid on the pay ending ' . implode(', ', $after) : 'Not paid yet');
        }
        $out[$id] = ['local' => $s['L'], 'cid' => $s['cid'], 'term' => $s['term'], 'lines' => $L, 'n' => array_count_values(array_column($L, 4)), 'loads' => $lc['diff'] ?? []];
    }
    return $out;
}

/**
 * Each paid load of these sheets against the contract's rate per tonne: [SettlementID => ['n' => loads checked, 'ok' => matching, 'cl' => clause, 'diff' => [the others]]].
 * Within $1 counts as matching (TMW's tonnes are sometimes corrected by a few kilos after the pay). Rates the sheets call "Previous" have no start date.
 */
function bc_load_checks(PDO $pdo, array $sets): array {
    if (!$sets) return []; $out = [];
    try {
        $band = []; $cl = []; $min = [];
        foreach ($pdo->query("SELECT ContractID, RateCode, Period, CONVERT(varchar(10), EffectiveDate, 23) AS E, Amount, MilesFrom, MilesTo, ClauseNo FROM dbo.UnionContractRate WHERE Part = 'Broker' AND RateCode IN ('LOAD', 'MIN_TONNES')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = (int)$r['ContractID']; $e = (string)$r['E'];
            if (trim($r['RateCode']) === 'MIN_TONNES') { $min[$c] = (float)$r['Amount']; continue; }
            if ($e === '' && trim((string)$r['Period']) !== 'Previous') continue;   // a later year with no date yet
            $band[$c][(int)$r['MilesTo']][$e] = [(int)$r['MilesFrom'], (float)$r['Amount']]; $cl[$c] = trim((string)$r['ClauseNo']);
        }
        if (!$band) return []; foreach ($band as &$bs) ksort($bs); unset($bs);
        $lines = $pdo->query("SELECT SettlementID, LineNumber, LTRIM(RTRIM(OrderNumber)) AS O, ShipperCity, ConsigneeCity, Gross, Note FROM dbo.BrokerPayLine WHERE Gross <> 0 AND SettlementID IN (" . implode(',', array_keys($sets)) . ") ORDER BY SettlementID, LineNumber")->fetchAll(PDO::FETCH_ASSOC);
        $tmw = []; $ords = array_values(array_unique(array_filter(array_column($lines, 'O'), function ($o) { return ctype_digit((string)$o) && (int)$o > 0; })));
        foreach (array_chunk($ords, 400) as $ch)
            foreach ($pdo->query("SELECT LTRIM(RTRIM([Order Number])) AS O, [Order Status] AS S, CONVERT(varchar(10), [Delivery Date Only], 23) AS D, [Billed Miles] AS M, [Total Weight] AS T FROM dbo.OrdersReporting WHERE [Order Number] IN ('" . implode("','", $ch) . "')")->fetchAll(PDO::FETCH_ASSOC) as $o)
                if (!isset($tmw[$o['O']]) || trim((string)$o['S']) === 'CMP') $tmw[$o['O']] = $o;
    } catch (Throwable $e) { error_log('broker load pay check: ' . $e->getMessage()); return []; }
    foreach ($lines as $l) {
        $id = (int)$l['SettlementID']; $c = $sets[$id]['cid']; $o = (string)$l['O']; if (!isset($band[$c]) || !ctype_digit($o) || (int)$o === 0) continue;   // extra pay with no order
        $out[$id] = $out[$id] ?? ['n' => 0, 'ok' => 0, 'cl' => $cl[$c], 'diff' => []]; $out[$id]['n']++;
        $g = (float)$l['Gross']; $t = $tmw[$o] ?? null; $mi = $t ? (int)ceil((float)$t['M']) : 0; $wt = $t ? (float)$t['T'] : 0.0; $m = $min[$c] ?? 0.0; $ton = max($wt, $m);
        $row = ['ord' => $o, 'del' => $t ? (string)$t['D'] : '', 'lane' => trim((string)$l['ShipperCity']) . ' to ' . trim((string)$l['ConsigneeCity']), 'mi' => $mi, 't' => $wt, 'paid' => $g, 'rate' => null, 'due' => null, 'off' => null, 'res' => 'check', 'why' => '', 'note' => ''];
        $on = function (array $rs, string $d): array { $h = null; foreach ($rs as $e => $v) if ((string)$e === '' || (string)$e <= $d) if ($h === null || (string)$e >= $h[0]) $h = [(string)$e, $v]; return $h[1] ?? [0, 0.0]; };
        $hit = null; foreach ($band[$c] as $to => $rs) if ($mi > 0 && $mi <= $to) { $hit = $to; break; }
        if (!$t || $row['del'] === '' || $hit === null || $wt <= 0) { $row['why'] = !$t ? 'not in TMW' : ($wt <= 0 ? 'with no tonnes in TMW' : 'with no rate for the miles'); $out[$id]['diff'][] = $row; continue; }
        $rt = $on($band[$c][$hit], $row['del'])[1]; $row['rate'] = $rt; $row['due'] = round($ton * $rt, 2); $off = round($g - $row['due'], 2);
        if (abs($off) <= 1) { $out[$id]['ok']++; continue; }
        $row['off'] = $off; $row['res'] = $off < 0 ? 'below' : 'above'; $is = function (float $x) use ($g) { return abs($g - $x) <= 0.02; };
        if (preg_match('/split/i', (string)$l['Note'])) { $row['res'] = 'check'; $row['why'] = 'split load'; $row['note'] = 'Split load: the contract gives no rate for one, so check it by hand'; }
        elseif (preg_match('/\byard\b/i', (string)$l['ShipperCity'] . ' ' . (string)$l['ConsigneeCity'])) { $row['res'] = 'check'; $row['why'] = 'to or from a yard'; $row['note'] = 'Starts or ends at a yard, so it may be paid by the mile'; }
        else {
            foreach ($band[$c][$hit] as $v) if ($v[1] != $rt && $is($ton * $v[1])) { $row['why'] = $off < 0 ? 'at the old rate' : 'at a later rate'; $row['note'] = 'Paid at ' . pc_r($v[1]) . ' a tonne, not ' . pc_r($rt); break; }
            if ($row['why'] === '' && $wt > $m && $is($m * $rt)) { $row['why'] = 'on the minimum tonnes'; $row['note'] = 'Paid for the ' . pc_q($m) . ' tonne minimum. TMW has ' . number_format($wt, 2); }
            if ($row['why'] === '') foreach ($band[$c] as $to => $rs) { $v = $on($rs, $row['del']); if ($to !== $hit && $is($ton * $v[1])) { $row['why'] = 'at another distance'; $row['note'] = 'Paid at the ' . $v[0] . '-' . $to . ' mile rate. TMW has ' . $mi . ' miles'; break; } }
            if ($row['why'] === '') { $row['why'] = 'at another amount'; $row['note'] = 'Works out to ' . pc_m($g / $ton) . ' a tonne. The contract rate is ' . pc_r($rt); }
        }
        $out[$id]['diff'][] = $row;
    }
    return $out;
}

/** The styles for the result pills (the same as on Driver Pay). */
function bc_css(): string { return '<style>.pc-p { display: inline-block; font-size: 11px; font-weight: 600; padding: 1px 10px; border-radius: 10px; background: #e6e8ec; color: #5b6472; } .pc-ok { background: #dcefe3; color: #1f6b3a; } .pc-below { background: #fbe3e1; color: #a3231d; } .pc-above, .pc-check { background: #fdf0d5; color: #8a5a00; } .bp-table td.bc-wrap { white-space: normal; } a.pc-p { text-decoration: none; }</style>'; }

/** Pay period list cell: OK, or how many rules are below the contract and how many to look at. [html, sort value]. No contract: blank. */
function bc_pill(?array $c, string $href): array {
    if (!$c) return ['', '']; $b = $c['n']['below'] ?? 0; $k = ($c['n']['check'] ?? 0) + ($c['n']['above'] ?? 0);
    $t = $b ? $b . ' below' . ($k ? ', ' . $k . ' to look at' : '') : ($k ? $k . ' to look at' : 'OK');
    return ['<a class="pc-p pc-' . ($b ? 'below' : ($k ? 'check' : 'ok')) . '" href="' . h($href) . '" title="Local ' . h($c['local']) . ' contract">' . h($t) . '</a>', -($b * 100 + $k)];   // the most to look at sorts first
}

/** The Contract check section on a unit's page. */
function bc_section(array $c): void { $u = BASE_URL . '/payroll/contracts/?c=' . $c['cid']; $ord = ['below' => 0, 'check' => 1, 'above' => 2, 'info' => 3, 'ok' => 4]; ?>
<div class="bp-h" id="contract">Contract check: Local <?= h($c['local']) ?> <span class="dim" style="text-transform:none;letter-spacing:0;font-weight:400">(<?= h($c['term']) ?> contract)</span> <a href="<?= h($u) ?>" style="text-transform:none;letter-spacing:0;font-weight:600;margin-left:10px">Open the contract &rarr;</a></div>
<div style="overflow-x:auto"><table class="report-table bp-table" id="bpContract"><thead><tr><th>Rule</th><th>Clause</th><th>Contract</th><th>On the pay sheet</th><th>Result</th><th>Note</th></tr></thead><tbody>
<?php foreach ($c['lines'] as $l): $no = preg_replace('/^(B-\d+).*$/', '$1', $l[1]); ?>
    <tr><td><?= h($l[0]) ?></td><td><a class="bp-link" href="<?= h($u . '&q=' . urlencode($no)) ?>" title="<?= h($l[1]) ?>"><?= h($no) ?></a></td><td><?= h($l[2]) ?></td><td><?= h($l[3]) ?></td><td data-v="<?= $ord[$l[4]] ?>"><span class="pc-p pc-<?= h($l[4]) ?>"><?= h(PC_LABEL[$l[4]]) ?></span></td><td class="bc-wrap"><?= h($l[5]) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if (!empty($c['loads'])): ?>
<div class="bp-h" style="margin-top:10px">Loads that differ from the contract rate <span class="dim" style="text-transform:none;letter-spacing:0;font-weight:400">(miles and tonnes from TMW)</span></div>
<div style="overflow-x:auto"><table class="report-table bp-table" id="bpLoads"><thead><tr><th>Order</th><th>Delivered</th><th>Load</th><th class="num">Miles</th><th class="num">Tonnes</th><th class="num">Rate</th><th class="num">Contract</th><th class="num">Paid</th><th class="num">Difference</th><th>Result</th><th>Note</th></tr></thead><tbody>
<?php foreach ($c['loads'] as $f): ?>
    <tr><td><?= h($f['ord']) ?></td><td data-v="<?= h($f['del']) ?>"><?= $f['del'] !== '' ? h(date('D, M j, Y', strtotime($f['del']))) : '' ?></td><td><?= h($f['lane']) ?></td><td class="num"><?= $f['mi'] ?: '' ?></td><td class="num"><?= $f['t'] > 0 ? number_format($f['t'], 2) : '' ?></td><td class="num"><?= $f['rate'] !== null ? h(pc_r($f['rate'])) : '' ?></td><td class="num"><?= $f['due'] !== null ? h(pc_m($f['due'])) : '' ?></td><td class="num"><?= h(pc_m($f['paid'])) ?></td><td class="num" data-v="<?= (float)$f['off'] ?>"><?= $f['off'] !== null ? h(pc_m($f['off'])) : '' ?></td><td data-v="<?= $ord[$f['res']] ?>"><span class="pc-p pc-<?= h($f['res']) ?>"><?= h(PC_LABEL[$f['res']]) ?></span></td><td class="bc-wrap"><?= h($f['note'] !== '' ? $f['note'] : ucfirst($f['why'])) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<p class="bp-note">Not checked: point to point and by-the-mile pay, waiting time, weekend pay and leave of absence costs.</p>
<?php }
