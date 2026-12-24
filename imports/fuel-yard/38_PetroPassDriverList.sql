/*
    38_PetroPassDriverList.sql   (2026-12-24)   Run on CnySQL1 / DBA, before the new Import-FuelYard.ps1.  Safe to re-run.

    Petro-Canada's driver list (export.xlsx), pulled every Monday (Rob, 2026-12-24), loaded into dbo.FuelCard next to Esso's and Ultramar's.
      1. dbo.vFuelCardCheck     (script 14's) a purchase after a card was taken off Petro-Canada's list also counts as "Card not on the card list".
                                Data Health's FUEL_CARD reads it, so from the first list on it covers Petro-Canada purchases too.
      2. the schedule           expected every Monday by 17:00, from Mon, Dec 28, 2026.
    ALTER keeps the view's grants.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Purchases on a card that isn't on the list ======================== */
ALTER VIEW dbo.vFuelCardCheck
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

/* ===== 2. The schedule: every Monday by 17:00 =============================== */
IF NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'PETROPASS_DRIVERS')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays, DueDays, DueTime,
                                     MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('PETROPASS_DRIVERS', N'Petro-Canada driver list', 'Import', 31, 'File', N'PETROPASS_DRIVERS%', 'Weekly', 0, NULL, 0, '17:00', 1, 0, 1, '20261228',
            N'Every Monday, with Ultramar''s card list (Rob 2026-12-24). The import renames the file PetroPass_Drivers_<date>.');
GO

/* ===== A look: 2 rows expected ============================================== */
SELECT ExpectID, FeedName, Frequency, WeekDay, DueTime, StartDate FROM dbo.FeedExpectation WHERE ExpectID IN ('PETROPASS_DRIVERS', 'ULTRAMAR_CARD_LIST') ORDER BY ExpectID;
GO
