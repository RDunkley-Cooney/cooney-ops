/*
    04_DriverPay_Fixes_20261108.sql   (2026-11-08)   Run on CnySQL1 in DBA as an admin, after 02. Safe to re-run.

    After the first real run (pay period ending 2026-01-03):
      1. Training on the DRI workbook is "Hr-Train" in Paymate (was mapped to "Training").
      2. dbo.usp_DeleteDriverPayPeriod: removes a pay period's WORKBOOK rows (settlements, days,
         pay lines) so the workbooks can be dropped again and re-read with the newer import
         (sick / personal days without "n x", the Hr-Train code). The journal and the employee
         cross-reference are kept. Logged to Task 27.

    Then: re-run 02 (the item check now ignores $0 lines such as "Vac Paid $0.00"), run
          EXEC dbo.usp_DeleteDriverPayPeriod '2026-01-03', NULL, 1;
          and drop the two Jan 3 workbooks (from Processed\) back in C:\Imports\DriverPay.
*/
USE [DBA];
GO

UPDATE dbo.DriverPayCodeMap SET PayCode = 'Hr-Train', Notes = 'Paymate code confirmed on the Jan 3, 2026 journal'
WHERE SheetColumn = 'Training' AND PayCode <> 'Hr-Train';
SELECT Workbook, SheetColumn, PayCode, Notes FROM dbo.DriverPayCodeMap ORDER BY Workbook, SheetColumn;
GO

IF OBJECT_ID('dbo.usp_DeleteDriverPayPeriod', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_DeleteDriverPayPeriod;
GO
CREATE PROCEDURE dbo.usp_DeleteDriverPayPeriod
    @PayPeriodEnd date,
    @Workbook     varchar(10) = NULL,      -- DRI / WEST / NULL = both
    @Commit       bit = 0                  -- 0 = preview only
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @S TABLE (SettlementID int PRIMARY KEY);
    INSERT INTO @S SELECT SettlementID FROM dbo.DriverPaySettlement
    WHERE PayPeriodEnd = @PayPeriodEnd AND (@Workbook IS NULL OR Workbook = @Workbook);

    SELECT @PayPeriodEnd AS PayPeriodEnd, ISNULL(@Workbook, 'DRI + WEST') AS Workbook,
           (SELECT COUNT(*) FROM @S) AS Settlements,
           (SELECT COUNT(*) FROM dbo.DriverPayDay  D JOIN @S S ON S.SettlementID = D.SettlementID) AS DayRows,
           (SELECT COUNT(*) FROM dbo.DriverPayItem I JOIN @S S ON S.SettlementID = I.SettlementID) AS PayLines,
           CASE WHEN @Commit = 1 THEN 'Deleted' ELSE 'Preview only: run with @Commit = 1 to delete' END AS Result;
    IF @Commit = 0 RETURN;

    BEGIN TRANSACTION;
        DELETE D FROM dbo.DriverPayDay  D JOIN @S S ON S.SettlementID = D.SettlementID;
        DELETE I FROM dbo.DriverPayItem I JOIN @S S ON S.SettlementID = I.SettlementID;
        DELETE X FROM dbo.DriverPaySettlement X JOIN @S S ON S.SettlementID = X.SettlementID;
    COMMIT TRANSACTION;

    DECLARE @Msg varchar(4000) = 'Driver pay workbook rows removed for ' + CONVERT(varchar(10), @PayPeriodEnd, 120)
        + ' (' + ISNULL(@Workbook, 'DRI + WEST') + ', ' + CAST((SELECT COUNT(*) FROM @S) AS varchar(10)) + ' settlements) by ' + SUSER_SNAME() + '.';
    BEGIN TRY
        DECLARE @Server varchar(100) = CAST(SERVERPROPERTY('MachineName') AS varchar(100));
        EXEC dbo.InsertTaskExecutionLog 27, @Server, NULL, 'INFO', @Msg;
    END TRY
    BEGIN CATCH
    END CATCH
END
GO

-- Preview, then delete:
-- EXEC dbo.usp_DeleteDriverPayPeriod '2026-01-03';
-- EXEC dbo.usp_DeleteDriverPayPeriod '2026-01-03', NULL, 1;
