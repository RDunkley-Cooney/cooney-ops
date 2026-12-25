/* Broker Pay: keeps a copy of each pay workbook, so the Intranet can open it (Payroll > Broker Pay > a unit > the workbook name).
   Order: 1. this script   2. copy Import-BrokerPay.ps1 to C:\PS1 and run it once (it stores every workbook still in Processed)   3. the page.
   One row per file, named as in C:\Imports\BrokerPay\Processed (= BrokerPaySettlement.SourceFile). Rows are only added.
   Safe to run again. SQL Server 2008 compatible. */
USE [DBA];
GO
IF OBJECT_ID('dbo.BrokerPayFile') IS NULL
    CREATE TABLE dbo.BrokerPayFile (
        FileName  varchar(260)   NOT NULL CONSTRAINT PK_BrokerPayFile PRIMARY KEY,
        SizeBytes int            NOT NULL,
        Sha256    char(64)       NOT NULL,      -- checked each time the file is opened
        Data      varbinary(max) NOT NULL,
        StoredAt  datetime       NOT NULL CONSTRAINT DF_BrokerPayFile_At DEFAULT GETDATE());
GO
GRANT SELECT, INSERT ON dbo.BrokerPayFile TO [import_svc];
GRANT SELECT ON dbo.BrokerPayFile TO [report_ro];
GO
-- Check: one row per workbook loaded; Stored fills in after the import has run once
SELECT s.PayPeriodEnd, s.SourceFile, COUNT(*) AS Units, CASE WHEN MAX(f.SizeBytes) IS NULL THEN 'No' ELSE 'Yes' END AS Stored
FROM dbo.BrokerPaySettlement s LEFT JOIN dbo.BrokerPayFile f ON f.FileName = s.SourceFile
GROUP BY s.PayPeriodEnd, s.SourceFile ORDER BY s.PayPeriodEnd DESC, s.SourceFile;
GO
