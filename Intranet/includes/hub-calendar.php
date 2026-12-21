<?php
/**
 * Driver days-off calendar for the left column of the hub pages and Home.
 * A small month calendar: click a day to pick it, choose a driver and a reason, add notes, Add.
 * Days with entries are marked; the list under the calendar shows the picked day (or the whole month). Data: days-off/api.php (dbo.DriverDayOff).
 * Shown only to people who can open Payroll.
 */
function hub_calendar(): void
{
    if (!function_exists('user_can_access_page') || !user_can_see_calendar()) return;
    static $n = 0; $n++; if ($n > 1) return;
    ?>
    <style>
    .dcal{background:#fff; border:1px solid var(--line,#e4e0d6); border-radius:8px; padding:12px; margin-top:14px; font-size:12.5px; line-height:1.35; font-weight:400; width:100%; max-width:none; box-sizing:border-box; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; text-align:left;}
    .dcal *{box-sizing:border-box; font-family:inherit;}
    .home-left .dcal,.hub-left .dcal{margin-top:0;}
    .dcal h3{margin:0; font-size:13px; color:var(--navy,#12233d);}
    .dcal-head{display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:8px;}
    .dcal-head h3{flex:0 1 auto; min-width:0; margin:0; white-space:nowrap; font-size:14px;} .dcal-head > span{display:flex; flex-wrap:nowrap; gap:4px; flex:0 0 auto; white-space:nowrap; margin-left:auto;}
    .dcal-head button{white-space:nowrap; height:22px; padding:0 6px; border:1px solid var(--navy,#12233d); border-radius:5px; background:var(--navy,#12233d); color:#fff; cursor:pointer; font:inherit; font-size:11px; font-weight:600;}
    .dcal-head button:disabled{background:#f6f8fb; border-color:#c9d1de; color:#9aa5bb; cursor:default;}
    .dcal-nav{display:flex; align-items:center; justify-content:space-between; margin-bottom:6px; font-weight:600; color:var(--navy,#12233d);}
    .dcal-nav button{background:none; border:1px solid var(--line,#e4e0d6); border-radius:4px; cursor:pointer; padding:1px 8px; font-size:13px; color:inherit;}
    .dcal-grid{display:grid; grid-template-columns:repeat(7,1fr); gap:2px; text-align:center;}
    .dcal-grid .dh{font-size:10px; color:#7a869c; padding:2px 0;}
    .dcal-grid .dd{padding:4px 0; border-radius:4px; cursor:pointer; position:relative; border:1px solid transparent; background:none; font:inherit; color:inherit;}
    .dcal-grid .dd:hover{background:#eef2f8;}
    .dcal-grid .dd.today{border-color:var(--navy,#12233d);}
    .dcal-grid .dd.sel{background:var(--navy,#12233d); color:#fff;}
    .dcal-grid .dd.has::after{content:''; position:absolute; left:50%; bottom:1px; width:5px; height:5px; margin-left:-2.5px; border-radius:50%; background:#c9762c;}
    .dcal-open{margin-top:10px; width:100%; height:28px; border:1px dashed #c9d1de; border-radius:5px; background:#f6f8fb; color:var(--navy,#12233d); cursor:pointer; font:inherit; font-weight:600;} .dcal-open:hover{background:#eef2f8;}
    .dcal-form[hidden]{display:none;}
    .dcal-hint{font-size:10.5px; color:#7a869c;} .dcal-form input.picking{border-color:var(--navy,#12233d); box-shadow:0 0 0 2px #cfdcf3;}
    .dcal-grid .dd.pk:not(.sel){background:#dbe7fb;} .dcal-grid .dd.pk.run:not(.sel){background:#c9dcf8;}
    .dcal-btns{display:flex; gap:6px; margin-top:10px;} .dcal-btns .dcal-open{margin-top:0; flex:1 1 auto;} .dcal-btns .dcal-print{flex:0 0 auto; width:auto; padding:0 12px;}
    .dcal-form{display:grid; grid-template-columns:1fr 1fr; gap:6px; margin-top:10px;}
    .dcal-form .wide{grid-column:1 / -1;}
    .dcal-form select,.dcal-form input{width:100%; box-sizing:border-box; height:28px; font:inherit; font-size:12px; padding:2px 6px; border:1px solid #c9d1de; border-radius:5px; background:#fff;}
    .dcal-form label{font-size:10px; color:#7a869c; display:block; margin-bottom:1px;}
    .dcal-form button{height:30px; border:0; border-radius:5px; background:var(--navy,#12233d); color:#fff; cursor:pointer; font:inherit; font-weight:600;}
    .dcal-msg{min-height:16px; margin-top:4px; font-size:11.5px;} .dcal-msg.err{color:#b23a2e;} .dcal-msg.ok{color:#2c7a4b;}
    .dcal-list{margin-top:8px; max-height:190px; min-height:90px; overflow:auto; border-top:1px solid #eceff4;}
    .dcal-list .it{display:flex; gap:6px; align-items:flex-start; padding:5px 0; border-bottom:1px solid #eceff4;}
    .dcal-list .it .w{flex:1; min-width:0;} .dcal-list .it small{color:#5b6472; display:block; overflow-wrap:anywhere;}
    .dcal-grid .dd.run:not(.sel){background:#fbeedd;}
    .dcal-list .it .rng{display:block; color:#5b6472; font-size:11.5px;} .dcal-list .it .cnt{display:inline-block; margin-left:4px; padding:0 6px; border-radius:9px; background:#fbeedd; color:#8a4a12; font-weight:600; font-size:10.5px;}
    .dcal-list .it b.tp{cursor:help;} .dcal-list .it .nt{color:#3f4a5e;} .dcal-list .it button.ed{color:#5b6472; font-size:13px;} .dcal-list .it button.ed:hover{color:var(--navy,#12233d);}
    .dcal-list .it button{background:none; border:0; color:#b23a2e; cursor:pointer; font-size:14px; line-height:1;}
    </style>
    <div class="dcal" id="dcal">
        <div class="dcal-head"><h3>Driver days off</h3><span><button type="button" id="dcPast" title="Show or hide days that are already over">Past days</button> <button type="button" id="dcAll" title="Show everyone off this month (already showing when greyed out)">Full month</button></span></div>
        <div class="dcal-nav"><button type="button" id="dcPrev" aria-label="Previous month">&lsaquo;</button><span id="dcTitle"></span><button type="button" id="dcNext" aria-label="Next month">&rsaquo;</button></div>
        <div class="dcal-grid" id="dcGrid"></div>
        <div class="dcal-btns"><button type="button" class="dcal-open" id="dcOpen" aria-expanded="false">+ Add day off</button><button type="button" class="dcal-open dcal-print" id="dcPrint" title="Print this month">Print month</button></div>
        <div class="dcal-form" id="dcForm" hidden>
            <div class="wide dcal-hint">Click a day on the calendar for the first day, then click the last day for Through.</div>
            <div class="wide"><label for="dcDriver">Driver</label><select id="dcDriver"><option value="">Choose a driver</option></select></div>
            <div><label for="dcDate">Date</label><input type="date" id="dcDate"></div>
            <div><label for="dcThru">Through (optional)</label><input type="date" id="dcThru"></div>
            <div class="wide"><label for="dcReason">Reason</label><select id="dcReason"><option value="">Choose a reason</option></select></div>
            <div class="wide"><label for="dcNotes">Notes</label><input type="text" id="dcNotes" maxlength="200"></div>
            <div class="wide"><button type="button" id="dcAdd">Save day off</button></div>
        </div>
        <div class="dcal-msg" id="dcMsg"></div>
        <div class="dcal-list" id="dcList"></div>
    </div>
    <script>
    (function(){
      var API = <?= json_encode(BASE_URL . '/days-off/api.php') ?>;
      var $ = function(i){ return document.getElementById(i); };
      var cur = new Date(); cur.setDate(1);
      var data = { entries: [], drivers: [], reasons: [] }, sel = '', loaded = false, showPast = false;   // the list hides leave that is already over unless asked
      var pickMode = 'date';
      function markPick(){ $('dcDate').classList.toggle('picking', !$('dcForm').hidden && pickMode === 'date'); $('dcThru').classList.toggle('picking', !$('dcForm').hidden && pickMode === 'thru'); }
      function pad(n){ return (n < 10 ? '0' : '') + n; }
      function ymd(d){ return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
      function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
      function msg(t, cls){ var m = $('dcMsg'); m.textContent = t || ''; m.className = 'dcal-msg ' + (cls || ''); }
      function load(){
        var q = cur.getFullYear() + '-' + pad(cur.getMonth() + 1);
        fetch(API + '?month=' + q, { credentials: 'same-origin' }).then(function(r){ return r.json(); }).then(function(j){
          if (!j.success) { msg(j.error || 'Could not load', 'err'); return; }
          data.entries = j.entries;
          if (!loaded) {
            loaded = true; data.drivers = j.drivers; data.reasons = j.reasons;
            $('dcDriver').innerHTML = '<option value="">Choose a driver</option>' + j.drivers.map(function(d){ return '<option value="' + esc(d.n) + '" data-emp="' + esc(d.e) + '">' + esc(d.n) + '</option>'; }).join('');
            $('dcReason').innerHTML = '<option value="">' + (j.reasons.length ? 'Choose a reason' : 'No reasons set up yet') + '</option>' + j.reasons.map(function(r){ return '<option value="' + esc(r.code) + '">' + esc(r.code + (r.descr ? ' - ' + r.descr : '')) + '</option>'; }).join('');
          }
          draw();
        }).catch(function(){ msg('Could not load', 'err'); });
      }
      function draw(){
        var y = cur.getFullYear(), m = cur.getMonth(), first = new Date(y, m, 1).getDay(), days = new Date(y, m + 1, 0).getDate(), today = ymd(new Date());
        $('dcAll').disabled = !sel; $('dcAll').textContent = 'Full month';
        $('dcTitle').textContent = cur.toLocaleString('en-CA', { month: 'long', year: 'numeric' });
        var has = {}; data.entries.forEach(function(e){ has[e.date] = (has[e.date] || 0) + 1; });
        var pickRange = null; if (!$('dcForm').hidden && $('dcDate').value) { var pa = $('dcDate').value, pb = $('dcThru').value || pa; pickRange = pb < pa ? [pb, pa] : [pa, pb]; }
        var runDay = {}; (function(){ var by = {}; data.entries.forEach(function(e){ (by[e.driver + '|' + e.reason] = by[e.driver + '|' + e.reason] || []).push(e.date); });
          Object.keys(by).forEach(function(k){ var ds = by[k].sort(); ds.forEach(function(d, ix){ var pv = ds[ix - 1], nx = ds[ix + 1]; if ((pv && Math.round((new Date(d) - new Date(pv)) / 86400000) <= 3) || (nx && Math.round((new Date(nx) - new Date(d)) / 86400000) <= 3)) runDay[d] = 1; }); }); })();
        var h = ['S','M','T','W','T','F','S'].map(function(x){ return '<div class="dh">' + x + '</div>'; }).join('');
        for (var i = 0; i < first; i++) h += '<div></div>';
        for (var d = 1; d <= days; d++) {
          var k = y + '-' + pad(m + 1) + '-' + pad(d);
          h += '<button type="button" class="dd' + (k === today ? ' today' : '') + (k === sel ? ' sel' : '') + (has[k] ? ' has' : '') + (runDay[k] ? ' run' : '') + (pickRange && k >= pickRange[0] && k <= pickRange[1] ? ' pk' : '') + '" data-d="' + k + '" title="' + (has[k] ? has[k] + ' off' : '') + '">' + d + '</button>';
        }
        $('dcGrid').innerHTML = h;
        // runs: the same driver and reason on consecutive days (a weekend between two working days does not break a run) show as one line
        function dt(k){ var p = k.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
        function nextDay(a, b){ var da = dt(a), db = dt(b), n = Math.round((db - da) / 86400000); if (n <= 1) return n === 1;
          if (n > 3) return false; for (var x = 1; x < n; x++) { var w = new Date(da.getFullYear(), da.getMonth(), da.getDate() + x).getDay(); if (w !== 0 && w !== 6) return false; } return true; }
        var sorted = data.entries.slice().sort(function(a, b){ return a.driver < b.driver ? -1 : a.driver > b.driver ? 1 : a.reason < b.reason ? -1 : a.reason > b.reason ? 1 : a.date < b.date ? -1 : a.date > b.date ? 1 : 0; });
        var runs = []; sorted.forEach(function(e){ var r = runs[runs.length - 1];
          function aud(r, e){ if (e.enteredAt && (!r.ea || e.enteredAt < r.ea)) { r.ea = e.enteredAt; r.eb = e.enteredBy; } if (e.modAt && (!r.ma || e.modAt > r.ma)) { r.ma = e.modAt; r.mb = e.modBy; } }
          if (r && r.driver === e.driver && r.reason === e.reason && nextDay(r.to, e.date)) { r.to = e.date; r.ids.push(e.id); if (!r.notes && e.notes) r.notes = e.notes; aud(r, e); }
          else { var nr = { driver: e.driver, emp: e.emp, reason: e.reason, from: e.date, to: e.date, ids: [e.id], notes: e.notes || '' }; aud(nr, e); runs.push(nr); } });
        data.runs = runs.slice();
        runs = runs.filter(function(r){ return !sel || (r.from <= sel && sel <= r.to); });
        var nPast = 0; if (!sel && !showPast) runs = runs.filter(function(r){ if (r.to < today) { nPast++; return false; } return true; });   // picking a day always shows it
        $('dcPast').textContent = showPast ? 'Hide past' : 'Past days' + (nPast ? ' (' + nPast + ')' : ''); $('dcPast').disabled = !!sel;
        runs.sort(function(a, b){ return a.from < b.from ? -1 : a.from > b.from ? 1 : a.driver < b.driver ? -1 : 1; });
        data.view = runs;
        var thisYear = new Date().getFullYear();
        function fdt(t){ if (!t) return ''; var d = new Date(t.replace(' ', 'T')); if (isNaN(d)) return t; var y = d.getFullYear() !== thisYear ? ', ' + d.getFullYear() : '';
          return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }).replace(/^(\w{3}),? /, '$1, ') + y + ', ' + d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }); }
        function fd(k){ var d = dt(k); return d.toLocaleDateString('en-CA', { weekday: 'short', month: 'short', day: 'numeric' }).replace('.', '').replace(/(\w{3}),? (\w{3}) /, '$1, $2 '); }
        $('dcList').innerHTML = runs.length ? runs.map(function(r, ix){
          var multi = r.from !== r.to, yr = dt(r.to).getFullYear() !== thisYear ? ', ' + dt(r.to).getFullYear() : '';
          var tip = (r.eb || r.ea ? 'Entered' + (r.eb ? ' by ' + r.eb : '') + (r.ea ? ', ' + fdt(r.ea) : '') : '') + (r.ma ? '\nEdited' + (r.mb ? ' by ' + r.mb : '') + ', ' + fdt(r.ma) : '');
          return '<div class="it"><div class="w"><b' + (tip ? ' class="tp" title="' + esc(tip) + '"' : '') + '>' + esc(r.driver) + '</b> &middot; ' + esc(r.reason) + '<span class="rng">' + esc(fd(r.from)) + (multi ? ' &ndash; ' + esc(fd(r.to)) : '') + esc(yr) + (multi ? ' <span class="cnt">' + r.ids.length + ' days</span>' : '') + (r.notes ? ' <span class="nt">&middot; ' + esc(r.notes) + '</span>' : '') + '</span></div><button type="button" class="ed" data-edit="' + ix + '" title="Edit">&#9998;</button><button type="button" data-del="' + r.ids.join(',') + '" title="Remove' + (multi ? ' all ' + r.ids.length + ' days' : '') + '">&times;</button></div>';
        }).join('') : '<div class="it"><small>' + (sel ? 'Nobody off on ' + esc(sel) + '.' : (nPast ? 'Nothing coming up. ' + nPast + ' past ' + (nPast === 1 ? 'entry is' : 'entries are') + ' hidden.' : 'No days off this month.')) + '</small></div>';
      }
      $('dcGrid').addEventListener('click', function(ev){
        var b = ev.target.closest('.dd'); if (!b) return; var k = b.dataset.d;
        if (!$('dcForm').hidden) {   // the add / edit form is open: the click fills Date, then Through
          var dd = $('dcDate').value;
          if (pickMode === 'thru' && dd && k !== dd) { if (k < dd) { $('dcThru').value = dd; $('dcDate').value = k; } else $('dcThru').value = k; pickMode = 'date'; }
          else { $('dcDate').value = k; $('dcThru').value = ''; pickMode = 'thru'; }
          markPick(); draw(); return;
        }
        sel = (sel === k) ? '' : k; if (sel) $('dcDate').value = sel; draw();
      });
      $('dcAll').addEventListener('click', function(){ sel = ''; draw(); });
      $('dcPast').addEventListener('click', function(){ showPast = !showPast; draw(); });
      $('dcPrev').addEventListener('click', function(){ cur.setMonth(cur.getMonth() - 1); sel = ''; load(); });
      $('dcNext').addEventListener('click', function(){ cur.setMonth(cur.getMonth() + 1); sel = ''; load(); });
      var editIds = null;
      function setEditing(r){
        var f = $('dcForm'), o = $('dcOpen'), add = $('dcAdd');
        if (r) {
          editIds = r.ids.slice(); f.hidden = false; o.textContent = 'Cancel'; o.setAttribute('aria-expanded', 'true'); add.textContent = 'Update leave';
          var dr = $('dcDriver'); if (!Array.prototype.some.call(dr.options, function(x){ return x.value === r.driver; })) dr.insertAdjacentHTML('beforeend', '<option value="' + esc(r.driver) + '" data-emp="' + esc(r.emp || '') + '">' + esc(r.driver) + '</option>');
          dr.value = r.driver; dr.disabled = true; $('dcDate').value = r.from; $('dcThru').value = r.from === r.to ? '' : r.to; $('dcReason').value = r.reason; $('dcNotes').value = r.notes || '';
          f.scrollIntoView({ block: 'nearest' }); pickMode = 'date'; markPick(); draw();
        } else { editIds = null; $('dcDriver').disabled = false; add.textContent = 'Save day off'; }
      }
      $('dcList').addEventListener('click', function(ev){
        var e = ev.target.closest('[data-edit]'); if (e) { var r = (data.view || [])[+e.dataset.edit]; if (r) { msg('', ''); setEditing(r); } return; }
      }, true);
      $('dcList').addEventListener('click', function(ev){
        var b = ev.target.closest('[data-del]'); if (!b) return;
        var ids = String(b.dataset.del).split(',').map(Number); if (!confirm(ids.length > 1 ? 'Remove all ' + ids.length + ' days of this leave?' : 'Remove this day off?')) return;
        (function next(){ var id = ids.shift(); if (id === undefined) { msg('Removed', 'ok'); load(); return; } post({ action: 'delete', id: id }, next); })();
      });
      function post(body, ok){
        fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
          .then(function(r){ return r.json(); }).then(function(j){ if (j.success) ok(j); else msg(j.error || 'Could not save', 'err'); })
          .catch(function(){ msg('Could not save', 'err'); });
      }
      $('dcAdd').addEventListener('click', function(){
        if (editIds) {
          var d0 = $('dcDate').value;
          post({ action: 'update', ids: editIds, date: d0, through: $('dcThru').value, reason: $('dcReason').value, notes: $('dcNotes').value }, function(j){
            var bits = []; if (j.changed) bits.push(j.changed + ' updated'); if (j.added) bits.push(j.added + ' added'); if (j.removed) bits.push(j.removed + ' removed'); if (j.skipped) bits.push(j.skipped + ' already entered');
            msg(bits.length ? 'Leave updated: ' + bits.join(', ') : 'No changes', 'ok');
            setEditing(null); $('dcNotes').value = ''; $('dcThru').value = ''; $('dcForm').hidden = true; $('dcOpen').textContent = '+ Add day off'; $('dcOpen').setAttribute('aria-expanded', 'false');
            if (d0) { var p = d0.split('-'); cur = new Date(+p[0], +p[1] - 1, 1); } load();
          });
          return;
        }
        var o = $('dcDriver').selectedOptions[0];
        post({ action: 'add', driver: $('dcDriver').value, emp: o ? (o.dataset.emp || '') : '', date: $('dcDate').value, through: $('dcThru').value, reason: $('dcReason').value, notes: $('dcNotes').value }, function(j){
          msg(j.added + ' day' + (j.added === 1 ? '' : 's') + ' added' + (j.skipped ? ', ' + j.skipped + ' already entered' : ''), 'ok');
          $('dcNotes').value = ''; $('dcThru').value = '';
          var d = $('dcDate').value; if (d) { var p = d.split('-'); cur = new Date(+p[0], +p[1] - 1, 1); sel = d; }
          $('dcForm').hidden = true; $('dcOpen').textContent = '+ Add day off'; $('dcOpen').setAttribute('aria-expanded', 'false');
          load();
        });
      });
      $('dcDate').addEventListener('focus', function(){ pickMode = 'date'; markPick(); });
      $('dcThru').addEventListener('focus', function(){ pickMode = 'thru'; markPick(); });
      ['dcDate', 'dcThru'].forEach(function(id){ $(id).addEventListener('change', function(){ draw(); }); });
      $('dcOpen').addEventListener('click', function(){
        var f = $('dcForm'), show = f.hidden; f.hidden = !show; this.textContent = show ? 'Cancel' : '+ Add day off'; this.setAttribute('aria-expanded', show ? 'true' : 'false');
        if (!show) { setEditing(null); $('dcNotes').value = ''; $('dcThru').value = ''; }
        pickMode = 'date'; if (show) { if (sel) $('dcDate').value = sel; $('dcDriver').focus(); }
        markPick(); draw();
      });
      $('dcPrint').addEventListener('click', function(){
        var y = cur.getFullYear(), m = cur.getMonth(), days = new Date(y, m + 1, 0).getDate(), first = new Date(y, m, 1).getDay();
        var title = cur.toLocaleString('en-CA', { month: 'long', year: 'numeric' });
        var byDay = {}; data.entries.forEach(function(e){ (byDay[e.date] = byDay[e.date] || []).push(e); });
        Object.keys(byDay).forEach(function(k){ byDay[k].sort(function(a, b){ return a.driver < b.driver ? -1 : 1; }); });
        var cells = '', n = 0, MAXN = 9;
        for (var i = 0; i < first; i++) { cells += '<td class="x"></td>'; n++; }
        for (var d = 1; d <= days; d++) {
          var k = y + '-' + pad(m + 1) + '-' + pad(d), es = byDay[k] || [], w = (first + d - 1) % 7;
          cells += '<td class="' + (w === 0 || w === 6 ? 'we' : '') + '"><div class="dn">' + d + (es.length ? '<span class="ct">' + es.length + ' off</span>' : '') + '</div>'
            + es.slice(0, MAXN).map(function(e){ return '<div class="nm">' + esc(e.driver) + ' <i>' + esc(e.reason) + '</i></div>'; }).join('')
            + (es.length > MAXN ? '<div class="nm more">+ ' + (es.length - MAXN) + ' more (see list)</div>' : '') + '</td>';
          n++; if (n % 7 === 0 && d < days) cells += '</tr><tr>';
        }
        while (n % 7 !== 0) { cells += '<td class="x"></td>'; n++; }
        var fd = function(k){ var p = k.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString('en-CA', { weekday: 'short', month: 'short', day: 'numeric' }).replace('.', ''); };
        var runs = (data.runs || []).slice().sort(function(a, b){ return a.driver < b.driver ? -1 : a.driver > b.driver ? 1 : a.from < b.from ? -1 : 1; });
        var list = runs.map(function(r){ return '<tr><td>' + esc(r.driver) + '</td><td>' + esc(fd(r.from)) + (r.from !== r.to ? ' &ndash; ' + esc(fd(r.to)) : '') + '</td><td class="r">' + r.ids.length + '</td><td>' + esc(r.reason) + '</td><td>' + esc(r.notes) + '</td><td>' + esc((r.eb || '') + (r.ea ? ' ' + r.ea.slice(0, 16).replace('T', ' ') : '')) + '</td></tr>'; }).join('');
        var html = '<!doctype html><html><head><meta charset="utf-8"><title>Driver days off - ' + esc(title) + '</title><style>'
          + '@page{size:landscape; margin:10mm} body{font:11px/1.3 Arial,Helvetica,sans-serif; color:#111; margin:0} h1{font-size:16px; margin:0 0 6px} .sub{color:#555; margin-bottom:8px}'
          + 'table.cal{width:100%; border-collapse:collapse; table-layout:fixed} table.cal th{background:#e9eef6; border:1px solid #999; padding:3px; font-size:10px; text-transform:uppercase}'
          + 'table.cal td{border:1px solid #999; vertical-align:top; height:23mm; padding:2px 3px; overflow:hidden} td.we{background:#f6f6f6} td.x{background:#fafafa}'
          + '.dn{font-weight:700; font-size:11px} .ct{float:right; font-weight:400; font-size:9px; color:#8a4a12} .nm{font-size:8.5px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis} .nm i{color:#666; font-style:normal} .nm.more{color:#8a4a12}'
          + 'h2{font-size:13px; margin:14px 0 4px; page-break-before:always} table.lv{width:100%; border-collapse:collapse} table.lv th,table.lv td{border-bottom:1px solid #ccc; padding:3px 6px; text-align:left} table.lv th{background:#e9eef6} td.r,th.r{text-align:right}'
          + '</style></head><body><h1>Driver days off &mdash; ' + esc(title) + '</h1><div class="sub">Printed ' + esc(new Date().toLocaleDateString('en-CA', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })) + '</div>'
          + '<table class="cal"><thead><tr>' + ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'].map(function(x){ return '<th>' + x + '</th>'; }).join('') + '</tr></thead><tbody><tr>' + cells + '</tr></tbody></table>'
          + '<h2>Leaves in ' + esc(title) + '</h2>' + (list ? '<table class="lv"><thead><tr><th>Driver</th><th>Dates</th><th class="r">Days</th><th>Reason</th><th>Notes</th><th>Entered</th></tr></thead><tbody>' + list + '</tbody></table>' : '<div>No days off this month.</div>')
          + '</body></html>';
        var f = document.createElement('iframe'); f.style.cssText = 'position:fixed; right:0; bottom:0; width:0; height:0; border:0;'; document.body.appendChild(f);
        var doc = f.contentWindow.document; doc.open(); doc.write(html); doc.close();
        setTimeout(function(){ try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) {} setTimeout(function(){ if (f.parentNode) f.parentNode.removeChild(f); }, 1500); }, 250);
      });
      // the card never runs past the bottom of the window: the list is as tall as the space left under it, then scrolls
      function fit(){ var l = $('dcList'); if (!l) return; l.style.maxHeight = 'none'; var top = l.getBoundingClientRect().top; l.style.maxHeight = Math.max(120, window.innerHeight - top - 16) + 'px'; }
      window.addEventListener('resize', fit); var _draw = draw; draw = function(){ _draw(); fit(); };
      new MutationObserver(fit).observe($('dcForm'), { attributes: true, attributeFilter: ['hidden'] }); $('dcOpen').addEventListener('click', function(){ setTimeout(fit, 0); });
      $('dcDate').value = ymd(new Date());
      load();
    })();
    </script>
    <?php
}
