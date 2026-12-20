<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();

function image_tools_debug_log(string $event, array $context = []): void
{
    $logDir = dirname(__DIR__) . '/data';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0770, true);
    }
    $logFile = $logDir . '/image-tools-debug.log';
    $sanitize = static function ($value, string $key = '') use (&$sanitize) {
        $lower = strtolower($key);
        if (str_contains($lower, 'csrf') || str_contains($lower, 'token') || str_contains($lower, 'password')) {
            return '[redacted]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $sanitize($v, (string) $k);
            }
            return $out;
        }
        if (is_string($value) && strlen($value) > 1000) {
            return substr($value, 0, 1000) . '...[truncated]';
        }
        return $value;
    };
    @file_put_contents(
        $logFile,
        json_encode(['ts' => gmdate('c'), 'pid' => getmypid(), 'event' => $event, 'context' => $sanitize($context)], JSON_UNESCAPED_SLASHES) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

image_tools_debug_log('api.request', [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'uri' => $_SERVER['REQUEST_URI'] ?? '',
    'get' => $_GET,
    'post_keys' => array_keys($_POST),
]);

function image_tools_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function image_tools_require_admin(): array
{
    $user = dc_comments_current_user();
    if (!dc_comments_can_open_control_panel($user)) {
        image_tools_json(['ok' => false, 'error' => 'Gallery administrator access required.'], 403);
    }
    return $user;
}

function image_tools_binary(string $name): ?string
{
    static $paths = [
        'convert' => '/usr/bin/convert',
        'identify' => '/usr/bin/identify',
        'exiftool' => '/usr/bin/exiftool',
        'vips' => '/usr/bin/vips',
        'jpegoptim' => '/usr/bin/jpegoptim',
        'optipng' => '/usr/bin/optipng',
        'pngquant' => '/usr/bin/pngquant',
        'cwebp' => '/usr/bin/cwebp',
        'ffmpeg' => '/usr/bin/ffmpeg',
        'ffprobe' => '/usr/bin/ffprobe',
    ];
    $path = $paths[$name] ?? null;
    return $path !== null && is_executable($path) ? $path : null;
}

function image_tools_run(array $command): array
{
    $escaped = array_map('escapeshellarg', $command);
    $cmd = implode(' ', $escaped) . ' 2>&1';
    $output = [];
    $status = 0;
    exec($cmd, $output, $status);
    return ['status' => $status, 'output' => implode("\n", $output)];
}

function image_tools_safe_album(string $value): string
{
    $album = gallery_normalize_album_id($value);
    if ($album === null || $album === '' || gallery_album_path($album) === null) {
        image_tools_json(['ok' => false, 'error' => 'Album not found.'], 404);
    }
    return $album;
}

function image_tools_photo_paths(string $album, array $names): array
{
    $paths = [];
    foreach ($names as $name) {
        if (!is_string($name)) {
            continue;
        }
        $path = gallery_safe_image($album, $name);
    image_tools_debug_log('api.inspect.path', ['album' => $album, 'photo' => $name, 'path' => $path]);
    if ($path === null) {
            image_tools_json(['ok' => false, 'error' => 'Photo not found: ' . basename($name)], 404);
        }
        $paths[$name] = $path;
    }
    if ($paths === []) {
        image_tools_json(['ok' => false, 'error' => 'Select at least one photo.'], 400);
    }
    return $paths;
}

function image_tools_backup(string $album, string $filename, string $source): string
{
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        throw new RuntimeException('Album not found while creating backup.');
    }
    $backupDir = $albumPath . '/.image-tool-backups';
    if (!is_dir($backupDir) && !@mkdir($backupDir, 0770, true)) {
        throw new RuntimeException('Unable to create image backup directory.');
    }
    if (!is_writable($backupDir)) {
        throw new RuntimeException('Image backup directory is not writable by PHP.');
    }
    $stamp = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
    $backup = $backupDir . '/' . $filename . '.' . $stamp . '.bak';
    if (!@copy($source, $backup)) {
        throw new RuntimeException('Unable to create backup for ' . $filename . '.');
    }
    @chmod($backup, 0660);
    return $backup;
}

function image_tools_latest_backup(string $album, string $filename): ?string
{
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        return null;
    }
    $backupDir = $albumPath . '/.image-tool-backups';
    if (!is_dir($backupDir)) {
        return null;
    }
    $entries = scandir($backupDir);
    if ($entries === false) {
        return null;
    }
    $prefix = $filename . '.';
    $matches = [];
    foreach ($entries as $entry) {
        if (str_starts_with($entry, $prefix) && str_ends_with($entry, '.bak')) {
            $path = $backupDir . '/' . $entry;
            if (is_file($path)) {
                $matches[] = $path;
            }
        }
    }
    if ($matches === []) {
        return null;
    }
    usort($matches, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
    return $matches[0] ?? null;
}

function image_tools_all_gallery_images(): array
{
    $rows = [];
    foreach (gallery_all_albums() as $albumRow) {
        $album = (string) ($albumRow['slug'] ?? '');
        if ($album === '') {
            continue;
        }
        foreach (gallery_images($album) as $filename) {
            $path = gallery_safe_image($album, $filename);
            if ($path !== null) {
                $rows[] = ['album' => $album, 'filename' => $filename, 'path' => $path];
            }
        }
    }
    return $rows;
}

function image_tools_convert_one_gallery_image_to_webp(string $album, string $filename, int $quality, string $originalPolicy): array
{
    $source = gallery_safe_image($album, $filename);
    if ($source === null) {
        throw new RuntimeException('Source image not found: ' . $album . '/' . $filename);
    }
    if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'webp') {
        throw new RuntimeException('Source image is already WebP.');
    }

    $oldBytes = (int) (@filesize($source) ?: 0);
    $newName = gallery_webp_filename($filename);
    $destination = dirname($source) . '/' . $newName;
    if (file_exists($destination)) {
        throw new RuntimeException('Destination already exists: ' . $newName);
    }

    $protected = null;
    if ($originalPolicy === 'keep') {
        $protected = gallery_protected_original_path($album, $filename);
        if (file_exists($protected)) {
            throw new RuntimeException('Protected original already exists: ' . $filename);
        }
    }

    $metadataRewritten = false;
    $protectedCreated = false;
    try {
        gallery_convert_image_to_webp($source, $destination, $quality);
        if (gallery_ensure_thumbnail($album, $newName) === null) {
            @unlink($destination);
            throw new RuntimeException('Converted WebP was created, but its Gallery thumbnail could not be generated.');
        }

        gallery_rewrite_album_photo_filename($album, $filename, $newName);
        $metadataRewritten = true;

        gallery_delete_thumbnail($album, $filename);
        if ($originalPolicy === 'keep') {
            if ($protected === null || !@copy($source, $protected)) {
                throw new RuntimeException('Unable to copy original into protected storage.');
            }
            $protectedCreated = true;
            @chmod($protected, 0664);
            if (!@unlink($source)) {
                throw new RuntimeException('Protected original was saved, but the servable original could not be removed.');
            }
        } elseif (!@unlink($source)) {
            throw new RuntimeException('Unable to delete original after conversion.');
        }

        clearstatcache(true, $destination);
        $newBytes = (int) (@filesize($destination) ?: 0);
        if (!is_file($destination) || $newBytes <= 0) {
            throw new RuntimeException('Converted WebP verification failed: output file is missing or empty.');
        }
        $sourceStillExists = is_file($source);
        $protectedExists = $protected !== null && is_file($protected);
        if ($originalPolicy === 'delete' && $sourceStillExists) {
            throw new RuntimeException('Post-conversion verification failed: original still exists after delete policy.');
        }
        if ($originalPolicy === 'keep' && !$protectedExists) {
            throw new RuntimeException('Post-conversion verification failed: protected original is missing.');
        }

        return [
            'album' => $album,
            'source' => $filename,
            'destination' => $newName,
            'old_bytes' => $oldBytes,
            'new_bytes' => $newBytes,
            'source_exists' => $sourceStillExists,
            'protected_original_exists' => $protectedExists,
            'thumbnail_url' => gallery_thumbnail_url($album, $newName),
            'sha256' => hash_file('sha256', $destination) ?: '',
        ];
    } catch (Throwable $error) {
        if ($metadataRewritten) {
            try {
                gallery_rewrite_album_photo_filename($album, $newName, $filename);
            } catch (Throwable $rollbackError) {
                image_tools_debug_log('webp.metadata_rollback_failed', [
                    'album' => $album,
                    'source' => $filename,
                    'destination' => $newName,
                    'error' => $rollbackError->getMessage(),
                ]);
            }
        }
        gallery_delete_thumbnail($album, $newName);
        if ($protectedCreated && $protected !== null) {
            @unlink($protected);
        }
        @unlink($destination);
        throw $error;
    }
}

function image_tools_replace_with_convert(string $source, array $args): void
{
    $convert = image_tools_binary('convert');
    if ($convert === null) {
        throw new RuntimeException('ImageMagick convert is not available.');
    }
    $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
    $tmp = dirname($source) . '/.' . basename($source) . '.image-tools-' . bin2hex(random_bytes(4)) . '.' . $extension;
    $command = array_merge([$convert, $source], $args, [$tmp]);
    $result = image_tools_run($command);
    if ($result['status'] !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        throw new RuntimeException('ImageMagick failed: ' . trim($result['output']));
    }
    if (!@rename($tmp, $source)) {
        @unlink($tmp);
        throw new RuntimeException('Unable to replace processed image.');
    }
    @chmod($source, 0664);
}

function image_tools_info(string $path): array
{
    $width = null;
    $height = null;
    $format = strtoupper((string) pathinfo($path, PATHINFO_EXTENSION));
    $identify = image_tools_binary('identify');
    if ($identify !== null) {
        $result = image_tools_run([$identify, '-format', '%w|%h|%m', $path]);
        if ($result['status'] === 0) {
            $parts = explode('|', trim($result['output']));
            if (count($parts) >= 3) {
                $width = (int) $parts[0];
                $height = (int) $parts[1];
                $format = $parts[2];
            }
        }
    }
    if ($width === null || $height === null) {
        $size = @getimagesize($path);
        if (is_array($size)) {
            $width = (int) $size[0];
            $height = (int) $size[1];
        }
    }
    return [
        'width' => $width,
        'height' => $height,
        'format' => $format,
        'bytes' => filesize($path) ?: 0,
    ];
}

function image_tools_metadata(string $path): array
{
    $exiftool = image_tools_binary('exiftool');
    if ($exiftool === null) {
        return ['title' => '', 'description' => '', 'copyright' => '', 'keywords' => [], 'fields' => []];
    }
    $result = image_tools_run([$exiftool, '-j', '-G1', '-s', '-a', $path]);
    if ($result['status'] !== 0) {
        throw new RuntimeException('ExifTool failed: ' . trim($result['output']));
    }
    $decoded = json_decode($result['output'], true);
    $row = is_array($decoded) && isset($decoded[0]) && is_array($decoded[0]) ? $decoded[0] : [];
    $skipGroups = ['ExifTool', 'File', 'System', 'Composite'];
    $fields = [];
    foreach ($row as $qualifiedTag => $value) {
        if ($qualifiedTag === 'SourceFile') {
            continue;
        }
        $qualifiedTag = (string) $qualifiedTag;
        $parts = explode(':', $qualifiedTag, 2);
        $group = count($parts) === 2 ? $parts[0] : '';
        $tag = count($parts) === 2 ? $parts[1] : $parts[0];
        if (in_array($group, $skipGroups, true) || !preg_match('/^[A-Za-z0-9_.-]+(?::[A-Za-z0-9_.-]+)?$/', $qualifiedTag)) {
            continue;
        }
        if (is_array($value)) {
            $displayValue = implode(', ', array_map('strval', $value));
        } elseif (is_bool($value)) {
            $displayValue = $value ? '1' : '0';
        } elseif (is_scalar($value) || $value === null) {
            $displayValue = (string) ($value ?? '');
        } else {
            continue;
        }
        $fields[$qualifiedTag] = [
            'group' => $group,
            'tag' => $tag,
            'value' => $displayValue,
            'editable' => !str_starts_with($displayValue, '(Binary data '),
        ];
    }
    ksort($fields, SORT_NATURAL | SORT_FLAG_CASE);
    $findValue = static function (array $fields, array $tagNames): string {
        foreach ($fields as $field) {
            foreach ($tagNames as $tagName) {
                if (strcasecmp((string) $field['tag'], $tagName) === 0) {
                    return (string) $field['value'];
                }
            }
        }
        return '';
    };
    $keywordsText = $findValue($fields, ['Keywords', 'Subject']);
    return [
        'title' => $findValue($fields, ['Title', 'ObjectName']),
        'description' => $findValue($fields, ['Description', 'ImageDescription', 'Caption-Abstract']),
        'copyright' => $findValue($fields, ['Copyright', 'CopyrightNotice']),
        'keywords' => $keywordsText === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $keywordsText)), static fn(string $v): bool => $v !== '')),
        'fields' => $fields,
    ];
}

image_tools_require_admin();
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'status'));
image_tools_debug_log('api.action', ['action' => $action]);

if ($action === 'debug_log') {
    $event = trim((string) ($_POST['event'] ?? 'js.event'));
    $message = trim((string) ($_POST['message'] ?? ''));
    image_tools_debug_log('js.' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $event), [
        'message' => $message,
        'album' => (string) ($_POST['album'] ?? ''),
        'photo' => (string) ($_POST['photo'] ?? ''),
    ]);
    image_tools_json(['ok' => true]);
}

if ($action === 'status') {
    $tools = [];
    foreach (['convert', 'identify', 'exiftool', 'vips', 'jpegoptim', 'optipng', 'pngquant', 'cwebp', 'ffmpeg', 'ffprobe'] as $tool) {
        $tools[$tool] = image_tools_binary($tool) !== null;
    }
    image_tools_json(['ok' => true, 'tools' => $tools]);
}

if ($action === 'photos') {
    $album = image_tools_safe_album((string) ($_GET['album'] ?? ''));
    $photos = [];
    foreach (gallery_images($album) as $filename) {
        $path = gallery_safe_image($album, $filename);
        if ($path === null) {
            continue;
        }
        $photos[] = array_merge([
            'name' => $filename,
            'url' => gallery_image_url($album, $filename),
        ], image_tools_info($path));
    }
    image_tools_json(['ok' => true, 'album' => $album, 'photos' => $photos]);
}


if ($action === 'inspect') {
    image_tools_debug_log('api.inspect.start', [
        'album_raw' => (string) ($_GET['album'] ?? ''),
        'photo_raw' => (string) ($_GET['photo'] ?? ''),
    ]);
    $album = image_tools_safe_album((string) ($_GET['album'] ?? ''));
    $filename = (string) ($_GET['photo'] ?? '');
    $path = gallery_safe_image($album, $filename);
    if ($path === null) {
        image_tools_json(['ok' => false, 'error' => 'Photo not found.'], 404);
    }
    image_tools_json([
        'ok' => true,
        'photo' => $filename,
        'info' => image_tools_info($path),
        'metadata' => image_tools_metadata($path),
        'has_backup' => image_tools_latest_backup($album, $filename) !== null,
    ]);
}

dc_comments_require_csrf();

if ($action === 'webp_inventory') {
    $items = [];
    $alreadyWebp = 0;
    foreach (image_tools_all_gallery_images() as $row) {
        $album = (string) $row['album'];
        $filename = (string) $row['filename'];
        $path = (string) $row['path'];
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'webp') {
            $alreadyWebp++;
            continue;
        }
        $items[] = [
            'album' => $album,
            'filename' => $filename,
            'bytes' => (int) (@filesize($path) ?: 0),
        ];
    }

    image_tools_json([
        'ok' => true,
        'items' => $items,
        'pending' => count($items),
        'already_webp' => $alreadyWebp,
        'total' => count($items) + $alreadyWebp,
    ]);
}

if ($action === 'convert_one_webp') {
    $quality = max(1, min(100, (int) ($_POST['quality'] ?? GALLERY_WEBP_CONVERSION_QUALITY)));
    $originalPolicy = (string) ($_POST['original_policy'] ?? 'delete');
    if (!in_array($originalPolicy, ['delete', 'keep'], true)) {
        image_tools_json(['ok' => false, 'error' => 'Invalid original-image handling option.'], 400);
    }

    $album = image_tools_safe_album((string) ($_POST['album'] ?? ''));
    $filename = basename((string) ($_POST['filename'] ?? ''));
    if ($filename === '' || basename($filename) !== $filename || str_contains($filename, '..')) {
        image_tools_json(['ok' => false, 'error' => 'Invalid source image filename.'], 400);
    }

    try {
        $result = image_tools_convert_one_gallery_image_to_webp($album, $filename, $quality, $originalPolicy);
        image_tools_debug_log('webp.convert_one.complete', [
            'album' => $album,
            'source' => $filename,
            'destination' => $result['destination'] ?? '',
            'old_bytes' => $result['old_bytes'] ?? 0,
            'new_bytes' => $result['new_bytes'] ?? 0,
            'policy' => $originalPolicy,
        ]);
        image_tools_json(['ok' => true] + $result);
    } catch (Throwable $error) {
        image_tools_debug_log('webp.convert_one.failed', [
            'album' => $album,
            'source' => $filename,
            'error' => $error->getMessage(),
        ]);
        image_tools_json([
            'ok' => false,
            'error' => $error->getMessage(),
            'album' => $album,
            'source' => $filename,
        ], 500);
    }
}

$album = image_tools_safe_album((string) ($_POST['album'] ?? ''));
$photoNames = $_POST['photos'] ?? [];
if (is_string($photoNames)) {
    $decoded = json_decode($photoNames, true);
    $photoNames = is_array($decoded) ? $decoded : [$photoNames];
}
if (!is_array($photoNames)) {
    $photoNames = [];
}
$paths = image_tools_photo_paths($album, $photoNames);

if ($action === 'transform') {
    $operation = (string) ($_POST['operation'] ?? '');
    $allowed = ['rotate_left', 'rotate_right', 'flip_horizontal', 'flip_vertical', 'resize', 'optimize', 'strip_metadata'];
    if (!in_array($operation, $allowed, true)) {
        image_tools_json(['ok' => false, 'error' => 'Unsupported image operation.'], 400);
    }

    $width = max(0, min(20000, (int) ($_POST['width'] ?? 0)));
    $height = max(0, min(20000, (int) ($_POST['height'] ?? 0)));
    $quality = max(1, min(100, (int) ($_POST['quality'] ?? 88)));
    $noEnlarge = ((string) ($_POST['no_enlarge'] ?? '1')) !== '0';
    if ($operation === 'resize' && $width === 0 && $height === 0) {
        image_tools_json(['ok' => false, 'error' => 'Enter a maximum width, maximum height, or both.'], 400);
    }

    $results = [];
    foreach ($paths as $filename => $path) {
        try {
            $albumPath = gallery_album_path($album);
            image_tools_backup($album, $filename, $path);
            switch ($operation) {
                case 'rotate_left':
                    image_tools_replace_with_convert($path, ['-auto-orient', '-rotate', '-90']);
                    break;
                case 'rotate_right':
                    image_tools_replace_with_convert($path, ['-auto-orient', '-rotate', '90']);
                    break;
                case 'flip_horizontal':
                    image_tools_replace_with_convert($path, ['-auto-orient', '-flop']);
                    break;
                case 'flip_vertical':
                    image_tools_replace_with_convert($path, ['-auto-orient', '-flip']);
                    break;
                case 'resize':
                    $geometry = ($width > 0 ? (string) $width : '') . 'x' . ($height > 0 ? (string) $height : '') . ($noEnlarge ? '>' : '');
                    image_tools_replace_with_convert($path, ['-auto-orient', '-resize', $geometry]);
                    break;
                case 'strip_metadata':
                    $exiftool = image_tools_binary('exiftool');
                    if ($exiftool === null) {
                        throw new RuntimeException('ExifTool is not available.');
                    }
                    $run = image_tools_run([$exiftool, '-overwrite_original', '-all=', $path]);
                    if ($run['status'] !== 0) {
                        throw new RuntimeException('ExifTool failed: ' . trim($run['output']));
                    }
                    break;
                case 'optimize':
                    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg'], true) && image_tools_binary('jpegoptim') !== null) {
                        $run = image_tools_run([image_tools_binary('jpegoptim'), '--strip-all', '--max=' . $quality, $path]);
                        if ($run['status'] !== 0) {
                            throw new RuntimeException('jpegoptim failed: ' . trim($run['output']));
                        }
                    } elseif ($ext === 'png' && image_tools_binary('optipng') !== null) {
                        $run = image_tools_run([image_tools_binary('optipng'), '-o2', '-quiet', $path]);
                        if ($run['status'] !== 0) {
                            throw new RuntimeException('OptiPNG failed: ' . trim($run['output']));
                        }
                    } elseif ($ext === 'webp') {
                        image_tools_replace_with_convert($path, ['-quality', (string) $quality]);
                    } else {
                        image_tools_replace_with_convert($path, ['-quality', (string) $quality]);
                    }
                    break;
            }
            clearstatcache(true, $path);
            $results[] = ['photo' => $filename, 'ok' => true, 'info' => image_tools_info($path)];
        } catch (Throwable $e) {
            $results[] = ['photo' => $filename, 'ok' => false, 'error' => $e->getMessage()];
        }
    }
    image_tools_json(['ok' => true, 'results' => $results]);
}

if ($action === 'metadata_save') {
    if (count($paths) !== 1) {
        image_tools_json(['ok' => false, 'error' => 'Select exactly one photo for metadata editing.'], 400);
    }
    $filename = (string) array_key_first($paths);
    $path = $paths[$filename];
    $exiftool = image_tools_binary('exiftool');
    if ($exiftool === null) {
        image_tools_json(['ok' => false, 'error' => 'ExifTool is not available.'], 500);
    }

    $fieldJson = (string) ($_POST['metadata_fields'] ?? '{}');
    $metadataFields = json_decode($fieldJson, true);
    if (!is_array($metadataFields)) {
        image_tools_json(['ok' => false, 'error' => 'Metadata field payload is invalid.'], 400);
    }
    if (count($metadataFields) > 300) {
        image_tools_json(['ok' => false, 'error' => 'Too many metadata fields were submitted.'], 400);
    }

    $title = trim((string) ($_POST['title'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $copyright = trim((string) ($_POST['copyright'] ?? ''));
    $keywordsText = trim((string) ($_POST['keywords'] ?? ''));
    if (strlen($title) > 500 || strlen($description) > 8000 || strlen($copyright) > 500 || strlen($keywordsText) > 4000) {
        image_tools_json(['ok' => false, 'error' => 'One or more common metadata fields are too long.'], 400);
    }

    try {
        image_tools_backup($album, $filename, $path);
        $command = [$exiftool, '-overwrite_original'];

        foreach ($metadataFields as $qualifiedTag => $value) {
            $qualifiedTag = (string) $qualifiedTag;
            if (!preg_match('/^[A-Za-z0-9_.-]+(?::[A-Za-z0-9_.-]+)?$/', $qualifiedTag)) {
                continue;
            }
            $value = is_scalar($value) || $value === null ? (string) ($value ?? '') : '';
            if (strlen($value) > 20000) {
                throw new RuntimeException('Metadata value is too long for ' . $qualifiedTag . '.');
            }
            $command[] = '-' . $qualifiedTag . '=' . $value;
        }

        // Common fields are also available even when the source image did not
        // already contain them. Write them to broadly-supported metadata tags.
        $command[] = '-XMP-dc:Title=' . $title;
        $command[] = '-XMP-dc:Description=' . $description;
        $command[] = '-EXIF:ImageDescription=' . $description;
        $command[] = '-XMP-dc:Rights=' . $copyright;
        $command[] = '-EXIF:Copyright=' . $copyright;
        $command[] = '-IPTC:Keywords=';
        $command[] = '-XMP-dc:Subject=';
        $keywords = array_values(array_filter(array_map('trim', explode(',', $keywordsText)), static fn(string $v): bool => $v !== ''));
        foreach ($keywords as $keyword) {
            if (strlen($keyword) <= 200) {
                $command[] = '-IPTC:Keywords+=' . $keyword;
                $command[] = '-XMP-dc:Subject+=' . $keyword;
            }
        }
        $command[] = $path;
        image_tools_debug_log('api.metadata_save.command', ['photo' => $filename, 'field_count' => count($metadataFields), 'common_fields' => true]);
        $run = image_tools_run($command);
        image_tools_debug_log('api.metadata_save.complete', ['photo' => $filename, 'status' => $run['status'], 'output' => $run['output']]);
        if ($run['status'] !== 0) {
            throw new RuntimeException('ExifTool failed: ' . trim($run['output']));
        }
        image_tools_json(['ok' => true, 'metadata' => image_tools_metadata($path)]);
    } catch (Throwable $e) {
        image_tools_json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

if ($action === 'restore') {
    $results = [];
    foreach ($paths as $filename => $path) {
        try {
            $backup = image_tools_latest_backup($album, $filename);
            if ($backup === null) {
                throw new RuntimeException('No Image Tools backup exists.');
            }
            if (!@copy($backup, $path)) {
                throw new RuntimeException('Unable to restore backup.');
            }
            @chmod($path, 0664);
            clearstatcache(true, $path);
            $results[] = ['photo' => $filename, 'ok' => true, 'info' => image_tools_info($path)];
        } catch (Throwable $e) {
            $results[] = ['photo' => $filename, 'ok' => false, 'error' => $e->getMessage()];
        }
    }
    image_tools_json(['ok' => true, 'results' => $results]);
}

image_tools_json(['ok' => false, 'error' => 'Unknown image tools action.'], 400);
