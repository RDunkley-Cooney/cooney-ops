# Asset Wash Payables (Task 25) - Deploy Notes

Wash invoices for trucks and trailers: a vendor list, one header per invoice and one line per unit washed. The
history comes from the two wash logs, which have Date, Unit, Invoice # and Vendor but no money. The invoice cost
(amount, fuel surcharge, tax, total) is keyed on the intranet or read from the invoice PDFs later.

## Files

| File | Where | What |
|---|---|---|
| `sql/01_AssetWash_Tables_Create.sql` | CnySQL1 / DBA | Creates the tables, procs, views, the `wash_upload` login and the grants, and seeds the 16 vendors on the logs. Set the password first. |
| `sql/02_TaskHeader_Row_AssetWashes.sql` | CnySQL1 / DBA | TaskHeader row 25 (`ImportAssetWashes`, PHP, on demand) |
| `sql/03_WashVendor_FillIn.sql` | CnySQL1 / DBA | One block per vendor to fill in: address, contact, phone, email and optional per-wash rates |
| `portal/asset-washes/asset_washes_lib.php` | `/var/www/intranet/asset-washes/` | The routine: .xlsx reader, wash log parser, load and Task logging |
| `portal/asset-washes/index.php` | same folder | Upload form, result and a vendor summary |
| `samples/` | - | `Truck_Washes.xlsx`, `Trailer_Washes.xlsx` |

## Tables

- **WashVendor:** name (as on the log), address, city, province, postal code, contact, phone, email, TruckRate,
  TrailerRate, active and notes. Unique on name.
- **WashVendorAlias:** other spellings of a vendor's name, pointing to that vendor. `usp_WashVendor_Merge` fills it.
- **WashInvoice:** one row per vendor and invoice number.
  - **From the lines:** first and last wash date, truck, trailer and unit counts.
  - **Cost:** Amount, FuelSurcharge, Tax and Total, plus CostSource (Keyed or PDF) and who entered it and when. Blank
    until entered.
  - **No invoice number:** NOINV-yyyymmdd with `NoInvoiceNumber` = 1. That's one per vendor per wash date.
- **WashLine:** one row per unit washed (asset type, unit, wash date, the sheet and row it came from).
  - **Occurrence:** a second identical listing (same unit, date and invoice) is Occurrence 2.
- **WashLogStage:** holding area for one upload. It empties itself.

## Views

- **vWashLineCost:** each wash line with its share of the invoice cost. The **Split Method** column says how it was
  shared:
  - **Vendor rate:** used when the vendor has a rate for every asset type on the invoice. Each line gets its rate's
    share of the amount, fuel surcharge and tax.
  - **Even split:** otherwise the invoice is divided equally across its units.
- **vWashInvoiceCheck:** each invoice with its checks.
  - **Total Per Unit** and **Rate Expected** (rate × trucks + rate × trailers).
  - **Cost Status:**
    - No cost;
    - Check (tax isn't 13% of amount + fuel surcharge, total isn't amount + fuel + tax, or the amount is more than $1
      off the rates);
    - OK.

## Procs

| Proc | Use |
|---|---|
| `usp_WashLog_Stage`, `usp_WashLog_Merge` | the upload: stage the rows as XML in chunks, then one set-based load |
| `usp_WashInvoice_SetCost @VendorName, @InvoiceNumber, @InvoiceDate, @Amount, @FuelSurcharge, @Tax, @Total, @CostSource, @Notes, @EnteredBy` | cost entry, keyed or from a PDF. Creates the invoice header if the log hasn't listed it yet. Total defaults to Amount + Fuel + Tax. |
| `usp_WashVendor_Save` | add or update a vendor (the vendor list page) |
| `usp_WashVendor_Merge @FromVendorID, @ToVendorID` | two names for one vendor: moves the invoices, keeps the old name as an alias |

`wash_upload` can only run these procs and the Task logging procs, plus SELECT. `report_ro` and `reporting_svc` get
SELECT.

## How the upload reads a wash log

- **Sheets:** every sheet with a **Date** column and a **Truck** or **Trailer** column. That sets the asset type.
  Invoice and Vendor are read when present. The "Trucks" and "Trailers" summary sheets are skipped.
- **Missing vendor or invoice:** no vendor means **Unknown**. No invoice # means NOINV-yyyymmdd.
- **Units typed as dates:** a unit that Excel shows as a date is read back as its number, with a warning. Truck
  **2004** on the 2022 sheet, row 623, shows as 26-Jun-1905.
- **Wrong-year sheets:** wash dates on a different year's sheet load by the wash date. The import notes them.
- **Cumulative files:** each log repeats every year, so re-uploading adds only new lines and invoices. Nothing is
  deleted.
- **Refused files:** a file that isn't .xlsx, or a workbook with no Date and Truck/Trailer sheets, is refused and
  nothing is saved.

## Install

1. **CnySQL1 / DBA:** set the `wash_upload` password in script 01, then run 01 and 02.
2. **Config:** add to `/var/www/intranet/config/config.php`, under the DB lines:
   ```php
   define('WASH_DB_USER', 'wash_upload');
   define('WASH_DB_PASS', '<password from script 01>');
   define('WASH_ARCHIVE_DIR', '/var/lib/intranet/asset-washes');   // optional
   ```
   For the optional archive folder:
   ```bash
   mkdir -p /var/lib/intranet/asset-washes && chown www-data:www-data /var/lib/intranet/asset-washes && chmod 750 /var/lib/intranet/asset-washes
   ```
3. **Page:** copy `asset_washes_lib.php` and `index.php` to `/var/www/intranet/asset-washes/` (owner www-data, 644).
   `php-zip` and `php-xml` are already there from the PTO rebate page.
4. **Load:** open `http://192.168.64.20/asset-washes/` and upload `Truck_Washes.xlsx`, then `Trailer_Washes.xlsx`.
5. **Vendors:** fill in script 03 when you have the details, or use the vendor page once the intranet has one.

## First uploads (tested against both workbooks; the load itself against a mock database)

| File | Lines | Invoices | Warnings |
|---|---|---|---|
| Truck_Washes.xlsx | 6,952 (2020-2026) | 1,004 | stray date with no unit (2022 sheet, row 1,048,576); unit 2004 typed as a date; 17 duplicate listings (mostly HydraForce invoice 6027, Aug 22 2026) |
| Trailer_Washes.xlsx | 1,911 (2022-2025) | 154 | 1 duplicate listing (trailer 275, Jun 24 2023, Craigs 16348) |

Also noted, not warned:
- **Unknown vendor:** 1,006 truck lines from 2020-2021.
- **No invoice #:** 200 lines.
- **Wrong-year sheets:** 96 lines, e.g. 87 trailer washes from 2024 on the 2023 sheet.

Each upload finishes as WARNING until those are fixed in the workbooks. The stray cell is `A1048576` on the truck
2022 sheet; delete it.

```sql
SELECT [Vendor], COUNT(*) AS Invoices, SUM(Units) AS Washes, MIN([First Wash]) AS FirstWash, MAX([Last Wash]) AS LastWash
FROM dbo.vWashInvoiceCheck GROUP BY [Vendor] ORDER BY Washes DESC;
SELECT * FROM dbo.TaskExecutionLog WHERE TaskNumber = 25 ORDER BY 1 DESC;
```

## Not done yet

- **Invoice cost entry page, vendor list page, PDF invoice import:** the intranet side. See
  HANDOFF_ForIntranet_AssetWashes.md. The PDF import needs a sample invoice from each vendor.
- **Unit numbers:** stored as written (2054, 298). Matching them to TMT or TMW unit IDs (2054T and so on) can be added
  in a view when needed.
- **Vendor names to check:** "Multi" is kept as a vendor; confirm what it is. "California Sunshine" and "California
  Truck Wash" may be the same vendor (`usp_WashVendor_Merge`).
