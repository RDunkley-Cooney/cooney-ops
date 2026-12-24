<?php
/**
 * Missing Assets -- exception report. Lists every unit that appears in dbo.AnnualSafety,
 * dbo.AnnualSafetyHistory or dbo.PMDue (fed from TMT) but is not in its asset table (trailers: dbo.TrailerAssetInfo,
 * everything else: dbo.VehicleAssetInfo), or is a trailer marked inactive there, and lets
 * you mark each one Include or Exclude. The other Maintenance reports honour that decision via
 * maintenance/_asset.php: a Pending (undecided) or Excluded unit is left out, an Included one is shown.
 * Once a unit is added to an asset table it drops off this report and its decision is ignored.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-missing-assets');
require __DIR__ . '/../../maintenance/_asset.php';

$rows = [];
$loadError = null;
try {
    $pdo = get_pdo();
    $by = [];
    foreach ($pdo->query(asset_missing_sql())->fetchAll() as $r) {
        $u = trim((string)$r['Unit']);
        if ($u === '') continue;
        if (!isset($by[$u])) $by[$u] = ['unit' => $u, 'type' => $r['UnitType'], 'statusRows' => 0, 'histRows' => 0, 'pmRows' => 0, 'due' => null, 'lastCompleted' => null, 'reason' => (string)$r['Reason'],
                                         'decision' => '', 'note' => '', 'by' => null, 'at' => null];
        $by[$u]['statusRows'] += (int)$r['StatusRows'];
        $by[$u]['histRows'] += (int)$r['HistoryRows'];
        $by[$u]['pmRows'] += (int)$r['PMRows'];
        if ($r['DueDate'] !== null && ($by[$u]['due'] === null || $r['DueDate'] > $by[$u]['due'])) $by[$u]['due'] = $r['DueDate'];
        if ($r['LastCompleted'] !== null && ($by[$u]['lastCompleted'] === null || $r['LastCompleted'] > $by[$u]['lastCompleted'])) $by[$u]['lastCompleted'] = $r['LastCompleted'];
        if ($r['Reason'] === 'Not in asset table') $by[$u]['reason'] = 'Not in asset table';
        if (!$by[$u]['type'] && $r['UnitType']) $by[$u]['type'] = $r['UnitType'];
    }
    {
        $ex = $pdo->query("SELECT Unit, Decision, Note, UpdatedBy, CONVERT(varchar(16), UpdatedAt, 120) AS UpdatedAt FROM dbo.AssetExceptions");
        foreach ($ex->fetchAll() as $e) {
            $u = trim((string)$e['Unit']);
            if (isset($by[$u])) { $by[$u]['decision'] = (string)$e['Decision']; $by[$u]['note'] = (string)$e['Note']; $by[$u]['by'] = $e['UpdatedBy']; $by[$u]['at'] = $e['UpdatedAt']; }
            elseif ($u !== '' && (string)$e['Decision'] === 'Include') {
                // marked Include earlier, but the unit has since been added to an asset table, so it is no longer "missing": keep it listed so the Include can still be changed here
                $by[$u] = ['unit' => $u, 'type' => '', 'statusRows' => 0, 'histRows' => 0, 'pmRows' => 0, 'due' => null, 'lastCompleted' => null, 'reason' => 'Now in an asset table',
                           'decision' => 'Include', 'note' => (string)$e['Note'], 'by' => $e['UpdatedBy'], 'at' => $e['UpdatedAt']];
            }
        }
    }
    ksort($by, SORT_NATURAL);
    $rows = array_values($by);
} catch (Throwable $e) {
    $loadError = safe_err($e);
}
$ctl = '<div class="ma-seg" id="decSeg"><button type="button" data-dec="" class="active">All</button><button type="button" data-dec="pending">Pending</button><button type="button" data-dec="Include">Include</button><button type="button" data-dec="Exclude">Exclude</button></div>'
     . '<select id="reasonSel" title="Reason"></select><select id="typeSel" title="Unit type"></select>'
     . '<input type="text" id="searchInput" placeholder="Find unit or note" title="Unit or note">';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('maintenance-missing-assets'); echo '<script>document.body.dataset.page="missing-assets";</script>';
lists_head('Missing assets', $ctl, '');
?>
<style>
#lxStats .stat { cursor: pointer; }
  #decSeg { display: none !important; }
  .ma-seg { display: inline-flex; flex: 0 0 auto; } .ma-seg button { padding: 0 8px; white-space: nowrap; } .ma-seg button { border-radius: 0; margin-left: -1px; } .ma-seg button:first-child { border-radius: 6px 0 0 6px; margin-left: 0; } .ma-seg button:last-child { border-radius: 0 6px 6px 0; }
  .ma-seg button.active { background: #2b5d8a; color: #fff; border-color: #2b5d8a; }
  .dec-sel.inc { background-color: #e3f3e8; border-color: #7fbf95; } .dec-sel.exc { background-color: #f3e3e3; border-color: #d19a9a; }
  .note-in { width: 100%; min-width: 180px; } #typeSel { min-width: 140px; }
  .saved { outline: 2px solid #7fbf95; } .save-err { outline: 2px solid #d14b4b; }
  .bulk-btn { background: #2b5d8a; color: #fff; border: none; border-radius: 5px; padding: 0 10px; font-size: 11px; cursor: pointer; height: 24px; } .bulk-btn:disabled { opacity: .5; cursor: wait; }
  .chk { width: 16px; height: 16px; cursor: pointer; }
  tr.sel td { background: #fff8ec; }
  
  .fx-stack th[data-sort-key] { cursor: pointer; user-select: none; } .sort-arrow { font-size: 9px; margin-left: 3px; }
  .load-error { padding: 10px 14px; color: #8e2c27; }
</style>
<div id="reportHeader" hidden><button type="button" id="filtersToggle"></button></div><!-- stand-in: the shared maintenance script looks for these -->
<div class="stat-bar" id="lxStats"></div>
<div class="fx-card lx-card">
  <div id="bulkBar" style="display:none;align-items:center;gap:6px;background:#fff3e0;border:1px solid #e8b46e;border-radius:6px;padding:4px 8px;margin-bottom:6px;flex:0 0 auto">
    <strong id="selCount" style="font-size:12px;"></strong>
    <button type="button" class="bulk-btn" data-bulk="Include">Include</button>
    <button type="button" class="bulk-btn" data-bulk="Exclude">Exclude</button>
    <button type="button" class="bulk-btn" data-bulk="">Set Pending</button>
    <button type="button" class="bulk-btn" id="clearSel" style="background:#8a94a6;">Clear</button>
  </div>
  <div class="lx-scroll">
    <?php if ($loadError): ?>
      <div class="load-error"><strong>Couldn't load Missing Assets.</strong><br><?= h($loadError) ?><br><br>
      If this mentions <code>AssetExceptions</code> or a denied permission, run <code>sql/60_Maintenance-AssetExceptions.sql</code>.</div>
    <?php else: ?>
    <table id="tbl"><thead><tr id="headRow"></tr></thead><tbody id="tbody"></tbody></table>
    <div class="empty-state" id="emptyState" style="display:none;padding:14px;color:#7a8494;">Nothing to review &mdash; every unit in the safety tables is in an asset table and no trailer is inactive.</div>
    <?php endif; ?>
  </div>
</div>
<script>
(function () {
  "use strict";
<?php readfile(__DIR__ . '/../../maintenance/_common.js'); ?>

  var ALL = <?= json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var SAVE_URL = <?= json_encode(BASE_URL . '/lists/missing-assets/save.php') ?>;
  if (<?= $loadError ? 'true' : 'false' ?>) return;

  var selected = {};   // unit -> true for ticked rows (kept across filtering and sorting)
  var state = { reason: '', dec: '', type: '', q: '', sortKey: 'unit', sortDir: 1 };
  var COLS = [
    { k: 'unit', t: 'Unit', l: 1 }, { k: 'type', t: 'Unit Type', l: 1 },
    { k: 'reason', t: 'Reason', l: 1, tip: 'Not in asset table: the unit is in neither matching asset table. Inactive in asset table: a trailer whose TrailerAssetInfo Active flag is 0. Now in an asset table: marked Include earlier and since added to an asset table; still listed so the Include can be changed to Exclude.' },
    { k: 'statusRows', t: 'In Safety Status', tip: 'Rows for this unit in Annual Safety Status' },
    { k: 'histRows', t: 'History Work Orders', tip: 'Work orders for this unit in Annual Safety History' },
    { k: 'pmRows', t: 'PM Items', tip: 'Rows for this unit in PM Status (dbo.PMDue)' },
    { k: 'due', t: 'Due Date' }, { k: 'lastCompleted', t: 'Last Completed' },
    { k: 'decision', t: 'Decision', l: 1, tip: 'Include shows the unit in the other Maintenance reports. Exclude (or Pending) hides it.' },
    { k: 'note', t: 'Note', l: 1 }, { k: 'updated', t: 'Updated', l: 1 }
  ];
  function decKey(r){ return r.decision || 'pending'; }
  ALL.forEach(function (r) { r.updated = r.by ? r.by + (r.at ? ' · ' + r.at : '') : ''; });

  fillSelect('reasonSel', uniq(ALL, 'reason'), 'All Reasons');
  document.getElementById('reasonSel').addEventListener('change', function () { state.reason = this.value; render(); });
  fillSelect('typeSel', uniq(ALL, 'type'), 'All Unit Types');
  document.getElementById('typeSel').addEventListener('change', function () { state.type = this.value; render(); });
  document.getElementById('searchInput').addEventListener('input', function () { state.q = this.value.trim().toLowerCase(); render(); });
  var decSeg = document.getElementById('decSeg');
  decSeg.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    state.dec = b.dataset.dec;
    [].forEach.call(decSeg.children, function (x) { x.classList.toggle('active', x === b); });
    render();
  });

  if (/[?&]show=pending(&|$)/.test(location.search)) {   // from the Lists overview's "Missing assets pending"
    state.dec = 'pending'; [].forEach.call(decSeg.children, function (x) { x.classList.toggle('active', x.dataset.dec === 'pending'); });
  }
  function filtered(){
    return ALL.filter(function (r) {
      if (state.dec && decKey(r) !== state.dec) return false;
      if (state.type && r.type !== state.type) return false;
      if (state.reason && r.reason !== state.reason) return false;
      if (state.q && (r.unit + ' ' + (r.note || '')).toLowerCase().indexOf(state.q) === -1) return false;
      return true;
    });
  }
  function cmp(a, b){
    var k = state.sortKey, x = a[k], y = b[k];
    var bx = x === null || x === undefined || x === '', by = y === null || y === undefined || y === '';
    if (bx) return by ? 0 : 1; if (by) return -1;
    var r = (typeof x === 'number' && typeof y === 'number') ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true });
    return r * state.sortDir;
  }
  var TDEC = { 'Missing Units': '', 'Pending': 'pending', 'Included': 'Include', 'Excluded': 'Exclude' };
  function tileOn(k) { return TDEC.hasOwnProperty(k) && state.dec === TDEC[k] && !state.reason && !state.type && !state.q; }
  document.getElementById('lxStats').addEventListener('click', function (e) {   // a count tile is a quick filter: clear the filters, then set the Decision it stands for
    var t = e.target.closest('.stat'); if (!t || !TDEC.hasOwnProperty(t.getAttribute('data-t'))) return;
    state.reason = ''; state.type = ''; state.q = ''; document.getElementById('reasonSel').value = ''; document.getElementById('typeSel').value = ''; document.getElementById('searchInput').value = '';
    state.dec = TDEC[t.getAttribute('data-t')];
    [].forEach.call(decSeg.children, function (x) { x.classList.toggle('active', x.dataset.dec === state.dec); });
    render();
  });
  function renderStats(){
    var n = function (d) { return ALL.filter(function (r) { return decKey(r) === d; }).length; };
    var tiles = [['Missing Units', ALL.length], ['Pending', n('pending'), n('pending') > 0], ['Included', n('Include')], ['Excluded', n('Exclude')]];
    document.getElementById('lxStats').innerHTML = tiles.map(function (t) {
      return '<div class="stat' + (tileOn(t[0]) ? ' on' : '') + '" data-t="' + t[0] + '" title="Click to filter"><span class="k">' + t[0] + '</span><span class="v' + (t[2] ? ' flag' : '') + '">' + Number(t[1]).toLocaleString() + '</span></div>';
    }).join('');
  }
  var shownUnits = [];
  function drawHead(){
    var allOn = shownUnits.length > 0 && shownUnits.every(function (u) { return selected[u]; });
    document.getElementById('headRow').innerHTML = '<th style="width:34px;"><input type="checkbox" class="chk" id="selAll" title="Select / clear every unit shown"' + (allOn ? ' checked' : '') + '></th>' + COLS.map(function (c) {
      var on = state.sortKey === c.k;
      return '<th class="' + (c.l ? 'l ' : '') + (on ? 'sorted' : '') + '"' + (c.tip ? ' title="' + esc(c.tip) + '"' : '') + ' data-sort-key="' + c.k + '">' + esc(c.t) +
        '<span class="sort-arrow">' + (on ? (state.sortDir > 0 ? '▲' : '▼') : '') + '</span></th>';
    }).join('');
  }
  document.getElementById('headRow').addEventListener('click', function (e) {
    var th = e.target.closest('th[data-sort-key]'); if (!th) return;
    var k = th.dataset.sortKey;
    if (state.sortKey === k) state.sortDir = -state.sortDir; else { state.sortKey = k; state.sortDir = 1; }
    render();
  });
  function rowHtml(r){
    var d = r.decision;
    return '<tr data-unit="' + esc(r.unit) + '"' + (selected[r.unit] ? ' class="sel"' : '') + '><td><input type="checkbox" class="chk rowchk"' + (selected[r.unit] ? ' checked' : '') + '></td><td class="l"><strong>' + esc(r.unit) + '</strong></td><td class="l">' + esc(r.type || '') + '</td><td class="l">' + esc(r.reason || '') + '</td>' +
      '<td>' + r.statusRows + '</td><td>' + r.histRows + '</td><td>' + r.pmRows + '</td><td>' + fmtDate(r.due) + '</td><td>' + fmtDate(r.lastCompleted) + '</td>' +
      '<td class="l"><select class="dec-sel ' + (d === 'Include' ? 'inc' : (d === 'Exclude' ? 'exc' : '')) + '">' +
        '<option value=""' + (d ? '' : ' selected') + '>Pending</option><option value="Include"' + (d === 'Include' ? ' selected' : '') + '>Include</option><option value="Exclude"' + (d === 'Exclude' ? ' selected' : '') + '>Exclude</option></select></td>' +
      '<td class="l"><input type="text" class="note-in" maxlength="200" value="' + esc(r.note || '') + '" placeholder="optional"></td>' +
      '<td class="l updcell">' + esc(r.updated || '') + '</td></tr>';
  }
  function render(){
    var rows = filtered().sort(cmp);
    shownUnits = rows.map(function (r) { return r.unit; });
    renderStats(); drawHead(); renderBulk();
    document.getElementById('emptyState').style.display = rows.length ? 'none' : 'block';
    document.getElementById('tbody').innerHTML = rows.map(rowHtml).join('');
  }

  function renderBulk(){
    var n = Object.keys(selected).length;
    document.getElementById('bulkBar').style.display = n ? 'inline-flex' : 'none';
    document.getElementById('selCount').textContent = n.toLocaleString() + ' selected';
  }
  document.getElementById('headRow').addEventListener('change', function (e) {
    if (e.target.id !== 'selAll') return;
    shownUnits.forEach(function (u) { if (e.target.checked) selected[u] = true; else delete selected[u]; });
    render();
  });
  document.getElementById('tbody').addEventListener('change', function (e) {
    if (!e.target.classList.contains('rowchk')) return;
    var tr = e.target.closest('tr'), u = tr.dataset.unit;
    if (e.target.checked) selected[u] = true; else delete selected[u];
    tr.classList.toggle('sel', !!selected[u]);
    var allOn = shownUnits.every(function (x) { return selected[x]; });
    document.getElementById('selAll').checked = allOn;
    renderBulk();
  });
  document.getElementById('clearSel').addEventListener('click', function () { selected = {}; render(); });
  [].forEach.call(document.querySelectorAll('.bulk-btn[data-bulk]'), function (btn) {
    btn.addEventListener('click', function () {
      var units = Object.keys(selected); if (!units.length) return;
      var d = btn.dataset.bulk, label = d === '' ? 'Pending' : d;
      if (!window.confirm('Set ' + units.length + ' unit' + (units.length === 1 ? '' : 's') + ' to ' + label + '?')) return;
      var body = new URLSearchParams(); body.append('decision', d); units.forEach(function (u) { body.append('units[]', u); });
      var btns = document.querySelectorAll('.bulk-btn'); [].forEach.call(btns, function (b) { b.disabled = true; });
      fetch(SAVE_URL, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
        .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
        .then(function (r) {
          if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || 'save failed');
          ALL.forEach(function (rec) {
            if (!selected[rec.unit]) return;
            rec.decision = d;
            if (d === '' && !rec.note) { rec.by = null; rec.at = null; rec.updated = ''; }
            else { rec.by = r.body.updatedBy; rec.at = r.body.updatedAt; rec.updated = rec.by ? rec.by + (rec.at ? ' \u00b7 ' + rec.at : '') : ''; }
          });
          selected = {}; render();
        })
        .catch(function (err) { window.alert("Couldn't update the selected units \u2014 " + err.message); })
        .then(function () { [].forEach.call(btns, function (b) { b.disabled = false; }); });
    });
  });

  function save(tr, field){
    var unit = tr.dataset.unit, rec = ALL.filter(function (r) { return r.unit === unit; })[0];
    var sel = tr.querySelector('.dec-sel'), note = tr.querySelector('.note-in');
    var body = new URLSearchParams({ unit: unit, decision: sel.value, note: note.value });
    fetch(SAVE_URL, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, body: j }; }); })
      .then(function (r) {
        if (!r.ok || !r.body || !r.body.success) throw new Error((r.body && r.body.error) || 'save failed');
        rec.decision = sel.value; rec.note = note.value.trim();
        rec.by = r.body.updatedBy; rec.at = r.body.updatedAt; rec.updated = rec.by ? rec.by + (rec.at ? ' · ' + rec.at : '') : '';
        tr.querySelector('.updcell').textContent = rec.updated;
        sel.className = 'dec-sel ' + (rec.decision === 'Include' ? 'inc' : (rec.decision === 'Exclude' ? 'exc' : ''));
        var el = field === 'note' ? note : sel; el.classList.add('saved'); setTimeout(function () { el.classList.remove('saved'); }, 900);
        renderStats();
        if (field === 'decision' && state.dec) render();   // the row may no longer match the Decision filter
      })
      .catch(function (err) {
        (field === 'note' ? note : sel).classList.add('save-err');
        window.alert("Couldn't save " + unit + " — " + err.message);
      });
  }
  var tbody = document.getElementById('tbody');
  tbody.addEventListener('change', function (e) { if (e.target.classList.contains('dec-sel')) save(e.target.closest('tr'), 'decision'); });
  tbody.addEventListener('change', function (e) { if (e.target.classList.contains('note-in')) save(e.target.closest('tr'), 'note'); });
  render();
})();
</script>
<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
