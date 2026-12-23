# Ultramar card list, weekly (2026-12-23)

Ultramar's card list (`.xls`: No, Description, Status, Prompt, Time Slot, Note, Additional Info.) loads into `dbo.FuelCard`, next to Esso's. Expected every Monday by 17:00, from Mon, Dec 28, 2026.

- **Drop it** in `C:\Imports\FuelYard\Inbox` under any name. The next run recognises it, renames it `Ultramar_Cards_<date>.xls` and moves it to `Cards\Processed`.
- **Kept:** status (Active / Inactive / Canceled), who has the card (Note), description, and Additional Info. in Notes. Changes of status or holder go to `dbo.FuelCardHistory`. Not kept: Prompt and Time Slot.
- **Full card number:** the list has only the last 4 digits, so the import adds `000078170354` in front and checks the result:
  - Ultramar invoices: if any purchase's card starts differently, nothing is loaded.
  - our card register (the workbook's PIPELINE tab): a card with the same 4 digits but a different full number is not loaded, with a WARNING and a rejected row.
- **Also refused, whole file:** another account (not 10033113), a card listed twice, a status it doesn't know.
- **Differences** between Ultramar's list and our register are in `dbo.vFuelCardListCompare` and Data Health (`FUEL_CARD_COMPARE`): active on one and not the other, or a different driver.
- The existing check "Fuel card doesn't fit the card list" now covers Ultramar purchases too, from the first list loaded.

## Deploy
1. CnySQL1: run `14b_FuelCard_Ultramar.sql`. Its last grid should show only NumberStart `000078170354`. Don't re-run 14 or 15; they hold the same change for later.
2. SYSTEMS-PC: copy `Import-FuelYard.ps1` over `C:\PS1\Import-FuelYard.ps1`, then `Unblock-File` it. **Keep your `-AccessPath` line** (the pump database): the repo copy only has a placeholder, so copy that line from the old file into the new one first.
3. lamp: `Intranet/fuel/cards/index.php` and `Intranet/includes/page-notes.php` (card history for Ultramar, page notes).
4. Drop a list in the Inbox and let the import run.

The `.xls` is opened with Excel or the Access Database Engine on SYSTEMS-PC, as for Stinson's card file.

## Check
```sql
SELECT Status, COUNT(*) AS Cards, MAX(LastListedAt) AS ListDate FROM dbo.FuelCard WHERE Supplier = 'Ultramar' GROUP BY Status;
SELECT Issue, CardLast6, ListStatus, RegisterStatus, ListHolder, RegisterHolder FROM dbo.vFuelCardListCompare ORDER BY Issue, CardLast6;
```
