<?php
declare(strict_types=1);

final class Response
{
    /** Last JSON body sent, used by the idempotency layer. */
    public static ?string $lastBody = null;
    public static int $lastStatus = 200;

    public static function json(array $payload, int $status = 200): void
    {
        self::$lastStatus = $status;
        self::$lastBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo self::$lastBody;
    }

    public static function ok(mixed $data = null, string $message = 'OK', array $meta = []): void
    {
        $payload = ['status' => true, 'message' => $message, 'data' => $data];
        if ($meta) {
            $payload['meta'] = $meta;
        }
        self::json($payload);
    }

    public static function paged(array $items, int $total, int $page, int $perPage): void
    {
        self::ok($items, 'OK', [
            'page'      => $page,
            'per_page'  => $perPage,
            'total'     => $total,
            'last_page' => max(1, (int) ceil($total / max(1, $perPage))),
        ]);
    }

    public static function error(ApiException $e): void
    {
        $err = ['code' => $e->errorCode, 'message' => $e->getMessage()];
        if ($e->fields) {
            $err['fields'] = $e->fields;
        }
        if ($e->extra) {
            $err = array_merge($err, $e->extra);
        }
        self::json(['status' => false, 'error' => $err], $e->httpStatus);
    }
}
