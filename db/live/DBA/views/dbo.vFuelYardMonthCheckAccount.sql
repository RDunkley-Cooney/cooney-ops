CREATE VIEW dbo.vFuelYardMonthCheckAccount
AS
SELECT MonthStart, ProductType, ISNULL(Account, '(card only)') AS Account, MAX(AccountDesc) AS AccountDesc,
       CAST(CASE WHEN MAX(CASE WHEN MatchStatus = 'Card not in yet' THEN 1 ELSE 0 END) = 1 THEN 0 ELSE 1 END AS bit) AS CardFileIn,
       SUM(CASE WHEN FuelYardTransID IS NOT NULL THEN 1 ELSE 0 END) AS PumpRows,
       SUM(PumpLitres) AS PumpLitres,
       SUM(CASE WHEN FuelDetailID IS NOT NULL THEN 1 ELSE 0 END) AS CardRows,
       SUM(CardLitres) AS CardLitres,
       SUM(CASE WHEN MatchStatus = 'Match' THEN 1 ELSE 0 END) AS [Match],
       SUM(CASE WHEN MatchStatus = 'Close' THEN 1 ELSE 0 END) AS [Close],
       SUM(CASE WHEN MatchStatus = 'Qty differs' THEN 1 ELSE 0 END) AS QtyDiffers,
       SUM(CASE WHEN MatchStatus = 'No card row' THEN 1 ELSE 0 END) AS NoCardRow,
       SUM(CASE WHEN MatchStatus = 'No pump row' THEN 1 ELSE 0 END) AS NoPumpRow,
       CAST(CASE WHEN SUM(PumpLitres) > 0 AND SUM(CardLitres) > 0
                 THEN (SUM(CardLitres) - SUM(PumpLitres)) * 100.0 / SUM(PumpLitres) END AS decimal(7, 2)) AS LitresDiffPct
FROM dbo.vFuelYardMatchDetail
GROUP BY MonthStart, ProductType, ISNULL(Account, '(card only)');
GO
