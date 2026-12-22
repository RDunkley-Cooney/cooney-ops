CREATE PROCEDURE dbo.usp_FuelTransactionRefresh
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;

    CREATE TABLE #S (
        Source varchar(20) NOT NULL, Direction varchar(5) NOT NULL, SourceKey varchar(100) NOT NULL, SourceID int NULL,
        TransDate date NOT NULL, TransDateTime datetime NULL, VehicleNumber varchar(20) NULL, DriverName varchar(100) NULL,
        CardNumber varchar(30) NULL, Site varchar(30) NULL, Location varchar(150) NULL, City varchar(60) NULL, Province varchar(3) NULL,
        Supplier varchar(60) NULL, ProductType varchar(10) NULL, ProductName varchar(60) NULL,
        Litres decimal(12, 2) NULL, UnitPrice decimal(9, 4) NULL, Amount decimal(12, 2) NULL,
        SubTotal decimal(12, 2) NULL, FET decimal(12, 2) NULL, PRT decimal(12, 2) NULL, HST decimal(12, 2) NULL, TaxTotal decimal(12, 2) NULL,
        Odometer int NULL, InvoiceNo varchar(30) NULL, DocumentNo varchar(30) NULL, BOL varchar(30) NULL, Account varchar(100) NULL,
        SourceFile varchar(260) NULL, Pump varchar(60) NULL, VehicleCard varchar(30) NULL, DistanceSinceLast int NULL, DriverCard varchar(30) NULL,
        PumpUnit varchar(20) NULL,
        PRIMARY KEY (Source, SourceKey)
    );

    -- yard fob -> truck by date, learned from the broker pay sheets (script 18, 2026-12-12)
    IF OBJECT_ID('dbo.usp_FuelYardCardUnitLearn', 'P') IS NOT NULL
        EXEC dbo.usp_FuelYardCardUnitLearn @Quiet = 1;

    -- CardFile: monthly Fuel Detail. Location "*EX*Esso-Crewchief,TORONTO" -> tag EX, supplier, city
    INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, VehicleNumber, Site, Location, City, Province, Supplier,
                    ProductType, ProductName, Litres, UnitPrice, Amount, InvoiceNo, SourceFile)
    SELECT 'CardFile', 'Truck', CAST(D.id AS varchar(20)), D.id, D.PurchaseDate, LTRIM(RTRIM(D.VehicleNumber)),
           CASE WHEN X.Tag = 'YF' THEN UPPER(LTRIM(RTRIM(X.City))) END,
           LEFT(D.Location, 150), LEFT(LTRIM(RTRIM(X.City)), 60), D.StateProvince, LEFT(LTRIM(RTRIM(X.Supp)), 60),
           CASE WHEN D.FuelType LIKE '%DEF%' OR D.FuelType LIKE '%EXHAUST%' OR D.FuelType LIKE '%UREA%' THEN 'DEF'
                WHEN D.FuelType LIKE '%DIESEL%' OR D.FuelType LIKE '%DSL%' OR D.FuelType IS NULL THEN 'Diesel' ELSE 'Other' END,
           D.FuelType, D.Litres, NULLIF(D.CostPerLitre, 0), D.TotalCost, NULLIF(LTRIM(RTRIM(D.Invoice)), ''), D.SourceFileName
    FROM dbo.FuelDetail AS D
    CROSS APPLY (SELECT CASE WHEN D.Location LIKE '*%*%' THEN LEFT(SUBSTRING(D.Location, 2, CHARINDEX('*', D.Location, 2) - 2), 2) END AS Tag,
                        CASE WHEN D.Location LIKE '*%*%' THEN SUBSTRING(D.Location, CHARINDEX('*', D.Location, 2) + 1, 300) ELSE D.Location END AS Rest) AS T
    CROSS APPLY (SELECT T.Tag,
                        LEFT(T.Rest, CHARINDEX(',', T.Rest + ',') - 1) AS Supp,
                        CASE WHEN CHARINDEX(',', T.Rest) > 0 THEN SUBSTRING(T.Rest, CHARINDEX(',', T.Rest) + 1, 100) END AS City) AS X
    WHERE D.PurchaseDate IS NOT NULL;

    -- YardPump: yard pump transactions
    INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, TransDateTime, VehicleNumber, DriverName, CardNumber, Site, Location,
                    Supplier, ProductType, ProductName, Litres, UnitPrice, Amount, SubTotal, TaxTotal, Odometer, DocumentNo, Account,
                    Pump, VehicleCard, DistanceSinceLast, DriverCard, PumpUnit)
    SELECT 'YardPump', 'Truck', CAST(P.FuelYardTransID AS varchar(20)), P.FuelYardTransID, P.TransDate, P.TransDateTime,
           LEFT(COALESCE(U.UnitNumber, P.VehicleNumber), 20),                        -- the fob's truck on that date (2026-12-12)
           LEFT(P.DriverName, 100), LEFT(COALESCE(P.VehicleCardLong, NULLIF(P.VehicleCardNumber, '0')), 30), UPPER(LEFT(P.Site, 30)), LEFT(P.Site, 150),
           'Yard', P.ProductType, LEFT(P.ProductName, 60), P.Litres, P.Price, P.Total,
           P.TotalBeforeTax, CASE WHEN COALESCE(P.Tax1, P.Tax2, P.Tax3) IS NOT NULL THEN ISNULL(P.Tax1, 0) + ISNULL(P.Tax2, 0) + ISNULL(P.Tax3, 0) END,
           P.Odometer, CAST(P.TransNo AS varchar(30)), LEFT(P.Account, 100),
           P.PumpLabel, LEFT(COALESCE(P.VehicleCardLong, NULLIF(P.VehicleCardNumber, '0')), 30), P.DistanceSinceLast,
           LEFT(COALESCE(P.DriverCardLong, NULLIF(P.DriverCardNumber, '0')), 30),
           CASE WHEN U.UnitNumber IS NOT NULL THEN LEFT(P.VehicleNumber, 20) END
    FROM dbo.vFuelYardTrans AS P
    OUTER APPLY (SELECT TOP (1) M.UnitNumber FROM dbo.FuelYardCardUnit AS M
                 WHERE M.VehicleCard = LEFT(COALESCE(P.VehicleCardLong, NULLIF(P.VehicleCardNumber, '0')), 30)
                   AND (M.FromDate IS NULL OR P.TransDate >= M.FromDate) AND (M.ToDate IS NULL OR P.TransDate <= M.ToDate)
                 ORDER BY CASE M.Source WHEN 'Manual' THEN 0 ELSE 1 END, M.FromDate DESC) AS U;

    -- YardSheet: bulk deliveries on the Yard Fuel workbook (DEF rows have only a month)
    INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, Site, Supplier, ProductType, ProductName, Litres, UnitPrice, Amount,
                    InvoiceNo, SourceFile)
    SELECT 'YardSheet', 'Tank', CAST(Y.FuelYardDeliveryID AS varchar(20)), Y.FuelYardDeliveryID, COALESCE(Y.DeliveryDate, Y.MonthStart), Y.Site,
           Y.Supplier, Y.ProductType, Y.ProductType, Y.Litres, Y.PricePerLitre, Y.TotalCost, Y.Invoice, Y.SourceFile
    FROM dbo.FuelYardDelivery AS Y;

    -- Invoice: bulk supplier invoices; Site = the yard the cost belongs to (Intranet fixes applied)
    INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, Site, Location, Supplier, ProductType, ProductName, Litres, UnitPrice,
                    Amount, SubTotal, FET, PRT, HST, TaxTotal, InvoiceNo, BOL, Account, SourceFile)
    SELECT 'Invoice', 'Tank', CAST(I.FuelYardInvoiceID AS varchar(20)), I.FuelYardInvoiceID, ISNULL(I.InvoiceDate, CAST(I.LoadedAt AS date)),
           C.CostSite, LEFT(I.DeliveryAddress, 150), I.Supplier, V.ProductType, V.Description, V.Litres, V.UnitPrice,
           I.TotalDue, I.SubTotal, I.FET, I.PRT, I.HST, I.TaxTotal, I.InvoiceNo, I.BOL, I.AccountNo, I.SourceFile
    FROM dbo.FuelYardInvoice AS I
    JOIN dbo.vFuelYardInvoice AS V ON V.FuelYardInvoiceID = I.FuelYardInvoiceID
    JOIN dbo.vFuelYardInvoiceCost AS C ON C.FuelYardInvoiceID = I.FuelYardInvoiceID;

    -- TankMonitor: measured deliveries into yard tanks (only if the tank monitor import is installed)
    IF OBJECT_ID('dbo.FuelTankDelivery', 'U') IS NOT NULL
        EXEC (N'INSERT INTO #S (Source, Direction, SourceKey, SourceID, TransDate, TransDateTime, Site, ProductType, ProductName, Litres, SourceFile)
                SELECT ''TankMonitor'', ''Tank'', CAST(T.FuelTankDeliveryID AS varchar(20)), T.FuelTankDeliveryID, CAST(T.StartTime AS date), T.StartTime,
                       T.Site, CASE WHEN T.Product LIKE ''%DEF%'' THEN ''DEF'' ELSE ''Diesel'' END, LEFT(T.Product, 60),
                       ISNULL(T.DeliveredNetL, T.DeliveredGrossL), T.SourceFile
                FROM dbo.FuelTankDelivery AS T;');

    BEGIN TRAN;

    -- merge the managed sources (PetroPass rows are written by the import and left alone here)
    MERGE dbo.FuelTransaction AS F
    USING #S AS S ON F.Source = S.Source AND F.SourceKey = S.SourceKey
    WHEN MATCHED AND EXISTS (
            SELECT S.TransDate, S.TransDateTime, S.VehicleNumber, S.DriverName, S.CardNumber, S.Site, S.Location, S.City, S.Province, S.Supplier,
                   S.ProductType, S.ProductName, S.Litres, S.UnitPrice, S.Amount, S.SubTotal, S.FET, S.PRT, S.HST, S.TaxTotal, S.Odometer,
                   S.InvoiceNo, S.DocumentNo, S.BOL, S.Account, S.SourceFile, S.Pump, S.VehicleCard, S.DistanceSinceLast, S.DriverCard, S.PumpUnit
            EXCEPT
            SELECT F.TransDate, F.TransDateTime, F.VehicleNumber, F.DriverName, F.CardNumber, F.Site, F.Location, F.City, F.Province, F.Supplier,
                   F.ProductType, F.ProductName, F.Litres, F.UnitPrice, F.Amount, F.SubTotal, F.FET, F.PRT, F.HST, F.TaxTotal, F.Odometer,
                   F.InvoiceNo, F.DocumentNo, F.BOL, F.Account, F.SourceFile, F.Pump, F.VehicleCard, F.DistanceSinceLast, F.DriverCard, F.PumpUnit)
        THEN UPDATE SET TransDate = S.TransDate, TransDateTime = S.TransDateTime, VehicleNumber = S.VehicleNumber, DriverName = S.DriverName,
                        CardNumber = S.CardNumber, Site = S.Site, Location = S.Location, City = S.City, Province = S.Province,
                        Supplier = S.Supplier, ProductType = S.ProductType, ProductName = S.ProductName, Litres = S.Litres,
                        UnitPrice = S.UnitPrice, Amount = S.Amount, SubTotal = S.SubTotal, FET = S.FET, PRT = S.PRT, HST = S.HST,
                        TaxTotal = S.TaxTotal, Odometer = S.Odometer, InvoiceNo = S.InvoiceNo, DocumentNo = S.DocumentNo, BOL = S.BOL,
                        Account = S.Account, SourceFile = S.SourceFile, SourceID = S.SourceID,
                        Pump = S.Pump, VehicleCard = S.VehicleCard, DistanceSinceLast = S.DistanceSinceLast, DriverCard = S.DriverCard,
                        PumpUnit = S.PumpUnit, UpdatedAt = GETDATE()
    WHEN NOT MATCHED BY TARGET
        THEN INSERT (Source, Direction, SourceKey, SourceID, TransDate, TransDateTime, VehicleNumber, DriverName, CardNumber, Site, Location,
                     City, Province, Supplier, ProductType, ProductName, Litres, UnitPrice, Amount, SubTotal, FET, PRT, HST, TaxTotal,
                     Odometer, InvoiceNo, DocumentNo, BOL, Account, SourceFile, Pump, VehicleCard, DistanceSinceLast, DriverCard, PumpUnit)
             VALUES (S.Source, S.Direction, S.SourceKey, S.SourceID, S.TransDate, S.TransDateTime, S.VehicleNumber, S.DriverName, S.CardNumber,
                     S.Site, S.Location, S.City, S.Province, S.Supplier, S.ProductType, S.ProductName, S.Litres, S.UnitPrice, S.Amount,
                     S.SubTotal, S.FET, S.PRT, S.HST, S.TaxTotal, S.Odometer, S.InvoiceNo, S.DocumentNo, S.BOL, S.Account, S.SourceFile,
                     S.Pump, S.VehicleCard, S.DistanceSinceLast, S.DriverCard, S.PumpUnit)
    WHEN NOT MATCHED BY SOURCE AND F.Source IN ('CardFile', 'YardPump', 'YardSheet', 'Invoice', 'TankMonitor')
        THEN DELETE;

    -- ---- matching ------------------------------------------------------------
    -- (2026-12-13) start each run from the supplier's own truck: a purchase moved to its card file row's truck on an earlier
    -- run goes back to what the supplier said (PumpUnit) and is matched again. A wrong match can't hold itself in place.
    UPDATE dbo.FuelTransaction SET VehicleNumber = PumpUnit, PumpUnit = NULL, UpdatedAt = GETDATE()
    WHERE Source IN ('PetroPass', 'Stinson', 'Esso', 'Ultramar') AND PumpUnit IS NOT NULL;

    CREATE TABLE #M (A int NOT NULL, B int NOT NULL, MatchStatus varchar(30) NULL);   -- A = daily / sheet side, B = card file / invoice side

    -- yard pump <-> card file *YF* (pairs made by usp_FuelYardMatch)
    INSERT INTO #M (A, B, MatchStatus)
    SELECT P.FuelTransactionID, C.FuelTransactionID, M.MatchStatus
    FROM dbo.FuelYardCardMatch AS M
    JOIN dbo.FuelTransaction AS P ON P.Source = 'YardPump' AND P.SourceID = M.FuelYardTransID
    JOIN dbo.FuelTransaction AS C ON C.Source = 'CardFile' AND C.SourceID = M.FuelDetailID;

    -- PetroPass / Stinson / Esso / Ultramar <-> card file: same truck and product, closest litres within 1 L, one to one;
    -- same day first, then the day before / after (fills around midnight, the card file's date)
    DECLARE @n int, @days int = 0;
    WHILE @days <= 1
    BEGIN
    SET @n = 1;
    WHILE @n > 0
    BEGIN
        ;WITH Cand AS (
            SELECT P.FuelTransactionID AS A, C.FuelTransactionID AS B,
                   ROW_NUMBER() OVER (PARTITION BY P.FuelTransactionID ORDER BY ABS(P.Litres - C.Litres), C.FuelTransactionID) AS ra,
                   ROW_NUMBER() OVER (PARTITION BY C.FuelTransactionID ORDER BY ABS(P.Litres - C.Litres), P.FuelTransactionID) AS rb
            FROM dbo.FuelTransaction AS P
            JOIN dbo.FuelTransaction AS C
              ON C.Source = 'CardFile' AND C.VehicleNumber = P.VehicleNumber AND ABS(DATEDIFF(day, C.TransDate, P.TransDate)) <= @days
             AND C.ProductType = P.ProductType AND ABS(C.Litres - P.Litres) <= 1
             -- the card file row must be the same supplier's (2026-12-13: an Esso fill was paired with a PetroPass row)
         -- (2026-12-13) the card file sometimes tags Ultramar *EX* ("*EX*Ultramar,Ottawa", Mar-Apr 2025): the name counts too
         -- (2026-12-13) and sometimes adds the pump date to the tag: *UL-0928*Ottawa (posted Oct 1). '*UL%' covers both.
             AND (   (P.Source = 'Ultramar'  AND (C.Location LIKE '*UL%' OR C.Location LIKE '%ULTRAMAR%'))
                  OR (P.Source = 'PetroPass' AND (C.Location LIKE '*PC%' OR C.Location LIKE '%PETRO%CAN%' OR C.Location LIKE '%PETROPASS%'))
                  OR (P.Source IN ('Esso', 'Stinson') AND C.Location NOT LIKE '*UL%' AND C.Location NOT LIKE '*PC%' AND C.Location NOT LIKE '*YF*%'
                      AND C.Location NOT LIKE '%ULTRAMAR%' AND C.Location NOT LIKE '%PETRO%CAN%' AND C.Location NOT LIKE '%PETROPASS%'))
            WHERE P.Source IN ('PetroPass', 'Stinson', 'Esso', 'Ultramar') AND P.VehicleNumber IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = P.FuelTransactionID OR #M.B = P.FuelTransactionID)
              AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = C.FuelTransactionID OR #M.B = C.FuelTransactionID)
        )
        INSERT INTO #M (A, B, MatchStatus)
        SELECT A, B, CASE WHEN @days = 0 THEN 'Match' ELSE 'Match (1 day apart)' END FROM Cand WHERE ra = 1 AND rb = 1;
        SET @n = @@ROWCOUNT;
    END
    SET @days = @days + 1;
    END

    -- supplier purchases with no truck yet (Stinson statement): same product, day +/- 1, litres within 0.05 L,
    -- and only where exactly one card file row fits (and that row fits only this purchase)
    ;WITH Cand AS (
        SELECT P.FuelTransactionID AS A, C.FuelTransactionID AS B,
               COUNT(*) OVER (PARTITION BY P.FuelTransactionID) AS na,
               COUNT(*) OVER (PARTITION BY C.FuelTransactionID) AS nb
        FROM dbo.FuelTransaction AS P
        JOIN dbo.FuelTransaction AS C
          ON C.Source = 'CardFile' AND C.ProductType = P.ProductType AND ABS(DATEDIFF(day, C.TransDate, P.TransDate)) <= 1
         AND ABS(C.Litres - P.Litres) <= 0.05
         -- the card file row must be from the same supplier (its *XX* tag), so a round fill like 400.00 L at another
         -- supplier doesn't make the match ambiguous (2026-12-12). Stinson cardlocks show under *EX*.
         -- (2026-12-13) the card file sometimes tags Ultramar *EX* ("*EX*Ultramar,Ottawa", Mar-Apr 2025): the name counts too
         AND (   (P.Source = 'Ultramar'  AND (C.Location LIKE '*UL%' OR C.Location LIKE '%ULTRAMAR%'))
              OR (P.Source = 'PetroPass' AND (C.Location LIKE '*PC%' OR C.Location LIKE '%PETRO%CAN%' OR C.Location LIKE '%PETROPASS%'))
              OR (P.Source IN ('Esso', 'Stinson') AND C.Location NOT LIKE '*UL%' AND C.Location NOT LIKE '*PC%' AND C.Location NOT LIKE '*YF*%'
                  AND C.Location NOT LIKE '%ULTRAMAR%' AND C.Location NOT LIKE '%PETRO%CAN%' AND C.Location NOT LIKE '%PETROPASS%'))
        WHERE P.Source IN ('PetroPass', 'Stinson', 'Esso', 'Ultramar') AND P.VehicleNumber IS NULL
          AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = P.FuelTransactionID OR #M.B = P.FuelTransactionID)
          AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = C.FuelTransactionID OR #M.B = C.FuelTransactionID)
    )
    INSERT INTO #M (A, B, MatchStatus)
    SELECT A, B, 'Match (by litres)' FROM Cand WHERE na = 1 AND nb = 1;

    -- 2026-12-12: same purchase, different truck. A daily purchase still unmatched (its truck from the supplier, a card's
    -- learned truck, a keying slip) against a card file row still unmatched: same product, day +/- 1, litres within 0.05 L,
    -- and only where exactly one row fits each way. MatchStatus 'Match (truck differs)' flags the two trucks for a look.
    ;WITH Cand AS (
        SELECT P.FuelTransactionID AS A, C.FuelTransactionID AS B,
               COUNT(*) OVER (PARTITION BY P.FuelTransactionID) AS na,
               COUNT(*) OVER (PARTITION BY C.FuelTransactionID) AS nb
        FROM dbo.FuelTransaction AS P
        JOIN dbo.FuelTransaction AS C
          ON C.Source = 'CardFile' AND C.ProductType = P.ProductType AND ABS(DATEDIFF(day, C.TransDate, P.TransDate)) <= 1
         AND ABS(C.Litres - P.Litres) <= 0.05 AND ISNULL(C.Location, '') NOT LIKE '*YF*%'
         -- the card file row must be from the same supplier (its *XX* tag), so a round fill like 400.00 L at another
         -- supplier doesn't make the match ambiguous (2026-12-12). Stinson cardlocks show under *EX*.
         -- (2026-12-13) the card file sometimes tags Ultramar *EX* ("*EX*Ultramar,Ottawa", Mar-Apr 2025): the name counts too
         AND (   (P.Source = 'Ultramar'  AND (C.Location LIKE '*UL%' OR C.Location LIKE '%ULTRAMAR%'))
              OR (P.Source = 'PetroPass' AND (C.Location LIKE '*PC%' OR C.Location LIKE '%PETRO%CAN%' OR C.Location LIKE '%PETROPASS%'))
              OR (P.Source IN ('Esso', 'Stinson') AND C.Location NOT LIKE '*UL%' AND C.Location NOT LIKE '*PC%' AND C.Location NOT LIKE '*YF*%'
                  AND C.Location NOT LIKE '%ULTRAMAR%' AND C.Location NOT LIKE '%PETRO%CAN%' AND C.Location NOT LIKE '%PETROPASS%'))
        WHERE P.Source IN ('PetroPass', 'Stinson', 'Esso', 'Ultramar') AND P.VehicleNumber IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = P.FuelTransactionID OR #M.B = P.FuelTransactionID)
          AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = C.FuelTransactionID OR #M.B = C.FuelTransactionID)
    )
    INSERT INTO #M (A, B, MatchStatus)
    SELECT A, B, CASE WHEN EXISTS (SELECT 1 FROM dbo.FuelTransaction X JOIN dbo.FuelTransaction Y ON Y.FuelTransactionID = Cand.B
                                    WHERE X.FuelTransactionID = Cand.A AND ISNULL(X.VehicleNumber, '') = ISNULL(Y.VehicleNumber, ''))
                      THEN 'Match (by litres)' ELSE 'Match (truck differs)' END
    FROM Cand WHERE na = 1 AND nb = 1;

    -- 2026-12-13: same purchase, dates up to 4 days apart. Ultramar's invoice has the pump date, the card file sometimes a
    -- later one (870: Sep 28 on the invoice, Oct 1 on the card file), so each fill showed twice, one copy "not on the pay
    -- sheet". Same supplier and product, litres within 0.02 L, exactly one row fitting each way; a whole-litre fill
    -- (300.00 L) only on the same truck, since round amounts repeat.
    ;WITH Cand AS (
        SELECT P.FuelTransactionID AS A, C.FuelTransactionID AS B,
               COUNT(*) OVER (PARTITION BY P.FuelTransactionID) AS na,
               COUNT(*) OVER (PARTITION BY C.FuelTransactionID) AS nb
        FROM dbo.FuelTransaction AS P
        JOIN dbo.FuelTransaction AS C
          ON C.Source = 'CardFile' AND C.ProductType = P.ProductType AND ABS(DATEDIFF(day, C.TransDate, P.TransDate)) <= 4
         AND ABS(C.Litres - P.Litres) <= 0.02 AND ISNULL(C.Location, '') NOT LIKE '*YF*%'
         AND (P.Litres <> FLOOR(P.Litres) OR ISNULL(C.VehicleNumber, '') = ISNULL(P.VehicleNumber, ''))
         AND (   (P.Source = 'Ultramar'  AND (C.Location LIKE '*UL%' OR C.Location LIKE '%ULTRAMAR%'))
              OR (P.Source = 'PetroPass' AND (C.Location LIKE '*PC%' OR C.Location LIKE '%PETRO%CAN%' OR C.Location LIKE '%PETROPASS%'))
              OR (P.Source IN ('Esso', 'Stinson') AND C.Location NOT LIKE '*UL%' AND C.Location NOT LIKE '*PC%' AND C.Location NOT LIKE '*YF*%'
                  AND C.Location NOT LIKE '%ULTRAMAR%' AND C.Location NOT LIKE '%PETRO%CAN%' AND C.Location NOT LIKE '%PETROPASS%'))
        WHERE P.Source IN ('PetroPass', 'Stinson', 'Esso', 'Ultramar')
          AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = P.FuelTransactionID OR #M.B = P.FuelTransactionID)
          AND NOT EXISTS (SELECT 1 FROM #M WHERE #M.A = C.FuelTransactionID OR #M.B = C.FuelTransactionID)
    )
    INSERT INTO #M (A, B, MatchStatus)
    SELECT A, B, CASE WHEN EXISTS (SELECT 1 FROM dbo.FuelTransaction X JOIN dbo.FuelTransaction Y ON Y.FuelTransactionID = Cand.B
                                    WHERE X.FuelTransactionID = Cand.A AND ISNULL(X.VehicleNumber, '') = ISNULL(Y.VehicleNumber, ''))
                      THEN 'Match (days apart)' ELSE 'Match (truck differs)' END
    FROM Cand WHERE na = 1 AND nb = 1;

    -- sheet <-> invoice (with the Intranet's fixes)
    INSERT INTO #M (A, B, MatchStatus)
    SELECT S.FuelTransactionID, I.FuelTransactionID, X.InvoiceStatus
    FROM dbo.vFuelYardDeliveryInvoice AS X
    JOIN dbo.FuelTransaction AS S ON S.Source = 'YardSheet' AND S.SourceID = X.FuelYardDeliveryID
    JOIN dbo.FuelTransaction AS I ON I.Source = 'Invoice' AND I.SourceID = X.FuelYardInvoiceID
    WHERE X.FuelYardDeliveryID IS NOT NULL AND X.FuelYardInvoiceID IS NOT NULL;

    -- tank monitor -> sheet (one way: the tank row points at the sheet row)
    CREATE TABLE #T (TankID int NOT NULL, SheetID int NOT NULL, MatchStatus varchar(30) NULL);
    IF OBJECT_ID('dbo.vFuelYardDeliveryTankCheck', 'V') IS NOT NULL
        EXEC (N'INSERT INTO #T (TankID, SheetID, MatchStatus)
                SELECT T.FuelTransactionID, S.FuelTransactionID, CASE WHEN ABS(ISNULL(X.DiffPct, 0)) <= 1 THEN ''Match'' ELSE ''Qty differs'' END
                FROM dbo.vFuelYardDeliveryTankCheck AS X
                JOIN dbo.FuelTransaction AS T ON T.Source = ''TankMonitor'' AND T.SourceID = X.FuelTankDeliveryID
                JOIN dbo.FuelTransaction AS S ON S.Source = ''YardSheet'' AND S.SourceID = X.FuelYardDeliveryID
                WHERE X.CheckStatus = ''Matched'';');

    -- ---- MatchedToID / MatchStatus --------------------------------------------
    UPDATE F SET MatchedToID = NULL, MatchStatus = 'Unmatched' FROM dbo.FuelTransaction AS F;
    UPDATE F SET MatchedToID = M.B, MatchStatus = M.MatchStatus FROM dbo.FuelTransaction AS F JOIN #M AS M ON M.A = F.FuelTransactionID;
    UPDATE F SET MatchedToID = M.A, MatchStatus = M.MatchStatus FROM dbo.FuelTransaction AS F JOIN #M AS M ON M.B = F.FuelTransactionID;
    UPDATE F SET MatchedToID = T.SheetID, MatchStatus = T.MatchStatus FROM dbo.FuelTransaction AS F JOIN #T AS T ON T.TankID = F.FuelTransactionID;
    UPDATE dbo.FuelTransaction SET MatchStatus = 'Measurement' WHERE Source = 'TankMonitor' AND MatchedToID IS NULL;

    -- ---- trucks set by hand (FuelTransactionUnitFix, 2026-12-13): the fill and the card file row it matches -------
    ;WITH X AS (
        SELECT U.VehicleNumber, COALESCE(F1.FuelTransactionID, F2.FuelTransactionID) AS ID
        FROM dbo.FuelTransactionUnitFix AS U
        LEFT JOIN dbo.FuelTransaction AS F1 ON F1.FuelTransactionID = U.FuelTransactionID AND F1.Source = U.Source
        OUTER APPLY (SELECT TOP (1) F.FuelTransactionID FROM dbo.FuelTransaction AS F
                     WHERE F1.FuelTransactionID IS NULL AND F.Source = U.Source AND F.TransDate = U.TransDate
                       AND ISNULL(F.CardNumber, '') = ISNULL(U.CardNumber, '') AND F.Litres = U.Litres
                     ORDER BY F.FuelTransactionID) AS F2
    )
    UPDATE T SET PumpUnit = CASE WHEN T.Source = 'CardFile' THEN T.PumpUnit ELSE ISNULL(T.PumpUnit, T.VehicleNumber) END,
                 VehicleNumber = X.VehicleNumber, UpdatedAt = GETDATE()
    FROM X
    JOIN dbo.FuelTransaction AS F ON F.FuelTransactionID = X.ID
    JOIN dbo.FuelTransaction AS T ON T.FuelTransactionID IN (F.FuelTransactionID, F.MatchedToID)
    WHERE ISNULL(T.VehicleNumber, '') <> X.VehicleNumber;

    -- ---- the card file's truck wins (2026-12-12) -------------------------------------------
    -- the fuel tax card file is the final record: a daily purchase matched to a card file row takes that row's truck;
    -- what the supplier said is kept in PumpUnit (shown in vFuelTransaction). The next refresh then matches the pair by truck.
    UPDATE S SET PumpUnit = ISNULL(S.PumpUnit, S.VehicleNumber), VehicleNumber = C.VehicleNumber, UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction AS S
    JOIN dbo.FuelTransaction AS C ON C.FuelTransactionID = S.MatchedToID AND C.Source = 'CardFile'
    WHERE S.Source IN ('PetroPass', 'Stinson', 'Esso', 'Ultramar') AND S.VehicleNumber IS NOT NULL
      AND C.VehicleNumber IS NOT NULL AND S.VehicleNumber <> C.VehicleNumber;

    -- ---- trucks for card-only suppliers (Stinson) ------------------------------
    -- 1. from the card file row it matches (also PetroPass rows loaded from a Fuel Pricing Report, which has no truck;
    --    PetroPass cards are not learned below: they follow the driver, not the truck)
    UPDATE S SET VehicleNumber = C.VehicleNumber, UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction AS S
    JOIN dbo.FuelTransaction AS C ON C.FuelTransactionID = S.MatchedToID AND C.Source = 'CardFile'
    WHERE S.Source IN ('Stinson', 'PetroPass', 'Esso', 'Ultramar') AND S.VehicleNumber IS NULL AND C.VehicleNumber IS NOT NULL;

    -- 2. learn each card's usual truck (matched purchases, last 90 days); Manual rows are left alone
    ;WITH U AS (
        SELECT S.Supplier, S.CardNumber, C.VehicleNumber, COUNT(*) AS N,
               ROW_NUMBER() OVER (PARTITION BY S.Supplier, S.CardNumber ORDER BY COUNT(*) DESC, MAX(S.TransDate) DESC) AS rn
        FROM dbo.FuelTransaction AS S
        JOIN dbo.FuelTransaction AS C ON C.FuelTransactionID = S.MatchedToID AND C.Source = 'CardFile'
        WHERE S.Source IN ('Stinson', 'Ultramar') AND S.CardNumber IS NOT NULL AND C.VehicleNumber IS NOT NULL   -- Ultramar cards too (2026-12-12)
          AND S.TransDate >= DATEADD(day, -90, GETDATE())
        GROUP BY S.Supplier, S.CardNumber, C.VehicleNumber
    )
    MERGE dbo.FuelCardVehicle AS T
    USING (SELECT Supplier, CardNumber, VehicleNumber, N FROM U WHERE rn = 1) AS X
       ON T.Supplier = X.Supplier AND T.CardNumber = X.CardNumber
    WHEN MATCHED AND T.Method = 'Learned' AND (T.VehicleNumber <> X.VehicleNumber OR ISNULL(T.Matches, -1) <> X.N)
        THEN UPDATE SET VehicleNumber = X.VehicleNumber, Matches = X.N, UpdatedAt = GETDATE()
    WHEN NOT MATCHED BY TARGET
        THEN INSERT (Supplier, CardNumber, VehicleNumber, Method, Matches) VALUES (X.Supplier, X.CardNumber, X.VehicleNumber, 'Learned', X.N);

    -- 2b. (2026-12-13) still without a truck (a purchase the card file is missing, e.g. Ultramar's): the truck of the same
    --     card's nearest purchase that did match the card file, within 60 days. Works for old purchases too (the learned
    --     card truck in step 2 only looks at the last 90 days).
    UPDATE S SET VehicleNumber = X.VehicleNumber, UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction AS S
    CROSS APPLY (SELECT TOP (1) C2.VehicleNumber
                 FROM dbo.FuelTransaction AS M
                 JOIN dbo.FuelTransaction AS C2 ON C2.FuelTransactionID = M.MatchedToID AND C2.Source = 'CardFile'
                 WHERE M.Source = S.Source AND M.CardNumber = S.CardNumber AND C2.VehicleNumber IS NOT NULL
                   AND ABS(DATEDIFF(day, M.TransDate, S.TransDate)) <= 60
                 ORDER BY ABS(DATEDIFF(day, M.TransDate, S.TransDate))) AS X
    WHERE S.Source IN ('Stinson', 'Ultramar') AND S.VehicleNumber IS NULL AND S.CardNumber IS NOT NULL;

    -- 3. purchases still without a truck: the card's truck
    UPDATE S SET VehicleNumber = V.VehicleNumber, UpdatedAt = GETDATE()
    FROM dbo.FuelTransaction AS S
    JOIN dbo.FuelCardVehicle AS V ON V.Supplier = S.Supplier AND V.CardNumber = S.CardNumber
    WHERE S.Source IN ('Stinson', 'Ultramar') AND S.VehicleNumber IS NULL;

    -- 4. still none: the card's truck on the supplier's card list (dbo.FuelCard, script 14; 2026-12-06)
    IF OBJECT_ID('dbo.FuelCard', 'U') IS NOT NULL
        EXEC (N'UPDATE S SET VehicleNumber = C.VehicleNumber, UpdatedAt = GETDATE()
                FROM dbo.FuelTransaction AS S
                JOIN dbo.FuelCard AS C ON C.Supplier = S.Supplier AND C.CardNumber = S.CardNumber
                WHERE S.Source IN (''Esso'', ''Stinson'') AND S.VehicleNumber IS NULL AND C.VehicleNumber IS NOT NULL;');

    -- ---- PetroPass driver from the card (2026-12-10) ------------------------------------
    -- a purchase with no driver on its report: the driver on the same card's nearest named purchase, within 90 days
    -- (the latest one before it wins a tie). Recomputed each run, so a card handed to another driver follows along.
    UPDATE S SET CardDriverName = X.DriverName
    FROM dbo.FuelTransaction AS S
    OUTER APPLY (SELECT TOP (1) D.DriverName FROM dbo.FuelTransaction AS D
                 WHERE D.Source = 'PetroPass' AND D.CardNumber = S.CardNumber AND D.DriverName IS NOT NULL
                   AND ABS(DATEDIFF(day, D.TransDate, S.TransDate)) <= 90
                 ORDER BY ABS(DATEDIFF(day, D.TransDate, S.TransDate)), CASE WHEN D.TransDate <= S.TransDate THEN 0 ELSE 1 END, D.TransDate DESC) AS X
    WHERE S.Source = 'PetroPass' AND S.DriverName IS NULL AND S.CardNumber IS NOT NULL
      AND ISNULL(S.CardDriverName, '') <> ISNULL(X.DriverName, '');
    UPDATE dbo.FuelTransaction SET CardDriverName = NULL WHERE CardDriverName IS NOT NULL AND (Source <> 'PetroPass' OR DriverName IS NOT NULL);

    -- ---- fraud charges (script 17, 2026-12-10): re-found by ID or details after the merge -----
    IF OBJECT_ID('dbo.usp_FuelFraudApply', 'P') IS NOT NULL
        EXEC dbo.usp_FuelFraudApply @Recount = 0;

    -- ---- Counted (month close rules) --------------------------------------------------
    EXEC dbo.usp_FuelTransactionCount;

    COMMIT;

    -- ProFuel's yard deliveries with their invoices (script 16, 2026-12-10)
    IF OBJECT_ID('dbo.usp_FuelYardReceivedRefresh', 'P') IS NOT NULL
        EXEC dbo.usp_FuelYardReceivedRefresh;

    -- each truck's measured litres per point of gauge (script 12), from the fill-ups just matched
    IF OBJECT_ID('dbo.usp_PNetTruckFuelCalRefresh', 'P') IS NOT NULL
        EXEC dbo.usp_PNetTruckFuelCalRefresh;

    -- yard prices from the bulk diesel invoices of the last 60 days (script 23, 2026-12-17): a new delivery invoice sets
    -- its yard's price in dbo.FuelPrice (unit price + non-HST taxes, from the invoice date). A failure here never fails
    -- the refresh; it's in the next run's log as a warning.
    IF OBJECT_ID('dbo.usp_FuelYardPriceSync', 'P') IS NOT NULL
    BEGIN TRY
        EXEC dbo.usp_FuelYardPriceSync @Apply = 1, @Quiet = 1;
    END TRY
    BEGIN CATCH
        IF XACT_STATE() <> 0 ROLLBACK;      -- the refresh itself is already committed above
        PRINT 'WARNING: yard price update failed: ' + ERROR_MESSAGE();
    END CATCH

    SELECT Source, Direction, COUNT(*) AS [Rows], SUM(CASE WHEN Counted = 1 THEN 1 ELSE 0 END) AS Counted,
           SUM(CASE WHEN MatchedToID IS NOT NULL THEN 1 ELSE 0 END) AS Matched
    FROM dbo.FuelTransaction GROUP BY Source, Direction ORDER BY Direction, Source;
END
GO
