<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

dc_comments_start_session();

try {
    $pdo = dc_comments_db();
    $user = dc_comments_current_user();
    $action = $_GET['action'] ?? $_POST['action'] ?? 'overview';
} catch (Throwable $error) {
    dc_comments_json(['ok' => false, 'error' => 'Control panel unavailable: ' . $error->getMessage()], 500);
}

if (!dc_comments_can_open_control_panel($user)) {
    dc_comments_json(['ok' => false, 'error' => 'Administrator or author access required.'], 403);
}

function dc_admin_target_user(PDO $pdo, int $targetId): array
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();

    if (!$target) {
        dc_comments_json(['ok' => false, 'error' => 'Reader account not found.'], 404);
    }

    return $target;
}

function dc_admin_can_manage_target(array $actor, array $target): bool
{
    $actorRank = dc_comments_role_rank((string) $actor['role']);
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
            registration_ip,
            registration_user_agent,
            registration_accept_language,
            registration_timezone,
            registration_referrer,
            COALESCE(role, 'reader') AS role,
            blocked,
            COALESCE(account_status, 'active') AS account_status,
            created_at,
            deletion_requested_at,
            deletion_finalize_at,
            (SELECT COUNT(*) FROM comments c WHERE c.user_id = users.id) AS comment_count,
            (SELECT COUNT(*) FROM comment_votes cv WHERE cv.user_id = users.id) AS votes_cast,
            (SELECT COUNT(*)
               FROM comment_votes cv
               JOIN comments c ON c.id = cv.comment_id
              WHERE c.user_id = users.id
                AND cv.vote = 1) AS upvotes_received,
            (SELECT COUNT(*)
               FROM comment_votes cv
               JOIN comments c ON c.id = cv.comment_id
              WHERE c.user_id = users.id
                AND cv.vote = -1) AS downvotes_received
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

    foreach ($users as &$row) {
        $row['role_label'] = dc_comments_role_label((string) $row['role']);
        $row['role_icon'] = dc_comments_role_icon((string) $row['role']);
        $row['can_manage'] = dc_admin_can_manage_target($user, $row);
        $row['legacy_id'] = (int) $row['id'];
        $row['account_id'] = $row['account_uuid'] ?: ('legacy-' . $row['id']);
    }
    unset($row);

    $comments = $pdo->query(
        "SELECT
            c.id,
            c.parent_id,
            c.user_id,
            c.body,
            COALESCE(c.category, 'general') AS category,
            c.status,
            c.created_at,
            c.edited_at,
            c.deleted_by_user_at,
            c.account_hidden,
            c.book_slug,
            c.section_slug,
            c.paragraph_key,
            u.display_name,
            COALESCE(u.role, 'reader') AS role,
            COALESCE(v.upvotes, 0) AS upvotes,
            COALESCE(v.downvotes, 0) AS downvotes
         FROM comments c
         JOIN users u ON u.id = c.user_id
         LEFT JOIN (
             SELECT
                 comment_id,
                 SUM(CASE WHEN vote = 1 THEN 1 ELSE 0 END) AS upvotes,
                 SUM(CASE WHEN vote = -1 THEN 1 ELSE 0 END) AS downvotes
             FROM comment_votes
             GROUP BY comment_id
         ) v ON v.comment_id = c.id
         ORDER BY
            CASE c.status WHEN 'hidden' THEN 0 ELSE 1 END,
            c.id DESC
         LIMIT 100"
    )->fetchAll();

    foreach ($comments as &$comment) {
        $comment['role_label'] = dc_comments_role_label((string) $comment['role']);
        $comment['role_icon'] = dc_comments_role_icon((string) $comment['role']);
        $comment['upvotes'] = (int) ($comment['upvotes'] ?? 0);
        $comment['downvotes'] = (int) ($comment['downvotes'] ?? 0);
        $comment['vote_score'] = $comment['upvotes'] - $comment['downvotes'];
        if (!empty($comment['deleted_by_user_at']) && !dc_comments_can_restore_deleted_comments($user)) {
            $comment['body'] = '[Comment deleted by reader]';
        }
        if ((int) ($comment['account_hidden'] ?? 0) === 1 && !dc_comments_can_restore_deleted_comments($user)) {
            $comment['body'] = '[Comment unavailable: reader account pending deletion or deleted]';
        }
    }
    unset($comment);

    $counts = [
        'active' => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE account_status = 'active'")->fetchColumn(),
        'pending_delete' => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE account_status = 'pending_delete'")->fetchColumn(),
        'blocked' => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE blocked = 1 AND account_status <> 'deleted'")->fetchColumn(),
        'comments' => (int) $pdo->query("SELECT COUNT(*) FROM comments")->fetchColumn(),
        'visible' => (int) $pdo->query("SELECT COUNT(*) FROM comments WHERE status = 'visible'")->fetchColumn(),
        'resolved' => (int) $pdo->query("SELECT COUNT(*) FROM comments WHERE status = 'resolved'")->fetchColumn(),
        'hidden' => (int) $pdo->query("SELECT COUNT(*) FROM comments WHERE status = 'hidden'")->fetchColumn(),
        'replies' => (int) $pdo->query("SELECT COUNT(*) FROM comments WHERE parent_id IS NOT NULL")->fetchColumn(),
        'edited' => (int) $pdo->query("SELECT COUNT(*) FROM comments WHERE edited_at IS NOT NULL")->fetchColumn(),
        'reader_deleted' => (int) $pdo->query("SELECT COUNT(*) FROM comments WHERE deleted_by_user_at IS NOT NULL")->fetchColumn(),
        'account_hidden' => (int) $pdo->query("SELECT COUNT(*) FROM comments WHERE account_hidden = 1")->fetchColumn(),
        'upvotes' => (int) $pdo->query("SELECT COUNT(*) FROM comment_votes WHERE vote = 1")->fetchColumn(),
        'downvotes' => (int) $pdo->query("SELECT COUNT(*) FROM comment_votes WHERE vote = -1")->fetchColumn(),
        'votes' => (int) $pdo->query("SELECT COUNT(*) FROM comment_votes")->fetchColumn(),
    ];

    $categoryCounts = [];
    $categoryRows = $pdo->query(
        "SELECT COALESCE(category, 'general') AS category, COUNT(*) AS total
           FROM comments
          GROUP BY COALESCE(category, 'general')
          ORDER BY total DESC, category ASC"
    )->fetchAll();
    foreach ($categoryRows as $categoryRow) {
        $categoryCounts[(string) $categoryRow['category']] = (int) $categoryRow['total'];
    }

    dc_comments_json([
        'ok' => true,
        'actor' => [
            'id' => (int) $user['id'],
            'role' => $user['role'],
            'role_label' => $user['role_label'],
            'role_icon' => $user['role_icon'],
        ],
        'counts' => $counts,
        'category_counts' => $categoryCounts,
        'users' => $users,
        'comments' => $comments,
    ]);
}

dc_comments_require_csrf();

if ($action === 'set_role') {
    if (dc_comments_role_rank((string) $user['role']) < dc_comments_role_rank('admin')) {
        dc_comments_json(['ok' => false, 'error' => 'Administrator or author access required.'], 403);
    }

    $targetId = (int) ($_POST['user_id'] ?? 0);
    $role = strtolower(trim((string) ($_POST['role'] ?? '')));
    $target = dc_admin_target_user($pdo, $targetId);

    if (!dc_admin_can_manage_target($user, $target)) {
        dc_comments_json(['ok' => false, 'error' => 'You cannot change this account.'], 403);
    }

    $allowed = (string) $user['role'] === 'author'
        ? ['admin', 'moderator', 'collaborator', 'reader']
        : ['moderator', 'collaborator', 'reader'];

    if (!in_array($role, $allowed, true)) {
        dc_comments_json(['ok' => false, 'error' => 'That role cannot be assigned by your account.'], 403);
    }

    $stmt = $pdo->prepare(
        'UPDATE users
            SET role = ?,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?'
    );
    $stmt->execute([$role, $targetId]);

    dc_comments_json(['ok' => true]);
}

if ($action === 'promote_user') {
    if (dc_comments_role_rank((string) $user['role']) < dc_comments_role_rank('admin')) {
        dc_comments_json(['ok' => false, 'error' => 'Administrator or author access required.'], 403);
    }

    $targetId = (int) ($_POST['user_id'] ?? 0);
    $target = dc_admin_target_user($pdo, $targetId);

    if (!dc_admin_can_manage_target($user, $target)) {
        dc_comments_json(['ok' => false, 'error' => 'You cannot promote this account.'], 403);
    }

    $currentRole = strtolower((string) ($target['role'] ?? 'reader'));
    $nextRole = match ($currentRole) {
        'reader' => 'collaborator',
        'collaborator' => 'moderator',
        default => null,
    };

    if ($nextRole === null) {
        dc_comments_json([
            'ok' => false,
            'error' => 'This account is already Moderator or higher.'
        ], 400);
    }

    $stmt = $pdo->prepare(
        'UPDATE users
            SET role = ?,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?'
    );
    $stmt->execute([$nextRole, $targetId]);

    dc_comments_json([
        'ok' => true,
        'role' => $nextRole,
        'role_label' => dc_comments_role_label($nextRole),
        'role_icon' => dc_comments_role_icon($nextRole),
    ]);
}

if ($action === 'set_blocked') {
    if (dc_comments_role_rank((string) $user['role']) < dc_comments_role_rank('admin')) {
        dc_comments_json(['ok' => false, 'error' => 'Administrator or author access required.'], 403);
    }

    $targetId = (int) ($_POST['user_id'] ?? 0);
    $blocked = (string) ($_POST['blocked'] ?? '') === '1' ? 1 : 0;
    $target = dc_admin_target_user($pdo, $targetId);

    if (!dc_admin_can_manage_target($user, $target)) {
        dc_comments_json(['ok' => false, 'error' => 'You cannot change this account.'], 403);
    }

    $stmt = $pdo->prepare(
        'UPDATE users
            SET blocked = ?,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?'
    );
    $stmt->execute([$blocked, $targetId]);

    dc_comments_json(['ok' => true]);
}

if ($action === 'restore_account') {
    if (dc_comments_role_rank((string) $user['role']) < dc_comments_role_rank('admin')) {
        dc_comments_json(['ok' => false, 'error' => 'Administrator or author access required.'], 403);
    }

    $targetId = (int) ($_POST['user_id'] ?? 0);
    $target = dc_admin_target_user($pdo, $targetId);

    if (!dc_admin_can_manage_target($user, $target)) {
        dc_comments_json(['ok' => false, 'error' => 'You cannot restore this account.'], 403);
    }

    if ((string) ($target['account_status'] ?? 'active') !== 'pending_delete') {
        dc_comments_json(['ok' => false, 'error' => 'That account is not pending deletion.'], 400);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "UPDATE users
                SET account_status = 'active',
                    deletion_requested_at = NULL,
                    deletion_finalize_at = NULL,
                    deleted_at = NULL,
                    updated_at = CURRENT_TIMESTAMP
              WHERE id = ?"
        )->execute([$targetId]);

        $pdo->prepare(
            'UPDATE comments
                SET account_hidden = 0,
                    updated_at = CURRENT_TIMESTAMP
              WHERE user_id = ?'
        )->execute([$targetId]);

        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    dc_comments_json(['ok' => true]);
}

if ($action === 'block_comment_author') {
    if (dc_comments_role_rank((string) $user['role']) < dc_comments_role_rank('admin')) {
        dc_comments_json(['ok' => false, 'error' => 'Administrator or author access required.'], 403);
    }

    $targetId = (int) ($_POST['user_id'] ?? 0);
    $target = dc_admin_target_user($pdo, $targetId);

    if (!dc_admin_can_manage_target($user, $target)) {
        dc_comments_json(['ok' => false, 'error' => 'You cannot block this account.'], 403);
    }

    $pdo->prepare(
        'UPDATE users
            SET blocked = 1,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?'
    )->execute([$targetId]);

    dc_comments_json(['ok' => true]);
}

if ($action === 'moderate_comment') {
    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $status = trim((string) ($_POST['status'] ?? ''));

    if (!in_array($status, ['visible', 'resolved', 'hidden'], true)) {
        dc_comments_json(['ok' => false, 'error' => 'Invalid comment status.'], 400);
    }

    $pdo->prepare(
        'UPDATE comments
            SET status = ?,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?'
    )->execute([$status, $commentId]);

    dc_comments_json(['ok' => true]);
}

if ($action === 'restore_deleted_comment') {
    if (!dc_comments_can_restore_deleted_comments($user)) {
        dc_comments_json(['ok' => false, 'error' => 'Administrator or author access required.'], 403);
    }

    $commentId = (int) ($_POST['comment_id'] ?? 0);

    $pdo->prepare(
        'UPDATE comments
            SET deleted_by_user_at = NULL,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?
            AND account_hidden = 0'
    )->execute([$commentId]);

    dc_comments_json(['ok' => true]);
}

dc_comments_json(['ok' => false, 'error' => 'Unknown control-panel action.'], 400);
