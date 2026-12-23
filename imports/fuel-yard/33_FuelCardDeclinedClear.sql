/*
    33_FuelCardDeclinedClear.sql   (2026-12-23)   Run on CnySQL1 / DBA, after 32 and before the Intranet files.  Safe to re-run.

    Declined fuel cards: clear a refusal that was looked into and isn't fraud (Rob, 2026-12-23), from the Declined Fuel Cards page.
      1. dbo.FuelCardDeclinedClear   one row per clearing: card and reason, up to the newest swipe at that moment. A refusal after it shows again.
      2. dbo.vFuelCardAuthorization  (script 31's) with ClearID, ClearedAt, ClearedBy, ClearedNote
      3. Data Health FUEL_CARD_DENIED leaves cleared refusals out
    The swipes themselves are never changed or deleted.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Table ============================================================= */
IF OBJECT_ID('dbo.FuelCardDeclinedClear', 'U') IS NULL
    CREATE TABLE dbo.FuelCardDeclinedClear (
        FuelCardDeclinedClearID int IDENTITY(1,1) NOT NULL CONSTRAINT PK_FuelCardDeclinedClear PRIMARY KEY,
        Supplier        varchar(20)    NOT NULL,
        CardNumber      varchar(30)    NOT NULL,
        Reason          varchar(100)   NOT NULL,        -- FuelCardAuthorization.ErrorCode ('' = none given)
        ClearedThru     datetime       NOT NULL,        -- the newest swipe cleared
        Note            nvarchar(300)  NULL,
        ClearedBy       nvarchar(100)  NOT NULL,
        ClearedAt       datetime       NOT NULL CONSTRAINT DF_FuelCardDeclinedClear_At DEFAULT (GETDATE())
    );
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.FuelCardDeclinedClear') AND name = 'IX_FuelCardDeclinedClear_Card')
    CREATE INDEX IX_FuelCardDeclinedClear_Card ON dbo.FuelCardDeclinedClear (Supplier, CardNumber, ClearedThru);
GO

/* ===== 2. View ============================================================== */
IF OBJECT_ID('dbo.vFuelCardAuthorization', 'V') IS NOT NULL DROP VIEW dbo.vFuelCardAuthorization;
GO
CREATE VIEW dbo.vFuelCardAuthorization
AS
SELECT A.FuelCardAuthorizationID, A.Supplier, A.AuthDateTime, A.CardNumber, RIGHT(A.CardNumber, 4) AS CardLast4,
       CAST(CASE WHEN D1.Clean IS NOT NULL THEN D1.Clean
                 WHEN G.UseIt = 1 THEN COALESCE(D2.Clean, dbo.fnDriverNameCase(RN.Clean))
                 WHEN SN.Unit IS NOT NULL THEN dbo.fnDriverNameCase(SN.Clean) + ' #' + SN.Unit
                 ELSE dbo.fnDriverNameCase(SN.Clean) END AS nvarchar(100)) AS HolderName,
       CAST(CASE WHEN D1.Clean IS NOT NULL THEN 'Driver list' WHEN G.UseIt = 1 THEN 'Card register' WHEN SN.Clean IS NOT NULL THEN 'Supplier' END AS varchar(15)) AS NameFrom,
       COALESCE(A.HolderName, C.HolderName) AS ReportName, C.Status AS CardStatus, A.Site,
       CASE WHEN A.Location IS NULL THEN L.Location ELSE A.Location + CASE WHEN A.City IS NULL THEN '' ELSE ', ' + A.City END
            + CASE WHEN A.Province IS NULL THEN '' ELSE ', ' + A.Province END END AS Location,       -- CASE, not NULL + text: the Intranet's connection reads NULL as ''
       A.Status, A.TrxType, A.ErrorCode, A.VehicleKeyed, A.ProductType, A.Litres, A.Odometer, A.ApprovalNo, A.FuelTransactionID, F.InvoiceNo, A.AmountAsked,
       CASE WHEN A.Supplier = 'Ultramar' THEN U.LastFillAt ELSE P.LastFillAt END AS LastFillAt,
       K.FuelCardDeclinedClearID AS ClearID, K.ClearedAt, K.ClearedBy, K.Note AS ClearedNote, A.SourceFile, A.LoadedAt
FROM dbo.FuelCardAuthorization A
LEFT JOIN dbo.FuelCard C ON C.Supplier = A.Supplier AND C.CardNumber = A.CardNumber
LEFT JOIN dbo.FuelTransaction F ON F.FuelTransactionID = A.FuelTransactionID
OUTER APPLY (SELECT TOP (1) G.HolderName FROM dbo.FuelCardRegister G      -- PetroPass: the report has the last 4 digits only
             WHERE G.Supplier = A.Supplier AND (RIGHT(REPLICATE('0', 16) + G.CardNumber, 16) = A.CardNumber OR (LEN(A.CardNumber) = 4 AND RIGHT('0000' + G.CardNumber, 4) = A.CardNumber))
             ORDER BY CASE WHEN G.Status = 'Active' THEN 0 ELSE 1 END, G.FuelCardRegisterID DESC) R
OUTER APPLY dbo.fnDriverNameParts(COALESCE(A.HolderName, C.HolderName)) SN
OUTER APPLY dbo.fnDriverNameParts(R.HolderName) RN
LEFT JOIN dbo.fnDriverListNames() D1 ON D1.NameKey = SN.NameKey AND D1.Unit = ISNULL(SN.Unit, '')
OUTER APPLY (SELECT CASE WHEN RN.Clean IS NOT NULL AND (SN.Clean IS NULL OR (RN.LastWord = SN.LastWord AND LEFT(RN.FirstWord, 3) = LEFT(SN.FirstWord, 3)
                                                                             AND ABS(LEN(RN.FirstWord) - LEN(SN.FirstWord)) <= 1 AND SN.Unit IS NULL)) THEN 1 ELSE 0 END AS UseIt) G
LEFT JOIN dbo.fnDriverListNames() D2 ON D2.NameKey = RN.NameKey AND D2.Unit = ''
OUTER APPLY (SELECT TOP (1) T.Location FROM dbo.FuelTransaction T
             WHERE T.Source = A.Supplier AND T.InvoiceNo IS NOT NULL AND T.DocumentNo LIKE A.Site + '%' AND LEN(T.DocumentNo) = LEN(A.Site) + 5
             ORDER BY T.TransDateTime DESC) L
OUTER APPLY (SELECT MAX(B.AuthDateTime) AS LastFillAt FROM dbo.FuelCardAuthorization B
             WHERE A.Supplier = 'Ultramar' AND B.Supplier = A.Supplier AND B.CardNumber = A.CardNumber AND B.Status = 'Accepted' AND B.TrxType = 'Completion') U
OUTER APPLY (SELECT MAX(ISNULL(T.TransDateTime, CAST(T.TransDate AS datetime))) AS LastFillAt FROM dbo.FuelTransaction T
             WHERE A.Supplier <> 'Ultramar' AND T.Source = A.Supplier AND RIGHT('0000' + LTRIM(RTRIM(T.CardNumber)), 4) = RIGHT(A.CardNumber, 4)) P
OUTER APPLY (SELECT TOP (1) X.FuelCardDeclinedClearID, X.ClearedAt, X.ClearedBy, X.Note FROM dbo.FuelCardDeclinedClear X
             WHERE A.Status = 'Denied' AND X.Supplier = A.Supplier AND X.CardNumber = A.CardNumber AND X.Reason = ISNULL(A.ErrorCode, '') AND X.ClearedThru >= A.AuthDateTime
             ORDER BY X.ClearedThru DESC, X.FuelCardDeclinedClearID DESC) K;
GO

/* ===== Grants =============================================================== */
GRANT SELECT ON dbo.vFuelCardAuthorization TO report_ro;
GRANT SELECT ON dbo.FuelCardDeclinedClear TO report_ro;
GRANT SELECT ON dbo.FuelCardAuthorization TO fuel_editor;
GRANT SELECT, INSERT, DELETE ON dbo.FuelCardDeclinedClear TO fuel_editor;
GO

/* ===== 3. Data Health ======================================================= */
UPDATE dbo.DataHealthCheck
SET CheckSql = REPLACE(CheckSql, 'WHERE V.Status = ''Denied'' AND V.AuthDateTime', 'WHERE V.Status = ''Denied'' AND V.ClearedAt IS NULL AND V.AuthDateTime'),
    Description = N'A fuel card was refused at the pump in the last 7 days (Ultramar''s authorization report, Petro-Canada''s declined transaction report): the reason, the truck number keyed when given, and the station. One line per card, day and reason; it clears itself after 7 days, or when cleared on Declined Fuel Cards.',
    UpdatedAt = GETDATE()
WHERE CheckID = 'FUEL_CARD_DENIED';
GO

/* ===== A look: Uses the clearing = Yes ====================================== */
SELECT 'Data Health' AS Item, CheckID AS Name, CASE WHEN CheckSql LIKE '%V.ClearedAt IS NULL%' THEN 'Yes' ELSE 'NO' END AS UsesClearing FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_CARD_DENIED'
UNION ALL
SELECT 'Declined swipes', CAST(COUNT(*) AS varchar(10)), CAST(SUM(CASE WHEN ClearedAt IS NULL THEN 0 ELSE 1 END) AS varchar(10)) + ' cleared' FROM dbo.vFuelCardAuthorization WHERE Status = 'Denied';
GO
