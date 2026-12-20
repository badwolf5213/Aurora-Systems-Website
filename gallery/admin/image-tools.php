<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();
$embedded = (string) ($_GET['embed'] ?? '') === '1';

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
        if (is_object($value)) {
            return get_class($value);
        }
        if (is_string($value) && strlen($value) > 1000) {
            return substr($value, 0, 1000) . '...[truncated]';
        }
        return $value;
    };

    $payload = [
        'ts' => gmdate('c'),
        'pid' => getmypid(),
        'event' => $event,
        'context' => $sanitize($context),
    ];
    @file_put_contents($logFile, json_encode($payload, JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    image_tools_debug_log('php.warning', [
        'severity' => $severity,
        'message' => $message,
        'file' => $file,
        'line' => $line,
    ]);
    return false;
});

register_shutdown_function(static function (): void {
    $last = error_get_last();
    if (is_array($last) && in_array($last['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        image_tools_debug_log('php.fatal', $last);
    }
    image_tools_debug_log('page.shutdown');
});

image_tools_debug_log('page.request', [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'uri' => $_SERVER['REQUEST_URI'] ?? '',
    'get' => $_GET,
]);
$user = dc_comments_current_user();
image_tools_debug_log('page.auth', [
    'user_id' => $user['id'] ?? null,
    'role' => $user['role'] ?? null,
    'authorized' => dc_comments_can_open_control_panel($user),
]);
if (!dc_comments_can_open_control_panel($user)) {
    header('Location: /gallery/admin/login.php' . ($embedded ? '?embed=1' : ''));
    exit;
}


function image_tools_page_metadata(string $path): array
{
    $result = [
        'title' => '',
        'description' => '',
        'copyright' => '',
        'keywords' => [],
        'fields' => [],
    ];

    $exiftool = '/usr/bin/exiftool';
    if (!is_executable($exiftool)) {
        return $result;
    }

    // Read all embedded metadata with group-qualified tag names. File/System/
    // Composite values are inspection data, not writable embedded metadata.
    $command = implode(' ', array_map('escapeshellarg', [
        $exiftool,
        '-j',
        '-G1',
        '-s',
        '-a',
        $path,
    ])) . ' 2>&1';

    $output = [];
    $status = 0;
    image_tools_debug_log('exiftool.exec.start', ['path' => $path, 'mode' => 'all_metadata']);
    exec($command, $output, $status);
    image_tools_debug_log('exiftool.exec.complete', [
        'path' => $path,
        'status' => $status,
        'output_lines' => count($output),
    ]);
    if ($status !== 0) {
        return $result;
    }

    $decoded = json_decode(implode("\n", $output), true);
    image_tools_debug_log('exiftool.json', [
        'path' => $path,
        'json_error' => json_last_error_msg(),
        'decoded_rows' => is_array($decoded) ? count($decoded) : 0,
    ]);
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
        if (in_array($group, $skipGroups, true)) {
            continue;
        }
        if (!preg_match('/^[A-Za-z0-9_.-]+(?::[A-Za-z0-9_.-]+)?$/', $qualifiedTag)) {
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
        // ExifTool can represent large binary blocks as text placeholders. Do not
        // offer those as editable metadata values.
        $isBinaryPlaceholder = str_starts_with($displayValue, '(Binary data ');
        $fields[$qualifiedTag] = [
            'group' => $group,
            'tag' => $tag,
            'value' => $displayValue,
            'editable' => !$isBinaryPlaceholder,
        ];
    }
    ksort($fields, SORT_NATURAL | SORT_FLAG_CASE);

    $findValue = static function (array $fields, array $tagNames): string {
        foreach ($fields as $key => $field) {
            foreach ($tagNames as $tagName) {
                if (strcasecmp((string) $field['tag'], $tagName) === 0) {
                    return (string) $field['value'];
                }
            }
        }
        return '';
    };

    $keywordsText = $findValue($fields, ['Keywords', 'Subject']);
    $keywords = $keywordsText === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $keywordsText)), static fn(string $value): bool => $value !== ''));

    $result = [
        'title' => $findValue($fields, ['Title', 'ObjectName']),
        'description' => $findValue($fields, ['Description', 'ImageDescription', 'Caption-Abstract']),
        'copyright' => $findValue($fields, ['Copyright', 'CopyrightNotice']),
        'keywords' => $keywords,
        'fields' => $fields,
    ];
    image_tools_debug_log('exiftool.fields.detected', ['path' => $path, 'count' => count($fields), 'tags' => array_keys($fields)]);
    return $result;
}

function image_tools_page_has_backup(string $album, string $filename): bool
{
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        return false;
    }
    $backupDir = $albumPath . '/.image-tool-backups';
    if (!is_dir($backupDir)) {
        return false;
    }
    $entries = scandir($backupDir);
    if ($entries === false) {
        return false;
    }
    $prefix = $filename . '.';
    foreach ($entries as $entry) {
        if (str_starts_with($entry, $prefix) && str_ends_with($entry, '.bak') && is_file($backupDir . '/' . $entry)) {
            return true;
        }
    }
    return false;
}

$albums = gallery_all_albums();
image_tools_debug_log('albums.loaded', ['count' => count($albums)]);

$rawSelectedAlbum = (string) ($_GET['album'] ?? '');
$selectedAlbum = gallery_normalize_album_id($rawSelectedAlbum);
image_tools_debug_log('album.selected', [
    'raw' => $rawSelectedAlbum,
    'normalized' => $selectedAlbum,
    'resolved_path' => $selectedAlbum !== null && $selectedAlbum !== '' ? gallery_album_path($selectedAlbum) : null,
]);
$selectedPhotos = [];
$inspectedPhoto = '';
$inspectedMetadata = null;
$inspectedInfo = null;
$inspectedHasBackup = false;
$inspectError = '';
if ($selectedAlbum !== null && $selectedAlbum !== '' && gallery_album_path($selectedAlbum) !== null) {
    $galleryImageNames = gallery_images($selectedAlbum);
    image_tools_debug_log('photos.scan.start', [
        'album' => $selectedAlbum,
        'count' => count($galleryImageNames),
    ]);
    foreach ($galleryImageNames as $filename) {
        $path = gallery_safe_image($selectedAlbum, $filename);
        if ($path === null) {
            continue;
        }
        $size = @getimagesize($path);
        $selectedPhotos[] = [
            'name' => $filename,
            'url' => gallery_image_url($selectedAlbum, $filename),
            'width' => is_array($size) ? (int) ($size[0] ?? 0) : 0,
            'height' => is_array($size) ? (int) ($size[1] ?? 0) : 0,
            'format' => strtoupper((string) pathinfo($filename, PATHINFO_EXTENSION)),
            'bytes' => (int) (@filesize($path) ?: 0),
        ];
    }
    image_tools_debug_log('photos.scan.complete', [
        'album' => $selectedAlbum,
        'renderable_count' => count($selectedPhotos),
    ]);

}

$requestedInspect = basename((string) ($_GET['inspect'] ?? ''));
if ($selectedAlbum !== null && $selectedAlbum !== '' && $requestedInspect !== '') {
    image_tools_debug_log('inspect.requested', [
        'album' => $selectedAlbum,
        'photo' => $requestedInspect,
    ]);
    $inspectPath = gallery_safe_image($selectedAlbum, $requestedInspect);
    image_tools_debug_log('inspect.path', [
        'album' => $selectedAlbum,
        'photo' => $requestedInspect,
        'path' => $inspectPath,
        'exists' => $inspectPath !== null ? is_file($inspectPath) : false,
        'readable' => $inspectPath !== null ? is_readable($inspectPath) : false,
    ]);
    if ($inspectPath === null) {
        $inspectError = 'Photo not found: ' . $requestedInspect;
    } else {
        $inspectedPhoto = $requestedInspect;
        $inspectSize = @getimagesize($inspectPath);
        $inspectedInfo = [
            'width' => is_array($inspectSize) ? (int) ($inspectSize[0] ?? 0) : 0,
            'height' => is_array($inspectSize) ? (int) ($inspectSize[1] ?? 0) : 0,
            'format' => strtoupper((string) pathinfo($requestedInspect, PATHINFO_EXTENSION)),
            'bytes' => (int) (@filesize($inspectPath) ?: 0),
        ];
        image_tools_debug_log('inspect.image_info', [
            'photo' => $requestedInspect,
            'width' => $inspectedInfo['width'],
            'height' => $inspectedInfo['height'],
            'format' => $inspectedInfo['format'],
            'bytes' => $inspectedInfo['bytes'],
        ]);
        $inspectedMetadata = image_tools_page_metadata($inspectPath);
        image_tools_debug_log('inspect.metadata', [
            'photo' => $requestedInspect,
            'loaded' => is_array($inspectedMetadata),
            'title_present' => ($inspectedMetadata['title'] ?? '') !== '',
            'description_present' => ($inspectedMetadata['description'] ?? '') !== '',
            'copyright_present' => ($inspectedMetadata['copyright'] ?? '') !== '',
            'keyword_count' => is_array($inspectedMetadata['keywords'] ?? null) ? count($inspectedMetadata['keywords']) : 0,
        ]);
        $inspectedHasBackup = image_tools_page_has_backup($selectedAlbum, $requestedInspect);
    }
}

$requiredImageTools = [
    'ImageMagick convert' => '/usr/bin/convert',
    'ImageMagick identify' => '/usr/bin/identify',
    'ExifTool' => '/usr/bin/exiftool',
    'libvips' => '/usr/bin/vips',
    'jpegoptim' => '/usr/bin/jpegoptim',
    'OptiPNG' => '/usr/bin/optipng',
    'pngquant' => '/usr/bin/pngquant',
    'cwebp' => '/usr/bin/cwebp',
    'FFmpeg' => '/usr/bin/ffmpeg',
    'ffprobe' => '/usr/bin/ffprobe',
];
$missingImageTools = [];
foreach ($requiredImageTools as $toolLabel => $toolPath) {
    if (!is_file($toolPath) || !is_executable($toolPath)) {
        $missingImageTools[$toolLabel] = $toolPath;
    }
}

$pageTitle = 'Gallery Image Tools';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Aurora gallery image manipulation tools.">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
        <link rel="icon" href="/images/favicon.ico">
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
    <link rel="stylesheet" href="/gallery/admin/admin.css">
</head>
<body class="<?= $embedded ? 'admin-embedded' : '' ?>">
<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/header.php'; } ?>

<main class="site-main">
    <section class="section gallery-admin-section">
        <div class="container gallery-admin-container">
            <div class="gallery-admin-header">
                <div>
                    <h1>Gallery Image Tools</h1>
                    <p>Inspect and process gallery images using the server's local media tools.</p>
                </div>
                <div class="gallery-admin-header-actions">
                    <a href="/gallery/admin/<?= $embedded ? '?embed=1' : '' ?>">Admin Home</a>
                    <a href="/gallery/">Gallery</a>
                </div>
            </div>

            <div class="gallery-upload-panel">
                <h2>1. Choose Album and Photos</h2>
                <form class="gallery-upload-fields" method="get" action="/gallery/admin/image-tools.php">
                    <label for="image-tools-album"><strong>Album</strong></label>
                    <select id="image-tools-album" name="album">
                        <option value="">Choose an album</option>
                        <?php foreach ($albums as $album): ?>
                            <?php $albumSlug = (string) $album['slug']; ?>
                            <option value="<?= htmlspecialchars($albumSlug, ENT_QUOTES, 'UTF-8') ?>"<?= $albumSlug === $selectedAlbum ? ' selected' : '' ?>>
                                <?= htmlspecialchars(str_repeat('— ', (int) ($album['depth'] ?? 0)) . (string) $album['title'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="gallery-upload-actions">
                        <button type="submit" id="image-tools-load-photos">Load Photos</button>
                    </div>
                </form>

                <div id="image-tools-photo-area"<?= $selectedAlbum !== null && $selectedAlbum !== '' ? '' : ' hidden' ?>>
                    <div class="gallery-upload-actions">
                        <button type="button" id="image-tools-select-all">Select all</button>
                        <button type="button" id="image-tools-select-none">Clear selection</button>
                    </div>
                    <form method="get" action="/gallery/admin/image-tools.php#image-tools-inspection">
                        <input type="hidden" name="album" value="<?= htmlspecialchars((string) $selectedAlbum, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="reader-control-table-wrap">
                        <table class="reader-control-table">
                            <thead>
                                <tr>
                                    <th scope="col">Use</th>
                                    <th scope="col">Photo</th>
                                    <th scope="col">Dimensions</th>
                                    <th scope="col">Format</th>
                                    <th scope="col">Size</th>
                                    <th scope="col">Inspect</th>
                                </tr>
                            </thead>
                            <tbody id="image-tools-photo-list">
                                <?php foreach ($selectedPhotos as $photo): ?>
                                    <tr>
                                        <td><input type="checkbox" value="<?= htmlspecialchars((string) $photo['name'], ENT_QUOTES, 'UTF-8') ?>"<?= (string) $photo['name'] === $inspectedPhoto ? ' checked' : '' ?> aria-label="Select <?= htmlspecialchars((string) $photo['name'], ENT_QUOTES, 'UTF-8') ?>"></td>
                                        <td><a href="<?= htmlspecialchars((string) $photo['url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"><?= htmlspecialchars((string) $photo['name'], ENT_QUOTES, 'UTF-8') ?></a></td>
                                        <td><?= $photo['width'] > 0 && $photo['height'] > 0 ? (int) $photo['width'] . ' × ' . (int) $photo['height'] : 'Unknown' ?></td>
                                        <td><?= htmlspecialchars((string) $photo['format'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td data-image-bytes="<?= (int) $photo['bytes'] ?>"></td>
                                        <td><button type="submit" name="inspect" value="<?= htmlspecialchars((string) $photo['name'], ENT_QUOTES, 'UTF-8') ?>">Inspect</button></td>
                                    </tr>
                                    <?php if ((string) $photo['name'] === $inspectedPhoto && $inspectedInfo !== null && $inspectedMetadata !== null): ?>
                                        <tr class="image-tools-inspect-row" id="image-tools-inspection">
                                            <td colspan="6">
                                                <div class="image-tools-inspect-details">
                                                    <div><strong>Photo:</strong> <?= htmlspecialchars($inspectedPhoto, ENT_QUOTES, 'UTF-8') ?></div>
                                                    <div><strong>Dimensions:</strong> <?= (int) $inspectedInfo['width'] ?> × <?= (int) $inspectedInfo['height'] ?></div>
                                                    <div><strong>Format:</strong> <?= htmlspecialchars((string) $inspectedInfo['format'], ENT_QUOTES, 'UTF-8') ?></div>
                                                    <div><strong>File size:</strong> <?= number_format(((int) $inspectedInfo['bytes']) / 1024 / 1024, 2) ?> MB</div>
                                                    <div><strong>Title:</strong> <?= htmlspecialchars($inspectedMetadata['title'] !== '' ? $inspectedMetadata['title'] : '(none)', ENT_QUOTES, 'UTF-8') ?></div>
                                                    <div><strong>Description:</strong> <?= htmlspecialchars($inspectedMetadata['description'] !== '' ? $inspectedMetadata['description'] : '(none)', ENT_QUOTES, 'UTF-8') ?></div>
                                                    <div><strong>Copyright:</strong> <?= htmlspecialchars($inspectedMetadata['copyright'] !== '' ? $inspectedMetadata['copyright'] : '(none)', ENT_QUOTES, 'UTF-8') ?></div>
                                                    <div><strong>Keywords:</strong> <?= htmlspecialchars($inspectedMetadata['keywords'] !== [] ? implode(', ', $inspectedMetadata['keywords']) : '(none)', ENT_QUOTES, 'UTF-8') ?></div>
                                                    <div><strong>Backup:</strong> <?= $inspectedHasBackup ? 'Available' : 'None yet' ?></div>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                    </form>
                    <?php if ($inspectError !== ''): ?>
                        <p class="gallery-upload-status" role="alert"><?= htmlspecialchars($inspectError, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                </div>
                <p class="gallery-upload-status" id="image-tools-list-status" aria-live="polite"><?= $selectedAlbum !== null && $selectedAlbum !== '' ? count($selectedPhotos) . ' photo' . (count($selectedPhotos) === 1 ? '' : 's') . ' available.' : 'Choose an album to load its photos.' ?></p>
            </div>

            <div class="gallery-upload-panel">
                <h2>2. Image Operations</h2>
                <p><strong>Every destructive operation creates a server-side backup first.</strong> The most recent backup can be restored below.</p>

                <div class="gallery-admin-grid">
                    <div class="gallery-admin-card">
                        <h3>Rotate / Flip</h3>
                        <div class="gallery-upload-actions">
                            <button type="button" data-image-operation="rotate_left">Rotate Left</button>
                            <button type="button" data-image-operation="rotate_right">Rotate Right</button>
                            <button type="button" data-image-operation="flip_horizontal">Flip Horizontal</button>
                            <button type="button" data-image-operation="flip_vertical">Flip Vertical</button>
                        </div>
                    </div>

                    <div class="gallery-admin-card">
                        <h3>Resize</h3>
                        <p>Images are scaled proportionally and never stretched.</p>
                        <label for="image-tools-width"><strong>Maximum width</strong></label>
                        <input id="image-tools-width" type="number" min="1" max="20000" placeholder="e.g. 1920">
                        <label for="image-tools-height"><strong>Maximum height</strong></label>
                        <input id="image-tools-height" type="number" min="1" max="20000" placeholder="e.g. 1080">
                        <label><input id="image-tools-no-enlarge" type="checkbox" checked> Do not enlarge smaller images</label>
                        <div class="gallery-upload-actions">
                            <button type="button" id="image-tools-resize">Resize Selected</button>
                        </div>
                    </div>

                    <div class="gallery-admin-card">
                        <h3>Optimize</h3>
                        <p>Uses jpegoptim, OptiPNG, or WebP tools when appropriate.</p>
                        <label for="image-tools-quality"><strong>JPEG/WebP quality</strong></label>
                        <input id="image-tools-quality" type="number" min="1" max="100" value="88">
                        <div class="gallery-upload-actions">
                            <button type="button" id="image-tools-optimize">Optimize Selected</button>
                        </div>
                    </div>

                    <div class="gallery-admin-card">
                        <h3>Convert Gallery to WebP</h3>
                        <p>Convert every existing non-WebP Gallery image, including images in subalbums, to a servable WebP file.</p>
                        <label for="image-tools-webp-quality"><strong>WebP quality</strong></label>
                        <input id="image-tools-webp-quality" type="number" min="1" max="100" value="88">
                        <div class="gallery-upload-mode" role="radiogroup" aria-label="Existing original handling">
                            <label><input type="radio" name="image_tools_original_policy" value="delete" checked> Delete originals after successful conversion</label>
                            <label><input type="radio" name="image_tools_original_policy" value="keep"> Keep originals in protected storage</label>
                        </div>
                        <div class="gallery-upload-actions">
                            <button type="button" id="image-tools-convert-webp">Convert All Non-WebP Images</button>
                        </div>
                        <p class="gallery-upload-status" id="image-tools-webp-status" aria-live="polite">Ready to convert existing Gallery images.</p>
                        <progress id="image-tools-webp-progress" value="0" max="1" style="width:100%; display:none;"></progress>
                        <pre id="image-tools-webp-log" aria-live="polite" style="display:none; margin-top:10px; max-height:260px; overflow:auto; white-space:pre-wrap; word-break:break-word; background:#111; color:#eee; padding:10px; border-radius:4px; font:12px/1.4 Consolas,monospace;"></pre>
                    </div>

                    <div class="gallery-admin-card">
                        <h3>Metadata</h3>
                        <p>Remove embedded EXIF/IPTC/XMP metadata from selected images.</p>
                        <div class="gallery-upload-actions">
                            <button type="button" id="image-tools-strip">Strip Metadata</button>
                        </div>
                    </div>

                    <div class="gallery-admin-card">
                        <h3>Aurora Watermark</h3>
                        <p>Watermarks are generated only on served or downloaded copies. Original Gallery files are never watermarked.</p>
                        <div class="gallery-upload-actions">
                            <a class="site-button" href="/gallery/admin/watermark.php<?= $embedded ? '?embed=1' : '' ?>">Open Watermark Manager</a>
                        </div>
                    </div>
                </div>

                <p class="gallery-upload-status" id="image-tools-operation-status" aria-live="polite"></p>
            </div>

            <div class="gallery-upload-panel">
                <h2>3. Embedded Metadata Editor</h2>
                <?php if ($inspectedMetadata !== null && $inspectedPhoto !== ''): ?>
                    <p><strong>Editing metadata for:</strong> <?= htmlspecialchars($inspectedPhoto, ENT_QUOTES, 'UTF-8') ?></p>
                    <p>All embedded metadata fields detected by ExifTool are shown below. File/system/computed properties remain in the inspection block above and are not written back as metadata.</p>
                    <?php if (($inspectedMetadata['fields'] ?? []) !== []): ?>
                        <?php
                        $metadataGroups = [
                            'Common' => [],
                            'EXIF / Camera' => [],
                            'IPTC' => [],
                            'XMP' => [],
                            'ICC / Color Profile' => [],
                            'Other detected metadata' => [],
                        ];
                        $commonMetadataTags = [
                            'title', 'objectname', 'description', 'imagedescription', 'caption-abstract',
                            'copyright', 'copyrightnotice', 'rights', 'artist', 'creator', 'author',
                            'keywords', 'subject', 'rating', 'label', 'comment', 'usercomment',
                        ];

                        foreach ($inspectedMetadata['fields'] as $qualifiedTag => $field) {
                            $groupName = (string) ($field['group'] ?? '');
                            $tagName = strtolower((string) ($field['tag'] ?? ''));
                            $groupUpper = strtoupper($groupName);

                            if (in_array($tagName, $commonMetadataTags, true)) {
                                $bucket = 'Common';
                            } elseif (str_starts_with($groupUpper, 'EXIF') || str_contains($groupUpper, 'MAKER')) {
                                $bucket = 'EXIF / Camera';
                            } elseif (str_starts_with($groupUpper, 'IPTC')) {
                                $bucket = 'IPTC';
                            } elseif (str_starts_with($groupUpper, 'XMP')) {
                                $bucket = 'XMP';
                            } elseif (str_starts_with($groupUpper, 'ICC') || str_contains($groupUpper, 'PROFILE') || str_contains($groupUpper, 'COLOR')) {
                                $bucket = 'ICC / Color Profile';
                            } else {
                                $bucket = 'Other detected metadata';
                            }

                            $metadataGroups[$bucket][(string) $qualifiedTag] = $field;
                        }
                        ?>
                        <p><strong><?= count($inspectedMetadata['fields']) ?></strong> embedded metadata field<?= count($inspectedMetadata['fields']) === 1 ? '' : 's' ?> detected. Open only the groups you need.</p>
                        <div id="image-tools-metadata-table">
                            <?php foreach ($metadataGroups as $groupLabel => $groupFields): ?>
                                <?php if ($groupFields === []) { continue; } ?>
                                <details<?= $groupLabel === 'Common' ? ' open' : '' ?>>
                                    <summary><strong><?= htmlspecialchars($groupLabel, ENT_QUOTES, 'UTF-8') ?></strong> (<?= count($groupFields) ?>)</summary>
                                    <div class="reader-control-table-wrap">
                                        <table class="reader-control-table">
                                            <thead>
                                                <tr>
                                                    <th scope="col">Metadata field</th>
                                                    <th scope="col">Value</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            <?php foreach ($groupFields as $qualifiedTag => $field): ?>
                                                <tr>
                                                    <td><strong><?= htmlspecialchars((string) $qualifiedTag, ENT_QUOTES, 'UTF-8') ?></strong></td>
                                                    <td>
                                                        <?php if (!empty($field['editable'])): ?>
                                                            <textarea rows="2" data-image-metadata-tag="<?= htmlspecialchars((string) $qualifiedTag, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($field['value'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                                                        <?php else: ?>
                                                            <textarea rows="2" readonly title="ExifTool reported this value as non-editable binary/profile data."><?= htmlspecialchars((string) ($field['value'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </details>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p>No embedded EXIF/IPTC/XMP metadata fields were detected in this image. New common metadata fields can still be added below.</p>
                    <?php endif; ?>

                    <h3>Common metadata</h3>
                    <div class="gallery-upload-fields">
                        <label for="image-tools-meta-title"><strong>Title</strong></label>
                        <input id="image-tools-meta-title" type="text" maxlength="500" value="<?= htmlspecialchars((string) ($inspectedMetadata['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">

                        <label for="image-tools-meta-description"><strong>Description</strong></label>
                        <textarea id="image-tools-meta-description" rows="5"><?= htmlspecialchars((string) ($inspectedMetadata['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>

                        <label for="image-tools-meta-copyright"><strong>Copyright</strong></label>
                        <input id="image-tools-meta-copyright" type="text" maxlength="500" value="<?= htmlspecialchars((string) ($inspectedMetadata['copyright'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">

                        <label for="image-tools-meta-keywords"><strong>Keywords</strong></label>
                        <input id="image-tools-meta-keywords" type="text" placeholder="comma, separated, keywords" value="<?= htmlspecialchars(implode(', ', (array) ($inspectedMetadata['keywords'] ?? [])), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="gallery-upload-actions">
                        <button type="button" id="image-tools-save-metadata">Save Metadata</button>
                    </div>
                    <p class="gallery-upload-status" id="image-tools-metadata-status" aria-live="polite"><?= htmlspecialchars($inspectedPhoto . ' metadata extracted and ready to edit.', ENT_QUOTES, 'UTF-8') ?></p>
                <?php else: ?>
                    <p>Click <strong>Inspect</strong> beside a photo. Its detected embedded metadata will be loaded here for editing.</p>
                    <p class="gallery-upload-status" id="image-tools-metadata-status" aria-live="polite"></p>
                <?php endif; ?>
            </div>

            <div class="gallery-upload-panel">
                <h2>4. Restore</h2>
                <p>Restore each selected photo from its most recent Image Tools backup.</p>
                <div class="gallery-upload-actions">
                    <button type="button" id="image-tools-restore">Restore Latest Backup</button>
                </div>
                <p class="gallery-upload-status" id="image-tools-restore-status" aria-live="polite"></p>
            </div>

            <?php if ($missingImageTools !== []): ?>
                <div class="gallery-upload-panel" role="alert">
                    <h2>Media Tool Warning</h2>
                    <p>The following server-side media tools are unavailable to PHP:</p>
                    <ul>
                        <?php foreach ($missingImageTools as $toolLabel => $toolPath): ?>
                            <li><strong><?= htmlspecialchars($toolLabel, ENT_QUOTES, 'UTF-8') ?></strong>: <code><?= htmlspecialchars($toolPath, ENT_QUOTES, 'UTF-8') ?></code></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
    </section>
</main>

<script>
window.galleryImageToolsConfig = {
    apiUrl: '/gallery/admin/image-tools-api.php',
    csrf: <?= json_encode(dc_comments_csrf_token(), JSON_UNESCAPED_SLASHES) ?>,
    inspectedPhoto: <?= json_encode($inspectedPhoto, JSON_UNESCAPED_SLASHES) ?>
};
</script>
<script src="/gallery/admin/image-tools.js?v=<?= rawurlencode((string) (@filemtime(__DIR__ . '/image-tools.js') ?: time())) ?>"></script>
<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
</body>
</html>
