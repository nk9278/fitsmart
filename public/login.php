<?php
// Short address for the sign-in page (admins: email + password, trainers: mobile + OTP).
header('Location: admin/login.php', true, 302);
exit;
