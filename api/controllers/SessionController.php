<?php
declare(strict_types=1);

/**
 * Club sessions, selfie check-in and trainer stock.
 *
 * Trainee: takes a selfie at the club -> the session starts -> the trainer's session price
 * (default ₹250) is taken from the balance and the session items (e.g. 1 Shake + 1 Fresh tea)
 * come out of the trainer's stock. The trainer sees every check-in with the selfie and can undo it.
 */
final class SessionController
{
    // ================================================================ trainee

    /** GET /trainee/checkin : today's state for the check-in card */
    public static function traineeToday(): void
    {
        $t = Auth::$trainee;
        $tr = Auth::$trainer;
        $row = DB::one('SELECT * FROM shake_logs WHERE trainee_id = ? AND log_date = ? AND active_key = 1', [$t['id'], today()]);
        $pkg = WalletService::activePackage((int) $t['id']);
        $items = InventoryService::sessionItems((int) $tr['id']);
        $price = $pkg ? (float) $pkg['shake_price'] : (float) $tr['default_shake_price'];
        $bal = $pkg ? (float) $pkg['balance'] : 0.0;
        Response::ok([
            'checked_in'     => $row !== null,
            'session'        => $row ? self::sessionView($row) : null,
            'price'          => money($price),
            'balance'        => money($bal),
            'sessions_left'  => $price > 0 ? (int) floor(max(0, $bal) / $price) : 0,
            'includes'       => InventoryService::label($items),
            'location_check' => $tr['club_lat'] !== null,
            'club_name'      => $tr['center_name'],
        ]);
    }

    /** POST /trainee/checkin (multipart: photo, lat, lng, accuracy) */
    public static function checkin(): void
    {
        $t = Auth::$trainee;
        $tr = Auth::$trainer;
        $state = CommonController::consentState((int) Auth::$user['id'], 'trainee');
        if (!$state['complete']) {
            throw new ApiException('CONSENT_REQUIRED', 'Please review and accept the privacy notice first.', 403, [], ['consent' => $state]);
        }
        if (CommonController::centreStatus($tr) === 'paused') {
            throw new ApiException('PLAN_EXPIRED', 'Check-in is paused for this club right now. Please talk to your coach.', 402);
        }
        RateLimiter::enforce('checkin:' . $t['id'], 8, 3600, 'Too many tries. Please wait a little and try again.');

        if (DB::val('SELECT id FROM shake_logs WHERE trainee_id = ? AND log_date = ? AND active_key = 1', [$t['id'], today()])) {
            throw new ApiException('DUPLICATE', 'You have already checked in today.', 409);
        }

        // Location: only when the coach has saved the club location.
        $lat = Request::input('lat');
        $lng = Request::input('lng');
        $acc = min(100.0, max(0.0, (float) Request::input('accuracy', 0)));
        $distance = null;
        $hasLoc = is_numeric($lat) && is_numeric($lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180;
        if ($tr['club_lat'] !== null) {
            if (!$hasLoc) {
                throw new ApiException('LOCATION_REQUIRED', 'Turn on location so we can see you are at the club.', 422);
            }
            $distance = (int) round(self::metres((float) $lat, (float) $lng, (float) $tr['club_lat'], (float) $tr['club_lng']));
            $allowed = (int) $tr['club_radius_m'] + $acc;
            if ($distance > $allowed) {
                throw new ApiException('TOO_FAR', sprintf('You seem to be about %s away from the club. Check in when you reach the club.', self::distanceText($distance)), 422, [], ['distance_m' => $distance]);
            }
        }

        $f = Request::file('photo');
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw ApiException::validation(['photo' => 'Please take a selfie.']);
        }
        $stored = ImageService::store($f, 'selfies', 720);

        try {
            $row = WalletService::tickShake($t, today(), (int) $tr['id'], [
                'source' => 'selfie', 'selfie_path' => $stored['path'], 'selfie_thumb' => $stored['thumb'],
                'lat' => $hasLoc ? round((float) $lat, 7) : null, 'lng' => $hasLoc ? round((float) $lng, 7) : null,
                'distance_m' => $distance,
            ]);
        } catch (ApiException $e) {
            @unlink(STORAGE_PATH . '/' . $stored['path']);
            if ($stored['thumb']) {
                @unlink(STORAGE_PATH . '/' . $stored['thumb']);
            }
            throw match ($e->errorCode) {
                'INSUFFICIENT_BALANCE' => new ApiException('INSUFFICIENT_BALANCE', 'Your balance is not enough for today\'s session. Please ask your coach to add credit.', 409, [], $e->extra),
                'PACKAGE_EXPIRED'      => new ApiException('PACKAGE_EXPIRED', 'You have no active credit. Please ask your coach to add credit.', 409),
                'DUPLICATE'            => new ApiException('DUPLICATE', 'You have already checked in today.', 409),
                default                => $e,
            };
        }
        activity('trainee', (int) $t['id'], 'selfie_checkin', 'shake_logs', (int) $row['id'], ['distance_m' => $distance]);
        try {
            NotifyService::send((int) $tr['user_id'], 'trainer', 'Check-in', sprintf('%s started today\'s session.', $t['name']), 'checkin', ['trainee_id' => (int) $t['id']]);
        } catch (Throwable $e) {
            error_log('FitSmart checkin notify: ' . $e->getMessage());
        }
        $pkg = WalletService::activePackage((int) $t['id']);
        $price = $pkg ? (float) $pkg['shake_price'] : (float) $row['amount'];
        Response::ok([
            'session'       => self::sessionView(DB::one('SELECT * FROM shake_logs WHERE id = ?', [$row['id']])),
            'balance'       => money($row['balance_after']),
            'sessions_left' => $price > 0 ? (int) floor(max(0, (float) $row['balance_after']) / $price) : 0,
        ], 'Session started. Enjoy your workout!');
    }

    // ================================================================ trainer: check-ins

    /** GET /trainer/checkins?date=YYYY-MM-DD */
    public static function checkins(): void
    {
        $tid = (int) Auth::$trainer['id'];
        $date = (string) Request::query('date', today());
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = today();
        }
        $rows = DB::all(
            "SELECT sl.*, t.name, t.avatar_color, t.photo_path FROM shake_logs sl JOIN trainees t ON t.id = sl.trainee_id
             WHERE sl.trainer_id = ? AND sl.log_date = ? AND sl.active_key = 1 ORDER BY sl.id DESC",
            [$tid, $date]
        );
        $active = (int) DB::val("SELECT COUNT(*) FROM trainees WHERE trainer_id = ? AND status = 'active' AND deleted_at IS NULL", [$tid]);
        Response::ok([
            'date'      => $date,
            'count'     => count($rows),
            'active'    => $active,
            'income'    => money(array_sum(array_map(static fn($r) => (float) $r['amount'], $rows))),
            'items'     => array_map(static fn($r) => self::sessionView($r) + [
                'trainee_id' => (int) $r['trainee_id'], 'name' => $r['name'], 'avatar_color' => $r['avatar_color'],
                'photo_url' => ImageService::url($r['photo_path']),
            ], $rows),
        ]);
    }

    // ================================================================ trainer: session setup

    /** GET /trainer/session-setup */
    public static function setup(): void
    {
        Response::ok(self::setupData());
    }

    /** PUT /trainer/session-setup {price?, items?: [{product_id, qty}], club_lat?, club_lng?, club_radius_m?, clear_location?} */
    public static function saveSetup(): void
    {
        Auth::requireTrainerWritable();
        $tr = Auth::$trainer;
        $tid = (int) $tr['id'];
        $body = Request::body();
        $d = Validator::make($body, [
            'price'         => 'nullable|numeric|min:1|max:5000',
            'club_lat'      => 'nullable|numeric',
            'club_lng'      => 'nullable|numeric',
            'club_radius_m' => 'nullable|int|min:50|max:2000',
        ]);
        DB::tx(static function () use ($d, $body, $tid) {
            $upd = [];
            if (isset($d['price'])) {
                $upd['default_shake_price'] = money($d['price']);
                // New price for the coming sessions of current members (each past session keeps its own price).
                DB::run("UPDATE trainee_packages SET shake_price = ? WHERE trainer_id = ? AND status = 'active' AND deleted_at IS NULL", [money($d['price']), $tid]);
            }
            if (!empty($body['clear_location'])) {
                $upd['club_lat'] = null;
                $upd['club_lng'] = null;
            } elseif (isset($d['club_lat'], $d['club_lng'])) {
                if (abs((float) $d['club_lat']) > 90 || abs((float) $d['club_lng']) > 180) {
                    throw ApiException::validation(['club_lat' => 'Location is not valid. Please try again.']);
                }
                $upd['club_lat'] = round((float) $d['club_lat'], 7);
                $upd['club_lng'] = round((float) $d['club_lng'], 7);
            }
            if (isset($d['club_radius_m'])) {
                $upd['club_radius_m'] = (int) $d['club_radius_m'];
            }
            if ($upd) {
                DB::update('trainers', $upd, 'id = :id', ['id' => $tid]);
            }
            if (isset($body['items']) && is_array($body['items'])) {
                DB::run('DELETE FROM session_items WHERE trainer_id = ?', [$tid]);
                foreach (array_slice($body['items'], 0, 10) as $it) {
                    $pid = (int) ($it['product_id'] ?? 0);
                    $qty = round((float) ($it['qty'] ?? 1), 2);
                    if ($qty <= 0 || $qty > 20) {
                        continue;
                    }
                    if (!DB::val("SELECT id FROM trainer_products WHERE id = ? AND trainer_id = ? AND status = 'active'", [$pid, $tid])) {
                        continue;
                    }
                    DB::run('INSERT INTO session_items (trainer_id, product_id, qty) VALUES (?,?,?) ON DUPLICATE KEY UPDATE qty = VALUES(qty)', [$tid, $pid, $qty]);
                }
            }
        });
        Auth::$trainer = DB::one('SELECT * FROM trainers WHERE id = ?', [$tid]);
        activity('trainer', $tid, 'session_setup_saved');
        Response::ok(self::setupData(), 'Saved.');
    }

    private static function setupData(): array
    {
        $tr = DB::one('SELECT * FROM trainers WHERE id = ?', [Auth::$trainer['id']]);
        $items = InventoryService::sessionItems((int) $tr['id']);
        return [
            'price'         => money($tr['default_shake_price']),
            'items'         => array_map(static fn($i) => [
                'product_id' => (int) $i['product_id'], 'name' => $i['name'], 'unit' => $i['unit'],
                'qty' => InventoryService::num((float) $i['qty']), 'stock' => InventoryService::num((float) $i['stock']),
            ], $items),
            'includes'      => InventoryService::label($items),
            'club_lat'      => $tr['club_lat'] !== null ? (float) $tr['club_lat'] : null,
            'club_lng'      => $tr['club_lng'] !== null ? (float) $tr['club_lng'] : null,
            'club_radius_m' => (int) $tr['club_radius_m'],
            'join_credit'   => money((float) setting('join_credit_inr', '500')),
            'products'      => self::productList((int) $tr['id']),
        ];
    }

    // ================================================================ trainer: products / stock

    /** GET /trainer/products */
    public static function products(): void
    {
        Response::ok(self::productList((int) Auth::$trainer['id']));
    }

    private static function productList(int $tid): array
    {
        $rows = DB::all("SELECT * FROM trainer_products WHERE trainer_id = ? AND status = 'active' ORDER BY name", [$tid]);
        $inSession = array_map('intval', array_column(DB::all('SELECT product_id FROM session_items WHERE trainer_id = ?', [$tid]), 'product_id'));
        return array_map(static fn($p) => InventoryService::view($p) + ['in_session' => in_array((int) $p['id'], $inSession, true)], $rows);
    }

    /** POST /trainer/products {name, unit?, stock?, low_stock?, price?} */
    public static function productCreate(): void
    {
        Auth::requireTrainerWritable();
        $tid = (int) Auth::$trainer['id'];
        $d = self::productInput(true);
        if (DB::val("SELECT id FROM trainer_products WHERE trainer_id = ? AND name = ? AND status = 'active'", [$tid, $d['name']])) {
            throw ApiException::validation(['name' => 'You already have a product with this name.']);
        }
        if ((int) DB::val("SELECT COUNT(*) FROM trainer_products WHERE trainer_id = ? AND status = 'active'", [$tid]) >= 200) {
            throw ApiException::validation(['name' => 'You can keep up to 200 products.']);
        }
        $id = DB::tx(static function () use ($tid, $d) {
            $id = DB::insert('trainer_products', [
                'trainer_id' => $tid, 'name' => $d['name'], 'unit' => $d['unit'] ?? 'serving', 'stock' => 0,
                'low_stock' => $d['low_stock'] ?? 5, 'price' => $d['price'] ?? null,
            ]);
            if (!empty($d['stock'])) {
                InventoryService::move($tid, $id, (float) $d['stock'], 'add', null, 'Opening stock');
            }
            return $id;
        });
        Response::ok(InventoryService::view(DB::one('SELECT * FROM trainer_products WHERE id = ?', [$id])), 'Product added.');
    }

    /** PUT /trainer/products/{id} {name?, unit?, low_stock?, price?} */
    public static function productUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        $prod = self::ownProduct((int) $p['id']);
        $d = self::productInput(false);
        unset($d['stock']);
        if (isset($d['name']) && DB::val("SELECT id FROM trainer_products WHERE trainer_id = ? AND name = ? AND status = 'active' AND id <> ?", [$prod['trainer_id'], $d['name'], $prod['id']])) {
            throw ApiException::validation(['name' => 'You already have a product with this name.']);
        }
        if ($d) {
            DB::update('trainer_products', $d, 'id = :id', ['id' => $prod['id']]);
        }
        Response::ok(InventoryService::view(DB::one('SELECT * FROM trainer_products WHERE id = ?', [$prod['id']])), 'Saved.');
    }

    /** DELETE /trainer/products/{id} : archive (history is kept) */
    public static function productDelete(array $p): void
    {
        Auth::requireTrainerWritable();
        $prod = self::ownProduct((int) $p['id']);
        DB::update('trainer_products', ['status' => 'archived'], 'id = :id', ['id' => $prod['id']]);
        DB::run('DELETE FROM session_items WHERE product_id = ?', [$prod['id']]);
        Response::ok(['id' => (int) $prod['id']], 'Product removed.');
    }

    /** POST /trainer/products/{id}/stock {mode: add|set, qty, note?} */
    public static function productStock(array $p): void
    {
        Auth::requireTrainerWritable();
        $prod = self::ownProduct((int) $p['id']);
        $d = Validator::make(Request::body(), [
            'mode' => 'required|string|in:add,set',
            'qty'  => 'required|numeric|min:0|max:100000',
            'note' => 'nullable|string|max:150',
        ]);
        DB::tx(static function () use ($prod, $d) {
            $cur = (float) DB::val('SELECT stock FROM trainer_products WHERE id = ? FOR UPDATE', [$prod['id']]);
            if ($d['mode'] === 'add') {
                if ((float) $d['qty'] <= 0) {
                    throw ApiException::validation(['qty' => 'Enter how much stock came in.']);
                }
                InventoryService::move((int) $prod['trainer_id'], (int) $prod['id'], (float) $d['qty'], 'add', null, $d['note'] ?? null);
            } else {
                $diff = round((float) $d['qty'] - $cur, 2);
                if (abs($diff) >= 0.01) {
                    InventoryService::move((int) $prod['trainer_id'], (int) $prod['id'], $diff, 'adjust', null, $d['note'] ?? 'Stock count');
                }
            }
        });
        Response::ok(InventoryService::view(DB::one('SELECT * FROM trainer_products WHERE id = ?', [$prod['id']])), 'Stock updated.');
    }

    /** GET /trainer/products/{id}/moves */
    public static function productMoves(array $p): void
    {
        $prod = self::ownProduct((int) $p['id']);
        $rows = DB::all(
            "SELECT m.*, t.name trainee_name FROM stock_moves m
             LEFT JOIN shake_logs sl ON m.reason IN ('session','undo') AND sl.id = m.ref_id
             LEFT JOIN trainees t ON t.id = sl.trainee_id
             WHERE m.product_id = ? ORDER BY m.id DESC LIMIT 50",
            [$prod['id']]
        );
        Response::ok([
            'product' => InventoryService::view($prod),
            'moves'   => array_map(static fn($m) => [
                'qty' => InventoryService::num((float) $m['qty']), 'stock_after' => InventoryService::num((float) $m['stock_after']),
                'reason' => $m['reason'], 'note' => $m['note'] ?: ($m['trainee_name'] ? ($m['reason'] === 'undo' ? 'Undo: ' : 'Session: ') . $m['trainee_name'] : null),
                'at' => date('d M, h:i A', strtotime($m['created_at'])),
            ], $rows),
        ]);
    }

    // ================================================================ helpers

    private static function ownProduct(int $id): array
    {
        $prod = DB::one("SELECT * FROM trainer_products WHERE id = ? AND trainer_id = ? AND status = 'active'", [$id, Auth::$trainer['id']]);
        if (!$prod) {
            throw ApiException::notFound('Product');
        }
        return $prod;
    }

    private static function productInput(bool $create): array
    {
        $d = Validator::make(Request::body(), [
            'name'      => ($create ? 'required' : 'nullable') . '|string|min:2|max:80',
            'unit'      => 'nullable|string|min:1|max:20',
            'stock'     => 'nullable|numeric|min:0|max:100000',
            'low_stock' => 'nullable|numeric|min:0|max:100000',
            'price'     => 'nullable|numeric|min:0|max:1000000',
        ]);
        foreach (['name', 'unit'] as $k) {
            if (isset($d[$k])) {
                $d[$k] = trim(strip_tags((string) $d[$k]));
            }
        }
        return $d;
    }

    private static function sessionView(array $r): array
    {
        $items = json_decode((string) ($r['items_json'] ?? ''), true) ?: [];
        return [
            'id'         => (int) $r['id'],
            'date'       => $r['log_date'],
            'time'       => date('h:i A', strtotime($r['created_at'])),
            'amount'     => money($r['amount']),
            'source'     => $r['source'] ?? 'trainer',
            'items'      => $items,
            'includes'   => InventoryService::label($items),
            'selfie_url' => ImageService::url($r['selfie_path'] ?? null),
            'selfie_thumb_url' => ImageService::url(($r['selfie_thumb'] ?? null) ?: ($r['selfie_path'] ?? null)),
            'distance_m' => isset($r['distance_m']) ? (int) $r['distance_m'] : null,
        ];
    }

    private static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    private static function distanceText(int $m): string
    {
        return $m >= 1000 ? round($m / 1000, 1) . ' km' : $m . ' m';
    }
}
