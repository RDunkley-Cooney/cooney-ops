# Ultramar transaction log, and declined fuel cards on the Intranet (2026-12-23)

**Transaction log (.xls):** the same fills as the authorization report, plus the billed amount (taxes in) and the invoice's reference number.
Checked on 23 invoiced fills: every amount equal to the invoice. The import puts the amount, price per litre and reference number on the
purchases the authorization report made. The invoice still replaces them later and adds the taxes.
- The log never adds a purchase itself. A fill that is on the log only shows in Data Health (`FUEL_LOG_CHECK`): load the authorization report for that day.
- `FUEL_LOG_CHECK` also lists invoices that billed another amount than the log.
- SYSTEMS-PC has no Excel, so the .xls is read as displayed: litres rounded to 0.01, credits as (12.34). The Grand Total check allows for
  that rounding since the second PS1 of 2026-12-23 (the first allowed only 0.01 L in all, and a longer log could have been refused).
- Fills must add up to the file's Grand Total, or nothing loads. Dates can overlap. No schedule (late flag) is set for this file yet.

**Declined cards:** a red bar on Fuel Reporting (last 7 days; not on Home) and a page, Fuel > Declined Fuel Cards (`/fuel/declined/`), from
the authorization report. An Ultramar card's detail on Fuel Cards lists its refusals too. Seen by whoever may open the page
(`fuel-declined`): everyone unless restricted.

## Run order
1. SSMS on CnySQL1: `26_FuelCardTransactionLog.sql` (needs script 25). It holds its grants (import_svc, report_ro).
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_log.ps1`, copy the new one in, `Unblock-File` it.
3. Drop the log in `C:\Imports\FuelYard\Inbox`, not before step 2: the old script takes it for a Stinson file. Run Task 31.
4. SSMS: `Intranet/sql/284_Register-FuelDeclined.sql`.
5. lamp: back up, then drag `fuel`, `includes` and `it` onto `/var/www/intranet`.

## Check
Log: "73 fill(s), 25,042.248 L, $48,561.16 ... 73 new", then "50 purchase(s) given their price, 23 already invoiced, 0 on the log but not among the purchases".

    SELECT COUNT(*) AS NoPrice FROM DBA.dbo.FuelTransaction WHERE Source = 'Ultramar' AND InvoiceNo IS NULL AND Amount IS NULL;   -- 0
