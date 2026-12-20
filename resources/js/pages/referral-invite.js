const COPIED_RESET_MS = 2000;
const QR_SIZE = 176;

async function writeToClipboard(text, input) {
    if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);

        return;
    }

    if (! input) {
        throw new Error('no fallback target');
    }

    input.removeAttribute('readonly');
    input.select();
    input.setSelectionRange(0, text.length);
    document.execCommand('copy');
    input.setAttribute('readonly', 'readonly');
    input.blur();
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('referralShare', (url, shareTitle) => ({
        copied: false,
        failed: false,
        qrOpen: false,
        qrDrawn: false,
        canShare: false,
        resetTimer: null,

        init() {
            this.canShare = typeof navigator.share === 'function';
        },

        async copy() {
            this.failed = false;

            try {
                await writeToClipboard(url, this.$refs.link);
                this.copied = true;
            } catch {
                this.failed = true;
            }

            window.clearTimeout(this.resetTimer);
            this.resetTimer = window.setTimeout(() => {
                this.copied = false;
                this.failed = false;
            }, COPIED_RESET_MS);
        },

        async share() {
            try {
                await navigator.share({ title: shareTitle, text: shareTitle, url });
            } catch {
                // The user dismissing the sheet rejects the promise; the link is still on the page.
            }
        },

        async toggleQr() {
            this.qrOpen = ! this.qrOpen;

            if (! this.qrOpen || this.qrDrawn) {
                return;
            }

            await this.$nextTick();

            const canvas = this.$refs.qr;

            if (! canvas) {
                return;
            }

            try {
                const module = await import('qrcode');
                const QRCode = module.default || module;

                await QRCode.toCanvas(canvas, url, {
                    width: QR_SIZE,
                    margin: 1,
                    color: { dark: '#0f172a', light: '#ffffff' },
                });
                this.qrDrawn = true;
            } catch {
                this.qrOpen = false;
            }
        },
    }));
});
