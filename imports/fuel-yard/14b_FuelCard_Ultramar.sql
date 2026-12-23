/*
    14b_FuelCard_Ultramar.sql   (2026-12-23)   Run on CnySQL1 in DBA as an admin, in SSMS. SQL Server 2008 / 2012. Safe to re-run.
    Needs 14, 15 and 20 (already on the server). Run it BEFORE copying the new Import-FuelYard.ps1; the old one keeps working with it.

    Ultramar's weekly card list (Mondays), loaded by Import-FuelYard.ps1 (Task 31) into dbo.FuelCard next to Esso's.
      1. dbo.FuelCard               two new columns: HolderName (who has the card) and Notes
      2. dbo.usp_FuelCardUpsert     saves them; a new holder is a 'Holder' line in dbo.FuelCardHistory
      3. dbo.vFuelCard, dbo.vFuelCardUsage   show them (the Intranet's Fuel Cards page reads vFuelCardUsage)
      4. dbo.vFuelCardListCompare   Ultramar's list against our own card register (the workbook's PIPELINE tab), by full number
      5. Data Health check FUEL_CARD_COMPARE   one line per difference
      6. the schedule: expected every Monday by 17:00, from Mon, Dec 28, 2026
    ALTER is used where the object exists, so its grants stay. Scripts 14 and 15 hold the same versions of 2 and 3.
*/
USE [DBA];
GO
/* ===== 1. Columns =========================================================== */
-- 2026-12-23: Ultramar's list says who has the card (its Note) and why a card was replaced or stopped
IF COL_LENGTH('dbo.FuelCard', 'HolderName') IS NULL ALTER TABLE dbo.FuelCard ADD HolderName nvarchar(100) NULL;
IF COL_LENGTH('dbo.FuelCard', 'Notes') IS NULL ALTER TABLE dbo.FuelCard ADD Notes nvarchar(1000) NULL;
GO

/* ===== 2. Save one card ===================================================== */
ALTER PROCEDURE dbo.usp_FuelCardUpsert
    @Supplier varchar(30), @CardNumber varchar(30), @VehicleNumber varchar(20), @DriverID varchar(30), @Company varchar(100),
    @Status varchar(10), @ListedAt datetime, @SourceFile varchar(260),
    @HolderName nvarchar(100) = NULL, @Notes nvarchar(1000) = NULL      -- Ultramar only (2026-12-23)
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @veh varchar(20), @st varchar(10), @drv varchar(30), @last datetime, @found bit = 0, @changed bit = 0, @holder nvarchar(100);
    SELECT @veh = VehicleNumber, @st = Status, @drv = DriverID, @last = LastListedAt, @holder = HolderName, @found = 1
    FROM dbo.FuelCard WHERE Supplier = @Supplier AND CardNumber = @CardNumber;

    BEGIN TRAN;
    IF @found = 0
    BEGIN
        INSERT INTO dbo.FuelCard (Supplier, CardNumber, VehicleNumber, DriverID, Company, Status, FirstListedAt, LastListedAt,
                                  StatusSince, VehicleSince, SourceFile, HolderName, Notes)
        VALUES (@Supplier, @CardNumber, @VehicleNumber, @DriverID, @Company, @Status, @ListedAt, @ListedAt, @ListedAt, @ListedAt, @SourceFile, @HolderName, @Notes);
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'New card', NULL, LEFT(@Status + ISNULL(', truck ' + @VehicleNumber, ''), 100), @SourceFile);
        COMMIT;
        SELECT 'New' AS Result;
        RETURN;
    END
    IF @ListedAt < @last
    BEGIN
        COMMIT;
        SELECT 'Older' AS Result;       -- an older list dropped after a newer one: ignored
        RETURN;
    END
    IF ISNULL(@veh, '') <> ISNULL(@VehicleNumber, '')
    BEGIN
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'Vehicle', @veh, @VehicleNumber, @SourceFile);
        SET @changed = 1;
    END
    IF @st <> @Status
    BEGIN
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'Status', @st, @Status, @SourceFile);
        SET @changed = 1;
    END
    IF ISNULL(@drv, '') <> ISNULL(@DriverID, '')
    BEGIN
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'Driver', @drv, @DriverID, @SourceFile);
        SET @changed = 1;
    END
    IF ISNULL(@holder, N'') <> ISNULL(@HolderName, N'')
    BEGIN
        INSERT INTO dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt, Field, OldValue, NewValue, SourceFile)
        VALUES (@Supplier, @CardNumber, @ListedAt, 'Holder', @holder, @HolderName, @SourceFile);
        SET @changed = 1;
    END
    UPDATE dbo.FuelCard
    SET VehicleSince = CASE WHEN ISNULL(VehicleNumber, '') <> ISNULL(@VehicleNumber, '') THEN @ListedAt ELSE VehicleSince END,
        StatusSince = CASE WHEN Status <> @Status THEN @ListedAt ELSE StatusSince END,
        VehicleNumber = @VehicleNumber, DriverID = @DriverID, Company = ISNULL(@Company, Company), Status = @Status,
        LastListedAt = @ListedAt, SourceFile = @SourceFile, HolderName = @HolderName, Notes = @Notes, UpdatedAt = GETDATE()
    WHERE Supplier = @Supplier AND CardNumber = @CardNumber;
    COMMIT;
    SELECT CASE WHEN @changed = 1 THEN 'Changed' ELSE 'Same' END AS Result;
END
GO

/* ===== 3. The views that show it ============================================ */
ALTER VIEW dbo.vFuelCard
AS
SELECT C.Supplier, C.CardNumber, C.VehicleNumber, C.DriverID, C.Company, C.Status, C.StatusSince, C.VehicleSince,
       C.FirstListedAt, C.LastListedAt, C.SourceFile,
       P.LastPurchase, P.LastPurchaseUnit, P.Purchases90d, C.HolderName, C.Notes
FROM dbo.FuelCard AS C
OUTER APPLY (SELECT MAX(F.TransDate) AS LastPurchase,
                    (SELECT TOP 1 F2.VehicleNumber FROM dbo.FuelTransaction F2
                     WHERE F2.Supplier = C.Supplier AND F2.CardNumber = C.CardNumber AND F2.IsFraud = 0 ORDER BY F2.TransDate DESC, F2.TransDateTime DESC) AS LastPurchaseUnit,
                    SUM(CASE WHEN F.TransDate >= DATEADD(day, -90, GETDATE()) THEN 1 ELSE 0 END) AS Purchases90d
             FROM dbo.FuelTransaction AS F
             WHERE F.Supplier = C.Supplier AND F.CardNumber = C.CardNumber AND F.Direction = 'Truck' AND F.IsFraud = 0) AS P;
GO
ALTER VIEW dbo.vFuelCardUsage
AS
SELECT C.Supplier, C.CardKind, C.CardNumber,
       C.Purchases, C.Litres, C.FirstUsed, C.LastUsed, C.Purchases90d, C.Litres90d,
       L.VehicleNumber AS LastTruck, L.DriverName AS LastDriver,
       STUFF((SELECT ', ' + ISNULL(X.VehicleNumber, '?') FROM dbo.vFuelCardUnit X
              WHERE X.Supplier = C.Supplier AND X.CardKind = C.CardKind AND X.CardNumber = C.CardNumber AND X.Purchases90d > 0
              GROUP BY X.VehicleNumber ORDER BY SUM(X.Purchases90d) DESC
              FOR XML PATH('')), 1, 2, '') AS Trucks90d,
       STUFF((SELECT ', ' + X.DriverName FROM dbo.vFuelCardUnit X
              WHERE X.Supplier = C.Supplier AND X.CardKind = C.CardKind AND X.CardNumber = C.CardNumber AND X.Purchases90d > 0 AND X.DriverName IS NOT NULL
              GROUP BY X.DriverName ORDER BY SUM(X.Purchases90d) DESC
              FOR XML PATH('')), 1, 2, '') AS Drivers90d,
       FC.Status AS CardListStatus, FC.VehicleNumber AS CardListTruck, COALESCE(FC.DriverID, FC.HolderName) AS CardListDriver,   -- Ultramar's list: the holder (2026-12-23)
       CV.VehicleNumber AS AssignedTruck, CV.Method AS AssignedHow,
       RG.HolderName AS RegisterHolder, RG.DriverType AS RegisterDriverType, RG.VehicleNumber AS RegisterTruck, RG.Status AS RegisterStatus   -- our card register (script 20, 2026-12-12)
FROM (SELECT Supplier, CardKind, CardNumber, SUM(Purchases) AS Purchases, SUM(Litres) AS Litres, MIN(FirstUsed) AS FirstUsed,
             MAX(LastUsed) AS LastUsed, SUM(Purchases90d) AS Purchases90d, SUM(Litres90d) AS Litres90d
      FROM dbo.vFuelCardUnit GROUP BY Supplier, CardKind, CardNumber) C
OUTER APPLY (SELECT TOP 1 F.VehicleNumber, COALESCE(F.DriverName, F.CardDriverName) AS DriverName FROM dbo.FuelTransaction F
             WHERE F.IsFraud = 0 AND F.Source = CASE WHEN C.Supplier = 'Yard' THEN 'YardPump' ELSE C.Supplier END
               AND C.CardNumber = CASE WHEN C.Supplier <> 'Yard' THEN LTRIM(RTRIM(F.CardNumber))
                                       WHEN C.CardKind = 'Truck' THEN LTRIM(RTRIM(F.VehicleCard)) ELSE LTRIM(RTRIM(F.DriverCard)) END
             ORDER BY F.TransDate DESC, F.TransDateTime DESC) L
LEFT JOIN dbo.FuelCard FC ON FC.Supplier = C.Supplier AND FC.CardNumber = C.CardNumber
LEFT JOIN dbo.FuelCardVehicle CV ON CV.Supplier = C.Supplier AND CV.CardNumber = C.CardNumber
OUTER APPLY (SELECT TOP (1) R.HolderName, R.DriverType, R.VehicleNumber, R.Status FROM dbo.FuelCardRegister R
             WHERE C.Supplier <> 'Yard' AND R.Supplier = C.Supplier
               AND (R.CardNumber = C.CardNumber
                    OR (LEN(REPLACE(C.CardNumber, '.', '')) BETWEEN 4 AND 10 AND RIGHT(R.CardNumber, LEN(REPLACE(C.CardNumber, '.', ''))) = REPLACE(C.CardNumber, '.', '')))
             ORDER BY CASE WHEN R.CardNumber = C.CardNumber THEN 0 ELSE 1 END) RG;
GO

/* ===== 4. Ultramar's list against our register ============================== */
IF OBJECT_ID('dbo.vFuelCardListCompare', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardListCompare;
GO
CREATE VIEW dbo.vFuelCardListCompare
/*  One row per difference; a card with none isn't here. Cards are matched on the full number, padded to 16 digits (Excel can
    drop the zeros in front). Names are compared without what is in brackets: "Grewal, Ravi (O/O)" = "Ravi Grewal (O/O)".
    Empty until both lists are loaded.                                                                                      */
AS
WITH L AS (
    SELECT RIGHT(REPLICATE('0', 16) + C.CardNumber, 16) AS Card, C.Status, C.StatusSince, C.HolderName, C.Notes,
           LTRIM(RTRIM(CASE WHEN CHARINDEX(N'(', C.HolderName) > 0 THEN LEFT(C.HolderName, CHARINDEX(N'(', C.HolderName) - 1) ELSE C.HolderName END)) AS Name
    FROM dbo.FuelCard C WHERE C.Supplier = 'Ultramar'
), R AS (
    SELECT RIGHT(REPLICATE('0', 16) + V.CardNumber, 16) AS Card, V.Status, V.HolderName, V.DriverName AS Name
    FROM dbo.vFuelCardRegister V WHERE V.Supplier = 'Ultramar'
), J AS (
    SELECT COALESCE(L.Card, R.Card) AS Card, L.Card AS LCard, R.Card AS RCard, L.Status AS ListStatus, R.Status AS RegisterStatus,
           L.StatusSince, L.HolderName AS ListHolder, R.HolderName AS RegisterHolder, L.Name AS LName, R.Name AS RName, L.Notes
    FROM L FULL OUTER JOIN R ON R.Card = L.Card
    WHERE EXISTS (SELECT 1 FROM L) AND EXISTS (SELECT 1 FROM R)
)
SELECT CAST('Ultramar' AS varchar(20)) AS Supplier, J.Card AS CardNumber, RIGHT(J.Card, 6) AS CardLast6, X.Issue,
       J.ListStatus, J.RegisterStatus, J.StatusSince AS ListStatusSince, J.ListHolder, J.RegisterHolder, J.Notes AS ListNotes
FROM J
CROSS APPLY (SELECT CAST(CASE
        WHEN J.ListStatus = 'Active' AND J.RCard IS NULL                              THEN 'Active at Ultramar, not in our register'
        WHEN J.RegisterStatus = 'Active' AND J.LCard IS NULL                          THEN 'Active in our register, not on Ultramar''s list'
        WHEN J.RegisterStatus = 'Active' AND J.ListStatus <> 'Active'                 THEN 'Active in our register, ' + J.ListStatus + ' at Ultramar'
        WHEN J.ListStatus = 'Active' AND ISNULL(J.RegisterStatus, '') <> 'Active'     THEN 'Active at Ultramar, not Active in our register'
        WHEN J.ListStatus = 'Active' AND ISNULL(J.LName, N'') <> ISNULL(J.RName, N'') THEN 'Driver differs'
        END AS varchar(60)) AS Issue) X
WHERE X.Issue IS NOT NULL;
GO
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc', N'fuel_editor');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.vFuelCardListCompare TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

/* ===== 5. Data Health ======================================================= */
IF OBJECT_ID('dbo.DataHealthCheck', 'U') IS NOT NULL
BEGIN
    DECLARE @sql nvarchar(max), @d nvarchar(400);
    SET @sql = N'SELECT ''Fuel card'', C.CardLast6, CAST(C.ListStatusSince AS date),
       CAST(C.Issue + '': Ultramar card '' + C.CardLast6
            + CASE WHEN C.ListHolder IS NULL THEN '''' ELSE '', Ultramar has '' + C.ListHolder END
            + CASE WHEN C.RegisterHolder IS NULL THEN '''' ELSE '', our register has '' + C.RegisterHolder END AS nvarchar(300))
FROM dbo.vFuelCardListCompare C';
    SET @d = N'Ultramar''s weekly card list against our own card register (the workbook''s PIPELINE tab), by full card number: a card active on one and not the other, or a different driver (dbo.vFuelCardListCompare).';
    IF EXISTS (SELECT 1 FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_CARD_COMPARE')
        UPDATE dbo.DataHealthCheck SET CheckSql = @sql, Description = @d, UpdatedAt = GETDATE() WHERE CheckID = 'FUEL_CARD_COMPARE';
    ELSE
        INSERT INTO dbo.DataHealthCheck (CheckID, Area, CheckName, CheckType, Severity, Owner, MaxItems, DetailTab, SortOrder, Description, CheckSql)
        VALUES ('FUEL_CARD_COMPARE', 'Agreement', N'Ultramar card list and our register differ', 'Agreement', 2, 'IT', 150, NULL, 61, @d, @sql);
END
GO

/* ===== 6. The schedule: every Monday by 17:00 =============================== */
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'ULTRAMAR_CARD_LIST')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('ULTRAMAR_CARD_LIST', N'Ultramar card list', 'Import', 31, 'File', N'ULTRAMAR_CARDS%', 'Weekly', 0, NULL, 0, '17:00', 1, 0, 1, '20261228',
            N'Every Monday (Rob 2026-12-23). The import renames the file Ultramar_Cards_<date>.');
GO

/* ===== A look =============================================================== */
SELECT ExpectID, FeedName, Frequency, WeekDay, DueTime, StartDate FROM dbo.FeedExpectation WHERE ExpectID = 'ULTRAMAR_CARD_LIST';
-- do the full numbers fit? Expect only NumberStart 000078170354 (what the import puts in front of the list's 4 digits)
SELECT 'Purchases' AS FoundIn, LEFT(RIGHT(REPLICATE('0', 16) + CardNumber, 16), 12) AS NumberStart, COUNT(DISTINCT CardNumber) AS Cards
FROM dbo.FuelTransaction WHERE Source = 'Ultramar' AND CardNumber IS NOT NULL GROUP BY LEFT(RIGHT(REPLICATE('0', 16) + CardNumber, 16), 12)
UNION ALL
SELECT 'Our register', LEFT(RIGHT(REPLICATE('0', 16) + CardNumber, 16), 12), COUNT(*)
FROM dbo.FuelCardRegister WHERE Supplier = 'Ultramar' GROUP BY LEFT(RIGHT(REPLICATE('0', 16) + CardNumber, 16), 12);
GO
