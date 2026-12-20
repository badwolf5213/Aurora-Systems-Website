<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

dc_comments_start_session();
$user = dc_comments_current_user();
$embedded = (string) ($_GET['embed'] ?? '') === '1';

if (!dc_comments_can_open_control_panel($user)) {
    http_response_code(403);
    $pageTitle = 'Reader Control Panel - Access Denied';
} else {
    $pageTitle = 'Reader Control Panel - Aurora';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
</head>
<body class="<?= $embedded ? 'reader-control-embedded' : '' ?>">

<?php if (!$embedded) { require dirname(__DIR__) . '/header.php'; } ?>

<main class="site-main">
    <section class="section">
        <div class="container">
            <?php if (!dc_comments_can_open_control_panel($user)): ?>
                <h1>Reader Control Panel</h1>
                <p>Administrator or author access is required.</p>
            <?php else: ?>
                <div class="reader-control-header">
                    <div>
                        <h1>Reader Control Panel</h1>
                        <p>Signed in as <?= htmlspecialchars((string) $user['display_name'], ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string) $user['role_label'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <?php if (!$embedded): ?><a href="/writing/verge_wars/storm_at_the_verge/">Back to reader pages</a><?php endif; ?>
                </div>

                <div id="reader-control-panel" data-csrf="<?= htmlspecialchars((string) $_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <p class="comments-status">Loading control panel…</p>
                </div>

                <script src="/comments/control-panel.js"></script>
            <?php endif; ?>
        </div>
    </section>
</main>

<?php if (!$embedded) { require dirname(__DIR__) . '/footer.php'; } ?>

</body>
</html>
