<?php
declare(strict_types=1);

/**
 * FitSmart bootstrap: loads .env, config, autoloader, error handling, timezone.
 * Every public entry file requires this.
 */

define('FITSMART_ROOT', dirname(__DIR__));
define('STORAGE_PATH', FITSMART_ROOT . '/storage');

date_default_timezone_set('Asia/Kolkata');
mb_internal_encoding('UTF-8');

require_once FITSMART_ROOT . '/core/Env.php';
Env::load(FITSMART_ROOT . '/.env');

spl_autoload_register(static function (string $class): void {
    foreach (['core', 'services', 'services/drivers', 'api/controllers'] as $dir) {
        $file = FITSMART_ROOT . '/' . $dir . '/' . $class . '.php';
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});

require_once FITSMART_ROOT . '/core/helpers.php';

$isProd = Env::get('APP_ENV', 'development') === 'production';
error_reporting(E_ALL);
ini_set('display_errors', app_debug() ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', STORAGE_PATH . '/logs/php-error.log');

// Mock drivers must never run in production.
if ($isProd) {
    foreach (['SMS_DRIVER', 'PAYMENT_DRIVER', 'AI_DRIVER'] as $k) {
        if (Env::get($k, 'mock') === 'mock') {
            error_log("FitSmart: $k is 'mock' in production. Refusing to start.");
            http_response_code(503);
            header('Content-Type: application/json');
            echo json_encode(['status' => false, 'error' => ['code' => 'MAINTENANCE', 'message' => 'Service is being configured. Please try again later.']]);
            exit;
        }
    }
}
