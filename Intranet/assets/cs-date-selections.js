// Standard Date Selections (preset list, from / to, month, quarter) for the Customer Summary reports that have the older All Data / year / Custom Range buttons
// (Lanes, Hotspot, Day Summary). The old buttons stay in the page, hidden, and this drives them, so each report's own filtering code is untouched.
(function () {
  var seg = document.getElementById('yearSeg'), apply = document.getElementById('applyRangeBtn'), rs = document.getElementById('rangeStart') || document.getElementById('startDateInput'), re = document.getElementById('rangeEnd') || document.getElementById('endDateInput'),
      grp = document.getElementById('dateSelectionsGroup'), ms = document.getElementById('monthSelect');
  if (!seg || !apply || !rs || !re || !grp || !ms || document.getElementById('dsPreset')) return;
  document.body.classList.add('cs-ds');
  var fuelMode = rs.id === 'startDateInput';   // Fuel pages: the year buttons stay the page's own way of picking a year, so Month and Quarter keep working with This Year / Last Year
  function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function add(d, n) { var x = new Date(d.getFullYear(), d.getMonth(), d.getDate() + n); return x; }
  var today = new Date(), P = [['today', 'Today'], ['yesterday', 'Yesterday'], ['last7', 'Last 7 Days'], ['last30', 'Last 30 Days'], ['thisweek', 'This Week'], ['thismonth', 'This Month'], ['thisyear', 'This Year'], ['lastyear', 'Last Year'], ['custom', 'Custom Range']];
  var row1 = document.createElement('div'); row1.className = 'control-group-row';
  var sel = document.createElement('select'); sel.id = 'dsPreset'; sel.className = 'month-select'; sel.style.cssText = 'width:100%; max-width:none;';
  sel.innerHTML = P.map(function (p) { return '<option value="' + p[0] + '">' + p[1] + '</option>'; }).join(''); row1.appendChild(sel); sel.selectedIndex = -1;  // no choice shown while the page is on its default, all-data view
  var row2 = document.createElement('div'); row2.className = 'control-group-row';
  row2.innerHTML = '<div class="date-range-box"><input type="date" class="date-input" id="dsFrom"><span class="date-range-sep">to</span><input type="date" class="date-input" id="dsTo"></div>';
  var label = grp.querySelector('.control-group-label'); label.parentNode.insertBefore(row1, label.nextSibling); row1.parentNode.insertBefore(row2, row1.nextSibling);
  var f = document.getElementById('dsFrom'), t = document.getElementById('dsTo');
  function run(a, b) { rs.value = a; re.value = b; f.value = a; t.value = b; apply.click(); }
  function setPreset(v) {
    if (v === 'all') { var b = seg.querySelector('button[data-year="all"]'); f.value = t.value = ''; if (b) b.click(); return; }
    var e = today, s = today;
    if (v === 'yesterday') s = e = add(today, -1); else if (v === 'last7') s = add(today, -6); else if (v === 'last30') s = add(today, -29);
    else if (v === 'thisyear') { s = new Date(today.getFullYear(), 0, 1); } else if (v === 'lastyear') { s = new Date(today.getFullYear() - 1, 0, 1); e = new Date(today.getFullYear() - 1, 11, 31); } else if (v === 'thisweek') s = add(today, -((today.getDay() + 6) % 7)); else if (v === 'thismonth') s = new Date(today.getFullYear(), today.getMonth(), 1);
    if (v === 'custom') { if (f.value || t.value) run(f.value, t.value); return; }
    if (v === 'thisyear' || v === 'lastyear') { var yb = seg.querySelector('button[data-year="' + (today.getFullYear() - (v === 'lastyear' ? 1 : 0)) + '"]'); if (yb) { f.value = ymd(s); t.value = ymd(e); yb.click(); return; } }
    run(ymd(s), ymd(e));
  }
  sel.addEventListener('change', function () { setPreset(sel.value); });
  [f, t].forEach(function (i) { i.addEventListener('change', function () { sel.value = 'custom'; if (f.value || t.value) run(f.value, t.value); }); });
  // start on this year once the orders have loaded (the page sets its own state when the data arrives)
  if (fuelMode) {   // these pages start on this year to date already: show it, and keep the From / To boxes in step with the page (the month and quarter lists change them too)
    sel.value = 'thisyear'; f.value = ymd(new Date(today.getFullYear(), 0, 1)); t.value = ymd(today);
    setInterval(function () { if (document.activeElement !== f && rs.value && f.value !== rs.value) f.value = rs.value; if (document.activeElement !== t && re.value && t.value !== re.value) t.value = re.value; }, 400);
    Array.prototype.forEach.call(document.querySelectorAll('#monthSelect, #quarterSelect'), function (m) { m.addEventListener('change', function () { if (m.value !== 'all') sel.selectedIndex = -1; }); });
  }
  if (!fuelMode) {   // a month or quarter picked with This Year / Last Year: show its dates in From / To and leave the preset blank (the page itself does the filtering)
    var ms2 = document.getElementById('monthSelect'), qs2 = document.getElementById('quarterSelect');
    function showMQ() {
      var act = seg.querySelector('button.active'), yr = act && /^\d{4}$/.test(act.getAttribute('data-year') || '') ? +act.getAttribute('data-year') : 0; if (!yr) return;
      var m = ms2 && ms2.value !== 'all' ? +ms2.value : 0, q = qs2 && qs2.value !== 'all' ? +String(qs2.value).slice(1) : 0, a, b;
      if (m) { a = new Date(yr, m - 1, 1); b = new Date(yr, m, 0); } else if (q) { a = new Date(yr, (q - 1) * 3, 1); b = new Date(yr, q * 3, 0); } else return;
      if (b > today) b = today; f.value = ymd(a); t.value = ymd(b); sel.selectedIndex = -1;
    }
    [ms2, qs2].forEach(function (m) { if (m) m.addEventListener('change', function () { setTimeout(showMQ, 0); }); });
  }
  var tries = 0;
  (function wait() {
    if (fuelMode) return;
    var ready = false; try { ready = !!DATA; } catch (e) {} if (!ready) { try { ready = allRows.length > 0 && MASTER_ORIGINS.length > 0; } catch (e) {} }
    if (ready) { setTimeout(function () { sel.value = 'thisyear'; setPreset('thisyear'); }, 400); }
    else if (tries++ < 400) setTimeout(wait, 150);
  })();
  // the page switches the month and quarter lists off while a date range is active
  Array.prototype.forEach.call(document.querySelectorAll('#monthSelect, #quarterSelect'), function (m) { m.title = 'Month and quarter work with All Data or a year; a date range replaces them'; });
})();

// Same standard for the reports that submit the page (Open Orders, Accessorials, Unlinked): the old year buttons stay in the page, hidden, and the
// preset list and from / to boxes set the page's own year, from and to fields, then submit the form.
(function () {
  var seg = document.getElementById('yearSeg'), yi = document.getElementById('yearInput');
  if (!seg || !yi || document.getElementById('applyRangeBtn') || document.getElementById('dsPreset')) return;
  var form = seg.closest('form'), box = document.getElementById('dateRangeBox'), grp = seg.closest('.control-group');
  if (!form || !box || !grp || !form.elements['from'] || !form.elements['to']) return;
  document.body.classList.add('cs-ds');
  function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function add(d, n) { return new Date(d.getFullYear(), d.getMonth(), d.getDate() + n); }
  var now = new Date(), Y = now.getFullYear(), hasAll = yi.value === 'all';  // no All Data choice here, unless the page is already showing it
  var mon = add(now, -((now.getDay() + 6) % 7));
  var R = {
    today: [now, now], yesterday: [add(now, -1), add(now, -1)], last7: [add(now, -6), now], last30: [add(now, -29), now],
    thisweek: [mon, now], thismonth: [new Date(Y, now.getMonth(), 1), now], thisyear: [new Date(Y, 0, 1), now], lastyear: [new Date(Y - 1, 0, 1), new Date(Y - 1, 11, 31)]
  };
  var P = (hasAll ? [['all', 'All Data']] : []).concat([['today', 'Today'], ['yesterday', 'Yesterday'], ['last7', 'Last 7 Days'], ['last30', 'Last 30 Days'], ['thisweek', 'This Week'], ['thismonth', 'This Month'], ['thisyear', 'This Year'], ['lastyear', 'Last Year'], ['custom', 'Custom Range']]);
  var row1 = document.createElement('div'); row1.className = 'control-group-row';
  var sel = document.createElement('select'); sel.id = 'dsPreset'; sel.className = 'month-select'; sel.style.cssText = 'width:100%; max-width:none;';
  sel.innerHTML = P.map(function (p) { return '<option value="' + p[0] + '">' + p[1] + '</option>'; }).join(''); row1.appendChild(sel);
  var row2 = document.createElement('div'); row2.className = 'control-group-row';
  row2.innerHTML = '<div class="date-range-box"><input type="date" class="date-input" id="dsFrom"><span class="date-range-sep">to</span><input type="date" class="date-input" id="dsTo"></div>';
  var label = grp.querySelector('.control-group-label'); label.parentNode.insertBefore(row1, label.nextSibling); row1.parentNode.insertBefore(row2, row1.nextSibling);
  seg.parentNode.style.display = 'none';
  var f = document.getElementById('dsFrom'), t = document.getElementById('dsTo');
  // show the current selection
  var cf = form.elements['from'].value, ct = form.elements['to'].value, y = yi.value, cur = 'custom';
  if (y === 'all') cur = 'all';
  else if (y === 'today' || y === 'week' || y === 'month') cur = { today: 'today', week: 'thisweek', month: 'thismonth' }[y];
  else if (y === String(Y)) cur = 'thisyear';
  else if (y === String(Y - 1)) cur = 'lastyear';
  else if (y === 'custom') { for (var k in R) { if (ymd(R[k][0]) === cf && ymd(R[k][1]) === ct && k !== 'thisyear') { cur = k; break; } } }
  sel.value = cur;
  if (y === 'custom') { f.value = cf; t.value = ct; }
  else if (R[cur]) { f.value = ymd(R[cur][0]); t.value = ymd(R[cur][1]); }
  function go(yr, a, b) { yi.value = yr; form.elements['from'].value = a || ''; form.elements['to'].value = b || ''; form.submit(); }
  sel.addEventListener('change', function () {
    var v = sel.value;
    if (v === 'all') return go('all');
    if (v === 'thisyear') return go(String(Y));
    if (v === 'lastyear') return go(String(Y - 1));
    if (v === 'custom') { if (f.value && t.value) go('custom', f.value, t.value); else f.focus(); return; }
    go('custom', ymd(R[v][0]), ymd(R[v][1]));
  });
  [f, t].forEach(function (i) { i.addEventListener('change', function () { sel.value = 'custom'; if (f.value && t.value) go('custom', f.value, t.value); }); });
})();
