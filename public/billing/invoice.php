<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$t = billing_trainer();
$inv = $t ? DB::one('SELECT * FROM invoices WHERE id = ? AND trainer_id = ?', [(int) ($_GET['id'] ?? 0), $t['id']]) : null;
if (!$inv) {
    redirect('index.php');
}
echo InvoiceService::html($inv);
