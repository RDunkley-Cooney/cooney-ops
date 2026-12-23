# Ultramar price report: station prices, and our purchases against them (2026-12-23)

**The report (.xls):** price per litre by station, product and day. Only Ontario and Quebec are kept (`-UltramarPriceProvinces`).
- Its own table, `dbo.FuelStationPrice`, and not `dbo.FuelPrice`: that one is our own rates, used by broker chargeback, broker pay and the surcharges.
- `vFuelPriceCheck` compares each Ultramar purchase with the station's price (off when more than $0.10 apart). Data Health: `FUEL_PRICE_CHECK`.
- All 73 fills of Dec 1 - 23 equal the report, within a cent, with Saturday's price used on Monday. **Sunday is assumed the same: no Sunday fill seen yet.**
- 10 stations have Diesel listed with no tax at an unreal price (one marked CLOSED): stored, but not shown or compared.
- Dates can overlap; a price that changed is updated. Pulled every weekday, flagged late after 17:00 from Dec 28 (script 28, with the transaction log).

**Page:** Fuel Pricing > "External Stations" button (first deployed as "Ultramar stations"; renamed, with Fuel Pricing's date selections, the same day) (Summary by location tile), `/fuel/pricing/stations/`. Same access as Fuel Pricing, so nothing to register.

## Run order
Includes what was still to install from `DEPLOY_NOTES_20261223_UltramarTransactionLog.md` (second PS1, script 284, Declined Fuel Cards).
1. SSMS on CnySQL1: `27_FuelStationPrice.sql`. Holds its grants (import_svc, report_ro).
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_prices.ps1`, copy the new one in, `Unblock-File` it.
3. Drop the price report in `C:\Imports\FuelYard\Inbox`, not before step 2: the old script takes it for a Stinson file. Run Task 31.
4. SSMS: `Intranet/sql/284_Register-FuelDeclined.sql`.
5. lamp: back up, then drag `fuel`, `includes` and `it` onto `/var/www/intranet`.

6. SSMS: `28_UltramarDailySchedules.sql`.

## Check
Log: "14122 in the file, 3381 kept for ON / QC: 3381 new", then "73 purchase(s) compared with the price report, 0 billed at another price".

    SELECT PriceStatus, COUNT(*) AS Purchases FROM DBA.dbo.vFuelPriceCheck GROUP BY PriceStatus;

## Another supplier's prices
Load them in `dbo.FuelStationPrice` under their own Supplier: the page lists them and adds a supplier filter. Before that, `vFuelStationPrice` must
apply the weekend rule to Ultramar only, and `vFuelPriceCheck` needs that supplier's own link from a purchase to a station (it is Ultramar's now).
