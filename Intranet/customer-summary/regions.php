<?php
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-summary');
require_page_access('cs-regions');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Regions — Origin - Destination Summary</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<style>
  :root{
    --navy:#12233d; --navy2:#1c3457; --paper:#f6f4ee; --ink:#1b2430; --muted:#6b7686;
    --amber:#e8964a; --amber2:#c9762c; --line:#dedad0; --red:#c1443f; --green:#3f8f5f;
  }
  *{box-sizing:border-box;}
  body{margin:0; background:var(--paper); color:var(--ink); font-family:'Helvetica Neue',Arial,sans-serif;}
  /* Same topbar used across Import/Gate/Telematics Reports (includes/header.php) - a plain
     div (not a <header> element) so it doesn't pick up the report header{} rules below. */
  .topbar{
    background:#17212B; color:#fff; padding:10.5px 24px;
    display:flex; align-items:baseline; gap:16px;
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  }
  .topbar-home{ color:#fff; text-decoration:none; font-weight:600; letter-spacing:.01em; }
  .topbar .breadcrumb{ color:#C7D2DB; font-size:13px; }
  .topbar .breadcrumb a{ color:#C7D2DB; text-decoration:none; }
  .topbar .breadcrumb a:hover{ text-decoration:underline; }
  header{
    padding:18px 24px; background:var(--navy); color:#f2ede1;
    display:flex; align-items:center; gap:16px; border-bottom:3px solid var(--amber);
  }
  header a{color:#c8cfdb; text-decoration:none; font-size:13px;}
  header a:hover{color:#fff;}
  header h1{margin:0; font-size:17px; font-weight:600; font-family:'Iowan Old Style','Georgia',serif;}
  .wrap{max-width:1200px; margin:0 auto; padding:24px;}

  #map{height:420px; border-radius:10px; border:1px solid var(--line); margin-bottom:20px; transition:height .15s;}
  #map.map-only{height:calc(100vh - 230px); min-height:420px;}
  .top-fixed{position:sticky; top:0; background:var(--paper); z-index:20; padding-top:1px; margin-top:-1px;}
  .region-label{white-space:nowrap;}
  .ops-legend{
    background:#fff; border:1px solid var(--line); border-radius:8px; padding:10px 12px;
    font-family:'Helvetica Neue',Arial,sans-serif; box-shadow:0 2px 8px rgba(18,35,61,.15);
    max-width:210px;
  }
  .ops-legend-title{font-size:11px; font-weight:700; color:var(--navy); line-height:1.3; margin-bottom:6px;}
  .ops-legend-row{display:flex; align-items:center; gap:6px; font-size:10.5px; color:var(--ink); margin:2px 0;}
  .ops-legend-swatch{display:inline-block; width:10px; height:10px; border-radius:2px; flex-shrink:0;}

  .summary{display:flex; gap:5px; margin-bottom:10px; flex-wrap:nowrap;}
  .summary .stat{
    background:#fff; border:1px solid var(--line); border-radius:6px; padding:6px 7px;
    flex:1 1 0; min-width:0; cursor:pointer; transition:border-color .15s, transform .15s;
  }
  .summary .stat:hover{border-color:var(--amber); transform:translateY(-1px);}
  .summary .stat.active{border-color:var(--navy); border-width:2px; padding:5px 6px;}
  .summary .stat .swatch{display:inline-block; width:5px; height:5px; border-radius:50%; margin-right:4px; flex-shrink:0;}
  .summary .stat .n{
    font-size:12px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style','Georgia',serif;
    display:flex; align-items:center; white-space:nowrap;
  }
  .summary .stat .l{font-size:8px; color:var(--muted); margin-top:1px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}

  .toolbar{display:flex; align-items:center; gap:10px; margin-bottom:14px; flex-wrap:wrap;}
  .toolbar input{
    flex:1; min-width:200px; padding:8px 12px; border:1px solid var(--line); border-radius:7px;
    font-size:13px; font-family:inherit;
  }
  .toolbar button{
    background:var(--navy2); color:#d8dee8; border:1px solid #33507a; border-radius:6px;
    padding:8px 14px; font-size:12.5px; cursor:pointer; font-family:inherit; font-weight:600;
  }
  .toolbar button:hover{background:#243f66;}
  .toolbar select#viewSelect, .toolbar select#shadingSelect{
    padding:8px 12px; border:1px solid var(--line); border-radius:7px; font-size:13px;
    font-family:inherit; background:#fff; color:var(--ink); cursor:pointer;
  }

  .region-section{margin-bottom:22px;}
  .region-heading{
    display:flex; align-items:center; gap:10px; padding:10px 4px; font-size:14px; font-weight:700;
    color:var(--navy); font-family:'Iowan Old Style','Georgia',serif;
  }
  .region-heading .swatch{display:inline-block; width:11px; height:11px; border-radius:50%;}
  .region-heading .count{font-size:11.5px; font-weight:400; color:var(--muted); font-family:'Helvetica Neue',Arial,sans-serif;}

  table{width:100%; border-collapse:collapse; background:#fff; border:1px solid var(--line); border-radius:10px; overflow:hidden;}
  th{
    text-align:left; padding:10px 14px; background:var(--navy); color:#e8e4d8; font-size:11px;
    text-transform:uppercase; letter-spacing:.04em; font-weight:600;
  }
  th.num, td.num{text-align:right;}
  th[data-sort]{cursor:pointer; user-select:none; white-space:nowrap;}
  th[data-sort]:hover{color:#fff;}
  th[data-sort] .arrow{display:inline-block; margin-left:3px; color:var(--amber); font-size:9px;}
  td{padding:10px 14px; border-top:1px solid var(--line); font-size:13px; vertical-align:top;}
  tr.city-row{cursor:pointer;}
  tr.city-row:hover td{background:#faf8f2;}
  tr.city-row td:first-child{display:flex; align-items:center; gap:6px;}
  .caret{display:inline-block; width:12px; color:var(--muted); transition:transform .12s; flex-shrink:0;}
  .caret.open{transform:rotate(90deg);}
  tr.customers-row td{background:#faf8f2; border-top:none; padding:0 14px 14px 34px;}
  table.customer-table{
    width:auto; min-width:720px; max-width:100%; margin-top:6px; border:1px solid var(--line);
    border-radius:8px; box-shadow:none;
  }
  table.customer-table th{
    background:#eee9db; color:var(--navy); font-size:10px; padding:6px 12px;
  }
  table.customer-table td{padding:6px 12px; font-size:12px; border-top:1px solid var(--line);}
  table.customer-table td.cust-id{color:var(--muted); font-size:10.5px;}
  .not-geocoded{color:var(--amber2); font-size:10.5px; font-style:italic;}
  .region-swatch{display:inline-block; width:8px; height:8px; border-radius:50%; margin-right:5px; flex-shrink:0;}
  .override-note{display:block; font-size:9.5px; color:var(--amber2); font-style:italic; margin-top:2px;}
  .region-cell{display:flex; align-items:center; gap:2px;}
  .region-select{
    font-family:inherit; font-size:11.5px; padding:3px 6px; border-radius:6px;
    border:1px solid var(--line); background:#fff; color:var(--ink); max-width:150px;
  }
  .region-select.overridden{border-color:var(--amber2); background:#fdf6ec; font-weight:600;}
  .empty-state{
    text-align:center; padding:60px 20px; color:var(--muted); background:#fff;
    border:1px solid var(--line); border-radius:10px;
  }
  .empty-state .big{font-size:32px; margin-bottom:10px;}
  .loading{text-align:center; padding:60px; color:var(--muted); font-size:13px;}
</style>
</head>
<body>
  <div class="topbar">
    <a class="topbar-home" href="../">Intranet</a>
    <nav class="breadcrumb"><a href="./">Customer Summary</a> &rsaquo; Regions</nav>
  </div>
  <div class="wrap">
    <div id="loading" class="loading">Loading&hellip;</div>
    <div id="content" style="display:none;">
      <div class="top-fixed">
        <div id="map"></div>
        <div class="summary" id="summaryTiles"></div>
        <div class="toolbar">
          <input type="text" id="searchInput" placeholder="Filter by city or customer&hellip;">
          <select id="shadingSelect">
            <option value="dots">Shading: Dots</option>
            <option value="boundaries">Shading: Boundaries</option>
          </select>
          <select id="viewSelect">
            <option value="both">Map &amp; Table</option>
            <option value="map">Map Only</option>
            <option value="table">Table Only</option>
          </select>
        </div>
      </div>
      <div id="tableContainer"></div>
    </div>
  </div>

<script>
// ---- Minimal shared query-building logic, matching index.html/lanes.html/failures.html, so
// precise positions can be looked up from the same shared geocode cache. ----
const CA_POSTAL_RE = /^[A-Za-z]\d[A-Za-z]\s?\d[A-Za-z]\d$/;
const US_ZIP_RE = /^\d{5}(-\d{4})?$/;
function fixOLZeroTypo(p) {
  const compact = p.replace(/\s/g, '');
  if (compact.length === 6) {
    const chars = compact.split('');
    [1, 4].forEach(idx => { if (chars[idx] === 'O') chars[idx] = '0'; });
    return chars[0] + chars[1] + chars[2] + ' ' + chars[3] + chars[4] + chars[5];
  }
  return p;
}
function cleanPostal(raw) {
  const p = String(raw || '').trim();
  if (CA_POSTAL_RE.test(p)) return { postal: p.toUpperCase(), country: 'CA' };
  const fixed = fixOLZeroTypo(p);
  if (CA_POSTAL_RE.test(fixed)) return { postal: fixed.toUpperCase(), country: 'CA' };
  if (US_ZIP_RE.test(p)) return { postal: p, country: 'US' };
  return { postal: null, country: null };
}
function buildGeocodeQuery(street, city, province, postal) {
  const { postal: postalClean, country } = cleanPostal(postal);
  const parts = [];
  if (street) parts.push(String(street).trim());
  parts.push(String(city).trim());
  if (province) parts.push(String(province).trim());
  if (postalClean) {
    parts.push(postalClean);
    parts.push(country === 'US' ? 'USA' : 'Canada');
  } else {
    parts.push('Canada');
  }
  return parts.filter(Boolean).join(', ');
}

// ---- Destination Region (Ontario operating regions, matching a trucking-operations reference
// map rather than Government of Ontario administrative boundaries) - same classification logic
// as lanes.html/failures.html, kept in sync by hand. ----
const DEST_REGIONS = ['Central Ontario', 'GTA', 'Eastern Ontario', 'Northern Ontario', 'Western Ontario', 'United States', 'Other'];
const REGION_COLORS = {
  'Central Ontario': '#e8964a', 'GTA': '#1f9e8c', 'Eastern Ontario': '#3f8f5f',
  'Northern Ontario': '#5f7fb8', 'Western Ontario': '#a85f9e',
  'United States': '#c1443f', 'Other': '#6b7686',
};
// Named-municipality lookup, keyed by city name (lowercase) - the authoritative source of
// classification wherever the destination city is on this list, matching an operational
// trucking-regions map rather than pure lat/lon. This deliberately puts some cities in a
// region that plain geography wouldn't (Hamilton/Niagara/Woodstock/London/Sarnia/Windsor are
// Western Ontario despite being close to or west of the GTA; Peterborough is Eastern Ontario
// even though it sits geographically closer to Central). A city not on this list falls back to
// the lat/lon bounding logic below.
const ONTARIO_CITY_REGION = {
  // GTA - City of Toronto, Peel, York, Durham, Halton
  'toronto':'GTA','north york':'GTA','scarborough':'GTA','etobicoke':'GTA','east york':'GTA','york':'GTA',
  'mississauga':'GTA','brampton':'GTA','caledon':'GTA',
  'vaughan':'GTA','markham':'GTA','richmond hill':'GTA','aurora':'GTA','newmarket':'GTA','king city':'GTA','king':'GTA',
  'whitchurch-stouffville':'GTA','stouffville':'GTA','east gwillimbury':'GTA','georgina':'GTA',
  'pickering':'GTA','ajax':'GTA','whitby':'GTA','oshawa':'GTA','clarington':'GTA','bowmanville':'GTA','courtice':'GTA',
  'newcastle':'GTA','uxbridge':'GTA','scugog':'GTA','port perry':'GTA','brock':'GTA','beaverton':'GTA',
  'oakville':'GTA','burlington':'GTA','milton':'GTA','halton hills':'GTA','georgetown':'GTA','acton':'GTA',
  'orangeville':'GTA',
  // Eastern Ontario - Peterborough, Kawartha Lakes, Northumberland, Hastings, Belleville, PEC,
  // Lennox & Addington, Frontenac, Kingston, Leeds & Grenville, Lanark, Renfrew, Ottawa,
  // Prescott-Russell, SDG
  'peterborough':'Eastern Ontario','lakefield':'Eastern Ontario','havelock':'Eastern Ontario','apsley':'Eastern Ontario',
  'kawartha lakes':'Eastern Ontario','fenelon falls':'Eastern Ontario','bobcaygeon':'Eastern Ontario',
  'cobourg':'Eastern Ontario','port hope':'Eastern Ontario','colborne':'Eastern Ontario','brighton':'Eastern Ontario',
  'campbellford':'Eastern Ontario','warkworth':'Eastern Ontario',
  'belleville':'Eastern Ontario','trenton':'Eastern Ontario','quinte west':'Eastern Ontario','tweed':'Eastern Ontario',
  'madoc':'Eastern Ontario','marmora':'Eastern Ontario','bancroft':'Eastern Ontario',
  'picton':'Eastern Ontario','prince edward county':'Eastern Ontario',
  'napanee':'Eastern Ontario','deseronto':'Eastern Ontario','bath':'Eastern Ontario',
  'kingston':'Eastern Ontario','gananoque':'Eastern Ontario',
  'brockville':'Eastern Ontario','prescott':'Eastern Ontario','smiths falls':'Eastern Ontario','merrickville':'Eastern Ontario',
  'perth':'Eastern Ontario','carleton place':'Eastern Ontario','almonte':'Eastern Ontario',
  'arnprior':'Eastern Ontario','renfrew':'Eastern Ontario','pembroke':'Eastern Ontario','petawawa':'Eastern Ontario',
  'deep river':'Eastern Ontario','barrys bay':'Eastern Ontario','chalk river':'Eastern Ontario',
  'ottawa':'Eastern Ontario','kanata':'Eastern Ontario','orleans':'Eastern Ontario','nepean':'Eastern Ontario',
  'gloucester':'Eastern Ontario','stittsville':'Eastern Ontario','manotick':'Eastern Ontario','barrhaven':'Eastern Ontario',
  'cornwall':'Eastern Ontario','alexandria':'Eastern Ontario','hawkesbury':'Eastern Ontario','rockland':'Eastern Ontario',
  'casselman':'Eastern Ontario','winchester':'Eastern Ontario','morrisburg':'Eastern Ontario','iroquois':'Eastern Ontario',
  // Central Ontario - Simcoe County, Barrie, Orillia, Muskoka, Haliburton
  'barrie':'Central Ontario','orillia':'Central Ontario','midland':'Central Ontario','penetanguishene':'Central Ontario',
  'collingwood':'Central Ontario','wasaga beach':'Central Ontario','stayner':'Central Ontario','elmvale':'Central Ontario',
  'lindsay':'Central Ontario',
  'alliston':'Central Ontario','angus':'Central Ontario','bradford':'Central Ontario','innisfil':'Central Ontario',
  'new tecumseth':'Central Ontario','bradford west gwillimbury':'Central Ontario',
  'springwater':'Central Ontario','essa':'Central Ontario','clearview':'Central Ontario','oro-medonte':'Central Ontario',
  'ramara':'Central Ontario','severn':'Central Ontario','tay':'Central Ontario','tiny':'Central Ontario',
  'adjala-tosorontio':'Central Ontario',
  'huntsville':'Central Ontario','bracebridge':'Central Ontario','gravenhurst':'Central Ontario','port carling':'Central Ontario',
  'bala':'Central Ontario','baysville':'Central Ontario','dorset':'Central Ontario','muskoka':'Central Ontario',
  'muskoka lakes':'Central Ontario','georgian bay':'Central Ontario','lake of bays':'Central Ontario',
  'haliburton':'Central Ontario','minden':'Central Ontario','carnarvon':'Central Ontario','minden hills':'Central Ontario',
  'dysart et al':'Central Ontario','highlands east':'Central Ontario','algonquin highlands':'Central Ontario',
  // Western Ontario - Hamilton, Niagara, Brant, Waterloo, Wellington, Dufferin, Haldimand,
  // Norfolk, Oxford, Perth, Middlesex, London, Elgin, Chatham-Kent, Lambton, Essex, Huron,
  // Grey, Bruce
  'hamilton':'Western Ontario','stoney creek':'Western Ontario','ancaster':'Western Ontario','dundas':'Western Ontario',
  'waterdown':'Western Ontario','flamborough':'Western Ontario',
  'niagara falls':'Western Ontario','st catharines':'Western Ontario','st. catharines':'Western Ontario','welland':'Western Ontario',
  'fort erie':'Western Ontario','niagara-on-the-lake':'Western Ontario','thorold':'Western Ontario','grimsby':'Western Ontario',
  'lincoln':'Western Ontario','pelham':'Western Ontario','west lincoln':'Western Ontario','port colborne':'Western Ontario',
  'wainfleet':'Western Ontario',
  'brantford':'Western Ontario','paris':'Western Ontario','brant':'Western Ontario','burford':'Western Ontario',
  'cambridge':'Western Ontario','kitchener':'Western Ontario','waterloo':'Western Ontario','elmira':'Western Ontario',
  'new hamburg':'Western Ontario',
  'guelph':'Western Ontario','fergus':'Western Ontario','elora':'Western Ontario','centre wellington':'Western Ontario',
  'erin':'Western Ontario','rockwood':'Western Ontario',
  'shelburne':'Western Ontario','grand valley':'Western Ontario',
  'hagersville':'Western Ontario','caledonia':'Western Ontario','dunnville':'Western Ontario',
  'simcoe':'Western Ontario','delhi':'Western Ontario','port dover':'Western Ontario','tillsonburg':'Western Ontario',
  'woodstock':'Western Ontario','ingersoll':'Western Ontario','tavistock':'Western Ontario',
  'stratford':'Western Ontario','st marys':'Western Ontario','st. marys':'Western Ontario','mitchell':'Western Ontario',
  'listowel':'Western Ontario','milverton':'Western Ontario',
  'london':'Western Ontario','st thomas':'Western Ontario','st. thomas':'Western Ontario','strathroy':'Western Ontario',
  'dorchester':'Western Ontario','lucan':'Western Ontario','aylmer':'Western Ontario',
  'chatham':'Western Ontario','chatham-kent':'Western Ontario','wallaceburg':'Western Ontario','tilbury':'Western Ontario',
  'blenheim':'Western Ontario','ridgetown':'Western Ontario',
  'sarnia':'Western Ontario','petrolia':'Western Ontario','corunna':'Western Ontario','point edward':'Western Ontario',
  'forest':'Western Ontario',
  'windsor':'Western Ontario','tecumseh':'Western Ontario','lasalle':'Western Ontario','amherstburg':'Western Ontario',
  'leamington':'Western Ontario','kingsville':'Western Ontario','essex':'Western Ontario','belle river':'Western Ontario',
  'goderich':'Western Ontario','clinton':'Western Ontario','seaforth':'Western Ontario','wingham':'Western Ontario',
  'exeter':'Western Ontario',
  'owen sound':'Western Ontario','hanover':'Western Ontario','wiarton':'Western Ontario','southampton':'Western Ontario',
  'kincardine':'Western Ontario','port elgin':'Western Ontario','saugeen shores':'Western Ontario','walkerton':'Western Ontario',
  'durham':'Western Ontario','meaford':'Western Ontario','thornbury':'Western Ontario','markdale':'Western Ontario',
  'mount forest':'Western Ontario','arthur':'Western Ontario','harriston':'Western Ontario','palmerston':'Western Ontario',
  'minto':'Western Ontario',
  // Northern Ontario - Algoma, Cochrane, Manitoulin, Nipissing, Parry Sound, Sudbury,
  // Timiskaming, Thunder Bay, Kenora, Rainy River
  'sudbury':'Northern Ontario','greater sudbury':'Northern Ontario','north bay':'Northern Ontario',
  'sault ste marie':'Northern Ontario','sault ste. marie':'Northern Ontario',
  'timmins':'Northern Ontario','thunder bay':'Northern Ontario','kenora':'Northern Ontario','dryden':'Northern Ontario',
  'elliot lake':'Northern Ontario','espanola':'Northern Ontario','manitoulin':'Northern Ontario','gore bay':'Northern Ontario',
  'little current':'Northern Ontario',
  'parry sound':'Northern Ontario','sturgeon falls':'Northern Ontario','mattawa':'Northern Ontario',
  'temiskaming shores':'Northern Ontario','new liskeard':'Northern Ontario','kirkland lake':'Northern Ontario',
  'cochrane':'Northern Ontario','moosonee':'Northern Ontario','hearst':'Northern Ontario','kapuskasing':'Northern Ontario',
  'chapleau':'Northern Ontario',
  'wawa':'Northern Ontario','marathon':'Northern Ontario','terrace bay':'Northern Ontario','nipigon':'Northern Ontario',
  'red lake':'Northern Ontario','sioux lookout':'Northern Ontario','fort frances':'Northern Ontario',
  'rainy river':'Northern Ontario','atikokan':'Northern Ontario',
  'blind river':'Northern Ontario','iron bridge':'Northern Ontario','thessalon':'Northern Ontario',
};
// country comes from cleanPostal(postal).country - 'US' vs 'CA' is decided by postal/zip code
// format, which is far more reliable than a lat/lon bounding box (US destinations near the
// border easily fall inside the same lat/lon range used for southern/eastern Ontario).
function classifyDestRegion(city, lat, lon, country){
  if (country === 'US') return 'United States';
  const named = ONTARIO_CITY_REGION[String(city || '').trim().toLowerCase()];
  if (named) return named;
  // Fallback for any city not in the named-municipality list above, using rough geography.
  if (lat == null || lon == null) return 'Other';
  if (lat < 41.5 || lat > 57 || lon < -95.5 || lon > -74) return 'Other';
  if (lat >= 45.6) return 'Northern Ontario';
  if (lat >= 43.2 && lat <= 44.1 && lon >= -80.05 && lon <= -78.9) return 'GTA';
  if (lon >= -78.3) return 'Eastern Ontario';
  if (lat >= 44.0) return 'Central Ontario';
  return 'Western Ontario';
}

function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function fmtNum(n){ return Math.round(n).toLocaleString('en-US'); }
function fmtMoney(n){ return '$' + Math.round(n).toLocaleString('en-US'); }

let currentFilter = new Set(); // empty = "All Destinations"; clicking multiple tiles selects multiple regions at once

const map = L.map('map', {zoomControl:false}).setView([44.5, -79.5], 6);
L.control.zoom({ position: 'bottomright' }).addTo(map);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
  subdomains:'abc', attribution:'&copy; OpenStreetMap contributors', maxZoom:18,
}).addTo(map);

// Two ways of shading the region backdrop, switchable from the "Shading" control below -
// doesn't touch classifyDestRegion() or DEST_REGIONS at all, purely how the backdrop looks.
// "Dots" (default): light circles giving a rough orientation sense only, not precise
// boundaries. "Boundaries": rectangles that exactly match the lat/lon thresholds
// classifyDestRegion() actually uses (in the style of an operating-regions reference map),
// so a dot's shaded zone always agrees with which region it was actually classified into.
const REGION_SHADING = [
  { name: 'Central Ontario', lat: 44.2, lon: -79.3, radiusKm: 130, color: '#e8964a' },
  { name: 'GTA', lat: 43.75, lon: -79.4, radiusKm: 42, color: '#1f9e8c' },
  { name: 'Eastern Ontario', lat: 45.1, lon: -75.8, radiusKm: 140, color: '#3f8f5f' },
  { name: 'Northern Ontario', lat: 48.5, lon: -83.5, radiusKm: 320, color: '#5f7fb8' },
  { name: 'Western Ontario', lat: 42.9, lon: -81.5, radiusKm: 100, color: '#a85f9e' },
];
const dotShadingLayer = L.layerGroup().addTo(map);
// Rebuilds the shading circles - when a specific region is selected (currentFilter), that
// region's circle+label stays fully visible and every other region fades down to a faint
// outline instead of disappearing entirely, so the selected region is highlighted without
// losing the rest of the map's geographic context.
function renderDotShading(){
  dotShadingLayer.clearLayers();
  REGION_SHADING.forEach(region => {
    const selected = currentFilter.size === 0 || currentFilter.has(region.name);
    L.circle([region.lat, region.lon], {
      radius: region.radiusKm * 1000, color: region.color, weight: 1, opacity: selected ? 0.35 : 0.1,
      fillColor: region.color, fillOpacity: selected ? 0.08 : 0.02, interactive: false,
    }).addTo(dotShadingLayer);
    L.marker([region.lat, region.lon], {
      icon: L.divIcon({
        className: 'region-label',
        html: `<div style="color:${esc(region.color)}; font-weight:700; font-size:11px; opacity:${selected ? 1 : 0.35}; text-shadow:0 0 3px #fff, 0 0 3px #fff, 0 0 3px #fff;">${esc(region.name)}</div>`,
        iconSize: [140, 16], iconAnchor: [70, 8],
      }),
      interactive: false,
    }).addTo(dotShadingLayer);
  });
}
renderDotShading();

// "Boundaries" style, built to the look of a trucking-operations reference map (hand-traced
// polygons roughly following the real county/regional-municipality outlines, not government
// administrative boundaries) - colors match a typical ops map (GTA blue, Eastern green,
// Central yellow, Western orange, Northern purple). This is purely visual; it does not feed
// classifyDestRegion() - the ONTARIO_CITY_REGION lookup above and its lat/lon fallback are the
// actual source of truth for which region a dot belongs to, same as with the Dots style.
const OPS_MAP_COLORS = {
  'GTA': '#2d6cdf', 'Eastern Ontario': '#3f9142', 'Central Ontario': '#e8c93a',
  'Western Ontario': '#e2791f', 'Northern Ontario': '#7a4fb0',
};
// All five polygons trace the real Great Lakes / St. Lawrence / Ottawa River / Georgian Bay /
// Hudson-James Bay shoreline wherever a region borders water, instead of cutting straight lines
// across open water; only short inland county-border stretches (no coastline to follow there,
// e.g. Halton/Wellington, York/Simcoe, Kawartha Lakes/Haliburton) are approximated as straight
// segments. These are still hand-traced approximations, not real GIS boundary shapefiles.
const REGION_POLYGONS = [
  { name: 'Northern Ontario', label: [50.5, -85.5], points: [
    [45.30,-79.85],  // Central/Northern border (Muskoka/Parry Sound) - shared with Central
    [45.55,-80.35],[45.90,-80.65],[45.95,-81.30],[46.00,-81.90],  // Georgian Bay: Pointe au Baril / French River / Killarney / North Channel
    [46.20,-83.40],[46.50,-84.35],  // Blind River / Thessalon / Sault Ste. Marie (St. Marys River)
    [46.95,-84.85],[47.60,-84.90],[47.98,-84.80],  // Lake Superior north shore: Batchawana / Montreal River / Wawa
    [48.35,-85.85],[48.75,-86.35],[48.80,-87.10],  // Pukaskwa / Marathon / Terrace Bay
    [48.98,-87.85],[48.42,-89.25],[48.02,-89.60],  // Nipigon / Thunder Bay / Pigeon River (US border)
    [48.60,-93.40],  // Fort Frances (US border along the Rainy River), instead of one straight diagonal
    [49.35,-95.15],  // Lake of the Woods / Northwest Angle - Ontario/Manitoba border starts here
    [56.85,-95.15],  // north along the Manitoba border to Hudson Bay
    [56.00,-92.50],[55.80,-88.50],  // Hudson Bay coast
    [56.02,-87.64],  // Fort Severn (Ontario's northernmost community, on Hudson Bay)
    [55.80,-85.50],[55.20,-83.00],  // Hudson Bay coast continuing east
    [54.90,-82.20],  // Cape Henrietta Maria (Ontario's northernmost point, where Hudson Bay meets James Bay)
    [53.50,-81.80],[52.28,-81.64],  // James Bay west coast: Attawapiskat / Kashechewan-Fort Albany
    [51.30,-80.65],  // Moosonee / Moose Factory (south end of James Bay)
    [51.10,-79.80],  // Ontario/Quebec border starts here, at the true border longitude (~-79.5 to -80)
    [49.50,-79.60],[47.50,-79.50],  // Ontario/Quebec border south (height of land) to the Eastern/Northern corner
    [46.30,-77.30],[46.15,-77.55],[45.55,-78.00],[45.05,-78.40],  // Eastern Ontario border, traced exactly - shared points, no overlap
    [45.30,-79.00],[45.35,-79.60],[45.30,-79.85],  // Central Ontario border (Haliburton/Muskoka), also traced exactly - shared points
  ]},
  { name: 'Eastern Ontario', label: [45.35, -76.3], points: [
    [43.92,-78.58],  // Clarington/Northumberland border at Lake Ontario - shared with GTA
    [43.96,-78.30],[43.96,-78.16],  // Port Hope / Cobourg (Lake Ontario shore)
    // Presqu'ile / Quinte West / Prince Edward County / Kingston - hand-traced by the user
    // directly on a map, replacing several earlier attempts at this stretch. Used exactly as
    // given, in order.
    [44.02047,-77.86285],[43.94735,-77.72278],[43.99677,-77.61841],[43.88008,-77.48932],
    [43.91966,-77.35199],[43.80480,-77.18170],[43.92164,-76.83563],[44.06193,-76.85760],
    [44.10337,-76.62964],[44.11125,-76.39069],[44.23339,-76.15723],  // Kingston (blue dot)
    [44.33,-76.17],[44.60,-75.68],[44.71,-75.35],  // Gananoque (red dot) / Brockville / Prescott (St. Lawrence River shore)
    [44.90,-75.16],[45.02,-74.73],  // Morrisburg / Cornwall
    [45.15,-74.48],  // ON/QC border east of Cornwall (South Glengarry) - stays on the Ontario side
    [45.58,-74.61],  // Hawkesbury (Ottawa River, ON/QC border) - was mistakenly plotted inside Quebec before
    [45.55,-75.30],[45.42,-75.69],  // Rockland / Ottawa (Ottawa River south shore)
    [45.55,-76.05],[45.75,-76.65],  // Arnprior / Renfrew
    [46.15,-77.55],  // bulges NW of Deep River/Chalk River so the whole upper-Ottawa-Valley corridor
                      // (Pembroke/Petawawa/Chalk River/Deep River) sits inside Eastern's shading
    [45.55,-78.00],  // curves back down toward the Haliburton corner - no back-and-forth spike
    [45.05,-78.40],[44.60,-78.45],  // Haliburton/Hastings border with Central, pushed east of Lindsay
    [44.20,-78.85],  // GTA/Central/Eastern triple point (Durham/Kawartha Lakes corner)
    [43.92,-78.58],
  ]},
  { name: 'Central Ontario', label: [44.75, -79.6], points: [
    [43.92,-80.10],  // GTA/Central/Western triple point, just west of Orangeville - shared with GTA and Western
    [44.00,-79.90],[44.10,-79.60],[44.20,-79.30],[44.38,-79.05],  // GTA border (Caledon-Adjala to Brock)
    [44.20,-78.85],  // GTA/Central/Eastern triple point, shared with GTA and Eastern
    [44.60,-78.45],[45.05,-78.40],  // Kawartha Lakes/Haliburton border with Eastern - includes Lindsay in Central
    [45.30,-79.00],[45.35,-79.60],[45.30,-79.85],  // Haliburton/Muskoka border with Northern
    [45.15,-79.80],[44.87,-79.80],[44.80,-79.72],  // Georgian Bay shore: Go Home Bay / Honey Harbour / Port Severn
    [44.77,-79.93],[44.52,-80.02],[44.50,-80.22],  // Penetanguishene-Midland / Wasaga Beach / Collingwood
    [44.53,-80.33],  // Blue Mountains (Western/Central border on the Georgian Bay shore)
    [44.35,-80.20],  // Grey/Simcoe inland border
    [44.08,-80.25],  // Shelburne area, border pushed west to close the Orangeville-area gap
    [43.92,-80.10],
  ]},
  { name: 'Western Ontario', label: [43.3, -81.6], points: [
    [43.32,-79.80],  // Halton/Hamilton border at Lake Ontario (Burlington Bay) - shared with GTA
    [43.20,-79.55],[43.16,-79.24],[43.25,-79.07],  // Grimsby / St. Catharines / Niagara-on-the-Lake
    [43.10,-79.05],[42.90,-78.94],  // Niagara Falls / Fort Erie (Niagara River mouth)
    [42.89,-79.25],[42.85,-79.65],[42.80,-80.20],  // Port Colborne / Dunnville / Port Dover (Lake Erie north shore)
    [42.65,-80.81],[42.66,-81.22],[42.44,-81.60],  // Port Burwell / Port Stanley / Rondeau
    [42.26,-81.91],[42.09,-82.44],[41.78,-82.52],  // Erieau / Wheatley / Point Pelee tip
    [42.03,-82.60],[42.10,-83.10],[42.30,-83.05],  // Leamington / Amherstburg / Windsor (Detroit River)
    [42.35,-82.85],[42.47,-82.47],[42.60,-82.50],  // LaSalle / Mitchell's Bay / Walpole Island (Lake St. Clair)
    [42.75,-82.45],[42.98,-82.40],  // Courtright / Sarnia (St. Clair River into Lake Huron)
    [43.31,-81.76],[43.56,-81.69],[43.74,-81.71],  // Grand Bend / Bayfield / Goderich (Lake Huron shore)
    [44.18,-81.63],[44.49,-81.37],[44.74,-81.14],  // Kincardine / Southampton / Wiarton
    [44.99,-81.25],[45.25,-81.66],  // Lion's Head / Tobermory (tip of the Bruce Peninsula)
    [44.95,-80.95],[44.60,-80.40],[44.35,-80.20],  // Cape Croker / Owen Sound / Meaford (Georgian Bay shore)
    [44.08,-80.25],  // Shelburne area, shared with Central (matches Central's westward push)
    [43.92,-80.10],[43.75,-80.05],  // GTA/Central/Western triple point (west of Orangeville), then Halton/Wellington
    [43.32,-79.80],
  ]},
  { name: 'GTA', label: [43.775, -79.45], points: [
    [43.32,-79.80],  // Halton/Hamilton border at Lake Ontario (Burlington Bay) - shared with Western
    [43.75,-80.05],  // Halton/Wellington inland border
    [43.92,-80.10],  // GTA/Central/Western triple point, just west of Orangeville - now included in GTA
    [44.00,-79.90],[44.10,-79.60],[44.20,-79.30],[44.38,-79.05],  // Brock, GTA's north tip
    [44.20,-78.85],  // GTA/Central/Eastern triple point, shared with Central and Eastern
    [43.92,-78.58],  // Clarington/Northumberland border at Lake Ontario - shared with Eastern
    [43.89,-78.68],  // Bowmanville waterfront
    [43.86,-78.84],[43.855,-78.94],[43.835,-79.02],[43.805,-79.08],  // Oshawa / Whitby / Ajax / Pickering (Lake Ontario shore, hugging the coast)
    [43.71,-79.23],[43.63,-79.40],  // Scarborough Bluffs / Toronto waterfront
    [43.60,-79.48],[43.55,-79.58],[43.45,-79.67],  // Etobicoke (Humber Bay) / Mississauga (Port Credit) / Oakville
    [43.32,-79.80],
  ]},
];
const boundaryShadingLayer = L.layerGroup();
// Rebuilds the boundary polygons - same highlight/fade behavior as renderDotShading(): the
// selected region's polygon+label stays at full strength and every other region fades down to
// a faint outline instead of disappearing, so the selected region is highlighted without
// losing the rest of the map's context.
function renderBoundaryShading(){
  boundaryShadingLayer.clearLayers();
  REGION_POLYGONS.forEach(region => {
    const selected = currentFilter.size === 0 || currentFilter.has(region.name);
    const color = OPS_MAP_COLORS[region.name];
    L.polygon(region.points, {
      color:'#1b2430', weight:1, opacity: selected ? 0.55 : 0.15,
      fillColor: color, fillOpacity: selected ? 0.45 : 0.08, interactive:false,
    }).addTo(boundaryShadingLayer);
    L.marker(region.label, {
      icon: L.divIcon({
        className: 'region-label',
        html: `<div style="color:#1b2430; font-weight:700; font-size:11px; opacity:${selected ? 1 : 0.35}; text-shadow:0 0 3px #fff, 0 0 3px #fff, 0 0 3px #fff;">${region.name.toUpperCase()}</div>`,
        iconSize: [160, 16], iconAnchor: [80, 8],
      }),
      interactive: false,
    }).addTo(boundaryShadingLayer);
  });
}
renderBoundaryShading();
// Reference-map city labels - the named cities from the ops-map spec, shown as small dots plus
// a label (separate from the geocoded customer-destination dots drawn elsewhere on the map).
const OPS_MAP_CITIES = [
  ['Toronto',43.6532,-79.3832],['Mississauga',43.5890,-79.6441],['Brampton',43.7315,-79.7624],
  ['Vaughan',43.8372,-79.5083],['Hamilton',43.2557,-79.8711],['Burlington',43.3255,-79.7990],
  ['Barrie',44.3894,-79.6903],['Orillia',44.6084,-79.4194],['Peterborough',44.3091,-78.3197],
  ['Kingston',44.2312,-76.4860],['Belleville',44.1628,-77.3832],['Ottawa',45.4215,-75.6972],
  ['Woodstock',43.1301,-80.7472],['Brantford',43.1394,-80.2644],['London',42.9849,-81.2453],
  ['Sarnia',42.9748,-82.4066],['Windsor',42.3149,-83.0364],['Sudbury',46.4917,-80.9930],
  ['North Bay',46.3091,-79.4608],['Sault Ste. Marie',46.5136,-84.3358],['Timmins',48.4758,-81.3305],
  ['Thunder Bay',48.3809,-89.2477],['Kenora',49.7669,-94.4894],
];
const opsCityLabelsLayer = L.layerGroup();
OPS_MAP_CITIES.forEach(([name, lat, lon]) => {
  L.circleMarker([lat, lon], {
    radius:3, color:'#1b2430', weight:1, fillColor:'#fff', fillOpacity:1, interactive:false,
  }).addTo(opsCityLabelsLayer);
  L.marker([lat, lon], {
    icon: L.divIcon({
      className: 'region-label',
      html: `<div style="color:#1b2430; font-size:9.5px; font-weight:600; text-shadow:0 0 3px #fff, 0 0 3px #fff, 0 0 3px #fff; white-space:nowrap;">${esc(name)}</div>`,
      iconSize: [110, 12], iconAnchor: [-6, 6],
    }),
    interactive: false,
  }).addTo(opsCityLabelsLayer);
});

// Legend control shown only in Boundaries mode, matching the reference map's legend.
const opsLegend = L.control({ position: 'bottomright' });
opsLegend.onAdd = function(){
  const div = L.DomUtil.create('div', 'ops-legend');
  div.innerHTML = `
    <div class="ops-legend-title">Trucking Regions</div>
    ${Object.entries(OPS_MAP_COLORS).map(([name, color]) => `
      <div class="ops-legend-row"><span class="ops-legend-swatch" style="background:${color};"></span>${esc(name)}</div>
    `).join('')}
  `;
  return div;
};

function setShadingStyle(style){
  if (style === 'boundaries') {
    map.removeLayer(dotShadingLayer);
    boundaryShadingLayer.addTo(map);
    opsCityLabelsLayer.addTo(map);
    opsLegend.addTo(map);
  } else {
    map.removeLayer(boundaryShadingLayer);
    map.removeLayer(opsCityLabelsLayer);
    map.removeControl(opsLegend);
    dotShadingLayer.addTo(map);
  }
}

let allCities = []; // [{city, province, region, lat, lon, orders, weight, revenue, customers: Map<id,{id,name}>}]
let regionOverrides = {}; // Consignee ID -> manually-set region, from the Geocode Status page (or set right here)
let geoOverrides = {}; // geocode query -> manually-corrected {lat,lon}, for fixing a wrong geocode (e.g. LocationIQ plotting a border town on the wrong side)

// Recomputes one city's own bucket region from its customers' overrides, using the same
// "all overridden customers must agree" rule applied at load time - see load().
function recomputeCityRegion(c){
  const overriddenRegions = new Set([...c.customers.values()].filter(cust => cust.overridden).map(cust => cust.region));
  c.region = overriddenRegions.size === 1 ? [...overriddenRegions][0] : c.defaultRegion;
}

async function setRegionOverride(custId, region, autoRegion){
  const clear = region === autoRegion;
  try {
    await fetch('api/region-overrides.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: custId, region: clear ? '' : region }),
    });
    if (clear) delete regionOverrides[custId]; else regionOverrides[custId] = region;
    return true;
  } catch (err) {
    alert('Could not save that region change: ' + err.message);
    return false;
  }
}

// Manually corrects a bad geocode (e.g. LocationIQ plotting a border town on the wrong side
// of the river) - saved server-side so every report picks up the fix, keyed by the same
// query string used as the geocode cache key. Pass lat/lon as null to clear a correction and
// fall back to the geocoder's own result again.
async function setGeoOverride(query, lat, lon){
  try {
    await fetch('api/geo-overrides.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ query, lat, lon }),
    });
    if (lat == null || lon == null) delete geoOverrides[query];
    else geoOverrides[query] = { lat, lon };
    return true;
  } catch (err) {
    alert('Could not save that location change: ' + err.message);
    return false;
  }
}

async function load(){
  document.getElementById('loading').style.display = 'block';
  document.getElementById('content').style.display = 'none';
  try {
    const [rowsRes, cacheRes, overridesRes, geoOverridesRes] = await Promise.all([
      fetch('api/rows.php'), fetch('api/geocode-cache.php'), fetch('api/region-overrides.php'), fetch('api/geo-overrides.php'),
    ]);
    const rows = await rowsRes.json();
    const geoCache = await cacheRes.json();
    regionOverrides = await overridesRes.json(); // Consignee ID -> manually-set region, from the Geocode Status page (or the dropdown below)
    geoOverrides = await geoOverridesRes.json(); // geocode query -> manually-corrected {lat,lon}, from "Fix location" on a dot's popup

    const cities = new Map(); // key: city|~|province
    rows.forEach(r => {
      const city = String(r['Consignee City'] || '').trim();
      const province = String(r['Consignee Province'] || '').trim();
      if (!city) return; // nothing to group a destination-less row under
      const key = city.toLowerCase() + '|~|' + province.toLowerCase();
      if (!cities.has(key)) {
        const query = buildGeocodeQuery(r['Consignee Street Address'], city, province, r['Consignee Postal']);
        const coords = geoOverrides[query] || geoCache[query];
        const lat = coords ? coords.lat : null;
        const lon = coords ? coords.lon : null;
        const { country } = cleanPostal(r['Consignee Postal']);
        const defaultRegion = classifyDestRegion(city, lat, lon, country);
        cities.set(key, {
          city, province, region: defaultRegion, defaultRegion, lat, lon, geoQuery: query,
          orders: 0, weight: 0, revenue: 0, customers: new Map(),
        });
      }
      const c = cities.get(key);
      c.orders += 1;
      c.weight += (r['Total Weight'] || 0);
      c.revenue += (r['Line Haul Revenue'] || 0);
      const custId = r['Consignee ID'];
      if (custId) {
        if (!c.customers.has(custId)) {
          c.customers.set(custId, {
            id: custId, name: r['Consignee'] || custId,
            street: r['Consignee Street Address'] || '', city, province,
            postal: r['Consignee Postal'] || '', years: new Set(),
            region: regionOverrides[custId] || c.defaultRegion,
            autoRegion: c.defaultRegion, overridden: !!regionOverrides[custId],
          });
        }
        const d = new Date(r['Delivery Date Only']);
        if (!isNaN(d.getTime())) c.customers.get(custId).years.add(d.getFullYear());
      }
    });

    // If a city's customers all carry the same manual override (set on the Geocode Status
    // page, or the dropdown here), move the whole city into that region too - the common case,
    // since a city usually has one or a handful of customers who'd naturally agree on where
    // they actually are. A city with customers overridden to different regions keeps its
    // automatic classification rather than guessing; each customer's own row still shows its
    // own effective region.
    cities.forEach(recomputeCityRegion);
    allCities = [...cities.values()];

    renderSummaryTiles();
    renderMapMarkers();
    applyFilter();
  } catch (err) {
    document.getElementById('tableContainer').innerHTML = '<div class="empty-state">Could not load data: ' + esc(err.message) + '</div>';
  } finally {
    document.getElementById('loading').style.display = 'none';
    document.getElementById('content').style.display = 'block';
    setTimeout(() => map.invalidateSize(), 50);
  }
}

function renderSummaryTiles(){
  const container = document.getElementById('summaryTiles');
  const totalOrders = allCities.reduce((s, c) => s + c.orders, 0);
  let html = `<div class="stat${currentFilter.size === 0 ? ' active' : ''}" data-filter="all">
    <div class="n">${allCities.length.toLocaleString()}</div>
    <div class="l">All destination cities &middot; ${fmtNum(totalOrders)} orders</div>
  </div>`;
  DEST_REGIONS.forEach(region => {
    const inRegion = allCities.filter(c => c.region === region);
    const orders = inRegion.reduce((s, c) => s + c.orders, 0);
    html += `<div class="stat${currentFilter.has(region) ? ' active' : ''}" data-filter="${esc(region)}">
      <div class="n"><span class="swatch" style="background:${REGION_COLORS[region]};"></span>${inRegion.length.toLocaleString()}</div>
      <div class="l">${esc(region)} &middot; ${fmtNum(orders)} orders</div>
    </div>`;
  });
  container.innerHTML = html;
  // Click toggles a region in/out of the selection, so more than one can be active at once;
  // clicking "All Destinations" clears the selection back to everything.
  container.querySelectorAll('.stat').forEach(el => {
    el.addEventListener('click', () => {
      const f = el.dataset.filter;
      if (f === 'all') {
        currentFilter.clear();
      } else if (currentFilter.has(f)) {
        currentFilter.delete(f);
      } else {
        currentFilter.add(f);
      }
      renderSummaryTiles();
      renderMapMarkers();
      renderDotShading();
      renderBoundaryShading();
      focusMapOnFilter();
      applyFilter();
    });
  });
}

// Centers/zooms the map on whichever region is currently selected - fits to the actual
// geocoded dots in that region when there are any, falling back to that region's shading
// circle (for a region with no geocoded destinations yet). "All" resets to the default view.
function focusMapOnFilter(){
  if (currentFilter.size === 0) {
    map.setView([44.5, -79.5], 6);
    return;
  }
  const matching = allCities.filter(c => currentFilter.has(c.region) && c.lat != null && c.lon != null);
  if (matching.length) {
    map.fitBounds(L.latLngBounds(matching.map(c => [c.lat, c.lon])).pad(0.25), { maxZoom: 10 });
  } else {
    // No geocoded dots yet for any selected region - fall back to the average of their
    // shading-circle centers so the map still lands somewhere sensible.
    const shadings = REGION_SHADING.filter(r => currentFilter.has(r.name));
    if (shadings.length) {
      const avgLat = shadings.reduce((s, r) => s + r.lat, 0) / shadings.length;
      const avgLon = shadings.reduce((s, r) => s + r.lon, 0) / shadings.length;
      map.setView([avgLat, avgLon], shadings.length === 1 ? 7 : 6);
    }
  }
}

// Pans/zooms the map to one city and pops its dot open - used when a city row is expanded in
// the table, so the two views stay in sync. No-ops quietly if that city isn't geocoded yet, or
// its dot isn't currently on the map (filtered out by the selected region, or the map is
// hidden in Table Only view - it'll still be correct next time the map is shown).
function focusMapOnCity(key){
  const c = allCities.find(city => (city.city.toLowerCase() + '|~|' + city.province.toLowerCase()) === key);
  if (!c || c.lat == null || c.lon == null) return;
  map.setView([c.lat, c.lon], Math.max(map.getZoom(), 10));
  const marker = cityMarkers.find(m => m.cityKey === key);
  if (marker) setTimeout(() => marker.openPopup(), 60); // after setView's pan/zoom settles
}

// Applies a region change to every customer at one city at once (a dot on the map is a city,
// not a single customer) - saves each customer's override server-side, then recomputes that
// city's own bucket and refreshes everything that shows region. Reopens the map popup on the
// same city afterward so the change is visible immediately instead of the popup just closing.
async function applyCityRegionOverride(c, newRegion, reopenPopup){
  await Promise.all([...c.customers.values()].map(cust => setRegionOverride(cust.id, newRegion, cust.autoRegion)));
  c.customers.forEach(cust => {
    cust.region = newRegion;
    cust.overridden = newRegion !== cust.autoRegion;
  });
  recomputeCityRegion(c);
  renderSummaryTiles();
  renderMapMarkers(reopenPopup ? c : null);
  applyFilter();
}

let cityMarkers = [];
function renderMapMarkers(cityToReopen){
  cityMarkers.forEach(m => map.removeLayer(m));
  cityMarkers = [];
  allCities.forEach(c => {
    if (c.lat == null || c.lon == null) return; // not yet geocoded - nothing to plot
    if (currentFilter.size > 0 && !currentFilter.has(c.region)) return; // only show dots for selected region(s)
    const color = REGION_COLORS[c.region] || REGION_COLORS.Other;
    const marker = L.circleMarker([c.lat, c.lon], {
      radius: Math.min(4 + Math.sqrt(c.orders), 16),
      color: '#fff', weight: 1.5, fillColor: color, fillOpacity: 0.85,
    }).addTo(map);
    marker.cityKey = c.city.toLowerCase() + '|~|' + c.province.toLowerCase();
    const popupHTML = () => {
      const options = DEST_REGIONS.map(r => `<option value="${esc(r)}"${r === c.region ? ' selected' : ''}>${esc(r)}</option>`).join('');
      const hasGeoOverride = !!geoOverrides[c.geoQuery];
      return `<div style="font-family:'Helvetica Neue',Arial,sans-serif; font-size:11.5px; min-width:170px;">
        <b>${esc(c.city)}${c.province ? ', ' + esc(c.province) : ''}</b><br>
        ${fmtNum(c.orders)} order${c.orders === 1 ? '' : 's'} &middot; ${c.customers.size} customer${c.customers.size === 1 ? '' : 's'}
        <div style="margin-top:6px;">
          <label style="font-size:10px; color:#6b7686; text-transform:uppercase; letter-spacing:.03em;">Region</label><br>
          <select class="map-region-select" style="font-family:inherit; font-size:11.5px; padding:3px 6px; border-radius:6px; border:1px solid #dedad0; margin-top:2px; width:100%;">${options}</select>
        </div>
        <div style="margin-top:6px;">
          <a href="#" class="map-fix-location-toggle" style="font-size:10.5px; color:#3f6fb0;">${hasGeoOverride ? 'Location corrected - edit' : 'Location wrong? Fix it'}</a>
          <div class="map-fix-location-panel" style="display:none; margin-top:5px;">
            <div style="display:flex; gap:4px;">
              <input type="text" class="map-fix-lat" placeholder="Lat" value="${c.lat != null ? c.lat.toFixed(5) : ''}" style="width:50%; font-family:inherit; font-size:11px; padding:3px 5px; border-radius:6px; border:1px solid #dedad0;">
              <input type="text" class="map-fix-lon" placeholder="Lon" value="${c.lon != null ? c.lon.toFixed(5) : ''}" style="width:50%; font-family:inherit; font-size:11px; padding:3px 5px; border-radius:6px; border:1px solid #dedad0;">
            </div>
            <div style="margin-top:4px; display:flex; gap:6px;">
              <button class="map-fix-save" style="font-family:inherit; font-size:10.5px; padding:3px 8px; border-radius:6px; border:1px solid #3f6fb0; background:#3f6fb0; color:#fff; cursor:pointer;">Save</button>
              ${hasGeoOverride ? '<button class="map-fix-clear" style="font-family:inherit; font-size:10.5px; padding:3px 8px; border-radius:6px; border:1px solid #dedad0; background:#fff; cursor:pointer;">Reset to geocoded</button>' : ''}
            </div>
          </div>
        </div>
      </div>`;
    };
    marker.bindPopup(popupHTML());
    marker.on('popupopen', () => {
      marker.setPopupContent(popupHTML()); // refresh in case region/location changed since this marker was last built
      const el = marker.getPopup().getElement();
      const sel = el.querySelector('select.map-region-select');
      sel.addEventListener('change', () => {
        sel.disabled = true;
        applyCityRegionOverride(c, sel.value, true);
      });
      const toggle = el.querySelector('.map-fix-location-toggle');
      const panel = el.querySelector('.map-fix-location-panel');
      toggle.addEventListener('click', (e) => {
        e.preventDefault();
        panel.style.display = panel.style.display === 'none' ? 'block' : 'none';
      });
      el.querySelector('.map-fix-save').addEventListener('click', async () => {
        const lat = parseFloat(el.querySelector('.map-fix-lat').value);
        const lon = parseFloat(el.querySelector('.map-fix-lon').value);
        if (!isFinite(lat) || !isFinite(lon)) { alert('Enter valid lat/lon numbers.'); return; }
        const ok = await setGeoOverride(c.geoQuery, lat, lon);
        if (ok) { c.lat = lat; c.lon = lon; renderMapMarkers(c); }
      });
      const clearBtn = el.querySelector('.map-fix-clear');
      if (clearBtn) clearBtn.addEventListener('click', async () => {
        const ok = await setGeoOverride(c.geoQuery, null, null);
        if (ok) load(); // re-fetch so the city falls back to whatever the geocode cache actually has
      });
    });
    cityMarkers.push(marker);
    if (cityToReopen && cityToReopen.city === c.city && cityToReopen.province === c.province) {
      marker.openPopup();
    }
  });
}

let citySortKey = 'customers', citySortDir = -1; // -1 = desc, 1 = asc
let custSortKey = 'name', custSortDir = 1;

function sortArrow(key, curKey, dir){
  if (key !== curKey) return '';
  return `<span class="arrow">${dir === 1 ? '&#9650;' : '&#9660;'}</span>`;
}
function compareMixed(av, bv){
  return typeof av === 'string' ? av.localeCompare(bv) : av - bv;
}
function sortCities(arr){
  return [...arr].sort((a, b) => {
    let av, bv;
    switch (citySortKey) {
      case 'city': av = a.city.toLowerCase(); bv = b.city.toLowerCase(); break;
      case 'province': av = a.province.toLowerCase(); bv = b.province.toLowerCase(); break;
      case 'customers': av = a.customers.size; bv = b.customers.size; break;
      default: av = a.orders; bv = b.orders;
    }
    return compareMixed(av, bv) * citySortDir;
  });
}
function sortCustomers(arr){
  return [...arr].sort((a, b) => {
    let av, bv;
    switch (custSortKey) {
      case 'name': av = (a.name || '').toLowerCase(); bv = (b.name || '').toLowerCase(); break;
      case 'id': av = String(a.id).toLowerCase(); bv = String(b.id).toLowerCase(); break;
      case 'street': av = (a.street || '').toLowerCase(); bv = (b.street || '').toLowerCase(); break;
      case 'cityprov': av = (a.city + ' ' + a.province).toLowerCase(); bv = (b.city + ' ' + b.province).toLowerCase(); break;
      case 'postal': av = (a.postal || '').toLowerCase(); bv = (b.postal || '').toLowerCase(); break;
      case 'region': av = (a.region || '').toLowerCase(); bv = (b.region || '').toLowerCase(); break;
      case 'y2025': av = a.years.has(2025) ? 1 : 0; bv = b.years.has(2025) ? 1 : 0; break;
      case 'y2026': av = a.years.has(2026) ? 1 : 0; bv = b.years.has(2026) ? 1 : 0; break;
      default: av = (a.name || '').toLowerCase(); bv = (b.name || '').toLowerCase();
    }
    return compareMixed(av, bv) * custSortDir;
  });
}

let expandedCities = new Set();
function applyFilter(){
  const searchQ = document.getElementById('searchInput').value.trim().toLowerCase();
  let list = currentFilter.size === 0 ? allCities : allCities.filter(c => currentFilter.has(c.region));
  if (searchQ) {
    list = list.filter(c =>
      c.city.toLowerCase().includes(searchQ) ||
      c.province.toLowerCase().includes(searchQ) ||
      [...c.customers.values()].some(cust => (cust.name || '').toLowerCase().includes(searchQ) || (cust.id || '').toLowerCase().includes(searchQ))
    );
  }
  render(list);
}

function render(list){
  const container = document.getElementById('tableContainer');
  if (!list.length) {
    container.innerHTML = '<div class="empty-state"><div class="big">&#128269;</div>No destination cities match this filter.</div>';
    return;
  }
  const regionsToShow = currentFilter.size === 0 ? DEST_REGIONS : DEST_REGIONS.filter(r => currentFilter.has(r));
  const regionSelectRefs = []; // parallel array: index -> {c, cust}, referenced by each dropdown's data-ref-idx
  let html = '';
  regionsToShow.forEach(region => {
    const inRegion = sortCities(list.filter(c => c.region === region));
    if (!inRegion.length) return;
    html += `<div class="region-section">
      <div class="region-heading"><span class="swatch" style="background:${REGION_COLORS[region]};"></span>${esc(region)}
        <span class="count">${inRegion.length.toLocaleString()} cit${inRegion.length === 1 ? 'y' : 'ies'}</span>
      </div>
      <table><thead><tr>
        <th data-sort="city">City${sortArrow('city', citySortKey, citySortDir)}</th>
        <th data-sort="province">Province${sortArrow('province', citySortKey, citySortDir)}</th>
        <th class="num" data-sort="customers">Customers${sortArrow('customers', citySortKey, citySortDir)}</th>
      </tr></thead><tbody>`;
    inRegion.forEach(c => {
      const key = c.city.toLowerCase() + '|~|' + c.province.toLowerCase();
      const isOpen = expandedCities.has(key);
      html += `<tr class="city-row" data-key="${esc(key)}">
        <td><span class="caret${isOpen ? ' open' : ''}">&#9656;</span>${esc(c.city)}${c.lat == null ? '<br><span class="not-geocoded">not yet geocoded</span>' : ''}</td>
        <td>${esc(c.province) || '&mdash;'}</td>
        <td class="num">${c.customers.size.toLocaleString()}</td>
      </tr>`;
      if (isOpen) {
        const custRows = sortCustomers([...c.customers.values()])
          .map(cust => {
            const refIdx = regionSelectRefs.length;
            regionSelectRefs.push({ c, cust });
            const options = DEST_REGIONS.map(r => `<option value="${esc(r)}"${r === cust.region ? ' selected' : ''}>${esc(r)}</option>`).join('');
            return `<tr>
            <td>${esc(cust.name)}</td>
            <td class="cust-id">${esc(cust.id)}</td>
            <td>${esc(cust.street) || '&mdash;'}</td>
            <td>${esc(cust.city)}${cust.province ? ', ' + esc(cust.province) : ''}</td>
            <td>${esc(cust.postal) || '&mdash;'}</td>
            <td>
              <div class="region-cell">
                <span class="region-swatch" style="background:${REGION_COLORS[cust.region] || REGION_COLORS.Other};"></span>
                <select class="region-select${cust.overridden ? ' overridden' : ''}" data-ref-idx="${refIdx}">${options}</select>
              </div>
              ${cust.overridden ? `<span class="override-note">manual (auto: ${esc(cust.autoRegion)})</span>` : ''}
            </td>
            <td class="num">${cust.years.has(2025) ? 'Yes' : 'No'}</td>
            <td class="num">${cust.years.has(2026) ? 'Yes' : 'No'}</td>
          </tr>`;
          }).join('');
        const custTable = `<table class="customer-table"><thead><tr>
            <th data-sort="name">Customer${sortArrow('name', custSortKey, custSortDir)}</th>
            <th data-sort="id">ID${sortArrow('id', custSortKey, custSortDir)}</th>
            <th data-sort="street">Street${sortArrow('street', custSortKey, custSortDir)}</th>
            <th data-sort="cityprov">City / Province${sortArrow('cityprov', custSortKey, custSortDir)}</th>
            <th data-sort="postal">Postal${sortArrow('postal', custSortKey, custSortDir)}</th>
            <th data-sort="region">Region${sortArrow('region', custSortKey, custSortDir)}</th>
            <th class="num" data-sort="y2025">2025${sortArrow('y2025', custSortKey, custSortDir)}</th>
            <th class="num" data-sort="y2026">2026${sortArrow('y2026', custSortKey, custSortDir)}</th>
          </tr></thead><tbody>${custRows}</tbody></table>`;
        html += `<tr class="customers-row" data-key="${esc(key)}"><td colspan="3">${custTable}</td></tr>`;
      }
    });
    html += `</tbody></table></div>`;
  });
  container.innerHTML = html || '<div class="empty-state"><div class="big">&#128269;</div>No destination cities match this filter.</div>';
  container.querySelectorAll('tr.city-row').forEach(tr => {
    tr.addEventListener('click', () => {
      const key = tr.dataset.key;
      const opening = !expandedCities.has(key);
      if (opening) expandedCities.add(key); else expandedCities.delete(key);
      applyFilter();
      if (opening) focusMapOnCity(key);
    });
  });
  container.querySelectorAll('select.region-select').forEach(sel => {
    sel.addEventListener('click', e => e.stopPropagation());
    sel.addEventListener('change', async () => {
      const { c, cust } = regionSelectRefs[Number(sel.dataset.refIdx)];
      const newRegion = sel.value;
      sel.disabled = true;
      const ok = await setRegionOverride(cust.id, newRegion, cust.autoRegion);
      sel.disabled = false;
      if (!ok) { sel.value = cust.region; return; }
      cust.region = newRegion;
      cust.overridden = newRegion !== cust.autoRegion;
      recomputeCityRegion(c);
      renderSummaryTiles();
      renderMapMarkers();
      applyFilter();
    });
  });
}

document.getElementById('searchInput').addEventListener('input', applyFilter);

document.getElementById('tableContainer').addEventListener('click', (e) => {
  const th = e.target.closest('th[data-sort]');
  if (!th) return;
  e.stopPropagation();
  const key = th.dataset.sort;
  const inCustomerTable = !!th.closest('table.customer-table');
  if (inCustomerTable) {
    if (custSortKey === key) custSortDir *= -1; else { custSortKey = key; custSortDir = 1; }
  } else {
    if (citySortKey === key) citySortDir *= -1; else { citySortKey = key; citySortDir = 1; }
  }
  applyFilter();
});

function applyView(){
  const view = document.getElementById('viewSelect').value;
  const mapEl = document.getElementById('map');
  const tableEl = document.getElementById('tableContainer');
  mapEl.style.display = view === 'table' ? 'none' : 'block';
  tableEl.style.display = view === 'map' ? 'none' : 'block';
  mapEl.classList.toggle('map-only', view === 'map');
  if (view !== 'table') setTimeout(() => map.invalidateSize(), 60);
}
document.getElementById('viewSelect').addEventListener('change', applyView);

document.getElementById('shadingSelect').addEventListener('change', (e) => setShadingStyle(e.target.value));

load();
</script>
</body>
</html>
