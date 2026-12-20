<?php
declare(strict_types=1);

require_once __DIR__ . '/gallery-lib.php';
require_once __DIR__ . '/gallery-admin-state.php';

$album = isset($_GET['album']) && is_string($_GET['album']) ? $_GET['album'] : '';
$photo = isset($_GET['photo']) && is_string($_GET['photo']) ? $_GET['photo'] : '';
$photoPath = gallery_safe_image($album, $photo);

if ($photoPath === null) {
    http_response_code(404);
    $pageTitle = 'Photo not found';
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
                <h1>Photo not found</h1>
                <p><a href="/gallery/">Return to the gallery.</a></p>
            </div>
        </section>
    </main>
    <?php require_once dirname(__DIR__) . '/footer.php'; ?>
    <script src="/gallery/gallery-comments.js" defer></script>
<script src="/admin-modal.js" defer></script>
</body>
    </html>
    <?php
    exit;
}

$metadata = gallery_album_metadata($album);
$images = gallery_images($album);
$currentIndex = array_search($photo, $images, true);
if ($currentIndex === false) {
    http_response_code(404);
    exit;
}

$previous = $currentIndex > 0 ? $images[$currentIndex - 1] : null;
$next = $currentIndex < count($images) - 1 ? $images[$currentIndex + 1] : null;
$photoTitle = gallery_image_title($photo);
$photoDescription = gallery_photo_description($album, $photo);
$pageTitle = $photoTitle . ' | ' . $metadata['title'];
$photoUrl = 'https://www.aurora-systems.tech/gallery/photo.php?album=' . rawurlencode($album) . '&photo=' . rawurlencode($photo);
$photoImageUrl = 'https://www.aurora-systems.tech' . gallery_image_url($album, $photo);
$photoShareDescription = $photoDescription !== '' ? trim(strip_tags($photoDescription)) : ('View ' . $photoTitle . ' in the Aurora Gallery.');
$photoShareUrl = 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($photoUrl);
$galleryAdminUser = gallery_admin_user();
$galleryAdminCsrf = $galleryAdminUser !== null ? (string) ($_SESSION['csrf'] ?? '') : '';
$breadcrumbItems = gallery_album_breadcrumb_items($album);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= htmlspecialchars($photoShareDescription, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="canonical" href="<?= htmlspecialchars($photoUrl, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Aurora">
    <meta property="og:title" content="<?= htmlspecialchars($photoTitle . ' | Aurora Gallery', ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:description" content="<?= htmlspecialchars($photoShareDescription, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:url" content="<?= htmlspecialchars($photoUrl, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:image" content="<?= htmlspecialchars($photoImageUrl, ENT_QUOTES, 'UTF-8') ?>">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="icon" href="/images/favicon.ico">
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
    <link rel="stylesheet" href="/gallery/admin/admin.css">
</head>
<body>

<?php require_once dirname(__DIR__) . '/header.php'; ?>


<main class="site-main">
    <section class="section gallery-section">
        <div class="container gallery-photo-page">
    <div class="gallery-page-utility-row">
        <span class="gallery-page-utility-spacer" aria-hidden="true"></span>
        <nav class="gallery-breadcrumb" aria-label="Breadcrumb">
            <?php foreach ($breadcrumbItems as $item): ?>
                <a href="<?= htmlspecialchars((string) $item['url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $item['title'], ENT_QUOTES, 'UTF-8') ?></a>
                <span aria-hidden="true">/</span>
            <?php endforeach; ?>
            <span><?= htmlspecialchars($photoTitle, ENT_QUOTES, 'UTF-8') ?></span>
        </nav>
        <div class="gallery-page-admin-link">
            <?php gallery_render_admin_link(); ?>
        </div>
    </div>

    <header class="gallery-heading gallery-heading-compact">
        <h1><?= htmlspecialchars($photoTitle, ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="gallery-count">Photo <?= $currentIndex + 1 ?> of <?= count($images) ?></p>
    </header>

    <div class="gallery-photo-detail-layout">
        <aside class="gallery-album-sidebar gallery-photo-album-sidebar" aria-label="Album information and navigation">
            <section class="gallery-album-description gallery-photo-album-description" aria-labelledby="gallery-photo-album-description-title">
            <div class="gallery-description-heading">
                <h2 id="gallery-photo-album-description-title">About this album</h2>
                <?php if ($galleryAdminUser !== null): ?>
                    <button type="button" class="gallery-description-edit-button" data-gallery-edit-open="album">Edit</button>
                <?php endif; ?>
            </div>
            <p data-gallery-description-display="album"<?= $metadata['description'] === '' ? ' class="gallery-description-empty"' : '' ?>><?= $metadata['description'] !== '' ? nl2br(htmlspecialchars($metadata['description'], ENT_QUOTES, 'UTF-8')) : 'No album description has been added yet.' ?></p>
            <?php if ($galleryAdminUser !== null): ?>
                <form class="gallery-description-edit-form" data-gallery-edit-form="album" hidden>
                    <label for="gallery-photo-album-description-edit">Album description</label>
                    <textarea id="gallery-photo-album-description-edit" rows="10" maxlength="4000"><?= htmlspecialchars($metadata['description'], ENT_QUOTES, 'UTF-8') ?></textarea>
                    <div class="gallery-description-edit-actions">
                        <button type="submit" class="comment-submit-button">Save</button>
                        <button type="button" class="gallery-description-edit-cancel" data-gallery-edit-cancel="album">Cancel</button>
                    </div>
                    <p class="gallery-description-edit-status" data-gallery-edit-status="album" aria-live="polite"></p>
                </form>
            <?php endif; ?>
            </section>

            <?php gallery_render_album_tree_menu($album); ?>
        </aside>

        <figure class="gallery-viewer gallery-lightbox">
        <a
            class="gallery-lightbox-close"
            href="/gallery/album.php?album=<?= rawurlencode($album) ?>"
            aria-label="Back to <?= htmlspecialchars($metadata['title'], ENT_QUOTES, 'UTF-8') ?> album"
            title="Back to album"
        >&times;</a>

        <div class="gallery-lightbox-stage">
            <?php if ($previous !== null): ?>
                <a
                    class="gallery-lightbox-arrow gallery-lightbox-prev"
                    href="/gallery/photo.php?album=<?= rawurlencode($album) ?>&amp;photo=<?= rawurlencode($previous) ?>"
                    aria-label="Previous photo"
                    title="Previous photo"
                >&lsaquo;</a>
            <?php endif; ?>

            <a
                class="gallery-lightbox-image-link"
                href="<?= htmlspecialchars(gallery_image_url($album, $photo), ENT_QUOTES, 'UTF-8') ?>"
                target="_blank"
                rel="noopener"
                title="Open full-size watermarked image"
            >
                <img
                    src="<?= htmlspecialchars(gallery_image_url($album, $photo), ENT_QUOTES, 'UTF-8') ?>"
                    alt="<?= htmlspecialchars($photoTitle, ENT_QUOTES, 'UTF-8') ?>"
                >
            </a>

            <?php if ($next !== null): ?>
                <a
                    class="gallery-lightbox-arrow gallery-lightbox-next"
                    href="/gallery/photo.php?album=<?= rawurlencode($album) ?>&amp;photo=<?= rawurlencode($next) ?>"
                    aria-label="Next photo"
                    title="Next photo"
                >&rsaquo;</a>
            <?php endif; ?>
        </div>

        <figcaption><?= htmlspecialchars($photoTitle, ENT_QUOTES, 'UTF-8') ?></figcaption>
        <div class="gallery-photo-actions">
        <?php if (gallery_watermark_source_path() !== null): ?>
            <a class="site-button gallery-photo-download" href="/gallery/download.php?album=<?= rawurlencode($album) ?>&amp;photo=<?= rawurlencode($photo) ?>">Download watermarked image</a>
        <?php endif; ?>
            <a class="site-button gallery-facebook-share"
               href="<?= htmlspecialchars($photoShareUrl, ENT_QUOTES, 'UTF-8') ?>"
               target="_blank"
               rel="noopener noreferrer">
                <img src="/images/icons8-facebook-128.png" alt="" aria-hidden="true">
                Share Photo on Facebook
            </a>
        </div>

        <section class="gallery-comments" data-album="<?= htmlspecialchars($album, ENT_QUOTES, 'UTF-8') ?>" data-photo="<?= htmlspecialchars($photo, ENT_QUOTES, 'UTF-8') ?>" aria-labelledby="gallery-comments-title">
            <div class="gallery-comments-toolbar">
                <div>
                    <h2 id="gallery-comments-title">Photo Comments</h2>
                    <div class="gallery-photo-reactions" aria-label="Photo reactions"></div>
                </div>
                <button type="button" class="site-button gallery-add-comment">Add Comment</button>
            </div>
            <div class="gallery-comments-list" aria-live="polite">
                <p class="gallery-comments-empty">Loading comments...</p>
            </div>
        </section>
        </figure>

        <aside class="gallery-photo-description" aria-labelledby="gallery-photo-description-title">
            <div class="gallery-description-heading">
                <h2 id="gallery-photo-description-title">About this photo</h2>
                <?php if ($galleryAdminUser !== null): ?>
                    <button type="button" class="gallery-description-edit-button" data-gallery-edit-open="photo">Edit</button>
                <?php endif; ?>
            </div>
            <p data-gallery-description-display="photo"<?= $photoDescription === '' ? ' class="gallery-description-empty"' : '' ?>><?= $photoDescription !== '' ? nl2br(htmlspecialchars($photoDescription, ENT_QUOTES, 'UTF-8')) : 'No photo description has been added yet.' ?></p>
            <?php if ($galleryAdminUser !== null): ?>
                <form class="gallery-description-edit-form" data-gallery-edit-form="photo" hidden>
                    <label for="gallery-photo-description-edit">Photo description</label>
                    <textarea id="gallery-photo-description-edit" rows="8" maxlength="4000"><?= htmlspecialchars($photoDescription, ENT_QUOTES, 'UTF-8') ?></textarea>
                    <div class="gallery-description-edit-actions">
                        <button type="submit" class="comment-submit-button">Save</button>
                        <button type="button" class="gallery-description-edit-cancel" data-gallery-edit-cancel="photo">Cancel</button>
                    </div>
                    <p class="gallery-description-edit-status" data-gallery-edit-status="photo" aria-live="polite"></p>
                </form>
            <?php endif; ?>
            <?php if ($galleryAdminUser !== null): ?>
                <div class="gallery-photo-admin-actions">
                    <button type="button" class="site-button gallery-photo-delete-button" data-gallery-delete-photo>Delete Photo</button>
                    <p class="gallery-photo-delete-status" data-gallery-delete-status aria-live="polite"></p>
                </div>
            <?php endif; ?>
        </aside>
    </div>

        </div>
    </section>
</main>

<?php require_once dirname(__DIR__) . '/footer.php'; ?>

<script src="/gallery/gallery-comments.js" defer></script>
<?php if ($galleryAdminUser !== null): ?>
<div id="gallery-inline-admin"
     data-api="/gallery/admin/upload-api.php"
     data-trash-api="/gallery/admin/trash-api.php"
     data-csrf="<?= htmlspecialchars($galleryAdminCsrf, ENT_QUOTES, 'UTF-8') ?>"
     data-album="<?= htmlspecialchars($album, ENT_QUOTES, 'UTF-8') ?>"
     data-photo="<?= htmlspecialchars($photo, ENT_QUOTES, 'UTF-8') ?>"></div>
<div class="gallery-confirm-modal" data-gallery-delete-modal hidden>
    <div class="gallery-confirm-modal-backdrop" data-gallery-delete-cancel></div>
    <section class="gallery-confirm-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="gallery-delete-confirm-title" aria-describedby="gallery-delete-confirm-text">
        <h2 id="gallery-delete-confirm-title">Move Photo to Gallery Trash?</h2>
        <p id="gallery-delete-confirm-text">Move <strong><?= htmlspecialchars($photoTitle, ENT_QUOTES, 'UTF-8') ?></strong> out of this album? You can restore it from Gallery Trash later.</p>
        <div class="gallery-confirm-modal-actions">
            <button type="button" class="site-button gallery-photo-delete-confirm" data-gallery-delete-confirm>Move to Trash</button>
            <button type="button" class="site-button" data-gallery-delete-cancel>Cancel</button>
        </div>
    </section>
</div>
<script src="/gallery/gallery-inline-admin.js" defer></script>
<?php endif; ?>
<script src="/admin-modal.js" defer></script>
</body>
</html>
