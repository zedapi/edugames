{{-- Applies the stored theme before first paint so there is no flash of the
     wrong theme. Kept inline (no module import) because it must run ahead of
     the bundle. Reads the legacy `theme` key as a fallback and migrates it, so
     a choice made before the storage-key rename is not lost. --}}
<script nonce="{{ $cspNonce }}">
    (function () {
        var forced = @json(($forceTheme ?? null) === 'light' ? 'light' : null);
        var saved = null;

        try {
            saved = localStorage.getItem('edugames:theme');

            if (saved === null) {
                var legacy = localStorage.getItem('theme');

                if (legacy !== null) {
                    localStorage.setItem('edugames:theme', legacy);
                    localStorage.removeItem('theme');
                    saved = legacy;
                }
            }
        } catch (error) {
            saved = null;
        }

        var mode = saved === 'dark' || saved === 'light' || saved === 'system'
            ? saved
            : 'system';
        var theme = mode === 'system'
            ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
            : mode;

        if (forced) {
            mode = forced;
            theme = forced;
            document.documentElement.classList.add('light');
        }

        var body = document.body;
        document.documentElement.dataset.themeMode = mode;
        document.documentElement.style.colorScheme = theme;

        if (theme === 'dark') {
            document.documentElement.classList.add('dark');
            body && body.classList.add('dark', 'bg-gray-900');
        } else {
            document.documentElement.classList.remove('dark');
            body && body.classList.remove('dark', 'bg-gray-900');
        }
    })();
</script>
