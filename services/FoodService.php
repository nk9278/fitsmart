<?php
declare(strict_types=1);

/**
 * Food and drink typed in plain words ("1 cup chai", "thali: rice, dal, 1 roti, salad")
 * -> items with portions and calories.
 *
 * Driver: claude (AI_DRIVER=claude and ANTHROPIC_API_KEY set) or the built-in table of common
 * Indian foods. If the AI call fails, the table is used, so logging always works.
 * When something is unclear (a "cup" could be tea or coffee), the item comes back with a short
 * question and alternatives, and the app asks the user to pick one before saving.
 */
final class FoodService
{
    public const MEALS = ['breakfast', 'lunch', 'snack', 'dinner', 'drink'];

    private const PROMPT = <<<TXT
You estimate calories for food and drinks that people in India log in plain words (English, Hindi or Hinglish).
Meal: %s
Text: "%s"

Return ONLY valid JSON, no other text, in exactly this shape:
{"items":[{"name":"","portion":"","kcal":0,"protein_g":0,"carbs_g":0,"fat_g":0,"question":"","alternatives":[{"name":"","portion":"","kcal":0,"protein_g":0,"carbs_g":0,"fat_g":0}]}],"unknown":[]}

Rules:
- One item per food or drink mentioned. Use the quantity written; if none, assume one usual portion.
- Use typical Indian home portions: 1 cup tea or coffee = 150 ml, 1 glass = 250 ml, 1 katori = 150 g cooked, 1 roti = 1 medium wheat chapati without ghee, "thoda" or "a little" = half a usual portion.
- Use short English names, e.g. "Tea with milk and sugar", "Plain rice", "Dal (toor)".
- If an item is unclear (for example "a cup" could be tea or coffee, or "chai" could be with or without sugar), give the most likely choice as the item, add 1 to 3 alternatives with their own numbers, and set "question" to a very short question such as "Tea or coffee?". Otherwise "question" is "" and "alternatives" is [].
- If the text names a set meal such as a thali without listing its parts, list its usual parts as separate items.
- Never add foods that were not mentioned. Put words that are not food or drink in "unknown".
- kcal is a whole number; grams have at most one decimal.
TXT;

    private const PHOTO_PROMPT = <<<TXT
Look at this photo that a person in India took of what they are about to eat or drink.
Meal: %s

Return ONLY valid JSON, no other text, in exactly this shape:
{"is_food":true,"items":[{"name":"","portion":"","kcal":0,"protein_g":0,"carbs_g":0,"fat_g":0,"question":"","alternatives":[{"name":"","portion":"","kcal":0,"protein_g":0,"carbs_g":0,"fat_g":0}]}],"unknown":[]}

Rules:
- If the photo shows no food or drink (a person, a screen, a room, a blurry image), return {"is_food":false,"items":[],"unknown":[]}.
- One item per food or drink you can see. Estimate the portion from the plate, bowl, cup or glass size.
- Use typical Indian portions: 1 cup = 150 ml, 1 glass = 250 ml, 1 katori = 150 g cooked, 1 roti = 1 medium wheat chapati.
- Use short English names, e.g. "Tea with milk and sugar", "Plain rice", "Dal (toor)".
- If you clearly see what it is, give it with "question":"" and "alternatives":[].
- If it could be more than one thing (for example a brown drink in a cup could be tea or coffee, a curry could be dal or sambar), give the most likely one as the item, add 1 to 3 alternatives with their own numbers, and set "question" to a very short question such as "Tea or coffee?".
- For a thali, list each part you can see as a separate item.
- kcal is a whole number; grams have at most one decimal. Never invent items you cannot see.
TXT;

    /**
     * Built-in table: keyword => [name, portion unit, kcal, protein, carbs, fat, alternatives?, question?]
     * Values are for one portion of that unit.
     */
    private const TABLE = [
        // Drinks
        'chai'         => ['Tea with milk and sugar', 'cup', 70, 2, 11, 2, ['black tea', 'green tea', 'coffee'], 'Tea with milk and sugar, or another tea?'],
        'tea'          => ['Tea with milk and sugar', 'cup', 70, 2, 11, 2, ['black tea', 'green tea', 'coffee'], 'Tea with milk and sugar, or another tea?'],
        'black tea'    => ['Black tea without sugar', 'cup', 2, 0, 0, 0],
        'green tea'    => ['Green tea without sugar', 'cup', 2, 0, 0, 0],
        'coffee'       => ['Coffee with milk and sugar', 'cup', 90, 3, 12, 3, ['black coffee', 'cold coffee', 'tea'], 'Hot coffee with milk, or another coffee?'],
        'black coffee' => ['Black coffee without sugar', 'cup', 5, 0, 1, 0],
        'cold coffee'  => ['Cold coffee', 'glass', 200, 6, 28, 7],
        'cup'          => ['Tea with milk and sugar', 'cup', 70, 2, 11, 2, ['coffee', 'black tea'], 'Tea or coffee?'],
        'milk'         => ['Milk (toned)', 'glass', 150, 8, 12, 8],
        'doodh'        => ['Milk (toned)', 'glass', 150, 8, 12, 8],
        'lassi'        => ['Sweet lassi', 'glass', 220, 8, 32, 7, ['chaach'], 'Sweet lassi or salted chaach?'],
        'chaach'       => ['Chaach (buttermilk)', 'glass', 45, 3, 5, 1],
        'buttermilk'   => ['Chaach (buttermilk)', 'glass', 45, 3, 5, 1],
        'juice'        => ['Orange juice', 'glass', 110, 2, 26, 0, ['sugarcane juice', 'mixed fruit juice'], 'Which juice?'],
        'sugarcane juice' => ['Sugarcane juice', 'glass', 180, 0, 45, 0],
        'mixed fruit juice' => ['Mixed fruit juice', 'glass', 130, 1, 31, 0],
        'coconut water' => ['Coconut water', 'glass', 45, 2, 9, 0],
        'nariyal pani' => ['Coconut water', 'glass', 45, 2, 9, 0],
        'shake'        => ['Protein shake with milk', 'glass', 220, 20, 22, 5, ['fruit milkshake'], 'Protein shake or fruit milkshake?'],
        'protein shake' => ['Protein shake with milk', 'glass', 220, 20, 22, 5],
        'fruit milkshake' => ['Fruit milkshake', 'glass', 250, 8, 38, 7],
        'smoothie'     => ['Fruit smoothie', 'glass', 180, 5, 34, 3],
        'cola'         => ['Soft drink (cola)', 'can', 140, 0, 35, 0],
        'coke'         => ['Soft drink (cola)', 'can', 140, 0, 35, 0],
        'soft drink'   => ['Soft drink (cola)', 'can', 140, 0, 35, 0],
        'water'        => ['Water', 'glass', 0, 0, 0, 0],
        'pani'         => ['Water', 'glass', 0, 0, 0, 0],
        'beer'         => ['Beer', 'bottle', 210, 2, 18, 0],
        // Meals and staples
        'thali'        => ['Veg thali', 'plate', 650, 20, 95, 18],
        'roti'         => ['Roti (wheat)', 'roti', 100, 3, 18, 2],
        'chapati'      => ['Roti (wheat)', 'roti', 100, 3, 18, 2],
        'phulka'       => ['Roti (wheat)', 'roti', 85, 3, 17, 1],
        'paratha'      => ['Plain paratha', 'paratha', 180, 4, 25, 7, ['aloo paratha'], 'Plain or stuffed paratha?'],
        'aloo paratha' => ['Aloo paratha', 'paratha', 260, 6, 36, 10],
        'puri'         => ['Puri', 'puri', 100, 2, 11, 5],
        'naan'         => ['Naan', 'naan', 260, 8, 45, 5],
        'rice'         => ['Plain rice', 'katori', 200, 4, 44, 0],
        'chawal'       => ['Plain rice', 'katori', 200, 4, 44, 0],
        'jeera rice'   => ['Jeera rice', 'katori', 240, 4, 44, 5],
        'biryani'      => ['Veg biryani', 'plate', 450, 10, 65, 15, ['chicken biryani'], 'Veg or chicken biryani?'],
        'chicken biryani' => ['Chicken biryani', 'plate', 550, 25, 65, 20],
        'pulao'        => ['Veg pulao', 'katori', 250, 5, 42, 7],
        'khichdi'      => ['Khichdi', 'katori', 220, 8, 36, 5],
        'dal'          => ['Dal (toor)', 'katori', 150, 9, 20, 4],
        'daal'         => ['Dal (toor)', 'katori', 150, 9, 20, 4],
        'rajma'        => ['Rajma', 'katori', 210, 11, 28, 6],
        'chole'        => ['Chole', 'katori', 240, 10, 30, 9],
        'chana'        => ['Chole', 'katori', 240, 10, 30, 9],
        'kadhi'        => ['Kadhi', 'katori', 150, 5, 12, 9],
        'sambar'       => ['Sambar', 'katori', 130, 6, 18, 4],
        'sabzi'        => ['Mixed vegetable sabzi', 'katori', 130, 3, 12, 8],
        'sabji'        => ['Mixed vegetable sabzi', 'katori', 130, 3, 12, 8],
        'aloo'         => ['Aloo sabzi', 'katori', 180, 3, 24, 8],
        'bhindi'       => ['Bhindi sabzi', 'katori', 120, 3, 10, 8],
        'paneer'       => ['Paneer sabzi', 'katori', 280, 14, 10, 20],
        'curd'         => ['Curd (plain)', 'katori', 90, 5, 7, 4],
        'dahi'         => ['Curd (plain)', 'katori', 90, 5, 7, 4],
        'raita'        => ['Raita', 'katori', 80, 4, 7, 4],
        'salad'        => ['Green salad', 'plate', 40, 2, 8, 0],
        'egg'          => ['Boiled egg', 'egg', 75, 6, 1, 5, ['omelette'], 'Boiled egg or omelette?'],
        'anda'         => ['Boiled egg', 'egg', 75, 6, 1, 5, ['omelette'], 'Boiled egg or omelette?'],
        'omelette'     => ['Omelette (2 eggs)', 'plate', 190, 13, 2, 15],
        'chicken'      => ['Chicken curry', 'katori', 260, 25, 6, 15],
        'fish'         => ['Fish curry', 'katori', 220, 22, 6, 12],
        // Breakfast and snacks
        'poha'         => ['Poha', 'plate', 250, 5, 45, 6],
        'upma'         => ['Upma', 'plate', 250, 6, 40, 8],
        'idli'         => ['Idli', 'idli', 60, 2, 12, 0],
        'dosa'         => ['Plain dosa', 'dosa', 170, 4, 28, 5, ['masala dosa'], 'Plain or masala dosa?'],
        'masala dosa'  => ['Masala dosa', 'dosa', 330, 7, 48, 12],
        'uttapam'      => ['Uttapam', 'piece', 210, 6, 35, 5],
        'bread'        => ['Bread slice', 'slice', 75, 3, 14, 1],
        'toast'        => ['Bread slice', 'slice', 75, 3, 14, 1],
        'sandwich'     => ['Veg sandwich', 'sandwich', 250, 8, 35, 9],
        'oats'         => ['Oats with milk', 'bowl', 230, 9, 36, 6],
        'cornflakes'   => ['Cornflakes with milk', 'bowl', 220, 7, 40, 4],
        'samosa'       => ['Samosa', 'piece', 260, 4, 30, 14],
        'pakora'       => ['Pakora', 'plate', 300, 6, 28, 18],
        'biscuit'      => ['Biscuits', 'biscuit', 35, 0.5, 5, 1.5],
        'namkeen'      => ['Namkeen', 'katori', 270, 6, 24, 17],
        'maggi'        => ['Instant noodles', 'pack', 350, 8, 50, 14],
        'noodles'      => ['Noodles', 'plate', 400, 9, 60, 14],
        'pizza'        => ['Pizza slice', 'slice', 280, 11, 33, 11],
        'burger'       => ['Veg burger', 'burger', 350, 9, 45, 15],
        'momos'        => ['Veg momos', 'plate', 300, 9, 45, 9],
        'sweet'        => ['Indian sweet', 'piece', 150, 2, 22, 6],
        'mithai'       => ['Indian sweet', 'piece', 150, 2, 22, 6],
        'ladoo'        => ['Ladoo', 'piece', 180, 3, 22, 9],
        'gulab jamun'  => ['Gulab jamun', 'piece', 150, 2, 22, 6],
        'ice cream'    => ['Ice cream', 'scoop', 140, 2, 17, 7],
        'chocolate'    => ['Chocolate', 'bar', 220, 3, 25, 12],
        'dry fruits'   => ['Mixed dry fruits', 'handful', 170, 5, 10, 13],
        'almonds'      => ['Almonds', 'handful', 160, 6, 6, 14],
        'peanuts'      => ['Roasted peanuts', 'handful', 170, 7, 6, 14],
        'makhana'      => ['Roasted makhana', 'katori', 110, 3, 20, 1],
        'sprouts'      => ['Sprouts salad', 'katori', 110, 7, 18, 1],
        // Fruit
        'banana'       => ['Banana', 'banana', 105, 1, 27, 0],
        'kela'         => ['Banana', 'banana', 105, 1, 27, 0],
        'apple'        => ['Apple', 'apple', 95, 0.5, 25, 0],
        'seb'          => ['Apple', 'apple', 95, 0.5, 25, 0],
        'orange'       => ['Orange', 'orange', 60, 1, 15, 0],
        'santra'       => ['Orange', 'orange', 60, 1, 15, 0],
        'papaya'       => ['Papaya', 'katori', 60, 1, 15, 0],
        'mango'        => ['Mango', 'mango', 150, 2, 38, 1],
        'grapes'       => ['Grapes', 'katori', 70, 1, 18, 0],
        'watermelon'   => ['Watermelon', 'katori', 45, 1, 11, 0],
        'guava'        => ['Guava', 'guava', 70, 3, 14, 1],
        'fruit'        => ['Mixed fruit', 'katori', 80, 1, 20, 0],
    ];

    /** Words for numbers people type. */
    private const NUMBERS = [
        'half' => 0.5, 'aadha' => 0.5, 'adha' => 0.5, 'thoda' => 0.5, 'thodi' => 0.5, 'little' => 0.5, 'small' => 0.75,
        'a' => 1, 'an' => 1, 'one' => 1, 'ek' => 1, 'two' => 2, 'do' => 2, 'three' => 3, 'teen' => 3, 'four' => 4, 'char' => 4, 'chaar' => 4,
        'five' => 5, 'paanch' => 5, 'big' => 1.5, 'large' => 1.5, 'bada' => 1.5, 'badi' => 1.5,
    ];

    /**
     * @return array{items: array, unknown: array, source: string}
     */
    public static function parse(string $text, string $meal, array $member): array
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($text)) ?? '');
        if (self::aiOn() && !self::budgetReached() && self::usedToday((int) $member['id'], 'text') < (int) setting('member_ai_text_per_day', '25')) {
            // Same words asked before (by anyone, last 7 days) -> reuse that answer, no new AI call.
            $hash = sha1('t|' . $meal . '|' . mb_strtolower($text));
            $cached = self::cached($hash, null, 7 * 86400);
            if ($cached !== null && $cached['items']) {
                return $cached + ['source' => 'ai'];
            }
            $res = self::viaClaude($text, $meal, $member, $hash);
            if ($res !== null && $res['items']) {
                return $res + ['source' => 'ai'];
            }
        }
        return self::viaTable($text) + ['source' => 'table'];
    }

    /** AI is on when the server .env has AI_DRIVER=claude and a key (the key never leaves the server). */
    public static function aiOn(): bool
    {
        return Env::get('AI_DRIVER', 'mock') === 'claude' && (string) Env::get('ANTHROPIC_API_KEY') !== ''
            && setting('ai_enabled', '1') === '1';
    }

    /** All members together: today's AI spend has reached the daily budget. */
    public static function budgetReached(): bool
    {
        $spent = (float) DB::val('SELECT COALESCE(SUM(cost_inr),0) FROM member_ai_requests WHERE req_date = ?', [today()]);
        return $spent >= (float) setting('member_ai_daily_budget_inr', '150');
    }

    /** Successful AI calls today for one member (cached answers are not counted: they cost nothing). */
    public static function usedToday(int $memberId, string $kind): int
    {
        return (int) DB::val("SELECT COUNT(*) FROM member_ai_requests WHERE member_id = ? AND req_date = ? AND kind = ? AND status = 'success'", [$memberId, today(), $kind]);
    }

    /** A saved answer for the same input. $memberId null = any member (text only). */
    private static function cached(string $hash, ?int $memberId, int $seconds): ?array
    {
        $sql = "SELECT result_json FROM member_ai_requests WHERE input_hash = ? AND status = 'success' AND result_json IS NOT NULL AND created_at >= ?";
        $args = [$hash, date('Y-m-d H:i:s', time() - $seconds)];
        if ($memberId !== null) {
            $sql .= ' AND member_id = ?';
            $args[] = $memberId;
        }
        $json = DB::val($sql . ' ORDER BY id DESC LIMIT 1', $args);
        $d = $json ? json_decode((string) $json, true) : null;
        return is_array($d) && isset($d['items']) ? $d + ['cached' => true] : null;
    }

    // ---------------------------------------------------------------- Claude

    private static function viaClaude(string $text, string $meal, array $member, string $hash): ?array
    {
        return self::ask(
            [['type' => 'text', 'text' => sprintf(self::PROMPT, $meal, str_replace('"', "'", $text))]],
            900, $member, 'text', $hash
        );
    }

    /**
     * Food photo -> items (same shape as text). The photo is shrunk in memory and never saved.
     * @return array{ok: bool, is_food: bool, items: array, unknown: array, cached?: bool}
     */
    public static function fromPhoto(string $tmpPath, string $meal, array $member): array
    {
        $hash = sha1('p|' . sha1_file($tmpPath));
        $cached = self::cached($hash, (int) $member['id'], 86400);
        if ($cached !== null) {
            return $cached + ['ok' => true];
        }
        $jpeg = self::shrink($tmpPath, 800);
        $res = self::ask([
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($jpeg)]],
            ['type' => 'text', 'text' => sprintf(self::PHOTO_PROMPT, $meal)],
        ], 900, $member, 'photo', $hash);
        if ($res === null) {
            return ['ok' => false, 'is_food' => false, 'items' => [], 'unknown' => []];
        }
        return $res + ['ok' => true];
    }

    /** Checks the upload is a real image and returns a small JPEG (max $max px, no EXIF). */
    private static function shrink(string $path, int $max): string
    {
        $info = @getimagesize($path);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ApiException::validation(['photo' => 'Please use a JPG, PNG or WebP photo.']);
        }
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG  => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
        };
        if (!$src) {
            throw ApiException::validation(['photo' => 'This photo could not be read.']);
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $max / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($dst, null, 75);
        $bytes = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        return $bytes;
    }

    /** One call to Claude; logs tokens, cost and the cleaned result (for repeat answers). */
    private static function ask(array $content, int $maxTokens, array $member, string $kind, string $hash): ?array
    {
        $model = setting('ai_model', 'claude-haiku-5-5');
        $t0 = microtime(true);
        $in = $out = 0;
        $status = 'success';
        $error = null;
        $parsed = null;
        try {
            $body = json_encode([
                'model'      => $model,
                'max_tokens' => $maxTokens,
                'thinking'   => ['type' => 'disabled'], // short JSON answer; thinking only adds cost
                'messages'   => [['role' => 'user', 'content' => $content]],
            ]);
            $ch = curl_init('https://api.anthropic.com/v1/messages');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => $kind === 'photo' ? 30 : 20,
                CURLOPT_HTTPHEADER     => [
                    'content-type: application/json',
                    'x-api-key: ' . Env::get('ANTHROPIC_API_KEY'),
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
            $data = json_decode((string) $resp, true);
            if ($code !== 200 || !is_array($data)) {
                throw new RuntimeException('AI HTTP ' . $code);
            }
            $out_text = '';
            foreach ($data['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $out_text .= $block['text'];
                }
            }
            $in = (int) ($data['usage']['input_tokens'] ?? 0);
            $out = (int) ($data['usage']['output_tokens'] ?? 0);
            $parsed = self::clean($out_text);
            if ($parsed === null) {
                $status = 'failed';
                $error = 'bad_json';
            }
        } catch (Throwable $e) {
            $status = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'failed';
            $error = substr($e->getMessage(), 0, 250);
        }
        try {
            [$cost] = CostService::cost($in, $out);
            DB::insert('member_ai_requests', [
                'member_id' => $member['id'], 'kind' => $kind, 'input_hash' => $hash,
                'model' => $model, 'input_tokens' => $in, 'output_tokens' => $out,
                'cost_inr' => $cost, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                'status' => $status, 'error' => $error, 'req_date' => today(),
                'result_json' => $parsed !== null ? json_encode($parsed, JSON_UNESCAPED_UNICODE) : null,
            ]);
        } catch (Throwable $e) {
            error_log('FitSmart member_ai_requests: ' . $e->getMessage());
        }
        return $parsed;
    }

    /** Validates and trims the AI's JSON into the shape the app expects. */
    private static function clean(string $text): ?array
    {
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $text = $m[0];
        }
        $d = json_decode($text, true);
        if (!is_array($d) || !isset($d['items']) || !is_array($d['items'])) {
            return null;
        }
        $items = [];
        foreach (array_slice($d['items'], 0, 12) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $row = self::nutrient($it);
            $row['question'] = mb_substr(strip_tags((string) ($it['question'] ?? '')), 0, 80);
            $row['alternatives'] = [];
            foreach (array_slice(is_array($it['alternatives'] ?? null) ? $it['alternatives'] : [], 0, 3) as $alt) {
                if (is_array($alt)) {
                    $row['alternatives'][] = self::nutrient($alt);
                }
            }
            if (!$row['alternatives']) {
                $row['question'] = '';
            }
            $items[] = $row;
        }
        $unknown = [];
        foreach (array_slice(is_array($d['unknown'] ?? null) ? $d['unknown'] : [], 0, 5) as $u) {
            $unknown[] = mb_substr(strip_tags((string) $u), 0, 40);
        }
        $isFood = !array_key_exists('is_food', $d) || (bool) $d['is_food'];
        return ['is_food' => $isFood && $items !== [], 'items' => $isFood ? $items : [], 'unknown' => $unknown];
    }

    /** One food row with safe numbers. Used for AI output and for what the app sends back. */
    public static function nutrient(array $it): array
    {
        return [
            'name'      => mb_substr(trim(strip_tags((string) ($it['name'] ?? 'Food'))), 0, 60) ?: 'Food',
            'portion'   => mb_substr(trim(strip_tags((string) ($it['portion'] ?? ''))), 0, 40),
            'kcal'      => max(0, min(3000, (int) round((float) ($it['kcal'] ?? 0)))),
            'protein_g' => max(0, min(300, round((float) ($it['protein_g'] ?? 0), 1))),
            'carbs_g'   => max(0, min(500, round((float) ($it['carbs_g'] ?? 0), 1))),
            'fat_g'     => max(0, min(300, round((float) ($it['fat_g'] ?? 0), 1))),
        ];
    }

    // ---------------------------------------------------------------- built-in table

    private static function viaTable(string $text): array
    {
        $lower = mb_strtolower($text);
        $lower = str_replace(['ki ', 'ka ', 'ke '], ' ', $lower);
        $parts = preg_split('/\s*(?:,|\+|;|\n|\band\b|\baur\b|\bwith\b|\bplus\b|&|\/)\s*/u', $lower) ?: [];
        $keys = array_keys(self::TABLE);
        usort($keys, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a)); // longest first: "black tea" before "tea"

        $items = [];
        $unknown = [];
        foreach ($parts as $part) {
            $part = trim(preg_replace('/^(thali|plate)\s*:\s*/', '', $part) ?? '');
            if ($part === '' || preg_match('/^(i|had|ate|drank|liya|piya|khaya|today|aaj|for|in|my)$/', $part)) {
                continue;
            }
            $found = null;
            foreach ($keys as $k) {
                if (preg_match('/\b' . preg_quote($k, '/') . 's?\b/u', $part)) {
                    $found = $k;
                    break;
                }
            }
            if ($found === null) {
                $unknown[] = mb_substr($part, 0, 40);
                continue;
            }
            $qty = self::quantity($part, $found);
            $items[] = self::row($found, $qty, true);
        }
        // "thali" alone means a usual veg thali; listing its parts is clearer for the user.
        if (count($items) === 1 && $items[0]['name'] === 'Veg thali' && !preg_match('/\d/', $text)) {
            $items = [self::row('rice', 1, false), self::row('dal', 1, false), self::row('roti', 2, false), self::row('sabzi', 1, false), self::row('salad', 1, false)];
        }
        return ['items' => $items, 'unknown' => $unknown];
    }

    private static function quantity(string $part, string $key): float
    {
        if (preg_match('/(\d+(?:\.\d+)?)/', $part, $m)) {
            return max(0.25, min(20, (float) $m[1]));
        }
        $words = preg_split('/\s+/', str_replace($key, ' ', $part)) ?: [];
        $q = 1.0;
        foreach ($words as $w) {
            if (isset(self::NUMBERS[$w])) {
                $q = $w === 'small' || $w === 'big' || $w === 'large' || $w === 'bada' || $w === 'badi' ? $q * self::NUMBERS[$w] : self::NUMBERS[$w];
            }
        }
        return $q;
    }

    private static function row(string $key, float $qty, bool $withAlternatives): array
    {
        $t = self::TABLE[$key];
        $make = static fn(array $t, float $q): array => [
            'name'      => $t[0],
            'portion'   => self::portion($q, $t[1]),
            'kcal'      => (int) round($t[2] * $q),
            'protein_g' => round($t[3] * $q, 1),
            'carbs_g'   => round($t[4] * $q, 1),
            'fat_g'     => round($t[5] * $q, 1),
        ];
        $row = $make($t, $qty);
        $row['question'] = '';
        $row['alternatives'] = [];
        if ($withAlternatives && !empty($t[6])) {
            foreach ($t[6] as $altKey) {
                if (isset(self::TABLE[$altKey])) {
                    $row['alternatives'][] = $make(self::TABLE[$altKey], $qty);
                }
            }
            $row['question'] = $row['alternatives'] ? (string) ($t[7] ?? 'Which one?') : '';
        }
        return $row;
    }

    private static function portion(float $q, string $unit): string
    {
        $n = $q == (int) $q ? (string) (int) $q : rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.');
        if ($q === 0.5) {
            $n = 'Half';
        }
        $plural = $q > 1 ? $unit . 's' : $unit;
        return $n . ' ' . $plural;
    }
}
