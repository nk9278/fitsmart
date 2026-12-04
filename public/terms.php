<?php
declare(strict_types=1);
require __DIR__ . '/_site.php';
$app = e(setting('app_name', 'FitSmart'));
site_head("Terms of use - $app", "Terms for using $app.");
?>
<div class="legal">
<h1>Terms of use</h1>
<p class="muted">Please have these terms reviewed by your lawyer before launch.</p>
<h2>The service</h2><p><?= $app ?> is software that helps wellness and nutrition coaches manage trainees, packages, daily shakes, income and progress. It is not a medical service.</p>
<h2>Not medical advice</h2><p>Calorie and nutrition numbers, including AI estimates from photos, are approximate and for general guidance only. They are not medical advice. Consult a doctor before making major diet changes, especially if you are pregnant, diabetic, have any medical condition, or are taking medication.</p>
<h2>Accounts</h2><p>Trainers create trainee accounts with the trainee's permission. You must be 18 or older. Keep your PIN private.</p>
<h2>Trainer responsibilities (data processing terms)</h2><p>Trainers must tell their trainees that their data is stored in <?= $app ?>, only add people who agree, use the data only to coach them, and not make medical or guaranteed weight-loss claims. Trainers must remove trainees who ask to leave.</p>
<h2>Plans and payments</h2><p>Trainer plans are billed monthly or yearly on our website. Prices include GST. Plans renew only when you pay. After expiry there is a short grace period, then the account becomes read-only until renewed. Upgrades are prorated; downgrades apply at renewal. Payments already made are not refundable except where required by law.</p>
<h2>Independence</h2><p><?= $app ?> is an independent product and is not affiliated with, endorsed by or connected to any nutrition company or brand.</p>
<h2>Liability</h2><p>The service is provided "as is". To the extent allowed by law, our liability is limited to the fees paid by the trainer in the last 3 months.</p>
<h2>Contact</h2><p>See <a href="support.php">Support</a>.</p>
</div>
<?php site_foot();
