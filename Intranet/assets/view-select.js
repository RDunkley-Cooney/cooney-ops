// Standard View control: a "Map" box with a View dropdown (Both / Map Only / Table Only), as on the Combined Report.
// The page's own Both / Map Only / Table Only buttons stay in the page, hidden, and the dropdown drives them, so each report's code is untouched.
(function () {
  var seg = document.getElementById('viewSeg');
  var ps = document.getElementById('pingsViewSeg');   // the GPS pings popup on the Driver and Truck reports: a plain dropdown, no Map box
  if (ps && !document.getElementById('dsPingsView')) {
    var pb = Array.prototype.slice.call(ps.querySelectorAll('button[data-view]'));
    var pv = document.createElement('select'); pv.id = 'dsPingsView'; pv.className = 'month-select'; pv.title = 'View'; pv.style.cssText = 'width:auto; max-width:none; height:24px; font-size:11px;';
    pv.innerHTML = pb.map(function (b) { return '<option value="' + b.getAttribute('data-view') + '">' + b.textContent.trim() + '</option>'; }).join('');
    var psync = function () { var a = ps.querySelector('button.active'); if (a) pv.value = a.getAttribute('data-view'); }; psync();
    pv.addEventListener('change', function () { var b = ps.querySelector('button[data-view="' + pv.value + '"]'); if (b) b.click(); });
    var pm = new MutationObserver(psync); pb.forEach(function (b) { pm.observe(b, { attributes: true, attributeFilter: ['class'] }); });
    ps.style.display = 'none'; ps.parentNode.insertBefore(pv, ps);
  }
  if (!seg || document.getElementById('viewSelect') || document.getElementById('dsView')) return;
  var btns = Array.prototype.slice.call(seg.querySelectorAll('button[data-view]'));
  if (!btns.length) return;
  var sel = document.createElement('select'); sel.id = 'dsView'; sel.className = 'month-select'; sel.style.cssText = 'width:auto; max-width:none;';
  sel.innerHTML = btns.map(function (b) { return '<option value="' + b.getAttribute('data-view') + '">' + b.textContent.trim() + '</option>'; }).join('');
  function sync() { var a = seg.querySelector('button.active'); if (a) sel.value = a.getAttribute('data-view'); }
  sync();
  sel.addEventListener('change', function () { var b = seg.querySelector('button[data-view="' + sel.value + '"]'); if (b) b.click(); });
  var mo = new MutationObserver(sync); btns.forEach(function (b) { mo.observe(b, { attributes: true, attributeFilter: ['class'] }); });
  var mrow = seg.closest('.mrow'), grp = seg.closest('.control-group');
  if (mrow) {                       // already inside a Map box: swap the buttons for the dropdown
    seg.style.display = 'none'; mrow.appendChild(sel); return;
  }
  var row = seg.closest('.control-group-row');
  if (!grp || !row) { seg.parentNode.insertBefore(sel, seg); seg.style.display = 'none'; return; }
  var label = grp.querySelector(':scope > .control-group-label');
  if (label) label.textContent = 'Map';
  grp.classList.add('mbox');
  row.className = 'mrow'; row.innerHTML = '<span class="control-group-label">View</span>';
  row.appendChild(sel); seg.style.display = 'none'; row.appendChild(seg);
})();
