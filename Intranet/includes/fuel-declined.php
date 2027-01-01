<?php
/**
 * Fuel cards declined at the pump (Ultramar's authorization report and Petro-Canada's declined transaction report; dbo.vFuelCardAuthorization, Data side scripts 25 and 29),
 * and Petro-Canada's card alerts (its Exception Monitoring Report, Status 'Alert', script 40): purchases that went through but look odd.
 * fuel_declined_cards(): one entry per card and reason, newest first. fuel_declined_banner(): the red bar on the Fuel Reporting hub (not on Home: many people there never look at fuel, Rob 2026-12-23).
 */
require_once __DIR__ . '/fuel-table.php';

/** The declined swipes and card alerts in [$from, $to] (Y-m-d), newest first, each with _ts (time) and _okTs (that card's newest completed fill, or 0). */
function fuel_declined_rows(string $from, string $to): array
{
    $pdo = get_pdo();
    $st = $pdo->prepare("SELECT FuelCardAuthorizationID, Status, Litres, MerchantAmount, GpsResult, GpsText, LastUsedAt, Supplier, AuthDateTime, CardNumber, CardLast4, HolderName, CardStatus, Site, Location, ErrorCode, VehicleKeyed, ProductType, LastFillAt, ClearID, ClearedAt, ClearedBy, ClearedNote
        FROM dbo.vFuelCardAuthorization WHERE Status IN ('Denied', 'Alert') AND AuthDateTime >= :a AND AuthDateTime < :b ORDER BY AuthDateTime DESC");
    $st->execute([':a' => $from, ':b' => date('Y-m-d', strtotime($to . ' +1 day'))]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['_ts'] = (int)ft_ts($r['AuthDateTime']); $r['_okTs'] = (int)ft_ts($r['LastFillAt']); } unset($r);
    return $rows;
}

/** What a card alert's purchase was: "332.5 L, $601.50". */
function fuel_alert_bought(array $r): string
{
    $p = [];
    if (is_numeric($r['Litres'])) $p[] = rtrim(rtrim(number_format((float)$r['Litres'], 3), '0'), '.') . ' L';
    if (is_numeric($r['MerchantAmount'])) $p[] = '$' . number_format((float)$r['MerchantAmount'], 2);
    return implode(', ', $p);
}

/** The same swipes put together per card and reason: Swipes, Trucks, Places, the newest time, and Worked (the card has filled up since).
    Misuse says why a card may be misused, or '': 3 or more wrong PINs on one day, or tried after it was turned off (Rob, 2026-12-23).
    ClearID etc.: its newest swipe was looked into and cleared (clear.php). Cleared swipes don't count for Misuse; a new refusal opens the card again.
    Alert: a Petro-Canada card alert instead of a refusal (Bought says what was bought); Worked is false and means nothing for it. */
function fuel_declined_cards(array $rows): array
{
    $out = []; $pins = [];
    $isPin = function ($why) { return preg_match('/\(PIN\)|Secure ID/i', $why) === 1; };   // PetroPass: Invalid Driver ID (PIN); Ultramar: Invalid Secure ID
    foreach ($rows as $r) if (!(int)$r['ClearID'] && $isPin((string)$r['ErrorCode'])) { $k = trim((string)$r['Supplier']) . '|' . trim((string)$r['CardNumber']); $d = date('Y-m-d', $r['_ts']); $pins[$k][$d] = ($pins[$k][$d] ?? 0) + 1; }
    foreach ($rows as $r) {
        $why = trim((string)$r['ErrorCode']) ?: 'No reason given'; $k = trim((string)$r['Supplier']) . '|' . trim((string)$r['CardNumber']) . '|' . $why; $al = trim((string)$r['Status']) === 'Alert';
        if (!isset($out[$k])) $out[$k] = ['Supplier' => trim((string)$r['Supplier']), 'Card' => trim((string)$r['CardLast4']), 'Holder' => trim((string)$r['HolderName']), 'ListStatus' => trim((string)$r['CardStatus']),
            'Reason' => $why, 'Swipes' => 0, 'Trucks' => [], 'Places' => [], 'FirstTs' => $r['_ts'], 'LastTs' => $r['_ts'], 'OkTs' => $r['_okTs'], 'Worked' => !$al && $r['_okTs'] > $r['_ts'], 'Alert' => $al, 'Bought' => $al ? fuel_alert_bought($r) : '', 'Gps' => trim((string)$r['GpsText']), 'GpsOk' => trim((string)$r['GpsResult']) === 'At pump', 'UsedTs' => $al ? (int)ft_ts($r['LastUsedAt']) : 0,
            'NewestID' => (int)$r['FuelCardAuthorizationID'], 'ClearID' => (int)$r['ClearID'], 'ClearedTs' => (int)$r['ClearID'] ? (int)ft_ts($r['ClearedAt']) : 0, 'ClearedBy' => trim((string)$r['ClearedBy']), 'ClearedNote' => trim((string)$r['ClearedNote']),
            'Misuse' => (int)$r['ClearID'] ? '' : ($isPin($why) && max($pins[trim((string)$r['Supplier']) . '|' . trim((string)$r['CardNumber'])] ?? [0]) >= 3 ? '3 or more wrong PINs in a day' : (preg_match('/inactive card|card invalidated/i', $why) ? 'Tried after the card was turned off' : ''))];
        $out[$k]['Swipes']++; $out[$k]['FirstTs'] = min($out[$k]['FirstTs'], $r['_ts']);
        $v = trim((string)$r['VehicleKeyed']); if ($v !== '') $out[$k]['Trucks'][$v] = $v;
        $p = trim((string)$r['Location']) ?: ('Site ' . trim((string)$r['Site'])); $out[$k]['Places'][$p] = $p;
    }
    return array_values($out);
}

/** The red bar: cards declined, or flagged by Petro-Canada, in the last $days days. Nothing for people without the page, when there are none, or when it cannot be read.
    Each line has a Clear button (fuel/declined/clear.php) for people who have the Fraud Charges page, as on the Declined Fuel Cards page. */
function fuel_declined_banner(int $days = 7): void
{
    try {
        if (!user_can_access_page('fuel-declined')) return;
        $cards = fuel_declined_cards(array_filter(fuel_declined_rows(date('Y-m-d', strtotime('-' . $days . ' days')), date('Y-m-d')), function ($r) { return !(int)$r['ClearID'] && trim((string)$r['GpsResult']) !== 'At pump'; }));   // not the cleared ones, nor alerts where GPS has our truck at the pump
    } catch (Throwable $e) { safe_err($e); return; }   // logged; a page that only shows the bar must still open
    if (!$cards) return;
    usort($cards, function ($x, $y) { return [!$x['Alert'], $x['Worked'], $y['LastTs']] <=> [!$y['Alert'], $y['Worked'], $x['LastTs']]; });   // only five fit: alerts (rare), then drivers who may still be stuck
    $n = $na = 0; foreach ($cards as $c) { if ($c['Alert']) $na += $c['Swipes']; else $n += $c['Swipes']; }
    $head = []; if ($n) $head[] = 'Fuel card declined: ' . $n . ' swipe' . ($n === 1 ? '' : 's'); if ($na) $head[] = ($n ? 'Petro-Canada' : 'Fuel card: Petro-Canada') . ' flagged ' . $na . ' purchase' . ($na === 1 ? '' : 's');
    $url = BASE_URL . '/fuel/declined/';
    echo '<style>.fd-bar{background:#b3261e; color:#fff; border-radius:10px; padding:12px 18px; margin:0 0 16px; box-shadow:0 2px 8px rgba(120,20,15,.3); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;} .fd-bar a{color:#fff;} .fd-bar a:focus-visible,.fd-bar button:focus-visible{outline:3px solid #f2b8b5; outline-offset:2px;}
.fd-clr{font:600 12px/18px inherit; font-family:inherit; font-size:12px; line-height:18px; padding:0 9px; margin-left:8px; border:1px solid rgba(255,255,255,.75); border-radius:6px; background:transparent; color:#fff; cursor:pointer;} .fd-clr:hover{background:#fff; color:#b3261e;}
.fd-h{display:flex; flex-wrap:wrap; align-items:baseline; gap:4px 12px; font-size:18px; font-weight:700;} .fd-h a{text-decoration:none;} .fd-h a.fd-all{margin-left:auto; font-size:13px; font-weight:600; text-decoration:underline;} .fd-l{list-style:none; margin:6px 0 0; padding:0; font-size:14px; line-height:1.55;} .fd-l b{font-weight:700;}</style>';
    $canClear = user_can_access_page('fuel-fraud');
    echo '<div class="fd-bar"><div class="fd-h"><a href="' . h($url) . '">&#9888; ' . h(implode('; ', $head)) . ' in the last ' . $days . ' days</a><a class="fd-all" href="' . h($url) . '">See all</a></div><ul class="fd-l">';
    foreach (array_slice($cards, 0, 5) as $c) {
        echo '<li><b>' . h($c['Supplier'] . ' ' . $c['Card']) . '</b>' . ($c['Holder'] !== '' ? ' (' . h($c['Holder']) . ')' : '') . ': <b>' . h($c['Reason']) . '</b>' . ($c['Bought'] !== '' ? ', ' . h($c['Bought']) : '') . ($c['Swipes'] > 1 ? ', ' . $c['Swipes'] . ' times, last' : ',')
            . ' ' . h(date('D, M j, g:i A', $c['LastTs'])) . ($c['Trucks'] ? ', unit keyed ' . h(implode(', ', $c['Trucks'])) : '') . ', ' . h(implode('; ', $c['Places'])) . ($c['Alert'] ? ' &middot; flagged by Petro-Canada' . ($c['Gps'] !== '' ? ': <b>' . h($c['Gps']) . '</b>' : ', check with the driver') : ($c['Worked'] ? ' &middot; has worked since' : ' &middot; <b>no fill since</b>'))
            . ($canClear ? ' <button type="button" class="fd-clr" data-id="' . $c['NewestID'] . '" data-card="' . h($c['Supplier'] . ' ' . $c['Card']) . '" title="Looked into it: nothing wrong. Takes it off this bar">Clear</button>' : '') . '</li>';
    }
    if (count($cards) > 5) echo '<li>and ' . (count($cards) - 5) . ' more</li>';
    echo '</ul></div>';
    if ($canClear) echo '<script>(function () { Array.prototype.forEach.call(document.querySelectorAll(".fd-clr"), function (b) { b.addEventListener("click", function () {
  var n = prompt("Clear " + b.getAttribute("data-card") + ": looked into it, nothing wrong. Note (optional), for example: asked the driver", ""); if (n === null) return;
  b.disabled = true; var x = new XMLHttpRequest(); x.open("POST", ' . json_encode($url . 'clear.php') . '); x.setRequestHeader("Content-Type", "application/json");
  x.onload = function () { var r = {}; try { r = JSON.parse(x.responseText); } catch (e) {} if (r.success) location.reload(); else { b.disabled = false; alert(r.error || "Could not save"); } };
  x.onerror = function () { b.disabled = false; alert("Could not reach the server"); }; x.send(JSON.stringify({action: "clear", id: +b.getAttribute("data-id"), note: n})); }); }); })();</script>';
}
