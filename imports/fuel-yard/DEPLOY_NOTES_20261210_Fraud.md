# Fuel fraud charges left out of reporting, and back-dated ProFuel rows (2026-12-10)

## 1. Fraud charges (Intranet's Fraud Charges page, `dbo.FuelTransactionFraud`)

**How it works:**
- **The flag:** `dbo.FuelTransaction.IsFraud` (new column) is 1 for:
  - each charge marked;
  - its `LinkedToID`, when that row exists;
  - the same purchase in the other tier (`MatchedToID`, e.g. the card file row of a PetroPass charge).
- **Fraud rows are never Counted**, and every report view below leaves them out.
- **Finding a marked charge:** by its `FuelTransactionID` when that ID still points at the same charge (same source, date
  and litres). Otherwise, after a full reload, by Source + date + card + document + litres + amount.
  `dbo.vFuelTransactionFraudMatch` shows how each one was found: `ID` / `Details` / `Not found`.
- **When it takes effect:** `dbo.usp_FuelFraudApply` sets the flag. The hourly refresh runs it. The Intranet can run
  `EXEC dbo.usp_FuelFraudApply;` right after marking or unmarking a charge, so reports change straight away
  (fuel_editor and reporting_svc have EXECUTE).
- **Nothing raw is changed:** the raw tables stay as they are, and an unmarked charge comes straight back.

**Views changed:**

| Script | View | Change |
|---|---|---|
| 07 | `vFuelTransaction` | fraud rows left out |
| 07 | `vFuelTransactionMonth` | fraud rows left out (and never Counted) |
| 08 | `vFuelReconDetail`, `vFuelReconMonth`, `vFuelMonth` | fraud rows left out |
| 08 | `vFuelReconTruck` | fraud rows left out; tax grid litres net of fraud |
| 08 | `vFuelReconTank` | fraud yard pump rows left out |
| 10 | `vFuelReconTankDEF`, `vFuelReconTruckDEF` | fraud rows left out |
| 13 | `vFuelPurchaseAll` (Broker Pay Fuel Check) | fraud rows left out |
| 13 | `vFuelDetailVsTax` | card file and tax grid both net of fraud |
| 14 | `vFuelCard`, `vFuelCardCheck` | fraud rows left out |
| 15 | `vFuelCardUnit`, `vFuelCardUsage` | fraud rows left out |

**New (script 17):**
- **`vFuelTransactionFraudMatch`:** each marked charge and the row it resolves to now.
- **`vFuelDetailNet`:** `dbo.FuelDetail` without the fraud purchases. Same columns, so Fuel Summary can read it in place
  of `FuelDetail`.
- **`vFuelTaxFraud`:** fraud litres and amount per unit, month, fuel and province. Each purchase is counted once: the
  card file row when there is one, else the daily row.
- **`vFuelTaxDataNet`:** `dbo.FuelTaxData` with every column, one row per grid row, so a page can read it in place of
  the table. `TotalLitres`, `TotalGallons` and the economy columns are net of the fraud litres. Extra columns:
  `GridLitres` (the grid's own figure), `FraudPurchases`, `FraudLitres`, `FraudAmount`, `NetLitres`, `MonthStart`,
  `FuelKind`. The grid has no $ columns.
- **`vFuelTransactionFraudMatch` columns:** `FuelTransactionID` (as marked, also as `MarkedID`), `Source`, `TransDate`,
  `CardNumber`, `DocumentNo`, `Litres`, `Amount`, `LinkedToID`, `CurrentID`, `MatchedBy`.

**Not changed:**
- **`vFuelYardTrans` (script 03):** the hourly refresh builds the yard pump rows from it, so dropping rows there would
  delete and re-add them every hour. Yard pump fraud is left out through `vFuelTransaction` (Source 'YardPump') and the
  reconciliation views. Pages that read `vFuelYardTrans` directly should switch to `vFuelTransaction`.
- **`vPNetFuelFill` (script 11) and `vFuelYardMonthCheck` (03):** these compare truck fill-ups and pump rows to
  purchases. A fraud charge isn't a fill of our truck, so it rarely matches one. They can be changed if a case shows up.

**Deploy (CnySQL1, in this order):**
1. **07:** adds `IsFraud` and the fraud step in the refresh. 07 ends with a full refresh.
2. **17:** after `dbo.FuelTransactionFraud` exists. It applies the marks.
3. **08, 10, 13, 14, 15:** they read 17's views.

**Check:**
```sql
SELECT MatchedBy, COUNT(*) FROM dbo.vFuelTransactionFraudMatch GROUP BY MatchedBy;
SELECT Source, COUNT(*) AS FraudRows, SUM(Litres) AS Litres FROM dbo.FuelTransaction WHERE IsFraud = 1 GROUP BY Source;
```

## 2. ProFuel rows keyed with an earlier date (Import-FuelYard.ps1)

The import read ProFuel's TransAll from the last day already loaded on. A delivery keyed in later with an earlier date
was never read. It now also reads every row added since the last run (Access ID above the highest loaded), whatever
its date.

**To load the ones missed so far:** run once by hand with `-Full`:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File C:\PS1\Import-FuelYard.ps1 -Full
```
Rows already loaded are skipped, or updated if they changed. Then
`EXEC dbo.usp_FuelYardReceivedRefresh;` (or wait for the hourly run).
