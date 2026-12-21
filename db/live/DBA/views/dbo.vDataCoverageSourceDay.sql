CREATE VIEW dbo.vDataCoverageSourceDay
AS
SELECT CAST('Unit' AS varchar(7)) AS Kind, X.CovDate, DATENAME(weekday, X.CovDate) AS DayName, X.Source, X.Expected,
       SUM(X.Present) AS Present, SUM(X.W) AS Worked,
       SUM(CASE WHEN X.W = 1 THEN X.Present ELSE 0 END) AS PresentOfWorked,
       SUM(X.Missing) AS Missing,
       CAST(CASE WHEN SUM(X.W) > 0 THEN 100.0 * SUM(CASE WHEN X.W = 1 THEN X.Present ELSE 0 END) / SUM(X.W) END AS decimal(5, 1)) AS PresentOfWorkedPct,
       CAST(CASE WHEN SUM(X.Present) = 0 THEN 1 ELSE 0 END AS bit) AS FeedDown
FROM (
    SELECT U.CovDate, CAST(U.Worked AS int) AS W, S.Source, S.Present, S.Missing,
           CAST(CASE WHEN S.BaseExpected = 1
                      AND NOT EXISTS (SELECT 1 FROM dbo.DataCoverageSourceSetting R
                                      WHERE R.Kind = 'Unit' AND R.Src = S.Src AND R.Retired = 1
                                        AND ISNULL(R.RetiredOn, '19000101') <= U.CovDate) THEN 1 ELSE 0 END AS bit) AS Expected
    FROM dbo.vDataCoverageUnitDay U
    CROSS APPLY (VALUES
    ('TMW legs', 'Legs', CAST(1 AS bit), CAST(U.Legs AS int), CAST(U.MissingLegs AS int)),
    ('PS GPS', 'PSGps', CAST(1 AS bit), CAST(U.PSGps AS int), CAST(U.MissingPSGps AS int)),
    ('PNet GPS', 'PNetGps', CAST(1 AS bit), CAST(U.PNetGps AS int), CAST(U.MissingPNetGps AS int)),
    ('PerformX', 'PerformX', CAST(1 AS bit), CAST(U.PerformX AS int), CAST(U.MissingPerformX AS int)),
    ('Inspection', 'Inspection', CAST(1 AS bit), CAST(U.Inspection AS int), CAST(U.MissingInspection AS int)),
    ('SpeedGauge', 'SpeedGauge', CAST(1 AS bit), CAST(U.SpeedGauge AS int), CAST(U.MissingSpeedGauge AS int)),
    ('Duty status', 'Duty', CAST(1 AS bit), CAST(U.Duty AS int), CAST(U.MissingDuty AS int)),
    ('PS login', 'Login', CAST(0 AS bit), CAST(U.Login AS int), 0),
    ('Dispatch', 'Dispatch', CAST(0 AS bit), CAST(U.Dispatch AS int), 0),
    ('Fuel', 'Fuel', CAST(0 AS bit), CAST(U.Fuel AS int), 0),
    ('Gate', 'Gate', CAST(0 AS bit), CAST(U.Gate AS int), 0),
    ('PNet alarm', 'Alarm', CAST(0 AS bit), CAST(U.Alarm AS int), 0),
    ('Wash', 'Wash', CAST(0 AS bit), CAST(U.Wash AS int), 0),
    ('TMT work order', 'WorkOrder', CAST(0 AS bit), CAST(U.WorkOrder AS int), 0),
    ('TMT meter', 'TmtMeter', CAST(0 AS bit), CAST(U.TmtMeter AS int), 0)
    ) AS S (Source, Src, BaseExpected, Present, Missing)
) X
GROUP BY X.CovDate, X.Source, X.Expected
UNION ALL
SELECT CAST('Driver' AS varchar(7)) AS Kind, X.CovDate, DATENAME(weekday, X.CovDate) AS DayName, X.Source, X.Expected,
       SUM(X.Present) AS Present, SUM(X.W) AS Worked,
       SUM(CASE WHEN X.W = 1 THEN X.Present ELSE 0 END) AS PresentOfWorked,
       SUM(X.Missing) AS Missing,
       CAST(CASE WHEN SUM(X.W) > 0 THEN 100.0 * SUM(CASE WHEN X.W = 1 THEN X.Present ELSE 0 END) / SUM(X.W) END AS decimal(5, 1)) AS PresentOfWorkedPct,
       CAST(CASE WHEN SUM(X.Present) = 0 THEN 1 ELSE 0 END AS bit) AS FeedDown
FROM (
    SELECT D.CovDate, CAST(D.Worked AS int) AS W, S.Source, S.Present, S.Missing,
           CAST(CASE WHEN S.BaseExpected = 1
                      AND NOT EXISTS (SELECT 1 FROM dbo.DataCoverageSourceSetting R
                                      WHERE R.Kind = 'Driver' AND R.Src = S.Src AND R.Retired = 1
                                        AND ISNULL(R.RetiredOn, '19000101') <= D.CovDate) THEN 1 ELSE 0 END AS bit) AS Expected
    FROM dbo.vDataCoverageDriverDay D
    CROSS APPLY (VALUES
    ('TMW legs', 'Legs', CAST(1 AS bit), CAST(D.Legs AS int), CAST(D.MissingLegs AS int)),
    ('PS GPS', 'PSGps', CAST(1 AS bit), CAST(D.PSGps AS int), CAST(D.MissingPSGps AS int)),
    ('PNet GPS', 'PNetGps', CAST(1 AS bit), CAST(D.PNetGps AS int), CAST(D.MissingPNetGps AS int)),
    ('PerformX', 'PerformX', CAST(1 AS bit), CAST(D.PerformX AS int), CAST(D.MissingPerformX AS int)),
    ('Inspection', 'Inspection', CAST(1 AS bit), CAST(D.Inspection AS int), CAST(D.MissingInspection AS int)),
    ('Duty status', 'Duty', CAST(1 AS bit), CAST(D.Duty AS int), CAST(D.MissingDuty AS int)),
    ('Daily time', 'DailyTime', CAST(1 AS bit), CAST(D.DailyTime AS int), CAST(D.MissingDailyTime AS int)),
    ('PS login', 'Login', CAST(0 AS bit), CAST(D.Login AS int), 0),
    ('Violation', 'Violation', CAST(0 AS bit), CAST(D.Violation AS int), 0),
    ('SpeedGauge', 'SpeedGauge', CAST(0 AS bit), CAST(D.SpeedGauge AS int), 0),
    ('Gate', 'Gate', CAST(0 AS bit), CAST(D.Gate AS int), 0)
    ) AS S (Source, Src, BaseExpected, Present, Missing)
) X
GROUP BY X.CovDate, X.Source, X.Expected
UNION ALL
SELECT CAST('Trailer' AS varchar(7)) AS Kind, X.CovDate, DATENAME(weekday, X.CovDate) AS DayName, X.Source, X.Expected,
       SUM(X.Present) AS Present, SUM(X.W) AS Worked,
       SUM(CASE WHEN X.W = 1 THEN X.Present ELSE 0 END) AS PresentOfWorked,
       SUM(X.Missing) AS Missing,
       CAST(CASE WHEN SUM(X.W) > 0 THEN 100.0 * SUM(CASE WHEN X.W = 1 THEN X.Present ELSE 0 END) / SUM(X.W) END AS decimal(5, 1)) AS PresentOfWorkedPct,
       CAST(CASE WHEN SUM(X.Present) = 0 THEN 1 ELSE 0 END AS bit) AS FeedDown
FROM (
    SELECT T.CovDate, CAST(T.Worked AS int) AS W, S.Source, S.Present, S.Missing,
           CAST(CASE WHEN S.BaseExpected = 1
                      AND NOT EXISTS (SELECT 1 FROM dbo.DataCoverageSourceSetting R
                                      WHERE R.Kind = 'Trailer' AND R.Src = S.Src AND R.Retired = 1
                                        AND ISNULL(R.RetiredOn, '19000101') <= T.CovDate) THEN 1 ELSE 0 END AS bit) AS Expected
    FROM dbo.vDataCoverageTrailerDay T
    CROSS APPLY (VALUES
    ('TMW legs', 'Legs', CAST(1 AS bit), CAST(T.Legs AS int), CAST(T.MissingLegs AS int)),
    ('PS GPS', 'PSGps', CAST(1 AS bit), CAST(T.PSGps AS int), CAST(T.MissingPSGps AS int)),
    ('Inspection', 'Inspection', CAST(1 AS bit), CAST(T.Inspection AS int), CAST(T.MissingInspection AS int)),
    ('TMW hook / drop', 'TrailerEvents', CAST(0 AS bit), CAST(T.TrailerEvents AS int), 0),
    ('TMT work order', 'WorkOrder', CAST(0 AS bit), CAST(T.WorkOrder AS int), 0),
    ('Wash', 'Wash', CAST(0 AS bit), CAST(T.Wash AS int), 0),
    ('Gate', 'Gate', CAST(0 AS bit), CAST(T.Gate AS int), 0)
    ) AS S (Source, Src, BaseExpected, Present, Missing)
) X
GROUP BY X.CovDate, X.Source, X.Expected;
GO
