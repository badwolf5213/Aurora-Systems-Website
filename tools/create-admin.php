<?php
declare(strict_types=1);

header('X-Robots-Tag: noindex, nofollow, noarchive', true);

$pdo = null;
$commentsDataDir = dirname(__DIR__) . '/comments/data';
$lockFile = $commentsDataDir . '/admin-setup.lock';
$locked = true;
$error = '';
$success = false;
$recoveryCode = '';
$setupChecks = [
    'data_directory' => false,
    'data_writable' => false,
    'pdo_sqlite' => false,
];

try {
    if (!is_dir($commentsDataDir)) {
        @mkdir($commentsDataDir, 0775, true);
    }

    $setupChecks['data_directory'] = is_dir($commentsDataDir);
    if ($setupChecks['data_directory'] && !is_writable($commentsDataDir)) {
        @chmod($commentsDataDir, 0775);
        clearstatcache(true, $commentsDataDir);
    }
    $setupChecks['data_writable'] = $setupChecks['data_directory'] && is_writable($commentsDataDir);
    $setupChecks['pdo_sqlite'] = class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true);

    if (!$setupChecks['data_directory']) {
        throw new RuntimeException('PHP could not create the comments/data folder.');
    }
    if (!$setupChecks['data_writable']) {
        throw new RuntimeException('The web server has not granted PHP write access to comments/data.');
    }
    if (!$setupChecks['pdo_sqlite']) {
        throw new RuntimeException('PDO SQLite is not enabled for the PHP version serving this website.');
    }

    require_once dirname(__DIR__) . '/comments/bootstrap.php';
    dc_comments_start_session();
    $pdo = dc_comments_db();
    $adminCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM users WHERE role = 'admin' OR role = 'author'"
    )->fetchColumn();
    $locked = is_file($lockFile) || $adminCount > 0;
} catch (Throwable $exception) {
    $message = trim($exception->getMessage());
    $siteRoot = dirname(__DIR__);
    if ($siteRoot !== '') {
        $message = str_replace($siteRoot, '[website]', $message);
    }
    $error = $message !== ''
        ? $message
        : 'The account database could not be initialized.';
    error_log('Aurora browser admin setup initialization failed: ' . $exception->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$locked && $pdo instanceof PDO) {
    $submittedCsrf = (string) ($_POST['csrf'] ?? '');
    $sessionCsrf = (string) ($_SESSION['csrf'] ?? '');
    $username = strtolower(trim((string) ($_POST['username'] ?? '')));
    $displayName = trim((string) ($_POST['display_name'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmation = (string) ($_POST['password_confirmation'] ?? '');

    if ($submittedCsrf === '' || $sessionCsrf === '' || !hash_equals($sessionCsrf, $submittedCsrf)) {
        $error = 'Your setup session expired. Refresh the page and try again.';
    } elseif (preg_match('/^[a-z0-9_.-]{3,32}$/', $username) !== 1) {
        $error = 'Username must be 3–32 characters using letters, numbers, dots, dashes, or underscores.';
    } elseif ($displayName === '' || strlen($displayName) > 80) {
        $error = 'Enter a display name of 80 characters or fewer.';
    } elseif (strlen($password) < 10 || strlen($password) > 200) {
        $error = 'Password must be between 10 and 200 characters.';
    } elseif (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password) || !preg_match('/[^A-Za-z0-9]/', $password)) {
        $error = 'Password must include uppercase and lowercase letters, a number, and a symbol.';
    } elseif (!hash_equals($password, $confirmation)) {
        $error = 'The passwords do not match.';
    } else {
        $existing = $pdo->prepare("SELECT COUNT(*) FROM users WHERE provider = 'local' AND lower(provider_user_id) = ?");
        $existing->execute([$username]);
        if ((int) $existing->fetchColumn() > 0) {
            $error = 'That username already exists. Choose another username.';
        } else {
            $pdo->beginTransaction();
            try {
                $recoveryCode = strtoupper(implode('-', str_split(bin2hex(random_bytes(12)), 8)));
                $pdo->prepare(
                    "INSERT INTO users
                        (provider, provider_user_id, display_name, role, account_uuid, blocked, account_status)
                     VALUES ('local', ?, ?, 'admin', ?, 0, 'active')"
                )->execute([$username, $displayName, dc_comments_uuid_v4()]);

                $userId = (int) $pdo->lastInsertId();
                $pdo->prepare(
                    'INSERT INTO local_credentials (user_id, password_hash, recovery_hash) VALUES (?, ?, ?)'
                )->execute([
                    $userId,
                    password_hash($password, PASSWORD_DEFAULT),
                    password_hash($recoveryCode, PASSWORD_DEFAULT),
                ]);
                $pdo->commit();

                if (file_put_contents($lockFile, gmdate('c') . "\n", LOCK_EX) !== false) {
                    @chmod($lockFile, 0660);
                } else {
                    error_log('Aurora admin setup lock could not be written; the administrator database record will keep setup disabled.');
                }

                session_regenerate_id(true);
                $_SESSION['user_id'] = $userId;
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                $success = true;
                $locked = true;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'The administrator could not be created. Check that comments/data is writable and try again.';
                error_log('Aurora admin setup failed: ' . $exception->getMessage());
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <title>Create Gallery Administrator</title>
    <link rel="icon" href="/images/favicon.ico">
    <link rel="stylesheet" href="/gallery/features.css">
    <link rel="stylesheet" href="/styles.css">
    <link rel="stylesheet" href="/gallery/admin/admin.css">
    <style>
        .gallery-admin-setup-card{width:min(100%,640px)}
        .gallery-setup-notice{margin:22px 0;padding:16px 18px;color:var(--admin-text);background:rgba(0,217,223,.08);border:1px solid var(--admin-line);border-radius:9px}
        .gallery-setup-notice.is-success{border-color:var(--admin-aqua)}
        .gallery-setup-notice h2{margin:0 0 5px;color:var(--admin-aqua-soft);font-size:1.2rem}
        .gallery-setup-notice p{margin:0;color:var(--admin-muted)}
        .gallery-recovery-code{margin:20px 0 8px}
        .gallery-recovery-code input{font-family:Consolas,Monaco,monospace!important;letter-spacing:.08em}
        .gallery-setup-help{color:var(--admin-muted)!important;font-size:.9rem}
        .gallery-setup-checks{margin:14px 0 0;padding:0;list-style:none;color:var(--admin-muted);font-size:.9rem}
        .gallery-setup-checks li{margin:5px 0}
        .gallery-setup-checks .is-ready{color:#7ee6c7}
        .gallery-setup-checks .is-blocked{color:#ff9f9f}
    </style>
</head>
<body>
<?php require dirname(__DIR__) . '/header.php'; ?>
<main class="site-main">
    <section class="gallery-admin-section">
        <div class="container narrow">
            <div class="gallery-admin-login-card gallery-admin-setup-card">
                <p class="gallery-admin-eyebrow">Aurora Systems</p>
                <h1>Create Gallery Administrator</h1>

                <?php if ($success): ?>
                    <div class="gallery-setup-notice is-success" role="status">
                        <h2>Administrator created</h2>
                        <p>You are signed in and the setup page is now locked.</p>
                    </div>
                    <label class="gallery-recovery-code">
                        One-time recovery code
                        <input type="text" value="<?= htmlspecialchars($recoveryCode, ENT_QUOTES, 'UTF-8') ?>" readonly onclick="this.select()">
                    </label>
                    <p class="gallery-setup-help">Save this recovery code now. It will not be displayed again.</p>
                    <div class="gallery-admin-quick-actions">
                        <a class="gallery-admin-primary-action" href="/gallery/admin/">Open Gallery Control Panel</a>
                        <a href="/gallery/">Return to Gallery</a>
                    </div>
                <?php elseif ($error !== '' && !($pdo instanceof PDO)): ?>
                    <div class="gallery-setup-notice" role="alert">
                        <h2>Setup could not start</h2>
                        <p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                        <ul class="gallery-setup-checks" aria-label="Server checks">
                            <li class="<?= $setupChecks['data_directory'] ? 'is-ready' : 'is-blocked' ?>">
                                <?= $setupChecks['data_directory'] ? '&#10003;' : '&#10007;' ?> Data folder available
                            </li>
                            <li class="<?= $setupChecks['data_writable'] ? 'is-ready' : 'is-blocked' ?>">
                                <?= $setupChecks['data_writable'] ? '&#10003;' : '&#10007;' ?> Data folder writable by PHP
                            </li>
                            <li class="<?= $setupChecks['pdo_sqlite'] ? 'is-ready' : 'is-blocked' ?>">
                                <?= $setupChecks['pdo_sqlite'] ? '&#10003;' : '&#10007;' ?> PDO SQLite available
                            </li>
                        </ul>
                    </div>
                <?php elseif ($locked): ?>
                    <div class="gallery-setup-notice" role="status">
                        <h2>Setup is already complete</h2>
                        <p>An active administrator exists, so this page cannot create another account.</p>
                    </div>
                    <div class="gallery-admin-quick-actions">
                        <a class="gallery-admin-primary-action" href="/gallery/">Open Gallery</a>
                    </div>
                <?php else: ?>
                    <p>Create the first account allowed to manage Aurora’s gallery.</p>
                    <?php if ($error !== ''): ?>
                        <p class="comments-status is-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <form class="local-auth-form" method="post" action="/tools/create-admin.php" autocomplete="off">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars((string) ($_SESSION['csrf'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <label>Username
                            <input type="text" name="username" minlength="3" maxlength="32" pattern="[A-Za-z0-9_.-]{3,32}" autocomplete="username" required>
                        </label>
                        <label>Display name
                            <input type="text" name="display_name" maxlength="80" autocomplete="name" required>
                        </label>
                        <label>Password
                            <input type="password" name="password" minlength="10" maxlength="200" autocomplete="new-password" required>
                        </label>
                        <label>Confirm password
                            <input type="password" name="password_confirmation" minlength="10" maxlength="200" autocomplete="new-password" required>
                        </label>
                        <p class="gallery-setup-help">Use at least 10 characters with uppercase and lowercase letters, a number, and a symbol.</p>
                        <button class="comment-submit-button" type="submit">Create Administrator</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . '/footer.php'; ?>
</body>
</html>
