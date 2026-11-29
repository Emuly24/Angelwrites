<?php
/**
 * Site-wide protections, loaded first by includes/config.php on every request.
 *
 *  1. Session cookie: HttpOnly (scripts cannot read it), Secure (HTTPS only), SameSite=Lax (not sent
 *     with forms posted from other websites), strict mode (an attacker cannot plant a session id).
 *  2. Security headers: no framing by other sites (clickjacking), no MIME sniffing, HTTPS only (HSTS),
 *     a strict referrer policy, camera/microphone only for this site, no plugins, no <base> tricks.
 *  3. Forms posted from another website are refused, on every page (cross-site request forgery),
 *     using the browser's own Sec-Fetch-Site and Origin headers. Pages also check their own tokens.
 * Nothing here throws.
 */

if (PHP_SAPI !== 'cli') {
    // 1. session cookie (before any session_start)
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        $aw_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.cookie_samesite', 'Lax');
        if ($aw_https) @ini_set('session.cookie_secure', '1');
    }

    // 2. headers
    if (!headers_sent()) {
        @header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(self), microphone=(self), geolocation=(), payment=(), usb=(), interest-cohort=()');
        header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
        if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    // 3. forms from other websites
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !aw_same_site_request()) {
        error_log('cross-site POST refused: ' . ($_SERVER['REQUEST_URI'] ?? '') . ' from ' . ($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '?')));
        http_response_code(403);
        $json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false || !empty($_SERVER['HTTP_X_REQUESTED_WITH']);
        if ($json) { header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'This request came from another website, so it was refused.']); }
        else { header('Content-Type: text/html; charset=utf-8'); echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Refused</title><p style="font-family:system-ui;max-width:520px;margin:15vh auto;padding:0 16px;line-height:1.6">This form was sent from another website, so nothing was changed. If you were using AngelWrites, please go back, reload the page and try again.</p>'; }
        exit;
    }
}

/**
 * Is this POST from one of our own pages? Browsers say so with Sec-Fetch-Site and Origin.
 * Requests without either (mail servers' one-click unsubscribe, the cron timer, old browsers) pass:
 * those cannot carry a member's cookies from another site anyway.
 */
function aw_same_site_request() {
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($script, ['social_login.php', 'unsubscribe.php'], true)) return true; // sign-in providers; mail apps' one-click unsubscribe
    $fetch = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($fetch === 'cross-site') return false;
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && $origin !== 'null') {
        $host = strtolower((string)parse_url($origin, PHP_URL_HOST));
        // this request's host and the site's own address (SITE_URL is defined after this file loads)
        $site = defined('SITE_URL') ? SITE_URL : ((function_exists('aw_env') ? (string)aw_env('SITE_URL') : '') ?: 'https://angelwrites.gt.tc');
        $mine = array_filter([strtolower((string)($_SERVER['HTTP_HOST'] ?? '')), strtolower((string)parse_url($site, PHP_URL_HOST))]);
        $mine = array_map(function ($h) { return preg_replace('/:\d+$/', '', $h); }, $mine);
        if ($host !== '' && !in_array($host, $mine, true)) return false;
    }
    return true;
}

/**
 * A simple limit: at most $limit calls in $window seconds for $key (per connection unless the key
 * says otherwise). Returns false when over the limit. Stored in data/ratelimit (aw_ratelimit_file).
 */
function aw_rate_ok($key, $limit, $window) {
    try {
        $file = function_exists('aw_ratelimit_file') ? aw_ratelimit_file('rl_' . $key) : sys_get_temp_dir() . '/aw_rl_' . md5($key);
        $now = time();
        $fh = @fopen($file, 'c+');
        if (!$fh) return true;
        flock($fh, LOCK_EX);
        $hits = array_filter(array_map('intval', explode(',', (string)stream_get_contents($fh))), function ($t) use ($now, $window) { return $t > $now - $window; });
        $ok = count($hits) < $limit;
        if ($ok) $hits[] = $now;
        ftruncate($fh, 0); rewind($fh); fwrite($fh, implode(',', $hits));
        flock($fh, LOCK_UN); fclose($fh);
        return $ok;
    } catch (Throwable $e) { error_log('aw_rate_ok: ' . $e->getMessage()); return true; }
}

/** How many calls aw_rate_ok() recorded for $key in the last $window seconds (without adding one). */
function aw_rate_count($key, $window) {
    $file = function_exists('aw_ratelimit_file') ? aw_ratelimit_file('rl_' . $key) : sys_get_temp_dir() . '/aw_rl_' . md5($key);
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') return 0;
    $now = time();
    return count(array_filter(array_map('intval', explode(',', $raw)), function ($t) use ($now, $window) { return $t > $now - $window; }));
}
