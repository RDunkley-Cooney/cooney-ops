/*
    02_DriverPay_Check_Views.sql   (2026-11-12)   Run on CnySQL1 in DBA after 01, 01a and 05. Safe to re-run.
    2026-11-12: names matched through dbo.vPayrollEmployeeName (script 05), so an employee can
    have several workbook spellings.

    Workbook (what we calculated) against the Paymate journal (what was paid), matched
    through dbo.vPayrollEmployeeName (workbook name -> Paymate employee code).

      dbo.vDriverPayItemCheck   one row per driver per pay code: workbook qty / rate / $
                                against the journal's. Earnings and Vac Paid only (deductions
                                and taxes are Paymate's, there is nothing on the workbook to
                                compare them to).
      dbo.vDriverPayCheck       one row per driver per pay period: workbook total against the
                                journal's Total payments, the journal's deductions and net pay,
                                how many pay codes differ, and a Status:
                                  OK                     total and every line agree (2 cents)
                                  Total OK, lines differ e.g. hours and miles swapped, same $
                                  Different              the totals differ
                                  Not in journal         on the workbook with pay, not paid
                                  Not on workbook        paid (TKEAST / TKWEST), not on a workbook
                                  No employee match      workbook name not in the cross-reference yet
                                  Nothing to pay         on the workbook with $0 and not paid
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.vDriverPayItemCheck', 'V') IS NOT NULL DROP VIEW dbo.vDriverPayItemCheck;
GO
CREATE VIEW dbo.vDriverPayItemCheck
AS
WITH Pair AS (          -- workbook settlement <-> journal row for the same person and period
    SELECT S.SettlementID, J.JournalID, S.PayPeriodEnd, S.Workbook, S.DriverName, J.EmpCode, J.EmployeeName
    FROM dbo.DriverPaySettlement S
    JOIN dbo.vPayrollEmployeeName X ON X.Workbook = S.Workbook AND X.WorkbookName = S.DriverName
    JOIN dbo.PayrollJournal J      ON J.EmpCode = X.EmpCode AND J.PeriodEnd = S.PayPeriodEnd
),
W AS (
    SELECT P.SettlementID, P.JournalID, I.PayCode AS Code,
           SUM(I.Quantity) AS Qty, MAX(I.Rate) AS Rate, SUM(I.Amount) AS Amount
    FROM Pair P JOIN dbo.DriverPayItem I ON I.SettlementID = P.SettlementID
    GROUP BY P.SettlementID, P.JournalID, I.PayCode
    HAVING SUM(ISNULL(I.Amount, 0)) <> 0 OR SUM(ISNULL(I.Quantity, 0)) <> 0      -- $0 lines are not pay
),
L AS (
    SELECT P.SettlementID, P.JournalID, JL.Code,
           SUM(JL.Quantity) AS Qty, MAX(JL.Rate) AS Rate, SUM(JL.Amount) AS Amount
    FROM Pair P JOIN dbo.PayrollJournalLine JL ON JL.JournalID = P.JournalID AND JL.Side = 'Earning'
    GROUP BY P.SettlementID, P.JournalID, JL.Code
    HAVING SUM(ISNULL(JL.Amount, 0)) <> 0 OR SUM(ISNULL(JL.Quantity, 0)) <> 0    -- e.g. "Vac Paid $0.00"
)
SELECT P.PayPeriodEnd, P.Workbook, P.DriverName, P.EmpCode, P.EmployeeName,
       COALESCE(W.Code, L.Code) AS PayCode,
       W.Qty AS WorkbookQty, W.Rate AS WorkbookRate, W.Amount AS WorkbookAmount,
       L.Qty AS JournalQty,  L.Rate AS JournalRate,  L.Amount AS JournalAmount,
       CAST(ISNULL(W.Amount, 0) - ISNULL(L.Amount, 0) AS decimal(12, 2)) AS AmountDiff,
       CASE WHEN W.Code IS NULL THEN 'Only in journal'
            WHEN L.Code IS NULL THEN 'Only on workbook'
            WHEN ABS(ISNULL(W.Amount, 0) - ISNULL(L.Amount, 0)) > 0.02 THEN 'Amount differs'
            WHEN ABS(ISNULL(W.Qty, 0) - ISNULL(L.Qty, 0)) > 0.005 THEN 'Quantity differs'
            WHEN ABS(ISNULL(W.Rate, 0) - ISNULL(L.Rate, 0)) > 0.005 AND W.Rate IS NOT NULL AND L.Rate IS NOT NULL
                 THEN 'Rate differs'
            ELSE 'OK' END AS Status,
       COALESCE(W.SettlementID, L.SettlementID) AS SettlementID,
       COALESCE(W.JournalID, L.JournalID) AS JournalID
FROM W
FULL OUTER JOIN L ON L.SettlementID = W.SettlementID AND L.JournalID = W.JournalID AND L.Code = W.Code
JOIN Pair P ON P.SettlementID = COALESCE(W.SettlementID, L.SettlementID)
           AND P.JournalID    = COALESCE(W.JournalID, L.JournalID);
GO

IF OBJECT_ID('dbo.vDriverPayCheck', 'V') IS NOT NULL DROP VIEW dbo.vDriverPayCheck;
GO
CREATE VIEW dbo.vDriverPayCheck
AS
WITH S AS (
    SELECT DS.*, X.EmpCode
    FROM dbo.DriverPaySettlement DS
    LEFT JOIN dbo.vPayrollEmployeeName X ON X.Workbook = DS.Workbook AND X.WorkbookName = DS.DriverName
),
J AS (
    SELECT * FROM dbo.PayrollJournal WHERE Dept IN ('TKEAST', 'TKWEST')
),
D AS (
    SELECT SettlementID, COUNT(*) AS LinesDiffer
    FROM dbo.vDriverPayItemCheck WHERE Status <> 'OK'
    GROUP BY SettlementID
)
SELECT COALESCE(S.PayPeriodEnd, J.PeriodEnd) AS PayPeriodEnd,
       COALESCE(S.PayDate, J.PaymentDate) AS PayDate,
       S.Workbook, S.Division, S.DriverName,
       COALESCE(J.EmpCode, S.EmpCode) AS EmpCode, J.EmployeeName, J.Dept,
       XJ.TMWDriverID, XJ.PNetDriverID,
       S.TotalPay AS WorkbookTotal, J.TotalPayments AS JournalTotal,
       CAST(ISNULL(S.TotalPay, 0) - ISNULL(J.TotalPayments, 0) AS decimal(12, 2)) AS Difference,
       S.VacationPay AS WorkbookVacation, J.VacPaid AS JournalVacation,
       S.AdditionsNote, S.PettyCash,
       J.TotalDeductions, J.NetPay, J.VacOwed,
       ISNULL(D.LinesDiffer, 0) AS LinesDiffer,
       CASE WHEN S.SettlementID IS NULL THEN 'Not on workbook'
            WHEN S.EmpCode IS NULL AND ISNULL(S.TotalPay, 0) = 0 THEN 'Nothing to pay'
            WHEN S.EmpCode IS NULL THEN 'No employee match'
            WHEN J.JournalID IS NULL AND ISNULL(S.TotalPay, 0) = 0 THEN 'Nothing to pay'
            WHEN J.JournalID IS NULL THEN 'Not in journal'
            WHEN ABS(ISNULL(S.TotalPay, 0) - ISNULL(J.TotalPayments, 0)) > 0.02 THEN 'Different'
            WHEN ISNULL(D.LinesDiffer, 0) > 0 THEN 'Total OK, lines differ'
            ELSE 'OK' END AS Status,
       S.SettlementID, J.JournalID
FROM S
FULL OUTER JOIN J ON J.EmpCode = S.EmpCode AND J.PeriodEnd = S.PayPeriodEnd
LEFT JOIN D ON D.SettlementID = S.SettlementID
LEFT JOIN dbo.PayrollEmployeeXref XJ ON XJ.EmpCode = COALESCE(J.EmpCode, S.EmpCode);
GO

GRANT SELECT ON dbo.vDriverPayCheck TO [import_svc];          -- the import logs the check after each run
GRANT SELECT ON dbo.vDriverPayItemCheck TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.vDriverPayCheck TO [report_ro]; GRANT SELECT ON dbo.vDriverPayItemCheck TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.vDriverPayCheck TO [reporting_svc]; GRANT SELECT ON dbo.vDriverPayItemCheck TO [reporting_svc];');
GO

-- After a pay period loads:
-- SELECT * FROM dbo.vDriverPayCheck WHERE PayPeriodEnd = '2026-10-24' AND Status <> 'OK' ORDER BY Status, DriverName;
-- SELECT * FROM dbo.vDriverPayItemCheck WHERE PayPeriodEnd = '2026-10-24' AND Status <> 'OK' ORDER BY DriverName, PayCode;
