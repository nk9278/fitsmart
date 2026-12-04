<?php
declare(strict_types=1);

/** Shared layout for the public website, billing portal and legal pages. */
if (!defined('FITSMART_ROOT')) {
    require dirname(__DIR__) . '/core/bootstrap.php';
}

function site_head(string $title, string $desc = '', bool $index = true, string $extraHead = ''): void
{
    $app = e(setting('app_name', 'FitSmart'));
    $canonical = e(app_url(ltrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/')));
    echo '<!DOCTYPE html><html lang="en" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>' . e($title) . '</title><meta name="description" content="' . e($desc) . '">' . ($index ? '<link rel="canonical" href="' . $canonical . '">' : '<meta name="robots" content="noindex,nofollow">') . '
<meta property="og:title" content="' . e($title) . '"><meta property="og:description" content="' . e($desc) . '"><meta property="og:type" content="website">
<link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<meta property="og:image" content="' . e(app_url('assets/brand/og-image.png')) . '"><meta property="og:url" content="' . $canonical . '"><meta name="twitter:card" content="summary_large_image">
<link href="' . e(app_url('assets/css/tokens.css')) . '" rel="stylesheet"><link href="' . e(app_url('assets/css/site.css')) . '" rel="stylesheet">' . $extraHead;
    brand_head(app_url('assets/'));
    echo '</head><body><header class="s-header"><div class="s-wrap s-nav">' . brand_logo(app_url('assets/'), app_url('')) . '
<nav><a href="' . e(app_url('#features')) . '">Features</a><a href="' . e(app_url('#pricing')) . '">Pricing</a><a href="' . e(app_url('billing/')) . '">Trainer login</a>' . theme_toggle() . '<a class="s-btn" href="' . e(app_url('trial.php')) . '">Start free trial</a></nav></div></header><main>';
}

function site_foot(): void
{
    $app = e(setting('app_name', 'FitSmart'));
    echo '</main><footer class="s-footer"><div class="s-wrap s-foot"><div><div class="s-brand">' . brand_logo(app_url('assets/')) . '</div>
<p class="muted">Simple software for wellness and nutrition coaches. ' . $app . ' is an independent product and is not affiliated with any nutrition or MLM brand.</p></div>
<div class="s-links"><a href="' . e(app_url('privacy.php')) . '">Privacy policy</a><a href="' . e(app_url('terms.php')) . '">Terms</a><a href="' . e(app_url('delete-account.php')) . '">Delete account</a><a href="' . e(app_url('support.php')) . '">Support</a></div></div>
<div class="s-wrap muted small" style="padding-bottom:24px">&copy; ' . date('Y') . ' ' . $app . '. Calorie numbers in the app are AI estimates, not medical advice.</div></footer></body></html>';
}
