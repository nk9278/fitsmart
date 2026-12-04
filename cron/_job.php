<?php
declare(strict_types=1);

/** Cron helper: CLI only, with a DB lock so two runs never overlap on shared hosting. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require dirname(__DIR__) . '/core/bootstrap.php';

function run_job(string $name, int $maxMinutes, callable $fn): void
{
    $got = DB::run(
        'INSERT INTO job_runs (job, locked_until, last_started_at) VALUES (?, DATE_ADD(NOW(), INTERVAL ? MINUTE), NOW())
         ON DUPLICATE KEY UPDATE
           last_started_at = IF(locked_until IS NULL OR locked_until < NOW(), NOW(), last_started_at),
           locked_until    = IF(locked_until IS NULL OR locked_until < NOW(), DATE_ADD(NOW(), INTERVAL ? MINUTE), locked_until)',
        [$name, $maxMinutes, $maxMinutes]
    );
    $row = DB::one('SELECT last_started_at FROM job_runs WHERE job = ?', [$name]);
    if (strtotime((string) $row['last_started_at']) < time() - 5) {
        echo "$name: already running, skipped\n";
        return;
    }
    $status = 'ok';
    try {
        $status = (string) ($fn() ?? 'ok');
    } catch (Throwable $e) {
        $status = 'error: ' . $e->getMessage();
        error_log("[cron $name] " . $e->getMessage());
    }
    DB::run('UPDATE job_runs SET locked_until = NULL, last_finished_at = NOW(), last_status = ? WHERE job = ?', [substr($status, 0, 255), $name]);
    echo "$name: $status\n";
}
