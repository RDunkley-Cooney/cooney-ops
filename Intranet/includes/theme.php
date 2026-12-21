<?php
// Per-user colour theme. The choice is stored per account in dbo.UserTheme (sql/143) and applied to every HTML page by an output
// filter started from require_login() (see auth.php): a <style id="user-theme"> goes in before </head> and a small "Theme" picker next
// to the breadcrumb. Themes work by overriding the shared look (topbar, header band, control groups, buttons, tables) and the shared
// colour variables, so a page that styles itself with other hard-coded colours only partly follows. 'default' (navy and amber) adds no CSS.

const THEME_NAMES = ['default' => 'Classic (navy)', 'a' => 'Soft sky', 'b' => 'Mist and teal', 'd' => 'Warm sand'];

/** Colours of one light theme -> the override stylesheet. */
function theme_css(string $t): string {
    // top = top bar, band = header band, rule = line under the band / highlight, ruleTx = text on the highlight, panel/border = control groups,
    // field = inputs and selects, ink = text, label = small caps labels, seg = idle segmented buttons, segHover, paper = page background
    $T = [
        'a' => ['top' => '#f4f8fc', 'topTx' => '#1b3550', 'topBd' => '#c9dbee', 'band' => '#dce9f6', 'rule' => '#2f74b8', 'ruleTx' => '#ffffff', 'panel' => '#eef5fc', 'border' => '#b6cde6',
                'field' => '#ffffff', 'fieldTx' => '#1b3550', 'label' => '#4a5f78', 'segTx' => '#2c4a6b', 'hover' => '#e3eefa', 'paper' => '#f2f6fb', 'accent' => '#2f74b8', 'soft' => '#e3eefa', 'th' => '#eef5fc', 'stat' => '#f4f8fc'],
        'b' => ['top' => '#ffffff', 'topTx' => '#27343f', 'topBd' => '#dde3e8', 'band' => '#e9eef2', 'rule' => '#1f7f74', 'ruleTx' => '#ffffff', 'panel' => '#f7f9fb', 'border' => '#cfd8df',
                'field' => '#ffffff', 'fieldTx' => '#27343f', 'label' => '#566472', 'segTx' => '#3a4a58', 'hover' => '#e3eceb', 'paper' => '#f3f5f7', 'accent' => '#1f7f74', 'soft' => '#e0f0ee', 'th' => '#e9eef2', 'stat' => '#f3f6f8'],
        'd' => ['top' => '#f7f2e8', 'topTx' => '#3a342a', 'topBd' => '#e4dccb', 'band' => '#f1ebdf', 'rule' => '#f0c27a', 'ruleTx' => '#3a2a05', 'panel' => '#faf7f0', 'border' => '#ddd3bf',
                'field' => '#ffffff', 'fieldTx' => '#3a342a', 'label' => '#6b6253', 'segTx' => '#4a4234', 'hover' => '#f4ead6', 'paper' => '#f6f2e9', 'accent' => '#8a5a14', 'soft' => '#f6ecd9', 'th' => '#f4efe4', 'stat' => '#f4efe4'],
    ];
    if (!isset($T[$t])) return '';
    $c = $T[$t];
    $f = '.controls .columns-btn,.controls .billto-btn,header details.mdd summary,header select,header input[type=text],header input[type=number],.month-select,.unit-select,.asset-search-input,header .text-input';
    return ':root{--paper:' . $c['paper'] . ' !important;--amber:' . $c['rule'] . ' !important;--amber2:' . $c['accent'] . ' !important;--accent:' . $c['accent'] . ' !important;--accent-soft:' . $c['soft'] . ' !important}'
        . '.topbar{background:' . $c['top'] . ' !important;color:' . $c['topTx'] . ' !important;border-bottom:1px solid ' . $c['topBd'] . ' !important}'
        . '.topbar-home,.topbar .breadcrumb,.topbar .breadcrumb a{color:' . $c['topTx'] . ' !important}'
        . '.topbar-user,.topbar-user a,.topbar-user span{color:' . $c['topTx'] . ' !important}'
        . '.topbar-admin-tag{background:' . $c['soft'] . ' !important;color:' . $c['accent'] . ' !important}'
        . 'header:not(.topbar),#reportHeader{background:' . $c['band'] . ' !important;color:' . $c['fieldTx'] . ' !important;border-bottom-color:' . $c['rule'] . ' !important}'
        . '.control-group{background:' . $c['panel'] . ' !important;border-color:' . $c['border'] . ' !important}'
        . '.control-group-label,.date-range-sep{color:' . $c['label'] . ' !important}'
        . '.seg{border-color:' . $c['border'] . ' !important}'
        . '.seg button{background:' . $c['field'] . ' !important;color:' . $c['segTx'] . ' !important;border-color:' . $c['border'] . ' !important}'
        . '.seg button:hover:not(.active){background:' . $c['hover'] . ' !important}'
        . '.seg button.active{background:' . $c['rule'] . ' !important;color:' . $c['ruleTx'] . ' !important}'
        . '.controls .toggle-chip{background:' . $c['field'] . ' !important;color:' . $c['segTx'] . ' !important;border-color:' . $c['border'] . ' !important}'
        . '.controls .toggle-chip.active{background:' . $c['rule'] . ' !important;color:' . $c['ruleTx'] . ' !important}'
        . $f . '{background:' . $c['field'] . ' !important;color:' . $c['fieldTx'] . ' !important;border-color:' . $c['border'] . ' !important}'
        . '.date-range-box{background:' . $c['field'] . ' !important;border-color:' . $c['border'] . ' !important}'
        . '.date-input{background:' . $c['field'] . ' !important;color:' . $c['fieldTx'] . ' !important;border-color:' . $c['border'] . ' !important;color-scheme:light !important}'
        . '.filters-toggle{background:' . $c['field'] . ' !important;color:' . $c['segTx'] . ' !important;border-color:' . $c['border'] . ' !important}'
        . '.pick-btn{background:' . $c['rule'] . ' !important;color:' . $c['ruleTx'] . ' !important}'
        . '.small-btn{background:' . $c['hover'] . ' !important;color:' . $c['fieldTx'] . ' !important}'
        . 'th{background:' . $c['th'] . ' !important}'
        . '#theme-pick select{background:' . $c['field'] . ' !important;color:' . $c['fieldTx'] . ' !important;border-color:' . $c['border'] . ' !important}';
}

/** The shared UI standard (assets/ui-standard.css) as a stylesheet link; the file's change time busts the browser cache. */
function ui_standard_link(): string {
    $f = __DIR__ . '/../assets/ui-standard.css';
    return '<link rel="stylesheet" id="ui-standard" href="' . htmlspecialchars(rtrim(BASE_URL, '/'), ENT_QUOTES, 'UTF-8') . '/assets/ui-standard.css?v=' . (int)@filemtime($f) . '">';
}

/** The signed-in user's theme key ('default' when none saved or the table is missing). Cached in the session. */
function theme_current(): string {
    ensure_session_started();
    if (isset($_SESSION['theme']) && isset(THEME_NAMES[$_SESSION['theme']])) return $_SESSION['theme'];
    $t = 'default';
    try {
        $u = current_user();
        if ($u) {
            $st = get_pdo()->prepare('SELECT Theme FROM dbo.UserTheme WHERE UserID = :u');
            $st->execute([':u' => (int)$u['UserID']]);
            $v = $st->fetchColumn();
            if (is_string($v) && isset(THEME_NAMES[trim($v)])) $t = trim($v);
            $_SESSION['theme'] = $t;
        }
    } catch (Throwable $e) { /* table not there yet: classic */ }
    return $t;
}

/** Output filter: add the theme stylesheet and the picker to an HTML page. Anything that is not a full HTML page is returned untouched. */
function theme_inject(string $buf): string {
    foreach (headers_list() as $h) {
        if (stripos($h, 'content-type:') === 0 && stripos($h, 'html') === false) return $buf;
        if (stripos($h, 'content-disposition:') === 0) return $buf;
    }
    if (stripos($buf, '</head>') === false || strpos($buf, 'id="theme-pick"') !== false) return $buf;
    try { $t = theme_current(); } catch (Throwable $e) { return $buf; }
    // Map / Satellite pill on every Leaflet map: the script goes first in the head and hooks Leaflet the moment it loads, whether the
    // page loads it with a script tag or from its own code.
    if (stripos($buf, 'leaflet') !== false && stripos($buf, 'map-basemap.js') === false) {
        $buf = preg_replace('#<head[^>]*>#i', '$0<script src="' . htmlspecialchars(rtrim(BASE_URL, '/'), ENT_QUOTES, 'UTF-8') . '/assets/map-basemap.js"></script>', $buf, 1) ?? $buf;
    }
    $css = theme_css($t);
    $p = stripos($buf, '</head>'); $buf = substr($buf, 0, $p) . ui_standard_link() . ($css !== '' ? '<style id="user-theme">' . $css . '</style>' : '') . substr($buf, $p);
    // The Customer Summary reports (Lanes, Hotspot, Day Summary) get the standard Date Selections on top of their own date buttons.
    if (strpos($buf, 'id="yearSeg"') !== false && ($b = strripos($buf, '</body>')) !== false) {
        $buf = substr($buf, 0, $b) . '<script src="' . htmlspecialchars(rtrim(BASE_URL, '/'), ENT_QUOTES, 'UTF-8') . '/assets/cs-date-selections.js?v=' . (int)@filemtime(__DIR__ . '/../assets/cs-date-selections.js') . '"></script>' . substr($buf, $b);
    }
    // Reports with a map and Both / Map Only / Table Only buttons get the standard Map > View dropdown (assets/view-select.js).
    if ((strpos($buf, 'id="viewSeg"') !== false || strpos($buf, 'id="pingsViewSeg"') !== false) && strpos($buf, 'id="viewSelect"') === false && ($b = strripos($buf, '</body>')) !== false) {
        $buf = substr($buf, 0, $b) . '<script src="' . htmlspecialchars(rtrim(BASE_URL, '/'), ENT_QUOTES, 'UTF-8') . '/assets/view-select.js?v=' . (int)@filemtime(__DIR__ . '/../assets/view-select.js') . '"></script>' . substr($buf, $b);
    }
    // Reports whose filters are navy tick-list boxes (.cb-list) get the standard white "Label: All" dropdowns (assets/multi-select.js).
    if (strpos($buf, 'class="cb-list"') !== false && strpos($buf, 'multi-select.js') === false && ($b = strripos($buf, '</body>')) !== false) {
        $buf = substr($buf, 0, $b) . '<script src="' . htmlspecialchars(rtrim(BASE_URL, '/'), ENT_QUOTES, 'UTF-8') . '/assets/multi-select.js?v=' . (int)@filemtime(__DIR__ . '/../assets/multi-select.js') . '"></script>' . substr($buf, $b);
    }
    // Driver pick lists: "Last, First", sorted, with a search that matches any part of the name (assets/driver-pick.js).
    if (preg_match('/<select[^>]*(id="(driverSelect|fDrv|fDriver|dcDriver)"|name="(dr|driver|d)")/i', $buf) && ($b = strripos($buf, '</body>')) !== false) {
        $buf = substr($buf, 0, $b) . '<script src="' . htmlspecialchars(rtrim(BASE_URL, '/'), ENT_QUOTES, 'UTF-8') . '/assets/driver-pick.js?v=' . (int)@filemtime(__DIR__ . '/../assets/driver-pick.js') . '"></script>' . substr($buf, $b);
    }
    // Administrators get a small "UI OK / UI: n to check" badge that tests the page against the UI standard (assets/ui-check.js).
    try { $au = current_user(); if ($au && !empty($au['IsAdmin']) && ($b = strripos($buf, '</body>')) !== false) {
        $buf = substr($buf, 0, $b) . '<script src="' . htmlspecialchars(rtrim(BASE_URL, '/'), ENT_QUOTES, 'UTF-8') . '/assets/ui-check.js?v=' . (int)@filemtime(__DIR__ . '/../assets/ui-check.js') . '"></script>' . substr($buf, $b);
    } } catch (Throwable $e) { /* the check is optional */ }
    if (defined('NOTES_VIEWER')) return $buf;
    // The picker is offered on the Intranet main page only; the chosen theme still applies everywhere.
    $self = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '';
    if ($self === '' || $self !== (realpath(__DIR__ . '/../index.php') ?: '-')) return $buf;
    $opts = ''; foreach (THEME_NAMES as $k => $n) $opts .= '<option value="' . $k . '"' . ($k === $t ? ' selected' : '') . '>' . htmlspecialchars($n, ENT_QUOTES, 'UTF-8') . '</option>';
    $url = htmlspecialchars(rtrim(BASE_URL, '/') . '/theme-save.php', ENT_QUOTES, 'UTF-8');
    $pick = '<span id="theme-pick" style="margin-left:12px;font:inherit;font-size:12.5px;vertical-align:middle"><label style="opacity:.85">Theme </label>'
          . '<select aria-label="Colour theme" style="font:inherit;font-size:12px;padding:2px 4px;border-radius:4px;border:1px solid #8a97a8;background:#fff;color:#1b2430" '
          . 'onchange="var s=this;var f=new FormData();f.append(\'theme\',s.value);fetch(\'' . $url . '\',{method:\'POST\',body:f,credentials:\'same-origin\'}).then(function(){location.reload()});">' . $opts . '</select></span>';
    $pos = strpos($buf, 'class="breadcrumb"');
    $end = $pos === false ? false : strpos($buf, '</nav>', $pos);
    if ($end !== false) { $end += 6; return substr($buf, 0, $end) . $pick . substr($buf, $end); }
    $b = strripos($buf, '</body>');
    if ($b === false) return $buf;
    return substr($buf, 0, $b) . '<div style="position:fixed;right:12px;bottom:10px;z-index:9999;background:rgba(255,255,255,.92);border:1px solid #c5ccd6;border-radius:6px;padding:3px 8px">' . $pick . '</div>' . substr($buf, $b);
}

/** Start the output filter once per request (GET pages only; JSON endpoints never reach here). */
function theme_start(): void {
    if (!empty($GLOBALS['__theme_ob'])) return;
    if (defined('API_ENDPOINT') && API_ENDPOINT) return;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    $GLOBALS['__theme_ob'] = true;
    ob_start('theme_inject');
}
