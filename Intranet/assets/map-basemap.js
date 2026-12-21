// Map / Satellite switch on every Leaflet map, the same pill at the bottom left of the map as on Driver Day.
// Loaded by includes/theme.php straight after Leaflet on every page that uses it, so each map created afterwards gets one.
//   - A map that already carries its own switch on the map (Driver Day, Driver Log) is left alone.
//   - On a page whose filter band has Map / Satellite buttons (data-basemap), the pill presses those buttons and mirrors their state.
//   - Anywhere else the pill swaps the map's tile layer itself (OpenStreetMap or whatever the page uses, and Esri imagery).
(function () {
  if (window.__bmLoaded) return; window.__bmLoaded = true;
  // This script runs first in the page head, before Leaflet is loaded (some pages load Leaflet later from their own script), so
  // wait for window.L to be assigned and hook the map class at that moment, before any page code creates a map.
  if (window.L && window.L.Map) { install(); return; }
  var held;
  try {
    Object.defineProperty(window, 'L', { configurable: true, enumerable: true, get: function () { return held; },
      set: function (v) { held = v; try { Object.defineProperty(window, 'L', { value: v, writable: true, configurable: true, enumerable: true }); } catch (e) {} if (v && v.Map) install(); } });
  } catch (e) {}
  function install() {
  var st = document.createElement('style');
  st.textContent = '.bm-sat{margin-bottom:6px !important; margin-left:12px !important; display:flex; background:#fff; border:1px solid var(--line,#d9e0e6); border-radius:6px; overflow:hidden; box-shadow:0 1px 4px rgba(0,0,0,.25);}' +
    '.bm-sat button{font:inherit; font-size:12px; line-height:1.3; border:0; background:#fff; padding:4px 11px; cursor:pointer; color:var(--ink,#17212b); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}' +
    '.bm-sat button + button{border-left:1px solid var(--line,#d9e0e6);} .bm-sat button.on{background:var(--accent,#2b5b84); color:#fff;}';
  document.head.appendChild(st);
  function panelBtn(kind) { return document.querySelector('button[data-basemap="' + kind + '"]'); }
  L.Map.addInitHook(function () {
    var map = this; map._bmBase = null; map._bmBusy = false;
    map.on('layeradd', function (e) { if (!map._bmBusy && e.layer instanceof L.TileLayer && e.layer !== map._bmSat) map._bmBase = e.layer; });
    setTimeout(function () { attach(map); }, 350);
  });
  function attach(map) {
    var box = map.getContainer(); if (!box || map._bmDone || box.hasAttribute('data-nobm')) return;
    if (box.querySelector('.dd-sat, .bm-sat, button[data-m="sat"]')) return;
    if (box.offsetWidth && box.offsetWidth < 240) return;
    map._bmDone = true;
    var ps = panelBtn('satellite'), pm = panelBtn('map') || panelBtn('street') || panelBtn('osm');
    var ctl = L.control({ position: 'bottomleft' }), el;
    ctl.onAdd = function () {
      el = L.DomUtil.create('div', 'bm-sat'); el.innerHTML = '<button type="button" class="on" data-k="map">Map</button><button type="button" data-k="sat">Satellite</button>';
      L.DomEvent.disableClickPropagation(el);
      el.addEventListener('click', function (e) {
        var b = e.target.closest('button'); if (!b) return; var sat = b.getAttribute('data-k') === 'sat';
        if (ps && pm) { (sat ? ps : pm).click(); }
        else {
          map._bmBusy = true;
          if (sat) { if (!map._bmSat) map._bmSat = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { attribution: 'Tiles &copy; Esri', maxZoom: 19 }); if (map._bmBase) map.removeLayer(map._bmBase); map._bmSat.addTo(map); map._bmSat.bringToBack(); }
          else { if (map._bmSat) map.removeLayer(map._bmSat); if (map._bmBase) { map._bmBase.addTo(map); map._bmBase.bringToBack(); } }
          map._bmBusy = false;
        }
        show(sat);
      });
      return el;
    };
    function show(sat) { if (!el) return; Array.prototype.forEach.call(el.children, function (x) { x.classList.toggle('on', (x.getAttribute('data-k') === 'sat') === sat); }); }
    ctl.addTo(map);
    if (ps && pm) {   // follow the filter band's own buttons (they also change when the page restores a saved choice)
      var sync = function () { show(/active|on|selected/.test(ps.className) && !/active|on|selected/.test(pm.className)); };
      sync(); try { new MutationObserver(sync).observe(ps.parentNode, { attributes: true, subtree: true, attributeFilter: ['class'] }); } catch (e) {}
    }
  }
  }
})();
