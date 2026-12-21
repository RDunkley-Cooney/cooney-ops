<?php
/**
 * Driver Day: the driver's file card (pop-out when the driver's name is clicked).
 * GET d=<ELD username>  ->  { ok, found, name, terminal, emp, phone, email, hire, seniority, years, comments }
 * Source: dbo.vDriverAssetInfo (the Drivers list). The ELD username is matched to the PeopleNet ID, the ID or the Emp #; failing that, to the name. Read only.
 */
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('telematics-driver-day');
header('Content-Type: application/json');
$u = trim((string)($_GET['d'] ?? ''));
$norm = function ($v) { return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]/', ' ', strtolower((string)$v)))); };
try {
    if ($u === '') { echo json_encode(['ok' => true, 'found' => false]); exit; }
    $pdo = get_pdo();
    $fn = ''; $ln = '';
    try { $s = $pdo->prepare("SELECT TOP 1 DriverFirstName AS fn, DriverLastName AS ln FROM dbo.vPSDriverLog WHERE DriverUsername = :u"); $s->execute([':u' => $u]); if ($r = $s->fetch(PDO::FETCH_ASSOC)) { $fn = trim((string)$r['fn']); $ln = trim((string)$r['ln']); } } catch (Throwable $e) { }
    $hasP = false; try { $hasP = (bool)$pdo->query("SELECT COL_LENGTH('dbo.DriverAssetInfo', 'PNetDriverID')")->fetchColumn(); } catch (Throwable $e) { }
    $rows = $pdo->query("SELECT LTRIM(RTRIM([Emp #])) AS Emp, " . ($hasP ? "LTRIM(RTRIM(PNetDriverID))" : "CAST(NULL AS varchar(10))") . " AS Pnet, LTRIM(RTRIM([ID])) AS Id, Driver, Terminal, Phone, Email,
        CONVERT(varchar(10), [Hire Date], 23) AS Hire, CONVERT(varchar(10), Seniority, 23) AS Sen, Years, Comments, [Last Day] AS LastDay
        FROM dbo.vDriverAssetInfo ORDER BY CASE WHEN [Last Day] IS NULL THEN 0 ELSE 1 END, [Last Day] DESC")->fetchAll(PDO::FETCH_ASSOC);
    $hit = null; $uu = strtolower($u);
    foreach ($rows as $r) { foreach (['Pnet', 'Id', 'Emp'] as $k) if ((string)$r[$k] !== '' && strtolower((string)$r[$k]) === $uu) { $hit = $r; break 2; } }
    if (!$hit && $ln !== '') {
        $want = $norm($fn . ' ' . $ln); $wantR = $norm($ln . ' ' . $fn);
        foreach ($rows as $r) { $nm = (string)$r['Driver']; $a = $norm(str_replace(',', ' ', $nm)); if ($a !== '' && ($a === $wantR || $a === $want)) { $hit = $r; break; } }
    }
    $rank = null; $of = 0;   // seniority rank among the active drivers of the same terminal (1 = most senior; the same date shares a rank)
    if ($hit && (string)$hit['Sen'] !== '' && ($hit['LastDay'] === null || strtotime((string)$hit['LastDay']) > time())) {
        $rank = 1;
        foreach ($rows as $r) {
            if ($r['LastDay'] !== null && strtotime((string)$r['LastDay']) <= time()) continue;
            if ((string)$r['Sen'] === '' || strcasecmp(trim((string)$r['Terminal']), trim((string)$hit['Terminal'])) !== 0) continue;
            $of++; if ((string)$r['Sen'] < (string)$hit['Sen']) $rank++;
        }
    }
    if (!$hit) { echo json_encode(['ok' => true, 'found' => false, 'name' => trim($ln . ', ' . $fn, ' ,')]); exit; }
    echo json_encode(['ok' => true, 'found' => true, 'name' => (string)$hit['Driver'], 'terminal' => (string)$hit['Terminal'], 'emp' => (string)$hit['Emp'], 'phone' => (string)$hit['Phone'],
        'email' => (string)$hit['Email'], 'hire' => (string)$hit['Hire'], 'seniority' => (string)$hit['Sen'], 'rank' => $rank, 'of' => $of, 'years' => $hit['Years'] === null ? null : (float)$hit['Years'],
        'left' => $hit['LastDay'] !== null && strtotime((string)$hit['LastDay']) <= time(), 'comments' => (string)$hit['Comments']]);
} catch (Throwable $e) { echo json_encode(['ok' => false, 'error' => safe_err($e)]); }
