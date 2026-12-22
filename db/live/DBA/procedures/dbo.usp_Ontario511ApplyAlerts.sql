CREATE PROCEDURE dbo.usp_Ontario511ApplyAlerts
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Now datetime = GETDATE(), @New int, @Upd int, @Cleared int;

    SELECT @Upd = COUNT(*) FROM dbo.Ontario511AlertStage S JOIN dbo.Ontario511Alert A ON A.AlertID = S.AlertID
    WHERE A.ClearedAt IS NOT NULL OR ISNULL(A.LastUpdatedUnix, -1) <> ISNULL(S.LastUpdatedUnix, -1)
       OR ISNULL(A.Message, N'') <> ISNULL(S.Message, N'');

    UPDATE A SET Message = S.Message, Notes = S.Notes, StartAt = S.StartAt, EndAt = S.EndAt, LastUpdatedAt = S.LastUpdatedAt,
        LastUpdatedUnix = S.LastUpdatedUnix, Regions = S.Regions, HighImportance = S.HighImportance,
        SendNotification = S.SendNotification, LastSeenAt = @Now, ClearedAt = NULL
    FROM dbo.Ontario511Alert A JOIN dbo.Ontario511AlertStage S ON S.AlertID = A.AlertID;

    INSERT INTO dbo.Ontario511Alert (AlertID, Message, Notes, StartAt, EndAt, LastUpdatedAt, LastUpdatedUnix, Regions,
        HighImportance, SendNotification, FirstSeenAt, LastSeenAt, ClearedAt)
    SELECT S.AlertID, S.Message, S.Notes, S.StartAt, S.EndAt, S.LastUpdatedAt, S.LastUpdatedUnix, S.Regions,
           S.HighImportance, S.SendNotification, @Now, @Now, NULL
    FROM dbo.Ontario511AlertStage S
    WHERE NOT EXISTS (SELECT 1 FROM dbo.Ontario511Alert A WHERE A.AlertID = S.AlertID);
    SET @New = @@ROWCOUNT;

    UPDATE A SET ClearedAt = @Now
    FROM dbo.Ontario511Alert A
    WHERE A.ClearedAt IS NULL AND NOT EXISTS (SELECT 1 FROM dbo.Ontario511AlertStage S WHERE S.AlertID = A.AlertID);
    SET @Cleared = @@ROWCOUNT;

    SELECT @New AS NewAlerts, @Upd AS UpdatedAlerts, @Cleared AS Cleared,
           (SELECT COUNT(*) FROM dbo.Ontario511Alert WHERE ClearedAt IS NULL) AS InFeed;
END
GO
