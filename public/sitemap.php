<?php
declare(strict_types=1);
require dirname(__DIR__) . '/core/bootstrap.php';
header('Content-Type: application/xml; charset=utf-8');
$pages = ['' => '1.0', 'trial.php' => '0.9', 'privacy.php' => '0.3', 'terms.php' => '0.3', 'support.php' => '0.4', 'delete-account.php' => '0.2', 'get-app.php' => '0.6'];
echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
foreach ($pages as $p => $prio) {
    echo '<url><loc>' . htmlspecialchars(app_url($p)) . '</loc><priority>' . $prio . '</priority></url>';
}
echo '</urlset>';
