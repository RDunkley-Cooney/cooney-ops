<?php
/**
 * Notes shown in the Notes window of each page (the Notes button in the top bar; see notes.php and notes_button_inject() in auth.php).
 * One block per page, keyed by the page's AppPages key (the key its require_page_access() call uses). A page with no block here gets no Notes button.
 *
 * Format (plain text, so it is easy to edit):
 *   === page-key | Title | One-line subtitle
 *   ## Section heading
 *   A paragraph (a blank line starts the next paragraph; **bold** is supported)
 *   - a bullet            1. a numbered item
 *   Term :: its definition      (consecutive lines make a two-column list)
 *   > a highlighted tip
 */
return <<<'TXT'
=== my-pages | My Pages | The report pages you open most
## What this is
The reports you open most often, counted for you as you use the Intranet. The first eight also show as links at the top of the home page under My pages.
## How it works
- Every time you open a report page it is counted once. Reloading the same page within 20 seconds, and the data requests a page makes behind the scenes, are not counted again.
- Pick 30 days, 90 days or a year at the top. The list is ordered by how many times you opened each page, then by the most recent.
- Pages that only list other pages (a section's landing page) are left out, and so are pages you no longer have access to.
- Counting started when the usage table was installed, so the list fills in over the first days.

=== maintenance-alarms | Truck Alarms | Alarms the trucks send through PeopleNet
## What this is
Alarms sent by the trucks through PeopleNet: battery, ignition, sudden start or stop, speed, fuel drop, DPF, DEF and more, on a table and on a map. Alarms only arrive from Nov 17, 2026 (no history), and only the alarms switched on in PeopleNet (PFM > Settings) are sent. Times are Eastern.
## Reading it
Fuel drops :: the fuel level fell while the ignition was off (alarm types Fuel Tank 1 and 2 Level). Was is the level when it was switched off, Now when it was switched on, Drop the difference. A possible theft or a leak, so they are listed first, biggest drop first.
Alarm :: the colour dot is the group: red fuel, amber DPF or DEF, blue battery or ignition, purple driving (speed, sudden stop or start), grey other.
Near :: PeopleNet's own text for where the alarm happened. It is the next GPS point unless the alarm is set urgent in PFM.
Driver :: the driver signed in on the truck, matched to the Drivers list by PNet ID. Only some alarm types carry a driver.
Data :: Stale means the loader (Task 30) has not succeeded recently, so the newest alarms may be missing.
## Good to know
Click a tile in the stats bar to show only that group (click Alarms to clear it). Click a row, in either list, to find its pin on the map; click a pin to highlight its row. Click a column heading to sort. At most the newest 3,000 alarms are shown for the dates picked; narrow the dates or pick a type or unit to see the rest. Alarms without a GPS position are in the table but not on the map.
=== usage | Usage Report | How often each user opens each page
## What this is
For administrators: how many times each user opened each page, from the page-open log. Counts start from when the log was installed.
## Reading it
Section :: the top-level area a page sits under (Fuel Reporting, Maintenance and so on).
Page :: the report page.
Opens :: how many times it was opened. Reloading the same page within 20 seconds counts once.
Last opened :: the most recent open in the rows shown.
## Grouping and filters
- The Group by buttons nest the rows in the order you click (the number on the button). It opens grouped by User, then Section, then Page; click No grouping or any button to change it. Click a group to open it, or use Expand all.
- Each group shows its total opens. Groups are listed with the most opens first (days in date order).
- Choose the date range and a user, then click Load. The Section list and the search box filter what is already loaded.
- Click a column heading to sort the rows.
> Only pages that go through the access check are counted, so every report page is, but the section landing pages that only link to reports may not be.

=== tasks | My Report Checklist | Your own list of reports to look at every day, week or month
## What this is
Reports you want to look at every day, week or month. Opening a report ticks it automatically; it unticks itself on the day each report is due again (pick the weekday for a weekly report and the day of the month for a monthly one). You can also tick one by hand.
## How it works
- Add a report with the list at the bottom: pick the report, pick Daily, Weekly or Monthly, and for Weekly or Monthly the day it is due.
- Opening that report from anywhere (this list, the home page, a link) ticks it, and the row shows when you last viewed it.
- Daily reports are weekdays only. Over a weekend a daily report keeps Friday's tick.
- A weekly report is due again on its weekday, a monthly report on its day of the month (a short month uses its last day).
- Tick or untick a row by hand if you looked at it another way. The x removes a report from your list.
> The list is yours alone; nobody else sees it. The home page shows how many reports are still to look at.

=== customer-summary | Customer Summary | Bulk Tank Operations: revenue, miles and weight by customer, lane and period
## What this is
The landing page for the Customer Summary reports. Each card opens one report; the cards you can see depend on your permissions.
## Where the numbers come from
- All of the reports read the same order list: one row per order from the nightly Orders refresh (dbo.OrdersReporting), saved on the web server as a cache.
- The cache is rebuilt when the source data changes, and at the latest after about six hours. Opening the Customer Summary page after a refresh normally picks the new data up.
- Revenue is line haul revenue. Accessorials and fuel surcharge are kept separate.

=== cs-daily | Day / Week / Month Summary | Orders, miles, weight and revenue by day, week or month
## What this shows
Totals for the period you pick, broken down by day, week or month, with the Bill To, Commodity and Origin breakdowns behind each row. A comparison to the same period of the previous year is shown beside each figure.
## Filters
Customer Selections :: Limit the orders to a Bill To, Origin, Destination or Commodity.
Date Selections :: Month, quarter, year to date or a custom range, by delivery date.
Currency :: Show CAD, USD or both, as the orders were billed.
Distance :: Miles or kilometres, used for every distance figure.
Weight By :: Which weight is totalled.
> Revenue / MT counts every order as at least 35 MT, and a group's rate is its revenue over the sum of its orders' floored weights.
> Click a row to open the orders behind it. A flag marks a branch that contains at least one flagged order (for example 0 miles).

=== cs-lanes | Lane Analysis | Origin to destination summary
## What this shows
Each origin to destination lane with its orders, miles, weight and revenue, and how the lane compares with an earlier period (Compare).
## Using it
- Customer Selections, Date Selections, Currency, Distance and Line Weight work as on the other Customer Summary reports.
- Group buttons: click Bill To, Customer, Day, Month, Commodity or Region in the order you want the table split. Each picked button shows its position number (for example Customer, then Month, then Commodity). Click a numbered button again to take it out. The line beside the buttons spells out the full grouping. Origin is always first and the orders always last; Customer and Bill To are added after your choices if you didn't pick them. Day and Month list the periods in date order, oldest first.
- When every order shown belongs to one Bill To, the Bill To level is left out so the table goes straight to the customer.
- With Compare on, Day and Month rows show the earlier period's figure for the same day or month beside the current one (January 2026 beside January 2025).
- Avg Weight is the group's total weight divided by its number of orders, using the true weights (no 35 MT minimum). Show it from the Columns list.
- Revenue / MT counts every order as at least 35 MT. A group's rate is its revenue divided by the sum of its orders' floored weights, so it is not simply the total weight; a group of light loads works out the same as its single orders.
- Destination limits the lanes to chosen receiving customers (consignees). Type part of a name, street or city in its search box to find one; With text in the search box, Select only these keeps just the matches and drops every other destination; Clear empties the whole list; with the box empty, Select all selects every destination. Combine it with Origin and Bill To to answer questions such as one customer's loads from two terminals to one site.
- Compare lines the chosen dates up against the previous period or the same period last year.
- The map and table share the same filters. Basemap and View change how the map is drawn.
> Lane positions come from the pickup and delivery addresses on the orders. Positions sent with the orders from TMW are used first, and addresses without one are placed by the address lookup.

=== cs-regions | Regions | Origin to destination summary grouped by region
## What this shows
Orders grouped into the regions you maintain, so you can see activity by region instead of by individual city or customer.
## Using it
- Filter the list by city or customer, then assign it to a region.
- Region assignments are saved and used by the other Customer Summary reports and the Geocode Status page (Region column).

=== cs-map | Customer Hotspot Summary | Where customers are, sized by the measure you choose
## What this shows
A map of consignees (receivers) and shippers with a table beside it. Each dot is a customer. Dots are placed from the position TMW sends with the orders; where TMW has none, the address is looked up and the dot is placed from that.
## Reading the map
- **Heat Zones** shows how concentrated the activity is around each point.
- Faded green dots are still waiting for their address to be found, and sit at the city until then.
- Click a dot for the customer's figures. The table lists the same customers with month-over-month changes.
## Filters
Customer Selections, Date Selections, Currency, Distance, Basemap and View work as on the other Customer Summary reports.
> Revenue / MT counts every order as at least 35 MT, and a group's rate is its revenue over the sum of its orders' floored weights.
> If a dot is in the wrong place, the Geocode Status page lists addresses that could not be found, and the GPS Location Cross-Reference page can set a manual position for a customer.

=== cs-failures | Geocode Status | Which customer addresses have been placed on the map
## What this shows
Every consignee and shipper address from the orders, with whether it has a position.
Failed :: The address lookup could not find it. It needs fixing at the source (the Likely reason column suggests what).
Geocoded :: A position was found, or TMW sent one with the order.
Pending :: Not looked up yet. It is tried again on the next run.
## Notes
- An address whose orders carry a position from TMW is not looked up at all, so it never appears as failed.
- Click a column heading to sort. The tiles at the top filter the list.

=== cs-errors | Error Reports | Orders with data problems that distort the other reports
## What this shows
Lists of orders that look wrong, such as orders with 0 miles, orders with no or very low line haul, and orders whose shipper or consignee is missing an ID or city.
## Using it
- Fix the cause in TMW. The order drops off the list after the next Orders refresh.
- Revenue per tonne is shown so unusually high or low orders stand out.

=== cs-accessorials | Accessorial Analysis | Wait time, unloading, cancelled loads and other extra charges
## What this shows
True accessorials: the charge lines on orders that are not tax, fuel, minimum or line haul. Charges on separate S invoices are included under the order they belong to.
## Using it
- Charge and Include choose which charge codes and which source (on the order, or an S invoice) are counted.
- Customer Selections and Date Selections work as on the other Customer Summary reports. Dates are the order's delivery date.
- Every view has its own address, so you can bookmark it or send it to someone.
> S invoices that could not be linked to an order are listed on the Unlinked S-invoice Charges page.

=== cs-open | Open Orders | Orders still in progress, with stage, driver and tractor
## What this is
Every CBS order since 2025-01-01 is now loaded whatever its status. This page lists the ones that are not finished yet, and can add the other stages.
## This page
Stage :: In Yard (not planned yet: TMW's 23:59 placeholder time, so no ETA or late flag is shown), Open (planned or under way, not completed), Completed (not yet transferred to invoicing), Transferred, No invoice, Cancelled, or All. Open is selected to start.
Filters :: Bill To and Status pick lists, the same date selections as the other Customer Summary pages (applied to the delivery date; Today to start, then This Week (Monday to Sunday), This Month, a year, or a custom range, so orders with no delivery date yet do not show), and the Stage buttons.
Groups :: Click the By buttons to group the orders. The order you click them is the order of the groups, and each button shows its number. Click a button again to remove it, or No Grouping to list all the orders. Click a group to open it, click a column heading to sort, and + All / - All open or close everything. Export to CSV saves the orders behind the current filters.
Status :: TMW's own status: Available, Planned, Dispatched, Started, Completed, Cancelled.
Delivery appt :: From the order's last delivery stop. A fixed time shows as 09:00, a window (earliest and latest differ) as 06:30 – 18:30, and only a latest time as by 18:30, with the date when it is not today. No appt only when the stop has no appointment.
On time? :: If the delivery is done (even on an order dispatch has not completed yet) it uses the arrival TMW recorded: On time with the minutes early, or Late with the minutes. If it is not done yet it compares the estimated arrival with the appointment: Late is after it, At risk is under 60 minutes to spare, On time is 60 minutes or more. Cancelled orders show nothing. In Yard orders show a grey In Yard and are never counted as At risk or Late.
Arrival / ETA and Basis :: Done deliveries show the actual arrival. For a started order with a truck, the estimate uses the tractor's latest GPS position (a ping under 3 hours old): the straight-line distance to the consignee times 1.25 for roads, at 45 miles per hour. With no recent ping it uses when the truck left the pickup (or the leg start) plus the leg's loaded miles at the same speed, never earlier than now. Orders not started, or with nothing to estimate from, use TMW's planned arrival. Basis says which. It does not know traffic, hours-of-service breaks or unloading queues, so treat it as a guide. The All, Late, At risk and On time buttons filter by it, and the On time? grouping button groups by it.
Precut orders :: An order with no driver, tractor or trailer on any of its legs and no pickup number is a precut order: it will be given to a driver later. It is not In Yard and not Open, so this page leaves it out completely. An order with a pickup number but no driver, tractor or trailer is an open order waiting to be assigned: it shows as Open with On time? Awaiting asset, and is not counted as At risk or Late.
BOL and Pickup # :: The TMW reference numbers (several are joined with a semicolon). The search box above the table looks at them, and at the order, customer, driver, tractor, tank and product, and works together with the All / Late / At risk / On time / Awaiting asset buttons.
> Dates and times on stops not yet delivered are planned times from TMW, not actual ones.
> Live orders refresh every 15 minutes (the full reload is once a day at 04:30). Data as of shows the latest refresh, in red when the 15-minute refresh has not run for 45 minutes.

=== cs-unlinked | Unlinked S-invoice Charges | S invoices that could not be matched to an order
## What this is
S invoices are TMW miscellaneous invoices carrying extra charges such as wait time, unloading or a cancelled load. The Orders refresh links each one to its order using the original order number in the remark, otherwise the same bill of lading and bill-to.
## This page
Lists the charges that could not be linked. They are in no customer report, so someone has to match them by hand in TMW, or accept that they stand alone. Once an invoice has the original order number in its remark, it links on the next refresh.

=== executive | Executive Summaries | One-page summaries to read at a glance and print
## Available summaries
Operations :: Customer revenue, accessorials and fuel for a month, quarter or year to date.
Maintenance :: PM and annual safety completion and status, and open work orders.
Both print on one landscape letter page.

=== executive-operations | Executive Summary: Operations | Customer revenue, accessorials and fuel
## What this shows
One page for the month, quarter or year to date you pick, with the same period a year earlier beside it.
- **Customer** is line haul revenue from the Customer Summary orders.
- **Accessorials** are the true accessorial charges.
- **Fuel** comes from the Fuel Summary Report.
## Good to know
- The figures are read live from the same sources as those reports, so they always agree with them. $ / MT uses the same 35 MT per-order minimum as the Customer Summary reports.
- If you cannot open one of those reports, its column says so instead of showing a figure.
- Use your browser's print (landscape, letter) for a paper copy.

=== executive-maintenance | Executive Summary: Maintenance | PM and annual safety activity
## What this shows
One page for the month, quarter or year to date you pick.
- PM items completed, and how many were on time, from the PM History.
- PM and annual safety status, and open work orders, at the end of the period, from the daily maintenance snapshot.
## Good to know
- The snapshot history starts the day the nightly capture was first scheduled. The current month uses live numbers when there is no snapshot yet.
- There is no repair cost in the database, so maintenance cost is shown as not available.
- Use your browser's print (landscape, letter) for a paper copy.

=== admin-roles | Manage Roles | Role cards on the Home page
## What this is
A role is a card on the Home page that opens its own page of cards, so each person lands on what their job uses. Dispatch, Payroll Team, Safety, Maintenance Team and Ownership start here; rename them or add more.
## Setting one up
1. Pick the role at the top.
2. Tick the pages that belong on it: a whole section (its card opens the section) or single reports from inside a section.
3. Type a number beside each ticked page to set the order, then Save.
4. Tick Show the driver days-off calendar if people in this role should see it on Home and add or edit days off. Without it only people who can open Payroll see it.
5. Give people the role on Manage Users (a person can hold any number of roles).
## Good to know
- A person who holds one or more roles can open only what those roles include: the pages ticked, everything inside a ticked section, and their role pages. Everything else is blocked, even by typing its address. People with no role keep the old rule (everything open unless blocked in Manage Permissions), and administrators see everything.
- Blocks in Manage Permissions still apply on top, and a blocked page does not show on the role's page.
- Administrators see every role card so they can check them.
- Hiding a role takes its card off Home for everyone without losing its page list.

=== role-dispatch | Dispatch | The pages picked for this role
## What this is
The pages an administrator picked for this role. Renaming the role or changing its cards is done under Manage Roles (administrators only).

=== role-payroll | Payroll Team | The pages picked for this role
## What this is
The pages an administrator picked for this role. Renaming the role or changing its cards is done under Manage Roles (administrators only).

=== role-safety | Safety | The pages picked for this role
## What this is
The pages an administrator picked for this role. Renaming the role or changing its cards is done under Manage Roles (administrators only).

=== role-maintenance | Maintenance Team | The pages picked for this role
## What this is
The pages an administrator picked for this role. Renaming the role or changing its cards is done under Manage Roles (administrators only).

=== role-ownership | Ownership | The pages picked for this role
## What this is
The pages an administrator picked for this role. Renaming the role or changing its cards is done under Manage Roles (administrators only).

=== what-if | What If | Scenarios for how brokers are charged and paid
## Pages
Broker Chargeback Scenarios :: Ways of charging brokers for fuel side by side, plus the Amrize contract surcharge check by month.
Broker Rate Scenarios :: What brokers would be paid on the same orders under the current rate table and four increases.
Broker Pay Scenarios :: What brokers would really take home from the pay sheets under each rate increase and way of charging fuel.
## Good to know
Nothing here changes any data: these pages only read, so they are safe to experiment with.
> These pages used to sit under Fuel Reporting. Their page access settings moved with them.

=== fuel | Fuel Reporting | Fuel purchase, consumption and cost reporting
## Reports
Fuel Summary Report :: Fuel and distance by unit and period, with the purchases behind each row.
Fuel Comparison :: Two to four filter sets side by side over one date range.
Fuel Pricing :: Where fuel prices are entered.
Fuel Price History :: The price trend over time.
Broker Chargeback :: What each Broker-owned truck should be billed for fuel.
Broker Chargeback Scenarios :: Different ways of charging brokers for fuel, side by side.
Fuel vs Telematics :: Fuel and distance from the tax records against telematics.
Location Cross-Reference :: Standard names for the fuel purchase locations.

=== fuel-summary | Fuel Summary Report | One row per unit, fuel type and month
## What this shows
The fuel tax grid: distance, fuel and fuel economy for each unit and period. Click a row to see the fuel purchases inside that unit and period.
## Costs
Internal Cost :: Fuel priced at the company rate for the purchase location.
External Cost :: Fuel priced at what was actually paid at outside locations.
Combined Cost :: Internal plus external.
The difference columns compare them. Order Fuel Surcharge is the surcharge billed on the orders.
## Filters
Asset Selection and Asset Details limit the units, Date Selections picks the period, Purchase Location limits the purchases, and Distance, Fuel and Fuel Economy choose the units shown.
> Prices come from the Fuel Pricing page: the price with the latest start date on or before the purchase date applies.

=== fuel-compare | Fuel Comparison | Two to four filter sets side by side
## What this shows
Each slot is its own selection of units (owned, make, model, year, cab, engine). The page shows their totals and a monthly trend together over one shared date range, then a truck-by-truck breakdown.
## Using it
- Pick the dates once; set up each slot's filters; compare totals and the trend line.
- Metric chooses what the trend line plots.
- The figures are the same as the Fuel Summary Report for the same filters.

=== fuel-pricing | Fuel Pricing | Where fuel prices are entered
## How it works
One row per price change: a start date, a location and a price. For a given purchase date and location, the row with the latest start date on or before that date applies, so a price stays in effect until you add a newer one for that location. A broker rate can sit on one row for months.
## Good to know
- Edits save automatically as you leave a field.
- Only one price per location per start date.
- The history table shows the FCA's own published fuel surcharge % next to the FCA Weekly price: TL (truckload, 10,000 to 54,999 lb), Hvy TL (55,000 lb or more) and LTL (under 10,000 lb), for the same week. They come from the weekly FCA email (dbo.FuelPriceFcaDetail, loaded by the fuel import) and show a dash before the first week on file.
- The price trend chart can also show those three FCA % lines: tick FCA TL %, FCA Heavy TL % or FCA LTL % in the metric list at the top right of the chart. They are off by default. When one is ticked, a second scale appears on the right side of the chart in %, and the dollar scale stays on the left. Hover over the chart to see the % for each week.

## External Stations
The External Stations button on the Summary by location tile opens what outside suppliers charge at each station, cheapest first. Ultramar's and Petro-Canada's (PetroPass) Ontario and Quebec stations are loaded. Pick one supplier in the list at the top right of the table.
- Petro-Canada lists its prices before sales tax. HST, or GST and QST, is added here so both suppliers compare.
- The supplier, province and product you pick apply to both tiles.
- The price is the one on the last day of the chosen dates that has prices. Average and Low - high cover all the chosen dates. Stations we filled at in those dates are in bold.
- These prices are only for looking up and checking. They do not change the prices on this page, Broker Chargeback or broker pay.
- Our purchases against the price reports compares what we paid per litre with the report. A difference of more than 10 cents on a purchase is shown in red at the top. Ultramar's are on Data Health too.
- On Sunday and Monday, Saturday's prices are used. Ultramar's report lists higher ones for those days, but Monday's fills were billed at Saturday's price.
- Stations the report lists with no tax are left out. Their prices are not real pump prices.
- A purchase is compared once its price and that day's report are both loaded. Petro-Canada's lists start Dec 24, 2026, so earlier diesel cannot be compared. DEF can, because its price has been the same since before then.
- Petro-Canada's purchases are not on Data Health yet.

=== fuel-pricing-history | Fuel Price History | The fuel price trend over time
## What this shows
A chart and table of the prices entered on the Fuel Pricing page, by location, for the dates you pick. Read-only. Prices are changed on the Fuel Pricing page.

=== fuel-broker-chargeback | Fuel Broker Chargeback | What each Broker-owned truck should be billed for fuel
## What this is
A billing-ready statement for the trucks marked Broker in Vehicle Assets. Each purchase is priced at the Broker rate for its location instead of the company rate.
## Reading it
- Yard and cardlock purchases are billed at their own Broker rates.
- A unit whose union contract sets its own fuel prices is billed at those instead (Local 879 from November 22, 2026: yard $0.80, cardlock $0.85). Fuel Summary's Broker cost and the Fuel dashboard follow the same rule.
- Company Rate, Broker Rate and Difference show each purchase; Total Owed and Total Difference add them up per unit and period.
- Order Fuel Surcharge and Total Recouped show what the orders already covered.
## Filters
Date Selections, Broker Unit, Unit Status and Domicile choose the trucks; Fuel, Distance and Fuel Economy choose the units shown.

=== fuel-broker-scenarios | Broker Chargeback Scenarios | Different ways of charging Broker trucks for fuel, side by side
## What this is
The same fuel and the same orders for the dates you pick, charged six different ways, so the plans can be compared before one is chosen. Change a setting above the table and the figures update at once; Load reads a new date range.
## The plans
Today: Broker rates :: The Broker Yard and Broker Cardlock rates on Fuel Pricing, or the union contract's own prices for a unit that has them, as on Broker Chargeback.
At our cost :: What the fuel cost us: the yard rate at our yards, the price actually paid at a cardlock (the FCA price for the week of the purchase when none was recorded).
Cost plus :: Our cost plus the cents per litre typed above.
Surcharge rebate :: Cost plus, then a rebate. The brokers are charged our fuel cost plus the cents per litre typed under Cost plus, then given back (rebated) part of the fuel surcharge billed to customers on the orders each unit delivered, as a lower rate per litre. The box is the share of the surcharge we keep (75 means we keep 75% and give 25% back). With the surcharge we are paid, we are left with the markup plus the share we keep.
Flat per litre :: A single price per litre for all fuel bought. Type the price above to see it.
Flat yard / cardlock :: Two flat prices per litre: one for fuel bought in our yards and one for fuel bought at a cardlock. Type both above to see it. Because it has two prices, its column is split in two (yard and cardlock) where the figures differ: the setting, litres, charge, rate per litre and our cost. The surcharge and left over are for both together.
## Reading it
- Charged to brokers is what the plan would bill; Charge less cost is that minus what the fuel cost us.
- Net is the charge, plus the order surcharge we bill customers, less our fuel cost. Brokers pay vs today shows how much more or less the brokers would be billed than now.
- Unit Status limits everything to active or inactive Broker units, from the Active column on the asset list (Vehicle Assets). It only appears when some Broker unit is inactive. A unit with no value counts as active.
- Location limits everything on the page to the Broker units whose terminal (Domicile on Vehicle Assets) is the one picked. It only appears when the units have a terminal entered. The contract surcharge check at the bottom is not affected by it.
- The Show row above the plan table picks which plans appear. Unticking a plan takes it out of every table on the page.
- Each plan has its own colour in every table, so the scenarios can be told apart. Left over and Net also show the percent of our fuel cost in brackets.
- Broker trucks by unit (the Detail table) shows each plan by month or by unit. Click the By buttons to group the Detail table (Unit, Month, and Location when the units have a terminal entered). The order you click them is the order of the groups, and each button shows its number; click one again to remove it. No Grouping lists every unit and month on its own line. Click a row (or Expand all) to open it into the next group, and finally into the unit or month lines. The Location column shows each unit's terminal, since costs differ by location. Collapse all rolls everything back up. Click a column heading to sort by it (click again to reverse); the months or units opened under a row are sorted the same way. Under each plan, Charged is what the broker is charged and Left over is that plus the surcharge we bill, less our fuel cost. Orders are matched to a unit by Delivery Tractor and placed by their pickup date; fuel by purchase date.
## If the fuel price changes
Type a Fuel price change % above (for example 30 or -25) to see every table with the fuel price moved by that much and held for the period. The If the fuel price changes table (above the admin fee tables) lists a range of prices from -40% to +100% side by side, with what each plan would leave over. Click a row to see every table below at that price; click it again to go back.
Our fuel cost :: Moves with the price, yard and cardlock.
Surcharge :: Moves by the contract formula (fuel portion x change in price / base price, on the line haul), using the fuel price chosen in the contract section. Untick surcharge moves with price to hold it. This applies the Amrize formula to all orders, as an estimate. With the Contract customer box empty there is no formula to use: the surcharge stays as it was billed on each order and the tick box is switched off.
Broker and flat rates :: With Broker and flat rates move too ticked (the default), today's Broker Yard and Cardlock rates and the flat prices typed for plans 5 and 6 move by the same percent as the fuel price. Untick it to hold them where they are. Plans 2 to 4 follow our cost either way.
> The dates loaded are used as the volume for the year ahead. Nothing is forecast: it only shows what a different price would do to the same fuel and orders.
## Company trucks
Company trucks :: Units marked Company (Owned) on the asset list, shown next to the Broker trucks so you can see how much of the company fuel cost the admin fee would pay.
Location (Company trucks) :: Where the truck is parked at the end of its shift: for each Company truck, the location of its last GPS ping each day in the dates above, and the one it was at most often (with how many days that was). If there is no GPS data it shows the Domicile from the asset list.
Still to cover :: Company fuel cost less the fuel surcharge billed on the orders those trucks delivered.
Admin fee pays :: Each plan's left over, as a percent of the company fuel cost and of the cost still to cover. Follows the Location, Unit Status and fuel price settings.

## Admin fee
What each plan leaves over, shown as the admin fee it would make. In every plan we are paid the fuel surcharge by the customer, so it always counts. Left over is the broker charge plus that surcharge, less our fuel cost, and the Admin fee % is the left over as a percent of our fuel cost. Change the markup, share or flat price above to try other settings, and untick a plan in the Show row to take it out. Rate charged per litre is what each plan would charge the broker per litre. By month and plan shows it for each month (pick Rate per litre, Amount charged or Admin fee %): plans 2 to 4 follow our fuel cost, so their rate moves with the month.
## Customer contract surcharge
The fuel surcharge rate on an order is set by its pickup date (the day the driver arrived at the pickup). Every order on this page, in the date range and in its month, is placed by pickup date, and the contract check prices each pickup day at that day's fuel price before adding the days up by month. An order with no pickup times uses its delivery date.
The Amrize (Lafarge) contract sets the fuel surcharge from the price per litre: a 25% fuel portion of the rate moves with the price against a base of $0.90, so the surcharge percent is fuel portion x (price - base) / base, continuing the same way above and below the contract's table. The section compares that percent, applied to the line haul, with the surcharge actually billed each month. Choose which price to use (FCA cardlock, a yard, the Broker cardlock price or one you type); a month uses the average of the price in force each day. Contract customer is found by the words in Bill To, separated by commas. The CPI box covers the contract's yearly rate adjustment: each May 1 the freight rates move by the Ontario CPI change without energy (the latest 12 months against the 12 before), times a factor of 0.75 when it is an increase. The CPI change for each May 1 is filled in from Statistics Canada's Ontario all-items-excluding-energy index (the Bank of Canada page only carries national series), worked out as the contract describes: the average of the 12 months to April against the 12 months before. It is downloaded again about once a week, or with Refresh now, and you can type over a box to try another figure. If the web server cannot reach the internet, type the CPI change for each May 1; the box shows the adjusted rate and the index, and the monthly table then shows the index, the line haul per tonne (choose the weight unit the orders use) and the surcharge billed as a percent of the line haul before the adjustments, so it is clear whether the customer's surcharge is worked on the adjusted or the unadjusted rate. The base and the portion can be changed if the contract changes; the Heidelberg and CRH contracts can be added when they are available.
The CPI adjustment and the order-by-order surcharge check are on the Amrize Contract Check page (Fuel Reporting). Here the contract price is the FCA price worked out the same way: the average of the FCA weeks that touch the previous month.
> Nothing is saved on this page. Amounts are not converted between currencies.

=== fuel-amrize-contract | Amrize Contract Check | Checks the FCA price, the CPI rate adjustment and the fuel surcharge on every Amrize order
## What this is
Three checks on the Amrize (Lafarge) contract, from the data: the FCA fuel price for each month, the yearly freight-rate (CPI) adjustment, and the fuel surcharge billed on each order against what the contract formula gives. Orders are placed by pickup date (the day the driver arrived at the pickup).
## 1. FCA price by month
The last column, FCA TL %, is the average of the FCA's own published truckload surcharge % for the weeks counted, for reference next to the contract's own %, which is worked out from the price.
FCA publishes a price for each week (Monday to Sunday). Which weeks count in a month is set at the top (default: any day of the week falls in the month, so the week of Mon Sep 28, which covers Sep 28 to Oct 4, counts in September). Orders picked up in a month are priced at the average of the weeks that touch the previous month, so the October price is the September average. Example: Aug 31 212.4, Sep 7 209.9, Sep 14 223.2, Sep 21 230.7, Sep 28 242.8 gives 223.8 cents per litre for October. The table lists the weeks counted for each month, the average and the contract surcharge %. Only the FCA weekly prices are used, never the monthly rows.
Contract surcharge % :: Fuel portion x (price - base price) / base price, with the portion (25%) and base ($0.90) set at the top.
So far :: The latest FCA week does not reach the end of that month yet, so the average is of the weeks available.
## Amrize's sheet compared with ours
Amrize's own surcharge sheet (month, price per litre, surcharge %) is held on the page (amrize-sheet.php) and compared month by month. Amrize math puts their price through the formula to check their surcharge %; Our price is the average of the FCA weeks in our data; the last three columns show which way of counting the weeks (any day of the week in the month, the week's Wednesday in the month, or the week's Monday in the month) reproduces their price. The week rule can be changed at the top. Billed - Amrize compares the surcharge billed on the orders with their %. The weekly prices of the sheet are also compared with ours under the table.
## 3. Freight-rate adjustment (CPI)
On May 1 the freight rate moves by the change in the average Ontario CPI without energy over the latest 12 months (May to April) against the 12 months before. The factor (0.75) is applied to an increase; a decrease is applied as it is. The table shows both averages, the change, the applied change, the cumulative index since May 2024 and an example rate per tonne. Open "The 24 index values" under the table to see every month used. The index comes from Statistics Canada table 18-10-0004-01 (Ontario, all-items excluding energy), refreshed about weekly; a CPI change can also be typed at the top to try another figure.
## 4. Fuel surcharge by month
For each month: orders, line haul, line haul per tonne, the CPI index, the FCA price and contract surcharge %, the billed % (surcharge / line haul), the difference in points, the most common billed %, how many orders match within the tolerance, and the dollars billed against the contract. Billed % of pre-CPI line haul shows the surcharge against the line haul before the CPI adjustments.
## 5. All orders
One row per completed order with its billed %, the contract % for its pickup month, the difference and a Result (Matches, Differs, No line haul, No price). Filter to the orders that differ, search by order or customer, and click a heading to sort. That week's % is for reference: what the FCA price of the week of the pickup would give.
> Nothing is saved on this page. Amounts are not converted between currencies. If the latest FCA week is more than 14 days old a notice shows.


=== fuel-broker-rates | Broker Rate Scenarios | What brokers would be paid on the same orders under the 21-Oct-2026 rate table and four increases
## What this is
Takes the completed orders in the pickup date range and prices each one four ways against today's rates. An order is placed in a 10-mile band by its Billed Miles (pickup to delivery) and paid that band's rate per tonne on its weight, with a minimum of 35 tonnes (change it at the top).
## The five rate columns
Current :: The table's current $ per tonne.
+$0.25 / +$0.35 :: Every band raised by that amount.
+3.10% :: Every band raised 3.10%.
+3.10% then +1.60% :: The 3.10% rates raised a further 1.60% (that is how the last column of the table works out).
## Orders
Broker trucks only (default) uses the Delivery Tractor to find Broker units, as on Broker Chargeback Scenarios; All trucks prices every order. Orders with no miles, or over 650 miles, have no rate in the table and are counted but not priced.
## Group by
Month (pickup date), Unit or Distance band. Show can switch the columns to the increase over Current.


=== fuel-broker-pay-scenarios | Broker Pay Scenarios | What brokers would really take home under each rate increase and way of charging fuel
## What this is
Starts from the real broker pay sheets (Payroll > Broker Pay), one per unit and pay period end, and shows what the broker's net pay would be under the rate table increases from Broker Rate Scenarios combined with the fuel plans from Broker Chargeback Scenarios.
## How a scenario is worked out
Net under a scenario = net pay as paid + change in line pay - (fuel charged under the plan - fuel deducted on the sheet).
Change in line pay :: Each payment line is matched to its order by order number (Billed Miles, Total Weight, 35 tonne minimum by default), placed in its 10-mile band, and moved by tonnes x (scenario rate - Current rate). So Current is exactly what was paid. Lines with no matching order, no miles or over 650 miles stay as paid.
Fuel plans :: As deducted on the sheet (the Fuel deductions); Today: Broker rates (the sheet's diesel litres, yard litres at Broker Yard and road litres at Broker Cardlock on each purchase date, or at the union contract's own prices for a unit that has them); a flat $ per litre; a flat yard and cardlock $ per litre (add the flat plans under Scenarios). Fuel price change % moves the first two.
Other pay and deductions :: Hourly, bonus, weekend pay and every deduction other than fuel are as paid. Amounts are before HST.
Adding and removing scenarios :: Open Scenarios at the top. Tick or untick the table's rate columns and fuel plans, remove ones you added, and add your own: a rate scenario is dollars per tonne added, then a percent, then another percent, in that order (rounded to the cent at each step, as the table is); a fuel plan is a flat $ per litre, a flat yard and cardlock $ per litre, or Broker rates plus $ per litre. Apply scenarios reloads the page; the choice is in the web address, so a bookmark keeps it. Current is always the base, even when it is not shown.
## Tables
Net pay matrix :: Every rate table against every fuel plan, in dollars and as the change from net pay as paid.
By unit :: One rate table and fuel plan at a time (picked at the top). Click a unit to open its pay sheets; Lines shows every payment line against the rate table (paid, table price at Current, and the line under each increase).
## Not here
Fuel Surcharge, At our cost and Cost plus plans from Broker Chargeback Scenarios are not part of this report.

=== fuel-broker-pay-fuel | Broker Pay Fuel Check | Fuel on the broker pay against the fuel records
## What this is
For one pay period, each broker unit's fuel on the pay sheet beside the fuel purchase records for the same dates, in litres and in dollars.
## Choosing the time
Year and Month narrow the pay periods on offer, and Pay period picks one of them or, left on All periods, every period in the chosen year and month (all of them if neither is chosen). With more than one period each unit is one row: pay-sheet litres and deductions are added up across the periods, against the fuel records for the whole span from the first period's start to the last period's end. With nothing chosen the latest pay period shows. Terminal, Unit, Company and Driver filter the units the same way as on Broker Pay (the lists only offer what is on the pay in the chosen periods); choosing a Unit opens its side-by-side view. Clear filters returns to the latest period.
## Reading it
- Pay Sheet L is the diesel litres listed on the broker pay; Records L is the litres in the fuel purchase records from the day after the previous pay period to the period end.
- Deducted is the fuel taken off the pay (before HST). Broker Cost is the records' litres at the Broker Yard or Broker Cardlock rate, or at the union contract's own fuel prices for a unit that has them (Local 879 from November 22, 2026).
- A positive $ Diff means more was deducted than the Broker rate would bill. Ded. $/L and Broker $/L show the rates behind it.
- DEF is shown from the pay sheet only; it is not in the fuel purchase records.
- Note only: a pay-sheet line that was only a note on the pay (for example, a reminder to take the fuel on the next pay, with nothing deducted) can be marked Note only in the Check column. It is then left out of the totals, the matching and the Missed summary, and listed under the table with Undo. Marking it needs the Merge permission, and a re-import of the workbook means marking it again.
## Expand and Collapse
Each tile (By terminal and By company, Units, Deducted on the pay, and the pay sheet with its fuel records) has an Expand button. It makes that tile fill the page and hides the others; Collapse brings them back. Expanding Units shows every column instead of the condensed list.
## Terminal
The unit's Domicile on Maintenance > Vehicle Assets; the filter appears once a unit has one.
## Flags
Litres differ and Dollars differ use the Flag litres over and Flag dollars over boxes. No fuel records means fuel was on the pay but nothing was found for the unit.
## Unit detail
Click a unit to see its purchases side by side in one table: a purchase on both sides shares a row (marked Matched), and one on only one side shows a placeholder on the other (Pay sheet only or Record only). On the unit view, From and To dates show that unit over any span (up to about a year) instead of one pay period: every pay-sheet purchase and fuel record in the span, each pay period's fuel and DEF deductions, and diesel and DEF totals. Back to the pay period returns to the single period. A pay-sheet purchase is matched to a fuel record on the same day with litres within 0.5. Highlighted rows have no match on the other side. DEF bought on a fuel card shows in the fuel records too, so it is matched like diesel (same day, litres within 0.5) and its record sits beside it; DEF bought at the yard is not in the records and reads against the pay sheet only. DEF is priced at the Broker Yard rate. The fuel and DEF deductions (amount before HST) are listed at the bottom of the same table, under the pay-sheet columns, with their own total to compare against the Cost total above. The page title, filters and column headings stay in place while the table scrolls. On the Diesel total row, the Cost under the pay sheet is what the pay sheet actually took for fuel (before HST), shown against the Broker-rate cost of the records: litres and dollars show red where the two sides differ (litres by more than 0.5, dollars by more than $0.50) and are left plain where they agree. On Broker Pay the Fuel lines in the Deductions table turn red under the same test. DEF is charged at the same rate as the fuel on that pay sheet (the Fuel - Yard deduction per yard litre), whether it was bought on the road or in the yard, so it is marked only when the DEF deducted is not that rate times the DEF litres. The Cost on each purchase row is only the litres at the matching record's rate.
## Tax records
The Units list shows a Tax records line. The card file is what gets matched to the fuel tax grid, so it says how many unit-months in the dates match the grid and which differ (Show detail lists them, each unit opens its page). Purchases from the daily feeds (PetroPass, Stinson, Esso and the yard pumps) that are not on the card file yet are counted and listed there too, and a unit's page marks each one "feed". Once the card file arrives they join the card file and are checked against the grid with the rest.
## Missed summary
The Missed summary tab lists every truck and pay statement with fuel missed on one side or the other. Diesel only.
- **Missed on pay**: purchased (in the fuel records) but not on the pay sheet, priced at the Broker rate.
- **Missed in fuel records**: on the pay sheet with no fuel record, priced at the Broker rate on its date.
- Purchases are matched the same way as on the unit page (same day and litres within 0.5 L, split purchases, hand merges).
- Rows marked "(no statement)" are purchases in a pay period when the unit had no pay statement.
- Show picks both, missed on pay only or missed in fuel records only; the cards, tables and Excel export follow it. Click a truck or a pay statement to see its missed purchases, and click a heading to sort.
## The Check column and tick boxes
The last column of the unit table says how each purchase was matched.
Matched :: The pay-sheet purchase and the fuel record are the same purchase (same day, litres within 0.5 L).
Matched, record dated :: The same purchase, but the fuel record is on a different day than the pay sheet shows (a mis-keyed date, up to 7 days).
Merged by hand :: You matched the two yourself with the tick boxes. Unmerge puts them back as two separate rows. Linking never changes a figure: the pay sheet keeps the litres that were charged and the fuel record keeps the litres that were pumped. When the record has more litres, the row shows "100.00 L not charged" with the dollars at the record's broker rate, and the total of these appears under the table as Still to charge. When the pay sheet charged more, it shows as over-charged.
Pay sheet only :: On the pay sheet with no fuel record. This is "missed in fuel records", priced at the Broker rate on its date.
Record only :: In the fuel records but not on the pay sheet. This is "missed on pay".
On previous pay / On next pay :: The record was paid on the pay sheet of a neighbouring pay period, so it is not missing.
Record (date) (previous or next period) :: The pay-sheet purchase matches a fuel record dated in the previous or next pay period.
Mark correct :: On a row that points to another pay period (the two rows above): fuel was charged on this pay from another period and that is right. Click Mark correct and that record counts toward this pay's totals (and leaves the other period's), so the Diesel total stops showing a difference and the unit stops being flagged on the Pay period list. The row then says correct, with Undo. After re-importing a workbook, mark these again.
DEF :: A DEF purchase. DEF is on the pay sheet only, so it has no record to match.
- A tick box appears only on Pay sheet only and Record only rows, and only for people allowed to merge. Tick one Pay sheet only row and one Record only row that are really the same purchase (usually a keying error in payroll, such as the wrong day or litres), then click Merge selected. They are saved as one matched purchase, so they stop counting as missed, in the totals and on the Missed summary.
- The Merge selected button stays greyed out until exactly one of each is ticked.
- Fuel on the wrong unit: a fuel record can sit on the wrong unit (the driver bought a new unit, or the card was on the wrong truck). On every fuel record row, for people allowed to merge, a tick box sits in the Check column (Record only rows use the same box that merges). Tick the records and click Move selected to another unit, then choose the unit from the list (only units that exist can be picked) and give a reason if you like. A card purchase with no fuel-detail record can be moved too. The unit can be a broker unit or a company truck. The new unit is put on the fuel record itself (a fix listed in the fuel transaction fixes), so it holds through every fuel refresh and every other fuel report sees it. Each record then counts for the new unit: it leaves this unit's totals and shows on the other unit's page. Records that were moved before this change, and Hide, still show marked moved from 823 with a Put back button.
- Hide it: the unit list also has "Hide it: a leftover duplicate". Use it when the same fuel is already on the right unit (for example the fuel tax import relocated it to 844 and the pay sheet matches there), so the copy left on this unit is not a real purchase. It leaves this unit's totals and shows nowhere; the line under the table lists it as hidden, with Undo move.
- Undo move: on the new unit's row, and in the line under the table that lists what moved off this unit, puts the record back on the unit it was bought on. Moves are kept with who made them and when.
- Only this page and the broker fuel flags follow a move. Fuel Transactions, Fuel Summary and Broker Chargeback keep reading the unit on the purchase until the Data side reads the move table.
> Red rows and totals are where the pay sheet and the fuel records disagree: litres by more than 0.5 L, dollars by more than $0.50.

## Limits
Deductions exist only per pay period, so the dollar comparison is per period. This is pay data: restrict the page in Manage Permissions.

=== fuel-transactions | Fuel Transactions | Every fuel purchase and yard draw, from one table
## What this is
One list of all fuel: what trucks bought (PetroPass, the card file, yard pumps, the yard sheet, invoices) and what went into or out of the yard tanks (the tank monitor). It reads dbo.vFuelTransaction, so every other fuel report can agree with it.
## Reading it
- Source says where the row came from. Direction is Truck (fuel into a truck) or Tank (fuel into or out of a yard tank).
- Only counted rows add up. The same purchase can arrive twice, for example a daily row and later the monthly card file row, and only one of them is counted. Tick Show uncounted duplicates to see the others, shown in grey italics.
- Click a heading to sort, again to reverse. The Monthly summary tab adds the counted litres and dollars up by month, direction, site, product and source.
- HST and PST (PetroPass, from the pricing report) are sales taxes added on top of the price; they show in the bar and as columns, and the Monthly summary tab lists them by month. FET, PRT, carbon and urban tax are already inside the price, so they are shown for information and never added.
## Good to know
Up to 5,000 rows are listed. The totals in the bar above cover every matching row, not only those listed.

=== fuel-cards | Fuel Cards | Every fuel card and who has really been using it
## What this is
One row per fuel card, built from the purchases themselves, so each fuel import keeps it current. PetroPass cards follow the driver, Esso and Stinson cards follow the truck, and the yard pump fobs are either a vehicle or a driver. It reads dbo.vFuelCardUsage, and a card opens into dbo.vFuelCardUnit, dbo.vFuelCardCheck, dbo.FuelCardHistory (Esso, Ultramar and Petro-Canada) and the card's purchases from dbo.vFuelTransaction.
## Reading it
- The newest use is first. Click a heading to sort, again to reverse. Pick a supplier or card type, tick Used in the last 90 days, or type a truck, a driver or the last digits of a card.
- An amber row has a Flag: 2+ trucks means more than one truck bought on the card in the last 90 days; Not on listed truck (or assigned truck) means the last truck is not the truck the Esso card list or the Stinson assignment gives it. Assigned truck says where it comes from: List is the supplier's card list, Learned and Manual are how the Stinson assignment was made.
- Company: the page opens on Cooney Transport. Cooney Transit is another company that fuels at our yard; pick it, or Both companies, at the top. A yard fob counts as Transit when more than half its fills are by a driver the pump system has down as (Cooney Transit). The numbers in the bar follow the company you pick. Nothing is removed from the data, and Fuel Reconciliation is not affected.
- Status: an Esso, Ultramar or Petro-Canada card shows the status from that supplier's weekly list: Active, Inactive, (Ultramar) Canceled or (Petro-Canada) Not listed. Petro-Canada's list only has cards with a driver, so Not listed means the card was taken off it. For Ultramar and Petro-Canada the card list driver is who they have the card down for. A card with no list status (Stinson, yard fobs and cards not on a list) counts as Active if it bought fuel in the last 90 days and Inactive if it did not. Hover over a status to see which rule gave it. The Status filter at the top right uses the same rule, so it covers every supplier.
- Other trucks and Other drivers :: anyone besides the last truck and driver who bought on the card in the last 90 days. Blank means nobody else. Click the card for the full list.
- An Inactive Esso card is not flagged. Esso cards flip between Active and Inactive as the 30-day auto-disable comes and goes.
- The page is four tiles: the card list on top, and under it Trucks and drivers, Card checks and history, and Purchases. Click a card and the three lower tiles fill in for it, with no reload: the trucks and drivers that have used it, any card checks, its card-list history (Esso, Ultramar and Petro-Canada) and its purchases. Clear empties them. Expand makes one tile fill the page.
## Good to know
Card numbers show in full, so give this page only to people who should see them (Stinson cards may show as 0185 until the full number comes in). A card is opened by a short code in the address, never by its number. Up to 3,000 cards are listed; the numbers in the bar above cover every card that matches.

=== fuel-declined | Declined Fuel Cards | Every fuel card swipe refused at the pump
## What this is
The refused swipes from Ultramar's authorization report and Petro-Canada's Declined Transaction Report, as soon as a report is loaded. Esso and Stinson don't give us one, so their declined cards don't show. Petro-Canada's card alerts are here too.
## Reading it
- The top box has one row per card and reason: how many swipes, the last one, the unit number the driver keyed (Ultramar only) and the station. The lower box lists every swipe.
- Choose a supplier at the top, or click the boxes above the lists: all of them, cards with no fill since they were refused, cards that worked since, possible misuse, card alerts, or one supplier. Click a box again to turn it off.
- Driver is looked up in the driver list (Lists > Driver Assets) and written one way, whatever the supplier's report has. A name not on the list shows as the supplier wrote it, tidied.
- Filled up since? says whether the card has worked after its last refusal. No, in red, means the driver may still be stuck, or has used another card.
- Possible misuse :: a card with 3 or more wrong PINs in a day, or tried after it was turned off. It is often just a forgotten PIN or an old card, so call the driver first.
- Clear :: you looked into it and it isn't fraud. The card leaves the red bar, Possible misuse and Data Health, and gets a green Cleared tag (hover for who, when and the note). It stays in the lists. If the card is refused again it comes back by itself. Undo takes the clearing back.
- If it is fraud, use Check charges and mark the charges there.
- Petro-Canada alert :: the purchase went through, but Petro-Canada flagged it as unusual in its Exception Monitoring Report, such as a card used again after 6 months or more. Petro-Canada only sends the report when it has something to flag.
- Truck at the pump :: for each alert the trucks' GPS is checked at the time of the purchase. Green: the card's truck was at the station, so it is probably fine; it stays in the list but not in the red bar or Data Health. Red: the truck was somewhere else, another truck was there, or GPS can't tell. Ask the driver, then Clear it, or use Check charges if it is fraud.
- The station's position comes from where our trucks stood at earlier fills there, so a station we have hardly used can't be checked.
- Check charges opens Fraud Charges with that card's purchases, from 90 days before the refusals to a week after, so you can see how the card is normally used. It and Clear show only if you may open that page.
- Inactive card :: the card is turned off at Ultramar. Turn it on, or give the driver another card.
- Invalid Secure ID :: the secure ID (PIN) keyed at the pump didn't match the card's.
- User Entry Timeout (PetroPass) :: the driver took too long at the pump's screen. The card itself is fine.
- Card Invalidated (PetroPass) :: the card is turned off at Petro-Canada.
- Invalid Driver ID (PIN) (PetroPass) :: the PIN keyed was wrong.
- For PetroPass, Filled up since? looks at the purchases loaded from its daily reports, so a fill from today may not show yet.
- Ultramar to and PetroPass to are the days of the newest swipes loaded. A refusal after that isn't here yet.
## Good to know
A red bar on Fuel Reporting shows the cards declined in the last 7 days to everyone who may open this page. It goes away by itself after 7 days. Clear on a line of the bar does the same as Clear here (only if you may open Fraud Charges).

=== fuel-fraud | Fraud Charges | Mark fraudulent fuel charges so they drop out of all reporting
## What this is
When a fuel card is misused, find each charge here and mark it as fraud. A marked charge is left out of the fuel reports, totals and reconciliation, and shows only in the Marked as fraud box on this page. Marking is saved in dbo.FuelTransactionFraud (sql/276), and the fuel views read that table.
## Marking a charge
- The top box lists purchases from dbo.vFuelTransaction. Pick the dates, a source (PetroPass, CardFile, YardPump and so on) or type a card number, truck, driver, station, city or document number to narrow it down.
- Station is where the fuel was bought. Days since is the number of days since the card was used before, in the dates chosen.
- When the list holds one card, a Pattern line sums it up: how many visits, at which stations, between which times and for which trucks. A station visited only once by a card with 5 or more visits is shown in amber.
- Type card and the last digits, such as card 0170, to see only cards that end in those digits.
- To find charges by their ID, type the ID or a range such as 54655-54664 in the search. A range ignores the dates and the uncounted-duplicates tick box and lists those rows, with the ID in the first column. Tick the box in the table heading to tick them all, type a reason, and click Mark as fraud.
- Click a column heading in either table to sort by it, and click again to reverse. Dates, times, litres and amounts sort in order, not alphabetically, and blank cells always go last.
- Tick the fraudulent charges, type a reason, and click Mark as fraud. A reason is required. It is kept with your name and the date.
- Marking a charge also marks the other rows of the same purchase (the daily row and the monthly row that duplicates it), so the charge cannot come back into the reports when a monthly file replaces the daily one. The stat bar shows how many duplicate rows are also hidden.
- A greyed italic row is an uncounted duplicate; it only shows when Show uncounted duplicates is ticked.
## Undoing it
Tick a charge in the Marked as fraud box and click Unmark. It goes back into the reports straight away, with its duplicates.
## Good to know
Card numbers show in full, so give this page only to the people who should mark charges.
- Marking or unmarking runs the Data side's dbo.usp_FuelFraudApply straight away, so the fuel reports change at once. If that fails the page says the reports will change within the hour, when it runs on its own.
- Each marked charge keeps its own copy of the card, date, litres, amount and document. The Match column shows how it was found in the current fuel data: by its ID, by its details, or Not found. A Not found charge may still be counted in the reports, so check it.
- Left out of reports: Fuel Transactions, Fuel Reconciliation, the monthly fuel summaries, Fuel Cards, the fuel purchase records (dbo.vFuelDetailNet) and the unit tax grid (dbo.vFuelTaxDataNet, whose litres are net of fraud) that Fuel Summary, Broker Chargeback, the broker pay checks, Fuel vs Telematics and the Driver Log read. The yard pump litres on Yard Tanks, Yard Dips and Deliveries and the Fuel Overview come from the fraud-free yard pump rows. Until the Data scripts have run, those pages read the old tables and still count the charges.

=== fuel-reconciliation | Fuel Reconciliation | Do the fuel channels agree, month by month?
## What this is
Each month, the daily feeds (card transactions, yard pumps) are compared with the monthly card file and the tax grid. This page lists the months, how much matched, and how much is left to look at. Click a month to open it; a month shows as five tiles (Month proof, Channels, Exceptions, Trucks, Yard tanks), and Expand on any tile fills the page with it.
## Reading it
- To review above zero (amber) is what still needs someone's eyes.
- Channels shows what each source supplied. Greyed rows have no daily feed, so only the monthly file is expected.
- Exceptions lists Daily only, Qty differs and Cost differs purchases. Monthly only rows are hidden unless you ask for them.
- Trucks compares fuel bought with fuel burned; red is more than 10% either way. Yard tanks shows each tank's variance in litres.
## Closing a month
Mark reconciled when the exceptions are explained. Close month locks it in and is only allowed once the monthly card file is in. Reopen if something turns up later. Each change records who made it.

=== it-deliveries | Data Check | What each feed should send, and what actually came in
## What this shows
Every feed that is expected to deliver (imports, reports, telematics, backups), with what arrived and when. The grid has one row per feed and one column per day; weekly and monthly feeds fill the days they cover. It refreshes every hour at 15 minutes past.
## Reading the colours
- Green is received. Amber is late, with how late (+45m). Grey with an outline is still waiting, with the time it is due.
- Red is missing, failed, empty or partial; hover the cell for the reason (a partial one shows how many came, such as 12 of 30). Hatched grey means nothing was expected that day.
- A feed that comes every few days has a single bar across the row: it shows the next one due, and the text says when the last one came.
## Using it
- Click a cell to see the files, reports or telematics days behind it: when each arrived, how many rows, the result, and the import's log line.
- Click a feed name to show only that feed. The task number opens that task in Job Activity.
- The table under the grid has one row per feed: the latest result, the last one received, the next due, and received / late / problems for the last 7 and 30 days. Click a heading to sort.
- Amber with a warning sign means the file or data arrived, but the import logged a real warning when it loaded (routine ones the Data chat ignores, such as skipped duplicates, do not count). Hover or click the cell to read the warning. A grid with no amber, red or waiting cells means everything loaded cleanly.
- A dot in a green cell means that day's data was loaded later than its date (a catch-up load); the pop-out says how many days later. ×2 means two separate uploads on a day none was expected. A task's file row (the import ran) sits next to its data rows (each day is there).
- Date selections work like Job Activity: Custom, Today, Yesterday, Last 7 days (the default), Last 14 days or This month, or type two dates. The grid shows at most 120 days.
- Inactive feeds are hidden; choose Show inactive feeds to see them greyed, with the reason.
## The dashboard at the top
- The banner answers the whole question: All good (green) means your data loaded and is correct; otherwise it says how many things need you, amber for things to check and red for things to fix.
- The tiles count the items per area: Imports, Reports, Telematics, Backups and Correctness. Click a tile to show only that area; click it again to show all.
- Needs you lists only what you have to act on, one line each: what, when and why. Details opens the days behind it (or the warning lines, or the Data Health item). Files not here say whether you forgot to copy them or they were never sent; empty or failed files are listed by file name so you can fetch and copy a correct one (if a good copy came in later, it drops off).
- Real warnings from the last 2 days are listed (routine ones on the ignore list are not). Correctness is the open Data Health list, High severity by default; the Dashboard selector in the filters shows High and Medium or all severities.
- Feed health (top right) counts the feeds by the Data chat's verdict: Failed, Overdue, Behind, Learning, OK. Click a count to list just those feeds. The verdicts are learned from each feed's own history; nothing here needs a schedule or rule from you.
- Feed status: one row per feed, in a box for each type (Backup, Import, Report, Telematics); each box scrolls on its own and has an Expand button. Health and the Why line come from the Data chat as given. It shows when the import last ran, the last file or load and its result, the newest complete data day, and how far behind that is against the feed's usual gap. Failed and Overdue come first; Learning means not enough history yet. Overdue and Behind feeds also appear in Needs you. Refreshes hourly at :15.

- The 14-day strip by area is green when every feed that has data that day is covered, amber when a day only has early data, red when a file for the day failed, grey when there is none.
- Click a feed name in the grid to see only that feed (the dashboard hides for a single feed). The old Job Activity, Warnings and Data Health pages stay as detail behind the links under the list.
- Day: pick an earlier day to see the Overview as it stood up to that day (what was wrong, files received, activity). It shows the data as it is now, so a file replaced since is not shown; Correctness items and feed health are today only. Failed or stalled runs and rejected rows not yet reviewed appear in Needs you, from the run record.

## The other tabs
- Calendar: the day-by-day grid (feeds down, days across). A day is green when it is covered, amber when it only has early data (rows from before the day ended, not counted yet), red when a file for it failed, blank when nothing is there. Whether a blank day matters is the Data chat's call: see Health and Why under Feed details. Click a cell for the files behind it, a feed name to show only that feed.
- Files received: every file, report and data load received, newest first, with its result, rows and what the import said. Filter by period, feed, kind and result; click a feed for that import's details; Export CSV.
- Import details (from any feed name or row): the feed's health and reason, the files and rows received that day, how the same task's other sources did that day, and the log lines the task wrote around then.
- Exceptions: empty or failed files, real warnings and errors from the task log, and feeds the Data chat judges Overdue or Behind, in one list. Routine warnings on the Data chat's ignore list are left out. Search, filter and Export CSV.
- Validation: the correctness checks (the same list as Data Health) with their open items (items cleared with a note don't count, and a check that is turned off shows Disabled), and each data source with the days it covers and when it last loaded, so a source that stopped is easy to see. A source is late when its feed missed the schedule set on Settings, the same verdict as Feed status and Data Health (point at the result to see why); a source with no schedule is late after 2 days. Tank deliveries only get a row when fuel is dropped, so a gap there shows No new delivery instead of late.
- Reporting: how each feed has been doing, worst verdict first (from the Data chat), with the number of days in the last 7 and 30 that were covered, had a failed file, or only had early data, and the most common empty or failed messages. Export CSV.
- Rejected rows: where an import is recording its runs (Gate first, Fuel Yard next), each row it rejected is listed under Exceptions with the reason, the field and value, and the original line. Resolve opens a box to mark the row Reviewed, Corrected or Ignored with a note (needs edit access); Open reopens it. Rows are kept 1 year; open ones until resolved. Other exceptions are cleared on Data Health with a note.
- Import runs: one row per file or report processed, in a box for each type with its own scroll and an Expand button. Complete: every row accounted for, none rejected. Partial: every row accounted for, some rejected. Failed: the file could not be read or saved, or the counts do not add up. Runs start from each import's go-live date; only imports the Data chat has switched on appear here (Gate so far); every other file, and all earlier history, is on Files received, which updates hourly. Export CSV downloads the list.
- Server health: the hourly check of the LAMP server and of the Intranet's own pages. Red means fix, amber means check, green passes. Patching shows security updates waiting, whether automatic updates ran, whether a restart is needed, and how long PHP and Debian will keep getting security fixes. Configuration shows the firewall, open ports, the HTTPS certificate expiry, security headers, the settings file and disk. Activity counts failed logins and errors in the last 24 hours. The secure-coding scan reads every page for pages with no login, queries built from request data, unescaped output, raw error text, risky functions, leftover backup files and scripts loaded from other sites; pages changed in the last 7 days are marked NEW, so a new page can be checked the day it is uploaded. An item you have reviewed can be accepted in /etc/intranet/health-accepted.txt. It follows the OWASP Top 10 as a guide; it is not a certification. Red items also show under Needs you on the Overview. The Run now button asks the server to scan straight away instead of waiting for the hourly run; the page reloads with the new results in about a minute. It needs the one-time setup in tools/health-run/README.md; until then it says so.
- Job activity: every scheduled task, import and export from the task tables, in a box for each type with its own scroll and an Expand button. Each task shows its result against its own schedule (Failed, Overdue, Due, Never run, OK or Disabled), the server, the schedule and the last run. Click the tiles to narrow the boxes to one result; every box stays. Open a task to see its runs for the dates under Run history, one row per run from the Data chat (Result: Running, OK, Warning, Failed or Stopped, with its reason, the seconds it took and its error and warning counts, all shown exactly as the Data chat gives them; a run with no end that a later run replaced shows as Failed or Stopped, past days included), and open a run to see the log lines it wrote. Warnings, today counts the real warnings logged since midnight and opens them on Exceptions; routine ones the Data chat ignores are left out. Administrators also see a Disable / Enable button on each task (run sql/189 first); it only changes how the Intranet reports the task, the job itself keeps running.
- Runs: for imports that record them, Files received links to Runs with row counts, one line per file processed. Received must equal Inserted + Updated + Rejected + Duplicate + Skipped, otherwise the run is Failed. Complete means every row is accounted for and none rejected; Partial means every row is accounted for and some were rejected; Failed means the file could not be read or saved, or the counts do not add up; Running becomes Stalled after 2 hours. Duplicate means already loaded (a month-to-date file is mostly duplicates, which is normal); Updated means an existing row was completed; Skipped means deliberately not loaded. Import details shows the counts, the file's hash, size and archive path, a parent run when the same failed file was dropped again, and the rules checked.

## Settings tab
- Import configuration lists every feed the Data chat watches. Edit changes only the feed's name, category, Active flag and a note; Save shows the reason if something is wrong and nothing is saved otherwise.
- There is no schedule here: when a file is expected is learned by the Data chat from each feed's own history, and any exception to that comes from the Data chat. Task, kind and match are shown for reference and are set by the Data chat. New feeds come from the Data chat too.
- There is no delete. Untick Active to stop watching a feed; it stays in the list, greyed, with its history.
- History shows each change: who, when, and the settings before and after. The other pages pick up a change by the next hourly run (:15).
The list of expected feeds is kept by the Data chat (dbo.FeedExpectation).

## Run now
- The Run now button at the bottom of the left menu recalculates the import status straight away, instead of waiting for the next hourly run at :15. It shows on the Overview, Feed status, Import runs, Files received, Exceptions, Validation, Calendar and Reporting pages, and reloads the page when it finishes.
- It can take a minute. If another run is already going it says so; try again in a minute. A message that the procedure is not on the database yet means the Data side has not added it, and the status keeps refreshing hourly.
=== it-data-health | Data Health | The morning work list: what is wrong with the data today
## What this shows
Every data check the Data chat runs each night, and everything it found. The top lists the checks that need attention; checks that are OK are collapsed. Below is one work list of open items, with the high severity ones showing first.
## Using it
- Click a check name to list just that check's items. Click an item (for example Truck 854) to shows its detail where there is one (the old Data Coverage page is retired). A task or import warning (for example Task 7 Gate Data Import) opens that task's run history in Job Activity, with its log lines one click away.
- Write a note and press Clear to take an item off the list (for example, left before he was paid). It comes back if the problem changes, because the item's message carries the date or count that defines it. Choose Include cleared or Cleared only to see them; Reopen puts one back.
- Days open and Reopened show how long a problem has stood and whether it has returned.
- Fuel checks: the Fuel checks button beside Run checks now shows only the checks with Area Fuel and their items (click it again to see every area). The item types are Fuel card, Invoice, Delivery and Report. A fuel card opens the Fuel Cards page on that card, an invoice opens Yard Tanks and a delivery opens Yard Deliveries, on the item's date when it has one. The checks refresh every night about 05:20 and with Run checks now.
## Broken and Error checks
Broken means the check found more than it is allowed to list, so nothing went on the work list. Treat it as a bad check, not as work. Error means the check's SQL failed. Both show their message at the top.
The list is rebuilt every night about 05:30, after the coverage refresh.
## Run checks now
The Run checks now button under the stat bar runs every check straight away instead of waiting for the night run, and the Re-check link at the end of a check's row runs just that one. A full run can take a minute or more: the page shows how long it has been running and reloads with the new results when it finishes. Busy means a run is already going, so wait and try again; nothing is retried for you. If it says the run did not answer in time, it may still be going: reload in a minute.

=== it-phone-calls | Phone Calls | The UCX phone system's calls: ring groups, who answers, extensions, search
## What this shows
Every call on the E-MetroTel UCX phone system for the dates chosen. The records are loaded each morning at 05:00 for the day before, so today's calls appear tomorrow and nothing here is live. The Data through tile shows the last day loaded.
## The tiles
- Inbound calls, with Answered as a share of them, Missed (nobody picked up) and Voicemail or menu (the caller reached the menu or voicemail and no one answered). Avg talk time is for answered calls. Outbound and Internal calls are counted separately.
## The four tiles
- Summary: the first tile has a switch: Ring group, Day, Day by group, or Weekday. Ring group lists inbound calls per ring group (Dispatch, Safety and so on), answered and missed. Day lists each day in the dates: inbound calls, answered, missed, voicemail or menu, answered %, and the outbound and internal calls. Day by group shows the inbound calls each ring group took each day, one column per ring group (the eight busiest, then Other) with a Total; click a number to list those calls in Call search. Weekday adds up each day of the week across the dates and shows the average inbound calls a day, so a week with two Mondays is not compared unfairly with one that has a single one. The busiest weekday is marked and is the first one selected; days not loaded yet are not counted. Click a weekday to list those calls in Call search and see who answered on those days. Click a row to fill Who answered and Call search. Dates and times show the day name, for example Fri Dec 11 5:50 PM.
- Who answered: for the ring group or day clicked, each person who answered with their calls, share, total and average talk time, and below that the hours of the day (calls, answered, missed, voicemail or menu). For a day it needs dates of about three months or less. Time to answer is not in the data.
- By extension: calls answered and placed and talk time for each extension. Names and departments come from the phone extension list; a blank Department can be filled in on that list.
- Call search: every call in the dates, newest 300. Search by name, extension or ring group in the box at the top (press Enter, or click away). The Calls list at the top limits it to missed inbound calls, voicemail or menu, or answered. Click a call to see its legs: a ring group call has one line for each extension it rang, with how each ended.
- Pills filter every tile. Click a pill at the top (Inbound calls, Answered, Missed, Voicemail or menu, Outbound, Internal, or Avg talk time for answered calls) and all four tiles show only those calls; the pill is outlined, and clicking it again clears it. The pills' own numbers don't change. Ring groups, who answered and the hours are inbound only, so Outbound and Internal leave them empty and show the placed calls by extension. The two lists at the top do the same and stay in step with the pills: All directions / Inbound / Outbound / Internal, and All calls / Missed (inbound) / Voicemail or menu / Answered. Use them together, for example Outbound and Answered.
- Call search also follows what you click in the tiles. A ring group or day in the Summary, a person or an hour in Who answered, or an extension, lists just those calls in Call search. Show all in its heading clears it.
- By extension follows the same clicks: a ring group, a day, a weekday or an hour of the day. Its answered and placed counts are for those calls only, and its heading says which. A ring group is inbound only, so no calls are placed for it.
- Click a call to see its legs. When someone picked up, the other extensions that rang show "Also rang" instead of NO ANSWER or BUSY. A call counts as Missed only when no one answered it.
- Call search: Name is the person or company at the other end, for every direction (inbound caller, or the person called on an outbound call). Placed by is the extension that made an outbound or internal call. Calls with no number show Anonymous.
- Click a column heading in any tile to sort by it; click again to reverse. Expand shows one tile at full size.
## Phone numbers
Outside phone numbers show only their last four digits. People who have the Phone Calls - full numbers page in Manage permissions see the whole number and can search by number. Counts, names and extensions are shown to everyone with the page.
## Counting
A call is counted once, however many extensions it rang: a day can have several hundred lines in the phone log but far fewer calls.

=== it-phone-calls-detail | Phone Calls - full numbers | Whole phone numbers on the Phone Calls page
## What this is
A permission only. Anyone who has it sees whole outside phone numbers on the Phone Calls page and can search by number; everyone else sees the last four digits. It opens the same page.

=== fuel-dashboard | Overview | Is our fuel under control, and where do I look?
## What this shows
Headline figures for the dates chosen, a bar for every truck's engine L/100 km, a list of trucks and, on the right, charts for the whole fleet or the one truck you pick. Everything comes from the engine and the purchases; the gauge estimates stay on the Fill-ups page.
## The tiles
- Litres into trucks and Fuel cost, each against the same number of days just before. Click for the transactions.
- Fleet L/100 km is the engine's fuel per 100 km across all trucks that report it.
- Bought vs engine is the litres bought for the fill-ups seen against the engine's fuel for the same trucks. Near zero means the pump, card and supplier records can be trusted.
- Fill-ups, no purchase lists the fill-ups with no yard, card or supplier purchase matched.
- Trucks to look at counts trucks more than 15% off the engine, or reporting no fuel level.
## Picking a truck
- Click a bar, a row in the list, or a bar in the last chart to open that truck; click it again, or Back to whole fleet, to go back. Truck in Asset Selections does the same.
- Click a chart's title to enlarge it; click again or press Esc to go back.
- Bought vs engine % is amber beyond 15% and red beyond 30%. Click a heading to sort the list.
> Trucks with no engine fuel or no fuel level cannot be checked and are named under the first chart, not shown as zeros. Weeks start on Monday, so the first and last weeks may be partial.

=== fuel-telematics-compare | Fuel vs Telematics | What the tax records say against what the trucks reported
## What this shows
For each unit and period, the distance and fuel from the fuel tax records beside the same figures from telematics: trip distance and fuel from the truck's computer, and distance from the GPS odometer.
## Using it
- Flag variances at or above sets how big a difference is highlighted.
- Tax period overlapping picks the periods to compare; Unit, Owned and Unit Status limit the units.
- GPS odometer switches the GPS distance source on or off.
> A large variance usually means a missing or mis-keyed fuel purchase, a unit swap, or a telematics gap.

=== fuel-location-xref | Fuel Location Cross-Reference | Standard names for fuel purchase locations
## What this is
Fuel purchases arrive with the location name as the supplier typed it. This page maps each raw name to a standard name and a supplier type (Internal or External), so the pricing and the reports group them correctly.
## Entering names
- Type a standard name next to any raw purchase location. It saves automatically when you leave the field, and the Fuel Summary Report shows it in place of the raw location straight away, including for later purchases at that location.
- Set each location's supplier type (Internal or External) in its own column.
- Tick several rows to give them one standard name at once.
- A location with no matching purchases can be removed.
- The page opens on Unmapped names.
## Coloured dots
Dot :: Another raw name in the list is spelled almost the same (one letter apart, or two if they start with the same four characters), so the two may be one location, such as KINGSTON and KINGSTN. It is only a hint: nothing is changed.
No dot :: No other name is that close. Longer variations are not caught, such as KINGSTON and KINGSTON ONTARIO, so look for those yourself.
Same colour :: Close names share a colour, but there are only six colours and they repeat. Sort by Raw location and compare the ones near each other.
## Export SQL and Applied
Export SQL is a separate, optional step. It downloads an UPDATE script for every mapped, not-yet-applied name, for someone to review and run against the database to rewrite FuelDetail in place, and marks those rows **Applied**. Applied rows stay as a grayed-out record, and editing a standard name clears its Applied status.
## Reading the counts
Total :: Every raw location in the fuel detail.
Mapped :: Locations with a standard name.
Unmapped :: Locations still to be mapped.
Applied :: Names whose export script has been generated.

=== gate | Gate Reports | Gate entry and exit activity and carrier name cleanup
## Reports
Gate Activity Report :: Each truck's time on site, from the gate scans.
Company Cross-Reference :: Standard names for the carriers in the gate log.

=== gate-activity | Gate Activity Report | Trucks in and out of the gate
## What this shows
One row per visit with the in and out times, duration and company. The gate log has one row per scan, so each in is paired with the matching out.
## Reading it
- **Still on site** is a visit with an in scan and no out scan yet.
- **Unmatched** is a scan that could not be paired.
- Group by company or truck to see events, trucks and average duration.
## Filters
Asset Selection, Date Selections and View choose what is listed. The Columns button shows or hides columns.

## Driver
The gate log does not record the driver. The Driver column is the driver the Drivers list has for that truck number today, so an old visit shows the truck's current driver. Pick a driver or truck in Asset Selection, or find one in the search box, to narrow the list.

=== gate-xref | Gate Company Cross-Reference | Standard names for carriers in the gate log
## What this is
The gate log carries the company name as it was typed. Map each raw name to a standard name so the Gate Activity Report groups the same carrier together. The mapping is used for reporting only and does not change GateData.
## Entering names
- Type a standard name next to any raw carrier name. It saves automatically when you leave the field.
- Tick several rows to give them one standard name at once.
- Same as raw gives each ticked row its own raw name, for names that are already right. Rows that have a standard name are left alone. Check the coloured dots first.
- A name with no matching gate-log data can be removed.
- The page opens on Unmapped names.
## Coloured dots
Dot :: Another raw name in the list is spelled almost the same (one letter apart, or two if they start with the same four characters), so the two may be one company, such as ZED TRANSPORT and ZED TRANSPRT. It is only a hint: nothing is changed.
No dot :: No other name is that close. Longer variations are not caught, such as 2361830 and 2361830 ONTARIO INC., so look for those yourself.
Same colour :: Close names share a colour, but there are only six colours and they repeat. Sort by Raw name and compare the ones near each other.
## Export SQL and Applied
Export SQL downloads an UPDATE script for every mapped, not-yet-applied name, for someone to review and run against the database, and marks those rows **Applied**. Applied rows stay as a grayed-out record, and editing a standard name clears its Applied status.
## Reading the counts
Total :: Every raw name in the gate log.
Mapped :: Names with a standard name.
Unmapped :: Names still to be mapped.
Applied :: Names whose export script has been generated.

=== it | IT Reports | Reports for internal IT use
## Reports
Login Activity Report :: Who logged in, from which machine, and for how long.
Job Activity Report :: Scheduled tasks, imports and exports in one list.
Driver Assets :: The driver list and each driver's terminal and status.

=== it-logins | Login Activity Report | Logins and logoffs paired into sessions
## What this shows
The login log has one row per login and one per logoff. They are paired into sessions with a duration.
## Reading it
- **Still Open** is a login with no logoff yet.
- **Unusual** flags a session that looks unlike normal use (see the Flags column).
- Group by user or machine to see sessions, total time and average duration.

=== it-drivers | Driver Assets | The driver list
## How it works
One row per driver. Emp # is the permanent identifier and can't be changed once saved. Truck is the unit number (matches Vehicle Assets). Terminal is the driver's home terminal, which the On-Time Delivery report uses for its Home Terminal filter.
- Emp #, Terminal, Truck and Driver stay in view when you scroll to the right.
Vac. Hire :: The hire date that counts for vacation and the company pension, for a driver who moved from another division and keeps the earlier date. Leave it blank when it is the same as Hire Date. The vacation and pension checks on Payroll > Driver Pay use it; Years, probation and the rest go by Hire Date.
Lead :: Under Pay info. Yes marks a lead hand, who is paid $1.00 an hour over the union contract rate. The contract check on Payroll > Driver Pay uses it. The Lead hands tile lists them.
## Driver IDs: one place
Emp # :: The employee number. It identifies the driver here and is not the ID used on orders or GPS.
Pay book, Pay name :: Which payroll workbook pays the driver (DRI or WEST) and the driver's name exactly as on that workbook (the box suggests names not linked yet). Saving links the driver to their Paymate employee (matched by Emp #, which is the TMW driver ID) so the pay check can compare the workbook with what Paymate paid. If a driver has no Paymate employee yet, saving says so. The Pay not linked pill counts only drivers with Type Company, or no Type yet. IC, IC Employee and Driver Service drivers are not on those workbooks, so they don't need a link.
PNet ID :: The ID the driver signs in to the ELD with (what the GPS data carries as DriverIDAlpha). Enter it here once; other reports use it from this table.
Last TMW move :: The latest completed stop on a TMW order for this driver (matched on the PNet ID, which is the TMW driver ID) in the last 3 years. Pickup stops use the pickup driver, drops the delivery driver. A dash means no completed stop found.
Last GPS :: The last day the GPS data shows that PeopleNet ID. A red "none" means the ID is set but no GPS records exist under it, so it is probably mistyped. Blank means no PeopleNet ID has been entered yet.
> Filter by Year of hire or Year of last day to find groups of drivers (for example everyone who left in 2019); choose (blank) for drivers with no date. Status is set to Active by default, so change it to All drivers to see former drivers.
> To remove a driver completely (for example old rows added by a data load), use the red x at the end of the row and confirm. It cannot be undone; to keep a driver's history set a Last Day instead. A Service Driver ID Map row linked to the driver is un-linked.
> Service driver (contract) drivers are matched to this list on the Service Driver ID Map, which takes the driver ID (PeopleNet ID column) from here.
## Leaving drivers
Drivers can't be deleted. Enter a Last Day instead: Works becomes NLE and the driver is marked terminated once that date arrives.
## Calculated and saved
- Age and Years are calculated.
- Edits save automatically as you leave a field.
## Access
> The page contains personal information. Keep access restricted.

=== maintenance | Maintenance | Maintenance reporting
## Reports
Annual Safety Status :: When each unit last had its annual safety and when the next is due.
Annual Safety History :: Every annual safety work order.
PM Status :: Each unit's preventative maintenance items and how far through each interval it is.
PM History :: Every preventative maintenance work order.
Inspections :: Driver pre-trip, inter-trip and post-trip inspections, open defects and their repair status.
Vehicle Assets and Trailer Assets :: The unit lists.
Missing Assets :: Units in the maintenance data that are not in the asset lists.
## Where the data comes from
The maintenance data is loaded nightly from the maintenance system (TMT). A unit that is missing from the asset lists is left out of the reports until you decide on it in Missing Assets.

=== maintenance-inspections | Inspections | Driver vehicle inspections (DVIR) from Platform Science
## Where it comes from
Platform Science sends every pre-trip, inter-trip and post-trip inspection, the defects found and each defect's repair status as maintenance works on it. The inspection service (Task 19) reads them about every minute. History starts 2026-10-29; there is nothing earlier. Times shown are Eastern. Platform Science test logins (driver ELD TEST, units Instinct and test) are left out.
## All defects
Every open defect, plus repaired and closed ones for 7 days after the repair was confirmed (older ones stay in Unit history). Open defects come first, then major first and the oldest. Stage: Open means nobody has acted on it; Updated means maintenance is on it (in transit, scheduled, in progress or waiting for parts); Awaiting driver means maintenance says it is repaired but no inspection has confirmed it yet; Repaired means the repair was confirmed (by the driver, because a later inspection listed it as inactive, or because the unit's next inspection no longer listed it); Closed means won't repair, or Platform Science dropped it with no repair update. A red badge 'Marked repaired 2×, still reported' means maintenance marked it repaired but a later inspection still listed it as active; the Stage filter has a 'Repair not accepted' choice for these. First reported shows who reported it first and when Platform Science says it was found; Last reported shows who reported it on the latest inspection that listed it, and when. Days open counts from then to confirmation (or today). Status is the newer of the latest repair update and the status on the unit's latest inspection. Days open counts from when it was first reported. Filter by tractor or trailer, major only and the city of the last inspection. (repairs only) means maintenance updated a defect from an inspection that is older than the service, so who reported it is not known.
Unit numbers are as Platform Science has them (2365, not 2365T or TK). A defect stays open or updated until maintenance marks it repaired or won't repair. Click a defect row for its history: every inspection that listed it (date, time, pre/inter/post, driver, city, status and the driver's comment, with the earliest marked First report), then its repair updates (when, who, role, status, comment, repair order). The Driver shown is the driver, or the inspector when Platform Science sends no driver (it only fills the driver while the person is in a driving status: Driving, On Duty (Driver) or Yard Moves). Driver activity counts by that person. In a defect's repair updates (and on Unit history), an update followed by another from the same person within 2 minutes is hidden (maintenance often saves twice a few seconds apart, first with the repair order and then as Repaired); click Show all updates to see them, with seconds. Platform Science carries an open defect onto the unit's later inspections under the same defect, so Times reported is how many inspections listed it. Counts start from 2026-10-29, so an older defect can show fewer reports than Platform Science does.
## Who has the unit (TMW)
The last column on All defects and on Inspections, and a line at the top of Unit history, show who has the unit in TMW right now so maintenance can follow up with that driver. It shows only when a TMW leg with that unit has started and not finished: the driver, since when, the order and where it is going. A dash means the unit is not on a started leg. Tractors are matched on the leg's tractor and trailers on its trailer; a trailing T or TK is ignored. The driver's phone number comes from the driver list (Driver Asset Info), matched on the TMW driver ID or the name, and shows only when the list has one. On Inspections the column is who has the unit now, not who had it when it was inspected. It is only as current as the Orders refresh (live orders and legs every 15 minutes), and a planned leg that has not started is not counted.
## Other open work orders
Under Repair order on All defects, "Also open" lists any other repair orders in TMT on the same unit that are not Closed or Canceled, with their status and days open, so they can be repaired at the same time. Click one to open it. Closed defects do not show it.
## Inspections
Pick a day (today by default). Click an inspection to see its defects, the driver's comment, the photo link and the repair history on it.
## Unit history
Type a unit as Platform Science has it (2365, not 2365T; trailers 453, 513). Shows that unit's defects, its inspections and every repair update.
## Driver activity
One row per driver per day for the dates picked: pre-, inter- and post-trip counts, the average time taken, inspections under a minute and defects found. Post-trip, no pre-trip flags a day with a post-trip inspection and no pre-trip; use the Show list to see only those days or only the very short inspections.
## Grouping and filters
The Group by buttons above the table nest the rows: click a button to add a level, click it again to remove it, and the order you click is the nesting order (the number on the button). On All defects, Driver is the person who reported the defect. Groups start collapsed; click a group to open it, or use Expand all. Each group shows how many rows it holds. The arrow at the right of the blue bar hides or shows the filters.
> A red banner means the inspection service has not checked in for over 45 minutes (it checks in every 15), so what is shown may be out of date.

=== maintenance-annual-safety | Annual Safety Status | One row per unit
## What this shows
When each unit last had its annual safety, when the next one is due, and how far through the year it is.
Interval :: Length of the cycle (365 days for an annual safety).
Utilization :: How much has been used since the last one (days since the last safety).
Utilization Balance :: Interval minus Utilization. Negative means overdue.
Due % :: Utilization divided by Interval. 100% is due; over 100% is overdue.
Due Date :: Last safety plus the interval.
## Open work orders
Annual In Shop shows units that have an open work order with an unfinished annual safety section. Open the row to see the work orders, their shop, priority and work items.
## Filters
Safety Status, Unit Type, Unit Status, Annual In Shop and Find Unit.

=== maintenance-annual-safety-history | Annual Safety History | Every annual safety work order
## What this shows
When each annual safety was opened, completed and closed, how long since the previous one, and whether it was late. It always shows the whole history, with no date picker.
## Job Status
Open, Pending, Completed, Closed or Canceled. Use Completed and Closed for the completion history.
## Notes
- Only work orders still in the maintenance system appear, so a unit's history starts when the system does.
- Days Late is the completion date minus the previous completion plus the interval.

=== maintenance-pm-status | PM Status | One row per unit and PM item
## What this shows
Each unit's preventative maintenance items, when each was last done, when each is next due and how far through its interval it is. Works like Annual Safety Status.
Interval :: Length of the cycle, counted in the Meter's unit: days for DAYS, miles for ECM and ODOMETER (each figure shows days or mi). A row with no Meter has no PM schedule yet, so it has no Interval or Utilization.
Utilization :: How much of the Interval has been used since it was last done: days since for a DAYS PM, miles run since for an ECM or ODOMETER PM (the sum of the meter readings after the last-done date, so an ECM replacement does not upset it). A PM with both uses the higher percentage. It comes from TMT through the nightly PM refresh, not from this page.
Meter :: DAYS, ECM (the engine computer's odometer) or ODOMETER: what Interval, Utilization and Remaining are counted in.
Utilization Balance :: Interval minus Utilization. Negative means overdue.
Due % :: Utilization divided by Interval. 100% is due; over 100% is overdue.
## Filters
Status, Unit Type, Unit Status, PM Type, Activity, Meter, Shop, Open Work Order and Find.

=== maintenance-pm-history | PM History | Every preventative maintenance work order
## What this shows
One row per work order and PM item: when it was opened, completed and closed, how long since the previous one, and whether it was late. It always shows the whole history, with no date picker.
## Filters
Unit Type, Unit Status, Component, Owned, Job Status, Timing, Other Open WO and Find.
## Group by
By Unit, By Unit Type, By Component and By Owned give one summary row per group. Click any summary row to see that group's work orders; use Back to summary to return, or Show all to drop the filter and keep every work order.
> Days Late applies to day-based items. Due % at completion is the late measure that works for every kind of item.

=== maintenance-trailers | Trailer Assets | One row per trailer
## How it works
One row per trailer number. Number is the permanent identifier and can't be changed once a row is saved; remove and re-add instead. Type and Owned suggest the values already in use but accept new ones (the database may still reject a value its rules don't allow). Edits save automatically as you leave a field.
## Disable and Remove
- Disabling a trailer hides it from lists elsewhere without losing its row. Show disabled lists them again.
- Remove deletes the row permanently.
## Good to know
Axles is entered by hand; the nightly load never changes it.
- Last TMW move is the latest completed pickup or drop on a TMW order with that trailer, in the last 3 years. It is read only. Empty moves and yard moves with no order don't count, and a dash means no completed stop was found.

=== fuel-card-register | Fuel Cards | The fuel card register: who holds each card, which truck, its status, and what needs attention
- One row per fuel card (PetroPass, Ultramar, Shell, Stinson, Esso). Only the last 6 digits of a card number are ever shown.
- The register is loaded from the office's card workbook. Editing cards on this page is not built yet.
- The pills at the top: Cards and Active filter the register. The four red-flag pills (Used, not in register / Inactive card used / Esso truck differs / Active, not used) switch to the list of cards that need attention, from the register checked against the purchases. Click a column heading to sort, and use the search and the lists to narrow it.
- Needs attention on a register row repeats what the check found for that card.
- PINs are not on this page. A person with the separate View fuel card PINs permission sees a PIN button on each row. It opens a box, and Show PIN fetches that one card's PIN and displays it for about 30 seconds. The box can also change a card's PIN. Every view and change is logged with the signed-in person's name, and the log never holds a PIN. The PIN log button lists the newest 200 entries. A PIN is never in the list, the page source, an export or a print.
- Grant View fuel card PINs (same page address) in Manage Permissions only to the people who need it. An administrator always has it.
- Needs the Data side's scripts 20 and 21.

=== fuel-vehicles | Vehicle Assets | One row per vehicle
- In service (TMW) and Retired (TMW) come from TMW (TMT when TMW has no in-service date) and are filled every night. They are read only. A blank Retired means the unit is still in service. They are separate from the In Service and Terminated dates you type in, which the fuel checks use.
## How it works
One row per vehicle (unit) number. Number is the permanent identifier and can't be changed once a row is saved; remove and re-add instead. Edits save automatically as you leave a field.
## Which boxes are free text
- Make, Model, Engine Make and Engine Model are free text.
- Type, Year and Owned are checked against the values the database accepts.
- Usable Tank (L) is how much fuel a fill from empty to full really takes, in whole litres (1 to 5000), not the tank's rated size. It is used to check fuel-ups. It shows once sql/229 has been run.
- Owned (Company or Broker) drives the fuel chargeback. Domicile is the unit's home terminal.
## Disable and Remove
- Disabling a vehicle hides it from lists elsewhere without losing its row.
- Remove deletes the row permanently.

=== telematics-driver-log | Driver Log | ELD logs for the drivers you pick
## What this shows
Asset Selection: tick one or more Terminals first, then (optionally) one or more Drivers; with only a terminal ticked, every driver of it is listed (first 60). Pick a date: Today, Yesterday, This Week, This Month, This Year or your own range (up to 31 days). The table lists each selected driver with days logged and total hours driving, on duty, sleeper and off duty for the range. Click a driver to open that driver's log: one section per day with the 24-hour bar like the paper log (green driving, blue on duty, purple sleeper berth, grey off duty), hours per status, and every status change with start, end, duration, truck, odometer, nearest city and notes. The Map button beside each day opens that day's GPS route for the driver, styled like the Telematics GPS reports (Map / Satellite, blue trail, green Start and red Stop markers, a dot for each GPS point with time, speed and location on click; Points hides the dots). The button at the left of a status row opens the GPS points of that truck for the row's time range (one a minute, evenly sampled to 400; time, mph, ignition, heading, duty, location and where the location came from). The GPS location column beside Nearest city shows where the truck was on GPS at the start of the status, and Last GPS in the driver table shows the driver's latest position. Truck logins and logouts (Platform Science Login feed) show as a green or red line on the bars and as a Login or Logout row in the table. With more than one day, an opened driver shows an all-days combined bar (one bar across the days), and the arrow beside each day collapses it to just its bar. The page reloads when you close a tick list.
## Good to know
Statuses that run past midnight are cut at the day boundary in the bar and the hours. Manual means the location was typed in rather than from GPS; edited means the change replaced an earlier one. Not an official hours-of-service record.

=== telematics-driver-day | Driver Day | One driver's whole day on one screen
## What this shows
Pick a terminal, a driver and a day (the arrows step one day). The tiles give log-in and log-out time, driving and on-duty hours, odometer miles, pickups, deliveries, truck stops of 10 minutes or more, gate scans, fuel and violations. Below is the 24-hour duty bar with markers, the GPS route with a slider to scrub through the day, and one timeline of everything in order. Cards under it show the fuel his truck bought, his PNet scorecard and his pay for the period.
## Good to know
Shift is driving plus on-duty time (not the time logged in, which is shown separately under In and Out). For today, the left time, the 16 h elapsed limit and the next-stop time are Platform Science's own figures under the driver's ruleset; past days use the plain sum against 14 h. Cycle is 70 h over 7 days; today the hours left are Platform Science's own and used is 70 h minus left, while past days add up driving plus on-duty over the 7 days. If the driver's ruleset is not Canada south of 60N cycle 1 it is shown in small text under the heading. Violations come only from the Platform Science violation list, excluding deleted ones.
Ignition on and off events come from PeopleNet alarms on his truck while he was logged in (under Alerts). They only exist from Nov 17, 2026, and only if those alarms are switched on in PFM.
Pickups and deliveries also show what the truck itself reported through PeopleNet dispatch: when it was approaching, arrived and departed, whether the driver pressed the button or it was automatic, minutes on site and minutes late. If TMW's times and the truck's differ by more than 30 minutes the line says so in red. Trip started and Trip ended events (under Orders) show when PeopleNet opened and closed the dispatch. These only exist for trips sent to the truck through PeopleNet Automated Workflow, from Nov 17, 2026.
Pickups and deliveries come from the orders, matched on his TMW driver ID when one is linked and otherwise on the truck he was logged into. Fuel has a date but no time. Pay shows only for people who can open Company Driver Pay. Not an official HOS record.
Click an activity to put the map on it. Clicking the last Driving entry of the day goes to the truck's latest GPS position (for today, where it is now) and moves the time slider to the end.

=== telematics-speedgauge | SpeedGauge | Speeding incidents, rankings and Safety Scores
## What this shows
Four tabs from SpeedGauge, which analyses our GPS feed against posted limits. Incidents: every speeding incident in the dates you pick, with a map (amber under 20 km/h over, orange 20 and over, red 30 and over), filters for driver, truck and "over by at least", and a click on any row finds it on the map. Drivers and Trucks keep the map: it shows every incident of the drivers or trucks listed, and clicking a row shows only that driver's or truck's incidents (click it again to show all). Drivers: % speeding (highway and city), average km/h over, incidents, distance, and each driver's Safety Score and percentile, for a week or month you pick. Trucks: the same by truck, with each truck's worst incident. Every tab uses the same Asset Selections and Date Selections bar; Drivers adds up the weekly rows and Trucks the daily rows for your dates. Fleet score: Cooney's monthly score against the Canadian 25th, 50th and 75th percentile.
## Good to know
The small Daycab or Bunk after a truck number on the Trucks tab is the truck's type from Lists > Vehicles; it is blank for a unit that is not on that list. Speeds are km/h and times are Eastern. An incident is one GPS position over the limit by more than SpeedGauge's threshold, so a long stretch gives several about 10 minutes apart. Incidents arrive up to a day late, so today is usually empty. Safety Score is 350 to 850 (higher is safer) and the latest is the previous full month. Blank driver means nobody was logged in on the truck. The Data tile turns amber when the hourly loader has not succeeded recently. Driving behaviour only, no pay data.

=== telematics-speedgauge-dashboard | SpeedGauge Dashboard | Fleet speeding at a glance and a dashboard for one driver
## What this shows
The bar chart ranks every driver by % of SpeedGauge readings that were speeding (green at or under the fleet average, amber up to twice it, red above that); the dashed line is the fleet average. Click a bar or a name in the list to open that driver: Safety Score and percentile, % speeding against the fleet, incidents, average km/h over, distance, incidents per 1,000 km, a weekly trend against the fleet, incidents per week by how far over the limit (under 10, 10 to 19, 20 to 29, 30+), highway against city, and every incident on a map. Click the same driver again, or Back to whole fleet, to return. Terminal and search narrow the list; the Driver filter opens a driver directly.
## Good to know
Max km/h over is the worst single incident in the dates: how far over the limit, with the speed, the limit and the day (and the driver, for the whole fleet). It counts every incident, not only those with a map position.
Click the title of any of the four charts (weekly trend, incidents by speed, highway vs city, map) to enlarge it over the space of all four; click it again, or press Esc, to go back.
Same data and dates as the SpeedGauge page (km/h, Eastern, a day late, so today is never shown). Drivers are added up from SpeedGauge's weekly rows, so a week that ends inside your dates counts in full. Incidents on the map are limited to the latest 5,000. Score is the previous full month. Driving behaviour only, no pay or licence data.

=== recruiting | Recruiting | Drivers hired and left, this year against last
## What this shows
Built from the Drivers list. The table compares the year you pick (to today, if it is this year) with the same period last year, and last year in full: drivers hired (Hire Date), drivers who left (Last Day) split into Terminated, Resigned, Retired, Other and Not set, and the net change. Two charts show hires and departures by month. Retirement age lists active drivers 65 or older; the next list shows 60 to 64. Hired and Left lists show who, with terminal and years of service. Terminal and Driver Type narrow everything.
## Good to know
Click the title of any chart or list to enlarge it over the whole page area; click it again, or press Esc, to go back.
Why a driver left is the "Left because" dropdown on Lists > Drivers, next to Last Day. It only counts once a Last Day is set, and drivers who left before it existed show as Not set until you choose one. Hired uses Hire Date and left uses Last Day on the Drivers list. "Not set" means a Last Day with no "Left because" chosen yet. Terminal and Driver Type apply to everything on the page. A driver with no Birthdate cannot be counted for retirement. The retirement age (65) is set in the page, ask to change it.

=== recruiting-trucks | Recruiting: Trucks and drivers | Trucks in service, who drives them, and the seats to fill
## What this shows
Every truck with Status Active on Lists > Vehicles, with the active driver or drivers on it (from the Drivers list, matched on the truck number). A truck with no active driver is "To fill" and sits at the top. Tables break trucks, filled and to fill down by truck type (Daycab or Bunk), by who owns the truck (Company or Broker) and by terminal (the truck's domicile). Driver type by truck type shows who is driving what (Company, IC, IC Employee, Driver Service). Drivers with no truck lists active drivers who have no truck on file, or whose truck is parked, sold or not on the vehicle list (with Owned set to Company, IC drivers are left out). Filters: Terminal, Truck Type, Owned, and Seats (To fill, Filled or Spare).
## Plan moves
Plan moves works truck first. Every one of our trucks (broker trucks are left out) is listed under its terminal with its make, model, year and who is on it now. Use the Plan drop-down on a truck to put a different driver on it, leave it empty (to fill), make it a spare (then pick the terminal it sits at), park it (no driver, out of the seat counts, for the foreseeable future) or add a planned driver straight onto it. Putting a driver on a truck takes him off his old one, and anyone pushed off is flagged as having no truck. Changed trucks turn yellow, and the seats, driver type by truck type and drivers-with-no-truck tables update as you go. Add driver creates a planned driver (for example a new hire) with no truck yet; planned drivers are never written to the Drivers list. Print / PDF opens a landscape report in your current sort order, on two lists: trucks that will be active (with a driver) after the shuffle, and trucks that will be parked, spare or unseated, each with its driver and terminal now and after (changed trucks in bold, unchanged active trucks left blank on the after side), plus the drivers left with no truck; choose Save as PDF as the printer. Reset puts everything back. Save plan keeps the plan under a name (pick it again from Saved plans and press Load to carry on; saving with the same name replaces it, a new name saves a copy; run sql/186 first); planned drivers and truck changes are saved with it, and a saved move is left out on loading if the driver's truck or the truck's status has changed since. Apply changes saves each changed driver's Truck on the Drivers list, and any truck made a spare, parked, moved or put back to Active on Lists > Vehicles (only for people who can edit the Drivers list); anything someone else changed in the meantime is skipped and reported.
## Good to know
Company trucks suit company drivers; broker trucks are driven by owner-operators or their drivers. Spare trucks (Status Spare) are shown with a Spare tag and never counted as seats to fill. The breakdown tables show them in their own Spare column, not in Trucks, Filled or To fill. Parked, sold and terminated trucks are not counted; change a truck's Status on Lists > Vehicles. A truck with two drivers (a team or part time) shows a row for each and counts as filled. Part time drivers count as filling a seat, so check the Works column. A truck's terminal is its driver's terminal (a Spare truck uses the domicile set on Lists > Vehicles, which is the only domicile you can change by hand), so trucks with no terminal are only in the All view.

=== telematics-hours-available | Driver Hours & Logins | Hours left, and every truck login and logout
## What this shows
One row per driver from Platform Science: status and truck, then Driving left (the number to plan with, amber under 2 h, red under 1 h), shift driving and on-duty time left, on-duty time left before a 30-minute break, cycle on-duty time left, the time the driver must stop by, today's driving and the number of open violations. Click a heading to sort (default: least driving left first). Filters: Terminal, Status, Show (under 2 h, under 1 h, with violations, hide stale) and a driver or truck search. Last login and Last logout show each driver's latest truck login and logout (30 days). Click a driver to open their Driver Log.
## Logins & logouts tab
One row per time a driver was in a truck: driver, truck, when they logged in, when they logged out (Still in if they have not), time on truck, the nearest city from the tablet at each end, and the GPS location of the truck at each login and logout (its nearest ping within 2 hours, named like the Locations page; blank if none). A logout with a blank login means the login was before the period. Filters: Status (Still logged in or Logged out), Period (1, 3, 7, 14 or 30 days) and a driver, truck or city search. Which driver is in each truck now is also on Asset Locations (Logged in column).
## Good to know
Refreshed about every 15 minutes and on each duty status change. Platform Science stops sending after 72 h off duty, so a greyed row (off duty, figures more than an hour old) is normal. For planning only; not an official hours-of-service record. Until Platform Science switches the stream on, the page says No data yet.

=== telematics-violations | Violations | Hours-of-service violations and warnings
## What this shows
Violations and warnings from Platform Science for the last 7, 30, 90 days or year, newest first: start, end, driver, type (Shift driving, Rest break, Cycle on duty, ...), kind, whether still open, and driving done while in violation. Probable means an estimate made while a tablet was out of coverage (shown dashed); it is replaced by the actual one when the real data arrives. A warning means a limit is being approached. Click a driver to open their Driver Log for that day. Filters: Violation type, Show (violations, warnings, open, actual only) and a driver search.
## Good to know
Withdrawn violations are left out. For follow-up only; not an official hours-of-service record. Until Platform Science switches the stream on, the page says No data yet.

=== telematics-yard-check | Asset Locations | Every active tractor and trailer with where it is now
## What this shows
One row per active tractor or trailer (Vehicle Assets and Trailer Assets lists), and per driver from the ELD (Platform Science duty status). A driver sits where the truck they are logged in to sits, with their duty status and the truck in the With column. The top bar counts them, how many are hooked or dropped, how many are in a yard, and how many need a look.
## Current location
Tractor :: Its latest Platform Science GPS ping (last 7 days). With no ping, its newest ELD position is used and the row says so.
Hooked :: A trailer on a started TMW leg is where its tractor is now. A tractor on a started leg shows the trailer it has in the With column.
Dropped :: A trailer not on a started leg is where its last tractor was when that leg ended (the tractor's GPS ping nearest that time, within 3 hours). If there is none, the last TMW stop is used. A dropped trailer's position is where it was left, not a live reading.
## On time
The due time is the end of the order's last TMW leg (the delivery), not the end of the current leg, so a truck re-hooking at a yard on the way is measured against the real delivery time. Hooked units on a started order show whether the delivery is on track, worked out from the GPS position: the straight-line distance to the delivery (its Locations position) x 1.25 for road distance, at 70 km/h, against the order's due time. On time :: 30 minutes or more to spare. Tight :: under 30 minutes. Late :: the estimate is after the due time. It is a guide only; it ignores traffic, breaks and driver hours. Blank when there is no GPS position, no due time or no position for the delivery. Click the heading to sort by how late.
## Days idle and Equipment
Days idle is the number of days since the unit's last finished TMW leg: for a tractor or trailer, the last leg it was on; for a driver, the driver's last leg (matched by name). It is blank while the unit is on a started leg, and says none if there is no finished leg in the last year. 7 or more days is amber, 30 or more red. The Days idle filter and the Idle 7+ days count at the top use it, so tractors, trailers and drivers can all be listed longest idle first (click the column). TMW last stop and TMW ended fall back to that last leg when it is older than 60 days. Equipment is the type from the asset list (Daycab or Bunk for tractors). This replaces the Tractor Inactivity report from TMW; its Last GPS data is the Current location and Position time here (GPS is read for the last 7 days; older tractors show their last ELD position when there is one).
## Duty status and Logged in
Shown short: Off and On for off and on duty, and only the time when the status began today (the date is added for earlier days). Empty means nobody is logged in to the tractor, with the last driver in brackets (was ...). Hover a cell for the full text.
## Route ahead and road condition
From Ontario 511 (updated every 5 minutes). Route ahead lists events within 2 km of the straight line from the truck to the delivery, nearest first, in the direction of travel, e.g. HWY 401 EB, 2 lanes blocked, 18 km ahead. A full closure is shown in red and means the delivery is at risk. Click an event to open a map of it with the tractors around it (10, 25, 50 or 100 km): red tractors have that event on their route ahead, blue are other tractors, grey have had no GPS fix for an hour. Click a tractor for its driver, duty status and On time. Road condition is the 511 report for the road segment within 10 km of the truck, shown only when it is not normal (snow, ice, slippery, poor visibility, drifting). If the 511 feed has not updated for more than three intervals a warning is shown above the table. Both are a guide: the line is straight, not the driving route, and distances are approximate.
## Names
Places show the name from the Locations page: a yard's name, or a customer's Show-as name. Anything that matches no Locations entry keeps its GPS or TMW text.
## Columns
Yard names the company yard the position falls in. TMW last stop is where the unit last finished. For a hooked unit it is the pickup, and Next stop shows who it is delivering to and when it is due. Position time and Based on say how old the position is and where it came from.
## Check column
The Check filter "Needs a look" (and the Need a look count) also includes units whose On time is Tight or Late. The column flags a unit that is in a yard while TMW has it on a started leg (worded differently when that leg ends at the same yard), and a hooked unit whose position is more than 24 hours old. A unit loaded in a yard for a delivery on a later day is not flagged.
## Filters and map
Filters: Yard (All shows everything, plus Not in a yard), Type (Tractor, Trailer, Driver), Hooked / Dropped, Check and a search box. Click a heading to sort. The Map button shows the position, with the last 30 minutes of GPS pings as a trail.

=== maintenance-open-work-orders | Open Work Orders | Every work order not yet closed in TMT, to review and close
## What this shows
One row per repair order straight from TMT that is not Closed (Open, and any other status that is not Closed). It does not depend on the nightly open work order table. Nothing about PM or Annual Safety is shown. Only units that are in the Vehicle Assets or Trailer Assets list and Active are shown; orders for units that are missing from those lists or inactive, or marked Exclude on Missing Assets, are left out.
## Filters
Order status is the status of the work order itself. Both status filters take several values: tick as many as you like, none ticked means all. Section status finds orders that have at least one section with that status. The top bar counts orders by order status (Order: ...) and then counts individual sections by section status (Section: ...). Shop, Unit Type (Tractor or Trailer) and RO type list whatever is in TMT. Open at least (days) hides newer orders. No sections finds orders that have no sections on them, which are often safe to close. Search matches the order number, unit, shop, vendor or the people's names.
## Reading it
Days open over 90 shows in red. Click a column heading to sort, again to reverse. The grouping bar above the table (By Vendor, By Unit, By Opened Month) stacks: click one for a single level, click more to nest them in the order you click, click a lit one again to take it off. Click a group heading to fold it. Click an order to open its details in place: the unit, vehicle, meter, location and PO, plus every section with its status, complaint, code, reason, comment and completed date. Click it again to close. Export CSV saves what is on screen, so filter first.
## Columns
Sections :: Number of sections on the order.
Section status :: The status of each section, for example one Open and one Complete shows as both with a count. An order where every section is complete is usually ready to close.
Total :: Line total on the order in TMT.
Completed :: Date the order was marked complete, if it was.
Last modified :: The newest change to any section of the order.

=== maintenance-odometer-exceptions | Odometer Check | Is each truck's odometer history in TMT right?
## What this shows
One row per current truck meter (tractors that are Active on the Vehicle Assets page, plus any marked Include on Missing Assets), marked **OK** or **Check**. The PM reports add up the miles TMT counted for each reading, so one bad entry inflates Utilization and pulls the due date in.
## Trucks
Company and broker, Company only or Broker only, from Owned on the Vehicle Assets page. A unit with no asset record (marked Include on Missing Assets) only appears under Company and broker.
## How to read it
Miles counted is the total TMT added up over all of the meter's readings; it should be close to the latest reading. Check means that total is further from the latest reading than the **Counted vs meter within** setting (default 5,000 miles). If the two are within that range the meter shows OK even when an odd reading is in its history; the Flagged readings column still counts those readings. Click a unit to see its readings. Counted below the meter can just be a replaced meter.
## Show
Correct and incorrect shows everything. Check only or OK only narrows it.
## Columns
Miles counted :: Total miles TMT counted over all of the meter's readings.
Latest reading :: The meter's most recent reading. Counted should be close to it.
Difference :: Counted minus latest. Much higher usually means a bad entry was counted twice. Lower can be a replaced meter.
Flagged readings :: Readings since the chosen date that broke a rule below.
## Reasons
Big jump :: TMT counted at least the Jump setting for one reading.
Reset counted :: A type C reading was counted in full as miles (TMT treated the meter as starting again).
Backwards :: The reading is lower than the one before it, or negative miles were counted.
Counted <> change :: Miles counted differs from the change in reading by more than the Mismatch setting.
Too fast :: More miles per day than the Miles / day setting.
Long gap :: 180 or more days with no reading, then 10,000+ miles counted on one day.
## Drill in
Click a unit to see every reading, each marked OK or with the reasons it was flagged. Above the list, each meter's Difference is split into the first reading (miles the meter already had when TMT started tracking it, which TMT does not count, so it shows negative) and the later readings that were counted differently from the real change. The **Extra counted** column is the miles counted minus the actual change in reading; it is 0 on a good reading, and the figures add up to the Difference on the main list, so the rows with a non-zero figure are the ones to fix. Readings TMT has marked Ignored (read type I) are shown greyed as Ignored. TMT counts them as 0 miles, so they are left out of every check and of the Previous reading.
## What to do
Fix the entry in TMT (change it to a standard reading or delete it). PM Status updates after the next nightly refresh.

=== it-lists | Lists | The lists that name and describe our places, assets and people
## What this is
The lists the reports rely on, laid out like the Fuel pages. The Lists menu on the left groups them (Places, Names, People, Payroll, Assets); the cards below the pills open each one. Every list has its filters in the title bar, pills with counts, and an Export to Excel button that saves what the table shows.
- On the overview, click a pill: Lists you can open shows every list, Needs attention only those with something in red, and the others open that list on the items counted.
## Places
Locations :: Customers, pickups and our yards and terminals in one table, with the GPS place name, position and radius used to pair GPS pings to a place.
## Names
Fuel locations :: Standard names for fuel purchase locations.
Gate companies :: Standard names for the companies seen in the gate log.
## People
Service driver IDs :: Matches the drivers on service invoices to their driver IDs.
## Assets
Vehicles :: The tractor list. Filter by make, year, owner, domicile and Status (Active, Spare, Parked, Sold, Terminated or All; Spare is a truck still in service without a driver of its own, so it stays in the Active view; Terminated is for a broker truck whose contract has ended). A truck's Domicile follows its driver's terminal, and only a Spare truck's can be changed by hand. A Driver column shows who is on the truck (from the Drivers list). Last TMW move is the latest completed stop on a TMW order for that truck in the last 3 years (pickup stops use the pickup tractor, drops the delivery tractor). Change a truck's Status in its row; only Active trucks count as in service. To add a vehicle that is like an existing one, press Duplicate on that row: a new row opens with the make, model, type, year, engine, owner and domicile filled in, so only the Number has to be typed.
Trailers :: The trailer list, with the same filters. Last TMW move is the latest completed pickup or drop on a TMW order with that trailer in the last 3 years.
Missing assets :: Units that appear in the maintenance data but are not in the Vehicles or Trailers lists. Pending and Excluded units are hidden from the other Maintenance reports; Included units are shown.
## Payroll
Codes :: What each pay and deduction code means.
Days-off reasons :: The reasons offered on the driver days-off calendar.
## Also
Fuel cards :: The fuel card register, with last use and the issues found; PINs only for people with the View fuel card PINs permission.
Drivers :: The driver list.
> Only the lists you have access to show in the menu and on the cards.

=== maintenance-missing-assets | Missing Assets | Units in the maintenance data that are not in the asset lists
## What this is
Lists every unit that appears in the annual safety or PM data but is not in the Vehicle or Trailer Assets list, or is an inactive trailer there.
## What to do
Mark each one **Include** (it appears in the other maintenance reports) or **Exclude** (it does not). A unit you have not decided on is left out as well. Once a unit is added to its asset list it drops off this page and your decision is ignored.
## Who sees what
Pending and Excluded units are hidden from the other Maintenance reports; Included units are shown.

=== telematics | Telematics | Truck and driver activity from the truck computers
## Reports
GPS Reports :: Vehicle activity on a map.
Truck Reports :: Trip summaries by truck.
Driver Reports :: The driver scorecard.
GPS Pings :: The raw position records.
Combined Report :: Truck, driver and GPS together.

=== telematics-gps | GPS Reports | Vehicle activity on a map and in a table
## What this shows
Where the vehicles were, from the GPS pings. Pick units and dates and the map shows the day's route; the table lists the pings and trips.
## Controls
Trip Points :: Which points are drawn for each trip.
Trail and Breadcrumbs :: The line and the small dots along it.
Basemap and View :: The map style and the layout.
Speed and Distance :: The units shown.
All Pings :: Group By none lists the raw pings: sort by any heading, page through them, and the map shows the dots of the page you are on. Click a row (or a dot) to highlight it, open its details and centre the map on it. Pick a Driver and a Unit together to narrow it; Place source says where each location came from.
> The data is read live from the GPS records for the dates you pick, so a long date range loads slowly.

=== telematics-truck | Truck Reports | Trip summaries by truck
## What this shows
One row per trip: start, miles, fuel, and PTO and idle time and fuel. Group by unit or by day, and open a row for the pings behind it. There is no driver on this report.
## Where the figures come from
From Nov 11, 2026 each row is one truck for one day, from PeopleNet PerformX (updated every 15 minutes). Before that, rows are the old two-day export: each covers 48 hours and a new one starts every day, so every hour is in two rows. Trip lists show every row as it is, but totals, averages, group rows and the trend count only every other day's old rows so nothing is added twice. On old rows the distance is the odometer difference, because the export's own Distance can be short on some trucks. A truck that sends no fuel shows fuel economy blank.
## Controls
Asset Selection and Asset Details limit the units, Date Selections picks the period, and Distance, Fuel and Fuel Economy choose the units. **Zero-Value Trips** hides trips with no distance or fuel.

=== telematics-driver | Driver Reports | The driver scorecard
## What this shows
One row per driver per day, already summarised by the truck system: distance, fuel, scores and the driver's terminal. Group by driver to see average scores. There is no map on this report.
## Controls
Asset Selection and Date Selections limit the rows; 0-Distance Days hides days with no distance; Driver Days shows the days behind each driver.

=== telematics-combined | Combined Report | Truck, driver and GPS in one report
## What this shows
A summary row for each driver day or unit day, with its trips and its pings together. Click a row to draw that row's day on the map.
## Controls
Report Anchor :: Switch between driver days and unit days.
Trip Points, Trail, Breadcrumbs, Basemap and View :: How the map is drawn.
Distance, Fuel and Fuel Economy :: The units shown.
Zero-Value Trips :: Hide trips with no distance or fuel.

=== utilization | Driver / Truck Utilization | How drivers and trucks are being used
## Reports
On-Time Delivery :: Driver performance against delivery appointments, with GPS detail.
GPS Location Cross-Reference :: How each customer's yard is found in the GPS data.

=== fuel-pto-rebate | PTO Fuel Rebate | The PTO diesel rebate claims from Holly Transportation Services
## What this page does
Loads the rebate files Holly Transportation Services sends a couple of times a year, and shows the claims, the rebate for each unit and month, and the trend. The files are cumulative (each repeats every earlier period), so uploading a newer copy only adds what is new and updates what changed. Nothing is deleted.
## Tiles
Claims :: Every claim period with its status (Pending or Received), the gross amount, the processor's fee (40%) and the net Cooney keeps, plus a check against the unit detail: the rebate per unit per month for that period should equal the gross claim, within 5 cents. Claims before 2024 show No unit, because the per-unit file starts in January 2024. Upload a Holly file in the strip at the bottom, one at a time; the page works out which kind it is from what is inside. Click a column heading to sort.
Rebate by unit :: Net rebate (after the processor's share), units down the side and months across for the chosen year (or one column per year for All years), with totals.
Summary by year :: Claims, gross, fee and net for each year, with units and months loaded and how many claims differ from their unit detail.
Trend :: The net rebate for all units, month by month. A dashed line marks the start of each claim period (hover it for the claim and its status).
## The processor's share
The files are loaded gross, exactly as Holly sends them. The processor keeps 40% (set in dbo.PTORebateFee, with an effective date so a later change does not touch older periods), so the figures shown are net, and the Fuel Summary takes the net rebate off fuel cost.
## Files
Rebate per unit per month :: The Holly workbook with one sheet per claim period (for example January to June, 2026). Saved to the unit by month detail.
Client status :: The Holly status sheet. Only its top table is read: the claim period, claim type, pending and received amounts and the Updated On date. An older status sheet does not overwrite a newer one.
## If an upload is refused
A file that is not .xlsx (an .xls renamed to .xlsx must be saved as .xlsx in Excel first), a workbook that is not a PTO rebate file, or any error while saving means nothing at all is saved. The import log lists what was read and every change.

=== payroll | Payroll | Pay data
## Pages
Broker Pay :: Owner-operator (broker) settlements by pay period, with each unit's earnings, deductions, fuel and payment lines checked against TMW orders.
Company Driver Pay :: Company driver pay by pay period: payroll workbooks against what Paymate paid, with pay lines and deductions per driver.
Company Driver Pay Analysis :: Trends and totals across company driver pay periods, by driver and pay code, with the differences listed.
> This is payroll data (driver names, pay, business numbers). Limit it to the people who need it in Manage Permissions.

=== payroll-codes | Payroll Codes | The plain-English name beside each Paymate pay code and deduction code
## What this shows
Every pay code (earnings) and deduction code found in the Paymate journal and the payroll workbooks, with a plain-English description. The description shows beside each code on the Company Driver Pay pages.
## How to use it
Type a description and tab out of the box to save it; clear the box to remove it. Click a pill to show only that kind: Pay codes, Deduction codes or No description yet (click it again to see every code). The pill counts follow what you type.
Treat as :: On an earnings code, choose how the Driver Pay pages count it. Leave it on Normal pay unless it needs one of the other two. Not paid out (taxable benefit) is for a code Paymate adds to the earnings that is not paid out (TaxBenefit, TXBenefit; set each one): it leaves the Pay lines total and the line checks. Combine with is for the same pay named differently on the workbook and Paymate (for example PerDay combined with BONUS): the Pay lines table shows one line with the amounts added together. A code that is already combined with another is not offered again, so no loops. The choice saves when you pick it.
> This is payroll data. Limit it to the people who need it in Manage Permissions.

=== days-off-reasons | Days-off reasons | The reasons offered on the driver days-off calendar
## What this is
The list behind the Reason box on the driver days-off calendar on the Home and hub pages. Use the payroll pay codes as the codes so days off can be tied to payroll later.
## How to use it
Pick a payroll code (or type one), add a description and order, and press Add reason. Edit a description or order and tab out to save. Untick On to stop offering a reason without losing the days already entered. A reason with no days entered can be removed. The pills across the top are filters: On shows the reasons that are on, In use on the calendar shows the ones with days entered (click a pill again to see all).

=== payroll-driver-pay-analysis | Driver Pay Analysis | Company driver pay totals and trends
## What this shows
Four tiles over the company driver pay periods you pick in the Pay period box (Year and Month, then a single period, with arrows to step through them; the year starts as the current one): Pay periods (a chart and table of workbook against Paymate totals), Drivers, Pay codes, and Differences.
## How to read it
Workbook total is what the payroll workbook calculated; Paymate total is what the payroll journal paid; Difference is workbook minus Paymate, and under 2 cents counts as OK. Differences counts drivers whose pay differs, is missing from the journal or workbook, or has no employee match. Click a column heading to sort; click a pay period to open it in Driver Pay, or a driver on the Differences tile for the full pay detail.
- Click a pay code to see it broken down by driver for the periods chosen at the top: pay periods, quantity (hours, miles or count), average rate, workbook and Paymate amounts. Click a driver to open the pay, or, when the code is on several pays, to list those pays (the ones that differ first), each opening its pay detail. A red difference opens the pay that is off. The button at the top of the tile goes back one step.
- Pay codes: when a driver's totals agree and only the codes differ (the workbook has one Payroll Ad line, Paymate has BERMNT and PerDay for the same money), the amounts are counted under Paymate's codes and show no difference. The pay detail still shows each line as it was entered.
- Codes marked Not paid out on Lists > Payroll > Codes (taxable benefits) are left out of the Pay codes total and show no difference. The ones with the same description there are one line (TaxBenefit and TXBenefit: Taxable Benefit); hover it for the codes.
- Diff shows only what has no reason yet. A pay marked Reviewed on its pay detail, or read as Vacation used for insurance, is explained: Diff says explained (hover it for the amount), it is not red, and it is left out of the Difference totals and Differ. The Workbook and Paymate columns still show what each one has.
- Emp # is Paymate's employee code. Where that code is not a number, the Emp # from the driver list shows instead; hover it for Paymate's code.
- The chart heading shrinks or expands the chart. Differences leaves out drivers that are reconciled or marked Reviewed.
> This is payroll data. Limit it to the people who need it in Manage Permissions.

=== payroll-pay-explanations | Pay Explanations | Company driver pays that do not match Paymate, and why
## What this shows
Every company driver pay where the payroll workbook and Paymate are not the same, for the periods chosen at the top. Still open lists the ones with no reason yet; Explained lists the ones with a reason, who gave it and when. Pays that agree are not listed.
## Where the reasons come from
Reviewed :: Someone checked the pay and typed the reason, with Mark reviewed on the driver's page or the tick on Driver Pay. If a re-import changes either total, the pay goes back to Still open.
Assigned :: A workbook line was assigned to the Paymate code that paid it.
Vacation used for insurance :: Automatic. The workbook has no pay, and Paymate paid out only vacation to cover the group insurance.
Same money, other codes :: Automatic. The totals agree and the lines that do not pair up carry the same dollars on both sides.
No reason given :: Marked reviewed before reasons were kept. Open the pay, type the reason and click Save reason.
## Using it
- Click a driver to open the pay. Click a heading to sort. Show narrows Explained to one kind of reason, and the search box looks in both lists.
- Print prints both lists as filtered. Excel saves them as a file that opens in Excel.
> This is payroll data. Only administrators can open it until others are given it in Manage Permissions. A new user can open it until they are restricted.

=== payroll-driver-pay | Driver Pay | Company driver pay: payroll workbooks against what Paymate paid
## What this shows
One row per driver for the pay period you pick (latest first). Workbook total is what the payroll workbook calculated, Paymate total is what the payroll journal paid, and Difference is workbook minus Paymate. The bar counts the drivers shown, how many are OK, how many differ, and the two totals. Click a row to see its pay lines side by side (hours, miles, stat, overtime, vacation, bonus and so on, under Paymate's pay codes); click a name for the full pay detail, laid out like a Broker Pay unit page: a strip with arrows for the driver's previous and next pay period and for the other drivers in the same period, then the key figures, Pay lines (workbook against Paymate), Deductions with net pay from the Paymate journal, and the workbook's Daily rows. Click a section heading to shrink or expand it (remembered). Filters (the same as Broker Pay where they apply): Year, Month, Pay period (or All periods), Terminal (the driver's terminal from Driver Assets), Division, Workbook, Status (default Needs review: everything except OK and Nothing to pay) and a driver or employee # search. Choosing a Year or Month shows every pay period in it.
## How to read it
Click a row for its pay lines, and the name for the full pay detail. Workbook total is what the payroll workbook calculated; Paymate total is what the payroll journal paid. A difference under 2 cents counts as OK.
## Status
OK :: the total and every pay line agree to 2 cents.
OK, lines reconciled :: the total matches and the lines that do not pair up (a code named differently, or one code split in two) carry the same dollars on both sides.
Not paid out :: A pay code marked Not paid out on Lists > Payroll > Codes (Treat as), for example a taxable benefit Paymate adds to the earnings such as TaxBenefit or TXBenefit. It is shown in the Pay lines table but left out of its total and the line checks, so the workbook and Paymate totals agree.
Total OK, lines differ :: the total matches but a line does not (for example hours against miles, same dollars).
Different :: the totals differ.
Not in journal :: on the workbook with pay, but Paymate did not pay them.
Not on workbook :: Paymate paid a TKEAST or TKWEST employee who is not on either workbook.
No employee match :: the workbook name is not linked to a Paymate employee yet (fix it on Lists > Drivers: set the Pay book and Pay name).
Vacation used for insurance :: the workbook has no pay, and Paymate paid out only vacation to cover the group insurance (the same amount, net pay $0). The pay is correct: it counts as OK and is not red. If anything else is on the pay it is flagged as before.
Nothing to pay :: on the workbook with $0 and not in the journal.
## Assign a line to the right code
On a driver's page, a pay line that is Only on workbook has an Assign to list. Pick the Paymate code that paid it: an earning that does not match yet, or a deduction that pays the driver (Medical -$150.00). The closest amount is first. The line then counts under that code here, on Driver Pay and on Driver Pay Analysis, for that pay only. It shows what it was, with Undo to put it back. The workbook and Paymate data are not changed, and the assignment stays if the workbook is loaded again. For a code that is always named differently, use Lists > Payroll > Codes (Treat as) instead.
## Reviewed
Tick the box on a row once you have checked that driver's pay. When the pay does not match Paymate you are asked why it is correct; the reason shows on Payroll > Pay Explanations. The tick keeps who and when (hover it), counts in the Reviewed tile, and takes the row off the Needs review list. If a re-import changes either total, the tick is dropped and the row shows 'changed' so it gets checked again. Status > Reviewed lists the ticked rows.
## Safety allowance and reimbursements
Drivers turn in receipts and are paid back on their pay; no petty cash is given out. The workbook's Petty Cash column holds these amounts, and also the yearly safety allowance, which is a payment and not a reimbursement. Paymate pays them as a minus deduction, so they are added to net pay but are not in the Workbook or Paymate totals. On a driver's page, the Deductions table says what each one is. The workbook's own note shows at the top only when it says more than the pay lines do, for example what a receipt was for.
SafeAllow :: The yearly safety allowance. No receipt is being paid back.
CASHRECAN :: Receipts paid back, such as taxis, grease and scale tickets.
Medical, TravAllow :: Medicals and travel paid back.
Check (in red) :: No Paymate line matches the amount for that period, or only part of it was paid. Hover it, or open the driver, to see what was found, including a match in the next period.
A payroll adjustment typed in the Petty Cash column is different: when the sheet's total includes it, it is pay, so it counts as a Payroll Ad line on the workbook side and is matched to Paymate's.
## Open the workbook
On a driver's page, click the workbook's name, or Open workbook on the Daily rows, to download the workbook that pay was imported from and open it in Excel. It is a copy: changing it changes nothing here or in payroll. A name that is not a link has no copy stored. The workbook holds every driver's pay, so do not pass it on.
Paymate PDF opens the payroll journal for that pay period in a new tab; press Ctrl+F there and type the driver's last name. It is there even when Paymate has no pay for the driver. It holds every department's pay, so only administrators see the link.
## Contract check
Drivers whose local has a contract on Payroll > Union Contracts are checked against the one whose rates applied at the time (Local 879: the 2023 to 2026 contract up to the pay period ending November 21, 2026, the new one after that; Locals 91 and 938: the 2024 to 2028 contract). Local 931 has no contract here yet, so its drivers are not checked. The section heading names the contract used. The Contract column shows how many rules are below the contract or to look at, and the driver's page lists every rule with its clause, what the contract says and what was paid. West drivers with no local on the workbook are checked as Local 879.
Below contract :: Paid less than the contract. The note gives the amount short.
Above contract :: Paid more than the contract, for example a personal rate, or holiday hours counted toward the 60 hours for overtime. Not a mistake by itself.
Look at :: The pay data cannot settle it, so a person has to: a day under six hours, hours worked on a holiday, or a weekend holiday kept on another day.
Lead hand :: Set in the Lead column on Lists > Drivers (press Pay info), or LH beside the rate on the East workbook. Checked against $1.00 an hour more than the contract's hourly rate, for every pay period shown.
Overtime :: Hours worked over 60 in a week, Sunday to Saturday. Holiday hours not worked are left out, as the contract says hours worked. 50 miles count as one hour, as on the workbook.
Overtime, Locals 91 and 938 :: The holiday hours paid in a week come off its 60 (23.01). A driver paid miles and flat rates such as unloading has no overtime. With miles and no flat rates, a shortage shows as Look at, because the driving time is an estimate.
Holiday pay :: Holiday hours that payroll entered in Paymate under Hours instead of Stat count as holiday pay, when the workbook shows the same hours as Stat. The note says so.
Holidays, Locals 91 and 938 :: Ten full days (35.01), no half days. Truth and Reconciliation Day is kept on Family Day in February.
Pay for earlier days :: A row whose note on the workbook gives dates before the pay period ("April 7 - 12"), so it is catch-up pay. Its hours and miles are left out of the overtime. Look at the pay before to be sure those days were not paid twice.
Hours on one day :: More than 24 hours on one date. Usually several days from another period entered as one, but it can be a mistake, so open the workbook to see. These hours are left out of that week's overtime.
Vacation pay :: The accrued % against the years since the hire date on Lists > Drivers, or since Vac. Hire when that is filled in. With no date it cannot be checked.
Company pension, Locals 91 and 938 :: Up to 3% for a driver hired before August 1, 2007. Hired later: 1%, then 2% after four years (39.01). Goes by Vac. Hire on Lists > Drivers when that is filled in.
Paramedical :: Local 879 only. $500.00 due each June 1 and December 1 (40.1), shown on the pays in the four weeks after. It and the signing bonus are both plain $500.00 lines: the workbook's note tells them apart, or else the one paid nearest the due date is taken as paramedical.
Safety allowance, Locals 91 and 938 :: $200.00 each June to full-time employees (42.02). Looked for on the pays from mid June to mid July.
Safety shoes :: Local 879 only. Up to $150.00 toward a pair after one year of employment. Paid as SafeAllow, or as a receipt: an amount in the workbook's Petty Cash column with boots or shoes in its description. When none was paid this period, the note gives the last time it was.
> Not checked: layovers, meals, drops and hooks, inspections and bereavement. The pay data does not show them.
## Good to know
Imported by Task 27 (ImportDriverPay) from the two driver pay workbooks and the Paymate payroll journal PDF, every two weeks. Earnings and Vac Paid only are compared; deductions and taxes exist only in Paymate. This is payroll data: keep it to the people who need it.

=== payroll-contracts | Union Contracts | The union contracts, clause by clause, with the rates they set
## What this shows
The current contract opens first. All contracts lists every contract we hold, current and previous, with its dates and driver rates: click one to open it, or pick it at the top. Agreement holds the contract's own wording, split into articles and clauses, with the discipline rules (Appendix A) and the independent contractor terms (Appendix B) at the end. Company driver rates and Broker rates list every rate and amount with the clause it comes from. Documents holds the PDF copies.
## Finding something
Pick an article on the left, or type in the search box: it looks through every clause, and a number such as 24.1 finds that clause. Tick Pay clauses only to see just the ones that affect somebody's pay. Page is the page of the PDF, where the text came from one.
## Highlight changes
Highlight changes compares the wording with the next contract (on the newest contract, with the one before it). New wording is green; old wording is red and struck out. Was or Now gives the clause's number in the other contract. Only clauses with a change are listed until you untick Changed clauses only, and the numbers beside the articles count them.
Not counted :: A clause that only has a new number, and differences in capitals, punctuation or spacing.
## Previous contracts
Local 879's agreement for September 1, 2023 to August 31, 2026 is here for the company drivers. The copy we have holds no broker terms. Its article numbers differ from the current one: overtime is 25.1 there and 24.1 now.
Rates extended to :: The contract ended, but its rates carried on until the next contract's rates started. For Local 879 the 2023 to 2026 rates apply up to November 21, 2026.
## Locals 91 and 938
One agreement covers both: it is signed with Local 91, and clause 2.01 also names Local 938. Each local is listed with its own copy, because Local 938's hourly rate is $1.00 more. Schedule A holds the pay rates. It also gives a rate for Local 931 (Montreal), which has no contract here yet.
The agreement before it, January 29, 2018 to December 31, 2023 (Cooney Bulk Sales Limited), is here too, signed, with its four letters of understanding. Its rates are the ones paid: from May 1, 2022 the 5% memo, and from May 14, 2023 the letter that raised Local 91 to $27.00 an hour. Both are at the end of its Letters.
## Start dates
Assumed :: The contract does not give an exact start date for a rate, so the page shows the date we are using until payroll confirms it.
Broker years :: The contract does not date Year 1, 2 and 3 for the brokers. For Local 879, Year 1 starts November 22, 2026, and Years 2 and 3 start with the company driver increases on June 1.
## Documents
PDF only, 15 MB or less. Every upload and download is logged. When the signed copy arrives, add it and pick the old one under Replaces: the old copy is kept.
> The page shows the contract and does not change it. The PDF is the official text; if the two differ, the PDF is right. This is payroll data: keep it to the people who need it.

=== payroll-imports | Pay Period Imports | Which pay periods have been imported, and which are missing
## What this page does
Lists every pay period imported for broker pay (the CBS Owner Operator pay workbook) and for company driver pay (the two driver pay workbooks and the Paymate payroll journal), and points out any that look missing, so a skipped or partial import is caught before someone relies on the pay pages. Pay type filters to Company, Broker or both.
## Columns
Status :: Imported, Missing (no pay sheet for a pay period that should exist), Check units (units that were on the pay periods either side are not on this one) or Off schedule (not on the two-week rhythm the other pay periods follow).
Units, Earnings, Deductions, Net pay, Payment lines :: The totals imported for that pay period. A sudden drop against the periods around it usually means part of the workbook did not load.
Pay type :: Broker or Company. A company row has one pay period per two weeks.
Source file :: The workbook (and for Company the Paymate journal) the pay period was read from. Click a pay period to open it in Broker Pay or Company Driver Pay.
Company rows :: Units is the drivers on the workbooks; Earnings, Deductions and Net pay come from the Paymate journal for the TKEAST and TKWEST departments. Check units means only one of the workbook or the journal was imported; the note also counts drivers whose pay differs from Paymate.
## How missing is worked out
Pay periods run two weeks, so the expected ends are every 14 days from the first imported pay period to the latest, on the rhythm most pay periods follow, plus any later period whose usual pay date has passed. Use Show > Missing or to check to see only the ones that need a look.
> This is payroll data. Limit it to the people who need it in Manage Permissions.

=== payroll-broker-repeats | Pay Repeats to Review | Duplicate broker pay sheets and orders paid more than once
## What this is
Two checks on the broker pay import. Repeated pay sheets finds a pay sheet that repeats the one before it for the same unit, usually a sheet that was not cleared after a driver quit. Orders paid more than once lists orders with more than one paid line.
## Repeated pay sheets
Each row is a pay sheet that repeats something found on the same unit's other pay sheets, looking up to 6 pay periods before and after it (change it with Look before and after, 1 to 12). Both copies are listed, so you can see which is the original and which is the repeat.
- A payment line repeats when another sheet has the same order number and total. A fuel purchase repeats when another sheet has the same type, date, location and litres. An earning or deduction item repeats when another sheet has the same type, item, category and amount. Items alone are flagged only on a sheet with no payment lines or fuel (for example after a driver quit), when at least half of it repeats, so a fixed charge on a working driver's pay is not. A line with no order number is compared by its amount and note; tick Ignore lines with no order number to leave those out.
- The Repeats column lists the other sheets and how many lines, fuel purchases and items match on each.
Identical :: Everything on the sheet (lines, fuel and items) repeats on another sheet and the earnings, deductions and net pay all match; most likely a sheet that was not cleared.
Mostly repeated :: At least half of them repeat.
Some lines repeated :: Fewer than half repeat.
- Click a row to see the sheet beside the one it repeats most: earnings and deductions, payment lines and fuel purchases, with earnings, deductions and net pay at the top (a figure that differs between the two sheets is shown red). Highlighted rows are the same on both sheets. Compare with picks another matching sheet.
- Compare Pay Sheets: tick up to four sheets in the Broker Pay Pay period list and click Compare selected. The sheets sit side by side: totals, earnings and deductions, payment lines and fuel. A row that is on another ticked sheet is highlighted, and a total that differs is red. Pay repeats on this page is the older list that finds repeats for you.
- Correct or Delete, on each sheet: every sheet has a Correct and a Delete tick box (a deleted sheet has Restore). Tick one on any of the sheets, type the reason (at least 5 characters, kept in the log) and click Confirm changes. All the changes are made together; you are asked to confirm first.
- Correct: the sheet leaves the list of sheets still to review and shows a green Correct mark under Show: Marked correct. Every payment line on that sheet flagged Paid more than once is also marked correct, so its Check shows OK on Broker Pay. Undo correct on this sheet puts the sheet back and takes back the line confirmations Correct made (a line you confirmed on its own stays). Your name and the reason are kept.
- Delete moves the whole pay sheet (the sheet, its payment lines, earning and deduction items and fuel purchases) out of the pay tables into matching Deleted tables. It is then out of every total, check and report. Nothing is lost: it is listed on Broker Pay under Show deleted and the Deleted tab, and Restore puts it back (refused if the same unit and pay period has been imported again since). The move is logged to Task 23 with your name and the reason. Because the sheet leaves the pay tables, the same workbook can be imported again.
- Only a sheet on this list, or the previous sheet of one, can be deleted here. Restrict the page in Manage Permissions to the people who may delete pay data.
> Deleting cannot be undone from the page. Compare the two sheets first.
## Orders paid more than once
Orders with more than one paid line across the pay periods. An order paid on a later sheet after a missed billing is normal, so these are for review, not errors. Also paid in lists the other sheets. Work with no order number is not listed.

=== payroll-broker-analysis | Broker Pay Analysis | Totals and trends across the broker pay periods
## What this page does
Adds up the imported owner-operator pay settlements over a range of pay periods so you can see how pay is trending and where it goes. Choose the year, month or one pay period at the top (it opens on this year); everything follows that range. Overview shows four tiles on one screen. Click any column heading to sort (not in Deductions); the Total row stays at the top.
> Expand opens one tile over the whole screen and shows its extra columns (gross, hourly, bonus, weekend, averages, fuel litres, company and so on).
## Tiles
Pay periods :: A chart of earnings and net pay for each pay period (hover a bar for the figures) and a table with units, loads, gross, hourly, bonus, weekend, earnings, deductions, net pay, average per unit and per load, deductions as a share of earnings, fuel and DEF litres, and the number of payment lines to review (not in TMW, paid twice or on a different tractor). A confirmed duplicate still counts there. Click a pay period to open it on Broker Pay.
Units :: Each unit over the range: pay periods paid, loads, earnings and its share of all earnings, deductions, net pay and the averages per pay period and per load.
Customers :: Payment lines found in TMW, grouped by the TMW Bill To: orders, gross paid, TMW revenue, Pay % of Rev and the revenue left after pay. Revenue is line haul + fuel surcharge + accessorials; Pay % of Rev is the gross paid divided by that revenue. Extra pay with no order is not included.
Deductions :: Every deduction taken from the pay sheets, one line per category with how often, the amount, HST, total and share of all deductions. Click a category to open the items inside it (Show all items opens every category). Different spellings of the same item are grouped, and hovering an item shows how each was keyed.
Charge checks :: Were the owner-operator charges taken correctly on every pay sheet? Choose Charge checks at the top. In the row of boxes, each charge has two: the words that pick the deduction out of the pay sheet, and the amount or rate you expect (Percent of and Show are beside them; click Check to run it). Checks union dues, insurance (as a percent of earnings) and O/O insurance. Hover a tile at the top (Union dues, Insurance or O/O insurance) to see which deductions the words picked up. Union dues and O/O insurance are checked as a dollar amount and insurance as a percent of total earnings (or of gross, your choice). Type the amount or rate you expect, or leave it blank and the one most pay sheets in the range use is taken as correct (shown at the top). A charge is flagged when it is Missing (the unit is charged it on other pay periods), Never charged (not once in the range), or at a different amount or rate, with the dollar difference. The deductions are found by the words in the boxes (if a tile says nothing matched, change the words to match how the pay sheet names that deduction). The By unit table counts the exceptions for each unit; Show switches the list between exceptions and every pay sheet.
## Notes
Pay data: restrict this page in Manage Permissions along with Payroll and Broker Pay.

=== payroll-brokers | Broker Pay | Owner-operator settlements and their payment lines
## What this page does
Shows what each owner-operator (broker) unit was paid for a two-week pay period, from the CBS Owner Operator pay workbook, and checks every payment line against the TMW orders.
## Tabs
Filters :: Laid out as on Driver Pay. Year, Month, Pay period (with arrows to the previous and next one) and Search (unit, company or driver) are at the top right. Terminal, Company and Status are the three tiles: click a row to filter by it, click it again or the All row to clear. The tiles, the cards and the Total row follow the filters.
Pay period :: One row per unit for the chosen pay period: loads, earnings, deductions, net pay and holdback, with totals at the bottom. Net pay can be negative (shown red) when a unit had deductions (insurance, union dues) but no loads in the period. Click a heading to sort. Click a unit for its earnings, deductions, fuel and payment lines. On the unit page click any section heading (Earnings, Earning items and Deductions open and close together; Fuel and DEF purchases and Payment lines each on their own) to shrink or expand; the page remembers your choice. Earnings and deduction lines that are $0 are left out.
Is this pay sheet correct? :: On a unit's page, under the figures at the top: type why the sheet is correct and click Mark as correct. The sheet shows Marked correct on the Pay period list, and every payment line on it flagged Paid more than once is marked correct too. Undo takes it back. Compare / delete opens the sheet on Compare Pay Sheets. Shown only to people allowed on Pay Repeats to Review.
Open the workbook :: On a unit's page, click the workbook's name to download the workbook that pay was imported from and open it in Excel, as on Driver Pay. It is a copy: changing it changes nothing here or in payroll. A workbook with no stored copy yet shows Copy path instead.
Carried forward :: On a unit's page, each line in the Deductions table has a CF (carried forward) button (for people who can compare pay sheets). Use it when a deduction was only a note to take the amount on the next pay and nothing was deducted on this one. The line is struck through, left out of Deductions and added back to Net pay (so a sheet that showed a negative net pay from such notes reads correctly), and left out of the totals on the Pay period tab and of the deducted figure on Broker Pay Fuel Check. The imported sheet is not changed. Undo puts it back. A re-import of the workbook means marking it again.
Compare selected :: Tick up to four pay sheets in the Pay period list (the box at the start of each row) and click Compare selected. They open side by side on the Compare Pay Sheets page, where each sheet can be marked Correct or Deleted (see Pay Repeats to Review). Shown only to people allowed on Pay Repeats to Review.
Status :: On the Pay period tab. OK (green) means nothing was found. Lines to review, Fuel missing, Fuel not in records or Lines and fuel (red) mean something needs a look; click it to open the unit. Marked correct (green) beside it means a person marked the sheet correct; hover for the reason and who. In the By status tile, Needs review, Marked correct and Contract check each list those sheets. Tick Show deleted to also list deleted sheets: they appear as grey rows marked Deleted (hover for who, when and why), with the figures they had, and are left out of the cards and totals. Click a deleted unit to view or restore it.
Deleted :: Pay sheets that were deleted: when, who and why, with a View / restore link. A deleted sheet is out of the pay period list, Lines to review, the fuel check, Analysis and every total, but it is kept and can be restored. Sheets deleted before that was possible show only what the Task 23 log kept; re-import their workbook to get them back.
Terminal :: The unit's Domicile on Maintenance > Vehicle Assets (shown once any unit has one). It filters here, on Lines to review and on Broker Pay Fuel Check.
What the red statuses count :: Payment lines that need a look, with the number beside the status. For people who can open Broker Pay Fuel Check, Fuel missing means the fuel records for the pay period have more diesel (over 2 L) than the pay sheet, and Fuel not in records means the pay sheet has more than the records. Fuel bought near the pay period's edge can show here until you open the unit, where the neighbouring pay periods are checked.
Choosing periods :: With nothing chosen the latest pay period shows. Choosing a year or month, or setting Pay period to All periods, lists every pay sheet in that range, with a Pay period column. The arrows keep the other filters. Clear filters clears the tiles and the search; the pay period stays.
Lines to review :: Every payment line, across periods, that does not check against TMW. For an order paid more than once, the Also paid on column lists every other pay period, unit and line it was paid on, each linking to that settlement (the same column is on a unit's payment lines). Filter by pay period or status, or find a unit, driver or order. Payment lines that do not check against TMW. No order lines are extra pay with no order number (such as hours missed on an earlier pay). An order delivered after its pay period was processed can show Not in TMW until it completes.
Stepping through drivers :: On the Pay period tab, Open first driver opens the first unit in the list. In a unit's header, the Driver arrows (with a count such as 3 of 24 drivers) step to the previous and next driver paid in the same pay period, and the Period arrows step the same unit to its previous and next pay period.
Confirming a duplicate :: On a line marked Paid more than once, Confirm OK (on the unit's payment lines or on this tab) asks why the pay is correct, for example the first load was cancelled and re-dispatched. The Check then reads OK, with your name and reason shown under it, and the line drops off the review list and the To review count. Undo puts it back. Choose Confirmed OK in the Status filter to list the lines that were confirmed. Needs sql/98.
## A unit's settlement
Previous and next pay period :: The Period arrows in the page header move to the same unit's previous or next pay period (hover for the date). An arrow is greyed out when the unit has no earlier or later pay.
Earnings :: Mileage pay (loaded and empty), the cement revenue share, hourly, bonus and weekend pay, then one line for each earning item on the pay sheet (for example In-Cab Training or Company Truck) with its total. The Total is the pay sheet's total earnings.
Deductions :: Insurance, fuel, DEF, union dues, repairs and the rest, with their HST.
Contract check :: For a unit whose local has a contract with broker rates on Payroll > Union Contracts (Local 879 from November 22, 2026), each rule is compared with the pay sheet: the pay for each load, insurance as a percentage of the load, hourly and weekend pay, the safety fund, the price per litre of yard fuel, cardlock fuel and DEF, and the $500 signing bonus. Click a clause to read it. Below contract means the broker got less, or was charged more, than the contract; Above contract is the reverse; Look at means a person has to decide. The pay period list shows the same in its Contract column.
Load pay :: Part of the contract check. Each load's Gross is compared with its tonnes in TMW (the contract's minimum at least) times the contract's rate for its billed miles on the delivery date. Within $1 counts as a match. Payment lines shows the contract's amount, the difference and the reason beside each load: the old rate, the minimum tonnes, another distance, or another amount (point at the reason for the rates). Split loads and loads to or from a yard are marked Look at, because the contract's rate table does not settle them.
Loads add up :: Part of the contract check. It shows when the earnings on the sheet are not what the payment lines total, for example a load with a Gross amount but a Total of $0.
Not checked :: Point to point and by-the-mile pay, waiting time, weekend pay and leave of absence costs.
Union local :: Comes from the Local number typed at the side of the unit's sheet. With no number there, the unit is not checked.
Fuel and DEF purchases :: Each purchase on the sheet, in litres. The Broker rate is the general Broker Yard or Broker Cardlock price, except for a unit whose union contract sets its own (Local 879 from November 22, 2026: yard $0.80, cardlock $0.85, DEF $0.80). The prices beside the heading are the ones on the pay sheet. When every purchase is matched and the litres and dollars agree, this section starts closed and its heading says All matched: click the heading to open it (it then stays open until you close it). For people who can open Broker Pay Fuel Check, the fuel purchase records for the same dates are lined up beside it in one table, priced at the Broker rate: a purchase on both sides shares a row (same day, litres within 0.5), and one on only one side shows a placeholder on the other and a line comparing litres and dollars deducted. A pay-sheet line with no purchase date is paired with the fuel record that has the same litres (within 0.5) instead of the same day. The records include the daily PetroPass, Stinson, Esso and yard-pump purchases that are not on the card file yet, so a recent purchase shows here without waiting for the monthly file. The Fuel check link opens the full comparison.
DEF is always priced at the Broker Yard rate on its purchase date, whether it was bought on the road or in the yard, and its total turns red when the deduction does not match. Diesel and DEF totals sit under the pay-sheet purchases. A purchase with no match is also looked for in the unit's previous and next pay periods. When it is found, the other side is brought into the same row in blue, with its own date beside the location, and the Check column says On previous pay or On next pay (with that pay period's end date) or Record (date) in the previous or next period. These borrowed entries are not counted in the totals, which stay for this pay period only.
Payment lines :: One row per order paid, with what TMW shows for the same order. Tick Only lines to look at to leave out the ones with nothing to check. Hourly, Bonus, Weekend, Total (when it is not just the Gross), Tractor, TMW Tractor, Also paid on and Note show only when a line has something in them. TMW Miles is the order's billed miles, with the truck's trip miles beside it when they differ, and TMW Tonnes is the order's weight; the pay workbook has neither. TMW Revenue is the order's line haul plus fuel surcharge plus accessorials (hover for the three amounts; accessorials are the true accessorial charge lines, with S-invoice charges under the order they belong to). Pay % of Rev is the gross paid divided by that revenue. Order 0 (extra pay with no order) has no TMW revenue. Orders delivered after the pay period was processed can show Not in TMW until they complete. A Total row stays pinned under the headings and adds up Gross, Hourly, Bonus, Weekend, Total and TMW Revenue (with the overall Pay % of Rev); it turns red and says so in the Note column when the lines do not add up to the total printed on the pay sheet. The Note carries text typed on the sheet, such as a cancelled load or a tripsheet not submitted.
## Check statuses
OK :: The order is in TMW, on the same tractor, and paid once.
No order :: Extra pay with no order number, such as hours missed on an earlier pay.
Not in TMW :: The order number is not in the TMW orders. An order delivered after its pay period was processed can show this until it completes. TMW only holds completed CBS orders delivered since 2025-01-01.
Paid more than once :: The order has more than one paid line, in this period or an earlier one.
Different tractor :: The line's tractor is not on the order in TMW.
## Good to know
> Dates that payroll typed with the wrong year (a December date written with the new year) are corrected on import.
> Pay periods are every two weeks. The Task 23 import loads each workbook; the pay period list shows what has arrived.

=== utilization-service-revenue | Service Driver Revenue vs Cost | What the contract drivers earned against what they cost
## What this page does
Puts each billed shift's cost next to the order revenue the driver delivered that day, then totals it by driver, week, invoice and shift. Only invoices whose shifts have been checked (opened once on Service Driver Invoices) are included; a yellow bar offers to calculate the rest.
## Boxes
Month / Invoice :: Based on the invoices. Pick a month (as on the invoice list) or one invoice (its period dates are used); the From and To dates fill in. Type your own dates to override both. The report refreshes as soon as any filter changes. Opens on the latest invoice.
Driver / Vendor :: The Driver list only shows drivers with a shift in the chosen dates (and vendor), and drops a driver who has none in a new period.
Revenue to :: Both drivers (split, the default) gives an order to the driver who did both the pickup and the delivery in full, or half to each when two drivers shared it. Delivery driver or Pickup driver credits the whole order to that one driver.
Cost :: Invoice amount shares the invoice's Amount (hours, adjustments, bonus, other charges, before HST) over its shifts by billed hours, so the totals tie to the invoice. Hours x rate counts only billed hours at the hourly rate.
## Columns
Cost :: What the contractor charged for the shifts, before HST.
Revenue :: Total Revenue Tax Out on the orders (line haul, fuel surcharge and accessorials, without sales tax). Falls back to line haul plus fuel surcharge if that column is missing.
Margin :: Revenue minus Cost. Red when negative.
Rev / Hr :: Revenue per billed hour. Compare with Cost / Hr: a driver is paying for themselves when Rev / Hr is higher.
Rev / Mile :: Revenue per TMW leg mile, loaded plus empty.
Chart :: Each week has a bar for each kind of work (pickup and delivery both, delivery only, pickup only) showing its revenue, then a total bar: total revenue with the total cost drawn over it, so a cost bar taller than the revenue bar behind it is a losing week. Trailer moves only counts shifts with TMW legs but no order.
Work (Shifts tab) :: P+D both ends, D delivery only, P pickup only, Trailer only.
Rev / MT :: Revenue per metric tonne of order weight (Total Weight) the driver handled. The weight is shared the same way as the revenue, and it is the actual weight, not the 35 MT minimum billed per order.
Loss shifts :: Shifts where the revenue was less than the cost.
No orders :: Shifts billed where the driver did no pickup or delivery (check the ID Map, or whether the driver really had no orders).
## How it is calculated
Cost :: The contractor's invoice before HST. With Invoice amount, the whole invoice Amount (hours, adjustments, bonus and other charges) is shared out over its shifts by billed hours. With Hours x rate it is just billed hours times the hourly rate.
Revenue :: Total Revenue Tax Out from the TMW orders, matched to the shift by the driver's TMW ID. A shift past midnight also takes the next day's orders when that day has no shift of its own.
Chart :: Splits revenue by what the driver did: both the pickup and the delivery, delivery only, or pickup only. The pickup day is the day the driver arrived at the pickup; an order with both ends counts on its delivery day.
Credit :: Split gives a both-ends order to that driver in full and shares any other order half and half between the pickup and delivery drivers. Delivery driver or Pickup driver credits the whole order to that one driver, so the other kind of order shows no revenue.
Trailer moves only :: Shifts with TMW legs but no order for the driver.
## Reading it
- A shift that runs past midnight also takes the next day's orders when that day has no shift of its own.
- Orders delivered by a mapped service driver on a day with no billed shift are not in the totals; the note under the table counts them.
- Click a column heading to sort. On the By driver tab, click a driver name to filter to that driver.
- Click the heading of Filters, Summary or Weekly chart to shrink or expand it. Your choice is remembered on this browser, and a shrunk section still shows its key numbers in the heading.
- On the Shifts tab, click a driver to open that day's timeline, TMW legs, GPS records and route map under the row (click again to close), the same layer as on Service Driver Invoices. Click the invoice number to open that invoice's shift check.

=== utilization-gps-xref | GPS Location Cross-Reference | How each customer's yard is found in the GPS
## What this page does
Tells the On-Time Delivery report how to find each customer's yard in the GPS data, and what to call it. A delivery is matched in this order:
1. **GPS geofence name**: pings whose place name equals the name saved here (spelled exactly as the GPS shows it).
2. **Position**: pings within the match radius (250 m by default) of the customer's position, which is the override if one is set, otherwise the position TMW sends with the order. Used when there is no name, or the name matches nothing.
3. **Stop**: the GPS stop that overlaps the entered arrival and departure times.
## Boxes
GPS geofence name :: What to look for in the GPS. Click the suggestion (the most common GPS place at the matched stops) to use it.
Show as :: The name the reports show for the customer's site instead of the GPS text. It does not affect matching.
Match radius (m) :: Metres around the customer's position that count as being at the customer. Blank is 250.
Override lat, lon :: A manual position for a customer whose TMW position is wrong.
## Checking a customer
- **Customer lat, lon** is the TMW position (or the address lookup if TMW has none); **GPS lat, lon** is where the trucks actually stop.
- **Distance km** turns red above the limit set in the filter bar (0.3 km by default). Open the Map to see which of the two is wrong. Nothing is changed automatically.
- **GPS pairing** shows how each customer's deliveries were matched, and warns when a name matches nothing.
## Saving
There is no Save button. A geofence name, override position, Show as name or match radius saves when you leave the box (Tab, Enter or click elsewhere).
## Past orders
Saving a geofence name, Show as name or match radius also re-pairs that customer's earlier deliveries, so old and new orders use the same name. The message beside the box says how many. Override positions only change the map and the distance check; nothing is re-paired for them.
## Customer position
It comes from TMW (imported with the orders) when TMW has one, otherwise from the address lookup. An override wins over both. The distance flag turns red above the limit in the filter bar (0.3 km by default).
## Everything at once
After many edits you can re-pair all deliveries in one go. In the DBA database run:
- EXEC dbo.RefreshOrderGpsStops @From='2026-08-01', @To='2026-10-15', @ForceFull=1;

=== utilization-service-invoices | Service Driver Invoices | Checking contract driver invoices against orders and GPS
## What this page does
Each contractor invoice is read from its PDF by the service driver import (Task 21) and kept one row per driver per day. This page lists the invoices, and for the one you open it checks every billed shift against the TMW orders and the driver's PeopleNet GPS records, so you can see what was billed that the trucks do not show.
## The list
Shifts to look at :: How many shifts of the invoice are not OK. It fills in a row at a time because every shift is looked up in the GPS.
Missing invoice :: (A Sunday or Ontario statutory holiday at either end of the gap is ignored, since those are not billed.) A red line between two of a vendor's invoices means no invoice period covers those days (for example one invoice ends Sun Sep 13 and the next starts Mon Sep 21, so Sep 14 to Sep 20 has no invoice). It is worked out per vendor from the Period dates, so overlapping periods leave no gap. The lines show in the newest-first order; sorting by a column hides them until the page is reloaded. Choose Missing invoices in the Checks filter to list only the gaps, and the Vendor and Period filters apply to them too. Click Mark OK on a red line when no invoice is expected (for example no service drivers were used on those days) and add a note: it turns green, no longer counts under Missing invoices, and Edit changes the note or removes the mark. Run sql/127 first.
Hours :: Shown as h:mm, so 461:30 is 461.5 hours.
Rate :: The invoice amount less any bonus, divided by the invoiced hours.
## Saved checks
Looking up orders and GPS for every shift takes time, so each invoice's check is calculated once and saved, and the page reads the saved copy. It is recalculated automatically when the invoice has not been checked yet, when its shift count changes, when a driver's TMW or PeopleNet ID changes on the Service Driver ID Map, when the check's rules in the database are changed, and (for an invoice whose period ended in the last 30 days) when the copy is over 6 hours old, because orders and GPS are still arriving. Press Recheck now beside the Checked time to recalculate one invoice straight away. The list shows the saved counts, so an invoice never opened shows "not checked yet".
## Marking a shift correct
On an invoice's Shifts tab, every shift whose Check is not OK (Review, No orders, No GPS, Not mapped and so on) has a Mark correct button beside its status. Click it, add a note saying why it is fine (optional) and save: the shift shows a green Correct tag with the note, and no longer counts as one to look at, on the Needs a look filter, the Drivers tab and the invoice list's Shifts to look at column. The calculated status is kept, so the Checks line still says what the check found; Reviewed is a filter choice for the shifts you have marked. Edit changes the note and Remove review puts the shift back. Recheck now does not remove reviews. The review belongs to the invoice, driver, work date and billed start, so it stays if the invoice is rechecked.
## Shifts tab
Date :: The work date. A shift that ends the next day shows +1 after the end time.
Billed Start, Billed End, Billed Hours :: What the invoice says.
Stops :: Completed CBS orders for the driver on the work date: the first pickup and the final delivery of each order. A middle leg of an order with several legs is not counted. The number in brackets is stops that day outside the billed shift.
First Stop, Last Stop, Tractor :: From the orders.
GPS First, GPS Last, GPS Hours :: The first and last PeopleNet record with the driver logged in to the ELD, moving or not, from 3 hours before the shift to 3 hours after it. Records come about every 10 minutes, so every GPS time is give or take 10 minutes.
Movement detail :: Tick Movement detail in the Column blocks menu above the table to add the movement columns, which use only records where the truck was moving (speed above 0).
First Moving, Last Moving :: The first and last record with speed above 0.
Pre-trip :: Minutes from GPS First to First Moving: on the truck before it rolled.
Post-trip :: Minutes from Last Moving to GPS Last: still logged in after the last movement.
Driving Hours :: First Moving to Last Moving, stops included.
Start To Moving :: Billed start to first movement. Positive means the truck moved after the billed start.
Stopped To End :: Last movement to the billed end. Positive means the shift was billed beyond the last movement.
Start Gap :: Minutes from the billed start to the first GPS record. Positive means nothing was on GPS yet when the shift was billed to start.
End Gap :: Minutes from the last GPS record to the billed end. Positive means the shift was billed beyond the last GPS record.
Over GPS :: Billed hours less GPS hours. Positive means more hours were billed than the GPS shows.
> Red means billed time the GPS does not show (gaps over 60 minutes, over GPS above 1:00). Amber means the reverse: the driver was on GPS more than 60 minutes before the billed start or after the billed end, or the GPS shows over an hour more than was billed. It may be unbilled work or a driver who stayed logged in, so open the day's GPS records to see whether the truck was moving.
Red numbers :: GPS starts or ends more than 60 minutes inside the billed shift (a gap over 60), or more than 1:00 billed over GPS. Amber is over half an hour billed over GPS.
Column blocks :: Use the Column blocks menu above the Shifts table to add or remove whole groups of columns: Orders, GPS logged in, Movement detail, TMW legs and Gaps vs billed. Date, driver, billed times and the check stay. Your choice is remembered in this browser.
Legs :: TMW legs the driver ran in the shift, from the legs table (loaded and empty). Legs, Loaded mi and Empty mi count them (red Legs: billed, but TMW shows none); First Leg and Last Leg are when the first started and the last ended. Leg Start Gap and Leg End Gap compare those with the billed hours the same way as the GPS gaps (red over 60 minutes billed beyond the legs, amber over 60 minutes of legs outside the billed hours). They are saved with the shift check, so run sql/90 once to add them.
Timeline :: Click a driver and the layer starts with four bars on one time axis: Billed, Orders (first to last stop), GPS logged in, and GPS moving. The TMW legs bar shows every leg the driver ran around the shift, loaded (purple) and empty (grey), with a table of them below (from, to, stops, loaded and empty miles); empty moves have no order, so they explain time the orders alone do not. Striped blocks on the GPS bar show pre-trip (logged in before the truck first moved) and post-trip (logged in after its last movement). The dashed lines mark the billed start and end, and amber shows time outside the billed hours, so billed hours, order times and GPS can be compared at a glance. Column headings on the Shifts table are colour-grouped the same way.
Filters :: On the invoice list, search by invoice number or vendor, or filter by Vendor, Period (any invoice whose dates touch that month) and Checks (shifts to look at, or not checked yet).
Sorting :: Click any column heading to sort by it, and again to reverse. This works on the invoice list, the Shifts table and the Drivers tab; blanks always sort last.
Driver :: Click a driver to open that day's GPS records as a layer under the row (click again to close): every PeopleNet record from 3 hours before the billed start to 3 hours after the billed end, with the records outside the billed hours shaded. The Covers column puts a small dot for every timeline bar the record's time falls inside (billed or outside it, orders, a TMW leg, the moving span, pre- or post-trip), so overlaps are visible per record. The route map sits beside the records (click a row to find it on the map). Hover a driver for the full name and the TMW and PeopleNet IDs.
## Check
Not mapped :: The driver has no TMW or PeopleNet ID in the Service Driver ID Map.
No orders or GPS :: Nothing was found for the shift.
No GPS :: Orders were found but no GPS, or the driver has no PeopleNet ID.
Review :: GPS starts more than 60 minutes after the billed start, or ends more than 60 minutes before the billed end.
No orders :: The GPS fits the shift but there were no stops in it.
OK :: Orders and GPS both fit the shift.
> A check is a prompt to look, not proof of a problem. GPS only works if the contract driver signs in to the ELD under their own PeopleNet ID, and gate data is not used.
## Drivers tab
One row per driver for the invoice: shifts, billed hours, GPS hours, hours billed over GPS (only shifts where more was billed than GPS shows), stops, shifts to review and shifts that are not OK. Click a driver to see that driver's shifts.
## Invoice totals
The line above the tabs compares the shifts on the page with the shift count and hours of the invoice's own shift lines. If they differ, the import read the PDF wrongly or lines are missing; check the import log (Task 21) before using the figures.
Adjustment :: Total Hours less the shift lines: hours billed that are not on a shift line, such as missing hours from an earlier invoice. Amber when positive. Red when negative, which means the shift lines add up to more than Total Hours, a billing error worth querying.
Other :: Hotel, meals, training and orientation charges from the invoice's note lines. They are taken out before the hourly rate is worked out.
Bonus :: Shows whether it is inside Amount or added after HST.
Invoice notes :: The invoice's note lines. Hover the (i) beside an invoice number in the list to read them without opening it.

=== utilization-service-map | Service Driver ID Map | Matching invoice names to TMW and PeopleNet drivers
## What this page does
A contractor's invoice names a driver by first name. This map ties that name to the driver's TMW driver ID (used to find the orders) and PeopleNet ID (used to find the GPS records). Until both are filled in, that driver's shifts show Not mapped on the Service Driver Invoices page.
## Boxes
Name on Invoice :: As invoiced, in capitals. The import adds new names itself with the IDs blank; it cannot be changed here.
Driver :: Pick the person from the Driver Assets list (IT / Driver Assets). Only Driver Service drivers are listed until you tick the box to list all drivers. The name shows when you hover the driver on the invoice page. Add a new person in Driver Assets first.
Driver ID :: One letters-based ID (for example SINGU2) that TMW puts on the order as pickup or delivery driver and PeopleNet puts on the GPS records. It is not the employee number. It comes from the PeopleNet ID on Driver Assets, filled in when you pick the driver.
PeopleNet ID :: The same ID as above (the ELD sign-in). It comes from Driver Assets (IT / Driver Assets, PeopleNet ID column), where it is set once for every report. To check an ID, look at Last GPS on that page: red "none" means no GPS records exist under it.
Active :: Untick for a driver who no longer works for the contractor.
Notes :: Anything worth remembering, such as which truck they drive.
## Saving
New names appear on this page after an import, with the IDs blank. There is no Save button. A box saves when you leave it, and its border turns green. IDs are saved in capitals. Rows that still need an ID are marked with an amber bar and listed first.
> Names are listed per vendor, so the same first name from two contractors is two rows.
> Two drivers on Driver Assets can have the same name, so the list shows the Emp # beside each name (and "terminated"). The driver is linked by Emp #, so pick the right one. If a driver shows 0 stops, check their PeopleNet ID on Driver Assets.

=== utilization-driver | On-Time Delivery | How this report is calculated
## Basics
- Orders are credited to the delivery driver and tractor, by **delivery date**. A redelivery counts as its own delivery.
- **Home Terminal** is the driver's terminal from the drivers list (IT / Driver Assets). Drivers that are not on that list use the driver scorecard instead (most recent terminal in the last 18 months).
- **Miles** are billed (order) miles.
- **Customer ID** and **City** are the receiving customer (consignee) and its city.
## On time, early and late
Percentages count completed delivery stops **that had an appointment**.
On Time or Early % :: The share that arrived by the latest appointment time (early plus within window).
Early :: Arrived more than 15 minutes before the appointment window opened.
Within window :: Arrived inside the window, or up to 15 minutes before it opens.
Late 1-15, 16-30, 31-60, over 60 :: Minutes after the latest appointment time, each as a % of deliveries with an appointment.
Late % :: The share that were late. The **Late %** button beside Columns chooses which late buckets are counted (all four by default).
Min Early / Min Late :: Minutes the truck arrived before the window opened, and minutes after the latest appointment time (blank if it was not late).
Avg Min Early / Late :: The average over deliveries that arrived before the window, and over late deliveries.
## Rank
- In the By Driver view, drivers are ordered by the metric chosen in **Rank by**. Ties share a rank.
- Drivers with fewer deliveries with an appointment than **min deliveries** (10 by default) are not ranked and show a dash. Lowering the minimum ranks more drivers, but with very few deliveries one good or bad week decides the ranking.
## Time on site
**Minutes on site** is arrival to departure at the delivery, as entered on the order. The GPS version is under GPS detail.
## GPS detail ~ when GPS pairing has been run for the date range
The truck's GPS is matched to each delivery, and these columns are measured from it:
GPS Min On Site :: Time inside the matched stop, geofence or position area.
Yard Min Before / After :: How long the truck was there before the entered arrival, and after the entered departure.
Wait Min Before Window :: Time between arriving and the appointment window opening.
Stop Before Arrival :: The longest stop (15 minutes or more) in the three hours before arriving, which is usually where the truck waited.
Left Pickup, Transit, Drive, En-Route Stop :: The trip from the pickup departure to the GPS arrival. Transit is the total, drive is moving time, and en-route stops are the stops in between.
Late Cause :: **Left pickup too late** (driving alone would not have made the appointment) · **Stops en route** (driving plus stops did not) · **GPS on time (entered late)** (the entered arrival was late but the GPS shows it arrived in time) · **Other / unexplained** · **No GPS / pickup data**.
> Click an order to see its GPS detail: the entered arrival and departure (red) beside the GPS ones (green), the appointment window, and every stop and drive in between.
## How a delivery is matched to the GPS
Set per customer on the GPS Location Cross-Reference page. The first of these that finds the truck is used:
1. **GPS geofence name**: pings whose place name equals the name saved for the customer. It has to be spelled exactly as the GPS shows it.
2. **Position**: pings within the match radius (250 m by default) of the customer's position. That is your override if one is set, otherwise the position TMW sends with the order. Used when there is no name, or the name matches nothing.
3. **Stop**: the GPS stop that overlaps the entered arrival and departure times.
The customer's **Show as** name replaces the GPS place text at that site in the order popout. It does not affect matching.
## GPS check
- A delivery is flagged **Mismatch** when the GPS arrival or departure differs from the entered one by more than the minutes set in **GPS mismatch over** (5 by default).
- The **Arrival / Departure vs Entered** columns show GPS minus entered. Negative means the GPS says earlier.
- **Mismatches only** limits the report to the flagged deliveries.
## Renaming columns
Click the pencil beside a column heading to rename it. The names are saved for you only, and **Reset column names** brings the originals back.

=== fuel-yard-dips | Yard Dips and Deliveries | Daily dips of the two Belleville tanks, Brantford's inventory, and the deliveries into each yard
## What this is
The Belleville yard has two tanks and the supplier invoice does not split them, so the dip of each tank is keyed in here and the two are added into ONE volume for reports.
## Keying a dip
1. Pick the date (today to start with).
2. Check the time (it starts as now; change it to when the dip was actually taken, or clear it if unknown). Key in Tank 1 and Tank 2 in litres. Combined shows as you type.
3. Press Save dips. Keying the same date again replaces that day's readings.
Edit :: Puts that day's readings back in the form so they can be changed.
Delete :: Removes both tanks' readings for that day.
## Reading the list
Combined L :: The two tanks added together. It only shows when both tanks were dipped that day; otherwise it says only 1 tank.
Change L :: Combined volume minus the previous day that has both tanks. Red (negative) is fuel used, green (positive) means a delivery arrived in between.
## The stat pills
- Blue pills are Belleville and amber pills are Brantford. Each yard now ends with two delivery pills: the number of deliveries in the dates (hover for the litres; it turns red when some have no invoice found) and the latest delivery's litres and date.

## The four tiles
Belleville tanks and Brantford tanks :: The hand dips (with the form to key one) and the Brantford daily inventory file, as before.
Belleville deliveries :: A rise in the combined dip volume that the yard pumps do not explain: the rise between two dips plus the litres pumped out in between. The window shows the two dips it was found between.
Brantford deliveries :: The tank monitor's measured deliveries, with the start and end time.
ProFuel, ProFuel L, Supplier, Invoice and Invoice L :: The delivery as the pump system (ProFuel) recorded it, which is when it was entered, so it can be later than the truck. A ProFuel delivery with nothing to join in the same yard within a day gets its own row marked ProFuel entry only. The supplier invoice is the one ProFuel matched; if it matched none, the nearest invoice for that yard within 3 days; red when there is none.
Expand :: Each tile has an Expand button that shows it full size. Reconciling the dips against the pumps and invoices stays on the Yard Tanks page.
## Good to know
Reports read the combined volume from the view dbo.vFuelYardDipDaily (column TotalL), one row per day.
> A missing dip day just means the next Change L covers more than one day.

=== fuel-yard-tanks | Yard Tanks | Bulk diesel tank level, use and deliveries
## What this is
The yard's bulk tank has a tank monitor that reports once a day at 4:00 AM. This page shows where each tank stands, how fast it is being used and when fuel was delivered. Litres are net (corrected to 15 \u00b0C) unless it says gross.
## Reading it
Tank cards :: Litres and how full the tank is, the reading time (red if more than 2 days old), room left, level and temperature. Water shows only when there is some.
Days left :: Litres in the tank divided by the average daily use over the last 14 days.
Tank use against pumps :: Blue is the tank's use between one reading and the next, amber is what the yard pumps gave out in the same time, both put on the date of the later reading. A green triangle marks a day a delivery arrived.
Reconcile :: One row per pair of readings: tank used, pumped, and the difference. Differences over 5% are red. Temp is the tank temperature at the two readings. Net is corrected to 15 °C, gross is as measured, so comparing both to the pumps shows how much temperature matters. Running is the total difference from the first row shown: steady means an offset, growing means fuel not on a pump transaction. A row with a delivery is less exact, because the tank figure depends on the delivery measurement.
Deliveries :: Each bulk delivery into the tank, newest first, with how full the tank was before and after. The ProFuel column shows the same delivery as the pump system recorded it: the time it was entered (which can be later than the truck's arrival), the litres and the tanks. A delivery that appears in two sources on the same site within a day is shown once with both figures; one only ProFuel knows about gets its own row. Deliveries with no invoice are listed in a note above the table.
Deliveries against supplier invoices and the tank :: Each diesel delivery on the sheet next to its supplier invoice and the delivery the tank monitor measured (net litres, same site, within 3 days). Tank vs Invoice L is the tank litres minus the invoice litres. A delivery the tank saw that is on neither the sheet nor an invoice is added as a Tank only row. Anything other than Match in the status column is red. On a Site differs or Supplier differs row, press Use invoice when the sheet is wrong, or Sheet is right when the invoice was made out to the wrong place. The flag clears with your name beside it; Undo puts it back. This does not change the sheet or the invoice, so correct the Yard Fuel sheet too if you want it fixed at the source. Belleville has no tank monitor, so its tank figure is estimated from the dip sheets: the window starts at the last dip before the invoice date and ends at the first dip after the next day (an invoice has a date but no time, so a dip taken later that day may already include the delivery). Delivered is the rise between those two dips plus the litres the yard pumps gave out in between. When two invoices fall in one window, the one rise is measured against their combined litres and each row says it is shared. When ProFuel (the pump system) has recorded the delivery against the invoice, the window comes from the time it was entered instead: the last dip before that time and the first dip after the last tank entry. The dips column then says ProFuel.
Invoice price against the yard price :: Each diesel invoice's price per litre next to the yard price on Fuel Pricing for that site on the invoice date. Differences over 2 cents are red.
Bought against pumped :: Litres delivered into the yard tanks each month, beside what the yard pumps gave out. The difference is the change in the tank plus anything not on a pump transaction.
Sorting :: Click a column heading in any table to sort by it; click again to reverse. Blank cells always go last.
## Good to know
> Use starts to show after the second daily reading. Other yards will appear here once their monitors are imported; use the Site box to pick one.

=== fuel-yard-check | Yard Fuel Check | Yard pump system against the fuel-card file
## What this is
Yard fuel and DEF now come from the yard pump system, imported hourly. Until now yard fills only arrived in the monthly fuel-card file. This page lines the two up so you can see whether they agree before the reports switch to the card file.
## Reading it
Month rows :: One row per month and product. Card file says whether that month's card file is in. Match, Close, Qty differs, No card row and No pump row count the fills in each state; Litres diff % is how far the two totals are apart.
Click a month :: Lists that month's fills. By default it hides plain matches so only the differences show; change it in the Month Detail box.
Confirm correct :: On a fill that did not match (No card row, No pump row, Qty differs), press Confirm correct once you have checked it. It moves to Confirmed correct in the Month Detail box and no longer shows under Needs review. Remove leaves a bad or test fill out of the check (the pump and card records are not changed); see them under Removed in the Month Detail box. Undo puts either back. Confirm all shown does the fills listed. Confirmed fills come off the Qty differs, No card row and No pump row counts and off the stat bar; the Match and Close counts and the litres are unchanged.
Reports read :: Which source the reports use today: Pump, or the card file with the pump filling the months the card file is not in yet. It is changed in SQL, not on this page.
## Good to know
> Close means the two agree within tolerance; Qty differs means the fill matched but the litres are apart. No card row is a pump fill with no card purchase; No pump row is the reverse. Card not in yet is a pump fill in a month whose card file has not arrived.

=== fuel-fillups | Fuel Fill-ups | Fill-ups from the tank level, matched to fuel cards
## What this is
PeopleNet has no fill-up alarm, so a fill-up is found from the tank level: a rise of 10 points or more between one PerformX report and the next. Each is matched to the fuel-card purchases for that unit on the same day or the day before.
## Reading it
Company and broker :: The first box in the Fill-up group: Company only, Broker only, or both, from Owned on Lists > Vehicle Assets. It narrows the table, the unit and driver lists, the stat bar and the Gauge calibration list.
Rise :: How many points the tank went up. Most real fills end at 95 to 99 percent; rises of 10 to 20 points can be gauge movement, so the page starts at a rise of 20 or more. Change it in the Fill-up box.
Before % / After % :: The tank level before and after. A red Before figure means the tank was at 25 percent or less.
Usable tank (L) :: The Usable Tank (L) entered for the truck on Lists > Vehicle Assets: what a fill from empty to full really takes. Blank until it is entered.
Est. litres :: The litres added. Plain figures are Measured: the Rise times the truck's own measured litres per point (the median of its recent purchase-matched fills, needing 3 or more). A figure with a grey ~ is Tank size: the Rise times the truck's Usable Tank (L) from Lists > Vehicle Assets, used until that truck has enough fills to measure. Hover over a figure to see which, and the litres per point. The fuel level is Tank 1 only (no truck reports Tank 2), so this is a guide: the pump and card litres are the real numbers.
Gauge calibration :: The list under the table: each truck's measured litres per point against its entered tank, biggest difference first. It explains why one truck's estimate differs from its tank size.
Suspect fuel sensors :: A list under the table of trucks whose fuel level looks broken over the last 14 days: No level reported (blank or 0 every period), or Level never moves while the truck burns fuel. Every truck fills at the end of its shift, so a level of 100 at the daily snapshot is normal; a level stuck near 100 is listed only when no fill-up was seen. Fuel burned is rough. Send this list to the shop.
Fuel check, last 14 days :: A list under the table, shut by default, that tests each truck three ways over whole days: Engine (the fuel the truck's engine reports burning), Pump (litres bought for the fill-ups seen: yard pump, else card, else supplier) and Gauge (this page's litres estimate for the same fill-ups). Pump vs engine % and Gauge vs engine % show each side's difference from the engine; more than 15% is amber. Worst trucks first; click a heading to re-sort. Only fill-ups with a known purchase count on the Pump and Gauge sides (Not matched shows the rest). A truck marked "no engine fuel" cannot be checked this way. High pump and gauge against a normal engine suggests a bad tank size or level; a high engine figure may be PTO use or a reporting fault.
Implied tank (L) :: The litres actually bought (yard pump, else card, else supplier) divided by the Rise: the tank size that fill-up suggests. Only shown for rises of 20 points or more. It turns amber when it is more than 15% away from the truck's Usable Tank (L); a truck that is always off by about the same amount probably has the wrong tank size entered. The Tank off by 15%+ tile counts those fill-ups; click it to show only them.
Matched to :: Card means the fuel card was used for that unit that day or the day before; Yard pump means the yard pump system has a fill for that unit the same day. For a yard match the Card cost (the pump's own cost, blank when it has none), Card location (the yard) and Card date columns show that fill. The Card column has the card number: the last 4 digits for PetroPass and Stinson, the card that activated the pump for a yard fill. PetroPass or Stinson means that supplier's daily data has a purchase for that unit the same day or the day before, so a fill in the current month can be matched before the monthly card file is in. For those matches the Card cost, Card location (with the card's last 4 digits) and Card date columns show that purchase. A purchase with a time must fall around the fill (30 minutes either side of the tank readings); one with no time, like Stinson, matches by day. No card purchase (red) is the one to look at: possible fuel bought off the card, or a fill neither the card nor the pump has. Card file not loaded means the fuel-card file for that month has not been imported yet, so nothing can be said.
Location :: Where the fuel was bought: Yard pump (all yards, or Belleville or Brantford), a supplier (PetroPass, Stinson) or a fuel-card location. Only fill-ups that have a match have a location, so unmatched ones show under All locations only.
Stat bar :: Click No card purchase or Started low to show just those fill-ups; click Fill-ups for all.
## Good to know
> Fill-ups only go back to when the PeopleNet feed was switched on. The fuel-card file is imported monthly, so the current month shows Card file not loaded until it is in.
> A truck with two tanks can show two rises for one fill.

=== payables | Payables | Vendor and contract driver invoices in one place
## Pages
IT Payables :: IT vendor invoices since 2020, with vendors, accounts, services and their rates.
Wash Payables :: Truck and trailer wash invoices checked against the vendor's rates, with vendors and each unit's wash history.
Service Driver Invoices :: Contract driver invoices checked shift by shift against orders and GPS.
Service Driver Revenue vs Cost :: What the contractors invoiced against the order revenue their drivers delivered.
## Good to know
> Drag the cards to put them in the order you like; the order is saved for you.
> The Service Driver ID Map, which matches invoice names to TMW and PeopleNet drivers, is on the Lists page.

=== payables-washes | Wash Payables | Truck and trailer wash invoices, vendors and unit history
## What this shows
Washes are uploaded from the wash log on the Import wash log page (home page). Each invoice then waits here for its cost to be keyed in. Five tabs: Wash invoices, Vendors, Vendor rates, Unit wash history and Import invoice PDF.
## Wash invoices
One row per vendor invoice, with No cost first so the backlog is easy to see. Invoice numbers repeat between vendors, so an invoice is always its vendor plus its number. Filter by vendor, cost status, year, month (both by invoice date, or the first wash date when there is none) and invoice number. Click a heading to sort.
Group the list by Vendor, Year, Month and Unit with the buttons above the table: click a button to add a level, click it again to remove it, and the order you click is the nesting order. Years and months use the invoice date (the first wash date when there is none). Each group shows its invoice count, how many have no cost and its total; click a group heading to fold it. By Unit lists an invoice under every unit on it, so those counts overlap and no totals are shown. Year and month groups follow the column you sort by; vendors and units are listed in order (units as numbers, invoices with no units last). Click an invoice to open it in place: the units that were washed, and the cost form (invoice date, amount, fuel surcharge, tax, total, notes). Tax fills in at 13% of amount plus fuel and the total adds them up; type over either if the invoice differs. Tick units in the list and Remove ticked units takes them off the invoice (for a unit listed twice, or on the wrong invoice); the cost is not changed, so re-check the amount against the rate afterwards. Delete invoice (bottom right of the opened invoice) removes the invoice, its units and any cost, after a confirmation; use it for placeholder invoices that should not exist. Save cost marks the invoice as keyed. When the vendor has rates, Rate expected is shown beside the amount.
## Cost status
No cost :: Washes were logged but no cost has been entered yet.
Check :: Tax is not 13% of amount plus fuel, the total is not amount plus fuel plus tax, or the amount is more than $1 away from the vendor's rates. Saving a cost on the Invoices tab confirms it, so an amount that differs from the vendor's rates (but is correct) no longer shows Check; the tax and total checks still apply. A cost imported from a PDF shows Check for a rate difference until it is saved here.
OK :: The cost adds up and agrees with the rates.
Find missing fuel (button above the table) :: Lists invoices (for the vendor chosen, or all) where the total is more than amount plus tax and the tax is exactly 13% of amount plus that difference, which means a fuel surcharge was on the invoice but never saved, so it shows Check. Tick the ones to fix and the difference is saved as the fuel surcharge.
Off the rate (a Cost status filter) :: Lists only the invoices whose amount is more than $1 away from the rate in effect on the days the units were washed, whether or not the cost was already confirmed, so after a vendor's rates are entered on the Vendor rates tab you can look at just what is off. Fix the rates (or the invoice) and the invoice drops out of the list. Invoices with no rate for every unit have no expected amount and are not listed.
Set amounts by unit (button on an open invoice) :: By default the invoice amount is split evenly over its units, or by the vendor's rates. Click it to type each unit's amount; the units you have not typed share the rest evenly, and the total must equal the invoice amount. Save amounts stores them (the Split column then shows Manual and the fuel surcharge and tax follow each unit's share). Back to the automatic split clears them. Needs sql/134.
## Vendors When you key an invoice or add a unit by hand, each unit is looked up to decide truck or trailer: a unit on the Vehicle Assets list is a truck and one on the Trailer Assets list is a trailer (those numbers end in TK; type just the number, the TK is added for the lookup); a unit on neither list is entered as typed (a t in front of the number, or the Truck / Trailer picker).
The vendor list, active vendors first by default. Click a vendor to edit its address, contact, phone, email, truck and trailer rates (price per wash before fuel and tax; a bunk truck can have its own Bunk rate, otherwise it uses the Truck rate), status and notes. Add vendor creates a new one. Merge into another vendor is for one vendor spelled two ways: the invoices move over and the old name is kept as an alias so the wash log still matches. Click a vendor to edit it, change its rates, mark it inactive or merge it into another name. A truck is a bunk when its Type on Vehicle Assets says so; every other unit uses the Truck rate. The invoice check adds up each unit's rate. The Invoices link beside a vendor's name opens the Wash invoices tab filtered to that vendor.
## Vendor rates
Each vendor's price per wash over time, one row per rate: type (Truck is a daycab or standard truck, Bunk, Trailer), the rate, the date it starts, the date it ends (type an end date, or leave it blank and the rate runs to now or until a later rate starts; a blank end is shown as the day before the next rate starts, marked auto), the change in dollars and percent from the rate before, where it came from and a comment. An invoice is checked against the rate that applied on the day the unit was washed, so a price increase no longer makes older invoices show Check. Add rate creates one (leave Starts blank for the original rate); Edit and Delete change it. Each invoice is checked against the rate that applied on the day the unit was washed, so an increase no longer makes older invoices show Check. Vendors with no rates here keep using the rates on the Vendors tab. Once a vendor has rates for a type, that rate box on the vendor form is read-only and shows the rate in effect today.
Run through invoices (choose a vendor first) works out, from the amounts already invoiced, when a vendor's price changed; you review the steps and choose which to add. Each invoice amount is divided by the units on it and grouped into runs of the same price; invoices that mix truck types are skipped. A one-off odd invoice does not create a step.
Scan all vendors does the same for every active vendor in one go, without the tick-boxes: it adds each price step it finds (Source: Invoice history) and skips any that match a rate already on file, so it is safe to run again. Then review the list and change or delete anything that is wrong.
## Import invoice PDF
Choose one or more vendor invoice PDFs, or Outlook e-mails saved as .msg files (every PDF attached to the e-mail is scanned), holding Ctrl or Shift to pick several, and press Scan. They are shown one at a time; each can be saved or skipped, and a summary follows. The vendor, invoice number, date, amount, fuel surcharge and tax are read from it and shown to check or correct before anything is saved. Units numbered 800 to 899 are not imported; the tick box leaves their amount out and recalculates tax and total. The PDF is compared with the units on the wash log, and the units already on the log for that invoice are listed with their wash dates (green = also on the PDF, amber = not on the PDF); when the unit picker is showing, click one to add it to the units washed. If the invoice already has a cost saved, choose Replace (overwrite it), Update (fill in only what is blank) or Skip. The cost is saved, and units on the PDF that are not on the wash log can have wash records created for them (tick box, with the wash date, which starts as the PDF's service date; each unit has its own tick box and a unit number you can type over to correct); units already on the invoice are never changed, so the wash log stays the master. Scanned (picture-only) PDFs cannot be read.
## Viewing the invoice
Each scanned PDF is shown on the card (first four pages) under View the invoice, so the numbers can be checked against the original. Click a page to enlarge it and click it again to shrink it.
## Invoice layouts
Vendors lay their invoices out differently, so the Import tab reads each PDF in one of these layouts and shows which one it used. Table: activity, description with the unit numbers, quantity, rate and amount (R&S Supreme, Prime). Service order: item lines such as "Tractor washed" and the fuel surcharge, with a second page listing the trucks (Professional Mobile Wash). Itemized: activity, quantity, rate, tax and amount, with the unit numbers listed one per line under the activity and the fuel surcharge as its own item (HydraForce Power Washing). Simple: one description line that lists the unit numbers (a range such as 210-211 counts every unit in it) with a single amount, then GST/HST and the total (Craig's Mobile Wash); its units are read as trailers when the description says tanker or trailer, and you can change the type of any unit on the card. A JPEG or PNG photo or scan of a paper invoice is read with OCR (the server needs tesseract-ocr and imagemagick installed) and is always read as this simple layout; the amount, tax and total are usually right but the invoice number, date and unit numbers can have mistakes, so the card warns you to check them against the picture. When the invoice is already on the wash log, click a unit in the list of log units to add it to (or take it off) the units read from the invoice; the quantity and rate each follow. A vendor's layout can be set on the Vendors tab (PDF layout); left blank, the layout is worked out from the PDF. On the service-order layout the units are not printed on the invoice itself: the roster page is in the invoice view, and you tick the trucks marked washed on it (or type the unit numbers). When no truck lines can be read from an invoice, the card says so and lets you type the unit numbers (and choose Truck or Trailer) yourself. A new layout needs a sample invoice to be added. Itemized invoices that put a date in front of each line (Done-Rite) give every unit its own wash date, shown beside the unit when wash records are created, and units listed with hyphens (2051-2501-160-2054) are read as separate units. Lavage Multi (Quebec, in French) is read as its own layout: the work date, work ticket, quantity and CAMION price, with TPS and TVQ added together as the tax. The truck numbers are handwritten on the work tickets (the picture PDF in the same e-mail), so key them in the Units box; that picture PDF is skipped without an error. When a line gives no unit numbers, its "Which units were washed?" box lists the units on the wash log for that invoice with their dates; click one to pick it for that line (the same truck can be picked on several lines), and a line whose date matches the log exactly is filled in for you. Rai Mobile Wash (one line such as TRUCK WASH=2354=2653=2361=$135.00) is read with the units split on the equals signs and the rate worked out as the amount divided by the units. The invoice has no wash date, so enter it where the wash records are created. Truck wash receipts (Blue Beacon: one truck, its wash lines joined, HST) and Odoo-style invoices with Untaxed Amount (Northern Touch: the trailer wash line carries the trailer number, extra axles and brushing are add-ons with no unit of their own) each have their own layout. An invoice number can contain a space (04-01-043 802). When an e-mail has both a PDF and a picture of the same receipt, only the PDF is read. Northern Touch invoices from 2023 have "Date & Time" (day first) instead of an invoice date, and a "Tractor / Trailer" line for the truck plus a trailer wash line, so both the truck and the trailer number are picked up; the receipt date is used as the wash date. For a handwritten invoice, use Add invoice on the Wash invoices tab: pick the vendor, type the invoice number, date, amount, fuel, tax and total, and optionally one line per wash date with the units (Oct 3: 2254, 2353, t351; a t in front of a number makes it a trailer) to create the wash records too. It becomes the same card as a scanned invoice, with each date and its units, so choose the vendor and save as usual. Photos (JPEG or PNG) are read by AI, handwriting included, when ANTHROPIC_API_KEY is set in config/config.php (the server needs outbound HTTPS to api.anthropic.com): the vendor, invoice number, date, each wash date with its units, tax and total are filled in, with a note of anything the AI was not sure about. Always check it against the picture shown below. Without the key, or if the AI service cannot be reached, the photo is read by OCR as before and the reason is shown.
## Cost analysis
Cost per wash across vendors, types (truck, bunk, trailer), assets and terminals, using every wash on an invoice whose cost is saved. Price trend by year shows the average per wash each year with the latest change in dollars and percent, so an increase stands out in red. Fair price across vendors compares each vendor with the market average and with the cheapest vendor for the same kind of wash (tick within the same terminal to compare like with like) and shows what the washes would have cost at the cheapest vendor's average. By asset lists each unit's first and latest price, the change, and its average against the average for its type. Filter by type, vendor, terminal and wash dates, and choose whether the price is the wash only, wash plus fuel surcharge, or the total with tax. The terminal is the truck's Domicile on Vehicle Assets; trailers have none recorded. Per-wash cost on an invoice with several units is each unit's share of the invoice (even, by vendor rate, or the amounts you set), so use Vendor rates and Set amounts by unit to keep it exact. Download CSV saves the table on screen.
Price trend by year :: Average cost per wash for each year, by vendor and type. "Latest change" compares the last two years that have washes (the current year is partial, but it is an average so it is still comparable). Where a vendor charges different amounts for trucks and trailers, group by vendor and type so the mix does not hide a real increase. Group by up to three levels (vendor, type, terminal, asset) and click a group row to fold or open it; each group row shows the average for everything under it.
Frequency :: Some trucks are washed weekly and others every two weeks. Days between washes is the average gap between an asset's washes in the dates chosen (several assets in a group are pooled), and Frequency labels it Weekly (9 days or less), Biweekly (10 to 18), Monthly (19 to 45), Less often, or Once when there is only one wash. The Frequency filter keeps only the assets washed at that rate, so you can compare the price of weekly washes with biweekly ones. It is an average, so a skipped week moves it. Frequency uses the actual wash dates only: a monthly invoice often carries one date for every wash, so a wash dated the same as its invoice is left out of the gaps (an asset with only those shows Invoice date only). Choose All dates, invoice dates too in Frequency from to include them.
Seeing the washes :: Click the last group row (or an asset on By asset) to list the washes under it with date, vendor, invoice, asset and cost. Open invoice shows that invoice on the Wash invoices tab in a new tab, already opened, so a wash booked to the wrong asset can be fixed there (delete the unit and add the right one).
## Unit wash history
Pick Truck or Trailer and a unit (as on the wash log). Every wash is listed with the unit's share of the invoice cost, plus a year, month and day summary above it: click a year to see its months and a month to see each wash, with the count, wash cost, fuel, tax, total and average total at every level. The share is the vendor's rate for that unit (bunk or daycab rate for a truck) when it has one for every unit on the invoice, otherwise the invoice is split evenly across its units. Washes on invoices with no cost yet show no cost.

=== payables-it | IT Payables | Vendors, accounts, services, rates and invoices
## Where the data came from
A one-time import of the IT_Payables workbook. New invoices are keyed in with + Add invoice on the Invoices tab (see below); vendors, accounts and rates are edited on their own tabs.
## Tabs
Invoices :: One row per invoice. Click a row to see its lines. Totals above follow the filters. Information-only lines (shown in italics) are not part of the sub-total.
Change $ / Change % :: How the invoice total compares with the previous invoice on the same account (red = higher, green = lower).
Trend chart :: The button above the table shows totals by year or by month for whatever the filters select; hover a bar for the details, or use Show table.
Vendors & accounts :: Every vendor, with one row per Company ID from the old Company Profile (site, service type, account number, addresses, invoice count, last invoice).
Services & rates :: One row per rate, with the dates it applied (From / To; the latest To shows current). Rows from the rate sheet, built from the invoice history (Source: Invoice history) or added here are stored rates and can be edited; rows marked Invoices are worked out from the invoices (each time a fixed amount changed) and cannot be edited. Greyed rows are services that were billed on invoices but never listed on the old profile. Click a row, or use + Add rate, to enter a new rate with the date it starts; the previous rate ends the day before. Use the By buttons to group; pick several and they nest in the order you click.
## Editing an account
Click an account row on the Vendors & accounts tab to edit it. The old value is kept in the history below with the date the change takes effect, so you can tell what was on an invoice at the time. Vendor name, former names and remit address belong to the vendor, so changing them changes them for all of that vendor's accounts. Renaming a vendor keeps the old name in Former names automatically, and Search on the Invoices and Vendors & accounts tabs finds a vendor by its former names too.
## Renewals
The Renewals tab tracks when a service started and when it renews or expires: a hardware support renewal, a software subscription, a phone plan with its long-distance rates. Each vendor is one row, soonest renewal first, with its next renewal, the days left (green, amber at 90 days or less, red at 30 days or less, dark red when expired) and that service's current cost. Click a vendor to open every renewal and subscription it has, past ones included, each with its current cost (the rate in effect today, or the amount it was last billed) and the earlier periods underneath. Click Set a renewal date, pick the vendor, then one of its services (or + A new service for this vendor), and enter the dates; Edit on a row changes them, and clearing both dates stops tracking. Show Current only hides expired and inactive services. Per month and Per year show what each renewal costs (a vendor row adds up its current services): a per month rate is times 12, a per year rate is divided by 12, and a billed amount is spread over the months of its term. A rate per invoice is treated the same way, as the cost of the whole term from the Started to the Renews / expires dates; without those dates, or for a rate per minute, the columns show a dash. Edit amount beside a cost opens its rate. The rates on the Services & rates tab keep their own From and To dates. Run sql/133 first.
## Turning an invoice line into a service
An invoice line that is not tied to a service shows an Add as a service link when you open the invoice. It creates the service on that invoice's account (choose Fixed, Variable or Usage billing, and optionally the renewal / expiry date) and links the line to it; if the account already has a service with that name, the line is linked to it instead. When adding an invoice, tick Also add this charge as a new service under a line that is typed in by name. The service then appears on the Services & rates tab, and its renewal can be tracked on the Renewals tab. Run sql/133 first so the page may add services.
## Adding an invoice
Click + Add invoice above the Invoices table, pick the account (only active accounts are listed; to add an invoice to an inactive one, mark it active on the Vendors & accounts tab first), enter the invoice number (blank is fine for auto-billed accounts) and the invoice date. The lines are filled in from the account's active services at today's rates (variable services start blank); change the amounts to match the invoice, remove lines that are not on it, or add a line for a one-off charge. The Pick a line list shows the charge lines from that account's last 6 invoices (each different service and amount once, newest first, with how many times it appeared); clicking one adds it as a new line you can edit. + Add a new line adds a blank one. The sub-total adds up the lines, the tax is 13% of it and the total adds them up; type over any of them if the invoice differs (an invoice with no HST, say). The same account, date and number cannot be added twice. After saving, the list reloads with your filters and grouping kept.
## Good to know
- Greyed services were billed on invoices but never listed on the old profile.
- Per-minute lines are minutes times the workbook rate, so they are estimates.
- Vendor names are as typed in the workbook (typos kept for now).
- Some invoice numbers repeat; they were imported as they were.
=== telematics-511-map | Ontario 511 Map | Tractors and Ontario 511 information on one map
## What this shows
The company's tractors (positions from Asset Locations) on a map with the Ontario 511 information as layers you switch on and off. Everything is read-only and comes from the 511 tables, which load every 5 minutes. A banner shows any 511 alert, and a warning appears if the 511 feed has not updated for more than three intervals.
## Tractors
Red tractors have a 511 event on their route ahead (the straight line from the truck to its delivery). Blue are all others. Grey have had no GPS fix for an hour. A black ring means the delivery is late. Click a tractor for its driver, duty status, trailer, next stop, On time, route ahead, road condition and the three nearest truck rest areas or service centres with their parking and fuel. A dashed blue line shows the anticipated route to the delivery. The route is a straight line, not the driving route. The filters (Duty Status, On time, Tractors) change which tractors are shown, and the counts above the map follow them.
## Layers
Closures and incidents (on by default): red lines are full closures, amber lines are other incidents. Roadwork / construction is a separate layer, off by default; a roadwork event that is a full closure still shows under Closures and incidents. Click one for its description, planned end, how many tractors are within 25 km and how many have it on their route. Planned roadwork (not started yet) is shown dashed grey when switched on. Truck rest areas (P) show hours, truck parking, fuel and food. Service centres (S) show commercial parking, fuel and food. Inspection stations (I) are locations only: the 511 feed does not say whether they are open. Cameras are shown once you zoom in; click one to open it on 511. Details open in a panel beside the map (so they never cover the markers); Close or Esc hides it. The Cameras near link in the panel lists the nearest cameras, with a caret to show or hide them.
## Good to know
- Distances and the straight-line route are approximate. Check 511 or call the driver before changing a plan.
- Access needs both this page and Asset Locations in Manage Permissions, because the tractors and 511 layers are read through that page's data files.

=== customer-rates | Customer Rates | Agreements, rates and contract rules for each account
## Sharing contacts
Contacts :: Each contact shows as plain text so nothing is changed by accident. The email is a link that opens a new message in your mail program, and each phone and mobile number is a link that calls it (or opens your phone program). Everything else for a contact is in the Actions menu at the end of its row: Edit turns the row into boxes with Save and Cancel (Cancel puts back what was there), Share with adds the contact to another account, Stop sharing with takes it off one, and Delete removes it. A contact from another account is marked "from" with that account, and one shared with others is marked "also on"; the names are links to those accounts. Primary is kept for each account separately.
Shared contacts :: a contact can be on more than one account (Heidelberg CDN$ and US$ share people, say). Pick the other account under Share with in the contact's Actions menu; it then shows on both. Editing the contact on either account changes it on both. Delete on the account the contact belongs to removes it from every account; on an account it is only shared with, the choice reads Remove from this account and takes it off that account only. The Contacts list shows a shared contact under each account it is on, and the counts on the customer lists include them. Needs sql/272_Create-RateContactLink.sql.
## Contract rules and the audit
Fuel surcharge as a share of FCA TL % :: for a contract that sets the surcharge to a percentage of the FCA fuel surcharge (St. Marys: 75% of the prior month's average FCA), the fuel program's price source is FCATL (Heavy TL is FCAHEAVY, LTL is FCALTL). The audit takes the month before the pickup, averages the FCA weekly surcharge % for that band (dbo.FuelPriceFcaDetail, loaded by the fuel import), takes the contract's share of it and compares that percent of the line haul with the surcharge billed. The weekly % table has to be loaded for the month before; a month with no FCA % shows as no FCA %.
Mileage tariff :: for an account with a mileage tariff (rate by distance band) and no lane for the load, the line haul is checked against the band for the order's billed miles (rounded up to a whole mile), per ton unless the table's rate unit says per load. A table titled Ex <place> only applies to loads from that place. A load with no billed miles, or miles beyond the last band, is listed as no band.
Minimum tonnage and Saturday premium :: a rule with the code MIN_TONS makes the line haul check use at least that many tons (St. Marys: 35). A rule with the code SATURDAY gives the Saturday premium percent next to the Sunday and holiday premium (HOLSUN).
Agreement terms drive the audit :: for an account with no formal contract, type the agreement as clauses on its page and the Contract Audit reads them: loading / unloading detention (free time, $ per hour, $ per quarter hour), Saturday and Sunday / holiday premiums (% of the line haul), minimum tonnage and minimum hours. It also reads flat charges worded like "Cancellation Charge: $500.00" or "Drop Charge (...): $300.00 per day" (matched to TMW lines by the charge's name and a few usual synonyms; the words used are shown on Contract Rules), and one free time shared between loading and unloading ("3 hours free combined at loading and unloading": the two on-site times are added and the free time is taken off once). A green line under a clause shows what the audit took from it ("Audit reads: ..."); a clause with no green line is not checked. If the account has a loaded contract rule for the same thing, the rule is used and the clause is ignored. The Contract Rules forms are only needed for an exception the wording cannot give.
Hourly lane rates :: most lanes are paid by weight. For a lane that is paid per hour, click Per hour on that lane's row (it turns blue with a tick; click again to undo). The Contract Audit then checks that lane's line haul as rate x hours instead of per ton. Put the agreement's billing into one rule: Add rule > "Hourly lanes: minimum hours and billing blocks" (on Contract Rules or Contract Compare), which fills the minimum hours and the block size from the agreement terms (Imacro: 5 hours, then 15 minute blocks at a quarter of the hourly rate each). The hours checked are the stops' pickup arrival to last delivery departure, rounded up to the next block and never less than the minimum. Without that rule the audit reads the minimum from a term such as "Minimum hourly charge is 5 hours" and uses 15 minute blocks. A load billed at exactly the minimum with no stop times passes; any other load with no stop times is listed as not checkable. The Per hour button appears once sql/291 has been run.
Contract rules :: the fuel surcharge program and its price schedule, the accessorial policy and the business rules taken from the agreement, each with the contract section it came from. Open it from a customer (Contract rules).
Rules from the agreement terms :: for an account with no formal contract, enter its rules from the Agreement terms instead. On Contract rules, Add rule (Accessorial policy tile) takes a loading or unloading detention rule (rate per hour, free hours, billed in steps of so many minutes with a charge per step, maximum hours) or any other charge, plus the TMW charge words that identify it on TMW lines. Add rule on the Business rules tile enters a rule people should know about (shown for reference). Agreement clause to copy from fills in the text and source from one of the account's Agreement terms. Set from agreement on the Fuel surcharge program tile sets the surcharge as a share of the previous month's average FCA surcharge % (the share, the TL / Heavy TL / LTL series, and the match tolerance). Rules entered this way show Agreement terms as their source and have an Edit button; rules loaded from a contract are not changed here. An account has one loading and one unloading detention rule, because the audit reads them by those names.
Contract audit :: runs those rules against the account's completed TMW orders (Contract audit on the customer). It needs the account's TMW code (the Bill To ID in TMW).
Match to TMW :: finds each lane's receiving company in TMW. The lane's company name, street (from its Notes) and city are compared with the consignees on TMW orders from the last 3 years, and the best matches are offered. Pick one and Save, or Accept all strong matches (name and street both fit). Once a lane has its TMW Consignee ID, the audit finds a load's lane by that ID instead of by the plant name. If two lanes are plants of one company at one address, both can carry the same ID.
## Contract Compare
Contract Compare :: the agreement terms, fuel surcharge program, accessorial policy and business rules of every customer side by side, one row per customer. Pick one customer at the top to see only that account; the search box looks through all the text. The tiles at the top count active customers that have none of an item: click one to list just those. Customer, Terms, Rules and Audit at the start of each row open that customer, its terms, its Contract Rules and its Contract Audit, where everything is changed.
Reordering :: the small up and down arrows beside each agreement term and each rule move it one place and save at once. Accessorial rules are matched to TMW charge lines in the order shown, and the first rule whose TMW charge words appear wins, so put the more specific charge above a general one.
## What the audit checks
Fuel surcharge :: each order's surcharge against the schedule for its pickup month. The month's price is the FCA weekly price issued on the last Thursday of the month before (the FCA week that contains that Thursday; the FCA price setting at the top can use the week after instead). The percent applies to the line haul only.
Line haul rate :: line haul against the lane rate times the order's tons. The lane is found from the consignee's TMW ID when the lane has been matched (Match to TMW), otherwise from the consignee's name and city; a load from the backup plant is checked against the backup rate. Choose the weight unit if TMW weights are not in tonnes. A load to a place that is not in the awarded agreement is checked against the account's other lane rates (the add-on lanes, e.g. a Lane rates table): the line haul against the flat rate per load, from the same pickup city, or per ton when that table's rate unit says so.
Holiday / Sunday premium :: an order delivered on a Sunday, or on an Ontario or Quebec holiday as the contract lists them (by the consignee's province), earns the premium on the line haul. The audit lists those orders where it is not billed, or billed at a different amount.
Accessorial charges :: each TMW accessorial line is matched to a contract charge by its TMW charge words (Contract rules, Accessorial policy: type the words TMW uses for the charge). Hours over the maximum, a rate different from the contract and flat charges that differ are listed. Lines that match no contract charge are listed as Not in the contract.
Difference :: billed less contract. Positive means we billed more than the contract allows; negative means we billed less than the contract gives.
Resolving a finding :: when a finding has been dealt with (for example TMW had a wrong rate, we overbilled, and it has been corrected), tick it in the Findings box and click Resolve selected. Pick the reason, add a note, and click Resolve. It leaves the open list and the Billed above / below contract totals, and a Resolved tile counts them. Nothing is deleted: choose Resolved in the Findings box to see every cleared finding with who cleared it, when, the reason and the note, so the error stays on record. Reopen puts a finding back. A finding is tied to its order and its billed and contract amounts, so if the order is rebilled and still differs, the new difference shows as a new open finding.
## Good to know
- Detention is checked from the arrival and departure times TMW has: the pickup stop for loading (1.5 hours free) and the delivery stop for unloading (2 hours free, counted from the appointment when the truck arrived early). Time past the free time is paid in quarter hours, up to the 8 hour maximum. Where TMW has no times for a delivery, the GPS arrival and departure are used. A billed charge that differs from this, or detention owed but not billed, is listed as a Detention finding. If plant staff allowed an early unload, the time really runs from the arrival, so an early truck can show as billed more than owed.
- The 90-day invoice deadline cannot be checked either (no invoice date); from October 2 the audit shows the December 15 year-end cut-off.
- Business rules marked Reference are for people: they are shown so the paperwork rules are in one place.
- The fuel schedule in the contract prints $0.61 to $0.64 without a minus sign; the formula shows they are credits, so they are stored as negative.

TXT;
