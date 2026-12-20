<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();

function gallery_album_admin_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function gallery_album_admin_require_user(): array
{
    $user = dc_comments_current_user();
    if (!dc_comments_can_open_control_panel($user)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Gallery administrator access required.'], 403);
    }
    return $user;
}

function gallery_album_admin_slug(string $title): string
{
    $title = trim($title);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);
        if (is_string($converted) && $converted !== '') {
            $title = $converted;
        }
    }
    $slug = preg_replace('/[^A-Za-z0-9]+/', '_', $title) ?? '';
    return trim($slug, '_');
}

function gallery_album_admin_atomic_json(string $path, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('Unable to encode album metadata.');
    }

    $payload = $json . "\n";
    $directory = dirname($path);

    // Preferred path: true atomic replace when PHP can create a sibling temp file.
    if (is_dir($directory) && is_writable($directory)) {
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $payload, LOCK_EX) !== false && @rename($tmp, $path)) {
            return;
        }
        @unlink($tmp);
    }

    // Fallback for deployments where the existing album.json is writable by PHP
    // but the album directory itself does not permit creation of sibling files.
    if (is_file($path) && is_writable($path)) {
        $handle = @fopen($path, 'c+');
        if ($handle !== false) {
            $locked = @flock($handle, LOCK_EX);
            if ($locked) {
                $ok = @ftruncate($handle, 0)
                    && @rewind($handle)
                    && @fwrite($handle, $payload) !== false
                    && @fflush($handle);
                @flock($handle, LOCK_UN);
                @fclose($handle);

                if ($ok) {
                    return;
                }
            } else {
                @fclose($handle);
            }
        }
    }

    throw new RuntimeException(
        'Album metadata is not writable by PHP. Check write access for: ' . $directory
    );
}

function gallery_album_admin_update_comment_paths(string $old, string $new): void
{
    $dbPath = dirname(__DIR__) . '/data/gallery-comments.sqlite3';
    if (!is_file($dbPath)) {
        return;
    }
    if (!is_writable($dbPath)) {
        throw new RuntimeException('Gallery comment database is not writable, so the move was not performed.');
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->beginTransaction();
    try {
        foreach (['comments', 'photo_reactions'] as $table) {
            $stmt = $pdo->prepare("UPDATE {$table} SET album_slug = :new || substr(album_slug, :start) WHERE album_slug = :old OR album_slug LIKE :prefix");
            $stmt->execute([
                ':new' => $new,
                ':start' => strlen($old) + 1,
                ':old' => $old,
                ':prefix' => $old . '/%',
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function gallery_album_admin_delete_comment_paths(string $album): void
{
    $dbPath = dirname(__DIR__) . '/data/gallery-comments.sqlite3';
    if (!is_file($dbPath)) {
        return;
    }
    if (!is_writable($dbPath)) {
        throw new RuntimeException('Gallery comment database is not writable, so the album was not deleted.');
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->beginTransaction();
    try {
        foreach (['comments', 'photo_reactions'] as $table) {
            $stmt = $pdo->prepare("DELETE FROM {$table} WHERE album_slug = :album OR album_slug LIKE :prefix");
            $stmt->execute([
                ':album' => $album,
                ':prefix' => $album . '/%',
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function gallery_album_admin_raw_metadata(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function gallery_album_admin_sort_order_for_new_child(string $parent): ?int
{
    $maxOrder = null;
    foreach (gallery_album_child_ids($parent) as $child) {
        $metadata = gallery_album_metadata($child);
        $order = $metadata['sort_order'] ?? null;
        if (is_int($order)) {
            $maxOrder = $maxOrder === null ? $order : max($maxOrder, $order);
        }
    }
    return $maxOrder === null ? null : $maxOrder + 1;
}

function gallery_album_admin_apply_sort_order(string $album, ?int $sortOrder): void
{
    $path = gallery_album_path($album);
    if ($path === null) {
        throw new RuntimeException('Album not found while updating sort order.');
    }

    $metadataPath = $path . '/album.json';
    $metadata = gallery_album_admin_raw_metadata($metadataPath);
    if ($metadata === []) {
        $metadata = gallery_album_metadata($album);
        unset($metadata['sort_order']);
    }

    if ($sortOrder === null) {
        unset($metadata['sort_order']);
    } else {
        $metadata['sort_order'] = $sortOrder;
    }

    gallery_album_admin_atomic_json($metadataPath, $metadata);
}

function gallery_album_admin_reorder_children(string $parent, array $orderedIds): void
{
    $current = gallery_album_child_ids($parent);
    $expected = $current;
    $submitted = $orderedIds;
    sort($expected, SORT_STRING);
    sort($submitted, SORT_STRING);

    if ($expected !== $submitted) {
        throw new InvalidArgumentException('Album order does not exactly match the selected parent album.');
    }

    $originals = [];
    try {
        foreach ($orderedIds as $index => $album) {
            $path = gallery_album_path($album);
            if ($path === null || gallery_album_parent_id($album) !== $parent) {
                throw new InvalidArgumentException('Invalid album in requested sort order.');
            }
            $metadataPath = $path . '/album.json';
            $originals[$album] = gallery_album_admin_raw_metadata($metadataPath);
            gallery_album_admin_apply_sort_order($album, $index);
        }
    } catch (Throwable $e) {
        foreach ($originals as $album => $metadata) {
            $path = gallery_album_path($album);
            if ($path === null || $metadata === []) {
                continue;
            }
            try {
                gallery_album_admin_atomic_json($path . '/album.json', $metadata);
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

function gallery_album_admin_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        if (!@unlink($path)) {
            throw new RuntimeException('Unable to delete album file: ' . basename($path));
        }
        return;
    }
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $itemPath = $item->getPathname();
        if ($item->isLink() || $item->isFile()) {
            if (!@unlink($itemPath)) {
                throw new RuntimeException('Unable to delete album file: ' . basename($itemPath));
            }
        } elseif (!@rmdir($itemPath)) {
            throw new RuntimeException('Unable to delete album directory: ' . basename($itemPath));
        }
    }
    if (!@rmdir($path)) {
        throw new RuntimeException('Unable to delete album directory.');
    }
}

function gallery_album_admin_metadata_for_write(string $album): array
{
    $path = gallery_album_path($album);
    if ($path === null) {
        throw new RuntimeException('Album not found while preparing metadata.');
    }

    $metadataPath = $path . '/album.json';
    $metadata = gallery_album_admin_raw_metadata($metadataPath);
    if ($metadata !== []) {
        return $metadata;
    }

    $current = gallery_album_metadata($album);
    $metadata = [
        'title' => (string) ($current['title'] ?? gallery_humanize(gallery_album_basename($album))),
        'description' => (string) ($current['description'] ?? ''),
        'cover' => (string) ($current['cover'] ?? ''),
        'photos' => is_array($current['photos'] ?? null) && ($current['photos'] ?? []) !== []
            ? $current['photos']
            : new stdClass(),
    ];

    foreach (['header_image'] as $key) {
        if (isset($current[$key]) && is_string($current[$key]) && trim($current[$key]) !== '') {
            $metadata[$key] = trim($current[$key]);
        }
    }

    if (isset($current['photo_order']) && is_array($current['photo_order']) && $current['photo_order'] !== []) {
        $metadata['photo_order'] = array_values($current['photo_order']);
    }
    if (isset($current['sort_order']) && is_int($current['sort_order'])) {
        $metadata['sort_order'] = $current['sort_order'];
    }

    return $metadata;
}

function gallery_album_admin_remap_category_cover_tree(string $oldAlbum, string $newAlbum): void
{
    $oldAlbum = gallery_normalize_album_id($oldAlbum) ?? '';
    $newAlbum = gallery_normalize_album_id($newAlbum) ?? '';
    if ($oldAlbum === '' || $newAlbum === '' || $oldAlbum === $newAlbum) {
        return;
    }

    $map = gallery_category_cover_map();
    if ($map === []) {
        return;
    }

    $changed = false;
    foreach ($map as $album => $filename) {
        if (!is_string($album) || !is_string($filename)) {
            continue;
        }
        if ($album !== $oldAlbum && !str_starts_with($album, $oldAlbum . '/')) {
            continue;
        }

        $suffix = $album === $oldAlbum ? '' : substr($album, strlen($oldAlbum));
        unset($map[$album]);
        $map[$newAlbum . $suffix] = basename($filename);
        $changed = true;
    }

    if ($changed) {
        gallery_category_cover_save_map($map);
    }
}

function gallery_album_admin_rows(): array
{
    return array_map(static function (array $album): array {
        $albumId = (string) $album['slug'];
        $metadata = gallery_album_metadata($albumId);
        $images = gallery_images($albumId);
        $selectedCover = isset($metadata['cover']) && is_string($metadata['cover']) && in_array($metadata['cover'], $images, true)
            ? $metadata['cover']
            : '';

        return [
            'id' => $albumId,
            'title' => $album['title'],
            'parent' => gallery_album_parent_id($albumId),
            'description' => (string) ($metadata['description'] ?? ''),
            'depth' => (int) ($album['depth'] ?? 0),
            'photos' => (int) $album['own_count'],
            'total_photos' => (int) $album['count'],
            'subalbums' => (int) $album['child_count'],
            'custom_cover_url' => gallery_category_cover_url($albumId),
            'gallery_cover' => $selectedCover,
            'gallery_images' => array_map(static function (string $filename) use ($albumId): array {
                return [
                    'filename' => $filename,
                    'title' => gallery_image_title($filename),
                    'url' => gallery_image_url($albumId, $filename),
                ];
            }, $images),
        ];
    }, gallery_all_albums());
}

gallery_album_admin_require_user();
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'list'));

if ($action === 'list') {
    gallery_album_admin_json(['ok' => true, 'albums' => gallery_album_admin_rows()]);
}

dc_comments_require_csrf();

if ($action === 'create') {
    $title = trim((string) ($_POST['title'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $parent = gallery_normalize_album_id((string) ($_POST['parent'] ?? ''));
    if ($title === '' || strlen($title) > 120) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album name is required and must be 120 characters or fewer.'], 400);
    }
    if (strlen($description) > 4000) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album description is too long.'], 400);
    }
    if ($parent === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Invalid parent album.'], 400);
    }
    if ($parent !== '' && gallery_album_path($parent) === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Parent album not found.'], 404);
    }

    $slug = gallery_album_admin_slug($title);
    if ($slug === '') {
        gallery_album_admin_json(['ok' => false, 'error' => 'Unable to create a safe directory name from that album name.'], 400);
    }
    $id = $parent === '' ? $slug : $parent . '/' . $slug;
    if (gallery_album_path($id) !== null || file_exists(GALLERY_ALBUMS_DIR . '/' . $id)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'An album with that name already exists in the selected location.'], 409);
    }

    $parentPath = $parent === '' ? GALLERY_ALBUMS_DIR : gallery_album_path($parent);
    if ($parentPath === null || !is_writable($parentPath)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'The selected parent directory is not writable by PHP.'], 500);
    }
    $path = $parentPath . '/' . $slug;
    if (!@mkdir($path, 0775, false)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Unable to create album directory.'], 500);
    }
    try {
        $metadata = [
            'title' => $title,
            'description' => $description,
            'cover' => '',
            'photos' => new stdClass(),
        ];
        $sortOrder = gallery_album_admin_sort_order_for_new_child($parent);
        if ($sortOrder !== null) {
            $metadata['sort_order'] = $sortOrder;
        }
        gallery_album_admin_atomic_json($path . '/album.json', $metadata);
    } catch (Throwable $e) {
        @rmdir($path);
        gallery_album_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    gallery_album_admin_json(['ok' => true, 'album' => $id]);
}

if ($action === 'reorder') {
    $parent = gallery_normalize_album_id((string) ($_POST['parent'] ?? ''));
    if ($parent === null || ($parent !== '' && gallery_album_path($parent) === null)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Parent album not found.'], 404);
    }

    $decoded = json_decode((string) ($_POST['order'] ?? ''), true);
    if (!is_array($decoded)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Invalid album sort order.'], 400);
    }

    $orderedIds = [];
    foreach ($decoded as $value) {
        if (!is_string($value)) {
            gallery_album_admin_json(['ok' => false, 'error' => 'Invalid album sort order.'], 400);
        }
        $album = gallery_normalize_album_id($value);
        if ($album === null || $album === '' || gallery_album_parent_id($album) !== $parent) {
            gallery_album_admin_json(['ok' => false, 'error' => 'Sort order contains an album outside the selected parent.'], 400);
        }
        $orderedIds[] = $album;
    }

    if (count($orderedIds) !== count(array_unique($orderedIds))) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Sort order contains duplicate albums.'], 400);
    }

    try {
        gallery_album_admin_reorder_children($parent, $orderedIds);
    } catch (InvalidArgumentException $e) {
        gallery_album_admin_json(['ok' => false, 'error' => $e->getMessage()], 400);
    } catch (Throwable $e) {
        gallery_album_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }

    gallery_album_admin_json(['ok' => true, 'parent' => $parent, 'order' => $orderedIds]);
}

if ($action === 'set_gallery_cover') {
    $album = gallery_normalize_album_id((string) ($_POST['album'] ?? ''));
    $photo = trim((string) ($_POST['photo'] ?? ''));

    if ($album === null || $album === '' || gallery_album_path($album) === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }

    $images = gallery_images($album);
    if ($photo !== '' && !in_array($photo, $images, true)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'The selected photo does not belong to this album.'], 400);
    }

    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }

    $metadataPath = $albumPath . '/album.json';
    $metadata = gallery_album_admin_raw_metadata($metadataPath);

    if ($metadata === []) {
        $current = gallery_album_metadata($album);
        $metadata = [
            'title' => (string) ($current['title'] ?? gallery_humanize(gallery_album_basename($album))),
            'description' => (string) ($current['description'] ?? ''),
            'cover' => '',
            'photos' => is_array($current['photos'] ?? null) ? $current['photos'] : new stdClass(),
        ];
    }

    $metadata['cover'] = $photo;

    try {
        gallery_album_admin_atomic_json($metadataPath, $metadata);
    } catch (Throwable $e) {
        gallery_album_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }

    gallery_album_admin_json([
        'ok' => true,
        'album' => $album,
        'cover' => $photo,
    ]);
}

if ($action === 'edit') {
    $album = gallery_normalize_album_id((string) ($_POST['album'] ?? ''));
    $title = trim((string) ($_POST['title'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $parent = gallery_normalize_album_id((string) ($_POST['parent'] ?? ''));

    if ($album === null || $album === '' || gallery_album_path($album) === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }
    if ($title === '' || strlen($title) > 120) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album name is required and must be 120 characters or fewer.'], 400);
    }
    if (strlen($description) > 4000) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album description is too long.'], 400);
    }
    if ($parent === null || ($parent !== '' && gallery_album_path($parent) === null)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Destination parent album not found.'], 404);
    }
    if ($parent === $album || ($parent !== '' && str_starts_with($parent . '/', $album . '/'))) {
        gallery_album_admin_json(['ok' => false, 'error' => 'An album cannot be moved inside itself or one of its own subalbums.'], 400);
    }

    $source = gallery_album_path($album);
    $currentParent = gallery_album_parent_id($album);
    $currentMetadata = gallery_album_metadata($album);
    $currentTitle = (string) ($currentMetadata['title'] ?? gallery_humanize(gallery_album_basename($album)));
    $titleChanged = $title !== $currentTitle;
    $newBasename = $titleChanged ? gallery_album_admin_slug($title) : gallery_album_basename($album);

    if ($newBasename === '') {
        gallery_album_admin_json(['ok' => false, 'error' => 'Unable to create a safe directory name from that album name.'], 400);
    }

    $newId = $parent === '' ? $newBasename : $parent . '/' . $newBasename;
    $destinationParentPath = $parent === '' ? GALLERY_ALBUMS_DIR : gallery_album_path($parent);
    if ($destinationParentPath === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Destination parent album not found.'], 404);
    }
    $destination = $destinationParentPath . '/' . $newBasename;

    if ($newId !== $album && file_exists($destination)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'An album with that directory name already exists at the destination.'], 409);
    }
    if (!is_writable(dirname((string) $source)) || ($newId !== $album && !is_writable((string) $destinationParentPath))) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Source or destination directory is not writable by PHP.'], 500);
    }

    $originalMetadata = gallery_album_admin_raw_metadata((string) $source . '/album.json');
    $metadata = gallery_album_admin_metadata_for_write($album);
    $metadata['title'] = $title;
    $metadata['description'] = $description;

    if ($parent !== $currentParent) {
        $destinationSortOrder = gallery_album_admin_sort_order_for_new_child($parent);
        if ($destinationSortOrder === null) {
            unset($metadata['sort_order']);
        } else {
            $metadata['sort_order'] = $destinationSortOrder;
        }
    }

    $renamedDirectory = false;
    if ($newId !== $album) {
        if (!@rename((string) $source, $destination)) {
            gallery_album_admin_json(['ok' => false, 'error' => 'Unable to move or rename the album directory.'], 500);
        }
        $renamedDirectory = true;
    } else {
        $destination = (string) $source;
    }

    try {
        gallery_album_admin_atomic_json($destination . '/album.json', $metadata);
        if ($newId !== $album) {
            gallery_album_admin_update_comment_paths($album, $newId);
            gallery_album_admin_remap_category_cover_tree($album, $newId);
        }
    } catch (Throwable $e) {
        if ($renamedDirectory) {
            @rename($destination, (string) $source);
        }
        if ($originalMetadata !== [] && is_dir((string) $source)) {
            try {
                gallery_album_admin_atomic_json((string) $source . '/album.json', $originalMetadata);
            } catch (Throwable) {
            }
        }
        if ($newId !== $album) {
            try {
                gallery_album_admin_update_comment_paths($newId, $album);
                gallery_album_admin_remap_category_cover_tree($newId, $album);
            } catch (Throwable) {
            }
        }
        gallery_album_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }

    gallery_album_admin_json([
        'ok' => true,
        'album' => $newId,
        'title' => $title,
        'parent' => $parent,
        'description' => $description,
        'moved' => $newId !== $album,
    ]);
}

if ($action === 'move') {
    $album = gallery_normalize_album_id((string) ($_POST['album'] ?? ''));
    $parent = gallery_normalize_album_id((string) ($_POST['parent'] ?? ''));
    if ($album === null || $album === '' || gallery_album_path($album) === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }
    if ($parent === null || ($parent !== '' && gallery_album_path($parent) === null)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Destination parent album not found.'], 404);
    }
    if ($parent === $album || ($parent !== '' && str_starts_with($parent . '/', $album . '/'))) {
        gallery_album_admin_json(['ok' => false, 'error' => 'An album cannot be moved inside itself or one of its own subalbums.'], 400);
    }

    $currentParent = gallery_album_parent_id($album);
    if ($parent === $currentParent) {
        gallery_album_admin_json(['ok' => true, 'album' => $album, 'unchanged' => true]);
    }

    $basename = gallery_album_basename($album);
    $newId = $parent === '' ? $basename : $parent . '/' . $basename;
    $source = gallery_album_path($album);
    $originalMetadata = gallery_album_admin_raw_metadata((string) $source . '/album.json');
    $destinationSortOrder = gallery_album_admin_sort_order_for_new_child($parent);
    $destinationParentPath = $parent === '' ? GALLERY_ALBUMS_DIR : gallery_album_path($parent);
    $destination = $destinationParentPath . '/' . $basename;

    if (file_exists($destination)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'An album with that directory name already exists at the destination.'], 409);
    }
    if (!is_writable(dirname((string) $source)) || !is_writable((string) $destinationParentPath)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Source or destination directory is not writable by PHP.'], 500);
    }

    if (!@rename((string) $source, $destination)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Unable to move the album directory.'], 500);
    }
    try {
        gallery_album_admin_apply_sort_order($newId, $destinationSortOrder);
        gallery_album_admin_update_comment_paths($album, $newId);
        gallery_album_admin_remap_category_cover_tree($album, $newId);
    } catch (Throwable $e) {
        @rename($destination, (string) $source);
        if ($originalMetadata !== [] && is_dir((string) $source)) {
            try {
                gallery_album_admin_atomic_json((string) $source . '/album.json', $originalMetadata);
            } catch (Throwable) {
            }
        }
        try {
            gallery_album_admin_update_comment_paths($newId, $album);
        } catch (Throwable) {
        }
        gallery_album_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }

    gallery_album_admin_json(['ok' => true, 'album' => $newId]);
}

if ($action === 'rename') {
    $album = gallery_normalize_album_id((string) ($_POST['album'] ?? ''));
    $title = trim((string) ($_POST['title'] ?? ''));
    if ($album === null || $album === '' || gallery_album_path($album) === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }
    if ($title === '' || strlen($title) > 120) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album name is required and must be 120 characters or fewer.'], 400);
    }

    $source = gallery_album_path($album);
    $parent = gallery_album_parent_id($album);
    $oldBasename = gallery_album_basename($album);
    $newBasename = gallery_album_admin_slug($title);
    if ($newBasename === '') {
        gallery_album_admin_json(['ok' => false, 'error' => 'Unable to create a safe directory name from that album name.'], 400);
    }

    $newId = $parent === '' ? $newBasename : $parent . '/' . $newBasename;
    $destinationParent = $parent === '' ? GALLERY_ALBUMS_DIR : gallery_album_path($parent);
    if ($destinationParent === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Parent album not found.'], 404);
    }
    $destination = $destinationParent . '/' . $newBasename;
    if ($newId !== $album && file_exists($destination)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'An album with that name already exists in this location.'], 409);
    }
    if (!is_writable(dirname((string) $source))) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album directory is not writable by PHP.'], 500);
    }

    $originalMetadata = gallery_album_admin_raw_metadata((string) $source . '/album.json');
    $metadata = $originalMetadata;
    $metadata['title'] = $title;

    $renamedDirectory = false;
    if ($newId !== $album) {
        if (!@rename((string) $source, $destination)) {
            gallery_album_admin_json(['ok' => false, 'error' => 'Unable to rename the album directory.'], 500);
        }
        $renamedDirectory = true;
    } else {
        $destination = (string) $source;
    }

    try {
        gallery_album_admin_atomic_json($destination . '/album.json', $metadata);
        if ($newId !== $album) {
            gallery_album_admin_update_comment_paths($album, $newId);
            gallery_album_admin_remap_category_cover_tree($album, $newId);
        }
    } catch (Throwable $e) {
        if ($renamedDirectory) {
            @rename($destination, (string) $source);
            if ($originalMetadata !== []) {
                try {
                    gallery_album_admin_atomic_json((string) $source . '/album.json', $originalMetadata);
                } catch (Throwable) {
                }
            }
        } elseif ($originalMetadata !== []) {
            try {
                gallery_album_admin_atomic_json((string) $source . '/album.json', $originalMetadata);
            } catch (Throwable) {
            }
        }
        gallery_album_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }

    gallery_album_admin_json(['ok' => true, 'album' => $newId, 'title' => $title]);
}

if ($action === 'delete') {
    $album = gallery_normalize_album_id((string) ($_POST['album'] ?? ''));
    if ($album === null || $album === '' || gallery_album_path($album) === null) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }

    $target = null;
    foreach (gallery_all_albums() as $candidate) {
        if (($candidate['slug'] ?? '') === $album) {
            $target = $candidate;
            break;
        }
    }
    if (!is_array($target)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }

    $isNotEmpty = (int) ($target['count'] ?? 0) > 0 || (int) ($target['child_count'] ?? 0) > 0;
    if ($isNotEmpty && (string) ($_POST['confirm'] ?? '') !== '1') {
        gallery_album_admin_json(['ok' => false, 'error' => 'This album is not empty and requires confirmation before deletion.'], 409);
    }

    $source = gallery_album_path($album);
    $parentDir = dirname((string) $source);
    if (!is_writable($parentDir)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Album directory is not writable by PHP.'], 500);
    }

    $trash = $parentDir . '/.gallery-delete-' . gallery_album_basename($album) . '-' . bin2hex(random_bytes(4));
    if (!@rename((string) $source, $trash)) {
        gallery_album_admin_json(['ok' => false, 'error' => 'Unable to stage the album for deletion.'], 500);
    }

    gallery_category_cover_remove($album);
    try {
        gallery_album_admin_delete_comment_paths($album);
        gallery_album_admin_remove_tree($trash);
    } catch (Throwable $e) {
        if (is_dir($trash) && !file_exists((string) $source)) {
            @rename($trash, (string) $source);
        }
        gallery_album_admin_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }

    gallery_album_admin_json(['ok' => true, 'album' => $album]);
}

gallery_album_admin_json(['ok' => false, 'error' => 'Unknown album action.'], 400);
