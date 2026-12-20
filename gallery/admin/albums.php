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

$pageTitle = 'Gallery Album Management';
$csrf = (string) ($_SESSION['csrf'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Aurora gallery album administration.">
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
                    <h1>Album Management</h1>
                    <p>Create, edit, sort, and reorganize albums without reuploading photos.</p>
                </div>
                <div class="gallery-admin-header-actions">
                    <a href="/gallery/admin/<?= $embedded ? '?embed=1' : '' ?>">Admin Home</a>
                    <a href="/gallery/">Gallery</a>
                </div>
            </div>

            <div id="gallery-album-manager"
                 class="gallery-album-manager"
                 data-api="/gallery/admin/album-api.php"
                 data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <section class="gallery-admin-panel gallery-album-create-panel">
                    <h2>Create Album</h2>
                    <div class="gallery-album-create-grid">
                        <label>Album name
                            <input id="gallery-album-create-title" type="text" maxlength="120" autocomplete="off" placeholder="Example: 3D Prints">
                        </label>
                        <label>Parent album
                            <select id="gallery-album-create-parent">
                                <option value="">Gallery root</option>
                            </select>
                        </label>
                    </div>
                    <label>Album description
                        <textarea id="gallery-album-create-description" rows="4" maxlength="4000" placeholder="Optional album description..."></textarea>
                    </label>
                    <div class="gallery-admin-actions">
                        <button id="gallery-album-create" class="comment-submit-button" type="button">Create Album</button>
                    </div>
                    <p id="gallery-album-create-status" class="comments-status" aria-live="polite"></p>
                </section>

                <section class="gallery-admin-panel">
                    <div class="gallery-album-manager-heading">
                        <div>
                            <h2>Album Structure</h2>
                            <p>Drag album cards to sort them within the same parent. Use Edit Album to change a name, parent album, or description; photos, metadata, subalbums, comments, and reactions move with it.</p>
                        </div>
                        <button id="gallery-album-refresh" class="comments-text-action" type="button">Refresh</button>
                    </div>
                    <div id="gallery-album-tree" class="gallery-album-tree" aria-live="polite"></div>
                    <p id="gallery-album-status" class="comments-status" aria-live="polite"></p>
                </section>
            </div>
        </div>
    </section>
</main>
<?php $albumsJsVersion = @filemtime(__DIR__ . '/albums.js') ?: time(); ?>
<script src="/gallery/admin/albums.js?v=<?= rawurlencode((string) $albumsJsVersion) ?>"></script>
<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
</body>
</html>
