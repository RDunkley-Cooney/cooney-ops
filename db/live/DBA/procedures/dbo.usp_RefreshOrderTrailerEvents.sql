CREATE PROCEDURE dbo.usp_RefreshOrderTrailerEvents
    @Mode       varchar(10)    = 'Full',
    @QuickDays  int            = 7,
    @Msg        nvarchar(1000) = NULL OUTPUT
AS
BEGIN
    SET NOCOUNT ON;
    SET DEADLOCK_PRIORITY LOW;
    DECLARE @Quick bit = CASE WHEN @Mode = 'Quick' THEN 1 ELSE 0 END;
    DECLARE @Task int = CASE WHEN @Mode = 'Quick' THEN 26 ELSE 17 END;
    DECLARE @Sql nvarchar(max), @QOrd nvarchar(max), @QMin int, @QList nvarchar(max), @QCount int;
    DECLARE @Rows int, @Yard int, @Err nvarchar(4000), @Lock int, @TaskMsg nvarchar(1000);
    DECLARE @Start datetime2 = SYSDATETIME();
    DECLARE @Try int = 0, @Done bit = 0, @Retried nvarchar(100) = N'';

    DECLARE @LockWait int = CASE WHEN @Quick = 1 THEN 0 ELSE 1800000 END;   -- quick never waits; full waits up to 30 min
    EXEC @Lock = sp_getapplock @Resource = N'DBA.OrdersRefresh', @LockMode = 'Exclusive', @LockOwner = 'Session',
                               @LockTimeout = @LockWait;
    IF @Lock < 0
    BEGIN
        SET @Msg = N'Trailer events: skipped, another refresh was running.';
        RETURN;
    END

    IF OBJECT_ID('tempdb..#QOrders') IS NOT NULL DROP TABLE #QOrders;
    CREATE TABLE #QOrders (ord_hdrnumber int NOT NULL PRIMARY KEY);
    IF OBJECT_ID('tempdb..#Del') IS NOT NULL DROP TABLE #Del;
    CREATE TABLE #Del ([Row ID] int NOT NULL PRIMARY KEY);

    WHILE @Done = 0
    BEGIN
        SET @Try = @Try + 1;
        BEGIN TRY
            SET @QOrd = N''; SET @QMin = NULL; SET @QList = NULL; SET @QCount = 0;
            TRUNCATE TABLE #QOrders;
            TRUNCATE TABLE #Del;

            -- Quick: the live orders, from OrdersReporting (just refreshed by the quick run)
            IF @Quick = 1
            BEGIN
                INSERT INTO #QOrders (ord_hdrnumber)
                SELECT DISTINCT CAST(LTRIM(RTRIM([Order Number])) AS int)
                FROM dbo.OrdersReporting
                WHERE LTRIM(RTRIM([Order Number])) NOT LIKE '%[^0-9]%' AND LTRIM(RTRIM([Order Number])) <> ''
                  AND ([Order Stage] IN ('In Yard', 'Open', 'Completed')
                       OR [Delivery Date Only] >= DATEADD(day, -@QuickDays, CAST(GETDATE() AS date)));
                SELECT @QCount = COUNT(*) FROM #QOrders;
                IF @QCount > 50
                    SELECT @QMin = ord_hdrnumber
                    FROM (SELECT ord_hdrnumber, ROW_NUMBER() OVER (ORDER BY ord_hdrnumber) AS rn FROM #QOrders) AS X
                    WHERE rn = 51;
                SET @QList = STUFF((SELECT N', ' + CAST(ord_hdrnumber AS nvarchar(12)) FROM #QOrders
                                    WHERE @QMin IS NULL OR ord_hdrnumber < @QMin ORDER BY ord_hdrnumber
                                    FOR XML PATH('')), 1, 2, N'');
                IF @QCount = 0 SET @QOrd = N' AND 1 = 0';     -- no live orders: only the no-order trips below
                ELSE SET @QOrd = N' AND (' + CASE WHEN @QMin IS NOT NULL THEN N'[Order Header Number] >= ' + CAST(@QMin AS nvarchar(12)) + N' OR ' ELSE N'' END
                          + N'[Order Header Number] IN (' + ISNULL(@QList, N'0') + N'))';
            END

            IF OBJECT_ID('tempdb..#Evt') IS NOT NULL DROP TABLE #Evt;
            SELECT TOP 0 [Stop Number], [Order Number], [Move Number], [Leg Number], [Event], [Event Name], [Action], [Loaded],
                   [Stop Status], [Company ID], [Company], [Province], [Cooney Yard], [Arrival], [Departure],
                   [Arrival Confirmed], [Departure Confirmed], [Trailer], [Tractor], [Driver ID], [Driver Name], [Lat], [Long]
            INTO #Evt FROM dbo.OrderTrailerEvents;

            SET @Sql = N'INSERT INTO #Evt ([Stop Number], [Order Number], [Move Number], [Leg Number], [Event], [Event Name], [Action], [Loaded],
    [Stop Status], [Company ID], [Company], [Province], [Cooney Yard], [Arrival], [Departure],
    [Arrival Confirmed], [Departure Confirmed], [Trailer], [Tractor], [Driver ID], [Driver Name], [Lat], [Long])
SELECT DISTINCT
    Q.stp_number,
    CAST(Q.ord_hdrnumber AS varchar(20)),
    Q.mov_number,
    Q.lgh_number,
    CAST(RTRIM(Q.stp_event) AS varchar(6)),
    CASE RTRIM(Q.stp_event) WHEN ''HLT'' THEN ''Hook Loaded Trailer'' WHEN ''DLT'' THEN ''Drop Loaded Trailer''
                            WHEN ''HMT'' THEN ''Hook Empty Trailer''  WHEN ''DMT'' THEN ''Drop Empty Trailer'' END,
    CASE WHEN RTRIM(Q.stp_event) IN (''HLT'', ''HMT'') THEN ''Hook'' ELSE ''Drop'' END,
    CASE WHEN RTRIM(Q.stp_event) IN (''HLT'', ''DLT'') THEN 1 ELSE 0 END,
    CAST(RTRIM(Q.stp_status) AS varchar(6)),
    CAST(NULLIF(RTRIM(Q.cmp_id), ''UNKNOWN'') AS varchar(20)),
    CAST(RTRIM(Q.cmp_name) AS varchar(100)),
    CAST(RTRIM(Q.stp_state) AS varchar(6)),
    CASE WHEN Q.cmp_id LIKE ''COO%'' THEN 1 ELSE 0 END,
    Q.stp_arrivaldate,
    Q.stp_departuredate,
    CASE WHEN Q.stp_arr_confirmed = ''Y'' THEN 1 ELSE 0 END,
    CASE WHEN Q.stp_dep_confirmed = ''Y'' THEN 1 ELSE 0 END,
    CAST(NULLIF(NULLIF(RTRIM(Q.trl_id), ''UNKNOWN''), '''') AS varchar(20)),
    CAST(NULLIF(NULLIF(RTRIM(Q.lgh_tractor), ''UNKNOWN''), '''') AS varchar(20)),
    CAST(NULLIF(NULLIF(RTRIM(Q.lgh_driver1), ''UNKNOWN''), '''') AS varchar(20)),
    CAST(NULLIF(LTRIM(RTRIM(ISNULL(RTRIM(Q.mpp_firstname), '''') + '' '' + ISNULL(RTRIM(Q.mpp_lastname), ''''))), '''') AS varchar(100)),
    CAST(NULLIF(Q.cmp_latseconds, 0) / 3600.0 AS decimal(9, 6)),
    CAST(-NULLIF(Q.cmp_longseconds, 0) / 3600.0 AS decimal(10, 6))
FROM OPENQUERY(SRVSQL_Reporting,
''
SELECT E.stp_number, M.ord_hdrnumber, E.mov_number, E.lgh_number, E.stp_event, E.stp_status,
       E.cmp_id, E.cmp_name, E.stp_state, E.stp_arrivaldate, E.stp_departuredate,
       E.stp_arr_confirmed, E.stp_dep_confirmed, E.trl_id,
       L.lgh_tractor, L.lgh_driver1, D.mpp_firstname, D.mpp_lastname,
       C.cmp_latseconds, C.cmp_longseconds
FROM [Transit_Live].[dbo].[stops] AS E WITH (NOLOCK)
JOIN (SELECT DISTINCT S2.mov_number, S2.ord_hdrnumber
      /*LIVE_ORDERS*/) AS M
    ON M.mov_number = E.mov_number
LEFT JOIN [Transit_Live].[dbo].[legheader] AS L WITH (NOLOCK) ON L.lgh_number = E.lgh_number
LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS D WITH (NOLOCK) ON D.mpp_id = L.lgh_driver1
LEFT JOIN [Transit_Live].[dbo].[company] AS C WITH (NOLOCK) ON C.cmp_id = E.cmp_id
WHERE E.stp_event IN (''''HLT'''', ''''DLT'''', ''''HMT'''', ''''DMT'''')
'') AS Q;';
            -- quick reads orderheader directly: finding the live orders through the TMW order view took 94 s, this 0.1 s, same rows (2026-12-27)
            SET @Sql = REPLACE(@Sql, N'/*LIVE_ORDERS*/', CASE WHEN @Quick = 1 THEN
N'FROM [Transit_Live].[dbo].[orderheader] AS O WITH (NOLOCK)
      JOIN [Transit_Live].[dbo].[stops] AS S2 WITH (NOLOCK) ON S2.ord_hdrnumber = O.ord_hdrnumber
      WHERE O.ord_revtype1 = ''''CBS'''' AND O.ord_status <> ''''MST'''' AND O.ord_hdrnumber > 0' + REPLACE(@QOrd, N'[Order Header Number]', N'O.ord_hdrnumber')
            ELSE
N'FROM [Transit_Live].[dbo].[stops] AS S2 WITH (NOLOCK)
      WHERE S2.ord_hdrnumber IN (
            SELECT [Order Header Number]
            FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom] WITH (NOLOCK)
            WHERE [Delivery Date Only] >= ''''20250101''''
              AND [Order Status] <> ''''MST''''
              AND [RevType1] = ''''CBS''''
              AND [Order Header Number] > 0)' END);
            EXEC sp_executesql @Sql;

            -- Trips with no order at all (repositioning, yard shuffles): every hook / drop since 2025-01-01;
            -- quick: the last @QuickDays days, or changed in TMW since the start of yesterday.
            DECLARE @NoOrdFilter nvarchar(400);
            SET @NoOrdFilter = CASE WHEN @Quick = 0 THEN N'E.stp_arrivaldate >= ''''20250101'''''
                ELSE N'(E.stp_arrivaldate >= DATEADD(day, -' + CAST(@QuickDays AS nvarchar(10)) + N', GETDATE()) '
                   + N'OR E.last_updatedate >= DATEADD(day, DATEDIFF(day, 0, GETDATE()) - 1, 0))' END;
            SET @Sql = N'INSERT INTO #Evt ([Stop Number], [Order Number], [Move Number], [Leg Number], [Event], [Event Name], [Action], [Loaded],
    [Stop Status], [Company ID], [Company], [Province], [Cooney Yard], [Arrival], [Departure],
    [Arrival Confirmed], [Departure Confirmed], [Trailer], [Tractor], [Driver ID], [Driver Name], [Lat], [Long])
SELECT DISTINCT
    Q.stp_number,
    CAST(NULL AS varchar(20)),
    Q.mov_number,
    Q.lgh_number,
    CAST(RTRIM(Q.stp_event) AS varchar(6)),
    CASE RTRIM(Q.stp_event) WHEN ''HLT'' THEN ''Hook Loaded Trailer'' WHEN ''DLT'' THEN ''Drop Loaded Trailer''
                            WHEN ''HMT'' THEN ''Hook Empty Trailer''  WHEN ''DMT'' THEN ''Drop Empty Trailer'' END,
    CASE WHEN RTRIM(Q.stp_event) IN (''HLT'', ''HMT'') THEN ''Hook'' ELSE ''Drop'' END,
    CASE WHEN RTRIM(Q.stp_event) IN (''HLT'', ''DLT'') THEN 1 ELSE 0 END,
    CAST(RTRIM(Q.stp_status) AS varchar(6)),
    CAST(NULLIF(RTRIM(Q.cmp_id), ''UNKNOWN'') AS varchar(20)),
    CAST(RTRIM(Q.cmp_name) AS varchar(100)),
    CAST(RTRIM(Q.stp_state) AS varchar(6)),
    CASE WHEN Q.cmp_id LIKE ''COO%'' THEN 1 ELSE 0 END,
    Q.stp_arrivaldate,
    Q.stp_departuredate,
    CASE WHEN Q.stp_arr_confirmed = ''Y'' THEN 1 ELSE 0 END,
    CASE WHEN Q.stp_dep_confirmed = ''Y'' THEN 1 ELSE 0 END,
    CAST(NULLIF(NULLIF(RTRIM(Q.trl_id), ''UNKNOWN''), '''') AS varchar(20)),
    CAST(NULLIF(NULLIF(RTRIM(Q.lgh_tractor), ''UNKNOWN''), '''') AS varchar(20)),
    CAST(NULLIF(NULLIF(RTRIM(Q.lgh_driver1), ''UNKNOWN''), '''') AS varchar(20)),
    CAST(NULLIF(LTRIM(RTRIM(ISNULL(RTRIM(Q.mpp_firstname), '''') + '' '' + ISNULL(RTRIM(Q.mpp_lastname), ''''))), '''') AS varchar(100)),
    CAST(NULLIF(Q.cmp_latseconds, 0) / 3600.0 AS decimal(9, 6)),
    CAST(-NULLIF(Q.cmp_longseconds, 0) / 3600.0 AS decimal(10, 6))
FROM OPENQUERY(SRVSQL_Reporting,
''
SELECT E.stp_number, E.mov_number, E.lgh_number, E.stp_event, E.stp_status,
       E.cmp_id, E.cmp_name, E.stp_state, E.stp_arrivaldate, E.stp_departuredate,
       E.stp_arr_confirmed, E.stp_dep_confirmed, E.trl_id,
       L.lgh_tractor, L.lgh_driver1, D.mpp_firstname, D.mpp_lastname,
       C.cmp_latseconds, C.cmp_longseconds
FROM [Transit_Live].[dbo].[stops] AS E WITH (NOLOCK)
LEFT JOIN [Transit_Live].[dbo].[legheader] AS L WITH (NOLOCK) ON L.lgh_number = E.lgh_number
LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS D WITH (NOLOCK) ON D.mpp_id = L.lgh_driver1
LEFT JOIN [Transit_Live].[dbo].[company] AS C WITH (NOLOCK) ON C.cmp_id = E.cmp_id
WHERE E.stp_event IN (''''HLT'''', ''''DLT'''', ''''HMT'''', ''''DMT'''')
  AND /*NOORD*/
  AND NOT EXISTS (SELECT 1 FROM [Transit_Live].[dbo].[stops] AS S3 WITH (NOLOCK)
                  WHERE S3.mov_number = E.mov_number AND S3.ord_hdrnumber > 0)
'') AS Q;';
            SET @Sql = REPLACE(@Sql, N'/*NOORD*/', @NoOrdFilter);
            EXEC sp_executesql @Sql;

            SELECT @Rows = COUNT(*), @Yard = SUM(CASE WHEN [Cooney Yard] = 1 AND [Loaded] = 1 THEN 1 ELSE 0 END) FROM #Evt;

            IF @Rows = 0 AND @Quick = 0
            BEGIN
                -- a real day always has some; keep what is there
                SET @TaskMsg = N'OrderTrailerEvents: source returned 0 rows - table left unchanged.';
                EXEC dbo.usp_TaskLog @Task, 'WARNING', @TaskMsg;
                SET @Msg = N'Trailer events: 0 rows, nothing changed.';
                EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';
                RETURN;
            END

            -- quick: the rows being replaced, worked out before the transaction
            IF @Quick = 1
                INSERT INTO #Del ([Row ID])
                SELECT T.[Row ID]
                FROM dbo.OrderTrailerEvents AS T
                WHERE (T.[Order Number] IS NULL
                       AND (T.[Arrival] >= DATEADD(day, -@QuickDays, GETDATE())
                            OR EXISTS (SELECT 1 FROM #Evt AS N WHERE N.[Order Number] IS NULL AND N.[Stop Number] = T.[Stop Number])))
                   OR EXISTS (SELECT 1 FROM #QOrders AS Q
                              WHERE CAST(Q.ord_hdrnumber AS varchar(20)) = T.[Order Number]
                                AND (@QMin IS NULL OR Q.ord_hdrnumber < @QMin))
                   OR (@QMin IS NOT NULL AND T.[Order Number] NOT LIKE '%[^0-9]%' AND LEN(T.[Order Number]) BETWEEN 1 AND 9
                       AND CAST(T.[Order Number] AS int) >= @QMin);

            BEGIN TRANSACTION;
                IF @Quick = 0
                    TRUNCATE TABLE dbo.OrderTrailerEvents;
                ELSE
                    DELETE T FROM dbo.OrderTrailerEvents AS T
                    JOIN #Del AS D ON D.[Row ID] = T.[Row ID];

                INSERT INTO dbo.OrderTrailerEvents ([Stop Number], [Order Number], [Move Number], [Leg Number], [Event], [Event Name],
                    [Action], [Loaded], [Stop Status], [Company ID], [Company], [Province], [Cooney Yard], [Arrival], [Departure],
                    [Arrival Confirmed], [Departure Confirmed], [Trailer], [Tractor], [Driver ID], [Driver Name], [Lat], [Long])
                SELECT N.[Stop Number], N.[Order Number], N.[Move Number], N.[Leg Number], N.[Event], N.[Event Name],
                    N.[Action], N.[Loaded], N.[Stop Status], N.[Company ID], N.[Company], N.[Province], N.[Cooney Yard], N.[Arrival], N.[Departure],
                    N.[Arrival Confirmed], N.[Departure Confirmed], N.[Trailer], N.[Tractor], N.[Driver ID], N.[Driver Name], N.[Lat], N.[Long]
                FROM #Evt AS N
                WHERE @Quick = 0
                   OR NOT EXISTS (SELECT 1 FROM dbo.OrderTrailerEvents AS T      -- a stop changed since #Del was worked out
                                  WHERE T.[Stop Number] = N.[Stop Number]
                                    AND ISNULL(T.[Order Number], '') = ISNULL(N.[Order Number], ''));
            COMMIT TRANSACTION;
            SET @Done = 1;
        END TRY
        BEGIN CATCH
            IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
            IF (ERROR_NUMBER() IN (1205, 601) OR ERROR_MESSAGE() LIKE N'%deadlock%') AND @Try < 3
            BEGIN
                SET @Retried = N' (deadlock, retried ' + CAST(@Try AS nvarchar(5)) + N'x)';
                WAITFOR DELAY '00:00:05';
            END
            ELSE
            BEGIN
                SET @Err = N'OrderTrailerEvents refresh failed' + CASE WHEN @Try > 1 THEN N' after ' + CAST(@Try AS nvarchar(5)) + N' tries' ELSE N'' END
                         + N': ' + ERROR_MESSAGE();
                IF APPLOCK_MODE('public', N'DBA.OrdersRefresh', 'Session') <> 'NoLock'
                    EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';
                EXEC dbo.usp_TaskLog @Task, 'ERROR', @Err;
                THROW;
            END
        END CATCH
    END

    SET @TaskMsg = N'OrderTrailerEvents: ' + CAST(@Rows AS nvarchar(20)) + N' hook / drop stop(s) loaded ('
                 + CAST(ISNULL(@Yard, 0) AS nvarchar(20)) + N' loaded trailer hooks / drops in Cooney yards) in '
                 + CAST(DATEDIFF(second, @Start, SYSDATETIME()) AS nvarchar(10)) + N' s' + @Retried + N'.';
    IF @Quick = 0 OR @Retried <> N'' EXEC dbo.usp_TaskLog @Task, 'INFO', @TaskMsg;
    SET @Msg = N'Trailer events: ' + CAST(@Rows AS nvarchar(20)) + N' refreshed' + @Retried + N'.';
    EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';
END
GO
