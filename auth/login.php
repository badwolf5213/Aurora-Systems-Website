<?php
declare(strict_types=1);

require __DIR__ . '/../comments/bootstrap.php';

dc_comments_start_session();
$config = dc_comments_config();

$provider = strtolower($_GET['provider'] ?? '');
$returnTo = dc_comments_safe_return($_GET['return'] ?? '/');
$state = bin2hex(random_bytes(24));

$_SESSION['oauth_state'] = $state;
$_SESSION['oauth_provider'] = $provider;
$_SESSION['oauth_return'] = $returnTo;

if ($provider === 'google') {
    if ($config['google_client_id'] === '' || $config['google_client_secret'] === '') {
        http_response_code(503);
        exit('Google sign-in is not configured yet.');
    }

    $redirectUri = $config['base_url'] . '/auth/callback-google.php';
    $query = http_build_query([
        'client_id' => $config['google_client_id'],
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'prompt' => 'select_account',
    ]);

    header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $query);
    exit;
}

if ($provider === 'facebook') {
    if ($config['facebook_client_id'] === '' || $config['facebook_client_secret'] === '') {
        http_response_code(503);
        exit('Facebook sign-in is not configured yet.');
    }

    $redirectUri = $config['base_url'] . '/auth/callback-facebook.php';
    $query = http_build_query([
        'client_id' => $config['facebook_client_id'],
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'public_profile',
        'state' => $state,
    ]);

    header('Location: https://www.facebook.com/dialog/oauth?' . $query);
    exit;
}

http_response_code(400);
echo 'Unsupported sign-in provider.';
