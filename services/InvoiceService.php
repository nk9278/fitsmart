<?php
declare(strict_types=1);

/** GST invoices: gapless numbering per financial year, CGST+SGST vs IGST by state. */
final class InvoiceService
{
    public static function create(array $trainer, array $pay, int $subId, array $plan): int
    {
        $fy = financial_year();
        DB::run('INSERT IGNORE INTO invoice_sequences (fy, last_no) VALUES (?, 0)', [$fy]);
        $seq = (int) DB::val('SELECT last_no FROM invoice_sequences WHERE fy = ? FOR UPDATE', [$fy]) + 1;
        DB::run('UPDATE invoice_sequences SET last_no = ? WHERE fy = ?', [$seq, $fy]);

        $prefix = setting('invoice_prefix', 'FS');
        $invoiceNo = sprintf('%s/%s/%04d', $prefix, $fy, $seq);

        [$taxable, $gst] = PlanService::splitGst((float) $pay['amount'], (float) $plan['gst_percent']);
        $ownerState = setting('owner_state_code', '09');
        $buyerState = $trainer['state_code'] ?: $ownerState;
        $intra = $buyerState === $ownerState;
        $cgst = $intra ? money($gst / 2) : 0.0;
        $sgst = $intra ? money($gst - $cgst) : 0.0;
        $igst = $intra ? 0.0 : $gst;

        return DB::insert('invoices', [
            'invoice_no'       => $invoiceNo,
            'fy'               => $fy,
            'trainer_id'       => $trainer['id'],
            'subscription_id'  => $subId,
            'payment_id'       => $pay['id'],
            'buyer_name'       => $trainer['center_name'] . ' (' . $trainer['name'] . ')',
            'buyer_gstin'      => $trainer['gstin'],
            'buyer_state_code' => $buyerState,
            'buyer_address'    => trim(($trainer['address'] ?? '') . ', ' . ($trainer['city'] ?? ''), ', '),
            'place_of_supply'  => $buyerState,
            'description'      => sprintf('%s plan subscription (%s)', $plan['name'], $pay['billing_cycle']),
            'taxable'          => $taxable,
            'cgst'             => $cgst,
            'sgst'             => $sgst,
            'igst'             => $igst,
            'total'            => money($pay['amount']),
        ]);
    }

    /** Printable HTML invoice (browser "Save as PDF"). */
    public static function html(array $inv): string
    {
        $owner = [
            'name'    => setting('owner_legal_name', setting('app_name', 'FitSmart')),
            'gstin'   => setting('owner_gstin', ''),
            'address' => setting('owner_address', ''),
        ];
        $rows = '';
        foreach ([['CGST', $inv['cgst']], ['SGST', $inv['sgst']], ['IGST', $inv['igst']]] as [$l, $v]) {
            if ((float) $v > 0) {
                $rows .= '<tr><td>' . $l . '</td><td class="r">' . e(inr($v)) . '</td></tr>';
            }
        }
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Invoice ' . e($inv['invoice_no']) . '</title>
<style>body{font-family:Arial,sans-serif;color:#111;max-width:760px;margin:24px auto;padding:0 16px}h1{font-size:22px;margin:0}
table{width:100%;border-collapse:collapse;margin-top:16px}td,th{border:1px solid #ddd;padding:8px;font-size:14px;text-align:left}
.r{text-align:right}.muted{color:#666;font-size:13px}.top{display:flex;justify-content:space-between;gap:16px}
@media print{.noprint{display:none}}</style></head><body>
<div class="top"><div><img src="' . e(app_url('assets/brand/logo-on-light.png')) . '" alt="" style="height:28px;margin-bottom:10px"><h1>' . e($owner['name']) . '</h1><div class="muted">' . e($owner['address']) . '</div>'
            . ($owner['gstin'] ? '<div class="muted">GSTIN: ' . e($owner['gstin']) . '</div>' : '') . '</div>
<div style="text-align:right"><strong>TAX INVOICE</strong><div>No: ' . e($inv['invoice_no']) . '</div><div>Date: ' . e(date('d M Y', strtotime($inv['issued_at']))) . '</div></div></div>
<p><strong>Billed to:</strong> ' . e($inv['buyer_name']) . '<br><span class="muted">' . e($inv['buyer_address'])
            . ($inv['buyer_gstin'] ? '<br>GSTIN: ' . e($inv['buyer_gstin']) : '') . '<br>Place of supply (state code): ' . e($inv['place_of_supply']) . '</span></p>
<table><tr><th>Description</th><th class="r">Amount</th></tr>
<tr><td>' . e($inv['description']) . ' (SAC 998314)</td><td class="r">' . e(inr($inv['taxable'])) . '</td></tr>' . $rows . '
<tr><th>Total</th><th class="r">' . e(inr($inv['total'])) . '</th></tr></table>
<p class="muted">This is a computer-generated invoice.</p>
<button class="noprint" onclick="window.print()">Print / Save as PDF</button></body></html>';
    }
}
