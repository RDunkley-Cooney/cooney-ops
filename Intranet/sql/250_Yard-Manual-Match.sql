-- Yard Fuel Check: pair a pump fill with a card row by hand (match pass 9), for fills the automatic passes cannot pair
-- (a card row that sits a few days off, the wrong date on one side, a unit we cannot map). One row per pair in dbo.FuelYardManualMatch;
-- usp_FuelYardMatch seeds those pairs first. The page re-runs the match after each save, so fuel_editor needs EXECUTE on it.
-- Run in SSMS against DBA, all at once. Safe to run again.
USE DBA;
GO
IF OBJECT_ID('dbo.FuelYardManualMatch', 'U') IS NULL
    CREATE TABLE dbo.FuelYardManualMatch (
        FuelYardTransID int NOT NULL CONSTRAINT PK_FuelYardManualMatch PRIMARY KEY,
        FuelDetailID    int NOT NULL CONSTRAINT UQ_FuelYardManualMatch_Detail UNIQUE,
        Note            varchar(200) NULL,
        ChangedBy       varchar(100) NULL,
        ChangedAt       datetime NOT NULL CONSTRAINT DF_FuelYardManualMatch_At DEFAULT GETDATE()
    );
GO
GRANT SELECT ON dbo.FuelYardManualMatch TO [report_ro];
GRANT SELECT, INSERT, DELETE ON dbo.FuelYardManualMatch TO [fuel_editor];
GRANT EXECUTE ON dbo.usp_FuelYardMatch TO [fuel_editor];
GO
ALTER PROCEDURE dbo.usp_FuelYardMatch
AS
BEGIN
    SET NOCOUNT ON;

    CREATE TABLE #P (ID int PRIMARY KEY, Veh varchar(20), D date, PType varchar(10), Litres decimal(10, 2));
    CREATE TABLE #C (ID int PRIMARY KEY, Veh varchar(20), D date, PType varchar(10), Litres decimal(10, 2), VehAlt varchar(20) NULL);
    CREATE TABLE #M (PID int PRIMARY KEY, CID int UNIQUE, Pass tinyint, Diff decimal(10, 2));

    -- the card match uses the unit the CARD says (OrigVehicleNumber), not the unit a fill was reassigned to
    INSERT INTO #P SELECT FuelYardTransID, OrigVehicleNumber, TransDate, ProductType, Litres
    FROM dbo.vFuelYardTrans WHERE OrigVehicleNumber IS NOT NULL AND Litres > 0;

    INSERT INTO #C (ID, Veh, D, PType, Litres, VehAlt)
    SELECT D.id, LTRIM(RTRIM(D.VehicleNumber)), D.PurchaseDate,
           CASE WHEN D.FuelType LIKE '%DEF%' OR D.FuelType LIKE '%EXHAUST%' OR D.FuelType LIKE '%UREA%' THEN 'DEF' ELSE 'Diesel' END,
           D.Litres,
           (SELECT TOP (1) LTRIM(RTRIM(A.PumpUnit)) FROM dbo.FuelYardUnitAlias AS A WHERE LTRIM(RTRIM(A.CardUnit)) = LTRIM(RTRIM(D.VehicleNumber)))
    FROM dbo.FuelDetail AS D
    WHERE D.Location LIKE '*YF*%' AND D.PurchaseDate >= DATEADD(day, -1, (SELECT MIN(D) FROM #P));

    -- pairs made by hand on the Yard Fuel Check page (dbo.FuelYardManualMatch) go in first, so no pass can pair those fills again
    IF OBJECT_ID('dbo.FuelYardManualMatch', 'U') IS NOT NULL
        INSERT INTO #M (PID, CID, Pass, Diff)
        SELECT P.ID, D.id, 9, D.Litres - P.Litres
        FROM dbo.FuelYardManualMatch AS X JOIN #P AS P ON P.ID = X.FuelYardTransID JOIN dbo.FuelDetail AS D ON D.id = X.FuelDetailID;

    -- passes 1 and 2: same unit number (same day; day before/after within 2% litres). Passes 3 and 4: the same two rules, but through the unit alias, for what is left over.
    -- pass 5: whatever is still left, ANY unit - same day, same product, litres within 1 L, 100 L or more (a card used to fuel a different truck than the card's own unit); listed for review below
    DECLARE @Pass tinyint = 1, @Added int;
    WHILE @Pass <= 5
    BEGIN
        SET @Added = 1;
        WHILE @Added > 0                                -- mutual closest pairs, until none are left
        BEGIN
            ;WITH Cand AS (
                SELECT P.ID AS PID, C.ID AS CID, C.Litres - P.Litres AS Diff,
                       ROW_NUMBER() OVER (PARTITION BY C.ID ORDER BY ABS(C.Litres - P.Litres), P.ID) AS rc,
                       ROW_NUMBER() OVER (PARTITION BY P.ID ORDER BY ABS(C.Litres - P.Litres), C.ID) AS rp
                FROM #C AS C
                JOIN #P AS P ON P.PType = C.PType
                            AND ((@Pass IN (1, 2) AND P.Veh = C.Veh) OR (@Pass IN (3, 4) AND C.VehAlt IS NOT NULL AND P.Veh = C.VehAlt) OR (@Pass = 5 AND P.Veh <> C.Veh AND P.Litres >= 100))
                            AND ((@Pass IN (1, 3) AND P.D = C.D)
                              OR (@Pass = 5 AND P.D = C.D AND ABS(C.Litres - P.Litres) <= 1)
                              OR (@Pass IN (2, 4) AND ABS(DATEDIFF(day, P.D, C.D)) = 1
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
EXEC dbo.usp_FuelYardMatch;
SELECT COUNT(*) AS ManualPairs FROM dbo.FuelYardManualMatch;
