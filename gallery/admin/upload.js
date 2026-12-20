(() => {
    'use strict';

    const app = document.getElementById('gallery-upload-app');
    if (!app) return;

    const api = app.dataset.api || '/gallery/admin/upload-api.php';
    const csrf = app.dataset.csrf || '';
    const modeInputs = Array.from(document.querySelectorAll('input[name="album_mode"]'));
    const newFields = document.getElementById('gallery-upload-new-album-fields');
    const existingFields = document.getElementById('gallery-upload-existing-album-fields');
    const titleInput = document.getElementById('gallery-upload-album-title');
    const newDescription = document.getElementById('gallery-upload-album-description');
    const existingSelect = document.getElementById('gallery-upload-existing-album');
    const existingDescription = document.getElementById('gallery-upload-existing-description');
    const dropzone = document.getElementById('gallery-upload-dropzone');
    const fileInput = document.getElementById('gallery-upload-file-input');
    const selection = document.getElementById('gallery-upload-selection');
    const selectionCount = document.getElementById('gallery-upload-selection-count');
    const fileList = document.getElementById('gallery-upload-file-list');
    const clearButton = document.getElementById('gallery-upload-clear');
    const startButton = document.getElementById('gallery-upload-start');
    const status = document.getElementById('gallery-upload-status');
    const uploadAutoScroll = document.getElementById('gallery-upload-auto-scroll');
    const uploadOverallProgress = document.getElementById('gallery-upload-overall-progress');
    const uploadOverallProgressLabel = document.getElementById('gallery-upload-overall-progress-label');
    const convertWebp = document.getElementById('gallery-upload-convert-webp');
    const originalPolicyInputs = Array.from(document.querySelectorAll('input[name="gallery_upload_original_policy"]'));
    const stageSelect = document.getElementById('gallery-upload-stage-select');
    const stageDetails = document.getElementById('gallery-upload-stage-details');
    const detailGrid = document.getElementById('gallery-upload-description-grid');
    const detailsStatus = document.getElementById('gallery-upload-details-status');
    const saveButton = document.getElementById('gallery-upload-save');
    const moreButton = document.getElementById('gallery-upload-more');
    const openAlbum = document.getElementById('gallery-upload-open-album');

    let selectedFiles = [];
    let uploadedPhotos = [];
    let activeAlbum = '';
    let activeAlbumTitle = '';
    let existingCover = '';
    let createdAlbumThisSession = false;
    let uploadAutoFollowSuspended = false;
    let uploadAutoFollowResumeTimer = null;
    let uploadProgrammaticScrollUntil = 0;
    let uploadCurrentActiveRow = null;
    let uploadOverallTotal = 0;
    let uploadOverallProcessed = 0;

    const setStatus = (el, message, isError = false) => {
        el.textContent = message;
        el.classList.toggle('is-error', isError);
    };

    const currentMode = () => modeInputs.find((input) => input.checked)?.value || 'new';

    const updateUploadOverallProgress = (processed = uploadOverallProcessed, total = uploadOverallTotal) => {
        uploadOverallProcessed = Math.max(0, processed);
        uploadOverallTotal = Math.max(0, total);
        if (!uploadOverallProgress || !uploadOverallProgressLabel) return;
        if (!uploadOverallTotal) {
            uploadOverallProgress.hidden = true;
            uploadOverallProgressLabel.hidden = true;
            uploadOverallProgress.value = 0;
            uploadOverallProgress.max = 100;
            uploadOverallProgressLabel.textContent = '';
            return;
        }
        uploadOverallProgress.hidden = false;
        uploadOverallProgressLabel.hidden = false;
        uploadOverallProgress.max = uploadOverallTotal;
        uploadOverallProgress.value = Math.min(uploadOverallProcessed, uploadOverallTotal);
        const percent = Math.round((Math.min(uploadOverallProcessed, uploadOverallTotal) / uploadOverallTotal) * 100);
        uploadOverallProgressLabel.textContent = `Overall progress: ${Math.min(uploadOverallProcessed, uploadOverallTotal)} of ${uploadOverallTotal} processed (${percent}%).`;
    };

    const rowIsVisibleInUploadList = (row) => {
        if (!row || !fileList) return false;
        const rowRect = row.getBoundingClientRect();
        const listRect = fileList.getBoundingClientRect();
        return rowRect.top >= listRect.top && rowRect.bottom <= listRect.bottom;
    };

    const uploadListIsAtBottom = () => {
        if (!fileList) return false;
        return fileList.scrollHeight - fileList.scrollTop - fileList.clientHeight <= 8;
    };

    const cancelUploadAutoFollowResume = () => {
        if (uploadAutoFollowResumeTimer !== null) {
            clearTimeout(uploadAutoFollowResumeTimer);
            uploadAutoFollowResumeTimer = null;
        }
    };

    const scheduleUploadAutoFollowResume = () => {
        cancelUploadAutoFollowResume();
        if (!uploadAutoScroll?.checked || !uploadAutoFollowSuspended) return;
        if (!rowIsVisibleInUploadList(uploadCurrentActiveRow) && !uploadListIsAtBottom()) return;
        uploadAutoFollowResumeTimer = window.setTimeout(() => {
            uploadAutoFollowResumeTimer = null;
            if (!uploadAutoScroll?.checked) return;
            if (rowIsVisibleInUploadList(uploadCurrentActiveRow) || uploadListIsAtBottom()) {
                uploadAutoFollowSuspended = false;
            }
        }, 2000);
    };

    const followUploadActiveRow = (row) => {
        uploadCurrentActiveRow = row || uploadCurrentActiveRow;
        if (!fileList || !uploadCurrentActiveRow || !uploadAutoScroll?.checked || uploadAutoFollowSuspended) return;
        const listRect = fileList.getBoundingClientRect();
        const rowRect = uploadCurrentActiveRow.getBoundingClientRect();
        if (rowRect.top < listRect.top || rowRect.bottom > listRect.bottom) {
            uploadProgrammaticScrollUntil = performance.now() + 900;
            const targetTop = uploadCurrentActiveRow.offsetTop - fileList.offsetTop - Math.max(0, (fileList.clientHeight - uploadCurrentActiveRow.offsetHeight) / 2);
            fileList.scrollTo({ top: Math.max(0, targetTop), behavior: 'smooth' });
        }
    };

    const pruneUploadRowsAfterBatch = () => {
        const failedRows = Array.from(fileList?.querySelectorAll('.gallery-upload-file-row.is-error') || []);
        Array.from(fileList?.querySelectorAll('.gallery-upload-file-row') || []).forEach((row) => {
            if (!row.classList.contains('is-error')) row.remove();
        });
        if (!failedRows.length) {
            if (selection) selection.hidden = true;
            uploadCurrentActiveRow = null;
        } else {
            if (selection) selection.hidden = false;
            if (selectionCount) selectionCount.textContent = `${failedRows.length} failed upload${failedRows.length === 1 ? '' : 's'} - retry available`;
            const firstFailure = failedRows[0];
            uploadProgrammaticScrollUntil = performance.now() + 900;
            fileList?.scrollTo({ top: Math.max(0, firstFailure.offsetTop - fileList.offsetTop), behavior: 'smooth' });
        }
    };

    const post = async (action, fields = {}) => {
        const body = new URLSearchParams({ action, ...fields });
        const response = await fetch(api, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                'X-CSRF-Token': csrf,
            },
            body,
            credentials: 'same-origin',
        });
        const data = await response.json().catch(() => ({ ok: false, error: 'Invalid server response.' }));
        if (!response.ok || !data.ok) throw new Error(data.error || `Request failed (${response.status}).`);
        return data;
    };

    const loadExistingAlbum = async () => {
        const album = existingSelect.value;
        existingDescription.value = '';
        if (!album) return;
        setStatus(status, 'Loading album information...');
        try {
            const response = await fetch(`${api}?action=album_info&album=${encodeURIComponent(album)}`, { credentials: 'same-origin' });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Unable to load album information.');
            existingDescription.value = data.album.description || '';
            existingCover = data.album.cover || '';
            setStatus(status, '');
        } catch (error) {
            setStatus(status, error.message, true);
        }
    };

    const refreshMode = () => {
        const isNew = currentMode() === 'new';
        newFields.hidden = !isNew;
        existingFields.hidden = isNew;
        setStatus(status, '');
        if (!isNew && existingSelect.value) loadExistingAlbum();
    };

    const fileKey = (file) => `${file.name}\u0000${file.size}\u0000${file.lastModified}`;

    const addFiles = (files) => {
        const acceptedExtensions = /\.(jpe?g|png|gif|webp)$/i;
        const seen = new Set(selectedFiles.map(fileKey));
        let rejected = 0;
        for (const file of files) {
            if (!acceptedExtensions.test(file.name)) {
                rejected += 1;
                continue;
            }
            const key = fileKey(file);
            if (!seen.has(key)) {
                selectedFiles.push(file);
                seen.add(key);
            }
        }
        renderSelection();
        if (rejected) setStatus(status, `${rejected} unsupported file${rejected === 1 ? '' : 's'} ignored.`, true);
    };

    const renderSelection = () => {
        selection.hidden = selectedFiles.length === 0;
        selectionCount.textContent = `${selectedFiles.length} photo${selectedFiles.length === 1 ? '' : 's'} selected`;
        fileList.replaceChildren();
        selectedFiles.forEach((file, index) => {
            const row = document.createElement('div');
            row.className = 'gallery-upload-file-row';
            row.dataset.index = String(index);
            const name = document.createElement('span');
            name.className = 'gallery-upload-file-name';
            name.textContent = file.name;
            const size = document.createElement('span');
            size.className = 'gallery-upload-file-size';
            size.textContent = formatBytes(file.size);
            const progress = document.createElement('progress');
            progress.max = 100;
            progress.value = 0;
            progress.hidden = true;
            const state = document.createElement('span');
            state.className = 'gallery-upload-file-state';
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'comments-text-action gallery-upload-retry';
            retry.textContent = 'Retry';
            retry.hidden = true;
            retry.addEventListener('click', () => retryUpload(index, row));
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'comments-text-action';
            remove.textContent = 'Remove';
            remove.addEventListener('click', () => {
                selectedFiles.splice(index, 1);
                updateUploadOverallProgress(0, 0);
                renderSelection();
            });
            row.append(name, size, progress, state, retry, remove);
            fileList.appendChild(row);
        });
    };

    fileList?.addEventListener('scroll', () => {
        if (!uploadAutoScroll?.checked) return;
        if (performance.now() < uploadProgrammaticScrollUntil) return;
        const activeVisible = rowIsVisibleInUploadList(uploadCurrentActiveRow);
        const atBottom = uploadListIsAtBottom();
        if (!activeVisible && !atBottom) {
            uploadAutoFollowSuspended = true;
            cancelUploadAutoFollowResume();
            return;
        }
        if (uploadAutoFollowSuspended) scheduleUploadAutoFollowResume();
    }, { passive: true });

    uploadAutoScroll?.addEventListener('change', () => {
        cancelUploadAutoFollowResume();
        uploadAutoFollowSuspended = !uploadAutoScroll.checked;
        if (uploadAutoScroll.checked) {
            uploadAutoFollowSuspended = false;
            followUploadActiveRow(uploadCurrentActiveRow);
        }
    });

    const formatBytes = (bytes) => {
        if (bytes < 1024) return `${bytes} B`;
        if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
        return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    };

    const sha256File = async (file) => {
        if (!window.crypto?.subtle) {
            throw new Error('This browser cannot perform SHA-256 duplicate verification.');
        }
        const digest = await window.crypto.subtle.digest('SHA-256', await file.arrayBuffer());
        return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
    };

    const duplicatePreflight = async ({ file, mode, album = '', parentAlbum = '', relativePath = '' }) => {
        const data = new FormData();
        data.append('action', 'check_duplicate');
        data.append('mode', mode);
        data.append('filename', file.name);
        data.append('size', String(file.size));
        if (album) data.append('album', album);
        if (parentAlbum) data.append('parent_album', parentAlbum);
        if (relativePath) data.append('relative_path', relativePath);
        const useWebp = mode === 'folder' ? !!folderConvertWebp?.checked : !!convertWebp?.checked;
        data.append('convert_webp', useWebp ? '1' : '0');

        const response = await fetch(api, {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrf },
            credentials: 'same-origin',
            body: data,
        });
        let payload = null;
        try { payload = await response.json(); } catch (_) { payload = null; }
        if (!response.ok || !payload?.ok) {
            throw new Error(payload?.error || `Duplicate check failed (${response.status}).`);
        }
        if (!payload.exists) return { duplicate: false, conflict: false };
        if (payload.conflict) return { duplicate: false, conflict: true };
        if (!payload.hash_required || !payload.server_sha256) {
            return { duplicate: false, conflict: true };
        }

        const localHash = await sha256File(file);
        if (localHash.toLowerCase() === String(payload.server_sha256).toLowerCase()) {
            return { duplicate: true, conflict: false };
        }
        return { duplicate: false, conflict: true };
    };

    const markDuplicateSkipped = (row) => {
        const progress = row.querySelector('progress');
        const state = row.querySelector('.gallery-upload-file-state');
        const retry = row.querySelector('.gallery-upload-retry');
        if (progress) {
            progress.hidden = false;
            progress.value = 100;
        }
        if (state) state.textContent = 'Duplicate - skipped';
        if (retry) {
            retry.hidden = true;
            retry.disabled = false;
        }
        row.classList.remove('is-error', 'is-active');
        row.classList.add('is-complete', 'is-duplicate');
    };

    const duplicateCount = (container) => container ? container.querySelectorAll('.is-duplicate').length : 0;

    const uploadOne = async (file, row) => {
        const progress = row.querySelector('progress');
        const state = row.querySelector('.gallery-upload-file-state');
        const retry = row.querySelector('.gallery-upload-retry');
        if (progress) {
            progress.hidden = false;
            progress.value = 0;
        }
        if (state) state.textContent = 'Checking...';
        if (retry) {
            retry.hidden = true;
            retry.disabled = true;
        }
        row.classList.remove('is-error', 'is-complete', 'is-duplicate');
        row.classList.add('is-active');
        followUploadActiveRow(row);

        let preflight;
        try {
            preflight = await duplicatePreflight({ file, mode: 'photo', album: activeAlbum });
        } catch (error) {
            if (state) state.textContent = error.message || 'Duplicate check failed';
            row.classList.remove('is-active');
            row.classList.add('is-error');
            if (retry) {
                retry.hidden = false;
                retry.disabled = false;
            }
            throw error;
        }
        if (preflight.duplicate) {
            row.classList.remove('is-active');
            markDuplicateSkipped(row);
            return null;
        }
        if (preflight.conflict) {
            if (state) state.textContent = 'Filename conflict';
            row.classList.remove('is-active');
            row.classList.add('is-error');
            if (retry) {
                retry.hidden = false;
                retry.disabled = false;
            }
            throw new Error(`${file.name}: a different file with this name already exists.`);
        }
        return new Promise((resolve, reject) => {
        const data = new FormData();
        data.append('action', 'upload_photo');
        data.append('album', activeAlbum);
        data.append('photo', file, file.name);
        data.append('convert_webp', convertWebp?.checked ? '1' : '0');
        data.append('original_policy', originalPolicyInputs.find((input) => input.checked)?.value || 'delete');

        const xhr = new XMLHttpRequest();
        const progress = row.querySelector('progress');
        const state = row.querySelector('.gallery-upload-file-state');
        const retry = row.querySelector('.gallery-upload-retry');
        progress.hidden = false;
        progress.value = 0;
        state.textContent = 'Uploading...';
        followUploadActiveRow(row);
        if (retry) {
            retry.hidden = true;
            retry.disabled = true;
        }
        row.classList.remove('is-error', 'is-complete');

        xhr.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable) progress.value = Math.round((event.loaded / event.total) * 100);
        });
        xhr.addEventListener('load', () => {
            let payload;
            try { payload = JSON.parse(xhr.responseText); } catch (_) { payload = null; }
            if (xhr.status >= 200 && xhr.status < 300 && payload?.ok) {
                progress.value = 100;
                state.textContent = payload.photo?.converted_to_webp
                    ? (payload.photo?.original_kept ? 'Converted to WebP; original kept' : 'Converted to WebP')
                    : 'Uploaded';
                row.classList.remove('is-active');
                row.classList.add('is-complete');
                if (retry) retry.remove();
                resolve(payload.photo);
            } else {
                const message = payload?.error || `Upload failed (${xhr.status}).`;
                state.textContent = message;
                row.classList.remove('is-active');
                row.classList.add('is-error');
                if (retry) {
                    retry.hidden = false;
                    retry.disabled = false;
                }
                reject(new Error(`${file.name}: ${message}`));
            }
        });
        xhr.addEventListener('error', () => {
            state.textContent = 'Network error';
            row.classList.remove('is-active');
            row.classList.add('is-error');
            if (retry) {
                retry.hidden = false;
                retry.disabled = false;
            }
            reject(new Error(`${file.name}: network error.`));
        });
        xhr.open('POST', api);
        xhr.setRequestHeader('X-CSRF-Token', csrf);
        xhr.withCredentials = true;
        xhr.send(data);
        });
    };

    const chooseUploadConcurrency = (mbps, remainingCount) => {
        let threads = 1;
        if (mbps >= 80) threads = 6;
        else if (mbps >= 40) threads = 5;
        else if (mbps >= 20) threads = 4;
        else if (mbps >= 8) threads = 3;
        else if (mbps >= 3) threads = 2;

        return Math.max(1, Math.min(threads, remainingCount, 6));
    };

    const rollingMbps = (samples) => {
        if (!samples.length) return 0;
        const recent = samples.slice(-5);
        let weightedTotal = 0;
        let weightTotal = 0;
        recent.forEach((sample, index) => {
            const weight = index + 1;
            weightedTotal += sample * weight;
            weightTotal += weight;
        });
        return weightedTotal / Math.max(weightTotal, 1);
    };

    const uploadBatch = async () => {
        const total = selectedFiles.length;
        const results = new Array(total).fill(null);
        const errors = [];
        updateUploadOverallProgress(0, total);

        if (total === 1) {
            const row = fileList.querySelector('[data-index="0"]');
            try {
                results[0] = await uploadOne(selectedFiles[0], row);
            } catch (error) {
                errors.push(error.message);
            } finally {
                updateUploadOverallProgress(1, total);
            }
            return {
                photos: results.filter(Boolean),
                errors,
                threads: 1,
                initialThreads: 1,
                peakThreads: 1,
                mbps: null,
                duplicates: duplicateCount(fileList),
            };
        }

        // Use one real upload as the initial connection test. Nothing is uploaded twice.
        // Prefer a file at least 1 MiB so request setup latency does not dominate the measurement.
        let probeIndex = selectedFiles.findIndex((file) => file.size >= 1024 * 1024);
        if (probeIndex < 0) {
            probeIndex = selectedFiles.reduce((largest, file, index, files) =>
                file.size > files[largest].size ? index : largest, 0);
        }

        const probeFile = selectedFiles[probeIndex];
        const probeRow = fileList.querySelector(`[data-index="${probeIndex}"]`);
        setStatus(status, `Testing upload connection with ${probeFile.name}...`);

        const probeStarted = performance.now();
        let probeSucceeded = false;
        try {
            results[probeIndex] = await uploadOne(probeFile, probeRow);
            probeSucceeded = results[probeIndex] !== null;
        } catch (error) {
            errors.push(error.message);
        } finally {
            updateUploadOverallProgress(1, total);
        }
        const probeElapsed = Math.max((performance.now() - probeStarted) / 1000, 0.001);
        const probeMbps = probeSucceeded ? (probeFile.size * 8) / probeElapsed / 1_000_000 : 0;

        const queue = selectedFiles
            .map((file, index) => ({ file, index }))
            .filter((item) => item.index !== probeIndex);

        if (!queue.length) {
            return {
                photos: results.filter(Boolean),
                errors,
                threads: 1,
                initialThreads: 1,
                peakThreads: 1,
                mbps: probeSucceeded ? probeMbps : null,
                duplicates: duplicateCount(fileList),
            };
        }

        let desiredThreads = chooseUploadConcurrency(probeMbps, queue.length);
        const initialThreads = desiredThreads;
        let peakThreads = desiredThreads;
        let active = 0;
        let cursor = 0;
        let completed = 0;
        let lowRecommendationStreak = 0;
        const throughputSamples = probeSucceeded ? [probeMbps] : [];

        if (probeSucceeded) {
            setStatus(
                status,
                `Measured ${probeMbps.toFixed(1)} Mbps upload. Starting with ${desiredThreads} parallel upload ${desiredThreads === 1 ? 'thread' : 'threads'} for ${queue.length} remaining photo${queue.length === 1 ? '' : 's'}...`
            );
        } else {
            setStatus(status, `Connection test failed. Starting conservatively with 1 upload thread for ${queue.length} remaining photos...`, true);
        }

        await new Promise((resolve) => {
            const uploadedCount = () => results.filter(Boolean).length;
            const renderAdaptiveStatus = (measuredMbps = null) => {
                const speed = measuredMbps === null
                    ? (throughputSamples.length ? rollingMbps(throughputSamples) : 0)
                    : measuredMbps;
                setStatus(
                    status,
                    `Adaptive upload: ${speed.toFixed(1)} Mbps rolling, Threads = ${desiredThreads}, ${active} active; ${uploadedCount()} of ${total} complete.`
                );
            };

            const updateTarget = (measuredMbps) => {
                const outstanding = queue.length - completed;
                if (outstanding <= 0) return;

                const candidate = chooseUploadConcurrency(measuredMbps, outstanding);

                if (candidate > desiredThreads) {
                    desiredThreads += 1;
                    lowRecommendationStreak = 0;
                } else if (candidate < desiredThreads) {
                    lowRecommendationStreak += 1;
                    if (lowRecommendationStreak >= 2) {
                        desiredThreads -= 1;
                        lowRecommendationStreak = 0;
                    }
                } else {
                    lowRecommendationStreak = 0;
                }

                desiredThreads = Math.max(1, Math.min(desiredThreads, 6, outstanding));
                peakThreads = Math.max(peakThreads, desiredThreads);
                renderAdaptiveStatus(measuredMbps);
            };

            const launchMore = () => {
                while (active < desiredThreads && cursor < queue.length) {
                    const { file, index } = queue[cursor++];
                    const row = fileList.querySelector(`[data-index="${index}"]`);
                    active += 1;
                    renderAdaptiveStatus();
                    const concurrentAtStart = active;
                    const started = performance.now();

                    uploadOne(file, row)
                        .then((photo) => {
                            results[index] = photo;
                            if (photo !== null) {
                                const seconds = Math.max((performance.now() - started) / 1000, 0.001);
                                const streamMbps = (file.size * 8) / seconds / 1_000_000;
                                // Approximate available aggregate upstream capacity from this stream and
                                // the number of requests sharing the connection when it started.
                                throughputSamples.push(streamMbps * Math.max(1, concurrentAtStart));
                            }
                        })
                        .catch((error) => {
                            errors.push(error.message);
                        })
                        .finally(() => {
                            active -= 1;
                            completed += 1;
                            updateUploadOverallProgress(1 + completed, total);

                            if (throughputSamples.length) {
                                updateTarget(rollingMbps(throughputSamples));
                            } else {
                                renderAdaptiveStatus();
                            }

                            if (completed >= queue.length && active === 0) {
                                resolve();
                                return;
                            }

                            launchMore();
                        });
                }
            };

            launchMore();
        });

        const finalMbps = throughputSamples.length ? rollingMbps(throughputSamples) : null;
        return {
            photos: results.filter(Boolean),
            errors,
            threads: desiredThreads,
            initialThreads,
            peakThreads,
            mbps: finalMbps,
            duplicates: duplicateCount(fileList),
        };
    };

    const retryUpload = async (index, row) => {
        const file = selectedFiles[index];
        if (!file || !row || !activeAlbum) return;

        const retry = row.querySelector('.gallery-upload-retry');
        if (retry) retry.disabled = true;
        setStatus(status, `Retrying ${file.name}...`);

        try {
            const photo = await uploadOne(file, row);
            if (photo) {
                uploadedPhotos.push(photo);
                renderDescriptionStage(true);
            }
            row.remove();
            const remainingFailures = Array.from(fileList.querySelectorAll('.gallery-upload-file-row.is-error'));
            if (!remainingFailures.length) {
                selectedFiles = [];
                selection.hidden = true;
                uploadCurrentActiveRow = null;
                startButton.disabled = false;
                setStatus(status, `Retry successful: ${file.name}. All failed uploads are now complete.`);
            } else {
                selectionCount.textContent = `${remainingFailures.length} failed upload${remainingFailures.length === 1 ? '' : 's'} - retry available`;
                setStatus(status, `Retry successful: ${file.name}. ${remainingFailures.length} failed upload${remainingFailures.length === 1 ? '' : 's'} remain.`);
            }
        } catch (error) {
            setStatus(status, `Retry failed: ${error.message}`, true);
        }
    };

    const prepareAlbum = async () => {
        if (currentMode() === 'new') {
            const title = titleInput.value.trim();
            if (!title) throw new Error('Enter an album name.');
            if (createdAlbumThisSession && activeAlbum) {
                await post('update_album', { album: activeAlbum, description: newDescription.value.trim() });
                return;
            }
            const result = await post('create_album', { title, description: newDescription.value.trim() });
            activeAlbum = result.album.slug;
            activeAlbumTitle = result.album.title;
            existingCover = '';
            createdAlbumThisSession = true;
            return;
        }

        activeAlbum = existingSelect.value;
        if (!activeAlbum) throw new Error('Choose an existing album.');
        activeAlbumTitle = existingSelect.options[existingSelect.selectedIndex]?.textContent?.replace(/\s+\(\d+ photos?\)\s*$/, '').trim() || activeAlbum;
        await post('update_album', { album: activeAlbum, description: existingDescription.value.trim() });
    };

    const renderDescriptionStage = (keepUploadPanel = false) => {
        detailGrid.replaceChildren();
        saveButton.disabled = false;
        saveButton.textContent = 'Save Photo Descriptions';
        uploadedPhotos.forEach((photo, index) => {
            const card = document.createElement('article');
            card.className = 'gallery-upload-description-card';

            const image = document.createElement('img');
            image.src = photo.thumbnail_url || photo.url;
            image.alt = photo.title || photo.filename;
            image.loading = 'lazy';

            const content = document.createElement('div');
            content.className = 'gallery-upload-description-content';
            const title = document.createElement('h3');
            title.textContent = photo.title || photo.filename;
            const filename = document.createElement('div');
            filename.className = 'gallery-upload-description-filename';
            filename.textContent = photo.filename;
            const conversionNote = document.createElement('small');
            conversionNote.className = 'gallery-upload-conversion-note';
            conversionNote.textContent = photo.converted_to_webp
                ? (photo.original_kept ? 'Converted to WebP; original saved in protected storage.' : 'Converted to WebP; original deleted after conversion.')
                : '';

            const label = document.createElement('label');
            label.textContent = 'Photo description';
            const textarea = document.createElement('textarea');
            textarea.rows = 5;
            textarea.maxLength = 4000;
            textarea.dataset.filename = photo.filename;
            textarea.value = photo.description || '';
            label.appendChild(textarea);

            const coverLabel = document.createElement('label');
            coverLabel.className = 'gallery-upload-cover-choice';
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'gallery_upload_cover';
            radio.value = photo.filename;
            if ((!existingCover && index === 0) || existingCover === photo.filename) radio.checked = true;
            coverLabel.append(radio, document.createTextNode(' Use as album cover'));

            if (conversionNote.textContent) {
                content.append(title, filename, conversionNote, label, coverLabel);
            } else {
                content.append(title, filename, label, coverLabel);
            }
            card.append(image, content);
            detailGrid.appendChild(card);
        });
        openAlbum.href = `/gallery/album.php?album=${encodeURIComponent(activeAlbum)}`;
        stageSelect.hidden = !keepUploadPanel;
        stageDetails.hidden = false;
        stageDetails.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const startUpload = async () => {
        if (!selectedFiles.length) {
            setStatus(status, 'Choose at least one photo to upload.', true);
            return;
        }

        startButton.disabled = true;
        clearButton.disabled = true;
        fileList.querySelectorAll('button').forEach((button) => { button.disabled = true; });
        modeInputs.forEach((input) => { input.disabled = true; });
        if (convertWebp) convertWebp.disabled = true;
        originalPolicyInputs.forEach((input) => { input.disabled = true; });
        uploadAutoFollowSuspended = false;
        uploadCurrentActiveRow = null;
        cancelUploadAutoFollowResume();
        updateUploadOverallProgress(0, selectedFiles.length);
        setStatus(status, 'Preparing album...');
        uploadedPhotos = [];

        try {
            await prepareAlbum();
            setStatus(status, `Preparing connection test for ${selectedFiles.length} photo${selectedFiles.length === 1 ? '' : 's'}...`);
            const batch = await uploadBatch();
            uploadedPhotos = batch.photos;

            const duplicateTotal = batch.duplicates || 0;
            if (!uploadedPhotos.length) {
                if (duplicateTotal > 0 && !batch.errors.length) {
                    setStatus(status, `No upload needed: ${duplicateTotal} duplicate${duplicateTotal === 1 ? '' : 's'} already exist and were skipped.`);
                    pruneUploadRowsAfterBatch();
                    return;
                }
                throw new Error(batch.errors.join(' ') || 'No photos were uploaded.');
            }

            const speedNote = batch.mbps === null ? '' : ` Adaptive upload: ${batch.mbps.toFixed(1)} Mbps rolling, started at ${batch.initialThreads} thread${batch.initialThreads === 1 ? '' : 's'}, peaked at ${batch.peakThreads}.`;
            const duplicateNote = duplicateTotal > 0 ? ` ${duplicateTotal} duplicate${duplicateTotal === 1 ? '' : 's'} skipped.` : '';
            if (batch.errors.length) {
                setStatus(status, `${uploadedPhotos.length} uploaded.${duplicateNote} ${batch.errors.length} failed.${speedNote} You can describe the successful uploads now.`, true);
            } else {
                setStatus(status, `${uploadedPhotos.length} photo${uploadedPhotos.length === 1 ? '' : 's'} uploaded.${duplicateNote}${speedNote}`);
            }
            pruneUploadRowsAfterBatch();
            renderDescriptionStage(batch.errors.length > 0);
        } catch (error) {
            setStatus(status, error.message, true);
        } finally {
            const hasUploadFailures = fileList.querySelector('.gallery-upload-file-row.is-error') !== null;
            startButton.disabled = hasUploadFailures;
            clearButton.disabled = false;
            fileList.querySelectorAll('button').forEach((button) => { button.disabled = false; });
            modeInputs.forEach((input) => { input.disabled = false; });
            if (convertWebp) convertWebp.disabled = false;
            originalPolicyInputs.forEach((input) => { input.disabled = false; });
        }
    };

    const saveDescriptions = async () => {
        const descriptions = {};
        detailGrid.querySelectorAll('textarea[data-filename]').forEach((textarea) => {
            descriptions[textarea.dataset.filename] = textarea.value.trim();
        });
        const cover = detailGrid.querySelector('input[name="gallery_upload_cover"]:checked')?.value || existingCover || '';

        saveButton.disabled = true;
        saveButton.textContent = 'Saving...';
        let saveSucceeded = false;
        setStatus(detailsStatus, 'Saving photo descriptions...');
        try {
            const result = await post('save_photo_metadata', {
                album: activeAlbum,
                cover,
                descriptions: JSON.stringify(descriptions),
            });
            openAlbum.href = result.album_url || openAlbum.href;
            existingCover = cover;
            saveSucceeded = true;
            detailGrid.replaceChildren();
            uploadedPhotos = [];
            setStatus(detailsStatus, 'Photo descriptions and cover saved. Saved items have been cleared.');
        } catch (error) {
            setStatus(detailsStatus, error.message, true);
        } finally {
            saveButton.textContent = saveSucceeded ? 'Descriptions Saved' : 'Save Photo Descriptions';
            saveButton.disabled = saveSucceeded;
        }
    };

    modeInputs.forEach((input) => input.addEventListener('change', refreshMode));
    existingSelect.addEventListener('change', loadExistingAlbum);
    dropzone.addEventListener('click', () => fileInput.click());
    dropzone.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            fileInput.click();
        }
    });
    fileInput.addEventListener('change', () => {
        addFiles(Array.from(fileInput.files || []));
        fileInput.value = '';
    });
    ['dragenter', 'dragover'].forEach((type) => dropzone.addEventListener(type, (event) => {
        event.preventDefault();
        event.stopPropagation();
        dropzone.classList.add('is-dragover');
    }));
    ['dragleave', 'drop'].forEach((type) => dropzone.addEventListener(type, (event) => {
        event.preventDefault();
        event.stopPropagation();
        dropzone.classList.remove('is-dragover');
    }));
    dropzone.addEventListener('drop', (event) => addFiles(Array.from(event.dataTransfer?.files || [])));
    clearButton.addEventListener('click', () => {
        selectedFiles = [];
        uploadAutoFollowSuspended = false;
        uploadCurrentActiveRow = null;
        cancelUploadAutoFollowResume();
        updateUploadOverallProgress(0, 0);
        startButton.disabled = false;
        renderSelection();
        setStatus(status, '');
    });
    startButton.addEventListener('click', startUpload);
    saveButton.addEventListener('click', saveDescriptions);
    moreButton.addEventListener('click', () => {
        selectedFiles = [];
        uploadedPhotos = [];
        uploadAutoFollowSuspended = false;
        uploadCurrentActiveRow = null;
        cancelUploadAutoFollowResume();
        updateUploadOverallProgress(0, 0);
        renderSelection();
        stageDetails.hidden = true;
        stageSelect.hidden = false;
        startButton.disabled = false;
        saveButton.disabled = false;
        saveButton.textContent = 'Save Photo Descriptions';
        modeInputs.forEach((input) => { input.checked = input.value === 'existing'; });
        createdAlbumThisSession = false;
        refreshMode();
        if (!Array.from(existingSelect.options).some((option) => option.value === activeAlbum)) {
            const option = document.createElement('option');
            option.value = activeAlbum;
            option.textContent = activeAlbumTitle;
            existingSelect.appendChild(option);
        }
        existingSelect.value = activeAlbum;
        loadExistingAlbum();
        setStatus(status, 'Choose more photos for this album.');
        stageSelect.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    const folderDropzone = document.getElementById('gallery-folder-dropzone');
    const folderInput = document.getElementById('gallery-folder-input');
    const folderParent = document.getElementById('gallery-folder-import-parent');
    const folderBrowser = document.getElementById('gallery-folder-browser');
    const folderBrowserTitle = document.getElementById('gallery-folder-browser-title');
    const folderBrowserSummary = document.getElementById('gallery-folder-browser-summary');
    const folderTree = document.getElementById('gallery-folder-tree');
    const folderSelectAll = document.getElementById('gallery-folder-select-all');
    const folderSelectNone = document.getElementById('gallery-folder-select-none');
    const folderChangeRoot = document.getElementById('gallery-folder-change-root');
    const folderSelection = document.getElementById('gallery-folder-selection');
    const folderSelectionCount = document.getElementById('gallery-folder-selection-count');
    const folderFileList = document.getElementById('gallery-folder-file-list');
    const folderClear = document.getElementById('gallery-folder-clear');
    const folderStart = document.getElementById('gallery-folder-start');
    const folderStatus = document.getElementById('gallery-folder-status');
    const folderAutoScroll = document.getElementById('gallery-folder-auto-scroll');
    const folderOverallProgress = document.getElementById('gallery-folder-overall-progress');
    const folderOverallProgressLabel = document.getElementById('gallery-folder-overall-progress-label');
    const folderConvertWebp = document.getElementById('gallery-folder-convert-webp');
    const folderOriginalPolicyInputs = Array.from(document.querySelectorAll('input[name="gallery_folder_original_policy"]'));
    const folderDetails = document.getElementById('gallery-folder-details');
    const folderDetailsGrid = document.getElementById('gallery-folder-details-grid');
    const folderDetailsSave = document.getElementById('gallery-folder-details-save');
    const folderDetailsBack = document.getElementById('gallery-folder-details-back');
    const folderDetailsStatus = document.getElementById('gallery-folder-details-status');
    let folderImportedPhotos = [];
    let folderFiles = [];
    let folderBrowseFiles = [];
    let folderBrowseTree = null;
    let folderBrowseRootName = '';
    let folderScanGeneration = 0;
    let folderAutoFollowSuspended = false;
    let folderAutoFollowResumeTimer = null;
    let folderProgrammaticScrollUntil = 0;
    let folderCurrentActiveRow = null;
    let folderOverallTotal = 0;
    let folderOverallProcessed = 0;

    const updateFolderOverallProgress = (processed = folderOverallProcessed, total = folderOverallTotal) => {
        folderOverallProcessed = Math.max(0, processed);
        folderOverallTotal = Math.max(0, total);
        if (!folderOverallProgress || !folderOverallProgressLabel) return;
        if (!folderOverallTotal) {
            folderOverallProgress.hidden = true;
            folderOverallProgressLabel.hidden = true;
            folderOverallProgress.value = 0;
            folderOverallProgress.max = 100;
            folderOverallProgressLabel.textContent = '';
            return;
        }
        folderOverallProgress.hidden = false;
        folderOverallProgressLabel.hidden = false;
        folderOverallProgress.max = folderOverallTotal;
        folderOverallProgress.value = Math.min(folderOverallProcessed, folderOverallTotal);
        const percent = Math.round((Math.min(folderOverallProcessed, folderOverallTotal) / folderOverallTotal) * 100);
        folderOverallProgressLabel.textContent = `Overall progress: ${Math.min(folderOverallProcessed, folderOverallTotal)} of ${folderOverallTotal} processed (${percent}%).`;
    };

    const rowIsVisibleInFolderList = (row) => {
        if (!row || !folderFileList) return false;
        const rowRect = row.getBoundingClientRect();
        const listRect = folderFileList.getBoundingClientRect();
        return rowRect.top >= listRect.top && rowRect.bottom <= listRect.bottom;
    };

    const folderListIsAtBottom = () => {
        if (!folderFileList) return false;
        return folderFileList.scrollHeight - folderFileList.scrollTop - folderFileList.clientHeight <= 8;
    };

    const cancelFolderAutoFollowResume = () => {
        if (folderAutoFollowResumeTimer !== null) {
            clearTimeout(folderAutoFollowResumeTimer);
            folderAutoFollowResumeTimer = null;
        }
    };

    const scheduleFolderAutoFollowResume = () => {
        cancelFolderAutoFollowResume();
        if (!folderAutoScroll?.checked || !folderAutoFollowSuspended) return;
        if (!rowIsVisibleInFolderList(folderCurrentActiveRow) && !folderListIsAtBottom()) return;
        folderAutoFollowResumeTimer = window.setTimeout(() => {
            folderAutoFollowResumeTimer = null;
            if (!folderAutoScroll?.checked) return;
            if (rowIsVisibleInFolderList(folderCurrentActiveRow) || folderListIsAtBottom()) {
                folderAutoFollowSuspended = false;
            }
        }, 2000);
    };

    const followFolderActiveRow = (row) => {
        folderCurrentActiveRow = row || folderCurrentActiveRow;
        if (!folderFileList || !folderCurrentActiveRow || !folderAutoScroll?.checked || folderAutoFollowSuspended) return;
        const listRect = folderFileList.getBoundingClientRect();
        const rowRect = folderCurrentActiveRow.getBoundingClientRect();
        if (rowRect.top < listRect.top || rowRect.bottom > listRect.bottom) {
            folderProgrammaticScrollUntil = performance.now() + 900;
            const targetTop = folderCurrentActiveRow.offsetTop - folderFileList.offsetTop - Math.max(0, (folderFileList.clientHeight - folderCurrentActiveRow.offsetHeight) / 2);
            folderFileList.scrollTo({ top: Math.max(0, targetTop), behavior: 'smooth' });
        }
    };

    const pruneFolderRowsAfterImport = () => {
        const failedRows = Array.from(folderFileList?.querySelectorAll('.gallery-upload-file-row.is-error') || []);
        Array.from(folderFileList?.querySelectorAll('.gallery-upload-file-row') || []).forEach((row) => {
            if (!row.classList.contains('is-error')) row.remove();
        });
        if (!failedRows.length) {
            folderFileList?.replaceChildren();
            if (folderSelection) folderSelection.hidden = true;
            folderCurrentActiveRow = null;
        } else {
            if (folderSelection) folderSelection.hidden = false;
            if (folderSelectionCount) folderSelectionCount.textContent = `${failedRows.length} failed upload${failedRows.length === 1 ? '' : 's'} - retry available`;
            const firstFailure = failedRows[0];
            folderProgrammaticScrollUntil = performance.now() + 900;
            folderFileList?.scrollTo({ top: Math.max(0, firstFailure.offsetTop - folderFileList.offsetTop), behavior: 'smooth' });
        }
    };

    const folderEntryKey = (entry) => `${entry.relativePath}\u0000${entry.file.size}\u0000${entry.file.lastModified}`;
    const normalizeRelativePath = (value) => String(value || '').replace(/\\/g, '/').replace(/^\/+|\/+$/g, '');
    const acceptedFolderImage = (name) => /\.(jpe?g|png|gif|webp)$/i.test(String(name || ''));

    const addFolderEntries = (entries, replace = false) => {
        if (replace) folderFiles = [];
        const seen = new Set(folderFiles.map(folderEntryKey));
        let rejected = 0;
        let missingPath = 0;
        for (const entry of entries) {
            const relativePath = normalizeRelativePath(entry.relativePath || entry.file?.webkitRelativePath || '');
            const file = entry.file;
            if (!(file instanceof File) || !acceptedFolderImage(file.name)) {
                rejected += 1;
                continue;
            }
            if (!relativePath || !relativePath.includes('/')) {
                missingPath += 1;
                continue;
            }
            const normalized = { file, relativePath };
            const key = folderEntryKey(normalized);
            if (!seen.has(key)) {
                folderFiles.push(normalized);
                seen.add(key);
            }
        }
        folderFiles.sort((a, b) => a.relativePath.localeCompare(b.relativePath, undefined, { numeric: true, sensitivity: 'base' }));
        renderFolderSelection();
        if (missingPath) {
            setStatus(folderStatus, `${missingPath} loose file${missingPath === 1 ? '' : 's'} ignored. Choose or drop folders so their relative paths can be preserved.`, true);
        } else if (rejected) {
            setStatus(folderStatus, `${rejected} unsupported file${rejected === 1 ? '' : 's'} ignored.`, true);
        }
    };

    const renderFolderSelection = () => {
        folderSelection.hidden = folderFiles.length === 0;
        const dirs = new Set(folderFiles.map((entry) => entry.relativePath.split('/').slice(0, -1).join('/')));
        const roots = new Set(folderFiles.map((entry) => entry.relativePath.split('/')[0]).filter(Boolean));
        folderSelectionCount.textContent = `${folderFiles.length} photo${folderFiles.length === 1 ? '' : 's'} across ${roots.size} root folder${roots.size === 1 ? '' : 's'} and ${dirs.size} director${dirs.size === 1 ? 'y' : 'ies'}`;
        folderFileList.replaceChildren();
        folderFiles.forEach((entry, index) => {
            const row = document.createElement('div');
            row.className = 'gallery-upload-file-row';
            row.dataset.folderIndex = String(index);

            const path = document.createElement('span');
            path.className = 'gallery-folder-path';
            path.textContent = entry.relativePath;
            path.title = entry.relativePath;

            const size = document.createElement('span');
            size.className = 'gallery-upload-file-size';
            size.textContent = formatBytes(entry.file.size);

            const progress = document.createElement('progress');
            progress.max = 100;
            progress.value = 0;
            progress.hidden = true;

            const state = document.createElement('span');
            state.className = 'gallery-upload-file-state';

            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'comments-text-action gallery-upload-retry';
            retry.textContent = 'Retry';
            retry.hidden = true;
            retry.addEventListener('click', () => retryFolderUpload(index, row));

            row.append(path, size, progress, state, retry);
            folderFileList.appendChild(row);
        });
    };

    folderFileList?.addEventListener('scroll', () => {
        if (!folderAutoScroll?.checked) return;
        if (performance.now() < folderProgrammaticScrollUntil) return;
        const activeVisible = rowIsVisibleInFolderList(folderCurrentActiveRow);
        const atBottom = folderListIsAtBottom();
        if (!activeVisible && !atBottom) {
            folderAutoFollowSuspended = true;
            cancelFolderAutoFollowResume();
            return;
        }
        if (folderAutoFollowSuspended) scheduleFolderAutoFollowResume();
    }, { passive: true });

    folderAutoScroll?.addEventListener('change', () => {
        cancelFolderAutoFollowResume();
        folderAutoFollowSuspended = !folderAutoScroll.checked;
        if (folderAutoScroll.checked) {
            folderAutoFollowSuspended = false;
            followFolderActiveRow(folderCurrentActiveRow);
        }
    });

    const readDirectoryEntries = (reader) => new Promise((resolve, reject) => {
        const all = [];
        const readBatch = () => reader.readEntries((batch) => {
            if (!batch.length) {
                resolve(all);
                return;
            }
            all.push(...batch);
            readBatch();
        }, reject);
        readBatch();
    });

    const walkDroppedEntry = async (entry, prefix = '') => {
        if (!entry) return [];
        if (entry.isFile) {
            const file = await new Promise((resolve, reject) => entry.file(resolve, reject));
            return [{ file, relativePath: `${prefix}${file.name}` }];
        }
        if (!entry.isDirectory) return [];
        const nextPrefix = `${prefix}${entry.name}/`;
        const children = await readDirectoryEntries(entry.createReader());
        const nested = await Promise.all(children.map((child) => walkDroppedEntry(child, nextPrefix)));
        return nested.flat();
    };

    const collectDroppedFolders = async (dataTransfer) => {
        const items = Array.from(dataTransfer?.items || []);
        const entries = items.map((item) => item.webkitGetAsEntry?.()).filter(Boolean);
        if (entries.length) {
            const trees = await Promise.all(entries.map((entry) => walkDroppedEntry(entry, '')));
            return trees.flat();
        }
        return Array.from(dataTransfer?.files || []).map((file) => ({ file, relativePath: file.webkitRelativePath || '' }));
    };

    const scanDirectoryHandle = async (handle, path, generation) => {
        const node = { name: handle.name, path, children: [], imageCount: 0 };
        for await (const [name, child] of handle.entries()) {
            if (generation !== folderScanGeneration) throw new Error('Folder scan cancelled.');
            if (child.kind === 'directory') {
                const childPath = path ? `${path}/${name}` : name;
                const childNode = await scanDirectoryHandle(child, childPath, generation);
                node.children.push(childNode);
                node.imageCount += childNode.imageCount;
            } else if (child.kind === 'file' && acceptedFolderImage(name)) {
                const file = await child.getFile();
                const relativePath = path ? `${path}/${name}` : name;
                folderBrowseFiles.push({ file, relativePath });
                node.imageCount += 1;
            }
        }
        node.children.sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }));
        return node;
    };

    const selectedBrowserPaths = () => {
        const checked = Array.from(folderTree.querySelectorAll('input[data-folder-path]:checked'))
            .map((input) => normalizeRelativePath(input.dataset.folderPath || ''))
            .filter(Boolean)
            .sort((a, b) => a.split('/').length - b.split('/').length || a.localeCompare(b));
        const effective = [];
        for (const path of checked) {
            if (!effective.some((parent) => path === parent || path.startsWith(`${parent}/`))) effective.push(path);
        }
        return effective;
    };

    const applyBrowserSelection = () => {
        const selected = selectedBrowserPaths();
        if (!selected.length) {
            folderFiles = [];
            renderFolderSelection();
            setStatus(folderStatus, 'Check one or more folders in the chooser.', false);
            return;
        }
        const entries = folderBrowseFiles.filter((entry) => selected.some((path) => entry.relativePath.startsWith(`${path}/`)));
        addFolderEntries(entries, true);
        setStatus(folderStatus, `${selected.length} folder${selected.length === 1 ? '' : 's'} selected from ${folderBrowseRootName}; ${folderFiles.length} photos ready to import.`);
    };

    const makeFolderTreeItem = (node, depth = 0) => {
        const wrapper = document.createElement('div');
        wrapper.className = 'gallery-folder-tree-node';
        wrapper.style.setProperty('--gallery-folder-depth', String(depth));

        const row = document.createElement('label');
        row.className = 'gallery-folder-tree-row';
        row.setAttribute('role', 'treeitem');

        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.dataset.folderPath = node.path;
        checkbox.addEventListener('change', applyBrowserSelection);

        const name = document.createElement('span');
        name.className = 'gallery-folder-tree-name';
        name.textContent = node.name;

        const count = document.createElement('span');
        count.className = 'gallery-folder-tree-count';
        count.textContent = `${node.imageCount} photo${node.imageCount === 1 ? '' : 's'}`;

        row.append(checkbox, name, count);
        wrapper.appendChild(row);

        if (node.children.length) {
            const children = document.createElement('div');
            children.className = 'gallery-folder-tree-children';
            children.setAttribute('role', 'group');
            node.children.forEach((child) => children.appendChild(makeFolderTreeItem(child, depth + 1)));
            wrapper.appendChild(children);
        }
        return wrapper;
    };

    const buildDroppedFolderTree = (entries) => {
        const root = { name: 'Dropped folders', path: '', children: [], imageCount: 0 };
        const nodes = new Map();

        const ensureNode = (parts) => {
            let parent = root;
            let path = '';
            for (const part of parts) {
                path = path ? `${path}/${part}` : part;
                let node = nodes.get(path);
                if (!node) {
                    node = { name: part, path, children: [], imageCount: 0 };
                    nodes.set(path, node);
                    parent.children.push(node);
                }
                parent = node;
            }
            return parent;
        };

        for (const entry of entries) {
            const relativePath = normalizeRelativePath(entry.relativePath || '');
            const parts = relativePath.split('/').filter(Boolean);
            if (parts.length < 2) continue;
            root.imageCount += 1;
            for (let depth = 1; depth < parts.length; depth += 1) {
                ensureNode(parts.slice(0, depth)).imageCount += 1;
            }
        }

        const sortNodes = (node) => {
            node.children.sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }));
            node.children.forEach(sortNodes);
        };
        sortNodes(root);
        return root;
    };

    const renderFolderBrowser = () => {
        folderTree.replaceChildren();
        const top = folderBrowseTree?.children || [];
        top.forEach((node) => folderTree.appendChild(makeFolderTreeItem(node, 0)));
        folderBrowser.hidden = false;
        folderBrowserTitle.textContent = `Choose folders inside ${folderBrowseRootName}`;
        folderBrowserSummary.textContent = `${top.length} top-level folder${top.length === 1 ? '' : 's'}, ${folderBrowseFiles.length} supported photos found.`;
        if (!top.length) setStatus(folderStatus, `No subfolders containing supported photos were found inside ${folderBrowseRootName}.`, true);
    };

    const chooseParentFolder = async () => {
        if (typeof window.showDirectoryPicker !== 'function') {
            folderInput.click();
            return;
        }
        try {
            const handle = await window.showDirectoryPicker({ mode: 'read' });
            folderScanGeneration += 1;
            const generation = folderScanGeneration;
            folderBrowseFiles = [];
            folderBrowseTree = null;
            folderBrowseRootName = handle.name || 'selected folder';
            folderFiles = [];
            renderFolderSelection();
            folderBrowser.hidden = true;
            setStatus(folderStatus, `Scanning ${folderBrowseRootName}...`);
            folderBrowseTree = await scanDirectoryHandle(handle, '', generation);
            renderFolderBrowser();
            setStatus(folderStatus, `Select any combination of folders below, then click Import Folder Tree.`);
        } catch (error) {
            if (error?.name === 'AbortError') {
                setStatus(folderStatus, 'Folder selection cancelled.');
            } else {
                setStatus(folderStatus, `Unable to read selected folder: ${error.message}`, true);
            }
        }
    };

    const uploadFolderOne = async (entry, row) => {
        const progress = row.querySelector('progress');
        const state = row.querySelector('.gallery-upload-file-state');
        const retry = row.querySelector('.gallery-upload-retry');
        if (progress) {
            progress.hidden = false;
            progress.value = 0;
        }
        if (state) state.textContent = 'Checking...';
        if (retry) {
            retry.hidden = true;
            retry.disabled = true;
        }
        row.classList.remove('is-error', 'is-complete', 'is-duplicate');
        row.classList.add('is-active');
        followFolderActiveRow(row);

        let preflight;
        try {
            preflight = await duplicatePreflight({
                file: entry.file,
                mode: 'folder',
                parentAlbum: folderParent.value || '',
                relativePath: entry.relativePath,
            });
        } catch (error) {
            if (state) state.textContent = error.message || 'Duplicate check failed';
            row.classList.remove('is-active');
            row.classList.add('is-error');
            if (retry) {
                retry.hidden = false;
                retry.disabled = false;
            }
            throw error;
        }
        if (preflight.duplicate) {
            row.classList.remove('is-active');
            markDuplicateSkipped(row);
            return null;
        }
        if (preflight.conflict) {
            if (state) state.textContent = 'Filename conflict';
            row.classList.remove('is-active');
            row.classList.add('is-error');
            if (retry) {
                retry.hidden = false;
                retry.disabled = false;
            }
            throw new Error(`${entry.relativePath}: a different file with this name already exists.`);
        }
        return new Promise((resolve, reject) => {
        const data = new FormData();
        data.append('action', 'import_tree_photo');
        data.append('parent_album', folderParent.value || '');
        data.append('relative_path', entry.relativePath);
        data.append('photo', entry.file, entry.file.name);
        data.append('convert_webp', folderConvertWebp?.checked ? '1' : '0');
        data.append('original_policy', folderOriginalPolicyInputs.find((input) => input.checked)?.value || 'delete');

        const xhr = new XMLHttpRequest();
        const progress = row.querySelector('progress');
        const state = row.querySelector('.gallery-upload-file-state');
        progress.hidden = false;
        progress.value = 0;
        state.textContent = 'Uploading...';
        followFolderActiveRow(row);
        row.classList.remove('is-error', 'is-complete');

        xhr.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable) progress.value = Math.round((event.loaded / event.total) * 100);
        });
        xhr.addEventListener('load', () => {
            let payload;
            try { payload = JSON.parse(xhr.responseText); } catch (_) { payload = null; }
            if (xhr.status >= 200 && xhr.status < 300 && payload?.ok) {
                progress.value = 100;
                state.textContent = payload.photo?.converted_to_webp
                    ? (payload.photo?.original_kept ? 'Converted to WebP; original kept' : 'Converted to WebP')
                    : 'Uploaded';
                row.classList.remove('is-active');
                row.classList.add('is-complete');
                if (retry) retry.remove();
                resolve(payload.photo);
            } else {
                const message = payload?.error || `Upload failed (${xhr.status}).`;
                state.textContent = message;
                row.classList.remove('is-active');
                row.classList.add('is-error');
                if (retry) {
                    retry.hidden = false;
                    retry.disabled = false;
                }
                reject(new Error(`${entry.relativePath}: ${message}`));
            }
        });
        xhr.addEventListener('error', () => {
            state.textContent = 'Network error';
            row.classList.remove('is-active');
            row.classList.add('is-error');
            if (retry) {
                retry.hidden = false;
                retry.disabled = false;
            }
            reject(new Error(`${entry.relativePath}: network error.`));
        });
        xhr.open('POST', api);
        xhr.setRequestHeader('X-CSRF-Token', csrf);
        xhr.withCredentials = true;
        xhr.send(data);
        });
    };

    const retryFolderUpload = async (index, row) => {
        const entry = folderFiles[index];
        if (!entry || !row) return;

        const retry = row.querySelector('.gallery-upload-retry');
        if (retry) retry.disabled = true;
        setStatus(folderStatus, `Retrying ${entry.relativePath}...`);

        try {
            const photo = await uploadFolderOne(entry, row);
            if (photo) {
                folderImportedPhotos.push(photo);
                renderFolderDetails(folderImportedPhotos);
            }
            row.remove();
            const remainingFailures = Array.from(folderFileList.querySelectorAll('.gallery-upload-file-row.is-error'));
            if (!remainingFailures.length) {
                folderFiles = [];
                folderSelection.hidden = true;
                folderCurrentActiveRow = null;
                folderStart.disabled = false;
                setStatus(folderStatus, `Retry successful: ${entry.relativePath}. All failed uploads are now complete.`);
            } else {
                folderSelectionCount.textContent = `${remainingFailures.length} failed upload${remainingFailures.length === 1 ? '' : 's'} - retry available`;
                setStatus(folderStatus, `Retry successful: ${entry.relativePath}. ${remainingFailures.length} failed upload${remainingFailures.length === 1 ? '' : 's'} remain.`);
            }
        } catch (error) {
            setStatus(folderStatus, `Retry failed: ${error.message}`, true);
        }
    };

    const importFolderBatch = async () => {
        const total = folderFiles.length;
        const errors = [];
        const results = new Array(total).fill(null);
        if (!total) return { photos: [], errors, initialThreads: 1, peakThreads: 1, mbps: null, duplicates: 0 };
        updateFolderOverallProgress(0, total);

        const probeIndex = Math.max(0, folderFiles.findIndex((entry) => entry.file.size >= 1024 * 1024));
        const probe = folderFiles[probeIndex];
        const probeRow = folderFileList.querySelector(`[data-folder-index="${probeIndex}"]`);
        const probeStarted = performance.now();
        let probeMbps = 0;
        try {
            results[probeIndex] = await uploadFolderOne(probe, probeRow);
            if (results[probeIndex] !== null) {
                probeMbps = (probe.file.size * 8) / Math.max((performance.now() - probeStarted) / 1000, 0.001) / 1_000_000;
            }
        } catch (error) {
            errors.push(error.message);
        } finally {
            updateFolderOverallProgress(1, total);
        }

        const queue = folderFiles.map((entry, index) => ({ entry, index })).filter(({ index }) => index !== probeIndex);
        if (!queue.length) return { photos: results.filter(Boolean), errors, initialThreads: 1, peakThreads: 1, mbps: probeMbps || null, duplicates: duplicateCount(folderFileList) };

        let desiredThreads = probeMbps > 0 ? chooseUploadConcurrency(probeMbps, queue.length) : 1;
        const initialThreads = desiredThreads;
        let peakThreads = desiredThreads;
        let lowRecommendationStreak = 0;
        let active = 0;
        let cursor = 0;
        let completed = 0;
        const throughputSamples = probeMbps > 0 ? [probeMbps] : [];
        setStatus(folderStatus, probeMbps > 0
            ? `Measured ${probeMbps.toFixed(1)} Mbps upload. Starting with ${desiredThreads} parallel upload thread${desiredThreads === 1 ? '' : 's'} for ${queue.length} remaining photos...`
            : `Connection test failed. Starting conservatively with 1 upload thread for ${queue.length} remaining photos...`,
            probeMbps <= 0);

        await new Promise((resolve) => {
            const uploadedCount = () => results.filter(Boolean).length;
            const renderFolderStatus = (measuredMbps = null) => {
                const speed = measuredMbps === null
                    ? (throughputSamples.length ? rollingMbps(throughputSamples) : 0)
                    : measuredMbps;
                setStatus(
                    folderStatus,
                    `Folder import: ${speed.toFixed(1)} Mbps rolling, Threads = ${desiredThreads}, ${active} active; ${uploadedCount()} of ${total} complete.`
                );
            };

            const updateTarget = (measuredMbps) => {
                const outstanding = queue.length - completed;
                if (outstanding <= 0) return;
                const candidate = chooseUploadConcurrency(measuredMbps, outstanding);
                if (candidate > desiredThreads) {
                    desiredThreads += 1;
                    lowRecommendationStreak = 0;
                } else if (candidate < desiredThreads) {
                    lowRecommendationStreak += 1;
                    if (lowRecommendationStreak >= 2) {
                        desiredThreads -= 1;
                        lowRecommendationStreak = 0;
                    }
                } else {
                    lowRecommendationStreak = 0;
                }
                desiredThreads = Math.max(1, Math.min(desiredThreads, 6, outstanding));
                peakThreads = Math.max(peakThreads, desiredThreads);
                renderFolderStatus(measuredMbps);
            };

            const launchMore = () => {
                while (active < desiredThreads && cursor < queue.length) {
                    const { entry, index } = queue[cursor++];
                    const row = folderFileList.querySelector(`[data-folder-index="${index}"]`);
                    active += 1;
                    renderFolderStatus();
                    const concurrentAtStart = active;
                    const started = performance.now();
                    uploadFolderOne(entry, row)
                        .then((photo) => {
                            results[index] = photo;
                            if (photo !== null) {
                                const seconds = Math.max((performance.now() - started) / 1000, 0.001);
                                throughputSamples.push(((entry.file.size * 8) / seconds / 1_000_000) * Math.max(1, concurrentAtStart));
                            }
                        })
                        .catch((error) => errors.push(error.message))
                        .finally(() => {
                            active -= 1;
                            completed += 1;
                            updateFolderOverallProgress(1 + completed, total);
                            if (throughputSamples.length) {
                                updateTarget(rollingMbps(throughputSamples));
                            } else {
                                renderFolderStatus();
                            }
                            if (completed >= queue.length && active === 0) {
                                resolve();
                                return;
                            }
                            launchMore();
                        });
                }
            };
            launchMore();
        });

        return { photos: results.filter(Boolean), errors, initialThreads, peakThreads, mbps: throughputSamples.length ? rollingMbps(throughputSamples) : null, duplicates: duplicateCount(folderFileList) };
    };

    const renderFolderDetails = (photos) => {
        folderImportedPhotos = photos.slice();
        folderDetailsGrid.replaceChildren();
        folderDetailsSave.disabled = false;
        folderDetailsSave.textContent = 'Save Photo Descriptions and Covers';
        const groups = new Map();
        photos.forEach((photo) => {
            if (!groups.has(photo.album)) groups.set(photo.album, []);
            groups.get(photo.album).push(photo);
        });

        groups.forEach((albumPhotos, album) => {
            const group = document.createElement('section');
            group.className = 'gallery-folder-detail-group';
            group.dataset.album = album;
            const heading = document.createElement('h3');
            heading.textContent = album.replaceAll('/', ' / ').replaceAll('_', ' ');
            group.appendChild(heading);

            albumPhotos.forEach((photo, index) => {
                const card = document.createElement('article');
                card.className = 'gallery-upload-description-card';

                const image = document.createElement('img');
                image.src = photo.thumbnail_url || photo.url;
                image.alt = photo.title || photo.filename;
                image.loading = 'lazy';

                const content = document.createElement('div');
                content.className = 'gallery-upload-description-content';
                const title = document.createElement('h4');
                title.textContent = photo.title || photo.filename;
                const filename = document.createElement('div');
                filename.className = 'gallery-upload-description-filename';
                filename.textContent = photo.relative_path || photo.filename;
                const conversionNote = document.createElement('small');
                conversionNote.className = 'gallery-upload-conversion-note';
                conversionNote.textContent = photo.converted_to_webp
                    ? (photo.original_kept ? 'Converted to WebP; original saved in protected storage.' : 'Converted to WebP; original deleted after conversion.')
                    : '';

                const label = document.createElement('label');
                label.textContent = 'Photo description';
                const textarea = document.createElement('textarea');
                textarea.rows = 5;
                textarea.maxLength = 4000;
                textarea.dataset.filename = photo.filename;
                textarea.value = photo.description || '';
                label.appendChild(textarea);

                const coverLabel = document.createElement('label');
                coverLabel.className = 'gallery-upload-cover-choice';
                const radio = document.createElement('input');
                radio.type = 'radio';
                radio.name = `gallery_folder_cover_${album.replace(/[^a-z0-9]+/gi, '_')}`;
                radio.value = photo.filename;
                const existingCover = albumPhotos.find((entry) => entry.cover)?.cover || '';
                if ((existingCover && existingCover === photo.filename) || (!existingCover && index === 0)) radio.checked = true;
                coverLabel.append(radio, document.createTextNode(' Use as album cover'));

                if (conversionNote.textContent) {
                    content.append(title, filename, conversionNote, label, coverLabel);
                } else {
                    content.append(title, filename, label, coverLabel);
                }
                card.append(image, content);
                group.appendChild(card);
            });
            folderDetailsGrid.appendChild(group);
        });

        folderDetails.hidden = false;
        folderDetails.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const saveFolderDetails = async () => {
        const groups = Array.from(folderDetailsGrid.querySelectorAll('.gallery-folder-detail-group'));
        if (!groups.length) return;

        folderDetailsSave.disabled = true;
        folderDetailsSave.textContent = 'Saving...';
        setStatus(folderDetailsStatus, `Saving details for ${groups.length} album${groups.length === 1 ? '' : 's'}...`);

        let saved = 0;
        const failures = [];

        for (const group of groups) {
            const album = group.dataset.album || 'Unknown album';
            const descriptions = {};
            group.querySelectorAll('textarea[data-filename]').forEach((textarea) => {
                descriptions[textarea.dataset.filename] = textarea.value.trim();
            });
            const cover = group.querySelector('input[type="radio"]:checked')?.value || '';

            try {
                await post('save_photo_metadata', {
                    album,
                    cover,
                    descriptions: JSON.stringify(descriptions),
                });

                saved += 1;
                group.remove();
                folderImportedPhotos = folderImportedPhotos.filter((photo) => photo.album !== album);
                setStatus(folderDetailsStatus, `Saved ${saved} of ${groups.length} albums...`);
            } catch (error) {
                failures.push({ album, message: error.message || 'Save failed.' });
                group.dataset.saveFailed = 'true';
            }
        }

        if (failures.length) {
            const failedAlbums = failures.map((failure) => `${failure.album}: ${failure.message}`).join(' | ');
            setStatus(
                folderDetailsStatus,
                `${saved} album${saved === 1 ? '' : 's'} saved. ${failures.length} failed and remain below for retry. ${failedAlbums}`,
                true,
            );
            folderDetailsSave.textContent = 'Retry Failed Saves';
            folderDetailsSave.disabled = false;
            folderDetailsGrid.querySelector('.gallery-folder-detail-group')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            return;
        }

        folderDetailsGrid.replaceChildren();
        folderImportedPhotos = [];
        folderDetailsSave.textContent = 'Save Photo Descriptions and Covers';
        folderDetailsSave.disabled = true;
        setStatus(
            folderDetailsStatus,
            `Saved photo descriptions and covers for ${saved} album${saved === 1 ? '' : 's'}. All saved items have been cleared.`,
        );
    };

    const startFolderImport = async () => {
        if (!folderFiles.length) {
            setStatus(folderStatus, 'Choose one or more folders containing photos.', true);
            return;
        }
        folderStart.disabled = true;
        folderClear.disabled = true;
        folderParent.disabled = true;
        if (folderConvertWebp) folderConvertWebp.disabled = true;
        folderOriginalPolicyInputs.forEach((input) => { input.disabled = true; });
        folderAutoFollowSuspended = false;
        folderCurrentActiveRow = null;
        cancelFolderAutoFollowResume();
        updateFolderOverallProgress(0, folderFiles.length);
        setStatus(folderStatus, `Preparing ${folderFiles.length} photos for folder-tree import...`);
        try {
            const result = await importFolderBatch();
            const speed = result.mbps === null ? '' : ` ${result.mbps.toFixed(1)} Mbps rolling, started at ${result.initialThreads} thread${result.initialThreads === 1 ? '' : 's'}, peaked at ${result.peakThreads}.`;
            if (result.errors.length) {
                setStatus(folderStatus, `${result.photos.length} photos imported; ${result.duplicates || 0} duplicate${(result.duplicates || 0) === 1 ? '' : 's'} skipped; ${result.errors.length} failed.${speed} Existing successful uploads were kept.`, true);
                if (result.photos.length) renderFolderDetails(result.photos);
            } else {
                const duplicateTotal = result.duplicates || 0;
                if (!result.photos.length && duplicateTotal > 0) {
                    setStatus(folderStatus, `No upload needed: ${duplicateTotal} duplicate${duplicateTotal === 1 ? '' : 's'} already exist and were skipped.${speed}`);
                } else {
                    const albumCount = new Set(result.photos.map((photo) => photo.album)).size;
                    setStatus(folderStatus, `Import complete: ${result.photos.length} photos imported; ${duplicateTotal} duplicate${duplicateTotal === 1 ? '' : 's'} skipped across ${albumCount} album${albumCount === 1 ? '' : 's'}.${speed} Review descriptions and covers below.`);
                    renderFolderDetails(result.photos);
                }
            }
            pruneFolderRowsAfterImport();
        } catch (error) {
            setStatus(folderStatus, error.message, true);
        } finally {
            const hasFolderFailures = folderFileList.querySelector('.gallery-upload-file-row.is-error') !== null;
            folderStart.disabled = hasFolderFailures;
            folderClear.disabled = false;
            folderParent.disabled = false;
            if (folderConvertWebp) folderConvertWebp.disabled = false;
            folderOriginalPolicyInputs.forEach((input) => { input.disabled = false; });
        }
    };

    folderDetailsSave?.addEventListener('click', saveFolderDetails);
    folderDetailsBack?.addEventListener('click', () => {
        folderDetails.hidden = true;
        document.getElementById('gallery-folder-import')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    if (folderDropzone && folderInput && folderStart) {
        folderDropzone.addEventListener('click', chooseParentFolder);
        folderDropzone.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                chooseParentFolder();
            }
        });
        folderInput.addEventListener('change', () => {
            const picked = Array.from(folderInput.files || []).map((file) => ({ file, relativePath: file.webkitRelativePath || '' }));
            addFolderEntries(picked, true);
            folderInput.value = '';
            if (picked.length) setStatus(folderStatus, 'Your browser does not support the custom folder chooser, so one folder tree was loaded with the standard picker.');
        });
        if (folderSelectAll) folderSelectAll.addEventListener('click', () => {
            const topLevel = Array.from(folderTree.querySelectorAll('.gallery-folder-tree > .gallery-folder-tree-node > .gallery-folder-tree-row input[data-folder-path]'));
            folderTree.querySelectorAll('input[data-folder-path]').forEach((input) => { input.checked = false; });
            topLevel.forEach((input) => { input.checked = true; });
            applyBrowserSelection();
        });
        if (folderSelectNone) folderSelectNone.addEventListener('click', () => {
            folderTree.querySelectorAll('input[data-folder-path]').forEach((input) => { input.checked = false; });
            applyBrowserSelection();
        });
        if (folderChangeRoot) folderChangeRoot.addEventListener('click', chooseParentFolder);
        ['dragenter', 'dragover'].forEach((type) => folderDropzone.addEventListener(type, (event) => {
            event.preventDefault();
            event.stopPropagation();
            folderDropzone.classList.add('is-dragover');
        }));
        ['dragleave', 'drop'].forEach((type) => folderDropzone.addEventListener(type, (event) => {
            event.preventDefault();
            event.stopPropagation();
            folderDropzone.classList.remove('is-dragover');
        }));
        folderDropzone.addEventListener('drop', async (event) => {
            setStatus(folderStatus, 'Reading dropped folder tree...');
            try {
                const entries = await collectDroppedFolders(event.dataTransfer);
                const supported = entries.filter((entry) => entry?.file instanceof File && acceptedFolderImage(entry.file.name) && normalizeRelativePath(entry.relativePath || '').includes('/'));
                folderBrowseFiles = supported.map((entry) => ({ file: entry.file, relativePath: normalizeRelativePath(entry.relativePath) }));
                folderBrowseRootName = 'dropped folders';
                folderBrowseTree = buildDroppedFolderTree(folderBrowseFiles);
                folderFiles = [];
                renderFolderSelection();
                renderFolderBrowser();
                setStatus(folderStatus, folderBrowseFiles.length
                    ? `Dropped folder tree loaded with ${folderBrowseFiles.length} supported photo${folderBrowseFiles.length === 1 ? '' : 's'}. Select the folders you want to import.`
                    : 'No supported photos were found in the dropped folder selection.',
                    folderBrowseFiles.length === 0);
            } catch (error) {
                setStatus(folderStatus, `Unable to read dropped folders: ${error.message}`, true);
            }
        });
        folderClear.addEventListener('click', () => {
            folderFiles = [];
            folderBrowseFiles = [];
            folderBrowseTree = null;
            folderBrowseRootName = '';
            folderInput.value = '';
            folderBrowser.hidden = true;
            folderScanGeneration += 1;
            folderAutoFollowSuspended = false;
            folderCurrentActiveRow = null;
            cancelFolderAutoFollowResume();
            updateFolderOverallProgress(0, 0);
            folderStart.disabled = false;
            renderFolderSelection();
            setStatus(folderStatus, '');
        });
        folderStart.addEventListener('click', startFolderImport);
    }

    refreshMode();
})();
