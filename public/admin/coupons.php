<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super', 'finance']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['action'] ?? '') === 'toggle') {
            DB::run('UPDATE coupons SET is_active = 1 - is_active WHERE id = ?', [(int) $_POST['id']]);
        } else {
            $d = Validator::make($_POST, ['code' => 'required|string|min:3|max:30', 'discount_type' => 'required|string|in:percent,flat', 'value' => 'required|numeric|min:1', 'max_uses' => 'nullable|int|min:1', 'valid_till' => 'nullable|date']);
            if ($d['discount_type'] === 'percent' && $d['value'] > 100) {
                throw ApiException::validation(['value' => 'Percent cannot exceed 100.']);
            }
            DB::insert('coupons', ['code' => strtoupper(preg_replace('/[^A-Z0-9]/i', '', $d['code'])), 'discount_type' => $d['discount_type'], 'value' => $d['value'], 'max_uses' => $d['max_uses'] ?? null, 'valid_till' => $d['valid_till'] ?? null]);
            activity('admin', (int) $me['id'], 'coupon_created', 'coupons', null, $d);
            flash('Coupon created.');
        }
    } catch (ApiException $e) {
        flash($e->getMessage() . ' ' . implode(' ', $e->fields), 'error');
    } catch (PDOException $e) {
        flash('This coupon code already exists.', 'error');
    }
    redirect('coupons.php');
}
$rows = DB::all('SELECT c.*, (SELECT COUNT(*) FROM payments p WHERE p.coupon_id = c.id AND p.status = "paid") paid_uses FROM coupons c ORDER BY id DESC');
layout_start('Coupons');
?>
<form method="post" class="fm-card mb-3 fm-filters"><?= csrf_field() ?>
  <div><label class="form-label small muted mb-1">Code</label><input name="code" class="form-control" required></div>
  <div><label class="form-label small muted mb-1">Type</label><select name="discount_type" class="form-select"><option value="percent">Percent</option><option value="flat">Flat ₹</option></select></div>
  <div><label class="form-label small muted mb-1">Value</label><input name="value" class="form-control" required></div>
  <div><label class="form-label small muted mb-1">Max uses</label><input name="max_uses" class="form-control"></div>
  <div><label class="form-label small muted mb-1">Valid till</label><input type="date" name="valid_till" class="form-control"></div>
  <button class="btn btn-fm">Create coupon</button>
</form>
<div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>Code</th><th>Discount</th><th class="num">Used</th><th class="num">Max</th><th>Valid till</th><th>Status</th><th></th></tr>
<?php foreach ($rows as $r): ?><tr><td class="fw-bold"><?= e($r['code']) ?></td><td><?= $r['discount_type'] === 'percent' ? e($r['value']) . '%' : e(inr($r['value'])) ?></td><td class="num"><?= (int) $r['paid_uses'] ?></td><td class="num"><?= $r['max_uses'] ? (int) $r['max_uses'] : '-' ?></td>
<td><?= $r['valid_till'] ? e(date('d M Y', strtotime($r['valid_till']))) : 'No expiry' ?></td><td><?= pill($r['is_active'] ? 'active' : 'cancelled') ?></td>
<td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-ghost btn-sm"><?= $r['is_active'] ? 'Disable' : 'Enable' ?></button></form></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="7" class="text-center muted py-5">No coupons yet.</td></tr><?php endif; ?>
</table></div>
<?php layout_end();
