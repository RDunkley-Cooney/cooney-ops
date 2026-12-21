// Admin-only check of the UI standard (assets/ui-standard.css) on the page you are looking at. Added by includes/theme.php for administrators.
// A small badge at the bottom right says "UI OK" or "UI: n to check"; click it for the list. Nothing is shown to other users.
(function () {
  function vis(e) { var r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden'; }
  function near(a, b, t) { return Math.abs(a - b) <= (t || 1.5); }
  function label(e) {
    var s = e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + (e.className && typeof e.className === 'string' ? '.' + e.className.trim().split(/\s+/).slice(0, 2).join('.') : '');
    var g = e.closest && e.closest('.control-group'); var t = g && g.querySelector('.control-group-label');
    return s + (t ? ' (in "' + t.textContent.trim() + '")' : '');
  }
  function run() {
    var bad = [];
    // stat bars
    Array.prototype.forEach.call(document.querySelectorAll('.stat-bar, #statBar'), function (b) {
      if (!vis(b)) return; var h = b.getBoundingClientRect().height;
      if (!near(h, 48)) bad.push('Stat bar is ' + Math.round(h) + 'px high (standard 48px)');
      var cs = getComputedStyle(b); if (cs.backgroundColor !== 'rgb(239, 236, 226)') bad.push('Stat bar colour is ' + cs.backgroundColor + ' (standard rgb(239, 236, 226))');
      var v = b.querySelector('.stat .v'); if (v && getComputedStyle(v).fontSize !== '16px') bad.push('Stat value size is ' + getComputedStyle(v).fontSize + ' (standard 16px)');
      Array.prototype.forEach.call(b.querySelectorAll('.stat'), function (c) { if (vis(c) && !near(c.getBoundingClientRect().height, 47)) bad.push('Stat box "' + (c.querySelector('.k') || c).textContent.trim().slice(0, 24) + '" is ' + Math.round(c.getBoundingClientRect().height) + 'px high (standard 47px)'); });
    });
    // filter controls
    var sel = '.controls select, .controls input[type=text], .controls input[type=search], .controls input[type=number], .controls details.mdd summary, .controls .date-range-box, .controls .seg:not(.small)';
    Array.prototype.forEach.call(document.querySelectorAll(sel), function (e) {
      if (!vis(e)) return; var h = e.getBoundingClientRect().height; if (!near(h, 24)) bad.push('Control ' + label(e) + ' is ' + Math.round(h) + 'px high (standard 24px)');
    });
    Array.prototype.forEach.call(document.querySelectorAll('.controls input[type=text], .controls input[type=search]'), function (e) {
      if (!vis(e)) return; var cs = getComputedStyle(e); if (cs.borderTopWidth !== '1px') bad.push('Search box ' + label(e) + ' has a ' + cs.borderTopWidth + ' border (standard 1px)');
    });
    // box titles bold, boxes the right height for their rows
    Array.prototype.forEach.call(document.querySelectorAll('.controls .control-group'), function (g) {
      if (!vis(g)) return;
      var t = g.querySelector('.control-group-label'); if (t && !t.closest('.mrow') && parseInt(getComputedStyle(t).fontWeight, 10) < 700) bad.push('Box title "' + t.textContent.trim() + '" is not bold');
      var h = g.getBoundingClientRect().height, ok = [49, 76, 103, 130, 157].some(function (w) { return Math.abs(h - w) <= 3; });
      if (!ok) bad.push('Box "' + (t ? t.textContent.trim() : '?') + '" is ' + Math.round(h) + 'px high; standard heights are 49, 76 or 103px (1, 2 or 3 rows)');
    });
    // basemap: no Basemap box in the filter band, a Map / Satellite pill on every map
    var bm = document.getElementById('basemapGroup'); if (bm && vis(bm)) bad.push('A Basemap box is still showing in the filter band');
    Array.prototype.forEach.call(document.querySelectorAll('.leaflet-container'), function (m) {
      if (!vis(m) || m.getBoundingClientRect().width < 240) return;
      if (!m.querySelector('.bm-sat, .dd-sat, button[data-m="sat"]')) bad.push('Map ' + label(m) + ' has no Map / Satellite pill');
    });
    return bad;
  }
  var badge = document.createElement('div'), panel = document.createElement('div');
  badge.style.cssText = 'position:fixed; right:10px; bottom:10px; z-index:99999; font:600 11px -apple-system,Segoe UI,Arial,sans-serif; padding:4px 9px; border-radius:12px; cursor:pointer; box-shadow:0 1px 4px rgba(0,0,0,.3); user-select:none;';
  panel.style.cssText = 'position:fixed; right:10px; bottom:38px; z-index:99999; max-width:460px; max-height:50vh; overflow:auto; background:#fff; color:#1b2430; border:1px solid #c5ccd6; border-radius:8px; padding:8px 12px; font:12px -apple-system,Segoe UI,Arial,sans-serif; box-shadow:0 4px 14px rgba(0,0,0,.25); display:none;';
  function paint() {
    var bad = run();
    badge.textContent = bad.length ? 'UI: ' + bad.length + ' to check' : 'UI OK'; badge.style.background = bad.length ? '#fdf0d3' : '#e5f3ec'; badge.style.color = bad.length ? '#8a5a00' : '#1f7a4d'; badge.style.border = '1px solid ' + (bad.length ? '#e8cf8f' : '#b9dcc9');
    panel.innerHTML = '<div style="font-weight:700; margin-bottom:4px">UI standard check (administrators only)</div>' + (bad.length ? '<ul style="margin:0; padding-left:18px">' + bad.map(function (b) { return '<li>' + b.replace(/&/g, '&amp;').replace(/</g, '&lt;') + '</li>'; }).join('') + '</ul>' : 'Everything on this page matches the standard.');
  }
  badge.addEventListener('click', function () { paint(); panel.style.display = panel.style.display === 'none' ? 'block' : 'none'; });
  function start() { document.body.appendChild(panel); document.body.appendChild(badge); paint(); setTimeout(paint, 1500); setTimeout(paint, 5000); }
  if (document.readyState === 'complete') start(); else window.addEventListener('load', start);
})();
