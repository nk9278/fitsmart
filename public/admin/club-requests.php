<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super', 'support']);

$statuses = ['new', 'contacted', 'joined', 'closed'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    $st = (string) ($_POST['status'] ?? '');
    if ($id && in_array($st, $statuses, true)) {
        DB::update('club_requests', ['status' => $st, 'note' => mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 255) ?: null], 'id = :id', ['id' => $id]);
        activity('admin', (int) $me['id'], 'club_request_' . $st, 'club_requests', $id);
        flash('Request updated.');
    }
    redirect('club-requests.php?status=' . urlencode(q('status', 'new')));
}
$status = q('status', 'new');
$where = $status !== 'all' && in_array($status, $statuses, true) ? 'WHERE status = ?' : '';
$rows = DB::all("SELECT * FROM club_requests $where ORDER BY id DESC LIMIT 300", $where ? [$status] : []);
$newCount = (int) DB::val("SELECT COUNT(*) FROM club_requests WHERE status = 'new'");
layout_start('Club requests');
?>
<p class="muted">People who tapped "I'm interested" in the app's Club tab. Call them, connect them with a coach near them, then update the status.</p>
<?php if ($newCount): ?><div class="alert alert-success rounded-4"><?= $newCount ?> new request(s) waiting for a call.</div><?php endif; ?>
<form class="fm-filters"><div><select name="status" class="form-select" onchange="this.form.submit()"><?php foreach (array_merge($statuses, ['all']) as $o): ?><option <?= $status === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div></form>
<div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>#</th><th>Name</th><th>Phone</th><th>City</th><th>Call at</th><th>Received</th><th>Status</th><th>Update</th></tr>
<?php foreach ($rows as $r): ?><tr>
<td><?= (int) $r['id'] ?></td><td><?= e($r['name']) ?></td>
<td><a href="tel:+91<?= e($r['phone']) ?>"><?= e($r['phone']) ?></a></td>
<td><?= e($r['city']) ?></td><td><?php $bt = (string) $r['best_time']; echo $bt === '' ? '-' : (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $bt) ? e(date('d M, h:i A', strtotime($bt))) : e(ucfirst($bt))); ?></td>
<td><?= e(date('d M y, h:i A', strtotime($r['created_at']))) ?></td><td><?= pill($r['status']) ?></td>
<td><form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
<select name="status" class="form-select form-select-sm" style="width:auto"><?php foreach ($statuses as $o): ?><option <?= $r['status'] === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select>
<input name="note" class="form-control form-control-sm" placeholder="Note" value="<?= e((string) $r['note']) ?>" style="min-width:140px">
<button class="btn btn-primary btn-sm">Save</button></form></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="8" class="text-center muted py-5">No requests.</td></tr><?php endif; ?>
</table></div>
<?php layout_end();
