CREATE VIEW dbo.vPNetFuelFill
AS
WITH P AS (
    SELECT X.VehicleNumber, X.StartTime, X.StartTimeLocal, X.EndTimeLocal, X.eo,
           UPPER(X.drid) AS DriverID, X.dfn AS DriverName,
           CASE WHEN X.fl1 > 0 AND X.fl2 > 0 THEN (X.fl1 + X.fl2) / 2.0
                WHEN X.fl1 > 0 THEN X.fl1 END AS LevelPct,
           CASE WHEN X.fl1 > 0 AND X.fl2 > 0 THEN 'Tanks 1+2 average' ELSE 'Tank 1' END AS LevelSource,
           ROW_NUMBER() OVER (PARTITION BY X.VehicleNumber ORDER BY X.StartTime) AS rn
    FROM dbo.PNetPerformX AS X
    WHERE X.StartTimeLocal IS NOT NULL
      AND (X.fl1 > 0 OR X.fl2 > 0)                  -- periods with a level only, so a gap in reporting is bridged
), F AS (
    SELECT C.VehicleNumber,
           B.EndTimeLocal AS LevelBeforeAt, C.EndTimeLocal AS LevelAfterAt,
           CAST(B.LevelPct AS decimal(5,1)) AS LevelBeforePct, CAST(C.LevelPct AS decimal(5,1)) AS LevelAfterPct,
           CAST(C.LevelPct - B.LevelPct AS decimal(5,1)) AS RisePct, C.LevelSource,
           CAST(C.eo / 10.0 AS decimal(12,1)) AS OdometerMiles,
           COALESCE(C.DriverID, B.DriverID) AS DriverID, COALESCE(C.DriverName, B.DriverName) AS DriverName
    FROM P AS C
    JOIN P AS B ON B.VehicleNumber = C.VehicleNumber AND B.rn = C.rn - 1
    WHERE C.LevelPct - B.LevelPct >= 10
)
SELECT F.VehicleNumber, F.LevelBeforeAt, F.LevelAfterAt,
       CAST(F.LevelAfterAt AS date) AS FillDate,
       F.LevelBeforePct, F.LevelAfterPct, F.RisePct,
       -- tank size (2026-11-27): the truck's usable litres from Lists > Vehicle Assets (VehicleAssetInfo.FuelTankL,
       -- Intranet sql/229), else dbo.PNetTruckTank. The level is TANK 1 ONLY (no truck reports tank 2), so EstLitres
       -- is rough: see the Intranet's implied tank.
       COALESCE(VA.FuelTankL, T.TankLitres) AS TankLitres,
       -- 2026-11-27: the truck's own measured litres per point (dbo.PNetTruckFuelCal, script 12) when it has 3+ fills, else tank size
       CAST(CASE WHEN CAL.Fills >= 3 THEN F.RisePct * CAL.LitresPerPoint
                 ELSE F.RisePct / 100.0 * COALESCE(VA.FuelTankL, T.TankLitres) END AS decimal(8,1)) AS EstLitres,
       F.OdometerMiles, F.DriverID, F.DriverName,
       C.CardPurchases, C.CardLitres, C.CardCost, C.CardLocation, C.CardDate,
       CASE WHEN C.CardPurchases IS NULL THEN 0 ELSE 1 END AS CardMatched,
       CASE WHEN F.LevelBeforePct <= 25 THEN 1 ELSE 0 END AS WasLow,
       Y.YardFills, Y.YardLitres, Y.YardAt,
       CASE WHEN Y.YardFills IS NULL THEN 0 ELSE 1 END AS YardMatched,
       CASE WHEN C.CardPurchases IS NULL AND Y.YardFills IS NULL AND SP.SupplierFills IS NULL THEN 0 ELSE 1 END AS AnyMatched,
       SP.SupplierFills, SP.SupplierLitres, SPT.SupplierAt,
       STUFF((SELECT DISTINCT ', ' + S2.Source FROM dbo.FuelTransaction AS S2
              WHERE SP.SupplierFills IS NOT NULL AND S2.Direction = 'Truck' AND S2.Tier = 'Daily' AND S2.Source <> 'YardPump'
                AND S2.ProductType = 'Diesel' AND S2.VehicleNumber = F.VehicleNumber
                AND ((S2.TransDateTime IS NOT NULL AND S2.TransDateTime BETWEEN DATEADD(minute, -30, F.LevelBeforeAt) AND DATEADD(minute, 30, F.LevelAfterAt))
                   OR (S2.TransDateTime IS NULL AND S2.TransDate BETWEEN DATEADD(day, -1, CAST(F.LevelAfterAt AS date)) AND CAST(F.LevelAfterAt AS date)))
              FOR XML PATH('')), 1, 2, '') AS SupplierSources,
       CASE WHEN SP.SupplierFills IS NULL THEN 0 ELSE 1 END AS SupplierMatched,
       SP.SupplierCost, SPT.SupplierLocation, SPT.SupplierCard, SPT.SupplierDate,
       Y.YardCost, YT.YardSite, YT.YardPump, YT.YardDriver, YT.YardDriverCard, YT.YardVehicleCard,
       YT.YardAccount, YT.YardDate,
       -- 2026-11-26: every cost component the sources give, summed over the matched purchases; reports work out the costs
       SP.SupplierAmount, SP.SupplierPricedAmount, SP.SupplierSubTotal, SP.SupplierHST, SP.SupplierPST, SP.SupplierTaxTotal,
       SP.SupplierFET, SP.SupplierPRT, SP.SupplierCarbonTax, SP.SupplierUrbanTax,
       SPT.SupplierUnitPrice, SPT.SupplierPriceBeforeTax,
       Y.YardTotal, Y.YardTotalCost, Y.YardBeforeTax, Y.YardTax1, Y.YardTax2, Y.YardTax3,
       YT.YardTaxGroup, YT.YardPrice, YT.YardUnitCost, YT.YardDiscount,
       YT.YardDriverCardShort, YT.YardVehicleCardShort,
       YT.YardCard,                                 -- the card that activated the pump (LongCardNumber_Veh): show this as the Card
       CASE WHEN VA.FuelTankL IS NOT NULL THEN 'Vehicle Assets' WHEN T.TankLitres IS NOT NULL THEN 'PNetTruckTank' END AS TankSource,
       F.LevelSource,
       CASE WHEN CAL.Fills >= 3 THEN 'Measured' WHEN COALESCE(VA.FuelTankL, T.TankLitres) IS NOT NULL THEN 'Tank size' END AS EstSource,
       CAL.LitresPerPoint, CAL.Fills AS LitresPerPointFills, CAL.ImpliedTankL,
       CAST(F.RisePct / 100.0 * COALESCE(VA.FuelTankL, T.TankLitres) AS decimal(8,1)) AS EstLitresTankSize
FROM F
LEFT JOIN dbo.PNetTruckTank AS T ON T.VehicleNumber = F.VehicleNumber
LEFT JOIN dbo.VehicleAssetInfo AS VA ON VA.[Number] = F.VehicleNumber
LEFT JOIN dbo.PNetTruckFuelCal AS CAL ON CAL.VehicleNumber = F.VehicleNumber
OUTER APPLY (
    SELECT COUNT(*) AS CardPurchases, SUM(D.Litres) AS CardLitres, SUM(D.TotalCost) AS CardCost,
           MAX(D.Location) AS CardLocation, MAX(D.PurchaseDate) AS CardDate
    FROM dbo.FuelDetail AS D
    WHERE LTRIM(RTRIM(D.VehicleNumber)) = F.VehicleNumber
      AND D.PurchaseDate BETWEEN DATEADD(day, -1, CAST(F.LevelAfterAt AS date)) AND CAST(F.LevelAfterAt AS date)
    HAVING COUNT(*) > 0
) AS C
OUTER APPLY (
    SELECT COUNT(*) AS YardFills, SUM(Y.Litres) AS YardLitres, MIN(Y.TransDateTime) AS YardAt, SUM(NULLIF(COALESCE(NULLIF(Y.TotalCost, 0), Y.Total), 0)) AS YardCost,
           SUM(Y.Total) AS YardTotal, SUM(Y.TotalCost) AS YardTotalCost, SUM(Y.TotalBeforeTax) AS YardBeforeTax,
           SUM(Y.Tax1) AS YardTax1, SUM(Y.Tax2) AS YardTax2, SUM(Y.Tax3) AS YardTax3
    FROM dbo.vFuelYardTrans AS Y
    WHERE Y.VehicleNumber = F.VehicleNumber AND Y.ProductType = 'Diesel'
      AND Y.TransDateTime BETWEEN DATEADD(minute, -30, F.LevelBeforeAt) AND DATEADD(minute, 30, F.LevelAfterAt)
    HAVING COUNT(*) > 0
) AS Y
OUTER APPLY (                                       -- the yard pump transaction nearest the fill: where, which pump, whose card
    SELECT TOP (1) YY.Site AS YardSite, YY.PumpLabel AS YardPump, YY.DriverName AS YardDriver,
           -- cards (2026-11-26): the long card numbers (short number only when the long one is blank)
           COALESCE(YY.DriverCardLong, YY.DriverCardNumber) AS YardDriverCard,
           COALESCE(YY.VehicleCardLong, NULLIF(YY.VehicleCardNumber, '0')) AS YardVehicleCard,
           COALESCE(YY.VehicleCardLong, NULLIF(YY.VehicleCardNumber, '0')) AS YardCard,
           YY.DriverCardNumber AS YardDriverCardShort, YY.VehicleCardNumber AS YardVehicleCardShort, YY.TransDate AS YardDate,
           YY.TaxGroupName AS YardTaxGroup, YY.Price AS YardPrice, YY.UnitCost AS YardUnitCost, YY.Discount AS YardDiscount,
           CAST(NULLIF(LTRIM(RTRIM(ISNULL(YY.Account, '') + CASE WHEN NULLIF(LTRIM(RTRIM(YY.AccountDesc)), '') IS NOT NULL
                                                                 THEN ' - ' + LTRIM(RTRIM(YY.AccountDesc)) ELSE '' END)), '') AS varchar(160)) AS YardAccount
    FROM dbo.vFuelYardTrans AS YY
    WHERE Y.YardFills IS NOT NULL
      AND YY.VehicleNumber = F.VehicleNumber AND YY.ProductType = 'Diesel'
      AND YY.TransDateTime BETWEEN DATEADD(minute, -30, F.LevelBeforeAt) AND DATEADD(minute, 30, F.LevelAfterAt)
    ORDER BY ABS(DATEDIFF(minute, YY.TransDateTime, F.LevelAfterAt))
) AS YT
OUTER APPLY (
    SELECT COUNT(*) AS SupplierFills, SUM(PT.Litres) AS SupplierLitres, SUM(COALESCE(PT.Amount, PT.PricedAmount)) AS SupplierCost,
           SUM(PT.Amount) AS SupplierAmount, SUM(PT.PricedAmount) AS SupplierPricedAmount, SUM(PT.SubTotal) AS SupplierSubTotal,
           SUM(PT.HST) AS SupplierHST, SUM(PT.PST) AS SupplierPST, SUM(PT.TaxTotal) AS SupplierTaxTotal,
           SUM(PT.FET) AS SupplierFET, SUM(PT.PRT) AS SupplierPRT, SUM(PT.CarbonTax) AS SupplierCarbonTax, SUM(PT.UrbanTax) AS SupplierUrbanTax
    FROM dbo.FuelTransaction AS PT
    WHERE PT.Direction = 'Truck' AND PT.Tier = 'Daily' AND PT.Source <> 'YardPump' AND PT.ProductType = 'Diesel'
      AND PT.VehicleNumber = F.VehicleNumber
      AND ((PT.TransDateTime IS NOT NULL AND PT.TransDateTime BETWEEN DATEADD(minute, -30, F.LevelBeforeAt) AND DATEADD(minute, 30, F.LevelAfterAt))
                   OR (PT.TransDateTime IS NULL AND PT.TransDate BETWEEN DATEADD(day, -1, CAST(F.LevelAfterAt AS date)) AND CAST(F.LevelAfterAt AS date)))
    HAVING COUNT(*) > 0
) AS SP
OUTER APPLY (                                       -- the matched purchase nearest the fill (timed ones first)
    SELECT TOP (1) PT.TransDateTime AS SupplierAt, PT.TransDate AS SupplierDate,
           CAST(LTRIM(RTRIM(ISNULL(PT.Location, '') + CASE WHEN PT.City IS NOT NULL THEN ', ' + PT.City ELSE '' END)) AS varchar(220)) AS SupplierLocation,
           CAST(RIGHT(LTRIM(RTRIM(PT.CardNumber)), 4) AS varchar(4)) AS SupplierCard,
           PT.UnitPrice AS SupplierUnitPrice, PT.PriceBeforeTax AS SupplierPriceBeforeTax
    FROM dbo.FuelTransaction AS PT
    WHERE SP.SupplierFills IS NOT NULL
      AND PT.Direction = 'Truck' AND PT.Tier = 'Daily' AND PT.Source <> 'YardPump' AND PT.ProductType = 'Diesel'
      AND PT.VehicleNumber = F.VehicleNumber
      AND ((PT.TransDateTime IS NOT NULL AND PT.TransDateTime BETWEEN DATEADD(minute, -30, F.LevelBeforeAt) AND DATEADD(minute, 30, F.LevelAfterAt))
                   OR (PT.TransDateTime IS NULL AND PT.TransDate BETWEEN DATEADD(day, -1, CAST(F.LevelAfterAt AS date)) AND CAST(F.LevelAfterAt AS date)))
    ORDER BY CASE WHEN PT.TransDateTime IS NULL THEN 1 ELSE 0 END,
             ABS(DATEDIFF(minute, PT.TransDateTime, F.LevelAfterAt)), PT.TransDate DESC
) AS SPT;
GO
