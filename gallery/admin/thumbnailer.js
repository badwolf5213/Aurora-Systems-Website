(() => {
    'use strict';

    const root = document.getElementById('gallery-thumbnailer');
    if (!root) return;

    const api = root.dataset.api || '/gallery/admin/thumbnailer-api.php';
    const csrf = root.dataset.csrf || '';
    const scanButton = document.getElementById('thumbnailer-scan');
    const neededButton = document.getElementById('thumbnailer-needed');
    const refreshButton = document.getElementById('thumbnailer-refresh');
    const summary = document.getElementById('thumbnailer-summary');
    const progress = document.getElementById('thumbnailer-progress');
    const current = document.getElementById('thumbnailer-current');
    const log = document.getElementById('thumbnailer-log');

    let inventory = [];
    let running = false;

    const stamp = () => new Date().toLocaleTimeString();
    const fmtBytes = (bytes) => {
        const value = Number(bytes || 0);
        if (value < 1024) return `${value} B`;
        if (value < 1024 * 1024) return `${(value / 1024).toFixed(1)} KB`;
        return `${(value / 1024 / 1024).toFixed(1)} MB`;
    };
    const appendLog = (message) => {
        log.textContent += `[${stamp()}] ${message}\n`;
        log.scrollTop = log.scrollHeight;
    };
    const setButtons = () => {
        scanButton.disabled = running;
        neededButton.disabled = running || inventory.length === 0 || !inventory.some((item) => item.state !== 'current');
        refreshButton.disabled = running || inventory.length === 0;
    };

    async function readJson(response) {
        const text = await response.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (_) {
            throw new Error(`Server returned invalid JSON (HTTP ${response.status}).`);
        }
        if (!response.ok || !data.ok) {
            throw new Error(data.error || `HTTP ${response.status}`);
        }
        return data;
    }

    async function scan() {
        if (running) return;
        summary.textContent = 'Scanning Gallery images and thumbnail cache...';
        appendLog('SCAN: requesting thumbnail inventory.');
        try {
            const response = await fetch(`${api}?action=inventory`, {cache: 'no-store', credentials: 'same-origin'});
            const data = await readJson(response);
            inventory = Array.isArray(data.items) ? data.items : [];
            const c = data.counts || {};
            summary.textContent = `${c.total || 0} photos: ${c.current || 0} current, ${c.missing || 0} missing, ${c.stale || 0} stale.`;
            appendLog(`SCAN COMPLETE: ${c.total || 0} total; ${c.current || 0} current; ${c.missing || 0} missing; ${c.stale || 0} stale.`);
            progress.max = Math.max(1, Number(c.total || 0));
            progress.value = 0;
            current.textContent = 'Thumbnail inventory ready.';
        } catch (error) {
            summary.textContent = `Thumbnail scan failed: ${error.message}`;
            appendLog(`FAIL: thumbnail scan: ${error.message}`);
        }
        setButtons();
    }

    async function runJob(forceAll) {
        if (running) return;
        const queue = forceAll ? inventory.slice() : inventory.filter((item) => item.state !== 'current');
        if (!queue.length) {
            summary.textContent = forceAll ? 'No Gallery photos were found.' : 'All thumbnails are already current.';
            return;
        }

        running = true;
        setButtons();
        progress.max = queue.length;
        progress.value = 0;
        let ok = 0;
        let failed = 0;
        appendLog(`${forceAll ? 'REFRESH ALL' : 'CREATE/UPDATE NEEDED'}: ${queue.length} thumbnail(s) queued.`);

        for (let i = 0; i < queue.length; i++) {
            const item = queue[i];
            const label = `${item.album}/${item.photo}`;
            current.textContent = `${i + 1} of ${queue.length}: ${label}`;
            appendLog(`BEGIN ${i + 1}/${queue.length}: ${label} (${item.state}, source ${fmtBytes(item.source_bytes)})`);

            const body = new URLSearchParams();
            body.set('action', 'generate');
            body.set('csrf', csrf);
            body.set('album', item.album);
            body.set('photo', item.photo);
            body.set('force', forceAll ? '1' : '0');

            try {
                const response = await fetch(api, {
                    method: 'POST',
                    body,
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
                });
                const data = await readJson(response);
                ok++;
                appendLog(`OK    ${i + 1}/${queue.length}: ${label} -> ${fmtBytes(data.thumbnail_bytes)} WebP | sha256=${data.sha256 || '(unavailable)'}`);
            } catch (error) {
                failed++;
                appendLog(`FAIL  ${i + 1}/${queue.length}: ${label}: ${error.message}`);
            }
            progress.value = i + 1;
        }

        current.textContent = `Thumbnail job complete: ${ok} succeeded, ${failed} failed.`;
        summary.textContent = `Thumbnail job complete: ${ok} succeeded, ${failed} failed.`;
        appendLog(`COMPLETE: ${ok} succeeded; ${failed} failed.`);
        running = false;
        await scan();
    }

    scanButton.addEventListener('click', scan);
    neededButton.addEventListener('click', () => runJob(false));
    refreshButton.addEventListener('click', () => runJob(true));

    scan();
})();
