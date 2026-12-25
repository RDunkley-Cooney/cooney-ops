# Driver Pay: contract check (2026-12-25)
Company driver pay against the union contract (dbo.UnionContractRate, sql/285-286, already run). Then `sql/287_Add-Driver-LeadHand.sql` for the lead hand flag (grants included); run it before copying the files.

## Files (on lamp, /var/www/intranet)
- New: `includes/pay-contract.php` (the rules)
- Changed: `includes/page-notes.php`, `payroll/driver-pay/index.php` (Contract column, Contract check row under By status), `payroll/driver-pay/detail.php` (Contract check section), `payroll/contracts/index.php` (opens on a clause with ?q=24.1)
- New: `assets/table-sort.js` (sortable headers for tables with class `js-sort`: the driver's pay page and the contract rate and document tables)
- Changed: `lists/driver-assets/index.php`, `save.php` (Lead column and tile)
- `payroll/driver-pay/detail.php`: the page ends where the menu does (sections scroll inside); each tile's note moved into its header; Contract check and Daily rows sit side by side, and Daily rows leaves out the columns with nothing in them; weekdays in the daily rows were wrong (the date was read without CONVERT)

## Deploy
1. Compare the live `lists/driver-assets/index.php` and `save.php`, and `payroll/driver-pay/index.php` and `detail.php` (compared 2026-12-25: same) with the repo before replacing them. Keep the live copies as the backup.
2. Drag the `assets`, `includes`, `lists` and `payroll` folders onto /var/www/intranet.
3. Open Driver Pay, a pay period ending December 5, 2026 or later: West drivers have a Contract result.

## Good to know
- A period is checked against the newest contract whose rates had started: once sql/288 is run, the 2023 to 2026 contract up to the period ending November 21, 2026, and the 2026 contract after that. Without sql/288, periods before November 22, 2026 are not checked.
- The June 1 and December 1 paramedical payments are looked for from June 1, 2025.
- The $500 signing bonus is looked for once, on an earnings line of exactly $500 since November 8, for the employee numbers in `PC_VOTED` (the vote's sign-in sheet).
- A lead hand is paid $1.00 an hour over the contract rate (Rob, 2026-12-25; not in the contract). Flagged in the Lead column on Lists > Drivers, under Pay info (`DriverAssetInfo.LeadHand`, sql/287). The flag has no start date: it applies to every period.
- Paramedical (40.1, end of the healthcare list): $500 on June 1 and December 1, `PC_PARAMED`. It is missing from the contract's rate list (sql/286), as is vision care ($300 every two years): add both when the signed copy is loaded.
- Safety shoes (42.1, $150 after a year): checked against Paymate's SafeAllow. The contract doesn't say how often; a second one within a year shows as Look at. Shoes paid as CASHRECAN (receipts paid back) are not recognised, because that line doesn't say what the receipt was for.
- Overtime counts hours worked only (24.1). In October payroll also counted holiday hours toward the 60, which pays more. Before changing that, check the federal Motor Vehicle Operators Hours of Work Regulations: they may lower the 60 hours in a week with a general holiday. Not confirmed.
- Half day holidays (December 24 and 31) are taken as 5.5 hours. Truth and Reconciliation Day is kept on December 27 (35.1).
- Tested on the October 24, 2026 West workbook and journal moved to later dates, on SQLite, not SQL Server.

## Open the workbook from the page (2026-12-25)
The workbook's name, and Open workbook on the Daily rows, download the workbook the pay was imported from. Order:
1. SSMS: `imports/driver-pay/06_DriverPay_WorkbookFiles_20261225.sql` (table `DriverPayFile`; grants to import_svc and report_ro). Stored says No everywhere at first.
2. SYSTEMS-PC: rename `C:\PS1\Import-DriverPay.ps1` to `Import-DriverPay_20261225.bak`, copy the new one in, Unblock-File, run Task 27 once.
   It stores every workbook still in `Processed\` that has no copy, so older periods are filled in too. A problem here is a WARNING, never a failed import.
3. lamp: `payroll/driver-pay/detail.php`, `payroll/driver-pay/workbook.php`, `includes/page-notes.php`.
A workbook dropped in again (same name, newer time stamp) is stored from its latest copy, which could differ from the one first loaded.
Check: run script 06 again; Stored says Yes. A file no longer in `Processed\` stays No and its name is not a link.
