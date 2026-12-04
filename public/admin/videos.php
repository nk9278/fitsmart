<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    $v = DB::one('SELECT * FROM videos WHERE id = ? AND deleted_at IS NULL', [$id]);
    $act = (string) ($_POST['action'] ?? '');
    $back = 'videos.php' . (($_POST['back'] ?? '') !== '' ? '?' . preg_replace('/[^a-z0-9_=&%.-]/i', '', (string) $_POST['back']) : '');
    if (!$v) {
        flash('Video not found.', 'danger');
        redirect($back);
    }
    try {
        switch ($act) {
            case 'hide':
                DB::update('videos', ['status' => 'hidden', 'admin_hidden' => 1], 'id = :id', ['id' => $id]);
                flash('Video hidden from everyone.');
                break;
            case 'show':
                if ($v['source'] === 'upload' && $v['upload_status'] !== 'ready') {
                    throw new RuntimeException('This video is not on YouTube yet.');
                }
                DB::update('videos', ['status' => $v['removal_requested_at'] ? 'hidden' : 'live', 'admin_hidden' => 0], 'id = :id', ['id' => $id]);
                flash('Video visible again.');
                break;
            case 'publish':
                if (!$v['youtube_id']) {
                    throw new RuntimeException('This video is not on YouTube yet.');
                }
                DB::update('videos', ['published' => 1, 'published_at' => now(), 'admin_hidden' => 0], 'id = :id', ['id' => $id]);
                flash('Published to Training & Tutorials for all app users.');
                break;
            case 'unpublish':
                DB::update('videos', ['published' => 0], 'id = :id', ['id' => $id]);
                flash('Removed from Training & Tutorials.');
                break;
            case 'keep':
                DB::update('videos', ['removal_requested_at' => null, 'removal_reason' => null], 'id = :id', ['id' => $id]);
                flash('Removal request closed. The video stays on YouTube (still hidden from the trainer\'s trainees).');
                break;
            case 'delete':
                VideoService::deleteEverywhere($v);
                flash('Video deleted' . ($v['source'] === 'upload' && $v['youtube_id'] ? ' from YouTube and FitSmart.' : '.'));
                break;
            case 'retry':
                DB::update('videos', ['upload_status' => 'queued', 'upload_attempts' => 0, 'upload_error' => null], "id = :id AND upload_status = 'failed'", ['id' => $id]);
                VideoService::processAfterResponse($id);
                flash('Upload started again. Refresh in a minute.');
                break;
            default:
                throw new RuntimeException('Unknown action.');
        }
        activity('admin', (int) $me['id'], 'video_' . $act, 'videos', $id);
    } catch (Throwable $e) {
        flash($e->getMessage(), 'danger');
    }
    redirect($back);
}

[$page, $per, $off] = page_args();
$where = ['v.deleted_at IS NULL'];
$args = [];
if ($tr = q('trainer')) { $where[] = 'v.trainer_id = ?'; $args[] = (int) $tr; }
if ($s = q('status')) { $where[] = 'v.status = ?'; $args[] = $s; }
if ($c = q('category')) { $where[] = 'v.category = ?'; $args[] = $c; }
if ($src = q('source')) { $where[] = 'v.source = ?'; $args[] = $src === 'upload' ? 'upload' : 'link'; }
if (q('removal')) { $where[] = 'v.removal_requested_at IS NOT NULL'; }
if (q('published')) { $where[] = 'v.published = 1'; }
$w = implode(' AND ', $where);
$total = (int) DB::val("SELECT COUNT(*) FROM videos v WHERE $w", $args);
$rows = DB::all("SELECT v.*, t.center_name, (SELECT COUNT(*) FROM video_views vv WHERE vv.video_id = v.id) views FROM videos v JOIN trainers t ON t.id = v.trainer_id WHERE $w ORDER BY (v.removal_requested_at IS NOT NULL) DESC, v.id DESC LIMIT $per OFFSET $off", $args);
$trainers = DB::all('SELECT id, center_name FROM trainers WHERE deleted_at IS NULL ORDER BY center_name');
$removals = (int) DB::val('SELECT COUNT(*) FROM videos WHERE removal_requested_at IS NOT NULL AND deleted_at IS NULL');
$backQ = http_build_query(array_filter($_GET, static fn($x) => $x !== '' && $x !== null));
layout_start('Videos');

function vbtn(string $action, int $id, string $label, string $back, string $cls = 'btn-ghost', ?string $confirm = null): string
{
    return '<form method="post" class="d-inline">' . csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="back" value="' . e($back) . '">'
        . '<button class="btn ' . $cls . ' btn-sm"' . ($confirm ? ' onclick="return confirm(\'' . e($confirm) . '\')"' : '') . '>' . e($label) . '</button></form> ';
}
?>
<?php if (!YouTubeService::connected()): ?>
  <div class="alert alert-warning">YouTube is not connected, so trainers cannot upload recorded videos yet. <a href="youtube.php">Connect YouTube</a></div>
<?php endif; ?>
<?php if ($removals): ?>
  <div class="alert alert-info"><b><?= $removals ?></b> removal request<?= $removals > 1 ? 's' : '' ?> from trainers. <a href="videos.php?removal=1">Review</a></div>
<?php endif; ?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">Trainer</label><select name="trainer" class="form-select"><option value="">All</option><?php foreach ($trainers as $x): ?><option value="<?= (int) $x['id'] ?>" <?= q('trainer') === (string) $x['id'] ? 'selected' : '' ?>><?= e($x['center_name']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Type</label><select name="source" class="form-select"><option value="">All</option><option value="upload" <?= q('source') === 'upload' ? 'selected' : '' ?>>Recorded in app</option><option value="link" <?= q('source') === 'link' ? 'selected' : '' ?>>YouTube link</option></select></div>
  <div><label class="form-label small muted mb-1">Category</label><select name="category" class="form-select"><option value="">All</option><?php foreach (['diet', 'exercise', 'shake', 'lifestyle', 'other'] as $o): ?><option <?= q('category') === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><option <?= q('status') === 'live' ? 'selected' : '' ?>>live</option><option <?= q('status') === 'hidden' ? 'selected' : '' ?>>hidden</option></select></div>
  <div class="form-check align-self-end mb-2"><input class="form-check-input" type="checkbox" name="published" value="1" id="pub" <?= q('published') ? 'checked' : '' ?>><label class="form-check-label small" for="pub">Published only</label></div>
  <?= per_select() ?><button class="btn btn-fm">Filter</button><a class="btn btn-ghost" href="videos.php">Reset</a>
</form>
<div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Video</th><th>Centre</th><th>Category</th><th class="num">Views</th><th>Status</th><th>Added</th><th></th></tr>
<?php foreach ($rows as $r):
    $id = (int) $r['id'];
    $yt = $r['youtube_id'];
    $isUpload = $r['source'] === 'upload';
?><tr>
<td style="min-width:280px">
  <div class="d-flex gap-2 align-items-center">
    <?php if ($yt): ?><img src="https://i.ytimg.com/vi/<?= e($yt) ?>/default.jpg" width="64" style="border-radius:8px" alt=""><?php else: ?><div style="width:64px;height:48px;border-radius:8px;background:#eef2f0" class="d-flex align-items-center justify-content-center"><i class="bi bi-camera-video muted"></i></div><?php endif; ?>
    <div>
      <div class="fw-semibold"><?= e($r['title']) ?></div>
      <div class="small muted"><?= $isUpload ? 'Recorded in app' . ($r['duration_sec'] ? ' · ' . gmdate('i:s', (int) $r['duration_sec']) : '') : 'YouTube link' ?></div>
      <?php if ($r['removal_requested_at']): ?><div class="small text-danger">Trainer asked to remove (<?= e(date('d M', strtotime($r['removal_requested_at']))) ?>)<?= $r['removal_reason'] ? ': ' . e($r['removal_reason']) : '' ?></div><?php endif; ?>
      <?php if ($r['upload_status'] === 'failed' && $r['upload_error']): ?><div class="small text-danger"><?= e($r['upload_error']) ?></div><?php endif; ?>
    </div>
  </div>
  <?php if ($yt): ?><details class="mt-2"><summary class="small">Play</summary><div class="mt-2" style="max-width:320px"><iframe width="320" height="<?= $isUpload ? 420 : 180 ?>" src="https://www.youtube-nocookie.com/embed/<?= e($yt) ?>" title="Video" frameborder="0" allow="encrypted-media; picture-in-picture" allowfullscreen loading="lazy" style="border-radius:10px;max-width:100%"></iframe></div></details><?php endif; ?>
</td>
<td><?= e($r['center_name']) ?></td><td><?= e($r['category']) ?></td><td class="num"><?= (int) $r['views'] ?></td>
<td>
  <?= $isUpload && $r['upload_status'] !== 'ready' ? pill((string) $r['upload_status']) : pill($r['status']) ?>
  <?php if ((int) $r['published']): ?><?= pill('published') ?><?php endif; ?>
  <?php if ((int) $r['admin_hidden']): ?><div class="small muted">Hidden by admin</div><?php endif; ?>
</td>
<td class="small"><?= e(date('d M y', strtotime($r['created_at']))) ?></td>
<td class="text-nowrap">
  <?php
  if ($yt && !(int) $r['published']) { echo vbtn('publish', $id, 'Publish', $backQ, 'btn-fm', 'Show this video to all app users in Training & Tutorials?'); }
  if ((int) $r['published']) { echo vbtn('unpublish', $id, 'Unpublish', $backQ); }
  if ($r['status'] === 'live' || (int) $r['published']) { echo vbtn('hide', $id, 'Hide', $backQ, 'btn-ghost', 'Hide this video from everyone?'); }
  elseif ((int) $r['admin_hidden']) { echo vbtn('show', $id, 'Show', $backQ); }
  if ($r['upload_status'] === 'failed' && $r['file_path']) { echo vbtn('retry', $id, 'Retry upload', $backQ); }
  if ($r['removal_requested_at']) { echo vbtn('keep', $id, 'Keep', $backQ, 'btn-ghost', 'Keep this video on YouTube? It stays hidden from the trainer\'s trainees.'); }
  if ($isUpload) { echo vbtn('delete', $id, 'Delete', $backQ, 'btn-ghost text-danger', $yt ? 'Delete this video from YouTube and FitSmart? This cannot be undone.' : 'Delete this video?'); }
  ?>
</td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="7" class="text-center muted py-5">No videos yet.</td></tr><?php endif; ?>
</table></div><?= paginate($total, $page, $per) ?>
<?php layout_end();
