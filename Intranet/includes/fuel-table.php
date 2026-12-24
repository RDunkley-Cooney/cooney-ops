<?php
/**
 * Shared helpers for the Fuel Transactions and Fuel Reconciliation pages: show the rows of a view as a table without naming every column.
 * Dates as dates, amounts with $ and commas, litres with commas, yes/no columns as a tick, status words coloured. Click a heading to sort.
 */
// The SQL driver returns datetimes as 'Nov  1 2026 12:00:00:000AM'; strtotime cannot read that, so it is parsed here.
function ft_ts($v) {
    $v = trim((string)$v); if ($v === '') return false;
    if (preg_match('/^([A-Za-z]{3})[A-Za-z]*\.?\s+(\d{1,2}),?\s+(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?::\d{3})?\s*([AP]M)?)?/i', $v, $m)) {
        $h = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : 0; $ap = strtoupper($m[7] ?? ''); if ($ap === 'PM' && $h < 12) $h += 12; if ($ap === 'AM' && $h === 12) $h = 0;
        $t = strtotime($m[2] . ' ' . $m[1] . ' ' . $m[3]); return $t ? $t + $h * 3600 + (int)($m[5] ?? 0) * 60 + (int)($m[6] ?? 0) : false;
    }
    return strtotime($v);
}
function ft_ymd($v) { $t = ft_ts($v); return $t ? date('Y-m-d', $t) : ''; }
function ft_head($k) { $k = preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', (string)$k); $k = preg_replace(['/\bPct\b/', '/\bL\b/', '/^Trans (Date )?Time$/', '/^Trans /', '/^Fuel Yard /'], ['%', 'L', 'Date', '', ''], $k); return trim($k); }
/** One cell: [html, sortValue|null, extra class] */
function ft_cell($k, $v) {
    if ($v === null || $v === '') return ['', null, ''];
    if (preg_match('/^(Counted|CardFileIn|TaxGridIn|HasDailyFeed|IsAsset)$/i', $k)) return [(int)$v ? '&#10003;' : '', (int)$v, ''];
    if (preg_match('/(date|time|month|monthstart|at|since|start|used)$/i', $k) && !is_numeric($v) && ($t = ft_ts($v))) {
        $withTime = preg_match('/time$/i', $k) && date('H:i', $t) !== '00:00';
        return [h(preg_match('/month/i', $k) ? date('M Y', $t) : date($withTime ? 'M j, Y g:i A' : 'M j, Y', $t)), $t, ''];
    }
    if (is_numeric($v) && !preg_match('/(^|[a-z])(ID|InvoiceNo|DocumentNo|BOL|Number|Card|CardNumber|Account|Odometer)$/', $k) && !preg_match('/^(VehicleNumber|Unit|Truck)$/i', $k)) {
        $f = (float)$v; $neg = $f < 0 ? '-' : '';
        if (preg_match('/pct$/i', $k)) return [$neg . number_format(abs($f), 1) . '%', $f, ''];
        if (preg_match('/vscardfile|vsburned|minusburned/i', $k)) return [$neg . number_format(abs($f), 1), $f, ''];   // litres differences, not money
        if (preg_match('/differs$/i', $k)) return [number_format($f, 0), $f, ''];   // counts (Qty differs, Cost differs)
        if (!preg_match('/litres|liters|per ?100|km/i', $k) && preg_match('/amount|cost|price|total|due|FET|PRT|HST|PST|tax|variance.*\$|dollar/i', $k)) {
            $d = preg_match('/perlitre|unitprice|price/i', $k) ? 4 : 2; return [$neg . '$' . number_format(abs($f), $d), $f, ''];
        }
        if (preg_match('/litres|liters/i', $k)) return [number_format($f, floor($f) == $f ? 0 : 1), $f, ''];
        if (abs($f) >= 1000) return [number_format($f, floor($f) == $f ? 0 : 1), $f, ''];
        return [$neg . rtrim(rtrim(number_format(abs($f), 2), '0'), '.'), $f, ''];
    }
    return [h((string)$v), null, ''];
}
/**
 * $rows = array of assoc rows. Options: hide => [column names], head => [column => heading], rowClass => fn($row), cellClass => fn($col, $value, $row) (class names),
 * text => [columns that are text though they look like numbers, so their heading stays left], dec => [column => decimals],
 * link => fn($row) returns a URL that makes the row clickable (or ''), cellHtml => fn($col, $value, $row) returns html to replace a cell (or null), id.
 */
function ft_table(array $rows, array $o = []) {
    if (!$rows) return '<div class="ft-empty">Nothing to show.</div>';
    $hide = array_map('strtolower', $o['hide'] ?? []); $cols = [];
    foreach (array_keys($rows[0]) as $k) if (!in_array(strtolower($k), $hide, true)) $cols[] = $k;
    $out = '<div class="ft-tw"><table class="ft-t"' . (isset($o['id']) ? ' id="' . h($o['id']) . '"' : '') . '><thead><tr>';
    foreach ($cols as $k) { $pv = null; foreach ($rows as $pr) { if (($pr[$k] ?? null) !== null && $pr[$k] !== '') { $pv = $pr[$k]; break; } }   // first row with a value, so a blank first row does not left-align a number column
        $c = ft_cell($k, $pv); $out .= '<th' . (!in_array($k, $o['text'] ?? [], true) && (is_numeric($pv) && $c[1] !== null) && !preg_match('/date|time|month|since|^Counted$/i', $k) ? ' class="n"' : '') . '>' . h($o['head'][$k] ?? ft_head($k)) . '</th>'; }
    $out .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $rc = isset($o['rowClass']) ? (string)$o['rowClass']($r) : ''; $ln = isset($o['link']) ? (string)$o['link']($r) : '';
        $out .= '<tr' . ($rc !== '' || $ln !== '' ? ' class="' . h(trim($rc . ($ln !== '' ? ' pick' : ''))) . '"' : '') . ($ln !== '' ? ' data-href="' . h($ln) . '"' : '') . '>';
        foreach ($cols as $k) {
            $v = $r[$k] ?? null; $x = isset($o['cellHtml']) ? $o['cellHtml']($k, $v, $r) : null;
            if ($x !== null) { $out .= '<td>' . $x . '</td>'; continue; }
            [$html, $sv, ] = ft_cell($k, $v); $cl = []; if (isset($o['dec'][$k]) && is_numeric($v)) $html = number_format((float)$v, (int)$o['dec'][$k]);
            if ($sv !== null && is_numeric($v) && !preg_match('/date|time|month|since|^Counted$/i', $k)) $cl[] = 'n';
            if (preg_match('/status$/i', $k) && $v !== null && $v !== '') $cl[] = in_array(trim((string)$v), ['Match', 'Matched', 'Reconciled', 'Closed', 'Open', 'OK', 'Close'], true) ? 'ok' : 'bad';
            if (isset($o['cellClass'])) { $e = (string)$o['cellClass']($k, $v, $r); if ($e !== '') $cl[] = $e; }
            $out .= '<td' . ($cl ? ' class="' . h(implode(' ', $cl)) . '"' : '') . ($sv !== null ? ' data-v="' . h((string)$sv) . '"' : '') . '>' . $html . '</td>';
        }
        $out .= '</tr>';
    }
    return $out . '</tbody></table></div>';
}
function ft_css() {
    return "<style>
  main.page{max-width:none !important; width:100%; box-sizing:border-box; padding:0 !important;}
  main.page > header.ui-filters, main.page > form > header.ui-filters{margin-left:0 !important; margin-right:0 !important;}
  .stat-bar{display:flex; flex-wrap:wrap; gap:0; background:#efece2; border-bottom:1px solid var(--line,#e4e0d6); font-family:'Helvetica Neue',Arial,sans-serif;}
  .stat-bar .stat{padding:6px 16px; border-right:1px solid var(--line,#e4e0d6); flex:0 0 auto; min-width:96px;}
  .stat-bar .stat .k{font-size:9px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted,#5b6472); white-space:nowrap;}
  .stat-bar .stat .v{font-size:15px; font-weight:700; color:var(--navy,#0e1a2e); font-family:'Iowan Old Style',Georgia,serif; white-space:nowrap;} .stat-bar .stat .v.flag{color:var(--red,#b23a2e);} .stat-bar .stat .v.amber{color:#b07a00;}
  .stat-bar .stat.clickable{cursor:pointer;} .stat-bar .stat.clickable:hover{background:#e8e4d8;} .stat-bar .stat.on{background:#dfe8f5; box-shadow:inset 0 -3px 0 var(--navy,#0e1a2e);}
  .ft-tabs{display:flex; gap:4px; padding:6px 12px 0;} .ft-tabs a{padding:5px 14px; border:1px solid var(--line,#e4e0d6); border-bottom:0; border-radius:7px 7px 0 0; text-decoration:none; color:var(--ink-soft,#5b6472); background:var(--panel,#f3f1ea); font-size:13px;} .ft-tabs a.on{color:var(--ink,#1d2733); font-weight:700; background:#fff;}
  .ft-body{padding:0 12px 12px;} .ft-note{background:#fdf0d3; color:#8a5a00; border:1px solid #e8cf8f; border-radius:6px; padding:6px 10px; font-size:12.5px; margin:8px 0;} .ft-empty{color:#5b6472; padding:12px 4px;}
  .ft-tw{overflow:auto; border:1px solid var(--line,#e4e0d6); background:#fff;} .ft-t{border-collapse:collapse; width:100%; font-size:12.5px;} .ft-t td,.ft-t th{padding:4px 8px; text-align:left; border-bottom:1px solid #ece8dc; white-space:nowrap;}
  .ft-t th{position:sticky; top:0; background:#efece2; font-size:11px; text-transform:uppercase; letter-spacing:.04em; color:var(--muted,#5b6472); cursor:pointer; user-select:none; z-index:1;} .ft-t th.asc::after{content:' \\25B2'; font-size:9px;} .ft-t th.desc::after{content:' \\25BC'; font-size:9px;}
  .ft-t .n{text-align:right;} .ft-t tr.pick{cursor:pointer;} .ft-t tr.pick:hover td{background:#f1f5fb;} .ft-t tr.sel td{background:#dfe8f5 !important; font-weight:700;} .ft-t tr.dim td{color:#9aa3ad;} .ft-t tr.dup td{color:#8a8f98; font-style:italic;}
  .ft-t .bad{color:#b23a2e; font-weight:700;} .ft-t .ok{color:#2c6e46;} .ft-t .amber{color:#b07a00; font-weight:700;}
  .cf-btn{font:inherit; font-size:12px; padding:3px 10px; border:1px solid #2e6db4; border-radius:5px; background:#fff; color:#2e6db4; cursor:pointer;} .cf-btn:hover{background:#eef4fc;} .cf-btn[disabled]{opacity:.45; cursor:default;}
</style>";
}
/** Click-to-sort for every .ft-t table, click on a row with data-href to follow it, and a body that fills the window under the bars. */
function ft_js() {
    return <<<'JS'
<script>
(function () {
  function key(td) {
    if (td.dataset && td.dataset.v !== undefined && td.dataset.v !== '') return {n: parseFloat(td.dataset.v)};
    var t = (td.textContent || '').replace(/\s+/g, ' ').trim(); if (t === '') return null;
    var c = t.replace(/[$,%\s]/g, ''); if (/^-?\d+(\.\d+)?$/.test(c)) return {n: parseFloat(c)};
    return {s: t.toLowerCase()};
  }
  var ftInit = function (root) { Array.prototype.forEach.call(root.querySelectorAll('.ft-t'), function (tb) {   // window.ftInit(node) sets up tables added to the page later
    var heads = tb.querySelectorAll('thead th'), body = tb.tBodies[0]; if (!body) return;
    Array.prototype.forEach.call(heads, function (th, ci) {
      th.title = 'Click to sort';
      th.addEventListener('click', function () {
        var dir = th.classList.contains('asc') ? -1 : 1;
        Array.prototype.forEach.call(heads, function (o) { o.classList.remove('asc', 'desc'); }); th.classList.add(dir === 1 ? 'asc' : 'desc');
        var rows = Array.prototype.slice.call(body.rows).filter(function (r) { return r.cells.length > ci; }), keyed = rows.map(function (r, i) { return {r: r, k: key(r.cells[ci]), i: i}; });
        keyed.sort(function (a, b) {
          if (!a.k && !b.k) return a.i - b.i; if (!a.k) return 1; if (!b.k) return -1;
          var x = a.k.n !== undefined ? a.k.n : a.k.s, y = b.k.n !== undefined ? b.k.n : b.k.s; if (typeof x !== typeof y) { x = String(x); y = String(y); }
          return (x < y ? -1 : x > y ? 1 : a.i - b.i) * dir;
        });
        keyed.forEach(function (o) { body.appendChild(o.r); });
      });
    });
    Array.prototype.forEach.call(body.querySelectorAll('tr[data-href]'), function (r) { r.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('button,a,input')) return; location.href = r.getAttribute('data-href'); }); });
  }); }; window.ftInit = ftInit; ftInit(document);
  var fit = function () {   // the page does not scroll: the bars stay put and only the table area scrolls
    var b = document.querySelector('.ft-fill'); if (!b) return; var f = document.querySelector('footer'), fh = f ? f.offsetHeight : 0;
    b.style.maxHeight = Math.max(220, window.innerHeight - b.getBoundingClientRect().top - fh - 24) + 'px';
  };
  fit(); window.addEventListener('resize', fit); window.addEventListener('load', fit); setTimeout(fit, 300);
  var hdr = document.querySelector('header.ui-filters'); if (hdr) { var tg = hdr.querySelector('.filters-toggle'); if (tg) tg.addEventListener('click', function () { setTimeout(fit, 60); setTimeout(fit, 260); }); }
})();
</script>
JS;
}

/** Date Selections, the same presets, month and quarter pickers as Yard Fuel Check. Returns [from, to, preset, month, quarter]. */
function ft_range($default = 'thismonth') {
    $isDate = function ($s) { return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4)); };
    $today = date('Y-m-d');
    $presets = ft_presets();
    $rng = isset($presets[$_GET['r'] ?? '']) ? $_GET['r'] : ($isDate($_GET['from'] ?? '') ? 'custom' : $default);
    if ($rng === 'custom') { $to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $today; $from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime($to . ' -6 days')); }
    elseif ($rng === 'today') { $from = $to = $today; }
    elseif ($rng === 'yesterday') { $from = $to = date('Y-m-d', strtotime('-1 day')); }
    elseif ($rng === 'last7') { $to = $today; $from = date('Y-m-d', strtotime('-6 days')); }
    elseif ($rng === 'last30') { $to = $today; $from = date('Y-m-d', strtotime('-29 days')); }
    elseif ($rng === 'thisweek') { $to = $today; $from = date('Y-m-d', strtotime('monday this week')); }
    elseif ($rng === 'thismonth') { $to = $today; $from = date('Y-m-01'); }
    elseif ($rng === 'thisyear') { $to = $today; $from = date('Y-01-01'); }
    else { $from = date('Y-01-01', strtotime('-1 year')); $to = date('Y-12-31', strtotime('-1 year')); }
    $mo = in_array($_GET['mo'] ?? '', array_map('strval', range(1, 12)), true) ? (int)$_GET['mo'] : 0; $qt = in_array($_GET['qt'] ?? '', ['Q1', 'Q2', 'Q3', 'Q4'], true) ? $_GET['qt'] : '';
    if ($mo || $qt) {
        $Y = (int)substr($to, 0, 4); $m1 = $mo ?: ((int)substr($qt, 1) - 1) * 3 + 1; $m2 = $mo ?: $m1 + 2;
        $from = sprintf('%04d-%02d-01', $Y, $m1); $to = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $Y, $m2))); $rng = 'custom';
    }
    if ($from > $to) { $t = $from; $from = $to; $to = $t; }
    return [$from, $to, $rng, $mo, $qt];
}
function ft_presets() { return ['custom' => 'Custom Range', 'today' => 'Today', 'yesterday' => 'Yesterday', 'last7' => 'Last 7 Days', 'last30' => 'Last 30 Days', 'thisweek' => 'This Week', 'thismonth' => 'This Month', 'thisyear' => 'This Year', 'lastyear' => 'Last Year']; }
/** The Date Selections group on its own (preset, from / to, month and quarter), for pages that build their own filter band. */
function ft_date_group($from, $to, $rng, $mo, $qt) {
    $mn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']; $mOpt = '<option value="">All Months</option>'; foreach ($mn as $i => $nm) $mOpt .= '<option value="' . ($i + 1) . '"' . ($mo === $i + 1 ? ' selected' : '') . '>' . $nm . '</option>';
    $qOpt = '<option value="">All Quarters</option>'; foreach (['Q1' => 'Q1 (Jan&ndash;Mar)', 'Q2' => 'Q2 (Apr&ndash;Jun)', 'Q3' => 'Q3 (Jul&ndash;Sep)', 'Q4' => 'Q4 (Oct&ndash;Dec)'] as $k => $l) $qOpt .= '<option value="' . $k . '"' . ($qt === $k ? ' selected' : '') . '>' . $l . '</option>';
    $pOpt = ''; foreach (ft_presets() as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
    $clr = "this.form.mo.value=''; this.form.qt.value=''";
    $o = '<div class="control-group" id="dateSelectionsGroup"><span class="control-group-label">Date Selections</span><div class="control-group-row"><select name="r" class="month-select" style="width:100%; max-width:none;" onchange="' . $clr . '">' . $pOpt . '</select></div>';
    $o .= '<div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'; ' . $clr . '"></div></div>';
    return $o . '<div class="control-group-row"><select name="mo" class="month-select" onchange="this.form.qt.value=\'\'">' . $mOpt . '</select><select name="qt" class="month-select" onchange="this.form.mo.value=\'\'">' . $qOpt . '</select></div></div>';
}
/** Opens the form and the header up to and including the Date Selections group. Close with ft_filters_close(). */
function ft_filters_open($formId, $from, $to, $rng, $mo, $qt, $hidden = []) {
    $o = '<form method="get" id="' . h($formId) . '">'; foreach ($hidden as $k => $v) $o .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    $o .= '<header class="ui-filters"><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
    return $o . ft_date_group($from, $to, $rng, $mo, $qt);
}
function ft_filters_close($formId) {
    return '</div></header></form><script>Array.prototype.forEach.call(document.querySelectorAll("#' . $formId . ' select, #' . $formId . ' input[type=date], #' . $formId . ' input[type=checkbox]"), function (i) { i.addEventListener("change", function () { i.form.submit(); }); });</script>';
}
function ft_stat_bar(array $s) {
    $o = '<div class="stat-bar">'; foreach ($s as $x) $o .= '<div class="stat"><div class="k">' . h($x[0]) . '</div><div class="v' . (!empty($x[2]) ? ' ' . $x[2] : '') . '">' . h((string)$x[1]) . '</div></div>'; return $o . '</div>';
}
function ft_ci(array $row, $name) { foreach ($row as $k => $v) if (strcasecmp($k, $name) === 0) return $k; return null; }
