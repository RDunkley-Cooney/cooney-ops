CREATE VIEW dbo.vPhoneCallDaily
AS
SELECT C.CdrDate, C.Direction, C.Outcome, COUNT(*) AS Calls, SUM(ISNULL(C.TalkSec, 0)) AS TalkSec
FROM dbo.vPhoneCall C
GROUP BY C.CdrDate, C.Direction, C.Outcome;
GO
