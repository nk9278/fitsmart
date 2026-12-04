<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_admin();

// Owner sees counts only - no trainee names, phones or health data (privacy by design).
$where = ['te.deleted_at IS NULL', 't.deleted_at IS NULL'];
$args = [];
if ($tr = q('trainer')) { $where[] = 't.id = ?'; $args[] = (int) $tr; }
if ($f = q('from')) { $where[] = 'te.joined_on >= ?'; $args[] = $f; }
if ($to = q('to')) { $where[] = 'te.joined_on <= ?'; $args[] = $to; }
$w = implode(' AND ', $where);

$rows = DB::all(
    "SELECT t.id, t.center_name, t.city, SUM(te.status='active') active, SUM(te.status='paused') paused,
            SUM(te.status='completed') completed, SUM(te.status='left') left_, SUM(te.first_login_at IS NOT NULL) app_users, COUNT(*) total
     FROM trainees te JOIN trainers t ON t.id = te.trainer_id WHERE $w GROUP BY t.id ORDER BY active DESC",
    $args
);
$trend = DB::all("SELECT DATE_FORMAT(te.joined_on, '%Y-%m') m, COUNT(*) v FROM trainees te JOIN trainers t ON t.id = te.trainer_id WHERE $w GROUP BY m ORDER BY m", $args);
$trainers = DB::all('SELECT id, center_name FROM trainers WHERE deleted_at IS NULL ORDER BY center_name');
layout_start('Trainees (summary)');
?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">Trainer</label><select name="trainer" class="form-select"><option value="">All</option>
  <?php foreach ($trainers as $x): ?><option value="<?= (int) $x['id'] ?>" <?= q('trainer') === (string) $x['id'] ? 'selected' : '' ?>><?= e($x['center_name']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Joined from</label><input type="date" name="from" value="<?= e(q('from')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">Joined to</label><input type="date" name="to" value="<?= e(q('to')) ?>" class="form-control"></div>
  <button class="btn btn-fm">Filter</button><a class="btn btn-ghost" href="trainees.php">Reset</a>
</form>
<div class="alert alert-light border rounded-4 small"><i class="bi bi-shield-lock"></i> Trainee names, contact details and health data are visible only to their own trainer. The owner panel shows totals only.</div>
<div class="row g-3">
  <div class="col-xl-7"><div class="fm-card p-0 overflow-auto"><table class="fm-table">
    <tr><th>Centre</th><th>City</th><th class="num">Active</th><th class="num">Paused</th><th class="num">Completed</th><th class="num">Left</th><th class="num">Using app</th></tr>
    <?php foreach ($rows as $r): ?><tr><td><a href="trainer.php?id=<?= (int) $r['id'] ?>"><?= e($r['center_name']) ?></a></td><td><?= e($r['city']) ?></td>
      <td class="num fw-bold"><?= (int) $r['active'] ?></td><td class="num"><?= (int) $r['paused'] ?></td><td class="num"><?= (int) $r['completed'] ?></td><td class="num"><?= (int) $r['left_'] ?></td><td class="num"><?= (int) $r['app_users'] ?> / <?= (int) $r['total'] ?></td></tr><?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="7" class="text-center muted py-5">No trainees yet.</td></tr><?php endif; ?>
  </table></div></div>
  <div class="col-xl-5"><div class="fm-card"><div class="fw-bold mb-2">New trainees per month</div><div class="chart-box"><canvas id="c1"></canvas></div></div></div>
</div>
<?php layout_end('<script>const d=' . json_encode($trend) . ';new Chart(c1,{type:"line",data:{labels:d.map(r=>r.m),datasets:[{data:d.map(r=>+r.v),borderColor:FM.palette[0],backgroundColor:FM.palette[0],tension:.35}]},options:{plugins:{legend:{display:false}},scales:{y:{beginAtZero:true,ticks:{precision:0}}}}});</script>');
