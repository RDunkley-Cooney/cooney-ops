// Collapse arrow for the standard filter header (.ui-filters)
document.addEventListener('click', function (e) {
  var b = e.target.closest ? e.target.closest('.ui-filters .filters-toggle') : null; if (!b) return;
  var h = b.closest('.ui-filters'); h.classList.toggle('collapsed'); b.title = h.classList.contains('collapsed') ? 'Show filters' : 'Hide filters';
});

// ---- Search-as-you-type for EVERY search box (same behaviour as GPS Reports) ----
// Any text/search input that looks like a search box is given a suggestion list while you type, drawn from what that page is searching across:
// the cells of the tables on the page (labelled with their column heading). Picking a suggestion fills the box and fires input/change so the
// page's own filter runs (a plain GET form is submitted). Boxes with their own list (inside .asset-search) or data-ac="off" are left alone.
(function () {
  if (window.__uiAc) return; window.__uiAc = true;
  var panel = null, cur = null, items = [], hi = -1, picking = false;
  function isSearch(el) {
    if (!el || el.tagName !== 'INPUT' || el.readOnly || el.disabled) return false;
    var t = (el.type || 'text').toLowerCase(); if (t !== 'search' && t !== 'text') return false;
    if (el.getAttribute('data-ac') === 'off' || el.closest('.asset-search, dialog, .modal, [data-ac="off"]')) return false;
    var s = (el.id + ' ' + el.name + ' ' + (el.placeholder || '') + ' ' + el.className + ' ' + (el.getAttribute('aria-label') || '')).toLowerCase();
    return t === 'search' || /search|find|filter|(^|[^a-z])q([^a-z]|$)|lookup/.test(s);
  }
  function kk(v) { return v.toLowerCase().replace(/[^a-z0-9]+/g, ''); }   // same name with different spacing/punctuation counts once
  function pool() {   // distinct cell texts of the page's tables, with their column heading
    var seen = {}, out = [];
    Array.prototype.forEach.call(document.querySelectorAll('table'), function (tb) {
      if (tb.closest('#uiAc')) return;
      var heads = []; Array.prototype.forEach.call(tb.querySelectorAll('thead th'), function (th, i) { heads[i] = (th.textContent || '').replace(/[▲▼]/g, '').trim(); });
      Array.prototype.forEach.call(tb.querySelectorAll('tbody tr'), function (tr) {
        if (out.length > 6000) return;
        Array.prototype.forEach.call(tr.children, function (td, i) {
          if (td.children.length > 3 || td.colSpan > 1 || td.hasAttribute('data-noac') || td.classList.contains('p-al')) return;   // cells marked data-noac (e.g. the alternate pay-name spellings) never feed suggestions
          var ctl = td.querySelector('input, select'), v;
          if (ctl) {   // editable cell: suggest what is in the box (selected option for a drop-down), never the whole option list
            var ty = (ctl.type || '').toLowerCase();
            if (ctl.tagName === 'SELECT') v = ctl.selectedIndex >= 0 ? (ctl.options[ctl.selectedIndex].text || '') : '';
            else if (ty === 'text' || ty === 'search' || ty === 'email' || ty === 'tel' || ty === '') v = ctl.value || '';
            else return;
            v = v.replace(/\s+/g, ' ').trim(); if (/^[\u2014-]+$/.test(v)) return;
          } else v = (td.textContent || '').replace(/\s+/g, ' ').trim();
          if (v.length < 2 || v.length > 60 || /^[-$()\d.,:%\s]+$/.test(v) && v.length > 10 || seen[kk(v)]) return;
          seen[kk(v)] = 1; out.push({ n: v, t: heads[i] || '' });
        });
      });
    });
    return out;
  }
  function ensure() { if (panel) return panel; panel = document.createElement('div'); panel.id = 'uiAc'; panel.className = 'asset-search-results ui-ac'; document.body.appendChild(panel); return panel; }
  function close() { if (panel) panel.classList.remove('open'); items = []; hi = -1; }
  function esc(x) { return String(x).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function paint() {
    Array.prototype.forEach.call(panel.querySelectorAll('.asset-result-item'), function (e, i) { e.classList.toggle('hi', i === hi); if (i === hi && e.scrollIntoView) e.scrollIntoView({ block: 'nearest' }); });
  }
  function show(el) {
    var v = el.value.trim().toLowerCase(); if (v.length < 1) { close(); return; }
    var all = el.__acPool || (el.__acPool = pool()); cur = el;
    var starts = [], has = [];
    all.forEach(function (p) { var k = p.n.toLowerCase().indexOf(v); if (k === 0) starts.push(p); else if (k > 0) has.push(p); });
    items = starts.concat(has).slice(0, 30); hi = -1;
    var p = ensure();
    p.innerHTML = items.length ? items.map(function (x, i) { return '<div class="asset-result-item" data-i="' + i + '"><div class="asset-result-name">' + esc(x.n) + '</div>' + (x.t ? '<div class="asset-result-meta">' + esc(x.t) + '</div>' : '') + '</div>'; }).join('') : '<div class="asset-result-empty">No match &ndash; press Enter to search the text</div>';
    var r = el.getBoundingClientRect(); p.style.left = Math.max(4, Math.min(r.left, window.innerWidth - 270)) + 'px'; p.style.top = (r.bottom + 4) + 'px';
    p.classList.add('open');
  }
  function pick(i) {
    var x = items[i], el = cur; if (!x || !el) return; el.value = x.n; close(); picking = true;
    try { el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); } finally { picking = false; } close();
    var f = el.form; if (f && (f.method || 'get').toLowerCase() === 'get' && !f.__acBusy) { f.__acBusy = 1; setTimeout(function () { try { f.requestSubmit ? f.requestSubmit() : f.submit(); } catch (e) {} }, 60); }
  }
  document.addEventListener('input', function (e) { if (!picking && isSearch(e.target)) { e.target.__acPool = null; show(e.target); } }, true);
  document.addEventListener('focusin', function (e) { if (!picking && isSearch(e.target) && e.target.value.trim()) show(e.target); });
  document.addEventListener('keydown', function (e) {
    if (!panel || !panel.classList.contains('open') || e.target !== cur) return;
    if (e.key === 'ArrowDown') { hi = Math.min(items.length - 1, hi + 1); paint(); e.preventDefault(); }
    else if (e.key === 'ArrowUp') { hi = Math.max(0, hi - 1); paint(); e.preventDefault(); }
    else if (e.key === 'Enter' && hi >= 0) { e.preventDefault(); pick(hi); }
    else if (e.key === 'Escape') close();
  }, true);
  document.addEventListener('mousedown', function (e) { var it = e.target.closest ? e.target.closest('#uiAc .asset-result-item') : null; if (it) { e.preventDefault(); pick(+it.getAttribute('data-i')); } else if (!e.target.closest || !e.target.closest('#uiAc')) { if (e.target !== cur) close(); } });
  window.addEventListener('scroll', function () { if (panel && panel.classList.contains('open') && cur) { var r = cur.getBoundingClientRect(); panel.style.top = (r.bottom + 4) + 'px'; panel.style.left = Math.max(4, Math.min(r.left, window.innerWidth - 270)) + 'px'; } }, true);
})();
