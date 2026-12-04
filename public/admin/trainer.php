<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin();

$id = (int) ($_GET['id'] ?? 0);
$t = $id ? DB::one('SELECT t.*, u.phone FROM trainers t JOIN users u ON u.id = t.user_id WHERE t.id = ?', [$id]) : null;
if ($id && !$t) {
    redirect('trainers.php');
}
$plans = DB::all('SELECT * FROM plans WHERE is_active = 1 ORDER BY sort_order');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'save';
    try {
        if ($action === 'save') {
            $d = Validator::make($_POST, [
                'name' => 'required|string|min:2|max:100', 'center_name' => 'required|string|min:2|max:150',
                'phone' => 'required|phone', 'email' => 'nullable|email', 'address' => 'nullable|string|max:255',
                'city' => 'nullable|string|max:80', 'state_code' => 'nullable|string|min:2|max:2', 'pincode' => 'nullable|string|max:10',
                'gstin' => 'nullable|string|min:15|max:15', 'default_shake_price' => 'nullable|numeric|min:1|max:5000',
            ]);
            $fields = array_intersect_key($d, array_flip(['name', 'center_name', 'email', 'address', 'city', 'state_code', 'pincode', 'gstin', 'default_shake_price']));
            $fields = array_map(static fn($v) => $v === '' ? null : $v, $fields);
            $fields['default_shake_price'] ??= 250;
            if ($t) {
                if ($d['phone'] !== $t['phone']) {
                    if (DB::val('SELECT id FROM users WHERE phone = ? AND id <> ?', [$d['phone'], $t['user_id']])) {
                        throw ApiException::validation(['phone' => 'This phone number is already registered.']);
                    }
                    DB::update('users', ['phone' => $d['phone']], 'id = :id', ['id' => $t['user_id']]);
                }
                DB::update('trainers', $fields, 'id = :id', ['id' => $t['id']]);
                activity('admin', (int) $me['id'], 'trainer_updated', 'trainers', (int) $t['id']);
                flash('Trainer saved.');
                redirect('trainer.php?id=' . $t['id']);
            }
            $newId = DB::tx(static function () use ($d, $fields, $me) {
                $user = DB::one('SELECT * FROM users WHERE phone = ?', [$d['phone']]);
                if ($user && DB::val('SELECT id FROM trainers WHERE user_id = ?', [$user['id']])) {
                    throw ApiException::validation(['phone' => 'This number already has a trainer account.']);
                }
                $uid = $user ? (int) $user['id'] : DB::insert('users', ['phone' => $d['phone']]);
                do {
                    $code = strtoupper(substr(preg_replace('/[^A-Z]/i', '', $d['center_name']) . 'FIT', 0, 3)) . random_int(1000, 9999);
                } while (DB::val('SELECT id FROM trainers WHERE referral_code = ?', [$code]));
                $tid = DB::insert('trainers', $fields + ['user_id' => $uid, 'referral_code' => $code, 'signup_source' => 'admin', 'created_by_admin' => $me['id']]);
                PlanService::startTrial($tid);
                return $tid;
            });
            activity('admin', (int) $me['id'], 'trainer_created', 'trainers', $newId);
            flash('Trainer added with a free trial. They can log in to the app with OTP on ' . $d['phone'] . '.');
            redirect('trainer.php?id=' . $newId);
        }
        if (!$t) {
            redirect('trainers.php');
        }
        if ($action === 'manual_payment' && in_array($me['role'], ['super', 'finance'], true)) {
            $d = Validator::make($_POST, ['plan_id' => 'required|int', 'cycle' => 'required|string|in:monthly,annual', 'amount' => 'required|numeric|min:1', 'mode' => 'required|string|in:cash,upi,bank,cheque,other', 'note' => 'nullable|string|max:255']);
            $plan = DB::one('SELECT * FROM plans WHERE id = ? AND is_trial = 0', [$d['plan_id']]);
            if (!$plan) {
                throw ApiException::validation(['plan_id' => 'Choose a paid plan.']);
            }
            PlanService::recordManualPayment($t, $plan, $d['cycle'], (float) $d['amount'], $d['mode'], $d['note'] ?? null, (int) $me['id']);
            flash('Payment recorded and plan activated. Invoice created.');
        } elseif ($action === 'extend_trial') {
            $days = max(1, min(60, (int) ($_POST['days'] ?? 7)));
            DB::run("UPDATE trainers SET trial_ends_at = DATE_ADD(GREATEST(COALESCE(trial_ends_at, CURDATE()), CURDATE()), INTERVAL ? DAY), sub_status = IF(sub_end_date IS NULL, 'trial', sub_status) WHERE id = ?", [$days, $t['id']]);
            activity('admin', (int) $me['id'], 'trial_extended', 'trainers', (int) $t['id'], ['days' => $days]);
            flash("Trial extended by $days days.");
        } elseif ($action === 'block') {
            DB::update('trainers', ['sub_status' => 'blocked'], 'id = :id', ['id' => $t['id']]);
            Auth::revokeAll((int) $t['user_id']);
            activity('admin', (int) $me['id'], 'trainer_blocked', 'trainers', (int) $t['id']);
            flash('Trainer blocked and logged out.');
        } elseif ($action === 'unblock') {
            DB::update('trainers', ['sub_status' => 'expired'], 'id = :id', ['id' => $t['id']]);
            $tr = DB::one('SELECT * FROM trainers WHERE id = ?', [$t['id']]);
            PlanService::refreshStatus($tr);
            activity('admin', (int) $me['id'], 'trainer_unblocked', 'trainers', (int) $t['id']);
            flash('Trainer unblocked.');
        } elseif ($action === 'reset_pin') {
            DB::update('users', ['pin_hash' => null, 'pin_failed_count' => 0, 'pin_total_failed' => 0, 'locked_until' => null], 'id = :id', ['id' => $t['user_id']]);
            Auth::revokeAll((int) $t['user_id']);
            activity('admin', (int) $me['id'], 'pin_reset', 'trainers', (int) $t['id']);
            flash('PIN reset. The trainer will log in with OTP and set a new PIN.');
        } elseif ($action === 'revoke') {
            Auth::revokeAll((int) $t['user_id']);
            activity('admin', (int) $me['id'], 'sessions_revoked', 'trainers', (int) $t['id']);
            flash('All app sessions revoked.');
        }
    } catch (ApiException $e) {
        $errors = $e->fields ?: ['_' => $e->getMessage()];
        flash($e->getMessage() . ($e->fields ? ' ' . implode(' ', $e->fields) : ''), 'error');
    }
    if ($t) {
        redirect('trainer.php?id=' . $t['id']);
    }
}

$v = static fn(string $k) => e((string) ($_POST[$k] ?? $t[$k] ?? ''));
if (!$t) {
    layout_start('Add trainer');
    ?>
    <form method="post" class="fm-card" style="max-width:760px"><?= csrf_field() ?><input type="hidden" name="action" value="save">
      <div class="row g-3">
        <div class="col-md-6"><label class="form-label fw-semibold">Trainer name *</label><input name="name" value="<?= $v('name') ?>" class="form-control" required></div>
        <div class="col-md-6"><label class="form-label fw-semibold">Centre name *</label><input name="center_name" value="<?= $v('center_name') ?>" class="form-control" required></div>
        <div class="col-md-6"><label class="form-label fw-semibold">Mobile (login) *</label><input name="phone" value="<?= $v('phone') ?>" class="form-control" required inputmode="numeric" maxlength="10"></div>
        <div class="col-md-6"><label class="form-label fw-semibold">Email</label><input name="email" type="email" value="<?= $v('email') ?>" class="form-control"></div>
        <div class="col-12"><label class="form-label fw-semibold">Address</label><input name="address" value="<?= $v('address') ?>" class="form-control"></div>
        <div class="col-md-4"><label class="form-label fw-semibold">City</label><input name="city" value="<?= $v('city') ?>" class="form-control"></div>
        <div class="col-md-4"><label class="form-label fw-semibold">GST state code</label><input name="state_code" value="<?= $v('state_code') ?: '09' ?>" class="form-control" maxlength="2"></div>
        <div class="col-md-4"><label class="form-label fw-semibold">Pincode</label><input name="pincode" value="<?= $v('pincode') ?>" class="form-control"></div>
        <div class="col-md-6"><label class="form-label fw-semibold">GSTIN (optional)</label><input name="gstin" value="<?= $v('gstin') ?>" class="form-control" maxlength="15"></div>
        <div class="col-md-6"><label class="form-label fw-semibold">Default shake price (₹)</label><input name="default_shake_price" value="<?= $v('default_shake_price') ?: '250' ?>" class="form-control"></div>
      </div>
      <p class="muted small mt-3">The trainer starts on a <?= (int) setting('trial_days', '14') ?>-day free trial. Record a payment on the next screen to activate a paid plan.</p>
      <button class="btn btn-fm">Create trainer</button> <a href="trainers.php" class="btn btn-ghost">Cancel</a>
    </form>
    <?php
    layout_end();
    exit;
}

PlanService::refreshStatus($t);
$plan = PlanService::planOf($t);
$active = PlanService::activeTraineeCount((int) $t['id']);
$subs = DB::all('SELECT s.*, p.name plan_name FROM trainer_subscriptions s JOIN plans p ON p.id = s.plan_id WHERE s.trainer_id = ? ORDER BY s.id DESC LIMIT 20', [$t['id']]);
$pays = DB::all('SELECT * FROM payments WHERE trainer_id = ? ORDER BY id DESC LIMIT 20', [$t['id']]);
$invs = DB::all('SELECT id, invoice_no, total, issued_at FROM invoices WHERE trainer_id = ? ORDER BY id DESC LIMIT 20', [$t['id']]);
$trend = DB::all("SELECT DATE_FORMAT(joined_on, '%Y-%m') m, COUNT(*) v FROM trainees WHERE trainer_id = ? GROUP BY m ORDER BY m", [$t['id']]);
$ai = DB::all('SELECT DATE(created_at) d, COUNT(*) n, SUM(cost_inr) c FROM ai_requests WHERE trainer_id = ? AND created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) GROUP BY d ORDER BY d', [$t['id']]);
$aiMonth = (float) DB::val('SELECT COALESCE(SUM(cost_inr),0) FROM ai_requests WHERE trainer_id = ? AND created_at >= ?', [$t['id'], date('Y-m-01')]);
$end = $t['sub_end_date'] ?: $t['trial_ends_at'];

layout_start($t['center_name'], '<a href="trainers.php" class="btn btn-ghost">Back</a>');
?>
<div class="row g-3 mb-3">
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Status</div><div class="value"><?= pill($t['sub_status']) ?></div><div class="sub"><?= e($plan['name']) ?> plan, ends <?= $end ? e(date('d M Y', strtotime($end))) : '-' ?></div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Active trainees</div><div class="value"><?= $active ?> / <?= (int) $plan['max_trainees'] ?></div><div class="sub">Peak this cycle: <?= (int) $t['peak_trainees'] ?></div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">AI cost this month</div><div class="value"><?= e(inr($aiMonth)) ?></div><div class="sub">Meal photo analysis</div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Last active</div><div class="value" style="font-size:18px"><?= $t['last_active_at'] ? e(date('d M, h:i A', strtotime($t['last_active_at']))) : 'Never' ?></div><div class="sub">Club code <b><?= e($t['club_code'] ?: '-') ?></b> · Referral <?= e($t['referral_code']) ?></div></div></div>
</div>

<div class="row g-3">
  <div class="col-xl-7">
    <form method="post" class="fm-card mb-3"><?= csrf_field() ?><input type="hidden" name="action" value="save">
      <div class="fw-bold mb-3">Details</div>
      <div class="row g-3">
        <div class="col-md-6"><label class="form-label small fw-semibold">Trainer name</label><input name="name" value="<?= $v('name') ?>" class="form-control" required></div>
        <div class="col-md-6"><label class="form-label small fw-semibold">Centre name</label><input name="center_name" value="<?= $v('center_name') ?>" class="form-control" required></div>
        <div class="col-md-6"><label class="form-label small fw-semibold">Mobile (login)</label><input name="phone" value="<?= $v('phone') ?>" class="form-control" required></div>
        <div class="col-md-6"><label class="form-label small fw-semibold">Email</label><input name="email" value="<?= $v('email') ?>" class="form-control"></div>
        <div class="col-12"><label class="form-label small fw-semibold">Address</label><input name="address" value="<?= $v('address') ?>" class="form-control"></div>
        <div class="col-md-4"><label class="form-label small fw-semibold">City</label><input name="city" value="<?= $v('city') ?>" class="form-control"></div>
        <div class="col-md-2"><label class="form-label small fw-semibold">State code</label><input name="state_code" value="<?= $v('state_code') ?>" class="form-control" maxlength="2"></div>
        <div class="col-md-3"><label class="form-label small fw-semibold">Pincode</label><input name="pincode" value="<?= $v('pincode') ?>" class="form-control"></div>
        <div class="col-md-3"><label class="form-label small fw-semibold">Shake price ₹</label><input name="default_shake_price" value="<?= $v('default_shake_price') ?>" class="form-control"></div>
        <div class="col-md-6"><label class="form-label small fw-semibold">GSTIN</label><input name="gstin" value="<?= $v('gstin') ?>" class="form-control" maxlength="15"></div>
      </div>
      <button class="btn btn-fm mt-3">Save</button>
    </form>

    <div class="fm-card mb-3"><div class="fw-bold mb-2">Trainees added per month</div><div class="chart-box" style="height:220px"><canvas id="cTrend"></canvas></div></div>
    <div class="fm-card"><div class="fw-bold mb-2">AI photos per day (30 days)</div><div class="chart-box" style="height:220px"><canvas id="cAi"></canvas></div></div>
  </div>

  <div class="col-xl-5">
    <?php if (in_array($me['role'], ['super', 'finance'], true)): ?>
    <form method="post" class="fm-card mb-3"><?= csrf_field() ?><input type="hidden" name="action" value="manual_payment">
      <div class="fw-bold mb-1">Record offline payment</div><div class="small muted mb-3">Cash / UPI / bank received directly. Activates the plan and creates a GST invoice.</div>
      <div class="row g-2">
        <div class="col-6"><select name="plan_id" class="form-select"><?php foreach ($plans as $pl): if ((int) $pl['is_trial']) continue; ?><option value="<?= (int) $pl['id'] ?>" data-m="<?= e($pl['price_monthly']) ?>" data-a="<?= e($pl['price_annual']) ?>"><?= e($pl['name']) ?> (<?= (int) $pl['max_trainees'] ?>)</option><?php endforeach; ?></select></div>
        <div class="col-6"><select name="cycle" class="form-select"><option value="monthly">Monthly</option><option value="annual">Annual</option></select></div>
        <div class="col-6"><input name="amount" class="form-control" placeholder="Amount ₹ (incl. GST)" required></div>
        <div class="col-6"><select name="mode" class="form-select"><option value="upi">UPI</option><option value="cash">Cash</option><option value="bank">Bank transfer</option><option value="cheque">Cheque</option><option value="other">Other</option></select></div>
        <div class="col-12"><input name="note" class="form-control" placeholder="Reference / note"></div>
      </div>
      <button class="btn btn-fm mt-3" onclick="return confirm('Record this payment and activate the plan?')">Record payment</button>
    </form>
    <?php endif; ?>

    <div class="fm-card mb-3"><div class="fw-bold mb-3">Support actions</div>
      <div class="d-flex flex-wrap gap-2">
        <form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="action" value="extend_trial"><input name="days" value="7" class="form-control" style="width:70px"><button class="btn btn-ghost">Extend trial</button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reset_pin"><button class="btn btn-ghost" onclick="return confirm('Reset PIN?')">Reset PIN</button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="revoke"><button class="btn btn-ghost">Log out all devices</button></form>
        <?php if ($t['sub_status'] === 'blocked'): ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="unblock"><button class="btn btn-ghost">Unblock</button></form>
        <?php else: ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="block"><button class="btn btn-outline-danger" onclick="return confirm('Block this trainer? Their app becomes read-only.')">Block</button></form>
        <?php endif; ?>
      </div>
    </div>

    <div class="fm-card mb-3 p-0 overflow-auto"><div class="fw-bold p-3 pb-2">Plan history</div>
      <table class="fm-table"><tr><th>Plan</th><th>Period</th><th class="num">Amount</th><th>Status</th></tr>
      <?php foreach ($subs as $s): ?><tr><td><?= e($s['plan_name']) ?><div class="small muted"><?= e($s['source']) ?></div></td><td class="small"><?= e(date('d M y', strtotime($s['start_date']))) ?> - <?= e(date('d M y', strtotime($s['end_date']))) ?></td><td class="num"><?= e(inr($s['amount_total'])) ?></td><td><?= pill($s['status']) ?></td></tr><?php endforeach; ?>
      </table></div>

    <div class="fm-card mb-3 p-0 overflow-auto"><div class="fw-bold p-3 pb-2">Payments</div>
      <table class="fm-table"><tr><th>Order</th><th class="num">Amount</th><th>Status</th><th>Date</th></tr>
      <?php foreach ($pays as $p): ?><tr><td class="small"><?= e($p['order_no']) ?><div class="muted"><?= e($p['gateway']) ?></div></td><td class="num"><?= e(inr($p['amount'])) ?></td><td><?= pill($p['status']) ?></td><td class="small"><?= e(date('d M y', strtotime($p['created_at']))) ?></td></tr><?php endforeach; ?>
      </table></div>

    <div class="fm-card p-0 overflow-auto"><div class="fw-bold p-3 pb-2">Invoices</div>
      <table class="fm-table"><tr><th>No.</th><th class="num">Total</th><th>Date</th></tr>
      <?php foreach ($invs as $i): ?><tr><td><a href="invoice.php?id=<?= (int) $i['id'] ?>" target="_blank"><?= e($i['invoice_no']) ?></a></td><td class="num"><?= e(inr($i['total'])) ?></td><td class="small"><?= e(date('d M y', strtotime($i['issued_at']))) ?></td></tr><?php endforeach; ?>
      </table></div>
  </div>
</div>
<?php
layout_end('<script>
const tr=' . json_encode($trend) . ', ai=' . json_encode($ai) . ';
new Chart(cTrend,{type:"bar",data:{labels:tr.map(r=>r.m),datasets:[{data:tr.map(r=>+r.v),backgroundColor:FM.palette[1],borderRadius:8}]},options:{plugins:{legend:{display:false}},scales:{y:{beginAtZero:true,ticks:{precision:0}}}}});
new Chart(cAi,{type:"bar",data:{labels:ai.map(r=>r.d),datasets:[{data:ai.map(r=>+r.n),backgroundColor:FM.palette[2],borderRadius:6}]},options:{plugins:{legend:{display:false}},scales:{y:{beginAtZero:true,ticks:{precision:0}}}}});
</script>');
