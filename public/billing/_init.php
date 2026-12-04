<?php
declare(strict_types=1);

/** Web billing portal (trainer subscriptions). The mobile apps never sell or link here. */
require dirname(__DIR__, 2) . '/core/bootstrap.php';
require dirname(__DIR__) . '/_site.php';

session_name('fitsmart_billing');
session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    'secure' => str_starts_with((string) Env::get('APP_URL'), 'https'),
]);
session_start();
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

function billing_trainer(): ?array
{
    if (empty($_SESSION['bt_id']) || time() - ($_SESSION['bt_seen'] ?? 0) > 3600) {
        return null;
    }
    $_SESSION['bt_seen'] = time();
    $t = DB::one('SELECT t.*, u.phone FROM trainers t JOIN users u ON u.id = t.user_id WHERE t.id = ? AND t.deleted_at IS NULL', [$_SESSION['bt_id']]);
    if ($t) {
        PlanService::refreshStatus($t);
    }
    return $t;
}

function b_csrf(): string
{
    $_SESSION['bcsrf'] ??= random_token(16);
    return '<input type="hidden" name="_csrf" value="' . e($_SESSION['bcsrf']) . '">';
}

function b_csrf_check(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals((string) ($_SESSION['bcsrf'] ?? ''), (string) ($_POST['_csrf'] ?? ''))) {
        http_response_code(419);
        exit('Session expired. Please go back and try again.');
    }
}
