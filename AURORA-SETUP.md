# Aurora PHP website setup

## Server requirements

- Apache with `mod_rewrite`
- PHP 8.2 or newer
- PHP extensions: `pdo_sqlite`, `fileinfo`, `mbstring`, `curl`, and `gd` or ImageMagick
- HTTPS (the login cookie is secure-only)

Set the document root to this folder. Make these locations writable by the PHP/web-server user:

```text
comments/data
gallery/data
gallery/albums
```

Recommended environment variables:

```text
AURORA_BASE_URL=https://www.aurora-systems.tech
AURORA_ADMIN_USERS=your_admin_username,sonjas_username
AURORA_NOTIFICATION_EMAIL=your-notification-address@example.com
AURORA_MAIL_FROM=no-reply@aurora-systems.tech
```

`AURORA_ADMIN_USERS` is a recovery/permission override. Do not put passwords in environment variables or source files.

## Create the first administrator

From the website directory on the server, run:

```bash
php tools/create-admin.php
```

The command prompts privately for the password and prints a one-time recovery code. Then open `/gallery/`, choose **Gallery Admin**, and sign in. From the dashboard you can create nested albums, upload individual images or whole folder trees, edit captions/descriptions, choose covers, rotate/crop images, manage users, and moderate comments.

## Upload limits

For large photo batches, adjust `upload_max_filesize`, `post_max_size`, `max_file_uploads`, and `max_execution_time` in `php.ini`. Restart PHP/Apache afterward. Uploading smaller batches is still safer on slower connections.

## Image performance

The existing Aurora website and all imported gallery photographs are already optimized for the web. Gallery pages use lazy loading. The included image tools allow future uploads to be resized/cropped; for best results, keep full images at roughly 2400 pixels on the longest side and save photographs as WebP at about 80-85 quality.

## Backups and future Sonja updates

Back up `gallery/albums/`, `gallery/data/`, and `comments/data/` before updating. Sonja's gallery code is kept in the `gallery/`, `comments/`, and `auth/` modules so future source updates can be compared and merged without replacing Aurora's branding, album data, credentials database, or images. Never overwrite those data folders from a new source ZIP.
