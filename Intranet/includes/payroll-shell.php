<?php
/**
 * The Payroll section's shell: the same blue menu and page card as the Fuel pages (includes/fuel-shell.php), with the Payroll menu.
 * A Payroll page calls payroll_shell_start('<page key>') right after includes/header.php, payroll_shell_head('Title', $controlsHtml, $sub) for the white header card,
 * puts its content in <div class="fx-card">...</div>, and calls payroll_shell_end() before includes/footer.php.
 */
require_once __DIR__ . '/fuel-shell.php';
function payroll_menu(): array {
    $m = [
        ['payroll-overview', 'Overview', '', '<path d="M3 3v18h18"/><path d="M8 17v-5"/><path d="M13 17V8"/><path d="M18 17v-3"/>'],
        ['payroll-brokers', 'Broker Pay', 'brokers/', '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9v.01M18 15v.01"/>'],
        ['payroll-broker-analysis', 'Broker Pay Analysis', 'brokers/analysis.php', '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>'],
        ['payroll-broker-repeats', 'Pay Repeats to Review', 'brokers/repeats.php', '<rect x="8" y="8" width="13" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"/>'],
        ['payroll-driver-pay', 'Driver Pay', 'driver-pay/', '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9"/>'],
        ['payroll-driver-pay-analysis', 'Driver Pay Analysis', 'driver-pay/analysis.php', '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>'],
        ['payroll-pay-explanations', 'Pay Explanations', 'driver-pay/explanations.php', '<path d="M21 15a2 2 0 0 1-2 2H8l-5 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M8 8h8M8 12h5"/>'],
        ['payroll-contracts', 'Union Contracts', 'contracts/', '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>'],
        ['payroll-imports', 'Pay Period Imports', 'imports.php', '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18M9 16l2 2 4-4"/>'],
    ];
    $out = [];
    foreach ($m as $x) if ($x[0] === 'payroll-overview' || user_can_access_page($x[0])) { $x[2] = BASE_URL . '/payroll/' . $x[2]; $out[] = $x; }
    return $out;
}
function payroll_shell_start(string $on): void {
    echo '<style>
.dc-app { --paper: #f4f6fa; --line: #e1e6ef; }   /* cool blue-grey, no beige, as on the Fuel pages */
.dc-main table thead th, .dc-main .report-table thead th { background: #eef3f9; color: #44506a; }
.dc-main tr.drv:hover td, .dc-main .report-table tbody tr:hover td { background: #f1f5fb; }
.dc-main tr.sub td { background: #f6f8fc; }
</style>';
    fuel_shell_start($on, payroll_menu(), 'Payroll', '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/>');
}
function payroll_shell_head(string $title, string $controls = '', string $sub = ''): void { fuel_shell_head($title, $controls, $sub); }
function payroll_shell_end(): void { fuel_shell_end(); }
