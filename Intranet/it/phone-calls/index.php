<?php
$pageTitle = 'Phone Calls';
/**
 * IT > Phone Calls: the UCX phone system's call records (dbo.vPhoneCall, loaded daily at 05:00 for the day before, so never live).
 * Summary tiles and four equal tiles: by ring group, who answered (the ring group clicked in tile 1: people, talk time and hours of the day), by extension, call search (click a call for its legs).
 * Read only (report_ro). Phone numbers show only their last four digits unless the person has the "Phone Calls - full numbers" page (it-phone-calls-detail).
 */
require __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/fuel-table.php';
require_once __DIR__ . '/../../includes/fuel-shell.php';
require_page_access('it-phone-calls');
$pdo = get_pdo();
ini_set('max_execution_time', 120); set_time_limit(120);
$canNum = user_can_access_page('it-phone-calls-detail');
[$from, $to, $rng, $mo, $qt] = ft_range('last7');
$q = trim((string)($_GET['q'] ?? '')); if (strlen($q) > 60) $q = substr($q, 0, 60);
$res = (string)($_GET['res'] ?? ''); if (!in_array($res, ['missed', 'vm', 'answered'], true)) $res = '';
// set by clicking a pill or a row in the other tiles (Call search follows): direction, ring group, answered-by extension, any extension, hour of the day
$dirF = (string)($_GET['dir'] ?? ''); if (!in_array($dirF, ['Inbound', 'Outbound', 'Internal'], true)) $dirF = '';
$rgF = trim((string)($_GET['rg'] ?? '')); if (strlen($rgF) > 60) $rgF = substr($rgF, 0, 60);
$ansF = preg_match('/^[A-Za-z0-9]{1,12}$/', (string)($_GET['ans'] ?? '')) ? (string)$_GET['ans'] : '';
$xF = preg_match('/^[A-Za-z0-9]{1,12}$/', (string)($_GET['x'] ?? '')) ? (string)$_GET['x'] : '';
$dayF = (string)($_GET['day'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayF) || !checkdate((int)substr($dayF, 5, 2), (int)substr($dayF, 8, 2), (int)substr($dayF, 0, 4))) $dayF = '';
$wdF = (isset($_GET['wd']) && ctype_digit((string)$_GET['wd']) && (int)$_GET['wd'] >= 1 && (int)$_GET['wd'] <= 7) ? (int)$_GET['wd'] : 0;
$hrF = (isset($_GET['hr']) && ctype_digit((string)$_GET['hr']) && (int)$_GET['hr'] <= 23) ? (int)$_GET['hr'] : -1;
$like = function ($s) { return '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $s) . '%'; };
$fd = function ($s) { $t = strtotime((string)$s); return $t ? date('D, M j', $t) : ''; };
$ft = function ($s) { $t = strtotime((string)$s); return $t ? date('g:i A', $t) : ''; };
$fw = function ($d, $st) { $t = strtotime((string)$st); return $t ? date('D M j', strtotime((string)$d)) . ' ' . date('g:i A', $t) : ''; };   // Fri Dec 11 2:05 PM
$mask = function ($n) use ($canNum) {   // 10 digits as 613-555-1234 for people with the full-numbers page, otherwise the last four only
    $n = trim((string)$n); if ($n === '') return '';
    $d = preg_replace('/\D+/', '', $n); if (strlen($d) === 10 && $canNum) return substr($d, 0, 3) . '-' . substr($d, 3, 3) . '-' . substr($d, 6);
    return $canNum ? $n : (strlen($d) >= 4 ? '••• ' . substr($d, -4) : '•••');
};
$dur = function ($s) { if ($s === null || $s === '') return ''; $s = (int)round((float)$s); return intdiv($s, 60) . ':' . sprintf('%02d', $s % 60); };
$pct = function ($a, $b) { return $b > 0 ? number_format($a * 100 / $b, 0) . '%' : '-'; };
$nameCol = 'CallingName';
try { $pdo->query('SELECT TOP 0 CallerName FROM dbo.vPhoneCall'); $nameCol = 'CallerName'; } catch (Throwable $e0) {}
$err = ''; $whoRg = []; $hrRg = []; $dayRows = []; $whoDay = []; $hrDay = []; $dg = []; $dgTot = []; $rg = []; $ext = []; $calls = []; $through = ''; $sum = []; $nSearch = 0;
$p = [':a' => $from, ':b' => $to];
// a pill (or the Calls list) filters all four tiles; the pills' own counts stay as they are. Ring groups are inbound only; placed calls are outbound and internal only.
$ocF = $res === 'missed' ? " AND Outcome = 'Missed'" : ($res === 'vm' ? " AND Outcome = 'Voicemail or menu'" : ($res === 'answered' ? " AND Outcome = 'Answered'" : ''));
$fIn = $ocF . (($dirF === 'Outbound' || $dirF === 'Internal') ? ' AND 1 = 0' : '');
$fWho = (($res === 'missed' || $res === 'vm' || $dirF === 'Outbound' || $dirF === 'Internal') ? ' AND 1 = 0' : '');
$fAns = ($dirF !== '' ? " AND Direction = '" . $dirF . "'" : '') . (($res === 'missed' || $res === 'vm') ? ' AND 1 = 0' : '');
$fxe = '';
if ($rgF !== '') $fxe .= " AND Direction = 'Inbound' AND " . ($rgF === '(direct / no ring group)' ? "(RingGroup IS NULL OR LTRIM(RTRIM(RingGroup)) = '')" : 'LTRIM(RTRIM(RingGroup)) = ' . $pdo->quote($rgF));
if ($dayF !== '') $fxe .= " AND CdrDate = '" . $dayF . "'";
if ($wdF > 0) { $wl2 = []; for ($t = strtotime($from); $t !== false && $t <= strtotime($to) && count($wl2) < 380; $t = strtotime('+1 day', $t)) if ((int)date('N', $t) === $wdF) $wl2[] = "'" . date('Y-m-d', $t) . "'"; $fxe .= $wl2 ? ' AND CdrDate IN (' . implode(',', $wl2) . ')' : ' AND 1 = 0'; }
if ($hrF >= 0) $fxe .= ' AND DATEPART(hour, StartTime) = ' . (int)$hrF;
$fPl = ($dirF === 'Inbound' || $res === 'missed' || $res === 'vm') ? ' AND 1 = 0' : ((($dirF === 'Outbound' || $dirF === 'Internal') ? " AND Direction = '" . $dirF . "'" : '') . ($res === 'answered' ? " AND Outcome = 'Answered'" : ''));
try {
    $through = (string)$pdo->query("SELECT CONVERT(varchar(10), MAX(CdrDate), 23) FROM dbo.PhoneCallDay")->fetchColumn();
    $st = $pdo->prepare("SELECT Direction, Outcome, COUNT(*) AS N, SUM(TalkSec) AS T FROM dbo.vPhoneCall WHERE CdrDate >= :a AND CdrDate <= :b GROUP BY Direction, Outcome"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $sum[$r['Direction'] . '|' . $r['Outcome']] = ['n' => (int)$r['N'], 't' => (float)$r['T']];
    $st = $pdo->prepare("SELECT ISNULL(NULLIF(LTRIM(RTRIM(RingGroup)), ''), '(direct / no ring group)') AS RG, Outcome, COUNT(*) AS N FROM dbo.vPhoneCall WHERE Direction = 'Inbound' AND CdrDate >= :a AND CdrDate <= :b{$fIn} GROUP BY ISNULL(NULLIF(LTRIM(RTRIM(RingGroup)), ''), '(direct / no ring group)'), Outcome"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $rg[$r['RG']][$r['Outcome']] = (int)$r['N']; }
    // by day: the same filters as the other tiles; who answered and the hours per day too, unless the dates run past about three months
    $st = $pdo->prepare("SELECT CONVERT(varchar(10), CdrDate, 23) AS D, Direction, Outcome, SUM(Calls) AS N FROM dbo.vPhoneCallDaily WHERE CdrDate >= :a AND CdrDate <= :b" . ($dirF !== '' ? " AND Direction = '" . $dirF . "'" : '') . $ocF . " GROUP BY CdrDate, Direction, Outcome ORDER BY CdrDate DESC"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $dayRows[$r['D']][$r['Direction'] . '|' . $r['Outcome']] = (int)$r['N'];
    $dayAll = (int)((strtotime($to) - strtotime($from)) / 86400) + 1 <= 92;
    $RGX = "ISNULL(NULLIF(LTRIM(RTRIM(RingGroup)), ''), '(direct / no ring group)')";
    // day by ring group: the inbound calls each ring group took each day
    $st = $pdo->prepare("SELECT CONVERT(varchar(10), CdrDate, 23) AS D, $RGX AS RG, COUNT(*) AS N FROM dbo.vPhoneCall WHERE Direction = 'Inbound' AND CdrDate >= :a AND CdrDate <= :b{$fIn} GROUP BY CdrDate, $RGX"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $dg[$r['D']][$r['RG']] = (int)$r['N']; $dgTot[$r['RG']] = ($dgTot[$r['RG']] ?? 0) + (int)$r['N']; }
    arsort($dgTot); krsort($dg);
    $st = $pdo->prepare("SELECT $RGX AS RG, AnsweredBy AS E, ISNULL(NULLIF(LTRIM(RTRIM(AnsweredByName)), ''), AnsweredBy) AS W, COUNT(*) AS N, SUM(TalkSec) AS T FROM dbo.vPhoneCall
        WHERE Direction = 'Inbound' AND Outcome = 'Answered' AND CdrDate >= :a AND CdrDate <= :b AND AnsweredBy IS NOT NULL AND AnsweredBy <> ''{$fWho} GROUP BY $RGX, AnsweredBy, ISNULL(NULLIF(LTRIM(RTRIM(AnsweredByName)), ''), AnsweredBy)"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $whoRg[$r['RG']][] = [trim((string)$r['W']), trim((string)$r['E']), (int)$r['N'], (int)round((float)$r['T'])];
    $st = $pdo->prepare("SELECT $RGX AS RG, DATEPART(hour, StartTime) AS H, Outcome, COUNT(*) AS N FROM dbo.vPhoneCall WHERE Direction = 'Inbound' AND CdrDate >= :a AND CdrDate <= :b{$fIn} GROUP BY $RGX, DATEPART(hour, StartTime), Outcome"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $o = $r['Outcome'] === 'Answered' ? 0 : ($r['Outcome'] === 'Missed' ? 1 : 2); $hrRg[$r['RG']][(int)$r['H']][$o] = (int)$r['N']; }
    if ($dayAll) {
        $st = $pdo->prepare("SELECT CONVERT(varchar(10), CdrDate, 23) AS D, AnsweredBy AS E, ISNULL(NULLIF(LTRIM(RTRIM(AnsweredByName)), ''), AnsweredBy) AS W, COUNT(*) AS N, SUM(TalkSec) AS T FROM dbo.vPhoneCall
            WHERE Direction = 'Inbound' AND Outcome = 'Answered' AND CdrDate >= :a AND CdrDate <= :b AND AnsweredBy IS NOT NULL AND AnsweredBy <> ''{$fWho} GROUP BY CdrDate, AnsweredBy, ISNULL(NULLIF(LTRIM(RTRIM(AnsweredByName)), ''), AnsweredBy)"); $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $whoDay[$r['D']][] = [trim((string)$r['W']), trim((string)$r['E']), (int)$r['N'], (int)round((float)$r['T'])];
        $st = $pdo->prepare("SELECT CONVERT(varchar(10), CdrDate, 23) AS D, DATEPART(hour, StartTime) AS H, Outcome, COUNT(*) AS N FROM dbo.vPhoneCall WHERE Direction = 'Inbound' AND CdrDate >= :a AND CdrDate <= :b{$fIn} GROUP BY CdrDate, DATEPART(hour, StartTime), Outcome"); $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $o = $r['Outcome'] === 'Answered' ? 0 : ($r['Outcome'] === 'Missed' ? 1 : 2); $hrDay[$r['D']][(int)$r['H']][$o] = (int)$r['N']; }
    }
    $st = $pdo->prepare("SELECT AnsweredBy AS E, COUNT(*) AS N, SUM(TalkSec) AS T FROM dbo.vPhoneCall WHERE AnsweredBy IS NOT NULL AND AnsweredBy <> '' AND CdrDate >= :a AND CdrDate <= :b{$fAns}{$fxe} GROUP BY AnsweredBy"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $e = trim($r['E']); $ext[$e]['ans'] = (int)$r['N']; $ext[$e]['ansT'] = (float)$r['T']; }
    $st = $pdo->prepare("SELECT SrcExtension AS E, COUNT(*) AS N, SUM(TalkSec) AS T FROM dbo.vPhoneCall WHERE Direction IN ('Outbound', 'Internal') AND SrcExtension IS NOT NULL AND SrcExtension <> '' AND CdrDate >= :a AND CdrDate <= :b{$fPl}{$fxe} GROUP BY SrcExtension"); $st->execute($p);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $e = trim($r['E']); $ext[$e]['pl'] = (int)$r['N']; $ext[$e]['plT'] = (float)$r['T']; }
    try { foreach ($pdo->query("SELECT Extension, Name, Department FROM dbo.PhoneExtension")->fetchAll(PDO::FETCH_ASSOC) as $r) { $e = trim($r['Extension']); if (isset($ext[$e])) { $ext[$e]['nm'] = trim((string)$r['Name']); $ext[$e]['dp'] = trim((string)$r['Department']); } } } catch (Throwable $e2) {}
    // call search: name, extension, date range (and the phone number only for people who may see full numbers)
    $w = "c.CdrDate >= :a AND c.CdrDate <= :b"; $sp = $p;
    if ($q !== '') {
        $dg = preg_replace('/\D+/', '', $q); $conds = "c.{$nameCol} LIKE :q1 OR c.SrcName LIKE :q2 OR c.AnsweredByName LIKE :q3 OR c.SrcExtension = :q4 OR c.AnsweredBy = :q5 OR c.RingGroup LIKE :q6";
        $sp += [':q1' => $like($q), ':q2' => $like($q), ':q3' => $like($q), ':q4' => $q, ':q5' => $q, ':q6' => $like($q)];
        if ($canNum && strlen($dg) >= 3) { $conds .= " OR c.ExternalNumber LIKE :q7"; $sp[':q7'] = '%' . $dg . '%'; }
        $w .= " AND ($conds)";
    }
    if ($res === 'missed') $w .= " AND c.Direction = 'Inbound' AND c.Outcome = 'Missed'"; elseif ($res === 'vm') $w .= " AND c.Direction = 'Inbound' AND c.Outcome = 'Voicemail or menu'"; elseif ($res === 'answered') $w .= " AND c.Outcome = 'Answered'";
    if ($dirF !== '') { $w .= " AND c.Direction = :dirf"; $sp[':dirf'] = $dirF; }
    if ($rgF !== '') { $w .= " AND c.Direction = 'Inbound' AND " . ($rgF === '(direct / no ring group)' ? "(c.RingGroup IS NULL OR LTRIM(RTRIM(c.RingGroup)) = '')" : "LTRIM(RTRIM(c.RingGroup)) = :rgf"); if ($rgF !== '(direct / no ring group)') $sp[':rgf'] = $rgF; }
    if ($dayF !== '') { $w .= " AND c.CdrDate = :dayf"; $sp[':dayf'] = $dayF; }
    if ($wdF > 0) { $wl = []; for ($t = strtotime($from); $t !== false && $t <= strtotime($to) && count($wl) < 380; $t = strtotime('+1 day', $t)) if ((int)date('N', $t) === $wdF) $wl[] = "'" . date('Y-m-d', $t) . "'"; $w .= $wl ? " AND c.CdrDate IN (" . implode(',', $wl) . ")" : " AND 1 = 0"; }
    if ($ansF !== '') { $w .= " AND c.AnsweredBy = :ansf"; $sp[':ansf'] = $ansF; }
    if ($xF !== '') { $w .= " AND (c.AnsweredBy = :xf1 OR c.SrcExtension = :xf2)"; $sp[':xf1'] = $xF; $sp[':xf2'] = $xF; }
    if ($hrF >= 0) { $w .= " AND DATEPART(hour, c.StartTime) = :hrf"; $sp[':hrf'] = $hrF; }
    $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.vPhoneCall c WHERE $w"); $st->execute($sp); $nSearch = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT TOP 300 CONVERT(varchar(10), c.CdrDate, 23) AS D, c.CallKey, CONVERT(varchar(19), c.StartTime, 120) AS ST, c.Direction, c.ExternalNumber, c.{$nameCol} AS CallingName, c.SrcExtension, c.SrcName, c.Line, c.RingGroup, c.Outcome, c.AnsweredBy, c.AnsweredByName, c.TalkSec
        FROM dbo.vPhoneCall c WHERE $w ORDER BY c.StartTime DESC"); $st->execute($sp); $calls = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $err = 'The phone call data could not be read (has the Data side loaded dbo.vPhoneCall?): ' . safe_err($e); }

$wk = []; for ($i = 1; $i <= 7; $i++) $wk[$i] = ['in' => 0, 'a' => 0, 'm' => 0, 'v' => 0, 'o' => 0, 'n' => 0, 'days' => 0];
foreach ($dayRows as $d => $o) { $k = (int)date('N', strtotime($d)); $wk[$k]['a'] += $o['Inbound|Answered'] ?? 0; $wk[$k]['m'] += $o['Inbound|Missed'] ?? 0; $wk[$k]['v'] += $o['Inbound|Voicemail or menu'] ?? 0; $wk[$k]['o'] += ($o['Outbound|Answered'] ?? 0) + ($o['Outbound|No answer'] ?? 0); $wk[$k]['n'] += ($o['Internal|Answered'] ?? 0) + ($o['Internal|No answer'] ?? 0); }
$lastDay = $through !== '' && $through < $to ? $through : $to;
for ($t = strtotime($from); $t !== false && $t <= strtotime($lastDay) && $t > 0; $t = strtotime('+1 day', $t)) $wk[(int)date('N', $t)]['days']++;
$wkMax = 0; $wkBest = 0; foreach ($wk as $k => &$x) { $x['in'] = $x['a'] + $x['m'] + $x['v']; $x['avg'] = $x['days'] > 0 ? $x['in'] / $x['days'] : 0; if ($x['avg'] > $wkMax) { $wkMax = $x['avg']; $wkBest = $k; } } unset($x);
$wkName = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$g = function ($d, $o) use ($sum) { return $sum[$d . '|' . $o]['n'] ?? 0; };
$inAns = $g('Inbound', 'Answered'); $inMiss = $g('Inbound', 'Missed'); $inVm = $g('Inbound', 'Voicemail or menu'); $inAll = $inAns + $inMiss + $inVm;
$outN = $g('Outbound', 'Answered') + $g('Outbound', 'No answer'); $intN = $g('Internal', 'Answered') + $g('Internal', 'No answer');
$talkN = $inAns + $g('Outbound', 'Answered') + $g('Internal', 'Answered'); $talkT = ($sum['Inbound|Answered']['t'] ?? 0) + ($sum['Outbound|Answered']['t'] ?? 0) + ($sum['Internal|Answered']['t'] ?? 0);
$bar = [['Inbound calls', number_format($inAll), '', 'Inbound|'], ['Answered', $pct($inAns, $inAll), '', 'Inbound|answered'], ['Missed', number_format($inMiss), $inMiss ? 'flag' : '', 'Inbound|missed'], ['Voicemail or menu', number_format($inVm), '', 'Inbound|vm'], ['Avg talk time', $talkN ? $dur($talkT / $talkN) : '-', '', '|answered'],
        ['Outbound calls', number_format($outN), '', 'Outbound|'], ['Internal calls', number_format($intN), '', 'Internal|'], ['Data through', $through ? $fd($through) : '-']];
$sT = function (array $x) use ($dirF, $res) { return '<div class="stat' . (isset($x[3]) ? ' clk' . ($x[3] === $dirF . '|' . $res ? ' sel' : '') : '') . '"' . (isset($x[3]) ? ' data-f="' . h($x[3]) . '" title="Click to show only these calls in every tile; click again to clear"' : '') . '><span class="k">' . h($x[0]) . '</span><span class="v' . (!empty($x[2]) ? ' ' . $x[2] : '') . '">' . h((string)$x[1]) . '</span></div>'; };

$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / Phone Calls';
require __DIR__ . '/../../includes/header.php';
$menu = [['it-phone-calls', 'Phone Calls', BASE_URL . '/it/phone-calls/', '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>']];
fuel_shell_start('it-phone-calls', $menu, 'Phone calls', $menu[0][3]);
fuel_shell_loaded();
$pOpt = ''; foreach (ft_presets() as $k => $l) $pOpt .= '<option value="' . $k . '"' . ($rng === $k ? ' selected' : '') . '>' . h($l) . '</option>';
$ctl = '<form method="get" id="phForm" class="dbx-ctl"><select name="r" class="month-select">' . $pOpt . '</select>'
     . '<input type="date" class="month-select" style="padding:2px 6px" name="from" value="' . h($from) . '" onchange="this.form.r.value=\'custom\'"><span class="dim">to</span><input type="date" class="month-select" style="padding:2px 6px" name="to" value="' . h($to) . '" onchange="this.form.r.value=\'custom\'">'
     . '<input type="text" name="q" class="ftTxt" placeholder="' . ($canNum ? 'Number, name or extension' : 'Name or extension') . '" value="' . h($q) . '" style="height:26px;box-sizing:border-box;font:inherit;font-size:12px;padding:2px 6px;border:1px solid #c9d1de;border-radius:6px;width:190px;max-width:190px">'
     . '<select name="dir" class="month-select" title="Filters all four tiles"><option value="">All directions</option><option value="Inbound"' . ($dirF === 'Inbound' ? ' selected' : '') . '>Inbound</option><option value="Outbound"' . ($dirF === 'Outbound' ? ' selected' : '') . '>Outbound</option><option value="Internal"' . ($dirF === 'Internal' ? ' selected' : '') . '>Internal</option></select>'
     . '<select name="res" class="month-select" title="Filters all four tiles"><option value="">All calls</option><option value="missed"' . ($res === 'missed' ? ' selected' : '') . '>Missed (inbound)</option><option value="vm"' . ($res === 'vm' ? ' selected' : '') . '>Voicemail or menu</option><option value="answered"' . ($res === 'answered' ? ' selected' : '') . '>Answered</option></select></form>';
fuel_shell_head('Phone Calls', $ctl);
?>
<style>
#phStats{display:grid !important; grid-template-columns:repeat(var(--n),minmax(0,1fr)) !important; gap:6px !important;} #phStats .stat{padding:3px 8px 4px !important; height:auto !important; min-height:0 !important; overflow:visible !important; min-width:0;} #phStats .stat .k{white-space:nowrap !important; font-size:9.5px !important; letter-spacing:.03em !important; overflow:hidden; text-overflow:ellipsis;} #phStats .stat .v{font-size:17px !important; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;}
@media (max-width:1300px){ #phStats{grid-template-columns:repeat(auto-fit,minmax(130px,1fr)) !important;} }
.ph-chart, .fx-stack > .ph-chart{flex:none !important; height:auto !important; padding:4px 12px 5px !important; border-top:3px solid #2e6db4;} .ph-chart svg{display:block; width:100%; height:52px;} .ph-leg{display:flex; gap:12px; font-size:11px; color:#5d6575; margin:0 0 2px;} .ph-leg i{display:inline-block; width:9px; height:9px; border-radius:2px; margin-right:4px; vertical-align:-1px;}
.ph-flow{display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); grid-template-rows:minmax(0,1fr) minmax(0,1fr); gap:6px; flex:1 1 auto; min-height:0; overflow:hidden;} .ph-flow > .fx-card{min-height:0; overflow:auto !important; display:flex; flex-direction:column; flex:none !important;} .ph-flow .table-fill{flex:1 1 0; min-height:0; max-height:none !important; overflow:auto;}
.ph-flow > .fx-card:nth-child(1){border-top:3px solid #b23a2e;} .ph-flow > .fx-card:nth-child(2){border-top:3px solid #2e6db4;} .ph-flow > .fx-card:nth-child(3){border-top:3px solid #1f7a4a;} .ph-flow > .fx-card:nth-child(4){border-top:3px solid #d98a1c;}
.ph-h{display:flex; align-items:center; gap:8px; font-size:13px; font-weight:700; color:var(--navy,#0e1a2e); margin:2px 0 4px;} .ph-h small{font-weight:400; color:#5d6575; font-size:11.5px;} .ph-h .fs-xb{margin-left:auto; font:inherit; font-size:11px; font-weight:600; padding:1px 8px; border:1px solid var(--line,#e1e6ef); border-radius:6px; background:var(--panel,#fff); color:var(--accent,#2b5d8a); cursor:pointer;}
.ph-flow.ph-focus{grid-template-columns:minmax(0,1fr); grid-template-rows:minmax(0,1fr);} .ph-flow.ph-focus > .fx-card:not(.ph-xl){display:none;}
.ph-t{border-collapse:collapse; font-size:12.5px; width:100%;} .ph-t th, .ph-t td{padding:3px 5px; border-bottom:1px solid #e3e8f0; white-space:nowrap; text-align:left;} .ph-t th{font-size:10.5px; text-transform:uppercase; letter-spacing:.05em; color:#44506a; background:#eef3f9; position:sticky; top:0;} .ph-t .n{text-align:right;} .ph-t .neg{color:#9b2f2a; font-weight:600;} .ph-t .pos{color:#1f6b3b;} .ph-t .dim{color:#7a8496;}
.ph-t th{cursor:pointer; user-select:none;} .ph-t th[data-dir=asc]:after{content:" \25B2"; font-size:9px;} .ph-t th[data-dir=desc]:after{content:" \25BC"; font-size:9px;} .ph-t tr.legs th{cursor:default;} .ph-seg{display:inline-flex; margin-left:8px;} .ph-seg button{font:inherit; font-size:11px; font-weight:600; padding:1px 9px; border:1px solid #c9d1de; background:#fff; color:#2b5d8a; cursor:pointer;} .ph-seg button:first-child{border-radius:6px 0 0 6px;} .ph-seg button:last-child{border-radius:0 6px 6px 0; margin-left:-1px;} .ph-seg button.on{background:#2b5d8a; color:#fff; border-color:#2b5d8a;} .ph-flow [hidden]{display:none !important;} .ph-t td.dgc, .ph-t td.dgd{cursor:pointer;} .ph-t td.dgc:hover, .ph-t td.dgd:hover{background:#f1f5fb;} .ph-t td.dgc.sel, .ph-t td.dgd.sel{background:#e4eefb; outline:1px solid #2e6db4; outline-offset:-1px;} .ph-t tr.wdrow{cursor:pointer;} .ph-t tr.wdrow:hover td{background:#f1f5fb;} .ph-t tr.wdrow.sel td{background:#e4eefb; font-weight:600;} .ph-t tr.peak td{background:#fdf3dc;} .ph-t tr.peak.sel td{background:#f8e4b4;} .ph-peak{font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:#a05f00; margin-left:4px;} .ph-t tr.dayrow{cursor:pointer;} .ph-t tr.dayrow:hover td{background:#f1f5fb;} .ph-t tr.dayrow.sel td{background:#e4eefb; font-weight:600;} .ph-t tr.rgrow, .ph-t tr.whorow, .ph-t tr.exrow{cursor:pointer;} .ph-t tr.whorow:hover td, .ph-t tr.exrow:hover td{background:#f1f5fb;} .ph-t tr.whorow.sel td, .ph-t tr.exrow.sel td{background:#e4eefb; font-weight:600;} #phStats .stat.clk{cursor:pointer;} #phStats .stat.clk:hover{box-shadow:0 0 0 1px #2e6db4 inset;} #phStats .stat.sel{box-shadow:0 0 0 2px #2e6db4 inset;} .ph-clr{color:#2b5d8a;} #phCallsCard{transition:opacity .15s;} .ph-t tr.rgrow{cursor:pointer;} .ph-t tr.rgrow:hover td{background:#f1f5fb;} .ph-t tr.rgrow.sel td{background:#e4eefb; font-weight:600;} .ph-t tr.call{cursor:pointer;} .ph-t tr.call:hover td{background:#f1f5fb;} .ph-t tr.legs td{background:#f6f8fc; padding:4px 7px 6px 26px; white-space:normal;} .ph-t tr.legs table{font-size:11.5px;} .ph-t tr.legs td.in{padding:2px 6px;}
@media (max-width:1100px){ .ph-flow{grid-template-columns:minmax(0,1fr); grid-template-rows:none; overflow:auto;} }
</style>
<div class="stat-bar" id="phStats" style="margin:0 !important; --n:<?= count($bar) ?>"><?php foreach ($bar as $x) echo $sT($x); ?></div>
<?php if ($err !== ''): ?><div class="fx-card"><p class="empty"><?= h($err) ?></p></div><?php else: ?>
<div class="ph-flow">
<div class="fx-card"><div class="ph-h">Summary<span class="ph-seg"><button type="button" data-v="rg" class="on">Ring group</button><button type="button" data-v="day">Day</button><button type="button" data-v="dg" title="Inbound calls each ring group took each day">Day by group</button><button type="button" data-v="wd" title="Which day of the week is busiest">Weekday</button></span></div>
<?php if (!$rg): ?><p class="empty" data-sum="rg">No inbound calls in these dates.</p><?php else: uasort($rg, fn($a, $b) => array_sum($b) <=> array_sum($a)); ?><div class="table-fill" data-sum="rg"><table class="ph-t" id="phRg"><thead><tr><th>Ring group</th><th class="n">Calls</th><th class="n">Answered</th><th class="n">Missed</th><th class="n" title="Voicemail or menu">VM / menu</th><th class="n" title="Answered as a share of inbound calls">Ans %</th></tr></thead><tbody>
<?php foreach ($rg as $name => $o): $tot = array_sum($o); $a = $o['Answered'] ?? 0; $m = $o['Missed'] ?? 0; ?>
<tr class="rgrow" data-rg="<?= h($name) ?>"><td style="white-space:normal;min-width:80px"><?= h($name) ?></td><td class="n"><?= number_format($tot) ?></td><td class="n"><?= number_format($a) ?></td><td class="n <?= $m ? 'neg' : '' ?>"><?= number_format($m) ?></td><td class="n"><?= number_format($o['Voicemail or menu'] ?? 0) ?></td><td class="n"><?= h($pct($a, $tot)) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?><?php if (!$dayRows): ?><p class="empty" data-sum="day" hidden>No calls in these dates.</p><?php else: ?><div class="table-fill" data-sum="day" hidden><table class="ph-t" id="phDay"><thead><tr><th>Day</th><th class="n">Inbound</th><th class="n">Answered</th><th class="n">Missed</th><th class="n" title="Voicemail or menu">VM / menu</th><th class="n" title="Answered as a share of inbound calls">Ans %</th><th class="n">Out</th><th class="n">Int</th></tr></thead><tbody>
<?php foreach ($dayRows as $d => $o): $iA = $o['Inbound|Answered'] ?? 0; $iM = $o['Inbound|Missed'] ?? 0; $iV = $o['Inbound|Voicemail or menu'] ?? 0; $iT = $iA + $iM + $iV; $oT = ($o['Outbound|Answered'] ?? 0) + ($o['Outbound|No answer'] ?? 0); $nT = ($o['Internal|Answered'] ?? 0) + ($o['Internal|No answer'] ?? 0); ?>
<tr class="dayrow" data-day="<?= h($d) ?>" data-lab="<?= h($fd($d)) ?>"><td data-v="<?= (int)strtotime($d) ?>"><?= h($fd($d)) ?></td><td class="n"><?= number_format($iT) ?></td><td class="n"><?= number_format($iA) ?></td><td class="n <?= $iM ? 'neg' : '' ?>"><?= number_format($iM) ?></td><td class="n"><?= number_format($iV) ?></td><td class="n"><?= h($pct($iA, $iT)) ?></td><td class="n"><?= number_format($oT) ?></td><td class="n"><?= number_format($nT) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?><?php $dgCols = array_slice(array_keys($dgTot), 0, 8); if (!$dg): ?><p class="empty" data-sum="dg" hidden>No inbound calls in these dates.</p><?php else: ?><div class="table-fill" data-sum="dg" hidden><table class="ph-t" id="phDg"><thead><tr><th>Day</th><?php foreach ($dgCols as $gc): ?><th class="n" title="<?= h($gc) ?>" style="max-width:90px;overflow:hidden;text-overflow:ellipsis"><?= h($gc) ?></th><?php endforeach; ?><?php if (count($dgTot) > count($dgCols)): ?><th class="n" title="All other ring groups">Other</th><?php endif; ?><th class="n">Total</th></tr></thead><tbody>
<?php foreach ($dg as $d => $o): $tot = array_sum($o); $shown = 0; ?>
<tr class="dgrow"><td class="dgd" data-day="<?= h($d) ?>" data-lab="<?= h($fd($d)) ?>" data-v="<?= (int)strtotime($d) ?>"><?= h($fd($d)) ?></td><?php foreach ($dgCols as $gc): $v = $o[$gc] ?? 0; $shown += $v; ?><td class="n dgc" data-day="<?= h($d) ?>" data-lab="<?= h($fd($d)) ?>" data-rg="<?= h($gc) ?>"><?= $v ? number_format($v) : '' ?></td><?php endforeach; ?><?php if (count($dgTot) > count($dgCols)): ?><td class="n"><?= $tot - $shown ? number_format($tot - $shown) : '' ?></td><?php endif; ?><td class="n dgd" data-day="<?= h($d) ?>" data-lab="<?= h($fd($d)) ?>"><b><?= number_format($tot) ?></b></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?><div class="table-fill" data-sum="wd" hidden><table class="ph-t" id="phWd"><thead><tr><th>Weekday</th><th class="n" title="Inbound calls on that weekday in these dates">Inbound</th><th class="n" title="Inbound calls divided by the number of those weekdays loaded">Avg / day</th><th class="n">Answered</th><th class="n">Missed</th><th class="n" title="Voicemail or menu">VM / menu</th><th class="n" title="Answered as a share of inbound calls">Ans %</th><th class="n">Out</th><th class="n">Int</th></tr></thead><tbody>
<?php for ($i = 1; $i <= 7; $i++): $x = $wk[$i]; ?>
<tr class="wdrow<?= $i === $wkBest && $wkMax > 0 ? ' peak' : '' ?>" data-wd="<?= $i ?>" data-lab="<?= h($wkName[$i]) ?>s"><td data-v="<?= $i ?>"><?= h($wkName[$i]) ?><?= $i === $wkBest && $wkMax > 0 ? ' <span class="ph-peak">busiest</span>' : '' ?><small class="dim"> &middot; <?= (int)$x['days'] ?> day<?= $x['days'] === 1 ? '' : 's' ?></small></td><td class="n"><?= number_format($x['in']) ?></td><td class="n"><b><?= number_format($x['avg']) ?></b></td><td class="n"><?= number_format($x['a']) ?></td><td class="n <?= $x['m'] ? 'neg' : '' ?>"><?= number_format($x['m']) ?></td><td class="n"><?= number_format($x['v']) ?></td><td class="n"><?= h($pct($x['a'], $x['in'])) ?></td><td class="n"><?= number_format($x['o']) ?></td><td class="n"><?= number_format($x['n']) ?></td></tr>
<?php endfor; ?></tbody></table></div>
</div>
<div class="fx-card" id="phWhoCard"><div class="ph-h" id="phWhoH">Who answered<small id="phWhoS">click a ring group</small></div>
<?php if (!$rg): ?><p class="empty">No inbound calls in these dates.</p><?php else: ?><div class="table-fill" id="phWho"></div><?php endif; ?></div>
<div class="fx-card" id="phExtCard"><div class="ph-h">By extension<small id="phExtS">calls answered and placed<?php $fx2 = []; if ($dayF !== '') $fx2[] = $fd($dayF); if ($wdF > 0) $fx2[] = ['', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays', 'Sundays'][$wdF]; if ($rgF !== '') $fx2[] = 'ring group ' . $rgF; if ($hrF >= 0) $fx2[] = date('g A', strtotime($hrF . ':00')); if ($fx2) echo ' &middot; ' . h(implode(', ', $fx2)); ?></small></div>
<?php if (!$ext): ?><p class="empty">No extension activity in these dates.</p><?php else: uasort($ext, fn($a, $b) => (($b['ans'] ?? 0) + ($b['pl'] ?? 0)) <=> (($a['ans'] ?? 0) + ($a['pl'] ?? 0))); ?><div class="table-fill"><table class="ph-t" id="phExt"><thead><tr><th>Ext</th><th>Name</th><th>Department</th><th class="n">Answered</th><th class="n">Placed</th><th class="n">Talk time</th></tr></thead><tbody>
<?php foreach ($ext as $e => $r): $tt = ($r['ansT'] ?? 0) + ($r['plT'] ?? 0); ?><tr class="exrow" data-x="<?= h($e) ?>"><td><?= h($e) ?></td><td><?= h($r['nm'] ?? '') ?></td><td class="dim"><?= h($r['dp'] ?? '') ?></td><td class="n"><?= number_format($r['ans'] ?? 0) ?></td><td class="n"><?= number_format($r['pl'] ?? 0) ?></td><td class="n"><?= h($tt > 0 ? floor($tt / 3600) . ':' . sprintf('%02d', floor(($tt % 3600) / 60)) . ' h' : '') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<div class="fx-card" id="phCallsCard"><div class="ph-h">Call search<small><?= $q !== '' ? h('"' . $q . '" ') : '' ?><?= $res !== '' ? h(['missed' => 'missed ', 'vm' => 'voicemail or menu ', 'answered' => 'answered '][$res]) : '' ?><?php $fl = []; if ($dirF !== '') $fl[] = strtolower($dirF); if ($dayF !== '') $fl[] = $fd($dayF); if ($wdF > 0) $fl[] = ['', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays', 'Sundays'][$wdF]; if ($rgF !== '') $fl[] = 'ring group ' . $rgF; if ($ansF !== '') $fl[] = 'answered by ' . ($ext[$ansF]['nm'] ?? '') . ' ' . $ansF; if ($xF !== '') $fl[] = 'extension ' . ($ext[$xF]['nm'] ?? '') . ' ' . $xF; if ($hrF >= 0) $fl[] = date('g A', strtotime($hrF . ':00')) . ' to ' . date('g A', strtotime((($hrF + 1) % 24) . ':00')); if ($fl) echo h(implode(', ', $fl)) . ' &middot; <a href="#" class="ph-clr">show all</a> &middot; '; ?><?= number_format($nSearch) ?> call<?= $nSearch === 1 ? '' : 's' ?><?= $nSearch > 300 ? ', newest 300 shown' : '' ?> &middot; click a call for its legs</small></div>
<?php if (!$calls): ?><p class="empty">No calls match.</p><?php else: ?><div class="table-fill"><table class="ph-t" id="phCalls"><thead><tr><th>When</th><th>Dir</th><th>Number</th><th>Name</th><th>Placed by</th><th>Line / group</th><th>Result</th><th>Answered by</th><th class="n">Talk</th></tr></thead><tbody>
<?php foreach ($calls as $r): $who = trim((string)$r['CallingName']) !== '' ? $r['CallingName'] : ($r['Direction'] === 'Inbound' && trim((string)$r['ExternalNumber']) === '' ? 'Anonymous' : ''); $plBy = ($r['Direction'] === 'Outbound' || $r['Direction'] === 'Internal') ? (trim((string)$r['SrcName']) !== '' ? $r['SrcName'] : (string)$r['SrcExtension']) : ''; $oc = (string)$r['Outcome']; ?>
<tr class="call" data-d="<?= h($r['D']) ?>" data-k="<?= h($r['CallKey']) ?>"><td data-v="<?= (int)strtotime((string)$r['ST']) ?>"><?= h($fw($r['D'], $r['ST'])) ?></td><td class="dim"><?= h(substr((string)$r['Direction'], 0, 3)) ?></td><td><?= h($mask($r['ExternalNumber'])) ?></td><td><?= h($who) ?></td><td><?= h($plBy) ?></td><td><?= h(trim(($r['RingGroup'] ?? '') !== '' ? $r['RingGroup'] : ($r['Line'] ?? ''))) ?></td><td class="<?= $oc === 'Missed' ? 'neg' : ($oc === 'Answered' ? 'pos' : 'dim') ?>"><?= h($oc) ?></td><td><?= h(trim((string)($r['AnsweredByName'] ?? '')) !== '' ? $r['AnsweredByName'] : ($r['AnsweredBy'] ?? '')) ?></td><td class="n"><?= h($dur($r['TalkSec'])) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
</div>
<?php endif; ?>
<script>(function () {   // tile 2: who answered, and when, for the ring group or day clicked in tile 1; the Summary switch flips tile 1 between ring groups and days
  var who = <?= json_encode($whoRg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>, hrs = <?= json_encode($hrRg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
      whoD = <?= json_encode($whoDay, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>, hrsD = <?= json_encode($hrDay, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>, dayAll = <?= !empty($dayAll) ? 'true' : 'false' ?>;
  var box = document.getElementById("phWho"), t1 = document.getElementById("phRg"), t2 = document.getElementById("phDay"), t3 = document.getElementById("phDg"), t4 = document.getElementById("phWd"), cur = "", mode = "rg"; if (!box) return;
  function esc(s) { return String(s == null ? "" : s).replace(/[&<>"]/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]; }); }
  function mmss(s) { s = Math.round(s || 0); return Math.floor(s / 60) + ":" + ("0" + (s % 60)).slice(-2); }
  function hh(s) { return s >= 3600 ? Math.floor(s / 3600) + ":" + ("0" + Math.floor((s % 3600) / 60)).slice(-2) + " h" : mmss(s); }
  function ap(h) { return (h % 12 === 0 ? 12 : h % 12) + (h < 12 ? " AM" : " PM"); }
  function show(name, md, label) {
    mode = md || "rg"; cur = name;
    [t1, t2, t4].forEach(function (t) { if (t) Array.prototype.forEach.call(t.querySelectorAll("tr.rgrow, tr.dayrow, tr.wdrow"), function (r) { var on = mode === "rg" ? r.classList.contains("rgrow") && r.getAttribute("data-rg") === name : (mode === "day" ? r.classList.contains("dayrow") && r.getAttribute("data-day") === name : r.classList.contains("wdrow") && r.getAttribute("data-wd") === String(name)); r.classList.toggle("sel", on); }); });
    document.getElementById("phWhoS").textContent = mode === "rg" ? name : (label || name);
    var WH = mode === "day" ? whoD : who, HR = mode === "day" ? hrsD : hrs;
    if (mode === "wd" && dayAll) {   // every loaded day of that weekday added together
      var ws = {}, hs = {}, wdOf = function (d) { return new Date(d + "T12:00:00").getDay() || 7; };
      Object.keys(whoD).forEach(function (d) { if (String(wdOf(d)) === String(name)) whoD[d].forEach(function (x) { var q = ws[x[1]] = ws[x[1]] || [x[0], x[1], 0, 0]; q[2] += x[2]; q[3] += x[3]; }); });
      Object.keys(hrsD).forEach(function (d) { if (String(wdOf(d)) === String(name)) Object.keys(hrsD[d]).forEach(function (k) { var a = hrsD[d][k], t = hs[k] = hs[k] || [0, 0, 0]; for (var i = 0; i < 3; i++) t[i] += a[i] || 0; }); });
      var W1 = {}, H1 = {}; W1[name] = Object.keys(ws).map(function (k) { return ws[k]; }); H1[name] = hs; WH = W1; HR = H1;
    }
    if ((mode === "day" || mode === "wd") && !dayAll) { box.innerHTML = '<p class="empty">Pick dates of about three months or less to see who answered by day.</p>'; return; }
    var w = (WH[name] || []).slice().sort(function (a, b) { return b[2] - a[2]; }), tot = 0, tt = 0;
    w.forEach(function (x) { tot += x[2]; tt += x[3]; });
    var h = '<table class="ph-t"><thead><tr><th>Who</th><th>Ext</th><th class="n">Answered</th><th class="n">Share</th><th class="n">Talk time</th><th class="n">Avg talk</th></tr></thead><tbody>';
    if (!w.length) h += '<tr><td colspan="6" class="dim">Nobody answered these calls in these dates.</td></tr>';
    w.forEach(function (x) { h += "<tr class=\"whorow\" data-ans=\"" + esc(x[1]) + "\"><td>" + esc(x[0]) + "</td><td class=\"dim\">" + esc(x[1]) + "</td><td class=\"n\">" + x[2] + "</td><td class=\"n\">" + (tot ? Math.round(x[2] * 100 / tot) + "%" : "") + "</td><td class=\"n\">" + hh(x[3]) + "</td><td class=\"n\">" + (x[2] ? mmss(x[3] / x[2]) : "") + "</td></tr>"; });
    h += "</tbody></table>";
    var H = HR[name] || {}, ks = Object.keys(H).map(Number).sort(function (a, b) { return a - b; });
    h += '<table class="ph-t" style="margin-top:8px"><thead><tr><th>Time of day</th><th class="n">Calls</th><th class="n">Answered</th><th class="n">Missed</th><th class="n" title="Voicemail or menu">VM / menu</th></tr></thead><tbody>';
    ks.forEach(function (k) { var a = H[k][0] || 0, m = H[k][1] || 0, v = H[k][2] || 0; h += "<tr class=\"whorow\" data-hr=\"" + k + "\"><td data-v=\"" + k + "\">" + ap(k) + " - " + ap((k + 1) % 24) + "</td><td class=\"n\">" + (a + m + v) + "</td><td class=\"n\">" + a + "</td><td class=\"n" + (m ? " neg" : "") + "\">" + m + "</td><td class=\"n\">" + v + "</td></tr>"; });
    box.innerHTML = h + "</tbody></table>";
  }
  if (t1) t1.addEventListener("click", function (e) { var tr = e.target.closest("tr.rgrow"); if (tr) { show(tr.getAttribute("data-rg"), "rg"); if (window.phCalls) window.phCalls({ rg: tr.getAttribute("data-rg") }, tr); } });
  if (t4) t4.addEventListener("click", function (e) { var tr = e.target.closest("tr.wdrow"); if (tr) { show(tr.getAttribute("data-wd"), "wd", tr.getAttribute("data-lab")); if (window.phCalls) window.phCalls({ wd: tr.getAttribute("data-wd") }, tr); } });
  if (t2) t2.addEventListener("click", function (e) { var tr = e.target.closest("tr.dayrow"); if (tr) { show(tr.getAttribute("data-day"), "day", tr.getAttribute("data-lab")); if (window.phCalls) window.phCalls({ day: tr.getAttribute("data-day") }, tr); } });
  box.addEventListener("click", function (e) { var tr = e.target.closest("tr.whorow"); if (!tr || !window.phCalls) return; var b = mode === "day" ? { day: cur } : (mode === "wd" ? { wd: cur } : { rg: cur });
    if (tr.hasAttribute("data-ans")) b.ans = tr.getAttribute("data-ans"); else b.hr = tr.getAttribute("data-hr"); window.phCalls(b, tr); });
  if (t3) t3.addEventListener("click", function (e) { var td = e.target.closest("td.dgc, td.dgd"); if (!td) return; var d = td.getAttribute("data-day"), g = td.getAttribute("data-rg");
    show(d, "day", td.getAttribute("data-lab")); if (window.phCalls) window.phCalls(g ? { day: d, rg: g } : { day: d }, null); td.classList.add("sel"); });
  var seg = document.querySelector(".ph-seg");
  if (seg) seg.addEventListener("click", function (e) { var bt = e.target.closest("button[data-v]"); if (!bt) return; var v = bt.getAttribute("data-v");
    Array.prototype.forEach.call(seg.querySelectorAll("button"), function (x) { x.classList.toggle("on", x === bt); });
    Array.prototype.forEach.call(document.querySelectorAll("[data-sum]"), function (n) { n.hidden = n.getAttribute("data-sum") !== v; });
    var r = v === "rg" ? (t1 && t1.querySelector("tr.rgrow")) : (v === "day" ? (t2 && t2.querySelector("tr.dayrow")) : (v === "wd" ? (t4 && (t4.querySelector("tr.peak") || t4.querySelector("tr.wdrow"))) : (t3 && t3.querySelector("td.dgd")))); if (r) { if (v === "rg") show(r.getAttribute("data-rg"), "rg"); else if (v === "wd") show(r.getAttribute("data-wd"), "wd", r.getAttribute("data-lab")); else show(r.getAttribute("data-day"), "day", r.getAttribute("data-lab")); } });
  var first = t1 && t1.querySelector("tr.rgrow"); if (first) show(first.getAttribute("data-rg"), "rg");
})();</script>
<script>(function () {   // every column in the four tiles sorts when its heading is clicked (click again to reverse), as on the other Fuel pages
  var flow = document.querySelector(".ph-flow"); if (!flow) return;
  function key(td) {
    if (td.dataset && td.dataset.v !== undefined && td.dataset.v !== "") return { n: parseFloat(td.dataset.v) };
    var t = (td.textContent || "").replace(/\s+/g, " ").trim(); if (t === "") return null;
    var m = t.match(/^(\d+):(\d{2})( h)?$/); if (m) return { n: parseInt(m[1], 10) * 60 + parseInt(m[2], 10) };
    var c = t.replace(/[$,%\s]/g, ""); if (/^-?\d+(\.\d+)?$/.test(c)) return { n: parseFloat(c) };
    return { s: t.toLowerCase() };
  }
  flow.addEventListener("click", function (e) {
    var th = e.target.closest("th"); if (!th || th.closest("tr.legs")) return;
    var tb = th.closest("table.ph-t"); if (!tb || !tb.tBodies[0]) return;
    var ci = Array.prototype.indexOf.call(th.parentNode.children, th), body = tb.tBodies[0], asc = th.getAttribute("data-dir") !== "asc";
    Array.prototype.forEach.call(body.querySelectorAll("tr.legs"), function (r) { r.remove(); });
    var rows = Array.prototype.slice.call(body.rows).map(function (r, i) { return { r: r, i: i, k: r.cells[ci] ? key(r.cells[ci]) : null }; });
    rows.sort(function (a, b) {
      if (!a.k && !b.k) return a.i - b.i; if (!a.k) return 1; if (!b.k) return -1;   // blanks always last
      var x = a.k.n !== undefined && b.k.n !== undefined ? a.k.n - b.k.n : String(a.k.s !== undefined ? a.k.s : a.k.n).localeCompare(String(b.k.s !== undefined ? b.k.s : b.k.n));
      return (asc ? x : -x) || a.i - b.i;
    });
    rows.forEach(function (x) { body.appendChild(x.r); });
    Array.prototype.forEach.call(th.parentNode.children, function (h) { h.removeAttribute("data-dir"); }); th.setAttribute("data-dir", asc ? "asc" : "desc");
  });
})();</script>
<script>(function () {   // Expand / Collapse on each of the four tiles
  var flow = document.querySelector(".ph-flow"); if (!flow) return;
  Array.prototype.forEach.call(flow.querySelectorAll(":scope > .fx-card"), function (card) {
    var h = card.querySelector(".ph-h"); if (!h) return; var b = document.createElement("button"); b.type = "button"; b.className = "fs-xb"; b.textContent = "Expand"; b.title = "Show this block at full size";
    b.addEventListener("click", function () { var on = !card.classList.contains("ph-xl"); Array.prototype.forEach.call(flow.children, function (c) { c.classList.remove("ph-xl"); var x = c.querySelector(".fs-xb"); if (x) x.textContent = "Expand"; }); if (on) { card.classList.add("ph-xl"); b.textContent = "Collapse"; } flow.classList.toggle("ph-focus", on); });
    h.appendChild(b); });
})();</script>
<script>(function () {   // Call search: click a call for its legs; click a pill or a row in the other tiles to list just those calls
  var card = document.getElementById("phCallsCard"), URL1 = <?= json_encode(BASE_URL . '/it/phone-calls/legs.php') ?>; if (!card) return;
  function esc(s) { return String(s == null ? "" : s).replace(/[&<>"]/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]; }); }
  card.addEventListener("click", function (e) {
    var cl = e.target.closest("a.ph-clr"); if (cl) { e.preventDefault(); load({}, null); return; }
    var tr = e.target.closest("#phCalls tr.call"); if (!tr) return; var nx = tr.nextElementSibling;
    if (nx && nx.classList.contains("legs")) { nx.remove(); return; }
    var row = document.createElement("tr"); row.className = "legs"; row.innerHTML = '<td colspan="9">loading …</td>'; tr.parentNode.insertBefore(row, tr.nextSibling);
    fetch(URL1 + "?d=" + encodeURIComponent(tr.getAttribute("data-d")) + "&k=" + encodeURIComponent(tr.getAttribute("data-k")), { credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.success) { row.firstChild.textContent = j.error || "could not load"; return; }
      var h = '<table class="ph-t"><thead><tr><th>Time</th><th>Status</th><th class="n">Secs</th><th>From</th><th>To</th><th>Ring group</th></tr></thead><tbody>';
      var anyAns = j.legs.some(function (l) { return String(l.status).toUpperCase() === "ANSWERED"; });
      j.legs.forEach(function (l) { var stt = String(l.status).toUpperCase(), lab = (anyAns && stt !== "ANSWERED") ? "Also rang" : l.status; h += "<tr><td class=\"in\">" + esc(l.t) + "</td><td class=\"in\">" + esc(lab) + "</td><td class=\"in n\">" + esc(l.sec) + "</td><td class=\"in\">" + esc(l.from) + "</td><td class=\"in\">" + esc(l.to) + "</td><td class=\"in\">" + esc(l.rg) + "</td></tr>"; });
      row.firstChild.innerHTML = h + "</tbody></table>";
    }).catch(function () { row.firstChild.textContent = "could not load"; });
  });
  var seq = 0;
  function load(f, from) {   // f: dir, res, rg, ans, x, hr (anything not given is cleared); the page itself is fetched again and only this tile is swapped
    Array.prototype.forEach.call(document.querySelectorAll(".ph-flow tr.sel:not(.rgrow), .ph-flow td.sel"), function (n) { n.classList.remove("sel"); });
    if (from && !from.classList.contains("rgrow")) from.classList.add("sel");
    var u = new URL(location.href), keys = ["rg", "ans", "x", "hr", "day", "wd"]; keys.forEach(function (k) { u.searchParams.delete(k); });
    Object.keys(f).forEach(function (k) { if (f[k] !== "" && f[k] != null) u.searchParams.set(k, f[k]); else u.searchParams.delete(k); });
    var my = ++seq, small = card.querySelector(".ph-h small"); card.style.opacity = ".55";
    fetch(u.toString(), { credentials: "same-origin" }).then(function (r) { return r.text(); }).then(function (t) {
      if (my !== seq) return;
      var nc = new DOMParser().parseFromString(t, "text/html").getElementById("phCallsCard"); if (!nc) throw new Error("no tile");
      var h = card.querySelector(".ph-h"), nh = nc.querySelector(".ph-h");
      h.querySelector("small").innerHTML = nh.querySelector("small").innerHTML;
      while (h.nextSibling) h.parentNode.removeChild(h.nextSibling);
      var n = nh.nextSibling; while (n) { var nx2 = n.nextSibling; h.parentNode.appendChild(n); n = nx2; }
      var nd = new DOMParser().parseFromString(t, "text/html"), oc = document.getElementById("phExtCard"), nc2 = nd.getElementById("phExtCard");
      if (oc && nc2) { var oh = oc.querySelector(".ph-h"), nh2 = nc2.querySelector(".ph-h"); oh.querySelector("small").innerHTML = nh2.querySelector("small").innerHTML;
        while (oh.nextSibling) oh.parentNode.removeChild(oh.nextSibling); var n2 = nh2.nextSibling; while (n2) { var nx3 = n2.nextSibling; oh.parentNode.appendChild(n2); n2 = nx3; } }
      card.style.opacity = "";
    }).catch(function () { if (my === seq) { card.style.opacity = ""; small.textContent = "could not load"; } });
  }
  window.phCalls = load;
  var ex = document.getElementById("phExtCard"); if (ex) ex.addEventListener("click", function (e) { var tr = e.target.closest("tr.exrow"); if (tr) load({ x: tr.getAttribute("data-x") }, tr); });
})();</script>
<script>(function () { var f = document.getElementById("phForm"); if (!f) return;   // same as the other Fuel pages: Enter or leaving the box searches, with the Loading data pill
  function go() { var p = document.getElementById("fxLoad"); if (p) p.classList.add("on"); setTimeout(function () { f.submit(); }, 60); }
  Array.prototype.forEach.call(f.querySelectorAll("select, input[type=date]"), function (i) { i.addEventListener("change", go); });
  var st = document.getElementById("phStats"); if (st && f.dir && f.res) st.addEventListener("click", function (e) {   // a pill filters all four tiles; click it again to clear
    var s = e.target.closest(".stat.clk"); if (!s) return; var q = s.getAttribute("data-f").split("|"), on = s.classList.contains("sel");
    f.dir.value = on ? "" : q[0]; f.res.value = on ? "" : q[1]; go(); });
  Array.prototype.forEach.call(f.querySelectorAll("input.ftTxt"), function (i) { i.addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); go(); } }); i.addEventListener("blur", function () { if (i.defaultValue !== i.value) go(); }); });
})();</script>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
