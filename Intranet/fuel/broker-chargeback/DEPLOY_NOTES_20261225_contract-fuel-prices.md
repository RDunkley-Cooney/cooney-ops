# Union contract fuel prices on every broker fuel page (2026-12-25)
Follows Intranet/payroll/brokers/DEPLOY_NOTES_20261225_contract-fuel-prices.md. The rule moved from payroll/brokers/lib.php to the new includes/contract-fuel.php, and these now use it too:
Broker Chargeback (and its purchase drill-down), Fuel Summary's and Compare's Broker cost, the Fuel dashboard's chargeback by terminal, What-if Broker Chargeback Scenarios and Broker Pay Scenarios.
Local 879 units (817, 862, 865, 868, 871), purchases from November 22, 2026: yard $0.80, cardlock $0.85. Everything else keeps the prices on Fuel Pricing.
Broker loads are paid on billed miles (Rob, 2026-12-25), which is what the load pay check uses.
No SQL. report_ro already reads UnionContract, UnionContractRate and BrokerPaySettlement.

1. lamp: back up includes, fuel, payroll/brokers and what-if in /var/www/intranet (dated copies).
2. Drag `includes`, `fuel`, `payroll` and `what-if` from the zip onto /var/www/intranet, all four together: payroll/brokers/lib.php needs the new includes/contract-fuel.php.
3. Check: Fuel > Broker Chargeback, unit 817, December 2026 once the month's card file is in (or November): open the month; yard purchases from November 22 show 0.80, earlier ones 0.85.
