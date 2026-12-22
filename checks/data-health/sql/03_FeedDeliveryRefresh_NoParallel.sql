/*
    03_FeedDeliveryRefresh_NoParallel.sql   (2026-12-22)   Run on CnySQL1 in DBA as an admin. Safe to re-run.
    dbo.vFeedDataDay deadlocked with itself when SQL Server ran it in parallel (Msg 1205, "thread | communication buffer") and timed
    out on the Validation page; it takes 5 seconds on one processor. The hourly refresh reads the same view, so it gets the same hint.
    The only change to dbo.usp_FeedDeliveryRefresh is that OPTION (MAXDOP 1). ALTER keeps its grants.
*/
USE [DBA];
GO
ALTER PROCEDURE dbo.usp_FeedDeliveryRefresh
    @Days int = 35                  -- slots judged (Monthly: the last 3 months; Interval: last 120 days of items)
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;              -- any error rolls the whole refresh back (no transaction left open)
    DECLARE @now datetime = GETDATE(), @today date = CAST(GETDATE() AS date), @ItemFrom date, @SlotFrom date, @MonFrom date;
    IF @Days IS NULL OR @Days < 7 SET @Days = 35;
    SET @ItemFrom = DATEADD(day, -200, @today);     -- 2026-12-02: 200 days, so monthly feeds have a history to learn from
    SET @SlotFrom = DATEADD(day, 1 - @Days, @today);
    SET @MonFrom  = DATEADD(month, -3, DATEADD(day, 1 - DAY(@today), @today));

    CREATE TABLE #Ev (ExpectID varchar(40) COLLATE DATABASE_DEFAULT NOT NULL, ItemDate date NOT NULL, ReceivedAt datetime NULL,
                      ItemName nvarchar(260) COLLATE DATABASE_DEFAULT NOT NULL, ItemRows int NULL,
                      Result varchar(12) COLLATE DATABASE_DEFAULT NOT NULL, Detail nvarchar(400) COLLATE DATABASE_DEFAULT NULL);

    /* ---- Files: one TaskExecutionLog row per file picked up (InsertTaskFileLog / backup file logging) ---- */
    INSERT INTO #Ev (ExpectID, ItemDate, ReceivedAt, ItemName, ItemRows, Result, Detail)
    SELECT X.ExpectID, COALESCE(CAST(L.FileDate AS date), CAST(L.LogDateTime AS date)), L.LogDateTime, LEFT(L.FileName, 260), NULL,
           CASE WHEN L.LogMessage LIKE 'Failed%' THEN 'Failed' WHEN L.LogMessage LIKE 'No data%' THEN 'Empty' ELSE 'OK' END,
           LEFT(L.LogMessage, 400)
    FROM dbo.FeedExpectation X
    JOIN dbo.TaskExecutionLog L ON L.TaskNumber = X.TaskNumber AND L.FileName IS NOT NULL AND L.LogDateTime >= @ItemFrom
                               AND UPPER(L.FileName) LIKE X.Match
    WHERE X.Kind = 'File' AND X.Active = 1
      AND ISNULL(L.LogMessage, '') NOT LIKE 'Not ours%';

    /* ---- SpeedGauge reports ---- */
    IF OBJECT_ID('dbo.SpeedGaugeReport', 'U') IS NOT NULL
        INSERT INTO #Ev (ExpectID, ItemDate, ReceivedAt, ItemName, ItemRows, Result, Detail)
        SELECT X.ExpectID, R.ReportDate, R.LoadedAt,
               CAST(R.ReportType + ' ' + R.Frequency + ' ' + CONVERT(varchar(10), R.ReportDate, 120) AS nvarchar(260)), R.DataRows,
               CASE WHEN R.Status NOT IN ('OK', 'EMPTY') THEN 'Failed'
                    WHEN R.LoadedAt < DATEADD(day, 1, CAST(R.ReportDate AS datetime)) THEN 'Early'      -- the day wasn't over
                    WHEN R.Status = 'OK' THEN 'OK' ELSE 'Empty' END, LEFT(R.Message, 400)
        FROM dbo.FeedExpectation X
        JOIN dbo.SpeedGaugeReport R ON R.ReportType = LEFT(X.Match, CHARINDEX('|', X.Match + '|') - 1)
                                   AND R.Frequency = SUBSTRING(X.Match, CHARINDEX('|', X.Match + '|') + 1, 50)
                                   AND R.ReportDate >= @ItemFrom AND R.Status <> 'PARKED'
        WHERE X.Kind = 'SGReport' AND X.Active = 1;

    /* ---- Telematics feeds by day (data coverage, refreshed 05:20) ---- */
    IF OBJECT_ID('dbo.vDataCoverageSourceDay', 'V') IS NOT NULL AND EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE Kind = 'Coverage' AND Active = 1)
        INSERT INTO #Ev (ExpectID, ItemDate, ReceivedAt, ItemName, ItemRows, Result, Detail)
        SELECT X.ExpectID, S.CovDate, NULL, CAST(S.Kind + ': ' + S.Source + ' ' + CONVERT(varchar(10), S.CovDate, 120) AS nvarchar(260)),
               S.Present, CASE WHEN S.Expected = 0 THEN 'NotExpected' WHEN S.CovDate >= @today THEN 'Early' ELSE 'OK' END,
               CASE WHEN S.Expected = 0 THEN N'retired (DataCoverageSourceSetting)' WHEN S.CovDate >= @today THEN N'today: not over yet' END
        FROM dbo.vDataCoverageSourceDay S
        JOIN dbo.FeedExpectation X ON X.Kind = 'Coverage' AND X.Active = 1 AND X.Match = S.Kind + ': ' + S.Source
        WHERE S.CovDate >= @ItemFrom AND (S.Present > 0 OR S.Expected = 0);

    /* ---- Data loaded per source and day (Kind = Data) ---- */
    IF EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE Kind = 'Data' AND Active = 1)
        INSERT INTO #Ev (ExpectID, ItemDate, ReceivedAt, ItemName, ItemRows, Result, Detail)
        SELECT X.ExpectID, D.DataDate, COALESCE(D.CompleteAt, D.FirstLoadedAt),
               CAST(D.Feed + ' ' + CONVERT(varchar(10), D.DataDate, 120) AS nvarchar(260)), D.ItemRows,
               -- complete only when a file including the day arrived after the day ended; a source with no load time
               -- counts once the day is over
               CASE WHEN D.CompleteAt IS NOT NULL OR (D.FirstLoadedAt IS NULL AND D.DataDate < @today) THEN 'OK' ELSE 'Early' END,
               CASE WHEN D.CompleteAt IS NULL AND NOT (D.FirstLoadedAt IS NULL AND D.DataDate < @today)
                    THEN LEFT(N'only data from before the day ended (' + ISNULL(CONVERT(nvarchar(16), D.FirstLoadedAt, 120), N'?')
                              + N', ' + CAST(D.ItemRows AS nvarchar(10)) + N' rows): not complete until a later file covers it', 400)
                    WHEN D.ItemRows = 0 THEN LEFT(N'on file, no rows that day: ' + ISNULL(D.CoverFile, N''), 400) END
        FROM dbo.vFeedDataDay D
        JOIN dbo.FeedExpectation X ON X.Kind = 'Data' AND X.Active = 1 AND X.Match = D.Feed
        WHERE D.DataDate >= @ItemFrom AND D.DataDate <= @today
        OPTION (MAXDOP 1);              -- 2026-12-22: in parallel vFeedDataDay deadlocked with itself (Msg 1205); 5 seconds without

    /* ---- Slots: Daily / Weekdays / Weekly / Monthly ---- */
    CREATE TABLE #Day (d date NOT NULL PRIMARY KEY);
    INSERT INTO #Day (d)
    SELECT DATEADD(day, v.number, @MonFrom) FROM master.dbo.spt_values v
    WHERE v.type = 'P' AND DATEADD(day, v.number, @MonFrom) <= @today;

    CREATE TABLE #Slot (ExpectID varchar(40) COLLATE DATABASE_DEFAULT NOT NULL, SlotDate date NOT NULL, SlotEnd date NOT NULL,
                        DueAt datetime NOT NULL, MinCount int NOT NULL, AllowEmpty bit NOT NULL, PRIMARY KEY (ExpectID, SlotDate));
    INSERT INTO #Slot (ExpectID, SlotDate, SlotEnd, DueAt, MinCount, AllowEmpty)
    SELECT X.ExpectID, D.d,
           CASE X.Frequency WHEN 'Weekly' THEN DATEADD(day, 6, D.d) WHEN 'Monthly' THEN DATEADD(day, -1, DATEADD(month, 1, D.d)) ELSE D.d END,
           DATEADD(minute, CAST(LEFT(X.DueTime, 2) AS int) * 60 + CAST(RIGHT(X.DueTime, 2) AS int),
                   DATEADD(day, X.DueDays, CAST(D.d AS datetime))),
           X.MinCount, X.AllowEmpty
    FROM dbo.FeedExpectation X
    JOIN #Day D ON D.d >= ISNULL(X.StartDate, '19000101')
    WHERE X.Active = 1
      AND (   (X.Frequency = 'Daily'    AND D.d >= @SlotFrom)
           OR (X.Frequency = 'Weekdays' AND D.d >= @SlotFrom AND DATEDIFF(day, '19000101', D.d) % 7 < 5)     -- 1900-01-01 was a Monday
           OR (X.Frequency = 'Weekly'   AND D.d >= @SlotFrom AND DATEDIFF(day, '19000101', D.d) % 7 = ISNULL(X.WeekDay, 0))
           OR (X.Frequency = 'Monthly'  AND DAY(D.d) = 1));

    BEGIN TRANSACTION;

    DELETE FROM dbo.FeedDeliveryItem;
    INSERT INTO dbo.FeedDeliveryItem (ExpectID, ItemDate, ReceivedAt, ItemName, ItemRows, Result, Detail, LoadLagDays)
    SELECT ExpectID, ItemDate, ReceivedAt, ItemName, ItemRows, Result, Detail,
           CASE WHEN ReceivedAt IS NOT NULL THEN DATEDIFF(day, ItemDate, ReceivedAt) END FROM #Ev;

    DELETE FROM dbo.FeedDelivery;
    INSERT INTO dbo.FeedDelivery (ExpectID, SlotDate, SlotEnd, DueAt, Status, ReceivedAt, Items, ItemName, Detail, RefreshedAt)
    SELECT S.ExpectID, S.SlotDate, S.SlotEnd, S.DueAt,
           CAST(CASE WHEN E.NotExp > 0 AND E.Good = 0                THEN 'Not expected'
                     WHEN E.Good >= S.MinCount AND E.FirstGood > S.DueAt THEN 'Late'
                     WHEN E.Good >= S.MinCount                       THEN 'Received'
                     WHEN @now < S.DueAt                             THEN 'Waiting'
                     WHEN E.Good > 0                                 THEN 'Partial'
                     WHEN E.Failed > 0                               THEN 'Failed'
                     WHEN E.Empty > 0                                THEN 'Empty'
                     ELSE 'Missing' END AS varchar(12)),
           E.FirstGood, ISNULL(E.Good, 0), E.FirstName,
           CASE WHEN E.Good > 0 AND E.Good < S.MinCount THEN N'' + CAST(E.Good AS nvarchar(10)) + N' of ' + CAST(S.MinCount AS nvarchar(10)) ELSE E.FailMsg END,
           @now
    FROM #Slot S
    OUTER APPLY (SELECT SUM(V.G) AS Good,
                        MIN(CASE WHEN V.G = 1 THEN V.ReceivedAt END) AS FirstGood,
                        MIN(CASE WHEN V.G = 1 THEN V.ItemName END) AS FirstName,
                        SUM(CASE WHEN V.Result = 'Failed' THEN 1 ELSE 0 END) AS Failed,
                        SUM(CASE WHEN V.Result = 'Empty' THEN 1 ELSE 0 END) AS Empty,
                        SUM(CASE WHEN V.Result = 'NotExpected' THEN 1 ELSE 0 END) AS NotExp,
                        MAX(CASE WHEN V.Result IN ('Failed', 'Empty', 'Early') THEN V.Detail END) AS FailMsg
                 FROM (SELECT V0.*,          -- good item (flag worked out per row: an aggregate can't mix in S.AllowEmpty, Msg 8124)
                              CASE WHEN V0.Result = 'OK' OR (V0.Result = 'Empty' AND S.AllowEmpty = 1) THEN 1 ELSE 0 END AS G
                       FROM #Ev V0 WHERE V0.ExpectID = S.ExpectID AND V0.ItemDate >= S.SlotDate AND V0.ItemDate <= S.SlotEnd) V) E;

    -- Interval feeds: one row, the next one expected after the last good item
    INSERT INTO dbo.FeedDelivery (ExpectID, SlotDate, SlotEnd, DueAt, Status, ReceivedAt, Items, ItemName, Detail, RefreshedAt)
    SELECT X.ExpectID, N.NextDate, N.NextDate, N.DueAt,
           CAST(CASE WHEN G.LastDate IS NULL THEN 'Missing'
                     WHEN @today < N.NextDate THEN 'Received'
                     WHEN @now < N.DueAt THEN 'Waiting'
                     ELSE 'Missing' END AS varchar(12)),
           G.LastAt, ISNULL(G.Cnt, 0), G.LastName,
           CASE WHEN G.LastDate IS NULL THEN N'nothing in the last 120 days'
                ELSE N'last ' + CONVERT(nvarchar(10), G.LastDate, 120) + N', expected every ' + CAST(X.IntervalDays AS nvarchar(10)) + N' days' END,
           @now
    FROM dbo.FeedExpectation X
    OUTER APPLY (SELECT TOP 1 V.ItemDate AS LastDate, V.ReceivedAt AS LastAt, V.ItemName AS LastName,
                        (SELECT COUNT(*) FROM #Ev V2 WHERE V2.ExpectID = X.ExpectID AND V2.ItemDate = V.ItemDate
                                                     AND (V2.Result = 'OK' OR (V2.Result = 'Empty' AND X.AllowEmpty = 1))) AS Cnt
                 FROM #Ev V WHERE V.ExpectID = X.ExpectID AND (V.Result = 'OK' OR (V.Result = 'Empty' AND X.AllowEmpty = 1))
                 ORDER BY V.ItemDate DESC, V.ReceivedAt DESC) G
    CROSS APPLY (SELECT ISNULL(DATEADD(day, ISNULL(X.IntervalDays, 7), G.LastDate), @today) AS NextDate) N0
    CROSS APPLY (SELECT N0.NextDate,
                        DATEADD(minute, CAST(LEFT(X.DueTime, 2) AS int) * 60 + CAST(RIGHT(X.DueTime, 2) AS int),
                                DATEADD(day, X.DueDays, CAST(N0.NextDate AS datetime))) AS DueAt) N
    WHERE X.Active = 1 AND X.Frequency = 'Interval';

    COMMIT TRANSACTION;

    -- 2026-12-02: first time each good day was seen, for items with no arrival time (telematics coverage). The very first
    -- run records NULL (already there, arrival unknown) so old days don't look like they arrived today.
    DECLARE @seed bit;
    SET @seed = CASE WHEN EXISTS (SELECT 1 FROM dbo.FeedDaySeen) THEN 0 ELSE 1 END;
    INSERT INTO dbo.FeedDaySeen (ExpectID, ItemDate, FirstSeenAt)
    SELECT DISTINCT E.ExpectID, E.ItemDate, CASE WHEN @seed = 1 THEN NULL ELSE @now END
    FROM #Ev E
    WHERE E.Result IN ('OK', 'Empty') AND E.ReceivedAt IS NULL
      AND NOT EXISTS (SELECT 1 FROM dbo.FeedDaySeen S WHERE S.ExpectID = E.ExpectID AND S.ItemDate = E.ItemDate);
    DELETE FROM dbo.FeedDaySeen WHERE ItemDate < DATEADD(day, -400, @today);

    -- the learned verdicts (script 06), when installed
    IF OBJECT_ID('dbo.usp_FeedLastSeenRefresh', 'P') IS NOT NULL EXEC dbo.usp_FeedLastSeenRefresh;

    SELECT Status, COUNT(*) AS Slots FROM dbo.FeedDelivery GROUP BY Status ORDER BY Status;
END
GO

DECLARE @t datetime; SET @t = GETDATE();
EXEC dbo.usp_FeedDeliveryRefresh;
SELECT DATEDIFF(second, @t, GETDATE()) AS Seconds, (SELECT MAX(RefreshedAt) FROM dbo.FeedDelivery) AS FeedsLastRefreshed;
GO
