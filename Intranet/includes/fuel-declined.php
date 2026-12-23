<?php
/**
 * Fuel cards declined at the pump (Ultramar's authorization report and Petro-Canada's declined transaction report; dbo.vFuelCardAuthorization, Data side scripts 25 and 29).
 * fuel_declined_cards(): one entry per card and reason, newest first. fuel_declined_banner(): the red bar on the Fuel Reporting hub (not on Home: many people there never look at fuel, Rob 2026-12-23).
 */
require_once __DIR__ . '/fuel-table.php';

/** The declined swipes in [$from, $to] (Y-m-d), newest first, each with _ts (time) and _okTs (that card's newest completed fill, or 0). */
function fuel_declined_rows(string $from, string $to): array
{
    $pdo = get_pdo();
    $st = $pdo->prepare("SELECT FuelCardAuthorizationID, Supplier, AuthDateTime, CardNumber, CardLast4, HolderName, CardStatus, Site, Location, ErrorCode, VehicleKeyed, ProductType, LastFillAt, ClearID, ClearedAt, ClearedBy, ClearedNote
        FROM dbo.vFuelCardAuthorization WHERE Status = 'Denied' AND AuthDateTime >= :a AND AuthDateTime < :b ORDER BY AuthDateTime DESC");
    $st->execute([':a' => $from, ':b' => date('Y-m-d', strtotime($to . ' +1 day'))]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['_ts'] = (int)ft_ts($r['AuthDateTime']); $r['_okTs'] = (int)ft_ts($r['LastFillAt']); } unset($r);
    return $rows;
}

/** The same swipes put together per card and reason: Swipes, Trucks, Places, the newest time, and Worked (the card has filled up since).
    Misuse says why a card may be misused, or '': 3 or more wrong PINs on one day, or tried after it was turned off (Rob, 2026-12-23).
    ClearID etc.: its newest swipe was looked into and cleared (clear.php). Cleared swipes don't count for Misuse; a new refusal opens the card again. */
function fuel_declined_cards(array $rows): array
{
    $out = []; $pins = [];
    $isPin = function ($why) { return preg_match('/\(PIN\)|Secure ID/i', $why) === 1; };   // PetroPass: Invalid Driver ID (PIN); Ultramar: Invalid Secure ID
    foreach ($rows as $r) if (!(int)$r['ClearID'] && $isPin((string)$r['ErrorCode'])) { $k = trim((string)$r['Supplier']) . '|' . trim((string)$r['CardNumber']); $d = date('Y-m-d', $r['_ts']); $pins[$k][$d] = ($pins[$k][$d] ?? 0) + 1; }
    foreach ($rows as $r) {
        $why = trim((string)$r['ErrorCode']) ?: 'No reason given'; $k = trim((string)$r['Supplier']) . '|' . trim((string)$r['CardNumber']) . '|' . $why;
        if (!isset($out[$k])) $out[$k] = ['Supplier' => trim((string)$r['Supplier']), 'Card' => trim((string)$r['CardLast4']), 'Holder' => trim((string)$r['HolderName']), 'ListStatus' => trim((string)$r['CardStatus']),
            'Reason' => $why, 'Swipes' => 0, 'Trucks' => [], 'Places' => [], 'FirstTs' => $r['_ts'], 'LastTs' => $r['_ts'], 'OkTs' => $r['_okTs'], 'Worked' => $r['_okTs'] > $r['_ts'],
            'NewestID' => (int)$r['FuelCardAuthorizationID'], 'ClearID' => (int)$r['ClearID'], 'ClearedTs' => (int)$r['ClearID'] ? (int)ft_ts($r['ClearedAt']) : 0, 'ClearedBy' => trim((string)$r['ClearedBy']), 'ClearedNote' => trim((string)$r['ClearedNote']),
            'Misuse' => (int)$r['ClearID'] ? '' : ($isPin($why) && max($pins[trim((string)$r['Supplier']) . '|' . trim((string)$r['CardNumber'])] ?? [0]) >= 3 ? '3 or more wrong PINs in a day' : (preg_match('/inactive card|card invalidated/i', $why) ? 'Tried after the card was turned off' : ''))];
        $out[$k]['Swipes']++; $out[$k]['FirstTs'] = min($out[$k]['FirstTs'], $r['_ts']);
        $v = trim((string)$r['VehicleKeyed']); if ($v !== '') $out[$k]['Trucks'][$v] = $v;
        $p = trim((string)$r['Location']) ?: ('Site ' . trim((string)$r['Site'])); $out[$k]['Places'][$p] = $p;
    }
    return array_values($out);
}

/** The red bar: cards declined in the last $days days. Nothing for people without the page, when there are none, or when it cannot be read. */
function fuel_declined_banner(int $days = 7): void
{
    try {
        if (!user_can_access_page('fuel-declined')) return;
        $cards = fuel_declined_cards(array_filter(fuel_declined_rows(date('Y-m-d', strtotime('-' . $days . ' days')), date('Y-m-d')), function ($r) { return !(int)$r['ClearID']; }));   // not the cleared ones
    } catch (Throwable $e) { safe_err($e); return; }   // logged; a page that only shows the bar must still open
    if (!$cards) return;
    usort($cards, function ($x, $y) { return [$x['Worked'], $y['LastTs']] <=> [$y['Worked'], $x['LastTs']]; });   // only five fit: drivers who may still be stuck first
    $n = 0; foreach ($cards as $c) $n += $c['Swipes'];
    $url = BASE_URL . '/fuel/declined/';
    echo '<style>.fd-bar{display:block; background:#b3261e; color:#fff !important; border-radius:10px; padding:12px 18px; margin:0 0 16px; text-decoration:none !important; box-shadow:0 2px 8px rgba(120,20,15,.3); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;} .fd-bar:hover{background:#9c1f18;} .fd-bar:focus-visible{outline:3px solid #f2b8b5; outline-offset:2px;}
.fd-h{display:flex; flex-wrap:wrap; align-items:baseline; gap:4px 12px; font-size:18px; font-weight:700;} .fd-h small{margin-left:auto; font-size:13px; font-weight:600; text-decoration:underline;} .fd-l{list-style:none; margin:6px 0 0; padding:0; font-size:14px; line-height:1.55;} .fd-l b{font-weight:700;}</style>';
    echo '<a class="fd-bar" href="' . h($url) . '"><span class="fd-h"><span>&#9888; Fuel card declined: ' . $n . ' swipe' . ($n === 1 ? '' : 's') . ' in the last ' . $days . ' days</span><small>See all</small></span><ul class="fd-l">';
    foreach (array_slice($cards, 0, 5) as $c) {
        echo '<li><b>' . h($c['Supplier'] . ' ' . $c['Card']) . '</b>' . ($c['Holder'] !== '' ? ' (' . h($c['Holder']) . ')' : '') . ': <b>' . h($c['Reason']) . '</b>' . ($c['Swipes'] > 1 ? ', ' . $c['Swipes'] . ' times, last' : ',')
            . ' ' . h(date('D, M j, g:i A', $c['LastTs'])) . ($c['Trucks'] ? ', unit keyed ' . h(implode(', ', $c['Trucks'])) : '') . ', ' . h(implode('; ', $c['Places'])) . ($c['Worked'] ? ' &middot; has worked since' : ' &middot; <b>no fill since</b>') . '</li>';
    }
    if (count($cards) > 5) echo '<li>and ' . (count($cards) - 5) . ' more</li>';
    echo '</ul></a>';
}
