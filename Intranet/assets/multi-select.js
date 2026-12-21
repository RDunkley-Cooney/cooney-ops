// Standard tick-list dropdowns for the reports that still show their multi-select filters as navy scroll boxes (Fuel Summary, Fuel Comparison).
// Each .cb-list becomes a button that reads "Make: All" and opens the same list as a white panel with a search box; the list itself, and the page code
// that fills it and reads it back, is not touched. The Active / Inactive / Both buttons become a "Status" dropdown the same way.
(function () {
  var lists = document.querySelectorAll('.cb-list'); if (!lists.length || document.body.classList.contains('cbd-on')) return;
  document.body.classList.add('cbd-on');
  var panels = [];
  function closeAll(except) { panels.forEach(function (p) { if (p !== except) p.classList.remove('open'); }); }
  document.addEventListener('click', function (e) { panels.forEach(function (p) { if (!p.parentNode.contains(e.target)) p.classList.remove('open'); }); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeAll(null); });
  function labelOf(list) {
    var f = list.parentNode, l = f && f.querySelector('.cb-group-label'); if (l) return l.textContent.trim();
    var g = list.closest('.control-group'), gl = g && g.querySelector('.control-group-label'); return gl ? gl.textContent.trim() : 'Select';
  }
  Array.prototype.forEach.call(lists, function (list) {
    var field = list.parentNode, name = labelOf(list);
    field.classList.add('cbd');
    var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'month-select cbd-btn';
    var panel = document.createElement('div'); panel.className = 'cbd-panel';
    var q = document.createElement('input'); q.type = 'text'; q.className = 'cbd-q'; q.placeholder = 'Search…'; q.autocomplete = 'off'; q.style.display = 'none';
    field.insertBefore(btn, list); panel.appendChild(q); panel.appendChild(list); field.appendChild(panel); panels.push(panel);
    function opts() { return Array.prototype.slice.call(list.querySelectorAll('.cb-option:not(.cb-option-all)')); }
    function text(o) { var s = o.querySelector('span'); return s ? s.textContent : ''; }
    function sum() {
      var real = Array.prototype.slice.call(list.querySelectorAll('input.cb-input')).filter(function (b) { return !b.hasAttribute('data-cb-all') && b.checked; });
      var names = real.map(function (b) { var s = b.parentNode.querySelector('span'); return s ? s.textContent : b.value; });
      btn.textContent = name + ': ' + (!real.length ? 'All' : (real.length <= 2 ? names.join(', ') : real.length + ' selected'));
      btn.title = names.join('; ');
    }
    function filter() {
      var v = q.value.trim().toLowerCase(), n = opts();
      q.style.display = n.length > 8 ? '' : 'none';
      n.forEach(function (o) { o.style.display = !v || text(o).toLowerCase().indexOf(v) >= 0 ? '' : 'none'; });
    }
    btn.addEventListener('click', function (e) { e.stopPropagation(); var open = !panel.classList.contains('open'); closeAll(open ? panel : null); panel.classList.toggle('open', open); if (open && q.style.display !== 'none') q.focus(); });
    q.addEventListener('input', filter);
    list.addEventListener('change', sum);
    new MutationObserver(function () { sum(); filter(); }).observe(list, { childList: true });
    sum(); filter();
  });
  // Unit Status: Active / Inactive / Both buttons -> a dropdown that clicks them
  var seg = document.getElementById('activeSeg');
  if (seg) {
    var bs = Array.prototype.slice.call(seg.querySelectorAll('button[data-active]')), host = seg.parentNode;
    var sel = document.createElement('select'); sel.id = 'dsStatus'; sel.className = 'month-select';
    sel.innerHTML = bs.map(function (b) { return '<option value="' + b.getAttribute('data-active') + '">Status: ' + b.textContent.trim() + '</option>'; }).join('');
    function sync() { var a = seg.querySelector('button.active'); if (a) sel.value = a.getAttribute('data-active'); }
    sel.addEventListener('change', function () { var b = seg.querySelector('button[data-active="' + sel.value + '"]'); if (b) b.click(); });
    new MutationObserver(sync).observe(seg, { attributes: true, subtree: true, attributeFilter: ['class'] });
    seg.style.display = 'none'; host.classList.add('cbd'); host.insertBefore(sel, seg); sync();
  }
})();
