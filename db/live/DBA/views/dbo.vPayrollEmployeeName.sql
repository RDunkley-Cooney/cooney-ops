CREATE VIEW dbo.vPayrollEmployeeName
AS
SELECT N.Workbook, N.WorkbookName, N.EmpCode, N.MatchMethod
FROM dbo.PayrollEmployeeName N
UNION ALL
SELECT X.Workbook, X.WorkbookName, X.EmpCode, X.MatchMethod
FROM dbo.PayrollEmployeeXref X
WHERE X.WorkbookName IS NOT NULL AND X.Workbook IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeName N WHERE N.Workbook = X.Workbook AND N.WorkbookName = X.WorkbookName);
GO
