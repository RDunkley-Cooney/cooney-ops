<?php
/**
 * Fuel cards declined at the pump (Ultramar's authorization report, dbo.vFuelCardAuthorization, Data side script 25).
 * fuel_declined_cards(): one entry per card and reason, newest first. fuel_declined_banner(): the red bar on the Fuel Reporting hub (not on Home: many people there never look at fuel, Rob 2026-12-23).
 */
require_once __DIR__ . '/fuel-table.php';

/** The declined swipes in [$from, $to] (Y-m-d), newest first, each with _ts (time) and _okTs (that card's newest completed fill, or 0). */
function fuel_declined_rows(string $from, string $to): array
{
    $pdo = get_pdo();
    $st = $pdo->prepare("SELECT Supplier, AuthDateTime, CardNumber, CardLast4, HolderName, CardStatus, Site, Location, ErrorCode, VehicleKeyed, ProductType
        FROM dbo.vFuelCardAuthorization WHERE Status = 'Denied' AND AuthDateTime >= :a AND AuthDateTime < :b ORDER BY AuthDateTime DESC");
    $st->execute([':a' => $from, ':b' => date('Y-m-d', strtotime($to . ' +1 day'))]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $ok = [];
    $st = $pdo->query("SELECT CardNumber, MAX(AuthDateTime) AS LastOk FROM dbo.FuelCardAuthorization WHERE Status = 'Accepted' AND TrxType = 'Completion' GROUP BY CardNumber");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $ok[trim((string)$r['CardNumber'])] = (int)ft_ts($r['LastOk']);
    foreach ($rows as &$r) { $r['_ts'] = (int)ft_ts($r['AuthDateTime']); $r['_okTs'] = $ok[trim((string)$r['CardNumber'])] ?? 0; } unset($r);
    return $rows;
}

/** The same swipes put together per card and reason: Swipes, Trucks, Places, the newest time, and Worked (the card has filled up since). */
function fuel_declined_cards(array $rows): array
{
    $out = [];
    foreach ($rows as $r) {
        $why = trim((string)$r['ErrorCode']) ?: 'No reason given'; $k = trim((string)$r['CardNumber']) . '|' . $why;
        if (!isset($out[$k])) $out[$k] = ['Supplier' => trim((string)$r['Supplier']), 'Card' => trim((string)$r['CardLast4']), 'Holder' => trim((string)$r['HolderName']), 'ListStatus' => trim((string)$r['CardStatus']),
            'Reason' => $why, 'Swipes' => 0, 'Trucks' => [], 'Places' => [], 'LastTs' => $r['_ts'], 'OkTs' => $r['_okTs'], 'Worked' => $r['_okTs'] > $r['_ts']];
        $out[$k]['Swipes']++;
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
        $cards = fuel_declined_cards(fuel_declined_rows(date('Y-m-d', strtotime('-' . $days . ' days')), date('Y-m-d')));
    } catch (Throwable $e) { safe_err($e); return; }   // logged; a page that only shows the bar must still open
    if (!$cards) return;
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
