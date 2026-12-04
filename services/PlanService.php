<?php
declare(strict_types=1);

/**
 * Trainer subscription rules (single source of truth):
 * - Billable trainees = active trainees; limit = plan max_trainees.
 * - Adding over the limit -> PLAN_LIMIT_REACHED (info only in app; upgrade on web).
 * - Renewal extends from max(today, sub_end_date + 1).
 * - Upgrade starts today; unused days of the current paid plan are credited (prorated).
 * - Downgrade takes effect at next renewal (choose lower plan when renewing).
 * - Trial: N days (setting), plan 'trial'. Grace: N days (setting), then expired = read-only.
 * - Prices are GST inclusive.
 */
final class PlanService
{
    public static function periodDays(string $cycle): int
    {
        return $cycle === 'annual' ? 365 : 30;
    }

    public static function priceFor(array $plan, string $cycle): float
    {
        return money($cycle === 'annual' ? $plan['price_annual'] : $plan['price_monthly']);
    }

    /** Recompute trial/active/grace/expired from dates; persists changes. */
    public static function refreshStatus(array &$trainer): void
    {
        if ($trainer['sub_status'] === 'blocked') {
            return;
        }
        $graceDays = (int) setting('grace_days', '3');
        $end = $trainer['sub_status'] === 'trial' || !$trainer['sub_end_date']
            ? ($trainer['trial_ends_at'] ?: $trainer['sub_end_date'])
            : $trainer['sub_end_date'];
        $isTrial = $trainer['sub_status'] === 'trial' && !$trainer['sub_end_date'];

        $today = today();
        if ($end && $today <= $end) {
            $new = $isTrial ? 'trial' : 'active';
            $grace = null;
        } elseif ($end && $today <= date('Y-m-d', strtotime("$end +$graceDays days"))) {
            $new = 'grace';
            $grace = date('Y-m-d', strtotime("$end +$graceDays days"));
        } else {
            $new = 'expired';
            $grace = $end ? date('Y-m-d', strtotime("$end +$graceDays days")) : null;
        }
        if ($new !== $trainer['sub_status'] || $grace !== $trainer['grace_ends_at']) {
            DB::update('trainers', ['sub_status' => $new, 'grace_ends_at' => $grace], 'id = :id', ['id' => $trainer['id']]);
            $trainer['sub_status'] = $new;
            $trainer['grace_ends_at'] = $grace;
        }
    }

    public static function activeTraineeCount(int $trainerId): int
    {
        return (int) DB::val(
            'SELECT COUNT(*) FROM trainees WHERE trainer_id = ? AND status = "active" AND deleted_at IS NULL',
            [$trainerId]
        );
    }

    public static function planOf(array $trainer): array
    {
        $plan = $trainer['plan_id'] ? DB::one('SELECT * FROM plans WHERE id = ?', [$trainer['plan_id']]) : null;
        return $plan ?: DB::one("SELECT * FROM plans WHERE code = 'trial'");
    }

    public static function nextPlanFor(int $count): ?array
    {
        return DB::one(
            'SELECT * FROM plans WHERE is_active = 1 AND is_trial = 0 AND max_trainees >= ? ORDER BY max_trainees ASC LIMIT 1',
            [$count]
        );
    }

    /** Must be called inside a transaction before inserting/activating a trainee. */
    public static function assertCanAddTrainee(array $trainer): void
    {
        DB::one('SELECT id FROM trainers WHERE id = ? FOR UPDATE', [$trainer['id']]);
        $plan = self::planOf($trainer);
        $count = self::activeTraineeCount((int) $trainer['id']);
        if ($count + 1 > (int) $plan['max_trainees']) {
            $next = self::nextPlanFor($count + 1);
            throw new ApiException('PLAN_LIMIT_REACHED', sprintf(
                'Your %s plan allows %d active trainees. Upgrade your plan on the web to add more.',
                $plan['name'],
                $plan['max_trainees']
            ), 402, [], [
                'limit'       => (int) $plan['max_trainees'],
                'active'      => $count,
                'next_plan'   => $next ? ['name' => $next['name'], 'max_trainees' => (int) $next['max_trainees']] : null,
                'billing_url' => app_url('billing/'),
            ]);
        }
    }

    public static function updatePeak(int $trainerId): void
    {
        $c = self::activeTraineeCount($trainerId);
        DB::run('UPDATE trainers SET peak_trainees = GREATEST(peak_trainees, ?) WHERE id = ?', [$c, $trainerId]);
    }

    public static function startTrial(int $trainerId): void
    {
        $days = (int) setting('trial_days', '14');
        $trial = DB::one("SELECT * FROM plans WHERE code = 'trial'");
        $end = date('Y-m-d', strtotime('+' . ($days - 1) . ' days'));
        DB::update('trainers', [
            'plan_id'       => $trial['id'],
            'sub_status'    => 'trial',
            'trial_ends_at' => $end,
        ], 'id = :id', ['id' => $trainerId]);
        DB::insert('trainer_subscriptions', [
            'trainer_id'    => $trainerId,
            'plan_id'       => $trial['id'],
            'billing_cycle' => 'trial',
            'start_date'    => today(),
            'end_date'      => $end,
            'source'        => 'trial',
            'status'        => 'active',
        ]);
    }

    public static function currentPaidSub(int $trainerId): ?array
    {
        return DB::one(
            "SELECT * FROM trainer_subscriptions WHERE trainer_id = ? AND status = 'active' AND source <> 'trial'
             AND end_date >= CURDATE() ORDER BY end_date DESC LIMIT 1",
            [$trainerId]
        );
    }

    /**
     * Price quote for the billing portal.
     * @return array{amount: float, list_price: float, prorated_credit: float, discount: float, coupon_id: ?int, purpose: string, start_date: string, end_date: string, taxable: float, gst: float}
     */
    public static function quote(array $trainer, array $plan, string $cycle, ?string $couponCode = null): array
    {
        if (!in_array($cycle, ['monthly', 'annual'], true) || (int) $plan['is_trial'] === 1 || (int) $plan['is_active'] !== 1) {
            throw new ApiException('VALIDATION_FAILED', 'Invalid plan selection.', 422);
        }
        $active = self::activeTraineeCount((int) $trainer['id']);
        if ($active > (int) $plan['max_trainees']) {
            throw new ApiException('PLAN_LIMIT_REACHED', sprintf(
                'You have %d active trainees. Choose a plan for at least %d, or pause some trainees first.',
                $active,
                $active
            ), 422);
        }
        $list = self::priceFor($plan, $cycle);
        $credit = 0.0;
        $current = self::currentPaidSub((int) $trainer['id']);
        $purpose = $current ? 'renewal' : 'new';
        $start = today();

        if ($current) {
            $curPlan = DB::one('SELECT * FROM plans WHERE id = ?', [$current['plan_id']]);
            $isUpgrade = (int) $plan['max_trainees'] > (int) $curPlan['max_trainees'];
            if ($isUpgrade) {
                $purpose = 'upgrade';
                $totalDays = max(1, (int) ((strtotime($current['end_date']) - strtotime($current['start_date'])) / 86400) + 1);
                $leftDays = max(0, (int) ((strtotime($current['end_date']) - strtotime(today())) / 86400) + 1);
                // Value of the current period = what was paid + credit already applied to it.
                $credit = money(((float) $current['amount_total'] + (float) $current['prorated_credit']) * $leftDays / $totalDays);
            } else {
                $start = date('Y-m-d', strtotime($current['end_date'] . ' +1 day'));
            }
        } elseif ($trainer['sub_end_date'] && $trainer['sub_end_date'] >= today()) {
            $start = date('Y-m-d', strtotime($trainer['sub_end_date'] . ' +1 day'));
        }

        $discount = 0.0;
        $couponId = null;
        if ($couponCode) {
            $c = DB::one(
                'SELECT * FROM coupons WHERE code = ? AND is_active = 1 AND (valid_till IS NULL OR valid_till >= CURDATE())
                 AND (max_uses IS NULL OR used_count < max_uses)',
                [strtoupper(trim($couponCode))]
            );
            if (!$c) {
                throw new ApiException('VALIDATION_FAILED', 'This coupon is not valid.', 422, ['coupon' => 'Invalid coupon']);
            }
            $discount = $c['discount_type'] === 'percent' ? money($list * (float) $c['value'] / 100) : money($c['value']);
            $couponId = (int) $c['id'];
        }

        $amount = max(0.0, money($list - $credit - $discount));
        [$taxable, $gst] = self::splitGst($amount, (float) $plan['gst_percent']);
        $end = date('Y-m-d', strtotime($start . ' +' . (self::periodDays($cycle) - 1) . ' days'));

        return [
            'amount'          => $amount,
            'list_price'      => $list,
            'prorated_credit' => $credit,
            'discount'        => $discount,
            'coupon_id'       => $couponId,
            'purpose'         => $purpose,
            'start_date'      => $start,
            'end_date'        => $end,
            'taxable'         => $taxable,
            'gst'             => $gst,
        ];
    }

    /** GST-inclusive split: returns [taxable, gst]. */
    public static function splitGst(float $total, float $pct): array
    {
        $taxable = money($total / (1 + $pct / 100));
        return [$taxable, money($total - $taxable)];
    }

    /** Called once per paid payment, inside the payment transaction. */
    public static function applyPaidPayment(array $pay): void
    {
        $trainer = DB::one('SELECT * FROM trainers WHERE id = ? FOR UPDATE', [$pay['trainer_id']]);
        $plan = DB::one('SELECT * FROM plans WHERE id = ?', [$pay['plan_id']]);
        $days = self::periodDays($pay['billing_cycle']);

        if ($pay['purpose'] === 'upgrade') {
            $start = today();
            DB::run(
                "UPDATE trainer_subscriptions SET status = 'superseded' WHERE trainer_id = ? AND status = 'active'",
                [$trainer['id']]
            );
        } else {
            $base = ($trainer['sub_end_date'] && $trainer['sub_end_date'] >= today() && $trainer['sub_status'] !== 'trial')
                ? date('Y-m-d', strtotime($trainer['sub_end_date'] . ' +1 day'))
                : today();
            $start = $base;
            DB::run(
                "UPDATE trainer_subscriptions SET status = 'expired' WHERE trainer_id = ? AND status = 'active' AND (source = 'trial' OR end_date < CURDATE())",
                [$trainer['id']]
            );
        }
        $end = date('Y-m-d', strtotime($start . ' +' . ($days - 1) . ' days'));
        [$taxable, $gst] = self::splitGst((float) $pay['amount'], (float) $plan['gst_percent']);

        $subId = DB::insert('trainer_subscriptions', [
            'trainer_id'           => $trainer['id'],
            'plan_id'              => $plan['id'],
            'billing_cycle'        => $pay['billing_cycle'],
            'start_date'           => $start,
            'end_date'             => $end,
            'amount_total'         => $pay['amount'],
            'taxable_amount'       => $taxable,
            'gst_amount'           => $gst,
            'prorated_credit'      => $pay['prorated_credit'],
            'upgrade_from_plan_id' => $pay['purpose'] === 'upgrade' ? $trainer['plan_id'] : null,
            'source'               => $pay['source'],
            'payment_id'           => $pay['id'],
            'status'               => 'active',
        ]);
        DB::update('payments', ['subscription_id' => $subId], 'id = :id', ['id' => $pay['id']]);
        DB::update('trainers', [
            'plan_id'       => $plan['id'],
            'billing_cycle' => $pay['billing_cycle'],
            'sub_status'    => 'active',
            'sub_end_date'  => $end,
            'grace_ends_at' => null,
            'peak_trainees' => self::activeTraineeCount((int) $trainer['id']),
        ], 'id = :id', ['id' => $trainer['id']]);

        if ($pay['coupon_id']) {
            DB::run('UPDATE coupons SET used_count = used_count + 1 WHERE id = ?', [$pay['coupon_id']]);
        }

        InvoiceService::create($trainer, $pay, $subId, $plan);
        self::rewardReferral($trainer);

        NotifyService::send((int) $trainer['user_id'], 'trainer', 'Plan active', 'Your ' . $plan['name'] . ' plan is active till ' . date('d M Y', strtotime($end)) . '.', 'plan');
        activity('system', null, 'subscription_paid', 'trainers', (int) $trainer['id'], ['payment_id' => $pay['id'], 'end' => $end]);
    }

    /** First paid renewal of a referred trainer: both get 30 free days. */
    private static function rewardReferral(array $trainer): void
    {
        if (!$trainer['referred_by']) {
            return;
        }
        $ref = DB::one("SELECT * FROM referrals WHERE referred_trainer_id = ? AND status = 'pending' FOR UPDATE", [$trainer['id']]);
        if (!$ref) {
            return;
        }
        foreach ([(int) $ref['referrer_trainer_id'], (int) $trainer['id']] as $tid) {
            DB::run(
                "UPDATE trainers SET sub_end_date = DATE_ADD(GREATEST(COALESCE(sub_end_date, CURDATE()), CURDATE()), INTERVAL 30 DAY) WHERE id = ?",
                [$tid]
            );
        }
        DB::update('referrals', ['status' => 'rewarded', 'rewarded_at' => now()], 'id = :id', ['id' => $ref['id']]);
    }

    /** Owner records an offline payment (cash/UPI/bank) from the admin panel. */
    public static function recordManualPayment(array $trainer, array $plan, string $cycle, float $amount, string $mode, ?string $note, int $adminId): array
    {
        return DB::tx(static function () use ($trainer, $plan, $cycle, $amount, $mode, $note, $adminId) {
            $current = self::currentPaidSub((int) $trainer['id']);
            $purpose = $current
                ? ((int) $plan['max_trainees'] > (int) (DB::val('SELECT max_trainees FROM plans WHERE id = ?', [$current['plan_id']]) ?? 0) ? 'upgrade' : 'renewal')
                : 'new';
            $orderNo = 'FSM' . date('ymd') . strtoupper(substr(random_token(4), 0, 5));
            $id = DB::insert('payments', [
                'trainer_id'         => $trainer['id'],
                'order_no'           => $orderNo,
                'plan_id'            => $plan['id'],
                'billing_cycle'      => $cycle,
                'purpose'            => $purpose,
                'amount'             => money($amount),
                'gateway'            => 'manual',
                'gateway_order_id'   => $orderNo,
                'gateway_payment_id' => $orderNo,
                'status'             => 'paid',
                'source'             => 'manual',
                'manual_mode'        => $mode,
                'manual_note'        => $note,
                'paid_at'            => now(),
            ]);
            $pay = DB::one('SELECT * FROM payments WHERE id = ?', [$id]);
            self::applyPaidPayment($pay);
            activity('admin', $adminId, 'manual_payment', 'trainers', (int) $trainer['id'], ['amount' => $amount, 'mode' => $mode]);
            return $pay;
        });
    }
}
