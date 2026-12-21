/*
    04_SpeedGauge_Upgrade_20261112.sql   Run on CnySQL1 in DBA as an admin, ONLY if 01 was already run before
    2026-11-12 3:40 PM. Then run 01 and 02 again. Safe to re-run.

    The first check showed that SpeedGauge driver IDs go over 2 billion (they need bigint) and what the
    incident reports really hold. Three tables change. They are still empty (the loader hasn't run), so this
    drops them and 01 creates them again with the new columns. A table that already has rows is left alone
    and listed instead.
*/
USE [DBA];
GO

DECLARE @t sysname, @n int, @sql nvarchar(400);
DECLARE c CURSOR LOCAL FAST_FORWARD FOR
    SELECT name FROM (VALUES ('SpeedGaugeDriverScore'), ('SpeedGaugeDriver'), ('SpeedGaugeIncident')) V(name);
OPEN c;
FETCH NEXT FROM c INTO @t;
WHILE @@FETCH_STATUS = 0
BEGIN
    IF OBJECT_ID('dbo.' + @t, 'U') IS NOT NULL
    BEGIN
        SET @sql = N'SELECT @n = COUNT(*) FROM dbo.' + QUOTENAME(@t);
        EXEC sp_executesql @sql, N'@n int OUTPUT', @n = @n OUTPUT;
        IF @n = 0
        BEGIN
            SET @sql = N'DROP TABLE dbo.' + QUOTENAME(@t);
            EXEC (@sql);
            PRINT 'Dropped dbo.' + @t + ' (empty); run 01 to create it again.';
        END
        ELSE
            PRINT 'dbo.' + @t + ' has ' + CAST(@n AS varchar(12)) + ' row(s): NOT dropped. Send this to the Data chat.';
    END
    FETCH NEXT FROM c INTO @t;
END
CLOSE c; DEALLOCATE c;
GO
-- Now run 01_SpeedGauge_Tables.sql, then 02_SpeedGauge_Views_Procs.sql.
