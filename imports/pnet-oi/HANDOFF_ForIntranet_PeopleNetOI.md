# Handoff to the Intranet chat: PeopleNet truck data (PerformX, dispatch events, alarms) (2026-11-17)

PeopleNet's Open Interface is now loaded into **CnySQL1, database DBA**, every 15 minutes by a loader on the Debian
server (**Task 30**). SELECT on every table and view below is granted to `report_ro` and `reporting_svc`.

| Data | From | Start here |
|---|---|---|
| **PerformX**: engine / driving figures per truck per report period | 2026-10-31 (all PeopleNet held) | `dbo.vPNetPerformX` |
| **Dispatch events**: trip start / end, approaching / arrived / departed at each stop, late | 2026-11-17 | `dbo.vPNetStopVisit`, `dbo.vPNetDispatchEvent` |
| **Alarms**: battery, ignition, sudden start / stop, speed, fuel drop, DPF, DEF ... | 2026-11-17 (no history) | `dbo.vPNetAlarm` |

**Times:** every view shows **Eastern local time** first (PeopleNet sends GMT; the GMT copy is in the `...UTC` columns).

**Linking to our data:**
- `VehicleNumber` / `Tractor` is the unit number (2352, 875): joins to `OrderLegs.[Tractor]`.
- PerformX `DriverID` is the TMW driver ID (FOURAY, MORJEF): joins to `OrderLegs.[Driver ID]`, SpeedGauge `TMWDriverID`.
- Dispatch events: `LegNumber` = `OrderLegs.[Leg Number]`, `StopNumber` = `OrderStops.[Stop Number]` /
  `OrderTrailerEvents.[Stop Number]`, and `[Order Number]` = `OrdersReporting.[Order Number]` (all checked: 39 of 39
  stops on the right leg).

**Not yet:** PerformX is expected to replace the truck CSV import (Task 15, `dbo.PNetTruckData`, the Truck Trip
Summary page). Leave that page on `PNetTruckData` for now: the two are being compared until about Nov 24, then a
`PNetTruckData`-shaped view will be handed over.

## dbo.vPNetPerformX: one row per truck per report period
A period runs from one report to the next (a few minutes to an hour; a new one starts at engine on / off). Periods
follow on from each other, so sum them for a day or a trip.

`VehicleNumber, StartTime, EndTime` (Eastern)`, StartTimeUTC, EndTimeUTC, VIN, DriverID, DriverName,`
- Distance: `OdometerStartMiles, OdometerEndMiles, Miles, Km, OdometerWentDown` (1 = suspect period, PeopleNet's advice: leave it out of totals)
- Fuel: `FuelGallons, FuelLitres, MPG, IdleFuelGallons, PTOFuelGallons, CruiseFuelGallons, TopGearFuelGallons`
- Time (hours): `EngineHours, MovingHours, IdleHours, LongIdleHours, ShortIdleHours, PTOHours, CruiseHours, TopGearHours`;
  counts `LongIdleCount, ShortIdleCount, CruiseEvents`
- Speed / RPM (seconds): `OverSpeedSec` (above 65 mph), `OverSpeedLowThrottleSec, OverSpeedHighThrottleSec`
  (coasting vs on the throttle), `ExcessSpeedSec` (above 70 mph), `OverRpmSec`
- Driving: `CruiseMiles, TopGear, TopGearMiles, SeatBeltSec, BrakeApplications, JakeBrakeCount, HeadlightSec,
  EngineLoadIdlePct, EngineLoadMovingPct, SpeedGovernorMph`
- Levels at the end of the period (%): `FuelLevel1Pct, FuelLevel2Pct, DEFLevelPct`
- `ParticulateFilterStatus` (code) / `ParticulateFilter` (Unknown, Not needed, Requested, Warning, Stop level)
- `TotalEngineHours` (lifetime), `DeviceSerial, PacketID, LoadedAt`

Notes:
- NULL = the truck didn't send that value. Some trucks send no fuel used (`FuelGallons` 0): don't show MPG for them.
- Thresholds per truck (65 / 70 mph, RPM, idle) are in `dbo.PNetPerformXParams`; code meanings in `dbo.PNetPerformXField`.
- `MPG` per period is noisy on short periods: compute it over a day as `SUM(Miles) / SUM(FuelGallons)`.

## dbo.vPNetStopVisit: one row per TMW stop the truck reported on
`Stop Number, Leg Number, Order Number, Tractor, PN Dispatch ID, PN Stop Seq, Stop Source` (OrderStops /
TrailerEvents / blank)`, Stop Type` (PUP / DRP, or Hook / Drop)`, Event, Company ID, Company, Appt Earliest,
Appt Latest,`
`PN Approaching, PN Arrived, PN Departed` (from the truck)`, PN Arrived How, PN Departed How, PN Arrived Late,
PN Departed Late, PN Minutes On Site, PN Minutes Late` (arrival - latest appointment; negative = early)`,`
`TMW Stop Status, TMW Arrival, TMW Departure, TMW Minutes Late, TMW Minutes On Site,`
`Arrival Diff Min, Departure Diff Min` (TMW time - truck time)`, PN Lat, PN Long`.
- **How:** `manual` = driver pressed it; `required-guf-confirmed` = driver confirmed PeopleNet's prompt; `no-guf`,
  `inferred`, `timed` = automatic (geofence, or implied by the next event). Show automatic ones as such.
- `Stop Source` blank = a stop that's neither a pickup / delivery nor a hook / drop, or on an order outside
  OrdersReporting.
- Only trips sent to the truck through PeopleNet Automated Workflow have events; GPS stop matching
  (`OrderGpsStops`) still covers everything else.

## dbo.vPNetDispatchEvent: every event, one row each
`DispatchEventID, EventTimeLocal, VehicleNumber, EventType` (trip-start, trip-end, approaching- / arrived- /
departed-occurred, ...-late)`, EventReason, IsLate, DispatchID, StopID, LegNumber, StopNumber, Order Number,
Move Number, Latitude, Longitude, OdometerMiles, PXFuelGallons, ECMMiles, EventTimeUTC, DispatchUserData,
StopUserData, PacketID, LoadedAt`. For a trip timeline on the order page.

## dbo.vPNetAlarm: one row per alarm
`AlarmID, AlarmTypeID, AlarmType, VehicleNumber, AlarmTimeLocal, AlarmTimeUTC, Location` (PeopleNet text, e.g.
"3.1 mi. E of ...")`, Latitude, Longitude, DriverID, GPSQuality` (0 none - 3 excellent)`, OdometerMiles,
SettingType, Threshold, ThresholdUnit, DelaySec, ResetMiles, FuelPctAtOff, FuelPctAtOn, FuelDropTriggerPct,
FuelDropPct, Settings, PacketID, LoadedAt`.
- Types and what sets them off: `dbo.PNetAlarmType`. Only alarms switched on in PFM > Settings arrive.
- **Fuel Tank 1 / 2 Level** (types 16, 17): fuel dropped while the ignition was off. `FuelPctAtOff` -> `FuelPctAtOn`,
  `FuelDropPct` = the drop: worth a highlighted list (possible theft or a leak).
- `DriverID`, `GPSQuality`, `OdometerMiles` only on types 16 and up.
- Location is the next GPS point unless the alarm is set "urgent" in PFM.

## dbo.vPNetFuelFill: fuel fill-ups (from the PerformX tank level)
PeopleNet has no fill-up alarm, so fill-ups are found from the tank level: one row per rise of 10 points or more
between one PerformX period and the next.
`VehicleNumber, LevelBeforeAt, LevelAfterAt, FillDate, LevelBeforePct, LevelAfterPct, RisePct, TankLitres, EstLitres,
OdometerMiles, DriverID, DriverName, CardPurchases, CardLitres, CardCost, CardLocation, CardDate, CardMatched, WasLow`.
- Card columns: the fuel card purchases (`dbo.FuelDetail`) for that unit the same day or the day before.
  `CardMatched` = 0 means no card purchase found. FuelDetail is imported monthly, so the current month shows 0 until
  its file is in: only flag unmatched fills for months that are loaded.
- `EstLitres` only when the truck's tank size is in `dbo.PNetTruckTank` (empty until someone fills it in).
- Most real fills end at 95-99 %. Rises of 10-20 points can be gauge movement: show `RisePct` and let the page
  filter (e.g. 20 or more).
- `WasLow` = 1 when the tank was at 25 % or less before the fill.
- From the sample: about one fill-up per truck every 8 days.

## Lookup tables
- `dbo.PNetAlarmType`: `AlarmTypeID, AlarmType, TriggeredWhen`.
- `dbo.PNetDispatchEventType`: `EventType, EventName` (Trip start, Approaching, Arrived (late) ...)`, StopAction,
  IsLate, SortOrder, Description`. Join on `EventType` for display names and ordering.
- `dbo.PNetDispatchEventReason`: `EventReason, ReasonName` (Driver, Driver confirmed prompt, Automatic, Inferred ...)`,
  IsAutomatic, Description`. Join on `EventReason` / `[PN Arrived How]` / `[PN Departed How]`.

## dbo.vPNetOIFeedStatus: is the data current?
`Feed` (performx, dispatch_events, alarms)`, LastPacketID, ExpectedEveryMin, LastAttemptAt, LastSuccessAt,
LastPackets, LastStatus, LastMessage, MinutesSinceSuccess, IsStale, PacketsStored, LastPacketAt`. Use `IsStale` for a
"data is stale" note. Ignore the `_daily` row.

## Example queries
```sql
-- a truck's day: miles, fuel, idle, over-speed
SELECT CAST(StartTime AS date) AS [Day], VehicleNumber,
       SUM(CASE WHEN OdometerWentDown = 0 THEN Miles END) AS Miles,
       SUM(FuelGallons) AS Gallons,
       CAST(SUM(CASE WHEN OdometerWentDown = 0 THEN Miles END) / NULLIF(SUM(FuelGallons), 0) AS decimal(6,2)) AS MPG,
       SUM(IdleHours) AS IdleHours, SUM(OverSpeedSec) / 60 AS OverSpeedMin, MAX(DriverName) AS Driver
FROM dbo.vPNetPerformX
WHERE StartTime >= DATEADD(day, -7, CAST(GETDATE() AS date))
GROUP BY CAST(StartTime AS date), VehicleNumber
ORDER BY [Day] DESC, VehicleNumber;

-- an order's stops: truck times against the appointment and TMW
SELECT [Stop Type], Company, [Appt Latest], [PN Arrived], [PN Arrived How], [PN Departed],
       [PN Minutes Late], [PN Minutes On Site], [TMW Arrival], [Arrival Diff Min]
FROM dbo.vPNetStopVisit
WHERE [Order Number] = '793755'
ORDER BY ISNULL([PN Arrived], [PN Departed]);

-- fuel drops with the ignition off, last 30 days
SELECT AlarmTimeLocal, VehicleNumber, AlarmType, FuelPctAtOff, FuelPctAtOn, FuelDropPct, Location, DriverID
FROM dbo.vPNetAlarm
WHERE AlarmTypeID IN (16, 17) AND AlarmTimeLocal >= DATEADD(day, -30, GETDATE())
ORDER BY FuelDropPct DESC;
```

## Suggested pages
1. **Truck day / week:** miles, fuel, MPG, idle %, PTO, over-speed minutes per truck, with the driver; drill into
   the periods. (Becomes the Truck Trip Summary replacement once Task 15 is retired.)
2. **Order page, Stops tab:** add PN Arrived / Departed, how they were recorded and PN Minutes Late beside TMW's times;
   flag `Arrival Diff Min` beyond +/- 30 min.
3. **Alarms and fuel:** latest alarms with filters for type, unit and date; map pins; the fuel-drop list on top;
   fill-ups with no card purchase (`CardMatched` = 0, loaded months only).
4. **Driver page:** idle %, over-speed minutes and Jake brake count from PerformX (by `DriverID`), next to SpeedGauge.
5. **Maintenance view:** latest `ParticulateFilter`, `DEFLevelPct`, `FuelLevel1Pct` and `TotalEngineHours` per truck
   (the newest period per `VehicleNumber`).

## Notes
- **Raw tables** if needed: `PNetPerformX` (PeopleNet's codes as columns, GMT key), `PNetDispatchEvent`, `PNetAlarm`,
  `PNetOIRawPacket` (every packet as received; parsed ones kept 3 days).
- **Run status:** `SELECT * FROM dbo.TaskHeader WHERE taskNumber = 30`, and `dbo.TaskExecutionLog WHERE TaskNumber = 30`
  (warnings, errors, and a daily summary).
- **Refresh:** every 15 minutes; PeopleNet allows one call a minute, so a period or event shows up 1 to 20 minutes
  after it happens.
- **Payroll data:** none. Driver names and behaviour, so keep it behind the same login as the other driver pages.
