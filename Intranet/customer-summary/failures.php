<?php
require __DIR__ . '/../includes/functions.php';
require_page_access('customer-summary');
require_page_access('cs-failures');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Geocode Status — Origin - Destination Summary</title>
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
  .wrap{max-width:none; margin:0; padding:24px;}
  .summary{display:flex; gap:14px; margin-bottom:20px; flex-wrap:wrap;}
  .summary .stat{
    background:#fff; border:1px solid var(--line); border-radius:10px; padding:14px 20px;
    min-width:140px; cursor:pointer; transition:border-color .15s, transform .15s;
  }
  .summary .stat:hover{border-color:var(--amber); transform:translateY(-1px);}
  .summary .stat.active{border-color:var(--navy); border-width:2px; padding:13px 19px;}
  .summary .stat .n{font-size:24px; font-weight:700; color:var(--navy); font-family:'Iowan Old Style','Georgia',serif;}
  .summary .stat.failed .n{color:var(--red);}
  .summary .stat.geocoded .n{color:var(--green);}
  .summary .stat.pending .n{color:var(--amber2);}
  .summary .stat .l{font-size:11.5px; color:var(--muted); margin-top:2px;}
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
  table{width:100%; border-collapse:collapse; background:#fff; border:1px solid var(--line); border-radius:10px; overflow:hidden;}
  th{
    text-align:left; padding:10px 14px; background:var(--navy); color:#e8e4d8; font-size:11px;
    text-transform:uppercase; letter-spacing:.04em; font-weight:600; position:sticky; top:0;
  }
  th[data-sort]{cursor:pointer; user-select:none; white-space:nowrap;}
  th[data-sort]:hover{color:#fff;}
  th[data-sort] .arrow{display:inline-block; margin-left:3px; color:var(--amber); font-size:9px;}
  td{padding:10px 14px; border-top:1px solid var(--line); font-size:13px; vertical-align:top;}
  tr:hover td{background:#faf8f2;}
  .type-badge{
    display:inline-block; font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.03em;
    padding:2px 8px; border-radius:10px;
  }
  .type-badge.customer{background:#dcefe2; color:#2c6e46;}
  .type-badge.origin{background:#e4e6ea; color:#3f4653;}
  .status-badge{
    display:inline-block; font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.03em;
    padding:2px 8px; border-radius:10px;
  }
  .status-badge.failed{background:#fbe4e2; color:var(--red);}
  .status-badge.geocoded{background:#dcefe2; color:var(--green);}
  .status-badge.pending{background:#fbeed9; color:var(--amber2);}
  .query-str{font-family:ui-monospace,Menlo,Consolas,monospace; font-size:11.5px; color:var(--muted);}
  .coords{font-family:ui-monospace,Menlo,Consolas,monospace; font-size:12px; color:var(--ink); white-space:nowrap;}
  .coords a{color:var(--navy); text-decoration:none;}
  .coords a:hover{text-decoration:underline;}
  .region-select{
    font-family:inherit; font-size:11.5px; padding:3px 6px; border-radius:6px;
    border:1px solid var(--line); background:#fff; color:var(--ink); max-width:150px;
  }
  .region-select.overridden{border-color:var(--amber2); background:#fdf6ec; font-weight:600;}
  .region-swatch{display:inline-block; width:8px; height:8px; border-radius:50%; margin-right:5px; flex-shrink:0;}
  .region-cell{display:flex; align-items:center; gap:2px;}
  .override-note{display:block; font-size:9.5px; color:var(--amber2); margin-top:2px;}
  .empty-state{
    text-align:center; padding:60px 20px; color:var(--muted); background:#fff;
    border:1px solid var(--line); border-radius:10px;
  }
  .empty-state .big{font-size:32px; margin-bottom:10px;}
  .loading{text-align:center; padding:60px; color:var(--muted); font-size:13px;}
  .field-missing{color:#b8bcc4; font-style:italic;}
  .summary .refresh-info{margin-left:auto; align-self:center; text-align:right; font-size:12px; color:var(--muted,#6b7280); line-height:1.6;}
  .summary .refresh-info .warn{color:#b3261e;}
</style>
</head>
<body>
  <div class="topbar">
    <a class="topbar-home" href="../">Intranet</a>
    <nav class="breadcrumb"><a href="./">Customer Summary</a> &rsaquo; Geocode Status</nav>
  </div>
  <div class="wrap">
    <div id="loading" class="loading">Loading&hellip;</div>
    <div id="content" style="display:none;">
      <div class="summary">
        <div class="stat" data-filter="all" id="statAll"><div class="n" id="statAllN">0</div><div class="l">Total addresses</div></div>
        <div class="stat failed" data-filter="failed" id="statFailed"><div class="n" id="statFailedN">0</div><div class="l">Failed — needs fixing</div></div>
        <div class="stat geocoded" data-filter="geocoded" id="statGeocoded"><div class="n" id="statGeocodedN">0</div><div class="l">Geocoded successfully</div></div>
        <div class="stat pending" data-filter="pending" id="statPending"><div class="n" id="statPendingN">0</div><div class="l">Still pending</div></div>
        <div class="refresh-info" id="refreshInfo"></div>
      </div>
      <div class="toolbar">
        <input type="text" id="searchInput" placeholder="Filter by name, ID, city, or street&hellip;">
        <button id="refreshBtn">&#10227; Refresh</button>
      </div>
      <div id="tableContainer"></div>
    </div>
  </div>

<script>
// ---- Minimal subset of the pipeline logic from index.html, needed only to reconstruct each
// customer/origin's GeocodeQuery so it can be cross-referenced against the cache/failures. ----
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
// as lanes.html/regions.html, kept in sync by hand. ----
const DEST_REGIONS = ['Central Ontario', 'GTA', 'Eastern Ontario', 'Northern Ontario', 'Western Ontario', 'United States', 'Other'];
const REGION_COLORS = {
  'Central Ontario': '#e8964a', 'GTA': '#1f9e8c', 'Eastern Ontario': '#3f8f5f',
  'Northern Ontario': '#5f7fb8', 'Western Ontario': '#a85f9e',
  'United States': '#c1443f', 'Other': '#6b7686',
};
// Named-municipality lookup, keyed by city name (lowercase) - the authoritative source of
// classification wherever the destination city is on this list, matching an operational
// trucking-regions map rather than pure lat/lon. A city not on this list falls back to the
// lat/lon bounding logic below.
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
  // Eastern Ontario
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
  // Central Ontario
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
  // Western Ontario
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
  // Northern Ontario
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
function classifyDestRegion(city, lat, lon, country){
  if (country === 'US') return 'United States';
  const named = ONTARIO_CITY_REGION[String(city || '').trim().toLowerCase()];
  if (named) return named;
  if (lat == null || lon == null) return 'Other';
  if (lat < 41.5 || lat > 57 || lon < -95.5 || lon > -74) return 'Other';
  if (lat >= 45.6) return 'Northern Ontario';
  if (lat >= 43.2 && lat <= 44.1 && lon >= -80.05 && lon <= -78.9) return 'GTA';
  if (lon >= -78.3) return 'Eastern Ontario';
  if (lat >= 44.0) return 'Central Ontario';
  return 'Western Ontario';
}

let regionOverrides = {}; // Consignee ID -> region name, from /api/region-overrides

async function setRegionOverride(custId, region, autoRegion){
  const clear = region === autoRegion;
  try {
    await fetch('api/region-overrides.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: custId, region: clear ? '' : region }),
    });
    if (clear) delete regionOverrides[custId]; else regionOverrides[custId] = region;
  } catch (err) {
    alert('Could not save that region change: ' + err.message);
  }
}

function buildEntities(rows) {
  const custMap = new Map();
  const shipMap = new Map();
  rows.forEach(r => {
    const destCity = String(r['Consignee City'] || '').trim();
    const cKey = [r['Consignee ID'], r['Consignee'], destCity, r['Consignee Street Address'], r['Consignee Postal'], r['Consignee Province']].join('|~|');
    if (!custMap.has(cKey)) {
      custMap.set(cKey, {
        type: 'Customer', id: r['Consignee ID'], name: r['Consignee'], city: destCity,
        street: r['Consignee Street Address'] || '', province: r['Consignee Province'] || '', postal: r['Consignee Postal'] || '',
      });
    }
    if (r['Shipper ID']) {
      const originCity = String(r['Shipper City'] || '').trim();
      const sKey = [r['Shipper ID'], r['Shipper'], originCity, r['Shipper Street Address'], r['Shipper Postal'], r['Shipper Province']].join('|~|');
      if (!shipMap.has(sKey)) {
        shipMap.set(sKey, {
          type: 'Origin', id: r['Shipper ID'], name: r['Shipper'], city: originCity,
          street: r['Shipper Street Address'] || '', province: r['Shipper Province'] || '', postal: r['Shipper Postal'] || '',
        });
      }
    }
  });
  const out = [...custMap.values(), ...shipMap.values()];
  out.forEach(e => { e.query = buildGeocodeQuery(e.street, e.city, e.province, e.postal); });
  return out;
}

function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function fieldOrMissing(v){ return v ? esc(v) : '<span class="field-missing">missing</span>'; }

function fmtStamp(iso){
  const d = new Date(iso);
  if (isNaN(d.getTime())) return null;
  return d.toLocaleDateString('en-US', {year:'numeric', month:'short', day:'numeric'}) + ' at ' +
         d.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'});
}
async function showRefreshInfo(res){
  const el = document.getElementById('refreshInfo');
  try {
    const meta = res && res.ok ? await res.json() : null;
    if (!meta) return;
    const lines = [];
    const data = meta.loaded_at && fmtStamp(meta.loaded_at);
    if (data) lines.push('Data last refreshed: ' + esc(data));
    const geo = meta.geocode_last_run_at && fmtStamp(meta.geocode_last_run_at);
    lines.push('Geocode last run: ' + (geo ? esc(geo) : 'not yet'));
    if (meta.refresh_error) lines.push('<span class="warn">The latest data refresh failed; showing the previous data.</span>');
    el.innerHTML = lines.join('<br>');
  } catch (e) { /* leave blank */ }
}

let allEntities = [];
let currentFilter = 'failed';

async function load(){
  document.getElementById('loading').style.display = 'block';
  document.getElementById('content').style.display = 'none';
  try {
    const [rowsRes, failuresRes, cacheRes, overridesRes, metaRes] = await Promise.all([
      fetch('api/rows.php'),
      fetch('api/geocode-failures.php'),
      fetch('api/geocode-cache.php'),
      fetch('api/region-overrides.php'),
      fetch('api/meta.php').catch(() => null),
    ]);
    showRefreshInfo(metaRes);
    const rows = await rowsRes.json();
    const failures = await failuresRes.json();
    const cache = await cacheRes.json();
    regionOverrides = await overridesRes.json();

    const entities = buildEntities(rows);
    entities.forEach(e => {
      if (cache[e.query]) { e.status = 'geocoded'; e.lat = cache[e.query].lat; e.lon = cache[e.query].lon; }
      else if (failures[e.query]) { e.status = 'failed'; e.reason = failures[e.query].reason || ''; }
      else { e.status = 'pending'; }
      if (e.type === 'Customer') {
        const { country } = cleanPostal(e.postal);
        e.autoRegion = classifyDestRegion(e.city, e.lat, e.lon, country);
        e.region = regionOverrides[e.id] || e.autoRegion;
      }
    });
    entities.sort((a, b) => (a.type + a.name).localeCompare(b.type + b.name));
    allEntities = entities;

    document.getElementById('statAllN').textContent = entities.length.toLocaleString();
    document.getElementById('statFailedN').textContent = entities.filter(e => e.status === 'failed').length.toLocaleString();
    document.getElementById('statGeocodedN').textContent = entities.filter(e => e.status === 'geocoded').length.toLocaleString();
    document.getElementById('statPendingN').textContent = entities.filter(e => e.status === 'pending').length.toLocaleString();

    applyFilter();
  } catch (err) {
    document.getElementById('tableContainer').innerHTML = '<div class="empty-state">Could not load data: ' + esc(err.message) + '</div>';
  } finally {
    document.getElementById('loading').style.display = 'none';
    document.getElementById('content').style.display = 'block';
  }
}

let sortKey = null, sortDir = 1;
function sortArrow(key){
  if (key !== sortKey) return '';
  return `<span class="arrow">${sortDir === 1 ? '&#9650;' : '&#9660;'}</span>`;
}
function sortEntities(arr){
  if (!sortKey) return arr;
  return [...arr].sort((a, b) => {
    const av = String(a[sortKey] == null ? '' : a[sortKey]).toLowerCase();
    const bv = String(b[sortKey] == null ? '' : b[sortKey]).toLowerCase();
    return av.localeCompare(bv) * sortDir;
  });
}

function applyFilter(){
  document.querySelectorAll('.summary .stat').forEach(el => el.classList.toggle('active', el.dataset.filter === currentFilter));
  const searchQ = document.getElementById('searchInput').value.trim().toLowerCase();
  let list = currentFilter === 'all' ? allEntities : allEntities.filter(e => e.status === currentFilter);
  if (searchQ) {
    list = list.filter(e =>
      (e.name || '').toLowerCase().includes(searchQ) ||
      (e.id || '').toLowerCase().includes(searchQ) ||
      (e.city || '').toLowerCase().includes(searchQ) ||
      (e.street || '').toLowerCase().includes(searchQ)
    );
  }
  render(list);
}

function render(list){
  const container = document.getElementById('tableContainer');
  if (!list.length) {
    const messages = {
      failed: 'Nothing to fix right now — every address is geocoding successfully.',
      geocoded: 'Nothing geocoded yet.',
      pending: 'Nothing pending — every address has been attempted.',
      all: 'No addresses found.',
    };
    container.innerHTML = '<div class="empty-state"><div class="big">&#10003;</div>' + esc(messages[currentFilter] || messages.all) + '</div>';
    return;
  }
  const showCoords = currentFilter === 'all' || currentFilter === 'geocoded';
  const showReason = currentFilter === 'all' || currentFilter === 'failed';
  const sorted = sortEntities(list);
  let html = `<table><thead><tr>
    <th data-sort="status">Status${sortArrow('status')}</th>
    <th data-sort="type">Type${sortArrow('type')}</th>
    <th data-sort="id">ID${sortArrow('id')}</th>
    <th data-sort="name">Name${sortArrow('name')}</th>
    <th data-sort="street">Street${sortArrow('street')}</th>
    <th data-sort="city">City${sortArrow('city')}</th>
    <th data-sort="province">Province${sortArrow('province')}</th>
    <th data-sort="postal">Postal${sortArrow('postal')}</th>
    <th data-sort="region">Region${sortArrow('region')}</th>`;
  if (showCoords) html += `<th>Coordinates</th>`;
  if (showReason) html += `<th data-sort="reason">Likely reason${sortArrow('reason')}</th>`;
  html += `<th data-sort="query">Query sent to geocoder${sortArrow('query')}</th></tr></thead><tbody>`;
  sorted.forEach((e, idx) => {
    html += `<tr>
      <td><span class="status-badge ${e.status}">${e.status}</span></td>
      <td><span class="type-badge ${e.type.toLowerCase()}">${e.type}</span></td>
      <td>${esc(e.id)}</td>
      <td>${esc(e.name)}</td>
      <td>${fieldOrMissing(e.street)}</td>
      <td>${fieldOrMissing(e.city)}</td>
      <td>${fieldOrMissing(e.province)}</td>
      <td>${fieldOrMissing(e.postal)}</td>`;
    if (e.type === 'Customer') {
      const isOverridden = !!regionOverrides[e.id];
      const options = DEST_REGIONS.map(r => `<option value="${esc(r)}"${r === e.region ? ' selected' : ''}>${esc(r)}</option>`).join('');
      html += `<td>
        <div class="region-cell">
          <span class="region-swatch" style="background:${REGION_COLORS[e.region] || REGION_COLORS.Other};"></span>
          <select class="region-select${isOverridden ? ' overridden' : ''}" data-row-idx="${idx}">${options}</select>
        </div>
        ${isOverridden ? `<span class="override-note">manually set (auto: ${esc(e.autoRegion)})</span>` : ''}
      </td>`;
    } else {
      html += `<td><span class="field-missing">&mdash;</span></td>`;
    }
    if (showCoords) {
      html += `<td class="coords">${e.status === 'geocoded' ? `<a href="https://www.openstreetmap.org/?mlat=${e.lat}&mlon=${e.lon}#map=16/${e.lat}/${e.lon}" target="_blank" rel="noopener">${e.lat.toFixed(5)}, ${e.lon.toFixed(5)}</a>` : '<span class="field-missing">&mdash;</span>'}</td>`;
    }
    if (showReason) {
      html += `<td>${e.status === 'failed' ? esc(e.reason || 'Unknown') : '<span class="field-missing">&mdash;</span>'}</td>`;
    }
    html += `<td class="query-str">${esc(e.query)}</td></tr>`;
  });
  html += '</tbody></table>';
  container.innerHTML = html;
  container.querySelectorAll('select.region-select').forEach(sel => {
    sel.addEventListener('click', e => e.stopPropagation());
    sel.addEventListener('change', async () => {
      const e = sorted[Number(sel.dataset.rowIdx)];
      const newRegion = sel.value;
      sel.disabled = true;
      await setRegionOverride(e.id, newRegion, e.autoRegion);
      e.region = newRegion;
      sel.disabled = false;
      applyFilter();
    });
  });
  container.querySelectorAll('th[data-sort]').forEach(th => {
    th.addEventListener('click', () => {
      const key = th.dataset.sort;
      if (sortKey === key) sortDir *= -1; else { sortKey = key; sortDir = 1; }
      render(list);
    });
  });
}

document.querySelectorAll('.summary .stat').forEach(el => {
  el.addEventListener('click', () => { currentFilter = el.dataset.filter; applyFilter(); });
});
document.getElementById('searchInput').addEventListener('input', applyFilter);
document.getElementById('refreshBtn').addEventListener('click', load);

load();
</script>
</body>
</html>
