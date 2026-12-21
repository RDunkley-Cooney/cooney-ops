# Deploy notes 2026-12-21: LocationIQ key out of the code

**Done 2026-12-21.** As found on lamp: the Python service is disabled and `/etc/customer-summary.env` does not
exist; the live key is in `/etc/intranet/config.php` (PHP pages). The new key went there, the old one is deleted.
The steps below are for the day the Python service is used again.

The old LocationIQ key was written into `server.py` as a default, and it is still in the Git history.
It must be **rotated** (a new key made, the old one deleted); taking it out of the code alone is not enough.

## What changed
- `server.py`: no default key. It reads `LOCATIONIQ_API_KEY` from the environment only. Without a key it logs one
  line at start-up and skips geocoding (addresses are retried later, never flagged as bad).
- `deploy/customer-summary.service`, `deploy/geocode-warmup.service`: the `LOCATIONIQ_API_KEY=REPLACE_ME` lines are
  gone; the key lives only in `/etc/customer-summary.env` (already loaded by both services).

## Run order (on lamp)
1. On https://my.locationiq.com/dashboard create a new key. Don't delete the old one yet.
2. Put the new key in the env file (root-only file, not in Git):
   `sudo nano /etc/customer-summary.env` and add or replace the line `LOCATIONIQ_API_KEY=<new key>`.
3. If `/var/www/intranet/config/config.php` (or `/etc/intranet/config.php`) has `define('LOCATIONIQ_API_KEY', ...)`,
   put the new key there too (the PHP pages in customer-summary use it).
4. If the installed unit files still have `Environment="LOCATIONIQ_API_KEY=REPLACE_ME"`, remove that line:
   `sudo systemctl edit --full customer-summary` (and `geocode-warmup`), then `sudo systemctl daemon-reload`.
5. Copy only `server.py` to `/var/www/intranet/customer-summary/`.
6. `sudo systemctl restart customer-summary`
7. Delete the old key on the LocationIQ dashboard.

## Check
`sudo journalctl -u customer-summary -n 50`: there should be **no** line "LOCATIONIQ_API_KEY is not set".
Open Customer Summary > Regions: new addresses get a map position.
