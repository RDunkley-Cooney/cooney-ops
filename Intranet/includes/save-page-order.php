<?php
// JSON POST endpoint backing the "Reorder cards" control on every hub page (and the
// home page). Any logged-in user can reorder their OWN view -- this only ever writes
// dbo.UserPageOrder rows for current_user(), never touches anyone else's order or the
// site-wide default (dbo.AppPages.SortOrder).
//
// POST fields:
//   parent_page_key -- the PageKey of the landing page whose children are being
//                       reordered (e.g. "fuel"), or "" for the home page's own
//                       top-level cards.
//   page_keys[]      -- the PageKeys in the user's desired order.
define('API_ENDPOINT', true);
require __DIR__ . '/functions.php';

header('Content-Type: application/json');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Not logged in']);
    exit;
}

$parentKey = trim((string)($_POST['parent_page_key'] ?? ''));
$pageKeys = array_map('strval', (array)($_POST['page_keys'] ?? []));

if (!$pageKeys) {
    http_response_code(400);
    echo json_encode(['error' => 'No pages given']);
    exit;
}

try {
    $pdo = get_pdo();

    if ($parentKey === '') {
        $stmt = $pdo->query('SELECT PageID, PageKey FROM dbo.AppPages WHERE ParentPageID IS NULL');
    } else {
        $stmt = $pdo->prepare(
            'SELECT c.PageID, c.PageKey
             FROM dbo.AppPages c
             INNER JOIN dbo.AppPages p ON p.PageID = c.ParentPageID
             WHERE p.PageKey = :pk'
        );
        $stmt->execute([':pk' => $parentKey]);
    }

    $byKey = [];
    foreach ($stmt->fetchAll() as $row) {
        $byKey[$row['PageKey']] = (int)$row['PageID'];
    }

    $access = get_pdo_access();
    $del = $access->prepare('DELETE FROM dbo.UserPageOrder WHERE UserID = :u AND PageID = :p');
    $ins = $access->prepare('INSERT INTO dbo.UserPageOrder (UserID, PageID, SortOrder) VALUES (:u, :p, :s)');

    // No transaction wrapper here on purpose -- this table is just a personal sort
    // order, so a partial write in the unlikely event of a mid-loop failure just means
    // some pages fall back to the site default order, not a data-integrity problem.
    $order = 10;
    foreach ($pageKeys as $key) {
        if (!isset($byKey[$key])) {
            continue; // ignore anything that isn't actually a child of $parentKey
        }
        $pageId = $byKey[$key];
        $del->execute([':u' => (int)$user['UserID'], ':p' => $pageId]);
        $ins->execute([':u' => (int)$user['UserID'], ':p' => $pageId, ':s' => $order]);
        $order += 10;
    }

    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => safe_err($e)]);
}
