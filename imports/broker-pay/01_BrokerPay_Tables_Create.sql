/*
    Owner-operator (broker) settlements, from the CBS Owner Operator pay
    workbook (one sheet per unit, e.g. CBS_Owner_Operator_January_3-2026_ppe.xlsx).
    Run on CnySQL1 in DBA. Safe to re-run: tables are only created if missing
    (never drops data); grants are re-applied.

    Filled by Import-BrokerPay.ps1 (Task 23).

      dbo.BrokerPaySettlement  one row per unit per pay period: who, totals
      dbo.BrokerPayLine        the PAYMENTS list: one row per order paid
      dbo.BrokerPayItem        earnings items (weekend, training, referrals,
                               payroll adjustments ...) and deductions
                               (insurance, fuel, repairs, tolls ...), as listed
      dbo.BrokerPayFuel        fuel and DEF purchases listed on the sheet
    vBrokerPayLineCheck (script 03) ties the payment lines to TMW orders.

    Amounts are as on the sheet, rounded to the cent. Deductions are stored
    as positive amounts.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.BrokerPaySettlement', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.BrokerPaySettlement (
        SettlementID        int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_BrokerPaySettlement PRIMARY KEY,
        PayPeriodEnd        date            NOT NULL,       -- "Pay Period End:"
        PayDate             date            NULL,           -- "To Be Paid:"
        Unit                varchar(10)     NOT NULL,       -- "Unit#:" (814); tractor on the lines is 814T
        CompanyName         varchar(100)    NULL,           -- "Company Name:" (the owner-operator business)
        DriverName          varchar(100)    NULL,
        EmpID               varchar(20)     NULL,           -- "Emp ID:"
        BusinessNumber      varchar(30)     NULL,           -- "Business #:"
        MilesLoadedPay      decimal(12, 2)  NULL,           -- Sub-total row: Miles - LD
        MilesEmptyPay       decimal(12, 2)  NULL,           --                Miles - MT
        CementGross         decimal(12, 2)  NULL,           --                Cement Gross
        HourlyPay           decimal(12, 2)  NULL,           --                Hours
        BonusPay            decimal(12, 2)  NULL,           --                Bonus
        WeekendPay          decimal(12, 2)  NULL,           --                Weekend
        OtherEarnings       decimal(12, 2)  NULL,           -- training, adjustments, company truck, referrals ... (BrokerPayItem)
        TotalEarnings       decimal(12, 2)  NULL,           -- total before deductions
        Deductions          decimal(12, 2)  NULL,           -- deductions Total, incl. HST
        DeductionsHST       decimal(12, 2)  NULL,
        NetPay              decimal(12, 2)  NULL,
        HoldbackBalance     decimal(12, 2)  NULL,           -- "Holdback" (amount held)
        FuelYardLitres      decimal(12, 2)  NULL,
        FuelRoadLitres      decimal(12, 2)  NULL,
        DEFLitres           decimal(12, 2)  NULL,
        FuelPricePerLitre   decimal(8, 4)   NULL,           -- road price (kept for compatibility)
        FuelYardPrice       decimal(8, 4)   NULL,           -- FUEL SUMMARY price per litre, by type
        FuelRoadPrice       decimal(8, 4)   NULL,
        DEFPrice            decimal(8, 4)   NULL,
        FuelYardCost        decimal(12, 2)  NULL,           -- FUEL SUMMARY total charged (HST included), by type
        FuelRoadCost        decimal(12, 2)  NULL,
        DEFCost             decimal(12, 2)  NULL,
        PaymentLines        int             NULL,
        PaymentLinesTotal   decimal(12, 2)  NULL,
        SourceFile          varchar(260)    NULL,
        SheetName           varchar(50)     NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_BrokerPaySettlement_Import DEFAULT GETDATE(),
        CONSTRAINT UQ_BrokerPaySettlement UNIQUE (PayPeriodEnd, Unit)
    );
    CREATE INDEX IX_BrokerPaySettlement_Emp ON dbo.BrokerPaySettlement (EmpID, PayPeriodEnd);
END
GO

IF OBJECT_ID('dbo.BrokerPayLine', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.BrokerPayLine (
        LineID              int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_BrokerPayLine PRIMARY KEY,
        SettlementID        int             NOT NULL CONSTRAINT FK_BrokerPayLine_Settlement
                                                REFERENCES dbo.BrokerPaySettlement (SettlementID),
        PayPeriodEnd        date            NOT NULL,
        Unit                varchar(10)     NOT NULL,
        LineNumber          int             NOT NULL,       -- order on the sheet, from 1
        OrderNumber         varchar(20)     NULL,           -- = OrdersReporting [Order Number]
        OrderDateTime       datetime        NULL,           -- "Date/Time"
        ShipperCity         varchar(60)     NULL,
        ConsigneeCity       varchar(60)     NULL,
        Tractor             varchar(20)     NULL,
        Trailer             varchar(20)     NULL,
        Gross               decimal(12, 2)  NULL,
        Hourly              decimal(12, 2)  NULL,
        Bonus               decimal(12, 2)  NULL,
        Weekend             decimal(12, 2)  NULL,
        Total               decimal(12, 2)  NULL,
        Note                varchar(200)    NULL,           -- text typed in the Hourly / Bonus / Weekend cells
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_BrokerPayLine_Import DEFAULT GETDATE()
    );
    CREATE INDEX IX_BrokerPayLine_Order      ON dbo.BrokerPayLine (OrderNumber);
    CREATE INDEX IX_BrokerPayLine_Settlement ON dbo.BrokerPayLine (SettlementID);
    CREATE INDEX IX_BrokerPayLine_Unit_Date  ON dbo.BrokerPayLine (Unit, OrderDateTime);
END
GO

IF OBJECT_ID('dbo.BrokerPayItem', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.BrokerPayItem (
        ItemID              int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_BrokerPayItem PRIMARY KEY,
        SettlementID        int             NOT NULL CONSTRAINT FK_BrokerPayItem_Settlement
                                                REFERENCES dbo.BrokerPaySettlement (SettlementID),
        PayPeriodEnd        date            NOT NULL,
        Unit                varchar(10)     NOT NULL,
        ItemType            varchar(10)     NOT NULL,       -- Earning / Deduction
        Item                varchar(60)     NOT NULL,       -- as written on the sheet ("Ins- 3.5%", "Repairs", "Referral")
        Category            varchar(30)     NULL,           -- grouped: Insurance, Fuel, DEF, Union Dues, Inspection, Repairs ...
        Amount              decimal(12, 2)  NULL,
        HST                 decimal(12, 2)  NULL,
        Total               decimal(12, 2)  NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_BrokerPayItem_Import DEFAULT GETDATE()
    );
    CREATE INDEX IX_BrokerPayItem_Settlement ON dbo.BrokerPayItem (SettlementID);
    CREATE INDEX IX_BrokerPayItem_Category   ON dbo.BrokerPayItem (Category, PayPeriodEnd);
END
GO

IF OBJECT_ID('dbo.BrokerPayFuel', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.BrokerPayFuel (
        FuelID              int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_BrokerPayFuel PRIMARY KEY,
        SettlementID        int             NOT NULL CONSTRAINT FK_BrokerPayFuel_Settlement
                                                REFERENCES dbo.BrokerPaySettlement (SettlementID),
        PayPeriodEnd        date            NOT NULL,
        Unit                varchar(10)     NOT NULL,
        FuelType            varchar(10)     NOT NULL,       -- Diesel / DEF
        PurchaseDate        date            NULL,           -- as typed (see the import warnings for dates that look wrong)
        Location            varchar(60)     NULL,
        YardQty             decimal(12, 2)  NULL,           -- litres (DEF: gallons)
        RoadQty             decimal(12, 2)  NULL,           -- litres
        Litres              decimal(12, 2)  NULL,           -- total in litres (DEF gallons x 3.785)
        Vendor              varchar(60)     NULL,
        PricePerLitre       decimal(8, 4)   NULL,           -- the sheet's price for that type
        Subtotal            decimal(12, 2)  NULL,           -- litres x price
        HST                 decimal(12, 2)  NULL,           -- 13%
        Total               decimal(12, 2)  NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_BrokerPayFuel_Import DEFAULT GETDATE()
    );
    CREATE INDEX IX_BrokerPayFuel_Settlement ON dbo.BrokerPayFuel (SettlementID);
END
GO

GRANT SELECT, INSERT ON dbo.BrokerPaySettlement TO [import_svc];
GRANT SELECT, INSERT ON dbo.BrokerPayLine       TO [import_svc];
GRANT SELECT, INSERT ON dbo.BrokerPayItem       TO [import_svc];
GRANT SELECT, INSERT ON dbo.BrokerPayFuel       TO [import_svc];
GO

IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.BrokerPaySettlement TO [report_ro]; GRANT SELECT ON dbo.BrokerPayLine TO [report_ro];
            GRANT SELECT ON dbo.BrokerPayItem TO [report_ro]; GRANT SELECT ON dbo.BrokerPayFuel TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.BrokerPaySettlement TO [reporting_svc]; GRANT SELECT ON dbo.BrokerPayLine TO [reporting_svc];
            GRANT SELECT ON dbo.BrokerPayItem TO [reporting_svc]; GRANT SELECT ON dbo.BrokerPayFuel TO [reporting_svc];');
GO

SELECT name, create_date FROM sys.tables
WHERE name IN ('BrokerPaySettlement', 'BrokerPayLine', 'BrokerPayItem', 'BrokerPayFuel');
GO
