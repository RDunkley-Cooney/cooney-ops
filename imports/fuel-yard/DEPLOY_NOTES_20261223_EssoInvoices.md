# Fuel yard import (Task 31): Esso invoice list, rebuilt (2026-12-23)

The live `Import-FuelYard.ps1` had a step that loads Esso's invoice list. It was never in the repo and was lost when the
repo's older script replaced it on 2026-12-23. This is a rebuild from the live SQL (`usp_FuelSupplierInvoiceLoad`), the
run messages and two real files; the original code was not available, so small details may differ.

- **File:** `Invoice.xlsx`, about a year of weekly invoices. Drop it in `C:\Imports\FuelYard\Inbox` under any name (recognised by
  the headings InvoiceNumber, InvoiceAmount and StartDate); it goes to `C:\Imports\FuelYard\EssoInvoices`, then `Processed` / `Failed`.
- **Loads into:** `dbo.FuelSupplierInvoice` (Supplier `Esso`), one row per invoice. New ones are added, changed ones (e.g. Paid) updated.
- **Not loaded:** a row with an unreadable date or amount, or a company other than Cooney Transport (warning + rejected row).
- **Warning only:** sub total + tax more than 5 cents off the invoice amount.
- No SQL to run: the table, stage table and procedure are already on CnySQL1.

## Deploy
1. On SYSTEMS-PC rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_20261223_esso.ps1` and keep it.
2. Copy the new `Import-FuelYard.ps1` to `C:\PS1` (the pump database path is already right) and `Unblock-File` it.
3. Drop an `Invoice.xlsx` in the Inbox and run the task "SQL Import ProFuel - Daily".

## Check
```sql
SELECT COUNT(*) AS Invoices, MAX(InvoiceDate) AS Newest, SUM(CASE WHEN Status = 'Paid' THEN 1 ELSE 0 END) AS Paid, MAX(UpdatedAt) AS LastChange
FROM DBA.dbo.FuelSupplierInvoice WHERE Supplier = 'Esso';
```
