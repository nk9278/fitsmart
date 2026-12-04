<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super', 'finance']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'recheck') {
    $pay = DB::one("SELECT * FROM payments WHERE id = ? AND status = 'created'", [(int) $_POST['id']]);
    if ($pay && $pay['gateway_payment_id']) {
        $info = PaymentService::driver()->fetchPayment($pay['gateway_payment_id']);
        if ($info['status'] === 'captured') {
            PaymentService::markPaid($pay['gateway'], $pay['gateway_order_id'], $pay['gateway_payment_id'], (float) $info['amount']);
            flash('Payment confirmed with the gateway and plan activated.');
        } else {
            flash('Gateway status: ' . $info['status'] . '. Nothing changed.', 'error');
        }
    } else {
        flash('No gateway payment id yet - the trainer did not complete checkout.', 'error');
    }
    activity('admin', (int) $me['id'], 'payment_recheck', 'payments', (int) $_POST['id']);
    redirect('payments.php?' . http_build_query($_GET));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'replay') {
    $ev = DB::one('SELECT * FROM webhook_events WHERE id = ?', [(int) $_POST['event']]);
    if ($ev) {
        DB::update('webhook_events', ['processed_at' => null], 'id = :id', ['id' => $ev['id']]);
        $res = WebhookService::process($ev['gateway'], (int) $ev['id']);
        flash('Webhook replayed: ' . $res);
    }
    redirect('payments.php?tab=webhooks');
}

[$page, $per, $off] = page_args();
$where = ['1=1'];
$args = [];
if ($s = q('status')) { $where[] = 'p.status = ?'; $args[] = $s; }
if ($g = q('gateway')) { $where[] = 'p.gateway = ?'; $args[] = $g; }
if ($f = q('from')) { $where[] = 'DATE(p.created_at) >= ?'; $args[] = $f; }
if ($t = q('to')) { $where[] = 'DATE(p.created_at) <= ?'; $args[] = $t; }
if (q('min') !== '') { $where[] = 'p.amount >= ?'; $args[] = (float) q('min'); }
if (q('max') !== '') { $where[] = 'p.amount <= ?'; $args[] = (float) q('max'); }
if ($kw = q('q')) { $where[] = '(t.center_name LIKE ? OR p.order_no LIKE ?)'; array_push($args, "%$kw%", "%$kw%"); }
if (q('stuck') === '1') { $where[] = "p.status = 'created' AND p.created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)"; }
$w = implode(' AND ', $where);
$sel = "FROM payments p JOIN trainers t ON t.id = p.trainer_id JOIN plans pl ON pl.id = p.plan_id WHERE $w";

if (q('export') === 'csv') {
    csv_export('payments', ['Order', 'Centre', 'Plan', 'Cycle', 'Purpose', 'Amount', 'Gateway', 'Gateway payment id', 'Status', 'Paid at', 'Created'],
        DB::all("SELECT p.order_no, t.center_name, pl.name, p.billing_cycle, p.purpose, p.amount, p.gateway, p.gateway_payment_id, p.status, p.paid_at, p.created_at $sel ORDER BY p.id DESC", $args));
}
$total = (int) DB::val("SELECT COUNT(*) $sel", $args);
$sum = (float) DB::val("SELECT COALESCE(SUM(CASE WHEN p.status='paid' THEN p.amount END),0) $sel", $args);
$rows = DB::all("SELECT p.*, t.center_name, pl.name plan_name $sel ORDER BY p.id DESC LIMIT $per OFFSET $off", $args);
$daily = DB::all("SELECT DATE(paid_at) d, SUM(amount) v FROM payments WHERE status='paid' AND paid_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) GROUP BY d ORDER BY d");
$stuck = (int) DB::val("SELECT COUNT(*) FROM payments WHERE status='created' AND created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND created_at > DATE_SUB(NOW(), INTERVAL 3 DAY)");
$events = q('tab') === 'webhooks' ? DB::all('SELECT id, gateway, event_id, event_type, signature_ok, processed_at, result, created_at FROM webhook_events ORDER BY id DESC LIMIT 100') : [];

$qs = $_GET; $qs['export'] = 'csv';
layout_start('Payments', '<a href="payments.php?tab=webhooks" class="btn btn-ghost">Webhook log</a><a href="?' . e(http_build_query($qs)) . '" class="btn btn-ghost"><i class="bi bi-download"></i> CSV</a>');
if (q('tab') === 'webhooks'): ?>
<div class="fm-card p-0 overflow-auto"><table class="fm-table"><tr><th>When</th><th>Gateway</th><th>Event</th><th>Type</th><th>Signature</th><th>Result</th><th></th></tr>
<?php foreach ($events as $ev): ?><tr><td class="small"><?= e($ev['created_at']) ?></td><td><?= e($ev['gateway']) ?></td><td class="small"><?= e($ev['event_id']) ?></td><td><?= e($ev['event_type']) ?></td>
<td><?= $ev['signature_ok'] ? pill('paid') : pill('failed') ?></td><td class="small"><?= e($ev['result']) ?></td>
<td><?php if ($ev['signature_ok']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="replay"><input type="hidden" name="event" value="<?= (int) $ev['id'] ?>"><button class="btn btn-ghost btn-sm">Replay</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</table></div>
<?php layout_end(); exit; endif; ?>
<?php if ($stuck): ?><div class="alert alert-warning rounded-4"><?= $stuck ?> payment(s) pending for over 30 minutes. <a href="?stuck=1">Review and re-check with gateway</a></div><?php endif; ?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">Search</label><input name="q" value="<?= e(q('q')) ?>" class="form-control" placeholder="Centre or order no"></div>
  <div><label class="form-label small muted mb-1">Status</label><select name="status" class="form-select"><option value="">All</option><?php foreach (['created', 'paid', 'failed', 'refunded'] as $o): ?><option <?= q('status') === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">Mode</label><select name="gateway" class="form-select"><option value="">All</option><?php foreach (['razorpay', 'manual', 'mock'] as $o): ?><option <?= q('gateway') === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">From</label><input type="date" name="from" value="<?= e(q('from')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">To</label><input type="date" name="to" value="<?= e(q('to')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">Amount ₹</label><div class="d-flex gap-1"><input name="min" value="<?= e(q('min')) ?>" class="form-control" style="width:90px;min-width:90px" placeholder="Min"><input name="max" value="<?= e(q('max')) ?>" class="form-control" style="width:90px;min-width:90px" placeholder="Max"></div></div>
  <?= per_select() ?><button class="btn btn-fm">Filter</button><a class="btn btn-ghost" href="payments.php">Reset</a>
</form>
<div class="row g-3 mb-3"><div class="col-md-4"><div class="fm-card fm-kpi"><div class="label">Collected (filtered)</div><div class="value"><?= e(inr($sum)) ?></div></div></div>
<div class="col-md-8"><div class="fm-card"><div class="fw-bold mb-1">Daily collection (30 days)</div><div class="chart-box" style="height:150px"><canvas id="c1"></canvas></div></div></div></div>
<div class="fm-card p-0 overflow-auto"><table class="fm-table">
  <tr><th>Order</th><th>Centre</th><th>Plan</th><th>Purpose</th><th class="num">Amount</th><th>Mode</th><th>Status</th><th>Created</th><th></th></tr>
  <?php foreach ($rows as $r): ?><tr><td class="small"><?= e($r['order_no']) ?></td><td><a href="trainer.php?id=<?= (int) $r['trainer_id'] ?>"><?= e($r['center_name']) ?></a></td><td><?= e($r['plan_name']) ?> <span class="muted small"><?= e($r['billing_cycle']) ?></span></td>
    <td><?= e($r['purpose']) ?></td><td class="num"><?= e(inr($r['amount'])) ?></td><td><?= e($r['gateway']) ?><?= $r['manual_mode'] ? ' / ' . e($r['manual_mode']) : '' ?></td><td><?= pill($r['status']) ?></td><td class="small"><?= e(date('d M y, h:i A', strtotime($r['created_at']))) ?></td>
    <td><?php if ($r['status'] === 'created'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="recheck"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-ghost btn-sm">Re-check</button></form><?php endif; ?></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="9" class="text-center muted py-5">No payments found.</td></tr><?php endif; ?>
</table></div><?= paginate($total, $page, $per) ?>
<?php layout_end('<script>const d=' . json_encode($daily) . ';new Chart(c1,{type:"bar",data:{labels:d.map(r=>r.d),datasets:[{data:d.map(r=>+r.v),backgroundColor:FM.palette[0],borderRadius:6}]},options:{plugins:{legend:{display:false},tooltip:FM.tooltipInr},scales:{x:{display:false},y:{ticks:{callback:v=>FM.inr(v)}}}}});</script>');
