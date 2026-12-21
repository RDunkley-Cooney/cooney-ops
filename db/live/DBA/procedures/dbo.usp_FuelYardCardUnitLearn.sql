CREATE PROCEDURE dbo.usp_FuelYardCardUnitLearn
    @Quiet bit = 0,           -- 1 = no result set (the fuel refresh calls it this way)
    @MinRun int = 3           -- fills in a row on one unit before it counts
AS
BEGIN
    SET NOCOUNT ON;
    IF OBJECT_ID('dbo.BrokerPayFuel', 'U') IS NULL RETURN;

    -- pay-sheet yard lines (diesel), unit without a trailing T
    CREATE TABLE #B (PurchaseDate date NOT NULL, Litres decimal(12, 2) NOT NULL, PayUnit varchar(20) COLLATE DATABASE_DEFAULT NOT NULL);
    INSERT INTO #B (PurchaseDate, Litres, PayUnit)
    SELECT F.PurchaseDate, F.YardQty,
           CAST(CASE WHEN U.U LIKE '%[0-9]T' THEN LEFT(U.U, LEN(U.U) - 1) ELSE U.U END AS varchar(20))
    FROM dbo.BrokerPayFuel F
    CROSS APPLY (SELECT UPPER(LTRIM(RTRIM(F.Unit))) AS U) U
    WHERE F.FuelType = 'Diesel' AND F.YardQty > 0 AND F.PurchaseDate IS NOT NULL AND U.U <> '';
    CREATE INDEX IX_B ON #B (PurchaseDate);

    -- yard fills by fob, matched to exactly one pay-sheet unit (same day, same litres)
    CREATE TABLE #F (FillID int NOT NULL PRIMARY KEY, Card varchar(30) COLLATE DATABASE_DEFAULT NOT NULL, PumpUnit varchar(20) COLLATE DATABASE_DEFAULT NULL,
                     FillDate date NOT NULL, PayUnit varchar(20) COLLATE DATABASE_DEFAULT NOT NULL);
    INSERT INTO #F (FillID, Card, PumpUnit, FillDate, PayUnit)
    SELECT P.FuelTransactionID, P.VehicleCard,
           CAST(CASE WHEN X.U LIKE '%[0-9]T' THEN LEFT(X.U, LEN(X.U) - 1) ELSE X.U END AS varchar(20)),
           P.TransDate, MIN(B.PayUnit)
    FROM dbo.FuelTransaction P
    CROSS APPLY (SELECT UPPER(LTRIM(RTRIM(COALESCE(P.PumpUnit, P.VehicleNumber)))) AS U) X
    JOIN #B B ON B.PurchaseDate = P.TransDate AND ABS(B.Litres - P.Litres) <= 0.05
    WHERE P.Source = 'YardPump' AND P.ProductType = 'Diesel' AND NULLIF(P.VehicleCard, '') IS NOT NULL
    GROUP BY P.FuelTransactionID, P.VehicleCard, X.U, P.TransDate
    HAVING COUNT(DISTINCT B.PayUnit) = 1;

    -- the unit the pump gives each fob now (its latest fill)
    CREATE TABLE #P (Card varchar(30) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY, PumpUnit varchar(20) COLLATE DATABASE_DEFAULT NULL);
    INSERT INTO #P (Card, PumpUnit)
    SELECT Card, PumpUnit FROM (SELECT Card, PumpUnit, ROW_NUMBER() OVER (PARTITION BY Card ORDER BY FillDate DESC, FillID DESC) AS rn FROM #F) Z WHERE rn = 1;

    -- runs of fills on one unit (gaps and islands), short runs dropped, then neighbours on the same unit joined
    CREATE TABLE #R1 (Card varchar(30) COLLATE DATABASE_DEFAULT NOT NULL, PayUnit varchar(20) COLLATE DATABASE_DEFAULT NOT NULL,
                      MinD date NOT NULL, MaxD date NOT NULL, N int NOT NULL);
    INSERT INTO #R1 (Card, PayUnit, MinD, MaxD, N)
    SELECT Card, PayUnit, MIN(FillDate), MAX(FillDate), COUNT(*)
    FROM (SELECT Card, PayUnit, FillDate,
                 ROW_NUMBER() OVER (PARTITION BY Card ORDER BY FillDate, FillID)
               - ROW_NUMBER() OVER (PARTITION BY Card, PayUnit ORDER BY FillDate, FillID) AS g
          FROM #F) Z
    GROUP BY Card, PayUnit, g
    HAVING COUNT(*) >= @MinRun;

    CREATE TABLE #R (Card varchar(30) COLLATE DATABASE_DEFAULT NOT NULL, Seq int NOT NULL, PayUnit varchar(20) COLLATE DATABASE_DEFAULT NOT NULL,
                     MinD date NULL, MaxD date NULL, N int NULL, SwitchDate date NULL, PRIMARY KEY (Card, Seq));
    INSERT INTO #R (Card, Seq, PayUnit, MinD, MaxD, N)
    SELECT Card, ROW_NUMBER() OVER (PARTITION BY Card ORDER BY MIN(MinD)), PayUnit, MIN(MinD), MAX(MaxD), SUM(N)
    FROM (SELECT Card, PayUnit, MinD, MaxD, N,
                 ROW_NUMBER() OVER (PARTITION BY Card ORDER BY MinD)
               - ROW_NUMBER() OVER (PARTITION BY Card, PayUnit ORDER BY MinD) AS g
          FROM #R1) Z
    GROUP BY Card, PayUnit, g;

    -- the pump's unit as the last run when the pay sheets haven't caught up with it (no fills matched to it yet)
    INSERT INTO #R (Card, Seq, PayUnit, MinD, MaxD, N)
    SELECT R.Card, R.Seq + 1, P.PumpUnit, NULL, NULL, 0
    FROM #R R JOIN #P P ON P.Card = R.Card
    WHERE R.Seq = (SELECT MAX(R2.Seq) FROM #R R2 WHERE R2.Card = R.Card)
      AND P.PumpUnit IS NOT NULL AND P.PumpUnit <> R.PayUnit;

    -- switch date into each run after the first: the new truck's in-service date (TMW, else TMT) when it fits after the
    -- last fill on the old truck and not after the first fill on the new one; else the first fill on the new truck,
    -- or the day after the last fill on the old one when the new truck has no matched fills yet
    -- (2026-12-12) next choice: the day after the OLD truck was retired in TMW, when that fits (856 retired 2025-03-28,
    -- its driver then took 829, which had been in service since 2019)
    UPDATE R SET SwitchDate =
        CASE WHEN I.InService IS NOT NULL AND I.InService > Pv.MaxD AND (R.MinD IS NULL OR I.InService <= R.MinD) THEN I.InService
             WHEN O.Retired IS NOT NULL AND DATEADD(day, 1, O.Retired) > Pv.MaxD AND (R.MinD IS NULL OR DATEADD(day, 1, O.Retired) <= R.MinD)
             THEN DATEADD(day, 1, O.Retired)
             ELSE COALESCE(R.MinD, DATEADD(day, 1, Pv.MaxD)) END
    FROM #R R
    JOIN #R Pv ON Pv.Card = R.Card AND Pv.Seq = R.Seq - 1
    LEFT JOIN (SELECT UnitNumber, COALESCE(TMWInService, TMTInService) AS InService FROM dbo.TractorInService) I ON I.UnitNumber = R.PayUnit
    LEFT JOIN (SELECT UnitNumber, TMWRetired AS Retired FROM dbo.TractorInService) O ON O.UnitNumber = Pv.PayUnit;

    BEGIN TRANSACTION;
    DELETE FROM dbo.FuelYardCardUnit WHERE Source = 'Pay sheet';
    INSERT INTO dbo.FuelYardCardUnit (VehicleCard, FromDate, ToDate, UnitNumber, Source, PumpUnit, Matches, Note, UpdatedBy)
    SELECT R.Card,
           CASE WHEN R.Seq = 1 THEN NULL ELSE R.SwitchDate END,
           DATEADD(day, -1, Nx.SwitchDate),
           R.PayUnit, 'Pay sheet', P.PumpUnit, R.N,
           LEFT('Pay sheet fills ' + CONVERT(varchar(10), R.MinD, 120) + ' to ' + CONVERT(varchar(10), R.MaxD, 120)
                + CASE WHEN Nx.Card IS NOT NULL THEN '; then ' + Nx.PayUnit + ' from ' + CONVERT(varchar(10), Nx.SwitchDate, 120)
                       + CASE WHEN I.InService = Nx.SwitchDate THEN ' (in service)'
                              WHEN DATEADD(day, 1, O.Retired) = Nx.SwitchDate THEN ' (after ' + R.PayUnit + ' retired)'
                              ELSE ' (first fill)' END ELSE '' END, 200),
           'usp_FuelYardCardUnitLearn'
    FROM #R R
    JOIN #P P ON P.Card = R.Card
    LEFT JOIN #R Nx ON Nx.Card = R.Card AND Nx.Seq = R.Seq + 1
    LEFT JOIN (SELECT UnitNumber, COALESCE(TMWInService, TMTInService) AS InService FROM dbo.TractorInService) I ON I.UnitNumber = Nx.PayUnit
    LEFT JOIN (SELECT UnitNumber, TMWRetired AS Retired FROM dbo.TractorInService) O ON O.UnitNumber = R.PayUnit
    WHERE R.PayUnit <> ISNULL(P.PumpUnit, '') AND R.MinD IS NOT NULL;
    COMMIT TRANSACTION;

    IF @Quiet = 0
        SELECT Card AS VehicleCard, Seq, PayUnit AS Unit, MinD AS FirstFill, MaxD AS LastFill, N AS Fills, SwitchDate
        FROM #R ORDER BY Card, Seq;
END
GO
