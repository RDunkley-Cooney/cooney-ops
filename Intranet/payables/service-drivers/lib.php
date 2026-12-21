<?php
// Shared helpers for the Service Driver pages (invoice check and driver ID map).

/** Decimal hours (12.75) as h:mm (12:45). Blank for null. */
function sd_hm($dec, bool $signed = false): string {
    if ($dec === null || $dec === '') return '';
    $m = (int)round(((float)$dec) * 60);
    $neg = $m < 0; $m = abs($m);
    $s = intdiv($m, 60) . ':' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT);
    return ($neg ? '-' : ($signed && $m > 0 ? '+' : '')) . $s;
}
/** 'Mon, Aug 24, 2026' from a Y-m-d (or Y-m-d H:i:s) string. */
function sd_date($v, bool $withYear = true): string {
    if ($v === null || $v === '') return '';
    $t = strtotime((string)$v);
    return $t ? date($withYear ? 'D, M j, Y' : 'D, M j', $t) : (string)$v;
}
/** '6:30 PM' from a Y-m-d H:i:s string; ' +1' is added when it falls on a later day than $day (Y-m-d). */
function sd_time($v, ?string $day = null): string {
    if ($v === null || $v === '') return '';
    $t = strtotime((string)$v);
    if (!$t) return (string)$v;
    $s = date('g:i A', $t);
    if ($day !== null && date('Y-m-d', $t) > $day) $s .= ' +1';
    elseif ($day !== null && date('Y-m-d', $t) < $day) $s .= ' -1';
    return $s;
}
function sd_money($v): string {
    return ($v === null || $v === '') ? '' : '$' . number_format((float)$v, 2);
}
/** Pill for a [Check Status] value. */
function sd_status_pill(?string $s): string {
    $s = (string)$s;
    $cls = 'pill-unknown';
    if ($s === 'OK') $cls = 'pill-success';
    elseif ($s === 'Review') $cls = 'pill-failed';
    elseif ($s !== '') $cls = 'pill-nodata';
    return '<span class="pill ' . $cls . '"><span class="pill-dot" aria-hidden="true"></span>' . h($s === '' ? '-' : $s) . '</span>';
}
