<?php
/**
 * IT > Data Check > Overview: one page that answers "did my data load, was it correct, and if not when and why".
 * The verdict, the area tiles and the "Needs you" list come from dashboard.php. Other tabs: Calendar (calendar.php), Import History (files.php),
 * Exceptions (exceptions.php), Validation (validation.php), Reporting (reporting.php), Settings (settings.php); run.php is one import's details.
 * Built on the Data chat's views (dbo.vFeedLastSeen, dbo.vFeedDay, dbo.FeedDeliveryItem). Read only (report_ro).
 */
$pageTitle = 'Data Check';
$dvBuild = 'build 1970';   // shown in any error so a stale copy on the server is obvious
require __DIR__ . '/../../includes/functions.php';
require_page_access('it-deliveries');
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/nav.php';
$pdo = get_pdo();
$self = BASE_URL . '/it/deliveries/';
$realToday = date('Y-m-d'); $today = $realToday;
$asof = (string)($_GET['asof'] ?? ''); if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $asof) && $asof < $realToday && $asof >= date('Y-m-d', strtotime('-400 days'))) $today = $asof;
$pFrom = $today; $fr = (string)($_GET['from'] ?? ''); if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fr) && $fr < $today && $fr >= date('Y-m-d', strtotime('-400 days'))) $pFrom = $fr;
$toTime = function ($v) { $x = preg_replace('/\s+/', ' ', preg_replace('/:(AM|PM)$/i', ' $1', trim((string)$v))); $t = strtotime($x); return $t ?: false; };
$ymd = function ($v) use ($toTime) { if ($v === null || $v === '') return ''; $t = $toTime($v); return $t ? date('Y-m-d', $t) : ''; };
$sk = function ($s) { return strtolower(preg_replace('/[^a-z]/i', '', (string)$s)); };

$errs = []; $feeds = [];
try { $feeds = $pdo->query("SELECT * FROM dbo.vFeedLastSeen")->fetchAll(PDO::FETCH_ASSOC); }
catch (Throwable $e) { $errs[] = 'The feed list could not be read (' . $dvBuild . '): ' . safe_err($e); }
$pcts = []; foreach ($feeds as $f) if ((int)($f['Active'] ?? 1) === 1 && isset($f['OnFile30Pct']) && $f['OnFile30Pct'] !== null) $pcts[] = (float)$f['OnFile30Pct'];
$avgPct = $pcts ? array_sum($pcts) / count($pcts) : null;

$sevSel = in_array($_GET['sev'] ?? '', ['2', '3'], true) ? $_GET['sev'] : '1';
$sel = function ($name, $opts, $cur) { $o = ''; foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$cur ? ' selected' : '') . '>' . h($l) . '</option>'; return '<select name="' . h($name) . '" class="month-select">' . $o . '</select>'; };
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / Data Check';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dim { color: var(--ink-soft); }
.bp-link { color: var(--accent); font-weight: 600; text-decoration: none; }
.dv-note { font-size: 12px; margin: 0 0 8px; padding: 6px 10px; border-radius: 6px; background: #fdf0d3; color: #8a5a00; border: 1px solid #e8cf8f; }
</style>
<div class="pp-full"></div>
<?php require_once __DIR__ . "/nav.php"; dc_start(); ?>
<?php
$ovCtl = '<form method="get" id="ovForm" class="dbx-ctl">' . ($today === $realToday ? '<label>Correctness items ' . $sel('sev', ['1' => 'High only', '2' => 'High and Medium', '3' => 'All severities'], $sevSel) . '</label>' : '') . '<label>From <input type="date" name="from" value="' . h($pFrom) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px"></label><label>To <input type="date" name="asof" value="' . h($today) . '" max="' . h($realToday) . '" class="month-select" style="padding:2px 6px">' . ($today !== $realToday || $pFrom !== $today ? ' <a class="bp-link" href="' . h($self) . '">Today</a>' : '') . '</label>' . '</form>';
echo '<script>document.addEventListener("change", function (e) { if (e.target.closest && e.target.closest("#ovForm")) e.target.form.submit(); });</script>';
require __DIR__ . '/dashboard.php';
dc_end(); require __DIR__ . '/../../includes/footer.php';
