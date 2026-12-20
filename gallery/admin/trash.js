(() => {
    'use strict';

    const root = document.getElementById('gallery-trash-admin');
    if (!root) return;

    const api = root.dataset.api || '/gallery/admin/trash-api.php';
    const csrf = root.dataset.csrf || '';
    const status = root.querySelector('.gallery-trash-status');
    const list = root.querySelector('.gallery-trash-list');

    const setStatus = (message, isError = false) => {
        if (!status) return;
        status.textContent = message;
        status.classList.toggle('is-error', isError);
    };

    const escapeText = (value) => String(value ?? '');

    const restore = async (item, button) => {
        const confirmed = window.confirm(`Restore ${item.photo} to ${item.album}?`);
        if (!confirmed) return;
        button.disabled = true;
        setStatus(`Restoring ${item.photo}...`);
        try {
            const body = new URLSearchParams({ action: 'restore', id: item.id });
            const response = await fetch(api, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-Token': csrf,
                },
                credentials: 'same-origin',
                body,
            });
            const data = await response.json().catch(() => ({ ok: false, error: 'Invalid server response.' }));
            if (!response.ok || !data.ok) {
                throw new Error(data.error || `Request failed (${response.status}).`);
            }
            await load();
            setStatus(`${item.photo} restored to ${item.album}.`);
        } catch (error) {
            setStatus(error.message || 'Unable to restore photo.', true);
            button.disabled = false;
        }
    };

    const render = (items) => {
        if (!list) return;
        list.replaceChildren();
        if (!Array.isArray(items) || items.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'gallery-trash-empty';
            empty.textContent = 'Gallery Trash is empty.';
            list.appendChild(empty);
            return;
        }

        items.forEach((item) => {
            const row = document.createElement('article');
            row.className = 'gallery-trash-item';

            const details = document.createElement('div');
            details.className = 'gallery-trash-details';

            const title = document.createElement('h2');
            title.textContent = escapeText(item.photo);

            const album = document.createElement('p');
            album.innerHTML = '<strong>Original album:</strong> ';
            album.appendChild(document.createTextNode(escapeText(item.album)));

            const deleted = document.createElement('p');
            const when = item.deleted_at ? new Date(item.deleted_at) : null;
            const whenText = when && !Number.isNaN(when.getTime()) ? when.toLocaleString() : escapeText(item.deleted_at);
            deleted.textContent = `Moved to trash: ${whenText} by ${escapeText(item.deleted_by)}`;

            details.append(title, album, deleted);

            const actions = document.createElement('div');
            actions.className = 'gallery-trash-actions';
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'site-button';
            button.textContent = 'Restore Photo';
            button.disabled = item.restore_available === false;
            button.title = item.restore_available === false ? 'Original album no longer exists.' : '';
            button.addEventListener('click', () => restore(item, button));
            actions.appendChild(button);

            row.append(details, actions);
            list.appendChild(row);
        });
    };

    const load = async () => {
        setStatus('Loading Gallery Trash...');
        try {
            const response = await fetch(`${api}?action=list`, { credentials: 'same-origin' });
            const data = await response.json().catch(() => ({ ok: false, error: 'Invalid server response.' }));
            if (!response.ok || !data.ok) {
                throw new Error(data.error || `Request failed (${response.status}).`);
            }
            render(data.items || []);
            setStatus(`${(data.items || []).length} photo${(data.items || []).length === 1 ? '' : 's'} in Gallery Trash.`);
        } catch (error) {
            setStatus(error.message || 'Unable to load Gallery Trash.', true);
        }
    };

    load();
})();
