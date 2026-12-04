<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_admin(['super', 'finance']);
$inv = DB::one('SELECT * FROM invoices WHERE id = ?', [(int) ($_GET['id'] ?? 0)]);
if (!$inv) {
    http_response_code(404);
    exit('Invoice not found');
}
echo InvoiceService::html($inv);
