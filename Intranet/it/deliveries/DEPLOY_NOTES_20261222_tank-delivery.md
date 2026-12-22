# Data Check: a gap in tank deliveries is not "behind" (Dec 22, 2026)

The tank delivery report repeats the last fuel drop until there is a new one, so days with no drop looked like missing data.
"Tank delivery" and "Fuel: TankMonitor" (the same drops) now show No new delivery. Whether the daily PDF arrives is still checked on Feed status.

- **SQL / grants:** none.
- **Copy to lamp** (`/var/www/intranet`), together: the changed files under `it/deliveries` (nav, validation, dashboard) and `includes/page-notes.php`.
- **Check:** Tank delivery: BRANTFORD and Fuel: TankMonitor show No new delivery on Validation.
