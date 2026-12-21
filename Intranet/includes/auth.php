<?php
// Session-based username/password login + page-permission helpers.
//
// This file is required by includes/functions.php itself, so every page that already
// does `require_once .../functions.php` (virtually all of them) gets login enforcement
// for free -- see the block at the top of functions.php for the SKIP_AUTH / API_ENDPOINT
// opt-outs.
//
// Tables used (see sql/25_Create-AccessControl-Tables.sql):
//   AppUsers            -- username + bcrypt password hash
//   AppPages            -- catalog of landing pages + the report pages inside them
//   UserPagePermission  -- presence = RESTRICTED for that user (a block list, not a
//                          grant list); pure per-user rule, nothing global -- see
//                          user_can_access_page()
//   UserPageOrder       -- a user's personal reorder of the cards on one landing page

// How long a login lasts. Each page load pushes it out again, so it only ends after this long with no activity.
// Sessions are kept in their own folder (created by PHP, not shared with the server's 24 minute session clean-up),
// so these values are enforced here and nothing in php.ini or Apache needs to change.
const SESSION_LIFETIME = 43200;   // 12 hours; raise or lower as needed (seconds)

// True when this request came in over HTTPS. The cookie is marked Secure only then, so http logins keep working until everyone is moved to https.
function request_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function ensure_session_started(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'intranet-sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);   // otherwise fall back to the server default
    ini_set('session.gc_maxlifetime', (string)SESSION_LIFETIME);
    ini_set('session.gc_probability', '1'); ini_set('session.gc_divisor', '100');
    session_set_cookie_params(['lifetime' => SESSION_LIFETIME, 'path' => '/', 'secure' => request_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    // slide the cookie: send it again with a fresh expiry on every page load
    if (!headers_sent() && session_id() !== '') {
        setcookie(session_name(), session_id(), ['expires' => time() + SESSION_LIFETIME, 'path' => '/', 'secure' => request_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    }
}

// Returns the logged-in user's row (UserID, Username, DisplayName, IsAdmin, IsActive) or
// null if nobody is logged in, the session user no longer exists, or their account has
// been deactivated. Cached per-request so repeated calls don't re-hit the database.
function current_user(): ?array {
    ensure_session_started();
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    static $cached = null;
    static $checked = false;
    if ($checked) {
        return $cached;
    }
    $checked = true;

    try {
        $stmt = get_pdo()->prepare(
            'SELECT UserID, Username, DisplayName, IsAdmin, IsActive FROM dbo.AppUsers WHERE UserID = :id'
        );
        $stmt->execute([':id' => (int)$_SESSION['user_id']]);
        $row = $stmt->fetch();
        if (!$row || !(int)$row['IsActive']) {
            $cached = null;
            return null;
        }
        $cached = $row;
        return $row;
    } catch (Throwable $e) {
        // If the DB is unreachable we can't confirm the account is still valid --
        // treat as logged out rather than trusting a stale session blindly.
        $cached = null;
        return null;
    }
}

// Verifies username/password against dbo.AppUsers and, on success, starts the session
// and stamps LastLoginDate. Returns true/false; never throws.
function login_user(string $username, string $password): bool {
    ensure_session_started();

    $username = trim($username);
    if ($username === '' || $password === '') {
        return false;
    }
    require_once __DIR__ . '/throttle.php';
    if (login_locked_seconds($username) > 0) {
        return false;
    }

    try {
        $stmt = get_pdo()->prepare(
            'SELECT UserID, PasswordHash, IsActive FROM dbo.AppUsers WHERE Username = :u'
        );
        $stmt->execute([':u' => $username]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        return false;
    }

    if (!$row || !(int)$row['IsActive']) {
        login_throttle_fail($username);
        return false;
    }
    if (!password_verify($password, $row['PasswordHash'])) {
        login_throttle_fail($username);
        return false;
    }
    login_throttle_clear($username);

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$row['UserID'];

    try {
        $stmt = get_pdo_access()->prepare(
            'UPDATE dbo.AppUsers SET LastLoginDate = GETDATE() WHERE UserID = :id'
        );
        $stmt->execute([':id' => (int)$row['UserID']]);
    } catch (Throwable $e) {
        // Non-fatal -- the login itself already succeeded above.
    }

    return true;
}

function logout_user(): void {
    ensure_session_started();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

// Redirects to login.php (preserving the current URL as ?next=) if nobody is logged in.
// Used by every ordinary HTML page via the functions.php hook.
function require_login(): void {
    if (current_user() !== null) {
        theme_start(); // per-user colour theme + picker (includes/theme.php)
        return;
    }
    $next = $_SERVER['REQUEST_URI'] ?? '';
    $loginUrl = rtrim(BASE_URL, '/') . '/login.php';
    if ($next !== '') {
        $loginUrl .= '?next=' . urlencode($next);
    }
    header('Location: ' . $loginUrl);
    exit;
}

// Same check, but for AJAX/JSON endpoints -- a redirect would break the calling JS's
// res.json() parsing, so this returns a plain 401 JSON body instead.
function require_login_json(): void {
    if (current_user() !== null) {
        return;
    }
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Not logged in']);
    exit;
}

// Call after require_login() on any page restricted to admins (e.g. the /admin/ tool).
function require_admin(): void {
    require_login();
    $user = current_user();
    if (!$user || !(int)$user['IsAdmin']) {
        http_response_code(403);
        header('Content-Type: text/plain');
        echo "403 Forbidden -- this page requires an administrator account.";
        exit;
    }
}

// Whether the current user may see the page identified by $pageKey (see
// dbo.AppPages.PageKey).
//
// Plain per-user rule, nothing global about it -- but inverted from a grant list to a
// block list, so setting up a new user doesn't mean checking every single page they're
// allowed to see:
//   - Admins always pass.
//   - A PageKey not in the catalog at all -> allowed (there's no block list to check).
//   - A PageKey IN the catalog -> allowed BY DEFAULT, unless the user has their own
//     UserPagePermission row for it, which now means "restricted for this user", not
//     "granted to this user". No row for anyone else changes this; restricting or
//     un-restricting one user's access never affects any other user.
// Because of this default-open rule, a brand-new non-admin user can see every cataloged
// page until an admin explicitly checks a box for them in Manage Permissions.
function user_can_access_page(string $pageKey): bool {
    $user = current_user();
    if ($user && (int)$user['IsAdmin']) {
        return true;
    }

    try {
        $pdo = get_pdo();

        $stmt = $pdo->prepare('SELECT PageID FROM dbo.AppPages WHERE PageKey = :k AND IsActive = 1');
        $stmt->execute([':k' => $pageKey]);
        $page = $stmt->fetch();
        if (!$page) {
            return true; // uncataloged -- nothing to enforce
        }

        if (!$user) {
            return false;
        }

        // A person who holds roles may open only what their roles' pages include: a page ticked on a role,
        // everything inside a section ticked on a role, and their own role pages (sql/223).
        $allowed = user_role_page_ids();
        if ($allowed !== null) {
            $pid = (int)$page['PageID'];
            $par = $pdo->prepare('SELECT ParentPageID FROM dbo.AppPages WHERE PageID = :p');
            $par->execute([':p' => $pid]);
            $parent = $par->fetchColumn();
            if (!isset($allowed[$pid]) && !($parent !== false && $parent !== null && isset($allowed[(int)$parent]))) return false;
        }

        $stmt = $pdo->prepare('SELECT 1 FROM dbo.UserPagePermission WHERE UserID = :u AND PageID = :p');
        $stmt->execute([':u' => (int)$user['UserID'], ':p' => (int)$page['PageID']]);
        return !$stmt->fetch(); // a row now means "restricted", so its ABSENCE is what allows access
    } catch (Throwable $e) {
        // Don't let a permission-check DB hiccup take down the whole site.
        return true;
    }
}

// Redirects to the home page if the current user can't see $pageKey. Call this near the
// top of a page (after require_login() has already run via the functions.php hook) once
// that page has been added to the catalog and you're ready to start enforcing it.
function require_page_access(string $pageKey): void {
    if (user_can_access_page($pageKey)) {
        notes_button_start($pageKey);
        task_mark_viewed($pageKey);
        page_hit_log($pageKey);
        return;
    }
    header('Location: ' . rtrim(BASE_URL, '/') . '/?denied=' . urlencode($pageKey));
    exit;
}

// ---- Page notes -----------------------------------------------------------------------------
// includes/page-notes.php holds the notes text for each page (see its header for the format).
// notes_load() parses it; the Notes window itself is /notes.php?page=<key>.
// A page that calls require_page_access() gets a Notes button added after its breadcrumb
// automatically (notes_button_start / notes_button_inject), so pages need no edits. A page that
// draws its own Notes button is listed in NOTES_OWN_BUTTON.
const NOTES_OWN_BUTTON = ['utilization-driver'];

function notes_inline(string $s): string {
    $s = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', $s);
}

function notes_load(): array {
    static $notes = null;
    if ($notes !== null) {
        return $notes;
    }
    $notes = [];
    $file = __DIR__ . '/page-notes.php';
    $text = is_file($file) ? (string)(include $file) : '';
    $cur = null; $sec = null; $blk = null;
    $flushBlk = function () use (&$blk, &$sec) {
        if ($blk !== null && $sec !== null) { $sec['blocks'][] = $blk; }
        $blk = null;
    };
    $flushSec = function () use (&$sec, &$cur, &$flushBlk) {
        $flushBlk();
        if ($sec !== null && $cur !== null) { $cur['sections'][] = $sec; }
        $sec = null;
    };
    $flushPage = function () use (&$cur, &$notes, &$flushSec) {
        $flushSec();
        if ($cur !== null) { $notes[$cur['key']] = $cur; }
        $cur = null;
    };
    foreach (preg_split('/\r?\n/', $text) as $line) {
        if (strncmp($line, '=== ', 4) === 0) {
            $flushPage();
            $p = array_map('trim', explode('|', substr($line, 4), 3));
            $cur = ['key' => $p[0], 'title' => $p[1] ?? $p[0], 'sub' => $p[2] ?? '', 'sections' => []];
            continue;
        }
        if ($cur === null) { continue; }
        if (strncmp($line, '## ', 3) === 0) {
            $flushSec();
            $h = substr($line, 3); $tag = '';
            if (($i = strpos($h, ' ~ ')) !== false) { $tag = trim(substr($h, $i + 3)); $h = substr($h, 0, $i); }
            $sec = ['h' => trim($h), 'tag' => $tag, 'blocks' => []];
            continue;
        }
        if ($sec === null) { $sec = ['h' => '', 'tag' => '', 'blocks' => []]; }
        if (trim($line) === '') { $flushBlk(); continue; }
        if (strncmp($line, '> ', 2) === 0) {
            $flushBlk(); $sec['blocks'][] = ['t' => 'note', 'x' => substr($line, 2)]; continue;
        }
        if (strncmp($line, '- ', 2) === 0) {
            if ($blk === null || $blk['t'] !== 'ul') { $flushBlk(); $blk = ['t' => 'ul', 'i' => []]; }
            $blk['i'][] = substr($line, 2); continue;
        }
        if (preg_match('/^\d+\. (.*)$/', $line, $m)) {
            if ($blk === null || $blk['t'] !== 'ol') { $flushBlk(); $blk = ['t' => 'ol', 'i' => []]; }
            $blk['i'][] = $m[1]; continue;
        }
        if (($i = strpos($line, ' :: ')) !== false) {
            if ($blk === null || $blk['t'] !== 'dl') { $flushBlk(); $blk = ['t' => 'dl', 'i' => []]; }
            $blk['i'][] = [substr($line, 0, $i), substr($line, $i + 4)]; continue;
        }
        if ($blk === null || $blk['t'] !== 'p') { $flushBlk(); $blk = ['t' => 'p', 'x' => '']; }
        $blk['x'] .= ($blk['x'] === '' ? '' : ' ') . trim($line);
    }
    $flushPage();
    return $notes;
}

$GLOBALS['__notes_page_key'] = null;
function notes_button_start(string $pageKey): void {
    $GLOBALS['__notes_page_key'] = $pageKey; // the last call is the most specific page
    if (defined('NOTES_VIEWER') || !empty($GLOBALS['__notes_ob'])) {
        return;
    }
    $GLOBALS['__notes_ob'] = true;
    ob_start('notes_button_inject');
}

function notes_button_inject(string $buf): string {
    $key = $GLOBALS['__notes_page_key'] ?? null;
    if ($key === null || in_array($key, NOTES_OWN_BUTTON, true)) {
        return $buf;
    }
    if (!isset(notes_load()[$key])) {
        return $buf;
    }
    $pos = strpos($buf, 'class="breadcrumb"');
    if ($pos === false) {
        return $buf;
    }
    $end = strpos($buf, '</nav>', $pos);
    if ($end === false) {
        return $buf;
    }
    $end += 6;
    $url = htmlspecialchars(rtrim(BASE_URL, '/') . '/notes.php?page=' . rawurlencode($key), ENT_QUOTES, 'UTF-8');
    $btn = '<style>.notes-btn{margin-left:12px;padding:3px 12px;font:inherit;font-size:12.5px;font-weight:600;cursor:pointer;'
         . 'border:1px solid #e8923a;border-radius:4px;background:transparent;color:inherit;vertical-align:middle}'
         . '.notes-btn:hover{background:rgba(232,146,58,.18)}</style>'
         . '<button type="button" class="notes-btn" title="Notes about this page" '
         . 'onclick="window.open(\'' . $url . '\',\'pageNotes\',\'width=980,height=860,resizable=yes,scrollbars=yes\')">Notes</button>';
    return substr($buf, 0, $end) . $btn . substr($buf, $end);
}

// Same check as require_page_access(), but for a JSON POST endpoint backing a page's
// inline editing (e.g. company-xref-save.php) -- a redirect would break the calling JS's
// fetch().json() the same way require_login_json() exists to avoid that for require_login().
// A user restricted from the page itself shouldn't be able to write through its save
// endpoint just because they know the URL.
function require_page_access_json(string $pageKey): void {
    if (user_can_access_page($pageKey)) {
        return;
    }
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not permitted']);
    exit;
}

// Same idea as get_ordered_child_pages(), but for the top-level landing pages
// themselves (ParentPageID IS NULL) -- used by the home page's own card order.
function get_ordered_top_level_pages(): array {
    try {
        $pdo = get_pdo();
        $user = current_user();
        $uid = $user ? (int)$user['UserID'] : 0;

        $stmt = $pdo->prepare(
            'SELECT p.PageID, p.PageKey, p.DisplayName, p.RelativePath, p.SortOrder,
                    COALESCE(o.SortOrder, p.SortOrder) AS EffectiveSortOrder
             FROM dbo.AppPages p
             LEFT JOIN dbo.UserPageOrder o ON o.PageID = p.PageID AND o.UserID = :uid
             WHERE p.ParentPageID IS NULL AND p.IsActive = 1
             ORDER BY EffectiveSortOrder ASC, p.SortOrder ASC'
        );
        $stmt->execute([':uid' => $uid]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

// Returns the child pages of $parentPageKey (e.g. 'fuel'), ordered by the current
// user's personal UserPageOrder when they have one, falling back to AppPages.SortOrder.
// Each row: PageID, PageKey, DisplayName, RelativePath, SortOrder, EffectiveSortOrder.
function get_ordered_child_pages(string $parentPageKey): array {
    try {
        $pdo = get_pdo();

        $stmt = $pdo->prepare('SELECT PageID FROM dbo.AppPages WHERE PageKey = :k');
        $stmt->execute([':k' => $parentPageKey]);
        $parent = $stmt->fetch();
        if (!$parent) {
            return [];
        }
        $parentId = (int)$parent['PageID'];

        $user = current_user();
        $uid = $user ? (int)$user['UserID'] : 0;

        $stmt = $pdo->prepare(
            'SELECT p.PageID, p.PageKey, p.DisplayName, p.RelativePath, p.SortOrder,
                    COALESCE(o.SortOrder, p.SortOrder) AS EffectiveSortOrder
             FROM dbo.AppPages p
             LEFT JOIN dbo.UserPageOrder o ON o.PageID = p.PageID AND o.UserID = :uid
             WHERE p.ParentPageID = :pid AND p.IsActive = 1
             ORDER BY EffectiveSortOrder ASC, p.SortOrder ASC'
        );
        $stmt->execute([':uid' => $uid, ':pid' => $parentId]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}


// ---- My report checklist (sql/129) ----------------------------------------------------------
// dbo.UserReportTask: the reports a user wants to look at Daily / Weekly / Monthly. Opening one of those
// report pages stamps LastViewedOn, and the list shows it ticked until the day / week / month rolls over.
const TASK_FREQS = ['Daily', 'Weekly', 'Monthly'];

// Stamps "viewed now" on the current user's checklist rows for this page. The page keys on the user's list are
// cached in the session for a few minutes, so a user with no checklist costs no database write.
function task_mark_viewed(string $pageKey): void {
    try {
        $user = current_user();
        if (!$user || (defined('API_ENDPOINT') && API_ENDPOINT)) return;
        ensure_session_started();
        $uid = (int)$user['UserID'];
        $c = $_SESSION['task_keys'] ?? null;
        if (!is_array($c) || ($c['u'] ?? 0) !== $uid || (time() - (int)($c['t'] ?? 0)) > 300) {
            $st = get_pdo()->prepare('SELECT DISTINCT PageKey FROM dbo.UserReportTask WHERE UserID = :u');
            $st->execute([':u' => $uid]);
            $c = ['u' => $uid, 't' => time(), 'k' => array_column($st->fetchAll(), 'PageKey')];
            $_SESSION['task_keys'] = $c;
        }
        if (!in_array($pageKey, $c['k'], true)) return;
        $st = get_pdo_access()->prepare('UPDATE dbo.UserReportTask SET LastViewedOn = GETDATE() WHERE UserID = :u AND PageKey = :k');
        $st->execute([':u' => $uid, ':k' => $pageKey]);
    } catch (Throwable $e) {
        // The checklist is a convenience; a missing table or a database hiccup must never break the report itself.
    }
}

// The current user's checklist with each row's Done flag for the current period; [] when there is none (or sql/129 is not run).
// A Weekly row is due on its DueDay (1 = Monday ... 7 = Sunday), a Monthly row on that day of the month (a short month uses its last day);
// the period starts at the most recent such day, so a report viewed since then is Done. Daily reports are weekdays only: the period starts at midnight, and on a Saturday or Sunday it is still Friday's, so nothing shows as due over the weekend.
function task_list(): array {
    $sql = "SELECT t.PageKey, t.Frequency, t.SortOrder, t.DueDay, p.DisplayName, p.RelativePath, pp.DisplayName AS ParentName,
                    CONVERT(varchar(16), t.LastViewedOn, 120) AS LastViewed,
                    CASE WHEN t.LastViewedOn IS NOT NULL AND t.LastViewedOn >= X.PS THEN 1 ELSE 0 END AS Done
             FROM dbo.UserReportTask t
             LEFT JOIN dbo.AppPages p ON p.PageKey = t.PageKey
             LEFT JOIN dbo.AppPages pp ON pp.PageID = p.ParentPageID
             CROSS APPLY (SELECT CASE t.Frequency
                 WHEN 'Daily'  THEN DATEADD(day, -CASE WHEN (DATEPART(weekday, GETDATE()) + @@DATEFIRST - 2) % 7 >= 5 THEN (DATEPART(weekday, GETDATE()) + @@DATEFIRST - 2) % 7 - 4 ELSE 0 END, CAST(GETDATE() AS date))
                 WHEN 'Weekly' THEN DATEADD(day, -(((DATEPART(weekday, GETDATE()) + @@DATEFIRST - 2) % 7 - (ISNULL(t.DueDay, 1) - 1) + 7) % 7), CAST(GETDATE() AS date))
                 ELSE CASE WHEN DAY(GETDATE()) >= CASE WHEN ISNULL(t.DueDay, 1) > DAY(EOMONTH(GETDATE())) THEN DAY(EOMONTH(GETDATE())) ELSE ISNULL(t.DueDay, 1) END
                           THEN DATEFROMPARTS(YEAR(GETDATE()), MONTH(GETDATE()), CASE WHEN ISNULL(t.DueDay, 1) > DAY(EOMONTH(GETDATE())) THEN DAY(EOMONTH(GETDATE())) ELSE ISNULL(t.DueDay, 1) END)
                           ELSE DATEFROMPARTS(YEAR(EOMONTH(GETDATE(), -1)), MONTH(EOMONTH(GETDATE(), -1)), CASE WHEN ISNULL(t.DueDay, 1) > DAY(EOMONTH(GETDATE(), -1)) THEN DAY(EOMONTH(GETDATE(), -1)) ELSE ISNULL(t.DueDay, 1) END) END
                 END AS PS) X
             WHERE t.UserID = :u
             ORDER BY t.Frequency, ISNULL(t.DueDay, 1), t.SortOrder, p.DisplayName";
    try {
        $user = current_user();
        if (!$user) return [];
        $pdo = get_pdo();
        try {
            $st = $pdo->prepare($sql); $st->execute([':u' => (int)$user['UserID']]);
        } catch (Throwable $e) {   // sql/130 (DueDay) not run yet: everything is due Monday / the 1st
            $st = $pdo->prepare(str_replace('t.DueDay', 'CAST(NULL AS int)', $sql)); $st->execute([':u' => (int)$user['UserID']]);
        }
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}


// ---- Page usage (sql/138) -------------------------------------------------------------------------
// dbo.PageHit: one row per page open (user + page key + time). Written from require_page_access(), so every
// cataloged HTML page is counted without editing it. Reloading or reopening the same page within 20 seconds
// counts once, and AJAX / API endpoints and non-GET requests are never counted. A missing table or a database
// hiccup must never break the page, so every failure is swallowed.
function page_hit_log(string $pageKey): void {
    try {
        $user = current_user();
        if (!$user || (defined('API_ENDPOINT') && API_ENDPOINT)) return;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || (($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document') !== 'document' && isset($_SERVER['HTTP_SEC_FETCH_DEST']))) return;
        ensure_session_started();
        $last = $_SESSION['hit_last'] ?? [];
        if (!is_array($last)) $last = [];
        $now = time();
        if (isset($last[$pageKey]) && ($now - (int)$last[$pageKey]) < 20) return;
        $last[$pageKey] = $now;
        if (count($last) > 60) $last = array_slice($last, -40, null, true);
        $_SESSION['hit_last'] = $last;
        $st = get_pdo_access()->prepare('INSERT INTO dbo.PageHit (UserID, PageKey) VALUES (:u, :k)');
        $st->execute([':u' => (int)$user['UserID'], ':k' => substr($pageKey, 0, 100)]);
    } catch (Throwable $e) {
        // usage tracking is a convenience only
    }
}

// Link for an AppPages.RelativePath (stored sometimes without the .php or the closing slash).
function page_href(string $rel): string {
    $fs = realpath(__DIR__ . '/..') . $rel;
    if (preg_match('/\.\w+$/', $rel) || substr($rel, -1) === '/') return BASE_URL . $rel;
    if (is_file($fs . '.php')) return BASE_URL . $rel . '.php';
    if (is_dir($fs)) return BASE_URL . $rel . '/';
    return BASE_URL . $rel;
}

// The current user's most-opened report pages over the last $days days (landing pages that only list other pages are left
// out), limited to pages they can still open. Each row: PageKey, DisplayName, RelativePath, ParentName, Hits, LastHit.
function my_top_pages(int $limit = 8, int $days = 90): array {
    try {
        $user = current_user();
        if (!$user) return [];
        $st = get_pdo()->prepare("SELECT TOP 80 p.PageKey, p.DisplayName, p.RelativePath, pp.DisplayName AS ParentName, COUNT(*) AS Hits, CONVERT(varchar(19), MAX(h.HitOn), 120) AS LastHit
            FROM dbo.PageHit h
            JOIN dbo.AppPages p ON p.PageKey = h.PageKey AND p.IsActive = 1 AND p.RelativePath IS NOT NULL
            LEFT JOIN dbo.AppPages pp ON pp.PageID = p.ParentPageID
            WHERE h.UserID = :u AND h.HitOn >= DATEADD(DAY, -:d, GETDATE())
              AND NOT EXISTS (SELECT 1 FROM dbo.AppPages c WHERE c.ParentPageID = p.PageID AND c.IsActive = 1)
            GROUP BY p.PageKey, p.DisplayName, p.RelativePath, pp.DisplayName
            ORDER BY COUNT(*) DESC, MAX(h.HitOn) DESC");
        $st->execute([':u' => (int)$user['UserID'], ':d' => max(1, $days)]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            if (!user_can_access_page($r['PageKey'])) continue;
            $out[] = $r;
            if (count($out) >= $limit) break;
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

require_once __DIR__ . '/theme.php';

// ---- Roles (sql/223) --------------------------------------------------------------------
// A role is a Home card that opens a page of cards picked by an admin (Admin > Manage roles).
// Users hold any number of roles (Manage users). Roles only decide which role cards a person
// sees; the per-user blocks in Manage permissions still decide what they can open.

// The active roles the current user holds, in order (admins see every active role). [] if the tables are not installed.
function user_roles(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    try {
        $user = current_user();
        if (!$user) return $cache;
        if ((int)$user['IsAdmin']) {
            $st = get_pdo()->query('SELECT RoleID, RoleKey, DisplayName, Description, SortOrder, ShowCalendar FROM dbo.AppRole WHERE IsActive = 1 ORDER BY SortOrder, DisplayName');
        } else {
            $st = get_pdo()->prepare('SELECT r.RoleID, r.RoleKey, r.DisplayName, r.Description, r.SortOrder, r.ShowCalendar FROM dbo.AppRole r
                JOIN dbo.UserRole ur ON ur.RoleID = r.RoleID AND ur.UserID = :u WHERE r.IsActive = 1 ORDER BY r.SortOrder, r.DisplayName');
            $st->execute([':u' => (int)$user['UserID']]);
        }
        $cache = $st->fetchAll();
    } catch (Throwable $e) { $cache = []; }
    return $cache;
}

// For a non-admin who holds at least one role: the set of PageIDs their roles allow (as keys), else null (no restriction).
function user_role_page_ids(): ?array {
    static $set = false;
    if ($set !== false) return $set;
    $set = null;
    try {
        $user = current_user();
        if (!$user || (int)$user['IsAdmin']) return $set;
        $roles = user_roles();
        if (!$roles) return $set;
        $ids = array_map(function ($r) { return (int)$r['RoleID']; }, $roles);
        $st = get_pdo()->query('SELECT PageID FROM dbo.AppRolePage WHERE RoleID IN (' . implode(',', $ids) . ')');
        $out = [];
        foreach ($st->fetchAll() as $r) $out[(int)$r['PageID']] = true;
        $keys = array_map(function ($r) { return get_pdo()->quote('role-' . $r['RoleKey']); }, $roles);
        $st = get_pdo()->query('SELECT PageID FROM dbo.AppPages WHERE PageKey IN (' . implode(',', $keys) . ')');
        foreach ($st->fetchAll() as $r) $out[(int)$r['PageID']] = true;
        $set = $out;
    } catch (Throwable $e) { $set = null; }
    return $set;
}

// The driver days-off calendar: anyone who can open Payroll, plus anyone holding a role with "Show the days-off calendar" ticked (Manage roles).
function user_can_see_calendar(): bool {
    if (user_can_access_page('payroll')) return true;
    foreach (user_roles() as $r) { if (!empty($r['ShowCalendar'])) return true; }
    return false;
}
