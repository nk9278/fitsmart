<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

if (admin()) {
    redirect('index.php');
}
$error = null;
$needTotp = !empty($_SESSION['pending_admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!RateLimiter::hit('admin-login:' . client_ip(), 20, 900)) {
        $error = 'Too many attempts from this network. Try again in 15 minutes.';
    } elseif ($needTotp) {
        $a = DB::one('SELECT * FROM admins WHERE id = ?', [$_SESSION['pending_admin']]);
        $secret = secret_decrypt($a['totp_secret'] ?? null);
        if ($a && $secret && totp_verify($secret, preg_replace('/\D/', '', (string) ($_POST['code'] ?? '')))) {
            unset($_SESSION['pending_admin']);
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int) $a['id'];
            $_SESSION['last_seen'] = time();
            DB::update('admins', ['last_login_at' => now(), 'failed_login_count' => 0], 'id = :id', ['id' => $a['id']]);
            activity('admin', (int) $a['id'], 'login');
            redirect('index.php');
        }
        $error = 'Incorrect code. Try again.';
    } else {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $a = DB::one("SELECT * FROM admins WHERE email = ? AND status = 'active'", [$email]);
        if ($a && $a['locked_until'] && strtotime($a['locked_until']) > time()) {
            $error = 'Account locked after too many attempts. Try again after ' . date('h:i A', strtotime($a['locked_until'])) . '.';
        } elseif ($a && password_verify((string) ($_POST['password'] ?? ''), $a['password_hash'])) {
            DB::update('admins', ['failed_login_count' => 0, 'locked_until' => null], 'id = :id', ['id' => $a['id']]);
            if ((int) $a['totp_enabled'] === 1) {
                $_SESSION['pending_admin'] = (int) $a['id'];
                redirect('login.php');
            }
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
    }
}
$app = e(setting('app_name', 'FitSmart'));
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Owner login - <?= $app ?></title><meta name="robots" content="noindex,nofollow">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="../assets/css/tokens.css" rel="stylesheet"><link href="../assets/css/admin.css" rel="stylesheet"><?php brand_head('../assets/'); ?></head>
<body>
<div class="fm-auth-top"><?= theme_toggle() ?></div>
<div class="fm-auth">
<form method="post" class="fm-card p-4">
  <div class="mb-1"><?= brand_logo('../assets/') ?></div>
  <p class="muted mb-4" style="font-size:13px">Owner panel sign in</p>
  <?php if ($error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <?php if ($needTotp): ?>
    <label class="form-label">6-digit code from your authenticator app</label>
    <input name="code" class="form-control mb-3" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus>
  <?php else: ?>
    <label class="form-label">Email</label>
    <input name="email" type="email" class="form-control mb-3" required autofocus>
    <label class="form-label">Password</label>
    <input name="password" type="password" class="form-control mb-3" required>
  <?php endif; ?>
  <button class="btn btn-fm w-100 py-2">Log in</button>
</form>
</div></body></html>
