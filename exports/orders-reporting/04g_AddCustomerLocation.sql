/*
    Adds customer location columns to EXISTING dbo.OrdersReporting and
    dbo.OrderStops. Run on CnySQL1 in DBA, then re-run 05 and the Orders job.
    Idempotent (ALTER only, keeps data and indexes). Skip for tables created
    fresh from the current 04 / 04f.

    From TMW company (filled by usp_RefreshOrdersReporting, script 05; no new
    grant needed, report_ro already reads company):
      Lat / Long        cmp_latseconds / cmp_longseconds converted to degrees
                        (longitude negative = west). Blank when TMW has none.
      Times Verified    cmp_latlongverifications: arrivals that confirmed the
                        location. TMW stops counting at 20 (= fully trusted).
                        Blank when the location is locked.
      LatLong Locked    1 = cmp_latlongverifications is -1: someone locked the
                        lat / long by hand, arrivals no longer change it.
    OrdersReporting: shipper and consignee (the TMW company on the order,
    before the ShipperMap / ConsigneeMap renames). OrderStops: the stop company.
*/

USE [DBA];
GO

IF COL_LENGTH('dbo.OrdersReporting', 'Shipper Lat')              IS NULL ALTER TABLE dbo.OrdersReporting ADD [Shipper Lat]              decimal(9, 6)  NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Shipper Long')             IS NULL ALTER TABLE dbo.OrdersReporting ADD [Shipper Long]             decimal(10, 6) NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Shipper Times Verified')   IS NULL ALTER TABLE dbo.OrdersReporting ADD [Shipper Times Verified]   int            NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Shipper LatLong Locked')   IS NULL ALTER TABLE dbo.OrdersReporting ADD [Shipper LatLong Locked]   bit            NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Consignee Lat')            IS NULL ALTER TABLE dbo.OrdersReporting ADD [Consignee Lat]            decimal(9, 6)  NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Consignee Long')           IS NULL ALTER TABLE dbo.OrdersReporting ADD [Consignee Long]           decimal(10, 6) NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Consignee Times Verified') IS NULL ALTER TABLE dbo.OrdersReporting ADD [Consignee Times Verified] int            NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Consignee LatLong Locked') IS NULL ALTER TABLE dbo.OrdersReporting ADD [Consignee LatLong Locked] bit            NULL;

IF COL_LENGTH('dbo.OrderStops', 'Lat')            IS NULL ALTER TABLE dbo.OrderStops ADD [Lat]            decimal(9, 6)  NULL;
IF COL_LENGTH('dbo.OrderStops', 'Long')           IS NULL ALTER TABLE dbo.OrderStops ADD [Long]           decimal(10, 6) NULL;
IF COL_LENGTH('dbo.OrderStops', 'Times Verified') IS NULL ALTER TABLE dbo.OrderStops ADD [Times Verified] int            NULL;
IF COL_LENGTH('dbo.OrderStops', 'LatLong Locked') IS NULL ALTER TABLE dbo.OrderStops ADD [LatLong Locked] bit            NULL;
GO

SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = 'dbo'
  AND TABLE_NAME IN ('OrdersReporting', 'OrderStops')
  AND (COLUMN_NAME LIKE '%Lat' OR COLUMN_NAME LIKE '%Long' OR COLUMN_NAME LIKE '%Times Verified' OR COLUMN_NAME LIKE '%LatLong Locked')
ORDER BY TABLE_NAME, COLUMN_NAME;
GO
