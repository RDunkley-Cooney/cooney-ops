/*
    Adds [Bill To ID] / [Bill To] to an EXISTING dbo.OrderAccessorials.
    Run on CnySQL1 in DBA. Idempotent -- safe to re-run. ALTER only, so any
    indexes the Intranet added (sql/73) are kept. Skip if you create the table
    fresh from the current 04c_OrderAccessorials_Create.sql.

    Filled by usp_RefreshOrdersReporting (05) from each line's own invoice
    (invoiceheader.ivh_billto + company name), with the same BillToMap renames
    as OrdersReporting. Lines not invoiced yet take the order row's bill-to.
    So unlinked S invoices now carry a customer too.

    NULL until the next refresh: run this, then 05, then start the Orders job.
*/

USE [DBA];
GO

IF COL_LENGTH('dbo.OrderAccessorials', 'Bill To ID') IS NULL
    ALTER TABLE dbo.OrderAccessorials ADD [Bill To ID] varchar(20) NULL;
IF COL_LENGTH('dbo.OrderAccessorials', 'Bill To') IS NULL
    ALTER TABLE dbo.OrderAccessorials ADD [Bill To] varchar(100) NULL;
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes
               WHERE object_id = OBJECT_ID('dbo.OrderAccessorials')
                 AND name = 'IX_OrderAccessorials_BillTo')
    CREATE INDEX IX_OrderAccessorials_BillTo ON dbo.OrderAccessorials ([Bill To ID]);
GO
