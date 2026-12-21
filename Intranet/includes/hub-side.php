<?php
require_once __DIR__ . '/hub-calendar.php';
/** The signed-in user's most-opened pages (leaf pages they can open), for the side panel. $err gets the SQL error, if any. */
function hub_top_pages(int $limit, int $days, &$err = ''): array
{
    $err = '';
    try {
        $user = current_user();
        if (!$user) return [];
        $st = get_pdo()->prepare("SELECT TOP 200 p.PageKey, p.DisplayName, p.RelativePath, pp.DisplayName AS ParentName, COUNT(*) AS Hits, CONVERT(varchar(19), MAX(h.HitOn), 120) AS LastHit
            FROM dbo.PageHit h
            JOIN dbo.AppPages p ON p.PageKey = h.PageKey AND p.IsActive = 1 AND p.RelativePath IS NOT NULL
            LEFT JOIN dbo.AppPages pp ON pp.PageID = p.ParentPageID
            WHERE h.UserID = :u AND h.HitOn >= DATEADD(DAY, -" . max(1, $days) . ", GETDATE())
              AND NOT EXISTS (SELECT 1 FROM dbo.AppPages c WHERE c.ParentPageID = p.PageID AND c.IsActive = 1)
            GROUP BY p.PageKey, p.DisplayName, p.RelativePath, pp.DisplayName
            ORDER BY COUNT(*) DESC");
        $st->execute([':u' => (int)$user['UserID']]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!user_can_access_page($r['PageKey'])) continue;
            $out[] = $r;
            if (count($out) >= $limit) break;
        }
        return $out;
    } catch (Throwable $e) { $err = safe_err($e); return []; }
}
/** Right-hand panel shared by Home and every hub index: the report checklist link and the user's most-opened pages. */
function hub_side(): void
{
    $myPages = hub_top_pages(10, 90, $topErr);
    $myTasks = task_list(); $tOpen = 0; foreach ($myTasks as $t) if (!(int)$t['Done']) $tOpen++;
    ?>
    <style>.side-card{background:#fff; border:1px solid var(--line,#e4e0d6); border-radius:8px; padding:14px 16px; height:50vh; min-height:220px; overflow:auto; box-sizing:border-box;} @media (max-width:1000px){.side-card{height:auto;}}</style>
    <div class="side-card">
    <p style="margin:0 0 14px"><a href="<?= BASE_URL ?>/tasks/" style="font-weight:600">My report checklist</a>
        <span class="muted" style="color:#5b6472;font-size:13px"> &middot; <?= $myTasks ? ($tOpen ? $tOpen . ' still to look at' : 'all done for now') : 'build your daily, weekly and monthly list' ?></span></p>
    <div class="mypages" style="margin:0 0 18px">
        <p style="margin:0 0 6px;font-weight:600;font-size:14px;color:var(--navy,#12233d)">My pages
            <a href="<?= BASE_URL ?>/my/" style="font-weight:400;font-size:12px;margin-left:8px">All my pages</a>
            <?php $cu = current_user(); if ($cu && (int)$cu['IsAdmin']): ?><a href="<?= BASE_URL ?>/usage/" style="font-weight:400;font-size:12px;margin-left:8px">Usage report</a><?php endif; ?></p>
        <?php if ($myPages): ?>
        <table style="border-collapse:collapse;width:100%;font-size:13px">
            <?php foreach ($myPages as $mp): $lt = strtotime((string)$mp['LastHit']); ?>
            <tr style="border-bottom:1px solid #eceff4">
                <td style="padding:5px 8px 5px 0"><a href="<?= h(page_href($mp['RelativePath'])) ?>" title="<?= h(($mp['ParentName'] ? $mp['ParentName'] . ' › ' : '') . $mp['DisplayName']) ?>: opened <?= (int)$mp['Hits'] ?> time<?= (int)$mp['Hits'] === 1 ? '' : 's' ?> in the last 90 days"><?= h($mp['DisplayName']) ?></a></td>
                <td style="padding:5px 0;text-align:right;white-space:nowrap;color:#5b6472"><?= $lt ? h(date('M j, g:i A', $lt)) : '' ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php else: ?>
        <p class="muted" style="margin:0;color:#5b6472;font-size:13px">The reports you open most will appear here.</p>
        <?php if ($topErr !== ''): ?><p style="margin:8px 0 0;color:#b23a2e;font-size:12px">Could not read your page opens: <?= h($topErr) ?></p><?php endif; ?>
        <?php endif; ?>
    </div>
    </div>
    <?php
}
