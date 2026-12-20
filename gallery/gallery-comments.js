(() => {
    'use strict';

    const root = document.querySelector('.gallery-comments');
    if (!root) return;

    const album = root.dataset.album;
    const photo = root.dataset.photo;
    const list = root.querySelector('.gallery-comments-list');
    const addButton = root.querySelector('.gallery-add-comment');
    const reactionBox = root.querySelector('.gallery-photo-reactions');
    let status = null;
    let comments = [];

    const categories = {
        general: 'General', typo: 'Typo', grammar: 'Grammar', inaccurate: 'Inaccurate',
        continuity: 'Continuity', clarity: 'Clarity', pacing: 'Pacing', character: 'Character',
        worldbuilding: 'Worldbuilding', suggestion: 'Suggestion', question: 'Question', kudos: 'Kudos!'
    };

    async function request(action, data = null) {
        const method = data ? 'POST' : 'GET';
        const params = new URLSearchParams({action, album, photo});
        const options = {method, credentials: 'same-origin'};
        if (data) {
            Object.entries(data).forEach(([key, value]) => params.set(key, String(value)));
            options.headers = {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-CSRF-Token': status?.csrf || ''
            };
            options.body = params;
        }
        const url = method === 'GET' ? `/gallery/comments-api.php?${params}` : '/gallery/comments-api.php';
        const response = await fetch(url, options);
        const raw = await response.text();
        let result;
        try {
            result = JSON.parse(raw);
        } catch {
            throw new Error(`Gallery comments returned HTTP ${response.status} instead of JSON.`);
        }
        if (!response.ok || !result.ok) throw new Error(result.error || 'Request failed.');
        return result;
    }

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
        if (!response.ok || !data.ok) throw new Error(data.error || 'Authentication failed.');
        return data;
    }

    async function validateRegistrationField(field, value) {
        return localAuthPost('validate_registration_field', {field, value});
    }

    function localPasswordReason(value) {
        if (value.length < 8 || value.length > 200) return 'Password must be 8-200 characters.';
        if (!/[A-Z]/.test(value)) return 'Password must contain at least 1 capital letter.';
        if (!/[^A-Za-z0-9]/.test(value)) return 'Password must contain at least 1 special character.';
        return '';
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>'"]/g, (char) => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[char]));
    }

    function closeAuthBlock() {
        root.querySelector('.gallery-auth-wrap')?.remove();
    }

    function renderAccountBar() {
        root.querySelector('.gallery-comments-account')?.remove();
        if (!status?.authenticated) return;
        const bar = document.createElement('div');
        bar.className = 'gallery-comments-account';
        const who = document.createElement('span');
        who.innerHTML = `Signed in as <strong>${escapeHtml(status.user?.display_name || 'Reader')}</strong> (${escapeHtml(status.user?.role_label || 'Reader')})`;
        const signout = document.createElement('a');
        signout.href = `/auth/logout.php?return=${encodeURIComponent(window.location.pathname + window.location.search + window.location.hash)}`;
        signout.textContent = 'Sign out';
        bar.append(who, signout);
        root.prepend(bar);
    }

    function openTerms() {
        window.open('/comments/terms.php', '_blank', 'noopener');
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
        if (window.dcRecaptchaLoadPromise) return window.dcRecaptchaLoadPromise;

        window.dcRecaptchaLoadPromise = new Promise((resolve, reject) => {
            const callbackName = 'dcRecaptchaLoaded';
            const timeout = window.setTimeout(() => reject(new Error('CAPTCHA did not load. Reload the page and try again.')), 15000);
            window[callbackName] = async () => {
                try {
                    const recaptcha = await waitForRecaptchaRenderer(5000);
                    window.clearTimeout(timeout);
                    resolve(recaptcha);
                } catch (error) {
                    window.clearTimeout(timeout);
                    reject(error);
                }
            };
            const existing = document.querySelector('script[data-dc-recaptcha]');
            if (existing) {
                window[callbackName]();
                return;
            }
            const script = document.createElement('script');
            script.src = 'https://www.google.com/recaptcha/api.js?onload=' + callbackName + '&render=explicit';
            script.async = true;
            script.defer = true;
            script.dataset.dcRecaptcha = '1';
            script.addEventListener('error', () => {
                window.clearTimeout(timeout);
                reject(new Error('Unable to load CAPTCHA from Google.'));
            }, {once: true});
            document.head.appendChild(script);
        }).catch((error) => {
            window.dcRecaptchaLoadPromise = null;
            throw error;
        });
        return window.dcRecaptchaLoadPromise;
    }

    async function renderCaptcha(container) {
        if (!status?.local_auth?.recaptcha_configured) {
            container.innerHTML = '<p class="comments-status">Reader registration CAPTCHA is not configured yet.</p>';
            return null;
        }
        container.innerHTML = '<p class="comments-status">Loading CAPTCHA...</p>';
        const recaptcha = await ensureRecaptchaScript();
        container.innerHTML = '';
        return recaptcha.render(container, {sitekey: status.local_auth.recaptcha_site_key});
    }

    function showRecoveryCode(code, heading = 'Save your recovery code') {
        const modal = document.createElement('div');
        modal.className = 'comments-recovery-modal is-open';
        modal.innerHTML = `
            <div class="comments-terms-modal-backdrop"></div>
            <section class="comments-recovery-dialog" role="dialog" aria-modal="true">
                <div class="comments-terms-modal-header">
                    <h3>${escapeHtml(heading)}</h3>
                    <button type="button" class="comments-recovery-close">Close</button>
                </div>
                <div class="comments-recovery-body">
                    <p>This code is the only self-service way to reset your password. Save it somewhere safe.</p>
                    <code class="comments-recovery-code">${escapeHtml(code || '')}</code>
                </div>
            </section>`;
        document.body.appendChild(modal);
        const close = () => modal.remove();
        modal.querySelector('.comments-recovery-close').addEventListener('click', close);
        modal.querySelector('.comments-terms-modal-backdrop').addEventListener('click', close);
    }

    function openAuthBlock(afterAuth) {
        closeAuthBlock();
        const wrap = document.createElement('div');
        wrap.className = 'gallery-auth-wrap comments-terms-box';
        wrap.innerHTML = `
            <div class="gallery-auth-header">
                <strong>Reader sign in</strong>
                <button type="button" class="comments-text-action gallery-auth-close">Close</button>
            </div>
            <p><strong>Before signing in or creating an account:</strong> agree to the Reader Comment Terms and behavior rules.</p>
            <p><button type="button" class="comments-terms-link">Read the terms</button></p>
            <label><input type="checkbox" class="prelogin-terms-checkbox"> I agree to the terms and behavior rules.</label>
            <div class="local-auth-tabs">
                <button type="button" class="comment-action-button is-active" data-local-auth-tab="login">Sign in</button>
                <button type="button" class="comment-action-button" data-local-auth-tab="register" disabled aria-disabled="true">Create account</button>
                <button type="button" class="comment-action-button" data-local-auth-tab="recover">Forgot password</button>
            </div>
            <div class="local-auth-view"></div>`;

        root.querySelector('.gallery-comments-toolbar').after(wrap);
        wrap.querySelector('.gallery-auth-close').addEventListener('click', closeAuthBlock);
        wrap.querySelector('.comments-terms-link').addEventListener('click', openTerms);

        const checkbox = wrap.querySelector('.prelogin-terms-checkbox');
        const authView = wrap.querySelector('.local-auth-view');
        const tabs = [...wrap.querySelectorAll('[data-local-auth-tab]')];
        const registerTab = wrap.querySelector('[data-local-auth-tab="register"]');

        const updateRegisterTab = () => {
            registerTab.disabled = !checkbox.checked;
            registerTab.setAttribute('aria-disabled', checkbox.checked ? 'false' : 'true');
            if (!checkbox.checked && registerTab.classList.contains('is-active')) {
                wrap.querySelector('[data-local-auth-tab="login"]').click();
            }
        };
        checkbox.addEventListener('change', updateRegisterTab);
        updateRegisterTab();

        async function authSucceeded() {
            status = await request('status');
            closeAuthBlock();
            renderAccountBar();
            await refresh();
            if (typeof afterAuth === 'function') afterAuth();
        }

        async function renderAuthView(mode) {
            tabs.forEach((tab) => tab.classList.toggle('is-active', tab.dataset.localAuthTab === mode));
            authView.innerHTML = '';

            if (mode === 'login') {
                authView.innerHTML = `
                    <form class="local-auth-form">
                        <label>Username<input name="username" autocomplete="username" required maxlength="32"><span class="local-auth-field-message" data-gallery-field-message="username" aria-live="polite"></span></label>
                        <label>Password<input type="password" name="password" autocomplete="current-password" required maxlength="200"></label>
                        <div class="comments-form-actions"><button type="submit" class="comment-submit-button">Sign in</button></div>
                        <p class="comments-status"></p>
                    </form>`;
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
                        await localAuthPost('login', {username: form.username.value, password: form.password.value});
                        await authSucceeded();
                    } catch (error) {
                        message.textContent = error.message;
                    }
                });
                return;
            }

            if (mode === 'register') {
                authView.innerHTML = `
                    <form class="local-auth-form">
                        <label>Display name<input name="display_name" autocomplete="nickname" required maxlength="60"><span class="local-auth-field-message" data-gallery-field-message="display_name" aria-live="polite"></span></label>
                        <label>Username<input name="username" autocomplete="username" required maxlength="32"></label>
                        <label>Password<input type="password" name="password" autocomplete="new-password" required minlength="8" maxlength="200"><span class="local-auth-field-message" data-gallery-field-message="password" aria-live="polite"></span></label>
                        <span class="local-auth-password-requirements">8-200 characters, with at least 1 capital letter and 1 special character.</span>
                        <label>Confirm password<input type="password" name="password_confirm" autocomplete="new-password" required minlength="8" maxlength="200"><span class="local-auth-field-message" data-gallery-field-message="password_confirm" aria-live="polite"></span></label>
                        <fieldset class="local-auth-referral">
                            <legend>How did you hear about Aurora? <span class="optional-note">(optional)</span></legend>
                            <label><input type="radio" name="referral_source" value="facebook"> Facebook Post</label>
                            <label><input type="radio" name="referral_source" value="word_of_mouth"> Word of Mouth</label>
                            <label><input type="radio" name="referral_source" value="search_engine"> Search Engine</label>
                            <label><input type="radio" name="referral_source" value="other"> Other</label>
                            <label class="local-auth-referral-other" hidden>Other:<input name="referral_other" maxlength="200"></label>
                        </fieldset>
                        <div class="local-auth-captcha"></div>
                        <div class="comments-form-actions"><button type="submit" class="comment-submit-button" disabled>Create reader account</button></div>
                        <p class="comments-status"></p>
                    </form>`;
                const form = authView.querySelector('form');
                const message = form.querySelector('.comments-status');
                let captchaId = null;
                const createButton = form.querySelector('button[type="submit"]');
                const fieldValidity = {display_name: false, username: false, password: false, password_confirm: false};
                const fieldMessage = (name, text, good = false) => {
                    const el = form.querySelector(`[data-gallery-field-message="${name}"]`);
                    if (!el) return;
                    el.textContent = text || '';
                    el.classList.toggle('is-bad', !!text && !good);
                    el.classList.toggle('is-good', !!text && good);
                };
                const updateCreateButton = () => {
                    createButton.disabled = !checkbox.checked || captchaId === null || !Object.values(fieldValidity).every(Boolean);
                };
                for (const name of ['display_name', 'username']) {
                    const input = form.elements[name];
                    const check = async () => {
                        if (!input.value.trim()) { fieldValidity[name] = false; fieldMessage(name, ''); updateCreateButton(); return; }
                        try {
                            const result = await validateRegistrationField(name, input.value);
                            fieldValidity[name] = !!result.valid;
                            fieldMessage(name, result.message || '', !!result.valid);
                        } catch (error) {
                            fieldValidity[name] = false;
                            fieldMessage(name, error.message);
                        }
                        updateCreateButton();
                    };
                    input.addEventListener('blur', check);
                    input.addEventListener('change', check);
                    input.addEventListener('input', () => { fieldValidity[name] = false; fieldMessage(name, ''); updateCreateButton(); });
                }
                const validatePasswords = () => {
                    const reason = localPasswordReason(form.password.value);
                    fieldValidity.password = reason === '';
                    fieldMessage('password', reason, fieldValidity.password);
                    fieldValidity.password_confirm = !!form.password_confirm.value && fieldValidity.password && form.password_confirm.value === form.password.value;
                    fieldMessage('password_confirm', form.password_confirm.value ? (fieldValidity.password_confirm ? 'Passwords match.' : 'Passwords do not match.') : '', fieldValidity.password_confirm);
                    updateCreateButton();
                };
                form.password.addEventListener('input', validatePasswords);
                form.password_confirm.addEventListener('input', validatePasswords);
                const referralOtherWrap = form.querySelector('.local-auth-referral-other');
                form.querySelectorAll('input[name="referral_source"]').forEach((radio) => radio.addEventListener('change', () => {
                    const isOther = form.querySelector('input[name="referral_source"]:checked')?.value === 'other';
                    referralOtherWrap.hidden = !isOther;
                    if (!isOther) form.referral_other.value = '';
                }));
                checkbox.addEventListener('change', updateCreateButton);
                try {
                    captchaId = await renderCaptcha(form.querySelector('.local-auth-captcha'));
                    updateCreateButton();
                } catch (error) {
                    message.textContent = error.message;
                }
                form.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    if (!fieldValidity.display_name || !fieldValidity.username || !fieldValidity.password || !fieldValidity.password_confirm) {
                        message.textContent = 'Fix the marked account fields first.';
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
                        await authSucceeded();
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
                </form>`;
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
                    await authSucceeded();
                } catch (error) {
                    message.textContent = error.message;
                    if (captchaId !== null && window.grecaptcha) window.grecaptcha.reset(captchaId);
                }
            });
        }

        tabs.forEach((tab) => tab.addEventListener('click', () => {
            if (tab.disabled || tab.getAttribute('aria-disabled') === 'true') return;
            renderAuthView(tab.dataset.localAuthTab);
        }));
        renderAuthView('login');
    }

    function formHtml(parentId = '') {
        return `<form class="gallery-comment-form">
            <label class="gallery-comment-category-field">Category
                <select name="category">
                    ${Object.entries(categories).map(([value, label]) => `<option value="${value}">${label}</option>`).join('')}
                </select>
            </label>
            <label class="gallery-comment-body-field">Comment
                <textarea name="body" maxlength="2000" required></textarea>
            </label>
            <input type="hidden" name="parent_id" value="${parentId}">
            <div class="gallery-comment-form-actions">
                <button type="submit" class="site-button">Post Comment</button>
                <button type="button" class="gallery-comment-cancel">Cancel</button>
            </div>
            <p class="gallery-comment-status" aria-live="polite"></p>
        </form>`;
    }

    function openForm(parentId = '') {
        if (!status?.authenticated) {
            openAuthBlock(() => openForm(parentId));
            return;
        }
        if (!status.terms_accepted) {
            openAuthBlock(() => openForm(parentId));
            return;
        }
        closeAuthBlock();
        root.querySelector('.gallery-comment-form-wrap')?.remove();
        const wrap = document.createElement('div');
        wrap.className = 'gallery-comment-form-wrap';
        wrap.innerHTML = formHtml(parentId);
        root.querySelector('.gallery-comments-toolbar').after(wrap);
        const form = wrap.querySelector('form');
        form.querySelector('.gallery-comment-cancel').addEventListener('click', () => wrap.remove());
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const message = form.querySelector('.gallery-comment-status');
            try {
                const fields = new FormData(form);
                await request('add', {
                    body: fields.get('body'),
                    category: fields.get('category'),
                    parent_id: fields.get('parent_id') || ''
                });
                wrap.remove();
                await refresh();
            } catch (error) {
                message.textContent = error.message;
            }
        });
        form.querySelector('textarea').focus();
    }

    function commentHtml(comment) {
        const hidden = comment.status === 'hidden';
        return `<article class="gallery-comment-item${comment.parent_id ? ' is-reply' : ''}${hidden ? ' is-hidden' : ''}" data-id="${comment.id}">
            <div class="gallery-comment-meta"><strong>${escapeHtml(comment.display_name)}</strong> · ${escapeHtml(comment.created_at)}</div>
            <div class="gallery-comment-category">${escapeHtml(categories[comment.category] || 'General')}</div>
            <div class="gallery-comment-body">${hidden ? '<em>Hidden by moderation</em>' : escapeHtml(comment.body).replace(/\n/g, '<br>')}</div>
            <div class="gallery-comment-actions">
                <button type="button" class="gallery-comment-vote${comment.my_vote === 1 ? ' is-active' : ''}" data-vote="1">▲ ${comment.upvotes}</button>
                <button type="button" class="gallery-comment-vote${comment.my_vote === -1 ? ' is-active' : ''}" data-vote="-1">▼ ${comment.downvotes}</button>
                <button type="button" class="gallery-comment-reply">Reply</button>
                ${comment.can_edit ? '<button type="button" class="gallery-comment-edit">Edit</button><button type="button" class="gallery-comment-delete">Delete</button>' : ''}
                ${comment.can_moderate ? `<button type="button" class="gallery-comment-moderate" data-status="${hidden ? 'visible' : 'hidden'}">${hidden ? 'Unhide' : 'Hide'}</button>` : ''}
            </div>
        </article>`;
    }

    function bindCommentActions() {
        list.querySelectorAll('.gallery-comment-item').forEach((item) => {
            const id = Number(item.dataset.id);
            const comment = comments.find((entry) => entry.id === id);
            item.querySelector('.gallery-comment-reply')?.addEventListener('click', () => openForm(id));
            item.querySelectorAll('.gallery-comment-vote').forEach((button) => button.addEventListener('click', async () => {
                if (!status?.authenticated) {
                    openAuthBlock();
                    return;
                }
                const wanted = Number(button.dataset.vote);
                const vote = comment.my_vote === wanted ? 0 : wanted;
                await request('vote', {comment_id: id, vote});
                await refresh();
            }));
            item.querySelector('.gallery-comment-edit')?.addEventListener('click', async () => {
                const replacement = window.prompt('Edit comment:', comment.body);
                if (replacement === null) return;
                const body = replacement.trim();
                if (!body) return;
                await request('edit', {comment_id: id, body});
                await refresh();
            });
            item.querySelector('.gallery-comment-delete')?.addEventListener('click', async () => {
                if (!confirm('Delete this comment?')) return;
                await request('delete', {comment_id: id});
                await refresh();
            });
            item.querySelector('.gallery-comment-moderate')?.addEventListener('click', async (event) => {
                await request('moderate', {comment_id: id, status: event.currentTarget.dataset.status});
                await refresh();
            });
        });
    }

    function renderComments() {
        if (!comments.length) {
            list.innerHTML = '<p class="gallery-comments-empty">No comments yet.</p>';
            return;
        }
        const top = comments.filter((comment) => comment.parent_id === null);
        const replies = comments.filter((comment) => comment.parent_id !== null);
        list.innerHTML = top.map((comment) => commentHtml(comment) + replies.filter((reply) => reply.parent_id === comment.id).map(commentHtml).join('')).join('');
        bindCommentActions();
    }

    function renderReactions(data) {
        reactionBox.innerHTML = `
            <button type="button" data-reaction="1" class="gallery-photo-reaction${data.my_reaction === 1 ? ' is-active' : ''}">♥ Like <span>${data.likes}</span></button>
            <button type="button" data-reaction="-1" class="gallery-photo-reaction${data.my_reaction === -1 ? ' is-active' : ''}">Dislike <span>${data.dislikes}</span></button>`;
        reactionBox.querySelectorAll('button').forEach((button) => button.addEventListener('click', async () => {
            if (!status?.authenticated) {
                openAuthBlock();
                return;
            }
            const wanted = Number(button.dataset.reaction);
            const reaction = data.my_reaction === wanted ? 0 : wanted;
            await request('react', {reaction});
            await refresh();
        }));
    }

    async function refresh() {
        const data = await request('list');
        comments = data.comments;
        renderComments();
        renderReactions(data.reactions);
    }

    addButton.addEventListener('click', () => openForm());

    (async () => {
        try {
            status = await request('status');
            renderAccountBar();
            await refresh();
        } catch (error) {
            list.innerHTML = `<p class="gallery-comments-empty">${escapeHtml(error.message)}</p>`;
        }
    })();
})();
