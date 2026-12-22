CREATE VIEW dbo.vOntario511FeedStatus
AS
SELECT F.Feed, F.ExpectedEveryMin, F.LastAttemptAt, F.LastSuccessAt, F.LastRows, F.LastStatus, F.LastMessage,
       DATEDIFF(minute, F.LastSuccessAt, GETDATE()) AS MinutesSinceSuccess,
       CAST(CASE WHEN F.LastSuccessAt IS NULL THEN 1
                 WHEN DATEDIFF(minute, F.LastSuccessAt, GETDATE()) > 3 * ISNULL(F.ExpectedEveryMin, 15) THEN 1
                 ELSE 0 END AS bit) AS IsStale
FROM dbo.Ontario511Feed F
WHERE F.Feed NOT LIKE '[_]%';
GO
