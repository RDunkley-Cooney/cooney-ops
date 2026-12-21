CREATE VIEW dbo.vWashLineCost
AS
SELECT
    Z.LineID, Z.InvoiceID, Z.VendorID,
    Z.VendorName                                    AS [Vendor],
    Z.InvoiceNumber                                 AS [Invoice Number],
    Z.InvoiceDate                                   AS [Invoice Date],
    Z.AssetType                                     AS [Asset Type],
    Z.Unit,
    Z.WashDate                                      AS [Wash Date],
    Z.Occurrence,
    Z.Units                                         AS [Units On Invoice],
    Z.Rate                                          AS [Vendor Rate],
    Z.RateClass                                     AS [Rate Class],
    Z.SplitMethod                                   AS [Split Method],
    CAST(ROUND(Z.Amount        * Z.Share, 2) AS decimal(12,2)) AS [Wash Amount],
    CAST(ROUND(Z.FuelSurcharge * Z.Share, 2) AS decimal(12,2)) AS [Fuel Surcharge],
    CAST(ROUND(Z.Tax           * Z.Share, 2) AS decimal(12,2)) AS [Tax],
    CAST(ROUND(Z.Total         * Z.Share, 2) AS decimal(12,2)) AS [Total],
    CASE WHEN Z.Total IS NULL THEN 0 ELSE 1 END     AS [Has Cost]
FROM (
    SELECT Y.*,
           CASE WHEN Y.SplitMethod = 'Manual' AND NULLIF(Y.Amount, 0) IS NOT NULL THEN
                     CASE WHEN Y.AmountOverride IS NOT NULL THEN Y.AmountOverride / Y.Amount
                          WHEN Y.Units > Y.OvLines THEN (Y.Amount - Y.OvSum) / (Y.Units - Y.OvLines) / Y.Amount
                          ELSE 1.0 / Y.Units END
                WHEN Y.SplitMethod = 'Vendor rate' THEN Y.Rate / Y.RateSum ELSE 1.0 / Y.Units END AS Share
    FROM (
        SELECT X.*,
               CASE WHEN X.OvLines > 0 THEN 'Manual' WHEN X.RatedLines = X.Units AND X.RateSum > 0 THEN 'Vendor rate' ELSE 'Even split' END AS SplitMethod
        FROM (
            SELECT W.LineID, W.InvoiceID, W.VendorID, W.VendorName, W.InvoiceNumber, W.InvoiceDate,
                   W.AssetType, W.Unit, W.WashDate, W.Occurrence,
                   W.Amount, W.FuelSurcharge, W.Tax, W.Total,
                   W.Rate, W.RateClass, W.AmountOverride,
                   COUNT(*) OVER (PARTITION BY W.InvoiceID) AS Units,
                   COUNT(W.Rate) OVER (PARTITION BY W.InvoiceID) AS RatedLines,
                   SUM(W.Rate) OVER (PARTITION BY W.InvoiceID) AS RateSum,
                   COUNT(W.AmountOverride) OVER (PARTITION BY W.InvoiceID) AS OvLines,
                   ISNULL(SUM(W.AmountOverride) OVER (PARTITION BY W.InvoiceID), 0) AS OvSum
            FROM (
                SELECT L.LineID, L.InvoiceID, I.VendorID, V.VendorName, I.InvoiceNumber, I.InvoiceDate,
                       L.AssetType, L.Unit, L.WashDate, L.Occurrence,
                       I.Amount, I.FuelSurcharge, I.Tax, I.Total, L.AmountOverride,
                       CAST(CASE WHEN L.AssetType = 'Truck' THEN CASE WHEN B.IsBunk = 1 THEN COALESCE(RB.Rate, RT.Rate, V.BunkRate, V.TruckRate) ELSE COALESCE(RT.Rate, V.TruckRate) END
                                 ELSE COALESCE(RR.Rate, V.TrailerRate) END AS decimal(18,6)) AS Rate,
                       CASE WHEN L.AssetType = 'Truck' THEN CASE WHEN B.IsBunk = 1 THEN 'Bunk' ELSE 'Truck' END ELSE 'Trailer' END AS RateClass
                FROM dbo.WashLine L
                JOIN dbo.WashInvoice I ON I.InvoiceID = L.InvoiceID
                JOIN dbo.WashVendor V ON V.VendorID = I.VendorID
                OUTER APPLY dbo.fnWashRateAt(I.VendorID, 'Truck', L.WashDate) AS RT
                OUTER APPLY dbo.fnWashRateAt(I.VendorID, 'Bunk', L.WashDate) AS RB
                OUTER APPLY dbo.fnWashRateAt(I.VendorID, 'Trailer', L.WashDate) AS RR
                OUTER APPLY (SELECT TOP 1 1 AS IsBunk FROM dbo.VehicleAssetInfo A
                             WHERE L.AssetType = 'Truck' AND (A.Number = L.Unit OR A.Number + 'T' = L.Unit) AND A.[Type] LIKE '%bunk%') AS B
            ) AS W
        ) AS X
    ) AS Y
) AS Z;
GO
