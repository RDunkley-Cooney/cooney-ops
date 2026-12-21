-- Customer Rates: contract RULES (fuel surcharge program and schedule, accessorial policies, business rules) and the extra lane fields the audit needs.
--   RateFuelProgram / RateFuelStep : the fuel surcharge program (base price, fuel share, which price and when it is read) and its schedule (price -> surcharge %).
--   RateRuleItem                   : one row per accessorial charge (Kind ACCESSORIAL) or business rule (Kind BUSINESS), each with the contract section it came from (SourceRef).
--                                    MatchWords = the words that identify this charge on the TMW accessorial lines (comma separated, found in the TMW Charge Code or Charge Description).
--   RateItem.ConsigneeName / ExtRef / AllocTons / LaneRole / BackupOrigin / BackupRate : the customer's plant name, the customer's own lane (item) number, the tons awarded, PRIMARY, and the backup plant with its rate.
-- Read with report_ro, written with fuel_editor (same as the other Rate tables). SQL Server 2008 compatible; safe to run more than once. Run in the DBA database.
USE [DBA];
GO
IF COL_LENGTH('dbo.RateItem', 'ConsigneeName') IS NULL ALTER TABLE dbo.RateItem ADD ConsigneeName nvarchar(150) NULL;
IF COL_LENGTH('dbo.RateItem', 'ExtRef') IS NULL ALTER TABLE dbo.RateItem ADD ExtRef varchar(30) NULL;
IF COL_LENGTH('dbo.RateItem', 'AllocTons') IS NULL ALTER TABLE dbo.RateItem ADD AllocTons decimal(12,2) NULL;
IF COL_LENGTH('dbo.RateItem', 'LaneRole') IS NULL ALTER TABLE dbo.RateItem ADD LaneRole varchar(10) NULL;
IF COL_LENGTH('dbo.RateItem', 'BackupOrigin') IS NULL ALTER TABLE dbo.RateItem ADD BackupOrigin nvarchar(120) NULL;   -- the backup plant a load can come from, and its rate per ton
IF COL_LENGTH('dbo.RateItem', 'BackupRate') IS NULL ALTER TABLE dbo.RateItem ADD BackupRate decimal(12,4) NULL;
GO
IF OBJECT_ID('dbo.RateFuelProgram', 'U') IS NULL
CREATE TABLE dbo.RateFuelProgram (
    ProgramID     int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateFuelProgram PRIMARY KEY,
    CustomerID    int NOT NULL CONSTRAINT FK_RateFuelProgram_Customer FOREIGN KEY REFERENCES dbo.RateCustomer(CustomerID) ON DELETE CASCADE,
    Title         nvarchar(120) NOT NULL,
    BasePrice     decimal(8,4) NOT NULL,          -- the fuel price built into the rates ($ per litre): no surcharge at this price
    FuelPortion   decimal(8,3) NOT NULL,          -- the % of total costs that fuel represents (the formula multiplies the price change by this)
    PriceSource   varchar(20)  NOT NULL CONSTRAINT DF_RateFuelProgram_Src DEFAULT ('FCA'),
    Timing        varchar(20)  NOT NULL CONSTRAINT DF_RateFuelProgram_Timing DEFAULT ('LASTTHU'),   -- LASTTHU = price issued the last Thursday of the previous month, in effect all month
    AppliesTo     nvarchar(200) NULL,
    Tolerance     decimal(6,3) NOT NULL CONSTRAINT DF_RateFuelProgram_Tol DEFAULT (0.15),          -- points of surcharge % that still count as matching
    EffectiveDate date NULL, ExpiryDate date NULL,
    Body          nvarchar(2000) NULL, SourceRef nvarchar(200) NULL,
    LastUpdated   datetime NOT NULL CONSTRAINT DF_RateFuelProgram_Upd DEFAULT (GETDATE()), LastUpdatedBy nvarchar(100) NULL
);
GO
IF OBJECT_ID('dbo.RateFuelStep', 'U') IS NULL
CREATE TABLE dbo.RateFuelStep (
    ProgramID int NOT NULL CONSTRAINT FK_RateFuelStep_Program FOREIGN KEY REFERENCES dbo.RateFuelProgram(ProgramID) ON DELETE CASCADE,
    Price     decimal(8,4) NOT NULL,
    Pct       decimal(8,3) NOT NULL,
    Notes     nvarchar(200) NULL,
    CONSTRAINT PK_RateFuelStep PRIMARY KEY (ProgramID, Price)
);
GO
IF OBJECT_ID('dbo.RateRuleItem', 'U') IS NULL
CREATE TABLE dbo.RateRuleItem (
    RuleID        int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateRuleItem PRIMARY KEY,
    CustomerID    int NOT NULL CONSTRAINT FK_RateRuleItem_Customer FOREIGN KEY REFERENCES dbo.RateCustomer(CustomerID) ON DELETE CASCADE,
    Kind          varchar(12) NOT NULL CONSTRAINT CK_RateRuleItem_Kind CHECK (Kind IN ('ACCESSORIAL','BUSINESS')),
    RuleCode      varchar(30) NOT NULL,           -- LOAD_DET, UNLOAD_DET, TONU, SPLIT, HOLSUN, RETURN, OOR, DEADHEAD, RECONSIGN ... (the audit knows these codes)
    Title         nvarchar(120) NOT NULL,
    Charge        decimal(12,4) NULL,             -- the amount (dollars, or the % when ChargeUnit is PCT_RATE)
    ChargeUnit    varchar(12) NULL,               -- HOUR, EACH, MILE, PCT_RATE
    FreeMinutes   int NULL, IncrementMinutes int NULL, IncrementCharge decimal(12,4) NULL, MaxHours decimal(6,2) NULL,
    Body          nvarchar(2000) NULL,            -- the rule in the contract's words (shortened)
    MatchWords    nvarchar(300) NULL,
    AuditMode     varchar(8) NOT NULL CONSTRAINT DF_RateRuleItem_Audit DEFAULT ('MANUAL') CONSTRAINT CK_RateRuleItem_Audit CHECK (AuditMode IN ('AUTO','MANUAL')),
    SourceRef     nvarchar(200) NULL,
    SortOrder     int NOT NULL CONSTRAINT DF_RateRuleItem_Sort DEFAULT (0),
    LastUpdated   datetime NOT NULL CONSTRAINT DF_RateRuleItem_Upd DEFAULT (GETDATE()), LastUpdatedBy nvarchar(100) NULL
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateRuleItem_Customer') CREATE INDEX IX_RateRuleItem_Customer ON dbo.RateRuleItem (CustomerID, Kind, SortOrder);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateFuelProgram_Customer') CREATE INDEX IX_RateFuelProgram_Customer ON dbo.RateFuelProgram (CustomerID);
GO
GRANT SELECT ON dbo.RateFuelProgram TO [report_ro]; GRANT SELECT ON dbo.RateFuelStep TO [report_ro]; GRANT SELECT ON dbo.RateRuleItem TO [report_ro];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateFuelProgram TO [fuel_editor]; GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateFuelStep TO [fuel_editor]; GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateRuleItem TO [fuel_editor];
GO
SELECT 'RateFuelProgram' AS T, COUNT(*) AS Rows FROM dbo.RateFuelProgram UNION ALL SELECT 'RateFuelStep', COUNT(*) FROM dbo.RateFuelStep UNION ALL SELECT 'RateRuleItem', COUNT(*) FROM dbo.RateRuleItem;
