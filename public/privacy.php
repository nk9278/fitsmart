<?php
declare(strict_types=1);
require __DIR__ . '/_site.php';
$app = e(setting('app_name', 'FitSmart'));
$owner = e(setting('owner_legal_name', setting('app_name', 'FitSmart')));
$email = e(setting('support_email', ''));
$phone = e(setting('support_phone', ''));
site_head("Privacy policy - $app", "How $app collects, uses and protects personal and health data.");
?>
<div class="legal">
<h1>Privacy policy</h1>
<p class="muted">Version <?= e(setting('policy_version', '2026-11')) ?>. This policy explains how <?= $owner ?> ("we") handles data in the <?= $app ?> app, website and billing portal. Please have this policy reviewed by your lawyer before launch.</p>

<h2>Who controls the data</h2>
<p>For trainee data, your trainer (the wellness centre) decides why and how it is used, and we process it on their behalf. For trainer accounts and billing, we decide how the data is used. This follows India's Digital Personal Data Protection Act, 2023.</p>

<h2>What we collect</h2>
<ul>
<li><b>Account:</b> mobile number, name, centre name, city, address, email (trainers), GSTIN (optional).</li>
<li><b>Health and fitness (trainees):</b> gender, date of birth, height, weight and body measurements, goals, meals and photos of meals, water intake, calorie targets, shake attendance.</li>
<li><b>Body progress photos:</b> only if your trainer adds them with your consent. These are private and never sent to AI.</li>
<li><b>Payments (trainers):</b> plan, amount, invoice details. Card and UPI details are handled by the payment gateway; we never see them.</li>
<li><b>Device:</b> device name, platform, app notification token, IP address and crash logs, used for security and to keep the app working.</li>
</ul>

<h2>How we use it</h2>
<ul><li>To run the service for your centre: tracking meals, shakes, packages, progress and reminders.</li>
<li>To estimate meal calories from photos (only if you allow it).</li><li>To bill trainers and issue GST invoices.</li><li>To keep accounts secure and prevent misuse.</li></ul>
<p>We do not sell personal data and do not use health data for advertising.</p>

<h2>AI meal analysis (third-party processor)</h2>
<p>If you turn on photo analysis, the meal photo (resized, with location and camera data removed) and the meal type are sent to Anthropic (Claude AI) to estimate food items and calories. Your name, phone number and other details are not sent. Results are estimates, not medical advice. You can turn this off in the app at any time and add meals manually.</p>

<h2>Other processors</h2>
<p>Hosting provider (servers in India where available), SMS provider (OTP), payment gateway (trainer subscriptions), Google Firebase (push notifications) and YouTube (tutorial videos your trainer shares).</p>

<h2>Consent and age</h2>
<p>Trainees give consent at first login, with separate choices for health data, AI photo analysis and body photos. You can withdraw consent in the app under Me → Privacy. The app is only for people aged 18 and above.</p>

<h2>Retention</h2>
<p>Data is kept while your account is active. When you delete your account, personal and health data and photos are deleted within 30 days (after a 7-day window to cancel). Billing records are kept, without health data, as required by GST law. OTP records are kept for 30 days, technical logs for up to 180 days. Original meal photos are reduced to small thumbnails after 90 days.</p>

<h2>Your rights</h2>
<p>You can see and download your data (Me → Privacy → Download my data), correct it, withdraw consent, and delete your account in the app or at <a href="delete-account.php">delete-account</a>. </p>

<h2>Security</h2>
<p>Data is encrypted in transit (HTTPS). PINs and OTPs are stored only as one-way hashes. Each centre can see only its own trainees. Backups are encrypted.</p>

<h2>Grievance officer</h2>
<p>For any privacy question or complaint, contact our Grievance Officer at <?= $email ?: '[add email]' ?><?= $phone ? ' / ' . $phone : '' ?>. We reply within 7 days and resolve within 30 days.</p>
</div>
<?php site_foot();
