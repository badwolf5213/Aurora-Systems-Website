(() => {
    'use strict';

    const config = window.galleryImageToolsConfig || {};
    const apiUrl = config.apiUrl || '/gallery/admin/image-tools-api.php';
    const csrf = config.csrf || '';

    function debugLog(event, message = '', extra = {}) {
        try {
            const body = new URLSearchParams();
            body.set('action', 'debug_log');
            body.set('event', String(event));
            body.set('message', String(message));
            if (extra.album) body.set('album', String(extra.album));
            if (extra.photo) body.set('photo', String(extra.photo));
            fetch(apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                body,
                keepalive: true,
            }).catch(() => {});
        } catch (_) {}
    }

    window.addEventListener('error', (event) => {
        debugLog('window_error', `${event.message || 'Unknown error'} @ ${event.filename || ''}:${event.lineno || 0}:${event.colno || 0}`);
    });
    window.addEventListener('unhandledrejection', (event) => {
        debugLog('unhandled_rejection', event.reason && event.reason.message ? event.reason.message : String(event.reason || 'Unknown rejection'));
    });

    const albumSelect = document.getElementById('image-tools-album');
    const photoArea = document.getElementById('image-tools-photo-area');
    const photoList = document.getElementById('image-tools-photo-list');
    const listStatus = document.getElementById('image-tools-list-status');
    const operationStatus = document.getElementById('image-tools-operation-status');
    const metadataStatus = document.getElementById('image-tools-metadata-status');
    const restoreStatus = document.getElementById('image-tools-restore-status');
    const metadataFields = [
        document.getElementById('image-tools-meta-title'),
        document.getElementById('image-tools-meta-description'),
        document.getElementById('image-tools-meta-copyright'),
        document.getElementById('image-tools-meta-keywords'),
    ].filter(Boolean);
    const metadataSaveButton = document.getElementById('image-tools-save-metadata');
    let metadataPhoto = config.inspectedPhoto || '';

    debugLog('init', 'Image Tools JavaScript initialized.', { album: albumSelect ? albumSelect.value : '' });
    debugLog('dom_state', `albumSelect=${!!albumSelect}; photoList=${!!photoList}; rows=${photoList ? photoList.querySelectorAll('tr').length : 0}; saveButton=${!!metadataSaveButton}`);

    function setMetadataEditorEnabled(enabled) {
        metadataFields.forEach((field) => { field.disabled = !enabled; });
        if (metadataSaveButton) metadataSaveButton.disabled = !enabled;
        if (!enabled) {
            metadataPhoto = '';
        }
    }

    function clearMetadataEditor(message = '') {
        metadataFields.forEach((field) => { field.value = ''; });
        setMetadataEditorEnabled(false);
        if (metadataStatus) metadataStatus.textContent = message;
    }

    function formatBytes(bytes) {
        const n = Number(bytes) || 0;
        if (n < 1024) return `${n} B`;
        if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
        return `${(n / (1024 * 1024)).toFixed(1)} MB`;
    }

    function selectedPhotos() {
        return photoList
            ? Array.from(photoList.querySelectorAll('input[type="checkbox"]:checked')).map((input) => input.value)
            : [];
    }

    function selectedOne() {
        const selected = selectedPhotos();
        if (selected.length !== 1) {
            throw new Error('Select exactly one photo.');
        }
        return selected[0];
    }

    async function getJson(url) {
        debugLog('get_json_start', url);
        const response = await fetch(url, { credentials: 'same-origin' });
        debugLog('get_json_response', `status=${response.status} ok=${response.ok}`);
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.ok) {
            debugLog('get_json_error', data.error || `Request failed (${response.status}).`);
            throw new Error(data.error || `Request failed (${response.status}).`);
        }
        return data;
    }

    async function postForm(fields) {
        const body = new URLSearchParams();
        Object.entries(fields).forEach(([key, value]) => {
            if (Array.isArray(value)) {
                body.set(key, JSON.stringify(value));
            } else {
                body.set(key, String(value));
            }
        });
        const response = await fetch(apiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-CSRF-Token': csrf,
            },
            body,
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.ok) {
            debugLog('get_json_error', data.error || `Request failed (${response.status}).`);
            throw new Error(data.error || `Request failed (${response.status}).`);
        }
        return data;
    }

    function resetMetadataForSelection() {
        const selected = selectedPhotos();
        if (selected.length !== 1 || selected[0] !== metadataPhoto) {
            clearMetadataEditor(selected.length === 1
                ? 'Click Extract Current Metadata before editing this photo.'
                : 'Select exactly one photo to edit embedded metadata.');
        }
    }

    function bindRenderedPhotos() {
        debugLog('bind_rendered_photos', `checkboxes=${photoList ? photoList.querySelectorAll('input[type="checkbox"]').length : 0}; inspectButtons=${photoList ? photoList.querySelectorAll('[data-inspect-photo]').length : 0}`);
        photoList.querySelectorAll('input[type="checkbox"]').forEach((checkbox) => {
            checkbox.addEventListener('change', resetMetadataForSelection);
        });

        photoList.querySelectorAll('[data-inspect-photo]').forEach((button) => {
            button.addEventListener('click', async () => {
                debugLog('inspect_click', button.dataset.inspectPhoto || '', { album: albumSelect ? albumSelect.value : '', photo: button.dataset.inspectPhoto || '' });
                const photo = button.dataset.inspectPhoto || '';
                const row = button.closest('tr');
                if (!row || !photo) return;

                photoList.querySelectorAll('tr.image-tools-inspect-row').forEach((node) => node.remove());
                photoList.querySelectorAll('input[type="checkbox"]').forEach((node) => {
                    node.checked = node.value === photo;
                });
                resetMetadataForSelection();

                const detailRow = document.createElement('tr');
                detailRow.className = 'image-tools-inspect-row';
                const detailCell = document.createElement('td');
                detailCell.colSpan = 6;
                detailCell.textContent = `Inspecting ${photo}...`;
                detailRow.appendChild(detailCell);
                row.insertAdjacentElement('afterend', detailRow);
                detailRow.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

                try {
                    const album = albumSelect.value;
                    const data = await getJson(`${apiUrl}?action=inspect&album=${encodeURIComponent(album)}&photo=${encodeURIComponent(photo)}`);
                    const info = data.info || {};
                    const metadata = data.metadata || {};
                    const keywords = Array.isArray(metadata.keywords) ? metadata.keywords.join(', ') : '';

                    detailCell.innerHTML = '';
                    const wrap = document.createElement('div');
                    wrap.className = 'image-tools-inspect-details';
                    const lines = [
                        ['Photo', photo],
                        ['Dimensions', `${info.width || '?'} x ${info.height || '?'}`],
                        ['Format', info.format || 'Unknown'],
                        ['File size', formatBytes(info.bytes)],
                        ['Title', metadata.title || '(none)'],
                        ['Description', metadata.description || '(none)'],
                        ['Copyright', metadata.copyright || '(none)'],
                        ['Keywords', keywords || '(none)'],
                        ['Backup', data.has_backup ? 'Available' : 'None yet'],
                    ];
                    lines.forEach(([label, value]) => {
                        const line = document.createElement('div');
                        const strong = document.createElement('strong');
                        strong.textContent = `${label}: `;
                        line.appendChild(strong);
                        line.appendChild(document.createTextNode(String(value)));
                        wrap.appendChild(line);
                    });
                    detailCell.appendChild(wrap);

                    document.getElementById('image-tools-meta-title').value = metadata.title || '';
                    document.getElementById('image-tools-meta-description').value = metadata.description || '';
                    document.getElementById('image-tools-meta-copyright').value = metadata.copyright || '';
                    document.getElementById('image-tools-meta-keywords').value = keywords;
                    metadataPhoto = photo;
                    setMetadataEditorEnabled(true);
                    metadataPhoto = photo;
                    metadataStatus.textContent = `${photo} metadata loaded and ready to edit.`;
                } catch (error) {
                    debugLog('inspect_error', error.message || String(error), { album: albumSelect ? albumSelect.value : '', photo });
                    detailCell.textContent = `Inspect failed: ${error.message}`;
                    metadataStatus.textContent = error.message;
                }
            });
        });

        document.querySelectorAll('[data-image-bytes]').forEach((cell) => {
            cell.textContent = formatBytes(cell.dataset.imageBytes);
        });
    }

    async function loadMetadata(photoName) {
        const album = albumSelect.value;
        if (!album) throw new Error('Choose an album first.');
        const photo = photoName || selectedOne();
        metadataStatus.textContent = `Inspecting ${photo}…`;
        try {
            const data = await getJson(`${apiUrl}?action=inspect&album=${encodeURIComponent(album)}&photo=${encodeURIComponent(photo)}`);
            document.getElementById('image-tools-meta-title').value = data.metadata.title || '';
            document.getElementById('image-tools-meta-description').value = data.metadata.description || '';
            document.getElementById('image-tools-meta-copyright').value = data.metadata.copyright || '';
            document.getElementById('image-tools-meta-keywords').value = (data.metadata.keywords || []).join(', ');
            metadataPhoto = photo;
            setMetadataEditorEnabled(true);
            metadataPhoto = photo;
            const info = data.info || {};
            metadataStatus.textContent = `${photo}: ${info.width || '?'} × ${info.height || '?'} ${info.format || ''}, ${formatBytes(info.bytes)}. ${data.has_backup ? 'Backup available.' : 'No Image Tools backup yet.'}`;
        } catch (error) {
            metadataStatus.textContent = error.message;
        }
    }

    async function runTransform(operation, extras = {}) {
        const album = albumSelect.value;
        const photos = selectedPhotos();
        if (!album) {
            operationStatus.textContent = 'Choose an album first.';
            return;
        }
        if (!photos.length) {
            operationStatus.textContent = 'Select at least one photo.';
            return;
        }
        operationStatus.textContent = `Processing ${photos.length} selected photo${photos.length === 1 ? '' : 's'}…`;
        try {
            const data = await postForm({ action: 'transform', album, photos, operation, ...extras });
            const failures = (data.results || []).filter((row) => !row.ok);
            operationStatus.textContent = failures.length
                ? `${data.results.length - failures.length} succeeded; ${failures.length} failed: ${failures.map((row) => `${row.photo}: ${row.error}`).join(' | ')}`
                : `${data.results.length} photo${data.results.length === 1 ? '' : 's'} processed successfully. Backups created.`;
        } catch (error) {
            operationStatus.textContent = error.message;
        }
    }

    document.querySelectorAll('[data-image-operation]').forEach((button) => {
        button.addEventListener('click', () => runTransform(button.dataset.imageOperation));
    });

    document.getElementById('image-tools-resize')?.addEventListener('click', () => {
        runTransform('resize', {
            width: document.getElementById('image-tools-width').value || '0',
            height: document.getElementById('image-tools-height').value || '0',
            no_enlarge: document.getElementById('image-tools-no-enlarge').checked ? '1' : '0',
        });
    });

    document.getElementById('image-tools-optimize')?.addEventListener('click', () => {
        runTransform('optimize', { quality: document.getElementById('image-tools-quality').value || '88' });
    });

    document.getElementById('image-tools-strip')?.addEventListener('click', () => runTransform('strip_metadata'));

    const webpConvertButton = document.getElementById('image-tools-convert-webp');
    const webpStatus = document.getElementById('image-tools-webp-status');
    const webpProgress = document.getElementById('image-tools-webp-progress');
    const webpLog = document.getElementById('image-tools-webp-log');

    const appendWebpLog = (message) => {
        if (!webpLog) return;
        webpLog.style.display = 'block';
        const stamp = new Date().toLocaleTimeString();
        webpLog.textContent += `[${stamp}] ${message}\n`;
        webpLog.scrollTop = webpLog.scrollHeight;
    };

    if (webpConvertButton) {
        webpConvertButton.addEventListener('click', async () => {
            const qualityInput = document.getElementById('image-tools-webp-quality');
            const quality = Math.max(1, Math.min(100, parseInt(qualityInput?.value || '88', 10) || 88));
            const originalPolicy = document.querySelector('input[name="image_tools_original_policy"]:checked')?.value || 'delete';
            const policyText = originalPolicy === 'keep' ? 'move originals into protected storage' : 'delete originals after successful conversion';
            if (!window.confirm(`Convert all existing non-WebP Gallery images at quality ${quality} and ${policyText}?`)) {
                if (webpStatus) webpStatus.textContent = 'WebP conversion cancelled.';
                return;
            }

            webpConvertButton.disabled = true;
            webpConvertButton.textContent = 'Converting...';
            if (webpLog) {
                webpLog.textContent = '';
                webpLog.style.display = 'block';
            }
            if (webpProgress) {
                webpProgress.style.display = 'block';
                webpProgress.value = 0;
                webpProgress.max = 1;
            }
            appendWebpLog(`START: requesting Gallery inventory; quality=${quality}; policy=${originalPolicy}`);
            if (webpStatus) webpStatus.textContent = 'Scanning Gallery for non-WebP images...';

            let converted = 0;
            let failed = 0;
            let beforeBytes = 0;
            let afterBytes = 0;
            let alreadyWebp = 0;
            try {
                const inventory = await postForm({ action: 'webp_inventory' });
                const items = Array.isArray(inventory.items) ? inventory.items : [];
                alreadyWebp = Number(inventory.already_webp) || 0;
                if (webpProgress) {
                    webpProgress.max = Math.max(items.length, 1);
                    webpProgress.value = 0;
                }
                if (!items.length) {
                    const message = `Nothing to convert. ${alreadyWebp} image(s) already WebP.`;
                    if (webpStatus) webpStatus.textContent = message;
                    appendWebpLog(message);
                    return;
                }

                for (let i = 0; i < items.length; i += 1) {
                    const item = items[i];
                    const album = item.album || '';
                    const filename = item.filename || '';
                    const label = `${album}/${filename}`;
                    if (webpStatus) webpStatus.textContent = `Converting ${i + 1}/${items.length}: ${label}`;
                    appendWebpLog(`CONVERT ${i + 1}/${items.length}: ${label}`);
                    try {
                        const result = await postForm({
                            action: 'convert_one_webp',
                            album,
                            filename,
                            quality,
                            original_policy: originalPolicy,
                        });
                        converted += 1;
                        beforeBytes += Number(result.old_bytes) || 0;
                        afterBytes += Number(result.new_bytes) || 0;
                        const verification = originalPolicy === 'keep'
                            ? `protected original=${result.protected_original_exists ? 'YES' : 'NO'}`
                            : `original deleted=${result.source_exists ? 'NO' : 'YES'}`;
                        appendWebpLog(`OK: ${label} -> ${result.destination}; ${formatBytes(result.old_bytes)} -> ${formatBytes(result.new_bytes)}; ${verification}`);
                    } catch (error) {
                        failed += 1;
                        appendWebpLog(`FAIL: ${label}: ${error.message}`);
                    }
                    if (webpProgress) webpProgress.value = i + 1;
                }

                const saved = beforeBytes - afterBytes;
                const completeMessage = `WebP conversion complete: ${converted} converted, ${alreadyWebp} already WebP, ${failed} failed. Converted payload: ${formatBytes(beforeBytes)} -> ${formatBytes(afterBytes)}${saved ? ` (${formatBytes(saved)} smaller)` : ''}.`;
                if (webpStatus) webpStatus.textContent = completeMessage;
                appendWebpLog(completeMessage);
                debugLog('webp_conversion_complete', completeMessage);
            } catch (error) {
                const errorMessage = `WebP conversion failed: ${error.message}`;
                if (webpStatus) webpStatus.textContent = errorMessage;
                appendWebpLog(errorMessage);
                debugLog('webp_conversion_error', errorMessage);
            } finally {
                webpConvertButton.disabled = false;
                webpConvertButton.textContent = 'Convert All Non-WebP Images';
            }
        });
    }

    document.getElementById('image-tools-select-all')?.addEventListener('click', () => {
        const checkboxes = photoList ? photoList.querySelectorAll('input[type="checkbox"]') : [];
        checkboxes.forEach((input) => { input.checked = true; });
        if (listStatus) listStatus.textContent = `${checkboxes.length} photo${checkboxes.length === 1 ? '' : 's'} selected.`;
        clearMetadataEditor('Select exactly one photo to edit embedded metadata.');
    });
    document.getElementById('image-tools-select-none')?.addEventListener('click', () => {
        const checkboxes = photoList ? photoList.querySelectorAll('input[type="checkbox"]') : [];
        checkboxes.forEach((input) => { input.checked = false; });
        if (listStatus) listStatus.textContent = 'Photo selection cleared.';
        clearMetadataEditor('Select exactly one photo, then click Extract Current Metadata.');
    });

    const metadataLoadButton = document.getElementById('image-tools-load-metadata');
    if (metadataLoadButton) {
        metadataLoadButton.addEventListener('click', () => loadMetadata());
    }

    metadataSaveButton?.addEventListener('click', async () => {
        try {
            const album = albumSelect.value;
            const photo = selectedOne();
            if (!metadataPhoto || metadataPhoto !== photo) {
                throw new Error('Extract the current metadata for the selected photo before saving changes.');
            }
            metadataStatus.textContent = `Saving metadata for ${photo}…`;
            await postForm({
                action: 'metadata_save',
                album,
                photos: [photo],
                title: document.getElementById('image-tools-meta-title').value,
                description: document.getElementById('image-tools-meta-description').value,
                copyright: document.getElementById('image-tools-meta-copyright').value,
                keywords: document.getElementById('image-tools-meta-keywords').value,
                metadata_fields: Object.fromEntries(Array.from(document.querySelectorAll('[data-image-metadata-tag]')).map((field) => [field.dataset.imageMetadataTag, field.value])),
            });
            metadataStatus.textContent = `Metadata saved for ${photo}. Backup created.`;
        } catch (error) {
            metadataStatus.textContent = error.message;
        }
    });

    document.getElementById('image-tools-restore')?.addEventListener('click', async () => {
        const album = albumSelect.value;
        const photos = selectedPhotos();
        if (!album || !photos.length) {
            restoreStatus.textContent = 'Choose an album and select at least one photo.';
            return;
        }
        if (!window.confirm(`Restore the latest Image Tools backup for ${photos.length} selected photo${photos.length === 1 ? '' : 's'}?`)) {
            return;
        }
        restoreStatus.textContent = 'Restoring selected photos…';
        try {
            const data = await postForm({ action: 'restore', album, photos });
            const failures = (data.results || []).filter((row) => !row.ok);
            restoreStatus.textContent = failures.length
                ? `${data.results.length - failures.length} restored; ${failures.length} failed: ${failures.map((row) => `${row.photo}: ${row.error}`).join(' | ')}`
                : `${data.results.length} photo${data.results.length === 1 ? '' : 's'} restored.`;
        } catch (error) {
            restoreStatus.textContent = error.message;
        }
    });


    debugLog('before_bind', 'Binding rendered photo controls.');
    bindRenderedPhotos();
    debugLog('after_bind', 'Rendered photo controls bound.');

    if (config.inspectedPhoto) {
        metadataPhoto = config.inspectedPhoto;
        setMetadataEditorEnabled(true);
        metadataPhoto = config.inspectedPhoto;
        if (metadataStatus && !metadataStatus.textContent.trim()) metadataStatus.textContent = `${metadataPhoto} metadata extracted and ready to edit.`;
    } else if (albumSelect.value) {
        clearMetadataEditor('Click Inspect beside a photo to load its metadata editor.');
    } else {
        clearMetadataEditor('Choose an album to load its photos.');
    }
})();
