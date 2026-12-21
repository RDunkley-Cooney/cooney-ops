-- READ ONLY. Units 874 and 876 vs card units 823 and 814: find where the pump-to-card match is built, and what the asset list says about these four units.
USE DBA;
-- 1. The four units on the asset list (all columns)
SELECT * FROM dbo.VehicleAssetInfo WHERE LTRIM(RTRIM(Number)) IN ('814', '823', '874', '876');

-- 2. Every view / procedure / function whose text mentions FuelYardCardMatch or vFuelYardMatchDetail, with its definition
SELECT o.type_desc, o.name, OBJECT_DEFINITION(o.object_id) AS Definition
FROM sys.objects o
WHERE o.type IN ('V', 'P', 'FN', 'IF', 'TF')
  AND (OBJECT_DEFINITION(o.object_id) LIKE '%FuelYardCardMatch%' OR o.name IN ('vFuelYardMatchDetail', 'vFuelYardMonthCheck', 'vFuelYardTrans'))
ORDER BY o.name;

-- 3. Is there a unit cross-reference table already?
SELECT t.name AS TableName, c.name AS ColumnName FROM sys.tables t JOIN sys.columns c ON c.object_id = t.object_id
WHERE t.name LIKE '%Xref%' OR t.name LIKE '%Alias%' OR t.name LIKE '%Renumber%' OR c.name LIKE '%PreviousNumber%' OR c.name LIKE '%OldNumber%' OR c.name LIKE '%FormerNumber%'
ORDER BY t.name, c.column_id;
