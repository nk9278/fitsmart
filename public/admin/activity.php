<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_admin();

[$page, $per, $off] = page_args();
$where = ['1=1'];
$args = [];
if ($a = q('actor')) { $where[] = 'actor_type = ?'; $args[] = $a; }
if ($ac = q('action')) { $where[] = 'action LIKE ?'; $args[] = "%$ac%"; }
if ($f = q('from')) { $where[] = 'DATE(created_at) >= ?'; $args[] = $f; }
if ($t = q('to')) { $where[] = 'DATE(created_at) <= ?'; $args[] = $t; }
$w = implode(' AND ', $where);
$total = (int) DB::val("SELECT COUNT(*) FROM activity_logs WHERE $w", $args);
$rows = DB::all("SELECT * FROM activity_logs WHERE $w ORDER BY id DESC LIMIT $per OFFSET $off", $args);
$admins = array_column(DB::all('SELECT id, name FROM admins'), 'name', 'id');
layout_start('Activity log');
?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">Actor</label><select name="actor" class="form-select"><option value="">All</option><?php foreach (['admin', 'trainer', 'trainee', 'system'] as $o): ?><option <?= q('actor') === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Action</label><input name="action" value="<?= e(q('action')) ?>" class="form-control" placeholder="e.g. export, login"></div>
  <div><label class="form-label small muted mb-1">From</label><input type="date" name="from" value="<?= e(q('from')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">To</label><input type="date" name="to" value="<?= e(q('to')) ?>" class="form-control"></div>
  <?= per_select() ?><button class="btn btn-fm">Filter</button><a class="btn btn-ghost" href="activity.php">Reset</a>
</form>
<div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>When</th><th>Who</th><th>Action</th><th>Record</th><th>IP</th></tr>
<?php foreach ($rows as $r): ?><tr><td class="small"><?= e(date('d M y, h:i:s A', strtotime($r['created_at']))) ?></td>
<td><?= e($r['actor_type']) ?><?= $r['actor_type'] === 'admin' && isset($admins[$r['actor_id']]) ? ': ' . e($admins[$r['actor_id']]) : ($r['actor_id'] ? ' #' . (int) $r['actor_id'] : '') ?></td>
<td class="fw-semibold"><?= e($r['action']) ?></td><td class="small"><?= e((string) $r['entity']) ?><?= $r['entity_id'] ? ' #' . (int) $r['entity_id'] : '' ?></td><td class="small muted"><?= e($r['ip']) ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="5" class="text-center muted py-5">No activity.</td></tr><?php endif; ?>
</table></div><?= paginate($total, $page, $per) ?>
<?php layout_end();
