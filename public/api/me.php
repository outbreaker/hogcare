<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
hogcare_require_method('GET');
$session = hogcare_require_auth(hogcare_db());
hogcare_respond(['user' => $session['user'], 'csrfToken' => $session['csrfToken']]);
