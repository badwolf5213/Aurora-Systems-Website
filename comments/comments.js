(() => {
    'use strict';

    const reader = document.querySelector('.commentable-reader');
    if (!reader) {
        return;
    }

    const book = reader.dataset.commentBook;
    const section = reader.dataset.commentSection;
    const paragraphs = [...reader.querySelectorAll('p[data-comment-key]')];

    function manuscriptSelectionActive() {
        const selection = window.getSelection();
        if (!selection || selection.rangeCount === 0) {
            return false;
        }

        const node = selection.anchorNode;
        return !!node && reader.contains(node.nodeType === Node.ELEMENT_NODE ? node : node.parentElement);
    }

    function protectChapterText() {
        reader.classList.add('chapter-copy-protected');
        reader.setAttribute('data-copy-protected', 'true');

        ['copy', 'cut', 'dragstart'].forEach((eventName) => {
            reader.addEventListener(eventName, (event) => {
                event.preventDefault();
            });
        });

        reader.addEventListener('selectstart', (event) => {
            if (event.target.closest('button, a, input, textarea, select, option, label')) {
                return;
            }
            event.preventDefault();
        });

        reader.addEventListener('contextmenu', (event) => {
            if (event.target.closest('button, a, input, textarea, select, option, label')) {
                return;
            }
            event.preventDefault();
        });

        document.addEventListener('keydown', (event) => {
            if (!(event.ctrlKey || event.metaKey)) {
                return;
            }

            const key = event.key.toLowerCase();
            const activeInsideReader = reader.contains(document.activeElement);
            const selectionInsideReader = manuscriptSelectionActive();

            if (
                (activeInsideReader || selectionInsideReader)
                && ['a', 'c', 'x', 's', 'p'].includes(key)
            ) {
                event.preventDefault();
            }
        });

        const watermark = document.createElement('div');
        watermark.className = 'chapter-copy-watermark';
        watermark.setAttribute('aria-hidden', 'true');

        for (let i = 0; i < 18; i += 1) {
            const mark = document.createElement('span');
            mark.textContent = 'SCARS OF ORDER • ARC • © SONJA M. THOMAS';
            watermark.appendChild(mark);
        }

        reader.appendChild(watermark);
    }

    let status = null;
    let activeParagraph = null;
    let activeParentId = null;

    const COMMENT_HELP_COOLDOWN_MS = 15000;
    const COMMENT_HELP_HOVER_DELAY_MS = 650;
    let lastCommentHelpShownAt = 0;
    let commentHelpTimer = null;
    let activeCommentHelpTip = null;

    protectChapterText();

    const drawer = document.createElement('aside');
    drawer.className = 'comments-drawer';
    drawer.setAttribute('aria-label', 'Reader comments');
    drawer.innerHTML = `
        <div class="comments-drawer-header">
            <h3>Reader Comments</h3>
            <button type="button" class="comments-close" aria-label="Close comments">Close</button>
        </div>
        <div class="comments-context"></div>
        <div class="comments-panel"></div>
    `;
    document.body.appendChild(drawer);

    const termsModal = document.createElement('div');
    termsModal.className = 'comments-terms-modal';
    termsModal.setAttribute('aria-hidden', 'true');
    termsModal.innerHTML = `
        <div class="comments-terms-modal-backdrop"></div>
        <section class="comments-terms-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="comments-terms-modal-title">
            <div class="comments-terms-modal-header">
                <h3 id="comments-terms-modal-title">Reader Comment Terms</h3>
                <button type="button" class="comments-terms-modal-close" aria-label="Close terms">Close</button>
            </div>
            <div class="comments-terms-modal-body">
                <p class="comments-status">Loading terms...</p>
            </div>
        </section>
    `;
    document.body.appendChild(termsModal);

    const termsModalBody = termsModal.querySelector('.comments-terms-modal-body');
    const termsModalClose = termsModal.querySelector('.comments-terms-modal-close');
    const termsModalBackdrop = termsModal.querySelector('.comments-terms-modal-backdrop');
    let termsLoaded = false;

    async function openTermsModal() {
        termsModal.classList.add('is-open');
        termsModal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('comments-modal-open');

        if (!termsLoaded) {
            try {
                const response = await fetch('/comments/terms.php', {credentials: 'same-origin'});
                const html = await response.text();

                if (!response.ok) {
                    throw new Error(`Unable to load terms (HTTP ${response.status}).`);
                }

                const parsed = new DOMParser().parseFromString(html, 'text/html');
                const termsMain = parsed.querySelector('.site-main');

                if (!termsMain) {
                    throw new Error('Unable to read the terms page.');
                }

                termsModalBody.innerHTML = termsMain.innerHTML;
                termsLoaded = true;
            } catch (error) {
                termsModalBody.innerHTML = '';
                const message = document.createElement('p');
                message.className = 'comments-status';
                message.textContent = error.message;
                termsModalBody.appendChild(message);
            }
        }

        termsModalClose.focus();
    }

    function closeTermsModal() {
        termsModal.classList.remove('is-open');
        termsModal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('comments-modal-open');
    }

    termsModalClose.addEventListener('click', closeTermsModal);
    termsModalBackdrop.addEventListener('click', closeTermsModal);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && termsModal.classList.contains('is-open')) {
            closeTermsModal();
        }
    });

    const context = drawer.querySelector('.comments-context');
    const panel = drawer.querySelector('.comments-panel');
    drawer.querySelector('.comments-close').addEventListener('click', closeDrawer);

    function closeDrawer() {
        drawer.classList.remove('is-open');
        activeParagraph = null;
        activeParentId = null;
    }


    function makeRoleBadge(role, label) {
        const safeRole = ['author', 'admin', 'moderator', 'collaborator', 'reader'].includes(role)
            ? role
            : 'reader';
        const safeLabel = label || safeRole.charAt(0).toUpperCase() + safeRole.slice(1);

        const badge = document.createElement('span');
        badge.className = `comment-role-badge is-${safeRole}`;
        badge.setAttribute('aria-label', safeLabel);
        badge.setAttribute('data-role-label', safeLabel);
        badge.setAttribute('tabindex', '0');

        const svgByRole = {
            author: `
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M20.4 3.6c-3.7-.7-7 .2-9.3 2.6C8.9 8.4 7.8 11.5 8 15l-4.2 4.2 1 1L9 16c3.5.2 6.6-.9 8.8-3.1 2.4-2.4 3.3-5.6 2.6-9.3Z"/>
                    <path d="M7.8 16.2 15.8 8.2"/>
                </svg>`,
            admin: `
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M12 2.8 19 5.6v5.8c0 4.4-2.7 7.8-7 9.8-4.3-2-7-5.4-7-9.8V5.6L12 2.8Z"/>
                    <path d="m12 7 1.15 2.35 2.6.38-1.88 1.83.44 2.59L12 12.93l-2.31 1.22.44-2.59-1.88-1.83 2.6-.38L12 7Z"/>
                </svg>`,
            moderator: `
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M12 3 18.5 5.6v5.3c0 4-2.5 7-6.5 8.9-4-1.9-6.5-4.9-6.5-8.9V5.6L12 3Z"/>
                    <path d="M9 14.8 15.7 8.1"/>
                    <path d="m14.2 7.6 2.2-1.1-1.1 2.2"/>
                    <path d="m8.2 15.6-1.4 1.4"/>
                </svg>`,
            collaborator: `
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M9.7 14.3 7.9 16.1a3.1 3.1 0 0 1-4.4-4.4l3-3a3.1 3.1 0 0 1 4.4 0"/>
                    <path d="m14.3 9.7 1.8-1.8a3.1 3.1 0 1 1 4.4 4.4l-3 3a3.1 3.1 0 0 1-4.4 0"/>
                    <path d="m8.7 15.3 6.6-6.6"/>
                </svg>`,
            reader: `
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M3.5 5.5c3.4-.8 6-.2 8.5 1.7v11c-2.5-1.9-5.1-2.5-8.5-1.7v-11Z"/>
                    <path d="M20.5 5.5c-3.4-.8-6-.2-8.5 1.7v11c2.5-1.9 5.1-2.5 8.5-1.7v-11Z"/>
                </svg>`
        };

        badge.innerHTML = svgByRole[safeRole];
        return badge;
    }

    function currentReturnUrl() {
        return window.location.pathname + window.location.search + window.location.hash;
    }

    async function getJSON(url) {
        const response = await fetch(url, {credentials: 'same-origin'});
        const raw = await response.text();
        let data;

        try {
            data = JSON.parse(raw);
        } catch {
            throw new Error(`Comment backend returned HTTP ${response.status} instead of JSON.`);
        }

        if (!response.ok || !data.ok) {
            throw new Error(data.error || 'Request failed.');
        }
        return data;
    }

    async function postForm(action, values = {}) {
        const body = new URLSearchParams({action, ...values});
        const response = await fetch('/comments/api.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-CSRF-Token': status?.csrf || ''
            },
            body
        });
        const raw = await response.text();
        let data;

        try {
            data = JSON.parse(raw);
        } catch {
            throw new Error(`Comment backend returned HTTP ${response.status} instead of JSON.`);
        }

        if (!response.ok || !data.ok) {
            throw new Error(data.error || 'Request failed.');
        }
        return data;
    }

    async function refreshStatus() {
        status = await getJSON('/comments/api.php?action=status');
    }

    async function refreshCounts() {
        const data = await getJSON(
            `/comments/api.php?action=counts&book=${encodeURIComponent(book)}&section=${encodeURIComponent(section)}`
        );

        paragraphs.forEach((p) => {
            const button = p.querySelector('.inline-comment-marker');
            if (!button) return;

            const count = data.counts[p.dataset.commentKey] || 0;
            button.textContent = count > 0 ? `💬 ${count}` : '💬';
            button.classList.toggle('has-comments', count > 0);
            button.setAttribute(
                'aria-label',
                count > 0 ? `${count} comments on this paragraph` : 'Comment on this paragraph'
            );
        });
    }


    function closeCommentHelpTip() {
        if (commentHelpTimer) {
            window.clearTimeout(commentHelpTimer);
            commentHelpTimer = null;
        }

        if (activeCommentHelpTip) {
            activeCommentHelpTip.remove();
            activeCommentHelpTip = null;
        }
    }

    function openCommentSystemHelpModal() {
        closeCommentHelpTip();

        const existing = document.querySelector('.comment-system-help-modal');
        if (existing) {
            existing.remove();
        }

        const modal = document.createElement('div');
        modal.className = 'comment-system-help-modal';
        modal.setAttribute('aria-hidden', 'false');
        modal.innerHTML = `
            <div class="comment-system-help-backdrop"></div>
            <section class="comment-system-help-dialog" role="dialog" aria-modal="true" aria-labelledby="comment-system-help-title">
                <div class="comment-system-help-header">
                    <h3 id="comment-system-help-title">Reader Comment System</h3>
                    <button type="button" class="comment-system-help-close" aria-label="Close comment system help">Close</button>
                </div>
                <div class="comment-system-help-body">
                    <p>The comment icon beside a paragraph opens reader feedback attached specifically to that paragraph.</p>
                    <p>Readers can flag feedback as Typo, Grammar, Inaccurate, Continuity, Clarity, Pacing, Character, Worldbuilding, Suggestion, Question, Kudos!, or General.</p>
                    <p>Comments can be upvoted or downvoted so several readers can show that they noticed the same issue without posting a pile of “+1” or “ditto” replies.</p>
                    <p>Signed-in readers can reply to comments and manage their own comments. Moderators can hide or unhide questionable comments for Author/Admin review.</p>
                    <p>The system is intended for ARC feedback: catch problems, clarify confusing passages, identify continuity issues, suggest improvements, or point out something that worked especially well.</p>
                </div>
            </section>
        `;

        document.body.appendChild(modal);

        const close = () => modal.remove();
        modal.querySelector('.comment-system-help-close').addEventListener('click', close);
        modal.querySelector('.comment-system-help-backdrop').addEventListener('click', close);

        const escapeHandler = (event) => {
            if (event.key === 'Escape') {
                document.removeEventListener('keydown', escapeHandler);
                close();
            }
        };
        document.addEventListener('keydown', escapeHandler);

        modal.querySelector('.comment-system-help-close').focus();
    }

    function showCommentHelpTip(button) {
        const now = Date.now();
        if (now - lastCommentHelpShownAt < COMMENT_HELP_COOLDOWN_MS) {
            return;
        }

        closeCommentHelpTip();
        lastCommentHelpShownAt = now;

        const tip = document.createElement('div');
        tip.className = 'inline-comment-help-tip';
        tip.innerHTML = `
            <strong>Reader comments</strong>
            <span>This icon opens feedback attached to this paragraph.</span>
            <button type="button" class="inline-comment-help-more">How the comment system works</button>
        `;

        document.body.appendChild(tip);
        activeCommentHelpTip = tip;

        const rect = button.getBoundingClientRect();
        const tipRect = tip.getBoundingClientRect();
        const left = Math.min(
            window.innerWidth - tipRect.width - 12,
            Math.max(12, rect.left + window.scrollX - 6)
        );
        const top = rect.bottom + window.scrollY + 8;

        tip.style.left = `${left}px`;
        tip.style.top = `${top}px`;

        tip.querySelector('.inline-comment-help-more')
            .addEventListener('click', openCommentSystemHelpModal);
    }

    function scheduleCommentHelpTip(button) {
        closeCommentHelpTip();

        const now = Date.now();
        if (now - lastCommentHelpShownAt < COMMENT_HELP_COOLDOWN_MS) {
            return;
        }

        commentHelpTimer = window.setTimeout(() => {
            commentHelpTimer = null;
            showCommentHelpTip(button);
        }, COMMENT_HELP_HOVER_DELAY_MS);
    }

    function addMarkers() {
        paragraphs.forEach((p) => {
            if (p.querySelector('.inline-comment-marker')) return;

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'inline-comment-marker';
            button.textContent = '💬';
            button.setAttribute('aria-label', 'Reader comments for this paragraph');
            button.addEventListener('mouseenter', () => scheduleCommentHelpTip(button));
            button.addEventListener('mouseleave', () => {
                if (commentHelpTimer) {
                    window.clearTimeout(commentHelpTimer);
                    commentHelpTimer = null;
                }
            });
            button.addEventListener('focus', () => scheduleCommentHelpTip(button));
            button.addEventListener('blur', () => {
                if (commentHelpTimer) {
                    window.clearTimeout(commentHelpTimer);
                    commentHelpTimer = null;
                }
            });
            button.addEventListener('click', () => {
                closeCommentHelpTip();
                openParagraph(p);
            });
            p.appendChild(button);
        });
    }

    async function openParagraph(p) {
        activeParagraph = p;
        activeParentId = null;

        const preview = p.cloneNode(true);
        preview.querySelectorAll('.inline-comment-marker').forEach((node) => node.remove());
        const previewText = (preview.textContent || '').trim();
        context.textContent = previewText.length > 240 ? previewText.slice(0, 237) + '...' : previewText;

        drawer.classList.add('is-open');
        panel.innerHTML = '<p class="comments-status">Loading comments...</p>';

        try {
            await refreshStatus();
            await renderPanel();
        } catch (error) {
            panel.innerHTML = `<p class="comments-status"></p>`;
            panel.querySelector('p').textContent = error.message;
        }
    }


    function openControlPanelModal() {
        const existing = document.querySelector('.comments-control-panel-modal');
        if (existing) {
            existing.remove();
        }

        const modal = document.createElement('div');
        modal.className = 'comments-control-panel-modal';
        modal.setAttribute('aria-hidden', 'false');

        modal.innerHTML = `
            <div class="comments-control-panel-backdrop"></div>
            <section
                class="comments-control-panel-dialog"
                role="dialog"
                aria-modal="true"
                aria-labelledby="comments-control-panel-title"
            >
                <div class="comments-control-panel-header">
                    <h2 id="comments-control-panel-title">Reader Control Panel</h2>
                    <button
                        type="button"
                        class="comments-control-panel-close"
                        aria-label="Close reader control panel"
                    >Close</button>
                </div>
                <div class="comments-control-panel-frame-wrap">
                    <iframe
                        class="comments-control-panel-frame"
                        src="/comments/control-panel.php?embed=1"
                        title="Reader Control Panel"
                    ></iframe>
                </div>
            </section>
        `;

        document.body.appendChild(modal);

        const closeButton = modal.querySelector('.comments-control-panel-close');
        const backdrop = modal.querySelector('.comments-control-panel-backdrop');

        const closeModal = () => {
            document.removeEventListener('keydown', escapeHandler);
            modal.remove();
        };

        const escapeHandler = (event) => {
            if (event.key === 'Escape') {
                closeModal();
            }
        };

        closeButton.addEventListener('click', closeModal);
        backdrop.addEventListener('click', closeModal);
        document.addEventListener('keydown', escapeHandler);
        closeButton.focus();
    }

    async function renderPanel() {
        if (!activeParagraph) return;

        const paragraphKey = activeParagraph.dataset.commentKey;
        const data = await getJSON(
            `/comments/api.php?action=list&book=${encodeURIComponent(book)}&section=${encodeURIComponent(section)}&paragraph=${encodeURIComponent(paragraphKey)}`
        );

        panel.innerHTML = '';

        if (!status.authenticated) {
            const loginBlock = document.createElement('div');
            loginBlock.className = 'comments-terms-box';
            loginBlock.innerHTML = `
                <p><strong>Before signing in or creating an account:</strong> agree to the Reader Comment Terms and behavior rules.</p>
                <p><button type="button" class="comments-terms-link">Read the terms</button></p>
                <label>
                    <input type="checkbox" class="prelogin-terms-checkbox">
                    I agree to the terms and behavior rules.
                </label>
                <div class="local-auth-tabs">
                    <button type="button" class="comment-action-button is-active" data-local-auth-tab="login">Sign in</button>
                    <button type="button" class="comment-action-button" data-local-auth-tab="register" disabled aria-disabled="true">Create account</button>
                    <button type="button" class="comment-action-button" data-local-auth-tab="recover">Forgot password</button>
                </div>
                <div class="local-auth-view"></div>
            `;

            const checkbox = loginBlock.querySelector('.prelogin-terms-checkbox');
            const authView = loginBlock.querySelector('.local-auth-view');
            const tabs = [...loginBlock.querySelectorAll('[data-local-auth-tab]')];
            const createAccountTab = loginBlock.querySelector('[data-local-auth-tab="register"]');
            loginBlock.querySelector('.comments-terms-link').addEventListener('click', openTermsModal);

            function updateCreateAccountTabState() {
                const allowed = checkbox.checked;
                createAccountTab.disabled = !allowed;
                createAccountTab.setAttribute('aria-disabled', allowed ? 'false' : 'true');

                if (!allowed && createAccountTab.classList.contains('is-active')) {
                    const signInTab = loginBlock.querySelector('[data-local-auth-tab="login"]');
                    if (signInTab) {
                        signInTab.click();
                    }
                }
            }

            checkbox.addEventListener('change', updateCreateAccountTabState);
            updateCreateAccountTabState();

            async function localAuthPost(action, values) {
                const body = new URLSearchParams({action, ...values});
                const response = await fetch('/auth/local.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                        'X-CSRF-Token': status?.csrf || ''
                    },
                    body
                });
                const raw = await response.text();
                let data;
                try {
                    data = JSON.parse(raw);
                } catch {
                    throw new Error(`Reader authentication returned HTTP ${response.status} instead of JSON.`);
                }
                if (!response.ok || !data.ok) {
                    throw new Error(data.error || 'Authentication failed.');
                }
                return data;
            }

            function waitForRecaptchaRenderer(timeoutMs = 15000) {
                return new Promise((resolve, reject) => {
                    const started = Date.now();
                    const check = () => {
                        if (window.grecaptcha && typeof window.grecaptcha.render === 'function') {
                            resolve(window.grecaptcha);
                            return;
                        }
                        if (Date.now() - started >= timeoutMs) {
                            reject(new Error('CAPTCHA loaded, but the reCAPTCHA renderer never became available. Reload the page and try again.'));
                            return;
                        }
                        window.setTimeout(check, 50);
                    };
                    check();
                });
            }

            function ensureRecaptchaScript() {
                if (window.grecaptcha && typeof window.grecaptcha.render === 'function') {
                    return Promise.resolve(window.grecaptcha);
                }

                if (window.dcRecaptchaLoadPromise) {
                    return window.dcRecaptchaLoadPromise;
                }

                window.dcRecaptchaLoadPromise = new Promise((resolve, reject) => {
                    const callbackName = 'dcRecaptchaLoaded';
                    const timeout = window.setTimeout(() => {
                        reject(new Error('CAPTCHA did not load. If a browser privacy/ad blocker is active, allow www.google.com and www.gstatic.com for this site and reload.'));
                    }, 15000);

                    const finish = async () => {
                        try {
                            const recaptcha = await waitForRecaptchaRenderer(5000);
                            window.clearTimeout(timeout);
                            resolve(recaptcha);
                        } catch (error) {
                            window.clearTimeout(timeout);
                            reject(error);
                        }
                    };

                    window[callbackName] = finish;

                    const existing = document.querySelector('script[data-dc-recaptcha]');
                    if (existing) {
                        finish();
                        return;
                    }

                    const script = document.createElement('script');
                    script.src = 'https://www.google.com/recaptcha/api.js?onload=' + callbackName + '&render=explicit';
                    script.async = true;
                    script.defer = true;
                    script.dataset.dcRecaptcha = '1';
                    script.addEventListener('error', () => {
                        window.clearTimeout(timeout);
                        reject(new Error('Unable to load CAPTCHA from Google. If a browser privacy/ad blocker is active, allow www.google.com and www.gstatic.com for this site and reload.'));
                    }, {once: true});
                    document.head.appendChild(script);
                }).catch((error) => {
                    window.dcRecaptchaLoadPromise = null;
                    throw error;
                });

                return window.dcRecaptchaLoadPromise;
            }

            async function renderCaptcha(container) {
                if (!status.local_auth?.recaptcha_configured) {
                    container.innerHTML = '<p class="comments-status">Reader registration CAPTCHA is not configured yet.</p>';
                    return null;
                }

                container.innerHTML = '<p class="comments-status">Loading CAPTCHA...</p>';
                const recaptcha = await ensureRecaptchaScript();
                container.innerHTML = '';

                const widgetId = recaptcha.render(container, {
                    sitekey: status.local_auth.recaptcha_site_key
                });

                if (widgetId === null || widgetId === undefined) {
                    throw new Error('CAPTCHA could not be rendered. Reload the page and try again.');
                }

                return widgetId;
            }

            function showRecoveryCode(code, heading = 'Save your recovery code') {
                const modal = document.createElement('div');
                modal.className = 'comments-recovery-modal is-open';
                modal.innerHTML = `
                    <div class="comments-terms-modal-backdrop"></div>
                    <section class="comments-recovery-dialog" role="dialog" aria-modal="true">
                        <div class="comments-terms-modal-header">
                            <h3>${heading}</h3>
                            <button type="button" class="comments-recovery-close">Close</button>
                        </div>
                        <div class="comments-recovery-body">
                            <p>This code is the only self-service way to reset your password. Save it somewhere safe.</p>
                            <code class="comments-recovery-code"></code>
                            <div class="comments-form-actions">
                                <button type="button" class="comment-submit-button comments-recovery-copy">Copy recovery code</button>
                            </div>
                        </div>
                    </section>
                `;
                modal.querySelector('.comments-recovery-code').textContent = code;
                const close = () => modal.remove();
                modal.querySelector('.comments-recovery-close').addEventListener('click', close);
                modal.querySelector('.comments-terms-modal-backdrop').addEventListener('click', close);
                modal.querySelector('.comments-recovery-copy').addEventListener('click', async () => {
                    await navigator.clipboard.writeText(code);
                    modal.querySelector('.comments-recovery-copy').textContent = 'Copied';
                });
                document.body.appendChild(modal);
            }

            async function renderAuthView(mode) {
                tabs.forEach((tab) => tab.classList.toggle('is-active', tab.dataset.localAuthTab === mode));
                authView.innerHTML = '';

                if (mode === 'login') {
                    authView.innerHTML = `
                        <form class="local-auth-form">
                            <label>Username
                                <span class="local-auth-field-wrap">
                                    <input name="username" autocomplete="username" required maxlength="32">
                                    <span class="local-auth-field-state" data-field-state="username" aria-live="polite"></span>
                                </span>
                            </label>
                            <label>Password<input type="password" name="password" autocomplete="current-password" required maxlength="200"></label>
                            <div class="comments-form-actions"><button type="submit" class="comment-submit-button">Sign in</button></div>
                            <p class="comments-status"></p>
                        </form>
                    `;
                    const form = authView.querySelector('form');
                    form.addEventListener('submit', async (event) => {
                        event.preventDefault();
                        const message = form.querySelector('.comments-status');
                        if (!checkbox.checked) {
                            message.textContent = 'Check the agreement box first.';
                            return;
                        }
                        message.textContent = 'Signing in...';
                        try {
                            await localAuthPost('login', {
                                username: form.username.value,
                                password: form.password.value
                            });
                            await refreshStatus();
                            await renderPanel();
                        } catch (error) {
                            message.textContent = error.message;
                        }
                    });
                    return;
                }

                if (mode === 'register') {
                    authView.innerHTML = `
                        <form class="local-auth-form">
                            <label>Display name
                                <span class="local-auth-field-wrap">
                                    <input name="display_name" autocomplete="nickname" required maxlength="60">
                                    <span class="local-auth-field-state" data-field-state="display_name" aria-hidden="true"></span>
                                </span>
                                <span class="local-auth-field-message" data-field-message="display_name" aria-live="polite"></span>
                            </label>
                            <label>Username
                                <span class="local-auth-field-wrap">
                                    <input name="username" autocomplete="username" required maxlength="32">
                                    <span class="local-auth-field-state" data-field-state="username" aria-hidden="true"></span>
                                </span>
                                <span class="local-auth-field-message" data-field-message="username" aria-live="polite"></span>
                            </label>
                            <label>Password
                                <span class="local-auth-field-wrap">
                                    <input type="password" name="password" autocomplete="new-password" required minlength="8" maxlength="200" aria-describedby="password-requirements password-message">
                                    <span class="local-auth-field-state" data-field-state="password" aria-hidden="true"></span>
                                </span>
                                <span id="password-requirements" class="local-auth-password-requirements">8-200 characters, with at least 1 capital letter and 1 special character.</span>
                                <span id="password-message" class="local-auth-field-message" data-field-message="password" aria-live="polite"></span>
                            </label>
                            <label>Confirm password
                                <span class="local-auth-field-wrap">
                                    <input type="password" name="password_confirm" autocomplete="new-password" required minlength="8" maxlength="200" aria-describedby="password-confirm-message">
                                    <span class="local-auth-field-state" data-field-state="password_confirm" aria-hidden="true"></span>
                                </span>
                                <span id="password-confirm-message" class="local-auth-field-message" data-field-message="password_confirm" aria-live="polite"></span>
                            </label>

                            <fieldset class="local-auth-referral">
                                <legend>How did you hear about the book: <span class="optional-note">(optional)</span></legend>
                                <label><input type="radio" name="referral_source" value="facebook"> Facebook Post</label>
                                <label><input type="radio" name="referral_source" value="word_of_mouth"> Word of Mouth</label>
                                <label><input type="radio" name="referral_source" value="search_engine"> Search Engine</label>
                                <label><input type="radio" name="referral_source" value="other"> Other</label>
                                <label class="local-auth-referral-other" hidden>
                                    Other:
                                    <input name="referral_other" maxlength="200" autocomplete="off">
                                </label>
                            </fieldset>

                            <div class="local-auth-captcha"></div>
                            <div class="comments-form-actions"><button type="submit" class="comment-submit-button" disabled>Create reader account</button></div>
                            <p class="comments-status"></p>
                        </form>
                    `;
                    const form = authView.querySelector('form');
                    const message = form.querySelector('.comments-status');
                    const createButton = form.querySelector('button[type="submit"]');
                    const referralOtherWrap = form.querySelector('.local-auth-referral-other');
                    const referralOtherInput = form.querySelector('input[name="referral_other"]');
                    const referralRadios = [...form.querySelectorAll('input[name="referral_source"]')];
                    const displayNameInput = form.querySelector('input[name="display_name"]');
                    const usernameInput = form.querySelector('input[name="username"]');
                    const passwordInput = form.querySelector('input[name="password"]');
                    const passwordConfirmInput = form.querySelector('input[name="password_confirm"]');
                    const displayNameState = form.querySelector('[data-field-state="display_name"]');
                    const usernameState = form.querySelector('[data-field-state="username"]');
                    const passwordState = form.querySelector('[data-field-state="password"]');
                    const passwordConfirmState = form.querySelector('[data-field-state="password_confirm"]');
                    let captchaId = null;
                    const fieldValidity = {
                        display_name: false,
                        username: false,
                        password: false,
                        password_confirm: false
                    };

                    const identityKey = (value) =>
                        String(value || '').toLowerCase().trim().replace(/[^a-z0-9]+/g, '');

                    const protectedUsernameReason = (value) => {
                        const key = identityKey(value);
                        if (!key) return '';

                        const protectedSonja =
                            key.startsWith('sonja')
                            && (
                                key === 'sonja'
                                || key.includes('michelle')
                                || key.includes('michele')
                                || key.includes('thomas')
                            );

                        const protectedNikki =
                            (key.startsWith('nikki') || key.startsWith('nicole'))
                            && (
                                key === 'nikki'
                                || key.includes('lyn')
                                || key.includes('dunlap')
                            );

                        return protectedSonja || protectedNikki
                            ? 'That username is reserved.'
                            : '';
                    };

                    const protectedDisplayNameReason = (value) => {
                        const key = identityKey(value);
                        if (!key) return '';

                        const protectedSonja =
                            key.startsWith('sonja')
                            && (
                                key === 'sonjamichelle'
                                || key === 'sonjamichele'
                                || key.includes('thomas')
                            );

                        const protectedNikki =
                            (key.startsWith('nikki') || key.startsWith('nicole'))
                            && (
                                key === 'nikkilyn'
                                || key.includes('nikkilyn')
                                || key.includes('nicolelyn')
                                || key.includes('dunlap')
                            );

                        return protectedSonja || protectedNikki
                            ? 'That display name is reserved.'
                            : '';
                    };

                    const setFieldState = (input, stateEl, result) => {
                        if (!stateEl) {
                            throw new Error(`Missing validation state element for ${input.name}`);
                        }

                        const messageEl = form.querySelector(`[data-field-message="${input.name}"]`);
                        stateEl.classList.remove('is-good', 'is-bad', 'is-checking');

                        if (result === 'checking') {
                            stateEl.textContent = '…';
                            stateEl.title = 'Checking';
                            stateEl.classList.add('is-checking');
                            if (messageEl) {
                                messageEl.textContent = '';
                                messageEl.classList.remove('is-good', 'is-bad');
                            }
                            return;
                        }

                        if (result.valid) {
                            stateEl.textContent = '✓';
                            stateEl.title = result.message || 'Available';
                            stateEl.classList.add('is-good');
                            input.setAttribute('aria-invalid', 'false');
                            if (messageEl) {
                                messageEl.textContent = '';
                                messageEl.classList.remove('is-good', 'is-bad');
                            }
                        } else {
                            stateEl.textContent = '✕';
                            stateEl.title = result.message || 'Not available';
                            stateEl.classList.add('is-bad');
                            input.setAttribute('aria-invalid', 'true');
                            if (messageEl) {
                                messageEl.textContent = result.message || 'Not available';
                                messageEl.classList.remove('is-good');
                                messageEl.classList.add('is-bad');
                            }
                        }
                    };

                    const validateRegistrationField = async (field, input, stateEl) => {
                        const value = input.value.trim();
                        if (!value) {
                            fieldValidity[field] = false;
                            stateEl.textContent = '';
                            stateEl.classList.remove('is-good', 'is-bad', 'is-checking');
                            updateCreateButton();
                            return;
                        }

                        const protectedReason = field === 'username'
                            ? protectedUsernameReason(value)
                            : protectedDisplayNameReason(value);

                        if (protectedReason) {
                            fieldValidity[field] = false;
                            setFieldState(input, stateEl, {
                                valid: false,
                                message: protectedReason
                            });
                            updateCreateButton();
                            return;
                        }

                        setFieldState(input, stateEl, 'checking');

                        try {
                            const result = await localAuthPost('validate_registration_field', {
                                field,
                                value
                            });
                            fieldValidity[field] = Boolean(result.valid);
                            setFieldState(input, stateEl, result);
                        } catch (error) {
                            fieldValidity[field] = false;
                            setFieldState(input, stateEl, {
                                valid: false,
                                message: error.message
                            });
                        }

                        updateCreateButton();
                    };

                    displayNameInput.addEventListener('blur', () => {
                        void validateRegistrationField('display_name', displayNameInput, displayNameState);
                    });
                    displayNameInput.addEventListener('change', () => {
                        void validateRegistrationField('display_name', displayNameInput, displayNameState);
                    });
                    usernameInput.addEventListener('blur', () => {
                        void validateRegistrationField('username', usernameInput, usernameState);
                    });
                    usernameInput.addEventListener('change', () => {
                        void validateRegistrationField('username', usernameInput, usernameState);
                    });

                    displayNameInput.addEventListener('input', () => {
                        fieldValidity.display_name = false;
                        const protectedReason = protectedDisplayNameReason(displayNameInput.value);

                        if (protectedReason) {
                            setFieldState(displayNameInput, displayNameState, {
                                valid: false,
                                message: protectedReason
                            });
                        } else {
                            displayNameState.textContent = '';
                            displayNameState.title = '';
                            displayNameState.classList.remove('is-good', 'is-bad', 'is-checking');
                            const displayMessage = form.querySelector('[data-field-message="display_name"]');
                            if (displayMessage) {
                                displayMessage.textContent = '';
                                displayMessage.classList.remove('is-good', 'is-bad');
                            }
                            displayNameInput.removeAttribute('aria-invalid');
                        }

                        updateCreateButton();
                    });
                    usernameInput.addEventListener('input', () => {
                        fieldValidity.username = false;
                        const protectedReason = protectedUsernameReason(usernameInput.value);

                        if (protectedReason) {
                            setFieldState(usernameInput, usernameState, {
                                valid: false,
                                message: protectedReason
                            });
                        } else {
                            usernameState.textContent = '';
                            usernameState.title = '';
                            usernameState.classList.remove('is-good', 'is-bad', 'is-checking');
                            const usernameMessage = form.querySelector('[data-field-message="username"]');
                            if (usernameMessage) {
                                usernameMessage.textContent = '';
                                usernameMessage.classList.remove('is-good', 'is-bad');
                            }
                            usernameInput.removeAttribute('aria-invalid');
                        }

                        updateCreateButton();
                    });

                    const passwordReason = (value) => {
                        if (value.length < 8 || value.length > 200) {
                            return 'Password must be 8-200 characters.';
                        }
                        if (!/[A-Z]/.test(value)) {
                            return 'Password must contain at least 1 capital letter.';
                        }
                        if (!/[^A-Za-z0-9]/.test(value)) {
                            return 'Password must contain at least 1 special character.';
                        }
                        return '';
                    };

                    const validatePassword = () => {
                        const reason = passwordReason(passwordInput.value);
                        fieldValidity.password = reason === '';
                        setFieldState(passwordInput, passwordState, {
                            valid: fieldValidity.password,
                            message: fieldValidity.password ? 'Password meets requirements.' : reason
                        });

                        if (passwordConfirmInput.value !== '') {
                            validatePasswordConfirm();
                        } else {
                            fieldValidity.password_confirm = false;
                        }
                        updateCreateButton();
                    };

                    const validatePasswordConfirm = () => {
                        let result;
                        if (passwordConfirmInput.value === '') {
                            fieldValidity.password_confirm = false;
                            result = {valid: false, message: 'Confirm your password.'};
                        } else if (!fieldValidity.password) {
                            fieldValidity.password_confirm = false;
                            result = {valid: false, message: 'Fix the password requirements first.'};
                        } else if (passwordConfirmInput.value !== passwordInput.value) {
                            fieldValidity.password_confirm = false;
                            result = {valid: false, message: 'Passwords do not match.'};
                        } else {
                            fieldValidity.password_confirm = true;
                            result = {valid: true, message: 'Passwords match.'};
                        }
                        setFieldState(passwordConfirmInput, passwordConfirmState, result);
                        updateCreateButton();
                    };

                    passwordInput.addEventListener('input', validatePassword);
                    passwordInput.addEventListener('blur', validatePassword);
                    passwordInput.addEventListener('change', validatePassword);
                    passwordConfirmInput.addEventListener('input', validatePasswordConfirm);
                    passwordConfirmInput.addEventListener('blur', validatePasswordConfirm);
                    passwordConfirmInput.addEventListener('change', validatePasswordConfirm);

                    referralRadios.forEach((radio) => {
                        radio.addEventListener('change', () => {
                            const showOther = radio.checked && radio.value === 'other';
                            const anyOther = referralRadios.some(
                                (item) => item.checked && item.value === 'other'
                            );
                            referralOtherWrap.hidden = !anyOther;
                            if (!anyOther) {
                                referralOtherInput.value = '';
                            } else if (showOther) {
                                referralOtherInput.focus();
                            }
                        });
                    });

                    const updateCreateButton = () => {
                        createButton.disabled =
                            !checkbox.checked
                            || captchaId === null
                            || !fieldValidity.display_name
                            || !fieldValidity.username
                            || !fieldValidity.password
                            || !fieldValidity.password_confirm;
                    };
                    checkbox.addEventListener('change', updateCreateButton);
                    updateCreateButton();

                    try {
                        captchaId = await renderCaptcha(form.querySelector('.local-auth-captcha'));
                        updateCreateButton();
                    } catch (error) {
                        message.textContent = error.message;
                        updateCreateButton();
                    }
                    form.addEventListener('submit', async (event) => {
                        event.preventDefault();

                        if (!fieldValidity.display_name) {
                            await validateRegistrationField(
                                'display_name',
                                displayNameInput,
                                displayNameState
                            );
                        }
                        if (!fieldValidity.username) {
                            await validateRegistrationField(
                                'username',
                                usernameInput,
                                usernameState
                            );
                        }
                        if (!fieldValidity.display_name || !fieldValidity.username) {
                            message.textContent = 'Fix the marked account fields first.';
                            return;
                        }
                        validatePassword();
                        validatePasswordConfirm();
                        if (!fieldValidity.password || !fieldValidity.password_confirm) {
                            message.textContent = 'Fix the marked password fields first.';
                            return;
                        }

                        if (!checkbox.checked) {
                            message.textContent = 'Check the agreement box first.';
                            return;
                        }
                        if (form.password.value !== form.password_confirm.value) {
                            message.textContent = 'Passwords do not match.';
                            return;
                        }
                        const token = captchaId !== null && window.grecaptcha ? window.grecaptcha.getResponse(captchaId) : '';
                        message.textContent = 'Creating account...';
                        try {
                            const result = await localAuthPost('register', {
                                display_name: form.display_name.value,
                                username: form.username.value,
                                password: form.password.value,
                                terms_agree: '1',
                                recaptcha: token,
                                referral_source: form.querySelector('input[name="referral_source"]:checked')?.value || '',
                                referral_other: form.referral_other?.value || '',
                                browser_timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || ''
                            });
                            showRecoveryCode(result.recovery_code);
                            await refreshStatus();
                            await renderPanel();
                        } catch (error) {
                            message.textContent = error.message;
                            if (captchaId !== null && window.grecaptcha) window.grecaptcha.reset(captchaId);
                        }
                    });
                    return;
                }

                authView.innerHTML = `
                    <form class="local-auth-form">
                        <label>Username<input name="username" autocomplete="username" required maxlength="32"></label>
                        <label>Recovery code<input name="recovery_code" autocomplete="off" required maxlength="40"></label>
                        <label>New password<input type="password" name="new_password" autocomplete="new-password" required maxlength="200"></label>
                        <label>Confirm new password<input type="password" name="new_password_confirm" autocomplete="new-password" required maxlength="200"></label>
                        <div class="local-auth-captcha"></div>
                        <div class="comments-form-actions"><button type="submit" class="comment-submit-button">Reset password</button></div>
                        <p class="comments-status"></p>
                    </form>
                `;
                const form = authView.querySelector('form');
                const message = form.querySelector('.comments-status');
                let captchaId = null;
                try {
                    captchaId = await renderCaptcha(form.querySelector('.local-auth-captcha'));
                } catch (error) {
                    message.textContent = error.message;
                }
                form.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    if (!checkbox.checked) {
                        message.textContent = 'Check the agreement box first.';
                        return;
                    }
                    if (form.new_password.value !== form.new_password_confirm.value) {
                        message.textContent = 'Passwords do not match.';
                        return;
                    }
                    const token = captchaId !== null && window.grecaptcha ? window.grecaptcha.getResponse(captchaId) : '';
                    message.textContent = 'Resetting password...';
                    try {
                        const result = await localAuthPost('recover', {
                            username: form.username.value,
                            recovery_code: form.recovery_code.value,
                            new_password: form.new_password.value,
                            recaptcha: token
                        });
                        showRecoveryCode(result.recovery_code, 'Save your NEW recovery code');
                        await refreshStatus();
                        await renderPanel();
                    } catch (error) {
                        message.textContent = error.message;
                        if (captchaId !== null && window.grecaptcha) window.grecaptcha.reset(captchaId);
                    }
                });
            }

            tabs.forEach((tab) => tab.addEventListener('click', () => {
                if (tab.disabled || tab.getAttribute('aria-disabled') === 'true') {
                    return;
                }
                renderAuthView(tab.dataset.localAuthTab);
            }));
            renderAuthView('login');
            panel.appendChild(loginBlock);
        } else {
            const signedIn = document.createElement('p');
            signedIn.className = 'comments-status';
            signedIn.appendChild(document.createTextNode(`Signed in as ${status.user.display_name}`));
            if (status.user.role_label) {
                signedIn.appendChild(document.createTextNode(' '));
                signedIn.appendChild(
                    makeRoleBadge(status.user.role, status.user.role_label)
                );
            }
            signedIn.appendChild(document.createTextNode('.'));
            panel.appendChild(signedIn);

            const accountLinks = document.createElement('div');
            accountLinks.className = 'comments-account-links';

            if (status.user?.provider === 'local') {
                const deleteAccount = document.createElement('button');
                deleteAccount.type = 'button';
                deleteAccount.className = 'comments-text-action comments-delete-account';
                deleteAccount.textContent = 'Delete my Reader Account';
                deleteAccount.addEventListener('click', () => {
                    const modal = document.createElement('div');
                    modal.className = 'comments-delete-modal';
                    modal.setAttribute('aria-hidden', 'false');
                    modal.innerHTML = `
                        <div class="comments-delete-modal-backdrop"></div>
                        <section class="comments-delete-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="comments-delete-modal-title">
                            <div class="comments-delete-modal-header">
                                <h3 id="comments-delete-modal-title">Delete Reader Account</h3>
                                <button type="button" class="comments-delete-modal-close" aria-label="Close delete account dialog">Close</button>
                            </div>
                            <div class="comments-delete-modal-body">
                                <p>Your account will be disabled immediately and held for 30 days before permanent deletion.</p>
                                <p>During that 30-day window, the site author or an administrator can restore it if you contact them.</p>
                            </div>
                            <div class="comments-delete-modal-actions">
                                <button type="button" class="comment-action-button comments-delete-cancel">Cancel</button>
                                <button type="button" class="comment-action-button comments-delete-confirm">Delete Account</button>
                            </div>
                        </section>
                    `;
                    document.body.appendChild(modal);

                    const closeButton = modal.querySelector('.comments-delete-modal-close');
                    const cancelButton = modal.querySelector('.comments-delete-cancel');
                    const confirmButton = modal.querySelector('.comments-delete-confirm');
                    const backdrop = modal.querySelector('.comments-delete-modal-backdrop');

                    const closeModal = () => {
                        modal.remove();
                        document.removeEventListener('keydown', escapeHandler);
                    };

                    const escapeHandler = (event) => {
                        if (event.key === 'Escape') {
                            closeModal();
                        }
                    };

                    closeButton.addEventListener('click', closeModal);
                    cancelButton.addEventListener('click', closeModal);
                    backdrop.addEventListener('click', closeModal);
                    document.addEventListener('keydown', escapeHandler);

                    confirmButton.addEventListener('click', async () => {
                        confirmButton.disabled = true;
                        cancelButton.disabled = true;
                        closeButton.disabled = true;

                        try {
                            await postForm('delete_account', {confirmed: '1'});
                            window.location.reload();
                        } catch (error) {
                            confirmButton.disabled = false;
                            cancelButton.disabled = false;
                            closeButton.disabled = false;
                            window.alert(error.message);
                        }
                    });

                    cancelButton.focus();
                });
                accountLinks.appendChild(deleteAccount);
            }

            const logout = document.createElement('a');
            logout.href = `/auth/logout.php?return=${encodeURIComponent(currentReturnUrl())}`;
            logout.textContent = 'Sign out';
            accountLinks.appendChild(logout);
            panel.appendChild(accountLinks);

            if (status.user?.can_control_panel) {
                const controlPanel = document.createElement('button');
                controlPanel.type = 'button';
                controlPanel.className = 'comments-control-panel-link';
                controlPanel.textContent = 'Control Panel';
                controlPanel.addEventListener('click', openControlPanelModal);
                panel.appendChild(controlPanel);
            }

            if (!status.terms_accepted) {
                panel.appendChild(buildTermsBox());
            }
        }

        panel.appendChild(buildCommentList(data.comments));

        if (status.authenticated && status.terms_accepted) {
            panel.appendChild(buildCommentForm());
        }
    }

    function buildTermsBox() {
        const box = document.createElement('div');
        box.className = 'comments-terms-box';
        box.innerHTML = `
            <p><strong>Before commenting:</strong> agree to the Reader Comment Terms and behavior rules.</p>
            <p><button type="button" class="comments-terms-link">Read the terms</button></p>
            <label><input type="checkbox"> I agree to the terms and behavior rules.</label>
            <div class="comments-form-actions">
                <button type="button" class="comment-submit-button">Accept Terms</button>
            </div>
            <p class="comments-status"></p>
        `;

        const checkbox = box.querySelector('input');
        const button = box.querySelector('.comment-submit-button');
        const message = box.querySelector('.comments-status');
        box.querySelector('.comments-terms-link').addEventListener('click', openTermsModal);

        button.addEventListener('click', async () => {
            if (!checkbox.checked) {
                message.textContent = 'Check the agreement box first.';
                return;
            }

            try {
                await postForm('accept_terms');
                await refreshStatus();
                await renderPanel();
            } catch (error) {
                message.textContent = error.message;
            }
        });

        return box;
    }

    function buildCommentList(comments) {
        const list = document.createElement('div');
        list.className = 'comments-list';

        if (!comments.length) {
            const empty = document.createElement('p');
            empty.className = 'comments-status';
            empty.textContent = 'No comments on this paragraph yet.';
            list.appendChild(empty);
            return list;
        }

        const confirmAction = (title, message, confirmLabel, onConfirm) => {
            const modal = document.createElement('div');
            modal.className = 'comments-delete-modal';
            modal.innerHTML = `
                <div class="comments-delete-modal-backdrop"></div>
                <section class="comments-delete-modal-dialog" role="dialog" aria-modal="true">
                    <div class="comments-delete-modal-header">
                        <h3></h3>
                        <button type="button" class="comments-delete-modal-close">Close</button>
                    </div>
                    <div class="comments-delete-modal-body"><p></p></div>
                    <div class="comments-delete-modal-actions">
                        <button type="button" class="comment-action-button comments-delete-cancel">Cancel</button>
                        <button type="button" class="comment-action-button comments-delete-confirm"></button>
                    </div>
                </section>`;
            modal.querySelector('h3').textContent = title;
            modal.querySelector('.comments-delete-modal-body p').textContent = message;
            modal.querySelector('.comments-delete-confirm').textContent = confirmLabel;
            document.body.appendChild(modal);

            const close = () => modal.remove();
            modal.querySelector('.comments-delete-modal-close').addEventListener('click', close);
            modal.querySelector('.comments-delete-cancel').addEventListener('click', close);
            modal.querySelector('.comments-delete-modal-backdrop').addEventListener('click', close);
            modal.querySelector('.comments-delete-confirm').addEventListener('click', async () => {
                try {
                    await onConfirm();
                    close();
                } catch (error) {
                    window.alert(error.message);
                }
            });
            modal.querySelector('.comments-delete-cancel').focus();
        };

        comments.forEach((comment) => {
            const item = document.createElement('div');
            item.className = 'comment-item' + (comment.parent_id ? ' is-reply' : '');
            item.id = `reader-comment-${comment.id}`;
            item.dataset.commentId = String(comment.id);
            if (comment.status === 'hidden') item.classList.add('is-hidden-comment');
            if (comment.deleted_by_user_at) item.classList.add('is-reader-deleted');

            const meta = document.createElement('div');
            meta.className = 'comment-meta';

            const author = document.createElement('span');
            author.textContent = comment.display_name;
            meta.appendChild(author);

            if (comment.role_label) {
                meta.appendChild(document.createTextNode(' '));
                meta.appendChild(
                    makeRoleBadge(comment.role, comment.role_label)
                );
            }

            meta.appendChild(document.createTextNode(` • ${comment.created_at}`));
            if (comment.edited_at) {
                const edited = document.createElement('span');
                edited.className = 'comment-edited';
                edited.textContent = ` • edited ${comment.edited_at}`;
                meta.appendChild(edited);
            }
            item.appendChild(meta);

            const categoryLabels = {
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

            const category = document.createElement('span');
            category.className = `comment-category is-${comment.category || 'general'}`;
            category.textContent = categoryLabels[comment.category] || 'General';
            item.appendChild(category);

            const body = document.createElement('div');
            body.className = 'comment-body';
            body.textContent = comment.body;
            item.appendChild(body);

            if (comment.deleted_by_user_at) {
                const deleted = document.createElement('div');
                deleted.className = 'comment-deleted-note';
                deleted.textContent = `Deleted ${comment.deleted_by_user_at}`;
                item.appendChild(deleted);
            }

            if (comment.status !== 'visible') {
                const state = document.createElement('div');
                state.className = 'comment-resolved';
                state.textContent = comment.status === 'resolved' ? 'Resolved' : 'Hidden';
                item.appendChild(state);
            }

            const actions = document.createElement('div');
            actions.className = 'comment-inline-actions';

            if (!comment.deleted_by_user_at && comment.status !== 'hidden') {
                const votes = document.createElement('div');
                votes.className = 'comment-votes';
                votes.setAttribute('aria-label', 'Comment votes');

                const makeVoteButton = (direction, label) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = `comment-vote-button is-${direction > 0 ? 'up' : 'down'}`;
                    button.setAttribute('aria-label', label);

                    const arrow = document.createElement('span');
                    arrow.className = 'comment-vote-arrow';
                    arrow.textContent = direction > 0 ? '▲' : '▼';

                    const count = document.createElement('span');
                    count.className = 'comment-vote-count';
                    count.textContent = String(direction > 0 ? comment.upvotes : comment.downvotes);

                    button.append(arrow, count);

                    const active = Number(comment.viewer_vote) === direction;
                    button.classList.toggle('is-active', active);
                    button.setAttribute('aria-pressed', active ? 'true' : 'false');

                    if (!status.authenticated) {
                        button.disabled = true;
                        button.title = 'Sign in to vote';
                    } else {
                        button.addEventListener('click', async () => {
                            try {
                                const result = await postForm('vote_comment', {
                                    comment_id: comment.id,
                                    vote: direction
                                });

                                comment.viewer_vote = Number(result.viewer_vote);
                                comment.upvotes = Number(result.upvotes);
                                comment.downvotes = Number(result.downvotes);

                                const upButton = votes.querySelector('.comment-vote-button.is-up');
                                const downButton = votes.querySelector('.comment-vote-button.is-down');

                                upButton.querySelector('.comment-vote-count').textContent = String(comment.upvotes);
                                downButton.querySelector('.comment-vote-count').textContent = String(comment.downvotes);

                                upButton.classList.toggle('is-active', comment.viewer_vote === 1);
                                downButton.classList.toggle('is-active', comment.viewer_vote === -1);
                                upButton.setAttribute('aria-pressed', comment.viewer_vote === 1 ? 'true' : 'false');
                                downButton.setAttribute('aria-pressed', comment.viewer_vote === -1 ? 'true' : 'false');
                            } catch (error) {
                                window.alert(error.message);
                            }
                        });
                    }

                    return button;
                };

                votes.append(
                    makeVoteButton(1, 'Upvote this comment'),
                    makeVoteButton(-1, 'Downvote this comment')
                );
                actions.appendChild(votes);
            }

            if (status.authenticated && status.terms_accepted && !comment.deleted_by_user_at && comment.status !== 'hidden') {
                const reply = document.createElement('button');
                reply.type = 'button';
                reply.className = 'comment-action-button';
                reply.textContent = 'Reply';
                reply.addEventListener('click', () => {
                    activeParentId = comment.id;
                    const textarea = panel.querySelector('.comments-form textarea');
                    if (textarea) {
                        textarea.focus();
                        textarea.placeholder = `Reply to ${comment.display_name}`;
                    }
                });
                actions.appendChild(reply);
            }

            if (status.authenticated && comment.is_owner && !comment.deleted_by_user_at && comment.status !== 'hidden') {
                const edit = document.createElement('button');
                edit.type = 'button';
                edit.className = 'comment-action-button';
                edit.textContent = 'Edit';
                edit.addEventListener('click', () => {
                    if (item.querySelector('.comment-edit-form')) return;
                    body.hidden = true;
                    const form = document.createElement('form');
                    form.className = 'comment-edit-form';
                    const textarea = document.createElement('textarea');
                    textarea.maxLength = 2000;
                    textarea.value = comment.body;
                    const save = document.createElement('button');
                    save.type = 'submit';
                    save.className = 'comment-action-button';
                    save.textContent = 'Save';
                    const cancel = document.createElement('button');
                    cancel.type = 'button';
                    cancel.className = 'comment-action-button';
                    cancel.textContent = 'Cancel';
                    cancel.addEventListener('click', () => {
                        form.remove();
                        body.hidden = false;
                    });
                    form.append(textarea, save, cancel);
                    form.addEventListener('submit', async (event) => {
                        event.preventDefault();
                        const replacement = textarea.value.trim();
                        if (!replacement) return;
                        try {
                            await postForm('edit_comment', {comment_id: comment.id, body: replacement});
                            await renderPanel();
                        } catch (error) {
                            window.alert(error.message);
                        }
                    });
                    body.after(form);
                    textarea.focus();
                });
                actions.appendChild(edit);

                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'comment-action-button';
                remove.textContent = 'Delete';
                remove.addEventListener('click', () => {
                    confirmAction(
                        'Delete Comment',
                        'Your comment will be masked. The site author or an administrator can restore it later.',
                        'Delete Comment',
                        async () => {
                            await postForm('delete_comment', {comment_id: comment.id});
                            await renderPanel();
                            await refreshCounts();
                        }
                    );
                });
                actions.appendChild(remove);
            }

            if (status.authenticated && status.user?.can_moderate) {
                const mod = document.createElement('div');
                mod.className = 'comment-moderation-actions';

                const moderatorOnly = status.user.role === 'moderator';
                const choices = moderatorOnly
                    ? [[comment.status === 'hidden' ? 'Unhide' : 'Hide', comment.status === 'hidden' ? 'visible' : 'hidden']]
                    : [['Visible','visible'], ['Resolve','resolved'], ['Hide','hidden']];

                choices.forEach(([label, newStatus]) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'comment-action-button';
                    button.textContent = label;
                    button.disabled = !moderatorOnly && comment.status === newStatus;
                    button.addEventListener('click', async () => {
                        try {
                            await postForm('moderate', {comment_id: comment.id, status: newStatus});
                            await renderPanel();
                            await refreshCounts();
                        } catch (error) {
                            window.alert(error.message);
                        }
                    });
                    mod.appendChild(button);
                });

                actions.appendChild(mod);
            }

            if (status.authenticated && comment.can_restore_deleted) {
                const restore = document.createElement('button');
                restore.type = 'button';
                restore.className = 'comment-action-button is-restore';
                restore.textContent = 'Unmask';
                restore.addEventListener('click', async () => {
                    try {
                        await postForm('restore_deleted_comment', {comment_id: comment.id});
                        await renderPanel();
                        await refreshCounts();
                    } catch (error) {
                        window.alert(error.message);
                    }
                });
                actions.appendChild(restore);
            }

            if (actions.childNodes.length) item.appendChild(actions);
            list.appendChild(item);
        });

        return list;
    }

    function buildCommentForm() {
        const form = document.createElement('form');
        form.className = 'comments-form';
        form.innerHTML = `
            <label class="comments-category-field">
                Category
                <select name="category">
                    <option value="general">General</option>
                    <option value="typo">Typo</option>
                    <option value="grammar">Grammar</option>
                    <option value="inaccurate">Inaccurate</option>
                    <option value="continuity">Continuity</option>
                    <option value="clarity">Clarity</option>
                    <option value="pacing">Pacing</option>
                    <option value="character">Character</option>
                    <option value="worldbuilding">Worldbuilding</option>
                    <option value="suggestion">Suggestion</option>
                    <option value="question">Question</option>
                    <option value="kudos">Kudos!</option>
                </select>
            </label>
            <textarea maxlength="2000" required placeholder="Comment on this paragraph"></textarea>
            <div class="comments-form-actions">
                <button type="submit" class="comment-submit-button">Post Comment</button>
            </div>
            <p class="comments-status"></p>
        `;

        const category = form.querySelector('select[name="category"]');
        const textarea = form.querySelector('textarea');
        const message = form.querySelector('.comments-status');

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const body = textarea.value.trim();

            if (!body) return;

            try {
                await postForm('add', {
                    book,
                    section,
                    paragraph: activeParagraph.dataset.commentKey,
                    body,
                    category: category.value,
                    parent_id: activeParentId || ''
                });
                textarea.value = '';
                activeParentId = null;
                await renderPanel();
                await refreshCounts();
            } catch (error) {
                message.textContent = error.message;
            }
        });

        return form;
    }


    async function openLinkedCommentFromUrl() {
        const params = new URLSearchParams(window.location.search);
        const commentId = params.get('comment');
        const paragraphKey = params.get('paragraph');

        if (!commentId || !paragraphKey) {
            return;
        }

        const targetParagraph = paragraphs.find(
            (p) => p.dataset.commentKey === paragraphKey
        );
        if (!targetParagraph) {
            return;
        }

        await openParagraph(targetParagraph);

        window.setTimeout(() => {
            const target = document.getElementById(`reader-comment-${commentId}`);
            if (!target) {
                return;
            }
            target.classList.add('is-linked-comment');
            target.scrollIntoView({behavior: 'smooth', block: 'center'});
        }, 80);
    }


    document.addEventListener('click', (event) => {
        if (
            activeCommentHelpTip
            && !activeCommentHelpTip.contains(event.target)
            && !event.target.closest('.inline-comment-marker')
        ) {
            closeCommentHelpTip();
        }
    });

    async function boot() {
        addMarkers();

        try {
            await refreshStatus();
            await refreshCounts();
            await openLinkedCommentFromUrl();
        } catch (error) {
            console.error('Reader comments unavailable:', error);
        }
    }

    boot();
})();
