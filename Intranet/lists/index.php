<?php
/**
 * Lists > Overview (what /lists/ opens on): every cross-reference and master list we keep, grouped, one card each. Each card opens the list; the blue menu on every list page goes to the others.
 * Read only. The permission is the same as before: it-lists to enter, and each list's own page permission for its card.
 */
$pageTitle = 'Lists';
require __DIR__ . '/../includes/functions.php';
require_page_access('it-lists');
require __DIR__ . '/../includes/lists-shell.php';
$breadcrumb = '<a href="' . BASE_URL . '/it/">IT</a> / Lists';
require __DIR__ . '/../includes/header.php';
lists_shell_start('lists-home');
require __DIR__ . '/../includes/lists-stats.php';
$vis = lists_visible();
$groups = []; foreach ($vis as $d) $groups[$d[2]][] = $d;
$stats = []; try { $stats = lists_stats(get_pdo()); } catch (Throwable $e) { $stats = []; }   // no numbers if the database can't be read; the cards still open the lists
$visKeys = array_column($vis, 0);
$flagN = 0; foreach ($stats as $k => $tiles) { if (!in_array($k, $visKeys, true)) continue; foreach ($tiles as $t) if (!empty($t[2])) $flagN += (int)$t[1]; }   // only lists you can open count
$val = function (string $key, int $i) use ($stats) { return isset($stats[$key][$i]) ? (int)$stats[$key][$i][1] : null; };
lists_head('Lists', '', '', false);
?>
<style>
.lo-grp { margin: 0 0 14px; } .lo-grp h3 { margin: 0 0 6px; font: 700 11px/1 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; text-transform: uppercase; letter-spacing: .08em; color: #5d6b82; }
.lo-board { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); grid-auto-rows: minmax(150px, 1fr); gap: 10px; width: 100%; flex: 1 1 0; min-height: 0; }
.lo-board .lo-grp, .lo-board .lo-cards { display: contents; } .lo-board .lo-grp > h3 { display: none; }
@media (max-width: 1100px) { .lo-board { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.lo-gt { font: 700 9.5px/1 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; text-transform: uppercase; letter-spacing: .08em; color: #8793a6; position: absolute; top: 9px; right: 12px; margin: 0; }
.lo-cards { display: grid; grid-template-columns: 1fr; gap: 10px; }
.lo-card { position: relative; display: flex; flex-direction: column; gap: 8px; background: #fff; border: 1px solid var(--line, #e1e6ef); border-radius: 8px; padding: 10px 12px; text-decoration: none; color: inherit; transition: box-shadow .15s ease, border-color .15s ease; }
.lo-card:hover { box-shadow: 0 4px 12px rgba(18,35,61,.12); border-color: #b9c7da; }
.lo-top { display: flex; align-items: center; gap: 12px; }
.lo-ic { width: 32px; height: 32px; border-radius: 7px; background: var(--navy, #12233d); display: flex; align-items: center; justify-content: center; flex: none; } .lo-ic svg { width: 17px; height: 17px; }
.lo-t { font: 700 14px/1.2 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--navy, #12233d); margin-bottom: 2px; }
.lo-d { font-size: 12px; line-height: 1.35; color: #5d6b82; }
.lo-sts { display: flex; flex-direction: column; gap: 8px; margin-top: auto; }
.lo-st { display: flex; gap: 8px; } .lo-s { flex: 1 1 0; min-width: 0; background: #f5f7fb; border: 1px solid #e6ebf3; border-radius: 6px; padding: 4px 8px; }
.lo-s .k { display: block; font-size: 9.5px; text-transform: uppercase; letter-spacing: .06em; color: #6b7686; line-height: 1.3; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; } .lo-s .v { display: block; font-size: 16px; font-weight: 700; color: #12233d; line-height: 1.25; }
#loBoard.lo-attn .lo-fine { display: none; } #loBoard.lo-attn { flex: 0 0 auto; grid-auto-rows: minmax(190px, auto); } .lo-none { display: none; font-size: 13px; color: #5d6b82; margin: 8px 2px; }
.lo-s.flag { background: #fdf0ee; border-color: #efc4be; } .lo-s.flag .v { color: #a8362f; } .lo-s.ok .v { color: #1f5f3a; }
</style>
<div class="stat-bar">
  <a class="stat clickable on" href="#" role="button" data-lo="all" title="Show every list"><span class="k">Lists you can open</span><span class="v"><?= count($vis) ?></span></a>
  <?php if ($stats): ?><a class="stat clickable" href="#" role="button" data-lo="attn" title="Show only the lists with something in red"><span class="k">Needs attention</span><span class="v<?= $flagN > 0 ? ' flag' : '' ?>"><?= number_format($flagN) ?></span></a><?php endif; ?>
  <?php $path = array_column($vis, 3, 0);   // the fuel and gate lists open on Unmapped by themselves
  foreach ([['fuel-location-xref', 1, 'Fuel names not mapped', ''], ['gate-xref', 1, 'Gate companies not mapped', ''], ['fuel-card-register', 2, 'Fuel cards to check', '?show=check'], ['maintenance-missing-assets', 1, 'Missing assets pending', '?show=pending']] as $pl):
      if (!in_array($pl[0], $visKeys, true) || ($v = $val($pl[0], $pl[1])) === null) continue; ?>
    <a class="stat clickable" href="<?= h(BASE_URL . $path[$pl[0]] . $pl[3]) ?>" title="Open the list on these"><span class="k"><?= h($pl[2]) ?></span><span class="v<?= $v > 0 ? ' flag' : '' ?>"><?= number_format($v) ?></span></a>
  <?php endforeach; ?>
</div>
<div class="fx-card" style="overflow:auto; display:flex; flex-direction:column;">
<?php if (!$vis): ?><p class="empty">You do not have access to any of the lists. Ask for access to the pages you need.</p><?php endif; ?>
<p class="lo-none" id="loNone">Nothing needs attention right now.</p>
<div class="lo-board" id="loBoard">
<?php foreach ($groups as $g => $items): ?>
  <div class="lo-grp"><h3><?= h($g) ?></h3><div class="lo-cards">
  <?php foreach ($items as $d): $tl = $stats[$d[0]] ?? []; $att = false; foreach ($tl as $t) if (!empty($t[2])) $att = true; ?>
    <a class="lo-card<?= $att ? '' : ' lo-fine' ?>" href="<?= h(BASE_URL . $d[3]) ?>" data-page-key="<?= h($d[0]) ?>">
      <div class="lo-gt"><?= h($g) ?></div>
      <div class="lo-top"><div class="lo-ic"><svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?= $d[5] ?></svg></div><div><div class="lo-t"><?= h($d[1]) ?></div><div class="lo-d"><?= h($d[4]) ?></div></div></div>
      <?php if ($tl): ?><div class="lo-sts"><?php foreach (array_chunk($tl, count($tl) <= 3 ? count($tl) : (int)ceil(count($tl) / 2)) as $row): ?><div class="lo-st"><?php foreach ($row as $t): $fl = !empty($t[2]); ?><div class="lo-s<?= $fl ? ' flag' : '' ?>"><span class="k" title="<?= h($t[0]) ?>"><?= h($t[0]) ?></span><span class="v"><?= is_numeric($t[1]) ? number_format((int)$t[1]) : h($t[1]) ?></span></div><?php endforeach; ?></div><?php endforeach; ?></div><?php endif; ?>
    </a>
  <?php endforeach; ?>
  </div></div>
<?php endforeach; ?>
</div>
</div>
<script>
(function () {   // the first two pills show every list, or only those with something in red; the others are links into the list
  var pills = document.querySelectorAll(".stat[data-lo]"), board = document.getElementById("loBoard"), none = document.getElementById("loNone");
  function show(attn) {
    board.classList.toggle("lo-attn", attn); none.style.display = attn && !board.querySelector(".lo-card:not(.lo-fine)") ? "block" : "none";
    Array.prototype.forEach.call(pills, function (p) { var on = (p.getAttribute("data-lo") === "attn") === attn; p.classList.toggle("on", on); p.setAttribute("aria-pressed", on ? "true" : "false"); });
  }
  Array.prototype.forEach.call(pills, function (p) {
    p.addEventListener("click", function (e) { e.preventDefault(); show(p.getAttribute("data-lo") === "attn" && !p.classList.contains("on")); });
    p.addEventListener("keydown", function (e) { if (e.key === " ") { e.preventDefault(); p.click(); } });
  });
})();
</script>
<?php lists_shell_end(); require __DIR__ . '/../includes/footer.php'; ?>
