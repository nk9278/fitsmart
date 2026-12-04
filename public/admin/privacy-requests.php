<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super', 'support']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    if (($_POST['action'] ?? '') === 'purge_now' && $me['role'] === 'super') {
        AccountService::purge($id);
        activity('admin', (int) $me['id'], 'purge_now', 'deletion_requests', $id);
        flash('Account data deleted.');
    } elseif (($_POST['action'] ?? '') === 'cancel') {
        DB::update('deletion_requests', ['status' => 'cancelled', 'note' => 'Cancelled by admin'], 'id = :id', ['id' => $id]);
        activity('admin', (int) $me['id'], 'deletion_cancelled', 'deletion_requests', $id);
        flash('Request cancelled.');
    }
    redirect('privacy-requests.php');
}
$status = q('status', 'pending');
$rows = DB::all('SELECT * FROM deletion_requests ' . ($status !== 'all' ? 'WHERE status = ?' : '') . ' ORDER BY id DESC LIMIT 200', $status !== 'all' ? [$status] : []);
$overdue = (int) DB::val("SELECT COUNT(*) FROM deletion_requests WHERE status = 'pending' AND due_at < DATE_SUB(NOW(), INTERVAL 23 DAY)");
layout_start('Privacy requests');
?>
<p class="muted">Account deletion requests from the app and the website. Data is deleted automatically 7 days after the request (the user can cancel by logging in). Legal deadline: respond within 30 days.</p>
<?php if ($overdue): ?><div class="alert alert-danger rounded-4"><?= $overdue ?> request(s) are close to the 30-day deadline.</div><?php endif; ?>
<form class="fm-filters"><div><select name="status" class="form-select" onchange="this.form.submit()"><?php foreach (['pending', 'processing', 'completed', 'cancelled', 'all'] as $o): ?><option <?= $status === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div></form>
<div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>#</th><th>Phone</th><th>Source</th><th>Requested</th><th>Purge on</th><th>Status</th><th></th></tr>
<?php foreach ($rows as $r): ?><tr><td><?= (int) $r['id'] ?></td><td><?= e(mask_phone($r['phone'])) ?></td><td><?= e($r['source']) ?></td><td><?= e(date('d M y, h:i A', strtotime($r['requested_at']))) ?></td>
<td><?= e(date('d M y', strtotime($r['due_at']))) ?></td><td><?= pill($r['status']) ?></td>
<td class="d-flex gap-2"><?php if ($r['status'] === 'pending'): ?>
<?php if ($me['role'] === 'super'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="purge_now"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-outline-danger btn-sm" onclick="return confirm('Delete all personal data now? This cannot be undone.')">Delete now</button></form><?php endif; ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-ghost btn-sm">Cancel</button></form><?php endif; ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="7" class="text-center muted py-5">No requests.</td></tr><?php endif; ?>
</table></div>
<?php layout_end();
