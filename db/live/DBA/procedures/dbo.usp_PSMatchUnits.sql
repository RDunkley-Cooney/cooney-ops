CREATE PROCEDURE dbo.usp_PSMatchUnits
AS
BEGIN
    SET NOCOUNT ON;
    /* 2026-10-29 v3: matches each distinct unit once (not every row) against the
       DBA asset tables (VehicleAssetInfo, TrailerAssetInfo), using temp tables
       so SQL has row counts. */

    -- Our units: VehicleAssetInfo = tractors / trucks, TrailerAssetInfo = trailers
    CREATE TABLE #Asset (UnitNumber varchar(20) COLLATE DATABASE_DEFAULT NOT NULL, IsTrailer tinyint NOT NULL,
                         IsActive tinyint NOT NULL, Src varchar(10) COLLATE DATABASE_DEFAULT NOT NULL);
    INSERT INTO #Asset (UnitNumber, IsTrailer, IsActive, Src)
    SELECT DISTINCT CAST(RTRIM(LTRIM(V.[Number])) AS varchar(20)), 0, CASE WHEN V.[Active] = 1 THEN 1 ELSE 0 END, 'Vehicle'
    FROM dbo.VehicleAssetInfo V WHERE V.[Number] IS NOT NULL AND RTRIM(V.[Number]) <> '';
    INSERT INTO #Asset (UnitNumber, IsTrailer, IsActive, Src)
    SELECT DISTINCT CAST(RTRIM(LTRIM(T.[Number])) AS varchar(20)), 1, CASE WHEN T.[Active] = 1 THEN 1 ELSE 0 END, 'Trailer'
    FROM dbo.TrailerAssetInfo T WHERE T.[Number] IS NOT NULL AND RTRIM(T.[Number]) <> '';
    CREATE CLUSTERED INDEX CX_Asset ON #Asset (UnitNumber);

    -- Rows to (re)match: new ones, plus Not found / Ambiguous (an asset table may have the unit now)
    -- TypeKey: 1 trailer, 0 tractor / truck, 2 unknown
    -- COLLATE DATABASE_DEFAULT: tempdb's collation may differ from DBA's
    CREATE TABLE #Need (Src char(1) COLLATE DATABASE_DEFAULT NOT NULL, K1 varchar(50) COLLATE DATABASE_DEFAULT NOT NULL, K2 int NOT NULL,
                        E varchar(20) COLLATE DATABASE_DEFAULT NULL, TypeKey tinyint NOT NULL, IsTest bit NOT NULL,
                        PRIMARY KEY (Src, K1, K2));

    INSERT INTO #Need (Src, K1, K2, E, TypeKey, IsTest)
    SELECT 'I', I.InspectionID, 0, CAST(LEFT(LTRIM(RTRIM(I.EquipmentID)), 20) AS varchar(20)),
           CASE LOWER(I.EquipmentType) WHEN 'trailer' THEN 1 WHEN 'tractor' THEN 0 WHEN 'truck' THEN 0 ELSE 2 END,
           CASE WHEN I.EquipmentID IN (N'Instinct', N'test')
                  OR (ISNULL(I.DriverFirstName, N'') = N'ELD' AND ISNULL(I.DriverLastName, N'') = N'TEST') THEN 1 ELSE 0 END
    FROM dbo.PSInspection I
    WHERE I.UnitMatch IS NULL OR I.UnitMatch IN ('Not found', 'Ambiguous');

    INSERT INTO #Need (Src, K1, K2, E, TypeKey, IsTest)
    SELECT 'R', R.EventID, R.Seq, CAST(LEFT(LTRIM(RTRIM(R.EquipmentID)), 20) AS varchar(20)),
           CASE LOWER(I.EquipmentType) WHEN 'trailer' THEN 1 WHEN 'tractor' THEN 0 WHEN 'truck' THEN 0 ELSE 2 END,
           CASE WHEN R.EquipmentID IN (N'Instinct', N'test') THEN 1 ELSE 0 END
    FROM dbo.PSInspectionRepairEvent R
    LEFT JOIN dbo.PSInspection I ON I.InspectionID = R.InspectionID      -- type from the inspection when we have it
    WHERE R.UnitMatch IS NULL OR R.UnitMatch IN ('Not found', 'Ambiguous');

    IF NOT EXISTS (SELECT 1 FROM #Need)
    BEGIN
        SELECT CAST(NULL AS varchar(12)) AS Result, 0 AS [Rows] WHERE 1 = 0;
        RETURN;
    END

    -- One row per distinct unit + type
    CREATE TABLE #Unit (E varchar(20) COLLATE DATABASE_DEFAULT NOT NULL, TypeKey tinyint NOT NULL, IsTest bit NOT NULL,
                        Pat varchar(100) COLLATE DATABASE_DEFAULT NOT NULL, PRIMARY KEY (E, TypeKey, IsTest));
    INSERT INTO #Unit (E, TypeKey, IsTest, Pat)
    SELECT DISTINCT ISNULL(E, ''), TypeKey, IsTest,
           REPLACE(REPLACE(REPLACE(ISNULL(E, ''), '[', '[[]'), '%', '[%]'), '_', '[_]') + '%'
    FROM #Need;

    -- Candidates: same number, or the number + 1-3 letters (2366 -> 2366T, 453 -> 453TK).
    -- Best = right table for the inspection's type, then exact before suffix, then active.
    CREATE TABLE #Cand (E varchar(20) COLLATE DATABASE_DEFAULT NOT NULL, TypeKey tinyint NOT NULL, Src varchar(10) COLLATE DATABASE_DEFAULT NOT NULL,
                        UnitNumber varchar(20) COLLATE DATABASE_DEFAULT NOT NULL,
                        MatchRank tinyint NOT NULL, TypeOK tinyint NOT NULL, IsActive tinyint NOT NULL);
    INSERT INTO #Cand (E, TypeKey, Src, UnitNumber, MatchRank, TypeOK, IsActive)
    SELECT U.E, U.TypeKey, T.Src, T.UnitNumber,
           CASE WHEN T.UnitNumber = U.E THEN 1 ELSE 2 END,
           CASE WHEN U.TypeKey = 2 THEN 1 WHEN U.TypeKey = T.IsTrailer THEN 1 ELSE 0 END,
           T.IsActive
    FROM #Unit U
    JOIN #Asset T ON T.UnitNumber LIKE U.Pat                              -- index seek on the prefix
    WHERE U.IsTest = 0 AND U.E <> ''
      AND LEN(T.UnitNumber) - LEN(U.E) BETWEEN 0 AND 3
      AND (T.UnitNumber = U.E OR SUBSTRING(T.UnitNumber, LEN(U.E) + 1, 3) NOT LIKE '%[^A-Za-z]%');

    -- Best per unit
    CREATE TABLE #UnitPick (E varchar(20) COLLATE DATABASE_DEFAULT NOT NULL, TypeKey tinyint NOT NULL, IsTest bit NOT NULL,
                            Src varchar(10) COLLATE DATABASE_DEFAULT NULL, UnitNumber varchar(20) COLLATE DATABASE_DEFAULT NULL,
                            TmtNumber varchar(20) COLLATE DATABASE_DEFAULT NULL, Result varchar(12) COLLATE DATABASE_DEFAULT NOT NULL,
                            PRIMARY KEY (E, TypeKey, IsTest));
    ;WITH Ranked AS (
        SELECT C.*, RANK() OVER (PARTITION BY C.E, C.TypeKey ORDER BY C.TypeOK DESC, C.MatchRank, C.IsActive DESC) AS rk
        FROM #Cand C
    ),
    Best AS (
        SELECT E, TypeKey,
               SUM(CASE WHEN rk = 1 THEN 1 ELSE 0 END) AS Tied,
               MIN(CASE WHEN rk = 1 THEN Src END) AS Src,
               MIN(CASE WHEN rk = 1 THEN UnitNumber END) AS UnitNumber,
               MAX(CASE WHEN rk = 1 THEN TypeOK END) AS TypeOK,
               MIN(CASE WHEN rk = 1 THEN MatchRank END) AS MatchRank
        FROM Ranked GROUP BY E, TypeKey
    )
    INSERT INTO #UnitPick (E, TypeKey, IsTest, Src, UnitNumber, Result)
    SELECT U.E, U.TypeKey, U.IsTest,
           CASE WHEN U.IsTest = 0 AND B.Tied = 1 THEN B.Src END,
           CASE WHEN U.IsTest = 0 AND B.Tied = 1 THEN B.UnitNumber END,
           CASE WHEN U.IsTest = 1 THEN 'Test'
                WHEN B.E IS NULL THEN 'Not found'
                WHEN B.Tied > 1 THEN 'Ambiguous'
                WHEN B.TypeOK = 0 THEN 'Check type'
                WHEN B.MatchRank = 1 THEN 'Exact'
                ELSE 'Suffix' END
    FROM #Unit U
    LEFT JOIN Best B ON B.E = U.E AND B.TypeKey = U.TypeKey;

    -- The PM / annual safety / work order form of the number. VehicleAssetInfo has
    -- tractors as 2366 while PMDue, AnnualSafety and OpenWorkOrders have 2366T;
    -- trailers are 208TK in both. Same rule: the number itself, else the number
    -- plus 1-3 letters (one answer only); if none, the asset table's number.
    CREATE TABLE #Pm (Unit varchar(20) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY);
    INSERT INTO #Pm (Unit)
    SELECT U FROM (
        SELECT CAST(RTRIM(LTRIM([Unit])) AS varchar(20)) AS U FROM dbo.PMDue
        UNION SELECT CAST(RTRIM(LTRIM([Unit])) AS varchar(20)) FROM dbo.AnnualSafety
        UNION SELECT CAST(RTRIM(LTRIM([Unit])) AS varchar(20)) FROM dbo.OpenWorkOrders
    ) X WHERE U IS NOT NULL AND U <> '';

    UPDATE P SET TmtNumber = COALESCE(
        (SELECT M.Unit FROM #Pm M WHERE M.Unit = P.UnitNumber),
        (SELECT MIN(M.Unit) FROM #Pm M
         WHERE M.Unit LIKE REPLACE(REPLACE(REPLACE(P.UnitNumber, '[', '[[]'), '%', '[%]'), '_', '[_]') + '%'
           AND LEN(M.Unit) - LEN(P.UnitNumber) BETWEEN 1 AND 3
           AND SUBSTRING(M.Unit, LEN(P.UnitNumber) + 1, 3) NOT LIKE '%[^A-Za-z]%'
         HAVING COUNT(*) = 1),
        P.UnitNumber)
    FROM #UnitPick P
    WHERE P.UnitNumber IS NOT NULL;

    UPDATE I SET AssetNumber = P.UnitNumber, TMTUnitNumber = P.TmtNumber, UnitSource = P.Src, UnitMatch = P.Result
    FROM dbo.PSInspection I
    JOIN #Need N ON N.Src = 'I' AND N.K1 = I.InspectionID
    JOIN #UnitPick P ON P.E = ISNULL(N.E, '') AND P.TypeKey = N.TypeKey AND P.IsTest = N.IsTest;

    UPDATE R SET AssetNumber = P.UnitNumber, TMTUnitNumber = P.TmtNumber, UnitSource = P.Src, UnitMatch = P.Result
    FROM dbo.PSInspectionRepairEvent R
    JOIN #Need N ON N.Src = 'R' AND N.K1 = R.EventID AND N.K2 = R.Seq
    JOIN #UnitPick P ON P.E = ISNULL(N.E, '') AND P.TypeKey = N.TypeKey AND P.IsTest = N.IsTest;

    SELECT P.Result, COUNT(*) AS [Rows]
    FROM #Need N
    JOIN #UnitPick P ON P.E = ISNULL(N.E, '') AND P.TypeKey = N.TypeKey AND P.IsTest = N.IsTest
    GROUP BY P.Result;
END
GO
