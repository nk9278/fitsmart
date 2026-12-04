<?php
declare(strict_types=1);

/**
 * Trainer subscription payments (web billing portal only - never inside the mobile app).
 * Driver: mock (development) or razorpay (live).
 */
final class PaymentService
{
    public static function driver(): PaymentDriver
    {
        return match (Env::get('PAYMENT_DRIVER', 'mock')) {
            'razorpay' => new PayRazorpay(),
            default    => new PayMock(),
        };
    }

    /** Create an order row + gateway order. Returns payment row. */
    public static function createOrder(array $trainer, array $plan, string $cycle, ?string $couponCode = null): array
    {
        $quote = PlanService::quote($trainer, $plan, $cycle, $couponCode);
        if ($quote['amount'] <= 0) {
            throw new ApiException('VALIDATION_FAILED', 'Nothing to pay for this plan.', 422);
        }
        $orderNo = 'FS' . date('ymd') . strtoupper(substr(random_token(4), 0, 6));
        $driver = self::driver();
        $paymentId = DB::insert('payments', [
            'trainer_id'      => $trainer['id'],
            'order_no'        => $orderNo,
            'plan_id'         => $plan['id'],
            'billing_cycle'   => $cycle,
            'purpose'         => $quote['purpose'],
            'amount'          => $quote['amount'],
            'prorated_credit' => $quote['prorated_credit'],
            'coupon_id'       => $quote['coupon_id'],
            'gateway'         => $driver->name(),
            'status'          => 'created',
        ]);
        $gatewayOrderId = $driver->createOrder($orderNo, $quote['amount'], ['trainer_id' => $trainer['id']]);
        DB::update('payments', ['gateway_order_id' => $gatewayOrderId], 'id = :id', ['id' => $paymentId]);
        return DB::one('SELECT * FROM payments WHERE id = ?', [$paymentId]);
    }

    /**
     * Mark a payment paid after server-side verification. Idempotent:
     * a repeated webhook or redirect never extends the plan twice.
     */
    public static function markPaid(string $gateway, string $gatewayOrderId, string $gatewayPaymentId, float $amount): ?array
    {
        return DB::tx(static function () use ($gateway, $gatewayOrderId, $gatewayPaymentId, $amount) {
            $pay = DB::one('SELECT * FROM payments WHERE gateway = ? AND gateway_order_id = ? FOR UPDATE', [$gateway, $gatewayOrderId]);
            if (!$pay) {
                return null;
            }
            if ($pay['status'] === 'paid') {
                return $pay; // already processed
            }
            if (abs(money($pay['amount']) - money($amount)) > 0.009) {
                DB::update('payments', ['status' => 'failed'], 'id = :id', ['id' => $pay['id']]);
                activity('system', null, 'payment_amount_mismatch', 'payments', (int) $pay['id'], ['expected' => $pay['amount'], 'got' => $amount]);
                return null;
            }
            DB::update('payments', [
                'status'             => 'paid',
                'gateway_payment_id' => $gatewayPaymentId,
                'paid_at'            => now(),
            ], 'id = :id', ['id' => $pay['id']]);
            $pay = DB::one('SELECT * FROM payments WHERE id = ?', [$pay['id']]);
            PlanService::applyPaidPayment($pay);
            return DB::one('SELECT * FROM payments WHERE id = ?', [$pay['id']]);
        });
    }

    public static function markFailed(string $gateway, string $gatewayOrderId): void
    {
        DB::run("UPDATE payments SET status = 'failed' WHERE gateway = ? AND gateway_order_id = ? AND status = 'created'", [$gateway, $gatewayOrderId]);
    }
}
