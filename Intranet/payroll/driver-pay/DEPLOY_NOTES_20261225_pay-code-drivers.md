# Driver Pay Analysis: click a pay code to see its drivers (2026-12-25)
Pay codes tile: a click on a code shows, in the same tile, each driver paid it in the periods chosen at the top: periods, quantity, average rate, workbook, Paymate, difference, lines that differ. "All pay codes" goes back.
The pay code query now reads one row per code and driver and the page adds them up. No SQL to run, no new grants.
Includes the tile height change (Intranet_20261225g), so that zip is not needed any more.

1. lamp: back up payroll/driver-pay and includes in /var/www/intranet (dated copies).
2. Drag `payroll` and `includes` from the zip onto /var/www/intranet. Changed: payroll/driver-pay/analysis.php, includes/page-notes.php.
3. Check: Payroll > Driver Pay Analysis, one pay period, click Hours: the Total equals the Hours line in the list.
