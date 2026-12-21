/*
    dbo.usp_RefreshOrderLegs -- nightly reload of dbo.OrderLegs (script 04i)
    from TMW legheader / stops / company / manpowerprofile on SRVSQL, through
    the SRVSQL_Reporting linked server. Task 22 (script 07a). Runs as step 2
    of "Nightly OrdersReporting Refresh" (script 07b), after the orders.

    Its own procedure and task so that a problem with legs never stops the
    orders refresh, and the other way round.

    Every leg started since 2025-01-01 that is CMP (completed) or STD
    (started), loaded or empty, with or without an order. Leg Type: Loaded
    when the leg has a pickup / delivery stop or loaded miles, otherwise
    Empty. Driver 1 only (no second driver, by request).

    Same pattern as usp_RefreshOrdersReporting: pull into #Legs outside any
    transaction; 0 rows = WARNING and yesterday's data kept; otherwise
    truncate + insert in one transaction. Needs SELECT for report_ro on
    legheader, stops, company, manpowerprofile (already granted by 02a / 02c).
    No apostrophes in comments inside the OPENQUERY string.

    Run on CnySQL1, after 04i and 07a.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.usp_RefreshOrderLegs', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_RefreshOrderLegs;
GO

CREATE PROCEDURE dbo.usp_RefreshOrderLegs
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @StartTime  datetime2 = SYSDATETIME();
    DECLARE @RowCount   int;
    DECLARE @Loaded     int;
    DECLARE @Empty      int;
    DECLARE @NoOrder    int;
    DECLARE @ErrorMsg   nvarchar(max);
    DECLARE @TaskNumber int = 22;      -- Task tables: see script 07a
    DECLARE @TaskMsg    nvarchar(4000);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'OrderLegs refresh';

    BEGIN TRY
        IF OBJECT_ID('tempdb..#Legs') IS NOT NULL DROP TABLE #Legs;

        SELECT
            Q.lgh_number                                                    AS [Leg Number],
            Q.mov_number                                                    AS [Move Number],
            CASE WHEN Q.ord_hdrnumber > 0 THEN CAST(Q.ord_hdrnumber AS varchar(20)) END AS [Order Number],
            CASE WHEN ISNULL(Q.FreightStops, 0) > 0 OR ISNULL(Q.LoadedMiles, 0) > 0
                 THEN 'Loaded' ELSE 'Empty' END                             AS [Leg Type],
            CAST(RTRIM(Q.lgh_outstatus) AS varchar(6))                      AS [Status],
            Q.lgh_startdate                                                 AS [Leg Start],
            Q.lgh_enddate                                                   AS [Leg End],
            CAST(NULLIF(NULLIF(RTRIM(Q.lgh_tractor), 'UNKNOWN'), '') AS varchar(20))         AS [Tractor],
            CAST(NULLIF(NULLIF(RTRIM(Q.lgh_primary_trailer), 'UNKNOWN'), '') AS varchar(20)) AS [Trailer],
            CAST(NULLIF(NULLIF(RTRIM(Q.lgh_driver1), 'UNKNOWN'), '') AS varchar(20))         AS [Driver ID],
            CAST(NULLIF(LTRIM(RTRIM(ISNULL(RTRIM(Q.mpp_firstname), '') + ' ' + ISNULL(RTRIM(Q.mpp_lastname), ''))), '') AS varchar(100)) AS [Driver Name],
            CAST(NULLIF(RTRIM(Q.mpp_type1), '') AS varchar(20))             AS [Driver Type],
            CAST(NULLIF(NULLIF(RTRIM(Q.lgh_carrier), 'UNKNOWN'), '') AS varchar(20))         AS [Carrier],
            CAST(NULLIF(NULLIF(RTRIM(Q.cmp_id_start), 'UNKNOWN'), '') AS varchar(20))        AS [Start Company ID],
            CAST(RTRIM(Q.StartName) AS varchar(100))                        AS [Start Company],
            CAST(RTRIM(Q.StartState) AS varchar(6))                         AS [Start Province],
            CAST(NULLIF(NULLIF(RTRIM(Q.cmp_id_end), 'UNKNOWN'), '') AS varchar(20))          AS [End Company ID],
            CAST(RTRIM(Q.EndName) AS varchar(100))                          AS [End Company],
            CAST(RTRIM(Q.EndState) AS varchar(6))                           AS [End Province],
            ISNULL(Q.Stops, 0)                                              AS [Stops],
            ISNULL(Q.FreightStops, 0)                                       AS [Freight Stops],
            ISNULL(Q.LoadedMiles, 0)                                        AS [Loaded Miles],
            ISNULL(Q.EmptyMiles, 0)                                         AS [Empty Miles],
            ISNULL(Q.LoadedMiles, 0) + ISNULL(Q.EmptyMiles, 0)              AS [Total Miles]
        INTO #Legs
        FROM OPENQUERY(SRVSQL_Reporting,
        '
        SELECT L.lgh_number, L.mov_number, L.ord_hdrnumber, L.lgh_outstatus,
               L.lgh_startdate, L.lgh_enddate, L.lgh_tractor, L.lgh_primary_trailer,
               L.lgh_driver1, L.lgh_carrier, L.cmp_id_start, L.cmp_id_end,
               CS.cmp_name AS StartName, CS.cmp_state AS StartState,
               CE.cmp_name AS EndName,   CE.cmp_state AS EndState,
               D.mpp_firstname, D.mpp_lastname, D.mpp_type1,
               ST.Stops, ST.FreightStops, ST.LoadedMiles, ST.EmptyMiles
        FROM [Transit_Live].[dbo].[legheader] AS L
        LEFT JOIN [Transit_Live].[dbo].[company] AS CS ON CS.cmp_id = L.cmp_id_start
        LEFT JOIN [Transit_Live].[dbo].[company] AS CE ON CE.cmp_id = L.cmp_id_end
        LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS D ON D.mpp_id = L.lgh_driver1
        LEFT JOIN (
            SELECT S.lgh_number,
                   COUNT(*) AS Stops,
                   SUM(CASE WHEN S.stp_type IN (''PUP'', ''DRP'') THEN 1 ELSE 0 END) AS FreightStops,
                   SUM(CASE WHEN S.stp_loadstatus = ''LD'' THEN ISNULL(S.stp_lgh_mileage, 0) ELSE 0 END) AS LoadedMiles,
                   SUM(CASE WHEN ISNULL(S.stp_loadstatus, '''') <> ''LD'' THEN ISNULL(S.stp_lgh_mileage, 0) ELSE 0 END) AS EmptyMiles
            FROM [Transit_Live].[dbo].[stops] AS S
            WHERE S.lgh_number IN (SELECT lgh_number FROM [Transit_Live].[dbo].[legheader]
                                   WHERE lgh_startdate >= ''20250101'' AND lgh_outstatus IN (''CMP'', ''STD''))
            GROUP BY S.lgh_number
        ) AS ST ON ST.lgh_number = L.lgh_number
        WHERE L.lgh_startdate >= ''20250101''
          AND L.lgh_outstatus IN (''CMP'', ''STD'')
        ') AS Q;

        SET @RowCount = @@ROWCOUNT;

        SELECT @Loaded  = SUM(CASE WHEN [Leg Type] = 'Loaded' THEN 1 ELSE 0 END),
               @Empty   = SUM(CASE WHEN [Leg Type] = 'Empty'  THEN 1 ELSE 0 END),
               @NoOrder = SUM(CASE WHEN [Order Number] IS NULL THEN 1 ELSE 0 END)
        FROM #Legs;

        SET @TaskMsg = 'OrderLegs: ' + CAST(@RowCount AS varchar(20)) + ' leg(s) read from SRVSQL ('
                     + CAST(ISNULL(@Loaded, 0) AS varchar(20)) + ' loaded, ' + CAST(ISNULL(@Empty, 0) AS varchar(20))
                     + ' empty; ' + CAST(ISNULL(@NoOrder, 0) AS varchar(20)) + ' with no order).';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        IF @RowCount = 0
        BEGIN
            SET @TaskMsg = 'OrderLegs: source returned 0 rows - table left unchanged (previous data kept).';
            EXEC dbo.usp_TaskLog @TaskNumber, 'WARNING', @TaskMsg;
            EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'WARNING', @TaskMsg, 'OrderLegs refresh';
            RETURN;
        END

        BEGIN TRANSACTION;

            TRUNCATE TABLE dbo.OrderLegs;

            INSERT INTO dbo.OrderLegs
            (
                [Leg Number], [Move Number], [Order Number], [Leg Type], [Status], [Leg Start], [Leg End],
                [Tractor], [Trailer], [Driver ID], [Driver Name], [Driver Type], [Carrier],
                [Start Company ID], [Start Company], [Start Province], [End Company ID], [End Company], [End Province],
                [Stops], [Freight Stops], [Loaded Miles], [Empty Miles], [Total Miles]
            )
            SELECT
                [Leg Number], [Move Number], [Order Number], [Leg Type], [Status], [Leg Start], [Leg End],
                [Tractor], [Trailer], [Driver ID], [Driver Name], [Driver Type], [Carrier],
                [Start Company ID], [Start Company], [Start Province], [End Company ID], [End Company], [End Province],
                [Stops], [Freight Stops], [Loaded Miles], [Empty Miles], [Total Miles]
            FROM #Legs;

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'OrderLegs: ' + CAST(@RowCount AS varchar(20)) + ' leg(s) loaded.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'OrderLegs refresh';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;

        THROW;
    END CATCH
END
GO

GRANT EXECUTE ON dbo.usp_RefreshOrderLegs TO [reporting_svc];
GO
