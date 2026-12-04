<?php
declare(strict_types=1);

/**
 * Package balance ledger. ONLY this class changes trainee_packages.balance.
 * Rules:
 * - balance = sum of package_transactions (balance column is a cache).
 * - A package ends at end_date, or when balance < shake price (unless allow_credit), whichever comes first.
 * - A shake price change affects future ticks only (each tick stores its price).
 * - Tick blocked if package expired/not started or balance < price (unless allow_credit -> 1 shake credit).
 * - Undo allowed within N days (setting shake_undo_days) through the ledger.
 */
final class WalletService
{
    private static function lock(int $packageId): array
    {
        $p = DB::one('SELECT * FROM trainee_packages WHERE id = ? FOR UPDATE', [$packageId]);
        if (!$p) {
            throw ApiException::notFound('Package');
        }
        return $p;
    }

    private static function post(array $pkg, string $type, float $amount, ?string $refType, ?int $refId, ?string $reason, string $actorType, ?int $actorId): float
    {
        $newBal = money((float) $pkg['balance'] + $amount);
        DB::update('trainee_packages', ['balance' => $newBal], 'id = :id', ['id' => $pkg['id']]);
        DB::insert('package_transactions', [
            'trainer_id'    => $pkg['trainer_id'],
            'trainee_id'    => $pkg['trainee_id'],
            'package_id'    => $pkg['id'],
            'type'          => $type,
            'amount'        => money($amount),
            'balance_after' => $newBal,
            'ref_type'      => $refType,
            'ref_id'        => $refId,
            'reason'        => $reason,
            'actor_type'    => $actorType,
            'actor_id'      => $actorId,
        ]);
        return $newBal;
    }

    public static function createPackage(array $trainer, array $trainee, array $d): array
    {
        return DB::tx(static function () use ($trainer, $trainee, $d) {
            $start = $d['start_date'] ?? today();
            $end = $d['end_date'] ?? date('Y-m-d', strtotime($start . ' +' . max(1, (int) ($d['duration_days'] ?? 30) - 1) . ' days'));
            if ($end < $start) {
                throw ApiException::validation(['end_date' => 'End date must be after start date.']);
            }
            // Close any active package (leftover handled by carry_forward option)
            $carry = 0.0;
            $old = DB::one("SELECT * FROM trainee_packages WHERE trainee_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE", [$trainee['id']]);
            if ($old) {
                if (!empty($d['carry_forward']) && (float) $old['balance'] > 0) {
                    $carry = money($old['balance']);
                    self::post($old, 'carry_forward', -$carry, 'package', null, 'Moved to new package', 'trainer', (int) $trainer['id']);
                }
                DB::update('trainee_packages', ['status' => 'completed'], 'id = :id', ['id' => $old['id']]);
            }

            $received = money($d['amount_received'] ?? $d['amount']);
            $pid = DB::insert('trainee_packages', [
                'trainer_id'      => $trainer['id'],
                'trainee_id'      => $trainee['id'],
                'package_name'    => $d['package_name'] ?? 'Wellness Package',
                'amount'          => money($d['amount']),
                'amount_received' => $received,
                'shake_price'     => money($d['shake_price'] ?? $trainer['default_shake_price']),
                'start_date'      => $start,
                'end_date'        => $end,
                'balance'         => 0,
                'allow_credit'    => !empty($d['allow_credit']) ? 1 : 0,
                'status'          => 'active',
            ]);
            $pkg = DB::one('SELECT * FROM trainee_packages WHERE id = ? FOR UPDATE', [$pid]);
            $bal = self::post($pkg, 'purchase', money($d['amount']), null, null, 'Package created', 'trainer', (int) $trainer['id']);
            if ($carry > 0) {
                $pkg['balance'] = $bal;
                self::post($pkg, 'carry_forward', $carry, 'package', $old ? (int) $old['id'] : null, 'Carried from previous package', 'trainer', (int) $trainer['id']);
            }
            if ($received > 0) {
                DB::insert('trainer_income', [
                    'trainer_id'  => $trainer['id'],
                    'trainee_id'  => $trainee['id'],
                    'package_id'  => $pid,
                    'category'    => $old ? 'renewal' : 'package_fee',
                    'amount'      => $received,
                    'mode'        => $d['mode'] ?? 'cash',
                    'received_on' => today(),
                    'note'        => 'Package: ' . ($d['package_name'] ?? 'Wellness Package'),
                ]);
            }
            return DB::one('SELECT * FROM trainee_packages WHERE id = ?', [$pid]);
        });
    }

    public static function topup(int $packageId, float $amount, float $received, string $mode, int $trainerId): array
    {
        return DB::tx(static function () use ($packageId, $amount, $received, $mode, $trainerId) {
            $pkg = self::lock($packageId);
            self::post($pkg, 'topup', $amount, null, null, 'Top-up', 'trainer', $trainerId);
            DB::run(
                "UPDATE trainee_packages SET amount = amount + ?, amount_received = amount_received + ?, status = IF(status = 'completed' AND end_date >= CURDATE(), 'active', status) WHERE id = ?",
                [money($amount), money($received), $packageId]
            );
            if ($received > 0) {
                DB::insert('trainer_income', [
                    'trainer_id' => $pkg['trainer_id'], 'trainee_id' => $pkg['trainee_id'], 'package_id' => $packageId,
                    'category' => 'topup', 'amount' => money($received), 'mode' => $mode, 'received_on' => today(), 'note' => 'Package top-up',
                ]);
            }
            return DB::one('SELECT * FROM trainee_packages WHERE id = ?', [$packageId]);
        });
    }

    public static function refund(int $packageId, float $amount, string $reason, int $trainerId): array
    {
        return DB::tx(static function () use ($packageId, $amount, $reason, $trainerId) {
            $pkg = self::lock($packageId);
            if ($amount > (float) $pkg['balance']) {
                throw ApiException::validation(['amount' => 'Refund cannot be more than the balance (' . inr($pkg['balance']) . ').']);
            }
            self::post($pkg, 'refund', -$amount, null, null, $reason, 'trainer', $trainerId);
            DB::insert('trainer_income', [
                'trainer_id' => $pkg['trainer_id'], 'trainee_id' => $pkg['trainee_id'], 'package_id' => $packageId,
                'category' => 'other', 'amount' => -money($amount), 'mode' => 'cash', 'received_on' => today(), 'note' => 'Refund: ' . $reason,
            ]);
            return DB::one('SELECT * FROM trainee_packages WHERE id = ?', [$packageId]);
        });
    }

    public static function adjust(int $packageId, float $amount, string $reason, string $actorType, int $actorId): array
    {
        return DB::tx(static function () use ($packageId, $amount, $reason, $actorType, $actorId) {
            $pkg = self::lock($packageId);
            self::post($pkg, 'adjust', $amount, null, null, $reason, $actorType, $actorId);
            return DB::one('SELECT * FROM trainee_packages WHERE id = ?', [$packageId]);
        });
    }

    /**
     * Tick today's shake / session. Returns the shake log row.
     * $extra (selfie check-in by the trainee): source, selfie_path, selfie_thumb, lat, lng, distance_m.
     * The trainer's session items (stock) are used up in the same transaction.
     */
    public static function tickShake(array $trainee, string $date, int $actorTrainerId, array $extra = []): array
    {
        return DB::tx(static function () use ($trainee, $date, $actorTrainerId, $extra) {
            $selfie = ($extra['source'] ?? 'trainer') === 'selfie';
            $pkg = DB::one(
                "SELECT * FROM trainee_packages WHERE trainee_id = ? AND status IN ('active','completed') AND deleted_at IS NULL
                 AND start_date <= ? ORDER BY (status = 'active') DESC, id DESC LIMIT 1 FOR UPDATE",
                [$trainee['id'], $date]
            );
            if (!$pkg) {
                throw new ApiException('PACKAGE_EXPIRED', 'No active package for this trainee. Create or renew a package first.', 409);
            }
            if ($pkg['end_date'] < $date) {
                DB::update('trainee_packages', ['status' => 'expired'], 'id = :id', ['id' => $pkg['id']]);
                throw new ApiException('PACKAGE_EXPIRED', 'This package ended on ' . date('d M', strtotime($pkg['end_date'])) . '. Renew the package to continue.', 409);
            }
            $price = money($pkg['shake_price']);
            $allowNegative = (int) $pkg['allow_credit'] === 1 ? $price : 0.0;
            if ((float) $pkg['balance'] - $price < -$allowNegative - 0.001) {
                throw new ApiException('INSUFFICIENT_BALANCE', 'Balance is ' . inr($pkg['balance']) . ', less than the shake price ' . inr($price) . '. Top up the package first.', 409, [], [
                    'balance' => money($pkg['balance']), 'shake_price' => $price,
                ]);
            }
            $existing = DB::one('SELECT * FROM shake_logs WHERE trainee_id = ? AND log_date = ? AND active_key = 1', [$trainee['id'], $date]);
            if ($existing) {
                throw new ApiException('DUPLICATE', 'Shake already ticked for this day.', 409, [], ['shake_id' => (int) $existing['id']]);
            }
            $sid = DB::insert('shake_logs', [
                'trainer_id' => $pkg['trainer_id'],
                'trainee_id' => $trainee['id'],
                'package_id' => $pkg['id'],
                'log_date'   => $date,
                'amount'     => $price,
                'ticked_by'  => $selfie ? null : $actorTrainerId,
                'active_key' => 1,
            ] + array_intersect_key($extra, array_flip(['source', 'selfie_path', 'selfie_thumb', 'lat', 'lng', 'distance_m'])));
            $bal = $selfie
                ? self::post($pkg, 'shake', -$price, 'shake_log', $sid, 'Selfie check-in', 'system', null)
                : self::post($pkg, 'shake', -$price, 'shake_log', $sid, null, 'trainer', $actorTrainerId);
            $items = InventoryService::consumeForSession((int) $pkg['trainer_id'], $sid);
            $newStatus = ($bal < $price && (int) $pkg['allow_credit'] === 0) || $bal < 0 ? 'completed' : 'active';
            if ($newStatus !== $pkg['status']) {
                DB::update('trainee_packages', ['status' => $newStatus], 'id = :id', ['id' => $pkg['id']]);
            }
            DB::run(
                'INSERT IGNORE INTO attendance (trainer_id, trainee_id, visit_date, check_in_time, source) VALUES (?,?,?,?,?)',
                [$pkg['trainer_id'], $trainee['id'], $date, date('H:i:s'), $selfie ? 'selfie' : 'shake']
            );
            SummaryService::recompute((int) $trainee['id'], $date);

            if ($bal < $price * 3) {
                NotifyService::send((int) $trainee['user_id'], 'trainee', 'Package update', 'Your package balance is running low. Please contact your trainer.', 'low_balance');
            }
            $row = DB::one('SELECT * FROM shake_logs WHERE id = ?', [$sid]);
            $row['balance_after'] = $bal;
            $row['items'] = $items;
            return $row;
        });
    }

    public static function undoShake(array $shake, int $actorTrainerId, ?string $reason = null): array
    {
        return DB::tx(static function () use ($shake, $actorTrainerId, $reason) {
            $shake = DB::one('SELECT * FROM shake_logs WHERE id = ? FOR UPDATE', [$shake['id']]);
            if (!$shake || $shake['active_key'] === null) {
                throw new ApiException('NOT_FOUND', 'This shake was already undone.', 409);
            }
            $days = (int) setting('shake_undo_days', '3');
            if ($shake['log_date'] < date('Y-m-d', strtotime("-$days days"))) {
                throw new ApiException('FORBIDDEN', "Shakes older than $days days cannot be undone. Use a package adjustment instead.", 403);
            }
            if ($shake['log_date'] !== today() && !$reason) {
                throw ApiException::validation(['reason' => 'Please give a reason to undo a past shake.']);
            }
            DB::update('shake_logs', ['active_key' => null, 'undone_at' => now(), 'undo_reason' => $reason], 'id = :id', ['id' => $shake['id']]);
            $pkg = self::lock((int) $shake['package_id']);
            $bal = self::post($pkg, 'undo', (float) $shake['amount'], 'shake_log', (int) $shake['id'], $reason, 'trainer', $actorTrainerId);
            InventoryService::restoreForSession($shake);
            if ($pkg['status'] === 'completed' && $bal >= (float) $pkg['shake_price'] && $pkg['end_date'] >= today()) {
                DB::update('trainee_packages', ['status' => 'active'], 'id = :id', ['id' => $pkg['id']]);
            }
            DB::run("DELETE FROM attendance WHERE trainee_id = ? AND visit_date = ? AND source IN ('shake','selfie')", [$shake['trainee_id'], $shake['log_date']]);
            SummaryService::recompute((int) $shake['trainee_id'], $shake['log_date']);
            activity('trainer', $actorTrainerId, 'shake_undo', 'shake_logs', (int) $shake['id'], ['reason' => $reason]);
            return ['shake_id' => (int) $shake['id'], 'balance_after' => $bal];
        });
    }

    /** Nightly check: ledger sum must equal cached balance. Returns mismatched package ids. */
    public static function reconcile(): array
    {
        $rows = DB::all(
            'SELECT p.id, p.balance, COALESCE(SUM(t.amount), 0) AS ledger
             FROM trainee_packages p LEFT JOIN package_transactions t ON t.package_id = p.id
             GROUP BY p.id, p.balance HAVING ABS(p.balance - ledger) > 0.009'
        );
        return array_map(static fn($r) => (int) $r['id'], $rows);
    }

    public static function activePackage(int $traineeId): ?array
    {
        return DB::one(
            "SELECT * FROM trainee_packages WHERE trainee_id = ? AND deleted_at IS NULL AND status IN ('active','completed')
             ORDER BY (status = 'active') DESC, id DESC LIMIT 1",
            [$traineeId]
        );
    }

    public static function packageView(?array $p): ?array
    {
        if (!$p) {
            return null;
        }
        $price = max(0.01, (float) $p['shake_price']);
        $daysLeft = max(0, (int) ((strtotime($p['end_date']) - strtotime(today())) / 86400) + 1);
        $shakesLeft = (int) floor(max(0, (float) $p['balance']) / $price);
        return [
            'id'              => (int) $p['id'],
            'package_name'    => $p['package_name'],
            'amount'          => money($p['amount']),
            'amount_received' => money($p['amount_received']),
            'due_amount'      => max(0, money($p['amount'] - $p['amount_received'])),
            'shake_price'     => money($p['shake_price']),
            'balance'         => money($p['balance']),
            'start_date'      => $p['start_date'],
            'end_date'        => $p['end_date'],
            'status'          => $p['status'],
            'days_left'       => $daysLeft,
            'shakes_left'     => min($shakesLeft, $daysLeft),
            'allow_credit'    => (bool) $p['allow_credit'],
            'low_balance'     => (float) $p['balance'] < $price * 3,
        ];
    }
}
