<?php
declare(strict_types=1);

require_once __DIR__ . '/gallery-lib.php';
require_once __DIR__ . '/gallery-admin-state.php';

$album = isset($_GET['album']) && is_string($_GET['album']) ? $_GET['album'] : '';
$albumPath = gallery_album_path($album);

if ($albumPath === null) {
    http_response_code(404);
    $pageTitle = 'Album not found';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta name="description" content="Aurora photo gallery.">
        <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
        <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
    <link rel="stylesheet" href="/gallery/admin/admin.css">
    </head>
    <body>
    <?php require_once dirname(__DIR__) . '/header.php'; ?>
    <main class="site-main">
        <section class="section">
            <div class="container narrow center-text">
                <h1>Album not found</h1>
                <p><a href="/gallery/">Return to the gallery.</a></p>
            </div>
        </section>
    </main>
    <?php require_once dirname(__DIR__) . '/footer.php'; ?>
    <script src="/admin-modal.js" defer></script>
</body>
    </html>
    <?php
    exit;
}

$metadata = gallery_album_metadata($album);
$images = gallery_images($album);
$subalbums = gallery_album_children($album);
$pageTitle = $metadata['title'] . ' | Gallery';
$albumUrl = 'https://www.aurora-systems.tech/gallery/album.php?album=' . rawurlencode($album);
$albumDescription = $metadata['description'] !== '' ? trim(strip_tags($metadata['description'])) : ('View the ' . $metadata['title'] . ' album in the Aurora Gallery.');
$albumCoverUrl = '';
foreach ($subalbums as $subalbum) {
    if (($subalbum['cover'] ?? '') !== '') {
        $albumCoverUrl = 'https://www.aurora-systems.tech' . gallery_image_url((string) $subalbum['cover_album'], (string) $subalbum['cover']);
        break;
    }
}
if ($albumCoverUrl === '' && $images !== []) {
    $albumCoverUrl = 'https://www.aurora-systems.tech' . gallery_image_url($album, $images[0]);
}
$albumShareUrl = 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($albumUrl);
$galleryAdminUser = gallery_admin_user();
$galleryAdminCsrf = $galleryAdminUser !== null ? (string) ($_SESSION['csrf'] ?? '') : '';
$breadcrumbItems = gallery_album_breadcrumb_items($album);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= htmlspecialchars($albumDescription, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="canonical" href="<?= htmlspecialchars($albumUrl, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Aurora">
    <meta property="og:title" content="<?= htmlspecialchars($metadata['title'] . ' | Aurora Gallery', ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:description" content="<?= htmlspecialchars($albumDescription, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:url" content="<?= htmlspecialchars($albumUrl, ENT_QUOTES, 'UTF-8') ?>">
    <?php if ($albumCoverUrl !== ''): ?>
    <meta property="og:image" content="<?= htmlspecialchars($albumCoverUrl, ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="icon" href="/images/favicon.ico">
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
    <link rel="stylesheet" href="/gallery/admin/admin.css">
    <?php if ($galleryAdminUser !== null): ?>
    <link rel="stylesheet" href="/gallery/gallery-photo-sort.css">
    <?php endif; ?>
</head>
<body>

<?php require_once dirname(__DIR__) . '/header.php'; ?>


<main class="site-main">
    <section class="section gallery-section">
        <div class="container">
    <div class="gallery-page-utility-row">
        <span class="gallery-page-utility-spacer" aria-hidden="true"></span>
        <nav class="gallery-breadcrumb" aria-label="Breadcrumb">
            <?php foreach ($breadcrumbItems as $index => $item): ?>
                <?php if ($index > 0): ?>
                    <span aria-hidden="true">/</span>
                <?php endif; ?>
                <?php if ($index === count($breadcrumbItems) - 1): ?>
                    <span><?= htmlspecialchars((string) $item['title'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php else: ?>
                    <a href="<?= htmlspecialchars((string) $item['url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $item['title'], ENT_QUOTES, 'UTF-8') ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
        <div class="gallery-page-admin-link">
            <?php gallery_render_admin_link(); ?>
        </div>
    </div>

    <header class="gallery-heading gallery-heading-compact">
        <?php gallery_render_album_title_heading($album, (string) $metadata['title']); ?>
        <p class="gallery-count"><?= count($images) ?> photo<?= count($images) === 1 ? '' : 's' ?></p>
    </header>

    <div class="gallery-share-actions">
        <a class="site-button gallery-facebook-share"
           href="<?= htmlspecialchars($albumShareUrl, ENT_QUOTES, 'UTF-8') ?>"
           target="_blank"
           rel="noopener noreferrer">
            <img src="/images/icons8-facebook-128.png" alt="" aria-hidden="true">
            Share Album on Facebook
        </a>
    </div>

    <div class="gallery-album-layout">
        <aside class="gallery-album-sidebar" aria-label="Album information and navigation">
            <?php if ($metadata['description'] !== '' || $galleryAdminUser !== null): ?>
                <section class="gallery-album-description" aria-labelledby="gallery-album-description-title">
                    <div class="gallery-description-heading">
                        <h2 id="gallery-album-description-title">About this album</h2>
                        <?php if ($galleryAdminUser !== null): ?>
                            <button type="button" class="gallery-description-edit-button" data-gallery-edit-open="album">Edit</button>
                        <?php endif; ?>
                    </div>
                    <p data-gallery-description-display="album"<?= $metadata['description'] === '' ? ' class="gallery-description-empty"' : '' ?>><?= $metadata['description'] !== '' ? nl2br(htmlspecialchars($metadata['description'], ENT_QUOTES, 'UTF-8')) : 'No album description has been added yet.' ?></p>
                    <?php if ($galleryAdminUser !== null): ?>
                        <form class="gallery-description-edit-form" data-gallery-edit-form="album" hidden>
                            <label for="gallery-album-description-edit">Album description</label>
                            <textarea id="gallery-album-description-edit" rows="8" maxlength="4000"><?= htmlspecialchars($metadata['description'], ENT_QUOTES, 'UTF-8') ?></textarea>
                            <div class="gallery-description-edit-actions">
                                <button type="submit" class="comment-submit-button">Save</button>
                                <button type="button" class="gallery-description-edit-cancel" data-gallery-edit-cancel="album">Cancel</button>
                            </div>
                            <p class="gallery-description-edit-status" data-gallery-edit-status="album" aria-live="polite"></p>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php gallery_render_album_tree_menu($album); ?>
        </aside>

        <div class="gallery-album-content">
            <?php if ($subalbums !== []): ?>
                <section class="gallery-subalbum-section" aria-label="Albums">
                    <div class="gallery-album-grid gallery-subalbum-grid">
                        <?php foreach ($subalbums as $subalbum): ?>
                            <article class="gallery-album-card">
                                <a href="/gallery/album.php?album=<?= rawurlencode($subalbum['slug']) ?>" class="gallery-album-link">
                                    <?php if (($subalbum['custom_cover_url'] ?? '') !== ''): ?>
                                        <img class="gallery-album-cover"
                                             src="<?= htmlspecialchars((string) $subalbum['custom_cover_url'], ENT_QUOTES, 'UTF-8') ?>"
                                             alt="<?= htmlspecialchars($subalbum['title'], ENT_QUOTES, 'UTF-8') ?> custom album cover"
                                             loading="lazy">
                                    <?php elseif ($subalbum['cover'] !== ''): ?>
                                        <img class="gallery-album-cover"
                                             src="<?= htmlspecialchars(gallery_thumbnail_url($subalbum['cover_album'], $subalbum['cover']), ENT_QUOTES, 'UTF-8') ?>"
                                             alt="<?= htmlspecialchars($subalbum['title'], ENT_QUOTES, 'UTF-8') ?> album cover"
                                             loading="lazy">
                                    <?php else: ?>
                                        <div class="gallery-album-cover gallery-album-cover-empty" aria-hidden="true">Album</div>
                                    <?php endif; ?>
                                    <div class="gallery-album-info">
                                        <h3><?= htmlspecialchars($subalbum['title'], ENT_QUOTES, 'UTF-8') ?></h3>
                                        <p class="gallery-count"><?= $subalbum['count'] ?> photo<?= $subalbum['count'] === 1 ? '' : 's' ?><?= $subalbum['child_count'] > 0 ? ' · ' . $subalbum['child_count'] . ' subalbum' . ($subalbum['child_count'] === 1 ? '' : 's') : '' ?></p>
                                    </div>
                                </a>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($images !== []): ?>
                <section class="gallery-photo-grid<?= $galleryAdminUser !== null ? ' gallery-photo-sortable' : '' ?>"
                         aria-label="<?= htmlspecialchars($metadata['title'], ENT_QUOTES, 'UTF-8') ?> photos"
                         <?= $galleryAdminUser !== null ? 'data-gallery-photo-sortable' : '' ?>>
                    <?php foreach ($images as $image): ?>
                        <?php if ($galleryAdminUser !== null): ?>
                            <div
                                class="gallery-photo-sort-item"
                                data-gallery-photo-card
                                data-photo="<?= htmlspecialchars($image, ENT_QUOTES, 'UTF-8') ?>"
                            >
                        <?php endif; ?>
                        <a
                            class="gallery-photo-card"
                            href="/gallery/photo.php?album=<?= rawurlencode($album) ?>&amp;photo=<?= rawurlencode($image) ?>"
                            aria-label="View <?= htmlspecialchars(gallery_image_title($image), ENT_QUOTES, 'UTF-8') ?>"
                            <?php if ($galleryAdminUser !== null): ?>
                                draggable="false"
                                title="Drag to reorder; click to open"
                            <?php endif; ?>
                        >
                            <img
                                src="<?= htmlspecialchars(gallery_thumbnail_url($album, $image), ENT_QUOTES, 'UTF-8') ?>"
                                alt="<?= htmlspecialchars(gallery_image_title($image), ENT_QUOTES, 'UTF-8') ?>"
                                loading="lazy"
                                <?php if ($galleryAdminUser !== null): ?>draggable="false"<?php endif; ?>
                            >
                        </a>
                        <?php if ($galleryAdminUser !== null): ?>
                                <span class="gallery-photo-drag-handle" data-gallery-photo-drag-handle aria-hidden="true">Drag</span>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </section>
            <?php elseif ($subalbums === []): ?>
                <p class="gallery-empty">No photos have been added to this album yet.</p>
            <?php endif; ?>
        </div>
    </div>
        </div>
    </section>
</main>

<?php require_once dirname(__DIR__) . '/footer.php'; ?>

<?php if ($galleryAdminUser !== null): ?>
<div id="gallery-inline-admin"
     data-api="/gallery/admin/upload-api.php"
     data-csrf="<?= htmlspecialchars($galleryAdminCsrf, ENT_QUOTES, 'UTF-8') ?>"
     data-album="<?= htmlspecialchars($album, ENT_QUOTES, 'UTF-8') ?>">
    <?php if ($images !== []): ?>
        <p class="gallery-photo-sort-status" data-gallery-photo-sort-status aria-live="polite">Drag photos to change their display order.</p>
    <?php endif; ?>
</div>
<script src="/gallery/gallery-inline-admin.js" defer></script>
<?php endif; ?>

<script src="/admin-modal.js" defer></script>
</body>
</html>
