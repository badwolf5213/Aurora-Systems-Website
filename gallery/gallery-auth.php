<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/comments/bootstrap.php';

/**
 * Start the shared site authentication session for Gallery requests.
 *
 * Design Creations moved Gallery to the auth-owned session starter
 * (dc_auth_start_session). Aurora's current bootstrap still exposes the
 * original comments session starter, so this bridge uses the newer auth
 * starter when the site bootstrap provides it and safely falls back to
 * Aurora's existing session starter otherwise.
 */
function gallery_auth_start_session(): void
{
    if (function_exists('dc_auth_start_session')) {
        dc_auth_start_session();
        return;
    }

    dc_comments_start_session();
}
