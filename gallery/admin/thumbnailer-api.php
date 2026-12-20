<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();
umask(0002);

function gallery_thumbnailer_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

$user = dc_comments_current_user();
if (!dc_comments_can_open_control_panel($user)) {
    gallery_thumbnailer_json(['ok' => false, 'error' => 'Gallery administrator access required.'], 403);
}

function gallery_thumbnailer_inventory(): array
{
    $items = [];
    $counts = ['total' => 0, 'current' => 0, 'missing' => 0, 'stale' => 0];

    foreach (gallery_all_albums() as $albumRow) {
        $album = (string) ($albumRow['slug'] ?? '');
        if ($album === '') {
            continue;
        }

        foreach (gallery_images($album) as $image) {
            $source = gallery_safe_image($album, $image);
            $thumbnail = gallery_thumbnail_cache_path($album, $image);
            if ($source === null || $thumbnail === null) {
                continue;
            }

            $sourceMtime = (int) @filemtime($source);
            $thumbExists = is_file($thumbnail) && (int) @filesize($thumbnail) > 0;
            $thumbMtime = $thumbExists ? (int) @filemtime($thumbnail) : 0;
            $state = !$thumbExists ? 'missing' : ($thumbMtime < $sourceMtime ? 'stale' : 'current');

            $counts['total']++;
            $counts[$state]++;
            $items[] = [
                'album' => $album,
                'photo' => $image,
                'state' => $state,
                'source_bytes' => (int) @filesize($source),
                'thumbnail_bytes' => $thumbExists ? (int) @filesize($thumbnail) : 0,
            ];
        }
    }

    return ['counts' => $counts, 'items' => $items];
}

$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'inventory'));
if ($action === 'inventory') {
    gallery_thumbnailer_json(['ok' => true] + gallery_thumbnailer_inventory());
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    gallery_thumbnailer_json(['ok' => false, 'error' => 'POST required.'], 405);
}

dc_comments_require_csrf();

if ($action === 'generate') {
    $album = trim((string) ($_POST['album'] ?? ''));
    $photo = basename((string) ($_POST['photo'] ?? ''));
    $force = (string) ($_POST['force'] ?? '') === '1';

    $source = gallery_safe_image($album, $photo);
    $thumbnail = gallery_thumbnail_cache_path($album, $photo);
    if ($source === null || $thumbnail === null) {
        gallery_thumbnailer_json(['ok' => false, 'error' => 'Source image not found.'], 404);
    }

    if ($force && is_file($thumbnail) && !@unlink($thumbnail)) {
        gallery_thumbnailer_json(['ok' => false, 'error' => 'Unable to remove the existing thumbnail before refresh.'], 500);
    }

    $result = gallery_ensure_thumbnail($album, $photo);
    if ($result === null || !is_file($result) || (int) @filesize($result) <= 0) {
        gallery_thumbnailer_json(['ok' => false, 'error' => 'Thumbnail generation failed.'], 500);
    }

    gallery_thumbnailer_json([
        'ok' => true,
        'album' => $album,
        'photo' => $photo,
        'thumbnail_bytes' => (int) @filesize($result),
        'source_bytes' => (int) @filesize($source),
        'sha256' => hash_file('sha256', $result) ?: '',
    ]);
}

gallery_thumbnailer_json(['ok' => false, 'error' => 'Unknown Thumbnailer action.'], 400);
