CREATE PROCEDURE dbo.usp_DeleteBrokerPaySettlement
    @SettlementID   int,
    @Commit         bit = 0,
    @Reason         varchar(200) = NULL,
    @RemovedBy      varchar(100) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;

    DECLARE @Unit varchar(10), @PPE date, @Driver varchar(100), @Net decimal(12,2), @File varchar(260);
    SELECT @Unit = Unit, @PPE = PayPeriodEnd, @Driver = DriverName, @Net = NetPay, @File = SourceFile
    FROM dbo.BrokerPaySettlement WHERE SettlementID = @SettlementID;
    IF @Unit IS NULL
    BEGIN
        RAISERROR('No broker pay settlement with that SettlementID.', 16, 1);
        RETURN;
    END

    DECLARE @Lines int, @Items int, @Fuel int;
    SELECT @Lines = COUNT(*) FROM dbo.BrokerPayLine WHERE SettlementID = @SettlementID;
    SELECT @Items = COUNT(*) FROM dbo.BrokerPayItem WHERE SettlementID = @SettlementID;
    SELECT @Fuel  = COUNT(*) FROM dbo.BrokerPayFuel WHERE SettlementID = @SettlementID;

    SELECT @SettlementID AS SettlementID, @Unit AS Unit, @PPE AS [Pay Period End], @Driver AS Driver, @Net AS [Net Pay],
           @Lines AS [Payment Lines], @Items AS [Items], @Fuel AS [Fuel Purchases], @File AS [Source File],
           CASE WHEN @Commit = 1 THEN 'Deleted' ELSE 'Preview only: run with @Commit = 1 to delete' END AS Result;

    IF @Commit = 0 RETURN;

    BEGIN TRANSACTION;
        DELETE FROM dbo.BrokerPayFuel WHERE SettlementID = @SettlementID;
        DELETE FROM dbo.BrokerPayItem WHERE SettlementID = @SettlementID;
        DELETE FROM dbo.BrokerPayLine WHERE SettlementID = @SettlementID;
        DELETE FROM dbo.BrokerPaySettlement WHERE SettlementID = @SettlementID;
    COMMIT TRANSACTION;

    DECLARE @Msg varchar(4000);
    SET @Msg = 'Settlement ' + CAST(@SettlementID AS varchar(12)) + ' removed: unit ' + @Unit
             + ', pay period ending ' + CONVERT(varchar(10), @PPE, 120) + ', ' + ISNULL(@Driver, '?')
             + ', net pay ' + ISNULL(CONVERT(varchar(20), @Net), '?')
             + ' (' + CAST(@Lines AS varchar(10)) + ' lines, ' + CAST(@Items AS varchar(10)) + ' items, ' + CAST(@Fuel AS varchar(10)) + ' fuel)'
             + ', file ' + ISNULL(@File, '?')
             + '. By ' + ISNULL(@RemovedBy, SUSER_SNAME()) + ISNULL('. Reason: ' + @Reason, '') + '.';
    BEGIN TRY
        EXEC dbo.InsertTaskExecutionLog 23, @@SERVERNAME, NULL, 'WARNING', @Msg;
    END TRY
    BEGIN CATCH
        PRINT 'Deleted, but the Task log line failed: ' + ERROR_MESSAGE();
    END CATCH
    PRINT @Msg;
END
GO
