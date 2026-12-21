-- Customer Rates: the yearly lane summary from the rates workbook ("2024 Loads": billed miles, leg miles, weight, orders, line haul, fuel, accessorial, total).
-- One row per customer + year + lane label. The averages (revenue per billed mile, per leg mile, per ton) are worked out on the page, not stored.
-- Safe to run more than once. SQL Server 2008 compatible. Run in the DBA database.
IF OBJECT_ID('dbo.RateLaneStat') IS NULL
    CREATE TABLE dbo.RateLaneStat (
        StatID      int IDENTITY(1,1) NOT NULL CONSTRAINT PK_RateLaneStat PRIMARY KEY,
        CustomerID  int NOT NULL,
        StatYear    int NOT NULL,
        Lane        nvarchar(200) NOT NULL,
        BilledMiles numeric(14,2) NULL, LegMiles numeric(14,2) NULL, Weight numeric(16,2) NULL, Orders int NULL,
        LineHaul    numeric(14,2) NULL, Fuel numeric(14,2) NULL, Accessorial numeric(14,2) NULL, Total numeric(14,2) NULL,
        SortOrder   int NOT NULL CONSTRAINT DF_RateLaneStat_Sort DEFAULT 0
    );
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_RateLaneStat_Cust' AND object_id = OBJECT_ID('dbo.RateLaneStat'))
    CREATE INDEX IX_RateLaneStat_Cust ON dbo.RateLaneStat (CustomerID, StatYear);
GO
GRANT SELECT ON dbo.RateLaneStat TO [report_ro];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateLaneStat TO [fuel_editor];
GO
