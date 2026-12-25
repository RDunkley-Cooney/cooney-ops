# Broker Pay: load pay against the contract (2026-12-25)
Adds "Load pay" to the contract check (Local 879): Gross = TMW tonnes (35 at least) x the contract rate for the billed miles, on the delivery date.
Loads more than $1 off are listed under the rules with the reason. No SQL and no new grants (report_ro already reads OrdersReporting and UnionContractRate).

1. lamp: back up /var/www/intranet/includes and /var/www/intranet/payroll/brokers (dated copy).
2. Drag `includes` and `payroll` from the zip onto /var/www/intranet. Changed: includes/broker-contract.php, includes/page-notes.php, payroll/brokers/index.php, payroll/brokers/lib.php.
3. Check: Payroll > Broker Pay, December 19, 2026, unit 817: "1 of 11 loads match", 10 at the old rate, $137.57 less than the contract.

Checked with TMW's miles and tonnes for the December 5 and 19 pays: 108 of 126 paid loads match within $1; 12 were paid at the old rate (817: 10, 871: 2).

## TMW Miles and TMW Tonnes on Payment lines (same zip)
Billed miles and weight from OrdersReporting for every load, all brokers. The truck's trip miles (OrderLegs, loaded) show in brackets when they differ. No SQL; report_ro already reads both.
Zip: Intranet_20261225b_load-pay-and-miles.zip, which replaces Intranet_20261225_load-pay.zip.
Check: December 19, 2026, unit 871: order 794601 shows (trip 249) 255 miles and 39.95 tonnes.
Pay goes by billed miles (Rob, 2026-12-25), as the check does. Order 793838 (69 billed, 71 trip) was paid at 71-80, one band too high.
