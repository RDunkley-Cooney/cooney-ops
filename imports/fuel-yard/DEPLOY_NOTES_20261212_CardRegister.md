# Card register workbook import, with encrypted PINs (2026-12-12)

The office's card workbook ("2025 CTL Credit Cards.xlsx") loads into `dbo.FuelCardRegister`, one row per card. It has the tabs PETRO, PIPELINE (Ultramar), SHELL, STINSON and ESSO. Each card row holds:
- the supplier and the full card number (the prefix plus the last digits);
- the holder and driver type (Comp / OO / DS);
- the truck (Esso tab only);
- the date issued, the status (Active / Inactive) and the notes.

## PINs (script 21)
The current PIN ("NEW PIN") and the old PIN ("OLD PIN" / "PIN") are stored **encrypted** in `dbo.FuelCardPin` (AES-256; the key is protected by a certificate and the database master key).
- **Who can read them:** no login can read the table. PINs are only stored through `usp_FuelCardPinSet` and read through `usp_FuelCardPinGet`.
- **Logging:** every view and every change is logged in `FuelCardPinLog` (who, when, which card; never the PIN).
- **The import:** it passes the PINs straight to `usp_FuelCardPinSet` and never writes them to a log or file.
- **The Intranet:** it connects with one login for everybody, so it needs its own **"View fuel card PINs" permission**, checked before it calls `usp_FuelCardPinGet` with the user's name.

**One-time setup:** script 21 needs a database master key in DBA. If DBA doesn't have one, the script stops and says so. Create it in SSMS by typing a strong password that you keep in your password manager, without saving it into the script:
```sql
USE DBA; CREATE MASTER KEY ENCRYPTION BY PASSWORD = '<your password>';
```
Then back up the certificate (the command is at the end of script 21). A restored copy of DBA on another server can't read the PINs without that backup.

Once the PINs are in, the spreadsheet is the weak spot. Keep it locked down, or remove its PIN columns once the Intranet list takes over.

## Loading
- **Dropping the workbook:** it goes in `C:\Imports\FuelYard\Inbox`. It's recognised by the NAME / CREDIT CARD NUMBER / STATUS headings and sorted into `C:\Imports\FuelYard\CardRegister`.
- **What a load changes:** each load updates the workbook's cards in place (each keeps its ID and PIN), adds new ones, and removes cards no longer on the workbook. Re-drop it whenever it changes.
- **Later, the Intranet list:** the table is ready for it. A card the Intranet edits gets `Source = 'Intranet'`, and from then on the workbook load leaves it alone. Once every card is kept in the Intranet, stop dropping the workbook.

## Views
- `vFuelCardRegister` shows the register with the last 6 digits, and the holder as "First Last".
- `vFuelCardRegisterCheck` checks the register against the purchases:
  - **Used, not in register:** a card with purchases in the last 12 months that the register doesn't list.
  - **Inactive card used:** a card marked Inactive with purchases in the last 90 days.
  - **Esso truck differs:** the register's truck isn't the one the card file put the last 90 days of fills in.
  - **Active, not used:** a card marked Active with no purchase in 12 months.
- `vFuelCardUsage` (script 15) has new columns: RegisterHolder, RegisterDriverType, RegisterTruck and RegisterStatus.

## Deploy
1. On CnySQL1, run `20_FuelCardRegister.sql`, then re-run `15_FuelCardUsage.sql`. Then run `21_FuelCardPin.sql`, creating the master key first if it asks.
2. Copy `Import-FuelYard.ps1` over `C:\PS1\Import-FuelYard.ps1` and run `Unblock-File` on it.
3. Drop the workbook in the Inbox and run Task 31. Then check:
   ```sql
   SELECT Supplier, Status, COUNT(*) AS Cards FROM dbo.FuelCardRegister GROUP BY Supplier, Status ORDER BY Supplier, Status;
   SELECT * FROM dbo.vFuelCardRegisterCheck ORDER BY Issue, Supplier, CardLast6;
   SELECT COUNT(*) AS CardsWithPin FROM dbo.FuelCardRegister R WHERE EXISTS (SELECT 1 FROM dbo.FuelCardPin P WHERE P.FuelCardRegisterID = R.FuelCardRegisterID);   -- run as admin
   ```
