# Petro-Canada station prices (2026-12-24)

**The files:** Petro-Canada's Petro-Pass price lists, .csv, one for diesel (D1) and one for DEF (EF), account 7081539363, Ontario and Quebec. Pulled every weekday.
- Both download as `7081539363.csv`. The import tells them apart from the heading and names them `PetroPass_Prices_Diesel_<as of date>` / `_DEF_`.
- Stored in `dbo.FuelStationPrice` (Supplier 'PetroPass'), PriceDate = the "As of" day. Base price, FET, road tax and price before sales tax each have a column.
- Listed before GST / HST and QST. The import adds them (ON 13%, QC 14.975%), so the prices compare with Ultramar's.
- Another account, an unreadable row, or parts that don't add up: nothing from that file is loaded; it goes to Failed.

**Where it shows:** Fuel Pricing > External Stations, supplier drop-down. Late after 17:00 from Dec 28 (Feed deliveries).

**Our purchases against the lists (script 36):** `dbo.vFuelPetroPassFill`. The purchase reports give an address, not a site: `dbo.FuelStationAddress` says which station it is (house number +
city). A new address needs a row there; until then its purchases count as "no price list for that day". A list covers a purchase when its price was already in effect then (`EffectiveAt`),
so DEF compares back to June and diesel from Dec 24. Not on Data Health until we have seen that Petro-Canada bills by the list.

**DEF on Petro-Canada's Fuel Pricing Report** gives a Fuel $ of 0.00 with the HST taken off it, so SubTotal and PriceBeforeTax came in negative (34 fills, Nov 25 - Dec 22: -192.25
instead of 1,478.96). What we paid and the HST were right: all 42 DEF fills since Nov 16 match the list price. SubTotal is now Amount - HST (- PST); PricedAmount stays 0, as reported.
Fills without tax details (84 DEF before Nov 25) are left as they are.

## Run order
1. SSMS on CnySQL1: `34_PetroPassPrices.sql` (holds its grants). Run 2026-12-24.
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_petroprices.ps1`, copy the new one in, `Unblock-File` it.
3. Drop both files in `C:\Imports\FuelYard\Inbox`, not before step 2 (the old script puts them in `Inbox\Unknown`). Run Task 31.
4. lamp: back up, then drag `fuel` and `includes` (Intranet_20261224.zip) onto `/var/www/intranet`.
5. SSMS: `35_PetroPassDeclinedEmpty.sql`. A declined report without declines ("NO TRANSACTIONS FOUND") has no headings and went to `Inbox\Unknown`; the import now takes it as
   delivered with no data. The Dec 24 report did keep to its chosen dates (Dec 23 only), unlike the first one: after a weekend or holiday, choose dates back to the last pull.
6. SSMS: `36_PetroPassPriceCheck.sql`, **then** lamp: `fuel` and `includes` (Intranet_20261224b.zip). External Stations: supplier, province and product now apply to both tiles.
7. SYSTEMS-PC: rename the import to `Import-FuelYard_before_def.ps1`, copy the new one in, `Unblock-File`; **then** SSMS: `37_PetroPassDefBeforeTax.sql` (run 2026-12-24: 34 fills, 0 negative, SubTotal 1,478.96).

## Check
Log: "PetroPass_Prices_Diesel_2026-12-24.csv: Petro-Canada Diesel prices for 2026-12-24: 105 station(s): 105 new" and DEF 62.

    SELECT ProductName, Province, COUNT(*) AS Stations, MIN(PriceExSalesTax) AS Lowest, MAX(PriceDate) AS Newest FROM DBA.dbo.FuelStationPrice WHERE Supplier = 'PetroPass' GROUP BY ProductName, Province;
