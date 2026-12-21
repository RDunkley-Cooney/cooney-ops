/*
    05_DriverPay_EmployeeNames_20261112.sql   Run on CnySQL1 in DBA as an admin, THEN re-run
    02_DriverPay_Check_Views.sql. Safe to re-run.

    Problem (2026-10-24): PayrollEmployeeXref holds ONE workbook name per employee. When the
    workbook spells a name differently from an earlier period ("CLEROUX, FERNANDO" vs
    "CLEROUX, FERNAND", "DOWD, ART" vs "DOWD, ARTHUR"), the employee already has a name, so
    the import skips him. The check then shows "No employee match" + "Not on workbook".

    Fix: dbo.PayrollEmployeeName, any number of workbook names per employee.
      - Seeded with every name already on PayrollEmployeeXref (MatchMethod carried over).
      - The import (Import-DriverPay.ps1, 2026-11-12) adds each new spelling it matches.
        It never changes or removes a row; a wrong one is deleted or corrected here
        (set MatchMethod = 'Manual').
      - dbo.vPayrollEmployeeName = this table + any Xref.WorkbookName not in it, so a name
        set by hand on PayrollEmployeeXref (Intranet maintenance page) still counts.
        The check views (02) match through it.
    PayrollEmployeeXref keeps its Workbook / WorkbookName (first name seen); nothing reading it changes.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.PayrollEmployeeName', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PayrollEmployeeName (
        Workbook        varchar(10)     NOT NULL,       -- DRI / WEST
        WorkbookName    varchar(100)    NOT NULL,       -- the name as written on that workbook
        EmpCode         varchar(20)     NOT NULL,       -- Paymate employee # (PayrollEmployeeXref)
        MatchMethod     varchar(10)     NULL,           -- Exact / Close / LastName / Manual
        FirstPeriodEnd  date            NULL,           -- pay period it was first matched in
        Notes           varchar(200)    NULL,
        CreatedAt       datetime        NOT NULL CONSTRAINT DF_PayrollEmployeeName_Created DEFAULT GETDATE(),
        CONSTRAINT PK_PayrollEmployeeName PRIMARY KEY (Workbook, WorkbookName)
    );
    CREATE INDEX IX_PayrollEmployeeName_Emp ON dbo.PayrollEmployeeName (EmpCode);
END
GO

-- seed: the names already on the cross-reference
INSERT INTO dbo.PayrollEmployeeName (Workbook, WorkbookName, EmpCode, MatchMethod, Notes)
SELECT X.Workbook, X.WorkbookName, X.EmpCode, X.MatchMethod, 'from PayrollEmployeeXref'
FROM dbo.PayrollEmployeeXref X
WHERE X.WorkbookName IS NOT NULL AND X.Workbook IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeName N WHERE N.Workbook = X.Workbook AND N.WorkbookName = X.WorkbookName);
GO

-- the two found on 2026-10-24
INSERT INTO dbo.PayrollEmployeeName (Workbook, WorkbookName, EmpCode, MatchMethod, FirstPeriodEnd, Notes)
SELECT V.Workbook, V.WorkbookName, V.EmpCode, 'Manual', '2026-10-24', 'second spelling, found 2026-11-12'
FROM (SELECT 'DRI' AS Workbook, 'CLEROUX, FERNANDO' AS WorkbookName, '1368' AS EmpCode
      UNION ALL SELECT 'DRI', 'DOWD, ART', '1376') V
WHERE EXISTS (SELECT 1 FROM dbo.PayrollEmployeeXref X WHERE X.EmpCode = V.EmpCode)
  AND NOT EXISTS (SELECT 1 FROM dbo.PayrollEmployeeName N WHERE N.Workbook = V.Workbook AND N.WorkbookName = V.WorkbookName);
GO

IF OBJECT_ID('dbo.vPayrollEmployeeName', 'V') IS NOT NULL DROP VIEW dbo.vPayrollEmployeeName;
GO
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

GRANT SELECT, INSERT ON dbo.PayrollEmployeeName TO [import_svc];
GRANT SELECT ON dbo.vPayrollEmployeeName TO [import_svc];
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.PayrollEmployeeName TO [report_ro]; GRANT SELECT ON dbo.vPayrollEmployeeName TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.PayrollEmployeeName TO [reporting_svc]; GRANT SELECT ON dbo.vPayrollEmployeeName TO [reporting_svc];');
GO

-- employees with more than one workbook name
SELECT N.EmpCode, X.EmployeeName, N.Workbook, N.WorkbookName, N.MatchMethod, N.FirstPeriodEnd
FROM dbo.PayrollEmployeeName N
JOIN dbo.PayrollEmployeeXref X ON X.EmpCode = N.EmpCode
WHERE N.EmpCode IN (SELECT EmpCode FROM dbo.PayrollEmployeeName GROUP BY EmpCode HAVING COUNT(*) > 1)
ORDER BY N.EmpCode, N.WorkbookName;
GO
-- Now re-run 02_DriverPay_Check_Views.sql.
