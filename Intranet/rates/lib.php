<?php
/**
 * Customer Rates and contracts: shared helpers. Read with report_ro (get_pdo), written with the existing fuel_editor login (get_pdo_fuel; sql/255 grants it the Rate tables). Written for SQL Server 2008 (no IIF / CONCAT / OFFSET).
 */
require_once __DIR__ . '/../includes/payroll-shell.php';   // fuel_shell_start / _head / _end
function get_pdo_rates(): PDO { return get_pdo_fuel(); }   // the existing editor login; sql/255 grants it the Rate tables
function rates_types(): array {
    return ['A' => 'Lane rates (flat rate per load)', 'B' => 'Accessorial agreement only', 'C' => '3rd party carrier (what we pay)', 'D' => 'Mileage tariff + point-to-point rates', 'E' => 'Mileage tariff'];
}
function rates_menu(): array {
    return [['customer-overview', 'Overview', BASE_URL . '/rates/', '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>'],
            ['customer-rates', 'Customers', BASE_URL . '/rates/customers.php', '<path d="M3 21V8l9-5 9 5v13"/><path d="M9 21v-6h6v6"/><path d="M7 11h2M15 11h2"/>'],
            ['customer-compare', 'Contract Compare', BASE_URL . '/rates/compare.php', '<rect x="3" y="4" width="7" height="16" rx="1"/><rect x="14" y="4" width="7" height="16" rx="1"/><path d="M5.5 9h2M5.5 13h2M16.5 9h2M16.5 13h2"/>'],
            ['customer-contacts', 'Contacts', BASE_URL . '/rates/contacts.php', '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/>'],
            ['customer-letter', 'Rate Letter', BASE_URL . '/rates/letter.php', '<path d="M6 3h9l4 4v14H6z"/><path d="M15 3v4h4"/><path d="M9 12h7M9 16h7"/>'],
            ['customer-letterhead', 'Letterhead', BASE_URL . '/rates/letterhead.php', '<path d="M4 4h16v16H4z"/><path d="M8 9h8M8 13h8M8 17h5"/>'],
            ['fuel-amrize-contract', 'Amrize Contract', BASE_URL . '/rates/amrize-contract/', '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>']];
}
/** the letterhead address printed at the top of rate letters (one line per row); stored in dbo.RateSetting (sql/261) */
function rates_letterhead(PDO $pdo): string {
    try { $v = $pdo->query("SELECT SettingValue FROM dbo.RateSetting WHERE SettingKey = 'letterhead'")->fetchColumn(); } catch (Throwable $e) { $v = false; }
    return ($v !== false && $v !== null) ? str_replace("\r", '', (string)$v) : 'Belleville, Ontario';
}
function rates_shell_start(string $on = 'customer-rates'): void {
    echo '<style>.dc-app { --paper: #f4f6fa; --line: #e1e6ef; } .dc-app > .dc-side { margin-bottom: 10px !important; }   /* the menu ends level with the bottom of the tiles (same as the 10px under the tiles) */ .dc-main table thead th, .dc-main .report-table thead th { background: #eef3f9; color: #44506a; } .dc-main .report-table tbody tr:hover td { background: #f1f5fb; }</style>';
    // an expanded box: its table uses the whole width and the columns spread out (more room in each cell, short columns no longer squeezed to their text)
    echo '<style>.fx-card.open .ov-t th, .fx-card.open .ov-t td, .fx-card.open .rc-t th, .fx-card.open .rc-t td { padding-left: 14px; padding-right: 14px; } .fx-card.open table.ov-t, .fx-card.open table.rc-t { width: 100%; } .fx-card.open .rc-sch .rc-t thead th, .rc-sch.open .rc-t thead th { width: auto; } .rc-sch.open .rc-t thead th.ntc, .rc-sch.open .rc-t td.nt { width: auto; max-width: 360px; } .fx-card.open .ov-t td.c1 { width: 300px; min-width: 240px; }</style>';
    // the blue menu always ends level with the bottom of the last tile, whatever the window height or page
    echo '<script>(function () { function align() { var side = document.querySelector(".dc-app > .dc-side"), st = document.querySelector(".fx-stack"); if (!side || !st) return; side.style.removeProperty("margin-bottom");
      var kids = Array.prototype.filter.call(st.children, function (e) { return e.offsetParent !== null && !/^(SCRIPT|STYLE)$/.test(e.tagName); }); var last = kids[kids.length - 1]; if (!last) return;
      var d = side.getBoundingClientRect().bottom - last.getBoundingClientRect().bottom; side.style.setProperty("margin-bottom", (parseFloat(getComputedStyle(side).marginBottom) + d) + "px", "important"); }
    function later() { setTimeout(align, 60); setTimeout(align, 400); }
    window.addEventListener("load", later); window.addEventListener("resize", later); document.addEventListener("click", function () { setTimeout(align, 120); }); })();</script>';
    fuel_shell_start($on, rates_menu(), 'Customer Rates', '<path d="M3 21V8l9-5 9 5v13"/><path d="M9 21v-6h6v6"/>');
}
/** days from today to a Y-m-d date (negative = past); null when there is none */
function rates_days(?string $d): ?int { if (!$d) return null; $t = strtotime($d); return $t ? (int)floor(($t - strtotime(date('Y-m-d'))) / 86400) : null; }
function rates_who(): string { $u = current_user(); return $u ? (trim((string)($u['DisplayName'] ?? '')) !== '' ? trim((string)$u['DisplayName']) : trim((string)$u['Username'])) : ''; }
/** $1,228.00 -- at least two decimals, up to four; '' for nothing */
function rates_money($v): string { if ($v === null || $v === '') return ''; $n = (float)$v; $x = number_format(abs($n), 4, '.', ','); while (substr($x, -1) === '0' && strlen($x) - strpos($x, '.') - 1 > 2) $x = substr($x, 0, -1); return ($n < 0 ? '-' : '') . '$' . $x; }
/** the date a rate column starts: a year on 1 Jan, a dated column on its date, otherwise its stored effective date (or null) */
function rates_period_start(string $p, array $eff = []): ?string { if (preg_match('/^\d{4}$/', $p)) return $p . '-01-01'; if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $p)) return $p; return $eff[$p] ?? null; }
/** the current column of a schedule: the latest that has started; else the earliest; else (none can be dated) the last */
function rates_current_period(array $ps, array $eff = []): ?string {
    $today = date('Y-m-d'); $cur = null; $best = null; $first = null; $firstSt = null;
    foreach ($ps as $pp) { $st = rates_period_start($pp, $eff); if ($st === null) continue; if ($firstSt === null || $st < $firstSt) { $firstSt = $st; $first = $pp; } if ($st <= $today && ($best === null || $st >= $best)) { $best = $st; $cur = $pp; } }
    return $cur !== null ? $cur : ($first !== null ? $first : ($ps ? end($ps) : null));
}

/** the TMW Bill To IDs of an account: the TMW account code field can hold several, separated by commas (one account for US$ and one for CDN$, say) */
function rates_codes(?string $s): array { $out = []; foreach (preg_split('/[\s,;]+/', (string)$s) ?: [] as $t) { $t = trim($t); if ($t !== '' && !in_array($t, $out, true)) $out[] = $t; } return $out; }
/** "(:p0, :p1)" and its bindings for a list of codes */
function rates_in(array $codes, string $p): array { $ph = []; $b = []; foreach (array_values($codes) as $i => $v) { $ph[] = ':' . $p . $i; $b[':' . $p . $i] = $v; } return ['(' . implode(', ', $ph ?: ["''"]) . ')', $b]; }

/** the contacts of every account as one source (a derived table): owned contacts plus the ones shared in from another account (sql/272).
 *  Columns: ContactID, AccountID (the account it shows on), OwnerID (the account it belongs to), Name, Title, Email, Phone, Mobile, Notes, SortOrder, IsPrimary (for AccountID), IsOwner. Works before sql/272 is run (no shared contacts). */
function rates_contact_src(PDO $pdo): string {
    static $s = null; if ($s !== null) return $s;
    $cols = 'k.Name, k.Title, k.Email, k.Phone, k.Mobile, k.Notes, k.SortOrder';
    $q = "SELECT k.ContactID, k.CustomerID AS AccountID, k.CustomerID AS OwnerID, $cols, k.IsPrimary, 1 AS IsOwner FROM dbo.RateContact k";
    try { if ($pdo->query("SELECT OBJECT_ID('dbo.RateContactLink')")->fetchColumn()) $q .= " UNION ALL SELECT k.ContactID, l.CustomerID, k.CustomerID, $cols, l.IsPrimary, 0 FROM dbo.RateContactLink l JOIN dbo.RateContact k ON k.ContactID = l.ContactID"; } catch (Throwable $e) { }
    return $s = '(' . $q . ')';
}
