import { normalizeThemeMode, resolveTheme } from './theme-preference';

const SIDEBAR_DESKTOP_BREAKPOINT = 1280;
const SIDEBAR_EXPANDED_STORAGE_KEY = 'edugames:sidebar-expanded';
let sidebarMobileTrigger = null;

function readStoredThemeMode() {
    try {
        return normalizeThemeMode(window.localStorage?.getItem('edugames:theme'));
    } catch (_) {
        return 'system';
    }
}

function writeStoredThemeMode(mode) {
    try {
        window.localStorage?.setItem('edugames:theme', mode);
    } catch (_) {
        // Ignore storage write failures.
    }
}

function applyTheme(theme, mode) {
    const isDark = theme === 'dark';
    const html = document.documentElement;
    const body = document.body;

    html?.classList.toggle('dark', isDark);
    html?.style.setProperty('color-scheme', isDark ? 'dark' : 'light');
    if (html) {
        html.dataset.themeMode = mode;
    }
    body?.classList.toggle('dark', isDark);
    body?.classList.toggle('bg-gray-900', isDark);
}

function readStoredSidebarExpanded() {
    try {
        const stored = window.localStorage?.getItem(SIDEBAR_EXPANDED_STORAGE_KEY);

        return stored === null ? true : stored !== 'false';
    } catch (_) {
        return true;
    }
}

function writeStoredSidebarExpanded(expanded) {
    try {
        window.localStorage?.setItem(SIDEBAR_EXPANDED_STORAGE_KEY, expanded ? 'true' : 'false');
    } catch (_) {
        // Ignore storage write failures; the sidebar still works for this page.
    }
}

function appScrollContainer() {
    const shell = document.querySelector('.app-shell-main');

    if (shell instanceof HTMLElement) {
        return shell;
    }

    return document.scrollingElement instanceof HTMLElement
        ? document.scrollingElement
        : document.documentElement;
}

function captureScrollAnchor() {
    const container = appScrollContainer();
    const containerRect = container.getBoundingClientRect();
    const header = document.querySelector('.app-header');
    const headerBottom = header instanceof HTMLElement
        ? header.getBoundingClientRect().bottom
        : containerRect.top;
    const availableHeight = Math.max(1, window.innerHeight - headerBottom);
    const x = Math.min(window.innerWidth - 1, Math.max(1, containerRect.left + (containerRect.width / 2)));
    const y = Math.min(
        window.innerHeight - 1,
        Math.max(containerRect.top + 1, headerBottom + Math.min(260, Math.max(96, availableHeight * 0.3))),
    );
    const node = document.elementFromPoint(x, y);
    const content = document.querySelector('.app-shell-content');

    if (!(node instanceof Element)) {
        return { container, element: null, offset: 0, scrollTop: container.scrollTop };
    }

    let element = node.closest('section, article, [data-scroll-anchor], [id]');

    if (!(element instanceof HTMLElement) || (content instanceof HTMLElement && !content.contains(element))) {
        element = node.closest('.app-shell-content > *');
    }

    if (!(element instanceof HTMLElement)) {
        return { container, element: null, offset: 0, scrollTop: container.scrollTop };
    }

    return {
        container,
        element,
        offset: element.getBoundingClientRect().top - containerRect.top,
        scrollTop: container.scrollTop,
    };
}

function preserveScrollAnchor(anchor) {
    const startedAt = window.performance.now();
    const duration = 360;
    const userIntentEvents = ['wheel', 'touchstart', 'keydown', 'pointerdown'];
    let released = false;
    let writtenScrollTop = null;
    const release = () => {
        released = true;
        userIntentEvents.forEach((name) => window.removeEventListener(name, release));
    };

    userIntentEvents.forEach((name) => window.addEventListener(name, release, { passive: true }));

    const step = () => {
        const movedByUser = writtenScrollTop !== null
            && Math.abs(anchor.container.scrollTop - writtenScrollTop) > 1;

        if (released || movedByUser) {
            release();
            return;
        }

        if (anchor.element instanceof HTMLElement && document.contains(anchor.element)) {
            const containerRect = anchor.container.getBoundingClientRect();
            const delta = anchor.element.getBoundingClientRect().top - containerRect.top - anchor.offset;

            if (Math.abs(delta) > 0.5) {
                anchor.container.scrollTop += delta;
            }
        } else {
            anchor.container.scrollTop = anchor.scrollTop;
        }

        writtenScrollTop = anchor.container.scrollTop;

        if (window.performance.now() - startedAt < duration) {
            window.requestAnimationFrame(step);

            return;
        }

        release();
    };

    window.requestAnimationFrame(() => window.requestAnimationFrame(step));
}

function registerThemeStore() {
    if (window.__edugamesThemeStoreRegistered) {
        return;
    }

    window.__edugamesThemeStoreRegistered = true;

    window.Alpine.store('theme', {
        mode: 'system',
        theme: 'light',
        systemPreference: null,
        handleSystemPreferenceChange: null,
        init() {
            this.mode = readStoredThemeMode();
            this.systemPreference = window.matchMedia('(prefers-color-scheme: dark)');
            this.handleSystemPreferenceChange = () => {
                if (this.mode === 'system') {
                    this.updateTheme();
                }
            };

            if (typeof this.systemPreference.addEventListener === 'function') {
                this.systemPreference.addEventListener('change', this.handleSystemPreferenceChange);
            } else if (typeof this.systemPreference.addListener === 'function') {
                this.systemPreference.addListener(this.handleSystemPreferenceChange);
            }

            this.updateTheme();
        },
        toggle() {
            this.setMode(this.theme === 'light' ? 'dark' : 'light');
        },
        setMode(mode) {
            this.mode = normalizeThemeMode(mode);
            writeStoredThemeMode(this.mode);
            this.updateTheme();
        },
        updateTheme() {
            this.theme = resolveTheme(this.mode, Boolean(this.systemPreference?.matches));
            applyTheme(this.theme, this.mode);
        },
    });
}

function createSidebarStore() {
    const initialDesktopExpanded = readStoredSidebarExpanded();
    const initiallyDesktop = window.matchMedia(`(min-width: ${SIDEBAR_DESKTOP_BREAKPOINT}px)`).matches;

    return {
        desktopBreakpoint: SIDEBAR_DESKTOP_BREAKPOINT,
        initialized: false,
        viewportQuery: null,
        handleViewportChange: null,
        isDesktop: initiallyDesktop,
        desktopExpanded: initialDesktopExpanded,
        isExpanded: initiallyDesktop && initialDesktopExpanded,
        isMobileOpen: false,
        init() {
            if (this.initialized) {
                this.syncViewport();
                return;
            }

            this.initialized = true;
            this.viewportQuery = window.matchMedia(`(min-width: ${this.desktopBreakpoint}px)`);
            this.handleViewportChange = () => this.syncViewport();

            if (typeof this.viewportQuery.addEventListener === 'function') {
                this.viewportQuery.addEventListener('change', this.handleViewportChange);
            } else if (typeof this.viewportQuery.addListener === 'function') {
                this.viewportQuery.addListener(this.handleViewportChange);
            }

            window.addEventListener('orientationchange', this.handleViewportChange, { passive: true });
            this.syncViewport();
        },
        matchesDesktop() {
            if (this.viewportQuery && typeof this.viewportQuery.matches === 'boolean') {
                return this.viewportQuery.matches;
            }

            return window.matchMedia(`(min-width: ${this.desktopBreakpoint}px)`).matches;
        },
        syncViewport() {
            const desktop = this.matchesDesktop();
            this.isDesktop = desktop;

            if (desktop) {
                this.isMobileOpen = false;
                this.isExpanded = this.desktopExpanded;
            } else {
                this.desktopExpanded = this.isExpanded || this.desktopExpanded;
                this.isExpanded = false;
                this.isMobileOpen = false;
            }

            this.syncBodyScroll();
        },
        currentWidth() {
            if (!this.isDesktop) {
                return '0px';
            }

            const rootStyles = getComputedStyle(document.documentElement);
            const expandedWidth = rootStyles.getPropertyValue('--sidebar-width-expanded').trim() || '290px';
            const collapsedWidth = rootStyles.getPropertyValue('--sidebar-width-collapsed').trim() || '90px';

            return this.isExpanded ? expandedWidth : collapsedWidth;
        },
        syncBodyScroll() {
            const locked = this.isMobileOpen && !this.isDesktop;
            document.documentElement.classList.toggle('sidebar-mobile-open', locked);
            document.body.classList.toggle('sidebar-mobile-open', locked);
        },
        toggleExpanded() {
            if (!this.isDesktop) {
                return;
            }

            const anchor = captureScrollAnchor();
            this.isExpanded = !this.isExpanded;
            this.desktopExpanded = this.isExpanded;
            writeStoredSidebarExpanded(this.desktopExpanded);
            this.isMobileOpen = false;
            this.syncBodyScroll();
            preserveScrollAnchor(anchor);
        },
        toggleMobileOpen() {
            this.setMobileOpen(!this.isMobileOpen);
        },
        setMobileOpen(value) {
            const wasOpen = this.isMobileOpen;
            const shouldOpen = !this.isDesktop && Boolean(value);

            if (shouldOpen && !wasOpen) {
                const activeElement = document.activeElement;
                sidebarMobileTrigger = activeElement instanceof HTMLElement && activeElement !== document.body
                    ? activeElement
                    : document.querySelector('[data-mobile-sidebar-toggle]');
            }

            this.isMobileOpen = shouldOpen;
            this.syncBodyScroll();

            if (wasOpen && !shouldOpen) {
                const trigger = sidebarMobileTrigger;
                sidebarMobileTrigger = null;

                if (trigger instanceof HTMLElement && document.contains(trigger)) {
                    window.requestAnimationFrame(() => trigger.focus({ preventScroll: true }));
                }
            }
        },
    };
}

function registerSidebarStore() {
    if (window.__edugamesSidebarStoreRegistered) {
        return;
    }

    window.__edugamesSidebarStoreRegistered = true;
    window.Alpine.store('sidebar', createSidebarStore());
}

document.addEventListener('alpine:init', () => {
    registerThemeStore();
    registerSidebarStore();
});
