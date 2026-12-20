<?php
declare(strict_types=1);

require_once __DIR__ . '/gallery-auth.php';

gallery_auth_start_session();

function gallery_admin_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function gallery_admin_db(): PDO
{
    $dataDir = __DIR__ . '/data';
    if (!is_dir($dataDir) || !is_writable($dataDir)) {
        throw new RuntimeException('Gallery data directory is unavailable or not writable.');
    }

    $dbPath = $dataDir . '/gallery-comments.sqlite3';
    if (!is_file($dbPath)) {
        throw new RuntimeException('Gallery comments database has not been initialized yet.');
    }
    if (!is_readable($dbPath) || !is_writable($dbPath)) {
        throw new RuntimeException('Gallery comments database is not readable/writable by PHP.');
    }

    return new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function gallery_admin_time(string $value): string
{
    try {
        $stamp = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $stamp->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d g:i A T');
    } catch (Throwable) {
        return $value;
    }
}

$user = dc_comments_current_user();
if (!dc_comments_can_open_control_panel($user)) {
    gallery_admin_json(['ok' => false, 'error' => 'Gallery administrator access required.'], 403);
}

$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'overview'));

try {
    $galleryDb = gallery_admin_db();
    $mainDb = dc_comments_db();
} catch (Throwable $error) {
    gallery_admin_json(['ok' => false, 'error' => $error->getMessage()], 500);
}

if ($action === 'overview') {
    $counts = [
        'comments' => (int) $galleryDb->query('SELECT COUNT(*) FROM comments')->fetchColumn(),
        'visible' => (int) $galleryDb->query("SELECT COUNT(*) FROM comments WHERE status = 'visible'")->fetchColumn(),
        'hidden' => (int) $galleryDb->query("SELECT COUNT(*) FROM comments WHERE status = 'hidden'")->fetchColumn(),
        'replies' => (int) $galleryDb->query('SELECT COUNT(*) FROM comments WHERE parent_id IS NOT NULL')->fetchColumn(),
        'upvotes' => (int) $galleryDb->query('SELECT COUNT(*) FROM comment_votes WHERE vote = 1')->fetchColumn(),
        'downvotes' => (int) $galleryDb->query('SELECT COUNT(*) FROM comment_votes WHERE vote = -1')->fetchColumn(),
        'likes' => (int) $galleryDb->query('SELECT COUNT(*) FROM photo_reactions WHERE reaction = 1')->fetchColumn(),
        'dislikes' => (int) $galleryDb->query('SELECT COUNT(*) FROM photo_reactions WHERE reaction = -1')->fetchColumn(),
    ];

    $rows = $galleryDb->query(
        "SELECT c.id, c.parent_id, c.user_id, c.album_slug, c.photo_name, c.body,
                c.category, c.status, c.created_at,
                COALESCE(v.upvotes, 0) AS upvotes,
                COALESCE(v.downvotes, 0) AS downvotes
           FROM comments c
           LEFT JOIN (
               SELECT comment_id,
                      SUM(CASE WHEN vote = 1 THEN 1 ELSE 0 END) AS upvotes,
                      SUM(CASE WHEN vote = -1 THEN 1 ELSE 0 END) AS downvotes
                 FROM comment_votes
                GROUP BY comment_id
           ) v ON v.comment_id = c.id
          ORDER BY c.id DESC
          LIMIT 150"
    )->fetchAll();

    $userIds = array_values(array_unique(array_map(static fn(array $row): int => (int) $row['user_id'], $rows)));
    $users = [];
    if ($userIds !== []) {
        $marks = implode(',', array_fill(0, count($userIds), '?'));
        $stmt = $mainDb->prepare("SELECT id, display_name, COALESCE(role, 'reader') AS role FROM users WHERE id IN ({$marks})");
        $stmt->execute($userIds);
        foreach ($stmt->fetchAll() as $row) {
            $users[(int) $row['id']] = [
                'display_name' => (string) $row['display_name'],
                'role' => (string) $row['role'],
            ];
        }
    }

    $comments = [];
    foreach ($rows as $row) {
        $identity = $users[(int) $row['user_id']] ?? ['display_name' => 'Reader', 'role' => 'reader'];
        $comments[] = [
            'id' => (int) $row['id'],
            'parent_id' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'display_name' => $identity['display_name'],
            'role' => $identity['role'],
            'album_slug' => (string) $row['album_slug'],
            'photo_name' => (string) $row['photo_name'],
            'body' => (string) $row['body'],
            'category' => (string) $row['category'],
            'status' => (string) $row['status'],
            'created_at' => gallery_admin_time((string) $row['created_at']),
            'upvotes' => (int) $row['upvotes'],
            'downvotes' => (int) $row['downvotes'],
        ];
    }

    $categoryCounts = [];
    foreach ($galleryDb->query('SELECT category, COUNT(*) AS total FROM comments GROUP BY category ORDER BY total DESC, category ASC')->fetchAll() as $row) {
        $categoryCounts[(string) $row['category']] = (int) $row['total'];
    }

    gallery_admin_json([
        'ok' => true,
        'actor' => [
            'display_name' => (string) $user['display_name'],
            'role' => (string) $user['role'],
            'role_label' => (string) $user['role_label'],
        ],
        'counts' => $counts,
        'category_counts' => $categoryCounts,
        'comments' => $comments,
    ]);
}

dc_comments_require_csrf();

$commentId = (int) ($_POST['comment_id'] ?? 0);
if ($commentId < 1) {
    gallery_admin_json(['ok' => false, 'error' => 'Invalid comment ID.'], 400);
}

if ($action === 'set_status') {
    $status = trim((string) ($_POST['status'] ?? ''));
    if (!in_array($status, ['visible', 'hidden'], true)) {
        gallery_admin_json(['ok' => false, 'error' => 'Invalid comment status.'], 400);
    }
    $stmt = $galleryDb->prepare('UPDATE comments SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $stmt->execute([$status, $commentId]);
    gallery_admin_json(['ok' => true]);
}

if ($action === 'delete') {
    $stmt = $galleryDb->prepare('DELETE FROM comments WHERE id = ?');
    $stmt->execute([$commentId]);
    gallery_admin_json(['ok' => true]);
}

gallery_admin_json(['ok' => false, 'error' => 'Unknown gallery admin action.'], 400);
