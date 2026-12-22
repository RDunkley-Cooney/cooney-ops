CREATE VIEW dbo.vPTORebateClaimNet AS
SELECT k.*, f.FeePct,
       CAST(ISNULL(k.[Pending], 0) + ISNULL(k.[Received], 0) AS decimal(14, 2)) AS [Gross],
       CAST((ISNULL(k.[Pending], 0) + ISNULL(k.[Received], 0)) * f.FeePct / 100.0 AS decimal(14, 2)) AS [Fee],
       CAST((ISNULL(k.[Pending], 0) + ISNULL(k.[Received], 0)) * (100.0 - f.FeePct) / 100.0 AS decimal(14, 2)) AS [Net],
       CAST(ISNULL(k.[Pending], 0) * (100.0 - f.FeePct) / 100.0 AS decimal(14, 2)) AS [Net Pending],
       CAST(ISNULL(k.[Received], 0) * (100.0 - f.FeePct) / 100.0 AS decimal(14, 2)) AS [Net Received]
FROM dbo.vPTORebateClaimCheck k
CROSS APPLY (SELECT ISNULL((SELECT TOP (1) FeePct FROM dbo.PTORebateFee WHERE EffectiveFrom <= k.[Period Start] ORDER BY EffectiveFrom DESC), 0) AS FeePct) f;
GO
