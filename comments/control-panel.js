(() => {
    'use strict';

    const root = document.getElementById('reader-control-panel');
    if (!root) return;

    const csrf = root.dataset.csrf || '';

    async function api(action = 'overview', values = null) {
        let response;
        if (values === null) {
            response = await fetch(`/comments/admin-api.php?action=${encodeURIComponent(action)}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
        } else {
            const body = new URLSearchParams({action, ...values});
            response = await fetch('/comments/admin-api.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-Token': csrf
                },
                body
            });
        }

        const data = await response.json();
        if (!response.ok || !data.ok) {
            throw new Error(data.error || 'Control-panel request failed.');
        }
        return data;
    }

    function button(label, handler, className = '') {
        const el = document.createElement('button');
        el.type = 'button';
        el.className = `comment-action-button ${className}`.trim();
        el.textContent = label;
        el.addEventListener('click', handler);
        return el;
    }

    function buildSummary(counts) {
        const wrap = document.createElement('div');
        wrap.className = 'reader-control-summary';

        const items = [
            ['Active readers', counts.active],
            ['Pending deletion', counts.pending_delete],
            ['Blocked', counts.blocked],
            ['Comments', counts.comments],
            ['Open / Visible', counts.visible],
            ['Resolved', counts.resolved],
            ['Hidden', counts.hidden],
            ['Replies', counts.replies],
            ['Edited', counts.edited],
            ['Reader-deleted', counts.reader_deleted],
            ['Account-hidden', counts.account_hidden],
            ['Votes', counts.votes],
            ['Upvotes', counts.upvotes],
            ['Downvotes', counts.downvotes]
        ];

        for (const [label, value] of items) {
            const card = document.createElement('div');
            card.className = 'reader-control-summary-card';
            const strong = document.createElement('strong');
            strong.textContent = String(value);
            const span = document.createElement('span');
            span.textContent = label;
            card.append(strong, span);
            wrap.appendChild(card);
        }

        return wrap;
    }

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

    function categoryBadge(category) {
        const safeCategory = categoryLabels[category] ? category : 'general';
        const badge = document.createElement('span');
        badge.className = `comment-category is-${safeCategory}`;
        badge.textContent = categoryLabels[safeCategory];
        return badge;
    }

    function buildCategorySummary(categoryCounts) {
        const section = document.createElement('section');
        section.className = 'reader-control-section';
        section.innerHTML = '<h2>Feedback by Category</h2>';

        const grid = document.createElement('div');
        grid.className = 'reader-control-category-summary';

        Object.entries(categoryLabels).forEach(([key, label]) => {
            const total = Number(categoryCounts?.[key] || 0);
            const card = document.createElement('div');
            card.className = 'reader-control-category-card';
            card.append(categoryBadge(key));

            const count = document.createElement('strong');
            count.textContent = String(total);
            count.setAttribute('aria-label', `${label}: ${total}`);
            card.appendChild(count);
            grid.appendChild(card);
        });

        section.appendChild(grid);
        return section;
    }

    function roleBadge(role, label) {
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
            author: `<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20.4 3.6c-3.7-.7-7 .2-9.3 2.6C8.9 8.4 7.8 11.5 8 15l-4.2 4.2 1 1L9 16c3.5.2 6.6-.9 8.8-3.1 2.4-2.4 3.3-5.6 2.6-9.3Z"/><path d="M7.8 16.2 15.8 8.2"/></svg>`,
            admin: `<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 2.8 19 5.6v5.8c0 4.4-2.7 7.8-7 9.8-4.3-2-7-5.4-7-9.8V5.6L12 2.8Z"/><path d="m12 7 1.15 2.35 2.6.38-1.88 1.83.44 2.59L12 12.93l-2.31 1.22.44-2.59-1.88-1.83 2.6-.38L12 7Z"/></svg>`,
            moderator: `<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 3 18.5 5.6v5.3c0 4-2.5 7-6.5 8.9-4-1.9-6.5-4.9-6.5-8.9V5.6L12 3Z"/><path d="M9 14.8 15.7 8.1"/><path d="m14.2 7.6 2.2-1.1-1.1 2.2"/><path d="m8.2 15.6-1.4 1.4"/></svg>`,
            collaborator: `<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9.7 14.3 7.9 16.1a3.1 3.1 0 0 1-4.4-4.4l3-3a3.1 3.1 0 0 1 4.4 0"/><path d="m14.3 9.7 1.8-1.8a3.1 3.1 0 1 1 4.4 4.4l-3 3a3.1 3.1 0 0 1-4.4 0"/><path d="m8.7 15.3 6.6-6.6"/></svg>`,
            reader: `<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3.5 5.5c3.4-.8 6-.2 8.5 1.7v11c-2.5-1.9-5.1-2.5-8.5-1.7v-11Z"/><path d="M20.5 5.5c-3.4-.8-6-.2-8.5 1.7v11c2.5-1.9 5.1-2.5 8.5-1.7v-11Z"/></svg>`
        };

        badge.innerHTML = svgByRole[safeRole];
        return badge;
    }

    function roleOptions(actorRole, currentRole) {
        const roles = actorRole === 'author'
            ? ['admin', 'moderator', 'collaborator', 'reader']
            : ['moderator', 'collaborator', 'reader'];

        if (!roles.includes(currentRole)) {
            roles.unshift(currentRole);
        }

        return [...new Set(roles)];
    }

    function buildUsers(data) {
        const section = document.createElement('section');
        section.className = 'reader-control-section';
        section.innerHTML = '<h2>Reader Accounts</h2>';

        const tableWrap = document.createElement('div');
        tableWrap.className = 'reader-control-table-wrap';
        const table = document.createElement('table');
        table.className = 'reader-control-table';
        table.innerHTML = `
            <thead>
                <tr>
                    <th>Reader</th>
                    <th>Account ID</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Referral</th>
                    <th>Comments</th>
                    <th>Votes cast</th>
                    <th>Votes received</th>
                    <th>Created</th>
                    <th>Controls</th>
                </tr>
            </thead>
            <tbody></tbody>
        `;

        const tbody = table.querySelector('tbody');

        data.users.forEach((user) => {
            const tr = document.createElement('tr');

            const identity = document.createElement('td');
            identity.className = 'reader-control-identity';

            const nameWrap = document.createElement('span');
            nameWrap.className = 'reader-control-user-tip';
            nameWrap.setAttribute('tabindex', '0');
            nameWrap.setAttribute('aria-label', `${user.display_name} registration details`);

            const name = document.createElement('strong');
            name.textContent = user.display_name;
            nameWrap.appendChild(name);

            const detailTip = document.createElement('span');
            detailTip.className = 'reader-control-user-tip-card';

            const referralText = user.referral_source
                ? (user.referral_source === 'other' && user.referral_other
                    ? `Other: ${user.referral_other}`
                    : user.referral_source)
                : 'Not provided';

            const detailRows = [
                ['Display name', user.display_name || 'Unavailable'],
                ['Username / provider ID', user.provider === 'local'
                    ? `@${user.provider_user_id}`
                    : `${user.provider}: ${user.provider_user_id}`],
                ['Account UUID', user.account_uuid || `legacy-${user.id}`],
                ['Registered', user.created_at || 'Unavailable'],
                ['Referral', referralText],
                ['IP address', user.registration_ip || 'Unavailable'],
                ['Browser / User-Agent', user.registration_user_agent || 'Unavailable'],
                ['Browser language(s)', user.registration_accept_language || 'Unavailable'],
                ['Browser timezone', user.registration_timezone || 'Unavailable'],
                ['Referring page', user.registration_referrer || 'Unavailable']
            ];

            detailRows.forEach(([label, value]) => {
                const row = document.createElement('span');
                row.className = 'reader-control-user-tip-row';

                const key = document.createElement('strong');
                key.textContent = `${label}:`;

                const val = document.createElement('span');
                val.textContent = String(value);

                row.append(key, val);
                detailTip.appendChild(row);
            });

            nameWrap.appendChild(detailTip);

            const username = document.createElement('div');
            username.className = 'reader-control-muted';
            username.textContent = user.provider === 'local'
                ? `@${user.provider_user_id}`
                : `${user.provider}: ${user.provider_user_id}`;

            identity.append(nameWrap, username);

            const accountId = document.createElement('td');
            const code = document.createElement('code');
            code.textContent = user.account_id;
            accountId.appendChild(code);

            const roleCell = document.createElement('td');
            if (user.can_manage) {
                const select = document.createElement('select');
                select.className = 'reader-control-select';
                roleOptions(data.actor.role, user.role).forEach((role) => {
                    const option = document.createElement('option');
                    option.value = role;
                    option.textContent = role.charAt(0).toUpperCase() + role.slice(1);
                    option.selected = role === user.role;
                    select.appendChild(option);
                });
                select.addEventListener('change', async () => {
                    try {
                        await api('set_role', {user_id: user.id, role: select.value});
                        await load();
                    } catch (error) {
                        window.alert(error.message);
                        await load();
                    }
                });
                roleCell.appendChild(select);
            } else {
                roleCell.appendChild(roleBadge(user.role, user.role_label));
            }

            const statusCell = document.createElement('td');
            const statuses = [];
            statuses.push(user.account_status === 'pending_delete' ? 'Pending deletion' : 'Active');
            if (Number(user.blocked) === 1) statuses.push('Blocked');
            statusCell.textContent = statuses.join(' · ');

            if (user.deletion_finalize_at) {
                const deadline = document.createElement('div');
                deadline.className = 'reader-control-muted';
                deadline.textContent = `Finalizes: ${user.deletion_finalize_at} UTC`;
                statusCell.appendChild(deadline);
            }

            const referral = document.createElement('td');
            if (user.referral_source) {
                referral.textContent = user.referral_source === 'other' && user.referral_other
                    ? `Other: ${user.referral_other}`
                    : user.referral_source;
            } else {
                referral.textContent = '—';
            }

            const commentCount = document.createElement('td');
            commentCount.textContent = String(Number(user.comment_count || 0));

            const votesCast = document.createElement('td');
            votesCast.textContent = String(Number(user.votes_cast || 0));

            const votesReceived = document.createElement('td');
            votesReceived.className = 'reader-control-vote-summary';
            votesReceived.innerHTML = `<span class="is-up">▲ ${Number(user.upvotes_received || 0)}</span> <span class="is-down">▼ ${Number(user.downvotes_received || 0)}</span>`;

            const created = document.createElement('td');
            created.textContent = user.created_at;

            const controls = document.createElement('td');
            controls.className = 'reader-control-actions';

            if (user.can_manage) {
                if (['reader', 'collaborator'].includes(user.role)) {
                    const promoteLabel = user.role === 'reader'
                        ? 'Promote to Collaborator'
                        : 'Promote to Moderator';

                    controls.appendChild(
                        button(promoteLabel, async () => {
                            if (!window.confirm(`${promoteLabel}: ${user.display_name}?`)) return;
                            try {
                                await api('promote_user', {user_id: user.id});
                                await load();
                            } catch (error) {
                                window.alert(error.message);
                            }
                        }, 'is-promote')
                    );
                }

                controls.appendChild(
                    button(
                        Number(user.blocked) === 1 ? 'Unblock' : 'Block',
                        async () => {
                            if (!window.confirm(`${Number(user.blocked) === 1 ? 'Unblock' : 'Block'} ${user.display_name}?`)) return;
                            try {
                                await api('set_blocked', {
                                    user_id: user.id,
                                    blocked: Number(user.blocked) === 1 ? '0' : '1'
                                });
                                await load();
                            } catch (error) {
                                window.alert(error.message);
                            }
                        }
                    )
                );

                if (user.account_status === 'pending_delete') {
                    controls.appendChild(
                        button('Restore account', async () => {
                            if (!window.confirm(`Restore ${user.display_name}'s account and unmask their comments?`)) return;
                            try {
                                await api('restore_account', {user_id: user.id});
                                await load();
                            } catch (error) {
                                window.alert(error.message);
                            }
                        }, 'is-restore')
                    );
                }
            } else {
                controls.textContent = 'Protected';
            }

            tr.append(
                identity,
                accountId,
                roleCell,
                statusCell,
                referral,
                commentCount,
                votesCast,
                votesReceived,
                created,
                controls
            );
            tbody.appendChild(tr);
        });

        tableWrap.appendChild(table);
        section.appendChild(tableWrap);
        return section;
    }

    function buildComments(data) {
        const section = document.createElement('section');
        section.className = 'reader-control-section';
        section.innerHTML = '<h2>Recent Comments</h2><p class="reader-control-muted">Hidden comments are moderation escalations and are shown first for Author/Admin review. Latest 100 comments are shown.</p>';

        const list = document.createElement('div');
        list.className = 'reader-control-comments';

        data.comments.forEach((comment) => {
            const item = document.createElement('article');
            item.className = 'reader-control-comment';

            const meta = document.createElement('div');
            meta.className = 'comment-meta';
            meta.appendChild(document.createTextNode(`${comment.display_name} `));
            meta.appendChild(roleBadge(comment.role, comment.role_label, comment.role_icon));
            meta.appendChild(document.createTextNode(` · #${comment.id} · ${comment.created_at}`));

            const details = document.createElement('div');
            details.className = 'reader-control-comment-details';
            details.appendChild(categoryBadge(comment.category || 'general'));

            const votes = document.createElement('span');
            votes.className = 'reader-control-vote-summary';
            votes.innerHTML = `<span class="is-up">▲ ${Number(comment.upvotes || 0)}</span> <span class="is-down">▼ ${Number(comment.downvotes || 0)}</span> <span class="is-score">Score ${Number(comment.vote_score || 0)}</span>`;
            details.appendChild(votes);

            if (comment.parent_id) {
                const reply = document.createElement('span');
                reply.className = 'reader-control-reply-label';
                reply.textContent = `Reply to #${comment.parent_id}`;
                details.appendChild(reply);
            }

            const location = document.createElement('div');
            location.className = 'reader-control-muted';
            location.textContent = `${comment.book_slug} / ${comment.section_slug} / ${comment.paragraph_key}`;

            const body = document.createElement('div');
            body.className = 'comment-body';
            body.textContent = comment.body;

            const flags = document.createElement('div');
            flags.className = 'reader-control-muted';
            const flagParts = [`Status: ${comment.status}`];
            if (comment.status === 'hidden') flagParts.push('Escalated for Author/Admin review');
            if (comment.edited_at) flagParts.push(`Edited: ${comment.edited_at}`);
            if (comment.deleted_by_user_at) flagParts.push(`Reader deleted: ${comment.deleted_by_user_at}`);
            if (Number(comment.account_hidden) === 1) flagParts.push('Account-hidden');
            flags.textContent = flagParts.join(' · ');

            const actions = document.createElement('div');
            actions.className = 'reader-control-actions';

            [
                ['Visible', 'visible'],
                ['Resolve', 'resolved'],
                ['Hide', 'hidden']
            ].forEach(([label, status]) => {
                actions.appendChild(button(label, async () => {
                    try {
                        await api('moderate_comment', {comment_id: comment.id, status});
                        await load();
                    } catch (error) {
                        window.alert(error.message);
                    }
                }));
            });

            if (['author', 'admin'].includes(data.actor.role)) {
                actions.appendChild(button('Block Reader', async () => {
                    if (!window.confirm(`Block ${comment.display_name}?`)) return;
                    try {
                        await api('block_comment_author', {user_id: comment.user_id});
                        await load();
                    } catch (error) {
                        window.alert(error.message);
                    }
                }, 'is-danger'));
            }

            if (['author', 'admin'].includes(data.actor.role) && comment.deleted_by_user_at && Number(comment.account_hidden) !== 1) {
                actions.appendChild(button('Unmask / Restore', async () => {
                    if (!window.confirm('Restore this reader-deleted comment to normal visibility?')) return;
                    try {
                        await api('restore_deleted_comment', {comment_id: comment.id});
                        await load();
                    } catch (error) {
                        window.alert(error.message);
                    }
                }, 'is-restore'));
            }

            item.classList.toggle('is-escalated', comment.status === 'hidden');
            item.append(meta, details, location, body, flags, actions);
            list.appendChild(item);
        });

        if (!data.comments.length) {
            list.textContent = 'No comments yet.';
        }

        section.appendChild(list);
        return section;
    }


    function buildRoleLegend() {
        const box = document.createElement('section');
        box.className = 'reader-control-section reader-role-legend';

        const heading = document.createElement('h2');
        heading.textContent = 'Roles';
        box.appendChild(heading);

        const grid = document.createElement('div');
        grid.className = 'reader-role-grid';

        const roles = [
            ['author', 'Author', 'Full control: roles, accounts, moderation, recovery, unmasking.'],
            ['admin', 'Admin', 'Account administration, promotion through Moderator, moderation, recovery, unmasking; cannot create another Author.'],
            ['moderator', 'Moderator', 'Can hide/unhide questionable comments for Author/Admin review; no control-panel, account, role, resolve, or block access.'],
            ['collaborator', 'Collaborator', 'Trusted participant with normal ownership controls.'],
            ['reader', 'Reader', 'Normal commenting, voting, plus edit/delete of their own comments.']
        ];

        roles.forEach(([role, label, description]) => {
            grid.appendChild(roleBadge(role, label));
            const text = document.createElement('span');
            const strong = document.createElement('strong');
            strong.textContent = label;
            text.append(strong, document.createTextNode(`: ${description}`));
            grid.appendChild(text);
        });

        box.appendChild(grid);
        return box;
    }


    async function load() {
        root.innerHTML = '<p class="comments-status">Loading control panel…</p>';
        try {
            const data = await api();
            root.innerHTML = '';
            root.appendChild(buildSummary(data.counts));
            root.appendChild(buildCategorySummary(data.category_counts));
            root.appendChild(buildRoleLegend());
            if (['author', 'admin'].includes(data.actor.role)) {
                root.appendChild(buildUsers(data));
            }
            root.appendChild(buildComments(data));
        } catch (error) {
            root.innerHTML = '';
            const message = document.createElement('p');
            message.className = 'comments-status is-error';
            message.textContent = error.message;
            root.appendChild(message);
        }
    }

    load();
})();
