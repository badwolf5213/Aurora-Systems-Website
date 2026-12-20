<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';
require_once dirname(__DIR__) . '/gallery-lib.php';

gallery_auth_start_session();
$embedded = (string) ($_GET['embed'] ?? '') === '1';
$user = dc_comments_current_user();
if (!dc_comments_can_open_control_panel($user)) {
    header('Location: /gallery/admin/login.php' . ($embedded ? '?embed=1' : ''));
    exit;
}

$pageTitle = 'Gallery Watermark Manager';
$watermarkSettings = gallery_watermark_settings();
$watermarkCsrf = (string) ($_SESSION['csrf'] ?? '');
$uploadMessage = '';
$uploadError = '';
$watermarkDir = dirname(__DIR__) . '/data/watermark';
$currentWatermark = '';
$previewFilename = 'watermark-preview.png';
$previewPath = $watermarkDir . '/' . $previewFilename;

function gallery_watermark_build_preview(string $source, string $destination): bool
{
    $convert = gallery_imagemagick_binary();
    if ($convert === null || !is_file($source)) {
        return false;
    }

    $tmp = $destination . '.tmp-' . bin2hex(random_bytes(4)) . '.png';
    $command = escapeshellarg($convert)
        . ' ' . escapeshellarg($source)
        . ' -auto-orient -thumbnail ' . escapeshellarg('320x190>')
        . ' ' . escapeshellarg($tmp)
        . ' 2>&1';

    $output = [];
    $status = 1;
    exec($command, $output, $status);
    if ($status !== 0 || !is_file($tmp)) {
        @unlink($tmp);
        return false;
    }

    @chmod($tmp, 0664);
    if (!@rename($tmp, $destination)) {
        @unlink($tmp);
        return false;
    }

    @chmod($destination, 0664);
    return true;
}

$currentWatermarkPath = gallery_watermark_source_path();
if ($currentWatermarkPath !== null) {
    $currentWatermark = basename($currentWatermarkPath);
    if (!is_file($previewPath) || filemtime($previewPath) < filemtime($currentWatermarkPath)) {
        gallery_watermark_build_preview($currentWatermarkPath, $previewPath);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string) ($_POST['csrf'] ?? '');
    if ($postedCsrf === '' || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $postedCsrf)) {
        $uploadError = 'Invalid request token. Reload the page and try again.';
    }

    $upload = $_FILES['watermark_file'] ?? null;

    if ($uploadError !== '') {
        // CSRF validation failed.
    } elseif (!is_array($upload) || !isset($upload['error'], $upload['tmp_name'], $upload['size'])) {
        $uploadError = 'Choose a watermark image to upload.';
    } elseif ((int) $upload['error'] !== UPLOAD_ERR_OK) {
        $uploadError = 'The watermark upload failed.';
    } elseif ((int) $upload['size'] <= 0 || (int) $upload['size'] > 10 * 1024 * 1024) {
        $uploadError = 'The watermark image must be between 1 byte and 10 MB.';
    } else {
        $tmpName = (string) $upload['tmp_name'];
        $imageInfo = @getimagesize($tmpName);
        $mime = is_array($imageInfo) ? (string) ($imageInfo['mime'] ?? '') : '';
        $extensions = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        if (!isset($extensions[$mime])) {
            $uploadError = 'Watermark files must be PNG, JPEG, WebP, or GIF images.';
        } else {
            if (!is_dir($watermarkDir) && !mkdir($watermarkDir, 02775, true) && !is_dir($watermarkDir)) {
                $uploadError = 'Unable to create the watermark storage directory.';
            } else {
                @chmod($watermarkDir, 02775);
                $extension = $extensions[$mime];
                $destination = $watermarkDir . '/watermark.' . $extension;

                foreach (glob($watermarkDir . '/watermark.*') ?: [] as $oldWatermark) {
                    if ($oldWatermark !== $destination && is_file($oldWatermark)) {
                        @unlink($oldWatermark);
                    }
                }

                if (!move_uploaded_file($tmpName, $destination)) {
                    $uploadError = 'Unable to save the watermark image.';
                } else {
                    @chmod($destination, 0664);
                    $currentWatermark = basename($destination);
                    if (!gallery_watermark_build_preview($destination, $previewPath)) {
                        $uploadError = 'Watermark uploaded, but the preview could not be generated with ImageMagick.';
                    } else {
                        $uploadMessage = 'Watermark image uploaded successfully.';
                    }
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Aurora Gallery watermark administration.">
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
                    <h1>Watermark Manager</h1>
                    <p>Choose the watermark image that will be used by the Gallery watermarking tools.</p>
                </div>
                <div class="gallery-admin-header-actions">
                    <a href="/gallery/admin/index.php<?= $embedded ? '?embed=1' : '' ?>">Admin Home</a>
                    <?php if (!$embedded): ?>
                    <a href="/gallery/">Gallery</a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="gallery-admin-panel">
                <h2>Watermark File</h2>
                <p>Select a PNG, JPEG, WebP, or GIF watermark image. Maximum file size: 10 MB.</p>

                <?php if ($uploadMessage !== ''): ?>
                    <p><strong><?= htmlspecialchars($uploadMessage, ENT_QUOTES, 'UTF-8') ?></strong></p>
                <?php endif; ?>

                <?php if ($uploadError !== ''): ?>
                    <p><strong><?= htmlspecialchars($uploadError, ENT_QUOTES, 'UTF-8') ?></strong></p>
                <?php endif; ?>

                <form method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($watermarkCsrf, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="gallery-upload-fields">
                        <label for="watermark-file">Watermark image</label>
                        <input
                            id="watermark-file"
                            name="watermark_file"
                            type="file"
                            accept="image/png,image/jpeg,image/webp,image/gif"
                            required
                        >
                    </div>

                    <?php if ($currentWatermark !== ''): ?>
                        <?php
                        $watermarkPath = $watermarkDir . '/' . $currentWatermark;
                        $previewReady = is_file($previewPath);
                        $watermarkVersion = $previewReady ? (string) filemtime($previewPath) : '';
                        ?>
                        <div class="gallery-watermark-preview">
                            <div class="gallery-watermark-preview-frame">
                                <?php if ($previewReady): ?>
                                <img
                                    src="/gallery/admin/watermark-preview.php<?= $watermarkVersion !== '' ? '?v=' . rawurlencode($watermarkVersion) : '' ?>"
                                    alt="Current watermark preview"
                                >
                                <?php else: ?>
                                <span>Preview unavailable</span>
                                <?php endif; ?>
                            </div>
                            <p>Current watermark file: <strong><?= htmlspecialchars($currentWatermark, ENT_QUOTES, 'UTF-8') ?></strong></p>
                        </div>
                    <?php endif; ?>

                    <div class="gallery-upload-actions">
                        <button type="submit">Upload Watermark</button>
                    </div>
                </form>
            </div>

            <div class="gallery-admin-panel gallery-watermark-placement-panel">
                <h2>Watermark Placement</h2>
                <p>Choose where the watermark should appear on an image.</p>

                <div class="gallery-watermark-placement-layout">
                    <div class="gallery-watermark-sample-wrap" id="watermark-live-preview">
                        <img
                            class="gallery-watermark-sample-image"
                            src="/gallery/admin/watermark-sample.svg"
                            alt="Sample image for choosing watermark placement"
                        >
                        <?php if ($currentWatermark !== '' && is_file($previewPath)): ?>
                        <img
                            id="watermark-live-overlay"
                            class="gallery-watermark-live-overlay is-<?= htmlspecialchars((string) $watermarkSettings['position'], ENT_QUOTES, 'UTF-8') ?> is-size-<?= (int) $watermarkSettings['size'] ?>"
                            src="/gallery/admin/watermark-preview.php<?= $watermarkVersion !== '' ? '?v=' . rawurlencode($watermarkVersion) : '' ?>"
                            alt="Live watermark placement preview"
                            draggable="false"
                        >
                        <?php endif; ?>
                    </div>

                    <div class="gallery-watermark-option-groups">
                        <fieldset class="gallery-watermark-position-options">
                            <legend>Placement</legend>
                            <label><input type="radio" name="watermark_position" value="top-left"<?= $watermarkSettings['position'] === 'top-left' ? ' checked' : '' ?>> Top left</label>
                            <label><input type="radio" name="watermark_position" value="top-right"<?= $watermarkSettings['position'] === 'top-right' ? ' checked' : '' ?>> Top right</label>
                            <label><input type="radio" name="watermark_position" value="center"<?= $watermarkSettings['position'] === 'center' ? ' checked' : '' ?>> Center</label>
                            <label><input type="radio" name="watermark_position" value="bottom-left"<?= $watermarkSettings['position'] === 'bottom-left' ? ' checked' : '' ?>> Bottom left</label>
                            <label><input type="radio" name="watermark_position" value="bottom-right"<?= $watermarkSettings['position'] === 'bottom-right' ? ' checked' : '' ?>> Bottom right</label>
                        </fieldset>

                        <div class="gallery-watermark-size-stack">
                            <fieldset class="gallery-watermark-size-options">
                                <legend>Size</legend>
                                <label><input type="radio" name="watermark_size" value="25"<?= (int) $watermarkSettings['size'] === 25 ? ' checked' : '' ?>> Small <span>(25%)</span></label>
                                <label><input type="radio" name="watermark_size" value="50"<?= (int) $watermarkSettings['size'] === 50 ? ' checked' : '' ?>> Medium <span>(50%)</span></label>
                                <label><input type="radio" name="watermark_size" value="75"<?= (int) $watermarkSettings['size'] === 75 ? ' checked' : '' ?>> Large <span>(75%)</span></label>
                            </fieldset>

                            <fieldset class="gallery-watermark-transparency-options">
                                <legend>Transparency</legend>
                                <div class="gallery-watermark-transparency-control">
                                    <input
                                        id="watermark-transparency"
                                        type="range"
                                        name="watermark_transparency"
                                        min="1"
                                        max="100"
                                        value="<?= (int) $watermarkSettings['transparency'] ?>"
                                        step="1"
                                    >
                                    <output for="watermark-transparency"><?= (int) $watermarkSettings['transparency'] ?>%</output>
                                </div>
                                <div class="gallery-watermark-transparency-scale" aria-hidden="true">
                                    <span>1%</span>
                                    <span>100%</span>
                                </div>
                            </fieldset>
                        </div>
                    </div>
                </div>
                <p id="watermark-settings-status" class="gallery-watermark-settings-status" aria-live="polite"></p>
                <div id="watermark-settings-config" data-api="/gallery/admin/watermark-settings-api.php" data-csrf="<?= htmlspecialchars($watermarkCsrf, ENT_QUOTES, 'UTF-8') ?>"></div>
            </div>

            <div class="gallery-admin-panel gallery-watermark-metadata-panel">
                <h2>Watermark Metadata</h2>
                <p>Set metadata values that can be applied when watermarked image files are generated.</p>
                <div class="gallery-upload-fields">
                    <label for="watermark-copyright">Copyright</label>
                    <input
                        id="watermark-copyright"
                        name="watermark_copyright"
                        type="text"
                        maxlength="500"
                        value="<?= htmlspecialchars((string) $watermarkSettings['copyright'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="e.g. © 2026 Aurora-Systems.tech"
                        autocomplete="off"
                    >
                    <p class="gallery-admin-help">Copyright metadata only. This field does not alter the visible watermark image.</p>
                </div>

                <fieldset class="gallery-watermark-super-options">
                    <legend>Apply Super Watermark</legend>
                    <label>
                        <input type="radio" name="watermark_super" value="yes"<?= !empty($watermarkSettings['super_watermark']) ? ' checked' : '' ?>>
                        Yes
                    </label>
                    <label>
                        <input type="radio" name="watermark_super" value="no"<?= empty($watermarkSettings['super_watermark']) ? ' checked' : '' ?>>
                        No
                    </label>
                </fieldset>
                <p id="super-watermark-id-row" class="gallery-admin-help"<?= empty($watermarkSettings['super_watermark']) || (string) $watermarkSettings['super_watermark_id'] === '' ? ' hidden' : '' ?>>
                    Super Watermark ID: <strong id="super-watermark-id"><?= htmlspecialchars((string) $watermarkSettings['super_watermark_id'], ENT_QUOTES, 'UTF-8') ?></strong>
                </p>
            </div>

            <div class="gallery-admin-panel gallery-super-watermark-verifier">
                <h2>Super Watermark Verification</h2>
                <p>Upload an image to test it against this Gallery's configured Super Watermark signature.</p>
                <form id="super-watermark-verify-form" enctype="multipart/form-data">
                    <div class="gallery-upload-fields">
                        <label for="super-watermark-verify-image">Image to verify</label>
                        <input id="super-watermark-verify-image" name="verify_image" type="file" accept="image/jpeg,image/png,image/webp,image/gif" required>
                    </div>
                    <div class="gallery-admin-actions">
                        <button type="submit" class="gallery-admin-button">Verify Super Watermark</button>
                    </div>
                </form>
                <div id="super-watermark-verify-result" class="gallery-super-watermark-result" hidden aria-live="polite"></div>
            </div>
        </div>
    </section>
</main>

<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
<script>
(() => {
    const overlay = document.getElementById('watermark-live-overlay');
    const positionInputs = document.querySelectorAll('input[name="watermark_position"]');
    const sizeInputs = document.querySelectorAll('input[name="watermark_size"]');
    const transparency = document.getElementById('watermark-transparency');
    const transparencyOutput = transparency ? transparency.nextElementSibling : null;
    const settingsConfig = document.getElementById('watermark-settings-config');
    const settingsStatus = document.getElementById('watermark-settings-status');
    const copyrightInput = document.getElementById('watermark-copyright');
    const superWatermarkInputs = document.querySelectorAll('input[name="watermark_super"]');
    const superWatermarkIdRow = document.getElementById('super-watermark-id-row');
    const superWatermarkId = document.getElementById('super-watermark-id');
    let saveTimer = null;

    async function saveWatermarkSettings() {
        if (!settingsConfig) return;
        const position = document.querySelector('input[name="watermark_position"]:checked')?.value || 'center';
        const size = document.querySelector('input[name="watermark_size"]:checked')?.value || '50';
        const transparencyValue = transparency?.value || '50';
        const copyright = copyrightInput?.value || '';
        const superWatermark = document.querySelector('input[name="watermark_super"]:checked')?.value || 'no';
        const body = new URLSearchParams({ position, size, transparency: transparencyValue, copyright, super_watermark: superWatermark });
        try {
            const response = await fetch(settingsConfig.dataset.api, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-Token': settingsConfig.dataset.csrf || '',
                },
                body,
            });
            const data = await response.json().catch(() => ({ ok: false, error: 'Invalid server response.' }));
            if (!response.ok || !data.ok) throw new Error(data.error || `Request failed (${response.status}).`);
            if (superWatermarkId && typeof data.super_watermark_id === 'string') {
                superWatermarkId.textContent = data.super_watermark_id;
            }
            if (superWatermarkIdRow) {
                const enabled = superWatermark === 'yes';
                superWatermarkIdRow.hidden = !enabled || !data.super_watermark_id;
            }
            if (settingsStatus) settingsStatus.textContent = 'Watermark settings saved.';
        } catch (error) {
            if (settingsStatus) settingsStatus.textContent = error instanceof Error ? error.message : 'Unable to save watermark settings.';
        }
    }

    function queueWatermarkSettingsSave() {
        window.clearTimeout(saveTimer);
        saveTimer = window.setTimeout(saveWatermarkSettings, 200);
    }


    function updateWatermarkPreview() {
        if (!overlay) {
            return;
        }

        const position = document.querySelector('input[name="watermark_position"]:checked')?.value || 'center';
        const size = document.querySelector('input[name="watermark_size"]:checked')?.value || '50';
        const transparencyValue = Number(transparency?.value || 50);

        overlay.className = `gallery-watermark-live-overlay is-${position} is-size-${size}`;
        overlay.style.opacity = String(Math.max(0, Math.min(1, (100 - transparencyValue) / 100)));

        if (transparencyOutput) {
            transparencyOutput.value = `${transparencyValue}%`;
            transparencyOutput.textContent = `${transparencyValue}%`;
        }
    }

    positionInputs.forEach((input) => input.addEventListener('change', () => { updateWatermarkPreview(); queueWatermarkSettingsSave(); }));
    sizeInputs.forEach((input) => input.addEventListener('change', () => { updateWatermarkPreview(); queueWatermarkSettingsSave(); }));
    transparency?.addEventListener('input', () => { updateWatermarkPreview(); queueWatermarkSettingsSave(); });
    copyrightInput?.addEventListener('input', queueWatermarkSettingsSave);
    superWatermarkInputs.forEach((input) => input.addEventListener('change', () => {
        if (superWatermarkIdRow && input.checked && input.value === 'no') {
            superWatermarkIdRow.hidden = true;
        }
        queueWatermarkSettingsSave();
    }));

    const verifyForm = document.getElementById('super-watermark-verify-form');
    const verifyResult = document.getElementById('super-watermark-verify-result');
    verifyForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!verifyResult || !settingsConfig) return;
        const fileInput = document.getElementById('super-watermark-verify-image');
        if (!(fileInput instanceof HTMLInputElement) || !fileInput.files || fileInput.files.length === 0) {
            verifyResult.hidden = false;
            verifyResult.className = 'gallery-super-watermark-result is-failed';
            verifyResult.textContent = 'Choose an image to verify.';
            return;
        }

        const formData = new FormData();
        formData.append('verify_image', fileInput.files[0]);
        verifyResult.hidden = false;
        verifyResult.className = 'gallery-super-watermark-result';
        verifyResult.textContent = 'Analyzing image pixels for the Super Watermark signature...';

        try {
            const response = await fetch('/gallery/admin/super-watermark-verify.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': settingsConfig.dataset.csrf || '' },
                body: formData,
            });
            const data = await response.json().catch(() => ({ ok: false, error: 'Invalid server response.' }));
            if (!response.ok || !data.ok) throw new Error(data.error || `Request failed (${response.status}).`);

            verifyResult.className = `gallery-super-watermark-result ${data.detected ? 'is-detected' : 'is-failed'}`;
            if (data.detected) {
                verifyResult.innerHTML = `<strong>SUPER WATERMARK DETECTED</strong><br>`
                    + `ID: <code>${escapeHtml(data.super_watermark_id || data.configured_id || '')}</code><br>`
                    + `Confidence: <strong>${Number(data.confidence || 0)}%</strong><br>`
                    + `Correlation Z-score: ${Number(data.z_score || 0).toFixed(3)}`;
            } else {
                verifyResult.innerHTML = `<strong>SUPER WATERMARK NOT DETECTED</strong><br>`
                    + `Confidence: <strong>${Number(data.confidence || 0)}%</strong><br>`
                    + `${escapeHtml(data.message || '')}`;
            }
        } catch (error) {
            verifyResult.className = 'gallery-super-watermark-result is-failed';
            verifyResult.textContent = error instanceof Error ? error.message : 'Unable to verify image.';
        }
    });

    function escapeHtml(value) {
        return String(value)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }

    updateWatermarkPreview();
})();
</script>
</body>
</html>
