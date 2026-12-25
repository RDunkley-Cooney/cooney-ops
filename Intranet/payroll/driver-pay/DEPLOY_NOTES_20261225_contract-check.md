# Driver Pay: contract check (2026-12-25)
Company driver pay against the union contract (dbo.UnionContractRate, sql/285-286, already run). No SQL to run, no new grants.

## Files (on lamp, /var/www/intranet)
- New: `includes/pay-contract.php` (the rules)
- Changed: `includes/page-notes.php`, `payroll/driver-pay/index.php` (Contract column, Contract check row under By status), `payroll/driver-pay/detail.php` (Contract check section), `payroll/contracts/index.php` (opens on a clause with ?q=24.1)
- New: `assets/table-sort.js` (sortable headers for tables with class `js-sort`: the driver's pay page and the contract rate and document tables)

## Deploy
1. Compare the live `payroll/driver-pay/index.php` and `detail.php` with the repo before replacing them. Keep the live copies as the backup.
2. Drag the `assets`, `includes` and `payroll` folders onto /var/www/intranet.
3. Open Driver Pay, a pay period ending December 5, 2026 or later: West drivers have a Contract result.

## Good to know
- Periods that end before the contract's first rate (November 22, 2026) are not checked.
- The $500 signing bonus is looked for once, on an earnings line of exactly $500 since November 8, for the employee numbers in `PC_VOTED` (the vote's sign-in sheet).
- The lead hand is paid $1.00 an hour over the contract rate (Rob, 2026-12-25; not in the contract). `PC_LEAD` holds the employee number: 1401, Randy Allgood, taken from the October rate ($31.15 against $30.15). Confirm with Rob.
- Overtime counts hours worked only (24.1). In October payroll also counted holiday hours toward the 60, which pays more. Before changing that, check the federal Motor Vehicle Operators Hours of Work Regulations: they may lower the 60 hours in a week with a general holiday. Not confirmed.
- Half day holidays (December 24 and 31) are taken as 5.5 hours. Truth and Reconciliation Day is kept on December 27 (35.1).
- Tested on the October 24, 2026 West workbook and journal moved to later dates, on SQLite, not SQL Server.
