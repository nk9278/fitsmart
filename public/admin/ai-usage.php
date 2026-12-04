<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_admin();

$from = q('from', date('Y-m-d', strtotime('-29 days')));
$to = q('to', today());
$where = ['DATE(a.created_at) BETWEEN ? AND ?'];
$args = [$from, $to];
if ($tr = q('trainer')) { $where[] = 'a.trainer_id = ?'; $args[] = (int) $tr; }
if ($m = q('model')) { $where[] = 'a.model = ?'; $args[] = $m; }
if ($s = q('status')) { $where[] = 'a.status = ?'; $args[] = $s; }
$w = implode(' AND ', $where);

$tot = DB::one("SELECT COUNT(*) n, COALESCE(SUM(cost_inr),0) cost, COALESCE(SUM(input_tokens),0) tin, COALESCE(SUM(output_tokens),0) tout,
                SUM(status='success') ok, ROUND(AVG(latency_ms)) lat FROM ai_requests a WHERE $w", $args);
$daily = DB::all("SELECT DATE(a.created_at) d, COUNT(*) n, SUM(cost_inr) c FROM ai_requests a WHERE $w GROUP BY d ORDER BY d", $args);
$top = DB::all("SELECT t.id, t.center_name, COUNT(*) n, SUM(a.cost_inr) c FROM ai_requests a JOIN trainers t ON t.id = a.trainer_id WHERE $w GROUP BY t.id ORDER BY c DESC LIMIT 10", $args);
$trainers = DB::all('SELECT id, center_name FROM trainers WHERE deleted_at IS NULL ORDER BY center_name');
$models = DB::all('SELECT DISTINCT model FROM ai_requests');
$perPhoto = (int) $tot['n'] ? (float) $tot['cost'] / (int) $tot['n'] : 0;
layout_start('AI usage');
?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">From</label><input type="date" name="from" value="<?= e($from) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">To</label><input type="date" name="to" value="<?= e($to) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">Trainer</label><select name="trainer" class="form-select"><option value="">All</option><?php foreach ($trainers as $x): ?><option value="<?= (int) $x['id'] ?>" <?= q('trainer') === (string) $x['id'] ? 'selected' : '' ?>><?= e($x['center_name']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Model</label><select name="model" class="form-select"><option value="">All</option><?php foreach ($models as $x): ?><option <?= q('model') === $x['model'] ? 'selected' : '' ?>><?= e($x['model']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Result</label><select name="status" class="form-select"><option value="">All</option><?php foreach (['success', 'failed', 'timeout'] as $o): ?><option <?= q('status') === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
  <button class="btn btn-fm">Filter</button><a class="btn btn-ghost" href="ai-usage.php">Reset</a>
</form>
<div class="row g-3 mb-3">
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Photos analysed</div><div class="value"><?= (int) $tot['n'] ?></div><div class="sub"><?= (int) $tot['n'] ? round($tot['ok'] * 100 / $tot['n']) : 0 ?>% successful</div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Total cost</div><div class="value"><?= e(inr($tot['cost'])) ?></div><div class="sub">~₹<?= number_format($perPhoto, 3) ?> per photo</div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Tokens</div><div class="value" style="font-size:20px"><?= number_format((int) $tot['tin']) ?> in</div><div class="sub"><?= number_format((int) $tot['tout']) ?> out</div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Avg response time</div><div class="value"><?= $tot['lat'] ? number_format($tot['lat'] / 1000, 1) . 's' : '-' ?></div><div class="sub">Model: <?= e(setting('ai_model', '')) ?></div></div></div>
</div>
<div class="row g-3">
  <div class="col-xl-7"><div class="fm-card"><div class="fw-bold mb-2">Cost per day</div><div class="chart-box"><canvas id="c1"></canvas></div></div></div>
  <div class="col-xl-5"><div class="fm-card"><div class="fw-bold mb-2">Top 10 trainers by cost</div><div class="chart-box"><canvas id="c2"></canvas></div></div></div>
</div>
<?php layout_end('<script>
const d=' . json_encode($daily) . ', t=' . json_encode($top) . ';
new Chart(c1,{type:"line",data:{labels:d.map(r=>r.d),datasets:[{label:"Cost",data:d.map(r=>+r.c),borderColor:FM.palette[2],backgroundColor:"rgba(255,122,69,.15)",fill:true,tension:.35}]},options:{plugins:{legend:{display:false}}}});
new Chart(c2,{type:"bar",data:{labels:t.map(r=>r.center_name),datasets:[{data:t.map(r=>+r.c),backgroundColor:FM.palette[2],borderRadius:6}]},options:{indexAxis:"y",plugins:{legend:{display:false}}}});
</script>');
