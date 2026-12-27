/* Driver Pay: a payroll adjustment typed in the workbook's Petty Cash column (MORING, JEFF 2026-04-11, $883.92 "Payroll Adj").
   When the sheet's TOTAL includes the Petty Cash amount it is pay, so dbo.vDriverPayItemCheck now counts it as a Payroll Ad line on the
   workbook side and pairs it with Paymate's. Receipts are not in the TOTAL and are treated as before.
   Changes one view only (built on script 07b's version); no pay data is changed. No Intranet files to copy.
   Safe to run again. SQL Server 2008 compatible. */
USE [DBA];
GO
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON;
GO
-- Stop here if the view on the server is not the version this script was built on
IF ISNULL(OBJECT_DEFINITION(OBJECT_ID('dbo.vDriverPayItemCheck')), '') NOT LIKE '%DriverPayLineAssign%'
BEGIN
    RAISERROR('vDriverPayItemCheck is not the expected version, so it was left as it is. Send this message to Claude.', 16, 1);
    SET NOEXEC ON;
END
GO
ALTER VIEW dbo.vDriverPayItemCheck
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
SET NOEXEC OFF;
GO
-- Check 1: must be Yes
SELECT CASE WHEN OBJECT_DEFINITION(OBJECT_ID('dbo.vDriverPayItemCheck')) LIKE '%ItemTotal%' THEN 'Yes' ELSE 'No' END AS PettyCashReady;
-- Check 2: every pay the rule applies to. MORING and BLOUIN 2026-04-11 must read OK
SELECT CONVERT(varchar(10), C.PayPeriodEnd, 23) AS PeriodEnd, C.DriverName, C.PettyCash, C.WorkbookTotal, C.JournalTotal, C.LinesDiffer, C.Status
FROM dbo.vDriverPayCheck C
LEFT JOIN (SELECT SettlementID, SUM(ISNULL(Amount, 0)) AS ItemTotal FROM dbo.DriverPayItem GROUP BY SettlementID) T ON T.SettlementID = C.SettlementID
WHERE C.PettyCash > 0 AND ABS(C.WorkbookTotal - ISNULL(T.ItemTotal, 0) - C.PettyCash) <= 0.02
ORDER BY C.PayPeriodEnd DESC, C.DriverName;
GO
