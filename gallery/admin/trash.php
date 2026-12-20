<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';

gallery_auth_start_session();
$embedded = (string) ($_GET['embed'] ?? '') === '1';
$user = dc_comments_current_user();
if (!dc_comments_can_open_control_panel($user)) {
    header('Location: /gallery/admin/login.php' . ($embedded ? '?embed=1' : ''));
    exit;
}
$pageTitle = 'Gallery Trash';
$csrf = (string) ($_SESSION['csrf'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Restore deleted Aurora gallery photos.">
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
                    <p class="gallery-admin-eyebrow">Aurora Systems</p>
                    <h1>Gallery Trash</h1>
                    <p>Photos moved out of albums stay here until you restore them. Original album, filename, description, and order position are preserved.</p>
                </div>
                <div class="gallery-admin-header-actions">
                    <a href="/gallery/admin/<?= $embedded ? '?embed=1' : '' ?>">Admin Home</a>
                    <a href="/gallery/">Gallery</a>
                </div>
            </div>

            <section class="gallery-admin-panel">
                <div id="gallery-trash-admin" data-api="/gallery/admin/trash-api.php" data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <p class="gallery-trash-status" aria-live="polite">Loading Gallery Trash...</p>
                    <div class="gallery-trash-list"></div>
                </div>
            </section>
        </div>
    </section>
</main>

<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
<script src="/gallery/admin/trash.js" defer></script>
</body>
</html>
