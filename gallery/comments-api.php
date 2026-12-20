<?php
declare(strict_types=1);

require_once __DIR__ . '/gallery-auth.php';

gallery_auth_start_session();

function gallery_comments_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dataDir = __DIR__ . '/data';
    if (!is_dir($dataDir) && !mkdir($dataDir, 0770, true) && !is_dir($dataDir)) {
        throw new RuntimeException('Unable to create gallery comments data directory: ' . $dataDir);
    }
    if (!is_writable($dataDir)) {
        throw new RuntimeException('Gallery comments data directory is not writable by PHP: ' . $dataDir);
    }

    $dbPath = $dataDir . '/gallery-comments.sqlite3';
    if (is_file($dbPath) && !is_writable($dbPath)) {
        throw new RuntimeException('Gallery comments database is not writable by PHP: ' . $dbPath);
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec('CREATE TABLE IF NOT EXISTS comments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        album_slug TEXT NOT NULL,
        photo_name TEXT NOT NULL,
        parent_id INTEGER,
        user_id INTEGER NOT NULL,
        body TEXT NOT NULL,
        category TEXT NOT NULL DEFAULT "general",
        status TEXT NOT NULL DEFAULT "visible",
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (parent_id) REFERENCES comments(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_gallery_comments_photo ON comments(album_slug, photo_name, status)');
    $columns = array_column($pdo->query('PRAGMA table_info(comments)')->fetchAll(), 'name');
    if (!in_array('edited_at', $columns, true)) {
        $pdo->exec('ALTER TABLE comments ADD COLUMN edited_at TEXT');
    }
    if (!in_array('deleted_by_user_at', $columns, true)) {
        $pdo->exec('ALTER TABLE comments ADD COLUMN deleted_by_user_at TEXT');
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS comment_votes (
        comment_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        vote INTEGER NOT NULL CHECK (vote IN (-1, 1)),
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (comment_id, user_id),
        FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS photo_reactions (
        album_slug TEXT NOT NULL,
        photo_name TEXT NOT NULL,
        user_id INTEGER NOT NULL,
        reaction INTEGER NOT NULL CHECK (reaction IN (-1, 1)),
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (album_slug, photo_name, user_id)
    )');

    return $pdo;
}

function gallery_comments_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function gallery_comment_time(string $value): string
{
    $stamp = new DateTimeImmutable($value, new DateTimeZone('UTC'));
    return $stamp->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d g:i A T');
}

try {
    // Authentication/session status must not depend on the gallery database.
    // The onsite reader login needs this response in order to obtain its CSRF token.
    $mainDb = dc_comments_db();
    $config = dc_comments_config();
    $user = dc_comments_current_user();
    $action = (string) ($_GET['action'] ?? $_POST['action'] ?? 'status');
} catch (Throwable $error) {
    gallery_comments_json(['ok' => false, 'error' => 'Reader authentication backend unavailable: ' . $error->getMessage()], 500);
}

if ($action === 'status') {
    gallery_comments_json([
        'ok' => true,
        'authenticated' => $user !== null,
        'terms_accepted' => $user ? dc_comments_terms_accepted((int) $user['id']) : false,
        'csrf' => $_SESSION['csrf'] ?? '',
        'user' => $user ? [
            'id' => (int) $user['id'],
            'display_name' => (string) $user['display_name'],
            'role' => (string) $user['role'],
            'role_label' => (string) $user['role_label'],
            'can_moderate' => (bool) $user['can_moderate'],
        ] : null,
        'local_auth' => [
            'enabled' => true,
            'recaptcha_configured' => $config['recaptcha_site_key'] !== '' && $config['recaptcha_secret_key'] !== '',
            'recaptcha_site_key' => $config['recaptcha_site_key'],
        ],
        'terms_version' => $config['terms_version'],
    ]);
}

try {
    // Gallery storage is only required for gallery comment/reaction actions.
    // A storage problem must never prevent a reader from signing in.
    $galleryDb = gallery_comments_db();
} catch (Throwable $error) {
    gallery_comments_json(['ok' => false, 'error' => 'Gallery comment backend unavailable: ' . $error->getMessage()], 500);
}

$album = trim((string) ($_GET['album'] ?? $_POST['album'] ?? ''));
$photo = trim((string) ($_GET['photo'] ?? $_POST['photo'] ?? ''));
if ($album === '' || $photo === '') {
    gallery_comments_json(['ok' => false, 'error' => 'Missing gallery photo location.'], 400);
}

if ($action === 'list') {
    $canModerate = dc_comments_can_moderate($user);
    $statusSql = $canModerate ? "IN ('visible','resolved','hidden')" : "IN ('visible','resolved')";
    $stmt = $galleryDb->prepare("SELECT * FROM comments WHERE album_slug = ? AND photo_name = ? AND status {$statusSql} ORDER BY id ASC");
    $stmt->execute([$album, $photo]);
    $rows = $stmt->fetchAll();

    $userIds = array_values(array_unique(array_map(static fn(array $row): int => (int) $row['user_id'], $rows)));
    $names = [];
    if ($userIds !== []) {
        $marks = implode(',', array_fill(0, count($userIds), '?'));
        $nameStmt = $mainDb->prepare("SELECT id, display_name, role FROM users WHERE id IN ({$marks})");
        $nameStmt->execute($userIds);
        foreach ($nameStmt->fetchAll() as $nameRow) {
            $names[(int) $nameRow['id']] = [
                'display_name' => (string) $nameRow['display_name'],
                'role' => (string) ($nameRow['role'] ?? 'reader'),
            ];
        }
    }

    $voteStmt = $galleryDb->prepare('SELECT vote, COUNT(*) total FROM comment_votes WHERE comment_id = ? GROUP BY vote');
    $myVoteStmt = $user ? $galleryDb->prepare('SELECT vote FROM comment_votes WHERE comment_id = ? AND user_id = ?') : null;
    $comments = [];
    foreach ($rows as $row) {
        $voteStmt->execute([(int) $row['id']]);
        $up = 0; $down = 0;
        foreach ($voteStmt->fetchAll() as $voteRow) {
            if ((int) $voteRow['vote'] === 1) { $up = (int) $voteRow['total']; }
            if ((int) $voteRow['vote'] === -1) { $down = (int) $voteRow['total']; }
        }
        $myVote = 0;
        if ($myVoteStmt && $user) {
            $myVoteStmt->execute([(int) $row['id'], (int) $user['id']]);
            $myVote = (int) ($myVoteStmt->fetchColumn() ?: 0);
        }
        $author = $names[(int) $row['user_id']] ?? ['display_name' => 'Reader', 'role' => 'reader'];
        $comments[] = [
            'id' => (int) $row['id'],
            'parent_id' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'user_id' => (int) $row['user_id'],
            'display_name' => $author['display_name'],
            'role' => $author['role'],
            'body' => (string) $row['body'],
            'category' => (string) $row['category'],
            'status' => (string) $row['status'],
            'created_at' => gallery_comment_time((string) $row['created_at']),
            'edited_at' => !empty($row['edited_at']) ? gallery_comment_time((string) $row['edited_at']) : null,
            'deleted_by_user_at' => !empty($row['deleted_by_user_at']) ? gallery_comment_time((string) $row['deleted_by_user_at']) : null,
            'upvotes' => $up,
            'downvotes' => $down,
            'my_vote' => $myVote,
            'can_edit' => $user !== null && (int) $row['user_id'] === (int) $user['id'],
            'can_moderate' => $canModerate,
        ];
    }

    $reactionStmt = $galleryDb->prepare('SELECT reaction, COUNT(*) total FROM photo_reactions WHERE album_slug = ? AND photo_name = ? GROUP BY reaction');
    $reactionStmt->execute([$album, $photo]);
    $likes = 0; $dislikes = 0;
    foreach ($reactionStmt->fetchAll() as $reactionRow) {
        if ((int) $reactionRow['reaction'] === 1) { $likes = (int) $reactionRow['total']; }
        if ((int) $reactionRow['reaction'] === -1) { $dislikes = (int) $reactionRow['total']; }
    }
    $myReaction = 0;
    if ($user) {
        $mine = $galleryDb->prepare('SELECT reaction FROM photo_reactions WHERE album_slug = ? AND photo_name = ? AND user_id = ?');
        $mine->execute([$album, $photo, (int) $user['id']]);
        $myReaction = (int) ($mine->fetchColumn() ?: 0);
    }

    gallery_comments_json(['ok' => true, 'comments' => $comments, 'reactions' => [
        'likes' => $likes, 'dislikes' => $dislikes, 'my_reaction' => $myReaction,
    ]]);
}

if (!$user) {
    gallery_comments_json(['ok' => false, 'error' => 'Sign in first.'], 401);
}

dc_comments_require_csrf();

if ($action === 'add') {
    if (!dc_comments_terms_accepted((int) $user['id'])) {
        gallery_comments_json(['ok' => false, 'error' => 'Accept the comment terms first.'], 403);
    }
    $body = trim((string) ($_POST['body'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? 'general'));
    $parentId = ($_POST['parent_id'] ?? '') !== '' ? (int) $_POST['parent_id'] : null;
    $allowed = ['general','typo','grammar','inaccurate','continuity','clarity','pacing','character','worldbuilding','suggestion','question','kudos'];
    if ($body === '' || mb_strlen($body) > 2000) {
        gallery_comments_json(['ok' => false, 'error' => 'Comments must be between 1 and 2000 characters.'], 400);
    }
    if (!in_array($category, $allowed, true)) {
        gallery_comments_json(['ok' => false, 'error' => 'Invalid comment category.'], 400);
    }
    if ($parentId !== null) {
        $check = $galleryDb->prepare('SELECT 1 FROM comments WHERE id = ? AND album_slug = ? AND photo_name = ?');
        $check->execute([$parentId, $album, $photo]);
        if (!$check->fetchColumn()) {
            gallery_comments_json(['ok' => false, 'error' => 'Reply target was not found.'], 400);
        }
    }
    $stmt = $galleryDb->prepare('INSERT INTO comments (album_slug, photo_name, parent_id, user_id, body, category) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$album, $photo, $parentId, (int) $user['id'], $body, $category]);
    gallery_comments_json(['ok' => true, 'id' => (int) $galleryDb->lastInsertId()]);
}

if ($action === 'vote') {
    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $vote = (int) ($_POST['vote'] ?? 0);
    if (!in_array($vote, [-1, 0, 1], true)) {
        gallery_comments_json(['ok' => false, 'error' => 'Invalid vote.'], 400);
    }
    if ($vote === 0) {
        $stmt = $galleryDb->prepare('DELETE FROM comment_votes WHERE comment_id = ? AND user_id = ?');
        $stmt->execute([$commentId, (int) $user['id']]);
    } else {
        $stmt = $galleryDb->prepare('INSERT INTO comment_votes (comment_id, user_id, vote) VALUES (?, ?, ?) ON CONFLICT(comment_id,user_id) DO UPDATE SET vote = excluded.vote, updated_at = CURRENT_TIMESTAMP');
        $stmt->execute([$commentId, (int) $user['id'], $vote]);
    }
    gallery_comments_json(['ok' => true]);
}

if ($action === 'react') {
    $reaction = (int) ($_POST['reaction'] ?? 0);
    if (!in_array($reaction, [-1, 0, 1], true)) {
        gallery_comments_json(['ok' => false, 'error' => 'Invalid reaction.'], 400);
    }
    if ($reaction === 0) {
        $stmt = $galleryDb->prepare('DELETE FROM photo_reactions WHERE album_slug = ? AND photo_name = ? AND user_id = ?');
        $stmt->execute([$album, $photo, (int) $user['id']]);
    } else {
        $stmt = $galleryDb->prepare('INSERT INTO photo_reactions (album_slug, photo_name, user_id, reaction) VALUES (?, ?, ?, ?) ON CONFLICT(album_slug,photo_name,user_id) DO UPDATE SET reaction = excluded.reaction, updated_at = CURRENT_TIMESTAMP');
        $stmt->execute([$album, $photo, (int) $user['id'], $reaction]);
    }
    gallery_comments_json(['ok' => true]);
}

if ($action === 'edit') {
    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $body = trim((string) ($_POST['body'] ?? ''));
    if ($body === '' || mb_strlen($body) > 2000) {
        gallery_comments_json(['ok' => false, 'error' => 'Comments must be between 1 and 2000 characters.'], 400);
    }
    $stmt = $galleryDb->prepare('UPDATE comments SET body = ?, edited_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ? AND deleted_by_user_at IS NULL');
    $stmt->execute([$body, $commentId, (int) $user['id']]);
    if ($stmt->rowCount() !== 1) {
        gallery_comments_json(['ok' => false, 'error' => 'You can only edit your own active comments.'], 403);
    }
    gallery_comments_json(['ok' => true]);
}

if ($action === 'delete') {
    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $stmt = $galleryDb->prepare('UPDATE comments SET deleted_by_user_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ? AND deleted_by_user_at IS NULL');
    $stmt->execute([$commentId, (int) $user['id']]);
    if ($stmt->rowCount() !== 1) {
        gallery_comments_json(['ok' => false, 'error' => 'You can only delete your own active comments.'], 403);
    }
    gallery_comments_json(['ok' => true]);
}

if ($action === 'moderate') {
    if (!dc_comments_can_moderate($user)) {
        gallery_comments_json(['ok' => false, 'error' => 'Moderator access required.'], 403);
    }
    $commentId = (int) ($_POST['comment_id'] ?? 0);
    $status = (string) ($_POST['status'] ?? '');
    if (!in_array($status, ['visible','resolved','hidden'], true)) {
        gallery_comments_json(['ok' => false, 'error' => 'Invalid status.'], 400);
    }
    $stmt = $galleryDb->prepare('UPDATE comments SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $stmt->execute([$status, $commentId]);
    gallery_comments_json(['ok' => true]);
}

gallery_comments_json(['ok' => false, 'error' => 'Unknown action.'], 400);
