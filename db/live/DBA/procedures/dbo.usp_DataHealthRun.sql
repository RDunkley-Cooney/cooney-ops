CREATE PROCEDURE dbo.usp_DataHealthRun
    @CheckID varchar(40) = NULL         -- one check only (testing); NULL = all enabled
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @now datetime = GETDATE(), @id varchar(40), @sql nvarchar(max), @sev tinyint, @max int, @n int, @err nvarchar(400);

    CREATE TABLE #X (ItemType varchar(20) COLLATE DATABASE_DEFAULT NULL, ItemID varchar(60) COLLATE DATABASE_DEFAULT NULL,
                     ItemDate date NULL, Message nvarchar(300) COLLATE DATABASE_DEFAULT NULL);

    DECLARE c CURSOR LOCAL FAST_FORWARD FOR
        SELECT CheckID, CheckSql, Severity, MaxItems FROM dbo.DataHealthCheck
        WHERE Enabled = 1 AND (@CheckID IS NULL OR CheckID = @CheckID) ORDER BY SortOrder;
    OPEN c; FETCH NEXT FROM c INTO @id, @sql, @sev, @max;
    WHILE @@FETCH_STATUS = 0
    BEGIN
        TRUNCATE TABLE #X;
        BEGIN TRY
            INSERT INTO #X (ItemType, ItemID, ItemDate, Message) EXEC (@sql);
            DELETE FROM #X WHERE ItemID IS NULL OR Message IS NULL;
            -- one row per key
            ;WITH D AS (SELECT *, ROW_NUMBER() OVER (PARTITION BY ItemType, ItemID, Message ORDER BY ItemDate DESC) AS rn FROM #X)
            DELETE FROM D WHERE rn > 1;
            SELECT @n = COUNT(*) FROM #X;

            IF @n > @max
                -- broken: its rows are not refreshed and are hidden from vDataHealthWorkList; the status line reports it
                INSERT INTO dbo.DataHealthRun (RunAt, CheckID, Status, Found, Message)
                VALUES (@now, @id, 'Broken', @n, N'Found ' + CAST(@n AS nvarchar(10)) + N', more than MaxItems ' + CAST(@max AS nvarchar(10))
                                                + N': fix the check or the data, or raise MaxItems.');
            ELSE
            BEGIN
                BEGIN TRANSACTION;
                -- still there: keep open, refresh
                UPDATE E SET LastSeen = @now, Severity = @sev, ItemDate = X.ItemDate,
                             TimesReopened = E.TimesReopened + CASE WHEN E.IsOpen = 0 THEN 1 ELSE 0 END,
                             IsOpen = 1, ClosedAt = NULL
                FROM dbo.DataHealthException E
                JOIN #X X ON X.ItemType = E.ItemType AND X.ItemID = E.ItemID AND X.Message = E.Message
                WHERE E.CheckID = @id;
                -- new
                INSERT INTO dbo.DataHealthException (CheckID, Severity, ItemType, ItemID, ItemDate, Message, FirstSeen, LastSeen, IsOpen)
                SELECT @id, @sev, X.ItemType, X.ItemID, X.ItemDate, X.Message, @now, @now, 1
                FROM #X X
                WHERE NOT EXISTS (SELECT 1 FROM dbo.DataHealthException E
                                  WHERE E.CheckID = @id AND E.ItemType = X.ItemType AND E.ItemID = X.ItemID AND E.Message = X.Message);
                -- gone: close
                UPDATE E SET IsOpen = 0, ClosedAt = @now
                FROM dbo.DataHealthException E
                WHERE E.CheckID = @id AND E.IsOpen = 1
                  AND NOT EXISTS (SELECT 1 FROM #X X WHERE X.ItemType = E.ItemType AND X.ItemID = E.ItemID AND X.Message = E.Message);
                COMMIT TRANSACTION;

                INSERT INTO dbo.DataHealthRun (RunAt, CheckID, Status, Found, Message)
                VALUES (@now, @id, CASE WHEN @n = 0 THEN 'OK' ELSE 'Fired' END, @n, NULL);
            END
        END TRY
        BEGIN CATCH
            IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
            SET @err = LEFT(ERROR_MESSAGE(), 400);
            INSERT INTO dbo.DataHealthRun (RunAt, CheckID, Status, Found, Message) VALUES (@now, @id, 'Error', NULL, @err);
        END CATCH
        FETCH NEXT FROM c INTO @id, @sql, @sev, @max;
    END
    CLOSE c; DEALLOCATE c;

    -- closed problems older than 180 days and run history older than 90 days
    DELETE FROM dbo.DataHealthException WHERE IsOpen = 0 AND ClosedAt < DATEADD(day, -180, @now);
    DELETE FROM dbo.DataHealthRun WHERE RunAt < DATEADD(day, -90, @now);

    SELECT CheckID, Status, Found, Message FROM dbo.DataHealthRun WHERE RunAt = @now ORDER BY CheckID;
END
GO
