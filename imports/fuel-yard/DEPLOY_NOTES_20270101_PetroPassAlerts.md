# Petro-Canada card alerts (2027-01-01)

**The report (PDF, `ctlrd_-_7081539363-<date>.pdf`):** Petro-Canada's Exception Monitoring Report, sent when a card's use looks odd. First one: a card not used for
6 months or more bought 332.5 L for $601.50 on Dec 29, 2026. The import took it for a supplier invoice and moved it to the invoice Failed folder.
- Recognised by its title, not its name, and moved to `C:\Imports\FuelYard\PetroPassAlerts`.
- Stored in `dbo.FuelCardAuthorization` beside the refusals: Supplier 'PetroPass', Status 'Alert'. **Never a purchase:** the fill comes from the PetroPass purchase reports.
- The same alert twice is skipped. Another account's report, or a row that can't be read, goes to `PetroPassAlerts\Failed` and nothing of it is loaded.
- Only the "6 months" heading was seen so far. Any other heading is kept as written, so new kinds of alert load too.
- No schedule: it only comes when there is something to flag.

**Where it shows:** Declined Fuel Cards (Card alerts box, Clear / Undo, Check charges), the red bar on Fuel Reporting, Data Health `FUEL_CARD_ALERT`. 7 days, or until cleared.

**Was our truck at the pump? (Rob, 2027-01-01)** `usp_FuelCardAlertGpsCheck` (run by every import) compares each alert with the trucks' GPS (`vGPSPosition`), result in `dbo.FuelCardAlertGps`:
- The station's position comes from where our trucks stood at their earlier purchases there (2 or more within 1 km), so a station we hardly use gives "no GPS position for this station yet".
- At the pump: within 1 km, 20 minutes either side. The alert then stays on the page in green but is left out of the red bar and Data Health.
- Else: another truck of ours was there, the card's truck was too far away to have been there (100 km/h), or GPS can't tell. Looked at again every run for 14 days.
- The card's truck is the one on the purchase, else on the card's purchase before it.
- First alert checked by hand with `Look_CardAlertGps.sql`: truck 870 was at the pump, and the card had 7 purchases in Nov and Dec, so the "6 months" was wrong.

## Run order
1. SSMS on CnySQL1: `40_PetroPassAlerts.sql`. It holds its grants. Safe if the first version was already run.
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_alerts_20270101.ps1`, copy the new one in, `Unblock-File` it. (The live one is the repo's of 2026-12-25.)
3. lamp: back up, then drag `fuel`, `includes` and `it` (Intranet_20270101b.zip) onto `/var/www/intranet`. Not before step 1: the pages read the view's new column.
4. Drop the alert PDFs in `C:\Imports\FuelYard\Inbox` again and run Task 31.

## Check
Log: "Petro-Canada card alerts: 1 row(s), 1 new, 0 already loaded." and "card 0239, 2026-12-29 10:00: Truck 870 was at the pump."

    SELECT AuthDateTime, CardLast4, HolderName, ErrorCode, Litres, MerchantAmount, GpsResult, GpsText, LastUsedAt FROM DBA.dbo.vFuelCardAuthorization WHERE Status = 'Alert';

## Progress (2027-01-01)
Script 40, the new Import-FuelYard.ps1 and zip 20270101b are in; the Dec 29 alert is loaded. Its first run was with the version without the GPS check, so the GPS result comes with the next run.
Zip 20270101d (holds b and c too): a Clear button on each line of the red bar (people with Fraud Charges), less space above it on Fuel Reporting, and on Fraud Charges the
station, days since the card's visit before, a Pattern line when the list holds one card, and search by station or city. Check charges now goes back 90 days.

## Page footer in a PetroPass station name (2027-01-01)
Purchase Details by Date / by Card: when the last purchase on a page had a wrapped address, the PDF's page footer was added to it. Only Location was wrong.
1. `41_PetroPassStationNames.sql` in SSMS: cuts the footer off the rows already loaded (the grids list them).
2. Back up `C:\PS1\Import-FuelYard.ps1`, copy the new one in, `Unblock-File`. It stops at the page lines. Tested on made-up report lines only: the real PDF is not in the repo.
3. lamp: `includes` (Intranet_20270101e.zip), only page-notes.php: 20270101d was built without the "Pay for earlier days" note of 20261228d and would have taken it off.

Done 2027-01-01: script 41 (the grid listed 9 rows from the 26-Nov-2026 report, none left odd), the new Import-FuelYard.ps1, and the GPS check (card 0239: "Truck 870 was at the pump").
Zip 20270101d is on lamp. Left: zip 20270101e (one line of help text).
