<?php
$pageTitle = 'Home';
// Each tile below is wrapped in user_can_access_page($key) so a user only ever sees
// the landing pages they've actually been granted -- no separate enforcement call
// needed here since this IS the page require_page_access() would otherwise redirect to.
require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/hub-side.php';
require_once __DIR__ . '/includes/fuel-declined.php';
$orderedHomePages = get_ordered_top_level_pages();
$orderedHomePageKeys = array_column($orderedHomePages, 'PageKey');

// A person who holds one or more roles (Manage users) sees only their role cards here; everyone else, and admins, see all the cards.
$__me = current_user();
$roleOnly = $__me && !(int)$__me['IsAdmin'] && count(user_roles()) > 0;
$showTile = function (string $key) use ($roleOnly) { return !$roleOnly && user_can_access_page($key); };
$myPages = my_top_pages(8, 90);
$myTasks = task_list(); $tOpen = 0; foreach ($myTasks as $t) if (!(int)$t['Done']) $tOpen++;
require __DIR__ . '/includes/header.php';
?>

<style>main.page { max-width: none !important; width: 100%; box-sizing: border-box; padding-left: 24px !important; padding-right: 24px !important; padding-top: 37.5px !important; }</style>
<section class="landing">
    <?php fuel_declined_banner(); // red bar: fuel cards declined in the last 7 days ?>
    <div class="home-3">
    <div class="home-left"><?php if (function_exists('hub_calendar')) { try { hub_calendar(); } catch (Throwable $e) { /* optional */ } } ?></div>
    <div class="home-mid">
    <div class="landing-tiles">
        <?php if ($showTile('executive')): ?>
        <a class="tile" href="<?= BASE_URL ?>/executive/" data-page-key="executive">
            <span class="tile-label">Executive Summaries</span>
            <span class="tile-desc">One-page summaries to read at a glance and print, starting with Operations.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('utilization')): ?>
        <a class="tile" href="<?= BASE_URL ?>/utilization/" data-page-key="utilization">
            <span class="tile-label">Driver / Truck Utilization</span>
            <span class="tile-desc">Driver and truck reports, starting with On-Time Delivery by driver.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('payroll')): ?>
        <a class="tile" href="<?= BASE_URL ?>/payroll/" data-page-key="payroll">
            <span class="tile-label">Payroll</span>
            <span class="tile-desc">Broker (owner-operator) pay settlements, checked against TMW orders.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('customer-rates')): ?>
        <a class="tile" href="<?= BASE_URL ?>/rates/" data-page-key="customer-rates">
            <span class="tile-label">Customer Rates</span>
            <span class="tile-desc">Customer rates and contracts: contacts, rate tables, agreement terms, expiry dates and rates held for next year.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('gate')): ?>
        <a class="tile" href="<?= BASE_URL ?>/gate/" data-page-key="gate">
            <span class="tile-label">Gate Reports</span>
            <span class="tile-desc">Gate log data and the carrier name cross-reference.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('telematics')): ?>
        <a class="tile" href="<?= BASE_URL ?>/telematics/" data-page-key="telematics">
            <span class="tile-label">Telematics Reports</span>
            <span class="tile-desc">GPS vehicle activity and truck trip data — map, ping log, and fuel/idle/speed reports.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('customer-summary')): ?>
        <a class="tile" href="<?= BASE_URL ?>/customer-summary/" data-page-key="customer-summary">
            <span class="tile-label">Customer Summary</span>
            <span class="tile-desc">Origin-destination hotspot map, lane analysis, and daily/weekly/monthly summaries.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('fuel')): ?>
        <a class="tile" href="<?= BASE_URL ?>/fuel/" data-page-key="fuel">
            <span class="tile-label">Fuel Reporting</span>
            <span class="tile-desc">Fuel purchase, consumption, and cost reporting.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('what-if')): ?>
        <a class="tile" href="<?= BASE_URL ?>/what-if/" data-page-key="what-if">
            <span class="tile-label">What If</span>
            <span class="tile-desc">Scenarios for how brokers are charged and paid: chargeback, rate table and pay.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('it')): ?>
        <a class="tile" href="<?= BASE_URL ?>/it/" data-page-key="it">
            <span class="tile-label">IT Reports</span>
            <span class="tile-desc">Reports for internal IT use.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('maintenance')): ?>
        <a class="tile" href="<?= BASE_URL ?>/maintenance/" data-page-key="maintenance">
            <span class="tile-label">Maintenance</span>
            <span class="tile-desc">Maintenance reporting.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('recruiting')): ?>
        <a class="tile" href="<?= BASE_URL ?>/recruiting/" data-page-key="recruiting">
            <span class="tile-label">Recruiting</span>
            <span class="tile-desc">Drivers hired and left, this year against last, and who is ready to retire.</span>
        </a>
        <?php endif; ?>
        <?php if ($showTile('payables')): ?>
        <a class="tile" href="<?= BASE_URL ?>/payables/" data-page-key="payables">
            <span class="tile-label">Payables</span>
            <span class="tile-desc">Vendor invoices and rates, wash and IT payables, and contract (service) driver invoices.</span>
        </a>
        <?php endif; ?>
        <?php foreach (user_roles() as $__role): if (!user_can_access_page('role-' . $__role['RoleKey'])) continue; ?>
        <a class="tile" href="<?= BASE_URL ?>/role/?r=<?= h($__role['RoleKey']) ?>" data-page-key="role-<?= h($__role['RoleKey']) ?>">
            <span class="tile-label"><?= h($__role['DisplayName']) ?></span>
            <span class="tile-desc"><?= h($__role['Description'] ?: 'The pages for this role.') ?></span>
        </a>
        <?php endforeach; ?>
    </div>
    </div>
    <div class="home-right">
    <?php hub_side(); ?>
    </div>
    </div>
</section>

<script src="<?= h(BASE_URL) ?>/assets/reorder.js"></script>
<script>
IntranetReorder.init('.landing-tiles', '', '<?= h(BASE_URL) ?>/includes/save-page-order.php', <?= json_encode($orderedHomePageKeys) ?>);
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
