# Broker Pay: contract check (2026-12-25)

Checks each broker's pay sheet against the independent contractor terms of the union contract for their local (Local 879 from November 22, 2026).
- Rules: insurance %, $35 safety fund (followed from pay to pay), yard / cardlock / DEF price per litre, $500 signing bonus once, and payment lines against earnings.
- Not checked yet: rate per tonne and mile, waiting time, weekend pay, leave of absence costs.
- Pay period list: Contract column. A unit's page: Contract check section.
- Union Contracts: a link such as `?q=B-4` now opens that broker clause.

## Order
1. `imports/broker-pay/DEPLOY_NOTES.md`, the 2026-12-25 steps (script 04, then the import). Without the UnionLocal column the page works as before.
2. lamp: back up `includes` and `payroll`, then copy `includes/broker-contract.php` (new), `includes/page-notes.php`, `payroll/brokers/index.php`, `payroll/contracts/index.php`.
No new grants: `report_ro` already reads these tables.

## Check
Payroll > Broker Pay, December 19, 2026: 817, 862, 865 and 871 show OK, 868 shows "2 to look at" ($259 load with a Total of $0, and HST on the safety fund).
