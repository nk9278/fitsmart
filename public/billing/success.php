<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

$t = billing_trainer();
$pay = $t ? DB::one('SELECT p.*, pl.name plan_name FROM payments p JOIN plans pl ON pl.id = p.plan_id WHERE p.order_no = ? AND p.trainer_id = ?', [(string) ($_GET['order'] ?? ''), $t['id']]) : null;
if (!$pay) {
    redirect('index.php');
}
$paid = $pay['status'] === 'paid';
$t = DB::one('SELECT * FROM trainers WHERE id = ?', [$t['id']]);
site_head($paid ? 'Payment successful' : 'Confirming payment', '', false, $paid ? '' : '<meta http-equiv="refresh" content="5">');
?>
<div class="form card" style="text-align:center">
<?php if ($paid): ?>
  <div style="font-size:40px">✅</div><h2>Payment successful</h2>
  <p>Your <b><?= e($pay['plan_name']) ?></b> plan is active till <b><?= e(date('d M Y', strtotime((string) $t['sub_end_date']))) ?></b>.</p>
  <p class="muted small">Amount paid <?= e(inr($pay['amount'])) ?> · Order <?= e($pay['order_no']) ?>. Your GST invoice is on your billing page. Open the app and pull down to refresh.</p>
  <a class="s-btn" href="index.php">Back to billing</a>
<?php else: ?>
  <div style="font-size:40px">⏳</div><h2>Confirming your payment…</h2>
  <p class="muted">This usually takes a few seconds. This page refreshes automatically. If it takes more than 2 minutes, don't pay again - we'll confirm it and notify you in the app. Contact support with order <?= e($pay['order_no']) ?> if needed.</p>
<?php endif; ?>
</div>
<?php site_foot();
