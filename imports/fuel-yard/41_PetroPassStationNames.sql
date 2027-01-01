/*
    41_PetroPassStationNames.sql   (2027-01-01)   Run on CnySQL1 / DBA.  Safe to re-run.

    Some PetroPass purchases have the PDF's page footer stuck to their station ("5715 STE CATHERINE STREET 26-Nov-2026 08:41 Page: 13 / 16 Purchase
    Details by Date"): the last purchase on a page whose address went on to a second line. This cuts the footer off. Only Location changes; the litres,
    amounts and dates were right. The import of 2027-01-01 (second version) no longer does this.
    Grids: 1 the rows put right, before and after; 2 PetroPass stations that still look odd (none expected); 3 truck 870 around the Mississauga fill of Oct 10.
*/
USE [DBA];
GO
SET NOCOUNT ON;
DECLARE @Done TABLE (ID int, TransDate date, CardNumber varchar(30), Before varchar(300), After varchar(300));

UPDATE F
SET Location = RTRIM(LEFT(F.Location, C.Pos - 1)), UpdatedAt = GETDATE()
OUTPUT inserted.FuelTransactionID, inserted.TransDate, inserted.CardNumber, deleted.Location, inserted.Location INTO @Done
FROM dbo.FuelTransaction F
CROSS APPLY (SELECT MIN(X.P) AS Pos FROM (
                SELECT PATINDEX('% [0-9]-[a-z][a-z][a-z]-20[0-9][0-9]%', F.Location) AS P
      UNION ALL SELECT PATINDEX('% [0-9][0-9]-[a-z][a-z][a-z]-20[0-9][0-9]%', F.Location)
      UNION ALL SELECT PATINDEX('% Page: [0-9]%', F.Location)
      UNION ALL SELECT PATINDEX('% Purchase Details by%', F.Location)) X WHERE X.P > 1) C
WHERE F.Source = 'PetroPass' AND C.Pos IS NOT NULL;

SELECT '1 Put right' AS Grid, ID, TransDate, CardNumber, Before, After FROM @Done ORDER BY TransDate, ID;

SELECT '2 Still odd' AS Grid, Location, City, Province, COUNT(*) AS Purchases, MIN(FuelTransactionID) AS FirstID
FROM dbo.FuelTransaction
WHERE Source = 'PetroPass' AND (Location LIKE '%[0-9]:[0-9][0-9]%' OR Location LIKE '%Page%[0-9]%/%' OR Location LIKE '%Details by%' OR Location LIKE '%-20[0-9][0-9]%' OR LEN(Location) > 60)
GROUP BY Location, City, Province ORDER BY COUNT(*) DESC;

SELECT '3 Truck 870, Oct 10' AS Grid, GPSDateTime, GPSSpeed, Location, Latitude, Longitude, DriverName
FROM dbo.vGPSPosition
WHERE VehicleNumber = '870' AND GPSDateTime >= '20261010 11:45' AND GPSDateTime < '20261010 12:30'
ORDER BY GPSDateTime;
GO
