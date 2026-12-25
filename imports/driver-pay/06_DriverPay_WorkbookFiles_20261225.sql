/* Driver Pay: keeps a copy of each payroll workbook, so the Intranet can open it (Payroll > Driver Pay > a driver > the workbook name).
   Order: 1. this script   2. copy Import-DriverPay.ps1 to C:\PS1 and run it once (it stores every workbook still in Processed)   3. the page.
   One row per file, named as in C:\Imports\DriverPay\Processed (= DriverPaySettlement.SourceFile). Rows are only added.
   Safe to run again. SQL Server 2008 compatible. */
USE [DBA];
GO
IF OBJECT_ID('dbo.DriverPayFile') IS NULL
    CREATE TABLE dbo.DriverPayFile (
        FileName  varchar(260)   NOT NULL CONSTRAINT PK_DriverPayFile PRIMARY KEY,
        SizeBytes int            NOT NULL,
        Sha256    char(64)       NOT NULL,      -- checked each time the file is opened
        Data      varbinary(max) NOT NULL,
        StoredAt  datetime       NOT NULL CONSTRAINT DF_DriverPayFile_At DEFAULT GETDATE());
GO
GRANT SELECT, INSERT ON dbo.DriverPayFile TO [import_svc];
GRANT SELECT ON dbo.DriverPayFile TO [report_ro];
GO
-- Check: one row per workbook loaded; Stored fills in after the import has run once
SELECT s.PayPeriodEnd, s.Workbook, s.SourceFile, COUNT(*) AS Drivers, CASE WHEN MAX(f.SizeBytes) IS NULL THEN 'No' ELSE 'Yes' END AS Stored
FROM dbo.DriverPaySettlement s LEFT JOIN dbo.DriverPayFile f ON f.FileName = s.SourceFile
GROUP BY s.PayPeriodEnd, s.Workbook, s.SourceFile ORDER BY s.PayPeriodEnd DESC, s.Workbook;
GO
