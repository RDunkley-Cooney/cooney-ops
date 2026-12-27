# Driver Pay Analysis: reconciled lines no longer show as differences by pay code (2026-12-25)
A driver whose totals agree and whose unpaired lines carry the same dollars on both sides (workbook Payroll Ad $978.12 = Paymate BERMNT $652.08 + PerDay $326.04) is counted under Paymate's codes on both sides in the Pay codes tile and its driver breakdown.
Same test as "OK, lines reconciled" on Driver Pay. Real differences and codes marked "not paid out" are unchanged. The tile's totals do not move (under 2 cents a driver). Display only.
The pay lines are read once into a temp table. No SQL to run, no new grants.
Includes the Emp #, pay code drivers and tile height changes (Intranet_20261225g, i and j).

1. lamp: back up payroll/driver-pay and includes in /var/www/intranet (dated copies).
2. Drag `payroll` and `includes` from the zip onto /var/www/intranet. Changed: payroll/driver-pay/analysis.php, includes/page-notes.php.
3. Check: Payroll > Driver Pay Analysis, that pay period: BERMNT shows $0.00 in Diff.
