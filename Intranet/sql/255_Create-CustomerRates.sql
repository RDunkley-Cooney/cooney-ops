-- Customer Rates and contracts: one row per account (customer, or 3rd party carrier we pay) with its contract dates, whether it is still a customer, whether the rates
-- are held for next year and when it was last updated; its contacts (any number), its rate schedules (lane rates, mileage tariffs) and the numbered agreement terms.
-- Type: A = lane rates (flat rate per load), B = accessorial agreement only, C = 3rd party carrier (what we pay), D = mileage tariff + point-to-point rates, E = mileage tariff.
-- Everything is read with report_ro and written with the existing fuel_editor login (no new login or config.php change).
-- Written for SQL Server 2008. Safe to run more than once.
USE [DBA];
GO
IF OBJECT_ID('dbo.RateCustomer', 'U') IS NULL
CREATE TABLE dbo.RateCustomer (
    CustomerID      int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateCustomer PRIMARY KEY,
    Name            nvarchar(200) NOT NULL,
    TMWCode         varchar(30)   NULL,                      -- the TMW account code
    RateType        char(1)       NOT NULL CONSTRAINT DF_RateCustomer_Type DEFAULT ('A') CONSTRAINT CK_RateCustomer_Type CHECK (RateType IN ('A','B','C','D','E')),
    EffectiveDate   date          NULL,                      -- the agreement runs from ...
    ExpiryDate      date          NULL,                      -- ... to (blank = no end date on file)
    IsActive        bit           NOT NULL CONSTRAINT DF_RateCustomer_Active DEFAULT (1),   -- 0 = no longer a customer
    InactiveDate    date          NULL,
    InactiveReason  nvarchar(300) NULL,
    RatesHeldYear   int           NULL,                      -- the year the rates are held for (2027 = held for 2027); blank = not held
    RatesHeldDate   date          NULL,                      -- when we agreed to hold them
    RatesHeldNote   nvarchar(300) NULL,
    Notes           nvarchar(max) NULL,
    CreatedAt       datetime      NOT NULL CONSTRAINT DF_RateCustomer_Created DEFAULT (GETDATE()),
    CreatedBy       nvarchar(100) NULL,
    LastUpdated     datetime      NOT NULL CONSTRAINT DF_RateCustomer_Updated DEFAULT (GETDATE()),   -- any change to the account, its contacts, rates or terms
    LastUpdatedBy   nvarchar(100) NULL
);
GO
IF OBJECT_ID('dbo.RateContact', 'U') IS NULL
CREATE TABLE dbo.RateContact (
    ContactID   int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateContact PRIMARY KEY,
    CustomerID  int NOT NULL CONSTRAINT FK_RateContact_Customer FOREIGN KEY REFERENCES dbo.RateCustomer(CustomerID) ON DELETE CASCADE,
    Name        nvarchar(150) NULL,
    Title       nvarchar(150) NULL,
    Email       nvarchar(200) NULL,
    Phone       nvarchar(80)  NULL,
    IsPrimary   bit NOT NULL CONSTRAINT DF_RateContact_Primary DEFAULT (0),
    Notes       nvarchar(300) NULL,
    SortOrder   int NOT NULL CONSTRAINT DF_RateContact_Sort DEFAULT (0)
);
GO
IF OBJECT_ID('dbo.RateSchedule', 'U') IS NULL
CREATE TABLE dbo.RateSchedule (   -- a table of rates: Kind LANE (origin to destination) or MILEAGE (distance bands)
    ScheduleID  int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateSchedule PRIMARY KEY,
    CustomerID  int NOT NULL CONSTRAINT FK_RateSchedule_Customer FOREIGN KEY REFERENCES dbo.RateCustomer(CustomerID) ON DELETE CASCADE,
    Kind        varchar(10) NOT NULL CONSTRAINT CK_RateSchedule_Kind CHECK (Kind IN ('LANE','MILEAGE')),
    Title       nvarchar(200) NOT NULL,
    RateUnit    nvarchar(40) NULL,
    SortOrder   int NOT NULL CONSTRAINT DF_RateSchedule_Sort DEFAULT (0)
);
GO
IF OBJECT_ID('dbo.RateItem', 'U') IS NULL
CREATE TABLE dbo.RateItem (       -- one row of a schedule: a lane, or a distance band
    ItemID      int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateItem PRIMARY KEY,
    ScheduleID  int NOT NULL CONSTRAINT FK_RateItem_Schedule FOREIGN KEY REFERENCES dbo.RateSchedule(ScheduleID) ON DELETE CASCADE,
    Origin      nvarchar(120) NULL,
    Destination nvarchar(120) NULL,
    MileFrom    int NULL,
    MileTo      int NULL,
    Notes       nvarchar(300) NULL,
    SortOrder   int NOT NULL CONSTRAINT DF_RateItem_Sort DEFAULT (0)
);
GO
IF OBJECT_ID('dbo.RatePrice', 'U') IS NULL
CREATE TABLE dbo.RatePrice (      -- the rate of an item for a period (a year such as 2026, or an effective date)
    ItemID        int NOT NULL CONSTRAINT FK_RatePrice_Item FOREIGN KEY REFERENCES dbo.RateItem(ItemID) ON DELETE CASCADE,
    Period        varchar(20) NOT NULL,
    EffectiveDate date NULL,
    Rate          decimal(12,4) NULL,
    CONSTRAINT PK_RatePrice PRIMARY KEY (ItemID, Period)
);
GO
IF OBJECT_ID('dbo.RateTerm', 'U') IS NULL
CREATE TABLE dbo.RateTerm (       -- the numbered clauses of the agreement (accessorial charges, free time, demurrage, fuel surcharge ...)
    TermID      int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateTerm PRIMARY KEY,
    CustomerID  int NOT NULL CONSTRAINT FK_RateTerm_Customer FOREIGN KEY REFERENCES dbo.RateCustomer(CustomerID) ON DELETE CASCADE,
    SortOrder   int NOT NULL CONSTRAINT DF_RateTerm_Sort DEFAULT (0),
    TermText    nvarchar(max) NOT NULL
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateContact_Customer') CREATE INDEX IX_RateContact_Customer ON dbo.RateContact (CustomerID);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateSchedule_Customer') CREATE INDEX IX_RateSchedule_Customer ON dbo.RateSchedule (CustomerID);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateItem_Schedule') CREATE INDEX IX_RateItem_Schedule ON dbo.RateItem (ScheduleID);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateTerm_Customer') CREATE INDEX IX_RateTerm_Customer ON dbo.RateTerm (CustomerID);
GO
GRANT SELECT ON dbo.RateCustomer TO [report_ro]; GRANT SELECT ON dbo.RateContact TO [report_ro]; GRANT SELECT ON dbo.RateSchedule TO [report_ro];
GRANT SELECT ON dbo.RateItem TO [report_ro]; GRANT SELECT ON dbo.RatePrice TO [report_ro]; GRANT SELECT ON dbo.RateTerm TO [report_ro];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateCustomer TO [fuel_editor]; GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateContact TO [fuel_editor];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateSchedule TO [fuel_editor]; GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateItem TO [fuel_editor];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RatePrice TO [fuel_editor]; GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateTerm TO [fuel_editor];
GO
-- The Home card and its page. CUSTOMER RATES ARE COMMERCIAL DATA: a row in UserPagePermission means "restricted", so the card starts open to everyone;
-- after running this, restrict Customer Rates to the people who need it in Manage Permissions.
IF NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'customer-rates')
    INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder) VALUES (NULL, 'customer-rates', 'Customer Rates', '/rates/', 12);
GO
SELECT PageKey, DisplayName, RelativePath, SortOrder FROM dbo.AppPages WHERE PageKey = 'customer-rates';
