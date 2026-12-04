<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
b_csrf_check();

$t = billing_trainer();
$orderId = (string) ($_POST['order_id'] ?? '');
$paymentId = (string) ($_POST['payment_id'] ?? '');
$pay = DB::one('SELECT * FROM payments WHERE gateway_order_id = ?', [$orderId]);
if (!$t || !$pay || (int) $pay['trainer_id'] !== (int) $t['id']) {
    redirect('index.php');
}
$driver = PaymentService::driver();

// 1) Signature from the checkout. 2) Confirm status with the gateway server. Never activate from the redirect alone.
if (!$driver->verifyCheckout(['order_id' => $orderId, 'payment_id' => $paymentId, 'signature' => (string) ($_POST['signature'] ?? '')])) {
    activity('trainer', (int) $t['id'], 'checkout_bad_signature', 'payments', (int) $pay['id']);
    redirect('failed.php?order=' . rawurlencode($pay['order_no']) . '&reason=verification');
}
$info = $driver->fetchPayment($paymentId);
if ($info['status'] !== 'captured' || $info['order_id'] !== $orderId) {
    // Not captured yet: the webhook will finish it. Show "confirming".
    DB::update('payments', ['gateway_payment_id' => $paymentId], 'id = :id AND gateway_payment_id IS NULL', ['id' => $pay['id']]);
    redirect('success.php?order=' . rawurlencode($pay['order_no']) . '&pending=1');
}
PaymentService::markPaid($driver->name(), $orderId, $paymentId, (float) $info['amount']);
redirect('success.php?order=' . rawurlencode($pay['order_no']));
