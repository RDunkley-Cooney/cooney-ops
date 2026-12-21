/*
    Adds fuel and DEF cost to EXISTING broker pay tables (2026-10-18).
    Run on CnySQL1 in DBA BEFORE the updated Import-BrokerPay.ps1. Idempotent;
    keeps data. Skip if the tables were created from the current 01.

    BrokerPaySettlement (from the sheet's FUEL SUMMARY, per type):
      FuelYardPrice / FuelRoadPrice / DEFPrice   price per litre (they differ:
                                                 e.g. 0.85 yard, 0.88 road, 0.85 DEF)
      FuelYardCost / FuelRoadCost / DEFCost      total charged, HST included
      (FuelPricePerLitre is kept and now holds the road price.)
    BrokerPayFuel (each purchase, at that sheet's price per litre):
      PricePerLitre, Subtotal, HST (13%), Total

    Settlements loaded before this change have no costs. To fill them,
    delete those pay periods and drop the workbooks in again (bottom).
*/

USE [DBA];
GO

IF COL_LENGTH('dbo.BrokerPaySettlement', 'FuelYardPrice') IS NULL ALTER TABLE dbo.BrokerPaySettlement ADD FuelYardPrice decimal(8, 4)  NULL;
IF COL_LENGTH('dbo.BrokerPaySettlement', 'FuelRoadPrice') IS NULL ALTER TABLE dbo.BrokerPaySettlement ADD FuelRoadPrice decimal(8, 4)  NULL;
IF COL_LENGTH('dbo.BrokerPaySettlement', 'DEFPrice')      IS NULL ALTER TABLE dbo.BrokerPaySettlement ADD DEFPrice      decimal(8, 4)  NULL;
IF COL_LENGTH('dbo.BrokerPaySettlement', 'FuelYardCost')  IS NULL ALTER TABLE dbo.BrokerPaySettlement ADD FuelYardCost  decimal(12, 2) NULL;
IF COL_LENGTH('dbo.BrokerPaySettlement', 'FuelRoadCost')  IS NULL ALTER TABLE dbo.BrokerPaySettlement ADD FuelRoadCost  decimal(12, 2) NULL;
IF COL_LENGTH('dbo.BrokerPaySettlement', 'DEFCost')       IS NULL ALTER TABLE dbo.BrokerPaySettlement ADD DEFCost       decimal(12, 2) NULL;

IF COL_LENGTH('dbo.BrokerPayFuel', 'PricePerLitre') IS NULL ALTER TABLE dbo.BrokerPayFuel ADD PricePerLitre decimal(8, 4)  NULL;
IF COL_LENGTH('dbo.BrokerPayFuel', 'Subtotal')      IS NULL ALTER TABLE dbo.BrokerPayFuel ADD Subtotal      decimal(12, 2) NULL;
IF COL_LENGTH('dbo.BrokerPayFuel', 'HST')           IS NULL ALTER TABLE dbo.BrokerPayFuel ADD HST           decimal(12, 2) NULL;
IF COL_LENGTH('dbo.BrokerPayFuel', 'Total')         IS NULL ALTER TABLE dbo.BrokerPayFuel ADD Total         decimal(12, 2) NULL;
GO

SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME IN ('BrokerPaySettlement', 'BrokerPayFuel')
  AND COLUMN_NAME IN ('FuelYardPrice', 'FuelRoadPrice', 'DEFPrice', 'FuelYardCost', 'FuelRoadCost', 'DEFCost',
                      'PricePerLitre', 'Subtotal', 'HST', 'Total')
ORDER BY TABLE_NAME, COLUMN_NAME;
GO

/*  Reload a pay period already imported (so it gets the costs): delete it, then
    move its workbook from Processed\ back to C:\Imports\BrokerPay and run the import.

    DECLARE @P date = '2026-09-26';
    DELETE F FROM dbo.BrokerPayFuel F JOIN dbo.BrokerPaySettlement S ON S.SettlementID = F.SettlementID WHERE S.PayPeriodEnd = @P;
    DELETE I FROM dbo.BrokerPayItem I JOIN dbo.BrokerPaySettlement S ON S.SettlementID = I.SettlementID WHERE S.PayPeriodEnd = @P;
    DELETE L FROM dbo.BrokerPayLine L JOIN dbo.BrokerPaySettlement S ON S.SettlementID = L.SettlementID WHERE S.PayPeriodEnd = @P;
    DELETE FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd = @P;
    -- the September 26 workbook also has unit 875 dated 2026-09-12: repeat with @P = '2026-09-12'
    -- if that period holds nothing else, or delete just that unit.
*/
