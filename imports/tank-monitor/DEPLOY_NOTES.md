# Yard tank monitor import (Task 32): Deploy Notes (2026-11-23)

The Brantford yard's bulk diesel tank has a Franklin Electric tank monitor. It sends two PDF reports daily (at
4:00 AM), and this import loads both into CnySQL1 / DBA:

| Report | Example file | Goes to |
|---|---|---|
| DELIVERY REPORT | `Delivery_History_112326_400a.m..pdf` | `dbo.FuelTankDelivery`: one row per bulk drop (start / end readings, litres delivered) |
| INVENTORY REPORT | `Inventory_112326_400a.m..pdf` | `dbo.FuelTankInventory`: one row per tank reading |

The first files hold:
- one delivery: Nov 11, 11:38–12:14, 51,865 L gross / 51,751 L net, from 6,543 L up to 58,408 L;
- one reading: Nov 23, 04:00, 40,262 L in a 65,407 L tank (62 %).

## How it works

- **Reading the files:** the report type comes from the first line, not the file name. The site comes from the
  address block ("Brantford, ON" → `BRANTFORD`, through `$SiteMap`).
- **Formats:** row dates are MM/dd/yy. Volumes are litres; net is temperature-corrected.
- **Repeats:** the delivery report shows the **last delivery** until there's a new one, so most days it repeats.
  Rows already loaded are skipped without a warning.
- **After each run:** files move to `Processed`, or to `Failed` with the reason in the log.
- **PDF text:** comes from Poppler's `pdftotext.exe`, the one the driver pay import already uses
  (`C:\Tools\poppler\Library\bin`).

Views (SELECT for `report_ro` / `reporting_svc`):

| View | |
|---|---|
| `vFuelTankInventory` | readings with `PctFull` |
| `vFuelTankUsage` | litres used between two readings: previous + delivered in between − current |
| `vFuelTankDelivery` | deliveries with litres added, % full before / after, minutes |

## Deploy

1. **CnySQL1** (admin): run `sql/01_FuelTank_Tables.sql`, then `sql/02_TaskHeader_Row_TankReport.sql`.
2. **pdftotext:** nothing to install. The script uses the Poppler copy already on SYSTEMS-PC for driver pay,
   `C:\Tools\poppler\Library\bin\pdftotext.exe`. Don't use the Xpdf tool of the same name: it lays the text out
   differently.
3. **The script on SYSTEMS-PC:**
   - copy `Import-TankReport.ps1` to `C:\PS1\`;
   - set `$TaskSqlPassword` to the real TaskUser password.
4. **First run:** create `C:\Imports\TankReport`, drop the two PDFs in, then run:
   ```powershell
   powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\PS1\Import-TankReport.ps1
   ```
   The log should show the delivery report with 1 row, 1 new, and the inventory report with 1 row, 1 new.
5. **Scheduled task:** hourly, as the same account as the other imports.
   - Program: `powershell.exe`
   - Arguments: `-NoProfile -ExecutionPolicy Bypass -File C:\PS1\Import-TankReport.ps1`
6. **Getting the files there:** the daily PDFs need to land in `C:\Imports\TankReport`. If they arrive by email,
   save them there, or tell me how they're sent and I'll automate it.

## Check

```sql
SELECT * FROM dbo.vFuelTankDelivery ORDER BY StartTime DESC;
SELECT * FROM dbo.vFuelTankInventory ORDER BY ReadingTime DESC;
SELECT * FROM dbo.vFuelTankUsage ORDER BY ToTime DESC;      -- from the second daily reading on
```

## Worth changing in the tank monitor

- **Delivery report period:** the report is set to "Last Available", so if two drops happen between reports, the
  earlier one is never seen. If the Franklin software can send the delivery report for the **last 24 hours or 7
  days** instead, switch it: the import handles any number of deliveries, and repeats are skipped.
- **Inventory frequency:** the inventory report is one reading a day. More readings (e.g. every 4 hours) would
  make `vFuelTankUsage` more detailed. Those can come in the same file or in separate files.
