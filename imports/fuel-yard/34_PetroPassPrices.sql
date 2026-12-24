/*
    34_PetroPassPrices.sql   (2026-12-24)   Run on CnySQL1 / DBA, after 27 and before the new Import-FuelYard.ps1.  Safe to re-run.

    Petro-Canada's Petro-Pass price lists (.csv, one for diesel and one for DEF, Ontario and Quebec) join Ultramar's prices in dbo.FuelStationPrice,
    Supplier 'PetroPass', PriceDate = the list's "As of" day.
      1. Columns for the parts Petro-Canada gives: FET, RoadTax (provincial fuel tax / carbon / urban), PriceExSalesTax, EffectiveAt
      2. dbo.vFuelStationPrice (script 27's): the Sunday / Monday rule is Ultramar's only; the price before sales tax is Petro-Canada's own
      3. Both lists are due every weekday by 17:00, from Monday Dec 28, 2026

    Petro-Canada lists prices before GST / HST and QST. PriceAfterTax is worked out by the import (ON 13%, QC 5% + 9.975%).
    Purchases are not compared with these prices yet (dbo.vFuelPriceCheck stays Ultramar's). The second list below is for working that out.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Columns =========================================================== */
IF COL_LENGTH('dbo.FuelStationPrice', 'FET') IS NULL
    ALTER TABLE dbo.FuelStationPrice ADD FET decimal(9, 4) NULL, RoadTax decimal(9, 4) NULL, PriceExSalesTax decimal(9, 4) NULL, EffectiveAt datetime NULL;
GO

/* ===== 2. View ============================================================== */
IF OBJECT_ID('dbo.vFuelStationPrice', 'V') IS NOT NULL DROP VIEW dbo.vFuelStationPrice;
GO
CREATE VIEW dbo.vFuelStationPrice
AS
-- Ultramar bills Sunday and Monday at Saturday's price (script 27). DATEDIFF(day, '19000101', date) % 7: 0 = Monday, 6 = Sunday, whatever DATEFIRST is
SELECT P.Supplier, P.PriceDate, P.Site, P.SiteName, P.Province, P.ProductName, P.PriceBeforeTax, P.TaxTotal, P.PriceAfterTax,
       B.PriceDate AS BilledFrom, B.PriceAfterTax AS BilledPrice,
       CASE WHEN B.PriceExSalesTax IS NOT NULL THEN B.PriceExSalesTax
            WHEN B.Province = 'ON' THEN CAST(ROUND(B.PriceAfterTax / 1.13, 4) AS decimal(9, 4))
            WHEN B.Province = 'QC' THEN CAST(ROUND(B.PriceAfterTax / 1.14975, 4) AS decimal(9, 4)) END AS BilledBeforeSalesTax,
       P.FET, P.RoadTax, P.EffectiveAt
FROM dbo.FuelStationPrice P
LEFT JOIN dbo.FuelStationPrice B ON B.Supplier = P.Supplier AND B.Site = P.Site AND B.ProductName = P.ProductName AND B.TaxTotal > 0
     AND B.PriceDate = DATEADD(day, CASE WHEN P.Supplier <> 'Ultramar' THEN 0 WHEN DATEDIFF(day, '19000101', P.PriceDate) % 7 = 6 THEN -1
                                         WHEN DATEDIFF(day, '19000101', P.PriceDate) % 7 = 0 THEN -2 ELSE 0 END, P.PriceDate);
GO
GRANT SELECT ON dbo.vFuelStationPrice TO report_ro;
GO

/* ===== 3. Schedule ========================================================== */
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'PETROPASS_PRICES')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('PETROPASS_PRICES', N'Petro-Canada diesel prices', 'Import', 31, 'File', N'PETROPASS_PRICES_DIESEL%', 'Weekdays', NULL, NULL, 0, '17:00', 1, 0, 1, '20261228',
            N'Pulled daily (Rob 2026-12-24). The import renames the file PetroPass_Prices_Diesel_<as of date>.');
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'PETROPASS_PRICES_DEF')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('PETROPASS_PRICES_DEF', N'Petro-Canada DEF prices', 'Import', 31, 'File', N'PETROPASS_PRICES_DEF%', 'Weekdays', NULL, NULL, 0, '17:00', 1, 0, 1, '20261228',
            N'Pulled daily (Rob 2026-12-24). The import renames the file PetroPass_Prices_DEF_<as of date>.');
GO

/* ===== A look: 2 rows expected ============================================== */
SELECT ExpectID, FeedName, Frequency, DueTime, StartDate FROM dbo.FeedExpectation WHERE ExpectID LIKE 'PETROPASS[_]PRICES%' ORDER BY ExpectID;

/* ===== Where we buy from Petro-Canada: paste this one back ================== */
SELECT F.Location, F.City, F.Province, F.ProductType, F.ProductName, COUNT(*) AS Fills, CONVERT(varchar(10), MAX(F.TransDate), 120) AS LastFill,
       MIN(F.PriceBeforeTax) AS LowBeforeTax, MAX(F.PriceBeforeTax) AS HighBeforeTax,
       CAST(MIN(F.SubTotal / F.Litres) AS decimal(9, 4)) AS LowSubTotalPerL, CAST(MAX(F.SubTotal / F.Litres) AS decimal(9, 4)) AS HighSubTotalPerL
FROM dbo.FuelTransaction F
WHERE F.Source = 'PetroPass' AND F.Litres > 0 AND F.TransDate >= '20261115'
GROUP BY F.Location, F.City, F.Province, F.ProductType, F.ProductName
ORDER BY COUNT(*) DESC;
GO
