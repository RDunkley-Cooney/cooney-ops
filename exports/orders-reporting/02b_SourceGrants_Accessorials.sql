/*
    Read-only grants for report_ro, needed for dbo.OrderAccessorials
    (charge lines). Run on SRVSQL. Column names confirmed 2026-10-10.
*/

USE [Transit_Live];
GO

GRANT SELECT ON dbo.invoicedetail TO [report_ro];
GRANT SELECT ON dbo.invoiceheader TO [report_ro];
GRANT SELECT ON dbo.chargetype    TO [report_ro];
GO
