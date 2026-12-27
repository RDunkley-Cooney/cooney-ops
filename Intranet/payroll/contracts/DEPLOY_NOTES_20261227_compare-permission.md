# Union Contracts: permission check on compare.php (2026-12-27)

Clears the Intranet health finding "Pages with a login but no permission check" for `payroll/contracts/compare.php`.
The file only holds the functions behind Highlight changes, so opening it directly showed a blank page and no contract
data. It now also refuses anyone without the Union Contracts page (`payroll-contracts`).

No SQL, no grants. Changed: `payroll/contracts/compare.php`.

1. lamp: back up `/var/www/intranet/payroll/contracts/compare.php` with today's date, outside the web folder.
2. Copy the `payroll` folder from the zip onto `/var/www/intranet` (it holds only this file).
3. Check: Payroll > Union Contracts > Agreement > Highlight changes still works. The finding is gone after the next
   health check run.
