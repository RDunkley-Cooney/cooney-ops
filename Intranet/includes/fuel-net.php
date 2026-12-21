<?php
/**
 * Fuel data with the marked fraud charges left out (Fuel Reporting > Fraud Charges).
 * The Data side keeps dbo.FuelDetail and dbo.vFuelYardTrans with every row, and publishes dbo.vFuelDetailNet, dbo.vFuelTaxDataNet and dbo.vFuelTransaction (Source 'YardPump') without the fraud charges.
 * These helpers give the name to put in a query. Until the Data scripts that create dbo.vFuelTransactionFraudMatch have run, they give the old names, so the pages keep working.
 */
function fuel_net_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = (bool)get_pdo()->query("SELECT OBJECT_ID('dbo.vFuelTransactionFraudMatch')")->fetchColumn(); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Fuel purchase records, net of fraud (same columns as dbo.FuelDetail). */
function fuel_detail_src(): string { return fuel_net_ready() ? 'dbo.vFuelDetailNet' : 'dbo.FuelDetail'; }
/** The unit tax grid, net of fraud: every FuelTaxData column, with TotalLitres, TotalGallons and the fuel economy columns already net (plus GridLitres, FraudLitres, FraudAmount and FraudPurchases). */
function fuel_tax_src(): string { return fuel_net_ready() ? 'dbo.vFuelTaxDataNet' : 'dbo.FuelTaxData'; }
/** Yard pump transactions, net of fraud. For queries that do not need FuelYardTransID, the odometer columns or the match views. $alias is the alias the query uses for it (YP when none is given). */
function fuel_pump_src(string $alias = ''): string {
    if (!fuel_net_ready()) return 'dbo.vFuelYardTrans' . ($alias !== '' ? ' ' . $alias : '');
    return "(SELECT * FROM dbo.vFuelTransaction WHERE Source = 'YardPump') AS " . ($alias !== '' ? $alias : 'YP');
}
