# Handoff to Intranet chat: one-minute GPS breadcrumbs, and one GPS view (2026-11-04)

Platform Science now sends a GPS point every minute for each powered truck (loaded by Task 19, about a minute
behind). PeopleNet's GPS CSV import (`dbo.PNetGPSData`, every 5-30 minutes) keeps running alongside it for now.
On **CnySQL1, DBA**, readable by `report_ro` / `reporting_svc`. **Empty until Platform Science switches it on.**

## What to change: read GPS from dbo.vGPSPosition, not dbo.PNetGPSData
**Every page that reads `dbo.PNetGPSData` should switch to `dbo.vGPSPosition`.** It has the same column names, so
in most queries only the table name changes. It returns:
- **Breadcrumbs** (`Source = 'PS'`) wherever a truck has them;
- **PeopleNet** (`Source = 'PNet'`) everywhere else: earlier days, and hours before the breadcrumbs started.
  A PeopleNet point is left out when breadcrumbs already cover that truck at that time, so points aren't doubled.

| Column | Notes |
|---|---|
| Source | `PS` (Platform Science breadcrumb) or `PNet` (PeopleNet CSV) |
| RecordID | the row's id in its own table (with Source, unique) |
| VehicleNumber | bare unit number (`160`, `2001`) |
| DriverIDAlpha | driver ID (LLLFFF, = TMW / PeopleNet / ELD username) |
| DriverName | PNet: as exported. PS: from the availability feed (blank until that's live) |
| GPSDateTime, GPSDate | local time. PS to the second, PNet to the minute |
| GPSSpeed, ECMSpeed | mph |
| GPSOdometer, ECMOdometer | miles |
| Heading | North / Northeast / ... (PS degrees converted to the same words) |
| Ignition | `On` / `Off` |
| GPSQuality | PNet only (blank for PS) |
| Location | PNet only: "Toronto Yard (Yard)", "North York, ON; 1117 Finch Avenue West". **Blank for PS**: breadcrumbs carry no place name. Show lat / long, or "-" |
| Latitude, Longitude | decimal(10,7) |
| DutyStatus | PS only: the first driver's On / Off / SleeperBerth / Driving |
| TrailerNumber, Trailer2Number | PS only, as sent (bare, e.g. `479`) |
| ECMFuelGallons | PS only, as sent |

**Always filter** on a vehicle or a driver and a time range (`GPSDateTime`): the view is large.

```sql
-- One truck's day
SELECT Source, GPSDateTime, GPSSpeed, Ignition, Heading, Location, Latitude, Longitude, DriverIDAlpha, TrailerNumber
FROM dbo.vGPSPosition
WHERE VehicleNumber = @Unit AND GPSDateTime >= @Day AND GPSDateTime < DATEADD(day, 1, @Day)
ORDER BY GPSDateTime;

-- Latest breadcrumb per truck (trucks with breadcrumbs in the last 2 days)
SELECT V.VehicleNumber, X.PositionLocal, X.Latitude, X.Longitude, X.GPSSpeed, X.Ignition,
       X.DriverIDAlpha, X.DutyStatus, X.TrailerNumber
FROM (SELECT DISTINCT VehicleNumber FROM dbo.PSVehiclePositionDay
      WHERE PositionDate >= DATEADD(day, -1, CAST(GETDATE() AS date))) AS V
CROSS APPLY (SELECT TOP 1 P.* FROM dbo.PSVehiclePosition AS P
             WHERE P.VehicleNumber = V.VehicleNumber
             ORDER BY P.PositionLocal DESC) AS X;
```

## Things that look different
- **Many more points:** one a minute while the truck is on or moving (parked trucks: one every 15 minutes). Maps
  should draw a line and only mark stops, or sample.
- **Gaps:** points are only sent with a cell connection; a gap means no coverage or the gateway off.
- **Service driver pages** (`vServiceDriverShiftCheck`, `vServiceDriverShiftGPS`) already read the new view:
  - `vServiceDriverShiftCheck.[GPS Source]`: PS, PNet or PNet+PS. GPS times are to the minute on PS days
    (they were +/- 10 min on PeopleNet).
  - `vServiceDriverShiftGPS` has new `[Source]`, `[Trailer]`, `[Duty Status]` columns; `[Location]` is blank on
    PS rows.

## Raw tables (detail only)
- `dbo.PSVehiclePosition`: the breadcrumbs (`PositionLocal`, `PositionUTC`, `DeviceSerial`, `HeadingDegrees`,
  `Ignition` bit, both drivers and trailers, `TotalIdle`).
- `dbo.PSVehiclePositionDay`: per truck per day: `FirstLocal`, `LastLocal`, `Received`, `Stored`. Good for a
  "breadcrumb coverage" check.
