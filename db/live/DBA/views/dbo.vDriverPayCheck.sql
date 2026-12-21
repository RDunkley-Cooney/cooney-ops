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
