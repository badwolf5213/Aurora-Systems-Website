<?php
declare(strict_types=1);

const GALLERY_WATERMARK_FILE = __DIR__ . '/assets/Aurora_Watermark_Sm.png';

function gallery_watermark_status_path(string $albumPath): string
{
    return $albumPath . '/.watermark-status.json';
}

function gallery_watermark_status(string $albumPath): array
{
    $path = gallery_watermark_status_path($albumPath);
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

function gallery_watermark_is_current(string $albumPath, string $filename, string $imagePath): bool
{
    $status = gallery_watermark_status($albumPath);
    $savedHash = isset($status[$filename]['hash']) ? (string) $status[$filename]['hash'] : '';
    $currentHash = @hash_file('sha256', $imagePath);
    return $savedHash !== '' && is_string($currentHash) && hash_equals($savedHash, $currentHash);
}

function gallery_watermark_record(string $albumPath, string $filename, string $imagePath): void
{
    $hash = @hash_file('sha256', $imagePath);
    if (!is_string($hash) || $hash === '') {
        throw new RuntimeException('The watermarked photo could not be verified.');
    }
    $status = gallery_watermark_status($albumPath);
    $status[$filename] = ['hash' => $hash, 'watermarked_at' => gmdate('c')];
    $json = json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('The watermark status could not be encoded.');
    }
    $path = gallery_watermark_status_path($albumPath);
    $temporary = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('The watermark status could not be saved.');
    }
    @chmod($path, 0664);
}

function gallery_watermark_binary(): ?string
{
    foreach (['/usr/bin/convert', '/usr/local/bin/convert'] as $candidate) {
        if (is_executable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

function gallery_apply_watermark(string $imagePath): void
{
    $convert = gallery_watermark_binary();
    if ($convert === null) {
        throw new RuntimeException('ImageMagick convert is required to apply the Aurora watermark.');
    }
    if (!is_file(GALLERY_WATERMARK_FILE) || !is_readable(GALLERY_WATERMARK_FILE)) {
        throw new RuntimeException('The Aurora watermark image is missing or unreadable.');
    }

    $imageSize = @getimagesize($imagePath);
    $markSize = @getimagesize(GALLERY_WATERMARK_FILE);
    if (!is_array($imageSize) || !is_array($markSize)) {
        throw new RuntimeException('The photo or watermark dimensions could not be read.');
    }

    $imageWidth = max(1, (int) $imageSize[0]);
    $imageHeight = max(1, (int) $imageSize[1]);
    $markWidth = max(1, (int) $markSize[0]);
    $markHeight = max(1, (int) $markSize[1]);

    // Keep the supplied portrait-shaped logo visible without overwhelming
    // landscape or portrait photos.
    $targetWidth = max(72, (int) round($imageWidth * 0.20));
    $targetHeight = (int) round($targetWidth * ($markHeight / $markWidth));
    $maximumHeight = max(82, (int) round($imageHeight * 0.30));
    if ($targetHeight > $maximumHeight) {
        $targetHeight = $maximumHeight;
        $targetWidth = max(72, (int) round($targetHeight * ($markWidth / $markHeight)));
    }

    $margin = max(12, (int) round(min($imageWidth, $imageHeight) * 0.025));
    $extension = strtolower(pathinfo($imagePath, PATHINFO_EXTENSION));
    $temporary = dirname($imagePath) . '/.' . basename($imagePath) . '.watermark-' . bin2hex(random_bytes(4)) . '.' . $extension;

    $arguments = [
        $convert,
        $imagePath,
        '(',
        GALLERY_WATERMARK_FILE,
        '-alpha', 'set',
        '-channel', 'A',
        '-evaluate', 'multiply', '0.90',
        '+channel',
        '-resize', $targetWidth . 'x' . $targetHeight,
        ')',
        '-gravity', 'southeast',
        '-geometry', '+' . $margin . '+' . $margin,
        '-composite',
        $temporary,
    ];
    $command = implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
    $output = [];
    $status = 0;
    exec($command, $output, $status);

    if ($status !== 0 || !is_file($temporary) || (int) @filesize($temporary) === 0) {
        @unlink($temporary);
        throw new RuntimeException('The Aurora watermark could not be applied: ' . trim(implode("\n", $output)));
    }
    if (!@rename($temporary, $imagePath)) {
        @unlink($temporary);
        throw new RuntimeException('The watermarked photo could not replace the gallery copy.');
    }
    @chmod($imagePath, 0664);
}

function gallery_watermark_photo(string $albumPath, string $filename, string $imagePath): bool
{
    if (gallery_watermark_is_current($albumPath, $filename, $imagePath)) {
        return false;
    }
    gallery_apply_watermark($imagePath);
    gallery_watermark_record($albumPath, $filename, $imagePath);
    return true;
}

function gallery_backup_original_upload(string $albumPath, string $filename, string $source): void
{
    $backupDir = $albumPath . '/.image-tool-backups';
    if (!is_dir($backupDir) && !@mkdir($backupDir, 0770, true) && !is_dir($backupDir)) {
        throw new RuntimeException('The original-photo backup directory could not be created.');
    }
    $backup = $backupDir . '/' . $filename . '.' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.bak';
    if (!@copy($source, $backup)) {
        throw new RuntimeException('The original photo could not be backed up before watermarking.');
    }
    @chmod($backup, 0660);
}
