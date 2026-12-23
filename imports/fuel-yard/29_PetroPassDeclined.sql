/*
    29_PetroPassDeclined.sql   (2026-12-23)   Run on CnySQL1 / DBA, after 25 and before the new Import-FuelYard.ps1.  Safe to re-run.

    Petro-Canada's "Declined Transaction Report" (Excel): every PetroPass card swipe that was refused. The refusals go in dbo.FuelCardAuthorization
    with Ultramar's (Supplier 'PetroPass', Status 'Denied', TrxType 'Declined'), so the Declined Fuel Cards page, the red bar and Data Health show both.
      1. dbo.FuelCardAuthorization   new columns: what this report gives and Ultramar's doesn't (driver, address, city, province, amount asked for)
      2. dbo.vFuelCardAuthorization  uses them, and gives LastFillAt: the card's newest completed fill
      3. Data Health FUEL_CARD_DENIED: description only; it lists every supplier's refusals already

    The report never has a completed fill, so it adds nothing to dbo.FuelTransaction. It has the last 4 digits of the card,
    as PetroPass's purchase reports do; LastFillAt compares those.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Columns =========================================================== */
IF COL_LENGTH('dbo.FuelCardAuthorization', 'HolderName') IS NULL
    ALTER TABLE dbo.FuelCardAuthorization ADD HolderName nvarchar(100) NULL, Location varchar(100) NULL, City varchar(60) NULL, Province varchar(10) NULL,
                                              AmountAsked decimal(12, 2) NULL;      -- Amount $: 0 when the swipe never got to an amount
GO

/* ===== 2. View ============================================================== */
IF OBJECT_ID('dbo.vFuelCardAuthorization', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardAuthorization;
GO
CREATE VIEW dbo.vFuelCardAuthorization
AS
SELECT A.FuelCardAuthorizationID, A.Supplier, A.AuthDateTime, A.CardNumber, RIGHT(A.CardNumber, 4) AS CardLast4,
       COALESCE(A.HolderName, C.HolderName, R.HolderName) AS HolderName, C.Status AS CardStatus, A.Site,
       CASE WHEN A.Location IS NULL THEN L.Location ELSE A.Location + CASE WHEN A.City IS NULL THEN '' ELSE ', ' + A.City END
            + CASE WHEN A.Province IS NULL THEN '' ELSE ', ' + A.Province END END AS Location,       -- CASE, not NULL + text: the Intranet's connection reads NULL as ''
        A.Status, A.TrxType, A.ErrorCode,
       A.VehicleKeyed, A.ProductType, A.Litres, A.Odometer, A.ApprovalNo, A.FuelTransactionID, F.InvoiceNo, A.AmountAsked,
       CASE WHEN A.Supplier = 'Ultramar' THEN U.LastFillAt ELSE P.LastFillAt END AS LastFillAt, A.SourceFile, A.LoadedAt
FROM dbo.FuelCardAuthorization A
LEFT JOIN dbo.FuelCard C ON C.Supplier = A.Supplier AND C.CardNumber = A.CardNumber
LEFT JOIN dbo.FuelTransaction F ON F.FuelTransactionID = A.FuelTransactionID
OUTER APPLY (SELECT TOP (1) G.HolderName FROM dbo.FuelCardRegister G
             WHERE G.Supplier = A.Supplier AND RIGHT(REPLICATE('0', 16) + G.CardNumber, 16) = A.CardNumber ORDER BY CASE WHEN G.Status = 'Active' THEN 0 ELSE 1 END) R
OUTER APPLY (SELECT TOP (1) T.Location FROM dbo.FuelTransaction T
             WHERE T.Source = A.Supplier AND T.InvoiceNo IS NOT NULL AND T.DocumentNo LIKE A.Site + '%' AND LEN(T.DocumentNo) = LEN(A.Site) + 5
             ORDER BY T.TransDateTime DESC) L
OUTER APPLY (SELECT MAX(B.AuthDateTime) AS LastFillAt FROM dbo.FuelCardAuthorization B
             WHERE A.Supplier = 'Ultramar' AND B.Supplier = A.Supplier AND B.CardNumber = A.CardNumber AND B.Status = 'Accepted' AND B.TrxType = 'Completion') U
OUTER APPLY (SELECT MAX(ISNULL(T.TransDateTime, CAST(T.TransDate AS datetime))) AS LastFillAt FROM dbo.FuelTransaction T
             WHERE A.Supplier <> 'Ultramar' AND T.Source = A.Supplier AND RIGHT('0000' + LTRIM(RTRIM(T.CardNumber)), 4) = RIGHT(A.CardNumber, 4)) P;
GO

/* ===== Grants (dropping the view drops its grant) ============================ */
GRANT SELECT ON dbo.vFuelCardAuthorization TO report_ro;
GRANT SELECT, INSERT ON dbo.FuelCardAuthorization TO import_svc;
GO

/* ===== 3. Data Health ======================================================= */
UPDATE dbo.DataHealthCheck
SET Description = N'A fuel card was refused at the pump in the last 7 days (Ultramar''s authorization report, Petro-Canada''s declined transaction report): the reason, the truck number keyed when given, and the station. One line per card, day and reason; it clears itself after 7 days.',
    UpdatedAt = GETDATE()
WHERE CheckID = 'FUEL_CARD_DENIED';
GO

/* ===== A look: PetroPass appears once its first report is loaded. CardsWithAFill: the last 4 digits were found among the purchases ===== */
SELECT Supplier, COUNT(*) AS Refused, COUNT(DISTINCT CardNumber) AS Cards, COUNT(DISTINCT CASE WHEN LastFillAt IS NOT NULL THEN CardNumber END) AS CardsWithAFill, MAX(AuthDateTime) AS Newest
FROM dbo.vFuelCardAuthorization WHERE Status = 'Denied' GROUP BY Supplier
UNION ALL
SELECT 'PetroPass card numbers on our purchases: shortest ' + CAST(MIN(LEN(CardNumber)) AS varchar(5)) + ', longest ' + CAST(MAX(LEN(CardNumber)) AS varchar(5)) + ' digits',
       COUNT(*), COUNT(DISTINCT CardNumber), NULL, MAX(TransDateTime) FROM dbo.FuelTransaction WHERE Source = 'PetroPass' AND CardNumber IS NOT NULL;
GO
