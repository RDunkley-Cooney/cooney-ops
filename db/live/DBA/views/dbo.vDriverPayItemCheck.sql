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
