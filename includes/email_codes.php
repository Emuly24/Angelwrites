<?php
/**
 * Email codes: one safe way to prove someone owns an email address, for
 *   verify        confirming a new account's email before it can be used
 *   reset         resetting a forgotten password
 *   email_change  moving an account to a new email (the code goes to the NEW address)
 *   password      changing the password while signed in
 *
 * Safeguards:
 *  - 6 random digits; only a keyed hash is stored (a database copy does not reveal live codes)
 *  - expires after 15 minutes; one live code per account and purpose (a new one replaces the old)
 *  - 5 wrong tries end the code; a used code cannot be used again
 *  - sending is limited: one code a minute and 6 an hour per account and purpose
 * Every function returns a value and logs on failure; nothing throws.
 */
require_once __DIR__ . '/mail_helper.php';

const AW_CODE_TTL = 900;        // 15 minutes
const AW_CODE_TRIES = 5;
const AW_CODE_GAP = 60;         // seconds between two sends
const AW_CODE_PER_HOUR = 6;
const AW_CODE_PURPOSES = [
    'verify'       => ['Confirm your email', 'to confirm your email address and finish creating your account'],
    'reset'        => ['Reset your password', 'to reset your password'],
    'email_change' => ['Confirm your new email', 'to move your AngelWrites account to this email address'],
    'password'     => ['Confirm your password change', 'to change your password'],
];

function aw_codes_table(PDO $db) {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS email_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, purpose TEXT NOT NULL,
                   code_hash TEXT NOT NULL, target TEXT, attempts INTEGER NOT NULL DEFAULT 0, expires_at INTEGER NOT NULL,
                   used_at INTEGER, created_at INTEGER NOT NULL)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_email_codes ON email_codes (user_id, purpose, id)");
        return $ok = true;
    } catch (Throwable $e) { error_log('email codes table: ' . $e->getMessage()); return $ok = false; }
}

/** The key that makes stored hashes useless without the server (APP_KEY in .env, else a key file in data/). */
function aw_codes_key() {
    static $k = null;
    if ($k !== null) return $k;
    $env = function_exists('aw_env') ? trim((string)aw_env('APP_KEY')) : '';
    if ($env !== '') return $k = hash('sha256', 'aw-codes|' . $env, true);
    $file = dirname(__DIR__) . '/data/codes.key';
    if (!is_file($file)) {
        if (!is_dir(dirname($file))) @mkdir(dirname($file), 0775, true);
        @file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX);
        @chmod($file, 0600);
    }
    $raw = trim((string)@file_get_contents($file));
    return $k = hash('sha256', 'aw-codes|' . ($raw !== '' ? $raw : (defined('SITE_URL') ? SITE_URL : 'angelwrites')), true);
}

function aw_code_hash($uid, $purpose, $code) {
    return hash_hmac('sha256', (int)$uid . '|' . $purpose . '|' . $code, aw_codes_key());
}

/**
 * Make and email a code. $to: where it goes (the account's email, or the new one for email_change).
 * Returns ['ok' => bool, 'message' => text]. The message never says whether an account exists.
 */
function aw_code_send(PDO $db, $uid, $purpose, $to, $name = '', $target = null) {
    if (!isset(AW_CODE_PURPOSES[$purpose]) || !aw_codes_table($db)) return ['ok' => false, 'message' => 'Codes cannot be sent just now. Please try again later.'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'message' => 'That email address does not look right.'];
    $now = time();
    try {
        $st = $db->prepare("SELECT MAX(created_at) last, SUM(created_at > ?) hour FROM email_codes WHERE user_id = ? AND purpose = ?");
        $st->execute([$now - 3600, (int)$uid, $purpose]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($r['last'] ?? 0) > $now - AW_CODE_GAP) return ['ok' => false, 'message' => 'A code was sent less than a minute ago. Please check your inbox (and Junk), or wait a moment before asking again.', 'wait' => true];
        if ((int)($r['hour'] ?? 0) >= AW_CODE_PER_HOUR) return ['ok' => false, 'message' => 'Several codes were sent in the last hour. Please wait a while before asking again.', 'wait' => true];
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // one live code: older ones stop working
        $db->prepare("UPDATE email_codes SET used_at = ? WHERE user_id = ? AND purpose = ? AND used_at IS NULL")->execute([$now, (int)$uid, $purpose]);
        $db->prepare("INSERT INTO email_codes (user_id, purpose, code_hash, target, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?)")
           ->execute([(int)$uid, $purpose, aw_code_hash($uid, $purpose, $code), $target, $now + AW_CODE_TTL, $now]);
        [$title, $why] = AW_CODE_PURPOSES[$purpose];
        $hello = trim((string)$name) !== '' ? 'Hello ' . trim((string)$name) . ',' : 'Hello,';
        $html = '<p>' . htmlspecialchars($hello) . '</p><p>Here is your code ' . htmlspecialchars($why) . ':</p>'
              . '<p style="font:700 34px/1.2 \'Courier New\',monospace;letter-spacing:8px;color:#9C5457;background:#F6E7E6;border-radius:12px;padding:14px 18px;text-align:center;margin:18px 0;">' . $code . '</p>'
              . '<p>It works for 15 minutes. Never share it: the AngelWrites team will never ask you for it.</p>'
              . '<p style="color:#6B5A5A;font-size:14px;">If you did not ask for this, you can ignore this email; nothing changes without the code.'
              . ($purpose === 'reset' || $purpose === 'password' ? ' If you keep getting these emails, please tell us through the Contact page.' : '') . '</p>';
        $ok = sendEmail($to, $title . ' · ' . $code . ' is your AngelWrites code', $html, 'angelwrites@zohomail.com', 'AngelWrites', true);
        if (!$ok) { error_log('aw_code_send: email to user ' . (int)$uid . ' failed'); return ['ok' => false, 'message' => 'The email could not be sent just now. Please try again in a few minutes.']; }
        return ['ok' => true, 'message' => 'We sent a 6-digit code to ' . aw_code_mask($to) . '. It works for 15 minutes. Please check your Junk or Spam folder too.'];
    } catch (Throwable $e) { error_log('aw_code_send: ' . $e->getMessage()); return ['ok' => false, 'message' => 'The code could not be sent. Please try again.']; }
}

/**
 * Check a code. Returns ['ok' => true, 'target' => ...] once (the code is then used up),
 * or ['ok' => false, 'message' => text].
 */
function aw_code_check(PDO $db, $uid, $purpose, $code) {
    if (!aw_codes_table($db)) return ['ok' => false, 'message' => 'Codes cannot be checked just now. Please try again later.'];
    $code = preg_replace('/\D/', '', (string)$code);
    if (strlen($code) !== 6) return ['ok' => false, 'message' => 'Please enter the 6 digits from the email.'];
    $now = time();
    try {
        $st = $db->prepare("SELECT * FROM email_codes WHERE user_id = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1");
        $st->execute([(int)$uid, $purpose]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['ok' => false, 'message' => 'That code is not valid any more. Please ask for a new one.'];
        if ((int)$row['expires_at'] < $now) { $db->prepare("UPDATE email_codes SET used_at = ? WHERE id = ?")->execute([$now, $row['id']]); return ['ok' => false, 'message' => 'That code has expired. Please ask for a new one.']; }
        if (!hash_equals((string)$row['code_hash'], aw_code_hash($uid, $purpose, $code))) {
            $tries = (int)$row['attempts'] + 1;
            $db->prepare("UPDATE email_codes SET attempts = ?, used_at = CASE WHEN ? >= ? THEN ? ELSE used_at END WHERE id = ?")->execute([$tries, $tries, AW_CODE_TRIES, $now, $row['id']]);
            return ['ok' => false, 'message' => $tries >= AW_CODE_TRIES ? 'That was the last try for this code. Please ask for a new one.' : 'That code is not right. ' . (AW_CODE_TRIES - $tries) . ' ' . (AW_CODE_TRIES - $tries === 1 ? 'try' : 'tries') . ' left.'];
        }
        $upd = $db->prepare("UPDATE email_codes SET used_at = ? WHERE id = ? AND used_at IS NULL");
        $upd->execute([$now, $row['id']]);
        if ($upd->rowCount() !== 1) return ['ok' => false, 'message' => 'That code was already used. Please ask for a new one.'];
        return ['ok' => true, 'target' => $row['target']];
    } catch (Throwable $e) { error_log('aw_code_check: ' . $e->getMessage()); return ['ok' => false, 'message' => 'The code could not be checked. Please try again.']; }
}

/** j•••@gmail.com */
function aw_code_mask($email) {
    $email = (string)$email; $at = strpos($email, '@');
    if ($at === false) return 'your email';
    return mb_substr($email, 0, 1) . str_repeat('•', max(2, min(6, $at - 1))) . substr($email, $at);
}

/** Sign out everywhere else: remembered devices go; this browser gets a fresh session. */
function aw_signout_elsewhere(PDO $db, $uid) {
    try { $db->prepare("DELETE FROM remember_tokens WHERE user_id = ?")->execute([(int)$uid]); } catch (Throwable $e) { /* table may not exist yet */ }
    try { $db->prepare("UPDATE users SET session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")->execute([(int)$uid]); } catch (Throwable $e) { /* column added by aw_session_guard */ }
}
