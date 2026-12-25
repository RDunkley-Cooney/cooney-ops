# Petro-Canada declined swipes (2026-12-23)

**The report (Excel, downloads as `Report.EXCELOPENXML`):** Petro-Canada's Declined Transaction Report, account 7081539363. Every PetroPass swipe refused.
- It ignores the dates chosen on the site: the sample asked for Dec 1 - 23 and had 177 rows back to Sep 4, 2025. Rows already loaded are skipped.
- Stored in `dbo.FuelCardAuthorization` with Ultramar's refusals (Supplier 'PetroPass', Status 'Denied', TrxType 'Declined'). Never a purchase.
- Last 4 digits of the card only. "Filled up since?" compares them with the PetroPass purchases (`LastFillAt` in `vFuelCardAuthorization`).
- Another account's report is refused and goes to Failed.
- **As a PDF (2026-12-25):** an empty one (NO TRANSACTIONS FOUND) counts as delivered. One with swipes goes to Failed, asking for the Excel download. Before this it was sorted into Invoices.

**Where it shows:** red bar on Fuel Reporting, Declined Fuel Cards (new supplier choice), the card's detail on Fuel Cards, Data Health `FUEL_CARD_DENIED`.
The red bar has room for five: cards with no fill since come first.

**From 2026-12-25 Petro-Canada e-mails it daily in Excel, the full month each time.** Drop the attachment, not the e-mail (any e-mail in the Inbox is taken as FCA). To check: the last day of a month may
need a report pulled by hand on the 1st, and the PDF for Dec 1 - 25 was empty although swipes up to Dec 22 were already loaded.

**Pulled every weekday,** flagged late after 17:00 from Dec 28 (script 30).

**Driver names (script 31):** looked up in `dbo.DriverAssetInfo` and shown one way, "First Last", on the page, the red bar, Fuel Cards and Data Health.
Not on the list: our card register's holder when the supplier gave no name or misspelled it, else the supplier's name, tidied. The view's `ReportName` / `NameFrom` show which.
**Page:** supplier drop-down, clickable pills, supplier and card number in their own columns.

## Run order
1. SSMS on CnySQL1: `29_PetroPassDeclined.sql` (run 2026-12-23), `30_PetroPassDeclinedSchedule.sql`, `31_DeclinedDriverNames.sql`. They hold their grants.
2. SYSTEMS-PC: rename `C:\PS1\Import-FuelYard.ps1` to `Import-FuelYard_before_petrocan.ps1`, copy the new one in, `Unblock-File` it.
3. Drop the report in `C:\Imports\FuelYard\Inbox` as downloaded, not before step 2: the old script puts it in `Inbox\Unknown`. Run Task 31.
4. lamp: back up, then drag `fuel` and `includes` onto `/var/www/intranet`. Not before step 1: the pages read the view's new column.
5. SSMS: `32_FuelCardDriverAlias.sql`: names suppliers write differently (Don Young = Donald Young), in `dbo.FuelCardDriverAlias`. The "Amrit Singh #835 / #844" cards show
   whoever is on that truck in the driver list now (Rob, 2026-12-23), so past refusals follow a truck change too.
6. lamp: back up, then drag `fuel` and `includes` (Intranet_20261223g.zip) onto `/var/www/intranet`: the Possible misuse pill (3+ wrong PINs in a day, or tried after the card was
   turned off) and the Check charges link to Fraud Charges, which now takes "card 0170" in its search. The two pages stay separate: other access, other job.
7. SSMS: `33_FuelCardDeclinedClear.sql`, **then** lamp: `fuel` and `includes` (Intranet_20261223h.zip); the pages read the view's new columns. Clear / Undo on Declined Fuel Cards, for
   people with Fraud Charges: the card leaves the red bar, Possible misuse and Data Health until it is refused again. Kept in `dbo.FuelCardDeclinedClear`; written by fuel_editor.

## Check
Log: "PetroPass refused swipes 2025-09-04 to 2026-12-22: 177 row(s), 177 new, 0 already loaded."

    SELECT Supplier, COUNT(*) AS Refused, MAX(AuthDateTime) AS Newest FROM DBA.dbo.vFuelCardAuthorization WHERE Status = 'Denied' GROUP BY Supplier;

Names not on the driver list:

    SELECT DISTINCT Supplier, CardLast4, ReportName, HolderName, NameFrom FROM DBA.dbo.vFuelCardAuthorization WHERE Status = 'Denied' AND ISNULL(NameFrom, '') <> 'Driver list';
