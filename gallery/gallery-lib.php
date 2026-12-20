<?php
declare(strict_types=1);

const GALLERY_ALBUMS_DIR = __DIR__ . '/albums';
const GALLERY_ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
const GALLERY_ALBUM_HEADER_IMAGES_DIR = __DIR__ . '/assets/album-headers';
const GALLERY_ALBUM_HEADER_IMAGE_EXTENSIONS = ['webp', 'png', 'jpg', 'jpeg', 'gif'];

const GALLERY_CATEGORY_COVERS_DIR = __DIR__ . '/data/category-covers';
const GALLERY_CATEGORY_COVERS_INDEX = GALLERY_CATEGORY_COVERS_DIR . '/covers.json';

function gallery_category_cover_map(): array
{
    if (!is_file(GALLERY_CATEGORY_COVERS_INDEX)) {
        return [];
    }
    $raw = @file_get_contents(GALLERY_CATEGORY_COVERS_INDEX);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function gallery_category_cover_save_map(array $map): bool
{
    if (!is_dir(GALLERY_CATEGORY_COVERS_DIR)
        && !@mkdir(GALLERY_CATEGORY_COVERS_DIR, 02775, true)
        && !is_dir(GALLERY_CATEGORY_COVERS_DIR)) {
        return false;
    }

    $json = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }

    $tmp = GALLERY_CATEGORY_COVERS_INDEX . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, GALLERY_CATEGORY_COVERS_INDEX)) {
        @unlink($tmp);
        return false;
    }
    @chmod(GALLERY_CATEGORY_COVERS_INDEX, 0660);
    return true;
}

function gallery_category_cover_info(string $album): ?array
{
    $album = gallery_normalize_album_id($album);
    if ($album === null || $album === '') {
        return null;
    }

    $map = gallery_category_cover_map();
    $filename = isset($map[$album]) && is_string($map[$album]) ? basename($map[$album]) : '';
    if ($filename === '') {
        return null;
    }

    $path = GALLERY_CATEGORY_COVERS_DIR . '/' . $filename;
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }

    $image = @getimagesize($path);
    $mime = is_array($image) ? (string) ($image['mime'] ?? '') : '';
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
        return null;
    }

    return [
        'album' => $album,
        'filename' => $filename,
        'path' => $path,
        'mime' => $mime,
        'url' => '/gallery/category-cover.php?album=' . rawurlencode($album),
    ];
}

function gallery_category_cover_url(string $album): string
{
    $cover = gallery_category_cover_info($album);
    return is_array($cover) ? (string) $cover['url'] : '';
}

function gallery_category_cover_remove(string $album): bool
{
    $album = gallery_normalize_album_id($album);
    if ($album === null || $album === '') {
        return false;
    }

    $map = gallery_category_cover_map();
    $filename = isset($map[$album]) && is_string($map[$album]) ? basename($map[$album]) : '';
    if ($filename !== '') {
        @unlink(GALLERY_CATEGORY_COVERS_DIR . '/' . $filename);
    }
    unset($map[$album]);
    return gallery_category_cover_save_map($map);
}

function gallery_category_cover_remap(string $oldAlbum, string $newAlbum): void
{
    $oldAlbum = gallery_normalize_album_id($oldAlbum) ?? '';
    $newAlbum = gallery_normalize_album_id($newAlbum) ?? '';
    if ($oldAlbum === '' || $newAlbum === '') {
        return;
    }

    $map = gallery_category_cover_map();
    if (!isset($map[$oldAlbum]) || !is_string($map[$oldAlbum])) {
        return;
    }

    $filename = basename($map[$oldAlbum]);
    unset($map[$oldAlbum]);

    $map[$newAlbum] = $filename;
    gallery_category_cover_save_map($map);
}

function gallery_normalize_album_id(string $album): ?string
{
    $album = trim(str_replace('\\', '/', $album), '/');
    if ($album === '') {
        return '';
    }

    $parts = explode('/', $album);
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..' || preg_match('/^[A-Za-z0-9_-]+$/', $part) !== 1) {
            return null;
        }
    }

    return implode('/', $parts);
}

function gallery_album_path(string $album): ?string
{
    $album = gallery_normalize_album_id($album);
    if ($album === null || $album === '') {
        return null;
    }

    $path = GALLERY_ALBUMS_DIR . '/' . $album;
    return is_dir($path) ? $path : null;
}

function gallery_album_parent_id(string $album): string
{
    $album = gallery_normalize_album_id($album) ?? '';
    if ($album === '' || !str_contains($album, '/')) {
        return '';
    }
    return substr($album, 0, (int) strrpos($album, '/'));
}

function gallery_album_basename(string $album): string
{
    $album = gallery_normalize_album_id($album) ?? '';
    if ($album === '') {
        return '';
    }
    $parts = explode('/', $album);
    return (string) end($parts);
}

function gallery_album_ancestor_ids(string $album, bool $includeCurrent = false): array
{
    $album = gallery_normalize_album_id($album) ?? '';
    if ($album === '') {
        return [];
    }

    $parts = explode('/', $album);
    $ancestors = [];
    $path = [];
    $lastIndex = count($parts) - 1;

    foreach ($parts as $index => $part) {
        $path[] = $part;
        if ($includeCurrent || $index < $lastIndex) {
            $ancestors[] = implode('/', $path);
        }
    }

    return $ancestors;
}

function gallery_album_breadcrumb_items(string $album): array
{
    $items = [
        [
            'album' => '',
            'title' => 'Gallery',
            'url' => '/gallery/',
        ],
    ];

    foreach (gallery_album_ancestor_ids($album, true) as $albumId) {
        if (gallery_album_path($albumId) === null) {
            continue;
        }

        $metadata = gallery_album_metadata($albumId);
        $items[] = [
            'album' => $albumId,
            'title' => (string) $metadata['title'],
            'url' => '/gallery/album.php?album=' . rawurlencode($albumId),
        ];
    }

    return $items;
}


function gallery_album_header_key(string $value): string
{
    $value = html_entity_decode(trim($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (is_string($converted) && $converted !== '') {
            $value = $converted;
        }
    }

    $value = str_replace('&', ' ', $value);
    $value = preg_replace('/[^A-Za-z0-9-]+/', '_', $value) ?? '';
    $value = preg_replace('/_+/', '_', $value) ?? $value;
    return trim($value, '_');
}

function gallery_album_header_safe_filename(string $filename): string
{
    $filename = basename(trim($filename));
    if ($filename === '' || str_contains($filename, '..') || preg_match('/^[A-Za-z0-9_.-]+$/', $filename) !== 1) {
        return '';
    }

    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return in_array($extension, GALLERY_ALBUM_HEADER_IMAGE_EXTENSIONS, true) ? $filename : '';
}

function gallery_album_header_image_info(string $album): ?array
{
    $album = gallery_normalize_album_id($album);
    if ($album === null || $album === '') {
        return null;
    }

    if (!is_dir(GALLERY_ALBUM_HEADER_IMAGES_DIR)) {
        return null;
    }

    $metadata = gallery_album_metadata($album);
    $candidates = [];
    $configured = isset($metadata['header_image']) && is_string($metadata['header_image'])
        ? gallery_album_header_safe_filename($metadata['header_image'])
        : '';
    if ($configured !== '') {
        $candidates[] = $configured;
    }

    $keys = array_values(array_unique(array_filter([
        gallery_album_header_key((string) $metadata['title']),
        gallery_album_header_key(gallery_album_basename($album)),
    ])));

    foreach ($keys as $key) {
        foreach (GALLERY_ALBUM_HEADER_IMAGE_EXTENSIONS as $extension) {
            $candidates[] = $key . '_Head_2048x700.' . $extension;
            $candidates[] = $key . '_Head.' . $extension;
            $candidates[] = $key . '.' . $extension;
        }
    }

    foreach (array_values(array_unique($candidates)) as $filename) {
        $filename = gallery_album_header_safe_filename($filename);
        if ($filename === '') {
            continue;
        }
        $path = GALLERY_ALBUM_HEADER_IMAGES_DIR . '/' . $filename;
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        return [
            'filename' => $filename,
            'path' => $path,
            'url' => '/gallery/assets/album-headers/' . rawurlencode($filename),
        ];
    }

    return null;
}

function gallery_album_header_image_url(string $album): string
{
    $image = gallery_album_header_image_info($album);
    return is_array($image) ? (string) $image['url'] : '';
}

function gallery_render_album_title_heading(string $album, string $title): void
{
    $title = trim($title) !== '' ? trim($title) : 'Gallery Album';
    $headerImageUrl = gallery_album_header_image_url($album);
    if ($headerImageUrl !== '') {
        echo '<h1 class="gallery-title-image-heading">';
        echo '<img class="gallery-title-image" src="' . htmlspecialchars($headerImageUrl, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">';
        echo '</h1>';
        return;
    }

    echo '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
}

function gallery_render_album_tree_menu(string $currentAlbum): void
{
    $expandedAlbums = array_fill_keys(gallery_album_ancestor_ids($currentAlbum, true), true);
    ?>
    <nav class="gallery-album-tree" aria-labelledby="gallery-album-tree-title">
        <h2 id="gallery-album-tree-title">Gallery Menu</h2>
        <a class="gallery-tree-home" href="/gallery/">Gallery Home</a>
        <?php gallery_render_album_tree_branch('', $currentAlbum, $expandedAlbums); ?>
    </nav>
    <?php
}

function gallery_render_album_tree_branch(string $parent, string $currentAlbum, array $expandedAlbums, int $depth = 0): void
{
    $children = gallery_album_child_ids($parent);
    if ($children === []) {
        return;
    }

    $listClass = $depth === 0 ? 'gallery-tree-list gallery-tree-list-root' : 'gallery-tree-list gallery-tree-list-child';
    echo '<ul class="' . htmlspecialchars($listClass, ENT_QUOTES, 'UTF-8') . '">';

    foreach ($children as $child) {
        $metadata = gallery_album_metadata($child);
        $grandchildren = gallery_album_child_ids($child);
        $hasChildren = $grandchildren !== [];
        $isCurrent = $child === $currentAlbum;
        $isExpanded = isset($expandedAlbums[$child]);

        $classes = ['gallery-tree-item'];
        if ($hasChildren) {
            $classes[] = 'has-children';
        }
        if ($isExpanded) {
            $classes[] = 'is-expanded';
        }
        if ($isCurrent) {
            $classes[] = 'is-current';
        }

        echo '<li class="' . htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8') . '">';
        echo '<div class="gallery-tree-row">';
        echo '<span class="gallery-tree-toggle" aria-hidden="true">' . ($hasChildren ? ($isExpanded ? '-' : '+') : '') . '</span>';
        echo '<a class="gallery-tree-link" href="/gallery/album.php?album=' . rawurlencode($child) . '"';
        if ($isCurrent) {
            echo ' aria-current="page"';
        }
        echo '>' . htmlspecialchars((string) $metadata['title'], ENT_QUOTES, 'UTF-8') . '</a>';
        echo '</div>';

        if ($hasChildren && $isExpanded) {
            gallery_render_album_tree_branch($child, $currentAlbum, $expandedAlbums, $depth + 1);
        }

        echo '</li>';
    }

    echo '</ul>';
}


function gallery_humanize(string $value): string
{
    $value = preg_replace('/[_-]+/', ' ', $value) ?? $value;
    return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
}

function gallery_album_metadata(string $album): array
{
    $path = gallery_album_path($album);
    $metadata = [
        'title' => gallery_humanize(gallery_album_basename($album)),
        'description' => '',
        'cover' => '',
        'header_image' => '',
        'photos' => [],
        'photo_order' => [],
        'sort_order' => null,
    ];

    if ($path === null) {
        return $metadata;
    }

    $metadataFile = $path . '/album.json';
    if (!is_file($metadataFile)) {
        return $metadata;
    }

    $decoded = json_decode((string) file_get_contents($metadataFile), true);
    if (!is_array($decoded)) {
        return $metadata;
    }

    foreach (['title', 'description', 'cover', 'header_image'] as $key) {
        if (isset($decoded[$key]) && is_string($decoded[$key])) {
            $metadata[$key] = trim($decoded[$key]);
        }
    }

    if (isset($decoded['photos']) && is_array($decoded['photos'])) {
        $metadata['photos'] = $decoded['photos'];
    }

    if (isset($decoded['photo_order']) && is_array($decoded['photo_order'])) {
        $metadata['photo_order'] = array_values(array_filter(
            $decoded['photo_order'],
            static fn ($item): bool => is_string($item) && $item !== ''
        ));
    }

    if (isset($decoded['sort_order']) && is_int($decoded['sort_order']) && $decoded['sort_order'] >= 0) {
        $metadata['sort_order'] = $decoded['sort_order'];
    }

    return $metadata;
}

function gallery_images(string $album): array
{
    $path = gallery_album_path($album);
    if ($path === null) {
        return [];
    }

    $images = [];
    $entries = scandir($path);
    if ($entries === false) {
        return [];
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
            continue;
        }
        $fullPath = $path . '/' . $entry;
        if (!is_file($fullPath)) {
            continue;
        }
        $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        if (in_array($extension, GALLERY_ALLOWED_EXTENSIONS, true)) {
            $images[] = $entry;
        }
    }

    natcasesort($images);
    $images = array_values($images);

    $metadata = gallery_album_metadata($album);
    $storedOrder = $metadata['photo_order'] ?? [];
    if (!is_array($storedOrder) || $storedOrder === []) {
        return $images;
    }

    $available = array_fill_keys($images, true);
    $ordered = [];
    foreach ($storedOrder as $filename) {
        if (is_string($filename) && isset($available[$filename])) {
            $ordered[] = $filename;
            unset($available[$filename]);
        }
    }

    foreach ($images as $filename) {
        if (isset($available[$filename])) {
            $ordered[] = $filename;
        }
    }

    return $ordered;
}

function gallery_album_child_ids(string $parent = ''): array
{
    $parent = gallery_normalize_album_id($parent) ?? '';
    $base = $parent === '' ? GALLERY_ALBUMS_DIR : gallery_album_path($parent);
    if ($base === null || !is_dir($base)) {
        return [];
    }

    $children = [];
    $entries = scandir($base);
    if ($entries === false) {
        return [];
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
            continue;
        }
        if (preg_match('/^[A-Za-z0-9_-]+$/', $entry) !== 1) {
            continue;
        }
        $full = $base . '/' . $entry;
        if (!is_dir($full)) {
            continue;
        }
        $children[] = $parent === '' ? $entry : $parent . '/' . $entry;
    }

    usort($children, static function (string $a, string $b): int {
        $aMeta = gallery_album_metadata($a);
        $bMeta = gallery_album_metadata($b);
        $aOrder = $aMeta['sort_order'] ?? null;
        $bOrder = $bMeta['sort_order'] ?? null;

        if (is_int($aOrder) && is_int($bOrder) && $aOrder !== $bOrder) {
            return $aOrder <=> $bOrder;
        }
        if (is_int($aOrder) !== is_int($bOrder)) {
            return is_int($aOrder) ? -1 : 1;
        }

        return strcasecmp((string) $aMeta['title'], (string) $bMeta['title']);
    });
    return $children;
}

function gallery_album_total_photo_count(string $album): int
{
    $count = count(gallery_images($album));
    foreach (gallery_album_child_ids($album) as $child) {
        $count += gallery_album_total_photo_count($child);
    }
    return $count;
}

function gallery_album_cover_source(string $album): ?array
{
    $images = gallery_images($album);
    $meta = gallery_album_metadata($album);
    if ($images !== []) {
        $cover = in_array($meta['cover'], $images, true) ? $meta['cover'] : $images[0];
        return ['album' => $album, 'image' => $cover];
    }

    foreach (gallery_album_child_ids($album) as $child) {
        $source = gallery_album_cover_source($child);
        if ($source !== null) {
            return $source;
        }
    }
    return null;
}

function gallery_album_card_data(string $album): array
{
    $metadata = gallery_album_metadata($album);
    $coverSource = gallery_album_cover_source($album);
    return [
        'slug' => $album,
        'title' => $metadata['title'],
        'description' => $metadata['description'],
        'cover' => $coverSource['image'] ?? '',
        'cover_album' => $coverSource['album'] ?? '',
        'custom_cover_url' => gallery_category_cover_url($album),
        'count' => gallery_album_total_photo_count($album),
        'own_count' => count(gallery_images($album)),
        'child_count' => count(gallery_album_child_ids($album)),
    ];
}

function gallery_album_children(string $parent = ''): array
{
    return array_map('gallery_album_card_data', gallery_album_child_ids($parent));
}

function gallery_albums(): array
{
    return gallery_album_children('');
}

function gallery_all_albums(): array
{
    $result = [];
    $walk = static function (string $parent, int $depth) use (&$walk, &$result): void {
        foreach (gallery_album_child_ids($parent) as $id) {
            $item = gallery_album_card_data($id);
            $item['depth'] = $depth;
            $result[] = $item;
            $walk($id, $depth + 1);
        }
    };
    $walk('', 0);
    return $result;
}

function gallery_safe_image(string $album, string $image): ?string
{
    $path = gallery_album_path($album);
    if ($path === null || $image === '' || basename($image) !== $image || str_contains($image, '..')) {
        return null;
    }
    $extension = strtolower(pathinfo($image, PATHINFO_EXTENSION));
    if (!in_array($extension, GALLERY_ALLOWED_EXTENSIONS, true)) {
        return null;
    }
    $fullPath = $path . '/' . $image;
    return is_file($fullPath) ? $fullPath : null;
}

function gallery_album_url_path(string $album): string
{
    $normalized = gallery_normalize_album_id($album) ?? '';
    if ($normalized === '') {
        return '';
    }
    return implode('/', array_map('rawurlencode', explode('/', $normalized)));
}

function gallery_image_url(string $album, string $image): string
{
    return '/gallery/image.php?album=' . rawurlencode($album) . '&photo=' . rawurlencode($image);
}

const GALLERY_THUMBNAILS_DIR = __DIR__ . '/data/thumbnails';
const GALLERY_THUMBNAIL_MAX_SIZE = 480;
const GALLERY_THUMBNAIL_QUALITY = 78;

function gallery_thumbnail_cache_path(string $album, string $image): ?string
{
    $normalizedAlbum = gallery_normalize_album_id($album);
    if ($normalizedAlbum === null || $normalizedAlbum === '' || basename($image) !== $image || $image === '') {
        return null;
    }

    $source = gallery_safe_image($normalizedAlbum, $image);
    if ($source === null) {
        return null;
    }

    return GALLERY_THUMBNAILS_DIR . '/' . $normalizedAlbum . '/' . sha1($image) . '.webp';
}

function gallery_ensure_thumbnail(string $album, string $image): ?string
{
    $source = gallery_safe_image($album, $image);
    $thumbnail = gallery_thumbnail_cache_path($album, $image);
    if ($source === null || $thumbnail === null) {
        return null;
    }

    $sourceMtime = (int) @filemtime($source);
    $thumbnailMtime = is_file($thumbnail) ? (int) @filemtime($thumbnail) : 0;
    if ($thumbnailMtime >= $sourceMtime && (int) @filesize($thumbnail) > 0) {
        return $thumbnail;
    }

    $dir = dirname($thumbnail);
    if (!is_dir($dir) && !@mkdir($dir, 02775, true) && !is_dir($dir)) {
        return null;
    }
    @chmod(GALLERY_THUMBNAILS_DIR, 02775);
    @chmod($dir, 02775);

    $convert = gallery_imagemagick_binary();
    if ($convert === null) {
        return null;
    }

    $tmp = $dir . '/.' . basename($thumbnail) . '.tmp-' . bin2hex(random_bytes(4)) . '.webp';
    $geometry = GALLERY_THUMBNAIL_MAX_SIZE . 'x' . GALLERY_THUMBNAIL_MAX_SIZE . '>';
    $command = escapeshellarg($convert)
        . ' ' . escapeshellarg($source)
        . ' -auto-orient -strip -thumbnail ' . escapeshellarg($geometry)
        . ' -quality ' . escapeshellarg((string) GALLERY_THUMBNAIL_QUALITY)
        . ' ' . escapeshellarg($tmp)
        . ' 2>&1';

    $output = [];
    $status = 0;
    exec($command, $output, $status);
    if ($status !== 0 || !is_file($tmp) || (int) @filesize($tmp) <= 0) {
        @unlink($tmp);
        error_log('Gallery thumbnail generation failed for ' . $source . ': ' . implode(' | ', $output));
        return null;
    }

    if (!@rename($tmp, $thumbnail)) {
        @unlink($tmp);
        return null;
    }
    @chmod($thumbnail, 0664);
    @touch($thumbnail, max($sourceMtime, time()));
    return $thumbnail;
}

function gallery_delete_thumbnail(string $album, string $image): void
{
    $thumbnail = gallery_thumbnail_cache_path($album, $image);
    if ($thumbnail !== null && is_file($thumbnail)) {
        @unlink($thumbnail);
    }
}

function gallery_thumbnail_url(string $album, string $image): string
{
    $source = gallery_safe_image($album, $image);
    $version = $source !== null ? (string) ((int) @filemtime($source)) : '0';
    return '/gallery/thumbnail.php?album=' . rawurlencode($album)
        . '&photo=' . rawurlencode($image)
        . '&v=' . rawurlencode($version);
}

const GALLERY_PROTECTED_ORIGINALS_DIR = __DIR__ . '/data/originals';
const GALLERY_WEBP_CONVERSION_QUALITY = 88;

function gallery_webp_filename(string $filename): string
{
    $base = pathinfo($filename, PATHINFO_FILENAME);
    $base = trim(is_string($base) ? $base : '');
    if ($base === '') {
        $base = 'image';
    }
    return $base . '.webp';
}

function gallery_protected_original_path(string $album, string $filename): string
{
    $album = gallery_normalize_album_id($album);
    if ($album === null || $album === '' || $filename === '' || basename($filename) !== $filename || str_contains($filename, '..')) {
        throw new RuntimeException('Invalid protected original path.');
    }

    $dir = GALLERY_PROTECTED_ORIGINALS_DIR . '/' . $album;
    if (!is_dir($dir) && !@mkdir($dir, 02775, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create protected original-image storage.');
    }
    @chmod(GALLERY_PROTECTED_ORIGINALS_DIR, 02775);
    @chmod($dir, 02775);
    return $dir . '/' . $filename;
}

function gallery_convert_image_to_webp(string $source, string $destination, int $quality = GALLERY_WEBP_CONVERSION_QUALITY): void
{
    if (!is_file($source) || !is_readable($source)) {
        throw new RuntimeException('Source image is not readable for WebP conversion.');
    }
    if (realpath($source) !== false && realpath($source) === realpath($destination)) {
        throw new RuntimeException('Source and destination image paths cannot be the same.');
    }

    $convert = gallery_imagemagick_binary();
    if ($convert === null) {
        throw new RuntimeException('ImageMagick convert is required for WebP conversion.');
    }

    $quality = max(1, min(100, $quality));
    $tmp = dirname($destination) . '/.' . basename($destination) . '.webp-' . bin2hex(random_bytes(4)) . '.webp';
    $command = escapeshellarg($convert)
        . ' ' . escapeshellarg($source)
        . ' -auto-orient -quality ' . escapeshellarg((string) $quality)
        . ' ' . escapeshellarg($tmp)
        . ' 2>&1';

    $output = [];
    $status = 0;
    exec($command, $output, $status);
    if ($status !== 0 || !is_file($tmp) || (int) @filesize($tmp) <= 0) {
        @unlink($tmp);
        throw new RuntimeException('WebP conversion failed: ' . trim(implode("\n", $output)));
    }
    if (!@rename($tmp, $destination)) {
        @unlink($tmp);
        throw new RuntimeException('Unable to install converted WebP image.');
    }
    @chmod($destination, 0664);
}

function gallery_write_album_metadata_file(string $metadataFile, array $metadata): void
{
    $json = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('Unable to encode album metadata.');
    }
    $payload = $json . "\n";
    $directory = dirname($metadataFile);

    if (is_dir($directory) && is_writable($directory)) {
        $tmp = $metadataFile . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $payload, LOCK_EX) !== false && @rename($tmp, $metadataFile)) {
            @chmod($metadataFile, 0664);
            return;
        }
        @unlink($tmp);
    }

    if (is_file($metadataFile) && is_writable($metadataFile)) {
        $handle = @fopen($metadataFile, 'c+');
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
                    @chmod($metadataFile, 0664);
                    return;
                }
            } else {
                @fclose($handle);
            }
        }
    }

    throw new RuntimeException('Album metadata is not writable by PHP. Check write access for: ' . $directory);
}

function gallery_rewrite_album_photo_filename(string $album, string $oldName, string $newName): void
{
    $albumPath = gallery_album_path($album);
    if ($albumPath === null) {
        throw new RuntimeException('Album not found while updating metadata.');
    }
    if ($oldName === '' || $newName === '' || basename($oldName) !== $oldName || basename($newName) !== $newName) {
        throw new RuntimeException('Invalid filename while updating album metadata.');
    }
    if ($oldName === $newName) {
        return;
    }

    $metadataFile = $albumPath . '/album.json';
    if (!is_file($metadataFile)) {
        return;
    }

    $decoded = json_decode((string) file_get_contents($metadataFile), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Album metadata is invalid JSON for ' . $album . '.');
    }

    $changed = false;
    if (isset($decoded['photos']) && is_array($decoded['photos']) && array_key_exists($oldName, $decoded['photos'])) {
        $decoded['photos'][$newName] = $decoded['photos'][$oldName];
        unset($decoded['photos'][$oldName]);
        $changed = true;
    }

    if (isset($decoded['photo_order']) && is_array($decoded['photo_order'])) {
        $seen = [];
        $updatedOrder = [];
        foreach ($decoded['photo_order'] as $orderedName) {
            if (!is_string($orderedName)) {
                continue;
            }
            $value = $orderedName === $oldName ? $newName : $orderedName;
            if (!isset($seen[$value])) {
                $updatedOrder[] = $value;
                $seen[$value] = true;
            }
            if ($orderedName === $oldName) {
                $changed = true;
            }
        }
        $decoded['photo_order'] = $updatedOrder;
    }

    if (($decoded['cover'] ?? null) === $oldName) {
        $decoded['cover'] = $newName;
        $changed = true;
    }

    if ($changed) {
        gallery_write_album_metadata_file($metadataFile, $decoded);
    }
}

function gallery_photo_description(string $album, string $filename): string
{
    $metadata = gallery_album_metadata($album);
    $photos = $metadata['photos'] ?? [];
    if (!is_array($photos) || !array_key_exists($filename, $photos)) {
        return '';
    }
    $entry = $photos[$filename];
    if (is_string($entry)) {
        return trim($entry);
    }
    if (is_array($entry) && isset($entry['description']) && is_string($entry['description'])) {
        return trim($entry['description']);
    }
    return '';
}

function gallery_image_title(string $filename): string
{
    return gallery_humanize(pathinfo($filename, PATHINFO_FILENAME));
}

const GALLERY_WATERMARK_DIR = __DIR__ . '/data/watermark';
const GALLERY_WATERMARK_SETTINGS_FILE = GALLERY_WATERMARK_DIR . '/settings.json';
const GALLERY_SUPER_WATERMARK_KEY_FILE = GALLERY_WATERMARK_DIR . '/super-watermark.key';

function gallery_watermark_source_path(): ?string
{
    // Prefer the administrator-uploaded watermark stored in protected runtime data.
    foreach (['png', 'jpg', 'jpeg', 'webp', 'gif'] as $extension) {
        $candidate = GALLERY_WATERMARK_DIR . '/watermark.' . $extension;
        if (is_file($candidate) && is_readable($candidate)) {
            return $candidate;
        }
    }

    // First-run fallback: keep the gallery fully functional before the administrator
    // uploads a replacement watermark. This is the existing Aurora watermark asset
    // that shipped with the current site. It is READ ONLY and is never modified.
    $fallback = __DIR__ . '/assets/Aurora_Watermark_Sm.png';
    if (is_file($fallback) && is_readable($fallback)) {
        return $fallback;
    }

    return null;
}

function gallery_watermark_settings(): array
{
    $settings = ['position' => 'center', 'size' => 50, 'transparency' => 50, 'copyright' => '', 'super_watermark' => false, 'super_watermark_id' => ''];
    if (!is_file(GALLERY_WATERMARK_SETTINGS_FILE)) return $settings;
    $decoded = json_decode((string) file_get_contents(GALLERY_WATERMARK_SETTINGS_FILE), true);
    if (!is_array($decoded)) return $settings;
    $positions = ['top-left', 'top-right', 'center', 'bottom-left', 'bottom-right'];
    if (isset($decoded['position']) && is_string($decoded['position']) && in_array($decoded['position'], $positions, true)) $settings['position'] = $decoded['position'];
    $size = (int) ($decoded['size'] ?? 50);
    if (in_array($size, [25,50,75], true)) $settings['size'] = $size;
    $settings['transparency'] = max(1, min(100, (int) ($decoded['transparency'] ?? 50)));
    if (isset($decoded['copyright']) && is_string($decoded['copyright'])) {
        $settings['copyright'] = trim($decoded['copyright']);
    }
    if (array_key_exists('super_watermark', $decoded)) {
        $settings['super_watermark'] = filter_var($decoded['super_watermark'], FILTER_VALIDATE_BOOL);
    }
    if (isset($decoded['super_watermark_id']) && is_string($decoded['super_watermark_id'])) {
        $candidate = trim($decoded['super_watermark_id']);
        if (preg_match('/^AS-SW-(?:[A-F0-9]{4}-){7}[A-F0-9]{4}$/', $candidate) === 1) {
            $settings['super_watermark_id'] = $candidate;
        }
    }
    return $settings;
}


function gallery_generate_super_watermark_id(): string
{
    $hex = strtoupper(bin2hex(random_bytes(16)));
    return 'AS-SW-' . implode('-', str_split($hex, 4));
}



function gallery_super_watermark_secret(): ?string
{
    if (is_file(GALLERY_SUPER_WATERMARK_KEY_FILE)) {
        $secret = trim((string) @file_get_contents(GALLERY_SUPER_WATERMARK_KEY_FILE));
        return preg_match('/^[A-Fa-f0-9]{64}$/', $secret) === 1 ? strtolower($secret) : null;
    }

    if (!is_dir(GALLERY_WATERMARK_DIR) && !@mkdir(GALLERY_WATERMARK_DIR, 02775, true) && !is_dir(GALLERY_WATERMARK_DIR)) {
        return null;
    }
    @chmod(GALLERY_WATERMARK_DIR, 02775);

    try {
        $secret = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        return null;
    }

    // Atomic exclusive creation: once a key exists it is never replaced.
    $handle = @fopen(GALLERY_SUPER_WATERMARK_KEY_FILE, 'x');
    if ($handle === false) {
        if (is_file(GALLERY_SUPER_WATERMARK_KEY_FILE)) {
            $existing = trim((string) @file_get_contents(GALLERY_SUPER_WATERMARK_KEY_FILE));
            return preg_match('/^[A-Fa-f0-9]{64}$/', $existing) === 1 ? strtolower($existing) : null;
        }
        return null;
    }

    $locked = @flock($handle, LOCK_EX);
    $written = $locked ? @fwrite($handle, $secret . "
") : false;
    $flushed = $written !== false ? @fflush($handle) : false;
    if ($locked) {
        @flock($handle, LOCK_UN);
    }
    @fclose($handle);

    if ($written === false || !$flushed) {
        @unlink(GALLERY_SUPER_WATERMARK_KEY_FILE);
        return null;
    }

    @chmod(GALLERY_SUPER_WATERMARK_KEY_FILE, 0660);
    return $secret;
}

function gallery_super_watermark_pattern_file(string $superWatermarkId): ?string
{
    if (preg_match('/^AS-SW-(?:[A-F0-9]{4}-){7}[A-F0-9]{4}$/', $superWatermarkId) !== 1) {
        return null;
    }

    $secret = gallery_super_watermark_secret();
    if ($secret === null) {
        return null;
    }

    $width = 64;
    $height = 64;
    $pixelCount = $width * $height;
    $pixels = '';
    $counter = 0;

    while (strlen($pixels) < $pixelCount) {
        $block = hash_hmac('sha256', $superWatermarkId . "\0" . pack('N', $counter), $secret, true);
        $counter++;
        $blockLength = strlen($block);
        for ($i = 0; $i < $blockLength && strlen($pixels) < $pixelCount; $i++) {
            $byte = ord($block[$i]);
            for ($bit = 0; $bit < 8 && strlen($pixels) < $pixelCount; $bit++) {
                // Two close gray levels produce a low-amplitude keyed pattern.
                $pixels .= chr(($byte & (1 << $bit)) !== 0 ? 144 : 112);
            }
        }
    }

    $tempBase = tempnam(sys_get_temp_dir(), 'gallery-super-watermark-');
    if ($tempBase === false) {
        return null;
    }
    @unlink($tempBase);
    $patternPath = $tempBase . '.pgm';
    $pgm = "P5\n{$width} {$height}\n255\n" . $pixels;
    if (@file_put_contents($patternPath, $pgm, LOCK_EX) === false) {
        @unlink($patternPath);
        return null;
    }

    return $patternPath;
}



function gallery_super_watermark_pattern_signs(string $superWatermarkId): ?array
{
    if (preg_match('/^AS-SW-(?:[A-F0-9]{4}-){7}[A-F0-9]{4}$/', $superWatermarkId) !== 1) {
        return null;
    }

    $secret = gallery_super_watermark_secret();
    if ($secret === null) {
        return null;
    }

    $signs = [];
    $counter = 0;
    while (count($signs) < 4096) {
        $block = hash_hmac('sha256', $superWatermarkId . "\0" . pack('N', $counter), $secret, true);
        $counter++;
        $blockLength = strlen($block);
        for ($i = 0; $i < $blockLength && count($signs) < 4096; $i++) {
            $byte = ord($block[$i]);
            for ($bit = 0; $bit < 8 && count($signs) < 4096; $bit++) {
                $signs[] = (($byte & (1 << $bit)) !== 0) ? 1.0 : -1.0;
            }
        }
    }

    return $signs;
}

function gallery_detect_super_watermark(string $imagePath, string $superWatermarkId): ?array
{
    if (!is_file($imagePath) || !is_readable($imagePath)) {
        return null;
    }

    $pattern = gallery_super_watermark_pattern_signs($superWatermarkId);
    if ($pattern === null) {
        return null;
    }

    $convert = gallery_imagemagick_binary();
    if ($convert === null) {
        return null;
    }

    $info = @getimagesize($imagePath);
    if (!is_array($info)) {
        return null;
    }
    $width = (int) ($info[0] ?? 0);
    $height = (int) ($info[1] ?? 0);
    if ($width < 128 || $height < 128) {
        return [
            'detected' => false,
            'confidence' => 0,
            'score' => 0.0,
            'z_score' => 0.0,
            'phase_x' => 0,
            'phase_y' => 0,
            'reason' => 'Image is too small for reliable Super Watermark verification.',
        ];
    }

    $command = escapeshellarg($convert)
        . ' ' . escapeshellarg($imagePath)
        . ' -auto-orient -colorspace Gray -depth 8 gray:- 2>/dev/null';
    $handle = @popen($command, 'r');
    if (!is_resource($handle)) {
        return null;
    }
    $raw = stream_get_contents($handle);
    $status = pclose($handle);
    if ($status !== 0 || !is_string($raw) || strlen($raw) < ($width * $height)) {
        return null;
    }

    $binSum = array_fill(0, 4096, 0.0);
    $binCount = array_fill(0, 4096, 0);
    $offset = 0;
    for ($y = 0; $y < $height; $y++) {
        $rowMod = ($y & 63) * 64;
        for ($x = 0; $x < $width; $x++, $offset++) {
            $idx = $rowMod + ($x & 63);
            $binSum[$idx] += ord($raw[$offset]);
            $binCount[$idx]++;
        }
    }
    unset($raw);

    $folded = array_fill(0, 4096, 0.0);
    $mean = 0.0;
    for ($i = 0; $i < 4096; $i++) {
        $folded[$i] = $binCount[$i] > 0 ? $binSum[$i] / $binCount[$i] : 0.0;
        $mean += $folded[$i];
    }
    $mean /= 4096.0;

    $variance = 0.0;
    for ($i = 0; $i < 4096; $i++) {
        $folded[$i] -= $mean;
        $variance += $folded[$i] * $folded[$i];
    }
    $std = sqrt($variance / 4096.0);
    if ($std < 0.000001) {
        return [
            'detected' => false,
            'confidence' => 0,
            'score' => 0.0,
            'z_score' => 0.0,
            'phase_x' => 0,
            'phase_y' => 0,
            'reason' => 'Image does not contain enough tonal variation for verification.',
        ];
    }
    for ($i = 0; $i < 4096; $i++) {
        $folded[$i] /= $std;
    }

    $scores = [];
    $bestScore = -INF;
    $bestDx = 0;
    $bestDy = 0;
    $scoreSum = 0.0;
    $scoreSqSum = 0.0;

    for ($dy = 0; $dy < 64; $dy++) {
        for ($dx = 0; $dx < 64; $dx++) {
            $sum = 0.0;
            for ($y = 0; $y < 64; $y++) {
                $py = (($y - $dy) & 63) * 64;
                $fy = $y * 64;
                for ($x = 0; $x < 64; $x++) {
                    $pi = $py + (($x - $dx) & 63);
                    $sum += $folded[$fy + $x] * $pattern[$pi];
                }
            }
            $score = $sum / 4096.0;
            $scores[] = $score;
            $scoreSum += $score;
            $scoreSqSum += $score * $score;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestDx = $dx;
                $bestDy = $dy;
            }
        }
    }

    $n = count($scores);
    $scoreMean = $n > 0 ? $scoreSum / $n : 0.0;
    $scoreVariance = $n > 0 ? max(0.0, ($scoreSqSum / $n) - ($scoreMean * $scoreMean)) : 0.0;
    $scoreStd = sqrt($scoreVariance);
    $z = $scoreStd > 0.0000001 ? ($bestScore - $scoreMean) / $scoreStd : 0.0;

    $detected = $z >= 5.0 && $bestScore >= 0.08;
    $confidence = (int) round(max(0.0, min(100.0, (($z - 3.0) / 7.0) * 100.0)));
    if (!$detected) {
        $confidence = min($confidence, 49);
    } else {
        $confidence = max($confidence, 50);
    }

    return [
        'detected' => $detected,
        'confidence' => $confidence,
        'score' => round($bestScore, 6),
        'z_score' => round($z, 3),
        'phase_x' => $bestDx,
        'phase_y' => $bestDy,
        'reason' => $detected
            ? 'Configured Super Watermark signature detected in image pixels.'
            : 'Configured Super Watermark signature was not detected with sufficient confidence.',
    ];
}

function gallery_exiftool_binary(): ?string
{
    foreach (['/usr/bin/exiftool', '/usr/local/bin/exiftool'] as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

function gallery_write_generated_image_metadata(string $path, array $settings): bool
{
    $copyright = trim((string) ($settings['copyright'] ?? ''));
    if ($copyright === '') {
        return true;
    }

    $exiftool = gallery_exiftool_binary();
    if ($exiftool === null) {
        return false;
    }

    $command = escapeshellarg($exiftool)
        . ' -overwrite_original'
        . ' ' . escapeshellarg('-XMP-dc:Rights=' . $copyright)
        . ' ' . escapeshellarg('-EXIF:Copyright=' . $copyright)
        . ' ' . escapeshellarg($path)
        . ' 2>&1';
    $output = [];
    $status = 1;
    exec($command, $output, $status);
    return $status === 0;
}

function gallery_watermark_asset_url(): ?string
{
    $source = gallery_watermark_source_path();
    return $source === null ? null : '/gallery/watermark-asset.php?v=' . rawurlencode((string) filemtime($source));
}

function gallery_watermark_overlay_html(): string
{
    $url = gallery_watermark_asset_url();
    if ($url === null) return '';
    $settings = gallery_watermark_settings();
    $opacity = max(0.0, min(1.0, (100 - (int) $settings['transparency']) / 100));
    $opacityText = rtrim(rtrim(number_format($opacity, 2, '.', ''), '0'), '.');
    return '<span class="gallery-site-watermark is-' . htmlspecialchars((string) $settings['position'], ENT_QUOTES, 'UTF-8') . '" style="--gallery-watermark-size:' . (int) $settings['size'] . '%;--gallery-watermark-opacity:' . $opacityText . '"><img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" alt="" aria-hidden="true" draggable="false"></span>';
}


function gallery_watermark_gravity(string $position): string
{
    return match ($position) {
        'top-left' => 'NorthWest',
        'top-right' => 'NorthEast',
        'bottom-left' => 'SouthWest',
        'bottom-right' => 'SouthEast',
        default => 'Center',
    };
}

function gallery_imagemagick_binary(): ?string
{
    foreach (['/usr/bin/magick', '/usr/bin/convert', '/opt/imagemagick/bin/magick', '/opt/imagemagick/bin/convert'] as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

/**
 * Build a temporary protected copy for browser display or download.
 *
 * ORIGINAL-FILE GUARANTEE:
 * $source is archival read-only input. No watermark, metadata write, forensic
 * pattern, rename, replacement, recompression, chmod, or touch operation is ever
 * performed on $source by this pipeline. All processing targets $tempOutput only.
 */
function gallery_watermarked_temp_image(string $source, string $displayName): ?array
{
    $watermark = gallery_watermark_source_path();
    if ($watermark === null) {
        return null;
    }

    $convert = gallery_imagemagick_binary();
    if ($convert === null) {
        return null;
    }

    $sourceInfo = @getimagesize($source);
    if (!is_array($sourceInfo) || (int) ($sourceInfo[0] ?? 0) <= 0 || (int) ($sourceInfo[1] ?? 0) <= 0) {
        return null;
    }

    $settings = gallery_watermark_settings();
    $sourceWidth = (int) $sourceInfo[0];
    $sourceHeight = (int) $sourceInfo[1];
    $targetWidth = max(1, (int) round($sourceWidth * ((int) $settings['size'] / 100)));
    $opacity = max(0.0, min(1.0, (100 - (int) $settings['transparency']) / 100));
    $gravity = gallery_watermark_gravity((string) $settings['position']);
    $margin = $gravity === 'Center' ? 0 : max(1, (int) round(min($sourceWidth, $sourceHeight) * 0.04));
    $geometry = '+' . $margin . '+' . $margin;

    $extension = strtolower(pathinfo($displayName, PATHINFO_EXTENSION));
    $extension = $extension === 'jpeg' ? 'jpg' : $extension;
    if (!in_array($extension, ['jpg', 'png', 'webp', 'gif'], true)) {
        return null;
    }

    $tempBase = tempnam(sys_get_temp_dir(), 'gallery-watermark-');
    if ($tempBase === false) {
        return null;
    }
    @unlink($tempBase);
    $tempOutput = $tempBase . '.' . $extension;

    // The visible watermark is the required protection step for full-size delivery.
    // Optional forensic watermarking and metadata must never turn a successfully
    // watermarked image into an HTTP 500.
    $visibleCommand = escapeshellarg($convert)
        . ' ' . escapeshellarg($source)
        . ' \\( ' . escapeshellarg($watermark)
        . ' -resize ' . escapeshellarg($targetWidth . 'x>')
        . ' -alpha set -channel A -evaluate multiply ' . escapeshellarg((string) $opacity)
        . ' +channel \\)'
        . ' -gravity ' . escapeshellarg($gravity)
        . ' -geometry ' . escapeshellarg($geometry)
        . ' -composite'
        . ' ' . escapeshellarg($tempOutput)
        . ' 2>&1';

    $output = [];
    $status = 1;
    exec($visibleCommand, $output, $status);
    if ($status !== 0 || !is_file($tempOutput) || (int) @filesize($tempOutput) <= 0) {
        error_log('Gallery visible watermark failed for ' . $source . ': ' . implode(' | ', $output));
        @unlink($tempOutput);
        return null;
    }

    $superEnabled = !empty($settings['super_watermark']) && trim((string) ($settings['super_watermark_id'] ?? '')) !== '';
    if ($superEnabled) {
        $superPattern = gallery_super_watermark_pattern_file((string) $settings['super_watermark_id']);
        if ($superPattern !== null) {
            $superTemp = $tempOutput . '.super.' . $extension;
            $superCommand = escapeshellarg($convert)
                . ' ' . escapeshellarg($tempOutput)
                . ' \\( -size ' . escapeshellarg($sourceWidth . 'x' . $sourceHeight)
                . ' tile:' . escapeshellarg($superPattern)
                . ' -alpha set -channel A -evaluate set 12% +channel \\)'
                . ' -compose overlay -composite'
                . ' ' . escapeshellarg($superTemp)
                . ' 2>&1';
            $superOutput = [];
            $superStatus = 1;
            exec($superCommand, $superOutput, $superStatus);
            @unlink($superPattern);

            if ($superStatus === 0 && is_file($superTemp) && (int) @filesize($superTemp) > 0) {
                @unlink($tempOutput);
                if (!@rename($superTemp, $tempOutput)) {
                    @copy($superTemp, $tempOutput);
                    @unlink($superTemp);
                }
            } else {
                error_log('Gallery Super Watermark skipped for ' . $source . ': ' . implode(' | ', $superOutput));
                @unlink($superTemp);
            }
        } else {
            error_log('Gallery Super Watermark pattern unavailable for ' . $source . '; serving visible watermark only.');
        }
    }

    if (!gallery_write_generated_image_metadata($tempOutput, $settings)) {
        error_log('Gallery copyright metadata could not be written for ' . $source . '; serving watermarked image without metadata update.');
    }

    $mime = match ($extension) {
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        default => 'application/octet-stream',
    };

    return [
        'path' => $tempOutput,
        'mime' => $mime,
        'extension' => $extension,
    ];
}

function gallery_album_photo_from_relative_path(string $relative): ?array
{
    $relative = trim(str_replace('\\', '/', rawurldecode($relative)), '/');
    if ($relative === '' || str_contains($relative, '..')) {
        return null;
    }

    $photo = basename($relative);
    $album = dirname($relative);
    if ($album === '.' || $album === DIRECTORY_SEPARATOR) {
        return null;
    }
    $album = str_replace('\\', '/', $album);
    $normalizedAlbum = gallery_normalize_album_id($album);
    if ($normalizedAlbum === null || $normalizedAlbum === '') {
        return null;
    }

    $source = gallery_safe_image($normalizedAlbum, $photo);
    if ($source === null) {
        return null;
    }

    return ['album' => $normalizedAlbum, 'photo' => $photo, 'source' => $source];
}
