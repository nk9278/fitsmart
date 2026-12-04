<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_admin();

[$page, $per, $off] = page_args();
$where = ['t.deleted_at IS NULL'];
$args = [];
if ($s = q('status')) { $where[] = 't.sub_status = ?'; $args[] = $s; }
if ($p = q('plan')) { $where[] = 't.plan_id = ?'; $args[] = (int) $p; }
if ($c = q('city')) { $where[] = 't.city = ?'; $args[] = $c; }
if ($x = q('expiry')) { $where[] = 'COALESCE(t.sub_end_date, t.trial_ends_at) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY)'; $args[] = (int) $x; }
if ($f = q('joined_from')) { $where[] = 'DATE(t.created_at) >= ?'; $args[] = $f; }
if ($tt = q('joined_to')) { $where[] = 'DATE(t.created_at) <= ?'; $args[] = $tt; }
if ($src = q('source')) { $where[] = 't.signup_source = ?'; $args[] = $src; }
if ($kw = q('q')) { $where[] = '(t.name LIKE ? OR t.center_name LIKE ? OR u.phone LIKE ? OR t.email LIKE ? OR t.club_code = ? OR t.referral_code = ?)'; array_push($args, "%$kw%", "%$kw%", "%$kw%", "%$kw%", strtoupper($kw), strtoupper($kw)); }
$having = [];
if (q('min_tr') !== '') { $having[] = 'active_trainees >= ' . (int) q('min_tr'); }
if (q('max_tr') !== '') { $having[] = 'active_trainees <= ' . (int) q('max_tr'); }
if (q('inactive') === '1') { $where[] = '(t.last_active_at IS NULL OR t.last_active_at < DATE_SUB(NOW(), INTERVAL 7 DAY))'; }

$sort = match (q('sort', 'new')) {
    'name' => 't.center_name ASC', 'expiry' => 'COALESCE(t.sub_end_date, t.trial_ends_at) ASC', 'trainees' => 'active_trainees DESC', default => 't.id DESC',
};
$base = "FROM trainers t JOIN users u ON u.id = t.user_id LEFT JOIN plans p ON p.id = t.plan_id WHERE " . implode(' AND ', $where);
$select = "SELECT t.*, u.phone, p.name plan_name, p.max_trainees,
          (SELECT COUNT(*) FROM trainees te WHERE te.trainer_id = t.id AND te.status='active' AND te.deleted_at IS NULL) active_trainees
          $base" . ($having ? ' HAVING ' . implode(' AND ', $having) : '');

if (q('export') === 'csv') {
    $rows = DB::all("$select ORDER BY $sort");
    csv_export('trainers', ['ID', 'Centre', 'Trainer', 'Phone', 'City', 'Club code', 'Plan', 'Status', 'Active trainees', 'Limit', 'Ends', 'Joined'],
        array_map(static fn($r) => [$r['id'], $r['center_name'], $r['name'], mask_phone($r['phone']), $r['city'], $r['club_code'], $r['plan_name'], $r['sub_status'], $r['active_trainees'], $r['max_trainees'], $r['sub_end_date'] ?: $r['trial_ends_at'], substr($r['created_at'], 0, 10)], $rows));
}
$total = (int) DB::val("SELECT COUNT(*) FROM ($select) x", $args);
$rows = DB::all("$select ORDER BY $sort LIMIT $per OFFSET $off", $args);
$plans = DB::all('SELECT id, name FROM plans ORDER BY sort_order');
$cities = DB::all('SELECT DISTINCT city FROM trainers WHERE city IS NOT NULL AND city <> "" ORDER BY city');

$qs = $_GET; $qs['export'] = 'csv';
layout_start('Trainers', '<a href="?' . e(http_build_query($qs)) . '" class="btn btn-ghost"><i class="bi bi-download"></i> CSV</a><a href="trainer.php" class="btn btn-fm"><i class="bi bi-plus-lg"></i> Add trainer</a>');
?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">Search</label><input name="q" value="<?= e(q('q')) ?>" class="form-control" placeholder="Name, centre, phone, email or code"></div>
  <div><label class="form-label small muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option>
    <?php foreach (['trial', 'active', 'grace', 'expired', 'blocked'] as $o): ?><option value="<?= $o ?>" <?= q('status') === $o ? 'selected' : '' ?>><?= ucfirst($o) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Plan</label><select name="plan" class="form-select"><option value="">All</option>
    <?php foreach ($plans as $pl): ?><option value="<?= (int) $pl['id'] ?>" <?= q('plan') === (string) $pl['id'] ? 'selected' : '' ?>><?= e($pl['name']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">City</label><select name="city" class="form-select"><option value="">All</option>
    <?php foreach ($cities as $ci): ?><option <?= q('city') === $ci['city'] ? 'selected' : '' ?>><?= e($ci['city']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Expiring within</label><select name="expiry" class="form-select"><option value="">Any</option>
    <?php foreach ([7, 15, 30] as $d): ?><option value="<?= $d ?>" <?= q('expiry') === (string) $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Joined from</label><input type="date" name="joined_from" value="<?= e(q('joined_from')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">Joined to</label><input type="date" name="joined_to" value="<?= e(q('joined_to')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">Trainees</label><div class="d-flex gap-1"><input name="min_tr" value="<?= e(q('min_tr')) ?>" class="form-control" style="min-width:70px;width:70px" placeholder="Min"><input name="max_tr" value="<?= e(q('max_tr')) ?>" class="form-control" style="min-width:70px;width:70px" placeholder="Max"></div></div>
  <div><label class="form-label small muted mb-1">Activity</label><select name="inactive" class="form-select"><option value="">Any</option><option value="1" <?= q('inactive') === '1' ? 'selected' : '' ?>>Inactive 7+ days (churn risk)</option></select></div>
  <div><label class="form-label small muted mb-1">Sort</label><select name="sort" class="form-select">
    <?php foreach (['new' => 'Newest', 'name' => 'Name', 'expiry' => 'Expiry soonest', 'trainees' => 'Most trainees'] as $k => $l): ?><option value="<?= $k ?>" <?= q('sort', 'new') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  <?= per_select() ?>
  <button class="btn btn-fm">Filter</button><a href="trainers.php" class="btn btn-ghost">Reset</a>
</form>
<div class="fm-card p-0 overflow-auto">
<table class="fm-table">
  <tr><th>Centre</th><th>Club code</th><th>Phone</th><th>City</th><th>Plan</th><th class="num">Trainees</th><th>Status</th><th>Ends</th><th>Last active</th></tr>
  <?php if (!$rows): ?><tr><td colspan="9" class="text-center muted py-5">No trainers match these filters.</td></tr><?php endif; ?>
  <?php foreach ($rows as $r): $end = $r['sub_end_date'] ?: $r['trial_ends_at']; ?>
  <tr>
    <td><a href="trainer.php?id=<?= (int) $r['id'] ?>" class="fw-bold"><?= e($r['center_name']) ?></a><div class="small muted"><?= e($r['name']) ?></div></td>
    <td><?php if ($r['club_code']): ?><code class="fw-bold"><?= e($r['club_code']) ?></code><?php else: ?><span class="muted small">Not created</span><?php endif; ?></td>
    <td><?= e($r['phone']) ?></td><td><?= e($r['city']) ?></td><td><?= e($r['plan_name']) ?></td>
    <td class="num"><?= (int) $r['active_trainees'] ?> / <?= (int) $r['max_trainees'] ?></td>
    <td><?= pill($r['sub_status']) ?></td>
    <td><?= $end ? e(date('d M Y', strtotime($end))) : '-' ?></td>
    <td class="small muted"><?= $r['last_active_at'] ? e(date('d M, h:i A', strtotime($r['last_active_at']))) : 'Never' ?></td>
  </tr>
  <?php endforeach; ?>
</table></div>
<?= paginate($total, $page, $per) ?>
<?php layout_end();
