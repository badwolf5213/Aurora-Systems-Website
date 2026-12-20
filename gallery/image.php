<?php
declare(strict_types=1);
require_once __DIR__ . '/gallery-lib.php';

$album = isset($_GET['album']) && is_string($_GET['album']) ? $_GET['album'] : '';
$photo = isset($_GET['photo']) && is_string($_GET['photo']) ? $_GET['photo'] : '';
$source = null;

if ($album !== '' && $photo !== '') {
    $source = gallery_safe_image($album, $photo);
} elseif (isset($_GET['path']) && is_string($_GET['path'])) {
    $resolved = gallery_album_photo_from_relative_path($_GET['path']);
    if ($resolved !== null) {
        $album = $resolved['album'];
        $photo = $resolved['photo'];
        $source = $resolved['source'];
    }
}

if ($source === null) {
    http_response_code(404);
    exit;
}

$rendered = gallery_watermarked_temp_image($source, $photo);
if ($rendered === null) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to generate the watermarked image.';
    exit;
}

header('Content-Type: ' . $rendered['mime']);
header('Content-Length: ' . (string) filesize($rendered['path']));
header('Content-Disposition: inline; filename="' . addcslashes(pathinfo($photo, PATHINFO_FILENAME) . '-watermarked.' . $rendered['extension'], '"\\') . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($rendered['path']);
@unlink($rendered['path']);
