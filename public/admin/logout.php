<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
if ($a = admin()) {
    activity('admin', (int) $a['id'], 'logout');
}
$_SESSION = [];
session_destroy();
redirect('login.php');
