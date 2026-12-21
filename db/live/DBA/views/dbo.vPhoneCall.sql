CREATE VIEW dbo.vPhoneCall
AS
/* One row per call (CdrDate + CallKey). See 01_PhoneCall.sql for Outcome / TalkSec.
   CallerName (2026-12-12): the outside party's name, inbound or outbound: Manual, then Driver list, then this
   call's caller ID name (when a real name), then the name an earlier inbound call from the number showed
   ('Earlier caller ID': names outbound calls too). CallerNameFrom says which.                                    */
SELECT G.CdrDate, G.CallKey, G.StartTime, G.EndTime, G.Direction,
       G.CallingNumber, G.CallingName, G.ExternalNumber,
       CASE WHEN K.Source IN ('Manual', 'Driver list') THEN K.Name
            WHEN G.Direction = 'Inbound' AND N.RealName = 1 THEN G.CallingName
            ELSE K.Name END AS CallerName,
       CAST(CASE WHEN K.Source IN ('Manual', 'Driver list') THEN K.Source
                 WHEN G.Direction = 'Inbound' AND N.RealName = 1 THEN 'Caller ID'
                 WHEN K.Name IS NOT NULL THEN 'Earlier caller ID' END AS varchar(20)) AS CallerNameFrom,
       G.DID,
       CASE G.DID WHEN '6666' THEN 'Main line' WHEN '' THEN NULL ELSE 'Direct ' + G.DID END AS Line,
       G.RingGroup, G.FirstDestination,
       G.SrcExtension, SE.Name AS SrcName,
       A.DstExtension AS AnsweredBy, AE.Name AS AnsweredByName,
       CASE WHEN G.Direction = 'Feature' THEN 'Feature code'
            WHEN A.DstExtension IS NOT NULL THEN 'Answered'
            WHEN G.Direction = 'Outbound' AND G.AnyAnswered = 1 THEN 'Answered'
            WHEN G.Direction = 'Inbound'  AND G.AnyAnswered = 1 THEN 'Voicemail or menu'
            WHEN G.Direction = 'Inbound' THEN 'Missed'
            ELSE 'No answer' END AS Outcome,
       CASE WHEN A.DstExtension IS NOT NULL THEN A.DurationSec
            WHEN G.Direction = 'Outbound' AND G.AnyAnswered = 1 THEN G.MaxAnsweredSec END AS TalkSec,
       G.Legs, G.ExtensionsRung
FROM (
    SELECT P.CdrDate, P.CallKey, MIN(P.CallTime) AS StartTime,
           MAX(DATEADD(second, ISNULL(P.DurationSec, 0), P.CallTime)) AS EndTime,
           MAX(P.Direction) AS Direction,
           MAX(P.CallingNumber) AS CallingNumber, MAX(P.CallingName) AS CallingName, MAX(P.ExternalNumber) AS ExternalNumber,
           MAX(ISNULL(P.DID, '')) AS DID, MAX(NULLIF(P.RingGroup, '')) AS RingGroup,
           MAX(P.SrcExtension) AS SrcExtension,
           (SELECT TOP 1 F.Destination FROM dbo.PhoneCall F WHERE F.CdrDate = P.CdrDate AND F.CallKey = P.CallKey
            ORDER BY F.CallTime, F.PhoneCallID) AS FirstDestination,
           MAX(CASE WHEN P.Status = 'ANSWERED' THEN 1 ELSE 0 END) AS AnyAnswered,
           MAX(CASE WHEN P.Status = 'ANSWERED' THEN P.DurationSec END) AS MaxAnsweredSec,
           COUNT(*) AS Legs,
           COUNT(DISTINCT P.DstExtension) AS ExtensionsRung
    FROM dbo.PhoneCall P
    GROUP BY P.CdrDate, P.CallKey
) G
OUTER APPLY (SELECT TOP 1 L.DstExtension, L.DurationSec FROM dbo.PhoneCall L
             WHERE L.CdrDate = G.CdrDate AND L.CallKey = G.CallKey AND L.Status = 'ANSWERED' AND L.DstExtension IS NOT NULL
             ORDER BY L.DurationSec DESC, L.CallTime) A
LEFT JOIN dbo.PhoneExtension SE ON SE.Extension = G.SrcExtension
LEFT JOIN dbo.PhoneExtension AE ON AE.Extension = A.DstExtension
LEFT JOIN dbo.vPhoneContact K ON K.PhoneNumber = G.ExternalNumber
CROSS APPLY (SELECT CASE WHEN NULLIF(LTRIM(RTRIM(G.CallingName)), N'') IS NULL THEN 0
                         WHEN G.CallingName LIKE N'%anonymous%' OR G.CallingName LIKE N'%unknown%' OR G.CallingName LIKE N'%private%' THEN 0
                         WHEN REPLACE(REPLACE(REPLACE(REPLACE(G.CallingName, N'+', N''), N' ', N''), N'-', N''), N'.', N'') NOT LIKE N'%[^0-9]%' THEN 0
                         ELSE 1 END AS RealName) N;
GO
