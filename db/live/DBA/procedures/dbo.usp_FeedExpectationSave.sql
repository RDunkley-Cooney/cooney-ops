CREATE PROCEDURE dbo.usp_FeedExpectationSave
    @ExpectID       varchar(40),
    @FeedName       nvarchar(100),
    @Category       varchar(20),                -- Import / Report / Telematics / Backup
    @TaskNumber     int             = NULL,
    @Kind           varchar(10),                -- File / SGReport / Coverage / Data
    @Match          nvarchar(200),
    @Frequency      varchar(10),                -- Daily / Weekdays / Weekly / Monthly / Interval
    @WeekDay        tinyint         = NULL,     -- Weekly: 0 Mon ... 6 Sun
    @IntervalDays   int             = NULL,     -- Interval
    @DueDays        int             = 0,
    @DueTime        char(5)         = '23:59',  -- HH:MM, 24-hour
    @MinCount       int             = 1,
    @AllowEmpty     bit             = 0,
    @Active         bit             = 1,
    @StartDate      date            = NULL,
    @Note           nvarchar(300)   = NULL,
    @UpdatedBy      nvarchar(100)   = NULL,     -- the Intranet user
    @Refresh        bit             = 1         -- rebuild dbo.FeedDelivery right away (a few seconds); Data Health at :15
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @err nvarchar(400) = NULL, @before nvarchar(1000), @after nvarchar(1000);

    SET @ExpectID  = UPPER(LTRIM(RTRIM(@ExpectID)));
    SET @Frequency = LTRIM(RTRIM(@Frequency));
    SET @Kind      = LTRIM(RTRIM(@Kind));
    SET @Match     = LTRIM(RTRIM(@Match));
    IF @Kind = 'File' SET @Match = UPPER(@Match);        -- file names are matched upper-case

    -- checks (the first problem found is returned as the error message)
    IF @ExpectID IS NULL OR @ExpectID = '' OR @ExpectID LIKE '%[^A-Z0-9_]%'
        SET @err = N'ID: letters, digits and _ only (e.g. GATE_BRANTFORD).';
    ELSE IF NULLIF(LTRIM(RTRIM(@FeedName)), N'') IS NULL       SET @err = N'Feed name is required.';
    ELSE IF @Category NOT IN ('Import', 'Report', 'Telematics', 'Backup') SET @err = N'Category: Import, Report, Telematics or Backup.';
    ELSE IF @Kind NOT IN ('File', 'SGReport', 'Coverage', 'Data') SET @err = N'Kind: File, SGReport, Coverage or Data.';
    ELSE IF NULLIF(@Match, N'') IS NULL                        SET @err = N'Match is required.';
    ELSE IF @Kind = 'File' AND @TaskNumber IS NULL             SET @err = N'A File expectation needs the task number of the import that logs the file.';
    ELSE IF @Kind = 'File' AND @TaskNumber IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.TaskHeader WHERE taskNumber = @TaskNumber)
                                                               SET @err = N'Task ' + CAST(@TaskNumber AS nvarchar(10)) + N' is not in TaskHeader.';
    ELSE IF @Kind = 'SGReport' AND @Match NOT LIKE '%_|_%'     SET @err = N'SpeedGauge match is type|frequency, e.g. summary|daily.';
    ELSE IF @Kind = 'Coverage' AND @Match NOT LIKE 'Unit: %' AND @Match NOT LIKE 'Driver: %' AND @Match NOT LIKE 'Trailer: %'
                                                               SET @err = N'Coverage match is Kind: Source, e.g. Unit: PS GPS.';
    ELSE IF @Kind = 'Data' AND NOT EXISTS (SELECT 1 FROM dbo.vFeedDataSource WHERE Feed = @Match)
                                                               SET @err = N'Data match must be one of the sources in the list (e.g. Fuel: PetroPass).';
    ELSE IF @Frequency NOT IN ('Daily', 'Weekdays', 'Weekly', 'Monthly', 'Interval')
                                                               SET @err = N'Frequency: Daily, Weekdays, Weekly, Monthly or Interval.';
    ELSE IF @Frequency = 'Weekly' AND (@WeekDay IS NULL OR @WeekDay > 6) SET @err = N'Weekly needs a week day: 0 Mon ... 6 Sun.';
    ELSE IF @Frequency = 'Interval' AND (@IntervalDays IS NULL OR @IntervalDays < 1 OR @IntervalDays > 366)
                                                               SET @err = N'Interval needs "every n days" (1 - 366).';
    ELSE IF @DueDays IS NULL OR @DueDays < 0 OR @DueDays > 60  SET @err = N'Due days: 0 - 60.';
    ELSE IF @DueTime IS NULL OR @DueTime NOT LIKE '[0-2][0-9]:[0-5][0-9]' OR CAST(LEFT(@DueTime, 2) AS int) > 23
                                                               SET @err = N'Due time: HH:MM, 24-hour (e.g. 17:00).';
    ELSE IF @MinCount IS NULL OR @MinCount < 1                 SET @err = N'Minimum count: 1 or more.';
    IF @err IS NOT NULL
    BEGIN
        RAISERROR(@err, 16, 1);
        RETURN;
    END
    IF @Frequency <> 'Weekly'   SET @WeekDay = NULL;
    IF @Frequency <> 'Interval' SET @IntervalDays = NULL;

    SELECT @before = N'Name=' + FeedName + N'; Cat=' + Category + N'; Task=' + ISNULL(CAST(TaskNumber AS nvarchar(10)), N'-')
                   + N'; Kind=' + Kind + N'; Match=' + Match + N'; Freq=' + Frequency
                   + ISNULL(N'; WeekDay=' + CAST(WeekDay AS nvarchar(3)), N'') + ISNULL(N'; Every=' + CAST(IntervalDays AS nvarchar(5)), N'')
                   + N'; Due=+' + CAST(DueDays AS nvarchar(5)) + N'd ' + DueTime + N'; Min=' + CAST(MinCount AS nvarchar(10))
                   + N'; Empty=' + CAST(AllowEmpty AS nvarchar(1)) + N'; Active=' + CAST(Active AS nvarchar(1))
                   + ISNULL(N'; Start=' + CONVERT(nvarchar(10), StartDate, 120), N'') + ISNULL(N'; Note=' + Note, N'')
    FROM dbo.FeedExpectation WHERE ExpectID = @ExpectID;

    SET @after = N'Name=' + @FeedName + N'; Cat=' + @Category + N'; Task=' + ISNULL(CAST(@TaskNumber AS nvarchar(10)), N'-')
               + N'; Kind=' + @Kind + N'; Match=' + @Match + N'; Freq=' + @Frequency
               + ISNULL(N'; WeekDay=' + CAST(@WeekDay AS nvarchar(3)), N'') + ISNULL(N'; Every=' + CAST(@IntervalDays AS nvarchar(5)), N'')
               + N'; Due=+' + CAST(@DueDays AS nvarchar(5)) + N'd ' + @DueTime + N'; Min=' + CAST(@MinCount AS nvarchar(10))
               + N'; Empty=' + CAST(@AllowEmpty AS nvarchar(1)) + N'; Active=' + CAST(@Active AS nvarchar(1))
               + ISNULL(N'; Start=' + CONVERT(nvarchar(10), @StartDate, 120), N'') + ISNULL(N'; Note=' + NULLIF(LTRIM(RTRIM(@Note)), N''), N'');

    BEGIN TRANSACTION;
    IF @before IS NULL
        INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays,
                                         DueTime, MinCount, AllowEmpty, Active, StartDate, Note, UpdatedAt, UpdatedBy)
        VALUES (@ExpectID, LTRIM(RTRIM(@FeedName)), @Category, @TaskNumber, @Kind, @Match, @Frequency, @WeekDay, @IntervalDays, @DueDays,
                @DueTime, @MinCount, ISNULL(@AllowEmpty, 0), ISNULL(@Active, 1), @StartDate, NULLIF(LTRIM(RTRIM(@Note)), N''), GETDATE(), @UpdatedBy);
    ELSE
        UPDATE dbo.FeedExpectation
        SET FeedName = LTRIM(RTRIM(@FeedName)), Category = @Category, TaskNumber = @TaskNumber, Kind = @Kind, Match = @Match,
            Frequency = @Frequency, WeekDay = @WeekDay, IntervalDays = @IntervalDays, DueDays = @DueDays, DueTime = @DueTime,
            MinCount = @MinCount, AllowEmpty = ISNULL(@AllowEmpty, 0), Active = ISNULL(@Active, 1), StartDate = @StartDate,
            Note = NULLIF(LTRIM(RTRIM(@Note)), N''), UpdatedAt = GETDATE(), UpdatedBy = @UpdatedBy
        WHERE ExpectID = @ExpectID;
    IF @before IS NULL OR @before <> @after
        INSERT INTO dbo.FeedExpectationLog (ChangedBy, ExpectID, Action, Before, After)
        VALUES (@UpdatedBy, @ExpectID, CASE WHEN @before IS NULL THEN 'Added' ELSE 'Changed' END, @before, @after);
    COMMIT TRANSACTION;

    IF @Refresh = 1
    BEGIN       -- its summary result set is swallowed, so the page gets one result set: the saved row
        CREATE TABLE #R (Status varchar(12) NULL, Slots int NULL);
        INSERT INTO #R (Status, Slots) EXEC dbo.usp_FeedDeliveryRefresh;
        -- the Data Health list follows at the hourly job (:15)
    END

    SELECT * FROM dbo.vFeedDeliveryStatus WHERE ExpectID = @ExpectID;   -- the saved row, with its new status
END
GO
