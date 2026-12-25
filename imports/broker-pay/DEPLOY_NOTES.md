# Broker (Owner-Operator) Pay Import (Task 23) - Deploy Notes

Imports the CBS Owner Operator pay workbook (`CBS_Owner_Operator_<Month>_<D>-<YYYY>_ppe.xlsx`): one sheet
per unit, each with the settlement, the deductions, the fuel purchases and the payments list by TMW order.

## Files

| File | Run where | What |
|---|---|---|
| `01_BrokerPay_Tables_Create.sql` | CnySQL1 / DBA | BrokerPaySettlement, BrokerPayLine, BrokerPayItem, BrokerPayFuel + grants |
| `01b_BrokerPay_AddFuelCost.sql` | CnySQL1 / DBA | 2026-10-18: fuel and DEF price and cost columns on existing tables |
| `02_TaskHeader_Row_BrokerPay.sql` | CnySQL1 / DBA | TaskHeader row 23 (layout copied from the Gate import's row) |
| `03_BrokerPayLineCheck_View.sql` | CnySQL1 / DBA | vBrokerPayLineCheck: payment lines against TMW orders and legs |
| `05_BrokerPay_WorkbookFiles_20261225.sql` | CnySQL1 / DBA | BrokerPayFile: a copy of each workbook, so the Intranet can open it |
| `Import-BrokerPay.ps1` | import machine (`C:\PS1\`) | the import |
| `samples/` | - | the January 3, 2026 pay period workbook |

## Tables

- **BrokerPaySettlement** (one per unit per pay period, unique on PayPeriodEnd + Unit):
  - **Who:** company, driver, Emp ID, business #, pay period end and pay date.
  - **Earnings:** mileage, cement gross, hourly, bonus and weekend pay (from the Sub-total row); other earnings;
    total earnings.
  - **Deductions and net:** deductions and their HST, net pay, holdback balance.
  - **Fuel and payments:** fuel litres and price per litre; payment line count and total.
- **BrokerPayLine:** each payment row (order #, date/time, shipper and consignee city, tractor, trailer, gross,
  hourly, bonus, weekend, total).
  - Text typed in an amount cell is kept as `Note`, e.g. "Cancelled Dec 29", "* Tripsheet not submitted",
    "Missed on last pay".
  - A "-" order number (extra pay with no order) is stored with OrderNumber blank.
- **BrokerPayItem:** earnings items (Online Training, Company Truck, Referral ...) and deductions (Ins- 3.5%,
  Ins Deduct, Fuel - Road, DEF, Repairs, Tolls, Truck Wash, Union Dues ...), as written plus a `Category`
  (Insurance, Fuel, DEF, Inspection, Repairs ...). Only non-zero items are stored.
- **BrokerPayFuel:** fuel and DEF purchases (date, location, yard / road quantity, litres, vendor).

## How a sheet is read

Every block is found by its label, not a fixed row, because the rows move from unit to unit:
- **Header:** Company Name, Driver, Emp ID, Business #, Unit#, Pay Period End, To Be Paid.
- **Pay:** the Sub-total row, the column A items above "Less: Deductions", then Net Pay.
- **Deductions:** the "DEDUCTIONS:" list down to "Total".
- **Fuel:** CANADIAN FUEL, DEF PURCHASES and FUEL SUMMARY.
- **Payments:** the "Order #" table down to its totals row.

"Template ..." sheets are skipped, and so are the side notes in columns O onward (union local, repayment
schedules).

**The file fails and nothing is saved when:**
- a unit sheet has no Pay Period End date or no payments table;
- a formula has no saved value;
- or the file is an old .xls (re-save it as .xlsx).

**It loads but warns when:**
- the payment lines don't add up to the sheet's totals or to Cement Gross;
- total earnings minus deductions isn't Net Pay;
- the deduction items don't add up to the deductions Total;
- the unit number doesn't match the sheet name;
- the pay period differs between sheets, or from the file name;
- or a unit and pay period are already loaded. That unit is skipped and the others still load.

**Automatic fixes (each logged as a warning):**
- **Wrong year:** a December date typed with the new year (2026-12-23 on the pay period ending 2026-01-03) is
  moved back a year when that puts it inside the pay period. On the January 3 file that was 27 fuel dates and 2
  order dates.
- **Shifted fuel litres:** litres typed one column to the right, in the vendor column (unit 870), are read as road
  litres.
- **Fuel notes:** a fuel row with no litres (unit 870's "fraud") is treated as a note and not loaded.

## Install

1. **CnySQL1 / DBA:** run 01, 02 and 03. Script 03 needs OrdersReporting and OrderLegs (orders-reporting
   04i / 07).
2. **Script:** copy `Import-BrokerPay.ps1` to `C:\PS1\` and set `$TaskSqlPassword`.
3. **Folder:** `C:\Imports\BrokerPay` (Processed\ and Failed\ are created on the first run).
4. **Schedule:** a Windows Scheduled Task like the other imports:
   `powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\PS1\Import-BrokerPay.ps1`
5. **First run:** drop the sample workbook. Expect WARNING (the wrong-year fixes and unit 870's shifted litres) and:
   - 21 units loaded (Template 2 skipped);
   - 91 payment lines;
   - 65 deduction items;
   - net pay $25,662.75 in total.

## Checks
```sql
SELECT Unit, CompanyName, DriverName, TotalEarnings, Deductions, NetPay, PaymentLines
FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd = '2026-01-03' ORDER BY Unit;      -- 21 rows
SELECT [Check Status], COUNT(*) AS Lines, SUM(Total) AS Paid
FROM dbo.vBrokerPayLineCheck WHERE [Pay Period End] = '2026-01-03' GROUP BY [Check Status];
SELECT Category, SUM(Total) FROM dbo.BrokerPayItem
WHERE PayPeriodEnd = '2026-01-03' AND ItemType = 'Deduction' GROUP BY Category;
```

## Tested

The reader was run in PowerShell 7 against all 22 sheets of the January 3, 2026 workbook, using the values Excel
saved (no formula was missing a value).
- **Per-unit figures:** total earnings, deductions, net pay and line totals agree with each sheet. For example,
  814 shows earnings $2,864.21, deductions $1,032.68 and net pay $1,831.53, and 817 shows $8,430.88, $633.74 and
  $7,797.14.
- **Not run:** the workbook through ImportExcel/EPPlus on Windows, and the inserts and the view against SQL Server.

## 2026-10-18: fuel and DEF cost

The DEF and fuel cost was already loaded as deduction items, but the fuel data itself only had litres.
- **New columns:** the settlement now has price per litre and total cost (HST included) for Yard, Road and DEF,
  taken from the sheet's FUEL SUMMARY. Each purchase in BrokerPayFuel gets PricePerLitre, Subtotal, HST and
  Total. Script 01b adds the columns.
- **Fixed:** a second "Road" row in the fuel summary (unit 835) blanked the road litres.
- **New warnings:**
  - the fuel or DEF purchases listed don't add up to what the summary charges. January unit 870: $1,236.97 of
    purchases against $211.26 charged, because two purchases were typed one column over and left out of the
    sheet's own sum.
  - the fuel or DEF deductions don't match the summary.
  - the sheets have different pay period dates. The warning now names the odd unit: September 26 unit 875 is
    dated 2026-09-12.

Checked on the September 26 workbook (22 units, 327 payment lines, net pay $110,563.79). DEF cost by unit:
831 $101.79, 835 $63.13, 865 $52.22, 870 $99.28, 873 $102.65, 874 $40.58. Each equals that unit's DEF deduction.

Already-loaded pay periods have no costs. To fill them, delete the period and re-import (the query is at the bottom
of 01b).

## Union local, and payment lines left out (2026-12-25)
**Union local:** `BrokerPaySettlement.UnionLocal` holds the number from the "Local 879" side note on each unit's sheet, for the contract checks on Broker Pay.

**Payment lines left out:** the second stop of a split load has its own row with only a city and an amount. The import took it for the totals row
and stopped, so the lines below it were never loaded (December 5, unit 844: 5 of 30 lines; December 19, unit 876: 1 of 23). Earnings, deductions and
net pay were always right. The updated import reads that row as a payment line (no order number, note "Second stop of order ...") and adds the missing
lines to a pay already loaded when its workbook is dropped in again. It adds lines only when the sheet's totals and the lines already loaded match.

1. SSMS: `04_BrokerPay_AddUnionLocal.sql` (run it even if an earlier copy was run: it has a new grant). Its second result lists every pay with less in its lines than in its earnings, and the workbook.
2. SYSTEMS-PC: rename `C:\PS1\Import-BrokerPay.ps1` to `Import-BrokerPay_20261225.bak`, copy the new one in, Unblock-File.
3. Copy the workbooks for the pay periods ending December 5 and 19, 2026, and the ones the second result listed, from `Processed\` back into `C:\Imports\BrokerPay` and run Task 23. They log as Duplicate (nothing loads twice) with "Union local saved for N unit(s)" and "N payment line(s) added".
4. Run script 04 again: WithLocal is filled in, and the second result is down to sheets that really differ (December 19, unit 868: order 794895 has $259.00 in Gross and $0 in Total). A unit whose sheet has no number after Local stays empty and is named in the log.
5. lamp: `Intranet/payroll/brokers/DEPLOY_NOTES_20261225_contract-check.md`.

Tested on both December workbooks: every sheet's lines add up to its earnings except 868. Not run against SQL Server.

## Workbook copies for the Intranet (2026-12-25)
The import stores each workbook in `dbo.BrokerPayFile`, and its name on Broker Pay opens it, as on Driver Pay.
1. SSMS: `05_BrokerPay_WorkbookFiles_20261225.sql`. Stored is No for every row until step 2.
2. SYSTEMS-PC: rename `C:\PS1\Import-BrokerPay.ps1` to `Import-BrokerPay_20261225b.bak`, copy the new one in, Unblock-File, run it once (no file needed). It stores every loaded workbook still in `Processed\`.
3. Run script 05 again: Stored is Yes.
4. lamp: `Intranet/payroll/brokers/DEPLOY_NOTES_20261225_layout.md`. Before steps 1 and 2 the page keeps the old network link and Copy path.

## Older pays with missing lines (2026-12-25)
Running an old workbook again the normal way loads any sheet that is not in the pay data, **including one deleted on the Intranet**. Use `-AddMissingOnly`
for old workbooks: it only adds lines missing from sheets that are loaded.
1. SYSTEMS-PC: back up `C:\PS1\Import-BrokerPay.ps1` as `Import-BrokerPay_20261225c.bak`, copy in the new one and `Redo-BrokerPayLines_20261225.ps1`, Unblock-File both.
2. Run `Redo-BrokerPayLines_20261225.ps1` once: it runs the 18 workbooks script 04's second result listed (through November 7, 2026) with `-AddMissingOnly`.
3. SSMS: script 04 again. What is left on its second result is a real difference on the sheet.

## Unit 875, a sheet with the wrong Pay Period End (2026-12-25)
875's sheet kept September 12, 2026 as its Pay Period End in the September 26, October 10, October 24 and November 7, 2026 workbooks, so those pays
were taken for the September 12 one and skipped. The import now saves such a sheet under the workbook's pay period, with a WARNING, when the file name and
at least half of the sheets give that date and most of the sheet's loads fall in its 14 days. `-OnlyUnits` loads only the units named.
The re-run of the 18 older workbooks (above) was done 2026-12-25: 831 (August 30, 2025) got 12 lines and 835 (April 11, 2026) 11.
1. SYSTEMS-PC: back up `C:\PS1\Import-BrokerPay.ps1` as `Import-BrokerPay_20261225d.bak`, copy in the new one and `Redo-BrokerPay875_20261225.ps1`, Unblock-File both.
2. Run `Redo-BrokerPay875_20261225.ps1` once. The log should show 4 files loaded, 1 unit each.
Done 2026-12-25: October 10, October 24 and November 7 loaded. September 26 has no loads (in-cab training, $1,250.00, net $1,117.00), so its date could not be worked out:

3. SYSTEMS-PC: back up `C:\PS1\Import-BrokerPay.ps1` as `Import-BrokerPay_20261225e.bak`, copy in the new one (it has `-UseFilePeriod`) and `Redo-BrokerPay875Sept26_20261225.ps1`, Unblock-File both, run the Redo script once: 1 loaded, net pay 1,117.00.

The import also warns "NOT LOADED" when a sheet dated differently from its workbook is skipped as already loaded but has other amounts than that pay.
