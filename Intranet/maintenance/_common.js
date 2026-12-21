
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function fmtNum(v, d){
    if (v === null || v === undefined || isNaN(v)) return '&mdash;';
    return Number(v).toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: d });
  }
  function fmtDate(s){ return s ? esc(s) : '&mdash;'; }
  function uniq(rows, key){
    var seen = {}, out = [];
    rows.forEach(function (r) { var v = r[key]; if (v !== null && v !== undefined && v !== '' && !seen[v]) { seen[v] = 1; out.push(v); } });
    return out.sort(function (a, b) { return String(a).localeCompare(String(b), undefined, { numeric: true }); });
  }
  function fillSelect(id, values, allLabel){
    var sel = document.getElementById(id);
    sel.innerHTML = '<option value="">' + esc(allLabel) + '</option>' +
      values.map(function (v) { return '<option value="' + esc(v) + '">' + esc(v) + '</option>'; }).join('');
  }
  function fmtStamp(s){
    if (!s) return '';
    var d = new Date(String(s).replace(' ', 'T'));
    if (isNaN(d.getTime())) return s;
    return d.toLocaleDateString('en-US', { year:'numeric', month:'short', day:'numeric' }) + ' ' +
           d.toLocaleTimeString('en-US', { hour:'numeric', minute:'2-digit' });
  }
  function statusClass(txt){
    var t = String(txt || '').toLowerCase();
    if (/over|late|past|expired|fail/.test(t)) return 'bad';
    if (/due|soon|warn|upcoming|pend/.test(t)) return 'warn';
    if (/ok|good|current|compliant|pass|done|complete/.test(t)) return 'ok';
    return '';
  }
  function csvCell(v){ v = v == null ? '' : String(v); return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; }
  function downloadCsv(name, headers, rows){
    var lines = [headers.map(csvCell).join(',')].concat(rows.map(function (r) { return r.map(csvCell).join(','); }));
    var blob = new Blob([lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
    var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name;
    document.body.appendChild(a); a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
  }
  (function () {
    var header = document.getElementById('reportHeader');
    var btn = document.getElementById('filtersToggle');
    var KEY = 'maintenance-' + document.body.dataset.page + '-filters-collapsed';
    function setCollapsed(c){
      header.classList.toggle('collapsed', c);
      btn.title = c ? 'Show filters' : 'Hide filters'; btn.setAttribute('aria-label', btn.title);
      try { localStorage.setItem(KEY, c ? '1' : '0'); } catch (e) {}
    }
    btn.addEventListener('click', function () { setCollapsed(!header.classList.contains('collapsed')); });
    try { if (localStorage.getItem(KEY) === '1') setCollapsed(true); } catch (e) {}
  })();

  /* Choose Columns popover (same idea as the Fuel reports). cfg: {btn, pop, cols:[{k,t}], storageKey, defaultHidden:[k], onChange}.
     Returns {visible(k)}. The choice is remembered per browser. */
  function setupColumnChooser(cfg){
    var hidden = {};
    try { var saved = JSON.parse(localStorage.getItem(cfg.storageKey) || 'null'); if (saved && typeof saved === 'object') hidden = saved; else throw 0; }
    catch (e) { hidden = {}; (cfg.defaultHidden || []).forEach(function (k) { hidden[k] = true; }); }
    var btn = document.getElementById(cfg.btn), pop = document.getElementById(cfg.pop);
    function save(){ try { localStorage.setItem(cfg.storageKey, JSON.stringify(hidden)); } catch (e) {} }
    function draw(){
      pop.innerHTML = cfg.cols.map(function (c) {
        return '<label><input type="checkbox" data-k="' + c.k + '"' + (hidden[c.k] ? '' : ' checked') + '> ' + esc(c.t) + '</label>';
      }).join('') + '<div class="cols-reset"><a id="' + cfg.pop + 'Reset">Reset to default</a></div>';
    }
    draw();
    btn.addEventListener('click', function (e) { e.stopPropagation(); pop.style.display = pop.style.display === 'none' ? 'block' : 'none'; });
    document.addEventListener('click', function (e) { if (!pop.contains(e.target) && e.target !== btn) pop.style.display = 'none'; });
    pop.addEventListener('change', function (e) {
      var k = e.target.getAttribute('data-k'); if (!k) return;
      if (e.target.checked) delete hidden[k]; else hidden[k] = true;
      save(); cfg.onChange();
    });
    pop.addEventListener('click', function (e) {
      if (e.target.id === cfg.pop + 'Reset') { hidden = {}; (cfg.defaultHidden || []).forEach(function (k) { hidden[k] = true; }); save(); draw(); cfg.onChange(); }
    });
    return { visible: function (k) { return !hidden[k]; } };
  }

  // ---- Open work orders (dbo.OpenWorkOrders) -- shared by the PM reports ----------------------
  // Detail table for one unit: d = { rows } or { error } (undefined while loading).
  function woDetailHtml(u, d, excl){
    if (!d) return '<div class="wo-box">Loading&hellip;</div>';
    if (d.error) return '<div class="wo-box num-bad">' + esc(d.error) + '</div>';
    var rowsShown = excl ? d.rows.filter(function (w) { return w.wo !== excl; }) : d.rows;
    if (!rowsShown.length) return '<div class="wo-box">No ' + (excl ? 'other ' : '') + 'open work orders found for unit ' + esc(u) + ' in the open work order table (the count above may be from an earlier refresh).</div>';
    var h = '<div class="wo-box">' + (excl ? '<div style="color:var(--muted);margin-bottom:4px;">Other open work orders for this unit (' + esc(excl) + ' itself is left out)</div>' : '') + '<table class="wo-tbl"><thead><tr><th class="l">Work Order</th><th class="l">Status</th><th class="l">Shop</th><th class="l">Priority</th><th>Opened</th><th>Days Open</th><th class="l">Annual Section</th><th>Sections</th><th>Work Items</th><th class="l">Created By</th><th>Last Modified</th><th class="l">Modified By</th></tr></thead><tbody>';
    rowsShown.forEach(function (w) {
      h += '<tr><td class="l"><strong>' + esc(w.wo) + '</strong></td><td class="l">' + esc(w.status || '') + '</td><td class="l">' + esc(w.shop || '') + '</td><td class="l">' + esc(w.priority || '') + '</td>' +
        '<td>' + fmtDate(w.opened) + '</td><td' + (w.days > 90 ? ' class="num-bad"' : '') + '>' + (w.days == null ? '&mdash;' : fmtNum(Number(w.days), 0)) + '</td>' +
        '<td class="l">' + esc(w.annual || '') + '</td><td>' + esc(w.sections == null ? '' : w.sections) + '</td><td>' + esc(w.items == null ? '' : w.items) + '</td>' +
        '<td class="l">' + esc(w.createdBy || '') + '</td><td>' + (w.modified ? fmtStamp(w.modified) : '') + '</td><td class="l">' + esc(w.modifiedBy || '') + '</td></tr>';
    });
    return h + '</tbody></table></div>';
  }
  // Click-to-expand open work orders under a row. cfg: { tbody, onChange } -- onChange re-renders.
  // Rows that have open work orders are emitted as <tr class="wo-clk" data-unit>; call woRowExtra(r, colspan)
  // right after such a row to get its detail row.
  var woOpen = {}, woData = {};   // woOpen is per ROW (r.woKey), woData per unit
  function woFetch(u, rerender){
    if (woData[u]) return;
    woData[u] = { loading: true };
    fetch('open-wo.php?unit=' + encodeURIComponent(u), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) { woData[u] = j.success ? { rows: j.rows } : { error: j.error || 'Could not load work orders' }; rerender(); })
      .catch(function () { woData[u] = { error: 'Could not load work orders' }; rerender(); });
  }
  function woRowAttrs(r){
    var clk = r.openWO > 0;
    return clk ? ' class="wo-clk' + (woOpen[r.woKey] ? ' wo-on' : '') + '" data-unit="' + esc(r.unit) + '" data-key="' + esc(r.woKey) + '" title="Click to ' + (woOpen[r.woKey] ? 'hide' : 'show') + ' the open work orders"' : '';
  }
  function woRowExtra(r, span){
    return (r.openWO > 0 && woOpen[r.woKey]) ? '<tr class="wo-detail"><td colspan="' + span + '">' + woDetailHtml(r.unit, woData[r.unit] && woData[r.unit].loading ? undefined : woData[r.unit], r.excludeWO) + '</td></tr>' : '';
  }
  // For a group folded BY UNIT: the unit's open work orders are shown once, right under the group header
  // (rows themselves are not clickable there).
  function woGroupDetail(rows, span, rerender){
    var r = rows[0];
    if (!r || !((r.openAll != null ? r.openAll : r.openWO) > 0)) return '';
    woFetch(r.unit, rerender);
    var d = woData[r.unit];
    return '<tr class="wo-detail"><td colspan="' + span + '">' + woDetailHtml(r.unit, d && d.loading ? undefined : d) + '</td></tr>';
  }
  // Returns true when the click was on an open-WO row (and has been handled).
  function woHandleClick(e, rerender){
    var wr = e.target.closest('tr.wo-clk'); if (!wr) return false;
    var k = wr.dataset.key; woOpen[k] = !woOpen[k];
    if (woOpen[k]) woFetch(wr.dataset.unit, rerender);
    rerender(); return true;
  }
  function woCell(c, v){
    if (c === 'openWO') return '<td>' + (v === null || v === undefined ? '&mdash;' : (v > 0 ? '<strong>' + v + '</strong>' : '0')) + '</td>';
    if (c === 'latestWO') return '<td class="l">' + esc(v == null ? '' : v) + '</td>';
    return '<td>' + fmtDate(v) + '</td>';   // openSince
  }
  var WO_OPTIONS = '<option value="">All</option><option value="open">Has an open WO</option><option value="No">No open WO</option>';

  // ---- Grouped views: columns that are the same for every row of a group are left out of the
  // rows and described once in the group header instead. kind = 'unit' | 'type' | 'comp' | 'owned' | 'shop' | other.
  var UNIT_FIXED = ['unit', 'type', 'ustatus', 'make', 'model', 'year', 'atype', 'owned', 'active', 'engine', 'axles', 'serial', 'inservice', 'openWO', 'latestWO', 'openSince'];
  function groupFixedCols(kind){
    if (kind === 'unit') return UNIT_FIXED;
    if (kind === 'type') return ['type'];
    if (kind === 'comp') return ['comp', 'ccode', 'code'];
    if (kind === 'owned') return ['owned'];
    if (kind === 'shop') return ['shop'];
    return [];
  }
  // One-line asset description for a unit's group header, e.g. "TRACTOR · International 2015 · Company".
  function unitAssetLine(r){
    var mm = [r.make, r.model, r.year].filter(function (x) { return x !== null && x !== undefined && x !== ''; }).join(' ');
    return [r.type, mm, r.atype, r.owned, r.engine].filter(function (x) { return x !== null && x !== undefined && x !== ''; }).join(' \u00b7 ');
  }

