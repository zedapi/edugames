const toggle = document.querySelector('[data-library-save]');

if (toggle) {
    toggle.addEventListener('click', () => {
        if (toggle.dataset.busy === '1') {
            return;
        }

        toggle.dataset.busy = '1';

        fetch(toggle.dataset.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Locale': document.documentElement.lang || '',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: '{}',
        })
            .then((response) => (response.ok ? response.json() : null))
            .then((payload) => {
                if (!payload?.data) {
                    return;
                }

                const saved = payload.data.saved === true;

                toggle.setAttribute('aria-pressed', saved ? 'true' : 'false');
                toggle.querySelector('[data-library-save-text]').textContent = saved
                    ? toggle.dataset.labelSaved
                    : toggle.dataset.labelSave;
            })
            .finally(() => {
                toggle.dataset.busy = '0';
            });
    });
}
