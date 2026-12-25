# Payroll > Union Contracts (2026-12-25)
New page: a local's contract by clause, its company driver and broker rates, and the PDF copies. Local 879 (Brantford) is loaded; 91, 931 and 938 can be added the same way.

## Run order
1. SSMS, database DBA: `Intranet/sql/285_Create-UnionContract.sql` (tables, grants to report_ro and fuel_editor, the page's AppPages row). Whoever is restricted from Payroll or Driver Pay is restricted here too, set once when the page is first added.
2. SSMS: `Intranet/sql/286_Seed-Contract-Local879.sql`. The check at the end should show 238 clause rows and 322 rates.
3. On lamp, back up the three files that are replaced: `includes/payroll-shell.php`, `includes/page-notes.php`, `payroll/index.php`.
4. Drag the `includes` and `payroll` folders of `Intranet_20261225_contracts.zip` onto /var/www/intranet.
5. Open Payroll > Union Contracts > Documents and add the PDF.

## Start dates (Rob, 2026-12-25)
The contract says only "Nov., 2026" for the drivers and does not date the brokers' years. Company driver and broker rates both start Sunday, November 22, 2026; the next increases for both are June 1, 2027 and June 1, 2028. The dates are at the top of 286.

## Still to come
- The text is from the unsigned scan. When the signed copy arrives: compare it, correct 286 if anything changed, set the contract's Status to Signed, and add the PDF under Documents (Replaces: the old one).

## Next
Pay checks against `dbo.UnionContractRate` on Driver Pay (UnionLocal 879) and Broker Pay. The broker's local is on the pay sheet, but Import-BrokerPay.ps1 does not store it yet.

Signing bonus ($500, clauses 28.1 and B-7, to every member that voted). The union's sign-in sheet for the November 8, 2026 vote has 10 names, matched by name to the pay samples:
- Company drivers (7): Randy Allgood, Devon Francis, Mark Gowdey, Jeffery Klimchuk, Harbhajan Lail, John Lorentz, Jashandeep Singh.
- Brokers (3): Karamjit Deol (865), Bhupinder Singh (868), Gurchetan Singh (871). Not on the sheet: the other 879 units in the January 2026 pay sheets (817, 841, 862).
- The pay checks should look for one $500 payment each. The contract gives no pay date.

## Check query
`SELECT Part, RateCode, Title, Period, EffectiveDate, Amount, Unit FROM dbo.UnionContractRate WHERE RateCode IN ('HOUR','MILE') ORDER BY SortOrder;`

## Previous contracts (2026-12-25)
Adds the Local 879 agreement for September 1, 2023 to August 31, 2026 (company drivers; the copy has no broker terms) and an All contracts tab.
1. SSMS: `Intranet/sql/288_Seed-Contract-Local879-2023.sql`. No new grants. Check: two rows, 238 / 322 (2026) and 229 / 44 (2023).
2. lamp: back up, then copy `includes/page-notes.php`, `includes/pay-contract.php`, `payroll/contracts/index.php`, `payroll/contracts/lib.php`, `payroll/contracts/compare.php` (new: Highlight changes), `payroll/driver-pay/detail.php`.
Running 288 also makes Driver Pay check older pay periods, against the 2023 contract. Copy the files before or straight after running it.
The old rates are extended to November 21, 2026, the day before the new ones start (Rob, 2026-12-25). The page works that out from the next contract's first hourly rate.
Another earlier contract is one more script like 288: the page lists whatever is in `UnionContract`.
