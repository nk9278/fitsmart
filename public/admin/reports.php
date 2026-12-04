<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_admin();

$months = max(3, min(24, (int) q('months', '12')));
$start = date('Y-m-01', strtotime('-' . ($months - 1) . ' months'));

// MRR movement per month (new / expansion / churn) from subscriptions.
$mrrRows = DB::all(
    "SELECT DATE_FORMAT(start_date, '%Y-%m') m,
            SUM(CASE WHEN upgrade_from_plan_id IS NULL AND source <> 'trial' THEN amount_total / (DATEDIFF(end_date, start_date) + 1) * 30 ELSE 0 END) new_mrr,
            SUM(CASE WHEN upgrade_from_plan_id IS NOT NULL THEN amount_total / (DATEDIFF(end_date, start_date) + 1) * 30 ELSE 0 END) expansion
     FROM trainer_subscriptions WHERE start_date >= ? GROUP BY m ORDER BY m",
    [$start]
);
$churn = DB::all(
    "SELECT DATE_FORMAT(s.end_date, '%Y-%m') m, COUNT(*) n, SUM(s.amount_total / (DATEDIFF(s.end_date, s.start_date) + 1) * 30) mrr
     FROM trainer_subscriptions s
     WHERE s.source <> 'trial' AND s.status IN ('active','expired') AND s.end_date >= ? AND s.end_date < CURDATE()
       AND NOT EXISTS (SELECT 1 FROM trainer_subscriptions s2 WHERE s2.trainer_id = s.trainer_id AND s2.start_date > s.end_date AND s2.source <> 'trial')
     GROUP BY m ORDER BY m",
    [$start]
);
$trials = (int) DB::val('SELECT COUNT(DISTINCT trainer_id) FROM trainer_subscriptions WHERE source = "trial" AND start_date >= ?', [$start]);
$converted = (int) DB::val(
    'SELECT COUNT(DISTINCT t.trainer_id) FROM trainer_subscriptions t WHERE t.source = "trial" AND t.start_date >= ?
     AND EXISTS (SELECT 1 FROM trainer_subscriptions p WHERE p.trainer_id = t.trainer_id AND p.source <> "trial")',
    [$start]
);
$paidEver = (int) DB::val('SELECT COUNT(DISTINCT trainer_id) FROM trainer_subscriptions WHERE source <> "trial"');
$renewed = (int) DB::val('SELECT COUNT(*) FROM (SELECT trainer_id FROM trainer_subscriptions WHERE source <> "trial" GROUP BY trainer_id HAVING COUNT(*) > 1) x');

// Per-trainer margin: revenue (30-day normalised, net of GST & ~2.36% gateway) vs AI cost (30 days).
$margin = DB::all(
    "SELECT t.id, t.center_name,
       COALESCE((SELECT SUM(s.taxable_amount / (DATEDIFF(s.end_date, s.start_date) + 1) * 30) FROM trainer_subscriptions s
                 WHERE s.trainer_id = t.id AND s.status = 'active' AND s.source <> 'trial' AND s.end_date >= CURDATE()), 0) net_mrr,
       COALESCE((SELECT SUM(cost_inr) FROM ai_requests a WHERE a.trainer_id = t.id AND a.created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)), 0) ai_cost,
       (SELECT COUNT(*) FROM trainees te WHERE te.trainer_id = t.id AND te.status = 'active' AND te.deleted_at IS NULL) trainees
     FROM trainers t WHERE t.deleted_at IS NULL ORDER BY net_mrr DESC LIMIT 100"
);
$cohort = DB::all(
    "SELECT DATE_FORMAT(t.created_at, '%Y-%m') cohort, COUNT(*) joined,
            SUM(t.sub_status IN ('active','grace')) still_paying
     FROM trainers t WHERE t.created_at >= ? AND t.deleted_at IS NULL GROUP BY cohort ORDER BY cohort",
    [$start]
);
$referrals = DB::all('SELECT r.status, COUNT(*) n FROM referrals r GROUP BY r.status');
$sources = DB::all('SELECT COALESCE(signup_source, "unknown") s, COUNT(*) n FROM trainers WHERE deleted_at IS NULL GROUP BY s ORDER BY n DESC');

layout_start('Reports');
?>
<form class="fm-filters"><div><label class="form-label small muted mb-1">Period</label><select name="months" class="form-select" onchange="this.form.submit()">
<?php foreach ([3, 6, 12, 24] as $m): ?><option value="<?= $m ?>" <?= $months === $m ? 'selected' : '' ?>>Last <?= $m ?> months</option><?php endforeach; ?></select></div></form>
<div class="row g-3 mb-3">
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Trial to paid</div><div class="value"><?= $trials ? round($converted * 100 / $trials) : 0 ?>%</div><div class="sub"><?= $converted ?> of <?= $trials ?> trials</div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Renewal rate</div><div class="value"><?= $paidEver ? round($renewed * 100 / $paidEver) : 0 ?>%</div><div class="sub"><?= $renewed ?> of <?= $paidEver ?> paying trainers renewed</div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Churned MRR (period)</div><div class="value"><?= e(inr(array_sum(array_column($churn, 'mrr')))) ?></div><div class="sub"><?= array_sum(array_column($churn, 'n')) ?> trainers did not renew</div></div></div>
  <div class="col-md-3"><div class="fm-card fm-kpi"><div class="label">Referrals</div><div class="value"><?= (int) array_sum(array_column($referrals, 'n')) ?></div><div class="sub"><?php foreach ($referrals as $r) { echo e($r['status']) . ': ' . (int) $r['n'] . ' '; } ?></div></div></div>
</div>
<div class="row g-3">
  <div class="col-xl-8"><div class="fm-card"><div class="fw-bold mb-2">MRR movement</div><div class="chart-box"><canvas id="cMrr"></canvas></div></div></div>
  <div class="col-xl-4"><div class="fm-card"><div class="fw-bold mb-2">Signup source</div><div class="chart-box"><canvas id="cSrc"></canvas></div></div></div>
  <div class="col-xl-6"><div class="fm-card p-0 overflow-auto"><div class="fw-bold p-3 pb-2">Monthly cohorts</div><table class="fm-table"><tr><th>Joined</th><th class="num">Trainers</th><th class="num">Still paying</th><th class="num">Retention</th></tr>
    <?php foreach ($cohort as $c): ?><tr><td><?= e($c['cohort']) ?></td><td class="num"><?= (int) $c['joined'] ?></td><td class="num"><?= (int) $c['still_paying'] ?></td><td class="num"><?= $c['joined'] ? round($c['still_paying'] * 100 / $c['joined']) : 0 ?>%</td></tr><?php endforeach; ?></table></div></div>
  <div class="col-xl-6"><div class="fm-card p-0 overflow-auto"><div class="fw-bold p-3 pb-2">Margin per trainer (30 days)</div><table class="fm-table"><tr><th>Centre</th><th class="num">Trainees</th><th class="num">Net revenue</th><th class="num">AI cost</th><th class="num">Margin</th></tr>
    <?php foreach ($margin as $m): $net = (float) $m['net_mrr'] * (1 - 0.0236); $mg = $net > 0 ? round(($net - (float) $m['ai_cost']) * 100 / $net) : null; ?>
    <tr><td><a href="trainer.php?id=<?= (int) $m['id'] ?>"><?= e($m['center_name']) ?></a></td><td class="num"><?= (int) $m['trainees'] ?></td><td class="num"><?= e(inr($net)) ?></td><td class="num"><?= e(inr($m['ai_cost'])) ?></td>
    <td class="num <?= $mg !== null && $mg < 60 ? 'delta-down' : '' ?>"><?= $mg === null ? '-' : $mg . '%' ?></td></tr><?php endforeach; ?></table></div></div>
</div>
<?php
$labels = array_values(array_unique(array_merge(array_column($mrrRows, 'm'), array_column($churn, 'm'))));
sort($labels);
$nm = array_column($mrrRows, 'new_mrr', 'm'); $ex = array_column($mrrRows, 'expansion', 'm'); $ch = array_column($churn, 'mrr', 'm');
layout_end('<script>
const L=' . json_encode($labels) . ',N=' . json_encode($nm) . ',E=' . json_encode($ex) . ',C=' . json_encode($ch) . ',S=' . json_encode($sources) . ';
new Chart(cMrr,{type:"bar",data:{labels:L,datasets:[{label:"New",data:L.map(m=>+(N[m]||0)),backgroundColor:FM.palette[0],stack:"a",borderRadius:6},{label:"Expansion",data:L.map(m=>+(E[m]||0)),backgroundColor:FM.palette[1],stack:"a",borderRadius:6},{label:"Churn",data:L.map(m=>-(C[m]||0)),backgroundColor:FM.palette[3],stack:"a",borderRadius:6}]},options:{plugins:{tooltip:FM.tooltipInr},scales:{x:{stacked:true},y:{stacked:true,ticks:{callback:v=>FM.inr(v)}}}}});
new Chart(cSrc,{type:"doughnut",data:{labels:S.map(r=>r.s),datasets:[{data:S.map(r=>+r.n),backgroundColor:FM.palette,borderWidth:0}]},options:{cutout:"65%",plugins:{legend:{position:"bottom"}}}});
</script>');
