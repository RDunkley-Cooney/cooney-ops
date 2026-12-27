/*
    02_DriverPay_Check_Views.sql   (2026-11-12)   Run on CnySQL1 in DBA after 01, 01a and 05. Safe to re-run.
    2026-12-27: both views brought up to the live versions, plus lines assigned to a code (needs dbo.DriverPayLineAssign: run 07b first).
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
                                  Vacation used for insurance   no workbook pay; Vac Paid = Group Ins, net $0 (correct)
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
T AS (              -- what the workbook's pay lines add up to
    SELECT SettlementID, SUM(ISNULL(Amount, 0)) AS ItemTotal FROM dbo.DriverPayItem GROUP BY SettlementID
),
WI AS (
    SELECT SettlementID, PayCode, Quantity, Rate, Amount FROM dbo.DriverPayItem
    UNION ALL
    -- 2026-12-27: a payroll adjustment typed in the Petty Cash column. It is pay, not a receipt, when the sheet's TOTAL includes it
    -- (receipts are left out of the TOTAL and paid back outside the earnings), so it counts as a Payroll Ad line.
    SELECT S.SettlementID, 'Payroll Ad', NULL, NULL, S.PettyCash
    FROM dbo.DriverPaySettlement S LEFT JOIN T ON T.SettlementID = S.SettlementID
    WHERE S.PettyCash > 0 AND ABS(S.TotalPay - ISNULL(T.ItemTotal, 0) - S.PettyCash) <= 0.02
),
W AS (
    -- 2026-12-27: a line assigned to another code on the Driver Pay detail page (dbo.DriverPayLineAssign) counts under that code
    SELECT P.SettlementID, P.JournalID, COALESCE(A.ToCode, I.PayCode) AS Code,
           SUM(I.Quantity) AS Qty, MAX(I.Rate) AS Rate, SUM(I.Amount) AS Amount,
           MAX(CASE WHEN A.ToCode IS NULL THEN 0 ELSE 1 END) AS Assigned
    FROM Pair P JOIN WI I ON I.SettlementID = P.SettlementID
    LEFT JOIN dbo.DriverPayLineAssign A ON A.PayPeriodEnd = P.PayPeriodEnd AND A.Workbook = P.Workbook AND A.EmpCode = P.EmpCode AND A.FromCode = I.PayCode
    GROUP BY P.SettlementID, P.JournalID, COALESCE(A.ToCode, I.PayCode)
    HAVING SUM(ISNULL(I.Amount, 0)) <> 0 OR SUM(ISNULL(I.Quantity, 0)) <> 0      -- $0 lines are not pay
),
L AS (
    SELECT P.SettlementID, P.JournalID, JL.Code,
           SUM(JL.Quantity) AS Qty, MAX(JL.Rate) AS Rate, SUM(CASE WHEN JL.Side = 'Deduction' THEN -JL.Amount ELSE JL.Amount END) AS Amount
    FROM Pair P JOIN dbo.PayrollJournalLine JL ON JL.JournalID = P.JournalID
         AND (JL.Side = 'Earning'
              -- a minus deduction pays the driver (Medical -$150.00): it counts only when a workbook line is assigned to it
              OR (JL.Side = 'Deduction' AND JL.Amount < 0
                  AND EXISTS (SELECT 1 FROM dbo.DriverPayLineAssign A WHERE A.PayPeriodEnd = P.PayPeriodEnd AND A.Workbook = P.Workbook
                                AND A.EmpCode = P.EmpCode AND A.ToSide = 'Deduction' AND A.ToCode = JL.Code)))
    GROUP BY P.SettlementID, P.JournalID, JL.Code
    HAVING SUM(ISNULL(JL.Amount, 0)) <> 0 OR SUM(ISNULL(JL.Quantity, 0)) <> 0    -- e.g. "Vac Paid $0.00"
),
-- 2026-11-12: a workbook-only code and a journal-only code with exactly the same amount (to the cent)
-- are the same pay under another name (workbook BONUS = Paymate DrBonus). Paired one to one, in code order.
WO AS (
    SELECT W.SettlementID, W.JournalID, W.Code, W.Amount,
           ROW_NUMBER() OVER (PARTITION BY W.SettlementID, W.JournalID, W.Amount ORDER BY W.Code) AS rn
    FROM W
    WHERE ISNULL(W.Amount, 0) <> 0
      AND NOT EXISTS (SELECT 1 FROM L WHERE L.SettlementID = W.SettlementID AND L.JournalID = W.JournalID AND L.Code = W.Code)
),
LO AS (
    SELECT L.SettlementID, L.JournalID, L.Code, L.Amount,
           ROW_NUMBER() OVER (PARTITION BY L.SettlementID, L.JournalID, L.Amount ORDER BY L.Code) AS rn
    FROM L
    WHERE ISNULL(L.Amount, 0) <> 0
      AND NOT EXISTS (SELECT 1 FROM W WHERE W.SettlementID = L.SettlementID AND W.JournalID = L.JournalID AND W.Code = L.Code)
),
L2 AS (                 -- journal lines, with the workbook code they pair with
    SELECT L.*, COALESCE(M.WCode, L.Code) AS MatchCode
    FROM L
    LEFT JOIN (SELECT LO.SettlementID, LO.JournalID, LO.Code, WO.Code AS WCode
               FROM LO JOIN WO ON WO.SettlementID = LO.SettlementID AND WO.JournalID = LO.JournalID
                              AND WO.Amount = LO.Amount AND WO.rn = LO.rn) M
           ON M.SettlementID = L.SettlementID AND M.JournalID = L.JournalID AND M.Code = L.Code
)
SELECT P.PayPeriodEnd, P.Workbook, P.DriverName, P.EmpCode, P.EmployeeName,
       COALESCE(W.Code, L.Code) AS PayCode,
       W.Qty AS WorkbookQty, W.Rate AS WorkbookRate, W.Amount AS WorkbookAmount,
       L.Qty AS JournalQty,  L.Rate AS JournalRate,  L.Amount AS JournalAmount,
       CAST(ISNULL(W.Amount, 0) - ISNULL(L.Amount, 0) AS decimal(12, 2)) AS AmountDiff,
       CASE WHEN W.Code IS NULL THEN 'Only in journal'
            WHEN L.Code IS NULL THEN 'Only on workbook'
            WHEN L.Code <> W.Code THEN 'OK'                        -- same amount, other code name
            WHEN ABS(ISNULL(W.Amount, 0) - ISNULL(L.Amount, 0)) > 0.02 THEN 'Amount differs'
            WHEN W.Assigned = 1 THEN 'OK'                          -- assigned by hand: the amount is what counts
            WHEN ABS(ISNULL(W.Qty, 0) - ISNULL(L.Qty, 0)) > 0.005 THEN 'Quantity differs'
            WHEN ABS(ISNULL(W.Rate, 0) - ISNULL(L.Rate, 0)) > 0.005 AND W.Rate IS NOT NULL AND L.Rate IS NOT NULL
                 THEN 'Rate differs'
            ELSE 'OK' END AS Status,
       COALESCE(W.SettlementID, L.SettlementID) AS SettlementID,
       COALESCE(W.JournalID, L.JournalID) AS JournalID,
       L.Code AS JournalCode,                                       -- Paymate's code (differs from PayCode when paired by amount)
       CAST(CASE WHEN W.Code IS NOT NULL AND L.Code IS NOT NULL AND L.Code <> W.Code THEN 1 ELSE 0 END AS bit) AS MatchedByAmount
FROM W
FULL OUTER JOIN L2 L ON L.SettlementID = W.SettlementID AND L.JournalID = W.JournalID AND L.MatchCode = W.Code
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
    -- 2026-11-12: a company driver is decided per employee: the row's own Dept, or the employee's
    -- cross-reference Dept (editable on the Intranet page). Brings in rows Paymate files under another
    -- Dept (CBS-NEW, "001"); BROKERS stay out.
    SELECT PJ.* FROM dbo.PayrollJournal PJ
    WHERE PJ.Dept IN ('TKEAST', 'TKWEST')
       OR EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref X WHERE X.EmpCode = PJ.EmpCode AND X.Dept IN ('TKEAST', 'TKWEST'))
),
D AS (
    SELECT SettlementID, COUNT(*) AS LinesDiffer
    FROM dbo.vDriverPayItemCheck WHERE Status <> 'OK'
    GROUP BY SettlementID
),
VI AS (                 -- 2026-12-27: vacation paid out only to cover group insurance: Vac Paid is all Paymate paid, Group Ins (the same amount) is all it took off, net pay $0
    SELECT PL.JournalID
    FROM dbo.PayrollJournalLine PL
    WHERE PL.Side IN ('Earning', 'Deduction')
    GROUP BY PL.JournalID
    HAVING SUM(CASE WHEN PL.Side = 'Earning' AND PL.Code = 'Vac Paid' THEN ISNULL(PL.Amount, 0) ELSE 0 END) > 0
       AND SUM(CASE WHEN PL.Side = 'Earning' AND PL.Code = 'Vac Paid' THEN ISNULL(PL.Amount, 0) ELSE 0 END)
         = SUM(CASE WHEN PL.Side = 'Deduction' AND PL.Code = 'Group Ins' THEN ISNULL(PL.Amount, 0) ELSE 0 END)
       AND SUM(CASE WHEN ISNULL(PL.Amount, 0) <> 0 AND NOT (PL.Side = 'Earning' AND PL.Code = 'Vac Paid')
                     AND NOT (PL.Side = 'Deduction' AND PL.Code = 'Group Ins') THEN 1 ELSE 0 END) = 0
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
       CASE WHEN VI.JournalID IS NOT NULL AND ISNULL(S.TotalPay, 0) = 0 AND ISNULL(J.NetPay, 0) = 0 AND ISNULL(D.LinesDiffer, 0) <= 1 THEN 'Vacation used for insurance'
            WHEN S.SettlementID IS NULL THEN 'Not on workbook'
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
LEFT JOIN VI ON VI.JournalID = J.JournalID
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
