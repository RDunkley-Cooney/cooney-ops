CREATE PROCEDURE dbo.usp_DataCoverageRefresh
    @Days int = 14              -- days back from today (today included); nightly 14, first run 120
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @From date, @To date, @s datetime, @e datetime, @sql nvarchar(max), @n int, @err nvarchar(400);
    IF @Days IS NULL OR @Days < 1 SET @Days = 14;
    SET @To   = CAST(GETDATE() AS date);
    SET @From = DATEADD(day, 1 - @Days, @To);
    SET @s = CAST(@From AS datetime);
    SET @e = DATEADD(day, 1, CAST(@To AS datetime));

    -- one row per source hit; K = unit or driver, O = the other side (driver for a unit row, unit for a driver row)
    CREATE TABLE #E (Kind char(1) COLLATE DATABASE_DEFAULT NOT NULL, K varchar(30) COLLATE DATABASE_DEFAULT NOT NULL,
                     CovDate date NOT NULL, Src varchar(14) COLLATE DATABASE_DEFAULT NOT NULL,
                     Moved bit NULL, O varchar(30) COLLATE DATABASE_DEFAULT NULL);
    CREATE TABLE #Src (Kind varchar(7) COLLATE DATABASE_DEFAULT NOT NULL, Src varchar(14) COLLATE DATABASE_DEFAULT NOT NULL,
                       Label varchar(60) NOT NULL, FromTable varchar(60) NOT NULL, Expected bit NOT NULL,
                       Available bit NOT NULL, Message nvarchar(400) NULL);
    CREATE TABLE #Day (d date NOT NULL PRIMARY KEY);
    INSERT INTO #Day (d)
    SELECT DATEADD(day, v.number, @From) FROM master.dbo.spt_values v
    WHERE v.type = 'P' AND v.number < @Days;

    /* ---- Legs (TMW) ---- */
    IF OBJECT_ID('dbo.OrderLegs', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT 'U', UPPER(LTRIM(RTRIM(L.[Tractor]))), D.d, 'Legs', UPPER(LTRIM(RTRIM(L.[Driver ID])))
            FROM dbo.OrderLegs L
            JOIN #Day D ON D.d >= CAST(L.[Leg Start] AS date) AND D.d <= CAST(ISNULL(L.[Leg End], L.[Leg Start]) AS date)
            WHERE L.[Leg Start] < @e AND ISNULL(L.[Leg End], L.[Leg Start]) >= @s
              AND L.[Status] IN ('STD', 'CMP') AND L.[In Yard] = 0
              AND DATEDIFF(day, L.[Leg Start], ISNULL(L.[Leg End], L.[Leg Start])) <= 14
              AND NULLIF(LTRIM(RTRIM(L.[Tractor])), '') IS NOT NULL;
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT 'D', UPPER(LTRIM(RTRIM(L.[Driver ID]))), D.d, 'Legs', UPPER(LTRIM(RTRIM(L.[Tractor])))
            FROM dbo.OrderLegs L
            JOIN #Day D ON D.d >= CAST(L.[Leg Start] AS date) AND D.d <= CAST(ISNULL(L.[Leg End], L.[Leg Start]) AS date)
            WHERE L.[Leg Start] < @e AND ISNULL(L.[Leg End], L.[Leg Start]) >= @s
              AND L.[Status] IN ('STD', 'CMP') AND L.[In Yard] = 0
              AND DATEDIFF(day, L.[Leg Start], ISNULL(L.[Leg End], L.[Leg Start])) <= 14
              AND NULLIF(LTRIM(RTRIM(L.[Driver ID])), '') IS NOT NULL;
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT 'T', UPPER(LTRIM(RTRIM(L.[Trailer]))), D.d, 'Legs', UPPER(LTRIM(RTRIM(L.[Tractor])))
            FROM dbo.OrderLegs L
            JOIN #Day D ON D.d >= CAST(L.[Leg Start] AS date) AND D.d <= CAST(ISNULL(L.[Leg End], L.[Leg Start]) AS date)
            WHERE L.[Leg Start] < @e AND ISNULL(L.[Leg End], L.[Leg Start]) >= @s
              AND L.[Status] IN ('STD', 'CMP') AND L.[In Yard] = 0
              AND DATEDIFF(day, L.[Leg Start], ISNULL(L.[Leg End], L.[Leg Start])) <= 14
              AND NULLIF(LTRIM(RTRIM(L.[Trailer])), '') IS NOT NULL;
            INSERT INTO #Src VALUES ('Unit', 'Legs', 'TMW legs', 'OrderLegs', 1, 1, NULL), ('Driver', 'Legs', 'TMW legs', 'OrderLegs', 1, 1, NULL),
                                    ('Trailer', 'Legs', 'TMW legs', 'OrderLegs', 1, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'Legs', 'TMW legs', 'OrderLegs', 1, 0, @err), ('Driver', 'Legs', 'TMW legs', 'OrderLegs', 1, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'Legs', 'TMW legs', 'OrderLegs', 1, 0, N'table not found'), ('Driver', 'Legs', 'TMW legs', 'OrderLegs', 1, 0, N'table not found');

    /* ---- Platform Science GPS (one pass: unit + driver per day) ---- */
    IF OBJECT_ID('dbo.PSVehiclePosition', 'U') IS NOT NULL AND COL_LENGTH('dbo.PSVehiclePosition', 'ECMSpeed') IS NOT NULL
    BEGIN
        BEGIN TRY
            DECLARE @t1 nvarchar(200), @t2 nvarchar(200);
            SET @t1 = CASE WHEN COL_LENGTH('dbo.PSVehiclePosition', 'TrailerNumber') IS NOT NULL
                           THEN N'UPPER(LTRIM(RTRIM(ISNULL(TrailerNumber, ''''))))' ELSE N'CAST('''' AS varchar(20))' END;
            SET @t2 = CASE WHEN COL_LENGTH('dbo.PSVehiclePosition', 'Trailer2Number') IS NOT NULL
                           THEN N'UPPER(LTRIM(RTRIM(ISNULL(Trailer2Number, ''''))))' ELSE N'CAST('''' AS varchar(20))' END;
            SET @sql = N'
            SELECT UPPER(LTRIM(RTRIM(VehicleNumber))) AS U, UPPER(LTRIM(RTRIM(ISNULL(DriverIDAlpha, '''')))) AS Dr,
                   ' + @t1 + N' AS T1, ' + @t2 + N' AS T2,
                   CAST(PositionLocal AS date) AS d,
                   MAX(CASE WHEN ISNULL(GPSSpeed, 0) > 0 OR ISNULL(ECMSpeed, 0) > 0 THEN 1 ELSE 0 END) AS Mv
            INTO #P
            FROM dbo.PSVehiclePosition
            WHERE PositionLocal >= @s AND PositionLocal < @e AND NULLIF(LTRIM(RTRIM(VehicleNumber)), '''') IS NOT NULL
            GROUP BY UPPER(LTRIM(RTRIM(VehicleNumber))), UPPER(LTRIM(RTRIM(ISNULL(DriverIDAlpha, '''')))),
                     ' + @t1 + N', ' + @t2 + N', CAST(PositionLocal AS date);
            INSERT INTO #E (Kind, K, CovDate, Src, Moved, O)
            SELECT ''U'', U, d, ''PSGps'', MAX(Mv), MAX(NULLIF(Dr, '''')) FROM #P GROUP BY U, d;
            INSERT INTO #E (Kind, K, CovDate, Src, Moved, O)
            SELECT ''D'', Dr, d, ''PSGps'', MAX(Mv), MAX(U) FROM #P WHERE Dr <> '''' GROUP BY Dr, d;
            INSERT INTO #E (Kind, K, CovDate, Src, Moved, O)
            SELECT ''T'', T, d, ''PSGps'', MAX(Mv), MAX(U)
            FROM (SELECT T1 AS T, d, Mv, U FROM #P WHERE T1 <> '''' UNION ALL SELECT T2, d, Mv, U FROM #P WHERE T2 <> '''') X
            GROUP BY T, d;';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Unit', 'PSGps', 'Platform Science GPS', 'PSVehiclePosition', 1, 1, NULL), ('Driver', 'PSGps', 'Platform Science GPS (logged in)', 'PSVehiclePosition', 1, 1, NULL),
                                    ('Trailer', 'PSGps', 'On a truck''s PS GPS', 'PSVehiclePosition', 1, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'PSGps', 'Platform Science GPS', 'PSVehiclePosition', 1, 0, @err), ('Driver', 'PSGps', 'Platform Science GPS (logged in)', 'PSVehiclePosition', 1, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'PSGps', 'Platform Science GPS', 'PSVehiclePosition', 1, 0, N'table not found'), ('Driver', 'PSGps', 'Platform Science GPS (logged in)', 'PSVehiclePosition', 1, 0, N'table not found');

    /* ---- PeopleNet GPS ---- */
    IF OBJECT_ID('dbo.PNetGPSData', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            SELECT UPPER(LTRIM(RTRIM(VehicleNumber))) AS U, UPPER(LTRIM(RTRIM(ISNULL(DriverIDAlpha, '''')))) AS Dr,
                   CAST(GPSDateTime AS date) AS d,
                   MAX(CASE WHEN ISNULL(GPSSpeed, 0) > 0 OR ISNULL(ECMSpeed, 0) > 0 THEN 1 ELSE 0 END) AS Mv
            INTO #G
            FROM dbo.PNetGPSData
            WHERE GPSDateTime >= @s AND GPSDateTime < @e AND NULLIF(LTRIM(RTRIM(VehicleNumber)), '''') IS NOT NULL
            GROUP BY UPPER(LTRIM(RTRIM(VehicleNumber))), UPPER(LTRIM(RTRIM(ISNULL(DriverIDAlpha, '''')))), CAST(GPSDateTime AS date);
            INSERT INTO #E (Kind, K, CovDate, Src, Moved, O)
            SELECT ''U'', U, d, ''PNetGps'', Mv, NULLIF(Dr, '''') FROM #G;
            INSERT INTO #E (Kind, K, CovDate, Src, Moved, O)
            SELECT ''D'', Dr, d, ''PNetGps'', Mv, U FROM #G WHERE Dr <> '''';';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Unit', 'PNetGps', 'PeopleNet GPS', 'PNetGPSData', 1, 1, NULL), ('Driver', 'PNetGps', 'PeopleNet GPS (logged in)', 'PNetGPSData', 1, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'PNetGps', 'PeopleNet GPS', 'PNetGPSData', 1, 0, @err), ('Driver', 'PNetGps', 'PeopleNet GPS (logged in)', 'PNetGPSData', 1, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'PNetGps', 'PeopleNet GPS', 'PNetGPSData', 1, 0, N'table not found'), ('Driver', 'PNetGps', 'PeopleNet GPS (logged in)', 'PNetGPSData', 1, 0, N'table not found');

    /* ---- PerformX (PeopleNet) ---- */
    IF OBJECT_ID('dbo.PNetPerformX', 'U') IS NOT NULL AND COL_LENGTH('dbo.PNetPerformX', 'StartTimeLocal') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT DISTINCT ''U'', UPPER(LTRIM(RTRIM(VehicleNumber))), CAST(StartTimeLocal AS date), ''PerformX'', NULLIF(UPPER(LTRIM(RTRIM(drid))), '''')
            FROM dbo.PNetPerformX WHERE StartTimeLocal >= @s AND StartTimeLocal < @e;
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT DISTINCT ''D'', UPPER(LTRIM(RTRIM(drid))), CAST(StartTimeLocal AS date), ''PerformX'', UPPER(LTRIM(RTRIM(VehicleNumber)))
            FROM dbo.PNetPerformX WHERE StartTimeLocal >= @s AND StartTimeLocal < @e AND NULLIF(LTRIM(RTRIM(drid)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Unit', 'PerformX', 'PerformX', 'PNetPerformX', 1, 1, NULL), ('Driver', 'PerformX', 'PerformX (drid)', 'PNetPerformX', 1, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'PerformX', 'PerformX', 'PNetPerformX', 1, 0, @err), ('Driver', 'PerformX', 'PerformX (drid)', 'PNetPerformX', 1, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'PerformX', 'PerformX', 'PNetPerformX', 1, 0, N'table not found'), ('Driver', 'PerformX', 'PerformX (drid)', 'PNetPerformX', 1, 0, N'table not found');

    /* ---- Inspections (Platform Science) ---- */
    IF OBJECT_ID('dbo.PSInspection', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            SELECT UPPER(LTRIM(RTRIM(' + CASE WHEN COL_LENGTH('dbo.PSInspection', 'AssetNumber') IS NOT NULL
                                              THEN N'COALESCE(NULLIF(AssetNumber, ''''), EquipmentID)' ELSE N'EquipmentID' END + N'))) AS U,
                   UPPER(LTRIM(RTRIM(ISNULL(DriverUsername, '''')))) AS Dr, InspectionDate AS d
            INTO #I
            FROM dbo.PSInspection
            WHERE InspectionDate >= @f AND InspectionDate <= @t
              AND LOWER(EquipmentType) IN (''tractor'', ''truck'')
              AND EquipmentID NOT IN (N''Instinct'', N''test'')
              AND NOT (ISNULL(DriverFirstName, N'''') = N''ELD'' AND ISNULL(DriverLastName, N'''') = N''TEST'')'
              + CASE WHEN COL_LENGTH('dbo.PSInspection', 'UnitMatch') IS NOT NULL THEN N' AND ISNULL(UnitMatch, '''') <> ''Test''' ELSE N'' END + N';
            INSERT INTO #E (Kind, K, CovDate, Src, O) SELECT DISTINCT ''U'', U, d, ''Inspection'', NULLIF(Dr, '''') FROM #I WHERE ISNULL(U, '''') <> '''';
            INSERT INTO #E (Kind, K, CovDate, Src, O) SELECT DISTINCT ''D'', Dr, d, ''Inspection'', U FROM #I WHERE Dr <> '''';
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT DISTINCT ''T'', UPPER(LTRIM(RTRIM(' + CASE WHEN COL_LENGTH('dbo.PSInspection', 'AssetNumber') IS NOT NULL
                                              THEN N'COALESCE(NULLIF(AssetNumber, ''''), EquipmentID)' ELSE N'EquipmentID' END + N'))), InspectionDate, ''Inspection'',
                   NULLIF(UPPER(LTRIM(RTRIM(ISNULL(DriverUsername, '''')))), '''')
            FROM dbo.PSInspection
            WHERE InspectionDate >= @f AND InspectionDate <= @t AND LOWER(EquipmentType) = ''trailer''
              AND EquipmentID NOT IN (N''Instinct'', N''test'')'
              + CASE WHEN COL_LENGTH('dbo.PSInspection', 'UnitMatch') IS NOT NULL THEN N' AND ISNULL(UnitMatch, '''') <> ''Test''' ELSE N'' END + N';';
            EXEC sp_executesql @sql, N'@f date, @t date', @From, @To;
            INSERT INTO #Src VALUES ('Unit', 'Inspection', 'PS inspections', 'PSInspection', 1, 1, NULL), ('Driver', 'Inspection', 'PS inspections', 'PSInspection', 1, 1, NULL),
                                    ('Trailer', 'Inspection', 'PS inspections', 'PSInspection', 1, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'Inspection', 'PS inspections', 'PSInspection', 1, 0, @err), ('Driver', 'Inspection', 'PS inspections', 'PSInspection', 1, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'Inspection', 'PS inspections', 'PSInspection', 1, 0, N'table not found'), ('Driver', 'Inspection', 'PS inspections', 'PSInspection', 1, 0, N'table not found');

    /* ---- SpeedGauge: daily vehicle summary (unit), incidents (driver, reference) ---- */
    IF OBJECT_ID('dbo.SpeedGaugeVehicleSummary', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT ''U'', UPPER(LTRIM(RTRIM(Vehicle))), PeriodEnd, ''SpeedGauge''
            FROM dbo.SpeedGaugeVehicleSummary WHERE Frequency = ''daily'' AND PeriodEnd >= @f AND PeriodEnd <= @t;';
            EXEC sp_executesql @sql, N'@f date, @t date', @From, @To;
            INSERT INTO #Src VALUES ('Unit', 'SpeedGauge', 'SpeedGauge daily summary', 'SpeedGaugeVehicleSummary', 1, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'SpeedGauge', 'SpeedGauge daily summary', 'SpeedGaugeVehicleSummary', 1, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'SpeedGauge', 'SpeedGauge daily summary', 'SpeedGaugeVehicleSummary', 1, 0, N'table not found');

    IF OBJECT_ID('dbo.SpeedGaugeIncident', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT DISTINCT ''D'', UPPER(LTRIM(RTRIM(ReportedDriverID))), CAST(IncidentTime AS date), ''SpeedGauge'', UPPER(LTRIM(RTRIM(Vehicle)))
            FROM dbo.SpeedGaugeIncident
            WHERE IncidentTime >= @s AND IncidentTime < @e AND NULLIF(LTRIM(RTRIM(ReportedDriverID)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Driver', 'SpeedGauge', 'SpeedGauge incidents', 'SpeedGaugeIncident', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Driver', 'SpeedGauge', 'SpeedGauge incidents', 'SpeedGaugeIncident', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Driver', 'SpeedGauge', 'SpeedGauge incidents', 'SpeedGaugeIncident', 0, 0, N'table not found');

    /* ---- Reference: PeopleNet dispatch events, fuel, gate ---- */
    IF OBJECT_ID('dbo.PNetDispatchEvent', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT ''U'', UPPER(LTRIM(RTRIM(VehicleNumber))), CAST(EventTimeLocal AS date), ''Dispatch''
            FROM dbo.PNetDispatchEvent WHERE EventTimeLocal >= @s AND EventTimeLocal < @e AND NULLIF(LTRIM(RTRIM(VehicleNumber)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Unit', 'Dispatch', 'PeopleNet dispatch events', 'PNetDispatchEvent', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'Dispatch', 'PeopleNet dispatch events', 'PNetDispatchEvent', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'Dispatch', 'PeopleNet dispatch events', 'PNetDispatchEvent', 0, 0, N'table not found');

    IF OBJECT_ID('dbo.FuelTransaction', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT ''U'', UPPER(LTRIM(RTRIM(VehicleNumber))), CAST(TransDate AS date), ''Fuel''
            FROM dbo.FuelTransaction
            WHERE Direction = ''Truck'' AND TransDate >= @f AND TransDate <= @t AND NULLIF(LTRIM(RTRIM(VehicleNumber)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@f date, @t date', @From, @To;
            INSERT INTO #Src VALUES ('Unit', 'Fuel', 'Fuel-ups (any source)', 'FuelTransaction', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'Fuel', 'Fuel-ups (any source)', 'FuelTransaction', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'Fuel', 'Fuel-ups (any source)', 'FuelTransaction', 0, 0, N'table not found');

    IF OBJECT_ID('dbo.GateData', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT ''U'', UPPER(LTRIM(RTRIM(Truck))), CAST(COALESCE(In_Date, Out_Date) AS date), ''Gate''
            FROM dbo.GateData
            WHERE COALESCE(In_Date, Out_Date) >= @f AND COALESCE(In_Date, Out_Date) <= @t AND NULLIF(LTRIM(RTRIM(Truck)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@f date, @t date', @From, @To;
            INSERT INTO #Src VALUES ('Unit', 'Gate', 'Gate in / out', 'GateData', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'Gate', 'Gate in / out', 'GateData', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'Gate', 'Gate in / out', 'GateData', 0, 0, N'table not found');

    IF OBJECT_ID('dbo.GateCardEvent', 'U') IS NOT NULL AND COL_LENGTH('dbo.GateCardEvent', 'DriverID') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT DISTINCT ''D'', UPPER(LTRIM(RTRIM(DriverID))), CAST(EventDateTime AS date), ''Gate'', NULLIF(UPPER(LTRIM(RTRIM(Truck))), '''')
            FROM dbo.GateCardEvent
            WHERE EventDateTime >= @s AND EventDateTime < @e AND NULLIF(LTRIM(RTRIM(DriverID)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Driver', 'Gate', 'Gate card swipes', 'GateCardEvent', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Driver', 'Gate', 'Gate card swipes', 'GateCardEvent', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Driver', 'Gate', 'Gate card swipes', 'GateCardEvent', 0, 0, N'table not found');

    /* ---- PS duty status (HOS log): On duty / Driving, per driver and per truck ---- */
    IF OBJECT_ID('dbo.PSDutyStatus', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            SELECT LEFT(UPPER(LTRIM(RTRIM(CAST(DriverUsername AS nvarchar(100))))), 30) AS Dr,
                   LEFT(UPPER(LTRIM(RTRIM(CAST(ISNULL(PowerUnit, N'''') AS nvarchar(50))))), 30) AS U, LogDate AS d,
                   MAX(CASE WHEN [Status] = ''Driving'' THEN 1 ELSE 0 END) AS Mv
            INTO #DS
            FROM dbo.PSDutyStatus
            WHERE RecordKind = ''Status'' AND [Action] = ''Add'' AND ISNULL(RecordStatus, ''Active'') = ''Active''
              AND [Status] IN (''On'', ''Driving'') AND LogDate >= @f AND LogDate <= @t
              AND NULLIF(LTRIM(RTRIM(DriverUsername)), N'''') IS NOT NULL
            GROUP BY LEFT(UPPER(LTRIM(RTRIM(CAST(DriverUsername AS nvarchar(100))))), 30),
                     LEFT(UPPER(LTRIM(RTRIM(CAST(ISNULL(PowerUnit, N'''') AS nvarchar(50))))), 30), LogDate;
            INSERT INTO #E (Kind, K, CovDate, Src, Moved, O) SELECT ''D'', Dr, d, ''Duty'', MAX(Mv), MAX(NULLIF(U, '''')) FROM #DS GROUP BY Dr, d;
            INSERT INTO #E (Kind, K, CovDate, Src, Moved, O) SELECT ''U'', U, d, ''Duty'', MAX(Mv), MAX(Dr) FROM #DS WHERE U <> '''' GROUP BY U, d;';
            EXEC sp_executesql @sql, N'@f date, @t date', @From, @To;
            INSERT INTO #Src VALUES ('Driver', 'Duty', 'PS duty status (HOS log)', 'PSDutyStatus', 1, 1, NULL), ('Unit', 'Duty', 'PS duty status on this truck', 'PSDutyStatus', 1, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Driver', 'Duty', 'PS duty status (HOS log)', 'PSDutyStatus', 1, 0, @err), ('Unit', 'Duty', 'PS duty status on this truck', 'PSDutyStatus', 1, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Driver', 'Duty', 'PS duty status (HOS log)', 'PSDutyStatus', 1, 0, N'table not found'), ('Unit', 'Duty', 'PS duty status on this truck', 'PSDutyStatus', 1, 0, N'table not found');

    /* ---- PS logins (reference: a login can cover several days) ---- */
    IF OBJECT_ID('dbo.PSLogin', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            SELECT DISTINCT LEFT(UPPER(LTRIM(RTRIM(CAST(DriverUsername AS nvarchar(100))))), 30) AS Dr,
                   LEFT(UPPER(LTRIM(RTRIM(CAST(ISNULL(PowerUnit, N'''') AS nvarchar(50))))), 30) AS U,
                   CAST(EffectiveAtLocal AS date) AS d
            INTO #LG
            FROM dbo.PSLogin
            WHERE EventType = ''Login'' AND ISNULL(RecordStatus, ''Active'') = ''Active''
              AND EffectiveAtLocal >= @s AND EffectiveAtLocal < @e AND NULLIF(LTRIM(RTRIM(DriverUsername)), N'''') IS NOT NULL;
            INSERT INTO #E (Kind, K, CovDate, Src, O) SELECT ''D'', Dr, d, ''Login'', MAX(NULLIF(U, '''')) FROM #LG GROUP BY Dr, d;
            INSERT INTO #E (Kind, K, CovDate, Src, O) SELECT ''U'', U, d, ''Login'', MAX(Dr) FROM #LG WHERE U <> '''' GROUP BY U, d;';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Driver', 'Login', 'PS login', 'PSLogin', 0, 1, NULL), ('Unit', 'Login', 'PS login to this truck', 'PSLogin', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Driver', 'Login', 'PS login', 'PSLogin', 0, 0, @err), ('Unit', 'Login', 'PS login to this truck', 'PSLogin', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Driver', 'Login', 'PS login', 'PSLogin', 0, 0, N'table not found'), ('Unit', 'Login', 'PS login to this truck', 'PSLogin', 0, 0, N'table not found');

    /* ---- PS daily driving / on-duty time (availability feed) ---- */
    IF OBJECT_ID('dbo.PSDriverDailyTime', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT ''D'', LEFT(UPPER(LTRIM(RTRIM(CAST(DriverUsername AS nvarchar(100))))), 30), LogDate, ''DailyTime''
            FROM dbo.PSDriverDailyTime
            WHERE LogDate >= @f AND LogDate <= @t AND ISNULL(DrivingSec, 0) + ISNULL(OnDutySec, 0) > 0;';
            EXEC sp_executesql @sql, N'@f date, @t date', @From, @To;
            INSERT INTO #Src VALUES ('Driver', 'DailyTime', 'PS daily driving / on-duty time', 'PSDriverDailyTime', 1, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Driver', 'DailyTime', 'PS daily driving / on-duty time', 'PSDriverDailyTime', 1, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Driver', 'DailyTime', 'PS daily driving / on-duty time', 'PSDriverDailyTime', 1, 0, N'table not found');

    /* ---- PS HOS violations (reference) ---- */
    IF OBJECT_ID('dbo.PSViolation', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT ''D'', LEFT(UPPER(LTRIM(RTRIM(CAST(DriverUsername AS nvarchar(100))))), 30), CAST(StartLocal AS date), ''Violation''
            FROM dbo.PSViolation
            WHERE Deleted = 0 AND StartLocal >= @s AND StartLocal < @e AND NULLIF(LTRIM(RTRIM(DriverUsername)), N'''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Driver', 'Violation', 'PS HOS violation', 'PSViolation', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Driver', 'Violation', 'PS HOS violation', 'PSViolation', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Driver', 'Violation', 'PS HOS violation', 'PSViolation', 0, 0, N'table not found');

    /* ---- PeopleNet alarms (reference) ---- */
    IF OBJECT_ID('dbo.PNetAlarm', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT ''U'', LEFT(UPPER(LTRIM(RTRIM(VehicleNumber))), 30), CAST(AlarmTimeLocal AS date), ''Alarm''
            FROM dbo.PNetAlarm
            WHERE AlarmTimeLocal >= @s AND AlarmTimeLocal < @e AND NULLIF(LTRIM(RTRIM(VehicleNumber)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Unit', 'Alarm', 'PeopleNet alarm', 'PNetAlarm', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'Alarm', 'PeopleNet alarm', 'PNetAlarm', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'Alarm', 'PeopleNet alarm', 'PNetAlarm', 0, 0, N'table not found');

    /* ---- Washes (reference) ---- */
    IF OBJECT_ID('dbo.WashLine', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT CASE WHEN AssetType = ''Trailer'' THEN ''T'' ELSE ''U'' END, LEFT(UPPER(LTRIM(RTRIM(Unit))), 30), WashDate, ''Wash''
            FROM dbo.WashLine
            WHERE WashDate >= @f AND WashDate <= @t AND NULLIF(LTRIM(RTRIM(Unit)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@f date, @t date', @From, @To;
            INSERT INTO #Src VALUES ('Unit', 'Wash', 'Wash log', 'WashLine', 0, 1, NULL), ('Trailer', 'Wash', 'Wash log', 'WashLine', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'Wash', 'Wash log', 'WashLine', 0, 0, @err), ('Trailer', 'Wash', 'Wash log', 'WashLine', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'Wash', 'Wash log', 'WashLine', 0, 0, N'table not found'), ('Trailer', 'Wash', 'Wash log', 'WashLine', 0, 0, N'table not found');

    /* ---- TMW trailer hooks / drops (OrderTrailerEvents) ---- */
    IF OBJECT_ID('dbo.OrderTrailerEvents', 'U') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT ''T'', UPPER(LTRIM(RTRIM([Trailer]))), CAST(COALESCE([Arrival], [Departure]) AS date), ''TrailerEvents'',
                   MAX(NULLIF(UPPER(LTRIM(RTRIM([Tractor]))), ''''))
            FROM dbo.OrderTrailerEvents
            WHERE COALESCE([Arrival], [Departure]) >= @s AND COALESCE([Arrival], [Departure]) < @e
              AND NULLIF(LTRIM(RTRIM([Trailer])), '''') IS NOT NULL
            GROUP BY UPPER(LTRIM(RTRIM([Trailer]))), CAST(COALESCE([Arrival], [Departure]) AS date);';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Trailer', 'TrailerEvents', 'TMW hook / drop', 'OrderTrailerEvents', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Trailer', 'TrailerEvents', 'TMW hook / drop', 'OrderTrailerEvents', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Trailer', 'TrailerEvents', 'TMW hook / drop', 'OrderTrailerEvents', 0, 0, N'table not found');

    /* ---- Gate: trailers (reference) ---- */
    IF OBJECT_ID('dbo.GateData', 'U') IS NOT NULL AND COL_LENGTH('dbo.GateData', 'Trailer') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src)
            SELECT DISTINCT ''T'', UPPER(LTRIM(RTRIM(Trailer))), CAST(COALESCE(In_Date, Out_Date) AS date), ''Gate''
            FROM dbo.GateData
            WHERE COALESCE(In_Date, Out_Date) >= @f AND COALESCE(In_Date, Out_Date) <= @t AND NULLIF(LTRIM(RTRIM(Trailer)), '''') IS NOT NULL;';
            EXEC sp_executesql @sql, N'@f date, @t date', @From, @To;
            INSERT INTO #Src VALUES ('Trailer', 'Gate', 'Gate in / out', 'GateData', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Trailer', 'Gate', 'Gate in / out', 'GateData', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Trailer', 'Gate', 'Gate in / out', 'GateData', 0, 0, N'table not found');

    /* ---- TMT (TMWAMS, same server): REPAIR work orders, meter readings ---- */
    IF OBJECT_ID('TMWAMS.dbo.ORDERS') IS NOT NULL AND OBJECT_ID('TMWAMS.dbo.VIEW_UNITS') IS NOT NULL
    BEGIN
        BEGIN TRY
            -- open span: opened -> completed / closed; still OPEN / PENDING = today; CANCELED ignored.
            -- O carries "work order|shop" so the newest can be shown.
            SET @sql = N'
            SELECT UPPER(LTRIM(RTRIM(U.UNITNUMBER))) AS Unit, RTRIM(O.ORDERNUM) AS WO, RTRIM(O.SHOPID) AS Shop,
                   CAST(O.OPENED AS date) AS d1,
                   CAST(COALESCE(O.COMPLTDATE, O.CLOSED,
                                 CASE WHEN RTRIM(O.STATUS) IN (''OPEN'', ''PENDING'') THEN GETDATE() END, O.OPENED) AS date) AS d2
            INTO #W
            FROM TMWAMS.dbo.ORDERS O
            JOIN (SELECT UNITID, UNITNUMBER, ROW_NUMBER() OVER (PARTITION BY UNITID ORDER BY UNITNUMBER) AS rn
                  FROM TMWAMS.dbo.VIEW_UNITS) U ON U.UNITID = O.UNITID AND U.rn = 1
            WHERE RTRIM(O.ORDERTYPE) = ''REPAIR'' AND RTRIM(O.STATUS) <> ''CANCELED'' AND O.OPENED IS NOT NULL
              AND O.OPENED < @e
              AND COALESCE(O.COMPLTDATE, O.CLOSED, CASE WHEN RTRIM(O.STATUS) IN (''OPEN'', ''PENDING'') THEN GETDATE() END, O.OPENED) >= @s;
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT ''X'', W.Unit, D.d, ''WorkOrder'', LEFT(W.WO + ''|'' + ISNULL(W.Shop, ''''), 30)
            FROM #W W JOIN #Day D ON D.d >= W.d1 AND D.d <= W.d2
            WHERE ISNULL(W.Unit, '''') <> '''';';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Unit', 'WorkOrder', 'TMT work order open', 'TMWAMS ORDERS', 0, 1, NULL),
                                    ('Trailer', 'WorkOrder', 'TMT work order open', 'TMWAMS ORDERS', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'WorkOrder', 'TMT work order open', 'TMWAMS ORDERS', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'WorkOrder', 'TMT work order open', 'TMWAMS ORDERS', 0, 0, N'TMWAMS.dbo.ORDERS not found');

    IF OBJECT_ID('TMWAMS.dbo.VIEW_METERREADING') IS NOT NULL AND OBJECT_ID('TMWAMS.dbo.UNITMTR') IS NOT NULL
       AND OBJECT_ID('TMWAMS.dbo.METERDEF') IS NOT NULL
    BEGIN
        BEGIN TRY
            SET @sql = N'
            INSERT INTO #E (Kind, K, CovDate, Src, O)
            SELECT DISTINCT ''U'', UPPER(LTRIM(RTRIM(U.UNITNUMBER))), CAST(R.READDAY AS date), ''TmtMeter'', NULL
            FROM TMWAMS.dbo.VIEW_METERREADING R
            JOIN TMWAMS.dbo.UNITMTR M ON M.UNITID = R.UNITID AND M.UMETERID = R.UMETERID
            JOIN TMWAMS.dbo.METERDEF MD ON MD.METERDEFID = M.METERDEFID
            JOIN (SELECT UNITID, UNITNUMBER, ROW_NUMBER() OVER (PARTITION BY UNITID ORDER BY UNITNUMBER) AS rn
                  FROM TMWAMS.dbo.VIEW_UNITS) U ON U.UNITID = R.UNITID AND U.rn = 1
            WHERE R.READDAY >= @s AND R.READDAY < @e AND ISNULL(RTRIM(MD.METERTYPE), '''') NOT LIKE ''%DAY%'';';
            EXEC sp_executesql @sql, N'@s datetime, @e datetime', @s, @e;
            INSERT INTO #Src VALUES ('Unit', 'TmtMeter', 'TMT meter reading', 'TMWAMS VIEW_METERREADING', 0, 1, NULL);
        END TRY
        BEGIN CATCH
            SET @err = ERROR_MESSAGE();
            INSERT INTO #Src VALUES ('Unit', 'TmtMeter', 'TMT meter reading', 'TMWAMS VIEW_METERREADING', 0, 0, @err);
        END CATCH
    END
    ELSE INSERT INTO #Src VALUES ('Unit', 'TmtMeter', 'TMT meter reading', 'TMWAMS VIEW_METERREADING', 0, 0, N'TMWAMS meter tables not found');

    /* ---- Fleet calendar: every active unit, every day (so idle / silent days show) ---- */
    CREATE TABLE #Fleet (UnitKey varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, IsActive bit NOT NULL);
    INSERT INTO #Fleet (UnitKey, IsActive)
    SELECT K, MAX(CASE WHEN [Active] = 1 THEN 1 ELSE 0 END)
    FROM (SELECT CAST(CASE WHEN UPPER(LTRIM(RTRIM([Number]))) LIKE '%[0-9]T'
                           THEN LEFT(UPPER(LTRIM(RTRIM([Number]))), LEN(UPPER(LTRIM(RTRIM([Number])))) - 1)
                           ELSE UPPER(LTRIM(RTRIM([Number]))) END AS varchar(30)) AS K, [Active]
          FROM dbo.VehicleAssetInfo WHERE NULLIF(LTRIM(RTRIM([Number])), '') IS NOT NULL) V
    GROUP BY K;
    INSERT INTO #E (Kind, K, CovDate, Src)
    SELECT 'U', F.UnitKey, D.d, 'Fleet' FROM #Fleet F CROSS JOIN #Day D WHERE F.IsActive = 1;
    INSERT INTO #Src VALUES ('Unit', 'Fleet', 'Active fleet calendar', 'VehicleAssetInfo', 0, 1, NULL);

    -- Trailers: TrailerAssetInfo numbers (208TK). Other feeds may send 208 or 208TK: map exact, else on the number
    -- part when only one trailer has it. TMT work orders (Kind X) map exact only (a truck number must not become a trailer).
    CREATE TABLE #TA (Number varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, Base varchar(30) COLLATE DATABASE_DEFAULT NOT NULL, IsActive bit NOT NULL);
    IF OBJECT_ID('dbo.TrailerAssetInfo', 'U') IS NOT NULL
        INSERT INTO #TA (Number, Base, IsActive)
        SELECT TNum, CASE WHEN TNum LIKE '[0-9]%' THEN LEFT(TNum, PATINDEX('%[^0-9]%', TNum + 'X') - 1) ELSE TNum END, MAX(A)
        FROM (SELECT CAST(UPPER(LTRIM(RTRIM([Number]))) AS varchar(30)) AS TNum, CASE WHEN [Active] = 1 THEN 1 ELSE 0 END AS A
              FROM dbo.TrailerAssetInfo WHERE NULLIF(LTRIM(RTRIM([Number])), '') IS NOT NULL) T
        GROUP BY TNum;
    INSERT INTO #E (Kind, K, CovDate, Src)
    SELECT 'T', T.Number, D.d, 'Fleet' FROM #TA T CROSS JOIN #Day D WHERE T.IsActive = 1;
    INSERT INTO #Src VALUES ('Trailer', 'Fleet', 'Active trailer calendar', 'TrailerAssetInfo', 0, 1, NULL);

    CREATE TABLE #TMap (Raw varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, TKey varchar(30) COLLATE DATABASE_DEFAULT NOT NULL);
    INSERT INTO #TMap (Raw, TKey)
    SELECT R.K, COALESCE(X.Number, B.Number, R.K)
    FROM (SELECT DISTINCT K FROM #E WHERE Kind = 'T') R
    LEFT JOIN #TA X ON X.Number = R.K
    LEFT JOIN (SELECT Base, MAX(Number) AS Number FROM #TA GROUP BY Base HAVING COUNT(*) = 1) B
           ON B.Base = CASE WHEN R.K LIKE '[0-9]%' THEN LEFT(R.K, PATINDEX('%[^0-9]%', R.K + 'X') - 1) ELSE R.K END;
    UPDATE E SET K = M.TKey FROM #E E JOIN #TMap M ON M.Raw = E.K WHERE E.Kind = 'T';
    -- TMT work orders: trucks (VehicleAssetInfo) and trailers (TrailerAssetInfo, exact number)
    INSERT INTO #E (Kind, K, CovDate, Src, Moved, O)
    SELECT 'U', X.UK, X.CovDate, X.Src, X.Moved, X.O
    FROM (SELECT CASE WHEN K LIKE '%[0-9]T' THEN LEFT(K, LEN(K) - 1) ELSE K END AS UK, CovDate, Src, Moved, O FROM #E WHERE Kind = 'X') X
    WHERE EXISTS (SELECT 1 FROM #Fleet F WHERE F.UnitKey = X.UK);
    INSERT INTO #E (Kind, K, CovDate, Src, Moved, O)
    SELECT 'T', X.K, X.CovDate, X.Src, X.Moved, X.O FROM #E X WHERE X.Kind = 'X' AND EXISTS (SELECT 1 FROM #TA T WHERE T.Number = X.K);
    DELETE FROM #E WHERE Kind = 'X';

    /* ---- Normalise keys ---- */
    -- unit numbers: 2366T -> 2366 (TMT form); applies to K on unit rows and O on driver rows
    UPDATE #E SET K = LEFT(K, LEN(K) - 1) WHERE Kind = 'U' AND K LIKE '%[0-9]T';
    UPDATE #E SET O = LEFT(O, LEN(O) - 1) WHERE Kind IN ('D', 'T') AND O LIKE '%[0-9]T';
    DELETE FROM #E WHERE K = '' OR K IN ('INSTINCT', 'TEST', 'UNKNOWN');
    -- TMT covers trailers and other equipment too: keep its rows only for units in VehicleAssetInfo
    DELETE E FROM #E E
    WHERE E.Kind = 'U' AND E.Src IN ('WorkOrder', 'TmtMeter')
      AND NOT EXISTS (SELECT 1 FROM #Fleet F WHERE F.UnitKey = E.K);

    -- PeopleNet driver IDs that differ from the TMW ID (unique mappings only)
    CREATE TABLE #PMap (PNet varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, TMW varchar(30) COLLATE DATABASE_DEFAULT NOT NULL);
    BEGIN TRY
        SET @sql = N'
        SELECT UPPER(LTRIM(RTRIM(CAST(PNetDriverID AS varchar(30))))) AS PNet, UPPER(LTRIM(RTRIM(CAST(TMWDriverID AS varchar(30))))) AS TMW
        INTO #M0 FROM dbo.PayrollEmployeeXref WHERE PNetDriverID IS NOT NULL AND TMWDriverID IS NOT NULL;'
        + CASE WHEN COL_LENGTH('dbo.DriverAssetInfo', 'PNetDriverID') IS NOT NULL AND COL_LENGTH('dbo.DriverAssetInfo', 'ID') IS NOT NULL
               THEN N'
        INSERT INTO #M0 SELECT UPPER(LTRIM(RTRIM(CAST(PNetDriverID AS varchar(30))))), UPPER(LTRIM(RTRIM(CAST(ID AS varchar(30)))))
        FROM dbo.DriverAssetInfo WHERE PNetDriverID IS NOT NULL AND ID IS NOT NULL;' ELSE N'' END + N'
        INSERT INTO #PMap (PNet, TMW)
        SELECT PNet, MAX(TMW) FROM #M0 WHERE PNet <> '''' AND TMW <> '''' AND PNet <> TMW
          AND TMW NOT IN (''YES'', ''NO'', ''Y'', ''N'', ''TRUE'', ''FALSE'', ''X'', ''NULL'', ''N/A'', ''NA'')
          AND TMW LIKE ''%[A-Z]%''
        GROUP BY PNet HAVING COUNT(DISTINCT TMW) = 1;';
        IF OBJECT_ID('dbo.PayrollEmployeeXref', 'U') IS NOT NULL AND COL_LENGTH('dbo.PayrollEmployeeXref', 'PNetDriverID') IS NOT NULL
            EXEC sp_executesql @sql;
    END TRY
    BEGIN CATCH
        PRINT 'PeopleNet driver ID map skipped: ' + ERROR_MESSAGE();
    END CATCH
    UPDATE E SET K = M.TMW FROM #E E JOIN #PMap M ON M.PNet = E.K WHERE E.Kind = 'D' AND E.Src = 'PNetGps';
    UPDATE E SET O = M.TMW FROM #E E JOIN #PMap M ON M.PNet = E.O WHERE E.Kind = 'U' AND E.Src = 'PNetGps';
    DELETE FROM #E WHERE Kind = 'T' AND K IN ('', 'UNKNOWN', 'NONE', 'N/A', '0');

    /* ---- Known assets only (2026-11-30): gate, washes, TMW legs etc. also carry outside trucks, trailers and drivers ----
       Trucks   VehicleAssetInfo (active or not)
       Trailers TrailerAssetInfo (active or not)
       Drivers  DriverAssetInfo (ID or PeopleNet ID), PayrollEmployeeXref (TMW or PeopleNet ID), ServiceDriverMap
       Anything else is dropped before it is counted. */
    CREATE TABLE #KD (DriverID varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY);
    BEGIN TRY
        SET @sql = N'
        SELECT UPPER(LTRIM(RTRIM(CAST(TMWDriverID AS varchar(30))))) AS K INTO #K0 FROM dbo.PayrollEmployeeXref WHERE TMWDriverID IS NOT NULL;'
        + CASE WHEN COL_LENGTH('dbo.PayrollEmployeeXref', 'PNetDriverID') IS NOT NULL THEN N'
        INSERT INTO #K0 SELECT UPPER(LTRIM(RTRIM(CAST(PNetDriverID AS varchar(30))))) FROM dbo.PayrollEmployeeXref WHERE PNetDriverID IS NOT NULL;' ELSE N'' END
        + CASE WHEN COL_LENGTH('dbo.DriverAssetInfo', 'ID') IS NOT NULL THEN N'
        INSERT INTO #K0 SELECT UPPER(LTRIM(RTRIM(CAST(ID AS varchar(30))))) FROM dbo.DriverAssetInfo WHERE ID IS NOT NULL;' ELSE N'' END
        + CASE WHEN COL_LENGTH('dbo.DriverAssetInfo', 'PNetDriverID') IS NOT NULL THEN N'
        INSERT INTO #K0 SELECT UPPER(LTRIM(RTRIM(CAST(PNetDriverID AS varchar(30))))) FROM dbo.DriverAssetInfo WHERE PNetDriverID IS NOT NULL;' ELSE N'' END
        + CASE WHEN OBJECT_ID('dbo.ServiceDriverMap', 'U') IS NOT NULL THEN N'
        INSERT INTO #K0 SELECT UPPER(LTRIM(RTRIM(CAST(TMWDriverID AS varchar(30))))) FROM dbo.ServiceDriverMap WHERE TMWDriverID IS NOT NULL;
        INSERT INTO #K0 SELECT UPPER(LTRIM(RTRIM(CAST(PNetDriverID AS varchar(30))))) FROM dbo.ServiceDriverMap WHERE PNetDriverID IS NOT NULL;' ELSE N'' END + N'
        INSERT INTO #KD (DriverID)
        SELECT DISTINCT K FROM #K0
        WHERE K <> '''' AND K LIKE ''%[A-Z]%'' AND K NOT IN (''YES'', ''NO'', ''Y'', ''N'', ''TRUE'', ''FALSE'', ''X'', ''NULL'', ''N/A'', ''NA'');';
        IF OBJECT_ID('dbo.PayrollEmployeeXref', 'U') IS NOT NULL EXEC sp_executesql @sql;
    END TRY
    BEGIN CATCH
        PRINT 'Known driver list: ' + ERROR_MESSAGE();
    END CATCH
    DELETE E FROM #E E WHERE E.Kind = 'U' AND NOT EXISTS (SELECT 1 FROM #Fleet F WHERE F.UnitKey = E.K);
    DELETE E FROM #E E WHERE E.Kind = 'T' AND NOT EXISTS (SELECT 1 FROM #TA T WHERE T.Number = E.K);
    IF EXISTS (SELECT 1 FROM #KD)       -- never empty the driver side because the lists could not be read
        DELETE E FROM #E E WHERE E.Kind = 'D' AND NOT EXISTS (SELECT 1 FROM #KD K WHERE K.DriverID = E.K);

    /* ---- Write the window ---- */
    BEGIN TRY
        BEGIN TRANSACTION;

        DELETE FROM dbo.DataCoverageUnitDay WHERE CovDate >= @From;
        INSERT INTO dbo.DataCoverageUnitDay (UnitKey, CovDate, Legs, PSGps, PSMoved, PNetGps, PNetMoved, PerformX, Inspection,
                                             SpeedGauge, Dispatch, Fuel, Gate, LegDriver, LegDrivers, EldDriver,
                                             WorkOrder, WorkOrderNo, WorkOrders, WorkOrderShop, TmtMeter, Duty, Login, Alarm, Wash)
        SELECT LEFT(K, 20), CovDate,
               MAX(CASE WHEN Src = 'Legs'       THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PSGps'      THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PSGps'      AND Moved = 1 THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PNetGps'    THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PNetGps'    AND Moved = 1 THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PerformX'   THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Inspection' THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'SpeedGauge' THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Dispatch'   THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Fuel'       THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Gate'       THEN 1 ELSE 0 END),
               LEFT(MAX(CASE WHEN Src = 'Legs' THEN O END), 20),
               COUNT(DISTINCT CASE WHEN Src = 'Legs' THEN O END),
               LEFT(COALESCE(MAX(CASE WHEN Src = 'Duty' THEN O END), MAX(CASE WHEN Src = 'Login' THEN O END),
                             MAX(CASE WHEN Src = 'PSGps' THEN O END), MAX(CASE WHEN Src = 'PNetGps' THEN O END)), 20),
               MAX(CASE WHEN Src = 'WorkOrder'  THEN 1 ELSE 0 END),
               LEFT(PARSENAME(REPLACE(REPLACE(MAX(CASE WHEN Src = 'WorkOrder' THEN O END), '.', ' '), '|', '.'), 2), 20),
               COUNT(DISTINCT CASE WHEN Src = 'WorkOrder' THEN O END),
               LEFT(PARSENAME(REPLACE(REPLACE(MAX(CASE WHEN Src = 'WorkOrder' THEN O END), '.', ' '), '|', '.'), 1), 20),
               MAX(CASE WHEN Src = 'TmtMeter'   THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Duty'       THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Login'      THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Alarm'      THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Wash'       THEN 1 ELSE 0 END)
        FROM #E WHERE Kind = 'U' AND CovDate >= @From AND CovDate <= @To
        GROUP BY LEFT(K, 20), CovDate;

        DELETE FROM dbo.DataCoverageDriverDay WHERE CovDate >= @From;
        INSERT INTO dbo.DataCoverageDriverDay (DriverID, CovDate, Legs, PSGps, PNetGps, PerformX, Inspection, SpeedGauge, Gate,
                                               LegTractor, EldTractor, Duty, Login, DailyTime, Violation, DutyTractor)
        SELECT LEFT(K, 20), CovDate,
               MAX(CASE WHEN Src = 'Legs'       THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PSGps'      THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PNetGps'    THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PerformX'   THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Inspection' THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'SpeedGauge' THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Gate'       THEN 1 ELSE 0 END),
               LEFT(MAX(CASE WHEN Src = 'Legs' THEN O END), 20),
               LEFT(COALESCE(MAX(CASE WHEN Src = 'PSGps' THEN O END), MAX(CASE WHEN Src = 'PNetGps' THEN O END)), 20),
               MAX(CASE WHEN Src = 'Duty'       THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Login'      THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'DailyTime'  THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Violation'  THEN 1 ELSE 0 END),
               LEFT(COALESCE(MAX(CASE WHEN Src = 'Duty' THEN O END), MAX(CASE WHEN Src = 'Login' THEN O END)), 20)
        FROM #E WHERE Kind = 'D' AND CovDate >= @From AND CovDate <= @To
        GROUP BY LEFT(K, 20), CovDate;

        DELETE FROM dbo.DataCoverageTrailerDay WHERE CovDate >= @From;
        INSERT INTO dbo.DataCoverageTrailerDay (TrailerKey, CovDate, Legs, TrailerEvents, PSGps, PSMoved, Inspection, WorkOrder, Wash, Gate,
                                                LegTractor, GpsTractor, WorkOrderNo)
        SELECT LEFT(K, 20), CovDate,
               MAX(CASE WHEN Src = 'Legs'          THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'TrailerEvents' THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PSGps'         THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'PSGps'         AND Moved = 1 THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Inspection'    THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'WorkOrder'     THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Wash'          THEN 1 ELSE 0 END),
               MAX(CASE WHEN Src = 'Gate'          THEN 1 ELSE 0 END),
               LEFT(COALESCE(MAX(CASE WHEN Src = 'Legs' THEN O END), MAX(CASE WHEN Src = 'TrailerEvents' THEN O END)), 20),
               LEFT(MAX(CASE WHEN Src = 'PSGps' THEN O END), 20),
               LEFT(PARSENAME(REPLACE(REPLACE(MAX(CASE WHEN Src = 'WorkOrder' THEN O END), '.', ' '), '|', '.'), 2), 20)
        FROM #E WHERE Kind = 'T' AND CovDate >= @From AND CovDate <= @To
        GROUP BY LEFT(K, 20), CovDate;

        -- source list with the unit-days / driver-days found in this window
        DELETE FROM dbo.DataCoverageSource;
        INSERT INTO dbo.DataCoverageSource (Kind, Src, Label, FromTable, Expected, Available, RowsRead, WindowFrom, WindowTo, RefreshedAt, Message)
        SELECT S.Kind, S.Src, S.Label, S.FromTable, S.Expected, S.Available,
               (SELECT COUNT(*) FROM (SELECT DISTINCT E.K, E.CovDate FROM #E E
                                      WHERE E.Kind = LEFT(S.Kind, 1) AND E.Src = S.Src AND E.CovDate >= @From AND E.CovDate <= @To) X),
               @From, @To, GETDATE(), S.Message
        FROM #Src S;

        COMMIT TRANSACTION;
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
        SET @err = ERROR_MESSAGE();
        RAISERROR('usp_DataCoverageRefresh failed: %s', 16, 1, @err);
        RETURN;
    END CATCH

    /* ==== Fleet lists side by side (trucks, trailers) + TMT PM / annual safety ==== */
    BEGIN TRY
        CREATE TABLE #TMT (UnitKey varchar(30) COLLATE DATABASE_DEFAULT NOT NULL, Kind varchar(7) COLLATE DATABASE_DEFAULT NOT NULL,
                           TMTNumber varchar(30) NULL, TMTType varchar(20) NULL, TMTStatus varchar(20) NULL);
        IF OBJECT_ID('TMWAMS.dbo.VIEW_UNITS') IS NOT NULL
        BEGIN
            SET @sql = N'
            INSERT INTO #TMT (UnitKey, Kind, TMTNumber, TMTType, TMTStatus)
            SELECT CASE WHEN UT IN (''TRAILER'', ''TANKER'') THEN UNum
                        WHEN UNum LIKE ''%[0-9]T'' THEN LEFT(UNum, LEN(UNum) - 1) ELSE UNum END,
                   CASE WHEN UT IN (''TRAILER'', ''TANKER'') THEN ''Trailer'' ELSE ''Truck'' END, UNum, UT, US
            FROM (SELECT UPPER(LTRIM(RTRIM(UNITNUMBER))) AS UNum, UPPER(RTRIM([TYPE])) AS UT, UPPER(RTRIM([STATUS])) AS US,
                         ROW_NUMBER() OVER (PARTITION BY UNITID ORDER BY UNITNUMBER) AS rn
                  FROM TMWAMS.dbo.VIEW_UNITS) U
            WHERE rn = 1 AND UNum IS NOT NULL AND UNum <> '''' AND UT IN (''TRACTOR'', ''TRAILER'', ''TANKER'');';
            EXEC sp_executesql @sql;
        END
        -- one row per Kind + UnitKey (TMT can list a number twice)
        ;WITH D AS (SELECT *, ROW_NUMBER() OVER (PARTITION BY Kind, UnitKey ORDER BY CASE WHEN TMTStatus = 'ACTIVE' THEN 0 ELSE 1 END) AS rn FROM #TMT)
        DELETE FROM D WHERE rn > 1;

        CREATE TABLE #US (Kind varchar(7) COLLATE DATABASE_DEFAULT NOT NULL, UnitKey varchar(30) COLLATE DATABASE_DEFAULT NOT NULL,
                          PRIMARY KEY (Kind, UnitKey));
        INSERT INTO #US SELECT 'Truck', UnitKey FROM #Fleet          -- known assets only
        UNION SELECT 'Trailer', Number FROM #TA;

        CREATE TABLE #PM (UnitKey varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, AnnualDue date NULL, WorstPct decimal(9, 2) NULL,
                          WorstPM varchar(30) NULL, OpenWO int NULL);
        INSERT INTO #PM (UnitKey) SELECT DISTINCT UnitKey FROM #US;
        IF OBJECT_ID('dbo.AnnualSafety', 'U') IS NOT NULL
            EXEC (N'UPDATE P SET AnnualDue = A.D FROM #PM P JOIN (SELECT CASE WHEN UPPER(LTRIM(RTRIM([Unit]))) LIKE ''%[0-9]T''
                         THEN LEFT(UPPER(LTRIM(RTRIM([Unit]))), LEN(UPPER(LTRIM(RTRIM([Unit])))) - 1) ELSE UPPER(LTRIM(RTRIM([Unit]))) END AS K,
                         MIN([Due Date]) AS D FROM dbo.AnnualSafety GROUP BY CASE WHEN UPPER(LTRIM(RTRIM([Unit]))) LIKE ''%[0-9]T''
                         THEN LEFT(UPPER(LTRIM(RTRIM([Unit]))), LEN(UPPER(LTRIM(RTRIM([Unit])))) - 1) ELSE UPPER(LTRIM(RTRIM([Unit]))) END) A
                     ON A.K = P.UnitKey;');
        IF OBJECT_ID('dbo.vPMDueByUnit', 'V') IS NOT NULL
            EXEC (N'UPDATE P SET WorstPct = V.[Worst Due %], WorstPM = LEFT(V.[Worst PM], 30) FROM #PM P
                     JOIN dbo.vPMDueByUnit V ON (CASE WHEN UPPER(LTRIM(RTRIM(V.[Unit]))) LIKE ''%[0-9]T''
                         THEN LEFT(UPPER(LTRIM(RTRIM(V.[Unit]))), LEN(UPPER(LTRIM(RTRIM(V.[Unit])))) - 1) ELSE UPPER(LTRIM(RTRIM(V.[Unit]))) END) = P.UnitKey
                       OR UPPER(LTRIM(RTRIM(V.[Unit]))) = P.UnitKey;');
        IF OBJECT_ID('dbo.OpenWorkOrders', 'U') IS NOT NULL
            EXEC (N'UPDATE P SET OpenWO = W.C FROM #PM P JOIN (SELECT UPPER(LTRIM(RTRIM([Unit]))) AS U, COUNT(*) AS C FROM dbo.OpenWorkOrders
                     GROUP BY UPPER(LTRIM(RTRIM([Unit])))) W
                     ON W.U = P.UnitKey OR (W.U LIKE ''%[0-9]T'' AND LEFT(W.U, LEN(W.U) - 1) = P.UnitKey);');

        BEGIN TRANSACTION;
        DELETE FROM dbo.DataCoverageUnitStatus;
        INSERT INTO dbo.DataCoverageUnitStatus (Kind, UnitKey, InAssetList, AssetActive, TMTNumber, TMTType, TMTStatus, FirstSeen, LastSeen,
                                                AnnualDueDate, WorstDuePct, WorstPM, OpenWorkOrders)
        SELECT U.Kind, LEFT(U.UnitKey, 20),
               CASE WHEN U.Kind = 'Truck' AND F.UnitKey IS NOT NULL THEN 1 WHEN U.Kind = 'Trailer' AND A.Number IS NOT NULL THEN 1 ELSE 0 END,
               CASE WHEN U.Kind = 'Truck' THEN ISNULL(F.IsActive, 0) ELSE ISNULL(A.IsActive, 0) END,
               T.TMTNumber, T.TMTType, T.TMTStatus,
               CASE WHEN U.Kind = 'Truck' THEN UD.F ELSE TD.F END,
               CASE WHEN U.Kind = 'Truck' THEN UD.L ELSE TD.L END,
               P.AnnualDue, P.WorstPct, P.WorstPM, P.OpenWO
        FROM #US U
        LEFT JOIN #Fleet F ON U.Kind = 'Truck' AND F.UnitKey = U.UnitKey
        LEFT JOIN #TA A ON U.Kind = 'Trailer' AND A.Number = U.UnitKey
        LEFT JOIN #TMT T ON T.Kind = U.Kind AND T.UnitKey = U.UnitKey
        LEFT JOIN #PM P ON P.UnitKey = U.UnitKey
        OUTER APPLY (SELECT MIN(CovDate) AS F, MAX(CovDate) AS L FROM dbo.DataCoverageUnitDay X
                     WHERE U.Kind = 'Truck' AND X.UnitKey = U.UnitKey
                       AND (Legs | PSGps | PNetGps | PerformX | Inspection | SpeedGauge | Dispatch | Fuel | Gate | Duty | Login | Alarm | Wash | TmtMeter) = 1) UD
        OUTER APPLY (SELECT MIN(CovDate) AS F, MAX(CovDate) AS L FROM dbo.DataCoverageTrailerDay X
                     WHERE U.Kind = 'Trailer' AND X.TrailerKey = U.UnitKey
                       AND (Legs | TrailerEvents | PSGps | Inspection | Wash | Gate) = 1) TD;
        COMMIT TRANSACTION;
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
        PRINT 'Fleet status skipped: ' + ERROR_MESSAGE();
    END CATCH

    /* ==== Weekly / monthly reports: who should be in the latest ones ==== */
    BEGIN TRY
        CREATE TABLE #RF (Feed varchar(40) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, Kind varchar(6) COLLATE DATABASE_DEFAULT NOT NULL,
                          FromTable varchar(60) NOT NULL, ExpectRule varchar(12) NOT NULL, DefaultDays int NOT NULL,
                          Available bit NOT NULL, Message nvarchar(400) NULL);
        CREATE TABLE #RK (Feed varchar(40) COLLATE DATABASE_DEFAULT NOT NULL, PeriodStart date NULL, PeriodEnd date NOT NULL,
                          K varchar(30) COLLATE DATABASE_DEFAULT NOT NULL);
        DECLARE @feed varchar(40), @rq nvarchar(max);
        DECLARE @Feeds TABLE (Ord int, Feed varchar(40), Kind varchar(6), FromTable varchar(60), ExpectRule varchar(12), DefaultDays int,
                              Guard bit, Q nvarchar(max));
        -- Q fills #RK (Feed, PeriodStart or NULL = from the previous period, PeriodEnd, K)
        INSERT INTO @Feeds VALUES
        (1, 'PeopleNet Driver Summary', 'Driver', 'PNetDriverData', 'Seen before', 7,
            CASE WHEN OBJECT_ID('dbo.PNetDriverData', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''PeopleNet Driver Summary'', NULL, ReportDate, UPPER(LTRIM(RTRIM(DriverIDAlpha)))
              FROM dbo.PNetDriverData WHERE ReportDate IS NOT NULL AND NULLIF(LTRIM(RTRIM(DriverIDAlpha)), '''') IS NOT NULL;'),
        (2, 'SpeedGauge driver weekly', 'Driver', 'SpeedGaugeDriverTrend', 'All worked', 7,
            CASE WHEN OBJECT_ID('dbo.SpeedGaugeDriverTrend', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''SpeedGauge driver weekly'', DATEADD(day, -6, PeriodEnd), PeriodEnd, UPPER(TMWDriverID)
              FROM dbo.SpeedGaugeDriverTrend WHERE Frequency = ''weekly'' AND TMWDriverID IS NOT NULL;'),
        (3, 'SpeedGauge driver monthly', 'Driver', 'SpeedGaugeDriverTrend', 'All worked', 31,
            CASE WHEN OBJECT_ID('dbo.SpeedGaugeDriverTrend', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''SpeedGauge driver monthly'', NULL, PeriodEnd, UPPER(TMWDriverID)
              FROM dbo.SpeedGaugeDriverTrend WHERE Frequency = ''monthly'' AND TMWDriverID IS NOT NULL;'),
        (4, 'SpeedGauge vehicle weekly', 'Unit', 'SpeedGaugeVehicleSummary', 'All worked', 7,
            CASE WHEN OBJECT_ID('dbo.SpeedGaugeVehicleSummary', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''SpeedGauge vehicle weekly'', DATEADD(day, -6, PeriodEnd), PeriodEnd, UPPER(LTRIM(RTRIM(Vehicle)))
              FROM dbo.SpeedGaugeVehicleSummary WHERE Frequency = ''weekly'';'),
        (5, 'SpeedGauge vehicle monthly', 'Unit', 'SpeedGaugeVehicleSummary', 'All worked', 31,
            CASE WHEN OBJECT_ID('dbo.SpeedGaugeVehicleSummary', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''SpeedGauge vehicle monthly'', NULL, PeriodEnd, UPPER(LTRIM(RTRIM(Vehicle)))
              FROM dbo.SpeedGaugeVehicleSummary WHERE Frequency = ''monthly'';'),
        (6, 'Fuel tax grid', 'Unit', 'FuelTaxData', 'All worked', 31,
            CASE WHEN OBJECT_ID('dbo.FuelTaxData', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''Fuel tax grid'', PeriodStartDate, PeriodEndDate, UPPER(LTRIM(RTRIM(VehicleNumber)))
              FROM dbo.FuelTaxData WHERE PeriodStartDate IS NOT NULL AND PeriodEndDate IS NOT NULL AND NULLIF(LTRIM(RTRIM(VehicleNumber)), '''') IS NOT NULL;'),
        (7, 'Fuel detail (card file)', 'Unit', 'FuelDetail', 'All worked', 31,
            CASE WHEN OBJECT_ID('dbo.FuelDetail', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''Fuel detail (card file)'', M, DATEADD(day, -1, DATEADD(month, 1, M)), K
              FROM (SELECT CAST(DATEADD(month, DATEDIFF(month, 0, PurchaseDate), 0) AS date) AS M, UPPER(LTRIM(RTRIM(VehicleNumber))) AS K
                    FROM dbo.FuelDetail WHERE PurchaseDate IS NOT NULL AND NULLIF(LTRIM(RTRIM(VehicleNumber)), '''') IS NOT NULL) X;'),
        (8, 'PTO rebate', 'Unit', 'PTORebateMonthly', 'Seen before', 31,
            CASE WHEN OBJECT_ID('dbo.PTORebateMonthly', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''PTO rebate'', RebateMonth, DATEADD(day, -1, DATEADD(month, 1, RebateMonth)), UPPER(LTRIM(RTRIM(Unit)))
              FROM dbo.PTORebateMonthly;'),
        (9, 'Broker fuel (settlements)', 'Unit', 'BrokerPayFuel', 'Seen before', 14,
            CASE WHEN OBJECT_ID('dbo.BrokerPayFuel', 'U') IS NOT NULL THEN 1 ELSE 0 END,
            N'INSERT INTO #RK SELECT DISTINCT ''Broker fuel (settlements)'', NULL, PayPeriodEnd, UPPER(LTRIM(RTRIM(Unit))) FROM dbo.BrokerPayFuel;');

        DECLARE f CURSOR LOCAL FAST_FORWARD FOR SELECT Feed, Q FROM @Feeds WHERE Guard = 1 ORDER BY Ord;
        OPEN f; FETCH NEXT FROM f INTO @feed, @rq;
        WHILE @@FETCH_STATUS = 0
        BEGIN
            BEGIN TRY
                EXEC sp_executesql @rq;
                INSERT INTO #RF SELECT Feed, Kind, FromTable, ExpectRule, DefaultDays, 1, NULL FROM @Feeds WHERE Feed = @feed;
            END TRY
            BEGIN CATCH
                SET @err = ERROR_MESSAGE();
                INSERT INTO #RF SELECT Feed, Kind, FromTable, ExpectRule, DefaultDays, 0, @err FROM @Feeds WHERE Feed = @feed;
            END CATCH
            FETCH NEXT FROM f INTO @feed, @rq;
        END
        CLOSE f; DEALLOCATE f;
        INSERT INTO #RF SELECT Feed, Kind, FromTable, ExpectRule, DefaultDays, 0, N'table not found' FROM @Feeds WHERE Guard = 0;

        -- unit numbers as elsewhere; trucks only (trailer rows on these reports are ignored)
        UPDATE R SET K = LEFT(R.K, LEN(R.K) - 1) FROM #RK R JOIN #RF F ON F.Feed = R.Feed WHERE F.Kind = 'Unit' AND R.K LIKE '%[0-9]T';
        DELETE FROM #RK WHERE K = '';
        -- PeopleNet driver IDs -> TMW IDs; then known assets only
        UPDATE R SET K = M.TMW FROM #RK R JOIN #PMap M ON M.PNet = R.K WHERE R.Feed = 'PeopleNet Driver Summary';
        DELETE R FROM #RK R JOIN #RF F ON F.Feed = R.Feed
        WHERE F.Kind = 'Unit' AND NOT EXISTS (SELECT 1 FROM #Fleet FL WHERE FL.UnitKey = R.K);
        IF EXISTS (SELECT 1 FROM #KD)
            DELETE R FROM #RK R JOIN #RF F ON F.Feed = R.Feed
            WHERE F.Kind = 'Driver' AND NOT EXISTS (SELECT 1 FROM #KD K WHERE K.DriverID = R.K);
        -- point-dated reports: the period runs from the day after the previous report
        UPDATE R SET PeriodStart = ISNULL(DATEADD(day, 1, PV.PrevEnd), DATEADD(day, 1 - F.DefaultDays, R.PeriodEnd))
        FROM #RK R JOIN #RF F ON F.Feed = R.Feed
        OUTER APPLY (SELECT MAX(R2.PeriodEnd) AS PrevEnd FROM #RK R2 WHERE R2.Feed = R.Feed AND R2.PeriodEnd < R.PeriodEnd) PV
        WHERE R.PeriodStart IS NULL;

        DECLARE @MinUnit date, @MinDrv date;
        SELECT @MinUnit = MIN(CovDate) FROM dbo.DataCoverageUnitDay;
        SELECT @MinDrv = MIN(CovDate) FROM dbo.DataCoverageDriverDay;

        CREATE TABLE #RP (Feed varchar(40) COLLATE DATABASE_DEFAULT NOT NULL, Kind varchar(6) COLLATE DATABASE_DEFAULT NOT NULL,
                          PeriodStart date NOT NULL, PeriodEnd date NOT NULL, ExpectRule varchar(12) NOT NULL);
        INSERT INTO #RP
        SELECT Feed, Kind, PeriodStart, PeriodEnd, ExpectRule
        FROM (SELECT P.Feed, F.Kind, P.PeriodStart, P.PeriodEnd, F.ExpectRule,
                     ROW_NUMBER() OVER (PARTITION BY P.Feed ORDER BY P.PeriodEnd DESC) AS rn
              FROM (SELECT DISTINCT Feed, PeriodStart, PeriodEnd FROM #RK) P JOIN #RF F ON F.Feed = P.Feed) X
        WHERE rn <= 6
          AND PeriodStart >= CASE WHEN Kind = 'Unit' THEN @MinUnit ELSE @MinDrv END;

        BEGIN TRANSACTION;
        DELETE FROM dbo.DataCoverageReport;
        ;WITH W AS (    -- worked days per period (trucks: active fleet units)
            SELECT P.Feed, P.PeriodStart, P.PeriodEnd, P.ExpectRule, U.UnitKey AS K, COUNT(*) AS Days
            FROM #RP P
            JOIN dbo.DataCoverageUnitDay U ON U.CovDate >= P.PeriodStart AND U.CovDate <= P.PeriodEnd
             AND (U.Legs | U.Inspection | U.PSMoved | U.PNetMoved | U.Duty) = 1
            JOIN #Fleet FL ON FL.UnitKey = U.UnitKey AND FL.IsActive = 1
            WHERE P.Kind = 'Unit'
            GROUP BY P.Feed, P.PeriodStart, P.PeriodEnd, P.ExpectRule, U.UnitKey
            UNION ALL
            SELECT P.Feed, P.PeriodStart, P.PeriodEnd, P.ExpectRule, D.DriverID, COUNT(*)
            FROM #RP P
            JOIN dbo.DataCoverageDriverDay D ON D.CovDate >= P.PeriodStart AND D.CovDate <= P.PeriodEnd
             AND (D.Legs | D.PSGps | D.PNetGps | D.Inspection | D.Duty | D.DailyTime) = 1
            WHERE P.Kind = 'Driver'
            GROUP BY P.Feed, P.PeriodStart, P.PeriodEnd, P.ExpectRule, D.DriverID
        ), K AS (
            SELECT Feed, PeriodStart, PeriodEnd, ExpectRule, K FROM W
            UNION
            SELECT P.Feed, P.PeriodStart, P.PeriodEnd, P.ExpectRule, R.K
            FROM #RP P JOIN #RK R ON R.Feed = P.Feed AND R.PeriodEnd = P.PeriodEnd
        )
        INSERT INTO dbo.DataCoverageReport (Feed, Kind, PeriodStart, PeriodEnd, K, WorkedDays, Expected, InReport)
        SELECT K.Feed, MAX(P.Kind), K.PeriodStart, K.PeriodEnd, LEFT(K.K, 30), ISNULL(MAX(W.Days), 0),
               CASE WHEN MAX(W.Days) > 0
                     AND (K.ExpectRule = 'All worked'
                          OR EXISTS (SELECT 1 FROM #RK R2 WHERE R2.Feed = K.Feed AND R2.K = K.K AND R2.PeriodEnd <= K.PeriodEnd)) THEN 1 ELSE 0 END,
               CASE WHEN EXISTS (SELECT 1 FROM #RK R WHERE R.Feed = K.Feed AND R.PeriodEnd = K.PeriodEnd AND R.K = K.K) THEN 1 ELSE 0 END
        FROM K
        JOIN #RP P ON P.Feed = K.Feed AND P.PeriodEnd = K.PeriodEnd
        LEFT JOIN W ON W.Feed = K.Feed AND W.PeriodEnd = K.PeriodEnd AND W.K = K.K
        GROUP BY K.Feed, K.PeriodStart, K.PeriodEnd, K.ExpectRule, K.K;

        DELETE FROM dbo.DataCoverageReportFeed;
        INSERT INTO dbo.DataCoverageReportFeed (Feed, Kind, FromTable, ExpectRule, Available, LatestPeriodEnd, PrevPeriodEnd, CadenceDays,
                                                Periods, RefreshedAt, Message)
        SELECT F.Feed, F.Kind, F.FromTable, F.ExpectRule, F.Available, L.Latest, PV.Prev,
               ISNULL(DATEDIFF(day, PV.Prev, L.Latest), F.DefaultDays), L.Periods, GETDATE(), F.Message
        FROM #RF F
        OUTER APPLY (SELECT MAX(R.PeriodEnd) AS Latest, COUNT(DISTINCT R.PeriodEnd) AS Periods FROM #RK R WHERE R.Feed = F.Feed) L
        OUTER APPLY (SELECT MAX(R.PeriodEnd) AS Prev FROM #RK R WHERE R.Feed = F.Feed AND R.PeriodEnd < L.Latest) PV;
        COMMIT TRANSACTION;
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
        PRINT 'Report check skipped: ' + ERROR_MESSAGE();
    END CATCH

    BEGIN TRY
        EXEC dbo.usp_DataCoverageDriverStatusRefresh;
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
        PRINT 'Driver status skipped: ' + ERROR_MESSAGE();
    END CATCH

    SELECT @From AS WindowFrom, @To AS WindowTo,
           (SELECT COUNT(*) FROM dbo.DataCoverageUnitDay WHERE CovDate >= @From) AS UnitDays,
           (SELECT COUNT(*) FROM dbo.DataCoverageDriverDay WHERE CovDate >= @From) AS DriverDays,
           (SELECT COUNT(*) FROM dbo.DataCoverageTrailerDay WHERE CovDate >= @From) AS TrailerDays;
END
GO
