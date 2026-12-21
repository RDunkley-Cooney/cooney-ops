-- READ ONLY. Units 874 and 876 have yard pump fills with no card row, and the same month has card rows with no pump row.
-- Are those the SAME fills (card booked under another unit number)? List both side by side, sorted by date, and compare the litres.
USE DBA;
DECLARE @From date = '2026-01-01', @To date = '2026-01-31';

-- A. Card rows with no pump fill (the "No pump row" ones): date, litres, unit and card as the card file has them
SELECT * FROM dbo.vFuelYardMatchDetail
WHERE MatchStatus = 'No pump row' AND ProductType = 'Diesel' AND MonthStart >= DATEADD(day, 1 - DAY(@From), @From) AND MonthStart <= @To
ORDER BY COALESCE(CardDate, PumpDateTime);

-- B. Pump fills for 874 and 876 with no card row, in date order
SELECT * FROM dbo.vFuelYardMatchDetail
WHERE MatchStatus = 'No card row' AND UPPER(LTRIM(RTRIM(VehicleNumber))) IN ('874', '876') AND PumpDateTime >= @From AND PumpDateTime < DATEADD(day, 1, @To)
ORDER BY PumpDateTime;

-- C. The card rows ever recorded for units 874 and 876 (where and when the card file last saw them)
SELECT TOP (40) PurchaseDate, VehicleNumber, Location, FuelType, Litres, TotalCost FROM dbo.FuelDetail
WHERE UPPER(LTRIM(RTRIM(VehicleNumber))) IN ('874', '876') ORDER BY PurchaseDate DESC;
