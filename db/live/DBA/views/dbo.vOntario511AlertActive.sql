CREATE VIEW dbo.vOntario511AlertActive
AS
SELECT A.AlertID, A.Message, A.Notes, A.StartAt, A.EndAt, A.LastUpdatedAt, A.Regions, A.HighImportance, A.SendNotification,
       CAST(CASE WHEN A.StartAt IS NULL OR A.StartAt <= GETDATE() THEN 1 ELSE 0 END AS bit) AS IsCurrent,
       A.FirstSeenAt, A.LastSeenAt
FROM dbo.Ontario511Alert A
WHERE A.ClearedAt IS NULL AND (A.EndAt IS NULL OR A.EndAt > GETDATE());
GO
