<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super', 'finance']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'credit_note') {
    try {
        $d = Validator::make($_POST, ['invoice_id' => 'required|int', 'amount' => 'required|numeric|min:1', 'reason' => 'required|string|min:3|max:255']);
        $inv = DB::one('SELECT * FROM invoices WHERE id = ?', [$d['invoice_id']]);
        $already = (float) DB::val('SELECT COALESCE(SUM(amount),0) FROM credit_notes WHERE invoice_id = ?', [$d['invoice_id']]);
        if (!$inv || $d['amount'] + $already > (float) $inv['total']) {
            throw ApiException::validation(['amount' => 'Credit cannot exceed the invoice total.']);
        }
        DB::insert('credit_notes', ['invoice_id' => $inv['id'], 'amount' => money($d['amount']), 'reason' => $d['reason'], 'created_by' => $me['id']]);
        activity('admin', (int) $me['id'], 'credit_note', 'invoices', (int) $inv['id'], ['amount' => $d['amount']]);
        flash('Credit note recorded.');
    } catch (ApiException $e) {
        flash($e->getMessage() . ' ' . implode(' ', $e->fields), 'error');
    }
    redirect('invoices.php');
}

[$page, $per, $off] = page_args();
$where = ['1=1'];
$args = [];
if ($f = q('from')) { $where[] = 'DATE(i.issued_at) >= ?'; $args[] = $f; }
if ($t = q('to')) { $where[] = 'DATE(i.issued_at) <= ?'; $args[] = $t; }
if ($fy = q('fy')) { $where[] = 'i.fy = ?'; $args[] = $fy; }
if ($kw = q('q')) { $where[] = '(i.invoice_no LIKE ? OR i.buyer_name LIKE ?)'; array_push($args, "%$kw%", "%$kw%"); }
$w = implode(' AND ', $where);
if (q('export') === 'csv') {
    csv_export('invoices', ['Invoice', 'Date', 'Buyer', 'GSTIN', 'State', 'Taxable', 'CGST', 'SGST', 'IGST', 'Total', 'Credit notes'],
        DB::all("SELECT i.invoice_no, DATE(i.issued_at), i.buyer_name, i.buyer_gstin, i.place_of_supply, i.taxable, i.cgst, i.sgst, i.igst, i.total,
                 (SELECT COALESCE(SUM(amount),0) FROM credit_notes c WHERE c.invoice_id = i.id) FROM invoices i WHERE $w ORDER BY i.id", $args));
}
$total = (int) DB::val("SELECT COUNT(*) FROM invoices i WHERE $w", $args);
$tot = DB::one("SELECT COALESCE(SUM(taxable),0) tx, COALESCE(SUM(cgst+sgst+igst),0) gst, COALESCE(SUM(total),0) t FROM invoices i WHERE $w", $args);
$rows = DB::all("SELECT i.*, (SELECT COALESCE(SUM(amount),0) FROM credit_notes c WHERE c.invoice_id = i.id) credited FROM invoices i WHERE $w ORDER BY i.id DESC LIMIT $per OFFSET $off", $args);
$fys = DB::all('SELECT DISTINCT fy FROM invoices ORDER BY fy DESC');
$qs = $_GET; $qs['export'] = 'csv';
layout_start('Invoices', '<a href="?' . e(http_build_query($qs)) . '" class="btn btn-ghost"><i class="bi bi-download"></i> GST CSV</a>');
?>
<form class="fm-filters">
  <div><label class="form-label small muted mb-1">Search</label><input name="q" value="<?= e(q('q')) ?>" class="form-control" placeholder="Invoice no or buyer"></div>
  <div><label class="form-label small muted mb-1">Financial year</label><select name="fy" class="form-select"><option value="">All</option><?php foreach ($fys as $f): ?><option <?= q('fy') === $f['fy'] ? 'selected' : '' ?>><?= e($f['fy']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small muted mb-1">From</label><input type="date" name="from" value="<?= e(q('from')) ?>" class="form-control"></div>
  <div><label class="form-label small muted mb-1">To</label><input type="date" name="to" value="<?= e(q('to')) ?>" class="form-control"></div>
  <?= per_select() ?><button class="btn btn-fm">Filter</button><a class="btn btn-ghost" href="invoices.php">Reset</a>
</form>
<div class="row g-3 mb-3">
  <div class="col-md-4"><div class="fm-card fm-kpi"><div class="label">Taxable value</div><div class="value"><?= e(inr($tot['tx'])) ?></div></div></div>
  <div class="col-md-4"><div class="fm-card fm-kpi"><div class="label">GST collected</div><div class="value"><?= e(inr($tot['gst'])) ?></div></div></div>
  <div class="col-md-4"><div class="fm-card fm-kpi"><div class="label">Invoice total</div><div class="value"><?= e(inr($tot['t'])) ?></div></div></div>
</div>
<div class="fm-card p-0 overflow-auto"><table class="fm-table">
  <tr><th>Invoice</th><th>Date</th><th>Buyer</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">Total</th><th class="num">Credited</th><th></th></tr>
  <?php foreach ($rows as $r): ?><tr><td><a href="invoice.php?id=<?= (int) $r['id'] ?>" target="_blank"><?= e($r['invoice_no']) ?></a></td><td><?= e(date('d M y', strtotime($r['issued_at']))) ?></td><td><?= e($r['buyer_name']) ?></td>
  <td class="num"><?= e(inr($r['taxable'])) ?></td><td class="num"><?= e(inr($r['cgst'] + $r['sgst'] + $r['igst'])) ?></td><td class="num"><?= e(inr($r['total'])) ?></td><td class="num"><?= e(inr($r['credited'])) ?></td>
  <td><button class="btn btn-ghost btn-sm" data-bs-toggle="collapse" data-bs-target="#cn<?= (int) $r['id'] ?>">Credit note</button></td></tr>
  <tr class="collapse" id="cn<?= (int) $r['id'] ?>"><td colspan="8"><form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="action" value="credit_note"><input type="hidden" name="invoice_id" value="<?= (int) $r['id'] ?>">
    <input name="amount" class="form-control" style="max-width:140px" placeholder="Amount ₹"><input name="reason" class="form-control" placeholder="Reason"><button class="btn btn-fm">Save</button></form></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="8" class="text-center muted py-5">No invoices yet.</td></tr><?php endif; ?>
</table></div><?= paginate($total, $page, $per) ?>
<?php layout_end();
