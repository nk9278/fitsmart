<?php
declare(strict_types=1);

/**
 * FitSmart REST API v1 entry point.
 * URL: https://<domain>/api/v1/<endpoint>
 */
require dirname(__DIR__, 2) . '/core/bootstrap.php';

header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

if (Request::method() === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = preg_replace('#^.*?/api/v1#', '', $uri);
if ($path === $uri) {
    $path = (string) ($_GET['__path'] ?? '/');
}

$r = new Router();
require FITSMART_ROOT . '/api/routes.php';

try {
    $r->dispatch(Request::method(), $path);
} catch (ApiException $e) {
    Response::error($e);
} catch (Throwable $e) {
    error_log('[API] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Response::error(new ApiException('SERVER_ERROR', app_debug() ? $e->getMessage() : 'Something went wrong. Please try again.', 500));
}
