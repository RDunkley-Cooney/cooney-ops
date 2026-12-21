# Handoff to Intranet chat: Platform Science duty status and logins (2026-11-03)

Two new Platform Science streams, loaded by the same service as the inspections (Task 19, about a minute behind
real time). Everything is on **CnySQL1, database DBA**, readable by `report_ro` / `reporting_svc`.

**Not live yet:** Platform Science still has to switch these streams on. Until then the tables are empty, so a
page should show "No data yet" rather than an error.

- **Duty status:** the driver's ELD log. Each change between On duty / Off duty / Sleeper berth / Driving,
  personal conveyance and yard move markers, hourly positions while driving, and notes on the log.
- **Logins:** a driver logging in to or out of a truck's tablet.

All times have a `...UTC` and a `...Local` (Toronto) column; show the Local one. Driver usernames use the same
LLLFFF form as TMW driver IDs (`DEOKAR` = Karamjit Deol).

## Report from these views

### dbo.vPSDriverLog: the current driver log, one row per status change
Deleted, inactive and edited-away changes are already removed.

| Column | Notes |
|---|---|
| DriverUsername, DriverFirstName, DriverLastName | |
| RecordKind | `Status` (a duty status) or `PcYm` (personal conveyance / yard move marker) |
| Status | `On`, `Off`, `SleeperBerth`, `Driving` |
| StatusLabel | ready to show: On duty / Off duty / Sleeper berth / Driving / Personal conveyance / Yard move / PC / YM cleared |
| EffectiveAtLocal | when the status started |
| EndAtLocal | when it ended (the next status change). NULL = it's the current status |
| DurationMinutes | to the end, or to now for the current status (Status rows only) |
| LogDate | the log day it belongs to |
| PowerUnit | truck number as on the tablet (`2366`, the `VehicleAssetInfo` form) |
| OdometerMiles | miles, NULL when unknown |
| City, StateCode, Latitude, Longitude, LocationType | nearest city of 5,000+; StateCode like `CA-ON`; LocationType `Gps` / `Manual` |
| AnnotationCount | number of notes on this change, from `PSDutyAnnotation` (`ParentChangeID = ChangeID`) |
| IsEdit | 1 = this change replaced an earlier one (edited on the log) |
| ChangeID | join key for annotations |

### dbo.vPSDriverStatusNow: one row per driver
`DriverUsername`, names, `Status`, `StatusLabel`, `SinceLocal`, `MinutesInStatus`, `PowerUnit`, `City`,
`StateCode`, `Latitude`, `Longitude`.

### dbo.vPSUnitDriverNow: one row per truck
| Column | Notes |
|---|---|
| PowerUnit | truck number as on the tablet |
| LoggedIn | 1 = the latest event is a Login (someone is in it now); 0 = last event was a Logout |
| DriverUsername, DriverFirstName, DriverLastName | who is logged in, or who logged out last |
| LastEvent, LastEventLocal | `Login` / `Logout`, and when |
| City, StateCode, OdometerMiles | at that login or logout |

## Raw tables (for detail pages only)
- **`dbo.PSDutyStatus`:** every event as received, including deletes (`Action = 'Delete'`), inactive records and
  hourly positions (`RecordKind = 'Intermediate'`, good for a breadcrumb map).
- **`dbo.PSDutyAnnotation`:** notes. `Text`, `OriginatorFirstName` / `LastName`, `OriginatorUserType`
  (`Driver` / `Backoffice`), `CreatedAtLocal`; `ParentChangeID` → `vPSDriverLog.ChangeID`.
- **`dbo.PSLogin`:** every login event. `EventType` is `LoginInitiated`, `Login` or `Logout`. LoginInitiated is the
  driver starting to log in; Login is when it went through.

## Suggested pages
1. **Drivers now:** `vPSDriverStatusNow`, with a coloured pill per status (Driving green, On duty blue, Sleeper
   berth purple, Off duty grey), "since 06:42 (3 h 10 m)", truck and city.
2. **Driver log:** pick a driver and a day. List `vPSDriverLog` rows for that `LogDate` (status, start, end,
   duration, city, truck) with a 24-hour bar like the paper log. Show notes under their row.
3. **Trucks:** `vPSUnitDriverNow`: who is in each truck, or "Empty since …".
4. **Unit history link:** from the inspection pages, join `PSInspection.EquipmentID` = `PowerUnit` to show who was
   logged in at the time.

## Queries

```sql
-- One driver's log for a day
SELECT StatusLabel, EffectiveAtLocal, EndAtLocal, DurationMinutes, PowerUnit, City, StateCode, AnnotationCount, ChangeID
FROM dbo.vPSDriverLog
WHERE DriverUsername = @Driver AND LogDate = @Day
ORDER BY EffectiveAtLocal;

-- Hours per status for a driver and day
SELECT StatusLabel, SUM(DurationMinutes) / 60.0 AS Hours
FROM dbo.vPSDriverLog
WHERE DriverUsername = @Driver AND LogDate = @Day AND RecordKind = 'Status'
GROUP BY StatusLabel;

-- Notes on a change
SELECT CreatedAtLocal, [Text], OriginatorFirstName, OriginatorLastName, OriginatorUserType
FROM dbo.PSDutyAnnotation WHERE ParentChangeID = @ChangeID ORDER BY CreatedAtLocal;

-- Who was logged in to a truck at a given time
SELECT TOP 1 EventType, DriverUsername, DriverFirstName, DriverLastName, EffectiveAtLocal
FROM dbo.PSLogin
WHERE PowerUnit = @Unit AND EventType IN ('Login', 'Logout') AND EffectiveAtLocal <= @At
ORDER BY EffectiveAtLocal DESC;     -- Login = that driver was in it; Logout = nobody
```

## Notes
- **This is not an official HOS record.** It's the ELD feed for display. Hours-of-service compliance stays in
  Platform Science.
- **Freshness:** the same Task 19 status covers these streams (stale rule unchanged: `LastChecked` older than 45 min).
- **Test logins** (`ELD TEST`, units `Instinct` / `test`): leave them out, as on the inspection pages.
