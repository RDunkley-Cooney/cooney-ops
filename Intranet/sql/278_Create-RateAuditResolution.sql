-- Customer Rates > Contract Audit: findings that have been looked at and cleared (for example "TMW had the wrong rate, we overbilled, it has been fixed").
-- A cleared finding leaves the open list but is never deleted: it stays under "Resolved" with who cleared it, when, the reason and a note, so the error is on record.
-- "Reopen" does not delete either: it stamps ReopenedBy / ReopenedAt on the row and the finding is open again. A finding is identified by its order, check and the billed and contract amounts,
-- so if the order is rebilled and still differs, the new difference shows up as a new open finding.
-- Safe to run more than once. SQL Server 2008 compatible. Run in the DBA database.
IF OBJECT_ID('dbo.RateAuditResolution') IS NULL
    CREATE TABLE dbo.RateAuditResolution (
        ResolutionID int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateAuditResolution PRIMARY KEY,
        CustomerID int NOT NULL, FindingKey char(40) NOT NULL, CheckType varchar(12) NOT NULL, OrderNumber varchar(30) NOT NULL, PickupDate date NULL,
        Detail nvarchar(600) NULL, Billed decimal(12,2) NULL, Contract decimal(12,2) NULL, Difference decimal(12,2) NULL,
        Reason varchar(60) NOT NULL, Note nvarchar(500) NULL,
        ResolvedBy nvarchar(100) NULL, ResolvedAt datetime NOT NULL CONSTRAINT DF_RateAuditResolution_At DEFAULT GETDATE(),
        ReopenedBy nvarchar(100) NULL, ReopenedAt datetime NULL);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateAuditResolution_Open' AND object_id = OBJECT_ID('dbo.RateAuditResolution'))
    CREATE UNIQUE INDEX IX_RateAuditResolution_Open ON dbo.RateAuditResolution (CustomerID, FindingKey) WHERE ReopenedAt IS NULL;
GO
GRANT SELECT, INSERT, UPDATE ON dbo.RateAuditResolution TO [fuel_editor];
GO
SELECT 'Resolved findings on file' AS Info, COUNT(*) AS Rows FROM dbo.RateAuditResolution;
