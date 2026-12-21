# Handoff to Intranet chat: Asset wash payables (2026-10-26)

A payables area for truck and trailer washes, set up like IT payables:
- a vendor list;
- invoices, with cost entered afterwards;
- the units on each invoice.

Everything is on **CnySQL1, database DBA**.

## What exists
- **Upload page `/asset-washes/`** (`/var/www/intranet/asset-washes/index.php` + `asset_washes_lib.php`): uploads
  the truck or trailer wash log (Date, Unit, Invoice, Vendor; one sheet per year) and shows a vendor summary. It
  logs to the Task tables as Task 25 (`ImportAssetWashes`).
  - **Put an "Import" button for it on the main intranet page**, next to the other imports. Restyle freely, but keep
    the call to `wash_import_upload($tmp, $name, $user)` and the form fields `file` and `csrf`.
- **Logins:**
  - `wash_upload` (`WASH_DB_USER` / `WASH_DB_PASS` in `/var/www/intranet/config/config.php`): runs the procs below.
    It can't write to the tables directly.
  - `report_ro`: read-only.
- **Login protection:** these pages write, so put them behind the intranet login.

## Tables

### dbo.WashVendor: the vendor list (like IT payables)
| Column | Type | Notes |
|---|---|---|
| VendorID | int identity | PK |
| VendorName | varchar(100) | unique; as on the wash log ("HydraForce - Brantford") |
| Address1, Address2 | varchar(100) | |
| City | varchar(60) | |
| Province | varchar(20) | |
| PostalCode | varchar(10) | |
| ContactName | varchar(100) | |
| Phone | varchar(30) | |
| Email | varchar(100) | |
| TruckRate, TrailerRate | decimal(10,2) | optional price per wash before fuel / tax |
| Active | bit | |
| Notes | varchar(500) | |
| AddedDateTime, UpdatedDateTime | datetime | |
| UpdatedBy | varchar(100) | |

Seeded with the 16 names on the logs; address / contact / phone are blank for now.

### dbo.WashVendorAlias
`AliasName` (PK) → `VendorID`. Other spellings of a vendor's name.

### dbo.WashInvoice: one row per vendor invoice
| Column | Type | Notes |
|---|---|---|
| InvoiceID | int identity | PK |
| VendorID | int | FK; unique with InvoiceNumber |
| InvoiceNumber | varchar(30) | as written; `NOINV-yyyymmdd` when the log had none |
| NoInvoiceNumber | bit | 1 = NOINV placeholder |
| InvoiceDate | date | from the invoice (keyed / PDF); blank until then |
| FirstWashDate, LastWashDate | date | from the lines |
| TruckUnits, TrailerUnits, UnitCount | int | |
| Amount | decimal(12,2) | washes, before fuel surcharge and tax |
| FuelSurcharge | decimal(12,2) | |
| Tax | decimal(12,2) | HST |
| Total | decimal(12,2) | |
| CostSource | varchar(10) | Keyed / PDF; NULL = no cost yet |
| CostEnteredBy, CostEnteredOn | varchar(100), datetime | |
| Notes | varchar(500) | |
| SourceFile | varchar(260) | the wash log that first listed it |
| ImportDateTime, UpdatedDateTime | datetime | |

### dbo.WashLine: one row per unit washed
| Column | Type | Notes |
|---|---|---|
| LineID | int identity | PK |
| InvoiceID | int | FK |
| AssetType | varchar(7) | Truck / Trailer |
| Unit | varchar(10) | as on the log: 2054, 298 |
| WashDate | date | |
| Occurrence | tinyint | 2 = the same unit, date and invoice listed twice |
| SheetName, SourceRow, SourceFile | | where it came from |
| ImportDateTime | datetime | |

Indexes: unique (InvoiceID, AssetType, Unit, WashDate, Occurrence); (AssetType, Unit, WashDate); (WashDate).

## Views
- **`dbo.vWashLineCost`:** one row per wash line.
  - **Identifiers:** `[Vendor]`, `[Invoice Number]`, `[Invoice Date]`, `[Asset Type]`, `Unit`, `[Wash Date]`,
    `[Units On Invoice]`.
  - **The split:** `[Vendor Rate]` and `[Split Method]`. "Vendor rate" means the vendor has a rate for every asset type
    on the invoice; otherwise it's "Even split".
  - **The line's share:** `[Wash Amount]`, `[Fuel Surcharge]`, `[Tax]`, `[Total]`, and `[Has Cost]`.
- **`dbo.vWashInvoiceCheck`:** one row per invoice.
  - **The invoice:** vendor, number, dates, Trucks / Trailers / Units, Amount, `[Fuel Surcharge]`, Tax, Total,
    `[Cost Source]`.
  - **The checks:** `[Total Per Unit]`, `[Rate Expected]`, `[Rate Difference]`, and `[Cost Status]`:
    - `No cost`;
    - `Check`: tax isn't 13% of amount + fuel, total isn't amount + fuel + tax, or the amount is off the rates by more
      than $1;
    - `OK`.

## Procs for the pages (login wash_upload)
- **`dbo.usp_WashInvoice_SetCost`:** saves an invoice's cost. Parameters: `@VendorName`, `@InvoiceNumber`,
  `@InvoiceDate`, `@Amount`, `@FuelSurcharge`, `@Tax`, `@Total` (NULL = sum), `@CostSource` ('Keyed' / 'PDF'),
  `@Notes`, `@EnteredBy`.
  - Finds the invoice by vendor name (or alias) and number, and creates the header if it isn't there yet.
  - Returns `InvoiceID`, `Action`.
- **`dbo.usp_WashVendor_Save`:** adds a vendor (`@VendorID` NULL) or updates one. Parameters: `@VendorID`,
  `@VendorName`, `@Address1`, `@Address2`, `@City`, `@Province`, `@PostalCode`, `@ContactName`, `@Phone`, `@Email`,
  `@TruckRate`, `@TrailerRate`, `@Active`, `@Notes`, `@UpdatedBy`.
- **`dbo.usp_WashVendor_Merge @FromVendorID, @ToVendorID`:** merges two names for one vendor. It moves the invoices and
  keeps the old name as an alias.
- **pdo_dblib binding:** values are bound as strings. Pass amounts as `"123.45"` and dates as `"2026-10-26"`. Use
  `CAST(... AS INT)` wherever a bound value is used in arithmetic.

## Pages to build
1. **Vendors**, like the IT payables vendor list: a table of WashVendor with an edit form (address, contact, phone,
   email, rates, active, notes) saving through `usp_WashVendor_Save`, an Add button, and a "Merge into…" action
   (`usp_WashVendor_Merge`).
2. **Wash invoices**: `vWashInvoiceCheck` with filters for vendor, date range and Cost Status. "No cost" goes first,
   so the backlog is visible.
   - Clicking an invoice shows its units (WashLine / vWashLineCost) and a cost form: Invoice Date, Amount, Fuel
     Surcharge, Tax, Total, Notes. The form calculates Tax at 13% and the Total, both editable, and saves with
     `usp_WashInvoice_SetCost` and `@CostSource = 'Keyed'`.
   - Show Rate Expected next to Amount when the vendor has rates.
3. **Unit wash history**: pick Truck or Trailer and a unit, then list its washes from `vWashLineCost` with the cost
   share, plus a count and cost per month or year.
4. **Import buttons** on the main intranet page: the wash log upload now, and later a PDF invoice upload. The PDF
   upload would read the vendor, invoice #, date, amount, fuel surcharge and tax, show them for review, then save
   through `usp_WashInvoice_SetCost` with `@CostSource = 'PDF'`. It needs a sample invoice PDF from each vendor; not
   built yet.

Usual conventions: friendly dates, amounts at 2 decimals, `CONVERT(varchar(10), col, 120)` for dates through
pdo_dblib.

## Data notes
- **History:** trucks 2020-2026 (6,952 washes, 1,004 invoices) and trailers 2022-2025 (1,911 washes, 154 invoices).
- **Unknown vendor:** the 2020-2021 truck washes have no vendor and are under **Unknown**.
- **Placeholder invoices:** 200 lines with no invoice # are grouped as NOINV-yyyymmdd.
- **Invoice numbers repeat between vendors:** #4841 is used by both HydraForce and Done-Right. Always identify an
  invoice by vendor + number.
- **Vendor names to check:**
  - "Multi" is on the truck log as a vendor; to be confirmed.
  - "California Sunshine" and "California Truck Wash" may be one vendor.
