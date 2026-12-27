# Payroll > Pay Explanations, and a reason on Mark reviewed (2026-12-27)
New page listing the company driver pays that do not match Paymate: Still open (no reason yet) and Explained (reviewed with a reason, line assigned, vacation used for insurance, same money under other codes). Print and Excel (CSV) buttons.
Mark reviewed now asks for a reason when the pay does not match (driver page, and the tick on Driver Pay). Pays reviewed before this show "No reason given" until one is added.

Run in this order:
1. SSMS on CnySQL1: `Intranet/sql/289_Create-PayExplanations.sql` (needs imports/driver-pay/07b, already run). Expect ReasonReady = Yes, PageReady = Yes, CanOpen = the number of administrators. No new grants: report_ro and fuel_editor already have dbo.DriverPayReview.
2. lamp: back up payroll and includes in /var/www/intranet (dated copies), then drag `payroll` and `includes` from Intranet_20261227f_pay-explanations.zip onto /var/www/intranet. It includes everything in zips 20261227d and 20261227e.
3. Manage Permissions: open Pay Explanations for payroll and management. People who hold roles also need it (or Payroll) on their role. A user added later can open it until restricted.
