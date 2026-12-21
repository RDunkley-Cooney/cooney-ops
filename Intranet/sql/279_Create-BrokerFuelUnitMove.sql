-- Broker Pay Fuel Check: move a fuel purchase to another unit (a driver bought a new unit, or the card was on the wrong truck).
-- One row per moved purchase: it counts for ToUnit and no longer for FromUnit on the Broker Pay Fuel Check and the broker fuel flags.
-- RecID is the purchase's id as the Broker Pay Fuel Check shows it: dbo.FuelDetail.id, or minus the FuelTransactionID for a card purchase that has no FuelDetail row (so it can be negative).
-- Run once in the DBA database; safe to run twice (and fixes the first version of this table, which called the column FuelDetailID).
-- Other reports read the purchase's own unit until the Data side reads this table.
IF OBJECT_ID('dbo.BrokerFuelUnitMove', 'U') IS NOT NULL AND COL_LENGTH('dbo.BrokerFuelUnitMove', 'FuelDetailID') IS NOT NULL AND COL_LENGTH('dbo.BrokerFuelUnitMove', 'RecID') IS NULL
    EXEC sp_rename 'dbo.BrokerFuelUnitMove.FuelDetailID', 'RecID', 'COLUMN';
GO
IF OBJECT_ID('dbo.BrokerFuelUnitMove', 'U') IS NULL
CREATE TABLE dbo.BrokerFuelUnitMove (
    RecID    int          NOT NULL CONSTRAINT PK_BrokerFuelUnitMove PRIMARY KEY,
    FromUnit varchar(30)  NOT NULL,
    ToUnit   varchar(30)  NOT NULL,
    Note     varchar(200) NULL,
    MovedBy  varchar(100) NOT NULL,
    MovedAt  datetime     NOT NULL CONSTRAINT DF_BrokerFuelUnitMove_At DEFAULT (GETDATE())
);
GO
GRANT SELECT ON dbo.BrokerFuelUnitMove TO [report_ro];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.BrokerFuelUnitMove TO [fuel_editor];
GO
SELECT COUNT(*) AS MovedPurchases FROM dbo.BrokerFuelUnitMove;
