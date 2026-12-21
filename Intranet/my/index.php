<?php
$pageTitle = 'My Pages';
require __DIR__ . '/../includes/functions.php';
require_page_access('my-pages');   // not a cataloged page, so everyone gets in; this adds the Notes button
$days = in_array((int)($_GET['days'] ?? 90), [30, 90, 365], true) ? (int)$_GET['days'] : 90;
$pages = my_top_pages(60, $days);
require __DIR__ . '/../includes/header.php';
$fd = function ($s) { $t = strtotime((string)$s); return $t ? date('D, M j, Y', $t) . ' ' . date('H:i', $t) : ''; };
?>
<section class="landing">
  <h1>My Pages</h1>
  <p style="margin:4px 0 14px;color:#5b6472;font-size:13px">The report pages you open most, over the last
    <?php foreach ([30 => '30 days', 90 => '90 days', 365 => 'year'] as $d => $l): ?>
      <?php if ($d === $days): ?><b><?= h($l) ?></b><?php else: ?><a href="?days=<?= $d ?>"><?= h($l) ?></a><?php endif; ?><?= $d < 365 ? ' &middot; ' : '' ?>
    <?php endforeach; ?>
    &middot; <a href="<?= BASE_URL ?>/">Home</a></p>
  <?php if (!$pages): ?>
    <p style="color:#5b6472">Nothing yet: pages you open are counted from now on, and the ones you use most show here and on the home page.</p>
  <?php else: ?>
  <table class="report-table" style="max-width:820px">
    <thead><tr><th class="l">Page</th><th class="l">Section</th><th class="n">Opened</th><th class="l">Last opened</th></tr></thead>
    <tbody>
    <?php foreach ($pages as $p): ?>
      <tr><td><a href="<?= h(page_href($p['RelativePath'])) ?>"><?= h($p['DisplayName']) ?></a></td><td><?= h($p['ParentName'] ?? '') ?></td><td class="n"><?= (int)$p['Hits'] ?></td><td class="nw"><?= h($fd($p['LastHit'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
