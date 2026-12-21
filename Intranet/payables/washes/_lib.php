<?php
// Shared helpers for Payables > Wash Payables (payables/washes/). Reads use get_pdo() (report_ro); writes call the
// stored procedures through the shared intranet upload login, pto_upload (PTO_DB_USER / PTO_DB_PASS in config/config.php), which cannot touch
// the tables directly. pdo_dblib binds everything as strings, so amounts go as "123.45" and dates as "2026-10-26".

/** Lower-case a column name with everything but letters and digits removed, so "[Invoice Number]" and InvoiceNumber match. */
function wash_key(string $k): string { return strtolower(preg_replace('/[^A-Za-z0-9]/', '', $k)); }

/** The row with normalised keys (see wash_key). */
function wash_norm(array $r): array { $o = []; foreach ($r as $k => $v) $o[wash_key((string)$k)] = $v; return $o; }

function wash_pick(array $n, array $names) { foreach ($names as $x) if (array_key_exists($x, $n) && $n[$x] !== null) return $n[$x]; return null; }

/** Any date the driver hands back -> YYYY-MM-DD ('' when empty). */
function wash_date($v): string {
    $s = trim((string)$v); if ($s === '') return '';
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m)) return $m[1];
    $t = strtotime($s); return $t ? date('Y-m-d', $t) : '';
}
function wash_num($v): ?float { return ($v === null || $v === '') ? null : (float)$v; }

/** The invoice list query. Dates are converted in SQL (pdo_dblib does not reliably hand back DATE columns). */
function wash_inv_sql(string $where = ''): string {
    return "SELECT [Vendor], [Invoice Number], CONVERT(varchar(10), [Invoice Date], 120) AS [Invoice Date], CONVERT(varchar(10), [First Wash], 120) AS [First Wash], CONVERT(varchar(10), [Last Wash], 120) AS [Last Wash],
                   [Trucks], [Trailers], [Units], [Amount], [Fuel Surcharge], [Tax], [Total], [Cost Source], [Total Per Unit], [Rate Expected], [Rate Difference], [Cost Status]
            FROM dbo.vWashInvoiceCheck " . $where;
}

/** One row of dbo.vWashInvoiceCheck as the short keys the page uses. */
function wash_inv_row(array $r): array {
    $n = wash_norm($r);
    return [
        'v'   => trim((string)wash_pick($n, ['vendor', 'vendorname'])),
        'n'   => trim((string)wash_pick($n, ['invoicenumber', 'invoiceno', 'invoice'])),
        'id'  => wash_date(wash_pick($n, ['invoicedate'])),
        'f'   => wash_date(wash_pick($n, ['firstwashdate', 'firstwash'])),
        'l'   => wash_date(wash_pick($n, ['lastwashdate', 'lastwash'])),
        'tr'  => (int)wash_pick($n, ['trucks', 'truckunits']),
        'tl'  => (int)wash_pick($n, ['trailers', 'trailerunits']),
        'u'   => (int)wash_pick($n, ['units', 'unitcount']),
        'a'   => wash_num(wash_pick($n, ['amount'])),
        'fs'  => wash_num(wash_pick($n, ['fuelsurcharge'])),
        'tx'  => wash_num(wash_pick($n, ['tax'])),
        't'   => wash_num(wash_pick($n, ['total'])),
        'src' => trim((string)wash_pick($n, ['costsource'])),
        'pu'  => wash_num(wash_pick($n, ['totalperunit'])),
        're'  => wash_num(wash_pick($n, ['rateexpected'])),
        'rd'  => wash_num(wash_pick($n, ['ratedifference'])),
        'st'  => trim((string)wash_pick($n, ['coststatus', 'status'])),
    ];
}

function wash_write_pdo(): PDO {
    if (!defined('PTO_DB_USER') || !defined('PTO_DB_PASS')) throw new RuntimeException('PTO_DB_USER / PTO_DB_PASS are not set in config/config.php');
    return new PDO(DB_DSN, PTO_DB_USER, PTO_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}

// ---------------------------------------------------------------------------------------------------------------------
// Invoice PDF reading (Import tab). pdftotext (poppler-utils) turns the PDF into text laid out in columns; the parser below
// reads the invoice-level numbers and the unit lists from the text. Written against the R&S Supreme Mobile Wash invoice
// (Invoice # / DATE dd/mm/yyyy / SERVICE DATE / ACTIVITY-DESCRIPTION-QTY-RATE-AMOUNT table / SUBTOTAL / HST / TOTAL); other
// vendors with a similar layout should read too, and anything it cannot find is left blank for the person to key in.
// ---------------------------------------------------------------------------------------------------------------------

/** Units from 800 to 899 are not imported. */
function wash_unit_skipped(string $unit): bool { return preg_match('/^(8\d\d)[A-Za-z]{0,2}$/', trim($unit)) === 1; }

function wash_money_val(string $s): float { return (float)str_replace([',', '$', ' '], '', $s); }

/** dd/mm/yyyy (Canadian), or mm/dd/yyyy when the first part cannot be a day-first date -> YYYY-MM-DD, '' when unreadable. */
function wash_parse_date(string $s): string {
    $s = trim($s);
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $s, $m)) {
        $a = (int)$m[1]; $b = (int)$m[2]; $y = (int)$m[3];
        [$d, $mo] = ($b > 12 && $a <= 12) ? [$b, $a] : [$a, $b];
        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : '';
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s)) return $s;
    $t = strtotime($s); return $t ? date('Y-m-d', $t) : '';
}

/**
 * Read the text of one invoice. Returns ['vendorText','number','date','dueDate','serviceDates'[],'subtotal','fuel','tax','total','rows'[]]
 * where each row is ['activity','desc','qty','rate','amount','assetType','units'[]]. Missing values are null / ''.
 */
function wash_pdf_parse_standard(string $text): array {
    $text = str_replace(["\r\n", "\r", "\f"], ["\n", "\n", "\n"], $text);
    $lines = explode("\n", $text);
    $out = ['vendorText' => '', 'number' => '', 'date' => '', 'dueDate' => '', 'serviceDates' => [], 'subtotal' => null, 'fuel' => null, 'tax' => null, 'total' => null, 'rows' => []];
    foreach ($lines as $l) { if (trim($l) !== '') { $out['vendorText'] = trim($l); break; } }
    if (preg_match('/INVOICE\s*(?:#|NO\.?|NUMBER)\s*:?\s*([A-Za-z0-9\-]+)/i', $text, $m)) $out['number'] = trim($m[1]);
    elseif (preg_match('/\bINVOICE[ \t]+([A-Za-z0-9\-]*\d[A-Za-z0-9\-]*)[ \t]*$/mi', $text, $m)) $out['number'] = trim($m[1]);   // "INVOICE   1624" with no # sign
    if (preg_match('/(?<![A-Z])DATE\s*:?\s*(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{4}-\d{2}-\d{2})/', $text, $m)) $out['date'] = wash_parse_date($m[1]);
    if (preg_match('/DUE DATE\s*:?\s*(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{4}-\d{2}-\d{2})/i', $text, $m)) $out['dueDate'] = wash_parse_date($m[1]);
    // SERVICE DATE heading followed by one or more dates before the table
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        if (preg_match('/^\s*SERVICE DATES?\b(.*)$/i', $lines[$i], $m)) {
            $chunk = $m[1];
            for ($j = $i + 1; $j < $n && $j <= $i + 6; $j++) { if (preg_match('/ACTIVITY|DESCRIPTION/i', $lines[$j])) break; $chunk .= ' ' . $lines[$j]; }
            if (preg_match_all('/([A-Z][a-z]{2,8}\.?\s+\d{1,2},?\s*\d{4}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{4}-\d{2}-\d{2})/', $chunk, $mm))
                foreach ($mm[1] as $d) { $iso = wash_parse_date(preg_replace('/,(?=\d)/', ', ', $d)); if ($iso !== '' && !in_array($iso, $out['serviceDates'], true)) $out['serviceDates'][] = $iso; }
            break;
        }
    }
    // Totals: the last amount on the line
    $last = function (string $line) { return preg_match_all('/\$?\s*(-?[\d,]+\.\d{2})/', $line, $mm) ? wash_money_val(end($mm[1])) : null; };
    foreach ($lines as $l) {
        if (preg_match('/\bSUB\s*-?\s*TOTAL\b/i', $l)) $out['subtotal'] = $last($l);
        elseif (preg_match('/^\s*(HST|GST|TAX)\b/i', $l) && !preg_match('/(HST|GST)\s*#|REGISTRATION/i', $l)) { $v = $last($l); if ($v !== null) $out['tax'] = ($out['tax'] ?? 0) + $v; }
        elseif (preg_match('/^\s*TOTAL\b/i', $l)) $out['total'] = $last($l);
    }
    // The table: from the ACTIVITY ... AMOUNT heading to SUBTOTAL
    $start = null;
    for ($i = 0; $i < $n; $i++) if (preg_match('/ACTIVITY|DESCRIPTION/i', $lines[$i]) && preg_match('/AMOUNT/i', $lines[$i])) { $start = $i; break; }
    if ($start !== null) {
        $descCol = stripos($lines[$start], 'DESCRIPTION'); if ($descCol === false) $descCol = 14;
        $row = null;
        $flush = function () use (&$row, &$out) { if ($row) { $row['units'] = []; if (preg_match_all('/\b(\d{2,5}[A-Za-z]{0,2})\b/', $row['desc'], $mm)) foreach ($mm[1] as $u) $row['units'][] = strtoupper($u);
            $row['assetType'] = preg_match('/trailer/i', $row['activity'] . ' ' . $row['desc']) ? 'Trailer' : 'Truck'; $row['activity'] = trim(preg_replace('/\s+/', ' ', $row['activity'])); $row['desc'] = trim(preg_replace('/\s+/', ' ', $row['desc'])); $out['rows'][] = $row; $row = null; } };
        for ($i = $start + 1; $i < $n; $i++) {
            $l = $lines[$i];
            if (preg_match('/\bSUB\s*-?\s*TOTAL\b/i', $l) || preg_match('/^\s*(HST|GST|TAX|TOTAL|BALANCE)\b/i', $l)) { $flush(); break; }
            if (trim($l) === '') continue;
            if (preg_match('/^(.*?)\s+(\d+(?:\.\d+)?)\s+(-?[\d,]+\.\d{2})\s+(-?[\d,]+\.\d{2})\s*$/', $l, $m)) {
                $flush();
                $left = $m[1];
                $row = ['activity' => rtrim(substr($left, 0, $descCol)), 'desc' => trim(substr($left, $descCol)), 'qty' => (float)$m[2], 'rate' => wash_money_val($m[3]), 'amount' => wash_money_val($m[4])];
                if ($row['activity'] === '' && $row['desc'] === '') { $row['desc'] = trim($left); }
            } elseif ($row !== null) {   // a wrapped line: more of the activity name and / or more units
                $row['activity'] .= ' ' . trim(substr($l, 0, $descCol)); $row['desc'] .= ' ' . trim(substr($l, $descCol));
            }
        }
        $flush();
    }
    // A fuel surcharge shows as its own line in the table
    foreach ($out['rows'] as $r) if (preg_match('/fuel/i', $r['activity'] . ' ' . $r['desc'])) $out['fuel'] = ($out['fuel'] ?? 0) + $r['amount'];
    if ($out['subtotal'] === null && $out['rows']) { $s = 0.0; foreach ($out['rows'] as $r) $s += $r['amount']; $out['subtotal'] = $s; }
    return $out;
}

/** The vendor whose name (or alias) best matches the text at the top of the invoice. $vendors = [['id','name','aliases'[]]...]. Returns the id or 0. */
function wash_match_vendor(array $vendors, string $head): int {
    $norm = function (string $s) { $s = strtolower($s); $s = preg_replace('/\b(inc|ltd|limited|corp|co|the|and)\b/', ' ', $s); return preg_replace('/[^a-z0-9]/', '', $s); };
    $h = $norm($head); $best = 0; $bestLen = 0;
    foreach ($vendors as $v) {
        foreach (array_merge([$v['name']], $v['aliases'] ?? []) as $nm) {
            $base = $norm(preg_replace('/\s+-\s+.*$/', '', $nm));   // "R&S Supreme Mobile Wash - Toronto" -> the name before the city
            if (strlen($base) >= 5 && strpos($h, $base) !== false && strlen($base) > $bestLen) { $best = (int)$v['id']; $bestLen = strlen($base); }
        }
    }
    if ($best === 0) {   // no whole name matched: try the distinctive words of each name (Done Rite vs Done-Rite, "Doneright Cleaners" vs "Done-Rite Cleaners LTD.")
        $generic = ['cleaners', 'cleaning', 'wash', 'washing', 'mobile', 'power', 'services', 'service', 'truck', 'trailer', 'transport', 'detailing', 'systems', 'group', 'company', 'enterprises', 'toronto', 'ottawa', 'ontario'];
        foreach ($vendors as $v) {
            foreach (array_merge([$v['name']], $v['aliases'] ?? []) as $nm) {
                $toks = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower(preg_replace('/\s+-\s+.*$/', '', $nm))), function ($t) use ($generic) { return strlen($t) >= 3 && !in_array($t, $generic, true) && !in_array($t, ['inc', 'ltd', 'limited', 'corp', 'the', 'and'], true); }));
                if (!$toks) continue;
                $len = 0; $all = true; foreach ($toks as $t) { if (strpos($h, $t) === false) { $all = false; break; } $len += strlen($t); }
                if ($all && $len >= 6 && $len > $bestLen) { $best = (int)$v['id']; $bestLen = $len; }
            }
        }
    }
    return $best;
}


/** The invoice layouts the PDF reader knows. Add a vendor's layout here (and a reader below) when a new one turns up. */
function wash_invoice_styles(): array {
    return [
        'standard' => 'Table: activity, description with the unit numbers, quantity, rate, amount (R&S Supreme, Prime)',
        'service'  => 'Service order: item lines, with a second page listing the trucks (Professional Mobile Wash)',
        'simple'   => 'Simple: one description line listing the unit numbers, with a single amount, GST/HST and total (Craig\'s Mobile Wash)',
        'photo'    => 'Read from a photo by AI (handwriting included): check it against the picture',
        'receipt'  => 'Truck wash receipt: one truck, its wash lines, HST and a total, with "Truck Number:" and "Invoice#:" (Blue Beacon)',
        'untaxed'  => 'Description, quantity, unit price, taxes, amount, with "Untaxed Amount" and the truck and trailer numbers at the top (Northern Touch Truck Wash)',
        'equals'   => 'One line per wash with the units joined by equals signs: TRUCK WASH=2354=2653=2361=$135.00, then HST and total (Rai Mobile Wash)',
        'multi'    => 'Lavage Multi (French, Quebec): Date travail, Bon travail, Qte, Description (CAMION), Prix, Total, with TPS and TVQ; unit numbers are only on the handwritten work tickets',
        'itemized' => 'Itemized: activity, quantity, rate, tax, amount, with the unit numbers listed one per line underneath (HydraForce Power Washing)',
    ];
}

/** Which layout a PDF's text looks like. */
function wash_detect_style(string $text): string {
    if (preg_match('/Item\s+No\.?\s+Unit\s+Quantity\s+Description/i', $text)) return 'service';
    if (preg_match('/Date\s+travail\s+Bon\s+travail/i', $text)) return 'multi';
    if (preg_match('/WASH\s*(?:=\s*\d+[A-Z]?){2,}/i', $text)) return 'equals';
    if (preg_match('/Truck\s+Number\s*:/i', $text) && preg_match('/Invoice\s*#\s*:/i', $text)) return 'receipt';
    if (preg_match('/Untaxed\s+Amount/i', $text) && preg_match('/Unit\s+Price\s+Taxes\s+Amount/i', $text)) return 'untaxed';
    if (preg_match('/ACTIVITY\s+QTY\s+RATE\s+TAX\s+AMOUNT/', $text)) return 'itemized';
    return preg_match('/\bDescription\s+Amount\b/', $text) && !preg_match('/\bQTY\b/i', $text) ? 'simple' : 'standard';
}

/** Read the text of one invoice PDF in the given layout ('' = detect it). Same result shape as wash_pdf_parse_standard() plus 'style' and, for the service-order layout, 'roster'. */
function wash_pdf_parse(string $text, string $style = ''): array {
    if (!isset(wash_invoice_styles()[$style])) $style = wash_detect_style($text);
    $fn = ['receipt' => 'wash_pdf_parse_receipt', 'untaxed' => 'wash_pdf_parse_untaxed', 'equals' => 'wash_pdf_parse_equals', 'multi' => 'wash_pdf_parse_multi', 'service' => 'wash_pdf_parse_service', 'itemized' => 'wash_pdf_parse_itemized', 'simple' => 'wash_pdf_parse_simple'];
    $out = isset($fn[$style]) ? $fn[$style]($text) : wash_pdf_parse_standard($text);
    $out['style'] = $style;
    return $out;
}

/**
 * Blue Beacon truck wash receipt: the wash place, "2022-03-31 4:34:42 PM", "Truck Number: 1359", the wash lines with a $ amount each, SUB TOTAL, HST, the total
 * and "Invoice#: 002-001330". One visit = one truck, so the lines are joined into one row for that truck at the sub total.
 */
function wash_pdf_parse_receipt(string $text): array {
    $t = str_replace(["\r\n", "\r"], "\n", explode("\f", $text)[0]);
    $out = ['vendorText' => '', 'number' => '', 'date' => '', 'dueDate' => '', 'serviceDates' => [], 'subtotal' => null, 'fuel' => null, 'tax' => null, 'total' => null, 'rows' => []];
    foreach (explode("\n", $t) as $l) { if (trim($l) !== '') { $out['vendorText'] = trim($l); break; } }
    if (preg_match('/Invoice\s*#\s*:\s*([A-Za-z0-9\-]+)/i', $t, $m)) $out['number'] = $m[1];
    if (preg_match('/(\d{4}-\d{2}-\d{2})\s+\d{1,2}:\d{2}/', $t, $m)) { $out['date'] = $m[1]; $out['serviceDates'][] = $m[1]; }
    $unit = preg_match('/Truck\s+Number\s*:\s*([0-9]{1,5}[A-Za-z]{0,2})\b/i', $t, $m) ? strtoupper($m[1]) : '';
    $trailer = preg_match('/Trailer\s+Number\s*:\s*([0-9]{1,5}[A-Za-z]{0,2})\s*$/im', $t, $m) ? strtoupper($m[1]) : '';
    $items = []; $sum = 0.0;
    foreach (explode("\n", $t) as $l) {
        if (preg_match('/^\s*SUB\s*TOTAL\s+\$?\s*(-?[\d,]+\.\d{2})/i', $l, $m)) { $out['subtotal'] = wash_money_val($m[1]); continue; }
        if (preg_match('/^\s*HST\s+\$?\s*(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $out['tax'] = wash_money_val($m[1]); continue; }
        if (preg_match('/^\s*\|?\S*TOTAL\s+\$?\s*(-?[\d,]+\.\d{2})/i', $l, $m)) { $out['total'] = wash_money_val($m[1]); continue; }
        if ($out['subtotal'] === null && preg_match('/^\s*([A-Z][A-Z0-9 .\-]{3,}?)\s+\$\s*([\d,]+\.\d{2})\s*(?:Tx\d)?\s*$/', $l, $m)) { $items[] = ucfirst(strtolower(trim($m[1]))); $sum += wash_money_val($m[2]); }
    }
    if ($out['subtotal'] === null && $items) $out['subtotal'] = round($sum, 2);
    $amt = $out['subtotal'] ?? round($sum, 2);
    $us = $unit !== '' ? [$unit] : []; $rows = [];
    $rows[] = ['activity' => 'Truck wash', 'desc' => implode(', ', $items), 'qty' => 1, 'rate' => $amt, 'amount' => $amt, 'units' => $us, 'assetType' => 'Truck'];
    if ($trailer !== '') $rows[0]['desc'] .= ' (trailer ' . $trailer . ')';
    $out['rows'] = $rows;
    if ($out['total'] === null && $out['subtotal'] !== null) $out['total'] = round($out['subtotal'] + ($out['tax'] ?? 0), 2);
    return $out;
}

/**
 * Northern Touch Truck Wash (Odoo-style invoice): "04-01-043 802" above the customer, "Truck No 817  Trailer No 480", Invoice Date / Due Date as mm/dd/yyyy, then
 * Description / Quantity / Unit Price / Taxes / Amount lines, Untaxed Amount, HST 13% and Total. The first "wash" line carries the unit it washes (a trailer wash = the
 * trailer number, a truck wash = the truck number); the other lines (extra axles, brushing) are add-ons to it and have no unit of their own.
 */
function wash_pdf_parse_untaxed(string $text): array {
    $t = str_replace(["\r\n", "\r"], "\n", explode("\f", $text)[0]);
    $out = ['vendorText' => '', 'number' => '', 'date' => '', 'dueDate' => '', 'serviceDates' => [], 'subtotal' => null, 'fuel' => null, 'tax' => null, 'total' => null, 'rows' => []];
    foreach (explode("\n", $t) as $l) { if (trim($l) !== '') { $out['vendorText'] = trim(preg_replace('/\s{2,}.*$/', '', trim($l))); break; } }
    if (preg_match('/^\s*(\d{2}-\d{2}-\d{3}(?:\s+\d+)?)\s*$/m', $t, $m)) $out['number'] = trim($m[1]);
    $mdy = function ($s) { return preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $s, $x) && checkdate((int)$x[1], (int)$x[2], (int)$x[3]) ? sprintf('%04d-%02d-%02d', $x[3], $x[1], $x[2]) : ''; };   // this vendor writes month first
    if (preg_match('/Invoice\s+Date\s*:.*\n\s*(\d{1,2}\/\d{1,2}\/\d{4})\s+(\d{1,2}\/\d{1,2}\/\d{4})?/i', $t, $m)) { $out['date'] = $mdy($m[1]); if (!empty($m[2])) $out['dueDate'] = $mdy($m[2]); }
    elseif (preg_match('/Date\s*&\s*Time\s*\n?\s*(\d{1,2})-(\d{1,2})-(\d{4})/i', $t, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) $out['date'] = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);   // the older layout: "Date & Time  15-10-2023 11:17:59", day first
    if ($out['date'] !== '') $out['serviceDates'][] = $out['date'];   // the receipt is printed at the wash
    $truck = preg_match('/Truck\s+No\.?\s+([0-9]{1,5}[A-Za-z]{0,2})\b/i', $t, $m) ? strtoupper($m[1]) : '';
    $trailer = preg_match('/Trailer\s+(?:No\.?\s+)?([0-9]{1,5}[A-Za-z]{0,2})\b/i', $t, $m) ? strtoupper($m[1]) : '';
    $gotTruck = false; $gotTrailer = false;
    foreach (explode("\n", $t) as $l) {
        if (preg_match('/^\s*Untaxed\s+Amount\s+\$?\s*(-?[\d,]+\.\d{2})/i', $l, $m)) { $out['subtotal'] = wash_money_val($m[1]); continue; }
        if (preg_match('/^\s*(?:HST|GST)\b.*?\$?\s*(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $out['tax'] = ($out['tax'] ?? 0) + wash_money_val($m[1]); continue; }
        if (preg_match('/^\s*Total\s+\$?\s*(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $out['total'] = wash_money_val($m[1]); continue; }
        if (preg_match('/^\s*(\S.*?)\s{2,}(\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)\s+(?:[A-Za-z]{2,4}\s*\d*%?\s+)?\$\s*(-?[\d,]+\.\d{2})\s*$/', $l, $m)) {
            $act = trim($m[1]); $isFuel = (bool)preg_match('/fuel|surcharge/i', $act);
            $row = ['activity' => $act, 'desc' => '', 'qty' => (float)$m[2], 'rate' => (float)$m[3], 'amount' => wash_money_val($m[4]), 'units' => [], 'assetType' => 'Truck'];
            if ($isFuel) { $row['fuel'] = true; $out['fuel'] = ($out['fuel'] ?? 0) + $row['amount']; }
            elseif (!preg_match('/axle|brush|rain|engine|aluminum|polish|wax|degreas|citrus\s+only/i', $act) && preg_match('/tractor|truck/i', $act) && !$gotTruck) { $gotTruck = true; if ($truck !== '') $row['units'] = [$truck]; }   // "Tractor / Trailer (Conventional)": the tractor wash
            elseif (!preg_match('/axle|brush|rain|engine|aluminum|polish|wax|degreas/i', $act) && preg_match('/trailer/i', $act) && !$gotTrailer) { $gotTrailer = true; $row['assetType'] = 'Trailer'; if ($trailer !== '') $row['units'] = [$trailer]; }   // the trailer wash
            else $row['addon'] = true;   // extra axles, brushing, Rain X, engine wash: priced extras on a unit above
            $out['rows'][] = $row; continue;
        }
    }
    if (!$gotTruck && !$gotTrailer) foreach ($out['rows'] as $i => $r) { if (empty($r['fuel'])) { unset($out['rows'][$i]['addon']); break; } }   // no line says tractor or trailer: the first one is the wash
    if ($out['subtotal'] === null && $out['rows']) { $s2 = 0.0; foreach ($out['rows'] as $r) $s2 += $r['amount']; $out['subtotal'] = $s2; }
    if ($out['total'] === null && $out['subtotal'] !== null) $out['total'] = round($out['subtotal'] + ($out['tax'] ?? 0), 2);
    return $out;
}

/**
 * Rai Mobile Wash: "INVOICE # 840", "INVOICE DATE 20/09/2026", then one line per wash with the units joined by equals signs and the amount
 * ("TRUCK WASH=2354=2653=2361=$135.00   135.00"), then Subtotal, hst 13.0% and TOTAL.
 */
function wash_pdf_parse_equals(string $text): array {
    $t = str_replace(["\r\n", "\r"], "\n", explode("\f", $text)[0]);
    $out = ['vendorText' => '', 'number' => '', 'date' => '', 'dueDate' => '', 'serviceDates' => [], 'subtotal' => null, 'fuel' => null, 'tax' => null, 'total' => null, 'rows' => []];
    foreach (explode("\n", $t) as $l) { $l = trim($l); if ($l !== '' && !preg_match('/^invoice$/i', $l)) { $out['vendorText'] = trim(preg_replace('/\s{2,}.*$/', '', $l)); break; } }
    if (preg_match('/INVOICE\s*(?:#|No\.?|Number)\s*:?\s*([A-Za-z0-9\-]+)/i', $t, $m)) $out['number'] = $m[1];
    if (preg_match('/INVOICE\s+DATE\s*:?\s*(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{4}-\d{2}-\d{2})/i', $t, $m)) $out['date'] = wash_parse_date($m[1]);
    $mv = function ($x) { return wash_money_val($x); };
    foreach (explode("\n", $t) as $l) {
        if (preg_match('/^\s*(.*?WASH.*?)((?:\s*=\s*\d+[A-Za-z]{0,2})+)\s*=?\s*\$?\s*[\d,]*\.?\d*\s+(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) {
            $units = array_values(array_filter(array_map(function ($u) { return strtoupper(trim($u)); }, explode('=', $m[2])), 'strlen'));
            $amt = $mv($m[3]); $n = count($units);
            $out['rows'][] = ['activity' => trim($m[1]), 'desc' => '', 'qty' => $n, 'rate' => $n ? round($amt / $n, 2) : $amt, 'amount' => $amt, 'units' => $units, 'assetType' => preg_match('/trailer/i', $m[1]) ? 'Trailer' : 'Truck'];
            continue;
        }
        if (preg_match('/^\s*fuel\b.*?(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $a = $mv($m[1]); $out['fuel'] = ($out['fuel'] ?? 0) + $a; $out['rows'][] = ['activity' => 'Fuel surcharge', 'desc' => '', 'qty' => 1, 'rate' => $a, 'amount' => $a, 'units' => [], 'assetType' => 'Truck', 'fuel' => true]; continue; }
        if (preg_match('/^\s*SUB\s*-?\s*TOTAL\b.*?(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $out['subtotal'] = $mv($m[1]); continue; }
        if (preg_match('/^\s*(?:hst|gst)\b.*?(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $out['tax'] = ($out['tax'] ?? 0) + $mv($m[1]); continue; }
        if (preg_match('/^\s*TOTAL\b.*?(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $out['total'] = $mv($m[1]); continue; }
    }
    if ($out['subtotal'] === null && $out['rows']) { $s2 = 0.0; foreach ($out['rows'] as $r) $s2 += $r['amount']; $out['subtotal'] = $s2; }
    if ($out['total'] === null && $out['subtotal'] !== null) $out['total'] = round($out['subtotal'] + ($out['tax'] ?? 0), 2);
    return $out;
}

/**
 * Lavage Multi (Quebec, French): "Facture 118559", "Date Facturée : 31-01-2022", then lines "02-01-2022  4609  1  CAMION  9.25 $  9.25$" (work date, work ticket
 * number, quantity, description, price, total), then Total, Tps 5% and Tvq 9.975%, and the final Total. The truck numbers are not in the text: they are handwritten on the
 * work tickets (the picture PDF in the same email), so the units are keyed on the Import card.
 */
function wash_pdf_parse_multi(string $text): array {
    $t = str_replace(["\r\n", "\r"], "\n", explode("\f", $text)[0]);
    $out = ['vendorText' => '', 'number' => '', 'date' => '', 'dueDate' => '', 'serviceDates' => [], 'subtotal' => null, 'fuel' => null, 'tax' => null, 'total' => null, 'rows' => []];
    $out['vendorText'] = preg_match('/lavage\s*multi/i', $text) ? 'Lavage Multi' : '';
    if ($out['vendorText'] === '') foreach (explode("\n", $t) as $l) { if (trim($l) !== '') { $out['vendorText'] = trim(preg_replace('/\s{2,}.*$/', '', trim($l))); break; } }
    if (preg_match('/Facture\s+(\d+)/i', $t, $m)) $out['number'] = $m[1];
    if (preg_match('/Date\s+Factur\S*\s*:?\s*(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/iu', $t, $m)) $out['date'] = wash_parse_date($m[1]);
    $money = function ($s) { return (float)str_replace([',', ' '], ['.', ''], preg_replace('/[^\d,.\-]/', '', $s)); };
    $totals = [];
    foreach (explode("\n", $t) as $l) {
        if (preg_match('/^\s*(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})\s+(\d+)\s+(\d+)\s+(.+?)\s{2,}(\d[\d ,.]*)\s*\$\s+(\d[\d ,.]*)\s*\$/u', $l, $m)) {
            $d = wash_parse_date($m[1]); if ($d && !in_array($d, $out['serviceDates'], true)) $out['serviceDates'][] = $d;
            $desc = trim($m[4]);
            $out['rows'][] = ['activity' => $desc, 'desc' => 'Bon de travail ' . $m[2], 'date' => $d, 'ticket' => $m[2], 'qty' => (float)$m[3], 'rate' => $money($m[5]), 'amount' => $money($m[6]), 'units' => [],
                              'assetType' => preg_match('/remorque|semi|trailer|citerne/i', $desc) ? 'Trailer' : 'Truck'];
            continue;
        }
        if (preg_match('/^\s*Tps\b.*?(\d[\d ,.]*)\s*\$\s*$/i', $l, $m)) { $out['tax'] = ($out['tax'] ?? 0) + $money($m[1]); continue; }
        if (preg_match('/^\s*Tvq\b.*?(\d[\d ,.]*)\s*\$\s*$/i', $l, $m)) { $out['tax'] = ($out['tax'] ?? 0) + $money($m[1]); continue; }
        if (preg_match('/^\s*Total\s+(\d[\d ,.]*)\s*\$\s*$/i', $l, $m)) $totals[] = $money($m[1]);
    }
    if ($totals) { $out['subtotal'] = $totals[0]; if (count($totals) > 1) $out['total'] = end($totals); }
    if ($out['subtotal'] === null && $out['rows']) { $s2 = 0.0; foreach ($out['rows'] as $r) $s2 += $r['amount']; $out['subtotal'] = $s2; }
    if ($out['tax'] !== null) $out['tax'] = round($out['tax'], 2);
    if ($out['total'] === null && $out['subtotal'] !== null) $out['total'] = round($out['subtotal'] + ($out['tax'] ?? 0), 2);
    return $out;
}

/**
 * Simple layout (Craig's Mobile Wash): a "Date / Invoice #" box, then one description line that lists the unit numbers ("... tankers #510, 502, 501,
 * 210-211") with a single amount at the right (288.00T), then GST/HST and Total. A range such as 210-211 means every unit in it.
 */
function wash_pdf_parse_simple(string $text): array {
    $t = str_replace(["\r\n", "\r"], "\n", explode("\f", $text)[0]);
    $out = ['vendorText' => '', 'number' => '', 'date' => '', 'dueDate' => '', 'serviceDates' => [], 'subtotal' => null, 'fuel' => null, 'tax' => null, 'total' => null, 'rows' => []];
    foreach (explode("\n", $t) as $l) { if (trim($l) !== '') { $out['vendorText'] = trim(preg_replace('/\s*[\[\|].*$/', '', preg_replace('/\s{2,}.*$/', '', trim($l)))); break; } }
    // the Date / Invoice # box: a date and the number next to it (a picture read by OCR can put other characters between them)
    if (preg_match('/(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})[^\w\n]{0,6}([A-Za-z0-9\-]{3,10})\b/', $t, $m) && preg_match('/\d/', $m[2])) { $out['date'] = wash_parse_date($m[1]); $out['number'] = $m[2]; }
    elseif (preg_match('/Invoice\s*(?:#|No\.?)\s*:?\s*([A-Za-z0-9\-]+)/i', $t, $m)) $out['number'] = $m[1];
    $inTable = false; $desc = []; $amount = null; $started = false;
    foreach (explode("\n", $t) as $l) {
        $l = preg_replace('/^[\s\|\!\[\]_\-=~]+/', '', $l);   // box-drawing lines come out of OCR as stray characters
        if (preg_match('/\bDescription\s+Amount\b/', $l)) { $inTable = true; continue; }
        if (preg_match('/\b(?:GST\s*\/?\s*HST|HST|GST)\b(?!\s*(?:#|Reg|No))[^\d\n]*(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $inTable = false; $out['tax'] = ($out['tax'] ?? 0) + wash_money_val($m[1]); continue; }
        if (preg_match('/\bTotal\b[^\d\n]*\$?\s*(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $inTable = false; $out['total'] = wash_money_val($m[1]); continue; }
        if (!$inTable && !$started && preg_match('/#\s*\d{2,}/', $l)) $inTable = true;   // no Description header was read: start at the line that lists the units
        if (!$inTable || trim($l) === '' || preg_match('/Business\s+Number|Registration|GST\s*#|HST\s*#|Please\s+enclose|Thank\s+you|your\s+payment/i', $l)) {
            if ($started && trim($l) !== '' && !preg_match('/Business\s+Number|Please\s+enclose|Thank\s+you|your\s+payment|Registration/i', $l) === false) $inTable = false;
            continue;
        }
        $started = true;
        if ($amount === null && preg_match('/(-?[\d,]+\.\d{2})\s*[A-Za-z]?\s*$/', $l, $m)) { $amount = wash_money_val($m[1]); $l = preg_replace('/\s*-?[\d,]+\.\d{2}\s*[A-Za-z]?\s*$/', '', $l); }
        if ($desc && !(preg_match_all('/\b\d{2,5}\b/', $l) >= 3 && !preg_match('/[A-Za-z]{4,}/', $l))) { $inTable = false; continue; }   // a wrapped line of unit numbers (OCR may add stray characters)   // after the first line only more unit numbers belong to the item
        $desc[] = trim($l);
    }
    $d = trim(preg_replace('/\s+/', ' ', implode(' ', $desc)));
    $list = preg_match('/#\s*(\d.*)$/', $d, $m) ? $m[1] : $d;   // the unit numbers follow the first #
    // OCR can glue the box's left edge onto the first number of a wrapped line ("1292" for 292): when the other numbers are 3 digits, drop a lone leading 1
    $list = preg_replace_callback('/(?<=\s)1(\d{3})(?=\s*[,.]\s*\d{3}\b)/', function ($m) use ($list) { return preg_match_all('/\b\d{3}\b/', $list) >= 5 ? $m[1] : $m[0]; }, $list);
    $units = [];
    if (preg_match_all('/\b(\d{1,5})(?:\s*-\s*(\d{1,5}))?\b/', $list, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $x) {
            $a = (int)$x[1]; $b = isset($x[2]) && $x[2] !== '' ? (int)$x[2] : $a;
            if ($b < $a || $b - $a > 30) $b = $a;   // not a sensible range
            for ($u = $a; $u <= $b; $u++) $units[(string)$u] = 1;
        }
    }
    $units = array_map('strval', array_keys($units));
    if ($amount !== null) {
        $n = count($units);
        $out['rows'][] = ['activity' => preg_replace('/\s*#.*$/', '', $d), 'desc' => $d, 'qty' => $n, 'rate' => $n ? round($amount / $n, 2) : $amount, 'amount' => $amount, 'units' => $units,
                          'assetType' => preg_match('/trailer|tanker/i', $d) ? 'Trailer' : 'Truck'];
        $out['subtotal'] = $amount;
    }
    if ($out['tax'] === null && $out['subtotal'] !== null && $out['total'] !== null && $out['total'] > $out['subtotal']) $out['tax'] = round($out['total'] - $out['subtotal'], 2);   // the tax line may not have been read
    return $out;
}

/**
 * Itemized layout (HydraForce Power Washing): "ACTIVITY QTY RATE TAX AMOUNT". Each item line is activity, quantity, rate, tax code, amount; the unit
 * numbers follow it one per line, and the fuel surcharge is its own item. The wash date is in the PROJECT line ("Fleet Wash: Oct. 17, 2026").
 */
function wash_pdf_parse_itemized(string $text): array {
    $t = str_replace(["\r\n", "\r"], "\n", explode("\f", $text)[0]);
    $out = ['vendorText' => '', 'number' => '', 'date' => '', 'dueDate' => '', 'serviceDates' => [], 'subtotal' => null, 'fuel' => null, 'tax' => null, 'total' => null, 'rows' => []];
    foreach (explode("\n", $t) as $l) { if (trim($l) !== '') { $out['vendorText'] = trim(preg_replace('/\s{2,}.*$/', '', trim($l))); break; } }
    if (preg_match('/INVOICE\s*(?:#|No\.?|Number)\s*:?\s*([A-Za-z0-9\-]+)/i', $t, $m)) $out['number'] = $m[1];
    if (preg_match('/(?<!DUE )\bDATE\s+(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{4}-\d{2}-\d{2}|[A-Z][a-z]{2,8}\.?\s+\d{1,2},?\s*\d{4})/', $t, $m)) $out['date'] = wash_parse_date($m[1]);
    if (preg_match('/DUE\s+DATE\s+(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{4}-\d{2}-\d{2}|[A-Z][a-z]{2,8}\.?\s+\d{1,2},?\s*\d{4})/i', $t, $m)) $out['dueDate'] = wash_parse_date($m[1]);
    if (preg_match('/PROJECT\s*\n\s*([^\n]*?)\s*\n/i', $t, $m) && preg_match('/([A-Z][a-z]{2,8}\.?\s+\d{1,2},?\s*\d{4}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})/', $m[1], $d)) { $sd = wash_parse_date($d[1]); if ($sd) $out['serviceDates'][] = $sd; }
    $prev = null; $inTable = false;
    foreach (explode("\n", $t) as $l) {
        if (preg_match('/ACTIVITY\s+QTY\s+RATE/', $l)) { $inTable = true; continue; }
        if (!$inTable) continue;
        if (preg_match('/^\s*SUB\s*-?\s*TOTAL\b/i', $l)) { $prev = null; if (preg_match_all('/(-?[\d,]+\.\d{2})/', $l, $mm)) $out['subtotal'] = wash_money_val(end($mm[1])); continue; }
        if (preg_match('/^\s*(?:BALANCE\s+DUE|TAX\s+SUMMARY)/i', $l)) { $prev = null; $inTable = false; continue; }   // the tax summary below repeats the tax and net amounts
        if (preg_match('/^\s*RECEIVER\s+GENERAL\b.*?(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $prev = null; $out['tax'] = ($out['tax'] ?? 0) + wash_money_val($m[1]); continue; }   // Done-Rite: the 13% line
        if (preg_match('/^\s*(HST|GST)\b.*?(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) { $prev = null; $out['tax'] = ($out['tax'] ?? 0) + wash_money_val($m[2]); continue; }
        if (preg_match('/^\s*TOTAL\b/i', $l) && preg_match_all('/(-?[\d,]+\.\d{2})/', $l, $mm)) { $prev = null; $out['total'] = wash_money_val(end($mm[1])); continue; }
        if (preg_match('/^\s*(\S.*?)\s{2,}(\d+(?:\.\d+)?)\s+(-?[\d,]+\.\d{2})\s+(?:[A-Za-z]{2,4}(?:\s+[A-Z]{2})?\s+)?(-?[\d,]+\.\d{2})\s*$/', $l, $m)) {
            $act = trim(preg_replace('/\s+/', ' ', $m[1]));
            $rowDate = '';
            if (preg_match('/^(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{4}-\d{2}-\d{2})\s+(.+)$/', $act, $dm)) { $rowDate = wash_parse_date($dm[1]); $act = trim($dm[2]); if ($rowDate && !in_array($rowDate, $out['serviceDates'], true)) $out['serviceDates'][] = $rowDate; }   // a date column in front of the activity
            $row = ['activity' => $act, 'desc' => '', 'date' => $rowDate, 'qty' => (float)$m[2], 'rate' => wash_money_val($m[3]), 'amount' => wash_money_val($m[4]), 'units' => [], 'assetType' => preg_match('/trailer/i', $act) ? 'Trailer' : 'Truck'];
            if (preg_match('/fuel|surcharge/i', $act)) { $row['fuel'] = true; $out['fuel'] = ($out['fuel'] ?? 0) + $row['amount']; }
            $out['rows'][] = $row; $prev = count($out['rows']) - 1; continue;
        }
        if ($prev !== null && trim($l) !== '') {
            if (preg_match('/^\s*(\d{1,5}[A-Za-z]{0,2})\s*$/', $l, $m)) $out['rows'][$prev]['units'][] = strtoupper($m[1]);   // a unit number on its own line
            elseif (preg_match('/^\s*\d{1,5}[A-Za-z]{0,2}(?:\s*[-,\/]\s*\d{1,5}[A-Za-z]{0,2})+\s*$/', $l)) {   // several units on one line: 2051-2501-160-2054
                $tk = preg_split('/\s*[-,\/]\s*/', trim($l)); $qn = (int)round($out['rows'][$prev]['qty']);
                if (count($tk) === 2 && ctype_digit($tk[0]) && ctype_digit($tk[1]) && (int)$tk[1] > (int)$tk[0] && (int)$tk[1] - (int)$tk[0] + 1 === $qn && $qn > 2) { for ($u = (int)$tk[0]; $u <= (int)$tk[1]; $u++) $out['rows'][$prev]['units'][] = (string)$u; }   // a range that matches the count
                else foreach ($tk as $u) $out['rows'][$prev]['units'][] = strtoupper($u);
            }
            elseif (!preg_match('/^\s*\$?[\d,]+\.\d{2}\s*$/', $l)) $out['rows'][$prev]['desc'] = trim($out['rows'][$prev]['desc'] . ' ' . trim($l));
        }
    }
    if ($out['subtotal'] === null && $out['rows']) { $t2 = 0.0; foreach ($out['rows'] as $r) $t2 += $r['amount']; $out['subtotal'] = $t2; }
    if ($out['tax'] === null && $out['total'] !== null && $out['subtotal'] !== null && $out['total'] > $out['subtotal']) $out['tax'] = round($out['total'] - $out['subtotal'], 2);
    return $out;
}

/**
 * Service-order layout (Professional Mobile Wash): page 1 has "Invoice No.:", "Date:", item lines (Item No. / Unit / Quantity / Description / Tax /
 * Unit Price / Amount) with the fuel surcharge as its own item, Subtotal, HST and Total Amount. The units are NOT on that page: page 2 is a roster of
 * the trucks ("UNIT# MAKE HOW OFTEN WASHED BY"), and which ones were washed is marked by hand, so the roster is returned as candidates for the person to tick.
 */
function wash_pdf_parse_service(string $text): array {
    $pages = explode("\f", $text);
    $p1 = str_replace(["\r\n", "\r"], "\n", $pages[0]);
    $out = ['vendorText' => '', 'number' => '', 'date' => '', 'dueDate' => '', 'serviceDates' => [], 'subtotal' => null, 'fuel' => null, 'tax' => null, 'total' => null, 'rows' => [], 'roster' => []];
    foreach (explode("\n", $p1) as $l) { if (trim($l) !== '') { $out['vendorText'] = trim(preg_replace('/\s{2,}.*$/', '', trim($l))); break; } }
    if (preg_match('/Invoice\s*(?:No\.?|#|Number)\s*:?\s*([A-Za-z0-9\-]+)/i', $p1, $m)) $out['number'] = $m[1];
    if (preg_match('/\bDate\s*:?\s*([A-Z][a-z]{2,8}\.?\s+\d{1,2},?\s*\d{4}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}|\d{4}-\d{2}-\d{2})/', $p1, $m)) $out['date'] = wash_parse_date($m[1]);
    $prev = null; $inTable = false;
    foreach (explode("\n", $p1) as $l) {
        if (preg_match('/Item\s+No\.?\s+Unit\s+Quantity/i', $l)) { $inTable = true; continue; }
        if (preg_match('/^\s*(\S{2,14})\s+([A-Za-z]+)\s+(\d+(?:\.\d+)?)\s+(.+?)\s+(?:([A-Z])\s+)?(-?[\d,]+\.\d{2})\s+(-?[\d,]+\.\d{2})\s*$/', $l, $m)) {
            $act = trim(preg_replace('/\s+/', ' ', $m[4]));
            $row = ['activity' => $act, 'desc' => $m[1], 'qty' => (float)$m[3], 'rate' => wash_money_val($m[6]), 'amount' => wash_money_val($m[7]), 'units' => [],
                    'assetType' => preg_match('/trailer|^TRL/i', $act . ' ' . $m[1]) ? 'Trailer' : 'Truck'];
            if (preg_match('/fuel|surcharge|^FSCHG/i', $act . ' ' . $m[1])) { $row['fuel'] = true; $out['fuel'] = ($out['fuel'] ?? 0) + $row['amount']; }
            $out['rows'][] = $row; $prev = count($out['rows']) - 1;
            continue;
        }
        if ($inTable && $prev !== null && !preg_match('/Sub\s*-?\s*total|^\s*H\s*-|^\s*(HST|GST)\b|Total|Amount\s+(Paid|Owing)/i', $l) && trim($l) !== '' && preg_match('/^\s{10,}\S/', $l)) {
            $out['rows'][$prev]['activity'] .= ' ' . trim(preg_replace('/\s+/', ' ', $l));   // a description that wrapped onto the next line
            continue;
        }
        if (preg_match('/^\s*Sub\s*-?\s*total\b/i', $l)) $prev = null;
        if (preg_match('/^\s*Sub\s*-?\s*total\b/i', $l) && preg_match_all('/(-?[\d,]+\.\d{2})/', $l, $mm)) $out['subtotal'] = wash_money_val(end($mm[1]));
        elseif (preg_match('/^\s*(HST|GST)\s+(-?[\d,]+\.\d{2})\s*$/i', $l, $m)) $out['tax'] = ($out['tax'] ?? 0) + wash_money_val($m[2]);
        elseif (preg_match('/^\s*Total\s+Amount\b/i', $l) && preg_match_all('/(-?[\d,]+\.\d{2})/', $l, $mm)) $out['total'] = wash_money_val(end($mm[1]));
    }
    if ($out['subtotal'] === null && $out['rows']) { $t = 0.0; foreach ($out['rows'] as $r) $t += $r['amount']; $out['subtotal'] = $t; }
    // the roster page(s): UNIT# MAKE HOW OFTEN; stop at the "invoice separately" block, which is another company's units
    for ($i = 1; $i < count($pages); $i++) {
        foreach (explode("\n", str_replace("\r", '', $pages[$i])) as $l) {
            if (preg_match('/INVOICE\s+SEPARATELY/i', $l)) break;
            if (preg_match('/^\s*(\d{2,5}[A-Za-z]{0,2})\s+([A-Za-z][A-Za-z\-]*(?:\s[A-Za-z][A-Za-z\-]*)?)\s{2,}(Weekly|Monthly|Daily|Bi-?weekly|Do not wash|Every\s+\d+\s+\w+|As needed)\b/i', $l, $m))
                $out['roster'][] = ['unit' => strtoupper($m[1]), 'make' => trim($m[2]), 'often' => trim($m[3]), 'noWash' => (bool)preg_match('/do not wash/i', $m[3])];
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------------------------------
// Outlook .msg files: a .msg is an OLE "compound file". This reads just enough of it to pull out the attachments, so a PDF
// invoice can be scanned straight from the e-mail it came in. No extension or outside program is needed.
// ---------------------------------------------------------------------------------------------------------------------

/** Every attachment of an Outlook .msg as [['name' => string, 'data' => string], ...]; [] when there are none; null when it is not a .msg / compound file. */
function wash_msg_attachments(string $b, int $maxFiles = 30): ?array {
    if (strlen($b) < 512 || substr($b, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") return null;
    $u16 = function ($o) use ($b) { return ord($b[$o]) | (ord($b[$o + 1]) << 8); };
    $u32 = function ($o) use ($b) { return ord($b[$o]) | (ord($b[$o + 1]) << 8) | (ord($b[$o + 2]) << 16) | (ord($b[$o + 3]) << 24); };
    $ss = 1 << $u16(0x1E); $mss = 1 << $u16(0x20);
    if ($ss !== 512 && $ss !== 4096) return null;
    $len = strlen($b); $END = 0xFFFFFFFE; $FREE = 0xFFFFFFFF;
    $sector = function ($n) use ($b, $ss, $len) { $o = ($n + 1) * $ss; return $o + $ss <= $len ? substr($b, $o, $ss) : substr($b, $o); };
    // FAT: the sector numbers listed in the header DIFAT (and any extra DIFAT sectors)
    $fatSecs = []; for ($i = 0; $i < 109; $i++) { $v = $u32(0x4C + $i * 4); if ($v !== $FREE && $v !== $END) $fatSecs[] = $v; }
    $d = $u32(0x44); $nd = $u32(0x48); $guard = 0;
    while ($d !== $END && $d !== $FREE && $nd-- > 0 && $guard++ < 10000) {
        $sec = $sector($d); $per = $ss / 4 - 1;
        for ($i = 0; $i < $per; $i++) { $v = ord($sec[$i * 4]) | (ord($sec[$i * 4 + 1]) << 8) | (ord($sec[$i * 4 + 2]) << 16) | (ord($sec[$i * 4 + 3]) << 24); if ($v !== $FREE && $v !== $END) $fatSecs[] = $v; }
        $d = ord($sec[$per * 4]) | (ord($sec[$per * 4 + 1]) << 8) | (ord($sec[$per * 4 + 2]) << 16) | (ord($sec[$per * 4 + 3]) << 24);
    }
    $fat = [];
    foreach ($fatSecs as $fs) { $sec = $sector($fs); for ($i = 0; $i + 4 <= strlen($sec); $i += 4) $fat[] = unpack('V', substr($sec, $i, 4))[1]; }
    $chain = function ($start, $table) use ($END) { $out = []; $seen = 0; $n = $start; while ($n < 0xFFFFFFFA && isset($table[$n]) && $seen++ < 2000000) { $out[] = $n; $n = $table[$n]; } return $out; };
    $readFat = function ($start, $size) use ($chain, $fat, $sector, $ss) { $s = ''; foreach ($chain($start, $fat) as $n) $s .= $sector($n); return $size === null ? $s : substr($s, 0, $size); };
    $dir = $readFat($u32(0x30), null);
    $ents = [];
    for ($o = 0; $o + 128 <= strlen($dir); $o += 128) {
        $nl = unpack('v', substr($dir, $o + 64, 2))[1]; $type = ord($dir[$o + 66]);
        $name = $type ? mb_convert_encoding(substr($dir, $o, max(0, $nl - 2)), 'UTF-8', 'UTF-16LE') : '';
        $q = unpack('Vleft/Vright/Vchild', substr($dir, $o + 68, 12)); $st = unpack('Vstart/Vsize', substr($dir, $o + 116, 8));
        $ents[] = ['name' => $name, 'type' => $type, 'left' => $q['left'], 'right' => $q['right'], 'child' => $q['child'], 'start' => $st['start'], 'size' => $st['size']];
    }
    if (!$ents || $ents[0]['type'] !== 5) return null;
    // the mini stream (small streams live inside it) and its FAT
    $cutoff = $u32(0x38) ?: 4096;
    $mini = $readFat($ents[0]['start'], $ents[0]['size']);
    $miniFat = []; $mf = $readFat($u32(0x3C), null); for ($i = 0; $i + 4 <= strlen($mf); $i += 4) $miniFat[] = unpack('V', substr($mf, $i, 4))[1];
    $stream = function ($e) use ($cutoff, $mini, $miniFat, $chain, $readFat, $mss) {
        if ($e['size'] < $cutoff) { $s = ''; foreach ($chain($e['start'], $miniFat) as $n) $s .= substr($mini, $n * $mss, $mss); return substr($s, 0, $e['size']); }
        return $readFat($e['start'], $e['size']);
    };
    $kids = function ($idx) use (&$ents) {   // in-order walk of the sibling tree under a storage
        $out = []; $stack = []; $n = $ents[$idx]['child']; $guard = 0;
        while ($guard++ < 100000) {
            while ($n !== 0xFFFFFFFF && isset($ents[$n]) && $guard++ < 100000) { $stack[] = $n; $n = $ents[$n]['left']; }
            if (!$stack) break;
            $n = array_pop($stack); $out[] = $n; $n = $ents[$n]['right'];
        }
        return $out;
    };
    $text = function ($e, $isUni) use ($stream) { $s = $stream($e); $s = $isUni ? mb_convert_encoding($s, 'UTF-8', 'UTF-16LE') : mb_convert_encoding($s, 'UTF-8', 'Windows-1252'); return trim(str_replace("\0", '', $s)); };
    $files = [];
    foreach ($kids(0) as $i) {
        if ($ents[$i]['type'] !== 1 || strpos($ents[$i]['name'], '__attach_version1.0_') !== 0) continue;
        $data = null; $name = '';
        foreach ($kids($i) as $j) {
            $e = $ents[$j]; if ($e['type'] !== 2) continue; $nm = strtoupper($e['name']);
            if ($nm === '__SUBSTG1.0_37010102') $data = $stream($e);
            elseif ($nm === '__SUBSTG1.0_3707001F' || $nm === '__SUBSTG1.0_3707001E') $name = $text($e, substr($nm, -1) === 'F');
            elseif ($name === '' && ($nm === '__SUBSTG1.0_3704001F' || $nm === '__SUBSTG1.0_3704001E')) $name = $text($e, substr($nm, -1) === 'F');
        }
        if ($data !== null) $files[] = ['name' => $name !== '' ? $name : 'attachment', 'data' => $data];
        if (count($files) >= $maxFiles) break;
    }
    return $files;
}

// ---------------------------------------------------------------------------------------------------------------------
// Vendor rates over time: work out the price per wash each vendor was charging from its invoices, and where it changed.
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Steps in the price per wash for ONE vendor and rate type. $points = [['d' => 'YYYY-MM-DD' (first wash on the invoice), 'rate' => price per unit], ...] in any order.
 * A step is a run of invoices charging the same rate (within 1 cent). A run of a single invoice that is followed by a run of the same rate as the one
 * before it is treated as a one-off (a short invoice, a keying slip) and folded in; a lone last invoice is kept as a possible new increase.
 * Returns [['from' => date or null for the first step, 'rate' => float, 'invoices' => int, 'min' => float, 'max' => float, 'last' => date], ...] oldest first.
 */
function wash_rate_steps(array $points): array {
    usort($points, function ($a, $b) { return strcmp($a['d'], $b['d']); });
    $runs = [];
    foreach ($points as $p) {
        $r = round((float)$p['rate'], 2);
        $k = count($runs) - 1;
        if ($k >= 0 && abs($runs[$k]['rate'] - $r) <= 0.011) { $runs[$k]['n']++; $runs[$k]['vals'][] = $r; $runs[$k]['last'] = $p['d']; }
        else $runs[] = ['from' => $p['d'], 'rate' => $r, 'n' => 1, 'vals' => [$r], 'last' => $p['d']];
    }
    // fold one-off runs that sit between two runs of the same rate
    $changed = true;
    while ($changed) {
        $changed = false;
        for ($i = 1; $i < count($runs) - 1; $i++) {
            if ($runs[$i]['n'] === 1 && abs($runs[$i - 1]['rate'] - $runs[$i + 1]['rate']) <= 0.011) {
                $runs[$i - 1]['n'] += 1 + $runs[$i + 1]['n']; $runs[$i - 1]['vals'] = array_merge($runs[$i - 1]['vals'], $runs[$i]['vals'], $runs[$i + 1]['vals']); $runs[$i - 1]['last'] = $runs[$i + 1]['last'];
                array_splice($runs, $i, 2); $changed = true; break;
            }
        }
    }
    // a one-off at the very start that differs from the run after it is dropped too
    if (count($runs) > 1 && $runs[0]['n'] === 1 && count($runs) > 2) array_shift($runs);
    $out = [];
    foreach ($runs as $i => $r) {
        $cnt = array_count_values(array_map(function ($v) { return number_format($v, 2, '.', ''); }, $r['vals'])); arsort($cnt);
        $out[] = ['from' => $i === 0 ? null : $r['from'], 'rate' => (float)key($cnt), 'invoices' => $r['n'], 'min' => min($r['vals']), 'max' => max($r['vals']), 'first' => $r['from'], 'last' => $r['last']];
    }
    return $out;
}

/** Vendors that have a Bunk rate (a Bunk row on the Vendor rates tab or a Bunk rate on the vendor). Any other vendor prices a bunk truck at its Truck rate,
 *  so its bunk trucks are shown as Truck. Returns [VendorName => true]. */
function wash_bunk_vendors(PDO $pdo): array {
    $out = [];
    foreach (["SELECT v.VendorName FROM dbo.WashVendor v WHERE EXISTS (SELECT 1 FROM dbo.WashVendorRate r WHERE r.VendorID = v.VendorID AND r.RateClass = 'Bunk')",
              "SELECT v.VendorName FROM dbo.WashVendor v WHERE v.BunkRate IS NOT NULL"] as $sql) {
        try { foreach ($pdo->query($sql)->fetchAll() as $r) $out[trim((string)$r['VendorName'])] = true; } catch (Throwable $e) { }
    }
    return $out;
}

