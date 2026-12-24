# Petro-Canada driver list (2026-12-24)
Rob downloads it (`export.xlsx`, ag-grid export) every Monday and drops it in the Inbox. Loaded into `dbo.FuelCard` (Supplier `PetroPass`, 4-digit card, driver in HolderName).
- Only cards with a driver are on it. One that disappears becomes **Not listed** (history line, log line). More than 5 and more than 20% missing at once = a filtered download: warning, none marked.
- `Valid` = Active; any other status = Inactive, with their word in Notes. "Phone not verified" / "OTP off" also go in Notes. **Phone numbers are not loaded.**
- The file has no account number, so it can't be checked against ours.
- Data Health FUEL_CARD now covers Petro-Canada: a purchase from the first list's day on, with a card that isn't on it.
- On the first list: 65 cards, none of them the declined cards without a name (0114, 0210, 0241, 0254, 0256), nor 0158 / 0165.

## Run order
1. SSMS: `38_PetroPassDriverList.sql` (view, schedule; 1 grid, 2 rows).
2. SYSTEMS-PC: rename the import to `Import-FuelYard_before_drivers.ps1`, copy the new one in, `Unblock-File`.
3. Inbox: `export.xlsx`, run Task 31. Log: `card list, 65 card(s): 65 new`.
4. lamp: `fuel` and `includes` (Intranet_20261224c.zip): Fuel Cards status hover and Notes.

Steps 1 to 3 done 2026-12-24 (65 new). Of the 39 cards with purchases, only 0266 (one fill, Sep 25, truck 829) is not on the list; our register still has it Active.

No new grants (ALTER VIEW keeps them; the import uses `usp_FuelCardUpsert`).

## Check
    SELECT Status, COUNT(*) FROM dbo.FuelCard WHERE Supplier = 'PetroPass' GROUP BY Status;

## Fuel Cards layout (2026-12-24, later the same day)
lamp: `fuel` and `includes` (Intranet_20261224e.zip, which replaces 20261224c and d). Card list: headings line up with their values, columns fit their contents, litres always 2 decimals,
capitals in names tidied. Other trucks / Other drivers leave out the last truck and driver; List truck is now part of Assigned truck ("835 (List)"). Dates in Trucks and drivers fixed. No SQL.
Company filter (Rob, 2026-12-24): opens on Cooney Transport; Cooney Transit or Both companies at the top. A yard fob is Transit when more than half its fills have a driver
named "(Cooney Transit)" in the pump system. Display only: no data removed, Fuel Reconciliation unchanged.
