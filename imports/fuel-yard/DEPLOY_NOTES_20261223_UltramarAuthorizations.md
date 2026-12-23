# Fuel yard import (Task 31): Ultramar authorization report (2026-12-23)

Rob pulls Ultramar's authorization report (`.xls`) daily: every swipe, accepted or denied. The invoices come weeks later, so this
gives the purchases the next day, with truck, odometer and litres.

- **File:** drop it in `C:\Imports\FuelYard\Inbox` under any name. It is recognised by its headings and renamed `Ultramar_Authorizations_<date>`.
  Dates may overlap earlier reports: rows already loaded are skipped. Another account's report is refused.
- **`dbo.FuelCardAuthorization`:** every row. Read it through `dbo.vFuelCardAuthorization` (station and card holder names).
- **Purchases:** an accepted Completion becomes an `Ultramar` row in `dbo.FuelTransaction` with **no price** until its invoice loads. The invoice
  then puts price, taxes and invoice number on that same row (card, product, litres within 0.02, time within 12 hours).
- **Truck:** the number keyed at the pump when the card file knows it, else the card's usual truck. The card's own number is ignored.
- **Data Health:** `FUEL_CARD_DENIED` (refused cards, last 7 days) and `FUEL_AUTH_INVOICE` (on the report but not invoiced, or invoiced but not on the report).
- **Schedule:** weekdays by 17:00, from Mon, Dec 28, 2026.
  The import runs every 3 hours (09:00, then 12:00, 15:00), so drop the report before the 15:00 run or run the task by hand.
- Also fixes the Esso invoice step: a blank amount in an optional column no longer fails the file.

## Deploy (in this order; no report in the Inbox before step 2, the old script takes it for a Stinson file)
1. SSMS on CnySQL1: `25_FuelCardAuthorization.sql`.
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_auth.ps1`, copy the new one in, `Unblock-File` it.
3. Drop the report in the Inbox and run "SQL Import ProFuel - Daily".

## Check
```sql
SELECT Status, TrxType, COUNT(*) AS [Rows], SUM(CASE WHEN FuelTransactionID IS NOT NULL THEN 1 ELSE 0 END) AS Purchases, MIN(AuthDateTime) AS FirstOne, MAX(AuthDateTime) AS LastOne
FROM DBA.dbo.FuelCardAuthorization GROUP BY Status, TrxType;
```
