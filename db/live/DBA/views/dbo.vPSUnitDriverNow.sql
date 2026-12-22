CREATE VIEW dbo.vPSUnitDriverNow
AS
SELECT
    X.PowerUnit,
    CAST(CASE WHEN X.EventType = 'Login' THEN 1 ELSE 0 END AS bit) AS LoggedIn,
    X.DriverUsername, X.DriverFirstName, X.DriverLastName,
    X.EventType     AS LastEvent,                    -- Login / Logout
    X.EffectiveAtLocal AS LastEventLocal,
    X.City, X.StateCode, X.OdometerMiles
FROM (
    SELECT G.*, ROW_NUMBER() OVER (PARTITION BY G.PowerUnit ORDER BY G.EffectiveAtUTC DESC, G.PSLoginID DESC) AS rn
    FROM dbo.PSLogin AS G
    WHERE G.EventType IN ('Login', 'Logout')
      AND ISNULL(G.RecordStatus, 'Active') = 'Active'
      AND ISNULL(G.PowerUnit, N'') <> N''
) AS X
WHERE X.rn = 1;
GO
