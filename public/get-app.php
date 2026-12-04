<?php
declare(strict_types=1);
require __DIR__ . '/_site.php';
$app = setting('app_name', 'FitSmart');
$play = setting('play_store_url', '');
$ios = setting('app_store_url', '');
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
// Smart redirect once store links exist
if ($play && stripos($ua, 'Android') !== false) {
    redirect_to($play);
}
if ($ios && preg_match('/iPhone|iPad/i', $ua)) {
    redirect_to($ios);
}
function redirect_to(string $u): never
{
    header('Location: ' . $u);
    exit;
}
site_head("Get the $app app", "Download $app for Android and iPhone.");
?>
<div class="form card" style="text-align:center">
  <h2 style="margin-top:0">Get the <?= e($app) ?> app</h2>
  <p class="muted">Log in with the mobile number your trainer registered and the OTP you receive.</p>
  <div class="row" style="justify-content:center">
    <?php if ($play): ?><a class="s-btn" href="<?= e($play) ?>">Google Play</a><?php endif; ?>
    <?php if ($ios): ?><a class="s-btn" href="<?= e($ios) ?>">App Store</a><?php endif; ?>
    <?php if (!$play && !$ios): ?><p class="muted">The app will be available on Google Play and the App Store soon.</p><?php endif; ?>
  </div>
</div>
<?php site_foot();
