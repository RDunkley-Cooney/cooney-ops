// Standard driver pick list: "Last, First", sorted, with a search that matches any part of the name in any word order.
// The page's own <select> stays in the page, hidden, and keeps its value and change events, so each report's code is untouched.
(function () {
  var SEL = 'select#driverSelect, select[name=dr], select[name=driver], select[name=d], select#fDrv, select#fDriver, select#dcDriver, select[name=u]';
  var css = document.createElement('style');
  css.textContent = '.dp{position:relative;display:inline-block;min-width:0;vertical-align:middle}.dp.dp-wide{display:block;width:100%}' +
    '.dp-btn{display:block;width:100%;box-sizing:border-box;text-align:left;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;cursor:pointer}' +
    '.dp-btn.dp-plain{height:24px;padding:0 20px 0 8px;font:inherit;font-size:11px;background:#fff;color:#1d2b3a;border:1px solid #b8c4d4;border-radius:5px}' +
    '.dp-btn:after{content:"\\25BE";float:right;margin-left:6px;opacity:.7}' +
    '.dp-panel{display:none;position:absolute;left:0;top:100%;margin-top:2px;z-index:99999;min-width:220px;max-width:340px;background:#fff;color:#1d2b3a;border:1px solid #b8c4d4;border-radius:6px;box-shadow:0 6px 18px rgba(0,0,0,.2);padding:6px}' +
    '.dp.open .dp-panel{display:block}' +
    '.dp-q{width:100%;box-sizing:border-box;height:24px;padding:0 8px;font:inherit;font-size:11px;border:1px solid #b8c4d4;border-radius:5px;margin-bottom:4px;color:#1d2b3a;background:#fff}' +
    '.dp-q:focus{outline:2px solid #e8964a;outline-offset:0}' +
    '.dp-list{max-height:260px;overflow:auto}.dp-list div{padding:4px 8px;font-size:11px;cursor:pointer;border-radius:4px;white-space:nowrap}' +
    '.dp-list div:hover,.dp-list div.on{background:#e6eef8}.dp-list div.cur{font-weight:700}.dp-none{padding:4px 8px;font-size:11px;color:#6b7a8c}';
  document.head.appendChild(css);

  function isAll(o) { return o.value === '' || o.value === 'ALL' || /^(all\b|choose\b|select\b|driver:|\(none\))/i.test(o.text.trim()); }
  function nice(t) {
    t = t.split(/\s*[\u00b7|]\s*/)[0].trim()   // "Name (ID) \u00b7 13": keep the name and ID, the extra tail is left off the label
    t = t.replace(/\s*[-\u2013]\s*$/, '');                              // a dash left hanging at the end
    var dp = t.split(/\s+[-\u2013]\s+/);                                         // "1234 - Donald Young" or "Donald Young - 1234"
    if (dp.length === 2) {
      var isCode = function (x) { return /^[A-Za-z0-9#]+$/.test(x.trim()) && (/\d/.test(x) || x === x.toUpperCase()); };
      if (isCode(dp[0]) && !isCode(dp[1])) return nice(dp[1]) + ' (' + dp[0].trim() + ')';
      if (isCode(dp[1]) && !isCode(dp[0])) return nice(dp[0]) + ' (' + dp[1].trim() + ')';
    }
    var m = /^(.*?)(\s*\([^)]*\))?$/.exec(t.trim()), n = m[1].trim(), sfx = m[2] || '';
    if (n && n.indexOf(',') < 0) { var p = n.split(/\s+/); if (p.length > 1) { var last = p.pop(); n = last + ', ' + p.join(' '); } }
    return n + sfx;
  }
  function norm(s) { return s.toLowerCase().replace(/[,.]/g, ' ').replace(/\s+/g, ' ').trim(); }

  function enhance(sel, kind) {
    if (sel.dataset.dp) return; sel.dataset.dp = '1';
    var units = kind === 'units', fmt = units ? function (t) { return t.trim(); } : nice;   // a unit list keeps its labels, sorted by number
    var wrap = document.createElement('span'); wrap.className = 'dp' + (sel.classList.contains('month-select') || sel.classList.contains('unit-select') ? ' dp-wide' : '');
    var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'dp-btn ' + (sel.className || 'dp-plain'); if (!sel.className) btn.className = 'dp-btn dp-plain';
    var panel = document.createElement('div'); panel.className = 'dp-panel';
    panel.innerHTML = '<input type="text" class="dp-q" placeholder="Search ' + (units ? 'units' : 'drivers') + '&hellip;" autocomplete="off"><div class="dp-list"></div>';
    wrap.appendChild(btn); wrap.appendChild(panel); sel.parentNode.insertBefore(wrap, sel);
    var q = panel.querySelector('.dp-q'), list = panel.querySelector('.dp-list'), busy = false;

    function tidy() {   // "Last, First" labels, sorted, the All choice first
      if (busy) return; busy = true;
      var cur = sel.value, opts = Array.prototype.slice.call(sel.options), lead = [], rest = [];
      opts.forEach(function (o) { if (isAll(o)) lead.push(o); else { if (!o.title) o.title = o.text; o.text = fmt(o.text); rest.push(o); } });
      rest.sort(function (a, b) { return units ? a.text.localeCompare(b.text, undefined, { numeric: true }) : (a.text.toLowerCase() < b.text.toLowerCase() ? -1 : a.text.toLowerCase() > b.text.toLowerCase() ? 1 : 0); });
      var same = lead.concat(rest).every(function (o, i) { return opts[i] === o; });
      if (!same) { lead.concat(rest).forEach(function (o) { sel.appendChild(o); }); sel.value = cur; }
      busy = false;
    }
    function label() { var o = sel.options[sel.selectedIndex]; btn.textContent = o ? o.text : ''; btn.title = btn.textContent; }
    function fill() {
      var toks = norm(q.value).split(' ').filter(Boolean), n = 0; list.innerHTML = '';
      Array.prototype.forEach.call(sel.options, function (o) {
        var t = norm(o.text); if (toks.some(function (k) { return t.indexOf(k) < 0; })) return;
        var d = document.createElement('div'); d.textContent = o.text; d.dataset.v = o.value; if (o.value === sel.value) d.className = 'cur'; list.appendChild(d); n++;
      });
      if (!n) list.innerHTML = '<div class="dp-none">No match (' + sel.options.length + ' in this list)</div>'; else if (q.value) list.firstChild.classList.add('on');
    }
    function pick(v) {
      sel.value = v; label(); wrap.classList.remove('open');
      sel.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function open() { document.querySelectorAll('.dp.open').forEach(function (x) { x.classList.remove('open'); }); q.value = ''; fill(); wrap.classList.add('open'); q.focus(); }
    btn.addEventListener('click', function (e) { e.stopPropagation(); if (wrap.classList.contains('open')) wrap.classList.remove('open'); else open(); });
    panel.addEventListener('click', function (e) { e.stopPropagation(); var d = e.target.closest('[data-v]'); if (d) pick(d.dataset.v); });
    q.addEventListener('input', fill);
    q.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { wrap.classList.remove('open'); btn.focus(); }
      else if (e.key === 'Enter') { e.preventDefault(); var d = list.querySelector('.on') || list.querySelector('[data-v]'); if (d) pick(d.dataset.v); }
      else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault(); var items = Array.prototype.slice.call(list.querySelectorAll('[data-v]')), i = items.indexOf(list.querySelector('.on'));
        if (!items.length) return; if (i >= 0) items[i].classList.remove('on'); i = e.key === 'ArrowDown' ? Math.min(items.length - 1, i + 1) : Math.max(0, i - 1);
        items[i].classList.add('on'); items[i].scrollIntoView({ block: 'nearest' });
      }
    });
    document.addEventListener('click', function () { wrap.classList.remove('open'); });
    new MutationObserver(function () { tidy(); label(); }).observe(sel, { childList: true });
    sel.addEventListener('change', label);
    setInterval(label, 600);   // the page sets the value from its own code (Reset, clicking a row)
    tidy(); label();
    // take over the dropdown's place in the layout: same width, margins, flex and grid position
    var cs = getComputedStyle(sel), w = sel.getBoundingClientRect().width; sel.style.display = 'none'; wrap.appendChild(sel);   // the hidden select lives inside the wrapper so the layout still counts one item
    ['margin', 'flex', 'alignSelf', 'gridColumn', 'order'].forEach(function (k) { wrap.style[k] = cs[k]; });
    wrap.classList.remove('dp-wide'); wrap.style.display = cs.display === 'inline-block' || cs.display === 'inline' ? 'inline-block' : 'block';
    if (w > 0) { wrap.style.width = Math.ceil(w) + 'px'; wrap.style.maxWidth = '100%'; } else { wrap.style.width = '100%'; wrap.style.minWidth = '160px'; }
  }
  function isDriverList(sel) {   // name="dr" is also a date range on one report, so check the first choice reads like a driver list
    if (/^(driverSelect|fDrv|fDriver|dcDriver)$/.test(sel.id) || sel.name === 'driver') return true;
    return !!sel.options[0] && /driver/i.test(sel.options[0].text);
  }
  function isUnitList(sel) { return sel.name === 'u' && !!sel.options[0] && /unit/i.test(sel.options[0].text); }   // name="u" on the fuel pages: a list of truck numbers, first choice All units
  function scan() { Array.prototype.forEach.call(document.querySelectorAll(SEL), function (s) { if (isDriverList(s)) enhance(s, 'drivers'); else if (isUnitList(s)) enhance(s, 'units'); }); }
  scan();
  new MutationObserver(scan).observe(document.body, { childList: true, subtree: true });
})();
