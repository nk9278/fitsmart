<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['action'] ?? '') === 'toggle') {
            $id = (int) $_POST['id'];
            if ($id === (int) $me['id']) {
                throw new ApiException('FORBIDDEN', 'You cannot disable your own account.', 403);
            }
            DB::run("UPDATE admins SET status = IF(status = 'active', 'disabled', 'active') WHERE id = ?", [$id]);
            activity('admin', (int) $me['id'], 'admin_toggled', 'admins', $id);
            flash('Updated.');
        } else {
            $d = Validator::make($_POST, ['name' => 'required|string|min:2|max:100', 'email' => 'required|email', 'role' => 'required|string|in:super,finance,support', 'password' => 'required|string|min:10|max:100']);
            DB::insert('admins', ['name' => $d['name'], 'email' => strtolower($d['email']), 'role' => $d['role'], 'password_hash' => password_hash($d['password'], PASSWORD_DEFAULT)]);
            activity('admin', (int) $me['id'], 'admin_created', 'admins', null, ['email' => $d['email'], 'role' => $d['role']]);
            flash('Admin user created. Ask them to turn on 2-step verification.');
        }
    } catch (ApiException $e) {
        flash($e->getMessage() . ' ' . implode(' ', $e->fields), 'error');
    } catch (PDOException $e) {
        flash('This email is already used.', 'error');
    }
    redirect('admins.php');
}
$rows = DB::all('SELECT id, name, email, role, totp_enabled, status, last_login_at FROM admins ORDER BY id');
layout_start('Admin users');
?>
<div class="row g-3">
<div class="col-xl-7"><div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Name</th><th>Email</th><th>Role</th><th>2-step</th><th>Last login</th><th>Status</th><th></th></tr>
<?php foreach ($rows as $r): ?><tr><td><?= e($r['name']) ?></td><td><?= e($r['email']) ?></td><td><?= e($r['role']) ?></td><td><?= $r['totp_enabled'] ? pill('active') : pill('pending') ?></td>
<td class="small"><?= $r['last_login_at'] ? e(date('d M y, h:i A', strtotime($r['last_login_at']))) : 'Never' ?></td><td><?= pill($r['status'] === 'active' ? 'active' : 'blocked') ?></td>
<td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-ghost btn-sm"><?= $r['status'] === 'active' ? 'Disable' : 'Enable' ?></button></form></td></tr><?php endforeach; ?>
</table></div>
<p class="small muted mt-2"><b>Super</b>: everything. <b>Finance</b>: billing, payments, invoices, exports. <b>Support</b>: trainers, support actions, privacy requests (no exports).</p></div>
<div class="col-xl-5"><form method="post" class="fm-card"><?= csrf_field() ?><div class="fw-bold mb-3">Add admin user</div>
  <label class="form-label small fw-semibold">Name</label><input name="name" class="form-control mb-2" required>
  <label class="form-label small fw-semibold">Email</label><input name="email" type="email" class="form-control mb-2" required>
  <label class="form-label small fw-semibold">Role</label><select name="role" class="form-select mb-2"><option value="support">Support</option><option value="finance">Finance</option><option value="super">Super admin</option></select>
  <label class="form-label small fw-semibold">Temporary password (min 10 chars)</label><input name="password" type="password" class="form-control mb-3" required minlength="10">
  <button class="btn btn-fm">Create</button></form></div>
</div>
<?php layout_end();
