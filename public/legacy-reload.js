(function () {
    try {
        var target = window.top;
        var path = String(target.location.pathname);

        if (/^\/(?:en|uz|ru|de|es|email|admin|admin-media|auth|impersonation|api|filament|livewire(?:-[0-9a-f]+)?|broadcasting|session-token|sitemap\.xml|up|internal|avatar|storage)(?:\/|$)/.test(path)) {
            return;
        }

        var key = 'edugames-legacy-reload';

        if (target.sessionStorage.getItem(key) === path) {
            return;
        }

        target.sessionStorage.setItem(key, path);
        target.location.reload();
    } catch (_) {
    }
})();
