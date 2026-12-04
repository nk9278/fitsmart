<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_admin(['super']);

// Back from Google
if (isset($_GET['code']) || isset($_GET['error'])) {
    if (!hash_equals((string) ($_SESSION['yt_state'] ?? ''), (string) ($_GET['state'] ?? ''))) {
        flash('Connection expired. Please click Connect again.', 'danger');
        redirect('youtube.php');
    }
    unset($_SESSION['yt_state']);
    if (isset($_GET['error'])) {
        flash('YouTube was not connected: ' . (string) $_GET['error'], 'danger');
        redirect('youtube.php');
    }
    try {
        $title = YouTubeService::connect((string) $_GET['code']);
        activity('admin', (int) $me['id'], 'youtube_connected', null, null, ['channel' => $title]);
        flash('YouTube connected: ' . $title);
    } catch (Throwable $e) {
        flash($e->getMessage(), 'danger');
    }
    redirect('youtube.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    if ($act === 'save') {
        Settings::set('youtube_client_id', trim((string) ($_POST['client_id'] ?? '')), 'videos');
        $secret = trim((string) ($_POST['client_secret'] ?? ''));
        if ($secret !== '') {
            Settings::set('youtube_client_secret', YouTubeService::encrypt($secret), 'videos');
        }
        foreach (['video_max_seconds' => [30, 600], 'video_max_mb' => [20, 2000]] as $k => [$min, $max]) {
            if (isset($_POST[$k]) && $_POST[$k] !== '') {
                Settings::set($k, (string) max($min, min($max, (int) $_POST[$k])), 'videos');
            }
        }
        activity('admin', (int) $me['id'], 'youtube_settings_saved');
        flash('Saved.');
        redirect('youtube.php');
    }
    if ($act === 'connect') {
        if (YouTubeService::clientId() === '' || YouTubeService::clientSecret() === '') {
            flash('Save the Client ID and Client secret first.', 'danger');
            redirect('youtube.php');
        }
        $_SESSION['yt_state'] = bin2hex(random_bytes(16));
        header('Location: ' . YouTubeService::authUrl($_SESSION['yt_state']));
        exit;
    }
    if ($act === 'disconnect') {
        YouTubeService::disconnect();
        activity('admin', (int) $me['id'], 'youtube_disconnected');
        flash('YouTube disconnected. New trainer videos will wait until you connect again.');
        redirect('youtube.php');
    }
}

$connected = YouTubeService::connected();
$stats = DB::one("SELECT COALESCE(SUM(upload_status='ready'),0) ready, COALESCE(SUM(upload_status IN ('queued','uploading')),0) waiting,
                         COALESCE(SUM(upload_status='failed'),0) failed FROM videos WHERE source = 'upload' AND deleted_at IS NULL");
layout_start('YouTube');
?>
<div class="row g-3">
  <div class="col-xl-7">
    <div class="fm-card mb-3">
      <div class="d-flex align-items-center gap-3 mb-2">
        <i class="bi bi-youtube" style="font-size:32px;color:#E53935"></i>
        <div>
          <div class="fw-bold">FitSmart YouTube channel</div>
          <?php if ($connected): ?>
            <div class="small">Connected: <b><?= e((string) setting('youtube_channel_title', '')) ?></b></div>
          <?php else: ?>
            <div class="small muted">Not connected. Trainer videos will wait until you connect.</div>
          <?php endif; ?>
        </div>
        <div class="ms-auto">
          <?php if ($connected): ?>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="disconnect"><button class="btn btn-ghost btn-sm" onclick="return confirm('Disconnect YouTube?')">Disconnect</button></form>
          <?php endif; ?>
          <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="connect"><button class="btn btn-fm btn-sm"><?= $connected ? 'Reconnect' : 'Connect YouTube' ?></button></form>
        </div>
      </div>
      <div class="small muted">Trainer videos are uploaded to this channel as <b>Unlisted</b>: they do not show in YouTube search and are shown in the app only to that trainer's trainees. Trainers never get access to the channel.</div>
      <div class="d-flex gap-3 mt-3 small">
        <span><?= pill('ready') ?> <?= (int) $stats['ready'] ?></span>
        <span><?= pill('queued') ?> <?= (int) $stats['waiting'] ?></span>
        <span><?= pill('failed') ?> <?= (int) $stats['failed'] ?></span>
        <a href="videos.php?source=upload" class="ms-auto">Open trainer videos →</a>
      </div>
    </div>

    <form method="post" class="fm-card">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <div class="fw-bold mb-3">Google settings</div>
      <label class="form-label small">OAuth Client ID</label>
      <input name="client_id" class="form-control mb-3" value="<?= e(YouTubeService::clientId()) ?>" placeholder="xxxx.apps.googleusercontent.com">
      <label class="form-label small">OAuth Client secret</label>
      <input name="client_secret" type="password" class="form-control mb-1" placeholder="<?= YouTubeService::clientSecret() !== '' ? 'Saved (leave empty to keep)' : '' ?>" autocomplete="off">
      <div class="small muted mb-3">Stored encrypted.</div>
      <div class="row g-3 mb-3">
        <div class="col-md-6"><label class="form-label small">Longest video (seconds)</label><input name="video_max_seconds" type="number" min="30" max="600" class="form-control" value="<?= e((string) setting('video_max_seconds', '120')) ?>"></div>
        <div class="col-md-6"><label class="form-label small">Largest file (MB)</label><input name="video_max_mb" type="number" min="20" max="2000" class="form-control" value="<?= e((string) setting('video_max_mb', '300')) ?>"></div>
      </div>
      <button class="btn btn-fm">Save</button>
    </form>
  </div>

  <div class="col-xl-5">
    <div class="fm-card">
      <div class="fw-bold mb-2">One-time setup</div>
      <ol class="small mb-0" style="line-height:1.8">
        <li>Open <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud Console</a> with the Google account that owns the FitSmart YouTube channel and create a project.</li>
        <li>APIs &amp; Services → Library → enable <b>YouTube Data API v3</b>.</li>
        <li>OAuth consent screen → External → add app name, support email and your domain. Add yourself as a test user.</li>
        <li>Credentials → Create credentials → OAuth client ID → <b>Web application</b>.</li>
        <li>Authorised redirect URI:<br><code style="user-select:all"><?= e(YouTubeService::redirectUri()) ?></code></li>
        <li>Paste the Client ID and Client secret here, Save, then click <b>Connect YouTube</b> and choose the channel.</li>
        <li>Fill the <a href="https://support.google.com/youtube/contact/yt_api_form" target="_blank" rel="noopener">YouTube API audit form</a>. Until Google approves it, videos uploaded by the app stay <b>Private</b> and trainees cannot play them.</li>
      </ol>
    </div>
  </div>
</div>
<?php layout_end();
