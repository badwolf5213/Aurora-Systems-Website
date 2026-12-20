<?php
declare(strict_types=1);

$pageTitle = 'Gallery';
require_once __DIR__ . '/gallery-lib.php';
require_once __DIR__ . '/gallery-admin-state.php';
$albums = gallery_albums();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Aurora photo gallery.">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
        <link rel="icon" href="/images/favicon.ico">
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
    <link rel="stylesheet" href="/gallery/admin/admin.css">
</head>
<body>

<?php require_once dirname(__DIR__) . '/header.php'; ?>


<main class="site-main">
    <section class="section section-intro">
        <div class="container narrow gallery-index-heading">
            <div class="gallery-admin-utility-row">
                <?php gallery_render_admin_link(); ?>
            </div>
            <h1 class="sr-only">Aurora Gallery</h1>
            <img class="page-heading" src="/images/Gallery_Head.webp" alt="Aurora Gallery">
        </div>
    </section>

    <section class="section gallery-section">
        <div class="container">
    <?php if ($albums === []): ?>
            <div class="gallery-empty" aria-live="polite">
                <p>No albums are available yet.</p>
            </div>
    <?php else: ?>
            <div class="gallery-album-grid" aria-label="Photo albums">
            <?php foreach ($albums as $album): ?>
                <article class="gallery-album-card">
                    <a href="/gallery/album.php?album=<?= rawurlencode($album['slug']) ?>" class="gallery-album-link">
                        <?php if (($album['custom_cover_url'] ?? '') !== ''): ?>
                        <img
                            class="gallery-album-cover"
                            src="<?= htmlspecialchars((string) $album['custom_cover_url'], ENT_QUOTES, 'UTF-8') ?>"
                            alt="<?= htmlspecialchars($album['title'], ENT_QUOTES, 'UTF-8') ?> custom category cover"
                            loading="lazy"
                        >
                        <?php elseif ($album['cover'] !== ''): ?>
                        <img
                            class="gallery-album-cover"
                            src="<?= htmlspecialchars(gallery_thumbnail_url($album['cover_album'], $album['cover']), ENT_QUOTES, 'UTF-8') ?>"
                            alt="<?= htmlspecialchars($album['title'], ENT_QUOTES, 'UTF-8') ?> album cover"
                            loading="lazy"
                        >
                        <?php else: ?>
                        <div class="gallery-album-cover gallery-album-cover-empty" aria-hidden="true">Album</div>
                        <?php endif; ?>
                        <div class="gallery-album-info">
                            <h2><?= htmlspecialchars($album['title'], ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="gallery-count"><?= $album['count'] ?> photo<?= $album['count'] === 1 ? '' : 's' ?><?= $album['child_count'] > 0 ? ' · ' . $album['child_count'] . ' subalbum' . ($album['child_count'] === 1 ? '' : 's') : '' ?></p>
                        </div>
                    </a>
                </article>
            <?php endforeach; ?>
            </div>
    <?php endif; ?>
        </div>
    </section>
</main>

<?php require_once dirname(__DIR__) . '/footer.php'; ?>

<script src="/admin-modal.js" defer></script>
</body>
</html>
