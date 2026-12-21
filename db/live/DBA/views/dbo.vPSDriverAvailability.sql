CREATE VIEW dbo.vPSDriverAvailability
AS
SELECT
    A.DriverUsername, A.DriverFirstName, A.DriverLastName,
    A.LastStatus,
    CAST(CASE A.LastStatus WHEN 'On' THEN 'On duty' WHEN 'Off' THEN 'Off duty'
                           WHEN 'SleeperBerth' THEN 'Sleeper berth' ELSE A.LastStatus END AS varchar(20)) AS LastStatusLabel,
    A.LastStatusAtLocal, A.VehicleID, A.RuleSetName,
    -- the tightest limit on driving right now: what dispatch plans with
    A.OverallDrivingSec,                                dbo.fn_PSHoursMinutes(A.OverallDrivingSec)    AS DrivingLeft,
    A.ShiftDrivingSec,                                  dbo.fn_PSHoursMinutes(A.ShiftDrivingSec)      AS ShiftDrivingLeft,
    A.ShiftOnDutySec,                                   dbo.fn_PSHoursMinutes(A.ShiftOnDutySec)       AS ShiftOnDutyLeft,
    A.ShiftElapsedSec,                                  dbo.fn_PSHoursMinutes(A.ShiftElapsedSec)      AS ShiftElapsedLeft,
    A.ShiftBeforeBreakSec,                              dbo.fn_PSHoursMinutes(A.ShiftBeforeBreakSec)  AS BeforeBreakLeft,
    A.DailyDrivingSec,                                  dbo.fn_PSHoursMinutes(A.DailyDrivingSec)      AS DayDrivingLeft,
    A.DailyOnDutySec,                                   dbo.fn_PSHoursMinutes(A.DailyOnDutySec)       AS DayOnDutyLeft,
    A.CycleOnDutySec,                                   dbo.fn_PSHoursMinutes(A.CycleOnDutySec)       AS CycleOnDutyLeft,
    A.NextStopAtLocal, A.ShiftResetAtLocal, A.CycleLastResetAtLocal, A.CycleNextResetAtLocal,
    A.CalculatedAtLocal,
    DATEDIFF(minute, A.CalculatedAtUTC, SYSUTCDATETIME()) AS MinutesSinceCalculated,
    -- today's totals (local log day)
    D.DrivingSec AS TodayDrivingSec,  dbo.fn_PSHoursMinutes(D.DrivingSec) AS TodayDriving,
    D.OnDutySec  AS TodayOnDutySec,   dbo.fn_PSHoursMinutes(D.OnDutySec)  AS TodayOnDuty,
    -- open (not deleted, not ended) violations
    (SELECT COUNT(*) FROM dbo.PSViolation V
     WHERE V.DriverUsername = A.DriverUsername AND V.Deleted = 0 AND V.EndUTC IS NULL) AS OpenViolations
FROM dbo.PSDriverAvailability AS A
LEFT JOIN dbo.PSDriverDailyTime AS D
       ON D.DriverUsername = A.DriverUsername AND D.LogDate = CAST(A.CalculatedAtLocal AS date);
GO
