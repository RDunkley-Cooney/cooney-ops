<?php
// Broker fuel prices: the union contract's own (Payroll > Union Contracts) for the units that have them, the Broker prices on Fuel Pricing for the rest.
// Used by Broker Pay, Broker Pay Fuel Check, Broker Chargeback, Fuel Summary, the fuel dashboard and the What-if broker pages. Read only.
/**
 * The union contract's own broker fuel prices: a unit whose local has a contract with broker rates (Local 879 from November 22, 2026: yard $0.80, cardlock $0.85)
 * pays those, not the general Broker Yard / Broker Cardlock price. [unit => [rate code => [start date => price]]], newest start first. The unit's local is the one on its latest pay sheet that has one.
 */
function bp_contract_fuel($pdo): array {
    static $m = null; if ($m !== null) return $m; $m = [];
    try {
        $by = [];
        foreach ($pdo->query("SELECT LTRIM(RTRIM(c.LocalNo)) AS L, r.RateCode, CONVERT(varchar(10), r.EffectiveDate, 23) AS E, r.Amount FROM dbo.UnionContractRate r JOIN dbo.UnionContract c ON c.ContractID = r.ContractID
                              WHERE r.Part = 'Broker' AND r.RateCode IN ('FUEL_YARD', 'FUEL_ROAD', 'FUEL_DEF') AND r.EffectiveDate IS NOT NULL ORDER BY r.EffectiveDate DESC")->fetchAll() as $r) $by[(string)$r['L']][trim((string)$r['RateCode'])][(string)$r['E']] = (float)$r['Amount'];
        if (!$by) return $m;
        foreach ($pdo->query("SELECT UPPER(LTRIM(RTRIM(Unit))) AS U, LTRIM(RTRIM(UnionLocal)) AS L FROM dbo.BrokerPaySettlement WHERE UnionLocal IS NOT NULL ORDER BY PayPeriodEnd DESC, SettlementID DESC")->fetchAll() as $r) {
            $u = (string)$r['U']; if (!isset($seen[$u])) { $seen[$u] = 1; if (isset($by[(string)$r['L']])) $m[$u] = $by[(string)$r['L']]; }
        }
    } catch (Throwable $e) { $m = []; }   // no contract tables or no union local yet: the general rates
    return $m;
}
/** One unit's contract price on a date, or null for the general rate. */
function bp_contract_fuel_rate($pdo, string $unit, string $code, string $day): ?float {
    foreach (bp_contract_fuel($pdo)[strtoupper(trim($unit))][$code] ?? [] as $from => $p) if ($day >= $from) return $p;
    return null;
}
/** The same in SQL, for a query over fd (the fuel purchases): the unit's contract price on the purchase date, else $general. */
function bp_contract_fuel_sql($pdo, string $code, string $unitExpr, string $general, string $dateExpr = 'fd.PurchaseDate'): string {
    $g = [];   // units with the same price from the same date share one WHEN; newest date first
    foreach (bp_contract_fuel($pdo) as $u => $codes) if (preg_match('/^[A-Z0-9\-]+$/', (string)$u)) foreach ($codes[$code] ?? [] as $from => $p) $g[$from][number_format($p, 4, '.', '')][] = "'" . $u . "'";
    if (!$g) return $general; krsort($g); $w = '';
    foreach ($g as $from => $ps) foreach ($ps as $p => $us) $w .= " WHEN " . $dateExpr . " >= CAST('" . $from . "' AS date) AND UPPER(LTRIM(RTRIM(" . $unitExpr . "))) IN (" . implode(', ', $us) . ") THEN " . $p;
    return 'CASE' . $w . ' ELSE ' . $general . ' END';
}
/** The Broker Yard and Broker Cardlock price of a purchase as two SQL columns (contract price for a unit that has one, else the price list), for an OUTER APPLY over the purchase. */
function broker_fuel_price_cols($pdo, string $unitExpr = 'fd.VehicleNumber', string $dateExpr = 'fd.PurchaseDate', string $yardCol = 'BrokerYard', string $cardCol = 'BrokerCardlock'): string {
    $list = function (string $loc) use ($dateExpr) { return "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = '$loc' AND fp.StartDate <= $dateExpr ORDER BY fp.StartDate DESC)"; };
    return bp_contract_fuel_sql($pdo, 'FUEL_YARD', $unitExpr, $list('Broker Yard'), $dateExpr) . " AS $yardCol,\n            " . bp_contract_fuel_sql($pdo, 'FUEL_ROAD', $unitExpr, $list('Broker Cardlock'), $dateExpr) . " AS $cardCol";
}
