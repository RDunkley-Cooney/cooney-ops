<?php
/**
 * Broker (owner-operator) pay against the union contract's independent contractor terms (dbo.UnionContractRate, Part 'Broker').
 * Used by Payroll > Broker Pay. Read only. Same result words as pay-contract.php, seen from the broker's side:
 * ok | below (the broker got less, or was charged more, than the contract) | above (the reverse) | check (a person has to look) | info.
 * The local comes from the "Local 879" side note on the unit's sheet (BrokerPaySettlement.UnionLocal, imports/broker-pay/04).
 * Not checked: the rate per tonne and mile, waiting time, weekend pay and leave of absence costs.
 */
require_once __DIR__ . '/pay-contract.php';
// Emp IDs of the brokers owed the $500 signing bonus once: they signed in at the Local 879 vote on November 8, 2026 (units 865, 868, 871).
const BC_VOTED = ['879' => ['1331', '1484', '1485']];

/**
 * [SettlementID => ['local', 'cid', 'term', 'lines' => [[rule, clause, contract, paid, result, note], ...], 'n' => [result => count]]]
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
        $out[$id] = ['local' => $s['L'], 'cid' => $s['cid'], 'term' => $s['term'], 'lines' => $L, 'n' => array_count_values(array_column($L, 4))];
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
<p class="bp-note">Not checked yet: the rate per tonne and mile, waiting time, weekend pay and leave of absence costs.</p>
<?php }
