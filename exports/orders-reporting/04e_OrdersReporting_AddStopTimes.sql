/*
    Adds pickup / delivery times to an EXISTING dbo.OrdersReporting.
    Run on CnySQL1 in DBA. Idempotent (ALTER only, keeps data and indexes).
    Skip if you create the table fresh from the current 04_OrdersReporting_Create.sql.

    From TMW stops (filled by usp_RefreshOrdersReporting, script 05):
      Pickup ...    the order's FIRST pickup stop (PUP, lowest stop sequence)
      Delivery ...  the order's FINAL delivery stop (DRP, highest stop sequence);
                    for a redelivery this is the redelivery, not the first attempt
      ... Appt Earliest / Latest   appointment window (TMW stp_schdtearliest /
                    stp_schdtlatest); blank when TMW has no appointment (it stores
                    1950-01-01 / 2049-12-31 for that). Earliest = Latest means a
                    fixed appointment time.
      ... Arrival / Departure      TMW arrival / departure (actual once the stop
                    is done; planned before that)
      ... Minutes Late             arrival minus latest appointment time, done
                    stops only; negative = early or inside the window
      Stop Count    pickups + deliveries on the order
    Every stop is in dbo.OrderStops (script 04f).
*/

USE [DBA];
GO

IF COL_LENGTH('dbo.OrdersReporting', 'Pickup Appt Earliest')   IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup Appt Earliest]   datetime NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup Appt Latest')     IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup Appt Latest]     datetime NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup Arrival')         IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup Arrival]         datetime NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup Departure')       IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup Departure]       datetime NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Pickup Minutes Late')    IS NULL ALTER TABLE dbo.OrdersReporting ADD [Pickup Minutes Late]    int      NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery Appt Earliest') IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery Appt Earliest] datetime NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery Appt Latest')   IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery Appt Latest]   datetime NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery Arrival')       IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery Arrival]       datetime NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery Departure')     IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery Departure]     datetime NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Delivery Minutes Late')  IS NULL ALTER TABLE dbo.OrdersReporting ADD [Delivery Minutes Late]  int      NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Stop Count')             IS NULL ALTER TABLE dbo.OrdersReporting ADD [Stop Count]             int      NULL;
GO

SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'OrdersReporting'
  AND (COLUMN_NAME LIKE 'Pickup A%' OR COLUMN_NAME LIKE 'Pickup D%' OR COLUMN_NAME LIKE 'Pickup M%'
       OR COLUMN_NAME LIKE 'Delivery A%' OR COLUMN_NAME LIKE 'Delivery Dep%' OR COLUMN_NAME LIKE 'Delivery M%'
       OR COLUMN_NAME = 'Stop Count');
GO
