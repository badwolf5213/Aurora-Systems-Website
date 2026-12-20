<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

dc_comments_start_session();

try {
    $pdo = dc_comments_db();
    $config = dc_comments_config();
    $action = $_GET['action'] ?? $_POST['action'] ?? 'status';
    $user = dc_comments_current_user();
} catch (Throwable $error) {
    dc_comments_json([
        'ok' => false,
        'error' => 'Comment backend unavailable: ' . $error->getMessage(),
    ], 500);
}

function dc_comment_display_time(?string $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }

    $storageTimezone = new DateTimeZone('UTC');
    $displayTimezone = new DateTimeZone('America/Chicago');
    $stamp = new DateTimeImmutable($value, $storageTimezone);

    return $stamp->setTimezone($displayTimezone)->format('Y-m-d g:i A T');
}

if ($action === 'status') {
    dc_comments_json([
        'ok' => true,
        'authenticated' => $user !== null,
        'terms_accepted' => $user ? dc_comments_terms_accepted((int) $user['id']) : false,
        'csrf' => $_SESSION['csrf'],
        'user' => $user ? [
            'id' => (int) $user['id'],
            'account_uuid' => $user['account_uuid'] ?? null,
            'display_name' => $user['display_name'],
            'avatar_url' => $user['avatar_url'],
            'provider' => $user['provider'],
            'role' => $user['role'],
            'role_label' => $user['role_label'],
            'role_icon' => $user['role_icon'],
            'can_moderate' => (bool) $user['can_moderate'],
            'can_control_panel' => (bool) $user['can_control_panel'],
            'is_admin' => (bool) $user['is_admin'],
        ] : null,
        'local_auth' => [
            'enabled' => true,
            'recaptcha_configured' => $config['recaptcha_site_key'] !== '' && $config['recaptcha_secret_key'] !== '',
            'recaptcha_site_key' => $config['recaptcha_site_key'],
        ],
        'terms_version' => $config['terms_version'],
    ]);
}


if ($action === 'notifications') {
    $afterId = max(0, (int) ($_GET['after_id'] ?? 0));
    $limit = 20;

    $where = [
        "c.status IN ('visible', 'resolved')",
        'c.deleted_by_user_at IS NULL',
        'c.account_hidden = 0',
    ];
    $params = [];

    if ($user) {
        $where[] = 'c.user_id <> ?';
        $params[] = (int) $user['id'];
    }

    $latestStmt = $pdo->prepare(
        'SELECT COALESCE(MAX(c.id), 0)
           FROM comments c
          WHERE ' . implode(' AND ', $where)
    );
    $latestStmt->execute($params);
    $latestId = (int) $latestStmt->fetchColumn();

    $items = [];
    if ($afterId > 0 && $latestId > $afterId) {
        $feedParams = $params;
        $feedParams[] = $afterId;

        $feedStmt = $pdo->prepare(
            'SELECT
                c.id,
                c.book_slug,
                c.section_slug,
                c.paragraph_key,
                c.body,
                COALESCE(c.category, "general") AS category,
                c.created_at,
                u.display_name
             FROM comments c
             JOIN users u ON u.id = c.user_id
             WHERE ' . implode(' AND ', $where) . '
               AND c.id > ?
             ORDER BY c.id DESC
             LIMIT ' . $limit
        );
        $feedStmt->execute($feedParams);
        $rows = array_reverse($feedStmt->fetchAll());

        $chapterLabels = [
            'intro' => 'Introduction',
            'prologue' => 'Prologue',
            'chapter-1' => 'Chapter One',
            'chapter-2' => 'Chapter Two',
            'chapter-3' => 'Chapter Three',
            'chapter-4-shadows-on-the-verge' => 'Chapter Four: Shadows on the Verge',
            'chapter-4-waking-currents' => 'Chapter Four: Waking Currents',
            'chapter-5' => 'Chapter Five',
            'chapter-6' => 'Chapter Six',
            'chapter-7' => 'Chapter Seven',
        ];

        foreach ($rows as $row) {
            $sectionSlug = (string) $row['section_slug'];
            $sectionPath = str_replace('-', '_', $sectionSlug);
            $chapterLabel = $chapterLabels[$sectionSlug]
                ?? ucwords(str_replace(['-', '_'], ' ', $sectionSlug));

            $commentUrl = '/writing/verge_wars/storm_at_the_verge/'
                . rawurlencode($sectionPath)
                . '/?comment=' . (int) $row['id']
                . '&paragraph=' . rawurlencode((string) $row['paragraph_key'])
                . '#reader-comment-' . (int) $row['id'];

            $body = trim(preg_replace('/\s+/', ' ', (string) $row['body']) ?? '');
            if (mb_strlen($body) > 140) {
                $body = mb_substr($body, 0, 137) . '...';
            }

            $items[] = [
                'id' => (int) $row['id'],
                'display_name' => (string) $row['display_name'],
                'category' => (string) $row['category'],
                'chapter' => $chapterLabel,
                'paragraph' => (string) $row['paragraph_key'],
                'excerpt' => $body,
                'created_at' => dc_comment_display_time((string) $row['created_at']),
                'url' => $commentUrl,
            ];
        }
    }

    dc_comments_json([
        'ok' => true,
        'latest_id' => $latestId,
        'comments' => $items,
    ]);
}

if ($action === 'counts') {
    $book = trim((string) ($_GET['book'] ?? ''));
    $section = trim((string) ($_GET['section'] ?? ''));

    $stmt = $pdo->prepare(
        'SELECT paragraph_key, COUNT(*) AS total
         FROM comments
         WHERE book_slug = ?
           AND section_slug = ?
           AND status IN ("visible", "resolved")
         GROUP BY paragraph_key'
    );
    $stmt->execute([$book, $section]);

    $counts = [];
    foreach ($stmt->fetchAll() as $row) {
        $counts[$row['paragraph_key']] = (int) $row['total'];
    }

    dc_comments_json(['ok' => true, 'counts' => $counts]);
}

if ($action === 'list') {
    $book = trim((string) ($_GET['book'] ?? ''));
    $section = trim((string) ($_GET['section'] ?? ''));
    $paragraph = trim((string) ($_GET['paragraph'] ?? ''));

    $whereStatus = dc_comments_can_moderate($user)
        ? 'c.status IN ("visible", "resolved", "hidden")'
        : 'c.status IN ("visible", "resolved")';

    $stmt = $pdo->prepare(
        'SELECT
            c.id,
            c.parent_id,
            c.user_id,
            c.body,
            c.category,
            c.status,
            c.created_at,
            c.edited_at,
            c.deleted_by_user_at,
            c.account_hidden,
            u.display_name,
            u.avatar_url,
            COALESCE(u.role, "reader") AS role,
            COALESCE(v.upvotes, 0) AS upvotes,
            COALESCE(v.downvotes, 0) AS downvotes,
            COALESCE(my_vote.vote, 0) AS viewer_vote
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
         LEFT JOIN comment_votes my_vote
           ON my_vote.comment_id = c.id
          AND my_vote.user_id = ?
         WHERE c.book_slug = ?
           AND c.section_slug = ?
           AND c.paragraph_key = ?
           AND ' . $whereStatus . '
         ORDER BY c.created_at ASC, c.id ASC'
    );
    $stmt->execute([
        $user ? (int) $user['id'] : -1,
        $book,
        $section,
        $paragraph,
    ]);

    $comments = [];
    foreach ($stmt->fetchAll() as $comment) {
        $isOwner = $user !== null && (int) $comment['user_id'] === (int) $user['id'];
        $userDeleted = !empty($comment['deleted_by_user_at']);
        $accountHidden = (int) $comment['account_hidden'] === 1;
        $privilegedReveal = dc_comments_can_restore_deleted_comments($user);

        if ($userDeleted && !$privilegedReveal) {
            $comment['body'] = '[Comment deleted by reader]';
        } elseif ($accountHidden && !$privilegedReveal) {
            $comment['body'] = '[Comment unavailable: reader account pending deletion or deleted]';
        }

        $comment['created_at'] = dc_comment_display_time((string) $comment['created_at']);
        $comment['edited_at'] = dc_comment_display_time($comment['edited_at'] !== null ? (string) $comment['edited_at'] : null);
        $comment['deleted_by_user_at'] = dc_comment_display_time($comment['deleted_by_user_at'] !== null ? (string) $comment['deleted_by_user_at'] : null);
        $comment['is_owner'] = $isOwner;
        $comment['upvotes'] = (int) ($comment['upvotes'] ?? 0);
        $comment['downvotes'] = (int) ($comment['downvotes'] ?? 0);
        $comment['viewer_vote'] = (int) ($comment['viewer_vote'] ?? 0);
        $comment['role_label'] = dc_comments_role_label((string) $comment['role']);
        $comment['role_icon'] = dc_comments_role_icon((string) $comment['role']);
        $comment['can_restore_deleted'] = $privilegedReveal && $userDeleted;
        unset($comment['user_id']);

        $comments[] = $comment;
    }

    dc_comments_json(['ok' => true, 'comments' => $comments]);
}

if ($action === 'vote_comment') {
    if (!$user) {
        dc_comments_json(['ok' => false, 'error' => 'Sign in to vote on comments.'], 401);
    }

    dc_comments_require_csrf();

    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $vote = (int) ($_POST['vote'] ?? 0);

    if ($commentId <= 0 || !in_array($vote, [-1, 1], true)) {
        dc_comments_json(['ok' => false, 'error' => 'Invalid vote.'], 400);
    }

    $commentStmt = $pdo->prepare(
        'SELECT status, deleted_by_user_at, account_hidden
           FROM comments
          WHERE id = ?
          LIMIT 1'
    );
    $commentStmt->execute([$commentId]);
    $commentRow = $commentStmt->fetch();

    if (
        !$commentRow
        || (string) $commentRow['status'] === 'hidden'
        || !empty($commentRow['deleted_by_user_at'])
        || (int) ($commentRow['account_hidden'] ?? 0) === 1
    ) {
        dc_comments_json(['ok' => false, 'error' => 'That comment is not available for voting.'], 404);
    }

    $existingStmt = $pdo->prepare(
        'SELECT vote
           FROM comment_votes
          WHERE comment_id = ?
            AND user_id = ?'
    );
    $existingStmt->execute([$commentId, (int) $user['id']]);
    $existing = $existingStmt->fetchColumn();

    if ($existing !== false && (int) $existing === $vote) {
        $delete = $pdo->prepare(
            'DELETE FROM comment_votes
              WHERE comment_id = ?
                AND user_id = ?'
        );
        $delete->execute([$commentId, (int) $user['id']]);
        $viewerVote = 0;
    } else {
        $upsert = $pdo->prepare(
            'INSERT INTO comment_votes
                (comment_id, user_id, vote, created_at, updated_at)
             VALUES (?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON CONFLICT(comment_id, user_id)
             DO UPDATE SET
                vote = excluded.vote,
                updated_at = CURRENT_TIMESTAMP'
        );
        $upsert->execute([$commentId, (int) $user['id'], $vote]);
        $viewerVote = $vote;
    }

    $countStmt = $pdo->prepare(
        'SELECT
            SUM(CASE WHEN vote = 1 THEN 1 ELSE 0 END) AS upvotes,
            SUM(CASE WHEN vote = -1 THEN 1 ELSE 0 END) AS downvotes
         FROM comment_votes
         WHERE comment_id = ?'
    );
    $countStmt->execute([$commentId]);
    $counts = $countStmt->fetch() ?: [];

    dc_comments_json([
        'ok' => true,
        'comment_id' => $commentId,
        'viewer_vote' => $viewerVote,
        'upvotes' => (int) ($counts['upvotes'] ?? 0),
        'downvotes' => (int) ($counts['downvotes'] ?? 0),
    ]);
}

if ($action === 'accept_terms') {
    if (!$user) {
        dc_comments_json(['ok' => false, 'error' => 'Sign in first.'], 401);
    }

    dc_comments_require_csrf();

    $stmt = $pdo->prepare(
        'INSERT OR IGNORE INTO terms_acceptance (user_id, terms_version)
         VALUES (?, ?)'
    );
    $stmt->execute([(int) $user['id'], $config['terms_version']]);

    dc_comments_json(['ok' => true]);
}

if ($action === 'add') {
    if (!$user) {
        dc_comments_json(['ok' => false, 'error' => 'Sign in first.'], 401);
    }

    dc_comments_require_csrf();

    if (!dc_comments_terms_accepted((int) $user['id'])) {
        dc_comments_json(['ok' => false, 'error' => 'Accept the comment terms first.'], 403);
    }

    $book = trim((string) ($_POST['book'] ?? ''));
    $section = trim((string) ($_POST['section'] ?? ''));
    $paragraph = trim((string) ($_POST['paragraph'] ?? ''));
    $body = trim((string) ($_POST['body'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? 'general'));
    $parentId = isset($_POST['parent_id']) && $_POST['parent_id'] !== ''
        ? (int) $_POST['parent_id']
        : null;

    if ($book === '' || $section === '' || $paragraph === '') {
        dc_comments_json(['ok' => false, 'error' => 'Missing comment location.'], 400);
    }

    if ($body === '' || mb_strlen($body) > 2000) {
        dc_comments_json(['ok' => false, 'error' => 'Comments must be between 1 and 2000 characters.'], 400);
    }

    $allowedCategories = [
        'general',
        'typo',
        'grammar',
        'inaccurate',
        'continuity',
        'clarity',
        'pacing',
        'character',
        'worldbuilding',
        'suggestion',
        'question',
        'kudos',
    ];
    if (!in_array($category, $allowedCategories, true)) {
        dc_comments_json(['ok' => false, 'error' => 'Invalid comment category.'], 400);
    }

    $rate = $pdo->prepare(
        'SELECT created_at FROM comments WHERE user_id = ? ORDER BY id DESC LIMIT 1'
    );
    $rate->execute([(int) $user['id']]);
    $last = $rate->fetchColumn();

    if ($last && (time() - strtotime((string) $last)) < 5) {
        dc_comments_json(['ok' => false, 'error' => 'Please wait a few seconds before posting again.'], 429);
    }

    if ($parentId !== null) {
        $parentCheck = $pdo->prepare(
            'SELECT 1 FROM comments
             WHERE id = ?
               AND book_slug = ?
               AND section_slug = ?
               AND paragraph_key = ?'
        );
        $parentCheck->execute([$parentId, $book, $section, $paragraph]);

        if (!$parentCheck->fetchColumn()) {
            dc_comments_json(['ok' => false, 'error' => 'Reply target was not found.'], 400);
        }
    }

    $stmt = $pdo->prepare(
        'INSERT INTO comments
            (book_slug, section_slug, paragraph_key, parent_id, user_id, body, category)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $book,
        $section,
        $paragraph,
        $parentId,
        (int) $user['id'],
        $body,
        $category,
    ]);

    dc_comments_json(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
}

if ($action === 'edit_comment') {
    if (!$user) {
        dc_comments_json(['ok' => false, 'error' => 'Sign in first.'], 401);
    }

    dc_comments_require_csrf();

    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $body = trim((string) ($_POST['body'] ?? ''));

    if ($body === '' || mb_strlen($body) > 2000) {
        dc_comments_json(['ok' => false, 'error' => 'Comments must be between 1 and 2000 characters.'], 400);
    }

    $stmt = $pdo->prepare(
        'UPDATE comments
            SET body = ?,
                edited_at = CURRENT_TIMESTAMP,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?
            AND user_id = ?
            AND deleted_by_user_at IS NULL
            AND account_hidden = 0'
    );
    $stmt->execute([$body, $commentId, (int) $user['id']]);

    if ($stmt->rowCount() !== 1) {
        dc_comments_json(['ok' => false, 'error' => 'You can only edit your own active comments.'], 403);
    }

    dc_comments_json(['ok' => true]);
}

if ($action === 'delete_comment') {
    if (!$user) {
        dc_comments_json(['ok' => false, 'error' => 'Sign in first.'], 401);
    }

    dc_comments_require_csrf();

    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $stmt = $pdo->prepare(
        'UPDATE comments
            SET deleted_by_user_at = CURRENT_TIMESTAMP,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?
            AND user_id = ?
            AND deleted_by_user_at IS NULL'
    );
    $stmt->execute([$commentId, (int) $user['id']]);

    if ($stmt->rowCount() !== 1) {
        dc_comments_json(['ok' => false, 'error' => 'You can only delete your own active comments.'], 403);
    }

    dc_comments_json(['ok' => true]);
}

if ($action === 'restore_deleted_comment') {
    if (!dc_comments_can_restore_deleted_comments($user)) {
        dc_comments_json(['ok' => false, 'error' => 'Author or administrator access required.'], 403);
    }

    dc_comments_require_csrf();

    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $stmt = $pdo->prepare(
        'UPDATE comments
            SET deleted_by_user_at = NULL,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?
            AND account_hidden = 0'
    );
    $stmt->execute([$commentId]);

    dc_comments_json(['ok' => true]);
}

if ($action === 'delete_account') {
    if (!$user || (string) $user['provider'] !== 'local') {
        dc_comments_json(['ok' => false, 'error' => 'Local reader account required.'], 403);
    }

    dc_comments_require_csrf();

    $confirmed = (string) ($_POST['confirmed'] ?? '') === '1';
    if (!$confirmed) {
        dc_comments_json(['ok' => false, 'error' => 'Account deletion was not confirmed.'], 400);
    }

    if ((string) $user['role'] === 'author') {
        dc_comments_json(['ok' => false, 'error' => 'The author account cannot self-delete from the reader panel.'], 403);
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "UPDATE users
                SET account_status = 'pending_delete',
                    deletion_requested_at = CURRENT_TIMESTAMP,
                    deletion_finalize_at = datetime('now', '+30 days'),
                    updated_at = CURRENT_TIMESTAMP
              WHERE id = ?"
        );
        $stmt->execute([(int) $user['id']]);

        $stmt = $pdo->prepare(
            'UPDATE comments
                SET account_hidden = 1,
                    updated_at = CURRENT_TIMESTAMP
              WHERE user_id = ?'
        );
        $stmt->execute([(int) $user['id']]);

        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();

    dc_comments_json([
        'ok' => true,
        'message' => 'Account deletion requested. An author or administrator can restore it for 30 days.'
    ]);
}

if ($action === 'moderate') {
    if (!dc_comments_can_moderate($user)) {
        dc_comments_json(['ok' => false, 'error' => 'Moderator access required.'], 403);
    }

    dc_comments_require_csrf();

    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $status = (string) ($_POST['status'] ?? '');
    $role = strtolower((string) ($user['role'] ?? 'reader'));

    $allowedStatuses = $role === 'moderator'
        ? ['visible', 'hidden']
        : ['visible', 'resolved', 'hidden'];

    if (!in_array($status, $allowedStatuses, true)) {
        dc_comments_json([
            'ok' => false,
            'error' => $role === 'moderator'
                ? 'Moderators can only hide or unhide comments.'
                : 'Invalid moderation status.'
        ], 403);
    }

    $stmt = $pdo->prepare(
        'UPDATE comments
            SET status = ?,
                updated_at = CURRENT_TIMESTAMP
          WHERE id = ?'
    );
    $stmt->execute([$status, $commentId]);

    dc_comments_json(['ok' => true]);
}

dc_comments_json(['ok' => false, 'error' => 'Unknown action.'], 400);
