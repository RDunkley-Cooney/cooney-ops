# Handoff to Intranet chat: Company driver (tank) pay data (2026-11-08)

New data for checking company driver pay. It compares what the payroll workbooks calculated with what Paymate
actually paid. Everything is on **CnySQL1, database DBA**. SELECT is granted to `report_ro` and `reporting_svc`.

## Where it comes from
- **Import:** Task 27 (`ImportDriverPay`, `Import-DriverPay.ps1`) reads three files per pay period from
  `C:\Imports\DriverPay`:
  - `U_Tank_DRI_<Month>_<D>_<YYYY>.xlsx`: East drivers, plus the West drivers paid by mileage. Workbook = `DRI`.
  - `U_TANK_WEST_<Month>_<D>_<YYYY>.xlsx`: West hourly drivers. Workbook = `WEST`.
  - `TANK-<MM>-<DD>-<YY>-ppe.pdf`: the Paymate payroll journal for every department (001, BROKERS, TKEAST,
    TKWEST).
- **Pay periods:** every two weeks. The first is Oct 11 to 24, 2026, paid Nov 4: 43 workbook drivers and
  65 journal employees.
- **Run status:** `SELECT * FROM dbo.TaskHeader WHERE taskNumber = 27`, and the log lines in
  `dbo.TaskExecutionLog WHERE TaskNumber = 27`. Each run also logs a WARNING for every driver whose pay doesn't
  match.
- **This is payroll data** (names, pay, deductions, net pay). Keep the pages behind the same login as broker pay.

## Start here: the two check views

### dbo.vDriverPayCheck: one row per driver per pay period
| Column | Notes |
|---|---|
| PayPeriodEnd, PayDate | date |
| Workbook, Division, DriverName | from the workbook (blank when only the journal has the person) |
| EmpCode, EmployeeName, Dept | from Paymate (Dept TKEAST / TKWEST) |
| TMWDriverID, PNetDriverID | from DriverAssetInfo, matched on the employee # |
| WorkbookTotal, JournalTotal, Difference | Difference = workbook - journal |
| WorkbookVacation, JournalVacation | vacation paid this period |
| AdditionsNote, PettyCash | workbook description ("1 x Sick Day & Hire Bonus #2"); petty cash is receipts paid back, plus the yearly safety allowance, both paid through Paymate as a minus deduction, not in the totals |
| TotalDeductions, NetPay, VacOwed | from the journal |
| LinesDiffer | number of pay codes that differ (see the item view) |
| Status | see below |
| SettlementID, JournalID | keys into the detail tables |

**Status values:**
- **OK:** the total and every pay line agree, to 2 cents.
- **Total OK, lines differ:** the total matches but a line doesn't (e.g. hours vs miles moved, same $).
- **Different:** the totals differ.
- **Not in journal:** on the workbook with pay, but Paymate didn't pay them.
- **Not on workbook:** Paymate paid a TKEAST / TKWEST employee who isn't on either workbook.
- **No employee match:** the workbook name isn't linked to a Paymate employee yet (see the cross-reference).
- **Nothing to pay:** on the workbook with $0 and not in the journal.

**Oct 24 result:** OK 41, Different 1 (ABBOTT, JOHN: $0 on the workbook, Paymate paid $133.98 vacation that went to
group insurance), Nothing to pay 1.

### dbo.vDriverPayItemCheck: one row per driver per pay code
`PayPeriodEnd, Workbook, DriverName, EmpCode, EmployeeName, PayCode, WorkbookQty, WorkbookRate, WorkbookAmount,
JournalQty, JournalRate, JournalAmount, AmountDiff, Status, SettlementID, JournalID`

- **Status:** OK / Amount differs / Quantity differs / Rate differs / Only on workbook / Only in journal.
- **Scope:** earnings and Vac Paid only. Deductions and taxes exist only in Paymate.
- **Pay codes are Paymate's names:** `Hours`, `Stat`, `Overtime`, `TK Ld Mls`, `TK MT Mls`, `TK LD US`,
  `TK MT US`, `TK Unld`, `Border Cr`, `Wkend-6-DR`, `Wkend+6-DR`, `Sickdays`, `PerDay`, `BONUS`, `Payroll Ad`,
  `Vac Paid`.

## Suggested pages
1. **Pay check (main page):**
   - **Filter:** pay period (latest first), Workbook / Division, Status (default: not OK and not Nothing to pay).
   - **Stat bar:** drivers, OK, differences, workbook total vs journal total.
   - **Table:** vDriverPayCheck. Expanding a row shows its vDriverPayItemCheck lines.
2. **Driver pay detail** (one settlement):
   - **Header:** the settlement.
   - **Pay lines:** workbook vs journal side by side.
   - **Daily rows:** DriverPayDay.
   - **Journal deductions:** PayrollJournalLine, Side = 'Deduction', with net pay.
3. **Employee cross-reference maintenance:**
   - **List:** PayrollEmployeeXref rows for TKEAST / TKWEST with no WorkbookName, plus rows with
     `DriverAssetMatch = 0`.
   - **Edit:** Workbook, WorkbookName, Active, Notes. Saving sets `MatchMethod = 'Manual'`, which the import never
     overwrites.
   - **Grant needed:** the page login has no UPDATE on this table yet. Tell the Data chat which login and I'll
     grant UPDATE on those columns.

## Detail tables

### dbo.DriverPaySettlement: workbook, one row per driver per pay period
Key `SettlementID`; unique on (`PayPeriodEnd`, `Workbook`, `DriverName`).
- **Who:** `Workbook` (DRI / WEST), `Division` (EAST / WEST), `DriverName` (as on the workbook, e.g.
  "ABBOTT,JOHN"), `UnionLocal`, `SeniorityDate`, `RateNote` (LH / P/T), `HourlyRate`.
- **Quantities:**
  - Hours: `Hours`, `TrainingHours`, `StatHours`, `OvertimeHours`.
  - Miles: `CdnMiles`, `CdnLoadedMiles`, `CdnEmptyMiles`, `UsMiles`, `UsLoadedMiles`, `UsEmptyMiles`,
    `BTrainMiles`.
  - Other: `TankUnloads`, `BorderCrossings`, `TruckWashDays`, `WeekendUnder6`, `WeekendOver6`, `MileHours`
    (miles / 50), `EIHours`.
- **Money** (decimal 12,2): `Gross`, `VacationPay`, `Additions`, `AdditionsNote`, `Deductions`, `PettyCash`,
  `TotalPay` (= the journal's Total payments).
- **Load:** `DayRows`, `SourceFile`, `SheetName`, `ImportDateTime`.

### dbo.DriverPayDay: workbook, one row per driver per day worked
Join on `SettlementID`; unique on (`SettlementID`, `WorkDate`).
`WorkDate, Hours, TrainingHours, StatHours, CdnMiles, CdnLoadedMiles, CdnEmptyMiles, UsMiles, UsLoadedMiles,
UsEmptyMiles, BTrainMiles, TankUnloads, BorderCrossings, TruckWash, WeekendUnder6, WeekendOver6, Note`.
- West drivers have miles and hours by day only. Their stat hours are on the settlement.

### dbo.DriverPayItem: workbook pay lines under Paymate codes
`SettlementID, PayCode, SheetColumn` (where it came from: "LD Mls (CDN)", "Additions" ...)`, Quantity, Rate,
Amount, Note`.
- The Additions note is split into lines. For example, "1 x Sick Day & Hire Bonus #2" becomes Sickdays 11 h
  $335.83 + BONUS $1,000.00.

### dbo.PayrollJournal: journal, one row per employee per pay period (all departments)
Key `JournalID`; unique on (`PeriodEnd`, `EmpCode`).
`PayPeriodNo, PeriodStart, PeriodEnd, PaymentDate, PayGroup, EmpCode, EmployeeName, Dept, EIGroup, TotalPayments,
TotalDeductions, NetPay, Insurable, EIHours, VacAccrued, VacPaid, VacOwed, SourceFile, ImportDateTime`.

### dbo.PayrollJournalLine: every journal line
Join on `JournalID`.
`Side` (Earning / Deduction / Employer / Memo)`, Code, Quantity, Unit, Rate, Amount`.
- **Deduction codes:** Fd.inc.tax, CPP, EI, ON inc.tax, Pension, Union Dues ...
- **Employer:** CPP (ER), EI (ER), PTax1/2, Pension-CO.
- **Memo:** VacAccrued, Vac Owed, Insurable, EI hours.
- Sum of Earning = TotalPayments; sum of Deduction = TotalDeductions.

### dbo.PayrollEmployeeXref: who is who
Key `EmpCode` (the Paymate employee #: 1390, GOW001, DUNROD).
- **Columns:** `EmployeeName`, `Dept`, `Workbook` + `WorkbookName` (the name on that workbook), `BrokerUnit`
  (owner-operators, = BrokerPaySettlement.Unit), `TMWDriverID` + `PNetDriverID` (from DriverAssetInfo by [Emp #]),
  `DriverAssetMatch` (1 = found in DriverAssetInfo), `DriverAssetMatchBy` (Emp # / TMW ID / Name), `MatchMethod` (Exact / Close / Manual), `Active`, `Notes`,
  `UpdatedAt`.
- The workbooks carry names only, so join workbook data to anything by employee # or TMW ID through this table.

### dbo.DriverPayCodeMap
`Workbook, SheetColumn, PayCode, Notes`: which workbook column becomes which Paymate code. Reference only.

## Useful joins
```sql
-- A settlement with its TMW driver
SELECT S.*, X.EmpCode, X.TMWDriverID, X.PNetDriverID
FROM dbo.DriverPaySettlement S
LEFT JOIN dbo.vPayrollEmployeeName N ON N.Workbook = S.Workbook AND N.WorkbookName = S.DriverName
LEFT JOIN dbo.PayrollEmployeeXref X ON X.EmpCode = N.EmpCode;

-- Latest pay period
SELECT MAX(PayPeriodEnd) FROM dbo.DriverPaySettlement;

-- Journal deductions for one employee and period
SELECT L.Code, L.Amount FROM dbo.PayrollJournal J
JOIN dbo.PayrollJournalLine L ON L.JournalID = J.JournalID AND L.Side = 'Deduction'
WHERE J.EmpCode = ? AND J.PeriodEnd = ? ORDER BY L.LineID;
```

## Notes
- **2026-11-12, several workbook names per employee:** `dbo.vPayrollEmployeeName` (`Workbook, WorkbookName, EmpCode,
  MatchMethod`) is the full list. It is backed by `dbo.PayrollEmployeeName`, which the import adds to.
  - Join workbook rows through it, not on `PayrollEmployeeXref.WorkbookName`, which holds only the first spelling.
  - The check views already use it, so the pay check pages don't change.
  - The maintenance page can keep editing the cross-reference; those names are included in the view.
- The journal also holds the **BROKERS** department (owner-operators), with `BrokerUnit` linked. A broker check
  against BrokerPaySettlement can be added later; ask the Data chat if it's wanted.
- Amounts are rounded to the cent and deductions are positive. Use 2 cents as the tolerance when comparing.
