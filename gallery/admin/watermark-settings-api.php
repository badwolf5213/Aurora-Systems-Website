<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';
gallery_auth_start_session();
$user = dc_comments_current_user();
if (!dc_comments_can_open_control_panel($user)) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>'Gallery administrator access required.']); exit; }
dc_comments_require_csrf();
umask(0002);
$position = trim((string) ($_POST['position'] ?? ''));
$size = (int) ($_POST['size'] ?? 0);
$transparency = (int) ($_POST['transparency'] ?? 0);
$copyright = trim((string) ($_POST['copyright'] ?? ''));
$superWatermarkRaw = strtolower(trim((string) ($_POST['super_watermark'] ?? 'no')));
if (!in_array($superWatermarkRaw, ['yes', 'no'], true)) {
    http_response_code(422);
    header('Content-Type: application/json');
    echo json_encode(['ok'=>false,'error'=>'Invalid Super Watermark setting.']);
    exit;
}
$superWatermark = $superWatermarkRaw === 'yes';
$currentSettings = gallery_watermark_settings();
$superWatermarkId = (string) ($currentSettings['super_watermark_id'] ?? '');
if ($superWatermark && $superWatermarkId === '') {
    $superWatermarkId = gallery_generate_super_watermark_id();
}
if (mb_strlen($copyright, 'UTF-8') > 500) {
    http_response_code(422);
    header('Content-Type: application/json');
    echo json_encode(['ok'=>false,'error'=>'Copyright metadata must be 500 characters or fewer.']);
    exit;
}
if (!in_array($position,['top-left','top-right','center','bottom-left','bottom-right'],true) || !in_array($size,[25,50,75],true) || $transparency < 1 || $transparency > 100) { http_response_code(422); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>'Invalid watermark settings.']); exit; }
if (!is_dir(GALLERY_WATERMARK_DIR) && !mkdir(GALLERY_WATERMARK_DIR,02775,true) && !is_dir(GALLERY_WATERMARK_DIR)) { http_response_code(500); exit; }
@chmod(GALLERY_WATERMARK_DIR,02775);
$json = json_encode(['position'=>$position,'size'=>$size,'transparency'=>$transparency,'copyright'=>$copyright,'super_watermark'=>$superWatermark,'super_watermark_id'=>$superWatermarkId], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) . "\n";
$tmp = GALLERY_WATERMARK_SETTINGS_FILE . '.tmp-' . bin2hex(random_bytes(4));
if (file_put_contents($tmp,$json,LOCK_EX) === false || !@rename($tmp,GALLERY_WATERMARK_SETTINGS_FILE)) { @unlink($tmp); http_response_code(500); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'error'=>'Unable to save watermark settings.']); exit; }
@chmod(GALLERY_WATERMARK_SETTINGS_FILE,0664);
header('Content-Type: application/json'); echo json_encode(['ok'=>true,'super_watermark_id'=>$superWatermarkId]);
