CREATE FUNCTION dbo.fnFileCoverDates (@FileName nvarchar(260), @Ref datetime)
RETURNS TABLE
AS
RETURN
SELECT DATEADD(day, K.k, D.FromDate) AS CoverDate, D.FromDate AS CoverFrom, D.ToDate AS CoverTo
FROM (SELECT TOP 1 M.MonNo, CHARINDEX(N'_' + M.Abbr + N'_', N'_' + N0.n) AS p, N0.n
      FROM (SELECT UPPER(REPLACE(REPLACE(REPLACE(ISNULL(@FileName, N''), N' ', N'_'), N'-', N'_'), N'.', N'_')) + N'_' AS n) N0
      CROSS JOIN (VALUES (1, N'JAN'), (2, N'FEB'), (3, N'MAR'), (4, N'APR'), (5, N'MAY'), (6, N'JUN'),
                         (7, N'JUL'), (8, N'AUG'), (9, N'SEP'), (10, N'OCT'), (11, N'NOV'), (12, N'DEC')) M (MonNo, Abbr)
      WHERE CHARINDEX(N'_' + M.Abbr + N'_', N'_' + N0.n) > 0
        AND SUBSTRING(N0.n, CHARINDEX(N'_' + M.Abbr + N'_', N'_' + N0.n) + 4, 1) LIKE N'[0-9]'
      ORDER BY 2) A
CROSS APPLY (SELECT SUBSTRING(A.n, A.p + 4, 60) AS s1) B                                   -- "28TH_29TH_XLSX_"
CROSS APPLY (SELECT LEFT(B.s1, PATINDEX(N'%[^0-9]%', B.s1) - 1) AS d1,
                    SUBSTRING(B.s1, CHARINDEX(N'_', B.s1) + 1, 60) AS r) C                 -- "28" / "29TH_XLSX_"
CROSS APPLY (SELECT M2.MonNo AS m2 FROM (VALUES (1, N'JAN'), (2, N'FEB'), (3, N'MAR'), (4, N'APR'), (5, N'MAY'), (6, N'JUN'),
                         (7, N'JUL'), (8, N'AUG'), (9, N'SEP'), (10, N'OCT'), (11, N'NOV'), (12, N'DEC')) M2 (MonNo, Abbr)
             WHERE LEFT(C.r, 4) = M2.Abbr + N'_'
             UNION ALL SELECT NULL) E0                                                     -- a second month (NOV_30TH_DEC_1ST)
CROSS APPLY (SELECT CASE WHEN E0.m2 IS NOT NULL THEN SUBSTRING(C.r, 5, 60) ELSE C.r END AS r2) E1
CROSS APPLY (SELECT LEFT(E1.r2, PATINDEX(N'%[^0-9]%', E1.r2) - 1) AS d2) E2
CROSS APPLY (SELECT CASE WHEN LEN(C.d1) BETWEEN 1 AND 2 THEN CAST(C.d1 AS int) END AS day1,
                    CASE WHEN LEN(E2.d2) BETWEEN 1 AND 2 THEN CAST(E2.d2 AS int) END AS day2) F
CROSS APPLY (SELECT YEAR(ISNULL(@Ref, GETDATE())) AS y0) G
CROSS APPLY (SELECT CAST(G.y0 * 10000 + A.MonNo * 100 + ISNULL(F.day1, 0) AS char(8)) AS t0,
                    CAST((G.y0 - 1) * 10000 + A.MonNo * 100 + ISNULL(F.day1, 0) AS char(8)) AS t1) H
CROSS APPLY (SELECT CASE WHEN ISDATE(H.t0) = 1 AND CAST(H.t0 AS datetime) <= DATEADD(day, 60, ISNULL(@Ref, GETDATE())) THEN CAST(H.t0 AS datetime)
                         WHEN ISDATE(H.t1) = 1 THEN CAST(H.t1 AS datetime) END AS FromDate) I
CROSS APPLY (SELECT CASE WHEN F.day2 IS NULL OR (E0.m2 IS NULL AND F.day2 = F.day1) THEN I.FromDate
                         ELSE (SELECT CASE WHEN ISDATE(X.t) = 1 THEN CAST(X.t AS datetime) END
                               FROM (SELECT CAST(YEAR(DATEADD(month, Mo.k, I.FromDate)) * 10000 + MONTH(DATEADD(month, Mo.k, I.FromDate)) * 100
                                                 + F.day2 AS char(8)) AS t
                                     FROM (SELECT CASE WHEN E0.m2 IS NOT NULL AND E0.m2 <> A.MonNo THEN 1      -- next month named
                                                       WHEN E0.m2 IS NULL AND F.day2 < F.day1 THEN 1           -- NOV_30TH_1ST
                                                       ELSE 0 END AS k) Mo) X) END AS ToDate) J
CROSS APPLY (SELECT CAST(I.FromDate AS date) AS FromDate, CAST(J.ToDate AS date) AS ToDate) D
CROSS APPLY (SELECT v.number AS k FROM master.dbo.spt_values v
             WHERE v.type = 'P' AND v.number BETWEEN 0 AND 6 AND v.number <= DATEDIFF(day, D.FromDate, D.ToDate)) K
WHERE F.day1 IS NOT NULL AND D.FromDate IS NOT NULL AND D.ToDate IS NOT NULL AND D.ToDate >= D.FromDate
  AND (E0.m2 IS NOT NULL OR NOT EXISTS (SELECT 1 FROM (VALUES (1, N'JAN'), (2, N'FEB'), (3, N'MAR'), (4, N'APR'), (5, N'MAY'), (6, N'JUN'),
                         (7, N'JUL'), (8, N'AUG'), (9, N'SEP'), (10, N'OCT'), (11, N'NOV'), (12, N'DEC')) M3 (MonNo, Abbr)
                                         WHERE LEFT(C.r, 4) = M3.Abbr + N'_'));            -- keep one row of E0 only
GO
