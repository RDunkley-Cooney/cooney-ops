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
