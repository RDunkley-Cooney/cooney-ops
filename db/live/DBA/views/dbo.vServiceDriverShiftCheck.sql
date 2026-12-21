CREATE VIEW dbo.vServiceDriverShiftCheck
AS
SELECT
    S.ShiftID,
    S.Vendor,
    S.InvoiceNumber,
    S.WorkDate                                  AS [Work Date],
    S.DriverName                                AS [Driver],
    M.FullName                                  AS [Full Name],
    M.TMWDriverID                               AS [TMW Driver ID],
    M.PNetDriverID                              AS [PNet Driver ID],
    S.ShiftStart                                AS [Shift Start],
    S.ShiftEnd                                  AS [Shift End],
    S.Overnight,
    S.Hours,
    ISNULL(O.InShift, 0)                        AS [Stops In Shift],
    ISNULL(O.OutShift, 0)                       AS [Stops Outside Shift],
    ISNULL(O.Pickups, 0)                        AS [Pickups],
    ISNULL(O.Deliveries, 0)                     AS [Deliveries],
    O.FirstStop                                 AS [First Stop],
    O.LastStop                                  AS [Last Stop],
    T.Tractor,
    ISNULL(LG.Legs, 0)                          AS [Legs],
    ISNULL(LG.EmptyLegs, 0)                     AS [Empty Legs],
    LG.FirstLegStart                            AS [First Leg Start],
    LG.LastLegEnd                               AS [Last Leg End],
    ISNULL(LG.LoadedMiles, 0)                   AS [Loaded Miles],
    ISNULL(LG.EmptyMiles, 0)                    AS [Empty Miles],
    G.GPSFirst                                  AS [GPS First],
    G.GPSLast                                   AS [GPS Last],
    ISNULL(G.Records, 0)                        AS [GPS Records],
    G.Vehicles                                  AS [GPS Vehicles],
    G.Sources                                   AS [GPS Source],
    CAST(DATEDIFF(minute, G.GPSFirst, G.GPSLast) / 60.0 AS decimal(6, 2))                 AS [GPS Hours],
    G.FirstMoving                               AS [First Moving],
    G.LastMoving                                AS [Last Moving],
    DATEDIFF(minute, G.GPSFirst, G.FirstMoving) AS [Pre-trip Min],
    DATEDIFF(minute, G.LastMoving, G.GPSLast)   AS [Post-trip Min],
    CAST(DATEDIFF(minute, G.FirstMoving, G.LastMoving) / 60.0 AS decimal(6, 2))           AS [Driving Span Hours],
    DATEDIFF(minute, S.ShiftStart, G.FirstMoving) AS [Start To Moving Min],
    DATEDIFF(minute, G.LastMoving, S.ShiftEnd)  AS [Stopped To End Min],
    ISNULL(G.IgnitionOn, 0)                     AS [Ignition On Records],
    DATEDIFF(minute, S.ShiftStart, G.GPSFirst)  AS [Start Gap Min],
    DATEDIFF(minute, G.GPSLast, S.ShiftEnd)     AS [End Gap Min],
    CAST(S.Hours - DATEDIFF(minute, G.GPSFirst, G.GPSLast) / 60.0 AS decimal(6, 2))       AS [Hours Over GPS],
    ISNULL(E.Recs, 0)                           AS [ELD Records],
    CAST(E.OnMin  / 60.0 AS decimal(6, 2))      AS [ELD On-Duty Hours],     -- On duty + Driving inside the billed hours
    CAST(E.DrvMin / 60.0 AS decimal(6, 2))      AS [ELD Driving Hours],
    E.FirstOn                                   AS [ELD First On],
    E.LastOn                                    AS [ELD Last On],
    CASE WHEN E.Recs > 0 THEN CAST(S.Hours - E.OnMin / 60.0 AS decimal(6, 2)) END         AS [Hours Over ELD],
    CASE
        WHEN M.TMWDriverID IS NULL AND M.PNetDriverID IS NULL                       THEN 'Not mapped'
        WHEN ISNULL(O.InShift, 0) + ISNULL(LG.Legs, 0) = 0 AND ISNULL(G.Records, 0) = 0 THEN 'No orders or GPS'
        WHEN ISNULL(G.Records, 0) = 0                                               THEN 'No GPS'
        WHEN ABS(DATEDIFF(minute, S.ShiftStart, G.GPSFirst)) > 60
          OR ABS(DATEDIFF(minute, G.GPSLast, S.ShiftEnd)) > 60
          OR (E.Recs > 0 AND S.Hours * 60 - ISNULL(E.OnMin, 0) > 60)                THEN 'Review'
        WHEN ISNULL(O.InShift, 0) + ISNULL(LG.Legs, 0) = 0                         THEN 'No orders'
        ELSE 'OK'
    END                                         AS [Check Status],
    -- why a shift is 'Review' (either direction, over 60 minutes)
    NULLIF(STUFF(
          CASE WHEN DATEDIFF(minute, S.ShiftStart, G.GPSFirst) >  60 THEN '; billed start before first GPS' ELSE '' END
        + CASE WHEN DATEDIFF(minute, G.GPSLast, S.ShiftEnd)    >  60 THEN '; billed end after last GPS' ELSE '' END
        + CASE WHEN DATEDIFF(minute, S.ShiftStart, G.GPSFirst) < -60 THEN '; on GPS before billed start' ELSE '' END
        + CASE WHEN DATEDIFF(minute, G.GPSLast, S.ShiftEnd)    < -60 THEN '; on GPS after billed end' ELSE '' END
        + CASE WHEN E.Recs > 0 AND S.Hours * 60 - ISNULL(E.OnMin, 0) > 60 THEN '; billed hours over ELD on-duty' ELSE '' END,
        1, 2, ''), '')                          AS [Review Reason]
FROM dbo.ServiceDriverShift AS S
LEFT JOIN dbo.ServiceDriverMap AS M
    ON M.Vendor = S.Vendor AND M.DriverName = S.DriverName
OUTER APPLY (
    -- the driver's first-pickup / final-delivery stops that day. The in-shift
    -- flag is worked out per stop in Y first: SQL Server does not allow the
    -- outer shift columns inside SUM / MIN / MAX next to inner columns (Msg 8124).
    SELECT
        SUM(Y.InShift)                                          AS InShift,
        SUM(1 - Y.InShift)                                      AS OutShift,
        SUM(CASE WHEN Y.StopType = 'PUP' THEN Y.InShift ELSE 0 END) AS Pickups,
        SUM(CASE WHEN Y.StopType = 'DRP' THEN Y.InShift ELSE 0 END) AS Deliveries,
        MIN(Y.InShiftArr)                                       AS FirstStop,
        MAX(Y.InShiftArr)                                       AS LastStop
    FROM (
        SELECT X.StopType,
               CASE WHEN X.Arr >= S.ShiftStart AND X.Arr <= S.ShiftEnd THEN 1 ELSE 0 END    AS InShift,
               CASE WHEN X.Arr >= S.ShiftStart AND X.Arr <= S.ShiftEnd THEN X.Arr END       AS InShiftArr
        FROM dbo.OrdersReporting AS R
        CROSS APPLY (VALUES ('PUP', R.[Pickup DriverID],   R.[Pickup Arrival]),
                            ('DRP', R.[Delivery DriverID], R.[Delivery Arrival])) AS X (StopType, DriverID, Arr)
        WHERE M.TMWDriverID IS NOT NULL
          AND R.[Order Status] = 'CMP'          -- completed orders only (OrdersReporting has all orders since 2026-10-30)
          AND X.DriverID = M.TMWDriverID
          AND X.Arr >= CAST(S.WorkDate AS datetime)
          AND X.Arr <  CASE WHEN S.ShiftEnd > DATEADD(day, 1, CAST(S.WorkDate AS datetime))
                            THEN S.ShiftEnd ELSE DATEADD(day, 1, CAST(S.WorkDate AS datetime)) END
    ) AS Y
) AS O
OUTER APPLY (
    -- tractor on the first stop in the shift
    SELECT TOP 1 X.Tractor
    FROM dbo.OrdersReporting AS R
    CROSS APPLY (VALUES (R.[Pickup DriverID],   R.[Pickup Arrival],   R.[Pickup Tractor]),
                        (R.[Delivery DriverID], R.[Delivery Arrival], R.[Delivery Tractor])) AS X (DriverID, Arr, Tractor)
    WHERE M.TMWDriverID IS NOT NULL
      AND R.[Order Status] = 'CMP'
      AND X.DriverID = M.TMWDriverID
      AND X.Arr >= S.ShiftStart AND X.Arr <= S.ShiftEnd
    ORDER BY X.Arr
) AS T
OUTER APPLY (
    SELECT MIN(P.GPSDateTime)              AS GPSFirst,
           MAX(P.GPSDateTime)              AS GPSLast,
           MIN(CASE WHEN P.GPSSpeed > 0 THEN P.GPSDateTime END)        AS FirstMoving,
           MAX(CASE WHEN P.GPSSpeed > 0 THEN P.GPSDateTime END)        AS LastMoving,
           SUM(CASE WHEN P.Ignition = 'On' THEN 1 ELSE 0 END)          AS IgnitionOn,
           COUNT(*)                        AS Records,
           COUNT(DISTINCT P.VehicleNumber) AS Vehicles,
           CASE WHEN MIN(P.Source) = MAX(P.Source) THEN MIN(P.Source)
                WHEN MIN(P.Source) IS NOT NULL THEN 'PNet+PS' END AS Sources
    FROM dbo.vGPSPosition AS P
    WHERE COALESCE(NULLIF(M.PNetDriverID, ''), M.TMWDriverID) IS NOT NULL      -- 2026-11-10: PNet ID and TMW ID are the same, so a driver with only a TMW ID is still found
      AND P.DriverIDAlpha = COALESCE(NULLIF(M.PNetDriverID, ''), M.TMWDriverID)
      AND P.GPSDateTime >= DATEADD(hour, -3, S.ShiftStart)
      AND P.GPSDateTime <  DATEADD(hour,  3, S.ShiftEnd)
) AS G
OUTER APPLY (
    -- Platform Science ELD (vPSDriverLog): the driver's On duty / Driving time inside the billed hours. Only counted when the driver has ELD
    -- status records from 3 h before the billed start to 3 h after the billed end (a driver not on the ELD is not flagged for it).
    -- The overlap is worked out per segment in Y first (Msg 8124, as for the orders above).
    SELECT COUNT(*)                                                         AS Recs,
           SUM(CASE WHEN Y.Status IN ('Driving', 'On') THEN Y.Mins ELSE 0 END) AS OnMin,
           SUM(CASE WHEN Y.Status = 'Driving' THEN Y.Mins ELSE 0 END)        AS DrvMin,
           MIN(CASE WHEN Y.Status IN ('Driving', 'On') THEN Y.Eff END)       AS FirstOn,
           MAX(CASE WHEN Y.Status IN ('Driving', 'On') THEN Y.Fin END)       AS LastOn
    FROM (
        SELECT L.Status, L.EffectiveAtLocal AS Eff, ISNULL(L.EndAtLocal, DATEADD(hour, 3, S.ShiftEnd)) AS Fin,
               CASE WHEN DATEDIFF(minute,
                         CASE WHEN L.EffectiveAtLocal > S.ShiftStart THEN L.EffectiveAtLocal ELSE S.ShiftStart END,
                         CASE WHEN ISNULL(L.EndAtLocal, S.ShiftEnd) < S.ShiftEnd THEN ISNULL(L.EndAtLocal, S.ShiftEnd) ELSE S.ShiftEnd END) > 0
                    THEN DATEDIFF(minute,
                         CASE WHEN L.EffectiveAtLocal > S.ShiftStart THEN L.EffectiveAtLocal ELSE S.ShiftStart END,
                         CASE WHEN ISNULL(L.EndAtLocal, S.ShiftEnd) < S.ShiftEnd THEN ISNULL(L.EndAtLocal, S.ShiftEnd) ELSE S.ShiftEnd END)
                    ELSE 0 END AS Mins
        FROM dbo.vPSDriverLog AS L
        WHERE COALESCE(NULLIF(M.PNetDriverID, ''), M.TMWDriverID) IS NOT NULL
          AND L.RecordKind = 'Status'
          AND L.DriverUsername = COALESCE(NULLIF(M.PNetDriverID, ''), M.TMWDriverID)
          AND L.EffectiveAtLocal <  DATEADD(hour,  3, S.ShiftEnd)
          AND ISNULL(L.EndAtLocal, DATEADD(hour, 3, S.ShiftEnd)) > DATEADD(hour, -3, S.ShiftStart)
    ) AS Y
) AS E
OUTER APPLY (
    -- TMW legs (loaded and empty) the driver drove that overlap the shift
    SELECT COUNT(*)                                                 AS Legs,
           SUM(CASE WHEN L.[Leg Type] = 'Empty' THEN 1 ELSE 0 END)  AS EmptyLegs,
           MIN(L.[Leg Start])                                       AS FirstLegStart,
           MAX(L.[Leg End])                                         AS LastLegEnd,
           SUM(L.[Loaded Miles])                                    AS LoadedMiles,
           SUM(L.[Empty Miles])                                     AS EmptyMiles
    FROM dbo.OrderLegs AS L
    WHERE M.TMWDriverID IS NOT NULL
      AND L.[Driver ID] = M.TMWDriverID
      AND L.[Status] IN ('STD', 'CMP')      -- driven legs only (OrderLegs has planned legs since 2026-10-30)
      AND L.[Leg Start] < S.ShiftEnd
      AND ISNULL(L.[Leg End], L.[Leg Start]) > S.ShiftStart
) AS LG;
GO
