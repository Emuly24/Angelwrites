<?php
/**
 * verify.php: confirm a new account's email with the 6-digit code we send (includes/email_codes.php).
 * A new account (email and password) cannot be used until this is done. The account waiting here is
 * kept in the session (set by register.php or login.php), never taken from the address bar, so this
 * page cannot be used to confirm someone else's account.
 */
require_once 'includes/config.php';
require_once 'includes/db.php';
require_once 'includes/auth.php';
require_once 'includes/csrf.php';
require_once 'includes/email_codes.php';
require_once 'includes/twofactor.php';

if (isLoggedIn()) { header('Location: ' . SITE_URL . (isAdmin() ? '/admin/dashboard.php' : '/dashboard.php')); exit; }

$pending = $_SESSION['aw_verify'] ?? null;
if (!$pending || time() - (int)$pending['at'] > 86400) {
    unset($_SESSION['aw_verify']);
    $_SESSION['aw_social_msg'] = 'Please sign in to confirm your email: we will send you a new code.';
    header('Location: ' . SITE_URL . '/login.php?social=link');
    exit;
}
$st = $db->prepare("SELECT id, username, email, role, first_name, last_name, name, is_verified FROM users WHERE id = ?");
$st->execute([(int)$pending['uid']]);
$user = $st->fetch(PDO::FETCH_ASSOC);
if (!$user) { unset($_SESSION['aw_verify']); header('Location: ' . SITE_URL . '/register.php'); exit; }

$error = ''; $notice = (string)($_SESSION['aw_verify_notice'] ?? ''); unset($_SESSION['aw_verify_notice']);

/** Finish: confirmed, signed in, and on to the welcome. */
$finish = function () use ($db, $user, $pending) {
    $db->prepare("UPDATE users SET is_verified = 1 WHERE id = ?")->execute([(int)$user['id']]);
    unset($_SESSION['aw_verify']);
    aw_finish_login($db, $user, !empty($pending['remember']));
    $new = !empty($pending['new']);
    $_SESSION['notification'] = $new ? 'Welcome to AngelWrites, ' . htmlspecialchars((string)$user['first_name']) . '! Your email is confirmed and your account is ready.' : 'Thank you: your email is confirmed.';
    if ($new) { require_once __DIR__ . '/includes/tours.php'; aw_tour_set($db, (int)$user['id'], 'member', 'on', 0); }
    // back to where they were going: only a page on this site (a full SITE_URL address or a /path)
    $back = (string)($pending['back'] ?? '');
    if ($back !== '' && strpos($back, SITE_URL . '/') === 0) $dest = $back;
    elseif ($back !== '' && $back[0] === '/' && strpos($back, '//') !== 0) $dest = SITE_URL . $back;
    else $dest = SITE_URL . ($user['role'] === 'admin' ? '/admin/dashboard.php' : ($new ? '/dashboard.php?welcome=1' : '/dashboard.php'));
    header('Location: ' . $dest);
    exit;
};
if ((int)$user['is_verified'] === 1) $finish();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = 'This page expired. Please try again.';
    } elseif (isset($_POST['resend'])) {
        $r = aw_code_send($db, (int)$user['id'], 'verify', $user['email'], $user['first_name']);
        $r['ok'] ? $notice = $r['message'] : $error = $r['message'];
    } else {
        $r = aw_code_check($db, (int)$user['id'], 'verify', (string)($_POST['code'] ?? ''));
        if ($r['ok']) $finish();
        $error = $r['message'];
    }
}
$token = generate_csrf_token();
$pageTitle = 'Confirm your email';
require_once 'includes/header.php';
?>
<div class="auth-page">
    <div class="container">
        <div class="auth-wrapper">
            <div class="auth-card vf-card">
                <div class="auth-header">
                    <span class="vf-ico" aria-hidden="true"><i class="fas fa-envelope-open-text"></i></span>
                    <h1>Confirm your email</h1>
                    <p>We sent a 6-digit code to <strong><?php echo htmlspecialchars(aw_code_mask($user['email'])); ?></strong>. Enter it below to <?php echo !empty($pending['new']) ? 'finish creating your account' : 'continue'; ?>.</p>
                </div>
                <?php if ($error): ?><div class="alert alert-error" role="alert"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
                <?php if ($notice): ?><div class="alert alert-success" role="status"><?php echo htmlspecialchars($notice); ?></div><?php endif; ?>
                <form method="POST" class="auth-form" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($token); ?>">
                    <div class="form-group">
                        <label for="code">Your code</label>
                        <input type="text" id="code" name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" required autofocus class="vf-code" placeholder="123456" aria-describedby="vfHelp">
                        <small class="field-hint" id="vfHelp">The code works for 15 minutes. Not in your inbox? Look in Junk or Spam, and mark AngelWrites as “Not junk”.</small>
                    </div>
                    <button type="submit" class="btn btn-primary btn-block"><i class="fas fa-check"></i> Confirm</button>
                </form>
                <form method="POST" class="vf-resend">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($token); ?>">
                    <span>No code?</span> <button type="submit" name="resend" value="1" class="btn btn-sm btn-outline">Send a new code</button>
                </form>
                <p class="vf-wrong">Wrong email address? <a href="<?php echo SITE_URL; ?>/contact.php">Tell the team</a> and we will help.</p>
            </div>
        </div>
    </div>
</div>
<style>
.auth-page{padding:40px 0}.auth-wrapper{display:flex;justify-content:center}
.auth-card{max-width:440px;width:100%;background:var(--card-bg);border-radius:18px;padding:32px;box-shadow:var(--shadow-hover);border:1px solid var(--border)}
.auth-header{text-align:center;margin-bottom:20px}.auth-header h1{font-size:1.7rem;margin:8px 0 6px}.auth-header p{color:var(--text-light)}
.vf-ico{display:inline-grid;place-items:center;width:58px;height:58px;border-radius:18px;background:linear-gradient(135deg,#8b4549,#a8676a);color:#fff;font-size:1.4rem}
.form-group{margin-bottom:16px}.form-group label{display:block;font-weight:600;margin-bottom:6px}
.vf-code{width:100%;padding:12px;border:1px solid var(--border);border-radius:12px;font:700 1.8rem/1.2 'Courier New',monospace;letter-spacing:.4em;text-align:center;background:var(--input-bg,#fff);color:var(--text)}
.vf-code:focus{outline:none;border-color:var(--rose);box-shadow:0 0 0 3px rgba(219,161,162,.25)}
.btn-block{width:100%;justify-content:center;padding:12px}
.vf-resend{display:flex;gap:10px;align-items:center;justify-content:center;margin-top:16px;color:var(--text-light)}
.vf-wrong{text-align:center;font-size:.9rem;color:var(--text-light);margin:14px 0 0}.vf-wrong a{color:var(--rose);font-weight:600}
</style>
<?php require_once 'includes/footer.php'; ?>
