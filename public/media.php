<?php
declare(strict_types=1);

/** Serves private files from storage/ only with a valid signature. */
require dirname(__DIR__) . '/core/bootstrap.php';

$p = (string) ($_GET['p'] ?? '');
$e = (int) ($_GET['e'] ?? 0);
$s = (string) ($_GET['s'] ?? '');

if (!preg_match('#^[a-z]+/\d{4}/\d{2}/[a-f0-9]+(_t)?\.jpg$#', $p) || !ImageService::verify($p, $e, $s)) {
    http_response_code(403);
    exit('Forbidden');
}
$file = STORAGE_PATH . '/' . $p;
if (!is_file($file)) {
    http_response_code(404);
    exit('Not found');
}
$etag = '"' . md5($p . filemtime($file)) . '"';
header('X-Robots-Tag: noindex');
header('Cache-Control: private, max-age=604800, immutable');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($file));
readfile($file);
