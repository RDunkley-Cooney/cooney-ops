# Company Driver (Tank) Pay Import (Task 27) - Deploy Notes

Imports the company driver payroll workbooks and the Paymate payroll journal PDF. It then matches the two so that the
pay we calculated can be checked against what was actually paid. It is set up like broker pay (Task 23).

## Files

| File | Run where | What |
|---|---|---|
| `01_DriverPay_Tables_Create.sql` | CnySQL1 / DBA | 7 tables, pay code map seed, grants (already run) |
| `01a_DriverPay_DriverAssetLink.sql` | CnySQL1 / DBA | PNetDriverID and DriverAssetMatch on the cross-reference; usp_LinkPayrollDriverAssets |
| `01b_DriverPay_DriverAssetLink_v2.sql` | CnySQL1 / DBA | links by Emp #, then TMW ID, then name (GOO001 / DUNROD); DriverAssetMatchBy |
| `02_DriverPay_Check_Views.sql` | CnySQL1 / DBA | vDriverPayCheck, vDriverPayItemCheck (**re-run after 01a**) |
| `04_DriverPay_Fixes_20261108.sql` | CnySQL1 / DBA (admin) | Training = Hr-Train; usp_DeleteDriverPayPeriod (reload a period's workbooks) |
| `05_DriverPay_EmployeeNames_20261112.sql` | CnySQL1 / DBA (admin) | PayrollEmployeeName: several workbook spellings per employee; vPayrollEmployeeName (**re-run 02 after**) |
| `03_TaskHeader_Row_DriverPay.sql` | CnySQL1 / DBA | TaskHeader row 27. It stops if 27 is used by another task. |
| `06_DriverPay_WorkbookFiles_20261225.sql` | CnySQL1 / DBA | DriverPayFile: a copy of each workbook, so the Intranet can open it |
| `Import-DriverPay.ps1` | import machine (`C:\PS1\`) | the import |
| `samples/` | - | Oct 24, 2026 period: both workbooks, the journal PDF and its text |

## Deploy

1. On CnySQL1, run 01a, then 02 again, then 03.
2. On the import machine:
   1. Install **Poppler for Windows** (github.com/oschwartz10612/poppler-windows, Releases, the latest zip). Unzip it
      so that `pdftotext.exe` is at `C:\Tools\poppler\Library\bin\pdftotext.exe`, or pass `-PdfToTextPath`.
      - Don't use the Xpdf `pdftotext.exe`: it lays the journal out differently, and the lines don't parse.
      - When a journal fails or warns, its extracted text is saved next to it in `Failed\` (`.txt`) so the layout can
        be checked.
   2. Copy `Import-DriverPay.ps1` to `C:\PS1\` and set `$TaskSqlPassword`. ImportExcel and `C:\Imports\sqlcred.xml`
      are the same as for broker pay.
3. Test: copy the three sample files to `C:\Imports\DriverPay`, then run `.\Import-DriverPay.ps1`.
   - The log should end with `Pay check 2026-10-24: Different 1, Nothing to pay 1, OK 41`, plus a WARNING for ABBOTT,
     JOHN (see below).

## 2026-11-12: one employee, several workbook spellings

Oct 24 showed CLEROUX, FERNANDO and DOWD, ART as "No employee match", and the same people (1368, 1376) as "Not on
workbook". The cross-reference already held their earlier spellings (CLEROUX, FERNAND / DOWD, ARTHUR), and it keeps one
name per employee, so the import skipped them.

- **New table `dbo.PayrollEmployeeName`** (Workbook, WorkbookName → EmpCode): any number of names per employee.
  - Seeded from the cross-reference.
  - The two Oct 24 names are added as Manual.
  - `vPayrollEmployeeName` also includes names set by hand on the cross-reference, so the Intranet maintenance page still
    works. The check views match through it.
- **Import matching:**
  - Per pay period, new names are matched against the TK employees paid in that period that no name points to yet.
    The tiers are exact, then close, then same last name when only one is left.
  - What's left is matched against employees with no name at all.
  - Every non-exact match is logged so it can be checked. A wrong one is deleted from PayrollEmployeeName.

Deploy:
1. On CnySQL1, run `05_DriverPay_EmployeeNames_20261112.sql`, then `02_DriverPay_Check_Views.sql`.
2. Copy `Import-DriverPay.ps1` to `C:\PS1\` and set `$TaskSqlPassword` again.
3. Check: `SELECT Status, COUNT(*) FROM dbo.vDriverPayCheck WHERE PayPeriodEnd = '2026-10-24' GROUP BY Status;`
   CLEROUX and DOWD now show as one row each, compared.

## 2026-11-08: first run fixes
- **Workbooks failed to save** ("Cannot convert ... to type System.Data.SqlDbType"): a variable name clash in the save
  step (PowerShell names ignore case, so the day loop overwrote the decimal type). Fixed.
- **Journal lines mixed between employees:** the Xpdf text tool laid the page out differently (likely some lines after "Net pay"). The reader now
  keeps an employee's block open until the next employee header, ignores stray text in front of an employee code,
  and finds the payment date anywhere on the page. A code that appears twice is a WARNING (second block skipped),
  not a failed file. Use Poppler's `pdftotext.exe` (above).
- **Dr Summary driver missed** (YOUNG, DONALD): a driver whose second row has no union local was skipped. Rows are
  now found by a name with a Gross or TOTAL on the row below.
4. Schedule it like Task 23 (SQL Agent CmdExec, or Task Scheduler) on the same folder.

## What it reads

The type of each file in `C:\Imports\DriverPay` is worked out from its contents. Files load in any order.

- **U_Tank_DRI_*.xlsx** ("Drivers" + "Dr Summary"):
  - Daily rows per driver (EAST / WEST sections). The TEMPLATE block is skipped.
  - From Dr Summary: quantities and $ per driver, union local, LH / P/T, vacation, additions with their description,
    deductions, petty cash and total.
- **U_TANK_WEST_*.xlsx** ("wk1" / "wk2" / "summary"):
  - Daily tank, B/T and US miles and hours.
  - Hourly and mile rates, union, stats.
  - From summary: hours, overtime, EI hours, gross, A/V, Add, Deduct, Petty Cash, Description and GROSS.
- **TANK-*-ppe.pdf:**
  - All departments: 001, BROKERS, TKEAST, TKWEST.
  - Every line is kept: earnings, deductions, employer amounts (`(ER)`, PTax1/2, `-CO`) and memo lines (VacAccrued,
    Vac Owed, Insurable, EI hours).
  - Names that wrap onto two or three lines are joined.
  - A `.txt` made with `pdftotext -layout` is accepted in place of the PDF.

## How pay lines are compared

- **Workbook amounts:** each one is stored under its Paymate code, from `dbo.DriverPayCodeMap`. If the map changes,
  edit the table, not the script.
- **The Additions description is split:**
  - "n x Sick Day" becomes Sickdays, at n × 11 hours × the hourly rate.
  - "n x Personal Day" becomes PerDay.
  - "Bonus" or "Road Test" becomes BONUS.
  - Anything left over becomes Payroll Ad. For example, "1 x Sick Day & Hire Bonus #2" for $1,335.83 becomes
    Sickdays $335.83 + BONUS $1,000.00.
- **Petty cash** (the workbook column) is receipts paid back to the driver (CASHRECAN, Medical, TravAllow) and the yearly safety
  allowance (SafeAllow, a payment, not a reimbursement). No cash is handed out: Paymate pays both as a minus deduction, so it is not part of the total (Rob, 2026-12-24).

## After each run

1. **Cross-reference:**
   1. Every journal employee is added to `PayrollEmployeeXref`.
   2. Workbook names are matched to journal employees, exact first and then close (logged):
      - same last name with a shortened first name: ART = ARTHUR, JEFF = JEFFREY, CHRIS = CHRISTOPHER
      - same last name and first initial: TED = THEODORE
      - same first name and a last name 1-2 letters off: DONAHOE = DONOHOE
   3. A wrong match can be fixed in the table: set `MatchMethod = 'Manual'`, and the import never changes that row.
2. **Broker unit:** taken from `BrokerPaySettlement.EmpID`.
3. **Employee #:** `usp_LinkPayrollDriverAssets` matches the Paymate code to `DriverAssetInfo.[Emp #]`, ignoring
   leading zeros. That fills `TMWDriverID` (DriverAssetInfo.ID), `PNetDriverID` and `DriverAssetMatch`.
   - A tank driver paid in the journal with no `[Emp #]` match is a WARNING.
   - Brokers are logged as info only.
   - The workbooks don't carry an employee # (names only), so the link always goes through the journal's code.
4. **Pay check:** `vDriverPayCheck` for each pay period the run touched. A count by status is logged, plus a WARNING
   for each driver whose pay doesn't match, with the lines that differ. It waits until both the workbooks and the
   journal for that period are in.

## Warnings and failures

- **The file fails and nothing from it is saved when:**
  - a needed sheet or heading is missing
  - a formula the import uses has no saved value (open the file in Excel, save it, drop it again)
  - the file is an `.xls` workbook
  - the PDF has no pay period
- **Loads with a WARNING:**
  - a driver whose workbook pay lines don't add up to their total
  - daily hours that don't add up to the summary
  - a driver on the summary with no daily rows, or the other way round
  - a journal employee whose lines don't add up to Total payments or deductions, or to net pay (usually a new employer
    code: add it to `$EmployerPatterns`)
- **Duplicates:** a driver or employee already loaded for the period is skipped (WARNING); the rest of the file still
  loads.

## Checked on the sample (Oct 11 to 24, 2026)

I ran the readers on the three sample files. The database part (loading, cross-reference, pay check) has not been
run.

- **Journal:** 65 employees (001: 5, BROKERS: 18, TKEAST: 27, TKWEST: 15). Every employee's lines add up to their
  totals and net pay. The wrapped broker names come out whole, e.g. "1484 BN FREIGHT CARRIER LIMITED, BHUPINDER
  SINGH".
- **Workbooks:** 36 DRI drivers and 7 WEST drivers. Every driver's pay lines add up to their total, and the daily
  rows add up to the summary hours.
- **Matching:** 42 of 42 paid drivers matched, 7 of them by close match. 41 agree on every pay code (quantity and
  amount) and on the total.
- **ABBOTT, JOHN** differs: $0 on the workbook, while Paymate paid $133.98 Vac Paid, which went to Group Ins (net
  $0).
- **BAILEY, BOB:** $0 on the workbook and not in the journal.

## 2026-11-08: Jan 3, 2026 period checked
The first real run loaded everything; totals agreed for all matched drivers. The line differences were the import's:
- **Vac Paid $0.00** in the journal counted as a line: the item check now ignores $0 lines (re-run 02).
- **Training** is `Hr-Train` in Paymate (script 04 updates the map).
- **Sick / personal days written without "n x"** ("Sick Day", "2 Personal Days") went to Payroll Ad: now Sickdays /
  PerDay, days worked out from the amount when no count is given.
- **BALDERSON, TODD** = Paymate "BALDERSON, ERIC TODD": a first name that is one of the journal's first names now
  matches.
- To re-read the period: run 04, then `EXEC dbo.usp_DeleteDriverPayPeriod '2026-01-03', NULL, 1;` and drop the two
  Jan 3 workbooks back in. The journal stays loaded.
- Still a real difference: METCALFE, BRADLEY (WEST): 2.5 training hours are in the Hours column on the workbook, Paymate
  paid them as Hr-Train (same $).
- GOODFELLOW (Paymate GOO001, DriverAssetInfo Emp # 1437 / GOOTER) and DUNKLEY (Paymate DUNROD) are in DriverAssetInfo under
  other numbers: script 01b links by Emp #, then TMW ID, then name. 1384 WALIA was not found.
