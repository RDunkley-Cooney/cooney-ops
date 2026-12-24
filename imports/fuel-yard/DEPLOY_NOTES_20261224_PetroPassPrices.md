# Petro-Canada station prices (2026-12-24)

**The files:** Petro-Canada's Petro-Pass price lists, .csv, one for diesel (D1) and one for DEF (EF), account 7081539363, Ontario and Quebec. Pulled every weekday.
- Both download as `7081539363.csv`. The import tells them apart from the heading and names them `PetroPass_Prices_Diesel_<as of date>` / `_DEF_`.
- Stored in `dbo.FuelStationPrice` (Supplier 'PetroPass'), PriceDate = the "As of" day. Base price, FET, road tax and price before sales tax each have a column.
- Listed before GST / HST and QST. The import adds them (ON 13%, QC 14.975%), so the prices compare with Ultramar's.
- Another account, an unreadable row, or parts that don't add up: nothing from that file is loaded; it goes to Failed.

**Where it shows:** Fuel Pricing > External Stations, supplier drop-down. Late after 17:00 from Dec 28 (Feed deliveries).

**Not yet:** our Petro-Canada purchases against these prices. The purchase reports have an address, not a site number; the declined report has both (site numbers match the
price list). The second list script 34 shows is for setting that up.

## Run order
1. SSMS on CnySQL1: `34_PetroPassPrices.sql` (holds its grants).
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_petroprices.ps1`, copy the new one in, `Unblock-File` it.
3. Drop both files in `C:\Imports\FuelYard\Inbox`, not before step 2 (the old script puts them in `Inbox\Unknown`). Run Task 31.
4. lamp: back up, then drag `fuel` and `includes` (Intranet_20261224.zip) onto `/var/www/intranet`.

## Check
Log: "PetroPass_Prices_Diesel_2026-12-24.csv: Petro-Canada Diesel prices for 2026-12-24: 105 station(s): 105 new" and DEF 62.

    SELECT ProductName, Province, COUNT(*) AS Stations, MIN(PriceExSalesTax) AS Lowest, MAX(PriceDate) AS Newest FROM DBA.dbo.FuelStationPrice WHERE Supplier = 'PetroPass' GROUP BY ProductName, Province;
