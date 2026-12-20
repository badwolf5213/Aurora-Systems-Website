(() => {
    'use strict';

    const root = document.querySelector('[data-shared-user-control]');
    if (!root) return;

    const csrf = root.dataset.csrf || '';

    async function api(action, body = null) {
        const options = {credentials: 'same-origin'};
        let url = `/comments/user-admin-api.php?action=${encodeURIComponent(action)}`;
        if (body !== null) {
            const data = new URLSearchParams(body);
            data.set('csrf', csrf);
            options.method = 'POST';
            options.headers = {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'};
            options.body = data.toString();
        }
        const response = await fetch(url, options);
        const payload = await response.json().catch(() => ({ok: false, error: 'Invalid server response.'}));
        if (!response.ok || !payload.ok) throw new Error(payload.error || `Request failed (${response.status}).`);
        return payload;
    }

    function button(label, handler) {
        const el = document.createElement('button');
        el.type = 'button';
        el.className = 'comment-action-button';
        el.textContent = label;
        el.addEventListener('click', handler);
        return el;
    }

    function roleOptions(actorRole, currentRole) {
        const roles = actorRole === 'author'
            ? ['admin', 'moderator', 'collaborator', 'reader']
            : ['moderator', 'collaborator', 'reader'];
        if (!roles.includes(currentRole)) roles.unshift(currentRole);
        return [...new Set(roles)];
    }

    function roleLabel(role) {
        return role.charAt(0).toUpperCase() + role.slice(1);
    }

    function render(data) {
        root.replaceChildren();

        const summary = document.createElement('div');
        summary.className = 'reader-control-summary';
        const active = data.users.filter((u) => u.account_status === 'active').length;
        const blocked = data.users.filter((u) => Number(u.blocked) === 1).length;
        const pending = data.users.filter((u) => u.account_status === 'pending_delete').length;
        [['Shared accounts', data.users.length], ['Active', active], ['Blocked', blocked], ['Pending deletion', pending]].forEach(([label, value]) => {
            const card = document.createElement('div');
            card.className = 'reader-control-summary-card';
            card.innerHTML = `<strong>${Number(value)}</strong><span>${label}</span>`;
            summary.appendChild(card);
        });
        root.appendChild(summary);

        const section = document.createElement('section');
        section.className = 'reader-control-section';
        section.innerHTML = '<h2>Reader Accounts</h2>';

        const wrap = document.createElement('div');
        wrap.className = 'reader-control-table-wrap';
        const table = document.createElement('table');
        table.className = 'reader-control-table';
        table.innerHTML = `
            <thead><tr><th>Reader</th><th>Role</th><th>Status</th><th>Writing</th><th>Gallery</th><th>Blog</th><th>Created</th><th>Controls</th></tr></thead>
            <tbody></tbody>`;

        const tbody = table.querySelector('tbody');
        data.users.forEach((user) => {
            const tr = document.createElement('tr');

            const identity = document.createElement('td');
            const name = document.createElement('strong');
            name.textContent = user.display_name;
            const account = document.createElement('div');
            account.className = 'reader-control-muted';
            account.textContent = user.provider === 'local' ? `@${user.provider_user_id}` : `${user.provider}: ${user.provider_user_id}`;
            const accountId = document.createElement('div');
            accountId.className = 'reader-control-muted';
            accountId.textContent = user.account_id;
            identity.append(name, account, accountId);

            const role = document.createElement('td');
            if (user.can_manage) {
                const select = document.createElement('select');
                select.className = 'reader-control-select';
                roleOptions(data.actor.role, user.role).forEach((value) => {
                    const option = document.createElement('option');
                    option.value = value;
                    option.textContent = roleLabel(value);
                    option.selected = value === user.role;
                    select.appendChild(option);
                });
                select.addEventListener('change', async () => {
                    try { await api('set_role', {user_id: user.id, role: select.value}); await load(); }
                    catch (error) { window.alert(error.message); await load(); }
                });
                role.appendChild(select);
            } else {
                role.textContent = user.role_label;
            }

            const status = document.createElement('td');
            const states = [user.account_status === 'pending_delete' ? 'Pending deletion' : 'Active'];
            if (Number(user.blocked) === 1) states.push('Blocked');
            status.textContent = states.join(' · ');
            if (user.deletion_finalize_at) {
                const deadline = document.createElement('div');
                deadline.className = 'reader-control-muted';
                deadline.textContent = `Finalizes: ${user.deletion_finalize_at} UTC`;
                status.appendChild(deadline);
            }

            const writing = document.createElement('td');
            writing.innerHTML = `<strong>${Number(user.writing_comments || 0)}</strong> comments<br><span class="reader-control-muted">${Number(user.writing_votes_cast || 0)} votes cast</span>`;
            const gallery = document.createElement('td');
            gallery.innerHTML = `<strong>${Number(user.gallery_comments || 0)}</strong> comments<br><span class="reader-control-muted">${Number(user.gallery_votes_cast || 0)} votes · ${Number(user.gallery_reactions_cast || 0)} reactions</span>`;
            const blog = document.createElement('td');
            blog.innerHTML = `<strong>${Number(user.blog_comments || 0)}</strong> comments<br><span class="reader-control-muted">${Number(user.blog_votes_cast || 0)} votes cast</span>`;
            const created = document.createElement('td');
            created.textContent = user.created_at || '—';

            const controls = document.createElement('td');
            controls.className = 'reader-control-actions';
            if (user.can_manage) {
                controls.appendChild(button(Number(user.blocked) === 1 ? 'Unblock' : 'Block', async () => {
                    const verb = Number(user.blocked) === 1 ? 'Unblock' : 'Block';
                    if (!window.confirm(`${verb} ${user.display_name}? This affects Writing, Gallery, and Blog comments.`)) return;
                    try { await api('set_blocked', {user_id: user.id, blocked: Number(user.blocked) === 1 ? '0' : '1'}); await load(); }
                    catch (error) { window.alert(error.message); }
                }));
                if (user.account_status === 'pending_delete') {
                    controls.appendChild(button('Restore account', async () => {
                        if (!window.confirm(`Restore ${user.display_name}'s shared reader account?`)) return;
                        try { await api('restore_account', {user_id: user.id}); await load(); }
                        catch (error) { window.alert(error.message); }
                    }));
                }
            } else {
                controls.textContent = 'Protected';
            }

            tr.append(identity, role, status, writing, gallery, blog, created, controls);
            tbody.appendChild(tr);
        });

        wrap.appendChild(table);
        section.appendChild(wrap);
        root.appendChild(section);
    }

    async function load() {
        root.innerHTML = '<p class="comments-status">Loading shared reader accounts…</p>';
        try { render(await api('overview')); }
        catch (error) {
            root.innerHTML = '';
            const p = document.createElement('p');
            p.className = 'comments-status';
            p.textContent = error.message;
            root.appendChild(p);
        }
    }

    load();
})();
