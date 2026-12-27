/* Driver Pay: assign a workbook pay line to the Paymate code that paid it (Payroll > Driver Pay > a driver > Assign).
   Example: ALLGOOD, RANDY 2026-08-01, workbook Payroll Ad $150.00, paid by Paymate as Medical -$150.00 (a minus deduction).
   1. dbo.DriverPayLineAssign: one row per assigned line. It stays when a workbook is loaded again.
   2. dbo.vDriverPayItemCheck: reads it, so every page and the import's own check agree. Nothing else in the view changes
      (built on the live version of 2026-11-12, which pairs lines with the same amount). The pay data is not changed.
   Order: 1. this script   2. the Intranet files. Safe to run again. SQL Server 2008 compatible. */
USE [DBA];
GO
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON;
GO
IF OBJECT_ID('dbo.DriverPayLineAssign', 'U') IS NULL
    CREATE TABLE dbo.DriverPayLineAssign (
        PayPeriodEnd date         NOT NULL,
        Workbook     varchar(10)  NOT NULL,       -- DRI / WEST
        EmpCode      varchar(20)  NOT NULL,       -- Paymate employee code
        FromCode     varchar(30)  NOT NULL,       -- the code the import gave the workbook line (Payroll Ad)
        ToCode       varchar(30)  NOT NULL,       -- the Paymate code that paid it (Medical)
        ToSide       varchar(10)  NOT NULL CONSTRAINT CK_DriverPayLineAssign_Side CHECK (ToSide IN ('Earning', 'Deduction')),
        AssignedBy   varchar(100) NOT NULL,
        AssignedAt   datetime     NOT NULL CONSTRAINT DF_DriverPayLineAssign_At DEFAULT GETDATE(),
        CONSTRAINT PK_DriverPayLineAssign PRIMARY KEY (PayPeriodEnd, Workbook, EmpCode, FromCode));
GO
GRANT SELECT ON dbo.DriverPayLineAssign TO [report_ro];
GRANT SELECT, INSERT, DELETE ON dbo.DriverPayLineAssign TO [fuel_editor];
GO
-- Stop here if the view on the server is not the version this script was built on
IF ISNULL(OBJECT_DEFINITION(OBJECT_ID('dbo.vDriverPayItemCheck')), '') NOT LIKE '%MatchedByAmount%'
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
W AS (
    -- 2026-12-27: a line assigned to another code on the Driver Pay detail page (dbo.DriverPayLineAssign) counts under that code
    SELECT P.SettlementID, P.JournalID, COALESCE(A.ToCode, I.PayCode) AS Code,
           SUM(I.Quantity) AS Qty, MAX(I.Rate) AS Rate, SUM(I.Amount) AS Amount,
           MAX(CASE WHEN A.ToCode IS NULL THEN 0 ELSE 1 END) AS Assigned
    FROM Pair P JOIN dbo.DriverPayItem I ON I.SettlementID = P.SettlementID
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
-- Check: ViewReadsAssignments = Yes; Lines and LinesNotOK work (LinesNotOK is the same as before until something is assigned)
SELECT CASE WHEN OBJECT_DEFINITION(OBJECT_ID('dbo.vDriverPayItemCheck')) LIKE '%DriverPayLineAssign%' THEN 'Yes' ELSE 'No' END AS ViewReadsAssignments,
       (SELECT COUNT(*) FROM dbo.DriverPayLineAssign) AS Assigned,
       COUNT(*) AS Lines, SUM(CASE WHEN Status <> 'OK' THEN 1 ELSE 0 END) AS LinesNotOK
FROM dbo.vDriverPayItemCheck WHERE PayPeriodEnd >= '20260101';
GO
