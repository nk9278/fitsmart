<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_admin();

$from = q('from', date('Y-m-d', strtotime('-11 months', strtotime(date('Y-m-01')))));
$to = q('to', today());
$city = q('city');
$cityWhere = $city !== '' ? ' AND t.city = ?' : '';
$cityArg = $city !== '' ? [$city] : [];

// Refresh statuses so the dashboard is accurate
foreach (DB::all("SELECT * FROM trainers WHERE deleted_at IS NULL AND sub_status <> 'blocked'") as $tr) {
    PlanService::refreshStatus($tr);
}

$counts = DB::one(
    "SELECT COUNT(*) total, SUM(sub_status='active') active, SUM(sub_status='trial') trial, SUM(sub_status='grace') grace,
            SUM(sub_status='expired') expired FROM trainers t WHERE deleted_at IS NULL $cityWhere",
    $cityArg
);
$trainees = (int) DB::val("SELECT COUNT(*) FROM trainees te JOIN trainers t ON t.id = te.trainer_id WHERE te.status='active' AND te.deleted_at IS NULL $cityWhere", $cityArg);
$mrr = (float) DB::val(
    "SELECT COALESCE(SUM(s.amount_total / (DATEDIFF(s.end_date, s.start_date) + 1) * 30), 0)
     FROM trainer_subscriptions s JOIN trainers t ON t.id = s.trainer_id
     WHERE s.status = 'active' AND s.source <> 'trial' AND s.end_date >= CURDATE() $cityWhere",
    $cityArg
);
$monthRev = (float) DB::val("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN trainers t ON t.id = p.trainer_id WHERE p.status='paid' AND p.paid_at >= ? $cityWhere", array_merge([date('Y-m-01')], $cityArg));
$lastMonthRev = (float) DB::val("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN trainers t ON t.id = p.trainer_id WHERE p.status='paid' AND p.paid_at >= ? AND p.paid_at < ? $cityWhere", array_merge([date('Y-m-01', strtotime('first day of last month')), date('Y-m-01')], $cityArg));
$renewals = (int) DB::val("SELECT COUNT(*) FROM trainers t WHERE deleted_at IS NULL AND sub_status IN ('active','trial') AND COALESCE(sub_end_date, trial_ends_at) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY) $cityWhere", $cityArg);
$aiCost = (float) DB::val("SELECT COALESCE(SUM(a.cost_inr),0) FROM ai_requests a JOIN trainers t ON t.id = a.trainer_id WHERE a.created_at >= ? $cityWhere", array_merge([date('Y-m-01')], $cityArg));
$arpu = ((int) $counts['active']) > 0 ? $mrr / (int) $counts['active'] : 0;

$rev = DB::all("SELECT DATE_FORMAT(p.paid_at,'%Y-%m') m, SUM(p.amount) v FROM payments p JOIN trainers t ON t.id = p.trainer_id WHERE p.status='paid' AND DATE(p.paid_at) BETWEEN ? AND ? $cityWhere GROUP BY m ORDER BY m", array_merge([$from, $to], $cityArg));
$newTr = DB::all("SELECT DATE_FORMAT(created_at,'%Y-%m') m, COUNT(*) v FROM trainers t WHERE DATE(created_at) BETWEEN ? AND ? AND deleted_at IS NULL $cityWhere GROUP BY m ORDER BY m", array_merge([$from, $to], $cityArg));
$byPlan = DB::all("SELECT p.name, COUNT(*) v FROM trainers t JOIN plans p ON p.id = t.plan_id WHERE t.deleted_at IS NULL $cityWhere GROUP BY p.name ORDER BY p.sort_order", $cityArg);
$aiDaily = DB::all("SELECT DATE(a.created_at) d, SUM(a.cost_inr) v FROM ai_requests a JOIN trainers t ON t.id = a.trainer_id WHERE a.created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) $cityWhere GROUP BY d ORDER BY d", $cityArg);
$cities = DB::all('SELECT DISTINCT city FROM trainers WHERE city IS NOT NULL AND city <> "" ORDER BY city');
$due = DB::all("SELECT t.id, t.center_name, t.sub_status, COALESCE(t.sub_end_date, t.trial_ends_at) end_d FROM trainers t WHERE t.deleted_at IS NULL AND t.sub_status IN ('active','trial','grace') AND COALESCE(t.sub_end_date, t.trial_ends_at) <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) $cityWhere ORDER BY end_d LIMIT 8", $cityArg);

$delta = $lastMonthRev > 0 ? round(($monthRev - $lastMonthRev) * 100 / $lastMonthRev) : null;
layout_start('Dashboard');
?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">From</label><input type="date" name="from" value="<?= e($from) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">To</label><input type="date" name="to" value="<?= e($to) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">City</label><select name="city" class="form-select"><option value="">All cities</option>
    <?php foreach ($cities as $c): ?><option <?= $city === $c['city'] ? 'selected' : '' ?>><?= e($c['city']) ?></option><?php endforeach; ?></select></div>
  <button class="btn btn-fm">Apply</button><a href="index.php" class="btn btn-ghost">Reset</a>
</form>

<div class="row g-3 mb-3">
  <?php
  $kpis = [
      ['MRR', inr($mrr), 'ARPU ' . inr($arpu)],
      ['This month revenue', inr($monthRev), $delta === null ? 'No data last month' : '<span class="' . ($delta >= 0 ? 'delta-up' : 'delta-down') . '">' . ($delta >= 0 ? '+' : '') . $delta . '%</span> vs last month'],
      ['Trainers', (string) (int) $counts['total'], (int) $counts['active'] . ' paid, ' . (int) $counts['trial'] . ' trial, ' . (int) $counts['grace'] . ' grace, ' . (int) $counts['expired'] . ' expired'],
      ['Active trainees', (string) $trainees, $renewals . ' renewals due in 7 days'],
      ['AI cost this month', inr($aiCost), 'Claude meal analysis'],
  ];
  foreach ($kpis as [$l, $v, $s]): ?>
    <div class="col-md-6 col-xl"><div class="fm-card fm-kpi h-100"><div class="label"><?= e($l) ?></div><div class="value"><?= e($v) ?></div><div class="sub"><?= $s ?></div></div></div>
  <?php endforeach; ?>
</div>

<div class="row g-3">
  <div class="col-xl-8"><div class="fm-card"><div class="fw-bold mb-2">Revenue by month</div><div class="chart-box"><canvas id="cRev"></canvas></div></div></div>
  <div class="col-xl-4"><div class="fm-card"><div class="fw-bold mb-2">Renewals due (7 days)</div>
    <?php if (!$due): ?><div class="muted py-4 text-center">No renewals due this week.</div><?php endif; ?>
    <table class="fm-table"><?php foreach ($due as $d): ?><tr><td><a href="trainer.php?id=<?= (int) $d['id'] ?>"><?= e($d['center_name']) ?></a></td><td><?= pill($d['sub_status']) ?></td><td class="num"><?= e(date('d M', strtotime($d['end_d']))) ?></td></tr><?php endforeach; ?></table>
  </div></div>
  <div class="col-md-6 col-xl-4"><div class="fm-card"><div class="fw-bold mb-2">New trainers by month</div><div class="chart-box"><canvas id="cNew"></canvas></div></div></div>
  <div class="col-md-6 col-xl-4"><div class="fm-card"><div class="fw-bold mb-2">Trainers by plan</div><div class="chart-box"><canvas id="cPlan"></canvas></div></div></div>
  <div class="col-md-12 col-xl-4"><div class="fm-card"><div class="fw-bold mb-2">AI cost per day (30 days)</div><div class="chart-box"><canvas id="cAi"></canvas></div></div></div>
</div>
<?php
$js = '<script>
const rev=' . json_encode($rev) . ', nt=' . json_encode($newTr) . ', bp=' . json_encode($byPlan) . ', ai=' . json_encode($aiDaily) . ';
new Chart(cRev,{type:"bar",data:{labels:rev.map(r=>r.m),datasets:[{label:"Revenue",data:rev.map(r=>+r.v),backgroundColor:FM.palette[0],borderRadius:8}]},options:{plugins:{legend:{display:false},tooltip:FM.tooltipInr},scales:{y:{ticks:{callback:v=>FM.inr(v)}}}}});
new Chart(cNew,{type:"line",data:{labels:nt.map(r=>r.m),datasets:[{label:"New trainers",data:nt.map(r=>+r.v),borderColor:FM.palette[1],backgroundColor:FM.palette[1],tension:.35}]},options:{plugins:{legend:{display:false}},scales:{y:{beginAtZero:true,ticks:{precision:0}}}}});
new Chart(cPlan,{type:"doughnut",data:{labels:bp.map(r=>r.name),datasets:[{data:bp.map(r=>+r.v),backgroundColor:FM.palette,borderWidth:0}]},options:{cutout:"68%",plugins:{legend:{position:"bottom"}}}});
new Chart(cAi,{type:"line",data:{labels:ai.map(r=>r.d),datasets:[{label:"AI cost",data:ai.map(r=>+r.v),borderColor:FM.palette[2],backgroundColor:"rgba(255,122,69,.15)",fill:true,tension:.35}]},options:{plugins:{legend:{display:false}},scales:{y:{beginAtZero:true}}}});
</script>';
layout_end($js);
