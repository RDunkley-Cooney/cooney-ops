<?php
// Admin tool: restrict/unrestrict individual pages for one user at a time, via
// dbo.UserPagePermission.
//
// Pure per-user model -- no global/site-wide switch of any kind (see includes/auth.php's
// user_can_access_page()): pick a user, check the pages they should NOT see, save. Every
// page starts open to every logged-in user; checking a box here is what blocks it, and
// only for that one user -- restricting or unrestricting one user's access never changes
// what anyone else can see. A page not yet in the catalog isn't listed here and stays
// open to everyone.
$pageTitle = 'Manage Permissions';
require __DIR__ . '/../../includes/functions.php';
require_admin();

$pdo = get_pdo();
$notice = '';
$error = '';

function redirect_with(int $userId, string $key, string $value): void {
    $url = rtrim(BASE_URL, '/') . '/admin/permissions/?' . $key . '=' . urlencode($value);
    if ($userId > 0) {
        $url .= '&user_id=' . $userId;
    }
    header('Location: ' . $url);
    exit;
}

// ---- Load users (for the picker) ----
$users = [];
try {
    $users = $pdo->query('SELECT UserID, Username, DisplayName, IsAdmin, IsActive FROM dbo.AppUsers ORDER BY Username ASC')->fetchAll();
} catch (Throwable $e) {
    $error = 'Could not load users: ' . safe_err($e);
}

// ---- Load the full page catalog, landing pages with their children nested ----
try {
    $allPages = $pdo->query(
        'SELECT PageID, ParentPageID, PageKey, DisplayName, RelativePath, SortOrder, IsActive
         FROM dbo.AppPages ORDER BY CASE WHEN ParentPageID IS NULL THEN 0 ELSE 1 END, SortOrder ASC'
    )->fetchAll();
} catch (Throwable $e) {
    $allPages = [];
    $error = $error !== '' ? $error : ('Could not load the page catalog: ' . safe_err($e));
}

$landings = [];
$childrenByParent = [];
foreach ($allPages as $p) {
    $pid = (int)$p['PageID'];
    if ($p['ParentPageID'] === null) {
        $landings[$pid] = $p;
    } else {
        $childrenByParent[(int)$p['ParentPageID']][] = $p;
    }
}

$selectedUserId = (int)($_GET['user_id'] ?? $_POST['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_permissions' && $selectedUserId > 0) {
        $restrictedPageIds = array_map('intval', (array)($_POST['page_ids'] ?? []));
        try {
            $access = get_pdo_access();
            $del = $access->prepare('DELETE FROM dbo.UserPagePermission WHERE UserID = :u');
            $del->execute([':u' => $selectedUserId]);
            $ins = $access->prepare('INSERT INTO dbo.UserPagePermission (UserID, PageID) VALUES (:u, :p)');
            foreach ($restrictedPageIds as $pid) {
                $ins->execute([':u' => $selectedUserId, ':p' => $pid]);
            }
            redirect_with($selectedUserId, 'notice', 'Permissions saved.');
        } catch (Throwable $e) {
            $error = 'Save failed: ' . safe_err($e);
        }
    }
}

if (isset($_GET['notice'])) {
    $notice = (string)$_GET['notice'];
}

// ---- Which pages is the selected user currently restricted from? ----
$restrictedForUser = [];
if ($selectedUserId > 0) {
    try {
        $stmt = $pdo->prepare('SELECT PageID FROM dbo.UserPagePermission WHERE UserID = :u');
        $stmt->execute([':u' => $selectedUserId]);
        foreach ($stmt->fetchAll() as $r) {
            $restrictedForUser[(int)$r['PageID']] = true;
        }
    } catch (Throwable $e) {
        // leave empty -- form will just show nothing checked
    }
}

$selectedUser = null;
foreach ($users as $u) {
    if ((int)$u['UserID'] === $selectedUserId) { $selectedUser = $u; break; }
}

$breadcrumb = '<a href="' . h(BASE_URL) . '/">Home</a> &rsaquo; Manage Permissions';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.admin-wrap { max-width: 760px; }
.perm-picker { margin-top: 8px; display: flex; gap: 10px; align-items: center; }
.perm-picker select { padding: 7px 9px; border: 1px solid var(--line); border-radius: 6px; font-size: 14px; font-family: var(--font-ui); min-width: 240px; }
.perm-notice { background: var(--success-soft); color: var(--success); border-radius: 6px; padding: 10px 12px; margin: 16px 0; font-size: 14px; }
.perm-error { background: var(--fail-soft); color: var(--fail); border-radius: 6px; padding: 10px 12px; margin: 16px 0; font-size: 14px; }
.perm-info { background: var(--accent-soft); color: var(--ink); border-radius: 6px; padding: 10px 12px; margin: 14px 0 20px; font-size: 13px; line-height: 1.5; }
.perm-section { margin-top: 24px; }
.perm-section .section-desc { font-size: 13px; color: var(--ink-soft); margin: 0 0 12px; }
.perm-group { margin-top: 14px; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
.perm-group-header { background: var(--paper); padding: 10px 14px; font-weight: 600; font-size: 14px; border-bottom: 1px solid var(--line); display: flex; align-items: center; gap: 8px; }
.perm-row { display: flex; align-items: center; gap: 10px; padding: 8px 14px 8px 30px; border-bottom: 1px solid var(--line); font-size: 14px; }
.perm-row:last-child { border-bottom: none; }
.perm-row label { flex: 1; cursor: pointer; }
.perm-save-bar { margin-top: 16px; }
.admin-btn { padding: 9px 18px; border: none; border-radius: 6px; background: var(--accent); color: #fff; font-size: 14px; font-weight: 600; cursor: pointer; }
.admin-btn:hover { background: #234a6c; }
</style>

<section class="admin-wrap">
    <h1>Manage Permissions</h1>
    <p class="subtitle">Every page is open to everyone by default. Choose a user below and check a page to restrict just that user from it -- nothing about it is global.</p>

    <?php if ($notice !== ''): ?><div class="perm-notice"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="perm-error"><?= h($error) ?></div><?php endif; ?>

    <div class="perm-section" style="margin-top:8px;">
        <form class="perm-picker" method="get" action="">
            <label for="user_id">Choose a user:</label>
            <select name="user_id" id="user_id" onchange="this.form.submit()">
                <option value="0">-- select a user --</option>
                <?php foreach ($users as $u): ?>
                    <option value="<?= (int)$u['UserID'] ?>" <?= $selectedUserId === (int)$u['UserID'] ? 'selected' : '' ?>>
                        <?= h($u['Username']) ?><?= !empty($u['IsAdmin']) ? ' (admin)' : '' ?><?= !((int)$u['IsActive']) ? ' (deactivated)' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>

        <?php if ($selectedUser): ?>
            <?php if (!empty($selectedUser['IsAdmin'])): ?>
                <div class="perm-info">
                    <strong><?= h($selectedUser['Username']) ?></strong> is an admin, so they can already see every page
                    regardless of what's checked below -- admins bypass permission checks entirely. Restrictions for this
                    user only take effect if their admin flag is later removed.
                </div>
            <?php endif; ?>

            <form method="post" action="">
                <input type="hidden" name="action" value="save_permissions">
                <input type="hidden" name="user_id" value="<?= (int)$selectedUser['UserID'] ?>">

                <?php foreach ($landings as $landingId => $landing): ?>
                    <div class="perm-group">
                        <div class="perm-group-header">
                            <input type="checkbox" id="page_<?= (int)$landingId ?>" name="page_ids[]" value="<?= (int)$landingId ?>"
                                   <?= isset($restrictedForUser[$landingId]) ? 'checked' : '' ?>>
                            <label for="page_<?= (int)$landingId ?>" style="flex:1; cursor:pointer;"><?= h($landing['DisplayName']) ?></label>
                        </div>
                        <?php foreach (($childrenByParent[$landingId] ?? []) as $child): $cid = (int)$child['PageID']; ?>
                            <div class="perm-row">
                                <input type="checkbox" id="page_<?= $cid ?>" name="page_ids[]" value="<?= $cid ?>"
                                       <?= isset($restrictedForUser[$cid]) ? 'checked' : '' ?>>
                                <label for="page_<?= $cid ?>"><?= h($child['DisplayName']) ?></label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>

                <div class="perm-save-bar">
                    <button type="submit" class="admin-btn">Save restrictions for <?= h($selectedUser['Username']) ?></button>
                </div>
            </form>
        <?php elseif ($selectedUserId > 0): ?>
            <p class="empty">That user could not be found.</p>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
