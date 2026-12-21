<?php /* Tick-list (multi-select) dropdown shared by the Telematics reports -- same look and working as the Driver Log lists.
   Usage: <div id="x" class="msel-host"></div>, then TMS.init('x', 'Driver', onChange); TMS.setOptions('x', [{v,t}], keepArray). */ ?>
<style>
  .msel-host{width:100%; min-width:150px;}
  details.mdd{position:relative;} details.mdd summary{cursor:pointer; list-style:none; width:100%; box-sizing:border-box; background:#fff; color:#1b2430; border:1px solid #33507a; border-radius:6px; padding:5px 22px 5px 8px; font:11.5px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; position:relative;}
  details.mdd summary::-webkit-details-marker{display:none;} details.mdd summary:after{content:'\25BE'; position:absolute; right:7px; top:5px;}
  .mddl{position:absolute; z-index:2000; top:100%; left:0; margin-top:2px; min-width:100%; max-height:300px; overflow:auto; background:#fff; border:1px solid #cdd3dc; border-radius:6px; box-shadow:0 4px 14px rgba(0,0,0,.18); padding:4px 0;}
  .mddl label{display:flex; align-items:center; gap:7px; padding:4px 12px; color:#1b2430; font:12px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; white-space:nowrap; cursor:pointer;} .mddl label:hover{background:#f0f4fa;}
  .mddl .mdd-q{width:calc(100% - 16px); margin:2px 8px 4px; box-sizing:border-box; border:1px solid #cdd3dc; border-radius:5px; padding:4px 8px; font:12px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}
</style>
<script>
window.TMS = (function () {
  var reg = {};
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  // One driver format everywhere: "Last, First (ID)"
  function driverLabel(name, id){
    name = (name || '').trim(); id = (id || '').trim();
    var n = name;
    if(n && n.indexOf(',') < 0){ var p = n.split(/\s+/); if(p.length > 1){ var last = p.pop(); n = last + ', ' + p.join(' '); } }
    if(!n) n = id;
    return id && n !== id ? n + ' (' + id + ')' : n;
  }
  function driverOpts(rows){
    return rows.map(function (d) { return { v: d.DriverIDAlpha, t: driverLabel(d.DriverName, d.DriverIDAlpha) }; })
      .sort(function (a, b) { return a.t.toLowerCase() < b.t.toLowerCase() ? -1 : a.t.toLowerCase() > b.t.toLowerCase() ? 1 : 0; });
  }
  function plainOpts(vals){ return vals.map(function (v) { return { v: String(v), t: String(v) }; }); }
  function summary(r){
    var names = r.opts.filter(function (o) { return r.sel.indexOf(o.v) >= 0; }).map(function (o) { return o.t; });
    return r.label + ': ' + (!r.sel.length ? 'All' : (r.sel.length <= 2 ? names.join(', ') : r.sel.length + ' selected'));
  }
  function render(r){
    r.sum.textContent = summary(r);
    r.sum.title = r.sel.length ? r.opts.filter(function (o) { return r.sel.indexOf(o.v) >= 0; }).map(function (o) { return o.t; }).join('; ') : '';
    var h = r.opts.length > 10 ? '<input type="text" class="mdd-q" placeholder="Search&hellip;" autocomplete="off">' : '';
    h += r.opts.map(function (o) {
      return '<label data-s="' + esc(o.t.toLowerCase()) + '"><input type="checkbox" value="' + esc(o.v) + '"' + (r.sel.indexOf(o.v) >= 0 ? ' checked' : '') + '> ' + esc(o.t) + '</label>';
    }).join('');
    r.list.innerHTML = h || '<label style="color:#6b7686">Nothing to pick</label>';
  }
  function closeAll(except){ Object.keys(reg).forEach(function (k) { if (reg[k].det !== except) reg[k].det.open = false; }); }
  function init(id, label, onChange){
    var host = document.getElementById(id);
    host.innerHTML = '<details class="mdd"><summary></summary><div class="mddl"></div></details>';
    var r = reg[id] = { id: id, label: label, opts: [], sel: [], dirty: false, onChange: onChange, det: host.firstChild, sum: host.querySelector('summary'), list: host.querySelector('.mddl') };
    r.list.addEventListener('change', function (e) {
      if(e.target.type !== 'checkbox') return;
      r.sel = [].slice.call(r.list.querySelectorAll('input[type=checkbox]:checked')).map(function (c) { return c.value; });
      r.dirty = true; r.sum.textContent = summary(r);
    });
    r.list.addEventListener('input', function (e) {
      if(!e.target.classList.contains('mdd-q')) return;
      var q = e.target.value.toLowerCase();
      [].forEach.call(r.list.querySelectorAll('label[data-s]'), function (l) { l.style.display = l.dataset.s.indexOf(q) >= 0 ? '' : 'none'; });
    });
    r.det.addEventListener('toggle', function () {
      if(r.det.open){ closeAll(r.det); return; }
      if(r.dirty){ r.dirty = false; if(r.onChange) r.onChange(r.sel.slice()); }
    });
    render(r);
    return r;
  }
  document.addEventListener('click', function (e) { if(!e.target.closest('details.mdd')) closeAll(null); });
  return {
    esc: esc, driverLabel: driverLabel, driverOpts: driverOpts, plainOpts: plainOpts,
    init: init,
    // New options; keeps only the ticked values that still exist. Returns the kept values.
    setOptions: function (id, opts, keep) {
      var r = reg[id]; r.opts = opts;
      var have = {}; opts.forEach(function (o) { have[o.v] = 1; });
      r.sel = (keep || r.sel).filter(function (v) { return have[v]; });
      render(r); return r.sel.slice();
    },
    set: function (id, arr) { var r = reg[id]; r.sel = arr.slice(); r.dirty = false; render(r); },
    get: function (id) { return reg[id].sel.slice(); },
    // "a|b|c" or ALL, as the APIs expect
    val: function (id) { var s = reg[id].sel; return s.length ? s.join('|') : 'ALL'; },
    arr: function (v) { return (!v || v === 'ALL') ? [] : String(v).split('|'); }
  };
})();
</script>
