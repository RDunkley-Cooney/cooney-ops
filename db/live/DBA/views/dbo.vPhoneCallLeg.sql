CREATE VIEW dbo.vPhoneCallLeg
AS
SELECT P.PhoneCallID, P.CdrDate, P.CallTime, P.CallKey, P.Direction, P.Status, P.DurationSec,
       P.Source, P.CallingNumber, P.CallingName, P.ExternalNumber, P.DID, P.RingGroup, P.Destination,
       P.SrcExtension, SE.Name AS SrcName, P.DstExtension, DE.Name AS DstName,
       P.SrcChannel, P.DstChannel, P.AccountCode, P.SourceFile, P.LoadedAt,
       CASE WHEN K.Source IN ('Manual', 'Driver list') THEN K.Name
            WHEN P.Direction = 'Inbound' AND N.RealName = 1 THEN P.CallingName
            ELSE K.Name END AS CallerName,
       CAST(CASE WHEN K.Source IN ('Manual', 'Driver list') THEN K.Source
                 WHEN P.Direction = 'Inbound' AND N.RealName = 1 THEN 'Caller ID'
                 WHEN K.Name IS NOT NULL THEN 'Earlier caller ID' END AS varchar(20)) AS CallerNameFrom
FROM dbo.PhoneCall P
LEFT JOIN dbo.PhoneExtension SE ON SE.Extension = P.SrcExtension
LEFT JOIN dbo.PhoneExtension DE ON DE.Extension = P.DstExtension
LEFT JOIN dbo.vPhoneContact K ON K.PhoneNumber = P.ExternalNumber
CROSS APPLY (SELECT CASE WHEN NULLIF(LTRIM(RTRIM(P.CallingName)), N'') IS NULL THEN 0
                         WHEN P.CallingName LIKE N'%anonymous%' OR P.CallingName LIKE N'%unknown%' OR P.CallingName LIKE N'%private%' THEN 0
                         WHEN REPLACE(REPLACE(REPLACE(REPLACE(P.CallingName, N'+', N''), N' ', N''), N'-', N''), N'.', N'') NOT LIKE N'%[^0-9]%' THEN 0
                         ELSE 1 END AS RealName) N;
GO
