/*
    14_FuelCard.sql   (2026-12-06)   Run on CnySQL1 in DBA as an admin, after 07. Safe to re-run. SQL Server 2008 / 2012.

    Fuel card lists (Esso first): the weekly "Active Cards" / "In-Active Cards" downloads (Number, Company, Driver_ID,
    Vehicle_Number, Card_Status), loaded by Import-FuelYard.ps1 (Task 31) from C:\Imports\FuelYard\Cards.

      dbo.FuelCard            one row per supplier + card: the truck it's assigned to, driver ID, Active / Inactive,
                              since when (StatusSince / VehicleSince = the list it first showed that way), first / last listed
      dbo.FuelCardHistory     every change: a new card, a truck change, a status change, a driver ID change
      dbo.usp_FuelCardUpsert  one card from a list (called per row by the import); a list older than what is already
                              loaded is ignored (dropped late)
      dbo.vFuelCard           the cards with their latest purchase (FuelTransaction)
      dbo.vFuelCardCheck      purchases on those cards worth a look:
                                Card not on the card list    the card isn't on any list loaded
                                Vehicle differs              the purchase's unit isn't the card's truck on the card list
                              (from the first list loaded on: earlier purchases aren't judged)
                              Inactive is NOT a problem (2026-12-06): Esso disables a card after 30 days unused and it is
                              reactivated with a phone call, so cards flip Active / Inactive between lists, and a purchase
                              that went through proves the card was active then. Status is kept for reference only.
    usp_FuelTransactionRefresh (07) also gives a purchase with no unit the card's truck from here.
    2026-12-23: HolderName and Notes (Ultramar's weekly list, status Active / Inactive / Canceled). Script 14b holds the same
    change plus the comparison with our register and the schedule.
*/
USE [DBA];
GO

IF OBJECT_ID('dbo.FuelCard', 'U') IS NULL
    CREATE TABLE dbo.FuelCard (
        Supplier        varchar(30)     NOT NULL,       -- Esso (from the card number's prefix, $CardListSupplierMap)
        CardNumber      varchar(30)     NOT NULL,
        VehicleNumber   varchar(20)     NULL,           -- Vehicle_Number
        DriverID        varchar(30)     NULL,           -- Driver_ID as listed (1, LOADER ...)
        Company         varchar(100)    NULL,
        Status          varchar(10)     NOT NULL,       -- Active / Inactive
        FirstListedAt   datetime        NOT NULL,       -- the list it first appeared on (the file's download time)
        LastListedAt    datetime        NOT NULL,
        StatusSince     datetime        NOT NULL,
        VehicleSince    datetime        NOT NULL,
        SourceFile      varchar(260)    NULL,
        UpdatedAt       datetime        NOT NULL CONSTRAINT DF_FuelCard_Upd DEFAULT GETDATE(),
        CONSTRAINT PK_FuelCard PRIMARY KEY (Supplier, CardNumber)
    );
GO
-- 2026-12-23: Ultramar's list says who has the card (its Note) and why a card was replaced or stopped
IF COL_LENGTH('dbo.FuelCard', 'HolderName') IS NULL ALTER TABLE dbo.FuelCard ADD HolderName nvarchar(100) NULL;
IF COL_LENGTH('dbo.FuelCard', 'Notes') IS NULL ALTER TABLE dbo.FuelCard ADD Notes nvarchar(1000) NULL;
GO
IF OBJECT_ID('dbo.FuelCardHistory', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.FuelCardHistory (
        FuelCardHistoryID int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_FuelCardHistory PRIMARY KEY,
        Supplier        varchar(30)     NOT NULL,
        CardNumber      varchar(30)     NOT NULL,
        ChangedAt       datetime        NOT NULL,       -- the list's download time
        Field           varchar(20)     NOT NULL,       -- New card / Vehicle / Status / Driver
        OldValue        varchar(100)    NULL,
        NewValue        varchar(100)    NULL,
        SourceFile      varchar(260)    NULL,
        LoggedAt        datetime        NOT NULL CONSTRAINT DF_FuelCardHistory_Logged DEFAULT GETDATE()
    );
    CREATE INDEX IX_FuelCardHistory_Card ON dbo.FuelCardHistory (Supplier, CardNumber, ChangedAt);
END
GO

IF OBJECT_ID('dbo.usp_FuelCardUpsert', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelCardUpsert;
GO
CREATE PROCEDURE dbo.usp_FuelCardUpsert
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

IF OBJECT_ID('dbo.vFuelCard', 'V') IS NOT NULL DROP VIEW dbo.vFuelCard;
GO
CREATE VIEW dbo.vFuelCard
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

IF OBJECT_ID('dbo.vFuelCardCheck', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardCheck;
GO
CREATE VIEW dbo.vFuelCardCheck
AS
WITH S AS (                 -- suppliers with a card list, from the first list loaded
    SELECT Supplier, MIN(FirstListedAt) AS ListsFrom FROM dbo.FuelCard GROUP BY Supplier
),
P AS (
    SELECT F.FuelTransactionID, F.Source, F.Supplier, F.CardNumber, F.TransDate, F.TransDateTime, F.VehicleNumber,
           F.ProductType, F.Litres, F.Amount, F.Location, S.ListsFrom
    FROM dbo.FuelTransaction AS F
    JOIN S ON S.Supplier = F.Supplier
    WHERE F.Direction = 'Truck' AND F.CardNumber IS NOT NULL AND F.TransDate >= CAST(S.ListsFrom AS date) AND F.IsFraud = 0
)
SELECT P.FuelTransactionID, P.Source, P.Supplier, P.CardNumber, P.TransDate, P.TransDateTime, P.VehicleNumber AS PurchaseUnit,
       C.VehicleNumber AS CardUnit, C.Status AS CardStatus, C.StatusSince, C.VehicleSince, P.ProductType, P.Litres, P.Amount, P.Location,
       CAST(CASE WHEN C.CardNumber IS NULL OR C.Status = 'Not listed' THEN 'Card not on the card list'
                 ELSE 'Vehicle differs' END AS varchar(30)) AS Issue
FROM P
LEFT JOIN dbo.FuelCard AS C ON C.Supplier = P.Supplier AND C.CardNumber = P.CardNumber
WHERE C.CardNumber IS NULL
   OR (C.Status = 'Not listed' AND P.TransDate > CAST(C.StatusSince AS date))      -- Petro-Canada took it off its list (2026-12-24)
   OR (C.VehicleNumber IS NOT NULL AND P.VehicleNumber IS NOT NULL
       AND UPPER(LTRIM(RTRIM(P.VehicleNumber))) <> UPPER(LTRIM(RTRIM(C.VehicleNumber)))
       AND P.TransDate >= CAST(C.VehicleSince AS date));
GO

GRANT EXECUTE ON dbo.usp_FuelCardUpsert TO [import_svc];
GRANT SELECT ON dbo.FuelCard TO [import_svc];
DECLARE @r sysname, @sql nvarchar(max);
DECLARE r CURSOR LOCAL FAST_FORWARD FOR SELECT name FROM sys.database_principals WHERE name IN (N'report_ro', N'reporting_svc', N'fuel_editor');
OPEN r; FETCH NEXT FROM r INTO @r;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'GRANT SELECT ON dbo.FuelCard TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.FuelCardHistory TO ' + QUOTENAME(@r) + N';
                 GRANT SELECT ON dbo.vFuelCard TO ' + QUOTENAME(@r) + N'; GRANT SELECT ON dbo.vFuelCardCheck TO ' + QUOTENAME(@r) + N';';
    EXEC (@sql);
    FETCH NEXT FROM r INTO @r;
END
CLOSE r; DEALLOCATE r;
GO

/* ===== Data Health: purchases on a card that doesn't fit the card list (last 30 days) ===================== */
IF OBJECT_ID('dbo.DataHealthCheck', 'U') IS NOT NULL
BEGIN
    DECLARE @sql nvarchar(max) = N'SELECT ''Fuel card'', C.CardNumber, MAX(C.TransDate),
       CAST(C.Issue + '': '' + C.Supplier + '' card '' + RIGHT(C.CardNumber, 6)
            + ISNULL('', unit '' + MAX(C.PurchaseUnit), '''') + ISNULL('' (card list: truck '' + MAX(C.CardUnit) + '')'', '''')
            + '', '' + CAST(COUNT(*) AS varchar(10)) + '' purchase(s)'' AS nvarchar(300))
FROM dbo.vFuelCardCheck C
WHERE C.TransDate >= DATEADD(day, -30, CAST(GETDATE() AS date))
GROUP BY C.CardNumber, C.Supplier, C.Issue';
    IF EXISTS (SELECT 1 FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_CARD')
        UPDATE dbo.DataHealthCheck SET CheckSql = @sql, Description = N'Fuel bought in the last 30 days on a card on no card list, or by a truck that isn''t the card''s truck on the list (dbo.vFuelCardCheck). Active / Inactive is not checked: Esso disables unused cards after 30 days and they are reactivated by phone.',
               UpdatedAt = GETDATE() WHERE CheckID = 'FUEL_CARD';
    ELSE
        INSERT INTO dbo.DataHealthCheck (CheckID, Area, CheckName, CheckType, Severity, Owner, MaxItems, DetailTab, SortOrder, Description, CheckSql)
        VALUES ('FUEL_CARD', 'Agreement', N'Fuel card doesn''t fit the card list', 'Agreement', 2, 'IT', 50, NULL, 60,
                N'Fuel bought in the last 30 days on a card on no card list, or by a truck that isn''t the card''s truck on the list (dbo.vFuelCardCheck). Active / Inactive is not checked: Esso disables unused cards after 30 days and they are reactivated by phone.',
                @sql);
END
GO
IF OBJECT_ID('dbo.usp_DataHealthRun', 'P') IS NOT NULL EXEC dbo.usp_DataHealthRun @CheckID = 'FUEL_CARD';   -- closes any old 'Card inactive' lines
GO

-- after the first card lists load:
-- SELECT * FROM dbo.vFuelCard ORDER BY Supplier, Status, VehicleNumber;
-- SELECT Issue, COUNT(*) FROM dbo.vFuelCardCheck GROUP BY Issue;
