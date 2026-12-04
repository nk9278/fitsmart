<?php
declare(strict_types=1);

function today(): string
{
    return date('Y-m-d');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function money(float|int|string|null $v): float
{
    return round((float) $v, 2);
}

function inr(float|int|string|null $v): string
{
    // Indian grouping: 1,00,000.00
    $v = round((float) $v, 2);
    $neg = $v < 0;
    $v = abs($v);
    $int = (string) floor($v);
    $dec = str_pad((string) round(($v - floor($v)) * 100), 2, '0', STR_PAD_LEFT);
    if (strlen($int) > 3) {
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $int = $rest . ',' . $last3;
    }
    return ($neg ? '-' : '') . '₹' . $int . ($dec !== '00' ? '.' . $dec : '');
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function random_token(int $bytes = 32): string
{
    return bin2hex(random_bytes($bytes));
}

function normalize_phone(?string $phone): ?string
{
    $digits = preg_replace('/\D+/', '', (string) $phone);
    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 11 && $digits[0] === '0') {
        $digits = substr($digits, 1);
    }
    return preg_match('/^[6-9]\d{9}$/', $digits) ? $digits : null;
}

function mask_phone(string $phone): string
{
    return substr($phone, 0, 2) . 'xxxxxx' . substr($phone, -2);
}

function setting(string $key, ?string $default = null): ?string
{
    return Settings::get($key, $default);
}

function activity(string $actorType, ?int $actorId, string $action, ?string $entity = null, ?int $entityId = null, array $meta = []): void
{
    try {
        DB::insert('activity_logs', [
            'actor_type' => $actorType,
            'actor_id'   => $actorId,
            'action'     => $action,
            'entity'     => $entity,
            'entity_id'  => $entityId,
            'meta'       => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
            'ip'         => client_ip(),
        ]);
    } catch (Throwable $e) {
        error_log('activity log failed: ' . $e->getMessage());
    }
}

function client_ip(): string
{
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return substr((string) $ip, 0, 45);
}

function age_from_dob(?string $dob): ?int
{
    if (!$dob) {
        return null;
    }
    return (int) (new DateTime($dob))->diff(new DateTime('today'))->y;
}

/** Indian financial year label for a date, e.g. 2026-27 */
function financial_year(?string $date = null): string
{
    $ts = strtotime($date ?? today());
    $y = (int) date('Y', $ts);
    $start = ((int) date('n', $ts) >= 4) ? $y : $y - 1;
    return $start . '-' . substr((string) ($start + 1), -2);
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function app_url(string $path = ''): string
{
    return rtrim((string) Env::get('APP_URL', ''), '/') . '/' . ltrim($path, '/');
}

/* ---------- Brand: logo, favicons, light/dark switch ---------- */

/** Head tags: favicons and the no-flash theme script. $assets is the assets URL prefix ending in "/". */
function brand_head(string $assets): void
{
    $a = e($assets);
    echo '<link rel="icon" href="' . $a . 'brand/favicon.ico" sizes="any">'
        . '<link rel="icon" type="image/png" sizes="32x32" href="' . $a . 'brand/favicon-32.png">'
        . '<link rel="apple-touch-icon" href="' . $a . 'brand/apple-touch-icon.png">'
        . '<meta name="theme-color" content="#FFFFFF">'
        // White theme only: clear any old dark choice saved in the browser.
        . '<script>document.documentElement.dataset.theme="light";try{localStorage.removeItem("fs-theme")}catch(e){}</script>';
}

/** Theme-aware logo. $variant: "full" (mark + name) or "mark" (icon only). */
function brand_logo(string $assets, string $href = '', string $variant = 'full', string $alt = ''): string
{
    $a = e($assets);
    $alt = e($alt !== '' ? $alt : (string) setting('app_name', 'FitSmart'));
    $base = $variant === 'mark' ? 'mark' : 'logo';
    $imgs = '<img class="on-light" src="' . $a . 'brand/' . $base . '-on-light.png" alt="' . $alt . '">'
        . '<img class="on-dark" src="' . $a . 'brand/' . $base . '-on-dark.png" alt="" aria-hidden="true">';
    return $href !== ''
        ? '<a class="fs-logo" href="' . e($href) . '">' . $imgs . '</a>'
        : '<span class="fs-logo">' . $imgs . '</span>';
}

/** The site is white-theme only, so the theme switch is no longer shown. */
function theme_toggle(): string
{
    return '';
}

/** True only on a developer machine (APP_ENV=development or local), never on a public domain. */
function is_dev_env(): bool
{
    return in_array((string) Env::get('APP_ENV', 'development'), ['development', 'local'], true);
}

/** Show PHP errors and technical messages? Off on any public domain unless APP_DEBUG=1. */
function app_debug(): bool
{
    $flag = Env::get('APP_DEBUG');
    return ($flag !== null && $flag !== '') ? $flag === '1' : is_dev_env();
}
