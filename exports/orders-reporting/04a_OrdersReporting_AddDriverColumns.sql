/*
    Brings an EXISTING dbo.OrdersReporting to the current driver/equipment
    layout. Idempotent -- safe to re-run. Skip if you create the table fresh
    from the current 04_OrdersReporting_Create.sql.

    Final layout: one [Trailer] column, plus Pickup and Delivery versions of
    Tractor, DriverID, DriverName, Drv_Type.

    Cleans up earlier versions: drops the single-set columns (Tractor,
    DriverID, DriverName, Drv_Type) and [Pickup Trailer] / [Delivery Trailer]
    if present. [Trailer] is kept/added.

    New columns are NULL until the next run of usp_RefreshOrdersReporting
    (full truncate+reload), so run that after this.

    Run on CnySQL1, in the same database as dbo.OrdersReporting (USE it first).
*/

USE [DBA];
GO

IF COL_LENGTH('dbo.OrdersReporting', 'Tractor')          IS NOT NULL ALTER TABLE dbo.OrdersReporting DROP COLUMN [Tractor];
IF COL_LENGTH('dbo.OrdersReporting', 'DriverID')         IS NOT NULL ALTER TABLE dbo.OrdersReporting DROP COLUMN [DriverID];
IF COL_LENGTH('dbo.OrdersReporting', 'DriverName')       IS NOT NULL ALTER TABLE dbo.OrdersReporting DROP COLUMN [DriverName];
IF COL_LENGTH('dbo.OrdersReporting', 'Drv_Type')         IS NOT NULL ALTER TABLE dbo.OrdersReporting DROP COLUMN [Drv_Type];
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup Trailer')   IS NOT NULL ALTER TABLE dbo.OrdersReporting DROP COLUMN [Pickup Trailer];
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery Trailer') IS NOT NULL ALTER TABLE dbo.OrdersReporting DROP COLUMN [Delivery Trailer];
GO

IF COL_LENGTH('dbo.OrdersReporting', 'Trailer')              IS NULL ALTER TABLE dbo.OrdersReporting ADD [Trailer]              varchar(20)  NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup Tractor')       IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup Tractor]       varchar(20)  NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup DriverID')      IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup DriverID]      varchar(20)  NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup DriverName')    IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup DriverName]    varchar(100) NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup Drv_Type')      IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup Drv_Type]      varchar(20)  NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery Tractor')     IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery Tractor]     varchar(20)  NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery DriverID')    IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery DriverID]    varchar(20)  NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery DriverName')  IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery DriverName]  varchar(100) NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery Drv_Type')    IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery Drv_Type]    varchar(20)  NULL;
GO
