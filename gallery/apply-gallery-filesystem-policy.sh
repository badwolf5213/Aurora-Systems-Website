#!/usr/bin/env bash
set -euo pipefail

SITE_ROOT="${SITE_ROOT:-/var/www/sites/aurora-systems.tech/public}"
WEB_USER="${WEB_USER:-www-data}"
GALLERY_ROOT="${GALLERY_ROOT:-$SITE_ROOT/gallery}"
GALLERY_DATA_DIR="$GALLERY_ROOT/data"
COMMENTS_DATA_DIR="${COMMENTS_DATA_DIR:-$SITE_ROOT/comments/data}"

printf '%s\n' '=== APPLYING AURORA GALLERY RUNTIME FILESYSTEM POLICY ==='
printf 'Site root      : %s\n' "$SITE_ROOT"
printf 'Gallery root   : %s\n' "$GALLERY_ROOT"
printf 'Web user       : %s\n' "$WEB_USER"
printf '%s\n' 'Managed paths   : gallery/data and comments/data only'
printf '%s\n' 'Excluded paths  : gallery/albums and gallery/trash are never touched by this script'

if [ "$(id -u)" -ne 0 ]; then
    printf '%s\n' 'ERROR: Run this policy script as root from the deployment/maintenance shell.' >&2
    exit 1
fi

if ! id "$WEB_USER" >/dev/null 2>&1; then
    printf 'ERROR: Web user does not exist: %s\n' "$WEB_USER" >&2
    exit 1
fi

if [ ! -d "$GALLERY_ROOT" ]; then
    printf 'ERROR: Gallery root does not exist: %s\n' "$GALLERY_ROOT" >&2
    exit 1
fi

WEB_GROUP="$(id -gn "$WEB_USER")"

runtime_dirs=(
    "$GALLERY_DATA_DIR"
    "$GALLERY_DATA_DIR/watermark"
    "$GALLERY_DATA_DIR/category-covers"
    "$GALLERY_DATA_DIR/thumbnails"
    "$GALLERY_DATA_DIR/originals"
    "$COMMENTS_DATA_DIR"
)

printf '%s\n' 'Ensuring protected runtime storage directories exist...'
for dir in "${runtime_dirs[@]}"; do
    install -d -m 2775 -o root -g "$WEB_GROUP" "$dir"
done

printf '%s\n' 'Normalizing group ownership on runtime storage only...'
chgrp -R "$WEB_GROUP" "$GALLERY_DATA_DIR" "$COMMENTS_DATA_DIR"

printf '%s\n' 'Normalizing runtime directory permissions...'
find "$GALLERY_DATA_DIR" "$COMMENTS_DATA_DIR" -type d -exec chmod 2775 {} +

printf '%s\n' 'Normalizing runtime file permissions...'
find "$GALLERY_DATA_DIR" "$COMMENTS_DATA_DIR" -type f -exec chmod 0664 {} +

if command -v setfacl >/dev/null 2>&1; then
    printf '%s\n' 'Applying inherited ACLs for the web application user...'
    setfacl -R -m "u:${WEB_USER}:rwX,m::rwX" "$GALLERY_DATA_DIR" "$COMMENTS_DATA_DIR"
    find "$GALLERY_DATA_DIR" "$COMMENTS_DATA_DIR" -type d -exec setfacl -m "d:u:${WEB_USER}:rwx,d:g::rwx,d:m::rwx,d:o::rx" {} +
else
    printf '%s\n' 'NOTICE: setfacl is not installed; chmod/chgrp permissions were applied without ACL defaults.' >&2
fi

printf '%s\n' 'Verifying web-user access to runtime storage roots...'
runuser -u "$WEB_USER" -- test -r "$GALLERY_DATA_DIR"
runuser -u "$WEB_USER" -- test -w "$GALLERY_DATA_DIR"
runuser -u "$WEB_USER" -- test -r "$COMMENTS_DATA_DIR"
runuser -u "$WEB_USER" -- test -w "$COMMENTS_DATA_DIR"

printf '%s\n' 'Runtime paths protected from Git by gallery/.gitignore, gallery/data/.gitignore, and comments/data/.gitignore:'
printf '  - %s\n' 'gallery/albums/' 'gallery/trash/' 'gallery/data/*' 'comments/data/*'

printf '%s\n' '=== AURORA GALLERY RUNTIME FILESYSTEM POLICY APPLIED ==='
