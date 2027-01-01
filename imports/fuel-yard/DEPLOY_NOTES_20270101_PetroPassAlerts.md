# Petro-Canada card alerts (2027-01-01)

**The report (PDF, `ctlrd_-_7081539363-<date>.pdf`):** Petro-Canada's Exception Monitoring Report, sent when a card's use looks odd. First one: a card not used for
6 months or more bought 332.5 L for $601.50 on Dec 29, 2026. The import took it for a supplier invoice and moved it to the invoice Failed folder.
- Recognised by its title, not its name, and moved to `C:\Imports\FuelYard\PetroPassAlerts`.
- Stored in `dbo.FuelCardAuthorization` beside the refusals: Supplier 'PetroPass', Status 'Alert'. **Never a purchase:** the fill comes from the PetroPass purchase reports.
- The same alert twice is skipped. Another account's report, or a row that can't be read, goes to `PetroPassAlerts\Failed` and nothing of it is loaded.
- Only the "6 months" heading was seen so far. Any other heading is kept as written, so new kinds of alert load too.
- No schedule: it only comes when there is something to flag.

**Where it shows:** Declined Fuel Cards (Card alerts box, Clear / Undo, Check charges), the red bar on Fuel Reporting, Data Health `FUEL_CARD_ALERT`. 7 days, or until cleared.

## Run order
1. SSMS on CnySQL1: `40_PetroPassAlerts.sql`. It holds its grant.
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_alerts_20270101.ps1`, copy the new one in, `Unblock-File` it. (The live one is the repo's of 2026-12-25.)
3. lamp: back up, then drag `fuel`, `includes` and `it` (Intranet_20270101a.zip) onto `/var/www/intranet`. Not before step 1: the pages read the view's new column.
4. Drop the alert PDFs in `C:\Imports\FuelYard\Inbox` again and run Task 31.

## Check
Log: "Petro-Canada card alerts: 1 row(s), 1 new, 0 already loaded."

    SELECT AuthDateTime, CardLast4, HolderName, ErrorCode, Litres, MerchantAmount, Location FROM DBA.dbo.vFuelCardAuthorization WHERE Status = 'Alert';
