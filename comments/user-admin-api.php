<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

dc_comments_start_session();

function dc_user_admin_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function dc_user_admin_target(PDO $pdo, int $targetId): array
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();
    if (!$target) {
        dc_user_admin_json(['ok' => false, 'error' => 'Reader account not found.'], 404);
    }
    return $target;
}

function dc_user_admin_can_manage(array $actor, array $target): bool
{
    $actorRank = dc_comments_role_rank((string) ($actor['role'] ?? 'reader'));
    $targetRank = dc_comments_role_rank((string) ($target['role'] ?? 'reader'));

    if ((int) $actor['id'] === (int) $target['id']) {
        return false;
    }
    if ($actorRank >= dc_comments_role_rank('author')) {
        return $targetRank < dc_comments_role_rank('author');
    }
    return $actorRank >= dc_comments_role_rank('admin')
        && $targetRank < dc_comments_role_rank('admin');
}

function dc_user_admin_optional_db(string $path): ?PDO
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    try {
        return new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable) {
        return null;
    }
}

function dc_user_admin_counts(PDO $db, string $table): array
{
    $counts = [];
    foreach ($db->query("SELECT user_id, COUNT(*) AS item_count FROM {$table} GROUP BY user_id")->fetchAll() as $row) {
        $counts[(int) $row['user_id']] = (int) $row['item_count'];
    }
    return $counts;
}

try {
    $pdo = dc_comments_db();
    $user = dc_comments_current_user();
} catch (Throwable $error) {
    dc_user_admin_json(['ok' => false, 'error' => 'User administration unavailable: ' . $error->getMessage()], 500);
}

if (!dc_comments_can_open_control_panel($user)) {
    dc_user_admin_json(['ok' => false, 'error' => 'Administrator or author access required.'], 403);
}

$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'overview'));

if ($action === 'overview') {
    $users = $pdo->query(
        "SELECT
            id,
            account_uuid,
            provider,
            provider_user_id,
            display_name,
            referral_source,
            referral_other,
            COALESCE(role, 'reader') AS role,
            blocked,
            COALESCE(account_status, 'active') AS account_status,
            created_at,
            deletion_requested_at,
            deletion_finalize_at,
            (SELECT COUNT(*) FROM comments c WHERE c.user_id = users.id) AS writing_comments,
            (SELECT COUNT(*) FROM comment_votes cv WHERE cv.user_id = users.id) AS writing_votes_cast
         FROM users
         WHERE account_status <> 'deleted'
         ORDER BY
            CASE role
                WHEN 'author' THEN 1
                WHEN 'admin' THEN 2
                WHEN 'moderator' THEN 3
                WHEN 'collaborator' THEN 4
                ELSE 5
            END,
            lower(display_name)"
    )->fetchAll();

    $galleryComments = $galleryVotes = $galleryReactions = [];
    $galleryDb = dc_user_admin_optional_db(dirname(__DIR__) . '/gallery/data/gallery-comments.sqlite3');
    if ($galleryDb !== null) {
        try {
            $galleryComments = dc_user_admin_counts($galleryDb, 'comments');
            $galleryVotes = dc_user_admin_counts($galleryDb, 'comment_votes');
            $galleryReactions = dc_user_admin_counts($galleryDb, 'photo_reactions');
        } catch (Throwable) {
            $galleryComments = $galleryVotes = $galleryReactions = [];
        }
    }

    $blogComments = $blogVotes = [];
    $commentsConfig = dc_comments_config();
    $blogDb = dc_user_admin_optional_db(dirname((string) $commentsConfig['db_path']) . '/blog.sqlite3');
    if ($blogDb !== null) {
        try {
            $blogComments = dc_user_admin_counts($blogDb, 'comments');
            $blogVotes = dc_user_admin_counts($blogDb, 'comment_votes');
        } catch (Throwable) {
            $blogComments = $blogVotes = [];
        }
    }

    foreach ($users as &$row) {
        $uid = (int) $row['id'];
        $row['role_label'] = dc_comments_role_label((string) $row['role']);
        $row['role_icon'] = dc_comments_role_icon((string) $row['role']);
        $row['can_manage'] = dc_user_admin_can_manage($user, $row);
        $row['account_id'] = $row['account_uuid'] ?: ('legacy-' . $row['id']);
        $row['gallery_comments'] = (int) ($galleryComments[$uid] ?? 0);
        $row['gallery_votes_cast'] = (int) ($galleryVotes[$uid] ?? 0);
        $row['gallery_reactions_cast'] = (int) ($galleryReactions[$uid] ?? 0);
        $row['blog_comments'] = (int) ($blogComments[$uid] ?? 0);
        $row['blog_votes_cast'] = (int) ($blogVotes[$uid] ?? 0);
    }
    unset($row);

    dc_user_admin_json([
        'ok' => true,
        'actor' => [
            'id' => (int) $user['id'],
            'role' => (string) $user['role'],
            'role_label' => (string) $user['role_label'],
        ],
        'users' => $users,
    ]);
}

dc_comments_require_csrf();

if (dc_comments_role_rank((string) $user['role']) < dc_comments_role_rank('admin')) {
    dc_user_admin_json(['ok' => false, 'error' => 'Administrator or author access required for account changes.'], 403);
}

$targetId = (int) ($_POST['user_id'] ?? 0);
if ($targetId < 1) {
    dc_user_admin_json(['ok' => false, 'error' => 'Invalid reader account.'], 400);
}

$target = dc_user_admin_target($pdo, $targetId);
if (!dc_user_admin_can_manage($user, $target)) {
    dc_user_admin_json(['ok' => false, 'error' => 'You cannot change this account.'], 403);
}

if ($action === 'set_role') {
    $role = strtolower(trim((string) ($_POST['role'] ?? '')));
    $allowed = (string) $user['role'] === 'author'
        ? ['admin', 'moderator', 'collaborator', 'reader']
        : ['moderator', 'collaborator', 'reader'];
    if (!in_array($role, $allowed, true)) {
        dc_user_admin_json(['ok' => false, 'error' => 'That role cannot be assigned by your account.'], 403);
    }
    $stmt = $pdo->prepare('UPDATE users SET role = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $stmt->execute([$role, $targetId]);
    dc_user_admin_json(['ok' => true]);
}

if ($action === 'set_blocked') {
    $blocked = (string) ($_POST['blocked'] ?? '') === '1' ? 1 : 0;
    $stmt = $pdo->prepare('UPDATE users SET blocked = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $stmt->execute([$blocked, $targetId]);
    dc_user_admin_json(['ok' => true]);
}

if ($action === 'restore_account') {
    if ((string) ($target['account_status'] ?? 'active') !== 'pending_delete') {
        dc_user_admin_json(['ok' => false, 'error' => 'That account is not pending deletion.'], 400);
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "UPDATE users
                SET account_status = 'active',
                    deletion_requested_at = NULL,
                    deletion_finalize_at = NULL,
                    updated_at = CURRENT_TIMESTAMP
              WHERE id = ?"
        )->execute([$targetId]);
        $pdo->prepare(
            "UPDATE comments
                SET account_hidden = 0,
                    updated_at = CURRENT_TIMESTAMP
              WHERE user_id = ?"
        )->execute([$targetId]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        dc_user_admin_json(['ok' => false, 'error' => 'Unable to restore account: ' . $error->getMessage()], 500);
    }
    dc_user_admin_json(['ok' => true]);
}

dc_user_admin_json(['ok' => false, 'error' => 'Unknown user administration action.'], 400);
