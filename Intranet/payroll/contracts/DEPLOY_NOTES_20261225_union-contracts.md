# Payroll > Union Contracts (2026-12-25)
New page: a local's contract by clause, its company driver and broker rates, and the PDF copies. Local 879 (Brantford) is loaded; 91, 931 and 938 can be added the same way.

## Run order
1. SSMS, database DBA: `Intranet/sql/285_Create-UnionContract.sql` (tables, grants to report_ro and fuel_editor, the page's AppPages row). Whoever is restricted from Payroll or Driver Pay is restricted here too, set once when the page is first added.
2. SSMS: `Intranet/sql/286_Seed-Contract-Local879.sql`. The check at the end should show 238 clause rows and 322 rates.
3. On lamp, back up the three files that are replaced: `includes/payroll-shell.php`, `includes/page-notes.php`, `payroll/index.php`.
4. Drag the `includes` and `payroll` folders of `Intranet_20261225_contracts.zip` onto /var/www/intranet.
5. Open Payroll > Union Contracts > Documents and add the PDF.

## Still to confirm
- The contract says only "Nov., 2026" for the driver rate; the script assumes November 8, 2026. To change it: edit `@DriverStart` at the top of 286, set `@StartsConfirmed = 1`, run it again.
- Confirmed by Rob, 2026-12-25: the brokers' Year 1 starts Sunday, November 22, 2026; Years 2 and 3 start June 1, 2027 and June 1, 2028, with the company driver increases.
- The text is from the unsigned scan. When the signed copy arrives: compare it, correct 286 if anything changed, set the contract's Status to Signed, and add the PDF under Documents (Replaces: the old one).

## Next
Pay checks against `dbo.UnionContractRate` on Driver Pay (UnionLocal 879) and Broker Pay. The broker's local is on the pay sheet, but Import-BrokerPay.ps1 does not store it yet.

## Check query
`SELECT Part, RateCode, Title, Period, EffectiveDate, Amount, Unit FROM dbo.UnionContractRate WHERE RateCode IN ('HOUR','MILE') ORDER BY SortOrder;`
