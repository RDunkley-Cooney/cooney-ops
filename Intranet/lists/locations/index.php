<?php
/**
 * Locations -- ONE table for every named place: customers (with their GPS place name, show-as name, radius, override position and address geocode status),
 * origins (shipper addresses) and yards (terminals are yards). Replaces Customer Summary > Geocode Status and Utilization > GPS Location Cross-Reference.
 * Data (all read-only here):
 *   customers   dbo.OrderGpsStops + dbo.GpsLocationXref (sql/84, 85) + the Customer Summary geocode cache, as on the old GPS cross-reference page
 *   addresses   customer-summary/api/{rows,geocode-failures,geocode-cache,region-overrides}.php (fetched by the page) -> geocode status, region, origins
 *   yards / terminals  dbo.Places (sql/147)
 * Saves: customers -> utilization/gps-xref-save.php (re-pairs past deliveries), region -> customer-summary/api/region-overrides.php, yards/terminals -> locations-save.php.
 */
ini_set('max_execution_time', 120);
require __DIR__ . '/../../includes/functions.php';
require_page_access('telematics-locations');
require __DIR__ . '/../../customer-summary/lib.php';

$errors = []; $places = []; $geoNames = []; $cust = [];
$pdo = get_pdo();
try { $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED'); } catch (Throwable $e) { /* read-only page: don't wait on the order-stop rebuild's locks */ }
try {
    $hasTid = (bool)$pdo->query("SELECT COL_LENGTH('dbo.Places', 'TmwCompanyID')")->fetchColumn();   // sql/158
    $places = $pdo->query("SELECT PlaceID AS id, PlaceType AS type, Name AS name, GeofenceName AS geo, Latitude AS lat, Longitude AS lon, RadiusM AS radius, " . ($hasTid ? "TmwCompanyID" : "CAST(NULL AS varchar(20))") . " AS tmwid, Active AS active
                           FROM dbo.Places ORDER BY PlaceType, Name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[] = 'The yard list could not be read (run sql/147_Create-Places-Locations-AppPage.sql): ' . safe_err($e); }
try {
    // Geofence names seen on recent pings, to pick from when filling in a place. The scan of dbo.vGPSPosition is slow, so keep the result for 6 hours.
    $gnFile = sys_get_temp_dir() . '/intranet_locations_geonames.json';
    $cached = (is_file($gnFile) && filemtime($gnFile) > time() - 6 * 3600) ? json_decode((string)@file_get_contents($gnFile), true) : null;
    if (is_array($cached)) { $geoNames = $cached; }
    else {
        $geoNames = $pdo->query("SELECT TOP 400 Location FROM dbo.vGPSPosition WHERE GPSDateTime >= DATEADD(day, -3, GETDATE()) AND LocationSource = 'Place' AND Location IS NOT NULL
                                 GROUP BY Location ORDER BY COUNT(*) DESC")->fetchAll(PDO::FETCH_COLUMN);
        @file_put_contents($gnFile, json_encode($geoNames));
    }
} catch (Throwable $e) { error_log('telematics/locations geofence names: ' . $e->getMessage()); }

// ---- customers: one row per consignee seen in dbo.OrderGpsStops, with the cross-reference row (same query as the old GPS cross-reference page)
try {
    $rows = $pdo->query("
        SELECT c.ConsigneeID, c.Consignee, c.ConsCity, c.Deliveries, c.LastDel, c.Geofenced, x.GeofenceName AS Mapped,
               sug.GeofenceName AS Suggest, sug.N AS SuggestN, x.OverrideLat, x.OverrideLon, gp.La AS SugLa, gp.Lo AS SugLo, COALESCE(gpp.La, gp.La) AS GpsLa, COALESCE(gpp.Lo, gp.Lo) AS GpsLo,
               st.Stale, x.UpdatedDate AS XUpd, x.DisplayName AS Disp, x.MatchRadiusM AS Rad, c.Positioned, c.Stopped
        FROM (SELECT ConsigneeID, MAX(Consignee) AS Consignee, MAX(ConsCity) AS ConsCity, COUNT(*) AS Deliveries, CONVERT(varchar(10), MAX(DelDate), 120) AS LastDel,
                     SUM(CASE WHEN MatchType = 'geofence' THEN 1 ELSE 0 END) AS Geofenced,
                     SUM(CASE WHEN MatchType = 'position' THEN 1 ELSE 0 END) AS Positioned, SUM(CASE WHEN MatchType = 'stop' THEN 1 ELSE 0 END) AS Stopped
              FROM dbo.OrderGpsStops WHERE ConsigneeID IS NOT NULL AND ConsigneeID <> '' GROUP BY ConsigneeID) c
        LEFT JOIN dbo.GpsLocationXref x ON x.ConsigneeID = c.ConsigneeID
        OUTER APPLY (SELECT TOP 1 g.GeofenceName, COUNT(*) AS N FROM dbo.OrderGpsStops g
                      WHERE g.ConsigneeID = c.ConsigneeID AND g.MatchType IN ('geofence', 'position', 'stop') AND g.GeofenceName IS NOT NULL AND g.GeofenceName <> ''
                      GROUP BY g.GeofenceName ORDER BY MAX(CASE WHEN g.MatchType = 'stop' THEN 0 ELSE 1 END) DESC, COUNT(*) DESC) sug
        OUTER APPLY (SELECT AVG(g2.GpsLat) AS La, AVG(g2.GpsLon) AS Lo FROM dbo.OrderGpsStops g2
                      WHERE g2.ConsigneeID = c.ConsigneeID AND g2.MatchType <> 'none' AND g2.GpsLat IS NOT NULL
                        AND g2.GeofenceName = COALESCE(NULLIF(x.GeofenceName, ''), sug.GeofenceName)) gp
        -- With no name mapped, the GPS position is where the pings matched by geofence or by position really were. A name only suggested from a 'stop' match (the truck's ping nearest the stop time)
        -- can come from a truck that was somewhere else, so it is used only when nothing was matched by position.
        OUTER APPLY (SELECT AVG(g3.GpsLat) AS La, AVG(g3.GpsLon) AS Lo FROM dbo.OrderGpsStops g3
                      WHERE g3.ConsigneeID = c.ConsigneeID AND ISNULL(x.GeofenceName, '') = '' AND g3.MatchType IN ('geofence', 'position') AND g3.GpsLat IS NOT NULL) gpp
        OUTER APPLY (SELECT COUNT(*) AS Stale FROM dbo.OrderGpsStops g4 WHERE g4.ConsigneeID = c.ConsigneeID AND g4.RefreshedDate < x.UpdatedDate) st
        ORDER BY c.Deliveries DESC")->fetchAll(PDO::FETCH_ASSOC);
    // A queued or finished re-pair (Data job) newer than the last change means the old orders are not really out of date. Read separately so a missing grant can't break the page.
    $qdone = [];
    try {
        foreach ($pdo->query("SELECT LTRIM(RTRIM(ConsigneeID)) AS Id, MAX(CASE WHEN Status IN ('Pending', 'Running') THEN 1 ELSE 0 END) AS Open1, MAX(CASE WHEN Status = 'Done' THEN FinishedAt END) AS Fin FROM dbo.OrderGpsStopsQueue GROUP BY ConsigneeID")->fetchAll(PDO::FETCH_ASSOC) as $q) $qdone[$q['Id']] = $q;
    } catch (Throwable $e) { error_log('telematics/locations queue: ' . $e->getMessage()); }
    $geo = []; $geoSrc = [];
    try {
        [$db, $schema, ] = cs_split_table(cs_orders_table());
        $pre = ($db ? "[$db]." : '') . "[$schema].";
        $addr = $pdo->query("
            SELECT Id, Street, City, Prov, Postal FROM (
                SELECT LTRIM(RTRIM([Consignee ID])) AS Id, [Consignee Street Address] AS Street, [Consignee City] AS City, [Consignee Province] AS Prov, [Consignee Postal] AS Postal,
                       ROW_NUMBER() OVER (PARTITION BY LTRIM(RTRIM([Consignee ID])) ORDER BY [Delivery Date Only] DESC) AS rn
                FROM {$pre}[OrdersReporting] WHERE [Order Status] = 'CMP' AND [Delivery Date Only] >= DATEADD(month, -12, GETDATE()) AND [Consignee ID] IS NOT NULL) x
            WHERE rn = 1")->fetchAll(PDO::FETCH_ASSOC);
        $cache = cs_effective_geocode_cache();   // order (TMW) position first, address geocode otherwise
        foreach ($addr as $a) {
            $g = $cache[cs_build_geocode_query($a['Street'], $a['City'], $a['Prov'], $a['Postal'])] ?? null;
            if ($g) { $k = trim((string)$a['Id']); $geo[$k] = [(float)$g['lat'], (float)$g['lon']]; if (($g['src'] ?? '') === 'order') $geoSrc[$k] = 1; }
        }
    } catch (Throwable $e) { error_log('telematics/locations geocode: ' . $e->getMessage()); }
    foreach ($rows as $r) {
        $k = trim((string)$r['ConsigneeID']);
        $cust[] = ['id' => $k, 'name' => $r['Consignee'], 'city' => $r['ConsCity'], 'del' => (int)$r['Deliveries'], 'last' => (string)$r['LastDel'], 'g' => (int)$r['Geofenced'], 'p' => (int)$r['Positioned'], 's' => (int)$r['Stopped'],
            'mapped' => (string)$r['Mapped'], 'sug' => $r['Suggest'], 'sla' => $r['SugLa'] !== null ? round((float)$r['SugLa'], 6) : null, 'slo' => $r['SugLo'] !== null ? round((float)$r['SugLo'], 6) : null, 'sugN' => $r['SuggestN'] !== null ? (int)$r['SuggestN'] : null, 'stale' => (function ($r, $qdone) {
                $q = $qdone[trim((string)$r['ConsigneeID'])] ?? null;
                if ($q && ((int)$q['Open1'] === 1 || ($q['Fin'] && $r['XUpd'] && strtotime((string)$q['Fin']) >= strtotime((string)$r['XUpd'])))) return 0;
                return (int)$r['Stale'];
            })($r, $qdone),
            'ola' => $r['OverrideLat'] !== null ? (float)$r['OverrideLat'] : null, 'olo' => $r['OverrideLon'] !== null ? (float)$r['OverrideLon'] : null,
            'gla' => $r['GpsLa'] !== null ? round((float)$r['GpsLa'], 6) : null, 'glo' => $r['GpsLo'] !== null ? round((float)$r['GpsLo'], 6) : null,
            'disp' => (string)$r['Disp'], 'rad' => $r['Rad'] !== null ? (int)$r['Rad'] : null,
            'clat' => isset($geo[$k]) ? $geo[$k][0] : null, 'clon' => isset($geo[$k]) ? $geo[$k][1] : null, 'csrc' => isset($geoSrc[$k]) ? 'order' : 'geocode'];
    }
} catch (Throwable $e) {
    error_log('telematics/locations customers: ' . $e->getMessage());
    $errors[] = 'The customer GPS table could not be read (run sql/84 and sql/85, then EXEC dbo.RefreshOrderGpsStops): ' . mb_substr(preg_replace('/\s+/', ' ', safe_err($e)), 0, 300);
}

$xref = [];
try {
    foreach ($pdo->query("SELECT LTRIM(RTRIM(ConsigneeID)) AS Id, DisplayName, OverrideLat, OverrideLon FROM dbo.GpsLocationXref WHERE ISNULL(DisplayName, '') <> '' OR OverrideLat IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $xref[$x['Id']] = ['disp' => (string)$x['DisplayName'], 'ola' => $x['OverrideLat'] !== null ? (float)$x['OverrideLat'] : null, 'olo' => $x['OverrideLon'] !== null ? (float)$x['OverrideLon'] : null];
    }
} catch (Throwable $e) { error_log('telematics/locations xref: ' . $e->getMessage()); }

$ctl = '<input type="text" id="fQ" placeholder="Search id, name, city, GPS place" autocomplete="off" style="width:230px" title="Search">'
     . '<label class="lx-lbl" title="Customer position and GPS position further apart than this are flagged red">Far limit (km) <input type="number" id="farKm" value="0.3" min="0.01" max="50" step="0.1" style="width:64px"></label>'
     . '<button type="button" class="lx-btn" id="addYard">+ Yard / terminal</button>';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('telematics-locations');
lists_head('Locations', $ctl, '');
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css" />
<script src="<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js"></script>
<style>
#lxStats .stat { cursor: pointer; }.mapback{display:none; position:fixed; inset:0; z-index:5000; background:rgba(10,20,38,.55); align-items:center; justify-content:center; padding:20px;} .mapback.open{display:flex;} .mapbox{background:#fff; border-radius:8px; width:min(1000px,100%); max-height:92vh; display:flex; flex-direction:column; overflow:hidden;} .maphead{display:flex; align-items:center; gap:12px; padding:10px 16px; border-bottom:1px solid #ddd;} .maphead h2{margin:0; flex:1;} .mapsum{padding:8px 16px; border-bottom:1px solid #ddd;} #xmap{height:520px; width:100%; position:relative;} .mapbtn{cursor:pointer;} /* map fonts match the reports */ .mapbox, .mapbox button, .mapbox .leaflet-container, .leaflet-popup-content, .leaflet-tooltip{font-family:'Helvetica Neue',Arial,sans-serif;} .maphead h2{font-size:13px; font-weight:700;} .mapsum{font-size:11.5px;} .mapbox button{font-size:11.5px;} .leaflet-popup-content, .leaflet-tooltip{font-size:11.5px;} .leaflet-popup-content{margin:10px 14px; line-height:1.4;} .gpsbad{background:#fde0de; color:#a3231d; font-weight:700; border-radius:4px; padding:1px 6px;} #gx th[data-c]{cursor:pointer; user-select:none;} #gx th.sorted::after{content:' \\25be';} #gx th.sorted.asc::after{content:' \\25b4';}.page { max-width: none; } .gx td, .gx th { padding: 5px 8px; } .gx input.geo { width: 100%; min-width: 260px; } .gx input.saved { outline: 2px solid #2e8b57; } .gx .sug { color: var(--muted, #667); cursor: pointer; text-decoration: underline dotted; }</style>
<style>
  .mapbox .maphead h2{border:0 !important; padding:0 !important; margin:0 !important;}
  .mapbox .maphead{border-bottom:0; padding:8px 16px 2px;} .mapbox .mapsum{padding:4px 16px 8px;}
  #mapInfo tr.mrow{cursor:pointer;} #mapInfo tr.mrow:hover td{background:#f1f5fa;} #mapInfo tr.mname td{background:#e3f1e8;} #mapInfo tr.msel td{background:#fff1d6 !important; font-weight:600;}
  #mapInfo th{padding-top:2px !important; padding-bottom:2px !important; height:auto !important; line-height:1.25 !important; position:static !important;} #mapInfo td{padding-top:1px; padding-bottom:1px;}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer; white-space:nowrap;}
  .tip{font-size:12px; color:var(--muted); margin:8px 16px;}
  #locTbl{width:100%;} #locTbl th{white-space:nowrap; cursor:pointer; user-select:none;}
  #locTbl th.sorted::after{content:' \25B2'; font-size:9px;} #locTbl th.sorted.desc::after{content:' \25BC';}
  #locTbl td,#locTbl th{padding:1px 6px; border-bottom:1px solid #e2e7ef; line-height:1.25;} #locTbl td{vertical-align:middle;}
  #locTbl input,#locTbl select{padding:1px 4px; height:22px; box-sizing:border-box; margin:0; border:1px solid #c5ccd6; border-radius:5px; font-size:12px; background:#fff;}
  #locTbl input.saved{background:#e3f1e8;} #locTbl tr.off td{opacity:.55;}
  .badge{display:inline-block; padding:0 7px; border-radius:9px; font-size:11px; font-weight:600; color:#fff; background:#6b7686;}
  .badge.Customer{background:#2e6db4;} .badge.Both{background:#1f7a8c;} .badge.Origin{background:#8a5314;} .badge.Yard{background:#2c6e46;}
  .st{font-weight:600;} .st.geocoded{color:#2c6e46;} .st.failed{color:#a8362f;} .st.pending{color:#c9762c;}
  .gpsbad{color:#a8362f; font-weight:600;} .muted{color:var(--muted);} .sug{cursor:pointer; text-decoration:underline dotted; color:#2e6db4;}
  .lx-lbl { font-size: 12px; color: #5b6472; display: inline-flex; align-items: center; gap: 5px; }
  .err{color:var(--red); margin:0 16px;} .gmsg{font-size:11px; color:#2e8b57;} .gmsg:empty{display:none;}
</style>
</head>
<div class="stat-bar" id="lxStats"></div>
<div class="fx-card lx-card">
  <?php foreach ($errors as $e): ?><div class="load-error" style="margin:0 0 6px;color:#8e2c27"><?= h($e) ?></div><?php endforeach; ?>
  <div class="tip" id="loadNote" style="display:none"></div>
  <div class="err" id="err"></div>
  <datalist id="geoList"><?php foreach ($geoNames as $g): ?><option value="<?= h($g) ?>"><?php endforeach; ?></datalist>
  <div class="lx-scroll">
    <table id="locTbl"><thead><tr id="thead"></tr></thead><tbody></tbody></table>
    <p style="text-align:center"><button type="button" class="btn" id="more" style="display:none">Show more</button></p>
  </div>
</div>
<div class="mapback" id="mapBack"><div class="mapbox" role="dialog" aria-modal="true"><div class="maphead"><h2 id="mapTitle">Map</h2><button type="button" id="mapClose">Close</button></div><div class="mapsum" id="mapSum"></div><div class="mapsum" id="mapInfo" style="max-height:140px; overflow:auto;"></div><div id="xmap"></div></div></div>
<script>
(function () {
  "use strict";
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
  var CUST = <?= json_encode($cust, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var PLACES = <?= json_encode($places, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var XREF = <?= json_encode($xref ?: new stdClass, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?>;
  var SAVE_CUST = '../../utilization/gps-xref-save.php', SAVE_PLACE = 'save.php', API = '../../customer-summary/api/';
  var $ = function (id) { return document.getElementById(id); };
  var ROWS = [], state = { filter: 'all', q: '', limit: 300, sortKey: 'name', sortDir: 1 };

  // ---------- helpers
  function num(x) { return x == null || x === '' ? null : +x; }
  function km(a, b, c, d) { var R = 6371, r = Math.PI / 180, dl = (c - a) * r, dn = (d - b) * r, x = Math.sin(dl / 2) * Math.sin(dl / 2) + Math.cos(a * r) * Math.cos(c * r) * Math.sin(dn / 2) * Math.sin(dn / 2); return 2 * R * Math.asin(Math.sqrt(x)); }
  function farThr() { var v = parseFloat($('farKm').value); return v > 0 ? v : 0.3; }
  try { var sv = localStorage.getItem('locations_far_km'); if (sv && +sv > 0) $('farKm').value = sv; } catch (x) {}
  function parseLL(t) { var m = /^\s*(-?\d+(?:\.\d+)?)\s*[, ]\s*(-?\d+(?:\.\d+)?)\s*$/.exec(t || ''); if (!m) return null; var a = +m[1], b = +m[2]; return (Math.abs(a) <= 90 && Math.abs(b) <= 180) ? [a, b] : null; }
  function fmtLL(a, b) { return (+a).toFixed(5) + ', ' + (+b).toFixed(5); }
  function llText(a, b) { return a != null && b != null ? (+a).toFixed(6) + ', ' + (+b).toFixed(6) : ''; }
  // distance between the customer's effective position (override, else address) and the GPS position
  function dist(r) {
    if (!isCust(r)) return null;
    var eff = r.ola != null && r.olo != null ? [r.ola, r.olo] : (r.clat != null ? [r.clat, r.clon] : (r.lat != null ? [r.lat, r.lon] : null));
    return eff && r.gla != null ? km(eff[0], eff[1], r.gla, r.glo) : null;
  }
  // The suggested name is the geofence of the pings matched at this customer (by geofence or position) and only otherwise the one nearest a stop time (the driver's Arrived tap). A name whose pings are far from the customer was a wrong Arrived tap: not offered.
  function sugHTML(r) {
    var eff = r.ola != null && r.olo != null ? [r.ola, r.olo] : (r.clat != null ? [r.clat, r.clon] : (r.lat != null ? [r.lat, r.lon] : null));
    var d = eff && r.sla != null ? km(eff[0], eff[1], r.sla, r.slo) : null;
    if (d != null && d > farThr()) return '';   // the driver tapped Arrived somewhere else: not a name for this customer
    return '<span class="sug" data-use="' + esc(r.sug) + '" title="Use this name">' + esc(r.sug) + '</span> (' + (r.sugN || 0) + ')';
  }
  function pairHTML(r) {
    if (!isCust(r) || !r.del) return '<span class="muted">No deliveries</span>';
    var parts = [], t = r.del, g = r.g, p = r.p, s = r.s;
    if (g) parts.push(g + ' by name'); if (p) parts.push(p + ' by position'); if (s) parts.push(s + ' by stop'); if (t - g - p - s > 0) parts.push((t - g - p - s) + ' unmatched');
    if ((r.mapped || '').trim() !== '' && g === 0) return '<span class="gpsbad">Name matches 0 of ' + t + ' — check spelling</span> ' + esc(parts.join(', '));
    if (r.stale > 0) return '<span class="gpsbad">' + r.stale + ' of ' + t + ' older than the last change — re-save to re-pair</span>';
    return '<span style="color:#2e8b57">' + esc(parts.join(', ')) + '</span>';
  }

  // ---------- build the unified rows
  function isCust(r) { return r.kind === 'Customer' || r.kind === 'Both'; }
  function buildRows(entities) {
    var out = [], byId = Object.create(null), orig = Object.create(null), done = Object.create(null);
    (entities || []).forEach(function (e) {
      var k = String(e.id || '').trim();
      if (e.type === 'Customer') { if (!byId[k] || (e.status === 'geocoded' && byId[k].status !== 'geocoded')) byId[k] = e; }
      else (orig[k] = orig[k] || []).push(e);
    });
    function one(k, c) {
      var e = byId[k], os = orig[k] || [], x = XREF[k] || {}, dest = !!(c || e), first = os[0] || {};
      var addrs = [];
      if (e) addrs.push({ lbl: 'Delivery', e: e });
      os.forEach(function (o) { addrs.push({ lbl: 'Pickup', e: o }); });
      var st = addrs.some(function (a) { return a.e.status === 'failed'; }) ? 'failed' : addrs.some(function (a) { return a.e.status === 'pending'; }) ? 'pending' : (addrs.length ? 'geocoded' : '');
      var pos = (e && e.lat != null) ? e : os.filter(function (o) { return o.lat != null; })[0] || {};
      var r = { kind: dest ? (os.length ? 'Both' : 'Customer') : 'Origin', hasOrig: os.length > 0, id: k, name: (c && c.name) || (e && e.name) || first.name, city: (c && c.city) || (e && e.city) || first.city,
        addrs: addrs, status: st, region: e && e.region, autoRegion: e && e.autoRegion, lat: pos.lat, lon: pos.lon, query: (addrs[0] || { e: {} }).e.query,
        del: c ? c.del : 0, last: c ? (c.last || '') : '', g: c ? c.g : 0, p: c ? c.p : 0, s: c ? c.s : 0, mapped: c ? c.mapped : '', sug: c && c.sug, sla: c ? c.sla : null, slo: c ? c.slo : null, sugN: c && c.sugN, stale: c ? c.stale : 0,
        ola: c ? c.ola : (x.ola != null ? x.ola : null), olo: c ? c.olo : (x.olo != null ? x.olo : null), gla: c ? c.gla : null, glo: c ? c.glo : null, disp: c ? c.disp : (x.disp || ''), rad: c ? c.rad : null,
        clat: c ? c.clat : null, clon: c ? c.clon : null, csrc: c ? c.csrc : null };
      return r;
    }
    CUST.forEach(function (c) { done[c.id] = 1; out.push(one(c.id, c)); });
    Object.keys(byId).concat(Object.keys(orig)).forEach(function (k) { if (done[k]) return; done[k] = 1; out.push(one(k, null)); });
    PLACES.forEach(function (p) { out.push({ kind: 'Yard', pid: p.id, id: '', name: p.name, mapped: p.geo || '', lat: num(p.lat), lon: num(p.lon), rad: num(p.radius), tmwid: p.tmwid || '', active: String(p.active) !== '0' && p.active !== false }); });
    return out;
  }

  // ---------- table
  var COLS = [
    ['kind', 'Type'], ['id', 'ID'], ['name', 'Name'], ['city', 'City'], ['map', 'Map'], ['status', 'Address'], ['region', 'Region'], ['del', 'Used'], ['last', 'Last used'], ['mapped', 'GPS place name'], ['sug', 'Suggested GPS name'],
    ['rad', 'Radius (m)'], ['ov', 'Override / position (lat, lon)'], ['addrpos', 'Address position'], ['gpspos', 'GPS position'], ['km', 'Km apart'], ['pair', 'GPS pairing'], ['act', '']
  ];
  var TIPS = { del: 'Deliveries to this customer paired with GPS (completed orders)', last: 'Delivery date of the most recent order to this customer (YYYY-MM-DD)', status: 'Whether the street address was geocoded (position found), failed or is still pending', region: 'Ontario operating region for the Origin-Destination Summary (auto from the city/position; change it to override)',
    name: 'The one name shown for this place everywhere. Customers: the Show-as name if set, otherwise the TMW customer name (hover the box to see the TMW name; clear it to go back to the TMW name).',
    mapped: 'Only the match key: the PeopleNet geofence text that identifies this place on a ping (never shown as a name). Customers are matched by position, so leave it blank unless the position match is wrong. Yards: required.',
    rad: 'Metres around the position that count as being at the place (blank = 250 m for customers, 300 m for yards and terminals)', ov: 'Customers: type lat, lon to override a wrong geocoded position. Yards / terminals: the position of the place.', km: 'Distance between the customer position (override if set) and the GPS position. Red = over the far limit.' };
  $('thead').innerHTML = COLS.map(function (c) { return '<th data-k="' + c[0] + '"' + (TIPS[c[0]] ? ' title="' + esc(TIPS[c[0]]) + '"' : '') + '>' + esc(c[1]) + '</th>'; }).join('');

  function isPlace(r) { return r.kind === 'Yard'; }
  function matches(r) {
    var f = state.filter, q = state.q;
    if (f === 'Customer' && !isCust(r)) return false;
    if (f === 'Origin' && !r.hasOrig && r.kind !== 'Origin') return false;
    if (f === 'Yard' && r.kind !== 'Yard') return false;
    if (f === 'failed' && r.status !== 'failed') return false;
    if (f === 'pending' && r.status !== 'pending') return false;
    if (f === 'unmapped' && !(isCust(r) && r.del > 0 && !(r.mapped || '').trim())) return false;
    if (f === 'far') { var d = dist(r); if (d == null || d <= farThr()) return false; }
    if (q && ((r.id || '') + ' ' + (r.name || '') + ' ' + (r.disp || '') + ' ' + (r.city || '') + ' ' + (r.mapped || '') + ' ' + (r.street || '')).toLowerCase().indexOf(q) < 0) return false;
    return true;
  }
  function sortVal(r, k) {
    if (k === 'ov') return r.ola != null ? r.ola : (isPlace(r) && r.lat != null ? r.lat : null);
    if (k === 'km') return dist(r);
    if (k === 'pair') return r.del ? (r.g / r.del) : null;
    if (k === 'addrpos') return r.clat != null ? r.clat : r.lat;
    if (k === 'gpspos') return r.gla;
    if (k === 'name') return r.disp || r.name || '';
    var v = r[k]; return v == null ? '' : v;
  }
  function cmp(a, b) {
    var k = state.sortKey, x = sortVal(a, k), y = sortVal(b, k);
    if ((x === null || x === '') !== (y === null || y === '')) return (x === null || x === '') ? 1 : -1;
    var r = (typeof x === 'number' && typeof y === 'number') ? x - y : String(x).toLowerCase().localeCompare(String(y).toLowerCase(), undefined, { numeric: true });
    return r * state.sortDir;
  }
  function inp(cls, val, extra) { return '<input class="' + cls + '" value="' + esc(val == null ? '' : val) + '" ' + (extra || '') + '>'; }
  function rowHTML(r, i) {
    var place = isPlace(r), d = dist(r), far = d != null && d > farThr();
    var t = '<tr data-i="' + i + '"' + (place && r.active === false ? ' class="off"' : '') + '>';
    t += '<td><span class="badge ' + r.kind + '">' + r.kind + '</span></td>';
    t += '<td>' + (place ? inp('f-tmwid', r.tmwid, 'size="8" maxlength="20" placeholder="TMW ID" title="The TMW company ID of this yard (for example COOBE1). Asset Locations matches the TMW End Company by this ID first, then by the TMW company text." style="text-transform:uppercase"') : esc(r.id)) + '</td>';
    t += '<td>' + (place ? inp('f-name', r.name, 'size="24"') : (!place ? inp('f-disp', r.disp || r.name || '', 'size="28" maxlength="100" title="TMW name: ' + esc(r.name || '') + '"') : esc(r.name))) + '</td>';
    t += '<td>' + (place ? '' : esc(r.city)) + '</td>';
    t += '<td style="white-space:nowrap">' + (place ? '<a class="pmapbtn" style="cursor:pointer; text-decoration:underline" title="Show the saved position and radius on a map">Map</a>' : (isCust(r) && r.del ? '<a class="mapbtn" style="cursor:pointer; text-decoration:underline" title="See this customer on a map with its GPS locations">Map</a>' : '')) + '</td>';
    var tip = (r.addrs || []).map(function (a) { return a.lbl + ': ' + [a.e.street, a.e.city, a.e.province, a.e.postal].filter(Boolean).join(', ') + ' — ' + a.e.status + (a.e.status === 'failed' ? ' (' + (a.e.reason || 'unknown reason') + ')' : ''); }).join('\n');
    t += '<td>' + (place ? '' : (r.status ? '<span class="st ' + r.status + '" title="' + esc(tip) + '">' + r.status + '</span>' + (r.addrs.length > 1 ? ' <span class="muted" title="' + esc(tip) + '">(' + r.addrs.length + ' addresses)</span>' : '') : '<span class="muted">—</span>')) + '</td>';
    if (isCust(r) && r.region) {
      var over = r.region !== r.autoRegion;
      t += '<td><select class="f-region" title="' + (over ? 'manually set (auto: ' + esc(r.autoRegion) + ')' : '') + '"' + (over ? ' style="border-color:#c9762c"' : '') + '>' + DEST_REGIONS.map(function (x) { return '<option' + (x === r.region ? ' selected' : '') + '>' + esc(x) + '</option>'; }).join('') + '</select></td>';
    } else t += '<td><span class="muted">—</span></td>';
    t += '<td>' + (isCust(r) ? r.del : '') + '</td>';
    t += '<td style="white-space:nowrap">' + (isCust(r) && r.last ? esc(r.last) : '') + '</td>';
    if (r.kind === 'Origin') {
      t += '<td></td><td></td><td></td>';
      t += '<td>' + inp('f-ov', llText(r.ola, r.olo), 'size="22" placeholder="lat, lon" maxlength="40"') + '</td>';
      t += '<td>' + (r.lat != null ? fmtLL(r.lat, r.lon) : '<span class="muted">not geocoded</span>') + '</td><td></td><td></td><td></td>';
    } else {
      t += '<td>' + inp('f-geo', r.mapped, 'size="26" list="geoList" maxlength="100"') + '<div class="gmsg"></div></td>';
      t += '<td>' + (!place && r.sug ? sugHTML(r) : '') + '</td>';
      t += '<td>' + (place ? inp('f-rad', r.rad, 'size="5" placeholder="300"') : inp('f-rad', r.rad, 'type="number" min="20" max="5000" step="10" placeholder="250" style="width:68px"')) + '</td>';
      t += '<td>' + (place ? inp('f-ll', llText(r.lat, r.lon), 'size="22" placeholder="lat, lon"') : inp('f-ov', llText(r.ola, r.olo), 'size="22" placeholder="lat, lon" maxlength="40"')) + '</td>';
      t += '<td>' + (place ? '' : (r.clat != null ? '<span title="' + (r.csrc === 'order' ? 'From the order (TMW company position)' : 'From the address (geocoded)') + '">' + fmtLL(r.clat, r.clon) + '</span>' : (r.lat != null ? fmtLL(r.lat, r.lon) : '<span class="muted">not geocoded</span>'))) + '</td>';
      t += '<td>' + (isCust(r) && r.gla != null ? fmtLL(r.gla, r.glo) + (r.ola == null ? '<br><a class="usegps" style="cursor:pointer; font-size:11px; text-decoration:underline" title="Use the GPS position as this customer’s override position">use as override</a>' : '') : '') + '</td>';
      t += '<td' + (far ? ' class="gpsbad"' : '') + '>' + (d != null ? d.toFixed(2) : '') + '</td>';
      t += '<td class="pp">' + (place ? '' : pairHTML(r)) + '</td>';
    }
    if (place) t += '<td style="white-space:nowrap"><button type="button" class="btn" data-a="locate" title="Fill the position from the pings that carry the GPS place name">Position from GPS</button>' + (r.pid ? ' <button type="button" class="btn" data-a="del">Remove</button>' : '') + ' <label title="Active"><input type="checkbox" class="f-active"' + (r.active !== false ? ' checked' : '') + '></label></td>';
    else t += '<td></td>';
    return t + '</tr>';
  }
  var view = [];
  function render() {
    state.q = $('fQ').value.trim().toLowerCase();
    view = ROWS.filter(matches).sort(cmp);
    var show = view.slice(0, state.limit);
    $('locTbl').tBodies[0].innerHTML = show.map(function (r) { return rowHTML(r, ROWS.indexOf(r)); }).join('');
    $('more').style.display = view.length > show.length ? '' : 'none'; $('more').textContent = 'Show more (' + (view.length - show.length).toLocaleString() + ' more)';
    document.querySelectorAll('#thead th').forEach(function (th) { th.classList.toggle('sorted', th.dataset.k === state.sortKey); th.classList.toggle('desc', th.dataset.k === state.sortKey && state.sortDir < 0); });
    strip();
  }
  function strip() {
    var c = { all: ROWS.length, Customer: 0, Origin: 0, Yard: 0, failed: 0, pending: 0, unmapped: 0, far: 0 };
    ROWS.forEach(function (r) { if (isCust(r)) c.Customer++; if (r.hasOrig || r.kind === 'Origin') c.Origin++; if (r.kind === 'Yard') c.Yard++; if (r.status === 'failed') c.failed++; if (r.status === 'pending') c.pending++; if (isCust(r) && r.del > 0 && !(r.mapped || '').trim()) c.unmapped++; var d = dist(r); if (d != null && d > farThr()) c.far++; });
    var L = [['all', 'All'], ['Customer', 'Customers'], ['Origin', 'Origins'], ['Yard', 'Yards / terminals'], ['failed', 'Address failed'], ['pending', 'Address pending'], ['unmapped', 'No GPS name'], ['far', 'Far apart']];
    $('lxStats').innerHTML = L.map(function (x) { return '<div class="stat' + (state.filter === x[0] && !state.q ? ' on' : '') + '" data-f="' + x[0] + '" title="Click to filter"><span class="k">' + x[1] + '</span><span class="v' + (x[0] === 'failed' && c.failed ? ' flag' : '') + '">' + c[x[0]].toLocaleString() + '</span></div>'; }).join('');
  }
  function rerow(tr) { var i = +tr.dataset.i, n = document.createElement('tbody'); n.innerHTML = rowHTML(ROWS[i], i); tr.replaceWith(n.firstChild); strip(); }

  // ---------- events
  $('lxStats').addEventListener('click', function (e) {   // each tile is a quick filter: a click clears the search and sets the view; the lit tile goes back to All
    var c = e.target.closest('.stat'); if (!c) return;
    var was = c.classList.contains('on'); $('fQ').value = ''; state.q = '';
    state.filter = was ? 'all' : c.dataset.f; state.limit = 300; render();
  });
  $('fQ').addEventListener('input', function () { state.limit = 300; render(); });
  $('farKm').addEventListener('change', function () { try { localStorage.setItem('locations_far_km', String(farThr())); } catch (x) {} render(); });
  $('more').addEventListener('click', function () { state.limit += 300; render(); });
  $('thead').addEventListener('click', function (e) { var th = e.target.closest('th'); if (!th || !th.dataset.k || th.dataset.k === 'act') return; if (state.sortKey === th.dataset.k) state.sortDir = -state.sortDir; else { state.sortKey = th.dataset.k; state.sortDir = 1; } render(); });
  function addPlace(kind) { ROWS.unshift({ kind: kind, pid: 0, id: '', name: '', mapped: '', lat: null, lon: null, rad: null, tmwid: '', active: true }); state.filter = kind; $('fQ').value = ''; render(); }
  $('addYard').addEventListener('click', function () { addPlace('Yard'); });

  function postForm(url, fd) { return fetch(url, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); }); }
  function flashNote(msg) {
    var n = document.getElementById('flashNote');
    if (!n) { n = document.createElement('div'); n.id = 'flashNote'; n.style.cssText = 'position:fixed;right:16px;bottom:16px;background:#1f3a5f;color:#fff;padding:8px 14px;border-radius:6px;font-size:13px;z-index:9999;max-width:420px;'; document.body.appendChild(n); }
    n.textContent = msg; n.style.display = 'block'; clearTimeout(n._t); n._t = setTimeout(function () { n.style.display = 'none'; }, 6000);
  }
  function postCust(tr, el, params) {
    var r = ROWS[+tr.dataset.i], body = new URLSearchParams(); body.set('id', r.id);
    Object.keys(params).forEach(function (k) { body.set(k, params[k]); });
    el.disabled = true; el.title = 'Saving…';
    return fetch(SAVE_CUST, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() }).then(function (res) { return res.json(); })
      .then(function (j) {
        if (!j.success) throw new Error(j.error || 'save failed');
        if (j.counts) { r.g = j.counts.g; r.p = j.counts.p; r.s = j.counts.s; r.del = j.counts.t; r.stale = 0; }
        if (j.message) flashNote(j.message + (j.latest && j.latest.Status === 'Failed' ? ' (last re-pair failed: ' + (j.latest.ErrorMessage || 'see queue') + ')' : ''));
        return j;
      }).catch(function (e) { alert('Could not save: ' + e.message); return null; })
      .then(function (j) { el.disabled = false; return j; });
  }
  document.getElementById('locTbl').tBodies[0].addEventListener('change', function (e) {
    var tr = e.target.closest('tr'); if (!tr) return; var r = ROWS[+tr.dataset.i], cl = e.target.classList;
    if (isPlace(r)) {   // existing yards save as soon as a field changes; a new row saves with its Save button
      if (!/(^| )f-/.test(e.target.className)) return;
      var gg = function (c) { return tr.querySelector('.' + c); }, ll3 = gg('f-ll').value.trim(), pp3 = ll3 ? parseLL(ll3) : null;
      if (ll3 && !pp3) { $('err').textContent = 'Enter the position as: latitude, longitude.'; return; }
      var fd3 = new FormData(); fd3.append('id', r.pid); fd3.append('type', r.kind); fd3.append('name', gg('f-name').value); fd3.append('geo', gg('f-geo').value);
      fd3.append('lat', pp3 ? pp3[0] : ''); fd3.append('lon', pp3 ? pp3[1] : ''); fd3.append('radius', gg('f-rad').value); fd3.append('tmwid', gg('f-tmwid').value); fd3.append('active', gg('f-active').checked ? '1' : '0');
      if (!r.pid && (!gg('f-name').value.trim() || (!pp3 && !gg('f-geo').value.trim()))) { $('err').textContent = 'New place: enter a name and a GPS place name or a position \u2014 it saves automatically.'; return; }
      if (tr._saving) { tr._again = e.target; return; }
      tr._saving = true; e.target.disabled = true; $('err').textContent = '';
      postForm(SAVE_PLACE, fd3).then(function (j) {
        if (!j.success) throw new Error(j.error || 'Could not save.');
        if (!r.pid && j.id) r.pid = +j.id;
        r.name = gg('f-name').value; r.mapped = gg('f-geo').value; r.lat = pp3 ? pp3[0] : null; r.lon = pp3 ? pp3[1] : null; r.rad = gg('f-rad').value === '' ? null : +gg('f-rad').value; r.tmwid = gg('f-tmwid').value.toUpperCase(); r.active = gg('f-active').checked;
        e.target.classList.add('saved'); setTimeout(function () { e.target.classList.remove('saved'); }, 900);
        if (typeof flashNote === 'function') flashNote('Saved.');
      }).catch(function (er) { $('err').textContent = er.message || 'Could not save.'; }).then(function () {
        e.target.disabled = false; tr._saving = false;
        if (tr._again) { var nx = tr._again; tr._again = null; nx.dispatchEvent(new Event('change', { bubbles: true })); }   // another field changed mid-save
      });
      return;
    }
    if (cl.contains('f-geo')) { var v = e.target.value.trim(); postCust(tr, e.target, { geo: v }).then(function (j) { if (j) { r.mapped = v; rerow(tr); } }); }
    else if (cl.contains('f-disp')) {
      var dv = e.target.value.trim(); if (dv === (r.name || '').trim()) dv = '';   // same as the TMW name = no Show-as name
      postCust(tr, e.target, { action: 'display', display: dv }).then(function (j) { if (j) { r.disp = dv; e.target.value = dv || r.name || ''; } });
    }
    else if (cl.contains('f-rad')) {
      var v2 = e.target.value.trim();
      if (v2 !== '' && !(/^\d+$/.test(v2) && +v2 >= 20 && +v2 <= 5000)) { alert('Enter a radius from 20 to 5000 metres, or leave it blank for 250.'); e.target.value = r.rad == null ? '' : r.rad; return; }
      postCust(tr, e.target, { action: 'radius', radius: v2 }).then(function (j) { if (j) r.rad = v2 === '' ? null : +v2; });
    } else if (cl.contains('f-ov')) {
      var vv = e.target.value.trim(), ll = parseLL(vv);
      if (vv !== '' && !ll) { alert('Enter the override as: latitude, longitude (for example 43.5448, -80.2482).'); e.target.value = llText(r.ola, r.olo); return; }
      postCust(tr, e.target, { action: 'override', olat: ll ? ll[0] : '', olon: ll ? ll[1] : '' }).then(function (j) { if (j) { r.ola = ll ? ll[0] : null; r.olo = ll ? ll[1] : null; rerow(tr); } });
    } else if (cl.contains('f-region')) {
      var reg = e.target.value; e.target.disabled = true;
      fetch(API + 'region-overrides.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify({ id: r.id, region: reg === r.autoRegion ? '' : reg }) })
        .then(function (x) { return x.json(); }).then(function () { r.region = reg; rerow(tr); }).catch(function (er) { alert('Could not save that region change: ' + er.message); e.target.disabled = false; });
    }
  });
  document.getElementById('locTbl').tBodies[0].addEventListener('click', function (e) {
    var tr = e.target.closest('tr'); if (!tr) return; var r = ROWS[+tr.dataset.i], g = function (c) { return tr.querySelector('.' + c); };
    var s = e.target.closest('.sug'); if (s) { var gi = g('f-geo'); gi.value = s.dataset.use; gi.dispatchEvent(new Event('change', { bubbles: true })); return; }
    var u = e.target.closest('.usegps'); if (u) { var oi = g('f-ov'); oi.value = llText(r.gla, r.glo); oi.dispatchEvent(new Event('change', { bubbles: true })); return; }
    var mb = e.target.closest('.mapbtn'); if (mb) { openMap(r.id, 'Customer ' + r.id + ' — ' + (r.disp || r.name), (g('f-geo').value || '').trim()); return; }
    var pm = e.target.closest('.pmapbtn'); if (pm) { openPlaceMap(tr, r); return; }
    var b = e.target.closest('button[data-a]'); if (!b) return; $('err').textContent = '';
    if (b.dataset.a === 'pmap') { openPlaceMap(tr, r); return; }
    if (b.dataset.a === 'locate') {
      fetch(SAVE_PLACE + '?action=locate&name=' + encodeURIComponent(g('f-geo').value), { credentials: 'same-origin' }).then(function (x) { return x.json(); }).then(function (j) {
        if (j.success) { g('f-ll').value = llText(j.lat, j.lon); if (r.pid) g('f-ll').dispatchEvent(new Event('change', { bubbles: true })); b.title = j.n + ' pings averaged'; } else $('err').textContent = j.error || 'Could not look up the position.';
      }).catch(function () { $('err').textContent = 'Could not look up the position.'; });
      return;
    }
    var fd = new FormData(); fd.append('id', r.pid || 0);
    if (b.dataset.a === 'del') { if (!confirm('Remove this place?')) return; fd.append('action', 'delete'); }
    else {
      var ll2 = g('f-ll').value.trim(), p = ll2 ? parseLL(ll2) : null;
      if (ll2 && !p) { $('err').textContent = 'Enter the position as: latitude, longitude.'; return; }
      fd.append('type', r.kind); fd.append('name', g('f-name').value); fd.append('geo', g('f-geo').value); fd.append('lat', p ? p[0] : ''); fd.append('lon', p ? p[1] : '');
      fd.append('radius', g('f-rad').value); fd.append('tmwid', g('f-tmwid').value); fd.append('active', g('f-active').checked ? '1' : '0');
    }
    postForm(SAVE_PLACE, fd).then(function (j) { if (j.success) location.reload(); else $('err').textContent = j.error || 'Could not save.'; }).catch(function () { $('err').textContent = 'Could not save.'; });
  });

  var xm = null, layer = null;
  function ensureMap() {
    if (!xm) {
      try {
        xm = L.map('xmap').setView([44.4, -78.5], 6);
        var tl = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(xm), loaded = false, swapped = false;
        tl.on('load', function () { loaded = true; });
        tl.on('tileerror', function () { if (loaded || swapped) return false; swapped = true; xm.removeLayer(tl); L.tileLayer('https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png', { subdomains: 'abcd', maxZoom: 19, attribution: '&copy; OpenStreetMap contributors &copy; CARTO' }).addTo(xm); });
      } catch (er) { document.getElementById('mapSum').textContent = 'The map library could not be loaded (' + er.message + ').'; return false; }
    }
    return true;
  }
  function openPlaceMap(tr, r) {
    var g = function (c) { return tr.querySelector('.' + c); }, t = g('f-ll').value.trim(), p = t ? parseLL(t) : null;
    if (!p) { $('err').textContent = t ? 'Enter the position as: latitude, longitude.' : 'This yard has no position yet. Enter one, or use Position from GPS.'; return; }
    var rad = +(g('f-rad').value) || 300, nm = g('f-name').value || 'Yard';
    document.getElementById('mapTitle').textContent = nm + ' \u2014 ' + p[0].toFixed(5) + ', ' + p[1].toFixed(5);
    document.getElementById('mapSum').textContent = 'Pin = the saved position. Circle = the matching radius (' + rad + ' m' + (g('f-rad').value ? '' : ', the default') + '). A ping inside the circle counts as being in this yard.';
    document.getElementById('mapInfo').innerHTML = ''; document.getElementById('mapBack').classList.add('open');
    if (!ensureMap()) return;
    setTimeout(function () { xm.invalidateSize(); }, 50);
    if (layer) { xm.removeLayer(layer); } layer = L.featureGroup().addTo(xm);
    L.marker(p).bindTooltip(esc(nm)).addTo(layer); L.circle(p, { radius: rad, color: '#2e6db4', fillOpacity: .12, weight: 2 }).addTo(layer);
    setTimeout(function () { xm.invalidateSize(); xm.fitBounds(layer.getBounds().pad(0.4), { maxZoom: 17 }); }, 80);
  }
  function openMap(id, title, name) {
    document.getElementById('mapTitle').textContent = title;
    document.getElementById('mapSum').textContent = 'Loading\u2026'; document.getElementById('mapInfo').innerHTML = ''; document.getElementById('mapBack').classList.add('open');
    if (!ensureMap()) return;
    setTimeout(function () { xm.invalidateSize(); }, 50);
    if (layer) { xm.removeLayer(layer); } layer = L.featureGroup().addTo(xm);
    var byLoc = {}, pin = null, picked = null;   // the circles by GPS place name, the customer pin, and the row clicked in the table
    fetch('../../utilization/gps-xref-map.php?id=' + encodeURIComponent(id), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) throw new Error(j.error || 'x');
      var sum = [], on = [], c = j.cons;
      if (c && c.lat != null) { pin = L.marker([c.lat, c.lon]).bindTooltip('Customer: ' + esc(c.name) + '<br>' + esc(c.addr) + '<br>' + c.lat.toFixed(5) + ', ' + c.lon.toFixed(5)).addTo(layer); sum.push('Blue pin = the customer\u2019s ' + (c.ov ? 'OVERRIDE position (' + c.addr + ' is not used)' : (c.src === 'order' ? 'position imported with the orders from TMW (' + c.addr + ')' : 'address, geocoded (' + c.addr + ')')) + '.'); }
      else sum.push('The customer\u2019s address has not been geocoded yet, so there is no address pin.');
      (j.pts || []).forEach(function (p) {
        var hit = name !== '' && p.loc === name; if (hit) on.push(p);
        var cm = L.circleMarker([p.la, p.lo], { radius: 7, color: hit ? '#1b7a3d' : '#c9762c', fillColor: hit ? '#2e8b57' : '#e8964a', fillOpacity: .8, weight: 2 }).bindTooltip(esc(p.loc || '(no name)') + '<br>' + p.la + ', ' + p.lo + '<br>' + esc(p.t) + ' \u00b7 order ' + esc(p.o)).addTo(layer); cm._hit = hit; (byLoc[p.loc || '(no name)'] || (byLoc[p.loc || '(no name)'] = [])).push(cm);
      });
      sum.push((j.pts || []).length ? 'Circles = where the truck\u2019s GPS was at this customer\u2019s recent deliveries (green = GPS place name equals the name in the box' + (name ? ' \u201c' + name + '\u201d' : ' \u2014 empty') + ', orange = a different name).' : 'No GPS pairing yet for this customer: run dbo.RefreshOrderGpsStops.');
      if (c && c.lat != null && (j.pts || []).length) {
        var pts = on.length ? on : j.pts, la = 0, lo = 0; pts.forEach(function (p) { la += p.la; lo += p.lo; }); la /= pts.length; lo /= pts.length;
        var d = km(c.lat, c.lon, la, lo); sum.push((on.length ? 'Named GPS points are ' : 'GPS points are ') + d.toFixed(2) + ' km from the address pin' + (d > farThr() ? ' \u2014 CHECK this mapping.' : ' \u2014 looks right.') + ' (Check limit: ' + farThr() + ' km, set at the top of the page.)');
      }
      document.getElementById('mapSum').textContent = sum.join(' ');
      var g = {}; (j.pts || []).forEach(function (p) { var k = p.loc || '(no name)'; (g[k] || (g[k] = { n: 0, la: 0, lo: 0 })); g[k].n++; g[k].la += p.la; g[k].lo += p.lo; });
      var ih = '<table style="border-collapse:collapse; font-size:12px;"><thead><tr><th style="text-align:left; padding:2px 10px 2px 0;">Location</th><th style="text-align:left; padding:2px 10px;">Latitude</th><th style="text-align:left; padding:2px 10px;">Longitude</th><th style="text-align:left; padding:2px 10px;">GPS points</th></tr></thead><tbody>';
      var keysArr = [];
      ih += '<tr class="mrow" data-k="-1" title="Click to zoom to the customer pin"><td style="padding:2px 10px 2px 0;"><b>Customer address</b></td><td style="padding:2px 10px;">' + (c && c.lat != null ? c.lat.toFixed(5) : 'not geocoded') + '</td><td style="padding:2px 10px;">' + (c && c.lat != null ? c.lon.toFixed(5) : '') + '</td><td></td></tr>';
      Object.keys(g).sort(function (a, b) { return (b === name) - (a === name) || g[b].n - g[a].n; }).forEach(function (k) {
        keysArr.push(k);
        ih += '<tr class="mrow' + (k === name ? ' mname' : '') + '" data-k="' + (keysArr.length - 1) + '" title="Click to zoom to these GPS points and highlight them">'+ '<td style="padding:2px 10px 2px 0;">GPS: ' + esc(k) + '</td><td style="padding:2px 10px;">' + (g[k].la / g[k].n).toFixed(5) + '</td><td style="padding:2px 10px;">' + (g[k].lo / g[k].n).toFixed(5) + '</td><td style="padding:2px 10px;">' + g[k].n + '</td></tr>';
      });
      document.getElementById('mapInfo').innerHTML = ih + '</tbody></table>';
      var styleAll = function () {   // picked = '' none, -1 the customer pin, else the GPS name key; the rest are dimmed so the picked ones stand out
        Object.keys(byLoc).forEach(function (k) { var sel = picked !== null && keysArr[picked] === k;
          byLoc[k].forEach(function (cm) { cm.setStyle(picked === null ? { radius: 7, weight: 2, opacity: 1, fillOpacity: .8 } : sel ? { radius: 10, weight: 3, opacity: 1, fillOpacity: .95 } : { radius: 5, weight: 1, opacity: .35, fillOpacity: .2 }); if (sel) cm.bringToFront(); }); });
        [].forEach.call(document.querySelectorAll('#mapInfo tr.mrow'), function (tr) { tr.classList.toggle('msel', picked !== null && +tr.dataset.k === picked); });
      };
      var fitAll = function () { if (layer.getLayers().length) xm.fitBounds(layer.getBounds().pad(0.3), { maxZoom: 17 }); };
      document.getElementById('mapInfo').onclick = function (e) {
        var tr = e.target.closest('tr.mrow'); if (!tr) return; var k = +tr.dataset.k;
        if (picked === k) { picked = null; styleAll(); fitAll(); return; }   // a second click on the same row goes back to the whole map
        picked = k; styleAll();
        if (k === -1) { if (pin) { xm.setView(pin.getLatLng(), Math.max(xm.getZoom(), 17)); pin.openTooltip(); } return; }
        var ms = byLoc[keysArr[k]] || []; if (!ms.length) return;
        var b = L.featureGroup(ms).getBounds(); if (pin) b.extend(pin.getLatLng());   // keep the customer pin in view to judge the distance
        xm.fitBounds(b.pad(0.4), { maxZoom: 18 });
      };
      xm.invalidateSize();
      if (layer.getLayers().length) xm.fitBounds(layer.getBounds().pad(0.3), { maxZoom: 17 });
    }).catch(function () { document.getElementById('mapSum').textContent = 'The map data could not be loaded.'; });
  }
  document.getElementById('mapClose').addEventListener('click', function () { document.getElementById('mapBack').classList.remove('open'); });
  var mbk = document.getElementById('mapBack'), downOnBack = false;
  mbk.addEventListener('mousedown', function (e) { downOnBack = e.target === mbk; });
  mbk.addEventListener('click', function (e) { if (downOnBack && e.target === mbk) mbk.classList.remove('open'); downOnBack = false; });
  mbk.querySelector('.mapbox').addEventListener('click', function (e) { e.stopPropagation(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') mbk.classList.remove('open'); });



  // ---------- load: render GPS/yard rows straight away, then add address status, region and origins when the Customer Summary data arrives
  ROWS = buildRows([]); render();
  Promise.all([fetch(API + 'rows.php', { credentials: 'same-origin' }), fetch(API + 'geocode-failures.php', { credentials: 'same-origin' }), fetch(API + 'geocode-cache.php', { credentials: 'same-origin' }), fetch(API + 'region-overrides.php', { credentials: 'same-origin' })])
    .then(function (rs) { return Promise.all(rs.map(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })); })
    .then(function (d) {
      var rows = d[0], failures = d[1], cache = d[2], regionOverrides = d[3];
      var entities = buildEntities(rows);
      entities.forEach(function (e) {
        if (cache[e.query]) { e.status = 'geocoded'; e.lat = cache[e.query].lat; e.lon = cache[e.query].lon; }
        else if (failures[e.query]) { e.status = 'failed'; e.reason = failures[e.query].reason || ''; }
        else e.status = 'pending';
        if (e.type === 'Customer') { var pc = cleanPostal(e.postal); e.autoRegion = classifyDestRegion(e.city, e.lat, e.lon, pc.country); e.region = regionOverrides[e.id] || e.autoRegion; }
      });
      try { console.info('Locations: loaded ' + rows.length + ' order rows, ' + entities.length + ' addresses (' + entities.filter(function (x) { return x.type === 'Origin'; }).length + ' pickup)'); } catch (e) {}
      ROWS = buildRows(entities);
      render();
    }).catch(function (e) { $('loadNote').style.display = ''; $('loadNote').textContent = 'The address status could not be loaded (' + e.message + '); the GPS names and yards below are still editable.'; });
})();
</script>
<script>document.body.dataset.page='locations';</script>
<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
