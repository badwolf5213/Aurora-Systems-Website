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

$pageTitle = 'Gallery Thumbnailer';
$csrf = (string) ($_SESSION['csrf'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Generate and refresh Aurora Gallery thumbnails.">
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
                    <h1>Gallery Thumbnailer</h1>
                    <p>Create missing or stale thumbnails, or rebuild the complete thumbnail cache from full-size source images.</p>
                </div>
                <div class="gallery-admin-header-actions">
                    <a href="/gallery/admin/<?= $embedded ? '?embed=1' : '' ?>">Admin Home</a>
                    <a href="/gallery/">Gallery</a>
                </div>
            </div>

            <div id="gallery-thumbnailer"
                 data-api="/gallery/admin/thumbnailer-api.php"
                 data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <section class="gallery-admin-panel">
                    <h2>Thumbnail Inventory</h2>
                    <p class="comments-status">Gallery album pages use cached WebP thumbnails. Full-size images remain separate and are watermarked only when viewed or downloaded.</p>
                    <div class="gallery-admin-actions">
                        <button id="thumbnailer-scan" class="gallery-admin-button" type="button">Scan Thumbnails</button>
                        <button id="thumbnailer-needed" class="gallery-admin-button" type="button" disabled>Create / Update Needed</button>
                        <button id="thumbnailer-refresh" class="gallery-admin-button" type="button" disabled>Refresh All</button>
                    </div>
                    <p id="thumbnailer-summary" class="comments-status" aria-live="polite">Ready to scan Gallery thumbnails.</p>
                </section>

                <section class="gallery-admin-panel">
                    <h2>Progress</h2>
                    <progress id="thumbnailer-progress" class="gallery-thumbnailer-progress" max="1" value="0"></progress>
                    <p id="thumbnailer-current" class="comments-status" aria-live="polite">No thumbnail job running.</p>
                    <pre id="thumbnailer-log" class="gallery-thumbnailer-log" aria-live="polite"></pre>
                </section>
            </div>
        </div>
    </section>
</main>
<?php $jsVersion = @filemtime(__DIR__ . '/thumbnailer.js') ?: time(); ?>
<script src="/gallery/admin/thumbnailer.js?v=<?= rawurlencode((string) $jsVersion) ?>"></script>
<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
</body>
</html>
