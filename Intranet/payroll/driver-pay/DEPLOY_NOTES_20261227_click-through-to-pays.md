# Driver Pay Analysis: click through from a pay code to the pay (2026-12-27)
In a pay code's driver breakdown every name is clickable: one pay in the range opens its pay detail, several pays list them (the ones that differ first), each opening its pay detail. A red Diff / Differ opens the pay that is off (or the list when there is more than one).
The pay code query now reads one row per code and pay sheet; the page adds them up. No SQL to run.
Includes all earlier Driver Pay Analysis changes (Intranet_20261225g, i, j, k, m).

1. lamp: back up payroll/driver-pay and includes in /var/www/intranet (dated copies).
2. Drag `payroll` and `includes` from the zip onto /var/www/intranet. Changed: payroll/driver-pay/analysis.php, includes/page-notes.php.
3. Check: Payroll > Driver Pay Analysis, the same pay code and range: click NOSEWORTHY's red amount.
