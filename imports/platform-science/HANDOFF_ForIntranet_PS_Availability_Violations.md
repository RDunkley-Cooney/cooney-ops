# Handoff to Intranet chat: Platform Science hours available and violations (2026-11-04)

Two more Platform Science streams, loaded by the same service (Task 19, about a minute behind). On **CnySQL1, DBA**,
readable by `report_ro` / `reporting_svc`. **Empty until Platform Science switches them on**: show "No data yet".

- **Availability:** how much driving / on-duty time each driver has left under hours-of-service rules, refreshed
  every 15 minutes and on every duty status change. For dispatch planning.
- **Violations:** hours-of-service violations, actual and *probable* (Platform Science's estimate while a tablet is
  out of coverage; it's deleted, or replaced by an actual one, once the real data arrives).

Times: `...Local` columns are Toronto time; show those. Durations come as seconds (`...Sec`) and, in the views,
ready-made `h:mm` text. Driver usernames are the TMW driver IDs (LLLFFF).

**Not an official HOS record:** this is for planning and follow-up; compliance stays in Platform Science.

## dbo.vPSDriverAvailability: one row per driver (report from this)

| Column | Notes |
|---|---|
| DriverUsername, DriverFirstName, DriverLastName | |
| LastStatus / LastStatusLabel, LastStatusAtLocal | current duty status and since when |
| VehicleID | truck in that status (bare number, e.g. `2001`) |
| RuleSetName | e.g. "Canada south of 60N cycle 1" |
| **DrivingLeft** (`OverallDrivingSec`) | **the number to plan with**: driving left before any limit is reached |
| ShiftDrivingLeft, ShiftOnDutyLeft, ShiftElapsedLeft | what's left in the work shift |
| BeforeBreakLeft | on-duty time left before a 30-min break is needed (NULL when the ruleset has none) |
| DayDrivingLeft, DayOnDutyLeft | left in the 24-h log day (NULL when the ruleset has no daily limit) |
| CycleOnDutyLeft | left in the cycle (can be days: shown as hours, e.g. `77:08`) |
| NextStopAtLocal | must stop driving by this time |
| ShiftResetAtLocal, CycleLastResetAtLocal, CycleNextResetAtLocal | |
| TodayDriving, TodayOnDuty | today's totals so far (on duty excludes driving) |
| OpenViolations | violations not deleted and not ended |
| CalculatedAtLocal, MinutesSinceCalculated | freshness: Platform Science stops sending after 72 h off duty, so an old time with "Off duty" is normal |

Every `...Left` text column has a matching `...Sec` number for sorting and colour rules.

**Suggested display ("Hours available" page):** one row per driver, sorted by `OverallDrivingSec`. Status pill,
truck, `DrivingLeft` large, then shift / break / cycle smaller, `NextStopAtLocal`. Colour `DrivingLeft`: red under
1 h, amber under 2 h. Grey the row out when `MinutesSinceCalculated` > 60 and status is Off duty.

## dbo.vPSViolation: one row per violation

| Column | Notes |
|---|---|
| ViolationLabel | ready to show, e.g. Shift driving, Rest break, Cycle on duty |
| IsWarning | 1 = a warning type (approaching a limit), not a violation yet |
| IsProbable | 1 = estimate while the tablet was out of coverage. Show it as "Probable" (dashed / light) |
| Deleted | 1 = Platform Science withdrew it. **Leave these out** (`WHERE Deleted = 0`) |
| StartLocal, EndLocal, IsOpen | IsOpen = 1 when it hasn't ended |
| DrivingTime (`DrivingTimeSec`) | driving done while in violation |
| DriverUsername, DriverFirstName, DriverLastName | |

Ranges of a violation: `dbo.PSViolationRange` (`ViolationID` + `IsProbable`, `StartLocal`, `EndLocal`, `DurationSec`).
Event history: `dbo.PSViolationEvent`.

## Other tables
- `dbo.PSDriverDailyTime`: per driver per log day, `DrivingSec`, `OnDutySec` (excludes driving), `OffDutySec`,
  `SleeperBerthSec`. Good for a weekly hours grid.
- `dbo.PSDriverAvailabilityRuleSet`: every ruleset a driver has (e.g. Canada and US), with `IsActive`.

## Queries

```sql
-- Hours available board
SELECT DriverFirstName + ' ' + DriverLastName AS Driver, LastStatusLabel, LastStatusAtLocal, VehicleID,
       DrivingLeft, OverallDrivingSec, ShiftOnDutyLeft, BeforeBreakLeft, CycleOnDutyLeft, NextStopAtLocal,
       TodayDriving, OpenViolations, CalculatedAtLocal
FROM dbo.vPSDriverAvailability
ORDER BY CASE WHEN LastStatus IN ('Driving', 'On') THEN 0 ELSE 1 END, OverallDrivingSec;

-- Violations in the last 30 days
SELECT StartLocal, EndLocal, DriverFirstName + ' ' + DriverLastName AS Driver, ViolationLabel,
       IsProbable, IsWarning, IsOpen, DrivingTime
FROM dbo.vPSViolation
WHERE Deleted = 0 AND StartLocal >= DATEADD(day, -30, GETDATE())
ORDER BY StartLocal DESC;

-- A driver's week of hours
SELECT LogDate, dbo.fn_PSHoursMinutes(DrivingSec) AS Driving, dbo.fn_PSHoursMinutes(OnDutySec) AS OnDuty,
       dbo.fn_PSHoursMinutes(OffDutySec) AS OffDuty, dbo.fn_PSHoursMinutes(SleeperBerthSec) AS Sleeper
FROM dbo.PSDriverDailyTime
WHERE DriverUsername = @Driver AND LogDate >= DATEADD(day, -6, CAST(GETDATE() AS date))
ORDER BY LogDate;
```

**Links:** these join to the driver log pages on `DriverUsername` (vPSDriverLog, vPSDriverStatusNow), and to trucks on
`VehicleID` = `PowerUnit` / `PSInspection.EquipmentID`.
