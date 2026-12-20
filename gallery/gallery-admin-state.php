<?php
declare(strict_types=1);

require_once __DIR__ . '/gallery-auth.php';

gallery_auth_start_session();

function gallery_admin_user(): ?array
{
    $user = dc_comments_current_user();
    return dc_comments_can_open_control_panel($user) ? $user : null;
}

function gallery_render_admin_link(): void
{
    $user = gallery_admin_user();

    if ($user === null) {
        echo '<button type="button" class="gallery-admin-link comments-text-action" data-admin-modal-src="/gallery/admin/login.php?embed=1" data-admin-modal-title="Gallery Administration">Gallery Admin</button>';
        return;
    }

    $displayName = htmlspecialchars((string) ($user['display_name'] ?? 'Admin'), ENT_QUOTES, 'UTF-8');
    echo '<button type="button" class="gallery-admin-link comments-text-action" data-admin-modal-src="/gallery/admin/?embed=1" data-admin-modal-title="Gallery Administration">Admin Dashboard &middot; ' . $displayName . '</button>';
}
