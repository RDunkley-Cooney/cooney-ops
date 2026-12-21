CREATE FUNCTION dbo.fnWashRateAt (@VendorID int, @RateClass varchar(10), @On date)
RETURNS TABLE
AS RETURN
    SELECT TOP 1 R.Rate
    FROM dbo.WashVendorRate R
    WHERE R.VendorID = @VendorID AND R.RateClass = @RateClass
    ORDER BY CASE WHEN ISNULL(R.EffectiveFrom, '19000101') <= @On AND (R.EffectiveTo IS NULL OR R.EffectiveTo >= @On) THEN 0
                  WHEN ISNULL(R.EffectiveFrom, '19000101') <= @On THEN 1 ELSE 2 END,
             CASE WHEN ISNULL(R.EffectiveFrom, '19000101') <= @On THEN ISNULL(R.EffectiveFrom, '19000101') END DESC,
             ISNULL(R.EffectiveFrom, '19000101') ASC;
GO
