<?php
declare(strict_types=1);

require __DIR__ . '/../comments/bootstrap.php';

dc_comments_start_session();
$returnTo = dc_comments_safe_return($_GET['return'] ?? '/');

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], '', $params['secure'], $params['httponly']);
}
session_destroy();

header('Location: ' . $returnTo);
exit;
