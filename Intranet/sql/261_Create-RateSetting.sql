-- Customer Rates: a small settings table (the rate-letter letterhead address lives here so every letter, on every computer, uses it).
-- Safe to run more than once. SQL Server 2008 compatible. Run in the DBA database.
IF OBJECT_ID('dbo.RateSetting') IS NULL
    CREATE TABLE dbo.RateSetting (SettingKey varchar(40) NOT NULL CONSTRAINT PK_RateSetting PRIMARY KEY, SettingValue nvarchar(1000) NULL, LastUpdated datetime NULL, LastUpdatedBy nvarchar(100) NULL);
GO
GRANT SELECT ON dbo.RateSetting TO [report_ro];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateSetting TO [fuel_editor];
GO
