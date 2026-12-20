<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();
$user = dc_comments_current_user();
header('Content-Type: application/json; charset=utf-8');

if (!dc_comments_can_open_control_panel($user)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Gallery administrator access required.']);
    exit;
}

dc_comments_require_csrf();

$settings = gallery_watermark_settings();
$superId = trim((string) ($settings['super_watermark_id'] ?? ''));
if ($superId === '') {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'No Super Watermark ID is configured.']);
    exit;
}

$upload = $_FILES['verify_image'] ?? null;
if (!is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Choose an image to verify.']);
    exit;
}

$size = (int) ($upload['size'] ?? 0);
if ($size < 1 || $size > 25 * 1024 * 1024) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Verification image must be between 1 byte and 25 MB.']);
    exit;
}

$tmp = (string) ($upload['tmp_name'] ?? '');
if ($tmp === '' || !is_uploaded_file($tmp)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Uploaded verification image is not valid.']);
    exit;
}

$info = @getimagesize($tmp);
$mime = is_array($info) ? strtolower((string) ($info['mime'] ?? '')) : '';
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Verification supports JPEG, PNG, WebP, and GIF images.']);
    exit;
}

$result = gallery_detect_super_watermark($tmp, $superId);
if ($result === null) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to analyze the image for the Super Watermark.']);
    exit;
}

echo json_encode([
    'ok' => true,
    'detected' => (bool) $result['detected'],
    'super_watermark_id' => (bool) $result['detected'] ? $superId : '',
    'configured_id' => $superId,
    'confidence' => (int) $result['confidence'],
    'score' => (float) $result['score'],
    'z_score' => (float) $result['z_score'],
    'phase_x' => (int) $result['phase_x'],
    'phase_y' => (int) $result['phase_y'],
    'message' => (string) $result['reason'],
], JSON_UNESCAPED_SLASHES);
