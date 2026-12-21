# Ontario 511 Loader (Task 28) - Deploy Notes

Loads the Ontario 511 developer API (511on.ca) into CnySQL1 / DBA every 5 minutes: events (incidents, closures,
roadwork), road conditions, alerts and construction projects, with history, plus the seasonal load, camera,
inspection station, truck rest area and service centre lists.
It runs as a systemd timer on the Debian server, next to the Platform Science consumer, with the same settings-file
pattern.

## Files

| File | Run where | What |
|---|---|---|
| `sql/01_Ontario511_Tables.sql` | CnySQL1 / DBA (admin) | tables (events, history, points, road conditions, lists, feed status, staging) |
| `sql/02_Ontario511_Procs.sql` | CnySQL1 / DBA (admin) | apply procedures (new / changed / cleared + history), feed status, purge |
| `sql/03_Ontario511_Views_Functions.sql` | CnySQL1 / DBA (admin) | active views, feed status view, near-position / near-line functions |
| `sql/04_Ontario511_Grants.sql` | CnySQL1 / DBA (admin) | grants for the loader (the existing `import_svc` login) and read access for report_ro / reporting_svc |
| `sql/05_TaskHeader_Row_Ontario511.sql` | CnySQL1 / DBA | TaskHeader row 28 (stops if 28 is taken) |
| `sql/06_Ontario511_Alerts_Construction_Cameras_ServiceCentres.sql` | CnySQL1 / DBA (admin) | alerts, construction projects, cameras, service centres: tables, procedures, views, functions, grants |
| `on511_loader.py` | Debian `/opt/on511/` | the loader (one run, then exits) |
| `on511_check.py` | Debian `/opt/on511/` | connection check |
| `debian/on511-loader.service`, `.timer` | Debian `/etc/systemd/system/` | every 5 minutes |
| `debian/env.example` | Debian `/etc/on511/env` | settings, including the developer key |

## Deploy

1. **SQL (CnySQL1):** run 01, 02, 03, 05, 06, then 04 (grants). No new login: the loader uses `import_svc`, like the
   other imports.
2. **Debian:**
   ```bash
   sudo useradd --system --no-create-home --shell /usr/sbin/nologin on511
   sudo mkdir -p /opt/on511 /etc/on511
   sudo cp on511_loader.py on511_check.py /opt/on511/
   sudo python3 -m venv /opt/on511/venv
   sudo /opt/on511/venv/bin/pip install requests pymssql
   sudo cp debian/env.example /etc/on511/env
   sudo nano /etc/on511/env        # ON511_KEY, SQL_PASSWORD (import_svc), TASK_SQL_PASSWORD (TaskUser)
   sudo chown root:on511 /etc/on511/env && sudo chmod 640 /etc/on511/env
   ```
   - The developer key goes **only** in `/etc/on511/env`.
   - If `pip install pymssql` fails, run `sudo apt install build-essential freetds-dev python3-dev` and try again.
   - The server reaches HTTPS already (Platform Science), and 511on.ca uses the same port 443.
3. **Check:**
   ```bash
   sudo -u on511 bash -c 'set -a; . /etc/on511/env; set +a; /opt/on511/venv/bin/python /opt/on511/on511_check.py'
   ```
   - The check expects three PASS lines: the key is accepted, the SQL login works, and Task logging works.
   - It uses one API call.
4. **First run in the foreground:**
   ```bash
   sudo -u on511 bash -c 'set -a; . /etc/on511/env; set +a; /opt/on511/venv/bin/python /opt/on511/on511_loader.py'
   ```
   - The first run loads the first six feeds, 7 seconds apart: about 40 seconds, plus the point upload for road
     conditions.
   - The other three (inspection stations, truck rest areas, service centres) load on the next run.
5. **Start the timer:**
   ```bash
   sudo cp debian/on511-loader.service debian/on511-loader.timer /etc/systemd/system/
   sudo systemctl daemon-reload && sudo systemctl enable --now on511-loader.timer
   systemctl list-timers on511-loader.timer      # next run
   journalctl -u on511-loader -n 50              # last runs
   ```

## How it runs

- **Schedule:** every 5 minutes, it loads the feeds that are due.
  - Events every 5 minutes, road conditions and alerts every 10, construction projects hourly.
  - Seasonal loads and cameras daily; inspection stations, truck rest areas and service centres weekly.
  - Intervals are set in `/etc/on511/env`.
  - At most 6 calls per run (`MAX_CALLS_PER_RUN`), 7 seconds apart, in that order of priority. The API limit is 10 per
    60 seconds. Feeds that don't fit wait for the next run.
- **Events and road conditions:**
  - The whole feed is compared with what is stored:
    - New items are added (FirstSeenAt).
    - Changes are written: events when 511's LastUpdated changes; road segments when the condition, visibility or
      drifting changes.
    - Anything missing from the feed gets ClearedAt. If it comes back, ClearedAt is cleared and logged as Reappeared.
    - Every change is a history row.
  - An empty feed, or one with under 30% of what is active, is not applied (WARNING), so a 511 outage never clears
    everything.
- **Points:**
  - Each event's polyline is decoded and filled in every 1 km; road segments every 2 km.
  - An event with no polyline gets its point and its secondary point.
  - Points are re-sent only when the geometry changes.
- **Alerts:** new / updated / cleared, the same way as events but without a history table. An empty alert list is normal
  and clears the active ones.
- **Construction projects:** the same as events (seen / cleared, points every 1 km, the 30% guard), without a history
  table. They overlap with roadwork in the events feed.
- **Lists:** seasonal loads, cameras (with their views), inspection stations, truck rest areas and service centres are
  replaced on each load. An empty response keeps the previous list.
- **Task 28 logging:**
  - **Every run:** TaskHeader status, plus warnings and errors.
  - **First run after midnight:** Start Task, a summary of yesterday, the purge, End Task.
- **Purge:** cleared events, segments, alerts and construction projects, and history, older than 3 years
  (`PURGE_YEARS`).
- **Feed status:** `dbo.vOntario511FeedStatus` shows each feed's last success and IsStale (more than 3 intervals old).

## Not checked here

- The workspace I built this in can't reach 511on.ca, so the loader has **not called the live API**.
  - The parsing follows the 511 help pages and handles both documented shapes: Restrictions as an object or a list,
    and the polyline as a string or a list.
  - It was tested offline with feed-shaped samples: polyline decoding, filling-in, the 30% guard, batch sizes, and the
    alert, construction, camera and service centre samples from the help pages.
  - The first foreground run is the real test. A field that comes back in a shape it doesn't expect is stored blank,
    not failed.
- The SQL has not been run against SQL Server.
- **Licence:** 511on.ca's disclaimer says nothing about storing the data; it only says it's provided "as is". If the key
  request came with terms of use, check them for storage limits. The data is kept for internal use only.

## 2026-11-09: alerts, construction projects, cameras, service centres
- **Deploy:** run `sql/06` then `sql/04`, copy the new `on511_loader.py` to `/opt/on511/`, and add the new settings from
  `env.example` (optional: the defaults are built in).
- **No restart:** the timer picks up the new script on its next run.
- **Not loaded (by request):** Transit Hubs.
- **Login (2026-11-09):** script 04 no longer creates `on511_svc`; it grants the existing `import_svc` login (set
  `SQL_USER=import_svc` and its password in `/etc/on511/env`).
