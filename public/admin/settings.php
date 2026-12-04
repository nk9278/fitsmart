<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super']);

// Only these keys are editable here. SMS/OTP, gateway and AI keys live in .env on the server, never in this panel.
$fields = [
    'General'   => [
        'app_name' => 'App name', 'support_phone' => 'Support phone', 'support_email' => 'Support email',
        'policy_version' => 'Privacy policy version (changing asks users to accept again)',
        'min_app_version' => 'Minimum app version (older apps must update)', 'latest_app_version' => 'Latest app version',
        'force_update' => 'Force update (1 = yes)',
    ],
    'Billing'   => [
        'owner_legal_name' => 'Legal business name (on invoices)', 'owner_gstin' => 'Your GSTIN', 'owner_state_code' => 'Your GST state code',
        'owner_address' => 'Business address', 'invoice_prefix' => 'Invoice prefix', 'trial_days' => 'Free trial days',
        'grace_days' => 'Grace days after expiry', 'purge_after_days' => 'Delete data of expired trainers after (days)',
    ],
    'AI'        => [
        'ai_enabled' => 'AI photo analysis on (1) / off (0)', 'ai_model' => 'Claude model id', 'ai_price_in_per_m' => 'Input price per million tokens (USD)',
        'ai_price_out_per_m' => 'Output price per million tokens (USD)', 'usd_inr_rate' => 'USD to INR rate', 'ai_monthly_cap_inr' => 'Monthly AI cost cap per trainer (₹)',
        'member_ai_photos_per_day' => 'App users: food photo checks per day', 'member_ai_text_per_day' => 'App users: AI text checks per day',
        'member_ai_daily_budget_inr' => 'App users: total AI budget per day, all users (₹)',
    ],
    'Sessions'  => [
        'join_credit_inr' => 'Free credit when someone joins a club with the club code (₹)', 'join_credit_days' => 'Welcome credit can be used within (days)',
    ],
    'Nutrition' => [
        'calorie_floor_female' => 'Calorie floor - women', 'calorie_floor_male' => 'Calorie floor - men',
        'target_tolerance_pct' => 'Over-target tolerance %', 'shake_undo_days' => 'Shake undo allowed for (days)',
    ],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $changed = [];
    foreach ($fields as $group => $keys) {
        foreach ($keys as $k => $_) {
            if (array_key_exists($k, $_POST)) {
                $v = trim((string) $_POST[$k]);
                if ($v !== (string) setting($k, '')) {
                    $changed[$k] = $v;
                }
                Settings::set($k, $v, strtolower($group));
            }
        }
    }
    activity('admin', (int) $me['id'], 'settings_updated', 'settings', null, ['keys' => array_keys($changed)]);
    flash('Settings saved.');
    redirect('settings.php');
}
layout_start('Settings');
?>
<form method="post"><?= csrf_field() ?>
<div class="row g-3">
<?php foreach ($fields as $group => $keys): ?>
  <div class="col-xl-6"><div class="fm-card h-100"><div class="fw-bold mb-3"><?= e($group) ?></div>
  <?php foreach ($keys as $k => $label): ?>
    <label class="form-label small fw-semibold"><?= e($label) ?></label>
    <input name="<?= e($k) ?>" value="<?= e(setting($k, '')) ?>" class="form-control mb-3">
  <?php endforeach; ?>
  </div></div>
<?php endforeach; ?>
</div>
<button class="btn btn-fm mt-3">Save settings</button>
</form>
<?php layout_end();
