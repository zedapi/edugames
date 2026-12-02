const STATE_PLACEHOLDER = '__MEDIA__';

export const mediaStateUrl = (template, mediaUuid) => {
    const base = String(template || '');
    const uuid = String(mediaUuid || '');

    return base === '' || uuid === '' ? '' : base.replace(STATE_PLACEHOLDER, encodeURIComponent(uuid));
};

const sleep = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));

/**
 * A local preview for an upload the server accepted but the CDN has not finished. Every exit from
 * the wait releases it through `release()`, which is idempotent, so no blob url outlives the slot
 * and none can reach a saved draft.
 */
export const pendingPreview = (file) => {
    let url = '';

    try {
        url = URL.createObjectURL(file);
    } catch (error) {
        url = '';
    }

    return {
        url,
        release() {
            if (url === '') {
                return;
            }

            const released = url;
            url = '';

            try {
                URL.revokeObjectURL(released);
            } catch (error) {
                // A browser that cannot revoke it cannot leak it either.
            }
        },
    };
};

/**
 * Follows an upload the CDN has not finished. It answers `ready` with the preview url, a refusal
 * reason with the message the server wrote, or `processing` when the window ran out — the slot
 * keeps its local preview then, and the save decides.
 */
export const watchTemporaryImage = async (template, mediaUuid, headers = {}, options = {}) => {
    const url = mediaStateUrl(template, mediaUuid);

    if (url === '') {
        return { state: 'processing', previewUrl: '', message: '' };
    }

    const attempts = Number(options.attempts ?? 10);
    const delayMs = Number(options.delayMs ?? 1500);
    const request = window.edugamesRequestJson || (async (target, init) => {
        const response = await fetch(target, init);

        return { response, payload: await response.json().catch(() => null) };
    });

    for (let attempt = 0; attempt < attempts; attempt++) {
        await sleep(delayMs);

        // A transport failure is one unread poll, not an exception for every caller to handle: a
        // rejection here would leave each builder's slot and waiting flag as the poll left them.
        // The loop's own delay already paces the retry, so the failure costs one attempt and no
        // extra wait.
        let response = null;
        let payload = null;

        try {
            ({ response, payload } = await request(url, { method: 'GET', headers }));
        } catch (error) {
            continue;
        }

        if (!response?.ok) {
            // A refused poll — a rate limit above all — is not an answer about the upload, so the
            // watcher waits longer and asks again instead of reporting a state it never read
            if (response?.status === 429 || (response?.status ?? 0) >= 500) {
                await sleep(delayMs);

                continue;
            }

            return { state: 'processing', previewUrl: '', message: '' };
        }

        const state = String(payload?.data?.state || 'processing');

        if (state === 'ready') {
            return { state, previewUrl: String(payload?.data?.preview_url || ''), message: '' };
        }

        if (state !== 'processing') {
            return { state, previewUrl: '', message: String(payload?.data?.message || '') };
        }
    }

    return { state: 'processing', previewUrl: '', message: '' };
};
