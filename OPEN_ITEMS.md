# Open items (as of 2026-12-21)

Update this file when something is finished or started. Newest first within each area.

## Repo vs live scripts (found 2026-12-23)
- **SYSTEMS-PC: done.** All scripts in `C:\PS1` and `C:\Imports\Lib` were compared; 8 imports and the shared module were older in the repo
  and now hold the live versions (snapshot 2026-12-23).
- **Esso invoice import:** rebuilt and in `C:\PS1` since 2026-12-23; first real file expected 2026-12-24.
- **lamp, whole Intranet compared again 2026-12-25** (Rob's full copy, no config): 365 files, all the same as the repo except
  `lists/driver-assets/index.php` and `save.php`, which only lack the undeployed lead hand change (sql/287). No need to ask Rob for
  single files before the next Intranet deploy unless someone edits on lamp directly.
- **lamp: done.** 334 Intranet files identical; the only differences were our own undeployed changes. The Python loaders in
  `/opt` were newer than `imports/<feed>/`, which now hold the live versions (`debian/` already matched lamp: keep the two the same).
  `/opt/ps-consumer/ps_peek.py` and `/usr/local/sbin/intranet-health.php` were missing and are added.
- `customer-summary/server.py` and two `deploy/` files on lamp still held the old LocationIQ key (rotated and deleted 2026-12-21); the
  clean versions go with the Fuel Cards deploy.
- `Import-GPSData.ps1` and `Import-TruckData.ps1` are in the repo but not in `C:\PS1`, and have no scheduled task there: ask Rob if they are retired.
- `C:\PS1\tools\256_Import-CustomerRates.sql` (generated, customer rates) is left out of the repo; `rates_import.py` there is older than `Intranet/tools/`.
- Still not in the repo: Data Health checks, feed schedules, the task list and SQL Agent jobs (Rob's Windows login was denied; needs an
  SSMS export with an admin login).

## Fuel (data)
- Petro-Canada card alerts (Exception Monitoring Report PDF, was taken for an invoice): live 2027-01-01. Left: zip Intranet_20270101e, help text only. See
  `imports/fuel-yard/DEPLOY_NOTES_20270101_PetroPassAlerts.md` (scripts 40 and 41, Import-FuelYard.ps1, zip Intranet_20270101d).
- **Payables log (Cardlock workbook) fixes**, then re-drop it in the fuel Inbox; FUEL_ESSO_PAYABLES clears on its own:
  enter Esso 17-119140 (Feb 16 2026, $9,259.12; check it was paid); JAN row 33 17-118328 $9,868.01 -> $9,864.51;
  invoice # typos: OCT row 31 17-113513 -> 17-113512, OCT row 33 17-114112 -> 17-114431, NOV row 33 17-115642 ->
  17-115954 (all 2025), Mar row 34 17-120665 -> 17-120917, May row 32 17-122629 -> 17-122634; 17-129997 when paid.
- Esso 17-115336 (Nov 10-16 2025): billed $51.41 more than loaded (probably a DEF fill or fee missing from the
  Transactions file); 17-115954 $6.68. Check Esso's invoice detail or accept.
- Esso 17-128689 (Oct 26-31 2026) shows no Paid status.
- Durham invoice 63368362 (2026-03-03): site fix still says Belleville; ProFuel says Brantford. Flip it on the Intranet.
- DEF bulk deliveries: only on the Yard Fuel sheet (no supplier invoice import yet). Need a DEF invoice sample.
- Diesel on the Yard Fuel sheet is fully covered by invoices + ProFuel. If Rob stops typing diesel there, switch the
  Intranet Deliveries comparison to ProFuel vs invoice first.
- Yard price sync (23 / 23a + 07): confirm 23a and the new 07 were run.

## Data Health
- FLEET_LIST "Asset list disagrees with TMT or the data": MaxItems is now 100, so it runs again. 19 of its items are broker
  trucks flagged for OWNER OPER, which is normal: run `checks/data-health/sql/01_FleetCheck_BrokerOwnerOper.sql`, then go
  through what is left.

## Intranet
- Union Contracts, Locals 91 and 938: deployed 2026-12-27 (files, `sql/292` to `294`). Zip 20261228a (holiday hours entered as Hours) copied 2026-12-28.
- Drivers, hire date for vacation (Vac. Hire): live 2026-12-28 (`sql/295`, zip 20261228c). Rob enters the dates of the drivers who moved divisions.
- Driver Pay, "Corrected" row on the West pay of April 26, 2025: done 2026-12-28 (script 09; new Import-DriverPay.ps1 in C:\PS1, live copy matched the repo first). First real run of the new import not seen yet.
- **On hold until Rob has spoken to payroll (2026-12-28):** Canada Day 2025 pay, East, period ending July 5, 2025.
  - HAMELINK, CHRIS (Local 91): no holiday hours; 11 sick hours paid ($326.04) with no date on the workbook. Sick day = July 1: wrong code only
    (mark reviewed). Any other day: 11 holiday hours ($326.04) owed. No Stat line in the pays of June 7 to August 2, 2025.
  - DOWD, ARTHUR: settled by Rob, 2026-12-28: part time, so no holiday pay. The contract's holiday clause (35.01) has no part-time exception; But the October 24, 2026 East workbook gives Dowd 11 holiday hours for Thanksgiving, so payroll should confirm which is right. The 33.25 hours on one day in that same pay are Dowd's, noted "Sept 21-29" on the sheet: several days entered as one.
- Driver Pay contract check, pay for earlier days (zip 20261228d, `includes` only): to copy to lamp.
- Locals 91 and 938, waiting for Rob: does Local 931 fall under the agreement; is the May 2025 U.S. mileage of $0.57 a typo; signed 2024 contract;
  the October 24, 2026 pay lines to look at.
  Waiting on Rob: a signed 2024 copy, whether Local 931 falls under the same agreement, and the 2027 raise date when it comes.
- Customer Rates: deliveries targeted2563-2575 sent, not known which are uploaded. `sql/291_Add-Lane-Rate-Unit.sql`
  must be run (adds RateItem.RateUnit; the Per hour button needs it). `sql/290_Add-FCA-Share-Fuel-Program.sql` written,
  never run or tested. All of it was tested on stand-in data only; first real runs may show SQL errors
  (e.g. column limits on RateRuleItem / RateFuelProgram).
- Customer Rates assumptions to confirm: Imacro hourly billing (pickup arrival to delivery departure, 15-minute blocks,
  5-hour minimum); Hutcheson (HUTHUN) cancellation / drop wording; Mapei "no extra charges for loading times" not
  checked. Agreement-term reading is new: spot-check small accounts.
- Unanswered: hide the Contract Rules "Add rule" forms now that terms drive the audit?; what "I had to click the list on
  and off" meant on Contract Compare.
- Ideas not built: copy a customer's terms as a starting point; editing contract-loaded rules (save.php refuses);
  Contract Compare note in page-notes.php predates the final row-reorder design.
- Fuel > Esso invoices page (`fuel/esso-invoices/`) has no Fuel menu entry yet (nav file).
- Code scan: `it/deliveries/status-run.php:34` is correct (raw message only used to recognise a case); mark accepted.

## Repo
- Done 2026-12-21: LocationIQ key rotated (new key, Forward Geocoding only, in `/etc/intranet/config.php` line 71;
  old key deleted, removed from `server.py` and from the unit files on lamp). The Python `customer-summary` service
  is inactive and disabled (and `/etc/customer-summary.env` does not exist): Customer Summary runs on the PHP pages.
  Decide whether to remove the Python service and `server.py` / `geocode_warmup.py`.
- Live Intranet config is `/etc/intranet/config.php` (functions.php reads it first). Check whether a stale
  `/var/www/intranet/config/config.php` or `/etc/ops-reports/config.php` also exists, and delete it if unused.
- `db/live` vs scripts: see `db/LIVE_VS_SCRIPTS_20261221.md` (30 scripts out of date, 107 objects with no script,
  `vPMDueByUnit` and `vw_ImportDailySummary` scripted but not on the server).
- Done 2026-12-21: shared includes checked and CLAUDE.md corrected; `db/live` exported (DBA 230, TMWAMS 2,951).
