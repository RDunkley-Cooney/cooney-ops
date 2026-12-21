CREATE PROCEDURE dbo.usp_RefreshOrderLegs
    @Mode       varchar(10)    = 'Full',   -- 'Full' (truncate + reload) or 'Quick' (live legs only)
    @QuickDays  int            = 7,        -- Quick: also legs started / ended in the last N days
    @Msg        nvarchar(1000) = NULL OUTPUT
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Quick bit = CASE WHEN @Mode = 'Quick' THEN 1 ELSE 0 END;
    DECLARE @Sql nvarchar(max), @QLegs nvarchar(max) = N'', @QLegsL nvarchar(max) = N'';
    DECLARE @QRemote nvarchar(2000), @QMin int, @QCount int = 0, @QList nvarchar(max), @Ago nvarchar(10) = CAST(@QuickDays AS nvarchar(10));
    DECLARE @Lock int, @LockWait int = CASE WHEN @Mode = 'Quick' THEN 0 ELSE 1800000 END;
    DECLARE @StatusMsg varchar(400);

    DECLARE @StartTime  datetime2 = SYSDATETIME();
    DECLARE @RowCount   int;
    DECLARE @Loaded     int;
    DECLARE @Empty      int;
    DECLARE @NoOrder    int;
    DECLARE @ErrorMsg   nvarchar(max);
    DECLARE @TaskNumber int = CASE WHEN @Mode = 'Quick' THEN 26 ELSE 22 END;   -- 22 full (07a), 26 quick (08)
    DECLARE @TaskMsg    nvarchar(4000);

    -- one refresh at a time, shared with usp_RefreshOrdersReporting
    EXEC @Lock = sp_getapplock @Resource = N'DBA.OrdersRefresh', @LockMode = 'Exclusive',
                               @LockOwner = 'Session', @LockTimeout = @LockWait;
    IF @Lock < 0
    BEGIN
        SET @Msg = N'Legs: skipped, another refresh was running.';
        IF @Quick = 0
            EXEC dbo.usp_TaskLog 22, 'WARNING', N'OrderLegs full refresh skipped: another refresh held the lock for 30 minutes.';
        RETURN;
    END

    IF @Quick = 0
        EXEC dbo.usp_TaskLogStart @TaskNumber, 'OrderLegs refresh';

    BEGIN TRY
        -- Quick: one small query for the leg numbers still moving (not completed,
        -- started / ended in the last @QuickDays days, or the leg or one of its stops
        -- changed since the start of yesterday), then the pull filters on the leg
        -- number only: "from leg @QMin up" plus up to 250 older ones by number.
        IF @Quick = 1
        BEGIN
            SET @QRemote =
                  N'SELECT L.lgh_number FROM [Transit_Live].[dbo].[legheader] AS L WITH (NOLOCK) '
                + N'WHERE L.lgh_startdate >= ''20250101'' AND (L.lgh_outstatus <> ''CMP'' '
                + N'OR L.lgh_startdate >= DATEADD(day, -' + @Ago + N', GETDATE()) '
                + N'OR L.lgh_enddate >= DATEADD(day, -' + @Ago + N', GETDATE()) '
                + N'OR L.lgh_updatedon >= DATEADD(day, DATEDIFF(day, 0, GETDATE()) - 1, 0)) '
                + N'UNION SELECT S.lgh_number FROM [Transit_Live].[dbo].[stops] AS S WITH (NOLOCK) '
                + N'WHERE S.lgh_number > 0 AND S.last_updatedate >= DATEADD(day, DATEDIFF(day, 0, GETDATE()) - 1, 0)';

            IF OBJECT_ID('tempdb..#QLegs') IS NOT NULL DROP TABLE #QLegs;
            CREATE TABLE #QLegs (lgh_number int NOT NULL PRIMARY KEY);
            SET @Sql = N'INSERT INTO #QLegs (lgh_number) SELECT DISTINCT lgh_number FROM OPENQUERY(SRVSQL_Reporting, '''
                     + REPLACE(@QRemote, N'''', N'''''') + N''') WHERE lgh_number IS NOT NULL';
            EXEC sp_executesql @Sql;

            SELECT @QCount = COUNT(*) FROM #QLegs;
            IF @QCount > 250
                SELECT @QMin = lgh_number
                FROM (SELECT lgh_number, ROW_NUMBER() OVER (ORDER BY lgh_number) AS rn FROM #QLegs) AS X
                WHERE rn = 251;
            SET @QList = STUFF((SELECT N', ' + CAST(lgh_number AS nvarchar(12))
                                FROM #QLegs
                                WHERE @QMin IS NULL OR lgh_number < @QMin
                                ORDER BY lgh_number
                                FOR XML PATH('')), 1, 2, N'');
            SET @QLegs = N' AND (' + CASE WHEN @QMin IS NOT NULL
                                         THEN N'lgh_number >= ' + CAST(@QMin AS nvarchar(12)) + N' OR ' ELSE N'' END
                       + N'lgh_number IN (' + ISNULL(@QList, N'0') + N'))';
            SET @QLegsL = REPLACE(@QLegs, N'lgh_number', N'L.lgh_number');
        END

        IF OBJECT_ID('tempdb..#Legs') IS NOT NULL DROP TABLE #Legs;

        -- empty copy of only the loaded columns (not [Refreshed At], whose default SELECT INTO drops)
        SELECT TOP 0 [Leg Number], [Move Number], [Order Number], [Leg Type], [Status], [Leg Start], [Leg End], [Tractor], [Trailer], [Driver ID], [Driver Name], [Driver Type], [Carrier], [Start Company ID], [Start Company], [Start Province], [End Company ID], [End Company], [End Province], [Stops], [Freight Stops], [Loaded Miles], [Empty Miles], [Total Miles], [In Yard]
        INTO #Legs FROM dbo.OrderLegs;

        SET @Sql = N'INSERT INTO #Legs ([Leg Number], [Move Number], [Order Number], [Leg Type], [Status], [Leg Start], [Leg End], [Tractor], [Trailer], [Driver ID], [Driver Name], [Driver Type], [Carrier], [Start Company ID], [Start Company], [Start Province], [End Company ID], [End Company], [End Province], [Stops], [Freight Stops], [Loaded Miles], [Empty Miles], [Total Miles], [In Yard])
SELECT
            Q.lgh_number                                                    AS [Leg Number],
            Q.mov_number                                                    AS [Move Number],
            CASE WHEN Q.ord_hdrnumber > 0 THEN CAST(Q.ord_hdrnumber AS varchar(20)) END AS [Order Number],
            CASE WHEN ISNULL(Q.FreightStops, 0) > 0 OR ISNULL(Q.LoadedMiles, 0) > 0
                 THEN ''Loaded'' ELSE ''Empty'' END                             AS [Leg Type],
            CAST(RTRIM(Q.lgh_outstatus) AS varchar(6))                      AS [Status],
            Q.lgh_startdate                                                 AS [Leg Start],
            Q.lgh_enddate                                                   AS [Leg End],
            CAST(NULLIF(NULLIF(RTRIM(Q.lgh_tractor), ''UNKNOWN''), '''') AS varchar(20))         AS [Tractor],
            CAST(NULLIF(NULLIF(RTRIM(Q.lgh_primary_trailer), ''UNKNOWN''), '''') AS varchar(20)) AS [Trailer],
            CAST(NULLIF(NULLIF(RTRIM(Q.lgh_driver1), ''UNKNOWN''), '''') AS varchar(20))         AS [Driver ID],
            CAST(NULLIF(LTRIM(RTRIM(ISNULL(RTRIM(Q.mpp_firstname), '''') + '' '' + ISNULL(RTRIM(Q.mpp_lastname), ''''))), '''') AS varchar(100)) AS [Driver Name],
            CAST(NULLIF(RTRIM(Q.mpp_type1), '''') AS varchar(20))             AS [Driver Type],
            CAST(NULLIF(NULLIF(RTRIM(Q.lgh_carrier), ''UNKNOWN''), '''') AS varchar(20))         AS [Carrier],
            CAST(NULLIF(NULLIF(RTRIM(Q.cmp_id_start), ''UNKNOWN''), '''') AS varchar(20))        AS [Start Company ID],
            CAST(RTRIM(Q.StartName) AS varchar(100))                        AS [Start Company],
            CAST(RTRIM(Q.StartState) AS varchar(6))                         AS [Start Province],
            CAST(NULLIF(NULLIF(RTRIM(Q.cmp_id_end), ''UNKNOWN''), '''') AS varchar(20))          AS [End Company ID],
            CAST(RTRIM(Q.EndName) AS varchar(100))                          AS [End Company],
            CAST(RTRIM(Q.EndState) AS varchar(6))                           AS [End Province],
            ISNULL(Q.Stops, 0)                                              AS [Stops],
            ISNULL(Q.FreightStops, 0)                                       AS [Freight Stops],
            ISNULL(Q.LoadedMiles, 0)                                        AS [Loaded Miles],
            ISNULL(Q.EmptyMiles, 0)                                         AS [Empty Miles],
            ISNULL(Q.LoadedMiles, 0) + ISNULL(Q.EmptyMiles, 0)              AS [Total Miles],
            -- 23:59 = TMW placeholder: the load is not planned yet (never at risk / late)
            CAST(CASE WHEN ISNULL(RTRIM(Q.lgh_outstatus), '''') NOT IN (''STD'', ''CMP'')
                       AND (CONVERT(char(5), Q.lgh_startdate, 108) = ''23:59''
                            OR CONVERT(char(5), Q.lgh_enddate, 108) = ''23:59'')
                      THEN 1 ELSE 0 END AS bit)                             AS [In Yard]
        FROM OPENQUERY(SRVSQL_Reporting,
        ''
        SELECT L.lgh_number, L.mov_number, L.ord_hdrnumber, L.lgh_outstatus,
               L.lgh_startdate, L.lgh_enddate, L.lgh_tractor, L.lgh_primary_trailer,
               L.lgh_driver1, L.lgh_carrier, L.cmp_id_start, L.cmp_id_end,
               CS.cmp_name AS StartName, CS.cmp_state AS StartState,
               CE.cmp_name AS EndName,   CE.cmp_state AS EndState,
               D.mpp_firstname, D.mpp_lastname, D.mpp_type1,
               ST.Stops, ST.FreightStops, ST.LoadedMiles, ST.EmptyMiles
        FROM [Transit_Live].[dbo].[legheader] AS L WITH (NOLOCK)
        LEFT JOIN [Transit_Live].[dbo].[company] AS CS WITH (NOLOCK) ON CS.cmp_id = L.cmp_id_start
        LEFT JOIN [Transit_Live].[dbo].[company] AS CE WITH (NOLOCK) ON CE.cmp_id = L.cmp_id_end
        LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS D WITH (NOLOCK) ON D.mpp_id = L.lgh_driver1
        LEFT JOIN (
            SELECT S.lgh_number,
                   COUNT(*) AS Stops,
                   SUM(CASE WHEN S.stp_type IN (''''PUP'''', ''''DRP'''') THEN 1 ELSE 0 END) AS FreightStops,
                   SUM(CASE WHEN S.stp_loadstatus = ''''LD'''' THEN ISNULL(S.stp_lgh_mileage, 0) ELSE 0 END) AS LoadedMiles,
                   SUM(CASE WHEN ISNULL(S.stp_loadstatus, '''''''') <> ''''LD'''' THEN ISNULL(S.stp_lgh_mileage, 0) ELSE 0 END) AS EmptyMiles
            FROM [Transit_Live].[dbo].[stops] AS S WITH (NOLOCK)
            WHERE S.lgh_number IN (SELECT lgh_number FROM [Transit_Live].[dbo].[legheader] WITH (NOLOCK)
                                   WHERE lgh_startdate >= ''''20250101'''' /*QUICK_LEGS*/)
            GROUP BY S.lgh_number
        ) AS ST ON ST.lgh_number = L.lgh_number
        WHERE L.lgh_startdate >= ''''20250101''''
          /*QUICK_LEGS_L*/
          -- every leg status since 2026-10-30 (was CMP / STD only)
        '') AS Q;';
        SET @Sql = REPLACE(REPLACE(@Sql, N'/*QUICK_LEGS*/', @QLegs), N'/*QUICK_LEGS_L*/', @QLegsL);
        EXEC sp_executesql @Sql;

        SELECT @RowCount = COUNT(*) FROM #Legs;

        SELECT @Loaded  = SUM(CASE WHEN [Leg Type] = 'Loaded' THEN 1 ELSE 0 END),
               @Empty   = SUM(CASE WHEN [Leg Type] = 'Empty'  THEN 1 ELSE 0 END),
               @NoOrder = SUM(CASE WHEN [Order Number] IS NULL THEN 1 ELSE 0 END)
        FROM #Legs;

        SET @StatusMsg = STUFF((
            SELECT ', ' + CAST(COUNT(*) AS varchar(20)) + ' ' + ISNULL([Status], '?')
            FROM #Legs
            GROUP BY [Status]
            ORDER BY COUNT(*) DESC
            FOR XML PATH('')), 1, 2, '');

        SET @TaskMsg = 'OrderLegs: ' + CAST(@RowCount AS varchar(20)) + ' leg(s) read from SRVSQL ('
                     + CAST(ISNULL(@Loaded, 0) AS varchar(20)) + ' loaded, ' + CAST(ISNULL(@Empty, 0) AS varchar(20))
                     + ' empty; ' + CAST(ISNULL(@NoOrder, 0) AS varchar(20)) + ' with no order). By status: '
                     + ISNULL(@StatusMsg, 'none') + '.';
        IF @Quick = 0 EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        IF @RowCount = 0
        BEGIN
            SET @TaskMsg = 'OrderLegs: source returned 0 rows - table left unchanged (previous data kept).';
            IF @Quick = 0
            BEGIN
                EXEC dbo.usp_TaskLog @TaskNumber, 'WARNING', @TaskMsg;
                EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'WARNING', @TaskMsg, 'OrderLegs refresh';
            END
            SET @Msg = CASE WHEN @Quick = 1 THEN N'Legs: nothing to refresh.'
                            ELSE N'Legs: source returned 0 rows, nothing changed.' END;
            EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';
            RETURN;
        END

        BEGIN TRANSACTION;

            IF @Quick = 0 TRUNCATE TABLE dbo.OrderLegs;
            ELSE DELETE T FROM dbo.OrderLegs AS T
                 WHERE EXISTS (SELECT 1 FROM #Legs AS N WHERE N.[Leg Number] = T.[Leg Number]);

            INSERT INTO dbo.OrderLegs
            (
                [Leg Number], [Move Number], [Order Number], [Leg Type], [Status], [Leg Start], [Leg End],
                [Tractor], [Trailer], [Driver ID], [Driver Name], [Driver Type], [Carrier],
                [Start Company ID], [Start Company], [Start Province], [End Company ID], [End Company], [End Province],
                [Stops], [Freight Stops], [Loaded Miles], [Empty Miles], [Total Miles], [In Yard]
            )
            SELECT
                [Leg Number], [Move Number], [Order Number], [Leg Type], [Status], [Leg Start], [Leg End],
                [Tractor], [Trailer], [Driver ID], [Driver Name], [Driver Type], [Carrier],
                [Start Company ID], [Start Company], [Start Province], [End Company ID], [End Company], [End Province],
                [Stops], [Freight Stops], [Loaded Miles], [Empty Miles], [Total Miles], [In Yard]
            FROM #Legs;

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'OrderLegs: ' + CAST(@RowCount AS varchar(20)) + ' leg(s) loaded.';
        IF @Quick = 0
        BEGIN
            EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
            EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'OrderLegs refresh';
        END
        SET @Msg = N'Legs: ' + CAST(@QCount AS nvarchar(20)) + N' live, ' + CAST(@RowCount AS nvarchar(20)) + N' refreshed (' + ISNULL(@StatusMsg, N'none') + N').';
        EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        IF APPLOCK_MODE('public', N'DBA.OrdersRefresh', 'Session') <> 'NoLock'
            EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';

        IF @Quick = 0
            EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;
        ELSE
            EXEC dbo.usp_TaskLog @TaskNumber, 'ERROR', @ErrorMsg;

        THROW;
    END CATCH
END
GO
