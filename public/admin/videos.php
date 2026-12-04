<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'hide') {
    DB::update('videos', ['status' => 'hidden'], 'id = :id', ['id' => (int) $_POST['id']]);
    activity('admin', (int) $me['id'], 'video_hidden', 'videos', (int) $_POST['id']);
    flash('Video hidden from trainees.');
    redirect('videos.php');
}
[$page, $per, $off] = page_args();
$where = ['v.deleted_at IS NULL'];
$args = [];
if ($tr = q('trainer')) { $where[] = 'v.trainer_id = ?'; $args[] = (int) $tr; }
if ($s = q('status')) { $where[] = 'v.status = ?'; $args[] = $s; }
if ($c = q('category')) { $where[] = 'v.category = ?'; $args[] = $c; }
$w = implode(' AND ', $where);
$total = (int) DB::val("SELECT COUNT(*) FROM videos v WHERE $w", $args);
$rows = DB::all("SELECT v.*, t.center_name, (SELECT COUNT(*) FROM video_views vv WHERE vv.video_id = v.id) views FROM videos v JOIN trainers t ON t.id = v.trainer_id WHERE $w ORDER BY v.id DESC LIMIT $per OFFSET $off", $args);
$trainers = DB::all('SELECT id, center_name FROM trainers WHERE deleted_at IS NULL ORDER BY center_name');
layout_start('Videos');
?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">Trainer</label><select name="trainer" class="form-select"><option value="">All</option><?php foreach ($trainers as $x): ?><option value="<?= (int) $x['id'] ?>" <?= q('trainer') === (string) $x['id'] ? 'selected' : '' ?>><?= e($x['center_name']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Category</label><select name="category" class="form-select"><option value="">All</option><?php foreach (['diet', 'exercise', 'shake', 'lifestyle', 'other'] as $o): ?><option <?= q('category') === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><option <?= q('status') === 'live' ? 'selected' : '' ?>>live</option><option <?= q('status') === 'hidden' ? 'selected' : '' ?>>hidden</option></select></div>
  <?= per_select() ?><button class="btn btn-fm">Filter</button><a class="btn btn-ghost" href="videos.php">Reset</a>
</form>
<div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Video</th><th>Centre</th><th>Category</th><th class="num">Views</th><th>Status</th><th>Added</th><th></th></tr>
<?php foreach ($rows as $r): ?><tr><td><div class="d-flex gap-2 align-items-center"><img src="https://i.ytimg.com/vi/<?= e($r['youtube_id']) ?>/default.jpg" width="64" style="border-radius:8px" alt=""><a href="<?= e($r['youtube_url']) ?>" target="_blank" rel="noopener"><?= e($r['title']) ?></a></div></td>
<td><?= e($r['center_name']) ?></td><td><?= e($r['category']) ?></td><td class="num"><?= (int) $r['views'] ?></td><td><?= pill($r['status']) ?></td><td class="small"><?= e(date('d M y', strtotime($r['created_at']))) ?></td>
<td><?php if ($r['status'] === 'live'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="hide"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-ghost btn-sm" onclick="return confirm('Hide this video?')">Hide</button></form><?php endif; ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="7" class="text-center muted py-5">No videos yet.</td></tr><?php endif; ?>
</table></div><?= paginate($total, $page, $per) ?>
<?php layout_end();
