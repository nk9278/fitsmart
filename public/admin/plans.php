<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super', 'finance']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $d = Validator::make($_POST, [
            'id' => 'nullable|int', 'code' => 'required|string|min:2|max:30', 'name' => 'required|string|min:2|max:60',
            'min_trainees' => 'required|int|min:0|max:100000', 'max_trainees' => 'required|int|min:1|max:100000',
            'price_monthly' => 'required|numeric|min:0', 'price_annual' => 'required|numeric|min:0', 'gst_percent' => 'required|numeric|min:0|max:28',
            'ai_photos_per_day' => 'required|int|min:0|max:20', 'video_limit' => 'required|int|min:0|max:10000',
            'tutorials_enabled' => 'nullable|bool', 'is_active' => 'nullable|bool', 'sort_order' => 'nullable|int',
        ]);
        if ($d['max_trainees'] < $d['min_trainees']) {
            throw ApiException::validation(['max_trainees' => 'Max must be more than min.']);
        }
        $row = [
            'code' => strtolower(preg_replace('/[^a-z0-9_]/i', '', $d['code'])), 'name' => $d['name'],
            'min_trainees' => $d['min_trainees'], 'max_trainees' => $d['max_trainees'], 'price_monthly' => money($d['price_monthly']),
            'price_annual' => money($d['price_annual']), 'gst_percent' => $d['gst_percent'], 'ai_photos_per_day' => $d['ai_photos_per_day'],
            'video_limit' => $d['video_limit'], 'tutorials_enabled' => $d['tutorials_enabled'] ?? 0, 'is_active' => $d['is_active'] ?? 0,
            'sort_order' => $d['sort_order'] ?? 0,
        ];
        // No overlapping paid slabs
        $overlap = DB::val(
            'SELECT name FROM plans WHERE is_trial = 0 AND is_active = 1 AND id <> ? AND NOT (max_trainees < ? OR min_trainees > ?) LIMIT 1',
            [(int) ($d['id'] ?? 0), $row['min_trainees'], $row['max_trainees']]
        );
        $isTrial = $d['id'] ? (int) DB::val('SELECT is_trial FROM plans WHERE id = ?', [$d['id']]) : 0;
        if ($overlap && !$isTrial && $row['is_active']) {
            throw ApiException::validation(['min_trainees' => "Trainee range overlaps with the $overlap plan."]);
        }
        if (!empty($d['id'])) {
            DB::update('plans', $row, 'id = :id', ['id' => $d['id']]);
        } else {
            DB::insert('plans', $row);
        }
        activity('admin', (int) $me['id'], 'plan_saved', 'plans', (int) ($d['id'] ?? 0), $row);
        flash('Plan saved. New prices apply to new purchases and renewals.');
    } catch (ApiException $e) {
        flash($e->getMessage() . ' ' . implode(' ', $e->fields), 'error');
    }
    redirect('plans.php');
}

$plans = DB::all('SELECT p.*, (SELECT COUNT(*) FROM trainers t WHERE t.plan_id = p.id AND t.deleted_at IS NULL) trainers FROM plans p ORDER BY sort_order');
$edit = isset($_GET['edit']) ? DB::one('SELECT * FROM plans WHERE id = ?', [(int) $_GET['edit']]) : null;
layout_start('Plans (slabs)', '<a href="plans.php?edit=0" class="btn btn-fm"><i class="bi bi-plus-lg"></i> New plan</a>');
?>
<div class="row g-3">
<div class="col-xl-8"><div class="fm-card p-0 overflow-auto"><table class="fm-table">
  <tr><th>Plan</th><th class="num">Trainees</th><th class="num">Monthly</th><th class="num">Annual</th><th class="num">GST</th><th class="num">AI/day</th><th class="num">Videos</th><th class="num">Trainers</th><th>Status</th><th></th></tr>
  <?php foreach ($plans as $p): ?>
  <tr><td class="fw-bold"><?= e($p['name']) ?><div class="small muted"><?= e($p['code']) ?><?= $p['is_trial'] ? ' - trial' : '' ?></div></td>
    <td class="num"><?= (int) $p['min_trainees'] ?>-<?= (int) $p['max_trainees'] ?></td><td class="num"><?= e(inr($p['price_monthly'])) ?></td><td class="num"><?= e(inr($p['price_annual'])) ?></td>
    <td class="num"><?= e($p['gst_percent']) ?>%</td><td class="num"><?= (int) $p['ai_photos_per_day'] ?></td><td class="num"><?= (int) $p['video_limit'] ?></td><td class="num"><?= (int) $p['trainers'] ?></td>
    <td><?= pill($p['is_active'] ? 'active' : 'cancelled') ?></td><td><a href="?edit=<?= (int) $p['id'] ?>" class="btn btn-ghost btn-sm">Edit</a></td></tr>
  <?php endforeach; ?>
</table></div><p class="small muted mt-2">Prices include GST. A trainer's slab is chosen by number of active trainees. Upgrades are prorated; downgrades apply at the next renewal.</p></div>
<div class="col-xl-4"><div class="fm-card"><div class="fw-bold mb-2">Trainers per plan</div><div class="chart-box" style="height:240px"><canvas id="c1"></canvas></div></div></div>
</div>

<?php if ($edit !== null || isset($_GET['edit'])): $p = $edit ?: []; $f = static fn($k, $d = '') => e((string) ($p[$k] ?? $d)); ?>
<form method="post" class="fm-card mt-3" style="max-width:820px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $f('id') ?>">
  <div class="fw-bold mb-3"><?= $edit ? 'Edit plan' : 'New plan' ?></div>
  <div class="row g-3">
    <div class="col-md-4"><label class="form-label small fw-semibold">Code</label><input name="code" value="<?= $f('code') ?>" class="form-control" required></div>
    <div class="col-md-4"><label class="form-label small fw-semibold">Name</label><input name="name" value="<?= $f('name') ?>" class="form-control" required></div>
    <div class="col-md-2"><label class="form-label small fw-semibold">Min trainees</label><input name="min_trainees" value="<?= $f('min_trainees', '1') ?>" class="form-control"></div>
    <div class="col-md-2"><label class="form-label small fw-semibold">Max trainees</label><input name="max_trainees" value="<?= $f('max_trainees', '10') ?>" class="form-control"></div>
    <div class="col-md-3"><label class="form-label small fw-semibold">Monthly ₹ (incl. GST)</label><input name="price_monthly" value="<?= $f('price_monthly', '0') ?>" class="form-control"></div>
    <div class="col-md-3"><label class="form-label small fw-semibold">Annual ₹ (incl. GST)</label><input name="price_annual" value="<?= $f('price_annual', '0') ?>" class="form-control"></div>
    <div class="col-md-2"><label class="form-label small fw-semibold">GST %</label><input name="gst_percent" value="<?= $f('gst_percent', '18') ?>" class="form-control"></div>
    <div class="col-md-2"><label class="form-label small fw-semibold">AI photos/day</label><input name="ai_photos_per_day" value="<?= $f('ai_photos_per_day', '6') ?>" class="form-control"></div>
    <div class="col-md-2"><label class="form-label small fw-semibold">Video limit</label><input name="video_limit" value="<?= $f('video_limit', '50') ?>" class="form-control"></div>
    <div class="col-md-2"><label class="form-label small fw-semibold">Sort</label><input name="sort_order" value="<?= $f('sort_order', '0') ?>" class="form-control"></div>
    <div class="col-md-5 d-flex align-items-end gap-3">
      <label class="form-check"><input type="checkbox" class="form-check-input" name="tutorials_enabled" value="1" <?= ($p['tutorials_enabled'] ?? 1) ? 'checked' : '' ?>> Tutorials</label>
      <label class="form-check"><input type="checkbox" class="form-check-input" name="is_active" value="1" <?= ($p['is_active'] ?? 1) ? 'checked' : '' ?>> Active</label>
    </div>
  </div>
  <button class="btn btn-fm mt-3">Save plan</button> <a href="plans.php" class="btn btn-ghost mt-3">Cancel</a>
</form>
<?php endif;
layout_end('<script>const d=' . json_encode(array_map(static fn($p) => ['n' => $p['name'], 'v' => (int) $p['trainers']], $plans)) . ';new Chart(c1,{type:"bar",data:{labels:d.map(r=>r.n),datasets:[{data:d.map(r=>r.v),backgroundColor:FM.palette,borderRadius:8}]},options:{indexAxis:"y",plugins:{legend:{display:false}},scales:{x:{beginAtZero:true,ticks:{precision:0}}}}});</script>');
