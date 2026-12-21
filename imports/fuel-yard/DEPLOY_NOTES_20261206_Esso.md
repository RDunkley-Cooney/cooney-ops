# Fuel yard import (Task 31): Esso card transactions and card lists (2026-12-06)

Esso's transaction export (`Transactions.xlsx`, sheet "Transaction") is now a daily fuel source, the same way PetroPass
is. Each day's file reaches back about 5 weeks, so most of its rows are already loaded. Those rows are skipped and logged as INFO.

## How a file is loaded

1. **Where to drop it:** put the file in **`C:\Imports\FuelYard\Esso`**. The next fuel yard run reads it and moves it to `Processed`.
   A file that fails goes to `Failed`.
2. **How the file is recognised:** by its column headings, not its name. `CardNumber`, `TransactionDate`,
   `TransactionTime`, `Vehicle`, `Quantity`, `PricePerUnit`, `DEF_QTY`, `DEF_AMT`, `SubTotal`, `TotalTax` and `Total` must be in row 1.
3. **Each product on a row is one purchase:**

   | Product | Litres from | Price from | `ProductType` |
   |---|---|---|---|
   | Diesel | `Quantity` | `PricePerUnit` (includes HST) | `Diesel` |
   | DEF | `DEF_QTY` | `DEF_PPU` | `DEF` |
   | Reefer | `RFR_QTY` | `RFR_PPU` | `Other` |

4. **Fields kept:**
   - **Time:** `TransactionDate` + `TransactionTime`. `POSTime` is Esso's clock, about 55 minutes later, and isn't used.
   - **Unit:** `Vehicle`.
   - **Card:** `CardNumber`, kept as text.
   - **Location:** "Esso, " followed by `LocationCity`, plus the province.
   - **Amounts:** the row's `SubTotal` and HST. When a row has more than one product, these are shared between them by amount.
5. **Where it goes:** **`dbo.FuelTransaction`**, `Source = 'Esso'`, `Direction = 'Truck'`. There is no transaction number, so the key is
   card + date and time + product + litres (as for PetroPass). A row already loaded is skipped.
6. **Not loaded:** oil, cash advances, fees and showers. These aren't fuel, but the log says when a file has any.
7. **A bad date:** a row whose date can't be read is a rejected row in the import detail. The rest of the file still loads.

## Matching to the Fuel Tax company's card file

The monthly card file (`Fuel_Details_…xlsx`, Task 3) lists the same purchases with Location `*EX*Esso…`.
`usp_FuelTransactionRefresh`, run at the end of every fuel yard run, now matches **Esso to the card file the same way it matches
PetroPass**:
- the same unit and product;
- litres within 1 L;
- the same day first, then 1 day apart;
- one to one, closest litres first.

The results show in the usual places:
- `MatchedToID` / `MatchStatus` on each row;
- `Counted` by the month's status. While a month is Open, the Esso rows count. Once it is Closed, the card file counts;
- `vFuelReconDetail`, as Channel `Esso` for both sides: `Matched`, `Qty differs`, `Daily only` (Esso had it, the card file
  doesn't), `Monthly only` or `Waiting for monthly`;
- `vFuelPurchaseAll` (Broker Pay Fuel Check), where an Esso purchase missing from a loaded card file has `OnCardFile = 0`.

## Card lists (weekly)

Esso's `Active_Cards_.xlsx` and `In-Active_Cards_.xlsx` downloads now load into a card register.

- **Where to drop them:** **`C:\Imports\FuelYard\Cards`** (moved to `Processed` / `Failed` like the others). Both lists can go in together.
- **Recognised by:** the headings `Number`, `Vehicle_Number` and `Card_Status`. The supplier comes from the card prefix (`708305` = Esso).
- **Where it goes:** **`dbo.FuelCard`**, one row per card (truck, driver, status, first / last listed). Every change (new card, truck, status, driver)
  is logged in **`dbo.FuelCardHistory`**, dated by the file's download time. An older list never overwrites a newer one.
- **What it's used for:**
  - an Esso or Stinson purchase with no unit gets the card's truck from the list (step 4 in `usp_FuelTransactionRefresh`, script 07);
  - **`vFuelCardCheck`** lists purchases on a card that is **inactive**, **not on any list**, or by a truck that **isn't the card's truck** on the list.
    Only purchases from the first list loaded onward are judged.

## So nothing is missed (data checks)

| What | Where it shows | Flags |
|---|---|---|
| `ESSO_TRANSACTIONS` | Feed status (file) | the daily Transactions.xlsx didn't arrive, by its learned arrival pattern |
| `DATA_ESSO` | Feed status (data) | Esso purchase days stopped coming |
| `FUEL_CARD_LISTS` | Feed status (file) | the weekly card lists didn't arrive |
| `FUEL_CARD` | Data Health, Medium, owner IT | a card in the last 30 days that is inactive, not listed, or on another truck (one line per card) |

The feed rows show Learning until they have enough deliveries, then Overdue when a file is later than usual.

## Sample cross-check (Transactions.xlsx against the two lists)

- **1 card not on either list:** card ending 029329, used by unit 860.
- **5 cards on the inactive list still in use:** the cards ending 0640 listed as trucks 101 to 105, and 049335 (unit 2065).
- **2 trucks differ from the list:** 049327 (bought by 2062, listed 2064) and 039377 (bought by 2065, listed 2368).

These will be on the Data Health list once both files load. Inactive is only judged from the day a card is first seen inactive, so the first week's list sets the baseline.

## Files

| File | Where | Change |
|---|---|---|
| `Import-FuelYard.ps1` | SYSTEMS-PC (the Task 31 script, `C:\PS1\Import-YardFuel.ps1`) | the Esso reader (new `-EssoPath` folder) |
| `sql/07_FuelTransaction.sql` | CnySQL1 / DBA | Esso is included in the card file matching |
| `sql/08_FuelReconciliation.sql` | CnySQL1 / DBA | the `Esso` channel |
| `sql/10_FuelRecon_DEF.sql` | CnySQL1 / DBA | Esso DEF is included in the daily cardlock litres |
| `sql/13_BrokerFuelCheck_Views.sql` | CnySQL1 / DBA | Esso is included in `vFuelPurchaseAll` / `vFuelLoadedThrough` |
| `sql/14_FuelCard.sql` | CnySQL1 / DBA | **new**: the card register, `vFuelCard`, `vFuelCardCheck`, the `FUEL_CARD` Data Health check |
| `checks/feed-deliveries/sql/01_FeedDelivery.sql` | CnySQL1 / DBA | the Esso file and data feeds and the card list feed on the feed status page |

## Deploy

1. **CnySQL1:** run **07**, then **08**, **10**, **13** and **14**.
   - 07 ends by running the refresh (step 4 waits until 14 has created `FuelCard`).
   - All five are safe to re-run.
2. **SYSTEMS-PC:**
   - Copy `Import-FuelYard.ps1` over the Task 31 script (`C:\PS1\Import-YardFuel.ps1`).
   - Keep your `-AccessPath` setting.
   - The ImportExcel module is already installed there for the Yard Fuel workbook.
3. **Folders:** create `C:\Imports\FuelYard\Esso` and `C:\Imports\FuelYard\Cards` (the script makes `Processed` / `Failed`).
4. **First file:** drop `Transactions.xlsx` in `C:\Imports\FuelYard\Esso` and wait for the next run, or run the task.
   The sample file has 100 rows from Oct 27 to Nov 30: 84 diesel (34,517 L) and 16 DEF (571 L).
5. **Card lists:** drop both lists in `C:\Imports\FuelYard\Cards`. The sample lists hold 17 active and 16 inactive cards.
6. **After those first loads:** run **`01_FeedDelivery.sql`** so the feed status page gets the Esso and card list feeds. The data feed is
   only added once Esso data exists. Then re-run the end of **07** (`EXEC dbo.usp_FuelTransactionRefresh;`) so units are filled from the card list.
7. **Check:**

   ```sql
   SELECT MatchStatus, ProductType, COUNT(*) AS Rows, SUM(Litres) AS Litres
   FROM dbo.FuelTransaction WHERE Source = 'Esso' GROUP BY MatchStatus, ProductType ORDER BY MatchStatus, ProductType;
   SELECT * FROM dbo.vFuelReconDetail WHERE Channel = 'Esso' AND ReconStatus <> 'Matched' ORDER BY TransDate DESC;
   ```

   October should be mostly `Match`, because its card file is loaded. November will show `Waiting for monthly` until
   November's card file arrives.

   ```sql
   SELECT Supplier, Status, COUNT(*) AS Cards FROM dbo.FuelCard GROUP BY Supplier, Status;
   SELECT Issue, CardNumber, PurchaseUnit, CardUnit, CardStatus, COUNT(*) AS Purchases
   FROM dbo.vFuelCardCheck GROUP BY Issue, CardNumber, PurchaseUnit, CardUnit, CardStatus ORDER BY Issue, CardNumber;
   ```

## Not checked

The reader was run on the sample file:
- all 100 rows were read, with no unread dates and no non-fuel charges;
- the keys are all unique;
- amounts add up: litres × price = Total, and SubTotal + HST = Total.

The card list reader was run on both sample lists (17 active, 16 inactive, all Esso).

The database steps and Windows PowerShell 5.1 have not been run here.
