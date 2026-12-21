/*
    Read-only grant for report_ro, needed for the pickup / delivery times
    (OrdersReporting stop columns and dbo.OrderStops). Run on SRVSQL.
    Column names confirmed 2026-10-14.
*/

USE [Transit_Live];
GO

GRANT SELECT ON dbo.stops TO [report_ro];
GO
