# Driver Pay Analysis: driver list Emp # for Paymate codes with letters (2026-12-25)
Where Paymate's employee code is not a number (DUNROD, GOO001), the page shows the Emp # from the driver list (DriverAssetInfo), found through the TMW ID on the cross-reference (PayrollEmployeeXref). Hover shows Paymate's code.
Display only: matching still uses Paymate's code. No link, or no number in the driver list: Paymate's code shows as before. No SQL to run; report_ro already reads both tables.
Includes the pay code drivers and tile height changes (Intranet_20261225g and i).

1. lamp: back up payroll/driver-pay and includes in /var/www/intranet (dated copies).
2. Drag `payroll` and `includes` from the zip onto /var/www/intranet. Changed: payroll/driver-pay/analysis.php, includes/page-notes.php.
3. Check: Payroll > Driver Pay Analysis, Drivers tile: DUNKLEY, RODNEY shows a number; hover it for DUNROD.
