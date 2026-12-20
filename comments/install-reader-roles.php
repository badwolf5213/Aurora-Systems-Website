<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

$pdo = dc_comments_db();

echo "=== CURRENT READER ACCOUNTS ===\n";
$users = $pdo->query(
    "SELECT id, provider, provider_user_id, display_name, COALESCE(role, 'reader') AS role
       FROM users
      WHERE account_status <> 'deleted'
      ORDER BY id"
)->fetchAll();
foreach ($users as $row) {
    printf("ID=%d provider=%s username=%s display=%s role=%s\n",
        (int) $row['id'], (string) $row['provider'], (string) $row['provider_user_id'],
        (string) $row['display_name'], (string) $row['role']);
}

echo "\n=== TAGGING SONJA AS AUTHOR ===\n";
$sonja = $pdo->prepare(
    "UPDATE users SET role = 'author', updated_at = CURRENT_TIMESTAMP
      WHERE (provider = 'local' AND lower(provider_user_id) = 'sonja')
         OR lower(display_name) = 'sonja m thomas'"
);
$sonja->execute();
echo "Author rows tagged: " . $sonja->rowCount() . "\n";

echo "\n=== LOCATING NIKKI ADMIN ===\n";
$candidates = $pdo->query(
    "SELECT id, provider_user_id, display_name
       FROM users
      WHERE provider = 'local'
        AND account_status <> 'deleted'
        AND lower(provider_user_id) <> 'sonja'
        AND (
            lower(display_name) = 'nikki'
            OR lower(display_name) = 'nicole dunlap'
            OR lower(provider_user_id) LIKE 'nikki%'
            OR lower(provider_user_id) LIKE 'nicole%'
        )
      ORDER BY id"
)->fetchAll();

if (count($candidates) !== 1) {
    fwrite(STDERR, "REFUSING TO GUESS: expected exactly one Nikki account, found " . count($candidates) . ".\n");
    exit(2);
}
$nikki = $candidates[0];
$pdo->prepare("UPDATE users SET role = 'admin', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
    ->execute([(int) $nikki['id']]);
printf("Admin tagged: ID=%d username=%s display=%s\n",
    (int) $nikki['id'], (string) $nikki['provider_user_id'], (string) $nikki['display_name']);

echo "\n=== FINAL PRIVILEGED ROLES ===\n";
$final = $pdo->query(
    "SELECT id, provider_user_id, display_name, role
       FROM users
      WHERE role IN ('author','admin','moderator','collaborator')
      ORDER BY id"
)->fetchAll();
foreach ($final as $row) {
    printf("ID=%d username=%s display=%s role=%s\n",
        (int) $row['id'], (string) $row['provider_user_id'], (string) $row['display_name'], (string) $row['role']);
}

echo "\n=== DONE ===\n";
