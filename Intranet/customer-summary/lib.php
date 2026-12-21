<?php
/**
 * Customer Summary -- shared server-side code (PHP replacement for the old Flask server.py).
 *
 * What lives here:
 *   - the orders cache: [DBA].[dbo].[OrdersReporting] is streamed into a JSON file and every
 *     page/API reads that file. Every request (at most once per CS_CHECK_INTERVAL seconds) runs a
 *     quick fingerprint query against the table; the file is rebuilt as soon as the table differs
 *     from it, or on demand with "Reload Data" / refresh.php. CS_CACHE_MAX_AGE only applies when the
 *     fingerprint cannot be computed.
 *   - small JSON "stores" (geocode cache, geocode failures, region overrides, geo overrides)
 *   - the LocationIQ geocoder + address helpers used by geocode-warmup.php
 *
 * Settings (all optional, define them in config/config.php, or use environment variables):
 *   CS_DATA_DIR            where cache/override files live (default: this folder). The web
 *                          server user (www-data) must be able to write there.
 *   CS_CHECK_INTERVAL      seconds between checks of the table against the cache (default 60)
 *   CS_CACHE_MAX_AGE       fallback age limit when the table cannot be checked (default 21600 = 6h)
 *   CS_ORDERS_TABLE        default [DBA].[dbo].[OrdersReporting]
 *   LOCATIONIQ_API_KEY     geocoding key (geocoding is skipped, with a clear message, without it)
 *   CS_PHP_BIN             php CLI used to launch the background geocode run (default "php")
 */

if (!function_exists('cs_setting')) {
    function cs_setting(string $name, $default = null) {
        if (defined($name)) return constant($name);
        $env = getenv($name);
        return ($env !== false && $env !== '') ? $env : $default;
    }
}

function cs_data_dir(): string {
    $d = rtrim((string)cs_setting('CS_DATA_DIR', __DIR__), '/\\');
    return $d;
}
function cs_path(string $file): string { return cs_data_dir() . '/' . $file; }
function cs_orders_table(): string { return (string)cs_setting('CS_ORDERS_TABLE', '[DBA].[dbo].[OrdersReporting]'); }
/** Seconds between checks of the SQL table against the cache (a quick aggregate query); 0 = check on every request. */
function cs_check_interval(): int { return (int)cs_setting('CS_CHECK_INTERVAL', 60); }
function cs_cache_max_age(): int { return (int)cs_setting('CS_CACHE_MAX_AGE', 21600); }

// Columns the pages read from each row (exact keys).
const CS_ORDERS_COLUMNS = [
    'Bill To ID', 'Bill To', 'Order Number', 'Delivery Date Only', 'Delivery Month Only', 'Year',
    'Shipper ID', 'Shipper', 'Shipper City', 'Shipper Street Address', 'Shipper Postal', 'Shipper Province',
    'Consignee ID', 'Consignee', 'Consignee City', 'Consignee Street Address', 'Consignee Postal',
    'Consignee Province', 'Billed Miles', 'Currency', 'Line Haul Revenue', 'Total Weight',
    'Fuel Surcharge', 'CommodityCode', 'CommodityDescription',
    'Pickup Tractor', 'Pickup DriverID', 'Pickup DriverName', 'Pickup Drv_Type',
    'Delivery Tractor', 'Delivery DriverID', 'Delivery DriverName', 'Delivery Drv_Type',
    'Trailer',
];

// Added 2026-10-10 (Orders refresh): present on newer copies of the table only. A missing one is
// skipped (the pages read it as 0) instead of failing the whole cache build.
const CS_ORDERS_OPTIONAL_COLUMNS = ['Total Revenue Tax Out', 'Sales Tax',
    // Added 2026-10-15 (TMW company position, imported per order): used ahead of the address geocode.
    'Shipper Lat', 'Shipper Long', 'Consignee Lat', 'Consignee Long'];
// Per-order true accessorials = SUM([Amount]) of dbo.OrderAccessorials lines with [Category] = 'Accessorial'
// (excludes fuel, tax, minimum and line haul). Cached as 'Accessorials'; 0 when the table isn't there.
const CS_ACCESSORIALS_TABLE = 'OrderAccessorials';

// ---------------------------------------------------------------------------
// JSON helpers
// ---------------------------------------------------------------------------

/** JSON-encode an associative array so an empty one is {} and numeric-string keys stay keys. */
function cs_encode_map(array $m): string {
    return json_encode((object)$m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

function cs_json_response($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

function cs_read_json_file(string $path): array {
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return [];
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

/** Atomically replace a JSON map file (write temp + rename). */
function cs_write_map_file(string $path, array $m): bool {
    $tmp = $path . '.tmp' . getmypid();
    if (@file_put_contents($tmp, cs_encode_map($m)) === false) return false;
    return @rename($tmp, $path);
}

/**
 * Read-modify-write a JSON map file under an exclusive lock.
 * $fn receives the current array and returns the new one (or null to leave it unchanged).
 */
function cs_update_map(string $file, callable $fn): array {
    $path = cs_path($file);
    $lock = @fopen($path . '.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    try {
        $cur = cs_read_json_file($path);
        $new = $fn($cur);
        if (is_array($new)) {
            if (!cs_write_map_file($path, $new)) throw new RuntimeException("Cannot write $file in " . cs_data_dir() . " (check folder permissions for the web server user)");
            return $new;
        }
        return $cur;
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

// ---------------------------------------------------------------------------
// Orders cache (SQL -> orders_cache.json + orders_meta.json)
// ---------------------------------------------------------------------------

/**
 * Query the orders table and stream it into the cache file (rows are never all held in
 * memory -- the table is ~28k rows x 34 columns). Column types are read from the table so
 * numbers stay numbers, dates become the same ISO strings the old Excel loader produced,
 * and CHAR padding is trimmed. Returns the meta array. Throws on failure (cache untouched).
 */
function cs_build_cache($pdo = null): array {
    if ($pdo === null) $pdo = get_pdo();
    $table = cs_orders_table();

    // Column types, so each value can be typed correctly whatever the PDO driver returns.
    [$db, $schema, $name] = cs_split_table($table);
    $typeRows = $pdo->query(
        "SELECT COLUMN_NAME, DATA_TYPE FROM " . ($db ? "[$db]." : '') . "INFORMATION_SCHEMA.COLUMNS " .
        "WHERE TABLE_SCHEMA = " . $pdo->quote($schema) . " AND TABLE_NAME = " . $pdo->quote($name)
    )->fetchAll(PDO::FETCH_ASSOC);
    $types = [];
    foreach ($typeRows as $t) $types[$t['COLUMN_NAME']] = strtolower($t['DATA_TYPE']);

    $kind = [];   // column => 'date' | 'int' | 'float' | 'str'
    $select = [];
    $cols = [];   // columns actually read, in output order
    foreach (array_merge(CS_ORDERS_COLUMNS, CS_ORDERS_OPTIONAL_COLUMNS) as $c) {
        $t = $types[$c] ?? null;
        if ($t === null) {
            if (in_array($c, CS_ORDERS_OPTIONAL_COLUMNS, true)) continue;   // not deployed on this copy yet
            throw new RuntimeException("Column [$c] not found in $table");
        }
        $cols[] = $c;
        if (in_array($t, ['date', 'datetime', 'datetime2', 'smalldatetime'], true)) {
            $kind[$c] = 'date';
            $select[] = "CONVERT(varchar(10), o.[$c], 120) AS [$c]";
        } elseif (in_array($t, ['int', 'bigint', 'smallint', 'tinyint', 'bit'], true)) {
            $kind[$c] = 'int';
            $select[] = "o.[$c]";
        } elseif (in_array($t, ['decimal', 'numeric', 'float', 'real', 'money', 'smallmoney'], true)) {
            $kind[$c] = 'float';
            $select[] = "o.[$c]";
        } else {
            $kind[$c] = 'str';
            $select[] = "o.[$c]";
        }
    }

    // Accessorials: one pre-summed row per order, joined in (a correlated sub-query per row would be slow).
    $from = "$table AS o";
    $accTable = ($db ? "[$db]." : '') . "[$schema].[" . CS_ACCESSORIALS_TABLE . "]";
    $hasAcc = (int)$pdo->query(
        "SELECT COUNT(*) FROM " . ($db ? "[$db]." : '') . "INFORMATION_SCHEMA.COLUMNS " .
        "WHERE TABLE_SCHEMA = " . $pdo->quote($schema) . " AND TABLE_NAME = " . $pdo->quote(CS_ACCESSORIALS_TABLE) .
        " AND COLUMN_NAME IN ('Order Number','Category','Amount')"
    )->fetchColumn() === 3;
    if ($hasAcc) {
        $from .= " LEFT JOIN (SELECT [Order Number], SUM([Amount]) AS s FROM $accTable WHERE [Category] = 'Accessorial' GROUP BY [Order Number]) acc " .
                 "ON acc.[Order Number] = o.[Order Number]";
        $select[] = "CAST(ISNULL(acc.s, 0) AS float) AS [Accessorials]";
    } else {
        $select[] = "CAST(0 AS float) AS [Accessorials]";
    }
    $cols[] = 'Accessorials';
    $kind['Accessorials'] = 'float';

    // The table now holds every CBS order whatever its status; the reports only ever covered completed ones.
    $where = isset($types['Order Status']) ? " WHERE o.[Order Status] = 'CMP'" : '';

    $dir = cs_data_dir();
    $tmp = cs_path('orders_cache.json.tmp' . getmypid());
    $fh = @fopen($tmp, 'wb');
    if (!$fh) throw new RuntimeException("Cannot write to $dir (check folder permissions for the web server user)");

    $count = 0;
    $maxDate = null;
    $oc = [];      // address query => ['lat,lon' => orders]  (coordinates that came with the orders)
    $qmemo = [];
    $fingerprint = cs_source_fingerprint($pdo);   // taken before reading, so a change during the read triggers another rebuild
    try {
        $stmt = $pdo->query('SELECT ' . implode(', ', $select) . " FROM $from$where");
        fwrite($fh, '[');
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out = [];
            foreach ($cols as $c) {
                $v = $r[$c] ?? null;
                if ($v !== null) {
                    switch ($kind[$c]) {
                        case 'date':
                            $v = trim((string)$v);
                            if ($v === '') { $v = null; break; }
                            if ($maxDate === null || $v > $maxDate) $maxDate = $v;
                            $v = substr($v, 0, 10) . 'T00:00:00.000Z';
                            break;
                        case 'int':   $v = (int)$v; break;
                        case 'float': $v = (float)$v; if (is_nan($v) || is_infinite($v)) $v = null; break;
                        default:      $v = rtrim((string)$v);
                    }
                }
                $out[$c] = $v;
            }
            // the month arrives as text in some tables ("7"); the pages compare it to numbers
            $m = $out['Delivery Month Only'];
            if (is_string($m) && ctype_digit(trim($m))) $out['Delivery Month Only'] = (int)trim($m);
            foreach (['Consignee', 'Shipper'] as $pf) {
                $la = $out["$pf Lat"] ?? null; $lo = $out["$pf Long"] ?? null;
                if (!cs_valid_coord($la, $lo)) continue;
                $sig = ($out["$pf Street Address"] ?? '') . '|' . ($out["$pf City"] ?? '') . '|' . ($out["$pf Province"] ?? '') . '|' . ($out["$pf Postal"] ?? '');
                if (!isset($qmemo[$sig])) $qmemo[$sig] = cs_build_geocode_query($out["$pf Street Address"] ?? null, $out["$pf City"] ?? null, $out["$pf Province"] ?? null, $out["$pf Postal"] ?? null);
                $k = round($la, 5) . ',' . round($lo, 5);
                $oc[$qmemo[$sig]][$k] = ($oc[$qmemo[$sig]][$k] ?? 0) + 1;
            }
            $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            fwrite($fh, ($count ? ',' : '') . $json);
            $count++;
        }
        fwrite($fh, ']');
        fclose($fh);
    } catch (Throwable $e) {
        @fclose($fh);
        @unlink($tmp);
        throw $e;
    }
    // Per address: the position most orders agree on (ties: the first seen).
    $best = [];
    foreach ($oc as $q => $cnt) {
        arsort($cnt);
        $k = array_key_first($cnt);
        [$la, $lo] = array_map('floatval', explode(',', $k));
        $best[$q] = ['lat' => $la, 'lon' => $lo, 'src' => 'order', 'n' => array_sum($cnt), 'agree' => $cnt[$k]];
    }
    cs_write_map_file(cs_path('order_coords.json'), $best);
    if (!@rename($tmp, cs_path('orders_cache.json'))) {
        @unlink($tmp);
        throw new RuntimeException('Cannot replace orders_cache.json');
    }

    $meta = [
        'row_count'     => $count,
        'columns'       => $cols,
        // with no source file, "data as of" = the latest delivery date in the table
        'file_modified' => $maxDate !== null ? substr($maxDate, 0, 10) . 'T00:00:00.000Z' : date('c'),
        'loaded_at'     => date('c'),
        'fingerprint'   => $fingerprint,
        'source'        => $table,
        'file_path'     => $table,
    ];
    cs_write_map_file(cs_path('orders_meta.json'), $meta);
    return $meta;
}

/** "[DBA].[dbo].[OrdersReporting]" -> ['DBA','dbo','OrdersReporting']; missing parts default. */
function cs_split_table(string $t): array {
    $parts = array_map(function ($p) { return trim($p, "[] \t"); }, explode('.', $t));
    $n = count($parts);
    $name = $parts[$n - 1];
    $schema = $n >= 2 ? $parts[$n - 2] : 'dbo';
    $db = $n >= 3 ? $parts[$n - 3] : null;
    return [$db, $schema, $name];
}

function cs_cache_age(): ?int {
    $f = cs_path('orders_cache.json');
    return is_file($f) ? max(0, time() - filemtime($f)) : null;
}

/**
 * A short fingerprint of the orders table (row count + a checksum over every column of every row +
 * revenue/fuel/weight/miles totals). It changes whenever the nightly SQL load changes anything, so the
 * cache can be rebuilt the moment the data differs instead of waiting for its age to run out.
 * Returns null if it cannot be computed (then the cache is trusted until it ages out).
 */
// Bump when the set of cached columns changes (v2 = Accessorials / Total Revenue Tax Out / Sales Tax), so an
// existing cache built by the older code is rebuilt once even though the SQL table itself did not change.
// (v3 = the fingerprint also covers dbo.OrderAccessorials, so S-invoice lines loaded later refresh the cache.)
// (v4 = Shipper / Consignee Lat and Long from the orders, plus order_coords.json.)
// (v5 = dbo.OrdersReporting now holds orders of every status; the cache keeps only [Order Status] = 'CMP' rows, as before.)
const CS_CACHE_SCHEMA = 'v5';

/** Signature of dbo.OrderAccessorials (row count, total, checksum). The Accessorials figure in the cache comes from it, so a reload of that table alone must trigger a rebuild. '' when the table is missing. */
function cs_accessorials_signature($pdo): string {
    try {
        [$db, $schema, ] = cs_split_table(cs_orders_table());
        $t = ($db ? "[$db]." : '') . "[$schema].[" . CS_ACCESSORIALS_TABLE . "]";
        $r = $pdo->query("SELECT COUNT(*) AS c, SUM(CAST([Amount] AS float)) AS a, CHECKSUM_AGG(CHECKSUM([Order Number], [Category], [Amount])) AS k FROM $t")->fetch(PDO::FETCH_ASSOC);
        return ':a' . $r['c'] . '|' . $r['a'] . '|' . $r['k'];
    } catch (Throwable $e) {
        return '';
    }
}

function cs_source_fingerprint($pdo = null): ?string {
    try {
        if ($pdo === null) $pdo = get_pdo();
        $t = cs_orders_table();
        $accSig = cs_accessorials_signature($pdo);
        try {
            $r = $pdo->query("SELECT COUNT(*) AS c, CHECKSUM_AGG(CHECKSUM(*)) AS k FROM $t")->fetch(PDO::FETCH_ASSOC);
            return CS_CACHE_SCHEMA . ':c' . $r['c'] . ':k' . $r['k'] . $accSig;
        } catch (Throwable $e) {
            // CHECKSUM(*) refuses some column types; fall back to the figures the reports use
            $r = $pdo->query(
                "SELECT COUNT(*) AS c, SUM(CAST([Line Haul Revenue] AS float)) AS a, SUM(CAST([Fuel Surcharge] AS float)) AS f, " .
                "SUM(CAST([Total Weight] AS float)) AS w, SUM(CAST([Billed Miles] AS float)) AS m, MAX([Delivery Date Only]) AS d FROM $t"
            )->fetch(PDO::FETCH_ASSOC);
            return CS_CACHE_SCHEMA . ':c' . $r['c'] . ':' . implode('|', [$r['a'], $r['f'], $r['w'], $r['m'], $r['d']]) . $accSig;
        }
    } catch (Throwable $e) {
        return null;
    }
}

/** Does the cache still match the SQL table? null when it cannot tell. $throttle skips the query if it ran very recently (answers true). */
function cs_cache_matches_source(bool $throttle, $pdo = null): ?bool {
    $meta = cs_read_json_file(cs_path('orders_meta.json'));
    $stamp = cs_path('orders_checked.stamp');
    if ($throttle && is_file($stamp) && (time() - filemtime($stamp)) < cs_check_interval()) return true;
    if (empty($meta['fingerprint'])) return false;          // built before fingerprints existed: rebuild once
    $fp = cs_source_fingerprint($pdo);
    if ($fp === null) return null;                          // cannot tell
    @touch($stamp);
    return $fp === $meta['fingerprint'];
}

/**
 * Make sure a usable cache exists. Rebuilds it when missing, older than the max age, or
 * $force. Only one process rebuilds at a time; if a rebuild fails and an older cache exists,
 * the old data keeps being served and the failure is recorded in the meta file.
 * Returns [meta array|null, error string|null].
 */
function cs_ensure_cache(bool $force = false, $pdo = null): array {
    $age = cs_cache_age();
    $fresh = $age !== null && $age < cs_cache_max_age();
    if (!$force && $age !== null) {
        // The table decides when the cache is out of date: unchanged = current however old the file is.
        // Only when the table cannot be checked does the age limit apply.
        $same = cs_cache_matches_source(true, $pdo);
        if ($same === true || ($same === null && $fresh)) return [cs_read_json_file(cs_path('orders_meta.json')), null];
    }

    $lock = @fopen(cs_path('orders_cache.lock'), 'c');
    if ($lock) {
        // Someone else rebuilding? Serve the existing cache instead of waiting (if there is one).
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            if ($age !== null) { fclose($lock); return [cs_read_json_file(cs_path('orders_meta.json')), null]; }
            flock($lock, LOCK_EX);   // no cache at all yet: wait for the builder to finish
            $age = cs_cache_age();
            if ($age !== null) { flock($lock, LOCK_UN); fclose($lock); return [cs_read_json_file(cs_path('orders_meta.json')), null]; }
        } else {
            // we got the lock: another request may have just finished a rebuild
            $age2 = cs_cache_age();
            $same2 = ($age2 !== null && !$force) ? cs_cache_matches_source(false, $pdo) : false;
            if (!$force && $age2 !== null && ($same2 === true || ($same2 === null && $age2 < cs_cache_max_age()))) {
                flock($lock, LOCK_UN); fclose($lock);
                return [cs_read_json_file(cs_path('orders_meta.json')), null];
            }
        }
    }
    try {
        @set_time_limit(300);
        $meta = cs_build_cache($pdo);
        return [$meta, null];
    } catch (Throwable $e) {
        $msg = get_class($e) . ': ' . safe_err($e);
        $meta = cs_read_json_file(cs_path('orders_meta.json'));
        if (is_file(cs_path('orders_cache.json')) && $meta) {
            $meta['refresh_error'] = true;
            $meta['last_failed_at'] = date('c');
            $meta['last_error'] = $msg;
            cs_write_map_file(cs_path('orders_meta.json'), $meta);
            return [$meta, null];
        }
        return [null, $msg];
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

// ---------------------------------------------------------------------------
// Geocoding (LocationIQ) -- port of server.py's _geocode_address()
// ---------------------------------------------------------------------------

const CS_CITY_ALIASES = [
    'stoney creek' => 'Hamilton', 'ancaster' => 'Hamilton', 'dundas' => 'Hamilton',
    'glanbrook' => 'Hamilton', 'flamborough' => 'Hamilton', 'scarborough' => 'Toronto',
    'etobicoke' => 'Toronto', 'north york' => 'Toronto', 'east york' => 'Toronto',
    'nepean' => 'Ottawa', 'gloucester' => 'Ottawa', 'cumberland' => 'Ottawa',
    'woodbridge' => 'Vaughan', 'bramalea' => 'Brampton', 'malton' => 'Mississauga',
    'streetsville' => 'Mississauga',
];

/** One HTTP GET. Returns [status code, body]; status 0 = transport failure. */
function cs_http_get(string $url): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$body === false ? 0 : $code, $body === false ? '' : $body];
    }
    $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true, 'header' => "Accept: application/json\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) $code = (int)$m[1];
    return [$body === false ? 0 : $code, $body === false ? '' : $body];
}

/** A usable position from the source system (TMW stores 0 / blank for none; keep it inside North America). */
function cs_valid_coord($lat, $lon): bool {
    if ($lat === null || $lon === null || $lat === '' || $lon === '') return false;
    $lat = (float)$lat; $lon = (float)$lon;
    return abs($lat) > 0.0001 && abs($lon) > 0.0001 && $lat >= 14 && $lat <= 84 && $lon >= -180 && $lon <= -50;
}

/** Positions that came with the orders, by geocode query (written by cs_build_cache). */
function cs_order_coords(): array { return cs_read_json_file(cs_path('order_coords.json')); }

/** The address geocode cache with the order positions laid over it (order position wins). */
function cs_effective_geocode_cache(): array {
    return array_merge(cs_read_json_file(cs_path('geocode_cache.json')), cs_order_coords());
}

/** One rate-limited request. Returns [coords|null, not_found bool]. not_found = API said 404 "no match". */
function cs_geocode_request(string $url, ?callable $http = null): array {
    static $last = 0.0;
    $elapsed = microtime(true) - $last;
    $min = 0.6; // ~1.67 req/s, under LocationIQ's free-tier cap of 2/s
    if ($elapsed < $min) usleep((int)(($min - $elapsed) * 1e6));
    $last = microtime(true);
    [$code, $body] = ($http ?? 'cs_http_get')($url);
    if ($code === 404) return [null, true];
    if ($code !== 200) { fwrite(STDERR, "[geocode] HTTP $code\n"); return [null, false]; }
    $data = json_decode($body, true);
    if (is_array($data) && isset($data[0]['lat'], $data[0]['lon'])) {
        return [['lat' => (float)$data[0]['lat'], 'lon' => (float)$data[0]['lon']], false];
    }
    return [null, false];
}

/**
 * Geocode one address; structured query first, free-form fallback, then the amalgamated-suburb
 * alias. Returns [coords|null, 'ok'|'not_found'|'error'] (see server.py for the semantics).
 */
function cs_geocode_address(string $query, ?string $street, ?string $city, ?string $province, ?string $postal, ?callable $http = null): array {
    $key = (string)cs_setting('LOCATIONIQ_API_KEY', '');
    if ($key === '') throw new RuntimeException('LOCATIONIQ_API_KEY is not set (add define(\'LOCATIONIQ_API_KEY\', \'...\'); to config/config.php)');
    $base = 'https://us1.locationiq.com/v1/';

    $structured = function (string $cityName) use ($key, $base, $street, $province, $postal, $http) {
        $p = ['key' => $key, 'format' => 'json', 'limit' => 1, 'city' => $cityName, 'country' => 'Canada'];
        if ($street)   $p['street'] = $street;
        if ($province) $p['state'] = $province;
        if ($postal)   $p['postalcode'] = $postal;
        return cs_geocode_request($base . 'search/structured?' . http_build_query($p, '', '&', PHP_QUERY_RFC3986), $http);
    };

    $structuredNotFound = null;
    if ($city) {
        [$coords, $nf] = $structured($city);
        if ($coords) return [$coords, 'ok'];
        $structuredNotFound = $nf;
    }

    [$coords, $ffNotFound] = cs_geocode_request($base . 'search?' . http_build_query(
        ['key' => $key, 'format' => 'json', 'limit' => 1, 'countrycodes' => 'ca,us', 'q' => $query], '', '&', PHP_QUERY_RFC3986), $http);
    if ($coords) return [$coords, 'ok'];

    $aliasNotFound = null;
    if ($city && isset(CS_CITY_ALIASES[strtolower(trim($city))])) {
        [$coords, $aliasNotFound] = $structured(CS_CITY_ALIASES[strtolower(trim($city))]);
        if ($coords) return [$coords, 'ok'];
    }

    $confirmed = $ffNotFound && ($structuredNotFound === null || $structuredNotFound) && ($aliasNotFound === null || $aliasNotFound);
    return [null, $confirmed ? 'not_found' : 'error'];
}

// --- Address helpers: mirror buildGeocodeQuery()/cleanPostal()/fixOLZeroTypo() in the pages ---

function cs_clean_str($v): ?string {
    if ($v === null) return null;
    $s = trim((string)$v);
    return ($s !== '' && strtolower($s) !== 'nan') ? $s : null;
}

function cs_fix_ol_zero_typo(string $p): string {
    $compact = preg_replace('/\s/', '', $p);
    if (strlen($compact) === 6) {
        $c = str_split($compact);
        foreach ([1, 4] as $i) if ($c[$i] === 'O') $c[$i] = '0';
        return $c[0] . $c[1] . $c[2] . ' ' . $c[3] . $c[4] . $c[5];
    }
    return $p;
}

/** @return array [postal|null, 'CA'|'US'|null] */
function cs_clean_postal($raw): array {
    $p = cs_clean_str($raw) ?? '';
    $ca = '/^[A-Za-z]\d[A-Za-z]\s?\d[A-Za-z]\d$/';
    if (preg_match($ca, $p)) return [strtoupper($p), 'CA'];
    $fixed = cs_fix_ol_zero_typo($p);
    if (preg_match($ca, $fixed)) return [strtoupper($fixed), 'CA'];
    if (preg_match('/^\d{5}(-\d{4})?$/', $p)) return [$p, 'US'];
    return [null, null];
}

function cs_build_geocode_query($street, $city, $province, $postal): string {
    [$pc, $country] = cs_clean_postal($postal);
    $parts = [];
    foreach ([$street, $city, $province] as $x) { $x = cs_clean_str($x); if ($x) $parts[] = $x; }
    if ($pc) { $parts[] = $pc; $parts[] = $country === 'US' ? 'USA' : 'Canada'; }
    else $parts[] = 'Canada';
    return implode(', ', $parts);
}

/** Every distinct customer/origin address: [query => [street, city, province, postal]]. */
function cs_collect_addresses(iterable $rows): array {
    $addresses = [];
    $seen = [];
    foreach ($rows as $row) {
        foreach (['Consignee', 'Shipper'] as $prefix) {
            $key = [
                cs_clean_str($row["$prefix Street Address"] ?? null), cs_clean_str($row["$prefix City"] ?? null),
                cs_clean_str($row["$prefix Province"] ?? null),       cs_clean_str($row["$prefix Postal"] ?? null),
            ];
            $sig = json_encode($key);
            if (isset($seen[$sig])) continue;
            $seen[$sig] = true;
            $q = cs_build_geocode_query(...$key);
            if ($q !== '') $addresses[$q] = $key;
        }
    }
    return $addresses;
}

function cs_diagnose_failure(?string $street, ?string $city, ?string $province, ?string $postal): string {
    $issues = [];
    if (!$city) $issues[] = 'No city provided';
    if (!$street) $issues[] = 'No street address provided';
    if (!$province) $issues[] = 'No province provided';
    if (!$postal) $issues[] = 'No postal code provided';
    else {
        [$pc, $country] = cs_clean_postal($postal);
        if (!$pc) $issues[] = "Postal code \"$postal\" doesn't match a valid Canadian or US format";
        elseif ($province && in_array(strtolower(trim($province)), ['on','qc','bc','ab','mb','sk','ns','nb','pe','nl','yt','nt','nu'], true) && $country === 'US')
            $issues[] = "Postal code \"$postal\" looks like a US ZIP code, but the province is \"$province\" (Canadian) - likely a data entry error";
    }
    if (!$issues) $issues[] = 'All fields present and well-formed, but the geocoder still found no match - likely a very rural/new address not in its database, or a subtle mismatch (e.g. street name spelled differently) worth double-checking against the actual address';
    return implode('; ', $issues);
}

/**
 * Geocode every address in the orders cache that is not in the geocode cache yet. Adds to the
 * cache (never removes). $log is called with progress lines. Only one run at a time.
 */
function cs_warm_geocode_cache(callable $log, ?callable $http = null): void {
    $lock = @fopen(cs_path('geocode_warmup.lock'), 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { $log('Another geocode run is already in progress.'); return; }
    try {
        [$meta, $err] = cs_ensure_cache(false);
        if ($err) { $log("Could not read orders from SQL ($err) - nothing to warm."); return; }
        $rows = json_decode((string)file_get_contents(cs_path('orders_cache.json')), true) ?: [];
        $addresses = cs_collect_addresses($rows);
        unset($rows);
        $cache = cs_effective_geocode_cache();   // addresses whose orders carry a position are not geocoded
        $todo = array_values(array_filter(array_keys($addresses), function ($q) use ($cache) { return !isset($cache[$q]); }));
        $log(count($addresses) . ' distinct addresses total, ' . (count($addresses) - count($todo)) . ' already cached, ' . count($todo) . ' to geocode.');
        if (!$todo) { $log('Nothing to do.'); cs_record_geocode_run(); return; }
        $start = time();
        foreach ($todo as $i => $q) {
            [$street, $city, $province, $postal] = $addresses[$q];
            [$coords, $status] = cs_geocode_address($q, $street, $city, $province, $postal, $http);
            if ($coords) {
                cs_update_map('geocode_cache.json', function ($c) use ($q, $coords) { $c[$q] = $coords; return $c; });
                cs_update_map('geocode_failures.json', function ($f) use ($q) { if (isset($f[$q])) { unset($f[$q]); return $f; } return null; });
            } elseif ($status === 'not_found') {
                $entry = ['street' => $street, 'city' => $city, 'province' => $province, 'postal' => $postal,
                          'reason' => cs_diagnose_failure($street, $city, $province, $postal)];
                cs_update_map('geocode_failures.json', function ($f) use ($q, $entry) { $f[$q] = $entry; return $f; });
            }
            // status 'error' = technical hiccup, not a confirmed bad address: retried next run
            $n = $i + 1;
            if ($n % 25 === 0 || $n === count($todo)) $log("  $n/" . count($todo) . ' processed (' . (time() - $start) . 's elapsed)');
        }
        cs_record_geocode_run();
        $log('Done.');
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

/** Remember when a geocode pass last completed (shown on the Geocode Status page). */
function cs_record_geocode_run(): void {
    cs_write_map_file(cs_path('geocode_status.json'), ['last_run_at' => date('c')]);
}

/** Start geocode-warmup.php in the background (best effort; the nightly cron job is the backstop). */
function cs_start_background_warmup(): bool {
    if (!function_exists('exec')) return false;
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    if (in_array('exec', $disabled, true)) return false;
    $php = (string)cs_setting('CS_PHP_BIN', 'php');
    $cmd = escapeshellcmd($php) . ' ' . escapeshellarg(__DIR__ . '/geocode-warmup.php') . ' >> ' . escapeshellarg(cs_path('geocode_warmup.log')) . ' 2>&1 &';
    @exec($cmd);
    return true;
}
