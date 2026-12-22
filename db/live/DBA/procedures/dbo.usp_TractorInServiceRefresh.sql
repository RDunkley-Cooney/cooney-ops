CREATE PROCEDURE dbo.usp_TractorInServiceRefresh
AS
BEGIN
    -- Each source on its own: one that can't be reached leaves the dates it gave before. Returns one row per source.
    SET NOCOUNT ON;
    CREATE TABLE #T (UnitNumber varchar(20) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, InService date NULL, Retired date NULL);
    DECLARE @r TABLE (Source varchar(10), Result varchar(400));

    -- TMW (SRVSQL, Transit_Live.dbo.tractorprofile): needs SELECT for report_ro (18a_SourceGrant_Tractor.sql on SRVSQL)
    BEGIN TRY
        EXEC (N'INSERT INTO #T (UnitNumber, InService, Retired)
                SELECT U, MIN(S), MAX(R) FROM (
                    SELECT CAST(CASE WHEN UPPER(LTRIM(RTRIM(trc_number))) LIKE ''%[0-9]T''
                                     THEN LEFT(UPPER(LTRIM(RTRIM(trc_number))), LEN(LTRIM(RTRIM(trc_number))) - 1)
                                     ELSE UPPER(LTRIM(RTRIM(trc_number))) END AS varchar(20)) AS U,
                           CAST(CASE WHEN trc_startdate > ''19500101'' AND trc_startdate < ''20491231'' THEN trc_startdate END AS date) AS S,
                           CAST(CASE WHEN trc_retiredate > ''19500101'' AND trc_retiredate < ''20491231'' THEN trc_retiredate END AS date) AS R
                    FROM OPENQUERY(SRVSQL_Reporting, ''SELECT trc_number, trc_startdate, trc_retiredate FROM [Transit_Live].[dbo].[tractorprofile]'')
                ) X WHERE U <> '''' AND U <> ''UNKNOWN'' GROUP BY U;');
        MERGE dbo.TractorInService AS D
        USING #T AS S ON D.UnitNumber = S.UnitNumber
        WHEN MATCHED THEN UPDATE SET TMWInService = S.InService, TMWRetired = S.Retired, RefreshedAt = GETDATE()
        WHEN NOT MATCHED THEN INSERT (UnitNumber, TMWInService, TMWRetired) VALUES (S.UnitNumber, S.InService, S.Retired);
        INSERT INTO @r VALUES ('TMW', CAST((SELECT COUNT(*) FROM #T) AS varchar(10)) + ' tractors, '
                                      + CAST((SELECT COUNT(*) FROM #T WHERE InService IS NOT NULL) AS varchar(10)) + ' with an in-service date');
    END TRY
    BEGIN CATCH
        INSERT INTO @r VALUES ('TMW', 'Not read: ' + LEFT(ERROR_MESSAGE(), 380));
    END CATCH
    TRUNCATE TABLE #T;

    -- TMT (TMWAMS on this server): tractors only
    BEGIN TRY
        IF OBJECT_ID('TMWAMS.dbo.VIEW_UNITS') IS NULL RAISERROR('TMWAMS.dbo.VIEW_UNITS not found', 16, 1);
        EXEC (N'INSERT INTO #T (UnitNumber, InService)
                SELECT U, MIN(S) FROM (
                    SELECT CAST(CASE WHEN UPPER(RTRIM(LTRIM(UNITNUMBER))) LIKE ''%[0-9]T''
                                     THEN LEFT(UPPER(RTRIM(LTRIM(UNITNUMBER))), LEN(RTRIM(LTRIM(UNITNUMBER))) - 1)
                                     ELSE UPPER(RTRIM(LTRIM(UNITNUMBER))) END AS varchar(20)) AS U,
                           CAST(INSERVICE AS date) AS S
                    FROM TMWAMS.dbo.VIEW_UNITS WHERE RTRIM([TYPE]) = ''TRACTOR''
                ) X WHERE U <> '''' GROUP BY U;');
        MERGE dbo.TractorInService AS D
        USING #T AS S ON D.UnitNumber = S.UnitNumber
        WHEN MATCHED THEN UPDATE SET TMTInService = S.InService, RefreshedAt = GETDATE()
        WHEN NOT MATCHED THEN INSERT (UnitNumber, TMTInService) VALUES (S.UnitNumber, S.InService);
        INSERT INTO @r VALUES ('TMT', CAST((SELECT COUNT(*) FROM #T) AS varchar(10)) + ' tractors, '
                                      + CAST((SELECT COUNT(*) FROM #T WHERE InService IS NOT NULL) AS varchar(10)) + ' with an in-service date');
    END TRY
    BEGIN CATCH
        INSERT INTO @r VALUES ('TMT', 'Not read: ' + LEFT(ERROR_MESSAGE(), 380));
    END CATCH

    -- copy onto the vehicle list (only changed rows)
    IF OBJECT_ID('dbo.VehicleAssetInfo', 'U') IS NOT NULL AND COL_LENGTH('dbo.VehicleAssetInfo', 'In Service') IS NOT NULL
    BEGIN TRY
        EXEC (N'UPDATE V SET [In Service] = X.InService, [Retired] = X.Retired
                FROM dbo.VehicleAssetInfo V
                CROSS APPLY (SELECT CAST(CASE WHEN UPPER(LTRIM(RTRIM(V.[Number]))) LIKE ''%[0-9]T''
                                              THEN LEFT(UPPER(LTRIM(RTRIM(V.[Number]))), LEN(LTRIM(RTRIM(V.[Number]))) - 1)
                                              ELSE UPPER(LTRIM(RTRIM(V.[Number]))) END AS varchar(20)) AS U) K
                JOIN (SELECT UnitNumber, COALESCE(TMWInService, TMTInService) AS InService, TMWRetired AS Retired
                      FROM dbo.TractorInService) X ON X.UnitNumber = K.U
                WHERE ISNULL(V.[In Service], ''19000101'') <> ISNULL(X.InService, ''19000101'')
                   OR ISNULL(V.[Retired], ''19000101'') <> ISNULL(X.Retired, ''19000101'');');
        INSERT INTO @r VALUES ('Vehicles', CAST(@@ROWCOUNT AS varchar(10)) + ' VehicleAssetInfo row(s) updated');
    END TRY
    BEGIN CATCH
        INSERT INTO @r VALUES ('Vehicles', 'Not updated: ' + LEFT(ERROR_MESSAGE(), 380));
    END CATCH

    SELECT Source, Result FROM @r;
END
GO
