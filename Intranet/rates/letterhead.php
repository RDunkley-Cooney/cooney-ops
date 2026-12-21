<?php
/**
 * Customer Rates > Letterhead: the address block printed under "Cooney Transport Ltd." at the top of every rate letter. Stored once on the server (dbo.RateSetting, sql/261),
 * so every letter on every computer uses it. Read with report_ro; saved through save.php (letterhead_save, fuel_editor).
 */
$pageTitle = 'Customer Rates - Letterhead';
require __DIR__ . '/../includes/functions.php';
if (is_file(__DIR__ . '/../includes/hub-side.php')) require_once __DIR__ . '/../includes/hub-side.php';
require_page_access('customer-rates');
require __DIR__ . '/lib.php';
$pdo = get_pdo();
$breadcrumb = '<a href="' . BASE_URL . '/rates/">Customer Rates</a> / Letterhead';
$lh = rates_letterhead($pdo);
require __DIR__ . '/../includes/header.php';
rates_shell_start('customer-letterhead');
fuel_shell_head('Letterhead', '', 'Printed at the top of every rate letter');
?>
<style>
.lh-f { display: flex; flex-direction: column; gap: 8px; max-width: 560px; } .lh-f label { font-size: 11px; font-weight: 600; color: #5b6b7f; text-transform: uppercase; letter-spacing: .03em; }
.lh-f textarea { font: inherit; font-size: 13px; color: #1d2b3a; padding: 6px 8px; border: 1px solid #cfd7e4; border-radius: 6px; background: #fff; box-sizing: border-box; width: 100%; height: 130px; resize: vertical; text-transform: none; letter-spacing: 0; font-weight: 400; }
.lh-pv { margin-top: 14px; max-width: 560px; background: #fff; border: 1px solid #cfd7e4; padding: 16px 20px; } .lh-pv .lh { border-bottom: 2px solid #2b5d8a; padding-bottom: 8px; } .lh-pv b { display: block; font-size: 22px; color: #12233d; letter-spacing: .01em; } .lh-pv span { color: #5b6b7f; font-size: 11.5px; }
.lh-msg { font-size: 12px; color: #1f7a4d; margin-left: 8px; }
</style>
<div class="fx-card">
  <div class="lh-f">
    <label for="lhText">Address lines (one line per row: street, city, phone, email)</label>
    <textarea id="lhText" maxlength="900"><?= h($lh) ?></textarea>
    <div><button type="button" class="fs-xb pri" id="lhSave">Save</button><span class="lh-msg" id="lhMsg"></span></div>
  </div>
  <div class="lh-pv"><div class="lh"><b>Cooney Transport Ltd.</b><span id="lhPv"><?= nl2br(h($lh)) ?></span></div></div>
</div>
<script>(function () {
  var t = document.getElementById("lhText"), pv = document.getElementById("lhPv"), msg = document.getElementById("lhMsg");
  function esc(s) { return s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;"); }
  t.addEventListener("input", function () { pv.innerHTML = esc(t.value).replace(/\n/g, "<br>"); msg.textContent = ""; });
  document.getElementById("lhSave").addEventListener("click", function () {
    var b = new URLSearchParams(); b.append("action", "letterhead_save"); b.append("letterhead", t.value);
    fetch(<?= json_encode(BASE_URL . '/rates/save.php') ?>, { method: "POST", body: b, credentials: "same-origin", headers: { "Content-Type": "application/x-www-form-urlencoded" } })
      .then(function (r) { return r.json().catch(function () { return { success: false, error: "The server did not answer (HTTP " + r.status + ")" }; }); })
      .then(function (j) { if (!j.success) throw new Error(j.error || "Not saved"); msg.textContent = "Saved"; }).catch(function (e) { alert(e.message || e); });
  });
})();</script>
<?php fuel_shell_end(); ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
