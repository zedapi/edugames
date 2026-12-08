import { jsonHeaders, normalizeText, toast } from './utils';

const requestJson = async (url, options = {}, config = {}) => {
    if (typeof window.edugamesRequestJson === 'function') {
        const { response, payload } = await window.edugamesRequestJson(url, options, config);

        if (!response.ok) {
            const error = new Error(payload.message || 'Request failed');
            error.status = response.status;
            throw error;
        }

        return payload;
    }

    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: {
            Accept: 'application/json',
            ...(options.headers || {}),
        },
    });
    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
        const error = new Error(payload.message || 'Request failed');
        error.status = response.status;
        throw error;
    }

    return payload;
};

window.savedMaterialsPage = (config = {}) => ({
    items: Array.isArray(config.initialItems) ? config.initialItems : [],
    labels: config.labels || {},
    routes: config.routes || {},
    openMenuUuid: '',
    renameModalOpen: false,
    renameTargetUuid: '',
    renameTitle: '',
    renameError: '',
    renameBusy: false,
    deleteModalOpen: false,
    deleteTargetUuid: '',
    deleteTitle: '',
    deleteBusy: false,
    busyUuids: {},
    init() {
        this.items = this.items.map((item) => this.normalizeItem(item));
    },
    normalizeItem(item, current = {}) {
        const source = { ...(current || {}), ...(item || {}) };
        const visibility = String(source?.visibility || 'private') === 'public' ? 'public' : 'private';

        return {
            uuid: String(source?.uuid || ''),
            title: String(source?.title || '').trim(),
            type: String(source?.type || ''),
            type_label: String(source?.type_label || ''),
            summary: String(source?.summary || this.labels.savedCardText || '').trim(),
            visibility,
            created_at_label: String(source?.created_at_label || ''),
            updated_at_label: String(source?.updated_at_label || ''),
            views_count: Math.max(0, Number(source?.views_count || 0)),
            view_url: String(source?.view_url || ''),
        };
    },
    updateRoute(uuid) {
        return String(this.routes.update || '').replace('__UUID__', encodeURIComponent(uuid));
    },
    destroyRoute(uuid) {
        return String(this.routes.destroy || '').replace('__UUID__', encodeURIComponent(uuid));
    },
    shareRoute(uuid) {
        return String(this.routes.share || '').replace('__UUID__', encodeURIComponent(uuid));
    },
    isMenuOpen(uuid) {
        return this.openMenuUuid === uuid;
    },
    toggleMenu(uuid) {
        this.openMenuUuid = this.openMenuUuid === uuid ? '' : uuid;
    },
    closeMenu(uuid = '') {
        if (uuid === '' || this.openMenuUuid === uuid) {
            this.openMenuUuid = '';
        }
    },
    isBusy(uuid) {
        return Boolean(this.busyUuids[uuid]);
    },
    setBusy(uuid, state) {
        this.busyUuids = {
            ...this.busyUuids,
            [uuid]: Boolean(state),
        };
    },
    typeBadgeClasses(type) {
        return {
            crossword: 'bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-300',
            worksheet: 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300',
            'math-crossword': 'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300',
            topic: 'bg-fuchsia-50 text-fuchsia-700 dark:bg-fuchsia-500/10 dark:text-fuchsia-300',
            presentation: 'bg-sky-50 text-sky-700 dark:bg-sky-500/10 dark:text-sky-300',
        }[String(type || '')] || 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300';
    },
    visibilityClasses(visibility) {
        return visibility === 'public'
            ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20'
            : 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700';
    },
    visibilityText(visibility) {
        return visibility === 'public' ? this.labels.publicLabel : this.labels.privateLabel;
    },
    formatViews(count) {
        return this.interpolate(this.labels.viewsLabel || ':count', { count: Number(count || 0) });
    },
    interpolate(template, replacements = {}) {
        return Object.entries(replacements).reduce((message, [key, value]) => {
            return message.replaceAll(`:${key}`, String(value));
        }, String(template || ''));
    },
    applyItem(updated) {
        const current = this.items.find((item) => item.uuid === String(updated?.uuid || '')) || {};
        const next = this.normalizeItem(updated, current);
        this.items = this.items.map((item) => item.uuid === next.uuid ? { ...item, ...next } : item);
    },
    openRename(item) {
        this.renameTargetUuid = item.uuid;
        this.renameTitle = item.title;
        this.renameError = '';
        this.renameModalOpen = true;
        this.closeMenu(item.uuid);

        this.$nextTick(() => this.$refs.renameInput?.focus());
    },
    closeRename(force = false) {
        if (this.renameBusy && !force) {
            return;
        }

        this.renameModalOpen = false;
        this.renameTargetUuid = '';
        this.renameTitle = '';
        this.renameError = '';
    },
    async submitRename() {
        if (this.renameBusy || this.renameTargetUuid === '') {
            return;
        }

        const title = normalizeText(this.renameTitle).trim();

        if (title.length < 2) {
            this.renameError = this.labels.titleTooShort;
            return;
        }

        this.renameBusy = true;

        try {
            const payload = await requestJson(this.updateRoute(this.renameTargetUuid), {
                method: 'PATCH',
                headers: jsonHeaders(),
                body: JSON.stringify({ title }),
            });

            this.applyItem(payload.data || {});
            this.renameBusy = false;
            this.closeRename(true);
            toast('success', payload.message || this.labels.renameSuccess);
        } catch (error) {
            this.renameError = error?.message || this.labels.genericError;
        } finally {
            this.renameBusy = false;
        }
    },
    async toggleVisibility(item) {
        if (!item?.uuid || this.isBusy(item.uuid)) {
            return;
        }

        const nextVisibility = item.visibility === 'public' ? 'private' : 'public';
        this.setBusy(item.uuid, true);

        try {
            const payload = await requestJson(this.updateRoute(item.uuid), {
                method: 'PATCH',
                headers: jsonHeaders(),
                body: JSON.stringify({ visibility: nextVisibility }),
            });

            this.applyItem(payload.data || {});
            this.closeMenu(item.uuid);
            toast('success', payload.message || this.labels.visibilitySuccess);
        } catch (error) {
            toast('danger', error?.message || this.labels.genericError);
        } finally {
            this.setBusy(item.uuid, false);
        }
    },
    openDelete(item) {
        this.deleteTargetUuid = item.uuid;
        this.deleteTitle = item.title;
        this.deleteModalOpen = true;
        this.closeMenu(item.uuid);
    },
    closeDelete() {
        if (this.deleteBusy) {
            return;
        }

        this.deleteModalOpen = false;
        this.deleteTargetUuid = '';
        this.deleteTitle = '';
    },
    async confirmDelete() {
        if (this.deleteBusy || this.deleteTargetUuid === '') {
            return;
        }

        this.deleteBusy = true;
        const uuid = this.deleteTargetUuid;

        try {
            const payload = await requestJson(this.destroyRoute(uuid), {
                method: 'DELETE',
                headers: jsonHeaders(),
            });

            this.items = this.items.filter((item) => item.uuid !== uuid);
            toast('success', payload.message || this.labels.deleteSuccess);
        } catch (error) {
            if (error?.status === 404) {
                // Already gone on the server — drop it from the list without an alarming error.
                this.items = this.items.filter((item) => item.uuid !== uuid);
            } else {
                toast('danger', error?.message || this.labels.genericError);
            }
        } finally {
            // Always release the modal so it can never freeze open after an attempt.
            this.deleteBusy = false;
            this.deleteModalOpen = false;
            this.deleteTargetUuid = '';
            this.deleteTitle = '';
        }
    },
    async share(item) {
        if (!item?.uuid || this.isBusy(item.uuid)) {
            return;
        }

        if (item.visibility !== 'public') {
            toast('warning', this.labels.shareRequiresPublic);
            return;
        }

        this.setBusy(item.uuid, true);

        try {
            const payload = await requestJson(this.shareRoute(item.uuid), {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({}),
            });

            const url = String(payload?.data?.url || '').trim();

            if (url === '') {
                throw new Error(this.labels.shareFailed);
            }

            await this.shareOrCopy(url, item.title);
            this.closeMenu(item.uuid);
            toast('success', this.interpolate(this.labels.shareReady, {
                date: payload?.data?.expires_at_label || '',
            }));
        } catch (error) {
            if (error?.name !== 'AbortError') {
                toast('danger', error?.message || this.labels.shareFailed);
            }
        } finally {
            this.setBusy(item.uuid, false);
        }
    },
    async shareOrCopy(url, title) {
        if (navigator.share && window.matchMedia?.('(max-width: 768px)').matches) {
            try {
                await navigator.share({
                    title,
                    url,
                });

                return;
            } catch (error) {
                if (error?.name === 'AbortError') {
                    throw error;
                }
            }
        }

        await this.copyText(url);
    },
    async copyText(value) {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(value);
            return;
        }

        const input = document.createElement('textarea');
        input.value = value;
        input.setAttribute('readonly', 'readonly');
        input.style.position = 'absolute';
        input.style.left = '-9999px';
        document.body.appendChild(input);
        input.select();
        document.execCommand('copy');
        document.body.removeChild(input);
    },
});
