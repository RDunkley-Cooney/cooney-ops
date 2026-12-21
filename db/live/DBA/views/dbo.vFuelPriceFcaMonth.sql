CREATE VIEW dbo.vFuelPriceFcaMonth
AS
SELECT CAST(DATEADD(month, DATEDIFF(month, 0, EffectiveDate), 0) AS date) AS MonthStart,
       COUNT(*) AS Weeks,
       CAST(AVG(CanadaPrice) AS decimal(7, 2))       AS CanadaPrice,
       CAST(AVG(CanadaLTLPct) AS decimal(7, 2))      AS CanadaLTLPct,
       CAST(AVG(CanadaTLPct) AS decimal(7, 2))       AS CanadaTLPct,
       CAST(AVG(CanadaHeavyTLPct) AS decimal(7, 2))  AS CanadaHeavyTLPct,
       CAST(AVG(USTLPct) AS decimal(7, 2))           AS USTLPct,
       CAST(AVG(USHeavyTLPct) AS decimal(7, 2))      AS USHeavyTLPct,
       CAST(CASE WHEN COUNT(*) >= 4 THEN 1 ELSE 0 END AS bit) AS Complete
FROM dbo.FuelPriceFcaDetail
GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, EffectiveDate), 0) AS date);
GO
