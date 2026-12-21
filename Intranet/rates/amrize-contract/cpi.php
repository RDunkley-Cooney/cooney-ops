<?php
require_once __DIR__ . '/../../includes/functions.php';   // a direct request for this file needs a login too
require_page_access('fuel-amrize-contract');   // and the same page permission as the Amrize Contract Check that includes it
/**
 * Ontario CPI excluding energy, for the Amrize contract's yearly rate adjustment (see index.php).
 * Source: Statistics Canada table 18-10-0004-01 (the series the Bank of Canada's CPI page is built from; the Bank page itself only carries national
 * series). The full-table CSV is downloaded, reduced to Ontario / "All-items excluding energy", and kept as a small JSON file in the server's temp
 * folder; it is downloaded again when that copy is a week old (Statistics Canada publishes once a month) or when "Refresh now" is clicked.
 * If the download fails the page still works: an older copy is used if there is one, otherwise the CPI boxes are typed by hand.
 */
const CPI_URL = 'https://www150.statcan.gc.ca/n1/tbl/csv/18100004-eng.zip';
const CPI_GEO = 'Ontario';
const CPI_PRODUCT = 'All-items excluding energy';

function cpi_cache_file(): string { return sys_get_temp_dir() . '/intranet_ontario_cpi_ex_energy.json'; }

/** Reads the downloaded zip and returns ['YYYY-MM' => index value] for Ontario, all-items excluding energy. */
function cpi_months_from_zip(string $zipPath): array {
    if (!class_exists('ZipArchive')) throw new RuntimeException('The PHP zip extension is not installed on the web server');
    $z = new ZipArchive();
    if ($z->open($zipPath) !== true) throw new RuntimeException('The downloaded file is not a zip');
    // the data file is the big .csv (not the metadata one); read the columns by name, loosely, in case Statistics Canada renames or reorders them
    $name = null; $best = -1;
    for ($i = 0; $i < $z->numFiles; $i++) { $st = $z->statIndex($i); $n = $st['name']; if (preg_match('/\.csv$/i', $n) && stripos($n, 'metadata') === false && $st['size'] > $best) { $name = $n; $best = $st['size']; } }
    if ($name === null) throw new RuntimeException('No data file in the download (found: ' . implode(', ', array_map(function ($i) use ($z) { return $z->getNameIndex($i); }, range(0, max(0, $z->numFiles - 1)))) . ')');
    $fh = $z->getStream($name);
    if (!$fh) throw new RuntimeException('Could not read the data file');
    $hdr = fgetcsv($fh, 0, ',', '"', '');
    if (!$hdr) throw new RuntimeException('The data file is empty');
    $col = function (array $hdr, callable $match) { foreach ($hdr as $i => $h) { $h = strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h), " \t\"")); if ($match($h)) return $i; } return false; };
    $iDate = $col($hdr, function ($h) { return $h === 'ref_date' || $h === 'reference period'; });
    $iGeo = $col($hdr, function ($h) { return $h === 'geo' || $h === 'geography'; });
    $iVal = $col($hdr, function ($h) { return $h === 'value'; });
    $iProd = $col($hdr, function ($h) { return strpos($h, 'products') === 0 || strpos($h, 'product') !== false; });
    if ($iDate === false || $iGeo === false || $iVal === false || $iProd === false) throw new RuntimeException('The data file ' . $name . ' has different columns than expected (' . implode(' | ', array_map(function ($h) { return trim((string)$h); }, array_slice($hdr, 0, 12))) . ')');
    $out = [];
    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if (($r[$iGeo] ?? '') !== CPI_GEO || ($r[$iProd] ?? '') !== CPI_PRODUCT) continue;
        if (!preg_match('/^\d{4}-\d{2}$/', (string)$r[$iDate]) || !is_numeric($r[$iVal])) continue;
        $out[$r[$iDate]] = (float)$r[$iVal];
    }
    fclose($fh); $z->close();
    if (!$out) throw new RuntimeException('No Ontario "' . CPI_PRODUCT . '" rows were found in the download');
    ksort($out);
    return $out;
}

function cpi_download(string $url, string $dest): void {
    if (!function_exists('curl_init')) throw new RuntimeException('The PHP curl extension is not installed on the web server');
    $fh = fopen($dest, 'wb');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => 'Intranet CPI check']);
    $ok = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch);
    curl_close($ch); fclose($fh);
    if ($ok === false || $code >= 400) { @unlink($dest); throw new RuntimeException('Could not download from Statistics Canada (' . ($err !== '' ? $err : 'HTTP ' . $code) . ')'); }
}

/** ['months' => [...], 'fetched' => unix time|null, 'error' => string|null]. $force downloads again now. $url can be changed for testing. */
function cpi_load(bool $force = false, string $url = CPI_URL): array {
    $cache = cpi_cache_file(); $have = null;
    if (is_readable($cache)) { $j = json_decode((string)file_get_contents($cache), true); if (is_array($j) && !empty($j['months'])) $have = $j; }
    if ($have && !$force && (time() - (int)$have['fetched']) < 7 * 86400) return ['months' => $have['months'], 'fetched' => (int)$have['fetched'], 'error' => null];
    $failFile = $cache . '.fail';   // after a failed download do not try again for an hour (a server with no internet access would otherwise wait on every page load)
    if (!$force && is_readable($failFile) && (time() - (int)filemtime($failFile)) < 3600) {
        $msg = trim((string)@file_get_contents($failFile));
        return ['months' => $have ? $have['months'] : [], 'fetched' => $have ? (int)$have['fetched'] : null, 'error' => $msg . ($have ? ' - showing the copy from ' . date('Y-m-d', (int)$have['fetched']) : '')];
    }
    try {
        $tmp = tempnam(sys_get_temp_dir(), 'cpi'); cpi_download($url, $tmp);
        try { $months = cpi_months_from_zip($tmp); } finally { @unlink($tmp); }
        $now = time(); @file_put_contents($cache, json_encode(['fetched' => $now, 'months' => $months])); @unlink($failFile);
        return ['months' => $months, 'fetched' => $now, 'error' => null];
    } catch (Throwable $e) {
        @file_put_contents($failFile, safe_err($e));
        if ($have) return ['months' => $have['months'], 'fetched' => (int)$have['fetched'], 'error' => safe_err($e) . ' - showing the copy from ' . date('Y-m-d', (int)$have['fetched'])];
        return ['months' => [], 'fetched' => null, 'error' => safe_err($e)];
    }
}

/**
 * The contract's adjustment on May 1 of $year: average index of the 12 months ending the April before, against the 12 months before that, as a percent.
 * Null until all 24 months are published.
 */
function cpi_annual_change(array $months, int $year): ?float {
    $cur = []; $prev = [];
    for ($i = 0; $i < 12; $i++) {
        $c = date('Y-m', strtotime(($year - 1) . '-05-01 +' . $i . ' month')); $p = date('Y-m', strtotime(($year - 2) . '-05-01 +' . $i . ' month'));
        if (!isset($months[$c]) || !isset($months[$p])) return null;
        $cur[] = $months[$c]; $prev[] = $months[$p];
    }
    $a1 = array_sum($cur) / 12; $a0 = array_sum($prev) / 12;
    return $a0 > 0 ? ($a1 / $a0 - 1) * 100 : null;
}
