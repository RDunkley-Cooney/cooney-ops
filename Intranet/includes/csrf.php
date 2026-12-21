<?php
/**
 * CSRF protection for the whole intranet, in one place. Loaded by functions.php, which every page already requires.
 *
 * What it does
 *  - Every logged-in session gets a random token (csrf_token()).
 *  - Every POST/PUT/PATCH/DELETE must carry that token, either in the X-CSRF-Token header or in a form field named csrf_token. Otherwise the request is refused with 403 and nothing is saved.
 *  - A small script is added to every HTML page automatically. It puts the token on every form that posts and on every fetch()/XMLHttpRequest that is not a GET, so no page needs editing.
 *  - If the browser sends an Origin header, it must be this site.
 * Pages that must accept posts without a login session (login.php, the refresh/warm-up endpoints) already define SKIP_AUTH, which also skips this.
 * define('CSRF_EXEMPT', true) before requiring functions.php opts a page out (nothing uses it today).
 */
function csrf_token(): string {
    ensure_session_started();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function csrf_fail(string $why): void {
    http_response_code(403);
    $msg = 'The page you were on has expired or did not come from this site, so nothing was saved. Reload the page (Ctrl+F5) and try again.';
    $json = (defined('API_ENDPOINT') && API_ENDPOINT) || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') || isset($_SERVER['HTTP_X_CSRF_TOKEN']);
    error_log('CSRF refused (' . $why . ') ' . ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . ($_SERVER['REQUEST_URI'] ?? '') . ' from ' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($json) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => $msg]); }
    else { header('Content-Type: text/plain; charset=utf-8'); echo $msg; }
    exit;
}

function csrf_check(): void {
    $m = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($m, ['GET', 'HEAD', 'OPTIONS'], true)) return;
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && $origin !== 'null') {
        $h = parse_url($origin); $auth = ($h['host'] ?? '') . (isset($h['port']) ? ':' . $h['port'] : '');
        if (strcasecmp($auth, (string)($_SERVER['HTTP_HOST'] ?? '')) !== 0) csrf_fail('origin ' . $origin);
    }
    $sent = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
    ensure_session_started();
    $have = (string)($_SESSION['csrf_token'] ?? '');
    if ($have === '' || $sent === '' || !hash_equals($have, $sent)) csrf_fail($sent === '' ? 'no token' : 'wrong token');
}

// The script added to every HTML page (kept short; plain ES5 so the old terminal-server Chrome runs it).
function csrf_script(): string {
    $t = json_encode(csrf_token());
    return '<script>(function(){var T=' . $t . ';window.CSRF_TOKEN=T;
function same(u){try{return new URL(u,location.href).origin===location.origin}catch(e){return true}}
if(window.fetch){var f=window.fetch;window.fetch=function(i,o){try{var req=(typeof Request!=="undefined"&&i instanceof Request);var m=String((o&&o.method)||(req&&i.method)||"GET").toUpperCase();var u=req?i.url:String(i);
if(m!=="GET"&&m!=="HEAD"&&same(u)){var h=new Headers((o&&o.headers)||(req?i.headers:undefined));h.set("X-CSRF-Token",T);if(req&&!(o&&o.headers)){i=new Request(i,{headers:h})}else{o=Object.assign({},o||{});o.headers=h}}}catch(e){}return f.call(this,i,o)}}
var xo=XMLHttpRequest.prototype.open,xs=XMLHttpRequest.prototype.send;
XMLHttpRequest.prototype.open=function(m,u){this._cm=String(m||"GET").toUpperCase();this._cu=String(u);return xo.apply(this,arguments)};
XMLHttpRequest.prototype.send=function(){try{if(this._cm!=="GET"&&this._cm!=="HEAD"&&same(this._cu))this.setRequestHeader("X-CSRF-Token",T)}catch(e){}return xs.apply(this,arguments)};
function addTo(fm){try{if(String(fm.method).toLowerCase()==="post"&&same(fm.action||location.href)&&!fm.querySelector("input[name=csrf_token]")){var i=document.createElement("input");i.type="hidden";i.name="csrf_token";i.value=T;fm.appendChild(i)}}catch(e){}}
document.addEventListener("submit",function(e){addTo(e.target)},true);
var fs=HTMLFormElement.prototype.submit;HTMLFormElement.prototype.submit=function(){addTo(this);return fs.call(this)};
})();</script>';
}

// Output handler: put csrf_script() just before </head> of the first chunk of an HTML response; leave everything else (JSON, CSV, downloads) untouched.
function csrf_inject(string $buf): string {
    static $done = false;
    if ($done) return $buf;
    $done = true;
    foreach (headers_list() as $h) {
        if (stripos($h, 'Content-Type:') === 0 && stripos($h, 'text/html') === false) return $buf;
        if (stripos($h, 'Content-Disposition:') === 0 && stripos($h, 'attachment') !== false) return $buf;
    }
    $p = stripos($buf, '</head>');
    if ($p === false) return $buf;
    return substr($buf, 0, $p) . csrf_script() . substr($buf, $p);
}

function csrf_boot(): void {
    if (defined('SKIP_AUTH') || defined('CSRF_EXEMPT')) return;
    csrf_check();
    if (PHP_SAPI !== 'cli') ob_start('csrf_inject', 262144);
}
