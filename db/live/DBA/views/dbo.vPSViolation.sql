CREATE VIEW dbo.vPSViolation
AS
SELECT
    V.ViolationID, V.IsProbable, V.Deleted,
    V.ViolationType,
    CAST(CASE LOWER(V.ViolationType)
        WHEN 'cycledriving'              THEN 'Cycle driving'
        WHEN 'cycledrivingpercent'       THEN 'Cycle driving %'
        WHEN 'cycleelapsed'              THEN 'Cycle elapsed'
        WHEN 'cycleoffdutyperiods'       THEN 'Cycle off-duty periods'
        WHEN 'cycleonduty'               THEN 'Cycle on duty'
        WHEN 'cycleondutybetweenoffduty' THEN 'Cycle on duty without 24 h off'
        WHEN 'cycleswitch'               THEN 'Cycle switch'
        WHEN 'dailydriving'              THEN 'Daily driving'
        WHEN 'dailyoffduty'              THEN 'Daily off duty'
        WHEN 'dailyonduty'               THEN 'Daily on duty'
        WHEN 'wellserviceoffdutyperiods' THEN 'Well service off-duty periods'
        WHEN 'wellserviceswitch'         THEN 'Well service switch'
        WHEN 'workshiftdriving'          THEN 'Shift driving'
        WHEN 'workshiftelapsed'          THEN 'Shift elapsed'
        WHEN 'workshiftonduty'           THEN 'Shift on duty'
        WHEN 'workshiftrestbreak'        THEN 'Rest break'
        WHEN 'workshiftondutywarning'    THEN 'Shift on duty (warning)'
        WHEN 'cycleondutywarning'        THEN 'Cycle on duty (warning)'
        ELSE ISNULL(V.ViolationType, 'Unknown') END AS varchar(40)) AS ViolationLabel,
    CAST(CASE WHEN LOWER(V.ViolationType) LIKE '%warning' THEN 1 ELSE 0 END AS bit) AS IsWarning,
    V.StartLocal, V.EndLocal,
    CAST(CASE WHEN V.EndUTC IS NULL THEN 1 ELSE 0 END AS bit) AS IsOpen,
    V.DrivingTimeSec, dbo.fn_PSHoursMinutes(V.DrivingTimeSec) AS DrivingTime,
    V.RangeCount,
    V.DriverUsername, V.DriverFirstName, V.DriverLastName,
    V.LastEventType, V.LastEventTimeUTC, V.UpdatedAt
FROM dbo.PSViolation AS V;
GO
