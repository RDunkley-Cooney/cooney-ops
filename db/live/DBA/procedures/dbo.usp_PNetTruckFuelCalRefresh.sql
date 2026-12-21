CREATE PROCEDURE dbo.usp_PNetTruckFuelCalRefresh
AS
BEGIN
    SET NOCOUNT ON;
    IF OBJECT_ID('dbo.vPNetFuelFill', 'V') IS NULL RETURN;

    CREATE TABLE #F (VehicleNumber varchar(20), LevelAfterAt datetime, LPP decimal(9, 3));
    EXEC (N'INSERT INTO #F (VehicleNumber, LevelAfterAt, LPP)
            SELECT VehicleNumber, LevelAfterAt, B.Litres / F.RisePct
            FROM dbo.vPNetFuelFill AS F
            CROSS APPLY (SELECT COALESCE(F.YardLitres, F.SupplierLitres, F.CardLitres) AS Litres) AS B
            WHERE F.LevelAfterAt >= DATEADD(day, -180, GETDATE()) AND F.RisePct >= 20 AND B.Litres >= 50
              AND B.Litres / F.RisePct BETWEEN 2 AND 20;');

    ;WITH R AS (
        SELECT VehicleNumber, LPP, LevelAfterAt,
               ROW_NUMBER() OVER (PARTITION BY VehicleNumber ORDER BY LPP) AS rn,
               COUNT(*) OVER (PARTITION BY VehicleNumber) AS n
        FROM #F
    ), M AS (
        SELECT VehicleNumber, MAX(n) AS Fills,
               AVG(CASE WHEN rn IN ((n + 1) / 2, (n + 2) / 2) THEN LPP END) AS Med,
               MIN(LPP) AS MinL, MAX(LPP) AS MaxL, MIN(LevelAfterAt) AS FirstFill, MAX(LevelAfterAt) AS LastFill
        FROM R GROUP BY VehicleNumber
    )
    SELECT M.VehicleNumber, M.Fills, CAST(M.Med AS decimal(7, 2)) AS LitresPerPoint,
           CAST(M.MinL AS decimal(7, 2)) AS MinL, CAST(M.MaxL AS decimal(7, 2)) AS MaxL,
           CAST(M.Med * 100 AS decimal(8, 1)) AS ImpliedTankL, M.FirstFill, M.LastFill
    INTO #C FROM M;

    BEGIN TRAN;
    DELETE FROM dbo.PNetTruckFuelCal;
    INSERT INTO dbo.PNetTruckFuelCal (VehicleNumber, Fills, LitresPerPoint, MinLitresPerPoint, MaxLitresPerPoint, ImpliedTankL,
                                      TankL, DiffPct, FirstFill, LastFill)
    SELECT C.VehicleNumber, C.Fills, C.LitresPerPoint, C.MinL, C.MaxL, C.ImpliedTankL,
           VA.FuelTankL,
           CAST(CASE WHEN VA.FuelTankL > 0 THEN (C.ImpliedTankL - VA.FuelTankL) * 100.0 / VA.FuelTankL END AS decimal(6, 1)),
           C.FirstFill, C.LastFill
    FROM #C AS C
    LEFT JOIN dbo.VehicleAssetInfo AS VA ON VA.[Number] = C.VehicleNumber;
    COMMIT;
END
GO
