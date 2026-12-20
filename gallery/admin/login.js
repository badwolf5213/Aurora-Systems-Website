(() => {
    'use strict';

    const form = document.getElementById('gallery-admin-login-form');
    const status = document.getElementById('gallery-admin-login-status');
    if (!form || !status) return;

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        status.textContent = 'Signing in…';

        const submit = form.querySelector('button[type="submit"]');
        if (submit) submit.disabled = true;

        try {
            const fields = new FormData(form);
            const body = new URLSearchParams({
                action: 'login',
                username: String(fields.get('username') || ''),
                password: String(fields.get('password') || '')
            });

            const response = await fetch('/auth/local.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-Token': form.dataset.csrf || ''
                },
                body
            });

            const data = await response.json();
            if (!response.ok || !data.ok) {
                throw new Error(data.error || 'Sign in failed.');
            }

            window.location.assign('/gallery/admin/' + (new URLSearchParams(window.location.search).get('embed') === '1' ? '?embed=1' : ''));
        } catch (error) {
            status.textContent = error instanceof Error ? error.message : 'Sign in failed.';
            if (submit) submit.disabled = false;
        }
    });
})();
