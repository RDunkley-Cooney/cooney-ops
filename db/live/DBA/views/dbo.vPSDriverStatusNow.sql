CREATE VIEW dbo.vPSDriverStatusNow
AS
SELECT DriverUsername, DriverFirstName, DriverLastName, [Status], StatusLabel,
       EffectiveAtLocal AS SinceLocal, DurationMinutes AS MinutesInStatus,
       PowerUnit, City, StateCode, Latitude, Longitude
FROM (
    SELECT L.*, ROW_NUMBER() OVER (PARTITION BY L.DriverUsername ORDER BY L.EffectiveAtUTC DESC, L.PSDutyStatusID DESC) AS rn
    FROM dbo.vPSDriverLog AS L
    WHERE L.RecordKind = 'Status' AND L.EffectiveAtUTC <= DATEADD(minute, 5, SYSUTCDATETIME())
) AS X
WHERE X.rn = 1;
GO
