<?php
/*
 * Asset Washes: upload a truck or trailer wash log (Task 25) and see the
 * invoices by vendor. The upload saves through wash_upload (WASH_DB_USER /
 * WASH_DB_PASS); the summary reads through the portal's report_ro connection.
 * Invoice cost entry, PDF import and the vendor list pages are built on the
 * intranet side (see HANDOFF_ForIntranet_AssetWashes.md).
 */
$pageTitle = 'Asset Washes';
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/asset_washes_lib.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['wash_csrf'])) $_SESSION['wash_csrf'] = bin2hex(random_bytes(16));

function wash_pill(string $status): string
{
    $map = ['OK' => 'pill-success', 'WARNING' => 'pill-nodata', 'FAILED' => 'pill-failed'];
    return '<span class="pill ' . ($map[$status] ?? 'pill-unknown') . '"><span class="pill-dot" aria-hidden="true"></span>' . h($status) . '</span>';
}
function wash_d($ymd): string { if (!$ymd) return '—'; $t = strtotime(substr((string)$ymd, 0, 10)); return $t ? date('M j, Y', $t) : h($ymd); }
function wash_money($v): string { return ($v === null || $v === '') ? '' : number_format((float)$v, 2); }

// ---- Upload ---------------------------------------------------------------
$result = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    @set_time_limit(300);
    if (!hash_equals($_SESSION['wash_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $result = ['status' => 'FAILED', 'message' => 'The page expired. Reload it and upload the file again.', 'lines' => []];
    } elseif (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $err = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
        $why = [UPLOAD_ERR_INI_SIZE => 'the file is larger than the server allows (upload_max_filesize)', UPLOAD_ERR_FORM_SIZE => 'the file is too large',
                UPLOAD_ERR_PARTIAL => 'the upload was interrupted', UPLOAD_ERR_NO_FILE => 'no file was chosen'][$err] ?? "upload error $err";
        $result = ['status' => 'FAILED', 'message' => "Nothing was imported: $why.", 'lines' => []];
    } else {
        $who = $_SERVER['REMOTE_USER'] ?? $_SERVER['PHP_AUTH_USER'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
        $result = wash_import_upload($_FILES['file']['tmp_name'], $_FILES['file']['name'], $who);
    }
}

// ---- Summary by vendor ------------------------------------------------------
$vendors = []; $dbError = null;
try {
    $pdo = get_pdo();
    $vendors = $pdo->query(
        "SELECT V.VendorID, V.VendorName, V.Phone, V.ContactName,
                COUNT(I.InvoiceID) AS Invoices,
                ISNULL(SUM(I.TruckUnits), 0) AS Trucks, ISNULL(SUM(I.TrailerUnits), 0) AS Trailers,
                SUM(CASE WHEN I.InvoiceID IS NOT NULL AND I.Total IS NULL THEN 1 ELSE 0 END) AS NoCost,
                SUM(I.Total) AS Total,
                CONVERT(varchar(10), MIN(I.FirstWashDate), 120) AS FirstWash,
                CONVERT(varchar(10), MAX(I.LastWashDate), 120) AS LastWash
         FROM dbo.WashVendor V
         LEFT JOIN dbo.WashInvoice I ON I.VendorID = V.VendorID
         GROUP BY V.VendorID, V.VendorName, V.Phone, V.ContactName
         ORDER BY CASE WHEN COUNT(I.InvoiceID) = 0 THEN 1 ELSE 0 END, MAX(I.LastWashDate) DESC, V.VendorName"
    )->fetchAll();
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$breadcrumb = 'Asset Washes';
require __DIR__ . '/../includes/header.php';
?>

<h1>Asset Washes</h1>
<p class="subtitle">Upload the truck or trailer wash log (all years in one workbook). New invoices and units are added; anything already loaded is left alone. Invoice cost is entered afterwards.</p>

<form class="filters wash-upload" method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['wash_csrf']) ?>">
    <input type="hidden" name="MAX_FILE_SIZE" value="<?= (int)WASH_MAX_BYTES ?>">
    <label>Wash log (.xlsx)
        <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
    </label>
    <button type="submit">Upload and import</button>
</form>

<?php if ($result): ?>
<section class="wash-result">
    <p><?= wash_pill($result['status']) ?> <?= h($result['message']) ?></p>
    <?php
        $issues = array_filter($result['lines'], function ($l) { return $l[0] !== 'INFO'; });
        $info = array_filter($result['lines'], function ($l) { return $l[0] === 'INFO'; });
    ?>
    <?php if ($issues): ?>
        <ul class="wash-issues"><?php foreach ($issues as $l): ?><li class="wash-<?= strtolower(h($l[0])) ?>"><strong><?= h($l[0]) ?></strong> <?= h($l[1]) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($info): ?>
        <details><summary>Import log (<?= count($info) ?> lines)</summary>
            <ul class="wash-log"><?php foreach ($info as $l): ?><li><?= h($l[1]) ?></li><?php endforeach; ?></ul>
        </details>
    <?php endif; ?>
</section>
<?php endif; ?>

<h2>Vendors</h2>
<?php if ($dbError): ?>
    <p class="empty">The vendor list is unavailable right now (database: <?= h($dbError) ?>).</p>
<?php elseif (!$vendors): ?>
    <p class="empty">No vendors yet. Run the setup script, then upload a wash log.</p>
<?php else: ?>
    <table class="report-table">
        <thead>
            <tr><th>Vendor</th><th>Contact</th><th>Phone</th><th class="num">Invoices</th><th class="num">Truck Washes</th><th class="num">Trailer Washes</th>
                <th class="num">No Cost Yet</th><th class="num">Total Cost</th><th>First Wash</th><th>Last Wash</th></tr>
        </thead>
        <tbody>
            <?php foreach ($vendors as $v): ?>
            <tr>
                <td><?= h($v['VendorName']) ?></td>
                <td><?= h($v['ContactName']) ?></td>
                <td><?= h($v['Phone']) ?></td>
                <td class="num"><?= number_format((int)$v['Invoices']) ?></td>
                <td class="num"><?= number_format((int)$v['Trucks']) ?></td>
                <td class="num"><?= number_format((int)$v['Trailers']) ?></td>
                <td class="num"><?= number_format((int)$v['NoCost']) ?></td>
                <td class="num"><?= wash_money($v['Total']) ?></td>
                <td><?= wash_d($v['FirstWash']) ?></td>
                <td><?= wash_d($v['LastWash']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<style>
    .wash-upload { align-items: flex-end; }
    .wash-result { margin: 1rem 0 1.5rem; }
    .wash-issues { margin: .5rem 0; padding-left: 1.25rem; }
    .wash-issues .wash-warning strong { color: var(--amber, #b7791f); }
    .wash-issues .wash-error strong { color: #c53030; }
    .wash-log { margin: .5rem 0; padding-left: 1.25rem; font-size: .9em; }
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
