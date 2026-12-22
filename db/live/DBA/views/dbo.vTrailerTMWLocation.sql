CREATE VIEW dbo.vTrailerTMWLocation
AS
SELECT
    RTRIM(A.[Number])                                               AS [Trailer],
    A.[Type]                                                        AS [Trailer Type],
    A.[Active]                                                      AS [Active],
    CAST(CASE WHEN L.[Leg Number] IS NULL THEN 'No TMW leg'
              WHEN L.[Status] = 'STD'     THEN 'With driver'
              ELSE 'Dropped' END AS varchar(12))                    AS [LocationStatus],
    -- Dropped: the leg's end. With driver: where the leg started (destination below).
    CASE WHEN L.[Status] = 'STD' THEN L.[Start Company ID] ELSE L.[End Company ID] END AS [Location Company ID],
    CASE WHEN L.[Status] = 'STD' THEN L.[Start Company]    ELSE L.[End Company]    END AS [Location],
    CASE WHEN L.[Status] = 'STD' THEN L.[Start Province]   ELSE L.[End Province]   END AS [Location Province],
    CASE WHEN L.[Status] = 'STD' THEN L.[Leg Start]        ELSE L.[Leg End]        END AS [Since],
    CASE WHEN L.[Status] = 'STD' THEN L.[End Company] END           AS [Destination],
    L.[Leg Number]                                                  AS [Last Leg],
    L.[Order Number]                                                AS [Last Order],
    L.[Status]                                                      AS [Last Leg Status],
    L.[Tractor]                                                     AS [Last Tractor],
    L.[Driver ID]                                                   AS [Last Driver ID],
    L.[Driver Name]                                                 AS [Last Driver],
    N.[Leg Number]                                                  AS [Next Leg],
    N.[Order Number]                                                AS [Next Order],
    N.[Status]                                                      AS [Next Leg Status],
    N.[Leg Start]                                                   AS [Next Start],
    N.[Start Company]                                               AS [Next From],
    N.[End Company]                                                 AS [Next To],
    N.[Tractor]                                                     AS [Next Tractor],
    N.[Driver Name]                                                 AS [Next Driver],
    N.[In Yard]                                                     AS [Next In Yard]
FROM dbo.TrailerAssetInfo AS A
OUTER APPLY (   -- latest leg TMW has started or completed
    SELECT TOP 1 G.*
    FROM dbo.OrderLegs AS G
    WHERE G.[Trailer] = RTRIM(A.[Number])
      AND G.[Status] IN ('STD', 'CMP')
    ORDER BY CASE WHEN G.[Status] = 'STD' THEN 0 ELSE 1 END,     -- a running leg beats any completed one
             G.[Leg End] DESC, G.[Leg Start] DESC, G.[Leg Number] DESC
) AS L
OUTER APPLY (   -- the next planned leg after it
    SELECT TOP 1 G.*
    FROM dbo.OrderLegs AS G
    WHERE G.[Trailer] = RTRIM(A.[Number])
      AND G.[Status] IN ('AVL', 'PLN', 'DSP')
      AND (L.[Leg Number] IS NULL OR G.[Leg Start] >= L.[Leg Start])
    ORDER BY G.[Leg Start], G.[Leg Number]
) AS N;
GO
