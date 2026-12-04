<?php
declare(strict_types=1);

/** AI cost: tokens x price per million x USD->INR (all from settings, snapshotted per request). */
final class CostService
{
    /** @return array{0: float, 1: float, 2: float, 3: float} [cost_inr, price_in, price_out, usd_rate] */
    public static function cost(int $inputTokens, int $outputTokens): array
    {
        $pin = (float) setting('ai_price_in_per_m', '0.10');
        $pout = (float) setting('ai_price_out_per_m', '0.50');
        $rate = (float) setting('usd_inr_rate', '88');
        $usd = $inputTokens * $pin / 1_000_000 + $outputTokens * $pout / 1_000_000;
        return [round($usd * $rate, 4), $pin, $pout, $rate];
    }
}
