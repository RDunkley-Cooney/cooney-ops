CREATE TRIGGER dbo.TR_PSViolationEvent_Dedupe ON dbo.PSViolationEvent
INSTEAD OF INSERT
AS
BEGIN
    SET NOCOUNT ON;
    -- the event arrives before its PSViolation row, so the canonical ID is found from the alias table or the key
    SELECT I.EventID, I.EventType, I.PSRawMessageID, I.EventTimeUTC,
           CAST(COALESCE(A.CanonicalID, K.ViolationID, I.ViolationID) AS varchar(50)) AS ViolationID,
           I.IsProbable, I.[Action], I.ViolationType, I.StartUTC, I.EndUTC, I.DrivingTimeSec, I.RangeCount, I.DriverUsername
    INTO #E
    FROM inserted AS I
    LEFT JOIN dbo.PSViolationAlias AS A ON A.AliasID = I.ViolationID AND A.IsProbable = I.IsProbable
    OUTER APPLY (SELECT TOP (1) V.ViolationID FROM dbo.PSViolation AS V
                 WHERE V.IsProbable = I.IsProbable AND V.DriverUsername = I.DriverUsername
                   AND V.ViolationType = I.ViolationType AND V.StartUTC = I.StartUTC AND V.ViolationID <> I.ViolationID
                 ORDER BY V.FirstEventTimeUTC, V.ViolationID) AS K;

    INSERT INTO dbo.PSViolationEvent (EventID, EventType, PSRawMessageID, EventTimeUTC, ViolationID, IsProbable, [Action],
        ViolationType, StartUTC, EndUTC, DrivingTimeSec, RangeCount, DriverUsername)
    SELECT E.EventID, E.EventType, E.PSRawMessageID, E.EventTimeUTC, E.ViolationID, E.IsProbable, E.[Action],
        E.ViolationType, E.StartUTC, E.EndUTC, E.DrivingTimeSec, E.RangeCount, E.DriverUsername
    FROM #E AS E
    WHERE NOT EXISTS (                                  -- pure repeat of a stored event: skip
        SELECT 1 FROM dbo.PSViolationEvent AS X
        WHERE X.ViolationID = E.ViolationID AND X.IsProbable = E.IsProbable AND X.[Action] = E.[Action]
          AND ISNULL(X.EndUTC, '19000101') = ISNULL(E.EndUTC, '19000101')
          AND ISNULL(X.DrivingTimeSec, -1) = ISNULL(E.DrivingTimeSec, -1)
          AND X.RangeCount = E.RangeCount)
      AND NOT EXISTS (SELECT 1 FROM dbo.PSViolationEvent AS X WHERE X.EventID = E.EventID AND X.EventType = E.EventType);
END
GO
