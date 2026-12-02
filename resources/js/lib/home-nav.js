/**
 * Shared "home" navigation for the standalone game pages.
 *
 * Behaves like the browser back button when the visitor arrived from another
 * page on this site: it steps back in history (preserving scroll position and
 * bfcache) instead of doing a fresh navigation. When there is no same-origin
 * previous page — e.g. the game was opened directly from a shared link,
 * a new tab, or an external referrer — it falls back to `homeUrl` so the
 * visitor is never left on a blank page or bounced off the site.
 *
 * @param {string} [homeUrl] Absolute or root-relative URL to fall back to.
 */
export function goHomeOrBack(homeUrl) {
    const fallback = homeUrl || "/";

    try {
        const referrer = document.referrer;

        if (
            referrer &&
            new URL(referrer).origin === window.location.origin &&
            window.history.length > 1
        ) {
            window.history.back();

            return;
        }
    } catch (error) {
        // Malformed referrer URL — fall through to the home URL below.
    }

    window.location.assign(fallback);
}
