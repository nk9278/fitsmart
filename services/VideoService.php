<?php
declare(strict_types=1);

/**
 * Trainer videos recorded in the app.
 * 1. The app sends the file in small parts (works on slow mobile data and within hosting limits).
 * 2. When all parts are in, the server uploads it to FitSmart's YouTube channel as unlisted,
 *    right after answering the app (and the 15-minute cron retries anything that failed).
 * 3. On success the local file is deleted and the video shows to the trainer's trainees.
 */
final class VideoService
{
    public const CHUNK_MAX = 6 * 1024 * 1024;
    private const MAX_ATTEMPTS = 3;

    public static function dir(): string
    {
        $d = STORAGE_PATH . '/videos_tmp';
        if (!is_dir($d)) {
            @mkdir($d, 0750, true);
        }
        return $d;
    }

    /** Runs the YouTube upload after the app already got its answer. */
    public static function processAfterResponse(int $videoId): void
    {
        register_shutdown_function(static function () use ($videoId) {
            ignore_user_abort(true);
            @set_time_limit(0);
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            try {
                self::process($videoId);
            } catch (Throwable $e) {
                error_log('FitSmart video upload: ' . $e->getMessage());
            }
        });
    }

    /** Upload one queued video to YouTube. Returns true when it is ready. */
    public static function process(int $videoId): bool
    {
        // Claim the row so two runs never upload the same video.
        $n = DB::run(
            "UPDATE videos SET upload_status = 'uploading', upload_attempts = upload_attempts + 1
             WHERE id = ? AND upload_status IN ('queued','failed') AND upload_attempts < ? AND deleted_at IS NULL",
            [$videoId, self::MAX_ATTEMPTS]
        )->rowCount();
        if (!$n) {
            return false;
        }
        $v = DB::one('SELECT v.*, t.center_name, t.name trainer_name FROM videos v JOIN trainers t ON t.id = v.trainer_id WHERE v.id = ?', [$videoId]);
        $path = STORAGE_PATH . '/' . $v['file_path'];
        try {
            if (!YouTubeService::connected()) {
                throw new RuntimeException('YouTube is not connected (Admin -> YouTube).');
            }
            if (!is_file($path)) {
                throw new RuntimeException('Video file is missing on the server.');
            }
            $desc = trim(($v['description'] ?? '') . "\n\nBy " . ($v['center_name'] ?: $v['trainer_name']) . " on FitSmart.");
            $yid = YouTubeService::upload($path, (string) $v['title'], $desc);
            DB::update('videos', [
                'youtube_id' => $yid, 'youtube_url' => 'https://youtu.be/' . $yid,
                'upload_status' => 'ready', 'upload_error' => null, 'status' => 'live', 'file_path' => null,
            ], 'id = :id', ['id' => $videoId]);
            @unlink($path);
            self::notifyTrainees($v);
            return true;
        } catch (Throwable $e) {
            DB::update('videos', ['upload_status' => 'failed', 'upload_error' => mb_substr($e->getMessage(), 0, 250)], 'id = :id', ['id' => $videoId]);
            error_log('FitSmart video ' . $videoId . ': ' . $e->getMessage());
            return false;
        }
    }

    /** Cron: retry failed/queued uploads (max 3 tries each). */
    public static function retryPending(int $limit = 3): int
    {
        $ids = DB::all(
            "SELECT id FROM videos WHERE source = 'upload' AND upload_status IN ('queued','failed')
             AND upload_attempts < ? AND deleted_at IS NULL ORDER BY id LIMIT $limit",
            [self::MAX_ATTEMPTS]
        );
        $ok = 0;
        foreach ($ids as $r) {
            $ok += self::process((int) $r['id']) ? 1 : 0;
        }
        // Parts of uploads that were never finished (older than 1 day) are removed.
        foreach (DB::all("SELECT id, file_path FROM videos WHERE source = 'upload' AND upload_status = 'receiving' AND created_at < NOW() - INTERVAL 1 DAY") as $r) {
            if ($r['file_path']) {
                @unlink(STORAGE_PATH . '/' . $r['file_path']);
            }
            DB::update('videos', ['upload_status' => 'failed', 'upload_error' => 'Upload was not finished.', 'deleted_at' => now(), 'file_path' => null], 'id = :id', ['id' => $r['id']]);
        }
        return $ok;
    }

    private static function notifyTrainees(array $v): void
    {
        $targets = (int) $v['assign_all']
            ? DB::all("SELECT user_id FROM trainees WHERE trainer_id = ? AND status = 'active' AND deleted_at IS NULL", [$v['trainer_id']])
            : DB::all('SELECT t.user_id FROM video_assignments a JOIN trainees t ON t.id = a.trainee_id WHERE a.video_id = ?', [$v['id']]);
        foreach ($targets as $t) {
            try {
                NotifyService::send((int) $t['user_id'], 'trainee', 'New video', 'Your coach shared a new video: ' . mb_substr((string) $v['title'], 0, 60), 'tutorial', ['video_id' => (int) $v['id']]);
            } catch (Throwable $e) {
                error_log('FitSmart video notify: ' . $e->getMessage());
            }
        }
    }

    /** Removes the video from YouTube (admin decision) and the server. */
    public static function deleteEverywhere(array $v): void
    {
        if ($v['source'] === 'upload' && $v['youtube_id']) {
            YouTubeService::delete((string) $v['youtube_id']);
        }
        if ($v['file_path']) {
            @unlink(STORAGE_PATH . '/' . $v['file_path']);
        }
        DB::update('videos', ['status' => 'hidden', 'published' => 0, 'deleted_at' => now(), 'file_path' => null], 'id = :id', ['id' => $v['id']]);
    }
}
