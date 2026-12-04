<?php
declare(strict_types=1);

/** Payment gateway webhook. URL: https://<domain>/billing/webhook.php */
require dirname(__DIR__, 2) . '/core/bootstrap.php';
header('X-Robots-Tag: noindex');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    exit;
}
$raw = (string) file_get_contents('php://input');
$driver = PaymentService::driver();
$sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? null;
$valid = $driver->verifyWebhook($raw, $sig);

try {
    $id = WebhookService::record($driver->name(), $raw, $valid);
    if ($id === null) {
        http_response_code(200);
        echo 'duplicate';
        exit;
    }
    if (!$valid) {
        http_response_code(400);
        echo 'bad signature';
        exit;
    }
    echo WebhookService::process($driver->name(), $id);
} catch (Throwable $e) {
    error_log('[webhook] ' . $e->getMessage());
    http_response_code(500); // gateway will retry
    echo 'error';
}
