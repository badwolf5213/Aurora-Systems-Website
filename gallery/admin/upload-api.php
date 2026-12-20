<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();

function gallery_upload_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function gallery_upload_require_admin(): array
{
    $user = dc_comments_current_user();
    if (!dc_comments_can_open_control_panel($user)) {
        gallery_upload_json(['ok' => false, 'error' => 'Gallery administrator access required.'], 403);
    }
    return $user;
}

function gallery_upload_slug(string $title): string
{
    $title = trim($title);
    if ($title === '') {
        return '';
    }

    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);
        if (is_string($converted) && $converted !== '') {
            $title = $converted;
        }
    }

    $slug = preg_replace('/[^A-Za-z0-9]+/', '_', $title) ?? '';
    return trim($slug, '_');
}

function gallery_upload_safe_album_slug(string $slug): bool
{
    return $slug !== ''
        && basename($slug) === $slug
        && !str_contains($slug, '..')
        && preg_match('/^[A-Za-z0-9_-]+$/', $slug) === 1;
}

function gallery_upload_atomic_json(string $path, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('Unable to encode album metadata.');
    }
    $json .= "\n";

    $directory = dirname($path);

    // Prefer an atomic sibling-file write + rename whenever the album directory
    // permits creating files. This remains the safest metadata update path.
    if (is_dir($directory) && is_writable($directory)) {
        $temp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($temp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write temporary album metadata.');
        }
        if (!@rename($temp, $path)) {
            @unlink($temp);
            throw new RuntimeException('Unable to replace album metadata file.');
        }
        return;
    }

    // Some deployments allow PHP to update the existing metadata file while
    // denying creation of new sibling files in the album directory. In that
    // case preserve functionality with a locked in-place write. This path is
    // used only for an already-existing writable album.json file.
    if (is_file($path) && is_writable($path)) {
        if (file_put_contents($path, $json, LOCK_EX) === false) {
            throw new RuntimeException('Unable to save album metadata.');
        }
        return;
    }

    throw new RuntimeException(
        'Album metadata is not writable by PHP. Check write access for: ' . $directory
    );
}

function gallery_upload_load_raw_metadata(string $album): array
{
    $path = gallery_album_path($album);
    if ($path === null) {
        throw new RuntimeException('Album not found.');
    }

    $metadataFile = $path . '/album.json';
    if (!is_file($metadataFile)) {
        return [
            'title' => gallery_humanize($album),
            'description' => '',
            'cover' => '',
            'photos' => [],
        ];
    }

    $decoded = json_decode((string) file_get_contents($metadataFile), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Album metadata is invalid JSON.');
    }

    if (!isset($decoded['photos']) || !is_array($decoded['photos'])) {
        $decoded['photos'] = [];
    }

    return $decoded;
}


function gallery_upload_move_photo_comments(string $photo, string $fromAlbum, string $toAlbum): void
{
    $dbPath = dirname(__DIR__) . '/data/gallery-comments.sqlite3';
    if (!is_file($dbPath)) {
        return;
    }
    if (!is_writable($dbPath)) {
        throw new RuntimeException('Gallery comment database is not writable, so the photo was not moved.');
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $existingTables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->beginTransaction();
    try {
        foreach (['comments', 'photo_reactions'] as $table) {
            if (!in_array($table, $existingTables, true)) {
                continue;
            }
            $stmt = $pdo->prepare("UPDATE {$table} SET album_slug = :to_album WHERE album_slug = :from_album AND photo_name = :photo");
            $stmt->execute([
                ':to_album' => $toAlbum,
                ':from_album' => $fromAlbum,
                ':photo' => $photo,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function gallery_upload_order_for_images(array $metadata, array $images): array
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

function gallery_upload_ini_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }
    $unit = strtolower(substr($value, -1));
    $number = (float) $value;
    return match ($unit) {
        'g' => (int) ($number * 1024 * 1024 * 1024),
        'm' => (int) ($number * 1024 * 1024),
        'k' => (int) ($number * 1024),
        default => (int) $number,
    };
}

function gallery_upload_file_error(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file exceeds the server upload size limit.',
        UPLOAD_ERR_PARTIAL => 'The file upload was interrupted.',
        UPLOAD_ERR_NO_FILE => 'No file was received.',
        UPLOAD_ERR_NO_TMP_DIR => 'The server upload temporary directory is missing.',
        UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file.',
        UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the upload.',
        default => 'Unknown upload error.',
    };
}


function gallery_upload_validate_image_upload(array $file): array
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException(gallery_upload_file_error($error));
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    $original = basename((string) ($file['name'] ?? ''));
    $size = (int) ($file['size'] ?? 0);
    if ($original === '' || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('The uploaded file is invalid.');
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $original) === 1) {
        throw new RuntimeException('Filename contains unsupported control characters.');
    }

    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!in_array($extension, GALLERY_ALLOWED_EXTENSIONS, true)) {
        throw new RuntimeException('Unsupported image extension.');
    }

    $maxBytes = gallery_upload_ini_bytes((string) ini_get('upload_max_filesize'));
    if ($maxBytes > 0 && $size > $maxBytes) {
        throw new RuntimeException('The file exceeds the server upload size limit.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmp);
    $allowedMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!in_array($mime, $allowedMime, true) || @getimagesize($tmp) === false) {
        throw new RuntimeException('The file is not a valid supported image.');
    }

    return ['tmp' => $tmp, 'original' => $original, 'size' => $size, 'mime' => $mime];
}

function gallery_upload_finish_image(array $validated, string $album, string $albumPath, bool $convertWebp, string $originalPolicy): array
{
    $original = (string) $validated['original'];
    $tmp = (string) $validated['tmp'];
    $sourceExt = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $convertWebp = $convertWebp && $sourceExt !== 'webp';
    $servedName = $convertWebp ? gallery_webp_filename($original) : $original;
    $servedPath = $albumPath . '/' . $servedName;

    if (file_exists($servedPath)) {
        throw new RuntimeException('A served photo named "' . $servedName . '" already exists in this album.');
    }

    $protected = null;
    if ($convertWebp && $originalPolicy === 'keep') {
        $protected = gallery_protected_original_path($album, $original);
        if (file_exists($protected)) {
            throw new RuntimeException('A protected original named "' . $original . '" already exists.');
        }
    }

    if (!$convertWebp) {
        if (!@move_uploaded_file($tmp, $servedPath)) {
            throw new RuntimeException('Unable to move the uploaded photo into the album.');
        }
        @chmod($servedPath, 0664);
        if (gallery_ensure_thumbnail($album, $servedName) === null) {
            @unlink($servedPath);
            throw new RuntimeException('The photo uploaded, but its Gallery thumbnail could not be generated.');
        }
        return ['filename' => $servedName, 'converted' => false, 'original_kept' => false, 'thumbnail_ready' => true];
    }

    gallery_convert_image_to_webp($tmp, $servedPath, GALLERY_WEBP_CONVERSION_QUALITY);
    if (gallery_ensure_thumbnail($album, $servedName) === null) {
        @unlink($servedPath);
        throw new RuntimeException('The WebP photo was created, but its Gallery thumbnail could not be generated.');
    }

    if ($originalPolicy === 'keep') {
        if ($protected === null) {
            throw new RuntimeException('Protected original storage could not be resolved.');
        }
        if (!@move_uploaded_file($tmp, $protected)) {
            gallery_delete_thumbnail($album, $servedName);
            @unlink($servedPath);
            throw new RuntimeException('WebP was created, but the original could not be moved into protected storage.');
        }
        @chmod($protected, 0664);
        return ['filename' => $servedName, 'converted' => true, 'original_kept' => true, 'thumbnail_ready' => true];
    }

    return ['filename' => $servedName, 'converted' => true, 'original_kept' => false, 'thumbnail_ready' => true];
}

function gallery_upload_folder_title(string $segment): string
{
    $segment = trim($segment);
    if ($segment === '' || $segment === '.' || $segment === '..') {
        throw new RuntimeException('Folder tree contains an invalid directory name.');
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
        throw new RuntimeException('Folder tree contains unsupported control characters.');
    }
    if (strlen($segment) > 180) {
        throw new RuntimeException('A folder name is too long to import safely.');
    }
    return $segment;
}

function gallery_upload_ensure_tree(string $relativePath, string $parentAlbum = ''): array
{
    $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
    if ($relativePath === '' || str_starts_with($relativePath, '/') || str_contains($relativePath, "\0")) {
        throw new RuntimeException('Invalid relative upload path.');
    }

    $parts = explode('/', $relativePath);
    if (count($parts) < 2) {
        throw new RuntimeException('Folder import requires files to be inside a selected directory.');
    }
    $filename = array_pop($parts);
    if ($filename === '' || $filename === '.' || $filename === '..' || basename($filename) !== $filename) {
        throw new RuntimeException('Invalid filename in folder tree.');
    }

    $parentAlbum = trim($parentAlbum);
    if ($parentAlbum !== '') {
        $normalizedParent = gallery_normalize_album_id($parentAlbum);
        if ($normalizedParent === null || gallery_album_path($normalizedParent) === null) {
            throw new RuntimeException('The selected destination album no longer exists.');
        }
        $parentAlbum = $normalizedParent;
    }

    if (!is_dir(GALLERY_ALBUMS_DIR) && !@mkdir(GALLERY_ALBUMS_DIR, 0775, true) && !is_dir(GALLERY_ALBUMS_DIR)) {
        throw new RuntimeException('Gallery albums directory could not be created.');
    }
    if (!is_writable(GALLERY_ALBUMS_DIR)) {
        throw new RuntimeException('Gallery albums directory is not writable by PHP: ' . GALLERY_ALBUMS_DIR);
    }

    $currentId = $parentAlbum;
    $currentPath = $parentAlbum === '' ? GALLERY_ALBUMS_DIR : gallery_album_path($parentAlbum);
    if (!is_string($currentPath) || $currentPath === '') {
        throw new RuntimeException('Unable to resolve the folder import destination.');
    }

    foreach ($parts as $rawSegment) {
        $title = gallery_upload_folder_title($rawSegment);
        $slug = gallery_upload_slug($title);
        if (!gallery_upload_safe_album_slug($slug)) {
            throw new RuntimeException('Unable to create a safe album name from folder: ' . $title);
        }

        $nextPath = $currentPath . '/' . $slug;
        if (!is_dir($nextPath)) {
            if (!is_writable($currentPath)) {
                throw new RuntimeException('Album directory is not writable by PHP: ' . $currentPath);
            }
            if (!@mkdir($nextPath, 0775, false) && !is_dir($nextPath)) {
                throw new RuntimeException('Unable to create album directory for: ' . $title);
            }
        }

        $nextId = $currentId === '' ? $slug : $currentId . '/' . $slug;
        $metadataFile = $nextPath . '/album.json';
        if (!is_file($metadataFile)) {
            gallery_upload_atomic_json($metadataFile, [
                'title' => $title,
                'description' => '',
                'cover' => '',
                'photos' => new stdClass(),
            ]);
        }

        $currentId = $nextId;
        $currentPath = $nextPath;
    }

    return ['album' => $currentId, 'path' => $currentPath, 'filename' => $filename];
}

$user = gallery_upload_require_admin();
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? ''));

if ($action === 'album_info') {
    $album = trim((string) ($_GET['album'] ?? ''));
    $path = gallery_album_path($album);
    if ($path === null) {
        gallery_upload_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }
    $meta = gallery_album_metadata($album);
    gallery_upload_json([
        'ok' => true,
        'album' => [
            'slug' => $album,
            'title' => $meta['title'],
            'description' => $meta['description'],
            'cover' => $meta['cover'],
            'count' => count(gallery_images($album)),
        ],
    ]);
}

dc_comments_require_csrf();

if ($action === 'create_album') {
    $title = trim((string) ($_POST['title'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    if ($title === '') {
        gallery_upload_json(['ok' => false, 'error' => 'Album name is required.'], 400);
    }
    if (strlen($title) > 120) {
        gallery_upload_json(['ok' => false, 'error' => 'Album name is too long.'], 400);
    }
    if (strlen($description) > 4000) {
        gallery_upload_json(['ok' => false, 'error' => 'Album description is too long.'], 400);
    }

    $slug = gallery_upload_slug($title);
    if (!gallery_upload_safe_album_slug($slug)) {
        gallery_upload_json(['ok' => false, 'error' => 'Unable to create a safe album directory name from that title.'], 400);
    }

    if (!is_dir(GALLERY_ALBUMS_DIR)) {
        if (!@mkdir(GALLERY_ALBUMS_DIR, 0775, true) && !is_dir(GALLERY_ALBUMS_DIR)) {
            gallery_upload_json(['ok' => false, 'error' => 'Gallery albums directory could not be created.'], 500);
        }
    }
    if (!is_writable(GALLERY_ALBUMS_DIR)) {
        gallery_upload_json(['ok' => false, 'error' => 'Gallery albums directory is not writable by PHP: ' . GALLERY_ALBUMS_DIR], 500);
    }

    $albumPath = GALLERY_ALBUMS_DIR . '/' . $slug;
    if (file_exists($albumPath)) {
        gallery_upload_json(['ok' => false, 'error' => 'An album with that directory name already exists. Choose it as an existing album instead.'], 409);
    }

    if (!@mkdir($albumPath, 0775, false)) {
        gallery_upload_json(['ok' => false, 'error' => 'Unable to create the album directory.'], 500);
    }

    try {
        gallery_upload_atomic_json($albumPath . '/album.json', [
            'title' => $title,
            'description' => $description,
            'cover' => '',
            'photos' => new stdClass(),
        ]);
    } catch (Throwable $error) {
        @rmdir($albumPath);
        gallery_upload_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }

    gallery_upload_json(['ok' => true, 'album' => ['slug' => $slug, 'title' => $title, 'description' => $description]]);
}

if ($action === 'update_album') {
    $album = trim((string) ($_POST['album'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        gallery_upload_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }
    if (strlen($description) > 4000) {
        gallery_upload_json(['ok' => false, 'error' => 'Album description is too long.'], 400);
    }

    try {
        $meta = gallery_upload_load_raw_metadata($album);
        $meta['description'] = $description;
        gallery_upload_atomic_json($albumPath . '/album.json', $meta);
    } catch (Throwable $error) {
        gallery_upload_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }

    gallery_upload_json(['ok' => true]);
}


if ($action === 'check_duplicate') {
    $mode = trim((string) ($_POST['mode'] ?? ''));
    $filename = basename((string) ($_POST['filename'] ?? ''));
    $incomingSize = max(0, (int) ($_POST['size'] ?? 0));
    $convertWebp = ((string) ($_POST['convert_webp'] ?? '1')) !== '0';

    if ($filename === '' || preg_match('/[\x00-\x1F\x7F]/', $filename) === 1) {
        gallery_upload_json(['ok' => false, 'error' => 'Invalid filename for duplicate check.'], 400);
    }

    try {
        if ($mode === 'folder') {
            $relativePath = trim((string) ($_POST['relative_path'] ?? ''));
            $parentAlbum = trim((string) ($_POST['parent_album'] ?? ''));
            if ($relativePath === '') {
                throw new RuntimeException('Relative folder path is required for duplicate check.');
            }
            $tree = gallery_upload_ensure_tree($relativePath, $parentAlbum);
            if ($filename !== basename((string) $tree['filename'])) {
                throw new RuntimeException('Filename does not match its folder import path.');
            }
            $albumPath = (string) $tree['path'];
        } elseif ($mode === 'photo') {
            $album = trim((string) ($_POST['album'] ?? ''));
            $albumPath = gallery_album_path($album);
            if ($albumPath === null) {
                throw new RuntimeException('Album not found.');
            }
        } else {
            throw new RuntimeException('Unknown duplicate-check mode.');
        }

        $servedFilename = $convertWebp && strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'webp' ? gallery_webp_filename($filename) : $filename;
        $destination = $albumPath . '/' . $servedFilename;
        if (!is_file($destination)) {
            gallery_upload_json(['ok' => true, 'exists' => false, 'duplicate' => false]);
        }

        if ($servedFilename !== $filename) {
            gallery_upload_json([
                'ok' => true,
                'exists' => true,
                'duplicate' => false,
                'conflict' => true,
                'reason' => 'converted-name',
                'served_filename' => $servedFilename,
            ]);
        }

        $existingSize = (int) (@filesize($destination) ?: 0);
        if ($existingSize !== $incomingSize) {
            gallery_upload_json([
                'ok' => true,
                'exists' => true,
                'duplicate' => false,
                'conflict' => true,
                'reason' => 'size',
                'existing_size' => $existingSize,
            ]);
        }

        $serverHash = @hash_file('sha256', $destination);
        if (!is_string($serverHash) || $serverHash === '') {
            throw new RuntimeException('Unable to hash existing file for duplicate comparison.');
        }

        gallery_upload_json([
            'ok' => true,
            'exists' => true,
            'duplicate' => false,
            'conflict' => false,
            'hash_required' => true,
            'server_sha256' => $serverHash,
            'existing_size' => $existingSize,
        ]);
    } catch (Throwable $error) {
        gallery_upload_json(['ok' => false, 'error' => $error->getMessage()], 400);
    }
}

if ($action === 'import_tree_photo') {
    $relativePath = trim((string) ($_POST['relative_path'] ?? ''));
    $parentAlbum = trim((string) ($_POST['parent_album'] ?? ''));
    if ($relativePath === '') {
        gallery_upload_json(['ok' => false, 'error' => 'Relative folder path is required.'], 400);
    }
    if (!isset($_FILES['photo']) || !is_array($_FILES['photo'])) {
        gallery_upload_json(['ok' => false, 'error' => 'No photo upload was received.'], 400);
    }

    try {
        $tree = gallery_upload_ensure_tree($relativePath, $parentAlbum);
        $validated = gallery_upload_validate_image_upload($_FILES['photo']);
        $albumPath = (string) $tree['path'];
        $original = (string) $validated['original'];
        if ($original !== basename((string) $tree['filename'])) {
            throw new RuntimeException('Uploaded filename does not match its folder path.');
        }
        if (!is_writable($albumPath)) {
            throw new RuntimeException('Album directory is not writable by PHP: ' . $albumPath);
        }

        $albumId = (string) $tree['album'];
        $convertWebp = ((string) ($_POST['convert_webp'] ?? '1')) !== '0';
        $originalPolicy = (string) ($_POST['original_policy'] ?? 'delete');
        if (!in_array($originalPolicy, ['delete', 'keep'], true)) {
            $originalPolicy = 'delete';
        }

        $finished = gallery_upload_finish_image($validated, $albumId, $albumPath, $convertWebp, $originalPolicy);
        $servedName = (string) $finished['filename'];

        $albumMeta = gallery_album_metadata($albumId);
        gallery_upload_json([
            'ok' => true,
            'photo' => [
                'album' => $albumId,
                'filename' => $servedName,
                'title' => gallery_image_title($servedName),
                'url' => gallery_image_url($albumId, $servedName),
                'thumbnail_url' => gallery_thumbnail_url($albumId, $servedName),
                'thumbnail_ready' => (bool) $finished['thumbnail_ready'],
                'relative_path' => $relativePath,
                'description' => gallery_photo_description($albumId, $servedName),
                'converted_to_webp' => (bool) $finished['converted'],
                'original_kept' => (bool) $finished['original_kept'],
                'cover' => (string) ($albumMeta['cover'] ?? ''),
            ],
        ]);
    } catch (Throwable $error) {
        gallery_upload_json(['ok' => false, 'error' => $error->getMessage()], 400);
    }
}

if ($action === 'upload_photo') {
    $album = trim((string) ($_POST['album'] ?? ''));
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        gallery_upload_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }
    if (!is_writable($albumPath)) {
        gallery_upload_json(['ok' => false, 'error' => 'Album directory is not writable by PHP.'], 500);
    }
    if (!isset($_FILES['photo']) || !is_array($_FILES['photo'])) {
        gallery_upload_json(['ok' => false, 'error' => 'No photo upload was received.'], 400);
    }

    try {
        $validated = gallery_upload_validate_image_upload($_FILES['photo']);
        $convertWebp = ((string) ($_POST['convert_webp'] ?? '1')) !== '0';
        $originalPolicy = (string) ($_POST['original_policy'] ?? 'delete');
        if (!in_array($originalPolicy, ['delete', 'keep'], true)) {
            $originalPolicy = 'delete';
        }
        $finished = gallery_upload_finish_image($validated, $album, $albumPath, $convertWebp, $originalPolicy);
    } catch (Throwable $error) {
        gallery_upload_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }

    $servedName = (string) $finished['filename'];
    $meta = gallery_album_metadata($album);
    gallery_upload_json([
        'ok' => true,
        'photo' => [
            'filename' => $servedName,
            'title' => gallery_image_title($servedName),
            'url' => gallery_image_url($album, $servedName),
            'thumbnail_url' => gallery_thumbnail_url($album, $servedName),
            'thumbnail_ready' => (bool) $finished['thumbnail_ready'],
            'description' => gallery_photo_description($album, $servedName),
            'converted_to_webp' => (bool) $finished['converted'],
            'original_kept' => (bool) $finished['original_kept'],
        ],
        'cover' => $meta['cover'],
    ]);
}

if ($action === 'reorder_photos') {
    $album = trim((string) ($_POST['album'] ?? ''));
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        gallery_upload_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }

    $rawOrder = (string) ($_POST['order'] ?? '[]');
    $order = json_decode($rawOrder, true);
    if (!is_array($order)) {
        gallery_upload_json(['ok' => false, 'error' => 'Photo order payload is invalid.'], 400);
    }

    $images = gallery_images($album);
    $normalized = [];
    foreach ($order as $filename) {
        if (!is_string($filename) || $filename === '' || basename($filename) !== $filename) {
            gallery_upload_json(['ok' => false, 'error' => 'Photo order contains an invalid filename.'], 400);
        }
        if (!in_array($filename, $images, true) || in_array($filename, $normalized, true)) {
            gallery_upload_json(['ok' => false, 'error' => 'Photo order does not match this album.'], 400);
        }
        $normalized[] = $filename;
    }

    if (count($normalized) !== count($images)) {
        gallery_upload_json(['ok' => false, 'error' => 'Photo order must include every photo in the album exactly once.'], 400);
    }

    try {
        $meta = gallery_upload_load_raw_metadata($album);
        $meta['photo_order'] = $normalized;
        gallery_upload_atomic_json($albumPath . '/album.json', $meta);
    } catch (Throwable $error) {
        gallery_upload_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }

    gallery_upload_json(['ok' => true, 'order' => $normalized]);
}

if ($action === 'save_photo_metadata') {
    $album = trim((string) ($_POST['album'] ?? ''));
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        gallery_upload_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }

    $cover = trim((string) ($_POST['cover'] ?? ''));
    $raw = (string) ($_POST['descriptions'] ?? '{}');
    $descriptions = json_decode($raw, true);
    if (!is_array($descriptions)) {
        gallery_upload_json(['ok' => false, 'error' => 'Photo descriptions payload is invalid.'], 400);
    }

    $images = gallery_images($album);
    if ($cover !== '' && !in_array($cover, $images, true)) {
        gallery_upload_json(['ok' => false, 'error' => 'Selected cover photo does not exist in this album.'], 400);
    }

    try {
        $meta = gallery_upload_load_raw_metadata($album);
        if ($cover !== '') {
            $meta['cover'] = $cover;
        }
        if (!isset($meta['photos']) || !is_array($meta['photos'])) {
            $meta['photos'] = [];
        }

        foreach ($descriptions as $filename => $description) {
            if (!is_string($filename) || !in_array($filename, $images, true)) {
                continue;
            }
            if (!is_string($description)) {
                continue;
            }
            $description = trim($description);
            if (strlen($description) > 4000) {
                throw new RuntimeException('A photo description exceeds the 4000 character limit.');
            }
            if ($description === '') {
                unset($meta['photos'][$filename]);
            } else {
                $meta['photos'][$filename] = ['description' => $description];
            }
        }

        gallery_upload_atomic_json($albumPath . '/album.json', $meta);
    } catch (Throwable $error) {
        gallery_upload_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }

    gallery_upload_json(['ok' => true, 'album_url' => '/gallery/album.php?album=' . rawurlencode($album)]);
}


if ($action === 'move_album_tree') {
    $currentAlbum = gallery_normalize_album_id((string) ($_POST['album'] ?? '')) ?? '';
    $albums = array_map(
        static function (array $item) use ($currentAlbum): array {
            $slug = (string) ($item['slug'] ?? '');
            return [
                'slug' => $slug,
                'title' => (string) ($item['title'] ?? gallery_humanize(gallery_album_basename($slug))),
                'depth' => (int) ($item['depth'] ?? 0),
                'current' => $slug !== '' && $slug === $currentAlbum,
            ];
        },
        gallery_all_albums()
    );
    gallery_upload_json(['ok' => true, 'albums' => $albums]);
}

if ($action === 'move_photo') {
    $sourceAlbum = gallery_normalize_album_id((string) ($_POST['album'] ?? ''));
    $destinationAlbum = gallery_normalize_album_id((string) ($_POST['destination_album'] ?? ''));
    $photo = basename((string) ($_POST['photo'] ?? ''));

    if ($sourceAlbum === null || $sourceAlbum === '' || gallery_album_path($sourceAlbum) === null) {
        gallery_upload_json(['ok' => false, 'error' => 'Source album not found.'], 404);
    }
    if ($destinationAlbum === null || $destinationAlbum === '' || gallery_album_path($destinationAlbum) === null) {
        gallery_upload_json(['ok' => false, 'error' => 'Destination album not found.'], 404);
    }
    if ($destinationAlbum === $sourceAlbum) {
        gallery_upload_json(['ok' => false, 'error' => 'Choose a different destination album.'], 400);
    }
    if ($photo === '' || basename($photo) !== $photo || gallery_safe_image($sourceAlbum, $photo) === null) {
        gallery_upload_json(['ok' => false, 'error' => 'Photo not found in the source album.'], 404);
    }

    $sourcePath = (string) gallery_album_path($sourceAlbum);
    $destinationPath = (string) gallery_album_path($destinationAlbum);
    $sourceFile = $sourcePath . '/' . $photo;
    $destinationFile = $destinationPath . '/' . $photo;

    if (file_exists($destinationFile)) {
        gallery_upload_json(['ok' => false, 'error' => 'A photo with this filename already exists in the destination album.'], 409);
    }
    if (!is_writable($sourcePath) || !is_writable($destinationPath)) {
        gallery_upload_json(['ok' => false, 'error' => 'Source or destination album is not writable by PHP.'], 500);
    }

    $commentDb = dirname(__DIR__) . '/data/gallery-comments.sqlite3';
    if (is_file($commentDb) && !is_writable($commentDb)) {
        gallery_upload_json(['ok' => false, 'error' => 'Gallery comment database is not writable, so the photo was not moved.'], 500);
    }

    try {
        $sourceMetaOriginal = gallery_upload_load_raw_metadata($sourceAlbum);
        $destinationMetaOriginal = gallery_upload_load_raw_metadata($destinationAlbum);
        $sourceMeta = $sourceMetaOriginal;
        $destinationMeta = $destinationMetaOriginal;

        if (!isset($sourceMeta['photos']) || !is_array($sourceMeta['photos'])) {
            $sourceMeta['photos'] = [];
        }
        if (!isset($destinationMeta['photos']) || !is_array($destinationMeta['photos'])) {
            $destinationMeta['photos'] = [];
        }

        $photoEntryExists = array_key_exists($photo, $sourceMeta['photos']);
        $photoEntry = $photoEntryExists ? $sourceMeta['photos'][$photo] : null;
        unset($sourceMeta['photos'][$photo]);
        if ($photoEntryExists) {
            $destinationMeta['photos'][$photo] = $photoEntry;
        }

        $sourceImages = gallery_images($sourceAlbum);
        $destinationImages = gallery_images($destinationAlbum);
        $sourceImagesAfterMove = array_values(array_filter(
            $sourceImages,
            static fn (string $filename): bool => $filename !== $photo
        ));
        $destinationOrder = gallery_upload_order_for_images($destinationMeta, $destinationImages);
        $destinationOrder[] = $photo;

        $sourceMeta['photo_order'] = gallery_upload_order_for_images($sourceMeta, $sourceImagesAfterMove);
        $destinationMeta['photo_order'] = array_values(array_unique($destinationOrder));

        if ((string) ($sourceMeta['cover'] ?? '') === $photo) {
            $sourceMeta['cover'] = $sourceMeta['photo_order'][0] ?? '';
        }

        $sourceThumbnail = gallery_thumbnail_cache_path($sourceAlbum, $photo);
        $fileMoved = false;
        $sourceMetaSaved = false;
        $destinationMetaSaved = false;
        $commentsMoved = false;

        try {
            if (!@rename($sourceFile, $destinationFile)) {
                throw new RuntimeException('Unable to move the photo file to the destination album.');
            }
            @chmod($destinationFile, 0664);
            $fileMoved = true;

            gallery_upload_atomic_json($sourcePath . '/album.json', $sourceMeta);
            $sourceMetaSaved = true;
            gallery_upload_atomic_json($destinationPath . '/album.json', $destinationMeta);
            $destinationMetaSaved = true;

            gallery_upload_move_photo_comments($photo, $sourceAlbum, $destinationAlbum);
            $commentsMoved = true;

            if ($sourceThumbnail !== null && is_file($sourceThumbnail)) {
                @unlink($sourceThumbnail);
            }
            gallery_delete_thumbnail($destinationAlbum, $photo);
        } catch (Throwable $error) {
            if ($commentsMoved) {
                try {
                    gallery_upload_move_photo_comments($photo, $destinationAlbum, $sourceAlbum);
                } catch (Throwable) {
                }
            }
            if ($destinationMetaSaved) {
                try {
                    gallery_upload_atomic_json($destinationPath . '/album.json', $destinationMetaOriginal);
                } catch (Throwable) {
                }
            }
            if ($sourceMetaSaved) {
                try {
                    gallery_upload_atomic_json($sourcePath . '/album.json', $sourceMetaOriginal);
                } catch (Throwable) {
                }
            }
            if ($fileMoved && is_file($destinationFile) && !file_exists($sourceFile)) {
                @rename($destinationFile, $sourceFile);
            }
            throw $error;
        }

        gallery_upload_json([
            'ok' => true,
            'album' => $destinationAlbum,
            'photo' => $photo,
            'photo_url' => '/gallery/photo.php?album=' . rawurlencode($destinationAlbum) . '&photo=' . rawurlencode($photo),
            'album_url' => '/gallery/album.php?album=' . rawurlencode($destinationAlbum),
        ]);
    } catch (Throwable $error) {
        gallery_upload_json(['ok' => false, 'error' => $error->getMessage()], 500);
    }
}

gallery_upload_json(['ok' => false, 'error' => 'Unknown upload action.'], 400);
