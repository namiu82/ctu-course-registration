<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (!isLoggedIn()) {
    header('Location: ' . appUrl('login.php'));
    exit;
}

header('Location: ' . getDefaultPortalUrl(currentUser()['roles'] ?? []));
exit;
