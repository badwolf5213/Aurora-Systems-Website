<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();

function category_cover_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

$user = dc_comments_current_user();
if (!dc_comments_can_open_control_panel($user)) {
    category_cover_json(['ok' => false, 'error' => 'Gallery administrator access required.'], 403);
}

dc_comments_require_csrf();

$action = trim((string) ($_POST['action'] ?? ''));
$album = gallery_normalize_album_id((string) ($_POST['album'] ?? ''));

if ($album === null || $album === '' || gallery_album_path($album) === null) {
    category_cover_json(['ok' => false, 'error' => 'Album not found.'], 404);
}
if ($action === 'remove') {
    if (!gallery_category_cover_remove($album)) {
        category_cover_json(['ok' => false, 'error' => 'Unable to remove the custom category cover.'], 500);
    }
    category_cover_json(['ok' => true, 'custom_cover_url' => '']);
}

if ($action !== 'upload') {
    category_cover_json(['ok' => false, 'error' => 'Unsupported action.'], 400);
}

$file = $_FILES['cover_file'] ?? null;
if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['size'])) {
    category_cover_json(['ok' => false, 'error' => 'Choose an image to upload.'], 400);
}
if ((int) $file['error'] !== UPLOAD_ERR_OK) {
    category_cover_json(['ok' => false, 'error' => 'The cover upload failed.'], 400);
}
if ((int) $file['size'] < 1 || (int) $file['size'] > 10 * 1024 * 1024) {
    category_cover_json(['ok' => false, 'error' => 'Category cover images must be 10 MB or smaller.'], 400);
}

$tmp = (string) $file['tmp_name'];
$image = @getimagesize($tmp);
$mime = is_array($image) ? (string) ($image['mime'] ?? '') : '';
$extensions = [
    'image/png' => 'png',
    'image/jpeg' => 'jpg',
    'image/webp' => 'webp',
    'image/gif' => 'gif',
];
if (!isset($extensions[$mime])) {
    category_cover_json(['ok' => false, 'error' => 'Cover must be a valid PNG, JPEG, WebP, or GIF image.'], 400);
}

if (!is_dir(GALLERY_CATEGORY_COVERS_DIR)
    && !@mkdir(GALLERY_CATEGORY_COVERS_DIR, 02775, true)
    && !is_dir(GALLERY_CATEGORY_COVERS_DIR)) {
    category_cover_json(['ok' => false, 'error' => 'Unable to create the protected category-cover directory.'], 500);
}

$map = gallery_category_cover_map();
$previous = isset($map[$album]) && is_string($map[$album]) ? basename($map[$album]) : '';
$filename = hash('sha256', $album) . '.' . $extensions[$mime];
$destination = GALLERY_CATEGORY_COVERS_DIR . '/' . $filename;
$temporary = GALLERY_CATEGORY_COVERS_DIR . '/upload-' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];

if (!@move_uploaded_file($tmp, $temporary)) {
    category_cover_json(['ok' => false, 'error' => 'Unable to store the uploaded category cover.'], 500);
}
@chmod($temporary, 0660);

if (!@rename($temporary, $destination)) {
    @unlink($temporary);
    category_cover_json(['ok' => false, 'error' => 'Unable to activate the uploaded category cover.'], 500);
}
@chmod($destination, 0660);

$map[$album] = $filename;
if (!gallery_category_cover_save_map($map)) {
    @unlink($destination);
    category_cover_json(['ok' => false, 'error' => 'Unable to save the category cover configuration.'], 500);
}

if ($previous !== '' && $previous !== $filename) {
    @unlink(GALLERY_CATEGORY_COVERS_DIR . '/' . $previous);
}

category_cover_json([
    'ok' => true,
    'custom_cover_url' => gallery_category_cover_url($album),
]);
