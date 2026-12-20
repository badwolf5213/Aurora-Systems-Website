<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();
umask(0002);

const GALLERY_TRASH_DIR = __DIR__ . '/../trash';

function gallery_trash_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function gallery_trash_require_admin(): array
{
    $user = dc_comments_current_user();
    if (!dc_comments_can_open_control_panel($user)) {
        gallery_trash_json(['ok' => false, 'error' => 'Gallery administrator access required.'], 403);
    }
    return $user;
}

function gallery_trash_atomic_json(string $path, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('Unable to encode JSON metadata.');
    }
    $temp = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($temp, $json . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Unable to write temporary JSON metadata.');
    }
    if (!@rename($temp, $path)) {
        @unlink($temp);
        throw new RuntimeException('Unable to replace JSON metadata.');
    }
    @chmod($path, 0664);
}

function gallery_trash_load_album_metadata(string $album): array
{
    $path = gallery_album_path($album);
    if ($path === null) {
        throw new RuntimeException('Album not found.');
    }
    $file = $path . '/album.json';
    if (!is_file($file)) {
        return [
            'title' => gallery_humanize(gallery_album_basename($album)),
            'description' => '',
            'cover' => '',
            'photos' => [],
        ];
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Album metadata is invalid JSON.');
    }
    if (!isset($decoded['photos']) || !is_array($decoded['photos'])) {
        $decoded['photos'] = [];
    }
    return $decoded;
}

function gallery_trash_safe_id(string $id): bool
{
    return $id !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1;
}

function gallery_trash_ensure_dir(): void
{
    if (!is_dir(GALLERY_TRASH_DIR) && !@mkdir(GALLERY_TRASH_DIR, 02775, true) && !is_dir(GALLERY_TRASH_DIR)) {
        throw new RuntimeException('Unable to create Gallery Trash directory.');
    }
    @chmod(GALLERY_TRASH_DIR, 02775);
    if (!is_writable(GALLERY_TRASH_DIR)) {
        throw new RuntimeException('Gallery Trash directory is not writable by PHP.');
    }

    $deny = GALLERY_TRASH_DIR . '/.htaccess';
    if (!is_file($deny)) {
        @file_put_contents($deny, "Options -Indexes\nRequire all denied\n", LOCK_EX);
        @chmod($deny, 0664);
    }
}

function gallery_trash_order_for_images(array $metadata, array $images): array
{
    $imageSet = array_fill_keys($images, true);
    $seen = [];
    $order = [];

    if (isset($metadata['photo_order']) && is_array($metadata['photo_order'])) {
        foreach ($metadata['photo_order'] as $orderedName) {
            if (!is_string($orderedName) || !isset($imageSet[$orderedName]) || isset($seen[$orderedName])) {
                continue;
            }
            $order[] = $orderedName;
            $seen[$orderedName] = true;
        }
    }

    foreach ($images as $image) {
        if (!isset($seen[$image])) {
            $order[] = $image;
            $seen[$image] = true;
        }
    }

    return $order;
}

function gallery_trash_insert_order(array $order, string $photo, int $position): array
{
    $order = array_values(array_filter($order, static fn (string $filename): bool => $filename !== $photo));
    $position = max(0, min($position, count($order)));
    array_splice($order, $position, 0, [$photo]);
    return array_values($order);
}

function gallery_trash_rows(): array
{
    if (!is_dir(GALLERY_TRASH_DIR)) {
        return [];
    }
    $rows = [];
    $entries = scandir(GALLERY_TRASH_DIR);
    if ($entries === false) {
        return [];
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || !gallery_trash_safe_id($entry)) {
            continue;
        }
        $dir = GALLERY_TRASH_DIR . '/' . $entry;
        $metaFile = $dir . '/metadata.json';
        if (!is_dir($dir) || !is_file($metaFile)) {
            continue;
        }
        $meta = json_decode((string) file_get_contents($metaFile), true);
        if (!is_array($meta)) {
            continue;
        }
        $stored = basename((string) ($meta['trash_filename'] ?? ''));
        if ($stored === '' || !is_file($dir . '/' . $stored)) {
            continue;
        }
        $rows[] = [
            'id' => $entry,
            'album' => (string) ($meta['original_album'] ?? ''),
            'photo' => (string) ($meta['original_filename'] ?? ''),
            'deleted_at' => (string) ($meta['deleted_at'] ?? ''),
            'deleted_by' => (string) (($meta['deleted_by']['display_name'] ?? '') ?: 'Administrator'),
            'restore_available' => gallery_album_path((string) ($meta['original_album'] ?? '')) !== null,
        ];
    }
    usort($rows, static fn(array $a, array $b): int => strcmp($b['deleted_at'], $a['deleted_at']));
    return $rows;
}

$user = gallery_trash_require_admin();
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'list'));

if ($action === 'list') {
    gallery_trash_json(['ok' => true, 'items' => gallery_trash_rows()]);
}

dc_comments_require_csrf();

if ($action === 'delete') {
    $album = gallery_normalize_album_id((string) ($_POST['album'] ?? '')) ?? '';
    $photo = basename((string) ($_POST['photo'] ?? ''));
    $source = gallery_safe_image($album, $photo);
    $albumPath = gallery_album_path($album);
    if ($source === null || $albumPath === null) {
        gallery_trash_json(['ok' => false, 'error' => 'Photo not found.'], 404);
    }

    try {
        gallery_trash_ensure_dir();
    } catch (Throwable $error) {
        gallery_trash_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }

    $id = gmdate('Ymd_His') . '_' . bin2hex(random_bytes(5));
    $trashPath = GALLERY_TRASH_DIR . '/' . $id;
    if (!@mkdir($trashPath, 02775, false)) {
        gallery_trash_json(['ok' => false, 'error' => 'Unable to create a Gallery Trash entry.'], 500);
    }

    try {
        $meta = gallery_trash_load_album_metadata($album);
        $sourceImages = gallery_images($album);
        $originalOrder = gallery_trash_order_for_images($meta, $sourceImages);
        $originalOrderIndex = array_search($photo, $originalOrder, true);
        if ($originalOrderIndex === false) {
            $originalOrderIndex = count($originalOrder);
        }

        $originalEntry = null;
        $originalEntryExists = false;
        if (array_key_exists($photo, $meta['photos'])) {
            $originalEntry = $meta['photos'][$photo];
            $originalEntryExists = true;
        }
        $originalDescription = '';
        if (is_string($originalEntry)) {
            $originalDescription = $originalEntry;
        } elseif (is_array($originalEntry) && isset($originalEntry['description']) && is_string($originalEntry['description'])) {
            $originalDescription = $originalEntry['description'];
        }
        $wasCover = ((string) ($meta['cover'] ?? '') === $photo);

        $trashMeta = [
            'id' => $id,
            'original_album' => $album,
            'original_filename' => $photo,
            'trash_filename' => $photo,
            'original_description' => $originalDescription,
            'original_photo_entry' => $originalEntryExists ? $originalEntry : null,
            'original_photo_entry_exists' => $originalEntryExists,
            'original_order_index' => (int) $originalOrderIndex,
            'was_cover' => $wasCover,
            'deleted_at' => gmdate('c'),
            'deleted_by' => [
                'id' => (int) ($user['id'] ?? 0),
                'display_name' => (string) ($user['display_name'] ?? 'Administrator'),
            ],
        ];
        gallery_trash_atomic_json($trashPath . '/metadata.json', $trashMeta);

        $sourceThumbnail = gallery_thumbnail_cache_path($album, $photo);
        if (!@rename($source, $trashPath . '/' . $photo)) {
            throw new RuntimeException('Unable to move the photo into Gallery Trash. The source album directory or Gallery Trash is not writable by the web application.');
        }
        @chmod($trashPath . '/' . $photo, 0664);

        unset($meta['photos'][$photo]);
        $remainingImages = array_values(array_filter(
            $sourceImages,
            static fn (string $filename): bool => $filename !== $photo
        ));
        $meta['photo_order'] = gallery_trash_order_for_images($meta, $remainingImages);
        if ($wasCover) {
            $meta['cover'] = $meta['photo_order'][0] ?? '';
        }
        try {
            gallery_trash_atomic_json($albumPath . '/album.json', $meta);
        } catch (Throwable $metadataError) {
            @rename($trashPath . '/' . $photo, $source);
            throw $metadataError;
        }

        if ($sourceThumbnail !== null && is_file($sourceThumbnail)) {
            @unlink($sourceThumbnail);
        }
    } catch (Throwable $error) {
        if (is_file($trashPath . '/' . $photo) && !file_exists((string) $source)) {
            @rename($trashPath . '/' . $photo, (string) $source);
        }
        if (is_file($trashPath . '/metadata.json')) {
            @unlink($trashPath . '/metadata.json');
        }
        @rmdir($trashPath);
        gallery_trash_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }

    gallery_trash_json([
        'ok' => true,
        'trash_id' => $id,
        'album_url' => '/gallery/album.php?album=' . rawurlencode($album),
    ]);
}

if ($action === 'restore') {
    $id = trim((string) ($_POST['id'] ?? ''));
    if (!gallery_trash_safe_id($id)) {
        gallery_trash_json(['ok' => false, 'error' => 'Invalid Gallery Trash entry.'], 400);
    }
    $trashPath = GALLERY_TRASH_DIR . '/' . $id;
    $metaFile = $trashPath . '/metadata.json';
    if (!is_file($metaFile)) {
        gallery_trash_json(['ok' => false, 'error' => 'Gallery Trash entry not found.'], 404);
    }
    $trashMeta = json_decode((string) file_get_contents($metaFile), true);
    if (!is_array($trashMeta)) {
        gallery_trash_json(['ok' => false, 'error' => 'Gallery Trash metadata is invalid.'], 500);
    }

    $album = gallery_normalize_album_id((string) ($trashMeta['original_album'] ?? '')) ?? '';
    $photo = basename((string) ($trashMeta['original_filename'] ?? ''));
    $stored = basename((string) ($trashMeta['trash_filename'] ?? ''));
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        gallery_trash_json(['ok' => false, 'error' => 'The original album no longer exists. Restore the album first.'], 409);
    }
    if ($photo === '' || $stored === '' || !is_file($trashPath . '/' . $stored)) {
        gallery_trash_json(['ok' => false, 'error' => 'The trashed photo file is missing.'], 404);
    }
    $destination = $albumPath . '/' . $photo;
    if (file_exists($destination)) {
        gallery_trash_json(['ok' => false, 'error' => 'A photo with the original filename already exists in that album.'], 409);
    }

    try {
        if (!@rename($trashPath . '/' . $stored, $destination)) {
            throw new RuntimeException('Unable to restore the photo to its original album. The original album directory is not writable by the web application.');
        }
        @chmod($destination, 0664);

        $meta = gallery_trash_load_album_metadata($album);
        if (!isset($meta['photos']) || !is_array($meta['photos'])) {
            $meta['photos'] = [];
        }
        $entryExists = !empty($trashMeta['original_photo_entry_exists']);
        if ($entryExists) {
            $meta['photos'][$photo] = $trashMeta['original_photo_entry'] ?? '';
        } else {
            $description = (string) ($trashMeta['original_description'] ?? '');
            if ($description !== '') {
                $meta['photos'][$photo] = ['description' => $description];
            }
        }

        $imagesAfterRestore = gallery_images($album);
        $order = gallery_trash_order_for_images($meta, $imagesAfterRestore);
        $meta['photo_order'] = gallery_trash_insert_order(
            $order,
            $photo,
            (int) ($trashMeta['original_order_index'] ?? count($order))
        );

        $wasCover = !empty($trashMeta['was_cover']);
        $currentCover = (string) ($meta['cover'] ?? '');
        if ($wasCover && ($currentCover === '' || gallery_safe_image($album, $currentCover) === null)) {
            $meta['cover'] = $photo;
        }
        try {
            gallery_trash_atomic_json($albumPath . '/album.json', $meta);
        } catch (Throwable $metadataError) {
            @rename($destination, $trashPath . '/' . $stored);
            throw $metadataError;
        }

        gallery_delete_thumbnail($album, $photo);
        @unlink($metaFile);
        @rmdir($trashPath);
    } catch (Throwable $error) {
        gallery_trash_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }

    gallery_trash_json([
        'ok' => true,
        'photo_url' => '/gallery/photo.php?album=' . rawurlencode($album) . '&photo=' . rawurlencode($photo),
    ]);
}

gallery_trash_json(['ok' => false, 'error' => 'Unknown Gallery Trash action.'], 400);
