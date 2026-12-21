/*
    dbo.usp_RefreshTrailerAssetInfo -- keeps dbo.TrailerAssetInfo in step with
    TMT (TMWAMS.dbo.VIEW_UNITS on this server). Run on CnySQL1.

    What it does (and nothing more):
      1. ADDS a unit that is in TMT but not in the table yet, with all the TMT
         fields filled in. On an empty table the first run therefore
         populates every TRAILER and TANKER unit.
      2. Sets Active = 0 on a unit that is Active = 1 in the table but is no
         longer ACTIVE in TMT (REPORTS ONLY, INACTIVE, any other status) or
         has disappeared from TMT.

    It does NOT update any other field on an existing unit (make, model, year,
    owned, serial number and so on are looked after in another tool), and it
    never reactivates a unit: Active only goes 1 -> 0 here. To bring a unit
    back, set Active = 1 by hand; the load will leave it alone unless TMT
    still shows it as not ACTIVE, in which case the next run inactivates it
    again.

    A unit that exists only in your table (added by hand, not in TMT) will be
    set inactive by rule 2, because it is "missing from TMT".

    Mapping used for new units (assumptions flagged -- see DEPLOY_NOTES.md):
      Number        UNITNUMBER
      Make          MAKE (TMT code, e.g. RAGLA, BEDAR, TREMC)
      Axles         not loaded (stays NULL; filled in by hand)
      Type          TYPE (TRAILER or TANKER)
      Year          MODELYEAR
      Owned         COMPANYUNIT: Y -> Company, N -> Not Owned   (assumption)
      Active        1 only when STATUS = ACTIVE
      Serial Number SERIALNO
      In Service    INSERVICE
    [Refreshed At] is when the row was added or last inactivated by this load.

    The row count logged is the number of units added plus units
    inactivated on that run (0 on a quiet night).

    Logs to the shared Task tables as task 13 (Start Task / log line / End Task /
    TaskHeader status) -- see script 25.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.usp_RefreshTrailerAssetInfo', 'P') IS NOT NULL
    DROP PROCEDURE dbo.usp_RefreshTrailerAssetInfo;
GO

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
                    ROW_NUMBER() OVER (PARTITION BY RTRIM(U.UNITNUMBER)
                                       ORDER BY U.UNITID DESC)                      AS rn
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
            -- 2a. Known unit, still active here but no longer ACTIVE in TMT: inactivate only.
            WHEN MATCHED AND T.Active = 1 AND S.Active = 0 THEN
                UPDATE SET T.Active = 0, T.[Refreshed At] = SYSDATETIME()
            -- 2b. Known unit that has disappeared from TMT: inactivate only.
            WHEN NOT MATCHED BY SOURCE AND T.Active = 1 THEN
                UPDATE SET T.Active = 0, T.[Refreshed At] = SYSDATETIME();

            SET @RowCount = @@ROWCOUNT;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'TrailerAssetInfo: ' + CAST(@RowCount AS varchar(20)) + ' row(s) loaded.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'TrailerAssetInfo refresh';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;


        THROW;  -- re-raise so the SQL Agent job reports failure
    END CATCH
END
GO

-- The Agent job runs as reporting_svc, which does not own this proc.
GRANT EXECUTE ON dbo.usp_RefreshTrailerAssetInfo TO [reporting_svc];
GO
