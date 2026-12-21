# Customer Summary

Origin/destination map, lane analysis, daily/weekly/monthly summaries, error reports, geocode
status and regions. PHP, like the rest of the Intranet: the pages sit behind the normal login
(page key `customer-summary`) and read `[DBA].[dbo].[OrdersReporting]` through the same
`report_ro` connection (`get_pdo()`) as the fuel reports. There is no separate service.

All aggregation, filtering and charting runs in the browser; the server only hands back rows.

## Pages

| URL | Page |
|---|---|
| `/customer-summary/` | Home (links, latest delivery date, last refresh time) |
| `map.php` | Customer Hotspot Summary (map) |
| `lanes.php` | Lane Analysis |
| `daily.php` | Day / Week / Month Summary |
| `errors.php` | Error Reports |
| `failures.php` | Geocode Status |
| `regions.php` | Regions |

## Orders data notes (2026-10-10)

- `OrdersReporting` now also includes 0-mile and 0-revenue orders (filters are only delivery date
  >= 2025-01-01, status CMP, RevType1 CBS). Every per-mile / per-MT ratio on these pages already
  returns 0 when the divisor is 0, and the Error Reports page lists the zero-mile and zero-revenue
  orders. Order counts will be higher than before.
- New columns `[Total Revenue Tax Out]`, `[Sales Tax]` and the table `dbo.OrderAccessorials` are now read by the
  pages (cached with each order). Three new metrics appear on Day/Week/Month Summary, Map and Lane Analysis
  (stat bar, popups, breakdown/table columns, year-over-year columns):
  - **Accessorials** = SUM of `OrderAccessorials.[Amount]` where `[Category] = 'Accessorial'` per order
    (excludes fuel, tax, minimum and line haul; credits net out). 0 when the table is missing.
  - **Revenue (Tax Out)** = `[Total Revenue Tax Out]` (all revenue on the order, sales tax excluded).
  - **Sales Tax** = `[Sales Tax]`.
  `Revenue`, `Fuel` and `Total Revenue` keep their old meaning (line haul, fuel surcharge, line haul + fuel).
  A copy of OrdersReporting without the two new columns still works (they read as 0). `report_ro` needs
  SELECT on OrderAccessorials (`sql/75`). The cache rebuilds by itself on the next page load.

## How the data gets refreshed

The orders table is reloaded every 3 hours (starting 6 AM, SQL Agent job `usp_RefreshOrdersReporting`, Task 17), so the page data is cached in a file instead of querying
SQL on every request:

- `orders_cache.json` (+ `orders_meta.json`) is rebuilt from SQL as soon as the table no longer
  matches it: each request (at most once a minute, `CS_CHECK_INTERVAL`) runs a quick row-count +
  checksum query and compares it with the fingerprint stored when the cache was built. So a
  reload that finishes between page loads is picked up on the next page load. Reload Data
  (`POST api/reload.php`) and `refresh.php` still force a rebuild.
- If a rebuild fails, the previous data keeps being served and the home page says so.
- Optional: have cron rebuild it right after a load so nobody waits:
  `php /var/www/intranet/customer-summary/refresh.php`

## Geocoding

Every customer/origin address is looked up once with LocationIQ and cached forever in
`geocode_cache.json` (shared by everyone). Page requests only ever read the cache. Lookups run in
`geocode-warmup.php` (CLI), which is started in the background by Reload Data / Refresh Geocode
Cache, and by `refresh.php`. Addresses confirmed unfindable go to `geocode_failures.json`
(Geocode Status page). Manual region and location corrections are `region_overrides.json` and
`geo_overrides.json`.

## Settings (optional; put them in `config/config.php` as `define(...)`, or as environment variables)

| Setting | Default | Meaning |
|---|---|---|
| `LOCATIONIQ_API_KEY` | none | Required for geocoding. Rotate at my.locationiq.com |
| `CS_DATA_DIR` | this folder | Where the cache/override JSON files live. The web server user must be able to write there |
| `CS_CHECK_INTERVAL` | `60` | Seconds between checks of the SQL table against the cache |
| `CS_CACHE_MAX_AGE` | `21600` | Fallback age limit, used only if the table can't be checked |
| `CS_ORDERS_TABLE` | `[DBA].[dbo].[OrdersReporting]` | Source table/view |
| `CS_PHP_BIN` | `php` | PHP CLI used for the background geocode run |

## Files

- `lib.php` - orders cache, JSON stores, LocationIQ geocoder and address helpers
- `api/*.php` - rows, meta, reload, geocode-cache, geocode-failures, geocode-refresh,
  region-overrides, geo-overrides (all require the `customer-summary` page permission)
- `geocode-warmup.php`, `refresh.php` - CLI scripts (cron / background)
- `.htaccess` - blocks direct download of the JSON/lock/log files and the CLI scripts

## Cron (optional but recommended)

```
# after a SQL load (adjust the time): rebuild the cache + geocode new addresses
30 3 * * *  www-data  php /var/www/intranet/customer-summary/refresh.php >> /var/www/intranet/customer-summary/geocode_warmup.log 2>&1
```

## Unlinked S-invoice charges (`unlinked.php`)
Read-only list of `OrderAccessorials` lines where `[Link Method]='Unlinked'` (S invoices with no parent order found, mostly cancelled loads). Same layout as the Accessorial Analysis page: Date Selections (by bill date) and Category filters that apply on change, a stat bar, and sortable drill-downs (S Invoice > Code, Month > S Invoice > Code, Code > S Invoice > Month) ending in the charge lines, plus CSV export. A Bill To column, view and CSV column appear automatically once `OrderAccessorials` has a `[Bill To]` column for S invoices (it does not yet). OFFLIN and PRODEL are counted as Accessorial. Needs `[Source Invoice]` / `[Link Method]` deployed and SELECT for `report_ro` (sql/75).

## Accessorial analysis (`accessorials.php`)
Standalone, server-side, read-only. True accessorials (`OrderAccessorials` `[Category]='Accessorial'`) joined to `OrdersReporting` on `[Order Number]`, selected by the order's delivery date. Header filters match the other pages: Customer Selections (Bill To), Date Selections (All Data, prior year, current YTD, custom range, month, quarter), Currency, plus Charge code and Source (on the order / S invoices). Shows totals (attach rate, average per order, % of line haul, S-invoice portion), by charge code, by month, three drill-down views (Bill To > Code > Month, Month > Bill To > Code, Code > Bill To > Month) ending in the charge lines, sortable at every level (up to 20,000 lines on screen, CSV up to 50,000). Click a code or customer to drill in.
