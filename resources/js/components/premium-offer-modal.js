import '../../css/components/premium-offer-modal.css';
import { trapDialogFocus } from '../lib/modal-focus.js';

const postDismissal = (url, token, offer) => fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    keepalive: true,
    headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': token,
        'X-Requested-With': 'XMLHttpRequest',
    },
    body: JSON.stringify({ offer }),
});

window.premiumOfferModal = (config = {}) => ({
    open: false,
    dismissing: false,
    checkingOut: false,
    failed: false,
    keyGuard: null,
    releaseTrap: null,
    init() {
        this.$nextTick(() => {
            this.open = true;
            this.sealBackground(true);
            this.guardKeys();
            this.openTrap();
        });
    },
    // `inert` governs focus and hit testing; it does not stop a document-level handler from
    // receiving a key. Three games bind keydown on document or window, so this capture-phase
    // guard is what actually keeps a game from playing underneath the dialog. Tab and Escape
    // are the dialog's own keys and pass through to the shared trap below, which is installed
    // on `document` and therefore sees them after this listener on `window`.
    guardKeys() {
        this.keyGuard = (event) => {
            if (event.key === 'Tab' || event.key === 'Escape' || this.$root.contains(event.target)) {
                return;
            }

            event.stopPropagation();
        };

        window.addEventListener('keydown', this.keyGuard, true);
    },
    releaseKeys() {
        if (this.keyGuard) {
            window.removeEventListener('keydown', this.keyGuard, true);
            this.keyGuard = null;
        }
    },
    /**
     * The house dialog contract, shared with every dialog not built on `uiModal()`: one body
     * scroll lock, Tab trapped even when focus starts outside the dialog, Escape closing, and
     * focus returned to whatever had it. The show requested one tick ago has not been applied
     * yet, and the trap focuses immediately, so this waits for a rendered panel.
     */
    openTrap() {
        const dialog = this.$refs.dialog;

        if (!dialog || this.releaseTrap) {
            return;
        }

        if (dialog.offsetParent === null) {
            if (this.open) {
                requestAnimationFrame(() => this.openTrap());
            }

            return;
        }

        this.releaseTrap = trapDialogFocus(dialog, {
            onEscape: () => this.dismiss(),
            initialFocus: '[data-po-initial]',
        });
    },
    closeTrap() {
        if (this.releaseTrap) {
            this.releaseTrap();
            this.releaseTrap = null;
        }
    },
    sealBackground(sealed) {
        const main = document.querySelector('[data-app-shell]');

        if (sealed) {
            main?.setAttribute('inert', '');

            return;
        }

        main?.removeAttribute('inert');
    },
    async dismiss() {
        if (this.dismissing) {
            return;
        }

        // A dismissal that was already refused closes locally instead of asking again: the
        // offer stays open server-side, which is the safe end, and the buyer is not held in a
        // sealed page by a request that keeps failing.
        if (this.failed) {
            this.close();

            return;
        }

        this.dismissing = true;

        try {
            const response = await postDismissal(config.dismissUrl, config.csrfToken, config.offerId);

            if (!response.ok) {
                throw new Error(String(response.status));
            }
        } catch (_) {
            // The offer stays open server-side when this never lands, which is the safe end:
            // a dismissal lost in flight must not cost its holder a stage.
            this.failed = true;
            this.dismissing = false;

            return;
        }

        this.close();
    },
    /**
     * The payment dialog opens in place of the page the form would otherwise post to. The POST
     * still runs: it is what records the click, refuses a plan the offer was never granted for
     * and binds the offer to the session, and without that binding the quote is a list-price
     * quote. This dialog closes first — it marks the app shell inert and seals Escape and Tab,
     * so a payment dialog opened underneath it would not be interactive at all.
     */
    async openCheckout(form) {
        if (this.checkingOut) {
            return;
        }

        this.checkingOut = true;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                body: new FormData(form),
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const payload = await response.json();

            this.close();
            window.dispatchEvent(new CustomEvent('checkout:open', { detail: { plan: payload?.plan } }));
        } catch (_) {
            // The page rail is still there and still correct, so a refused or lost request
            // posts the form as it would have without this handler.
            this.checkingOut = false;
            form.submit();
        }
    },
    close() {
        this.open = false;
        this.releaseKeys();
        this.closeTrap();
        this.sealBackground(false);
    },
    destroy() {
        this.releaseKeys();
        this.closeTrap();
        this.sealBackground(false);
    },
});
