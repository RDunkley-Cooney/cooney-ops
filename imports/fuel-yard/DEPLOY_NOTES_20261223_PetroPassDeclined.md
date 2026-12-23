# Petro-Canada declined swipes (2026-12-23)

**The report (Excel, downloads as `Report.EXCELOPENXML`):** Petro-Canada's Declined Transaction Report, account 7081539363. Every PetroPass swipe refused.
- It ignores the dates chosen on the site: the sample asked for Dec 1 - 23 and had 177 rows back to Sep 4, 2025. Rows already loaded are skipped.
- Stored in `dbo.FuelCardAuthorization` with Ultramar's refusals (Supplier 'PetroPass', Status 'Denied', TrxType 'Declined'). Never a purchase.
- Last 4 digits of the card only. "Filled up since?" compares them with the PetroPass purchases (`LastFillAt` in `vFuelCardAuthorization`).
- Another account's report is refused and goes to Failed.

**Where it shows:** red bar on Fuel Reporting, Declined Fuel Cards (new supplier choice), the card's detail on Fuel Cards, Data Health `FUEL_CARD_DENIED`.
The red bar has room for five: cards with no fill since come first.

**Pulled every weekday,** flagged late after 17:00 from Dec 28 (script 30).

## Run order
1. SSMS on CnySQL1: `29_PetroPassDeclined.sql`. Holds its grants (report_ro, import_svc).
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_petrocan.ps1`, copy the new one in, `Unblock-File` it.
3. Drop the report in `C:\Imports\FuelYard\Inbox` as downloaded, not before step 2: the old script puts it in `Inbox\Unknown`. Run Task 31.
4. lamp: back up, then drag `fuel` and `includes` onto `/var/www/intranet`. Not before step 1: the pages read the view's new column.
5. SSMS: `30_PetroPassDeclinedSchedule.sql`.

## Check
Log: "PetroPass refused swipes 2025-09-04 to 2026-12-22: 177 row(s), 177 new, 0 already loaded."

    SELECT Supplier, COUNT(*) AS Refused, MAX(AuthDateTime) AS Newest FROM DBA.dbo.vFuelCardAuthorization WHERE Status = 'Denied' GROUP BY Supplier;
