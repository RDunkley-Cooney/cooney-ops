CREATE VIEW dbo.vSpeedGaugeDriverScoreNow
AS
SELECT V.*
FROM dbo.vSpeedGaugeDriverScore V
WHERE V.Period = (SELECT MAX(S2.Period) FROM dbo.SpeedGaugeDriverScore S2 WHERE S2.DriverID = V.SpeedGaugeDriverID);
GO
