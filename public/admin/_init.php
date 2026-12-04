<?php
declare(strict_types=1);

/** Owner panel bootstrap: session, auth guard, CSRF, roles, layout helpers. */
require dirname(__DIR__, 2) . '/core/bootstrap.php';

session_name('fitsmart_admin');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/admin',
    'secure'   => str_starts_with((string) Env::get('APP_URL'), 'https'),
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

const ADMIN_IDLE_SECONDS = 1800;

function admin(): ?array
{
    static $a = false;
    if ($a === false) {
        $a = null;
        if (!empty($_SESSION['admin_id'])) {
            if (time() - ($_SESSION['last_seen'] ?? 0) > ADMIN_IDLE_SECONDS) {
                session_destroy();
                return null;
            }
            $_SESSION['last_seen'] = time();
            $a = DB::one("SELECT * FROM admins WHERE id = ? AND status = 'active'", [$_SESSION['admin_id']]);
        }
    }
    return $a;
}

function require_admin(array $roles = ['super', 'finance', 'support']): array
{
    $a = admin();
    if (!$a) {
        header('Location: login.php');
        exit;
    }
    if (!in_array($a['role'], $roles, true)) {
        http_response_code(403);
        layout_start('No access');
        echo '<div class="fm-card">You do not have access to this page.</div>';
        layout_end();
        exit;
    }
    return $a;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = random_token(16);
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrf_token(), (string) ($_POST['_csrf'] ?? ''))) {
        http_response_code(419);
        exit('Session expired. Please go back and try again.');
    }
}

function flash(?string $msg = null, string $type = 'success'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function q(string $k, string $d = ''): string
{
    return trim((string) ($_GET[$k] ?? $d));
}

function pill(string $s): string
{
    return '<span class="pill pill-' . e($s) . '">' . e(ucfirst($s)) . '</span>';
}

function paginate(int $total, int $page, int $per): string
{
    $last = max(1, (int) ceil($total / $per));
    if ($last <= 1) {
        return '<div class="muted small mt-2">' . $total . ' records</div>';
    }
    $qs = $_GET;
    $html = '<div class="d-flex justify-content-between align-items-center mt-3"><div class="muted small">' . $total . ' records</div><div class="btn-group">';
    foreach ([['Prev', max(1, $page - 1)], ['Next', min($last, $page + 1)]] as [$l, $p]) {
        $qs['page'] = $p;
        $html .= '<a class="btn btn-ghost btn-sm" href="?' . e(http_build_query($qs)) . '">' . $l . '</a>';
    }
    return $html . '</div><div class="muted small">Page ' . $page . ' of ' . $last . '</div></div>';
}

function page_args(): array
{
    $page = max(1, (int) q('page', '1'));
    $per = in_array((int) q('per', '25'), [25, 50, 100], true) ? (int) q('per', '25') : 25;
    return [$page, $per, ($page - 1) * $per];
}

function per_select(): string
{
    $cur = (int) q('per', '25');
    $o = '';
    foreach ([25, 50, 100] as $n) {
        $o .= '<option value="' . $n . '"' . ($cur === $n ? ' selected' : '') . '>' . $n . ' / page</option>';
    }
    return '<div><select name="per" class="form-select">' . $o . '</select></div>';
}

/** Stream a CSV export (super/finance only), logged in activity. */
function csv_export(string $name, array $header, iterable $rows): never
{
    $a = admin();
    if (!$a || !in_array($a['role'], ['super', 'finance'], true)) {
        http_response_code(403);
        exit('Export is limited to super admin and finance.');
    }
    activity('admin', (int) $a['id'], 'export', $name);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header);
    foreach ($rows as $r) {
        fputcsv($out, array_values($r));
    }
    fclose($out);
    exit;
}

function nav_link(string $href, string $label, string $icon): string
{
    $cur = basename($_SERVER['SCRIPT_NAME']);
    $active = $cur === $href || ($href === 'trainers.php' && $cur === 'trainer.php') ? ' active' : '';
    return '<a class="' . trim($active) . '" href="' . $href . '"><i class="bi bi-' . $icon . '"></i>' . e($label) . '</a>';
}

function layout_start(string $title, string $actions = ''): void
{
    $a = admin();
    $app = e(setting('app_name', 'FitSmart'));
    echo '<!DOCTYPE html><html lang="en" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>' . e($title) . ' - ' . $app . ' Owner</title><meta name="robots" content="noindex,nofollow">
<link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="../assets/css/tokens.css" rel="stylesheet"><link href="../assets/css/admin.css" rel="stylesheet">';
    brand_head('../assets/');
    echo '</head><body><div class="fm-shell">';
    if ($a) {
        $super = $a['role'] === 'super';
        $fin = in_array($a['role'], ['super', 'finance'], true);
        echo '<aside class="fm-side"><div class="fm-brand">' . brand_logo('../assets/', 'index.php') . '</div><nav class="fm-nav">'
            . nav_link('index.php', 'Dashboard', 'grid')
            . nav_link('trainers.php', 'Trainers', 'people')
            . nav_link('trainees.php', 'Trainees', 'person-badge')
            . nav_link('club-requests.php', 'Club requests', 'telephone-inbound')
            . '<div class="sec">Billing</div>'
            . nav_link('plans.php', 'Plans', 'layers')
            . nav_link('subscriptions.php', 'Subscriptions', 'arrow-repeat')
            . ($fin ? nav_link('payments.php', 'Payments', 'credit-card') : '')
            . ($fin ? nav_link('invoices.php', 'Invoices', 'receipt') : '')
            . ($fin ? nav_link('coupons.php', 'Coupons', 'ticket-perforated') : '')
            . '<div class="sec">Insights</div>'
            . nav_link('reports.php', 'Reports', 'graph-up')
            . nav_link('ai-usage.php', 'AI usage', 'cpu')
            . nav_link('videos.php', 'Videos', 'play-btn')
            . ($super ? nav_link('youtube.php', 'YouTube', 'youtube') : '')
            . '<div class="sec">Admin</div>'
            . nav_link('privacy-requests.php', 'Privacy requests', 'shield-lock')
            . ($super ? nav_link('settings.php', 'Settings', 'gear') : '')
            . ($super ? nav_link('admins.php', 'Admin users', 'person-gear') : '')
            . nav_link('activity.php', 'Activity log', 'clock-history')
            . nav_link('account.php', 'My account', 'person-circle')
            . '<a href="logout.php"><i class="bi bi-box-arrow-right"></i>Log out</a>'
            . '</nav></aside>';
    }
    echo '<main class="fm-main">'
        . '<div class="fm-mobile-brand mb-3">' . brand_logo('../assets/', 'index.php') . theme_toggle() . '</div>'
        . '<div class="fm-top"><h1>' . e($title) . '</h1><div class="fm-top-right">' . $actions . '<span class="fm-top-toggle">' . theme_toggle() . '</span></div></div>';
    if ($f = flash()) {
        echo '<div class="alert alert-' . ($f['type'] === 'error' ? 'danger' : 'success') . ' rounded-4">' . e($f['msg']) . '</div>';
    }
}

function layout_end(string $scripts = ''): void
{
    echo '</main></div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>';
    if ($scripts) {
        echo '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script><script src="../assets/js/chart-theme.js"></script>' . $scripts;
    }
    echo '</body></html>';
}

/** RFC 6238 TOTP (Google Authenticator compatible). */
function totp_verify(string $secretB32, string $code, int $window = 1): bool
{
    $secret = base32_decode($secretB32);
    $t = (int) floor(time() / 30);
    for ($i = -$window; $i <= $window; $i++) {
        $hash = hash_hmac('sha1', pack('N*', 0) . pack('N*', $t + $i), $secret, true);
        $o = ord($hash[19]) & 0xf;
        $val = ((ord($hash[$o]) & 0x7f) << 24 | (ord($hash[$o + 1]) & 0xff) << 16 | (ord($hash[$o + 2]) & 0xff) << 8 | (ord($hash[$o + 3]) & 0xff)) % 1000000;
        if (hash_equals(str_pad((string) $val, 6, '0', STR_PAD_LEFT), $code)) {
            return true;
        }
    }
    return false;
}

function base32_decode(string $b32): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $bits .= str_pad(decbin(strpos($alpha, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function base32_secret(): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = '';
    for ($i = 0; $i < 32; $i++) {
        $s .= $alpha[random_int(0, 31)];
    }
    return $s;
}

/** Encrypt/decrypt small secrets (TOTP) with APP_KEY. */
function secret_encrypt(string $plain): string
{
    $iv = random_bytes(16);
    $key = hash('sha256', (string) Env::get('APP_KEY'), true);
    return base64_encode($iv . openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv));
}

function secret_decrypt(?string $enc): ?string
{
    if (!$enc) {
        return null;
    }
    $raw = base64_decode($enc);
    $key = hash('sha256', (string) Env::get('APP_KEY'), true);
    $p = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr($raw, 0, 16));
    return $p === false ? null : $p;
}

csrf_check();
