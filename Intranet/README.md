# Intranet — setup

A single site combining what used to be three separate deployments:

- **Import Reports** and **Gate Reports** — PHP, backed by SQL Server (`dbo.ImportLog`,
  `dbo.GateData`, `dbo.GateCompanyXref`).
- **Telematics Reports** — PHP, backed by SQL Server (`dbo.PNetGPSData`, `dbo.PNetTruckData`).
- **Customer Summary** — the old standalone "hotspot-map" Flask app (origin/destination map,
  lane analysis, daily/weekly/monthly summaries). It used to run as its own site on its own
  port; it's now reverse-proxied into this site at `/customer-summary/`, so it shows up as a
  home page tile exactly like every other section instead of a link to a different port.

Everything lives under one docroot and one Apache vhost. PHP pages are served directly by
Apache; the one non-PHP piece (Customer Summary) runs as its own Gunicorn process that Apache
proxies to internally — nothing about that split is visible to anyone using the site.

```
/var/www/intranet/
├── index.php, includes/, assets/, config/     — home page + shared layout/DB helpers
├── imports/                                   — Import Reports
├── gate/                                      — Gate Reports
├── telematics/                                — Telematics hub, gps/, truck/
├── sql/                                       — one-time SQL Server setup scripts
└── customer-summary/                          — Flask app (server.py, wsgi.py, templates, deploy/)
```

## 1. Create the SQL Server logins

Run these once in SSMS, in order. Edit the database name and set real passwords first.

1. `sql/04_Create-Report-Login.sql` — creates `report_ro`, a read-only login. Grants `SELECT`
   on `ImportLog`, `vw_ImportDailySummary`, `ImportLogDuplicates`. (Needs
   `ImportLogDuplicates` to exist first — run the GPS import's own
   `05_Create-ImportLogDuplicates-Table.sql` before this, if you haven't already.)
2. `sql/05_Create-GateCompanyXref-Table.sql` — creates `dbo.GateCompanyXref`.
3. `sql/06_Grant-GateData-To-ReportRO.sql` — grants `report_ro` `SELECT` on `dbo.GateData` and
   `dbo.GateCompanyXref`.
4. `sql/07_Create-GateEditor-Login.sql` — creates `gate_editor` (open the file and set a real
   password first). This is the only login in the whole site that can write anything —
   `INSERT`/`UPDATE`/`DELETE` on `dbo.GateCompanyXref` only. Nothing else reads or writes with
   elevated privilege.
5. `sql/08_Seed-GateCompanyXref.sql` — seeds it from the distinct `Company` values already in
   `GateData` (safe to re-run).

**Telematics reports need one more grant that isn't scripted here**, since it depends on
whatever access `report_ro` already has: confirm `report_ro` has `SELECT` on
`dbo.PNetGPSData` and `dbo.PNetTruckData`. If it doesn't yet, grant it the same way
`06_Grant-GateData-To-ReportRO.sql` does for `GateData`:
```sql
GRANT SELECT ON dbo.PNetGPSData TO report_ro;
GRANT SELECT ON dbo.PNetTruckData TO report_ro;
```

## 2. PHP → SQL Server 2008 connectivity

Pick **one**:

**Option A — `pdo_dblib` via FreeTDS (try this first):**
```bash
sudo apt-get install freetds-common freetds-bin php-sybase
sudo phpenmod pdo_dblib   # if it doesn't enable automatically
sudo systemctl restart apache2
```
Check it loaded: `php -m | grep dblib`. If `php-sybase` isn't packaged for your PHP version,
use Option B.

**Option B — unixODBC + FreeTDS driver + `pdo_odbc`:**
```bash
sudo apt-get install unixodbc unixodbc-dev tdsodbc php-odbc
```
Register the driver in `/etc/odbcinst.ini`:
```ini
[FreeTDS]
Description = FreeTDS Driver
Driver = /usr/lib/x86_64-linux-gnu/odbc/libtdsodbc.so
```
(Find the real `.so` path with `dpkg -L tdsodbc | grep libtdsodbc` — it varies by
distro/architecture.) Then `sudo systemctl restart apache2`.

Set the matching `DB_DSN` in `config/config.php` either way (the other option is already
commented out for you).

## 3. Set up Customer Summary's Python side

```bash
sudo mkdir -p /var/www/intranet
# copy this whole folder's contents there, e.g.:
sudo cp -r ./* /var/www/intranet/

sudo mkdir -p /var/www/exports
# Orders.xlsx lives in a shared exports directory, separate from the app itself, so
# whatever nightly job produces it can drop it there without touching app internals:
sudo cp Orders.xlsx /var/www/exports/
sudo chown www-data:www-data /var/www/exports/Orders.xlsx

cd /var/www/intranet/customer-summary
python3 -m venv venv
source venv/bin/activate
pip install -r requirements.txt gunicorn
deactivate

sudo chown -R www-data:www-data /var/www/intranet
sudo chown -R www-data:www-data /var/www/exports
```

If a different user/process (e.g. a nightly SQL export job) needs to write
`/var/www/exports/Orders.xlsx` itself, give it write access too rather than running everything
as `www-data`:
```bash
sudo groupadd exports-writers 2>/dev/null
sudo usermod -aG exports-writers www-data
sudo usermod -aG exports-writers <the-user-your-nightly-job-runs-as>
sudo chgrp exports-writers /var/www/exports
sudo chmod 2775 /var/www/exports   # setgid so new files inherit the group
```

Install and start the Gunicorn service:
```bash
sudo cp /var/www/intranet/customer-summary/deploy/customer-summary.service /etc/systemd/system/
sudo nano /etc/systemd/system/customer-summary.service   # confirm paths, User/Group
sudo systemctl daemon-reload
sudo systemctl enable --now customer-summary
sudo systemctl status customer-summary   # should show "active (running)"
```

Sanity-check it's actually serving before wiring up Apache:
```bash
curl -s http://127.0.0.1:8000/api/meta   # should print JSON with a row_count
```

(Optional) nightly geocode cache catch-up pass, on top of the automatic background warmup
that already runs whenever the app loads data:
```bash
sudo cp /var/www/intranet/customer-summary/deploy/geocode-warmup.service \
        /var/www/intranet/customer-summary/deploy/geocode-warmup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now geocode-warmup.timer
```

## 4. Configure the PHP app

Edit `config/config.php`:
- `DB_DSN` — whichever option you chose in step 2, with your real server name/database.
- `DB_USER` / `DB_PASS` — `report_ro` and the password from step 1.
- `GATE_DB_USER` / `GATE_DB_PASS` — `gate_editor` and its password from step 1.

**Move `config.php` out of the web root if you can** — e.g. to `/etc/intranet/config.php` —
and update the `require` path at the top of `includes/functions.php` to point there. The
included `config/.htaccess` blocks direct web requests to the folder either way, as a second
layer of protection, but keeping secrets outside the docroot entirely is the safer default.

## 5. Apache — mount at /intranet on your existing port-80 site

This site is deployed as a **subpath of the site you already have running on port 80**
(`192.168.64.20`), not as its own vhost. That means adding an `Alias` and a `ProxyPass` to
your *existing* port-80 vhost config, rather than creating a new one. `config/config.php`'s
`BASE_URL` is already set to `/intranet` to match — if you ever move this to its own
vhost/port instead, change `BASE_URL` back to `''` and use a plain `DocumentRoot` there
instead of the `Alias` approach below.

```bash
sudo a2enmod proxy proxy_http
```

Find your existing port-80 `<VirtualHost *:80>` block (e.g.
`/etc/apache2/sites-available/000-default.conf`, or wherever hotspot-map's old vhost lives if
that's still what's answering port 80) and add these lines inside it:

```apache
    # --- Intranet (Import/Gate/Telematics/Customer Summary), mounted under /intranet ---
    Alias /intranet /var/www/intranet
    <Directory /var/www/intranet>
        AllowOverride All
        Require all granted
    </Directory>

    # Customer Summary (Flask/Gunicorn) is the one section not served directly by Apache.
    # Everything else under /intranet is plain PHP/static and needs no proxy rule.
    ProxyPreserveHost On
    ProxyPass /intranet/customer-summary/ http://127.0.0.1:8000/
    ProxyPassReverse /intranet/customer-summary/ http://127.0.0.1:8000/
    # Send people who forget the trailing slash to the right place:
    Redirect /intranet/customer-summary /intranet/customer-summary/
```

Then reload:
```bash
sudo apachectl configtest   # catch typos before they take the whole vhost down
sudo systemctl reload apache2
```

**Order matters if that vhost already has a catch-all `ProxyPass / ...`** (e.g. the original
hotspot-map reverse-proxy setup, which proxied `/` to Gunicorn). Apache's `mod_proxy` and
`mod_alias` both match the *most specific* path first regardless of file order, so
`/intranet` and `/intranet/customer-summary/` will correctly take precedence over a broader
`/` rule — but if hotspot-map's old `ProxyPass / http://127.0.0.1:8000/` is still present
and still pointed at Customer Summary's own Gunicorn process, remove it (or point it
elsewhere) so `/` doesn't keep serving the old standalone app instead of whatever else
you want at the site root now.

Why Customer Summary needs no code change for this: every link and `fetch()` call in its
pages was rewritten from a root-absolute path (e.g. `fetch('/api/rows')`, `href="/map"`) to a
page-relative one (`fetch('api/rows')`, `href="map"`). A page-relative URL resolves against
wherever the browser actually loaded the page from, so the exact same HTML works whether it's
served at `/`, `/customer-summary/`, or `/intranet/customer-summary/` — no server-side prefix
configuration needed.

## 6. Test it

Visit `http://192.168.64.20/intranet` — you should see the home page with four tiles: **Import
Reports**, **Gate Reports**, **Telematics Reports**, **Customer Summary**. Click each one:

- **Import Reports** → Daily Summary and Recent Runs, showing data once your import scripts
  have logged at least one run.
- **Gate Reports** → Company Cross-Reference, listing every distinct `Company` value from
  `GateData`, editable inline.
- **Telematics Reports** → a hub with GPS Reports and Truck Reports cards.
- **Customer Summary** → the same origin/destination map, lane analysis, and summary pages as
  before, now living at `/intranet/customer-summary/` instead of its own port/domain.

If the home page loads but shows "Import status is unavailable," the DB connection is the
problem — check `DB_DSN`/credentials and revisit step 2. If `/intranet` 404s entirely, double
check the `Alias` line is inside the right `<VirtualHost>` block (the one actually answering
port 80) and that `/var/www/intranet` is readable by `www-data`.

If Customer Summary doesn't load: check `sudo journalctl -u customer-summary -e` for Gunicorn
errors, and the Apache error log for proxy errors. Confirm Gunicorn is listening at all:
`curl http://127.0.0.1:8000/api/meta`.

## HTTPS

Since `/intranet` is a subpath of your existing port-80 site rather than its own vhost, HTTPS
is whatever that site already uses (or sets up via certbot against its own hostname). Nothing
`/intranet`-specific is needed — the `Alias` and `ProxyPass` rules apply the same way inside
an HTTPS vhost as they do on port 80.

## Updating Orders.xlsx in production

Same as before: have your nightly job write to `/var/www/exports/Orders.xlsx` (atomically —
write to a temp file, then rename into place). The Gunicorn-hosted app watches that path and
reloads within a couple of minutes on its own; no restart or coordination needed. See
`customer-summary/README.md` for details, and `customer-summary/DEPLOY.md` for the original
(now superseded, kept for reference) standalone-deployment notes.

## Adding more reports later

- **Import Reports**: copy `imports/recent-runs.php` or `daily-summary.php` as a starting
  point, add a `report-link` entry in `imports/index.php`.
- **Gate Reports**: same pattern — add a `gate/<report>.php` file and a link in
  `gate/index.php`. Use `get_pdo()`/`report_ro` unless the new report needs to write, in which
  case give it its own narrowly-scoped login (follow the `gate_editor` pattern — don't widen
  `report_ro`).
- **Telematics Reports**: add a new subfolder under `telematics/` (following the `gps/`/`truck/`
  pattern) and a card in `telematics/index.php`.
- Any new `$ImportName` value in `ImportLog` shows up automatically in the Import Reports
  dropdowns and Daily Summary rollup — nothing to change for that.
