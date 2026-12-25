# Broker Pay: a unit's pay on one screen (2026-12-25)
- Deductions, Earnings and the Contract check share one row.
- "Loads that differ" is gone as a second table: Payment lines shows Contract, Difference and Contract Check beside each load, with a tick box for only the lines to look at.
- Fuel starts closed when every purchase, the litres and the dollars agree; its heading gives the result. It opens by itself when something differs.
- Hourly, Bonus, Weekend, Total, Tractor, TMW Tractor, Also paid on and Note show only when a line has something in them.
- Payment lines take the room left on the screen. The fuel litres left the top strip; the pay sheet's prices are beside the fuel heading.
No SQL and no new grants. Includes Intranet_20261225c_contract-fuel-prices.zip's changes to the same files, so copy that one first (it is live since 2026-12-25).

1. lamp: back up includes and payroll/brokers in /var/www/intranet (dated copies).
2. Drag `includes` and `payroll` from the zip onto /var/www/intranet. Changed: includes/broker-contract.php, includes/page-notes.php, payroll/brokers/index.php.
3. Check: Payroll > Broker Pay, December 19, 2026, unit 817: one screen, "Only lines to look at (10)".

## Header, CF column and one-line notes (Intranet_20261225e_broker-pay-header.zip)
- The Period and driver arrows, Mark correct and Compare moved into the page header. The summary strip is one line; the workbook name leaves off the import's date and time (full name in the tooltip).
- Deductions: the Carried forward button is CF, in its own column.
- Payment lines: Note stays on one line (point at it for the rest).
No SQL. Changed: includes/broker-contract.php, includes/page-notes.php, payroll/brokers/index.php, payroll/brokers/lib.php. Replaces Intranet_20261225d_broker-pay-one-screen.zip.
Check: unit 817, December 19, 2026: arrows beside the Broker Pay title, CF buttons in line, all 11 loads on screen.
