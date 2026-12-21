<?php
/**
 * Driver Log -- one driver's ELD log for one day, from dbo.vPSDriverLog (Platform Science): every status change with start, end, duration, truck and city,
 * a 24-hour bar like the paper log, hours per status, and the notes on each change (dbo.PSDutyAnnotation). Display only, not an official HOS record.
 * The ELD test login is left out. Until Platform Science switches the stream on the view is empty: "No data yet".
 */
require __DIR__ . '/../../includes/functions.php';
require __DIR__ . '/../../includes/gps-latest.php';
require_page_access('telematics-driver-log');

$listOf = function ($k) { $v = $_GET[$k] ?? []; $v = is_array($v) ? $v : [$v]; $o = []; foreach ($v as $x) { $x = trim((string)$x); if ($x !== '' && !in_array($x, $o, true)) $o[] = $x; } return array_slice($o, 0, 200); };
$selTerms = $listOf('terminal'); $selDrvs = $listOf('driver');
$MAXDRV = 60;
$vd = function ($s) { $d = DateTime::createFromFormat('Y-m-d', (string)$s); return $d && $d->format('Y-m-d') === $s ? $s : null; };
$today = date('Y-m-d');
$from = $vd($_GET['from'] ?? '') ?: $today; $to = $vd($_GET['to'] ?? '') ?: $from;
if ($to < $from) { $x = $from; $from = $to; $to = $x; }
$MAXDAYS = 31; $capped = false;
if ((strtotime($to) - strtotime($from)) / 86400 >= $MAXDAYS) { $to = date('Y-m-d', strtotime($from) + ($MAXDAYS - 1) * 86400); $capped = true; }
$presets = [
    'today' => ['Today', $today, $today],
    'yesterday' => ['Yesterday', date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
    'thisweek' => ['This Week', date('Y-m-d', strtotime('monday this week')), $today],
    'thismonth' => ['This Month', date('Y-m-01'), $today],
    'thisyear' => ['This Year', date('Y-01-01'), $today],
    'lastyear' => ['Last Year', date('Y-01-01', strtotime('-1 year')), date('Y-12-31', strtotime('-1 year'))],
];
$activePreset = ''; foreach ($presets as $k => $p) if ($p[1] === $from && $p[2] === $to) { $activePreset = $k; break; }
if ($activePreset === '' && isset($_GET['preset'], $presets[$_GET['preset']])) { $from = $presets[$_GET['preset']][1]; $to = $presets[$_GET['preset']][2]; $activePreset = $_GET['preset']; }
$drivers = []; $terminals = []; $termOf = []; $byDrv = []; $evs = []; $gpsLast = []; $listed = []; $capDrv = false; $notes = []; $err = null; $viewOk = false; $nowTxt = date('Y-m-d H:i:s');
try {
    $pdo = get_pdo();
    $viewOk = (bool)$pdo->query("SELECT OBJECT_ID('dbo.vPSDriverLog', 'V')")->fetchColumn();
    if ($viewOk) {
        $nowTxt = (string)$pdo->query("SELECT CONVERT(varchar(19), GETDATE(), 120)")->fetchColumn() ?: $nowTxt;
        // Terminal of each driver, as on Driver Reports (dbo.PNetDriverData); skipped quietly when it can't be matched
        try {
            foreach ($pdo->query("SELECT DISTINCT DriverIDAlpha AS u, Terminal AS t FROM dbo.PNetDriverData WHERE DriverIDAlpha IS NOT NULL AND DriverIDAlpha <> '' AND Terminal IS NOT NULL AND Terminal <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) { $termOf[strtoupper(trim((string)$r['u']))] = trim((string)$r['t']); $terminals[trim((string)$r['t'])] = 1; }
            ksort($terminals, SORT_NATURAL | SORT_FLAG_CASE);
        } catch (Throwable $e) { }
        foreach ($pdo->query("SELECT DriverUsername AS u, MAX(DriverFirstName) AS fn, MAX(DriverLastName) AS ln FROM dbo.vPSDriverLog GROUP BY DriverUsername ORDER BY MAX(DriverLastName), MAX(DriverFirstName)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (preg_match('/eld\s*test/i', $r['fn'] . ' ' . $r['ln'] . ' ' . $r['u'])) continue;
            $u = trim((string)$r['u']);
            $drivers[] = ['u' => $u, 'name' => trim(trim((string)$r['ln']) . ', ' . trim((string)$r['fn']), ' ,'), 't' => $termOf[strtoupper($u)] ?? ''];
        }
        // Who is listed: the drivers picked, else every driver of the terminals picked (terminal first, then driver)
        $inTerm = function ($d) use ($selTerms) { return !$selTerms || in_array($d['t'], $selTerms, true); };
        $shownAll = array_values(array_filter($drivers, $inTerm));
        $pickedSet = array_flip($selDrvs);
        $picked = array_values(array_filter($shownAll, function ($d) use ($pickedSet) { return isset($pickedSet[$d['u']]); }));
        $listed = $picked ?: $shownAll;   // nothing picked = All (up to the first $MAXDRV drivers), as on the GPS reports
        if (count($listed) > $MAXDRV) { $listed = array_slice($listed, 0, $MAXDRV); $capDrv = true; }
        $gpsLast = $listed ? gps_latest($pdo, array_column($listed, 'u'), 'DriverIDAlpha') : [];
        if ($listed) {
            $inList = implode(',', array_map(function ($d) use ($pdo) { return $pdo->quote($d['u']); }, $listed));
            $st = $pdo->prepare("SELECT DriverUsername AS u, ChangeID AS id, CONVERT(varchar(10), LogDate, 120) AS day, RecordKind AS kind, Status AS st, StatusLabel AS lbl, CONVERT(varchar(19), EffectiveAtLocal, 120) AS s, CONVERT(varchar(19), EndAtLocal, 120) AS e,
                    DurationMinutes AS mins, PowerUnit AS unit, OdometerMiles AS odo, City AS city, StateCode AS prov, LocationType AS lt, AnnotationCount AS nn, IsEdit AS ed
                FROM dbo.vPSDriverLog WHERE DriverUsername IN ($inList) AND CONVERT(varchar(10), LogDate, 120) BETWEEN :a AND :b ORDER BY EffectiveAtLocal, ChangeID");
            $st->execute([':a' => date('Y-m-d', strtotime($from) - 86400), ':b' => $to]); // one day earlier: a status that began the evening before carries into the first day
            $all = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($all as $r) $byDrv[trim((string)$r['u'])][$r['day']][] = $r;
            $ids = array_values(array_filter(array_map(function ($r) { return (int)$r['nn'] > 0 ? (int)$r['id'] : 0; }, $all)));
            foreach (array_chunk($ids, 500) as $ch) {
                foreach ($pdo->query("SELECT ParentChangeID AS id, CONVERT(varchar(19), CreatedAtLocal, 120) AS at, [Text] AS tx, OriginatorFirstName AS fn, OriginatorLastName AS ln, OriginatorUserType AS ty
                    FROM dbo.PSDutyAnnotation WHERE ParentChangeID IN (" . implode(',', $ch) . ") ORDER BY CreatedAtLocal")->fetchAll(PDO::FETCH_ASSOC) as $n) $notes[(string)$n['id']][] = $n;
            }
            // Every truck login / logout of these drivers in the dates (dbo.PSLogin; LoginInitiated is left out)
            try {
                foreach ($pdo->query("SELECT DriverUsername AS u, EventType AS ev, CONVERT(varchar(19), EffectiveAtLocal, 120) AS at, PowerUnit AS unit, OdometerMiles AS odo, City AS city, StateCode AS prov
                    FROM dbo.PSLogin WHERE DriverUsername IN ($inList) AND EventType IN ('Login', 'Logout')
                      AND EffectiveAtLocal >= '" . $from . "' AND EffectiveAtLocal < DATEADD(day, 1, '" . $to . "') ORDER BY EffectiveAtLocal")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $evs[strtoupper(trim((string)$r['u']))][substr((string)$r['at'], 0, 10)][] = ['in' => $r['ev'] === 'Login', 'at' => $r['at'], 'unit' => trim((string)$r['unit']), 'odo' => $r['odo'],
                        'where' => trim(trim((string)$r['city']) . (trim((string)$r['prov']) !== '' ? ', ' . trim((string)$r['prov']) : ''), ' ,')];
                }
            } catch (Throwable $e) { }
        }
    }
} catch (Throwable $e) { $err = safe_err($e); }
$shown = array_values(array_filter($drivers, function ($d) use ($selTerms) { return !$selTerms || in_array($d['t'], $selTerms, true); }));
$colors = ['Driving' => '#2f9e5a', 'On' => '#3b78c4', 'SleeperBerth' => '#7e4cc0', 'Off' => '#b9bfc9'];
$labelOf = ['Driving' => 'Driving', 'On' => 'On duty', 'SleeperBerth' => 'Sleeper berth', 'Off' => 'Off duty'];
$nowTs = strtotime($nowTxt);
$hm = function ($m) { $m = (int)round($m); return intdiv($m, 60) . ' h ' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT) . ' m'; };
$dur = function ($m) { if ($m === null) return ''; $m = (int)$m; return $m >= 60 ? intdiv($m, 60) . ' h ' . ($m % 60) . ' m' : $m . ' m'; };
$breadcrumb = '<a href="' . BASE_URL . '/telematics/">Telematics Reports</a> / Driver Log';
$days = []; for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) $days[] = date('Y-m-d', $t);
// Rows for a day's bar: the day's own plus the previous day's closed statuses (the part after midnight is kept, the rest is cut by $dayCalc)
$barRows = function (array $dd, string $day) { $prev = date('Y-m-d', strtotime($day) - 86400); $o = $dd[$day] ?? []; foreach ($dd[$prev] ?? [] as $r) if ($r['kind'] === 'Status' && $r['e'] && substr((string)$r['e'], 0, 10) >= $day) array_unshift($o, $r); return $o; };
// One day of one driver: the bar segments and the minutes in each status (a status that runs past midnight is cut at the day boundary)
$dayCalc = function (array $rows, string $day) use ($colors, $labelOf, $nowTs) {
    $t0 = strtotime($day . ' 00:00:00'); $t1 = $t0 + 86400; $mins = ['Driving' => 0, 'On' => 0, 'SleeperBerth' => 0, 'Off' => 0]; $segs = [];
    foreach ($rows as $r) {
        if ($r['kind'] !== 'Status' || !isset($colors[$r['st']])) continue;
        $s0 = max($t0, strtotime($r['s'])); $e0 = $r['e'] ? strtotime($r['e']) : max($nowTs, $s0); $e0 = min($t1, $e0);
        if ($e0 <= $s0) continue;
        $segs[] = ['st' => $r['st'], 'a' => ($s0 - $t0) / 864, 'w' => ($e0 - $s0) / 864, 'tip' => $labelOf[$r['st']] . ' ' . date('H:i', $s0) . ' - ' . ($e0 >= $t1 ? '24:00' : date('H:i', $e0))];
        $mins[$r['st']] += ($e0 - $s0) / 60;
    }
    return [$t0, $segs, $mins];
};
// One bar across all the days: day 1's 24 hours, then day 2's, and so on, with a divider and a date under each day
$rangeBar = function (array $days, array $calc, array $evl = []) use ($colors) { $n = count($days); if ($n < 2) return ''; $w = 100 / $n;
    $o = '<div class="dbar" style="margin:8px 0 0">';
    foreach ($days as $k => $day) { foreach ($calc[$day][1] as $g) $o .= '<i title="' . h(date('D M j', strtotime($day)) . ' ' . $g['tip']) . '" style="left:' . round($k * $w + $g['a'] * $w / 100, 3) . '%;width:' . round($g['w'] * $w / 100, 3) . '%;background:' . $colors[$g['st']] . '"></i>'; }
    for ($k = 1; $k < $n; $k++) $o .= '<u style="position:absolute;top:-3px;bottom:-3px;width:0;border-left:2px solid #1b2430;left:' . round($k * $w, 3) . '%"></u>';
    foreach ($days as $k => $day) foreach ($evl[$day] ?? [] as $le) { $p = $k * $w + (strtotime($le['at']) - strtotime($day . ' 00:00:00')) / 864 * $w / 100;
        $o .= '<u title="' . h(($le['in'] ? 'Login ' : 'Logout ') . substr($le['at'], 11, 5) . ($le['unit'] !== '' ? ' (truck ' . $le['unit'] . ')' : '')) . '" style="position:absolute;top:-3px;bottom:-3px;width:0;border-left:3px solid ' . ($le['in'] ? '#0a7d2c' : '#c0392b') . ';left:' . round($p, 3) . '%"></u>'; }
    $o .= '</div><div class="ticks" style="height:18px">';
    foreach ($days as $k => $day) $o .= '<span style="left:' . round(($k + .5) * $w, 3) . '%">' . h(date('D M j', strtotime($day))) . '</span>';
    return $o . '</div>'; };
$lbl = function (array $sel, string $all, array $nameOf = []) { if (!$sel) return $all; $n = array_map(function ($x) use ($nameOf) { return $nameOf[$x] ?? $x; }, $sel); return count($n) <= 2 ? implode(', ', $n) : count($n) . ' selected'; };
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Driver Log</title>
<?php require __DIR__ . '/../../maintenance/_style.php'; ?>
<?php require __DIR__ . '/../_filters.php'; ?>
<style>
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;} td.n,th.n{text-align:right; font-variant-numeric:tabular-nums;}
  .btn{padding:5px 12px; border:1px solid #c5ccd6; background:#fff; border-radius:6px; font-size:12px; cursor:pointer; text-decoration:none; color:inherit; display:inline-block;}
  .dbar{position:relative; height:34px; background:#f1f3f6; border:1px solid #c5ccd6; border-radius:4px; margin:6px 0 0;}
  .dbar i{position:absolute; top:0; bottom:0;} .ticks{position:relative; height:16px; font-size:10px; color:var(--muted);} .ticks span{position:absolute; transform:translateX(-50%);}
  .leg{display:flex; flex-wrap:wrap; gap:6px 18px; font-size:12px; margin:8px 0 14px;} .leg b{display:inline-block; width:11px; height:11px; border-radius:2px; vertical-align:-1px; margin-right:5px;}
  .sp{display:inline-block; font-size:11px; font-weight:600; padding:1px 9px; border-radius:10px; background:#e6e8ec; color:#5b6472;}
  .sp.LoggedIn{background:#d4f0dc; color:#0a7d2c;} .sp.LoggedOut{background:#f8dcd8; color:#b3261e;} .sp.Driving{background:#dcefe3; color:#1f6b3a;} .sp.On{background:#e3eefa; color:#1f4f8f;} .sp.SleeperBerth{background:#ece3f7; color:#5b2f91;}
  details.mdd{position:relative;} details.mdd summary{cursor:pointer; list-style:none; width:100%; box-sizing:border-box; background:#fff; color:#1b2430; border:1px solid #33507a; border-radius:6px; padding:5px 22px 5px 8px; font:11.5px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; position:relative;}
  details.mdd summary::-webkit-details-marker{display:none;} details.mdd summary:after{content:'\25BE'; position:absolute; right:7px; top:5px;}
  .mddl{position:absolute; z-index:50; top:100%; left:0; margin-top:2px; min-width:100%; max-height:300px; overflow:auto; background:#fff; border:1px solid #cdd3dc; border-radius:6px; box-shadow:0 4px 14px rgba(0,0,0,.18); padding:4px 0;}
  .mddl label{display:flex; align-items:center; gap:7px; padding:4px 12px; color:#1b2430; font:12px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; white-space:nowrap; cursor:pointer;} .mddl label:hover{background:#f0f4fa;}
  tr.dr{cursor:pointer;} tr.dr:hover td{background:#eef3fa;} tr.dr td:first-child:before{content:'\25B8'; display:inline-block; width:14px; color:var(--muted);} tr.dr.open td:first-child:before{content:'\25BE';} tr.dr.open td{background:#e8eff9;}
  tr.dd>td{padding:0 0 10px; background:#fff;} tr.dd[hidden]{display:none;}
  table.fx{table-layout:fixed; width:100%;} table.fx td,table.fx th{overflow:hidden; text-overflow:ellipsis;}
  .dayh .car{cursor:pointer; display:inline-block; width:14px; color:var(--muted);} .dayh .car:before{content:'\25BE';} .day.col .dayh .car:before{content:'\25B8';} .dayh{user-select:none;}
  .day.col .dleg,.day.col .dtab{display:none;} .day.col .ticks{margin-bottom:6px;}
  .xg{width:20px; height:20px; padding:0; margin-right:6px; border:1px solid #c5ccd6; background:#fff; border-radius:4px; cursor:pointer; vertical-align:middle; font-size:11px; line-height:1;} .xg:before{content:'\25B8';} .sr.xo .xg:before{content:'\25BE';} .sr.xo td{background:#eef3fa;}
  tr.gx td{padding:4px 12px 10px 34px; background:#f7f9fc;} .gxw{max-height:340px; overflow:auto;} table.gxt{table-layout:fixed; width:100%;} table.gxt td{overflow:hidden; text-overflow:ellipsis; white-space:nowrap;} table.gxt th,table.gxt td{padding:2px 10px; font-size:12px;} td.gl{font-size:12px;}
  .mapb{margin-left:10px; padding:2px 12px; font-size:11px; border:1px solid #c5ccd6; background:#fff; border-radius:5px; cursor:pointer;} .mapb.on{background:#0e1a2e; color:#fff; border-color:#0e1a2e;}
  .dmap{position:relative; margin:6px 16px 4px; height:360px; border:1px solid #c5ccd6; border-radius:6px;} .dmap[hidden]{display:none;} .mapctl{position:absolute; z-index:1000; top:10px; right:10px; display:flex; box-shadow:0 1px 4px rgba(0,0,0,.3);} .mapctl button{background:#fff; color:#17212B; border:0; border-right:1px solid #cdd3dc; padding:5px 11px; font-size:11.5px; cursor:pointer;} .mapctl button.active{background:#c9762c; color:#fff; font-weight:700;}
  .seg{display:flex; border:1px solid #33507a; border-radius:6px; overflow:hidden;}
  .seg button{
    background:var(--navy2); color:#d8dee8; border:none; padding:6px 12px; font-size:11.5px;
    cursor:pointer; letter-spacing:.02em; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; border-right:1px solid #33507a;
  }
  .seg button:last-child{border-right:none;}
  .seg button.active{background:var(--amber); color:#241300; font-weight:700;}
  .seg button:hover:not(.active){background:#243f66;}
  .asset-search-results{display:none; position:absolute; top:calc(100% + 6px); left:0; z-index:900; background:#fff; border:1px solid #d7d2c3; border-radius:8px; box-shadow:0 6px 20px rgba(18,35,61,0.28); width:260px; max-height:320px; overflow-y:auto;}
  .asset-search-results.open{display:block;}
  .asset-result-item{padding:8px 12px; border-bottom:1px solid #d7d2c3; cursor:pointer;}
  .asset-result-item:last-child{border-bottom:none;} .asset-result-item:hover{background:#f2f0e8;}
  .asset-result-name{font-weight:700; font-size:12px; color:#12233d;} .asset-result-meta{font-size:10.5px; color:#6b7686; margin-top:1px;}
  .asset-result-empty{padding:10px 12px; font-size:11px; color:#6b7686; font-style:italic;}
  .pad{padding:14px 16px 0;} tr.note td{background:#f7f9fc; font-size:12px; padding-left:34px;}
</style>
</head>
<body>
<div id="app">
  <div class="topbar"><a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a><nav class="breadcrumb"><?= $breadcrumb ?></nav></div>
  <header id="reportHeader">
    <button type="button" class="filters-toggle" id="filtersToggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>
    <form method="get" class="controls" id="f">
      <div class="control-group" style="width:400px; max-width:100%">
        <div style="display:flex; align-items:center; justify-content:space-between; width:100%; gap:8px;">
          <span class="control-group-label">Asset Selections</span>
          <a href="?" style="color:var(--amber); font-size:9px; text-transform:uppercase; letter-spacing:.05em; text-decoration:underline;" title="Back to no driver and all terminals">Reset</a>
        </div>
        <div class="control-group-row" style="display:grid; grid-template-columns:1fr 1fr; gap:6px; align-items:start; width:100%">
          <details class="mdd" id="termDd"><summary title="Terminals (tick one or more)">Terminal: <?= h($lbl($selTerms, 'All')) ?></summary>
            <div class="mddl"><?php foreach (array_keys($terminals) as $t): ?><label><input type="checkbox" name="terminal[]" value="<?= h($t) ?>"<?= in_array($t, $selTerms, true) ? ' checked' : '' ?>> <?= h($t) ?></label><?php endforeach; ?></div></details>
          <details class="mdd" id="drvDd"><summary title="Drivers (tick one or more)">Driver: <?= h($lbl($selDrvs, 'All', array_column($drivers, 'name', 'u'))) ?></summary>
            <div class="mddl"><input type="text" id="drvSearch" class="text-input" placeholder="Search driver&hellip;" autocomplete="off" style="width:calc(100% - 16px); margin:2px 8px 4px">
              <?php foreach ($shown as $d): ?><label data-s="<?= h(strtolower($d['name'] . ' ' . $d['u'])) ?>"><input type="checkbox" name="driver[]" value="<?= h($d['u']) ?>"<?= in_array($d['u'], $selDrvs, true) ? ' checked' : '' ?>> <?= h($d['name']) ?> (<?= h($d['u']) ?>)</label><?php endforeach; ?></div></details>
          <div style="grid-column:1 / -1; position:relative"><input type="text" id="asSearch" class="text-input" placeholder="Search driver&hellip;" autocomplete="off" style="width:100%; box-sizing:border-box"><div id="asRes" class="asset-search-results"></div></div>
        </div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Date Selections</span>
        <div class="control-group-row"><select id="dateSel" class="month-select" style="width:100%; max-width:none;">
          <option value="custom"<?= $activePreset === '' ? ' selected' : '' ?>>Custom Range</option>
          <?php foreach ($presets as $k => $p): ?><option value="<?= h($k) ?>" data-from="<?= h($p[1]) ?>" data-to="<?= h($p[2]) ?>"<?= $k === $activePreset ? ' selected' : '' ?>><?= h($p[0]) ?></option><?php endforeach; ?>
        </select></div>
        <div class="control-group-row"><div class="date-range-box"><input type="date" class="date-input" name="from" value="<?= h($from) ?>"><span class="date-range-sep">to</span><input type="date" class="date-input" name="to" value="<?= h($to) ?>"></div></div>
      </div>
      <div class="control-group" id="unitsGroup" style="align-items:stretch">
        <span class="control-group-label" style="text-align:left; font-weight:700">Units</span>
        <div style="display:flex; align-items:center; justify-content:space-between; gap:12px"><span class="control-group-label" style="min-width:62px; text-align:left">Distance</span><div class="seg" id="distSeg"><button type="button" data-u="mi" class="active">Miles</button><button type="button" data-u="km">Km</button></div></div>
        <div style="display:flex; align-items:center; justify-content:space-between; gap:12px"><span class="control-group-label" style="min-width:62px; text-align:left">Speed</span><div class="seg" id="spdSeg"><button type="button" data-u="mph" class="active">Mph</button><button type="button" data-u="kmh">Km/h</button></div></div>
      </div>
    </form>
  </header>
  <div class="body"><div class="table-wrap">
  <?php if ($err): ?><div class="load-error"><strong>Couldn't load the driver log.</strong><br><?= h($err) ?></div>
  <?php elseif (!$viewOk || !$drivers): ?><div class="empty-state">No data yet. Platform Science has not switched the duty status stream on.</div>
  <?php elseif (!$listed): ?><div class="empty-state">Pick one or more terminals and/or drivers (Today is shown by default).</div>
  <?php else: ?>
    <?php if ($capped): ?><div class="pad muted small">Showing the first <?= $MAXDAYS ?> days of the range; narrow the dates to see others.</div><?php endif; ?>
    <?php if (count($days) > 1):
        $gt = ['Driving' => 0, 'On' => 0, 'SleeperBerth' => 0, 'Off' => 0]; $gDays = 0;
        foreach ($listed as $dv) { $dd0 = $byDrv[$dv['u']] ?? []; foreach ($days as $dy) if (!empty($dd0[$dy])) $gDays++; foreach ($days as $day0) foreach ($dayCalc($barRows($dd0, $day0), $day0)[2] as $k => $m) $gt[$k] += $m; }
    ?>
    <div class="pad"><div class="leg" style="margin:0 0 12px; padding:8px 12px; background:#f1f3f6; border:1px solid #c5ccd6; border-radius:6px; align-items:center">
      <span><strong><?= h(date('M j', strtotime($from))) ?> &ndash; <?= h(date('M j, Y', strtotime($to))) ?></strong> (<?= count($days) ?> days)</span>
      <span><?= count($listed) ?> driver<?= count($listed) > 1 ? 's' : '' ?></span><span><?= (int)$gDays ?> driver-days logged</span>
      <?php foreach ($labelOf as $k => $l): ?><span><b style="background:<?= $colors[$k] ?>"></b><?= h($l) ?>: <strong><?= h($hm($gt[$k])) ?></strong></span><?php endforeach; ?>
    </div></div>
    <?php endif; ?>
    <table class="fx"><colgroup><col style="width:15%"><col style="width:9%"><col style="width:9%"><col style="width:10%"><col style="width:10%"><col style="width:10%"><col style="width:10%"><col style="width:10%"><col style="width:17%"></colgroup><thead><tr><th>Driver</th><th>Username</th><th>Terminal</th><th class="n">Days logged</th><th class="n">Driving</th><th class="n">On duty</th><th class="n">Sleeper</th><th class="n">Off duty</th><th title="Latest GPS point of the driver: location and time (Platform Science one-minute data, else PeopleNet)">Last GPS</th></tr></thead><tbody>
    <?php foreach ($listed as $di => $dv):
        $u = $dv['u']; $dd = $byDrv[$u] ?? []; $tot = ['Driving' => 0, 'On' => 0, 'SleeperBerth' => 0, 'Off' => 0]; $calc = [];
        foreach ($days as $day) { $calc[$day] = $dayCalc($barRows($dd, $day), $day); foreach ($calc[$day][2] as $k => $m) $tot[$k] += $m; }
        $one = count($listed) === 1;
    ?>
      <tr class="dr<?= $one ? ' open' : '' ?>" data-t="d<?= $di ?>"><td><b><?= h($dv['name'] !== '' ? $dv['name'] : $u) ?></b></td><td><?= h($u) ?></td><td><?= h($dv['t']) ?></td><td class="n"><?= count(array_filter($days, function ($x) use ($dd) { return !empty($dd[$x]); })) ?></td>
        <?php foreach ($tot as $m): ?><td class="n"><?= $m > 0 ? h($hm($m)) : '<span class="muted">-</span>' ?></td><?php endforeach; ?><?php $g = $gpsLast[strtoupper($u)] ?? null; ?><td title="<?= $g ? h($g['loc'] . ' (' . $g['at'] . ')') : '' ?>"><?= $g ? h(($g['loc'] !== '' ? $g['loc'] . ' · ' : '') . (substr($g['at'], 0, 10) === date('Y-m-d') ? substr($g['at'], 11, 5) : substr($g['at'], 5, 11))) : '' ?></td></tr>
      <tr class="dd" id="d<?= $di ?>" data-drv="<?= h($u) ?>"<?= $one ? '' : ' hidden' ?>><td colspan="9">
    <?php $evl = $evs[strtoupper($u)] ?? []; ?>
    <?php if (count($days) > 1): ?>
    <div class="pad"><div class="leg" style="margin:6px 0 0; padding:8px 12px; background:#f1f3f6; border:1px solid #c5ccd6; border-radius:6px; align-items:center">
      <span><strong>All <?= count($days) ?> days combined</strong> &middot; <?= h($dv['name'] !== '' ? $dv['name'] : $u) ?></span><span><?= $dl = count(array_filter($days, function ($x) use ($dd) { return !empty($dd[$x]); })) ?> day<?= $dl === 1 ? '' : 's' ?> logged</span>
      <?php foreach ($labelOf as $k => $l): ?><span><b style="background:<?= $colors[$k] ?>"></b><?= h($l) ?>: <strong><?= h($hm($tot[$k])) ?></strong></span><?php endforeach; ?>
    </div><?= $rangeBar($days, $calc, $evl) ?></div>
    <?php endif; ?>
    <?php foreach ($days as $day):
        $rows = $dd[$day] ?? []; [$t0, $segs, $mins] = $calc[$day];
        if (!empty($evl[$day])) { foreach ($evl[$day] as $le) $rows[] = ['id' => 0, 'day' => $day, 'kind' => 'Evt', 'st' => $le['in'] ? 'LoggedIn' : 'LoggedOut', 'lbl' => $le['in'] ? 'Login' : 'Logout', 's' => $le['at'], 'e' => null, 'mins' => null, 'unit' => $le['unit'], 'odo' => $le['odo'], 'city' => $le['where'], 'prov' => '', 'lt' => '', 'nn' => 0, 'ed' => 0];
            // Same minute: login first, then on duty, then driving / yard move, then the rest (off duty), and the logout always last (a driver goes off duty before logging out of the truck)
            $ord = function ($r) { return $r['kind'] === 'Evt' ? ($r['st'] === 'LoggedOut' ? 4 : 0) : ($r['st'] === 'On' ? 1 : (($r['st'] === 'Driving' || preg_match('/move|conveyance/i', (string)$r['lbl'])) ? 2 : 3)); };
            usort($rows, function ($x, $y) use ($ord) { return strcmp(substr((string)$x['s'], 0, 16), substr((string)$y['s'], 0, 16)) ?: ($ord($x) <=> $ord($y)) ?: strcmp((string)$x['s'], (string)$y['s']); }); }
        // Distance driven in a status = the next odometer reading of the same truck minus its own
        $rows = array_values($rows); $dist = [];
        foreach ($rows as $i => $r0) {
            $dist[$i] = null; if ($r0['kind'] !== 'Status' || $r0['odo'] === null) continue;
            for ($j = $i + 1; $j < count($rows); $j++) { if ($rows[$j]['odo'] !== null && trim((string)$rows[$j]['unit']) === trim((string)$r0['unit'])) { $dd0 = (float)$rows[$j]['odo'] - (float)$r0['odo']; if ($dd0 >= 0 && $dd0 < 2000) $dist[$i] = $dd0; break; } }
        }
    ?>
    <div class="day">
    <div class="pad dayh" style="margin-top:6px"><?php if (count($days) > 1): ?><span class="car" title="Collapse to just the bar"></span> <?php endif; ?><b><?= h(date('l, F j, Y', $t0)) ?></b> <button type="button" class="mapb" data-day="<?= h($day) ?>" title="Show this day's GPS route on a map">Map</button></div>
    <div class="dmap" hidden></div>
    <?php if (!$rows && !$segs): ?><div class="pad muted small" style="padding-bottom:10px">No log entries.</div><?php else: ?>
    <div class="pad">
      <div class="dbar"><?php foreach ($segs as $g): ?><i title="<?= h($g['tip']) ?>" style="left:<?= round($g['a'], 3) ?>%;width:<?= round($g['w'], 3) ?>%;background:<?= $colors[$g['st']] ?>"></i><?php endforeach; ?><?php foreach ($evl[$day] ?? [] as $le): $lp = (strtotime($le['at']) - $t0) / 864; ?><u title="<?= h(($le['in'] ? 'Login' : 'Logout') . ' ' . substr($le['at'], 11, 5) . ($le['unit'] !== '' ? ' (truck ' . $le['unit'] . ')' : '')) ?>" style="position:absolute;top:-4px;bottom:-4px;width:0;left:<?= round($lp, 3) ?>%;border-left:3px solid <?= $le['in'] ? '#0a7d2c' : '#c0392b' ?>"></u><?php endforeach; ?></div>
      <div class="ticks"><?php foreach ([0, 3, 6, 9, 12, 15, 18, 21, 24] as $hr): ?><span style="left:<?= $hr / 24 * 100 ?>%"><?= $hr ?></span><?php endforeach; ?></div>
      <div class="leg dleg"><?php foreach ($labelOf as $k => $l): ?><span><b style="background:<?= $colors[$k] ?>"></b><?= h($l) ?>: <strong><?= h($hm($mins[$k])) ?></strong></span><?php endforeach; ?></div>
    </div>
    <?php if ($rows): ?>
    <table class="fx dtab"><colgroup><col style="width:14%"><col style="width:8%"><col style="width:8%"><col style="width:9%"><col style="width:8%"><col style="width:10%"><col style="width:9%"><col style="width:16%"><col style="width:18%"></colgroup><thead><tr><th>Status</th><th>Start</th><th>End</th><th class="n">Duration</th><th>Truck</th><th class="n odh" data-l="Log odometer" title="The odometer reading recorded on the driver log at the start of this status (not the GPS odometer shown on the GPS points)">Log odometer</th><th class="n dsh" data-l="Log distance" title="Distance driven in this status by the driver log: the next log odometer reading of the same truck minus this one">Log distance</th><th>Nearest city</th><th title="Where the truck was on the GPS at the start of this status (Platform Science one-minute data, else PeopleNet)">GPS location</th></tr></thead><tbody>
    <?php foreach ($rows as $ri => $r): $isSt = $r['kind'] === 'Status'; ?>
      <?php $canX = $r['kind'] !== 'Evt' && trim((string)$r['unit']) !== '' && $r['s']; ?>
      <tr class="sr"<?= $canX ? ' data-id="' . h((string)$r['id']) . '" data-u="' . h(trim((string)$r['unit'])) . '" data-a="' . h((string)$r['s']) . '" data-b="' . h((string)$r['e']) . '"' : '' ?>><td><?= $canX ? '<button type="button" class="xg" title="Show the GPS points for this time range" aria-label="Show the GPS points for this time range"></button>' : '' ?><span class="sp <?= h($r['st']) ?>"><?= h($r['lbl']) ?></span><?= (int)$r['ed'] ? ' <span class="muted small" title="This change replaced an earlier one (edited on the log)">edited</span>' : '' ?></td>
        <td class="nw"><?= h(substr((string)$r['s'], 11, 5)) ?></td><td class="nw"><?= $r['e'] ? h(substr((string)$r['e'], 11, 5)) : ($r['kind'] === 'Evt' ? '' : '<span class="muted">now</span>') ?></td>
        <td class="n"><?= $isSt ? h($dur($r['mins'])) : '' ?></td><td><?= h($r['unit']) ?></td><td class="n odc"<?= $r['odo'] !== null ? ' data-mi="' . h((string)(float)$r['odo']) . '"' : '' ?>><?= $r['odo'] !== null ? h(number_format((float)$r['odo'])) : '' ?></td>
        <td class="n dsc"<?= ($dist[$ri] ?? null) !== null ? ' data-mi="' . h((string)$dist[$ri]) . '"' : '' ?>><?= ($dist[$ri] ?? null) !== null ? h(number_format($dist[$ri], 1)) : '' ?></td>
        <td><?= h(trim(trim((string)$r['city']) . (trim((string)$r['prov']) !== '' ? ', ' . trim((string)$r['prov']) : ''), ' ,')) ?><?= $r['lt'] === 'Manual' ? ' <span class="muted small">(manual)</span>' : '' ?><?= (int)$r['nn'] > 0 ? ' <span class="muted small">&middot; ' . (int)$r['nn'] . ' note' . ((int)$r['nn'] > 1 ? 's' : '') . '</span>' : '' ?></td><td class="gl" data-id="<?= h((string)$r['id']) ?>"></td></tr>
      <?php foreach ($notes[(string)$r['id']] ?? [] as $n): ?>
      <?php $on = trim(trim((string)$n['fn']) === trim((string)$n['ln']) ? (string)$n['fn'] : trim((string)$n['fn']) . ' ' . trim((string)$n['ln'])); ?>
      <tr class="note"><td colspan="9">&#8627; <?= h(substr((string)$n['at'], 0, 16)) ?> &middot; <b><?= h($on !== '' ? $on : 'System') ?></b><?= $n['ty'] !== '' && $n['ty'] !== null ? ' <span class="muted">(' . h($n['ty']) . ')</span>' : '' ?>: <?= h($n['tx']) ?></td></tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <?php endif; ?>
    </div>
    <?php endforeach; ?>
      </td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
  </div></div>
</div>
<script>
(function () {
<?php readfile(__DIR__ . '/../../maintenance/_common.js'); ?>

  var f = document.getElementById('f');
  document.getElementById('dateSel').addEventListener('change', function () { var o = this.options[this.selectedIndex]; if (!o.dataset.from) return; f.elements.from.value = o.dataset.from; f.elements.to.value = o.dataset.to; f.submit(); });
  f.elements.from.addEventListener('change', function () { if (!f.elements.to.value || f.elements.to.value < f.elements.from.value) f.elements.to.value = f.elements.from.value; f.submit(); });
  f.elements.to.addEventListener('change', function () { f.submit(); });
  // Terminal / Driver tick lists: the page reloads when a list is closed after a change
  var dirty = false;
  f.querySelectorAll('details.mdd input[type=checkbox]').forEach(function (c) { c.addEventListener('change', function () { dirty = true; }); });
  function closeAll(except) { f.querySelectorAll('details.mdd').forEach(function (d) { if (d !== except) d.open = false; }); }
  f.querySelectorAll('details.mdd').forEach(function (d) { d.addEventListener('toggle', function () { if (d.open) closeAll(d); else if (dirty && !f.querySelector('details.mdd[open]')) { dirty = false; f.submit(); } }); });
  document.addEventListener('click', function (e) { if (!e.target.closest('details.mdd')) closeAll(null); });
  // Units: Miles/Km for the odometer, Mph/Km/h for the GPS points (display only; remembered in this browser)
  var UN = { d: 'mi', s: 'mph' };
  try { UN.d = localStorage.getItem('dlDist') === 'km' ? 'km' : 'mi'; UN.s = localStorage.getItem('dlSpd') === 'kmh' ? 'kmh' : 'mph'; } catch (e) {}
  function applyUnits(root) {
    root = root || document;
    root.querySelectorAll('td.odc[data-mi]').forEach(function (td) { var v = parseFloat(td.dataset.mi); td.textContent = isNaN(v) ? '' : Math.round(UN.d === 'km' ? v * 1.60934 : v).toLocaleString('en-US'); });
    root.querySelectorAll('td[data-mph]').forEach(function (td) { var v = parseFloat(td.dataset.mph); td.textContent = isNaN(v) ? '' : Math.round(UN.s === 'kmh' ? v * 1.60934 : v); });
    root.querySelectorAll('th.sph').forEach(function (th) { th.textContent = UN.s === 'kmh' ? 'km/h' : 'mph'; });
    root.querySelectorAll('td.odp[data-mi], td.dsc[data-mi]').forEach(function (td) { var v = parseFloat(td.dataset.mi); td.textContent = isNaN(v) ? '' : (UN.d === 'km' ? v * 1.60934 : v).toLocaleString('en-US', { minimumFractionDigits: 1, maximumFractionDigits: 1 }); });
    root.querySelectorAll('th.dsh').forEach(function (th) { th.textContent = 'Log distance' + (UN.d === 'km' ? ' (km)' : ''); });
    root.querySelectorAll('th.odh').forEach(function (th) { th.textContent = (th.dataset.l || 'GPS odometer') + (UN.d === 'km' ? ' (km)' : ''); });
  }
  function setSeg(id, key, store, val) {
    UN[key] = val; try { localStorage.setItem(store, val); } catch (e) {}
    document.querySelectorAll('#' + id + ' button').forEach(function (b) { b.classList.toggle('active', b.dataset.u === val); });
    applyUnits(document);
  }
  document.getElementById('distSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) setSeg('distSeg', 'd', 'dlDist', b.dataset.u); });
  document.getElementById('spdSeg').addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) setSeg('spdSeg', 's', 'dlSpd', b.dataset.u); });
  setSeg('distSeg', 'd', 'dlDist', UN.d); setSeg('spdSeg', 's', 'dlSpd', UN.s);
  // Search box under the two lists: pick a driver and the page reloads with that driver ticked
  var ALLDRV = <?= json_encode(array_map(function ($d) { return [$d['u'], $d['name']]; }, $drivers)) ?>, asI = document.getElementById('asSearch'), asR = document.getElementById('asRes');
  asI.addEventListener('input', function () {
    var q = asI.value.trim().toLowerCase(); if (!q) { asR.classList.remove('open'); return; }
    var h = ALLDRV.filter(function (d) { return (d[1] + ' ' + d[0]).toLowerCase().indexOf(q) >= 0; }).slice(0, 10);
    asR.innerHTML = h.length ? h.map(function (d) { return '<div class="asset-result-item" data-u="' + esc2(d[0]) + '"><div class="asset-result-name">' + esc2(d[1] ? d[1] + ' (' + d[0] + ')' : d[0]) + '</div><div class="asset-result-meta">Driver</div></div>'; }).join('') : '<div class="asset-result-empty">No matches</div>';
    asR.classList.add('open');
  });
  asR.addEventListener('click', function (e) {
    var it = e.target.closest('.asset-result-item'); if (!it) return;
    var cb = Array.prototype.filter.call(f.querySelectorAll('input[name="driver[]"]'), function (c) { return c.value === it.dataset.u; })[0];
    if (cb) { cb.checked = true; } else { var hi = document.createElement('input'); hi.type = 'hidden'; hi.name = 'driver[]'; hi.value = it.dataset.u; f.appendChild(hi); }
    f.submit();
  });
  document.addEventListener('click', function (e) { if (!asI.parentNode.contains(e.target)) asR.classList.remove('open'); });
  var srch = document.getElementById('drvSearch');
  srch.addEventListener('input', function () { var q = srch.value.trim().toLowerCase(); document.querySelectorAll('#drvDd label').forEach(function (l) { l.hidden = q !== '' && l.dataset.s.indexOf(q) < 0; }); });
  srch.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  // Collapse a day to just its bar (multi-day views)
  document.querySelectorAll('.dayh .car').forEach(function (c) { c.addEventListener('click', function () { var d = c.closest('.day'); d.classList.toggle('col'); c.title = d.classList.contains('col') ? 'Show the table' : 'Collapse to just the bar'; }); });
  // GPS location at the start of each status (loaded when a driver is opened) and the GPS points of a status (loaded when its button is clicked)
  var RANGE = <?= json_encode([$from, $to]) ?>;
  function loadLocs(dd) {
    if (dd.dataset.locs) return; dd.dataset.locs = '1';
    var u = dd.dataset.drv; if (!u) return;
    fetch('gps-data.php?mode=locs&d=' + encodeURIComponent(u) + '&from=' + RANGE[0] + '&to=' + RANGE[1], { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (m) {
      dd.querySelectorAll('td.gl').forEach(function (td) { var t = m[td.dataset.id]; if (t) td.textContent = t; });
    }).catch(function () {});
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('.xg'); if (!b) return;
    var tr = b.closest('tr.sr'), nx = tr.nextElementSibling;
    while (nx && nx.classList.contains('note')) nx = nx.nextElementSibling;
    if (nx && nx.classList.contains('gx')) { nx.hidden = !nx.hidden; tr.classList.toggle('xo', !nx.hidden); return; }
    var g = document.createElement('tr'); g.className = 'gx'; g.innerHTML = '<td colspan="9"><span class="muted small">Loading the GPS points&hellip;</span></td>';
    var last = tr; while (last.nextElementSibling && last.nextElementSibling.classList.contains('note')) last = last.nextElementSibling;
    last.parentNode.insertBefore(g, last.nextSibling); tr.classList.add('xo');
    fetch('gps-data.php?mode=range&u=' + encodeURIComponent(tr.dataset.u) + '&a=' + encodeURIComponent(tr.dataset.a) + '&b=' + encodeURIComponent(tr.dataset.b), { credentials: 'same-origin' }).then(function (r) { return r.text(); })
      .then(function (h) { g.firstChild.innerHTML = h; applyUnits(g); }).catch(function () { g.firstChild.textContent = 'The GPS points could not be loaded.'; });
  });
  document.querySelectorAll('tr.dd').forEach(function (dd) { var d = dd.dataset.drv; if (d && !dd.hidden) loadLocs(dd); });
  // Map button of a day: the driver's GPS route for that log day (Leaflet loads on first use)
  var leafletP = null;
  function loadLeaflet() {
    if (window.L) return Promise.resolve();
    if (leafletP) return leafletP;
    leafletP = new Promise(function (ok, bad) {
      var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.css'; document.head.appendChild(l);
      var sc = document.createElement('script'); sc.src = '<?= BASE_URL ?>/assets/vendor/leaflet/leaflet.js'; sc.onload = ok; sc.onerror = bad; document.head.appendChild(sc);
    });
    return leafletP;
  }
  function esc2(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('.mapb'); if (!b) return;
    var box = b.closest('.dayh').nextElementSibling; if (!box || !box.classList.contains('dmap')) return;
    if (!box.hidden) { box.hidden = true; b.classList.remove('on'); return; }
    box.hidden = false; b.classList.add('on');
    if (box.dataset.done) { if (box._map) box._map.invalidateSize(); return; }
    box.dataset.done = '1'; box.innerHTML = '<div class="muted small" style="padding:12px">Loading the map&hellip;</div>';
    var drv = b.closest('tr.dd').dataset.drv;
    Promise.all([loadLeaflet(), fetch('gps-data.php?mode=track&d=' + encodeURIComponent(drv) + '&day=' + b.dataset.day, { credentials: 'same-origin' }).then(function (r) { return r.json(); })]).then(function (res) {
      var j = res[1], pts = j.pts || [];
      if (!pts.length) { box.innerHTML = '<div class="muted small" style="padding:12px">No GPS points for this driver on ' + esc2(b.dataset.day) + (j.error ? ' (could not be read).' : '.') + '</div>'; box.dataset.done = ''; return; }
      box.innerHTML = '';
      var m = L.map(box, { zoomControl: false }); box._map = m; L.control.zoom({ position: 'bottomright' }).addTo(m);
      // Same look as the Telematics GPS reports: street / satellite, blue trail, green Start and red Stop markers, dots with the same popup
      var street = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { subdomains: 'abc', attribution: '&copy; OpenStreetMap contributors', maxZoom: 19 }).addTo(m), sat = null;
      var ll = pts.map(function (p) { return [p[0], p[1]]; }), dots = L.layerGroup().addTo(m);
      if (ll.length > 1) L.polyline(ll, { color: '#2c5f8a', weight: 3, opacity: 0.65, lineJoin: 'round' }).addTo(m);
      function popup(p, ev) {
        var rw = function (k, v) { return '<div style="font-size:11.5px; margin:2px 0;"><b>' + k + ':</b> ' + (v == null || v === '' ? '&mdash;' : v) + '</div>'; };
        return '<div style="font-family:-apple-system,BlinkMacSystemFont,&quot;Segoe UI&quot;,Roboto,Helvetica,Arial,sans-serif;"><div style="font-family:inherit; font-weight:700; font-size:14px; color:#12233d; margin-bottom:4px;">Unit ' + esc2(p[5]) + '</div>'
          + (ev ? '<div style="font-size:11.5px; margin:2px 0;"><b>Event:</b> <span style="color:' + (ev === 'Start' ? '#2c6e46' : '#a8362f') + '; font-weight:700;">' + ev + '</span></div>' : '')
          + rw('Driver', esc2(p[7])) + rw('Time', esc2(b.dataset.day + ' ' + p[2])) + rw('Speed', p[3] != null ? (UN.s === 'kmh' ? Math.round(p[3] * 1.60934) + ' km/h' : p[3] + ' mph') : '') + rw('Ignition', esc2(p[6])) + rw('Location', esc2(p[4])) + '</div>';
      }
      pts.forEach(function (p, i) {
        var ev = i === 0 ? 'Start' : (i === pts.length - 1 ? 'Stop' : '');
        var o = ev === 'Start' ? { radius: 7, weight: 2, color: '#2c6e46', fillColor: '#3f8f5f', fillOpacity: 0.9 } : ev === 'Stop' ? { radius: 7, weight: 2, color: '#a8362f', fillColor: '#c1443f', fillOpacity: 0.9 } : { radius: 4, weight: 1, color: '#1c3457', fillColor: '#6fa8d8', fillOpacity: 0.85 };
        L.circleMarker([p[0], p[1]], o).bindPopup(popup(p, ev)).addTo(ev ? m : dots);
      });
      var ctl = document.createElement('div'); ctl.className = 'seg mapctl';
      ctl.innerHTML = '<button data-m="street" class="active">Map</button><button data-m="sat">Satellite</button><button data-m="dots" class="active" title="Show or hide the GPS points">Points</button>';
      box.appendChild(ctl); L.DomEvent.disableClickPropagation(ctl);
      ctl.addEventListener('click', function (ev) {
        var t = ev.target.closest('button'); if (!t) return; var k = t.dataset.m;
        if (k === 'dots') { var on = t.classList.toggle('active'); if (on) dots.addTo(m); else m.removeLayer(dots); return; }
        ctl.querySelectorAll('button[data-m=street],button[data-m=sat]').forEach(function (x) { x.classList.toggle('active', x === t); });
        if (k === 'sat') { if (!sat) sat = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { attribution: 'Tiles &copy; Esri', maxZoom: 19 }); m.removeLayer(street); sat.addTo(m); sat.bringToBack(); }
        else { if (sat) m.removeLayer(sat); street.addTo(m); street.bringToBack(); }
      });
      m.fitBounds(L.latLngBounds(ll).pad(0.15)); setTimeout(function () { m.invalidateSize(); }, 50);
    }).catch(function () { box.innerHTML = '<div class="muted small" style="padding:12px">The map could not be loaded.</div>'; box.dataset.done = ''; });
  });
  // Click a driver row to open or close that driver's log
  document.querySelectorAll('tr.dr').forEach(function (r) { r.addEventListener('click', function () { var d = document.getElementById(r.dataset.t); d.hidden = !d.hidden; r.classList.toggle('open', !d.hidden); if (!d.hidden) loadLocs(d); }); });
})();
</script>
</body>
</html>
