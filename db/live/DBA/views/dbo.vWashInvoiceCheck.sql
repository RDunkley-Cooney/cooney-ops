CREATE VIEW dbo.vWashInvoiceCheck
AS
SELECT
    I.InvoiceID, I.VendorID,
    V.VendorName                                AS [Vendor],
    I.InvoiceNumber                             AS [Invoice Number],
    I.NoInvoiceNumber                           AS [No Invoice Number],
    I.InvoiceDate                               AS [Invoice Date],
    I.FirstWashDate                             AS [First Wash],
    I.LastWashDate                              AS [Last Wash],
    I.TruckUnits                                AS [Trucks],
    I.TrailerUnits                              AS [Trailers],
    I.UnitCount                                 AS [Units],
    I.Amount, I.FuelSurcharge                   AS [Fuel Surcharge], I.Tax, I.Total,
    I.CostSource                                AS [Cost Source],
    CASE WHEN I.UnitCount > 0 AND I.Total IS NOT NULL THEN CAST(I.Total / I.UnitCount AS decimal(12,2)) END AS [Total Per Unit],
    R.RateExpected                              AS [Rate Expected],
    CASE WHEN R.RateExpected IS NOT NULL AND I.Amount IS NOT NULL THEN I.Amount - R.RateExpected END AS [Rate Difference],
    CASE
        WHEN I.Total IS NULL AND I.Amount IS NULL THEN 'No cost'
        WHEN I.Tax IS NOT NULL AND ABS(I.Tax - ROUND((ISNULL(I.Amount, 0) + ISNULL(I.FuelSurcharge, 0)) * 0.13, 2)) > 0.05 THEN 'Check'
        WHEN ABS(ISNULL(I.Total, 0) - (ISNULL(I.Amount, 0) + ISNULL(I.FuelSurcharge, 0) + ISNULL(I.Tax, 0))) > 0.05 THEN 'Check'
        WHEN R.RateExpected IS NOT NULL AND ABS(ISNULL(I.Amount, 0) - R.RateExpected) > 1 AND ISNULL(I.RateConfirmed, 0) = 0 THEN 'Check'   -- a confirmed cost is not flagged for its rate
        ELSE 'OK'
    END                                         AS [Cost Status],
    I.Notes, I.SourceFile                       AS [Source File],
    I.RateConfirmed                             AS [Rate Confirmed]
FROM dbo.WashInvoice I
JOIN dbo.WashVendor V ON V.VendorID = I.VendorID
OUTER APPLY (
    SELECT CASE WHEN COUNT(*) > 0 AND COUNT(Q.Rate) = COUNT(*) THEN SUM(Q.Rate) END AS RateExpected
    FROM (
        SELECT CASE WHEN L.AssetType = 'Truck' THEN CASE WHEN B.IsBunk = 1 THEN COALESCE(RB.Rate, RT.Rate, V.BunkRate, V.TruckRate) ELSE COALESCE(RT.Rate, V.TruckRate) END
                    ELSE COALESCE(RR.Rate, V.TrailerRate) END AS Rate
        FROM dbo.WashLine L
        OUTER APPLY dbo.fnWashRateAt(V.VendorID, 'Truck', L.WashDate) AS RT
        OUTER APPLY dbo.fnWashRateAt(V.VendorID, 'Bunk', L.WashDate) AS RB
        OUTER APPLY dbo.fnWashRateAt(V.VendorID, 'Trailer', L.WashDate) AS RR
        OUTER APPLY (SELECT TOP 1 1 AS IsBunk FROM dbo.VehicleAssetInfo A
                     WHERE L.AssetType = 'Truck' AND (A.Number = L.Unit OR A.Number + 'T' = L.Unit) AND A.[Type] LIKE '%bunk%') AS B
        WHERE L.InvoiceID = I.InvoiceID
    ) AS Q
) AS R;
GO
