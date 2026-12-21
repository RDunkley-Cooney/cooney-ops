<?php
/**
 * Odometer Check (current trucks only, per the Vehicle Assets list) -- one row per truck meter showing whether its
 * odometer history in TMT (TMWAMS.dbo.VIEW_METERREADING) looks right (OK) or needs a look (Check). Click a unit to see
 * every reading with its own OK / reason. The PM reports add up RELREADING (the miles TMT "counted" per reading), so one
 * bad entry inflates Utilization. Read-only. A meter needs a Check when its counted miles are far from the meter's latest
 * reading, or any of its readings is flagged:
 *   Big jump        miles counted for one reading is at least the Jump setting
 *   Reset counted   type C ("change"/restart) reading that TMT counted as miles (counted = the whole reading)
 *   Backwards       reading lower than the one before it, or negative miles counted
 *   Counted <> change  type S reading where miles counted differs from (reading - previous reading)
 *   Too fast        counted miles divided by days since the previous reading is over the Miles/day setting
 *   Long gap        no reading for 180+ days and the miles counted are 10,000+ (catch-up on one day)
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('maintenance-odometer-exceptions');
require __DIR__ . '/../_asset.php';

$loadError = null; $meterRows = []; $detail = []; $detailUnit = ''; $recon = [];
$meters = ['ECM', 'ODOMETER', 'HUB METER'];
$sel = isset($_GET['m']) ? array_values(array_intersect((array)$_GET['m'], $meters)) : ['ECM', 'ODOMETER'];
if (!$sel) $sel = ['ECM', 'ODOMETER'];
$jump = max(1000, min(1000000, (int)($_GET['jump'] ?? 20000)));
$perDay = max(100, min(10000, (int)($_GET['perday'] ?? 1000)));
$tol = max(10, min(100000, (int)($_GET['tol'] ?? 1000)));
$within = max(0, min(1000000, (int)($_GET['within'] ?? 5000)));   // counted vs latest reading within this = OK, whatever else is flagged
$since = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['since'] ?? '')) ? $_GET['since'] : date('Y-m-d', strtotime('-4 years'));
$unitQ = trim((string)($_GET['unit'] ?? ''));
if (strlen($unitQ) > 20) $unitQ = substr($unitQ, 0, 20);
$detailUnit = trim((string)($_GET['u'] ?? ''));
if (strlen($detailUnit) > 20) $detailUnit = substr($detailUnit, 0, 20);
$own = in_array($_GET['own'] ?? '', ['company', 'broker'], true) ? $_GET['own'] : '';   // '' = both
$status = in_array($_GET['status'] ?? '', ['check', 'ok'], true) ? $_GET['status'] : '';
$reasons = ['Big jump', 'Reset counted', 'Backwards', 'Counted <> change', 'Too fast', 'Long gap'];

/** The reasons one reading is flagged (empty = OK). $r needs Counted, READING, PrevReading, Gap, ReadType. */
$flags = function (array $r) use ($jump, $perDay, $tol) {
    $rd = (float)$r['READING']; $c = (float)$r['Counted'];
    $prev = $r['PrevReading'] === null ? null : (float)$r['PrevReading'];
    $gap = $r['Gap'] === null ? null : (int)$r['Gap'];
    $type = strtoupper(trim((string)$r['ReadType']));
    $why = [];
    if ($c >= $jump) $why[] = 'Big jump';
    if ($type === 'C' && $prev !== null && $c >= 1000) $why[] = 'Reset counted';
    if (($prev !== null && $rd < $prev && $type !== 'C') || $c < 0) $why[] = 'Backwards';
    if ($type !== 'C' && $prev !== null && abs($c - ($rd - $prev)) > $tol) $why[] = 'Counted <> change';
    if ($gap !== null && $gap > 0 && $c >= 1000 && $c / $gap > $perDay) $why[] = 'Too fast';
    if ($gap !== null && $gap >= 180 && $c >= 10000) $why[] = 'Long gap';
    return $why;
};

try {
    $pdo = get_pdo();
    // Current trucks only: tractors that are Active in dbo.VehicleAssetInfo (its Number is e.g. 2003; TMT writes 2003T),
    // plus any unit marked Include on Missing Assets, minus any marked Exclude. Trailers are not in this report.
    $current = []; $owned = [];
    foreach ($pdo->query("SELECT LTRIM(RTRIM(Number)) AS Number, Active, LTRIM(RTRIM(Owned)) AS Owned FROM dbo.VehicleAssetInfo")->fetchAll(PDO::FETCH_ASSOC) as $a) {
        if ($a['Active'] === null || (int)$a['Active'] !== 0) {
            $n = strtoupper($a['Number']); $current[$n] = true; $current[$n . 'T'] = true;
            $ow = (string)$a['Owned']; $owned[$n] = $owned[$n . 'T'] = $ow;
        }
    }
    $exc = [];
    foreach ($pdo->query("SELECT LTRIM(RTRIM(Unit)) AS Unit, Decision FROM dbo.AssetExceptions")->fetchAll(PDO::FETCH_ASSOC) as $e) $exc[strtoupper($e['Unit'])] = $e['Decision'];
    $isCurrent = function ($unit) use ($current, $exc, $owned, $own) {
        $k = strtoupper(trim($unit));
        $d = $exc[$k] ?? null;
        if (substr($k, -2) === 'TK') return false;   // tank trailers have no odometer to check; an Include for the other Maintenance reports must not bring them in here
        if ($d === 'Exclude') return false;
        // Company / Broker comes from Owned on the Vehicle Assets page; a unit with no asset row only shows under Both.
        if ($own !== '' && stripos($owned[$k] ?? '', $own) !== 0) return false;
        return isset($current[$k]) || $d === 'Include';
    };
    $inList = "'" . implode("','", $sel) . "'";   // values come from the fixed list above
    $mk = function ($unitFilter) use ($inList) {
        return "
        SELECT m.METERRDGID AS Id, RTRIM(u.UNITNUMBER) AS Unit, m.UMETERID, RTRIM(m.METERTYPE) AS MeterType,
               m.READDAY, m.READNUM, m.READING, RTRIM(m.READTYPE) AS ReadType, m.RELREADING, RTRIM(m.ORDERNUM) AS WO,
               RTRIM(COALESCE(m.MODIFIEDBY, m.CREATEDBY)) AS EnteredBy,
               LAG(m.READING)  OVER (PARTITION BY m.UMETERID ORDER BY m.READDAY, m.READNUM, m.METERRDGID) AS PrevReading,
               LAG(m.READDAY)  OVER (PARTITION BY m.UMETERID ORDER BY m.READDAY, m.READNUM, m.METERRDGID) AS PrevDay
        FROM TMWAMS.dbo.VIEW_METERREADING m
        JOIN TMWAMS.dbo.UNITS u ON u.UNITID = m.UNITID
        WHERE RTRIM(m.METERTYPE) IN ($inList)
          AND ISNULL(RTRIM(m.READTYPE), '') <> 'I'" . $unitFilter;   // type I = Ignored in TMT: counted as 0, so left out of every check
    };
    $cols = "x.Id, x.Unit, x.MeterType, CONVERT(varchar(10), x.READDAY, 120) AS D, x.READNUM, x.READING, x.ReadType,
             x.RELREADING AS Counted, x.WO, x.EnteredBy, x.PrevReading, DATEDIFF(day, x.PrevDay, x.READDAY) AS Gap";

    if ($detailUnit !== '') {
        // One truck: every reading since the date, each marked OK or with the reasons it is flagged.
        $detailUnit = strtoupper($detailUnit);
        $base = $mk(" AND u.UNITNUMBER = " . $pdo->quote($detailUnit));
        $st = $pdo->query("SELECT $cols FROM ($base) x ORDER BY x.MeterType, x.READDAY DESC, x.READNUM DESC, x.Id DESC");   // whole history: the reconciliation needs it; the list below is cut by Readings since
        if (!$isCurrent($detailUnit)) throw new RuntimeException($detailUnit . ' is not a current truck on the Vehicle Assets page.');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $why = $flags($r);
            // Reconciliation per meter: counted - latest = (first reading counted - first reading) + sum of every later reading's
            // (counted - change). Done before the Show filter so it always covers the whole history since the date.
            $mt = trim((string)$r['MeterType']);
            if (!isset($recon[$mt])) $recon[$mt] = ['first' => null, 'firstReading' => null, 'firstCounted' => null, 'rest' => 0.0, 'n' => 0, 'firstDate' => null];
            if ($r['PrevReading'] === null) {
                $recon[$mt]['first'] = (float)$r['Counted'] - (float)$r['READING'];
                $recon[$mt]['firstReading'] = (float)$r['READING']; $recon[$mt]['firstCounted'] = (float)$r['Counted']; $recon[$mt]['firstDate'] = $r['D'];
            } else {
                $ex = (float)$r['Counted'] - ((float)$r['READING'] - (float)$r['PrevReading']);
                $recon[$mt]['rest'] += $ex;
                if (abs($ex) >= 1) $recon[$mt]['n']++;
            }
            if ($r['D'] < $since) continue;
            if ($status === 'check' && !$why) continue;
            if ($status === 'ok' && $why) continue;
            $gap = $r['Gap'] === null ? null : (int)$r['Gap'];
            $detail[] = ['meter' => trim((string)$r['MeterType']), 'date' => $r['D'], 'reading' => (float)$r['READING'],
                'prev' => $r['PrevReading'] === null ? null : (float)$r['PrevReading'], 'type' => strtoupper(trim((string)$r['ReadType'])),
                'counted' => (float)$r['Counted'], 'gap' => $gap, 'perday' => ($gap !== null && $gap > 0) ? round((float)$r['Counted'] / $gap) : null,
                'wo' => trim((string)$r['WO']), 'by' => trim((string)$r['EnteredBy']), 'why' => $why, 'ignored' => false, 'id' => (int)$r['Id'],
                'extra' => (float)$r['Counted'] - ((float)$r['READING'] - ($r['PrevReading'] === null ? 0.0 : (float)$r['PrevReading'])),
                'firstRow' => $r['PrevReading'] === null];
        }
        // Ignored readings (type I): shown greyed so the history is complete, never flagged and not part of the checks.
        if ($status === '') {
            $ig = $pdo->query("SELECT m.METERRDGID AS Id, RTRIM(m.METERTYPE) AS MeterType, CONVERT(varchar(10), m.READDAY, 120) AS D, m.READING,
                    RTRIM(m.ORDERNUM) AS WO, RTRIM(COALESCE(m.MODIFIEDBY, m.CREATEDBY)) AS EnteredBy
                FROM TMWAMS.dbo.VIEW_METERREADING m JOIN TMWAMS.dbo.UNITS u ON u.UNITID = m.UNITID
                WHERE RTRIM(m.METERTYPE) IN ($inList) AND RTRIM(m.READTYPE) = 'I' AND u.UNITNUMBER = " . $pdo->quote($detailUnit) . "
                  AND m.READDAY >= '" . $since . "'");
            foreach ($ig->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $detail[] = ['meter' => trim((string)$r['MeterType']), 'date' => $r['D'], 'reading' => (float)$r['READING'], 'prev' => null, 'type' => 'I',
                    'counted' => 0.0, 'gap' => null, 'perday' => null, 'wo' => trim((string)$r['WO']), 'by' => trim((string)$r['EnteredBy']),
                    'why' => [], 'ignored' => true, 'id' => (int)$r['Id'], 'extra' => null];
            }
            usort($detail, function ($a, $b) { return [$a['meter'], $b['date'], $b['id']] <=> [$b['meter'], $a['date'], $a['id']]; });
        }
    } else {
        $uf = $unitQ !== '' ? " AND u.UNITNUMBER LIKE " . $pdo->quote('%' . $unitQ . '%') : '';
        $base = $mk($uf);
        // Readings that could be flagged (the full history is hundreds of thousands of rows); the PHP applies the exact rules.
        $st = $pdo->query("SELECT $cols FROM ($base) x
            WHERE x.READDAY >= '" . $since . "'
              AND ( x.RELREADING < 0
                 OR (x.PrevReading IS NOT NULL AND x.READING < x.PrevReading)
                 OR (x.RELREADING >= 1000 AND (x.RELREADING >= $jump OR (x.ReadType = 'C' AND x.PrevReading IS NOT NULL)
                        OR (DATEDIFF(day, x.PrevDay, x.READDAY) > 0 AND x.RELREADING > $perDay * DATEDIFF(day, x.PrevDay, x.READDAY))))
                 OR (x.PrevReading IS NOT NULL AND x.ReadType <> 'C' AND ABS(x.RELREADING - (x.READING - x.PrevReading)) > $tol) )");
        $bad = [];   // "unit|meter" => ['n' => flagged readings, 'why' => [reason => count], 'worst' => biggest counted]
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $unit = trim((string)$r['Unit']);
            if (!$isCurrent($unit)) continue;
            $why = $flags($r);
            if (!$why) continue;
            $k = $unit . '|' . trim((string)$r['MeterType']);
            if (!isset($bad[$k])) $bad[$k] = ['n' => 0, 'why' => [], 'worst' => 0.0];
            $bad[$k]['n']++;
            foreach ($why as $w) $bad[$k]['why'][$w] = ($bad[$k]['why'][$w] ?? 0) + 1;
            $bad[$k]['worst'] = max($bad[$k]['worst'], abs((float)$r['Counted']));
        }
        // Whole-history totals per meter: miles counted vs latest reading (not cut by the Since date).
        $ut = $pdo->query("SELECT y.Unit, y.MeterType, y.N, y.Counted, y.Latest, CONVERT(varchar(10), y.LastDay, 120) AS LastDay
            FROM (SELECT x.Unit, x.MeterType, x.UMETERID,
                         COUNT(*) OVER (PARTITION BY x.UMETERID) AS N,
                         SUM(x.RELREADING) OVER (PARTITION BY x.UMETERID) AS Counted,
                         x.READING AS Latest, x.READDAY AS LastDay,
                         ROW_NUMBER() OVER (PARTITION BY x.UMETERID ORDER BY x.READDAY DESC, x.READNUM DESC, x.Id DESC) AS rn
                  FROM ($base) x) y WHERE y.rn = 1");
        foreach ($ut->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $unit = trim((string)$r['Unit']);
            if (!$isCurrent($unit)) continue;
            $meter = trim((string)$r['MeterType']);
            $cnt = (float)$r['Counted']; $lat = (float)$r['Latest']; $diff = $cnt - $lat;
            $off = abs($diff) > $within;
            $b = $bad[$unit . '|' . $meter] ?? null;
            $why = [];
            if ($off) $why[] = $diff > 0 ? 'Counted above meter' : 'Counted below meter';
            if ($b) foreach ($b['why'] as $w => $n) $why[] = $w . ($n > 1 ? ' ×' . $n : '');
            if (!$off) $why = [];   // last reading and miles counted agree: not a Check, even if an odd reading is in the history
            $isCheck = (bool)$why;
            if ($status === 'check' && !$isCheck) continue;
            if ($status === 'ok' && $isCheck) continue;
            $meterRows[] = ['unit' => $unit, 'meter' => $meter, 'n' => (int)$r['N'], 'counted' => $cnt, 'latest' => $lat, 'diff' => $diff,
                'last' => $r['LastDay'], 'owned' => $owned[strtoupper($unit)] ?? '', 'flagged' => $b ? $b['n'] : 0, 'why' => $why, 'check' => $isCheck];
        }
        usort($meterRows, function ($a, $b) {
            return [$b['check'], abs($b['diff'])] <=> [$a['check'], abs($a['diff'])];
        });
    }
} catch (Throwable $e) {
    $loadError = safe_err($e);
}
$fmt = function ($v) { return $v === null ? '' : number_format((float)$v, 0); };
$nCheck = count(array_filter($meterRows, function ($r) { return $r['check']; }));
$nDetailBad = count(array_filter($detail, function ($r) { return (bool)$r['why']; }));
$nIgnored = count(array_filter($detail, function ($r) { return !empty($r['ignored']); }));
$breadcrumb = '<a href="' . BASE_URL . '/maintenance/">Maintenance</a> / '
    . ($detailUnit !== '' ? '<a href="' . h(strtok($_SERVER['REQUEST_URI'] ?? '', '?')) . '">Odometer Check</a> / ' . h($detailUnit) : 'Odometer Check');
$keep = ['own' => $own, 'within' => $within, 'm' => $sel, 'jump' => $jump, 'perday' => $perDay, 'tol' => $tol, 'since' => $since];
$qs = function (array $extra) use ($keep) { return '?' . http_build_query($extra + $keep); };
$tips = ['Big jump' => 'Miles counted for this one reading is at least the Jump setting', 'Reset counted' => 'Type C reading counted as miles: TMT treated the meter as starting again',
         'Backwards' => 'Reading is lower than the one before, or negative miles were counted', 'Counted <> change' => 'Miles counted differs from reading minus previous reading',
         'Too fast' => 'More miles per day than the Miles / day setting', 'Long gap' => '180+ days since the previous reading and 10,000+ miles counted at once'];
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>Odometer Check</title>
<?php require __DIR__ . '/../_style.php'; ?>
<style>
  .why{display:inline-block; font-size:10.5px; padding:1px 7px; margin:1px 3px 1px 0; border-radius:10px; background:#f7e3e1; color:#8e2c27; white-space:nowrap;}
  .why.w2{background:#fdf0dc; color:#8a5314;}
  .st{display:inline-block; font-size:11px; font-weight:600; padding:1px 9px; border-radius:10px;}
  .st.ig{background:#e6e8ec; color:#5b6472;} .st.ok{background:#e3f3e8; color:#2c6e46;} .st.chk{background:#f7e3e1; color:#8e2c27;}
  .table-wrap{padding:0 16px 24px;} td,th{text-align:left;}
  td.n, th.n{text-align:right; font-variant-numeric:tabular-nums;}
  tr.okrow td{color:#55606f;}
  .bad{color:var(--red); font-weight:600;}
  h3.sec{margin:18px 0 6px; font:600 14px 'Helvetica Neue',Arial,sans-serif; color:var(--navy);}
  .sec-note{font:12px 'Helvetica Neue',Arial,sans-serif; color:var(--muted); margin:0 0 8px;}
  .chk-lbl{font-size:12px; color:#d8dee8; margin-right:8px; cursor:pointer;}
  .num-in{width:76px;}
  th[data-s]{cursor:pointer;}
</style>
</head>
<body data-page="odometer-check">
<div id="app">
  <div class="topbar">
    <a class="topbar-home" href="<?= h(BASE_URL) ?>/">Intranet</a>
    <nav class="breadcrumb"><?= $breadcrumb ?></nav>
  </div>
  <header id="reportHeader">
    <form method="get" class="controls" id="f">
      <?php if ($detailUnit !== ''): ?><input type="hidden" name="u" value="<?= h($detailUnit) ?>"><?php endif; ?>
      <div class="control-group">
        <span class="control-group-label" title="Owned, from the Vehicle Assets page">Trucks</span>
        <div class="control-group-row"><select name="own" class="unit-select">
          <option value="">Company and broker</option>
          <option value="company"<?= $own === 'company' ? ' selected' : '' ?>>Company only</option>
          <option value="broker"<?= $own === 'broker' ? ' selected' : '' ?>>Broker only</option>
        </select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Show</span>
        <div class="control-group-row"><select name="status" class="unit-select">
          <option value="">Correct and incorrect</option>
          <option value="check"<?= $status === 'check' ? ' selected' : '' ?>>Check only</option>
          <option value="ok"<?= $status === 'ok' ? ' selected' : '' ?>>OK only</option>
        </select></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Meter</span>
        <div class="control-group-row">
          <?php foreach ($meters as $m): ?><label class="chk-lbl"><input type="checkbox" name="m[]" value="<?= h($m) ?>"<?= in_array($m, $sel, true) ? ' checked' : '' ?>> <?= h($m) ?></label><?php endforeach; ?>
        </div>
      </div>
      <div class="control-group">
        <span class="control-group-label" title="When the miles counted and the latest reading are this close, the meter shows OK even if an individual reading in its history is flagged">Counted vs meter within</span>
        <div class="control-group-row"><input type="number" name="within" class="text-input num-in" value="<?= (int)$within ?>" step="500" min="0"></div>
      </div>
      <div class="control-group">
        <span class="control-group-label" title="Flag a reading when TMT counted at least this many miles for it">Jump (miles)</span>
        <div class="control-group-row"><input type="number" name="jump" class="text-input num-in" value="<?= (int)$jump ?>" step="1000" min="1000"></div>
      </div>
      <div class="control-group">
        <span class="control-group-label" title="Flag when counted miles divided by days since the previous reading is over this">Miles / day</span>
        <div class="control-group-row"><input type="number" name="perday" class="text-input num-in" value="<?= (int)$perDay ?>" step="100" min="100"></div>
      </div>
      <div class="control-group">
        <span class="control-group-label" title="Flag when miles counted differs from the change in reading by more than this">Mismatch (miles)</span>
        <div class="control-group-row"><input type="number" name="tol" class="text-input num-in" value="<?= (int)$tol ?>" step="100" min="10"></div>
      </div>
      <div class="control-group">
        <span class="control-group-label">Readings since</span>
        <div class="control-group-row"><input type="date" name="since" class="date-input" value="<?= h($since) ?>"></div>
      </div>
      <?php if ($detailUnit === ''): ?>
      <div class="control-group">
        <span class="control-group-label">Unit</span>
        <div class="control-group-row"><input type="text" name="unit" class="text-input" style="width:90px" value="<?= h($unitQ) ?>" placeholder="e.g. 2366T"></div>
      </div>
      <?php endif; ?>
    </form>
  </header>
  <div class="stat-bar">
  <?php if ($detailUnit !== ''): ?>
    <div class="stat"><span class="k">Readings shown</span><span class="v"><?= count($detail) - $nIgnored ?></span></div>
    <?php if ($nIgnored): ?><div class="stat"><span class="k">Ignored in TMT</span><span class="v"><?= (int)$nIgnored ?></span></div><?php endif; ?>
    <div class="stat"><span class="k">Need a check</span><span class="v<?= $nDetailBad ? ' flag' : '' ?>"><?= (int)$nDetailBad ?></span></div>
  <?php else: ?>
    <div class="stat"><span class="k">Truck meters shown</span><span class="v"><?= count($meterRows) ?></span></div>
    <div class="stat"><span class="k">Check</span><span class="v<?= $nCheck ? ' flag' : '' ?>"><?= (int)$nCheck ?></span></div>
    <div class="stat"><span class="k">OK</span><span class="v"><?= count($meterRows) - $nCheck ?></span></div>
  <?php endif; ?>
  </div>
  <div class="body">
    <div class="table-wrap">
    <?php if ($loadError): ?>
      <div class="load-error"><strong>Couldn't load Odometer Check.</strong><br><?= h($loadError) ?><br><br>
      If this mentions a denied permission or an unknown object, run <code>sql/109_Seed-Maintenance-OdometerExceptions.sql</code>.</div>
    <?php elseif ($detailUnit !== ''): ?>
      <h3 class="sec"><?= h($detailUnit) ?> &mdash; every reading</h3>
      <p class="sec-note"><a href="<?= h($qs(['status' => $status])) ?>">&larr; All trucks</a> &nbsp;&middot;&nbsp; Fix a flagged entry in TMT (change it to a standard reading or delete it); PM Status updates after the next nightly refresh. Type C counts the whole reading as miles.</p>
      <?php foreach ($recon as $mt => $rc): $tot = ($rc['first'] ?? 0) + $rc['rest']; ?>
      <p class="sec-note" style="color:var(--ink)"><strong><?= h($mt) ?>:</strong> miles counted are <strong><?= ($tot > 0 ? '+' : '') . $fmt($tot) ?></strong> against the meter.
        <?php if ($rc['first'] !== null): ?>The first reading (<?= h($rc['firstDate']) ?>) is <?= $fmt($rc['firstReading']) ?> and TMT counted <?= $fmt($rc['firstCounted']) ?> for it (<?= ($rc['first'] > 0 ? '+' : '') . $fmt($rc['first']) ?>).<?php endif; ?>
        Every later reading adds <?= ($rc['rest'] > 0 ? '+' : '') . $fmt($rc['rest']) ?> (<?= (int)$rc['n'] ?> reading<?= $rc['n'] == 1 ? '' : 's' ?> where counted differs from the change).
        Sort by <em>Extra counted</em> to find them; the list below starts at the Readings since date, so move that date back to see readings before it.</p>
      <?php endforeach; ?>
      <?php if (!$detail): ?><div class="empty-state" style="display:block">No readings match.</div>
      <?php else: ?>
      <table class="sortable"><thead><tr>
        <th data-s="t">Status</th><th data-s="t">Meter</th><th data-s="t">Date</th><th data-s="n" class="n">Reading</th><th data-s="n" class="n">Previous</th>
        <th data-s="t">Type</th><th data-s="n" class="n">Miles counted</th><th data-s="n" class="n" title="Miles counted minus (reading minus previous reading). Zero = counted exactly the change. These add up to the Difference on the main list.">Extra counted</th><th data-s="n" class="n">Days since prev</th><th data-s="n" class="n">Miles / day</th>
        <th data-s="t">Work order</th><th data-s="t">Entered by</th><th>Why flagged</th></tr></thead><tbody>
      <?php foreach ($detail as $r): ?><tr class="<?= $r['why'] || !empty($r['ignored']) ? ($r['why'] ? '' : 'okrow') : 'okrow' ?>">
        <td><?= !empty($r['ignored']) ? '<span class="st ig" title="Ignored in TMT (read type I): counted as 0 miles and left out of the checks">Ignored</span>' : ($r['why'] ? '<span class="st chk">Check</span>' : '<span class="st ok">OK</span>') ?></td>
        <td><?= h($r['meter']) ?></td><td><?= h($r['date']) ?></td>
        <td class="n" data-v="<?= $r['reading'] ?>"><?= $fmt($r['reading']) ?></td>
        <td class="n" data-v="<?= $r['prev'] ?? '' ?>"><?= $fmt($r['prev']) ?></td>
        <td><?= h($r['type']) ?></td>
        <td class="n <?= $r['why'] ? 'bad' : '' ?>" data-v="<?= $r['counted'] ?>"><?= $fmt($r['counted']) ?></td>
        <td class="n <?= $r['extra'] !== null && abs($r['extra']) >= 1 ? 'bad' : '' ?>" data-v="<?= $r['extra'] ?? '' ?>"><?= $r['extra'] === null ? '' : (($r['extra'] > 0 ? '+' : '') . $fmt($r['extra'])) ?></td>
        <td class="n" data-v="<?= $r['gap'] ?? '' ?>"><?= $r['gap'] === null ? '' : (int)$r['gap'] ?></td>
        <td class="n" data-v="<?= $r['perday'] ?? '' ?>"><?= $fmt($r['perday']) ?></td>
        <td><?= h($r['wo']) ?></td><td><?= h($r['by']) ?></td>
        <td><?php foreach ($r['why'] as $w): ?><span class="why<?= in_array($w, ['Too fast', 'Long gap'], true) ? ' w2' : '' ?>" title="<?= h($tips[$w] ?? '') ?>"><?= h($w) ?></span><?php endforeach; ?></td>
      </tr><?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    <?php else: ?>
      <?php if (!$meterRows): ?><div class="empty-state" style="display:block">No trucks match.</div>
      <?php else: ?>
      <table class="sortable"><thead><tr>
        <th data-s="t">Status</th><th data-s="t">Unit</th><th data-s="t">Owned</th><th data-s="t">Meter</th><th data-s="n" class="n">Readings</th><th data-s="t">Last reading</th>
        <th data-s="n" class="n">Latest reading</th><th data-s="n" class="n" title="Sum of the miles counted for every reading">Miles counted</th>
        <th data-s="n" class="n">Difference</th><th data-s="n" class="n" title="Readings flagged since the chosen date">Flagged readings</th><th>Why</th></tr></thead><tbody>
      <?php foreach ($meterRows as $u): ?><tr class="<?= $u['check'] ? '' : 'okrow' ?>">
        <td><?= $u['check'] ? '<span class="st chk">Check</span>' : '<span class="st ok">OK</span>' ?></td>
        <td><a href="<?= h($qs(['u' => $u['unit'], 'status' => ''])) ?>"><?= h($u['unit']) ?></a></td><td><?= h($u['owned']) ?></td><td><?= h($u['meter']) ?></td>
        <td class="n" data-v="<?= (int)$u['n'] ?>"><?= (int)$u['n'] ?></td>
        <td><?= h($u['last']) ?></td>
        <td class="n" data-v="<?= $u['latest'] ?>"><?= $fmt($u['latest']) ?></td>
        <td class="n" data-v="<?= $u['counted'] ?>"><?= $fmt($u['counted']) ?></td>
        <td class="n <?= $u['diff'] > 0 && $u['check'] ? 'bad' : '' ?>" data-v="<?= $u['diff'] ?>"><?= ($u['diff'] > 0 ? '+' : '') . $fmt($u['diff']) ?></td>
        <td class="n" data-v="<?= (int)$u['flagged'] ?>"><?= (int)$u['flagged'] ?></td>
        <td><?php foreach ($u['why'] as $w): $base = trim(preg_replace('/ ×\d+$/', '', $w)); ?><span class="why<?= in_array($base, ['Too fast', 'Long gap'], true) ? ' w2' : '' ?>" title="<?= h($tips[$base] ?? '') ?>"><?= h($w) ?></span><?php endforeach; ?></td>
      </tr><?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    <?php endif; ?>
    </div>
  </div>
</div>
<script>
(function () {
  // No Apply button: the page reloads as soon as an option changes (typed boxes wait for a short pause).
  var f = document.getElementById('f'), t = null;
  function go() { clearTimeout(t); f.submit(); }
  f.addEventListener('change', function (e) {
    if (e.target.type === 'number' || e.target.type === 'text') return;   // handled by the pause timer below
    go();
  });
  f.addEventListener('input', function (e) {
    if (e.target.type !== 'number' && e.target.type !== 'text') return;
    clearTimeout(t); t = setTimeout(go, 700);
  });
})();
</script>
<script>
(function () {
  document.querySelectorAll('table.sortable').forEach(function (tb) {
    var dir = 1;
    tb.querySelectorAll('th[data-s]').forEach(function (th) {
      th.addEventListener('click', function () {
        var body = tb.tBodies[0], rs = Array.prototype.slice.call(body.rows), num = th.dataset.s === 'n';
        var idx = Array.prototype.indexOf.call(th.parentNode.children, th); dir = -dir;
        rs.sort(function (a, c) {
          var x = a.cells[idx], y = c.cells[idx];
          if (num) { var p = parseFloat(x.dataset.v), q = parseFloat(y.dataset.v); p = isNaN(p) ? -Infinity : p; q = isNaN(q) ? -Infinity : q; return (p - q) * dir || 0; }
          return x.textContent.localeCompare(y.textContent, undefined, {numeric: true}) * dir;
        });
        rs.forEach(function (r) { body.appendChild(r); });
      });
    });
  });
})();
</script>
</body>
</html>
