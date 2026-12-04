<?php
declare(strict_types=1);

/**
 * Meal photo -> calorie estimate via Claude (Anthropic Messages API).
 * Only the resized photo and meal type are sent. No name, phone or other personal data.
 * Driver: mock (fixtures) or claude (live, needs ANTHROPIC_API_KEY).
 */
final class AiService
{
    private const PROMPT = <<<TXT
You estimate food calories from a photo of a meal, mostly Indian home food.
Meal type: %s.
Return ONLY valid JSON, no other text, in this exact shape:
{"is_food": true, "confidence": 0.0, "items": [{"name": "", "portion": "", "kcal": 0, "protein_g": 0, "carbs_g": 0, "fat_g": 0}]}
Rules: confidence is 0 to 1. Use common Indian portion words (1 katori, 2 roti, 1 cup). If the photo is not food, return {"is_food": false, "confidence": 0, "items": []}.
TXT;

    /**
     * @return array{ok: bool, is_food: bool, confidence: float, items: array, kcal: int, protein_g: float, carbs_g: float, fat_g: float, error: ?string}
     */
    public static function analyse(string $absPhotoPath, string $mealType, array $trainee, ?int $mealLogId): array
    {
        $driver = Env::get('AI_DRIVER', 'mock');
        $model = setting('ai_model', 'claude-haiku-5-5');
        $t0 = microtime(true);
        $in = 0;
        $out = 0;
        $status = 'success';
        $error = null;
        $parsed = null;

        try {
            if ($driver === 'claude') {
                [$text, $in, $out] = self::callClaude($absPhotoPath, $mealType, $model);
            } else {
                [$text, $in, $out] = self::mock($absPhotoPath);
            }
            $parsed = self::parse($text);
            if ($parsed === null) {
                $status = 'failed';
                $error = 'bad_json';
            }
        } catch (Throwable $e) {
            $status = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'failed';
            $error = substr($e->getMessage(), 0, 250);
        }

        [$cost, $pin, $pout, $rate] = CostService::cost($in, $out);
        DB::insert('ai_requests', [
            'trainer_id'      => $trainee['trainer_id'],
            'trainee_id'      => $trainee['id'],
            'meal_log_id'     => $mealLogId,
            'model'           => $driver === 'claude' ? $model : 'mock',
            'input_tokens'    => $in,
            'output_tokens'   => $out,
            'price_in_per_m'  => $pin,
            'price_out_per_m' => $pout,
            'usd_rate'        => $rate,
            'cost_inr'        => $cost,
            'latency_ms'      => (int) ((microtime(true) - $t0) * 1000),
            'status'          => $status,
            'counts_to_cap'   => $status === 'success' ? 1 : 0, // failed calls never use a photo slot
            'error'           => $error,
            'req_date'        => today(),
        ]);

        if ($status !== 'success' || $parsed === null) {
            return ['ok' => false, 'is_food' => false, 'confidence' => 0.0, 'items' => [], 'kcal' => 0, 'protein_g' => 0.0, 'carbs_g' => 0.0, 'fat_g' => 0.0, 'error' => $error];
        }
        return $parsed + ['ok' => true, 'error' => null];
    }

    private static function callClaude(string $path, string $mealType, string $model): array
    {
        $key = (string) Env::get('ANTHROPIC_API_KEY');
        if ($key === '') {
            throw new RuntimeException('AI key missing');
        }
        $body = json_encode([
            'model'      => $model,
            'max_tokens' => 600,
            'thinking'   => ['type' => 'disabled'], // short JSON answer; thinking would use up the tokens
            'messages'   => [[
                'role'    => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode((string) file_get_contents($path))]],
                    ['type' => 'text', 'text' => sprintf(self::PROMPT, $mealType)],
                ],
            ]],
        ]);
        $attempt = 0;
        while (true) {
            $attempt++;
            $ch = curl_init('https://api.anthropic.com/v1/messages');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_HTTPHEADER     => [
                    'content-type: application/json',
                    'x-api-key: ' . $key,
                    'anthropic-version: 2023-06-01',
                ],
                CURLOPT_POSTFIELDS     => $body,
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($resp === false) {
                throw new RuntimeException($err ?: 'request failed');
            }
            if (($code === 429 || $code >= 500) && $attempt < 2) {
                usleep(800000);
                continue;
            }
            $data = json_decode((string) $resp, true);
            if ($code !== 200 || !is_array($data)) {
                throw new RuntimeException('AI HTTP ' . $code);
            }
            $text = '';
            foreach ($data['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $text .= $block['text'];
                }
            }
            return [$text, (int) ($data['usage']['input_tokens'] ?? 0), (int) ($data['usage']['output_tokens'] ?? 0)];
        }
    }

    /** Fixtures for development. A file name containing "nonfood" simulates a non-food photo. */
    private static function mock(string $path): array
    {
        if (str_contains($path, 'nonfood')) {
            return ['{"is_food": false, "confidence": 0, "items": []}', 1600, 20];
        }
        $json = json_encode([
            'is_food'    => true,
            'confidence' => 0.82,
            'items'      => [
                ['name' => 'Roti', 'portion' => '2 roti', 'kcal' => 240, 'protein_g' => 8, 'carbs_g' => 44, 'fat_g' => 4],
                ['name' => 'Dal', 'portion' => '1 katori', 'kcal' => 150, 'protein_g' => 9, 'carbs_g' => 20, 'fat_g' => 4],
                ['name' => 'Mixed vegetable sabzi', 'portion' => '1 katori', 'kcal' => 120, 'protein_g' => 3, 'carbs_g' => 12, 'fat_g' => 7],
            ],
        ]);
        return [$json, 1650, 160];
    }

    private static function parse(string $text): ?array
    {
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $text = $m[0];
        }
        $d = json_decode($text, true);
        if (!is_array($d) || !array_key_exists('items', $d) || !is_array($d['items'])) {
            return null;
        }
        $items = [];
        $sum = ['kcal' => 0, 'protein_g' => 0.0, 'carbs_g' => 0.0, 'fat_g' => 0.0];
        foreach (array_slice($d['items'], 0, 15) as $it) {
            $row = [
                'name'      => mb_substr(strip_tags((string) ($it['name'] ?? 'Food')), 0, 60),
                'portion'   => mb_substr(strip_tags((string) ($it['portion'] ?? '')), 0, 40),
                'kcal'      => max(0, min(3000, (int) ($it['kcal'] ?? 0))),
                'protein_g' => max(0, round((float) ($it['protein_g'] ?? 0), 1)),
                'carbs_g'   => max(0, round((float) ($it['carbs_g'] ?? 0), 1)),
                'fat_g'     => max(0, round((float) ($it['fat_g'] ?? 0), 1)),
            ];
            $items[] = $row;
            foreach ($sum as $k => $_) {
                $sum[$k] += $row[$k];
            }
        }
        return [
            'is_food'    => (bool) ($d['is_food'] ?? true),
            'confidence' => max(0, min(1, (float) ($d['confidence'] ?? 0.5))),
            'items'      => $items,
            'kcal'       => (int) $sum['kcal'],
            'protein_g'  => round($sum['protein_g'], 1),
            'carbs_g'    => round($sum['carbs_g'], 1),
            'fat_g'      => round($sum['fat_g'], 1),
        ];
    }

    /** Successful AI photos today (failed calls do not count). */
    public static function usedToday(int $traineeId): int
    {
        return (int) DB::val(
            'SELECT COUNT(*) FROM ai_requests WHERE trainee_id = ? AND req_date = CURDATE() AND counts_to_cap = 1',
            [$traineeId]
        );
    }
}
