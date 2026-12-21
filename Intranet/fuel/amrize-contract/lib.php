<?php
/**
 * FCA fuel prices as the Amrize contract counts them. The fuel import stores one dbo.FuelPrice row per FCA week (Location 'FCA Weekly', StartDate a Monday,
 * Price in $/L). A week runs Monday to Sunday and counts towards EVERY month it touches: the week starting Mon Sep 28 covers Sep 28 to Oct 4, so it counts in
 * September. The price used for a month's orders is the average of the weeks that touch the PREVIOUS month: the October rate is the September average
 * (weeks of Aug 31, Sep 7, 14, 21 and 28 = 212.4, 209.9, 223.2, 230.7, 242.8, average 223.8 cents).
 */
/** [[StartDate 'Y-m-d', price $/L], ...] oldest first. */
function fca_weeks(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT CONVERT(varchar(10), StartDate, 120) AS S, Price FROM dbo.FuelPrice WHERE Location = 'FCA Weekly' ORDER BY StartDate")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = [$r['S'], (float)$r['Price']];
    return $out;
}
/** The weeks that touch month $ym ('Y-m') and their average. 'partial' = the latest FCA week does not reach the end of the month yet, so the average is "so far". */
function fca_month(array $weeks, string $ym, string $rule = 'touch'): array {
    $first = $ym . '-01'; $last = date('Y-m-t', strtotime($first)); $in = [];
    foreach ($weeks as $w) {
        $end = date('Y-m-d', strtotime($w[0] . ' +6 days'));
        if ($rule === 'wed') $hit = substr(date('Y-m-d', strtotime($w[0] . ' +2 days')), 0, 7) === $ym;     // the month the week's Wednesday falls in
        elseif ($rule === 'mon') $hit = substr($w[0], 0, 7) === $ym;                                       // the month the week starts in
        else $hit = $w[0] <= $last && $end >= $first;                                                      // any day of the week in the month
        if ($hit) $in[] = $w;
    }
    $avg = $in ? array_sum(array_column($in, 1)) / count($in) : null;
    $latest = $weeks ? date('Y-m-d', strtotime(end($weeks)[0] . ' +6 days')) : null;
    return ['avg' => $avg, 'weeks' => $in, 'partial' => $in && $latest < $last];
}
/** The weekly price in force on a day: the latest week starting on or before it. Null before the first week. */
function fca_week_price(array $weeks, string $day): ?float {
    $pv = null; foreach ($weeks as $w) { if ($w[0] <= $day) $pv = $w[1]; else break; } return $pv;
}
/** The rate month: orders picked up in $ym are priced at the average of the weeks that touch the month before. Returns fca_month() for that month plus 'basis' (that month). */
function fca_rate_month(array $weeks, string $ym, string $rule = 'touch'): array {
    $prev = date('Y-m', strtotime($ym . '-01 -1 month')); $r = fca_month($weeks, $prev, $rule); $r['basis'] = $prev; return $r;
}
