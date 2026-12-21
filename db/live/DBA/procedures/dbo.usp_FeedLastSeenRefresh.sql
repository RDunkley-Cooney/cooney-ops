CREATE PROCEDURE dbo.usp_FeedLastSeenRefresh
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @now datetime = GETDATE(), @today date = CAST(GETDATE() AS date);
    DECLARE @yday date = DATEADD(day, -1, CAST(GETDATE() AS date));

    /* good items, with an arrival time (telematics coverage: when the refresh first saw the day). Coverage days from
       before FeedDaySeen started (2026-12-03) have no time seen: they count as arriving the next morning at 05:20,
       when the data coverage refresh runs, so the feeds learn from their 90 days of history at once (2026-12-03) */
    CREATE TABLE #Good (ExpectID varchar(40) COLLATE DATABASE_DEFAULT NOT NULL, ItemDate date NOT NULL, ArrivalAt datetime NULL);
    INSERT INTO #Good (ExpectID, ItemDate, ArrivalAt)
    SELECT I.ExpectID, I.ItemDate,
           COALESCE(I.ReceivedAt, S.FirstSeenAt,
                    CASE WHEN X.Kind = 'Coverage' THEN DATEADD(minute, 320, DATEADD(day, 1, CAST(I.ItemDate AS datetime))) END)
    FROM dbo.FeedDeliveryItem I
    JOIN dbo.FeedExpectation X ON X.ExpectID = I.ExpectID
    LEFT JOIN dbo.FeedDaySeen S ON S.ExpectID = I.ExpectID AND S.ItemDate = I.ItemDate
    WHERE I.Result IN ('OK', 'Empty');
    CREATE INDEX IX_Good ON #Good (ExpectID, ItemDate);

    /* data days per feed: its own (Data / Coverage / SpeedGauge), or for a file feed the data feed its files load */
    CREATE TABLE #DataDay (ExpectID varchar(40) COLLATE DATABASE_DEFAULT NOT NULL, DataDay date NOT NULL, ArrivalAt datetime NULL);
    INSERT INTO #DataDay (ExpectID, DataDay, ArrivalAt)
    SELECT X.ExpectID, G.ItemDate, G.ArrivalAt
    FROM dbo.FeedExpectation X JOIN #Good G ON G.ExpectID = X.ExpectID
    WHERE X.Kind <> 'File'
    UNION ALL
    SELECT X.ExpectID, G.ItemDate, G.ArrivalAt
    FROM dbo.FeedExpectation X
    JOIN dbo.FeedFileCoverSource FS ON FS.Active = 1 AND FS.TaskNumber = X.TaskNumber AND FS.FileMatch = X.Match
    JOIN dbo.FeedExpectation X2 ON X2.Kind = 'Data' AND X2.Match = FS.Feed
    JOIN #Good G ON G.ExpectID = X2.ExpectID
    WHERE X.Kind = 'File';
    CREATE INDEX IX_DataDay ON #DataDay (ExpectID, ArrivalAt) INCLUDE (DataDay);

    /* deliveries: per arrival day, the newest data day it brought; "new high" = newer than anything before it */
    SELECT ExpectID, CAST(ArrivalAt AS date) AS ArrivalDay, MAX(DataDay) AS MaxDay
    INTO #Batch FROM #DataDay WHERE ArrivalAt IS NOT NULL GROUP BY ExpectID, CAST(ArrivalAt AS date);
    SELECT B.ExpectID, B.ArrivalDay, B.MaxDay INTO #High FROM #Batch B
    WHERE NOT EXISTS (SELECT 1 FROM #Batch B2 WHERE B2.ExpectID = B.ExpectID AND B2.ArrivalDay < B.ArrivalDay AND B2.MaxDay >= B.MaxDay);

    /* UsualLagDays: median lag of the new-high deliveries, last 90 days */
    ;WITH R AS (SELECT ExpectID, DATEDIFF(day, MaxDay, ArrivalDay) AS v,
                       ROW_NUMBER() OVER (PARTITION BY ExpectID ORDER BY DATEDIFF(day, MaxDay, ArrivalDay)) AS r,
                       COUNT(*) OVER (PARTITION BY ExpectID) AS n
                FROM #High WHERE ArrivalDay >= DATEADD(day, -90, @today))
    SELECT ExpectID, CAST(CEILING(AVG(CAST(v AS decimal(9, 2)))) AS int) AS UsualLagDays, MAX(n) AS LagSamples
    INTO #Lag FROM R WHERE r IN ((n + 1) / 2, (n + 2) / 2) GROUP BY ExpectID;

    /* UsualMaxDaysBehind: for each of the last 90 days, how far behind the data was; 90th percentile */
    SELECT E.ExpectID, K.t,
           DATEDIFF(day, (SELECT MAX(D.DataDay) FROM #DataDay D
                          WHERE D.ExpectID = E.ExpectID AND D.ArrivalAt < DATEADD(day, 1, CAST(K.t AS datetime))), K.t) AS s
    INTO #Behind
    FROM (SELECT DISTINCT ExpectID FROM #DataDay WHERE ArrivalAt IS NOT NULL) E
    CROSS JOIN (SELECT DATEADD(day, -v.number, @today) AS t FROM master.dbo.spt_values v
                WHERE v.type = 'P' AND v.number BETWEEN 1 AND 90) K;
    ;WITH R AS (SELECT ExpectID, s, ROW_NUMBER() OVER (PARTITION BY ExpectID ORDER BY s) AS r, COUNT(*) OVER (PARTITION BY ExpectID) AS n
                FROM #Behind WHERE s IS NOT NULL)
    SELECT ExpectID, MIN(s) AS UsualMaxDaysBehind, MAX(n) AS BehindSamples
    INTO #BehindP FROM R WHERE r >= CEILING(0.9 * n) GROUP BY ExpectID;

    /* delivery days: when something new arrived. File feeds: the days a good file arrived. Others: the days a delivery
       brought data newer than anything before it (#High), so a monthly file is one delivery, not 30 data days; a feed
       with no arrival times at all falls back to its good days. */
    CREATE TABLE #Arr (ExpectID varchar(40) COLLATE DATABASE_DEFAULT NOT NULL, ArrDay date NOT NULL);
    INSERT INTO #Arr (ExpectID, ArrDay)
    SELECT DISTINCT G.ExpectID, G.ItemDate FROM #Good G JOIN dbo.FeedExpectation X ON X.ExpectID = G.ExpectID AND X.Kind = 'File'
    UNION
    SELECT H.ExpectID, H.ArrivalDay FROM #High H JOIN dbo.FeedExpectation X ON X.ExpectID = H.ExpectID AND X.Kind <> 'File'
    UNION
    SELECT DISTINCT G.ExpectID, G.ItemDate FROM #Good G JOIN dbo.FeedExpectation X ON X.ExpectID = G.ExpectID AND X.Kind <> 'File'
    WHERE NOT EXISTS (SELECT 1 FROM #DataDay D WHERE D.ExpectID = G.ExpectID AND D.ArrivalAt IS NOT NULL);

    /* UsualMaxGapDays: gaps between delivery days, last 90 days; 90th percentile */
    ;WITH D AS (SELECT ExpectID, ArrDay, ROW_NUMBER() OVER (PARTITION BY ExpectID ORDER BY ArrDay) AS rn
                FROM #Arr WHERE ArrDay >= DATEADD(day, -90, @today)),
          G AS (SELECT A.ExpectID, DATEDIFF(day, A.ArrDay, B.ArrDay) AS g FROM D A JOIN D B ON B.ExpectID = A.ExpectID AND B.rn = A.rn + 1),
          R AS (SELECT ExpectID, g, ROW_NUMBER() OVER (PARTITION BY ExpectID ORDER BY g) AS r, COUNT(*) OVER (PARTITION BY ExpectID) AS n FROM G)
    SELECT ExpectID, MIN(g) AS UsualMaxGapDays, MAX(n) AS GapSamples
    INTO #Gap FROM R WHERE r >= CEILING(0.9 * n) GROUP BY ExpectID;

    /* UsualFilesPerDay: file feeds, good files per arrival day, last 30 full days; and yesterday's count */
    ;WITH C AS (SELECT G.ExpectID, G.ItemDate, COUNT(*) AS c FROM #Good G
                JOIN dbo.FeedExpectation X ON X.ExpectID = G.ExpectID AND X.Kind = 'File'
                WHERE G.ItemDate >= DATEADD(day, -30, @today) AND G.ItemDate < @today
                GROUP BY G.ExpectID, G.ItemDate),
          R AS (SELECT ExpectID, c, ROW_NUMBER() OVER (PARTITION BY ExpectID ORDER BY c) AS r, COUNT(*) OVER (PARTITION BY ExpectID) AS n FROM C)
    SELECT R.ExpectID, CAST(AVG(CAST(R.c AS decimal(9, 2))) AS int) AS UsualFilesPerDay, MAX(R.n) AS FileDaySamples,
           (SELECT C2.c FROM C C2 WHERE C2.ExpectID = R.ExpectID AND C2.ItemDate = @yday) AS FilesYesterday
    INTO #Files FROM R WHERE R.r IN ((R.n + 1) / 2, (R.n + 2) / 2) GROUP BY R.ExpectID;

    /* the last item and the last good one */
    SELECT X.ExpectID, LI.ReceivedAt AS LastAt, LI.ItemName AS LastName, LI.Result AS LastResult, LI.Detail AS LastDetail,
           LG.LastGoodAt, LG.LastGoodDay, LD.LatestDataDay, LA.LastNewDay
    INTO #Last
    FROM dbo.FeedExpectation X
    OUTER APPLY (SELECT TOP 1 I.ReceivedAt, I.ItemName, I.Result, I.Detail FROM dbo.FeedDeliveryItem I
                 WHERE I.ExpectID = X.ExpectID AND I.Result <> 'Early'
                 ORDER BY CASE WHEN I.ReceivedAt IS NULL THEN 1 ELSE 0 END, I.ReceivedAt DESC, I.ItemDate DESC) LI
    OUTER APPLY (SELECT MAX(G.ArrivalAt) AS LastGoodAt, MAX(G.ItemDate) AS LastGoodDay FROM #Good G WHERE G.ExpectID = X.ExpectID) LG
    OUTER APPLY (SELECT MAX(D.DataDay) AS LatestDataDay FROM #DataDay D WHERE D.ExpectID = X.ExpectID) LD
    OUTER APPLY (SELECT MAX(A.ArrDay) AS LastNewDay FROM #Arr A WHERE A.ExpectID = X.ExpectID) LA;

    /* verdicts */
    SELECT X.ExpectID, L.LatestDataDay, L.LastGoodAt, L.LastGoodDay,
           L.LastNewDay, DATEDIFF(day, L.LastNewDay, @today) AS DaysSinceLastGood,
           LG.UsualLagDays, ISNULL(LG.LagSamples, 0) AS LagSamples,
           BP.UsualMaxDaysBehind, ISNULL(BP.BehindSamples, 0) AS BehindSamples,
           GP.UsualMaxGapDays, ISNULL(GP.GapSamples, 0) AS GapSamples,
           F.UsualFilesPerDay, ISNULL(F.FilesYesterday, 0) AS FilesYesterday, ISNULL(F.FileDaySamples, 0) AS FileDaySamples,
           CAST(CASE WHEN L.LastResult = 'Failed' AND (L.LastGoodAt IS NULL OR L.LastGoodAt < L.LastAt) THEN 1 ELSE 0 END AS bit) AS LastFailed,
           CAST(CASE WHEN GP.GapSamples >= 4 AND DATEDIFF(day, L.LastNewDay, @today) > GP.UsualMaxGapDays + 1 THEN 1 ELSE 0 END AS bit) AS IsOverdue,
           CAST(CASE WHEN BP.BehindSamples >= 14 AND DATEDIFF(day, L.LatestDataDay, @today) > BP.UsualMaxDaysBehind + 1 THEN 1 ELSE 0 END AS bit) AS IsBehind,
           CAST(CASE WHEN F.FileDaySamples >= 7 AND F.UsualFilesPerDay >= 2 AND ISNULL(F.FilesYesterday, 0) * 2 < F.UsualFilesPerDay THEN 1 ELSE 0 END AS bit) AS IsShort,
           CAST(CASE WHEN ISNULL(GP.GapSamples, 0) < 4 AND ISNULL(BP.BehindSamples, 0) < 14 THEN 1 ELSE 0 END AS bit) AS IsLearning,
           L.LastAt, L.LastName, L.LastDetail
    INTO #V
    FROM dbo.FeedExpectation X
    JOIN #Last L ON L.ExpectID = X.ExpectID
    LEFT JOIN #Lag LG ON LG.ExpectID = X.ExpectID
    LEFT JOIN #BehindP BP ON BP.ExpectID = X.ExpectID
    LEFT JOIN #Gap GP ON GP.ExpectID = X.ExpectID
    LEFT JOIN #Files F ON F.ExpectID = X.ExpectID;

    /* yard hint for gate feeds that are Behind / Overdue: trucks at the yard (GPS) on the first missing day */
    SELECT V.ExpectID, H.HintDay, T.Trucks,
           CAST(CASE WHEN T.Trucks > 0
                     THEN N'. ' + CAST(T.Trucks AS nvarchar(10)) + N' truck(s) were at the yard on '
                          + LEFT(DATENAME(month, H.HintDay), 3) + N' ' + CAST(DAY(H.HintDay) AS nvarchar(2))
                          + N' (GPS), so a gate log should exist: check it was copied'
                     WHEN T.Trucks = 0
                     THEN N'. No trucks were at the yard on ' + LEFT(DATENAME(month, H.HintDay), 3) + N' '
                          + CAST(DAY(H.HintDay) AS nvarchar(2)) + N' (GPS), so there may be no gate log' END AS nvarchar(200)) AS HintText
    INTO #Hint
    FROM #V V
    JOIN dbo.FeedExpectation X ON X.ExpectID = V.ExpectID
    CROSS APPLY (SELECT TOP 1 Y.LocationLike
                 FROM dbo.FeedYardPlace Y
                 WHERE (X.Kind = 'Data' AND Y.Feed = X.Match)
                    OR (X.Kind = 'File' AND EXISTS (SELECT 1 FROM dbo.FeedFileCoverSource FS
                                                    WHERE FS.Active = 1 AND FS.TaskNumber = X.TaskNumber
                                                      AND FS.FileMatch = X.Match AND FS.Feed = Y.Feed))) YP
    CROSS APPLY (SELECT DATEADD(day, 1, V.LatestDataDay) AS HintDay) H
    CROSS APPLY (SELECT COUNT(DISTINCT P.VehicleNumber) AS Trucks FROM dbo.PSVehiclePosition P
                 WHERE P.PositionLocal >= CAST(H.HintDay AS datetime) AND P.PositionLocal < DATEADD(day, 1, CAST(H.HintDay AS datetime))
                   AND P.Location LIKE YP.LocationLike) T
    WHERE V.LastFailed = 0 AND (V.IsBehind = 1 OR V.IsOverdue = 1)
      AND H.HintDay < @today AND H.HintDay >= '20261104'           -- breadcrumbs with yard names from 2026-11-04
      AND OBJECT_ID('dbo.PSVehiclePosition', 'U') IS NOT NULL;

    BEGIN TRANSACTION;
    DELETE FROM dbo.FeedLastSeen;
    INSERT INTO dbo.FeedLastSeen (ExpectID, LatestDataDay, LastGoodAt, LastGoodDay, DaysSinceLastGood, UsualLagDays, LagSamples,
                                  UsualMaxDaysBehind, BehindSamples, UsualMaxGapDays, GapSamples, UsualFilesPerDay, FilesYesterday,
                                  FileDaySamples, LastFailed, Health, Reason, CalculatedAt)
    SELECT V.ExpectID, V.LatestDataDay, V.LastGoodAt, V.LastGoodDay, V.DaysSinceLastGood, V.UsualLagDays, V.LagSamples,
           V.UsualMaxDaysBehind, V.BehindSamples, V.UsualMaxGapDays, V.GapSamples, V.UsualFilesPerDay, V.FilesYesterday,
           V.FileDaySamples, V.LastFailed,
           CASE WHEN V.LastFailed = 1 THEN 'Failed'
                WHEN V.IsOverdue = 1 THEN 'Overdue'
                WHEN V.IsBehind = 1 OR V.IsShort = 1 THEN 'Behind'
                WHEN V.IsLearning = 1 THEN 'Learning'
                ELSE 'OK' END,
           LEFT(CASE WHEN V.LastFailed = 1
                     THEN N'The last file failed: ' + ISNULL(V.LastName, N'?') + N' (' + ISNULL(CONVERT(nvarchar(16), V.LastAt, 120), N'?') + N')'
                          + ISNULL(N': ' + V.LastDetail, N'')
                     WHEN V.IsOverdue = 1
                     THEN N'Nothing new since ' + LEFT(DATENAME(month, V.LastNewDay), 3) + N' ' + CAST(DAY(V.LastNewDay) AS nvarchar(2))
                          + N' (' + CAST(V.DaysSinceLastGood AS nvarchar(10)) + N' days); it normally comes at least every '
                          + CAST(V.UsualMaxGapDays AS nvarchar(10)) + CASE WHEN V.UsualMaxGapDays = 1 THEN N' day' ELSE N' days' END
                     WHEN V.IsBehind = 1
                     THEN N'Data reaches ' + LEFT(DATENAME(month, V.LatestDataDay), 3) + N' ' + CAST(DAY(V.LatestDataDay) AS nvarchar(2))
                          + N' (' + CAST(DATEDIFF(day, V.LatestDataDay, @today) AS nvarchar(10)) + N' days ago); it normally reaches '
                          + CASE WHEN V.UsualMaxDaysBehind <= 1 THEN N'yesterday'
                                 ELSE N'within ' + CAST(V.UsualMaxDaysBehind AS nvarchar(10)) + N' days of today' END
                     WHEN V.IsShort = 1
                     THEN N'Only ' + CAST(V.FilesYesterday AS nvarchar(10)) + N' file(s) on ' + LEFT(DATENAME(month, @yday), 3) + N' '
                          + CAST(DAY(@yday) AS nvarchar(2)) + N'; normally ' + CAST(V.UsualFilesPerDay AS nvarchar(10)) + N' a day'
                     WHEN V.IsLearning = 1
                     THEN N'Learning: ' + CAST(V.GapSamples + 1 AS nvarchar(10)) + N' delivery day(s) in the last 90 days, '
                          + N'not enough history to judge yet'
                     END + ISNULL(HN.HintText, N''), 400),
           @now
    FROM #V V
    LEFT JOIN #Hint HN ON HN.ExpectID = V.ExpectID;
    COMMIT TRANSACTION;
END
GO
