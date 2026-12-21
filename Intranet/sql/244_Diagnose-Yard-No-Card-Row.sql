-- READ ONLY (changes nothing). Why do some yard pump fills have no card row?  Run in SSMS against DBA; change the dates below.
-- It answers three questions, one result set each:
--   1. Does the card file cover the whole period?  (card rows per month, by Location)
--   2. Does each unit with an unmatched fill ever show up in the card file, and where?
--   3. For each unmatched fill: is there a card row for the same unit within 3 days (wrong date / wrong litres), or none at all?
USE DBA;
DECLARE @From date = '2026-01-01', @To date = '2026-01-31';

-- 1. Card file coverage: rows, first and last purchase date, per Location per month
SELECT CONVERT(char(7), PurchaseDate, 120) AS Mth, Location, COUNT(*) AS CardRows, MIN(PurchaseDate) AS FirstDate, MAX(PurchaseDate) AS LastDate, SUM(Litres) AS CardLitres
FROM dbo.FuelDetail WHERE PurchaseDate >= DATEADD(month, -2, @From) AND PurchaseDate < DATEADD(day, 1, @To)
GROUP BY CONVERT(char(7), PurchaseDate, 120), Location ORDER BY Mth, Location;

-- 2. Units with an unmatched yard fill: how many unmatched fills, and where the card file has ever seen the unit (whole table)
;WITH U AS (
  SELECT UPPER(LTRIM(RTRIM(VehicleNumber))) AS Unit, COUNT(*) AS NoCardFills, SUM(PumpLitres) AS PumpLitres, MIN(PumpDateTime) AS FirstFill, MAX(PumpDateTime) AS LastFill
  FROM dbo.vFuelYardMatchDetail WHERE MatchStatus = 'No card row' AND PumpDateTime >= @From AND PumpDateTime < DATEADD(day, 1, @To) GROUP BY UPPER(LTRIM(RTRIM(VehicleNumber))))
SELECT u.Unit, u.NoCardFills, u.PumpLitres, u.FirstFill, u.LastFill,
       (SELECT COUNT(*) FROM dbo.FuelDetail f WHERE UPPER(LTRIM(RTRIM(f.VehicleNumber))) = u.Unit) AS CardRowsEver,
       (SELECT COUNT(*) FROM dbo.FuelDetail f WHERE UPPER(LTRIM(RTRIM(f.VehicleNumber))) = u.Unit AND f.PurchaseDate >= @From AND f.PurchaseDate < DATEADD(day, 1, @To)) AS CardRowsInPeriod,
       STUFF((SELECT DISTINCT ', ' + f.Location FROM dbo.FuelDetail f WHERE UPPER(LTRIM(RTRIM(f.VehicleNumber))) = u.Unit AND f.PurchaseDate >= @From AND f.PurchaseDate < DATEADD(day, 1, @To) FOR XML PATH('')), 1, 2, '') AS CardLocationsInPeriod
FROM U u ORDER BY u.NoCardFills DESC;

-- 3. Each unmatched fill with the closest card rows for the same unit (3 days either side, any Location)
SELECT d.PumpDateTime, d.Site, d.VehicleNumber, d.Account, d.PumpLitres,
       f.PurchaseDate AS CardDate, f.Location AS CardLocation, f.Litres AS CardLitres, f.FuelType AS CardFuelType,
       CASE WHEN f.PurchaseDate IS NULL THEN 'No card row for this unit within 3 days'
            WHEN ABS(f.Litres - d.PumpLitres) <= 2 THEN 'Same litres, different date/location - check the date or site on one side'
            ELSE 'Card row nearby with different litres' END AS Finding
FROM dbo.vFuelYardMatchDetail d
OUTER APPLY (SELECT TOP (3) f1.PurchaseDate, f1.Location, f1.Litres, f1.FuelType FROM dbo.FuelDetail f1
             WHERE UPPER(LTRIM(RTRIM(f1.VehicleNumber))) = UPPER(LTRIM(RTRIM(d.VehicleNumber)))
               AND f1.PurchaseDate >= DATEADD(day, -3, CAST(d.PumpDateTime AS date)) AND f1.PurchaseDate <= DATEADD(day, 3, CAST(d.PumpDateTime AS date))
             ORDER BY ABS(DATEDIFF(minute, f1.PurchaseDate, d.PumpDateTime))) f
WHERE d.MatchStatus = 'No card row' AND d.PumpDateTime >= @From AND d.PumpDateTime < DATEADD(day, 1, @To)
ORDER BY d.VehicleNumber, d.PumpDateTime;
