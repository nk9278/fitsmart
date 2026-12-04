<?php
declare(strict_types=1);
require __DIR__ . '/_site.php';

$app = setting('app_name', 'FitSmart');
$plans = DB::all('SELECT * FROM plans WHERE is_active = 1 AND is_trial = 0 ORDER BY sort_order');
$trialDays = (int) setting('trial_days', '14');
$faq = [
    ['Who is ' . $app . ' for?', 'Wellness and nutrition coaches who run a training centre or club and guide clients on weight loss and healthy living.'],
    ['Do my clients pay anything?', 'No. Trainee logins are always free. You choose a plan based on how many active trainees you have.'],
    ['How does the AI calorie check work?', 'Your trainee takes a photo of the meal. Our AI estimates the food items and calories in a few seconds. Numbers are estimates, not medical advice, and you can correct them.'],
    ['Can I track the daily shake and package balance?', 'Yes. Tick the shake in one tap and the amount is deducted from the trainee\'s prepaid package automatically. You see low balances and packages ending soon on your home screen.'],
    ['Is my clients\' data private?', 'Yes. Only you can see your trainees\' details. Data is encrypted in transit, and trainees can delete their account at any time.'],
    ['Do you offer a free trial?', "Yes, $trialDays days free for up to 5 trainees. No card needed."],
];
$schema = [
    '@context' => 'https://schema.org',
    '@graph'   => [
        ['@type' => 'SoftwareApplication', 'name' => $app, 'applicationCategory' => 'HealthApplication', 'operatingSystem' => 'Android, iOS',
         'description' => 'Client management app for wellness and nutrition coaches: AI calorie photos, shake tracking, packages and income.',
         'offers' => array_map(static fn($p) => ['@type' => 'Offer', 'name' => $p['name'], 'price' => (string) $p['price_monthly'], 'priceCurrency' => 'INR'], $plans)],
        ['@type' => 'FAQPage', 'mainEntity' => array_map(static fn($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]], $faq)],
    ],
];
site_head(
    "$app - Wellness coach app with AI calorie tracking | Lucknow, India",
    "$app helps wellness and nutrition coaches manage trainees, track daily shakes and package balance, record income and check meal calories from a photo with AI. Free $trialDays-day trial.",
    true,
    '<script type="application/ld+json">' . json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>'
);
?>
<div class="s-wrap hero">
  <div>
    <div class="pill" style="margin-bottom:14px">For wellness &amp; nutrition coaches</div>
    <h1>Run your wellness centre from one simple app</h1>
    <p>Add trainees, tick daily shakes, track package balance and income, and let AI estimate meal calories from a photo. Your clients get a beautiful app to log meals and see progress.</p>
    <div class="row"><a class="s-btn" href="trial.php">Start <?= $trialDays ?>-day free trial</a><a class="s-btn ghost" href="#pricing">See pricing</a></div>
    <p class="small muted">No card needed · Trainee logins are free · Made in Lucknow</p>
  </div>
  <div class="phone" aria-hidden="true"><div class="scr">
    <div class="muted small">Today</div><div style="font-weight:800;font-size:18px">Hi Priya 👋</div>
    <div class="ring"><div>1,240<br><span style="font-size:13px;color:#9BA59E;font-weight:600">of 1,600 kcal</span></div></div>
    <div class="bars">
      <div class="small">Protein</div><div class="bar"><i style="width:62%;background:#3B82F6"></i></div>
      <div class="small">Carbs</div><div class="bar"><i style="width:74%;background:#EAB308"></i></div>
      <div class="small">Fat</div><div class="bar"><i style="width:48%;background:#EC4899"></i></div>
    </div>
    <div style="margin-top:18px;background:#1B1D1B;border-radius:16px;padding:14px"><div class="small" style="color:#9BA59E">Package balance</div><div style="font-weight:800;font-size:17px">₹3,250 · 13 shakes left</div></div>
  </div></div>
</div>

<section class="blk" id="features"><div class="s-wrap">
  <h2>Everything a coach needs, nothing extra</h2><p class="muted">Built with Indian wellness centres. Works on budget phones and slow internet.</p>
  <div class="grid3">
    <div class="card"><div class="icon">📸</div><h3>AI calorie photos</h3><p class="muted">Trainees snap a meal; AI estimates items, calories, protein, carbs and fat in seconds. You can correct any number.</p></div>
    <div class="card"><div class="icon">✅</div><h3>One-tap shake tracking</h3><p class="muted">Tick today's shake and the price is deducted from the prepaid package. Undo in 5 seconds if you tap by mistake.</p></div>
    <div class="card"><div class="icon">💰</div><h3>Packages &amp; income</h3><p class="muted">Record package fees, top-ups and expenses. See income by day, week or month with clear charts.</p></div>
    <div class="card"><div class="icon">📈</div><h3>Progress charts</h3><p class="muted">Weight trend, calories vs target, body measurements and consistency, for every trainee.</p></div>
    <div class="card"><div class="icon">🏆</div><h3>Challenges &amp; leads</h3><p class="muted">Run 21-day challenges with a leaderboard and follow up on trial clients until they join.</p></div>
    <div class="card"><div class="icon">🎥</div><h3>Tutorial videos</h3><p class="muted">Share diet and exercise videos with all or selected trainees and see who watched.</p></div>
  </div>
</div></section>

<section class="blk" id="pricing"><div class="s-wrap">
  <h2>Simple pricing</h2><p class="muted">Pay only for active trainees. GST included. Annual plans get 2 months free.</p>
  <div class="plans">
    <?php foreach ($plans as $i => $p): ?>
    <div class="card plan <?= $i === 0 ? 'best' : '' ?>"><div class="muted small"><?= (int) $p['min_trainees'] ?>-<?= (int) $p['max_trainees'] ?> active trainees</div><h3><?= e($p['name']) ?></h3>
      <div class="price"><?= e(inr($p['price_monthly'])) ?><small>/month</small></div><div class="muted small">or <?= e(inr($p['price_annual'])) ?>/year</div>
      <p></p><a class="s-btn" href="trial.php" style="display:block;text-align:center">Start free trial</a></div>
    <?php endforeach; ?>
  </div>
  <p class="muted small">Need more than 100 trainees? <a href="support.php">Talk to us</a>.</p>
</div></section>

<section class="blk faq"><div class="s-wrap" style="max-width:820px">
  <h2>Questions</h2>
  <?php foreach ($faq as [$qq, $aa]): ?><details><summary><?= e($qq) ?></summary><p class="muted"><?= e($aa) ?></p></details><?php endforeach; ?>
</div></section>
<?php site_foot();
