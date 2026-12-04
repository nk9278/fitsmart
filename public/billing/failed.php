<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

$t = billing_trainer();
$pay = $t ? DB::one('SELECT * FROM payments WHERE order_no = ? AND trainer_id = ?', [(string) ($_GET['order'] ?? ''), $t['id']]) : null;
if (!$pay) {
    redirect('index.php');
}
if ($pay['status'] === 'paid') {
    redirect('success.php?order=' . rawurlencode($pay['order_no']));
}
PaymentService::markFailed($pay['gateway'], (string) $pay['gateway_order_id']);
$reason = match ($_GET['reason'] ?? '') {
    'cancelled'    => 'You closed the payment window.',
    'verification' => 'We could not verify this payment.',
    default        => 'The payment did not go through.',
};
site_head('Payment not completed', '', false);
?>
<div class="form card" style="text-align:center">
  <div style="font-size:40px">⚠️</div><h2>Payment not completed</h2>
  <p><?= e($reason) ?> No money was taken. If money was deducted from your account, it will be refunded automatically by your bank in 5-7 working days, or contact support with order <?= e($pay['order_no']) ?>.</p>
  <a class="s-btn" href="index.php">Try again</a>
</div>
<?php site_foot();
