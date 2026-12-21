-- Yard Fuel Check: a card file unit number that differs from the pump system's unit number for the same truck.
-- Found in Jan 2026: the pump system (cardlock) now says 876 / 874, the card file says 814 / 823 for the SAME fills (same day, same litres, 12 of 12).
-- 814 and 823 are the terminated Broker trucks that 876 and 874 replaced, and the pump system's card record was moved to the new unit.
--
-- This adds dbo.FuelYardUnitAlias (card-file unit -> pump-system unit) and two extra passes in usp_FuelYardMatch (3 = same day, 4 = day before/after, 2% litres).
-- The first two passes are unchanged, so every pair that matched before still matches the same way; the alias only pairs what is LEFT OVER.
-- Run in SSMS against DBA. It ends by re-running the match so the Yard Fuel Check page updates straight away.
USE DBA;
GO
IF OBJECT_ID('dbo.FuelYardUnitAlias', 'U') IS NULL
    CREATE TABLE dbo.FuelYardUnitAlias (
        CardUnit varchar(20) NOT NULL PRIMARY KEY,    -- the unit number as the card file (dbo.FuelDetail.VehicleNumber) has it
        PumpUnit varchar(20) NOT NULL,                -- the unit number the pump system (vFuelYardTrans.VehicleNumber) has for the same truck
        Note varchar(200) NULL,
        CreatedAt datetime NOT NULL DEFAULT GETDATE()
    );
GO
IF NOT EXISTS (SELECT 1 FROM dbo.FuelYardUnitAlias WHERE CardUnit = '814') INSERT INTO dbo.FuelYardUnitAlias (CardUnit, PumpUnit, Note) VALUES ('814', '876', 'Broker truck replaced by 876; Jan 2026 yard fills matched on date and litres');
IF NOT EXISTS (SELECT 1 FROM dbo.FuelYardUnitAlias WHERE CardUnit = '823') INSERT INTO dbo.FuelYardUnitAlias (CardUnit, PumpUnit, Note) VALUES ('823', '874', 'Broker truck replaced by 874; Jan 2026 yard fills matched on date and litres');
GO
ALTER PROCEDURE dbo.usp_FuelYardMatch
AS
BEGIN
    SET NOCOUNT ON;

    CREATE TABLE #P (ID int PRIMARY KEY, Veh varchar(20), D date, PType varchar(10), Litres decimal(10, 2));
    CREATE TABLE #C (ID int PRIMARY KEY, Veh varchar(20), D date, PType varchar(10), Litres decimal(10, 2), VehAlt varchar(20) NULL);
    CREATE TABLE #M (PID int PRIMARY KEY, CID int UNIQUE, Pass tinyint, Diff decimal(10, 2));

    INSERT INTO #P SELECT FuelYardTransID, VehicleNumber, TransDate, ProductType, Litres
    FROM dbo.vFuelYardTrans WHERE VehicleNumber IS NOT NULL AND Litres > 0;

    INSERT INTO #C (ID, Veh, D, PType, Litres, VehAlt)
    SELECT D.id, LTRIM(RTRIM(D.VehicleNumber)), D.PurchaseDate,
           CASE WHEN D.FuelType LIKE '%DEF%' OR D.FuelType LIKE '%EXHAUST%' OR D.FuelType LIKE '%UREA%' THEN 'DEF' ELSE 'Diesel' END,
           D.Litres,
           (SELECT TOP (1) LTRIM(RTRIM(A.PumpUnit)) FROM dbo.FuelYardUnitAlias AS A WHERE LTRIM(RTRIM(A.CardUnit)) = LTRIM(RTRIM(D.VehicleNumber)))
    FROM dbo.FuelDetail AS D
    WHERE D.Location LIKE '*YF*%' AND D.PurchaseDate >= DATEADD(day, -1, (SELECT MIN(D) FROM #P));

    -- passes 1 and 2: same unit number (same day; day before/after within 2% litres). Passes 3 and 4: the same two rules, but through the unit alias, for what is left over
    DECLARE @Pass tinyint = 1, @Added int;
    WHILE @Pass <= 4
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
                            AND ((@Pass IN (1, 2) AND P.Veh = C.Veh) OR (@Pass IN (3, 4) AND C.VehAlt IS NOT NULL AND P.Veh = C.VehAlt))
                            AND ((@Pass IN (1, 3) AND P.D = C.D)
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
-- re-run the match now (the nightly refresh also does this), then check January: units 874 / 876 should no longer be "No card row"
EXEC dbo.usp_FuelYardMatch;
SELECT MatchStatus, COUNT(*) AS Fills FROM dbo.vFuelYardMatchDetail WHERE MonthStart = '2026-01-01' AND ProductType = 'Diesel' GROUP BY MatchStatus ORDER BY MatchStatus;
SELECT MatchPass, COUNT(*) AS Pairs FROM dbo.FuelYardCardMatch GROUP BY MatchPass ORDER BY MatchPass;   -- passes 3 and 4 should hold the 12 new pairs
