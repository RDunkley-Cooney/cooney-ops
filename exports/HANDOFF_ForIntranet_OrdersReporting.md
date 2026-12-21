# Handoff to Intranet chat: Orders data changes (2026-10-10, updated 2026-10-12)

Source of truth for the data side: SQL / Excel / Data Transfers project, `exports/`
(DEPLOY_NOTES.md, HANDOFF_Reporting_Summary.md). This note covers only what an intranet
page reading the Orders data needs to know.

## Where the data lives
- Server **CnySQL1** (SQL Server 2012), database **DBA**. Use 2008/2012-compatible SQL.
- Refreshed by SQL Agent job (proc `dbo.usp_RefreshOrdersReporting`), live schedule
  **every 3 hours starting 6 AM** (Schedule 726). Each run is a full reload inside one
  transaction, so pages never see a half-loaded table. If the source returns 0 rows the
  old data is kept.

## Logging / "last run" status: use the Task tables, NOT ExportLog
- `dbo.ExportLog` does **not** exist on CnySQL1 and is no longer written by anything.
  Any page code reading ExportLog must switch.
- Orders refresh = **Task 17** in the shared Task tables (DBA):
  - `dbo.TaskHeader` row with taskNumber = 17 ("Orders Reporting Refresh"): last status
    (OK / WARNING / FAILED), message, run stamp.
  - Per-run detail/log rows (Start Task, INFO row counts, End Task, or TASK FAILED),
    written by `InsertTaskDetailRecord` / `InsertTaskExecutionLog`; confirm the table names
    on the server.
  - Exact TaskHeader status column names: confirm on the server
    (`SELECT TOP 1 * FROM dbo.TaskHeader WHERE taskNumber = 17`); they are set by
    `UpdateTaskHeaderStatus(@TaskNumber, @Status, @Message, @FileName, @FileDate, @FileCount, @RunStamp)`.
- The Annual Safety refreshes also log to Task tables only (8 AnnualSafety,
  9 AnnualSafetyHistory, 10 PMDue, 11 PMHistory, 12 OpenWorkOrders, 13 TrailerAssetInfo).

## dbo.OrdersReporting: changes
- **One row per order (fixed 2026-10-12).** The source view has one row per invoice, so
  orders that were credited and rebilled had several rows (38 orders, 73 extra rows) and
  OrderAccessorials joins counted their charges 2-3x (e.g. WKEND on 784824 shown twice).
  Now amounts are summed across the order's invoices and the other columns come from the
  latest non-credit invoice. The table loses those extra rows; order totals are unchanged.
  Any cached Intranet totals that joined OrdersReporting to OrderAccessorials need a rebuild.
- **Now includes 0-mile and 0-revenue orders.** Filters are only: delivery date
  >= 2025-01-01, Order Status CMP, RevType1 CBS. Pages that averaged per mile must
  guard against divide-by-zero (`NULLIF([Billed Miles], 0)`).
- **New columns** (decimal(18,2)):
  | Column | Meaning |
  |---|---|
  | `[Total Revenue Tax Out]` | All revenue on the order, sales tax excluded |
  | `[Accessorial Revenue Tax Out]` | Accessorials, sales tax excluded (TMW figure; see note below) |
  | `[Sales Tax]` | Total Revenue minus Total Revenue Tax Out (GST/HST, QST, TAX3) |
- Unchanged and already tax-free: `[Line Haul Revenue]`, `[Fuel Surcharge]`.
- Driver/equipment columns (unchanged): `[Trailer]`, `[Pickup Tractor]`, `[Pickup DriverID]`,
  `[Pickup DriverName]`, `[Pickup Drv_Type]`, `[Delivery Tractor]`, `[Delivery DriverID]`,
  `[Delivery DriverName]`, `[Delivery Drv_Type]`.
- Key: `[Order Number]` = TMW order number (ord_number, from a char column, so it may carry
  trailing spaces; `=` comparisons ignore them). For every real order it equals the
  internal ord_hdrnumber as text (checked Sept 2026: 1641 of 1641).

## Pickup / delivery times (added 2026-10-14)

**On `dbo.OrdersReporting`** (first pickup, FINAL delivery; datetime unless noted):
`[Pickup Appt Earliest]`, `[Pickup Appt Latest]`, `[Pickup Arrival]`, `[Pickup Departure]`,
`[Pickup Minutes Late]` (int), `[Delivery Appt Earliest]`, `[Delivery Appt Latest]`,
`[Delivery Arrival]`, `[Delivery Departure]`, `[Delivery Minutes Late]` (int), `[Stop Count]` (int).

**New table `dbo.OrderStops`**: one row per pickup / delivery, join on `[Order Number]`, order by `[Stop Seq]`.
Columns:
- **Stop:** `[Stop Number]` (PK), `[Stop Type]` (PUP / DRP), `[Event]`, `[Stop Status]` (DNE = done)
- **Location:** `[Company ID]`, `[Company]`, `[Province]`, `[Postal]`
- **Times:** `[Appt Earliest]`, `[Appt Latest]`, `[Original Appt]`, `[Arrival]`, `[Departure]`, `[Arrival Confirmed]`, `[Departure Confirmed]` (bit)
- **Measures:** `[Minutes On Site]`, `[Minutes Late]`, `[On Time]` (bit), `[Reason Late]`
- **Load:** `[Trailer]`, `[Weight]`, `[Leg Number]`

Rules:
- **No appointment** (TMW 1950-01-01 / 2049-12-31) = blank. Earliest = Latest means a fixed time.
- **Arrival / Departure** are actual times once `[Stop Status]` = 'DNE'; before that they're TMW's planned times.
- **Minutes Late** = arrival minus the latest appointment time (done stops only); negative means early or inside the window. **On Time** = arrived by the latest appointment time.
- **Final delivery** on the order row is the last DRP stop. For a redelivery that's the redelivery: on 784824, the first delivery was 18 min late, then a redelivery with no appointment. For on-time reporting by attempt, use `OrderStops`.

## Customer location and visits (added 2026-10-15)

From TMW company. **Lat / Long** in degrees (decimal; longitude negative = west), blank when TMW has none.
**Times Verified** (int, 0-20): arrivals that confirmed the location; TMW stops counting at 20, so it is a
confidence measure, not a visit count. **LatLong Locked** (bit): 1 = location locked by hand in TMW
(Times Verified is then blank).
- `dbo.OrdersReporting`: `[Shipper Lat]`, `[Shipper Long]`, `[Shipper Times Verified]`, `[Shipper LatLong Locked]`,
  and the same four for `[Consignee ...]`. Taken from the TMW shipper / consignee before the ShipperMap /
  ConsigneeMap renames.
- `dbo.OrderStops`: `[Lat]`, `[Long]`, `[Times Verified]`, `[LatLong Locked]` for the stop's company.

**New view `dbo.vCustomerVisitsByYear`**: one row per `[Company ID]` per `[Year]` (year of arrival), for
visit counts and trending. A visit = one completed stop (DNE). Columns: `[Company]`, `[Province]`,
`[Visits]`, `[Visit Days]` (distinct days), `[Pickups]`, `[Deliveries]`, `[Orders]`, `[First Visit]`,
`[Last Visit]`, `[Avg Minutes On Site]`, `[Appt Stops]`, `[On Time]`, `[On Time %]`, plus the current
`[Lat]`, `[Long]`, `[Times Verified]`, `[LatLong Locked]`. Covers the same orders as OrdersReporting
(completed CBS orders delivered since 2025-01-01), so 2025 is the first full year. Year-over-year: join the
view to itself on `[Company ID]` and `[Year] - 1`. SELECT granted to reporting_svc and report_ro.

## New table: dbo.OrderLegs (every leg, loaded and empty; added 2026-10-17)
One row per TMW leg started since 2025-01-01 (completed or under way): every leg of an order, plus empty moves
with no order. Key `[Leg Number]` (= OrderStops.[Leg Number]). Join to orders on `[Order Number]` (blank for an
empty move).
- **Leg:** `[Leg Number]`, `[Move Number]` (legs of one trip), `[Order Number]`, `[Leg Type]` (Loaded / Empty),
  `[Status]` (CMP / STD), `[Leg Start]`, `[Leg End]`
- **Equipment and driver:** `[Tractor]`, `[Trailer]`, `[Driver ID]`, `[Driver Name]`, `[Driver Type]`, `[Carrier]`
  (driver 1 only)
- **From / to:** `[Start Company ID]`, `[Start Company]`, `[Start Province]`, `[End Company ID]`, `[End Company]`,
  `[End Province]`
- **Counts:** `[Stops]`, `[Freight Stops]`, `[Loaded Miles]`, `[Empty Miles]`, `[Total Miles]` (int)
- **Indexes:** PK [Leg Number]; ([Order Number]); ([Driver ID], [Leg Start]); ([Tractor], [Leg Start])
- **Refresh:** Task 22, step 2 of the Orders job. Status: `SELECT * FROM dbo.TaskHeader WHERE taskNumber = 22`.

## New table: dbo.OrderAccessorials (one row per TMW charge line)
Join to OrdersReporting on `[Order Number]`. Reloaded in the same transaction, so the two
always match.

| Column | Type | Notes |
|---|---|---|
| `[Line ID]` | int, PK | TMW invoicedetail.ivd_number |
| `[Order Number]` | varchar(20) | join key |
| `[Invoice Number]` | varchar(20) | NULL = order not invoiced yet |
| `[Invoice Type]` | varchar(10) | ivh_definition (e.g. LH, CRD credit, RBIL rebill) |
| `[Invoice Status]` | varchar(10) | |
| `[Bill Date]` | date | |
| `[Line Seq]` | int | |
| `[Charge Code]` | varchar(10) | e.g. WAIT, UNLOAD, FUEL %, GST, MIN |
| `[Charge Description]` | varchar(60) | |
| `[Category]` | varchar(15) | **Tax / Fuel / Minimum / Line Haul / Accessorial** |
| `[Quantity]`, `[Rate]` | decimal(18,4) | |
| `[Amount]` | decimal(18,2) | credits are negative, so SUM nets out |
| `[Currency]` | varchar(5) | |
| `[Source Invoice]` | varchar(20) | S invoice number for S-invoice lines, else NULL |
| `[Link Method]` | varchar(10) | `Order` (line on the order itself), `PRO#` / `BL#` (S invoice linked to its parent), `Unlinked` |
| `[Bill To ID]` | varchar(20) | Added 2026-10-12 (script 04d). Lines on an order in OrdersReporting (incl. linked S lines): copied from that order row. Unlinked S lines: the S invoice's own bill-to from TMW, BillToMap renames applied |
| `[Bill To]` | varchar(100) | Bill-to name, same rule; identical spelling to `OrdersReporting.[Bill To]` wherever the order exists |
| `[Refreshed At]` | datetime2 | |

Category rules: Tax = GST, HST, PST, QST, TAX*; Fuel = FUEL* (FUEL %, FUEL$$, FUELML,
FUELSM, FUELSH); Minimum = MIN; Line Haul = LH, LHF, LHC, LHD, LHW, METTON, HOUR, FRT-HR,
FRT-TR; everything else = Accessorial. Only charge lines (LI) with a non-zero amount;
line-haul subtotal and stop lines are not in this table.

Typical query, real accessorials per order:
```sql
SELECT O.[Order Number], O.[Bill To], O.[Delivery Date Only],
       SUM(A.[Amount]) AS Accessorials
FROM dbo.OrdersReporting O
JOIN dbo.OrderAccessorials A ON A.[Order Number] = O.[Order Number]
WHERE A.[Category] = 'Accessorial'
GROUP BY O.[Order Number], O.[Bill To], O.[Delivery Date Only];
```
Breakdown by type: `GROUP BY A.[Category], A.[Charge Code], A.[Charge Description]`.

### S invoices (extra accessorials billed separately) -- added 2026-10-12
- "S orders" are TMW **MISC invoices with no order**, numbered S + internal invoice number
  (e.g. S847880). They carry wait time, unloading, cancelled loads, truck-not-used etc.
- Their lines are now in OrderAccessorials **under the parent order's `[Order Number]`**,
  same Category rules, so the existing report query picks them up with no Intranet change.
- Parent found from the invoice remark ("... ORIG PRO# 790917"), else the same BL#
  (reference number); either must have the same bill-to. `[Link Method]` says which.
- Unlinked S lines (mostly cancelled loads with no completed parent) are kept under the S
  number itself, so they join to nothing. To list them:
  `WHERE [Link Method] = 'Unlinked'`.
- They never appear as OrdersReporting rows (no order-0 rows; checked), so the order count
  does not change.

Scale (September 2026, real orders): line haul ~$1.36M, fuel ~$522K, GST ~$255K,
Minimum ~$132K (177 orders), true accessorials ~$8.6K (WAIT, WKEND, UNLOAD, LOAD, SCALE).
S invoices billed Sept 2026: 196 invoices, ~$28K accessorials (UNLOAD $9.7K, WAIT $9.1K,
CANLD $4.0K, OFFLIN $1.5K, PRODEL $1.4K, WKEND $1.3K, NOBOOK $1.0K) + $2.2K GST;
175 linked to a parent, 21 unlinked (~$5.4K, mostly cancelled loads).
Note: OFFLIN (off line miles) and PRODEL (product credit) count as Accessorial under the
current rules; say if either should be Line Haul or excluded.

Note: `[Accessorial Revenue Tax Out]` on OrdersReporting is TMW's own total and may
include fuel and minimum charges; not yet confirmed. For accessorials excluding fuel/tax/
minimum, use OrderAccessorials with `[Category] = 'Accessorial'`.

## Permissions
- `reporting_svc` has SELECT on OrdersReporting and OrderAccessorials. A page login that
  already reads OrdersReporting needs `GRANT SELECT ON dbo.OrderAccessorials TO <login>`.

## Deploy status (as of 2026-10-12, 09:25; stop times added 2026-10-14; customer location and visits view added 2026-10-15, not yet deployed)
- Deployed and run: Task 17 logging, 0-mile/0-revenue orders, the 3 tax-out columns,
  dbo.OrderAccessorials including S-invoice lines ([Source Invoice], [Link Method]).
- Check: September 2026 deliveries, Category 'Accessorial', joined to OrdersReporting =
  **$30,423.08**.
- Still on the Intranet side: sql/75 (SELECT on OrderAccessorials), sql/73, sql/74.
  04c drops/recreates OrderAccessorials, so re-run sql/73 after any future 04c run.

## Answers to the Intranet questions of 2026-10-12 (S orders)
1. Link to parent: no TMW field; remark PRO# (then BL#), same bill-to. 175 of 196 Sept
   S invoices linked; both methods agreed on all 167 where both found one.
2. Key: OrdersReporting `[Order Number]` = ord_number, equal to ord_hdrnumber for real
   orders. S lines are loaded under the parent's number, same style.
3. S invoices are MISC invoices (no order of their own). In the view they show as order 0
   and many are CMP / CBS, but they are excluded from OrdersReporting; only their charge
   lines are loaded. If the parent is not in OrdersReporting (not CMP / CBS / before 2025)
   the lines still load but join to nothing; the Task 17 log counts them.
4. Same Category rules; S invoices carry GST lines (-> Tax) and occasionally FUEL % (-> Fuel).
5. Signs kept as in TMW; credits stay negative.
