<?php
// A role's page: the cards an admin picked for it on Admin > Manage roles (sql/223).
require __DIR__ . '/../includes/functions.php';
$key = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($_GET['r'] ?? '')));
$role = null;
foreach (user_roles() as $r) { if ($r['RoleKey'] === $key) { $role = $r; break; } }
if (!$role) { header('Location: ' . rtrim(BASE_URL, '/') . '/'); exit; }
require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('role-' . $key);
$pageTitle = $role['DisplayName'];

$cards = [];
$base = 'SELECT p.PageID, p.PageKey, p.DisplayName, p.RelativePath, p.ParentPageID, g.DisplayName AS ParentName, g.PageKey AS ParentKey
        FROM dbo.AppRolePage rp JOIN dbo.AppPages p ON p.PageID = rp.PageID AND p.IsActive = 1
        LEFT JOIN dbo.AppPages g ON g.PageID = p.ParentPageID';
$tries = [   // with the person's own order (sql/225), else the administrator's order
    [$base . ' LEFT JOIN dbo.UserRolePageOrder o ON o.RoleID = rp.RoleID AND o.PageID = rp.PageID AND o.UserID = :u
        WHERE rp.RoleID = :r ORDER BY COALESCE(o.SortOrder, rp.SortOrder * 10), p.DisplayName', true],
    [$base . ' WHERE rp.RoleID = :r ORDER BY rp.SortOrder, p.DisplayName', false],
];
foreach ($tries as [$sql, $withUser]) {
    try {
        $st = get_pdo()->prepare($sql);
        $st->execute($withUser ? [':r' => (int)$role['RoleID'], ':u' => (int)current_user()['UserID']] : [':r' => (int)$role['RoleID']]);
        foreach ($st->fetchAll() as $c) {
            if (!user_can_access_page($c['PageKey'])) continue;
            $cards[] = $c;
        }
        break;
    } catch (Throwable $e) { $cards = []; }
}
$notes = notes_load();

$breadcrumb = '<a href="' . h(BASE_URL) . '/">Home</a> &rsaquo; ' . h($role['DisplayName']);
require __DIR__ . '/../includes/header.php';
?>
<style>main.page { max-width: none !important; width: 100%; box-sizing: border-box; padding-left: 24px !important; padding-right: 24px !important; }</style>
<section class="landing">
    <div class="home-3">
    <div class="home-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div>
    <div class="home-mid">
    <h1><?= h($role['DisplayName']) ?></h1>
    <?php if (!empty($role['Description'])): ?><p class="subtitle"><?= h($role['Description']) ?></p><?php endif; ?>
    <?php if ($cards): ?>
    <div class="landing-tiles">
        <?php foreach ($cards as $c):
            $desc = $notes[$c['PageKey']]['sub'] ?? '';
            $href = page_href($c['RelativePath']); ?>
        <a class="tile" href="<?= h($href) ?>" data-page-key="<?= h($c['PageKey']) ?>">
            <span class="tile-label"><?= h($c['DisplayName']) ?></span>
            <span class="tile-desc"><?= h($c['ParentName'] ? $c['ParentName'] . ($desc !== '' ? ' — ' . $desc : '') : $desc) ?></span>
        </a>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p class="subtitle">No cards have been added to this page yet. An administrator adds them under Manage roles.</p>
    <?php endif; ?>
    </div>
    <div class="home-right"><?php if (function_exists('hub_side')) { try { hub_side(); } catch (Throwable $e) { /* optional */ } } ?></div>
    </div>
</section>
<?php if ($cards): ?>
<script src="<?= h(BASE_URL) ?>/assets/reorder.js"></script>
<script>
IntranetReorder.init('.landing-tiles', 'role-<?= h($key) ?>', '<?= h(BASE_URL) ?>/role/save-order.php', <?= json_encode(array_column($cards, 'PageKey')) ?>);
</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
