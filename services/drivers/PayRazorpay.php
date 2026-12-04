<?php
declare(strict_types=1);

/**
 * Razorpay driver (live). Fill RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET, RAZORPAY_WEBHOOK_SECRET
 * and set PAYMENT_DRIVER=razorpay. Webhook URL: https://<domain>/billing/webhook.php
 * Events to enable: payment.captured, payment.failed
 */
final class PayRazorpay implements PaymentDriver
{
    private const API = 'https://api.razorpay.com/v1';

    public function name(): string
    {
        return 'razorpay';
    }

    public function createOrder(string $orderNo, float $amount, array $notes = []): string
    {
        $res = $this->call('POST', '/orders', [
            'amount'   => (int) round($amount * 100),
            'currency' => 'INR',
            'receipt'  => $orderNo,
            'notes'    => $notes,
        ]);
        if (empty($res['id'])) {
            throw new ApiException('SERVER_ERROR', 'Could not start payment. Please try again.', 503);
        }
        return $res['id'];
    }

    public function verifyCheckout(array $data): bool
    {
        $expected = hash_hmac('sha256', ($data['order_id'] ?? '') . '|' . ($data['payment_id'] ?? ''), (string) Env::get('RAZORPAY_KEY_SECRET'));
        return hash_equals($expected, (string) ($data['signature'] ?? ''));
    }

    public function verifyWebhook(string $rawBody, ?string $signature): bool
    {
        $secret = (string) Env::get('RAZORPAY_WEBHOOK_SECRET');
        return $secret !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), (string) $signature);
    }

    public function fetchPayment(string $gatewayPaymentId): array
    {
        $res = $this->call('GET', '/payments/' . rawurlencode($gatewayPaymentId));
        return [
            'status'   => $res['status'] ?? 'failed',
            'amount'   => isset($res['amount']) ? $res['amount'] / 100 : 0.0,
            'order_id' => $res['order_id'] ?? '',
        ];
    }

    private function call(string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init(self::API . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERPWD        => Env::get('RAZORPAY_KEY_ID') . ':' . Env::get('RAZORPAY_KEY_SECRET'),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_CUSTOMREQUEST  => $method,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        curl_close($ch);
        $data = json_decode((string) $resp, true);
        return is_array($data) ? $data : [];
    }
}
