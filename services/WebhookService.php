<?php
declare(strict_types=1);

/** Stores every gateway webhook once (unique event id) and processes it idempotently. */
final class WebhookService
{
    /** Returns the webhook_events row id, or null if it was a duplicate. */
    public static function record(string $gateway, string $rawBody, bool $signatureOk): ?int
    {
        $data = json_decode($rawBody, true) ?: [];
        $eventId = (string) ($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? $data['id'] ?? $data['event_id'] ?? hash('sha256', $rawBody));
        try {
            return DB::insert('webhook_events', [
                'gateway'      => $gateway,
                'event_id'     => substr($eventId, 0, 120),
                'event_type'   => substr((string) ($data['event'] ?? ''), 0, 80),
                'payload'      => $rawBody,
                'signature_ok' => $signatureOk ? 1 : 0,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                return null; // duplicate delivery
            }
            throw $e;
        }
    }

    public static function process(string $gateway, int $eventRowId): string
    {
        $ev = DB::one('SELECT * FROM webhook_events WHERE id = ?', [$eventRowId]);
        if (!$ev || !(int) $ev['signature_ok']) {
            return 'ignored (bad signature)';
        }
        $data = json_decode($ev['payload'], true) ?: [];
        $type = (string) ($data['event'] ?? '');
        $entity = $data['payload']['payment']['entity'] ?? [];
        $result = 'ignored';

        if ($type === 'payment.captured' && !empty($entity['order_id'])) {
            // Never trust the webhook body alone: confirm with the gateway server.
            $info = PaymentService::driver()->fetchPayment((string) $entity['id']);
            if ($info['status'] === 'captured' && $info['order_id'] === $entity['order_id']) {
                $pay = PaymentService::markPaid($gateway, (string) $entity['order_id'], (string) $entity['id'], (float) $info['amount']);
                $result = $pay ? 'paid ' . $pay['order_no'] : 'order not found or amount mismatch';
            } else {
                $result = 'gateway status ' . $info['status'];
            }
        } elseif ($type === 'payment.failed' && !empty($entity['order_id'])) {
            PaymentService::markFailed($gateway, (string) $entity['order_id']);
            $result = 'marked failed';
        }
        DB::update('webhook_events', ['processed_at' => now(), 'result' => substr($result, 0, 255)], 'id = :id', ['id' => $eventRowId]);
        return $result;
    }
}
