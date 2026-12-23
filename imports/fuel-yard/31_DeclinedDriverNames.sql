/*
    31_DeclinedDriverNames.sql   (2026-12-23)   Run on CnySQL1 / DBA, after 29.  Safe to re-run.

    Declined fuel cards: each driver's name is looked up in our driver list (dbo.DriverAssetInfo) and written one way, "First Last".
    Suppliers write them every way: "TIM LEWIS", "Rodney Dunkley", "SINGH, HARPREET (SINHA6)", "AMRIT SINGH #844", "MICHAEL MOORE (O/O)".
      1. dbo.fnDriverNameParts      a name as written -> "First Last", a key to compare by (letters only), and the unit number written with it
      2. dbo.fnDriverNameCase       "TIM LEWIS" -> "Tim Lewis"; a name that has small letters already is left as it is
      3. dbo.fnDriverListNames      our driver list by that key
      4. dbo.vFuelCardAuthorization HolderName is the matched name; ReportName is what the supplier wrote; NameFrom says where HolderName came from:
           Driver list     the supplier's name is on the list
           Card register   the supplier gave none, or misspelled it (same card, same last name, first name within a letter): our register's holder
           Supplier        not found: the supplier's own name, tidied
    A name written with a unit ("AMRIT SINGH #844") is only matched to a driver on that truck, because two drivers can share a name.
    Nothing stored is changed.
*/
USE [DBA];
GO
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

/* ===== 1. Name parts ======================================================== */
IF OBJECT_ID('dbo.fnDriverNameParts') IS NOT NULL DROP FUNCTION dbo.fnDriverNameParts;
GO
CREATE FUNCTION dbo.fnDriverNameParts (@Name nvarchar(100))        -- steps, not one formula: nested in one SELECT, SQL Server repeats each step inside the next and it takes seconds
RETURNS @T TABLE (Clean nvarchar(100) NULL, NameKey nvarchar(100) NULL, LastWord nvarchar(100) NULL, FirstWord nvarchar(100) NULL, Unit nvarchar(10) NULL)
AS
BEGIN
    DECLARE @n nvarchar(210), @u nvarchar(10), @p int, @q int;
    SET @p = PATINDEX('%[0-9][0-9][0-9]%', @Name);                              -- 3 digits or more: #844, (835)
    IF @p > 0 SET @u = SUBSTRING(@Name, @p, PATINDEX('%[^0-9]%', SUBSTRING(@Name, @p, 9) + 'x') - 1);
    SET @n = REPLACE(ISNULL(@Name, ''), 'O/O', '');
    SET @p = CHARINDEX('(', @n);
    IF @p > 0
    BEGIN
        SET @q = CHARINDEX(')', @n, @p);
        SET @n = CASE WHEN @q = 0 THEN LEFT(@n, @p - 1) ELSE STUFF(@n, @p, @q - @p + 1, ' ') END;
    END
    SET @n = LEFT(@n, CHARINDEX('#', @n + '#') - 1);
    SET @p = CHARINDEX(',', @n);
    IF @p > 0 SET @n = SUBSTRING(@n, @p + 1, 100) + ' ' + LEFT(@n, @p - 1);     -- "Lewis, Tim"
    WHILE CHARINDEX('  ', @n) > 0 SET @n = REPLACE(@n, '  ', ' ');
    SET @n = NULLIF(NULLIF(LTRIM(RTRIM(@n)), ''), 'UNKNOWN');
    INSERT INTO @T VALUES (LEFT(@n, 100), UPPER(REPLACE(REPLACE(REPLACE(REPLACE(LEFT(@n, 100), ' ', ''), '.', ''), '-', ''), '''', '')),
                           LTRIM(RIGHT(@n, CHARINDEX(' ', REVERSE(@n) + ' '))), LEFT(@n, CHARINDEX(' ', @n + ' ') - 1), @u);
    RETURN;
END
GO

/* ===== 2. Capitals ========================================================== */
IF OBJECT_ID('dbo.fnDriverNameCase', 'FN') IS NOT NULL DROP FUNCTION dbo.fnDriverNameCase;
GO
CREATE FUNCTION dbo.fnDriverNameCase (@Name nvarchar(100))
RETURNS nvarchar(100)
AS
BEGIN
    IF @Name IS NULL RETURN NULL;
    IF @Name COLLATE Latin1_General_BIN <> UPPER(@Name) COLLATE Latin1_General_BIN AND @Name COLLATE Latin1_General_BIN <> LOWER(@Name) COLLATE Latin1_General_BIN RETURN @Name;
    DECLARE @o nvarchar(100), @i int, @prev nchar(1);
    SELECT @o = LOWER(@Name), @i = 1, @prev = N' ';
    WHILE @i <= LEN(@o)
    BEGIN
        IF @prev IN (N' ', N'-', N'''', N'.') SET @o = STUFF(@o, @i, 1, UPPER(SUBSTRING(@o, @i, 1)));
        SET @prev = SUBSTRING(@o, @i, 1);
        SET @i = @i + 1;
    END
    RETURN @o;
END
GO

/* ===== 3. The driver list by name =========================================== */
IF OBJECT_ID('dbo.fnDriverListNames', 'TF') IS NOT NULL DROP FUNCTION dbo.fnDriverListNames;
GO
CREATE FUNCTION dbo.fnDriverListNames ()        -- a table with a key, so the list is read once
RETURNS @T TABLE (NameKey nvarchar(100) NOT NULL, Unit nvarchar(10) NOT NULL, Clean nvarchar(100) NOT NULL, PRIMARY KEY (NameKey, Unit))
AS
BEGIN
    DECLARE @D TABLE (NameKey nvarchar(100), Unit nvarchar(10), Clean nvarchar(100), Gone int, Emp varchar(10));
    INSERT INTO @D
    SELECT N.NameKey, LTRIM(RTRIM(ISNULL(I.[Truck], ''))), dbo.fnDriverNameCase(N.Clean), CASE WHEN I.[Last Day] IS NULL THEN 0 ELSE 1 END, I.[Emp #]
    FROM dbo.DriverAssetInfo I CROSS APPLY dbo.fnDriverNameParts(I.[Driver]) N
    WHERE N.NameKey IS NOT NULL;
    -- Unit '': whoever has the name, someone still here first. Then one row per truck they are on
    INSERT INTO @T SELECT NameKey, '', Clean FROM (SELECT NameKey, Clean, ROW_NUMBER() OVER (PARTITION BY NameKey ORDER BY Gone, Emp) AS rn FROM @D) X WHERE rn = 1;
    INSERT INTO @T SELECT NameKey, Unit, Clean FROM (SELECT NameKey, Unit, Clean, ROW_NUMBER() OVER (PARTITION BY NameKey, Unit ORDER BY Gone, Emp) AS rn FROM @D WHERE Unit <> '') X WHERE rn = 1;
    RETURN;
END
GO

/* ===== 4. View (script 29's, with the names looked up) ======================= */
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
       CASE WHEN A.Supplier = 'Ultramar' THEN U.LastFillAt ELSE P.LastFillAt END AS LastFillAt, A.SourceFile, A.LoadedAt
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
             WHERE A.Supplier <> 'Ultramar' AND T.Source = A.Supplier AND RIGHT('0000' + LTRIM(RTRIM(T.CardNumber)), 4) = RIGHT(A.CardNumber, 4)) P;
GO

/* ===== Grant (dropping the view drops its grant) ============================= */
GRANT SELECT ON dbo.vFuelCardAuthorization TO report_ro;
GO

/* ===== A look: each refused card's name, those not on the driver list first == */
SELECT Supplier, CardLast4, ReportName, HolderName AS ShownAs, NameFrom, COUNT(*) AS Refused
FROM dbo.vFuelCardAuthorization WHERE Status = 'Denied'
GROUP BY Supplier, CardLast4, ReportName, HolderName, NameFrom
ORDER BY CASE NameFrom WHEN 'Driver list' THEN 2 WHEN 'Card register' THEN 1 ELSE 0 END, Supplier, CardLast4;
GO
