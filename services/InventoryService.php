<?php
declare(strict_types=1);

/**
 * Trainer stock. ONLY this class changes trainer_products.stock.
 * A session (selfie check-in or a tick by the trainer) uses the trainer's "session items"
 * (e.g. 1 Shake + 1 Fresh tea): their stock goes down by itself, and an undo puts it back.
 * Stock may go below zero (the session is never blocked by stock); the app shows it in red.
 */
final class InventoryService
{
    public static function view(array $p): array
    {
        $stock = (float) $p['stock'];
        return [
            'id'        => (int) $p['id'],
            'name'      => $p['name'],
            'unit'      => $p['unit'],
            'stock'     => self::num($stock),
            'low_stock' => self::num((float) $p['low_stock']),
            'is_low'    => $stock <= (float) $p['low_stock'],
            'price'     => $p['price'] !== null ? money($p['price']) : null,
            'status'    => $p['status'],
        ];
    }

    public static function num(float $n): float|int
    {
        return abs($n - round($n)) < 0.001 ? (int) round($n) : round($n, 2);
    }

    /** Adds (+) or removes (-) stock and records why. Call inside a transaction when part of a bigger change. */
    public static function move(int $trainerId, int $productId, float $qty, string $reason, ?int $refId = null, ?string $note = null): float
    {
        $p = DB::one('SELECT * FROM trainer_products WHERE id = ? AND trainer_id = ? FOR UPDATE', [$productId, $trainerId]);
        if (!$p) {
            throw ApiException::notFound('Product');
        }
        $after = round((float) $p['stock'] + $qty, 2);
        DB::update('trainer_products', ['stock' => $after], 'id = :id', ['id' => $productId]);
        DB::insert('stock_moves', [
            'trainer_id' => $trainerId, 'product_id' => $productId, 'qty' => round($qty, 2), 'stock_after' => $after,
            'reason' => $reason, 'ref_id' => $refId, 'note' => $note !== null ? mb_substr($note, 0, 150) : null,
        ]);
        return $after;
    }

    /** What one session includes for this trainer. */
    public static function sessionItems(int $trainerId): array
    {
        return DB::all(
            "SELECT si.product_id, si.qty, p.name, p.unit, p.stock, p.low_stock
             FROM session_items si JOIN trainer_products p ON p.id = si.product_id AND p.status = 'active'
             WHERE si.trainer_id = ? ORDER BY si.id",
            [$trainerId]
        );
    }

    /**
     * Uses the session items for one session (shake_logs row). Returns the items used.
     * Must run inside the session's transaction.
     */
    public static function consumeForSession(int $trainerId, int $shakeLogId): array
    {
        $used = [];
        foreach (self::sessionItems($trainerId) as $it) {
            $qty = (float) $it['qty'];
            $after = self::move($trainerId, (int) $it['product_id'], -$qty, 'session', $shakeLogId);
            $used[] = ['product_id' => (int) $it['product_id'], 'name' => $it['name'], 'unit' => $it['unit'], 'qty' => self::num($qty), 'stock_after' => self::num($after)];
            if ($after <= (float) $it['low_stock'] && $after + $qty > (float) $it['low_stock']) {
                $uid = (int) DB::val('SELECT user_id FROM trainers WHERE id = ?', [$trainerId]);
                try {
                    NotifyService::send($uid, 'trainer', 'Stock running low', sprintf('%s: only %s %s left.', $it['name'], self::num($after), $it['unit']), 'low_stock');
                } catch (Throwable $e) {
                    error_log('FitSmart low stock notify: ' . $e->getMessage());
                }
            }
        }
        DB::update('shake_logs', ['items_json' => json_encode($used, JSON_UNESCAPED_UNICODE)], 'id = :id', ['id' => $shakeLogId]);
        return $used;
    }

    /** Puts back what a session used (on undo). */
    public static function restoreForSession(array $shakeLog): void
    {
        $items = json_decode((string) ($shakeLog['items_json'] ?? ''), true);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $it) {
            $exists = DB::val('SELECT id FROM trainer_products WHERE id = ? AND trainer_id = ?', [(int) ($it['product_id'] ?? 0), $shakeLog['trainer_id']]);
            if ($exists) {
                self::move((int) $shakeLog['trainer_id'], (int) $it['product_id'], (float) $it['qty'], 'undo', (int) $shakeLog['id']);
            }
        }
    }

    /** Short text for the app, e.g. "1 Shake, 1 Fresh tea". */
    public static function label(array $items): string
    {
        return implode(', ', array_map(static fn($i) => self::num((float) $i['qty']) . ' ' . $i['name'], $items));
    }
}
