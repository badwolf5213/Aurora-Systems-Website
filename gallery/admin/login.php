<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/gallery-auth.php';

gallery_auth_start_session();
$embedded = (string) ($_GET['embed'] ?? '') === '1';
$user = dc_comments_current_user();
if (dc_comments_can_open_control_panel($user)) {
    header('Location: /gallery/admin/' . ($embedded ? '?embed=1' : ''));
    exit;
}

$pageTitle = 'Gallery Admin Sign In';
$csrf = (string) ($_SESSION['csrf'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Aurora gallery administrator sign in.">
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
        <div class="container narrow">
            <div class="gallery-admin-login-card">
                <p class="gallery-admin-eyebrow">Aurora Systems</p>
                <h1>Gallery Admin</h1>

                <?php if ($user !== null): ?>
                    <p>You are signed in as <strong><?= htmlspecialchars((string) $user['display_name'], ENT_QUOTES, 'UTF-8') ?></strong>, but this account does not have Gallery Admin access.</p>
                    <p><a class="site-button" href="/auth/logout.php?return=%2Fgallery%2Fadmin%2Flogin.php"<?= $embedded ? ' target="_top"' : '' ?>>Sign out</a></p>
                <?php else: ?>
                    <p>Sign in to manage Aurora albums and images.</p>
                    <form id="gallery-admin-login-form" class="local-auth-form" data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <label>
                            Username
                            <input type="text" name="username" autocomplete="username" required>
                        </label>
                        <label>
                            Password
                            <input type="password" name="password" autocomplete="current-password" required>
                        </label>
                        <div class="comments-form-actions">
                            <button class="comment-submit-button" type="submit">Sign in</button>
                            <a href="/gallery/">Cancel</a>
                        </div>
                        <p id="gallery-admin-login-status" class="comments-status" aria-live="polite"></p>
                    </form>
                    <script src="/gallery/admin/login.js"></script>
                <?php endif; ?>
            </div>
        </div>
    </section>
</main>

<?php if (!$embedded) { require_once dirname(__DIR__, 2) . '/footer.php'; } ?>
</body>
</html>
