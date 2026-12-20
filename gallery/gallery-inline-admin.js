(() => {
    'use strict';

    const app = document.getElementById('gallery-inline-admin');
    if (!app) return;

    const api = app.dataset.api || '/gallery/admin/upload-api.php';
    const trashApi = app.dataset.trashApi || '/gallery/admin/trash-api.php';
    const csrf = app.dataset.csrf || '';
    const album = app.dataset.album || '';
    const photo = app.dataset.photo || '';

    const setStatus = (type, message, isError = false) => {
        const status = document.querySelector(`[data-gallery-edit-status="${type}"]`);
        if (!status) return;
        status.textContent = message;
        status.classList.toggle('is-error', isError);
    };

    const displayFor = (type) => document.querySelector(`[data-gallery-description-display="${type}"]`);
    const formFor = (type) => document.querySelector(`[data-gallery-edit-form="${type}"]`);
    const openerFor = (type) => document.querySelector(`[data-gallery-edit-open="${type}"]`);

    const openEditor = (type) => {
        const form = formFor(type);
        const display = displayFor(type);
        const opener = openerFor(type);
        if (!form || !display) return;
        display.hidden = true;
        form.hidden = false;
        if (opener) opener.hidden = true;
        setStatus(type, '');
        form.querySelector('textarea')?.focus();
    };

    const closeEditor = (type) => {
        const form = formFor(type);
        const display = displayFor(type);
        const opener = openerFor(type);
        if (!form || !display) return;
        form.hidden = true;
        display.hidden = false;
        if (opener) opener.hidden = false;
        setStatus(type, '');
    };

    const post = async (action, fields) => {
        const body = new URLSearchParams({ action, ...fields });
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
        return data;
    };

    const updateDisplay = (type, value) => {
        const display = displayFor(type);
        if (!display) return;
        if (value) {
            display.textContent = value;
            display.classList.remove('gallery-description-empty');
        } else {
            display.textContent = type === 'album'
                ? 'No album description has been added yet.'
                : 'No photo description has been added yet.';
            display.classList.add('gallery-description-empty');
        }
    };

    document.querySelectorAll('[data-gallery-edit-open]').forEach((button) => {
        button.addEventListener('click', () => openEditor(button.dataset.galleryEditOpen));
    });

    document.querySelectorAll('[data-gallery-edit-cancel]').forEach((button) => {
        button.addEventListener('click', () => closeEditor(button.dataset.galleryEditCancel));
    });

    document.querySelectorAll('[data-gallery-edit-form]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const type = form.dataset.galleryEditForm;
            const textarea = form.querySelector('textarea');
            const value = textarea ? textarea.value.trim() : '';
            const submit = form.querySelector('button[type="submit"]');
            if (submit) submit.disabled = true;
            setStatus(type, 'Saving...');

            try {
                if (type === 'album') {
                    await post('update_album', { album, description: value });
                } else if (type === 'photo') {
                    if (!photo) throw new Error('Photo identifier is missing.');
                    await post('save_photo_metadata', {
                        album,
                        cover: '',
                        descriptions: JSON.stringify({ [photo]: value }),
                    });
                }
                updateDisplay(type, value);
                closeEditor(type);
            } catch (error) {
                setStatus(type, error.message || 'Unable to save description.', true);
            } finally {
                if (submit) submit.disabled = false;
            }
        });
    });

    const sortableGrid = document.querySelector('[data-gallery-photo-sortable]');
    const sortStatus = document.querySelector('[data-gallery-photo-sort-status]');
    let draggingPhoto = null;
    let savingOrder = false;

    const setSortStatus = (message, isError = false) => {
        if (!sortStatus) return;
        sortStatus.textContent = message;
        sortStatus.classList.toggle('is-error', isError);
    };

    const clearPhotoDropIndicators = () => {
        if (!sortableGrid) return;
        sortableGrid.querySelectorAll('.is-drop-before, .is-drop-after').forEach((card) => {
            card.classList.remove('is-drop-before', 'is-drop-after');
        });
    };

    const savePhotoOrder = async () => {
        if (!sortableGrid || savingOrder) return;
        const order = Array.from(sortableGrid.querySelectorAll('[data-gallery-photo-card]'))
            .map((card) => card.dataset.photo || '')
            .filter(Boolean);

        savingOrder = true;
        sortableGrid.classList.add('is-saving-order');
        setSortStatus('Saving photo order...');
        try {
            await post('reorder_photos', { album, order: JSON.stringify(order) });
            setSortStatus('Photo order saved.');
        } catch (error) {
            setSortStatus(error.message || 'Unable to save photo order.', true);
        } finally {
            savingOrder = false;
            sortableGrid.classList.remove('is-saving-order');
        }
    };

    const reorderPhoto = async (dragged, target, placeAfter) => {
        if (!sortableGrid || !dragged || !target || dragged === target) return;

        const cards = Array.from(sortableGrid.querySelectorAll('[data-gallery-photo-card]'));
        const current = cards.map((card) => card.dataset.photo || '').filter(Boolean);
        const draggedPhoto = dragged.dataset.photo || '';
        const targetPhoto = target.dataset.photo || '';
        if (!draggedPhoto || !targetPhoto) return;

        const next = current.filter((name) => name !== draggedPhoto);
        const targetIndex = next.indexOf(targetPhoto);
        if (targetIndex < 0) return;
        next.splice(targetIndex + (placeAfter ? 1 : 0), 0, draggedPhoto);
        if (current.length === next.length && current.every((name, index) => name === next[index])) return;

        if (placeAfter) {
            target.after(dragged);
        } else {
            target.before(dragged);
        }
        await savePhotoOrder();
    };

    if (sortableGrid) {
        sortableGrid.querySelectorAll('[data-gallery-photo-card]').forEach((card) => {
            const handle = card.querySelector('[data-gallery-photo-drag-handle]');
            if (!handle) return;

            handle.draggable = true;
            handle.addEventListener('dragstart', (event) => {
                if (savingOrder) {
                    event.preventDefault();
                    return;
                }
                draggingPhoto = card;
                card.classList.add('is-dragging');
                setSortStatus('Drop the photo in its new position.');
                if (event.dataTransfer) {
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', card.dataset.photo || '');
                }
            });

            handle.addEventListener('dragend', () => {
                draggingPhoto = null;
                card.classList.remove('is-dragging');
                clearPhotoDropIndicators();
                if (!savingOrder) setSortStatus('Drag photos to change their display order.');
            });

            card.addEventListener('dragover', (event) => {
                if (!draggingPhoto || draggingPhoto === card || savingOrder) return;
                event.preventDefault();
                if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
                clearPhotoDropIndicators();
                const rect = card.getBoundingClientRect();
                const horizontal = rect.width >= rect.height;
                const placeAfter = horizontal
                    ? event.clientX >= rect.left + (rect.width / 2)
                    : event.clientY >= rect.top + (rect.height / 2);
                card.classList.add(placeAfter ? 'is-drop-after' : 'is-drop-before');
            });

            card.addEventListener('dragleave', (event) => {
                if (event.relatedTarget && card.contains(event.relatedTarget)) return;
                card.classList.remove('is-drop-before', 'is-drop-after');
            });

            card.addEventListener('drop', async (event) => {
                if (!draggingPhoto || draggingPhoto === card || savingOrder) return;
                event.preventDefault();
                const rect = card.getBoundingClientRect();
                const horizontal = rect.width >= rect.height;
                const placeAfter = horizontal
                    ? event.clientX >= rect.left + (rect.width / 2)
                    : event.clientY >= rect.top + (rect.height / 2);
                const dragged = draggingPhoto;
                clearPhotoDropIndicators();
                await reorderPhoto(dragged, card, placeAfter);
            });
        });
    }

    const deleteButtonForMove = document.querySelector('[data-gallery-delete-photo]');
    let moveButton = null;
    let moveModal = null;
    let moveDestination = null;
    let moveConfirmButton = null;
    let moveCancelButtons = [];
    let moveStatus = null;
    let moveInProgress = false;

    const buildMoveModal = () => {
        if (!deleteButtonForMove || !photo || moveModal) return;

        moveButton = document.createElement('button');
        moveButton.type = 'button';
        moveButton.className = 'site-button';
        moveButton.dataset.galleryMovePhoto = '';
        moveButton.textContent = 'Move Photo';
        deleteButtonForMove.parentNode.insertBefore(moveButton, deleteButtonForMove);

        const wrapper = document.createElement('div');
        wrapper.innerHTML = `
            <div class="gallery-confirm-modal" data-gallery-move-modal hidden>
                <div class="gallery-confirm-modal-backdrop" data-gallery-move-cancel></div>
                <section class="gallery-confirm-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="gallery-move-photo-title">
                    <h2 id="gallery-move-photo-title">Move Photo</h2>
                    <p>Move this photo to another album or subalbum.</p>
                    <label for="gallery-move-photo-destination">Destination album</label>
                    <select id="gallery-move-photo-destination" data-gallery-move-destination></select>
                    <p class="gallery-photo-delete-status" data-gallery-move-status aria-live="polite"></p>
                    <div class="gallery-confirm-modal-actions">
                        <button type="button" class="site-button" data-gallery-move-confirm>Move Photo</button>
                        <button type="button" class="site-button" data-gallery-move-cancel>Cancel</button>
                    </div>
                </section>
            </div>`;
        moveModal = wrapper.firstElementChild;
        document.body.appendChild(moveModal);
        moveDestination = moveModal.querySelector('[data-gallery-move-destination]');
        moveConfirmButton = moveModal.querySelector('[data-gallery-move-confirm]');
        moveCancelButtons = Array.from(moveModal.querySelectorAll('[data-gallery-move-cancel]'));
        moveStatus = moveModal.querySelector('[data-gallery-move-status]');
    };

    const loadMoveAlbums = async () => {
        const data = await post('move_album_tree', { album });
        const albums = Array.isArray(data.albums) ? data.albums : [];
        moveDestination.replaceChildren();
        for (const item of albums) {
            const slug = String(item.slug || '');
            if (!slug) continue;
            const option = document.createElement('option');
            option.value = slug;
            option.textContent = `${'— '.repeat(Math.max(0, Number(item.depth) || 0))}${String(item.title || slug)}${slug === album ? ' (current album)' : ''}`;
            option.disabled = slug === album;
            moveDestination.appendChild(option);
        }
        const firstAllowed = Array.from(moveDestination.options).find((option) => !option.disabled);
        if (firstAllowed) {
            moveDestination.value = firstAllowed.value;
        } else {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = 'No other albums are available.';
            option.disabled = true;
            moveDestination.appendChild(option);
        }
    };

    const openMoveModal = async () => {
        if (!moveModal || moveInProgress) return;
        moveModal.hidden = false;
        document.body.classList.add('gallery-confirm-modal-open');
        moveStatus.textContent = 'Loading Gallery album tree...';
        moveStatus.classList.remove('is-error');
        moveConfirmButton.disabled = true;
        try {
            await loadMoveAlbums();
            moveStatus.textContent = '';
            moveConfirmButton.disabled = !moveDestination.value;
            moveDestination.focus();
        } catch (error) {
            moveStatus.textContent = error.message || 'Unable to load Gallery album tree.';
            moveStatus.classList.add('is-error');
        }
    };

    const closeMoveModal = () => {
        if (!moveModal || moveInProgress) return;
        moveModal.hidden = true;
        document.body.classList.remove('gallery-confirm-modal-open');
        moveButton?.focus();
    };

    if (deleteButtonForMove && photo) {
        buildMoveModal();
        moveButton.addEventListener('click', openMoveModal);
        moveCancelButtons.forEach((button) => button.addEventListener('click', closeMoveModal));

        moveConfirmButton.addEventListener('click', async () => {
            if (moveInProgress) return;
            const destinationAlbum = moveDestination.value || '';
            if (!destinationAlbum) {
                moveStatus.textContent = 'Choose a destination album.';
                moveStatus.classList.add('is-error');
                return;
            }

            moveInProgress = true;
            moveConfirmButton.disabled = true;
            moveCancelButtons.forEach((button) => { button.disabled = true; });
            moveButton.disabled = true;
            moveStatus.textContent = 'Moving photo...';
            moveStatus.classList.remove('is-error');

            try {
                const data = await post('move_photo', {
                    album,
                    photo,
                    destination_album: destinationAlbum,
                });
                moveStatus.textContent = 'Photo moved successfully.';
                window.location.assign(data.photo_url || `/gallery/photo.php?album=${encodeURIComponent(destinationAlbum)}&photo=${encodeURIComponent(photo)}`);
            } catch (error) {
                moveInProgress = false;
                moveConfirmButton.disabled = false;
                moveCancelButtons.forEach((button) => { button.disabled = false; });
                moveButton.disabled = false;
                moveStatus.textContent = error.message || 'Unable to move photo.';
                moveStatus.classList.add('is-error');
            }
        });
    }

    const deleteButton = document.querySelector('[data-gallery-delete-photo]');
    const deleteStatus = document.querySelector('[data-gallery-delete-status]');
    const deleteModal = document.querySelector('[data-gallery-delete-modal]');
    const deleteConfirmButton = document.querySelector('[data-gallery-delete-confirm]');
    const deleteCancelButtons = document.querySelectorAll('[data-gallery-delete-cancel]');
    let deleteInProgress = false;

    const openDeleteModal = () => {
        if (!deleteModal || deleteInProgress) return;
        deleteModal.hidden = false;
        document.body.classList.add('gallery-confirm-modal-open');
        deleteConfirmButton?.focus();
    };

    const closeDeleteModal = () => {
        if (!deleteModal || deleteInProgress) return;
        deleteModal.hidden = true;
        document.body.classList.remove('gallery-confirm-modal-open');
        deleteButton?.focus();
    };

    if (deleteButton && photo && deleteModal && deleteConfirmButton) {
        deleteButton.addEventListener('click', openDeleteModal);

        deleteCancelButtons.forEach((button) => {
            button.addEventListener('click', closeDeleteModal);
        });

        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') return;
            if (moveModal && !moveModal.hidden && !moveInProgress) {
                closeMoveModal();
                return;
            }
            if (!deleteModal.hidden && !deleteInProgress) {
                closeDeleteModal();
            }
        });

        deleteConfirmButton.addEventListener('click', async () => {
            if (deleteInProgress) return;
            deleteInProgress = true;
            deleteConfirmButton.disabled = true;
            deleteCancelButtons.forEach((button) => { button.disabled = true; });
            deleteButton.disabled = true;

            if (deleteStatus) {
                deleteStatus.textContent = 'Moving photo to Gallery Trash...';
                deleteStatus.classList.remove('is-error');
            }

            try {
                const body = new URLSearchParams({ action: 'delete', album, photo });
                const response = await fetch(trashApi, {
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
                window.location.assign(data.album_url || `/gallery/album.php?album=${encodeURIComponent(album)}`);
            } catch (error) {
                if (deleteStatus) {
                    deleteStatus.textContent = error.message || 'Unable to move photo to Gallery Trash.';
                    deleteStatus.classList.add('is-error');
                }
                deleteInProgress = false;
                deleteConfirmButton.disabled = false;
                deleteCancelButtons.forEach((button) => { button.disabled = false; });
                deleteButton.disabled = false;
                deleteModal.hidden = true;
                document.body.classList.remove('gallery-confirm-modal-open');
                deleteButton.focus();
            }
        });
    }
})();
