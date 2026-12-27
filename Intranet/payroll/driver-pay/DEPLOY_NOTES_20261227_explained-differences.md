# Driver Pay Analysis: explained differences (2026-12-27)
A difference with a known reason (the pay is marked Reviewed, or reads Vacation used for insurance) shows "explained" in the Diff column instead of a minus amount, is not red, and is left out of the Difference totals (Pay periods, Drivers, Pay codes and the Difference tile). Hover it for the amount. Workbook and Paymate columns are unchanged. The Driver Pay list and the pay detail still show the dollar difference.
Needs script 07b (run 2026-12-27, both checks Yes). Includes everything in Intranet_20261227d_assign-and-vacation.zip.

1. lamp: back up payroll and includes in /var/www/intranet (dated copies).
2. Drag `payroll` and `includes` from Intranet_20261227e_explained-differences.zip onto /var/www/intranet.
3. Check: Payroll > Driver Pay Analysis > Vac Paid: ABBOTT and NOSEWORTHY read "explained"; BOURNE too if the April 11 pay was in script 07b's list.
