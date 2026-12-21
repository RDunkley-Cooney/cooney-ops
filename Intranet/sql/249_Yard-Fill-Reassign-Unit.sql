-- Yard Fuel Check: reassign a pump fill to another unit (a card for one truck used to fuel another, e.g. a broker 800-series truck).
-- dbo.FuelYardFillUnit holds one row per reassigned fill (written by the Reassign button). vFuelYardTrans then shows the assigned unit as VehicleNumber
-- (so every report that reads it follows) and keeps the card's unit as OrigVehicleNumber, which usp_FuelYardMatch uses so the card pair does not break.
-- Run in SSMS against DBA, all at once. Safe to run again. It ends by re-running the match.
USE DBA;
GO
IF OBJECT_ID('dbo.FuelYardFillUnit', 'U') IS NULL
    CREATE TABLE dbo.FuelYardFillUnit (
        FuelYardTransID int NOT NULL CONSTRAINT PK_FuelYardFillUnit PRIMARY KEY,
        OrigUnit        varchar(20) NULL,           -- what the card said
        ActualUnit      varchar(20) NOT NULL,       -- the unit the fuel is assigned to
        Note            varchar(200) NULL,
        ChangedBy       varchar(100) NULL,
        ChangedAt       datetime NOT NULL CONSTRAINT DF_FuelYardFillUnit_At DEFAULT GETDATE()
    );
GO
GRANT SELECT ON dbo.FuelYardFillUnit TO [report_ro];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.FuelYardFillUnit TO [fuel_editor];
GO
ALTER VIEW dbo.vFuelYardTrans
AS
SELECT T.FuelYardTransID, T.TransDateTime, CAST(T.TransDateTime AS date) AS TransDate,         CAST(COALESCE(OV.ActualUnit, COALESCE(NULLIF(LTRIM(RTRIM(VC.UnitCode)), ''), NULLIF(LTRIM(RTRIM(VC.Description)), ''),                       NULLIF(LTRIM(RTRIM(T.UnitDesc)), ''), NULLIF(LTRIM(RTRIM(T.UserUnit)), ''))) AS varchar(20)) AS VehicleNumber,         NULLIF(LTRIM(RTRIM(OC.Description)), '') AS DriverName,         PR.Product AS ProductName,         CASE WHEN PR.Product LIKE '%DEF%' OR PR.Product LIKE '%EXHAUST%' OR PR.Product LIKE '%UREA%' OR PR.Product LIKE '%BLUE%'              THEN 'DEF' ELSE 'Diesel' END AS ProductType,         CAST(CASE WHEN PU.UnitName LIKE '%GAL%' THEN T.FuelIssued * 3.785411784 ELSE T.FuelIssued END AS decimal(10, 2)) AS Litres,         T.FuelIssued AS Quantity, PU.UnitName AS QuantityUnit,         CAST(T.FuelPrice AS decimal(9, 4)) AS Price, CAST(T.Total AS decimal(12, 2)) AS Total,         T.Odometer, T.OdometerPrev, T.[Hours],         L.Location AS Site, PC.PCUCode, T.PCUID, T.PumpID, T.TankID, TK.TankCode,         T.VehicleNo AS VehicleCard, VC.Description AS VehicleCardDesc, VC.UnitCode AS VehicleCardUnit,         T.OperatorNo AS DriverCard, T.UnitDesc, T.UserUnit, T.Misc1, T.Misc2, T.Misc3,         A.Account, A.Description AS AccountDesc, T.Remarks, T.TransNo, T.AccessID, T.LoadedAt,         /* 2026-11-26: more of what the pump system records (all already loaded; nothing new is read from Access) */         CAST(CAST(T.OperatorNo AS bigint) AS varchar(30)) AS DriverCardNumber,         COALESCE(NULLIF(NULLIF(LTRIM(RTRIM(T.LongCardNumber_Op)), ''), '0'), NULLIF(NULLIF(LTRIM(RTRIM(OC.CardNumberLong)), ''), '0')) AS DriverCardLong,         OC.VehicleGroup AS DriverGroup, OC.Category AS DriverCategory, OC.Misc AS DriverCardMisc, OC.Enabled AS DriverCardEnabled,         CAST(CAST(T.VehicleNo AS bigint) AS varchar(30)) AS VehicleCardNumber,         /* LongCardNumber_Veh = the card that activated the pump (Rob, 2026-11-26); 0 = none */         COALESCE(NULLIF(NULLIF(LTRIM(RTRIM(T.LongCardNumber_Veh)), ''), '0'), NULLIF(NULLIF(LTRIM(RTRIM(VC.CardNumberLong)), ''), '0')) AS VehicleCardLong,         VC.VehicleGroup, VC.Category AS VehicleCategory, COALESCE(NULLIF(LTRIM(RTRIM(T.Licence)), ''), VC.Licence) AS Licence,         VC.Misc AS VehicleCardMisc, VC.Enabled AS VehicleCardEnabled,         CAST(ISNULL(NULLIF(LTRIM(RTRIM(PC.PCUCode)), '') + ' ', '') + 'Pump ' + CAST(T.PumpID AS varchar(5)) AS varchar(60)) AS PumpLabel,         PC.Description AS PCUDescription, TK.Description AS TankDescription, CAST(TK.TankCapacity AS decimal(12, 1)) AS TankCapacity,         CAST(T.TankVolume AS decimal(12, 1)) AS TankVolume,         NULLIF(LTRIM(RTRIM(ISNULL(L.Street, '') + ' ' + ISNULL(L.City, '') + ' ' + ISNULL(L.ProvinceState, ''))), '') AS SiteAddress,         T.Term AS Terminal,         CASE WHEN T.Odometer > 0 AND T.OdometerPrev > 0 AND T.Odometer - T.OdometerPrev BETWEEN 1 AND 10000              THEN T.Odometer - T.OdometerPrev END AS DistanceSinceLast,         CAST(CASE WHEN T.Odometer > 0 AND T.OdometerPrev > 0 AND T.Odometer - T.OdometerPrev BETWEEN 1 AND 10000 AND T.FuelIssued > 0                   THEN (CASE WHEN PU.UnitName LIKE '%GAL%' THEN T.FuelIssued * 3.785411784 ELSE T.FuelIssued END) * 100.0 / (T.Odometer - T.OdometerPrev) END              AS decimal(7, 1)) AS L100kmSinceLast,         T.HoursPrev, CASE WHEN T.[Hours] > 0 AND T.HoursPrev > 0 AND T.[Hours] >= T.HoursPrev THEN T.[Hours] - T.HoursPrev END AS HoursSinceLast,         CAST(T.FuelCost AS decimal(9, 4)) AS UnitCost, CAST(T.FuelDiscount AS decimal(9, 4)) AS Discount,         CAST(T.TotalCost AS decimal(12, 2)) AS TotalCost, CAST(T.TotalBeforeGSTPST AS decimal(12, 2)) AS TotalBeforeTax,         CAST(T.Tax1 AS decimal(12, 2)) AS Tax1, CAST(T.Tax2 AS decimal(12, 2)) AS Tax2, CAST(T.Tax3 AS decimal(12, 2)) AS Tax3, T.TaxGroupName,         T.Processed, T.Posted, T.DatePosted, T.InvoiceNo AS PumpInvoiceNo,
         /* 2026-12-04: a fill can be reassigned to another unit (Yard Fuel Check). VehicleNumber is then the unit it is assigned to; OrigVehicleNumber stays what the card said, and is what the card match uses. */
         CAST(COALESCE(NULLIF(LTRIM(RTRIM(VC.UnitCode)), ''), NULLIF(LTRIM(RTRIM(VC.Description)), ''),                       NULLIF(LTRIM(RTRIM(T.UnitDesc)), ''), NULLIF(LTRIM(RTRIM(T.UserUnit)), '')) AS varchar(20)) AS OrigVehicleNumber, OV.ActualUnit AS ReassignedTo, OV.Note AS ReassignNote
FROM dbo.FuelYardTrans AS T
LEFT JOIN dbo.FuelYardProduct  AS PR ON PR.ProductID = T.ProductID
LEFT JOIN dbo.FuelYardPCU      AS PC ON PC.PCUID = T.PCUID
LEFT JOIN dbo.FuelYardLocation AS L  ON L.LocationID = PC.LocationID
LEFT JOIN dbo.FuelYardTank     AS TK ON TK.TankID = T.TankID
LEFT JOIN dbo.FuelYardFillUnit AS OV ON OV.FuelYardTransID = T.FuelYardTransID
LEFT JOIN dbo.FuelYardAccount  AS A  ON A.AccountID = COALESCE(T.AccountID_Veh, T.AccountID_Op)
OUTER APPLY (SELECT TOP (1) P.UnitName FROM dbo.FuelYardPump AS P               WHERE P.PCUID = T.PCUID AND P.PumpID = T.PumpID) AS PU
OUTER APPLY (SELECT TOP (1) C.UnitCode, C.Description, C.CardNumberLong, C.VehicleGroup, C.Category, C.Licence, C.Misc, C.Enabled               FROM dbo.FuelYardCard AS C               WHERE C.Number = T.VehicleNo AND C.Vehicle = 1               ORDER BY CASE WHEN C.FacilityCode = T.FacilityCode_Veh THEN 0 ELSE 1 END) AS VC
OUTER APPLY (SELECT TOP (1) C.Description, C.CardNumberLong, C.VehicleGroup, C.Category, C.Misc, C.Enabled               FROM dbo.FuelYardCard AS C               WHERE C.Number = T.OperatorNo AND C.Vehicle = 0               ORDER BY CASE WHEN C.FacilityCode = T.FacilityCode_Op THEN 0 ELSE 1 END) AS OC;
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
SELECT COUNT(*) AS Reassigned FROM dbo.FuelYardFillUnit;
SELECT TOP (3) FuelYardTransID, VehicleNumber, OrigVehicleNumber, ReassignedTo FROM dbo.vFuelYardTrans ORDER BY FuelYardTransID DESC;   -- the new columns exist
