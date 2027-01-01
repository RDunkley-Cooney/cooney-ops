/*
    40_PetroPassAlerts.sql   (2027-01-01)   Run on CnySQL1 / DBA, before the new Import-FuelYard.ps1 and the Intranet files.  Safe to re-run.

    Petro-Canada's "Exception Monitoring Report" (PDF, sent when a card's use looks odd, such as a card used again after 6 months).
    The alerts go in dbo.FuelCardAuthorization beside the refusals: Supplier 'PetroPass', Status 'Alert'. They are never purchases.
      1. dbo.FuelCardAlertGps           was our truck at the pump? One row per alert (Rob, 2027-01-01)
      2. dbo.usp_FuelCardAlertGpsCheck  works that out from dbo.vGPSPosition; the import runs it
      3. dbo.vFuelCardAuthorization     (script 33's) with MerchantAmount (the alert's amount) and the GPS result; an alert can be cleared like a refusal
      4. Data Health FUEL_CARD_ALERT    alerts of the last 7 days that nobody cleared and where the truck wasn't seen at the pump
    The report only comes when there is something to report, so it has no schedule.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Table: one row per alert, written by the procedure ================ */
IF OBJECT_ID('dbo.FuelCardAlertGps', 'U') IS NULL
    CREATE TABLE dbo.FuelCardAlertGps (
        FuelCardAuthorizationID int           NOT NULL CONSTRAINT PK_FuelCardAlertGps PRIMARY KEY,
        Result                  varchar(20)   NOT NULL,      -- At pump / Other truck / Not there / Unsure / No GPS / No station
        Truck                   varchar(20)   NULL,          -- the card's truck: on the purchase itself, else on the card's purchase before it
        OtherTruck              varchar(20)   NULL,          -- another truck of ours at the pump
        PointAt                 datetime      NULL,          -- the truck's GPS point that was used
        Km                      decimal(9, 2) NULL,          -- from the station
        StationLatitude         decimal(10, 7) NULL,
        StationLongitude        decimal(10, 7) NULL,
        StationFills            int           NULL,          -- earlier purchases that agree on that spot
        LastUsedAt              datetime      NULL,          -- the card's purchase before the alert
        GpsText                 varchar(300)  NOT NULL,      -- the result in words
        CheckedAt               datetime      NOT NULL CONSTRAINT DF_FuelCardAlertGps_CheckedAt DEFAULT (GETDATE())
    );
GO

/* ===== 2. Was our truck at the pump? ======================================== */
IF OBJECT_ID('dbo.usp_FuelCardAlertGpsCheck', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelCardAlertGpsCheck;
GO
CREATE PROCEDURE dbo.usp_FuelCardAlertGpsCheck
AS
BEGIN
    /*  The station's position: where our trucks stood at their earlier purchases at that address (the spot most of them agree on, 2 or more).
        At the pump = a GPS point within 1 km of it, 20 minutes either side. Anything but 'At pump' is looked at again for 14 days: the GPS or the purchase may still come.
        Returns the alerts whose result is new or changed. */
    SET NOCOUNT ON;
    DECLARE @id int, @at datetime, @card varchar(4), @loc varchar(100), @truck varchar(20), @last datetime, @lastTruck varchar(20), @la float, @lo float, @n int,
            @res varchar(20), @km decimal(9, 2), @pt datetime, @place varchar(200), @other varchar(20), @txt varchar(300), @old varchar(300);
    DECLARE @Out TABLE (CardLast4 varchar(4), AlertAt datetime, Result varchar(20), GpsText varchar(300));
    DECLARE @F TABLE (At datetime, Truck varchar(20));
    DECLARE @P TABLE (PID int IDENTITY(1, 1) PRIMARY KEY, At datetime, La float, Lo float);
    DECLARE @T TABLE (Truck varchar(20) PRIMARY KEY);
    DECLARE @Todo TABLE (ID int PRIMARY KEY);
    INSERT INTO @Todo
    SELECT A.FuelCardAuthorizationID FROM dbo.FuelCardAuthorization A LEFT JOIN dbo.FuelCardAlertGps G ON G.FuelCardAuthorizationID = A.FuelCardAuthorizationID
    WHERE A.Status = 'Alert' AND (G.FuelCardAuthorizationID IS NULL OR (G.Result <> 'At pump' AND A.AuthDateTime >= DATEADD(day, -14, GETDATE())));

    WHILE EXISTS (SELECT 1 FROM @Todo)
    BEGIN
        SELECT TOP (1) @id = ID FROM @Todo ORDER BY ID; DELETE FROM @Todo WHERE ID = @id;
        SELECT @at = AuthDateTime, @card = RIGHT(CardNumber, 4), @loc = Location FROM dbo.FuelCardAuthorization WHERE FuelCardAuthorizationID = @id;
        SELECT @truck = NULL, @last = NULL, @lastTruck = NULL, @la = NULL, @lo = NULL, @n = NULL, @res = NULL, @km = NULL, @pt = NULL, @place = NULL, @other = NULL, @old = NULL;
        DELETE FROM @F; DELETE FROM @P; DELETE FROM @T;

        -- the card's truck
        SELECT TOP (1) @truck = NULLIF(LTRIM(RTRIM(F.VehicleNumber)), '') FROM dbo.FuelTransaction F
        WHERE F.Source = 'PetroPass' AND RIGHT('0000' + LTRIM(RTRIM(F.CardNumber)), 4) = @card AND F.TransDateTime BETWEEN DATEADD(minute, -15, @at) AND DATEADD(minute, 15, @at) AND ISNULL(F.VehicleNumber, '') <> ''
        ORDER BY ABS(DATEDIFF(minute, F.TransDateTime, @at));
        SELECT TOP (1) @last = ISNULL(F.TransDateTime, CAST(F.TransDate AS datetime)) FROM dbo.FuelTransaction F
        WHERE F.Source = 'PetroPass' AND RIGHT('0000' + LTRIM(RTRIM(F.CardNumber)), 4) = @card AND ISNULL(F.TransDateTime, CAST(F.TransDate AS datetime)) < DATEADD(minute, -15, @at)
          AND (F.TransDateTime IS NOT NULL OR F.TransDate < CAST(@at AS date))
        ORDER BY ISNULL(F.TransDateTime, CAST(F.TransDate AS datetime)) DESC;
        IF @truck IS NULL
            SELECT TOP (1) @truck = LTRIM(RTRIM(F.VehicleNumber)) FROM dbo.FuelTransaction F
            WHERE F.Source = 'PetroPass' AND RIGHT('0000' + LTRIM(RTRIM(F.CardNumber)), 4) = @card AND F.TransDateTime < @at AND F.TransDateTime >= DATEADD(year, -1, @at) AND ISNULL(F.VehicleNumber, '') <> ''
            ORDER BY F.TransDateTime DESC;

        -- the station. The alert has "5715 STE CATHERINE STREET St Isidore", our purchases "5715 STE CATHERINE STREET"
        INSERT INTO @F SELECT TOP (40) X.TransDateTime, X.Truck
        FROM (SELECT DISTINCT F.TransDateTime, CAST(LTRIM(RTRIM(F.VehicleNumber)) AS varchar(20)) AS Truck FROM dbo.FuelTransaction F
              WHERE F.Source = 'PetroPass' AND F.IsFraud = 0 AND LEN(F.Location) >= 6 AND LEFT(@loc, LEN(F.Location)) = F.Location
                AND F.TransDateTime < DATEADD(hour, -12, @at) AND ISNULL(F.VehicleNumber, '') <> '') X
        ORDER BY X.TransDateTime DESC;
        INSERT INTO @P (At, La, Lo)
        SELECT F.At, G.Latitude, G.Longitude FROM @F F
        CROSS APPLY (SELECT TOP (1) V.Latitude, V.Longitude FROM dbo.vGPSPosition V
                     WHERE V.VehicleNumber = F.Truck AND V.GPSDateTime >= DATEADD(minute, -15, F.At) AND V.GPSDateTime <= DATEADD(minute, 15, F.At) AND V.Latitude IS NOT NULL AND V.Longitude IS NOT NULL
                     ORDER BY ABS(DATEDIFF(second, V.GPSDateTime, F.At))) G;
        SELECT TOP (1) @la = A.La, @lo = A.Lo, @n = N.N
        FROM @P A CROSS APPLY (SELECT COUNT(*) AS N FROM @P B WHERE SQRT(SQUARE((B.La - A.La) * 111.2) + SQUARE((B.Lo - A.Lo) * 111.2 * COS(RADIANS(A.La)))) <= 1) N
        WHERE N.N >= 2 ORDER BY N.N DESC, A.At DESC;

        -- the card's truck: its closest point to the pump within 20 minutes, else its nearest point in time within an hour
        IF @truck IS NOT NULL
        BEGIN
            IF @la IS NOT NULL
                SELECT TOP (1) @pt = V.GPSDateTime, @place = V.Location, @km = X.Km
                FROM dbo.vGPSPosition V CROSS APPLY (SELECT SQRT(SQUARE((V.Latitude - @la) * 111.2) + SQUARE((V.Longitude - @lo) * 111.2 * COS(RADIANS(@la)))) AS Km) X
                WHERE V.VehicleNumber = @truck AND V.GPSDateTime >= DATEADD(minute, -20, @at) AND V.GPSDateTime <= DATEADD(minute, 20, @at) AND V.Latitude IS NOT NULL AND V.Longitude IS NOT NULL AND X.Km <= 1
                ORDER BY ABS(DATEDIFF(second, V.GPSDateTime, @at));
            IF @pt IS NOT NULL SET @res = 'At pump';
            ELSE
                SELECT TOP (1) @pt = V.GPSDateTime, @place = V.Location, @km = SQRT(SQUARE((V.Latitude - @la) * 111.2) + SQUARE((V.Longitude - @lo) * 111.2 * COS(RADIANS(@la))))
                FROM dbo.vGPSPosition V
                WHERE V.VehicleNumber = @truck AND V.GPSDateTime >= DATEADD(minute, -60, @at) AND V.GPSDateTime <= DATEADD(minute, 60, @at) AND V.Latitude IS NOT NULL AND V.Longitude IS NOT NULL
                ORDER BY ABS(DATEDIFF(second, V.GPSDateTime, @at));
        END

        -- another truck of ours at the pump
        IF @res IS NULL AND @la IS NOT NULL
        BEGIN
            INSERT INTO @T SELECT DISTINCT X.VehicleNumber
            FROM (SELECT D.VehicleNumber FROM dbo.PSVehiclePositionDay D WHERE D.PositionDate = CAST(@at AS date)
                  UNION ALL SELECT G.VehicleNumber FROM dbo.PNetGPSData G WHERE G.GPSDateTime >= DATEADD(minute, -20, @at) AND G.GPSDateTime <= DATEADD(minute, 20, @at)) X
            WHERE X.VehicleNumber IS NOT NULL AND X.VehicleNumber <> ISNULL(@truck, '');
            SELECT TOP (1) @other = T.Truck
            FROM @T T CROSS APPLY (SELECT TOP (1) SQRT(SQUARE((V.Latitude - @la) * 111.2) + SQUARE((V.Longitude - @lo) * 111.2 * COS(RADIANS(@la)))) AS Km, ISNULL(V.GPSSpeed, 0) AS Speed
                                   FROM dbo.vGPSPosition V
                                   WHERE V.VehicleNumber = T.Truck AND V.GPSDateTime >= DATEADD(minute, -20, @at) AND V.GPSDateTime <= DATEADD(minute, 20, @at) AND V.Latitude IS NOT NULL AND V.Longitude IS NOT NULL
                                     AND ISNULL(V.GPSSpeed, 0) < 3
                                   ORDER BY SQUARE(V.Latitude - @la) + SQUARE(V.Longitude - @lo)) V
            WHERE V.Km <= 1 ORDER BY V.Km;
        END

        -- Not there only when the truck couldn't have driven from its GPS point to the pump in that time (100 km/h); otherwise Unsure
        IF @res IS NULL
            SET @res = CASE WHEN @la IS NULL THEN 'No station' WHEN @other IS NOT NULL THEN 'Other truck' WHEN @pt IS NULL THEN 'No GPS'
                            WHEN @km > 2 + 1.7 * ABS(DATEDIFF(second, @pt, @at)) / 60.0 THEN 'Not there' ELSE 'Unsure' END;
        SET @txt = CASE @res
            WHEN 'At pump' THEN 'Truck ' + @truck + ' was at the pump'
            WHEN 'Other truck' THEN 'Truck ' + @other + ' was at the pump' + CASE WHEN @truck IS NULL THEN '; we don''t know which truck has this card' WHEN @pt IS NULL THEN '; no GPS for the card''s truck ' + @truck
                                    ELSE ', not the card''s truck ' + @truck END
            WHEN 'Not there' THEN 'Truck ' + @truck + ' was ' + CAST(CAST(ROUND(@km, 0) AS int) AS varchar(10)) + ' km away' + ISNULL(' (' + NULLIF(LEFT(@place, 80), '') + ')', '')
            WHEN 'Unsure' THEN 'Truck ' + @truck + ' was ' + CAST(CAST(ROUND(@km, 0) AS int) AS varchar(10)) + ' km away ' + CAST(ABS(DATEDIFF(minute, @pt, @at)) AS varchar(5)) + ' min '
                               + CASE WHEN @pt < @at THEN 'before' ELSE 'after' END + ', so it may have been there'
            WHEN 'No GPS' THEN CASE WHEN @truck IS NULL THEN 'We don''t know which truck has this card, and none of ours was at the pump' ELSE 'No GPS for truck ' + @truck + ' at that time' END
            ELSE 'We have no GPS position for this station yet' + CASE WHEN @pt IS NULL THEN '' ELSE ISNULL('; truck ' + @truck + ' was at ' + NULLIF(LEFT(@place, 80), ''), '') END END;

        SELECT @old = GpsText FROM dbo.FuelCardAlertGps WHERE FuelCardAuthorizationID = @id;
        BEGIN TRAN;
        DELETE FROM dbo.FuelCardAlertGps WHERE FuelCardAuthorizationID = @id;
        INSERT INTO dbo.FuelCardAlertGps (FuelCardAuthorizationID, Result, Truck, OtherTruck, PointAt, Km, StationLatitude, StationLongitude, StationFills, LastUsedAt, GpsText)
        VALUES (@id, @res, @truck, @other, @pt, @km, @la, @lo, @n, @last, @txt);
        COMMIT;
        IF ISNULL(@old, '') <> @txt INSERT INTO @Out VALUES (@card, @at, @res, @txt);
    END
    SELECT CardLast4, AlertAt, Result, GpsText FROM @Out ORDER BY AlertAt;
END
GO

/* ===== 3. View ============================================================== */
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
       W.Result AS GpsResult, W.GpsText, W.LastUsedAt,
       CASE WHEN A.Supplier = 'Ultramar' THEN U.LastFillAt ELSE P.LastFillAt END AS LastFillAt,
       K.FuelCardDeclinedClearID AS ClearID, K.ClearedAt, K.ClearedBy, K.Note AS ClearedNote, A.SourceFile, A.LoadedAt
FROM dbo.FuelCardAuthorization A
LEFT JOIN dbo.FuelCard C ON C.Supplier = A.Supplier AND C.CardNumber = A.CardNumber
LEFT JOIN dbo.FuelTransaction F ON F.FuelTransactionID = A.FuelTransactionID
LEFT JOIN dbo.FuelCardAlertGps W ON W.FuelCardAuthorizationID = A.FuelCardAuthorizationID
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
GRANT SELECT ON dbo.FuelCardAlertGps TO report_ro;
GRANT EXECUTE ON dbo.usp_FuelCardAlertGpsCheck TO import_svc;
GO

/* ===== 4. Data Health ======================================================= */
DECLARE @sql nvarchar(max), @d nvarchar(1000);
SET @d = N'Petro-Canada flagged a card in its Exception Monitoring Report in the last 7 days, for example a card used again after 6 months or more. The purchase went through, and GPS doesn''t show our truck at the pump. Check it with the driver; it clears itself after 7 days, or when cleared on Declined Fuel Cards. An alert where the truck was at the pump isn''t listed.';
SET @sql = N'SELECT ''Fuel card'' AS ItemType, V.Supplier + '' '' + V.CardLast4 AS ItemID, CAST(V.AuthDateTime AS date) AS ItemDate,
       V.Supplier + '' card '' + V.CardLast4 + ISNULL('' ('' + V.HolderName + '')'', '''') + '', '' + CONVERT(varchar(16), V.AuthDateTime, 120) + '': '' + ISNULL(V.ErrorCode, ''alert'')
         + ISNULL('', '' + CAST(V.Litres AS varchar(20)) + '' L'', '''') + ISNULL('', $'' + CAST(V.MerchantAmount AS varchar(20)), '''') + ISNULL('', '' + V.Location, '''') + ISNULL(''. '' + V.GpsText, '''') AS Message
FROM dbo.vFuelCardAuthorization V
WHERE V.Status = ''Alert'' AND V.ClearedAt IS NULL AND ISNULL(V.GpsResult, '''') <> ''At pump'' AND V.AuthDateTime >= DATEADD(day, -7, CAST(GETDATE() AS date))';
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
