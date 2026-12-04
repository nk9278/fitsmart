<?php
declare(strict_types=1);

interface PaymentDriver
{
    public function name(): string;

    /** Returns gateway order id. */
    public function createOrder(string $orderNo, float $amount, array $notes = []): string;

    /** Verify the checkout callback signature (client redirect). */
    public function verifyCheckout(array $data): bool;

    /** Verify webhook signature over the raw body. */
    public function verifyWebhook(string $rawBody, ?string $signature): bool;

    /** Server-side status fetch: returns ['status'=>'captured'|'failed'|..., 'amount'=>float, 'order_id'=>string] */
    public function fetchPayment(string $gatewayPaymentId): array;
}
