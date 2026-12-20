<?php
declare(strict_types=1);

require_once __DIR__ . '/gallery-lib.php';

$album = gallery_normalize_album_id((string) ($_GET['album'] ?? ''));
if ($album === null || $album === '') {
    http_response_code(404);
    exit;
}

$cover = gallery_category_cover_info($album);
if (!is_array($cover)) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $cover['mime']);
header('Content-Disposition: inline; filename="' . addcslashes($cover['filename'], "\"\\") . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');

$size = @filesize($cover['path']);
if (is_int($size) && $size >= 0) {
    header('Content-Length: ' . $size);
}

readfile($cover['path']);
