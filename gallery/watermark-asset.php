<?php
declare(strict_types=1);

require_once __DIR__ . '/gallery-lib.php';

$source = gallery_watermark_source_path();
if ($source === null || !is_file($source) || !is_readable($source)) {
    http_response_code(404);
    exit;
}

$info = @getimagesize($source);
$mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
    http_response_code(415);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($source));
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
readfile($source);
