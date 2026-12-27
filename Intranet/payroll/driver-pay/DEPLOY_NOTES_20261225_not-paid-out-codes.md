# Driver Pay Analysis: taxable benefit codes combined (2026-12-25)
Codes set to "Not paid out" on Lists > Payroll > Codes are left out of the Pay codes total and show no difference; the ones with the same description are one line (TaxBenefit + TXBenefit = Taxable Benefit). Hover for the codes, click for the drivers.
Paymate used both codes for the same December benefit: TXBenefit for all 30 in 2025, TaxBenefit for 29 and TXBenefit for 10 in 2026 (never both on one pay). Payroll to confirm the two are set up alike in Paymate before T4s.
Open: TaxHealth is on Normal pay with no description; Rob / payroll to say what it is.
No SQL to run. Includes the earlier Driver Pay Analysis changes (Intranet_20261225g, i, j, k).

1. lamp: back up payroll/driver-pay and includes in /var/www/intranet (dated copies).
2. Drag `payroll` and `includes` from the zip onto /var/www/intranet. Changed: payroll/driver-pay/analysis.php, includes/page-notes.php.
3. Check: Payroll > Driver Pay Analysis, December 5, 2026: one Taxable Benefit line of $10,403.10 or less (only employees on the driver workbooks count), no Diff.
