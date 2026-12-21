<?php
/* Shared helpers for the Telematics reports' multi-select filters. A multi value arrives as "a|b|c" (or "ALL"/empty = no filter). */
function tm_vals($raw): array {
    $o = [];
    foreach (explode('|', (string)$raw) as $x) {
        $x = trim($x);
        if ($x !== '' && strcasecmp($x, 'ALL') !== 0 && !in_array($x, $o, true)) $o[] = $x;
    }
    return array_slice($o, 0, 500);
}
/* " AND col IN (:p0,:p1,...)" and the bound values added to $params ('' when nothing is selected). */
function tm_in(string $col, array $vals, string $p, array &$params): string {
    if (!$vals) return '';
    $ph = [];
    foreach ($vals as $i => $v) { $k = ':' . $p . $i; $ph[] = $k; $params[$k] = $v; }
    return " AND $col IN (" . implode(',', $ph) . ")";
}
/* Rows whose driver belongs to one of the terminals (dbo.PNetDriverData holds the terminal per driver). */
function tm_term(string $col, array $terms, string $p, array &$params): string {
    if (!$terms) return '';
    $ph = [];
    foreach ($terms as $i => $v) { $k = ':' . $p . $i; $ph[] = $k; $params[$k] = $v; }
    return " AND $col IN (SELECT DriverIDAlpha FROM dbo.PNetDriverData WHERE Terminal IN (" . implode(',', $ph) . "))";
}
