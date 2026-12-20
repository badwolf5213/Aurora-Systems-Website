<?php
declare(strict_types=1);

require_once __DIR__ . '/gallery-lib.php';

$album = isset($_GET['album']) && is_string($_GET['album']) ? $_GET['album'] : '';
$photo = isset($_GET['photo']) && is_string($_GET['photo']) ? $_GET['photo'] : '';
$source = gallery_safe_image($album, $photo);
if ($source === null) {
    http_response_code(404);
    exit;
}

$thumbnail = gallery_ensure_thumbnail($album, $photo);
if ($thumbnail === null || !is_file($thumbnail)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to generate Gallery thumbnail.';
    exit;
}

$mtime = (int) @filemtime($source);
$etag = '"' . sha1($album . "\0" . $photo . "\0" . (string) $mtime . "\0" . (string) @filesize($thumbnail)) . '"';
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Type: image/webp');
header('Content-Length: ' . (string) filesize($thumbnail));
header('Cache-Control: public, max-age=31536000, immutable');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');
readfile($thumbnail);
