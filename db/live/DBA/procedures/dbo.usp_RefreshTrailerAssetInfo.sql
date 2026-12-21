CREATE PROCEDURE dbo.usp_RefreshTrailerAssetInfo
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @StartTime datetime2 = SYSDATETIME();
    DECLARE @RowCount  int;
    DECLARE @ErrorMsg  nvarchar(max);
    DECLARE @TaskNumber int = 13;      -- Task tables: see script 25 / 26
    DECLARE @TaskMsg   nvarchar(4000);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'TrailerAssetInfo refresh';

    BEGIN TRY
        BEGIN TRANSACTION;

            ;WITH Src AS (
                SELECT
                    LEFT(RTRIM(U.UNITNUMBER), 10)                                   AS Number,
                    LEFT(RTRIM(U.MAKE), 20)                                         AS Make,
                    LEFT(RTRIM(U.[TYPE]), 20)                                       AS [Type],
                    U.MODELYEAR                                                     AS [Year],
                    CASE RTRIM(U.COMPANYUNIT) WHEN 'Y' THEN 'Company'
                                              WHEN 'N' THEN 'Not Owned' END         AS Owned,
                    CAST(CASE WHEN RTRIM(U.STATUS) = 'ACTIVE' THEN 1 ELSE 0 END AS bit) AS Active,
                    LEFT(RTRIM(U.SERIALNO), 30)                                     AS SerialNumber,
                    CAST(U.INSERVICE AS date)                                       AS InService,
                    -- one row per number: an ACTIVE row first, then the newest
                    ROW_NUMBER() OVER (PARTITION BY RTRIM(U.UNITNUMBER)
                                       ORDER BY CASE WHEN RTRIM(U.STATUS) = 'ACTIVE' THEN 0 ELSE 1 END,
                                                U.UNITID DESC)                      AS rn
                FROM TMWAMS.dbo.VIEW_UNITS AS U
                WHERE RTRIM(U.[TYPE]) IN ('TRAILER', 'TANKER')
            )
            MERGE dbo.TrailerAssetInfo AS T
            USING (SELECT * FROM Src WHERE rn = 1) AS S
                ON T.Number = S.Number
            -- 1. New unit: add it.
            WHEN NOT MATCHED BY TARGET THEN
                INSERT (Number, Make, [Type], [Year], Owned, Active,
                        [Serial Number], [In Service])
                VALUES (S.Number, S.Make, S.[Type], S.[Year], S.Owned, S.Active,
                        S.SerialNumber, S.InService)
            -- 2. Known unit whose TMT status disagrees: follow TMT (enable or disable).
            WHEN MATCHED AND T.Active <> S.Active THEN
                UPDATE SET T.Active = S.Active, T.[Refreshed At] = SYSDATETIME()
            -- 3. Known unit that has disappeared from TMT: inactivate.
            WHEN NOT MATCHED BY SOURCE AND T.Active = 1 THEN
                UPDATE SET T.Active = 0, T.[Refreshed At] = SYSDATETIME();

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'TrailerAssetInfo: ' + CAST(@RowCount AS varchar(20)) + ' row(s) added or changed.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'TrailerAssetInfo refresh';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;

        RAISERROR('usp_RefreshTrailerAssetInfo failed: %s', 16, 1, @ErrorMsg);   -- so the SQL Agent job reports failure
    END CATCH
END
GO
