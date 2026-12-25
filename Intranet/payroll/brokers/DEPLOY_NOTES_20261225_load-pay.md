# Broker Pay: load pay against the contract (2026-12-25)
Adds "Load pay" to the contract check (Local 879): Gross = TMW tonnes (35 at least) x the contract rate for the billed miles, on the delivery date.
Loads more than $1 off are listed under the rules with the reason. No SQL and no new grants (report_ro already reads OrdersReporting and UnionContractRate).

1. lamp: back up /var/www/intranet/includes and /var/www/intranet/payroll/brokers (dated copy).
2. Drag `includes` and `payroll` from the zip onto /var/www/intranet. Changed: includes/broker-contract.php, includes/page-notes.php, payroll/brokers/index.php.
3. Check: Payroll > Broker Pay, December 19, 2026, unit 817: "1 of 11 loads match", 10 at the old rate, $137.57 less than the contract.

Checked with TMW's miles and tonnes for the December 5 and 19 pays: 108 of 126 paid loads match within $1; 12 were paid at the old rate (817: 10, 871: 2).
