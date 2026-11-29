<?php
/**
 * Authentication & Authorization Functions
 */

// Q48: a block here checked for (and created) tmp/sessions/ on every request, although the line that
// would have used it (session_save_path) was commented out. Removed; PHP's own session path is used.

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// F101: "Remember me" wrote a token and cookie at login but nothing ever read them, so members
// were logged out when the session expired (about 24 h). A visitor with no session but a valid,
// unexpired remember_token cookie for a verified account is logged back in here. Pages that load
// auth.php without db.php (logout.php) skip this.
if (!isset($_SESSION['user_id']) && !empty($_COOKIE['remember_token']) && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
    try {
        // tokens are stored as SHA-256 hashes (a database copy cannot be used to sign in); a token saved
        // before that change is still accepted once and converted
        $aw_raw = (string)$_COOKIE['remember_token'];
        $aw_rm = $GLOBALS['db']->prepare("SELECT t.id AS tid, t.token AS tok, u.id, u.username, u.name, u.first_name, u.last_name, u.role, u.is_verified
                                          FROM remember_tokens t JOIN users u ON u.id = t.user_id
                                          WHERE t.token IN (?, ?) AND t.expires_at > ?");
        $aw_rm->execute([hash('sha256', $aw_raw), $aw_raw, date('Y-m-d H:i:s')]);
        $aw_ru = $aw_rm->fetch(PDO::FETCH_ASSOC);
        $aw_rm->closeCursor();
        if ($aw_ru && $aw_ru['tok'] === $aw_raw && strlen($aw_raw) === 64) {
            try { $GLOBALS['db']->prepare("UPDATE remember_tokens SET token = ? WHERE id = ?")->execute([hash('sha256', $aw_raw), (int)$aw_ru['tid']]); } catch (Throwable $e) {}
        }
        // AV1: admins are not required to verify their email (same rule as login.php)
        // K5: staff with two-step sign-in must sign in fully; a remembered cookie never skips the code
        $aw_needs_code = false;
        if ($aw_ru) { // anyone with two-step sign-in on (staff and volunteers)
            try { $aw_tf = $GLOBALS['db']->prepare("SELECT 1 FROM staff_2fa WHERE user_id = ? AND enabled_at IS NOT NULL"); $aw_tf->execute([$aw_ru['id']]); $aw_needs_code = (bool)$aw_tf->fetchColumn(); }
            catch (Throwable $e) { /* no 2FA table yet */ }
        }
        if ($aw_ru && !$aw_needs_code && ((int)$aw_ru['is_verified'] === 1 || $aw_ru['role'] === 'admin')) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $aw_ru['id'];
            $_SESSION['username'] = $aw_ru['username'];
            $_SESSION['name'] = awDisplayName($aw_ru); // F100
            $_SESSION['role'] = $aw_ru['role'];
            $_SESSION['aw_sv'] = aw_session_version($GLOBALS['db'], (int)$aw_ru['id']);
        }
    } catch (Throwable $e) {
        error_log('remember-me login: ' . $e->getMessage());
    }
}

/**
 * "Sign out everywhere": each account has a session version, raised when its password changes or is
 * reset (includes/email_codes.php aw_signout_elsewhere). A session started under an older version
 * is ended on its next page view. One small query per page for signed-in members.
 */
function aw_session_version(PDO $db, $uid) {
    static $col = null;
    try {
        if ($col === null) {
            $cols = array_column($db->query("PRAGMA table_info(users)")->fetchAll(PDO::FETCH_ASSOC), 'name');
            if (!in_array('session_version', $cols, true)) $db->exec("ALTER TABLE users ADD COLUMN session_version INTEGER NOT NULL DEFAULT 0");
            $col = true;
        }
        $st = $db->prepare("SELECT COALESCE(session_version, 0) FROM users WHERE id = ?");
        $st->execute([(int)$uid]);
        $v = $st->fetchColumn();
        return $v === false ? -1 : (int)$v; // -1: the account no longer exists
    } catch (Throwable $e) { error_log('session version: ' . $e->getMessage()); return 0; }
}
if (isset($_SESSION['user_id']) && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
    $aw_sv_now = aw_session_version($GLOBALS['db'], (int)$_SESSION['user_id']);
    if (!isset($_SESSION['aw_sv'])) {
        $_SESSION['aw_sv'] = $aw_sv_now; // a session from before this check: adopt the current version
    } elseif ($aw_sv_now === -1 || (int)$_SESSION['aw_sv'] !== $aw_sv_now) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['aw_social_msg'] = 'You were signed out because your password was changed. Please sign in again.';
    }
}

/**
 * Check if a user is logged in
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

/**
 * Check if the logged-in user is an admin
 */
function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

/**
 * Redirect to login if not logged in
 */
function redirectIfNotLoggedIn() {
    if (!isLoggedIn()) {
        // F103: pass the page the visitor asked for, so login.php returns them there (only for
        // GET; a POST cannot be replayed after login).
        $back = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' ? ($_SERVER['REQUEST_URI'] ?? '') : '';
        header('Location: ' . SITE_URL . '/login.php' . ($back !== '' ? '?redirect=' . urlencode($back) : ''));
        exit;
    }
}

/**
 * Redirect to dashboard if user is not an admin
 */
function redirectIfNotAdmin() {
    redirectIfNotLoggedIn();
    if (!isAdmin()) {
        header('Location: ' . SITE_URL . '/index.php');
        exit;
    }
    aw_staff_request_guard(); // K3: CSRF on every admin POST, no cross-site acting GETs (includes/roles.php)
}

/**
 * Get the current user's ID (returns 0 if not logged in)
 */
function getUserId() {
    return $_SESSION['user_id'] ?? 0;
}

/**
 * Get the current user's name (returns 'Guest' if not logged in)
 */
/**
 * F100: a member's display name. Self-registered members have first/last name and username but
 * a NULL name column (the greeting printed "Deprecated: htmlspecialchars()…" instead of a name).
 * Decision D-M1: work it out when shown; no data change.
 */
function awDisplayName($u) {
    $u = (array)$u;
    $name = trim((string)($u['name'] ?? ''));
    if ($name === '') $name = trim(trim((string)($u['first_name'] ?? '')) . ' ' . trim((string)($u['last_name'] ?? '')));
    if ($name === '') $name = trim((string)($u['username'] ?? ''));
    return $name !== '' ? $name : 'Friend';
}

function getUserName() {
    return $_SESSION['name'] ?? 'Guest';
}

/**
 * Get the current user's role (returns 'guest' if not logged in)
 */
function getUserRole() {
    return $_SESSION['role'] ?? 'guest';
}

// K1: roles, capabilities, the staff request guard and the audit log
require_once __DIR__ . '/roles.php';
