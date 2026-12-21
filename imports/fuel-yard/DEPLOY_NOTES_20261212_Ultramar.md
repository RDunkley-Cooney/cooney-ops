# Ultramar invoices (2026-12-12)

Ultramar (Parkland "Pipeline Commercial") invoice PDFs now load into `dbo.FuelTransaction` as Source **Ultramar**, one row per purchase from the invoice's CARD SUMMARY:
- date / time, card, location, province, Diesel / DEF, litres, price, amount;
- federal excise (FET), provincial fuel tax (PRT), GST/HST, invoice number, reference number (DocumentNo), customer number (Account).

The purchases on a PDF must add up to its AMOUNT DUE, or nothing from that file is loaded and it goes to `Ultramar\Failed`. Re-dropping a PDF is safe: each purchase is keyed on its reference number.

## How it fits with the rest
- **Card file matching:** the hourly refresh matches each Ultramar purchase to the card file's `*UL*` row (same product, a day apart at most, litres within 0.05 L where the truck isn't known yet). The truck comes from the matched row; each card's usual truck is then learned (`FuelCardVehicle`, Supplier Ultramar) and used for the rest.
- **A purchase with no card file match** is one the card file (and so possibly the fuel tax filing) is missing. It shows on the Broker Pay Fuel Check (`vFuelPurchaseAll`, OnCardFile = 0).
- **Payables comparison:** `vFuelSupplierBillMonth` shows the Ultramar invoices as DailyAmount next to the card file amount.
- **Card report:** Ultramar cards appear in `vFuelCardUnit` / `vFuelCardUsage`.

## Deploy
1. On CnySQL1, run in order: `07_FuelTransaction.sql`, `13_BrokerFuelCheck_Views.sql`, `15_FuelCardUsage.sql`, `19_FuelSupplierBill.sql`. All safe to re-run.
2. Copy `Import-FuelYard.ps1` over `C:\PS1\Import-FuelYard.ps1` and run `Unblock-File` on it.
3. Drop the Ultramar PDFs in `C:\Imports\FuelYard\Inbox`. They're sorted into `C:\Imports\FuelYard\Ultramar` and loaded on the next run.

## Check
```sql
-- what loaded, by invoice
SELECT InvoiceNo, MIN(TransDate) AS FirstDay, MAX(TransDate) AS LastDay, COUNT(*) AS Purchases, SUM(Litres) AS Litres, SUM(Amount) AS Amount
FROM dbo.FuelTransaction WHERE Source = 'Ultramar' GROUP BY InvoiceNo ORDER BY FirstDay;

-- Ultramar purchases the card file doesn't have
SELECT F.TransDateTime, F.VehicleNumber, RIGHT(F.CardNumber, 6) AS Card, F.Location, F.ProductType, F.Litres, F.Amount, F.InvoiceNo, F.MatchStatus
FROM dbo.FuelTransaction F
WHERE F.Source = 'Ultramar' AND F.MatchedToID IS NULL
ORDER BY F.TransDateTime;
```
