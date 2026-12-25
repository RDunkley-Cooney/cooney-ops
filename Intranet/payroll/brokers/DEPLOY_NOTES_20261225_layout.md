# Broker Pay: same layout as Driver Pay (2026-12-25)

- Filters in the page header; By terminal / By company / By status tiles that filter on a click; cards, tiles and the Total row follow the filters.
- One Status per pay sheet (OK, Lines to review, Fuel missing, Fuel not in records, Lines and fuel, Deleted) with Driver Pay's pills. It replaces the To review column; "Marked correct" shows beside it.
- The Unit, Company and Driver lists are gone: use Search and the By company tile. Old links with `unit=` or `dr=` fill the search box.
- Lines to review and Deleted use the same header and card.
- Unit page: the strip at the top no longer covers the Deductions and Earnings headings.
- The workbook name opens the stored copy, as on Driver Pay (`workbook.php`). Until `imports/broker-pay/05` and the updated import have run, it stays the network link with Copy path.

## Order
lamp: back up `includes` and `payroll`, then copy `includes/broker-contract.php`, `includes/page-notes.php`, `payroll/brokers/index.php`, `payroll/brokers/lib.php`, `payroll/brokers/workbook.php`, `payroll/contracts/index.php`.
This includes the lamp step of `DEPLOY_NOTES_20261225_contract-check.md`. The workbook link: `imports/broker-pay/DEPLOY_NOTES.md`, last section.

## Check
Payroll > Broker Pay, December 19, 2026: three tiles above the list; click BRANTFORD, then All terminals.
