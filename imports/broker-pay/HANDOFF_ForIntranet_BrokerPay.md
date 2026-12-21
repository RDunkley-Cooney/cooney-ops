# Handoff to Intranet chat: Broker (owner-operator) pay data (2026-10-18)

New data from the CBS Owner Operator pay workbook, for reviewing broker settlements and checking the payment
lines against TMW orders. Everything is on **CnySQL1, database DBA**. SELECT is granted to `report_ro` and
`reporting_svc`.

## Where it comes from
- **Import:** Task 23 (`ImportBrokerPay`, `Import-BrokerPay.ps1`). It reads the pay workbook
  (`CBS_Owner_Operator_<Month>_<D>-<YYYY>_ppe.xlsx`, one sheet per unit) from `C:\Imports\BrokerPay`.
- **Pay periods:** every two weeks. The first file is the pay period ending 2026-01-03, paid 2026-01-14:
  21 units, 91 payment lines, net pay $25,662.75.
- **Run status:** `SELECT * FROM dbo.TaskHeader WHERE taskNumber = 23`, and the log lines in
  `dbo.TaskExecutionLog WHERE TaskNumber = 23`.
- **This is payroll data** (driver names, pay, business numbers). Keep the pages behind the same login
  as the other internal reports.

## Tables

### dbo.BrokerPaySettlement: one row per unit per pay period
Key `SettlementID`; unique on (`PayPeriodEnd`, `Unit`).

| Column | Type | Notes |
|---|---|---|
| SettlementID | int identity | PK |
| PayPeriodEnd | date | "Pay Period End:" |
| PayDate | date | "To Be Paid:" |
| Unit | varchar(10) | e.g. 814 (the tractor on the lines is 814T) |
| CompanyName | varchar(100) | the owner-operator's business |
| DriverName | varchar(100) | |
| EmpID | varchar(20) | |
| BusinessNumber | varchar(30) | |
| MilesLoadedPay, MilesEmptyPay | decimal(12,2) | mileage pay $ |
| CementGross | decimal(12,2) | revenue share on the loads |
| HourlyPay, BonusPay, WeekendPay | decimal(12,2) | |
| OtherEarnings | decimal(12,2) | training, company truck, referrals, adjustments (detail in BrokerPayItem) |
| TotalEarnings | decimal(12,2) | before deductions |
| Deductions, DeductionsHST | decimal(12,2) | positive amounts, HST included in Deductions |
| NetPay | decimal(12,2) | can be negative (deductions with no loads) |
| HoldbackBalance | decimal(12,2) | |
| FuelYardLitres, FuelRoadLitres, DEFLitres | decimal(12,2) | |
| FuelPricePerLitre | decimal(8,4) | road price (kept for compatibility) |
| FuelYardPrice, FuelRoadPrice, DEFPrice | decimal(8,4) | price per litre by type (added 2026-10-18) |
| FuelYardCost, FuelRoadCost, DEFCost | decimal(12,2) | total charged by type, HST included (added 2026-10-18) |
| PaymentLines | int | |
| PaymentLinesTotal | decimal(12,2) | |
| SourceFile, SheetName | varchar(260), varchar(50) | |
| ImportDateTime | datetime | |

Indexes: PK (SettlementID); UQ (PayPeriodEnd, Unit); (EmpID, PayPeriodEnd).

### dbo.BrokerPayLine: the payments list, one row per order paid
| Column | Type | Notes |
|---|---|---|
| LineID | int identity | PK |
| SettlementID | int | FK -> BrokerPaySettlement |
| PayPeriodEnd, Unit | date, varchar(10) | |
| LineNumber | int | order on the sheet |
| OrderNumber | varchar(20) | = OrdersReporting [Order Number]; blank = extra pay with no order |
| OrderDateTime | datetime | |
| ShipperCity, ConsigneeCity | varchar(60) | e.g. "Toronto,ON" |
| Tractor, Trailer | varchar(20) | 814T / 482TK |
| Gross, Hourly, Bonus, Weekend, Total | decimal(12,2) | |
| Note | varchar(200) | text typed in an amount cell: "Cancelled Dec 29", "* Tripsheet not submitted", "Missed on last pay" |
| ImportDateTime | datetime | |

Indexes: PK (LineID); (OrderNumber); (SettlementID); (Unit, OrderDateTime).

### dbo.BrokerPayItem: earnings items and deductions, as listed on the sheet
| Column | Type | Notes |
|---|---|---|
| ItemID | int identity | PK |
| SettlementID | int | FK |
| PayPeriodEnd, Unit | date, varchar(10) | |
| ItemType | varchar(10) | Earning / Deduction |
| Item | varchar(60) | as written ("Ins- 3.5%", "Fuel - Road", "Online Training") |
| Category | varchar(30) | Insurance, Fuel, DEF, Union Dues, Licence, Inspection, Repairs, Tolls, Wash, Holdback, Fines, PC, Technology, Training, Company Truck, Referral, Reimbursement, Payroll Adjustment, Other |
| Amount, HST, Total | decimal(12,2) | |
| ImportDateTime | datetime | |

Only non-zero items are stored. Indexes: PK; (SettlementID); (Category, PayPeriodEnd).

### dbo.BrokerPayFuel: fuel and DEF purchases listed on the sheet
| Column | Type | Notes |
|---|---|---|
| FuelID | int identity | PK |
| SettlementID | int | FK |
| PayPeriodEnd, Unit | date, varchar(10) | |
| FuelType | varchar(10) | Diesel / DEF |
| PurchaseDate | date | wrong-year typos corrected (see notes) |
| Location | varchar(60) | |
| YardQty, RoadQty | decimal(12,2) | litres (DEF yard: gallons) |
| Litres | decimal(12,2) | total litres |
| Vendor | varchar(60) | Esso, Petro, Pipeline ... |
| PricePerLitre | decimal(8,4) | the sheet's price for that type (added 2026-10-18) |
| Subtotal, HST, Total | decimal(12,2) | litres x price, 13% HST, total (added 2026-10-18) |
| ImportDateTime | datetime | |

Indexes: PK; (SettlementID).

## View: dbo.vBrokerPayLineCheck: each payment line against TMW
One row per BrokerPayLine. The column names have spaces, so use brackets.
- **Line:** `LineID`, `SettlementID`, `[Pay Period End]`, `Unit`, `[Company]`, `[Driver]`, `[Line]`, `[Order Number]`,
  `[Order Date]`, `[Shipper City]`, `[Consignee City]`, `Tractor`, `Trailer`, `Gross`, `Hourly`, `Bonus`, `Weekend`,
  `Total`, `Note`
- **TMW:** `[In TMW]` (1/0), `[TMW Bill To]`, `[TMW Delivery Date]`, `[TMW Line Haul]`, `[TMW Fuel Surcharge]`,
  `[TMW Pickup Tractor]`, `[TMW Delivery Tractor]`, `[TMW Pickup Driver]`, `[TMW Delivery Driver]`
- **Checks:** `[Tractor Match]` (1 = the line's tractor is on the order in TMW, any leg), `[Times Paid]` (paid lines for
  the order across all pay periods), `[Pay % Of Line Haul]` (Gross / TMW Line Haul), `[Check Status]`:

| Status | Meaning |
|---|---|
| `No order` | extra pay with no order number (e.g. hours missed on the last pay) |
| `Not in TMW` | the order number isn't in OrdersReporting |
| `Paid more than once` | the order has more than one paid line (this period or earlier) |
| `Different tractor` | the line's tractor isn't on the order in TMW |
| `OK` | |

OrdersReporting only has completed CBS orders delivered since 2025-01-01, so an order delivered after its pay
period was processed can show `Not in TMW` until it completes.

## Suggested pages
1. **Pay period summary:** one row per unit for a chosen `PayPeriodEnd` (company, driver, loads, total earnings,
   deductions, net pay), totals at the bottom, and negative net pay highlighted. The period picker lists
   `SELECT DISTINCT PayPeriodEnd`.
2. **Settlement detail** (click a unit):
   - the earnings and deduction items (BrokerPayItem), grouped by type;
   - the fuel purchases (BrokerPayFuel);
   - the payment lines from vBrokerPayLineCheck, with the TMW columns and the status as a pill. Show `Note` so
     cancelled loads and missing tripsheets are visible.
3. **Lines to review:** vBrokerPayLineCheck where `[Check Status] <> 'OK'`, across periods.
4. **Trends** (optional):
   - deductions by Category per period (insurance, fuel, repairs);
   - net pay by unit or by company over time. One company can run several units: UNDER THE LEAF TRANSPORT LTD has
     829, 835 and 844.

Use the usual conventions: friendly dates, separate Date and Time columns, and amounts at 2 decimals.

## Data notes
- **Wrong-year dates:** payroll types some December dates with the new year (2026-12-23 in the January 3, 2026 pay
  period). The import moves those back a year when that puts them in the pay period, and logs each one. That was
  27 fuel dates and 2 order dates on the first file.
- **Zero-dollar lines** usually carry a Note ("Tripsheet not submitted", "Cancelled", "Company Truck").
- **Lines with no order number** are extra pay, e.g. hours missed on an earlier pay.
- **Fuel and DEF cost** is on the settlement by type (FuelYardCost / FuelRoadCost / DEFCost) and on each purchase
  (BrokerPayFuel.Total). The same amounts are the Fuel and DEF deduction items in BrokerPayItem, so don't add both
  into one total.
- **Negative net pay** happens when a unit had deductions (insurance, union dues) but no loads in the period.

## Deploy status (2026-10-18)
Built and tested against the January 3, 2026 workbook, but not deployed yet: scripts 01-03 still need to run on
CnySQL1, and the scheduled task still needs to be set up. To confirm data has arrived:
`SELECT COUNT(*) FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd = '2026-01-03'` (expect 21).
