/*
    40_PetroPassAlerts.sql   (2027-01-01)   Run on CnySQL1 / DBA, before the new Import-FuelYard.ps1 and the Intranet files.  Safe to re-run.

    Petro-Canada's "Exception Monitoring Report" (PDF, sent when a card's use looks odd, such as a card used again after 6 months).
    The alerts go in dbo.FuelCardAuthorization beside the refusals: Supplier 'PetroPass', Status 'Alert'. They are never purchases.
      1. dbo.vFuelCardAuthorization  (script 33's) with MerchantAmount (the alert's amount); an alert can be cleared like a refusal
      2. Data Health FUEL_CARD_ALERT: alerts of the last 7 days that nobody cleared
    The report only comes when there is something to report, so it has no schedule.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. View ============================================================== */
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
       A.Status, A.TrxType, A.ErrorCode, A.VehicleKeyed, A.ProductType, A.Litres, A.Odometer, A.ApprovalNo, A.FuelTransactionID, F.InvoiceNo, A.AmountAsked, A.MerchantAmount,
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
             WHERE A.Status IN ('Denied', 'Alert') AND X.Supplier = A.Supplier AND X.CardNumber = A.CardNumber AND X.Reason = ISNULL(A.ErrorCode, '') AND X.ClearedThru >= A.AuthDateTime
             ORDER BY X.ClearedThru DESC, X.FuelCardDeclinedClearID DESC) K;
GO

/* ===== Grants (dropping the view drops its grant) =========================== */
GRANT SELECT ON dbo.vFuelCardAuthorization TO report_ro;
GO

/* ===== 2. Data Health ======================================================= */
DECLARE @sql nvarchar(max), @d nvarchar(1000);
SET @d = N'Petro-Canada flagged a card in its Exception Monitoring Report in the last 7 days, for example a card used again after 6 months or more. The purchase went through. Check it with the driver; it clears itself after 7 days, or when cleared on Declined Fuel Cards.';
SET @sql = N'SELECT ''Fuel card'' AS ItemType, V.Supplier + '' '' + V.CardLast4 AS ItemID, CAST(V.AuthDateTime AS date) AS ItemDate,
       V.Supplier + '' card '' + V.CardLast4 + ISNULL('' ('' + V.HolderName + '')'', '''') + '', '' + CONVERT(varchar(16), V.AuthDateTime, 120) + '': '' + ISNULL(V.ErrorCode, ''alert'')
         + ISNULL('', '' + CAST(V.Litres AS varchar(20)) + '' L'', '''') + ISNULL('', $'' + CAST(V.MerchantAmount AS varchar(20)), '''') + ISNULL('', '' + V.Location, '''') AS Message
FROM dbo.vFuelCardAuthorization V
WHERE V.Status = ''Alert'' AND V.ClearedAt IS NULL AND V.AuthDateTime >= DATEADD(day, -7, CAST(GETDATE() AS date))';
IF EXISTS (SELECT 1 FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_CARD_ALERT')
    UPDATE dbo.DataHealthCheck SET CheckSql = @sql, Description = @d, UpdatedAt = GETDATE() WHERE CheckID = 'FUEL_CARD_ALERT';
ELSE
    INSERT INTO dbo.DataHealthCheck (CheckID, Area, CheckName, CheckType, Severity, Owner, MaxItems, DetailTab, SortOrder, Description, CheckSql)
    VALUES ('FUEL_CARD_ALERT', 'Agreement', N'Petro-Canada flagged a fuel card', 'Agreement', 2, 'IT', 100, NULL, 62, @d, @sql);
GO

/* ===== A look: 2 rows expected; Alerts is 0 until the first report is loaded = */
SELECT 'Data Health' AS Item, CheckID AS Name, CAST(CheckName AS varchar(100)) AS Detail FROM dbo.DataHealthCheck WHERE CheckID = 'FUEL_CARD_ALERT'
UNION ALL
SELECT 'Alerts', CAST(COUNT(*) AS varchar(10)), 'newest ' + ISNULL(CONVERT(varchar(16), MAX(AuthDateTime), 120), '-') FROM dbo.vFuelCardAuthorization WHERE Status = 'Alert';
GO
