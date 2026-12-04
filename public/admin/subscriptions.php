<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_admin();

[$page, $per, $off] = page_args();
$where = ['1=1'];
$args = [];
if ($s = q('status')) { $where[] = 's.status = ?'; $args[] = $s; }
if ($p = q('plan')) { $where[] = 's.plan_id = ?'; $args[] = (int) $p; }
if ($src = q('source')) { $where[] = 's.source = ?'; $args[] = $src; }
if ($f = q('from')) { $where[] = 's.end_date >= ?'; $args[] = $f; }
if ($t = q('to')) { $where[] = 's.end_date <= ?'; $args[] = $t; }
if ($kw = q('q')) { $where[] = 't.center_name LIKE ?'; $args[] = "%$kw%"; }
$w = implode(' AND ', $where);
$total = (int) DB::val("SELECT COUNT(*) FROM trainer_subscriptions s JOIN trainers t ON t.id = s.trainer_id WHERE $w", $args);
$rows = DB::all("SELECT s.*, t.center_name, p.name plan_name FROM trainer_subscriptions s JOIN trainers t ON t.id = s.trainer_id JOIN plans p ON p.id = s.plan_id WHERE $w ORDER BY s.id DESC LIMIT $per OFFSET $off", $args);
$plans = DB::all('SELECT id, name FROM plans ORDER BY sort_order');
layout_start('Subscriptions');
?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">Centre</label><input name="q" value="<?= e(q('q')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><?php foreach (['active', 'expired', 'superseded', 'cancelled'] as $o): ?><option <?= q('status') === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Plan</label><select name="plan" class="form-select"><option value="">All</option><?php foreach ($plans as $pl): ?><option value="<?= (int) $pl['id'] ?>" <?= q('plan') === (string) $pl['id'] ? 'selected' : '' ?>><?= e($pl['name']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Source</label><select name="source" class="form-select"><option value="">All</option><?php foreach (['online', 'manual', 'trial'] as $o): ?><option <?= q('source') === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Ends from</label><input type="date" name="from" value="<?= e(q('from')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">Ends to</label><input type="date" name="to" value="<?= e(q('to')) ?>" class="form-control"></div>
  <?= per_select() ?><button class="btn btn-fm">Filter</button><a class="btn btn-ghost" href="subscriptions.php">Reset</a>
</form>
<div class="fm-card p-0 overflow-auto"><table class="fm-table">
  <tr><th>Centre</th><th>Plan</th><th>Cycle</th><th>Start</th><th>End</th><th class="num">Amount</th><th class="num">Credit</th><th>Source</th><th>Status</th></tr>
  <?php foreach ($rows as $r): ?><tr><td><a href="trainer.php?id=<?= (int) $r['trainer_id'] ?>"><?= e($r['center_name']) ?></a></td><td><?= e($r['plan_name']) ?></td><td><?= e($r['billing_cycle']) ?></td>
    <td><?= e(date('d M y', strtotime($r['start_date']))) ?></td><td><?= e(date('d M y', strtotime($r['end_date']))) ?></td><td class="num"><?= e(inr($r['amount_total'])) ?></td><td class="num"><?= e(inr($r['prorated_credit'])) ?></td><td><?= e($r['source']) ?></td><td><?= pill($r['status']) ?></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="9" class="text-center muted py-5">No subscriptions found.</td></tr><?php endif; ?>
</table></div><?= paginate($total, $page, $per) ?>
<?php layout_end();
