/*
    01_FeedDelivery.sql   (2026-12-01)   Run on CnySQL1 in DBA as an admin, after the data coverage and Data Health
    scripts. SQL Server 2008 / 2012. Safe to re-run (the register keeps your edits; see the seed at the end).

    Expected deliveries: what each feed should send, and what actually came in.

      dbo.FeedExpectation       the register: one row per expected file / report / feed
          Kind       File       a file an import logs (TaskExecutionLog FileName LIKE Match, for TaskNumber)
                     SGReport   a SpeedGauge report (SpeedGaugeReport; Match = 'type|frequency', e.g. 'summary|daily')
                     Coverage   a telematics feed by day (vDataCoverageSourceDay; Match = 'Unit: PS GPS')
                     Data       rows a source loaded, by the day they're about (dbo.vFeedDataDay; Match = 'Fuel: PetroPass').
                                For tasks that load several sources (Task 31: pumps, PetroPass, Yard Fuel sheet, invoices,
                                Stinson): each source gets its own row. The list of sources is dbo.vFeedDataSource.
          Frequency  Daily      every day
                     Weekdays   Monday to Friday
                     Weekly     once in each 7 days starting on WeekDay (0 Mon ... 6 Sun)
                     Monthly    once in each calendar month
                     Interval   at least once every IntervalDays (for files that come "about every two weeks")
          DueDays / DueTime  when it is late: slot day + DueDays at DueTime (Interval: last one + IntervalDays +
                     DueDays). E.g. SpeedGauge daily summary for day D: DueDays 1, DueTime 10:00.
          MinCount   files needed per slot (backups: 30 full backups a day)
          AllowEmpty an empty report / file still counts (SpeedGauge incidents on a quiet Sunday)
      dbo.FeedDeliveryItem      every file / report / feed-day received in the last 120 days, by expectation
      dbo.FeedDelivery          one row per expectation and slot (Interval: one row, the next one due):
          Status     Received / Late (after DueAt) / Waiting (not due yet) / Missing / Failed / Empty / Partial
                     (fewer than MinCount) / Not expected (feed retired that day, DataCoverageSourceSetting)
      dbo.usp_FeedDeliveryRefresh @Days = 35   rebuilds both (hourly job, script 02)
      dbo.vFeedDelivery         the slots with the feed's name, task, category
      dbo.vFeedDeliveryStatus   one row per expectation: latest status, last received, next due, last 7 / 30 days

    Days a file covers (2026-12-02): a gate log names its days (COONEY BELLEVILLE REPORT NOV_28TH_29TH.xlsx). Those
    days count as on file in dbo.vFeedDataDay even when no row carries the date (a quiet day with no Cooney truck):
    ItemRows 0, CoverFile = the file. Which files: dbo.FeedFileCoverSource (FileMatch -> Feed). Dates from the name:
    dbo.fnFileCoverDates.

    A DAY IS COMPLETE ONLY AFTER IT ENDS (2026-12-02, every feed): a data day counts only once a file that includes it
    was received after the day ended (rows loaded then, a file whose name names the day, or a FeedRun whose
    DataFrom..DataTo includes it). Rows from a file made during the day are kept but marked Early (not complete).

    VERDICTS: dbo.vFeedLastSeen (script 06) is the single "is this feed OK", learned from each feed's own history.
    The schedule columns of FeedExpectation (Frequency, DueDays, DueTime, MinCount ...) and FeedDelivery / vFeedDelivery /
    vFeedDeliveryStatus were retired, but count again since 2026-12-22: checks/data-health/sql/02_FeedOutstanding.sql makes a
    feed Overdue when it misses its schedule, whatever its history. Run that script again after this one.
    Data Health's DELIVERY_MISSING reads vFeedLastSeen (script 06).
    replaces FEED_DOWN, which fired at 05:30 on feeds that only arrive later in the morning (SpeedGauge).
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.FeedExpectation', 'U') IS NULL
    CREATE TABLE dbo.FeedExpectation (
        ExpectID        varchar(40)     NOT NULL CONSTRAINT PK_FeedExpectation PRIMARY KEY,
        FeedName        nvarchar(100)   NOT NULL,
        Category        varchar(20)     NOT NULL,       -- Import / Report / Telematics / Backup
        TaskNumber      int             NULL,
        Kind            varchar(10)     NOT NULL,       -- File / SGReport / Coverage / Data
        Match           nvarchar(200)   NOT NULL,       -- File: LIKE on UPPER(FileName); SGReport: type|frequency; Coverage: Kind: Source
        Frequency       varchar(10)     NOT NULL,       -- Daily / Weekdays / Weekly / Monthly / Interval
        WeekDay         tinyint         NULL,           -- Weekly: 0 Mon ... 6 Sun
        IntervalDays    int             NULL,           -- Interval
        DueDays         int             NOT NULL CONSTRAINT DF_FeedExpectation_DueDays DEFAULT 0,
        DueTime         char(5)         NOT NULL CONSTRAINT DF_FeedExpectation_DueTime DEFAULT '23:59',
        MinCount        int             NOT NULL CONSTRAINT DF_FeedExpectation_Min DEFAULT 1,
        AllowEmpty      bit             NOT NULL CONSTRAINT DF_FeedExpectation_Empty DEFAULT 0,
        Active          bit             NOT NULL CONSTRAINT DF_FeedExpectation_Active DEFAULT 1,
        StartDate       date            NULL,           -- no slot before this day
        Note            nvarchar(300)   NULL,
        UpdatedAt       datetime        NOT NULL CONSTRAINT DF_FeedExpectation_Upd DEFAULT GETDATE()
    );
GO
IF OBJECT_ID('dbo.FeedDeliveryItem', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FeedDeliveryItem (
        ExpectID        varchar(40)     NOT NULL,
        ItemDate        date            NOT NULL,       -- arrival day (files), report date, data day (coverage)
        ReceivedAt      datetime        NULL,           -- NULL for coverage feeds (data by day, no arrival time)
        ItemName        nvarchar(260)   NOT NULL,
        ItemRows        int             NULL,
        Result          varchar(12)     NOT NULL,       -- OK / Empty / Failed / NotExpected / Early (day not over when its data came)
        Detail          nvarchar(400)   NULL
    );
    CREATE INDEX IX_FeedDeliveryItem ON dbo.FeedDeliveryItem (ExpectID, ItemDate);
END
GO
-- 2026-12-02: the Brantford-only CompleteAfterDayEnd option is replaced by the universal rule: drop it if it was added
IF COL_LENGTH('dbo.FeedExpectation', 'CompleteAfterDayEnd') IS NOT NULL
BEGIN
    IF OBJECT_ID('dbo.DF_FeedExpectation_DayEnd', 'D') IS NOT NULL ALTER TABLE dbo.FeedExpectation DROP CONSTRAINT DF_FeedExpectation_DayEnd;
    ALTER TABLE dbo.FeedExpectation DROP COLUMN CompleteAfterDayEnd;
END
GO
-- when a day was first seen complete, for feeds that don't say when their data arrived (telematics coverage)
IF OBJECT_ID('dbo.FeedDaySeen', 'U') IS NULL
    CREATE TABLE dbo.FeedDaySeen (
        ExpectID    varchar(40) NOT NULL,
        ItemDate    date        NOT NULL,
        FirstSeenAt datetime    NULL,           -- NULL: already there the first time the refresh ran (arrival unknown)
        CONSTRAINT PK_FeedDaySeen PRIMARY KEY (ExpectID, ItemDate)
    );
GO
IF COL_LENGTH('dbo.FeedDeliveryItem', 'LoadLagDays') IS NULL
    ALTER TABLE dbo.FeedDeliveryItem ADD LoadLagDays int NULL;      -- days between the data day and when it loaded (catch-up loads)
GO
IF OBJECT_ID('dbo.FeedDelivery', 'U') IS NULL
    CREATE TABLE dbo.FeedDelivery (
        ExpectID        varchar(40)     NOT NULL,
        SlotDate        date            NOT NULL,       -- the day / week / month start (Interval: next one expected)
        SlotEnd         date            NOT NULL,
        DueAt           datetime        NOT NULL,
        Status          varchar(12)     NOT NULL,
        ReceivedAt      datetime        NULL,           -- first good item in the slot
        Items           int             NOT NULL,       -- good items in the slot
        ItemName        nvarchar(260)   NULL,           -- one of them (the first)
        Detail          nvarchar(400)   NULL,           -- failure message, or "nothing since ..." (Interval)
        RefreshedAt     datetime        NOT NULL,
        CONSTRAINT PK_FeedDelivery PRIMARY KEY (ExpectID, SlotDate)
    );
GO

/* ===== Days a file covers, from its name (2026-12-02) =========================
   dbo.fnFileCoverDates(@FileName, @Ref): one row per day named in the file name, for names like
       COONEY BELLEVILLE REPORT NOV_28TH_29TH.xlsx   -> 2026-11-28, 2026-11-29
       COONEY FINCH REPORT NOV_30TH_DEC_1ST.xlsx     -> 2026-11-30, 2026-12-01   (also NOV_30TH_1ST)
       ... SEP_16TH_17TH ...                         -> one day or a run of up to 7
   The year is @Ref's (the file's date), or the year before when that would put the first day more than 60 days after
   @Ref (a December file dropped in January). No month + day in the name: no rows.
   dbo.FeedFileCoverSource: which files' days count for which data feed (vFeedDataDay.Feed).                  */
IF OBJECT_ID('dbo.fnFileCoverDates', 'IF') IS NOT NULL DROP FUNCTION dbo.fnFileCoverDates;
GO
CREATE FUNCTION dbo.fnFileCoverDates (@FileName nvarchar(260), @Ref datetime)
RETURNS TABLE
AS
RETURN
SELECT DATEADD(day, K.k, D.FromDate) AS CoverDate, D.FromDate AS CoverFrom, D.ToDate AS CoverTo
FROM (SELECT TOP 1 M.MonNo, CHARINDEX(N'_' + M.Abbr + N'_', N'_' + N0.n) AS p, N0.n
      FROM (SELECT UPPER(REPLACE(REPLACE(REPLACE(ISNULL(@FileName, N''), N' ', N'_'), N'-', N'_'), N'.', N'_')) + N'_' AS n) N0
      CROSS JOIN (VALUES (1, N'JAN'), (2, N'FEB'), (3, N'MAR'), (4, N'APR'), (5, N'MAY'), (6, N'JUN'),
                         (7, N'JUL'), (8, N'AUG'), (9, N'SEP'), (10, N'OCT'), (11, N'NOV'), (12, N'DEC')) M (MonNo, Abbr)
      WHERE CHARINDEX(N'_' + M.Abbr + N'_', N'_' + N0.n) > 0
        AND SUBSTRING(N0.n, CHARINDEX(N'_' + M.Abbr + N'_', N'_' + N0.n) + 4, 1) LIKE N'[0-9]'
      ORDER BY 2) A
CROSS APPLY (SELECT SUBSTRING(A.n, A.p + 4, 60) AS s1) B                                   -- "28TH_29TH_XLSX_"
CROSS APPLY (SELECT LEFT(B.s1, PATINDEX(N'%[^0-9]%', B.s1) - 1) AS d1,
                    SUBSTRING(B.s1, CHARINDEX(N'_', B.s1) + 1, 60) AS r) C                 -- "28" / "29TH_XLSX_"
CROSS APPLY (SELECT M2.MonNo AS m2 FROM (VALUES (1, N'JAN'), (2, N'FEB'), (3, N'MAR'), (4, N'APR'), (5, N'MAY'), (6, N'JUN'),
                         (7, N'JUL'), (8, N'AUG'), (9, N'SEP'), (10, N'OCT'), (11, N'NOV'), (12, N'DEC')) M2 (MonNo, Abbr)
             WHERE LEFT(C.r, 4) = M2.Abbr + N'_'
             UNION ALL SELECT NULL) E0                                                     -- a second month (NOV_30TH_DEC_1ST)
CROSS APPLY (SELECT CASE WHEN E0.m2 IS NOT NULL THEN SUBSTRING(C.r, 5, 60) ELSE C.r END AS r2) E1
CROSS APPLY (SELECT LEFT(E1.r2, PATINDEX(N'%[^0-9]%', E1.r2) - 1) AS d2) E2
CROSS APPLY (SELECT CASE WHEN LEN(C.d1) BETWEEN 1 AND 2 THEN CAST(C.d1 AS int) END AS day1,
                    CASE WHEN LEN(E2.d2) BETWEEN 1 AND 2 THEN CAST(E2.d2 AS int) END AS day2) F
CROSS APPLY (SELECT YEAR(ISNULL(@Ref, GETDATE())) AS y0) G
CROSS APPLY (SELECT CAST(G.y0 * 10000 + A.MonNo * 100 + ISNULL(F.day1, 0) AS char(8)) AS t0,
                    CAST((G.y0 - 1) * 10000 + A.MonNo * 100 + ISNULL(F.day1, 0) AS char(8)) AS t1) H
CROSS APPLY (SELECT CASE WHEN ISDATE(H.t0) = 1 AND CAST(H.t0 AS datetime) <= DATEADD(day, 60, ISNULL(@Ref, GETDATE())) THEN CAST(H.t0 AS datetime)
                         WHEN ISDATE(H.t1) = 1 THEN CAST(H.t1 AS datetime) END AS FromDate) I
CROSS APPLY (SELECT CASE WHEN F.day2 IS NULL OR (E0.m2 IS NULL AND F.day2 = F.day1) THEN I.FromDate
                         ELSE (SELECT CASE WHEN ISDATE(X.t) = 1 THEN CAST(X.t AS datetime) END
                               FROM (SELECT CAST(YEAR(DATEADD(month, Mo.k, I.FromDate)) * 10000 + MONTH(DATEADD(month, Mo.k, I.FromDate)) * 100
                                                 + F.day2 AS char(8)) AS t
                                     FROM (SELECT CASE WHEN E0.m2 IS NOT NULL AND E0.m2 <> A.MonNo THEN 1      -- next month named
                                                       WHEN E0.m2 IS NULL AND F.day2 < F.day1 THEN 1           -- NOV_30TH_1ST
                                                       ELSE 0 END AS k) Mo) X) END AS ToDate) J
CROSS APPLY (SELECT CAST(I.FromDate AS date) AS FromDate, CAST(J.ToDate AS date) AS ToDate) D
CROSS APPLY (SELECT v.number AS k FROM master.dbo.spt_values v
             WHERE v.type = 'P' AND v.number BETWEEN 0 AND 6 AND v.number <= DATEDIFF(day, D.FromDate, D.ToDate)) K
WHERE F.day1 IS NOT NULL AND D.FromDate IS NOT NULL AND D.ToDate IS NOT NULL AND D.ToDate >= D.FromDate
  AND (E0.m2 IS NOT NULL OR NOT EXISTS (SELECT 1 FROM (VALUES (1, N'JAN'), (2, N'FEB'), (3, N'MAR'), (4, N'APR'), (5, N'MAY'), (6, N'JUN'),
                         (7, N'JUL'), (8, N'AUG'), (9, N'SEP'), (10, N'OCT'), (11, N'NOV'), (12, N'DEC')) M3 (MonNo, Abbr)
                                         WHERE LEFT(C.r, 4) = M3.Abbr + N'_'));            -- keep one row of E0 only
GO
IF OBJECT_ID('dbo.FeedFileCoverSource', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FeedFileCoverSource (
        FileMatch   nvarchar(200)   NOT NULL,       -- LIKE on UPPER(TaskExecutionLog.FileName)
        TaskNumber  int             NOT NULL,
        Feed        varchar(60)     NOT NULL,       -- vFeedDataDay.Feed the file's days count for
        Active      bit             NOT NULL CONSTRAINT DF_FeedFileCoverSource_Active DEFAULT 1,
        Note        nvarchar(200)   NULL,
        CONSTRAINT PK_FeedFileCoverSource PRIMARY KEY (FileMatch, TaskNumber)
    );
    INSERT INTO dbo.FeedFileCoverSource (FileMatch, TaskNumber, Feed, Note) VALUES
    (N'%BELLEVILLE%.XLSX', 7, 'Gate: BELLEVILLE', N'Two-day gate log, days in the name (NOV_28TH_29TH)'),
    (N'%FINCH%.XLSX',      7, 'Gate: TORONTO',    N'Two-day gate log, days in the name (NOV_29TH_30TH)');
END
-- Every import file -> the data feed it loads (2026-12-02). Used for: the days a file covers (from its name, or from
-- FeedRun DataFrom / DataTo), and a file feed's LatestDataDay in vFeedLastSeen. FileMatch = the file feed's Match.
DECLARE @M TABLE (FileMatch nvarchar(200), TaskNumber int, Feed varchar(60), Note nvarchar(200));
INSERT INTO @M VALUES
(N'%.CSV', 7, 'Gate: BRANTFORD', N'Card-reader CSV, several days up to when it is made (days from FeedRun)'),
(N'TAX[_]CDN[_]%', 3, 'Fuel tax grid', N'Monthly grid (data day = the month end)'),
(N'FUEL DETAILS %', 3, 'Fuel: CardFile', N'Monthly card file'),
(N'MAINC%.MDB', 31, 'Fuel: YardPump', NULL),
(N'REPORT%.PDF', 31, 'Fuel: PetroPass', NULL),
(N'INVENTORY%.PDF', 32, 'Tank: BRANTFORD', NULL),
(N'DELIVERY HISTORY%.PDF', 32, 'Tank delivery: BRANTFORD', NULL),
(N'DRIVER SUMMARY-ALL DRIVERS%', 14, 'PeopleNet driver summary', NULL),
(N'%CBS OWNER OPERATOR%', 23, 'Broker pay', NULL),
(N'%TANK DRI%.XLS%', 27, 'Driver pay: DRI', NULL),
(N'%TANK WEST%.XLS%', 27, 'Driver pay: WEST', NULL),
(N'TANK%.PDF', 27, 'Payroll journal', NULL),
(N'%AR%.PDF', 21, 'Service driver shifts: UNDER THE LEAF', NULL),
(N'%STMT.PDF', 31, 'Fuel: Stinson', N'Monthly card statement (days from FeedRun)'),
(N'%TRANSACTIONS%.XLSX', 31, 'Fuel: Esso', N'Esso card transactions, daily, about 5 weeks back (days from FeedRun)'),
(N'INVOICE %.PDF', 31, 'Fuel: Invoice', NULL);
INSERT INTO dbo.FeedFileCoverSource (FileMatch, TaskNumber, Feed, Note)
SELECT M.FileMatch, M.TaskNumber, M.Feed, M.Note FROM @M M
WHERE NOT EXISTS (SELECT 1 FROM dbo.FeedFileCoverSource S WHERE S.FileMatch = M.FileMatch AND S.TaskNumber = M.TaskNumber);
GO

/* ===== Data sources: rows loaded per source and day (Kind = Data) ============
   dbo.vFeedDataDay (Feed, DataDate, ItemRows, FirstLoadedAt) is BUILT here from the list below: a source is included
   only when its table and columns exist on this server, so one missing table can't break the view (the script prints
   which were included). DataDate = the day the data is ABOUT (purchase, delivery, gate event, pay period end ...),
   not the day it was loaded: a Monday load of the weekend's data marks Saturday and Sunday as covered, and
   FeedDeliveryItem.LoadLagDays shows how many days after the data day it came in.
   FirstLoadedAt = the first time rows for that day loaded (LoadedAt / Date_Log / ImportDateTime ... whichever exists).
   Add a source: one row in @Src, then re-run this script.                                                          */
IF OBJECT_ID('dbo.vFeedDataDay', 'V') IS NOT NULL DROP VIEW dbo.vFeedDataDay;
GO
DECLARE @Src TABLE (Ord int, FeedExpr nvarchar(300), Tbl sysname, DateExpr nvarchar(300), NeedCols nvarchar(300));
INSERT INTO @Src VALUES
( 1, N'''Fuel: '' + Source',                 'FuelTransaction',     N'TransDate',                               N'Source,TransDate'),
( 2, N'''Tank: '' + Site',                   'FuelTankInventory',   N'CAST(ReadingTime AS date)',               N'Site,ReadingTime'),
( 3, N'''Tank delivery: '' + Site',          'FuelTankDelivery',    N'CAST(StartTime AS date)',                 N'Site,StartTime'),
( 4, N'''Gate: '' + Gate_Location',          'GateData',            N'CAST(COALESCE(In_Date, Out_Date) AS date)', N'Gate_Location,In_Date,Out_Date'),
( 5, N'''PeopleNet driver summary''',        'PNetDriverData',      N'CAST(ReportDate AS date)',                N'ReportDate'),
( 6, N'''Fuel tax grid''',                   'FuelTaxData',         N'CAST(PeriodEndDate AS date)',             N'PeriodEndDate'),   -- the month end (2026-12-02)
( 7, N'''Driver pay: '' + Workbook',         'DriverPaySettlement', N'CAST(PayPeriodEnd AS date)',              N'Workbook,PayPeriodEnd'),
( 8, N'''Broker pay''',                      'BrokerPaySettlement', N'CAST(PayPeriodEnd AS date)',              N'PayPeriodEnd'),
( 9, N'''Service driver shifts: '' + Vendor', 'ServiceDriverShift', N'CAST(WorkDate AS date)',                  N'Vendor,WorkDate'),
(10, N'''Payroll journal''',                 'PayrollJournal',      N'CAST(PeriodEnd AS date)',                 N'PeriodEnd'),
(11, N'''Washes''',                          'WashLine',            N'CAST(WashDate AS date)',                  N'WashDate');

DECLARE @v nvarchar(max) = N'', @ord int, @fe nvarchar(300), @t sysname, @de nvarchar(300), @need nvarchar(300),
        @ok bit, @col nvarchar(100), @ld nvarchar(100), @msg nvarchar(400);
DECLARE c CURSOR LOCAL FAST_FORWARD FOR SELECT Ord, FeedExpr, Tbl, DateExpr, NeedCols FROM @Src ORDER BY Ord;
OPEN c; FETCH NEXT FROM c INTO @ord, @fe, @t, @de, @need;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @ok = CASE WHEN OBJECT_ID('dbo.' + @t, 'U') IS NOT NULL THEN 1 ELSE 0 END;
    SET @need = @need + N',';
    WHILE @ok = 1 AND CHARINDEX(N',', @need) > 0
    BEGIN
        SET @col = LTRIM(RTRIM(LEFT(@need, CHARINDEX(N',', @need) - 1)));
        SET @need = SUBSTRING(@need, CHARINDEX(N',', @need) + 1, 300);
        IF @col <> N'' AND COL_LENGTH('dbo.' + @t, @col) IS NULL SET @ok = 0;
    END
    IF @ok = 1
    BEGIN
        SET @ld = NULL;
        SELECT TOP 1 @ld = c2.name FROM sys.columns c2
        JOIN (VALUES (1, 'LoadedAt'), (2, 'Date_Log'), (3, 'ImportDateTime'), (4, 'ImportedAt'), (5, 'ImportDate'),
                     (6, 'CreatedAt'), (7, 'InsertedAt')) v (n, nm) ON v.nm = c2.name
        WHERE c2.object_id = OBJECT_ID('dbo.' + @t) ORDER BY v.n;
        SET @v = @v + CASE WHEN @v = N'' THEN N'' ELSE N'
UNION ALL
' END
            + N'SELECT CAST(' + @fe + N' AS varchar(60)) AS Feed, ' + @de + N' AS DataDate, COUNT(*) AS ItemRows, '
            + ISNULL(N'MIN(CAST(' + QUOTENAME(@ld) + N' AS datetime))', N'CAST(NULL AS datetime)') + N' AS FirstLoadedAt, '
            + ISNULL(N'MIN(CASE WHEN CAST(' + QUOTENAME(@ld) + N' AS datetime) >= DATEADD(day, 1, CAST(' + @de + N' AS datetime)) THEN CAST('
                     + QUOTENAME(@ld) + N' AS datetime) END)', N'CAST(NULL AS datetime)') + N' AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.' + QUOTENAME(@t) + N' WHERE ' + @de + N' IS NOT NULL AND (' + @fe + N') IS NOT NULL
GROUP BY ' + CASE WHEN CHARINDEX(N'+', @fe) > 0 THEN @fe + N', ' ELSE N'' END + @de;      -- a constant name can't be grouped on (Msg 164)
        PRINT 'Data source included: ' + @t + ISNULL(' (loaded time from ' + @ld + ')', ' (no load-time column)');
    END
    ELSE PRINT 'Data source skipped (table or column not here): ' + @t;
    FETCH NEXT FROM c INTO @ord, @fe, @t, @de, @need;
END
CLOSE c; DEALLOCATE c;
IF @v = N'' SET @v = N'SELECT CAST(NULL AS varchar(60)) AS Feed, CAST(NULL AS date) AS DataDate, 0 AS ItemRows, CAST(NULL AS datetime) AS FirstLoadedAt, CAST(NULL AS datetime) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile WHERE 1 = 0';
-- 2026-12-02: the days each file covers (FeedFileCoverSource + the per-file log), as 0-row days, so a day with no rows
-- in a file that covers it still counts (a quiet gate day). Days with rows keep their count; CoverFile names the file.
IF OBJECT_ID('dbo.TaskExecutionLog', 'U') IS NOT NULL AND COL_LENGTH('dbo.TaskExecutionLog', 'FileName') IS NOT NULL
   AND COL_LENGTH('dbo.TaskExecutionLog', 'FileDate') IS NOT NULL
BEGIN
    SET @v = @v + N'
UNION ALL
SELECT S.Feed, F.CoverDate, 0, MIN(L.LogDateTime),
       MIN(CASE WHEN L.LogDateTime >= DATEADD(day, 1, CAST(F.CoverDate AS datetime)) THEN L.LogDateTime END), MAX(CAST(L.FileName AS nvarchar(260)))
FROM dbo.FeedFileCoverSource S
JOIN dbo.TaskExecutionLog L ON L.TaskNumber = S.TaskNumber AND L.FileName IS NOT NULL AND UPPER(L.FileName) LIKE S.FileMatch
                           AND L.LogDateTime >= DATEADD(day, -400, GETDATE())
                           AND ISNULL(L.LogMessage, N'''') NOT LIKE N''Failed%'' AND ISNULL(L.LogMessage, N'''') NOT LIKE N''Not ours%''
CROSS APPLY dbo.fnFileCoverDates(L.FileName, COALESCE(L.FileDate, L.LogDateTime)) F
WHERE S.Active = 1
GROUP BY S.Feed, F.CoverDate';
    PRINT 'Days covered by files included (FeedFileCoverSource).';
END
-- 2026-12-02: the days a file holds, from FeedRun DataFrom / DataTo (the imports log them), so a day the file covers
-- counts even when the file added no new rows for it
IF OBJECT_ID('dbo.FeedRun', 'U') IS NOT NULL AND COL_LENGTH('dbo.FeedRun', 'DataFrom') IS NOT NULL
BEGIN
    SET @v = @v + N'
UNION ALL
SELECT S.Feed, DATEADD(day, K.number, R.DataFrom), 0, MIN(R.FinishedAt),
       MIN(CASE WHEN R.FinishedAt >= DATEADD(day, K.number + 1, CAST(R.DataFrom AS datetime)) THEN R.FinishedAt END), MAX(R.ItemName)
FROM dbo.FeedFileCoverSource S
JOIN dbo.FeedRun R ON R.TaskNumber = S.TaskNumber AND UPPER(R.ItemName) LIKE S.FileMatch AND R.Result NOT IN (''Failed'', ''NotOurs'')
                  AND R.DataFrom IS NOT NULL AND R.FinishedAt >= DATEADD(day, -400, GETDATE())
JOIN master.dbo.spt_values K ON K.type = ''P'' AND K.number BETWEEN 0 AND 400
                            AND K.number <= DATEDIFF(day, R.DataFrom, ISNULL(R.DataTo, R.DataFrom))
WHERE S.Active = 1
GROUP BY S.Feed, DATEADD(day, K.number, R.DataFrom)';
    PRINT 'Days held by logged files included (FeedRun DataFrom / DataTo).';
END
SET @v = N'CREATE VIEW dbo.vFeedDataDay
AS
SELECT Feed, DataDate, SUM(ItemRows) AS ItemRows, MIN(FirstLoadedAt) AS FirstLoadedAt,
       MIN(CompleteAt) AS CompleteAt,       -- first time a file including the day arrived after the day ended (NULL: not yet)
       MAX(CoverFile) AS CoverFile
FROM (
' + @v + N'
) U
GROUP BY Feed, DataDate;';
EXEC (@v);
GO
IF OBJECT_ID('dbo.vFeedDataSource', 'V') IS NOT NULL DROP VIEW dbo.vFeedDataSource;
GO
CREATE VIEW dbo.vFeedDataSource              -- the Match values Kind = Data can use (the Intranet's dropdown)
AS
SELECT Feed, MIN(DataDate) AS FirstDate, MAX(DataDate) AS LastDate, SUM(ItemRows) AS ItemRows, MAX(FirstLoadedAt) AS LastLoadedAt
FROM dbo.vFeedDataDay GROUP BY Feed;
GO

/* ===== Refresh ============================================================= */
IF OBJECT_ID('dbo.usp_FeedDeliveryRefresh', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FeedDeliveryRefresh;
GO
CREATE PROCEDURE dbo.usp_FeedDeliveryRefresh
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
        OPTION (MAXDOP 1);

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

/* ===== Views =============================================================== */
IF OBJECT_ID('dbo.vFeedDelivery', 'V') IS NOT NULL DROP VIEW dbo.vFeedDelivery;
GO
CREATE VIEW dbo.vFeedDelivery
AS
SELECT D.ExpectID, X.FeedName, X.Category, X.TaskNumber, T.Name AS TaskName, X.Kind, X.Frequency,
       D.SlotDate, D.SlotEnd, DATENAME(weekday, D.SlotDate) AS DayName, D.DueAt, D.Status, D.ReceivedAt, D.Items, D.ItemName, D.Detail,
       CASE WHEN D.ReceivedAt > D.DueAt THEN DATEDIFF(minute, D.DueAt, D.ReceivedAt) END AS MinutesLate,
       D.RefreshedAt
FROM dbo.FeedDelivery D
JOIN dbo.FeedExpectation X ON X.ExpectID = D.ExpectID
LEFT JOIN dbo.TaskHeader T ON T.taskNumber = X.TaskNumber;
GO
IF OBJECT_ID('dbo.vFeedDeliveryStatus', 'V') IS NOT NULL DROP VIEW dbo.vFeedDeliveryStatus;
GO
CREATE VIEW dbo.vFeedDeliveryStatus        -- one row per expectation
AS
SELECT X.ExpectID, X.FeedName, X.Category, X.TaskNumber, T.Name AS TaskName, X.Kind, X.Match, X.Frequency, X.WeekDay, X.IntervalDays,
       X.DueDays, X.DueTime, X.MinCount, X.AllowEmpty, X.Active, X.Note,
       L.SlotDate AS LatestSlot, L.Status AS LatestStatus, L.DueAt AS LatestDueAt,
       (SELECT MAX(I.ReceivedAt) FROM dbo.FeedDeliveryItem I WHERE I.ExpectID = X.ExpectID AND I.Result IN ('OK', 'Empty')) AS LastReceivedAt,
       (SELECT MAX(I.ItemDate) FROM dbo.FeedDeliveryItem I WHERE I.ExpectID = X.ExpectID AND I.Result IN ('OK', 'Empty')) AS LastItemDate,
       (SELECT MIN(D.DueAt) FROM dbo.FeedDelivery D WHERE D.ExpectID = X.ExpectID AND D.Status = 'Waiting') AS NextDueAt,
       W.Received7, W.Late7, W.Problems7, W.Received30, W.Late30, W.Problems30,
       CAST(CASE WHEN W.Slots30 > 0 THEN 100.0 * (W.Received30 + W.Late30) / W.Slots30 END AS decimal(5, 1)) AS OnFile30Pct
FROM dbo.FeedExpectation X
LEFT JOIN dbo.TaskHeader T ON T.taskNumber = X.TaskNumber
OUTER APPLY (SELECT TOP 1 D.SlotDate, D.Status, D.DueAt FROM dbo.FeedDelivery D
             WHERE D.ExpectID = X.ExpectID AND D.Status <> 'Waiting' ORDER BY D.SlotDate DESC) L
OUTER APPLY (SELECT SUM(CASE WHEN D.SlotDate >= DATEADD(day, -7, CAST(GETDATE() AS date)) AND D.Status = 'Received' THEN 1 ELSE 0 END) AS Received7,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -7, CAST(GETDATE() AS date)) AND D.Status = 'Late' THEN 1 ELSE 0 END) AS Late7,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -7, CAST(GETDATE() AS date)) AND D.Status IN ('Missing', 'Failed', 'Empty', 'Partial') THEN 1 ELSE 0 END) AS Problems7,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND D.Status = 'Received' THEN 1 ELSE 0 END) AS Received30,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND D.Status = 'Late' THEN 1 ELSE 0 END) AS Late30,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND D.Status IN ('Missing', 'Failed', 'Empty', 'Partial') THEN 1 ELSE 0 END) AS Problems30,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND D.Status NOT IN ('Waiting', 'Not expected') THEN 1 ELSE 0 END) AS Slots30
             FROM dbo.FeedDelivery D WHERE D.ExpectID = X.ExpectID AND X.Frequency <> 'Interval') W;
GO

/* ===== Seed (only rows not there yet: your edits to existing rows are kept) ====================================
   Times from the file log, 2026-10-01 .. 12-01. 0 Mon ... 6 Sun.                                                */
DECLARE @S TABLE (ExpectID varchar(40), FeedName nvarchar(100), Category varchar(20), TaskNumber int, Kind varchar(10),
                  Match nvarchar(200), Frequency varchar(10), WeekDay tinyint, IntervalDays int, DueDays int, DueTime char(5),
                  MinCount int, AllowEmpty bit, Active bit, StartDate date, Note nvarchar(300));
INSERT INTO @S VALUES
-- Gate (Task 7)
('GATE_BELLEVILLE', N'Gate log: Belleville', 'Import', 7, 'File', N'%BELLEVILLE%.XLSX', 'Daily', NULL, NULL, 0, '17:00', 1, 0, 1, '20261012',
 N'Daily XLSX from the gate (covers the day before and the day); seen 05:00 - 15:30.'),
('GATE_FINCH', N'Gate log: Finch (Toronto)', 'Import', 7, 'File', N'%FINCH%.XLSX', 'Daily', NULL, NULL, 0, '17:00', 1, 0, 1, '20261012',
 N'Daily XLSX from the gate; seen 05:00 - 15:30.'),
('GATE_BRANTFORD', N'Gate card reader: Brantford', 'Import', 7, 'File', N'%.CSV', 'Daily', NULL, NULL, 0, '17:00', 1, 0, 1, '20261201',
 N'Card-reader CSV, daily, same import as the Belleville / Finch logs (Rob 2026-12-01).'),
-- Fuel yard / tank (Tasks 31, 32)
('FUELYARD_PUMPS', N'Fuel yard pump database (MAINC.mdb)', 'Import', 31, 'File', N'MAINC%.MDB', 'Daily', NULL, NULL, 0, '12:00', 1, 0, 1, '20261124',
 N'Daily; seen 09:00 - 11:00.'),
('FUELYARD_REPORT', N'PetroPass report PDFs (Report#.pdf)', 'Import', 31, 'File', N'REPORT%.PDF', 'Weekdays', NULL, NULL, 0, '17:00', 1, 0, 1, '20261124',
 N'PetroPass Purchase Details (by card / by date), Odometer and Fuel Pricing reports; the type is read from the title. Seen 6 of 7 days (08:30 - 15:45).'),
('FUELYARD_STMT', N'Fuel yard supplier statement', 'Import', 31, 'File', N'%STMT.PDF', 'Interval', NULL, 35, 5, '17:00', 1, 0, 0, NULL,
 N'Only seen in the Nov 24 back-load. Turn on (Active = 1) once the cadence is known.'),
('FUELYARD_INVOICE', N'Fuel yard supplier invoices', 'Import', 31, 'File', N'INVOICE %.PDF', 'Interval', NULL, 14, 3, '17:00', 1, 0, 0, NULL,
 N'Only seen in the Nov 23 back-load. Turn on once the cadence is known.'),
('TANK_INVENTORY', N'Tank monitor: inventory PDF', 'Import', 32, 'File', N'INVENTORY%.PDF', 'Weekdays', NULL, NULL, 0, '11:00', 1, 0, 1, '20261126',
 N'Weekdays; seen 07:45 - 09:35.'),
('TANK_DELIVERY', N'Tank monitor: delivery history PDF', 'Import', 32, 'File', N'DELIVERY HISTORY%.PDF', 'Weekdays', NULL, NULL, 0, '11:00', 1, 0, 1, '20261126',
 N'Weekdays; seen 07:45 - 09:35.'),
-- Fuel data (Task 3), monthly
('FUEL_TAX', N'Fuel tax grid (TAX_CDN)', 'Import', 3, 'File', N'TAX[_]CDN[_]%', 'Monthly', NULL, NULL, 14, '17:00', 1, 0, 1, '20261001',
 N'Last month''s grid, by the 15th. September came Oct 9; October came Nov 30 (late).'),
('FUEL_DETAILS', N'Fuel card detail (Fuel Details)', 'Import', 3, 'File', N'FUEL DETAILS %', 'Monthly', NULL, NULL, 14, '17:00', 1, 0, 1, '20261001',
 N'Last month''s card file, by the 15th. September came Oct 9; October came Nov 30 (late).'),
('FUEL_DIST', N'Fuel distance (DIST_CDN)', 'Import', 3, 'File', N'DIST[_]CDN[_]%', 'Monthly', NULL, NULL, 14, '17:00', 1, 0, 0, '20261201',
 N'First seen Nov 30, and it failed. Turn on if it is expected every month.'),
('FUEL_CDN', N'Fuel purchases (FUEL_CDN)', 'Import', 3, 'File', N'FUEL[_]CDN[_]%', 'Monthly', NULL, NULL, 14, '17:00', 1, 0, 0, '20261201',
 N'First seen Nov 30, and it failed. Turn on if it is expected every month.'),
-- Data actually loaded, per source (Kind = Data: rows dated that day, dbo.vFeedDataDay)
('DATA_PETROPASS', N'Fuel data: PetroPass purchases', 'Import', 31, 'Data', N'Fuel: PetroPass', 'Interval', NULL, 2, 1, '12:00', 1, 0, 1, NULL,
 N'Purchases dated in the last 2 days (yesterday''s arrive the next morning); a quiet weekend may need 3.'),
('DATA_YARDPUMP', N'Fuel data: yard pump fills', 'Import', 31, 'Data', N'Fuel: YardPump', 'Interval', NULL, 2, 1, '12:00', 1, 0, 1, NULL,
 N'Pump fills dated in the last 2 days.'),
('DATA_YARDSHEET', N'Fuel data: Yard Fuel sheet deliveries', 'Import', 31, 'Data', N'Fuel: YardSheet', 'Interval', NULL, 14, 3, '17:00', 1, 0, 1, NULL,
 N'Bulk deliveries from the weekly Yard Fuel workbook.'),
('DATA_INVOICE', N'Fuel data: bulk fuel invoices', 'Import', 31, 'Data', N'Fuel: Invoice', 'Interval', NULL, 21, 5, '17:00', 1, 0, 1, NULL,
 N'Durham / Stinson bulk invoices, by invoice date.'),
('ESSO_TRANSACTIONS', N'Esso card transactions (Transactions.xlsx)', 'Import', 31, 'File', N'%TRANSACTIONS%.XLSX', 'Daily', NULL, NULL, 0, '17:00', 1, 0, 1, '20261206',
 N'Esso transaction export, dropped daily (2026-12-06); each covers about 5 weeks.'),
('FUEL_CARD_LISTS', N'Fuel card lists (Active / In-Active Cards)', 'Import', 31, 'File', N'%ACTIVE%CARDS%.XLSX', 'Weekly', 0, NULL, 0, '17:00', 1, 0, 1, '20261206',
 N'Weekly downloads of the Esso active and inactive card lists (2026-12-06).'),
('DATA_ESSO', N'Fuel data: Esso card purchases', 'Import', 31, 'Data', N'Fuel: Esso', 'Daily', NULL, NULL, 1, '17:00', 1, 0, 1, '20261206',
 N'Esso purchases by day (from the daily Transactions.xlsx).'),
('DATA_STINSON', N'Fuel data: Stinson card statement', 'Import', 31, 'Data', N'Fuel: Stinson', 'Monthly', NULL, NULL, 45, '17:00', 1, 0, 1, '20261001',
 N'A month''s card purchases, on the statement that comes the next month: by the 15th of the month after.'),
('DATA_CARDFILE', N'Fuel data: monthly card file (Fuel Details)', 'Import', 3, 'Data', N'Fuel: CardFile', 'Monthly', NULL, NULL, 45, '17:00', 1, 0, 1, '20261001',
 N'A month''s card file rows, by the 15th of the month after.'),
('DATA_TANK_BELLEVILLE', N'Tank monitor readings: Belleville', 'Import', 32, 'Data', N'Tank: BELLEVILLE', 'Interval', NULL, 3, 1, '12:00', 1, 0, 0, NULL,
 N'Turn on once the Site names in FuelTankInventory are confirmed (SELECT * FROM dbo.vFeedDataSource).'),
('DATA_GATE_BELLEVILLE', N'Gate data: Belleville', 'Import', 7, 'Data', N'Gate: BELLEVILLE', 'Daily', NULL, NULL, 1, '17:00', 1, 0, 1, '20261201',
 N'Gate events dated day D (the file for D comes the next morning).'),
('DATA_DRIVER_SUMMARY', N'Driver data: PeopleNet driver summary', 'Import', 14, 'Data', N'PeopleNet driver summary', 'Interval', NULL, 7, 2, '12:00', 1, 0, 1, NULL,
 N'By report date: a CSV holding several weeks marks each of them.'),
('DATA_FUEL_TAX', N'Fuel data: fuel tax grid', 'Import', 3, 'Data', N'Fuel tax grid', 'Monthly', NULL, NULL, 45, '17:00', 1, 0, 1, '20261001',
 N'A month''s grid rows, by the 15th of the month after.'),
('DATA_BROKER_PAY', N'Pay data: broker settlements', 'Import', 23, 'Data', N'Broker pay', 'Interval', NULL, 16, 4, '17:00', 1, 0, 1, NULL,
 N'By pay period end.'),
('DATA_GATE_TORONTO', N'Gate data: Finch (Toronto)', 'Import', 7, 'Data', N'Gate: TORONTO', 'Daily', NULL, NULL, 1, '17:00', 1, 0, 1, '20261201', NULL),
('DATA_GATE_BRANTFORD', N'Gate data: Brantford (card reader)', 'Import', 7, 'Data', N'Gate: BRANTFORD', 'Daily', NULL, NULL, 1, '17:00', 1, 0, 1, '20261201', NULL),
-- Drivers / pay (Tasks 14, 21, 23, 27)
('DRIVER_SUMMARY', N'PeopleNet driver summary CSV', 'Import', 14, 'File', N'DRIVER SUMMARY-ALL DRIVERS%', 'Interval', NULL, 7, 2, '12:00', 1, 0, 1, NULL,
 N'Several a week.'),
('SERVICE_DRIVER_INV', N'Driver service invoices', 'Import', 21, 'File', N'%AR%.PDF', 'Interval', NULL, 35, 5, '17:00', 1, 0, 1, NULL,
 N'Seen Oct 16, Oct 27, Nov 25.'),
('BROKER_PAY', N'Broker (owner-operator) pay workbook', 'Import', 23, 'File', N'%CBS OWNER OPERATOR%', 'Interval', NULL, 16, 4, '17:00', 1, 0, 1, NULL,
 N'Twice a month (pay period end in the name).'),
('DRIVER_PAY_DRI', N'Driver pay workbook: Tank DRI', 'Import', 27, 'File', N'%TANK DRI%.XLS%', 'Interval', NULL, 14, 3, '17:00', 1, 0, 1, NULL,
 N'Every two weeks.'),
('DRIVER_PAY_WEST', N'Driver pay workbook: Tank West', 'Import', 27, 'File', N'%TANK WEST%.XLS%', 'Interval', NULL, 14, 3, '17:00', 1, 0, 1, NULL,
 N'Every two weeks.'),
('DRIVER_PAY_PDF', N'Driver pay register PDF', 'Import', 27, 'File', N'TANK%.PDF', 'Interval', NULL, 14, 3, '17:00', 1, 0, 1, NULL,
 N'Every two weeks.'),
-- SpeedGauge (Task 29): yesterday's reports arrive the next morning
('SG_SUMMARY_DAILY', N'SpeedGauge daily vehicle summary', 'Report', 29, 'SGReport', N'summary|daily', 'Daily', NULL, NULL, 1, '10:00', 1, 1, 1, NULL,
 N'For day D, by D+1 10:00 (arrived 08:00 - 08:30 before the loader fix of 2026-12-01).'),
('SG_INCIDENT_DAILY', N'SpeedGauge daily incidents', 'Report', 29, 'SGReport', N'driver-incident|daily', 'Daily', NULL, NULL, 1, '10:00', 1, 1, 1, NULL,
 N'Empty on a quiet day is fine.'),
('SG_TREND_DAILY', N'SpeedGauge daily driver trend', 'Report', 29, 'SGReport', N'driver-trend|daily', 'Daily', NULL, NULL, 1, '10:00', 1, 1, 1, NULL, NULL),
('SG_SUMMARY_WEEKLY', N'SpeedGauge weekly vehicle summary', 'Report', 29, 'SGReport', N'summary|weekly', 'Weekly', 5, NULL, 1, '18:00', 1, 0, 1, NULL,
 N'Week ending Saturday, by Sunday 18:00 (arrived ~14:15).'),
('SG_TREND_WEEKLY', N'SpeedGauge weekly driver trend', 'Report', 29, 'SGReport', N'driver-trend|weekly', 'Weekly', 5, NULL, 1, '18:00', 1, 0, 1, NULL, NULL),
-- Telematics by day (data coverage, 05:20 refresh): day D by D+1 07:00
('TEL_TMW_LEGS', N'TMW legs', 'Telematics', 22, 'Coverage', N'Unit: TMW legs', 'Daily', NULL, NULL, 1, '07:00', 1, 0, 1, NULL, NULL),
('TEL_PS_GPS', N'Platform Science GPS', 'Telematics', 19, 'Coverage', N'Unit: PS GPS', 'Daily', NULL, NULL, 1, '07:00', 1, 0, 1, NULL, NULL),
('TEL_PS_DUTY', N'Platform Science duty status', 'Telematics', 19, 'Coverage', N'Unit: Duty status', 'Daily', NULL, NULL, 1, '07:00', 1, 0, 1, NULL, NULL),
('TEL_PS_INSPECTION', N'Platform Science inspections', 'Telematics', 19, 'Coverage', N'Unit: Inspection', 'Daily', NULL, NULL, 1, '07:00', 1, 0, 1, NULL, NULL),
('TEL_PS_DAILYTIME', N'Platform Science daily time', 'Telematics', 19, 'Coverage', N'Driver: Daily time', 'Daily', NULL, NULL, 1, '07:00', 1, 0, 1, NULL, NULL),
('TEL_PERFORMX', N'PeopleNet PerformX', 'Telematics', 30, 'Coverage', N'Unit: PerformX', 'Daily', NULL, NULL, 1, '07:00', 1, 0, 1, NULL, NULL),
-- Backups (Tasks 4, 5, 18)
('BACKUP_DEGAMA', N'Degama daily backup (3 databases)', 'Backup', 4, 'File', N'%.DB.BACKUP', 'Daily', NULL, NULL, 0, '07:00', 3, 0, 1, '20261003',
 N'TEMP-DB, ICFDB, DTMS; seen 05:16 - 05:20.'),
('BACKUP_SQL_FULL', N'SQL full backups (.bak)', 'Backup', 18, 'File', N'%.BAK', 'Daily', NULL, NULL, 0, '09:00', 30, 0, 1, '20261007',
 N'30 files a day; logged 04:00 - 08:16.'),
('BACKUP_SQL_LOG', N'SQL log backups (.trn)', 'Backup', 18, 'File', N'%.TRN', 'Daily', NULL, NULL, 0, '09:00', 400, 0, 1, '20261007',
 N'20 databases, about 470 files a day (hourly); under 400 = some hours missed.'),
('BACKUP_CLARITY_HCL', N'Clarity backup: HCL', 'Backup', 5, 'File', N'BACKUP OF HCL %', 'Interval', NULL, 14, 2, '07:00', 1, 0, 1, NULL, N'Every two weeks.'),
('BACKUP_CLARITY_OFFICE', N'Clarity backup: CBS Office', 'Backup', 5, 'File', N'BACKUP OF CBS OFFICE %', 'Interval', NULL, 14, 2, '07:00', 1, 0, 1, NULL, N'Every two weeks.'),
('BACKUP_CLARITY_DRIVERS', N'Clarity backup: CBS Drivers', 'Backup', 5, 'File', N'BACKUP OF CBS DRIVERS %', 'Interval', NULL, 14, 2, '07:00', 1, 0, 1, NULL, N'Every two weeks.'),
('BACKUP_CLARITY_TRANSIT', N'Clarity backup: Transit', 'Backup', 5, 'File', N'BACKUP OF TRANSIT %', 'Interval', NULL, 14, 3, '07:00', 1, 0, 1, NULL, N'Irregular, at most two weeks apart.'),
('BACKUP_CLARITY_VEXIS', N'Clarity backup: Vexis', 'Backup', 5, 'File', N'BACKUP OF VEXIS %', 'Interval', NULL, 14, 3, '07:00', 1, 0, 1, NULL, N'Irregular, at most two weeks apart.');

-- the PetroPass file row was first named "Fuel yard REPORT PDF": rename it if it still has that name
UPDATE X SET FeedName = S.FeedName, Note = S.Note, UpdatedAt = GETDATE()
FROM dbo.FeedExpectation X JOIN @S S ON S.ExpectID = X.ExpectID
WHERE X.ExpectID = 'FUELYARD_REPORT' AND X.FeedName = N'Fuel yard REPORT PDF';

INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                 MinCount, AllowEmpty, Active, StartDate, Note)
SELECT S.ExpectID, S.FeedName, S.Category, S.TaskNumber, S.Kind, S.Match, S.Frequency, S.WeekDay, S.IntervalDays, S.DueDays, S.DueTime,
       S.MinCount, S.AllowEmpty, S.Active, S.StartDate, S.Note
FROM @S S WHERE NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation X WHERE X.ExpectID = S.ExpectID)
  AND (S.Kind <> 'Data' OR EXISTS (SELECT 1 FROM dbo.vFeedDataDay D WHERE D.Feed = S.Match));   -- data sources this server has
GO

/* Data Health: DELIVERY_MISSING is set up by script 06 (it reads vFeedLastSeen). */

/* ===== Grants ============================================================== */
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.FeedExpectation TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.FeedDelivery TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.FeedDeliveryItem TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.vFeedDelivery TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFeedDeliveryStatus TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFeedDataSource TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.vFeedDataDay TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.FeedFileCoverSource TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

/* ===== First run and a look ================================================ */
EXEC dbo.usp_FeedDeliveryRefresh;
GO
-- days not complete yet (data from a file made before the day ended)
SELECT ExpectID, ItemDate, ItemRows, Detail FROM dbo.FeedDeliveryItem WHERE Result = 'Early' ORDER BY ExpectID, ItemDate;
-- data sources available for Kind = Data (Match values)
SELECT * FROM dbo.vFeedDataSource ORDER BY Feed;
-- SpeedGauge Nov 30: Received (landed 2026-12-01 08:30, due 10:00), not "feed down"
SELECT FeedName, SlotDate, Status, DueAt, ReceivedAt FROM dbo.vFeedDelivery WHERE ExpectID = 'SG_SUMMARY_DAILY' AND SlotDate >= '20261127' ORDER BY SlotDate;
GO
