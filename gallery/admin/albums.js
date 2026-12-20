(() => {
    'use strict';

    const app = document.getElementById('gallery-album-manager');
    if (!app) return;

    const api = app.dataset.api || '/gallery/admin/album-api.php';
    const csrf = app.dataset.csrf || '';
    const tree = document.getElementById('gallery-album-tree');
    const status = document.getElementById('gallery-album-status');
    const createStatus = document.getElementById('gallery-album-create-status');
    const title = document.getElementById('gallery-album-create-title');
    const description = document.getElementById('gallery-album-create-description');
    const parentSelect = document.getElementById('gallery-album-create-parent');
    const createButton = document.getElementById('gallery-album-create');
    const refreshButton = document.getElementById('gallery-album-refresh');
    let albums = [];
    let draggingAlbum = null;

    const setStatus = (node, message, error = false) => {
        node.textContent = message;
        node.classList.toggle('is-error', error);
    };

    const post = async (action, fields) => {
        const body = new URLSearchParams({ action, ...fields });
        const response = await fetch(api, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-CSRF-Token': csrf,
            },
            body,
        });
        const data = await response.json().catch(() => ({ ok: false, error: 'Invalid server response.' }));
        if (!response.ok || !data.ok) throw new Error(data.error || `Request failed (${response.status}).`);
        return data;
    };

    const postCover = async (action, albumId, file = null) => {
        const body = new FormData();
        body.append('action', action);
        body.append('album', albumId);
        if (file) body.append('cover_file', file);

        const response = await fetch('/gallery/admin/category-cover-api.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrf },
            body,
        });
        const data = await response.json().catch(() => ({ ok: false, error: 'Invalid server response.' }));
        if (!response.ok || !data.ok) throw new Error(data.error || `Request failed (${response.status}).`);
        return data;
    };

    const labelFor = (album) => `${'— '.repeat(album.depth)}${album.title}`;

    const rebuildCreateParent = () => {
        const selected = parentSelect.value;
        parentSelect.replaceChildren(new Option('Gallery root', ''));
        albums.forEach((album) => parentSelect.add(new Option(labelFor(album), album.id)));
        if ([...parentSelect.options].some((option) => option.value === selected)) parentSelect.value = selected;
    };

    const allowedParentsFor = (album) => albums.filter((candidate) =>
        candidate.id !== album.id && !candidate.id.startsWith(`${album.id}/`)
    );

    const clearDropIndicators = () => {
        tree.querySelectorAll('.is-drop-before, .is-drop-after').forEach((row) => {
            row.classList.remove('is-drop-before', 'is-drop-after');
        });
    };

    const siblingIdsFor = (parent) => albums
        .filter((candidate) => candidate.parent === parent)
        .map((candidate) => candidate.id);

    const reorderAlbum = async (dragged, target, placeAfter) => {
        if (!dragged || dragged.parent !== target.parent || dragged.id === target.id) return;

        const current = siblingIdsFor(dragged.parent);
        const next = current.filter((id) => id !== dragged.id);
        const targetIndex = next.indexOf(target.id);
        if (targetIndex < 0) return;
        next.splice(targetIndex + (placeAfter ? 1 : 0), 0, dragged.id);

        if (current.length === next.length && current.every((id, index) => id === next[index])) return;

        setStatus(status, `Sorting ${dragged.title}...`);
        try {
            await post('reorder', {
                parent: dragged.parent,
                order: JSON.stringify(next),
            });
            setStatus(status, `${dragged.title} reordered successfully.`);
            await loadAlbums();
        } catch (error) {
            setStatus(status, error.message, true);
        }
    };

    const render = () => {
        tree.replaceChildren();
        if (!albums.length) {
            const empty = document.createElement('p');
            empty.textContent = 'No albums exist yet.';
            tree.appendChild(empty);
            return;
        }

        albums.forEach((album) => {
            const row = document.createElement('div');
            row.className = 'gallery-album-manager-row';
            row.style.setProperty('--gallery-album-depth', String(album.depth));
            row.dataset.albumId = album.id;
            row.dataset.parent = album.parent;

            const dragHandle = document.createElement('button');
            dragHandle.type = 'button';
            dragHandle.className = 'gallery-album-drag-handle';
            dragHandle.draggable = true;
            dragHandle.setAttribute('aria-label', `Drag ${album.title} to reorder within ${album.parent || 'Gallery root'}`);
            dragHandle.title = 'Drag to reorder within this parent';
            dragHandle.textContent = '⋮⋮';
            dragHandle.addEventListener('dragstart', (event) => {
                draggingAlbum = album;
                row.classList.add('is-dragging');
                if (event.dataTransfer) {
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', album.id);
                }
            });
            dragHandle.addEventListener('dragend', () => {
                draggingAlbum = null;
                row.classList.remove('is-dragging');
                clearDropIndicators();
            });

            row.addEventListener('dragover', (event) => {
                if (!draggingAlbum || draggingAlbum.id === album.id || draggingAlbum.parent !== album.parent) return;
                event.preventDefault();
                if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
                clearDropIndicators();
                const rect = row.getBoundingClientRect();
                const placeAfter = event.clientY >= rect.top + (rect.height / 2);
                row.classList.add(placeAfter ? 'is-drop-after' : 'is-drop-before');
            });

            row.addEventListener('dragleave', (event) => {
                if (event.relatedTarget && row.contains(event.relatedTarget)) return;
                row.classList.remove('is-drop-before', 'is-drop-after');
            });

            row.addEventListener('drop', async (event) => {
                if (!draggingAlbum || draggingAlbum.id === album.id || draggingAlbum.parent !== album.parent) return;
                event.preventDefault();
                const rect = row.getBoundingClientRect();
                const placeAfter = event.clientY >= rect.top + (rect.height / 2);
                const dragged = draggingAlbum;
                clearDropIndicators();
                await reorderAlbum(dragged, album, placeAfter);
            });

            const info = document.createElement('div');
            info.className = 'gallery-album-manager-info';
            const name = document.createElement('strong');
            name.textContent = album.title;
            const meta = document.createElement('span');
            meta.textContent = `${album.photos} direct photo${album.photos === 1 ? '' : 's'} · ${album.total_photos} total · ${album.subalbums} subalbum${album.subalbums === 1 ? '' : 's'}`;
            const path = document.createElement('code');
            path.textContent = album.id;
            info.append(name, meta, path);
            if (album.description) {
                const albumDescription = document.createElement('span');
                albumDescription.className = 'gallery-album-manager-description';
                albumDescription.textContent = album.description;
                info.appendChild(albumDescription);
            }

            {
                const cover = document.createElement('div');
                cover.className = 'gallery-category-cover-admin';

                const coverLabel = document.createElement('span');
                coverLabel.className = 'gallery-category-cover-label';
                coverLabel.textContent = 'Custom album cover';

                const preview = document.createElement('div');
                preview.className = 'gallery-category-cover-preview';
                if (album.custom_cover_url) {
                    const img = document.createElement('img');
                    img.src = `${album.custom_cover_url}&v=${Date.now()}`;
                    img.alt = `${album.title} custom album cover`;
                    preview.appendChild(img);
                } else {
                    const empty = document.createElement('span');
                    empty.textContent = 'Using automatic Gallery image';
                    preview.appendChild(empty);
                }

                const coverControls = document.createElement('div');
                coverControls.className = 'gallery-category-cover-controls';

                const input = document.createElement('input');
                input.type = 'file';
                input.accept = 'image/png,image/jpeg,image/webp,image/gif';
                input.setAttribute('aria-label', `Choose custom cover for ${album.title}`);

                const uploadCover = document.createElement('button');
                uploadCover.type = 'button';
                uploadCover.className = 'comment-action-button';
                uploadCover.textContent = album.custom_cover_url ? 'Replace Cover' : 'Upload Cover';
                uploadCover.addEventListener('click', async () => {
                    const file = input.files && input.files[0];
                    if (!file) {
                        setStatus(status, `Choose a cover image for ${album.title}.`, true);
                        return;
                    }
                    uploadCover.disabled = true;
                    setStatus(status, `Uploading custom cover for ${album.title}...`);
                    try {
                        await postCover('upload', album.id, file);
                        setStatus(status, `${album.title} custom cover saved.`);
                        await loadAlbums();
                    } catch (error) {
                        setStatus(status, error.message, true);
                    } finally {
                        uploadCover.disabled = false;
                    }
                });

                coverControls.append(input, uploadCover);

                if (album.custom_cover_url) {
                    const removeCover = document.createElement('button');
                    removeCover.type = 'button';
                    removeCover.className = 'comments-text-action';
                    removeCover.textContent = 'Remove Cover';
                    removeCover.addEventListener('click', async () => {
                        if (!window.confirm(`Remove the custom cover for "${album.title}" and return to the automatic Gallery image?`)) return;
                        removeCover.disabled = true;
                        try {
                            await postCover('remove', album.id);
                            setStatus(status, `${album.title} is using its automatic Gallery image again.`);
                            await loadAlbums();
                        } catch (error) {
                            setStatus(status, error.message, true);
                        } finally {
                            removeCover.disabled = false;
                        }
                    });
                    coverControls.appendChild(removeCover);
                }

                cover.append(coverLabel, preview, coverControls);
                info.appendChild(cover);

                const galleryCover = document.createElement('div');
                galleryCover.className = 'gallery-photo-cover-admin';

                const galleryCoverLabel = document.createElement('span');
                galleryCoverLabel.className = 'gallery-category-cover-label';
                galleryCoverLabel.textContent = 'Gallery photo cover';

                if (!Array.isArray(album.gallery_images) || album.gallery_images.length === 0) {
                    const noPhotos = document.createElement('span');
                    noPhotos.className = 'gallery-photo-cover-empty';
                    noPhotos.textContent = 'No direct photos are available in this album.';
                    galleryCover.append(galleryCoverLabel, noPhotos);
                } else {
                    const galleryPreview = document.createElement('div');
                    galleryPreview.className = 'gallery-category-cover-preview';

                    const galleryPreviewImage = document.createElement('img');
                    const currentPhoto = album.gallery_cover || album.gallery_images[0].filename;
                    const currentEntry = album.gallery_images.find((item) => item.filename === currentPhoto) || album.gallery_images[0];
                    galleryPreviewImage.src = currentEntry.url;
                    galleryPreviewImage.alt = `${album.title} gallery cover preview`;
                    galleryPreview.appendChild(galleryPreviewImage);

                    const galleryControls = document.createElement('div');
                    galleryControls.className = 'gallery-photo-cover-controls';

                    const photoSelect = document.createElement('select');
                    photoSelect.setAttribute('aria-label', `Choose gallery photo cover for ${album.title}`);

                    const automaticOption = new Option('Automatic (first available photo)', '');
                    photoSelect.add(automaticOption);

                    album.gallery_images.forEach((item) => {
                        photoSelect.add(new Option(item.title || item.filename, item.filename));
                    });

                    photoSelect.value = album.gallery_cover || '';

                    const updatePreview = () => {
                        const selected = photoSelect.value;
                        const item = selected
                            ? album.gallery_images.find((candidate) => candidate.filename === selected)
                            : album.gallery_images[0];

                        if (item) {
                            galleryPreviewImage.src = item.url;
                            galleryPreviewImage.alt = `${album.title} gallery cover preview`;
                        }
                    };
                    photoSelect.addEventListener('change', updatePreview);

                    const setGalleryCover = document.createElement('button');
                    setGalleryCover.type = 'button';
                    setGalleryCover.className = 'comment-action-button';
                    setGalleryCover.textContent = 'Set Gallery Photo Cover';
                    setGalleryCover.addEventListener('click', async () => {
                        setGalleryCover.disabled = true;
                        const selected = photoSelect.value;
                        setStatus(
                            status,
                            selected
                                ? `Setting gallery photo cover for ${album.title}...`
                                : `Returning ${album.title} to automatic gallery-photo selection...`
                        );

                        try {
                            await post('set_gallery_cover', {
                                album: album.id,
                                photo: selected,
                            });

                            if (album.custom_cover_url) {
                                setStatus(
                                    status,
                                    `${album.title} gallery photo selection saved. The uploaded custom cover still has priority until you remove it.`
                                );
                            } else {
                                setStatus(
                                    status,
                                    selected
                                        ? `${album.title} gallery photo cover saved.`
                                        : `${album.title} now uses the automatic gallery-photo cover.`
                                );
                            }

                            await loadAlbums();
                        } catch (error) {
                            setStatus(status, error.message, true);
                        } finally {
                            setGalleryCover.disabled = false;
                        }
                    });

                    galleryControls.append(photoSelect, setGalleryCover);

                    if (album.gallery_cover) {
                        const selectedNote = document.createElement('span');
                        selectedNote.className = 'gallery-photo-cover-current';
                        selectedNote.textContent = `Selected: ${album.gallery_cover}`;
                        galleryControls.appendChild(selectedNote);
                    }

                    if (album.custom_cover_url) {
                        const priorityNote = document.createElement('span');
                        priorityNote.className = 'gallery-photo-cover-priority-note';
                        priorityNote.textContent = 'Custom uploaded cover currently has priority.';
                        galleryControls.appendChild(priorityNote);
                    }

                    galleryCover.append(galleryCoverLabel, galleryPreview, galleryControls);
                }

                info.appendChild(galleryCover);
            }

            const editPanel = document.createElement('div');
            editPanel.className = 'gallery-album-edit-panel';
            editPanel.hidden = true;

            const editGrid = document.createElement('div');
            editGrid.className = 'gallery-album-edit-grid';

            const editTitleLabel = document.createElement('label');
            editTitleLabel.textContent = 'Album name';
            const editTitle = document.createElement('input');
            editTitle.type = 'text';
            editTitle.maxLength = 120;
            editTitle.autocomplete = 'off';
            editTitle.value = album.title;
            editTitleLabel.appendChild(editTitle);

            const editParentLabel = document.createElement('label');
            editParentLabel.textContent = 'Parent album';
            const editParent = document.createElement('select');
            editParent.setAttribute('aria-label', `Parent album for ${album.title}`);
            editParent.add(new Option('Gallery root', ''));
            allowedParentsFor(album).forEach((candidate) => editParent.add(new Option(labelFor(candidate), candidate.id)));
            editParent.value = album.parent;
            editParentLabel.appendChild(editParent);

            editGrid.append(editTitleLabel, editParentLabel);

            const editDescriptionLabel = document.createElement('label');
            editDescriptionLabel.textContent = 'Album description';
            const editDescription = document.createElement('textarea');
            editDescription.rows = 4;
            editDescription.maxLength = 4000;
            editDescription.value = album.description || '';
            editDescriptionLabel.appendChild(editDescription);

            const editActions = document.createElement('div');
            editActions.className = 'gallery-album-edit-actions';

            const saveEdit = document.createElement('button');
            saveEdit.type = 'button';
            saveEdit.className = 'comment-submit-button';
            saveEdit.textContent = 'Save Changes';

            const cancelEdit = document.createElement('button');
            cancelEdit.type = 'button';
            cancelEdit.className = 'comments-text-action';
            cancelEdit.textContent = 'Cancel';

            cancelEdit.addEventListener('click', () => {
                editTitle.value = album.title;
                editParent.value = album.parent;
                editDescription.value = album.description || '';
                editPanel.hidden = true;
                setStatus(status, '');
            });

            saveEdit.addEventListener('click', async () => {
                const nextTitle = editTitle.value.trim();
                if (!nextTitle) {
                    setStatus(status, 'Album name is required.', true);
                    editTitle.focus();
                    return;
                }

                saveEdit.disabled = true;
                cancelEdit.disabled = true;
                setStatus(status, `Saving ${album.title}...`);
                try {
                    const data = await post('edit', {
                        album: album.id,
                        title: nextTitle,
                        parent: editParent.value,
                        description: editDescription.value.trim(),
                    });
                    setStatus(status, `${data.title || nextTitle} saved successfully.`);
                    await loadAlbums();
                } catch (error) {
                    setStatus(status, error.message, true);
                } finally {
                    saveEdit.disabled = false;
                    cancelEdit.disabled = false;
                }
            });

            editActions.append(saveEdit, cancelEdit);
            editPanel.append(editGrid, editDescriptionLabel, editActions);

            const controls = document.createElement('div');
            controls.className = 'gallery-album-manager-controls';

            const edit = document.createElement('button');
            edit.type = 'button';
            edit.className = 'comment-action-button';
            edit.textContent = 'Edit Album';
            edit.addEventListener('click', () => {
                editPanel.hidden = !editPanel.hidden;
                if (!editPanel.hidden) {
                    editTitle.focus();
                    editTitle.select();
                }
            });

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'comment-action-button';
            remove.textContent = 'Delete';
            remove.addEventListener('click', async () => {
                const isNotEmpty = album.total_photos > 0 || album.subalbums > 0;
                if (isNotEmpty) {
                    const detail = `${album.total_photos} photo${album.total_photos === 1 ? '' : 's'}${album.subalbums ? ` and ${album.subalbums} direct subalbum${album.subalbums === 1 ? '' : 's'}` : ''}`;
                    if (!window.confirm(`Delete "${album.title}"?\n\nThis album is not empty (${detail}). Its photos and every nested subalbum will be permanently deleted.`)) {
                        return;
                    }
                }

                remove.disabled = true;
                setStatus(status, `Deleting ${album.title}...`);
                try {
                    await post('delete', { album: album.id, confirm: isNotEmpty ? '1' : '0' });
                    setStatus(status, `${album.title} deleted.`);
                    await loadAlbums();
                } catch (error) {
                    setStatus(status, error.message, true);
                } finally {
                    remove.disabled = false;
                }
            });

            const open = document.createElement('a');
            open.href = `/gallery/album.php?album=${encodeURIComponent(album.id)}`;
            open.textContent = 'Open';
            controls.append(edit, remove, open);
            row.append(dragHandle, info, editPanel, controls);
            tree.appendChild(row);
        });
    };

    const loadAlbums = async () => {
        setStatus(status, 'Loading album structure...');
        try {
            const response = await fetch(`${api}?action=list`, { credentials: 'same-origin' });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Unable to load albums.');
            albums = Array.isArray(data.albums) ? data.albums : [];
            rebuildCreateParent();
            render();
            setStatus(status, '');
        } catch (error) {
            setStatus(status, error.message, true);
        }
    };

    createButton.addEventListener('click', async () => {
        const albumTitle = title.value.trim();
        if (!albumTitle) {
            setStatus(createStatus, 'Enter an album name.', true);
            title.focus();
            return;
        }
        createButton.disabled = true;
        setStatus(createStatus, 'Creating album...');
        try {
            await post('create', {
                title: albumTitle,
                description: description.value.trim(),
                parent: parentSelect.value,
            });
            title.value = '';
            description.value = '';
            setStatus(createStatus, 'Album created.');
            await loadAlbums();
        } catch (error) {
            setStatus(createStatus, error.message, true);
        } finally {
            createButton.disabled = false;
        }
    });

    refreshButton.addEventListener('click', loadAlbums);
    loadAlbums();
})();
