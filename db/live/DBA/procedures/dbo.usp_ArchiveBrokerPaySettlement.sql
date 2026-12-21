-- @Restore = 0: move the sheet out of the pay tables into the ...Deleted tables.  @Restore = 1: move it back (refused if the pay tables already hold that unit and pay period).
-- Runs as the owner (dbo) because it builds the column lists from the live tables, so a new column added to the pay tables later is carried along without changing this procedure.
CREATE PROCEDURE dbo.usp_ArchiveBrokerPaySettlement
    @SettlementID int,
    @Restore      bit = 0,
    @Reason       nvarchar(200),
    @RemovedBy    nvarchar(100)
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @Reason IS NULL OR LEN(LTRIM(RTRIM(@Reason))) < 5 BEGIN RAISERROR('A reason of at least 5 characters is required.', 16, 1); RETURN; END

    DECLARE @sql nvarchar(max), @n int, @unit varchar(20), @pe date;
    DECLARE @fromS sysname = CASE WHEN @Restore = 1 THEN 'BrokerPaySettlementDeleted' ELSE 'BrokerPaySettlement' END;
    DECLARE @toS   sysname = CASE WHEN @Restore = 1 THEN 'BrokerPaySettlement' ELSE 'BrokerPaySettlementDeleted' END;

    SET @sql = N'SELECT @n = COUNT(*), @unit = MAX(LTRIM(RTRIM(Unit))), @pe = MAX(PayPeriodEnd) FROM dbo.' + QUOTENAME(@fromS) + N' WHERE SettlementID = @id';
    EXEC sp_executesql @sql, N'@id int, @n int OUTPUT, @unit varchar(20) OUTPUT, @pe date OUTPUT', @id = @SettlementID, @n = @n OUTPUT, @unit = @unit OUTPUT, @pe = @pe OUTPUT;
    IF @n = 0 BEGIN RAISERROR('That pay sheet was not found.', 16, 1); RETURN; END
    IF @Restore = 1 AND EXISTS (SELECT 1 FROM dbo.BrokerPaySettlement WHERE SettlementID = @SettlementID OR (Unit = @unit AND PayPeriodEnd = @pe))
    BEGIN RAISERROR('The pay tables already hold a pay sheet for that unit and pay period (it was probably re-imported). Delete that one first, or leave this one deleted.', 16, 1); RETURN; END

    DECLARE @t TABLE (ord int, live sysname, arch sysname, cols nvarchar(max));
    INSERT @t (ord, live, arch) VALUES (1, 'BrokerPaySettlement', 'BrokerPaySettlementDeleted'), (2, 'BrokerPayLine', 'BrokerPayLineDeleted'), (3, 'BrokerPayItem', 'BrokerPayItemDeleted'), (4, 'BrokerPayFuel', 'BrokerPayFuelDeleted');
    UPDATE t SET cols = STUFF((SELECT ',' + QUOTENAME(c.name) FROM sys.columns c WHERE c.object_id = OBJECT_ID('dbo.' + t.live) AND c.is_computed = 0 ORDER BY c.column_id FOR XML PATH('')), 1, 1, '') FROM @t t;

    DECLARE @ord int = 1, @live sysname, @arch sysname, @cols nvarchar(max), @fromT sysname, @toT sysname;
    BEGIN TRANSACTION;
    WHILE @ord <= 4   -- copy the settlement first, then its lines, items and fuel
    BEGIN
        SELECT @live = live, @arch = arch, @cols = cols FROM @t WHERE ord = @ord;
        SET @fromT = CASE WHEN @Restore = 1 THEN @arch ELSE @live END;
        SET @toT   = CASE WHEN @Restore = 1 THEN @live ELSE @arch END;
        SET @sql = N'SET IDENTITY_INSERT dbo.' + QUOTENAME(@toT) + N' ON; INSERT dbo.' + QUOTENAME(@toT) + N' (' + @cols + N') SELECT ' + @cols + N' FROM dbo.' + QUOTENAME(@fromT) + N' WHERE SettlementID = @id; SET IDENTITY_INSERT dbo.' + QUOTENAME(@toT) + N' OFF;';
        EXEC sp_executesql @sql, N'@id int', @id = @SettlementID;
        SET @ord += 1;
    END
    IF @Restore = 0
    BEGIN
        UPDATE dbo.BrokerPaySettlementDeleted SET DeletedBy = @RemovedBy, DeleteReason = @Reason WHERE SettlementID = @SettlementID;
        IF OBJECT_ID('dbo.BrokerPayFuelMatch', 'U') IS NOT NULL DELETE m FROM dbo.BrokerPayFuelMatch m JOIN dbo.BrokerPayFuel f ON f.FuelID = m.FuelID WHERE f.SettlementID = @SettlementID;   -- a hand merge of this sheet's fuel
    END

    DECLARE @msg nvarchar(1000), @drv nvarchar(100), @net decimal(12,2), @file nvarchar(260), @nl int, @ni int, @nf int;
    IF @Restore = 1 SELECT @drv = DriverName, @net = NetPay, @file = SourceFile FROM dbo.BrokerPaySettlement WHERE SettlementID = @SettlementID;
    ELSE SELECT @drv = DriverName, @net = NetPay, @file = SourceFile FROM dbo.BrokerPaySettlementDeleted WHERE SettlementID = @SettlementID;
    SELECT @nl = COUNT(*) FROM dbo.BrokerPayLineDeleted WHERE SettlementID = @SettlementID AND @Restore = 0;
    SELECT @ni = COUNT(*) FROM dbo.BrokerPayItemDeleted WHERE SettlementID = @SettlementID AND @Restore = 0;
    SELECT @nf = COUNT(*) FROM dbo.BrokerPayFuelDeleted WHERE SettlementID = @SettlementID AND @Restore = 0;

    DELETE FROM dbo.BrokerPayFuel WHERE SettlementID = @SettlementID AND @Restore = 0;   -- children first, then the settlement
    DELETE FROM dbo.BrokerPayItem WHERE SettlementID = @SettlementID AND @Restore = 0;
    DELETE FROM dbo.BrokerPayLine WHERE SettlementID = @SettlementID AND @Restore = 0;
    DELETE FROM dbo.BrokerPaySettlement WHERE SettlementID = @SettlementID AND @Restore = 0;
    DELETE FROM dbo.BrokerPayFuelDeleted WHERE SettlementID = @SettlementID AND @Restore = 1;
    DELETE FROM dbo.BrokerPayItemDeleted WHERE SettlementID = @SettlementID AND @Restore = 1;
    DELETE FROM dbo.BrokerPayLineDeleted WHERE SettlementID = @SettlementID AND @Restore = 1;
    DELETE FROM dbo.BrokerPaySettlementDeleted WHERE SettlementID = @SettlementID AND @Restore = 1;
    COMMIT TRANSACTION;

    SET @msg = N'Settlement ' + CAST(@SettlementID AS nvarchar(12)) + CASE WHEN @Restore = 1 THEN N' restored from deleted: ' ELSE N' deleted (moved to the Deleted tables, can be restored): ' END
             + N'unit ' + @unit + N', pay period ending ' + CONVERT(nvarchar(10), @pe, 23) + N', ' + ISNULL(@drv, N'') + N', net pay ' + CAST(ISNULL(@net, 0) AS nvarchar(20))
             + CASE WHEN @Restore = 0 THEN N' (' + CAST(@nl AS nvarchar(10)) + N' lines, ' + CAST(@ni AS nvarchar(10)) + N' items, ' + CAST(@nf AS nvarchar(10)) + N' fuel)' ELSE N'' END
             + N', file ' + ISNULL(@file, N'') + N'. By ' + ISNULL(@RemovedBy, N'') + N'. Reason: ' + @Reason;
    EXEC dbo.InsertTaskExecutionLog 23, @@SERVERNAME, NULL, 'WARNING', @msg;
    SELECT @SettlementID AS SettlementID, CASE WHEN @Restore = 1 THEN 'restored' ELSE 'deleted' END AS Result;
END
GO
