<?php
declare(strict_types=1);
require __DIR__ . '/_site.php';
$app = setting('app_name', 'FitSmart');
$email = setting('support_email', '');
$phone = setting('support_phone', '');
site_head("Support - $app", "Get help with $app.");
?>
<div class="legal">
<h1>Support</h1>
<p>We're here to help trainers and trainees.</p>
<div class="card">
  <?php if ($phone): ?><p><b>Phone / WhatsApp:</b> <a href="https://wa.me/91<?= e(preg_replace('/\D/', '', $phone)) ?>"><?= e($phone) ?></a></p><?php endif; ?>
  <?php if ($email): ?><p><b>Email:</b> <a href="mailto:<?= e($email) ?>"><?= e($email) ?></a></p><?php endif; ?>
  <?php if (!$phone && !$email): ?><p class="muted">Add support phone and email in Owner panel → Settings.</p><?php endif; ?>
  <p class="muted small">Trainees: for questions about your package, shakes or diet, please contact your trainer first.</p>
</div>
<h2>Common questions</h2>
<p><b>I didn't get the OTP.</b> Wait 30 seconds and tap Resend. Make sure your trainer added the correct number.</p>
<p><b>I forgot my PIN.</b> On the PIN screen tap "Forgot PIN?" and log in with OTP.</p>
<p><b>The calorie number looks wrong.</b> Tap Edit before saving, or ask your trainer to correct it. AI numbers are estimates.</p>
<p><b>How do I renew my plan?</b> Trainers renew on the <a href="billing/">billing page</a>.</p>
</div>
<?php site_foot();
