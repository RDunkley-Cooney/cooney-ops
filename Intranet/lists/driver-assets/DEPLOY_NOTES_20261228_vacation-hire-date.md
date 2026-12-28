# Drivers: hire date for vacation (2026-12-28)
New column **Vac. Hire** on Lists > Drivers, beside Hire Date (dbo.DriverAssetInfo.VacationHireDate). For a driver who moved from another division and keeps the earlier hire date for vacation; blank = Hire Date counts. The vacation line of the contract check on Payroll > Driver Pay uses it, for Locals 879, 91 and 938, and so does the company pension line for Locals 91 and 938 (Rob, 2026-12-28). Years, probation, holiday pay and allowances still go by Hire Date.

1. CnySQL1 (SSMS): run Intranet/sql/295_Add-Driver-VacationHireDate.sql. Drivers = everyone on the list, WithVacationDate = 0; the ages and years in the second list look normal.
2. lamp: back up `includes` and `lists`.
3. Drag `includes` and `lists` from Intranet_20261228c_vacation-hire-date.zip onto /var/www/intranet. Changed: lists/driver-assets/index.php and save.php, includes/pay-contract.php and page-notes.php (they include 20261228a).
4. Check: Lists > Drivers, type the date for a driver who moved, then open that driver on Payroll > Driver Pay: Vacation pay says "vacation hire date" and the date.
