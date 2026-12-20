(() => {
    'use strict';

    const root = document.getElementById('gallery-comment-control-panel');
    if (!root) return;
    const csrf = root.dataset.csrf || '';

    const categoryLabels = {
        general: 'General',
        compliment: 'Compliment',
        question: 'Question',
        technique: 'Technique',
        materials: 'Materials',
        detail: 'Detail',
        suggestion: 'Suggestion',
        correction: 'Correction'
    };

    async function api(action = 'overview', values = null) {
        const options = {
            credentials: 'same-origin',
            cache: 'no-store'
        };
        let url = `/gallery/admin-api.php?action=${encodeURIComponent(action)}`;

        if (values !== null) {
            url = '/gallery/admin-api.php';
            options.method = 'POST';
            options.headers = {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-CSRF-Token': csrf
            };
            options.body = new URLSearchParams({action, ...values});
        }

        const response = await fetch(url, options);
        const data = await response.json();
        if (!response.ok || !data.ok) {
            throw new Error(data.error || 'Gallery control-panel request failed.');
        }
        return data;
    }

    function el(tag, className = '', text = '') {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text) node.textContent = text;
        return node;
    }

    function buildSummary(counts) {
        const wrap = el('div', 'reader-control-summary');
        const items = [
            ['Comments', counts.comments],
            ['Visible', counts.visible],
            ['Hidden', counts.hidden],
            ['Replies', counts.replies],
            ['Upvotes', counts.upvotes],
            ['Downvotes', counts.downvotes],
            ['Photo likes', counts.likes],
            ['Photo dislikes', counts.dislikes]
        ];

        items.forEach(([label, value]) => {
            const card = el('div', 'reader-control-summary-card');
            card.append(el('strong', '', String(value)), el('span', '', label));
            wrap.appendChild(card);
        });
        return wrap;
    }

    function buildCategories(counts) {
        const section = el('section', 'reader-control-section');
        section.appendChild(el('h2', '', 'Comments by Category'));
        const grid = el('div', 'reader-control-category-summary');
        Object.entries(categoryLabels).forEach(([key, label]) => {
            const card = el('div', 'reader-control-category-card');
            const badge = el('span', `comment-category is-${key}`, label);
            const count = el('strong', '', String(Number(counts?.[key] || 0)));
            card.append(badge, count);
            grid.appendChild(card);
        });
        section.appendChild(grid);
        return section;
    }

    function actionButton(label, onClick, danger = false) {
        const button = el('button', `comment-action-button${danger ? ' is-danger' : ''}`, label);
        button.type = 'button';
        button.addEventListener('click', onClick);
        return button;
    }

    function buildComments(comments) {
        const section = el('section', 'reader-control-section');
        section.appendChild(el('h2', '', 'Recent Gallery Comments'));

        if (!comments.length) {
            section.appendChild(el('p', 'reader-control-muted', 'No gallery comments yet.'));
            return section;
        }

        const list = el('div', 'reader-control-comments');
        comments.forEach((comment) => {
            const item = el('article', `reader-control-comment${comment.status === 'hidden' ? ' is-escalated' : ''}`);
            const top = el('div', 'gallery-admin-comment-topline');
            const identity = el('strong', '', comment.display_name);
            const meta = el('span', 'reader-control-muted', `${comment.created_at} · ${categoryLabels[comment.category] || comment.category}`);
            top.append(identity, meta);

            const location = el('div', 'gallery-admin-comment-location');
            const link = document.createElement('a');
            link.href = `/gallery/photo.php?album=${encodeURIComponent(comment.album_slug)}&photo=${encodeURIComponent(comment.photo_name)}`;
            link.textContent = `${comment.album_slug} / ${comment.photo_name}`;
            location.appendChild(link);

            const body = el('div', 'comment-body', comment.body);
            const stats = el('div', 'reader-control-muted', `▲ ${comment.upvotes}  ▼ ${comment.downvotes}${comment.parent_id ? ' · Reply' : ''} · ${comment.status}`);
            const actions = el('div', 'reader-control-actions');

            if (comment.status === 'hidden') {
                actions.appendChild(actionButton('Unhide', async () => {
                    await api('set_status', {comment_id: comment.id, status: 'visible'});
                    await load();
                }));
            } else {
                actions.appendChild(actionButton('Hide', async () => {
                    await api('set_status', {comment_id: comment.id, status: 'hidden'});
                    await load();
                }));
            }

            actions.appendChild(actionButton('Delete', async () => {
                if (!window.confirm('Permanently delete this gallery comment and its replies/votes?')) return;
                await api('delete', {comment_id: comment.id});
                await load();
            }, true));

            item.append(top, location, body, stats, actions);
            list.appendChild(item);
        });
        section.appendChild(list);
        return section;
    }

    async function load() {
        root.replaceChildren(el('p', 'comments-status', 'Loading gallery comment controls…'));
        try {
            const data = await api();
            root.replaceChildren(
                buildSummary(data.counts),
                buildCategories(data.category_counts),
                buildComments(data.comments)
            );
        } catch (error) {
            root.replaceChildren(el('p', 'comments-status', error instanceof Error ? error.message : 'Unable to load gallery comment controls.'));
        }
    }

    load();
})();
