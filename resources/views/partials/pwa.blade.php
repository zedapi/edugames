{{-- Progressive Web App: service worker (always) + optional "install app" button.
     The install button is hidden by default (config edugames.pwa.install_button)
     to avoid clashing with the theme toggle; the app stays installable via the
     browser's own install action. --}}
@if (config('edugames.pwa.install_button', false))
    <div
        x-data="pwaInstall()"
        x-show="canInstall"
        x-cloak
        x-transition
        class="fixed bottom-[calc(var(--app-bottom-nav-height,0px)+1rem)] right-4 z-[99000] print:hidden"
    >
        <button
            type="button"
            @click="install()"
            class="inline-flex items-center gap-2 rounded-full bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-lg transition hover:bg-brand-600"
            aria-label="{{ __('navigation.install_app') }}"
        >
            <x-menu.icon name="download" class="h-4 w-4" />
            {{ __('navigation.install_app') }}
        </button>
    </div>
@endif

@push('scripts')
    <script nonce="{{ $cspNonce }}">
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('/sw.js').catch(() => {});
            });
        }

        document.addEventListener('alpine:init', () => {
            window.Alpine.data('pwaInstall', () => ({
                canInstall: false,
                deferredPrompt: null,
                init() {
                    const standalone = window.matchMedia('(display-mode: standalone)').matches
                        || window.navigator.standalone === true;

                    if (standalone) {
                        return;
                    }

                    window.addEventListener('beforeinstallprompt', (event) => {
                        event.preventDefault();
                        this.deferredPrompt = event;
                        this.canInstall = true;
                    });

                    window.addEventListener('appinstalled', () => {
                        this.canInstall = false;
                        this.deferredPrompt = null;
                    });
                },
                async install() {
                    if (!this.deferredPrompt) {
                        return;
                    }

                    this.deferredPrompt.prompt();

                    try {
                        await this.deferredPrompt.userChoice;
                    } catch (_) {
                        // User dismissed; ignore.
                    }

                    this.deferredPrompt = null;
                    this.canInstall = false;
                },
            }));
        });
    </script>
@endpush
