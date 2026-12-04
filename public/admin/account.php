<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'password') {
        if (!password_verify((string) $_POST['current'], $me['password_hash'])) {
            flash('Current password is wrong.', 'error');
        } elseif (strlen((string) $_POST['new']) < 10 || $_POST['new'] !== $_POST['confirm']) {
            flash('New password must be at least 10 characters and match the confirmation.', 'error');
        } else {
            DB::update('admins', ['password_hash' => password_hash((string) $_POST['new'], PASSWORD_DEFAULT)], 'id = :id', ['id' => $me['id']]);
            activity('admin', (int) $me['id'], 'password_changed');
            flash('Password changed.');
        }
    } elseif ($action === 'totp_start') {
        $_SESSION['totp_setup'] = base32_secret();
    } elseif ($action === 'totp_confirm' && !empty($_SESSION['totp_setup'])) {
        if (totp_verify($_SESSION['totp_setup'], preg_replace('/\D/', '', (string) $_POST['code']))) {
            DB::update('admins', ['totp_secret' => secret_encrypt($_SESSION['totp_setup']), 'totp_enabled' => 1], 'id = :id', ['id' => $me['id']]);
            unset($_SESSION['totp_setup']);
            activity('admin', (int) $me['id'], 'totp_enabled');
            flash('2-step verification is on.');
        } else {
            flash('Code did not match. Try again.', 'error');
        }
    } elseif ($action === 'totp_off' && password_verify((string) $_POST['current'], $me['password_hash'])) {
        DB::update('admins', ['totp_secret' => null, 'totp_enabled' => 0], 'id = :id', ['id' => $me['id']]);
        activity('admin', (int) $me['id'], 'totp_disabled');
        flash('2-step verification turned off.');
    }
    redirect('account.php');
}
$setup = $_SESSION['totp_setup'] ?? null;
$otpUri = $setup ? 'otpauth://totp/' . rawurlencode(setting('app_name', 'FitSmart') . ':' . $me['email']) . '?secret=' . $setup . '&issuer=' . rawurlencode(setting('app_name', 'FitSmart')) : null;
layout_start('My account');
?>
<div class="row g-3">
<div class="col-xl-5"><form method="post" class="fm-card"><?= csrf_field() ?><input type="hidden" name="action" value="password"><div class="fw-bold mb-3">Change password</div>
  <input name="current" type="password" class="form-control mb-2" placeholder="Current password" required>
  <input name="new" type="password" class="form-control mb-2" placeholder="New password (min 10)" required minlength="10">
  <input name="confirm" type="password" class="form-control mb-3" placeholder="Confirm new password" required>
  <button class="btn btn-fm">Change password</button></form></div>
<div class="col-xl-7"><div class="fm-card"><div class="fw-bold mb-2">2-step verification</div>
<?php if ((int) $me['totp_enabled']): ?>
  <p><?= pill('active') ?> On. You'll be asked for a code from your authenticator app at login.</p>
  <form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="action" value="totp_off"><input name="current" type="password" class="form-control" placeholder="Password to turn off" required><button class="btn btn-ghost">Turn off</button></form>
<?php elseif ($setup): ?>
  <p>Add this key in Google Authenticator / Microsoft Authenticator (Add account → Enter a setup key), or open the link on your phone:</p>
  <p><code style="font-size:16px"><?= e(chunk_split($setup, 4, ' ')) ?></code></p>
  <p class="small"><a href="<?= e($otpUri) ?>">Open in authenticator app</a></p>
  <form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="action" value="totp_confirm"><input name="code" class="form-control" placeholder="6-digit code" maxlength="6" required><button class="btn btn-fm">Confirm</button></form>
<?php else: ?>
  <p class="muted">Protect the owner panel with a code from an authenticator app.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="totp_start"><button class="btn btn-fm">Set up 2-step verification</button></form>
<?php endif; ?>
</div></div></div>
<?php layout_end();
