/*
    36_PetroPassPriceCheck.sql   (2026-12-24)   Run on CnySQL1 / DBA, after 34 and before the Intranet files.  Safe to re-run.

    Our Petro-Canada purchases against Petro-Canada's price lists, for External Stations.
      1. dbo.FuelStationAddress      which station (site number) an address on a purchase is. The purchase reports give an address, the price lists a site.
                                     Matched on house number + city. From the declined report's site numbers, or the station's name (Note says which).
      2. dbo.vFuelPetroPassFill      each purchase with its station and the listed price. ListPrice is NULL when no list covers that moment.

    Which list: one of that day or later whose price was already in effect at the purchase (EffectiveAt), the nearest one. So a DEF price in effect since
    June covers every DEF purchase since June, and a Monday list covers the weekend only when the price hasn't changed since.

    Not on Data Health yet: first see that Petro-Canada bills by the list (dbo.vFuelPriceCheck and FUEL_PRICE_CHECK stay Ultramar's).
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Addresses ========================================================= */
IF OBJECT_ID('dbo.FuelStationAddress', 'U') IS NULL
    CREATE TABLE dbo.FuelStationAddress (
        Supplier varchar(20)   NOT NULL,
        HouseNo  varchar(20)   NOT NULL,
        City     varchar(60)   NOT NULL,
        Site     varchar(20)   NOT NULL,
        Note     nvarchar(200) NULL,
        CONSTRAINT PK_FuelStationAddress PRIMARY KEY (Supplier, HouseNo, City)
    );
GO
INSERT INTO dbo.FuelStationAddress (Supplier, HouseNo, City, Site, Note)
SELECT 'PetroPass', N.HouseNo, N.City, N.Site, N.Note
FROM (          SELECT '5715' AS HouseNo, 'ST ISIDORE' AS City, '22763' AS Site, N'Declined report' AS Note
      UNION ALL SELECT '615',  'MILTON',      '42456', N'Declined report'
      UNION ALL SELECT '3515', 'COOKSTOWN',   '22712', N'Declined report'
      UNION ALL SELECT '1586', 'KINGSTON',    '42537', N'Declined report'
      UNION ALL SELECT '2475', 'BOWMANVILLE', '22726', N'Declined report'
      UNION ALL SELECT '3070', 'SUDBURY',     '42509', N'Declined report'
      UNION ALL SELECT '6086', 'MISSISSAUGA', '33250', N'Declined report'
      UNION ALL SELECT '7300', 'MISSISSAUGA', '42511', N'Declined report'
      UNION ALL SELECT '120',  'CONCORD',     '42457', N'Declined report'
      UNION ALL SELECT '555',  'CLARKSON',    '42468', N'Declined report'
      UNION ALL SELECT '5402', 'ORO MEDONTE', '41329', N'Declined report (Orillia Petro Pass)'
      UNION ALL SELECT '740',  'HAMILTON',    '42475', N'Declined report'
      UNION ALL SELECT '9301', 'VAUGHAN',     '42478', N'Declined report'
      UNION ALL SELECT '1',    'SUMMERSTOWN', '42506', N'By name: only Summerstown station'
      UNION ALL SELECT '349',  'HAMILTON',    '92010', N'By name: Hamilton-Kenora Ave'
      UNION ALL SELECT '1750', 'PICKERING',   '42379', N'By name: only Pickering station on the list'
      UNION ALL SELECT '1741', 'SARNIA',      '42467', N'By name: only Sarnia station on the list') N
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelStationAddress A WHERE A.Supplier = 'PetroPass' AND A.HouseNo = N.HouseNo AND A.City = N.City);
GO

/* ===== 2. Purchases with their station and listed price ===================== */
IF OBJECT_ID('dbo.vFuelPetroPassFill', 'V') IS NOT NULL DROP VIEW dbo.vFuelPetroPassFill;
GO
CREATE VIEW dbo.vFuelPetroPassFill
AS
SELECT F.FuelTransactionID, F.TransDate, F.TransDateTime, F.CardNumber, F.VehicleNumber, F.ProductType, F.Litres, F.Amount, F.Location, F.City, F.Province,
       A.Site, N.SiteName, L.PriceDate AS ListDate, L.PriceAfterTax AS ListPrice, CAST(ROUND(F.Amount / F.Litres, 4) AS decimal(9, 4)) AS PaidPrice,
       CAST(F.Amount - ROUND(F.Litres * L.PriceAfterTax, 2) AS decimal(12, 2)) AS Diff,
       CASE WHEN L.PriceAfterTax IS NULL THEN NULL
            WHEN ABS(F.Amount - ROUND(F.Litres * L.PriceAfterTax, 2)) <= 0.10 THEN 'Match'
            WHEN F.Amount > F.Litres * L.PriceAfterTax THEN 'Over' ELSE 'Under' END AS PriceStatus
FROM dbo.FuelTransaction F
LEFT JOIN dbo.FuelStationAddress A ON A.Supplier = 'PetroPass' AND A.HouseNo = LEFT(LTRIM(F.Location), CHARINDEX(' ', LTRIM(F.Location) + ' ') - 1) AND A.City = LTRIM(RTRIM(F.City))
OUTER APPLY (SELECT TOP (1) P.SiteName FROM dbo.FuelStationPrice P WHERE P.Supplier = 'PetroPass' AND P.Site = A.Site ORDER BY P.PriceDate DESC) N
OUTER APPLY (SELECT TOP (1) P.PriceDate, P.PriceAfterTax FROM dbo.FuelStationPrice P
             WHERE P.Supplier = 'PetroPass' AND P.Site = A.Site AND P.ProductName = F.ProductType AND P.PriceDate >= F.TransDate
               AND P.EffectiveAt <= ISNULL(F.TransDateTime, F.TransDate)
             ORDER BY P.PriceDate) L
WHERE F.Source = 'PetroPass' AND F.IsFraud = 0 AND F.Litres > 0 AND F.Amount IS NOT NULL;
GO

/* ===== Grants =============================================================== */
GRANT SELECT ON dbo.vFuelPetroPassFill TO report_ro;
GRANT SELECT ON dbo.FuelStationAddress TO report_ro;
GO

/* ===== A look: how Petro-Canada's bills compare. Paste this back ============ */
SELECT ProductType, ISNULL(CAST(PriceStatus AS varchar(30)), 'No list for that day') AS Result, COUNT(*) AS Fills, SUM(CASE WHEN Site IS NULL THEN 1 ELSE 0 END) AS NoStation,
       CONVERT(varchar(10), MIN(TransDate), 120) AS FirstDay, CONVERT(varchar(10), MAX(TransDate), 120) AS LastDay,
       MIN(PaidPrice) AS LowPaid, MAX(PaidPrice) AS HighPaid, MIN(ListPrice) AS LowList, MAX(ListPrice) AS HighList, SUM(Diff) AS Diff
FROM dbo.vFuelPetroPassFill WHERE TransDate >= '20261115'
GROUP BY ProductType, ISNULL(CAST(PriceStatus AS varchar(30)), 'No list for that day') ORDER BY ProductType, 2;
GO
