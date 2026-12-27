# Driver Pay: assign a pay line to the Paymate code that paid it (2026-12-27)
A pay line that is Only on workbook has an Assign to list on the driver's page (Paymate earnings that do not match yet, and minus deductions such as Medical -$150.00). Saved per pay in dbo.DriverPayLineAssign with who and when; Undo removes it. dbo.vDriverPayItemCheck reads it, so Driver Pay, the analysis, Payroll Imports and the import's own check agree. Pay data is not changed.

1. CnySQL1 (SSMS): run imports/driver-pay/07_DriverPay_LineAssign_20261227.sql. The check at the end must say ViewReadsAssignments = Yes. The script stops by itself if the view on the server is not the expected version (it uses ALTER, so existing grants stay).
2. lamp: back up payroll/driver-pay and includes in /var/www/intranet (dated copies).
3. Drag `payroll` and `includes` from Intranet_20261227c_assign-pay-line.zip onto /var/www/intranet. Changed: payroll/driver-pay/detail.php, analysis.php (20261227b), new assign-save.php, includes/page-notes.php.
4. Check: ALLGOOD, RANDY, August 1, 2026: Payroll Ad > Assign to > Medical. The line reads "Medical, was Payroll Ad", OK, and the pay's status is OK.

To take it out: the previous view is db/live/DBA/views/dbo.vDriverPayItemCheck.sql.
imports/driver-pay/02 was older than the live views (2026-11-12 pairing by amount, Dept per employee); it now matches live plus this change.
