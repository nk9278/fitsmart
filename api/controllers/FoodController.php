<?php
declare(strict_types=1);

/**
 * Food and drink log for app members.
 * Flow: the user types what they had -> POST /member/food/parse shows items and calories
 * (with a question when something is unclear) -> the user confirms -> POST /member/food saves it.
 */
final class FoodController
{
    /** AI estimates per member per day (keeps cost in check). */
    private const DAILY_PARSES = 40;

    /** POST /member/food/parse {text, meal_type} */
    public static function parse(): void
    {
        $d = Validator::make(Request::body(), [
            'text'      => 'required|string|min:2|max:300',
            'meal_type' => 'required|string|in:' . implode(',', FoodService::MEALS),
        ]);
        RateLimiter::enforce('food:parse:' . Auth::$member['id'], self::DAILY_PARSES, 86400, 'You have checked a lot of food today. Please try again tomorrow.');
        $res = FoodService::parse($d['text'], $d['meal_type'], Auth::$member);
        if (!$res['items']) {
            throw ApiException::validation(['text' => 'We could not find any food or drink in that. Try something like "1 cup chai" or "2 roti, dal, rice".']);
        }
        Response::ok($res);
    }

    /** POST /member/food {meal_type, text, items:[{name, portion, kcal, protein_g, carbs_g, fat_g}], source} */
    public static function save(): void
    {
        $body = Request::body();
        $d = Validator::make($body, [
            'text'      => 'required|string|min:1|max:300',
            'meal_type' => 'required|string|in:' . implode(',', FoodService::MEALS),
            'source'    => 'nullable|string|in:ai,table,manual',
        ]);
        $raw = is_array($body['items'] ?? null) ? array_slice($body['items'], 0, 12) : [];
        $items = [];
        $sum = ['kcal' => 0, 'protein_g' => 0.0, 'carbs_g' => 0.0, 'fat_g' => 0.0];
        foreach ($raw as $it) {
            if (!is_array($it)) {
                continue;
            }
            $row = FoodService::nutrient($it);
            $items[] = $row;
            foreach ($sum as $k => $_) {
                $sum[$k] += $row[$k];
            }
        }
        if (!$items) {
            throw ApiException::validation(['items' => 'Add at least one item.']);
        }
        $id = DB::insert('member_food_logs', [
            'member_id'  => Auth::$member['id'],
            'day'        => today(),
            'meal_type'  => $d['meal_type'],
            'input_text' => mb_substr(trim($d['text']), 0, 300),
            'items_json' => json_encode($items, JSON_UNESCAPED_UNICODE),
            'kcal'       => min(9000, (int) $sum['kcal']),
            'protein_g'  => round($sum['protein_g'], 1),
            'carbs_g'    => round($sum['carbs_g'], 1),
            'fat_g'      => round($sum['fat_g'], 1),
            'source'     => $d['source'] ?? 'ai',
        ]);
        activity('member', (int) Auth::$member['id'], 'food_logged', 'member_food_logs', $id);
        Response::ok(self::todayData(), 'Saved.');
    }

    /** GET /member/food/today */
    public static function today(): void
    {
        Response::ok(self::todayData());
    }

    /** DELETE /member/food/{id} */
    public static function delete(array $p): void
    {
        $n = DB::run('DELETE FROM member_food_logs WHERE id = ? AND member_id = ?', [(int) $p['id'], Auth::$member['id']])->rowCount();
        if (!$n) {
            throw ApiException::notFound('Entry');
        }
        Response::ok(self::todayData(), 'Removed.');
    }

    public static function todayData(): array
    {
        $m = Auth::$member;
        $rows = DB::all('SELECT * FROM member_food_logs WHERE member_id = ? AND day = ? ORDER BY id', [$m['id'], today()]);
        $logs = [];
        $total = ['kcal' => 0, 'protein_g' => 0.0, 'carbs_g' => 0.0, 'fat_g' => 0.0];
        foreach ($rows as $r) {
            $logs[] = [
                'id'        => (int) $r['id'],
                'meal_type' => $r['meal_type'],
                'text'      => $r['input_text'],
                'items'     => json_decode((string) $r['items_json'], true) ?: [],
                'kcal'      => (int) $r['kcal'],
                'protein_g' => (float) $r['protein_g'],
                'carbs_g'   => (float) $r['carbs_g'],
                'fat_g'     => (float) $r['fat_g'],
                'time'      => date('h:i A', strtotime($r['created_at'])),
            ];
            foreach ($total as $k => $_) {
                $total[$k] += (float) $r[$k];
            }
        }
        $target = (int) ($m['calorie_target'] ?: 0);
        return [
            'logs'   => $logs,
            'total'  => ['kcal' => (int) $total['kcal'], 'protein_g' => round($total['protein_g'], 1), 'carbs_g' => round($total['carbs_g'], 1), 'fat_g' => round($total['fat_g'], 1)],
            'target' => $target > 0 ? $target : null,
            'ai'     => Env::get('AI_DRIVER', 'mock') === 'claude' && (string) Env::get('ANTHROPIC_API_KEY') !== '',
        ];
    }
}
