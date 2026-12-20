<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';

gallery_auth_start_session();
$user = dc_comments_current_user();
if (!dc_comments_can_open_control_panel($user)) {
    http_response_code(403);
    exit;
}

$previewPath = dirname(__DIR__) . '/data/watermark/watermark-preview.png';
if (!is_file($previewPath) || !is_readable($previewPath)) {
    http_response_code(404);
    exit;
}

header('Content-Type: image/png');
header('Content-Length: ' . (string) filesize($previewPath));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($previewPath);
