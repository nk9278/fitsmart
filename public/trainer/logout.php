<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/core/bootstrap.php';

// Ends the web dashboard session (the mobile app stays logged in).
$tok = (string) ($_COOKIE[Request::WEB_COOKIE] ?? '');
if ($tok !== '' && preg_match('/^[A-Za-z0-9]+$/', $tok)) {
    DB::run("UPDATE auth_tokens SET revoked_at = NOW() WHERE token_hash = ? AND platform = 'web'", [hash('sha256', $tok)]);
}
setcookie(Request::WEB_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict',
    'secure' => str_starts_with((string) Env::get('APP_URL'), 'https')]);
header('Location: ../admin/login.php');
exit;
