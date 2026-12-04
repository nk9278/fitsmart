<?php
declare(strict_types=1);

/**
 * Trainer videos recorded in the app -> FitSmart's YouTube channel (unlisted).
 * Flow: agreement (once) -> POST /trainer/videos/upload -> parts -> finish -> YouTube in the background.
 * Published tutorials (chosen by the admin) are open to everyone in the app.
 */
final class VideoController
{
    public const AGREEMENT_VERSION = 'videos-2026-12';

    public const AGREEMENT = [
        'You made this video, or you have the right to share it, including any music, images and people shown in it.',
        'Anyone who appears in the video has agreed to be in it.',
        'You give FitSmart a permanent, worldwide, free right to store, show, edit, publish and reuse this video in the FitSmart app, website and FitSmart YouTube channel, including after you stop using FitSmart.',
        'You will not claim payment or ownership against FitSmart for these uses, and you will not file copyright claims against FitSmart for them.',
        'Videos are uploaded as unlisted on FitSmart\'s YouTube channel and shown in the app only to your trainees, unless FitSmart publishes them in Tutorials.',
        'You can ask FitSmart to remove a video. Videos shown only to your trainees are removed from them at once and from YouTube within 7 days. FitSmart decides on published tutorials.',
        'FitSmart may hide or remove any video that breaks these terms or the law.',
    ];

    private static function agreed(): bool
    {
        return (bool) DB::val("SELECT id FROM consents WHERE user_id = ? AND purpose = 'trainer_videos' AND withdrawn_at IS NULL", [Auth::$user['id']]);
    }

    /** GET /trainer/videos/agreement */
    public static function agreement(): void
    {
        Response::ok([
            'accepted'    => self::agreed(),
            'version'     => self::AGREEMENT_VERSION,
            'title'       => 'Video content agreement',
            'intro'       => 'By uploading videos to FitSmart, you confirm that:',
            'points'      => self::AGREEMENT,
            'max_seconds' => (int) setting('video_max_seconds', '120'),
            'ready'       => YouTubeService::connected(),
        ]);
    }

    /** POST /trainer/videos/agreement {agree: true} */
    public static function accept(): void
    {
        if (!filter_var(Request::input('agree', false), FILTER_VALIDATE_BOOLEAN)) {
            throw ApiException::validation(['agree' => 'Please tick "I agree" to continue.']);
        }
        if (!self::agreed()) {
            DB::insert('consents', [
                'user_id' => Auth::$user['id'], 'purpose' => 'trainer_videos', 'policy_version' => self::AGREEMENT_VERSION,
                'ip' => client_ip(), 'device' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'app'), 0, 100),
            ]);
            activity('trainer', (int) Auth::$trainer['id'], 'video_agreement_accepted', null, null, ['version' => self::AGREEMENT_VERSION]);
        }
        Response::ok(['accepted' => true], 'Thank you.');
    }

    /** POST /trainer/videos/upload {title, category?, description?, assign_all?, trainee_ids?, size, duration_sec} */
    public static function start(): void
    {
        Auth::requireTrainerWritable();
        $tid = (int) Auth::$trainer['id'];
        if (!self::agreed()) {
            throw new ApiException('AGREEMENT_REQUIRED', 'Please accept the video content agreement first.', 403);
        }
        if (!YouTubeService::connected()) {
            throw new ApiException('VIDEO_NOT_READY', 'Video upload is not switched on yet. Please try again later.', 503);
        }
        $d = Validator::make(Request::body(), [
            'title'        => 'required|string|min:3|max:100',
            'category'     => 'nullable|string|in:diet,exercise,shake,lifestyle,other',
            'description'  => 'nullable|string|max:1000',
            'assign_all'   => 'nullable|bool',
            'size'         => 'required|int|min:10000',
            'duration_sec' => 'required|int|min:1|max:3600',
        ]);
        $maxSec = (int) setting('video_max_seconds', '120');
        if ((int) $d['duration_sec'] > $maxSec + 2) {
            throw ApiException::validation(['duration_sec' => sprintf('Videos can be up to %s. Please record a shorter one.', self::secText($maxSec))]);
        }
        $maxBytes = (int) setting('video_max_mb', '300') * 1024 * 1024;
        if ((int) $d['size'] > $maxBytes) {
            throw ApiException::validation(['size' => 'This video file is too large. Please record again.']);
        }
        $plan = PlanService::planOf(Auth::$trainer);
        if (!(int) $plan['tutorials_enabled']) {
            throw new ApiException('FORBIDDEN', 'Tutorials are not included in your plan.', 403);
        }
        $count = (int) DB::val('SELECT COUNT(*) FROM videos WHERE trainer_id = ? AND deleted_at IS NULL', [$tid]);
        if ($count >= (int) $plan['video_limit']) {
            throw new ApiException('PLAN_LIMIT_REACHED', 'Video limit reached for your plan.', 402);
        }
        RateLimiter::enforce('video:start:' . $tid, 20, 86400, 'You have uploaded many videos today. Please try again tomorrow.');

        $assignAll = !isset($d['assign_all']) || $d['assign_all'] ? 1 : 0;
        VideoService::dir();
        $id = DB::insert('videos', [
            'trainer_id' => $tid, 'title' => trim(strip_tags($d['title'])), 'description' => isset($d['description']) ? trim(strip_tags($d['description'])) : null,
            'category' => $d['category'] ?? 'exercise', 'source' => 'upload', 'upload_status' => 'receiving',
            'file_size' => (int) $d['size'], 'duration_sec' => (int) $d['duration_sec'],
            'youtube_url' => null, 'youtube_id' => null, 'assign_all' => $assignAll, 'status' => 'hidden',
        ]);
        DB::update('videos', ['file_path' => 'videos_tmp/' . $id . '_' . random_token(8) . '.mp4'], 'id = :id', ['id' => $id]);
        if (!$assignAll) {
            foreach (array_map('intval', (array) Request::input('trainee_ids', [])) as $traineeId) {
                Policy::trainerTrainee($traineeId);
                DB::run('INSERT IGNORE INTO video_assignments (video_id, trainee_id) VALUES (?,?)', [$id, $traineeId]);
            }
        }
        Response::ok(['id' => $id, 'chunk_size' => 2 * 1024 * 1024, 'bytes_received' => 0]);
    }

    /** POST /trainer/videos/{id}/chunk (multipart: chunk, offset) */
    public static function chunk(array $p): void
    {
        $v = self::own((int) $p['id']);
        if ($v['upload_status'] !== 'receiving') {
            throw new ApiException('CONFLICT', 'This upload is already complete.', 409);
        }
        $offset = (int) Request::input('offset', -1);
        if ($offset !== (int) $v['bytes_received']) {
            // The app resumes from what the server already has.
            throw new ApiException('OFFSET_MISMATCH', 'Resuming upload.', 409, [], ['bytes_received' => (int) $v['bytes_received']]);
        }
        $f = Request::file('chunk');
        if (!$f || (int) $f['size'] <= 0 || (int) $f['size'] > VideoService::CHUNK_MAX) {
            throw ApiException::validation(['chunk' => 'Upload part is missing or too large.']);
        }
        if ($offset + (int) $f['size'] > (int) $v['file_size']) {
            throw ApiException::validation(['chunk' => 'Upload is larger than expected.']);
        }
        $path = STORAGE_PATH . '/' . $v['file_path'];
        $in = fopen($f['tmp_name'], 'rb');
        $out = fopen($path, $offset === 0 ? 'wb' : 'ab');
        if (!$in || !$out) {
            throw new RuntimeException('Cannot write video file');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        clearstatcache(true, $path);
        $have = (int) filesize($path);
        DB::update('videos', ['bytes_received' => $have], 'id = :id', ['id' => $v['id']]);
        Response::ok(['bytes_received' => $have, 'size' => (int) $v['file_size']]);
    }

    /** POST /trainer/videos/{id}/finish */
    public static function finish(array $p): void
    {
        $v = self::own((int) $p['id']);
        if ($v['upload_status'] !== 'receiving') {
            Response::ok(self::view($v));
            return;
        }
        $path = STORAGE_PATH . '/' . $v['file_path'];
        clearstatcache(true, $path);
        if (!is_file($path) || (int) filesize($path) !== (int) $v['file_size']) {
            throw new ApiException('OFFSET_MISMATCH', 'Some parts are missing. Resuming upload.', 409, [], ['bytes_received' => is_file($path) ? (int) filesize($path) : 0]);
        }
        $head = (string) file_get_contents($path, false, null, 0, 16);
        $mime = function_exists('mime_content_type') ? (string) @mime_content_type($path) : '';
        if (!str_starts_with($mime, 'video/') && !str_contains(substr($head, 4, 8), 'ftyp')) {
            @unlink($path);
            DB::update('videos', ['upload_status' => 'failed', 'upload_error' => 'Not a video file', 'deleted_at' => now(), 'file_path' => null], 'id = :id', ['id' => $v['id']]);
            throw ApiException::validation(['video' => 'This file is not a video.']);
        }
        DB::update('videos', ['upload_status' => 'queued', 'upload_attempts' => 0], 'id = :id', ['id' => $v['id']]);
        activity('trainer', (int) $v['trainer_id'], 'video_uploaded', 'videos', (int) $v['id']);
        VideoService::processAfterResponse((int) $v['id']);
        Response::ok(self::view(DB::one('SELECT * FROM videos WHERE id = ?', [$v['id']])), 'Uploaded. It will be ready in a few minutes.');
    }

    /** POST /trainer/videos/{id}/retry */
    public static function retry(array $p): void
    {
        $v = self::own((int) $p['id']);
        if ($v['upload_status'] !== 'failed' || !$v['file_path'] || !is_file(STORAGE_PATH . '/' . $v['file_path'])) {
            throw new ApiException('CONFLICT', 'This video cannot be retried. Please record it again.', 409);
        }
        DB::update('videos', ['upload_status' => 'queued', 'upload_attempts' => 0, 'upload_error' => null], 'id = :id', ['id' => $v['id']]);
        VideoService::processAfterResponse((int) $v['id']);
        Response::ok(self::view(DB::one('SELECT * FROM videos WHERE id = ?', [$v['id']])), 'Trying again.');
    }

    /** GET /common/tutorials : videos the admin published for everyone */
    public static function tutorials(): void
    {
        $rows = DB::all(
            "SELECT v.id, v.title, v.description, v.category, v.youtube_id, v.duration_sec, t.center_name
             FROM videos v JOIN trainers t ON t.id = v.trainer_id
             WHERE v.published = 1 AND v.deleted_at IS NULL AND v.youtube_id IS NOT NULL AND v.admin_hidden = 0
             ORDER BY v.published_at DESC, v.id DESC LIMIT 100"
        );
        Response::ok(array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'description' => $r['description'], 'category' => $r['category'],
            'youtube_id' => $r['youtube_id'], 'thumbnail' => 'https://i.ytimg.com/vi/' . $r['youtube_id'] . '/hqdefault.jpg',
            'duration_sec' => $r['duration_sec'] !== null ? (int) $r['duration_sec'] : null, 'coach' => $r['center_name'],
        ], $rows));
    }

    // ---------------------------------------------------------------- helpers

    private static function own(int $id): array
    {
        $v = DB::one("SELECT * FROM videos WHERE id = ? AND trainer_id = ? AND source = 'upload' AND deleted_at IS NULL", [$id, Auth::$trainer['id']]);
        if (!$v) {
            throw ApiException::notFound('Video');
        }
        return $v;
    }

    private static function view(array $v): array
    {
        return [
            'id' => (int) $v['id'], 'title' => $v['title'], 'category' => $v['category'], 'upload_status' => $v['upload_status'],
            'bytes_received' => (int) $v['bytes_received'], 'size' => (int) $v['file_size'], 'youtube_id' => $v['youtube_id'],
        ];
    }

    private static function secText(int $s): string
    {
        return $s % 60 === 0 ? ($s / 60) . ' minute' . ($s === 60 ? '' : 's') : $s . ' seconds';
    }
}
