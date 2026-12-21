-- @Restore = 0: move the sheet out of the pay tables into the ...Deleted tables.  @Restore = 1: move it back (refused if the pay tables already hold that driver, workbook and pay period).
-- Runs as the owner (dbo) because it builds the column lists from the live tables, so a column added to the pay tables later is carried along without changing this procedure.
CREATE PROCEDURE dbo.usp_ArchiveDriverPaySettlement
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

    DECLARE @sql nvarchar(max), @n int, @drv nvarchar(100), @wb varchar(20), @pe date;
    DECLARE @fromS sysname = CASE WHEN @Restore = 1 THEN 'DriverPaySettlementDeleted' ELSE 'DriverPaySettlement' END;

    SET @sql = N'SELECT @n = COUNT(*), @drv = MAX(DriverName), @wb = MAX(Workbook), @pe = MAX(PayPeriodEnd) FROM dbo.' + QUOTENAME(@fromS) + N' WHERE SettlementID = @id';
    EXEC sp_executesql @sql, N'@id int, @n int OUTPUT, @drv nvarchar(100) OUTPUT, @wb varchar(20) OUTPUT, @pe date OUTPUT', @id = @SettlementID, @n = @n OUTPUT, @drv = @drv OUTPUT, @wb = @wb OUTPUT, @pe = @pe OUTPUT;
    IF @n = 0 BEGIN RAISERROR('That pay sheet was not found.', 16, 1); RETURN; END
    IF @Restore = 1 AND EXISTS (SELECT 1 FROM dbo.DriverPaySettlement WHERE SettlementID = @SettlementID OR (DriverName = @drv AND Workbook = @wb AND PayPeriodEnd = @pe))
    BEGIN RAISERROR('The pay tables already hold a pay sheet for that driver and pay period (it was probably re-imported). Delete that one first, or leave this one deleted.', 16, 1); RETURN; END

    DECLARE @t TABLE (ord int, live sysname, arch sysname, cols nvarchar(max));
    INSERT @t (ord, live, arch) VALUES (1, 'DriverPaySettlement', 'DriverPaySettlementDeleted'), (2, 'DriverPayDay', 'DriverPayDayDeleted'), (3, 'DriverPayItem', 'DriverPayItemDeleted');
    UPDATE t SET cols = STUFF((SELECT ',' + QUOTENAME(c.name) FROM sys.columns c WHERE c.object_id = OBJECT_ID('dbo.' + t.live) AND c.is_computed = 0 ORDER BY c.column_id FOR XML PATH('')), 1, 1, '') FROM @t t;

    DECLARE @ord int = 1, @live sysname, @arch sysname, @cols nvarchar(max), @fromTbl sysname, @toTbl sysname, @hasId bit;
    BEGIN TRANSACTION;
    WHILE @ord <= 3   -- copy the settlement first, then its days and items
    BEGIN
        SELECT @live = live, @arch = arch, @cols = cols FROM @t WHERE ord = @ord;
        SET @fromTbl = CASE WHEN @Restore = 1 THEN @arch ELSE @live END;
        SET @toTbl   = CASE WHEN @Restore = 1 THEN @live ELSE @arch END;
        SET @hasId = CASE WHEN OBJECTPROPERTY(OBJECT_ID('dbo.' + @toTbl), 'TableHasIdentity') = 1 THEN 1 ELSE 0 END;
        SET @sql = CASE WHEN @hasId = 1 THEN N'SET IDENTITY_INSERT dbo.' + QUOTENAME(@toTbl) + N' ON; ' ELSE N'' END
                 + N'INSERT dbo.' + QUOTENAME(@toTbl) + N' (' + @cols + N') SELECT ' + @cols + N' FROM dbo.' + QUOTENAME(@fromTbl) + N' WHERE SettlementID = @id; '
                 + CASE WHEN @hasId = 1 THEN N'SET IDENTITY_INSERT dbo.' + QUOTENAME(@toTbl) + N' OFF;' ELSE N'' END;
        EXEC sp_executesql @sql, N'@id int', @id = @SettlementID;
        SET @ord += 1;
    END
    IF @Restore = 0
    BEGIN
        UPDATE dbo.DriverPaySettlementDeleted SET DeletedBy = @RemovedBy, DeleteReason = @Reason WHERE SettlementID = @SettlementID;
        IF OBJECT_ID('dbo.DriverPayCorrect', 'U') IS NOT NULL DELETE FROM dbo.DriverPayCorrect WHERE SettlementID = @SettlementID;   -- a "marked correct" note on the deleted sheet
    END

    DECLARE @msg nvarchar(1000), @tot decimal(12,2), @file nvarchar(260), @nd int, @ni int;
    IF @Restore = 1 SELECT @tot = TotalPay, @file = SourceFile FROM dbo.DriverPaySettlement WHERE SettlementID = @SettlementID;
    ELSE SELECT @tot = TotalPay, @file = SourceFile FROM dbo.DriverPaySettlementDeleted WHERE SettlementID = @SettlementID;
    SELECT @nd = COUNT(*) FROM dbo.DriverPayDayDeleted WHERE SettlementID = @SettlementID AND @Restore = 0;
    SELECT @ni = COUNT(*) FROM dbo.DriverPayItemDeleted WHERE SettlementID = @SettlementID AND @Restore = 0;

    DELETE FROM dbo.DriverPayItem WHERE SettlementID = @SettlementID AND @Restore = 0;   -- children first, then the settlement
    DELETE FROM dbo.DriverPayDay WHERE SettlementID = @SettlementID AND @Restore = 0;
    DELETE FROM dbo.DriverPaySettlement WHERE SettlementID = @SettlementID AND @Restore = 0;
    DELETE FROM dbo.DriverPayItemDeleted WHERE SettlementID = @SettlementID AND @Restore = 1;
    DELETE FROM dbo.DriverPayDayDeleted WHERE SettlementID = @SettlementID AND @Restore = 1;
    DELETE FROM dbo.DriverPaySettlementDeleted WHERE SettlementID = @SettlementID AND @Restore = 1;
    COMMIT TRANSACTION;

    SET @msg = N'Driver pay sheet ' + CAST(@SettlementID AS nvarchar(12)) + CASE WHEN @Restore = 1 THEN N' restored from deleted: ' ELSE N' deleted (moved to the Deleted tables, can be restored): ' END
             + ISNULL(@drv, N'') + N', workbook ' + ISNULL(@wb, N'') + N', pay period ending ' + CONVERT(nvarchar(10), @pe, 23) + N', total pay ' + CAST(ISNULL(@tot, 0) AS nvarchar(20))
             + CASE WHEN @Restore = 0 THEN N' (' + CAST(@nd AS nvarchar(10)) + N' days, ' + CAST(@ni AS nvarchar(10)) + N' items)' ELSE N'' END
             + N', file ' + ISNULL(@file, N'') + N'. By ' + ISNULL(@RemovedBy, N'') + N'. Reason: ' + @Reason;
    EXEC dbo.InsertTaskExecutionLog 27, @@SERVERNAME, NULL, 'WARNING', @msg;
    SELECT @SettlementID AS SettlementID, CASE WHEN @Restore = 1 THEN 'restored' ELSE 'deleted' END AS Result;
END
GO
