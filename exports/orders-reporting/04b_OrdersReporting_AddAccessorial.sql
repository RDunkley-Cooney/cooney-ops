/*
    Adds the tax-out revenue columns to an EXISTING dbo.OrdersReporting.
    Run on CnySQL1 in DBA. Idempotent -- safe to re-run. Skip if you create
    the table fresh from the current 04_OrdersReporting_Create.sql.

      [Total Revenue Tax Out]        all revenue on the order, sales tax excluded
      [Accessorial Revenue Tax Out]  accessorials, sales tax excluded
      [Sales Tax]                    [Total Revenue] - [Total Revenue Tax Out]
                                     (GST/HST, QST, TAX3 lines)

    All three come from Transit_Live.dbo.vTTSTMW_OrderandInvoiceInformation_Custom,
    the same way as [Line Haul Revenue] and [Fuel Surcharge] (tax is billed on
    its own lines, so those two already exclude tax).

    Line-by-line charges are in dbo.OrderAccessorials (script 04c).

    Also drops [Accessorial Revenue] if an earlier draft of this script added
    it (that column included sales tax).

    The new columns are NULL until the next run of usp_RefreshOrdersReporting
    (full reload): run 04c, 05, then the job.
*/

USE [DBA];
GO

IF COL_LENGTH('dbo.OrdersReporting', 'Accessorial Revenue') IS NOT NULL
    ALTER TABLE dbo.OrdersReporting DROP COLUMN [Accessorial Revenue];

IF COL_LENGTH('dbo.OrdersReporting', 'Total Revenue Tax Out') IS NULL
    ALTER TABLE dbo.OrdersReporting ADD [Total Revenue Tax Out] decimal(18, 2) NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Accessorial Revenue Tax Out') IS NULL
    ALTER TABLE dbo.OrdersReporting ADD [Accessorial Revenue Tax Out] decimal(18, 2) NULL;
IF COL_LENGTH('dbo.OrdersReporting', 'Sales Tax') IS NULL
    ALTER TABLE dbo.OrdersReporting ADD [Sales Tax] decimal(18, 2) NULL;
GO

SELECT COLUMN_NAME, DATA_TYPE, NUMERIC_PRECISION, NUMERIC_SCALE
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'OrdersReporting'
  AND COLUMN_NAME IN ('Line Haul Revenue', 'Fuel Surcharge', 'Total Revenue Tax Out',
                      'Accessorial Revenue Tax Out', 'Sales Tax');
GO
