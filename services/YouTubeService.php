<?php
declare(strict_types=1);

/**
 * FitSmart's own YouTube channel (connected once by the admin).
 * Trainer videos are uploaded here as UNLISTED: not in search, shown in the app only.
 * Trainers never get access to the channel.
 *
 * Setup (Admin -> YouTube): Google Cloud project with "YouTube Data API v3" on, an OAuth client
 * (type: Web application) with the redirect URL shown on that page, then "Connect YouTube".
 * The refresh token and client secret are stored encrypted with APP_KEY.
 */
final class YouTubeService
{
    private const SCOPE = 'https://www.googleapis.com/auth/youtube';
    private static ?string $token = null;

    public static function redirectUri(): string
    {
        return app_url('admin/youtube-return.php');
    }

    public static function clientId(): string
    {
        return trim((string) setting('youtube_client_id', ''));
    }

    public static function clientSecret(): string
    {
        return (string) self::decrypt((string) setting('youtube_client_secret', ''));
    }

    public static function connected(): bool
    {
        return self::clientId() !== '' && (string) setting('youtube_refresh_token', '') !== '';
    }

    public static function authUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id'     => self::clientId(),
            'redirect_uri'  => self::redirectUri(),
            'response_type' => 'code',
            'scope'         => self::SCOPE,
            'access_type'   => 'offline',
            'prompt'        => 'consent',
            'include_granted_scopes' => 'true',
            'state'         => $state,
        ]);
    }

    /** Admin came back from Google with ?code=... */
    public static function connect(string $code): string
    {
        $r = self::http('POST', 'https://oauth2.googleapis.com/token', [
            'code' => $code, 'client_id' => self::clientId(), 'client_secret' => self::clientSecret(),
            'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code',
        ], form: true);
        if (empty($r['refresh_token'])) {
            throw new RuntimeException('Google did not return a refresh token. Remove FitSmart from your Google account permissions and connect again.');
        }
        self::$token = (string) $r['access_token'];
        Settings::set('youtube_refresh_token', self::encrypt((string) $r['refresh_token']));
        $ch = self::http('GET', 'https://www.googleapis.com/youtube/v3/channels?part=snippet&mine=true');
        $title = (string) ($ch['items'][0]['snippet']['title'] ?? '');
        if ($title === '') {
            Settings::set('youtube_refresh_token', '');
            throw new RuntimeException('This Google account has no YouTube channel. Create the channel first, then connect.');
        }
        Settings::set('youtube_channel_title', $title);
        return $title;
    }

    public static function disconnect(): void
    {
        Settings::set('youtube_refresh_token', '');
        Settings::set('youtube_channel_title', '');
    }

    private static function accessToken(): string
    {
        if (self::$token !== null) {
            return self::$token;
        }
        $refresh = self::decrypt((string) setting('youtube_refresh_token', ''));
        if (!$refresh) {
            throw new RuntimeException('YouTube is not connected.');
        }
        $r = self::http('POST', 'https://oauth2.googleapis.com/token', [
            'client_id' => self::clientId(), 'client_secret' => self::clientSecret(),
            'refresh_token' => $refresh, 'grant_type' => 'refresh_token',
        ], form: true, auth: false);
        return self::$token = (string) $r['access_token'];
    }

    /** Resumable upload of a local file. Returns the YouTube video id. */
    public static function upload(string $path, string $title, string $description): string
    {
        $meta = [
            'snippet' => [
                'title'       => mb_substr(str_replace(['<', '>'], '', $title), 0, 100),
                'description' => mb_substr(str_replace(['<', '>'], '', $description), 0, 4900),
                'categoryId'  => '26', // Howto & Style
            ],
            'status' => ['privacyStatus' => 'unlisted', 'selfDeclaredMadeForKids' => false, 'embeddable' => true],
        ];
        $size = filesize($path);
        $ch = curl_init('https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status');
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . self::accessToken(),
                'Content-Type: application/json; charset=UTF-8',
                'X-Upload-Content-Length: ' . $size,
                'X-Upload-Content-Type: video/*',
            ],
            CURLOPT_POSTFIELDS     => json_encode($meta),
            CURLOPT_HEADERFUNCTION => static function ($c, $h) use (&$headers) {
                $p = explode(':', $h, 2);
                if (count($p) === 2) {
                    $headers[strtolower(trim($p[0]))] = trim($p[1]);
                }
                return strlen($h);
            },
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || empty($headers['location'])) {
            throw new RuntimeException('YouTube start failed (' . $code . '): ' . self::errorText((string) $body));
        }

        $fh = fopen($path, 'rb');
        $ch = curl_init($headers['location']);
        curl_setopt_array($ch, [
            CURLOPT_PUT            => true,
            CURLOPT_INFILE         => $fh,
            CURLOPT_INFILESIZE     => $size,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 1800,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . self::accessToken(), 'Content-Type: video/*'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        $d = json_decode((string) $body, true);
        if (($code !== 200 && $code !== 201) || empty($d['id'])) {
            throw new RuntimeException('YouTube upload failed (' . $code . '): ' . ($err ?: self::errorText((string) $body)));
        }
        return (string) $d['id'];
    }

    public static function delete(string $videoId): void
    {
        self::http('DELETE', 'https://www.googleapis.com/youtube/v3/videos?id=' . rawurlencode($videoId), allow404: true);
    }

    /** Make a published tutorial public or back to unlisted. */
    public static function setPrivacy(string $videoId, string $privacy): void
    {
        $cur = self::http('GET', 'https://www.googleapis.com/youtube/v3/videos?part=status&id=' . rawurlencode($videoId));
        if (empty($cur['items'][0])) {
            return;
        }
        $status = $cur['items'][0]['status'];
        $status['privacyStatus'] = $privacy;
        self::http('PUT', 'https://www.googleapis.com/youtube/v3/videos?part=status', ['id' => $videoId, 'status' => $status]);
    }

    // ---------------------------------------------------------------- helpers

    private static function http(string $method, string $url, ?array $data = null, bool $form = false, bool $auth = true, bool $allow404 = false): array
    {
        $ch = curl_init($url);
        $headers = [];
        if ($auth && !str_contains($url, 'oauth2.googleapis.com')) {
            $headers[] = 'Authorization: Bearer ' . self::accessToken();
        }
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method];
        if ($data !== null) {
            if ($form) {
                $opts[CURLOPT_POSTFIELDS] = http_build_query($data);
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            } else {
                $opts[CURLOPT_POSTFIELDS] = json_encode($data);
                $headers[] = 'Content-Type: application/json';
            }
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new RuntimeException('Could not reach Google: ' . $err);
        }
        if ($code >= 400 && !($allow404 && $code === 404)) {
            throw new RuntimeException('Google error ' . $code . ': ' . self::errorText((string) $body));
        }
        return json_decode((string) $body, true) ?: [];
    }

    private static function errorText(string $body): string
    {
        $d = json_decode($body, true);
        $m = $d['error']['message'] ?? $d['error_description'] ?? $d['error'] ?? $body;
        return mb_substr(is_string($m) ? $m : json_encode($m), 0, 200);
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $iv = random_bytes(16);
        $key = hash('sha256', 'youtube|' . Env::get('APP_KEY'), true);
        return 'enc:' . base64_encode($iv . openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv));
    }

    private static function decrypt(string $enc): ?string
    {
        if ($enc === '') {
            return null;
        }
        if (!str_starts_with($enc, 'enc:')) {
            return $enc;
        }
        $raw = base64_decode(substr($enc, 4));
        $key = hash('sha256', 'youtube|' . Env::get('APP_KEY'), true);
        $p = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr($raw, 0, 16));
        return $p === false ? null : $p;
    }
}
