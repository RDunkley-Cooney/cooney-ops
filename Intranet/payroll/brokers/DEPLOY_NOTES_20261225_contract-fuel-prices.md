# Broker fuel at the union contract's own prices (2026-12-25)
Local 879 units (817, 862, 865, 868, 871) pay $0.80 yard, $0.85 cardlock and $0.80 DEF from November 22, 2026. Broker Pay and Broker Pay Fuel Check priced them
at the general Broker Yard / Broker Cardlock price, so correct deductions showed as short. Both now use the contract price (dbo.UnionContractRate, part Broker)
for a unit whose pay sheet has that local, by purchase date. Every other unit, and earlier purchases, keep the general price.
Broker Pay's top strip shows Yard $/L and Road $/L from the pay sheet instead of one Fuel $/L (which was the road price).
No SQL and no new grants (report_ro already reads UnionContractRate).

1. lamp: back up includes, payroll/brokers and fuel in /var/www/intranet (dated copies).
2. Drag `includes`, `payroll` and `fuel` from the zip onto /var/www/intranet. Changed: includes/page-notes.php, payroll/brokers/index.php, payroll/brokers/lib.php, fuel/broker-pay-fuel.php.
3. Check: Payroll > Broker Pay, December 19, 2026, unit 817: Broker rate 0.8000, both diesel totals $1,310.34, "no difference".

Broker Chargeback and the What-if broker pages follow in Intranet/fuel/broker-chargeback/DEPLOY_NOTES_20261225_contract-fuel-prices.md.
