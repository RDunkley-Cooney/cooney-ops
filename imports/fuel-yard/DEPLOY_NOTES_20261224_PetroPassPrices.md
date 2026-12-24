# Petro-Canada station prices (2026-12-24)

**The files:** Petro-Canada's Petro-Pass price lists, .csv, one for diesel (D1) and one for DEF (EF), account 7081539363, Ontario and Quebec. Pulled every weekday.
- Both download as `7081539363.csv`. The import tells them apart from the heading and names them `PetroPass_Prices_Diesel_<as of date>` / `_DEF_`.
- Stored in `dbo.FuelStationPrice` (Supplier 'PetroPass'), PriceDate = the "As of" day. Base price, FET, road tax and price before sales tax each have a column.
- Listed before GST / HST and QST. The import adds them (ON 13%, QC 14.975%), so the prices compare with Ultramar's.
- Another account, an unreadable row, or parts that don't add up: nothing from that file is loaded; it goes to Failed.

**Where it shows:** Fuel Pricing > External Stations, supplier drop-down. Late after 17:00 from Dec 28 (Feed deliveries).

**Not yet:** our Petro-Canada purchases against these prices. The purchase reports have an address, not a site number; the declined report has both (site numbers match the
price list). The second list script 34 shows is for setting that up.

Address on our purchases -> site (from the declined report or the station's name; `*` = by name only):
615 Steeles Milton 42456, 5715 Ste Catherine St Isidore 22763, 3515 Hwy 89 Cookstown 22712, 1586 Centennial Kingston 42537, 2475 Energy Bowmanville 22726,
1 Summerstown Rd 42506*, 3070 Regent Sudbury 42509, 6086 Atlantic Mississauga 33250, 120 Macintosh Concord 42457, 555 Southdown Clarkson 42468, 5402 Hwy 11 Oro Medonte 41329,
740 Parkdale Hamilton 42475, 349 Kenora Hamilton 92010*, 9301 Hwy 50 Vaughan 42478, 1750 Alliance Pickering 42379*, 1741 London Line Sarnia 42467*, 7300 Dixie Mississauga 42511.
Purchases reach Dec 22, the first list is Dec 24: diesel can be compared once fills from Dec 24 on are loaded.

**Open: DEF on Petro-Canada's Fuel Pricing Report** (seen 2026-12-24). SubTotal and PriceBeforeTax are negative on every DEF fill, by exactly the HST on the list price
(1.3265 x 13% = 0.1724). The report seems to give DEF a Fuel $ of 0 and take the HST off it; the import stores it as given. Check Amount, HST and PricedAmount on those rows first.

## Run order
1. SSMS on CnySQL1: `34_PetroPassPrices.sql` (holds its grants). Run 2026-12-24.
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_petroprices.ps1`, copy the new one in, `Unblock-File` it.
3. Drop both files in `C:\Imports\FuelYard\Inbox`, not before step 2 (the old script puts them in `Inbox\Unknown`). Run Task 31.
4. lamp: back up, then drag `fuel` and `includes` (Intranet_20261224.zip) onto `/var/www/intranet`.
5. SSMS: `35_PetroPassDeclinedEmpty.sql`. A declined report without declines ("NO TRANSACTIONS FOUND") has no headings and went to `Inbox\Unknown`; the import now takes it as
   delivered with no data. The Dec 24 report did keep to its chosen dates (Dec 23 only), unlike the first one: after a weekend or holiday, choose dates back to the last pull.

## Check
Log: "PetroPass_Prices_Diesel_2026-12-24.csv: Petro-Canada Diesel prices for 2026-12-24: 105 station(s): 105 new" and DEF 62.

    SELECT ProductName, Province, COUNT(*) AS Stations, MIN(PriceExSalesTax) AS Lowest, MAX(PriceDate) AS Newest FROM DBA.dbo.FuelStationPrice WHERE Supplier = 'PetroPass' GROUP BY ProductName, Province;
