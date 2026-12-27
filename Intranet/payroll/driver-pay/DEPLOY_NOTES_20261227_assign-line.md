# Driver Pay: assign a pay line to the Paymate code that paid it (2026-12-27)
A pay line that is Only on workbook has an Assign to list on the driver's page (Paymate earnings that do not match yet, and minus deductions such as Medical -$150.00). Saved per pay in dbo.DriverPayLineAssign with who and when; Undo removes it. dbo.vDriverPayItemCheck reads it, so Driver Pay, the analysis, Payroll Imports and the import's own check agree. Pay data is not changed.

**Vacation used for insurance** (dbo.vDriverPayCheck): no pay on the workbook, Vac Paid is all Paymate paid, Group Ins of the same amount is all it took off, net pay $0 (ABBOTT, JOHN $133.98). The pay is correct: green, not red, not counted as one to look at on Driver Pay, the analysis, Payroll Imports and the Payroll page. The dollar difference still shows. Anything else on the pay is flagged as before.

1. CnySQL1 (SSMS): run imports/driver-pay/07b_DriverPay_Assign_VacInsurance_20261227.sql (replaces 07; run it whether or not 07 was run). AssignReady and VacationReady must both say Yes. It stops by itself if a view on the server is not the expected version (it uses ALTER, so existing grants stay).
2. lamp: back up payroll and includes in /var/www/intranet (dated copies).
3. Drag `payroll` and `includes` from Intranet_20261227d_assign-and-vacation.zip onto /var/www/intranet. Changed: payroll/index.php, payroll/imports.php, payroll/driver-pay/ index.php, detail.php, analysis.php, new assign-save.php; includes/page-notes.php.
4. Check: ABBOTT, JOHN, October 24, 2026: green, Vacation used for insurance. ALLGOOD, RANDY, August 1, 2026: Payroll Ad > Assign to > Medical, status OK.

Not changed: Import-DriverPay.ps1 still writes a WARNING line for these pays in its log, now with the new status.

To take it out: the previous views are db/live/DBA/views/dbo.vDriverPayItemCheck.sql and dbo.vDriverPayCheck.sql.
imports/driver-pay/02 was older than the live views (2026-11-12 pairing by amount, Dept per employee); it now matches live plus this change.
