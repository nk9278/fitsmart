<?php
declare(strict_types=1);
require __DIR__ . '/_site.php';

/** Public account deletion page (Google Play requires a web URL; Apple requires in-app too). */
session_name('fitsmart_del');
session_start();
$_SESSION['dcsrf'] ??= random_token(16);
$err = null;
$done = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['dcsrf'], (string) ($_POST['_csrf'] ?? ''))) {
            throw new ApiException('FORBIDDEN', 'Session expired. Please try again.', 419);
        }
        if (($_POST['step'] ?? '') === 'phone') {
            $phone = normalize_phone((string) ($_POST['phone'] ?? ''));
            if (!$phone) {
                throw ApiException::validation(['phone' => 'Enter a valid 10-digit mobile number.']);
            }
            if (DB::val("SELECT id FROM users WHERE phone = ? AND status = 'active'", [$phone])) {
                OtpService::send($phone, 'delete_account');
            }
            $_SESSION['del_phone'] = $phone;
        } elseif (($_POST['step'] ?? '') === 'otp' && !empty($_SESSION['del_phone'])) {
            $phone = $_SESSION['del_phone'];
            $u = DB::one("SELECT id FROM users WHERE phone = ? AND status = 'active'", [$phone]);
            if (!$u) {
                throw new ApiException('OTP_INVALID', 'Incorrect OTP.', 422);
            }
            OtpService::verify($phone, preg_replace('/\D/', '', (string) $_POST['otp']), 'delete_account');
            AccountService::requestDeletion((int) $u['id'], $phone, 'web');
            Auth::revokeAll((int) $u['id']);
            unset($_SESSION['del_phone']);
            $done = true;
        }
    } catch (ApiException $e) {
        $err = $e->fields ? implode(' ', $e->fields) : $e->getMessage();
    }
}
$app = setting('app_name', 'FitSmart');
site_head("Delete your $app account", "Request deletion of your $app account and data.");
?>
<div class="form card">
  <h2 style="margin-top:0">Delete your <?= e($app) ?> account</h2>
<?php if ($done): ?>
  <div class="alert ok">Your request is received. Your account and data will be deleted in 7 days. Log in to the app before then if you change your mind.</div>
<?php else: ?>
  <p class="muted">This deletes your profile, meals, photos, measurements and progress. Billing records needed for tax law are kept without health data. You can also delete your account inside the app: Me → Privacy → Delete account.</p>
  <?php if ($err): ?><div class="alert err"><?= e($err) ?></div><?php endif; ?>
  <?php if (!empty($_SESSION['del_phone'])): ?>
    <form method="post"><input type="hidden" name="_csrf" value="<?= e($_SESSION['dcsrf']) ?>"><input type="hidden" name="step" value="otp">
      <label>Enter the OTP sent to <?= e(mask_phone($_SESSION['del_phone'])) ?></label><input name="otp" inputmode="numeric" maxlength="6" required autofocus>
      <p></p><button class="s-btn" style="width:100%;background:var(--fm-danger);color:#fff">Delete my account</button></form>
  <?php else: ?>
    <form method="post"><input type="hidden" name="_csrf" value="<?= e($_SESSION['dcsrf']) ?>"><input type="hidden" name="step" value="phone">
      <label>Registered mobile number</label><input name="phone" inputmode="numeric" maxlength="10" required>
      <p></p><button class="s-btn" style="width:100%">Send OTP</button></form>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php site_foot();
