<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

/*
 * One sign-in page for the web:
 *  - Email      -> password (and 2-step code if on)  -> Owner panel (admins)
 *  - Mobile no. -> OTP                               -> Trainer dashboard (/trainer/)
 */

if (admin()) {
    redirect('index.php');
}
$error = null;
$info = null;
$needTotp = !empty($_SESSION['pending_admin']);
$step = $needTotp ? 'totp' : (string) ($_SESSION['login_step'] ?? 'id');

function login_reset(): void
{
    unset($_SESSION['login_step'], $_SESSION['login_email'], $_SESSION['login_phone'], $_SESSION['pending_admin']);
}

function trainer_for_phone(string $phone): ?array
{
    return DB::one(
        "SELECT u.id user_id, t.id trainer_id FROM users u JOIN trainers t ON t.user_id = u.id
         WHERE u.phone = ? AND u.status = 'active' AND t.deleted_at IS NULL LIMIT 1",
        [$phone]
    );
}

if (isset($_GET['change'])) {
    login_reset();
    redirect('login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!RateLimiter::hit('admin-login:' . client_ip(), 20, 900)) {
        $error = 'Too many attempts from this network. Try again in 15 minutes.';
    } elseif ($needTotp) {
        $a = DB::one('SELECT * FROM admins WHERE id = ?', [$_SESSION['pending_admin']]);
        $secret = secret_decrypt($a['totp_secret'] ?? null);
        if ($a && $secret && totp_verify($secret, preg_replace('/\D/', '', (string) ($_POST['code'] ?? '')))) {
            login_reset();
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int) $a['id'];
            $_SESSION['last_seen'] = time();
            DB::update('admins', ['last_login_at' => now(), 'failed_login_count' => 0], 'id = :id', ['id' => $a['id']]);
            activity('admin', (int) $a['id'], 'login');
            redirect('index.php');
        }
        $error = 'Incorrect code. Try again.';
    } elseif ($step === 'id') {
        // Step 1: email or mobile number
        $id = trim((string) ($_POST['identifier'] ?? ''));
        if (str_contains($id, '@')) {
            $_SESSION['login_email'] = strtolower($id);
            $_SESSION['login_step'] = 'password';
            redirect('login.php');
        }
        $phone = normalize_phone($id);
        if (!$phone) {
            $error = 'Enter your email, or your 10-digit mobile number.';
        } else {
            try {
                // The same message is shown either way, so the page does not tell who has an account.
                if (trainer_for_phone($phone)) {
                    OtpService::send($phone, 'login');
                }
                $_SESSION['login_phone'] = $phone;
                $_SESSION['login_step'] = 'otp';
                flash('If this number has a FitSmart trainer account, an OTP has been sent to it.');
                redirect('login.php');
            } catch (ApiException $e) {
                $error = $e->getMessage();
            }
        }
    } elseif ($step === 'password') {
        $email = (string) ($_SESSION['login_email'] ?? '');
        $a = DB::one("SELECT * FROM admins WHERE email = ? AND status = 'active'", [$email]);
        if ($a && $a['locked_until'] && strtotime($a['locked_until']) > time()) {
            $error = 'Account locked after too many attempts. Try again after ' . date('h:i A', strtotime($a['locked_until'])) . '.';
        } elseif ($a && password_verify((string) ($_POST['password'] ?? ''), $a['password_hash'])) {
            DB::update('admins', ['failed_login_count' => 0, 'locked_until' => null], 'id = :id', ['id' => $a['id']]);
            if ((int) $a['totp_enabled'] === 1) {
                unset($_SESSION['login_step'], $_SESSION['login_email']);
                $_SESSION['pending_admin'] = (int) $a['id'];
                redirect('login.php');
            }
            login_reset();
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int) $a['id'];
            $_SESSION['last_seen'] = time();
            DB::update('admins', ['last_login_at' => now()], 'id = :id', ['id' => $a['id']]);
            activity('admin', (int) $a['id'], 'login');
            if ($a['role'] === 'super' && (int) $a['totp_enabled'] === 0) {
                flash('Please turn on 2-step verification in My account to protect the owner panel.', 'error');
            }
            redirect('index.php');
        } else {
            if ($a) {
                $n = (int) $a['failed_login_count'] + 1;
                DB::update('admins', [
                    'failed_login_count' => $n >= 5 ? 0 : $n,
                    'locked_until'       => $n >= 5 ? date('Y-m-d H:i:s', time() + 900) : null,
                ], 'id = :id', ['id' => $a['id']]);
            }
            $error = 'Incorrect email or password.';
        }
    } elseif ($step === 'otp') {
        $phone = (string) ($_SESSION['login_phone'] ?? '');
        try {
            if (isset($_POST['resend'])) {
                if (trainer_for_phone($phone)) {
                    OtpService::send($phone, 'login');
                }
                flash('A new OTP has been sent.');
                redirect('login.php');
            }
            $acc = trainer_for_phone($phone);
            if (!$acc) {
                throw new ApiException('OTP_INVALID', 'Incorrect OTP.', 422);
            }
            OtpService::verify($phone, preg_replace('/\D/', '', (string) ($_POST['otp'] ?? '')), 'login');
            $token = Auth::issue((int) $acc['user_id'], 'trainer', (int) $acc['trainer_id'], ['device_name' => 'Web dashboard', 'platform' => 'web']);
            DB::run('UPDATE auth_tokens SET expires_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE token_hash = ?', [hash('sha256', $token)]);
            DB::run('UPDATE users SET last_active_at = NOW() WHERE id = ?', [$acc['user_id']]);
            setcookie(Request::WEB_COOKIE, $token, [
                'expires' => 0, 'path' => '/', 'secure' => str_starts_with((string) Env::get('APP_URL'), 'https'),
                'httponly' => true, 'samesite' => 'Strict',
            ]);
            activity('trainer', (int) $acc['trainer_id'], 'web_login');
            login_reset();
            header('Location: ../trainer/');
            exit;
        } catch (ApiException $e) {
            $error = $e->getMessage();
        }
    }
}
$step = !empty($_SESSION['pending_admin']) ? 'totp' : (string) ($_SESSION['login_step'] ?? 'id');
$app = e(setting('app_name', 'FitSmart'));
$fl = flash();
$flashes = $fl ? [$fl] : [];
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in - <?= $app ?></title><meta name="robots" content="noindex,nofollow">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="../assets/css/tokens.css" rel="stylesheet"><link href="../assets/css/admin.css" rel="stylesheet"><?php brand_head('../assets/'); ?></head>
<body>
<div class="fm-auth-top"><?= theme_toggle() ?></div>
<div class="fm-auth">
<form method="post" class="fm-card p-4">
  <div class="mb-1"><?= brand_logo('../assets/') ?></div>
  <p class="muted mb-4" style="font-size:13px">
    <?= $step === 'otp' ? 'Trainer dashboard sign in' : ($step === 'id' ? 'Sign in with your email or mobile number' : 'Owner panel sign in') ?>
  </p>
  <?php foreach ($flashes as $f): ?><div class="alert alert-<?= ($f['type'] ?? '') === 'error' ? 'danger' : 'success' ?> py-2"><?= e($f['msg'] ?? '') ?></div><?php endforeach; ?>
  <?php if ($error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <?php if ($step === 'totp'): ?>
    <label class="form-label">6-digit code from your authenticator app</label>
    <input name="code" class="form-control mb-3" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus>
    <button class="btn btn-fm w-100 py-2">Log in</button>
  <?php elseif ($step === 'password'): ?>
    <label class="form-label">Email</label>
    <div class="d-flex align-items-center gap-2 mb-3">
      <input class="form-control" value="<?= e((string) ($_SESSION['login_email'] ?? '')) ?>" disabled>
      <a href="login.php?change=1" class="small text-nowrap">Change</a>
    </div>
    <label class="form-label">Password</label>
    <input name="password" type="password" class="form-control mb-3" autocomplete="current-password" required autofocus>
    <button class="btn btn-fm w-100 py-2">Log in</button>
  <?php elseif ($step === 'otp'): ?>
    <label class="form-label">Enter the 6-digit OTP sent to <?= e(mask_phone((string) ($_SESSION['login_phone'] ?? ''))) ?></label>
    <input name="otp" class="form-control mb-3" inputmode="numeric" maxlength="6" autocomplete="one-time-code" required autofocus>
    <button class="btn btn-fm w-100 py-2">Verify and continue</button>
    <div class="d-flex justify-content-between mt-3 small">
      <a href="login.php?change=1">Use a different number</a>
      <button type="submit" name="resend" value="1" formnovalidate class="btn btn-link p-0 small">Resend OTP</button>
    </div>
  <?php else: ?>
    <label class="form-label">Email or mobile number</label>
    <input name="identifier" class="form-control mb-1" autocomplete="username" required autofocus placeholder="you@example.com or 98XXXXXXXX">
    <div class="small muted mb-3">Trainers: enter your mobile number to get an OTP.</div>
    <button class="btn btn-fm w-100 py-2">Next</button>
  <?php endif; ?>
</form>
</div></body></html>
