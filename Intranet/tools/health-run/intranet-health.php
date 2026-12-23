<?php
/**
 * Intranet server health collector.  Install: /usr/local/sbin/intranet-health.php   Run as root from cron (see HEALTH_SETUP.md).
 * Writes /var/lib/intranet-health/status.json, which IT > Data Check > Server Health reads.
 * Read-only: it looks at the server and at the Intranet code, and changes nothing except that one file.
 * Usage: php intranet-health.php [/var/www/intranet] [--print]
 * The checks follow the OWASP Top 10 groupings. That is a guide to good practice, not a certification.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Toronto');
$root = rtrim($argv[1] ?? '/var/www/intranet', '/');
if (isset($argv[1]) && strpos($argv[1], '--') === 0) $root = '/var/www/intranet';
$out = '/var/lib/intranet-health/status.json';
$checks = []; $finds = [];
$ip = preg_match('/^(\d+\.\d+\.\d+\.\d+)/', trim((string)@shell_exec('hostname -I 2>/dev/null')), $mi) ? $mi[1] : '127.0.0.1';   // the site's own address: its virtual host is the one to test

function sh(string $c): string { return trim((string)@shell_exec($c . ' 2>/dev/null')); }
function add(string $grp, string $id, string $title, string $st, string $detail, string $ref = '') {
    global $checks; $checks[] = ['group' => $grp, 'id' => $id, 'title' => $title, 'status' => $st, 'detail' => $detail, 'ref' => $ref];
}
function ago_days(string $file): ?float { $t = @filemtime($file); return $t ? (time() - $t) / 86400 : null; }

/* ---------------------------------------------------------------- Patching */
$G = 'Patching and software';
$inst = sh("apt-get -s dist-upgrade | grep '^Inst'");
$lines = $inst === '' ? [] : explode("\n", $inst);
$sec = array_values(array_filter($lines, function ($l) { return stripos($l, 'security') !== false; }));
$n = count($sec);
add($G, 'sec_updates', 'Security updates waiting', $n === 0 ? 'ok' : ($n >= 5 ? 'bad' : 'warn'),
    $n === 0 ? 'None. (' . count($lines) . ' other updates are waiting.)' : $n . ' waiting: ' . implode(', ', array_map(function ($l) { return preg_replace('/^Inst (\S+).*/', '$1', $l); }, array_slice($sec, 0, 8))) . '. Automatic updates install these overnight; if they stay here for more than a day, check unattended-upgrades.', 'A06 Vulnerable and outdated components');
$d = ago_days('/var/lib/apt/periodic/update-success-stamp');
if ($d === null) $d = ago_days('/var/lib/apt/lists');   // some builds never write the stamp file; the lists folder changes whenever the package list is refreshed
add($G, 'apt_fresh', 'Package list refreshed', $d === null ? 'warn' : ($d > 7 ? 'bad' : ($d > 2 ? 'warn' : 'ok')),
    $d === null ? 'No record that the package list has ever been refreshed automatically.' : 'Last refreshed ' . round($d, 1) . ' days ago.', 'A06');
$uu = sh("dpkg -s unattended-upgrades | grep -c 'Status: install ok installed'") === '1';
$auto = is_file('/etc/apt/apt.conf.d/20auto-upgrades') && preg_match('/Unattended-Upgrade\s+"1"/', (string)@file_get_contents('/etc/apt/apt.conf.d/20auto-upgrades'));
$d2 = ago_days('/var/lib/apt/periodic/unattended-upgrades-stamp');
add($G, 'auto_updates', 'Automatic security updates', (!$uu || !$auto) ? 'bad' : (($d2 !== null && $d2 > 3) ? 'warn' : 'ok'),
    (!$uu ? 'unattended-upgrades is not installed.' : (!$auto ? 'It is installed but switched off.' : 'On. Last run ' . ($d2 === null ? 'time unknown' : round($d2, 1) . ' days ago') . '.')), 'A06');
$rb = is_file('/var/run/reboot-required');
$up = (float)explode(' ', (string)@file_get_contents('/proc/uptime'))[0] / 86400;
add($G, 'reboot', 'Restart needed', $rb ? 'warn' : 'ok', $rb ? 'An installed update needs a restart to take effect (' . str_replace("\n", ', ', trim((string)@file_get_contents('/var/run/reboot-required.pkgs'))) . '). Up ' . round($up) . ' days.' : 'No restart pending. Up ' . round($up) . ' days.', 'A06');
// PHP: upstream security support ends on the dates below; Debian keeps back-porting fixes to its own version until the Debian release ends.
$phpEol = ['8.1' => '2025-12-31', '8.2' => '2026-12-31', '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31'];
$pv = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION; $eol = $phpEol[$pv] ?? null; $dl = $eol ? (int)floor((strtotime($eol) - time()) / 86400) : null;
$debPhp = (bool)preg_match('/deb\d+u/', sh("dpkg-query -W -f='\${Version}' php" . $pv . "-cli"));   // Debian's own build keeps getting Debian security patches after the PHP project stops
$osLeft = null; $osRel = @parse_ini_file('/etc/os-release') ?: []; $osE = ['bullseye' => '2026-08-31', 'bookworm' => '2028-06-30', 'trixie' => '2030-06-30'][$osRel['VERSION_CODENAME'] ?? ''] ?? null; if ($osE) $osLeft = (int)floor((strtotime($osE) - time()) / 86400);
$phpSt = $eol === null ? 'warn' : ($dl < 0 ? 'bad' : ($dl < 90 ? 'warn' : 'ok'));
if ($debPhp && $osLeft !== null && $osLeft > 180 && $phpSt !== 'ok') $phpSt = 'ok';
add($G, 'php', 'PHP version', $phpSt,
    'PHP ' . PHP_VERSION . '. ' . ($eol ? ($dl < 0 ? 'The PHP project stopped security fixes on ' . $eol . '. ' : 'The PHP project supports ' . $pv . ' with security fixes until ' . $eol . ' (' . $dl . ' days). ') : 'Version not recognised. ') . 'Debian keeps patching its own copy until the Debian release below ends, so plan the move to a newer PHP together with the next Debian upgrade.', 'A06');
$osr = @parse_ini_file('/etc/os-release') ?: []; $code = $osr['VERSION_CODENAME'] ?? '';
$osEol = ['bullseye' => '2026-08-31', 'bookworm' => '2028-06-30', 'trixie' => '2030-06-30']; $oe = $osEol[$code] ?? null; $od = $oe ? (int)floor((strtotime($oe) - time()) / 86400) : null;
add($G, 'os', 'Operating system', $oe === null ? 'warn' : ($od < 0 ? 'bad' : ($od < 180 ? 'warn' : 'ok')),
    ($osr['PRETTY_NAME'] ?? 'Unknown') . ($oe ? '. Security support (Debian LTS) lasts until ' . $oe . ' (' . $od . ' days).' : '.'), 'A06');
add($G, 'versions', 'Web server and database software', 'info', sh("apache2 -v | head -1 | sed 's/Server version: //'") . '. ' . sh("mariadbd --version 2>/dev/null | head -1"), '');

/* ---------------------------------------------------------------- Server configuration */
$G = 'Server configuration';
$ufw = sh('/usr/sbin/ufw status 2>&1 | head -1');
add($G, 'firewall', 'Firewall', stripos($ufw, 'active') !== false && stripos($ufw, 'inactive') === false ? 'ok' : 'bad', $ufw !== '' ? $ufw : 'ufw is not installed.', 'A05 Security misconfiguration');
$ports = []; foreach (explode("\n", sh('ss -tlnH')) as $l) { if (preg_match('/\s(\S+):(\d+)\s/', $l . ' ', $m) && !preg_match('/^(127\.|\[?::1)/', $m[1])) $ports[(int)$m[2]] = 1; }
$ports = array_keys($ports); sort($ports); $unexp = array_values(array_diff($ports, [22, 80, 443]));
add($G, 'ports', 'Open network ports', $unexp ? 'bad' : 'ok', $unexp ? 'Unexpected ports listening: ' . implode(', ', $unexp) . '. Expected only 22, 80, 443.' : 'Only ' . implode(', ', $ports) . ' (as expected).', 'A05');
$crt = '/etc/ssl/intranet/server.crt';
if (is_file($crt)) {
    $e = sh('openssl x509 -in ' . escapeshellarg($crt) . ' -noout -enddate'); $t = $e ? strtotime(substr($e, 9)) : 0; $dd = $t ? (int)floor(($t - time()) / 86400) : null;
    add($G, 'cert', 'HTTPS certificate', $dd === null ? 'warn' : ($dd < 14 ? 'bad' : ($dd < 60 ? 'warn' : 'ok')), $dd === null ? 'Could not read the expiry date.' : 'Expires ' . date('M j, Y', $t) . ' (' . $dd . ' days). Renew with make-intranet-cert.sh before then; the terminal server already trusts the CA.', 'A02 Cryptographic failures');
} else add($G, 'cert', 'HTTPS certificate', 'warn', 'No certificate at ' . $crt . '.', 'A02');
$hdr = sh('curl -sk -I --max-time 8 https://' . $ip . '/login.php'); $want = ['X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy', 'Strict-Transport-Security'];
$miss = array_values(array_filter($want, function ($h) use ($hdr) { return stripos($hdr, $h . ':') === false; }));
$csp = stripos($hdr, "\nContent-Security-Policy:") !== false ? 'enforcing' : (stripos($hdr, 'Content-Security-Policy-Report-Only') !== false ? 'report-only' : 'none');
$leak = (stripos($hdr, 'X-Powered-By') !== false) || preg_match('/^Server:\s*Apache\/\d/mi', $hdr);
add($G, 'headers', 'Security headers', $hdr === '' ? 'warn' : ($miss || $leak ? 'bad' : 'ok'), $hdr === '' ? 'Could not fetch the login page to check.' : ($miss ? 'Missing: ' . implode(', ', $miss) . '. ' : 'All present. ') . ($leak ? 'The server still announces its version. ' : '') . 'Content-Security-Policy: ' . $csp . '.', 'A05');
$redir = sh('curl -s -o /dev/null -w "%{http_code} %{redirect_url}" --max-time 8 http://' . $ip . '/login.php');
add($G, 'redirect', 'Plain http sends people to https', preg_match('/^30[12] https:/', $redir) ? 'ok' : 'bad', preg_match('/^30[12] https:/', $redir) ? 'Yes.' : 'No (answered: ' . $redir . ').', 'A02');
$dl = sh('curl -sk -o /dev/null -w "%{http_code}" --max-time 8 https://' . $ip . '/assets/');
add($G, 'listing', 'Folder file lists switched off', in_array($dl, ['403', '404'], true) ? 'ok' : 'bad', 'A request for a folder answered ' . $dl . '.', 'A05');
$cp = '/etc/intranet/config.php'; $perm = is_file($cp) ? (fileperms($cp) & 0777) : null; $strays = sh("find " . escapeshellarg($root . '/config') . " -type f ! -name .htaccess 2>/dev/null | head -5");
add($G, 'config', 'Settings file (database logins)', $perm === null ? 'warn' : ((($perm & 0007) || $strays !== '') ? 'bad' : 'ok'),
    $perm === null ? 'Not at /etc/intranet/config.php: still inside the web folder.' : ('/etc/intranet/config.php is mode ' . decoct($perm) . '. ' . ($strays !== '' ? 'Other files are in the config folder inside the web folder: ' . str_replace("\n", ', ', $strays) : 'No copies in the web folder.')), 'A02 / A05');
$own = (int)sh("find " . escapeshellarg($root) . " -maxdepth 2 -name '*.php' -user www-data | wc -l");
add($G, 'ownership', 'Code owned by the web server account', $own > 0 ? 'info' : 'ok', $own > 0 ? $own . ' page files are owned (and so rewritable) by the web server. Safer: owned by root and read-only to Apache, uploaded by an admin account. A flaw in one page could otherwise change other pages.' : 'Code is not writable by the web server.', 'A05');
$disk = (int)rtrim(sh("df --output=pcent / | tail -1"), '% '); $cores = max(1, (int)sh('nproc')); $load = (float)explode(' ', (string)@file_get_contents('/proc/loadavg'))[0];
add($G, 'disk', 'Disk space', $disk >= 90 ? 'bad' : ($disk >= 80 ? 'warn' : 'ok'), $disk . '% used on /.', '');
add($G, 'load', 'Server load', $load > 2 * $cores ? 'warn' : 'ok', 'Load ' . $load . ' on ' . $cores . ' cores.', '');
$svc = []; foreach (['apache2', 'cron'] as $s) { if (sh('systemctl is-active ' . $s) !== 'active') $svc[] = $s; }
add($G, 'services', 'Services running', $svc ? 'bad' : 'ok', $svc ? 'Not running: ' . implode(', ', $svc) : 'Apache and cron are running.', '');

/* ---------------------------------------------------------------- Activity (last 24 hours, from the Apache error log) */
$G = 'Activity, last 24 hours';
$cnt = ['login' => 0, 'csrf' => 0, 'csp' => 0, 'dberr' => 0, 'fatal' => 0]; $users = [];
foreach (['/var/log/apache2/error.log', '/var/log/apache2/error.log.1'] as $lf) {
    if (!is_file($lf)) continue;
    $fh = @fopen($lf, 'r'); if (!$fh) continue;
    while (($l = fgets($fh)) !== false) {
        if (!preg_match('/^\[([^\]]+)\]/', $l, $m)) continue; $t = strtotime(preg_replace('/\.\d+ /', ' ', $m[1])); if (!$t || $t < time() - 86400) continue;
        if (strpos($l, 'Login failed for') !== false) { $cnt['login']++; if (preg_match('/Login failed for "([^"]*)"/', $l, $u)) $users[strtolower($u[1])] = ($users[strtolower($u[1])] ?? 0) + 1; }
        elseif (strpos($l, 'CSRF refused') !== false) $cnt['csrf']++;
        elseif (strpos($l, 'CSP:') !== false) $cnt['csp']++;
        elseif (strpos($l, '[ref ') !== false) $cnt['dberr']++;
        elseif (stripos($l, 'PHP Fatal') !== false) $cnt['fatal']++;
    }
    fclose($fh);
}
arsort($users); $top = []; foreach (array_slice($users, 0, 3, true) as $k => $v) $top[] = $k . ' (' . $v . ')';
$lock = 0; foreach (@glob(rtrim(sys_get_temp_dir(), '/') . '/intranet-login-throttle/*.json') ?: [] as $f) { $j = json_decode((string)@file_get_contents($f), true); if (is_array($j) && ($j['n'] ?? 0) >= 5 && time() - ($j['last'] ?? 0) < 900) $lock++; }
add($G, 'a_login', 'Failed logins', $cnt['login'] > 100 ? 'bad' : ($cnt['login'] > 20 ? 'warn' : 'ok'), $cnt['login'] . ' failed' . ($top ? '; most: ' . implode(', ', $top) : '') . '. ' . $lock . ' locked out right now (5 failures locks for 15 minutes).', 'A07 Authentication failures');
add($G, 'a_csrf', 'Requests refused by the forgery check', $cnt['csrf'] > 20 ? 'warn' : 'ok', $cnt['csrf'] . '. A few can be an expired session; many from one place is worth a look in the Apache error log (search "CSRF refused").', 'A01 Broken access control');
add($G, 'a_db', 'Database errors shown as a reference', $cnt['dberr'] > 0 ? 'warn' : 'ok', $cnt['dberr'] . ' (search the error log for "[ref " to read them).', 'A09 Logging and monitoring');
add($G, 'a_fatal', 'PHP fatal errors', $cnt['fatal'] > 0 ? 'warn' : 'ok', (string)$cnt['fatal'], 'A09');
add($G, 'a_csp', 'Content-Security-Policy reports', $cnt['csp'] > 0 ? 'info' : 'ok', $cnt['csp'] . ' (the trial policy only reports, it blocks nothing).', 'A05');

/* ---------------------------------------------------------------- Code standards scan of the Intranet itself */
$skipDir = ['includes', 'sql', 'tests', 'deliver', 'assets', 'config', '.git', 'node_modules', 'vendor'];
$pages = []; $allFiles = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) continue; $rel = substr($f->getPathname(), strlen($root) + 1); $allFiles[] = $rel; $top = explode('/', $rel)[0];
    if (substr($rel, -4) === '.php' && !in_array($top, $skipDir, true)) $pages[] = $rel;
}
$recent = function (string $rel) use ($root): bool { return (time() - (int)@filemtime($root . '/' . $rel)) < 7 * 86400; };
function find_add(string $id, string $title, string $sev, string $ref, string $why, array $items) {
    global $finds; $finds[] = ['id' => $id, 'title' => $title, 'status' => $items ? $sev : 'ok', 'ref' => $ref, 'why' => $why, 'count' => count($items), 'items' => array_slice($items, 0, 40)];
}
$lineScan = function (array $files, string $re, ?callable $skip = null) use ($root, $recent): array {
    $hits = [];
    foreach ($files as $rel) {
        $ls = @file($root . '/' . $rel, FILE_IGNORE_NEW_LINES); if (!$ls) continue;
        foreach ($ls as $i => $l) {
            $tl = ltrim($l); if (strpos($tl, '//') === 0 || strpos($tl, '*') === 0 || strpos($tl, '/*') === 0 || strpos($tl, '#') === 0) continue;
            if (preg_match($re, $l) && (!$skip || !$skip($l, $rel))) $hits[] = ['f' => $rel, 'l' => $i + 1, 't' => substr(trim($l), 0, 140), 'new' => $recent($rel)];
        }
    }
    return $hits;
};
// 1. stray / dangerous files in the web folder
$stray = [];
foreach ($allFiles as $rel) { if (preg_match('/(\.(bak|old|orig|save|swp|tmp|zip|tar|gz|7z|env|log)|~)$/i', $rel) || preg_match('#(^|/)(phpinfo|info|test|adminer)\.php$#i', $rel) || preg_match('#(^|/)config[^/]*\.php$#i', $rel) && strpos($rel, 'config/') !== 0 && $rel !== 'config.php') $stray[] = ['f' => $rel, 'l' => 0, 't' => '', 'new' => $recent($rel)]; }
find_add('stray', 'Backup, archive or leftover files inside the web folder', 'bad', 'A05 Security misconfiguration', 'Copies such as .bak or .old can be downloaded and may hold passwords or source code. Remove them or keep them outside the web folder.', $stray);
// 2. folders that should not be served
$probe = []; foreach (['sql' => 'sql', 'tests' => 'tests', 'deliver' => 'deliver'] as $d => $_) {
    $first = sh('find ' . escapeshellarg($root . '/' . $d) . " -type f \\( -name '*.sql' -o -name '*.md' -o -name '*.html' -o -name '*.txt' \\) | head -1"); if ($first === '') continue;
    $url = 'https://' . $ip . '/' . ltrim(substr($first, strlen($root)), '/'); $code = sh('curl -sk -o /dev/null -w "%{http_code}" --max-time 8 ' . escapeshellarg($url));
    if ($code === '200') $probe[] = ['f' => $d . '/', 'l' => 0, 't' => 'a file in this folder can be fetched over the web (' . substr($first, strlen($root) + 1) . ')', 'new' => false];
}
find_add('folders', 'Folders that are not part of the site but can be fetched', 'warn', 'A05', 'The sql, tests and deliver folders are working files. If they can be read over the web they show your table layout and code. Block them in Apache with a Require all denied for each folder.', $probe);
// 3. login enforced on every page
$noLogin = []; $noPerm = [];
foreach ($pages as $rel) {
    $b = basename($rel); if (in_array($rel, ['login.php', 'csp-report.php', 'logout.php'], true) || $b[0] === '_' || stripos($b, 'lib') !== false) continue;
    $s = (string)@file_get_contents($root . '/' . $rel);
    if (!preg_match('/functions\.php|require_login|require_admin/', $s)) $noLogin[] = ['f' => $rel, 'l' => 1, 't' => 'does not load includes/functions.php, so it does not require a login', 'new' => $recent($rel)];
    elseif (!preg_match('/require_page_access|require_admin|require_login_json|require_page_access_json|user_can_access_page|require_login\(/', $s)) $noPerm[] = ['f' => $rel, 'l' => 1, 't' => 'requires a login but never checks page permission', 'new' => $recent($rel)];
}
find_add('nologin', 'Pages that do not require a login', 'bad', 'A01 Broken access control', 'Every page should load includes/functions.php, which sends anyone who is not logged in to the login page.', $noLogin);
find_add('noperm', 'Pages with a login but no permission check', 'warn', 'A01', 'Add require_page_access(...) so only users given that page in Manage Permissions can open it.', $noPerm);
// 4. injection and output escaping
find_add('sqlcat', 'Database query built from request data', 'bad', 'A03 Injection', 'Request values (_GET, _POST, _REQUEST) must be passed as bound parameters (:name), never joined into the SQL text.',
    $lineScan($pages, '/(->(query|exec)\s*\([^;]*\$_(GET|POST|REQUEST)\b|["\'](SELECT|INSERT|UPDATE|DELETE|EXEC)\b[^;]*["\']\s*\.\s*\$_(GET|POST|REQUEST)\b|["\'](SELECT|INSERT|UPDATE|DELETE|EXEC)\b[^"\';]*\$_(GET|POST|REQUEST)\[)/i'));
find_add('xssout', 'Request data written to the page without escaping', 'warn', 'A03 Injection (cross-site scripting)', 'Wrap values in h(...) (or cast to int) before echoing anything that came from the address or a form.',
    $lineScan($pages, '/(echo|print|<\?=)[^;\n]*\$_(GET|POST|REQUEST|COOKIE)\b/', function ($l) { return (bool)preg_match('/\$_(GET|POST|REQUEST)\[[^\]]+\]\s*(\?\?\s*[^)]*)?\)?\s*(===|!==|==|!=)/', $l) || (bool)preg_match('/\b(h|htmlspecialchars|intval|json_encode|urlencode|rawurlencode|number_format|date|strtotime|preg_replace|basename)\s*\(|\(\s*(int|float|bool)\s*\)/', $l); }));
find_add('rawerr', 'Raw error text shown to users', 'warn', 'A09 Logging and monitoring / A05', 'Use safe_err($e) instead of $e->getMessage() when showing an error, so database details are not shown to ordinary users.',
    $lineScan($pages, '/->getMessage\(\)/', function ($l) { return (bool)preg_match('/error_log|strpos|stripos|preg_match|str_contains|=== *[\'"]|in_array/', $l); }));
find_add('jsfree', 'Free text put into a page by JavaScript without escaping', 'warn', 'A03 Injection (cross-site scripting)', 'Names, notes, addresses and similar values must go through esc(...) inside template strings or concatenation used with innerHTML.',
    $lineScan($pages, '/(\$\{\s*[a-z]{1,8}\.(Name|name|Consignee|Shipper|Driver|driver|Notes?|notes?|Comment|comment|Description|description|Address|Street|City|Customer|customer|Location|Message|message|Title|title)\s*\}|\x27\s*\+\s*[a-z]{1,8}\.(Name|Consignee|Shipper|Driver|Notes?|Comment|Description|Address|Street|City|Customer|Location|Message)\s*\+\s*\x27)/', function ($l) { return stripos($l, 'esc') !== false || stripos($l, 'textContent') !== false || stripos($l, 'error_log') !== false || !preg_match('/[<>]/', $l); }));
// 5. dangerous constructs
find_add('danger', 'Risky functions (eval, running commands, unserialize)', 'warn', 'A03 Injection / A08 Integrity failures', 'These let a mistake turn into running code on the server. Avoid them in pages, and review each use.',
    $lineScan($pages, '/(?<![.>\w$])(eval|shell_exec|exec|system|passthru|proc_open|popen|unserialize|assert)\(/', function ($l) { return (bool)preg_match('/->exec\(|->query\(|\$\w+->exec|pdo|stmt|->execute|proc_open\(\s*\[/i', $l); }));
find_add('debug', 'Debug leftovers (phpinfo, var_dump, errors switched on)', 'warn', 'A05', 'phpinfo() and var_dump() leak internals, and display_errors must stay off.',
    $lineScan($pages, '/\b(phpinfo|var_dump)\s*\(|display_errors[\'"]?\s*[,=]\s*[\'"]?(1|on|true)\b/i'));
find_add('extres', 'Scripts or styles loaded from other websites', 'warn', 'A08 Software and data integrity failures', 'Libraries must come from /assets/vendor on this server so nothing off-site can change what runs in a page.',
    $lineScan($pages, '#<(script|link)[^>]*(src|href)=["\']https?://#i'));
find_add('redir', 'Redirect to an address taken from the request', 'warn', 'A01', 'header("Location: ...") with a value from the address lets someone send users to another site. Allow only paths on this site.',
    $lineScan($pages, '/header\s*\(\s*[\'"]Location:[^)]*\$_(GET|POST|REQUEST)/i'));
$upl = []; foreach ($pages as $rel) { $s = (string)@file_get_contents($root . '/' . $rel); if (strpos($s, 'move_uploaded_file') !== false && !preg_match('/finfo_|mime_content_type|getimagesize|in_array\s*\(\s*\$?\w*ext/i', $s)) $upl[] = ['f' => $rel, 'l' => 1, 't' => 'accepts uploads but never checks the file type', 'new' => $recent($rel)]; }
find_add('upload', 'File uploads without a file-type check', 'warn', 'A04 Insecure design / A08', 'Check the real type and size, store uploads outside the web folder, and never keep the user-supplied name.', $upl);

// Items IT has reviewed and accepted: /etc/intranet/health-accepted.txt, one "ruleid:path" per line (for example "noperm:days-off/api.php"). Lines starting with # are notes.
$acc = []; foreach (@file('/etc/intranet/health-accepted.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) { $l = trim($l); if ($l !== '' && $l[0] !== '#') $acc[$l] = 1; }
foreach ($finds as &$fd) {
    $keep = []; $n = 0; foreach ($fd['items'] as $it2) { if (isset($acc[$fd['id'] . ':' . $it2['f']])) { $n++; continue; } $keep[] = $it2; }
    $fd['accepted'] = $n; $fd['items'] = $keep; $fd['count'] = max(0, $fd['count'] - $n);
    if ($fd['count'] === 0) $fd['status'] = 'ok';
}
unset($fd);
$bad = 0; $warn = 0; $ok = 0;
foreach (array_merge($checks, $finds) as $c) { if ($c['status'] === 'bad') $bad++; elseif ($c['status'] === 'warn') $warn++; elseif ($c['status'] === 'ok') $ok++; }
$res = ['generated' => date('c'), 'host' => gethostname(), 'root' => $root, 'pages_scanned' => count($pages), 'counts' => ['bad' => $bad, 'warn' => $warn, 'ok' => $ok], 'checks' => $checks, 'findings' => $finds];
$json = json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
if (in_array('--print', $argv, true)) { echo $json, "\n"; exit(0); }
$dir = dirname($out); if (!is_dir($dir)) { mkdir($dir, 0750, true); }
$tmp = $out . '.tmp'; file_put_contents($tmp, $json); chmod($tmp, 0640); @chgrp($tmp, 'www-data'); rename($tmp, $out); @chgrp($dir, 'www-data'); @chmod($dir, 0750);
echo "ok: $bad red, $warn amber, $ok green -> $out\n";
