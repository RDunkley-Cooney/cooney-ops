<?php
// Admin tool: roles and the cards on each role's page (sql/223). Pick a role, tick the pages that
// belong on its page, number them to set the order. Who holds a role is set on Manage users.
$pageTitle = 'Manage Roles';
require __DIR__ . '/../../includes/functions.php';
require_admin();
notes_button_start('admin-roles');

$pdo = get_pdo();
$notice = ''; $error = '';
function redirect_roles(int $roleId, string $msg): void {
    header('Location: ' . rtrim(BASE_URL, '/') . '/admin/roles/?role_id=' . $roleId . '&notice=' . urlencode($msg));
    exit;
}
$roleId = (int)($_GET['role_id'] ?? $_POST['role_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        $acc = get_pdo_access();
        if ($action === 'add_role') {
            $name = trim((string)($_POST['name'] ?? ''));
            $key = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
            if ($name === '' || $key === '') { $error = 'Give the role a name.'; }
            else {
                $st = $pdo->prepare('SELECT 1 FROM dbo.AppRole WHERE RoleKey = :k'); $st->execute([':k' => $key]);
                if ($st->fetch()) { $error = 'A role with that name already exists.'; }
                else {
                    $sort = (int)$pdo->query('SELECT ISNULL(MAX(SortOrder),0)+1 FROM dbo.AppRole')->fetchColumn();
                    $acc->prepare('INSERT INTO dbo.AppRole (RoleKey, DisplayName, SortOrder) VALUES (:k,:n,:s)')->execute([':k' => $key, ':n' => $name, ':s' => $sort]);
                    $acc->prepare("INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder) VALUES (NULL, :pk, :n, :rp, :s)")
                        ->execute([':pk' => 'role-' . $key, ':n' => $name, ':rp' => '/role/?r=' . $key, ':s' => 100 + $sort]);
                    $newId = (int)$pdo->query("SELECT RoleID FROM dbo.AppRole WHERE RoleKey = " . $pdo->quote($key))->fetchColumn();
                    redirect_roles($newId, 'Role added.');
                }
            }
        } elseif ($roleId > 0 && $action === 'save_role') {
            $name = trim((string)($_POST['name'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            if ($name === '') { $error = 'The role needs a name.'; }
            else {
                $acc->prepare('UPDATE dbo.AppRole SET DisplayName = :n, Description = :d, ShowCalendar = :c WHERE RoleID = :r')
                    ->execute([':n' => $name, ':d' => $desc !== '' ? $desc : null, ':c' => !empty($_POST['show_calendar']) ? 1 : 0, ':r' => $roleId]);
                $acc->prepare("UPDATE dbo.AppPages SET DisplayName = :n WHERE PageKey = 'role-' + (SELECT RoleKey FROM dbo.AppRole WHERE RoleID = :r)")
                    ->execute([':n' => $name, ':r' => $roleId]);
                $ids = array_map('intval', (array)($_POST['page_ids'] ?? []));
                $ord = (array)($_POST['ord'] ?? []);
                usort($ids, function ($a, $b) use ($ord) { return ((int)($ord[$a] ?? 999)) <=> ((int)($ord[$b] ?? 999)) ?: $a <=> $b; });
                $acc->beginTransaction();
                $acc->prepare('DELETE FROM dbo.AppRolePage WHERE RoleID = :r')->execute([':r' => $roleId]);
                $ins = $acc->prepare('INSERT INTO dbo.AppRolePage (RoleID, PageID, SortOrder) VALUES (:r,:p,:s)');
                foreach ($ids as $i => $pid) $ins->execute([':r' => $roleId, ':p' => $pid, ':s' => $i + 1]);
                $acc->commit();
                redirect_roles($roleId, 'Saved.');
            }
        } elseif ($roleId > 0 && $action === 'toggle_active') {
            $acc->prepare('UPDATE dbo.AppRole SET IsActive = CASE WHEN IsActive = 1 THEN 0 ELSE 1 END WHERE RoleID = :r')->execute([':r' => $roleId]);
            redirect_roles($roleId, 'Updated.');
        }
    } catch (Throwable $e) {
        $error = 'Save failed: ' . safe_err($e);
    }
}
if (isset($_GET['notice'])) $notice = (string)$_GET['notice'];

$roles = []; $allPages = []; $chosen = [];
try {
    $roles = $pdo->query('SELECT RoleID, RoleKey, DisplayName, Description, IsActive, SortOrder, ShowCalendar FROM dbo.AppRole ORDER BY SortOrder, DisplayName')->fetchAll();
    $allPages = $pdo->query("SELECT PageID, ParentPageID, PageKey, DisplayName FROM dbo.AppPages WHERE IsActive = 1 AND PageKey NOT LIKE 'role-%' ORDER BY CASE WHEN ParentPageID IS NULL THEN 0 ELSE 1 END, SortOrder, DisplayName")->fetchAll();
    if ($roleId <= 0 && $roles) $roleId = (int)$roles[0]['RoleID'];
    if ($roleId > 0) {
        $st = $pdo->prepare('SELECT PageID, SortOrder FROM dbo.AppRolePage WHERE RoleID = :r'); $st->execute([':r' => $roleId]);
        foreach ($st->fetchAll() as $r) $chosen[(int)$r['PageID']] = (int)$r['SortOrder'];
    }
} catch (Throwable $e) {
    $error = $error !== '' ? $error : ('Could not load roles (has sql/223 been run?): ' . safe_err($e));
}
$role = null; foreach ($roles as $r) if ((int)$r['RoleID'] === $roleId) $role = $r;

$landings = []; $kids = [];
foreach ($allPages as $p) {
    if ($p['ParentPageID'] === null) $landings[(int)$p['PageID']] = $p; else $kids[(int)$p['ParentPageID']][] = $p;
}
$breadcrumb = '<a href="' . h(BASE_URL) . '/">Home</a> &rsaquo; Manage Roles';
require __DIR__ . '/../../includes/header.php';

function role_row(array $p, array $chosen, bool $isLanding): void {
    $id = (int)$p['PageID']; $on = isset($chosen[$id]); ?>
    <div class="perm-row<?= $isLanding ? ' land' : '' ?>">
        <input type="checkbox" id="pg<?= $id ?>" name="page_ids[]" value="<?= $id ?>" <?= $on ? 'checked' : '' ?>>
        <label for="pg<?= $id ?>"><?= h($p['DisplayName']) ?><?= $isLanding ? ' <span class="muted">(whole section)</span>' : '' ?></label>
        <input type="number" class="ordbox" name="ord[<?= $id ?>]" value="<?= $on ? (int)$chosen[$id] : '' ?>" min="1" placeholder="#" title="Order on the role's page">
    </div>
<?php }
?>
<style>
.admin-wrap { max-width: 820px; }
.perm-picker { margin-top: 8px; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
.perm-picker select, .rolebox input[type=text] { padding: 7px 9px; border: 1px solid var(--line); border-radius: 6px; font-size: 14px; font-family: var(--font-ui); }
.perm-notice { background: var(--success-soft); color: var(--success); border-radius: 6px; padding: 10px 12px; margin: 16px 0; font-size: 14px; }
.perm-error { background: var(--fail-soft); color: var(--fail); border-radius: 6px; padding: 10px 12px; margin: 16px 0; font-size: 14px; }
.perm-info { background: var(--accent-soft); color: var(--ink); border-radius: 6px; padding: 10px 12px; margin: 14px 0 20px; font-size: 13px; line-height: 1.5; }
.rolebox { display: grid; grid-template-columns: 110px 1fr; gap: 8px 12px; align-items: center; margin-top: 16px; max-width: 620px; }
.rolebox input[type=text] { width: 100%; }
.perm-group { margin-top: 14px; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
.perm-group-header { background: var(--paper); padding: 8px 14px; font-weight: 600; font-size: 14px; border-bottom: 1px solid var(--line); }
.perm-row { display: flex; align-items: center; gap: 10px; padding: 7px 14px 7px 30px; border-bottom: 1px solid var(--line); font-size: 14px; }
.perm-row.land { padding-left: 14px; background: var(--paper); font-weight: 600; }
.perm-row:last-child { border-bottom: none; }
.perm-row label { flex: 1; cursor: pointer; }
.ordbox { width: 56px; padding: 3px 6px; border: 1px solid var(--line); border-radius: 4px; font-size: 13px; }
.muted { color: var(--ink-soft); font-weight: 400; font-size: 12px; }
.admin-btn { padding: 9px 18px; border: none; border-radius: 6px; background: var(--accent); color: #fff; font-size: 14px; font-weight: 600; cursor: pointer; }
.admin-btn.ghost { background: transparent; color: var(--accent); border: 1px solid var(--line); }
.bar { margin-top: 16px; display: flex; gap: 10px; }
</style>
<section class="admin-wrap">
    <h1>Manage Roles</h1>
    <p class="subtitle">Each role is a card on the Home page that opens its own page of cards. Pick a role, tick the pages that belong on it and number them for the order. Give people roles on <a href="<?= h(BASE_URL) ?>/admin/users/">Manage Users</a>.</p>
    <?php if ($notice !== ''): ?><div class="perm-notice"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="perm-error"><?= h($error) ?></div><?php endif; ?>

    <form class="perm-picker" method="get" action="">
        <label for="role_id">Role:</label>
        <select name="role_id" id="role_id" onchange="this.form.submit()">
            <?php foreach ($roles as $r): ?><option value="<?= (int)$r['RoleID'] ?>" <?= (int)$r['RoleID'] === $roleId ? 'selected' : '' ?>><?= h($r['DisplayName']) ?><?= (int)$r['IsActive'] ? '' : ' (hidden)' ?></option><?php endforeach; ?>
        </select>
    </form>
    <form class="perm-picker" method="post" action="" style="margin-top:10px">
        <input type="hidden" name="action" value="add_role">
        <input type="text" name="name" placeholder="New role name" style="padding:7px 9px;border:1px solid var(--line);border-radius:6px">
        <button type="submit" class="admin-btn ghost">Add role</button>
    </form>

    <?php if ($role): ?>
    <form method="post" action="">
        <input type="hidden" name="role_id" value="<?= $roleId ?>">
        <div class="rolebox">
            <label for="rn">Name</label><input type="text" id="rn" name="name" value="<?= h($role['DisplayName']) ?>" maxlength="100">
            <label for="rd">Description</label><input type="text" id="rd" name="description" value="<?= h($role['Description']) ?>" maxlength="300">
            <span></span><label style="cursor:pointer"><input type="checkbox" name="show_calendar" value="1" <?= !empty($role['ShowCalendar']) ? 'checked' : '' ?>> Show the driver days-off calendar on Home (and let them add and edit days off)</label>
        </div>
        <div class="perm-info">Tick a whole section to put its card on the role's page, or tick single reports from inside a section. Users still lose any page you have blocked for them in Manage Permissions.</div>
        <?php foreach ($landings as $lid => $l): ?>
        <div class="perm-group">
            <?php role_row($l, $chosen, true); ?>
            <?php foreach ($kids[$lid] ?? [] as $k) role_row($k, $chosen, false); ?>
        </div>
        <?php endforeach; ?>
        <div class="bar">
            <button type="submit" name="action" value="save_role" class="admin-btn">Save</button>
            <button type="submit" name="action" value="toggle_active" class="admin-btn ghost"><?= (int)$role['IsActive'] ? 'Hide this role' : 'Show this role' ?></button>
        </div>
    </form>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
