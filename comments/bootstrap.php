<?php
declare(strict_types=1);

function dc_comments_config(): array
{
    static $config = null;

    if ($config !== null) {
        return $config;
    }

    $adminEmails = array_values(array_filter(array_map(
        'trim',
        explode(',', getenv('AURORA_ADMIN_EMAILS') ?: '')
    )));

    $config = [
        'base_url' => rtrim(getenv('AURORA_BASE_URL') ?: 'https://www.aurora-systems.tech', '/'),
        'google_client_id' => getenv('AURORA_GOOGLE_CLIENT_ID') ?: '',
        'google_client_secret' => getenv('AURORA_GOOGLE_CLIENT_SECRET') ?: '',
        'facebook_client_id' => getenv('AURORA_FACEBOOK_CLIENT_ID') ?: '',
        'facebook_client_secret' => getenv('AURORA_FACEBOOK_CLIENT_SECRET') ?: '',
        'terms_version' => '2026-09-09',
        'admin_emails' => array_map('strtolower', $adminEmails),
        'admin_users' => array_values(array_filter(array_map(
            static fn(string $value): string => strtolower(trim($value)),
            explode(',', getenv('AURORA_ADMIN_USERS') ?: '')
        ))),
        'recaptcha_site_key' => getenv('AURORA_RECAPTCHA_SITE_KEY') ?: '',
        'recaptcha_secret_key' => getenv('AURORA_RECAPTCHA_SECRET_KEY') ?: '',
        'db_path' => __DIR__ . '/data/comments.sqlite3',
    ];

    return $config;
}

function dc_comments_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_name('aurora_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function dc_comments_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = dc_comments_config();
    $dataDir = dirname($config['db_path']);

    if (!is_dir($dataDir) && !mkdir($dataDir, 0770, true) && !is_dir($dataDir)) {
        throw new RuntimeException('Unable to create comments data directory.');
    }

    $pdo = new PDO('sqlite:' . $config['db_path'], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            provider TEXT NOT NULL,
            provider_user_id TEXT NOT NULL,
            email TEXT,
            display_name TEXT NOT NULL,
            avatar_url TEXT,
            blocked INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(provider, provider_user_id)
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS local_credentials (
            user_id INTEGER PRIMARY KEY,
            password_hash TEXT NOT NULL,
            recovery_hash TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS auth_rate_limits (
            rate_key TEXT PRIMARY KEY,
            window_start INTEGER NOT NULL,
            attempts INTEGER NOT NULL
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS terms_acceptance (
            user_id INTEGER NOT NULL,
            terms_version TEXT NOT NULL,
            accepted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, terms_version),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            book_slug TEXT NOT NULL,
            section_slug TEXT NOT NULL,
            paragraph_key TEXT NOT NULL,
            parent_id INTEGER,
            user_id INTEGER NOT NULL,
            body TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "visible",
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (parent_id) REFERENCES comments(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS comment_votes (
            comment_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            vote INTEGER NOT NULL CHECK (vote IN (-1, 1)),
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (comment_id, user_id),
            FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );
    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_comment_votes_comment_id
         ON comment_votes(comment_id)'
    );
    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_comment_votes_user_id
         ON comment_votes(user_id)'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_comments_location
         ON comments(book_slug, section_slug, paragraph_key, status)'
    );

    dc_comments_add_column_if_missing($pdo, 'users', 'account_uuid', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'referral_source', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'referral_other', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'role', "TEXT NOT NULL DEFAULT 'reader'");
    dc_comments_add_column_if_missing($pdo, 'users', 'account_status', "TEXT NOT NULL DEFAULT 'active'");
    dc_comments_add_column_if_missing($pdo, 'users', 'deletion_requested_at', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'deletion_finalize_at', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'deleted_at', 'TEXT');

    dc_comments_add_column_if_missing($pdo, 'users', 'registration_ip', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'registration_user_agent', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'registration_accept_language', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'registration_timezone', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'users', 'registration_referrer', 'TEXT');

    dc_comments_add_column_if_missing($pdo, 'comments', 'category', "TEXT NOT NULL DEFAULT 'general'");
    dc_comments_add_column_if_missing($pdo, 'comments', 'edited_at', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'comments', 'deleted_by_user_at', 'TEXT');
    dc_comments_add_column_if_missing($pdo, 'comments', 'account_hidden', 'INTEGER NOT NULL DEFAULT 0');

    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_users_account_uuid ON users(account_uuid) WHERE account_uuid IS NOT NULL');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_users_account_status ON users(account_status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_comments_user ON comments(user_id)');

    // Migrate any account already soft-deleted by the previous implementation.
    $pdo->exec(
        "UPDATE users
            SET account_status = 'pending_delete',
                deletion_requested_at = COALESCE(deletion_requested_at, deleted_at),
                deletion_finalize_at = COALESCE(deletion_finalize_at, datetime(deleted_at, '+30 days'))
          WHERE deleted_at IS NOT NULL
            AND account_status = 'active'"
    );
    $pdo->exec(
        "UPDATE comments
            SET account_hidden = 1
          WHERE user_id IN (
                SELECT id FROM users WHERE account_status = 'pending_delete'
          )"
    );

    dc_comments_finalize_expired_account_deletions($pdo);

    return $pdo;
}

function dc_comments_add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): void
{
    $columns = $pdo->query("PRAGMA table_info(" . $table . ")")->fetchAll();
    foreach ($columns as $info) {
        if (($info['name'] ?? '') === $column) {
            return;
        }
    }
    $pdo->exec("ALTER TABLE " . $table . " ADD COLUMN " . $column . " " . $definition);
}

function dc_comments_uuid_v4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);

    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );
}

function dc_comments_role_rank(string $role): int
{
    return match (strtolower($role)) {
        'author' => 50,
        'admin' => 40,
        'moderator' => 30,
        'collaborator' => 20,
        default => 10,
    };
}

function dc_comments_role_label(string $role): string
{
    return match (strtolower($role)) {
        'author' => 'Author',
        'admin' => 'Admin',
        'moderator' => 'Moderator',
        'collaborator' => 'Collaborator',
        default => 'Reader',
    };
}

function dc_comments_role_icon(string $role): string
{
    return match (strtolower($role)) {
        'author' => '✒',
        'admin' => '★',
        'moderator' => '⚔',
        'collaborator' => '⚙',
        default => '◇',
    };
}

function dc_comments_can_moderate(?array $user): bool
{
    return $user !== null && dc_comments_role_rank((string) ($user['role'] ?? 'reader')) >= 30;
}

function dc_comments_can_restore_deleted_comments(?array $user): bool
{
    return $user !== null && dc_comments_role_rank((string) ($user['role'] ?? 'reader')) >= 40;
}

function dc_comments_can_open_control_panel(?array $user): bool
{
    return $user !== null && dc_comments_role_rank((string) ($user['role'] ?? 'reader')) >= 40;
}

function dc_comments_finalize_expired_account_deletions(PDO $pdo): void
{
    $due = $pdo->query(
        "SELECT id
           FROM users
          WHERE account_status = 'pending_delete'
            AND deletion_finalize_at IS NOT NULL
            AND datetime(deletion_finalize_at) <= datetime('now')"
    )->fetchAll();

    foreach ($due as $row) {
        $userId = (int) $row['id'];
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM local_credentials WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare('DELETE FROM terms_acceptance WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare(
                "UPDATE users
                    SET provider = 'deleted',
                        provider_user_id = 'deleted-' || id,
                        email = NULL,
                        display_name = 'Deleted Reader',
                        avatar_url = NULL,
                        blocked = 1,
                        role = 'reader',
                        account_status = 'deleted',
                        deleted_at = CURRENT_TIMESTAMP,
                        updated_at = CURRENT_TIMESTAMP
                  WHERE id = ?"
            )->execute([$userId]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}

function dc_comments_current_user(): ?array
{
    dc_comments_start_session();

    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $stmt = dc_comments_db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([(int) $_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (
        !$user
        || (int) $user['blocked'] === 1
        || (string) ($user['account_status'] ?? 'active') !== 'active'
    ) {
        unset($_SESSION['user_id']);
        return null;
    }

    $config = dc_comments_config();
    $emailAdmin = !empty($user['email'])
        && in_array(strtolower((string) $user['email']), $config['admin_emails'], true);
    $localAdmin = (string) $user['provider'] === 'local'
        && in_array(strtolower((string) $user['provider_user_id']), $config['admin_users'], true);

    $role = strtolower((string) ($user['role'] ?? 'reader'));
    if (!in_array($role, ['author', 'admin', 'moderator', 'collaborator', 'reader'], true)) {
        $role = 'reader';
    }

    // Preserve the existing AURORA_ADMIN_USERS escape hatch without replacing
    // the persistent role model.
    if (($emailAdmin || $localAdmin) && dc_comments_role_rank($role) < dc_comments_role_rank('admin')) {
        $role = 'admin';
    }

    $user['role'] = $role;
    $user['role_label'] = dc_comments_role_label($role);
    $user['role_icon'] = dc_comments_role_icon($role);
    $user['is_admin'] = dc_comments_role_rank($role) >= dc_comments_role_rank('admin');
    $user['can_moderate'] = dc_comments_can_moderate($user);
    $user['can_control_panel'] = dc_comments_can_open_control_panel($user);

    return $user;
}

function dc_comments_terms_accepted(int $userId): bool
{
    $config = dc_comments_config();
    $stmt = dc_comments_db()->prepare(
        'SELECT 1 FROM terms_acceptance WHERE user_id = ? AND terms_version = ?'
    );
    $stmt->execute([$userId, $config['terms_version']]);

    return (bool) $stmt->fetchColumn();
}

function dc_comments_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function dc_comments_require_csrf(): void
{
    dc_comments_start_session();
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

    if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) $token)) {
        dc_comments_json(['ok' => false, 'error' => 'Invalid request token.'], 403);
    }
}

function dc_comments_safe_return(string $returnTo): string
{
    if ($returnTo === '' || $returnTo[0] !== '/' || str_starts_with($returnTo, '//')) {
        return '/';
    }

    return $returnTo;
}
