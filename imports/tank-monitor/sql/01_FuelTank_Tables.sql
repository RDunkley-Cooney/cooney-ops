/*
    01_FuelTank_Tables.sql   (2026-11-23)   Run on CnySQL1 in DBA as an admin. Safe to re-run.

    Yard bulk tank readings from the Franklin Electric tank monitor (Brantford first), from the daily PDF reports
    (Task 32, Import-TankReport.ps1 on SYSTEMS-PC):

      dbo.FuelTankDelivery    one row per bulk delivery into a tank (DELIVERY REPORT): start / end readings, delivered
                              key: Site + TankName + StartTime (the report repeats the last delivery until the next one)
      dbo.FuelTankInventory   one row per tank reading (INVENTORY REPORT)          key: Site + TankName + ReadingTime

      dbo.vFuelTankInventory  readings with % full
      dbo.vFuelTankUsage      litres used between one reading and the next: previous + delivered in between - current
      dbo.vFuelTankDelivery   deliveries with the litres added and the tank level before / after

    Volumes are litres, levels cm, temperatures C. Net = temperature-corrected (15 C) volume.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.FuelTankDelivery', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FuelTankDelivery (
        FuelTankDeliveryID  int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_FuelTankDelivery PRIMARY KEY,
        Site                varchar(30)     NOT NULL,
        TankName            varchar(50)     NOT NULL,
        Product             varchar(50)     NULL,
        CapacityL           decimal(10, 2)  NULL,
        StartTime           datetime        NOT NULL,
        EndTime             datetime        NULL,
        StartGrossL         decimal(10, 2)  NULL,
        StartNetL           decimal(10, 2)  NULL,
        StartLevelCm        decimal(7, 1)   NULL,
        StartWaterCm        decimal(7, 1)   NULL,
        StartTempC          decimal(5, 1)   NULL,
        StartWaterL         decimal(10, 2)  NULL,
        StartUllageL        decimal(10, 2)  NULL,
        EndGrossL           decimal(10, 2)  NULL,
        EndNetL             decimal(10, 2)  NULL,
        EndLevelCm          decimal(7, 1)   NULL,
        EndWaterCm          decimal(7, 1)   NULL,
        EndTempC            decimal(5, 1)   NULL,
        EndWaterL           decimal(10, 2)  NULL,
        EndUllageL          decimal(10, 2)  NULL,
        DeliveredGrossL     decimal(10, 2)  NULL,
        DeliveredNetL       decimal(10, 2)  NULL,
        ReportTime          datetime        NULL,           -- the report's "Last Available" time
        SourceFile          varchar(260)    NULL,
        LoadedAt            datetime        NOT NULL CONSTRAINT DF_FuelTankDelivery_Loaded DEFAULT GETDATE()
    );
    CREATE UNIQUE INDEX UX_FuelTankDelivery ON dbo.FuelTankDelivery (Site, TankName, StartTime);
END
GO

IF OBJECT_ID('dbo.FuelTankInventory', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FuelTankInventory (
        FuelTankInventoryID int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_FuelTankInventory PRIMARY KEY,
        Site                varchar(30)     NOT NULL,
        TankName            varchar(50)     NOT NULL,
        Product             varchar(50)     NULL,
        ReadingTime         datetime        NOT NULL,
        CapacityL           decimal(10, 2)  NULL,
        GrossL              decimal(10, 2)  NULL,
        NetL                decimal(10, 2)  NULL,
        LevelCm             decimal(7, 1)   NULL,
        TempC               decimal(5, 1)   NULL,
        UllageL             decimal(10, 2)  NULL,
        WaterL              decimal(10, 2)  NULL,
        WaterCm             decimal(7, 1)   NULL,
        ReportTime          datetime        NULL,
        SourceFile          varchar(260)    NULL,
        LoadedAt            datetime        NOT NULL CONSTRAINT DF_FuelTankInventory_Loaded DEFAULT GETDATE()
    );
    CREATE UNIQUE INDEX UX_FuelTankInventory ON dbo.FuelTankInventory (Site, TankName, ReadingTime);
END
GO

-- ---------------------------------------------------------------------------
-- Views
-- ---------------------------------------------------------------------------
IF OBJECT_ID('dbo.vFuelTankInventory', 'V') IS NOT NULL DROP VIEW dbo.vFuelTankInventory;
GO
CREATE VIEW dbo.vFuelTankInventory
AS
SELECT I.Site, I.TankName, I.Product, I.ReadingTime, CAST(I.ReadingTime AS date) AS ReadingDate,
       I.CapacityL, I.GrossL, I.NetL, I.UllageL, I.LevelCm, I.TempC, I.WaterL, I.WaterCm,
       CAST(CASE WHEN I.CapacityL > 0 THEN I.GrossL * 100.0 / I.CapacityL END AS decimal(5, 1)) AS PctFull,
       I.FuelTankInventoryID
FROM dbo.FuelTankInventory AS I;
GO

IF OBJECT_ID('dbo.vFuelTankUsage', 'V') IS NOT NULL DROP VIEW dbo.vFuelTankUsage;
GO
CREATE VIEW dbo.vFuelTankUsage
AS
WITH R AS (
    SELECT I.*, ROW_NUMBER() OVER (PARTITION BY I.Site, I.TankName ORDER BY I.ReadingTime) AS rn
    FROM dbo.FuelTankInventory AS I
)
SELECT C.Site, C.TankName, C.Product,
       P.ReadingTime AS FromTime, C.ReadingTime AS ToTime,
       CAST(DATEDIFF(minute, P.ReadingTime, C.ReadingTime) / 60.0 AS decimal(7, 1)) AS Hours,
       P.NetL AS FromNetL, C.NetL AS ToNetL,
       ISNULL(D.DeliveredNetL, 0) AS DeliveredNetL, ISNULL(D.Deliveries, 0) AS Deliveries,
       CAST(P.NetL + ISNULL(D.DeliveredNetL, 0) - C.NetL AS decimal(10, 2)) AS UsedNetL
FROM R AS C
JOIN R AS P ON P.Site = C.Site AND P.TankName = C.TankName AND P.rn = C.rn - 1
OUTER APPLY (
    SELECT SUM(X.DeliveredNetL) AS DeliveredNetL, COUNT(*) AS Deliveries
    FROM dbo.FuelTankDelivery AS X
    WHERE X.Site = C.Site AND X.TankName = C.TankName
      AND ISNULL(X.EndTime, X.StartTime) > P.ReadingTime AND ISNULL(X.EndTime, X.StartTime) <= C.ReadingTime
) AS D;
GO

IF OBJECT_ID('dbo.vFuelTankDelivery', 'V') IS NOT NULL DROP VIEW dbo.vFuelTankDelivery;
GO
CREATE VIEW dbo.vFuelTankDelivery
AS
SELECT D.Site, D.TankName, D.Product, D.StartTime, D.EndTime, CAST(D.StartTime AS date) AS DeliveryDate,
       DATEDIFF(minute, D.StartTime, D.EndTime) AS Minutes,
       D.DeliveredGrossL, D.DeliveredNetL, D.CapacityL,
       D.StartGrossL, D.EndGrossL,
       CAST(CASE WHEN D.CapacityL > 0 THEN D.StartGrossL * 100.0 / D.CapacityL END AS decimal(5, 1)) AS StartPctFull,
       CAST(CASE WHEN D.CapacityL > 0 THEN D.EndGrossL * 100.0 / D.CapacityL END AS decimal(5, 1)) AS EndPctFull,
       D.StartTempC, D.EndTempC, D.EndWaterL, D.EndUllageL, D.FuelTankDeliveryID
FROM dbo.FuelTankDelivery AS D;
GO

-- ---------------------------------------------------------------------------
-- Grants
-- ---------------------------------------------------------------------------
GRANT SELECT, INSERT ON dbo.FuelTankDelivery TO [import_svc];
GRANT SELECT, INSERT ON dbo.FuelTankInventory TO [import_svc];
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR
    SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.vFuelTankInventory TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelTankUsage TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelTankDelivery TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO
