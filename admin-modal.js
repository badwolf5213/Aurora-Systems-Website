(() => {
    'use strict';

    const closeExisting = () => {
        document.querySelectorAll('.site-admin-modal').forEach((node) => node.remove());
        document.body.classList.remove('site-admin-modal-open');
    };

    const openModal = (button) => {
        closeExisting();

        const src = button.dataset.adminModalSrc;
        if (!src) return;
        const title = button.dataset.adminModalTitle || 'Administration';

        const modal = document.createElement('div');
        modal.className = 'site-admin-modal';
        modal.innerHTML = `
            <div class="site-admin-modal-backdrop"></div>
            <section class="site-admin-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="site-admin-modal-title">
                <div class="site-admin-modal-header">
                    <h2 id="site-admin-modal-title"></h2>
                    <button type="button" class="site-admin-modal-close" aria-label="Close administration panel">Close</button>
                </div>
                <div class="site-admin-modal-frame-wrap">
                    <iframe class="site-admin-modal-frame" title=""></iframe>
                </div>
            </section>
        `;

        const heading = modal.querySelector('#site-admin-modal-title');
        const frame = modal.querySelector('.site-admin-modal-frame');
        const close = modal.querySelector('.site-admin-modal-close');
        const backdrop = modal.querySelector('.site-admin-modal-backdrop');
        heading.textContent = title;
        frame.title = title;
        frame.src = src;

        const dismiss = () => {
            document.removeEventListener('keydown', onKeyDown);
            modal.remove();
            document.body.classList.remove('site-admin-modal-open');
            button.focus();
        };
        const onKeyDown = (event) => {
            if (event.key === 'Escape') dismiss();
        };

        close.addEventListener('click', dismiss);
        backdrop.addEventListener('click', dismiss);
        document.addEventListener('keydown', onKeyDown);
        document.body.appendChild(modal);
        document.body.classList.add('site-admin-modal-open');
        close.focus();
    };

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-admin-modal-src]');
        if (!button) return;
        event.preventDefault();
        openModal(button);
    });
})();
