<?php
/*
 * PTO Fuel Rebate: upload one workbook at a time (Task 24) and see the claims.
 * Either file can be uploaded; the type is recognised from its content:
 *   Rebate_per_unit_per_Month.xlsx -> dbo.PTORebateMonthly
 *   Client_Status.xlsx (top table)  -> dbo.PTORebateClaim
 * The upload saves through pto_upload (PTO_DB_USER / PTO_DB_PASS); the claims
 * table below reads through the portal's usual report_ro connection.
 */
$pageTitle = 'PTO Fuel Rebate';
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/pto_rebate_lib.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['pto_csrf'])) $_SESSION['pto_csrf'] = bin2hex(random_bytes(16));

function pto_friendly_date($ymd, bool $weekday = false): string
{
    if (!$ymd) return '—';
    $ts = strtotime(substr((string)$ymd, 0, 10));
    return $ts ? date($weekday ? 'D, M j, Y' : 'M j, Y', $ts) : h($ymd);
}
function pto_pill(string $status): string
{
    $map = ['OK' => 'pill-success', 'Received' => 'pill-success', 'WARNING' => 'pill-nodata', 'Pending' => 'pill-nodata',
            'FAILED' => 'pill-failed', 'Different' => 'pill-failed', 'No unit detail' => 'pill-unknown', 'No claim amount' => 'pill-unknown'];
    $cls = $map[$status] ?? 'pill-unknown';
    return '<span class="pill ' . $cls . '"><span class="pill-dot" aria-hidden="true"></span>' . h($status) . '</span>';
}
function pto_amount($v): string { return ($v === null || $v === '') ? '' : number_format((float)$v, 2); }

// ---- Upload ---------------------------------------------------------------
$result = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    @set_time_limit(300);
    if (!hash_equals($_SESSION['pto_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $result = ['status' => 'FAILED', 'message' => 'The page expired. Reload it and upload the file again.', 'lines' => []];
    } elseif (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $err = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
        $why = [UPLOAD_ERR_INI_SIZE => 'the file is larger than the server allows (upload_max_filesize)', UPLOAD_ERR_FORM_SIZE => 'the file is too large',
                UPLOAD_ERR_PARTIAL => 'the upload was interrupted', UPLOAD_ERR_NO_FILE => 'no file was chosen'][$err] ?? "upload error $err";
        $result = ['status' => 'FAILED', 'message' => "Nothing was imported: $why.", 'lines' => []];
    } else {
        $who = $_SERVER['REMOTE_USER'] ?? $_SERVER['PHP_AUTH_USER'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
        $result = pto_import_upload($_FILES['file']['tmp_name'], $_FILES['file']['name'], $who);
    }
}

// ---- Claims ---------------------------------------------------------------
$claims = []; $dbError = null; $lastLoad = null;
try {
    $pdo = get_pdo();
    $claims = $pdo->query(
        "SELECT CONVERT(varchar(10), [Period Start], 120) AS PeriodStart, CONVERT(varchar(10), [Period End], 120) AS PeriodEnd,
                [Claim Type] AS ClaimType, Status, [Pending] AS Pending, [Received] AS Received,
                CONVERT(varchar(10), [Status Updated On], 120) AS StatusUpdatedOn,
                Units, [Unit Months] AS UnitMonths, [Unit Detail Total] AS UnitDetailTotal, [Difference] AS Diff, [Check Status] AS CheckStatus
         FROM dbo.vPTORebateClaimCheck
         ORDER BY [Period Start] DESC, [Claim Type]"
    )->fetchAll();
    $lastLoad = $pdo->query(
        "SELECT CONVERT(varchar(19), MAX(D), 120) AS D FROM (
             SELECT MAX(ISNULL(UpdatedDateTime, ImportDateTime)) AS D FROM dbo.PTORebateMonthly
             UNION ALL SELECT MAX(ISNULL(UpdatedDateTime, ImportDateTime)) FROM dbo.PTORebateClaim) AS X"
    )->fetchColumn();
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}
$totPending = 0; $totReceived = 0;
foreach ($claims as $c) { $totPending += (float)$c['Pending']; $totReceived += (float)$c['Received']; }

$breadcrumb = 'PTO Fuel Rebate';
require __DIR__ . '/../includes/header.php';
?>

<h1>PTO Fuel Rebate</h1>
<p class="subtitle">Upload the files from Holly Transportation Services when they arrive, one at a time: the rebate per unit per month workbook or the client status sheet. Re-uploading a newer copy updates what changed.</p>

<form class="filters pto-upload" method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['pto_csrf']) ?>">
    <input type="hidden" name="MAX_FILE_SIZE" value="<?= (int)PTO_MAX_BYTES ?>">
    <label>Workbook (.xlsx)
        <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
    </label>
    <button type="submit">Upload and import</button>
</form>

<?php if ($result): ?>
<section class="pto-result">
    <p><?= pto_pill($result['status']) ?> <?= h($result['message']) ?></p>
    <?php
        $issues = array_filter($result['lines'], function ($l) { return $l[0] !== 'INFO'; });
        $info = array_filter($result['lines'], function ($l) { return $l[0] === 'INFO'; });
    ?>
    <?php if ($issues): ?>
        <ul class="pto-issues">
            <?php foreach ($issues as $l): ?><li class="pto-<?= strtolower(h($l[0])) ?>"><strong><?= h($l[0]) ?></strong> <?= h($l[1]) ?></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($info): ?>
        <details><summary>Import log (<?= count($info) ?> lines)</summary>
            <ul class="pto-log"><?php foreach ($info as $l): ?><li><?= h($l[1]) ?></li><?php endforeach; ?></ul>
        </details>
    <?php endif; ?>
</section>
<?php endif; ?>

<h2>Claims</h2>
<?php if ($dbError): ?>
    <p class="empty">The claims are unavailable right now (database: <?= h($dbError) ?>).</p>
<?php elseif (!$claims): ?>
    <p class="empty">No claims loaded yet. Upload the client status sheet.</p>
<?php else: ?>
    <p class="subtitle">Unit detail is the rebate per unit per month for the claim period; it should equal the claim. Last change <?= h($lastLoad ? date('D, M j, Y g:i A', strtotime($lastLoad)) : '—') ?>.</p>
    <div class="table-wrap">
    <table class="report-table">
        <thead>
            <tr>
                <th>Period</th><th>Claim Type</th><th>Status</th><th class="num">Pending</th><th class="num">Received</th>
                <th>Status Updated</th><th class="num">Units</th><th class="num">Unit Detail</th><th class="num">Difference</th><th>Check</th>
            </tr>
        </thead>
        <tbody>
            <tr class="total-row">
                <td><strong>Total</strong></td><td></td><td></td>
                <td class="num"><strong><?= pto_amount($totPending) ?></strong></td>
                <td class="num"><strong><?= pto_amount($totReceived) ?></strong></td>
                <td></td><td></td><td></td><td></td><td></td>
            </tr>
            <?php foreach ($claims as $c): ?>
            <tr>
                <td><?= pto_friendly_date($c['PeriodStart']) ?> to <?= pto_friendly_date($c['PeriodEnd']) ?></td>
                <td><?= h($c['ClaimType']) ?></td>
                <td><?= pto_pill($c['Status']) ?></td>
                <td class="num"><?= pto_amount($c['Pending']) ?></td>
                <td class="num"><?= pto_amount($c['Received']) ?></td>
                <td><?= pto_friendly_date($c['StatusUpdatedOn'], true) ?></td>
                <td class="num"><?= h($c['Units']) ?></td>
                <td class="num"><?= pto_amount($c['UnitDetailTotal']) ?></td>
                <td class="num<?= ($c['CheckStatus'] === 'Different') ? ' num-bad' : '' ?>"><?= pto_amount($c['Diff']) ?></td>
                <td><?= pto_pill($c['CheckStatus']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>

<style>
    .pto-upload { align-items: flex-end; }
    .pto-result { margin: 1rem 0 1.5rem; }
    .pto-issues { margin: .5rem 0; padding-left: 1.25rem; }
    .pto-issues .pto-warning strong { color: var(--amber, #b7791f); }
    .pto-issues .pto-error strong { color: #c53030; }
    .pto-log { margin: .5rem 0; padding-left: 1.25rem; font-size: .9em; }
    .table-wrap { max-height: 70vh; overflow-y: auto; }
    .table-wrap thead th, .table-wrap .total-row td { position: sticky; background: var(--surface, #fff); z-index: 1; }
    .table-wrap thead th { top: 0; }
    .table-wrap .total-row td { top: 2.25rem; }
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
