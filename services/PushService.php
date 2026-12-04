<?php
declare(strict_types=1);

/**
 * Sends queued notifications as push (FCM HTTP v1). Driver mock writes to storage/logs/push.log.
 * Push text never includes health data.
 */
final class PushService
{
    public static function flush(int $limit = 200): int
    {
        $rows = DB::all(
            'SELECT n.id, n.user_id, n.role, n.title, n.body, n.type FROM notifications n
             WHERE n.pushed_at IS NULL AND n.created_at > DATE_SUB(NOW(), INTERVAL 1 DAY) ORDER BY n.id LIMIT ' . $limit
        );
        $sent = 0;
        foreach ($rows as $n) {
            $tokens = DB::all(
                'SELECT DISTINCT fcm_token FROM auth_tokens WHERE user_id = ? AND active_role = ? AND fcm_token IS NOT NULL
                 AND revoked_at IS NULL AND expires_at > NOW()',
                [$n['user_id'], $n['role']]
            );
            foreach ($tokens as $t) {
                if (self::send($t['fcm_token'], $n['title'], $n['body'], ['type' => $n['type'], 'id' => (string) $n['id']])) {
                    $sent++;
                }
            }
            DB::run('UPDATE notifications SET pushed_at = NOW() WHERE id = ?', [$n['id']]);
        }
        return $sent;
    }

    public static function send(string $token, string $title, string $body, array $data = []): bool
    {
        if (Env::get('PUSH_DRIVER', 'mock') !== 'fcm') {
            @file_put_contents(STORAGE_PATH . '/logs/push.log', sprintf("[%s] %s | %s | %s\n", now(), substr($token, 0, 12), $title, $body), FILE_APPEND);
            return true;
        }
        $access = self::accessToken();
        if (!$access) {
            return false;
        }
        $ch = curl_init('https://fcm.googleapis.com/v1/projects/' . Env::get('FCM_PROJECT_ID') . '/messages:send');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $access, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['message' => [
                'token' => $token,
                'notification' => ['title' => $title, 'body' => $body],
                'data' => array_map('strval', $data),
                'android' => ['priority' => 'normal', 'notification' => ['channel_id' => 'fitsmart_general']],
            ]]),
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 404 || ($code === 400 && str_contains((string) $resp, 'UNREGISTERED'))) {
            DB::run('UPDATE auth_tokens SET fcm_token = NULL WHERE fcm_token = ?', [$token]);
        }
        return $code === 200;
    }

    /** OAuth2 token from the Firebase service account (JWT signed with RS256), cached for 50 minutes. */
    private static function accessToken(): ?string
    {
        $cache = STORAGE_PATH . '/cache/fcm_token.json';
        if (is_file($cache)) {
            $c = json_decode((string) file_get_contents($cache), true);
            if (($c['exp'] ?? 0) > time() + 60) {
                return $c['token'];
            }
        }
        $sa = json_decode((string) @file_get_contents((string) Env::get('FCM_SERVICE_ACCOUNT_JSON')), true);
        if (!$sa || empty($sa['private_key'])) {
            return null;
        }
        $b64 = static fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = time();
        $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim = $b64(json_encode(['iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
        openssl_sign("$head.$claim", $sig, $sa['private_key'], 'sha256WithRSAEncryption');
        $jwt = "$head.$claim." . $b64($sig);
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt])]);
        $res = json_decode((string) curl_exec($ch), true);
        curl_close($ch);
        if (empty($res['access_token'])) {
            return null;
        }
        file_put_contents($cache, json_encode(['token' => $res['access_token'], 'exp' => $now + 3000]));
        return $res['access_token'];
    }
}
