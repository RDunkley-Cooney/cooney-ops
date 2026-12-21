CREATE VIEW dbo.vPSInspectionTMW
AS
WITH Base AS (
    SELECT
        I.InspectionID, I.EquipmentID, I.TMTUnitNumber, I.EquipmentType, I.InspectionMoment, I.InspectionEndLocal,
        I.InspectedByUsername, I.InspectedByFirstName, I.InspectedByLastName,
        UPPER(LTRIM(RTRIM(ISNULL(I.InspectedByUsername, N'')))) AS UserKey,
        UPPER(LTRIM(RTRIM(ISNULL(I.InspectedByFirstName, N'')))) + N' ' + UPPER(LTRIM(RTRIM(ISNULL(I.InspectedByLastName, N'')))) AS NameKey,
        P.LegNo AS PLeg, P.DrvID AS PDrv, P.DrvName AS PName,
        N.LegNo AS NLeg, N.DrvID AS NDrv, N.DrvName AS NName,
        V.LegNo AS VLeg, V.DrvID AS VDrv, V.DrvName AS VName,
        H.EquipmentID AS HookedTractor, H.TMTUnitNumber AS HookedTractorTMT, H.InspectionEndLocal AS HookedTractorInspectedAt,
        T.LegNo AS TLeg, T.DrvID AS TDrv, T.DrvName AS TName
    FROM dbo.PSInspection AS I
    OUTER APPLY (   -- leg running at the inspection time
        SELECT TOP 1 G.[Leg Number] AS LegNo, G.[Driver ID] AS DrvID, G.[Driver Name] AS DrvName
        FROM dbo.OrderLegs AS G
        WHERE ((I.EquipmentType = 'trailer' AND G.[Trailer] = I.TMTUnitNumber)
            OR (ISNULL(I.EquipmentType, '') <> 'trailer' AND G.[Tractor] = I.TMTUnitNumber))
          AND G.[In Yard] = 0
          AND G.[Leg Start] <= I.InspectionEndLocal
          AND ISNULL(G.[Leg End], G.[Leg Start]) >= I.InspectionEndLocal
        ORDER BY G.[Leg Start] DESC
    ) AS P
    OUTER APPLY (   -- next leg starting within 12 hours
        SELECT TOP 1 G.[Leg Number] AS LegNo, G.[Driver ID] AS DrvID, G.[Driver Name] AS DrvName
        FROM dbo.OrderLegs AS G
        WHERE ((I.EquipmentType = 'trailer' AND G.[Trailer] = I.TMTUnitNumber)
            OR (ISNULL(I.EquipmentType, '') <> 'trailer' AND G.[Tractor] = I.TMTUnitNumber))
          AND G.[In Yard] = 0
          AND G.[Leg Start] > I.InspectionEndLocal
          AND G.[Leg Start] <= DATEADD(hour, 12, I.InspectionEndLocal)
        ORDER BY G.[Leg Start]
    ) AS N
    OUTER APPLY (   -- leg that ended in the 6 hours before
        SELECT TOP 1 G.[Leg Number] AS LegNo, G.[Driver ID] AS DrvID, G.[Driver Name] AS DrvName
        FROM dbo.OrderLegs AS G
        WHERE ((I.EquipmentType = 'trailer' AND G.[Trailer] = I.TMTUnitNumber)
            OR (ISNULL(I.EquipmentType, '') <> 'trailer' AND G.[Tractor] = I.TMTUnitNumber))
          AND G.[In Yard] = 0
          AND G.[Leg End] < I.InspectionEndLocal
          AND G.[Leg End] >= DATEADD(hour, -6, I.InspectionEndLocal)
        ORDER BY G.[Leg End] DESC
    ) AS V
    OUTER APPLY (   -- trailers: the tractor the same tablet user inspected nearest in time (within 60 min)
        SELECT TOP 1 X.EquipmentID, X.TMTUnitNumber, X.InspectionEndLocal
        FROM dbo.PSInspection AS X
        WHERE I.EquipmentType = 'trailer'
          AND ISNULL(X.EquipmentType, '') <> 'trailer'
          AND ISNULL(I.InspectorUsername, N'') <> N''
          AND X.InspectorUsername = I.InspectorUsername
          AND X.InspectionEndLocal BETWEEN DATEADD(minute, -60, I.InspectionEndLocal) AND DATEADD(minute, 60, I.InspectionEndLocal)
        ORDER BY ABS(DATEDIFF(second, X.InspectionEndLocal, I.InspectionEndLocal))
    ) AS H
    OUTER APPLY (   -- that tractor's TMW leg: in progress, else the nearest one starting within 12 h / ended within 6 h
        SELECT TOP 1 G.[Leg Number] AS LegNo, G.[Driver ID] AS DrvID, G.[Driver Name] AS DrvName
        FROM dbo.OrderLegs AS G
        WHERE H.TMTUnitNumber IS NOT NULL
          AND G.[Tractor] = H.TMTUnitNumber
          AND G.[In Yard] = 0
          AND (   (G.[Leg Start] <= I.InspectionEndLocal AND ISNULL(G.[Leg End], G.[Leg Start]) >= I.InspectionEndLocal)
               OR (G.[Leg Start] > I.InspectionEndLocal AND G.[Leg Start] <= DATEADD(hour, 12, I.InspectionEndLocal))
               OR (G.[Leg End] < I.InspectionEndLocal AND G.[Leg End] >= DATEADD(hour, -6, I.InspectionEndLocal)))
        ORDER BY CASE WHEN G.[Leg Start] <= I.InspectionEndLocal AND ISNULL(G.[Leg End], G.[Leg Start]) >= I.InspectionEndLocal THEN 0 ELSE 1 END,
                 CASE WHEN G.[Leg Start] > I.InspectionEndLocal THEN DATEDIFF(minute, I.InspectionEndLocal, G.[Leg Start])
                      ELSE DATEDIFF(minute, G.[Leg End], I.InspectionEndLocal) END
    ) AS T
),
Pick AS (
    SELECT B.*,
           -- does each candidate leg belong to the inspector? (username = TMW driver ID, or same name)
           CASE WHEN B.PDrv IS NOT NULL AND (B.UserKey = UPPER(LTRIM(RTRIM(B.PDrv))) OR B.NameKey = UPPER(LTRIM(RTRIM(B.PName)))) THEN 1 ELSE 0 END AS PM,
           CASE WHEN B.NDrv IS NOT NULL AND (B.UserKey = UPPER(LTRIM(RTRIM(B.NDrv))) OR B.NameKey = UPPER(LTRIM(RTRIM(B.NName)))) THEN 1 ELSE 0 END AS NM,
           CASE WHEN B.VDrv IS NOT NULL AND (B.UserKey = UPPER(LTRIM(RTRIM(B.VDrv))) OR B.NameKey = UPPER(LTRIM(RTRIM(B.VName)))) THEN 1 ELSE 0 END AS VM,
           CASE WHEN B.TDrv IS NOT NULL AND (B.UserKey = UPPER(LTRIM(RTRIM(B.TDrv))) OR B.NameKey = UPPER(LTRIM(RTRIM(B.TName)))) THEN 1 ELSE 0 END AS TM
    FROM Base AS B
),
Chosen AS (
    -- 1) a nearby leg that is the inspector's (a trailer handed over: the next driver inspects it);
    -- 2) otherwise: the leg in progress, else the next leg for a pre-trip / the previous one for a
    --    post- or inter-trip, else whichever nearby leg there is
    SELECT K.*,
           CASE WHEN K.PM = 1 THEN K.PLeg WHEN K.NM = 1 THEN K.NLeg WHEN K.VM = 1 THEN K.VLeg
                WHEN K.TM = 1 THEN K.TLeg      -- the inspector's own leg on the hooked tractor (285, Oct 28)
                WHEN K.PLeg IS NOT NULL THEN K.PLeg
                WHEN K.InspectionMoment = 'preTrip' AND COALESCE(K.NLeg, K.VLeg) IS NOT NULL THEN COALESCE(K.NLeg, K.VLeg)
                WHEN COALESCE(K.VLeg, K.NLeg) IS NOT NULL THEN COALESCE(K.VLeg, K.NLeg)
                ELSE K.TLeg END AS LegNo,      -- trailer with no leg of its own: the hooked tractor's leg
           CASE WHEN K.PM = 1 THEN 'In progress' WHEN K.NM = 1 THEN 'Next leg' WHEN K.VM = 1 THEN 'Previous leg'
                WHEN K.TM = 1 THEN 'Via tractor'
                WHEN K.PLeg IS NOT NULL THEN 'In progress'
                WHEN K.InspectionMoment = 'preTrip' AND K.NLeg IS NOT NULL THEN 'Next leg'
                WHEN K.VLeg IS NOT NULL THEN 'Previous leg'
                WHEN K.NLeg IS NOT NULL THEN 'Next leg'
                WHEN K.TLeg IS NOT NULL THEN 'Via tractor' END AS LegRule
    FROM Pick AS K
)
SELECT
    C.InspectionID,
    C.EquipmentID,
    C.TMTUnitNumber,
    C.EquipmentType,
    C.InspectionMoment,
    C.InspectionEndLocal,
    C.InspectedByUsername,
    C.InspectedByFirstName,
    C.InspectedByLastName,
    C.HookedTractor,                                            -- trailers: tractor the same user inspected within 60 min
    C.HookedTractorTMT,
    C.HookedTractorInspectedAt,
    CAST(C.LegRule AS varchar(12))                              AS TMWLegRule,
    L.[Leg Number]                                              AS TMWLegNumber,
    L.[Move Number]                                             AS TMWMove,
    L.[Order Number]                                            AS TMWOrder,
    L.[Leg Start]                                               AS TMWLegStart,
    L.[Leg End]                                                 AS TMWLegEnd,
    L.[Tractor]                                                 AS TMWTractor,
    L.[Trailer]                                                 AS TMWTrailer,
    L.[Driver ID]                                               AS TMWDriverID,
    L.[Driver Name]                                             AS TMWDriver,
    CAST(CASE
        WHEN L.[Leg Number] IS NULL THEN 'No TMW leg'
        WHEN L.[Driver ID] IS NULL THEN 'No TMW driver'
        WHEN C.UserKey = N'' AND C.NameKey = N' ' THEN 'No inspector'
        WHEN C.PM = 1 OR C.NM = 1 OR C.VM = 1 THEN 'Match'
        WHEN C.LegRule = 'Via tractor' AND C.TM = 1 THEN 'Match'
        ELSE 'Different' END AS varchar(14))                    AS TMWMatch,
    -- trailer pulled on a TMW leg that has another trailer (or none) on it: TMW's trailer is
    -- probably wrong. 285 on Oct 28: Francois Blouin hooked it to 2402 at 04:39, his leg on
    -- 2402 started 04:40, but TMW has 285 on Sandeep Singh's leg.
    CAST(CASE WHEN C.EquipmentType = 'trailer' AND C.LegRule = 'Via tractor' AND L.[Leg Number] IS NOT NULL
                   AND ISNULL(L.[Trailer], '') <> ISNULL(C.TMTUnitNumber, '')
              THEN 1 ELSE 0 END AS bit)                         AS TMWTrailerDiffers
FROM Chosen AS C
LEFT JOIN dbo.OrderLegs AS L ON L.[Leg Number] = C.LegNo;
GO
