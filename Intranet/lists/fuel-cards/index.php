<?php
$pageTitle = 'Fuel Cards';
// Lists > Fuel cards: the register of fuel cards (who holds each one, which truck, its status) and the register checked against the purchases.
// Reads dbo.vFuelCardRegister and dbo.vFuelCardRegisterCheck as report_ro. Only the LAST 6 digits of a card number are ever read or shown.
// PINs: never on this page. A person with the "View fuel card PINs" permission gets a PIN button per card; it fetches that one PIN on click (pin.php) and shows it for about 30 seconds.
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-card-register');
$canPin = user_can_access_page('fuel-card-pins');

$err = ''; $cards = []; $chk = []; $issuesBy = [];
try {
    $pdo = get_pdo();
    $cards = $pdo->query("SELECT FuelCardRegisterID AS ID, Supplier, CardLast6, HolderName, DriverName, DriverType, VehicleNumber, CONVERT(varchar(10), Issued, 23) AS Issued, Status, Notes, Source, UpdatedBy, CONVERT(varchar(10), UpdatedAt, 23) AS UpdatedAt FROM dbo.vFuelCardRegister ORDER BY Supplier, HolderName, CardLast6")->fetchAll(PDO::FETCH_ASSOC);
    try { $chk = $pdo->query("SELECT Issue, Supplier, CardLast6, HolderName, Status, RegisterTruck, UsedInTruck, Purchases, Purchases90d, CONVERT(varchar(10), LastUsed, 23) AS LastUsed FROM dbo.vFuelCardRegisterCheck ORDER BY Issue, Supplier, CardLast6")->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e2) { $chk = []; $err = 'The register could be read, but its check could not (dbo.vFuelCardRegisterCheck): ' . safe_err($e2); }
} catch (Throwable $e) { $cards = []; $err = 'The fuel card register could not be read (has the Data side run scripts 20 and 21, and does report_ro have SELECT on dbo.vFuelCardRegister?): ' . safe_err($e); }
// Last used (date and time): from the fuel card usage view, matched on supplier + last 6 digits only (the full number never leaves the database).
$lastUse = [];
try {
    foreach ($pdo->query("SELECT Supplier, RIGHT(RTRIM(CardNumber), 6) AS L6, CONVERT(varchar(19), MAX(LastUsed), 120) AS LU FROM dbo.vFuelCardUsage GROUP BY Supplier, RIGHT(RTRIM(CardNumber), 6)")->fetchAll(PDO::FETCH_ASSOC) as $u)
        $lastUse[strtolower(trim((string)$u['Supplier'])) . '|' . trim((string)$u['L6'])] = $u['LU'];
} catch (Throwable $e3) { $lastUse = []; }
// The time of the last purchase: the newest purchase on the card, with its time, where the purchase has one (otherwise its date). This replaces the date-only value above.
try {
    foreach ($pdo->query("SELECT Source AS Supplier, RIGHT(RTRIM(CardNumber), 6) AS L6, CONVERT(varchar(19), MAX(ISNULL(TransDateTime, CONVERT(datetime, TransDate))), 120) AS LU FROM dbo.vFuelTransaction WHERE CardNumber IS NOT NULL AND RTRIM(CardNumber) <> '' GROUP BY Source, RIGHT(RTRIM(CardNumber), 6)")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $k9 = strtolower(trim((string)$u['Supplier'])) . '|' . trim((string)$u['L6']);
        if (trim((string)$u['LU']) !== '' && (!isset($lastUse[$k9]) || strtotime((string)$u['LU']) >= strtotime((string)$lastUse[$k9]))) $lastUse[$k9] = $u['LU'];
    }
} catch (Throwable $e4) { /* keep the date from the usage list */ }
foreach ($chk as $c) { $k = strtolower(trim((string)$c['Supplier'])) . '|' . trim((string)$c['CardLast6']); $iss = trim((string)$c['Issue']); if ($iss !== '' && (!isset($issuesBy[$k]) || strpos($issuesBy[$k], $iss) === false)) $issuesBy[$k] = ($issuesBy[$k] ?? '') . (isset($issuesBy[$k]) ? '; ' : '') . $iss; }
$ISS = ['Used, not in register', 'Inactive card used', 'Esso truck differs', 'Active, not used'];
$issN = array_fill_keys($ISS, 0); foreach ($chk as $c) { $i = trim((string)$c['Issue']); $issN[$i] = ($issN[$i] ?? 0) + 1; }
$nActive = 0; foreach ($cards as $c) if (strcasecmp(trim((string)$c['Status']), 'Active') === 0) $nActive++;
$sup = []; foreach ($cards as $c) { $s = trim((string)$c['Supplier']); if ($s !== '') $sup[$s] = true; } ksort($sup);
$fd = function ($d) { $t = strtotime((string)$d); return $t ? date('M j, Y', $t) : ''; };
$fdt = function ($d) { $t = strtotime((string)$d); if (!$t) return ''; return date('D, M j, Y', $t) . (date('H:i:s', $t) !== '00:00:00' ? ', ' . date('g:i A', $t) : ''); };

$breadcrumb = '<a href="' . BASE_URL . '/lists/">Lists</a> / Fuel Cards';
require __DIR__ . '/../../includes/header.php';
require __DIR__ . '/../../includes/lists-shell.php';
lists_shell_start('fuel-card-register');
ob_start(); ?>
<input type="text" id="fcrQ" placeholder="Holder, driver, truck, card (last 6), notes" autocomplete="off" style="width:280px">
<select id="fcrSup"><option value="">All suppliers</option><?php foreach (array_keys($sup) as $s): ?><option value="<?= h($s) ?>"><?= h($s) ?></option><?php endforeach; ?></select>
<select id="fcrSt"><option value="">Any status</option><option value="active">Active</option><option value="notactive">Not active</option></select>
<?php if ($canPin): ?><button type="button" id="pinLogBtn" title="Who looked at or changed a PIN, and when. The log never holds a PIN.">PIN log</button><?php endif; ?>
<?php lists_head('Fuel cards', ob_get_clean(), ''); ?>
<style>
.stat-bar { display: flex; flex-wrap: wrap; flex: 0 0 auto; background: #efece2; border-bottom: 1px solid var(--line); margin: 0 0 10px; font-family: var(--font-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif); }
.stat-bar .stat { padding: 6.75px 18px; border-right: 1px solid var(--line); min-width: 100px; cursor: pointer; } .stat-bar .stat:hover { background: #e6e2d4; }
.stat-bar .k { display: block; font-size: 9.5px; text-transform: uppercase; letter-spacing: .07em; color: #6b7686; white-space: nowrap; }
.stat-bar .v { display: block; font-size: 16px; font-weight: 700; color: #12233d; white-space: nowrap; }
.stat-bar .stat.on { background: #dfe8f5; box-shadow: inset 0 -3px 0 #12233d; }
.fcr-t { width: 100%; } .fcr-t th, .fcr-t td { white-space: nowrap; }
.fcr-t th { cursor: pointer; user-select: none; } .fcr-t th:hover { text-decoration: underline; }
.fcr-t th[data-dir=asc]:after { content: " \25B2"; font-size: 9px; } .fcr-t th[data-dir=desc]:after { content: " \25BC"; font-size: 9px; }
.fcr-t td.n, .fcr-t th.n { text-align: right; } .fcr-t td.dim { color: #7a8494; } .fcr-t td.warn { color: #8e2c27; font-weight: 600; white-space: normal; max-width: 240px; } .fcr-t td.notes { white-space: normal; max-width: 260px; }
.fcr-t .pinb { font: 600 11px Helvetica, Arial, sans-serif; padding: 2px 8px; border: 1px solid #b9c8de; border-radius: 5px; background: #fff; color: #2b5d8a; cursor: pointer; }
#pinM { position: fixed; inset: 0; background: rgba(20,30,45,.45); z-index: 9000; display: none; align-items: center; justify-content: center; font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; } #pinM.on { display: flex; }
#pinM .bx { background: #fff; border-radius: 10px; width: min(440px, 92vw); padding: 16px 20px; box-shadow: 0 10px 40px rgba(0,0,0,.35); font-size: 13px; } #pinM h3 { margin: 0 0 2px; font-size: 16px; } #pinM .sub { color: #5d6b82; margin-bottom: 10px; }
#pinM .pv { font: 700 28px "Courier New", monospace; letter-spacing: .15em; padding: 8px 12px; background: #f3f6fb; border-radius: 6px; margin: 6px 0; min-height: 36px; } #pinM .msg { min-height: 18px; color: #8e2c27; margin: 4px 0; } #pinM .ok { color: #2c6e46; }
#pinM label { display: block; margin: 8px 0 2px; font-size: 12px; color: #5d6b82; } #pinM input { padding: 5px 8px; font-size: 14px; width: 150px; } #pinM .rw { display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; } #pinM button { padding: 6px 14px; border-radius: 6px; border: 1px solid #b9c8de; background: #fff; cursor: pointer; font-size: 13px; } #pinM button.pri { background: #2b5d8a; color: #fff; border-color: #2b5d8a; }
</style>
<div class="stat-bar" id="fcrStats">
  <div class="stat on" data-mode="all"><span class="k">Cards</span><span class="v"><?= number_format(count($cards)) ?></span></div>
  <div class="stat" data-mode="active"><span class="k">Active</span><span class="v"><?= number_format($nActive) ?></span></div>
  <div class="stat" data-mode="chk" data-issue="" title="Everything the register check found"><span class="k">All to check</span><span class="v" style="<?= $chk ? 'color:#8e2c27;' : '' ?>"><?= number_format(count($chk)) ?></span></div>
  <?php foreach ($ISS as $i): ?><div class="stat" data-mode="chk" data-issue="<?= h($i) ?>" title="From the register checked against the purchases"><span class="k"><?= h($i) ?></span><span class="v" style="<?= $issN[$i] ? 'color:#8e2c27;' : '' ?>"><?= number_format($issN[$i]) ?></span></div><?php endforeach; ?>
</div>
<div class="fx-card lx-card">
<?php if ($err): ?><p class="empty" style="color:#8e2c27;"><?= h($err) ?></p><?php endif; ?>
<?php if (!$cards && !$err): ?><p class="empty">The register is empty.</p><?php else: ?>
<div class="lx-scroll" id="fcrReg">
<table class="fcr-t" id="fcrTbl"><thead><tr><th>Supplier</th><th>Card</th><th>Holder</th><th>Driver</th><th>Type</th><th>Truck</th><th>Issued</th><th>Status</th><th>Last used</th><th>Needs attention</th><th>Notes</th><th>Updated</th><?php if ($canPin): ?><th style="cursor:default" data-nosort="1"></th><?php endif; ?></tr></thead><tbody>
<?php foreach ($cards as $c): $k = strtolower(trim((string)$c['Supplier'])) . '|' . trim((string)$c['CardLast6']); $iss = $issuesBy[$k] ?? ''; $lu = $lastUse[$k] ?? ''; $act = strcasecmp(trim((string)$c['Status']), 'Active') === 0; ?>
<tr data-sup="<?= h(trim((string)$c['Supplier'])) ?>" data-act="<?= $act ? '1' : '0' ?>"><td><?= h($c['Supplier']) ?></td><td><?= h($c['CardLast6']) ?></td><td><?= h($c['HolderName']) ?></td><td><?= h($c['DriverName']) ?></td><td class="dim"><?= h($c['DriverType']) ?></td><td><?= h($c['VehicleNumber']) ?></td><td data-v="<?= (int)strtotime((string)$c['Issued']) ?>"><?= h($fd($c['Issued'])) ?></td><td><?= h($c['Status']) ?></td><td data-v="<?= (int)strtotime((string)$lu) ?>"><?= h($fdt($lu)) ?></td><td class="warn"><?= h($iss) ?></td><td class="notes"><?= h($c['Notes']) ?></td><td class="dim" title="<?= h((string)$c['Source']) ?>"><?= h(trim((string)$c['UpdatedBy']) !== '' ? $c['UpdatedBy'] . ', ' . $fd($c['UpdatedAt']) : $c['Source']) ?></td><?php if ($canPin): ?><td><button type="button" class="pinb" data-id="<?= (int)$c['ID'] ?>" data-card="<?= h(trim((string)$c['Supplier']) . ' ' . trim((string)$c['CardLast6']) . ' ' . trim((string)$c['HolderName'])) ?>">PIN</button></td><?php endif; ?></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?>
<div class="lx-scroll" id="fcrChk" style="display:none;">
<table class="fcr-t" id="fcrChkTbl"><thead><tr><th>Issue</th><th>Supplier</th><th>Card</th><th>Holder</th><th>Status</th><th>Register truck</th><th>Used in truck</th><th class="n">Purchases</th><th class="n">Last 90 days</th><th>Last used</th></tr></thead><tbody>
<?php foreach ($chk as $c): $lu2 = $lastUse[strtolower(trim((string)$c['Supplier'])) . '|' . trim((string)$c['CardLast6'])] ?? (string)$c['LastUsed']; ?>
<tr data-issue="<?= h(trim((string)$c['Issue'])) ?>" data-sup="<?= h(trim((string)$c['Supplier'])) ?>"><td><?= h($c['Issue']) ?></td><td><?= h($c['Supplier']) ?></td><td><?= h($c['CardLast6']) ?></td><td><?= h($c['HolderName']) ?></td><td><?= h($c['Status']) ?></td><td><?= h($c['RegisterTruck']) ?></td><td><?= h($c['UsedInTruck']) ?></td><td class="n"><?= $c['Purchases'] === null ? '' : number_format((int)$c['Purchases']) ?></td><td class="n"><?= $c['Purchases90d'] === null ? '' : number_format((int)$c['Purchases90d']) ?></td><td data-v="<?= (int)strtotime($lu2) ?>"><?= h($fdt($lu2)) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
</div>
<?php if ($canPin): ?>
<div id="pinM"><div class="bx">
  <h3 id="pinH">PIN</h3><div class="sub" id="pinS"></div>
  <div id="pinShow"><button type="button" id="pinGo" class="pri">Show PIN</button></div>
  <div class="pv" id="pinV" style="display:none;"></div><div class="sub" id="pinW"></div>
  <hr style="border:0;border-top:1px solid #e4e8ee;margin:10px 0;">
  <b style="font-size:12.5px;">Change the PIN</b>
  <label for="pinNew">New PIN</label><input type="password" id="pinNew" autocomplete="new-password" maxlength="12">
  <label for="pinOld">Old PIN (optional, the one it replaces)</label><input type="password" id="pinOld" autocomplete="off" maxlength="12">
  <div class="msg" id="pinMsg"></div>
  <div class="rw"><button type="button" id="pinSave">Save new PIN</button><button type="button" id="pinClose">Close</button></div>
</div></div>
<div id="logM" style="position:fixed;inset:0;background:rgba(20,30,45,.45);z-index:9000;display:none;align-items:center;justify-content:center;"><div style="background:#fff;border-radius:10px;width:min(760px,94vw);max-height:82vh;display:flex;flex-direction:column;box-shadow:0 10px 40px rgba(0,0,0,.35);font:13px -apple-system,'Segoe UI',Roboto,Arial,sans-serif;"><div style="padding:14px 18px;font-size:16px;font-weight:700;">PIN log <small style="font-weight:400;color:#5d6b82;">newest 200; it never holds a PIN</small></div><div id="logBody" style="overflow:auto;padding:0 18px;"></div><div style="padding:12px 18px;text-align:right;"><button type="button" id="logClose" style="padding:6px 14px;border-radius:6px;border:1px solid #b9c8de;background:#fff;cursor:pointer;">Close</button></div></div></div>
<?php endif; ?>
<script>
(function () {
  var q = document.getElementById("fcrQ"), sup = document.getElementById("fcrSup"), st = document.getElementById("fcrSt"), stats = document.getElementById("fcrStats");
  var reg = document.getElementById("fcrReg"), chk = document.getElementById("fcrChk"), mode = "all", issue = "";
  function txt(r) { return (r.textContent || "").toLowerCase(); }
  function apply() {
    var s = q.value.trim().toLowerCase(), sp = sup.value, sv = st.value;
    var rt = document.getElementById("fcrTbl"), ct = document.getElementById("fcrChkTbl");
    if (rt) Array.prototype.forEach.call(rt.tBodies[0].rows, function (r) {
      var ok = (!s || txt(r).indexOf(s) >= 0) && (!sp || r.getAttribute("data-sup") === sp) && (!sv || (sv === "active" ? r.getAttribute("data-act") === "1" : r.getAttribute("data-act") !== "1")) && (mode !== "active" || r.getAttribute("data-act") === "1");
      r.style.display = ok ? "" : "none";
    });
    if (ct) Array.prototype.forEach.call(ct.tBodies[0].rows, function (r) {
      var ok = (!s || txt(r).indexOf(s) >= 0) && (!sp || r.getAttribute("data-sup") === sp) && (!issue || r.getAttribute("data-issue") === issue);
      r.style.display = ok ? "" : "none";
    });
  }
  [q, sup, st].forEach(function (e) { e.addEventListener(e === q ? "input" : "change", apply); });
  stats.addEventListener("click", function (e) {
    var b = e.target.closest(".stat"); if (!b) return;
    var m = b.getAttribute("data-mode"); mode = m; issue = m === "chk" ? b.getAttribute("data-issue") : "";
    Array.prototype.forEach.call(stats.children, function (x) { x.classList.toggle("on", x === b); });
    if (reg) reg.style.display = m === "chk" ? "none" : ""; chk.style.display = m === "chk" ? "" : "none"; apply();
  });
  if (/[?&]show=check(&|$)/.test(location.search)) stats.querySelector('.stat[data-mode="chk"]').click();   // from the Lists overview's "Fuel cards to check"
  function key(td) {   // sorting: a date or number sorts by value, text alphabetically, blanks last
    var dv = td.getAttribute("data-v"); if (dv !== null && dv !== "") return { n: parseFloat(dv) };
    var t = (td.textContent || "").replace(/\s+/g, " ").trim(); if (t === "") return null;
    var c = t.replace(/[,\s]/g, ""); if (/^-?\d+(\.\d+)?$/.test(c)) return { n: parseFloat(c) }; return { s: t.toLowerCase() };
  }
  Array.prototype.forEach.call(document.querySelectorAll("table.fcr-t"), function (tb) {
    var heads = tb.querySelectorAll("thead th"), body = tb.tBodies[0];
    Array.prototype.forEach.call(heads, function (th, ci) {
      if (th.getAttribute("data-nosort")) return;
      th.addEventListener("click", function () {
        var dir = th.getAttribute("data-dir") === "asc" ? -1 : 1;
        Array.prototype.forEach.call(heads, function (o) { o.removeAttribute("data-dir"); }); th.setAttribute("data-dir", dir === 1 ? "asc" : "desc");
        var keyed = Array.prototype.map.call(body.rows, function (r, i) { return { r: r, k: key(r.cells[ci]), i: i }; });
        keyed.sort(function (a, b) {
          if (!a.k && !b.k) return a.i - b.i; if (!a.k) return 1; if (!b.k) return -1;
          var x = a.k.n !== undefined ? a.k.n : a.k.s, y = b.k.n !== undefined ? b.k.n : b.k.s; if (typeof x !== typeof y) { x = String(x); y = String(y); }
          return (x < y ? -1 : x > y ? 1 : a.i - b.i) * dir;
        });
        keyed.forEach(function (o) { body.appendChild(o.r); });
      });
    });
  });
<?php if ($canPin): ?>
  // PINs: nothing is in the page. One POST per click, the PIN is shown for about 30 seconds, then wiped; closing the box wipes it too.
  var M = document.getElementById("pinM"), cur = 0, tmr = null, left = 0, V = document.getElementById("pinV"), W = document.getElementById("pinW"), MSG = document.getElementById("pinMsg"), PN = document.getElementById("pinNew"), PO = document.getElementById("pinOld");
  var url = "<?= h(BASE_URL) ?>/lists/fuel-cards/pin.php";
  function wipe() { clearInterval(tmr); tmr = null; V.textContent = ""; V.style.display = "none"; W.textContent = ""; document.getElementById("pinShow").style.display = ""; }
  function post(body, ok, bad) {
    var x = new XMLHttpRequest(); x.open("POST", url); x.setRequestHeader("Content-Type", "application/json");
    x.onload = function () { var r = {}; try { r = JSON.parse(x.responseText); } catch (e) {} if (r.success) ok(r); else bad(r.error || "That could not be done."); };
    x.onerror = function () { bad("No answer from the server."); }; x.send(JSON.stringify(body));
  }
  function close() { wipe(); PN.value = ""; PO.value = ""; MSG.textContent = ""; M.classList.remove("on"); cur = 0; }
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest(".pinb") : null; if (!b) return;
    cur = parseInt(b.getAttribute("data-id"), 10); wipe(); PN.value = ""; PO.value = ""; MSG.textContent = "";
    document.getElementById("pinH").textContent = "Card PIN"; document.getElementById("pinS").textContent = b.getAttribute("data-card"); M.classList.add("on");
  });
  document.getElementById("pinGo").addEventListener("click", function () {
    MSG.textContent = ""; var id = cur;
    post({ action: "view", id: id }, function (r) {
      if (id !== cur) return; V.textContent = r.pin; V.style.display = ""; document.getElementById("pinShow").style.display = "none"; left = 30;
      var info = (r.oldPin ? "Old PIN: " + r.oldPin + ". " : "") + (r.by ? "Last set by " + r.by + (r.at ? ", " + r.at : "") + ". " : "");
      function tick() { W.textContent = info + "Hides in " + left + " s."; if (--left < 0) wipe(); }
      tick(); clearInterval(tmr); tmr = setInterval(tick, 1000);
    }, function (m) { MSG.className = "msg"; MSG.textContent = m; });
  });
  document.getElementById("pinSave").addEventListener("click", function () {
    var id = cur, np = PN.value.trim(), op = PO.value.trim(); if (!np) { MSG.className = "msg"; MSG.textContent = "Type the new PIN."; return; }
    post({ action: "set", id: id, pin: np, oldPin: op }, function (r) { PN.value = ""; PO.value = ""; wipe(); MSG.className = "msg ok"; MSG.textContent = r.result === "Same" ? "That is already the PIN." : "PIN saved."; },
      function (m) { MSG.className = "msg"; MSG.textContent = m; });
  });
  document.getElementById("pinClose").addEventListener("click", close); M.addEventListener("click", function (e) { if (e.target === M) close(); });
  document.addEventListener("visibilitychange", function () { if (document.hidden) wipe(); });
  var LM = document.getElementById("logM"), LB = document.getElementById("logBody");
  function esc(s) { return String(s == null ? "" : s).replace(/[&<>"]/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]; }); }
  var lb = document.getElementById("pinLogBtn"); if (lb) lb.addEventListener("click", function () {
    LB.innerHTML = "<p>Loading…</p>"; LM.style.display = "flex";
    post({ action: "log" }, function (r) {
      LB.innerHTML = '<table class="fcr-t"><thead><tr><th data-nosort="1">When</th><th data-nosort="1">What</th><th data-nosort="1">Card</th><th data-nosort="1">By</th><th data-nosort="1">Note</th></tr></thead><tbody>' + (r.log || []).map(function (x) { return "<tr><td>" + esc(x.LoggedAt) + "</td><td>" + esc(x.Action) + "</td><td>" + esc(x.Supplier) + " " + esc(x.CardLast6) + "</td><td>" + esc(x.ByUser) + "</td><td>" + esc(x.Note) + "</td></tr>"; }).join("") + "</tbody></table>";
    }, function (m) { LB.innerHTML = "<p style='color:#8e2c27'>" + esc(m) + "</p>"; });
  });
  document.getElementById("logClose").addEventListener("click", function () { LM.style.display = "none"; });
<?php endif; ?>
  apply();
})();
</script>
<?php lists_shell_end(); require __DIR__ . '/../../includes/footer.php'; ?>
