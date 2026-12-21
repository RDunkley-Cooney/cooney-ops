/*
    Why are the stop / appointment columns empty?  Run on CnySQL1.
    Each section is its own batch, so one error does not stop the rest.
    Send back the results of all six.
*/
USE [DBA];
GO

-- 1. Were 04e / 04f run?  Expect 11 new columns and OrderStops = 1.
SELECT COUNT(*) AS NewOrderColumns
FROM sys.columns
WHERE object_id = OBJECT_ID('dbo.OrdersReporting')
  AND name IN ('Pickup Appt Earliest','Pickup Appt Latest','Pickup Arrival','Pickup Departure','Pickup Minutes Late',
               'Delivery Appt Earliest','Delivery Appt Latest','Delivery Arrival','Delivery Departure','Delivery Minutes Late',
               'Stop Count');
SELECT CASE WHEN OBJECT_ID('dbo.OrderStops','U') IS NULL THEN 0 ELSE 1 END AS OrderStopsExists;
GO

-- 2. Is the NEW 05 installed?  Expect HasStops = 1 and a modify date of today.
SELECT name, modify_date,
       CASE WHEN OBJECT_DEFINITION(object_id) LIKE '%#Stops%' THEN 1 ELSE 0 END AS HasStops
FROM sys.procedures WHERE name = 'usp_RefreshOrdersReporting';
GO

-- 3. Last Orders run: expect an "OrderStops: N stop(s)" line, or an error.
SELECT TOP 15 * FROM dbo.TaskExecutionLog WHERE TaskNumber = 17 ORDER BY 1 DESC;
SELECT taskNumber, * FROM dbo.TaskHeader WHERE taskNumber = 17;
GO

-- 4. What got loaded.
EXEC ('SELECT COUNT(*) AS OrderStopRows,
              SUM(CASE WHEN [Appt Latest] IS NOT NULL THEN 1 ELSE 0 END) AS WithAppt,
              SUM(CASE WHEN [Minutes Late] IS NOT NULL THEN 1 ELSE 0 END) AS WithMinutesLate
       FROM dbo.OrderStops;');
EXEC ('SELECT COUNT(*) AS Orders,
              SUM(CASE WHEN [Stop Count] > 0 THEN 1 ELSE 0 END)            AS WithStops,
              SUM(CASE WHEN [Pickup Arrival] IS NOT NULL THEN 1 ELSE 0 END)   AS WithPickupArrival,
              SUM(CASE WHEN [Delivery Appt Latest] IS NOT NULL THEN 1 ELSE 0 END) AS WithDeliveryAppt
       FROM dbo.OrdersReporting;');
GO

-- 5. Can the linked server read stops?  (Fails with a permission error if 02c was not run on SRVSQL.)
SELECT * FROM OPENQUERY(SRVSQL_Reporting,
    'SELECT stp_number, ord_hdrnumber, stp_sequence, stp_type, stp_status,
            stp_schdtearliest, stp_schdtlatest, stp_arrivaldate, stp_departuredate
     FROM [Transit_Live].[dbo].[stops] WHERE ord_hdrnumber = 784824 ORDER BY stp_sequence');
GO

-- 6. Does order 784824 match between the order table and its stops?
EXEC ('SELECT ''Order'' AS Src, [Order Number], DATALENGTH([Order Number]) AS Len, [Stop Count], [Pickup Arrival], [Delivery Arrival]
       FROM dbo.OrdersReporting WHERE LTRIM(RTRIM([Order Number])) = ''784824'';
       SELECT ''Stop'' AS Src, [Order Number], [Stop Seq], [Stop Type], [Arrival], [Appt Latest], [Minutes Late]
       FROM dbo.OrderStops WHERE [Order Number] = ''784824'' ORDER BY [Stop Seq];');
GO
