<?php
declare(strict_types=1);

/**
 * Development gateway. The checkout page shows "Simulate success / failure".
 * It only works when APP_ENV is development/local, so it can never activate a plan on a live domain.
 */
final class PayMock implements PaymentDriver
{
    public function name(): string
    {
        return 'mock';
    }

    public function createOrder(string $orderNo, float $amount, array $notes = []): string
    {
        return 'mock_order_' . $orderNo;
    }

    public function verifyCheckout(array $data): bool
    {
        if (!is_dev_env()) {
            return false;
        }
        $expected = hash_hmac('sha256', ($data['order_id'] ?? '') . '|' . ($data['payment_id'] ?? ''), self::secret());
        return hash_equals($expected, (string) ($data['signature'] ?? ''));
    }

    public function verifyWebhook(string $rawBody, ?string $signature): bool
    {
        if (!is_dev_env()) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $rawBody, self::secret()), (string) $signature);
    }

    public function fetchPayment(string $gatewayPaymentId): array
    {
        // Mock payment ids are "mock_pay_<orderNo>"; "mock_fail_<orderNo>" simulates a failed payment.
        $failed = str_starts_with($gatewayPaymentId, 'mock_fail_') || !is_dev_env();
        $orderId = 'mock_order_' . preg_replace('/^mock_(pay|fail)_/', '', $gatewayPaymentId);
        $row = DB::one("SELECT amount FROM payments WHERE gateway = 'mock' AND gateway_order_id = ?", [$orderId]);
        return [
            'status'   => ($row && !$failed) ? 'captured' : 'failed',
            'amount'   => $row ? (float) $row['amount'] : 0.0,
            'order_id' => $orderId,
        ];
    }

    public static function secret(): string
    {
        return hash('sha256', 'mock-gateway|' . Env::get('APP_KEY', 'fitsmart'));
    }
}
