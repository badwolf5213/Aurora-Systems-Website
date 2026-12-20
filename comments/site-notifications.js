(() => {
    'use strict';

    const CONSENT_COOKIE = 'dc_cookie_choice';
    const SEEN_COOKIE = 'dc_seen_comment';
    const MAX_NOTICES = 20;
    const POLL_MS = 30000;

    let inMemorySeen = 0;
    let notificationPanel = null;
    let notificationList = null;
    let notificationCount = null;
    let pollTimer = null;

    function getCookie(name) {
        const prefix = `${encodeURIComponent(name)}=`;
        const parts = document.cookie ? document.cookie.split('; ') : [];
        for (const part of parts) {
            if (part.startsWith(prefix)) {
                return decodeURIComponent(part.slice(prefix.length));
            }
        }
        return '';
    }

    function setCookie(name, value, maxAgeSeconds) {
        document.cookie =
            `${encodeURIComponent(name)}=${encodeURIComponent(value)}; ` +
            `Path=/; Max-Age=${maxAgeSeconds}; SameSite=Lax; Secure`;
    }

    function deleteCookie(name) {
        document.cookie =
            `${encodeURIComponent(name)}=; Path=/; Max-Age=0; SameSite=Lax; Secure`;
    }

    function cookieChoice() {
        return getCookie(CONSENT_COOKIE);
    }

    function trackingAllowed() {
        return cookieChoice() === 'accept';
    }

    function currentSeen() {
        if (trackingAllowed()) {
            const value = Number.parseInt(getCookie(SEEN_COOKIE), 10);
            return Number.isFinite(value) && value > 0 ? value : 0;
        }
        return inMemorySeen;
    }

    function rememberSeen(id) {
        const safeId = Number.parseInt(String(id), 10);
        if (!Number.isFinite(safeId) || safeId <= 0) {
            return;
        }

        inMemorySeen = Math.max(inMemorySeen, safeId);

        if (trackingAllowed()) {
            setCookie(SEEN_COOKIE, String(inMemorySeen), 60 * 60 * 24 * 180);
        }
    }

    async function fetchNotifications(afterId) {
        const response = await fetch(
            `/comments/api.php?action=notifications&after_id=${encodeURIComponent(String(afterId || 0))}`,
            {credentials: 'same-origin', cache: 'no-store'}
        );

        const data = await response.json();
        if (!response.ok || !data.ok) {
            throw new Error(data.error || 'Unable to load reader-comment notifications.');
        }
        return data;
    }

    function categoryLabel(value) {
        const labels = {
            general: 'General',
            typo: 'Typo',
            grammar: 'Grammar',
            inaccurate: 'Inaccurate',
            continuity: 'Continuity',
            clarity: 'Clarity',
            pacing: 'Pacing',
            character: 'Character',
            worldbuilding: 'Worldbuilding',
            suggestion: 'Suggestion',
            question: 'Question',
            kudos: 'Kudos!'
        };
        return labels[value] || 'General';
    }

    function unreadIds() {
        if (!notificationList) {
            return [];
        }

        return [...notificationList.querySelectorAll('[data-comment-id]')]
            .map((node) => Number(node.dataset.commentId))
            .filter(Number.isFinite);
    }

    function updateUnreadCount() {
        if (!notificationCount || !notificationList) {
            return;
        }

        const count = notificationList.querySelectorAll('[data-comment-id]').length;
        notificationCount.textContent = count ? `(${count})` : '';
    }

    function markAllRead() {
        const ids = unreadIds();
        if (!ids.length) {
            return;
        }

        rememberSeen(Math.max(...ids));

        if (notificationList) {
            notificationList.innerHTML = '';
        }

        updateUnreadCount();

        if (notificationPanel) {
            notificationPanel.remove();
            notificationPanel = null;
            notificationList = null;
            notificationCount = null;
        }
    }

    function minimizeNotificationPanel() {
        if (!notificationPanel || !notificationList) {
            return;
        }

        const count = notificationList.querySelectorAll('[data-comment-id]').length;
        if (!count) {
            notificationPanel.remove();
            notificationPanel = null;
            notificationList = null;
            notificationCount = null;
            return;
        }

        notificationPanel.classList.add('is-minimized');
        notificationPanel.setAttribute('aria-label', `${count} unread reader comments`);

        const restore = notificationPanel.querySelector('.site-comment-notifications-minimized');
        if (restore) {
            restore.setAttribute('aria-label', `${count} unread reader comments. Open notifications.`);
            const countNode = restore.querySelector('.site-comment-notifications-minimized-count');
            if (countNode) {
                countNode.textContent = String(count);
            }
        }
    }

    function restoreNotificationPanel() {
        if (!notificationPanel) {
            return;
        }

        notificationPanel.classList.remove('is-minimized');
        notificationPanel.setAttribute('aria-label', 'New reader comments');
    }

    function ensureNotificationPanel() {
        if (notificationPanel) {
            return;
        }

        notificationPanel = document.createElement('aside');
        notificationPanel.className = 'site-comment-notifications';
        notificationPanel.setAttribute('aria-live', 'polite');
        notificationPanel.setAttribute('aria-label', 'New reader comments');
        notificationPanel.innerHTML = `
            <button type="button" class="site-comment-notifications-minimized" aria-label="Open unread reader comment notifications">
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M4 5.5h16v10H9l-5 4v-14Z"></path>
                    <path d="M8 9h8"></path>
                    <path d="M8 12h5"></path>
                </svg>
                <span class="site-comment-notifications-minimized-count"></span>
            </button>
            <div class="site-comment-notifications-expanded">
                <div class="site-comment-notifications-header">
                    <strong>New Reader Comments</strong>
                    <span class="site-comment-notifications-count"></span>
                    <button type="button" class="site-comment-notifications-read" aria-label="Mark all reader comment notifications as read">Mark read</button>
                    <button type="button" class="site-comment-notifications-close" aria-label="Minimize new comment notifications">&times;</button>
                </div>
                <div class="site-comment-notifications-list"></div>
            </div>
        `;

        document.body.appendChild(notificationPanel);
        notificationList = notificationPanel.querySelector('.site-comment-notifications-list');
        notificationCount = notificationPanel.querySelector('.site-comment-notifications-count');

        notificationPanel
            .querySelector('.site-comment-notifications-close')
            .addEventListener('click', minimizeNotificationPanel);

        notificationPanel
            .querySelector('.site-comment-notifications-minimized')
            .addEventListener('click', restoreNotificationPanel);

        notificationPanel
            .querySelector('.site-comment-notifications-read')
            .addEventListener('click', markAllRead);
    }

    function appendNotifications(comments) {
        if (!comments.length) {
            return;
        }

        ensureNotificationPanel();

        const existingIds = new Set(
            [...notificationList.querySelectorAll('[data-comment-id]')]
                .map((node) => Number(node.dataset.commentId))
        );

        for (const comment of comments) {
            if (existingIds.has(Number(comment.id))) {
                continue;
            }

            const item = document.createElement('article');
            item.className = 'site-comment-notification-item';
            item.dataset.commentId = String(comment.id);

            const link = document.createElement('a');
            link.className = 'site-comment-notification-link';
            link.href = comment.url;
            link.textContent = `${categoryLabel(comment.category)} · ${comment.chapter}`;
            link.addEventListener('click', () => {
                /*
                 * The cookie stores one high-water mark, so following a
                 * notification acknowledges that comment and all older ones.
                 * Newer unread comments remain unread.
                 */
                rememberSeen(Number(comment.id));
            });

            const byline = document.createElement('div');
            byline.className = 'site-comment-notification-byline';
            byline.textContent = `${comment.display_name} · ${comment.created_at}`;

            const excerpt = document.createElement('div');
            excerpt.className = 'site-comment-notification-excerpt';
            excerpt.textContent = comment.excerpt;

            item.append(link, byline, excerpt);
            notificationList.appendChild(item);
        }

        while (notificationList.children.length > MAX_NOTICES) {
            notificationList.firstElementChild.remove();
        }

        updateUnreadCount();

        const minimizedCount = notificationPanel.querySelector('.site-comment-notifications-minimized-count');
        if (minimizedCount) {
            minimizedCount.textContent = String(notificationList.querySelectorAll('[data-comment-id]').length);
        }

        /*
         * Do NOT advance the seen-comment cookie merely because the panel was
         * rendered. Unread notices persist until the reader follows one or
         * explicitly marks them read.
         */
    }

    async function establishBaseline() {
        const data = await fetchNotifications(0);
        if (currentSeen() === 0 && Number(data.latest_id) > 0) {
            rememberSeen(Number(data.latest_id));
        }
    }

    async function poll() {
        try {
            const seen = currentSeen();
            if (seen <= 0) {
                await establishBaseline();
                return;
            }

            const data = await fetchNotifications(seen);
            if (Array.isArray(data.comments) && data.comments.length) {
                appendNotifications(data.comments);
            }
        } catch (error) {
            console.error('Reader comment notifications unavailable:', error);
        }
    }

    function startNotifications() {
        if (pollTimer) {
            return;
        }

        poll();
        pollTimer = window.setInterval(poll, POLL_MS);
    }

    function showCookieBanner() {
        if (document.querySelector('.site-cookie-banner')) {
            return;
        }

        const banner = document.createElement('aside');
        banner.className = 'site-cookie-banner';
        banner.setAttribute('aria-label', 'Cookie preference');
        banner.innerHTML = `
            <button type="button" class="site-cookie-banner-close" aria-label="Dismiss cookie notice">&times;</button>
            <div class="site-cookie-banner-copy">
                <strong>Reader comment cookie</strong>
                <span>This site can use one optional first-party cookie to remember which new reader comments this browser has seen. It stores only the last seen comment number, not personal information.</span>
                <a href="/legal/section-cookie-policy.php" data-legal-modal="cookies">Cookie Policy</a>
            </div>
            <div class="site-cookie-banner-actions">
                <button type="button" class="site-cookie-reject">Reject</button>
                <button type="button" class="site-cookie-accept">Accept</button>
            </div>
        `;

        document.body.appendChild(banner);

        banner.querySelector('.site-cookie-accept').addEventListener('click', async () => {
            setCookie(CONSENT_COOKIE, 'accept', 60 * 60 * 24 * 365);
            try {
                await establishBaseline();
            } catch (error) {
                console.error('Unable to establish reader-comment baseline:', error);
            }
            banner.remove();
            startNotifications();
        });

        banner.querySelector('.site-cookie-reject').addEventListener('click', async () => {
            setCookie(CONSENT_COOKIE, 'reject', 60 * 60 * 24 * 365);
            deleteCookie(SEEN_COOKIE);
            try {
                const data = await fetchNotifications(0);
                inMemorySeen = Number(data.latest_id) || 0;
            } catch (error) {
                console.error('Unable to establish session notification baseline:', error);
            }
            banner.remove();
            startNotifications();
        });

        banner.querySelector('.site-cookie-banner-close').addEventListener('click', () => {
            banner.remove();
        });
    }

    async function boot() {
        const choice = cookieChoice();

        if (choice === 'accept') {
            startNotifications();
            return;
        }

        if (choice === 'reject') {
            deleteCookie(SEEN_COOKIE);
            try {
                const data = await fetchNotifications(0);
                inMemorySeen = Number(data.latest_id) || 0;
            } catch (error) {
                console.error('Unable to establish session notification baseline:', error);
            }
            startNotifications();
            return;
        }

        showCookieBanner();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, {once: true});
    } else {
        boot();
    }
})();
