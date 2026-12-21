# Handoff to the Intranet (Telematics) chat: Ontario 511 data (2026-11-09)

Reply to your Ontario 511 handoff: the data is built. Everything is on **CnySQL1, database DBA**. SELECT on every table,
view and function is granted to `report_ro` and `reporting_svc`.

## Answers to your questions
- **Job runner:** a Python loader on the Debian server, started every 5 minutes by a systemd timer. It follows the
  Platform Science consumer's pattern: the key is in `/etc/on511/env`, logging goes to Task 28.
  - Events load every 5 minutes, road conditions and alerts every 10, construction projects hourly.
  - Seasonal loads and cameras load daily; inspection stations, truck rest areas and service centres weekly.
- **History kept:** 3 years for events, road conditions and their history (purged nightly; one setting).
- **Polyline decoding:** the loader decodes it. Points are filled in every 1 km for events and every 2 km for road
  segments, so a position in the middle of a long closure still finds it. The raw polyline is kept too.

## Pages: use these

### dbo.vOntario511EventActive: events in the feed now whose planned end hasn't passed
- **Event:** `EventID, EventType` (roadwork / closures / accidentsAndIncidents)`, EventSubType, RoadwayName,
  DirectionOfTravel, Description, LanesAffected, IsFullClosure, Severity, Impact, Comment`.
- **Times (Eastern):** `StartAt, PlannedEndAt, LastUpdatedAt, ReportedAt`. `IsCurrent` = 1 once StartAt has passed.
  Planned roadwork that hasn't started shows 0.
- **Restrictions:** `RestrWidthFt, RestrHeightFt, RestrLengthFt, RestrWeightTons, RestrSpeedMph`.
- **Geometry:** `Latitude, Longitude, LatitudeSecondary, LongitudeSecondary, EncodedPolyline` (parts joined with `|`),
  `MinLat, MaxLat, MinLon, MaxLon, PointCount`.
- **Other:** `Organization, SourceId, FirstSeenAt, LastSeenAt`.

### Functions (inline, fast: they use the points index)
| Function | Returns |
|---|---|
| `dbo.fn_Ontario511EventsNear(@Lat, @Lon, @Km)` | `EventID, DistanceKm`: active events with any point within @Km |
| `dbo.fn_Ontario511EventsNearLine(@Lat1, @Lon1, @Lat2, @Lon2, @Km)` | `EventID, DistanceKm` (off the line), `AlongKm` (from position 1): active events within @Km of the straight line truck → delivery |
| `dbo.fn_Ontario511RoadConditionNear(@Lat, @Lon, @Km)` | `RoadConditionID, DistanceKm`: current road segments within @Km |

```sql
-- "HWY 401 EB, 2 lanes blocked, 18 km ahead": events within 2 km of the line truck -> delivery
SELECT A.RoadwayName, A.DirectionOfTravel, A.EventType, A.Description, A.LanesAffected, A.IsFullClosure,
       A.PlannedEndAt, N.AlongKm, N.DistanceKm
FROM dbo.fn_Ontario511EventsNearLine(?, ?, ?, ?, 2) N
JOIN dbo.vOntario511EventActive A ON A.EventID = N.EventID
ORDER BY N.AlongKm;

-- road condition where the truck is (nearest segment within 10 km)
SELECT TOP 1 R.RoadwayName, R.LocationDescription, R.Condition, R.Visibility, R.Drifting, R.LastUpdatedAt, N.DistanceKm
FROM dbo.fn_Ontario511RoadConditionNear(?, ?, 10) N
JOIN dbo.vOntario511RoadConditionNow R ON R.RoadConditionID = N.RoadConditionID
ORDER BY N.DistanceKm;
```
- **Accuracy:** distances are a flat-earth approximation, good to a few percent under ~200 km. The page can do its own
  final check if it needs one.
- **Direction:** the functions don't filter by direction; compare `DirectionOfTravel` with the truck's heading on the
  page if needed.
- **Performance:** pass the parameters as numbers (floats), not strings, so the points index is used.

### dbo.vOntario511RoadConditionNow: current road segments
`RoadConditionID, RoadwayName` (e.g. "401")`, LocationDescription` ("Hwy 62 to Hwy 37")`, Region, Condition`
(several joined with "; ", e.g. "Partly snow covered; Slippery")`, Visibility, Drifting, LastUpdatedAt, EncodedPolyline,
MinLat, MaxLat, MinLon, MaxLon, PointCount, FirstSeenAt, LastSeenAt`.

### dbo.vOntario511FeedStatus: one row per feed
`Feed` (event, roadconditions, seasonalloads, inspectionstations, truckrestareas)`, ExpectedEveryMin, LastAttemptAt,
LastSuccessAt, LastRows, LastStatus` (OK / WARNING / FAILED)`, LastMessage, MinutesSinceSuccess, IsStale` (1 = more than
3 intervals since the last success). Use it for "data is stale" notes.

### dbo.vOntario511AlertActive: province-wide 511 alerts in the feed now, end time not past
`AlertID, Message, Notes, StartAt, EndAt, LastUpdatedAt, Regions` (e.g. "Central, Eastern")`, HighImportance,
SendNotification, IsCurrent, FirstSeenAt, LastSeenAt`. Alerts have no position, only regions. A banner on the
telematics pages is the natural use.

### dbo.vOntario511ConstructionActive: construction projects in the feed now, planned end not past
`ProjectID, RoadwayName, DirectionOfTravel, Description` (has line breaks)`, LanesAffected, IsFullClosure, EventType,
Comment, StartAt, PlannedEndAt, LastUpdatedAt, ReportedAt, IsCurrent, Recurrence, RecurrenceSchedules`, plus the
geometry (`Latitude, Longitude, ...Secondary, EncodedPolyline, MinLat .. MaxLon, PointCount`)`, Organization, SourceId,
FirstSeenAt, LastSeenAt`.
- They overlap with roadwork in the events feed. Show them separately (longer-term projects) or de-duplicate on
  RoadwayName and position.
- `dbo.fn_Ontario511ConstructionNear(@Lat, @Lon, @Km)` returns `ProjectID, DistanceKm`.
- `dbo.fn_Ontario511ConstructionNearLine(@Lat1, @Lon1, @Lat2, @Lon2, @Km)` returns `ProjectID, DistanceKm, AlongKm`.
- Both work the same way as the event functions.

### dbo.vOntario511Camera: one row per camera view
`CameraID, Roadway, Direction, Location, Latitude, Longitude, SortOrder, Source, SourceId, ViewID, Url` (511on.ca
link)`, Status` (Enabled / Disabled)`, Description, LoadedAt`. Daily.
- `dbo.fn_Ontario511CamerasNear(@Lat, @Lon, @Km)` returns `CameraID, DistanceKm`, e.g. the cameras near an
  at-risk truck.
- **Before embedding images:** check whether the Url is an image or a page.

## History (looking back at what affected a delivery)
- **dbo.Ontario511Event:** every event ever seen, the current or last state.
  - Columns: `FirstSeenAt, LastSeenAt, ClearedAt` (NULL while it's in the feed).
  - Events seen around a past time: `FirstSeenAt <= @T AND ISNULL(ClearedAt, GETDATE()) >= @T`.
- **dbo.Ontario511EventHistory:** a row per event `New / Updated / Cleared / Reappeared`, with that moment's description,
  lanes, closure, severity, planned end, restrictions and position. `RecordedAt` is when we saw it.
- **dbo.Ontario511EventPoint:** `EventID, Seq, Latitude, Longitude`, also kept for cleared events, so the near functions'
  SQL can be reused against a past time.
- **dbo.Ontario511RoadCondition + dbo.Ontario511RoadConditionHistory:** a row per segment `New / Changed / Cleared /
  Reappeared` with `Condition, Visibility, Drifting`. A segment's condition at a past time is its latest history row
  before then.

## Reference lists (replaced on each load)
- **dbo.Ontario511SeasonalLoad:** `SegmentName, RouteDescription, Status, StatusDate, StatusDateText, Latitude, Longitude,
  LoadedAt`. Daily.
- **dbo.Ontario511InspectionStation:** `StationID, Name, Highway, Direction, Location, ContactInformation, Region,
  Latitude, Longitude`. No open / closed status in the feed. Weekly.
- **dbo.Ontario511TruckRestArea:** `Name, Roadway, Direction, Location, Type, Status, OpenHours, TruckParking, Lavatory,
  Accessible, FoodServices, Fuel, Region, Comments, Latitude, Longitude`. Weekly.

- **dbo.Ontario511ServiceCentre:** `ServiceCentreID` (can be negative)`, Name, Title, Roadway, CommercialParking` (text,
  a number of spaces)`, AccessVia, FoodServices, Amenities, FuelProvider, Website, Region, Latitude, Longitude, LoadedAt`.
  Weekly.
- **Alerts and construction projects:** cleared ones are kept (`ClearedAt`) for 3 years. No separate history table.

## Notes
- **Times:** 511 times (Unix in the feed) are stored as Eastern local time. Seen / cleared times are CnySQL1's clock.
- **Not loaded (by request):** Transit Hubs. Other 511 lists (carpool lots, ferries, roundabouts ...) are available if
  wanted.
- **Not yet confirmed against the live feed:** this is built to the 511 help pages. The first run will confirm the
  shapes; if a field turns out different, the Data chat fixes the loader and the columns stay the same.
- **Out of scope:** the HERE routing review.
