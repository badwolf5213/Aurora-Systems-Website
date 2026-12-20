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

$pageTitle = 'Gallery Administration';
$allAlbums = gallery_all_albums();
$rootAlbums = gallery_albums();
$photoCount = array_sum(array_map(static fn(array $album): int => (int) ($album['own_count'] ?? 0), $allAlbums));
$galleryBytes = 0;
foreach ($allAlbums as $album) {
    $albumPath = gallery_album_path((string) $album['slug']);
    if ($albumPath === null) continue;
    foreach (gallery_images((string) $album['slug']) as $image) {
        $galleryBytes += (int) (@filesize($albumPath . '/' . $image) ?: 0);
    }
}
$gallerySize = $galleryBytes >= 1048576
    ? number_format($galleryBytes / 1048576, 1) . ' MB'
    : number_format($galleryBytes / 1024, 1) . ' KB';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Aurora gallery administration.">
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
            <div class="gallery-admin-header gallery-admin-dashboard-header">
                <div>
                    <p class="gallery-admin-eyebrow">Aurora Systems</p>
                    <h1>Gallery Control Panel</h1>
                    <p>Welcome, <?= htmlspecialchars((string) $user['display_name'], ENT_QUOTES, 'UTF-8') ?>. Manage the gallery from one place.</p>
                </div>
                <div class="gallery-admin-header-actions">
                    <?php if (!$embedded): ?>
                    <a href="/gallery/">Back to Gallery</a>
                    <?php endif; ?>
                    <a href="/auth/logout.php?return=%2Fgallery%2F"<?= $embedded ? ' target="_top"' : '' ?>>Sign out</a>
                </div>
            </div>

            <div class="gallery-admin-stats" aria-label="Gallery summary">
                <div><strong><?= count($rootAlbums) ?></strong><span>Categories</span></div>
                <div><strong><?= count($allAlbums) ?></strong><span>Total albums</span></div>
                <div><strong><?= $photoCount ?></strong><span>Photos</span></div>
                <div><strong><?= htmlspecialchars($gallerySize, ENT_QUOTES, 'UTF-8') ?></strong><span>Gallery size</span></div>
            </div>

            <div class="gallery-admin-quick-actions">
                <a class="gallery-admin-primary-action" href="/gallery/admin/upload.php<?= $embedded ? '?embed=1' : '' ?>">Upload photos</a>
                <a href="/gallery/admin/albums.php<?= $embedded ? '?embed=1' : '' ?>">Create or organize albums</a>
            </div>

            <div class="gallery-admin-grid">
                <a class="gallery-admin-card" href="/gallery/admin/albums.php<?= $embedded ? '?embed=1' : '' ?>">
                    <span class="gallery-admin-card-number">01</span>
                    <h2>Album Management</h2>
                    <p>Create categories and nested albums, rename them, and reorganize the hierarchy without reuploading photos.</p>
                    <span class="gallery-admin-card-link">Manage albums</span>
                </a>

                <a class="gallery-admin-card" href="/gallery/admin/upload.php<?= $embedded ? '?embed=1' : '' ?>">
                    <span class="gallery-admin-card-number">02</span>
                    <h2>Upload Manager</h2>
                    <p>Upload individual photos or complete folder trees, then add captions and select album covers.</p>
                    <span class="gallery-admin-card-link">Upload photos</span>
                </a>

                <a class="gallery-admin-card" href="/gallery/admin/image-tools.php<?= $embedded ? '?embed=1' : '' ?>">
                    <span class="gallery-admin-card-number">03</span>
                    <h2>Image Tools</h2>
                    <p>Resize, rotate, optimize, inspect metadata, and restore gallery photos using local server tools.</p>
                    <span class="gallery-admin-card-link">Open image tools</span>
                </a>

                <a class="gallery-admin-card" href="/gallery/admin/thumbnailer.php<?= $embedded ? '?embed=1' : '' ?>">
                    <span class="gallery-admin-card-number">04</span>
                    <h2>Thumbnailer</h2>
                    <p>Scan, create, update, and refresh cached WebP thumbnails for faster gallery browsing.</p>
                    <span class="gallery-admin-card-link">Manage thumbnails</span>
                </a>

                <a class="gallery-admin-card" href="/gallery/admin/trash.php<?= $embedded ? '?embed=1' : '' ?>">
                    <span class="gallery-admin-card-number">05</span>
                    <h2>Gallery Trash</h2>
                    <p>Review photos removed from albums and restore them to their original album and directory.</p>
                    <span class="gallery-admin-card-link">Open gallery trash</span>
                </a>

                <a class="gallery-admin-card" href="/gallery/admin/watermark.php<?= $embedded ? '?embed=1' : '' ?>">
                    <span class="gallery-admin-card-number">06</span>
                    <h2>Watermark Manager</h2>
                    <p>Configure visible watermarking, copyright metadata, and the forensic Super Watermark for generated copies.</p>
                    <span class="gallery-admin-card-link">Manage watermarks</span>
                </a>

                <a class="gallery-admin-card" href="/gallery/admin/comments.php<?= $embedded ? '?embed=1' : '' ?>">
                    <span class="gallery-admin-card-number">07</span>
                    <h2>Comments</h2>
                    <p>Review gallery comments, votes, reactions, and moderation status.</p>
                    <span class="gallery-admin-card-link">Moderate comments</span>
                </a>

                <a class="gallery-admin-card" href="/gallery/admin/users.php<?= $embedded ? '?embed=1' : '' ?>">
                    <span class="gallery-admin-card-number">08</span>
                    <h2>User Administration</h2>
                    <p>Manage Aurora accounts, roles, blocking, and account status.</p>
                    <span class="gallery-admin-card-link">Manage users</span>
                </a>
            </div>
        </div>
    </section>
</main>

<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
</body>
</html>
