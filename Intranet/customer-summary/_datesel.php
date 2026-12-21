<?php
// Customer Summary: the ONE Date Selections control (preset dropdown + From/To dates + Month + Quarter) for the pages that submit a GET form.
// The preset travels in the existing `year` parameter: all | custom | today | yesterday | week | month | <this year> | <last year>.
// Presets today/yesterday/week/month/custom are a date RANGE (from/to); all and the two years use the Month and Quarter selectors.

/** Today in Toronto as Y-m-d. */
function cs_ds_today(): string { return (new DateTimeImmutable('now', new DateTimeZone('America/Toronto')))->format('Y-m-d'); }

/** Check the posted `year` token; anything unknown becomes $default. */
function cs_ds_year(string $year, string $default): string {
    return (in_array($year, ['all', 'custom', 'today', 'yesterday', 'week', 'month'], true) || preg_match('/^20\d\d$/', $year)) ? $year : $default;
}

/** Resolve presets into from/to. Returns [$from, $to, $ranged]; $ranged = the date range (not year/month/quarter) applies. */
function cs_ds_resolve(string $year, string $from, string $to, string $month = 'all', string $quarter = 'all'): array {
    $t = new DateTimeImmutable(cs_ds_today() . ' 12:00:00');
    if ($year === 'today') return [$t->format('Y-m-d'), $t->format('Y-m-d'), true];
    if ($year === 'yesterday') { $y = $t->modify('-1 day')->format('Y-m-d'); return [$y, $y, true]; }
    if ($year === 'week') { $mon = $t->modify('-' . ((int)$t->format('N') - 1) . ' days'); return [$mon->format('Y-m-d'), $mon->modify('+6 days')->format('Y-m-d'), true]; }
    if ($year === 'month') return [$t->format('Y-m-01'), $t->format('Y-m-t'), true];
    if ($year === 'custom') return [$from, $to, true];
    // not a range: show the dates the selection covers (blank for All dates)
    if ($year === 'all') return ['', '', false];
    $y = (int)$year; $m1 = 1; $m2 = 12;
    if ($quarter !== 'all') { $q = (int)substr($quarter, 1); $m1 = $q * 3 - 2; $m2 = $q * 3; }
    elseif ($month !== 'all') { $m1 = $m2 = (int)$month; }
    $a = sprintf('%04d-%02d-01', $y, $m1);
    $b = (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m2)))->format('Y-m-t');
    $today = cs_ds_today();
    if ($m1 === 1 && $m2 === 12 && $y === (int)substr($today, 0, 4)) $b = $today;
    return [$a, $b, false];
}

/** The control itself: hidden `year`, preset select, From/To box. The Month and Quarter selects stay in the page. */
function cs_ds_html(string $year, string $from, string $to, int $thisYear): string {
    $opt = ['all' => 'All dates', 'custom' => 'Custom Range', 'today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This Week', 'month' => 'This Month', (string)$thisYear => 'This Year', (string)($thisYear - 1) => 'Last Year'];
    $h = '<input type="hidden" name="year" id="yearInput" value="' . htmlspecialchars($year, ENT_QUOTES) . '">'
       . '<select id="dateSelect" class="month-select" style="width:100%; max-width:none;">';
    $known = isset($opt[$year]);
    if (!$known) $opt[$year] = $year;
    foreach ($opt as $v => $lab) $h .= '<option value="' . htmlspecialchars((string)$v, ENT_QUOTES) . '"' . ((string)$v === $year ? ' selected' : '') . '>' . htmlspecialchars($lab) . '</option>';
    $h .= '</select></div><div class="control-group-row"><div class="date-range-box" id="dateRangeBox">'
        . '<input type="date" name="from" class="date-input" value="' . htmlspecialchars($from, ENT_QUOTES) . '"><span class="date-range-sep">to</span>'
        . '<input type="date" name="to" class="date-input" value="' . htmlspecialchars($to, ENT_QUOTES) . '"></div>';
    return $h;   // the caller closes the control-group-row
}

/** Script: preset select / date edits set `year` and submit the page's form (id "f" unless given). */
function cs_ds_js(string $formId = 'f'): string {
    return "(function () { var f = document.getElementById('$formId'), sel = document.getElementById('dateSelect'), yi = document.getElementById('yearInput'); if (!f || !sel) return;
  sel.addEventListener('change', function () { yi.value = sel.value; if (sel.value === 'custom' && !(f.elements['from'].value && f.elements['to'].value)) return; f.submit(); });
  var ms = f.elements['month'], qs = f.elements['quarter'];
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function mr(y, m) { return [y + '-' + pad(m) + '-01', y + '-' + pad(m) + '-' + pad(new Date(Date.UTC(y, m, 0)).getUTCDate())]; }
  function mq(kind) {
    var y0 = +new Date().toLocaleDateString('en-CA', {timeZone: 'America/Toronto'}).slice(0, 4), y = (sel.value === 'lastyear' || (yi.value === String(y0 - 1))) ? y0 - 1 : y0, a, b;
    if (kind === 'm' && ms.value !== 'all') { qs.value = 'all'; a = mr(y, +ms.value)[0]; b = mr(y, +ms.value)[1]; }
    else if (kind === 'q' && qs.value !== 'all') { ms.value = 'all'; var q = +qs.value.slice(1); a = mr(y, q * 3 - 2)[0]; b = mr(y, q * 3)[1]; }
    else { f.submit(); return; }
    f.elements['from'].value = a; f.elements['to'].value = b; yi.value = 'custom'; sel.value = 'custom'; ms.value = 'all'; qs.value = 'all'; f.submit();
  }
  if (ms && qs) { ms.addEventListener('change', function () { mq('m'); }); qs.addEventListener('change', function () { mq('q'); }); }
  ['from', 'to'].forEach(function (n) { f.elements[n].addEventListener('change', function (ev) { if (ev && ev.isTrusted === false) return; if (f.elements['from'].value && f.elements['to'].value) { yi.value = 'custom'; sel.value = 'custom'; f.submit(); } }); });
})();";
}
