-- @Restore = 0: move the journal row out of the pay tables into the ...Deleted tables.  @Restore = 1: move it back (refused if the pay tables already hold that employee and period).
CREATE PROCEDURE dbo.usp_ArchivePayrollJournal
    @JournalID int,
    @Restore   bit = 0,
    @Reason    nvarchar(200),
    @RemovedBy nvarchar(100)
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @Reason IS NULL OR LEN(LTRIM(RTRIM(@Reason))) < 5 BEGIN RAISERROR('A reason of at least 5 characters is required.', 16, 1); RETURN; END

    DECLARE @sql nvarchar(max), @n int, @emp nvarchar(50), @nm nvarchar(100), @pe date;
    DECLARE @fromJ sysname = CASE WHEN @Restore = 1 THEN 'PayrollJournalDeleted' ELSE 'PayrollJournal' END;
    SET @sql = N'SELECT @n = COUNT(*), @emp = MAX(EmpCode), @nm = MAX(EmployeeName), @pe = MAX(PeriodEnd) FROM dbo.' + QUOTENAME(@fromJ) + N' WHERE JournalID = @id';
    EXEC sp_executesql @sql, N'@id int, @n int OUTPUT, @emp nvarchar(50) OUTPUT, @nm nvarchar(100) OUTPUT, @pe date OUTPUT', @id = @JournalID, @n = @n OUTPUT, @emp = @emp OUTPUT, @nm = @nm OUTPUT, @pe = @pe OUTPUT;
    IF @n = 0 BEGIN RAISERROR('That Paymate journal row was not found.', 16, 1); RETURN; END
    IF @Restore = 1 AND EXISTS (SELECT 1 FROM dbo.PayrollJournal WHERE JournalID = @JournalID OR (EmpCode = @emp AND PeriodEnd = @pe))
    BEGIN RAISERROR('The pay tables already hold a Paymate row for that employee and period (it was probably re-imported). Delete that one first, or leave this one deleted.', 16, 1); RETURN; END

    DECLARE @t TABLE (ord int, live sysname, arch sysname, cols nvarchar(max));
    INSERT @t (ord, live, arch) VALUES (1, 'PayrollJournal', 'PayrollJournalDeleted'), (2, 'PayrollJournalLine', 'PayrollJournalLineDeleted');
    UPDATE t SET cols = STUFF((SELECT ',' + QUOTENAME(c.name) FROM sys.columns c WHERE c.object_id = OBJECT_ID('dbo.' + t.live) AND c.is_computed = 0 ORDER BY c.column_id FOR XML PATH('')), 1, 1, '') FROM @t t;

    DECLARE @ord int = 1, @live sysname, @arch sysname, @cols nvarchar(max), @fromTbl sysname, @toTbl sysname, @hasId bit;
    BEGIN TRANSACTION;
    WHILE @ord <= 2   -- copy the journal row first, then its lines
    BEGIN
        SELECT @live = live, @arch = arch, @cols = cols FROM @t WHERE ord = @ord;
        SET @fromTbl = CASE WHEN @Restore = 1 THEN @arch ELSE @live END;
        SET @toTbl   = CASE WHEN @Restore = 1 THEN @live ELSE @arch END;
        SET @hasId = CASE WHEN OBJECTPROPERTY(OBJECT_ID('dbo.' + @toTbl), 'TableHasIdentity') = 1 THEN 1 ELSE 0 END;
        SET @sql = CASE WHEN @hasId = 1 THEN N'SET IDENTITY_INSERT dbo.' + QUOTENAME(@toTbl) + N' ON; ' ELSE N'' END
                 + N'INSERT dbo.' + QUOTENAME(@toTbl) + N' (' + @cols + N') SELECT ' + @cols + N' FROM dbo.' + QUOTENAME(@fromTbl) + N' WHERE JournalID = @id; '
                 + CASE WHEN @hasId = 1 THEN N'SET IDENTITY_INSERT dbo.' + QUOTENAME(@toTbl) + N' OFF;' ELSE N'' END;
        EXEC sp_executesql @sql, N'@id int', @id = @JournalID;
        SET @ord += 1;
    END
    IF @Restore = 0
    BEGIN
        UPDATE dbo.PayrollJournalDeleted SET DeletedBy = @RemovedBy, DeleteReason = @Reason WHERE JournalID = @JournalID;
        IF OBJECT_ID('dbo.DriverPayCorrect', 'U') IS NOT NULL DELETE FROM dbo.DriverPayCorrect WHERE JournalID = @JournalID AND ISNULL(SettlementID, 0) = 0;   -- a "marked correct" note on the deleted row
    END

    DECLARE @msg nvarchar(1000), @tot decimal(12,2), @file nvarchar(260), @nl int;
    IF @Restore = 1 SELECT @tot = TotalPayments, @file = SourceFile FROM dbo.PayrollJournal WHERE JournalID = @JournalID;
    ELSE SELECT @tot = TotalPayments, @file = SourceFile FROM dbo.PayrollJournalDeleted WHERE JournalID = @JournalID;
    SELECT @nl = COUNT(*) FROM dbo.PayrollJournalLineDeleted WHERE JournalID = @JournalID AND @Restore = 0;

    DELETE FROM dbo.PayrollJournalLine WHERE JournalID = @JournalID AND @Restore = 0;   -- children first, then the journal row
    DELETE FROM dbo.PayrollJournal WHERE JournalID = @JournalID AND @Restore = 0;
    DELETE FROM dbo.PayrollJournalLineDeleted WHERE JournalID = @JournalID AND @Restore = 1;
    DELETE FROM dbo.PayrollJournalDeleted WHERE JournalID = @JournalID AND @Restore = 1;
    COMMIT TRANSACTION;

    SET @msg = N'Paymate journal row ' + CAST(@JournalID AS nvarchar(12)) + CASE WHEN @Restore = 1 THEN N' restored from deleted: ' ELSE N' deleted (moved to the Deleted tables, can be restored): ' END
             + ISNULL(@nm, N'') + N' (' + ISNULL(@emp, N'') + N'), pay period ending ' + CONVERT(nvarchar(10), @pe, 23) + N', total payments ' + CAST(ISNULL(@tot, 0) AS nvarchar(20))
             + CASE WHEN @Restore = 0 THEN N' (' + CAST(@nl AS nvarchar(10)) + N' lines)' ELSE N'' END
             + N', file ' + ISNULL(@file, N'') + N'. By ' + ISNULL(@RemovedBy, N'') + N'. Reason: ' + @Reason;
    EXEC dbo.InsertTaskExecutionLog 27, @@SERVERNAME, NULL, 'WARNING', @msg;
    SELECT @JournalID AS JournalID, CASE WHEN @Restore = 1 THEN 'restored' ELSE 'deleted' END AS Result;
END
GO
