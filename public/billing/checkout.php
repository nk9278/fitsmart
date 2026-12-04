<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

$t = billing_trainer();
if (!$t) {
    redirect('index.php');
}
$pay = DB::one('SELECT p.*, pl.name plan_name FROM payments p JOIN plans pl ON pl.id = p.plan_id WHERE p.order_no = ? AND p.trainer_id = ?', [(string) ($_GET['order'] ?? ''), $t['id']]);
if (!$pay || $pay['status'] !== 'created') {
    redirect($pay && $pay['status'] === 'paid' ? 'success.php?order=' . rawurlencode($pay['order_no']) : 'index.php');
}
$driver = PaymentService::driver();
site_head('Checkout', '', false, $driver->name() === 'razorpay' ? '<script src="https://checkout.razorpay.com/v1/checkout.js"></script>' : '');
?>
<div class="form card">
  <h2 style="margin-top:0">Pay <?= e(inr($pay['amount'])) ?></h2>
  <p class="muted"><?= e($pay['plan_name']) ?> plan (<?= e($pay['billing_cycle']) ?>) · Order <?= e($pay['order_no']) ?></p>
  <form id="cb" method="post" action="callback.php">
    <?= b_csrf() ?>
    <input type="hidden" name="order_id" value="<?= e($pay['gateway_order_id']) ?>">
    <input type="hidden" name="payment_id" id="pid"><input type="hidden" name="signature" id="sig">
  </form>
<?php if ($driver->name() === 'razorpay'): ?>
  <button class="s-btn" style="width:100%" id="payBtn">Pay securely</button>
  <script>
  document.getElementById('payBtn').onclick = function () {
    new Razorpay({
      key: <?= json_encode(Env::get('RAZORPAY_KEY_ID')) ?>, amount: <?= (int) round($pay['amount'] * 100) ?>, currency: 'INR',
      name: <?= json_encode(setting('app_name', 'FitSmart')) ?>, description: <?= json_encode($pay['plan_name'] . ' plan') ?>,
      order_id: <?= json_encode($pay['gateway_order_id']) ?>, prefill: { contact: <?= json_encode('+91' . $t['phone']) ?>, email: <?= json_encode((string) $t['email']) ?> },
      theme: { color: '#15803D' },
      handler: function (r) { pid.value = r.razorpay_payment_id; sig.value = r.razorpay_signature; cb.submit(); },
      modal: { ondismiss: function () { location.href = 'failed.php?order=<?= rawurlencode($pay['order_no']) ?>&reason=cancelled'; } }
    }).open();
  };
  </script>
<?php elseif (is_dev_env()): ?>
  <div class="alert err">Test mode: no real money is charged.</div>
  <?php $sigOk = hash_hmac('sha256', $pay['gateway_order_id'] . '|mock_pay_' . $pay['order_no'], PayMock::secret()); ?>
  <button class="s-btn" style="width:100%" onclick="pid.value='mock_pay_<?= e($pay['order_no']) ?>';sig.value='<?= e($sigOk) ?>';cb.submit()">Simulate successful payment</button>
  <p></p><button class="s-btn ghost" style="width:100%" onclick="location.href='failed.php?order=<?= rawurlencode($pay['order_no']) ?>&reason=declined'">Simulate failed payment</button>
<?php else: ?>
  <div class="alert err">Online payment is being set up. Please contact support to renew or upgrade your plan.</div>
  <a class="s-btn ghost" style="width:100%;text-align:center" href="<?= e(app_url('support.php')) ?>">Contact support</a>
<?php endif; ?>
  <p class="small muted" style="margin-top:16px">Payments are processed by a secure payment gateway. We never see or store card details.</p>
</div>
<?php site_foot();
