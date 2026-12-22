CREATE VIEW dbo.vTMWBlocking
AS
SELECT DATEADD(minute, DATEDIFF(minute, 0, B.CapturedAt), 0) AS [Minute],
       COUNT(DISTINCT CASE WHEN B.[Role] = 'Blocked' THEN B.SessionID END) AS BlockedSessions,
       MAX(CASE WHEN B.[Role] = 'Blocked' THEN B.WaitSec END) AS LongestWaitSec,
       MAX(CASE WHEN B.[Role] = 'Blocker' AND ISNULL(B.BlockedBy, 0) = 0 THEN B.LoginName END) AS HeadBlockerLogin,
       MAX(CASE WHEN B.[Role] = 'Blocker' AND ISNULL(B.BlockedBy, 0) = 0 THEN B.HostName END) AS HeadBlockerHost,
       MAX(CASE WHEN B.[Role] = 'Blocker' AND ISNULL(B.BlockedBy, 0) = 0 THEN B.ProgramName END) AS HeadBlockerProgram,
       MAX(CASE WHEN B.[Role] = 'Blocker' AND ISNULL(B.BlockedBy, 0) = 0 THEN LEFT(B.SqlText, 200) END) AS HeadBlockerSql,
       CAST(MAX(CASE WHEN B.[Role] = 'Blocker' AND B.IsOurs = 1 THEN 1 ELSE 0 END) AS bit) AS OursInvolved
FROM dbo.TMWBlockingSnapshot AS B
GROUP BY DATEADD(minute, DATEDIFF(minute, 0, B.CapturedAt), 0);
GO
