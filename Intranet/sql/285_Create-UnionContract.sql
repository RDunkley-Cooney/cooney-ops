-- Payroll > Union Contracts (/payroll/contracts/): the union contracts, one per local (879 first; 91, 931 and 938 can be added), split into their clauses, with the rates and amounts they set and the PDF copies.
-- Run this one first, then 286 (the Local 879 contract). Safe to run more than once. SQL Server 2008 compatible.
--   UnionContract            : one row per contract (local, dates, status)
--   UnionContractClause      : one row per clause (Part Main = the agreement and Appendix A, Broker = Appendix B). A clause longer than 2000 characters carries on in Seq 2, 3 ...
--   UnionContractRate        : every rate and amount, with the clause it comes from. Part Driver = company drivers, Broker = independent contractors. MilesFrom / MilesTo = a distance band.
--   UnionContractDocument    : the PDF copies (nothing is deleted: a replaced copy is retired); UnionContractDocumentLog: every upload, download and retire
USE [DBA];
GO
IF OBJECT_ID('dbo.UnionContract', 'U') IS NULL
CREATE TABLE dbo.UnionContract (
    ContractID      int IDENTITY(1,1) NOT NULL CONSTRAINT PK_UnionContract PRIMARY KEY,
    LocalNo         varchar(10)    NOT NULL,          -- 879, 91, 931, 938 (as DriverPaySettlement.UnionLocal)
    UnionName       nvarchar(120)  NOT NULL,
    Terminal        nvarchar(60)   NULL,
    Status          varchar(20)    NOT NULL,          -- Proposed / Voted in / Signed / Expired
    RatifiedDate    date           NULL,
    EffectiveDate   date           NOT NULL,
    ExpiryDate      date           NULL,
    StartsConfirmed bit            NOT NULL CONSTRAINT DF_UnionContract_Starts DEFAULT (0),   -- 0 = a rate start date the contract leaves open is assumed
    Notes           nvarchar(1000) NULL,
    LastUpdated     datetime       NOT NULL CONSTRAINT DF_UnionContract_Upd DEFAULT (GETDATE()),
    CONSTRAINT UQ_UnionContract UNIQUE (LocalNo, EffectiveDate)
);
GO
IF OBJECT_ID('dbo.UnionContractClause', 'U') IS NULL
CREATE TABLE dbo.UnionContractClause (
    ClauseID     int IDENTITY(1,1) NOT NULL CONSTRAINT PK_UnionContractClause PRIMARY KEY,
    ContractID   int            NOT NULL CONSTRAINT FK_UnionContractClause_Contract REFERENCES dbo.UnionContract (ContractID),
    Part         varchar(10)    NOT NULL,             -- Main / Broker
    Section      nvarchar(60)   NOT NULL,             -- our grouping of the articles ("Pay and hours")
    ArticleNo    varchar(5)     NOT NULL,             -- 1 to 57, A, B
    ArticleTitle nvarchar(100)  NOT NULL,
    ClauseNo     nvarchar(80)   NOT NULL,             -- 24.1
    Seq          int            NOT NULL CONSTRAINT DF_UnionContractClause_Seq DEFAULT (1),
    Body         nvarchar(2000) NOT NULL,             -- the contract's wording, one paragraph a line
    IsPay        bit            NOT NULL CONSTRAINT DF_UnionContractClause_Pay DEFAULT (0),   -- affects what somebody is paid
    SourcePage   int            NULL,                 -- page of the PDF
    SortOrder    int            NOT NULL,
    CONSTRAINT UQ_UnionContractClause UNIQUE (ContractID, ClauseNo, Seq)
);
GO
IF OBJECT_ID('dbo.UnionContractRate', 'U') IS NULL
CREATE TABLE dbo.UnionContractRate (
    RateID        int IDENTITY(1,1) NOT NULL CONSTRAINT PK_UnionContractRate PRIMARY KEY,
    ContractID    int            NOT NULL CONSTRAINT FK_UnionContractRate_Contract REFERENCES dbo.UnionContract (ContractID),
    Part          varchar(10)    NOT NULL,            -- Driver / Broker
    RateCode      varchar(20)    NOT NULL,            -- HOUR, MILE, OT_AFTER, LOAD ... (the pay checks will use these)
    Title         nvarchar(120)  NOT NULL,
    Period        nvarchar(30)   NOT NULL CONSTRAINT DF_UnionContractRate_Period DEFAULT (N''),  -- as the contract names it: "Year 1", "June 1, 2027"; blank = the whole contract
    EffectiveDate date           NULL,                -- NULL = not known yet
    Amount        decimal(12, 4) NOT NULL,
    Unit          varchar(20)    NOT NULL,            -- hour, mile, tonne, litre, %, hours ...
    MilesFrom     int            NULL,
    MilesTo       int            NULL,
    ClauseNo      nvarchar(80)   NULL,
    Note          nvarchar(200)  NULL,
    SortOrder     int            NOT NULL
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_UnionContractRate_Contract' AND object_id = OBJECT_ID('dbo.UnionContractRate'))
    CREATE INDEX IX_UnionContractRate_Contract ON dbo.UnionContractRate (ContractID, Part, RateCode, EffectiveDate);
GO
IF OBJECT_ID('dbo.UnionContractDocument', 'U') IS NULL
CREATE TABLE dbo.UnionContractDocument (
    DocID       int IDENTITY(1,1) NOT NULL CONSTRAINT PK_UnionContractDocument PRIMARY KEY,
    ContractID  int            NOT NULL CONSTRAINT FK_UnionContractDocument_Contract REFERENCES dbo.UnionContract (ContractID),
    Title       nvarchar(200)  NOT NULL,
    FileName    nvarchar(260)  NOT NULL,
    SizeBytes   int            NOT NULL,
    Sha256      char(64)       NOT NULL,
    Data        varbinary(max) NULL,
    IsComplete  bit            NOT NULL CONSTRAINT DF_UnionContractDocument_Done DEFAULT (0),   -- 1 once the whole file has been stored
    IsCurrent   bit            NOT NULL CONSTRAINT DF_UnionContractDocument_Cur DEFAULT (1),
    UploadedBy  nvarchar(100)  NULL,
    UploadedAt  datetime       NOT NULL CONSTRAINT DF_UnionContractDocument_At DEFAULT (GETDATE()),
    RetiredBy   nvarchar(100)  NULL,
    RetiredAt   datetime       NULL
);
GO
IF OBJECT_ID('dbo.UnionContractDocumentLog', 'U') IS NULL
CREATE TABLE dbo.UnionContractDocumentLog (
    LogID  int IDENTITY(1,1) NOT NULL CONSTRAINT PK_UnionContractDocumentLog PRIMARY KEY,
    DocID  int NULL, Action varchar(20) NOT NULL, Who nvarchar(100) NULL, Detail nvarchar(300) NULL, IP varchar(45) NULL,
    At     datetime NOT NULL CONSTRAINT DF_UnionContractDocumentLog_At DEFAULT (GETDATE())
);
GO
GRANT SELECT ON dbo.UnionContract TO [report_ro];
GRANT SELECT ON dbo.UnionContractClause TO [report_ro];
GRANT SELECT ON dbo.UnionContractRate TO [report_ro];
GRANT SELECT ON dbo.UnionContractDocument TO [report_ro];
GRANT SELECT, INSERT, UPDATE ON dbo.UnionContractDocument TO [fuel_editor];
GRANT SELECT, INSERT ON dbo.UnionContractDocumentLog TO [fuel_editor];   -- the log can only be added to
GO
-- The page. This is payroll data: a new page is open to everyone until it is restricted in Manage Permissions.
DECLARE @P int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'payroll');
IF @P IS NULL RAISERROR('payroll is not in dbo.AppPages.', 16, 1);
ELSE IF NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'payroll-contracts')
BEGIN
    INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder)
    VALUES (@P, 'payroll-contracts', 'Union Contracts', '/payroll/contracts/', ISNULL((SELECT MAX(SortOrder) FROM dbo.AppPages WHERE ParentPageID = @P), 0) + 10);
    -- the first time only: whoever is restricted from Payroll or Driver Pay is restricted from this page too (change it in Manage Permissions)
    INSERT INTO dbo.UserPagePermission (UserID, PageID)
    SELECT DISTINCT u.UserID, n.PageID
    FROM dbo.UserPagePermission u JOIN dbo.AppPages d ON d.PageID = u.PageID AND d.PageKey IN ('payroll', 'payroll-driver-pay')
    CROSS JOIN dbo.AppPages n WHERE n.PageKey = 'payroll-contracts';
END
GO
-- Check: the page, and the five tables
SELECT PageKey, DisplayName, RelativePath FROM dbo.AppPages WHERE PageKey = 'payroll-contracts';
SELECT name FROM sys.tables WHERE name LIKE 'UnionContract%' ORDER BY name;
