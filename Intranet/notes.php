<?php
// Notes window for any page: /notes.php?page=<page key>. The text lives in includes/page-notes.php.
// Same access rule as the page the notes belong to.
define('NOTES_VIEWER', true);
require __DIR__ . '/includes/functions.php'; // require_login() runs via the hook

$key = (string)($_GET['page'] ?? '');
$all = notes_load();
$n = $all[$key] ?? null;
if ($n !== null) {
    require_page_access($key);
}
$title = $n ? $n['title'] : 'Notes';
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?>: Notes</title>
<style>
  :root { --navy:#14233f; --amber:#e8923a; --ink:#27344d; --muted:#667389; --line:#dfe4ec; --bg:#f4f6fa; --card:#fff; --h:#14233f; }
  @media (prefers-color-scheme: dark) { :root { --ink:#dbe2ee; --muted:#9aa8bf; --line:#2c3f61; --bg:#0e1a2e; --card:#14233f; --h:#f2ede1; } }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--ink); font:14px/1.6 'Helvetica Neue',Arial,sans-serif; }
  header { background:var(--navy); color:#f2ede1; padding:16px 28px; border-bottom:3px solid var(--amber); position:sticky; top:0; z-index:5; }
  header h1 { margin:0; font-size:19px; font-weight:600; }
  header p { margin:2px 0 0; color:#b9c5db; font-size:12.5px; }
  main { max-width:900px; margin:0 auto; padding:20px 20px 60px; display:grid; gap:16px; }
  nav { display:flex; flex-wrap:wrap; gap:6px 16px; font-size:12.5px; }
  nav a { color:#c2701c; text-decoration:none; font-weight:600; } nav a:hover { text-decoration:underline; }
  section { background:var(--card); border:1px solid var(--line); border-radius:8px; padding:16px 20px; scroll-margin-top:84px; }
  h2 { margin:0 0 8px; font-size:15px; color:var(--h); }
  h2 i { display:inline-block; width:4px; height:14px; background:var(--amber); margin-right:8px; border-radius:2px; vertical-align:-2px; }
  p { margin:6px 0; } ul, ol { margin:6px 0 6px 20px; padding:0; } li { margin:3px 0; }
  dl { margin:6px 0; display:grid; grid-template-columns:minmax(150px,220px) 1fr; gap:8px 16px; }
  dt { font-weight:600; } dd { margin:0; }
  .tag { font-size:11px; background:rgba(232,146,58,.16); color:#a9631a; border-radius:10px; padding:1px 8px; font-weight:600; white-space:nowrap; margin-left:6px; }
  @media (prefers-color-scheme: dark) { .tag { color:#f0b676; } }
  .note { border-left:3px solid var(--amber); padding:4px 12px; margin:10px 0 2px; color:var(--muted); }
  @media (max-width:640px) { dl { grid-template-columns:1fr; gap:0; } dt { margin-top:8px; } }
  @media print { header { position:static; } body { background:#fff; } }
</style></head><body>
<?php if ($n === null): ?>
<header><h1>Notes</h1><p>No notes for this page yet</p></header>
<main><section><p>There are no notes written for this page.</p></section></main>
<?php else: ?>
<header><h1><?= h($n['title']) ?></h1><p><?= h($n['sub']) ?></p></header>
<main>
<?php $heads = array_values(array_filter($n['sections'], fn($s) => $s['h'] !== '')); if (count($heads) > 2): ?>
<nav><?php foreach ($n['sections'] as $i => $s): if ($s['h'] === '') continue; ?><a href="#s<?= $i ?>"><?= h($s['h']) ?></a><?php endforeach; ?></nav>
<?php endif; ?>
<?php foreach ($n['sections'] as $i => $s): ?>
<section id="s<?= $i ?>">
<?php if ($s['h'] !== ''): ?><h2><i></i><?= h($s['h']) ?><?php if ($s['tag'] !== ''): ?><span class="tag"><?= h($s['tag']) ?></span><?php endif; ?></h2><?php endif; ?>
<?php foreach ($s['blocks'] as $b): ?>
<?php if ($b['t'] === 'p'): ?><p><?= notes_inline($b['x']) ?></p>
<?php elseif ($b['t'] === 'note'): ?><p class="note"><?= notes_inline($b['x']) ?></p>
<?php elseif ($b['t'] === 'ul' || $b['t'] === 'ol'): ?><<?= $b['t'] ?>><?php foreach ($b['i'] as $li): ?><li><?= notes_inline($li) ?></li><?php endforeach; ?></<?= $b['t'] ?>>
<?php elseif ($b['t'] === 'dl'): ?><dl><?php foreach ($b['i'] as $d): ?><dt><?= notes_inline($d[0]) ?></dt><dd><?= notes_inline($d[1]) ?></dd><?php endforeach; ?></dl>
<?php endif; ?>
<?php endforeach; ?>
</section>
<?php endforeach; ?>
</main>
<?php endif; ?>
</body></html>
