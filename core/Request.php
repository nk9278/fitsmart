<?php
declare(strict_types=1);

final class Request
{
    public const WEB_COOKIE = 'fs_web';

    private static ?array $json = null;

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function body(): array
    {
        if (self::$json === null) {
            $type = $_SERVER['CONTENT_TYPE'] ?? '';
            if (str_contains($type, 'application/json')) {
                $raw = file_get_contents('php://input') ?: '';
                $data = json_decode($raw, true);
                self::$json = is_array($data) ? $data : [];
            } else {
                self::$json = $_POST;
            }
        }
        return self::$json;
    }

    public static function input(string $key, mixed $default = null): mixed
    {
        $body = self::body();
        if (array_key_exists($key, $body)) {
            return is_string($body[$key]) ? trim($body[$key]) : $body[$key];
        }
        if (array_key_exists($key, $_GET)) {
            return is_string($_GET[$key]) ? trim($_GET[$key]) : $_GET[$key];
        }
        return $default;
    }

    public static function query(string $key, mixed $default = null): mixed
    {
        $v = $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return $_SERVER[$key] ?? null;
    }

    public static function bearer(): ?string
    {
        $h = self::header('Authorization') ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null);
        if ($h && preg_match('/^Bearer\s+([A-Za-z0-9]+)$/', trim($h), $m)) {
            return $m[1];
        }
        // Trainer web dashboard: the token sits in an HttpOnly cookie. It is used only when the page's own
        // script sends X-FS-Web (other sites cannot send that header here), so the cookie alone never acts.
        if (self::header('X-FS-Web') === '1' && !empty($_COOKIE[self::WEB_COOKIE]) && preg_match('/^[A-Za-z0-9]+$/', (string) $_COOKIE[self::WEB_COOKIE])) {
            return (string) $_COOKIE[self::WEB_COOKIE];
        }
        return null;
    }

    public static function file(string $key): ?array
    {
        $f = $_FILES[$key] ?? null;
        return ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) ? $f : null;
    }

    public static function page(): array
    {
        $page = max(1, (int) self::query('page', 1));
        $per = (int) self::query('per_page', 20);
        $per = in_array($per, [10, 20, 25, 50, 100], true) ? $per : 20;
        return [$page, $per, ($page - 1) * $per];
    }
}
