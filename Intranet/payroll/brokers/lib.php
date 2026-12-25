<?php
// Shared helpers for the Payroll > Broker Pay pages.
function bp_money($v, bool $blankZero = false): string {
    if ($v === null || $v === '') return '';
    $f = (float)$v;
    if ($blankZero && abs($f) < 0.005) return '';
    return ($f < 0 ? '-' : '') . '$' . number_format(abs($f), 2);
}
/** 'Sat, Jan 3, 2026' */
function bp_date($v, bool $withYear = true): string {
    if ($v === null || $v === '') return '';
    $t = strtotime((string)$v);
    return $t ? date($withYear ? 'D, M j, Y' : 'D, M j', $t) : (string)$v;
}
function bp_time($v): string {
    if ($v === null || $v === '') return '';
    $t = strtotime((string)$v);
    return ($t && date('H:i', $t) !== '00:00') ? date('g:i A', $t) : '';
}
/**
 * A key that is the same for the different ways one deduction is keyed on the pay sheets: case, punctuation and spelling ("Insp.", "Inspec", "Inspection"; "Day", "Days") are ignored,
 * so "90 Days Insp" and "90 day inspection" are one item. The Deductions tab then lists the items under their category.
 */
function bp_item_key(string $category, string $item): string {
    $c = strtolower(trim($category));
    $w = preg_split('/[^a-z0-9]+/', strtolower($item), -1, PREG_SPLIT_NO_EMPTY);
    $w = array_map(function ($x) { if (preg_match('/^insp/', $x)) return 'insp'; if ($x === 'days') return 'day'; if ($x === 'hrs' || $x === 'hr') return 'hour'; return $x; }, $w);
    return $c . '|' . implode(' ', $w);
}
/** The name shown for an item group: its most common spelling. */
function bp_item_label(string $category, string $mostCommon): string {
    return $mostCommon;
}

/** The words each charge is picked out by (regular expressions on "Category Item" of a deduction, case ignored). Editable on Broker Pay Analysis > Charge checks. */
function bp_charge_defaults(): array {
    return ['union' => 'union|dues', 'ins' => 'insur', 'oo' => 'o\s*/\s*o.*insur|insur.*o\s*/\s*o|owner.*insur|insur.*owner|\boo\b.*insur|insur.*\boo\b'];
}
/** The value (within $tol) that the most entries sit on; null when there are none. */
function bp_usual_value(array $vals, float $tol): ?float {
    $best = null; $bn = 0;
    foreach ($vals as $c) { $n = 0; foreach ($vals as $v) if (abs($v - $c) <= $tol) $n++; if ($n > $bn || ($n === $bn && $best !== null && $c < $best)) { $bn = $n; $best = $c; } }
    return $best;
}
/**
 * Are the owner-operator charges taken correctly? $sets: pay sheets (SettlementID, P, Unit, DriverName, TotalEarnings, CementGross); $items: their deductions (SettlementID, Category, Item, Amount).
 * Union dues and O/O insurance are checked as a dollar amount, insurance as a percent of the base ($cfg['base'], a settlement column). What is expected is typed in ($cfg['exp'][k], else
 * the most common amount or rate in the range). Status per charge: '' ok, 'Missing' (the unit is charged it in other pay periods), 'Never charged' (not once in the range), 'Amount off' / '% off'.
 * Returns ['rows' => [...], 'usual' => [k => expected], 'units' => [...], 'matched' => [k => [item names]]].
 */
function bp_charge_checks(array $sets, array $items, array $cfg): array {
    $def = bp_charge_defaults(); $re = [];
    foreach ($def as $k => $d) { $x = trim((string)($cfg['re'][$k] ?? '')); $x = $x !== '' ? $x : $d; $pat = '~' . str_replace('~', '\~', $x) . '~i'; if (@preg_match($pat, '') === false) $pat = '~' . $d . '~i'; $re[$k] = $pat; }
    $base = ($cfg['base'] ?? '') === 'CementGross' ? 'CementGross' : 'TotalEarnings'; $exp = $cfg['exp'] ?? [];
    $amt = []; $cnt = []; $matched = ['union' => [], 'ins' => [], 'oo' => []];
    foreach ($items as $it) {
        $txt = trim($it['Category'] . ' ' . $it['Item']); $k = null;
        if (preg_match($re['oo'], $txt)) $k = 'oo'; elseif (preg_match($re['union'], $txt)) $k = 'union'; elseif (preg_match($re['ins'], $txt)) $k = 'ins';
        if ($k === null) continue;
        $id = $it['SettlementID']; $amt[$id][$k] = ($amt[$id][$k] ?? 0.0) + (float)$it['Amount']; $cnt[$id][$k] = ($cnt[$id][$k] ?? 0) + 1;
        $matched[$k][trim($it['Category'] . ' / ' . $it['Item'])] = 1;
    }
    foreach ($matched as $k => $m) $matched[$k] = array_keys($m);
    $rows = []; $val = ['union' => [], 'ins' => [], 'oo' => []]; $unitHas = ['union' => [], 'ins' => [], 'oo' => []];
    foreach ($sets as $s) {
        $id = $s['SettlementID']; $b = (float)$s[$base]; $r = ['P' => $s['P'], 'Unit' => $s['Unit'], 'Driver' => $s['DriverName'], 'Earnings' => (float)$s['TotalEarnings'], 'Base' => $b, 'c' => []];
        foreach (['union', 'ins', 'oo'] as $k) {
            $n = $cnt[$id][$k] ?? 0; $a = $amt[$id][$k] ?? 0.0; $pc = ($k === 'ins' && $n && $b > 0) ? $a / $b * 100 : null;
            $r['c'][$k] = ['N' => $n, 'Amt' => $a, 'Pct' => $pc, 'Exp' => null, 'Status' => '', 'Diff' => null];
            if ($n) { $unitHas[$k][$s['Unit']] = 1; if ($k === 'ins') { if ($pc !== null) $val[$k][] = $pc; } else $val[$k][] = $a; }
        }
        $rows[] = $r;
    }
    $usual = [];
    foreach (['union', 'ins', 'oo'] as $k) { $t = $exp[$k] ?? null; $usual[$k] = ($t !== null && $t !== '') ? (float)$t : bp_usual_value($val[$k], $k === 'ins' ? 0.05 : 0.02); }
    $units = [];
    foreach ($rows as &$r) {
        $u = &$units[$r['Unit']]; $u ??= ['Unit' => $r['Unit'], 'Driver' => $r['Driver'], 'Periods' => 0, 'k' => ['union' => ['n' => 0, 'bad' => 0], 'ins' => ['n' => 0, 'bad' => 0], 'oo' => ['n' => 0, 'bad' => 0]]]; $u['Periods']++; $u['Driver'] = $r['Driver'] ?: $u['Driver'];
        $r['Issues'] = 0;
        foreach (['union', 'ins', 'oo'] as $k) {
            $c = &$r['c'][$k]; $e = $usual[$k]; $c['Exp'] = $e;
            if ($e !== null) {
                if ($c['N'] === 0) $c['Status'] = isset($unitHas[$k][$r['Unit']]) ? 'Missing' : 'Never charged';
                elseif ($k === 'ins') { if ($c['Pct'] === null) $c['Status'] = ''; elseif (abs($c['Pct'] - $e) > 0.05) { $c['Status'] = '% off'; $c['Diff'] = $c['Amt'] - $r['Base'] * $e / 100; } }
                elseif (abs($c['Amt'] - $e) > 0.02) { $c['Status'] = 'Amount off'; $c['Diff'] = $c['Amt'] - $e; }
            }
            if ($c['N']) $u['k'][$k]['n']++;
            if ($c['Status'] !== '') { $r['Issues']++; $u['k'][$k]['bad']++; }
            unset($c);
        }
        unset($u);
    }
    unset($r);
    uksort($units, fn($a, $b) => (is_numeric($a) && is_numeric($b)) ? (int)$a <=> (int)$b : strcmp((string)$a, (string)$b));
    return ['rows' => $rows, 'usual' => $usual, 'units' => array_values($units), 'matched' => $matched];
}
function bp_status_pill(?string $s): string {
    $s = (string)$s;
    $cls = 'pill-unknown';
    if ($s === 'OK') $cls = 'pill-success';
    elseif ($s === 'Not in TMW') $cls = 'pill-nodata';
    elseif ($s === 'Paid more than once' || $s === 'Different tractor') $cls = 'pill-failed';
    return '<span class="pill ' . $cls . '"><span class="pill-dot" aria-hidden="true"></span>' . h($s === '' ? '-' : $s) . '</span>';
}
/**
 * TMW revenue for an order: line haul + fuel surcharge + accessorials (the true accessorials: dbo.OrderAccessorials lines with [Category] = 'Accessorial', as on Customer Summary).
 * Returns [order number => accessorials total]; empty when the table is not there. Orders 0 / blank are skipped.
 */
function bp_accessorials($pdo, array $orders): array {
    $orders = array_values(array_unique(array_filter(array_map(fn($o) => trim((string)$o), $orders), 'bp_real_order')));
    $out = [];
    if (!$orders) return $out;
    try {
        foreach (array_chunk($orders, 500) as $ch) {
            $st = $pdo->prepare("SELECT LTRIM(RTRIM([Order Number])) AS O, SUM(CAST([Amount] AS float)) AS A FROM dbo.OrderAccessorials WHERE [Category] = 'Accessorial' AND LTRIM(RTRIM([Order Number])) IN (" . implode(',', array_fill(0, count($ch), '?')) . ") GROUP BY LTRIM(RTRIM([Order Number]))");
            $st->execute($ch);
            foreach ($st->fetchAll() as $r) $out[(string)$r['O']] = (float)$r['A'];
        }
    } catch (Throwable $e) { /* no accessorials table: revenue is line haul + fuel surcharge */ }
    return $out;
}
/** [order number => ['mi' => billed miles, 't' => tonnes, 'trip' => loaded miles on the order's legs]] from TMW, null where TMW has none. A completed order wins over an open one. */
function bp_order_miles($pdo, array $orders): array {
    $orders = array_values(array_unique(array_filter(array_map(fn($o) => trim((string)$o), $orders), fn($o) => bp_real_order($o) && ctype_digit($o))));
    $out = [];
    foreach (array_chunk($orders, 400) as $ch) {
        $in = "('" . implode("','", $ch) . "')";   // digits only
        try {
            foreach ($pdo->query("SELECT LTRIM(RTRIM([Order Number])) AS O, [Order Status] AS S, [Billed Miles] AS M, [Total Weight] AS T FROM dbo.OrdersReporting WHERE [Order Number] IN $in")->fetchAll() as $r)
                if (!isset($out[$r['O']]) || trim((string)$r['S']) === 'CMP') $out[$r['O']] = ['mi' => $r['M'] !== null ? (float)$r['M'] : null, 't' => $r['T'] !== null ? (float)$r['T'] : null, 'trip' => null];
        } catch (Throwable $e) { error_log('broker pay miles: ' . $e->getMessage()); return []; }
        try {
            foreach ($pdo->query("SELECT LTRIM(RTRIM([Order Number])) AS O, SUM([Loaded Miles]) AS M FROM dbo.OrderLegs WHERE [Order Number] IN $in GROUP BY LTRIM(RTRIM([Order Number]))")->fetchAll() as $r)
                if (isset($out[$r['O']]) && $r['M'] !== null) $out[$r['O']]['trip'] = (float)$r['M'];
        } catch (Throwable $e) { /* no legs table: billed miles only */ }
    }
    return $out;
}
/** Line haul + fuel surcharge + accessorials; null when the order is not in TMW (no line haul). */
function bp_tmw_revenue($lh, $fsc, float $acc = 0.0): ?float {
    if ($lh === null || $lh === '') return null;
    return (float)$lh + (float)$fsc + $acc;
}
/** A real order number: not blank and not the placeholder 0 that extra pay (hours, bonuses) is keyed under, which would otherwise look paid hundreds of times. */
function bp_real_order($o): bool { $o = trim((string)$o); return $o !== '' && !preg_match('/^0+$/', $o); }
/** The Check cell of a payment line. A line marked Paid more than once can be confirmed as correct (sql/98): it then reads OK with who, when and why, and has an Undo. */
/** The confirmation reason, shown in the line's Note cell (empty unless the line was confirmed). */
function bp_confirm_note(array $r): string {
    if (empty($r['ConfirmID'])) return '';
    $why = trim((string)($r['ConfirmNote'] ?? ''));
    $at = trim((string)($r['ConfirmedAt'] ?? '')); $d = $at !== '' ? ' (' . h(date('M j', strtotime($at))) . ')' : '';
    return '<div class="bp-conf-why"><strong>Confirmed correct</strong> by ' . h($r['ConfirmedBy'] ?? '') . $d . ($why !== '' ? '<br>Reason: ' . h($why) : '') . '</div>';
}
function bp_check_cell(array $r, bool $canConfirm): string {
    $raw = (string)($r['RawStatus'] ?? $r['CheckStatus'] ?? '');
    $id = (int)($r['LineID'] ?? 0);
    if (!empty($r['ConfirmID'])) {
        $by = (string)($r['ConfirmedBy'] ?? ''); $at = (string)($r['ConfirmedAt'] ?? ''); $why = trim((string)($r['ConfirmNote'] ?? ''));
        $tip = 'Paid more than once, confirmed correct by ' . $by . ($at !== '' ? ' on ' . $at : '') . ($why !== '' ? ': ' . $why : '');
        $o = '<span style="white-space:nowrap" title="' . h($tip) . '">' . bp_status_pill('OK');
        if ($canConfirm) $o .= ' <button type="button" class="bp-conf-btn" data-conf="undo" data-id="' . $id . '" title="Undo the confirmation">Undo</button>';
        $o .= '</span>';
        return $o;
    }
    $o = bp_status_pill((string)($r['CheckStatus'] ?? $raw));
    if ($canConfirm && $raw === 'Paid more than once' && $id > 0) $o .= ' <button type="button" class="bp-conf-btn" data-conf="confirm" data-id="' . $id . '" title="Confirm the pay on this line is correct; the Check becomes OK">Confirm OK</button>';
    return $o;
}
/** The reason box and the click handler for the Confirm OK / Undo buttons (print once per page). Posts to confirm-save.php, then reloads. */
function bp_confirm_dialog(): void { ?>
<style>
.bp-conf-btn { font-size:11px; padding:1px 7px; margin-left:4px; cursor:pointer }
.bp-conf-why { font-size:12px; color:#555; white-space:normal; line-height:1.35; margin-top:2px }
#bpConfDlg { border:1px solid #888; border-radius:6px; padding:16px 18px; width:420px; max-width:92vw }
#bpConfDlg textarea { width:100%; box-sizing:border-box; min-height:70px; margin:6px 0 4px }
#bpConfDlg .bp-conf-err { color:#a11; min-height:1.2em; font-size:12px }
#bpConfDlg .bp-conf-act { text-align:right }
</style>
<dialog id="bpConfDlg">
  <form method="dialog" id="bpConfForm">
    <strong>Confirm this payment is correct</strong>
    <p class="dim" style="margin:6px 0 0">This order shows as paid more than once. Say why the pay on this line is correct. The Check changes to OK, with your name and this reason beside it.</p>
    <textarea id="bpConfWhy" maxlength="200" placeholder="Reason (for example: first load was cancelled and re-dispatched, second pay is the real one)"></textarea>
    <div class="bp-conf-err" id="bpConfErr"></div>
    <div class="bp-conf-act"><button type="button" id="bpConfCancel">Cancel</button> <button type="submit" id="bpConfOk">Confirm OK</button></div>
  </form>
</dialog>
<script>
(function () {
  "use strict";
  var dlg = document.getElementById("bpConfDlg"), why = document.getElementById("bpConfWhy"), err = document.getElementById("bpConfErr"), ok = document.getElementById("bpConfOk"), cur = null;
  function post(id, action, note, done) {
    var body = "id=" + encodeURIComponent(id) + "&action=" + action + "&note=" + encodeURIComponent(note || "");
    fetch("confirm-save.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body })
      .then(function (r) { return r.json(); }).then(function (j) { done(j && j.success ? "" : ((j && j.error) || "Not saved")); })
      .catch(function () { done("Could not reach the server"); });
  }
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".bp-conf-btn") : null; if (!b) return;
    var id = b.getAttribute("data-id");
    if (b.getAttribute("data-conf") === "undo") {
      if (!window.confirm("Undo the confirmation? The line goes back to Paid more than once.")) return;
      b.disabled = true; post(id, "undo", "", function (m) { if (m) { b.disabled = false; window.alert(m); } else location.reload(); });
      return;
    }
    cur = id; why.value = ""; err.textContent = ""; ok.disabled = false;
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute("open", ""); why.focus();
  });
  document.getElementById("bpConfCancel").addEventListener("click", function () { dlg.close(); });
  document.getElementById("bpConfForm").addEventListener("submit", function (e) {
    e.preventDefault();
    var t = why.value.trim();
    if (!t) { err.textContent = "Please give a reason."; why.focus(); return; }
    ok.disabled = true; err.textContent = "";
    post(cur, "confirm", t, function (m) { if (m) { err.textContent = m; ok.disabled = false; } else location.reload(); });
  });
})();
</script>
<?php }
/** Click-to-sort script for the report tables (ids given). Cells sort by data-v when present, else by what they show. */
function bp_sort_js(array $ids): void { ?>
<script>
(function () {
  "use strict";
  function sortable(table) {
    var sc = -1, sd = 1;
    function val(td) {
      if (!td) return null;
      var v = td.hasAttribute("data-v") ? td.getAttribute("data-v") : td.textContent.trim();
      if (v === "") return null; var m;
      if ((m = /^-?\$[\d,]*\.?\d+$/.exec(v)) || (m = /^-?[\d,]*\.?\d+%?$/.exec(v))) { var n = parseFloat(v.replace(/[$,%]/g, "")); if (!isNaN(n)) return n; }
      return v.toLowerCase();
    }
    table.tHead.addEventListener("click", function (e) {
      var th = e.target.closest("th"); if (!th || th.hasAttribute("data-nosort")) return;
      var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
      sd = (sc === idx) ? -sd : 1; sc = idx;
      Array.prototype.forEach.call(th.parentNode.children, function (t) { t.classList.remove("s-asc", "s-desc"); });
      th.classList.add(sd === 1 ? "s-asc" : "s-desc");
      var tb = table.tBodies[0], all = Array.prototype.slice.call(tb.children);
      var tail = all.filter(function (r) { return r.classList.contains("bp-total"); });
      var keyed = all.filter(function (r) { return tail.indexOf(r) < 0; }).map(function (r, i) { return { r: r, i: i, v: val(r.children[idx]) }; });
      keyed.sort(function (a, b) {
        if (a.v === null || b.v === null) return a.v === b.v ? a.i - b.i : (a.v === null ? 1 : -1);
        var c = (typeof a.v === "number" && typeof b.v === "number") ? a.v - b.v : String(a.v).localeCompare(String(b.v), undefined, { numeric: true });
        return c ? c * sd : a.i - b.i;
      });
      keyed.forEach(function (k) { tb.appendChild(k.r); }); tail.forEach(function (r) { tb.appendChild(r); });
    });
  }
  <?= json_encode($ids) ?>.forEach(function (id) { var t = document.getElementById(id); if (t) sortable(t); });
})();
</script>
<?php }

/**
 * Stops from GPS pings. $pings = [['t' => 'Y-m-d H:i:s', 'sp' => km/h or null, 'loc' => place text, 'la' => lat, 'lo' => lon], ...] in time order.
 * A stop is a run of pings at under 3 km/h (or no speed); it ends at the next moving ping (or its own last ping), and counts when it lasts at least $minMin minutes.
 * Returns [['start', 'end', 'min', 'loc' (the commonest place text), 'la', 'lo' (average position), 'n' (pings)], ...].
 */
function bp_gps_stops(array $pings, int $minMin = 3): array {
    $out = []; $run = [];
    $close = function (array $run, ?string $endT) use (&$out, $minMin) {
        if (!$run) return;
        $t0 = strtotime($run[0]['t']); $t1 = $endT !== null ? strtotime($endT) : strtotime($run[count($run) - 1]['t']);
        $min = (int)round(($t1 - $t0) / 60); if ($min < $minMin) return;
        $loc = []; $la = $lo = 0.0; $nn = 0;
        foreach ($run as $r) { $l = trim((string)($r['loc'] ?? '')); if ($l !== '') $loc[$l] = ($loc[$l] ?? 0) + 1; if ($r['la'] !== null && $r['lo'] !== null) { $la += (float)$r['la']; $lo += (float)$r['lo']; $nn++; } }
        arsort($loc);
        $out[] = ['start' => $run[0]['t'], 'end' => date('Y-m-d H:i:s', $t1), 'min' => $min, 'loc' => $loc ? (string)array_key_first($loc) : '', 'la' => $nn ? round($la / $nn, 5) : null, 'lo' => $nn ? round($lo / $nn, 5) : null, 'n' => count($run)];
    };
    foreach ($pings as $p) {
        $stopped = ($p['sp'] === null) || (float)$p['sp'] < 3;
        if ($stopped) { $run[] = $p; continue; }
        if ($run) { $close($run, $p['t']); $run = []; }
    }
    $close($run, null);
    return $out;
}
/** Does a stop's place text look like a fuel station, or share a word with where the fuel records say fuel was bought ($names: record location names)? Returns '' | 'fuel' | 'record'. */
function bp_gps_fuel_hint(string $loc, array $names): string {
    $l = strtolower($loc); if ($l === '') return '';
    foreach ($names as $n) foreach (preg_split('/[^a-z0-9]+/', strtolower((string)$n)) as $w) if (strlen($w) >= 4 && !in_array($w, ['yard', 'fuel', 'road', 'cardlock', 'station', 'truck', 'stop', 'canada', 'on'], true) && strpos($l, $w) !== false) return 'record';
    if (preg_match('/petro|pilot|flying ?j|husky|esso|shell|sunoco|ultramar|irving|circle ?k|co-?op|fas ?gas|mobil|truck ?stop|travel ?cent|cardlock|pioneer|onroute|loves|\bta\b|chevron|\bbp\b|gas bar|\bgas\b|fuel/', $l)) return 'fuel';
    return '';
}
/** SQL that leaves out the pay-sheet fuel lines a person marked "note only" (dbo.BrokerPayFuelNote, sql/236): a line on the sheet that carried no deduction (a reminder to take it next pay).
 *  $a is the alias (or name) of dbo.BrokerPayFuel in the query. Returns '' when the table is not there, so nothing changes until sql/236 is run. */
function bp_fuel_note_sql($pdo, string $a = 'f'): string {
    static $ok = null;
    if ($ok === null) { try { $ok = (bool)$pdo->query("SELECT OBJECT_ID('dbo.BrokerPayFuelNote', 'U')")->fetchColumn(); } catch (Throwable $e) { $ok = false; } }
    return $ok ? " AND NOT EXISTS (SELECT 1 FROM dbo.BrokerPayFuelNote bn WHERE bn.FuelID = $a.FuelID)" : '';
}
/** SQL that leaves out the deduction lines marked "carried forward" (dbo.BrokerPayItemCarried, sql/237): only a note to take the amount on the next pay. $a = the alias of dbo.BrokerPayItem. '' until sql/237 is run. */
function bp_item_carried_sql($pdo, string $a = 'i'): string {
    static $ok = null;
    if ($ok === null) { try { $ok = (bool)$pdo->query("SELECT OBJECT_ID('dbo.BrokerPayItemCarried', 'U')")->fetchColumn(); } catch (Throwable $e) { $ok = false; } }
    return $ok ? " AND NOT EXISTS (SELECT 1 FROM dbo.BrokerPayItemCarried ic WHERE ic.ItemID = $a.ItemID)" : '';
}
/** [SettlementID => total, with HST, of that sheet's deduction lines marked carried forward]. Empty when nothing is marked or sql/237 has not been run. */
function bp_item_carried_totals($pdo): array {
    $out = [];
    try { foreach ($pdo->query("SELECT c.SettlementID, SUM(ISNULL(i.Total, 0)) AS T FROM dbo.BrokerPayItemCarried c JOIN dbo.BrokerPayItem i ON i.ItemID = c.ItemID GROUP BY c.SettlementID")->fetchAll() as $r) $out[(int)$r['SettlementID']] = (float)$r['T']; }
    catch (Throwable $e) {}
    return $out;
}
/** Is the hand-merge table (sql/99) there? Without it the merge buttons are not offered and nothing changes. */
function bp_fuel_merge_ready($pdo): bool {
    static $ok = null; if ($ok !== null) return $ok;
    try { $ok = (bool)$pdo->query("SELECT OBJECT_ID('dbo.BrokerPayFuelMatch', 'U')")->fetchColumn(); } catch (Throwable $e) { $ok = false; }
    return $ok;
}
/** Whether dbo.BrokerFuelUnitMove (sql/279) exists: fuel purchases a person moved to another unit. */
function bp_fuel_move_ready($pdo): bool {
    static $ok = null; if ($ok !== null) return $ok;
    try { $ok = (bool)$pdo->query("SELECT OBJECT_ID('dbo.BrokerFuelUnitMove', 'U')")->fetchColumn(); } catch (Throwable $e) { $ok = false; }
    return $ok;
}
/** SQL pieces for the unit a fuel purchase counts for, after any move (sql/279). $a is the alias of the fuel source. Returns [join, unit expression, from-unit column];
 *  without the table the purchase's own unit is used and nothing changes. */
function bp_fuel_unit_sql($pdo, string $a = 'fd'): array {
    if (!bp_fuel_move_ready($pdo)) return ['', "LTRIM(RTRIM($a.VehicleNumber))", 'CAST(NULL AS varchar(30))'];
    return [" LEFT JOIN dbo.BrokerFuelUnitMove mv ON mv.RecID = $a.id AND UPPER(LTRIM(RTRIM(mv.FromUnit))) = UPPER(LTRIM(RTRIM($a.VehicleNumber)))", "UPPER(LTRIM(RTRIM(ISNULL(mv.ToUnit, $a.VehicleNumber))))", 'mv.FromUnit'];
}
/**
 * The fuel purchase records the Broker Pay pages check against: the card file plus the daily PetroPass / Stinson / Esso / yard-pump purchases that are not on it yet
 * (dbo.vFuelPurchaseAll), Diesel and DEF, aliased with the FuelDetail column names. VehicleNumber is the unit as bought (a move to another unit is applied
 * by bp_fuel_unit_sql). Ext = 1 for the daily PetroPass / Stinson / Esso purchases, OnCard = 0 for a purchase that is not on the card file yet.
 * Falls back to dbo.FuelDetail (net of fraud) when the view is not there.
 */
function bp_fuel_src($pdo): string {
    static $r = null; if ($r !== null) return $r;
    try {
        $pdo->query("SELECT TOP (1) 1 FROM dbo.vFuelPurchaseAll")->fetchAll();
        $r = "(SELECT COALESCE(p.FuelDetailID, -p.FuelTransactionID) AS id, UPPER(LTRIM(RTRIM(p.UnitNumber))) AS VehicleNumber, p.PurchaseDate, p.Location, p.Litres, p.Invoice, p.OnCardFile AS OnCard, p.ProductType, CASE WHEN p.Source IN ('PetroPass', 'Stinson', 'Esso') THEN 1 ELSE 0 END AS Ext FROM dbo.vFuelPurchaseAll p WHERE p.ProductType IN ('Diesel', 'DEF'))";
    } catch (Throwable $e) { $r = '(SELECT d.*, CAST(1 AS int) AS OnCard, CAST(0 AS int) AS Ext FROM ' . fuel_detail_src() . ' d)'; }
    return $r;
}
/**
 * A pay-sheet fuel line keyed with no purchase date cannot be paired by day, so it is paired by litres alone: the unused fuel record in the period with the same litres (within 0.5),
 * closest litres first, then the earliest date. Diesel first, then DEF (which also marks the record as DEF). Sets ['match'] and ['undated'] = true on the sheet line.
 * $dk is the sheet line's date key ('PurchaseDate' or 'D'). Call after the same-day pairing so dated lines have taken their own records.
 */
function bp_fuel_match_undated(array &$sheet, array $rec, array &$used, array &$defIdx, string $dk): void {
    foreach (['Diesel', 'DEF'] as $ft) {
        foreach ($sheet as $i => $sr) {
            if (($sr['FuelType'] ?? '') !== $ft || !empty($sr['manual']) || (isset($sr['match']) && $sr['match'] !== null) || trim((string)($sr[$dk] ?? '')) !== '') continue;
            $best = null; $bk = 9e9;
            foreach ($rec as $j => $rr) {
                if (isset($used[$j])) continue;
                $lt = abs((float)$rr['Litres'] - (float)$sr['Litres']); if ($lt > 0.5) continue;
                $k = $lt * 1000000 + strtotime((string)$rr['D']) / 100000;
                if ($k < $bk) { $best = $j; $bk = $k; }
            }
            if ($best !== null) { $used[$best] = true; $sheet[$i]['match'] = $best; $sheet[$i]['undated'] = true; if ($ft === 'DEF') $defIdx[$best] = true; }
        }
    }
}
/** The purchases moved away from the unit last checked by bp_fuel_check(), for the note under the table. Pass a list to set it. */
function bp_fuel_moved_out(?array $set = null): array {
    static $v = [];
    if ($set !== null) $v = $set;
    return $v;
}
/**
 * Applies the purchases a person merged by hand (dbo.BrokerPayFuelMatch): a sheet row with FuelID is matched to the record with RecID, whatever the date or litres.
 * Sets $sheet[i]['match'] (record index) and ['manual'] = true; marks the record ['def'] for DEF. Returns the used record indexes. Needs FuelID on sheet rows and RecID on records.
 */
function bp_fuel_apply_manual($pdo, array &$sheet, array &$rec): array {
    $used = [];
    try {
        if (!bp_fuel_merge_ready($pdo)) return $used;
        $ids = []; foreach ($sheet as $x) if (!empty($x['FuelID'])) $ids[] = (int)$x['FuelID'];
        if (!$ids) return $used;
        $map = [];
        foreach (array_chunk($ids, 500) as $ch) {
            $st = $pdo->prepare("SELECT FuelID, FuelDetailID FROM dbo.BrokerPayFuelMatch WHERE FuelID IN (" . implode(',', array_fill(0, count($ch), '?')) . ")");
            $st->execute($ch); foreach ($st->fetchAll() as $r) $map[(int)$r['FuelID']] = (int)$r['FuelDetailID'];
        }
        $byRec = []; foreach ($rec as $j => $rr) if (isset($rr['RecID'])) $byRec[(int)$rr['RecID']] = $j;
        foreach ($sheet as $i => $x) {
            $f = (int)($x['FuelID'] ?? 0);
            if ($f && isset($map[$f], $byRec[$map[$f]]) && !isset($used[$byRec[$map[$f]]])) {
                $j = $byRec[$map[$f]]; $used[$j] = true; $sheet[$i]['match'] = $j; $sheet[$i]['manual'] = true;
                if (($x['FuelType'] ?? '') === 'DEF') $rec[$j]['def'] = true;
            }
        }
    } catch (Throwable $e) {}
    return $used;
}
/**
 * One pay-sheet purchase can be split across several fuel records on the same day (572.12 L on the sheet, 3.49 L + 568.63 L in the records). With no single record
 * matching, two to four unused records of that day whose litres add up (within 0.5) are combined into one record and matched to it.
 * $dk is the sheet's date key ('PurchaseDate' or 'D'); records use 'D'. $sheet[..]['match'] is the record index, $used the taken record indexes.
 */
function bp_fuel_combine_splits(array &$sheet, array &$rec, array &$used, string $dk): void {
    foreach ($sheet as $i => $sr) {
        if (($sr['FuelType'] ?? '') !== 'Diesel' || ($sheet[$i]['match'] ?? null) !== null) continue;
        $cand = []; foreach ($rec as $j => $rr) if (!isset($used[$j]) && $rr['D'] === ($sr[$dk] ?? '')) $cand[] = $j;
        if (count($cand) < 2 || count($cand) > 12) continue;
        $want = (float)$sr['Litres']; $found = null;
        $walk = function (int $from, array $pick, float $sum) use (&$walk, &$found, $cand, $rec, $want) {
            if ($found !== null) return;
            if (count($pick) >= 2 && abs($sum - $want) <= 0.5) { $found = $pick; return; }
            if (count($pick) >= 4) return;
            for ($k = $from; $k < count($cand); $k++) $walk($k + 1, array_merge($pick, [$cand[$k]]), $sum + (float)$rec[$cand[$k]]['Litres']);
        };
        $walk(0, [], 0.0);
        if ($found === null) continue;
        $keep = $found[0]; $lit = 0.0; $cost = 0.0; $big = $keep;
        foreach ($found as $j) { $lit += (float)$rec[$j]['Litres']; $cost += (float)$rec[$j]['BrokerCost']; if ((float)$rec[$j]['Litres'] > (float)$rec[$big]['Litres']) $big = $j; }
        $merged = $rec[$big]; $merged['Litres'] = $lit; $merged['BrokerCost'] = $cost; $merged['StdLoc'] = ($rec[$big]['StdLoc'] ?? '') . ' (' . count($found) . ' purchases)';
        foreach ($found as $j) unset($rec[$j]);
        $rec[$keep] = $merged; $used[$keep] = true; $sheet[$i]['match'] = $keep;
    }
    // A purchase keyed on the wrong day on the pay sheet (Apr 14 on the sheet, Apr 17 in the records): the same litres (within 0.5) at most 7 days apart are matched,
    // and the row says the record's date. Taken only once same-day matches have had their pick.
    foreach ($sheet as $i => $sr) {
        if (($sr['FuelType'] ?? '') !== 'Diesel' || ($sheet[$i]['match'] ?? null) !== null) continue;
        $t0 = strtotime((string)($sr[$dk] ?? '')); if (!$t0) continue;
        $best = null; $bk = [9e9, 9e9];
        foreach ($rec as $j => $rr) {
            if (isset($used[$j])) continue;
            $days = abs((strtotime((string)$rr['D']) - $t0) / 86400); $ld = abs((float)$rr['Litres'] - (float)$sr['Litres']);
            if ($days <= 7 && $ld <= 0.5 && [$ld, $days] < $bk) { $best = $j; $bk = [$ld, $days]; }
        }
        if ($best !== null) { $used[$best] = true; $sheet[$i]['match'] = $best; }
    }
}
/**
 * The union contract's own broker fuel prices: a unit whose local has a contract with broker rates (Local 879 from November 22, 2026: yard $0.80, cardlock $0.85)
 * pays those, not the general Broker Yard / Broker Cardlock price. [unit => [rate code => [start date => price]]], newest start first. The unit's local is the one on its latest pay sheet that has one.
 */
function bp_contract_fuel($pdo): array {
    static $m = null; if ($m !== null) return $m; $m = [];
    try {
        $by = [];
        foreach ($pdo->query("SELECT LTRIM(RTRIM(c.LocalNo)) AS L, r.RateCode, CONVERT(varchar(10), r.EffectiveDate, 23) AS E, r.Amount FROM dbo.UnionContractRate r JOIN dbo.UnionContract c ON c.ContractID = r.ContractID
                              WHERE r.Part = 'Broker' AND r.RateCode IN ('FUEL_YARD', 'FUEL_ROAD', 'FUEL_DEF') AND r.EffectiveDate IS NOT NULL ORDER BY r.EffectiveDate DESC")->fetchAll() as $r) $by[(string)$r['L']][trim((string)$r['RateCode'])][(string)$r['E']] = (float)$r['Amount'];
        if (!$by) return $m;
        foreach ($pdo->query("SELECT UPPER(LTRIM(RTRIM(Unit))) AS U, LTRIM(RTRIM(UnionLocal)) AS L FROM dbo.BrokerPaySettlement WHERE UnionLocal IS NOT NULL ORDER BY PayPeriodEnd DESC, SettlementID DESC")->fetchAll() as $r) {
            $u = (string)$r['U']; if (!isset($seen[$u])) { $seen[$u] = 1; if (isset($by[(string)$r['L']])) $m[$u] = $by[(string)$r['L']]; }
        }
    } catch (Throwable $e) { $m = []; }   // no contract tables or no union local yet: the general rates
    return $m;
}
/** One unit's contract price on a date, or null for the general rate. */
function bp_contract_fuel_rate($pdo, string $unit, string $code, string $day): ?float {
    foreach (bp_contract_fuel($pdo)[strtoupper(trim($unit))][$code] ?? [] as $from => $p) if ($day >= $from) return $p;
    return null;
}
/** The same in SQL, for a query over fd (the fuel purchases): the unit's contract price on the purchase date, else $general. */
function bp_contract_fuel_sql($pdo, string $code, string $unitExpr, string $general): string {
    $g = [];   // units with the same price from the same date share one WHEN; newest date first
    foreach (bp_contract_fuel($pdo) as $u => $codes) if (preg_match('/^[A-Z0-9\-]+$/', (string)$u)) foreach ($codes[$code] ?? [] as $from => $p) $g[$from][number_format($p, 4, '.', '')][] = "'" . $u . "'";
    if (!$g) return $general; krsort($g); $w = '';
    foreach ($g as $from => $ps) foreach ($ps as $p => $us) $w .= " WHEN fd.PurchaseDate >= CAST('" . $from . "' AS date) AND UPPER(LTRIM(RTRIM(" . $unitExpr . "))) IN (" . implode(', ', $us) . ") THEN " . $p;
    return 'CASE' . $w . ' ELSE ' . $general . ' END';
}
/**
 * Adds the Broker rates in force on each pay-sheet purchase's date: DefRate (Broker Yard: DEF is always charged at it) on DEF rows, and YardRate / CardRate
 * on diesel rows (used to price a purchase that has no fuel record). $dk is the sheet's date key ('PurchaseDate' or 'D'). Without the price table nothing is added.
 */
function bp_fuel_attach_rates($pdo, array $sheet, string $dk, string $unit = ''): array {
    try {
        $rc = [];
        $rateOn = function (string $d) use ($pdo, &$rc) {
            if (!isset($rc[$d])) {
                $o = [];
                foreach (['Broker Yard', 'Broker Cardlock'] as $loc) {
                    $q = $pdo->prepare("SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = :l AND fp.StartDate <= CAST(:d AS date) ORDER BY fp.StartDate DESC");
                    $q->execute([':l' => $loc, ':d' => $d]); $v = $q->fetchColumn(); $o[] = ($v === false || $v === null) ? null : (float)$v;
                }
                $rc[$d] = $o;
            }
            return $rc[$d];
        };
        foreach ($sheet as $i => $x) {
            $d = substr((string)($x[$dk] ?? ''), 0, 10); if ($d === '') continue;
            [$yRate, $cRate] = $rateOn($d);
            $yRate = bp_contract_fuel_rate($pdo, $unit, 'FUEL_YARD', $d) ?? $yRate; $cRate = bp_contract_fuel_rate($pdo, $unit, 'FUEL_ROAD', $d) ?? $cRate; $dRate = bp_contract_fuel_rate($pdo, $unit, 'FUEL_DEF', $d) ?? $yRate;
            if (($x['FuelType'] ?? '') === 'DEF') { if ($dRate !== null) $sheet[$i]['DefRate'] = $dRate; }
            else { if ($yRate !== null) $sheet[$i]['YardRate'] = $yRate; if ($cRate !== null) $sheet[$i]['CardRate'] = $cRate; }
        }
    } catch (Throwable $e) { /* without the price table DEF falls back to the pay sheet's own rate and unmatched purchases show no cost */ }
    return $sheet;
}
/**
 * The fuel purchase records (dbo.FuelDetail) for one broker unit over a pay period, priced at the Broker rate (Broker Yard, or Broker Cardlock
 * for an External location -- as on Broker Chargeback), with each pay-sheet diesel purchase paired to a record on the same day with litres
 * within 0.5. $sheet is the unit's BrokerPayFuel rows (PurchaseDate, FuelType, Litres); each gets 'match' (index into rec, or null).
 * Returns ['start' => first day, 'rec' => rows with 'matched', 'sheet' => $sheet with 'match'].
 */
function bp_fuel_check($pdo, string $unit, string $periodEnd, array $sheet): array {
    $st = $pdo->prepare("SELECT CONVERT(varchar(10), DATEADD(day, 1, ISNULL((SELECT MAX(PayPeriodEnd) FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd < CAST(:p1 AS date)), DATEADD(day, -14, CAST(:p2 AS date)))), 23)");
    $st->execute([':p1' => $periodEnd, ':p2' => $periodEnd]);
    $start = (string)$st->fetchColumn();
    [$mvJ, $mvU, $mvF] = bp_fuel_unit_sql($pdo, 'fd');   // a purchase moved to another unit (sql/279) counts for that unit
    $st = $pdo->prepare("
        SELECT fd.id AS RecID, {$mvF} AS MovedFrom, fd.ProductType AS Prod, CONVERT(varchar(10), fd.PurchaseDate, 23) AS D, fd.Location, ISNULL(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) AS StdLoc, CASE WHEN fd.Ext = 1 THEN 'External' ELSE flx.SupplierType END AS SupplierType, fd.OnCard, fd.Litres,
               CASE WHEN fd.Ext = 1 OR flx.SupplierType = 'External' THEN fd.Litres * pr.BrokerCardlock ELSE fd.Litres * pr.BrokerYard END AS BrokerCost
        FROM " . bp_fuel_src($pdo) . " fd{$mvJ} LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
        OUTER APPLY (SELECT " . bp_contract_fuel_sql($pdo, 'FUEL_YARD', $mvU, "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC)") . " AS BrokerYard,
                            " . bp_contract_fuel_sql($pdo, 'FUEL_ROAD', $mvU, "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Cardlock' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC)") . " AS BrokerCardlock) pr
        WHERE {$mvU} = :u AND fd.PurchaseDate >= :a AND fd.PurchaseDate <= :b ORDER BY fd.PurchaseDate, fd.id");
    $st->execute([':u' => trim($unit), ':a' => $start, ':b' => $periodEnd]);
    $rec = $st->fetchAll();
    foreach ($rec as $j => $rr) if (strtoupper(trim((string)($rr['Prod'] ?? ''))) === 'DEF') $rec[$j]['def'] = true;   // DEF bought on a card is DEF, not diesel
    $used = bp_fuel_apply_manual($pdo, $sheet, $rec);   // purchases merged by hand come first
    foreach ($sheet as $i => $sr) {
        if (!empty($sheet[$i]['manual'])) continue;
        $sheet[$i]['match'] = null;
        if (($sr['FuelType'] ?? '') !== 'Diesel') continue;
        $best = null; $bd = 9e9;
        foreach ($rec as $j => $rr) {
            if (isset($used[$j]) || $rr['D'] !== $sr['PurchaseDate']) continue;
            $d = abs((float)$rr['Litres'] - (float)$sr['Litres']);
            if ($d <= 0.5 && $d < $bd) { $best = $j; $bd = $d; }
        }
        if ($best !== null) { $used[$best] = true; $sheet[$i]['match'] = $best; }
    }
    bp_fuel_combine_splits($sheet, $rec, $used, 'PurchaseDate');
    $defIdx = [];   // DEF bought on a card (cardlock) also shows in the fuel records: pair it by day and litres, after the diesel has taken its own
    foreach ($sheet as $i => $sr) {
        if (($sr['FuelType'] ?? '') !== 'DEF' || !empty($sr['manual'])) continue;
        $best = null; $bd = 9e9;
        foreach ($rec as $j => $rr) {
            if (isset($used[$j]) || $rr['D'] !== $sr['PurchaseDate']) continue;
            $d = abs((float)$rr['Litres'] - (float)$sr['Litres']);
            if ($d <= 0.5 && $d < $bd) { $best = $j; $bd = $d; }
        }
        if ($best !== null) { $used[$best] = true; $defIdx[$best] = true; $sheet[$i]['match'] = $best; }
    }
    bp_fuel_match_undated($sheet, $rec, $used, $defIdx, 'PurchaseDate');   // a line keyed with no date is paired by litres
    foreach ($rec as $j => $rr) { $rec[$j]['matched'] = isset($used[$j]); if (isset($defIdx[$j])) $rec[$j]['def'] = true; }
    // Anything left unmatched is looked for in the neighbouring pay periods: a record against the same unit's pay sheets just before and after,
    // and a pay-sheet purchase against the fuel records for the fortnight before and after (litres within 0.5, so dates may differ a little).
    $note = function (string $label, string $end) { return $label . ' (' . date('M j', strtotime($end)) . ')'; };
    try {
        $st = $pdo->prepare("SELECT CONVERT(varchar(10), s.PayPeriodEnd, 23) AS E, f.FuelID, f.FuelType, CONVERT(varchar(10), f.PurchaseDate, 23) AS PurchaseDate, f.Location, f.Vendor, f.YardQty, f.RoadQty, f.Litres
                             FROM dbo.BrokerPaySettlement s JOIN dbo.BrokerPayFuel f ON f.SettlementID = s.SettlementID
                             WHERE LTRIM(RTRIM(s.Unit)) = :u AND f.FuelType = 'Diesel'" . bp_fuel_note_sql($pdo) . " AND s.PayPeriodEnd <> :p1
                               AND s.PayPeriodEnd >= DATEADD(day, -14, CAST(:p2 AS date)) AND s.PayPeriodEnd <= DATEADD(day, 14, CAST(:p3 AS date))");
        $st->execute([':u' => trim($unit), ':p1' => $periodEnd, ':p2' => $periodEnd, ':p3' => $periodEnd]);
        $other = $st->fetchAll(); $usedO = [];
        foreach ($rec as $j => $rr) {
            if ($rr['matched']) continue;
            foreach ($other as $k => $o) if (!isset($usedO[$k]) && abs((float)$o['Litres'] - (float)$rr['Litres']) <= 0.5 && abs((strtotime($o['PurchaseDate']) - strtotime($rr['D'])) / 86400) <= 14) {
                $usedO[$k] = true;
                $rec[$j]['elsewhere'] = $note($o['E'] < $periodEnd ? 'On previous pay' : 'On next pay', $o['E']);
                $rec[$j]['pair'] = ['FuelID' => $o['FuelID'], 'FuelType' => 'Diesel', 'PurchaseDate' => $o['PurchaseDate'], 'Location' => $o['Location'], 'Vendor' => $o['Vendor'], 'YardQty' => $o['YardQty'], 'RoadQty' => $o['RoadQty'], 'Litres' => $o['Litres'], 'PP' => $o['E']];
                break;
            }
        }
        $st = $pdo->prepare("
            SELECT CONVERT(varchar(10), fd.PurchaseDate, 23) AS D, fd.Location, ISNULL(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) AS StdLoc, CASE WHEN fd.Ext = 1 THEN 'External' ELSE flx.SupplierType END AS SupplierType, fd.OnCard, fd.Litres,
                   CASE WHEN fd.Ext = 1 OR flx.SupplierType = 'External' THEN fd.Litres * pr.BrokerCardlock ELSE fd.Litres * pr.BrokerYard END AS BrokerCost
            FROM " . bp_fuel_src($pdo) . " fd{$mvJ} LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
            OUTER APPLY (SELECT " . bp_contract_fuel_sql($pdo, 'FUEL_YARD', $mvU, "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Yard' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC)") . " AS BrokerYard,
                                " . bp_contract_fuel_sql($pdo, 'FUEL_ROAD', $mvU, "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = 'Broker Cardlock' AND fp.StartDate <= fd.PurchaseDate ORDER BY fp.StartDate DESC)") . " AS BrokerCardlock) pr
            WHERE ({$mvU} = :u AND fd.PurchaseDate >= DATEADD(day, -14, CAST(:a AS date)) AND fd.PurchaseDate < CAST(:b AS date))
               OR ({$mvU} = :u2 AND fd.PurchaseDate > CAST(:c AS date) AND fd.PurchaseDate <= DATEADD(day, 14, CAST(:d AS date)))
            ORDER BY fd.PurchaseDate, fd.id");
        $st->execute([':u' => trim($unit), ':a' => $start, ':b' => $start, ':u2' => trim($unit), ':c' => $periodEnd, ':d' => $periodEnd]);
        $near = $st->fetchAll(); $usedN = [];
        foreach ($sheet as $i => $sr) {
            if (($sr['FuelType'] ?? '') !== 'Diesel' || $sr['match'] !== null) continue;
            foreach ($near as $k => $n) if (!isset($usedN[$k]) && abs((float)$n['Litres'] - (float)$sr['Litres']) <= 0.5) {
                $usedN[$k] = true;
                $sheet[$i]['elsewhere'] = 'Record ' . date('M j', strtotime($n['D'])) . ($n['D'] < $start ? ' (previous period)' : ' (next period)');
                $sheet[$i]['pair'] = $n + ['matched' => true];
                break;
            }
        }
    } catch (Throwable $e) { /* the neighbouring-period look is a bonus; the check itself still stands */ }
    $movedOut = [];
    if (bp_fuel_move_ready($pdo)) {   // purchases moved away from this unit in the period (sql/279): listed under the table so they can be put back
        try {
            $mo = $pdo->prepare("SELECT fd.id AS RecID, CONVERT(varchar(10), fd.PurchaseDate, 23) AS D, fd.Location, fd.Litres, mv.ToUnit, mv.MovedBy, CONVERT(varchar(10), mv.MovedAt, 23) AS MovedOn, mv.Note
                FROM " . bp_fuel_src($pdo) . " fd JOIN dbo.BrokerFuelUnitMove mv ON mv.RecID = fd.id AND UPPER(LTRIM(RTRIM(mv.FromUnit))) = UPPER(LTRIM(RTRIM(fd.VehicleNumber)))
                WHERE LTRIM(RTRIM(fd.VehicleNumber)) = :u AND LTRIM(RTRIM(mv.ToUnit)) <> :u2 AND fd.PurchaseDate >= :a AND fd.PurchaseDate <= :b ORDER BY fd.PurchaseDate, fd.id");
            $mo->execute([':u' => trim($unit), ':u2' => trim($unit), ':a' => $start, ':b' => $periodEnd]);
            $movedOut = $mo->fetchAll();
        } catch (Throwable $e) { $movedOut = []; }
    }
    bp_fuel_moved_out($movedOut);
    try {   // a purchase carried from another pay period that a person accepted as correct (dbo.BrokerPayFuelAccept, sql/108): its record counts in the totals of the pay it was charged on
        $acc = []; foreach ($pdo->query("SELECT FuelID FROM dbo.BrokerPayFuelAccept")->fetchAll() as $a) $acc[(int)$a['FuelID']] = true;
        foreach ($sheet as $i => $sr) if (!empty($sr['pair']) && !empty($sr['FuelID']) && isset($acc[(int)$sr['FuelID']])) $sheet[$i]['accepted'] = true;
        foreach ($rec as $j => $rr) if (!empty($rr['pair']['FuelID']) && isset($acc[(int)$rr['pair']['FuelID']])) $rec[$j]['accepted'] = true;
    } catch (Throwable $e) { /* sql/108 not run: nothing is accepted */ }
    $sheet = bp_fuel_attach_rates($pdo, $sheet, 'PurchaseDate', $unit);
    return ['start' => $start, 'rec' => $rec, 'sheet' => $sheet];
}

/**
 * Units whose diesel on the pay sheet does not agree with the fuel purchase records (dbo.FuelDetail) for the pay period (more than $tol litres apart).
 * Returns [SettlementID => ['sheet' => litres on the pay sheet, 'rec' => litres in the records, 'kind' => 'missing' | 'extra']]:
 * missing = fuel was bought but is not all on the pay sheet; extra = the pay sheet lists more than the records show.
 */
function bp_fuel_flags($pdo, string $periodEnd, float $tol = 2.0): array {
    $st = $pdo->prepare("SELECT CONVERT(varchar(10), DATEADD(day, 1, ISNULL((SELECT MAX(PayPeriodEnd) FROM dbo.BrokerPaySettlement WHERE PayPeriodEnd < CAST(:p1 AS date)), DATEADD(day, -14, CAST(:p2 AS date)))), 23)");
    $st->execute([':p1' => $periodEnd, ':p2' => $periodEnd]);
    $start = (string)$st->fetchColumn();
    [$mvJ, $mvU] = bp_fuel_unit_sql($pdo, 'fd');   // a purchase moved to another unit (sql/279) counts for that unit
    // purchases a person accepted as carried from another pay period (sql/108): this sheet's accepted ones add the record bought in the neighbouring period; an accepted purchase on a neighbouring sheet
    // dated inside this period takes that record back out, because it was charged on the other pay
    $hasAcc = (bool)$pdo->query("SELECT OBJECT_ID('dbo.BrokerPayFuelAccept', 'U')")->fetchColumn();
    $addL = $hasAcc ? " + ISNULL((SELECT SUM(f.Litres) FROM dbo.BrokerPayFuel f JOIN dbo.BrokerPayFuelAccept a ON a.FuelID = f.FuelID WHERE f.SettlementID = s.SettlementID AND f.FuelType = 'Diesel' AND f.PurchaseDate < :a2), 0)
               - ISNULL((SELECT SUM(f.Litres) FROM dbo.BrokerPayFuel f JOIN dbo.BrokerPayFuelAccept a ON a.FuelID = f.FuelID JOIN dbo.BrokerPaySettlement o ON o.SettlementID = f.SettlementID
                         WHERE LTRIM(RTRIM(o.Unit)) = LTRIM(RTRIM(s.Unit)) AND o.PayPeriodEnd > s.PayPeriodEnd AND f.FuelType = 'Diesel' AND f.PurchaseDate >= :a3 AND f.PurchaseDate <= :b3), 0)" : "";
    $ns = bp_fuel_note_sql($pdo);
    $st = $pdo->prepare("
        SELECT s.SettlementID,
               ISNULL((SELECT SUM(f.Litres) FROM dbo.BrokerPayFuel f WHERE f.SettlementID = s.SettlementID AND f.FuelType = 'Diesel'{$ns}), 0) AS SheetL,
               ISNULL((SELECT SUM(fd.Litres) FROM " . bp_fuel_src($pdo) . " fd{$mvJ} WHERE {$mvU} = LTRIM(RTRIM(s.Unit)) AND UPPER(LTRIM(RTRIM(ISNULL(fd.ProductType, '')))) <> 'DEF' AND fd.PurchaseDate >= :a AND fd.PurchaseDate <= :b), 0)$addL AS RecL
        FROM dbo.BrokerPaySettlement s WHERE s.PayPeriodEnd = :p");
    $par = [':a' => $start, ':b' => $periodEnd, ':p' => $periodEnd]; if ($hasAcc) { $par[':a2'] = $start; $par[':a3'] = $start; $par[':b3'] = $periodEnd; }
    $st->execute($par);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $d = (float)$r['RecL'] - (float)$r['SheetL'];
        if (abs($d) > $tol) $out[(int)$r['SettlementID']] = ['sheet' => (float)$r['SheetL'], 'rec' => (float)$r['RecL'], 'kind' => $d > 0 ? 'missing' : 'extra'];
    }
    return $out;
}

/**
 * One table with the pay-sheet fuel purchases and the fuel purchase records lined up side by side. A purchase that is on both sides shares a row;
 * one that is on only one side gets a placeholder on the other. Totals sit at the bottom.
 *   $sheet: BrokerPayFuel rows (FuelType, PurchaseDate or D, Location, YardQty, RoadQty, Litres, optional PP, 'match' = index into $rec or null, optional 'elsewhere')
 *   $rec:   FuelDetail rows (D, StdLoc, SupplierType, Litres, BrokerCost, 'matched', optional 'elsewhere')
 *   $pp:    show the pay period each pay-sheet purchase belongs to (for a span of several periods)
 *   $fill:  size the table to the window (assets/table-fill.js) so the page stays put and only the rows scroll, with both header rows pinned
 */
function bp_fuel_aligned(array $sheet, array $rec, bool $pp = false, bool $fill = false, array $ded = [], bool $dedBand = true, string $gpsUnit = '', bool $canMerge = false, bool $canAccept = false): void {   // $gpsUnit: when given, each row's date gets a GPS button (fuel/gps-stops.php) to see where that unit's truck stopped   // $ded: the fuel / DEF deduction items (PP, Item, Category, Amount, HST, Total), listed under the pay sheet columns
    static $css = false;
    if (!$css) { $css = true; ?>
<style>
.fa-table th, .fa-table td { white-space: nowrap; padding: 3px 8px; line-height: 1.25; }
.fa-table thead th { padding: 4px 8px; }
.fa-table td.num, .fa-table th.num { text-align: right; font-family: var(--font-mono); }
.fa-table .fa-grp th { height: 24px; box-sizing: border-box; text-align: center; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-soft); border-bottom: 0; padding: 4px 8px 0; }
.fa-table .fa-grp th.fa-s { box-shadow: inset 0 -3px 0 #3b78c8; } .fa-table .fa-grp th.fa-r { box-shadow: inset 0 -3px 0 #5b8f7b; }
.fa-table thead tr.fa-tot-h th { font-weight: 700; border-top: 2px solid var(--ink); text-align: left; text-transform: none; letter-spacing: 0; font-size: 14px; color: var(--ink); }
.fa-table thead tr.fa-tot-h th.num { text-align: right; }
.fa-table thead tr.fa-tot-h th.fa-diff { font-size: 14px; font-weight: 700; text-align: left; }
.fa-table th.fa-bad { background: #f5b8b2; color: #7a0f08; }
.fa-table td.fa-split, .fa-table th.fa-split { border-left: 2px solid var(--line); }
.fa-table td.fa-none { text-align: center; color: var(--ink-soft); font-style: italic; }
.fa-table tr.fa-one td { background: rgba(214, 160, 40, .14); }
.fa-table tr.fa-found td { background: rgba(42, 111, 176, .10); }
.fa-table td.fa-warn { color: var(--nodata); font-weight: 600; } .fa-table td.fa-else { color: #2a6fb0; font-weight: 600; } .fa-table td.fa-dim { color: var(--ink-soft); }
.fa-gps { font-size: 10px; padding: 0 5px; margin-left: 4px; cursor: pointer; vertical-align: middle; }
#faGpsDlg { border: 1px solid #888; border-radius: 6px; padding: 14px 16px; width: 860px; max-width: 96vw; max-height: 86vh; overflow: auto; }
#faGpsDlg table { width: 100%; border-collapse: collapse; font-size: 13px; } #faGpsDlg th, #faGpsDlg td { padding: 3px 8px; text-align: left; border-bottom: 1px solid var(--line); white-space: nowrap; } #faGpsDlg td.num { text-align: right; }
#faGpsDlg tr.g-rec td { background: rgba(42,111,176,.14); font-weight: 600; } #faGpsDlg tr.g-fuel td { background: rgba(214,160,40,.16); }
.fa-tools { margin: 0 0 6px; font-size: 13px; }
.fa-table tr[hidden] { display: none; }
.fa-table td.fa-bad { background: #f5b8b2; color: #7a0f08; font-weight: 700; }
.fa-table tr.fa-xmiss { display: none; }
.fa-table tr.fa-total td { font-weight: 700; border-top: 2px solid var(--ink); }
</style>
<?php }
    $rows = [];
    $n = 0;
    foreach ($sheet as $s) {   // $ext marks a side that comes from the neighbouring pay period: shown on the row, but not counted in the totals
        $d = (string)($s['PurchaseDate'] ?? $s['D'] ?? '');
        $m = $s['match'] ?? null;
        $r = ($m !== null && isset($rec[$m])) ? $rec[$m] : null; $ext = '';
        if (!$r && !empty($s['pair'])) { $r = $s['pair']; $ext = 'r'; }
        $rows[] = ['d' => $d, 'o' => $n++, 's' => $s, 'r' => $r, 'ext' => $ext];
    }
    foreach ($rec as $r) if (empty($r['matched'])) {
        if (!empty($r['pair'])) $rows[] = ['d' => (string)$r['D'], 'o' => $n++, 's' => $r['pair'], 'r' => $r, 'ext' => 's'];
        else $rows[] = ['d' => (string)$r['D'], 'o' => $n++, 's' => null, 'r' => $r, 'ext' => ''];
    }
    usort($rows, fn($a, $b) => [$a['d'], $a['o']] <=> [$b['d'], $b['o']]);
    // DEF is not in the fuel records, so it is priced at the Broker Yard rate: taken from the yard purchases on this table (the one nearest the date),
    // or, with none, from what the pay sheet deducted for DEF per litre
    $yr = []; foreach ($rec as $r) if (($r['SupplierType'] ?? '') !== 'External' && (float)$r['Litres'] > 0 && $r['BrokerCost'] !== null) $yr[(string)$r['D']] = (float)$r['BrokerCost'] / (float)$r['Litres'];
    ksort($yr); $defL = 0.0; foreach ($sheet as $x) if (($x['FuelType'] ?? '') === 'DEF') $defL += (float)$x['Litres'];
    $defA = 0.0; foreach ($ded as $i) if (($i['Category'] ?? '') === 'DEF') $defA += (float)$i['Amount'];
    // DEF is charged at the rate the pay sheet charged its fuel (the same whether it was bought on the road or in the yard): the Fuel - Yard deduction per
    // yard litre for the pay period, or all the fuel deducted per diesel litre when there is no yard line
    $pyL = $pdL = $pyA = $paA = []; foreach ($sheet as $x) if (($x['FuelType'] ?? '') === 'Diesel') { $k = (string)($x['PP'] ?? ''); $pyL[$k] = ($pyL[$k] ?? 0) + (float)$x['YardQty']; $pdL[$k] = ($pdL[$k] ?? 0) + (float)$x['Litres']; }
    foreach ($ded as $i) if (($i['Category'] ?? '') === 'Fuel') { $k = (string)($i['PP'] ?? ''); $paA[$k] = ($paA[$k] ?? 0) + (float)$i['Amount']; if (stripos((string)($i['Item'] ?? ''), 'yard') !== false) $pyA[$k] = ($pyA[$k] ?? 0) + (float)$i['Amount']; }
    $payRate = function (string $k) use ($pyL, $pdL, $pyA, $paA) { if (($pyL[$k] ?? 0) > 0 && ($pyA[$k] ?? 0) > 0) return $pyA[$k] / $pyL[$k]; if (($pdL[$k] ?? 0) > 0 && ($paA[$k] ?? 0) > 0) return $paA[$k] / $pdL[$k]; return null; };
    $defRate = function (string $d, string $k = '') use ($yr, $defL, $defA, $payRate) { $pr = $payRate($k); if ($pr !== null) return $pr; $best = null; foreach ($yr as $k => $v) { if ($k <= $d) $best = $v; elseif ($best === null) { $best = $v; break; } else break; } return $best ?? ($defL > 0 && $defA > 0 ? $defA / $defL : null); };
    $sCols = $pp ? 7 : 6;   // Type, Location, [Pay period], Yard, Road, Litres, Cost
    $stL = $stC = $ovL = $ovC = 0.0; $stN = $ovN = 0; $drL = $drC = 0.0; $dC = $dCr = $tC = $tCr = 0.0; $tY = $tR = $tL = $dY = $dR = $dL = $rL = $rC = 0.0; $hasDef = false;
    ?>
<?php $anyDef = false; foreach ($rows as $x) if ((($x['s']['FuelType'] ?? '') === 'DEF') || !empty($x['r']['def'])) { $anyDef = true; break; }
if ($fill): ?>
<div class="fa-tools"><label>Show <select id="faMiss"><option value="">All purchases</option><option value="both">Missed (either way)</option><option value="pay">Missed on pay (record only)</option><option value="rec">Missed in fuel records (pay sheet only)</option></select></label> <span style="margin-right:16px"></span><?php $hasDefAny = $anyDef || array_filter($ded, fn($i) => ($i['Category'] ?? '') === 'DEF'); ?><label style="cursor:<?= $hasDefAny ? 'pointer' : 'default' ?>;<?= $hasDefAny ? '' : 'opacity:.55' ?>"><input type="checkbox" id="faNoDef"<?= $hasDefAny ? '' : ' disabled' ?>> Exclude DEF</label> <span class="fa-dim" style="font-size:12px"><?= $hasDefAny ? 'hides the DEF purchases, the DEF total and the DEF deduction' : 'no DEF for this unit in these dates' ?></span>
<?php if ($canMerge): ?><span style="margin-left:16px"><button type="button" id="faMerge" disabled>Merge selected</button> <span class="fa-dim" style="font-size:12px" id="faMergeHint">tick one Pay sheet only row and one Record only row that are the same purchase (a keying error), then merge</span></span>
<span style="margin-left:16px"><button type="button" id="faMove" disabled>Move selected to another unit</button> <span class="fa-dim" style="font-size:12px" id="faMoveHint">tick the fuel records bought for the wrong unit, then move them</span></span><?php endif; ?></div>
<?php endif; ?>
<?php ob_start(); ?>
<div class="table-scroll<?= $fill ? ' table-fill' : '' ?>"<?= $fill ? ' data-fit-below' : '' ?>><table class="report-table fa-table"><thead>
<tr class="fa-grp"><th></th><th colspan="<?= $sCols ?>" class="fa-s fa-split">On the pay sheet</th><th colspan="5" class="fa-r fa-split">Fuel purchase records</th><th class="fa-split"></th></tr>
<tr class="fa-hd2" id="faHd2"><th>Date</th><th class="fa-split">Type</th><th>Location</th><?php if ($pp): ?><th>Pay period</th><?php endif; ?><th class="num">Yard</th><th class="num">Road</th><th class="num">Litres</th><th class="num" title="Pay sheet litres at the broker rate of the matching fuel record (before tax)">Cost</th>
    <th class="fa-split">Location</th><th>Type</th><th class="num">Litres</th><th class="num">Broker rate</th><th class="num">Broker cost</th><th class="fa-split">Check</th></tr>{{TOTALS}}</thead><tbody>
<?php ob_start(); foreach ($rows as $x): $s = $x['s']; $r = $x['r'];
    $isDef = $s && ($s['FuelType'] ?? '') === 'DEF';
    $sc = null; $scr = 0.0; $est = false; if ($s && $isDef && isset($s['DefRate'])) { $scr = (float)$s['Litres'] * (float)$s['DefRate']; $sc = round($scr, 2); }   // DEF is charged at the Broker Yard rate on its date, road or yard
    elseif ($s && $isDef) { $dr = $defRate((string)($s['PurchaseDate'] ?? $s['D'] ?? ''), (string)($s['PP'] ?? '')); if ($dr !== null) { $scr = (float)$s['Litres'] * $dr; $sc = round($scr, 2); } }
    elseif ($s && !$r && !$isDef && (isset($s['YardRate']) || isset($s['CardRate']))) { $scr = (float)$s['YardQty'] * (float)($s['YardRate'] ?? 0) + (float)$s['RoadQty'] * (float)($s['CardRate'] ?? 0); $sc = round($scr, 2); $est = true; }   // no fuel record: yard litres at the Broker Yard rate and road litres at the Broker Cardlock rate on that date
    elseif ($s && $r && !$isDef && (float)$r['Litres'] > 0 && $r['BrokerCost'] !== null) { $scr = (float)$s['Litres'] * (float)$r['BrokerCost'] / (float)$r['Litres']; $sc = round($scr, 2); }   // the sheet's dollars: its litres at the matched record's rate
    $ext = $x['ext'];
    $acc = ($ext === 'r' && !empty($s['accepted'])) || ($ext === 's' && !empty($r['accepted']));   // carried from another pay period and accepted as correct
    $rCount = $r && ($ext === '' || ($ext === 'r' && $acc) || ($ext === 's' && !$acc));   // a record counts toward the pay it was charged on
    $fidA = $ext !== '' ? (int)($s['FuelID'] ?? 0) : 0;
    $dl = 0.0; $dcost = 0.0;   // a linked pair keeps both litres: the pay sheet is what was charged, the record is what was pumped. The difference stays visible as still to charge
    if ($s && $r && $ext === '' && !$isDef && (float)$r['Litres'] > 0 && $r['BrokerCost'] !== null && abs((float)$r['Litres'] - (float)$s['Litres']) > 0.5) { $dl = (float)$r['Litres'] - (float)$s['Litres']; $dcost = $dl * (float)$r['BrokerCost'] / (float)$r['Litres']; if ($dl > 0) { $stL += $dl; $stC += $dcost; $stN++; } else { $ovL += -$dl; $ovC += -$dcost; $ovN++; } }
    $one = !$isDef && (!$s || !$r);
    $note = $ext === 'r' ? ($s['elsewhere'] ?? '') : ($ext === 's' ? ($r['elsewhere'] ?? '') : '');
    if ($s && $ext !== 's') { if ($isDef) { $hasDef = true; $dY += (float)$s['YardQty']; $dR += (float)$s['RoadQty']; $dL += (float)$s['Litres']; $dC += (float)$sc; $dCr += (float)$scr; } else { $tY += (float)$s['YardQty']; $tR += (float)$s['RoadQty']; $tL += (float)$s['Litres']; $tC += (float)$sc; $tCr += (float)$scr; } }
    if ($rCount) { if (!empty($r['def'])) { $drL += (float)$r['Litres']; $drC += (float)$r['BrokerCost']; } else { $rL += (float)$r['Litres']; $rC += (float)$r['BrokerCost']; } } ?>
    <tr class="<?= $ext !== '' ? 'fa-found' : ($one ? 'fa-one' : '') ?>" data-miss="<?= (!$s && $r) ? 'pay' : (($s && !$r) ? 'rec' : '') ?>"<?php if (!$isDef && !($r && !empty($r['def']))): $cp = $s && $ext !== 's'; $cr = $rCount; ?> data-ny="<?= $cp ? (float)$s['YardQty'] : 0 ?>" data-nr="<?= $cp ? (float)$s['RoadQty'] : 0 ?>" data-nl="<?= $cp ? (float)$s['Litres'] : 0 ?>" data-nc="<?= $cp ? (float)$scr : 0 ?>" data-rl="<?= $cr ? (float)$r['Litres'] : 0 ?>" data-rc="<?= $cr ? (float)$r['BrokerCost'] : 0 ?>"<?php endif; ?><?= ($isDef || (!$s && $r && !empty($r['def']))) ? ' data-def="1"' : '' ?>><td data-v="<?= h($x['d']) ?>"><?= h(bp_date($x['d'], false)) ?><?php if ($gpsUnit !== ''): ?> <button type="button" class="fa-gps" data-d="<?= h(substr((string)$x['d'], 0, 10)) ?>" title="Where was the truck around this date? (GPS stops)">GPS</button><?php endif; ?></td>
<?php if ($s): ?>
        <td class="fa-split"><?= h($s['FuelType']) ?></td><td title="<?= h($s['Vendor'] ?? '') ?>"><?= h($s['Location']) ?><?= $ext === 's' ? ' <span class="fa-dim">(' . h(bp_date($s['PurchaseDate'] ?? '', false)) . ')</span>' : '' ?></td><?php if ($pp): ?><td class="fa-dim"><?= h(bp_date($s['PP'] ?? '', false)) ?></td><?php endif; ?>
        <td class="num"><?= h(number_format((float)$s['YardQty'], 2)) ?></td><td class="num"><?= h(number_format((float)$s['RoadQty'], 2)) ?></td><td class="num<?= (abs((float)$s['YardQty'] + (float)$s['RoadQty'] - (float)$s['Litres']) > 0.005 || ($r && !$isDef && abs((float)$s['Litres'] - (float)$r['Litres']) > 0.5)) ? ' fa-bad' : '' ?>"><?= h(number_format((float)$s['Litres'], 2)) ?></td><td class="num<?= $isDef ? '{{LD}}' : (($s && $r && !$isDef && $sc !== null && $r['BrokerCost'] !== null && abs($sc - (float)$r['BrokerCost']) > 0.05) ? ' fa-bad' : '') ?>"><?= $sc !== null ? ($est ? '<span title="No fuel record for this purchase: priced at the Broker rate on its date" style="font-style:italic">~' . h(bp_money($sc)) . '</span>' : h(bp_money($sc))) : '' ?></td>
<?php else: ?>
        <td class="fa-split fa-none" colspan="<?= $sCols ?>">&mdash; not on the pay sheet &mdash;</td>
<?php endif; ?>
<?php if ($r): $isExt = ($r['SupplierType'] ?? '') === 'External'; ?>
        <td class="fa-split" title="<?= h($r['Location'] ?? '') ?>"><?= h($r['StdLoc']) ?><?= $ext === 'r' ? ' <span class="fa-dim">(' . h(bp_date($r['D'], false)) . ')</span>' : '' ?></td><td class="fa-dim"><?= $isExt ? 'Cardlock' : 'Yard' ?><?= (isset($r['OnCard']) && (int)$r['OnCard'] === 0) ? ' <span class="fa-warn" title="From the daily feed. Not on the card file yet, so not matched to the fuel tax records until it arrives">&middot; feed</span>' : '' ?></td><td class="num"><?= h(number_format((float)$r['Litres'], 2)) ?></td>
        <td class="num"><?= (float)$r['Litres'] > 0 && $r['BrokerCost'] !== null ? h(number_format((float)$r['BrokerCost'] / (float)$r['Litres'], 4)) : '' ?></td><td class="num"><?= h(bp_money($r['BrokerCost'])) ?></td>
<?php else: ?>
        <td class="fa-split fa-none" colspan="5"><?= $isDef ? '&mdash; no DEF in the fuel records &mdash;' : '&mdash; no fuel record &mdash;' ?></td>
<?php endif; ?>
<?php $moveTxt = ($r && !empty($r['MovedFrom'])) ? ' <b class="fa-warn" title="This fuel record was bought on unit ' . h(trim((string)$r['MovedFrom'])) . ' and moved to this unit">&middot; moved from ' . h(trim((string)$r['MovedFrom'])) . '</b>' . ($canMerge && !empty($r['RecID']) ? ' <button type="button" class="fa-unmove" data-rec="' . (int)$r['RecID'] . '" title="Put this purchase back on ' . h(trim((string)$r['MovedFrom'])) . '" style="font-size:10px;padding:0 5px;cursor:pointer">Undo move</button>' : '') : '';
   $noteBtn = ($canMerge && $s && !empty($s['FuelID'])) ? ' <button type="button" class="fa-note" data-fuel="' . (int)$s['FuelID'] . '" title="This line was only a note on the pay sheet (nothing was deducted). Leave it out of the checks" style="font-size:10px;padding:0 5px;cursor:pointer">Note only</button>' : ''; ?>
        <td class="fa-split <?= ($note !== '' || ($s && $r && $ext === '' && substr((string)($s['PurchaseDate'] ?? $s['D'] ?? ''), 0, 10) !== (string)$r['D'])) ? 'fa-else' : ($one ? 'fa-warn' : 'fa-dim') ?>"><?php if ($canMerge && $ext === '' && !$isDef && $s && !$r && !empty($s['FuelID'])): ?><input type="checkbox" class="fa-pick" data-side="s" data-id="<?= (int)$s['FuelID'] ?>" title="Pick to merge with a fuel record"> <?php elseif ($canMerge && $ext === '' && !$s && $r && empty($r['def']) && !empty($r['RecID'])): ?><input type="checkbox" class="fa-pick" data-side="r" data-id="<?= (int)$r['RecID'] ?>" title="Pick to merge with a pay-sheet purchase"> <?php endif; ?><?php if ($canMerge && $ext === '' && $r && !empty($r['RecID']) && ($s || !empty($r['def']))): ?><input type="checkbox" class="fa-mv" data-id="<?= (int)$r['RecID'] ?>" title="Pick to move this fuel record to another unit"> <?php endif; ?><?= $isDef && !$r ? 'DEF' : (($s && $r && !empty($s['manual'])) ? 'Merged by hand' . ($canMerge && !empty($s['FuelID']) ? ' <button type="button" class="fa-unmerge" data-fuel="' . (int)$s['FuelID'] . '" style="font-size:10px;padding:0 5px;cursor:pointer">Unmerge</button>' : '') : ($ext !== '' ? h($note) . ($acc ? ' - correct' : '') . ($canAccept && $fidA ? ($acc ? ' <button type="button" class="fa-unacc" data-fuel="' . $fidA . '" style="font-size:10px;padding:0 5px;cursor:pointer">Undo</button>' : ' <button type="button" class="fa-acc" data-fuel="' . $fidA . '" title="This fuel was charged on this pay from another pay period, and that is correct" style="font-size:10px;padding:0 5px;cursor:pointer">Mark correct</button>') : '') : ($s && $r ? (substr((string)($s['PurchaseDate'] ?? $s['D'] ?? ''), 0, 10) !== (string)$r['D'] ? 'Matched, record dated ' . h(bp_date($r['D'], false)) : 'Matched') : ($s ? 'Pay sheet only' : 'Record only')))) ?><?= !empty($s['outside']) ? ' <b class="fa-warn" title="The date keyed on the pay sheet is outside this sheet\'s pay period">&middot; Date outside period</b>' : '' ?><?= $dl > 0 ? ' <b class="fa-warn fa-still" title="The fuel record has more litres than the pay sheet charged. Both figures are kept; this is the part still to charge">&middot; ' . h(number_format($dl, 2)) . ' L not charged &middot; ' . h(bp_money($dcost)) . '</b>' : ($dl < 0 ? ' <b class="fa-warn fa-still" title="The pay sheet charged more litres than the fuel record shows. Both figures are kept">&middot; ' . h(number_format(-$dl, 2)) . ' L over-charged &middot; ' . h(bp_money(-$dcost)) . '</b>' : '') ?><?= $moveTxt ?><?= $noteBtn ?></td></tr>
<?php endforeach; $rowsHtml = ob_get_clean(); ?>
    <?php if ($drL > 0) $hasDef = true;   // DEF records count whether or not a pay-sheet DEF line pairs with them
    $gL = abs($tL - $rL) <= 0.5 ? '' : 'fa-bad'; $dedF = 0.0; $hasFuelDed = false; foreach ($ded as $i) if (($i['Category'] ?? '') === 'Fuel') { $dedF += (float)$i['Amount']; $hasFuelDed = true; }
        $payC = $hasFuelDed ? $dedF : $tCr;   // with the deductions known, the total is what the pay sheet really took, not litres at the record rate
        $gC = (abs($payC - $rC) <= 0.5 && !($hasFuelDed && abs($dedF - $tC) > 0.05)) ? '' : 'fa-bad';   // red too when the total is not the sum of the cost lines above it
        $gDsum = ($defA > 0 && $hasDef && abs($defA - $dC) > 0.05); $gD = ($defA > 0 && $hasDef) ? ((abs($defA - $dCr) <= 0.5 && !$gDsum) ? '' : 'fa-bad') : '';   // DEF deducted must equal its litres at the Broker Yard rate (and the cost lines must add to it)
        $gCsum = ($hasFuelDed && abs($dedF - $tC) > 0.05);
        echo strtr($rowsHtml, ['{{LD}}' => $gDsum ? ' fa-bad' : '']);   // DEF lines turn red when their total does not add up; a diesel line is red only when it differs from the record it is matched to
        bp_fuel_verdict(['fuelBad' => $gCsum, 'defBad' => $gDsum]);   // the Deductions table goes red only when it does not add up to the cost lines; fuel that was never charged is a note under the table ?>   <?php /* totals: red when the pay sheet and the fuel records differ (litres by more than 0.5, cost by more than $0.50); nothing when they agree */ ?>
<?php $diffTxt = function (float $l, float $c): string { if (abs($l) < 0.005 && abs($c) < 0.005) return '<span class="fa-dim">no difference</span>';   // pay sheet minus fuel records
    $f = fn(float $v, string $pre) => $pre . ($v < 0 ? '-' : '+') . number_format(abs($v), 2);
    return '<span title="Pay sheet minus fuel records">' . h($f($l, '') . ' L') . ' &middot; ' . h(($c < 0 ? '-' : '+') . bp_money(abs($c))) . '</span>'; }; ?>
<?php ob_start(); ?>
    <tr class="fa-total fa-tot-h"><th>Diesel total</th><th class="fa-split"></th><th></th><?php if ($pp): ?><th></th><?php endif; ?><th class="num" data-t="ny"><?= h(number_format($tY, 2)) ?></th><th class="num" data-t="nr"><?= h(number_format($tR, 2)) ?></th><th class="num <?= $gL ?>" data-t="nl"><?= h(number_format($tL, 2)) ?></th><th class="num <?= $gC ?>" data-t="nc"><?= h(bp_money($payC)) ?></th>
        <th class="fa-split"></th><th></th><th class="num <?= $gL ?>" data-t="rl"><?= h(number_format($rL, 2)) ?></th><th></th><th class="num <?= $gC ?>" data-t="rc"><?= h(bp_money($rC)) ?></th><th class="fa-split fa-diff" data-t="diff"><?= $diffTxt($tL - $rL, $payC - $rC) ?></th></tr>
<?php if ($hasDef): ?>
    <tr class="fa-total fa-tot-h" data-def="1"><th>DEF total</th><th class="fa-split"></th><th></th><?php if ($pp): ?><th></th><?php endif; ?><th class="num"><?= h(number_format($dY, 2)) ?></th><th class="num"><?= h(number_format($dR, 2)) ?></th><th class="num"><?= h(number_format($dL, 2)) ?></th><th class="num <?= $gD ?>"><?= h(bp_money($defA > 0 ? $defA : $dCr)) ?></th>
        <th class="fa-split"></th><th></th><th class="num"><?= $drL > 0 ? h(number_format($drL, 2)) : '' ?></th><th></th><th class="num"><?= $drL > 0 ? h(bp_money($drC)) : '' ?></th><th class="fa-split fa-diff"><?= $drL > 0 ? $diffTxt($dL - $drL, ($defA > 0 ? $defA : $dCr) - $drC) : '' ?></th></tr>
<?php endif; ?>
<?php $totHtml = ob_get_clean(); ?>
<?php if ($ded && $dedBand): $dA = 0.0; ?>
    <tr class="fa-total"><td colspan="<?= 1 + $sCols ?>">Deducted on the pay</td><td class="fa-split" colspan="5"></td><td class="fa-split"></td></tr>
<?php foreach ($ded as $i): $dA += (float)$i['Amount']; ?>
    <tr data-amt="<?= h((float)$i['Amount']) ?>"<?= ($i['Category'] ?? '') === 'DEF' ? ' data-def="1"' : '' ?>><td><?= h(bp_date($i['PP'] ?? '', false)) ?></td><td class="fa-split">Deducted</td><td title="<?= h('HST ' . bp_money($i['HST'] ?? 0) . ', total ' . bp_money($i['Total'] ?? 0)) ?>"><?= h($i['Item']) ?></td><?php if ($pp): ?><td></td><?php endif; ?><td></td><td></td><td></td><td class="num" title="<?= h('HST ' . bp_money($i['HST'] ?? 0) . ', total ' . bp_money($i['Total'] ?? 0)) ?>"><?= h(bp_money($i['Amount'])) ?></td><td class="fa-split" colspan="5"></td><td class="fa-split"></td></tr>
<?php endforeach; ?>
    <tr class="fa-total"><td>Deducted total</td><td class="fa-split"></td><td></td><?php if ($pp): ?><td></td><?php endif; ?><td></td><td></td><td></td><td class="num" id="faDedTot"><?= h(bp_money($dA)) ?></td><td class="fa-split" colspan="5"></td><td class="fa-split"></td></tr>
<?php endif; ?>
</tbody></table></div>
<?php if ($stN || $ovN): ?>
<div class="fa-still-note" id="faStill" style="font-size:12px;margin:6px 2px"><?php if ($stN): ?><b class="fa-warn">Still to charge: <?= h(number_format($stL, 2)) ?> L &middot; <?= h(bp_money($stC)) ?></b> <span class="fa-dim">on <?= (int)$stN ?> linked purchase<?= $stN === 1 ? '' : 's' ?> where the fuel record has more litres than the pay sheet charged (the pay sheet and the record both keep their own litres)</span><?php endif; ?><?php if ($ovN): ?><?= $stN ? ' &middot; ' : '' ?><b class="fa-warn">Over-charged: <?= h(number_format($ovL, 2)) ?> L &middot; <?= h(bp_money($ovC)) ?></b> <span class="fa-dim">on <?= (int)$ovN ?> purchase<?= $ovN === 1 ? '' : 's' ?></span><?php endif; ?></div>
<?php endif; ?>
<?php $mo = bp_fuel_moved_out(); if ($mo): ?>
<div class="fa-dim" id="faMovedOut" style="font-size:12px;margin:6px 2px"><b><?= count($mo) ?> fuel record<?= count($mo) === 1 ? '' : 's' ?> moved off this unit:</b>
<?php foreach ($mo as $m): ?>
  <span style="white-space:nowrap;margin-right:12px"><?= h(bp_date($m['D'], false)) ?> <?= h($m['Location']) ?> <?= h(number_format((float)$m['Litres'], 2)) ?> L &rarr; <?= strtoupper(trim((string)$m['ToUnit'])) === 'NONE' ? 'hidden (a leftover duplicate)' : 'unit ' . h(trim((string)$m['ToUnit'])) ?><?= $canMerge ? ' <button type="button" class="fa-unmove" data-rec="' . (int)$m['RecID'] . '" title="Put this purchase back on this unit (moved by ' . h($m['MovedBy']) . ' on ' . h($m['MovedOn']) . ')" style="font-size:10px;padding:0 5px;cursor:pointer">Undo move</button>' : '' ?></span>
<?php endforeach; ?></div>
<?php endif; ?>
<?php echo strtr(ob_get_clean(), ['{{TOTALS}}' => $totHtml]); ?>
<script>
(function () {   // Show: only the purchases missed on the pay sheet / missed in the fuel records
  var sel = document.getElementById("faMiss"), t = document.querySelector("table.fa-table"); if (!sel || !t) return;
  var tot = {}, orig = {}; Array.prototype.forEach.call(t.querySelectorAll("tr.fa-tot-h:not([data-def]) [data-t]"), function (c) { tot[c.getAttribute("data-t")] = c; orig[c.getAttribute("data-t")] = c.innerHTML; });
  function money(v) { return (v < 0 ? "-" : "") + "$" + Math.abs(v).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ","); }
  function num(v) { return v.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ","); }
  function go() { var v = sel.value, sum = { ny: 0, nr: 0, nl: 0, nc: 0, rl: 0, rc: 0 };
    Array.prototype.forEach.call(t.querySelectorAll("tr[data-miss]"), function (r) { var m = r.getAttribute("data-miss");
      var hide = v === "both" ? m === "" : (v === "pay" || v === "rec") ? m !== v : false; r.classList.toggle("fa-xmiss", hide);
      if (!hide && r.hasAttribute("data-nl")) for (var k in sum) sum[k] += parseFloat(r.getAttribute("data-" + k)) || 0; });
    // totals follow the rows shown (the unfiltered totals come back with All purchases)
    for (var k in tot) { if (v === "") { tot[k].innerHTML = orig[k]; continue; }
      if (k === "ny" || k === "nr" || k === "nl" || k === "rl") tot[k].textContent = num(sum[k]); else if (k === "nc" || k === "rc") tot[k].textContent = money(sum[k]);
      else if (k === "diff") { var dl = sum.nl - sum.rl, dc = sum.nc - sum.rc; tot[k].innerHTML = (Math.abs(dl) < 0.005 && Math.abs(dc) < 0.005) ? '<span class="fa-dim">no difference</span>' : (dl < 0 ? "-" : "+") + num(Math.abs(dl)) + " L &middot; " + (dc < 0 ? "-" : "+") + money(Math.abs(dc)); } }
  }
  sel.addEventListener("change", go);
})();
(function () {   // Exclude DEF: hide every DEF row (purchases, the DEF total, the DEF deduction) and take the DEF deduction out of the Deducted total; remembered between visits
  var cb = document.getElementById("faNoDef"); if (!cb) return; var KEY = "faNoDef", tb = document.querySelector(".fa-table");
  function money(v) { var n = Math.abs(v).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ","); return (v < 0 ? "-" : "") + "$" + n; }
  function apply() {
    Array.prototype.forEach.call(tb.querySelectorAll("[data-def]"), function (r) { r.hidden = cb.checked; });
    var t = document.getElementById("faDedTot"); if (t) { var sum = 0; Array.prototype.forEach.call(tb.querySelectorAll("tbody tr[data-amt]"), function (r) { if (!r.hidden) sum += parseFloat(r.getAttribute("data-amt")) || 0; }); t.textContent = money(sum); }
    try { localStorage.setItem(KEY, cb.checked ? "1" : "0"); } catch (e) {}
    window.dispatchEvent(new Event("resize"));
  }
  try { cb.checked = localStorage.getItem(KEY) === "1"; } catch (e) {}
  cb.addEventListener("change", apply); apply();
})();
</script>
<?php if ($gpsUnit !== ''): ?>
<dialog id="faGpsDlg">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px"><strong id="faGpsTitle">GPS stops</strong><button type="button" id="faGpsClose">Close</button></div>
  <div style="margin:8px 0;font-size:13px"><label>Days either side <select id="faGpsDays"><option>0</option><option selected>1</option><option>2</option><option>3</option></select></label>
    <label style="margin-left:14px"><input type="checkbox" id="faGpsLong"> 10+ minute stops only</label> <span class="fa-dim" id="faGpsMsg" style="margin-left:12px"></span></div>
  <div id="faGpsFuel" style="font-size:13px;margin-bottom:6px"></div>
  <div id="faGpsBody"></div>
  <p class="fa-dim" style="font-size:12px;margin:8px 0 0">A stop is the truck at under 3 km/h for 3 minutes or more. Blue: the place shares a name with a fuel record for this unit. Amber: the place looks like a fuel station.</p>
</dialog>
<script>
(function () {
  var dlg = document.getElementById("faGpsDlg"), unit = <?= json_encode($gpsUnit) ?>, cur = "", data = null;
  function esc(v) { var d = document.createElement("div"); d.textContent = v == null ? "" : v; return d.innerHTML; }
  function day(s) { var d = new Date(s.replace(" ", "T")); return d.toLocaleDateString(undefined, { weekday: "short", month: "short", day: "numeric" }); }
  function tm(s) { return s.substr(11, 5); }
  function draw() {
    var body = document.getElementById("faGpsBody"), fuel = document.getElementById("faGpsFuel"), msg = document.getElementById("faGpsMsg"); if (!data) return;
    fuel.innerHTML = data.fuel.length ? "<b>Fuel records:</b> " + data.fuel.map(function (f) { return esc(day(f.d + " 00:00:00")) + " " + esc(f.loc) + " " + f.litres.toFixed(1) + " L"; }).join(" &middot; ") : "<b>Fuel records:</b> none in these dates";
    var long = document.getElementById("faGpsLong").checked, st = data.stops.filter(function (s) { return !long || s.min >= 10; });
    msg.textContent = data.pings + " GPS pings, " + st.length + " stops";
    if (!st.length) { body.innerHTML = "<p class='fa-dim'>" + (data.pings ? "No stops of that length." : "No GPS pings for this unit on these dates.") + "</p>"; return; }
    body.innerHTML = "<table><thead><tr><th>Day</th><th>Arrived</th><th>Left</th><th class='num'>Minutes</th><th>Place (GPS)</th><th>Map</th><th></th></tr></thead><tbody>" + st.map(function (s) {
      var cls = s.hint === "record" ? "g-rec" : s.hint === "fuel" ? "g-fuel" : "", note = s.hint === "record" ? "Matches a fuel record" : s.hint === "fuel" ? "Looks like a fuel station" : "";
      var map = s.la != null ? "<a href='https://www.google.com/maps?q=" + s.la + "," + s.lo + "' target='_blank' rel='noopener'>map</a>" : "";
      return "<tr class='" + cls + "'><td>" + esc(day(s.start)) + "</td><td>" + tm(s.start) + "</td><td>" + tm(s.end) + "</td><td class='num'>" + s.min + "</td><td>" + esc(s.loc || "(no place name)") + "</td><td>" + map + "</td><td>" + note + "</td></tr>";
    }).join("") + "</tbody></table>";
  }
  function load() {
    var body = document.getElementById("faGpsBody"); body.innerHTML = "<p class='fa-dim'>Loading...</p>"; data = null;
    fetch("gps-stops.php?unit=" + encodeURIComponent(unit) + "&date=" + encodeURIComponent(cur) + "&days=" + document.getElementById("faGpsDays").value, { credentials: "same-origin" })
      .then(function (r) { return r.json(); }).then(function (j) { if (!j.ok) { body.innerHTML = "<p class='fa-dim'>" + esc(j.error || "Could not load") + "</p>"; return; } data = j; draw(); })
      .catch(function () { body.innerHTML = "<p class='fa-dim'>Could not reach the server.</p>"; });
  }
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".fa-gps") : null; if (!b) return;
    cur = b.getAttribute("data-d"); document.getElementById("faGpsTitle").textContent = "GPS stops, unit " + unit + ", around " + day(cur + " 00:00:00");
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute("open", ""); load();
  });
  document.getElementById("faGpsDays").addEventListener("change", load); document.getElementById("faGpsLong").addEventListener("change", draw);
  document.getElementById("faGpsClose").addEventListener("click", function () { dlg.close(); });
})();
</script>
<?php endif; ?>
<?php if ($canAccept): ?>
<script>
(function () {   // a purchase carried from another pay period was charged here correctly: Mark correct counts its record in this pay's totals; Undo takes it back
  function post(body, b) { b.disabled = true;
    fetch("<?= h(BASE_URL) ?>/fuel/match-save.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body })
      .then(function (r) { return r.json(); }).then(function (j) { if (j && j.success) location.reload(); else { window.alert((j && j.error) || "Not saved"); b.disabled = false; } }).catch(function () { window.alert("Could not reach the server"); b.disabled = false; }); }
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".fa-acc, .fa-unacc") : null; if (!b) return;
    if (b.classList.contains("fa-acc")) post("action=accept&fuel_id=" + encodeURIComponent(b.getAttribute("data-fuel")), b);
    else if (window.confirm("Take back the correct mark on this purchase?")) post("action=unaccept&fuel_id=" + encodeURIComponent(b.getAttribute("data-fuel")), b);
  });
})();
</script>
<?php endif; ?>
<?php if ($canMerge): ?>
<script>
(function () {   // merge a Pay sheet only row with a Record only row (a keying error in payroll), saved so it stays matched; Unmerge undoes it
  var btn = document.getElementById("faMerge"); if (!btn) return;
  function picks(side) { return Array.prototype.filter.call(document.querySelectorAll(".fa-pick[data-side='" + side + "']"), function (c) { return c.checked; }); }
  function sync() { btn.disabled = !(picks("s").length === 1 && picks("r").length === 1); }
  function post(body, done) {
    fetch("match-save.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: body })
      .then(function (r) { return r.json(); }).then(function (j) { done(j && j.success ? "" : ((j && j.error) || "Not saved")); }).catch(function () { done("Could not reach the server"); });
  }
  document.addEventListener("change", function (e) { if (e.target.classList && e.target.classList.contains("fa-pick")) sync(); });
  btn.addEventListener("click", function () {
    var s = picks("s")[0], r = picks("r")[0]; if (!s || !r) return;
    btn.disabled = true; post("action=merge&fuel_id=" + encodeURIComponent(s.getAttribute("data-id")) + "&rec_id=" + encodeURIComponent(r.getAttribute("data-id")), function (m) { if (m) { window.alert(m); sync(); } else location.reload(); });
  });
  document.addEventListener("click", function (e) {   // a pay-sheet line that was only a note (nothing deducted): leave it out of the checks
    var b = e.target.closest ? e.target.closest(".fa-note") : null; if (!b) return;
    var n = window.prompt("Mark this pay-sheet line as a note only (nothing was deducted on this pay). It will be left out of the totals and the checks.\n\nNote (for example: deducted on the Oct 24 pay):", ""); if (n === null) return;
    b.disabled = true; post("action=noteonly&fuel_id=" + encodeURIComponent(b.getAttribute("data-fuel")) + "&note=" + encodeURIComponent(n), function (m) { if (m) { window.alert(m); b.disabled = false; } else location.reload(); });
  });
  var mvBtn = document.getElementById("faMove");   // move fuel records bought for the wrong unit to another unit
  function mvPicks() { return Array.prototype.filter.call(document.querySelectorAll(".fa-mv, .fa-pick[data-side='r']"), function (c) { return c.checked; }); }
  function mvSync() { if (!mvBtn) return; var n = mvPicks().length; mvBtn.disabled = n === 0; mvBtn.textContent = n ? "Move " + n + " selected to another unit" : "Move selected to another unit"; }
  document.addEventListener("change", function (e) { if (e.target.classList && (e.target.classList.contains("fa-mv") || e.target.classList.contains("fa-pick"))) mvSync(); });
  var mvDlg = null, mvUnits = null, mvFrom = <?= json_encode(trim($gpsUnit)) ?>;   // the unit is picked from the units that exist, never keyed
  function mvDialog(n, units, go) {
    if (!mvDlg) {
      mvDlg = document.createElement("dialog"); mvDlg.style.cssText = "border:1px solid #9aa7b8;border-radius:8px;padding:16px 18px;min-width:340px;font-size:14px";
      mvDlg.innerHTML = '<form method="dialog"><div id="faMvT" style="font-weight:700;margin-bottom:10px"></div><label style="display:block;margin-bottom:8px">Move to unit<br><select id="faMvU" style="width:100%;margin-top:3px"></select></label><label style="display:block;margin-bottom:12px">Reason (optional)<br><input type="text" id="faMvN" maxlength="200" placeholder="for example: driver bought a new unit" style="width:100%;margin-top:3px;box-sizing:border-box"></label><div style="text-align:right"><button type="button" id="faMvX">Cancel</button> <button type="button" id="faMvOk">Move</button></div></form>';
      document.body.appendChild(mvDlg);
      document.getElementById("faMvX").addEventListener("click", function () { mvDlg.close(); });
    }
    document.getElementById("faMvT").textContent = "Move " + n + " fuel record" + (n === 1 ? "" : "s") + " to another unit";
    var sel = document.getElementById("faMvU"); sel.innerHTML = '<option value="">Choose a unit...</option><option value="NONE">Hide it: a leftover duplicate, not fuel for any unit</option>' + units.map(function (u) { return '<option value="' + u.replace(/"/g, "&quot;") + '">' + u.replace(/</g, "&lt;") + "</option>"; }).join("");
    document.getElementById("faMvN").value = "";
    var ok = document.getElementById("faMvOk"); ok.onclick = function () { var u = sel.value; if (!u) { window.alert("Choose the unit to move them to."); return; } var note = document.getElementById("faMvN").value; mvDlg.close(); go(u, note); };
    if (mvDlg.showModal) mvDlg.showModal(); else mvDlg.setAttribute("open", "");
  }
  if (mvBtn) mvBtn.addEventListener("click", function () {
    var p = mvPicks(); if (!p.length) return; mvBtn.disabled = true;
    function open() { mvSync(); mvDialog(p.length, mvUnits, function (u, note) {
      mvBtn.disabled = true;
      post("action=moveunit&from_unit=" + encodeURIComponent(mvFrom) + "&to_unit=" + encodeURIComponent(u) + "&note=" + encodeURIComponent(note) + "&rec_ids=" + encodeURIComponent(p.map(function (c) { return c.getAttribute("data-id"); }).join(",")), function (m) { if (m) { window.alert(m); mvSync(); } else location.reload(); });
    }); }
    if (mvUnits) { open(); return; }
    fetch("match-save.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: "action=units" })
      .then(function (r) { return r.json(); }).then(function (j) { if (j && j.success && j.units) { mvUnits = j.units; open(); } else { window.alert((j && j.error) || "Could not load the units"); mvSync(); } })
      .catch(function () { window.alert("Could not reach the server"); mvSync(); });
  });
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".fa-unmove") : null; if (!b) return;
    if (!window.confirm("Put this fuel record back on the unit it was bought on?")) return;
    b.disabled = true; post("action=unmoveunit&rec_ids=" + encodeURIComponent(b.getAttribute("data-rec")), function (m) { if (m) { window.alert(m); b.disabled = false; } else location.reload(); });
  });
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".fa-unmerge") : null; if (!b) return;
    if (!window.confirm("Unmerge these two? They go back to separate rows.")) return;
    b.disabled = true; post("action=unmerge&fuel_id=" + encodeURIComponent(b.getAttribute("data-fuel")), function (m) { if (m) { window.alert(m); b.disabled = false; } else location.reload(); });
  });
})();
</script>
<?php endif; ?>
<script>
(function () {   // click any column heading to sort the purchase rows by it (again to reverse, a third time back to date order); empty cells always go last
  var hr = document.getElementById("faHd2"); if (!hr) return; var tb = hr.closest("table").tBodies[0];
  var first = tb.querySelector("tr.fa-total"), end = first ? Array.prototype.indexOf.call(tb.rows, first) : tb.rows.length;   // the deduction band below the purchases is not sorted
  var rows = Array.prototype.slice.call(tb.rows, 0, end), ref = first, col = -1, mode = 0;
  rows.forEach(function (r, i) { r.setAttribute("data-o", i); });
  function cell(r, k) { var n = 0; for (var i = 0; i < r.cells.length; i++) { var c = r.cells[i], w = c.colSpan || 1; if (k >= n && k < n + w) return w > 1 && c.classList.contains("fa-none") ? null : c; n += w; } return null; }
  function key(r, k) { var c = cell(r, k); if (!c) return null; var v = c.getAttribute("data-v"); if (v === null) v = (c.textContent || "").trim(); if (v === "") return null;
    var m = v.replace(/[$,%\s]/g, ""); if (m !== "" && !isNaN(m)) return parseFloat(m); return v.toLowerCase(); }
  Array.prototype.forEach.call(hr.cells, function (th, k) {
    var span = document.createElement("span"); span.className = "fa-arr"; th.appendChild(span); th.style.cursor = "pointer"; th.title = "Click to sort (again to reverse, a third time for date order)";
    th.addEventListener("click", function () {
      mode = (col === k) ? (mode + 1) % 3 : 1; col = k;
      Array.prototype.forEach.call(hr.cells, function (t) { t.querySelector(".fa-arr").textContent = ""; });
      span.textContent = mode === 1 ? " \u25B2" : mode === 2 ? " \u25BC" : "";
      var d = mode === 2 ? -1 : 1, ord = function (a, b) { return a.getAttribute("data-o") - b.getAttribute("data-o"); };
      var s = rows.slice().sort(function (a, b) {
        if (mode === 0) return ord(a, b);
        var x = key(a, k), y = key(b, k); if (x === null && y === null) return ord(a, b); if (x === null) return 1; if (y === null) return -1;
        var c = (typeof x === "number" && typeof y === "number") ? x - y : String(x) < String(y) ? -1 : String(x) > String(y) ? 1 : 0; return c ? c * d : ord(a, b);
      });
      s.forEach(function (r) { tb.insertBefore(r, ref); });
    });
  });
})();
</script>
<?php if ($fill): ?>
<script>
(function () { var hd = document.querySelector(".fa-table thead");   // every header row (groups, column names, the Diesel and DEF totals) pins under the one above it, whatever its height
  if (!hd) return; function f() { var t = 0; Array.prototype.forEach.call(hd.rows, function (r) { Array.prototype.forEach.call(r.children, function (c) { c.style.top = t + "px"; }); t += r.offsetHeight; }); }
  f(); window.addEventListener("resize", f); if (document.fonts && document.fonts.ready) document.fonts.ready.then(f); })();
</script>
<?php endif; ?>
<?php }

/** The last bp_fuel_aligned() result: whether the fuel and DEF totals disagree, so the deductions table can show the same red. */
function bp_fuel_verdict(?array $set = null): array {
    static $v = ['fuelBad' => false, 'defBad' => false];
    if ($set !== null) $v = $set;
    return $v;
}

/**
 * Pay periods imported against the ones that should exist. $periods: rows with P (pay period end, Y-m-d), PayDate, Units; $unitsByPeriod: [P => [unit, ...]].
 * Pay periods run 14 days, so the expected ends are every 14 days from the earliest to the latest imported end, on the rhythm most pay periods follow, plus any later ends whose
 * pay date (the usual lag between end and pay date) has already passed. Returns rows newest first, each with Status:
 * Imported / Missing / Off schedule / Check units (units on the periods either side but not on this one, listed in Note).
 */
function bp_period_audit(array $periods, array $unitsByPeriod, string $today): array {
    if (!$periods) return [];
    $by = []; foreach ($periods as $p) $by[(string)$p['P']] = $p;
    $ends = array_keys($by); sort($ends);
    $first = $ends[0]; $last = $ends[count($ends) - 1];
    $lags = []; foreach ($by as $e => $p) if (!empty($p['PayDate'])) $lags[] = (strtotime($p['PayDate']) - strtotime($e)) / 86400;
    sort($lags); $lag = $lags ? (int)$lags[intdiv(count($lags), 2)] : 11;
    $day = 86400; $expected = [];
    $offs = []; foreach ($ends as $e) { $o = (int)round(strtotime($e . ' UTC') / $day) % 14; $offs[$o] = ($offs[$o] ?? 0) + 1; }
    arsort($offs); $grid = (int)array_key_first($offs);   // the weekday rhythm most pay periods follow
    $dn = fn(string $d) => (int)round(strtotime($d . ' UTC') / $day);
    for ($n = $dn($first); $n <= $dn($last); $n++) if ($n % 14 === $grid) $expected[gmdate('Y-m-d', $n * $day)] = true;
    $lastGrid = $dn($last); while ($lastGrid % 14 !== $grid) $lastGrid--;
    for ($n = $lastGrid + 14; ($n + $lag) * $day <= strtotime($today . ' UTC'); $n += 14) $expected[gmdate('Y-m-d', $n * $day)] = true;
    $all = array_unique(array_merge(array_keys($expected), $ends)); rsort($all);
    $rows = [];
    foreach ($all as $e) {
        $p = $by[$e] ?? null; $row = ['P' => $e, 'Imported' => (bool)$p, 'Status' => '', 'Note' => '', 'Units' => (int)($p['Units'] ?? 0)] + ($p ?: []);
        if (!$p) { $row['Status'] = 'Missing'; $row['Note'] = 'No pay sheet imported for this pay period'; }
        else {
            $prev = gmdate('Y-m-d', (int)round(strtotime($e . ' UTC') / $day) * $day - 14 * $day); $next = gmdate('Y-m-d', (int)round(strtotime($e . ' UTC') / $day) * $day + 14 * $day);
            $row['Status'] = 'Imported';
            if (!isset($expected[$e])) { $row['Status'] = 'Off schedule'; $row['Note'] = 'Not on the two-week rhythm the other pay periods follow'; }
            if (isset($unitsByPeriod[$prev], $unitsByPeriod[$next])) {   // a unit on the pay either side but not on this one
                $gone = array_values(array_diff(array_intersect($unitsByPeriod[$prev], $unitsByPeriod[$next]), $unitsByPeriod[$e] ?? []));
                natsort($gone); $gone = array_values($gone);
                if ($gone) { $row['Status'] = $row['Status'] === 'Imported' ? 'Check units' : $row['Status']; $row['Note'] = trim($row['Note'] . ' Units on the periods either side but not here: ' . implode(', ', $gone)); $row['Gone'] = $gone; }
            }
            if ((int)$p['Units'] === 0) { $row['Status'] = 'Check units'; $row['Note'] = 'No units on this pay period'; }
        }
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Where else each order is paid: [order number => [rows]] for the orders given (every pay period, every unit), from dbo.vBrokerPayLineCheck.
 * Each row has LineID, SettlementID, PayPeriodEnd, Unit, Driver, LineNum, Gross, Total. Used to show where an order that was "Paid more than once" was paid.
 */
function bp_paid_elsewhere($pdo, array $orders): array {
    $orders = array_values(array_filter($orders, 'bp_real_order'));   // order 0 / blank is not an order
    if (!$orders) return [];
    $orders = array_values(array_unique(array_filter(array_map(fn($o) => trim((string)$o), $orders), fn($o) => $o !== '')));
    $out = [];
    foreach (array_chunk($orders, 500) as $chunk) {
        $st = $pdo->prepare("SELECT [Order Number] AS OrderNumber, LineID, SettlementID, CONVERT(varchar(10), [Pay Period End], 23) AS PayPeriodEnd, Unit, [Driver] AS Driver, [Line] AS LineNum, Gross, Total
                             FROM dbo.vBrokerPayLineCheck WHERE [Order Number] IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") ORDER BY [Pay Period End], Unit, [Line]");
        $st->execute($chunk);
        foreach ($st->fetchAll() as $r) $out[trim((string)$r['OrderNumber'])][] = $r;
    }
    return $out;
}
/** The "also paid on" cell: a link to each other place the order was paid (the line itself, $selfLineID, is left out). */
function bp_paid_elsewhere_html(array $rows, string $self, $selfLineID = null): string {
    $o = [];
    foreach ($rows as $r) {
        if ($selfLineID !== null && (string)$r['LineID'] === (string)$selfLineID) continue;
        $o[] = '<a class="bp-link" href="' . h($self) . '?id=' . (int)$r['SettlementID'] . '" title="Open this settlement">' . h(bp_date($r['PayPeriodEnd'], false)) . ' &middot; ' . h(bp_money($r['Total'])) . '<br>Unit ' . h($r['Unit']) . ' &middot; line ' . h($r['LineNum']) . '</a>';
    }
    return $o ? implode('<div style="height:4px"></div>', $o) : '';
}

/**
 * Pay sheet repeat scan (Pay Repeats to Review): each unit's pay sheet compared with the same unit's other sheets within $window pay periods before AND after it.
 * A payment line repeats when another sheet has the same order number and total (a line with no order number: the same amount and note; $skipNoOrder leaves those out); a fuel purchase
 * repeats when another sheet has the same type, date, location and litres. Returns one row per sheet that has at least one repeated item, keys:
 *   SettlementID, Unit, PP, Company, Driver, EmpID, Earnings, Net, Lines, LinesRep, Fuel, FuelRep, Items, Rep, RStatus (Identical | Mostly repeated | Some lines repeated),
 *   PrevSettlementID / PrevPP / PrevDriver (the sheet it repeats most), SameDriver, SameTotals, SrcFile, Matches = [[id, pp, lines, fuel], ...] by date.
 * Identical = every compared item repeats and the earnings equal the best match's. $unit limits the scan to one unit.
 */
function bp_repeat_scan($pdo, string $unit = '', int $window = 6, bool $skipNoOrder = false, ?array &$stats = null): array {
    $stats = ['sheets' => 0, 'lines' => 0, 'fuel' => 0];
    $maxDays = $window * 14 + 2;
    $w = $unit !== '' ? " WHERE LTRIM(RTRIM(s.Unit)) = :u" : ''; $p = $unit !== '' ? [':u' => $unit] : [];
    $q = function (string $sql) use ($pdo, $p) { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll(); };
    $sheets = [];
    foreach ($q("SELECT s.SettlementID, LTRIM(RTRIM(s.Unit)) AS Unit, CONVERT(varchar(10), s.PayPeriodEnd, 23) AS PP, s.CompanyName, s.DriverName, s.EmpID, s.TotalEarnings, s.Deductions, s.NetPay, s.SourceFile
                 FROM dbo.BrokerPaySettlement s$w ORDER BY s.Unit, s.PayPeriodEnd") as $r) {
        $sheets[(int)$r['SettlementID']] = ['SettlementID' => (int)$r['SettlementID'], 'Unit' => $r['Unit'], 'PP' => $r['PP'], 'Company' => (string)$r['CompanyName'], 'Driver' => (string)$r['DriverName'],
            'EmpID' => (string)$r['EmpID'], 'Earnings' => (float)$r['TotalEarnings'], 'Ded' => (float)($r['Deductions'] ?? 0), 'Net' => (float)$r['NetPay'], 'SrcFile' => (string)$r['SourceFile'], 'L' => [], 'F' => [], 'I' => []];
    }
    foreach ($q("SELECT l.SettlementID, LTRIM(RTRIM(l.OrderNumber)) AS O, l.Total, LTRIM(RTRIM(ISNULL(l.Note, ''))) AS Note FROM dbo.BrokerPayLine l JOIN dbo.BrokerPaySettlement s ON s.SettlementID = l.SettlementID$w") as $r) {
        $id = (int)$r['SettlementID']; if (!isset($sheets[$id])) continue;
        $noOrder = in_array((string)$r['O'], ['', '-', '0'], true); $tot = number_format((float)$r['Total'], 2, '.', '');
        if ($noOrder && ($skipNoOrder || ((float)$tot == 0.0 && (string)$r['Note'] === ''))) continue;   // work with no order number is compared by amount and note, unless skipped; an empty zero line says nothing
        $sheets[$id]['L'][] = $noOrder ? 'x|' . $tot . '|' . $r['Note'] : $r['O'] . '|' . $tot;
        $stats['lines']++;
    }
    foreach ($q("SELECT f.SettlementID, f.FuelType, CONVERT(varchar(10), f.PurchaseDate, 23) AS D, f.Location, f.Litres FROM dbo.BrokerPayFuel f JOIN dbo.BrokerPaySettlement s ON s.SettlementID = f.SettlementID$w") as $r) {
        $id = (int)$r['SettlementID']; if (!isset($sheets[$id])) continue;
        $sheets[$id]['F'][] = $r['FuelType'] . '|' . $r['D'] . '|' . trim((string)$r['Location']) . '|' . number_format((float)$r['Litres'], 2, '.', '');
        $stats['fuel']++;
    }
    foreach ($q("SELECT i.SettlementID, LTRIM(RTRIM(ISNULL(i.ItemType, ''))) AS T, LTRIM(RTRIM(ISNULL(i.Item, ''))) AS Item, LTRIM(RTRIM(ISNULL(i.Category, ''))) AS Cat, i.Total FROM dbo.BrokerPayItem i JOIN dbo.BrokerPaySettlement s ON s.SettlementID = i.SettlementID$w") as $r) {
        $id = (int)$r['SettlementID']; if (!isset($sheets[$id])) continue;
        $sheets[$id]['I'][] = $r['T'] . '|' . $r['Item'] . '|' . $r['Cat'] . '|' . number_format((float)$r['Total'], 2, '.', '');   // an earning or deduction item: type, name, category, amount
    }
    $stats['sheets'] = count($sheets);
    $byUnit = []; foreach ($sheets as $s) $byUnit[$s['Unit']][] = $s['SettlementID'];
    $out = [];
    foreach ($byUnit as $ids) {
        $sets = []; foreach ($ids as $id) $sets[$id] = ['L' => array_flip($sheets[$id]['L']), 'F' => array_flip($sheets[$id]['F']), 'I' => array_flip($sheets[$id]['I'])];
        foreach ($ids as $id) {
            $S = $sheets[$id]; $t0 = strtotime($S['PP']); $near = [];
            foreach ($ids as $o) if ($o !== $id && abs(strtotime($sheets[$o]['PP']) - $t0) / 86400 <= $maxDays) $near[] = $o;
            if (!$near || (!$S['L'] && !$S['F'] && !$S['I'])) continue;
            $m = []; $lr = $fr = $ir = 0;
            foreach ($S['L'] as $k) { $hit = false; foreach ($near as $o) if (isset($sets[$o]['L'][$k])) { $hit = true; $m[$o][0] = ($m[$o][0] ?? 0) + 1; $m[$o][1] = $m[$o][1] ?? 0; } if ($hit) $lr++; }
            foreach ($S['F'] as $k) { $hit = false; foreach ($near as $o) if (isset($sets[$o]['F'][$k])) { $hit = true; $m[$o][1] = ($m[$o][1] ?? 0) + 1; $m[$o][0] = $m[$o][0] ?? 0; } if ($hit) $fr++; }
            foreach ($S['I'] as $k) { $hit = false; foreach ($near as $o) if (isset($sets[$o]['I'][$k])) { $hit = true; $m[$o][2] = ($m[$o][2] ?? 0) + 1; $m[$o][0] = $m[$o][0] ?? 0; $m[$o][1] = $m[$o][1] ?? 0; } if ($hit) $ir++; }
            if (!$m) continue;
            $items = count($S['L']) + count($S['F']) + count($S['I']); $rep = $lr + $fr + $ir;
            if ($lr + $fr === 0 && ($S['L'] || $S['F'] || ($rep / $items) < 0.5)) continue;   // the same earning/deduction items alone (a fixed insurance charge every pay) are flagged only on a sheet with no lines or fuel, when most of it repeats
            $best = null; $bs = -1; foreach ($m as $o => $c) { $sc = $c[0] + $c[1] + ($c[2] ?? 0) + ((abs($sheets[$o]['Earnings'] - $S['Earnings']) < 0.005 && abs($sheets[$o]['Ded'] - $S['Ded']) < 0.005 && abs($sheets[$o]['Net'] - $S['Net']) < 0.005) ? 0.5 : 0); if ($sc > $bs || ($sc === $bs && strtotime($sheets[$o]['PP']) > strtotime($sheets[$best]['PP']))) { $bs = $sc; $best = $o; } }
            $B = $sheets[$best]; $sameTot = abs($B['Earnings'] - $S['Earnings']) < 0.005 && abs($B['Ded'] - $S['Ded']) < 0.005 && abs($B['Net'] - $S['Net']) < 0.005;   // earnings, deductions and net pay all equal
            $status = ($rep === $items && $sameTot) ? 'Identical' : (($rep / $items) >= 0.5 ? 'Mostly repeated' : 'Some lines repeated');
            $mm = []; foreach ($m as $o => $c) $mm[] = [$o, $sheets[$o]['PP'], (int)$c[0], (int)$c[1], (int)($c[2] ?? 0)]; usort($mm, fn($a, $b) => strcmp($a[1], $b[1]));
            $out[$id] = ['SettlementID' => $id, 'Unit' => $S['Unit'], 'PP' => $S['PP'], 'Company' => $S['Company'], 'Driver' => $S['Driver'], 'EmpID' => $S['EmpID'], 'Earnings' => $S['Earnings'], 'Net' => $S['Net'],
                'Lines' => count($S['L']), 'LinesRep' => $lr, 'Fuel' => count($S['F']), 'FuelRep' => $fr, 'Charges' => count($S['I']), 'ChargesRep' => $ir, 'Deductions' => $S['Ded'], 'PrevEarnings' => $B['Earnings'], 'PrevDeductions' => $B['Ded'], 'PrevNet' => $B['Net'], 'Items' => $items, 'Rep' => $rep, 'RStatus' => $status,
                'PrevSettlementID' => $best, 'PrevPP' => $B['PP'], 'PrevDriver' => $B['Driver'], 'SameDriver' => $B['Driver'] === $S['Driver'] ? 1 : 0, 'SameTotals' => $sameTot ? 1 : 0, 'SrcFile' => $S['SrcFile'], 'Matches' => $mm];
        }
    }
    return $out;
}

/** Pay sheets removed with Pay Repeats to Review. A removed sheet is gone from the pay tables; the only record is the Task 23 log line written by dbo.usp_DeleteBrokerPaySettlement. Newest first. A line that cannot be parsed is returned with only At and Raw. */
function bp_deleted_sheets($pdo, int $limit = 500): array {
    $out = [];
    $st = $pdo->query("SELECT TOP (" . (int)$limit . ") LogID, CONVERT(varchar(16), LogDateTime, 120) AS LogAt, LogMessage FROM dbo.TaskExecutionLog WHERE TaskNumber = 23 AND LogMessage LIKE 'Settlement % removed:%' ORDER BY LogDateTime DESC, LogID DESC");
    foreach ($st->fetchAll() as $r) {
        $m = (string)$r['LogMessage'];
        if (!preg_match('/^Settlement (\d+) removed: unit ([^,]*), pay period ending (\d{4}-\d{2}-\d{2}), (.*?), net pay (-?[\d.]+) \((\d+) lines, (\d+) items, (\d+) fuel\)(?:, file (.*?))?\. By (.*?)\. Reason: (.*)$/s', $m, $x)) { $out[] = ['At' => $r['LogAt'], 'Raw' => $m]; continue; }
        $out[] = ['At' => $r['LogAt'], 'ID' => $x[1], 'Unit' => trim($x[2]), 'PP' => $x[3], 'Driver' => $x[4], 'Net' => (float)$x[5], 'Lines' => $x[6], 'Items' => $x[7], 'Fuel' => $x[8], 'File' => $x[9], 'By' => $x[10], 'Reason' => $x[11]];
    }
    return $out;
}

/** One pay sheet with its earnings/deduction items, payment lines and fuel, from the live pay tables or, when it was deleted, from the ...Deleted tables (sql/106). Null when it is in neither.
 *  ['S' => settlement row (+ DeletedAt, DeletedBy, DeleteReason when deleted), 'Deleted' => bool, 'I' => items, 'L' => lines, 'F' => fuel] */
function bp_load_sheet($pdo, int $id): ?array {
    foreach ([false, true] as $arch) {
        $sfx = $arch ? 'Deleted' : '';
        try {
            $st = $pdo->prepare("SELECT SettlementID, LTRIM(RTRIM(Unit)) AS Unit, CONVERT(varchar(10), PayPeriodEnd, 23) AS PP, CompanyName, DriverName, EmpID, TotalEarnings, Deductions, NetPay, HoldbackBalance, PaymentLines, SourceFile"
                . ($arch ? ", CONVERT(varchar(16), DeletedAt, 120) AS DeletedAt, DeletedBy, DeleteReason" : "") . " FROM dbo.BrokerPaySettlement$sfx WHERE SettlementID = :i");
            $st->execute([':i' => $id]); $S = $st->fetch();
            if (!$S) continue;
            $q = function (string $sql) use ($pdo, $id) { $x = $pdo->prepare($sql); $x->execute([':i' => $id]); return $x->fetchAll(); };
            return ['S' => $S, 'Deleted' => $arch,
                'I' => $q("SELECT LTRIM(RTRIM(ISNULL(ItemType, ''))) AS T, LTRIM(RTRIM(ISNULL(Item, ''))) AS Item, LTRIM(RTRIM(ISNULL(Category, ''))) AS Cat, Total FROM dbo.BrokerPayItem$sfx WHERE SettlementID = :i ORDER BY ItemType DESC, Category, Item"),
                'L' => $q("SELECT LineNumber, LTRIM(RTRIM(OrderNumber)) AS OrderNumber, CONVERT(varchar(10), OrderDateTime, 23) AS D, ShipperCity, ConsigneeCity, Gross, Total, Note FROM dbo.BrokerPayLine$sfx WHERE SettlementID = :i ORDER BY LineNumber"),
                'F' => $q("SELECT FuelType, CONVERT(varchar(10), PurchaseDate, 23) AS D, Location, Litres, Vendor, Total FROM dbo.BrokerPayFuel$sfx WHERE SettlementID = :i ORDER BY PurchaseDate, FuelID")];
        } catch (Throwable $e) { if (!$arch) throw $e; }   // the ...Deleted tables do not exist until sql/106 has been run
    }
    return null;
}
/** Comparison keys: what makes a line, a fuel purchase or an item "the same" on two sheets (the same rules as bp_repeat_scan). */
function bp_key_line(array $l): string { $no = in_array($l['OrderNumber'], ['', '-', '0'], true); $t = number_format((float)$l['Total'], 2, '.', ''); return $no ? 'x|' . $t . '|' . trim((string)$l['Note']) : $l['OrderNumber'] . '|' . $t; }
function bp_key_fuel(array $f): string { return $f['FuelType'] . '|' . $f['D'] . '|' . trim((string)$f['Location']) . '|' . number_format((float)$f['Litres'], 2, '.', ''); }
function bp_key_item(array $i): string { return $i['T'] . '|' . $i['Item'] . '|' . $i['Cat'] . '|' . number_format((float)$i['Total'], 2, '.', ''); }

/** Where the imported pay workbooks are kept (the import's Processed folder). SourceFile on a pay sheet is the file name inside it. */
const BP_WORKBOOK_DIR = '\\\\systems-pc\\c$\\Imports\\BrokerPay\\Processed';

/**
 * The workbook a pay sheet came from, as HTML: its name, which opens the copy the import stored (dbo.BrokerPayFile, workbook.php), as on Driver Pay.
 * A workbook with no stored copy still shows the link to the network share with a Copy path button.
 */
function bp_workbook_html($file, bool $short = false): string {   // $short: the name without the import's date and time in front (the full name is in the tooltip)
    $f = trim((string)$file);
    if ($f === '') return '<span class="dim">-</span>';
    $show = $short ? preg_replace('/^\d{8}_\d{6}_/', '', $f) : $f;
    static $has = [];
    if (!isset($has[$f])) { $has[$f] = false; try { $st = get_pdo()->prepare("SELECT COUNT(*) FROM dbo.BrokerPayFile WHERE FileName = :f"); $st->execute([':f' => $f]); $has[$f] = (int)$st->fetchColumn() > 0; } catch (Throwable $e) {} }   // the table exists only after imports/broker-pay/05
    if ($has[$f]) return '<a href="' . h(BASE_URL . '/payroll/brokers/workbook.php?f=' . rawurlencode($f)) . '" download title="' . h('Open this workbook in Excel: ' . $f) . '">' . h($show) . '</a>';
    $unc = BP_WORKBOOK_DIR . '\\' . $f;
    $url = 'file://' . str_replace('\\', '/', ltrim(BP_WORKBOOK_DIR, '\\')) . '/' . rawurlencode($f);
    static $js = false; $out = '';
    if (!$js) {
        $js = true;
        $out .= '<script>function bpCopyPath(b){var t=b.getAttribute("data-path");function done(){var o=b.textContent;b.textContent="Copied";setTimeout(function(){b.textContent=o;},1500);}'
              . 'if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(done,function(){bpCopyFallback(t,done);});}else{bpCopyFallback(t,done);}}'
              . 'function bpCopyFallback(t,done){var a=document.createElement("textarea");a.value=t;a.style.position="fixed";a.style.opacity="0";document.body.appendChild(a);a.select();try{document.execCommand("copy");done();}catch(e){window.prompt("Copy this path:",t);}a.remove();}</script>';
    }
    return $out . '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '" title="' . htmlspecialchars($unc, ENT_QUOTES) . '" target="_blank" rel="noopener">' . htmlspecialchars($show, ENT_QUOTES) . '</a> '
         . '<button type="button" class="bp-copy" data-path="' . htmlspecialchars($unc, ENT_QUOTES) . '" onclick="bpCopyPath(this)" title="Copy the file\'s network path to paste into Windows Explorer" '
         . 'style="font-size:11px;padding:1px 8px;margin-left:4px;border:1px solid #c5ccd6;background:#fff;border-radius:5px;cursor:pointer">Copy path</button>';
}
