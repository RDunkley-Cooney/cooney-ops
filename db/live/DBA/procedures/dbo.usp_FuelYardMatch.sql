CREATE PROCEDURE dbo.usp_FuelYardMatch
AS
BEGIN
    SET NOCOUNT ON;

    CREATE TABLE #P (ID int PRIMARY KEY, Veh varchar(20), D date, PType varchar(10), Litres decimal(10, 2));
    CREATE TABLE #C (ID int PRIMARY KEY, Veh varchar(20), D date, PType varchar(10), Litres decimal(10, 2));
    CREATE TABLE #M (PID int PRIMARY KEY, CID int UNIQUE, Pass tinyint, Diff decimal(10, 2));

    -- the fob's truck on that date (dbo.FuelYardCardUnit, 2026-12-13), else what the pump system shows
    INSERT INTO #P
    SELECT P.FuelYardTransID, LEFT(COALESCE(U.UnitNumber, P.VehicleNumber), 20), P.TransDate, P.ProductType, P.Litres
    FROM dbo.vFuelYardTrans AS P
    OUTER APPLY (SELECT TOP (1) M.UnitNumber FROM dbo.FuelYardCardUnit AS M
                 WHERE M.VehicleCard = LEFT(COALESCE(P.VehicleCardLong, NULLIF(P.VehicleCardNumber, '0')), 30)
                   AND (M.FromDate IS NULL OR P.TransDate >= M.FromDate) AND (M.ToDate IS NULL OR P.TransDate <= M.ToDate)
                 ORDER BY CASE M.Source WHEN 'Manual' THEN 0 ELSE 1 END, M.FromDate DESC) AS U
    WHERE COALESCE(U.UnitNumber, P.VehicleNumber) IS NOT NULL AND P.Litres > 0;

    INSERT INTO #C SELECT D.id, LTRIM(RTRIM(D.VehicleNumber)), D.PurchaseDate,
                          CASE WHEN D.FuelType LIKE '%DEF%' OR D.FuelType LIKE '%EXHAUST%' OR D.FuelType LIKE '%UREA%' THEN 'DEF' ELSE 'Diesel' END,
                          D.Litres
    FROM dbo.FuelDetail AS D
    WHERE D.Location LIKE '*YF*%' AND D.PurchaseDate >= DATEADD(day, -1, (SELECT MIN(D) FROM #P));

    DECLARE @Pass tinyint = 1, @Added int;
    WHILE @Pass <= 2
    BEGIN
        SET @Added = 1;
        WHILE @Added > 0                                -- mutual closest pairs, until none are left
        BEGIN
            ;WITH Cand AS (
                SELECT P.ID AS PID, C.ID AS CID, C.Litres - P.Litres AS Diff,
                       ROW_NUMBER() OVER (PARTITION BY C.ID ORDER BY ABS(C.Litres - P.Litres), P.ID) AS rc,
                       ROW_NUMBER() OVER (PARTITION BY P.ID ORDER BY ABS(C.Litres - P.Litres), C.ID) AS rp
                FROM #C AS C
                JOIN #P AS P ON P.Veh = C.Veh AND P.PType = C.PType
                            AND ((@Pass = 1 AND P.D = C.D)
                              OR (@Pass = 2 AND ABS(DATEDIFF(day, P.D, C.D)) = 1
                                            AND ABS(C.Litres - P.Litres) <= 0.02 * CASE WHEN C.Litres > P.Litres THEN C.Litres ELSE P.Litres END))
                WHERE NOT EXISTS (SELECT 1 FROM #M WHERE #M.CID = C.ID)
                  AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.PID = P.ID)
            )
            INSERT INTO #M (PID, CID, Pass, Diff)
            SELECT PID, CID, @Pass, Diff FROM Cand WHERE rc = 1 AND rp = 1;
            SET @Added = @@ROWCOUNT;
        END
        SET @Pass = @Pass + 1;
    END

    BEGIN TRAN;
    DELETE FROM dbo.FuelYardCardMatch;
    INSERT INTO dbo.FuelYardCardMatch (FuelYardTransID, FuelDetailID, MatchPass, LitresDiff, MatchStatus)
    SELECT M.PID, M.CID, M.Pass, M.Diff,
           CASE WHEN ABS(M.Diff) <= 1 OR ABS(M.Diff) <= 0.01 * P.Litres THEN 'Match'
                WHEN ABS(M.Diff) <= 0.05 * P.Litres THEN 'Close'
                ELSE 'Qty differs' END
    FROM #M AS M JOIN #P AS P ON P.ID = M.PID;
    COMMIT;

    SELECT MatchStatus, COUNT(*) AS Pairs FROM dbo.FuelYardCardMatch GROUP BY MatchStatus;
END
GO
