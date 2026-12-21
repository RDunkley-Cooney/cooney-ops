CREATE VIEW dbo.vSpeedGaugeFeedStatus
AS
SELECT Feed, ExpectedEveryMin, LastAttemptAt, LastSuccessAt, LastRows, LastStatus, LastMessage,
       DATEDIFF(minute, LastSuccessAt, GETDATE()) AS MinutesSinceSuccess,
       CAST(CASE WHEN Feed = 'score_history' THEN 0          -- one-time job: runs only while drivers lack history
                 WHEN LastSuccessAt IS NULL OR DATEDIFF(minute, LastSuccessAt, GETDATE()) > 3 * ISNULL(ExpectedEveryMin, 1440)
                 THEN 1 ELSE 0 END AS bit) AS IsStale
FROM dbo.SpeedGaugeFeed
WHERE Feed NOT LIKE '[_]%';
GO
