<?php
declare(strict_types=1);
require __DIR__ . '/_site.php';

session_name('fitsmart_trial');
session_start();
$err = null;
$done = null;
$ref = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) ($_GET['ref'] ?? $_POST['ref'] ?? '')));
$_SESSION['tcsrf'] ??= random_token(16);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['tcsrf'], (string) ($_POST['_csrf'] ?? ''))) {
            throw new ApiException('FORBIDDEN', 'Session expired. Please try again.', 419);
        }
        if (($_POST['step'] ?? '') === 'details') {
            $d = Validator::make($_POST, [
                'name' => 'required|string|min:2|max:100', 'center_name' => 'required|string|min:2|max:150',
                'phone' => 'required|phone', 'city' => 'required|string|min:2|max:80', 'agree' => 'required|bool',
            ]);
            if (!$d['agree']) {
                throw ApiException::validation(['agree' => 'Please accept the terms, privacy policy and data processing terms.']);
            }
            $u = DB::one('SELECT u.id FROM users u JOIN trainers t ON t.user_id = u.id WHERE u.phone = ?', [$d['phone']]);
            if ($u) {
                throw ApiException::validation(['phone' => 'This number already has a trainer account. Log in from the app or the billing page.']);
            }
            // OTP to an unregistered number: create the identity first (no profile yet).
            $user = DB::one('SELECT id FROM users WHERE phone = ?', [$d['phone']]);
            if (!$user) {
                DB::insert('users', ['phone' => $d['phone']]);
            }
            OtpService::send($d['phone'], 'login');
            $_SESSION['trial'] = $d + ['ref' => $ref];
        } elseif (($_POST['step'] ?? '') === 'otp' && !empty($_SESSION['trial'])) {
            $d = $_SESSION['trial'];
            OtpService::verify($d['phone'], preg_replace('/\D/', '', (string) $_POST['otp']), 'login');
            $tid = DB::tx(static function () use ($d) {
                $uid = (int) DB::val('SELECT id FROM users WHERE phone = ?', [$d['phone']]);
                if (DB::val('SELECT id FROM trainers WHERE user_id = ?', [$uid])) {
                    throw ApiException::validation(['phone' => 'This number already has a trainer account.']);
                }
                $referrer = $d['ref'] ? DB::one('SELECT id FROM trainers WHERE referral_code = ? AND deleted_at IS NULL', [$d['ref']]) : null;
                do {
                    $code = strtoupper(substr(preg_replace('/[^A-Z]/i', '', $d['center_name']) . 'FIT', 0, 3)) . random_int(1000, 9999);
                } while (DB::val('SELECT id FROM trainers WHERE referral_code = ?', [$code]));
                $tid = DB::insert('trainers', [
                    'user_id' => $uid, 'name' => $d['name'], 'center_name' => $d['center_name'], 'city' => $d['city'],
                    'state_code' => '09', 'referral_code' => $code, 'referred_by' => $referrer['id'] ?? null,
                    'signup_source' => $referrer ? 'referral' : 'website',
                ]);
                PlanService::startTrial($tid);
                if ($referrer) {
                    DB::insert('referrals', ['referrer_trainer_id' => $referrer['id'], 'referred_trainer_id' => $tid]);
                }
                $version = setting('policy_version', '2026-11');
                foreach (['terms_privacy', 'trainer_dpa'] as $p) {
                    DB::insert('consents', ['user_id' => $uid, 'purpose' => $p, 'policy_version' => $version, 'ip' => client_ip(), 'device' => 'web-signup']);
                }
                return $tid;
            });
            activity('trainer', $tid, 'trial_signup');
            unset($_SESSION['trial']);
            $done = $d;
        }
    } catch (ApiException $e) {
        $err = $e->fields ? implode(' ', $e->fields) : $e->getMessage();
    }
}
$trialDays = (int) setting('trial_days', '14');
site_head('Start your free trial - ' . setting('app_name', 'FitSmart'), "Try FitSmart free for $trialDays days. Manage trainees, shakes, packages and AI calorie tracking.");
$v = static fn($k) => e((string) ($_POST[$k] ?? ''));
?>
<div class="form card">
<?php if ($done): ?>
  <div style="font-size:40px">🎉</div><h2>Your free trial has started</h2>
  <p>Download the app and log in with <b><?= e($done['phone']) ?></b>. You get <?= $trialDays ?> days free for up to 5 trainees.</p>
  <a class="s-btn" href="get-app.php">Get the app</a>
<?php elseif (!empty($_SESSION['trial'])): ?>
  <h2 style="margin-top:0">Verify your number</h2>
  <?php if ($err): ?><div class="alert err"><?= e($err) ?></div><?php endif; ?>
  <form method="post"><input type="hidden" name="_csrf" value="<?= e($_SESSION['tcsrf']) ?>"><input type="hidden" name="step" value="otp">
    <label>OTP sent to <?= e(mask_phone($_SESSION['trial']['phone'])) ?></label><input name="otp" inputmode="numeric" maxlength="6" autocomplete="one-time-code" required autofocus>
    <p></p><button class="s-btn" style="width:100%">Start free trial</button></form>
<?php else: ?>
  <h2 style="margin-top:0">Start your <?= $trialDays ?>-day free trial</h2><p class="muted">No card needed. Up to 5 trainees during the trial.</p>
  <?php if ($err): ?><div class="alert err"><?= e($err) ?></div><?php endif; ?>
  <form method="post"><input type="hidden" name="_csrf" value="<?= e($_SESSION['tcsrf']) ?>"><input type="hidden" name="step" value="details"><input type="hidden" name="ref" value="<?= e($ref) ?>">
    <label>Your name</label><input name="name" value="<?= $v('name') ?>" required>
    <label>Centre name</label><input name="center_name" value="<?= $v('center_name') ?>" required>
    <label>Mobile number</label><input name="phone" value="<?= $v('phone') ?>" inputmode="numeric" maxlength="10" required>
    <label>City</label><input name="city" value="<?= $v('city') ?: 'Lucknow' ?>" required>
    <?php if ($ref): ?><p class="small muted">Referral code <b><?= e($ref) ?></b> applied - you both get 1 month free after your first payment.</p><?php endif; ?>
    <label class="check"><input type="checkbox" name="agree" value="1" required> I agree to the <a href="terms.php" target="_blank">Terms</a>, <a href="privacy.php" target="_blank">Privacy policy</a> and the trainer data processing terms (I will tell my trainees that their data is stored in this app).</label>
    <p></p><button class="s-btn" style="width:100%">Send OTP</button></form>
<?php endif; ?>
</div>
<?php site_foot();
