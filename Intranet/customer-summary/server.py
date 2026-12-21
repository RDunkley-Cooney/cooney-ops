"""
Local web app server for the Origin - Destination Summary map.

This server does the minimum possible: it reads [DBA].[dbo].[OrdersReporting] directly
from SQL Server and hands back raw row-level JSON. All aggregation, clustering-lookup,
filtering, and breakdown logic runs client-side in the HTML pages - the server just feeds
them rows (same JSON shape the old Orders.xlsx loader produced), so no client changes were
needed for the move from Excel to SQL.

Usage:
    pip install -r requirements.txt      (also needs the Microsoft ODBC driver, see DEPLOY.md)
    export ORDERS_DB_SERVER=YourSqlServer ORDERS_DB_USER=report_ro ORDERS_DB_PASS=...
    python server.py
    (then open http://localhost:5000 in your browser)

SQL connection settings (environment variables):
    ORDERS_DB_CONN      full ODBC connection string (overrides everything below), or
    ORDERS_DB_SERVER    host or host,port            (required unless ORDERS_DB_CONN is set)
    ORDERS_DB_NAME      database          (default DBA)
    ORDERS_DB_USER / ORDERS_DB_PASS      SQL login (read-only is enough)
    ORDERS_DB_DRIVER    ODBC driver name  (default "ODBC Driver 17 for SQL Server")
    ORDERS_DB_TABLE     table/view        (default [DBA].[dbo].[OrdersReporting])

Data is reloaded automatically every REFRESH_INTERVAL_SECONDS (default 900; 0 disables),
and on demand via "Reload Data" in the app (POST /api/reload).

By default this only listens on 127.0.0.1 (localhost). For a quick check from another
machine run:  HOST=0.0.0.0 python server.py   ...and stop it afterwards - this dev server
has no authentication.
"""
import os
import sys
import math
import json
import time
import threading
import traceback
import urllib.request
import urllib.parse
import urllib.error
from datetime import datetime

import decimal
import datetime as _dt
from flask import Flask, jsonify, send_from_directory, request

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
ORDERS_TABLE = os.environ.get("ORDERS_DB_TABLE", "[DBA].[dbo].[OrdersReporting]")
# Columns pulled from the table, in the order the client expects (names are the exact keys
# the HTML pages read from each row).
ORDERS_COLUMNS = [
    "Bill To ID", "Bill To", "Order Number", "Delivery Date Only", "Delivery Month Only", "Year",
    "Shipper ID", "Shipper", "Shipper City", "Shipper Street Address", "Shipper Postal", "Shipper Province",
    "Consignee ID", "Consignee", "Consignee City", "Consignee Street Address", "Consignee Postal",
    "Consignee Province", "Billed Miles", "Currency", "Line Haul Revenue", "Total Weight",
    "Fuel Surcharge", "CommodityCode", "CommodityDescription",
    "Pickup Tractor", "Pickup DriverID", "Pickup DriverName", "Pickup Drv_Type",
    "Delivery Tractor", "Delivery DriverID", "Delivery DriverName", "Delivery Drv_Type",
    "Trailer",
]


def _connection_string():
    conn = os.environ.get("ORDERS_DB_CONN")
    if conn:
        return conn
    server = os.environ.get("ORDERS_DB_SERVER")
    if not server:
        raise RuntimeError("SQL connection not configured: set ORDERS_DB_SERVER (and ORDERS_DB_USER / "
                           "ORDERS_DB_PASS), or ORDERS_DB_CONN with a full ODBC connection string.")
    parts = [
        "DRIVER={%s}" % os.environ.get("ORDERS_DB_DRIVER", "ODBC Driver 17 for SQL Server"),
        "SERVER=%s" % server,
        "DATABASE=%s" % os.environ.get("ORDERS_DB_NAME", "DBA"),
        "UID=%s" % os.environ.get("ORDERS_DB_USER", ""),
        "PWD=%s" % os.environ.get("ORDERS_DB_PASS", ""),
        "TrustServerCertificate=yes",
    ]
    return ";".join(parts) + ";"


def _db_target():
    """Safe-to-display description of where data comes from (no credentials)."""
    return f"{os.environ.get('ORDERS_DB_SERVER') or 'ORDERS_DB_CONN'} / {ORDERS_TABLE}"


def _json_value(v):
    """DB value -> JSON-safe value; dates become the same ISO strings the Excel loader made."""
    if v is None:
        return None
    if isinstance(v, _dt.datetime):
        return v.strftime('%Y-%m-%dT00:00:00.000Z')
    if isinstance(v, _dt.date):
        return v.strftime('%Y-%m-%dT00:00:00.000Z')
    if isinstance(v, decimal.Decimal):
        return float(v)
    if isinstance(v, float) and (math.isnan(v) or math.isinf(v)):
        return None
    if isinstance(v, (bytes, bytearray)):
        return v.decode("utf-8", "replace")
    if isinstance(v, str):
        return v.rstrip()  # CHAR columns come back space-padded (e.g. Order Number)
    return v


def fetch_rows():
    """Query the orders table; returns a list of JSON-safe row dicts keyed by column name."""
    import pyodbc  # imported lazily so a missing driver is reported as a load error, not a crash
    cols = ", ".join("[%s]" % c for c in ORDERS_COLUMNS)
    conn = pyodbc.connect(_connection_string(), timeout=30)
    try:
        cur = conn.cursor()
        cur.execute("SELECT %s FROM %s" % (cols, ORDERS_TABLE))
        names = [d[0] for d in cur.description]
        rows = [{n: _json_value(v) for n, v in zip(names, r)} for r in cur.fetchall()]
        for row in rows:  # month arrives as text ("7"); the pages compare it to numbers
            m = row.get("Delivery Month Only")
            if isinstance(m, str) and m.strip().isdigit():
                row["Delivery Month Only"] = int(m)
        return rows
    finally:
        conn.close()
HOST = os.environ.get("HOST", "127.0.0.1")
PORT = int(os.environ.get("PORT", "5000"))
REFRESH_INTERVAL_SECONDS = int(os.environ.get("REFRESH_INTERVAL_SECONDS", "900"))
# Set by geocode_warmup.py before importing this module, when run standalone (e.g. from the
# scheduled geocode-warmup.timer) — that script already does its own explicit warmup pass,
# so it doesn't need this module's normal side effects (its own automatic background warmup
# thread, and the file-watcher thread, which would otherwise run pointlessly in a script
# that's about to exit right after finishing its one job).
AUTOSTART_BACKGROUND_TASKS = os.environ.get("AUTOSTART_BACKGROUND_TASKS", "1") != "0"
# LocationIQ (locationiq.com) rather than the public Nominatim instance: it's built on the
# same engine (near-identical response format) but authenticates by API key instead of IP,
# so it isn't subject to the shared-IP throttling/blocking that free public Nominatim uses —
# which is what caused persistent 429s and an IP-level block earlier. Free tier: 5,000
# requests/day, 2/second — comfortably enough for this app, since every address only ever
# needs to be geocoded once, then stays cached forever.
# The key comes only from the environment (/etc/customer-summary.env); no key is kept in the code.
LOCATIONIQ_API_KEY = os.environ.get("LOCATIONIQ_API_KEY", "").strip()
if not LOCATIONIQ_API_KEY or LOCATIONIQ_API_KEY == "REPLACE_ME":
    LOCATIONIQ_API_KEY = ""
    print("LOCATIONIQ_API_KEY is not set: geocoding is skipped until it is added to /etc/customer-summary.env", flush=True)
GEOCODE_CACHE_FILE = os.environ.get("GEOCODE_CACHE_FILE") or os.path.join(BASE_DIR, "geocode_cache.json")
GEOCODE_FAILURES_FILE = os.environ.get("GEOCODE_FAILURES_FILE") or os.path.join(BASE_DIR, "geocode_failures.json")
REGION_OVERRIDES_FILE = os.environ.get("REGION_OVERRIDES_FILE") or os.path.join(BASE_DIR, "region_overrides.json")
GEO_OVERRIDES_FILE = os.environ.get("GEO_OVERRIDES_FILE") or os.path.join(BASE_DIR, "geo_overrides.json")

app = Flask(__name__)

_lock = threading.Lock()
_cache = {"rows": None, "meta": None, "error": None}


def load_data():
    """(Re)query the SQL table and cache it as a list of plain JSON-safe row dicts. On
    failure the previously loaded data (if any) is kept so a transient DB outage doesn't
    blank the app; the error is still recorded."""
    with _lock:
        try:
            rows = fetch_rows()
            _cache["rows"] = rows
            dates = [r.get("Delivery Date Only") for r in rows if r.get("Delivery Date Only")]
            _cache["meta"] = {
                "row_count": len(rows),
                "columns": list(ORDERS_COLUMNS),
                # Kept for client compatibility: with no file, "data as of" = latest delivery date.
                "file_modified": max(dates) if dates else datetime.now().isoformat(),
                "loaded_at": datetime.now().astimezone().isoformat(),  # tz-aware so browsers show local time
            }
            _cache["error"] = None
        except Exception as e:
            _cache["error"] = f"{type(e).__name__}: {e}"
            _cache["last_failed_at"] = datetime.now().astimezone().isoformat()
            if _cache["rows"] is None:
                _cache["meta"] = None
            traceback.print_exc()

    if _cache["rows"] is not None and _cache["error"] is None and AUTOSTART_BACKGROUND_TASKS:
        _start_background_geocode_warmup()


@app.route("/")
def landing():
    return send_from_directory(BASE_DIR, "landing.html")


@app.route("/map")
def index():
    return send_from_directory(BASE_DIR, "index.html")


@app.route("/failures")
def failures_page():
    return send_from_directory(BASE_DIR, "failures.html")


@app.route("/lanes")
def lanes_page():
    return send_from_directory(BASE_DIR, "lanes.html")


@app.route("/daily")
def daily_page():
    return send_from_directory(BASE_DIR, "daily.html")


@app.route("/errors")
def errors_page():
    return send_from_directory(BASE_DIR, "errors.html")


@app.route("/regions")
def regions_page():
    return send_from_directory(BASE_DIR, "regions.html")


# ---------------------------------------------------------------------------
# Shared, persistent geocode cache. This is the whole point of doing this
# server-side: every customer/origin address is geocoded via LocationIQ at
# most once, ever, for the entire team, instead of once per browser. Entries
# never expire on their own — an entry only goes away if someone explicitly
# clicks "Refresh Geocode Cache" in the app, which clears everything and lets
# it rebuild from scratch. On a normal data reload, anything already cached
# is reused instantly; only genuinely new customers/origins get geocoded.
# ---------------------------------------------------------------------------
_geo_lock = threading.Lock()          # guards read/modify/write of the cache dict + file
_geo_rate_lock = threading.Lock()     # serializes actual outbound LocationIQ calls
_geo_last_call_time = [0.0]           # mutable single-element list so the closure can update it
_geo_cache = {}                       # query string -> {"lat":..., "lon":...}
_geo_failures = {}                    # query string -> {"street":..., "city":..., "province":..., "postal":...}
# Addresses that were genuinely confirmed unfindable (both structured and free-form queries
# specifically reported "no match", not a technical error) — surfaced at /geocode-failures so
# these can be fixed at the source (bad street, wrong postal code, etc.) rather than staying
# stuck at an approximate city-level position forever. Self-cleans: if a later attempt for the
# same query succeeds (e.g. after the source data's been fixed), it's removed from this list.


def _load_geo_cache():
    global _geo_cache
    try:
        with open(GEOCODE_CACHE_FILE, "r", encoding="utf-8") as f:
            _geo_cache = json.load(f)
    except (FileNotFoundError, json.JSONDecodeError):
        _geo_cache = {}


def _save_geo_cache():
    # Write to a temp file then rename, so a crash mid-write can't corrupt the cache file.
    tmp_path = GEOCODE_CACHE_FILE + ".tmp"
    with open(tmp_path, "w", encoding="utf-8") as f:
        json.dump(_geo_cache, f)
    os.replace(tmp_path, GEOCODE_CACHE_FILE)


def _load_geo_failures():
    global _geo_failures
    try:
        with open(GEOCODE_FAILURES_FILE, "r", encoding="utf-8") as f:
            _geo_failures = json.load(f)
    except (FileNotFoundError, json.JSONDecodeError):
        _geo_failures = {}


def _save_geo_failures():
    tmp_path = GEOCODE_FAILURES_FILE + ".tmp"
    with open(tmp_path, "w", encoding="utf-8") as f:
        json.dump(_geo_failures, f)
    os.replace(tmp_path, GEOCODE_FAILURES_FILE)


_load_geo_cache()
_load_geo_failures()


def _do_geocode_request(url):
    """Makes one rate-limited request and parses the result. Returns (coords, not_found):
    not_found=True specifically means the API responded 404 "no location found for this
    input" — a normal, expected outcome for some addresses, not a real error — so callers
    can distinguish "try a fallback" from "something is actually broken"."""
    with _geo_rate_lock:
        elapsed = time.time() - _geo_last_call_time[0]
        min_interval = 0.6  # ~1.67 req/sec, comfortably under LocationIQ's 2/sec free-tier cap
        if elapsed < min_interval:
            time.sleep(min_interval - elapsed)
        req = urllib.request.Request(url, headers={"Accept": "application/json"})
        _geo_last_call_time[0] = time.time()
        try:
            with urllib.request.urlopen(req, timeout=10) as resp:
                data = json.loads(resp.read().decode("utf-8"))
            if data:
                return {"lat": float(data[0]["lat"]), "lon": float(data[0]["lon"])}, False
            return None, False
        except urllib.error.HTTPError as e:
            if e.code == 404:
                return None, True  # genuinely no match — not an error worth a traceback
            traceback.print_exc()
            return None, False
        except Exception:
            traceback.print_exc()
            return None, False



# Some Ontario communities were amalgamated into a larger city (Hamilton in 2001, Toronto in
# 1998, Ottawa in 2001, etc.) and many geocoders - including LocationIQ - don't reliably
# recognize them as standalone places, especially in a structured query where "city" has to
# match a known municipality boundary. The source data is correct; this is a geocoder
# limitation, not a data-quality problem. When the city name alone fails to geocode, retry
# once using the known parent city instead. Extend this list as similar cases turn up.
CITY_ALIASES = {
    "stoney creek": "Hamilton",
    "ancaster": "Hamilton",
    "dundas": "Hamilton",
    "glanbrook": "Hamilton",
    "flamborough": "Hamilton",
    "scarborough": "Toronto",
    "etobicoke": "Toronto",
    "north york": "Toronto",
    "east york": "Toronto",
    "nepean": "Ottawa",
    "gloucester": "Ottawa",
    "cumberland": "Ottawa",
    "woodbridge": "Vaughan",
    "bramalea": "Brampton",
    "malton": "Mississauga",
    "streetsville": "Mississauga",
}


def _geocode_address(query, street=None, city=None, province=None, postal=None):
    """Geocode one address via LocationIQ, enforcing a global (cross-request) rate limit
    safely under their free-tier cap of 2 requests/second.

    Uses the STRUCTURED endpoint (separate street/city/state/postalcode parameters) when
    those components are available, rather than LocationIQ's free-form single-string query.
    This matters for disambiguating places that share a name across regions — e.g. "Bath"
    exists in both Ontario and New Brunswick. A free-form query like "6501 Highway 33, Bath,
    ON, K0H 2S0, Canada" leaves it up to LocationIQ's own text parser to correctly weigh the
    postal code and province against the city-name match, and that parsing can get it wrong
    even though every individual field is unambiguous on its own. Sending state=ON and
    postalcode=K0H 2S0 as their own explicit parameters removes that ambiguity entirely,
    since the geocoder doesn't have to infer which token is which.

    Always tries the free-form query as a fallback if structured doesn't find coordinates,
    regardless of whether structured failed with "no match" or a technical error — the two
    parsers sometimes succeed on different inputs.

    `query` remains the cache key regardless of which endpoint/attempt succeeds, so the cache
    format and everything that reads it (the browser, geocode_warmup.py) is unaffected.

    Returns (coords, status):
      status='ok'        — coords found.
      status='not_found' — every attempt made specifically reported "no match" (LocationIQ's
                            404), never a technical error. Safe to treat as a genuine source-
                            data problem (bad/incomplete address) worth surfacing for repair.
      status='error'     — at least one attempt hit a technical error (timeout, rate limit,
                            etc.) rather than a clean "no match". This means we don't actually
                            know yet whether the address is bad — don't flag it, just retry
                            later.
    """
    if not LOCATIONIQ_API_KEY:
        return None, 'error'  # no key: retry later, never flag the address as bad
    structured_not_found = None  # None = wasn't attempted; True/False = attempted, found or not
    if city:
        params = {"key": LOCATIONIQ_API_KEY, "format": "json", "limit": 1, "city": city, "country": "Canada"}
        if street: params["street"] = street
        if province: params["state"] = province
        if postal: params["postalcode"] = postal
        url = "https://us1.locationiq.com/v1/search/structured?" + urllib.parse.urlencode(params)
        coords, not_found = _do_geocode_request(url)
        if coords:
            return coords, 'ok'
        structured_not_found = not_found
        # Falls through to try free-form regardless of why structured failed.

    free_form_url = "https://us1.locationiq.com/v1/search?" + urllib.parse.urlencode({
        "key": LOCATIONIQ_API_KEY, "format": "json", "limit": 1, "countrycodes": "ca,us", "q": query,
    })
    coords, ff_not_found = _do_geocode_request(free_form_url)
    if coords:
        return coords, 'ok'

    # Both attempts failed on the city name as given - if it's a known amalgamated suburb,
    # retry once with the parent city before giving up. See CITY_ALIASES above.
    alias_not_found = None
    if city and city.strip().lower() in CITY_ALIASES:
        parent_city = CITY_ALIASES[city.strip().lower()]
        params = {"key": LOCATIONIQ_API_KEY, "format": "json", "limit": 1, "city": parent_city, "country": "Canada"}
        if street: params["street"] = street
        if province: params["state"] = province
        if postal: params["postalcode"] = postal
        alias_url = "https://us1.locationiq.com/v1/search/structured?" + urllib.parse.urlencode(params)
        coords, alias_not_found = _do_geocode_request(alias_url)
        if coords:
            return coords, 'ok'

    confirmed_not_found = ff_not_found and (structured_not_found is None or structured_not_found) and (alias_not_found is None or alias_not_found)
    return None, ('not_found' if confirmed_not_found else 'error')


def _refresh_periodically():
    """Background thread: re-query SQL every REFRESH_INTERVAL_SECONDS so the app tracks the
    database without anyone clicking Reload. load_data() also kicks off the geocode warmup."""
    while True:
        time.sleep(REFRESH_INTERVAL_SECONDS)
        try:
            load_data()
            if _cache["error"] is None:
                print(f"[refresh] Reloaded {_cache['meta']['row_count']} rows.")
            else:
                print(f"[refresh] Reload failed (keeping previous data): {_cache['error']}")
        except Exception:
            traceback.print_exc()


_refresh_thread = None


def _start_refresh_thread():
    global _refresh_thread
    if REFRESH_INTERVAL_SECONDS <= 0:
        return
    if _refresh_thread is not None and _refresh_thread.is_alive():
        return
    _refresh_thread = threading.Thread(target=_refresh_periodically, daemon=True)
    _refresh_thread.start()


_warmup_thread = None  # tracks the currently-running background warmup, if any


def _start_background_geocode_warmup():
    """Kick off geocode cache warming in a background thread — this is what makes geocoding
    happen even with no browser tab open at all. Runs automatically after every successful
    data load (both at server startup and after '/api/reload'). If a previous warmup run is
    still going (e.g. reload triggered again while one's in progress), this leaves it alone
    rather than starting a redundant second pass."""
    global _warmup_thread
    if _warmup_thread is not None and _warmup_thread.is_alive():
        return

    def _run():
        try:
            import geocode_warmup  # imported lazily here to avoid a circular import at module load
            geocode_warmup.warm_cache(log=lambda msg: print(f"[geocode warmup] {msg}"))
        except Exception:
            traceback.print_exc()

    _warmup_thread = threading.Thread(target=_run, daemon=True)
    _warmup_thread.start()


@app.route("/api/geocode-cache")
def api_geocode_cache():
    """Return the full cache so the browser can place every already-known location instantly.
    This is the ONLY geocode-related endpoint the browser calls — deliberately read-only and
    fast (no blocking geocoding calls happen on this request path). All actual geocoding
    happens in the background warmup thread (_start_background_geocode_warmup), which calls
    _geocode_address() directly as a Python function rather than over HTTP. Earlier this
    also had a POST /api/geocode endpoint the browser called directly to trigger live
    lookups — that put a blocking, rate-limited (up to ~1s sleep) call inside a synchronous
    Flask request handler. With a single Gunicorn worker, that blocked the entire app for the
    duration, and under load from both the browser's own attempts and the background thread
    competing for the same rate limit, requests could queue long enough to exceed Gunicorn's
    worker timeout — which kills and restarts the worker mid-request, resetting the in-memory
    rate-limit clock and causing bursts of requests that got rate-limited (429) in response.
    Removing that endpoint entirely (rather than just fixing the timeout) removes the
    contention at its source.
    """
    with _geo_lock:
        return jsonify(_geo_cache)


@app.route("/api/geocode-failures")
def api_geocode_failures():
    """Addresses that have been confirmed unfindable (both structured and free-form queries
    specifically reported "no match", not a technical error) — read-only, same reasoning as
    /api/geocode-cache above: no blocking calls happen on this request path."""
    with _geo_lock:
        return jsonify(_geo_failures)


@app.route("/api/geocode-refresh", methods=["POST"])
def api_geocode_refresh():
    """Wipe the entire cache and failures list, then immediately kick off a fresh background
    warmup pass so re-geocoding starts right away rather than waiting for the next data reload."""
    with _geo_lock:
        _geo_cache.clear()
        _save_geo_cache()
        _geo_failures.clear()
        _save_geo_failures()
    _start_background_geocode_warmup()
    return jsonify({"status": "ok"})


@app.route("/api/rows")
def api_rows():
    if _cache["rows"] is None:
        return jsonify({"error": _cache["error"] or "No data loaded"}), 500
    return jsonify(_cache["rows"])


@app.route("/api/meta")
def api_meta():
    if _cache["rows"] is None:
        return jsonify({"error": _cache["error"] or "No data loaded", "source": _db_target()}), 500
    meta = dict(_cache["meta"])
    meta["source"] = _db_target()
    meta["file_path"] = _db_target()  # legacy key
    if _cache["error"]:  # the most recent refresh failed; the data shown is from loaded_at
        meta["refresh_error"] = True
        meta["last_failed_at"] = _cache.get("last_failed_at")
    return jsonify(meta)


@app.route("/api/reload", methods=["POST"])
def api_reload():
    load_data()
    if _cache["rows"] is None:
        return jsonify({"status": "error", "error": _cache["error"]}), 500
    return jsonify({"status": "ok", "meta": {**_cache["meta"], "source": _db_target(), "file_path": _db_target()}})


# ---------------------------------------------------------------------------
# Manual region overrides. classifyDestRegion() (duplicated in regions.html/lanes.html/
# failures.html) buckets a destination into an Ontario quadrant (plus GTA/United States/Other)
# purely from lat/lon - which is necessarily approximate near a boundary. This lets someone
# manually pin a specific customer to the region they actually belong in from the Geocode
# Status page, persisted here (keyed by Consignee ID) so every report picks up the same
# correction instead of each page guessing independently. Same read/write pattern as the
# geocode cache above: an in-memory dict, backed by a JSON file written via write-to-temp +
# atomic rename.
# ---------------------------------------------------------------------------
_region_lock = threading.Lock()
_region_overrides = {}  # Consignee ID (string) -> region name


def _load_region_overrides():
    global _region_overrides
    try:
        with open(REGION_OVERRIDES_FILE, "r", encoding="utf-8") as f:
            _region_overrides = json.load(f)
    except (FileNotFoundError, json.JSONDecodeError):
        _region_overrides = {}


def _save_region_overrides():
    tmp_path = REGION_OVERRIDES_FILE + ".tmp"
    with open(tmp_path, "w", encoding="utf-8") as f:
        json.dump(_region_overrides, f)
    os.replace(tmp_path, REGION_OVERRIDES_FILE)


_load_region_overrides()


@app.route("/api/region-overrides", methods=["GET"])
def api_region_overrides_get():
    with _region_lock:
        return jsonify(_region_overrides)


@app.route("/api/region-overrides", methods=["POST"])
def api_region_overrides_set():
    """Body: {"id": "<Consignee ID>", "region": "<region name>"}. Pass region=null (or omit
    it / send an empty string) to clear an override and let that customer go back to the
    automatic lat/lon classification."""
    data = request.get_json(silent=True) or {}
    cust_id = str(data.get("id", "")).strip()
    region = (data.get("region") or "").strip()
    if not cust_id:
        return jsonify({"status": "error", "error": "Missing id"}), 400
    with _region_lock:
        if region:
            _region_overrides[cust_id] = region
        else:
            _region_overrides.pop(cust_id, None)
        _save_region_overrides()
    return jsonify({"status": "ok", "overrides": _region_overrides})


# ---------------------------------------------------------------------------
# Manual geocode corrections. LocationIQ occasionally returns a wrong (but technically
# "found") result for an address - e.g. plotting a Canadian border town on the US side of a
# river - and there's no automatic way to detect that. This lets a bad geocode be corrected
# by hand from the map (the "Fix location" control on a dot's popup) without waiting on the
# geocoder or re-running the warmup. Keyed by the same query string used as the geocode
# cache key, so a correction here takes priority over whatever's in the geocode cache for
# that exact address. Same read/write pattern as the other override files above.
# ---------------------------------------------------------------------------
_geo_overrides_lock = threading.Lock()
_geo_overrides = {}  # geocode query string -> {"lat":..., "lon":...}


def _load_geo_overrides():
    global _geo_overrides
    try:
        with open(GEO_OVERRIDES_FILE, "r", encoding="utf-8") as f:
            _geo_overrides = json.load(f)
    except (FileNotFoundError, json.JSONDecodeError):
        _geo_overrides = {}


def _save_geo_overrides():
    tmp_path = GEO_OVERRIDES_FILE + ".tmp"
    with open(tmp_path, "w", encoding="utf-8") as f:
        json.dump(_geo_overrides, f)
    os.replace(tmp_path, GEO_OVERRIDES_FILE)


_load_geo_overrides()


@app.route("/api/geo-overrides", methods=["GET"])
def api_geo_overrides_get():
    with _geo_overrides_lock:
        return jsonify(_geo_overrides)


@app.route("/api/geo-overrides", methods=["POST"])
def api_geo_overrides_set():
    """Body: {"query": "<geocode cache key>", "lat": <number>, "lon": <number>}. Pass
    lat/lon as null (or omit both) to clear a correction and fall back to the geocoder's
    own result for that address."""
    data = request.get_json(silent=True) or {}
    query = str(data.get("query", "")).strip()
    lat = data.get("lat")
    lon = data.get("lon")
    if not query:
        return jsonify({"status": "error", "error": "Missing query"}), 400
    with _geo_overrides_lock:
        if lat is not None and lon is not None:
            try:
                _geo_overrides[query] = {"lat": float(lat), "lon": float(lon)}
            except (TypeError, ValueError):
                return jsonify({"status": "error", "error": "lat/lon must be numbers"}), 400
        else:
            _geo_overrides.pop(query, None)
        _save_geo_overrides()
    return jsonify({"status": "ok", "overrides": _geo_overrides})


# Load data at import time (not just under __main__) so this also works correctly
# when run under a production WSGI server (mod_wsgi, gunicorn, etc.), which imports
# this module rather than executing it as a script.
print(f"Loading data from: {_db_target()}")
load_data()
if _cache["rows"] is None:
    print(f"WARNING: {_cache['error']}")
    print("The app will still start - fix the SQL settings and click 'Reload Data' in the browser.")
else:
    print(f"Loaded {_cache['meta']['row_count']} rows.")

if REFRESH_INTERVAL_SECONDS > 0 and AUTOSTART_BACKGROUND_TASKS:
    print(f"Refreshing from SQL every {REFRESH_INTERVAL_SECONDS}s (set REFRESH_INTERVAL_SECONDS=0 to disable).")
    _start_refresh_thread()


if __name__ == "__main__":
    print(f"\nOpen http://{HOST if HOST != '0.0.0.0' else 'localhost'}:{PORT} in your browser.\n")
    if HOST == "0.0.0.0":
        print("WARNING: listening on all network interfaces (HOST=0.0.0.0) with no authentication.")
        print("Only do this temporarily for testing — stop the server (Ctrl+C) when done.\n")
    app.run(host=HOST, port=PORT, debug=False)
