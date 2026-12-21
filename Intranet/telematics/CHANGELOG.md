# 2026-11-20: truck data moves to dbo.vTruckData (PerformX)
Truck Reports, the Combined Report and Fuel vs Telematics Compare now read `dbo.vTruckData` instead of `dbo.PNetTruckData`: the old CSV rows (before 2026-11-11, each covering 48 hours and overlapping) plus one PerformX row per truck per day from 2026-11-11. PerformX rows have no `id`, so records are keyed by unit + start; Truck Reports totals count only every other day's old rows; old rows use `MilesByOdometer`; the Combined driver-day rollup takes each driver's days from `dbo.vPNetPerformX.DriverID` from 2026-11-11; Truck Reports drivers come from `DriverIDs`.

# Telematics hub restructure — deploy notes

## What changed
`/telematics/` is now a hub/index page (matching the Operational Metrics
pattern) listing GPS Reports and Truck Reports as cards, instead of being
the GPS report itself.

## This is a MOVE, not just new files — old paths need to be removed
1. **Delete** the old `telematics/index.php` and `telematics/api/` on the
   server (the GPS report that used to live directly at `/telematics/`).
2. **Delete** the old top-level `truck/` folder (if you deployed last
   round's zip).
3. Copy this zip's contents in:
   - `index.php` → portal root (homepage - tile description updated, back
     to 3 tiles)
   - `telematics/index.php` → the new hub page
   - `telematics/gps/` (index.php + api/) → the GPS report, moved here from
     the old `telematics/` root
   - `telematics/truck/` (index.php + api/) → the Truck report, moved here
     from the old top-level `truck/`

## URLs after this change
- `/telematics/` → hub (GPS Reports / Truck Reports cards)
- `/telematics/gps/` → the GPS map + ping report (same page, same features,
  just moved)
- `/telematics/truck/` → the truck trip report

The homepage's Telematics tile already linked to `/telematics/`, so no
change was needed there beyond the description text - it now correctly
lands on the new hub instead of the old GPS report.

## What else changed
- Each report's "&larr;" back-link in its header now goes to the Telematics
  hub (`../`) instead of jumping straight to the site root, since there's
  now an intermediate hub page in the navigation path.
- No functional changes to either report - GPS and Truck behave exactly as
  before, just relocated. Their relative `api/data.php` calls still resolve
  correctly since the API folder moved together with its page.
- Fixed the relative `includes/functions.php` path in all four moved/new
  files to account for the extra folder depth.

## Visual note on the hub page
I don't have the actual CSS/markup of your existing "Operational Metrics"
page (I only saw the screenshot), so I built a close visual approximation -
same white rounded cards, colored icon squares, title/description/arrow
layout, cream background. If you'd like it pixel-matched, share that page's
source and I'll align it exactly.

## Update: Type filter added to Truck Reports (Unit + Type cross-filter)
Added a **Type** dropdown stacked below Unit in Asset Selection, populated
from distinct `VehicleType` values in the table (not hardcoded to Bunk/
Broker/Day Cab, so it'll pick up any future values automatically).

Same cross-filter pattern as GPS's Driver/Unit: picking a Unit narrows Type
to whatever that vehicle actually is, and picking a Type narrows Unit to
vehicles of that type. Both feed into the main trip filter and every
drill-down (group expand) the same way the existing Unit filter did.

## Update: trip rows show separate Date/Time columns, date matches header style
Start and End are now four columns instead of two: Start Date, Start Time,
End Date, End Time. The date columns use the same "Mon, Jan 6, 2026" format
as the By Day group headers, instead of the raw ISO date. Applies to the
flat "All Trips" table and every group's expanded trip-level detail.

Sorting is unchanged - clicking either the Date or Time column for Start (or
End) sorts by the full underlying datetime, since splitting the display
doesn't change what's actually being compared.

Left as-is: the group-summary rows' First Trip / Last Trip columns still
show combined date+time - that wasn't part of what was asked, and those are
aggregate reference points rather than individual trip records.

## Update: consistent decimal places across the whole table
Several columns weren't formatted to match their actual decimal(x,y) type:
- Fuel columns (Fuel, Moving/PTO/Short Idle/Long Idle Fuel) now show 3
  decimals, matching decimal(8,3) - previously showed 2.
- Percent columns (Moving %, Idle %, Over Speed %, Engine %, PTO %, Seat
  Belt %, Fuel Level %, etc.) now consistently show 2 decimals with a %
  sign - previously these had no formatting at all (raw DB value, whatever
  precision happened to be stored, no % sign).
- Time-in-minutes and count columns (Moving/Engine/Idle/PTO Time, Brake
  Applications) now show as clean whole numbers instead of raw unformatted
  values.
- Brake Applied / Mile now shows 2 decimals (matches decimal(5,2)) instead
  of inheriting the 1-decimal default used by Miles/Odometer/Km fields.

Distance (1 decimal) and Fuel Economy (2 decimals) were already correct and
unchanged. This applies everywhere columnCellValue is used - the flat "All
Trips" table and every group's expanded trip-level detail.

## Update: Date Selections back to 2 rows (both reports)
Recombined the preset buttons (Yesterday/This Week/This Month) and the
custom Start/End date range back into a single row, instead of two separate
rows stacked under the label. Date Selections is now label + one content
row = 2 rows total, matching Asset Selections/Unit Selection, instead of 3.
They'll still wrap onto two lines naturally on a narrow window if there
isn't room, same as any other control row.

## Rolled back: Date Selections one-row change
Reverted the previous round's change - Date Selections is back to presets
and the custom date range on two separate rows, as it was before.

## Update: sortable columns in drilled-into trip tables (Truck report)
Every column now sorts inside an expanded Unit/Day group's trip list -
previously these leaf tables were static, only the top-level flat table
could be sorted. Since the trips are already loaded once a group is
expanded, sorting happens entirely client-side (no refetch) - click a
header, it re-sorts that group's cached rows and re-renders instantly.

Each expanded group keeps its own independent sort state, so sorting one
unit's trips by Fuel doesn't affect another expanded group's sort order.
Sort state resets to default (Start Date, ascending) whenever filters
change, same lifecycle as the rest of the detail cache.

## New feature: 0-Mile Trips Show/Hide (Truck report)
Added a toggle next to Fuel Economy. "Hide" excludes any trip with exactly
0 recorded miles (`MilesCalculated <> 0`) - not just from the table, but
from every downstream calculation, since it's applied to the shared WHERE
clause that the stat bar, group summaries (By Unit/By Day averages/totals),
and every drill-down all build on. There's no separate "display-only"
filter path - excluding really means excluding everywhere.

Doesn't affect the Unit/Type dropdown population (those stay scoped to
date range + the other Asset Selection only, regardless of this toggle),
since which units/types exist in range is a different question from which
individual trips get counted.

## Update: This Year added to Date Selections (both reports)
Added a "This Year" preset button (Jan 1 of the current year through today)
alongside Yesterday/This Week/This Month, on both the GPS and Truck reports.

One thing worth watching: a full year is a much wider range than anything
these reports have been asked to cover before. The GPS report in particular
does per-vehicle window-function work (Start/Stop detection, breadcrumb
sampling) that scales with row count - if "This Year" feels slow with the
full fleet selected, narrowing to a Unit or Driver first will help, and it's
also the point where an index on (VehicleNumber, GPSDateTime) would start
to matter if you don't already have one.

## New feature: Driver(s)/Vehicle(s) columns + GPS Pings popout (Truck &
Driver Reports)
Neither dbo.PNetTruckData (one row per trip) nor dbo.PNetDriverData (one row
per driver per day) has a driver-to-vehicle link of its own - only
dbo.PNetGPSData's raw pings carry both a VehicleNumber AND a DriverIDAlpha
together. So both reports now resolve that link on the fly, per row, via a
SQL `OUTER APPLY` against PNetGPSData:

- **Truck Reports**: a new "Driver(s)" column on every trip row (flat table
  and every group drill-down's leaf trips) - the driver(s) whose GPS pings
  fall inside that trip's own StartDateTime-EndDateTime window on that
  vehicle. Comma-separated on purpose when more than one driver shows up
  (a mid-trip swap, or a bad/untagged driver ping) - nothing is collapsed
  down to a single "the" driver.
- **Driver Reports**: the mirror image - a new "Vehicle(s)" column on every
  driver-day scorecard row, the vehicle(s) that driver's GPS pings show
  across that whole ReportDate. Same reasoning, same comma-separated-if-more-
  than-one behavior.
- **GPS Pings button**: every trip row (Truck) and driver-day row (Driver)
  now has a "Pings" button that opens a popout with the actual raw
  dbo.PNetGPSData rows behind that Driver(s)/Vehicle(s) column - time,
  driver or vehicle, GPS/ECM speed, heading, ignition, location, odometer,
  and lat/lng - capped at 2,000 pings per popout (a truncation note shows if
  hit).

Both new columns are trip/day-level only, deliberately left out of every
group-summary row and the Unit/Type/Driver/Terminal lookup dropdowns - "who
drove this" is a per-trip (or per-day) fact, not something that aggregates
meaningfully across many trips, and adding it there would mean a much
heavier correlated query on rows that already get summed/averaged across
potentially thousands of trips. Both are also columns the Columns picker can
hide, same as everything else in Truck's picker (Driver Reports' Vehicle(s)
column joins the existing picker there too, its first "Summary" entry).

Not touched: Anomalies (Truck) still doesn't show Driver(s) - the backend
query resolves it (so it's available if wanted later) but the modal's own
render function wasn't wired up, to keep this round of changes scoped to
what was asked.

## Update: GPS Pings popout now shows a route map, not just a table
The Pings popout (Truck and Driver Reports both) now has a Leaflet map above
the ping table, plotting every ping in that trip's/driver-day's window as a
connected route line, same tile/marker styling as the GPS report's own map
(telematics/gps/index.php). Start is a green circle, End is red, everything
in between is amber; click any point for a popup with its time, speed, and
(Truck) driver or (Driver report) vehicle. The map auto-fits to the route's
bounds on every open. Pings with no Latitude/Longitude (a bad GPS fix) are
skipped on the map but still listed in the table below it, same as the GPS
report's own table-vs-map handling.

Both pages now load Leaflet from the same CDN the GPS report already uses -
no new dependency, just extended to two more pages.

## Fix: Driver Reports "Pings" popout stuck on Loading / map watermarked
Two separate bugs were behind this:

1. **Silent query failure on Driver Reports.** `mode=driver_pings` in
   `telematics/driver/api/data.php` reused the same named parameter (`:day`)
   twice in each of its two SQL statements
   (`GPSDateTime >= :day AND GPSDateTime < DATEADD(DAY, 1, :day)`). Some SQL
   Server PDO driver configurations don't support a named placeholder
   appearing more than once in one statement, and this failed silently - the
   frontend's error handling swallowed it without ever leaving the
   "Loading..." state. Fixed by computing the end of the day in PHP and
   binding two distinct parameters, `:dayStart`/`:dayEnd`, instead of one
   reused `:day`. (Truck Reports' equivalent trip-pings query was never
   affected - it doesn't touch a day boundary.)
2. **Map init could block the data fetch.** Both reports' "Pings" button
   handler called `ensurePingsMap()` before `fetchGpsPings()`; if map setup
   threw for any reason, the handler stopped and the data fetch never ran.
   Reordered both handlers to always fetch data first, and wrapped every
   map-related call (`ensurePingsMap()`, `invalidateSize()`,
   `renderPingsMap()`) in try/catch with `console.error` logging, so a map
   problem can never block the table from loading again.
3. **"API KEY REQUIRED" watermark on the map tiles.** The Pings map (Truck
   and Driver Reports) used CARTO's `light_all` basemap URL, which now
   requires an API key it doesn't have - tiles still loaded but rendered
   with a diagonal watermark. Switched both to OpenStreetMap's standard
   tile URL (`https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png`), the same
   key-free provider the GPS report already uses as its primary basemap. No
   visual difference otherwise - same style of map, no watermark.

## Update: Pings map now matches customer-summary/map's mapping supplier,
plus Basemap/View controls
Went a step further than the plain tile-URL swap above - the Pings popout
map (Truck and Driver Reports) now uses the exact same tile setup as the
Customer Summary map report (`customer-summary/map`, i.e. `index.html`) and
the GPS telematics report:
- **Fallback chain**: tries OpenStreetMap first, and if a tile fails to
  load, automatically falls back to CARTO's `light_all` basemap - not a
  single fixed provider.
- **Satellite**: a new "Basemap" control (Map/Satellite) in the popout's
  header, same as the other two reports - Satellite swaps in three stacked
  Esri/ArcGIS World Imagery layers (imagery + roads + place labels).

Also added a **View** control (Both/Map Only/Table Only) next to it, same
pattern as the Customer Summary map and GPS reports - lets the map take
over the popout for a closer look at the route, or collapse it away to
just the raw ping table. Both controls live in the popout's header next to
the close button, and both are per-page state (each report's popout
remembers its own Basemap/View choice across different trips/driver-days
opened in the same session, same as the main-page maps already do).

No new dependency - same Leaflet/Esri/CARTO/OSM providers already in use
elsewhere in the site, just brought in line with how the other two map
pages already offer this.

## Fix: Driver Reports' Vehicle(s) column always blank
Distance/Fuel Economy/Total Score etc. were all populating correctly on
driver-day rows, but the Vehicle(s) column (and the map/table inside the
Pings popout, once actually opened, DID have real data) - meaning the
day-group leaf rows' own query was running fine, just the derived
Vehicle(s) value itself was always empty. I don't have direct DB access to
confirm the exact cause, so `DRIVER_VEHICLE_APPLY` in
`telematics/driver/api/data.php` now carries two hardening fixes together,
either of which would explain it:

1. **Day boundary.** The query compared `GPSDateTime` straight against
   `PNetDriverData.ReportDate`. If `ReportDate` carries any non-midnight
   time component (e.g. a report-generation timestamp rather than a pure
   calendar date), that shifts the whole "which pings count as this day"
   window instead of spanning true midnight-to-midnight - the same class of
   bug already fixed once for the Pings popout itself (`:dayStart`/
   `:dayEnd`). Now explicitly floored with `DATEADD(DAY, DATEDIFF(DAY, 0,
   ReportDate), 0)` so both queries define "the day" identically.
2. **VehicleNumber type.** The column was concatenated directly
   (`', ' + g.VehicleNumber`). If it's a numeric column rather than text,
   SQL Server would try to convert the literal `', '` to that type instead
   of converting the number to text - which throws, but only on a row
   where the correlated subquery actually finds a match. With bug #1
   suppressing every match, that error would never have had a chance to
   surface, so it could easily have been happening silently alongside it.
   Now explicitly `CAST(...AS VARCHAR(50))`.

If the column is still blank after this, it points at something else - a
DriverIDAlpha mismatch between the two tables' data rather than either of
the above - and I'd want to see one specific example (which driver, which
day) to dig further.

## Fix: GPS report's Start/Stop detection missed short stops with only one
0-mph ping
Reported as "why isn't this 0-mph record showing as a Stop" - a vehicle had
a single ping at 0 mph (ignition still On) between two moving pings 7
minutes apart, and it wasn't flagged as a Stop/Start pair the way a longer
stop is.

Not a bug in the "what counts as stopped" rule (GPSSpeed = 0, regardless of
ignition, already made a ping "not moving" - that part was already exactly
what was asked for). The bug was in how long that stop was measured as
having lasted: the code compared the stopped run's OWN first ping to its
OWN last ping. The GPS unit polls far less often while stationary than
while moving (every ~30 min parked vs. every few min in motion in the
data), so a stop that's genuinely a few minutes long very often shows up as
exactly one 0-mph ping - and a run of one ping always spans zero seconds
measured against itself, so it could never clear the 3-minute qualifying
threshold no matter how long the vehicle actually sat still.

Fixed by measuring a stopped run's duration up to when the NEXT run
(movement resuming) actually starts, instead of its own first/last ping.
That reflects how long the vehicle was actually stopped, whether the GPS
unit logged one ping for it or a dozen. The 7-minute example above now
properly qualifies (crosses the 3-minute default) and shows as a Stop/Start
pair; a true momentary blip - speed reads 0 for one ping and the very next
ping (moments later) is already moving again - still correctly doesn't,
same as before. An ignition-off ping still always counts as a Stop
regardless of duration, unchanged.

This is in `telematics_trip_events_cte()` in `telematics/gps/api/data.php`,
which every Start/Stop-related mode (Trip Points: Start/Stop Only, map
markers, breadcrumbs) shares, so the fix applies everywhere that logic is
used, not just the ping table.

## Fix: Driver Reports' Pings popout hangs on "Loading..." for some rows
(and First Day/Last Day showing an ugly raw date)
Root cause, found once I noticed the popout's own title was showing a raw
"Sep  1 2026 12:00:00:AM"-looking string instead of a formatted date - the
same ugly format visible in the First Day/Last Day columns on screen. This
particular ODBC/FreeTDS driver setup doesn't stringify a SQL Server
DATETIME column as ISO 8601 - it comes back as something like
"Sep  1 2026 12:00:00:000AM" (note the colon, not a space, before AM/PM).
PHP's own `DateTime` constructor refuses to parse that at all, and the
frontend's date-formatting helper (which assumes an ISO-ish string) was
silently falling back to just displaying it raw rather than erroring
loudly. Worse, that same unparseable raw string was what got sent back to
the server as the popout's `day` parameter when a row's date happened to
come from `ReportDate` directly (every leaf/flat scorecard row) - and the
server-side validity check rejected it outright, returning `ok: false`,
which the frontend's error handling logs to the console and otherwise
leaves the popout stuck on "Loading..." forever with no visible error.

Not every row hit this - the "By Day" group's own day value comes from a
`CONVERT(..., 120)` SQL expression that's already clean ISO, so a Pings
click from some contexts happened to work while others (any row using
`ReportDate` straight, e.g. every "By Driver" leaf row, and the flat "All
Days" table) didn't - which is why one earlier test (Chase Cooney, a "By
Day" leaf row) worked fine while this one (Gagandeep Atwal, a "By Driver"
leaf row) didn't.

Fixed at the source rather than patched per-display: added
`driverrpt_normalize_date()` to `telematics/driver/api/data.php`, which
parses whatever format comes back (handling that specific colon-before-AM/
PM quirk as a fallback) and always hands the frontend a clean `'Y-m-d'`
string. Applied everywhere `ReportDate` reaches JSON - the day field on
every scorecard row (flat and group_detail) and the First Day/Last Day
group-summary columns - so this one fix clears both the popout hang and
the raw-looking dates on screen. The Pings popout's own day parameter is
also re-normalized server-side as a second line of defense, independent of
whatever the frontend happens to send.

## New page: GPS Pings (telematics/pings/)
A new, standalone page - `telematics/pings/index.php` + `api/data.php` -
combining what the Truck Reports and Driver Reports "Pings" popouts each
show into one place, as a real page instead of a modal scoped to one
row's click. **Both existing popouts are untouched** - this is an
additional page, not a replacement, per what was asked.

Layout follows Driver Reports' own conventions (same header/control-group/
seg styling, same stat bar), but with GPS Reports' split map+table body
instead of Driver Reports' single-pane table, since this page needs the
map:
- **Asset Selection**: Driver AND Unit dropdowns together (cross-filtered,
  same pattern as GPS Reports' own) - every row shows both, rather than
  being implicitly "whichever one you didn't filter by" the way each
  popout only shows the other side.
- **Date Selections**: Yesterday/This Week/This Month/This Year presets +
  custom range, same as every other telematics report.
- **Distance, Basemap (Map/Satellite), View (Both/Map Only/Table Only)**:
  same controls and behavior as elsewhere.
- **Table**: flat, sortable, paginated (50 rows/page) raw pings - Time,
  Driver, Unit, GPS Speed, ECM Speed, Heading, Ignition, Location,
  Odometer, Lat, Lng. No grouping (by Unit/Driver/Day) and no Start/Stop
  detection, Trail, Breadcrumbs, or Heatmap - GPS Reports already covers
  that ground; this page is deliberately just the flat ping list the
  popouts showed, browsable on its own with its own filters instead of
  needing a specific trip/driver-day row to click first.
- **Map**: plots whatever's on the *current table page* only, colored
  start/mid/end same as the popouts, with a note under the ping count
  saying so - an arbitrary date range across many drivers/units can be
  tens of thousands of pings, too many to usefully draw as one route, so
  narrowing the filters (or paging through) is how you get a cleaner map,
  same trade-off the two existing popouts don't have to make since they're
  always scoped to one trip or driver-day already.

Added as a fourth card on the Telematics hub (`telematics/index.php`), next
to GPS/Truck/Driver Reports.

## New: precomputed driver/vehicle lookups (SQL only — no PHP changes yet)
Answering the question of whether the amount of SQL joining on every page
load is worth addressing: yes, and here's a first, additive piece of it.

`TRUCK_DRIVER_APPLY` (telematics/truck/api/data.php) and
`DRIVER_VEHICLE_APPLY` (telematics/driver/api/data.php) are both correlated
`OUTER APPLY` subqueries against `dbo.PNetGPSData` — run once per row
returned, on every single page load/sort/filter change, even though a
trip's drivers or a driver-day's vehicles never change once the source data
has been imported. That's real, avoidable repeated work.

`report_ro` (what this whole app connects as) is genuinely read-only and
can't be granted write access — confirmed by re-reading `config/config.php`
and `includes/functions.php`, and by checking `imports/`/`sql/` for any
existing write path to the telematics tables (there is none; they're
populated entirely by an external vendor process not in this repo). So
this round is SQL-only, five new numbered scripts under `sql/`, meant to be
run by whoever has DBA access:

- **`13_Create-Telematics-Derived-Tables.sql`** — two new tables,
  `dbo.TelematicsTruckTripDrivers` (TruckDataId, DriverList) and
  `dbo.TelematicsDriverDayVehicles` (DriverDataId, VehicleList), one row per
  trip/driver-day. No `FOREIGN KEY` back to `PNetTruckData`/`PNetDriverData`
  — their `id` columns turned out to have no `PRIMARY KEY`/`UNIQUE`
  constraint for a FK to reference (confirmed by the first deploy attempt:
  `Msg 1776 ... no primary or candidate keys in the referenced table`), and
  adding one to a vendor-imported table this app doesn't own isn't worth the
  risk. Each derived table's own `PRIMARY KEY` is enough on its own.
- **`14_Create-Telematics-Refresh-Procedures.sql`** — two stored procs that
  compute those lists (identical logic to `TRUCK_DRIVER_APPLY`/
  `DRIVER_VEHICLE_APPLY` today) and insert only rows not already present —
  an anti-join on id, so re-running is cheap and safe. `@ForceFull = 1`
  truncates and rebuilds everything; run that once by hand right after
  creating the tables to backfill history, then leave the scheduled job on
  the default incremental mode. Uses the older drop-if-exists-then-create
  pattern rather than `CREATE OR ALTER` (fixed after the first deploy
  attempt: `CREATE OR ALTER` needs SQL Server 2016 SP1+, and this codebase
  otherwise targets 2008-compatible syntax throughout). Both procedures are
  now also `WITH EXECUTE AS OWNER` (fixed after a second deploy attempt:
  `TRUNCATE TABLE`, used by `@ForceFull = 1`, needs `ALTER` permission on
  the table directly -- ownership chaining doesn't cover that the way it
  covers `SELECT`/`INSERT`/`DELETE`, so `telematics_refresh`'s
  EXECUTE-only grant was hitting "permission denied" specifically on the
  truncate step. Running the procedure body as its owner fixes that without
  widening what `telematics_refresh` itself is granted).

  **Gotcha discovered on a third deploy attempt, now documented in both
  scripts**: `14_...`'s `DROP PROCEDURE` + recreate (needed since
  `CREATE OR ALTER` isn't available -- see above) also drops any `GRANT`s on
  the old procedure object. Re-running `14_...` after `15_...` had already
  been run silently wiped out `telematics_refresh`'s `EXECUTE` grant,
  producing SQL Server error 229 ("The EXECUTE permission was denied...")
  the next time the scheduled job ran -- even though the procedure itself
  was fine. Fix is just to re-run `15_...` again (it's idempotent) any time
  `14_...` gets re-run; both scripts now call this out explicitly in their
  comments so it's not a surprise again if the refresh logic changes in the
  future.
- **`15_Create-Telematics-Refresh-Login.sql`** — a new `telematics_refresh`
  login, narrower even than `gate_editor`: it's granted `EXECUTE` on just
  the two refresh procedures and nothing else. Ownership chaining (proc and
  tables all owned by `dbo`) means it never needs direct table grants. This
  login is never given to the PHP app — the refresh runs entirely
  server-side via a SQL Agent job, so no write-capable credential ever
  needs to live in `config/config.php`.
- **`16_Grant-TelematicsDerived-To-ReportRO.sql`** — lets `report_ro` read
  the two new tables (needed before the PHP queries can be rewired to use
  them).
- **`17_Create-Telematics-Refresh-Job.sql`** — a SQL Agent job running both
  refresh procs once daily at 6:00 AM as `telematics_refresh` (an hour after
  the vendor's own daily 5:00 AM import of `PNetTruckData`/`PNetDriverData`/
  `PNetGPSData`, so there's fresh source data to compute from). sqlcmd
  fallback documented in the script for instances without Agent, e.g. some
  Express installs.

**Deployment order**: 13 → 14 → 15 → run the two `@ForceFull = 1` backfill
EXECs by hand (see 14's comments) → 16 → 17.

**Deliberately not done yet**: the live PHP queries
(`TRUCK_DRIVER_APPLY`/`DRIVER_VEHICLE_APPLY`) still run the original live
subqueries — they have NOT been rewired to read from the new tables. That's
a separate, later change, held back on purpose until the SQL above is
actually deployed and the backfill has run, so production never depends on
tables that don't exist yet. Once confirmed live, the rewire is small (each
becomes a plain `LEFT JOIN` on the derived table's primary key instead of a
correlated subquery) and low-risk — worth flagging separately when that's
ready to go.

**Also considered, deliberately deferred**: the GPS report's Start/Stop
detection (`telematics_trip_events_cte()` in `telematics/gps/api/data.php`)
has the same "recomputed on every load" shape, via a windowed CTE chain
instead of a correlated subquery. It's a harder case to materialize
(the derived unit is a detected event, not a 1:1 row against an existing
table) and wasn't part of what was asked here — a candidate for a future
round if the two lookups above prove out.

## New: performance indexes for the telematics tables
After the derived-table round above, checked what indexes already exist on
`PNetDriverData`/`PNetTruckData`/`PNetGPSData` (some had been added
independently). Found:

- `PNetDriverData` — already well-indexed for how this app queries it
  (`ReportDate`-leading and `DriverIDAlpha`-leading indexes both line up
  with the report's actual filters). No changes needed.
- `PNetTruckData` — its one index leads with `VehicleNumber`, but every
  truck-report query filters on `StartDate` first. Backwards for the common
  case.
- `PNetGPSData` — **no indexes at all.** This is very likely the largest of
  the three tables (ping-level), and it's the table every driver/vehicle
  lookup hits — including the two refresh procedures added in `14_...`,
  which run a correlated subquery against it per trip/driver-day. Without
  an index, that's a full table scan per row, so the one-time
  `@ForceFull = 1` backfill in particular could be very slow or time out.

**`18_Create-Telematics-Performance-Indexes.sql`** (new) adds:
- `PNetGPSData`: `(VehicleNumber, GPSDateTime)`, `(DriverIDAlpha,
  GPSDateTime)`, and a plain `(GPSDateTime)` index — covering the
  vehicle-scoped, driver-scoped, and date-range-only query shapes used
  across `TRUCK_DRIVER_APPLY`/`DRIVER_VEHICLE_APPLY`, both refresh procs,
  GPS Reports, GPS Pings, and both Pings popouts.
- `PNetTruckData`: an additional `(StartDate, VehicleNumber)` index
  alongside the existing `(VehicleNumber, StartDateTime)` one — doesn't
  replace it, just adds the leading-edge that the date-range-first queries
  actually need.
- Nothing added for `PNetDriverData`.

Every `CREATE INDEX` is guarded by an existence check, so it's safe to
re-run and won't duplicate indexes added by hand.

**Deployment order, updated**: 13 → 14 → **18** → run the `@ForceFull = 1`
backfill EXECs (see 14's comments) → 15 → 16 → 17. Moved `18` ahead of the
backfill specifically so the backfill itself isn't scanning
`PNetGPSData` with no index while it runs.

## PHP rewired to read the new derived tables (live queries no longer hit PNetGPSData for this)
Now that the SQL from the round above is deployed, populated, and the
scheduled job is running, the deliberately-deferred half of that change is
done: `TRUCK_DRIVER_APPLY` (telematics/truck/api/data.php) and
`DRIVER_VEHICLE_APPLY` (telematics/driver/api/data.php) no longer run a
correlated `OUTER APPLY` against `dbo.PNetGPSData` on every request. Both
are now a plain `LEFT JOIN` against their derived table
(`dbo.TelematicsTruckTripDrivers` / `dbo.TelematicsDriverDayVehicles`) on
the trip's/driver-day's own primary key — same result, same column names
(`DriverList`/`VehicleList`), no PHP mapping changes needed on either side.

`LEFT JOIN`, not `INNER JOIN`, on purpose: a trip or driver-day imported
since the scheduled job's last run won't have a derived row yet. Rather
than disappearing from the report, it just shows a blank Driver(s)/
Vehicle(s) column until the next scheduled run (daily at 6 AM, an hour
after the source import) catches up — the same "eventually consistent"
trade-off the job's own timing already implies.

Nothing else changed — filtering, grouping, sorting, pagination, and every
other column all behave exactly as before. This only touches the one thing
that was actually expensive: the driver/vehicle lookup.

## New page: Combined Report (telematics/combined/)
Per a direct request -- "I was looking for it to show the gps pings, but
also the truck records and the driver records. All combined into one
report" -- there's now a fourth telematics report that rolls truck trips,
driver scorecards, and GPS pings together instead of leaving them as three
separate pages. This is a new page only; nothing about GPS Reports, Truck
Reports, Driver Reports, or GPS Pings changed.

Grain and shape were both deliberate choices, made explicit here since
someone will eventually ask "why doesn't this just show every ping": the
report works at an aggregate rollup grain (one row per Driver+Day or
Unit+Day), not raw ping rows, and pings are a drill-down modal per row
rather than inline -- the same "Pings" popout pattern Truck Reports and
Driver Reports already use, just scoped to a whole day instead of one trip.
A toggle switches the report's anchor between the two grains:

- **Driver-Day** (default): one row per (Driver, Day), based on
  `dbo.PNetDriverData` -- the same scorecard columns Driver Reports shows
  (Fuel Economy Score, Over RPM %, Long Idle %, Over/Excess Speed %, Sudden
  Start/Stop Alarms, HOS Violations, Total Score) plus that driver's truck
  trip totals for the day (Trip Count, Total Miles/Km, Total Fuel G/L, Avg
  Moving/Idle/Over Speed %) and a Vehicle(s) column (same
  `TelematicsDriverDayVehicles` LEFT JOIN Driver Reports already uses).
- **Unit-Day**: one row per (Unit, Day), based on `dbo.PNetTruckData`
  grouped by `VehicleNumber, StartDate` -- the same trip-total columns as
  Truck Reports' own Unit/Day grouping, plus a Driver(s) column and the same
  scorecard columns as above, but populated **only when exactly one driver
  touched that unit that day**. With more than one driver, the scorecard
  columns are left blank and the Driver(s) column shows "(multiple
  drivers)" instead of guessing whose scorecard applies -- a deliberate
  scope cut, not a bug. Nothing about the report tries to split or
  apportion a multi-driver unit-day's scorecard across drivers.

The truck-trip-to-driver rollup (both directions) runs off
`dbo.TelematicsTripDriverXref` (sql/19_Create-Telematics-Trip-Driver-Xref-Table.sql),
the normalized one-row-per-(trip,driver) companion to the existing
`TelematicsTruckTripDrivers`/`TelematicsDriverDayVehicles` comma-list
tables -- exactly what it was built for. Driver-Day mode aggregates trips
via a CTE joining the xref table to `PNetTruckData`, filtered to the
request's date range first (not the whole table) before grouping by
`(DriverIDAlpha, day)`, then LEFT JOINed onto the driver rows -- same
"filter before aggregate" discipline as the rest of this codebase's
group-by queries. Unit-Day mode's driver lookup is the cheap direction the
xref table exists for: a small per-row query against
`TelematicsTripDriverXref` joined to `PNetTruckData` by
`VehicleNumber + StartDate` (at most 50 of these per page, one per row on
the current page), never against `PNetGPSData`.

Pings (`mode=driver_day_pings` / `mode=unit_day_pings`) query
`dbo.PNetGPSData` directly, scoped to `DriverIDAlpha` or `VehicleNumber`
plus the day's `GPSDateTime` bounds -- same shape as Driver Reports'
`driver_pings` mode, just also carrying the driver name into the Unit-Day
popout's ping rows since that mode doesn't otherwise show who was driving.

Filters: Driver + Terminal dropdowns in Driver-Day mode (mirrors Driver
Reports), Unit + Vehicle Type dropdowns in Unit-Day mode (mirrors Truck
Reports), both behind the same Yesterday/This Week/This Month/This
Year/custom-range Date Selections used everywhere else, plus a Reset
button. Sorting, pagination (50/page, the same `ROW_NUMBER() OVER (...)`
CTE idiom every other telematics `api/data.php` uses), and the stat bar all
follow the established conventions. Fuel columns show 3 decimals and
percent columns show 2 decimals with a `%` sign, matching the "consistent
decimal places" convention from the entry above.

Added a fifth card to the Telematics hub (`telematics/index.php`) linking
to `combined/`, same `.card`/`.card-icon`/inline-SVG markup as the other
four, with a new icon color (`#8a2e2e`, a warm maroon -- navy, both ambers,
both greens, and the muted GPS Pings gray were all already taken).

## Combined Report: Columns picker + asset search (matching Truck Reports)

Per feedback after reviewing Combined Report against Truck Reports: "Match
column selections and filter selections." Added the two controls Truck
Reports already had that Combined Report was missing, copying both patterns
exactly rather than inventing new ones.

**Columns picker** — the same `.columns-filter`/`.columns-btn`/`.columns-panel`
markup, CSS, and interaction as `telematics/truck/index.php`'s Columns
button, added to Combined Report's `.table-search` row alongside the
existing "Click a column to sort" note. `DRIVER_DAY_COLUMNS` and
`UNIT_DAY_COLUMNS` each gained a `category` field (`Trip Totals` / `Driver
Scorecard`) for the panel's grouping, same convention as Truck Reports'
`COLUMN_DEFS`. A single shared `hiddenColumns` Set drives visibility for
both anchors: since every column key that exists in both lists is the same
conceptual column (`tripCount`, `totalScore`, etc.), hiding it in one anchor
mode correctly hides it in the other too, while the two anchor-only columns
(`vehicles` vs `drivers`) have distinct keys so they never cross-affect each
other. The picker itself is always rebuilt from `activeColumns()` for the
anchor currently on screen (`renderColumnsPanel()` is called on load and
again inside the `#anchorSeg` click handler), so switching Driver-Day/Unit-Day
never leaves a stale option or a wrongly-hidden column behind. A new
`visibleColumns()` helper (`activeColumns()` filtered against
`hiddenColumns`) replaced the old direct `activeColumns()` calls in
`renderTableHead()`, `rowHTML()`, and `renderTable()`'s colspan count, so
hiding a column actually removes it from both the header and the body.

**Asset search** — the same `.asset-search`/`#assetSearchInput`/
`#assetSearchResults` markup, CSS, and typeahead behavior as Truck Reports,
added to the header `.controls` row after the Distance/Fuel control-stack
(same position Truck Reports uses). It searches whichever lookup list is
already loaded for the active anchor: `ALL_DRIVERS` (by name or ID) in
Driver-Day mode, `ALL_UNITS` in Unit-Day mode. Clicking a match sets
`#driverSelect`/`#unitSelect` to that value and refetches, same as Truck
Reports' unit search. The placeholder text ("Search driver…" / "Search
unit…") and the box's value/open-results state are reset from the same
`#anchorSeg` handler that already swaps `#driverAssetRow`/`#unitAssetRow`,
so it always matches the mode currently shown.

Pure front-end change to `telematics/combined/index.php` only — no API,
SQL, or other report files touched.

## Update: Columns picker grouped to match Driver Reports' categories
The Columns picker's two categories ("Trip Totals" / "Driver Scorecard")
were a shape I invented rather than reusing what the other reports already
do. Replaced with Driver Reports' actual category taxonomy -- Summary,
Idle, Speed / RPM, Scores, Alarms -- reusing the same names so a user
who's used that picker before recognizes this one immediately, and mapped
every column to the same category it uses there (e.g. `overRpmPercent` is
"Speed / RPM" in both, `longIdlePercent` is "Idle" in both).

Both `DRIVER_DAY_COLUMNS` and `UNIT_DAY_COLUMNS` are reordered so entries
of the same category are contiguous, not just same-named -- the panel only
opens a new category heading when the category changes from the previous
entry (same as Truck/Driver Reports' own panels), so a scattered array
would have printed the same heading twice. This also changes the table's
left-to-right column order to follow the category grouping rather than the
previous two-block split -- intentional, not a side effect to undo.

## Update: only Summary columns visible by default
Every column outside the Summary category (Idle, Speed / RPM, Scores,
Alarms) now starts hidden -- `hiddenByDefault: true` on each, same as how
Truck/Driver Reports' own detail columns start hidden until picked.
`hiddenColumns` is now seeded from the union of both anchors'
`hiddenByDefault` flags, so a column hidden by default in one mode starts
hidden regardless of which anchor the page loads with. Nothing about
sorting, filtering, or the underlying data changed -- purely which columns
show up before the user opens the Columns picker.

## Update: Asset Details filters added (Unit-Day mode only)
Added Truck Reports' "Asset Details" control group (Make / Model / Year /
Cab Type / Engine Make / Engine Model, from the manually-maintained
`dbo.VehicleAssetInfo` table) to the Combined Report, matching its exact
markup, cross-filtering behavior, and reset button.

Shown only in Unit-Day mode (`#assetDetailsGroup` toggles alongside
`#unitAssetRow` in the `#anchorSeg` handler) -- a vehicle's make/model/year
has no meaning against a driver-day row, same reason Driver Reports never
had these fields. Selecting a value in Driver-Day mode isn't possible; the
state fields exist but stay `'ALL'` and are harmless no-ops if ever sent
with `anchor=driver`.

Backend (`api/data.php`): added `COMBINED_ASSET_JOIN` (identical to Truck
Reports' `TRUCK_ASSET_JOIN`, just without the `PNetTruckData.` prefix since
this endpoint's unit-anchor query doesn't alias the table) and
`combined_apply_asset_filters()` (copied verbatim from
`truck_apply_asset_filters()`). Both are wired into the unit anchor's
`$tripAggSql`/`$where` only. `mode=lookups` gained the same
`$assetLookup` closure pattern as Truck Reports: each of the six dropdowns
is cross-filtered by the date range, Unit/Vehicle Type, and every *other*
currently-selected asset dimension (never itself), so picking a Make
narrows the Model list and vice versa.

Frontend (`index.php`): added `populateGenericSelect()` (same
string-comparison fix as Truck Reports' version -- `Year` is numeric and
round-trips through JSON as a number, so a strict-equality check against
a `<select>`'s always-string `.value` would silently reset the picker
after every selection). `refreshLookups()` now also sends/receives the six
asset params; `fetchData()` sends them too (harmless when anchor=driver).
Unit/Vehicle Type's change handlers now also call `refreshLookups()`
first (previously just `fetchData()`), since they can now narrow the
Asset Details pickers too, matching Truck Reports' own Unit/Type handlers.

No SQL or derived-table changes -- `dbo.VehicleAssetInfo` and `report_ro`'s
access to it already exist from Truck Reports.

## Update: Fuel Economy toggle + Zero-Value Trips filters added
Added two more of Truck Reports' filter/toggle groups to the Combined
Report, both applying to **both** anchors this time (unlike Asset Details,
which is Unit-Day only -- fuel economy and zero-value trips are trip-level
concepts that make sense whether the trip is being rolled up under a
driver or a unit).

**Fuel Economy (Mpg / L/100km)**: a new `#economyUnitSeg` toggle, same
`.control-stack` pattern as Distance/Fuel. A new "Fuel Economy" column
(Summary category, visible by default) was added to both
`DRIVER_DAY_COLUMNS` and `UNIT_DAY_COLUMNS`, backed by
`AVG(FuelEconomyMPG)`/`AVG(FuelEconomyL100km)` added to both anchors'
`$tripAggSql` (averaged across that driver-day's or unit-day's trips, same
grain as every other averaged column like `AvgMovingPct`). Unlike
Distance/Fuel, Mpg and L/100km aren't simple unit conversions of each
other (one's distance-per-fuel, the other's fuel-per-distance), so the
server returns both columns straight from `PNetTruckData`'s own
`FuelEconomyMPG`/`FuelEconomyL100km` and the toggle just picks which one
to display (`economyToDisplay()`), rather than converting client-side.
Also added to the stat bar as "Avg Economy".

**Zero-Value Trips (0 Miles / 0 Fuel / 0 Idle Fuel / 0 PTO Fuel, each
Show/Hide)**: same four dimensions and semantics as Truck Reports --
"hides matching trips from the table AND from every stat/aggregate
calculation, not just a display filter." Implemented as a new
`combined_apply_zero_value_filters()` in `api/data.php` (copied semantics
from Truck Reports' inline `excludeZeroMiles`/etc. WHERE clauses), applied
inside each anchor's `$tripAggSql` at the **trip** level, before the
GROUP BY -- a driver-day or unit-day can contain a mix of real and
zero-value trips, and only the zero-value trips themselves should drop out
of that day's rollup (its trip count and sums shrink accordingly; the
day's row itself never disappears just because one of its trips was
filtered out). Driver-anchor's `$tripAggSql` filters on the `t.` alias
(`PNetTruckData AS t` via the xref join); unit-anchor's filters with no
alias (it selects `FROM dbo.PNetTruckData` directly).

Both changes required no new SQL objects or grants -- `PNetTruckData`'s
`FuelEconomyMPG`/`FuelEconomyL100km`/`ShortIdleFuelG`/`LongIdleFuelG`/
`PTOFuelG`/`PTOFuelL` columns and `report_ro`'s access to them already
exist from Truck Reports.

## Major update: replaced the GPS Pings modal with a persistent map|table split (telematics/gps/index.php layout)
Per the request "show data like the /telematics/gps/ report. Map on the
left, table on the right. Options in the filters" -- the page layout
changed from a single scrolling table with a per-row "Pings" popout modal
to the same persistent split as `telematics/gps/index.php`: a Leaflet map
on the left, the Driver-Day/Unit-Day table on the right, `.body`/`.side`/
`view-*` CSS classes copied from that report.

**What the map shows** (clarified with the user before building, since a
Combined Report row is a whole day's rollup, not a single continuous route
the way `telematics/gps`'s raw multi-day ping stream is): the map stays
empty until a row is selected -- clicking anywhere in a row, or its
"View" button (renamed from "Pings" -- same button, same
`driver_day_pings`/`unit_day_pings` API modes as the old modal, unchanged
in `api/data.php`) -- then plots that one row's whole day of GPS pings.
Selecting a different row swaps the map; a `Clear` button on the map's
selection bar empties it; changing any filter, the date range, sort, or
page clears the selection too (`clearSelection()`, called at the top of
`fetchData()`) since whatever was selected may not even be in the new
result set anymore.

**New filter groups**, matching `telematics/gps/index.php`'s exact
options and semantics, scoped to the one selected row instead of a whole
date range:
- **Trip Points** (All / Start/Stop Only): which points on the selected
  day get a marker. Unlike `telematics/gps`'s version (which needs a
  dedicated SQL CTE, `telematics_trip_events_cte()`, because it queries a
  multi-day, multi-vehicle range), this is computed client-side in
  `tripPointEvents()` -- the day's pings are already fully fetched and
  already scoped to one driver/unit, so a plain array walk comparing each
  point's Ignition to the point before it (grouped by Unit, in case a
  Driver-Day spans more than one vehicle) is enough. "All" plots every
  ping (same as the old modal always did); "Start/Stop Only" plots just
  the ignition transitions plus the day's first/last point.
- **Trail** (Off/On, default Off): draws a connecting polyline through the
  selected day's points, independent of the Trip Points marker filter.
- **Breadcrumbs** (Off/On, default Off): a small clickable dot at every
  single ping, independent of Trip Points -- useful for seeing/clicking
  every point along the path even while Trip Points is narrowed to
  Start/Stop Only.
- **Basemap** (Map/Satellite) and **View** (Both/Map Only/Table Only):
  same tile-provider-fallback + Esri satellite pattern and `.view-*` body
  classes as the modal already had, just applied to the whole page instead
  of the popout.

All three map layers (route markers, trail, breadcrumb dots) re-render
from the same already-fetched `selectedPings` array when a toggle
changes -- no re-fetch needed for Trip Points/Trail/Breadcrumbs, only for
selecting a different row.

No `api/data.php` changes -- the `driver_day_pings`/`unit_day_pings` modes
already returned everything needed (full day, ignition included); this
was purely a `index.php` layout/rendering change.

## Update: clicking a row also expands its GPS records inline in the table
Per the request "When clicking on the table row, expand the table to show
the records" -- selecting a row (for the map) now also expands an inline
detail row directly under it in the table itself, showing that day's raw
GPS pings (Time/Vehicle/Driver/GPS Speed/ECM Speed/Heading/Ignition/
Location/Odometer/Lat/Lng -- the same columns the old GPS Pings modal's
table used), same expand/chevron convention as `telematics/gps/index.php`'s
group rows (a `&#9656;` chevron in the Day cell, rotated 90&deg; when
expanded).

Clicking an already-expanded row collapses it (same row, same day) --
clicking a different row swaps both the map and the expanded detail row to
the new selection, same as before. The detail row is built from
`selectedPings` (the array already fetched for the map, one request per
selection -- no separate fetch for the table) and re-spliced back in by
`renderPingDetailRow()` after every `renderTable()` call, since a column
visibility toggle or a Distance/Fuel/Economy unit toggle calls
`renderTable(lastRows)` directly and would otherwise wipe the manually-
inserted detail `<tr>` along with the rest of the rebuilt tbody.

No `api/data.php` changes -- same `driver_day_pings`/`unit_day_pings`
modes, unchanged.

## Update: Trip Points filter now applies to the expanded records table too
The Trip Points toggle (All / Start/Stop Only) previously only thinned out
the map markers -- the expanded ping-records table under a selected row
kept showing every raw ping regardless. Extracted a shared `visiblePings()`
that both `renderRouteMarkers()` (map) and `pingDetailRowHTML()` (table)
now call, so switching Trip Points filters both consistently, same as how
`telematics/gps/index.php`'s own Trip Points toggle affects its ping-level
rows.

When Start/Stop Only is active, the expanded table also gains an "Event"
column (Start/Stop badge, same color convention as the map popups) --
copied from `telematics/gps/index.php`'s `eventTypeBadge()`/conditional
`<td>` pattern, shown only in Start/Stop Only mode since it has nothing to
say in All mode (every row would just be blank).

Trail and Breadcrumbs are unaffected -- they intentionally always draw
from the full unfiltered `selectedPings`, same as before, since a route
line or a breadcrumb trail is about the whole path, not which points get a
dedicated marker.

## Update: moved the driver/unit search box into the Asset Selection box
The "Search driver..." typeahead box used to sit as its own floating
control at the end of the header's controls row, outside the bordered
Asset Selection box (Driver/Terminal or Unit/Vehicle Type dropdowns). It's
now the last item inside `#assetSelectionsGroup` itself, right under
whichever dropdown row is showing for the current anchor (Driver/Terminal
or Unit/Vehicle Type), so it visually reads as part of asset selection
instead of a separate control.

This was a pure markup move -- same `#assetSearch`/`#assetSearchInput`/
`#assetSearchResults` ids, same JS wiring (`refreshLookups()`'s
placeholder swap, the search `input`/`focus`/click listeners), no
behavior change. Also dropped the old `align-self:flex-start` on
`.asset-search` now that it's a normal child of `.control-group`
(`align-items:center`), so it centers under the dropdowns like the rest
of the box instead of hugging the left edge.

No `api/data.php` changes.

## Update: dropped Lat/Lng from the expanded ping table, speed & odometer now follow the Miles/Km toggle
The expanded ping-records table under a selected row no longer shows raw
Lat/Lng columns -- they weren't otherwise used and just added clutter next
to Location.

GPS Speed, ECM Speed and Odometer previously always showed raw values
(mph/miles straight from the API, unconverted) regardless of the
Distance Unit toggle. They now convert to km/h and km when that toggle is
set to Km, using the same `distToDisplay()` the rest of the report
already uses for distance, plus a new `speedToDisplay()`/`speedUnitLabel()`
pair for speed (raw pings only ever come back in mph, so this just
multiplies by 1.60934 when Km is selected, rather than adding a separate
speed-unit toggle). Column headers now show the active unit, e.g.
"GPS Speed (mph)" / "GPS Speed (km/h)" and "Odometer (Miles)" /
"Odometer (Km)". Switching the Distance Unit toggle re-renders the table
(including this detail row) immediately, same as it already did for the
rest of the columns -- no separate refresh needed.

No `api/data.php` changes -- purely a display-side conversion of the
already-returned mph/miles values.

## Update: Report Anchor shrunk, View moved under it as a dropdown
Report Anchor was previously its own full-width control-group box next to
Asset Selection. It's now paired with View in a `.control-stack` (the
same stacking pattern already used for Distance+Fuel, Trip Points+Basemap,
and Trail+Breadcrumbs), so both boxes shrink to share one column, with
View sitting directly under Report Anchor instead of all the way at the
end of the controls row.

View also changed from a 3-button segmented control (Both / Map Only /
Table Only) to a `<select>` dropdown, styled like the Zero-Value Trips
selects (`.month-select`, full-width within its box). Same `state.view`
behavior and `#combinedBody` view-both/view-map/view-table class swap as
before, just wired to a `change` handler on `#viewSelect` instead of a
`click` handler on the old `#viewSeg` buttons.

No `api/data.php` changes.

## Update: Date Selections presets are now a dropdown too
The Yesterday / This Week / This Month / This Year quick-range buttons
compressed the Date Selections box more than the date picker below it
needed, so they're now a `<select>` (same `.month-select` styling as
View and Zero-Value Trips) with a "Custom Range" option that's selected
automatically whenever the Start/End date inputs are edited by hand
(previously this deselected all the segmented buttons -- same idea, just
`dateSelect.value = 'custom'` instead of removing `.active` from a
button). Picking one of the four presets from the dropdown applies that
range exactly as the buttons did. Page-load default (Yesterday) is
unchanged -- it's still set directly via `applyDateRange()` at startup,
not by simulating a dropdown change, so it already matches the select's
default `selected` option.

No `api/data.php` changes.

## Fix: Combined Report's Pings drill-down showing "No GPS pings for this
day" for a unit-day that clearly has them
Reported by comparing a Unit-Day row in Combined Report (Pings drill-down
said no pings existed) against the exact same unit and day opened from
Truck Reports' own trip-level Pings popout, which showed 99 real pings for
that day. Same underlying table (`dbo.PNetGPSData`), same
`VehicleNumber = ...` comparison, same day -- one found rows, the other
didn't.

First pass hardened the `VehicleNumber`/`DriverIDAlpha` comparisons in
`unit_day_pings`/`driver_day_pings` with `LTRIM(RTRIM(...))`, on the theory
that some formatting difference in the id itself was the culprit -- that
turned out not to be it (still no pings after deploying it, left in place
as harmless insurance either way).

**Actual root cause**, found from the Day column's own display: the Unit-
Day row's Day badge was showing the raw, ugly `"Sep 14 202"` -- the exact
same FreeTDS/ODBC `DATETIME`-stringification quirk already fixed once for
`PNetDriverData.ReportDate` (see the Pings-popout-hang / raw-date fix
above), just never applied to `PNetTruckData.StartDate` on the unit-anchor
side. The unit-anchor row-mapping loop built its `day` value with a blind
`substr((string) $r['StartDate'], 0, 10)`, which on a normal ISO string
gives a clean date -- but against FreeTDS's real
`"Sep 14 2026 12:00:00:000AM"`-shaped string, the first 10 characters are
`"Sep 14 202"`: not a date, just wherever the string happened to be after
10 characters, silently dropping the rest of the year. That mangled string
is what rendered as the Day badge, AND it's exactly what got sent back as
the `day` param to `unit_day_pings` -- where PHP's `DateTime` constructor
parsed `"Sep 14 202"` as a *real, valid* date: day 14, September, year
**202**. No error, just the wrong millennium, so the pings query correctly
found zero rows for year 202 while the actual pings (year 2026) sat right
there the whole time. (The driver-anchor side already ran `ReportDate`
through `combined_normalize_date()` before use, from the earlier fix, so
it was never affected -- this bug was specific to the unit-anchor's
`StartDate` handling.)

Fixed by running `$r['StartDate']` through `combined_normalize_date()`
(the same FreeTDS-aware parser already used for `ReportDate` and for the
`day` querystring param) before truncating to a plain date, so the
unit-anchor path normalizes `StartDate` exactly like the driver-anchor
path already normalizes `ReportDate`. This should also incidentally fix
the ugly `"Sep 14 202"`-style Day badges themselves, if those were visible
anywhere in Unit-Day mode.
