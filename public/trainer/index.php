<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/core/bootstrap.php';

/*
 * Trainer web dashboard (laptop). Sign in: /admin/login.php with the mobile number + OTP.
 * The page is a small app that uses the same API as the mobile app (/api/v1/trainer/...),
 * with the login token in an HttpOnly cookie.
 */
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$tok = (string) ($_COOKIE[Request::WEB_COOKIE] ?? '');
$row = ($tok !== '' && preg_match('/^[A-Za-z0-9]+$/', $tok))
    ? DB::one(
        "SELECT a.id, t.center_name, t.name FROM auth_tokens a JOIN users u ON u.id = a.user_id JOIN trainers t ON t.id = a.profile_id
         WHERE a.token_hash = ? AND a.active_role = 'trainer' AND a.revoked_at IS NULL AND a.expires_at > NOW()
         AND u.status = 'active' AND t.deleted_at IS NULL",
        [hash('sha256', $tok)]
    )
    : null;
if (!$row) {
    header('Location: ../admin/login.php');
    exit;
}
$app = e(setting('app_name', 'FitSmart'));
$v = @filemtime(dirname(__DIR__) . '/assets/js/trainer-web.js') ?: 1;
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Dashboard - <?= $app ?></title>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="../assets/css/tokens.css" rel="stylesheet"><link href="../assets/css/admin.css" rel="stylesheet">
<?php brand_head('../assets/'); ?>
<style>
  .tw-loading { padding: 60px; text-align: center; color: var(--fm-text-2); }
  .tw-row-link { cursor: pointer; }
  .tw-modal { position: fixed; inset: 0; background: rgba(15, 23, 20, .45); display: flex; align-items: flex-start; justify-content: center; padding: 6vh 16px; z-index: 1050; overflow-y: auto; }
  .tw-modal .fm-card { width: 100%; max-width: 520px; }
  .tw-toast { position: fixed; right: 20px; bottom: 20px; z-index: 1100; max-width: 380px; }
  .tw-thumb { width: 48px; height: 48px; border-radius: 12px; object-fit: cover; background: var(--fm-surface-2); }
  .tw-bar { height: 8px; border-radius: 8px; background: var(--fm-surface-2); overflow: hidden; }
  .tw-bar > div { height: 100%; background: var(--fm-primary); }
  .tw-chart { display: flex; align-items: flex-end; gap: 4px; height: 160px; }
  .tw-chart div { flex: 1; background: var(--fm-primary); border-radius: 4px 4px 0 0; min-height: 2px; }
  @media (max-width: 900px) { .fm-side { display: none; } .fm-main { padding: 14px; } }
</style>
</head>
<body>
<div class="fm-shell">
  <aside class="fm-side">
    <div class="fm-brand"><?= brand_logo('../assets/') ?></div>
    <div class="small muted px-2 mb-2"><?= e($row['center_name'] ?: $row['name']) ?></div>
    <nav class="fm-nav" id="tw-nav">
      <a href="#/home" data-r="home"><i class="bi bi-house"></i>Home</a>
      <div class="sec">Members</div>
      <a href="#/trainees" data-r="trainees"><i class="bi bi-people"></i>Trainees</a>
      <a href="#/checkins" data-r="checkins"><i class="bi bi-camera"></i>Check-ins</a>
      <div class="sec">Club</div>
      <a href="#/setup" data-r="setup"><i class="bi bi-sliders"></i>Session setup</a>
      <a href="#/stock" data-r="stock"><i class="bi bi-box-seam"></i>Stock</a>
      <a href="#/reports" data-r="reports"><i class="bi bi-graph-up"></i>Reports</a>
      <div class="sec">Content</div>
      <a href="#/videos" data-r="videos"><i class="bi bi-play-btn"></i>Videos</a>
      <a href="#/diet" data-r="diet"><i class="bi bi-journal-text"></i>Diet plans</a>
      <div class="sec">Account</div>
      <a href="logout.php"><i class="bi bi-box-arrow-right"></i>Log out</a>
    </nav>
  </aside>
  <main class="fm-main">
    <div class="fm-top">
      <h1 id="tw-title">Home</h1>
      <div class="fm-top-right">
        <select id="tw-mnav" class="form-select d-lg-none" style="min-width:160px">
          <option value="home">Home</option><option value="trainees">Trainees</option><option value="checkins">Check-ins</option>
          <option value="setup">Session setup</option><option value="stock">Stock</option><option value="reports">Reports</option>
          <option value="videos">Videos</option><option value="diet">Diet plans</option>
        </select>
        <a href="logout.php" class="btn btn-ghost btn-sm d-lg-none">Log out</a>
      </div>
    </div>
    <div id="tw-view"><div class="tw-loading">Loading…</div></div>
  </main>
</div>
<div id="tw-toast" class="tw-toast"></div>
<script src="../assets/js/trainer-web.js?v=<?= (int) $v ?>"></script>
</body>
</html>
