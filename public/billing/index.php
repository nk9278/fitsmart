<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
b_csrf_check();

$err = null;
$ok = null;
$step = $_SESSION['b_step'] ?? 'phone';

// ---------- Login with OTP ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    try {
        if ($_POST['login'] === 'phone') {
            $phone = normalize_phone((string) ($_POST['phone'] ?? ''));
            if (!$phone) {
                throw ApiException::validation(['phone' => 'Enter a valid 10-digit mobile number.']);
            }
            $user = DB::one('SELECT u.id FROM users u JOIN trainers t ON t.user_id = u.id WHERE u.phone = ? AND u.status = "active" AND t.deleted_at IS NULL', [$phone]);
            if ($user) {
                OtpService::send($phone, 'billing');
            }
            $_SESSION['b_phone'] = $phone;
            $_SESSION['b_step'] = 'otp';
            $ok = 'If this number belongs to a trainer account, an OTP has been sent.';
        } elseif ($_POST['login'] === 'otp') {
            $phone = (string) ($_SESSION['b_phone'] ?? '');
            $user = DB::one('SELECT u.id FROM users u WHERE u.phone = ?', [$phone]);
            if (!$user) {
                throw new ApiException('OTP_INVALID', 'Incorrect OTP.', 422);
            }
            OtpService::verify($phone, preg_replace('/\D/', '', (string) $_POST['otp']), 'billing');
            $t = DB::one('SELECT id FROM trainers WHERE user_id = ? AND deleted_at IS NULL', [$user['id']]);
            session_regenerate_id(true);
            $_SESSION['bt_id'] = (int) $t['id'];
            $_SESSION['bt_seen'] = time();
            unset($_SESSION['b_step'], $_SESSION['b_phone']);
            redirect('index.php');
        } elseif ($_POST['login'] === 'reset') {
            unset($_SESSION['b_step'], $_SESSION['b_phone']);
            redirect('index.php');
        }
    } catch (ApiException $e) {
        $err = $e->fields ? implode(' ', $e->fields) : $e->getMessage();
    }
    $step = $_SESSION['b_step'] ?? 'phone';
}

$t = billing_trainer();
if (!$t) {
    site_head('Trainer billing login', '', false);
    echo '<div class="form card"><h2 style="margin-top:0">Trainer account</h2><p class="muted">Manage your plan, payments and invoices.</p>';
    if ($err) { echo '<div class="alert err">' . e($err) . '</div>'; }
    if ($ok) { echo '<div class="alert ok">' . e($ok) . '</div>'; }
    if ($step === 'otp') {
        echo '<form method="post">' . b_csrf() . '<input type="hidden" name="login" value="otp"><label>Enter the 6-digit OTP sent to ' . e(mask_phone((string) ($_SESSION['b_phone'] ?? ''))) . '</label>
        <input name="otp" inputmode="numeric" maxlength="6" autocomplete="one-time-code" required autofocus><p></p><button class="s-btn" style="width:100%">Verify and continue</button></form>
        <form method="post" style="margin-top:10px">' . b_csrf() . '<input type="hidden" name="login" value="reset"><button class="s-btn ghost" style="width:100%">Change number</button></form>';
    } else {
        echo '<form method="post">' . b_csrf() . '<input type="hidden" name="login" value="phone"><label>Registered mobile number</label>
        <input name="phone" inputmode="numeric" maxlength="10" required autofocus placeholder="10-digit mobile"><p></p><button class="s-btn" style="width:100%">Send OTP</button></form>
        <p class="small muted">New here? <a href="' . e(app_url('trial.php')) . '">Start a free trial</a></p>';
    }
    echo '</div>';
    site_foot();
    exit;
}

// ---------- Choose plan ----------
$quote = null;
$cycle = in_array($_POST['cycle'] ?? $_GET['cycle'] ?? 'monthly', ['monthly', 'annual'], true) ? ($_POST['cycle'] ?? $_GET['cycle'] ?? 'monthly') : 'monthly';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['plan_id'])) {
    try {
        $plan = DB::one('SELECT * FROM plans WHERE id = ? AND is_active = 1 AND is_trial = 0', [(int) $_POST['plan_id']]);
        if (!$plan) {
            throw ApiException::validation(['plan' => 'Choose a plan.']);
        }
        if ($t['sub_status'] === 'blocked') {
            throw new ApiException('FORBIDDEN', 'This account is blocked. Please contact support.', 403);
        }
        $coupon = trim((string) ($_POST['coupon'] ?? '')) ?: null;
        if (($_POST['go'] ?? '') === 'pay') {
            RateLimiter::enforce('checkout:' . $t['id'], 10, 3600);
            $pay = PaymentService::createOrder($t, $plan, $cycle, $coupon);
            redirect('checkout.php?order=' . rawurlencode($pay['order_no']));
        }
        $quote = PlanService::quote($t, $plan, $cycle, $coupon) + ['plan' => $plan, 'coupon' => $coupon];
    } catch (ApiException $e) {
        $err = $e->fields ? implode(' ', $e->fields) : $e->getMessage();
    }
}

$cur = PlanService::planOf($t);
$active = PlanService::activeTraineeCount((int) $t['id']);
$plans = DB::all('SELECT * FROM plans WHERE is_active = 1 AND is_trial = 0 ORDER BY sort_order');
$end = $t['sub_end_date'] ?: $t['trial_ends_at'];
$invoices = DB::all('SELECT id, invoice_no, total, issued_at FROM invoices WHERE trainer_id = ? ORDER BY id DESC LIMIT 12', [$t['id']]);
$pct = (int) min(100, round($active * 100 / max(1, (int) $cur['max_trainees'])));

site_head('Your plan - ' . setting('app_name', 'FitSmart'), '', false);
?>
<div class="s-wrap" style="padding-top:32px">
  <div class="row" style="justify-content:space-between"><div><h1 style="margin:0"><?= e($t['center_name']) ?></h1><div class="muted"><?= e($t['name']) ?> · <?= e(mask_phone($t['phone'])) ?></div></div>
  <a class="s-btn ghost" href="logout.php">Log out</a></div>
  <?php if ($err): ?><div class="alert err"><?= e($err) ?></div><?php endif; ?>

  <div class="grid3">
    <div class="card"><div class="muted small">Current plan</div><div class="price"><?= e($cur['name']) ?></div><span class="pill <?= e($t['sub_status']) ?>"><?= e(ucfirst($t['sub_status'])) ?></span>
      <div class="muted small" style="margin-top:8px"><?= $end ? 'Valid till ' . e(date('d M Y', strtotime($end))) : '' ?><?= $t['sub_status'] === 'grace' ? ' · Grace till ' . e(date('d M', strtotime((string) $t['grace_ends_at']))) : '' ?></div></div>
    <div class="card"><div class="muted small">Active trainees</div><div class="price"><?= $active ?> <small>/ <?= (int) $cur['max_trainees'] ?></small></div><div class="meter"><i style="width:<?= $pct ?>%"></i></div>
      <div class="muted small" style="margin-top:8px"><?= $pct >= 80 ? 'You are close to your limit. Upgrade to add more trainees.' : 'Trainee logins are always free.' ?></div></div>
    <div class="card"><div class="muted small">Refer a coach</div><div class="price" style="font-size:24px"><?= e($t['referral_code']) ?></div><div class="muted small">You both get 1 month free when they make their first payment.</div></div>
  </div>

  <?php if ($quote): $pl = $quote['plan']; ?>
  <div class="card" style="margin-top:24px;max-width:560px">
    <h2 style="margin-top:0">Confirm: <?= e($pl['name']) ?> (<?= e($cycle) ?>)</h2>
    <table class="t">
      <tr><td>Plan price (incl. GST)</td><td style="text-align:right"><?= e(inr($quote['list_price'])) ?></td></tr>
      <?php if ($quote['prorated_credit'] > 0): ?><tr><td>Credit for unused days of current plan</td><td style="text-align:right">- <?= e(inr($quote['prorated_credit'])) ?></td></tr><?php endif; ?>
      <?php if ($quote['discount'] > 0): ?><tr><td>Coupon discount</td><td style="text-align:right">- <?= e(inr($quote['discount'])) ?></td></tr><?php endif; ?>
      <tr><td class="muted small">Taxable value</td><td class="muted small" style="text-align:right"><?= e(inr($quote['taxable'])) ?></td></tr>
      <tr><td class="muted small">GST (<?= e($pl['gst_percent']) ?>%)</td><td class="muted small" style="text-align:right"><?= e(inr($quote['gst'])) ?></td></tr>
      <tr><th>Total to pay</th><th style="text-align:right;font-size:22px"><?= e(inr($quote['amount'])) ?></th></tr>
    </table>
    <p class="muted small">Plan period: <?= e(date('d M Y', strtotime($quote['start_date']))) ?> to <?= e(date('d M Y', strtotime($quote['end_date']))) ?><?= $quote['purpose'] === 'upgrade' ? ' (upgrade starts today)' : '' ?>.</p>
    <form method="post" class="row"><?= b_csrf() ?><input type="hidden" name="plan_id" value="<?= (int) $pl['id'] ?>"><input type="hidden" name="cycle" value="<?= e($cycle) ?>"><input type="hidden" name="coupon" value="<?= e((string) $quote['coupon']) ?>"><input type="hidden" name="go" value="pay">
      <button class="s-btn">Pay <?= e(inr($quote['amount'])) ?></button><a class="s-btn ghost" href="index.php">Back</a></form>
  </div>
  <?php else: ?>
  <h2 style="margin-top:40px">Choose a plan</h2>
  <div class="row"><a class="s-btn <?= $cycle === 'monthly' ? '' : 'ghost' ?>" href="?cycle=monthly">Monthly</a><a class="s-btn <?= $cycle === 'annual' ? '' : 'ghost' ?>" href="?cycle=annual">Annual (2 months free)</a></div>
  <div class="plans">
    <?php foreach ($plans as $p): $price = PlanService::priceFor($p, $cycle); $fits = $active <= (int) $p['max_trainees']; ?>
    <form method="post" class="card plan <?= (int) $p['id'] === (int) $t['plan_id'] ? 'best' : '' ?>"><?= b_csrf() ?><input type="hidden" name="plan_id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="cycle" value="<?= e($cycle) ?>">
      <div class="muted small"><?= (int) $p['min_trainees'] ?>-<?= (int) $p['max_trainees'] ?> trainees</div><h3><?= e($p['name']) ?></h3>
      <div class="price"><?= e(inr($price)) ?><small>/<?= $cycle === 'annual' ? 'year' : 'month' ?></small></div><div class="muted small">GST included</div>
      <ul class="small muted" style="padding-left:18px"><li><?= (int) $p['ai_photos_per_day'] ?> AI meal photos per trainee per day</li><li>Shake tracking, packages, income</li><li><?= $p['tutorials_enabled'] ? (int) $p['video_limit'] . ' tutorial videos' : 'No tutorials' ?></li></ul>
      <input name="coupon" placeholder="Coupon (optional)" style="width:100%;padding:8px 12px;border-radius:12px;border:1px solid var(--fm-border);margin-bottom:10px">
      <button class="s-btn" style="width:100%" <?= $fits ? '' : 'disabled title="You have more active trainees than this plan allows"' ?>><?= (int) $p['id'] === (int) $t['plan_id'] ? 'Renew' : 'Choose' ?></button>
    </form>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <h2 style="margin-top:40px">Invoices</h2>
  <div class="card"><table class="t"><tr><th>Invoice</th><th>Date</th><th style="text-align:right">Total</th></tr>
  <?php foreach ($invoices as $i): ?><tr><td><a href="invoice.php?id=<?= (int) $i['id'] ?>" target="_blank"><?= e($i['invoice_no']) ?></a></td><td><?= e(date('d M Y', strtotime($i['issued_at']))) ?></td><td style="text-align:right"><?= e(inr($i['total'])) ?></td></tr><?php endforeach; ?>
  <?php if (!$invoices): ?><tr><td colspan="3" class="muted">No invoices yet.</td></tr><?php endif; ?></table></div>
</div>
<?php site_foot();
