<?php
declare(strict_types=1);
// Google sends the admin back here. The admin login cookie is "SameSite=Strict", so it is not sent on
// a redirect that starts at google.com. This page moves on to youtube.php from our own site,
// where the cookie is sent and the admin is still logged in.
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
$q = http_build_query(array_intersect_key($_GET, array_flip(['code', 'state', 'error'])));
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Connecting YouTube…</title>
<meta http-equiv="refresh" content="0;url=youtube.php?<?= htmlspecialchars($q, ENT_QUOTES) ?>">
</head><body style="font-family:sans-serif;padding:40px">Connecting YouTube… <a href="youtube.php?<?= htmlspecialchars($q, ENT_QUOTES) ?>">Continue</a></body></html>
