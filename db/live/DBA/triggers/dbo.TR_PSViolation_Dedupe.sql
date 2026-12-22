CREATE TRIGGER dbo.TR_PSViolation_Dedupe ON dbo.PSViolation
INSTEAD OF INSERT
AS
BEGIN
    SET NOCOUNT ON;

    SELECT I.*, CAST(COALESCE(A.CanonicalID, K.ViolationID) AS varchar(50)) AS CanonicalID
    INTO #I
    FROM inserted AS I
    LEFT JOIN dbo.PSViolationAlias AS A ON A.AliasID = I.ViolationID AND A.IsProbable = I.IsProbable
    OUTER APPLY (SELECT TOP (1) V.ViolationID FROM dbo.PSViolation AS V
                 WHERE V.IsProbable = I.IsProbable AND V.DriverUsername = I.DriverUsername
                   AND V.ViolationType = I.ViolationType AND V.StartUTC = I.StartUTC AND V.ViolationID <> I.ViolationID
                 ORDER BY V.FirstEventTimeUTC, V.ViolationID) AS K;

    -- new violations: insert as sent
    INSERT INTO dbo.PSViolation (ViolationID, IsProbable, Deleted, ViolationType, StartUTC, StartLocal, EndUTC, EndLocal,
        DrivingTimeSec, RangeCount, DriverID, DriverUsername, DriverFirstName, DriverLastName,
        FirstEventTimeUTC, LastEventID, LastEventType, LastEventTimeUTC)
    SELECT ViolationID, IsProbable, Deleted, ViolationType, StartUTC, StartLocal, EndUTC, EndLocal,
        DrivingTimeSec, RangeCount, DriverID, DriverUsername, DriverFirstName, DriverLastName,
        FirstEventTimeUTC, LastEventID, LastEventType, LastEventTimeUTC
    FROM #I WHERE CanonicalID IS NULL;

    -- copies: remember the alias
    INSERT INTO dbo.PSViolationAlias (AliasID, IsProbable, CanonicalID)
    SELECT DISTINCT I.ViolationID, I.IsProbable, I.CanonicalID
    FROM #I AS I
    WHERE I.CanonicalID IS NOT NULL
      AND NOT EXISTS (SELECT 1 FROM dbo.PSViolationAlias AS A WHERE A.AliasID = I.ViolationID AND A.IsProbable = I.IsProbable);

    -- copy that deletes: mark the violation deleted (details kept)
    UPDATE V
    SET Deleted = 1, LastEventID = I.LastEventID, LastEventType = I.LastEventType, LastEventTimeUTC = I.LastEventTimeUTC,
        UpdatedAt = SYSDATETIME()
    FROM dbo.PSViolation AS V
    JOIN #I AS I ON I.CanonicalID = V.ViolationID AND I.IsProbable = V.IsProbable
    WHERE I.Deleted = 1
      AND (V.LastEventTimeUTC IS NULL OR I.LastEventTimeUTC IS NULL OR I.LastEventTimeUTC >= V.LastEventTimeUTC);

    -- copy with the newest state: take its end / driving time / last event; its ranges follow (range trigger)
    DELETE R
    FROM dbo.PSViolationRange AS R
    JOIN #I AS I ON I.CanonicalID = R.ViolationID AND I.IsProbable = R.IsProbable
    JOIN dbo.PSViolation AS V ON V.ViolationID = I.CanonicalID AND V.IsProbable = I.IsProbable
    WHERE I.Deleted = 0
      AND (V.LastEventTimeUTC IS NULL OR I.LastEventTimeUTC IS NULL OR I.LastEventTimeUTC >= V.LastEventTimeUTC);

    UPDATE V
    SET Deleted = 0, ViolationType = COALESCE(I.ViolationType, V.ViolationType), EndUTC = I.EndUTC, EndLocal = I.EndLocal,
        DrivingTimeSec = I.DrivingTimeSec, RangeCount = I.RangeCount,
        LastEventID = I.LastEventID, LastEventType = I.LastEventType, LastEventTimeUTC = I.LastEventTimeUTC,
        UpdatedAt = SYSDATETIME()
    FROM dbo.PSViolation AS V
    JOIN #I AS I ON I.CanonicalID = V.ViolationID AND I.IsProbable = V.IsProbable
    WHERE I.Deleted = 0
      AND (V.LastEventTimeUTC IS NULL OR I.LastEventTimeUTC IS NULL OR I.LastEventTimeUTC >= V.LastEventTimeUTC);
END
GO
