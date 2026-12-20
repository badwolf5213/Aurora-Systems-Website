<?php
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');

echo "Aurora comment backend diagnostics\n";
echo "===========================================\n\n";
echo "PHP version: " . PHP_VERSION . "\n";
echo "PDO loaded: " . (extension_loaded('pdo') ? 'YES' : 'NO') . "\n";
echo "PDO SQLite loaded: " . (extension_loaded('pdo_sqlite') ? 'YES' : 'NO') . "\n";
echo "cURL loaded: " . (extension_loaded('curl') ? 'YES' : 'NO') . "\n";
echo "mbstring loaded: " . (extension_loaded('mbstring') ? 'YES' : 'NO') . "\n";

$dataDir = __DIR__ . '/data';
echo "Comments data directory: " . $dataDir . "\n";
echo "Directory exists: " . (is_dir($dataDir) ? 'YES' : 'NO') . "\n";
echo "Directory writable by PHP: " . (is_writable($dataDir) ? 'YES' : 'NO') . "\n";

require __DIR__ . '/bootstrap.php';

try {
    dc_comments_db();
    echo "SQLite database connection: OK\n";
} catch (Throwable $error) {
    echo "SQLite database connection: FAILED\n";
    echo "Reason: " . $error->getMessage() . "\n";
}

$config = dc_comments_config();
echo "\nGoogle OAuth configured: " . (
    $config['google_client_id'] !== '' && $config['google_client_secret'] !== '' ? 'YES' : 'NO'
) . "\n";
echo "Facebook OAuth configured: " . (
    $config['facebook_client_id'] !== '' && $config['facebook_client_secret'] !== '' ? 'YES' : 'NO'
) . "\n";
