CREATE VIEW dbo.vPNetOIFeedStatus
AS
SELECT F.Feed, F.LastPacketID, F.ExpectedEveryMin, F.LastAttemptAt, F.LastSuccessAt, F.LastPackets, F.LastStatus, F.LastMessage,
       DATEDIFF(minute, F.LastSuccessAt, GETDATE()) AS MinutesSinceSuccess,
       CAST(CASE WHEN F.LastSuccessAt IS NULL OR DATEDIFF(minute, F.LastSuccessAt, GETDATE()) > 3 * ISNULL(F.ExpectedEveryMin, 60)
                 THEN 1 ELSE 0 END AS bit) AS IsStale,
       (SELECT COUNT(*) FROM dbo.PNetOIRawPacket R WHERE R.Feed = F.Feed) AS PacketsStored,
       (SELECT MAX(R.ReceivedAt) FROM dbo.PNetOIRawPacket R WHERE R.Feed = F.Feed) AS LastPacketAt
FROM dbo.PNetOIFeed F;
GO
