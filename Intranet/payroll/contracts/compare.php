<?php
/**
 * Union Contracts: what changed between a contract and the one after it, clause by clause and word by word. Read only, no database.
 * Articles are matched by their title and clauses by their wording, because the numbers move from one contract to the next (overtime was 25.1 and is 24.1).
 * Only the wording counts: a new clause number, capitals, punctuation, line breaks and a changed reference to another clause number are not changes.
 */
require_once __DIR__ . '/../../includes/functions.php';
// Loaded by index.php, which has already called require_page_access(); this covers a direct request for the file. Not require_page_access() again: that would log the visit twice.
if (!user_can_access_page('payroll-contracts')) { http_response_code(403); exit('Not permitted'); }

/** The words of a clause: [as printed, as compared, starts a new line]. Punctuation on its own stays with the word before it. */
function ucd_words(string $body): array {
    $o = [];
    foreach (explode("\n", $body) as $para) {
        $nl = true;
        foreach (preg_split('/\s+/', trim($para), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $k = preg_replace('/[^a-z0-9$%.\/]/', '', strtolower($w)); $k = trim($k, './');
            if ($k === '' && $o && !$nl) { $o[count($o) - 1][0] .= ' ' . $w; continue; }
            $o[] = [$w, $k, $nl]; $nl = false;
        }
    }
    return $o;
}
/** Word by word: a list of [op, words], op = same | del (only in the old one) | add (only in the new one). 'same' holds [old word, new word] pairs. */
function ucd_diff(array $a, array $b): array {
    $n = count($a); $m = count($b); $s = 0; while ($s < $n && $s < $m && $a[$s][1] === $b[$s][1]) $s++;
    $e = 0; while ($e < $n - $s && $e < $m - $s && $a[$n - 1 - $e][1] === $b[$m - 1 - $e][1]) $e++;
    $x = array_slice($a, $s, $n - $s - $e); $y = array_slice($b, $s, $m - $s - $e); $p = count($x); $q = count($y);
    $ops = []; for ($i = 0; $i < $s; $i++) $ops[] = ['same', $a[$i], $b[$i]];
    $L = array_fill(0, $p + 1, null); $L[$p] = array_fill(0, $q + 1, 0);
    for ($i = $p - 1; $i >= 0; $i--) { $r = array_fill(0, $q + 1, 0); $d = $L[$i + 1]; $k = $x[$i][1]; for ($j = $q - 1; $j >= 0; $j--) $r[$j] = $k === $y[$j][1] ? $d[$j + 1] + 1 : max($d[$j], $r[$j + 1]); $L[$i] = $r; }
    $i = $j = 0;
    while ($i < $p || $j < $q) {
        if ($i < $p && $j < $q && $x[$i][1] === $y[$j][1]) $ops[] = ['same', $x[$i++], $y[$j++]];
        elseif ($i < $p && ($j >= $q || $L[$i + 1][$j] >= $L[$i][$j + 1])) $ops[] = ['del', $x[$i++]];
        else $ops[] = ['add', $y[$j++]];
    }
    for ($i = $e; $i > 0; $i--) $ops[] = ['same', $a[$n - $i], $b[$m - $i]];
    $g = []; foreach ($ops as $o) { if (!$g || $g[count($g) - 1][0] !== $o[0]) $g[] = [$o[0], []]; $g[count($g) - 1][1][] = $o[0] === 'same' ? [$o[1], $o[2]] : $o[1]; }
    // one or two words that happen to match in the middle of a rewritten sentence read better as part of the change
    $out = []; $D = []; $A = []; $flush = function () use (&$out, &$D, &$A) {
        $z = []; while ($D && $A && end($D)[1] === end($A)[1]) array_unshift($z, [array_pop($D), array_pop($A)]);   // the same words at the end are not part of it
        if ($D) $out[] = ['del', $D]; if ($A) $out[] = ['add', $A]; if ($z) $out[] = ['same', $z]; $D = $A = [];
    };
    foreach ($g as $i => $x) {
        if ($x[0] === 'del') $D = array_merge($D, $x[1]); elseif ($x[0] === 'add') $A = array_merge($A, $x[1]);
        elseif (count($x[1]) <= 2 && ($D || $A) && isset($g[$i + 1]) && !$x[1][0][1][2] && count($D) + count($A) > 3) { foreach ($x[1] as $w) { $D[] = $w[0]; $A[] = $w[1]; } }
        else { $flush(); $out[] = $x; }
    }
    $flush(); return $out;
}
/** Is there a change of wording in it? References to other clauses and articles move with the numbering, so a number after Article(s), clause or section does not count. */
function ucd_changed(array $ops): bool {
    $last = '';
    $n = count($ops);
    for ($i = 0; $i < $n; $i++) {
        [$op, $w] = $ops[$i];
        if ($op === 'same') { $last = $w[count($w) - 1][1][1]; continue; }
        $d = $op === 'del' ? $w : []; $a = $op === 'add' ? $w : []; if ($op === 'del' && isset($ops[$i + 1]) && $ops[$i + 1][0] === 'add') $a = $ops[++$i][1];
        $ref = count($d) === 1 && count($a) === 1 && preg_match('/^\d+(\.\d+)?$/', $d[0][1]) && preg_match('/^\d+(\.\d+)?$/', $a[0][1]) && preg_match('/^(articles?|clauses?|sections?|paragraphs?)$/', $last);
        if (!$ref && implode('', array_column($d, 1)) !== implode('', array_column($a, 1))) return true;   // "day-to- day" and "day-to-day" are the same words
    }
    return false;
}
/** How alike two clauses are, 0 to 1 (the words they share). */
function ucd_alike(array $a, array $b): float {
    if (!$a || !$b) return 0.0; $x = array_count_values(array_column($a, 1)); $n = 0; foreach (array_count_values(array_column($b, 1)) as $k => $c) $n += min($c, $x[$k] ?? 0);
    return 2 * $n / (count($a) + count($b));
}
/**
 * Compares two contracts ($clauses as index.php loads them) and returns them laid out like $base ('old' or 'new'):
 * [ article => ['title', 'section', 'n' => changes, 'c' => [ [no, other no, pay, page, state, ops] ]] ], state = same | changed | added | removed | none (nothing to compare with).
 */
function ucd_compare(array $old, array $new, string $base): array {
    $key = function (string $t) { return preg_replace('/[^a-z0-9]/', '', strtolower($t)); }; $W = ['old' => [], 'new' => []]; $C = ['old' => $old, 'new' => $new];
    foreach ($C as $s => $arts) foreach ($arts as $a => $x) foreach ($x['c'] as $n => $c) $W[$s][$a][$n] = ucd_words($c['body']);
    // articles: the same title, else the closest one
    $art = []; $used = []; foreach ($old as $a => $x) foreach ($new as $b => $y) if (!isset($used[$b]) && $key($x['title']) === $key($y['title'])) { $art[$a] = $b; $used[$b] = 1; break; }
    foreach ($old as $a => $x) if (!isset($art[$a])) { $best = null; $top = 72.0; foreach ($new as $b => $y) if (!isset($used[$b])) { similar_text($key($x['title']), $key($y['title']), $p); if ($p > $top) { $top = $p; $best = $b; } } if ($best !== null) { $art[$a] = $best; $used[$best] = 1; } }
    // clauses: the best match in the matching article, then anywhere (a clause that moved to another article)
    $pair = []; $back = [];
    $match = function (array $cand) use (&$pair, &$back) { usort($cand, function ($p, $q) { return $q[0] <=> $p[0]; }); foreach ($cand as $c) if (!isset($pair[$c[1]][$c[2]]) && !isset($back[$c[3]][$c[4]])) { $pair[$c[1]][$c[2]] = [$c[3], $c[4]]; $back[$c[3]][$c[4]] = [$c[1], $c[2]]; } };
    $tail = function (string $n) { return preg_replace('/^[A-Z0-9]+[.\-]/', '', preg_replace('/ .*$/', '', $n)) . preg_replace('/^\S+/', '', $n); };
    $cand = []; foreach ($art as $a => $b) foreach ($W['old'][$a] as $n => $w) foreach ($W['new'][$b] as $m => $v) { $s = ucd_alike($w, $v); $same = $tail((string)$n) === $tail((string)$m); if ($s >= ($same ? 0.25 : 0.45)) $cand[] = [$s + ($same ? 0.05 : 0), $a, $n, $b, $m]; }
    $match($cand);
    $cand = []; foreach ($W['old'] as $a => $l) foreach ($l as $n => $w) if (!isset($pair[$a][$n]) && count($w) >= 8) foreach ($W['new'] as $b => $k) foreach ($k as $m => $v) if (!isset($back[$b][$m]) && ($s = ucd_alike($w, $v)) >= 0.7) $cand[] = [$s, $a, $n, $b, $m];
    $match($cand);
    $oth = $base === 'old' ? 'new' : 'old'; $to = $base === 'old' ? $pair : $back; $from = $base === 'old' ? $back : $pair; $toArt = $base === 'old' ? $art : array_flip($art); $gone = $base === 'old' ? 'removed' : 'added'; $extra = $base === 'old' ? 'added' : 'removed';
    $broker = function (array $arts) { foreach ($arts as $x) if (($x['part'] ?? '') === 'Broker') return true; return false; }; $can = $broker($old) === $broker($new);   // no broker terms in one of the two copies: nothing to compare with, so not "new"
    $one = function (string $side, $a, $n, string $state) use ($C, $W) { $c = $C[$side][$a]['c'][$n]; $op = $state === 'added' ? 'add' : ($state === 'removed' ? 'del' : 'same'); $w = $W[$side][$a][$n]; return ['no' => (string)$n, 'was' => '', 'pay' => $c['pay'], 'page' => $c['page'], 'state' => $state, 'ops' => [[$op, $op === 'same' ? array_map(function ($x) { return [$x, $x]; }, $w) : $w]]]; };
    $out = [];
    foreach ($C[$base] as $a => $x) {
        $L = []; $b = $toArt[$a] ?? null; $left = $b !== null ? array_keys($C[$oth][$b]['c']) : [];
        foreach ($x['c'] as $n => $c) {
            if (($x['part'] ?? '') === 'Broker' && !$can) { $L[] = $one($base, $a, $n, 'none'); continue; }
            $t = $to[$a][$n] ?? null; if (!$t) { $L[] = $one($base, $a, $n, $gone); continue; }
            // clauses that are only in the other contract go where they stand there
            if ($t[0] === $b) while ($left && (string)$left[0] !== (string)$t[1]) { $m = array_shift($left); if (!isset($from[$b][$m])) $L[] = $one($oth, $b, $m, $extra); elseif (array_search($t[1], $left, true) === false) { array_unshift($left, $m); break; } }
            if ($t[0] === $b && $left && (string)$left[0] === (string)$t[1]) array_shift($left);
            $ops = $base === 'old' ? ucd_diff($W['old'][$a][$n], $W['new'][$t[0]][$t[1]]) : ucd_diff($W['old'][$t[0]][$t[1]], $W['new'][$a][$n]); $ch = ucd_changed($ops);
            $L[] = ['no' => (string)$n, 'was' => (string)$t[1], 'pay' => $c['pay'], 'page' => $c['page'], 'state' => $ch ? 'changed' : 'same', 'ops' => $ch ? $ops : $one($base, $a, $n, 'same')['ops']];
        }
        foreach ($left as $m) if (!isset($from[$b][$m])) $L[] = $one($oth, $b, $m, $extra);
        $out[$a] = ['title' => $x['title'], 'section' => $x['section'], 'only' => '', 'c' => $L];
    }
    // whole articles that are only in the other contract, at the end
    $hit = array_flip(array_map('strval', array_values($toArt)));
    foreach ($C[$oth] as $b => $y) if (!isset($hit[(string)$b]) && (($y['part'] ?? '') !== 'Broker' || $can)) {
        $L = []; foreach ($y['c'] as $m => $c) if (!isset($from[$b][$m])) $L[] = $one($oth, $b, $m, $extra);
        if ($L) $out['x' . $b] = ['title' => $y['title'], 'section' => $extra === 'added' ? 'New articles' : 'Removed articles', 'only' => (string)$b, 'c' => $L];
    }
    foreach ($out as &$x) $x['n'] = count(array_filter($x['c'], function ($c) { return $c['state'] !== 'same' && $c['state'] !== 'none'; })); unset($x);
    return $out;
}
/** The clause as paragraphs of HTML: <del> is wording only the older contract has, <ins> only the newer one. Every word is escaped. */
function ucd_html(array $ops, string $base): string {
    $ps = ['']; $txt = ['']; $lead = false;
    foreach ($ops as [$op, $w]) {
        $join = $op === 'add' && $lead; $lead = $op === 'del' && $w[0][2] && count(array_filter(array_column($w, 2))) === 1;   // a line whose start was rewritten stays one line
        $tag = $op === 'add' ? 'ins' : ($op === 'del' ? 'del' : ''); $open = false;
        foreach ($w as $wi => $x) {
            if ($join && $wi === 0) $x[2] = false;
            if ($op === 'same') $x = $x[$base === 'old' ? 0 : 1];
            $k = count($ps) - 1; if ($x[2] && $ps[$k] !== '') { if ($open) { $ps[$k] .= "</$tag>"; $open = false; } $ps[] = ''; $txt[] = ''; $k++; }
            if ($ps[$k] !== '') { $ps[$k] .= ' '; $txt[$k] .= ' '; }
            if ($tag && !$open) { $ps[$k] .= "<$tag>"; $open = true; }
            $ps[$k] .= h($x[0]); $txt[$k] .= $x[0];
        }
        if ($open) $ps[count($ps) - 1] .= "</$tag>";
    }
    $o = ''; foreach ($ps as $k => $p) $o .= '<p' . (preg_match(UC_INDENT, $txt[$k]) ? ' class="in"' : '') . '>' . $p . '</p>'; return $o;
}
