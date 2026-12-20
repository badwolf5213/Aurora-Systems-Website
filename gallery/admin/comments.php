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

$pageTitle = 'Gallery Comment Control Panel';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Aurora gallery comment administration.">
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
                    <h1>Gallery Comment Control Panel</h1>
                    <p>Gallery comments and reactions only. Writing/ARC comments are not shown here.</p>
                </div>
                <div class="gallery-admin-header-actions">
                    <a href="/gallery/admin/<?= $embedded ? '?embed=1' : '' ?>">Admin Home</a>
                    <a href="/gallery/">Gallery</a>
                </div>
            </div>

            <div id="gallery-comment-control-panel" data-csrf="<?= htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                <p class="comments-status">Loading gallery comment controls…</p>
            </div>
            <script src="/gallery/admin/comments.js"></script>
        </div>
    </section>
</main>

<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
</body>
</html>
