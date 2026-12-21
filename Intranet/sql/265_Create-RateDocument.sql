-- Customer Rates: contract documents (PDF) stored in SQL Server, so they are covered by the database backups, with an audit log of every upload / download / retire.
-- Each file keeps its SHA-256 fingerprint (checked on every download). Replacing a document adds a new version; nothing is ever deleted (a document is "retired" instead).
-- Safe to run more than once. SQL Server 2008 compatible. Run in the DBA database.
IF OBJECT_ID('dbo.RateDocument') IS NULL
    CREATE TABLE dbo.RateDocument (
        DocID int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateDocument PRIMARY KEY,
        CustomerID int NOT NULL, Title nvarchar(200) NOT NULL, DocType varchar(30) NOT NULL, EffectiveDate date NULL, Notes nvarchar(1000) NULL,
        FileName nvarchar(260) NOT NULL, SizeBytes int NOT NULL, Sha256 char(64) NOT NULL, Data varbinary(max) NULL,
        ReplacesDocID int NULL, IsCurrent bit NOT NULL CONSTRAINT DF_RateDocument_Cur DEFAULT 1, RetiredBy nvarchar(100) NULL, RetiredAt datetime NULL,
        UploadedBy nvarchar(100) NULL, UploadedAt datetime NOT NULL CONSTRAINT DF_RateDocument_At DEFAULT GETDATE());
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateDocument_Cust' AND object_id = OBJECT_ID('dbo.RateDocument')) CREATE INDEX IX_RateDocument_Cust ON dbo.RateDocument (CustomerID, IsCurrent);
GO
IF OBJECT_ID('dbo.RateDocumentLog') IS NULL
    CREATE TABLE dbo.RateDocumentLog (
        LogID int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateDocumentLog PRIMARY KEY, DocID int NULL, CustomerID int NULL, Action varchar(20) NOT NULL,
        Who nvarchar(100) NULL, Detail nvarchar(300) NULL, IP varchar(45) NULL, At datetime NOT NULL CONSTRAINT DF_RateDocumentLog_At DEFAULT GETDATE());
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateDocumentLog_Cust' AND object_id = OBJECT_ID('dbo.RateDocumentLog')) CREATE INDEX IX_RateDocumentLog_Cust ON dbo.RateDocumentLog (CustomerID, At);
GO
-- the editor login reads and writes documents; the log can only be added to (no update / delete), so it stays a trustworthy record
GRANT SELECT, INSERT, UPDATE ON dbo.RateDocument TO [fuel_editor];
GRANT SELECT, INSERT ON dbo.RateDocumentLog TO [fuel_editor];
GO
