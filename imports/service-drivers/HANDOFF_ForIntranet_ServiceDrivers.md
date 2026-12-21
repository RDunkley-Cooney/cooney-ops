# Handoff to Intranet chat: Driver service (contract driver) data (2026-10-16)

New data for checking contract-driver invoices against TMW orders and PeopleNet GPS.
All objects are on **CnySQL1, database DBA**. SELECT is granted to `report_ro` and `reporting_svc`.

## Where it comes from
- **Import:** Task 21 (`ImportServiceDrivers`, `Import-ServiceDriverInvoice.ps1`). It reads the vendor's
  invoice PDFs from `C:\Imports\ServiceDrivers` on SYSTEMS-PC.
- **First vendor:** Under The Leaf Transport Business Solutions (invoice AR110, Aug 24 to Sep 5, 2026,
  4 drivers, 42 shifts, 461:30 hours, $21,537.80).
- **Run status:** `SELECT * FROM dbo.TaskHeader WHERE taskNumber = 21`, and the log lines in
  `dbo.TaskExecutionLog WHERE TaskNumber = 21`.

## Tables

**`dbo.ServiceDriverInvoice`**: one row per invoice. Key `InvoiceID`, unique on (`Vendor`, `InvoiceNumber`).
- **Who and when:** `Vendor` (short code, e.g. `UNDER THE LEAF`), `VendorName` (as printed),
  `InvoiceNumber`, `InvoiceDate`, `DueDate`, `Terms`
- **Period:** `PeriodStart`, `PeriodEnd` (first and last work date), `ShiftCount`
- **Hours:** `TotalHours` (decimal hours: 461.50 = 461:30), `ShiftHours` (sum of the shift lines),
  `AdjustmentHours` (TotalHours - ShiftHours: hours billed but not on a shift line, e.g. missing hours from an
  earlier invoice; negative = the shift lines exceed Total Hours, a billing error worth flagging)
- **Money:** `Amount` (before HST), `Bonus`, `BonusInAmount` (1 = inside Amount, 0 = added after HST),
  `OtherCharges` (hotel, meals, training, orientation from the note lines), `HourlyRate`
  ((Amount - OtherCharges - bonus if inside Amount) / TotalHours; $37.50, $40.00 on AR110), `HST`, `Total`
- **Notes:** the invoice's note lines, joined with " | "
- **Load:** `SourceFile`, `ImportDateTime`

**`dbo.ServiceDriverShift`**: one row per driver per day. Join on `InvoiceID`.
- **Shift:** `LineNumber`, `WorkDate`, `DriverName` (upper case, first name as invoiced), `ShiftStart`, `ShiftEnd`
  (datetime, local)
- **Hours:** `Overnight` (bit: the shift ends the next day), `Hours` (invoiced, decimal), `HoursCalculated`
  (end - start)
- Also carries `Vendor` and `InvoiceNumber`.

**`dbo.ServiceDriverMap`**: invoice name to system IDs. Key (`Vendor`, `DriverName`).
- **IDs:** `TMWDriverID` (as in OrdersReporting `[Pickup DriverID]` / `[Delivery DriverID]`) and `PNetDriverID`
  (as in PNetGPSData `DriverIDAlpha`)
- **Other columns:** `FullName`, `Active`, `Notes`, `AddedAt`
- The import adds new names with the IDs blank, and someone fills the IDs in. **This is a good candidate for
  a small maintenance page**: list rows with blank IDs and allow editing FullName, TMWDriverID, PNetDriverID,
  Active and Notes. The page login would need UPDATE on this table (not granted yet).

## View: `dbo.vServiceDriverShiftCheck` (one row per shift)
Column names have spaces, so use brackets.

- **Shift:** `ShiftID`, `Vendor`, `InvoiceNumber`, `[Work Date]`, `[Driver]`, `[Full Name]`, `[TMW Driver ID]`,
  `[PNet Driver ID]`, `[Shift Start]`, `[Shift End]`, `Overnight`, `Hours`
- **Orders (TMW):**
  - `[Stops In Shift]`, `[Stops Outside Shift]` (same day), `[Pickups]`, `[Deliveries]`
  - `[First Stop]`, `[Last Stop]`, `Tractor`
  - Stops come from OrdersReporting: the first pickup and final delivery of each order, completed CBS orders only.
- **Legs (TMW, added 2026-10-17):** `[Legs]`, `[Empty Legs]`, `[First Leg Start]`, `[Last Leg End]`, `[Loaded Miles]`,
  `[Empty Miles]`. These are every leg the driver drove that overlaps the shift: middle legs and empty moves too,
  from dbo.OrderLegs. A shift with legs but no stops is no longer "No orders".
- **GPS (PeopleNet, by driver ID, 3 hours either side of the shift):**
  - `[GPS First]`, `[GPS Last]`, `[GPS Records]`, `[GPS Vehicles]`, `[GPS Hours]`
  - `[Start Gap Min]`: minutes from the billed start to the first GPS record. Positive means nothing on GPS yet
    when the shift was billed to start.
  - `[End Gap Min]`: minutes from the last GPS record to the billed end. Positive means billed after the last
    GPS record.
  - `[Hours Over GPS]`: billed hours minus GPS hours. Positive means more hours billed than GPS shows.
  - GPS First / Last are any record with the driver logged in, moving or not. Added 2026-10-16:
    - `[First Moving]`, `[Last Moving]`: first and last record with GPS speed above 0
    - `[Pre-trip Min]`: GPS First to First Moving (on the truck before it rolled)
    - `[Post-trip Min]`: Last Moving to GPS Last (logged in after the last movement)
    - `[Driving Span Hours]`: First Moving to Last Moving, stops included
    - `[Start To Moving Min]`: billed start to first movement; `[Stopped To End Min]`: last movement to billed end
    - `[Ignition On Records]`: records with the ignition on
  - GPS records are about 10 minutes apart on PeopleNet, so every GPS time is +/- 10 minutes. **2026-11-04:**
    the views now read `dbo.vGPSPosition`, which uses Platform Science one-minute breadcrumbs where they exist
    (times to the minute) and PeopleNet otherwise. `[GPS Source]` says which: `PS`, `PNet` or `PNet+PS`.
- **`[Check Status]`:**

| Status | Meaning |
|---|---|
| `Not mapped` | the driver has no TMW or PeopleNet ID in the map |
| `No orders or GPS` | nothing found for the shift |
| `No GPS` | stops were found, but no GPS (or no PeopleNet ID) |
| `Review` | billed start or end more than 60 min off the GPS, either way. `[Review Reason]` says which: billed start before first GPS / billed end after last GPS (billed outside GPS), or on GPS before billed start / on GPS after billed end (logged in outside the billed hours) |
| `No orders` | GPS fits the shift, but there were no stops in it |
| `OK` | stops and GPS both fit the shift |

## View: `dbo.vServiceDriverShiftGPS` (GPS detail for one shift, added 2026-10-16)
**2026-11-04:** new columns `[Source]` (PS / PNet), `[Trailer]` and `[Duty Status]` (PS rows only); `[Location]`
is blank on PS rows (breadcrumbs have no place name). Expect many more rows on PS days (one a minute).
One row per PeopleNet GPS record in the shift's window (3 h before the billed start to 3 h after the billed end),
for the driver's PeopleNet ID. **Always filter on `ShiftID`** (the key from vServiceDriverShiftCheck), or on
`[Driver]` + `[Work Date]`, and order by `[GPS Time]`.

| Column | Type | Notes |
|---|---|---|
| ShiftID, InvoiceNumber | int, varchar(20) | |
| [Work Date] | date | |
| [Driver], [PNet Driver ID] | varchar(50), varchar(6) | |
| [Shift Start], [Shift End] | datetime | billed |
| Seq | bigint | order within the shift, from 1 |
| [GPS Time] | datetime | |
| [GPS Date], [GPS Clock] | date, char(5) | separate date / HH:mm |
| [Period] | varchar(12) | Before shift / In shift / After shift |
| [Vehicle] | varchar(6) | |
| [GPS Speed], [ECM Speed] | int | mph |
| [Moving] | int | 1 = GPS speed > 0 |
| Ignition, Heading | varchar(3), varchar(15) | |
| Location | varchar(150) | PeopleNet location text |
| Latitude, Longitude | decimal(9,6), decimal(10,6) | for a map of the day |
| [GPS Odometer], [ECM Odometer] | decimal(11,1) | |
| [Minutes Since Previous] | int | gap to the previous record (a long gap = no GPS) |

**Suggested use:** clicking a shift (or a driver on a day) in the invoice detail opens a panel or page with
these rows. Shade them by `[Period]` so Before shift / After shift time stands out against the billed hours.
`[Moving]` and `[Ignition]` show parked versus driving. Latitude / Longitude can draw the day's route, using the
same Leaflet setup as the existing map pages.

## Suggested pages
1. **Invoice list:** ServiceDriverInvoice rows (vendor, invoice #, period, hours, rate, total), each with a count
   of shifts not OK from the view. Highlight a non-zero AdjustmentHours, and show Notes on hover or in the detail.
   On the first batch, AR067 (-17:30) and AR068 (-3:45) are invoices whose Total Hours don't match their shift lines.
2. **Invoice detail:** the view filtered on `InvoiceNumber`, grouped by date or driver, with the status as a pill.
   Show `[Start Gap Min]` / `[End Gap Min]` / `[Hours Over GPS]` and highlight values over 60 min / 1 h.
3. **Driver summary:** per invoice and driver: shifts, billed hours, GPS hours, stops, shifts to review. There's
   an example query at the bottom of `03_ServiceDriverShiftCheck_View.sql`.
4. **Driver map maintenance:** see the ServiceDriverMap note above.

Display conventions as usual: separate Date and Time columns, and friendly dates. Show hours as h:mm
(decimal 12.75 = 12:45).

## Caveats
- **Mapping:** until the map has IDs, every shift shows `Not mapped`.
- **GPS:** it only works if the service drivers log in to the ELD under their own PeopleNet ID.
- **Middle legs:** a middle leg of a multi-leg order isn't counted as a stop, but it is counted in `[Legs]`.
- **Gate data:** not used, because GateData records the truck and operator, not the driver.

## Table structures and indexes

### dbo.ServiceDriverInvoice
| Column | Type | Null | Notes |
|---|---|---|---|
| InvoiceID | int IDENTITY(1,1) | no | PK `PK_ServiceDriverInvoice` (clustered) |
| Vendor | varchar(50) | no | short code |
| VendorName | varchar(100) | yes | as printed |
| InvoiceNumber | varchar(20) | no | |
| InvoiceDate | date | yes | |
| DueDate | date | yes | |
| Terms | varchar(50) | yes | |
| PeriodStart | date | yes | first work date |
| PeriodEnd | date | yes | last work date |
| ShiftCount | int | yes | |
| TotalHours | decimal(8,2) | yes | decimal hours |
| ShiftHours | decimal(8,2) | yes | sum of shift lines |
| AdjustmentHours | decimal(8,2) | yes | TotalHours - ShiftHours |
| Bonus | decimal(12,2) | yes | |
| BonusInAmount | bit | yes | 1 = in Amount, 0 = added after HST |
| OtherCharges | decimal(12,2) | yes | expenses / training on note lines |
| Amount | decimal(12,2) | yes | before HST |
| HourlyRate | decimal(8,2) | yes | |
| HST | decimal(12,2) | yes | |
| Total | decimal(12,2) | yes | |
| Notes | varchar(1000) | yes | note lines, " \| " between |
| SourceFile | varchar(260) | yes | |
| ImportDateTime | datetime | no | default GETDATE() |

Indexes: `PK_ServiceDriverInvoice` (InvoiceID, clustered); `UQ_ServiceDriverInvoice` unique (Vendor, InvoiceNumber).

### dbo.ServiceDriverShift
| Column | Type | Null | Notes |
|---|---|---|---|
| ShiftID | int IDENTITY(1,1) | no | PK `PK_ServiceDriverShift` (clustered) |
| InvoiceID | int | no | FK `FK_ServiceDriverShift_Invoice` -> ServiceDriverInvoice.InvoiceID |
| Vendor | varchar(50) | no | |
| InvoiceNumber | varchar(20) | no | |
| LineNumber | int | no | order on the invoice, from 1 |
| WorkDate | date | no | |
| DriverName | varchar(50) | no | upper case |
| ShiftStart | datetime | no | local |
| ShiftEnd | datetime | no | local; next day when Overnight = 1 |
| Overnight | bit | no | default 0 |
| Hours | decimal(6,2) | no | invoiced |
| HoursCalculated | decimal(6,2) | yes | end - start |
| ImportDateTime | datetime | no | default GETDATE() |

Indexes: `PK_ServiceDriverShift` (ShiftID, clustered); `IX_ServiceDriverShift_Driver_Date` (DriverName, WorkDate);
`IX_ServiceDriverShift_Invoice` (InvoiceID).

### dbo.ServiceDriverMap
| Column | Type | Null | Notes |
|---|---|---|---|
| Vendor | varchar(50) | no | PK part 1 |
| DriverName | varchar(50) | no | PK part 2; upper case, as invoiced |
| FullName | varchar(100) | yes | |
| TMWDriverID | varchar(20) | yes | = OrdersReporting [Pickup DriverID] / [Delivery DriverID] |
| PNetDriverID | varchar(6) | yes | = PNetGPSData.DriverIDAlpha |
| Active | bit | no | default 1 |
| Notes | varchar(200) | yes | |
| AddedAt | datetime | no | default GETDATE() |

Indexes: `PK_ServiceDriverMap` (Vendor, DriverName, clustered).

### dbo.vServiceDriverShiftCheck (view)
| Column | Type |
|---|---|
| ShiftID | int |
| Vendor, InvoiceNumber | varchar(50), varchar(20) |
| [Work Date] | date |
| [Driver], [Full Name] | varchar(50), varchar(100) |
| [TMW Driver ID], [PNet Driver ID] | varchar(20), varchar(6) |
| [Shift Start], [Shift End] | datetime |
| Overnight | bit |
| Hours | decimal(6,2) |
| [Stops In Shift], [Stops Outside Shift], [Pickups], [Deliveries] | int (0 when none) |
| [First Stop], [Last Stop] | datetime |
| Tractor | varchar(20) |
| [Legs], [Empty Legs], [Loaded Miles], [Empty Miles] | int |
| [First Leg Start], [Last Leg End] | datetime |
| [GPS First], [GPS Last] | datetime |
| [GPS Records], [GPS Vehicles] | int |
| [GPS Hours], [Hours Over GPS] | decimal(6,2) |
| [First Moving], [Last Moving] | datetime |
| [Pre-trip Min], [Post-trip Min], [Start To Moving Min], [Stopped To End Min] | int |
| [Driving Span Hours] | decimal(6,2) |
| [Ignition On Records] | int |
| [Start Gap Min], [End Gap Min] | int |
| [Check Status] | varchar(16) |
| [Review Reason] | varchar(120) |

There are no indexes on the view itself. It reads:
- **ServiceDriverShift** and **ServiceDriverMap**, through the indexes above;
- **OrdersReporting**, through its existing indexes on [Order Number] and [Delivery Date Only]. There's no
  driver index, but the table is small;
- **PNetGPSData**, through the new index `IX_PNetGPSData_Driver_Time` (DriverIDAlpha, GPSDateTime)
  INCLUDE (VehicleNumber, GPSSpeed), added by script 03.

For the invoice detail page, filter on InvoiceNumber, or on Vendor plus a date range on [Work Date]. Don't
query the whole view unfiltered, because each row does its own GPS lookup.

## Deploy status (2026-10-16)
- **Done:** tables, map, Task 21 row, view and GPS index are created on CnySQL1.
- **Not loaded yet:** the import ran with the Xpdf PDF reader and failed on purpose (the hours didn't add up).
  It's being switched to Poppler; AR110 loads cleanly with Poppler in testing.
- **Check that data has loaded:**
  `SELECT COUNT(*) FROM dbo.ServiceDriverShift WHERE InvoiceNumber = 'AR110'` (expect 42)
