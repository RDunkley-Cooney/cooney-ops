"""
Pre-warms the shared geocode cache directly from the SQL orders table — no browser needed.

This reads the same file server.py serves, builds the exact same address query strings
the browser would ask for (so the cache keys match), and geocodes anything not already
cached, respecting LocationIQ's rate limit the same way server.py does. It reuses
server.py's cache file, load/save functions, and rate-limited geocoding call directly, so
there's exactly one source of truth for both — this script never invents its own logic
for those parts.

Usage (run manually, from this folder):
    venv/bin/python geocode_warmup.py

It's safe to run any time, including while the web app is being used — entries already
cached are skipped instantly, and this only ever adds to the cache, never removes from it
(that's what the "Refresh Geocode Cache" button in the app is for).

This also gets triggered automatically in the background by server.py itself, every time
data loads (at startup and after "Reload Data"/`/api/reload`) — see
`_start_background_geocode_warmup()` in server.py. Running this script by hand, or via the
optional systemd timer in deploy/geocode-warmup.service + .timer, is only useful as a
belt-and-suspenders option: e.g. to catch anything that failed transiently, or to warm the
cache once right after first deploying, before anyone's opened the app at all.
"""
import os
import re
import sys
import time
import math

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
# This script already does its own explicit warmup pass below, so tell server.py not to
# also start its own automatic background warmup thread or file-watcher thread as a side
# effect of the import — those are meant for the long-running web server process, not a
# short-lived scheduled script that's about to exit right after finishing this one pass.
os.environ["AUTOSTART_BACKGROUND_TASKS"] = "0"
import server  # reuses the SQL loader, the geocode cache, and the rate-limited geocoding call

# --- Mirrors buildGeocodeQuery() / cleanPostal() / fixOLZeroTypo() in index.html exactly,
# so the query strings (cache keys) this script produces match what the browser asks for. ---
CA_POSTAL_RE = re.compile(r'^[A-Za-z]\d[A-Za-z]\s?\d[A-Za-z]\d$')
US_ZIP_RE = re.compile(r'^\d{5}(-\d{4})?$')


def fix_ol_zero_typo(p):
    compact = re.sub(r'\s', '', p)
    if len(compact) == 6:
        chars = list(compact)
        for idx in (1, 4):
            if chars[idx] == 'O':
                chars[idx] = '0'
        return chars[0] + chars[1] + chars[2] + ' ' + chars[3] + chars[4] + chars[5]
    return p


def _clean_str(v):
    """None/NaN-safe string cleanup. Plain `if v:` truthiness isn't enough here — pandas
    represents a missing cell as float NaN, which is truthy in Python (unlike JS's
    undefined/null), so without this guard a blank cell would leak the literal text "nan"
    into the geocode query string instead of being omitted."""
    if v is None:
        return None
    if isinstance(v, float) and math.isnan(v):
        return None
    s = str(v).strip()
    return s if s and s.lower() != 'nan' else None


def clean_postal(raw):
    p = _clean_str(raw) or ''
    if CA_POSTAL_RE.match(p):
        return p.upper(), 'CA'
    fixed = fix_ol_zero_typo(p)
    if CA_POSTAL_RE.match(fixed):
        return fixed.upper(), 'CA'
    if US_ZIP_RE.match(p):
        return p, 'US'
    return None, None


def build_geocode_query(street, city, province, postal):
    postal_clean, country = clean_postal(postal)
    street, city, province = _clean_str(street), _clean_str(city), _clean_str(province)
    parts = []
    if street:
        parts.append(street)
    if city:
        parts.append(city)
    if province:
        parts.append(province)
    if postal_clean:
        parts.append(postal_clean)
        parts.append('USA' if country == 'US' else 'Canada')
    else:
        parts.append('Canada')
    return ', '.join(p for p in parts if p)


def collect_addresses(rows):
    """Every distinct customer and origin address, as {query: (street, city, province, postal)}
    — query is the cache key (must match what the browser builds); the structured fields are
    passed to _geocode_address() so it can use LocationIQ's structured endpoint.

    `rows` is the list of row dicts from server.fetch_rows(); missing keys fall back to blank.
    """
    addresses = {}
    seen = set()
    for row in rows:
        for prefix in ('Consignee', 'Shipper'):
            key = tuple(_clean_str(row.get(f)) for f in (
                f'{prefix} Street Address', f'{prefix} City', f'{prefix} Province', f'{prefix} Postal'))
            if key in seen:
                continue
            seen.add(key)
            street, city, province, postal = key
            q = build_geocode_query(street, city, province, postal)
            if q:
                addresses[q] = (street, city, province, postal)
    return addresses


CANADIAN_PROVINCES = {'on', 'qc', 'bc', 'ab', 'mb', 'sk', 'ns', 'nb', 'pe', 'nl', 'yt', 'nt', 'nu'}


def diagnose_failure_reason(street, city, province, postal):
    """A best-effort, honest explanation for why an address didn't geocode. LocationIQ itself
    doesn't provide a "why" beyond "no match" — this looks at the address data itself for
    the most common, fixable causes (missing fields, a malformed postal code, a postal code
    whose format doesn't match its own province) rather than just saying "not found" with no
    further guidance. If nothing about the data looks wrong, says so plainly rather than
    guessing — that's still useful information: it means the address is either genuinely not
    in the geocoder's database (very new, very rural) or has a subtler problem (like a typo)
    not caught by these checks.
    """
    issues = []
    if not city:
        issues.append("No city provided")
    if not street:
        issues.append("No street address provided")
    if not province:
        issues.append("No province provided")
    if not postal:
        issues.append("No postal code provided")
    else:
        postal_clean, country = clean_postal(postal)
        if not postal_clean:
            issues.append(f'Postal code "{postal}" doesn\'t match a valid Canadian or US format')
        elif province and province.strip().lower() in CANADIAN_PROVINCES and country == 'US':
            issues.append(f'Postal code "{postal}" looks like a US ZIP code, but the province '
                           f'is "{province}" (Canadian) — likely a data entry error')
    if not issues:
        issues.append("All fields present and well-formed, but the geocoder still found no "
                       "match — likely a very rural/new address not in its database, or a "
                       "subtle mismatch (e.g. street name spelled differently) worth "
                       "double-checking against the actual address")
    return "; ".join(issues)


def warm_cache(log=print):
    rows = server._cache["rows"]
    if rows is None:
        try:
            rows = server.fetch_rows()
        except Exception as e:
            log(f"Could not read orders from SQL ({type(e).__name__}: {e}) — nothing to warm.")
            return

    addresses = collect_addresses(rows)
    with server._geo_lock:
        already_cached = sum(1 for q in addresses if q in server._geo_cache)
        to_geocode = [q for q in addresses if q not in server._geo_cache]

    log(f"{len(addresses)} distinct addresses total, {already_cached} already cached, "
        f"{len(to_geocode)} to geocode.")
    if not to_geocode:
        log("Nothing to do.")
        return

    start = time.time()
    for i, query in enumerate(to_geocode, 1):
        street, city, province, postal = addresses[query]
        coords, status = server._geocode_address(query, street=street, city=city, province=province, postal=postal)
        with server._geo_lock:
            if coords:
                server._geo_cache[query] = coords
                server._save_geo_cache()
                if query in server._geo_failures:
                    del server._geo_failures[query]
                    server._save_geo_failures()
            elif status == 'not_found':
                server._geo_failures[query] = {
                    "street": street, "city": city, "province": province, "postal": postal,
                    "reason": diagnose_failure_reason(street, city, province, postal),
                }
                server._save_geo_failures()
            # status == 'error': a technical hiccup, not a confirmed data problem — leave it
            # alone, it'll just be retried on the next warmup pass.
        if i % 25 == 0 or i == len(to_geocode):
            elapsed = time.time() - start
            log(f"  {i}/{len(to_geocode)} processed ({elapsed:.0f}s elapsed)")
    log("Done.")


if __name__ == "__main__":
    warm_cache()
